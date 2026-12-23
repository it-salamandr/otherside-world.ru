<?php
declare(strict_types=1);

require __DIR__ . '/auth.php';
admin_require_login();

header('Content-Type: application/json; charset=utf-8');

function display_time($value): string {
    global $TIME_OFFSET_HOURS;

    $value = (string)$value;

    if ($value === '') {
        return '';
    }

    try {
        $now = new DateTimeImmutable();
        $date = (new DateTimeImmutable($value))
            ->modify("+{$TIME_OFFSET_HOURS} hours");

        // Текущая дата с учётом смещения Владивостока.
        $today = $now->modify("+{$TIME_OFFSET_HOURS} hours")->format('Y-m-d');

        $dateOnly = $date->format('Y-m-d');

        $todayDate = new DateTimeImmutable($today);
        $visitDate = new DateTimeImmutable($dateOnly);

        $days = (int)$todayDate->diff($visitDate)->format('%r%a');

        if ($days === 0) {
            $label = 'Сегодня';
        } elseif ($days === -1) {
            $label = 'Вчера';
        } elseif ($days === -2) {
            $label = 'Позавчера';
        } elseif ($days >= -7 && $days <= -3) {
            $number = abs($days);
            $label = $number . ' ' . ($number <= 4 ? 'дня' : 'дней') . ' назад';
        } else {
            return $date->format('Y-m-d H:i:s');
        }

        return $label . ', ' . $date->format('H:i:s');

    } catch (Throwable $e) {
        return $value;
    }
}

$id = (int)($_GET['id'] ?? 0);
$botMode = (($_GET['bot'] ?? '') === '1');
$botUrl = trim((string)($_GET['url'] ?? ''));

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 10;

if ($botMode && $botUrl === '') {
    http_response_code(400);
    echo json_encode(['error' => 'Не указана страница']);
    exit;
}

if (!$botMode && $id <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'Некорректный ID посетителя']);
    exit;
}

$db = monitor_db();

/* История обращений ботов к странице */
/* История обращений ботов к странице */
if ($botMode) {

    $botMonthOnly = (($_GET['bot_month'] ?? '') === '1');

    // История из monitor_visits
    // + резервный последний URL из monitor_visitors,
    // если у посетителя нет записей в monitor_visits.
    $where = ['req.url = ?'];
    $params = [$botUrl];

    if ($botMonthOnly) {
        $monthStart = (new DateTimeImmutable('first day of this month 00:00:00'))
            ->modify("-{$TIME_OFFSET_HOURS} hours")
            ->format('Y-m-d H:i:s');

        $nextMonthStart = (new DateTimeImmutable('first day of next month 00:00:00'))
            ->modify("-{$TIME_OFFSET_HOURS} hours")
            ->format('Y-m-d H:i:s');

        $where[] = 'req.request_at >= ? AND req.request_at < ?';

        $params[] = $monthStart;
        $params[] = $nextMonthStart;
    }

    $whereSql = implode(' AND ', $where);

    $baseSql = "
        FROM (
            SELECT
                mv.id,
                mv.visitor_id,
                mv.url,
                mv.page_title,
                mv.http_referer,
                mv.started_at AS request_at,
                mv.started_at,
                mv.last_ping,
                mv.active_seconds
            FROM monitor_visits mv

            UNION ALL

            SELECT
                NULL AS id,
                v0.id AS visitor_id,
                v0.last_url AS url,
                v0.last_title AS page_title,
                NULL AS http_referer,
                v0.last_activity AS request_at,
                v0.last_activity AS started_at,
                v0.last_activity AS last_ping,
                0 AS active_seconds
            FROM monitor_visitors v0
            WHERE v0.last_url <> ''
              AND NOT EXISTS (
                  SELECT 1
                  FROM monitor_visits mv0
                  WHERE mv0.visitor_id = v0.id
              )
        ) req

        INNER JOIN monitor_visitors v
            ON v.id = req.visitor_id

        LEFT JOIN (
            SELECT
                visitor_id,
                COUNT(*) AS visits_count,
                COALESCE(SUM(active_seconds), 0) AS total_seconds
            FROM monitor_visits
            GROUP BY visitor_id
        ) s ON s.visitor_id = v.id

        WHERE {$whereSql}
          AND (
              COALESCE(s.visits_count, 0) = 0
              OR COALESCE(s.total_seconds, 0) = 0
          )
    ";

    // Общее количество обращений
    $stmt = $db->prepare("
        SELECT COUNT(*)
        {$baseSql}
    ");

    $stmt->execute($params);
    $total = (int)$stmt->fetchColumn();

    $totalPages = max(1, (int)ceil($total / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    // История запросов
    $stmt = $db->prepare("
        SELECT
            req.id,
            req.visitor_id,
            req.url,
            req.page_title,
            req.http_referer,
            req.started_at,
            req.last_ping,
            req.active_seconds,
            CONCAT_WS(
                ' · ',
                NULLIF(v.device, ''),
                NULLIF(v.os, ''),
                NULLIF(v.browser, '')
            ) AS browser_info
        {$baseSql}
        ORDER BY req.request_at DESC, req.id DESC
        LIMIT ? OFFSET ?
    ");

    $index = 1;

    foreach ($params as $param) {
        $stmt->bindValue($index++, $param, PDO::PARAM_STR);
    }

    $stmt->bindValue($index++, $perPage, PDO::PARAM_INT);
    $stmt->bindValue($index, $offset, PDO::PARAM_INT);

    $stmt->execute();
    $visits = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Форматирование времени и подготовка полей для интерфейса
    foreach ($visits as &$visit) {
        $visit['is_fallback'] = empty($visit['id']);

        $visit['last_ping_diff'] = 0;
        $visit['last_ping_time'] = strtotime($visit['last_ping'] ?? '') ?: 0;
        $visit['started_at_time'] = strtotime($visit['started_at'] ?? '') ?: 0;

        $visit['started_at'] = display_time($visit['started_at'] ?? '');
        $visit['last_ping'] = display_time($visit['last_ping'] ?? '');
    }
    unset($visit);

    echo json_encode([
        'bot_history' => true,
        'visits' => $visits,
        'page' => $page,
        'per_page' => $perPage,
        'total' => $total,
        'total_pages' => $totalPages
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    exit;
}

$stmt = $db->prepare('SELECT COUNT(*) FROM monitor_visits WHERE visitor_id = ?');
$stmt->execute([$id]);
$total = (int)$stmt->fetchColumn();

$totalPages = max(1, (int)ceil($total / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$stmt = $db->prepare('
    SELECT *
    FROM monitor_visits
    WHERE visitor_id = ?
    ORDER BY started_at DESC
    LIMIT ? OFFSET ?
');

$stmt->bindValue(1, $id, PDO::PARAM_INT);
$stmt->bindValue(2, $perPage, PDO::PARAM_INT);
$stmt->bindValue(3, $offset, PDO::PARAM_INT);
$stmt->execute();

$visits = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* Подсчёт ошибок конкретного визита. */
function monitor_get_visit_errors(int $visitorId, int $visitId): array
{
    $dir = dirname(__DIR__) . '/errors/' . $visitorId . '/' . $visitId;

    if (!is_dir($dir)) {
        return [];
    }

    $errors = [];

    foreach (glob($dir . '/*.json') ?: [] as $file) {
        $data = json_decode(file_get_contents($file), true);

        if (!is_array($data)) {
            continue;
        }

        $errors[] = [
            'date' => $data['incident_date'] ?? '',
            'type' => $data['type'] ?? '',
            'text' => $data['error_text'] ?? 'Текст ошибки отсутствует',
            'file' => $data['file'] ?? '',
            'line' => $data['line'] ?? '',
        ];
    }

    return $errors;
}

foreach ($visits as &$visit) {
    $visit['errors'] = monitor_get_visit_errors(
        $id,
        (int)($visit['id'] ?? 0)
    );
}
unset($visit);

foreach ($visits as &$visit) {

    $startedAt = strtotime($visit['started_at']);
    $lastPing = strtotime($visit['last_ping']);
    $activeSeconds = (int)$visit['active_seconds'];

    // Корректируем last_ping по фактическому времени активности.
    $actualSeconds = $lastPing - $startedAt;

    if ($activeSeconds > $actualSeconds) {
        $lastPing = $startedAt + $activeSeconds;

        // Сохраняем скорректированное время в московской временной зоне.
        $visit['last_ping'] = date('Y-m-d H:i:s', $lastPing);
    }

    $visit['last_ping_diff'] = time() - $lastPing;
    $visit['last_ping_time'] = $lastPing;
    $visit['started_at_time'] = $startedAt;

    $visit['started_at'] = display_time($visit['started_at']);
    $visit['last_ping'] = display_time($visit['last_ping']);
}
unset($visit);

echo json_encode([
    'visits' => $visits,
    'page' => $page,
    'per_page' => $perPage,
    'total' => $total,
    'total_pages' => $totalPages
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);