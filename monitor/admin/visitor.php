<?php
declare(strict_types=1);

require __DIR__ . '/auth.php';
admin_require_login();

header('Content-Type: application/json; charset=utf-8');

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

echo json_encode([
    'visits' => $stmt->fetchAll(PDO::FETCH_ASSOC),
    'page' => $page,
    'per_page' => $perPage,
    'total' => $total,
    'total_pages' => $totalPages
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);