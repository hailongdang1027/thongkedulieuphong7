<?php
// Tải file đính kèm của tab KH – BC – CV. File nằm trong uploads_cvkhbc (bị chặn truy cập trực tiếp),
// chỉ tải được qua trang này, luôn ở dạng "tải về" (attachment), không bao giờ được chạy trên máy chủ.
require_once __DIR__ . '/auth.php';
auth_require_login();
require_once __DIR__ . '/db_connect.php';
$conn->set_charset('utf8mb4');
$id = intval($_GET['id'] ?? 0);
$s = $conn->prepare("SELECT file_goc, file_luu FROM cvkhbc WHERE id = ?");
$s->bind_param('i', $id); $s->execute();
$r = $s->get_result()->fetch_assoc();
$conn->close();

$path = $r ? __DIR__ . '/uploads_cvkhbc/' . $r['file_luu'] : '';
if (!$r || !$r['file_luu'] || !preg_match('/^[a-f0-9]{32}\.[a-z0-9]{2,5}$/', $r['file_luu']) || !is_file($path)) {
  http_response_code(404);
  exit('Không tìm thấy file.');
}
while (ob_get_level()) ob_end_clean();
$ten = $r['file_goc'] ?: $r['file_luu'];
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . addcslashes(preg_replace('/[^\x20-\x7E]/', '_', $ten), '"\\') . '"; filename*=UTF-8\'\'' . rawurlencode($ten));
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($path);
