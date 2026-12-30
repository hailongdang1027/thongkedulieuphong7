<?php
require_once __DIR__ . '/auth.php';
auth_require_login();
require_once __DIR__ . '/db_connect.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $giaima_id = intval($_POST['giaima_id'] ?? 0);
    $noi_dung = trim((string)($_POST['noi_dung'] ?? ''));

    if ($giaima_id <= 0) {
        die("Mã nhiệm vụ không hợp lệ!");
    }
    if ($noi_dung === '') {
        die("Nội dung kịch bản không được để trống!");
    }

    // Giữ tương thích nếu bảng chi_tiet_kich_ban vẫn có cột ket_qua NOT NULL.
    $hasKetQua = ($c = $conn->query("SHOW COLUMNS FROM chi_tiet_kich_ban LIKE 'ket_qua'")) && $c->num_rows > 0;
    if ($hasKetQua) {
        $empty = '';
        $stmt = $conn->prepare("INSERT INTO chi_tiet_kich_ban (giaima_id, noi_dung, ket_qua) VALUES (?, ?, ?)");
        $stmt->bind_param("iss", $giaima_id, $noi_dung, $empty);
    } else {
        $stmt = $conn->prepare("INSERT INTO chi_tiet_kich_ban (giaima_id, noi_dung) VALUES (?, ?)");
        $stmt->bind_param("is", $giaima_id, $noi_dung);
    }

    if ($stmt->execute()) {
        $stmt->close();
        header("Location: index.php");
        exit;
    }
    echo "Lỗi khi lưu: " . htmlspecialchars($stmt->error, ENT_QUOTES, 'UTF-8');
    $stmt->close();
}
?>