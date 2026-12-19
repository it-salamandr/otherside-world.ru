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
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 10;

if ($id <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'Некорректный ID посетителя']);
    exit;
}

$db = monitor_db();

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