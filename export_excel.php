<?php
require_once __DIR__ . '/auth.php';
auth_require_login();
require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/task_data_helpers.php';
$conn->set_charset('utf8mb4');

function ex_ymd($v): string {
    $v = trim((string)$v);
    return (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v)) ? $v : '';
}

$tu = ex_ymd($_GET['tu'] ?? '');
$den = ex_ymd($_GET['den'] ?? '');
if ($tu !== '' && $den !== '' && $tu > $den) {
    [$tu, $den] = [$den, $tu];
}
$q = trim((string)($_GET['q'] ?? ''));

$dateExpr = "COALESCE(ngay_nhan_yeu_cau, ngay_nhan, DATE(created_at))";
$where = []; $types = ''; $params = [];
if ($tu !== '')  { $where[] = "$dateExpr >= ?"; $types .= 's'; $params[] = $tu; }
if ($den !== '') { $where[] = "$dateExpr <= ?"; $types .= 's'; $params[] = $den; }
if ($q !== '') {
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    $where[] = "(dang_du_lieu LIKE ? OR chi_tiet_dang_du_lieu LIKE ? OR don_vi_gui LIKE ? OR so_cong_van LIKE ? OR ten_chuyen_an LIKE ? OR thong_tin_doi_tuong LIKE ? OR trich_yeu LIKE ? OR nguoi_thuc_hien LIKE ? OR thong_tin_trao_doi LIKE ? OR ket_qua LIKE ? OR noi_tra_loi LIKE ? OR EXISTS (SELECT 1 FROM chi_tiet_kich_ban kq WHERE kq.giaima_id = testgiaima.id AND kq.noi_dung LIKE ?))";
    $types .= 'ssssssssssss';
    array_push($params, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like);
}
$whereSql = $where ? (' WHERE ' . implode(' AND ', $where)) : '';

$filename = "Danh_Sach_Yeu_Cau_" . date('Ymd_His') . ".xls";

header("Content-Type: application/vnd.ms-excel; charset=utf-8");
header("Content-Disposition: attachment; filename=\"$filename\"");
header("Pragma: no-cache");
header("Expires: 0");

echo '<html xmlns:x="urn:schemas-microsoft-com:office:excel">';
echo '<head><meta charset="utf-8"></head>';
echo '<body>';

echo '<table border="1">';
echo '<thead>';
echo '<tr>
        <th style="background-color: #f2f2f2;">STT</th>
        <th style="background-color: #f2f2f2;">Đơn vị gửi yêu cầu</th>
        <th style="background-color: #f2f2f2;">CV</th>
        <th style="background-color: #f2f2f2;">Số CV</th>
        <th style="background-color: #f2f2f2;">Tên chuyên án</th>
        <th style="background-color: #f2f2f2;">Trích yếu nội dung</th>
        <th style="background-color: #f2f2f2;">Thông tin đối tượng</th>
        <th style="background-color: #f2f2f2;">Người thực hiện</th>
        <th style="background-color: #f2f2f2;">Dạng dữ liệu</th>
        <th style="background-color: #f2f2f2;">Chi tiết theo dạng dữ liệu (nhận / hoàn thành)</th>
        <th style="background-color: #f2f2f2;">Số lượng file nhận được</th>
        <th style="background-color: #f2f2f2;">Số lượng file đã hoàn thành giải mã</th>
        <th style="background-color: #f2f2f2;">Trạng thái</th>
        <th style="background-color: #f2f2f2;">Thông tin trao đổi</th>
        <th style="background-color: #f2f2f2;">Kết quả (mật khẩu)</th>
        <th style="background-color: #f2f2f2;">Kịch bản</th>
        <th style="background-color: #f2f2f2;">Nơi trả lời</th>
        <th style="background-color: #f2f2f2;">Ngày nhận CV</th>
        <th style="background-color: #f2f2f2;">Ngày nhận YC</th>
        <th style="background-color: #f2f2f2;">Thời hạn yêu cầu</th>
        <th style="background-color: #f2f2f2;">Ngày tạo</th>
      </tr>';
echo '</thead>';
echo '<tbody>';

$stmt = $conn->prepare("SELECT * FROM testgiaima{$whereSql} ORDER BY created_at DESC, id DESC");
if ($types !== '' && $params) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$result = $stmt->get_result();

if ($result && $result->num_rows > 0) {
    $scStmt = $conn->prepare("SELECT noi_dung FROM chi_tiet_kich_ban WHERE giaima_id = ? ORDER BY id ASC");
    $stt = 1;
    while ($row = $result->fetch_assoc()) {
        $tt_hien_thi = $row['trang_thai'] == 'dang_xu_ly' ? 'Đang xử lý' :
                      ($row['trang_thai'] == 'tam_dung' ? 'Tạm dừng' :
                      ($row['trang_thai'] == 'dung' ? 'Dừng' : 'Đã hoàn thành'));

        $cv_hien_thi = (string)($row['cong_van'] ?? '0') === '1' ? 'Có' : 'Không';

        $giaima_id = (int)$row['id'];
        $kich_ban_str = "";
        if ($scStmt) {
            $scStmt->bind_param('i', $giaima_id);
            $scStmt->execute();
            $scenario_query = $scStmt->get_result();
            if ($scenario_query && $scenario_query->num_rows > 0) {
                $stt_kb = 1;
                while ($s_row = $scenario_query->fetch_assoc()) {
                    $noi_dung = htmlspecialchars((string)($s_row['noi_dung'] ?? ''), ENT_QUOTES, 'UTF-8');
                    $kich_ban_str .= "[$stt_kb] $noi_dung <br style='mso-data-placement:same-cell;' />";
                    $stt_kb++;
                }
            } else {
                $kich_ban_str = "Không có kịch bản";
            }
        }

        $detailText = [];
        foreach (tdh_details_from_row($row) as $item) {
            $detailText[] = $item['ten'] . ': nhận ' . $item['nhan'] . ', hoàn thành ' . $item['hoan_thanh'];
        }

        echo '<tr>';
        echo '<td>' . $stt++ . '</td>';
        echo '<td>' . htmlspecialchars((string)($row['don_vi_gui'] ?? ''), ENT_QUOTES, 'UTF-8') . '</td>';
        echo '<td>' . $cv_hien_thi . '</td>';
        echo '<td>' . htmlspecialchars((string)($row['so_cong_van'] ?? ''), ENT_QUOTES, 'UTF-8') . '</td>';
        echo '<td>' . htmlspecialchars((string)($row['ten_chuyen_an'] ?? ''), ENT_QUOTES, 'UTF-8') . '</td>';
        echo '<td>' . htmlspecialchars((string)($row['trich_yeu'] ?? ''), ENT_QUOTES, 'UTF-8') . '</td>';
        echo '<td>' . htmlspecialchars((string)($row['thong_tin_doi_tuong'] ?? ''), ENT_QUOTES, 'UTF-8') . '</td>';
        echo '<td>' . htmlspecialchars((string)($row['nguoi_thuc_hien'] ?? ''), ENT_QUOTES, 'UTF-8') . '</td>';
        echo '<td>' . htmlspecialchars((string)($row['dang_du_lieu'] ?? ''), ENT_QUOTES, 'UTF-8') . '</td>';
        echo '<td>' . htmlspecialchars(implode(' | ', $detailText), ENT_QUOTES, 'UTF-8') . '</td>';
        echo '<td>' . htmlspecialchars((string)($row['so_luong'] ?? '0'), ENT_QUOTES, 'UTF-8') . '</td>';
        echo '<td>' . (int)($row['so_luong_hoan_thanh'] ?? 0) . '</td>';
        echo '<td>' . htmlspecialchars($tt_hien_thi, ENT_QUOTES, 'UTF-8') . '</td>';
        echo '<td>' . htmlspecialchars((string)($row['thong_tin_trao_doi'] ?? ''), ENT_QUOTES, 'UTF-8') . '</td>';
        echo '<td>' . htmlspecialchars((string)($row['ket_qua'] ?? ''), ENT_QUOTES, 'UTF-8') . '</td>';
        echo '<td>' . $kich_ban_str . '</td>';
        echo '<td>' . htmlspecialchars((string)($row['noi_tra_loi'] ?? ''), ENT_QUOTES, 'UTF-8') . '</td>';
        echo '<td>' . htmlspecialchars((string)($row['ngay_nhan'] ?? ''), ENT_QUOTES, 'UTF-8') . '</td>';
        echo '<td>' . htmlspecialchars((string)($row['ngay_nhan_yeu_cau'] ?? ''), ENT_QUOTES, 'UTF-8') . '</td>';
        echo '<td>' . htmlspecialchars((string)($row['han_yeu_cau'] ?? ''), ENT_QUOTES, 'UTF-8') . '</td>';
        echo '<td>' . htmlspecialchars((string)($row['created_at'] ?? ''), ENT_QUOTES, 'UTF-8') . '</td>';
        echo '</tr>';
    }
    if ($scStmt) $scStmt->close();
} else {
    echo '<tr><td colspan="21">Không có dữ liệu</td></tr>';
}

echo '</tbody>';
echo '</table>';
echo '</body></html>';

$stmt->close();
$conn->close();
?>