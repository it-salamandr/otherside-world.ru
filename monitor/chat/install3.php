<?php
declare(strict_types=1);

require_once $_SERVER['DOCUMENT_ROOT'] . '/monitor/init.php';

header('Content-Type: text/plain; charset=utf-8');

try {
    $db = monitor_db();

    $db->exec("
        CREATE TABLE IF NOT EXISTS monitor_chat_notification_settings (
    user_id BIGINT UNSIGNED NOT NULL,

    new_users TINYINT(1) NOT NULL DEFAULT 0,
    public_messages TINYINT(1) NOT NULL DEFAULT 0,
    private_messages TINYINT(1) NOT NULL DEFAULT 0,

    last_new_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    last_public_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    last_private_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,

    last_sent_at DATETIME DEFAULT NULL,
    first_hour_mark TINYINT(1) NOT NULL DEFAULT 0,
    throttle_stage TINYINT UNSIGNED NOT NULL DEFAULT 0,
    locked_until DATETIME DEFAULT NULL,

    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (user_id),
    INDEX idx_notification_locked (locked_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    echo "OK: monitor_chat_sessions создана или уже существует.\n";

} catch (Throwable $e) {
    http_response_code(500);
    error_log('[CHAT INSTALL2] ' . $e->getMessage());

    echo "ERROR: " . $e->getMessage() . "\n";
}