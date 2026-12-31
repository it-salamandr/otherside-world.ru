<?php
declare(strict_types=1);

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

$allowedOrigins = [
    'https://otherside-world.ru',
    'null'
];

if (in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Credentials: true');
    header('Vary: Origin');
}

header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Monitor-Key');
header('Access-Control-Max-Age: 86400');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/*
 * Настройки мониторинга.
 * Заполните параметры MySQL и задайте собственный пароль администратора.
 */
define('MONITOR_DB_HOST', 'localhost');
define('MONITOR_DB_NAME', 'g91465nk_monitor');
define('MONITOR_DB_USER', 'g91465nk_monitor');
define('MONITOR_DB_PASS', 'e0K!8CXTHGAy');

// Количество часов, которое прибавляется ко всему отображаемому времени.
$TIME_OFFSET_HOURS = 7;

define('MONITOR_ADMIN_USER', 'admin');
/* Сгенерируйте хеш командой: php -r "echo password_hash('ВАШ_ПАРОЛЬ', PASSWORD_DEFAULT), PHP_EOL;"*/
define('MONITOR_ADMIN_PASSWORD_HASH', '$2y$10$cZfR343CWoCHss8ofxIy8uf/NxCx1TefKaBut9vzxYueUf4oXlmri');

define('MONITOR_COOKIE_NAME', 'om_visitor');
define('MONITOR_COOKIE_DAYS', 365);
define('MONITOR_ACTIVE_WINDOW', 60); // секунды после последнего действия пользователя
define('MONITOR_API_KEY', 'NxCx1TefKaBut9vzxYuNxCx1TefKaBut9vzxYueUf4oXlmri');

// WEB SESSION SETTINGS
ini_set('session.save_path', '/tmp/php_sess/sites/66708');
ini_set('session.name', 'PHPSESSID');
ini_set('session.serialize_handler', 'php');
ini_set('session.save_handler', 'files');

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
