<?php
// Chạy DUY NHẤT qua PHP CLI: php create_admin.php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Not Found');
}
require_once __DIR__ . '/db_connect.php';
$conn->set_charset('utf8mb4');
$conn->query("CREATE TABLE IF NOT EXISTS auth_users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(100) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    last_login_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$conn->query("CREATE TABLE IF NOT EXISTS auth_login_attempts (
    ip_hash CHAR(64) NOT NULL PRIMARY KEY,
    attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    window_started DATETIME NOT NULL,
    locked_until DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

echo "=== TẠO TÀI KHOẢN ĐĂNG NHẬP GIAIMA ===\n";
echo "Tên tài khoản (3-100 ký tự): ";
$username = trim((string)fgets(STDIN));
if (!preg_match('/^[\pL\pN._-]{3,100}$/u', $username)) {
    fwrite(STDERR, "Tên tài khoản không hợp lệ. Chỉ dùng chữ, số, dấu chấm, gạch dưới hoặc gạch ngang.\n");
    exit(1);
}
$check = $conn->prepare('SELECT id FROM auth_users WHERE username = ? LIMIT 1');
$check->bind_param('s', $username); $check->execute();
if ($check->get_result()->fetch_assoc()) {
    fwrite(STDERR, "Tài khoản đã tồn tại.\n"); exit(1);
}
echo "Mật khẩu (ít nhất 12 ký tự): ";
$password = rtrim((string)fgets(STDIN), "\r\n");
if (strlen($password) < 12 || strlen($password) > 1024) {
    fwrite(STDERR, "Mật khẩu phải có ít nhất 12 ký tự và không vượt quá 1024 byte.\n"); exit(1);
}
echo "Nhập lại mật khẩu: ";
$confirm = rtrim((string)fgets(STDIN), "\r\n");
if (!hash_equals($password, $confirm)) {
    fwrite(STDERR, "Hai mật khẩu không khớp.\n"); exit(1);
}
$hash = password_hash($password, PASSWORD_DEFAULT);
$stmt = $conn->prepare('INSERT INTO auth_users (username, password_hash) VALUES (?, ?)');
$stmt->bind_param('ss', $username, $hash);
if (!$stmt->execute()) { fwrite(STDERR, "Không tạo được tài khoản.\n"); exit(1); }
echo "Đã tạo tài khoản: {$username}\nMật khẩu đã được băm trước khi lưu vào MySQL.\n";
echo "Vì lý do an toàn, hãy xóa create_admin.php khỏi máy chủ sau khi tạo xong tài khoản.\n";
