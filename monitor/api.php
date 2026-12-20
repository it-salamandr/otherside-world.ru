<?php
declare(strict_types=1);

require __DIR__ . '/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    monitor_json(['ok' => false, 'error' => 'POST required'], 405);
}

$key = $_SERVER['HTTP_X_MONITOR_KEY'] ?? ($_GET['key'] ?? '');

if (!hash_equals(MONITOR_API_KEY, (string)$key)) {
    monitor_json(['ok' => false, 'error' => 'Unauthorized'], 403);
}

$data = json_decode(file_get_contents('php://input') ?: '', true);

if (!is_array($data)) {
    monitor_json(['ok' => false, 'error' => 'Invalid JSON'], 400);
}

function monitor_clean($value, int $max = 2000): string
{
    return mb_substr(trim((string)($value ?? '')), 0, $max, 'UTF-8');
}

function monitor_url($value): string
{
    return mb_substr(trim((string)($value ?? '')), 0, 4000, 'UTF-8');
}

function visitor_id_by_token(PDO $db, string $tokenHash): int
{
    $stmt = $db->prepare(
        'SELECT id FROM monitor_visitors WHERE token_hash = ? LIMIT 1'
    );
    $stmt->execute([$tokenHash]);

    return (int)($stmt->fetchColumn() ?: 0);
}

try {
    $db = monitor_db();

    $action = monitor_clean($data['action'] ?? '', 20);

    $token = preg_replace('/[^a-f0-9]/i', '', (string)($data['token'] ?? ''));

    if (strlen($token) !== 64) {
        monitor_json(['ok' => false, 'error' => 'Invalid token'], 400);
    }

    $token = strtolower($token);
    $tokenHash = hash('sha256', $token);
    $now = date('Y-m-d H:i:s');

    $url = monitor_url($data['url'] ?? '');
    $title = monitor_clean($data['title'] ?? '', 500);

    /*
     * IDENTIFY
     * Находит или создаёт посетителя.
     * Для существующего посетителя не меняет последнюю страницу:
     * страницу и визит фиксируют start/resume/ping.
     */
    if ($action === 'identify') {
        $visitorId = visitor_id_by_token($db, $tokenHash);

        $ua = monitor_clean($_SERVER['HTTP_USER_AGENT'] ?? '', 1000);
        $browser = monitor_clean($data['browser'] ?? 'Unknown', 100);
        $os = monitor_clean($data['os'] ?? 'Unknown', 100);
        $device = monitor_clean($data['device'] ?? 'Unknown', 50);

        $ipHash = hash(
            'sha256',
            (string)($_SERVER['REMOTE_ADDR'] ?? '') . MONITOR_API_KEY
        );

        if ($visitorId > 0) {
            $stmt = $db->prepare('
                UPDATE monitor_visitors
                SET user_agent = ?,
                    browser = ?,
                    os = ?,
                    device = ?,
                    ip_hash = ?
                WHERE id = ?
            ');

            $stmt->execute([
                $ua,
                $browser,
                $os,
                $device,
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
            'samesite' => 'Lax'
        ]);

        monitor_json([
            'ok' => true,
            'visitor_id' => $visitorId,
            'token' => $token
        ]);
    }

    $visitorId = visitor_id_by_token($db, $tokenHash);

    if (!$visitorId) {
        monitor_json(['ok' => false, 'error' => 'Unknown visitor'], 401);
    }

    /*
     * RESUME
     * Проверяет, что PHP init создал визит именно для текущей страницы.
     * Старые cookies от предыдущей страницы не принимаются.
     */
    if ($action === 'resume') {
        $visitId = (int)($data['visit_id'] ?? 0);

        if ($visitId <= 0 || $url === '') {
            monitor_json(['ok' => false, 'error' => 'Invalid visit'], 400);
        }

        $stmt = $db->prepare('
            SELECT id
            FROM monitor_visits
            WHERE id = ?
              AND visitor_id = ?
              AND url = ?
              AND ended_at IS NULL
            LIMIT 1
        ');

        $stmt->execute([$visitId, $visitorId, $url]);

        if (!$stmt->fetchColumn()) {
            monitor_json(['ok' => false, 'error' => 'Visit not found'], 404);
        }

        $stmt = $db->prepare('
            UPDATE monitor_visitors
            SET last_activity = ?,
                last_url = ?,
                last_title = ?
            WHERE id = ?
        ');

        $stmt->execute([$now, $url, $title, $visitorId]);

        monitor_json([
            'ok' => true,
            'visitor_id' => $visitorId,
            'visit_id' => $visitId
        ]);
    }

    /*
     * START
     * Создаёт визит для страниц без PHP init и для SPA.
     */
    if ($action === 'start') {
        if ($url === '') {
            monitor_json(['ok' => false, 'error' => 'Empty URL'], 400);
        }

        $referer = monitor_url($data['http_referer'] ?? '');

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
            SET last_activity = ?,
                last_url = ?,
                last_title = ?
            WHERE id = ?
        ');

        $stmt->execute([$now, $url, $title, $visitorId]);

        monitor_json([
            'ok' => true,
            'visitor_id' => $visitorId,
            'visit_id' => $visitId
        ]);
    }

    /*
     * PING / END
     */
    if ($action === 'ping' || $action === 'end') {
        $visitId = (int)($data['visit_id'] ?? 0);

        if ($visitId <= 0) {
            monitor_json(['ok' => false, 'error' => 'Invalid visit'], 400);
        }

        $active = max(
            0,
            min(60, (int)($data['active_seconds'] ?? 0))
        );

        $stmt = $db->prepare('
            SELECT id
            FROM monitor_visits
            WHERE id = ?
              AND visitor_id = ?
            LIMIT 1
        ');

        $stmt->execute([$visitId, $visitorId]);

        if (!$stmt->fetchColumn()) {
            monitor_json(['ok' => false, 'error' => 'Visit not found'], 404);
        }

        if ($action === 'ping') {
            $stmt = $db->prepare('
                UPDATE monitor_visits
                SET active_seconds = active_seconds + ?,
                    last_ping = ?,
                    url = ?,
                    page_title = ?
                WHERE id = ? AND visitor_id = ?
            ');

            $stmt->execute([
                $active,
                $now,
                $url,
                $title,
                $visitId,
                $visitorId
            ]);
        } else {
            $stmt = $db->prepare('
                UPDATE monitor_visits
                SET active_seconds = active_seconds + ?,
                    last_ping = ?,
                    ended_at = ?,
                    url = ?,
                    page_title = ?
                WHERE id = ? AND visitor_id = ?
                  AND ended_at IS NULL
            ');

            $stmt->execute([
                $active,
                $now,
                $now,
                $url,
                $title,
                $visitId,
                $visitorId
            ]);
        }

        $stmt = $db->prepare('
            UPDATE monitor_visitors
            SET last_activity = ?,
                last_url = ?,
                last_title = ?
            WHERE id = ?
        ');

        $stmt->execute([$now, $url, $title, $visitorId]);

        monitor_json(['ok' => true]);
    }

    monitor_json(['ok' => false, 'error' => 'Unknown action'], 400);

} catch (Throwable $e) {
    monitor_json([
        'ok' => false,
        'error' => 'Server error'
    ], 500);
}