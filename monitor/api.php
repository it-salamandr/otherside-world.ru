<?php
declare(strict_types=1);
require __DIR__ . '/config.php';

/*
 * API специально не использует cookie как единственный идентификатор:
 * локальные file:// страницы и Android WebView могут блокировать cross-site cookies.
 * JS передаёт случайный токен из localStorage, а PHP дополнительно выставляет cookie
 * на домене otherside-world.ru.
 */

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if ($origin === 'null') {
    header('Access-Control-Allow-Origin: null');
    header('Access-Control-Allow-Credentials: true');
    header('Vary: Origin');
} elseif ($origin !== '') {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Credentials: true');
    header('Vary: Origin');
} else {
    header('Access-Control-Allow-Origin: *');
}

header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Monitor-Key');
header('Access-Control-Max-Age: 86400');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    monitor_json(['ok' => false, 'error' => 'POST required'], 405);
}

$key = $_SERVER['HTTP_X_MONITOR_KEY'] ?? ($_GET['key'] ?? '');

if (!hash_equals(MONITOR_API_KEY, $key)) {
    monitor_json(['ok' => false, 'error' => 'Unauthorized'], 403);
}

$raw = file_get_contents('php://input');
$data = json_decode($raw ?: '', true);

if (!is_array($data)) {
    monitor_json(['ok' => false, 'error' => 'Invalid JSON'], 400);
}

function clean_text($value, int $max = 2000): string {
    $s = trim((string)($value ?? ''));
    return mb_substr($s, 0, $max, 'UTF-8');
}

function valid_url(string $url): string {
    if ($url === '') return '';
    return mb_substr($url, 0, 4000, 'UTF-8');
}

try {
    $db = monitor_db();

    $action = clean_text($data['action'] ?? '', 20);

    $token = preg_replace('/[^a-f0-9]/', '', (string)($data['token'] ?? ''));

    if (strlen($token) !== 64) {
        $token = bin2hex(random_bytes(32));
    }

    $tokenHash = hash('sha256', $token);
    $now = date('Y-m-d H:i:s');

    /*
     * IDENTIFY
     */
    if ($action === 'identify') {

        $stmt = $db->prepare('SELECT id FROM monitor_visitors WHERE token_hash = ? LIMIT 1');
        $stmt->execute([$tokenHash]);

        $visitorId = (int)($stmt->fetchColumn() ?: 0);

        $ua = clean_text($_SERVER['HTTP_USER_AGENT'] ?? '', 1000);
        $browser = clean_text($data['browser'] ?? 'Unknown', 100);
        $os = clean_text($data['os'] ?? 'Unknown', 100);
        $device = clean_text($data['device'] ?? 'Unknown', 50);

        $url = valid_url(clean_text($data['url'] ?? '', 4000));
        $title = clean_text($data['title'] ?? '', 500);

        $ipHash = hash(
            'sha256',
            (string)($_SERVER['REMOTE_ADDR'] ?? '') . MONITOR_API_KEY
        );

        // Определение поисковых роботов и парсеров
        if ($browser == 'Unknown') {

            $botPatterns = [
                'GoogleBot' => 'Googlebot|Google-InspectionTool|GoogleOther',
                'YandexBot' => 'YandexBot|YandexImages|YandexVideo|YandexAccessibilityBot',
                'BingBot' => 'bingbot|BingPreview',
                'BaiduBot' => 'Baiduspider',
                'DuckDuckBot' => 'DuckDuckBot',
                'AppleBot' => 'Applebot',
                'AhrefsBot' => 'AhrefsBot',
                'SemrushBot' => 'SemrushBot',
                'MJ12Bot' => 'MJ12bot',
                'ScreamingFrog' => 'Screaming Frog',
                'PetalBot' => 'PetalBot',
                'FacebookBot' => 'facebookexternalhit|Facebot',
                'TelegramBot' => 'TelegramBot',
                'TwitterBot' => 'Twitterbot',
                'LinkedInBot' => 'LinkedInBot',
                'DiscordBot' => 'Discordbot',
                'PinterestBot' => 'Pinterestbot',
                'Bytespider' => 'Bytespider',
                'DotBot' => 'DotBot',
                'MegaIndex' => 'MegaIndex',
                'Scrapy' => 'Scrapy',
                'PythonBot' => 'python-requests|Python-urllib|aiohttp',
                'Curl' => 'curl/',
                'Wget' => 'Wget/',
                'HeadlessChrome' => 'HeadlessChrome',
                'PhantomJS' => 'PhantomJS',
                'Puppeteer' => 'Puppeteer',
                'Playwright' => 'Playwright',
                'Selenium' => 'Selenium|webdriver'
            ];

            foreach ($botPatterns as $botName => $pattern) {
                if (preg_match('~' . $pattern . '~i', $ua)) {
                    $browser = $botName;
                    break;
                }
            }
        }

        if ($visitorId > 0) {

            $stmt = $db->prepare('
                UPDATE monitor_visitors
                SET user_agent=?,
                    browser=?,
                    os=?,
                    device=?,
                    last_activity=?,
                    last_url=?,
                    last_title=?,
                    ip_hash=?
                WHERE id=?
            ');

            $stmt->execute([
                $ua,
                $browser,
                $os,
                $device,
                $now,
                $url,
                $title,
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
                $title,
                $ipHash
            ]);

            $visitorId = (int)$db->lastInsertId();
        }

        setcookie(MONITOR_COOKIE_NAME, $token, [
            'expires' => time() + MONITOR_COOKIE_DAYS * 86400,
            'path' => '/',
            'secure' => true,
            'httponly' => false,
            'samesite' => 'None'
        ]);

        monitor_json([
            'ok' => true,
            'visitor_id' => $visitorId,
            'token' => $token
        ]);
    }

    /*
     * START
     */
    if ($action === 'start') {

        $visitorId = visitor_id_by_token($db, $tokenHash);

        if (!$visitorId) {
            monitor_json(['ok' => false, 'error' => 'Unknown visitor'], 401);
        }

        $url = valid_url(clean_text($data['url'] ?? '', 4000));
        $title = clean_text($data['title'] ?? '', 500);

        // HTTP_REFERER страницы, с которой пришёл посетитель
        $referer = valid_url(clean_text($data['http_referer'] ?? '', 4000));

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
            $title,
            $referer,
            $now,
            $now
        ]);

        $visitId = (int)$db->lastInsertId();

        $stmt = $db->prepare('
            UPDATE monitor_visitors
            SET last_activity=?,
                last_url=?,
                last_title=?
            WHERE id=?
        ');

        $stmt->execute([
            $now,
            $url,
            $title,
            $visitorId
        ]);

        monitor_json([
            'ok' => true,
            'visit_id' => $visitId
        ]);
    }

    /*
     * PING / END
     */
    if ($action === 'ping' || $action === 'end') {

        $visitorId = visitor_id_by_token($db, $tokenHash);
        $visitId = (int)($data['visit_id'] ?? 0);

        if (!$visitorId || !$visitId) {
            monitor_json(['ok' => false, 'error' => 'Invalid visitor or visit'], 400);
        }

        $stmt = $db->prepare('
            SELECT id
            FROM monitor_visits
            WHERE id=? AND visitor_id=?
        ');

        $stmt->execute([$visitId, $visitorId]);

        if (!$stmt->fetchColumn()) {
            monitor_json(['ok' => false, 'error' => 'Visit not found'], 404);
        }

        $active = max(0, min(60, (int)($data['active_seconds'] ?? 0)));

        if ($action === 'ping') {

            $stmt = $db->prepare('
                UPDATE monitor_visits
                SET active_seconds=active_seconds+?,
                    last_ping=?
                WHERE id=? AND visitor_id=?
            ');

            $stmt->execute([
                $active,
                $now,
                $visitId,
                $visitorId
            ]);

        } else {

            $stmt = $db->prepare('
                UPDATE monitor_visits
                SET active_seconds=active_seconds+?,
                    last_ping=?,
                    ended_at=?
                WHERE id=? AND visitor_id=?
            ');

            $stmt->execute([
                $active,
                $now,
                $now,
                $visitId,
                $visitorId
            ]);
        }

        $url = valid_url(clean_text($data['url'] ?? '', 4000));
        $title = clean_text($data['title'] ?? '', 500);

        $stmt = $db->prepare('
            UPDATE monitor_visitors
            SET last_activity=?,
                last_url=?,
                last_title=?
            WHERE id=?
        ');

        $stmt->execute([
            $now,
            $url,
            $title,
            $visitorId
        ]);

        monitor_json(['ok' => true]);
    }

    monitor_json(['ok' => false, 'error' => 'Unknown action'], 400);

} catch (Throwable $e) {

    monitor_json([
        'ok' => false,
        'error' => 'Server error'
    ], 500);
}

function visitor_id_by_token(PDO $db, string $tokenHash): int {

    $stmt = $db->prepare('
        SELECT id
        FROM monitor_visitors
        WHERE token_hash=?
        LIMIT 1
    ');

    $stmt->execute([$tokenHash]);

    return (int)($stmt->fetchColumn() ?: 0);
}
