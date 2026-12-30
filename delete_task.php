<?php
require_once __DIR__ . '/auth.php';
auth_require_login();
require_once __DIR__ . '/db_connect.php';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405); header('Allow: POST'); exit('Method Not Allowed');
}
$id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
if (!$id || $id < 1) { http_response_code(400); exit('ID nhiệm vụ không hợp lệ.'); }
try {
    $conn->begin_transaction();
    $child = $conn->prepare('DELETE FROM chi_tiet_kich_ban WHERE giaima_id = ?');
    $child->bind_param('i', $id); $child->execute();
    $parent = $conn->prepare('DELETE FROM testgiaima WHERE id = ?');
    $parent->bind_param('i', $id); $parent->execute();
    $conn->commit();
    header('Location: index.php'); exit;
} catch (Throwable $e) {
    $conn->rollback(); error_log('Delete task failed: ' . $e->getMessage());
    http_response_code(500); exit('Không thể xóa nhiệm vụ. Vui lòng thử lại.');
}
