<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../config.php';

$db = monitor_db();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$stmt = $db->query("
    SELECT user_id, session_id
    FROM monitor_chat_sessions
");

$count = 0;
$deleted = 0;
$errors = 0;

foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {

    $userId = (int)$row['user_id'];
    $sid = (string)$row['session_id'];

    if ($sid === '') {
        continue;
    }

    try {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        session_id($sid);

        if (!session_start()) {
            $errors++;
            continue;
        }

        // Проверяем наличие ключей.
        $keys = $_SESSION['chat_keys'] ?? null;

        if (is_array($keys) && !empty($keys)) {

            // Сохраняем весь массив ключей без изменений.
            $_SESSION['chat_keys'] = $keys;

            session_write_close();

            $count++;

        } else {

            session_write_close();

            // Удаляем неактуальную регистрацию сессии.
            $delete = $db->prepare("
                DELETE FROM monitor_chat_sessions
                WHERE user_id = ? AND session_id = ?
            ");

            $delete->execute([$userId, $sid]);

            $deleted++;
        }

    } catch (Throwable $e) {

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $errors++;

        error_log('[CHAT EXTEND KEYS] ' . $e->getMessage());
    }
}

echo date('Y-m-d H:i:s') . PHP_EOL;
echo "Обновлено сессий: {$count}" . PHP_EOL;
echo "Удалено неактуальных записей: {$deleted}" . PHP_EOL;
echo "Ошибок: {$errors}" . PHP_EOL;
