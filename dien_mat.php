<?php
require_once __DIR__ . '/auth.php';
auth_require_login();
require_once __DIR__ . '/db_connect.php';
$conn->set_charset('utf8mb4');

function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function ymd($v): string {
  $v = trim((string)$v);
  return (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v)) ? $v : '';
}
function dm_null_str($v, int $maxLen = 0): ?string {
  $s = trim((string)$v);
  if ($s === '') return null;
  return $maxLen > 0 ? mb_substr($s, 0, $maxLen) : $s;
}
function dm_null_date($v): ?string {
  $s = ymd($v);
  return $s !== '' ? $s : null;
}
function dm_pad2(int $n): string {
  return $n < 10 ? ('0' . $n) : (string)$n;
}
function dm_normalize_1b($rows): array {
  if (!is_array($rows)) return [];
  $out = [];
  foreach ($rows as $r) {
    if (!is_array($r)) continue;
    $ten = trim((string)($r['ten'] ?? ''));
    $so = max(0, intval($r['so'] ?? 0));
    $nhom = trim((string)($r['nhom'] ?? ''));
    $ghi_chu = trim((string)($r['ghi_chu'] ?? ''));
    if ($ten === '' && $so === 0 && $nhom === '' && $ghi_chu === '') continue;
    if ($ten === '') $ten = 'Điện ' . (count($out) + 1);
    $out[] = [
      'ten' => mb_substr($ten, 0, 120),
      'so' => $so,
      'nhom' => mb_substr($nhom, 0, 100),
      'ghi_chu' => mb_substr($ghi_chu, 0, 150),
    ];
  }
  return $out;
}
function dm_decode_1b($raw): array {
  if (!is_string($raw) || trim($raw) === '') return [];
  $decoded = json_decode($raw, true);
  return is_array($decoded) ? dm_normalize_1b($decoded) : [];
}

function dm_pad2_or_dots(int $n): string {
  return $n > 0 ? dm_pad2($n) : '0';
}
function dm_extract_freqs(string $raw): array {
  $parts = preg_split('/[,;\s]+/u', trim($raw)) ?: [];
  $out = [];
  foreach ($parts as $p) {
    $p = trim($p, " ,;.");
    if ($p !== '') $out[] = $p;
  }
  return $out;
}
function dm_merge_unique_str(array $items): array {
  $seen = []; $out = [];
  foreach ($items as $it) {
    $v = trim((string)$it);
    if ($v === '') continue;
    $k = mb_strtolower($v, 'UTF-8');
    if (!isset($seen[$k])) { $seen[$k] = true; $out[] = $v; }
  }
  return $out;
}
function dm_norm_group_key(string $raw): string {
  $s = mb_strtolower(trim($raw), 'UTF-8');
  if ($s === '') return '';
  if (preg_match('/nh[oó]m\s*1|\b1\b/u', $s)) return '1';
  if (preg_match('/nh[oó]m\s*2|\b2\b/u', $s)) return '2';
  if (preg_match('/nh[oó]m\s*3|\b3\b/u', $s)) return '3';
  return '';
}
function dm_is_dien_b(string $ten): bool {
  return (bool)preg_match('/điện\s*mật\s*b\b|\bdm\s*b\b|^b$/iu', trim($ten));
}
function dm_default_week(): array {
  $dow = (int)date('N'); // 1 (Mon) .. 7 (Sun)
  $mon = date('Y-m-d', strtotime('-' . ($dow - 1) . ' days'));
  $sun = date('Y-m-d', strtotime($mon . ' +6 days'));
  return [$mon, $sun];
}
function dm_fmt_dmy(string $d): string {
  return ($d !== '' && strtotime($d)) ? date('d/m/Y', strtotime($d)) : '...';
}
function dm_fmt_long_date(string $d): string {
  if ($d === '' || !strtotime($d)) return 'ngày ... tháng ... năm ...';
  return 'ngày ' . (int)date('j', strtotime($d)) . ' tháng ' . (int)date('n', strtotime($d)) . ' năm ' . date('Y', strtotime($d));
}
function dm_build_weekly_cv(mysqli $conn, string $tuTuan, string $denTuan): array {
  $st = $conn->prepare("SELECT * FROM dien_mat_file WHERE ngay >= ? AND ngay <= ? ORDER BY ngay ASC, id ASC");
  $st->bind_param('ss', $tuTuan, $denTuan);
  $st->execute();
  $wRows = $st->get_result()->fetch_all(MYSQLI_ASSOC);

  $daily = [];
  $totalANhan = 0; $totalAGiai = 0;
  $totalBNhan = 0; $totalBGiai = 0;
  $allFreqsA = [];
  $groups = [
    '1' => ['nhan' => 0, 'giai' => 0, 'freqs' => []],
    '2' => ['nhan' => 0, 'giai' => 0, 'freqs' => []],
    '3' => ['nhan' => 0, 'giai' => 0, 'freqs' => []],
    'khac' => ['nhan' => 0, 'giai' => 0, 'freqs' => []],
  ];

  foreach ($wRows as $r) {
    $ngay = (string)$r['ngay'];
    $ten = (string)$r['ten'];
    $nhan = (int)$r['so_nhan'];
    $giai = (int)$r['so_giai_ma'];
    $nhomRaw = (string)($r['nhom'] ?? '');
    $tanSoRaw = (string)($r['tan_so'] ?? '');
    $freqs = dm_extract_freqs($tanSoRaw);

    if (!isset($daily[$ngay])) {
      $daily[$ngay] = ['ngay' => $ngay, 'nhan_a' => 0, 'giai_a' => 0, 'nhan_b' => 0, 'giai_b' => 0, 'rows' => []];
    }
    $daily[$ngay]['rows'][] = $r;

    if (dm_is_dien_b($ten)) {
      $totalBNhan += $nhan;
      $totalBGiai += $giai;
      $daily[$ngay]['nhan_b'] += $nhan;
      $daily[$ngay]['giai_b'] += $giai;
    } else {
      $totalANhan += $nhan;
      $totalAGiai += $giai;
      $daily[$ngay]['nhan_a'] += $nhan;
      $daily[$ngay]['giai_a'] += $giai;
      $gk = dm_norm_group_key($nhomRaw);
      if ($gk === '') $gk = 'khac';
      $groups[$gk]['nhan'] += $nhan;
      $groups[$gk]['giai'] += $giai;
      $groups[$gk]['freqs'] = dm_merge_unique_str(array_merge($groups[$gk]['freqs'], $freqs));
      $allFreqsA = dm_merge_unique_str(array_merge($allFreqsA, $freqs));
    }
  }

  $stCv = $conn->prepare("SELECT * FROM dien_mat_cv_tuan WHERE tu_ngay = ? AND den_ngay = ? LIMIT 1");
  $stCv->bind_param('ss', $tuTuan, $denTuan);
  $stCv->execute();
  $saved = $stCv->get_result()->fetch_assoc() ?: [];

  $defaults = [
    'co_quan' => 'CỤC K',
    'don_vi_gui' => 'PHÒNG Y',
    'don_vi_gui_ngan' => 'Phòng Y',
    'so_cong_van' => '/PY-Đ3',
    'trich_yeu' => 'V/v trao đổi kết quả thực hiện yêu cầu',
    'dia_danh' => 'Hà Nội',
    'ngay_van_ban' => date('Y-m-d'),
    'kinh_gui' => 'Đồng chí Trưởng phòng X.',
    'don_vi_nhan_ngan' => 'Phòng X',
    'tan_so_tong' => '',
    'nhom1_tan_so' => '',
    'nhom2_tan_so' => '',
    'nhom3_tan_so' => '',
    'nhom1_mang_dai' => '',
    'nhom2_mang_dai' => '',
    'nhom3_mang_dai' => '',
    'nhom1_noi_dung' => '',
    'nhom2_noi_dung' => '',
    'nhom3_noi_dung' => '',
    'dien_mat_b_noi_dung' => '',
    'phoi_hop_q_noi_dung' => '',
    'de_xuat_tan_so' => '',
    'de_xuat_them' => 'Đề nghị đơn vị thu tin tiếp tục thu điện mật 4 chữ số của B phục vụ công tác nghiên cứu thám mã điện mật.',
    'chuc_vu_ky' => 'TRƯỞNG PHÒNG',
    'noi_nhan_noi_dung' => '',
    'nguoi_ky_ten' => '',
  ];
  $cv = array_merge($defaults, array_filter($saved, static fn($v) => $v !== null));

  $pctA = $totalANhan > 0 ? min(100, (int)round($totalAGiai / $totalANhan * 100)) : 0;
  $freqTongAuto = implode(', ', $allFreqsA);
  $g1FreqAuto = implode(', ', $groups['1']['freqs']);
  $g2FreqAuto = implode(', ', $groups['2']['freqs']);
  $g3FreqAuto = implode(', ', $groups['3']['freqs']);

  return [
    'tu_ngay' => $tuTuan,
    'den_ngay' => $denTuan,
    'rows' => $wRows,
    'daily' => array_values($daily),
    'total_a_nhan' => $totalANhan,
    'total_a_giai' => $totalAGiai,
    'pct_a' => $pctA,
    'total_b_nhan' => $totalBNhan,
    'total_b_giai' => $totalBGiai,
    'groups' => $groups,
    'freq_tong_auto' => $freqTongAuto,
    'g_freq_auto' => ['1' => $g1FreqAuto, '2' => $g2FreqAuto, '3' => $g3FreqAuto],
    'cv' => $cv,
    'has_saved' => !empty($saved),
  ];
}
function dm_cv_editable(string $field, string $value, string $placeholder, bool $forWord, bool $multiline = false): string {
  $trimmed = trim($value);
  if ($forWord) {
    if ($trimmed === '') {
      return $multiline ? ('<em>' . h($placeholder) . '</em>') : h($placeholder);
    }
    return $multiline ? nl2br(h($trimmed)) : h($trimmed);
  }
  $tag = $multiline ? 'div' : 'span';
  $cls = $multiline ? 'cv-edit cv-edit-block' : 'cv-edit';
  $content = $trimmed === '' ? '' : ($multiline ? nl2br(h($trimmed)) : h($trimmed));
  $phAttr = h($placeholder);
  $mlAttr = $multiline ? '1' : '0';
  return '<' . $tag . ' class="' . $cls . '" contenteditable="true" spellcheck="false" data-cv-field="' . h($field) . '" data-cv-multiline="' . $mlAttr . '" data-placeholder="' . $phAttr . '">' . $content . '</' . $tag . '>';
}

function dm_render_cv_inner_html(array $w, bool $forWord = false): string {
  $cv = $w['cv'];
  $tuStr = dm_fmt_dmy($w['tu_ngay']);
  $denStr = dm_fmt_dmy($w['den_ngay']);
  $ngayVbStr = dm_fmt_long_date((string)$cv['ngay_van_ban']);

  $freqTongVal = trim((string)$cv['tan_so_tong']) !== '' ? trim((string)$cv['tan_so_tong']) : trim((string)$w['freq_tong_auto']);
  $f1Val = trim((string)$cv['nhom1_tan_so']) !== '' ? trim((string)$cv['nhom1_tan_so']) : trim((string)$w['g_freq_auto']['1']);
  $f2Val = trim((string)$cv['nhom2_tan_so']) !== '' ? trim((string)$cv['nhom2_tan_so']) : trim((string)$w['g_freq_auto']['2']);
  $f3Val = trim((string)$cv['nhom3_tan_so']) !== '' ? trim((string)$cv['nhom3_tan_so']) : trim((string)$w['g_freq_auto']['3']);

  $g1So = (int)$w['groups']['1']['nhan'];
  $g2So = (int)$w['groups']['2']['nhan'];
  $g3So = (int)$w['groups']['3']['nhan'];
  $gkSo = (int)$w['groups']['khac']['nhan'];

  $m1Val = trim((string)$cv['nhom1_mang_dai']);
  $m2Val = trim((string)$cv['nhom2_mang_dai']);
  $m3Val = trim((string)$cv['nhom3_mang_dai']);

  $nd1Val = trim((string)$cv['nhom1_noi_dung']);
  $nd2Val = trim((string)$cv['nhom2_noi_dung']);
  $nd3Val = trim((string)$cv['nhom3_noi_dung']);

  $ndBDefaultRaw = $w['total_b_nhan'] > 0
    ? ('Trong tuần tiếp nhận ' . dm_pad2($w['total_b_nhan']) . ' bức điện mật B, đã giải mã ' . dm_pad2($w['total_b_giai']) . ' bức.')
    : '';
  $ndBVal = trim((string)$cv['dien_mat_b_noi_dung']) !== '' ? trim((string)$cv['dien_mat_b_noi_dung']) : $ndBDefaultRaw;
  $ndQVal = trim((string)$cv['phoi_hop_q_noi_dung']);

  $dxFreqVal = trim((string)$cv['de_xuat_tan_so']) !== '' ? trim((string)$cv['de_xuat_tan_so']) : $freqTongVal;
  $dxThemVal = trim((string)$cv['de_xuat_them']);

  $dvGuiNgan = trim((string)$cv['don_vi_gui_ngan']) !== '' ? trim((string)$cv['don_vi_gui_ngan']) : 'Phòng Y';
  $dvNhanNgan = trim((string)$cv['don_vi_nhan_ngan']) !== '' ? trim((string)$cv['don_vi_nhan_ngan']) : 'Phòng X';
  $pctText = $w['total_a_nhan'] > 0 ? ($w['pct_a'] . '%') : '100%';

  $khacLine = $gkSo > 0
    ? '<p style="margin:3px 0 3px 28px;text-indent:0">- Nhóm khác / chưa phân nhóm: <strong>' . dm_pad2($gkSo) . '</strong> bức điện A 3 chữ số;</p>'
    : '';

  $eCoQuan = dm_cv_editable('co_quan', (string)$cv['co_quan'], 'CỤC K', $forWord);
  $eDonViGui = dm_cv_editable('don_vi_gui', (string)$cv['don_vi_gui'], 'PHÒNG Y', $forWord);
  $eSoCv = dm_cv_editable('so_cong_van', (string)$cv['so_cong_van'], '/PY-Đ3', $forWord);
  $eTrichYeu = dm_cv_editable('trich_yeu', (string)$cv['trich_yeu'], 'V/v trao đổi kết quả thực hiện yêu cầu', $forWord);
  $eDiaDanh = dm_cv_editable('dia_danh', (string)$cv['dia_danh'], 'Hà Nội', $forWord);
  $eKinhGui = dm_cv_editable('kinh_gui', (string)$cv['kinh_gui'], 'Đồng chí Trưởng phòng X.', $forWord);
  $eFreqTong = dm_cv_editable('tan_so_tong', $freqTongVal, '...', $forWord);
  $eF1 = dm_cv_editable('nhom1_tan_so', $f1Val, '...', $forWord);
  $eF2 = dm_cv_editable('nhom2_tan_so', $f2Val, '...', $forWord);
  $eF3 = dm_cv_editable('nhom3_tan_so', $f3Val, '...', $forWord);
  $eM1 = dm_cv_editable('nhom1_mang_dai', $m1Val, '....', $forWord);
  $eM2 = dm_cv_editable('nhom2_mang_dai', $m2Val, '....', $forWord);
  $eM3 = dm_cv_editable('nhom3_mang_dai', $m3Val, '....', $forWord);
  $eNd1 = dm_cv_editable('nhom1_noi_dung', $nd1Val, '(Nội dung để điền)', $forWord, true);
  $eNd2 = dm_cv_editable('nhom2_noi_dung', $nd2Val, '(Nội dung để điền)', $forWord, true);
  $eNd3 = dm_cv_editable('nhom3_noi_dung', $nd3Val, '(Nội dung để điền)', $forWord, true);
  $eNdB = dm_cv_editable('dien_mat_b_noi_dung', $ndBVal, '(Nội dung để điền)', $forWord, true);
  $eNdQ = dm_cv_editable('phoi_hop_q_noi_dung', $ndQVal, '(Nội dung để điền)', $forWord, true);
  $eDxFreq = dm_cv_editable('de_xuat_tan_so', $dxFreqVal, '...', $forWord);
  $eDxThem = dm_cv_editable('de_xuat_them', $dxThemVal, '(Đề xuất thêm...)', $forWord, true);
  $eChucVuKy = dm_cv_editable('chuc_vu_ky', (string)$cv['chuc_vu_ky'], 'TRƯỞNG PHÒNG', $forWord);
  $eNoiNhan = dm_cv_editable('noi_nhan_noi_dung', (string)$cv['noi_nhan_noi_dung'], '- Như trên;\n- Lưu: VT.', $forWord, true);
  $eNguoiKy = dm_cv_editable('nguoi_ky_ten', (string)$cv['nguoi_ky_ten'], '(Họ tên, cấp bậc người ký)', $forWord, true);

  $m1Mirror = $forWord ? h($m1Val !== '' ? $m1Val : '....') : ('<span data-cv-mirror="nhom1_mang_dai">' . h($m1Val !== '' ? $m1Val : '....') . '</span>');
  $m2Mirror = $forWord ? h($m2Val !== '' ? $m2Val : '....') : ('<span data-cv-mirror="nhom2_mang_dai">' . h($m2Val !== '' ? $m2Val : '....') . '</span>');
  $m3Mirror = $forWord ? h($m3Val !== '' ? $m3Val : '....') : ('<span data-cv-mirror="nhom3_mang_dai">' . h($m3Val !== '' ? $m3Val : '....') . '</span>');

  if ($forWord) {
    $head = '
      <table style="width:100%;border-collapse:collapse;border:none;margin-bottom:14pt">
        <tr>
          <td style="width:43%;text-align:center;vertical-align:top;border:none;padding:0">
            <div style="font-size:13pt">' . $eCoQuan . '</div>
            <div style="font-size:13pt;font-weight:bold;text-decoration:underline">' . $eDonViGui . '</div>
            <div style="font-size:13pt;margin-top:8pt">Số: ' . $eSoCv . '</div>
            <div style="font-size:12pt;margin-top:4pt">' . $eTrichYeu . '</div>
          </td>
          <td style="width:57%;text-align:center;vertical-align:top;border:none;padding:0">
            <div style="font-size:13pt;font-weight:bold">CỘNG HÒA XÃ HỘI CHỦ NGHĨA VIỆT NAM</div>
            <div style="font-size:13.5pt;font-weight:bold;text-decoration:underline">Độc lập - Tự do - Hạnh phúc</div>
            <div style="font-size:13pt;font-style:italic;margin-top:10pt">' . $eDiaDanh . ', ' . h($ngayVbStr) . '</div>
          </td>
        </tr>
      </table>';
    $foot = '
      <table style="width:100%;border-collapse:collapse;border:none;margin-top:24pt">
        <tr>
          <td style="width:50%;vertical-align:top;border:none;padding:0">
            <div style="font-style:italic;font-weight:bold">Nơi nhận:</div>
            <div style="font-size:11pt;margin-top:4pt;font-weight:normal">' . $eNoiNhan . '</div>
          </td>
          <td style="width:50%;vertical-align:top;border:none;padding:0;text-align:center">
            <div style="font-weight:bold">' . $eChucVuKy . '</div>
            <div style="margin-top:42pt;font-weight:bold">' . $eNguoiKy . '</div>
          </td>
        </tr>
      </table>';
  } else {
    $head = '
      <div class="doc-head">
        <div class="doc-left">
          <p>' . $eCoQuan . '</p>
          <p style="text-decoration:underline"><strong>' . $eDonViGui . '</strong></p>
          <p style="margin-top:8px">Số: ' . $eSoCv . '</p>
          <p class="doc-vv">' . $eTrichYeu . '</p>
        </div>
        <div class="doc-right">
          <p><strong>CỘNG HÒA XÃ HỘI CHỦ NGHĨA VIỆT NAM</strong></p>
          <p style="text-decoration:underline"><strong>Độc lập - Tự do - Hạnh phúc</strong></p>
          <p class="doc-date">' . $eDiaDanh . ', ' . h($ngayVbStr) . '</p>
        </div>
      </div>';
    $foot = '
      <div class="doc-foot">
        <div class="doc-foot-left">
          <div>Nơi nhận:</div>
          <div style="font-style:normal;font-weight:normal;font-size:13px;margin-top:4px">' . $eNoiNhan . '</div>
        </div>
        <div class="doc-foot-right">
          <div>' . $eChucVuKy . '</div>
          <div style="margin-top:38px;font-weight:bold;text-align:center">' . $eNguoiKy . '</div>
        </div>
      </div>';
  }

  return $head . '
    <p style="text-align:center;margin:14px 0 16px;text-indent:0">Kính gửi: ' . $eKinhGui . '</p>
    <div class="doc-body">
      <p style="margin:6px 0;text-align:justify;text-indent:28px">Thực hiện chương trình phối hợp công tác giữa hai đơn vị, ' . h($dvGuiNgan) . ' trao đổi kết quả thực hiện yêu cầu trong tuần (từ ngày <strong>' . h($tuStr) . '</strong> đến ngày <strong>' . h($denStr) . '</strong>), cụ thể như sau:</p>
      <p style="margin:8px 0 4px 20px;text-indent:0"><strong>I. Điện mật A</strong></p>
      <p style="margin:6px 0 4px 20px;text-indent:0"><strong>1. Số lượng điện mật</strong></p>
      <p style="margin:4px 0;text-align:justify;text-indent:28px">Trong tuần, ' . h($dvGuiNgan) . ' tiếp nhận <strong>' . dm_pad2_or_dots($w['total_a_nhan']) . '</strong> bức điện mật A 3 chữ số trên các tần số <strong>' . $eFreqTong . '</strong> KHz. Căn cứ đặc điểm điện mật, ' . h($dvGuiNgan) . ' phân loại các bức điện thành các nhóm sau:</p>
      <p style="margin:3px 0 3px 28px;text-indent:0">- Nhóm 1 (tần số ' . $eF1 . ' KHz): <strong>' . dm_pad2($g1So) . '</strong> bức điện A 3 chữ số;</p>
      <p style="margin:3px 0 3px 28px;text-indent:0">- Nhóm 2 (tần số ' . $eF2 . ' KHz): <strong>' . dm_pad2($g2So) . '</strong> bức điện A 3 chữ số;</p>
      <p style="margin:3px 0 3px 28px;text-indent:0">- Nhóm 3 (tần số ' . $eF3 . ' KHz): <strong>' . dm_pad2($g3So) . '</strong> bức điện A 3 chữ số.</p>
      ' . $khacLine . '
      <p style="margin:8px 0 4px 20px;text-indent:0"><strong>2. Kết quả nghiên cứu</strong></p>
      <p style="margin:4px 0 4px 20px;text-indent:0"><strong>2.1. Xác định mạng đài</strong></p>
      <p style="margin:4px 0;text-align:justify;text-indent:28px">Qua công tác nghiên cứu thám mã điện mật, với các bức điện thuộc Nhóm 1, Nhóm 2 và Nhóm 3, ' . h($dvGuiNgan) . ' đã thám mã <strong>' . h($pctText) . '</strong> nội dung các bức điện mật, theo đó xác định được:</p>
      <p style="margin:3px 0 3px 28px;text-indent:0">- Các bức điện Nhóm 1 thuộc mạng đài <strong>' . $eM1 . '</strong></p>
      <p style="margin:3px 0 3px 28px;text-indent:0">- Các bức điện Nhóm 2 thuộc mạng đài <strong>' . $eM2 . '</strong></p>
      <p style="margin:3px 0 3px 28px;text-indent:0">- Các bức điện Nhóm 3 thuộc mạng đài <strong>' . $eM3 . '</strong></p>
      <p style="margin:8px 0 4px 20px;text-indent:0"><strong>2.2. Kết quả nghiên cứu, thám mã</strong></p>
      <p style="margin:4px 0 2px 28px;text-indent:0"><strong>- Nội dung các bức điện Nhóm 1 của ' . $m1Mirror . ':</strong></p>
      <div style="margin:2px 0 6px 38px;text-indent:0">' . $eNd1 . '</div>
      <p style="margin:4px 0 2px 28px;text-indent:0"><strong>- Nội dung các bức điện Nhóm 2 của ' . $m2Mirror . ':</strong></p>
      <div style="margin:2px 0 6px 38px;text-indent:0">' . $eNd2 . '</div>
      <p style="margin:4px 0 2px 28px;text-indent:0"><strong>- Nội dung các bức điện Nhóm 3 của ' . $m3Mirror . ':</strong></p>
      <div style="margin:2px 0 6px 38px;text-indent:0">' . $eNd3 . '</div>
      <p style="margin:10px 0 4px 20px;text-indent:0"><strong>II. Các loại điện mật khác</strong></p>
      <p style="margin:4px 0 2px 20px;text-indent:0"><strong>1. Điện mật B</strong></p>
      <div style="margin:2px 0 6px 28px;text-indent:0">' . $eNdB . '</div>
      <p style="margin:4px 0 2px 20px;text-indent:0"><strong>2. Công tác phối hợp với đơn vị Q</strong></p>
      <div style="margin:2px 0 6px 28px;text-indent:0">' . $eNdQ . '</div>
      <p style="margin:10px 0 4px 20px;text-indent:0"><strong>III. Nhận xét, đề xuất</strong></p>
      <p style="margin:4px 0;text-align:justify;text-indent:28px">- Để nâng cao hiệu quả công tác nghiên cứu thám mã, ' . h($dvGuiNgan) . ' đề nghị ' . h($dvNhanNgan) . ' tiếp tục tập trung thu điện mật A 3 chữ số trên các tần số <strong>' . $eDxFreq . '</strong> KHz và điện mật A 6 chữ số, phục vụ công tác nắm tình hình địa bàn từ xa.</p>
      ' . (($forWord && $dxThemVal === '') ? '' : ('<div style="margin:4px 0 4px 28px;text-indent:0">- ' . $eDxThem . '</div>')) . '
      <p style="margin:8px 0 4px 28px;text-indent:0">' . h($dvGuiNgan) . ' trao đổi để ' . h($dvNhanNgan) . ' phối hợp công tác./.</p>
    </div>' . $foot;
}

$currentUser = auth_current_username();

// ---- Tự tạo / nâng cấp bảng `dien_mat_file` (số file nhận, giải mã theo ngày — giữ tương thích báo cáo ngày) ----
$existed = $conn->query("SHOW TABLES LIKE 'dien_mat_file'");
if ($existed && $existed->num_rows === 0) {
  $conn->query("CREATE TABLE dien_mat_file (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      ten VARCHAR(100) NOT NULL,
      ngay DATE NOT NULL,
      so_nhan INT UNSIGNED NOT NULL DEFAULT 0,
      so_giai_ma INT UNSIGNED NOT NULL DEFAULT 0,
      created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY idx_ngay (ngay)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
  $conn->query("INSERT INTO dien_mat_file (ten, ngay, so_nhan, so_giai_ma) VALUES
      ('Điện mật A', CURDATE(), 120, 95), ('Điện mật B', CURDATE(), 80, 40),
      ('Điện mật C', CURDATE(), 150, 150), ('Điện mật D', CURDATE(), 60, 15)");
} else {
  $c = $conn->query("SHOW COLUMNS FROM dien_mat_file LIKE 'ngay'");
  if ($c && $c->num_rows === 0) {
    $conn->query("ALTER TABLE dien_mat_file ADD COLUMN ngay DATE NULL AFTER ten");
    $conn->query("UPDATE dien_mat_file SET ngay = DATE(created_at) WHERE ngay IS NULL");
    $conn->query("ALTER TABLE dien_mat_file MODIFY ngay DATE NOT NULL");
    $conn->query("ALTER TABLE dien_mat_file ADD KEY idx_ngay (ngay)");
  }
}
foreach (['nhom' => "VARCHAR(50) NULL AFTER ten", 'tan_so' => "VARCHAR(200) NULL AFTER nhom"] as $col => $def) {
  $chk = $conn->query("SHOW COLUMNS FROM dien_mat_file LIKE '{$col}'");
  if ($chk && $chk->num_rows === 0) {
    $conn->query("ALTER TABLE dien_mat_file ADD COLUMN {$col} {$def}");
  }
}

// ---- Tự tạo bảng `dien_mat_cv_tuan` (lưu nội dung công văn trao đổi kết quả theo tuần) ----
$conn->query("CREATE TABLE IF NOT EXISTS dien_mat_cv_tuan (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    tu_ngay DATE NOT NULL,
    den_ngay DATE NOT NULL,
    co_quan VARCHAR(150) NOT NULL DEFAULT 'CỤC K',
    don_vi_gui VARCHAR(150) NOT NULL DEFAULT 'PHÒNG Y',
    don_vi_gui_ngan VARCHAR(100) NOT NULL DEFAULT 'Phòng Y',
    so_cong_van VARCHAR(100) NOT NULL DEFAULT '/PY-Đ3',
    trich_yeu VARCHAR(500) NOT NULL DEFAULT 'V/v trao đổi kết quả thực hiện yêu cầu',
    dia_danh VARCHAR(100) NOT NULL DEFAULT 'Hà Nội',
    ngay_van_ban DATE NULL,
    kinh_gui VARCHAR(255) NOT NULL DEFAULT 'Đồng chí Trưởng phòng X.',
    don_vi_nhan_ngan VARCHAR(100) NOT NULL DEFAULT 'Phòng X',
    tan_so_tong VARCHAR(300) NULL,
    nhom1_tan_so VARCHAR(200) NULL,
    nhom2_tan_so VARCHAR(200) NULL,
    nhom3_tan_so VARCHAR(200) NULL,
    nhom1_mang_dai VARCHAR(255) NULL,
    nhom2_mang_dai VARCHAR(255) NULL,
    nhom3_mang_dai VARCHAR(255) NULL,
    nhom1_noi_dung TEXT NULL,
    nhom2_noi_dung TEXT NULL,
    nhom3_noi_dung TEXT NULL,
    dien_mat_b_noi_dung TEXT NULL,
    phoi_hop_q_noi_dung TEXT NULL,
    de_xuat_tan_so VARCHAR(300) NULL,
    de_xuat_them TEXT NULL,
    chuc_vu_ky VARCHAR(150) NOT NULL DEFAULT 'TRƯỞNG PHÒNG',
    noi_nhan_noi_dung TEXT NULL,
    nguoi_ky_ten VARCHAR(255) NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_tuan (tu_ngay, den_ngay)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
foreach (['noi_nhan_noi_dung' => "TEXT NULL AFTER chuc_vu_ky", 'nguoi_ky_ten' => "VARCHAR(255) NULL AFTER noi_nhan_noi_dung"] as $col => $def) {
  $chk = $conn->query("SHOW COLUMNS FROM dien_mat_cv_tuan LIKE '{$col}'");
  if ($chk && $chk->num_rows === 0) {
    $conn->query("ALTER TABLE dien_mat_cv_tuan ADD COLUMN {$col} {$def}");
  }
}

// ---- Tự tạo bảng `dien_mat_yeu_cau` (phiếu yêu cầu phối hợp nghiên cứu, giải mã điện mật theo mẫu Word) ----
$conn->query("CREATE TABLE IF NOT EXISTS dien_mat_yeu_cau (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    co_quan VARCHAR(150) NOT NULL DEFAULT 'CỤC K',
    don_vi_gui VARCHAR(255) NOT NULL DEFAULT '',
    so_cong_van VARCHAR(100) NULL,
    trich_yeu VARCHAR(500) NOT NULL DEFAULT 'V/v phối hợp nghiên cứu, giải mã điện mật',
    dia_danh VARCHAR(100) NOT NULL DEFAULT 'Hà Nội',
    ngay_van_ban DATE NULL,
    don_vi_nhan VARCHAR(255) NULL,
    tu_ngay DATE NULL,
    den_ngay DATE NULL,
    ll_a_ten VARCHAR(150) NOT NULL DEFAULT 'Lực lượng A',
    ll_a_so INT UNSIGNED NOT NULL DEFAULT 0,
    ll_a_nhom VARCHAR(100) NULL DEFAULT 'nhóm 3 số',
    dt_b_ten VARCHAR(150) NOT NULL DEFAULT 'Đối tượng B',
    chi_tiet_1b LONGTEXT NULL,
    so_1b INT UNSIGNED NOT NULL DEFAULT 0,
    so_1a INT UNSIGNED NOT NULL DEFAULT 0,
    nhom_1a VARCHAR(100) NULL,
    tong_ban_dien INT UNSIGNED NOT NULL DEFAULT 0,
    so_da_giai_ma INT UNSIGNED NOT NULL DEFAULT 0,
    trang_thai VARCHAR(30) NOT NULL DEFAULT 'dang_xu_ly',
    nguoi_thuc_hien VARCHAR(100) NULL,
    ghi_chu_phoi_hop VARCHAR(500) NULL,
    chu_ky_trao_doi VARCHAR(100) NULL DEFAULT 'hàng tuần',
    chuc_vu_ky VARCHAR(150) NULL DEFAULT 'TRƯỞNG PHÒNG',
    ghi_chu TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_tu_ngay (tu_ngay),
    KEY idx_den_ngay (den_ngay),
    KEY idx_ngay_vb (ngay_van_ban)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$meta = [
  'dang_xu_ly' => ['Đang xử lý', '#2457c5'],
  'tam_dung'   => ['Tạm dừng', '#d19a00'],
  'dung'       => ['Dừng', '#e5484d'],
  'hoan_thanh' => ['Đã hoàn thành', '#0f9d6b'],
];

// ---- Xuất file Word (.doc) công văn trao đổi tuần ----
if (isset($_GET['export_cv_doc']) && $_GET['export_cv_doc'] === '1') {
  [$defMon, $defSun] = dm_default_week();
  $tuTuanExp = ymd($_GET['tu_tuan'] ?? '') ?: $defMon;
  $denTuanExp = ymd($_GET['den_tuan'] ?? '') ?: $defSun;
  if ($tuTuanExp > $denTuanExp) [$tuTuanExp, $denTuanExp] = [$denTuanExp, $tuTuanExp];
  $wExp = dm_build_weekly_cv($conn, $tuTuanExp, $denTuanExp);
  $fileName = 'Cong_van_trao_doi_' . str_replace('-', '', $tuTuanExp) . '_' . str_replace('-', '', $denTuanExp) . '.doc';
  header('Content-Type: application/msword; charset=utf-8');
  header('Content-Disposition: attachment; filename="' . $fileName . '"');
  header('Cache-Control: no-store, no-cache, must-revalidate');
  echo "\xEF\xBB\xBF";
  echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word" xmlns="http://www.w3.org/TR/REC-html40"><head><meta charset="utf-8"><title>Công văn trao đổi tuần</title>';
  echo '<style>@page { size: A4; margin: 2cm 1.8cm 2cm 2.5cm; } body { font-family: "Times New Roman", Times, serif; font-size: 13pt; line-height: 1.45; color: #000; } p { margin: 4pt 0; }</style>';
  echo '</head><body>';
  echo dm_render_cv_inner_html($wExp, true);
  echo '</body></html>';
  $conn->close();
  exit;
}

// ---- Thêm / sửa / xóa ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $act = $_POST['action'] ?? '';
  if ($act === 'delete') {
    $id = intval($_POST['row_id'] ?? 0);
    $s = $conn->prepare("DELETE FROM dien_mat_file WHERE id = ?");
    $s->bind_param('i', $id);
    $s->execute();
  } elseif ($act === 'save') {
    $id     = intval($_POST['row_id'] ?? 0);
    $ten    = trim((string)($_POST['ten'] ?? ''));
    $nhom   = dm_null_str($_POST['nhom'] ?? '', 50);
    $tan_so = dm_null_str($_POST['tan_so'] ?? '', 200);
    $ngay   = ymd($_POST['ngay'] ?? '') ?: date('Y-m-d');
    $nhan   = max(0, intval($_POST['so_nhan'] ?? 0));
    $giai   = max(0, intval($_POST['so_giai_ma'] ?? 0));
    if ($ten !== '') {
      if ($id) {
        $s = $conn->prepare("UPDATE dien_mat_file SET ten=?, nhom=?, tan_so=?, ngay=?, so_nhan=?, so_giai_ma=? WHERE id=?");
        $s->bind_param('ssssiii', $ten, $nhom, $tan_so, $ngay, $nhan, $giai, $id);
      } else {
        $s = $conn->prepare("INSERT INTO dien_mat_file (ten, nhom, tan_so, ngay, so_nhan, so_giai_ma) VALUES (?,?,?,?,?,?)");
        $s->bind_param('ssssii', $ten, $nhom, $tan_so, $ngay, $nhan, $giai);
      }
      $s->execute();
    }
  } elseif ($act === 'save_cv_tuan') {
    [$defMon, $defSun] = dm_default_week();
    $tu_tuan = ymd($_POST['tu_ngay'] ?? '') ?: $defMon;
    $den_tuan = ymd($_POST['den_ngay'] ?? '') ?: $defSun;
    if ($tu_tuan > $den_tuan) [$tu_tuan, $den_tuan] = [$den_tuan, $tu_tuan];

    $co_quan = dm_null_str($_POST['co_quan'] ?? '', 150) ?? 'CỤC K';
    $don_vi_gui = dm_null_str($_POST['don_vi_gui'] ?? '', 150) ?? 'PHÒNG Y';
    $don_vi_gui_ngan = dm_null_str($_POST['don_vi_gui_ngan'] ?? '', 100) ?? 'Phòng Y';
    $so_cong_van = dm_null_str($_POST['so_cong_van'] ?? '', 100) ?? '/PY-Đ3';
    $trich_yeu = dm_null_str($_POST['trich_yeu'] ?? '', 500) ?? 'V/v trao đổi kết quả thực hiện yêu cầu';
    $dia_danh = dm_null_str($_POST['dia_danh'] ?? '', 100) ?? 'Hà Nội';
    $ngay_van_ban = dm_null_date($_POST['ngay_van_ban'] ?? '');
    $kinh_gui = dm_null_str($_POST['kinh_gui'] ?? '', 255) ?? 'Đồng chí Trưởng phòng X.';
    $don_vi_nhan_ngan = dm_null_str($_POST['don_vi_nhan_ngan'] ?? '', 100) ?? 'Phòng X';
    $tan_so_tong = dm_null_str($_POST['tan_so_tong'] ?? '', 300);
    $nhom1_tan_so = dm_null_str($_POST['nhom1_tan_so'] ?? '', 200);
    $nhom2_tan_so = dm_null_str($_POST['nhom2_tan_so'] ?? '', 200);
    $nhom3_tan_so = dm_null_str($_POST['nhom3_tan_so'] ?? '', 200);
    $nhom1_mang_dai = dm_null_str($_POST['nhom1_mang_dai'] ?? '', 255);
    $nhom2_mang_dai = dm_null_str($_POST['nhom2_mang_dai'] ?? '', 255);
    $nhom3_mang_dai = dm_null_str($_POST['nhom3_mang_dai'] ?? '', 255);
    $nhom1_noi_dung = dm_null_str($_POST['nhom1_noi_dung'] ?? '');
    $nhom2_noi_dung = dm_null_str($_POST['nhom2_noi_dung'] ?? '');
    $nhom3_noi_dung = dm_null_str($_POST['nhom3_noi_dung'] ?? '');
    $dien_mat_b_noi_dung = dm_null_str($_POST['dien_mat_b_noi_dung'] ?? '');
    $phoi_hop_q_noi_dung = dm_null_str($_POST['phoi_hop_q_noi_dung'] ?? '');
    $de_xuat_tan_so = dm_null_str($_POST['de_xuat_tan_so'] ?? '', 300);
    $de_xuat_them = dm_null_str($_POST['de_xuat_them'] ?? '');
    $chuc_vu_ky = dm_null_str($_POST['chuc_vu_ky'] ?? '', 150) ?? 'TRƯỞNG PHÒNG';
    $noi_nhan_noi_dung = dm_null_str($_POST['noi_nhan_noi_dung'] ?? '');
    $nguoi_ky_ten = dm_null_str($_POST['nguoi_ky_ten'] ?? '', 255);

    $s = $conn->prepare("INSERT INTO dien_mat_cv_tuan (
        tu_ngay, den_ngay, co_quan, don_vi_gui, don_vi_gui_ngan, so_cong_van, trich_yeu,
        dia_danh, ngay_van_ban, kinh_gui, don_vi_nhan_ngan, tan_so_tong,
        nhom1_tan_so, nhom2_tan_so, nhom3_tan_so,
        nhom1_mang_dai, nhom2_mang_dai, nhom3_mang_dai,
        nhom1_noi_dung, nhom2_noi_dung, nhom3_noi_dung,
        dien_mat_b_noi_dung, phoi_hop_q_noi_dung, de_xuat_tan_so, de_xuat_them, chuc_vu_ky,
        noi_nhan_noi_dung, nguoi_ky_ten
      ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
      ON DUPLICATE KEY UPDATE
        co_quan=VALUES(co_quan), don_vi_gui=VALUES(don_vi_gui), don_vi_gui_ngan=VALUES(don_vi_gui_ngan),
        so_cong_van=VALUES(so_cong_van), trich_yeu=VALUES(trich_yeu), dia_danh=VALUES(dia_danh),
        ngay_van_ban=VALUES(ngay_van_ban), kinh_gui=VALUES(kinh_gui), don_vi_nhan_ngan=VALUES(don_vi_nhan_ngan),
        tan_so_tong=VALUES(tan_so_tong),
        nhom1_tan_so=VALUES(nhom1_tan_so), nhom2_tan_so=VALUES(nhom2_tan_so), nhom3_tan_so=VALUES(nhom3_tan_so),
        nhom1_mang_dai=VALUES(nhom1_mang_dai), nhom2_mang_dai=VALUES(nhom2_mang_dai), nhom3_mang_dai=VALUES(nhom3_mang_dai),
        nhom1_noi_dung=VALUES(nhom1_noi_dung), nhom2_noi_dung=VALUES(nhom2_noi_dung), nhom3_noi_dung=VALUES(nhom3_noi_dung),
        dien_mat_b_noi_dung=VALUES(dien_mat_b_noi_dung), phoi_hop_q_noi_dung=VALUES(phoi_hop_q_noi_dung),
        de_xuat_tan_so=VALUES(de_xuat_tan_so), de_xuat_them=VALUES(de_xuat_them), chuc_vu_ky=VALUES(chuc_vu_ky),
        noi_nhan_noi_dung=VALUES(noi_nhan_noi_dung), nguoi_ky_ten=VALUES(nguoi_ky_ten)");
    $s->bind_param(
      'ssssssssssssssssssssssssssss',
      $tu_tuan, $den_tuan, $co_quan, $don_vi_gui, $don_vi_gui_ngan, $so_cong_van, $trich_yeu,
      $dia_danh, $ngay_van_ban, $kinh_gui, $don_vi_nhan_ngan, $tan_so_tong,
      $nhom1_tan_so, $nhom2_tan_so, $nhom3_tan_so,
      $nhom1_mang_dai, $nhom2_mang_dai, $nhom3_mang_dai,
      $nhom1_noi_dung, $nhom2_noi_dung, $nhom3_noi_dung,
      $dien_mat_b_noi_dung, $phoi_hop_q_noi_dung, $de_xuat_tan_so, $de_xuat_them, $chuc_vu_ky,
      $noi_nhan_noi_dung, $nguoi_ky_ten
    );
    $s->execute();
    header('Location: dien_mat.php?tu_tuan=' . rawurlencode($tu_tuan) . '&den_tuan=' . rawurlencode($den_tuan) . '#cong-van-tuan');
    exit;
  } elseif ($act === 'delete_request') {
    $id = intval($_POST['req_id'] ?? 0);
    $s = $conn->prepare("DELETE FROM dien_mat_yeu_cau WHERE id = ?");
    $s->bind_param('i', $id);
    $s->execute();
  } elseif ($act === 'save_request') {
    $id = intval($_POST['req_id'] ?? 0);
    $co_quan = dm_null_str($_POST['co_quan'] ?? '', 150) ?? 'CỤC K';
    $don_vi_gui = dm_null_str($_POST['don_vi_gui'] ?? '', 255) ?? '';
    $so_cong_van = dm_null_str($_POST['so_cong_van'] ?? '', 100);
    $trich_yeu = dm_null_str($_POST['trich_yeu'] ?? '', 500) ?? 'V/v phối hợp nghiên cứu, giải mã điện mật';
    $dia_danh = dm_null_str($_POST['dia_danh'] ?? '', 100) ?? 'Hà Nội';
    $ngay_van_ban = dm_null_date($_POST['ngay_van_ban'] ?? '');
    $don_vi_nhan = dm_null_str($_POST['don_vi_nhan'] ?? '', 255);
    $tu_ngay = dm_null_date($_POST['tu_ngay'] ?? '');
    $den_ngay = dm_null_date($_POST['den_ngay'] ?? '');
    if ($tu_ngay !== null && $den_ngay !== null && $tu_ngay > $den_ngay) {
      [$tu_ngay, $den_ngay] = [$den_ngay, $tu_ngay];
    }

    $ll_a_ten = dm_null_str($_POST['ll_a_ten'] ?? '', 150) ?? 'Lực lượng A';
    $ll_a_so = max(0, intval($_POST['ll_a_so'] ?? 0));
    $ll_a_nhom = dm_null_str($_POST['ll_a_nhom'] ?? '', 100);

    $dt_b_ten = dm_null_str($_POST['dt_b_ten'] ?? '', 150) ?? 'Đối tượng B';
    $items1b = dm_normalize_1b($_POST['chi_tiet_1b'] ?? []);
    $chi_tiet_1b = json_encode($items1b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $so_1b = 0;
    foreach ($items1b as $it) $so_1b += (int)$it['so'];
    $so_1a = max(0, intval($_POST['so_1a'] ?? 0));
    $nhom_1a = dm_null_str($_POST['nhom_1a'] ?? '', 100);

    $tong_ban_dien = $ll_a_so + $so_1b + $so_1a;
    $so_da_giai_ma = min($tong_ban_dien, max(0, intval($_POST['so_da_giai_ma'] ?? 0)));

    $raw_st = (string)($_POST['trang_thai'] ?? 'dang_xu_ly');
    $trang_thai = isset($meta[$raw_st]) ? $raw_st : 'dang_xu_ly';

    $nguoi_thuc_hien = trim((string)($_POST['nguoi_thuc_hien'] ?? ''));
    if ($nguoi_thuc_hien === '') $nguoi_thuc_hien = $currentUser;
    $nguoi_thuc_hien = mb_substr($nguoi_thuc_hien, 0, 100);

    $ghi_chu_phoi_hop = dm_null_str($_POST['ghi_chu_phoi_hop'] ?? '', 500);
    $chu_ky_trao_doi = dm_null_str($_POST['chu_ky_trao_doi'] ?? '', 100) ?? 'hàng tuần';
    $chuc_vu_ky = dm_null_str($_POST['chuc_vu_ky'] ?? '', 150) ?? 'TRƯỞNG PHÒNG';
    $ghi_chu = dm_null_str($_POST['ghi_chu'] ?? '');

    if ($id > 0) {
      $s = $conn->prepare("UPDATE dien_mat_yeu_cau SET
          co_quan=?, don_vi_gui=?, so_cong_van=?, trich_yeu=?, dia_danh=?, ngay_van_ban=?,
          don_vi_nhan=?, tu_ngay=?, den_ngay=?, ll_a_ten=?, ll_a_so=?, ll_a_nhom=?,
          dt_b_ten=?, chi_tiet_1b=?, so_1b=?, so_1a=?, nhom_1a=?, tong_ban_dien=?,
          so_da_giai_ma=?, trang_thai=?, nguoi_thuc_hien=?, ghi_chu_phoi_hop=?,
          chu_ky_trao_doi=?, chuc_vu_ky=?, ghi_chu=?
        WHERE id=?");
      $s->bind_param(
        'ssssssssssisssiisiissssssi',
        $co_quan, $don_vi_gui, $so_cong_van, $trich_yeu, $dia_danh, $ngay_van_ban,
        $don_vi_nhan, $tu_ngay, $den_ngay, $ll_a_ten, $ll_a_so, $ll_a_nhom,
        $dt_b_ten, $chi_tiet_1b, $so_1b, $so_1a, $nhom_1a, $tong_ban_dien,
        $so_da_giai_ma, $trang_thai, $nguoi_thuc_hien, $ghi_chu_phoi_hop,
        $chu_ky_trao_doi, $chuc_vu_ky, $ghi_chu, $id
      );
    } else {
      $s = $conn->prepare("INSERT INTO dien_mat_yeu_cau (
          co_quan, don_vi_gui, so_cong_van, trich_yeu, dia_danh, ngay_van_ban,
          don_vi_nhan, tu_ngay, den_ngay, ll_a_ten, ll_a_so, ll_a_nhom,
          dt_b_ten, chi_tiet_1b, so_1b, so_1a, nhom_1a, tong_ban_dien,
          so_da_giai_ma, trang_thai, nguoi_thuc_hien, ghi_chu_phoi_hop,
          chu_ky_trao_doi, chuc_vu_ky, ghi_chu
        ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
      $s->bind_param(
        'ssssssssssisssiisiissssss',
        $co_quan, $don_vi_gui, $so_cong_van, $trich_yeu, $dia_danh, $ngay_van_ban,
        $don_vi_nhan, $tu_ngay, $den_ngay, $ll_a_ten, $ll_a_so, $ll_a_nhom,
        $dt_b_ten, $chi_tiet_1b, $so_1b, $so_1a, $nhom_1a, $tong_ban_dien,
        $so_da_giai_ma, $trang_thai, $nguoi_thuc_hien, $ghi_chu_phoi_hop,
        $chu_ky_trao_doi, $chuc_vu_ky, $ghi_chu
      );
    }
    $s->execute();
  }
  header('Location: dien_mat.php' . ($_SERVER['QUERY_STRING'] !== '' ? '?' . $_SERVER['QUERY_STRING'] : ''));
  exit;
}

// ---- Bộ lọc theo ngày + tìm kiếm ----
$tu = ymd($_GET['tu'] ?? '');
$den = ymd($_GET['den'] ?? '');
if ($tu !== '' && $den !== '' && $tu > $den) {
  [$tu, $den] = [$den, $tu];
}
$q = trim((string)($_GET['q'] ?? ''));

// ---- Danh sách phiếu yêu cầu điện mật ----
$reqWhere = []; $reqTypes = ''; $reqParams = [];
$reqDateExpr = "COALESCE(ngay_van_ban, tu_ngay, DATE(created_at))";
if ($tu !== '') { $reqWhere[] = "$reqDateExpr >= ?"; $reqTypes .= 's'; $reqParams[] = $tu; }
if ($den !== '') { $reqWhere[] = "$reqDateExpr <= ?"; $reqTypes .= 's'; $reqParams[] = $den; }
if ($q !== '') {
  $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
  $reqWhere[] = "(co_quan LIKE ? OR don_vi_gui LIKE ? OR so_cong_van LIKE ? OR trich_yeu LIKE ? OR don_vi_nhan LIKE ? OR ll_a_ten LIKE ? OR dt_b_ten LIKE ? OR chi_tiet_1b LIKE ? OR nguoi_thuc_hien LIKE ? OR ghi_chu LIKE ?)";
  $reqTypes .= 'ssssssssss';
  array_push($reqParams, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like);
}
$reqSql = "SELECT * FROM dien_mat_yeu_cau" . ($reqWhere ? ' WHERE ' . implode(' AND ', $reqWhere) : '') . " ORDER BY created_at DESC, id DESC";
$rs = $conn->prepare($reqSql);
if ($reqParams) $rs->bind_param($reqTypes, ...$reqParams);
$rs->execute();
$requests = $rs->get_result()->fetch_all(MYSQLI_ASSOC);

$reqTotal = count($requests);
$reqSumBan = 0; $reqSumGiai = 0;
foreach ($requests as $rq) {
  $reqSumBan += (int)$rq['tong_ban_dien'];
  $reqSumGiai += (int)$rq['so_da_giai_ma'];
}

// ---- Dữ liệu thống kê số liệu theo ngày (`dien_mat_file`) ----
$where = []; $types = ''; $params = [];
if ($tu  !== '') { $where[] = 'ngay >= ?'; $types .= 's'; $params[] = $tu; }
if ($den !== '') { $where[] = 'ngay <= ?'; $types .= 's'; $params[] = $den; }
$s = $conn->prepare("SELECT * FROM dien_mat_file" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY ngay DESC, id DESC");
if ($params) $s->bind_param($types, ...$params);
$s->execute();
$rows = $s->get_result()->fetch_all(MYSQLI_ASSOC);

$names = [];
$rn = $conn->query("SELECT DISTINCT ten FROM dien_mat_file ORDER BY ten");
if ($rn) foreach ($rn->fetch_all(MYSQLI_ASSOC) as $x) $names[] = $x['ten'];

$agg = []; $N = $G = 0;
foreach ($rows as $r) {
  $k = $r['ten'];
  $agg[$k] = $agg[$k] ?? ['ten' => $k, 'so_nhan' => 0, 'so_giai_ma' => 0];
  $agg[$k]['so_nhan'] += $r['so_nhan']; $agg[$k]['so_giai_ma'] += $r['so_giai_ma'];
  $N += $r['so_nhan']; $G += $r['so_giai_ma'];
}
ksort($agg, SORT_NATURAL | SORT_FLAG_CASE);
$C   = max(0, $N - $G);
$pct = $N ? min(100, round($G / $N * 100)) : 0;
$maxN = 1;
foreach ($agg as $a) $maxN = max($maxN, $a['so_nhan'], $a['so_giai_ma']);
$grad = $N ? "#0f9d6b 0% {$pct}%, #e5484d {$pct}% 100%" : '#e5e7eb 0% 100%';

[$defMon, $defSun] = dm_default_week();
$tuTuan = ymd($_GET['tu_tuan'] ?? '') ?: $defMon;
$denTuan = ymd($_GET['den_tuan'] ?? '') ?: $defSun;
if ($tuTuan > $denTuan) [$tuTuan, $denTuan] = [$denTuan, $tuTuan];
$prevMon = date('Y-m-d', strtotime($defMon . ' -7 days'));
$prevSun = date('Y-m-d', strtotime($defSun . ' -7 days'));

$weeklyCv = dm_build_weekly_cv($conn, $tuTuan, $denTuan);
$weeklyCvHtml = dm_render_cv_inner_html($weeklyCv, false);
$mangDaiList = [];
$rmd = $conn->query("SELECT nhom1_mang_dai AS m FROM dien_mat_cv_tuan WHERE nhom1_mang_dai IS NOT NULL AND nhom1_mang_dai <> ''
  UNION SELECT nhom2_mang_dai FROM dien_mat_cv_tuan WHERE nhom2_mang_dai IS NOT NULL AND nhom2_mang_dai <> ''
  UNION SELECT nhom3_mang_dai FROM dien_mat_cv_tuan WHERE nhom3_mang_dai IS NOT NULL AND nhom3_mang_dai <> ''");
if ($rmd) {
  foreach ($rmd->fetch_all(MYSQLI_ASSOC) as $mx) $mangDaiList[] = $mx['m'];
}
$mangDaiList = dm_merge_unique_str($mangDaiList);
$exportCvUrl = 'dien_mat.php?export_cv_doc=1&tu_tuan=' . rawurlencode($tuTuan) . '&den_tuan=' . rawurlencode($denTuan);

$fmtDate = static fn($d) => ($d && strtotime((string)$d)) ? date('d/m/Y', strtotime((string)$d)) : '—';
$conn->close();
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Điện mật - Quản lý giải mã</title>
  <link rel="stylesheet" href="style.css?v=<?= @filemtime(__DIR__ . '/style.css') ?>">
  <style>
    .tabs { display: flex; gap: 8px; margin-bottom: 24px; padding: 5px; background: #eef0fb; border-radius: 12px; flex-wrap: wrap; justify-content: center; }
    .tab { padding: 9px 22px; border-radius: 9px; text-decoration: none; color: #55597a; font-weight: 500; font-size: 15px; transition: .2s; }
    .tab:hover { color: #4F29F0; }
    .tab.active { background: #fff; color: #4F29F0; box-shadow: 0 2px 6px rgba(40,40,100,.12); }

    .toolbar-btns { display: flex; justify-content: center; align-items: center; gap: 12px; margin-bottom: 18px; flex-wrap: wrap; }
    .toolbar-btns .tb-btn {
      display: inline-flex; align-items: center; justify-content: center;
      min-width: 175px; height: 42px; padding: 0 20px; margin: 0;
      border: none; border-radius: 8px; color: #fff; text-decoration: none; cursor: pointer;
      font-family: "Poppins", sans-serif; font-size: 14.5px; font-weight: 500; transition: .2s;
    }
    .tb-add { background-color: #4CAF50; }
    .tb-add:hover { background-color: #45a049; }
    .tb-daily { background-color: #2457c5; }
    .tb-daily:hover { background-color: #1c46a3; }
    .tb-jump { background-color: #4F29F0; }
    .tb-jump:hover { background-color: #3f1ed4; }

    html, body { max-width: 100%; overflow-x: hidden; }
    .container, .container-card { max-width: 100%; min-width: 0; }
    .dash { width: 100%; max-width: 100%; min-width: 0; text-align: left; display: grid; grid-template-columns: minmax(0, 1fr); gap: 18px; }
    .dash > * { min-width: 0; max-width: 100%; }
    .head-row { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; }
    .head-row h2 { font-size: 1.3rem; color: #1f2340; }
    .btn-add { padding: 10px 20px; background: #4CAF50; color: #fff; border: 0; border-radius: 8px; font: 500 15px 'Poppins', sans-serif; cursor: pointer; transition: .2s; }
    .btn-add:hover { background: #45a049; }
    .btn-sm { padding: 5px 10px; background: #217346; color: #fff; border: none; border-radius: 5px; cursor: pointer; font-size: 12.5px; font-family: inherit; }
    .btn-sm:hover { background: #1a5c38; }

    .kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 14px; }
    .kpi { background: #fff; border: 1px solid #e3e6f3; border-radius: 12px; padding: 14px 16px; border-left: 5px solid var(--c); box-shadow: 0 2px 8px rgba(40,40,100,.06); }
    .kpi b { display: block; font-size: 28px; line-height: 1.2; color: #1f2340; }
    .kpi span { font-size: 13px; color: #7b8196; }
    .grid2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 340px), 1fr)); gap: 18px; min-width: 0; max-width: 100%; }
    .grid2 > * { min-width: 0; max-width: 100%; }
    .card { min-width: 0; max-width: 100%; background: #fff; border: 1px solid #e3e6f3; border-radius: 12px; padding: 18px 20px; box-shadow: 0 2px 8px rgba(40,40,100,.06); }
    .card h3 { font-size: 16px; color: #1f2340; margin-bottom: 14px; }
    .none { color: #a3a8bc; font-style: italic; padding: 20px 0; text-align: center; }

    .sheet-box { width: 100%; max-width: 100%; min-width: 0; border: 1px solid #d5dae8; border-radius: 10px; background: #fff; overflow: hidden; text-align: left; box-shadow: 0 2px 8px rgba(40,40,100,.06); }
    .sheet-scroll { width: 100%; max-width: 100%; max-height: 500px; overflow-x: auto; overflow-y: auto; -webkit-overflow-scrolling: touch; }
    .req-table { width: max-content; min-width: 100%; border-collapse: collapse; font-size: 13.5px; color: #1f2340; }
    .req-table th, .req-table td { border-right: 1px solid #e1e5f0; border-bottom: 1px solid #e1e5f0; padding: 9px 11px; vertical-align: top; text-align: left; }
    .req-table th { position: sticky; top: 0; z-index: 2; background: #eef1f7; color: #1f2340; font-weight: 600; white-space: nowrap; border-bottom: 2px solid #cbd3e6; }
    .req-table tbody tr:nth-child(even) { background: #fafbfe; }
    .req-table tbody tr:hover { background: #f1f5ff; }
    .req-table td.num, .req-table th.num { text-align: center; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .req-table td.nowrap { white-space: nowrap; }
    .req-table td.col-wrap { min-width: 150px; max-width: 240px; word-break: break-word; line-height: 1.45; }
    .req-table td.col-wide { min-width: 230px; max-width: 340px; word-break: break-word; line-height: 1.5; }
    .sheet-foot { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; padding: 9px 14px; background: #f6f7fb; border-top: 1px solid #e1e5f0; font-size: 12.5px; color: #55597a; }
    .muted { color: #98a0b6; font-style: italic; }

    .badge { display: inline-block; padding: 3px 10px; border-radius: 99px; font-size: 12px; font-weight: 600; white-space: nowrap; }
    .st-dang_xu_ly { background: #e6f0ff; color: #2457c5; }
    .st-tam_dung   { background: #fff3d6; color: #9a6700; }
    .st-dung       { background: #ffe5e6; color: #c0262c; }
    .st-hoan_thanh { background: #dcf6ea; color: #0b7a53; }

    .tbl-acts { display: flex; flex-wrap: wrap; gap: 6px; min-width: 180px; }
    .b-view, .b-edit, .b-del { font: 600 12px 'Poppins', sans-serif; padding: 4px 10px; border-radius: 6px; border: 1px solid; background: #fff; cursor: pointer; transition: .2s; text-decoration: none; }
    .b-view { color: #0b69c7; border-color: #b7d7f7; } .b-view:hover { background: #0b69c7; color: #fff; }
    .b-edit { color: #4F29F0; border-color: #cfc6fb; } .b-edit:hover { background: #4F29F0; color: #fff; }
    .b-del { color: #e5484d; border-color: #f6c7c9; } .b-del:hover { background: #e5484d; color: #fff; }

    /* Modal mở rộng cho form phiếu yêu cầu điện mật */
    .modal-content.modal-lg { max-width: 820px; width: 94%; margin: 2.5% auto; }
    .form-section { grid-column: span 2; margin-top: 6px; padding: 12px 14px; border: 1px solid #e1e5f2; border-radius: 10px; background: #f9faff; display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
    .form-section-title { grid-column: span 2; font-size: 14px; font-weight: 600; color: #1f2340; display: flex; justify-content: space-between; align-items: center; gap: 8px; padding-bottom: 6px; border-bottom: 1px dashed #d7dcf0; }
    .form-section-title .sum-pill { background: #ece9ff; color: #4F29F0; font-size: 12.5px; font-weight: 600; padding: 2px 10px; border-radius: 99px; }
    .b1-rows { grid-column: span 2; display: grid; gap: 8px; }
    .b1-row { display: grid; grid-template-columns: minmax(120px,1.2fr) minmax(80px,.7fr) minmax(110px,1fr) minmax(120px,1fr) auto; gap: 8px; align-items: end; padding: 9px; border: 1px solid #e3e6f3; border-radius: 8px; background: #fff; }
    .b1-row label { display: block; font-size: 11.5px; color: #68708a; margin-bottom: 3px; }
    .b1-row input { width: 100%; min-width: 0; padding: 8px; font-size: 13px; }
    .b1-row .remove-type { background: #e5484d; color: #fff; border: 0; border-radius: 6px; padding: 8px 11px; cursor: pointer; font-weight: 600; }
    .live-total-box { grid-column: span 2; display: flex; flex-wrap: wrap; gap: 16px; align-items: center; justify-content: space-between; padding: 11px 14px; border-radius: 9px; background: #eef1ff; border: 1px solid #d2d8fb; font-size: 13.5px; color: #1f2340; }
    .live-total-box strong { color: #4F29F0; font-size: 15px; }

    /* Xem trước phiếu yêu cầu theo đúng bố cục file Word */
    .doc-preview { font-family: "Times New Roman", Times, serif; color: #111; line-height: 1.5; font-size: 15px; padding: 18px 24px; border: 1px solid #d5dae8; border-radius: 8px; background: #fff; }
    .doc-head { display: grid; grid-template-columns: 42% 58%; gap: 12px; text-align: center; margin-bottom: 18px; }
    .doc-head .doc-left p, .doc-head .doc-right p { margin: 2px 0; }
    .doc-head .doc-vv { margin-top: 8px; font-size: 13.5px; }
    .doc-head .doc-date { font-style: italic; margin-top: 10px; }
    .doc-body p { margin: 8px 0; text-align: justify; text-indent: 28px; }
    .doc-body .no-indent { text-indent: 0; }
    .doc-body .doc-sub { padding-left: 28px; margin: 4px 0; text-indent: 0; }
    .doc-body .doc-sub2 { padding-left: 58px; margin: 3px 0; text-indent: 0; }
    .doc-foot { display: grid; grid-template-columns: 50% 50%; margin-top: 26px; }
    .doc-foot-left { font-style: italic; font-weight: bold; }
    .doc-foot-right { text-align: center; font-weight: bold; }

    .donut-wrap { display: flex; align-items: center; gap: 26px; flex-wrap: wrap; justify-content: center; }
    .donut { width: 170px; height: 170px; border-radius: 50%; display: grid; place-items: center; animation: spin .9s ease-out; }
    .donut > div { width: 108px; height: 108px; border-radius: 50%; background: #fff; display: grid; place-content: center; text-align: center; }
    .donut b { font-size: 30px; color: #1f2340; line-height: 1; } .donut small { color: #7b8196; font-size: 12px; }
    .legend { display: grid; gap: 8px; font-size: 14px; }
    .legend i, .gc-legend i { display: inline-block; width: 11px; height: 11px; border-radius: 3px; margin-right: 8px; }
    .legend b { margin-left: 8px; color: #1f2340; }

    .gc { width: 100%; max-width: 100%; display: flex; gap: 14px; overflow-x: auto; padding-top: 8px; -webkit-overflow-scrolling: touch; }
    .gc-g { flex: 1; min-width: 78px; display: flex; flex-direction: column; }
    .gc-bars { height: 200px; display: flex; align-items: flex-end; justify-content: center; gap: 6px; border-bottom: 1px solid #e3e6f3; }
    .gc-b { height: 100%; width: 30px; display: flex; flex-direction: column; justify-content: flex-end; align-items: center; }
    .gc-b b { font-size: 12px; color: #1f2340; margin-bottom: 3px; }
    .bar { width: 100%; min-height: 3px; border-radius: 6px 6px 0 0; transform-origin: bottom; animation: growy .8s ease-out; }
    .gc-lbl { text-align: center; font-size: 13px; color: #55597a; margin-top: 6px; word-break: break-word; }
    .gc-legend { display: flex; gap: 18px; margin-top: 12px; font-size: 13px; color: #55597a; flex-wrap: wrap; }

    .dm-table { width: 100%; border-collapse: collapse; font-size: 14px; }
    .dm-table th { background: #f1f5f9; color: #55597a; font-size: 12.5px; text-transform: uppercase; letter-spacing: .03em; padding: 10px 12px; text-align: left; white-space: nowrap; }
    .dm-table td { padding: 10px 12px; border-bottom: 1px solid #eef0f7; vertical-align: middle; }
    .dm-table .num { text-align: center; }
    .t-act { display: flex; gap: 8px; white-space: nowrap; }
    .table-wrap { width: 100%; max-width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }

    .filter { width: 100%; max-width: 100%; min-width: 0; display: flex; gap: 10px; align-items: flex-end; flex-wrap: wrap; background: #fff; border: 1px solid #e3e6f3; border-radius: 12px; padding: 12px 16px; }
    .filter label { display: grid; gap: 4px; font-size: 13px; color: #55597a; }
    .filter input { padding: 8px 10px; border: 1px solid #ccc; border-radius: 6px; font-family: 'Poppins', sans-serif; }
    .btn-f { padding: 9px 18px; border-radius: 8px; border: 0; background: #4F29F0; color: #fff; font: 500 14px 'Poppins', sans-serif; cursor: pointer; text-decoration: none; }
    .btn-f.ghost { background: #eef0fb; color: #4F29F0; }
    .filter-info { font-size: 13px; color: #7b8196; align-self: center; }

    @keyframes growy { from { transform: scaleY(0); } }
    @keyframes spin { from { transform: rotate(-90deg); opacity: 0; } }
    @media (max-width: 720px) {
      .form-section { grid-template-columns: 1fr; }
      .form-section-title, .b1-rows, .live-total-box { grid-column: span 1; }
      .b1-row { grid-template-columns: 1fr 1fr; }
      .grid-form { grid-template-columns: 1fr; }
      .form-group.full-width, .add-task-btn.full-width { grid-column: span 1; }
      .doc-head, .doc-foot { grid-template-columns: 1fr; }
    }
    @media (max-width: 480px) { .grid2 { grid-template-columns: 1fr; } }
    .tb-cv { background-color: #0b69c7; }
    .tb-cv:hover { background-color: #0954a1; }
    .btn-word { padding: 9px 16px; border-radius: 8px; border: 0; background: #217346; color: #fff; font: 500 14px 'Poppins', sans-serif; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; }
    .btn-word:hover { background: #1a5c38; }
    .cv-week-bar { display: flex; gap: 10px; align-items: flex-end; flex-wrap: wrap; justify-content: space-between; margin-bottom: 12px; }
    .cv-week-form { display: flex; gap: 10px; align-items: flex-end; flex-wrap: wrap; }
    .cv-week-form label { display: grid; gap: 4px; font-size: 13px; color: #55597a; }
    .cv-week-form input { padding: 8px 10px; border: 1px solid #ccc; border-radius: 6px; font-family: 'Poppins', sans-serif; }
    .cv-daily-strip { display: grid; gap: 8px; padding: 12px 14px; border: 1px solid #dce4f7; border-radius: 10px; background: #f6f9ff; margin-bottom: 14px; }
    .cv-daily-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; font-size: 13.5px; color: #1f2340; }
    .cv-pill-row { display: flex; flex-wrap: wrap; gap: 8px; }
    .cv-day-pill { background: #fff; border: 1px solid #d5e0fa; border-radius: 8px; padding: 6px 10px; font-size: 12.5px; color: #36415c; }
    .cv-day-pill strong { color: #0b69c7; }
    .cv-edit { display: inline-block; min-width: 26px; padding: 0 3px; border-bottom: 1.5px dashed #6b8cff; border-radius: 3px; background: rgba(236, 242, 255, 0.55); cursor: text; transition: background .15s, border-color .15s; outline: none; }
    .cv-edit:hover { background: #e6eeff; border-bottom-color: #2457c5; }
    .cv-edit:focus { background: #fff9db; border-bottom: 1.5px solid #2457c5; box-shadow: 0 0 0 2px rgba(36, 87, 197, 0.14); }
    .cv-edit:empty::before { content: attr(data-placeholder); color: #7c859e; font-style: italic; font-weight: normal; }
    .cv-edit-block { display: block; width: 100%; min-height: 24px; padding: 3px 6px; border: 1px dashed #9ab0ff; border-radius: 4px; background: rgba(240, 245, 255, 0.55); white-space: pre-wrap; }
    .cv-edit-block:hover { border-color: #2457c5; background: #edf3ff; }
    .cv-edit-block:focus { border: 1px solid #2457c5; background: #fffdf0; }
    .cv-dirty-badge { display: none; font-size: 12px; color: #9a6700; background: #fff3d6; border: 1px solid #f0d78c; padding: 4px 10px; border-radius: 99px; font-weight: 500; }
    .cv-dirty-badge.show { display: inline-flex; align-items: center; }
    @media print {
      .cv-edit, .cv-edit-block { border: none !important; background: transparent !important; box-shadow: none !important; padding: 0 !important; }
      .cv-edit:empty::before { content: attr(data-placeholder); color: #111 !important; }
    }
    @media print {
      body * { visibility: hidden; }
      body:not(.printing-cv) #previewModal, body:not(.printing-cv) #previewModal .modal-content, body:not(.printing-cv) #docPreviewContent, body:not(.printing-cv) #docPreviewContent * { visibility: visible; }
      body:not(.printing-cv) #previewModal { position: absolute; left: 0; top: 0; width: 100%; background: #fff; }
      body:not(.printing-cv) #previewModal .modal-content { box-shadow: none; border: none; width: 100%; max-width: 100%; margin: 0; padding: 0; }
      body.printing-cv #cvPreviewInline, body.printing-cv #cvPreviewInline * { visibility: visible; }
      body.printing-cv #cvPreviewInline { position: absolute; left: 0; top: 0; width: 100%; border: none; box-shadow: none; padding: 10px 18px; background: #fff; }
      .no-print { display: none !important; }
      .doc-preview { border: none; padding: 10px 18px; }
    }
  </style>
</head>
<body>
  <div class="container">
    <div class="container-card">
      <?php require __DIR__ . '/sidebar.php'; ?>

      <div class="toolbar-btns">
        <button type="button" class="tb-btn tb-add" onclick="openReqAdd()">+ Thêm yêu cầu điện mật</button>
        <button type="button" class="tb-btn tb-daily" onclick="openAdd()">+ Thêm số liệu ngày</button>
        <a href="#cong-van-tuan" class="tb-btn tb-cv">Công văn trao đổi tuần</a>
        <a href="#thong-ke-dm" class="tb-btn tb-jump">Xem thống kê ĐM</a>
      </div>

      <div class="dash">
        <form method="GET" class="filter">
          <label>Tìm kiếm<input type="search" name="q" value="<?= h($q) ?>" placeholder="Số CV, đơn vị gửi/nhận, lực lượng, đối tượng..." style="min-width:250px"></label>
          <label>Từ ngày<input type="date" name="tu" value="<?= h($tu) ?>"></label>
          <label>Đến ngày<input type="date" name="den" value="<?= h($den) ?>"></label>
          <button type="submit" class="btn-f">Lọc</button>
          <a href="dien_mat.php" class="btn-f ghost">Bỏ lọc</a>
          <span class="filter-info"><?= ($tu || $den || $q !== '') ? 'Đang lọc' . ($q !== '' ? ' "' . h($q) . '"' : '') . (($tu || $den) ? ' · ' . ($tu ? date('d/m/Y', strtotime($tu)) : '...') . ' → ' . ($den ? date('d/m/Y', strtotime($den)) : '...') : '') : 'Đang xem toàn bộ thời gian' ?></span>
        </form>

        <!-- ===== PHẦN 1: DANH SÁCH PHIẾU YÊU CẦU ĐIỆN MẬT (MẪU WORD) ===== -->
        <section>
          <div class="head-row" style="margin-bottom:10px">
            <h2>Danh sách yêu cầu phối hợp nghiên cứu, giải mã điện mật</h2>
            <span style="font-size:13px;color:#55597a">Tổng cộng: <strong><?= $reqTotal ?></strong> phiếu · <strong><?= number_format($reqSumBan) ?></strong> bản điện · Đã giải mã: <strong><?= number_format($reqSumGiai) ?></strong></span>
          </div>
          <div class="sheet-box">
            <div class="sheet-scroll">
              <table class="req-table">
                <thead>
                  <tr>
                    <th>Số CV</th>
                    <th>Đơn vị gửi</th>
                    <th>Kính gửi</th>
                    <th>Thời gian (Từ → Đến)</th>
                    <th>Lực lượng QDC</th>
                    <th>Đối tượng TH (PSK &amp; MIL_39)</th>
                    <th class="num">Tổng bản điện</th>
                    <th class="num">Đã giải mã</th>
                    <th>Trạng thái</th>
                    <th>Người thực hiện</th>
                    <th>Ngày VB</th>
                    <th>Thao tác</th>
                  </tr>
                </thead>
                <tbody>
                  <?php if ($requests): ?>
                    <?php foreach ($requests as $rq):
                      $items1b = dm_decode_1b($rq['chi_tiet_1b'] ?? '');
                      $stKey = (isset($meta[$rq['trang_thai'] ?? ''])) ? $rq['trang_thai'] : 'dang_xu_ly';
                      $stLabel = $meta[$stKey][0];
                      $payload = $rq;
                      $payload['items_1b'] = $items1b;
                      $payloadJson = h(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG));
                    ?>
                      <tr>
                        <td class="nowrap"><strong><?= ($rq['so_cong_van'] ?? '') !== '' ? h($rq['so_cong_van']) : '<span class="muted">—</span>' ?></strong></td>
                        <td class="col-wrap">
                          <?php if (($rq['co_quan'] ?? '') !== ''): ?><div style="font-size:12px;color:#7b8196"><?= h($rq['co_quan']) ?></div><?php endif; ?>
                          <?= ($rq['don_vi_gui'] ?? '') !== '' ? h($rq['don_vi_gui']) : '<span class="muted">—</span>' ?>
                        </td>
                        <td class="col-wrap"><?= ($rq['don_vi_nhan'] ?? '') !== '' ? h($rq['don_vi_nhan']) : '<span class="muted">—</span>' ?></td>
                        <td class="nowrap"><?= h($fmtDate($rq['tu_ngay'] ?? '')) ?> → <?= h($fmtDate($rq['den_ngay'] ?? '')) ?></td>
                        <td class="col-wrap">
                          <strong><?= h($rq['ll_a_ten']) ?></strong>: <?= dm_pad2((int)$rq['ll_a_so']) ?> bản điện
                          <?php if (($rq['ll_a_nhom'] ?? '') !== ''): ?><div class="muted" style="font-size:12px">(<?= h($rq['ll_a_nhom']) ?>)</div><?php endif; ?>
                        </td>
                        <td class="col-wide">
                          <div><strong><?= h($rq['dt_b_ten']) ?></strong>: <?= dm_pad2((int)$rq['so_1b'] + (int)$rq['so_1a']) ?> bản điện</div>
                          <div style="font-size:12.5px;margin-top:3px">
                            • Tín hiệu <strong>1b</strong>: <?= dm_pad2((int)$rq['so_1b']) ?> bản
                            <?php foreach ($items1b as $it): ?>
                              <div style="padding-left:12px;color:#4a4f6c">
                                + <?= h($it['ten']) ?><?= ($it['ghi_chu'] ?? '') !== '' ? ' (' . h($it['ghi_chu']) . ')' : '' ?>: <strong><?= dm_pad2((int)$it['so']) ?></strong> bản<?= ($it['nhom'] ?? '') !== '' ? ' (' . h($it['nhom']) . ')' : '' ?>
                              </div>
                            <?php endforeach; ?>
                          </div>
                          <div style="font-size:12.5px;margin-top:2px">
                            • Tín hiệu <strong>1a</strong>: <?= dm_pad2((int)$rq['so_1a']) ?> bản<?= ($rq['nhom_1a'] ?? '') !== '' ? ' (' . h($rq['nhom_1a']) . ')' : '' ?>
                          </div>
                        </td>
                        <td class="num"><strong><?= (int)$rq['tong_ban_dien'] ?></strong></td>
                        <td class="num"><?= (int)$rq['so_da_giai_ma'] ?></td>
                        <td class="nowrap"><span class="badge st-<?= h($stKey) ?>"><?= h($stLabel) ?></span></td>
                        <td class="nowrap"><?= ($rq['nguoi_thuc_hien'] ?? '') !== '' ? h($rq['nguoi_thuc_hien']) : '<span class="muted">—</span>' ?></td>
                        <td class="nowrap"><?= h($fmtDate($rq['ngay_van_ban'] ?? '')) ?></td>
                        <td>
                          <div class="tbl-acts">
                            <button type="button" class="b-view" data-req="<?= $payloadJson ?>" onclick="openReqPreview(this)">Xem phiếu</button>
                            <button type="button" class="b-edit" data-req="<?= $payloadJson ?>" onclick="openReqEdit(this)">Sửa</button>
                            <form method="POST" onsubmit="return confirm('Xóa phiếu yêu cầu điện mật này?')" style="margin:0"><?= auth_csrf_field() ?>
                              <input type="hidden" name="action" value="delete_request">
                              <input type="hidden" name="req_id" value="<?= (int)$rq['id'] ?>">
                              <button type="submit" class="b-del">Xóa</button>
                            </form>
                          </div>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  <?php else: ?>
                    <tr><td colspan="12" class="none">Chưa có phiếu yêu cầu điện mật nào! Bấm <strong>+ Thêm yêu cầu điện mật</strong> để nhập theo mẫu phiếu Word.</td></tr>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
            <div class="sheet-foot">
              <span>Bấm <strong>Xem phiếu</strong> để xem trước &amp; in theo đúng mẫu phiếu yêu cầu file Word.</span>
              <strong>Tổng: <?= $reqTotal ?> phiếu yêu cầu</strong>
            </div>
          </div>
        </section>

        <!-- ===== PHẦN 2: CÔNG VĂN TRAO ĐỔI KẾT QUẢ THEO TUẦN (TỰ ĐỘNG CẬP NHẬT TỪ SỐ LIỆU NGÀY) ===== -->
        <section class="card" id="cong-van-tuan" style="margin-top:8px">
          <div class="head-row" style="margin-bottom:12px">
            <div>
              <h2 style="font-size:1.25rem;margin:0">Công văn trao đổi kết quả theo tuần (tự động cập nhật)</h2>
              <div style="font-size:12.5px;color:#68708a;margin-top:2px">Mỗi khi bạn thêm/sửa số liệu ở <strong>+ Thêm số liệu ngày</strong>, số lượng bức điện và tần số trong tuần sẽ tự động cộng dồn ngay vào bản xem trước bên dưới.</div>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
              <span id="cvDirtyBadge" class="cv-dirty-badge">Chưa lưu thay đổi</span>
              <button type="button" class="btn-f" style="background:#0f9d6b" onclick="saveInlineCv()">Lưu thay đổi</button>
              <button type="button" class="btn-f" onclick="openCvModal()">Mở form sửa chi tiết</button>
              <a class="btn-word" href="<?= h($exportCvUrl) ?>" onclick="return confirmExportCv(event)">Xuất file Word (.doc)</a>
              <button type="button" class="btn-f ghost" onclick="printWeeklyCv()">In công văn</button>
            </div>
          </div>

          <div class="cv-week-bar">
            <form method="GET" action="dien_mat.php#cong-van-tuan" class="cv-week-form">
              <?php if ($tu !== ''): ?><input type="hidden" name="tu" value="<?= h($tu) ?>"><?php endif; ?>
              <?php if ($den !== ''): ?><input type="hidden" name="den" value="<?= h($den) ?>"><?php endif; ?>
              <?php if ($q !== ''): ?><input type="hidden" name="q" value="<?= h($q) ?>"><?php endif; ?>
              <label>Tuần từ ngày<input type="date" name="tu_tuan" value="<?= h($tuTuan) ?>"></label>
              <label>Đến ngày<input type="date" name="den_tuan" value="<?= h($denTuan) ?>"></label>
              <button type="submit" class="btn-f">Xem tuần này</button>
              <a class="btn-f ghost" href="dien_mat.php?tu_tuan=<?= h($defMon) ?>&den_tuan=<?= h($defSun) ?>#cong-van-tuan">Tuần hiện tại</a>
              <a class="btn-f ghost" href="dien_mat.php?tu_tuan=<?= h($prevMon) ?>&den_tuan=<?= h($prevSun) ?>#cong-van-tuan">Tuần trước</a>
            </form>
            <span style="font-size:12.5px;color:#68708a">
              <?= $weeklyCv['has_saved'] ? 'Đã lưu nội dung tuần này' : 'Chưa lưu nội dung chữ (đang hiển thị mẫu mặc định + số liệu thực)' ?>
            </span>
          </div>

          <div class="cv-daily-strip">
            <div class="cv-daily-head">
              <span><strong>Cộng dồn tự động từ ngày <?= h(dm_fmt_dmy($tuTuan)) ?> đến <?= h(dm_fmt_dmy($denTuan)) ?>:</strong> Điện mật A nhận <strong><?= (int)$weeklyCv['total_a_nhan'] ?></strong> bức (đã giải mã <strong><?= (int)$weeklyCv['total_a_giai'] ?></strong>) · Điện mật B nhận <strong><?= (int)$weeklyCv['total_b_nhan'] ?></strong> bức</span>
              <span style="font-size:12px;color:#55597a">Nhóm 1: <strong><?= (int)$weeklyCv['groups']['1']['nhan'] ?></strong> · Nhóm 2: <strong><?= (int)$weeklyCv['groups']['2']['nhan'] ?></strong> · Nhóm 3: <strong><?= (int)$weeklyCv['groups']['3']['nhan'] ?></strong><?= (int)$weeklyCv['groups']['khac']['nhan'] > 0 ? (' · Chưa phân nhóm: <strong>' . (int)$weeklyCv['groups']['khac']['nhan'] . '</strong>') : '' ?></span>
            </div>
            <?php if ($weeklyCv['daily']): ?>
              <div class="cv-pill-row">
                <?php foreach ($weeklyCv['daily'] as $idx => $dy): ?>
                  <span class="cv-day-pill"><strong>Ngày <?= $idx + 1 ?> (<?= date('d/m', strtotime($dy['ngay'])) ?>):</strong> A <?= (int)$dy['nhan_a'] ?>/<?= (int)$dy['giai_a'] ?><?= (int)$dy['nhan_b'] > 0 ? (' · B ' . (int)$dy['nhan_b'] . '/' . (int)$dy['giai_b']) : '' ?></span>
                <?php endforeach; ?>
              </div>
            <?php else: ?>
              <div style="font-size:12.5px;color:#7b8196;font-style:italic">Chưa có số liệu ngày nào trong khoảng tuần này. Bấm <strong>+ Thêm số liệu ngày</strong> để bắt đầu cộng dồn!</div>
            <?php endif; ?>
          </div>

          <div style="font-size:12.5px;color:#4f5d7a;margin-bottom:8px">Mẹo: Bấm trực tiếp vào bất kỳ chỗ <strong><code>...</code></strong>, mạng đài, tần số hoặc ô <strong><em>(Nội dung để điền)</em></strong> trong bản xem trước để sửa ngay, sau đó nhấn <strong>Lưu thay đổi</strong>.</div>
          <div id="cvPreviewInline" class="doc-preview">
            <?= $weeklyCvHtml ?>
          </div>
        </section>

        <!-- ===== PHẦN 3: THỐNG KÊ SỐ LIỆU ĐIỆN MẬT THEO NGÀY (GIỮ NGUYÊN) ===== -->
        <div class="head-row" id="thong-ke-dm" style="margin-top:14px">
          <h2>Thống kê ĐM (số liệu theo ngày)</h2>
        </div>

        <section class="kpis">
          <div class="kpi" style="--c:#4F29F0"><b><?= count($agg) ?></b><span>Số điện mật</span></div>
          <div class="kpi" style="--c:#2457c5"><b><?= $N ?></b><span>SL điện đã nhận</span></div>
          <div class="kpi" style="--c:#0f9d6b"><b><?= $G ?></b><span>SL điện đã giải mã</span></div>
          <div class="kpi" style="--c:#e5484d"><b><?= $C ?></b><span>SL điện chưa giải mã</span></div>
        </section>

        <div class="grid2">
          <section class="card">
            <h3>Điện</h3>
            <?php if (!$agg): ?><div class="none">Chưa có dữ liệu trong khoảng này</div><?php else: ?>
            <div class="gc">
              <?php foreach ($agg as $r):
                $hn = $r['so_nhan'] ? max(2, round($r['so_nhan'] / $maxN * 100, 2)) : 0;
                $hg = $r['so_giai_ma'] ? max(2, round($r['so_giai_ma'] / $maxN * 100, 2)) : 0; ?>
                <div class="gc-g">
                  <div class="gc-bars">
                    <div class="gc-b"><b><?= $r['so_nhan'] ?></b><div class="bar" style="height:<?= $hn ?>%;background:linear-gradient(180deg,#5b8dee,#2457c5)"></div></div>
                    <div class="gc-b"><b><?= $r['so_giai_ma'] ?></b><div class="bar" style="height:<?= $hg ?>%;background:linear-gradient(180deg,#2fd39b,#0f9d6b)"></div></div>
                  </div>
                  <div class="gc-lbl"><?= h($r['ten']) ?></div>
                </div>
              <?php endforeach; ?>
            </div>
            <div class="gc-legend"><span><i style="background:#2457c5"></i>Nhận</span><span><i style="background:#0f9d6b"></i>Đã giải mã</span></div>
            <?php endif; ?>
          </section>

          <section class="card">
            <h3>Giải mã</h3>
            <div class="donut-wrap">
              <div class="donut" style="background: conic-gradient(<?= $grad ?>)"><div><b><?= $pct ?>%</b><small>đã giải mã</small></div></div>
              <div class="legend">
                <div><i style="background:#0f9d6b"></i>Đã giải mã<b><?= $G ?></b></div>
                <div><i style="background:#e5484d"></i>Chưa giải mã<b><?= $C ?></b></div>
                <div style="color:#7b8196">Tổng nhận<b><?= $N ?></b></div>
              </div>
            </div>
          </section>
        </div>

        <section class="card">
          <h3>Số liệu theo ngày</h3>
          <div class="table-wrap">
            <table class="dm-table">
              <thead><tr><th>Ngày</th><th>Loại ĐM</th><th>Nhóm</th><th>Tần số (KHz)</th><th class="num">Nhận</th><th class="num">Đã giải mã</th><th>Thao tác</th></tr></thead>
              <tbody>
              <?php foreach ($rows as $r): ?>
                <tr>
                  <td><?= date('d/m/Y', strtotime($r['ngay'])) ?></td>
                  <td><strong><?= h($r['ten']) ?></strong></td>
                  <td><?= ($r['nhom'] ?? '') !== '' ? h($r['nhom']) : '<span class="muted">—</span>' ?></td>
                  <td><?= ($r['tan_so'] ?? '') !== '' ? h($r['tan_so']) : '<span class="muted">—</span>' ?></td>
                  <td class="num"><?= $r['so_nhan'] ?></td><td class="num"><?= $r['so_giai_ma'] ?></td>
                  <td><div class="t-act">
                    <button type="button" class="b-edit" data-row="<?= h(json_encode($r, JSON_UNESCAPED_UNICODE)) ?>" onclick="openEdit(this)">Sửa</button>
                    <form method="POST" onsubmit="return confirm('Xóa dòng số liệu này?')" style="margin:0"><?= auth_csrf_field() ?>
                      <input type="hidden" name="action" value="delete"><input type="hidden" name="row_id" value="<?= (int)$r['id'] ?>">
                      <button type="submit" class="b-del">Xóa</button>
                    </form>
                  </div></td>
                </tr>
              <?php endforeach; ?>
              <?php if (!$rows): ?><tr><td colspan="7" class="none">Chưa có số liệu!</td></tr><?php endif; ?>
              </tbody>
            </table>
          </div>
        </section>
      </div>

      <!-- ===== MODAL THÊM / SỬA PHIẾU YÊU CẦU ĐIỆN MẬT (THEO MẪU WORD) ===== -->
      <div id="reqModal" class="modal">
        <div class="modal-content modal-lg">
          <span class="close-btn" onclick="closeReq()">&times;</span>
          <h2 id="reqTitle" style="font-size:1.3rem;margin-bottom:4px">Thêm yêu cầu điện mật</h2>
          <form id="reqForm" method="POST" class="grid-form"><?= auth_csrf_field() ?>
            <input type="hidden" name="action" value="save_request">
            <input type="hidden" name="req_id">

            <div class="form-section">
              <div class="form-section-title"><span>Thông tin chung của phiếu yêu cầu</span></div>
              <div class="form-group">
                <label for="rq-co_quan">Cơ quan chủ quản:</label>
                <input type="text" id="rq-co_quan" name="co_quan" placeholder="Ví dụ: CỤC K" value="CỤC K">
              </div>
              <div class="form-group">
                <label for="rq-don_vi_gui">Đơn vị gửi (Phòng phát hành):</label>
                <input type="text" id="rq-don_vi_gui" name="don_vi_gui" placeholder="Ví dụ: PHÒNG X" required>
              </div>
              <div class="form-group">
                <label for="rq-so_cong_van">Số công văn / ký hiệu:</label>
                <input type="text" id="rq-so_cong_van" name="so_cong_van" placeholder="Ví dụ: /PX-Đ1">
              </div>
              <div class="form-group">
                <label for="rq-don_vi_nhan">Kính gửi (Đơn vị nhận):</label>
                <input type="text" id="rq-don_vi_nhan" name="don_vi_nhan" placeholder="Ví dụ: Đồng chí Trưởng phòng Y" required>
              </div>
              <div class="form-group">
                <label for="rq-dia_danh">Địa danh:</label>
                <input type="text" id="rq-dia_danh" name="dia_danh" value="Hà Nội" placeholder="Hà Nội">
              </div>
              <div class="form-group">
                <label for="rq-ngay_van_ban">Ngày văn bản:</label>
                <input type="date" id="rq-ngay_van_ban" name="ngay_van_ban">
              </div>
              <div class="form-group full-width">
                <label for="rq-trich_yeu">Trích yếu (V/v):</label>
                <input type="text" id="rq-trich_yeu" name="trich_yeu" value="V/v phối hợp nghiên cứu, giải mã điện mật">
              </div>
              <div class="form-group">
                <label for="rq-tu_ngay">Thu / giải mã từ ngày:</label>
                <input type="date" id="rq-tu_ngay" name="tu_ngay" required>
              </div>
              <div class="form-group">
                <label for="rq-den_ngay">Đến ngày:</label>
                <input type="date" id="rq-den_ngay" name="den_ngay" required>
              </div>
            </div>

            <div class="form-section">
              <div class="form-section-title">
                <span>1. Bản điện QDC</span>
                <span class="sum-pill">Subtotal: <span id="sumA">0</span> bản</span>
              </div>
              <div class="form-group">
                <label for="rq-ll_a_so">Số bản điện thu được:</label>
                <input type="number" min="0" step="1" id="rq-ll_a_so" name="ll_a_so" value="0" oninput="recalcTotals()" required>
              </div>
              <div class="form-group">
                <label for="rq-ll_a_nhom">Loại nhóm số:</label>
                <input type="text" id="rq-ll_a_nhom" name="ll_a_nhom" list="nhom-so-list" value="nhóm 3 số" placeholder="Ví dụ: nhóm 3 số">
              </div>
            </div>

            <div class="form-section">
              <div class="form-section-title">
                <span>2. Bản điện đối tượng TH (tín hiệu PSK &amp; MIL)</span>
                <span class="sum-pill">Tổng đối tượng TH: <span id="sumB">0</span> bản</span>
              </div>
              <div class="form-section-title" style="border-bottom:none;padding-bottom:0;margin-top:4px">
                <span style="font-size:13px;color:#4a4f6c">– Tín hiệu số PSK (chi tiết từng loại điện):</span>
                <span class="sum-pill" style="background:#e6f0ff;color:#2457c5">Tổng 1b: <span id="sum1b">0</span> bản</span>
              </div>
              <div id="b1Rows" class="b1-rows"></div>
              <div class="form-group full-width">
                <button type="button" class="btn-sm" id="addB1Row" style="align-self:flex-start">+ Thêm dòng điện 1b</button>
              </div>

              <div class="form-group">
                <label for="rq-so_1a">– Tín hiệu số MIL (số bản điện mật):</label>
                <input type="number" min="0" step="1" id="rq-so_1a" name="so_1a" value="0" oninput="recalcTotals()" required>
              </div>
              <div class="form-group">
                <label for="rq-nhom_1a">Nhóm số / ghi chú 1a (nếu có):</label>
                <input type="text" id="rq-nhom_1a" name="nhom_1a" list="nhom-so-list" placeholder="Để trống nếu không ghi">
              </div>

              <div class="live-total-box">
                <span>Tự động cộng: <span id="sumBreakdown">0 + 0 (1b) + 0 (1a)</span></span>
                <span>Tổng số bản điện mật: <strong id="sumGrand">0</strong> bản</span>
              </div>
            </div>

            <div class="form-section">
              <div class="form-section-title"><span>Tiến độ &amp; thông tin phối hợp</span></div>
              <div class="form-group">
                <label for="rq-trang_thai">Trạng thái:</label>
                <select id="rq-trang_thai" name="trang_thai">
                  <option value="dang_xu_ly">Đang xử lý</option>
                  <option value="tam_dung">Tạm dừng</option>
                  <option value="dung">Dừng</option>
                  <option value="hoan_thanh">Đã hoàn thành</option>
                </select>
              </div>
              <div class="form-group">
                <label for="rq-so_da_giai_ma">Số bản điện đã giải mã:</label>
                <input type="number" min="0" step="1" id="rq-so_da_giai_ma" name="so_da_giai_ma" value="0">
              </div>
              <div class="form-group">
                <label for="rq-nguoi_thuc_hien">Người thực hiện:</label>
                <input type="text" id="rq-nguoi_thuc_hien" name="nguoi_thuc_hien" value="<?= h($currentUser) ?>">
              </div>
              <div class="form-group">
                <label for="rq-chu_ky_trao_doi">Chu kỳ trao đổi kết quả:</label>
                <input type="text" id="rq-chu_ky_trao_doi" name="chu_ky_trao_doi" value="hàng tuần" placeholder="Ví dụ: hàng tuần">
              </div>
              <div class="form-group">
                <label for="rq-chuc_vu_ky">Người ký văn bản:</label>
                <input type="text" id="rq-chuc_vu_ky" name="chuc_vu_ky" value="TRƯỞNG PHÒNG">
              </div>
              <div class="form-group">
                <label for="rq-ghi_chu_phoi_hop">Ghi chú gửi file định kỳ:</label>
                <input type="text" id="rq-ghi_chu_phoi_hop" name="ghi_chu_phoi_hop" value="">
              </div>
              <div class="form-group full-width">
                <label for="rq-ghi_chu">Ghi chú / kết quả thêm:</label>
                <textarea id="rq-ghi_chu" name="ghi_chu" rows="2" placeholder="Thông tin trao đổi, kết quả giải mã hoặc lưu ý..."></textarea>
              </div>
            </div>

            <datalist id="nhom-so-list">
              <option value="nhóm 3 số">
              <option value="nhóm 4 số">
              <option value="nhóm 5 số">
            </datalist>

            <button class="add-task-btn full-width" type="submit">Lưu phiếu yêu cầu</button>
          </form>
        </div>
      </div>

      <!-- ===== MODAL XEM TRƯỚC & IN PHIẾU YÊU CẦU ===== -->
      <div id="previewModal" class="modal">
        <div class="modal-content modal-lg">
          <div class="no-print" style="display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:8px">
            <h2 style="font-size:1.2rem;margin:0">Xem trước phiếu yêu cầu điện mật</h2>
            <div style="display:flex;gap:8px;align-items:center">
              <button type="button" class="btn-f" onclick="window.print()">In phiếu</button>
              <span class="close-btn" style="font-size:28px;line-height:1" onclick="closePreview()">&times;</span>
            </div>
          </div>
          <div id="docPreviewContent" class="doc-preview"></div>
        </div>
      </div>

      <!-- ===== MODAL CẬP NHẬT NỘI DUNG CÔNG VĂN TRAO ĐỔI TUẦN ===== -->
      <div id="cvModal" class="modal">
        <div class="modal-content modal-lg">
          <span class="close-btn" onclick="closeCvModal()">&times;</span>
          <h2 style="font-size:1.3rem;margin-bottom:4px">Cập nhật nội dung công văn trao đổi tuần</h2>
          <p style="font-size:12.5px;color:#68708a;margin-bottom:8px">Số lượng bức điện của Nhóm 1, Nhóm 2, Nhóm 3 và tổng tuần được tự động lấy từ bảng <strong>Số liệu theo ngày</strong>.</p>
          <form id="cvForm" method="POST" class="grid-form"><?= auth_csrf_field() ?>
            <input type="hidden" name="action" value="save_cv_tuan">
            <input type="hidden" name="tu_ngay" value="<?= h($tuTuan) ?>">
            <input type="hidden" name="den_ngay" value="<?= h($denTuan) ?>">

            <div class="form-section">
              <div class="form-section-title"><span>Thông tin đầu văn bản</span></div>
              <div class="form-group"><label>Cơ quan chủ quản:</label><input type="text" name="co_quan" value="<?= h($weeklyCv['cv']['co_quan']) ?>"></div>
              <div class="form-group"><label>Đơn vị gửi (tiêu đề in hoa):</label><input type="text" name="don_vi_gui" value="<?= h($weeklyCv['cv']['don_vi_gui']) ?>"></div>
              <div class="form-group"><label>Tên gọi ngắn đơn vị gửi:</label><input type="text" name="don_vi_gui_ngan" value="<?= h($weeklyCv['cv']['don_vi_gui_ngan']) ?>"></div>
              <div class="form-group"><label>Số công văn:</label><input type="text" name="so_cong_van" value="<?= h($weeklyCv['cv']['so_cong_van']) ?>"></div>
              <div class="form-group"><label>Địa danh:</label><input type="text" name="dia_danh" value="<?= h($weeklyCv['cv']['dia_danh']) ?>"></div>
              <div class="form-group"><label>Ngày văn bản:</label><input type="date" name="ngay_van_ban" value="<?= h($weeklyCv['cv']['ngay_van_ban']) ?>"></div>
              <div class="form-group"><label>Kính gửi:</label><input type="text" name="kinh_gui" value="<?= h($weeklyCv['cv']['kinh_gui']) ?>"></div>
              <div class="form-group"><label>Tên gọi ngắn đơn vị nhận:</label><input type="text" name="don_vi_nhan_ngan" value="<?= h($weeklyCv['cv']['don_vi_nhan_ngan']) ?>"></div>
              <div class="form-group full-width"><label>Trích yếu (V/v):</label><input type="text" name="trich_yeu" value="<?= h($weeklyCv['cv']['trich_yeu']) ?>"></div>
            </div>

            <div class="form-section">
              <div class="form-section-title"><span>I. Điện mật A — Tần số &amp; Xác định mạng đài</span></div>
              <div class="form-group full-width">
                <label>Tần số chung trong tuần (để trống = tự lấy từ số liệu ngày):</label>
                <input type="text" name="tan_so_tong" value="<?= h($weeklyCv['cv']['tan_so_tong']) ?>" placeholder="<?= h($weeklyCv['freq_tong_auto'] !== '' ? ('Tự động: ' . $weeklyCv['freq_tong_auto']) : 'Ví dụ: 4520, 4890, 5120') ?>">
              </div>
              <div class="form-group"><label>Nhóm 1 — Tần số KHz (trống = tự động):</label><input type="text" name="nhom1_tan_so" value="<?= h($weeklyCv['cv']['nhom1_tan_so']) ?>" placeholder="<?= h($weeklyCv['g_freq_auto']['1']) ?>"></div>
              <div class="form-group"><label>Nhóm 1 — Mạng đài:</label><input type="text" name="nhom1_mang_dai" list="mang-dai-list" value="<?= h($weeklyCv['cv']['nhom1_mang_dai']) ?>" placeholder="Chọn hoặc nhập tên mạng đài..."></div>
              <div class="form-group"><label>Nhóm 2 — Tần số KHz (trống = tự động):</label><input type="text" name="nhom2_tan_so" value="<?= h($weeklyCv['cv']['nhom2_tan_so']) ?>" placeholder="<?= h($weeklyCv['g_freq_auto']['2']) ?>"></div>
              <div class="form-group"><label>Nhóm 2 — Mạng đài:</label><input type="text" name="nhom2_mang_dai" list="mang-dai-list" value="<?= h($weeklyCv['cv']['nhom2_mang_dai']) ?>" placeholder="Chọn hoặc nhập tên mạng đài..."></div>
              <div class="form-group"><label>Nhóm 3 — Tần số KHz (trống = tự động):</label><input type="text" name="nhom3_tan_so" value="<?= h($weeklyCv['cv']['nhom3_tan_so']) ?>" placeholder="<?= h($weeklyCv['g_freq_auto']['3']) ?>"></div>
              <div class="form-group"><label>Nhóm 3 — Mạng đài:</label><input type="text" name="nhom3_mang_dai" list="mang-dai-list" value="<?= h($weeklyCv['cv']['nhom3_mang_dai']) ?>" placeholder="Chọn hoặc nhập tên mạng đài..."></div>
              <datalist id="mang-dai-list"><?php foreach ($mangDaiList as $md): ?><option value="<?= h($md) ?>"><?php endforeach; ?></datalist>
              <div class="form-group full-width"><label>2.2. Nội dung thám mã Nhóm 1:</label><textarea name="nhom1_noi_dung" rows="2" placeholder="Nhập nội dung các bức điện Nhóm 1..."><?= h($weeklyCv['cv']['nhom1_noi_dung']) ?></textarea></div>
              <div class="form-group full-width"><label>2.2. Nội dung thám mã Nhóm 2:</label><textarea name="nhom2_noi_dung" rows="2" placeholder="Nhập nội dung các bức điện Nhóm 2..."><?= h($weeklyCv['cv']['nhom2_noi_dung']) ?></textarea></div>
              <div class="form-group full-width"><label>2.2. Nội dung thám mã Nhóm 3:</label><textarea name="nhom3_noi_dung" rows="2" placeholder="Nhập nội dung các bức điện Nhóm 3..."><?= h($weeklyCv['cv']['nhom3_noi_dung']) ?></textarea></div>
            </div>

            <div class="form-section">
              <div class="form-section-title"><span>II. Các loại điện mật khác &amp; III. Nhận xét, đề xuất</span></div>
              <div class="form-group full-width"><label>II.1. Điện mật B (để trống = tự điền số liệu tuần):</label><textarea name="dien_mat_b_noi_dung" rows="2" placeholder="Nhập nội dung điện mật B..."><?= h($weeklyCv['cv']['dien_mat_b_noi_dung']) ?></textarea></div>
              <div class="form-group full-width"><label>II.2. Công tác phối hợp với đơn vị Q:</label><textarea name="phoi_hop_q_noi_dung" rows="2" placeholder="Nhập nội dung phối hợp với đơn vị Q..."><?= h($weeklyCv['cv']['phoi_hop_q_noi_dung']) ?></textarea></div>
              <div class="form-group"><label>III. Đề xuất tần số KHz tiếp tục thu:</label><input type="text" name="de_xuat_tan_so" value="<?= h($weeklyCv['cv']['de_xuat_tan_so']) ?>" placeholder="Để trống = lấy theo tần số tuần"></div>
              <div class="form-group"><label>Chức vụ ký cuối văn bản:</label><input type="text" name="chuc_vu_ky" value="<?= h($weeklyCv['cv']['chuc_vu_ky']) ?>"></div>
              <div class="form-group full-width"><label>III. Đề xuất thêm:</label><textarea name="de_xuat_them" rows="2"><?= h($weeklyCv['cv']['de_xuat_them']) ?></textarea></div>
              <div class="form-group"><label>Nội dung dưới "Nơi nhận:":</label><textarea name="noi_nhan_noi_dung" rows="3" placeholder="- Như trên;&#10;- Lưu: VT."><?= h($weeklyCv['cv']['noi_nhan_noi_dung']) ?></textarea></div>
              <div class="form-group"><label>Họ tên / cấp bậc dưới chức vụ ký:</label><textarea name="nguoi_ky_ten" rows="3" placeholder="Ví dụ: Thượng tá Nguyễn Văn A"><?= h($weeklyCv['cv']['nguoi_ky_ten']) ?></textarea></div>
            </div>

            <button class="add-task-btn full-width" type="submit">Lưu nội dung công văn tuần</button>
          </form>
        </div>
      </div>

      <!-- ===== MODAL THÊM / SỬA SỐ LIỆU NGÀY (GIỮ NGUYÊN) ===== -->
      <div id="dmModal" class="modal">
        <div class="modal-content">
          <span class="close-btn" onclick="closeDm()">&times;</span>
          <h2 id="dmTitle" style="font-size:1.3rem">Thêm số liệu điện mật</h2>
          <form id="dmForm" method="POST" class="grid-form"><?= auth_csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="row_id">
            <div class="form-group"><label for="dm-ngay">Ngày:</label><input type="date" id="dm-ngay" name="ngay" required></div>
            <div class="form-group"><label for="dm-ten">Tên điện mật:</label><input type="text" id="dm-ten" name="ten" list="dm-names" placeholder="Ví dụ: Điện mật A" required></div>
            <datalist id="dm-names"><?php foreach ($names as $n): ?><option value="<?= h($n) ?>"><?php endforeach; ?></datalist>
            <div class="form-group"><label for="dm-nhom">Nhóm điện mật (tự cộng vào công văn tuần):</label><input type="text" id="dm-nhom" name="nhom" list="dm-nhom-list" placeholder="Nhóm 1 / Nhóm 2 / Nhóm 3"></div>
            <datalist id="dm-nhom-list"><option value="Nhóm 1"><option value="Nhóm 2"><option value="Nhóm 3"></datalist>
            <div class="form-group"><label for="dm-tanso">Tần số KHz (tùy chọn):</label><input type="text" id="dm-tanso" name="tan_so" placeholder="Ví dụ: 4520, 4890"></div>
            <div class="form-group"><label for="dm-nhan">Số lượng điện mật nhận:</label><input type="number" min="0" id="dm-nhan" name="so_nhan" value="0" required></div>
            <div class="form-group"><label for="dm-giai">Số lượng điện mật giải mã:</label><input type="number" min="0" id="dm-giai" name="so_giai_ma" value="0" required></div>
            <button class="add-task-btn full-width" type="submit">Lưu</button>
          </form>
        </div>
      </div>
    </div>
  </div>

  <script>
    const CURRENT_USER = <?= json_encode($currentUser, JSON_UNESCAPED_UNICODE) ?>;
    var dmModal = document.getElementById('dmModal'), dmForm = document.getElementById('dmForm');
    var reqModal = document.getElementById('reqModal'), reqForm = document.getElementById('reqForm');
    var previewModal = document.getElementById('previewModal');
    var b1RowsEl = document.getElementById('b1Rows');
    var b1Idx = 0;

    function esc(v) {
      return String(v ?? '').replace(/[&<>"']/g, function(ch) {
        return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[ch];
      });
    }
    function pad2(n) { n = Math.max(0, parseInt(n || 0, 10) || 0); return n < 10 ? ('0' + n) : String(n); }
    function today() {
      var d = new Date();
      return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }
    function fmtDmy(s) {
      if (!s || !/^\d{4}-\d{2}-\d{2}$/.test(s)) return '...';
      var p = s.split('-');
      return p[2] + '/' + p[1] + '/' + p[0];
    }
    function fmtLongDate(s) {
      if (!s || !/^\d{4}-\d{2}-\d{2}$/.test(s)) return 'ngày ... tháng ... năm ...';
      var p = s.split('-');
      return 'ngày ' + parseInt(p[2], 10) + ' tháng ' + parseInt(p[1], 10) + ' năm ' + p[0];
    }

    // ---- Modal số liệu theo ngày ----
    function closeDm() { dmModal.style.display = 'none'; }
    function openAdd() {
      dmForm.reset(); dmForm.elements['row_id'].value = ''; dmForm.elements['ngay'].value = today();
      document.getElementById('dmTitle').textContent = 'Thêm số liệu điện mật'; dmModal.style.display = 'block';
    }
    function openEdit(btn) {
      var d = JSON.parse(btn.getAttribute('data-row')); dmForm.reset();
      dmForm.elements['row_id'].value = d.id; dmForm.elements['ngay'].value = d.ngay; dmForm.elements['ten'].value = d.ten;
      dmForm.elements['nhom'].value = d.nhom || ''; dmForm.elements['tan_so'].value = d.tan_so || '';
      dmForm.elements['so_nhan'].value = d.so_nhan; dmForm.elements['so_giai_ma'].value = d.so_giai_ma;
      document.getElementById('dmTitle').textContent = 'Sửa số liệu ' + d.ten; dmModal.style.display = 'block';
    }

    // ---- Dòng chi tiết tín hiệu 1b động ----
    function addB1Row(item) {
      item = item || {};
      var i = b1Idx++;
      var row = document.createElement('div');
      row.className = 'b1-row';
      row.innerHTML =
        '<div><label>Tên bản điện</label><input type="text" name="chi_tiet_1b[' + i + '][ten]" value="' + esc(item.ten || '') + '" placeholder="Ví dụ: Điện B1"></div>' +
        '<div><label>Số bản điện</label><input type="number" min="0" step="1" class="b1-so" name="chi_tiet_1b[' + i + '][so]" value="' + (parseInt(item.so || 0, 10) || 0) + '"></div>' +
        '<div><label>Nhóm số</label><input type="text" list="nhom-so-list" name="chi_tiet_1b[' + i + '][nhom]" value="' + esc(item.nhom || '') + '" placeholder="nhóm 3 số / 4 số"></div>' +
        '<div><label>Ghi chú (nếu có)</label><input type="text" name="chi_tiet_1b[' + i + '][ghi_chu]" value="' + esc(item.ghi_chu || '') + '" placeholder="vd: chưa xác định lực lượng"></div>' +
        '<button type="button" class="remove-type" title="Xóa dòng">×</button>';
      row.querySelector('.b1-so').addEventListener('input', recalcTotals);
      row.querySelector('.remove-type').addEventListener('click', function() {
        row.remove();
        recalcTotals();
      });
      b1RowsEl.appendChild(row);
      recalcTotals();
    }
    document.getElementById('addB1Row').addEventListener('click', function() { addB1Row(); });

    function resetB1Rows(items) {
      b1RowsEl.innerHTML = '';
      b1Idx = 0;
      if (items && items.length) {
        items.forEach(addB1Row);
      } else {
        addB1Row({ten: 'Điện B1', so: 0, nhom: 'nhóm 3 số', ghi_chu: ''});
        addB1Row({ten: 'Điện B2', so: 0, nhom: 'nhóm 4 số', ghi_chu: ''});
        addB1Row({ten: 'Điện B3', so: 0, nhom: 'nhóm 4 số', ghi_chu: ''});
        addB1Row({ten: 'Điện B4', so: 0, nhom: 'nhóm 4 số', ghi_chu: 'chưa xác định lực lượng'});
      }
      recalcTotals();
    }

    function recalcTotals() {
      var a = Math.max(0, parseInt(document.getElementById('rq-ll_a_so').value || 0, 10) || 0);
      var s1b = 0;
      b1RowsEl.querySelectorAll('.b1-so').forEach(function(inp) {
        s1b += Math.max(0, parseInt(inp.value || 0, 10) || 0);
      });
      var s1a = Math.max(0, parseInt(document.getElementById('rq-so_1a').value || 0, 10) || 0);
      var b = s1b + s1a;
      var grand = a + b;
      document.getElementById('sumA').textContent = a;
      document.getElementById('sum1b').textContent = s1b;
      document.getElementById('sumB').textContent = b;
      document.getElementById('sumGrand').textContent = grand;
      document.getElementById('sumBreakdown').textContent = a + ' (A) + ' + s1b + ' (1b) + ' + s1a + ' (1a)';
      var daGiai = document.getElementById('rq-so_da_giai_ma');
      daGiai.max = grand;
    }

    function closeReq() { reqModal.style.display = 'none'; }
    function openReqAdd() {
      reqForm.reset();
      reqForm.elements['req_id'].value = '';
      reqForm.elements['co_quan'].value = 'CỤC K';
      reqForm.elements['dia_danh'].value = 'Hà Nội';
      reqForm.elements['ngay_van_ban'].value = today();
      reqForm.elements['tu_ngay'].value = today();
      reqForm.elements['den_ngay'].value = today();
      reqForm.elements['trich_yeu'].value = 'V/v phối hợp nghiên cứu, giải mã điện mật';
      reqForm.elements['ll_a_nhom'].value = 'nhóm 3 số';
      reqForm.elements['chu_ky_trao_doi'].value = 'hàng tuần';
      reqForm.elements['chuc_vu_ky'].value = 'TRƯỞNG PHÒNG';
      reqForm.elements['ghi_chu_phoi_hop'].value = 'Các file bản điện đã phối hợp gửi định kỳ hàng ngày cho Phòng 7';
      reqForm.elements['nguoi_thuc_hien'].value = CURRENT_USER;
      reqForm.elements['trang_thai'].value = 'dang_xu_ly';
      resetB1Rows([]);
      document.getElementById('reqTitle').textContent = 'Thêm yêu cầu điện mật (theo mẫu phiếu)';
      reqModal.style.display = 'block';
    }

    function openReqEdit(btn) {
      var d = JSON.parse(btn.getAttribute('data-req'));
      reqForm.reset();
      reqForm.elements['req_id'].value = d.id || '';
      reqForm.elements['co_quan'].value = d.co_quan || '';
      reqForm.elements['don_vi_gui'].value = d.don_vi_gui || '';
      reqForm.elements['so_cong_van'].value = d.so_cong_van || '';
      reqForm.elements['trich_yeu'].value = d.trich_yeu || '';
      reqForm.elements['dia_danh'].value = d.dia_danh || 'Hà Nội';
      reqForm.elements['ngay_van_ban'].value = d.ngay_van_ban || '';
      reqForm.elements['don_vi_nhan'].value = d.don_vi_nhan || '';
      reqForm.elements['tu_ngay'].value = d.tu_ngay || '';
      reqForm.elements['den_ngay'].value = d.den_ngay || '';
      reqForm.elements['ll_a_so'].value = d.ll_a_so || 0;
      reqForm.elements['ll_a_nhom'].value = d.ll_a_nhom || '';
      reqForm.elements['so_1a'].value = d.so_1a || 0;
      reqForm.elements['nhom_1a'].value = d.nhom_1a || '';
      reqForm.elements['trang_thai'].value = d.trang_thai || 'dang_xu_ly';
      reqForm.elements['so_da_giai_ma'].value = d.so_da_giai_ma || 0;
      reqForm.elements['nguoi_thuc_hien'].value = d.nguoi_thuc_hien || CURRENT_USER;
      reqForm.elements['ghi_chu_phoi_hop'].value = d.ghi_chu_phoi_hop || '';
      reqForm.elements['chu_ky_trao_doi'].value = d.chu_ky_trao_doi || 'hàng tuần';
      reqForm.elements['chuc_vu_ky'].value = d.chuc_vu_ky || 'TRƯỞNG PHÒNG';
      reqForm.elements['ghi_chu'].value = d.ghi_chu || '';
      resetB1Rows(d.items_1b && d.items_1b.length ? d.items_1b : []);
      document.getElementById('reqTitle').textContent = 'Sửa phiếu yêu cầu ' + (d.so_cong_van || ('#' + d.id));
      reqModal.style.display = 'block';
    }

    function closePreview() { previewModal.style.display = 'none'; }
    function openReqPreview(btn) {
      var d = JSON.parse(btn.getAttribute('data-req'));
      var items1b = d.items_1b || [];
      var tongB = (parseInt(d.so_1b || 0, 10) || 0) + (parseInt(d.so_1a || 0, 10) || 0);
      var b1Html = '';
      items1b.forEach(function(it, idx) {
        var sep = (idx === items1b.length - 1) ? '.' : ';';
        var note = it.ghi_chu ? ' (<em>' + esc(it.ghi_chu) + '</em>)' : '';
        var nhom = it.nhom ? ' (<em>' + esc(it.nhom) + '</em>)' : '';
        b1Html += '<div class="doc-sub2">+ ' + esc(it.ten) + note + ': <strong>' + pad2(it.so) + '</strong> bản điện' + nhom + sep + '</div>';
      });
      var donViGui = d.don_vi_gui || 'Phòng X';
      var donViNhan = d.don_vi_nhan || 'Đồng chí Trưởng phòng Y';
      var nhomA = d.ll_a_nhom ? ' (<em>' + esc(d.ll_a_nhom) + '</em>)' : '';
      var nhom1a = d.nhom_1a ? ' (<em>' + esc(d.nhom_1a) + '</em>)' : '';
      var phoiHop = d.ghi_chu_phoi_hop ? '<p class="doc-sub"><em>(' + esc(d.ghi_chu_phoi_hop) + ')</em></p>' : '';

      document.getElementById('docPreviewContent').innerHTML =
        '<div class="doc-head">' +
          '<div class="doc-left">' +
            '<p>' + esc(d.co_quan || 'CỤC K') + '</p>' +
            '<p><strong>' + esc(donViGui) + '</strong></p>' +
            '<p style="margin-top:8px">Số: ' + esc(d.so_cong_van || '/PX-Đ1') + '</p>' +
            '<p class="doc-vv">' + esc(d.trich_yeu || 'V/v phối hợp nghiên cứu, giải mã điện mật') + '</p>' +
          '</div>' +
          '<div class="doc-right">' +
            '<p><strong>CỘNG HÒA XÃ HỘI CHỦ NGHĨA VIỆT NAM</strong></p>' +
            '<p><strong>Độc lập - Tự do - Hạnh phúc</strong></p>' +
            '<p class="doc-date">' + esc(d.dia_danh || 'Hà Nội') + ', ' + esc(fmtLongDate(d.ngay_van_ban)) + '</p>' +
          '</div>' +
        '</div>' +
        '<p style="text-align:center;margin:14px 0 18px">Kính gửi: ' + esc(donViNhan) + '</p>' +
        '<div class="doc-body">' +
          '<p>Triển khai công tác; ' + esc(donViGui) + ' đã phát hiện, theo dõi và tổ chức thu, ghi các bản điện của ' + esc(d.ll_a_ten || 'Lực lượng A') +
          '; giải điều chế, giải mã các dạng tín hiệu số 1a, 1b của ' + esc(d.dt_b_ten || 'Đối tượng B') +
          ' từ ngày <strong>' + esc(fmtDmy(d.tu_ngay)) + '</strong> đến ngày <strong>' + esc(fmtDmy(d.den_ngay)) + '</strong>, tổng số <strong>' + (parseInt(d.tong_ban_dien || 0, 10) || 0) + ' bản điện mật</strong> cụ thể như sau:</p>' +
          '<p class="no-indent" style="padding-left:20px"><strong>1.</strong> ' + esc(d.ll_a_ten || 'Lực lượng A') + ' thu <strong>' + pad2(d.ll_a_so) + '</strong> bản điện' + nhomA + '.</p>' +
          '<p class="no-indent" style="padding-left:20px"><strong>2.</strong> ' + esc(d.dt_b_ten || 'Đối tượng B') + ' thu <strong>' + pad2(tongB) + '</strong> bản điện, trong đó:</p>' +
          '<div class="doc-sub">- Các bản điện được giải mã từ tín hiệu số 1b: <strong>' + pad2(d.so_1b) + ' bản điện mật</strong></div>' +
          b1Html +
          '<div class="doc-sub" style="margin-top:4px">- Các bản điện được giải mã từ tín hiệu số 1a: <strong>' + pad2(d.so_1a) + ' bản điện mật</strong>' + nhom1a + '</div>' +
          phoiHop +
          '<p style="margin-top:10px">Thực hiện công tác phối hợp giữa hai đơn vị, ' + esc(donViGui) + ' trao đổi để ' + esc(donViNhan) + ' phối hợp nghiên cứu, giải mã điện; tập hợp trao đổi lại kết quả <strong><em>' + esc(d.chu_ky_trao_doi || 'hàng tuần') + '</em></strong> để phục vụ công tác chuyên môn của đơn vị. Trong trường hợp giải mã điện thu được các nội dung có giá trị nghiệp vụ, đề nghị trao đổi kết quả ngay để ' + esc(donViGui) + ' tổng hợp báo cáo lãnh đạo Cục.</p>' +
          '<p>Trân trọng cảm ơn sự quan tâm phối hợp của các đồng chí./.</p>' +
        '</div>' +
        '<div class="doc-foot">' +
          '<div class="doc-foot-left">Nơi nhận:</div>' +
          '<div class="doc-foot-right">' + esc(d.chuc_vu_ky || 'TRƯỞNG PHÒNG') + '</div>' +
        '</div>';
      previewModal.style.display = 'block';
    }

    var cvModal = document.getElementById('cvModal');
    function openCvModal() { syncInlineToCvForm(); cvModal.style.display = 'block'; }
    function closeCvModal() { cvModal.style.display = 'none'; }
    var cvPreviewEl = document.getElementById('cvPreviewInline');
    var cvFormEl = document.getElementById('cvForm');
    var cvDirty = false;
    function markCvDirty(flag) {
      cvDirty = !!flag;
      var badge = document.getElementById('cvDirtyBadge');
      if (badge) badge.classList.toggle('show', cvDirty);
    }
    if (cvPreviewEl) {
      cvPreviewEl.addEventListener('input', function(e) {
        var t = e.target;
        if (!t || !t.getAttribute) return;
        var field = t.getAttribute('data-cv-field');
        if (!field) return;
        markCvDirty(true);
        var val = (t.innerText || '').replace(/\u00a0/g, ' ').trim();
        cvPreviewEl.querySelectorAll('[data-cv-mirror="' + field + '"]').forEach(function(m) {
          m.textContent = val !== '' ? val : '....';
        });
      });
      // Prevent Enter inside single-line editable fields from inserting <div>
      cvPreviewEl.addEventListener('keydown', function(e) {
        var t = e.target;
        if (e.key === 'Enter' && t && t.getAttribute && t.getAttribute('data-cv-multiline') === '0') {
          e.preventDefault();
          t.blur();
        }
      });
    }
    function syncInlineToCvForm() {
      if (!cvPreviewEl || !cvFormEl) return;
      cvPreviewEl.querySelectorAll('[data-cv-field]').forEach(function(el) {
        var field = el.getAttribute('data-cv-field');
        var inp = cvFormEl.elements[field];
        if (!inp) return;
        var val = (el.innerText || '').replace(/\u00a0/g, ' ');
        inp.value = el.getAttribute('data-cv-multiline') === '1' ? val.trim() : val.replace(/\s*\n+\s*/g, ' ').trim();
      });
    }
    function saveInlineCv() {
      syncInlineToCvForm();
      markCvDirty(false);
      cvFormEl.submit();
    }
    function confirmExportCv(e) {
      if (cvDirty) {
        if (confirm('Bạn có thay đổi chưa lưu trong bản xem trước. Lưu trước khi xuất file Word nhé?')) {
          e.preventDefault();
          saveInlineCv();
          return false;
        }
      }
      return true;
    }
    function printWeeklyCv() {
      document.body.classList.add('printing-cv');
      window.print();
      setTimeout(function() { document.body.classList.remove('printing-cv'); }, 500);
    }
    window.addEventListener('afterprint', function() { document.body.classList.remove('printing-cv'); });

    window.addEventListener('click', function(e) {
      if (e.target === dmModal) closeDm();
      if (e.target === reqModal) closeReq();
      if (e.target === previewModal) closePreview();
      if (e.target === cvModal) closeCvModal();
    });
  </script>
</body>
</html>