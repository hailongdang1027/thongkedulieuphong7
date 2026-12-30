<?php
// Trang BÁO CÁO NGÀY (mẫu Bản thử 3): tự động thống kê yêu cầu chưa hoàn thành, tiếp nhận/hoàn thành trong ngày,
// hỗ trợ sửa trực tiếp từ mục 3 trở đi + III, IV, V, Nơi nhận, Người duyệt ngay trên bản xem trước và lưu vào MySQL.
require_once __DIR__ . '/auth.php';
auth_require_login();
require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/bao_cao_ngay_lib.php';

function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function bcn_ymd($v): string {
  $v = trim((string)$v);
  return (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v)) ? $v : '';
}
function bcn_ed(string $field, string $value, string $placeholder, bool $forWord, bool $multiline = false): string {
  $trimmed = trim($value);
  if ($forWord) {
    if ($trimmed === '') return $placeholder !== '' ? ('<em>' . h($placeholder) . '</em>') : '';
    return $multiline ? nl2br(h($trimmed)) : h($trimmed);
  }
  $tag = $multiline ? 'div' : 'span';
  $cls = $multiline ? 'vb-edit vb-edit-block' : 'vb-edit';
  $content = $trimmed === '' ? '' : ($multiline ? nl2br(h($trimmed)) : h($trimmed));
  $mlAttr = $multiline ? '1' : '0';
  return '<' . $tag . ' class="' . $cls . '" contenteditable="true" spellcheck="false" data-bcn-field="' . h($field) . '" data-bcn-multiline="' . $mlAttr . '" data-placeholder="' . h($placeholder) . '">' . $content . '</' . $tag . '>';
}

// ---- Tự tạo bảng `bao_cao_ngay_noi_dung` lưu nội dung sửa trực tiếp theo ngày ----
$conn->query("CREATE TABLE IF NOT EXISTS bao_cao_ngay_noi_dung (
    ngay DATE NOT NULL PRIMARY KEY,
    co_quan VARCHAR(150) NULL,
    don_vi_cap2 VARCHAR(150) NULL,
    don_vi_gui VARCHAR(150) NULL,
    so_bc VARCHAR(100) NULL,
    dia_danh VARCHAR(100) NULL,
    kinh_gui VARCHAR(255) NULL,
    qua_phong VARCHAR(255) NULL,
    muc_i TEXT NULL,
    muc_1_dm TEXT NULL,
    muc_2_a01 TEXT NULL,
    muc_3_tsq TEXT NULL,
    muc_4_khcn TEXT NULL,
    muc_5_nvcb TEXT NULL,
    muc_6_bcnv TEXT NULL,
    muc_7_bctm TEXT NULL,
    muc_8_khac TEXT NULL,
    muc_iii_nx TEXT NULL,
    muc_iv_db TEXT NULL,
    muc_v_nv TEXT NULL,
    noi_dung_ket VARCHAR(255) NULL,
    noi_nhan_noi_dung TEXT NULL,
    chuc_vu_ky TEXT NULL,
    nguoi_duyet VARCHAR(255) NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
try {
  $conn->query("ALTER TABLE bao_cao_ngay_noi_dung MODIFY chuc_vu_ky TEXT NULL");
} catch (Throwable $e) {}

// ---- Mặc định theo đúng mẫu Bản thử 3.docx ----
$DEFAULTS = [
  'co_quan'           => 'CỤC K',
  'don_vi_cap2'       => 'PHÒNG 7',
  'don_vi_gui'        => 'ĐỘI 3',
  'so_bc'             => '',
  'dia_danh'          => 'Hà Nội',
  'kinh_gui'          => 'Lãnh đạo Phòng 7',
  'qua_phong'         => 'Đội 1',
  'muc_i'             => '',
  'muc_1_dm'          => "- Điện mật QDC: Tiếp tục nghiên cứu thám mã các loại điện mật 6 chữ số\n- Điện mật đối tượng TH: Tiếp tục nghiên cứu thám mã",
  'muc_2_a01'         => '- A01: Tiếp tục nghiên cứu giải mã 19 file mã hóa mật khẩu định dạng Word của A01.',
  'muc_3_tsq'         => '',
  'muc_4_khcn'        => '- Tiếp tục triển khai xây dựng phần mềm tự động phân loại và thám mã điện mật và phần mềm tự động phân loại, quản lý và hỗ trợ phân tích dữ liệu theo kế hoạch.',
  'muc_5_nvcb'        => '',
  'muc_6_bcnv'        => '',
  'muc_7_bctm'        => '',
  'muc_8_khac'        => "- Đảm bảo an ninh an toàn; hỗ trợ kỹ thuật:\n- Thực hiện các yêu cầu từ lãnh đạo Phòng;\n- Thực hiện công tác Đoàn, Hội.",
  'muc_iii_nx'        => "Trong ngày, cán bộ chiến sĩ Đội 3 chủ động thực hiện tốt các phần việc được phân công theo chức năng nhiệm vụ được giao, cụ thể:\n- Về công tác thám mã điện mật: Thực hiện thám mã thành công các bức điện QDC. Tiếp tục nghiên cứu thám mã các loại điện mật đối tượng TH.\n- Về công tác giải mã dữ liệu: Tiếp tục nghiên cứu dữ liệu nguồn Mục tiêu chung tại Phòng 4, nguồn ChinaTelecom, giải mã mật khẩu theo yêu cầu của Phòng 5, đơn vị ngoài Cục.\n- Về công tác NVCB: Thực hiện theo đúng tiến độ đề ra.\n- Về công tác đảm bảo an ninh an toàn; hỗ trợ kỹ thuật: Tiếp tục thực hiện theo chỉ đạo của lãnh đạo Phòng. Đảm bảo thực hiện đúng tiến độ đề ra.",
  'muc_iv_db'         => '',
  'muc_v_nv'          => "- Tiếp tục thực hiện tốt công tác nghiên cứu thám mã điện mật thu qua BK3.\n- Tập trung giải mã dữ liệu theo yêu cầu của các đơn vị trong và ngoài Cục; Tiếp tục giải mã dữ liệu nguồn Mục tiêu chung.\n- Tiếp tục thực hiện công tác NVCB theo đúng kế hoạch đề ra.",
  'noi_dung_ket'      => 'Đội 3 kính báo cáo./.',
  'noi_nhan_noi_dung' => "- Như trên;\n- Đội 1 (để phối hợp);\n- Lưu: Đ3.ĐHL.02b.",
  'chuc_vu_ky'        => 'ĐỘI TRƯỞNG',
  'nguoi_duyet'       => 'Thượng tá Hà Thị Hiền',
];

// ---- Xử lý lưu nội dung bản xem trước (POST) ----
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_bcn_preview') {
  $pDate = bcn_ymd($_POST['ngay'] ?? '') ?: date('Y-m-d');
  $cols = array_keys($DEFAULTS);
  $vals = [$pDate];
  foreach ($cols as $col) {
    $v = trim((string)($_POST[$col] ?? ''));
    $vals[] = $v !== '' ? $v : '';
  }
  $ph = implode(',', array_fill(0, count($cols) + 1, '?'));
  $upd = implode(', ', array_map(static fn($c) => "$c=VALUES($c)", $cols));
  $sql = "INSERT INTO bao_cao_ngay_noi_dung (ngay, " . implode(', ', $cols) . ") VALUES ($ph) ON DUPLICATE KEY UPDATE $upd";
  $st = $conn->prepare($sql);
  $types = str_repeat('s', count($vals));
  $st->bind_param($types, ...$vals);
  $st->execute();
  $st->close();
  header('Location: bao_cao_ngay.php?ngay=' . rawurlencode($pDate) . '&saved=1');
  exit;
}

$date = bcn_ymd($_GET['ngay'] ?? '') ?: date('Y-m-d');
$ts = strtotime($date);
[$ng, $th, $na] = [date('d', $ts), date('m', $ts), date('Y', $ts)];
$dmy = "$ng/$th/$na";

// ---- Đọc bản đã lưu theo ngày (nếu có) ----
$savedRow = [];
$stSaved = $conn->prepare("SELECT * FROM bao_cao_ngay_noi_dung WHERE ngay = ? LIMIT 1");
if ($stSaved) {
  $stSaved->bind_param('s', $date);
  $stSaved->execute();
  $savedRow = $stSaved->get_result()->fetch_assoc() ?: [];
  $stSaved->close();
}

$f = [];
foreach ($DEFAULTS as $k => $defVal) {
  if (isset($_GET[$k])) {
    $f[$k] = trim((string)$_GET[$k]);
  } elseif (array_key_exists($k, $savedRow) && $savedRow[$k] !== null) {
    $f[$k] = (string)$savedRow[$k];
  } else {
    $f[$k] = $defVal;
  }
}

// ---- Lấy số liệu tự động từ MySQL (theo đúng quy tắc trong Bản thử 3.docx) ----
$d = bcn_lay_so_lieu($conn, $date);

// 1) Giải mã dữ liệu ĐANG THỰC HIỆN (loại bỏ yêu cầu đã ở trạng thái 'hoan_thanh' hoặc trống)
$gmActive = 0; $gmActiveCv = 0; $gmActiveKcv = 0;
try {
  $rGm = $conn->query("SELECT cong_van, COUNT(*) c FROM testgiaima WHERE trang_thai IN ('dang_xu_ly','tam_dung','dung') GROUP BY cong_van");
  if ($rGm) {
    foreach ($rGm->fetch_all(MYSQLI_ASSOC) as $row) {
      $c = (int)$row['c'];
      $gmActive += $c;
      if ((int)$row['cong_van'] === 1) $gmActiveCv += $c;
      else $gmActiveKcv += $c;
    }
  }
} catch (Throwable $e) {}

// 2) Thám mã điện mật ĐANG THỰC HIỆN (từ bảng dien_mat_yeu_cau, bỏ qua trạng thái 'hoan_thanh')
$dmActive = 0; $dmActiveQdc = 0; $dmActiveTh = 0;
$hasDmYc = false;
try {
  $chkDm = $conn->query("SHOW TABLES LIKE 'dien_mat_yeu_cau'");
  if ($chkDm && $chkDm->num_rows > 0) {
    $hasDmYc = true;
    $rDm = $conn->query("SELECT so_cong_van, trich_yeu, don_vi_nhan, ghi_chu FROM dien_mat_yeu_cau WHERE trang_thai IN ('dang_xu_ly','tam_dung','dung')");
    if ($rDm) {
      foreach ($rDm->fetch_all(MYSQLI_ASSOC) as $row) {
        $dmActive++;
        $blob = mb_strtolower(($row['so_cong_van'] ?? '') . ' ' . ($row['trich_yeu'] ?? '') . ' ' . ($row['don_vi_nhan'] ?? '') . ' ' . ($row['ghi_chu'] ?? ''), 'UTF-8');
        if (strpos($blob, 'qdc') !== false) $dmActiveQdc++;
        else $dmActiveTh++;
      }
    }
  }
} catch (Throwable $e) {}

$tongDangThucHien = $dmActive + $gmActive;

// 3) Số CV yêu cầu tiếp nhận mới trong ngày & đã hoàn thành trong ngày
$hasGmUpdatedAt = false;
try {
  $chkUp = $conn->query("SHOW COLUMNS FROM testgiaima LIKE 'updated_at'");
  $hasGmUpdatedAt = ($chkUp && $chkUp->num_rows > 0);
} catch (Throwable $e) {}

$newItems = [];
$doneItems = [];
try {
  $stNewGm = $conn->prepare("SELECT so_cong_van, don_vi_gui, dang_du_lieu, trang_thai FROM testgiaima WHERE DATE(COALESCE(ngay_nhan_yeu_cau, ngay_nhan, DATE(created_at))) = ? ORDER BY id ASC");
  if ($stNewGm) {
    $stNewGm->bind_param('s', $date);
    $stNewGm->execute();
    foreach ($stNewGm->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
      $label = trim((string)($row['so_cong_van'] ?? ''));
      if ($label === '') $label = trim((string)($row['dang_du_lieu'] ?? ''));
      if ($label === '') $label = 'YC giải mã';
      $newItems[] = 'GM: ' . $label . (trim((string)($row['don_vi_gui'] ?? '')) !== '' ? ' (' . trim($row['don_vi_gui']) . ')' : '');
    }
    $stNewGm->close();
  }
  $gmDoneDateExpr = $hasGmUpdatedAt ? "DATE(COALESCE(updated_at, created_at))" : "DATE(COALESCE(ngay_nhan_yeu_cau, ngay_nhan, DATE(created_at)))";
  $stDoneGm = $conn->prepare("SELECT so_cong_van, don_vi_gui, dang_du_lieu FROM testgiaima WHERE (trang_thai = 'hoan_thanh' OR trang_thai IS NULL OR trang_thai = '') AND {$gmDoneDateExpr} = ? ORDER BY id ASC");
  if ($stDoneGm) {
    $stDoneGm->bind_param('s', $date);
    $stDoneGm->execute();
    foreach ($stDoneGm->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
      $label = trim((string)($row['so_cong_van'] ?? ''));
      if ($label === '') $label = trim((string)($row['dang_du_lieu'] ?? ''));
      if ($label === '') $label = 'YC giải mã';
      $doneItems[] = 'GM: ' . $label . (trim((string)($row['don_vi_gui'] ?? '')) !== '' ? ' (' . trim($row['don_vi_gui']) . ')' : '');
    }
    $stDoneGm->close();
  }
} catch (Throwable $e) {}

if ($hasDmYc) {
  try {
    $stNewDm = $conn->prepare("SELECT so_cong_van, don_vi_gui FROM dien_mat_yeu_cau WHERE DATE(COALESCE(ngay_van_ban, tu_ngay, DATE(created_at))) = ? ORDER BY id ASC");
    if ($stNewDm) {
      $stNewDm->bind_param('s', $date);
      $stNewDm->execute();
      foreach ($stNewDm->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $label = trim((string)($row['so_cong_van'] ?? '')) ?: 'Phiếu ĐM';
        $newItems[] = 'ĐM: ' . $label . (trim((string)($row['don_vi_gui'] ?? '')) !== '' ? ' (' . trim($row['don_vi_gui']) . ')' : '');
      }
      $stNewDm->close();
    }
    $stDoneDm = $conn->prepare("SELECT so_cong_van, don_vi_gui FROM dien_mat_yeu_cau WHERE trang_thai = 'hoan_thanh' AND DATE(updated_at) = ? ORDER BY id ASC");
    if ($stDoneDm) {
      $stDoneDm->bind_param('s', $date);
      $stDoneDm->execute();
      foreach ($stDoneDm->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $label = trim((string)($row['so_cong_van'] ?? '')) ?: 'Phiếu ĐM';
        $doneItems[] = 'ĐM: ' . $label . (trim((string)($row['don_vi_gui'] ?? '')) !== '' ? ' (' . trim($row['don_vi_gui']) . ')' : '');
      }
      $stDoneDm->close();
    }
  } catch (Throwable $e) {}
}

// ---- Mục 2: tự động thống kê số file Phòng 4 (Mục tiêu chung) & Phòng 5 (Giải mã mật khẩu) trong ngày ----
$mtcSummary = '';
$mtc = $d['muc_tieu_chung'] ?? ['tong' => 0, 'theo_gt' => []];
if ((int)$mtc['tong'] > 0) {
  $parts = [];
  foreach (($mtc['theo_gt'] ?? []) as $gt => $sl) $parts[] = "$gt: $sl file";
  $mtcSummary = ' (trong ngày tiếp nhận ' . (int)$mtc['tong'] . ' file giao thức' . ($parts ? ': ' . implode(', ', $parts) : '') . ')';
}
$p5Summary = '';
if ((int)$d['so_luong'] > 0 || (int)$d['so_luong_hoan_thanh'] > 0) {
  $p5Summary = ' (trong ngày tiếp nhận ' . (int)$d['so_luong'] . ' file, đã hoàn thành ' . (int)$d['so_luong_hoan_thanh'] . ' file mật khẩu)';
}

// Dòng tóm tắt điện mật trong ngày (nếu có số liệu ở tab Điện mật)
$dmDayNote = '';
if (($d['dien_mat']['nhan'] ?? 0) > 0 || ($d['dien_mat']['giai'] ?? 0) > 0) {
  $dmDayNote = ' (Trong ngày nhận ' . (int)$d['dien_mat']['nhan'] . ' bức, giải mã ' . (int)$d['dien_mat']['giai'] . ' bức)';
}

$stats = [
  'tong_dang_thuc_hien' => $tongDangThucHien,
  'dm_active' => $dmActive,
  'dm_active_qdc' => $dmActiveQdc,
  'dm_active_th' => $dmActiveTh,
  'gm_active' => $gmActive,
  'gm_active_cv' => $gmActiveCv,
  'gm_active_kcv' => $gmActiveKcv,
  'new_items' => $newItems,
  'done_items' => $doneItems,
  'mtc_summary' => $mtcSummary,
  'p5_summary' => $p5Summary,
  'dm_day_note' => $dmDayNote,
];

function bcn_render_v3_html(array $d, array $f, array $st, bool $forWord = false): string {
  $ts = strtotime($d['date']);
  [$ng, $th, $na] = [date('d', $ts), date('m', $ts), date('Y', $ts)];
  $dmy = "$ng/$th/$na";
  $ngayDai = 'ngày ' . (int)$ng . ' tháng ' . (int)$th . ' năm ' . $na;

  $eCoQuan = bcn_ed('co_quan', $f['co_quan'], 'CỤC K', $forWord);
  $eCap2 = bcn_ed('don_vi_cap2', $f['don_vi_cap2'], 'PHÒNG 7', $forWord);
  $eDonViGui = bcn_ed('don_vi_gui', $f['don_vi_gui'], 'ĐỘI 3', $forWord);
  $eSoBc = bcn_ed('so_bc', $f['so_bc'], '...', $forWord);
  $eDiaDanh = bcn_ed('dia_danh', $f['dia_danh'], 'Hà Nội', $forWord);
  $eKinhGui = bcn_ed('kinh_gui', $f['kinh_gui'], 'Lãnh đạo Phòng 7', $forWord);
  $eQuaPhong = bcn_ed('qua_phong', $f['qua_phong'], 'Đội 1', $forWord);

  $eMucI = bcn_ed('muc_i', $f['muc_i'], '(Nhập nội dung nếu có...)', $forWord, true);
  $eMuc1 = bcn_ed('muc_1_dm', $f['muc_1_dm'], '(Nội dung thám mã điện mật...)', $forWord, true);
  $eMuc2A01 = bcn_ed('muc_2_a01', $f['muc_2_a01'], '(Nội dung giải mã A01...)', $forWord, true);

  $eMuc3 = bcn_ed('muc_3_tsq', $f['muc_3_tsq'], '(Nhập nội dung nếu có...)', $forWord, true);
  $eMuc4 = bcn_ed('muc_4_khcn', $f['muc_4_khcn'], '(Nhập nội dung...)', $forWord, true);
  $eMuc5 = bcn_ed('muc_5_nvcb', $f['muc_5_nvcb'], '(Nhập nội dung nếu có...)', $forWord, true);
  $eMuc6 = bcn_ed('muc_6_bcnv', $f['muc_6_bcnv'], '(Nhập nội dung nếu có...)', $forWord, true);
  $eMuc7 = bcn_ed('muc_7_bctm', $f['muc_7_bctm'], '(Nhập nội dung nếu có...)', $forWord, true);
  $eMuc8 = bcn_ed('muc_8_khac', $f['muc_8_khac'], '(Nhập nội dung...)', $forWord, true);
  $eMucIII = bcn_ed('muc_iii_nx', $f['muc_iii_nx'], '(Nhập đánh giá, nhận xét...)', $forWord, true);
  $eMucIV = bcn_ed('muc_iv_db', $f['muc_iv_db'], '(Nhập dự báo nếu có...)', $forWord, true);
  $eMucV = bcn_ed('muc_v_nv', $f['muc_v_nv'], '(Nhập nhiệm vụ trọng tâm...)', $forWord, true);

  $eKet = bcn_ed('noi_dung_ket', $f['noi_dung_ket'], 'Đội 3 kính báo cáo./.', $forWord);
  $eNoiNhan = bcn_ed('noi_nhan_noi_dung', $f['noi_nhan_noi_dung'], "- Như trên;\n- Đội 1 (để phối hợp);\n- Lưu: Đ3.ĐHL.02b.", $forWord, true);
  $eChucVuKy = bcn_ed('chuc_vu_ky', $f['chuc_vu_ky'], 'Nhập chức vụ ký (có thể xuống dòng)...', $forWord, true);
  $eNguoiDuyet = bcn_ed('nguoi_duyet', $f['nguoi_duyet'], 'Thượng tá Hà Thị Hiền', $forWord, true);

  $newText = $st['new_items']
    ? (count($st['new_items']) . ' yêu cầu (' . implode('; ', array_map('h', $st['new_items'])) . ').')
    : '0 yêu cầu.';
  $doneText = $st['done_items']
    ? (count($st['done_items']) . ' yêu cầu (' . implode('; ', array_map('h', $st['done_items'])) . ').')
    : '0 yêu cầu.';

  if ($forWord) {
    $head = '
      <table style="width:100%;border-collapse:collapse;border:none;margin-bottom:12pt">
        <tr>
          <td style="width:43%;text-align:center;vertical-align:top;border:none;padding:0">
            <div style="font-size:12pt">' . $eCoQuan . '</div>
            <div style="font-size:12.5pt">' . $eCap2 . '</div>
            <div style="font-size:13pt;font-weight:bold;text-decoration:underline">' . $eDonViGui . '</div>
            <div style="font-size:13pt;margin-top:6pt">Số: ' . $eSoBc . '/BCNg-Đ3</div>
          </td>
          <td style="width:57%;text-align:center;vertical-align:top;border:none;padding:0">
            <div style="font-size:13pt;font-weight:bold">CỘNG HÒA XÃ HỘI CHỦ NGHĨA VIỆT NAM</div>
            <div style="font-size:13.5pt;font-weight:bold;text-decoration:underline">Độc lập - Tự do - Hạnh phúc</div>
            <div style="font-size:13pt;font-style:italic;margin-top:10pt">' . $eDiaDanh . ', ' . h($ngayDai) . '</div>
          </td>
        </tr>
      </table>';
    $foot = '
      <table style="width:100%;border-collapse:collapse;border:none;margin-top:20pt">
        <tr>
          <td style="width:50%;vertical-align:top;border:none;padding:0">
            <div style="font-style:italic;font-weight:bold">Nơi nhận:</div>
            <div style="font-size:11pt;margin-top:3pt;font-weight:normal">' . $eNoiNhan . '</div>
          </td>
          <td style="width:50%;vertical-align:top;border:none;padding:0;text-align:center">
            <div style="font-weight:bold;line-height:1.4">' . $eChucVuKy . '</div>
            <div style="margin-top:42pt;font-weight:bold">' . $eNguoiDuyet . '</div>
          </td>
        </tr>
      </table>';
  } else {
    $head = '
      <div class="doc-head">
        <div class="doc-left">
          <p>' . $eCoQuan . '</p>
          <p>' . $eCap2 . '</p>
          <p style="text-decoration:underline"><strong>' . $eDonViGui . '</strong></p>
          <p style="margin-top:6px">Số: ' . $eSoBc . '/BCNg-Đ3</p>
        </div>
        <div class="doc-right">
          <p><strong>CỘNG HÒA XÃ HỘI CHỦ NGHĨA VIỆT NAM</strong></p>
          <p style="text-decoration:underline"><strong>Độc lập - Tự do - Hạnh phúc</strong></p>
          <p class="doc-date">' . $eDiaDanh . ', ' . h($ngayDai) . '</p>
        </div>
      </div>';
    $foot = '
      <div class="doc-foot">
        <div class="doc-foot-left">
          <div>Nơi nhận:</div>
          <div style="font-style:normal;font-weight:normal;font-size:13px;margin-top:4px">' . $eNoiNhan . '</div>
        </div>
        <div class="doc-foot-right">
          <div style="text-align:center;line-height:1.45">' . $eChucVuKy . '</div>
          <div style="margin-top:38px;font-weight:bold;text-align:center">' . $eNguoiDuyet . '</div>
        </div>
      </div>';
  }

  $quaLine = '';
  if ($forWord) {
    if ($f['qua_phong'] !== '') {
      $quaLine = '<p style="text-align:center;margin:2px 0"><i>(Qua ' . h($f['qua_phong']) . ' tập hợp)</i></p>';
    }
  } else {
    $quaLine = '<p style="text-align:center;margin:2px 0"><i>(Qua ' . $eQuaPhong . ' tập hợp)</i></p>';
  }

  $hideEmpty = static fn(string $val) => ($forWord && trim($val) === '');

  return $head
    . '<p style="text-align:center;margin:8px 0 2px"><b>BÁO CÁO</b></p>'
    . '<p style="text-align:center;margin:2px 0 8px;text-decoration:underline"><b>Tình hình, kết quả công tác ngày ' . h($dmy) . '</b></p>'
    . '<p style="text-align:center;margin:6px 0 2px">Kính gửi: ' . $eKinhGui . '</p>'
    . $quaLine
    . '<p style="margin:10px 0 3px"><b>I. Tình hình an ninh quốc gia, trật tự an toàn xã hội phát hiện qua công tác KTNV</b></p>'
    . ($hideEmpty($f['muc_i']) ? '' : ('<div style="margin:2px 0 6px 18px">' . $eMucI . '</div>'))
    . '<p style="margin:10px 0 3px"><b>II. Kết quả mặt công tác theo chức năng, nhiệm vụ được giao</b></p>'
    . '<p style="margin:3px 0 3px 20px;text-align:justify"><b>- Tổng số yêu cầu đang thực hiện: ' . (int)$st['tong_dang_thuc_hien'] . ' yêu cầu, gồm:</b></p>'
    . '<p style="margin:2px 0 2px 30px;text-align:justify"><b>+ Thám mã điện mật: ' . (int)$st['dm_active'] . ' yêu cầu</b> BK3 gồm: Điện mật QDC: <b>' . (int)$st['dm_active_qdc'] . '</b> y/c; Điện mật đối tượng TH: <b>' . (int)$st['dm_active_th'] . '</b> y/c.</p>'
    . '<p style="margin:2px 0 2px 30px;text-align:justify"><b>+ Giải mã dữ liệu: ' . (int)$st['gm_active'] . ' yêu cầu</b> BK5 (<b>' . sprintf('%02d', (int)$st['gm_active_cv']) . '</b> y/c có công văn, <b>' . sprintf('%02d', (int)$st['gm_active_kcv']) . '</b> y/c không có công văn).</p>'
    . '<p style="margin:3px 0 2px 20px;text-align:justify"><b>- Số CV yêu cầu tiếp nhận mới trong ngày:</b> ' . $newText . '</p>'
    . '<p style="margin:2px 0 6px 20px;text-align:justify"><b>- Số CV yêu cầu đã hoàn thành trong ngày:</b> ' . $doneText . '</p>'
    . '<p style="margin:6px 0 2px 20px"><b>1. Công tác nghiên cứu, thám mã điện mật</b>' . h($st['dm_day_note']) . '</p>'
    . '<div style="margin:2px 0 6px 28px">' . $eMuc1 . '</div>'
    . '<p style="margin:6px 0 2px 20px"><b>2. Công tác nghiên cứu, giải mã dữ liệu</b></p>'
    . '<div style="margin:2px 0 2px 28px">' . $eMuc2A01 . '</div>'
    . '<p style="margin:2px 0 2px 28px;text-align:justify">- Phòng 4: Tiếp tục nghiên cứu giải mã dữ liệu theo yêu cầu MTC của Phòng 4' . h($st['mtc_summary']) . '.</p>'
    . '<p style="margin:2px 0 6px 28px;text-align:justify">- Phòng 5: Tiếp tục nghiên cứu giải mã mật khẩu, dữ liệu từ các y/c trước của BK5' . h($st['p5_summary']) . '.</p>'
    . '<p style="margin:6px 0 2px 20px"><b>3. Kết quả xử lý tin nguồn TSQ</b></p>'
    . ($hideEmpty($f['muc_3_tsq']) ? '' : ('<div style="margin:2px 0 6px 28px">' . $eMuc3 . '</div>'))
    . '<p style="margin:6px 0 2px 20px"><b>4. Nghiên cứu, ứng dụng tiến bộ khoa học</b></p>'
    . ($hideEmpty($f['muc_4_khcn']) ? '' : ('<div style="margin:2px 0 6px 28px">' . $eMuc4 . '</div>'))
    . '<p style="margin:6px 0 2px 20px"><b>5. Công tác nghiệp vụ cơ bản</b></p>'
    . ($hideEmpty($f['muc_5_nvcb']) ? '' : ('<div style="margin:2px 0 6px 28px">' . $eMuc5 . '</div>'))
    . '<p style="margin:6px 0 2px 20px"><b>6. Xây dựng các báo cáo nghiệp vụ, kế hoạch, chuyên đề</b></p>'
    . ($hideEmpty($f['muc_6_bcnv']) ? '' : ('<div style="margin:2px 0 6px 28px">' . $eMuc6 . '</div>'))
    . '<p style="margin:6px 0 2px 20px"><b>7. Xây dựng các báo cáo tham mưu tổng hợp</b></p>'
    . ($hideEmpty($f['muc_7_bctm']) ? '' : ('<div style="margin:2px 0 6px 28px">' . $eMuc7 . '</div>'))
    . '<p style="margin:6px 0 2px 20px"><b>8. Công tác khác</b></p>'
    . ($hideEmpty($f['muc_8_khac']) ? '' : ('<div style="margin:2px 0 6px 28px">' . $eMuc8 . '</div>'))
    . '<p style="margin:10px 0 3px"><b>III. Đánh giá, nhận xét</b></p>'
    . ($hideEmpty($f['muc_iii_nx']) ? '' : ('<div style="margin:2px 0 6px 18px;text-align:justify">' . $eMucIII . '</div>'))
    . '<p style="margin:10px 0 3px"><b>IV. Dự báo</b></p>'
    . ($hideEmpty($f['muc_iv_db']) ? '' : ('<div style="margin:2px 0 6px 18px">' . $eMucIV . '</div>'))
    . '<p style="margin:10px 0 3px"><b>V. Nhiệm vụ công tác trọng tâm trong thời gian tới</b></p>'
    . ($hideEmpty($f['muc_v_nv']) ? '' : ('<div style="margin:2px 0 8px 18px;text-align:justify">' . $eMucV . '</div>'))
    . '<p style="margin:10px 0 4px 18px">' . $eKet . '</p>'
    . $foot;
}

// ---- Xuất file Word (.doc) ----
if (isset($_GET['xuat'])) {
  $fileName = 'Bao_cao_ngay_' . date('Ymd', $ts) . '.doc';
  header('Content-Type: application/msword; charset=utf-8');
  header('Content-Disposition: attachment; filename="' . $fileName . '"');
  header('Cache-Control: no-store, no-cache, must-revalidate');
  echo "\xEF\xBB\xBF";
  echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word" xmlns="http://www.w3.org/TR/REC-html40"><head><meta charset="utf-8"><title>Báo cáo ngày ' . h($dmy) . '</title>';
  echo '<style>@page { size: A4; margin: 2cm 1.8cm 2cm 2.5cm; } body { font-family: "Times New Roman", Times, serif; font-size: 13pt; line-height: 1.45; color: #000; } p { margin: 4pt 0; }</style>';
  echo '</head><body>';
  echo bcn_render_v3_html($d, $f, $stats, true);
  echo '</body></html>';
  $conn->close();
  exit;
}

$tongHop = bcn_dong_tong_hop($d);
$previewDocHtml = bcn_render_v3_html($d, $f, $stats, false);
$hasSaved = !empty($savedRow);
$conn->close();
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Báo cáo ngày - Quản lý giải mã</title>
  <link rel="stylesheet" href="style.css?v=<?= @filemtime(__DIR__ . '/style.css') ?>">
  <style>
    html, body { max-width: 100%; overflow-x: hidden; }
    .container, .container-card { max-width: 100%; min-width: 0; }
    .tabs { display: flex; gap: 8px; margin-bottom: 24px; padding: 5px; background: #eef0fb; border-radius: 12px; flex-wrap: wrap; justify-content: center; }
    .tab { padding: 9px 22px; border-radius: 9px; text-decoration: none; color: #55597a; font-weight: 500; font-size: 15px; transition: .2s; }
    .tab:hover { color: #4F29F0; }
    .tab.active { background: #fff; color: #4F29F0; box-shadow: 0 2px 6px rgba(40,40,100,.12); }

    .bc { width: 100%; max-width: 100%; min-width: 0; text-align: left; display: grid; grid-template-columns: minmax(0, 1fr); gap: 18px; }
    .bc > * { min-width: 0; max-width: 100%; }
    .card { min-width: 0; max-width: 100%; background: #fff; border: 1px solid #e3e6f3; border-radius: 12px; padding: 18px 20px; box-shadow: 0 2px 8px rgba(40,40,100,.06); }
    .card h3 { font-size: 16px; color: #1f2340; margin-bottom: 14px; }
    .head-row { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; margin-bottom: 10px; }
    .frm { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 210px), 1fr)); gap: 12px 16px; }
    .frm label { display: block; font-size: 12.5px; color: #7b8196; margin-bottom: 4px; }
    .frm input, .frm textarea { width: 100%; padding: 9px 11px; border: 1px solid #d9dcec; border-radius: 8px; font: inherit; font-size: 14px; }
    .frm textarea { min-height: 76px; resize: vertical; line-height: 1.45; }
    .frm .field-wide { grid-column: span 2; }
    .acts { display: flex; gap: 10px; flex-wrap: wrap; margin-top: 14px; align-items: center; }
    .btn { padding: 9px 18px; border: none; border-radius: 9px; cursor: pointer; font: inherit; font-size: 14px; font-weight: 600; text-decoration: none; color: #fff; background: #4F29F0; display: inline-flex; align-items: center; }
    .btn.save { background: #0f9d6b; }
    .btn.word { background: #217346; }
    .btn.ghost { background: #eef0fb; color: #4F29F0; }
    .btn:hover { opacity: .92; }

    .ok-banner { background: #dcf6ea; color: #0b7a53; border: 1px solid #a6e3c6; padding: 9px 14px; border-radius: 9px; font-size: 13.5px; font-weight: 500; }
    .table-wrap { width: 100%; max-width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }
    .tbl { width: 100%; border-collapse: collapse; font-size: 14px; }
    .tbl th, .tbl td { border: 1px solid #e3e6f3; padding: 9px 11px; text-align: left; vertical-align: top; }
    .tbl th { background: #f3f4fb; color: #1f2340; white-space: nowrap; }
    .tbl td.c, .tbl th.c { text-align: center; }
    .tbl td.num { text-align: center; font-weight: 700; color: #1f2340; }
    .none { color: #a3a8bc; font-style: italic; padding: 14px 0; }
    .kb { display: block; margin-top: 4px; font-size: 13px; color: #55597a; }

    .vb { font-family: 'Times New Roman', Times, serif; font-size: 15px; line-height: 1.55; color: #111; background: #fff; border: 1px solid #d5dae8; border-radius: 8px; padding: 22px 28px; }
    .vb p { margin: 4px 0; }
    .doc-head { display: grid; grid-template-columns: 42% 58%; gap: 12px; text-align: center; margin-bottom: 12px; }
    .doc-head p { margin: 2px 0; text-align: center; }
    .doc-date { font-style: italic; margin-top: 8px !important; }
    .doc-foot { display: grid; grid-template-columns: 50% 50%; margin-top: 22px; }
    .doc-foot-left { font-style: italic; font-weight: bold; }
    .doc-foot-right { text-align: center; font-weight: bold; }

    .vb-edit { display: inline-block; min-width: 26px; padding: 0 3px; border-bottom: 1.5px dashed #6b8cff; border-radius: 3px; background: rgba(236, 242, 255, 0.55); cursor: text; transition: background .15s, border-color .15s; outline: none; }
    .vb-edit:hover { background: #e6eeff; border-bottom-color: #2457c5; }
    .vb-edit:focus { background: #fff9db; border-bottom: 1.5px solid #2457c5; box-shadow: 0 0 0 2px rgba(36, 87, 197, 0.14); }
    .vb-edit:empty::before { content: attr(data-placeholder); color: #7c859e; font-style: italic; font-weight: normal; }
    .vb-edit-block { display: block; width: 100%; min-height: 22px; padding: 3px 6px; border: 1px dashed #9ab0ff; border-radius: 4px; background: rgba(240, 245, 255, 0.5); white-space: pre-wrap; }
    .doc-foot-right .vb-edit-block[data-bcn-field="chuc_vu_ky"] { min-height: 44px; padding: 6px 10px; }
    .vb-edit-block:hover { border-color: #2457c5; background: #edf3ff; }
    .vb-edit-block:focus { border: 1px solid #2457c5; background: #fffdf0; }
    .dirty-badge { display: none; font-size: 12px; color: #9a6700; background: #fff3d6; border: 1px solid #f0d78c; padding: 4px 10px; border-radius: 99px; font-weight: 500; }
    .dirty-badge.show { display: inline-flex; align-items: center; }

    @media (max-width: 720px) { .doc-head, .doc-foot { grid-template-columns: 1fr; } .frm .field-wide { grid-column: span 1; } }
    @media print {
      body * { visibility: hidden; }
      #bcnPreview, #bcnPreview * { visibility: visible; }
      #bcnPreview { position: absolute; left: 0; top: 0; width: 100%; border: none; padding: 10px 18px; }
      .vb-edit, .vb-edit-block { border: none !important; background: transparent !important; box-shadow: none !important; padding: 0 !important; }
      .vb-edit:empty::before { content: ""; }
    }
  </style>
</head>
<body>
  <div class="container">
    <div class="container-card">
      <?php require __DIR__ . '/sidebar.php'; ?>
      <h1 class="heading-text">Xây dựng báo cáo ngày</h1>
      <nav class="tabs">
        <a class="tab" href="index.php">Giải mã mật khẩu</a>
        <a class="tab" href="cong_viec.php">Công việc</a>
        <a class="tab active" href="bao_cao_ngay.php">Báo cáo ngày</a>
        <a class="tab" href="dien_mat.php">Điện mật</a>
        <a class="tab" href="muc_tieu_chung.php">Mục tiêu chung</a>
        <a class="tab" href="cvkhbc.php" title="Kế hoạch – Báo cáo – Công văn">KH – BC – CV</a>
      </nav>

      <!-- ===== THÔNG TIN BÁO CÁO (ĐÃ BỎ NƠI NHẬN & ĐÁNH GIÁ NHẬN XÉT THEO YÊU CẦU) ===== -->
      <form method="GET" id="bcForm" class="bc">
        <?php if (isset($_GET['saved'])): ?>
          <div class="ok-banner">Đã lưu nội dung bản xem trước cho ngày <?= h($dmy) ?>.</div>
        <?php endif; ?>
        <section class="card">
          <h3>Thông tin báo cáo</h3>
          <div class="frm">
            <div><label>Ngày báo cáo</label><input type="date" name="ngay" value="<?= h($date) ?>" max="<?= date('Y-m-d') ?>" onchange="this.form.submit()"></div>
            <div><label>Cơ quan chủ quản</label><input type="text" name="co_quan" value="<?= h($f['co_quan']) ?>"></div>
            <div><label>Đơn vị cấp 2 (Phòng)</label><input type="text" name="don_vi_cap2" value="<?= h($f['don_vi_cap2']) ?>"></div>
            <div><label>Đơn vị gửi (Đội)</label><input type="text" name="don_vi_gui" value="<?= h($f['don_vi_gui']) ?>"></div>
            <div><label>Số báo cáo (…/BCNg-Đ3)</label><input type="text" name="so_bc" value="<?= h($f['so_bc']) ?>" placeholder="Ví dụ: 12"></div>
            <div><label>Địa danh</label><input type="text" name="dia_danh" value="<?= h($f['dia_danh']) ?>"></div>
            <div><label>Kính gửi</label><input type="text" name="kinh_gui" value="<?= h($f['kinh_gui']) ?>"></div>
            <div><label>Qua … tập hợp</label><input type="text" name="qua_phong" value="<?= h($f['qua_phong']) ?>"></div>
            <div class="field-wide"><label>Chức vụ ký cuối văn bản</label><textarea name="chuc_vu_ky" rows="3" placeholder="Điền tự do, có thể xuống nhiều dòng (ví dụ: KT. ĐỘI TRƯỞNG&#10;PHÓ ĐỘI TRƯỞNG)..."><?= h($f['chuc_vu_ky']) ?></textarea></div>
            <div><label>Người duyệt / ký tên</label><input type="text" name="nguoi_duyet" value="<?= h($f['nguoi_duyet']) ?>"></div>
          </div>
          <div class="acts">
            <button class="btn save" type="button" onclick="savePreviewToDb()">Lưu thay đổi</button>
            <button class="btn word" type="button" onclick="exportDoc()">Xuất file Word (.doc)</button>
            <button class="btn ghost" type="button" onclick="window.print()">In báo cáo</button>
            <span id="bcnDirtyBadge" class="dirty-badge">Chưa lưu thay đổi</span>
            <span style="font-size:12.5px;color:#7b8196"><?= $hasSaved ? 'Đã lưu bản xem trước ngày này' : 'Đang dùng mẫu mặc định + số liệu thực' ?></span>
          </div>
        </section>
      </form>

      <!-- Form ẩn lưu toàn bộ nội dung sửa trực tiếp vào MySQL -->
      <form method="POST" id="bcnSaveForm" style="display:none"><?= auth_csrf_field() ?>
        <input type="hidden" name="action" value="save_bcn_preview">
        <input type="hidden" name="ngay" value="<?= h($date) ?>">
        <?php foreach ($DEFAULTS as $k => $defVal): ?>
          <textarea name="<?= h($k) ?>"><?= h($f[$k]) ?></textarea>
        <?php endforeach; ?>
      </form>

      <div class="bc" style="margin-top:18px">
        <section class="card">
          <div class="head-row">
            <h3 style="margin:0">Bản xem trước báo cáo ngày <?= h($dmy) ?></h3>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
              <button type="button" class="btn save" style="padding:7px 14px;font-size:13px" onclick="savePreviewToDb()">Lưu bản xem trước</button>
              <button type="button" class="btn word" style="padding:7px 14px;font-size:13px" onclick="exportDoc()">Xuất Word (.doc)</button>
            </div>
          </div>
          <div style="font-size:12.5px;color:#4f5d7a;margin-bottom:8px">Mẹo: Bấm trực tiếp vào các mục từ <strong>3 trở đi</strong>, <strong>III. Đánh giá, nhận xét</strong>, <strong>IV. Dự báo</strong>, <strong>V. Nhiệm vụ trọng tâm</strong>, <strong>Nơi nhận</strong> và <strong>ĐỘI TRƯỞNG</strong> để sửa ngay trên bản xem trước rồi nhấn <strong>Lưu bản xem trước</strong>.</div>
          <div id="bcnPreview" class="vb">
            <?= $previewDocHtml ?>
          </div>
        </section>

        <section class="card">
          <h3>Bảng số liệu tổng hợp ngày <?= h($dmy) ?></h3>
          <div class="table-wrap">
            <table class="tbl">
              <tr><th class="c" style="width:50px">STT</th><th>Nội dung</th><th class="c" style="width:90px">Số liệu</th><th class="c" style="width:150px">Ghi chú</th></tr>
              <?php foreach ($tongHop as $i => $r): ?>
              <tr><td class="c"><?= $i + 1 ?></td><td><?= h($r[0]) ?></td><td class="num"><?= h($r[1]) ?></td><td class="c"><?= h($r[2]) ?></td></tr>
              <?php endforeach; ?>
            </table>
          </div>
        </section>

        <section class="card">
          <h3>Chi tiết thông tin giải mã tiếp nhận trong ngày</h3>
          <?php if (!$d['tasks']): ?>
            <div class="none">Không có nhiệm vụ giải mã nào được tiếp nhận trong ngày.</div>
          <?php else: ?>
          <div class="table-wrap">
            <table class="tbl">
              <tr><th class="c">STT</th><th>Dạng dữ liệu</th><th class="c">Số lượng</th><th>Nơi trả lời</th><th class="c">Trạng thái</th><th>Thông tin trao đổi / kịch bản – kết quả</th></tr>
              <?php foreach ($d['tasks'] as $i => $t): ?>
              <tr>
                <td class="c"><?= $i + 1 ?></td>
                <td><?= h($t['dang_du_lieu']) ?><?= (int)$t['cong_van'] === 1 ? '<span class="kb">(có công văn)</span>' : '' ?></td>
                <td class="c"><?= h($t['so_luong']) ?></td>
                <td><?= h($t['noi_tra_loi']) ?></td>
                <td class="c"><?= h(bcn_trang_thai($t['trang_thai'])) ?></td>
                <td>
                  <?php if (trim((string)$t['thong_tin_trao_doi']) !== ''): ?><span class="kb">Trao đổi: <?= h($t['thong_tin_trao_doi']) ?></span><?php endif; ?>
                  <?php foreach ($t['kich_ban'] as $j => $s): ?>
                    <span class="kb">KB<?= $j + 1 ?>: <?= h($s['noi_dung']) ?> → KQ: <?= h(trim((string)$s['ket_qua']) !== '' ? $s['ket_qua'] : 'chưa có') ?></span>
                  <?php endforeach; ?>
                  <?php if (trim((string)$t['thong_tin_trao_doi']) === '' && !$t['kich_ban']): ?>—<?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </table>
          </div>
          <?php endif; ?>
        </section>
      </div>
    </div>
  </div>

  <script>
    var bcForm = document.getElementById('bcForm');
    var bcnSaveForm = document.getElementById('bcnSaveForm');
    var bcnPreview = document.getElementById('bcnPreview');
    var bcnDirty = false;

    function setDirty(flag) {
      bcnDirty = !!flag;
      var badge = document.getElementById('bcnDirtyBadge');
      if (badge) badge.classList.toggle('show', bcnDirty);
    }

    function syncFieldToPreview(field, rawValue) {
      if (!bcnPreview) return;
      var val = String(rawValue ?? '').replace(/\u00a0/g, ' ');
      bcnPreview.querySelectorAll('[data-bcn-field="' + field + '"]').forEach(function (el) {
        if (document.activeElement === el) return;
        if (el.getAttribute('data-bcn-multiline') === '1') {
          el.innerText = val.trim();
        } else {
          el.textContent = val.replace(/\s*\n+\s*/g, ' ').trim();
        }
      });
    }

    function syncFieldToSaveForm(field, value) {
      if (!bcnSaveForm || !bcnSaveForm.elements[field]) return;
      bcnSaveForm.elements[field].value = value;
    }

    function syncAllToSaveForm() {
      if (!bcnPreview || !bcnSaveForm) return;
      bcnPreview.querySelectorAll('[data-bcn-field]').forEach(function (el) {
        var field = el.getAttribute('data-bcn-field');
        var raw = (el.innerText || '').replace(/\u00a0/g, ' ');
        var clean = el.getAttribute('data-bcn-multiline') === '1' ? raw.trim() : raw.replace(/\s*\n+\s*/g, ' ').trim();
        syncFieldToSaveForm(field, clean);
      });
    }

    function savePreviewToDb() {
      syncAllToSaveForm();
      setDirty(false);
      bcnSaveForm.submit();
    }

    function exportDoc() {
      if (bcnDirty) {
        if (confirm('Bạn có thay đổi chưa lưu trong bản xem trước. Lưu trước khi xuất file Word nhé?')) {
          savePreviewToDb();
          return;
        }
      }
      var url = 'bao_cao_ngay.php?ngay=' + encodeURIComponent(bcnSaveForm.elements['ngay'].value) + '&xuat=doc';
      window.location.href = url;
    }

    // Đồng bộ 2 chiều theo thời gian thực giữa "Thông tin báo cáo" và bản xem trước
    if (bcForm) {
      bcForm.addEventListener('input', function (e) {
        var t = e.target;
        if (!t || !t.name || t.name === 'ngay') return;
        syncFieldToPreview(t.name, t.value);
        syncFieldToSaveForm(t.name, t.value);
        setDirty(true);
      });
    }

    if (bcnPreview) {
      bcnPreview.addEventListener('input', function (e) {
        var t = e.target;
        if (!t || !t.getAttribute) return;
        var field = t.getAttribute('data-bcn-field');
        if (!field) return;
        var raw = (t.innerText || '').replace(/\u00a0/g, ' ');
        var clean = t.getAttribute('data-bcn-multiline') === '1' ? raw.trim() : raw.replace(/\s*\n+\s*/g, ' ').trim();
        syncFieldToSaveForm(field, clean);
        if (bcForm && bcForm.elements[field]) {
          bcForm.elements[field].value = clean;
        }
        setDirty(true);
      });
      bcnPreview.addEventListener('keydown', function (e) {
        var t = e.target;
        if (e.key === 'Enter' && t && t.getAttribute && t.getAttribute('data-bcn-multiline') === '0') {
          e.preventDefault();
          t.blur();
        }
      });
    }
  </script>
</body>
</html>