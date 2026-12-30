<?php
/**
 * Xác thực và bảo vệ phiên đăng nhập cho giaima-master.
 * File này được nạp sau db_connect.php ở các trang cần đăng nhập.
 */
if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Strict');
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_name('GIAIMA_SESSION');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Strict'
    ]);
    session_start();
}

if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

const AUTH_IDLE_TIMEOUT = 1800;       // 30 phút không hoạt động
const AUTH_ABSOLUTE_TIMEOUT = 28800; // 8 giờ kể từ lúc đăng nhập

function auth_csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function auth_csrf_field(): string {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(auth_csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

function auth_validate_csrf(): void {
    $sent = (string)($_POST['csrf_token'] ?? '');
    $known = (string)($_SESSION['csrf_token'] ?? '');
    if ($sent === '' || $known === '' || !hash_equals($known, $sent)) {
        http_response_code(419);
        exit('Phiên biểu mẫu không hợp lệ hoặc đã hết hạn. Vui lòng tải lại trang và thử lại.');
    }
}

// Mọi yêu cầu POST trong ứng dụng đều phải có CSRF token hợp lệ.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    auth_validate_csrf();
}

function auth_require_login(): void {
    $now = time();
    $loggedIn = !empty($_SESSION['auth_user_id']) && !empty($_SESSION['auth_login_at']) && !empty($_SESSION['auth_last_activity']);
    $expired = $loggedIn && (
        ($now - (int)$_SESSION['auth_last_activity'] > AUTH_IDLE_TIMEOUT) ||
        ($now - (int)$_SESSION['auth_login_at'] > AUTH_ABSOLUTE_TIMEOUT)
    );

    if (!$loggedIn || $expired) {
        if ($expired) {
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $p = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'] ?? '', $p['secure'], $p['httponly']);
            }
            session_destroy();
        }
        $isApi = strpos((string)($_SERVER['SCRIPT_NAME'] ?? ''), '/api/') !== false;
        if ($isApi) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'unauthorized', 'message' => 'Vui lòng đăng nhập để tiếp tục.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $next = basename((string)($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
        header('Location: login.php?next=' . rawurlencode($next));
        exit;
    }

    $_SESSION['auth_last_activity'] = $now;
}

function auth_login_user(array $user): void {
    session_regenerate_id(true); // chống session fixation
    $_SESSION = [];
    $_SESSION['auth_user_id'] = (int)$user['id'];
    $_SESSION['auth_username'] = (string)$user['username'];
    $_SESSION['auth_login_at'] = time();
    $_SESSION['auth_last_activity'] = time();
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function auth_logout_user(): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'] ?? '', $p['secure'], $p['httponly']);
    }
    session_destroy();
}

function auth_current_username(): string {
    return (string)($_SESSION['auth_username'] ?? '');
}
