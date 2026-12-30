<?php
// =====================================================================
// BÁO CÁO NGÀY — lấy số liệu từ MySQL, viết thành văn bản bằng lời và xuất Word.
// File Word được tạo từ chính mẫu `mau_bao_cao_ngay.docx` (giữ nguyên phông, quốc hiệu,
// đường kẻ...), chỉ thay phần nội dung. Cần extension zip + dom của PHP (XAMPP mặc định có).
//
// Quy ước "nhiệm vụ tiếp nhận trong ngày D":
//   ngày tiếp nhận = ngay_nhan_yeu_cau, nếu trống thì ngay_nhan (ngày nhận CV),
//   nếu vẫn trống thì ngày tạo bản ghi (created_at).
// =====================================================================

const BCN_TRANG_THAI = [
  'dang_xu_ly' => 'Đang xử lý',
  'tam_dung'   => 'Tạm dừng',
  'dung'       => 'Dừng',
  'hoan_thanh' => 'Đã hoàn thành',
];

function bcn_trang_thai($v) {
  $v = ($v === null || $v === '') ? 'hoan_thanh' : $v; // cùng quy ước với thong_ke.php
  return BCN_TRANG_THAI[$v] ?? $v;
}

// "1.250 file" -> 1250 ; không có số -> 0
function bcn_so_luong($s) {
  if (!preg_match('/\d[\d.,]*/', (string)$s, $m)) return 0;
  return (int)str_replace(['.', ','], '', $m[0]);
}

// ---------------------------------------------------------------------
// 1) LẤY SỐ LIỆU
// ---------------------------------------------------------------------
function bcn_lay_so_lieu(mysqli $conn, string $date): array {
  $ngayTN = "COALESCE(t.ngay_nhan_yeu_cau, t.ngay_nhan, DATE(t.created_at))";

  $stmt = $conn->prepare("SELECT t.* FROM testgiaima t WHERE DATE($ngayTN) = ? ORDER BY t.id ASC");
  $stmt->bind_param('s', $date);
  $stmt->execute();
  $tasks = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
  $stmt->close();

  // Kịch bản của các nhiệm vụ tiếp nhận trong ngày
  $kb = [];
  if ($tasks) {
    $ids = implode(',', array_map('intval', array_column($tasks, 'id')));
    $r = $conn->query("SELECT * FROM chi_tiet_kich_ban WHERE giaima_id IN ($ids) ORDER BY id ASC");
    if ($r) foreach ($r->fetch_all(MYSQLI_ASSOC) as $row) $kb[$row['giaima_id']][] = $row;
  }

  $byStatus = array_fill_keys(array_keys(BCN_TRANG_THAI), 0);
  $soLuong = 0; $soLuongHoanThanh = 0; $coCV = 0; $soKB = 0; $kbCoKQ = 0;
  foreach ($tasks as &$t) {
    $k = ($t['trang_thai'] === null || $t['trang_thai'] === '') ? 'hoan_thanh' : $t['trang_thai'];
    if (isset($byStatus[$k])) $byStatus[$k]++;
    $soLuong += bcn_so_luong($t['so_luong']);
    $soLuongHoanThanh += (int)($t['so_luong_hoan_thanh'] ?? 0);
    if ((int)$t['cong_van'] === 1) $coCV++;
    $t['kich_ban'] = $kb[$t['id']] ?? [];
    $soKB += count($t['kich_ban']);
    foreach ($t['kich_ban'] as $s) if (trim((string)$s['ket_qua']) !== '') $kbCoKQ++;
  }
  unset($t);

  // Công văn nhận trong ngày (theo ngày nhận CV), không phụ thuộc ngày nhận yêu cầu
  $stmt = $conn->prepare("SELECT COUNT(*) c FROM testgiaima WHERE cong_van = 1 AND DATE(ngay_nhan) = ?");
  $stmt->bind_param('s', $date);
  $stmt->execute();
  $cvNhan = (int)$stmt->get_result()->fetch_assoc()['c'];
  $stmt->close();

  // Tồn hiện tại (toàn bộ nhiệm vụ chưa xong): đang xử lý + tạm dừng
  $r = $conn->query("SELECT COUNT(*) c FROM testgiaima WHERE trang_thai IN ('dang_xu_ly','tam_dung')");
  $ton = $r ? (int)$r->fetch_assoc()['c'] : 0;

  // Điện mật: file nhận / file giải mã trong ngày và lũy kế đến hết ngày (bảng dien_mat_file, tab Điện mật)
  $dm = ['ngay' => [], 'lk' => [], 'nhan' => 0, 'giai' => 0, 'lk_nhan' => 0, 'lk_giai' => 0];
  try {
    $st = $conn->prepare("SELECT ten, SUM(so_nhan) a, SUM(so_giai_ma) b FROM dien_mat_file WHERE ngay = ? GROUP BY ten ORDER BY MIN(id)");
    if ($st) {
      $st->bind_param('s', $date); $st->execute();
      foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $x) {
        $dm['ngay'][] = ['ten' => $x['ten'], 'nhan' => (int)$x['a'], 'giai' => (int)$x['b']];
        $dm['nhan'] += (int)$x['a']; $dm['giai'] += (int)$x['b'];
      }
      $st->close();
    }
    $st = $conn->prepare("SELECT ten, SUM(so_nhan) a, SUM(so_giai_ma) b FROM dien_mat_file WHERE ngay <= ? GROUP BY ten ORDER BY MIN(id)");
    if ($st) {
      $st->bind_param('s', $date); $st->execute();
      foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $x) {
        $dm['lk'][] = ['ten' => $x['ten'], 'nhan' => (int)$x['a'], 'giai' => (int)$x['b']];
        $dm['lk_nhan'] += (int)$x['a']; $dm['lk_giai'] += (int)$x['b'];
      }
      $st->close();
    }
  } catch (Throwable $e) { /* chưa có bảng điện mật: bỏ qua phần này */ }

  // Mục tiêu chung: số file giao thức nhận trong ngày + nội dung viết sau thống kê (bảng muc_tieu_chung)
  $mtc = ['theo_gt' => [], 'theo_dia_chi' => ['Đà Nẵng' => [], 'TPHCM' => []], 'tong' => 0, 'tong_dia_chi' => ['Đà Nẵng' => 0, 'TPHCM' => 0], 'noi_dung' => []];
  try {
    $st = $conn->prepare("SELECT dia_chi, giao_thuc, SUM(so_luong) a FROM muc_tieu_chung WHERE ngay = ? GROUP BY dia_chi, giao_thuc ORDER BY dia_chi, MIN(id)");
    if ($st) {
      $st->bind_param('s', $date); $st->execute();
      foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $x) {
        $address = in_array($x['dia_chi'], ['Đà Nẵng', 'TPHCM'], true) ? $x['dia_chi'] : 'Chưa phân loại';
        $amount = (int)$x['a'];
        $mtc['theo_gt'][$x['giao_thuc']] = ($mtc['theo_gt'][$x['giao_thuc']] ?? 0) + $amount;
        if (!isset($mtc['theo_dia_chi'][$address])) $mtc['theo_dia_chi'][$address] = [];
        $mtc['theo_dia_chi'][$address][$x['giao_thuc']] = $amount;
        if (!isset($mtc['tong_dia_chi'][$address])) $mtc['tong_dia_chi'][$address] = 0;
        $mtc['tong_dia_chi'][$address] += $amount;
        $mtc['tong'] += $amount;
      }
      $st->close();
    }
    $st = $conn->prepare("SELECT dia_chi, giao_thuc, noi_dung FROM muc_tieu_chung WHERE ngay = ? AND noi_dung IS NOT NULL AND TRIM(noi_dung) <> '' ORDER BY id");
    if ($st) {
      $st->bind_param('s', $date); $st->execute();
      foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $x) $mtc['noi_dung'][] = $x;
      $st->close();
    }
  } catch (Throwable $e) { /* chưa có bảng mục tiêu chung: bỏ qua */ }

  // Kế hoạch – báo cáo – công văn làm trong ngày (bảng cvkhbc, tab KH – BC – CV)
  $cv = ['tong' => 0, 'theo_loai' => ['ke_hoach' => 0, 'bao_cao' => 0, 'cong_van' => 0], 'mat' => 0, 'ds' => []];
  try {
    $st = $conn->prepare("SELECT loai, so_cvkhbc, gui_phong, noi_nhan, do_mat, nguoi_lam FROM cvkhbc WHERE ngay_lam = ? ORDER BY id");
    if ($st) {
      $st->bind_param('s', $date); $st->execute();
      foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $x) {
        $cv['ds'][] = $x; $cv['tong']++;
        $cv['theo_loai'][$x['loai']] = ($cv['theo_loai'][$x['loai']] ?? 0) + 1;
        if ($x['do_mat'] !== 'khong') $cv['mat']++;
      }
      $st->close();
    }
  } catch (Throwable $e) { /* chưa có bảng cvkhbc: bỏ qua */ }

  return [
    'date' => $date, 'tasks' => $tasks, 'by_status' => $byStatus,
    'so_nhiem_vu' => count($tasks), 'so_luong' => $soLuong, 'so_luong_hoan_thanh' => $soLuongHoanThanh, 'co_cv' => $coCV,
    'so_kb' => $soKB, 'kb_co_kq' => $kbCoKQ, 'cv_nhan' => $cvNhan, 'ton' => $ton,
    'dien_mat' => $dm,
    'muc_tieu_chung' => $mtc,
    'cvkhbc' => $cv,
  ];
}

// Dòng số liệu tổng hợp (dùng cho BẢNG XEM TRƯỚC trên web): [nội dung, số liệu, ghi chú]
function bcn_dong_tong_hop(array $d): array {
  $s = $d['by_status'];
  return [
    ['Tổng số yêu cầu giải mã tiếp nhận trong ngày', $d['so_nhiem_vu'], 'yêu cầu'],
    ['Tổng số file nhận được', $d['so_luong'], 'file'],
    ['Tổng số file đã hoàn thành giải mã', $d['so_luong_hoan_thanh'], 'file'],
    ['Yêu cầu tiếp nhận có công văn', $d['co_cv'], 'yêu cầu'],
    ['Công văn nhận trong ngày (theo ngày nhận CV)', $d['cv_nhan'], 'công văn'],
    ['Kịch bản đã xây dựng cho các yêu cầu tiếp nhận', $d['so_kb'], 'kịch bản'],
    ['Kịch bản đã có kết quả', $d['kb_co_kq'], 'kịch bản'],
    ['Yêu cầu tiếp nhận — đang xử lý', $s['dang_xu_ly'], 'yêu cầu'],
    ['Yêu cầu tiếp nhận — tạm dừng', $s['tam_dung'], 'yêu cầu'],
    ['Yêu cầu tiếp nhận — dừng', $s['dung'], 'yêu cầu'],
    ['Yêu cầu tiếp nhận — đã hoàn thành', $s['hoan_thanh'], 'yêu cầu'],
    ['Tổng yêu cầu còn tồn đọng', $d['ton'], 'yêu cầu'],
    ['Điện mật — số lượng nhận trong ngày', $d['dien_mat']['nhan'], 'file'],
    ['Điện mật — số lượng giải mã trong ngày', $d['dien_mat']['giai'], 'file'],
    ['Điện mật — nhận đến ngày hôm nay', $d['dien_mat']['lk_nhan'], 'file'],
    ['Điện mật — giải mã được đến ngày hôm nay', $d['dien_mat']['lk_giai'], 'file'],
    ['Mục tiêu chung — file nhận trong ngày', $d['muc_tieu_chung']['tong'], 'file'],
    ['KH/BC/CV thực hiện trong ngày', $d['cvkhbc']['tong'], 'văn bản'],
  ];
}

// ---------------------------------------------------------------------
// 2) VIẾT NỘI DUNG BẰNG LỜI
// ---------------------------------------------------------------------
// Gom nhóm: trả về [nhãn => tổng], nhãn so sánh không phân biệt hoa/thường
function bcn_nhom(array $tasks, callable $nhan, callable $gia_tri): array {
  $out = []; $label = [];
  foreach ($tasks as $t) {
    $l = trim(preg_replace('/\s+/u', ' ', (string)$nhan($t)));
    if ($l === '') $l = '(chưa ghi rõ)';
    $k = mb_strtolower($l);
    $label[$k] = $label[$k] ?? $l;
    $out[$k] = ($out[$k] ?? 0) + $gia_tri($t);
  }
  $res = [];
  foreach ($out as $k => $v) $res[$label[$k]] = $v;
  arsort($res);
  return $res;
}

// {A:2, B:1} + 'y/c' -> "A: 2 y/c; B: 1 y/c"
function bcn_liet_ke(array $g, string $dv, string $noi = '; ', bool $kieuNgoac = false): string {
  $p = [];
  foreach ($g as $l => $v) $p[] = $kieuNgoac ? "$l ($v $dv)" : "$l: $v $dv";
  return implode($noi, $p);
}

// Một dòng cho mỗi điện mật. "Điện mật A" -> hậu tố "A". Đơn vị: bức điện (theo mẫu báo cáo).
function bcn_dong_dien_mat(string $ten, int $nhan, int $giai): string {
  $ten = trim($ten);
  $hau = preg_match('/^điện\s*mật\s+(.+)$/iu', $ten, $m) ? $m[1] : $ten;
  $n = sprintf('%02d', $nhan); $g = sprintf('%02d', $giai);
  if ($nhan > 0 && $giai > 0) {
    $tx = ($nhan === $giai) ? "Tiếp nhận và hoàn thành $n bức điện $hau."
                            : "Tiếp nhận $n bức điện $hau, hoàn thành $g bức điện $hau.";
  } elseif ($nhan > 0) {
    $tx = "Tiếp nhận $n bức điện $hau, tiếp tục nghiên cứu thám mã.";
  } elseif ($giai > 0) {
    $tx = "Hoàn thành $g bức điện $hau (tiếp nhận từ các ngày trước).";
  } else {
    $tx = 'Tiếp tục nghiên cứu thám mã.';
  }
  return "- $ten: $tx";
}

/**
 * Nội dung báo cáo dạng lời. Trả về danh sách khối:
 *   ['kind' => line|plus|h2|body|nx, 'segs' => [[text, bold(true/false/null)], ...]]
 * Dùng chung cho xem trước trên web và xuất Word.
 */
function bcn_van_ban(array $d, array $f): array {
  $n   = $d['so_nhiem_vu'];
  $s   = $d['by_status'];
  $dmy = date('d/m/Y', strtotime($d['date']));
  $B = []; // các khối

  // --- I. TÌNH HÌNH ---
  if ($n === 0) {
    $B[] = ['line', [["\t- Tổng số yêu cầu thực hiện: ", true], ["0", true], [" yêu cầu.", true]]];
  } else {
    $B[] = ['line', [["\t- Tổng số yêu cầu thực hiện: ", true], [(string)$n, true], [" yêu cầu, gồm:", true]]];
    $theoDang = bcn_nhom($d['tasks'], fn($t) => $t['dang_du_lieu'], fn($t) => 1);
    $B[] = ['plus', [["\t+ ", true], ["Về giải mã dữ liệu", true], [": ", true], ["$n ", true],
                     ['yêu cầu gồm: ' . bcn_liet_ke($theoDang, 'y/c') . '.', false]]];
  }

  // --- 1. Điện mật (mục riêng, theo mẫu: "- Điện mật A: Tiếp nhận và hoàn thành 05 bức điện A.") ---
  $B[] = ['h2', [['1.', true], [' ', false], ['Điện mật', true]]];
  $dm  = $d['dien_mat'] ?? ['ngay' => [], 'lk' => []];
  $hom = [];
  foreach ($dm['ngay'] as $x) $hom[mb_strtolower($x['ten'])] = $x;
  $dongDM = [];
  foreach ($dm['lk'] as $x) {
    $k = mb_strtolower($x['ten']);
    if (isset($hom[$k])) $dongDM[] = bcn_dong_dien_mat($x['ten'], $hom[$k]['nhan'], $hom[$k]['giai']);
    elseif ($x['nhan'] > $x['giai']) $dongDM[] = bcn_dong_dien_mat($x['ten'], 0, 0); // còn tồn, chưa giải xong
  }
  if ($dongDM) {
    foreach ($dongDM as $line) $B[] = ['body', [[$line, null]]];
  } else {
    $B[] = ['body', [["- Trong ngày $dmy không có điện mật tiếp nhận hoặc giải mã.", null]]];
  }

  // --- 2. Giải mã dữ liệu ---
  $B[] = ['h2', [['2.', true], [' ', false], ['Giải mã dữ liệu', true]]];
  if ($n === 0) {
    $B[] = ['body', [["- Trong ngày $dmy không tiếp nhận yêu cầu giải mã mật khẩu mới.", null]]];
  } else {
    $tuNoi = bcn_nhom($d['tasks'], fn($t) => $t['noi_tra_loi'], fn($t) => 1);
    $xong  = array_values(array_filter($d['tasks'], fn($t) => bcn_trang_thai_key($t['trang_thai']) === 'hoan_thanh'));
    $soFile = (int)$d['so_luong_hoan_thanh'];
    $cau = "- Tiếp nhận $n yêu cầu giải mã mật khẩu từ " . bcn_liet_ke($tuNoi, 'y/c', ', ', true) . '. ';
    if ($soFile > 0) {
      $fileTheoDang = bcn_nhom($d['tasks'], fn($t) => $t['dang_du_lieu'], fn($t) => (int)($t['so_luong_hoan_thanh'] ?? 0));
      $fileTheoDang = array_filter($fileTheoDang, fn($v) => $v > 0);
      $cau .= "Đã hoàn thành giải mã $soFile file" . ($fileTheoDang ? ' (' . bcn_liet_ke($fileTheoDang, 'file') . ')' : '') . '. ';
    } else {
      $cau .= 'Chưa ghi nhận file hoàn thành giải mã. ';
    }
    $cau .= 'Có ' . count($xong) . ' yêu cầu đã chuyển trạng thái hoàn thành.';
    $B[] = ['body', [[$cau, null]]];

    // Phần còn lại
    $con = [];
    if ($s['dang_xu_ly']) $con[] = $s['dang_xu_ly'] . ' yêu cầu đang xử lý';
    if ($s['tam_dung'])   $con[] = $s['tam_dung'] . ' yêu cầu tạm dừng';
    if ($s['dung'])       $con[] = $s['dung'] . ' yêu cầu dừng';
    $B[] = ['body', [[$con ? '- Còn lại ' . implode(', ', $con) . '.' : '- Các yêu cầu tiếp nhận trong ngày đã hoàn thành, không còn yêu cầu tồn.', null]]];

    if ($d['so_kb'] > 0) {
      $B[] = ['body', [["- Đã xây dựng {$d['so_kb']} kịch bản cho các yêu cầu tiếp nhận, trong đó {$d['kb_co_kq']} kịch bản đã có kết quả.", null]]];
    }
  }
  // Mục tiêu chung (thuộc mục 2): thống kê file giao thức nhận + nội dung viết sau thống kê
  $mtc = $d['muc_tieu_chung'] ?? ['theo_gt' => [], 'tong' => 0, 'noi_dung' => []];
  if ($mtc['tong'] > 0) {
    $B[] = ['body', [['- Mục tiêu chung: tiếp nhận tổng cộng ' . $mtc['tong'] . ' file giao thức.', null]]];
    foreach (['Đà Nẵng', 'TPHCM', 'Chưa phân loại'] as $address) {
      $amount = (int)($mtc['tong_dia_chi'][$address] ?? 0);
      if ($amount > 0) {
        $protocols = $mtc['theo_dia_chi'][$address] ?? [];
        $B[] = ['body', [['+ ' . $address . ': ' . $amount . ' file (' . bcn_liet_ke($protocols, 'file') . ').', null]]];
      }
    }
  }
  foreach ($mtc['noi_dung'] as $x) {
    $txt = trim(preg_replace('/\s+/u', ' ', (string)$x['noi_dung']));
    $address = trim((string)($x['dia_chi'] ?? ''));
    $prefix = $address !== '' ? $address . ' – ' : '';
    $B[] = ['body', [['- Nội dung giải mã (' . $prefix . trim($x['giao_thuc']) . '): ' . $txt, null]]];
  }
  $B[] = ['body', [["- Toàn đơn vị hiện còn {$d['ton']} yêu cầu đang xử lý hoặc tạm dừng, chuyển sang ngày tiếp theo.", null]]];

  // --- 2. Kế hoạch công văn báo cáo gửi các Phòng ---
  $B[] = ['h2', [['3.', true], [' ', false], ['Kế hoạch công văn báo cáo gửi các Phòng', true]]];
  $coCV = array_values(array_filter($d['tasks'], fn($t) => (int)$t['cong_van'] === 1));
  $cv = $d['cvkhbc'] ?? ['tong' => 0, 'theo_loai' => [], 'mat' => 0, 'ds' => []];
  $TEN_CV  = ['ke_hoach' => 'Kế hoạch', 'bao_cao' => 'Báo cáo', 'cong_van' => 'Công văn'];
  $TEN_MAT = ['khong' => '', 'mat' => 'Mật', 'toi_mat' => 'Tối mật', 'tuyet_mat' => 'Tuyệt mật'];
  if ($cv['tong'] > 0) {
    // Tổng số theo loại, ví dụ: "2 kế hoạch, 1 báo cáo, 3 công văn"
    $ph = [];
    foreach (['ke_hoach' => 'kế hoạch', 'bao_cao' => 'báo cáo', 'cong_van' => 'công văn'] as $k => $ten) {
      if (!empty($cv['theo_loai'][$k])) $ph[] = $cv['theo_loai'][$k] . ' ' . $ten;
    }
    $cau = '- Trong ngày thực hiện ' . $cv['tong'] . ' văn bản: ' . implode(', ', $ph) . '.';
    if ($cv['mat'] > 0) $cau .= ' Trong đó có ' . $cv['mat'] . ' văn bản có độ mật.';
    $B[] = ['body', [[$cau, null]]];
    // Từng văn bản: loại, số, độ mật, gửi Phòng (phúc đáp), nơi nhận
    foreach (array_slice($cv['ds'], 0, 40) as $x) {
      $ct = ($TEN_CV[$x['loai']] ?? 'Văn bản') . (trim($x['so_cvkhbc']) !== '' ? ' số ' . trim($x['so_cvkhbc']) : '');
      if (($TEN_MAT[$x['do_mat']] ?? '') !== '') $ct .= ', độ mật ' . $TEN_MAT[$x['do_mat']];
      if (trim($x['gui_phong']) !== '') $ct .= ', gửi ' . (mb_stripos(trim($x['gui_phong']), 'phòng') === 0 ? '' : 'Phòng ') . trim($x['gui_phong']) . ' (phúc đáp)';
      if (trim($x['noi_nhan']) !== '')  $ct .= ', nơi nhận: ' . trim($x['noi_nhan']);
      $B[] = ['body', [['- ' . $ct . '.', null]]];
    }
    if (count($cv['ds']) > 40) $B[] = ['body', [['- Và ' . (count($cv['ds']) - 40) . ' văn bản khác.', null]]];
    if ($coCV) {
      $theoPhong = bcn_nhom($coCV, fn($t) => $t['noi_tra_loi'], fn($t) => 1);
      $B[] = ['body', [['- Có ' . count($coCV) . ' yêu cầu giải mã kèm công văn, cần báo cáo kết quả gửi ' . bcn_liet_ke($theoPhong, 'y/c', ', ', true) . '.', null]]];
    }
  } elseif ($coCV) {
    $theoPhong = bcn_nhom($coCV, fn($t) => $t['noi_tra_loi'], fn($t) => 1);
    $B[] = ['body', [['- Có ' . count($coCV) . ' yêu cầu kèm công văn, cần báo cáo kết quả gửi ' . bcn_liet_ke($theoPhong, 'y/c', ', ', true) . '.', null]]];
  } else {
    $B[] = ['body', [['- Trong ngày không có kế hoạch, báo cáo, công văn nào cần gửi các Phòng.', null]]];
  }
  if ($d['cv_nhan'] > 0) {
    $B[] = ['body', [["- Số công văn nhận trong ngày: {$d['cv_nhan']} công văn.", null]]];
  }

  // --- III. Nhận xét (đoạn tiêu đề "III. Nhận xét đánh giá" giữ nguyên theo mẫu) ---
  $nx = trim($f['nhan_xet'] ?? '') !== '' ? $f['nhan_xet'] : bcn_nhan_xet_tu_dong($d);
  foreach (preg_split('/\R/u', trim($nx)) as $line) {
    if (trim($line) !== '') $B[] = ['nx', [[trim($line), null]]];
  }

  return array_map(fn($b) => ['kind' => $b[0], 'segs' => $b[1]], $B);
}

function bcn_trang_thai_key($v) {
  return ($v === null || $v === '') ? 'hoan_thanh' : $v;
}

function bcn_nhan_xet_tu_dong(array $d): string {
  $dmy = date('d/m/Y', strtotime($d['date']));
  if ($d['so_nhiem_vu'] === 0) {
    return "Ngày $dmy không tiếp nhận yêu cầu giải mã mới. Hiện còn {$d['ton']} yêu cầu đang xử lý hoặc tạm dừng.";
  }
  $s = $d['by_status'];
  return "Ngày $dmy tiếp nhận {$d['so_nhiem_vu']} yêu cầu giải mã, nhận {$d['so_luong']} file và đã hoàn thành giải mã {$d['so_luong_hoan_thanh']} file. "
       . "Trong đó {$s['hoan_thanh']} yêu cầu đã hoàn thành, {$s['dang_xu_ly']} đang xử lý, {$s['tam_dung']} tạm dừng, {$s['dung']} dừng. "
       . "Toàn đơn vị còn {$d['ton']} yêu cầu tồn, chuyển sang ngày tiếp theo.";
}

// ---------------------------------------------------------------------
// 3) ĐIỀN VÀO MẪU WORD
// ---------------------------------------------------------------------
const BCN_W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

function bcn_text_of(DOMElement $p): string {
  $t = '';
  foreach ((new DOMXPath($p->ownerDocument))->query('.//*[local-name()="t" or local-name()="tab"]', $p) as $n) {
    $t .= $n->localName === 'tab' ? "\t" : $n->textContent;
  }
  return $t;
}

// Thay chữ trong đoạn: giữ nguyên hình vẽ/đường kẻ, giữ định dạng của run đầu tiên.
// $segs: [[text, bold]] với bold = true/false/null (null = như mẫu). "\t" -> phím Tab.
function bcn_set_runs(DOMElement $p, array $segs, ?DOMElement $baseRPr = null): void {
  $dom = $p->ownerDocument;
  $xp  = new DOMXPath($dom); $xp->registerNamespace('w', BCN_W);
  $runs = $xp->query('./w:r', $p);
  if ($baseRPr === null) {
    foreach ($runs as $r) {
      if ($xp->query('.//w:drawing|.//w:pict', $r)->length) continue;
      $rp = $xp->query('./w:rPr', $r)->item(0);
      if ($rp) { $baseRPr = $rp; break; }
    }
  }
  $base = $baseRPr ? $baseRPr->cloneNode(true) : $dom->createElementNS(BCN_W, 'w:rPr');
  foreach ($xp->query('./w:r', $p) as $r) {
    if (!$xp->query('.//w:drawing|.//w:pict', $r)->length) $p->removeChild($r);
  }
  foreach ($segs as [$text, $bold]) {
    $rPr = $base->cloneNode(true);
    foreach ($xp->query('./w:color[@w:val="FF0000"]', $rPr) as $c) $rPr->removeChild($c); // bỏ màu đỏ "ô cần điền"
    if ($bold !== null) {
      foreach ($xp->query('./w:b|./w:bCs', $rPr) as $b) $rPr->removeChild($b);
      if ($bold) $rPr->insertBefore($dom->createElementNS(BCN_W, 'w:b'), $rPr->firstChild);
    }
    $r = $dom->createElementNS(BCN_W, 'w:r');
    $r->appendChild($rPr);
    foreach (preg_split('/(\t)/u', (string)$text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $piece) {
      if ($piece === "\t") { $r->appendChild($dom->createElementNS(BCN_W, 'w:tab')); continue; }
      $t = $dom->createElementNS(BCN_W, 'w:t');
      $t->appendChild($dom->createTextNode($piece));
      $t->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
      $r->appendChild($t);
    }
    $p->appendChild($r);
  }
}

/**
 * Tạo file .docx từ mẫu. $f: so_bc, dia_danh, kinh_gui, qua_phong, nguoi_duyet, nhan_xet
 * Trả về nội dung nhị phân.
 */
function bcn_tao_docx(array $d, array $f, ?string $mau = null): string {
  $mau = $mau ?? (__DIR__ . '/mau_bao_cao_ngay.docx');
  if (!is_file($mau)) throw new RuntimeException('Không tìm thấy file mẫu: ' . basename($mau));

  $tmp = tempnam(sys_get_temp_dir(), 'bcn');
  copy($mau, $tmp);
  $zip = new ZipArchive();
  if ($zip->open($tmp) !== true) throw new RuntimeException('Không mở được file mẫu (kiểm tra extension zip của PHP).');
  $dom = new DOMDocument();
  $dom->preserveWhiteSpace = true;
  $dom->loadXML($zip->getFromName('word/document.xml'));
  $xp = new DOMXPath($dom); $xp->registerNamespace('w', BCN_W);

  $ts = strtotime($d['date']);
  [$ng, $th, $na] = [date('d', $ts), date('m', $ts), date('Y', $ts)];

  $body = $dom->getElementsByTagNameNS(BCN_W, 'body')->item(0);
  $tbls = $xp->query('./w:tbl', $body);
  $head = $tbls->item(0);
  $sig  = $tbls->item($tbls->length - 1);

  // --- Bảng đầu: ngày tháng, số báo cáo, bỏ ký tự thừa ---
  foreach ($xp->query('.//w:p', $head) as $p) {
    $t = bcn_text_of($p);
    if (strpos($t, 'Hà Nội, ngày') !== false || strpos($t, ', ngày') !== false) {
      bcn_set_runs($p, [[$f['dia_danh'] . ", ngày $ng tháng $th năm $na", null]]);
    } elseif (strpos($t, '/BCNg') !== false) {
      bcn_set_runs($p, [['Số: ' . ($f['so_bc'] !== '' ? $f['so_bc'] : '   ') . '/BCNg', null]]);
    } elseif (trim($t) === '`') {
      bcn_set_runs($p, []);
    }
  }

  // --- Các đoạn thân (giữa bảng đầu và bảng ký) ---
  $mid = [];
  for ($n = $head->nextSibling; $n && $n !== $sig; $n = $n->nextSibling) {
    if ($n instanceof DOMElement) $mid[] = $n;
  }
  $find = function (callable $test, string $ten) use ($mid) {
    foreach ($mid as $p) if ($p->localName === 'p' && $test(trim(bcn_text_of($p)), $p)) return $p;
    throw new RuntimeException("Mẫu Word không đúng cấu trúc, thiếu đoạn: $ten");
  };
  $sw = fn($pre) => fn($t) => mb_strpos($t, $pre) === 0;
  $ct = fn($sub) => fn($t) => mb_strpos($t, $sub) !== false;

  $P = [
    'empty0' => $mid[0],
    'title'  => $find($sw('BÁO CÁO'), 'BÁO CÁO'),
    'sub'    => $find($sw('Tình hình'), 'Tình hình, kết quả ngày'),
    'rule'   => $find(fn($t, $p) => $t === '' && $xp->query('.//w:drawing|.//w:pict', $p)->length > 0, 'đường kẻ dưới tiêu đề'),
    'kg'     => $find($sw('Kính gửi:'), 'Kính gửi:'),
    'qua'    => $find($sw('(Qua'), '(Qua Phòng … tập hợp)'),
    'h1'     => $find($sw('I. TÌNH HÌNH'), 'I. TÌNH HÌNH'),
    'line'   => $find($ct('Tổng số yêu cầu'), '- Tổng số yêu cầu thực hiện'),
    'plus'   => $find($ct('Về mảng A'), '+ Về mảng A'),
    'h2'     => $find($ct('Giải mã dữ liệu'), '2. Giải mã dữ liệu'),
    'body'   => $find($ct('Điện mật C'), '- Điện mật C'),
    'nxh'    => $find($sw('III.'), 'III. Nhận xét đánh giá'),
    'end'    => $find($sw('Kính gửi.'), 'Kính gửi./.'),
  ];
  // các đoạn trống cuối mẫu (sau "Kính gửi./.")
  $tail = [];
  $after = false;
  foreach ($mid as $p) { if ($p === $P['end']) { $after = true; continue; } if ($after) $tail[] = $p; }

  $clone = fn($k) => $P[$k]->cloneNode(true);
  $new = [];

  $new[] = $clone('empty0');
  $x = $clone('title'); $new[] = $x;
  $x = $clone('sub');   bcn_set_runs($x, [["Tình hình, kết quả ngày $ng/$th/$na", true]]); $new[] = $x;
  $new[] = $clone('rule');
  $x = $clone('kg');    bcn_set_runs($x, [['Kính gửi: ' . $f['kinh_gui'], null]]); $new[] = $x;
  if (trim($f['qua_phong']) !== '') {
    $ph = trim($f['qua_phong']);
    if (mb_stripos($ph, 'phòng') !== 0) $ph = 'Phòng ' . $ph;
    $x = $clone('qua'); bcn_set_runs($x, [["(Qua $ph tập hợp)", null]]); $new[] = $x;
  }
  $new[] = $clone('h1');

  $proto = ['line' => 'line', 'plus' => 'plus', 'h2' => 'h2', 'body' => 'body', 'nx' => 'body'];
  foreach (bcn_van_ban($d, $f) as $blk) {
    if ($blk['kind'] === 'nx' && !isset($nxDone)) { $new[] = $clone('nxh'); $nxDone = true; }
    $x = $clone($proto[$blk['kind']]);
    bcn_set_runs($x, $blk['segs']);
    $new[] = $x;
  }
  if (!isset($nxDone)) $new[] = $clone('nxh');
  $new[] = $clone('end');
  foreach ($tail as $t) $new[] = $t->cloneNode(true);

  foreach ($mid as $p) $body->removeChild($p);
  foreach ($new as $n) $body->insertBefore($n, $sig);

  // --- Bảng người duyệt: điền tên (nếu có) ---
  if (trim($f['nguoi_duyet']) !== '') {
    $cells = $xp->query('.//w:tc', $sig);
    $cell = $cells->item($cells->length - 1);
    $ps = $xp->query('./w:p', $cell);
    if ($ps->length >= 7) {
      $hdr = $ps->item(0);
      $namePara = $hdr->cloneNode(true);
      bcn_set_runs($namePara, [[trim($f['nguoi_duyet']), true]]);
      $cell->replaceChild($namePara, $ps->item(5));
      $cell->removeChild($ps->item(6));
      if ($ps->length > 7) $cell->removeChild($ps->item(7));
    }
  }

  $zip->addFromString('word/document.xml', $dom->saveXML());
  $zip->close();
  $bin = file_get_contents($tmp);
  unlink($tmp);
  return $bin;
}
