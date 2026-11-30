<?php
declare(strict_types=1);
require __DIR__ . '/auth.php';
admin_require_login();
header('Content-Type: application/json; charset=utf-8');
$id = (int)($_GET['id'] ?? 0);
$db = monitor_db();
$stmt = $db->prepare('SELECT id,url,page_title,started_at,last_ping,active_seconds,ended_at FROM monitor_visits WHERE visitor_id=? ORDER BY started_at DESC LIMIT 1000');
$stmt->execute([$id]);
echo json_encode(['visits' => $stmt->fetchAll()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
