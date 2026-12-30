<?php
require_once __DIR__ . '/auth.php';
auth_require_login();
require_once __DIR__ . '/db_connect.php';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405); header('Allow: POST'); exit('Method Not Allowed');
}
$id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
$taskId = filter_input(INPUT_POST, 'task_id', FILTER_VALIDATE_INT);
if (!$id || $id < 1 || !$taskId || $taskId < 1) { http_response_code(400); exit('Thông tin kịch bản không hợp lệ.'); }
$stmt = $conn->prepare('DELETE FROM chi_tiet_kich_ban WHERE id = ? AND giaima_id = ?');
$stmt->bind_param('ii', $id, $taskId);
if ($stmt->execute()) { header('Location: view_scenarios.php?id=' . $taskId); exit; }
http_response_code(500); exit('Không thể xóa kịch bản.');
