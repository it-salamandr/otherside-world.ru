<?php
declare(strict_types=1);

require_once $_SERVER['DOCUMENT_ROOT'] . '/monitor/init.php';

header('Content-Type: text/plain; charset=utf-8');

try {
    $db = monitor_db();

    $sql = [
        "CREATE TABLE IF NOT EXISTS monitor_chat_keys (
            user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            key_check CHAR(64) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS monitor_chat_messages (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            sender_id BIGINT UNSIGNED NOT NULL,
            recipient_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            encrypted_text MEDIUMTEXT NOT NULL,
            iv VARCHAR(64) NOT NULL,
            auth_tag VARCHAR(64) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_chat_dialog (sender_id, recipient_id, id),
            INDEX idx_chat_recipient (recipient_id, id),
            INDEX idx_chat_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS monitor_chat_reads (
            user_id BIGINT UNSIGNED NOT NULL,
            dialog_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            last_read_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, dialog_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    ];

    foreach ($sql as $query) {
        $db->exec($query);
    }

    echo "Установка завершена.\n";
} catch (Throwable $e) {
    http_response_code(500);
    echo "Ошибка: " . $e->getMessage();
}