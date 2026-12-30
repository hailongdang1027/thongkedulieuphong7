<?php
require_once __DIR__ . '/auth.php';
auth_require_login();
require_once __DIR__ . '/db_connect.php';
$conn->set_charset('utf8mb4');
function h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function ymd($v){ return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) ? $v : ''; }

// ---- Tự tạo / nâng cấp bảng `dien_mat_file` (mỗi dòng = số file nhận, giải mã của 1 điện mật trong 1 ngày) ----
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
  // Bảng bản trước chưa có cột ngày: thêm cột, lấy theo ngày tạo bản ghi
  $c = $conn->query("SHOW COLUMNS FROM dien_mat_file LIKE 'ngay'");
  if ($c && $c->num_rows === 0) {
    $conn->query("ALTER TABLE dien_mat_file ADD COLUMN ngay DATE NULL AFTER ten");
    $conn->query("UPDATE dien_mat_file SET ngay = DATE(created_at) WHERE ngay IS NULL");
    $conn->query("ALTER TABLE dien_mat_file MODIFY ngay DATE NOT NULL");
    $conn->query("ALTER TABLE dien_mat_file ADD KEY idx_ngay (ngay)");
  }
}

// ---- Thêm / sửa / xóa ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $act = $_POST['action'] ?? '';
  if ($act === 'delete') {
    $id = intval($_POST['row_id'] ?? 0);
    $s = $conn->prepare("DELETE FROM dien_mat_file WHERE id = ?"); $s->bind_param('i', $id); $s->execute();
  } elseif ($act === 'save') {
    $id   = intval($_POST['row_id'] ?? 0);
    $ten  = trim($_POST['ten'] ?? '');
    $ngay = ymd($_POST['ngay'] ?? '') ?: date('Y-m-d');
    $nhan = max(0, intval($_POST['so_nhan'] ?? 0));
    $giai = max(0, intval($_POST['so_giai_ma'] ?? 0)); // số giải mã trong ngày có thể gồm file nhận từ các ngày trước
    if ($ten !== '') {
      if ($id) {
        $s = $conn->prepare("UPDATE dien_mat_file SET ten=?, ngay=?, so_nhan=?, so_giai_ma=? WHERE id=?");
        $s->bind_param('ssiii', $ten, $ngay, $nhan, $giai, $id);
      } else {
        $s = $conn->prepare("INSERT INTO dien_mat_file (ten, ngay, so_nhan, so_giai_ma) VALUES (?,?,?,?)");
        $s->bind_param('ssii', $ten, $ngay, $nhan, $giai);
      }
      $s->execute();
    }
  }
  header('Location: dien_mat.php' . ($_SERVER['QUERY_STRING'] !== '' ? '?' . $_SERVER['QUERY_STRING'] : '')); exit;
}

// ---- Bộ lọc theo ngày + số liệu ----
$tu = ymd($_GET['tu'] ?? ''); $den = ymd($_GET['den'] ?? '');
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
$conn->close();
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Thống kê điện mật - Quản lý giải mã</title>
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
    @keyframes growy { from { transform: scaleY(0); } }
    @keyframes spin { from { transform: rotate(-90deg); opacity: 0; } }
    @media (max-width: 480px) { .grid2 { grid-template-columns: 1fr; } }
  </style>
</head>
<body>
  <div class="container">
    <div class="container-card">
      <h1 class="heading-text">Quản lý giải mã</h1>
      <nav class="tabs">
        <a class="tab" href="index.php">Giải mã mật khẩu</a>
        <a class="tab" href="cong_viec.php">Công việc</a>
        <a class="tab" href="bao_cao_ngay.php">Báo cáo ngày</a>
        <a class="tab active" href="dien_mat.php">Điện mật</a>
        <a class="tab" href="muc_tieu_chung.php">Mục tiêu chung</a>
        <a class="tab" href="cvkhbc.php" title="Kế hoạch – Báo cáo – Công văn">KH – BC – CV</a>
      </nav>

      <div class="dash">
        <div class="head-row">
          <h2>Thống kê điện mật</h2>
          <button type="button" class="btn-add" onclick="openAdd()">+ Thêm số liệu</button>
        </div>

        <form method="GET" class="filter">
          <label>Từ ngày<input type="date" name="tu" value="<?= h($tu) ?>"></label>
          <label>Đến ngày<input type="date" name="den" value="<?= h($den) ?>"></label>
          <button type="submit" class="btn-f">Lọc</button>
          <a href="dien_mat.php" class="btn-f ghost">Bỏ lọc</a>
          <span class="filter-info"><?= ($tu || $den) ? 'Đang xem: ' . ($tu ? date('d/m/Y', strtotime($tu)) : '...') . ' → ' . ($den ? date('d/m/Y', strtotime($den)) : '...') : 'Đang xem toàn bộ thời gian' ?></span>
        </form>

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
              <thead><tr><th>Ngày</th><th>Loại </th><th class="num">Nhận</th><th class="num">Đã giải mã</th><th>Thao tác</th></tr></thead>
              <tbody>
              <?php foreach ($rows as $r): ?>
                <tr>
                  <td><?= date('d/m/Y', strtotime($r['ngay'])) ?></td>
                  <td><strong><?= h($r['ten']) ?></strong></td>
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
              <?php if (!$rows): ?><tr><td colspan="5" class="none">Chưa có số liệu!</td></tr><?php endif; ?>
              </tbody>
            </table>
          </div>
        </section>
      </div>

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
            <div class="form-group"><label for="dm-nhan">Số lượng điện mật nhận:</label><input type="number" min="0" id="dm-nhan" name="so_nhan" value="0" required></div>
            <div class="form-group"><label for="dm-giai">Số lượng điện mật giải mã:</label><input type="number" min="0" id="dm-giai" name="so_giai_ma" value="0" required></div>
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
      document.getElementById('dmTitle').textContent = 'Thêm số liệu điện mật'; dmModal.style.display = 'block';
    }
    function openEdit(btn) {
      var d = JSON.parse(btn.getAttribute('data-row')); dmForm.reset();
      dmForm.elements['row_id'].value = d.id; dmForm.elements['ngay'].value = d.ngay; dmForm.elements['ten'].value = d.ten;
      dmForm.elements['so_nhan'].value = d.so_nhan; dmForm.elements['so_giai_ma'].value = d.so_giai_ma;
      document.getElementById('dmTitle').textContent = 'Sửa số liệu ' + d.ten; dmModal.style.display = 'block';
    }
    window.addEventListener('click', function(e) { if (e.target === dmModal) closeDm(); });
  </script>
</body>
</html>
