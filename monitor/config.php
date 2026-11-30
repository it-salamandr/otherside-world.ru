<?php
declare(strict_types=1);

/*
 * Настройки мониторинга.
 * Заполните параметры MySQL и задайте собственный пароль администратора.
 */
define('MONITOR_DB_HOST', 'localhost');
define('MONITOR_DB_NAME', 'ИМЯ_БАЗЫ');
define('MONITOR_DB_USER', 'ПОЛЬЗОВАТЕЛЬ_БД');
define('MONITOR_DB_PASS', 'ПАРОЛЬ_БД');

define('MONITOR_ADMIN_USER', 'admin');
/* Сгенерируйте хеш командой: php -r "echo password_hash('ВАШ_ПАРОЛЬ', PASSWORD_DEFAULT), PHP_EOL;" */
define('MONITOR_ADMIN_PASSWORD_HASH', 'ВСТАВЬТЕ_СЮДА_PASSWORD_HASH');

define('MONITOR_COOKIE_NAME', 'om_visitor');
define('MONITOR_COOKIE_DAYS', 365);
define('MONITOR_ACTIVE_WINDOW', 60); // секунды после последнего действия пользователя
define('MONITOR_API_KEY', 'ЗАМЕНИТЕ_НА_ДЛИННЫЙ_СЛУЧАЙНЫЙ_КЛЮЧ');

function monitor_db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $dsn = 'mysql:host=' . MONITOR_DB_HOST . ';dbname=' . MONITOR_DB_NAME . ';charset=utf8mb4';
    $pdo = new PDO($dsn, MONITOR_DB_USER, MONITOR_DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

function monitor_json(array $data, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
