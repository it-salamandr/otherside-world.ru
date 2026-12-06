<?php
declare(strict_types=1);

require __DIR__ . '/../../config.php';

try {
    $db = monitor_db();

    $db->exec("
        ALTER TABLE monitor_visitors
        ADD COLUMN user_email VARCHAR(255) NULL DEFAULT NULL,
        ADD COLUMN user_email_code CHAR(4) NULL DEFAULT NULL
    ");

    echo "monitor_visitors: OK<br>";

    echo "<b>Установка завершена.</b>";

} catch (Throwable $e) {
    echo "Ошибка: " . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
}