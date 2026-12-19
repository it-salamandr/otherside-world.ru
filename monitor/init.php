<?php
declare(strict_types=1);

/*
 * Единая PHP-инициализация мониторинга.
 * Создаёт посетителя и новый визит до выполнения основного кода страницы.
 * 
 * В php коды в начало вставить: 
 * require_once $_SERVER['DOCUMENT_ROOT'] . '/monitor/init.php';
 * 
 * 
 */

if (defined('MONITOR_PHP_INIT')) {
    return;
}

define('MONITOR_PHP_INIT', true);

/*
 * Сначала устанавливаем обработчики ошибок.
 */
require_once __DIR__ . '/detection_error.php';
require_once __DIR__ . '/config.php';

try {
    $db = monitor_db();

    /*
     * Получаем или создаём токен посетителя.
     */
    $token = (string)($_COOKIE[MONITOR_COOKIE_NAME] ?? '');
    $token = preg_match('/^[a-f0-9]{64}$/i', $token) ? strtolower($token) : '';

    if ($token === '') {
        $token = bin2hex(random_bytes(32));
    }

    $tokenHash = hash('sha256', $token);

    /*
     * Информация о браузере и устройстве.
     */
    $ua = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 1000, 'UTF-8');

    $browser = 'Unknown';
    if (stripos($ua, 'YaBrowser') !== false) $browser = 'Yandex Browser';
    elseif (stripos($ua, 'Edg/') !== false) $browser = 'Microsoft Edge';
    elseif (stripos($ua, 'OPR/') !== false) $browser = 'Opera';
    elseif (stripos($ua, 'Firefox/') !== false) $browser = 'Firefox';
    elseif (stripos($ua, 'Chrome/') !== false) $browser = 'Chrome';
    elseif (stripos($ua, 'Safari/') !== false) $browser = 'Safari';

    $os = 'Unknown';
    if (stripos($ua, 'Android') !== false) $os = 'Android';
    elseif (stripos($ua, 'iPhone') !== false || stripos($ua, 'iPad') !== false) $os = 'iOS';
    elseif (stripos($ua, 'Windows') !== false) $os = 'Windows';
    elseif (stripos($ua, 'Mac OS') !== false || stripos($ua, 'Macintosh') !== false) $os = 'macOS';
    elseif (stripos($ua, 'Linux') !== false) $os = 'Linux';

    $device = 'Desktop';
    if (preg_match('/Mobi|iPhone|iPod|Android/i', $ua)) {
        $device = 'Mobile';
    } elseif (preg_match('/iPad|Tablet/i', $ua)) {
        $device = 'Tablet';
    }

    /*
     * URL текущей страницы.
     */
    $https = (
        !empty($_SERVER['HTTPS']) &&
        strtolower((string)$_SERVER['HTTPS']) !== 'off'
    );

    $scheme = $https ? 'https' : 'http';
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');

    $url = $scheme . '://' . $host . $uri;
    $url = mb_substr($url, 0, 4000, 'UTF-8');

    $referer = mb_substr(
        (string)($_SERVER['HTTP_REFERER'] ?? ''),
        0,
        4000,
        'UTF-8'
    );

    $now = date('Y-m-d H:i:s');

    $ipHash = hash(
        'sha256',
        (string)($_SERVER['REMOTE_ADDR'] ?? '') . MONITOR_API_KEY
    );

    /*
     * Находим существующего посетителя.
     */
    $stmt = $db->prepare('
        SELECT id
        FROM monitor_visitors
        WHERE token_hash = ?
        LIMIT 1
    ');
    $stmt->execute([$tokenHash]);

    $visitorId = (int)($stmt->fetchColumn() ?: 0);

    if ($visitorId > 0) {
        $stmt = $db->prepare('
            UPDATE monitor_visitors
            SET user_agent = ?,
                browser = ?,
                os = ?,
                device = ?,
                last_activity = ?,
                last_url = ?,
                last_title = ?,
                ip_hash = ?
            WHERE id = ?
        ');

        $stmt->execute([
            $ua,
            $browser,
            $os,
            $device,
            $now,
            $url,
            '',
            $ipHash,
            $visitorId
        ]);
    } else {
        $stmt = $db->prepare('
            INSERT INTO monitor_visitors
            (
                token_hash,
                user_agent,
                browser,
                os,
                device,
                first_seen,
                last_activity,
                last_url,
                last_title,
                ip_hash
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');

        $stmt->execute([
            $tokenHash,
            $ua,
            $browser,
            $os,
            $device,
            $now,
            $now,
            $url,
            '',
            $ipHash
        ]);

        $visitorId = (int)$db->lastInsertId();
    }

    /*
     * Создаём новый визит именно для текущей PHP-страницы.
     */
    $stmt = $db->prepare('
        INSERT INTO monitor_visits
        (
            visitor_id,
            url,
            page_title,
            http_referer,
            started_at,
            last_ping
        )
        VALUES (?, ?, ?, ?, ?, ?)
    ');

    $stmt->execute([
        $visitorId,
        $url,
        '',
        $referer,
        $now,
        $now
    ]);

    $visitId = (int)$db->lastInsertId();

    /*
     * Устанавливаем cookies.
     */
    $cookieOptions = [
        'expires' => time() + MONITOR_COOKIE_DAYS * 86400,
        'path' => '/',
        'secure' => $https,
        'httponly' => false,
        'samesite' => 'Lax'
    ];

    if (!headers_sent()) {
        setcookie(MONITOR_COOKIE_NAME, $token, $cookieOptions);
        setcookie('om_visitor_id', (string)$visitorId, $cookieOptions);
        setcookie('om_visit_id', (string)$visitId, $cookieOptions);
    }

    /*
     * Обновляем суперглобальный массив для текущего PHP-запроса.
     * detection_error.php сможет использовать эти ID сразу.
     */
    $_COOKIE[MONITOR_COOKIE_NAME] = $token;
    $_COOKIE['om_visitor_id'] = (string)$visitorId;
    $_COOKIE['om_visit_id'] = (string)$visitId;

    $GLOBALS['DETECTION_VISITOR_ID'] = $visitorId;
    $GLOBALS['DETECTION_VISIT_ID'] = $visitId;

    $GLOBALS['MONITOR_VISITOR_ID'] = $visitorId;
    $GLOBALS['MONITOR_VISIT_ID'] = $visitId;
    $GLOBALS['MONITOR_TOKEN'] = $token;

} catch (Throwable $e) {
    if (function_exists('detection_error')) {
        detection_error(
            'Monitor PHP initialization failed: ' . $e->getMessage(),
            [
                'type' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ]
        );
    }
}