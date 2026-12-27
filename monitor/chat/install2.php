<?php
declare(strict_types=1);

require_once $_SERVER['DOCUMENT_ROOT'] . '/monitor/init.php';

header('Content-Type: text/plain; charset=utf-8');

try {
    $db = monitor_db();

    $db->exec("
        CREATE TABLE IF NOT EXISTS monitor_chat_sessions (
            user_id BIGINT UNSIGNED NOT NULL,
            session_id VARCHAR(128) NOT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                ON UPDATE CURRENT_TIMESTAMP,

            PRIMARY KEY (user_id, session_id),
            INDEX idx_chat_session_updated (updated_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    echo "OK: monitor_chat_sessions создана или уже существует.\n";

} catch (Throwable $e) {
    http_response_code(500);
    error_log('[CHAT INSTALL2] ' . $e->getMessage());

    echo "ERROR: " . $e->getMessage() . "\n";
}