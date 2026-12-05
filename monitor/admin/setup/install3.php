<?php
declare(strict_types=1);

require __DIR__ . '/../../config.php';

try {
    $db = monitor_db();

    $db->exec("
        ALTER TABLE monitor_visitors
        ADD COLUMN user_status VARCHAR(255) NULL DEFAULT NULL
    ");

    echo "monitor_visitors: OK<br>";

    echo "<b>Установка завершена.</b>";

} catch (Throwable $e) {
    echo "Ошибка: " . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
}
