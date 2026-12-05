<?php
declare(strict_types=1);
require __DIR__ . '/../../config.php';

try {
    $db = monitor_db();
    $db->exec("
        CREATE TABLE IF NOT EXISTS monitor_visitors (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            token_hash CHAR(64) NOT NULL,
            user_agent TEXT NULL,
            browser VARCHAR(100) NULL,
            os VARCHAR(100) NULL,
            device VARCHAR(50) NULL,
            first_seen DATETIME NOT NULL,
            last_activity DATETIME NOT NULL,
            last_url TEXT NULL,
            last_title VARCHAR(500) NULL,
            ip_hash CHAR(64) NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_token_hash (token_hash),
            KEY idx_last_activity (last_activity)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $db->exec("
        CREATE TABLE IF NOT EXISTS monitor_visits (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            visitor_id BIGINT UNSIGNED NOT NULL,
            url TEXT NOT NULL,
            page_title VARCHAR(500) NULL,
            started_at DATETIME NOT NULL,
            last_ping DATETIME NOT NULL,
            active_seconds INT UNSIGNED NOT NULL DEFAULT 0,
            ended_at DATETIME NULL,
            PRIMARY KEY (id),
            KEY idx_visitor_started (visitor_id, started_at),
            KEY idx_started (started_at),
            CONSTRAINT fk_monitor_visits_visitor
                FOREIGN KEY (visitor_id) REFERENCES monitor_visitors(id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    echo "Установка завершена. Удалите install.php с сервера.";
} catch (Throwable $e) {
    http_response_code(500);
    echo "Ошибка установки: " . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
}
