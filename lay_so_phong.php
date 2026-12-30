<?php
require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/auth.php';
auth_require_login();

// Cấu hình phạm vi: sau này có thể nhân bản sang lay_so_doi.php bằng cách đổi $LOAI = 'doi'
$LOAI = 'phong';
$TEN_PHAM_VI = 'Phòng';
$MA_SUA_MAC_DINH = 'P7';

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function cv_valid_date(?string $s): string {
    $s = trim((string)$s);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
        [$y, $m, $d] = array_map('intval', explode('-', $s));
        if (checkdate($m, $d, $y)) return $s;
    }
    return '';
}

function cv_fmt_dmy(?string $ymd): string {
    $ymd = cv_valid_date($ymd);
    if ($ymd === '') return '';
    [$y, $m, $d] = explode('-', $ymd);
    return "$d/$m/$y";
}

// Tự tạo bảng dùng chung cho cả Lấy số Phòng ('phong') và Lấy số Đội ('doi') với bộ đếm tách biệt
$conn->query("CREATE TABLE IF NOT EXISTS so_cong_van (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    loai ENUM('phong','doi') NOT NULL DEFAULT 'phong',
    nam SMALLINT UNSIGNED NOT NULL,
    so_thu_tu INT UNSIGNED NOT NULL,
    so_cv VARCHAR(100) NOT NULL,
    ngay DATE NOT NULL,
    noi_dung TEXT NULL,
    phuc_dap_cv VARCHAR(255) NULL,
    noi_nhan VARCHAR(255) NULL,
    nguoi_xu_ly VARCHAR(255) NULL,
    nguoi_ky VARCHAR(255) NULL,
    do_mat VARCHAR(50) NOT NULL DEFAULT 'Thường',
    ghi_chu TEXT NULL,
    trang_thai VARCHAR(255) NULL,
    file_goc VARCHAR(255) NULL,
    file_luu VARCHAR(255) NULL,
    nguoi_tao VARCHAR(120) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_loai_nam_stt (loai, nam, so_thu_tu),
    KEY idx_loai_ngay (loai, ngay)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$UPLOAD_DIR = __DIR__ . '/uploads_so_cv';
if (!is_dir($UPLOAD_DIR)) {
    @mkdir($UPLOAD_DIR, 0755, true);
}

$DO_MAT_OPTIONS = ['Thường', 'Mật', 'Tối mật', 'Tuyệt mật'];
$ALLOWED_EXT = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'jpg', 'jpeg', 'png', 'zip', 'rar', '7z'];
$MAX_FILE_BYTES = 20 * 1024 * 1024; // 20 MB

// Tải file đính kèm an toàn
if (isset($_GET['tai']) && ctype_digit((string)$_GET['tai'])) {
    $dlId = (int)$_GET['tai'];
    $st = $conn->prepare("SELECT file_goc, file_luu FROM so_cong_van WHERE id = ? AND loai = ? LIMIT 1");
    $st->bind_param('is', $dlId, $LOAI);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if ($row && !empty($row['file_luu'])) {
        $fullPath = $UPLOAD_DIR . '/' . basename($row['file_luu']);
        if (is_file($fullPath)) {
            $downloadName = preg_replace('/[^\w\-. ()\x{00C0}-\x{1EF9}]/u', '_', (string)($row['file_goc'] ?: $row['file_luu']));
            header('Content-Description: File Transfer');
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . $downloadName . '"');
            header('Content-Length: ' . filesize($fullPath));
            readfile($fullPath);
            exit;
        }
    }
    http_response_code(404);
    exit('Không tìm thấy tệp đính kèm.');
}

// Hàm xử lý tải file lên
function cv_handle_upload(string $uploadDir, array $allowedExt, int $maxBytes): array {
    if (empty($_FILES['file_dinh_kem']) || ($_FILES['file_dinh_kem']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'has_file' => false, 'goc' => null, 'luu' => null, 'err' => ''];
    }
    $f = $_FILES['file_dinh_kem'];
    if ($f['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'err' => 'Tải tệp thất bại (mã lỗi ' . (int)$f['error'] . ').'];
    }
    if ((int)$f['size'] > $maxBytes) {
        return ['ok' => false, 'err' => 'Tệp đính kèm vượt quá dung lượng cho phép (20 MB).'];
    }
    $origName = basename((string)$f['name']);
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    if (!in_array($ext, $allowedExt, true)) {
        return ['ok' => false, 'err' => 'Định dạng tệp .' . $ext . ' không được phép tải lên.'];
    }
    $stored = date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    $dest = $uploadDir . '/' . $stored;
    if (!move_uploaded_file($f['tmp_name'], $dest)) {
        return ['ok' => false, 'err' => 'Không thể lưu tệp lên máy chủ.'];
    }
    return ['ok' => true, 'has_file' => true, 'goc' => $origName, 'luu' => $stored, 'err' => ''];
}

$flashOk = '';
$flashErr = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save_cv') {
        $editId = ctype_digit((string)($_POST['edit_id'] ?? '')) ? (int)$_POST['edit_id'] : 0;
        $ngay = cv_valid_date($_POST['ngay'] ?? '') ?: date('Y-m-d');
        $nam = (int)substr($ngay, 0, 4);
        $soCvInput = trim((string)($_POST['so_cv'] ?? ''));
        $noiDung = trim((string)($_POST['noi_dung'] ?? ''));
        $phucDap = trim((string)($_POST['phuc_dap_cv'] ?? ''));
        $noiNhan = trim((string)($_POST['noi_nhan'] ?? ''));
        $nguoiXuLy = trim((string)($_POST['nguoi_xu_ly'] ?? ''));
        $nguoiKy = trim((string)($_POST['nguoi_ky'] ?? ''));
        $doMat = trim((string)($_POST['do_mat'] ?? 'Thường'));
        if (!in_array($doMat, $DO_MAT_OPTIONS, true)) $doMat = 'Thường';
        $ghiChu = trim((string)($_POST['ghi_chu'] ?? ''));
        $trangThai = trim((string)($_POST['trang_thai'] ?? ''));
        $removeFile = !empty($_POST['xoa_file']);
        $nguoiTao = auth_current_username();

        $up = cv_handle_upload($UPLOAD_DIR, $ALLOWED_EXT, $MAX_FILE_BYTES);
        if (!$up['ok']) {
            $flashErr = $up['err'];
        } elseif ($editId > 0) {
            // Cập nhật bản ghi đã có
            $stOld = $conn->prepare("SELECT file_goc, file_luu, so_cv, so_thu_tu, nam FROM so_cong_van WHERE id = ? AND loai = ? LIMIT 1");
            $stOld->bind_param('is', $editId, $LOAI);
            $stOld->execute();
            $old = $stOld->get_result()->fetch_assoc();
            $stOld->close();

            if (!$old) {
                $flashErr = 'Không tìm thấy công văn cần sửa.';
            } else {
                $finalSoCv = $soCvInput !== '' ? $soCvInput : (string)$old['so_cv'];
                $fileGoc = $old['file_goc'];
                $fileLuu = $old['file_luu'];
                if ($up['has_file']) {
                    if ($fileLuu && is_file($UPLOAD_DIR . '/' . basename($fileLuu))) {
                        @unlink($UPLOAD_DIR . '/' . basename($fileLuu));
                    }
                    $fileGoc = $up['goc'];
                    $fileLuu = $up['luu'];
                } elseif ($removeFile) {
                    if ($fileLuu && is_file($UPLOAD_DIR . '/' . basename($fileLuu))) {
                        @unlink($UPLOAD_DIR . '/' . basename($fileLuu));
                    }
                    $fileGoc = null;
                    $fileLuu = null;
                }

                $stUpd = $conn->prepare("UPDATE so_cong_van SET ngay=?, so_cv=?, noi_dung=?, phuc_dap_cv=?, noi_nhan=?, nguoi_xu_ly=?, nguoi_ky=?, do_mat=?, ghi_chu=?, trang_thai=?, file_goc=?, file_luu=? WHERE id=? AND loai=?");
                $stUpd->bind_param('ssssssssssssis', $ngay, $finalSoCv, $noiDung, $phucDap, $noiNhan, $nguoiXuLy, $nguoiKy, $doMat, $ghiChu, $trangThai, $fileGoc, $fileLuu, $editId, $LOAI);
                if ($stUpd->execute()) {
                    $stUpd->close();
                    header('Location: ' . basename(__FILE__) . '?msg=updated&so=' . rawurlencode($finalSoCv));
                    exit;
                }
                $flashErr = 'Không thể cập nhật: ' . $stUpd->error;
                $stUpd->close();
            }
        } else {
            // Thêm mới + tự động cấp số tuần tự theo (loai, nam) trong transaction
            $conn->begin_transaction();
            try {
                $stMax = $conn->prepare("SELECT COALESCE(MAX(so_thu_tu), 0) AS max_stt FROM so_cong_van WHERE loai = ? AND nam = ? FOR UPDATE");
                $stMax->bind_param('si', $LOAI, $nam);
                $stMax->execute();
                $maxStt = (int)($stMax->get_result()->fetch_assoc()['max_stt'] ?? 0);
                $stMax->close();

                $nextStt = $maxStt + 1;
                $autoSoCv = str_pad((string)$nextStt, 2, '0', STR_PAD_LEFT) . '/' . $nam . '-' . $MA_SUA_MAC_DINH;
                $finalSoCv = $soCvInput !== '' ? $soCvInput : $autoSoCv;

                $fileGoc = $up['has_file'] ? $up['goc'] : null;
                $fileLuu = $up['has_file'] ? $up['luu'] : null;

                $stIns = $conn->prepare("INSERT INTO so_cong_van (loai, nam, so_thu_tu, so_cv, ngay, noi_dung, phuc_dap_cv, noi_nhan, nguoi_xu_ly, nguoi_ky, do_mat, ghi_chu, trang_thai, file_goc, file_luu, nguoi_tao) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stIns->bind_param('siisssssssssssss', $LOAI, $nam, $nextStt, $finalSoCv, $ngay, $noiDung, $phucDap, $noiNhan, $nguoiXuLy, $nguoiKy, $doMat, $ghiChu, $trangThai, $fileGoc, $fileLuu, $nguoiTao);
                $stIns->execute();
                $stIns->close();
                $conn->commit();

                header('Location: ' . basename(__FILE__) . '?msg=added&so=' . rawurlencode($finalSoCv));
                exit;
            } catch (Throwable $e) {
                $conn->rollback();
                if ($up['has_file'] && $up['luu'] && is_file($UPLOAD_DIR . '/' . basename($up['luu']))) {
                    @unlink($UPLOAD_DIR . '/' . basename($up['luu']));
                }
                $flashErr = 'Lỗi khi cấp số công văn tự động: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'delete_cv') {
        $delId = ctype_digit((string)($_POST['delete_id'] ?? '')) ? (int)$_POST['delete_id'] : 0;
        if ($delId > 0) {
            $stOld = $conn->prepare("SELECT file_luu FROM so_cong_van WHERE id = ? AND loai = ? LIMIT 1");
            $stOld->bind_param('is', $delId, $LOAI);
            $stOld->execute();
            $old = $stOld->get_result()->fetch_assoc();
            $stOld->close();

            $stDel = $conn->prepare("DELETE FROM so_cong_van WHERE id = ? AND loai = ?");
            $stDel->bind_param('is', $delId, $LOAI);
            if ($stDel->execute()) {
                if ($old && !empty($old['file_luu'])) {
                    $fp = $UPLOAD_DIR . '/' . basename($old['file_luu']);
                    if (is_file($fp)) @unlink($fp);
                }
                $stDel->close();
                header('Location: ' . basename(__FILE__) . '?msg=deleted');
                exit;
            }
            $stDel->close();
            $flashErr = 'Không thể xóa bản ghi.';
        }
    }
}

if (($_GET['msg'] ?? '') === 'added') $flashOk = 'Đã cấp số và lưu công văn: ' . ($_GET['so'] ?? '');
if (($_GET['msg'] ?? '') === 'updated') $flashOk = 'Đã cập nhật công văn: ' . ($_GET['so'] ?? '');
if (($_GET['msg'] ?? '') === 'deleted') $flashOk = 'Đã xóa bản ghi công văn.';

// Lấy bản ghi đang sửa (nếu có)
$editRow = null;
if (isset($_GET['edit']) && ctype_digit((string)$_GET['edit'])) {
    $eId = (int)$_GET['edit'];
    $stE = $conn->prepare("SELECT * FROM so_cong_van WHERE id = ? AND loai = ? LIMIT 1");
    $stE->bind_param('is', $eId, $LOAI);
    $stE->execute();
    $editRow = $stE->get_result()->fetch_assoc() ?: null;
    $stE->close();
}

// Tính số tiếp theo dự kiến của năm hiện tại
$curYear = (int)date('Y');
$stNext = $conn->prepare("SELECT COALESCE(MAX(so_thu_tu), 0) AS max_stt, COUNT(*) AS cnt FROM so_cong_van WHERE loai = ? AND nam = ?");
$stNext->bind_param('si', $LOAI, $curYear);
$stNext->execute();
$statCur = $stNext->get_result()->fetch_assoc() ?: ['max_stt' => 0, 'cnt' => 0];
$stNext->close();
$nextPreview = str_pad((string)((int)$statCur['max_stt'] + 1), 2, '0', STR_PAD_LEFT) . '/' . $curYear . '-' . $MA_SUA_MAC_DINH;

// Bộ lọc & tìm kiếm
$q = trim((string)($_GET['q'] ?? ''));
$tuNgay = cv_valid_date($_GET['tu_ngay'] ?? '');
$denNgay = cv_valid_date($_GET['den_ngay'] ?? '');
$locDoMat = trim((string)($_GET['do_mat'] ?? ''));
$locNam = ctype_digit((string)($_GET['nam'] ?? '')) ? (int)$_GET['nam'] : 0;
$filterOpen = ($tuNgay !== '' || $denNgay !== '' || $locDoMat !== '' || $locNam > 0);

$where = ["loai = ?"];
$params = [$LOAI];
$types = 's';

if ($q !== '') {
    $where[] = "(so_cv LIKE ? OR phuc_dap_cv LIKE ? OR noi_nhan LIKE ? OR noi_dung LIKE ? OR nguoi_xu_ly LIKE ? OR nguoi_ky LIKE ? OR ghi_chu LIKE ? OR trang_thai LIKE ?)";
    $like = '%' . $q . '%';
    for ($i = 0; $i < 8; $i++) {
        $params[] = $like;
        $types .= 's';
    }
}
if ($tuNgay !== '') { $where[] = "ngay >= ?"; $params[] = $tuNgay; $types .= 's'; }
if ($denNgay !== '') { $where[] = "ngay <= ?"; $params[] = $denNgay; $types .= 's'; }
if ($locDoMat !== '' && in_array($locDoMat, $DO_MAT_OPTIONS, true)) { $where[] = "do_mat = ?"; $params[] = $locDoMat; $types .= 's'; }
if ($locNam > 0) { $where[] = "nam = ?"; $params[] = $locNam; $types .= 'i'; }

$sqlList = "SELECT * FROM so_cong_van WHERE " . implode(' AND ', $where) . " ORDER BY nam DESC, so_thu_tu DESC, id DESC LIMIT 300";
$stList = $conn->prepare($sqlList);
$stList->bind_param($types, ...$params);
$stList->execute();
$rows = $stList->get_result()->fetch_all(MYSQLI_ASSOC);
$stList->close();

// Giá trị mặc định trên form
$fNgay = $editRow['ngay'] ?? date('Y-m-d');
$fSoCv = $editRow['so_cv'] ?? '';
$fNoiDung = $editRow['noi_dung'] ?? '';
$fPhucDap = $editRow['phuc_dap_cv'] ?? '';
$fNoiNhan = $editRow['noi_nhan'] ?? '';
$fNguoiXuLy = $editRow ? (string)$editRow['nguoi_xu_ly'] : auth_current_username();
$fNguoiKy = $editRow['nguoi_ky'] ?? '';
$fDoMat = $editRow['do_mat'] ?? 'Thường';
$fGhiChu = $editRow['ghi_chu'] ?? '';
$fTrangThai = $editRow['trang_thai'] ?? '';
$conn->close();
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Tự động lấy số của<?= h($TEN_PHAM_VI) ?> - Quản lý giải mã</title>
  <link rel="stylesheet" href="style.css?v=<?= @filemtime(__DIR__ . '/style.css') ?>">
  <style>
    .ls-wrap { width: 100%; max-width: 100%; min-width: 0; text-align: left; display: flex; flex-direction: column; gap: 16px; }
    .ls-header { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; }
    .ls-title { font-size: 1.35rem; font-weight: 700; color: #1f2340; letter-spacing: 0.01em; }
    .ls-stat { font-size: 13px; color: #4a5370; background: #eef1fb; border: 1px solid #d9e0f5; padding: 6px 12px; border-radius: 99px; }
    .ls-stat b { color: #2457c5; }

    .alert { padding: 10px 14px; border-radius: 9px; font-size: 14px; font-weight: 500; }
    .alert-ok { background: #dcf6ea; color: #0b7a53; border: 1px solid #a6e3c6; }
    .alert-err { background: #ffe5e6; color: #b42329; border: 1px solid #f5b8bc; }

    .ls-card { background: #fff; border: 1px solid #dde2f0; border-radius: 12px; padding: 18px 20px; box-shadow: 0 2px 8px rgba(30,40,80,0.05); min-width: 0; max-width: 100%; }
    .ls-grid { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: 12px 14px; }
    .col-6 { grid-column: span 6; }
    .col-7 { grid-column: span 7; }
    .col-5 { grid-column: span 5; }
    .col-12 { grid-column: span 12; }

    .fl-box { position: relative; display: flex; flex-direction: column; }
    .fl-box label { font-size: 12px; font-weight: 600; color: #4f5976; margin-bottom: 4px; }
    .fl-box input[type="text"],
    .fl-box input[type="date"],
    .fl-box select {
      width: 100%; padding: 9px 12px; border: 1px solid #c9d1e4; border-radius: 7px;
      font: inherit; font-size: 14px; color: #1f2340; background: #fff; outline: none; transition: border-color .15s, box-shadow .15s;
    }
    .fl-box input:focus, .fl-box select:focus { border-color: #1967d2; box-shadow: 0 0 0 3px rgba(25,103,210,0.12); }
    .fl-hint { font-size: 11.5px; color: #717b98; margin-top: 3px; }

    .dropzone {
      display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap;
      border: 1.5px dashed #b9c5e0; border-radius: 8px; padding: 11px 14px; background: #f8faff; transition: border-color .15s, background .15s;
    }
    .dropzone.drag { border-color: #1967d2; background: #ebf3ff; }
    .dropzone-text { font-size: 13.5px; color: #5b6583; }
    .btn-pick { padding: 7px 14px; border: 1px dashed #6b88c9; background: #fff; color: #1e4ea1; border-radius: 7px; font: inherit; font-size: 13.5px; font-weight: 600; cursor: pointer; }
    .btn-pick:hover { background: #eef4ff; }

    .ls-toolbar { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-top: 14px; padding-top: 14px; border-top: 1px solid #eaedf6; }
    .toolbar-left { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; flex: 1; min-width: 240px; }
    .search-box { position: relative; flex: 1; max-width: 420px; min-width: 180px; }
    .search-box input { width: 100%; padding: 8px 12px 8px 34px; border: 1px solid #cdd5e7; border-radius: 8px; font: inherit; font-size: 14px; }
    .search-box::before { content: "\1F50D"; position: absolute; left: 10px; top: 50%; transform: translateY(-50%); font-size: 13px; opacity: .55; pointer-events: none; }

    .btn-primary { padding: 9px 22px; background: #1a66cc; color: #fff; border: none; border-radius: 8px; font: inherit; font-size: 14px; font-weight: 600; cursor: pointer; transition: .15s; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; }
    .btn-primary:hover { background: #1553a8; }
    .btn-filter { padding: 8px 16px; background: #1e6fd9; color: #fff; border: none; border-radius: 8px; font: inherit; font-size: 13.5px; font-weight: 600; cursor: pointer; }
    .btn-filter:hover { background: #1659b2; }
    .btn-ghost { padding: 8px 14px; background: #eef1f9; color: #36415c; border: 1px solid #d5dceb; border-radius: 8px; font: inherit; font-size: 13.5px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; }

    .filter-panel { display: none; margin-top: 12px; padding: 12px 14px; background: #f6f8fd; border: 1px solid #dce3f3; border-radius: 9px; }
    .filter-panel.open { display: block; }
    .filter-row { display: flex; flex-wrap: wrap; gap: 10px 12px; align-items: flex-end; }
    .filter-row > div { display: flex; flex-direction: column; min-width: 135px; }
    .filter-row label { font-size: 12px; color: #5b6583; margin-bottom: 3px; font-weight: 600; }
    .filter-row input, .filter-row select { padding: 7px 10px; border: 1px solid #ccd4e6; border-radius: 7px; font: inherit; font-size: 13.5px; }

    .table-wrap { width: 100%; max-width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; border: 1px solid #dfe4f0; border-radius: 10px; }
    .ls-table { width: 100%; border-collapse: collapse; font-size: 13.5px; min-width: 980px; }
    .ls-table th, .ls-table td { border-bottom: 1px solid #e7ebf5; border-right: 1px solid #eef1f7; padding: 9px 10px; text-align: left; vertical-align: top; }
    .ls-table th { background: #eff3fb; color: #1f2340; font-weight: 700; white-space: nowrap; position: sticky; top: 0; z-index: 2; }
    .ls-table tr:hover td { background: #f8faff; }
    .ls-table td.c, .ls-table th.c { text-align: center; white-space: nowrap; }
    .cv-num { font-weight: 700; color: #1757b3; white-space: nowrap; }

    .dm-badge { display: inline-block; padding: 2px 9px; border-radius: 99px; font-size: 12px; font-weight: 600; white-space: nowrap; }
    .dm-thuong { background: #eef1f6; color: #4a5568; }
    .dm-mat { background: #fff3d6; color: #9a6700; }
    .dm-toi { background: #ffe4e6; color: #c0262c; }
    .dm-tuyet { background: #3b1322; color: #fff; }

    .act-links { display: flex; gap: 6px; justify-content: center; white-space: nowrap; }
    .btn-sm { padding: 4px 10px; border-radius: 6px; font-size: 12.5px; font-weight: 600; text-decoration: none; border: 1px solid; cursor: pointer; background: #fff; font-family: inherit; }
    .btn-edit { color: #1a66cc; border-color: #b7d2f7; }
    .btn-edit:hover { background: #1a66cc; color: #fff; }
    .btn-del { color: #d62839; border-color: #f4bec4; }
    .btn-del:hover { background: #d62839; color: #fff; }
    .empty-row { text-align: center !important; color: #7c86a3; font-style: italic; padding: 22px !important; }

    @media (max-width: 760px) {
      .col-6, .col-7, .col-5 { grid-column: span 12; }
    }
  </style>
</head>
<body>
  <div class="container">
    <div class="container-card">
      <?php require __DIR__ . '/sidebar.php'; ?>

      <div class="ls-wrap">
        <div class="ls-header">
          <div class="ls-title">LẤY SỐ <?= h(mb_strtoupper($TEN_PHAM_VI, 'UTF-8')) ?></div>
          <div class="ls-stat">
            Năm <?= $curYear ?>: <b><?= (int)$statCur['cnt'] ?></b> văn bản · Số tự động tiếp theo: <b><?= h($nextPreview) ?></b>
          </div>
        </div>

        <?php if ($flashOk !== ''): ?><div class="alert alert-ok"><?= h($flashOk) ?></div><?php endif; ?>
        <?php if ($flashErr !== ''): ?><div class="alert alert-err"><?= h($flashErr) ?></div><?php endif; ?>

        <section class="ls-card">
          <form method="POST" enctype="multipart/form-data" id="cvForm">
            <?= auth_csrf_field() ?>
            <input type="hidden" name="action" value="save_cv">
            <input type="hidden" name="edit_id" value="<?= $editRow ? (int)$editRow['id'] : 0 ?>">

            <div class="ls-grid">
              <div class="fl-box col-6">
                <label for="ngay">Ngày</label>
                <input type="date" id="ngay" name="ngay" value="<?= h($fNgay) ?>" required>
              </div>
              <div class="fl-box col-6">
                <label for="so_cv">Số công văn</label>
                <input type="text" id="so_cv" name="so_cv" value="<?= h($fSoCv) ?>" placeholder="Tự động lấy số (dự kiến: <?= h($nextPreview) ?>)">
                <?php if (!$editRow): ?>
                  <span class="fl-hint">Để trống để hệ thống tự cấp số kế tiếp riêng cho <?= h($TEN_PHAM_VI) ?>.</span>
                <?php endif; ?>
              </div>

              <div class="fl-box col-12">
                <label for="noi_dung">Nội dung</label>
                <input type="text" id="noi_dung" name="noi_dung" value="<?= h($fNoiDung) ?>" placeholder="Trích yếu / nội dung công văn..." required>
              </div>

              <div class="fl-box col-6">
                <label for="phuc_dap_cv">Phúc đáp CV</label>
                <input type="text" id="phuc_dap_cv" name="phuc_dap_cv" value="<?= h($fPhucDap) ?>" placeholder="Số công văn phúc đáp (nếu có)">
              </div>
              <div class="fl-box col-6">
                <label for="noi_nhan">Nơi nhận</label>
                <input type="text" id="noi_nhan" name="noi_nhan" value="<?= h($fNoiNhan) ?>" placeholder="Đơn vị nhận văn bản">
              </div>

              <div class="fl-box col-12">
                <label for="nguoi_xu_ly">Người xử lý</label>
                <input type="text" id="nguoi_xu_ly" name="nguoi_xu_ly" value="<?= h($fNguoiXuLy) ?>" placeholder="Họ tên / mã cán bộ xử lý">
              </div>

              <div class="fl-box col-12">
                <label for="nguoi_ky">Người ký</label>
                <input type="text" id="nguoi_ky" name="nguoi_ky" value="<?= h($fNguoiKy) ?>" placeholder="Họ tên / chức vụ người ký">
              </div>

              <div class="fl-box col-7">
                <label for="do_mat">Độ mật</label>
                <select id="do_mat" name="do_mat">
                  <?php foreach ($DO_MAT_OPTIONS as $dm): ?>
                    <option value="<?= h($dm) ?>" <?= $fDoMat === $dm ? 'selected' : '' ?>><?= h($dm) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="fl-box col-5">
                <label for="ghi_chu">Ghi chú</label>
                <input type="text" id="ghi_chu" name="ghi_chu" value="<?= h($fGhiChu) ?>" placeholder="Ghi chú thêm (nếu có)">
              </div>

              <div class="fl-box col-12">
                <label for="trang_thai">Trạng thái</label>
                <input type="text" id="trang_thai" name="trang_thai" value="<?= h($fTrangThai) ?>" placeholder="Cập nhật trạng thái mới">
              </div>

              <div class="fl-box col-12">
                <label>File đính kèm</label>
                <div class="dropzone" id="dropZone">
                  <span class="dropzone-text" id="fileLabel">
                    <?php if ($editRow && !empty($editRow['file_goc'])): ?>
                      Đang đính kèm: <b><?= h($editRow['file_goc']) ?></b>
                    <?php else: ?>
                      Kéo thả file vào đây hoặc bấm Chọn file
                    <?php endif; ?>
                  </span>
                  <div style="display:flex;gap:8px;align-items:center">
                    <?php if ($editRow && !empty($editRow['file_goc'])): ?>
                      <label style="display:inline-flex;align-items:center;gap:4px;font-size:13px;color:#b42329;margin:0;cursor:pointer">
                        <input type="checkbox" name="xoa_file" value="1"> Gỡ file cũ
                      </label>
                    <?php endif; ?>
                    <input type="file" id="fileInput" name="file_dinh_kem" style="display:none">
                    <button type="button" class="btn-pick" onclick="document.getElementById('fileInput').click()">+ Chọn file</button>
                  </div>
                </div>
              </div>
            </div>

            <div class="ls-toolbar">
              <div class="toolbar-left">
                <button type="button" class="btn-filter" onclick="document.getElementById('filterPanel').classList.toggle('open')">Lọc</button>
                <div class="search-box">
                  <input type="text" id="quickSearch" value="<?= h($q) ?>" placeholder="Tìm kiếm số CV, nội dung, nơi nhận, người xử lý...">
                </div>
                <?php if ($q !== '' || $filterOpen): ?>
                  <a class="btn-ghost" href="<?= h(basename(__FILE__)) ?>">Xóa lọc</a>
                <?php endif; ?>
              </div>
              <div style="display:flex;gap:8px;align-items:center">
                <?php if ($editRow): ?>
                  <a class="btn-ghost" href="<?= h(basename(__FILE__)) ?>">Hủy sửa</a>
                <?php endif; ?>
                <button type="submit" class="btn-primary"><?= $editRow ? 'Cập nhật' : 'Lưu' ?></button>
              </div>
            </div>
          </form>

          <form method="GET" id="filterForm" class="filter-panel <?= $filterOpen ? 'open' : '' ?>">
            <div class="filter-row">
              <div><label>Từ ngày</label><input type="date" name="tu_ngay" value="<?= h($tuNgay) ?>"></div>
              <div><label>Đến ngày</label><input type="date" name="den_ngay" value="<?= h($denNgay) ?>"></div>
              <div>
                <label>Độ mật</label>
                <select name="do_mat">
                  <option value="">Tất cả</option>
                  <?php foreach ($DO_MAT_OPTIONS as $dm): ?>
                    <option value="<?= h($dm) ?>" <?= $locDoMat === $dm ? 'selected' : '' ?>><?= h($dm) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div><label>Năm</label><input type="number" name="nam" min="2020" max="2099" value="<?= $locNam > 0 ? $locNam : '' ?>" placeholder="VD: <?= $curYear ?>"></div>
              <div><label>Từ khóa</label><input type="text" name="q" id="filterQ" value="<?= h($q) ?>" placeholder="Từ khóa..."></div>
              <div style="min-width:auto">
                <button type="submit" class="btn-filter">Áp dụng lọc</button>
              </div>
            </div>
          </form>
        </section>

        <section class="ls-card" style="padding:14px 16px">
          <div class="table-wrap">
            <table class="ls-table">
              <thead>
                <tr>
                  <th class="c">Ngày</th>
                  <th class="c">Số CV</th>
                  <th>Phúc đáp CV</th>
                  <th>Nơi nhận</th>
                  <th style="min-width:220px">Nội dung</th>
                  <th class="c">Độ mật</th>
                  <th>Người xử lý</th>
                  <th>Người ký</th>
                  <th>Ghi chú</th>
                  <th>Trạng thái</th>
                  <th class="c">File</th>
                  <th class="c">Thao tác</th>
                </tr>
              </thead>
              <tbody>
                <?php if (!$rows): ?>
                  <tr><td colspan="12" class="empty-row">Chưa có công văn nào<?= ($q !== '' || $filterOpen) ? ' phù hợp bộ lọc' : '' ?>.</td></tr>
                <?php else: foreach ($rows as $r):
                  $dmClass = match ($r['do_mat']) {
                    'Mật' => 'dm-mat',
                    'Tối mật' => 'dm-toi',
                    'Tuyệt mật' => 'dm-tuyet',
                    default => 'dm-thuong',
                  };
                ?>
                  <tr>
                    <td class="c"><?= h(cv_fmt_dmy($r['ngay'])) ?></td>
                    <td class="c cv-num"><?= h($r['so_cv']) ?></td>
                    <td><?= h($r['phuc_dap_cv']) ?></td>
                    <td><?= h($r['noi_nhan']) ?></td>
                    <td><?= h($r['noi_dung']) ?></td>
                    <td class="c"><span class="dm-badge <?= $dmClass ?>"><?= h($r['do_mat']) ?></span></td>
                    <td><?= h($r['nguoi_xu_ly']) ?></td>
                    <td><?= h($r['nguoi_ky']) ?></td>
                    <td><?= h($r['ghi_chu']) ?></td>
                    <td><?= h($r['trang_thai']) ?></td>
                    <td class="c">
                      <?php if (!empty($r['file_luu'])): ?>
                        <a href="?tai=<?= (int)$r['id'] ?>" title="<?= h($r['file_goc']) ?>" style="color:#1a66cc;font-weight:600;text-decoration:none">Tải file</a>
                      <?php else: ?>
                        <span style="color:#a3a8bc">—</span>
                      <?php endif; ?>
                    </td>
                    <td class="c">
                      <div class="act-links">
                        <a class="btn-sm btn-edit" href="?edit=<?= (int)$r['id'] ?>">Sửa</a>
                        <form method="POST" style="display:inline" onsubmit="return confirm('Xóa công văn số <?= h(addslashes($r['so_cv'])) ?>?');">
                          <?= auth_csrf_field() ?>
                          <input type="hidden" name="action" value="delete_cv">
                          <input type="hidden" name="delete_id" value="<?= (int)$r['id'] ?>">
                          <button type="submit" class="btn-sm btn-del">Xóa</button>
                        </form>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </section>
      </div>
    </div>
  </div>

  <script>
    (function () {
      var dz = document.getElementById('dropZone');
      var fi = document.getElementById('fileInput');
      var lbl = document.getElementById('fileLabel');

      function updateLabel(files) {
        if (files && files.length > 0) {
          lbl.innerHTML = 'Đã chọn: <b>' + files[0].name.replace(/</g, '&lt;') + '</b>';
        }
      }
      if (fi) {
        fi.addEventListener('change', function () { updateLabel(fi.files); });
      }
      if (dz && fi) {
        ['dragenter', 'dragover'].forEach(function (ev) {
          dz.addEventListener(ev, function (e) { e.preventDefault(); dz.classList.add('drag'); });
        });
        ['dragleave', 'drop'].forEach(function (ev) {
          dz.addEventListener(ev, function (e) { e.preventDefault(); dz.classList.remove('drag'); });
        });
        dz.addEventListener('drop', function (e) {
          if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length > 0) {
            fi.files = e.dataTransfer.files;
            updateLabel(fi.files);
          }
        });
      }

      var qs = document.getElementById('quickSearch');
      var fq = document.getElementById('filterQ');
      var ff = document.getElementById('filterForm');
      if (qs && fq && ff) {
        qs.addEventListener('keydown', function (e) {
          if (e.key === 'Enter') {
            e.preventDefault();
            fq.value = qs.value;
            ff.submit();
          }
        });
      }
    })();
  </script>
</body>
</html>