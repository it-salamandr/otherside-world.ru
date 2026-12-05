<?php
declare(strict_types=1);

require __DIR__ . '/../../config.php';

try {
    $db = monitor_db();

    $db->exec("
        ALTER TABLE monitor_visitors
        ADD COLUMN user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        ADD COLUMN user_name VARCHAR(255) NULL DEFAULT NULL
    ");

    echo "monitor_visitors: OK<br>";

    $db->exec("
        ALTER TABLE monitor_visits
        ADD COLUMN http_referer TEXT NULL
    ");

    echo "monitor_visits: OK<br>";

    echo "<b>Установка завершена.</b>";

} catch (Throwable $e) {
    echo "Ошибка: " . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
}
