<?php
declare(strict_types=1);

require __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');

$db = monitor_db();

function response(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

$statuses = [
    'Свободный наблюдатель',
    'Творец событий',
    'Архитектор реальности',
    'Исследователь времени',
    'Создатель мироздания'
];

$data = json_decode(file_get_contents('php://input'), true);

if (!is_array($data)) {
    response(['ok' => false, 'error' => 'Некорректный запрос.'], 400);
}

$action = (string)($data['action'] ?? '');
$token = (string)($data['token'] ?? '');

if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
    response(['ok' => false, 'error' => 'Некорректный токен посетителя.'], 400);
}

$tokenHash = hash('sha256', $token);

$stmt = $db->prepare('
    SELECT id, user_id, user_email, user_email_code, user_status
    FROM monitor_visitors
    WHERE token_hash = ?
    LIMIT 1
');

$stmt->execute([$tokenHash]);

$visitor = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$visitor) {
    response(['ok' => false, 'error' => 'Посетитель не найден.'], 404);
}

if ($action === 'load') {

    response([
        'ok' => true,
        'visitor' => [
            'user_id' => (int)$visitor['user_id'],
            'user_email' => (string)$visitor['user_email'],
            'user_status' => (string)$visitor['user_status']
        ]
    ]);

}

if ($action !== 'save') {
    response(['ok' => false, 'error' => 'Неизвестное действие.'], 400);
}

$email = trim((string)($data['user_email'] ?? ''));
$code = trim((string)($data['user_email_code'] ?? ''));
$status = trim((string)($data['user_status'] ?? ''));

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    response(['ok' => false, 'error' => 'Укажите корректный email.'], 400);
}

if (mb_strlen($email, 'UTF-8') > 255) {
    response(['ok' => false, 'error' => 'Слишком длинный email.'], 400);
}

if (!preg_match('/^[0-9]{4}$/', $code)) {
    response(['ok' => false, 'error' => 'Введите четырёхзначный код.'], 400);
}

if ($email !== (string)$visitor['user_email']) {
    response(['ok' => false, 'error' => 'Email изменился. Запросите новый код подтверждения.'], 400);
}

if (
    (string)$visitor['user_email_code'] === '' ||
    !hash_equals((string)$visitor['user_email_code'], $code)
) {
    response(['ok' => false, 'error' => 'Неверный код подтверждения.'], 400);
}

if ($status !== '' && !in_array($status, $statuses, true)) {
    response(['ok' => false, 'error' => 'Выбран неизвестный статус.'], 400);
}

$lockAcquired = false;

try {

    $lock = $db->query("
        SELECT GET_LOCK('monitor_user_id_assign', 10)
    ")->fetchColumn();

    if ((int)$lock !== 1) {
        throw new RuntimeException('Не удалось получить блокировку.');
    }

    $lockAcquired = true;

    $db->beginTransaction();

    $userId = (int)$visitor['user_id'];

if ($userId <= 0) {

    $stmt = $db->prepare('
        SELECT user_id
        FROM monitor_visitors
        WHERE user_email = ?
          AND user_id > 0
        ORDER BY id ASC
        LIMIT 1
    ');

    $stmt->execute([$email]);

    $existingUserId = (int)$stmt->fetchColumn();

    if ($existingUserId > 0) {
        $userId = $existingUserId;
    } else {
        $userId = (int)$db->query("
            SELECT COALESCE(MAX(user_id), 0) + 1
            FROM monitor_visitors
        ")->fetchColumn();
    }
}

    $stmt = $db->prepare('
        UPDATE monitor_visitors
        SET user_id = ?,
            user_email = ?,
            user_email_code = NULL,
            user_status = ?
        WHERE id = ?
          AND user_email = ?
          AND user_email_code = ?
    ');

    $stmt->execute([
        $userId,
        $email,
        $status,
        $visitor['id'],
        $email,
        $code
    ]);

    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException('Код подтверждения больше не действителен.');
    }

    $db->commit();

    response([
        'ok' => true,
        'user_id' => $userId,
        'user_email' => $email,
        'user_status' => $status
    ]);

} catch (Throwable $e) {

    if ($db->inTransaction()) {
        $db->rollBack();
    }

    response([
        'ok' => false,
        'error' => 'Не удалось сохранить данные.'
    ], 500);

} finally {

    if ($lockAcquired) {
        $db->query("
            SELECT RELEASE_LOCK('monitor_user_id_assign')
        ");
    }

}