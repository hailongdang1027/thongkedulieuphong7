<?php
require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/auth.php';
auth_require_login();

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// Tự tạo bảng nhật ký công tác
$conn->query("CREATE TABLE IF NOT EXISTS nhat_ky_cong_tac (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    nguoi_ghi VARCHAR(120) NOT NULL,
    thoi_gian DATETIME NOT NULL,
    noi_dung TEXT NOT NULL,
    tags TEXT NULL,
    hidden_tags TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_tg (thoi_gian),
    KEY idx_nguoi (nguoi_ghi)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

function nk_clean_tag(string $t): string {
    $t = trim(ltrim($t, '#'));
    $t = mb_strtolower($t, 'UTF-8');
    $t = preg_replace('/\s+/u', '_', $t);
    $t = preg_replace('/[^\p{L}\p{N}_\-]/u', '', $t);
    return trim((string)$t, '_-');
}

function nk_parse_list(?string $csv): array {
    if (!$csv) return [];
    $out = [];
    foreach (explode(',', $csv) as $item) {
        $c = nk_clean_tag($item);
        if ($c !== '' && !in_array($c, $out, true)) $out[] = $c;
    }
    return $out;
}

function nk_auto_tags(string $text, array $hidden = []): array {
    $lower = mb_strtolower($text, 'UTF-8');
    $tags = [];

    // 1) Tag do người dùng gõ trực tiếp dạng #ten_tag
    if (preg_match_all('/#([\p{L}\p{N}_\-]+)/u', $text, $m)) {
        foreach ($m[1] as $raw) {
            $c = nk_clean_tag($raw);
            if ($c !== '' && !in_array($c, $tags, true)) $tags[] = $c;
        }
    }

    // 2) Tag tự động theo từ khóa nghiệp vụ
    $rules = [
        'điện_mật'        => ['điện mật', 'thám mã', 'bức điện', 'qdc', 'bk3', 'bk5', 'điện báo'],
        'giải_mã'         => ['giải mã', 'mật khẩu', 'mã hóa', 'a01', 'password'],
        'mục_tiêu_chung'  => ['mục tiêu chung', 'mtc', 'giao thức'],
        'văn_bản'         => ['công văn', 'văn bản', 'cv ', 'lấy số', 'phúc đáp', 'tờ trình', 'báo cáo'],
        'báo_cáo'         => ['báo cáo ngày', 'báo cáo tuần', 'báo cáo định kỳ', 'tổng hợp báo cáo'],
        'vướng_mắc'       => ['vướng mắc', 'khó khăn', 'chưa xong', 'bị chặn', 'lỗi', 'tồn đọng', 'chậm', 'chờ phản hồi'],
        'họp'             => ['họp', 'giao ban', 'trao đổi', 'làm việc với', 'phối hợp'],
        'kỹ_thuật'        => ['kỹ thuật', 'phần mềm', 'máy chủ', 'an ninh an toàn', 'hệ thống', 'cài đặt'],
        'phòng_4'         => ['phòng 4', 'p4'],
        'phòng_5'         => ['phòng 5', 'p5'],
        'nvcb'            => ['nvcb', 'nghiệp vụ cơ bản'],
        'đoàn_hội'        => ['đoàn', 'hội', 'phong trào'],
        'kế_hoạch'        => ['kế hoạch', 'dự kiến', 'tiếp theo', 'tuần tới', 'nhiệm vụ'],
    ];

    foreach ($rules as $tag => $keywords) {
        foreach ($keywords as $kw) {
            if (mb_strpos($lower, $kw, 0, 'UTF-8') !== false) {
                if (!in_array($tag, $tags, true)) $tags[] = $tag;
                break;
            }
        }
    }

    $hiddenNorm = array_map('nk_clean_tag', $hidden);
    return array_values(array_filter($tags, static fn($t) => !in_array($t, $hiddenNorm, true)));
}

$curUser = auth_current_username() ?: 'Cán bộ';
$flashOk = '';
$flashErr = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save_log') {
        $editId = ctype_digit((string)($_POST['edit_id'] ?? '')) ? (int)$_POST['edit_id'] : 0;
        $noiDung = trim((string)($_POST['noi_dung'] ?? ''));
        $hiddenInput = nk_parse_list((string)($_POST['hidden_tags'] ?? ''));
        $manualTags = nk_parse_list((string)($_POST['manual_tags'] ?? ''));

        if ($noiDung === '') {
            $flashErr = 'Vui lòng nhập nội dung nhật ký trước khi lưu.';
        } else {
            $auto = nk_auto_tags($noiDung, $hiddenInput);
            foreach ($manualTags as $mt) {
                if (!in_array($mt, $auto, true) && !in_array($mt, $hiddenInput, true)) $auto[] = $mt;
            }
            $tagStr = implode(',', $auto);
            $hiddenStr = implode(',', $hiddenInput);

            if ($editId > 0) {
                $st = $conn->prepare("UPDATE nhat_ky_cong_tac SET noi_dung=?, tags=?, hidden_tags=? WHERE id=?");
                $st->bind_param('sssi', $noiDung, $tagStr, $hiddenStr, $editId);
                $st->execute();
                $st->close();
                header('Location: nhat_ky.php?msg=updated');
                exit;
            } else {
                $nowStr = date('Y-m-d H:i:s');
                $st = $conn->prepare("INSERT INTO nhat_ky_cong_tac (nguoi_ghi, thoi_gian, noi_dung, tags, hidden_tags) VALUES (?, ?, ?, ?, ?)");
                $st->bind_param('sssss', $curUser, $nowStr, $noiDung, $tagStr, $hiddenStr);
                $st->execute();
                $st->close();
                header('Location: nhat_ky.php?msg=added');
                exit;
            }
        }
    } elseif ($action === 'remove_tag') {
        $id = ctype_digit((string)($_POST['id'] ?? '')) ? (int)$_POST['id'] : 0;
        $tagRm = nk_clean_tag((string)($_POST['tag'] ?? ''));
        if ($id > 0 && $tagRm !== '') {
            $st = $conn->prepare("SELECT tags, hidden_tags FROM nhat_ky_cong_tac WHERE id=? LIMIT 1");
            $st->bind_param('i', $id);
            $st->execute();
            $row = $st->get_result()->fetch_assoc();
            $st->close();
            if ($row) {
                $tags = array_values(array_filter(nk_parse_list($row['tags']), static fn($t) => $t !== $tagRm));
                $hidden = nk_parse_list($row['hidden_tags']);
                if (!in_array($tagRm, $hidden, true)) $hidden[] = $tagRm;
                $tStr = implode(',', $tags);
                $hStr = implode(',', $hidden);
                $stU = $conn->prepare("UPDATE nhat_ky_cong_tac SET tags=?, hidden_tags=? WHERE id=?");
                $stU->bind_param('ssi', $tStr, $hStr, $id);
                $stU->execute();
                $stU->close();
            }
        }
        $ret = trim((string)($_POST['return_q'] ?? ''));
        header('Location: nhat_ky.php' . ($ret !== '' ? '?q=' . rawurlencode($ret) : ''));
        exit;
    } elseif ($action === 'delete_log') {
        $delId = ctype_digit((string)($_POST['delete_id'] ?? '')) ? (int)$_POST['delete_id'] : 0;
        if ($delId > 0) {
            $stD = $conn->prepare("DELETE FROM nhat_ky_cong_tac WHERE id=?");
            $stD->bind_param('i', $delId);
            $stD->execute();
            $stD->close();
            header('Location: nhat_ky.php?msg=deleted');
            exit;
        }
    } elseif ($action === 'reindex') {
        $res = $conn->query("SELECT id, noi_dung, hidden_tags FROM nhat_ky_cong_tac");
        $count = 0;
        if ($res) {
            $stU = $conn->prepare("UPDATE nhat_ky_cong_tac SET tags=? WHERE id=?");
            while ($r = $res->fetch_assoc()) {
                $rebuilt = nk_auto_tags((string)$r['noi_dung'], nk_parse_list($r['hidden_tags']));
                $tStr = implode(',', $rebuilt);
                $rid = (int)$r['id'];
                $stU->bind_param('si', $tStr, $rid);
                $stU->execute();
                $count++;
            }
            $stU->close();
        }
        header('Location: nhat_ky.php?msg=reindexed&n=' . $count);
        exit;
    }
}

$msg = (string)($_GET['msg'] ?? '');
if ($msg === 'added') $flashOk = 'Đã lưu nhật ký công tác.';
if ($msg === 'updated') $flashOk = 'Đã cập nhật nhật ký công tác.';
if ($msg === 'deleted') $flashOk = 'Đã xóa bản ghi nhật ký.';
if ($msg === 'reindexed') $flashOk = 'Đã lập lại chỉ mục tag cho ' . (int)($_GET['n'] ?? 0) . ' bản ghi.';

// Đếm tổng bản ghi của người dùng hiện tại + thống kê tag giao thoa (xuất hiện >= 2 lần)
$stMy = $conn->prepare("SELECT COUNT(*) AS cnt FROM nhat_ky_cong_tac WHERE nguoi_ghi = ?");
$stMy->bind_param('s', $curUser);
$stMy->execute();
$myCount = (int)($stMy->get_result()->fetch_assoc()['cnt'] ?? 0);
$stMy->close();

$tagFreq = [];
$resAllTags = $conn->query("SELECT tags FROM nhat_ky_cong_tac");
if ($resAllTags) {
    while ($rt = $resAllTags->fetch_assoc()) {
        foreach (nk_parse_list($rt['tags']) as $tg) {
            $tagFreq[$tg] = ($tagFreq[$tg] ?? 0) + 1;
        }
    }
}

// Bản ghi đang sửa
$editRow = null;
if (isset($_GET['edit']) && ctype_digit((string)$_GET['edit'])) {
    $eId = (int)$_GET['edit'];
    $stE = $conn->prepare("SELECT * FROM nhat_ky_cong_tac WHERE id=? LIMIT 1");
    $stE->bind_param('i', $eId);
    $stE->execute();
    $editRow = $stE->get_result()->fetch_assoc() ?: null;
    $stE->close();
}

// Xử lý truy vấn "Tra cứu tổng hợp" thông minh tiếng Việt
$q = trim((string)($_GET['q'] ?? ''));
$qLower = mb_strtolower($q, 'UTF-8');
$groupByTag = false;
$limit = 100;
$where = [];
$params = [];
$types = '';
$queryNote = '';

if ($q !== '') {
    $now = new DateTimeImmutable('today');
    if (mb_strpos($qLower, '5 việc gần nhất', 0, 'UTF-8') !== false) {
        $limit = 5;
        $queryNote = 'Hiển thị 5 bản ghi gần nhất';
    } elseif (mb_strpos($qLower, 'tuần này', 0, 'UTF-8') !== false) {
        $mon = $now->modify('monday this week')->format('Y-m-d 00:00:00');
        $sun = $now->modify('sunday this week')->format('Y-m-d 23:59:59');
        $where[] = "thoi_gian BETWEEN ? AND ?";
        $params[] = $mon; $params[] = $sun; $types .= 'ss';
        $queryNote = 'Công việc trong tuần này (' . date('d/m', strtotime($mon)) . ' – ' . date('d/m/Y', strtotime($sun)) . ')';
    } elseif (mb_strpos($qLower, 'tuần trước', 0, 'UTF-8') !== false) {
        $mon = $now->modify('monday last week')->format('Y-m-d 00:00:00');
        $sun = $now->modify('sunday last week')->format('Y-m-d 23:59:59');
        $where[] = "thoi_gian BETWEEN ? AND ?";
        $params[] = $mon; $params[] = $sun; $types .= 'ss';
        $queryNote = 'Công việc tuần trước (' . date('d/m', strtotime($mon)) . ' – ' . date('d/m/Y', strtotime($sun)) . ')';
    } elseif (mb_strpos($qLower, '30 ngày', 0, 'UTF-8') !== false) {
        $from = $now->modify('-30 days')->format('Y-m-d 00:00:00');
        $where[] = "thoi_gian >= ?";
        $params[] = $from; $types .= 's';
        $queryNote = 'Trong 30 ngày qua';
    }

    if (mb_strpos($qLower, 'theo chủ đề', 0, 'UTF-8') !== false) {
        $groupByTag = true;
        $queryNote .= ($queryNote !== '' ? ' · ' : '') . 'Nhóm theo chủ đề (tag)';
    }

    if (mb_strpos($qLower, 'vướng mắc', 0, 'UTF-8') !== false) {
        $where[] = "(tags LIKE '%vướng_mắc%' OR noi_dung LIKE '%vướng mắc%' OR noi_dung LIKE '%khó khăn%' OR noi_dung LIKE '%lỗi%' OR noi_dung LIKE '%tồn đọng%')";
    } elseif (mb_strpos($qLower, 'văn bản', 0, 'UTF-8') !== false || mb_strpos($qLower, 'công văn', 0, 'UTF-8') !== false) {
        $where[] = "(tags LIKE '%văn_bản%' OR noi_dung LIKE '%văn bản%' OR noi_dung LIKE '%công văn%' OR noi_dung LIKE '%báo cáo%')";
    } elseif ($queryNote === '') {
        // Tìm kiếm theo tag hoặc từ khóa tự do
        $kw = ltrim($q, '#');
        $like = '%' . $kw . '%';
        $where[] = "(noi_dung LIKE ? OR tags LIKE ? OR nguoi_ghi LIKE ?)";
        $params[] = $like; $params[] = '%' . nk_clean_tag($kw) . '%'; $params[] = $like;
        $types .= 'sss';
    }
}

$sql = "SELECT * FROM nhat_ky_cong_tac" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY thoi_gian DESC, id DESC LIMIT " . (int)$limit;
$stList = $conn->prepare($sql);
if ($params) $stList->bind_param($types, ...$params);
$stList->execute();
$entries = $stList->get_result()->fetch_all(MYSQLI_ASSOC);
$stList->close();

$groupedEntries = [];
if ($groupByTag) {
    foreach ($entries as $e) {
        $tList = nk_parse_list($e['tags']);
        if (!$tList) {
            $groupedEntries['chưa_gắn_tag'][] = $e;
        } else {
            foreach ($tList as $tg) $groupedEntries[$tg][] = $e;
        }
    }
    ksort($groupedEntries);
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Nhật ký công tác - Quản lý giải mã</title>
  <link rel="stylesheet" href="style.css?v=<?= @filemtime(__DIR__ . '/style.css') ?>">
  <style>
    .nk-wrap { width: 100%; max-width: 100%; min-width: 0; text-align: left; display: flex; flex-direction: column; gap: 16px; }
    .nk-title { font-size: 1.35rem; font-weight: 700; color: #1f2340; letter-spacing: 0.01em; }
    .alert { padding: 10px 14px; border-radius: 9px; font-size: 14px; font-weight: 500; }
    .alert-ok { background: #dcf6ea; color: #0b7a53; border: 1px solid #a6e3c6; }
    .alert-err { background: #ffe5e6; color: #b42329; border: 1px solid #f5b8bc; }

    .nk-card { background: #fff; border: 1px solid #dde2f0; border-radius: 12px; padding: 18px 20px; box-shadow: 0 2px 8px rgba(30,40,80,0.05); }
    .nk-field label { display: block; font-size: 12.5px; font-weight: 600; color: #4f5976; margin-bottom: 6px; }
    .nk-field textarea {
      width: 100%; min-height: 150px; padding: 13px 14px; border: 1px solid #bcc6dd; border-radius: 8px;
      font: inherit; font-size: 14.5px; line-height: 1.55; color: #1f2340; resize: vertical; outline: none; transition: border-color .15s, box-shadow .15s;
    }
    .nk-field textarea:focus { border-color: #1665cc; box-shadow: 0 0 0 3px rgba(22,101,204,0.12); }

    .tag-preview { display: flex; flex-wrap: wrap; gap: 7px; align-items: center; margin-top: 10px; min-height: 24px; }
    .tag-chip {
      display: inline-flex; align-items: center; gap: 5px; padding: 3px 10px; border-radius: 99px;
      font-size: 12.5px; font-weight: 600; background: #e8f0fe; color: #1a56b8; border: 1px solid #c6dbfb;
      text-decoration: none; cursor: pointer;
    }
    .tag-chip.cross { background: #ffffff; color: #1f2340; border: 1.5px solid #8a95b3; }
    .tag-chip .x-btn { background: none; border: none; color: inherit; font-size: 14px; line-height: 1; cursor: pointer; padding: 0 1px; opacity: .7; }
    .tag-chip .x-btn:hover { opacity: 1; color: #c0262c; }

    .nk-actions { display: flex; gap: 10px; margin-top: 12px; align-items: stretch; }
    .btn-save-wide {
      flex: 1; padding: 10px 20px; background: #1463c6; color: #fff; border: none; border-radius: 7px;
      font: inherit; font-size: 14.5px; font-weight: 600; cursor: pointer; transition: .15s;
    }
    .btn-save-wide:hover { background: #104f9e; }
    .btn-clear {
      padding: 10px 20px; background: #fff; color: #36415c; border: 1px solid #c9d1e4; border-radius: 7px;
      font: inherit; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center;
    }
    .btn-clear:hover { background: #f2f4fa; }

    .nk-help { font-size: 12.5px; color: #5b6583; margin-top: 10px; line-height: 1.5; }
    .nk-meta-bar { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin-top: 8px; font-size: 13px; color: #4a5370; }
    .link-btn { background: none; border: none; color: #1665cc; font: inherit; font-weight: 600; cursor: pointer; padding: 0; text-decoration: underline; }

    .search-panel { background: #fff; border: 1px solid #dde2f0; border-radius: 12px; padding: 16px 20px; }
    .search-label { font-size: 12.5px; font-weight: 600; color: #4f5976; margin-bottom: 6px; display: block; }
    .search-row { display: flex; gap: 8px; align-items: center; }
    .search-input { position: relative; flex: 1; }
    .search-input input { width: 100%; padding: 9px 12px 9px 34px; border: 1px solid #c9d1e4; border-radius: 8px; font: inherit; font-size: 14px; outline: none; }
    .search-input input:focus { border-color: #1665cc; box-shadow: 0 0 0 3px rgba(22,101,204,0.1); }
    .search-input::before { content: "\1F50D"; position: absolute; left: 10px; top: 50%; transform: translateY(-50%); font-size: 13px; opacity: .55; pointer-events: none; }

    .suggest-row { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 11px; font-size: 13px; color: #5b6583; }
    .suggest-chip {
      display: inline-block; padding: 5px 12px; border-radius: 99px; background: #eef1f7; color: #2b344d;
      text-decoration: none; font-size: 13px; font-weight: 500; border: 1px solid #dce2f0; transition: .15s;
    }
    .suggest-chip:hover { background: #e1e8fa; border-color: #b7c8f0; color: #1655b5; }
    .suggest-chip.active { background: #1463c6; color: #fff; border-color: #1463c6; }

    .group-title { font-size: 14px; font-weight: 700; color: #1f2340; margin: 14px 0 8px; padding-bottom: 4px; border-bottom: 2px solid #e4e9f5; }
    .log-list { display: flex; flex-direction: column; gap: 10px; }
    .log-item { border: 1px solid #e2e7f4; border-radius: 10px; padding: 13px 15px; background: #fafbff; }
    .log-head { display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; margin-bottom: 6px; font-size: 12.5px; color: #64708f; }
    .log-author { font-weight: 700; color: #1f2340; }
    .log-body { font-size: 14.5px; line-height: 1.55; color: #1f2340; white-space: pre-wrap; word-break: break-word; }
    .log-tags { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 9px; }
    .log-acts { display: flex; gap: 8px; align-items: center; }
    .act-mini { font-size: 12px; font-weight: 600; color: #1a56b8; text-decoration: none; background: none; border: none; cursor: pointer; font-family: inherit; }
    .act-mini.del { color: #c0262c; }
    .empty-msg { text-align: center; padding: 24px; color: #7c86a3; font-style: italic; }
  </style>
</head>
<body>
  <div class="container">
    <div class="container-card">
      <?php require __DIR__ . '/sidebar.php'; ?>

      <div class="nk-wrap">
        <div class="nk-title">NHẬT KÝ CÔNG TÁC</div>

        <?php if ($flashOk !== ''): ?><div class="alert alert-ok"><?= h($flashOk) ?></div><?php endif; ?>
        <?php if ($flashErr !== ''): ?><div class="alert alert-err"><?= h($flashErr) ?></div><?php endif; ?>

        <section class="nk-card">
          <form method="POST" id="nkForm">
            <?= auth_csrf_field() ?>
            <input type="hidden" name="action" value="save_log">
            <input type="hidden" name="edit_id" value="<?= $editRow ? (int)$editRow['id'] : 0 ?>">
            <input type="hidden" name="hidden_tags" id="hiddenTagsInput" value="<?= h($editRow['hidden_tags'] ?? '') ?>">
            <input type="hidden" name="manual_tags" id="manualTagsInput" value="">

            <div class="nk-field">
              <label for="noiDung">Nội dung nhật ký</label>
              <textarea id="noiDung" name="noi_dung" placeholder="Nhập tự do: đã làm gì, với ai, kết quả, vướng mắc, việc tiếp theo..." required><?= h($editRow['noi_dung'] ?? '') ?></textarea>
            </div>

            <div class="tag-preview" id="tagPreview"></div>

            <div class="nk-actions">
              <button type="submit" class="btn-save-wide"><?= $editRow ? 'Cập nhật' : 'Lưu' ?></button>
              <?php if ($editRow): ?>
                <a class="btn-clear" href="nhat_ky.php">Hủy sửa</a>
              <?php else: ?>
                <button type="button" class="btn-clear" onclick="clearLogForm()">Xóa</button>
              <?php endif; ?>
            </div>
          </form>
          <div class="nk-meta-bar">
            <span><?= $myCount ?> bản ghi của bạn</span>
            <span>·</span>
            <form method="POST" style="display:inline">
              <?= auth_csrf_field() ?>
              <input type="hidden" name="action" value="reindex">
              <button type="submit" class="link-btn">Lập lại chỉ mục</button>
            </form>
          </div>
        </section>

        <section class="search-panel">
          <form method="GET" action="nhat_ky.php">
            <label class="search-label" for="searchQ">Tra cứu tổng hợp</label>
            <div class="search-row">
              <div class="search-input">
                <input type="text" id="searchQ" name="q" value="<?= h($q) ?>" placeholder="Ví dụ: những việc đã làm tuần này">
              </div>
              <?php if ($q !== ''): ?>
                <a class="btn-clear" href="nhat_ky.php" style="padding:8px 14px">Xóa lọc</a>
              <?php endif; ?>
            </div>
          </form>
          <div class="suggest-row">
            <span>Gợi ý:</span>
            <?php
              $suggestions = [
                'việc tuần này',
                '5 việc gần nhất',
                'tổng hợp tuần trước theo chủ đề',
                'xử lý văn bản trong 30 ngày qua',
                'vướng mắc trong 30 ngày qua',
              ];
              foreach ($suggestions as $sg):
            ?>
              <a class="suggest-chip <?= $q === $sg ? 'active' : '' ?>" href="?q=<?= rawurlencode($sg) ?>"><?= h($sg) ?></a>
            <?php endforeach; ?>
          </div>
        </section>

        <section class="nk-card">
          <?php if ($queryNote !== ''): ?>
            <div style="font-size:13px;color:#4f5976;margin-bottom:10px">Kết quả: <strong><?= h($queryNote) ?></strong> (<?= count($entries) ?> bản ghi)</div>
          <?php endif; ?>

          <?php if (!$entries): ?>
            <div class="empty-msg">Chưa có bản ghi nhật ký nào<?= $q !== '' ? ' khớp với truy vấn "' . h($q) . '"' : '' ?>.</div>
          <?php elseif ($groupByTag): ?>
            <?php foreach ($groupedEntries as $tg => $items): ?>
              <div class="group-title">#<?= h($tg) ?> (<?= count($items) ?>)</div>
              <div class="log-list">
                <?php foreach ($items as $it):
                  $itTags = nk_parse_list($it['tags']);
                ?>
                  <div class="log-item">
                    <div class="log-head">
                      <span><span class="log-author"><?= h($it['nguoi_ghi']) ?></span> · <?= date('d/m/Y H:i', strtotime($it['thoi_gian'])) ?></span>
                      <span class="log-acts">
                        <a class="act-mini" href="?edit=<?= (int)$it['id'] ?>">Sửa</a>
                        <form method="POST" style="display:inline" onsubmit="return confirm('Xóa bản ghi nhật ký này?');">
                          <?= auth_csrf_field() ?>
                          <input type="hidden" name="action" value="delete_log">
                          <input type="hidden" name="delete_id" value="<?= (int)$it['id'] ?>">
                          <button type="submit" class="act-mini del">Xóa</button>
                        </form>
                      </span>
                    </div>
                    <div class="log-body"><?= h($it['noi_dung']) ?></div>
                    <?php if ($itTags): ?>
                      <div class="log-tags">
                        <?php foreach ($itTags as $t):
                          $isCross = (($tagFreq[$t] ?? 0) >= 2);
                        ?>
                          <span class="tag-chip <?= $isCross ? 'cross' : '' ?>">
                            <a href="?q=<?= rawurlencode('#' . $t) ?>" style="color:inherit;text-decoration:none">#<?= h($t) ?></a>
                            <form method="POST" style="display:inline;margin:0">
                              <?= auth_csrf_field() ?>
                              <input type="hidden" name="action" value="remove_tag">
                              <input type="hidden" name="id" value="<?= (int)$it['id'] ?>">
                              <input type="hidden" name="tag" value="<?= h($t) ?>">
                              <input type="hidden" name="return_q" value="<?= h($q) ?>">
                              <button type="submit" class="x-btn" title="Bỏ tag này">&times;</button>
                            </form>
                          </span>
                        <?php endforeach; ?>
                      </div>
                    <?php endif; ?>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php endforeach; ?>
          <?php else: ?>
            <div class="log-list">
              <?php foreach ($entries as $it):
                $itTags = nk_parse_list($it['tags']);
              ?>
                <div class="log-item">
                  <div class="log-head">
                    <span><span class="log-author"><?= h($it['nguoi_ghi']) ?></span> · <?= date('d/m/Y H:i', strtotime($it['thoi_gian'])) ?></span>
                    <span class="log-acts">
                      <a class="act-mini" href="?edit=<?= (int)$it['id'] ?>">Sửa</a>
                      <form method="POST" style="display:inline" onsubmit="return confirm('Xóa bản ghi nhật ký này?');">
                        <?= auth_csrf_field() ?>
                        <input type="hidden" name="action" value="delete_log">
                        <input type="hidden" name="delete_id" value="<?= (int)$it['id'] ?>">
                        <button type="submit" class="act-mini del">Xóa</button>
                      </form>
                    </span>
                  </div>
                  <div class="log-body"><?= h($it['noi_dung']) ?></div>
                  <?php if ($itTags): ?>
                    <div class="log-tags">
                      <?php foreach ($itTags as $t):
                        $isCross = (($tagFreq[$t] ?? 0) >= 2);
                      ?>
                        <span class="tag-chip <?= $isCross ? 'cross' : '' ?>" title="<?= $isCross ? 'Tag liên quan (xuất hiện ở nhiều bản ghi)' : 'Tag nội dung' ?>">
                          <a href="?q=<?= rawurlencode('#' . $t) ?>" style="color:inherit;text-decoration:none">#<?= h($t) ?></a>
                          <form method="POST" style="display:inline;margin:0">
                            <?= auth_csrf_field() ?>
                            <input type="hidden" name="action" value="remove_tag">
                            <input type="hidden" name="id" value="<?= (int)$it['id'] ?>">
                            <input type="hidden" name="tag" value="<?= h($t) ?>">
                            <input type="hidden" name="return_q" value="<?= h($q) ?>">
                            <button type="submit" class="x-btn" title="Bỏ tag này">&times;</button>
                          </form>
                        </span>
                      <?php endforeach; ?>
                    </div>
                  <?php endif; ?>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </section>
      </div>
    </div>
  </div>

  <script>
    (function () {
      var ta = document.getElementById('noiDung');
      var preview = document.getElementById('tagPreview');
      var hiddenEl = document.getElementById('hiddenTagsInput');
      var existingFreq = <?= json_encode($tagFreq, JSON_UNESCAPED_UNICODE) ?>;

      var rules = {
        'điện_mật': ['điện mật', 'thám mã', 'bức điện', 'qdc', 'bk3', 'bk5', 'điện báo'],
        'giải_mã': ['giải mã', 'mật khẩu', 'mã hóa', 'a01', 'password'],
        'mục_tiêu_chung': ['mục tiêu chung', 'mtc', 'giao thức'],
        'văn_bản': ['công văn', 'văn bản', 'cv ', 'lấy số', 'phúc đáp', 'tờ trình', 'báo cáo'],
        'báo_cáo': ['báo cáo ngày', 'báo cáo tuần', 'báo cáo định kỳ', 'tổng hợp báo cáo'],
        'vướng_mắc': ['vướng mắc', 'khó khăn', 'chưa xong', 'bị chặn', 'lỗi', 'tồn đọng', 'chậm', 'chờ phản hồi'],
        'họp': ['họp', 'giao ban', 'trao đổi', 'làm việc với', 'phối hợp'],
        'kỹ_thuật': ['kỹ thuật', 'phần mềm', 'máy chủ', 'an ninh an toàn', 'hệ thống', 'cài đặt'],
        'phòng_4': ['phòng 4', 'p4'],
        'phòng_5': ['phòng 5', 'p5'],
        'nvcb': ['nvcb', 'nghiệp vụ cơ bản'],
        'đoàn_hội': ['đoàn', 'hội', 'phong trào'],
        'kế_hoạch': ['kế hoạch', 'dự kiến', 'tiếp theo', 'tuần tới', 'nhiệm vụ']
      };

      function cleanTag(t) {
        return String(t || '').replace(/^#/, '').trim().toLowerCase().replace(/\s+/g, '_');
      }

      function getHidden() {
        return (hiddenEl.value || '').split(',').map(cleanTag).filter(Boolean);
      }

      function addHidden(tag) {
        var list = getHidden();
        if (list.indexOf(tag) === -1) list.push(tag);
        hiddenEl.value = list.join(',');
        renderPreview();
      }

      function detectTags(text) {
        var hidden = getHidden();
        var tags = [];
        var re = /#([\p{L}\p{N}_\-]+)/gu;
        var m;
        while ((m = re.exec(text)) !== null) {
          var ct = cleanTag(m[1]);
          if (ct && tags.indexOf(ct) === -1 && hidden.indexOf(ct) === -1) tags.push(ct);
        }
        var lower = text.toLowerCase();
        Object.keys(rules).forEach(function (tag) {
          if (hidden.indexOf(tag) !== -1 || tags.indexOf(tag) !== -1) return;
          for (var i = 0; i < rules[tag].length; i++) {
            if (lower.indexOf(rules[tag][i]) !== -1) {
              tags.push(tag);
              break;
            }
          }
        });
        return tags;
      }

      function renderPreview() {
        if (!ta || !preview) return;
        var tags = detectTags(ta.value || '');
        preview.innerHTML = '';
        tags.forEach(function (t) {
          var chip = document.createElement('span');
          chip.className = 'tag-chip' + ((existingFreq[t] || 0) >= 1 ? ' cross' : '');
          chip.textContent = '#' + t + ' ';
          var btn = document.createElement('button');
          btn.type = 'button';
          btn.className = 'x-btn';
          btn.innerHTML = '&times;';
          btn.title = 'Bỏ tag tự động này';
          btn.onclick = function () { addHidden(t); };
          chip.appendChild(btn);
          preview.appendChild(chip);
        });
      }

      window.clearLogForm = function () {
        if (!ta) return;
        ta.value = '';
        hiddenEl.value = '';
        renderPreview();
        ta.focus();
      };

      if (ta) {
        ta.addEventListener('input', renderPreview);
        ta.addEventListener('keydown', function (e) {
          if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
            e.preventDefault();
            document.getElementById('nkForm').submit();
          }
        });
        renderPreview();
      }
    })();
  </script>
</body>
</html>