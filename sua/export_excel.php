<?php
require_once __DIR__ . '/auth.php';
auth_require_login();
require_once __DIR__ . '/db_connect.php';
require_once 'task_data_helpers.php';

// Đặt tên file khi tải về (có kèm ngày tháng hiện tại cho chuyên nghiệp)
$filename = "Danh_Sach_Nhiem_Vu_" . date('Ymd_His') . ".xls";

// Khai báo Header để trình duyệt hiểu đây là file Excel và tự động tải xuống
header("Content-Type: application/vnd.ms-excel; charset=utf-8");
header("Content-Disposition: attachment; filename=\"$filename\"");
header("Pragma: no-cache");
header("Expires: 0");

// Xuất thẻ meta để Excel nhận diện đúng font tiếng Việt (UTF-8)
echo '<html xmlns:x="urn:schemas-microsoft-com:office:excel">';
echo '<head><meta charset="utf-8"></head>';
echo '<body>';

// Tạo bảng HTML chứa dữ liệu
echo '<table border="1">';
echo '<thead>';
echo '<tr>
        <th style="background-color: #f2f2f2;">ID</th>
        <th style="background-color: #f2f2f2;">Dạng dữ liệu</th>
        <th style="background-color: #f2f2f2;">Chi tiết theo dạng dữ liệu (nhận / hoàn thành)</th>
        <th style="background-color: #f2f2f2;">Số lượng file nhận được</th>
        <th style="background-color: #f2f2f2;">Số lượng file đã hoàn thành giải mã</th>
        <th style="background-color: #f2f2f2;">Trạng thái</th>
        <th style="background-color: #f2f2f2;">CV</th>
        <th style="background-color: #f2f2f2;">Thông tin trao đổi</th>
        <th style="background-color: #f2f2f2;">Kịch bản (Nội dung - Kết quả)</th>
        <th style="background-color: #f2f2f2;">Nơi trả lời</th>
        <th style="background-color: #f2f2f2;">Ngày nhận CV</th>
        <th style="background-color: #f2f2f2;">Ngày nhận YC</th>
        <th style="background-color: #f2f2f2;">Ghi chú</th>
      </tr>';
echo '</thead>';
echo '<tbody>';

// Lấy dữ liệu từ database
$result = $conn->query("SELECT * FROM testgiaima ORDER BY created_at ASC");

if ($result->num_rows > 0) {
    while ($row = $result->fetch_assoc()) {
        // Xử lý hiển thị trạng thái và CV cho đẹp khi lên Excel
        $tt_hien_thi = $row['trang_thai'] == 'dang_xu_ly' ? 'Đang xử lý' : 
                      ($row['trang_thai'] == 'tam_dung' ? 'Tạm dừng' : 
                      ($row['trang_thai'] == 'dung' ? 'Dừng' : 'Đã hoàn thành'));
        
        $cv_hien_thi = $row['cong_van'] == 1 ? 'Có' : 'Không';

        // --- BƯỚC MỚI: LẤY DANH SÁCH KỊCH BẢN TỪ BẢNG CHI TIẾT ---
        $giaima_id = $row['id'];
        $kich_ban_str = ""; // Biến chứa toàn bộ kịch bản của dòng này
        
        // Nhớ thay 'chi_tiet_kich_ban' bằng tên bảng kịch bản thật của bạn nếu khác
        $scenario_query = $conn->query("SELECT * FROM chi_tiet_kich_ban WHERE giaima_id = $giaima_id ORDER BY id ASC");
        
        if ($scenario_query && $scenario_query->num_rows > 0) {
            $stt_kb = 1;
            while ($s_row = $scenario_query->fetch_assoc()) {
                $noi_dung = $s_row['noi_dung'];
                $ket_qua = !empty($s_row['ket_qua']) ? $s_row['ket_qua'] : 'Chưa có';
                
                // Nối chuỗi kịch bản. Dùng thẻ <br> đặc biệt để ép Excel xuống dòng trong cùng 1 ô
                $kich_ban_str .= "[$stt_kb] Nội dung: $noi_dung | KQ: $ket_qua <br style='mso-data-placement:same-cell;' />";
                $stt_kb++;
            }
        } else {
            $kich_ban_str = "Không có kịch bản";
        }
        // ---------------------------------------------------------

        $detailText = [];
        foreach (tdh_details_from_row($row) as $item) $detailText[] = $item['ten'] . ': nhận ' . $item['nhan'] . ', hoàn thành ' . $item['hoan_thanh'];
        // Đổ dữ liệu vào từng ô
        echo '<tr>';
        echo '<td>' . $row['id'] . '</td>';
        echo '<td>' . htmlspecialchars($row['dang_du_lieu'] ?? '', ENT_QUOTES, 'UTF-8') . '</td>';
        echo '<td>' . htmlspecialchars(implode(' | ', $detailText), ENT_QUOTES, 'UTF-8') . '</td>';
        echo '<td>' . $row['so_luong'] . '</td>';
        echo '<td>' . (int)($row['so_luong_hoan_thanh'] ?? 0) . '</td>';
        echo '<td>' . $tt_hien_thi . '</td>';
        echo '<td>' . $cv_hien_thi . '</td>';
        echo '<td>' . $row['thong_tin_trao_doi'] . '</td>';
        
        // In toàn bộ kịch bản đã gom vào 1 ô
        echo '<td>' . $kich_ban_str . '</td>';
        
        echo '<td>' . $row['noi_tra_loi'] . '</td>';
        echo '<td>' . $row['ngay_nhan'] . '</td>';
        echo '<td>' . ($row['ngay_nhan_yeu_cau'] ?? '') . '</td>';
        echo '<td>' . $row['created_at'] . '</td>';
        echo '</tr>';
    }
} else {
    echo '<tr><td colspan="12">Không có dữ liệu</td></tr>';
}

echo '</tbody>';
echo '</table>';
echo '</body></html>';

// Đóng kết nối
$conn->close();
?>