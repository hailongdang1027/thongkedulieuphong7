<?php
// =====================================================================
// TAB "KH – BC – CV": thống kê Kế hoạch, Báo cáo, Công văn
// Mỗi dòng = 1 văn bản: ngày làm, người làm, số CVKHBC, gửi Phòng (phúc đáp),
// nơi nhận, độ mật, nội dung, ghi chú, file đính kèm.
// Bảng `cvkhbc` được tự tạo ở lần mở trang đầu tiên.
// =====================================================================
require_once __DIR__ . '/auth.php';
auth_require_login();
require_once __DIR__ . '/db_connect.php';
$conn->set_charset('utf8mb4');
function h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function ymd($v){ return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) && strtotime($v) ? $v : ''; }

const CV_LOAI = [
  'ke_hoach' => ['Kế hoạch', '#4F29F0'],
  'bao_cao'  => ['Báo cáo',  '#0f9d6b'],
  'cong_van' => ['Công văn', '#d19a00'],
];
const CV_MAT = [
  'khong'     => ['Không',     '#7b8196'],
  'mat'       => ['Mật',       '#2457c5'],
  'toi_mat'   => ['Tối mật',   '#d97706'],
  'tuyet_mat' => ['Tuyệt mật', '#e5484d'],
];
const CV_FILE_OK  = ['pdf','doc','docx','xls','xlsx','ppt','pptx','odt','ods','txt','csv','jpg','jpeg','png','zip','rar','7z'];
const CV_FILE_MAX = 20 * 1024 * 1024; // 20 MB (còn bị giới hạn bởi upload_max_filesize trong php.ini)
$UP_DIR = __DIR__ . '/uploads_cvkhbc';

// ---- Tự tạo bảng + thư mục lưu file (chặn truy cập trực tiếp, chỉ tải qua cvkhbc_tai.php) ----
$conn->query("CREATE TABLE IF NOT EXISTS cvkhbc (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    loai VARCHAR(20) NOT NULL DEFAULT 'cong_van',
    ngay_lam DATE NOT NULL,
    nguoi_lam VARCHAR(100) NOT NULL,
    so_cvkhbc VARCHAR(100) NOT NULL DEFAULT '',
    gui_phong VARCHAR(255) NOT NULL DEFAULT '',
    noi_nhan VARCHAR(255) NOT NULL DEFAULT '',
    do_mat VARCHAR(20) NOT NULL DEFAULT 'khong',
    ghi_chu TEXT NULL,
    noi_dung MEDIUMTEXT NULL,
    file_goc VARCHAR(255) NULL,
    file_luu VARCHAR(100) NULL,
    file_kich_thuoc INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_ngay (ngay_lam)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
if (!is_dir($UP_DIR)) {
  @mkdir($UP_DIR, 0755, true);
  @file_put_contents($UP_DIR . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
  @file_put_contents($UP_DIR . '/index.html', '');
}

// Lưu file tải lên. Trả về [thông tin file|null, thông báo lỗi|'']
function cv_luu_file(array $f, string $dir): array {
  if (!isset($f['error']) || $f['error'] === UPLOAD_ERR_NO_FILE) return [null, ''];
  if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) {
    return [null, 'File quá lớn so với giới hạn của máy chủ (upload_max_filesize = ' . ini_get('upload_max_filesize') . '). Văn bản đã lưu nhưng chưa có file.'];
  }
  if ($f['error'] !== UPLOAD_ERR_OK) return [null, 'Tải file lên không thành công (mã lỗi ' . (int)$f['error'] . ').'];
  if ($f['size'] > CV_FILE_MAX) return [null, 'File vượt quá 20 MB nên không được lưu.'];
  $ten = trim(preg_replace('/[\x00-\x1F\x7F\\\\\/]+/u', '_', basename((string)$f['name'])));
  $ext = strtolower(pathinfo($ten, PATHINFO_EXTENSION));
  if (!in_array($ext, CV_FILE_OK, true)) {
    return [null, 'Định dạng .' . $ext . ' không được phép. Chỉ nhận: ' . implode(', ', CV_FILE_OK) . '.'];
  }
  $luu = bin2hex(random_bytes(16)) . '.' . $ext; // tên ngẫu nhiên, không dùng tên người dùng đặt
  if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $luu)) return [null, 'Không ghi được file vào thư mục uploads_cvkhbc (kiểm tra quyền ghi).'];
  return [['goc' => mb_substr($ten, 0, 200), 'luu' => $luu, 'kt' => (int)$f['size']], ''];
}
function cv_xoa_file($luu, string $dir): void {
  if ($luu && preg_match('/^[a-f0-9]{32}\.[a-z0-9]{2,5}$/', $luu) && is_file($dir . '/' . $luu)) @unlink($dir . '/' . $luu);
}
function cv_dung_luong($b): string {
  $b = (int)$b; if ($b < 1024) return $b . ' B';
  return $b < 1048576 ? round($b / 1024) . ' KB' : round($b / 1048576, 1) . ' MB';
}

// ---- Thêm / sửa / xóa ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $act = $_POST['action'] ?? ''; $loi = '';
  if ($act === 'delete') {
    $id = intval($_POST['row_id'] ?? 0);
    $s = $conn->prepare("SELECT file_luu FROM cvkhbc WHERE id = ?"); $s->bind_param('i', $id); $s->execute();
    $old = $s->get_result()->fetch_assoc();
    $s = $conn->prepare("DELETE FROM cvkhbc WHERE id = ?"); $s->bind_param('i', $id); $s->execute();
    if ($old) cv_xoa_file($old['file_luu'], $UP_DIR);
  } elseif ($act === 'save') {
    $id        = intval($_POST['row_id'] ?? 0);
    $loai      = isset(CV_LOAI[$_POST['loai'] ?? '']) ? $_POST['loai'] : 'cong_van';
    $do_mat    = isset(CV_MAT[$_POST['do_mat'] ?? '']) ? $_POST['do_mat'] : 'khong';
    // Ngày làm: tích "tự động" thì lấy ngày hiện tại của máy chủ, ngược lại lấy ngày người dùng điền
    $ngay      = !empty($_POST['ngay_tu_dong']) ? date('Y-m-d') : (ymd($_POST['ngay'] ?? '') ?: date('Y-m-d'));
    $nguoi     = mb_substr(trim($_POST['nguoi_lam'] ?? ''), 0, 100);
    $so        = mb_substr(trim($_POST['so_cvkhbc'] ?? ''), 0, 100);
    $gui       = mb_substr(trim($_POST['gui_phong'] ?? ''), 0, 255);
    $nhan      = mb_substr(trim($_POST['noi_nhan'] ?? ''), 0, 255);
    $ghi_chu   = trim($_POST['ghi_chu'] ?? '');
    $noi_dung  = trim($_POST['noi_dung'] ?? '');

    if ($nguoi !== '') {
      $old = null;
      if ($id) {
        $s = $conn->prepare("SELECT file_goc, file_luu, file_kich_thuoc FROM cvkhbc WHERE id = ?"); $s->bind_param('i', $id); $s->execute();
        $old = $s->get_result()->fetch_assoc();
      }
      $fg = $old['file_goc'] ?? null; $fl = $old['file_luu'] ?? null; $fk = isset($old['file_kich_thuoc']) ? (int)$old['file_kich_thuoc'] : null;
      $xoaCu = $old && !empty($_POST['xoa_file']);
      [$moi, $loi] = cv_luu_file($_FILES['file'] ?? [], $UP_DIR);
      if ($loi !== '' && mb_strpos($loi, 'Văn bản đã lưu') === false) $loi .= ' Văn bản đã lưu nhưng chưa có file đính kèm.';
      if ($moi) { $xoaCu = (bool)$old; $fg = $moi['goc']; $fl = $moi['luu']; $fk = $moi['kt']; }
      elseif ($xoaCu) { $fg = $fl = null; $fk = null; }
      if ($xoaCu && $old) cv_xoa_file($old['file_luu'], $UP_DIR);

      if ($id) {
        $s = $conn->prepare("UPDATE cvkhbc SET loai=?, ngay_lam=?, nguoi_lam=?, so_cvkhbc=?, gui_phong=?, noi_nhan=?, do_mat=?, ghi_chu=?, noi_dung=?, file_goc=?, file_luu=?, file_kich_thuoc=? WHERE id=?");
        $s->bind_param('sssssssssssii', $loai, $ngay, $nguoi, $so, $gui, $nhan, $do_mat, $ghi_chu, $noi_dung, $fg, $fl, $fk, $id);
      } else {
        $s = $conn->prepare("INSERT INTO cvkhbc (loai, ngay_lam, nguoi_lam, so_cvkhbc, gui_phong, noi_nhan, do_mat, ghi_chu, noi_dung, file_goc, file_luu, file_kich_thuoc) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)");
        $s->bind_param('sssssssssssi', $loai, $ngay, $nguoi, $so, $gui, $nhan, $do_mat, $ghi_chu, $noi_dung, $fg, $fl, $fk);
      }
      $s->execute();
    }
  }
  parse_str($_SERVER['QUERY_STRING'] ?? '', $qs); unset($qs['loi']);
  if ($loi !== '') $qs['loi'] = $loi;
  header('Location: cvkhbc.php' . ($qs ? '?' . http_build_query($qs) : '')); exit;
}

// ---- Bộ lọc ----
$tu = ymd($_GET['tu'] ?? ''); $den = ymd($_GET['den'] ?? '');
$f_loai = isset(CV_LOAI[$_GET['loai'] ?? '']) ? $_GET['loai'] : '';
$f_mat  = isset(CV_MAT[$_GET['mat'] ?? ''])   ? $_GET['mat']  : '';
$f_nguoi = trim($_GET['nguoi'] ?? '');
$f_q     = trim($_GET['q'] ?? '');
$where = []; $types = ''; $params = [];
if ($tu !== '')      { $where[] = 'ngay_lam >= ?'; $types .= 's'; $params[] = $tu; }
if ($den !== '')     { $where[] = 'ngay_lam <= ?'; $types .= 's'; $params[] = $den; }
if ($f_loai !== '')  { $where[] = 'loai = ?';      $types .= 's'; $params[] = $f_loai; }
if ($f_mat !== '')   { $where[] = 'do_mat = ?';    $types .= 's'; $params[] = $f_mat; }
if ($f_nguoi !== '') { $where[] = 'nguoi_lam = ?'; $types .= 's'; $params[] = $f_nguoi; }
if ($f_q !== '') {
  $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $f_q) . '%';
  $where[] = '(so_cvkhbc LIKE ? OR noi_dung LIKE ? OR noi_nhan LIKE ? OR gui_phong LIKE ? OR ghi_chu LIKE ? OR nguoi_lam LIKE ?)';
  $types .= 'ssssss'; array_push($params, $like, $like, $like, $like, $like, $like);
}
$s = $conn->prepare("SELECT * FROM cvkhbc" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY ngay_lam DESC, id DESC LIMIT 2000");
if ($params) $s->bind_param($types, ...$params);
$s->execute();
$rows = $s->get_result()->fetch_all(MYSQLI_ASSOC);

// Gợi ý nhập nhanh (người làm, Phòng, nơi nhận đã dùng)
function cv_goi_y(mysqli $c, string $col): array {
  $o = []; $r = $c->query("SELECT DISTINCT $col v FROM cvkhbc WHERE $col <> '' ORDER BY $col");
  if ($r) foreach ($r->fetch_all(MYSQLI_ASSOC) as $x) $o[] = $x['v'];
  return $o;
}
$dsNguoi = cv_goi_y($conn, 'nguoi_lam'); $dsPhong = cv_goi_y($conn, 'gui_phong'); $dsNhan = cv_goi_y($conn, 'noi_nhan');

// ---- Thống kê ----
$T = count($rows);
$theoLoai = array_fill_keys(array_keys(CV_LOAI), 0);
$theoMat  = array_fill_keys(array_keys(CV_MAT), 0);
$cheo = []; foreach (CV_LOAI as $k => $_) $cheo[$k] = array_fill_keys(array_keys(CV_MAT), 0);
$nguoi = $phong = $nhanTK = $ngayTK = []; $coFile = 0;
function cv_cong(array &$a, string $label, int $n = 1): void {
  $label = trim(preg_replace('/\s+/u', ' ', $label)); if ($label === '') return;
  $k = mb_strtolower($label); $a[$k] = $a[$k] ?? ['n' => $label, 'c' => 0]; $a[$k]['c'] += $n;
}
foreach ($rows as $r) {
  $theoLoai[$r['loai']] = ($theoLoai[$r['loai']] ?? 0) + 1;
  $theoMat[$r['do_mat']] = ($theoMat[$r['do_mat']] ?? 0) + 1;
  $cheo[$r['loai']][$r['do_mat']] = ($cheo[$r['loai']][$r['do_mat']] ?? 0) + 1;
  cv_cong($nguoi, $r['nguoi_lam']); cv_cong($phong, $r['gui_phong']); cv_cong($nhanTK, $r['noi_nhan']);
  $ngayTK[$r['ngay_lam']][$r['loai']] = ($ngayTK[$r['ngay_lam']][$r['loai']] ?? 0) + 1;
  if ($r['file_luu']) $coFile++;
}
$soMat = $T - ($theoMat['khong'] ?? 0);
function cv_top(array $a, int $n = 8): array { uasort($a, fn($x, $y) => $y['c'] <=> $x['c']); return array_slice(array_values($a), 0, $n); }
$nguoi = cv_top($nguoi); $phong = cv_top($phong); $nhanTK = cv_top($nhanTK);
ksort($ngayTK); $ngayTK = array_slice($ngayTK, -31, null, true);
$maxNgay = 1; foreach ($ngayTK as $v) $maxNgay = max($maxNgay, array_sum($v));
// Donut độ mật
$gr = []; $acc = 0;
foreach (CV_MAT as $k => $m) { if (!$theoMat[$k]) continue; $a = $acc; $acc += $theoMat[$k] / max(1, $T) * 100; $gr[] = "{$m[1]} {$a}% {$acc}%"; }
$grad = $gr ? implode(', ', $gr) : '#e5e7eb 0% 100%';

// Nút lọc nhanh: hôm nay / tuần / tháng / quý / năm
function cv_url(array $over): string {
  $q = array_merge($_GET, $over); unset($q['loi']);
  return 'cvkhbc.php' . ($q ? '?' . http_build_query($q) : '');
}
$today = date('Y-m-d'); $m = (int)date('n'); $qs0 = 3 * (int)ceil($m / 3) - 2;
$nhanh = [
  'Hôm nay'   => [$today, $today],
  'Tuần này'  => [date('Y-m-d', strtotime('monday this week')), date('Y-m-d', strtotime('sunday this week'))],
  'Tháng này' => [date('Y-m-01'), date('Y-m-t')],
  'Quý này'   => [date('Y-' . sprintf('%02d', $qs0) . '-01'), date('Y-m-t', strtotime(date('Y-') . sprintf('%02d', $qs0 + 2) . '-01'))],
  'Năm nay'   => [date('Y-01-01'), date('Y-12-31')],
];
$loiMsg = trim($_GET['loi'] ?? '');
$conn->close();

function hb(array $rows, string $color): void {
  if (!$rows) { echo "<div class='none'>Chưa có dữ liệu</div>"; return; }
  $max = max(1, max(array_column($rows, 'c')));
  foreach ($rows as $r) {
    $w = round($r['c'] / $max * 100);
    echo "<div class='hb'><div class='hb-top'><span>" . h($r['n']) . "</span><b>{$r['c']}</b></div><div class='hb-track'><div class='hb-fill' style='width:{$w}%;background:$color'></div></div></div>";
  }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Thống kê kế hoạch, báo cáo, công văn - Quản lý giải mã</title>
  <link rel="stylesheet" href="style.css?v=<?= @filemtime(__DIR__ . '/style.css') ?>">
  <style>
    .tabs { display: flex; gap: 8px; margin-bottom: 24px; padding: 5px; background: #eef0fb; border-radius: 12px; flex-wrap: wrap; justify-content: center; }
    .tab { padding: 9px 22px; border-radius: 9px; text-decoration: none; color: #55597a; font-weight: 500; font-size: 15px; transition: .2s; }
    .tab:hover { color: #4F29F0; }
    .tab.active { background: #fff; color: #4F29F0; box-shadow: 0 2px 6px rgba(40,40,100,.12); }

    .dash { width: 100%; min-width: 0; text-align: left; display: grid; grid-template-columns: minmax(0, 1fr); gap: 18px; }
    .dash > * { min-width: 0; }
    .head-row { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; }
    .head-row h2 { font-size: 1.3rem; color: #1f2340; }
    .btn-add { padding: 10px 20px; background: #4CAF50; color: #fff; border: 0; border-radius: 8px; font: 500 15px 'Poppins', sans-serif; cursor: pointer; transition: .2s; }
    .btn-add:hover { background: #45a049; }
    .alert { background: #fff4e5; border: 1px solid #f5c98a; color: #8a5300; border-radius: 10px; padding: 10px 14px; font-size: 14px; }
    .kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 14px; }
    .kpi { background: #fff; border: 1px solid #e3e6f3; border-radius: 12px; padding: 14px 16px; border-left: 5px solid var(--c); box-shadow: 0 2px 8px rgba(40,40,100,.06); }
    .kpi b { display: block; font-size: 28px; line-height: 1.2; color: #1f2340; }
    .kpi span { font-size: 13px; color: #7b8196; }
    .grid2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 18px; }
    .card { background: #fff; border: 1px solid #e3e6f3; border-radius: 12px; padding: 18px 20px; box-shadow: 0 2px 8px rgba(40,40,100,.06); }
    .card h3 { font-size: 16px; color: #1f2340; margin-bottom: 14px; }
    .none { color: #a3a8bc; font-style: italic; padding: 20px 0; text-align: center; }

    .donut-wrap { display: flex; align-items: center; gap: 26px; flex-wrap: wrap; justify-content: center; }
    .donut { width: 170px; height: 170px; border-radius: 50%; display: grid; place-items: center; animation: spin .9s ease-out; }
    .donut > div { width: 108px; height: 108px; border-radius: 50%; background: #fff; display: grid; place-content: center; text-align: center; }
    .donut b { font-size: 30px; color: #1f2340; line-height: 1; } .donut small { color: #7b8196; font-size: 12px; }
    .legend { display: grid; gap: 8px; font-size: 14px; }
    .legend i, .gc-legend i { display: inline-block; width: 11px; height: 11px; border-radius: 3px; margin-right: 8px; }
    .legend b { margin-left: 8px; color: #1f2340; }

    .gc { display: flex; gap: 10px; overflow-x: auto; padding-top: 8px; }
    .gc-g { flex: 1; min-width: 42px; display: flex; flex-direction: column; align-items: center; }
    .gc-bars { height: 190px; width: 100%; display: flex; align-items: flex-end; justify-content: center; border-bottom: 1px solid #e3e6f3; }
    .gc-col { width: 26px; height: 100%; display: flex; flex-direction: column; justify-content: flex-end; align-items: center; }
    .gc-col > b { font-size: 12px; color: #1f2340; margin-bottom: 3px; }
    .stack { width: 100%; display: flex; flex-direction: column-reverse; border-radius: 6px 6px 0 0; overflow: hidden; transform-origin: bottom; animation: growy .8s ease-out; min-height: 3px; }
    .gc-lbl { text-align: center; font-size: 12px; color: #55597a; margin-top: 6px; white-space: nowrap; }
    .gc-legend { display: flex; gap: 18px; margin-top: 12px; font-size: 13px; color: #55597a; flex-wrap: wrap; }

    .hb { margin-bottom: 12px; } .hb-top { display: flex; justify-content: space-between; font-size: 14px; margin-bottom: 4px; gap: 10px; }
    .hb-top span { word-break: break-word; } .hb-top b { color: #1f2340; }
    .hb-track { height: 9px; background: #eef0f7; border-radius: 99px; overflow: hidden; }
    .hb-fill { height: 100%; border-radius: 99px; transform-origin: left; animation: growx .9s ease-out; }

    .dm-table { width: 100%; border-collapse: collapse; font-size: 14px; }
    .dm-table th { background: #f1f5f9; color: #55597a; font-size: 12.5px; text-transform: uppercase; letter-spacing: .03em; padding: 10px 12px; text-align: left; white-space: nowrap; }
    .dm-table td { padding: 10px 12px; border-bottom: 1px solid #eef0f7; vertical-align: top; }
    .dm-table .num { text-align: center; } .dm-table .tot td, .dm-table .tot th { font-weight: 700; background: #fafbff; }
    .cut { max-width: 260px; overflow: hidden; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; word-break: break-word; }
    .badge { display: inline-block; padding: 2px 11px; border-radius: 99px; font-size: 12.5px; font-weight: 600; white-space: nowrap; }
    .t-act { display: flex; gap: 6px; white-space: nowrap; }
    .t-act button { font: 600 13px 'Poppins', sans-serif; padding: 5px 11px; border-radius: 6px; border: 1px solid; background: #fff; cursor: pointer; transition: .2s; }
    .b-view { color: #217346; border-color: #bfe3cf; } .b-view:hover { background: #217346; color: #fff; }
    .b-edit { color: #4F29F0; border-color: #cfc6fb; } .b-edit:hover { background: #4F29F0; color: #fff; }
    .b-del { color: #e5484d; border-color: #f6c7c9; } .b-del:hover { background: #e5484d; color: #fff; }
    .table-wrap { overflow-x: auto; } .note { font-size: 12.5px; color: #8a90a8; }
    a.file { color: #2457c5; text-decoration: none; font-size: 13px; word-break: break-all; } a.file:hover { text-decoration: underline; }

    .quick { display: flex; gap: 8px; flex-wrap: wrap; }
    .quick a { padding: 6px 14px; border-radius: 99px; background: #eef0fb; color: #4F29F0; text-decoration: none; font-size: 13.5px; font-weight: 500; }
    .quick a:hover { background: #4F29F0; color: #fff; }
    .filter { display: flex; gap: 10px; align-items: flex-end; flex-wrap: wrap; background: #fff; border: 1px solid #e3e6f3; border-radius: 12px; padding: 12px 16px; }
    .filter label { display: grid; gap: 4px; font-size: 13px; color: #55597a; }
    .filter input, .filter select { padding: 8px 10px; border: 1px solid #ccc; border-radius: 6px; font-family: 'Poppins', sans-serif; max-width: 170px; }
    .btn-f { padding: 9px 18px; border-radius: 8px; border: 0; background: #4F29F0; color: #fff; font: 500 14px 'Poppins', sans-serif; cursor: pointer; text-decoration: none; }
    .btn-f.ghost { background: #eef0fb; color: #4F29F0; }
    .filter-info { font-size: 13px; color: #7b8196; align-self: center; }

    .modal-content.wide { max-width: 760px; width: 92%; }
    .auto-date { display: flex; align-items: center; gap: 6px; margin-top: 6px; font-size: 13px; color: #55597a; font-weight: 400; }
    .auto-date input { width: auto !important; }
    input[readonly].lock { background: #f1f5f9; color: #55597a; }
    .cur-file { font-size: 13px; color: #55597a; margin-top: 6px; }
    .view-grid { display: grid; grid-template-columns: 150px 1fr; gap: 8px 14px; font-size: 14px; }
    .view-grid dt { color: #7b8196; } .view-grid dd { margin: 0; color: #1f2340; word-break: break-word; white-space: pre-wrap; }
    @keyframes growy { from { transform: scaleY(0); } } @keyframes growx { from { transform: scaleX(0); } }
    @keyframes spin { from { transform: rotate(-90deg); opacity: 0; } }
    @media (max-width: 600px) { .grid2 { grid-template-columns: 1fr; } .modal-content.wide .grid-form { grid-template-columns: 1fr; } .modal-content.wide .form-group.full-width, .modal-content.wide .add-task-btn.full-width { grid-column: span 1; } .view-grid { grid-template-columns: 1fr; } }
  </style>
</head>
<body>
  <div class="container">
    <div class="container-card">
      <?php require __DIR__ . '/sidebar.php'; ?>

      <div class="dash">
        <div class="head-row">
          <h1 class="heading-text">Thống kê KH - BC - CV</h1>
          <button type="button" class="btn-add" onclick="openAdd()">+ Thêm văn bản</button>
        </div>
        <?php if ($loiMsg !== ''): ?><div class="alert"><?= h($loiMsg) ?></div><?php endif; ?>

        <div class="quick">
          <?php foreach ($nhanh as $nm => [$a, $b]): ?><a href="<?= h(cv_url(['tu' => $a, 'den' => $b])) ?>"><?= h($nm) ?></a><?php endforeach; ?>
        </div>

        <form method="GET" class="filter">
          <label>Từ ngày<input type="date" name="tu" value="<?= h($tu) ?>"></label>
          <label>Đến ngày<input type="date" name="den" value="<?= h($den) ?>"></label>
          <label>Loại
            <select name="loai"><option value="">Tất cả</option>
              <?php foreach (CV_LOAI as $k => $m): ?><option value="<?= $k ?>"<?= $f_loai === $k ? ' selected' : '' ?>><?= h($m[0]) ?></option><?php endforeach; ?>
            </select></label>
          <label>Độ mật
            <select name="mat"><option value="">Tất cả</option>
              <?php foreach (CV_MAT as $k => $m): ?><option value="<?= $k ?>"<?= $f_mat === $k ? ' selected' : '' ?>><?= h($m[0]) ?></option><?php endforeach; ?>
            </select></label>
          <label>Người làm
            <select name="nguoi"><option value="">Tất cả</option>
              <?php foreach ($dsNguoi as $n): ?><option value="<?= h($n) ?>"<?= $f_nguoi === $n ? ' selected' : '' ?>><?= h($n) ?></option><?php endforeach; ?>
            </select></label>
          <label>Tìm kiếm<input type="text" name="q" value="<?= h($f_q) ?>" placeholder="Số, nội dung, nơi nhận..."></label>
          <button type="submit" class="btn-f">Lọc</button>
          <a href="cvkhbc.php" class="btn-f ghost">Bỏ lọc</a>
          <span class="filter-info"><?= ($tu || $den) ? 'Đang xem: ' . ($tu ? date('d/m/Y', strtotime($tu)) : '...') . ' → ' . ($den ? date('d/m/Y', strtotime($den)) : '...') : 'Đang xem toàn bộ thời gian' ?></span>
        </form>

        <section class="kpis">
          <div class="kpi" style="--c:#4F29F0"><b><?= $T ?></b><span>Tổng văn bản</span></div>
          <?php foreach (CV_LOAI as $k => $m): ?>
            <div class="kpi" style="--c:<?= $m[1] ?>"><b><?= $theoLoai[$k] ?></b><span><?= h($m[0]) ?></span></div>
          <?php endforeach; ?>
        </section>

        <div class="grid2">
          <section class="card">
            <h3>Số văn bản theo ngày làm</h3>
            <?php if (!$ngayTK): ?><div class="none">Chưa có dữ liệu trong khoảng này</div><?php else: ?>
            <div class="gc">
              <?php foreach ($ngayTK as $ng => $v): $tong = array_sum($v); ?>
                <div class="gc-g">
                  <div class="gc-bars"><div class="gc-col"><b><?= $tong ?></b>
                    <div class="stack" style="height:<?= max(3, round($tong / $maxNgay * 88)) ?>%;width:100%">
                      <?php foreach (CV_LOAI as $k => $m): if (empty($v[$k])) continue; ?><div style="flex:<?= $v[$k] ?>;background:<?= $m[1] ?>" title="<?= h($m[0]) ?>: <?= $v[$k] ?>"></div><?php endforeach; ?>
                    </div></div></div>
                  <div class="gc-lbl"><?= date('d/m', strtotime($ng)) ?></div>
                </div>
              <?php endforeach; ?>
            </div>
            <div class="gc-legend"><?php foreach (CV_LOAI as $m): ?><span><i style="background:<?= $m[1] ?>"></i><?= h($m[0]) ?></span><?php endforeach; ?></div>
            <?php endif; ?>
          </section>
        </div>

        <section class="card">
          <h3>Thống kê theo loại và độ mật</h3>
          <div class="table-wrap">
            <table class="dm-table">
              <thead><tr><th>Loại</th><?php foreach (CV_MAT as $m): ?><th class="num"><?= h($m[0]) ?></th><?php endforeach; ?><th class="num">Tổng</th></tr></thead>
              <tbody>
              <?php foreach (CV_LOAI as $k => $lm): ?>
                <tr><td><span class="badge" style="background:<?= $lm[1] ?>1a;color:<?= $lm[1] ?>"><?= h($lm[0]) ?></span></td>
                  <?php foreach (CV_MAT as $mk => $_): ?><td class="num"><?= $cheo[$k][$mk] ?></td><?php endforeach; ?>
                  <td class="num"><strong><?= $theoLoai[$k] ?></strong></td></tr>
              <?php endforeach; ?>
                <tr class="tot"><td>Tổng</td><?php foreach (CV_MAT as $mk => $_): ?><td class="num"><?= $theoMat[$mk] ?></td><?php endforeach; ?><td class="num"><?= $T ?></td></tr>
              </tbody>
            </table>
          </div>
        </section>

        <div class="grid2">
          <section class="card"><h3>Gửi Phòng (phúc đáp)</h3><?php hb($phong, '#0f9d6b'); ?></section>
        </div>

        <section class="card">
          <h3>Danh sách văn bản (<?= $T ?>)</h3>
          <div class="table-wrap">
            <table class="dm-table">
              <thead><tr><th>Ngày làm</th><th>Loại</th><th>Số CVKHBC</th><th>Người làm</th><th>Gửi Phòng (phúc đáp)</th><th>Nơi nhận</th><th>Độ mật</th><th>Nội dung</th><th>Ghi chú</th><th>File</th><th>Thao tác</th></tr></thead>
              <tbody>
              <?php foreach ($rows as $r): $lm = CV_LOAI[$r['loai']] ?? [$r['loai'], '#7b8196']; $mm = CV_MAT[$r['do_mat']] ?? [$r['do_mat'], '#7b8196']; ?>
                <tr>
                  <td><?= date('d/m/Y', strtotime($r['ngay_lam'])) ?></td>
                  <td><span class="badge" style="background:<?= $lm[1] ?>1a;color:<?= $lm[1] ?>"><?= h($lm[0]) ?></span></td>
                  <td><strong><?= h($r['so_cvkhbc']) ?></strong></td>
                  <td><?= h($r['nguoi_lam']) ?></td>
                  <td><?= h($r['gui_phong']) ?></td>
                  <td><?= h($r['noi_nhan']) ?></td>
                  <td><span class="badge" style="background:<?= $mm[1] ?>1a;color:<?= $mm[1] ?>"><?= h($mm[0]) ?></span></td>
                  <td><div class="cut" title="<?= h($r['noi_dung']) ?>"><?= h($r['noi_dung']) ?></div></td>
                  <td><div class="cut" title="<?= h($r['ghi_chu']) ?>"><?= h($r['ghi_chu']) ?></div></td>
                  <td><?php if ($r['file_luu']): ?><a class="file" href="cvkhbc_tai.php?id=<?= (int)$r['id'] ?>" title="Tải về"><?= h($r['file_goc']) ?></a><br><span class="note"><?= cv_dung_luong($r['file_kich_thuoc']) ?></span><?php endif; ?></td>
                  <td><div class="t-act">
                    <button type="button" class="b-view" data-row="<?= h(json_encode($r, JSON_UNESCAPED_UNICODE)) ?>" onclick="openView(this)">Xem</button>
                    <button type="button" class="b-edit" data-row="<?= h(json_encode($r, JSON_UNESCAPED_UNICODE)) ?>" onclick="openEdit(this)">Sửa</button>
                    <form method="POST" onsubmit="return confirm('Xóa văn bản này (kèm file đính kèm nếu có)?')" style="margin:0"><?= auth_csrf_field() ?>
                      <input type="hidden" name="action" value="delete"><input type="hidden" name="row_id" value="<?= (int)$r['id'] ?>">
                      <button type="submit" class="b-del">Xóa</button>
                    </form>
                  </div></td>
                </tr>
              <?php endforeach; ?>
              <?php if (!$rows): ?><tr><td colspan="11" class="none">Chưa có văn bản nào. Bấm “+ Thêm văn bản” để bắt đầu.</td></tr><?php endif; ?>
              </tbody>
            </table>
          </div>
        </section>
      </div>

      <!-- Thêm / sửa -->
      <div id="cvModal" class="modal">
        <div class="modal-content wide">
          <span class="close-btn" onclick="closeModals()">&times;</span>
          <h2 id="cvTitle" style="font-size:1.3rem">Thêm văn bản</h2>
          <form id="cvForm" method="POST" enctype="multipart/form-data" class="grid-form"><?= auth_csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="row_id">
            <div class="form-group"><label for="cv-loai">Loại:</label>
              <select id="cv-loai" name="loai" required>
                <?php foreach (CV_LOAI as $k => $m): ?><option value="<?= $k ?>"><?= h($m[0]) ?></option><?php endforeach; ?>
              </select></div>
            <div class="form-group"><label for="cv-ngay">Ngày làm:</label>
              <input type="date" id="cv-ngay" name="ngay" required>
              <label class="auto-date"><input type="checkbox" id="cv-auto" name="ngay_tu_dong" value="1"> Tự động lấy ngày hôm nay</label></div>
            <div class="form-group"><label for="cv-nguoi">Người làm:</label><input type="text" id="cv-nguoi" name="nguoi_lam" list="dl-nguoi" required></div>
            <div class="form-group"><label for="cv-so">Số CVKHBC:</label><input type="text" id="cv-so" name="so_cvkhbc" placeholder="Ví dụ: 125/KH-P1"></div>
            <div class="form-group"><label for="cv-gui">Gửi Phòng (phúc đáp):</label><input type="text" id="cv-gui" name="gui_phong" list="dl-phong" placeholder="Phòng nhận phúc đáp"></div>
            <div class="form-group"><label for="cv-nhan">Nơi nhận:</label><input type="text" id="cv-nhan" name="noi_nhan" list="dl-nhan"></div>
            <div class="form-group"><label for="cv-mat">Độ mật:</label>
              <select id="cv-mat" name="do_mat">
                <?php foreach (CV_MAT as $k => $m): ?><option value="<?= $k ?>"><?= h($m[0]) ?></option><?php endforeach; ?>
              </select></div>
            <div class="form-group"><label for="cv-file">File đính kèm:</label>
              <input type="file" id="cv-file" name="file" accept=".<?= implode(',.', CV_FILE_OK) ?>">
              <div id="cv-curfile" class="cur-file" style="display:none"></div></div>
            <div class="form-group full-width"><label for="cv-nd">Nội dung:</label><textarea id="cv-nd" name="noi_dung" style="height:120px"></textarea></div>
            <div class="form-group full-width"><label for="cv-gc">Ghi chú:</label><textarea id="cv-gc" name="ghi_chu"></textarea></div>
            <datalist id="dl-nguoi"><?php foreach ($dsNguoi as $n): ?><option value="<?= h($n) ?>"><?php endforeach; ?></datalist>
            <datalist id="dl-phong"><?php foreach ($dsPhong as $n): ?><option value="<?= h($n) ?>"><?php endforeach; ?></datalist>
            <datalist id="dl-nhan"><?php foreach ($dsNhan as $n): ?><option value="<?= h($n) ?>"><?php endforeach; ?></datalist>
            <button class="add-task-btn full-width" type="submit">Lưu</button>
          </form>
        </div>
      </div>

      <!-- Xem chi tiết -->
      <div id="vwModal" class="modal">
        <div class="modal-content wide">
          <span class="close-btn" onclick="closeModals()">&times;</span>
          <h2 id="vwTitle" style="font-size:1.3rem">Chi tiết văn bản</h2>
          <dl class="view-grid" id="vwBody"></dl>
        </div>
      </div>
    </div>
  </div>

  <script>
    var LOAI = <?= json_encode(array_map(fn($m) => $m[0], CV_LOAI), JSON_UNESCAPED_UNICODE) ?>;
    var MAT  = <?= json_encode(array_map(fn($m) => $m[0], CV_MAT), JSON_UNESCAPED_UNICODE) ?>;
    var cvModal = document.getElementById('cvModal'), vwModal = document.getElementById('vwModal'), f = document.getElementById('cvForm');
    var auto = document.getElementById('cv-auto'), ngay = document.getElementById('cv-ngay');
    function today() { var d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
    function closeModals() { cvModal.style.display = 'none'; vwModal.style.display = 'none'; }
    // Ô "Tự động lấy ngày hôm nay": tích -> khóa ô ngày và điền hôm nay; bỏ tích -> tự điền ngày khác
    function syncAuto() {
      ngay.readOnly = auto.checked; ngay.classList.toggle('lock', auto.checked);
      if (auto.checked) ngay.value = today();
    }
    auto.addEventListener('change', syncAuto);
    function openAdd() {
      f.reset(); f.elements['row_id'].value = '';
      auto.checked = true; syncAuto();
      f.elements['nguoi_lam'].value = localStorage.getItem('cvkhbc_nguoi') || '';
      document.getElementById('cv-curfile').style.display = 'none';
      document.getElementById('cvTitle').textContent = 'Thêm văn bản'; cvModal.style.display = 'block';
    }
    function openEdit(btn) {
      var d = JSON.parse(btn.getAttribute('data-row')); f.reset();
      f.elements['row_id'].value = d.id; f.elements['loai'].value = d.loai; f.elements['do_mat'].value = d.do_mat;
      auto.checked = false; syncAuto(); ngay.value = d.ngay_lam;
      ['nguoi_lam','so_cvkhbc','gui_phong','noi_nhan','noi_dung','ghi_chu'].forEach(function (k) { f.elements[k].value = d[k] || ''; });
      var cf = document.getElementById('cv-curfile');
      if (d.file_luu) {
        cf.innerHTML = 'Đang có: <a class="file" href="cvkhbc_tai.php?id=' + d.id + '">' + escapeHtml(d.file_goc) + '</a><br>'
          + '<label class="auto-date"><input type="checkbox" name="xoa_file" value="1"> Xóa file này (hoặc chọn file mới để thay)</label>';
        cf.style.display = 'block';
      } else cf.style.display = 'none';
      document.getElementById('cvTitle').textContent = 'Sửa văn bản'; cvModal.style.display = 'block';
    }
    function escapeHtml(s) { return String(s).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
    function openView(btn) {
      var d = JSON.parse(btn.getAttribute('data-row'));
      var parts = d.ngay_lam.split('-'), rows = [
        ['Loại', LOAI[d.loai] || d.loai], ['Ngày làm', parts[2] + '/' + parts[1] + '/' + parts[0]], ['Người làm', d.nguoi_lam],
        ['Số CVKHBC', d.so_cvkhbc], ['Gửi Phòng (phúc đáp)', d.gui_phong], ['Nơi nhận', d.noi_nhan],
        ['Độ mật', MAT[d.do_mat] || d.do_mat], ['Nội dung', d.noi_dung], ['Ghi chú', d.ghi_chu]
      ], html = '';
      rows.forEach(function (r) { html += '<dt>' + r[0] + '</dt><dd>' + (escapeHtml(r[1] || '') || '—') + '</dd>'; });
      html += '<dt>File</dt><dd>' + (d.file_luu ? '<a class="file" href="cvkhbc_tai.php?id=' + d.id + '">' + escapeHtml(d.file_goc) + '</a>' : '—') + '</dd>';
      document.getElementById('vwBody').innerHTML = html;
      document.getElementById('vwTitle').textContent = (LOAI[d.loai] || 'Văn bản') + (d.so_cvkhbc ? ' số ' + d.so_cvkhbc : '');
      vwModal.style.display = 'block';
    }
    f.addEventListener('submit', function () { localStorage.setItem('cvkhbc_nguoi', f.elements['nguoi_lam'].value); });
    window.addEventListener('click', function (e) { if (e.target === cvModal || e.target === vwModal) closeModals(); });
  </script>
</body>
</html>
