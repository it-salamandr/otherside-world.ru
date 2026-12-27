<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Vladivostok');

/*
 * /monitor/chat/api.php
 *
 * Actions:
 * init, sync, ping, create_key, restore_key,
 * send, messages, unread, mark_read,
 * save_notification_settings
 */

ob_start();

require_once $_SERVER['DOCUMENT_ROOT'] . '/monitor/config.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

function chatOut(array $data, int $status = 200): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );

    exit;
}

function chatInput(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '', true);

    return is_array($data) ? $data : $_POST;
}

function chatDb(): PDO
{
    $db = monitor_db();

    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    $db->exec("SET time_zone = '+10:00'");

    return $db;
}

function chatToken(array $data): string
{
    $token = (string)($data['token'] ?? '');

    if ($token === '') {
        $token = (string)($_SERVER['HTTP_X_MONITOR_TOKEN'] ?? '');
    }

    if ($token === '') {
        $token = (string)($_COOKIE['om_visitor'] ?? '');
    }

    return trim($token);
}

function chatAuthenticate(PDO $db, array $data): array
{
    $token = chatToken($data);

    if ($token === '') {
        chatOut([
            'ok' => false,
            'error' => 'Не найден токен профиля.',
            'auth' => false
        ], 401);
    }

    $hash = hash('sha256', $token);

    $stmt = $db->prepare("
        SELECT id, user_id, user_name, user_status, user_email
        FROM monitor_visitors
        WHERE token_hash = ?
        LIMIT 1
    ");

    $stmt->execute([$hash]);
    $visitor = $stmt->fetch();

    if (
        !$visitor ||
        (int)$visitor['user_id'] < 1 ||
        trim((string)$visitor['user_email']) === ''
    ) {
        chatOut([
            'ok' => false,
            'auth' => false,
            'error' => 'Для доступа к чату необходимо заполнить профиль и подтвердить email. Ваш email не будет отображаться другим пользователям. Все сообщения будут сохраняться в нашей базе данных в зашифрованном виде с использованием вашего персонального ключа шифрования. При длительном отсутствии ваши сообщения будут скрыты до следующего посещения чата и повторного ввода ключа шифрования.',
            'profile_url' => './profile.html'
        ], 403);
    }

    return $visitor;
}

function chatCsrfCheck(array $data): void
{
    $action = (string)($data['action'] ?? '');

    if ($action === 'init') {
        return;
    }

    $sent = (string)($data['csrf'] ?? '');

    if (
        empty($_SESSION['chat_csrf']) ||
        $sent === '' ||
        !hash_equals((string)$_SESSION['chat_csrf'], $sent)
    ) {
        chatOut([
            'ok' => false,
            'error' => 'Сессия запроса устарела. Обновите страницу.'
        ], 419);
    }
}

function chatRegisterSession(PDO $db, int $userId): void
{
    $sid = session_id();

    if ($sid === '') {
        return;
    }

    $stmt = $db->prepare("
        INSERT INTO monitor_chat_sessions (user_id, session_id, updated_at)
        VALUES (?, ?, NOW())
        ON DUPLICATE KEY UPDATE updated_at = NOW()
    ");

    $stmt->execute([$userId, $sid]);

    /*
    $db->exec("
        DELETE FROM monitor_chat_sessions
        WHERE updated_at < DATE_SUB(NOW(), INTERVAL 3 MINUTE)
    ");
    */
}

function chatKeyCheck(string $key): string
{
    return hash('sha256', $key);
}

function chatKeyDecode(string $key): string|false
{
    $key = strtr($key, '-_', '+/');
    $key .= str_repeat('=', (4 - strlen($key) % 4) % 4);

    $decoded = base64_decode($key, true);

    return ($decoded !== false && strlen($decoded) === 32)
        ? $decoded
        : false;
}

function chatGenerateKey(): string
{
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

function chatEncrypt(string $text, string $key): array
{
    $rawKey = chatKeyDecode($key);

    if ($rawKey === false) {
        throw new RuntimeException('Некорректный ключ шифрования.');
    }

    $iv = random_bytes(12);
    $tag = '';

    $encrypted = openssl_encrypt(
        $text,
        'aes-256-gcm',
        $rawKey,
        OPENSSL_RAW_DATA,
        $iv,
        $tag
    );

    if ($encrypted === false) {
        throw new RuntimeException('Не удалось зашифровать сообщение.');
    }

    return [
        'encrypted_text' => base64_encode($encrypted),
        'iv' => base64_encode($iv),
        'auth_tag' => base64_encode($tag)
    ];
}

function chatDecrypt(array $message, string $key): string|false
{
    $rawKey = chatKeyDecode($key);

    if ($rawKey === false) {
        return false;
    }

    $encrypted = base64_decode((string)$message['encrypted_text'], true);
    $iv = base64_decode((string)$message['iv'], true);
    $tag = base64_decode((string)$message['auth_tag'], true);

    if ($encrypted === false || $iv === false || $tag === false) {
        return false;
    }

    return openssl_decrypt(
        $encrypted,
        'aes-256-gcm',
        $rawKey,
        OPENSSL_RAW_DATA,
        $iv,
        $tag
    );
}

/*
 * Читает ключ автора из его активной PHP-сессии.
 */
function chatGetAuthorKey(PDO $db, int $authorId): ?string
{
    $currentKey = $_SESSION['chat_keys'][$authorId] ?? null;

    if (is_string($currentKey) && chatKeyDecode($currentKey) !== false) {
        return $currentKey;
    }

    $stmt = $db->prepare("
        SELECT session_id
        FROM monitor_chat_sessions
        WHERE user_id = ?
        ORDER BY updated_at DESC
    ");

    $stmt->execute([$authorId]);

    $sessionIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (!$sessionIds) {
        return null;
    }

    $ownSessionId = session_id();

    if ($ownSessionId === '') {
        return null;
    }

    session_write_close();

    try {
        foreach ($sessionIds as $authorSessionId) {
            $authorSessionId = (string)$authorSessionId;

            if ($authorSessionId === '' || $authorSessionId === $ownSessionId) {
                continue;
            }

            session_id($authorSessionId);

            $started = session_start([
                'use_cookies' => 0,
                'use_only_cookies' => 0,
                'use_trans_sid' => 0,
                'read_and_close' => true
            ]);

            if (!$started) {
                continue;
            }

            $authorSession = $_SESSION ?? [];
            $key = $authorSession['chat_keys'][$authorId] ?? null;

            if (is_string($key) && chatKeyDecode($key) !== false) {
                return $key;
            }
        }
    } finally {
        session_id($ownSessionId);
        session_start();
    }

    return null;
}

function chatUsers(PDO $db, int $myId): array
{
    $stmt = $db->prepare("
        SELECT
            user_id,
            user_status,
            last_activity
        FROM monitor_visitors
        WHERE user_id > 0
          AND user_email IS NOT NULL
          AND user_email <> ''
        ORDER BY user_id ASC, last_activity DESC
    ");

    $stmt->execute();

    $rows = [];
    $seen = [];

    foreach ($stmt->fetchAll() as $row) {
        $id = (int)$row['user_id'];

        if (isset($seen[$id])) {
            continue;
        }

        $seen[$id] = true;

        $rows[] = [
            'id' => $id,
            'label' => '№' . $id,
            'status' => (string)($row['user_status'] ?? ''),
            'last_activity' => $row['last_activity'],
            'is_me' => $id === $myId
        ];
    }

    return $rows;
}

function chatDialogCondition(int $myId, int $dialogId): array
{
    if ($dialogId === 0) {
        return [
            'sql' => 'recipient_id = 0',
            'params' => []
        ];
    }

    return [
        'sql' => '((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?))',
        'params' => [$myId, $dialogId, $dialogId, $myId]
    ];
}

function chatLoadMessages(
    PDO $db,
    int $myId,
    int $dialogId,
    int $page,
    int $limit = 30
): array {
    $page = max(1, $page);
    $limit = max(1, min(100, $limit));
    $offset = ($page - 1) * $limit;

    $condition = chatDialogCondition($myId, $dialogId);

    $countStmt = $db->prepare("
        SELECT COUNT(*)
        FROM monitor_chat_messages
        WHERE {$condition['sql']}
    ");

    $countStmt->execute($condition['params']);
    $total = (int)$countStmt->fetchColumn();

    $stmt = $db->prepare("
        SELECT id, sender_id, recipient_id,
               encrypted_text, iv, auth_tag, created_at
        FROM monitor_chat_messages
        WHERE {$condition['sql']}
        ORDER BY id DESC
        LIMIT {$limit} OFFSET {$offset}
    ");

    $stmt->execute($condition['params']);

    $rows = array_reverse($stmt->fetchAll());

    $keyCache = [];
    $messages = [];

    foreach ($rows as $row) {
        $senderId = (int)$row['sender_id'];

        if (!array_key_exists($senderId, $keyCache)) {
            $keyCache[$senderId] = chatGetAuthorKey($db, $senderId);
        }

        $key = $keyCache[$senderId];

        $plain = is_string($key)
            ? chatDecrypt($row, $key)
            : false;

        $messages[] = [
            'id' => (int)$row['id'],
            'sender_id' => $senderId,
            'recipient_id' => (int)$row['recipient_id'],
            'text' => $plain !== false
                ? $plain
                : 'Сообщение скрыто из-за долгого отсутствия участника. Дождитесь его возвращения в чат.',
            'hidden' => $plain === false,
            'created_at' => $row['created_at']
        ];
    }

    return [
        'items' => $messages,
        'total' => $total,
        'page' => $page,
        'pages' => max(1, (int)ceil($total / $limit)),
        'limit' => $limit
    ];
}

function chatUnread(PDO $db, int $myId): array
{
    $stmt = $db->prepare("
        SELECT dialog_id, last_read_id
        FROM monitor_chat_reads
        WHERE user_id = ?
    ");

    $stmt->execute([$myId]);

    $read = [];

    foreach ($stmt->fetchAll() as $row) {
        $read[(int)$row['dialog_id']] = (int)$row['last_read_id'];
    }

    $publicLastRead = $read[0] ?? 0;

    $stmt = $db->prepare("
        SELECT COUNT(*)
        FROM monitor_chat_messages
        WHERE recipient_id = 0
          AND sender_id <> ?
          AND id > ?
    ");

    $stmt->execute([$myId, $publicLastRead]);

    $result = [
        'all' => (int)$stmt->fetchColumn(),
        'users' => []
    ];

    $stmt = $db->prepare("
        SELECT sender_id, MAX(id) AS last_id
        FROM monitor_chat_messages
        WHERE recipient_id = ?
          AND sender_id <> ?
        GROUP BY sender_id
    ");

    $stmt->execute([$myId, $myId]);

    foreach ($stmt->fetchAll() as $row) {
        $senderId = (int)$row['sender_id'];
        $lastRead = $read[$senderId] ?? 0;

        $countStmt = $db->prepare("
            SELECT COUNT(*)
            FROM monitor_chat_messages
            WHERE sender_id = ?
              AND recipient_id = ?
              AND id > ?
        ");

        $countStmt->execute([$senderId, $myId, $lastRead]);

        $result['users'][(string)$senderId] = (int)$countStmt->fetchColumn();
    }

    return $result;
}

function chatMarkRead(PDO $db, int $myId, int $dialogId): void
{
    $condition = chatDialogCondition($myId, $dialogId);

    $stmt = $db->prepare("
        SELECT COALESCE(MAX(id), 0)
        FROM monitor_chat_messages
        WHERE {$condition['sql']}
    ");

    $stmt->execute($condition['params']);
    $lastId = (int)$stmt->fetchColumn();

    $stmt = $db->prepare("
        INSERT INTO monitor_chat_reads (user_id, dialog_id, last_read_id, updated_at)
        VALUES (?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE
            last_read_id = GREATEST(last_read_id, VALUES(last_read_id)),
            updated_at = NOW()
    ");

    $stmt->execute([$myId, $dialogId, $lastId]);
}

/*
 * НАСТРОЙКИ EMAIL-УВЕДОМЛЕНИЙ
 */
function chatNotificationSettings(PDO $db, int $userId): array
{
    $stmt = $db->prepare("
        SELECT new_users, public_messages, private_messages
        FROM monitor_chat_notification_settings
        WHERE user_id = ?
        LIMIT 1
    ");

    $stmt->execute([$userId]);

    $row = $stmt->fetch();

    return [
        'new_users' => (bool)($row['new_users'] ?? false),
        'public_messages' => (bool)($row['public_messages'] ?? false),
        'private_messages' => (bool)($row['private_messages'] ?? false)
    ];
}

try {
    $db = chatDb();
    $data = chatInput();

    $action = (string)($data['action'] ?? '');

    if ($action === '') {
        chatOut([
            'ok' => false,
            'error' => 'Не указано действие.'
        ], 400);
    }

    $visitor = chatAuthenticate($db, $data);
    $myId = (int)$visitor['user_id'];

    chatCsrfCheck($data);

    if (empty($_SESSION['chat_csrf'])) {
        $_SESSION['chat_csrf'] = bin2hex(random_bytes(32));
    }

    chatRegisterSession($db, $myId);

    /*
     * INIT
     */
    if ($action === 'init') {
        $ownKey = $_SESSION['chat_keys'][$myId] ?? null;

        if (!is_string($ownKey) || chatKeyDecode($ownKey) === false) {
            $ownKey = chatGetAuthorKey($db, $myId);
        }

        chatOut([
            'ok' => true,
            'csrf' => $_SESSION['chat_csrf'],
            'me' => [
                'id' => $myId,
                'label' => '№' . $myId
            ],
            'users' => chatUsers($db, $myId),
            'own_key_loaded' => is_string($ownKey) && chatKeyDecode($ownKey) !== false,
            'own_key_exists' => (bool)$db->query(
                "SELECT 1 FROM monitor_chat_keys WHERE user_id = " . $myId
            )->fetchColumn(),
            'unread' => chatUnread($db, $myId),
            'notification_settings' => chatNotificationSettings($db, $myId)
        ]);
    }

    /*
     * SAVE NOTIFICATION SETTINGS
     */
    if ($action === 'save_notification_settings') {
        $newUsers = !empty($data['new_users']) ? 1 : 0;
        $publicMessages = !empty($data['public_messages']) ? 1 : 0;
        $privateMessages = !empty($data['private_messages']) ? 1 : 0;

        $stmt = $db->prepare("
            SELECT *
            FROM monitor_chat_notification_settings
            WHERE user_id = ?
            LIMIT 1
        ");

        $stmt->execute([$myId]);
        $old = $stmt->fetch();

        $lastNewUserId = (int)$db->query("
            SELECT COALESCE(MAX(user_id), 0)
            FROM monitor_visitors
            WHERE user_id > 0
        ")->fetchColumn();

        $lastPublicMessageId = (int)$db->query("
            SELECT COALESCE(MAX(id), 0)
            FROM monitor_chat_messages
            WHERE recipient_id = 0
        ")->fetchColumn();

        $stmt = $db->prepare("
            SELECT COALESCE(MAX(id), 0)
            FROM monitor_chat_messages
            WHERE recipient_id = ?
              AND sender_id <> ?
        ");

        $stmt->execute([$myId, $myId]);
        $lastPrivateMessageId = (int)$stmt->fetchColumn();

        /*
         * При сохранении уже включённой категории
         * сохраняем предыдущую контрольную точку.
         *
         * При включении выключенной категории
         * начинаем отслеживание с текущего момента.
         */
        if ($old) {
            if ((int)$old['new_users'] === 1 && $newUsers === 1) {
                $lastNewUserId = (int)$old['last_new_user_id'];
            }

            if ((int)$old['public_messages'] === 1 && $publicMessages === 1) {
                $lastPublicMessageId = (int)$old['last_public_message_id'];
            }

            if ((int)$old['private_messages'] === 1 && $privateMessages === 1) {
                $lastPrivateMessageId = (int)$old['last_private_message_id'];
            }
        }

        $stmt = $db->prepare("
            INSERT INTO monitor_chat_notification_settings (
                user_id,
                new_users,
                public_messages,
                private_messages,
                last_new_user_id,
                last_public_message_id,
                last_private_message_id,
                updated_at
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE
                new_users = VALUES(new_users),
                public_messages = VALUES(public_messages),
                private_messages = VALUES(private_messages),
                last_new_user_id = VALUES(last_new_user_id),
                last_public_message_id = VALUES(last_public_message_id),
                last_private_message_id = VALUES(last_private_message_id),
                updated_at = NOW()
        ");

        $stmt->execute([
            $myId,
            $newUsers,
            $publicMessages,
            $privateMessages,
            $lastNewUserId,
            $lastPublicMessageId,
            $lastPrivateMessageId
        ]);

        chatOut([
            'ok' => true,
            'notification_settings' => [
                'new_users' => (bool)$newUsers,
                'public_messages' => (bool)$publicMessages,
                'private_messages' => (bool)$privateMessages
            ],
            'message' => 'Настройки уведомлений сохранены.'
        ]);
    }

    /*
     * PING
     */
    if ($action === 'ping') {
        chatOut([
            'ok' => true,
            'time' => time()
        ]);
    }

    /*
     * SYNC
     */
    if ($action === 'sync') {
        $dialogId = max(0, (int)($data['dialog_id'] ?? 0));
        $page = max(1, (int)($data['page'] ?? 1));

        $messageData = chatLoadMessages($db, $myId, $dialogId, $page);

        chatOut([
            'ok' => true,
            'users' => chatUsers($db, $myId),
            'messages' => $messageData,
            'unread' => chatUnread($db, $myId),
            'time' => time()
        ]);
    }

    /*
     * CREATE KEY
     */
    if ($action === 'create_key') {
        $stmt = $db->prepare("
            SELECT key_check
            FROM monitor_chat_keys
            WHERE user_id = ?
            LIMIT 1
        ");

        $stmt->execute([$myId]);

        if ($stmt->fetch()) {
            chatOut([
                'ok' => false,
                'error' => 'Ключ уже создан. Восстановите его из письма.'
            ], 409);
        }

        $key = chatGenerateKey();

        $stmt = $db->prepare("
            INSERT INTO monitor_chat_keys (user_id, key_check, created_at)
            VALUES (?, ?, NOW())
        ");

        $stmt->execute([$myId, chatKeyCheck($key)]);

        $_SESSION['chat_keys'][$myId] = $key;

        $email = trim((string)$visitor['user_email']);

        require_once $_SERVER['DOCUMENT_ROOT'] . '/monitor/send_email/function.php';

        $subject = 'Ключ шифрования чата — Изнаночка Мира';

        $body = "Ключ шифрования чата — Изнаночка Мира\n\n"
            . "Ваш персональный ключ:\n\n"
            . $key
            . "\n\nСохраните этот ключ в надёжном месте. Он понадобится для восстановления доступа к чату после длительного отсутствия. Без ключа вы не сможете читать свои старые сообщения, а другие пользователи не смогут читать сообщения, отправленные вами.\n\n"
            . "Не передавайте ключ другим пользователям.";

        $mailResult = sendEmailUsePHPMailer(
            $email,
            'noreply@otherside-world.ru',
            $subject,
            $body
        );

        if ($mailResult === false) {
            $db->prepare("
                DELETE FROM monitor_chat_keys
                WHERE user_id = ?
            ")->execute([$myId]);

            unset($_SESSION['chat_keys'][$myId]);

            chatOut([
                'ok' => false,
                'error' => 'Не удалось отправить письмо с ключом. Ключ не сохранён.'
            ], 500);
        }

        chatOut([
            'ok' => true,
            'key' => $key,
            'message' => 'Ключ создан и отправлен на ваш email.'
        ]);
    }

    /*
     * RESTORE KEY
     */
    if ($action === 'restore_key') {
        $key = trim((string)($data['key'] ?? ''));

        if (chatKeyDecode($key) === false) {
            chatOut([
                'ok' => false,
                'error' => 'Неверный формат ключа.'
            ], 400);
        }

        $stmt = $db->prepare("
            SELECT key_check
            FROM monitor_chat_keys
            WHERE user_id = ?
            LIMIT 1
        ");

        $stmt->execute([$myId]);
        $stored = $stmt->fetchColumn();

        if (!$stored || !hash_equals((string)$stored, chatKeyCheck($key))) {
            chatOut([
                'ok' => false,
                'error' => 'Ключ не подходит к этому профилю.'
            ], 403);
        }

        $_SESSION['chat_keys'][$myId] = $key;

        chatRegisterSession($db, $myId);

        chatOut([
            'ok' => true,
            'message' => 'Ваш ключ восстановлен.'
        ]);
    }

    /*
     * SEND
     */
    if ($action === 'send') {
        $text = trim((string)($data['text'] ?? ''));
        $recipientId = max(0, (int)($data['recipient_id'] ?? 0));

        if ($text === '') {
            chatOut([
                'ok' => false,
                'error' => 'Введите сообщение.'
            ], 400);
        }

        if (mb_strlen($text, 'UTF-8') > 10000) {
            chatOut([
                'ok' => false,
                'error' => 'Сообщение слишком длинное.'
            ], 400);
        }

        $key = $_SESSION['chat_keys'][$myId] ?? null;

if (!is_string($key) || chatKeyDecode($key) === false) {
    $key = chatGetAuthorKey($db, $myId);

    if (is_string($key) && chatKeyDecode($key) !== false) {
        $_SESSION['chat_keys'][$myId] = $key;
    } else {
        chatOut([
            'ok' => false,
            'need_key' => true,
            'error' => 'Сначала восстановите свой ключ.'
        ], 403);
    }
}

        if ($recipientId > 0) {
            $stmt = $db->prepare("
                SELECT 1
                FROM monitor_visitors
                WHERE user_id = ?
                  AND user_email IS NOT NULL
                  AND user_email <> ''
                LIMIT 1
            ");

            $stmt->execute([$recipientId]);

            if (!$stmt->fetchColumn()) {
                chatOut([
                    'ok' => false,
                    'error' => 'Пользователь не найден.'
                ], 404);
            }

            if ($recipientId === $myId) {
                chatOut([
                    'ok' => false,
                    'error' => 'Нельзя отправить сообщение самому себе.'
                ], 400);
            }
        }

        $encrypted = chatEncrypt($text, $key);

        $stmt = $db->prepare("
            INSERT INTO monitor_chat_messages
                (sender_id, recipient_id, encrypted_text, iv, auth_tag, created_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ");

        $stmt->execute([
            $myId,
            $recipientId,
            $encrypted['encrypted_text'],
            $encrypted['iv'],
            $encrypted['auth_tag']
        ]);

        chatOut([
            'ok' => true,
            'id' => (int)$db->lastInsertId()
        ]);
    }

    /*
     * MESSAGES
     */
    if ($action === 'messages') {
        $dialogId = max(0, (int)($data['dialog_id'] ?? 0));
        $page = max(1, (int)($data['page'] ?? 1));

        chatOut([
            'ok' => true,
            'messages' => chatLoadMessages($db, $myId, $dialogId, $page)
        ]);
    }

    /*
     * UNREAD
     */
    if ($action === 'unread') {
        chatOut([
            'ok' => true,
            'unread' => chatUnread($db, $myId)
        ]);
    }

    /*
     * MARK READ
     */
    if ($action === 'mark_read') {
        $dialogId = max(0, (int)($data['dialog_id'] ?? 0));

        chatMarkRead($db, $myId, $dialogId);

        chatOut([
            'ok' => true,
            'unread' => chatUnread($db, $myId)
        ]);
    }

    chatOut([
        'ok' => false,
        'error' => 'Неизвестное действие.'
    ], 404);

} catch (Throwable $e) {
    error_log('[MONITOR CHAT API] ' . $e->getMessage());

    chatOut([
        'ok' => false,
        'error' => 'Внутренняя ошибка чата. Возможно превышена общая максимальная нагрузка на сайт.'
    ], 500);
}
