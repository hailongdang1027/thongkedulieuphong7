<?php
// =====================================================================
// TAB "CÔNG VIỆC": Quản lý công việc cá nhân (tạo, lọc, theo dõi hạn,
// cập nhật trạng thái) theo giao diện Portal Workspace.
// Bảng `cong_viec` được tự động tạo ở lần mở trang đầu tiên.
// =====================================================================
require_once __DIR__ . '/auth.php';
auth_require_login();
require_once __DIR__ . '/db_connect.php';
$conn->set_charset('utf8mb4');

function cv_h($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function cv_ymd($v): string {
    $v = trim((string)$v);
    return (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v)) ? $v : '';
}

function cv_uuid_v4(): string {
    $data = random_bytes(16);
    $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
    $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

const CV_LOAI_CONG_VIEC = [
    'Công văn đi',
    'Công văn đến',
    'Kế hoạch công tác',
    'Báo cáo',
    'Nhiệm vụ giải mã',
    'Công việc cá nhân',
    'Khác',
];

const CV_TRANG_THAI = [
    'chua_bat_dau'  => ['label' => 'Chưa bắt đầu',  'dot' => '#2b4c9b'],
    'dang_xu_ly'    => ['label' => 'Đang xử lý',    'dot' => '#a16207'],
    'cho_phe_duyet' => ['label' => 'Chờ phê duyệt', 'dot' => '#5b5f8d'],
    'hoan_thanh'    => ['label' => 'Hoàn thành',    'dot' => '#15803d'],
    'da_huy'        => ['label' => 'Đã hủy',        'dot' => '#7c6f9f'],
];

// Tự động tạo bảng `cong_viec` nếu chưa có
$conn->query("CREATE TABLE IF NOT EXISTS cong_viec (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    ma_cong_viec VARCHAR(36) NOT NULL,
    ten_cong_viec VARCHAR(255) NOT NULL,
    loai_cong_viec VARCHAR(100) NOT NULL,
    trang_thai VARCHAR(30) NOT NULL DEFAULT 'chua_bat_dau',
    ngay_bat_dau DATE NULL,
    han_xu_ly DATE NULL,
    nguoi_tao VARCHAR(100) NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_nguoi_tao (nguoi_tao),
    KEY idx_trang_thai (trang_thai),
    KEY idx_han_xu_ly (han_xu_ly)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$currentUser = auth_current_username();
$errorMsg = '';

// ---- Xử lý thêm / sửa / đổi trạng thái / xóa ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $filterKeep = isset($_GET['trang_thai']) && isset(CV_TRANG_THAI[$_GET['trang_thai']]) ? ('?trang_thai=' . rawurlencode($_GET['trang_thai'])) : '';

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $stmt = $conn->prepare("DELETE FROM cong_viec WHERE id = ? AND nguoi_tao = ?");
            $stmt->bind_param('is', $id, $currentUser);
            $stmt->execute();
            $stmt->close();
        }
        header('Location: cong_viec.php' . $filterKeep);
        exit;
    }

    if ($action === 'update_status') {
        $id = (int)($_POST['id'] ?? 0);
        $status = (string)($_POST['trang_thai'] ?? '');
        if ($id > 0 && isset(CV_TRANG_THAI[$status])) {
            $stmt = $conn->prepare("UPDATE cong_viec SET trang_thai = ? WHERE id = ? AND nguoi_tao = ?");
            $stmt->bind_param('sis', $status, $id, $currentUser);
            $stmt->execute();
            $stmt->close();
        }
        header('Location: cong_viec.php' . $filterKeep);
        exit;
    }

    if ($action === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        $ten = mb_substr(trim((string)($_POST['ten_cong_viec'] ?? '')), 0, 255);
        $loai = mb_substr(trim((string)($_POST['loai_cong_viec'] ?? '')), 0, 100);
        $trangThai = (string)($_POST['trang_thai'] ?? 'chua_bat_dau');
        if (!isset(CV_TRANG_THAI[$trangThai])) {
            $trangThai = 'chua_bat_dau';
        }
        $ngayBatDau = cv_ymd($_POST['ngay_bat_dau'] ?? '');
        $hanXuLy = cv_ymd($_POST['han_xu_ly'] ?? '');
        $ngayBatDauDb = $ngayBatDau !== '' ? $ngayBatDau : null;
        $hanXuLyDb = $hanXuLy !== '' ? $hanXuLy : null;

        if ($ten === '' || $loai === '') {
            $errorMsg = 'Vui lòng nhập đầy đủ Tên công việc và Loại công việc.';
        } else {
            if ($id > 0) {
                $stmt = $conn->prepare("UPDATE cong_viec SET ten_cong_viec = ?, loai_cong_viec = ?, trang_thai = ?, ngay_bat_dau = ?, han_xu_ly = ? WHERE id = ? AND nguoi_tao = ?");
                $stmt->bind_param('sssssis', $ten, $loai, $trangThai, $ngayBatDauDb, $hanXuLyDb, $id, $currentUser);
                $stmt->execute();
                $stmt->close();
            } else {
                $ma = cv_uuid_v4();
                $stmt = $conn->prepare("INSERT INTO cong_viec (ma_cong_viec, ten_cong_viec, loai_cong_viec, trang_thai, ngay_bat_dau, han_xu_ly, nguoi_tao) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $stmt->bind_param('sssssss', $ma, $ten, $loai, $trangThai, $ngayBatDauDb, $hanXuLyDb, $currentUser);
                $stmt->execute();
                $stmt->close();
            }
            header('Location: cong_viec.php' . $filterKeep);
            exit;
        }
    }
}

// ---- Lấy danh sách công việc theo tài khoản hiện tại ----
$stmt = $conn->prepare("SELECT * FROM cong_viec WHERE nguoi_tao = ? ORDER BY created_at DESC, id DESC");
$stmt->bind_param('s', $currentUser);
$stmt->execute();
$allTasks = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
$conn->close();

$counts = array_fill_keys(array_keys(CV_TRANG_THAI), 0);
foreach ($allTasks as $t) {
    $st = $t['trang_thai'] ?? 'chua_bat_dau';
    if (isset($counts[$st])) {
        $counts[$st]++;
    }
}
$totalTasks = count($allTasks);

$activeFilter = (string)($_GET['trang_thai'] ?? 'all');
if ($activeFilter !== 'all' && !isset(CV_TRANG_THAI[$activeFilter])) {
    $activeFilter = 'all';
}

$filteredTasks = $activeFilter === 'all'
    ? $allTasks
    : array_values(array_filter($allTasks, static fn($t) => ($t['trang_thai'] ?? '') === $activeFilter));

$fmtDate = static function ($d): string {
    if (!$d || !strtotime((string)$d)) return '—';
    return date('j/n/Y', strtotime((string)$d));
};
$fmtTime = static function ($ts): string {
    if (!$ts || !strtotime((string)$ts)) return '';
    return date('H:i d-m', strtotime((string)$ts));
};
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Quản lý công việc - Quản lý giải mã</title>
  <link rel="stylesheet" href="style.css?v=<?= @filemtime(__DIR__ . '/style.css') ?>">
  <style>
    .tabs { display: flex; gap: 8px; margin-bottom: 24px; padding: 5px; background: #eef0fb; border-radius: 12px; flex-wrap: wrap; justify-content: center; }
    .tab { padding: 9px 22px; border-radius: 9px; text-decoration: none; color: #55597a; font-weight: 500; font-size: 15px; transition: .2s; }
    .tab:hover { color: #4F29F0; }
    .tab.active { background: #fff; color: #4F29F0; box-shadow: 0 2px 6px rgba(40,40,100,.12); }

    .ws-wrap { width: 100%; max-width: 980px; text-align: left; display: grid; gap: 20px; }

    /* Card Tình hình công việc */
    .ws-card { background: #fff; border: 1px solid #e2e5ef; border-radius: 14px; padding: 20px 24px; box-shadow: 0 2px 8px rgba(31, 35, 64, 0.05); }
    .ws-summary-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap; }
    .ws-summary-head h2 { font-size: 18px; font-weight: 700; color: #1f2340; margin: 0 0 4px; }
    .ws-summary-sub { font-size: 13.5px; color: #64748b; margin: 0; }
    .ws-open-link { font-size: 13.5px; font-weight: 600; color: #334155; text-decoration: none; white-space: nowrap; }
    .ws-open-link:hover { color: #1a73e8; text-decoration: underline; }

    .ws-status-rows { margin-top: 14px; display: grid; }
    .ws-status-row { display: flex; justify-content: space-between; align-items: center; padding: 11px 4px; border-bottom: 1px solid #eef1f6; font-size: 14.5px; color: #334155; }
    .ws-status-row:last-child { border-bottom: none; }
    .ws-status-label { display: inline-flex; align-items: center; gap: 10px; font-weight: 500; }
    .ws-dot { width: 9px; height: 9px; border-radius: 50%; display: inline-block; flex-shrink: 0; }
    .ws-status-count { font-weight: 700; color: #1f2340; font-size: 15px; }
    .ws-summary-foot { margin-top: 12px; font-size: 12.5px; color: #94a3b8; }

    /* Header Quản lý công việc */
    .ws-page-head { display: flex; justify-content: space-between; align-items: flex-end; gap: 14px; flex-wrap: wrap; margin-top: 4px; }
    .ws-page-head h2 { font-size: 24px; font-weight: 700; color: #1f2340; margin: 0 0 4px; }
    .ws-page-head p { font-size: 14px; color: #64748b; margin: 0; }
    .btn-create-main {
      display: inline-flex; align-items: center; gap: 8px;
      background: #475569; color: #fff; border: none; border-radius: 10px;
      padding: 11px 20px; font-family: inherit; font-size: 14.5px; font-weight: 600;
      cursor: pointer; transition: background .2s, transform .15s;
    }
    .btn-create-main:hover { background: #334155; transform: translateY(-1px); }

    /* Danh sách công việc */
    .ws-list-head { display: flex; justify-content: space-between; align-items: baseline; gap: 10px; flex-wrap: wrap; margin-bottom: 12px; }
    .ws-list-head h3 { font-size: 17px; font-weight: 700; color: #1f2340; margin: 0; }
    .ws-list-count { font-size: 13px; color: #64748b; }

    .ws-filter-tabs { display: flex; gap: 18px; overflow-x: auto; border-bottom: 2px solid #e5e7eb; padding-bottom: 2px; margin-bottom: 10px; }
    .ws-filter-tab {
      position: relative; display: inline-flex; align-items: center; gap: 6px;
      padding: 8px 2px 10px; text-decoration: none; font-size: 13.5px; font-weight: 500;
      color: #64748b; white-space: nowrap; transition: color .2s;
    }
    .ws-filter-tab:hover { color: #1f2340; }
    .ws-filter-tab.active { color: #1e293b; font-weight: 700; }
    .ws-filter-tab.active::after {
      content: ""; position: absolute; left: 0; right: 0; bottom: -2px; height: 2px; background: #1e293b; border-radius: 2px;
    }
    .ws-filter-num { font-size: 12.5px; color: #94a3b8; font-weight: 600; }
    .ws-filter-tab.active .ws-filter-num { color: #1e293b; }

    .ws-task-list { display: grid; }
    .ws-task-item {
      display: flex; justify-content: space-between; align-items: flex-start; gap: 16px;
      padding: 15px 4px; border-bottom: 1px solid #eef1f6;
    }
    .ws-task-item:last-child { border-bottom: none; }
    .ws-task-main { min-width: 0; flex: 1; }
    .ws-task-title { font-size: 15.5px; font-weight: 700; color: #1f2340; margin: 0 0 4px; word-break: break-word; }
    .ws-task-sub { font-size: 12.5px; color: #64748b; margin-bottom: 5px; word-break: break-all; }
    .ws-task-dates { display: flex; flex-wrap: wrap; gap: 16px; font-size: 13px; color: #475569; }

    .ws-task-side { display: flex; flex-direction: column; align-items: flex-end; gap: 8px; flex-shrink: 0; }
    .ws-task-time { font-size: 12px; color: #64748b; }

    .ws-task-actions { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; justify-content: flex-end; }
    .ws-inline-status {
      padding: 4px 8px; border: 1px solid #d1d5db; border-radius: 6px;
      font-family: inherit; font-size: 12px; color: #334155; background: #f8fafc; cursor: pointer;
    }
    .ws-act-btn {
      padding: 4px 10px; border-radius: 6px; font-family: inherit; font-size: 12px; font-weight: 600;
      cursor: pointer; border: 1px solid #cbd5e1; background: #fff; color: #334155; transition: .15s;
    }
    .ws-act-btn:hover { background: #f1f5f9; }
    .ws-act-del { border-color: #fecaca; color: #dc2626; }
    .ws-act-del:hover { background: #fef2f2; }

    .ws-bottom-add { text-align: center; padding-top: 14px; border-top: 1px solid #eef1f6; margin-top: 6px; }
    .ws-bottom-add button {
      background: none; border: none; color: #334155; font-family: inherit;
      font-size: 13.5px; font-weight: 600; cursor: pointer; padding: 6px 12px; border-radius: 8px;
    }
    .ws-bottom-add button:hover { background: #f1f5f9; color: #1a73e8; }

    .ws-empty { text-align: center; padding: 36px 16px; color: #94a3b8; font-size: 14px; }
    .ws-alert { background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; padding: 10px 14px; border-radius: 10px; font-size: 13.5px; }

    /* Modal Tạo công việc mới */
    .cv-modal {
      display: none; position: fixed; z-index: 50; left: 0; top: 0; width: 100%; height: 100%;
      overflow-y: auto; background: rgba(15, 23, 42, 0.48); padding: 24px 14px;
    }
    .cv-modal-card {
      background: #fff; max-width: 520px; width: 100%; margin: 2% auto;
      border-radius: 16px; padding: 26px 28px; box-shadow: 0 20px 45px rgba(15, 23, 42, 0.22);
      text-align: left; position: relative;
    }
    .cv-modal-eyebrow {
      display: inline-flex; align-items: center; gap: 7px;
      font-size: 11.5px; font-weight: 700; letter-spacing: .06em; color: #475569; text-transform: uppercase;
      margin-bottom: 6px;
    }
    .cv-modal-eyebrow::before { content: ""; width: 7px; height: 7px; border-radius: 50%; background: #475569; }
    .cv-modal-title { font-size: 22px; font-weight: 700; color: #1e293b; margin: 0 0 4px; }
    .cv-modal-sub { font-size: 13.5px; color: #64748b; margin: 0 0 18px; }
    .cv-modal-close {
      position: absolute; top: 18px; right: 20px; background: none; border: none;
      font-size: 24px; line-height: 1; color: #94a3b8; cursor: pointer;
    }
    .cv-modal-close:hover { color: #1e293b; }

    .cv-form { display: grid; gap: 15px; }
    .cv-field label { display: block; font-size: 13.5px; font-weight: 600; color: #1e293b; margin-bottom: 6px; }
    .cv-field label .req { color: #dc2626; }
    .cv-field input, .cv-field select {
      width: 100%; padding: 11px 13px; border: 1px solid #cbd5e1; border-radius: 10px;
      font-family: inherit; font-size: 14px; color: #0f172a; background: #fff;
      transition: border-color .15s, box-shadow .15s;
    }
    .cv-field input:focus, .cv-field select:focus {
      outline: none; border-color: #1a73e8; box-shadow: 0 0 0 3px rgba(26, 115, 232, 0.14);
    }

    .cv-modal-footer { display: flex; justify-content: flex-end; gap: 10px; margin-top: 8px; }
    .btn-cv-cancel {
      padding: 10px 20px; border-radius: 10px; border: 1px solid #e2e8f0; background: #f1f5f9;
      color: #334155; font-family: inherit; font-size: 14px; font-weight: 600; cursor: pointer;
    }
    .btn-cv-cancel:hover { background: #e2e8f0; }
    .btn-cv-submit {
      padding: 10px 22px; border-radius: 10px; border: none; background: #1a73e8;
      color: #fff; font-family: inherit; font-size: 14px; font-weight: 600; cursor: pointer;
    }
    .btn-cv-submit:hover { background: #1557b0; }

    @media (max-width: 600px) {
      .ws-task-item { flex-direction: column; }
      .ws-task-side { align-items: flex-start; width: 100%; }
      .ws-task-actions { justify-content: flex-start; }
      .cv-modal-card { padding: 20px 18px; }
    }
  </style>
</head>
<body>
  <div class="container">
    <div class="container-card">
      <?php require __DIR__ . '/sidebar.php'; ?>

      <div class="ws-wrap">
        <?php if ($errorMsg !== ''): ?>
          <div class="ws-alert"><?= cv_h($errorMsg) ?></div>
        <?php endif; ?>

        <!-- Khối Tình hình công việc -->
        <section class="ws-card">
          <div class="ws-summary-head">
            <div>
              <h2>Tình hình công việc</h2>
              <p class="ws-summary-sub">Số liệu tổng hợp từ danh sách công việc mà bạn được phép truy cập</p>
            </div>
            <a href="#danh-sach-cong-viec" class="ws-open-link">Mở danh sách &rarr;</a>
          </div>
          <div class="ws-status-rows">
            <?php foreach (CV_TRANG_THAI as $key => $info): ?>
              <div class="ws-status-row">
                <span class="ws-status-label">
                  <span class="ws-dot" style="background: <?= cv_h($info['dot']) ?>;"></span>
                  <?= cv_h($info['label']) ?>
                </span>
                <span class="ws-status-count"><?= (int)$counts[$key] ?></span>
              </div>
            <?php endforeach; ?>
          </div>
          <div class="ws-summary-foot">Số liệu được giới hạn theo quyền và phạm vi truy cập của tài khoản hiện tại.</div>
        </section>

        <!-- Tiêu đề Quản lý công việc + nút + Tạo công việc -->
        <div class="ws-page-head">
          <div>
            <h2>Quản lý công việc</h2>
            <p>Theo dõi, lọc và cập nhật trạng thái các nhiệm vụ của bạn.</p>
          </div>
          <button type="button" class="btn-create-main" onclick="openCreateTaskModal()">+ Tạo công việc</button>
        </div>

        <!-- Danh sách công việc -->
        <section class="ws-card" id="danh-sach-cong-viec">
          <div class="ws-list-head">
            <h3>Danh sách công việc</h3>
            <span class="ws-list-count"><?= count($filteredTasks) ?> công việc phù hợp</span>
          </div>

          <div class="ws-filter-tabs">
            <a class="ws-filter-tab <?= $activeFilter === 'all' ? 'active' : '' ?>" href="cong_viec.php">
              Tất cả <span class="ws-filter-num"><?= $totalTasks ?></span>
            </a>
            <?php foreach (CV_TRANG_THAI as $key => $info): ?>
              <a class="ws-filter-tab <?= $activeFilter === $key ? 'active' : '' ?>" href="cong_viec.php?trang_thai=<?= rawurlencode($key) ?>">
                <?= cv_h($info['label']) ?> <span class="ws-filter-num"><?= (int)$counts[$key] ?></span>
              </a>
            <?php endforeach; ?>
          </div>

          <div class="ws-task-list">
            <?php if (!$filteredTasks): ?>
              <div class="ws-empty">Chưa có công việc nào trong mục này. Nhấn "+ Tạo công việc" để bắt đầu.</div>
            <?php else: ?>
              <?php foreach ($filteredTasks as $task):
                $stKey = isset(CV_TRANG_THAI[$task['trang_thai'] ?? '']) ? $task['trang_thai'] : 'chua_bat_dau';
                $stInfo = CV_TRANG_THAI[$stKey];
                $editPayload = htmlspecialchars(json_encode([
                    'id' => (int)$task['id'],
                    'ten_cong_viec' => (string)$task['ten_cong_viec'],
                    'loai_cong_viec' => (string)$task['loai_cong_viec'],
                    'trang_thai' => $stKey,
                    'ngay_bat_dau' => (string)($task['ngay_bat_dau'] ?? ''),
                    'han_xu_ly' => (string)($task['han_xu_ly'] ?? ''),
                ], JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG), ENT_QUOTES, 'UTF-8');
                $actionUrl = 'cong_viec.php' . ($activeFilter !== 'all' ? '?trang_thai=' . rawurlencode($activeFilter) : '');
              ?>
                <article class="ws-task-item">
                  <div class="ws-task-main">
                    <h4 class="ws-task-title"><?= cv_h($task['ten_cong_viec']) ?></h4>
                    <div class="ws-task-sub">
                      <?= cv_h($task['ma_cong_viec']) ?> &middot; <?= cv_h($stInfo['label']) ?> &middot; <?= cv_h($task['loai_cong_viec']) ?>
                    </div>
                    <div class="ws-task-dates">
                      <span>Ngày bắt đầu: <strong><?= cv_h($fmtDate($task['ngay_bat_dau'] ?? '')) ?></strong></span>
                      <span>Hạn xử lý: <strong><?= cv_h($fmtDate($task['han_xu_ly'] ?? '')) ?></strong></span>
                    </div>
                  </div>
                  <div class="ws-task-side">
                    <span class="ws-task-time">&#128339; <?= cv_h($fmtTime($task['created_at'] ?? '')) ?></span>
                    <div class="ws-task-actions">
                      <form method="POST" action="<?= cv_h($actionUrl) ?>" style="margin:0;">
                        <?= auth_csrf_field() ?>
                        <input type="hidden" name="action" value="update_status">
                        <input type="hidden" name="id" value="<?= (int)$task['id'] ?>">
                        <select name="trang_thai" class="ws-inline-status" onchange="this.form.submit()" aria-label="Cập nhật trạng thái">
                          <?php foreach (CV_TRANG_THAI as $k => $v): ?>
                            <option value="<?= cv_h($k) ?>" <?= $stKey === $k ? 'selected' : '' ?>><?= cv_h($v['label']) ?></option>
                          <?php endforeach; ?>
                        </select>
                      </form>
                      <button type="button" class="ws-act-btn" onclick='openEditTaskModal(<?= $editPayload ?>)'>Sửa</button>
                      <form method="POST" action="<?= cv_h($actionUrl) ?>" style="margin:0;" onsubmit="return confirm('Bạn có chắc chắn muốn xóa công việc này?');">
                        <?= auth_csrf_field() ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= (int)$task['id'] ?>">
                        <button type="submit" class="ws-act-btn ws-act-del">Xóa</button>
                      </form>
                    </div>
                  </div>
                </article>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>

          <div class="ws-bottom-add">
            <button type="button" onclick="openCreateTaskModal()">+ Tạo công việc mới</button>
          </div>
        </section>
      </div>
    </div>
  </div>

  <!-- Modal Tạo / Sửa công việc -->
  <div id="createTaskModal" class="cv-modal" role="dialog" aria-modal="true" aria-labelledby="cvModalTitle">
    <div class="cv-modal-card">
      <button type="button" class="cv-modal-close" onclick="closeTaskModal()" aria-label="Đóng">&times;</button>
      <div class="cv-modal-eyebrow">PORTAL WORKSPACE</div>
      <h3 class="cv-modal-title" id="cvModalTitle">Tạo công việc mới</h3>
      <p class="cv-modal-sub">Tạo công việc cá nhân và tự theo dõi thời hạn của bạn.</p>

      <form id="cvTaskForm" method="POST" action="cong_viec.php<?= $activeFilter !== 'all' ? '?trang_thai=' . rawurlencode($activeFilter) : '' ?>" class="cv-form">
        <?= auth_csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" id="cv_id" value="">

        <div class="cv-field">
          <label for="cv_ten">Tên công việc <span class="req">*</span></label>
          <input type="text" id="cv_ten" name="ten_cong_viec" placeholder="Ví dụ: Rà soát kế hoạch công tác" required maxlength="255">
        </div>

        <div class="cv-field">
          <label for="cv_loai">Loại công việc <span class="req">*</span></label>
          <select id="cv_loai" name="loai_cong_viec" required>
            <option value="">-- Chọn loại công việc --</option>
            <?php foreach (CV_LOAI_CONG_VIEC as $loaiOpt): ?>
              <option value="<?= cv_h($loaiOpt) ?>"><?= cv_h($loaiOpt) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="cv-field" id="cv_status_group" style="display:none;">
          <label for="cv_trang_thai">Trạng thái</label>
          <select id="cv_trang_thai" name="trang_thai">
            <?php foreach (CV_TRANG_THAI as $k => $v): ?>
              <option value="<?= cv_h($k) ?>"><?= cv_h($v['label']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="cv-field">
          <label for="cv_ngay_bat_dau">Ngày bắt đầu</label>
          <input type="date" id="cv_ngay_bat_dau" name="ngay_bat_dau">
        </div>

        <div class="cv-field">
          <label for="cv_han_xu_ly">Hạn xử lý</label>
          <input type="date" id="cv_han_xu_ly" name="han_xu_ly">
        </div>

        <div class="cv-modal-footer">
          <button type="button" class="btn-cv-cancel" onclick="closeTaskModal()">Hủy</button>
          <button type="submit" class="btn-cv-submit" id="cvSubmitBtn">Tạo công việc</button>
        </div>
      </form>
    </div>
  </div>

  <script>
    const cvModal = document.getElementById('createTaskModal');
    const cvForm = document.getElementById('cvTaskForm');
    const cvModalTitle = document.getElementById('cvModalTitle');
    const cvSubmitBtn = document.getElementById('cvSubmitBtn');
    const cvStatusGroup = document.getElementById('cv_status_group');

    function openCreateTaskModal() {
      cvForm.reset();
      document.getElementById('cv_id').value = '';
      document.getElementById('cv_trang_thai').value = 'chua_bat_dau';
      cvStatusGroup.style.display = 'none';
      cvModalTitle.textContent = 'Tạo công việc mới';
      cvSubmitBtn.textContent = 'Tạo công việc';
      cvModal.style.display = 'block';
      document.getElementById('cv_ten').focus();
    }

    function openEditTaskModal(task) {
      cvForm.reset();
      document.getElementById('cv_id').value = task.id || '';
      document.getElementById('cv_ten').value = task.ten_cong_viec || '';
      const loaiSelect = document.getElementById('cv_loai');
      if (task.loai_cong_viec && ![...loaiSelect.options].some(o => o.value === task.loai_cong_viec)) {
        const opt = document.createElement('option');
        opt.value = task.loai_cong_viec;
        opt.textContent = task.loai_cong_viec;
        loaiSelect.appendChild(opt);
      }
      loaiSelect.value = task.loai_cong_viec || '';
      document.getElementById('cv_trang_thai').value = task.trang_thai || 'chua_bat_dau';
      document.getElementById('cv_ngay_bat_dau').value = task.ngay_bat_dau || '';
      document.getElementById('cv_han_xu_ly').value = task.han_xu_ly || '';
      cvStatusGroup.style.display = 'block';
      cvModalTitle.textContent = 'Cập nhật công việc';
      cvSubmitBtn.textContent = 'Lưu thay đổi';
      cvModal.style.display = 'block';
      document.getElementById('cv_ten').focus();
    }

    function closeTaskModal() {
      cvModal.style.display = 'none';
    }

    window.addEventListener('click', function (e) {
      if (e.target === cvModal) closeTaskModal();
    });

    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && cvModal.style.display === 'block') closeTaskModal();
    });
  </script>
</body>
</html>