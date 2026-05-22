<?php
if (empty($_SERVER['HTTP_X_REQUESTED_WITH']) ||
    strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) !== 'xmlhttprequest') {
    http_response_code(403);
    exit('Forbidden');
}

session_start();

if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Unauthenticated']);
    exit;
}

require_once __DIR__ . '/../config/database.php';

$db      = (new Database())->getConnection();
$user_id = (int) $_SESSION['user_id'];

$stmt = $db->prepare("
    SELECT COUNT(*)
    FROM announcement_recipients ar
    JOIN announcements a ON ar.announcement_id = a.id
    WHERE ar.user_id = ? AND ar.is_read = 0 AND a.is_active = 1
");
$stmt->execute([$user_id]);
$unread_count = (int) $stmt->fetchColumn();

header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate');

echo json_encode(['unread_count' => $unread_count]);