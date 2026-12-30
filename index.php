<?php
require_once __DIR__ . '/auth.php';
auth_require_login();
require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/task_data_helpers.php';
$conn->set_charset('utf8mb4');

function h($v): string {
  return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}
function ymd($v): string {
  $v = trim((string)$v);
  return (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v)) ? $v : '';
}
function qp($conn, string $sql, string $types = '', array $params = []): array {
  $s = $conn->prepare($sql);
  if (!$s) return [];
  if ($types !== '' && $params) $s->bind_param($types, ...$params);
  $s->execute();
  $r = $s->get_result();
  $rows = $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
  $s->close();
  return $rows;
}

$currentUser = auth_current_username();

// ---- Bộ lọc theo ngày tháng năm & tìm kiếm ----
$tu = ymd($_GET['tu'] ?? '');
$den = ymd($_GET['den'] ?? '');
if ($tu !== '' && $den !== '' && $tu > $den) {
  [$tu, $den] = [$den, $tu];
}
$q = trim((string)($_GET['q'] ?? ''));

// Ưu tiên ngày nhận YC -> ngày nhận CV -> ngày tạo bản ghi
$dateExpr  = "COALESCE(ngay_nhan_yeu_cau, ngay_nhan, DATE(created_at))";
$dateExprT = "COALESCE(t.ngay_nhan_yeu_cau, t.ngay_nhan, DATE(t.created_at))";

$where = []; $whereT = []; $types = ''; $params = [];
if ($tu !== '')  { $where[] = "$dateExpr >= ?";  $whereT[] = "$dateExprT >= ?";  $types .= 's'; $params[] = $tu; }
if ($den !== '') { $where[] = "$dateExpr <= ?";  $whereT[] = "$dateExprT <= ?";  $types .= 's'; $params[] = $den; }
if ($q !== '') {
  $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
  $where[] = "(dang_du_lieu LIKE ? OR chi_tiet_dang_du_lieu LIKE ? OR don_vi_gui LIKE ? OR so_cong_van LIKE ? OR ten_chuyen_an LIKE ? OR thong_tin_doi_tuong LIKE ? OR trich_yeu LIKE ? OR nguoi_thuc_hien LIKE ? OR thong_tin_trao_doi LIKE ? OR ket_qua LIKE ? OR noi_tra_loi LIKE ? OR EXISTS (SELECT 1 FROM chi_tiet_kich_ban kq WHERE kq.giaima_id = testgiaima.id AND kq.noi_dung LIKE ?))";
  $whereT[] = "(t.dang_du_lieu LIKE ? OR t.chi_tiet_dang_du_lieu LIKE ? OR t.don_vi_gui LIKE ? OR t.so_cong_van LIKE ? OR t.ten_chuyen_an LIKE ? OR t.thong_tin_doi_tuong LIKE ? OR t.trich_yeu LIKE ? OR t.nguoi_thuc_hien LIKE ? OR t.thong_tin_trao_doi LIKE ? OR t.ket_qua LIKE ? OR t.noi_tra_loi LIKE ? OR EXISTS (SELECT 1 FROM chi_tiet_kich_ban kq WHERE kq.giaima_id = t.id AND kq.noi_dung LIKE ?))";
  $types .= 'ssssssssssss';
  array_push($params, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like);
}
$whereSql  = $where  ? (' WHERE ' . implode(' AND ', $where))  : '';
$whereSqlT = $whereT ? (' WHERE ' . implode(' AND ', $whereT)) : '';

$requests = qp($conn, "SELECT * FROM testgiaima{$whereSql} ORDER BY created_at DESC, id DESC", $types, $params);

// Kịch bản theo từng yêu cầu
$scenariosByReq = [];
if ($requests) {
  $reqIds = array_map(static fn($r) => (int)$r['id'], $requests);
  $idList = implode(',', $reqIds);
  $scRes = $conn->query("SELECT giaima_id, noi_dung FROM chi_tiet_kich_ban WHERE giaima_id IN ($idList) ORDER BY id ASC");
  if ($scRes) {
    while ($sRow = $scRes->fetch_assoc()) {
      $scenariosByReq[(int)$sRow['giaima_id']][] = $sRow;
    }
  }
}

// ---- Thống kê (dùng chung khoảng lọc ngày & tìm kiếm) ----
$meta = [
  'dang_xu_ly' => ['Đang xử lý', '#2457c5'],
  'tam_dung'   => ['Tạm dừng', '#d19a00'],
  'dung'       => ['Dừng', '#e5484d'],
  'hoan_thanh' => ['Đã hoàn thành', '#0f9d6b'],
];
$st = array_fill_keys(array_keys($meta), 0);
$fileNhan = 0; $fileHoanThanh = 0; $byDataType = [];
$cv = 0; $kcv = 0;

foreach ($requests as $r) {
  $rawSt = (string)($r['trang_thai'] ?? '');
  $stKey = ($rawSt === '' || !isset($meta[$rawSt])) ? 'hoan_thanh' : $rawSt;
  $st[$stKey]++;

  if ((string)($r['cong_van'] ?? '0') === '1') $cv++; else $kcv++;

  foreach (tdh_details_from_row($r) as $item) {
    $name = trim($item['ten']);
    if ($name === '') continue;
    $key = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
    if (!isset($byDataType[$key])) $byDataType[$key] = ['ten' => $name, 'nhan' => 0, 'hoan_thanh' => 0];
    $byDataType[$key]['nhan'] += (int)$item['nhan'];
    $byDataType[$key]['hoan_thanh'] += (int)$item['hoan_thanh'];
  }
}
$total = array_sum($st);
foreach ($byDataType as $item) {
  $fileNhan += $item['nhan'];
  $fileHoanThanh += $item['hoan_thanh'];
}
usort($byDataType, static fn($a, $b) => strcasecmp($a['ten'], $b['ten']));
$typeMax = 1;
foreach ($byDataType as $item) $typeMax = max($typeMax, $item['nhan']);

$kbRow  = qp($conn, "SELECT COUNT(k.id) c FROM chi_tiet_kich_ban k INNER JOIN testgiaima t ON t.id = k.giaima_id{$whereSqlT}", $types, $params);
$kb     = (int)($kbRow[0]['c'] ?? 0);
$pctCv  = $total ? round($cv / $total * 100) : 0;
$pctkCv = $total ? round($kcv / $total * 100) : 0;

$stops = []; $acc = 0;
foreach ($meta as $k => $m) {
  if (!$st[$k]) continue;
  $from = round($acc / $total * 100, 2); $acc += $st[$k]; $to = round($acc / $total * 100, 2);
  $stops[] = "{$m[1]} {$from}% {$to}%";
}
$grad = $total ? implode(',', $stops) : '#e5e7eb 0% 100%';

$mc = [];
foreach (qp($conn, "SELECT DATE_FORMAT({$dateExpr},'%Y-%m') m, COUNT(*) c FROM testgiaima{$whereSql} GROUP BY m", $types, $params) as $r) {
  if (!empty($r['m'])) $mc[$r['m']] = (int)$r['c'];
}
$anchorMonth = $den !== '' ? substr($den, 0, 7) . '-01' : date('Y-m-01');
$months = [];
for ($i = 5; $i >= 0; $i--) {
  $ts = strtotime("$anchorMonth -$i month");
  $k = date('Y-m', $ts);
  $months[] = [date('m/Y', $ts), $mc[$k] ?? 0];
}
$mmax = max(1, max(array_column($months, 1)));

$topNoi  = qp($conn, "SELECT noi_tra_loi n, COUNT(*) c FROM testgiaima{$whereSql} GROUP BY noi_tra_loi ORDER BY c DESC, n ASC LIMIT 5", $types, $params);
$topDang = qp($conn, "SELECT dang_du_lieu n, COUNT(*) c FROM testgiaima{$whereSql} GROUP BY dang_du_lieu ORDER BY c DESC, n ASC LIMIT 5", $types, $params);
$topKb   = qp($conn, "SELECT COALESCE(NULLIF(t.trich_yeu,''), NULLIF(t.ten_chuyen_an,''), NULLIF(t.dang_du_lieu,''), 'Yêu cầu') n, COUNT(k.id) c FROM testgiaima t LEFT JOIN chi_tiet_kich_ban k ON k.giaima_id = t.id{$whereSqlT} GROUP BY t.id, n ORDER BY c DESC, t.id ASC LIMIT 5", $types, $params);

function hbars(array $rows, string $color): void {
  if (!$rows) { echo "<div class='none'>Chưa có dữ liệu</div>"; return; }
  $max = max(1, max(array_column($rows, 'c')));
  foreach ($rows as $r) {
    $w = round($r['c'] / $max * 100);
    $label = h($r['n'] !== '' ? $r['n'] : '(trống)');
    echo "<div class='hb'><div class='hb-top'><span>$label</span><b>{$r['c']}</b></div><div class='hb-track'><div class='hb-fill' style='width:{$w}%;background:$color'></div></div></div>";
  }
}

$fmt = static fn($d) => ($d && strtotime((string)$d)) ? date('d/m/Y', strtotime((string)$d)) : '—';
$fmtDt = static fn($d) => ($d && strtotime((string)$d)) ? date('d/m/Y H:i', strtotime((string)$d)) : '—';
$exportQs = http_build_query(array_filter(['tu' => $tu, 'den' => $den, 'q' => $q], static fn($v) => $v !== ''));
$exportHref = 'export_excel.php' . ($exportQs !== '' ? '?' . $exportQs : '');
$conn->close();
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Quản lý giải mã</title>
  <link rel="stylesheet" href="style.css?v=<?= @filemtime(__DIR__ . '/style.css') ?>">
  <style>
    .btn-sm {
      padding: 5px 10px;
      background-color: #217346;
      color: white;
      border: none;
      border-radius: 3px;
      cursor: pointer;
      font-size: 12px;
      margin-bottom: 5px;
    }
    .btn-sm:hover { background-color: #1a5c38; }

    .tabs { display: flex; gap: 8px; margin-bottom: 24px; padding: 5px; background: #eef0fb; border-radius: 12px; flex-wrap: wrap; justify-content: center; }
    .tab { padding: 9px 22px; border-radius: 9px; text-decoration: none; color: #55597a; font-weight: 500; font-size: 15px; transition: .2s; }
    .tab:hover { color: #4F29F0; }
    .tab.active { background: #fff; color: #4F29F0; box-shadow: 0 2px 6px rgba(40,40,100,.12); }

    .toolbar-btns { display: flex; justify-content: center; align-items: center; gap: 14px; margin-bottom: 18px; flex-wrap: wrap; }
    .toolbar-btns .tb-btn {
      display: inline-flex; align-items: center; justify-content: center;
      min-width: 180px; height: 44px; padding: 0 22px; margin: 0;
      border: none; border-radius: 8px; color: #fff; text-decoration: none; cursor: pointer;
      font-family: "Poppins", sans-serif; font-size: 15px; font-weight: 500; transition: .2s;
    }
    .tb-add { background-color: #4CAF50; }
    .tb-add:hover { background-color: #45a049; }
    .tb-export { background-color: #217346; }
    .tb-export:hover { background-color: #1a5c38; }
    .tb-jump { background-color: #4F29F0; }
    .tb-jump:hover { background-color: #3f1ed4; }

    .filter {
      width: 100%; display: flex; gap: 10px; align-items: flex-end; flex-wrap: wrap;
      background: #fff; border: 1px solid #e3e6f3; border-radius: 12px; padding: 12px 16px;
      margin-bottom: 16px; text-align: left;
    }
    .filter label { display: grid; gap: 4px; font-size: 13px; color: #55597a; }
    .filter input { padding: 8px 10px; border: 1px solid #ccc; border-radius: 6px; font-family: 'Poppins', sans-serif; }
    .btn-f { padding: 9px 18px; border-radius: 8px; border: 0; background: #1a73e8; color: #fff; font: 500 14px 'Poppins', sans-serif; cursor: pointer; text-decoration: none; }
    .btn-f:hover { background: #1558b0; }
    .btn-f.ghost { background: #eef0fb; color: #4F29F0; }
    .filter-info { font-size: 13px; color: #7b8196; align-self: center; }

    .sheet-box {
      width: 100%;
      border: 1px solid #d5dae8;
      border-radius: 10px;
      background: #fff;
      overflow: hidden;
      text-align: left;
      box-shadow: 0 2px 8px rgba(40, 40, 100, 0.06);
    }
    .sheet-scroll {
      width: 100%;
      max-height: 520px;
      overflow: auto;
    }
    .req-table {
      width: max-content;
      min-width: 100%;
      border-collapse: collapse;
      font-size: 13.5px;
      color: #1f2340;
    }
    .req-table th, .req-table td {
      border-right: 1px solid #e1e5f0;
      border-bottom: 1px solid #e1e5f0;
      padding: 9px 11px;
      vertical-align: top;
      text-align: left;
    }
    .req-table th {
      position: sticky;
      top: 0;
      z-index: 2;
      background: #eef1f7;
      color: #1f2340;
      font-weight: 600;
      white-space: nowrap;
      border-bottom: 2px solid #cbd3e6;
    }
    .req-table tbody tr:nth-child(even) { background: #fafbfe; }
    .req-table tbody tr:hover { background: #f1f5ff; }
    .req-table td.num, .req-table th.num { text-align: center; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .req-table td.nowrap { white-space: nowrap; }
    .req-table td.col-wrap { min-width: 170px; max-width: 260px; word-break: break-word; line-height: 1.45; }
    .req-table td.col-wide { min-width: 220px; max-width: 340px; word-break: break-word; line-height: 1.45; }
    .sheet-foot {
      display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;
      padding: 9px 14px; background: #f6f7fb; border-top: 1px solid #e1e5f0;
      font-size: 12.5px; color: #55597a;
    }

    .badge { display: inline-block; padding: 3px 10px; border-radius: 99px; font-size: 12px; font-weight: 600; white-space: nowrap; }
    .st-dang_xu_ly { background: #e6f0ff; color: #2457c5; }
    .st-tam_dung   { background: #fff3d6; color: #9a6700; }
    .st-dung       { background: #ffe5e6; color: #c0262c; }
    .st-hoan_thanh { background: #dcf6ea; color: #0b7a53; }

    .chip { display: inline-block; padding: 2px 9px; border-radius: 6px; font-size: 12px; font-weight: 600; }
    .chip-yes { background: #ece9ff; color: #4F29F0; }
    .chip-no  { background: #f0f1f5; color: #7b8196; }
    .muted { color: #98a0b6; font-style: italic; }

    .tbl-acts { display: flex; flex-wrap: wrap; gap: 6px; min-width: 170px; }
    .btn-kb { padding: 4px 9px; background: #217346; color: #fff; border: none; border-radius: 5px; font-size: 12px; font-family: inherit; cursor: pointer; }
    .btn-kb:hover { background: #1a5c38; }
    .link-detail { font-size: 12px; color: #0b69c7; text-decoration: none; padding: 4px 8px; border: 1px solid #cfe2f7; border-radius: 5px; background: #fff; }
    .link-detail:hover { background: #eef6ff; }
    .act-edit, .act-del { font-size: 12px; font-weight: 600; text-decoration: none; padding: 4px 9px; border-radius: 5px; border: 1px solid; transition: .2s; }
    .act-edit { color: #4F29F0; border-color: #cfc6fb; background: #fff; }
    .act-edit:hover { background: #4F29F0; color: #fff; }
    .act-del { color: #e5484d; border-color: #f6c7c9; background: #fff; cursor: pointer; }
    .act-del:hover { background: #e5484d; color: #fff; }

    .modal-content { max-width: 720px; width: 92%; }
    .data-type-rows { display:grid; gap:9px; margin:8px 0 10px; }
    .data-type-row { display:grid; grid-template-columns:minmax(120px,1.3fr) minmax(90px,1fr) minmax(110px,1fr) auto; gap:8px; align-items:end; padding:10px; border:1px solid #e3e6f3; border-radius:9px; background:#fafbff; }
    .data-type-row label { display:block; font-size:12px; color:#68708a; margin-bottom:4px; }
    .data-type-row input { width:100%; min-width:0; }
    .data-type-row .remove-type { background:#e5484d; color:#fff; border:0; border-radius:6px; padding:8px 10px; cursor:pointer; }
    @media(max-width:600px){.data-type-row{grid-template-columns:1fr 1fr}.data-type-row .type-name{grid-column:span 2}}

    .stats-anchor { width: 100%; margin-top: 32px; text-align: left; }
    .stats-title { font-size: 1.4rem; color: #1f2340; margin-bottom: 14px; text-align: center; }
    .dash { width: 100%; text-align: left; display: grid; gap: 18px; }
    .kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 14px; }
    .kpi { background: #fff; border: 1px solid #e3e6f3; border-radius: 12px; padding: 14px 16px; border-left: 5px solid var(--c); box-shadow: 0 2px 8px rgba(40,40,100,.06); }
    .kpi b { display: block; font-size: 28px; line-height: 1.2; color: #1f2340; }
    .kpi span { font-size: 13px; color: #7b8196; }
    .grid2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(340px, 1fr)); gap: 18px; }
    .card { background: #fff; border: 1px solid #e3e6f3; border-radius: 12px; padding: 18px 20px; box-shadow: 0 2px 8px rgba(40,40,100,.06); }
    .card h3 { font-size: 16px; color: #1f2340; margin-bottom: 14px; }
    .none { color: #a3a8bc; font-style: italic; padding: 20px 0; text-align: center; }

    .donut-wrap { display: flex; align-items: center; gap: 26px; flex-wrap: wrap; justify-content: center; }
    .donut { width: 170px; height: 170px; border-radius: 50%; display: grid; place-items: center; animation: spin .9s ease-out; }
    .donut > div { width: 108px; height: 108px; border-radius: 50%; background: #fff; display: grid; place-content: center; text-align: center; }
    .donut b { font-size: 30px; color: #1f2340; line-height: 1; } .donut small { color: #7b8196; font-size: 12px; }
    .legend { display: grid; gap: 8px; font-size: 14px; }
    .legend i { display: inline-block; width: 11px; height: 11px; border-radius: 3px; margin-right: 8px; }
    .legend b { margin-left: 8px; color: #1f2340; }

    .cols { display: flex; align-items: flex-end; gap: 12px; height: 190px; padding-top: 10px; border-bottom: 1px solid #e3e6f3; }
    .col { flex: 1; display: flex; flex-direction: column; justify-content: flex-end; align-items: center; height: 100%; }
    .col b { font-size: 13px; color: #1f2340; margin-bottom: 4px; }
    .col-bar { width: 100%; max-width: 46px; min-height: 4px; border-radius: 6px 6px 0 0; background: linear-gradient(180deg, #7c6cff, #4F29F0); transform-origin: bottom; animation: growy .8s ease-out; }
    .col-lbl { display: flex; gap: 12px; margin-top: 6px; } .col-lbl span { flex: 1; text-align: center; font-size: 12px; color: #7b8196; }

    .hb { margin-bottom: 12px; } .hb-top { display: flex; justify-content: space-between; font-size: 14px; margin-bottom: 4px; gap: 10px; }
    .hb-top span { word-break: break-word; } .hb-top b { color: #1f2340; }
    .hb-track { height: 9px; background: #eef0f7; border-radius: 99px; overflow: hidden; }
    .hb-fill { height: 100%; border-radius: 99px; transform-origin: left; animation: growx .9s ease-out; }

    .type-stat { display:grid; gap:14px; }
    .type-stat-row { padding:12px 0; border-bottom:1px solid #edf0f6; }
    .type-stat-head { display:flex; justify-content:space-between; gap:12px; align-items:center; margin-bottom:8px; }
    .type-stat-head strong { color:#1f2340; font-size:15px; }
    .type-stat-head span { color:#68708a; font-size:12px; white-space:nowrap; }
    .type-bars { display:grid; gap:7px; }
    .type-bar-line { display:grid; grid-template-columns:105px 1fr 90px; gap:9px; align-items:center; font-size:12px; color:#68708a; }
    .type-track { height:12px; border-radius:99px; overflow:hidden; background:#eef0f7; }
    .type-fill { height:100%; border-radius:99px; min-width:0; }
    .type-value { text-align:right; color:#1f2340; font-weight:600; font-variant-numeric:tabular-nums; }

    @keyframes growy { from { transform: scaleY(0); } } @keyframes growx { from { transform: scaleX(0); } }
    @keyframes spin { from { transform: rotate(-90deg); opacity: 0; } }
    @media (max-width: 480px) { .grid2 { grid-template-columns: 1fr; } }
  </style>
</head>
<body>
  <div class="container">
    <div class="container-card">
      <?php require __DIR__ . '/sidebar.php'; ?>

      <div class="toolbar-btns">
        <button type="button" class="open-modal-btn tb-btn tb-add">+ Thêm yêu cầu</button>
        <a href="<?= h($exportHref) ?>" class="tb-btn tb-export">Xuất file Excel</a>
        <a href="#thong-ke-mat-khau" class="tb-btn tb-jump">Xem thống kê</a>
      </div>

      <form method="GET" class="filter">
        <label>Tìm kiếm<input type="search" name="q" value="<?= h($q) ?>" placeholder="Đơn vị gửi, số CV, chuyên án, đối tượng, trích yếu..." style="min-width:260px"></label>
        <label>Từ ngày<input type="date" name="tu" value="<?= h($tu) ?>"></label>
        <label>Đến ngày<input type="date" name="den" value="<?= h($den) ?>"></label>
        <button type="submit" class="btn-f">Lọc</button>
        <a href="index.php" class="btn-f ghost">Bỏ lọc</a>
        <span class="filter-info"><?= ($tu || $den || $q !== '') ? 'Đang lọc' . ($q !== '' ? ' "' . h($q) . '"' : '') . (($tu || $den) ? ' · ' . ($tu ? date('d/m/Y', strtotime($tu)) : '...') . ' → ' . ($den ? date('d/m/Y', strtotime($den)) : '...') : '') : 'Đang xem toàn bộ' ?></span>
      </form>

      <div id="taskModal" class="modal">
        <div class="modal-content">
          <span class="close-btn">&times;</span>
          <form id="taskForm" method="POST" class="grid-form"><?= auth_csrf_field() ?>
            <input type="hidden" id="task-id" name="id">

            <div class="form-group full-width">
              <label>Chi tiết dạng dữ liệu:</label>
              <div id="dataTypeRows" class="data-type-rows"></div>
              <button type="button" class="btn-sm" id="addDataTypeRow">+ Thêm dạng dữ liệu</button>
            </div>

            <div class="form-group">
              <label for="don_vi_gui">Đơn vị gửi yêu cầu:</label>
              <input type="text" id="don_vi_gui" name="don_vi_gui" placeholder="Đơn vị gửi yêu cầu...">
            </div>

            <div class="form-group">
              <label for="noi_tra_loi">Nơi trả lời:</label>
              <input type="text" id="noi_tra_loi" name="noi_tra_loi" placeholder="Để trống = theo đơn vị gửi...">
            </div>

            <div class="form-group">
              <label for="cong_van">Công văn (CV):</label>
              <select id="cong_van" name="cong_van" required>
                <option value="0">Không (0)</option>
                <option value="1">Có (1)</option>
              </select>
            </div>

            <div class="form-group">
              <label for="so_cong_van">Số CV (khi có):</label>
              <input type="text" id="so_cong_van" name="so_cong_van" placeholder="Ví dụ: 123/CV-...">
            </div>

            <div class="form-group">
              <label for="ten_chuyen_an">Tên chuyên án (nếu có):</label>
              <input type="text" id="ten_chuyen_an" name="ten_chuyen_an" placeholder="Tên chuyên án...">
            </div>

            <div class="form-group">
              <label for="nguoi_thuc_hien">Người thực hiện yêu cầu:</label>
              <input type="text" id="nguoi_thuc_hien" name="nguoi_thuc_hien" value="<?= h($currentUser) ?>" placeholder="Mặc định theo tài khoản...">
            </div>

            <div class="form-group full-width">
              <label for="trich_yeu">Trích yếu nội dung (tiêu đề CV):</label>
              <input type="text" id="trich_yeu" name="trich_yeu" placeholder="Trích yếu nội dung...">
            </div>

            <div class="form-group full-width">
              <label for="thong_tin_doi_tuong">Thông tin liên quan đối tượng:</label>
              <textarea id="thong_tin_doi_tuong" name="thong_tin_doi_tuong" rows="2" placeholder="Thông tin liên quan đối tượng..."></textarea>
            </div>

            <div class="form-group">
              <label for="trang_thai">Trạng thái:</label>
              <select id="trang_thai" name="trang_thai" required>
                <option value="dang_xu_ly">Đang xử lý</option>
                <option value="tam_dung">Tạm dừng</option>
                <option value="dung">Dừng</option>
                <option value="hoan_thanh">Đã hoàn thành</option>
              </select>
            </div>

            <div class="form-group">
              <label for="ket_qua">Kết quả (mật khẩu):</label>
              <input type="text" id="ket_qua" name="ket_qua" placeholder="Nhập mật khẩu tìm được (nếu có)...">
            </div>

            <div class="form-group">
              <label for="ngay_nhan">Ngày nhận CV:</label>
              <input type="date" id="ngay_nhan" name="ngay_nhan">
            </div>

            <div class="form-group">
              <label for="ngay_nhan_yc">Ngày nhận YC:</label>
              <input type="date" id="ngay_nhan_yc" name="ngay_nhan_yeu_cau">
            </div>

            <div class="form-group">
              <label for="han_yeu_cau">Thời hạn yêu cầu:</label>
              <input type="date" id="han_yeu_cau" name="han_yeu_cau">
            </div>

            <div class="form-group full-width">
              <label for="thong_tin_trao_doi">Thông tin trao đổi:</label>
              <textarea id="thong_tin_trao_doi" name="thong_tin_trao_doi" rows="2" placeholder="Thông tin trao đổi..."></textarea>
            </div>

            <button class="add-task-btn full-width" type="submit">Lưu yêu cầu</button>
          </form>
        </div>
      </div>

      <div id="scenarioModal" class="modal">
        <div class="modal-content">
          <span class="close-scenario-btn">&times;</span>
          <form id="scenarioForm" action="add_kichban.php" method="POST" class="grid-form"><?= auth_csrf_field() ?>
            <input type="hidden" id="scenario-task-id" name="giaima_id">

            <div class="form-group full-width">
              <label for="noi_dung">Nội dung kịch bản:</label>
              <textarea id="noi_dung" name="noi_dung" rows="3" placeholder="Ví dụ: Wordlist / rule / mask đã thử..." required></textarea>
            </div>

            <button class="add-task-btn full-width" type="submit">Lưu</button>
          </form>
        </div>
      </div>

      <h2 class="subheading-text">Giải mã mật khẩu</h2>
      <div class="sheet-box">
        <div class="sheet-scroll">
          <table class="req-table">
            <thead>
              <tr>
                <th>Đơn vị gửi yêu cầu</th>
                <th class="num">CV</th>
                <th>Số CV</th>
                <th>Tên chuyên án</th>
                <th>Trích yếu nội dung</th>
                <th>Thông tin đối tượng</th>
                <th>Người thực hiện</th>
                <th>Dạng dữ liệu</th>
                <th>Chi tiết theo dạng dữ liệu (nhận / hoàn thành)</th>
                <th class="num">Số lượng file nhận được</th>
                <th class="num">Số lượng file đã hoàn thành giải mã</th>
                <th>Trạng thái</th>
                <th>Thông tin trao đổi</th>
                <th>Kết quả (mật khẩu)</th>
                <th>Kịch bản</th>
                <th>Nơi trả lời</th>
                <th>Ngày nhận CV</th>
                <th>Ngày nhận YC</th>
                <th>Thời hạn yêu cầu</th>
                <th>Ngày tạo</th>
                <th>Thao tác</th>
              </tr>
            </thead>
            <tbody>
              <?php if ($requests): ?>
                <?php foreach ($requests as $row):
                  $rowId = (int)$row['id'];
                  $dataDetails = tdh_details_from_row($row);
                  $detailLines = [];
                  foreach ($dataDetails as $di) {
                    $detailLines[] = $di['ten'] . ': nhận ' . number_format($di['nhan']) . ', hoàn thành ' . number_format($di['hoan_thanh']);
                  }
                  $rawSt = (string)($row['trang_thai'] ?? '');
                  $stKey = ($rawSt === '' || !isset($meta[$rawSt])) ? 'hoan_thanh' : $rawSt;
                  $stLabel = $meta[$stKey][0];
                  $congVan = (string)($row['cong_van'] ?? '0');
                  $cvText = $congVan === '1' ? 'Có' : 'Không';
                  $cvClass = $congVan === '1' ? 'yes' : 'no';
                  $thongTin = (string)($row['thong_tin_trao_doi'] ?? '');
                  $ketQua = trim((string)($row['ket_qua'] ?? ''));
                  $doiTuong = (string)($row['thong_tin_doi_tuong'] ?? '');
                  $kbRows = $scenariosByReq[$rowId] ?? [];
                  $editArgsJson = htmlspecialchars(json_encode([
                    $rowId,
                    $dataDetails,
                    $stKey,
                    $congVan,
                    (string)($row['so_cong_van'] ?? ''),
                    (string)($row['ten_chuyen_an'] ?? ''),
                    $doiTuong,
                    (string)($row['trich_yeu'] ?? ''),
                    (string)($row['nguoi_thuc_hien'] ?? ''),
                    $thongTin,
                    $ketQua,
                    (string)($row['don_vi_gui'] ?? ''),
                    (string)($row['noi_tra_loi'] ?? ''),
                    (string)($row['ngay_nhan'] ?? ''),
                    (string)($row['ngay_nhan_yeu_cau'] ?? ''),
                    (string)($row['han_yeu_cau'] ?? ''),
                  ], JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG), ENT_QUOTES, 'UTF-8');
                ?>
                  <tr>
                    <td class="col-wrap"><?= ($row['don_vi_gui'] ?? '') !== '' ? h($row['don_vi_gui']) : '<span class="muted">—</span>' ?></td>
                    <td class="num"><span class="chip chip-<?= $cvClass ?>"><?= $cvText ?></span></td>
                    <td class="nowrap"><?= ($row['so_cong_van'] ?? '') !== '' ? h($row['so_cong_van']) : '<span class="muted">—</span>' ?></td>
                    <td class="col-wrap"><?= ($row['ten_chuyen_an'] ?? '') !== '' ? h($row['ten_chuyen_an']) : '<span class="muted">—</span>' ?></td>
                    <td class="col-wide"><?= ($row['trich_yeu'] ?? '') !== '' ? h($row['trich_yeu']) : '<span class="muted">—</span>' ?></td>
                    <td class="col-wide"><?= $doiTuong !== '' ? nl2br(h($doiTuong)) : '<span class="muted">—</span>' ?></td>
                    <td class="nowrap"><?= ($row['nguoi_thuc_hien'] ?? '') !== '' ? h($row['nguoi_thuc_hien']) : '<span class="muted">—</span>' ?></td>
                    <td class="col-wrap"><?= h($row['dang_du_lieu'] ?? '') ?></td>
                    <td class="col-wide">
                      <?php if ($detailLines): ?>
                        <?= implode('<br>', array_map('h', $detailLines)) ?>
                      <?php else: ?>
                        <span class="muted">—</span>
                      <?php endif; ?>
                    </td>
                    <td class="num"><?= h($row['so_luong'] ?? '0') ?></td>
                    <td class="num"><?= number_format((int)($row['so_luong_hoan_thanh'] ?? 0)) ?></td>
                    <td class="nowrap"><span class="badge st-<?= h($stKey) ?>"><?= h($stLabel) ?></span></td>
                    <td class="col-wide"><?= $thongTin !== '' ? nl2br(h($thongTin)) : '<span class="muted">Chưa có thông tin</span>' ?></td>
                    <td class="col-wrap"><?= $ketQua !== '' ? '<strong>' . h($ketQua) . '</strong>' : '<span class="muted">Chưa có</span>' ?></td>
                    <td class="col-wide">
                      <?php if ($kbRows): ?>
                        <?php foreach ($kbRows as $i => $sRow): ?>
                          <div>[<?= $i + 1 ?>] <?= h($sRow['noi_dung'] ?? '') ?></div>
                        <?php endforeach; ?>
                      <?php else: ?>
                        <span class="muted">Không có kịch bản</span>
                      <?php endif; ?>
                    </td>
                    <td class="col-wrap"><?= h($row['noi_tra_loi'] ?? '') ?></td>
                    <td class="nowrap"><?= h($fmt($row['ngay_nhan'] ?? '')) ?></td>
                    <td class="nowrap"><?= h($fmt($row['ngay_nhan_yeu_cau'] ?? '')) ?></td>
                    <td class="nowrap"><?= h($fmt($row['han_yeu_cau'] ?? '')) ?></td>
                    <td class="nowrap"><?= h($fmtDt($row['created_at'] ?? '')) ?></td>
                    <td>
                      <div class="tbl-acts">
                        <button type="button" class="btn-kb" onclick="openScenarioModal(<?= $rowId ?>)">+ Thêm KB</button>
                        <a href="view_scenarios.php?id=<?= $rowId ?>" class="link-detail">Xem KB</a>
                        <a href="#" class="act-edit" onclick="openEditModal(...<?= $editArgsJson ?>); return false;">Sửa</a>
                        <form method="POST" action="delete_task.php" style="display:inline;margin:0" onsubmit="return confirm('Bạn có chắc chắn muốn xóa yêu cầu này?')">
                          <input type="hidden" name="id" value="<?= $rowId ?>">
                          <?= auth_csrf_field() ?>
                          <button type="submit" class="act-del">Xóa</button>
                        </form>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr><td colspan="21" class="none">Chưa có yêu cầu phù hợp!</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
        <div class="sheet-foot">
          <span>Kéo ngang/dọc trong bảng để xem đủ các cột như file Excel.</span>
          <strong>Tổng: <?= $total ?> yêu cầu</strong>
        </div>
      </div>

      <section class="stats-anchor" id="thong-ke-mat-khau">
        <h2 class="stats-title">Thống kê mật khẩu</h2>
        <div class="dash">
          <section class="kpis">
            <div class="kpi" style="--c:#4F29F0"><b><?= $total ?></b><span>Tổng yêu cầu</span></div>
            <div class="kpi" style="--c:#2457c5"><b><?= number_format($fileNhan) ?></b><span>Tổng file nhận được</span></div>
            <div class="kpi" style="--c:#0f9d6b"><b><?= number_format($fileHoanThanh) ?></b><span>Tổng file đã hoàn thành giải mã</span></div>
            <?php foreach ($meta as $k => $m): ?>
            <div class="kpi" style="--c:<?= $m[1] ?>"><b><?= $st[$k] ?></b><span><?= $m[0] ?></span></div>
            <?php endforeach; ?>
          </section>

          <section class="card">
            <h3>Thống kê file theo từng dạng dữ liệu</h3>
            <p style="font-size:13px;color:#7b8196;margin:-6px 0 14px">Tổng hợp số file nhận và số file đã hoàn thành giải mã theo từng tên dạng dữ liệu trong khoảng thời gian đang chọn.</p>
            <?php if (!$byDataType): ?>
              <div class="none">Chưa có dữ liệu dạng file trong khoảng này</div>
            <?php else: ?>
              <div class="type-stat">
                <?php foreach ($byDataType as $item):
                  $wNhan = round($item['nhan'] / $typeMax * 100);
                  $wDone = round($item['hoan_thanh'] / $typeMax * 100);
                  $pending = max(0, $item['nhan'] - $item['hoan_thanh']); ?>
                  <div class="type-stat-row">
                    <div class="type-stat-head"><strong><?= h($item['ten']) ?></strong><span>Chưa hoàn thành: <?= number_format($pending) ?> file</span></div>
                    <div class="type-bars">
                      <div class="type-bar-line"><span>File nhận</span><div class="type-track"><div class="type-fill" style="width:<?= $wNhan ?>%;background:#2457c5"></div></div><span class="type-value"><?= number_format($item['nhan']) ?></span></div>
                      <div class="type-bar-line"><span>Đã hoàn thành</span><div class="type-track"><div class="type-fill" style="width:<?= $wDone ?>%;background:#0f9d6b"></div></div><span class="type-value"><?= number_format($item['hoan_thanh']) ?></span></div>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </section>

          <div class="grid2">
            <section class="card">
              <h3>Phân bố theo trạng thái</h3>
              <div class="donut-wrap">
                <div class="donut" style="background: conic-gradient(<?= $grad ?>)">
                  <div><b><?= $total ?></b><small>yêu cầu</small></div>
                </div>
                <div class="legend">
                  <?php foreach ($meta as $k => $m):
                    $p = $total ? round($st[$k] / $total * 100) : 0; ?>
                    <div><i style="background:<?= $m[1] ?>"></i><?= $m[0] ?><b><?= $st[$k] ?></b> <small>(<?= $p ?>%)</small></div>
                  <?php endforeach; ?>
                </div>
              </div>
            </section>

            <section class="card">
              <h3>Yêu cầu theo tháng</h3>
              <div class="cols">
                <?php foreach ($months as $m): $hgt = $m[1] ? max(6, round($m[1] / $mmax * 100)) : 0; ?>
                  <div class="col"><b><?= $m[1] ?></b><div class="col-bar" style="height:<?= $hgt ?>%"></div></div>
                <?php endforeach; ?>
              </div>
              <div class="col-lbl"><?php foreach ($months as $m): ?><span><?= $m[0] ?></span><?php endforeach; ?></div>
            </section>
          </div>

          <div class="grid2">
            <section class="card">
              <h3>Tiến độ</h3>
              <div class="hb"><div class="hb-top"><span>Yêu cầu có công văn</span><b><?= $cv ?>/<?= $total ?> (<?= $pctCv ?>%)</b></div>
                <div class="hb-track"><div class="hb-fill" style="width:<?= $pctCv ?>%;background:#4F29F0"></div></div></div>
              <div class="hb"><div class="hb-top"><span>Yêu cầu không có công văn</span><b><?= $kcv ?>/<?= $total ?> (<?= $pctkCv ?>%)</b></div>
                <div class="hb-track"><div class="hb-fill" style="width:<?= $pctkCv ?>%;background:#4F29F0"></div></div></div>
            </section>

            <section class="card"><h3>Nơi nhận</h3><?php hbars($topNoi, '#2457c5'); ?></section>
          </div>

          <div class="grid2">
            <section class="card"><h3>Thống kê số yêu cầu theo dạng dữ liệu</h3><?php hbars($topDang, '#d19a00'); ?></section>
          </div>
        </div>
      </section>
    </div>
  </div>

  <script>
    const CURRENT_USER = <?= json_encode($currentUser, JSON_UNESCAPED_UNICODE) ?>;
    var taskModal = document.getElementById("taskModal");
    var openModalBtn = document.querySelector(".open-modal-btn");
    var closeBtn = document.querySelector(".close-btn");
    var dataTypeRows = document.getElementById('dataTypeRows');
    var congVanSelect = document.getElementById('cong_van');
    var soCongVanInput = document.getElementById('so_cong_van');
    var typeRowIndex = 0;

    function syncSoCongVanState() {
      var hasCv = congVanSelect.value === '1';
      soCongVanInput.disabled = !hasCv;
      if (!hasCv) soCongVanInput.value = '';
    }
    congVanSelect.addEventListener('change', syncSoCongVanState);

    function addDataTypeRow(item = {}) {
      var idx = typeRowIndex++;
      var row = document.createElement('div');
      row.className = 'data-type-row';
      row.innerHTML = `
        <div class="type-name"><label>Tên dạng dữ liệu</label><input type="text" name="chi_tiet_dang_du_lieu[${idx}][ten]" value="${escapeHtml(item.ten || '')}" placeholder="Ví dụ: PDF, Wi-Fi, NTLM" required></div>
        <div><label>Số file nhận</label><input type="number" min="0" step="1" name="chi_tiet_dang_du_lieu[${idx}][nhan]" value="${Number(item.nhan || 0)}" required></div>
        <div><label>Số file hoàn thành</label><input type="number" min="0" step="1" name="chi_tiet_dang_du_lieu[${idx}][hoan_thanh]" value="${Number(item.hoan_thanh || 0)}" required></div>
        <button type="button" class="remove-type" title="Xóa dòng">×</button>`;
      row.querySelector('.remove-type').addEventListener('click', () => {
        if (dataTypeRows.children.length <= 1) { alert('Mỗi yêu cầu cần ít nhất một dạng dữ liệu.'); return; }
        row.remove();
      });
      var received = row.querySelector(`input[name="chi_tiet_dang_du_lieu[${idx}][nhan]"]`);
      var completed = row.querySelector(`input[name="chi_tiet_dang_du_lieu[${idx}][hoan_thanh]"]`);
      received.addEventListener('input', () => { completed.max = received.value; if (Number(completed.value) > Number(received.value)) completed.value = received.value; });
      completed.max = received.value;
      dataTypeRows.appendChild(row);
    }
    function escapeHtml(value) { return String(value).replace(/[&<>"']/g, ch => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[ch])); }
    function resetDataTypeRows(items) {
      dataTypeRows.innerHTML = ''; typeRowIndex = 0;
      (items && items.length ? items : [{ten:'',nhan:0,hoan_thanh:0}]).forEach(addDataTypeRow);
    }
    document.getElementById('addDataTypeRow').addEventListener('click', () => addDataTypeRow());

    openModalBtn.onclick = function() {
      document.getElementById('taskForm').reset();
      document.getElementById('taskForm').action = 'add_task.php';
      document.getElementById('task-id').value = '';
      document.getElementById('nguoi_thuc_hien').value = CURRENT_USER;
      syncSoCongVanState();
      resetDataTypeRows([]);
      taskModal.style.display = "block";
    }
    closeBtn.onclick = function() { taskModal.style.display = "none"; }

    function openEditModal(id, details, trang_thai, cong_van, so_cong_van, ten_chuyen_an, thong_tin_doi_tuong, trich_yeu, nguoi_thuc_hien, thong_tin_trao_doi, ket_qua, don_vi_gui, noi_tra_loi, ngay_nhan, ngay_nhan_yc, han_yeu_cau) {
      document.getElementById('taskForm').reset();
      document.getElementById('taskForm').action = 'edit_task.php';
      document.getElementById('task-id').value = id;
      resetDataTypeRows(details || []);
      document.getElementById('trang_thai').value = trang_thai || 'hoan_thanh';
      document.getElementById('cong_van').value = cong_van;
      syncSoCongVanState();
      document.getElementById('so_cong_van').value = so_cong_van || '';
      document.getElementById('ten_chuyen_an').value = ten_chuyen_an || '';
      document.getElementById('thong_tin_doi_tuong').value = thong_tin_doi_tuong || '';
      document.getElementById('trich_yeu').value = trich_yeu || '';
      document.getElementById('nguoi_thuc_hien').value = nguoi_thuc_hien || CURRENT_USER;
      document.getElementById('thong_tin_trao_doi').value = thong_tin_trao_doi || '';
      document.getElementById('ket_qua').value = ket_qua || '';
      document.getElementById('don_vi_gui').value = don_vi_gui || '';
      document.getElementById('noi_tra_loi').value = noi_tra_loi || '';
      document.getElementById('ngay_nhan').value = ngay_nhan || '';
      document.getElementById('ngay_nhan_yc').value = ngay_nhan_yc || '';
      document.getElementById('han_yeu_cau').value = han_yeu_cau || '';
      taskModal.style.display = "block";
    }

    var scenarioModal = document.getElementById("scenarioModal");
    var closeScenarioBtn = document.querySelector(".close-scenario-btn");

    function openScenarioModal(reqId) {
      document.getElementById('scenarioForm').reset();
      document.getElementById('scenario-task-id').value = reqId;
      scenarioModal.style.display = "block";
    }
    closeScenarioBtn.onclick = function() { scenarioModal.style.display = "none"; }

    window.onclick = function(event) {
      if (event.target == taskModal) taskModal.style.display = "none";
      if (event.target == scenarioModal) scenarioModal.style.display = "none";
    }
  </script>
</body>
</html>