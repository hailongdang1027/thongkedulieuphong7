<?php
require_once __DIR__ . '/auth.php';
auth_require_login();
require_once __DIR__ . '/db_connect.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = intval($_POST['id'] ?? 0);
    $giaima_id = intval($_POST['giaima_id'] ?? 0);
    $noi_dung = trim((string)($_POST['noi_dung'] ?? ''));

    if ($noi_dung === '') {
        die("Nội dung không được để trống!");
    }

    $stmt = $conn->prepare("UPDATE chi_tiet_kich_ban SET noi_dung = ? WHERE id = ?");
    $stmt->bind_param("si", $noi_dung, $id);

    if ($stmt->execute()) {
        $stmt->close();
        header("Location: view_scenarios.php?id=" . $giaima_id);
        exit;
    }
    echo "Lỗi khi cập nhật: " . htmlspecialchars($stmt->error, ENT_QUOTES, 'UTF-8');
    $stmt->close();
}
?>