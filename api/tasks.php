<?php
// Sửa lại đường dẫn file cho đúng với cấu trúc thư mục của bạn
require_once dirname(__DIR__) . '/auth.php';
auth_require_login();
require_once dirname(__DIR__) . '/db_connect.php';

// Cài đặt header để trình duyệt/ứng dụng hiểu đây là dữ liệu JSON
header('Content-Type: application/json; charset=utf-8');

// Lấy danh sách nhiệm vụ từ bảng chính
$result = $conn->query("SELECT * FROM testgiaima");
$tasks = array();

if ($result) {
    while ($row = $result->fetch_assoc()) {
        $giaima_id = $row['id'];
        
        // --- PHẦN BỔ SUNG: LẤY KỊCH BẢN CHO TỪNG NHIỆM VỤ ---
        // LƯU Ý: Đổi 'TEN_BANG_CUA_BAN' thành tên bảng kịch bản thực tế của bạn
        $scenario_query = $conn->query("SELECT * FROM TEN_BANG_CUA_BAN WHERE giaima_id = $giaima_id");
        $scenarios = array();
        
        if ($scenario_query) {
            while ($s_row = $scenario_query->fetch_assoc()) {
                $scenarios[] = $s_row;
            }
        }
        
        // Gắn mảng kịch bản vừa tìm được vào thuộc tính 'danh_sach_kich_ban' của nhiệm vụ này
        $row['danh_sach_kich_ban'] = $scenarios;
        // ---------------------------------------------------
        
        $tasks[] = $row;
    }
}

$conn->close();

// Chuyển đổi mảng PHP thành JSON
// Dùng thêm JSON_UNESCAPED_UNICODE để tiếng Việt không bị lỗi font (ví dụ \u0111\u00e3)
echo json_encode($tasks, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
?>