<?php
require_once __DIR__ . '/auth.php';
auth_require_login();
require_once __DIR__ . '/db_connect.php';
$conn->set_charset('utf8mb4');
function h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function ymd($v){ return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) ? $v : ''; }

// ---- Tự tạo bảng `muc_tieu_chung` ở lần mở đầu tiên ----
$existed = $conn->query("SHOW TABLES LIKE 'muc_tieu_chung'");
if ($existed && $existed->num_rows === 0) {
  $conn->query("CREATE TABLE muc_tieu_chung (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      ngay DATE NOT NULL,
      giao_thuc VARCHAR(100) NOT NULL,
      so_luong INT UNSIGNED NOT NULL DEFAULT 0,
      noi_dung TEXT NULL,
      created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY idx_ngay (ngay)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

// Bổ sung trường địa chỉ cho dữ liệu cũ (không tự gán địa chỉ khi chưa biết).
$col = $conn->query("SHOW COLUMNS FROM muc_tieu_chung LIKE 'dia_chi'");
if ($col && $col->num_rows === 0) {
  $conn->query("ALTER TABLE muc_tieu_chung ADD COLUMN dia_chi VARCHAR(30) NOT NULL DEFAULT 'Chưa phân loại' AFTER giao_thuc");
}

// ---- Thêm / sửa / xóa ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $act = $_POST['action'] ?? '';
  if ($act === 'delete') {
    $id = intval($_POST['row_id'] ?? 0);
    $s = $conn->prepare("DELETE FROM muc_tieu_chung WHERE id = ?"); $s->bind_param('i', $id); $s->execute();
  } elseif ($act === 'save') {
    $id   = intval($_POST['row_id'] ?? 0);
    $ngay = ymd($_POST['ngay'] ?? '') ?: date('Y-m-d');
    $gt   = mb_substr(trim($_POST['giao_thuc'] ?? ''), 0, 100);
    $diaChi = trim($_POST['dia_chi'] ?? '');
    if (!in_array($diaChi, ['Đà Nẵng', 'TPHCM'], true)) $diaChi = '';
    $sl   = max(0, intval($_POST['so_luong'] ?? 0));
    $nd   = trim($_POST['noi_dung'] ?? ''); if ($nd === '') $nd = null;
    if ($gt !== '' && $diaChi !== '') {
      if ($id) {
        $s = $conn->prepare("UPDATE muc_tieu_chung SET ngay=?, dia_chi=?, giao_thuc=?, so_luong=?, noi_dung=? WHERE id=?");
        $s->bind_param('sssisi', $ngay, $diaChi, $gt, $sl, $nd, $id);
      } else {
        $s = $conn->prepare("INSERT INTO muc_tieu_chung (ngay, dia_chi, giao_thuc, so_luong, noi_dung) VALUES (?,?,?,?,?)");
        $s->bind_param('sssis', $ngay, $diaChi, $gt, $sl, $nd);
      }
      $s->execute();
    }
  }
  header('Location: muc_tieu_chung.php' . ($_SERVER['QUERY_STRING'] !== '' ? '?' . $_SERVER['QUERY_STRING'] : '')); exit;
}

// ---- Bộ lọc theo ngày + số liệu ----
$tu = ymd($_GET['tu'] ?? ''); $den = ymd($_GET['den'] ?? '');
$where = []; $types = ''; $params = [];
if ($tu  !== '') { $where[] = 'ngay >= ?'; $types .= 's'; $params[] = $tu; }
if ($den !== '') { $where[] = 'ngay <= ?'; $types .= 's'; $params[] = $den; }
$s = $conn->prepare("SELECT * FROM muc_tieu_chung" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY ngay DESC, id DESC");
if ($params) $s->bind_param($types, ...$params);
$s->execute();
$rows = $s->get_result()->fetch_all(MYSQLI_ASSOC);

$names = [];
$rn = $conn->query("SELECT DISTINCT giao_thuc FROM muc_tieu_chung ORDER BY giao_thuc");
if ($rn) foreach ($rn->fetch_all(MYSQLI_ASSOC) as $x) $names[] = $x['giao_thuc'];

$agg = []; $byDay = []; $N = 0;
$addresses = ['Đà Nẵng', 'TPHCM'];
$byAddress = ['Đà Nẵng' => 0, 'TPHCM' => 0, 'Chưa phân loại' => 0];
$byAddressProtocol = ['Đà Nẵng' => [], 'TPHCM' => []];
foreach ($rows as $r) {
  $addr = $r['dia_chi'] ?? 'Chưa phân loại';
  if (!isset($byAddress[$addr])) $byAddress[$addr] = 0;
  $qty = (int)$r['so_luong'];
  $byAddress[$addr] += $qty;
  $k = mb_strtolower($r['giao_thuc']);
  $agg[$k] = $agg[$k] ?? ['ten' => $r['giao_thuc'], 'n' => 0];
  $agg[$k]['n'] += $qty;
  if (isset($byAddressProtocol[$addr])) {
    $byAddressProtocol[$addr][$k] = $byAddressProtocol[$addr][$k] ?? ['ten' => $r['giao_thuc'], 'n' => 0];
    $byAddressProtocol[$addr][$k]['n'] += $qty;
  }
  $byDay[$r['ngay']] = ($byDay[$r['ngay']] ?? 0) + $qty;
  $N += $qty;
}
foreach ($byAddressProtocol as &$protocols) {
  uasort($protocols, fn($a, $b) => $b['n'] <=> $a['n']);
}
unset($protocols);
$maxAddress = max(1, $byAddress['Đà Nẵng'], $byAddress['TPHCM']);
$maxAddressProtocol = [
  'Đà Nẵng' => max(1, $byAddressProtocol['Đà Nẵng'] ? max(array_column($byAddressProtocol['Đà Nẵng'], 'n')) : 1),
  'TPHCM' => max(1, $byAddressProtocol['TPHCM'] ? max(array_column($byAddressProtocol['TPHCM'], 'n')) : 1)
];
uasort($agg, fn($a, $b) => $b['n'] <=> $a['n']);
ksort($byDay); $byDay = array_slice($byDay, -10, 10, true);
$maxDay = max(1, $byDay ? max($byDay) : 1);
$maxGt  = max(1, $agg ? max(array_column($agg, 'n')) : 1);
$top    = $agg ? reset($agg) : null;

// Donut: 6 giao thức nhiều nhất + "Khác"
$pal = ['#4F29F0', '#2457c5', '#0f9d6b', '#d19a00', '#e5484d', '#7c3aed'];
$seg = []; $i = 0; $khac = 0;
foreach ($agg as $a) { if ($i < 6) $seg[] = [$a['ten'], $a['n'], $pal[$i]]; else $khac += $a['n']; $i++; }
if ($khac) $seg[] = ['Khác', $khac, '#9aa0b4'];
$stops = []; $acc = 0;
foreach ($seg as $g) {
  if (!$g[1]) continue;
  $a = round($acc / $N * 100, 2); $acc += $g[1]; $b = round($acc / $N * 100, 2);
  $stops[] = "{$g[2]} {$a}% {$b}%";
}
$grad = $N ? implode(',', $stops) : '#e5e7eb 0% 100%';
$conn->close();
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Mục tiêu chung - Quản lý giải mã</title>
  <link rel="stylesheet" href="style.css?v=<?= @filemtime(__DIR__ . '/style.css') ?>">
  <style>
    .tabs { display: flex; gap: 8px; margin-bottom: 24px; padding: 5px; background: #eef0fb; border-radius: 12px; flex-wrap: wrap; justify-content: center; }
    .tab { padding: 9px 22px; border-radius: 9px; text-decoration: none; color: #55597a; font-weight: 500; font-size: 15px; transition: .2s; }
    .tab:hover { color: #4F29F0; }
    .tab.active { background: #fff; color: #4F29F0; box-shadow: 0 2px 6px rgba(40,40,100,.12); }

    .dash { width: 100%; text-align: left; display: grid; gap: 18px; }
    .head-row { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; }
    .head-row h2 { font-size: 1.3rem; color: #1f2340; }
    .btn-add { padding: 10px 20px; background: #4CAF50; color: #fff; border: 0; border-radius: 8px; font: 500 15px 'Poppins', sans-serif; cursor: pointer; transition: .2s; }
    .btn-add:hover { background: #45a049; }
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
    .legend i, .gc-legend i { display: inline-block; width: 11px; height: 11px; border-radius: 3px; margin-right: 8px; }
    .legend b { margin-left: 8px; color: #1f2340; }

    .gc { display: flex; gap: 14px; overflow-x: auto; padding-top: 8px; }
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
    .prog { height: 8px; min-width: 110px; background: #eef0f7; border-radius: 99px; overflow: hidden; }
    .prog div { height: 100%; background: #0f9d6b; border-radius: 99px; }
    .t-act { display: flex; gap: 8px; white-space: nowrap; }
    .t-act button { font: 600 13px 'Poppins', sans-serif; padding: 5px 12px; border-radius: 6px; border: 1px solid; background: #fff; cursor: pointer; transition: .2s; }
    .b-edit { color: #4F29F0; border-color: #cfc6fb; } .b-edit:hover { background: #4F29F0; color: #fff; }
    .b-del { color: #e5484d; border-color: #f6c7c9; } .b-del:hover { background: #e5484d; color: #fff; }
    .table-wrap { overflow-x: auto; }
    .note { font-size: 12.5px; color: #8a90a8; }

    .filter { display: flex; gap: 10px; align-items: flex-end; flex-wrap: wrap; background: #fff; border: 1px solid #e3e6f3; border-radius: 12px; padding: 12px 16px; }
    .filter label { display: grid; gap: 4px; font-size: 13px; color: #55597a; }
    .filter input { padding: 8px 10px; border: 1px solid #ccc; border-radius: 6px; font-family: 'Poppins', sans-serif; }
    .btn-f { padding: 9px 18px; border-radius: 8px; border: 0; background: #4F29F0; color: #fff; font: 500 14px 'Poppins', sans-serif; cursor: pointer; text-decoration: none; }
    .btn-f.ghost { background: #eef0fb; color: #4F29F0; }
    .filter-info { font-size: 13px; color: #7b8196; align-self: center; }
    .hb { margin-bottom: 12px; } .hb-top { display: flex; justify-content: space-between; font-size: 14px; margin-bottom: 4px; gap: 10px; }
    .hb-top span { word-break: break-word; } .hb-top b { color: #1f2340; }
    .hb-track { height: 10px; background: #eef0f7; border-radius: 99px; overflow: hidden; }
    .hb-fill { height: 100%; border-radius: 99px; transform-origin: left; animation: growx .9s ease-out; }
    .location-chart-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 18px; }
    .location-total { display: grid; gap: 16px; }
    .location-total-row { display: grid; grid-template-columns: 90px minmax(80px, 1fr) 72px; gap: 10px; align-items: center; font-size: 14px; }
    .location-total-row strong { text-align: right; color: #1f2340; }
    .location-total-track { height: 18px; background: #eef0f7; border-radius: 99px; overflow: hidden; }
    .location-total-fill { height: 100%; border-radius: 99px; min-width: 0; transform-origin: left; animation: growx .9s ease-out; }
    .location-protocol-list { display: grid; gap: 12px; }
    .location-protocol-item { display: grid; grid-template-columns: minmax(90px, 1fr) minmax(90px, 2fr) 58px; gap: 10px; align-items: center; font-size: 13px; }
    .location-protocol-name { overflow-wrap: anywhere; color: #55597a; }
    .location-protocol-track { height: 12px; background: #eef0f7; border-radius: 99px; overflow: hidden; }
    .location-protocol-fill { height: 100%; border-radius: 99px; transform-origin: left; animation: growx .9s ease-out; }
    .location-protocol-value { text-align: right; font-weight: 600; color: #1f2340; }
    .chart-subtitle { margin: -6px 0 14px; color: #8a90a8; font-size: 12.5px; }
    .nd { max-width: 380px; white-space: pre-line; word-break: break-word; color: #2d3250; }
    .gc-b.one { width: 36px; }
    @keyframes growx { from { transform: scaleX(0); } }
    @keyframes growy { from { transform: scaleY(0); } }
    @keyframes spin { from { transform: rotate(-90deg); opacity: 0; } }
    @media (max-width: 480px) { .grid2 { grid-template-columns: 1fr; } }
  </style>
</head>
<body>
  <div class="container">
    <div class="container-card">
      <?php require __DIR__ . '/sidebar.php'; ?>

      <div class="dash">
        <div class="head-row">
        <h1 class="heading-text">Thống kê MTC</h1>
          <button type="button" class="btn-add" onclick="openAdd()">+ Thêm số liệu</button>
        </div>

        <form method="GET" class="filter">
          <label>Từ ngày<input type="date" name="tu" value="<?= h($tu) ?>"></label>
          <label>Đến ngày<input type="date" name="den" value="<?= h($den) ?>"></label>
          <button type="submit" class="btn-f">Lọc</button>
          <a href="muc_tieu_chung.php" class="btn-f ghost">Bỏ lọc</a>
          <span class="filter-info"><?= ($tu || $den) ? 'Đang xem: ' . ($tu ? date('d/m/Y', strtotime($tu)) : '...') . ' → ' . ($den ? date('d/m/Y', strtotime($den)) : '...') : 'Đang xem toàn bộ thời gian' ?></span>
        </form>

        <section class="kpis">
          <div class="kpi" style="--c:#4F29F0"><b><?= count($agg) ?></b><span>Số giao thức</span></div>
          <div class="kpi" style="--c:#2457c5"><b><?= $N ?></b><span>Tổng file nhận</span></div>
          <div class="kpi" style="--c:#0f9d6b"><b><?= number_format($byAddress['Đà Nẵng']) ?></b><span>Đà Nẵng</span></div>
          <div class="kpi" style="--c:#d19a00"><b><?= number_format($byAddress['TPHCM']) ?></b><span>TPHCM</span></div>
          <div class="kpi" style="--c:#0f9d6b"><b><?= count($byDay) ? count(array_unique(array_column($rows, 'ngay'))) : 0 ?></b><span>Số ngày có số liệu</span></div>
          <div class="kpi" style="--c:#d19a00"><b style="font-size:20px"><?= $top ? h($top['ten']) : '—' ?></b><span>Nhiều nhất<?= $top ? ' (' . $top['n'] . ' file)' : '' ?></span></div>
        </section>

        <section class="card">
          <h3>So sánh tổng số file theo địa điểm</h3>
          <p class="chart-subtitle">Tổng số file được cộng từ các giao thức trong khoảng ngày đang lọc.</p>
          <div class="location-total">
            <?php foreach ($addresses as $addr): ?>
              <?php $color = $addr === 'Đà Nẵng' ? '#0f9d6b' : '#d19a00'; ?>
              <div class="location-total-row">
                <span><?= h($addr) ?></span>
                <div class="location-total-track"><div class="location-total-fill" style="width:<?= $maxAddress ? round($byAddress[$addr] / $maxAddress * 100, 2) : 0 ?>%;background:<?= $color ?>"></div></div>
                <strong><?= number_format($byAddress[$addr]) ?> file</strong>
              </div>
            <?php endforeach; ?>
          </div>
        </section>

        <div class="location-chart-grid">
          <?php foreach ($addresses as $addr): ?>
            <?php $color = $addr === 'Đà Nẵng' ? '#0f9d6b' : '#d19a00'; ?>
            <section class="card">
              <h3>Thống kê riêng <?= h($addr) ?></h3>
              <p class="chart-subtitle">Tổng: <strong><?= number_format($byAddress[$addr]) ?> file</strong> · Phân tích theo từng giao thức</p>
              <?php if (!$byAddressProtocol[$addr]): ?>
                <div class="none">Chưa có dữ liệu cho <?= h($addr) ?> trong khoảng ngày này</div>
              <?php else: ?>
                <div class="location-protocol-list">
                  <?php foreach ($byAddressProtocol[$addr] as $protocol): ?>
                    <div class="location-protocol-item">
                      <span class="location-protocol-name" title="<?= h($protocol['ten']) ?>"><?= h($protocol['ten']) ?></span>
                      <div class="location-protocol-track"><div class="location-protocol-fill" style="width:<?= round($protocol['n'] / $maxAddressProtocol[$addr] * 100, 2) ?>%;background:<?= $color ?>"></div></div>
                      <span class="location-protocol-value"><?= number_format($protocol['n']) ?></span>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
            </section>
          <?php endforeach; ?>
        </div>

        

        <section class="card">
          <h3>File nhận theo ngày (tối đa 10 ngày gần nhất có số liệu)</h3>
          <?php if (!$byDay): ?><div class="none">Chưa có dữ liệu trong khoảng này</div><?php else: ?>
          <div class="gc">
            <?php foreach ($byDay as $d => $n): ?>
              <div class="gc-g">
                <div class="gc-bars"><div class="gc-b one"><b><?= $n ?></b><div class="bar" style="height:<?= max(2, round($n / $maxDay * 100, 2)) ?>%;background:linear-gradient(180deg,#7c6cff,#4F29F0)"></div></div></div>
                <div class="gc-lbl"><?= date('d/m', strtotime($d)) ?></div>
              </div>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
        </section>

        <section class="card">
          <h3>Số liệu và nội dung theo ngày</h3>
          <div class="table-wrap">
            <table class="dm-table">
              <thead><tr><th>Ngày</th><th>Địa chỉ</th><th>Giao thức</th><th class="num">Số lượng file</th><th>Nội dung (đưa vào báo cáo ngày, mục 2)</th><th>Thao tác</th></tr></thead>
              <tbody>
              <?php foreach ($rows as $r): ?>
                <tr>
                  <td><?= date('d/m/Y', strtotime($r['ngay'])) ?></td>
                  <td><?= h($r['dia_chi'] ?? 'Chưa phân loại') ?></td>
                  <td><strong><?= h($r['giao_thuc']) ?></strong></td>
                  <td class="num"><?= $r['so_luong'] ?></td>
                  <td class="nd"><?= $r['noi_dung'] !== null && $r['noi_dung'] !== '' ? h($r['noi_dung']) : '<span style="color:#a3a8bc">—</span>' ?></td>
                  <td><div class="t-act">
                    <button type="button" class="b-edit" data-row="<?= h(json_encode($r, JSON_UNESCAPED_UNICODE)) ?>" onclick="openEdit(this)">Sửa</button>
                    <form method="POST" onsubmit="return confirm('Xóa dòng số liệu này?')" style="margin:0"><?= auth_csrf_field() ?>
                      <input type="hidden" name="action" value="delete"><input type="hidden" name="row_id" value="<?= (int)$r['id'] ?>">
                      <button type="submit" class="b-del">Xóa</button>
                    </form>
                  </div></td>
                </tr>
              <?php endforeach; ?>
              <?php if (!$rows): ?><tr><td colspan="6" class="none">Chưa có số liệu. Bấm “+ Thêm số liệu” để bắt đầu.</td></tr><?php endif; ?>
              </tbody>
            </table>
          </div>
          <p class="note" style="margin-top:10px">Tên giao thức tự nhập (gợi ý theo các tên đã dùng). Phần nội dung viết sau khi thống kê, ví dụ đã giải mã ra nội dung gì, sẽ được đưa vào Báo cáo ngày, mục “2. Giải mã dữ liệu”.</p>
        </section>
      </div>

      <div id="dmModal" class="modal">
        <div class="modal-content">
          <span class="close-btn" onclick="closeDm()">&times;</span>
          <h2 id="dmTitle" style="font-size:1.3rem">Thêm số liệu</h2>
          <form id="dmForm" method="POST" class="grid-form"><?= auth_csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="row_id">
            <div class="form-group"><label for="dm-ngay">Ngày:</label><input type="date" id="dm-ngay" name="ngay" required></div>
            <div class="form-group"><label for="dm-dia-chi">Địa chỉ:</label><select id="dm-dia-chi" name="dia_chi" required><option value="Đà Nẵng">Đà Nẵng</option><option value="TPHCM">TPHCM</option></select></div>
            <div class="form-group"><label for="dm-gt">Giao thức:</label><input type="text" id="dm-gt" name="giao_thuc" list="dm-names" maxlength="100" placeholder="Nhập tên giao thức" required></div>
            <datalist id="dm-names"><?php foreach ($names as $n): ?><option value="<?= h($n) ?>"><?php endforeach; ?></datalist>
            <div class="form-group full-width"><label for="dm-sl">Số lượng file nhận:</label><input type="number" min="0" id="dm-sl" name="so_luong" value="0" required></div>
            <div class="form-group full-width"><label for="dm-nd">Nội dung (viết sau khi thống kê, ví dụ đã giải mã ra nội dung gì):</label><textarea id="dm-nd" name="noi_dung" rows="4"></textarea></div>
            <button class="add-task-btn full-width" type="submit">Lưu</button>
          </form>
        </div>
      </div>
    </div>
  </div>

  <script>
    var dmModal = document.getElementById('dmModal'), dmForm = document.getElementById('dmForm');
    function closeDm() { dmModal.style.display = 'none'; }
    function today() { var d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
    function openAdd() {
      dmForm.reset(); dmForm.elements['row_id'].value = ''; dmForm.elements['ngay'].value = today();
      document.getElementById('dmTitle').textContent = 'Thêm số liệu'; dmModal.style.display = 'block';
    }
    function openEdit(btn) {
      var d = JSON.parse(btn.getAttribute('data-row')); dmForm.reset();
      dmForm.elements['row_id'].value = d.id; dmForm.elements['ngay'].value = d.ngay; dmForm.elements['dia_chi'].value = d.dia_chi || 'Đà Nẵng'; dmForm.elements['giao_thuc'].value = d.giao_thuc;
      dmForm.elements['so_luong'].value = d.so_luong; dmForm.elements['noi_dung'].value = d.noi_dung || '';
      document.getElementById('dmTitle').textContent = 'Sửa số liệu ' + d.giao_thuc; dmModal.style.display = 'block';
    }
    window.addEventListener('click', function(e) { if (e.target === dmModal) closeDm(); });
  </script>
</body>
</html>
