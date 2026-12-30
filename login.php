<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/db_connect.php';

if (!empty($_SESSION['auth_user_id'])) {
    header('Location: index.php');
    exit;
}

$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $username = trim((string)($_POST['tai_khoan'] ?? ''));
    $password = (string)($_POST['mat_khau'] ?? '');
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $ipHash = hash('sha256', $ip);

    if ($username === '' || $password === '' || strlen($username) > 100 || strlen($password) > 1024) {
        $error = 'Thông tin đăng nhập không chính xác hoặc tài khoản đang tạm khóa.';
    } else {
        try {
            $lock = $conn->prepare('SELECT attempts, window_started, locked_until FROM auth_login_attempts WHERE ip_hash = ? LIMIT 1');
            $lock->bind_param('s', $ipHash);
            $lock->execute();
            $attemptRow = $lock->get_result()->fetch_assoc();
            $isLocked = $attemptRow && !empty($attemptRow['locked_until']) && strtotime($attemptRow['locked_until']) > time();

            $stmt = $conn->prepare('SELECT id, username, password_hash, is_active FROM auth_users WHERE username = ? LIMIT 1');
            $stmt->bind_param('s', $username);
            $stmt->execute();
            $user = $stmt->get_result()->fetch_assoc();

            // Hash giả để giảm khác biệt thời gian phản hồi khi tài khoản không tồn tại.
            $dummyHash = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
            $hashToCheck = $user ? $user['password_hash'] : $dummyHash;
            $passwordOk = password_verify($password, $hashToCheck);

            if (!$isLocked && $user && (int)$user['is_active'] === 1 && $passwordOk) {
                $conn->query("DELETE FROM auth_login_attempts WHERE ip_hash = '" . $conn->real_escape_string($ipHash) . "'");
                if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
                    $newHash = password_hash($password, PASSWORD_DEFAULT);
                    $up = $conn->prepare('UPDATE auth_users SET password_hash = ? WHERE id = ?');
                    $up->bind_param('si', $newHash, $user['id']);
                    $up->execute();
                }
                $up = $conn->prepare('UPDATE auth_users SET last_login_at = NOW() WHERE id = ?');
                $up->bind_param('i', $user['id']);
                $up->execute();
                auth_login_user($user);

                $next = (string)($_GET['next'] ?? 'index.php');
                // Chỉ cho phép chuyển hướng tới tên file trong chính thư mục ứng dụng.
                if (!preg_match('/^[a-zA-Z0-9_-]+\.php$/', $next) || in_array($next, ['login.php', 'logout.php', 'create_admin.php'], true)) {
                    $next = 'index.php';
                }
                header('Location: ' . $next);
                exit;
            }

            // Ghi nhận lỗi theo IP: tối đa 5 lần trong cửa sổ 15 phút, sau đó khóa 15 phút.
            $attempts = 1;
            $windowStart = time();
            if ($attemptRow && strtotime($attemptRow['window_started']) > time() - 900) {
                $attempts = (int)$attemptRow['attempts'] + 1;
                $windowStart = strtotime($attemptRow['window_started']);
            }
            $lockedUntil = $attempts >= 5 ? date('Y-m-d H:i:s', time() + 900) : null;
            if ($attemptRow) {
                $up = $conn->prepare('UPDATE auth_login_attempts SET attempts = ?, window_started = FROM_UNIXTIME(?), locked_until = ? WHERE ip_hash = ?');
                $up->bind_param('iiss', $attempts, $windowStart, $lockedUntil, $ipHash);
            } else {
                $up = $conn->prepare('INSERT INTO auth_login_attempts (ip_hash, attempts, window_started, locked_until) VALUES (?, ?, NOW(), ?)');
                $up->bind_param('sis', $ipHash, $attempts, $lockedUntil);
            }
            $up->execute();
            $error = 'Thông tin đăng nhập không chính xác hoặc tài khoản đang tạm khóa.';
        } catch (Throwable $e) {
            error_log('Login error: ' . $e->getMessage());
            $error = 'Không thể xác thực lúc này. Vui lòng thử lại sau.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Đăng nhập - Quản lý giải mã</title>
  <style>
    *{box-sizing:border-box}body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;background:linear-gradient(135deg,#0f172a,#1e1b4b,#0f172a);font-family:Arial,sans-serif;color:#1f2937}
    .wrap{width:100%;max-width:420px}.brand{text-align:center;color:#fff;margin-bottom:24px}.logo{width:76px;height:76px;margin:0 auto 16px;border-radius:50%;display:grid;place-items:center;background:#4f46e5;color:white;font-size:24px;font-weight:800;box-shadow:0 10px 30px #0005}.brand h1{font-size:25px;margin:0}.brand p{color:#cbd5e1;margin:9px 0 0;font-size:14px}
    .panel{background:#fff;padding:30px;border-radius:18px;box-shadow:0 24px 60px #0005}.field{margin-bottom:18px}.field label{display:block;font-size:14px;font-weight:600;margin-bottom:7px}.field input{width:100%;padding:12px 13px;border:1px solid #cbd5e1;border-radius:9px;font-size:15px;outline:none}.field input:focus{border-color:#4f46e5;box-shadow:0 0 0 3px #4f46e522}.submit{width:100%;border:0;border-radius:9px;background:#4f46e5;color:#fff;font-weight:700;font-size:15px;padding:13px;cursor:pointer}.submit:hover{background:#4338ca}.error{padding:11px 13px;background:#fef2f2;color:#b91c1c;border-radius:8px;font-size:13px;margin-bottom:16px}.foot{text-align:center;color:#94a3b8;font-size:12px;margin-top:18px}
  </style>
</head>
<body>
  <main class="wrap">
    <header class="brand"><div class="logo">BCA</div><h1>Đăng nhập hệ thống</h1><p>Quản lý giải mã</p></header>
    <section class="panel">
      <form method="POST" action="login.php<?= isset($_GET['next']) ? '?next=' . rawurlencode((string)$_GET['next']) : '' ?>" autocomplete="on">
        <?= auth_csrf_field() ?>
        <div class="field"><label for="tai_khoan">Tài khoản</label><input id="tai_khoan" name="tai_khoan" type="text" maxlength="100" autocomplete="username" required autofocus></div>
        <div class="field"><label for="mat_khau">Mật khẩu</label><input id="mat_khau" name="mat_khau" type="password" maxlength="1024" autocomplete="current-password" required></div>
        <?php if ($error !== ''): ?><div class="error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
        <button class="submit" type="submit">Đăng nhập</button>
      </form>
    </section>
    <div class="foot">Phiên đăng nhập được bảo vệ và tự hết hạn khi không hoạt động.</div>
  </main>
</body>
</html>
