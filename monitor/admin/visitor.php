<?php
declare(strict_types=1);

require __DIR__ . '/auth.php';
admin_require_login();

header('Content-Type: application/json; charset=utf-8');

$TIME_OFFSET_HOURS = 7;

function display_time($value): string {
    global $TIME_OFFSET_HOURS;

    $value = (string)$value;

    if ($value === '') {
        return '';
    }

    try {
        $date = new DateTimeImmutable($value);

        if ($TIME_OFFSET_HOURS !== 0) {
            $date = $date->modify(($TIME_OFFSET_HOURS > 0 ? '+' : '') . $TIME_OFFSET_HOURS . ' hours');
        }

        $today = new DateTimeImmutable('today');
        $dateOnly = $date->format('Y-m-d');

        $days = (int)$today->diff(
            new DateTimeImmutable($dateOnly)
        )->format('%r%a');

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

foreach ($visits as &$visit) {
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