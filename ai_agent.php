<?php
require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/auth.php';
auth_require_login();

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function ai_table_exists(mysqli $conn, string $name): bool {
    $safe = $conn->real_escape_string($name);
    $res = $conn->query("SHOW TABLES LIKE '{$safe}'");
    return ($res && $res->num_rows > 0);
}

// Tự tạo bảng lịch sử hội thoại và cấu hình API tùy chọn
$conn->query("CREATE TABLE IF NOT EXISTS ai_agent_history (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    nguoi_dung VARCHAR(120) NOT NULL,
    role ENUM('user','assistant') NOT NULL,
    content LONGTEXT NOT NULL,
    mode VARCHAR(30) NOT NULL DEFAULT 'local',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_user (nguoi_dung, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$curUser = auth_current_username() ?: 'Cán bộ';
$today = date('Y-m-d');
$curYear = (int)date('Y');
$weekStart = (new DateTimeImmutable('today'))->modify('monday this week')->format('Y-m-d');
$weekEnd = (new DateTimeImmutable('today'))->modify('sunday this week')->format('Y-m-d');

// ---- Thu thập số liệu thực tế từ toàn bộ các phân hệ (chỉ đọc) ----
function ai_collect_snapshot(mysqli $conn, string $curUser, string $today, int $curYear, string $weekStart, string $weekEnd): array {
    $snap = [
        'ngay' => $today,
        'nam' => $curYear,
        'giai_ma' => ['tong' => 0, 'dang_xu_ly' => 0, 'tam_dung' => 0, 'dung' => 0, 'hoan_thanh' => 0, 'moi_hom_nay' => 0],
        'cong_viec' => ['tong' => 0, 'chua_xong' => 0, 'ds_chua_xong' => []],
        'dien_mat' => ['file_hom_nay' => 0, 'file_tuan_nay' => 0, 'yeu_cau_tong' => 0],
        'muc_tieu_chung' => ['file_hom_nay' => 0, 'tong' => 0],
        'cvkhbc' => ['tong' => 0],
        'so_cv_phong' => ['tong_nam' => 0, 'so_gan_nhat' => '', 'so_tiep_theo' => '01/' . $curYear . '-P7', 'gan_nhat' => []],
        'nhat_ky' => ['tong' => 0, 'tuan_nay' => 0, 'vuong_mac' => []],
    ];

    if (ai_table_exists($conn, 'testgiaima')) {
        if ($r = $conn->query("SELECT COUNT(*) c,
            SUM(CASE WHEN trang_thai='dang_xu_ly' THEN 1 ELSE 0 END) dxl,
            SUM(CASE WHEN trang_thai='tam_dung' THEN 1 ELSE 0 END) td,
            SUM(CASE WHEN trang_thai='dung' THEN 1 ELSE 0 END) d,
            SUM(CASE WHEN trang_thai='hoan_thanh' THEN 1 ELSE 0 END) ht
            FROM testgiaima")) {
            $row = $r->fetch_assoc() ?: [];
            $snap['giai_ma']['tong'] = (int)($row['c'] ?? 0);
            $snap['giai_ma']['dang_xu_ly'] = (int)($row['dxl'] ?? 0);
            $snap['giai_ma']['tam_dung'] = (int)($row['td'] ?? 0);
            $snap['giai_ma']['dung'] = (int)($row['d'] ?? 0);
            $snap['giai_ma']['hoan_thanh'] = (int)($row['ht'] ?? 0);
        }
        $st = $conn->prepare("SELECT COUNT(*) c FROM testgiaima WHERE DATE(COALESCE(NULLIF(ngay_nhan_yeu_cau,'0000-00-00'), created_at)) = ?");
        if ($st) {
            $st->bind_param('s', $today);
            $st->execute();
            $snap['giai_ma']['moi_hom_nay'] = (int)($st->get_result()->fetch_assoc()['c'] ?? 0);
            $st->close();
        }
    }

    if (ai_table_exists($conn, 'cong_viec')) {
        $st = $conn->prepare("SELECT COUNT(*) c FROM cong_viec WHERE nguoi_tao = ?");
        if ($st) {
            $st->bind_param('s', $curUser);
            $st->execute();
            $snap['cong_viec']['tong'] = (int)($st->get_result()->fetch_assoc()['c'] ?? 0);
            $st->close();
        }
        $st2 = $conn->prepare("SELECT tieu_de, trang_thai, han_hoan_thanh FROM cong_viec WHERE nguoi_tao = ? AND (trang_thai IS NULL OR trang_thai <> 'hoan_thanh') ORDER BY id DESC LIMIT 5");
        if ($st2) {
            $st2->bind_param('s', $curUser);
            $st2->execute();
            $rows = $st2->get_result()->fetch_all(MYSQLI_ASSOC);
            $snap['cong_viec']['ds_chua_xong'] = $rows;
            $snap['cong_viec']['chua_xong'] = count($rows);
            $st2->close();
        }
    }

    if (ai_table_exists($conn, 'dien_mat_file')) {
        $st = $conn->prepare("SELECT COUNT(*) c FROM dien_mat_file WHERE ngay = ?");
        if ($st) {
            $st->bind_param('s', $today);
            $st->execute();
            $snap['dien_mat']['file_hom_nay'] = (int)($st->get_result()->fetch_assoc()['c'] ?? 0);
            $st->close();
        }
        $st2 = $conn->prepare("SELECT COUNT(*) c FROM dien_mat_file WHERE ngay BETWEEN ? AND ?");
        if ($st2) {
            $st2->bind_param('ss', $weekStart, $weekEnd);
            $st2->execute();
            $snap['dien_mat']['file_tuan_nay'] = (int)($st2->get_result()->fetch_assoc()['c'] ?? 0);
            $st2->close();
        }
    }
    if (ai_table_exists($conn, 'dien_mat_yeu_cau')) {
        if ($r = $conn->query("SELECT COUNT(*) c FROM dien_mat_yeu_cau")) {
            $snap['dien_mat']['yeu_cau_tong'] = (int)($r->fetch_assoc()['c'] ?? 0);
        }
    }

    if (ai_table_exists($conn, 'muc_tieu_chung')) {
        if ($r = $conn->query("SELECT COUNT(*) c FROM muc_tieu_chung")) {
            $snap['muc_tieu_chung']['tong'] = (int)($r->fetch_assoc()['c'] ?? 0);
        }
        $st = $conn->prepare("SELECT COUNT(*) c FROM muc_tieu_chung WHERE ngay = ?");
        if ($st) {
            $st->bind_param('s', $today);
            $st->execute();
            $snap['muc_tieu_chung']['file_hom_nay'] = (int)($st->get_result()->fetch_assoc()['c'] ?? 0);
            $st->close();
        }
    }

    if (ai_table_exists($conn, 'cvkhbc')) {
        if ($r = $conn->query("SELECT COUNT(*) c FROM cvkhbc")) {
            $snap['cvkhbc']['tong'] = (int)($r->fetch_assoc()['c'] ?? 0);
        }
    }

    if (ai_table_exists($conn, 'so_cong_van')) {
        $st = $conn->prepare("SELECT COUNT(*) cnt, COALESCE(MAX(so_thu_tu), 0) mx FROM so_cong_van WHERE loai='phong' AND nam=?");
        if ($st) {
            $st->bind_param('i', $curYear);
            $st->execute();
            $row = $st->get_result()->fetch_assoc() ?: [];
            $snap['so_cv_phong']['tong_nam'] = (int)($row['cnt'] ?? 0);
            $mx = (int)($row['mx'] ?? 0);
            $snap['so_cv_phong']['so_tiep_theo'] = str_pad((string)($mx + 1), 2, '0', STR_PAD_LEFT) . '/' . $curYear . '-P7';
            $st->close();
        }
        if ($r = $conn->query("SELECT so_cv, ngay, noi_dung, noi_nhan, do_mat FROM so_cong_van WHERE loai='phong' ORDER BY nam DESC, so_thu_tu DESC, id DESC LIMIT 5")) {
            $snap['so_cv_phong']['gan_nhat'] = $r->fetch_all(MYSQLI_ASSOC);
            if (!empty($snap['so_cv_phong']['gan_nhat'][0]['so_cv'])) {
                $snap['so_cv_phong']['so_gan_nhat'] = (string)$snap['so_cv_phong']['gan_nhat'][0]['so_cv'];
            }
        }
    }

    if (ai_table_exists($conn, 'nhat_ky_cong_tac')) {
        if ($r = $conn->query("SELECT COUNT(*) c FROM nhat_ky_cong_tac")) {
            $snap['nhat_ky']['tong'] = (int)($r->fetch_assoc()['c'] ?? 0);
        }
        $ws = $weekStart . ' 00:00:00';
        $we = $weekEnd . ' 23:59:59';
        $st = $conn->prepare("SELECT COUNT(*) c FROM nhat_ky_cong_tac WHERE thoi_gian BETWEEN ? AND ?");
        if ($st) {
            $st->bind_param('ss', $ws, $we);
            $st->execute();
            $snap['nhat_ky']['tuan_nay'] = (int)($st->get_result()->fetch_assoc()['c'] ?? 0);
            $st->close();
        }
        if ($r = $conn->query("SELECT thoi_gian, noi_dung, nguoi_ghi FROM nhat_ky_cong_tac WHERE tags LIKE '%vướng_mắc%' OR noi_dung LIKE '%vướng mắc%' OR noi_dung LIKE '%khó khăn%' OR noi_dung LIKE '%tồn đọng%' ORDER BY thoi_gian DESC LIMIT 5")) {
            $snap['nhat_ky']['vuong_mac'] = $r->fetch_all(MYSQLI_ASSOC);
        }
    }

    return $snap;
}

// ---- Bộ tra cứu thông minh nội bộ (Offline: hiểu thời gian + tìm xuyên bảng + tổng hợp) ----
function ai_table_columns(mysqli $conn, string $table): array {
    static $cache = [];
    if (isset($cache[$table])) return $cache[$table];
    $cols = [];
    if (ai_table_exists($conn, $table)) {
        $safe = $conn->real_escape_string($table);
        if ($r = $conn->query("SHOW COLUMNS FROM `{$safe}`")) {
            while ($row = $r->fetch_assoc()) $cols[] = (string)$row['Field'];
        }
    }
    $cache[$table] = $cols;
    return $cols;
}

function ai_parse_date_range(string $qLower): ?array {
    $today = new DateTimeImmutable('today');

    if (preg_match('/(\d{1,2})\/(\d{1,2})(?:\/(\d{4}))?/u', $qLower, $m)) {
        $d = (int)$m[1];
        $mo = (int)$m[2];
        $y = isset($m[3]) && $m[3] !== '' ? (int)$m[3] : (int)$today->format('Y');
        if (checkdate($mo, $d, $y)) {
            $ymd = sprintf('%04d-%02d-%02d', $y, $mo, $d);
            return ['from' => $ymd, 'to' => $ymd, 'label' => sprintf('ngày %02d/%02d/%04d', $d, $mo, $y), 'single' => true];
        }
    }
    if (mb_strpos($qLower, 'hôm qua', 0, 'UTF-8') !== false) {
        $yd = $today->modify('-1 day')->format('Y-m-d');
        return ['from' => $yd, 'to' => $yd, 'label' => 'hôm qua (' . date('d/m/Y', strtotime($yd)) . ')', 'single' => true];
    }
    if (mb_strpos($qLower, 'hôm nay', 0, 'UTF-8') !== false) {
        $td = $today->format('Y-m-d');
        return ['from' => $td, 'to' => $td, 'label' => 'hôm nay (' . date('d/m/Y', strtotime($td)) . ')', 'single' => true];
    }
    if (preg_match('/(\d{1,3})\s*ngày\s*(?:qua|gần đây|gần nhất)/u', $qLower, $m)) {
        $days = max(1, min(365, (int)$m[1]));
        $from = $today->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        $to = $today->format('Y-m-d');
        return ['from' => $from, 'to' => $to, 'label' => "{$days} ngày qua (" . date('d/m', strtotime($from)) . ' – ' . date('d/m/Y', strtotime($to)) . ')', 'single' => false];
    }
    if (mb_strpos($qLower, 'tuần trước', 0, 'UTF-8') !== false) {
        $from = $today->modify('monday last week')->format('Y-m-d');
        $to = $today->modify('sunday last week')->format('Y-m-d');
        return ['from' => $from, 'to' => $to, 'label' => 'tuần trước (' . date('d/m', strtotime($from)) . ' – ' . date('d/m/Y', strtotime($to)) . ')', 'single' => false];
    }
    if (mb_strpos($qLower, 'tuần này', 0, 'UTF-8') !== false) {
        $from = $today->modify('monday this week')->format('Y-m-d');
        $to = $today->modify('sunday this week')->format('Y-m-d');
        return ['from' => $from, 'to' => $to, 'label' => 'tuần này (' . date('d/m', strtotime($from)) . ' – ' . date('d/m/Y', strtotime($to)) . ')', 'single' => false];
    }
    if (mb_strpos($qLower, 'tháng trước', 0, 'UTF-8') !== false) {
        $from = $today->modify('first day of last month')->format('Y-m-d');
        $to = $today->modify('last day of last month')->format('Y-m-d');
        return ['from' => $from, 'to' => $to, 'label' => 'tháng trước (' . date('m/Y', strtotime($from)) . ')', 'single' => false];
    }
    if (mb_strpos($qLower, 'tháng này', 0, 'UTF-8') !== false) {
        $from = $today->modify('first day of this month')->format('Y-m-d');
        $to = $today->modify('last day of this month')->format('Y-m-d');
        return ['from' => $from, 'to' => $to, 'label' => 'tháng này (' . date('m/Y', strtotime($from)) . ')', 'single' => false];
    }
    if (preg_match('/năm\s*(20\d{2})/u', $qLower, $m)) {
        $y = (int)$m[1];
        return ['from' => "$y-01-01", 'to' => "$y-12-31", 'label' => "năm {$y}", 'single' => false];
    }
    return null;
}

function ai_extract_keyword(string $prompt): string {
    $s = mb_strtolower(trim($prompt), 'UTF-8');
    // Bỏ cụm thời gian
    $s = preg_replace('/\b(\d{1,2}\/\d{1,2}(?:\/\d{4})?|\d{1,3}\s*ngày\s*(?:qua|gần đây|gần nhất)|hôm nay|hôm qua|tuần này|tuần trước|tháng này|tháng trước|năm\s*20\d{2})\b/u', ' ', $s);
    // Bỏ từ dẫn câu hỏi tiếng Việt phổ biến
    $phrases = [
        'cho tôi xem', 'cho tôi biết', 'cho tôi', 'giúp tôi', 'bạn có thể', 'tra cứu', 'tìm kiếm',
        'liên quan đến', 'những việc', 'các việc', 'tổng hợp', 'thống kê', 'tình hình', 'xem lại',
        'báo cáo', 'công văn', 'nhật ký', 'công tác', 'có gì', 'như thế nào', 'bao nhiêu',
        'ở đâu', 'là gì', 'của tôi', 'được không', 'tìm', 'xem', 'lọc', 'lấy', 'hỏi', 'về',
        'trong', 'của', 'cho', 'với', 'các', 'những', 'mọi', 'nào', 'không', 'có', 'đã',
        'đang', 'đến', 'từ', 'tại', 'trên', 'dưới', 'nhé', 'nha', 'ơi', 'ạ', 'và', 'hay',
        'là', 'cần', 'mới', 'gần nhất', 'file', 'số liệu', 'dữ liệu', 'hệ thống', 'phần mềm',
    ];
    usort($phrases, static fn($a, $b) => mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8'));
    foreach ($phrases as $ph) {
        $s = preg_replace('/(?<![\p{L}\p{N}])' . preg_quote($ph, '/') . '(?![\p{L}\p{N}])/u', ' ', $s);
    }
    $s = trim((string)preg_replace('/[?!.,;:()"\']+/u', ' ', $s));
    $s = trim((string)preg_replace('/\s+/u', ' ', $s));
    return $s;
}

function ai_range_stats(mysqli $conn, array $range): array {
    $from = $range['from'];
    $to = $range['to'];
    $ws = $from . ' 00:00:00';
    $we = $to . ' 23:59:59';
    $out = ['gm_moi' => 0, 'gm_ht' => 0, 'dm_file' => 0, 'mtc_file' => 0, 'cv_phong' => 0, 'nk_cnt' => 0, 'nk_items' => [], 'cv_items' => []];

    if (ai_table_exists($conn, 'testgiaima')) {
        $st = $conn->prepare("SELECT COUNT(*) c, SUM(CASE WHEN trang_thai='hoan_thanh' THEN 1 ELSE 0 END) ht FROM testgiaima WHERE DATE(COALESCE(NULLIF(ngay_nhan_yeu_cau,'0000-00-00'), created_at)) BETWEEN ? AND ?");
        if ($st) {
            $st->bind_param('ss', $from, $to);
            $st->execute();
            $r = $st->get_result()->fetch_assoc() ?: [];
            $out['gm_moi'] = (int)($r['c'] ?? 0);
            $out['gm_ht'] = (int)($r['ht'] ?? 0);
            $st->close();
        }
    }
    if (ai_table_exists($conn, 'dien_mat_file')) {
        $st = $conn->prepare("SELECT COUNT(*) c FROM dien_mat_file WHERE ngay BETWEEN ? AND ?");
        if ($st) {
            $st->bind_param('ss', $from, $to);
            $st->execute();
            $out['dm_file'] = (int)($st->get_result()->fetch_assoc()['c'] ?? 0);
            $st->close();
        }
    }
    if (ai_table_exists($conn, 'muc_tieu_chung')) {
        $st = $conn->prepare("SELECT COUNT(*) c FROM muc_tieu_chung WHERE ngay BETWEEN ? AND ?");
        if ($st) {
            $st->bind_param('ss', $from, $to);
            $st->execute();
            $out['mtc_file'] = (int)($st->get_result()->fetch_assoc()['c'] ?? 0);
            $st->close();
        }
    }
    if (ai_table_exists($conn, 'so_cong_van')) {
        $st = $conn->prepare("SELECT COUNT(*) c FROM so_cong_van WHERE loai='phong' AND ngay BETWEEN ? AND ?");
        if ($st) {
            $st->bind_param('ss', $from, $to);
            $st->execute();
            $out['cv_phong'] = (int)($st->get_result()->fetch_assoc()['c'] ?? 0);
            $st->close();
        }
        $st2 = $conn->prepare("SELECT so_cv, ngay, noi_dung, noi_nhan FROM so_cong_van WHERE loai='phong' AND ngay BETWEEN ? AND ? ORDER BY ngay DESC, id DESC LIMIT 5");
        if ($st2) {
            $st2->bind_param('ss', $from, $to);
            $st2->execute();
            $out['cv_items'] = $st2->get_result()->fetch_all(MYSQLI_ASSOC);
            $st2->close();
        }
    }
    if (ai_table_exists($conn, 'nhat_ky_cong_tac')) {
        $st = $conn->prepare("SELECT COUNT(*) c FROM nhat_ky_cong_tac WHERE thoi_gian BETWEEN ? AND ?");
        if ($st) {
            $st->bind_param('ss', $ws, $we);
            $st->execute();
            $out['nk_cnt'] = (int)($st->get_result()->fetch_assoc()['c'] ?? 0);
            $st->close();
        }
        $st2 = $conn->prepare("SELECT thoi_gian, nguoi_ghi, noi_dung FROM nhat_ky_cong_tac WHERE thoi_gian BETWEEN ? AND ? ORDER BY thoi_gian DESC LIMIT 5");
        if ($st2) {
            $st2->bind_param('ss', $ws, $we);
            $st2->execute();
            $out['nk_items'] = $st2->get_result()->fetch_all(MYSQLI_ASSOC);
            $st2->close();
        }
    }
    return $out;
}

function ai_cross_search(mysqli $conn, string $kw, ?array $range): array {
    $like = '%' . $kw . '%';
    $sections = [];

    // 1. Giải mã mật khẩu (testgiaima)
    if (ai_table_exists($conn, 'testgiaima')) {
        $cols = ai_table_columns($conn, 'testgiaima');
        $searchable = array_values(array_intersect($cols, ['dang_du_lieu', 'chi_tiet_dang_du_lieu', 'trich_yeu', 'don_vi_gui', 'so_cong_van', 'ten_chuyen_an', 'thong_tin_doi_tuong', 'noi_tra_loi', 'nguoi_thuc_hien', 'ket_qua', 'thong_tin_trao_doi']));
        if ($searchable) {
            $cond = '(' . implode(' OR ', array_map(static fn($c) => "`$c` LIKE ?", $searchable)) . ')';
            $params = array_fill(0, count($searchable), $like);
            $types = str_repeat('s', count($searchable));
            if ($range) {
                $cond .= " AND DATE(COALESCE(NULLIF(ngay_nhan_yeu_cau,'0000-00-00'), created_at)) BETWEEN ? AND ?";
                $params[] = $range['from']; $params[] = $range['to']; $types .= 'ss';
            }
            $st = $conn->prepare("SELECT * FROM testgiaima WHERE {$cond} ORDER BY id DESC LIMIT 5");
            if ($st) {
                $st->bind_param($types, ...$params);
                $st->execute();
                $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
                $st->close();
                if ($rows) {
                    $items = [];
                    foreach ($rows as $r) {
                        $title = trim((string)($r['trich_yeu'] ?: ($r['ten_chuyen_an'] ?: ($r['dang_du_lieu'] ?? 'Yêu cầu'))));
                        $cv = !empty($r['so_cong_van']) ? " [CV: {$r['so_cong_van']}]" : '';
                        $dv = !empty($r['don_vi_gui']) ? " — {$r['don_vi_gui']}" : '';
                        $stTxt = !empty($r['trang_thai']) ? " ({$r['trang_thai']})" : '';
                        $items[] = "• {$title}{$cv}{$dv}{$stTxt}";
                    }
                    $sections[] = "Giải mã mật khẩu (" . count($rows) . " kết quả):\n" . implode("\n", $items);
                }
            }
        }
    }

    // 2. Lấy số Phòng (so_cong_van)
    if (ai_table_exists($conn, 'so_cong_van')) {
        $sql = "SELECT so_cv, ngay, noi_dung, noi_nhan, do_mat, trang_thai FROM so_cong_van WHERE loai='phong' AND (so_cv LIKE ? OR phuc_dap_cv LIKE ? OR noi_nhan LIKE ? OR noi_dung LIKE ? OR nguoi_xu_ly LIKE ? OR nguoi_ky LIKE ? OR ghi_chu LIKE ?)";
        $params = array_fill(0, 7, $like);
        $types = 'sssssss';
        if ($range) {
            $sql .= " AND ngay BETWEEN ? AND ?";
            $params[] = $range['from']; $params[] = $range['to']; $types .= 'ss';
        }
        $sql .= " ORDER BY ngay DESC, id DESC LIMIT 5";
        $st = $conn->prepare($sql);
        if ($st) {
            $st->bind_param($types, ...$params);
            $st->execute();
            $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
            $st->close();
            if ($rows) {
                $items = [];
                foreach ($rows as $r) {
                    $ng = date('d/m/Y', strtotime($r['ngay']));
                    $items[] = "• [{$r['so_cv']}] ({$ng}, {$r['do_mat']}): " . mb_substr((string)$r['noi_dung'], 0, 110, 'UTF-8') . ($r['noi_nhan'] ? " → {$r['noi_nhan']}" : '');
                }
                $sections[] = "Lấy số Phòng (" . count($rows) . " kết quả):\n" . implode("\n", $items);
            }
        }
    }

    // 3. Nhật ký công tác (nhat_ky_cong_tac)
    if (ai_table_exists($conn, 'nhat_ky_cong_tac')) {
        $sql = "SELECT thoi_gian, nguoi_ghi, noi_dung, tags FROM nhat_ky_cong_tac WHERE (noi_dung LIKE ? OR tags LIKE ? OR nguoi_ghi LIKE ?)";
        $params = [$like, $like, $like];
        $types = 'sss';
        if ($range) {
            $sql .= " AND thoi_gian BETWEEN ? AND ?";
            $params[] = $range['from'] . ' 00:00:00'; $params[] = $range['to'] . ' 23:59:59'; $types .= 'ss';
        }
        $sql .= " ORDER BY thoi_gian DESC LIMIT 5";
        $st = $conn->prepare($sql);
        if ($st) {
            $st->bind_param($types, ...$params);
            $st->execute();
            $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
            $st->close();
            if ($rows) {
                $items = [];
                foreach ($rows as $r) {
                    $ng = date('d/m/Y', strtotime($r['thoi_gian']));
                    $items[] = "• [{$ng} - {$r['nguoi_ghi']}]: " . mb_substr((string)$r['noi_dung'], 0, 130, 'UTF-8');
                }
                $sections[] = "Nhật ký công tác (" . count($rows) . " kết quả):\n" . implode("\n", $items);
            }
        }
    }

    // 4. Điện mật yêu cầu (dien_mat_yeu_cau)
    if (ai_table_exists($conn, 'dien_mat_yeu_cau')) {
        $cols = ai_table_columns($conn, 'dien_mat_yeu_cau');
        $searchable = array_values(array_intersect($cols, ['don_vi_gui', 'so_cong_van', 'trich_yeu', 'noi_dung', 'ten_doi_tuong', 'ghi_chu', 'trang_thai', 'nguoi_thuc_hien']));
        if ($searchable) {
            $cond = '(' . implode(' OR ', array_map(static fn($c) => "`$c` LIKE ?", $searchable)) . ')';
            $params = array_fill(0, count($searchable), $like);
            $types = str_repeat('s', count($searchable));
            $st = $conn->prepare("SELECT * FROM dien_mat_yeu_cau WHERE {$cond} ORDER BY id DESC LIMIT 5");
            if ($st) {
                $st->bind_param($types, ...$params);
                $st->execute();
                $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
                $st->close();
                if ($rows) {
                    $items = [];
                    foreach ($rows as $r) {
                        $label = trim((string)($r['trich_yeu'] ?? ($r['noi_dung'] ?? ($r['so_cong_van'] ?? 'Yêu cầu điện mật'))));
                        $dv = !empty($r['don_vi_gui']) ? " — {$r['don_vi_gui']}" : '';
                        $items[] = "• " . mb_substr($label, 0, 110, 'UTF-8') . $dv;
                    }
                    $sections[] = "Điện mật (" . count($rows) . " kết quả):\n" . implode("\n", $items);
                }
            }
        }
    }

    // 5. KH - BC - CV (cvkhbc)
    if (ai_table_exists($conn, 'cvkhbc')) {
        $cols = ai_table_columns($conn, 'cvkhbc');
        $searchable = array_values(array_intersect($cols, ['ten_tai_lieu', 'trich_yeu', 'so_hieu', 'so_cv', 'don_vi', 'loai', 'ghi_chu', 'file_goc']));
        if ($searchable) {
            $cond = '(' . implode(' OR ', array_map(static fn($c) => "`$c` LIKE ?", $searchable)) . ')';
            $params = array_fill(0, count($searchable), $like);
            $types = str_repeat('s', count($searchable));
            $st = $conn->prepare("SELECT * FROM cvkhbc WHERE {$cond} ORDER BY id DESC LIMIT 5");
            if ($st) {
                $st->bind_param($types, ...$params);
                $st->execute();
                $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
                $st->close();
                if ($rows) {
                    $items = [];
                    foreach ($rows as $r) {
                        $t = trim((string)($r['trich_yeu'] ?? ($r['ten_tai_lieu'] ?? ($r['file_goc'] ?? 'Tài liệu'))));
                        $items[] = "• " . mb_substr($t, 0, 110, 'UTF-8');
                    }
                    $sections[] = "KH – BC – CV (" . count($rows) . " kết quả):\n" . implode("\n", $items);
                }
            }
        }
    }

    // 6. Công việc (cong_viec)
    if (ai_table_exists($conn, 'cong_viec')) {
        $cols = ai_table_columns($conn, 'cong_viec');
        $searchable = array_values(array_intersect($cols, ['tieu_de', 'noi_dung', 'mo_ta', 'ghi_chu']));
        if ($searchable) {
            $cond = '(' . implode(' OR ', array_map(static fn($c) => "`$c` LIKE ?", $searchable)) . ')';
            $params = array_fill(0, count($searchable), $like);
            $types = str_repeat('s', count($searchable));
            $st = $conn->prepare("SELECT * FROM cong_viec WHERE {$cond} ORDER BY id DESC LIMIT 5");
            if ($st) {
                $st->bind_param($types, ...$params);
                $st->execute();
                $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
                $st->close();
                if ($rows) {
                    $items = [];
                    foreach ($rows as $r) {
                        $items[] = "• " . ($r['tieu_de'] ?? 'Công việc') . (!empty($r['trang_thai']) ? " ({$r['trang_thai']})" : '');
                    }
                    $sections[] = "Công việc (" . count($rows) . " kết quả):\n" . implode("\n", $items);
                }
            }
        }
    }

    return $sections;
}

function ai_local_reply(string $prompt, array $snap, ?mysqli $conn = null): string {
    $q = mb_strtolower(trim($prompt), 'UTF-8');
    $gm = $snap['giai_ma'];
    $cv = $snap['cong_viec'];
    $dm = $snap['dien_mat'];
    $mtc = $snap['muc_tieu_chung'];
    $scv = $snap['so_cv_phong'];
    $nk = $snap['nhat_ky'];
    $range = ai_parse_date_range($q);
    $dmy = date('d/m/Y', strtotime($snap['ngay']));

    // 1. Báo cáo ngày nháp (hỗ trợ cả ngày cụ thể, vd: "báo cáo ngày 25/12")
    if (mb_strpos($q, 'báo cáo ngày', 0, 'UTF-8') !== false || mb_strpos($q, 'mẫu báo cáo', 0, 'UTF-8') !== false) {
        if ($conn && $range && $range['single']) {
            $rs = ai_range_stats($conn, $range);
            return "Gợi ý nội dung báo cáo {$range['label']}:\n\n"
                . "- Giải mã mật khẩu: Tiếp nhận mới {$rs['gm_moi']} yêu cầu (hoàn thành: {$rs['gm_ht']}).\n"
                . "- Điện mật: Ghi nhận {$rs['dm_file']} file.\n"
                . "- Nguồn Mục tiêu chung: Tiếp nhận {$rs['mtc_file']} file.\n"
                . "- Văn bản đi (Lấy số Phòng): Phát hành {$rs['cv_phong']} văn bản.\n"
                . "- Nhật ký công tác: {$rs['nk_cnt']} ghi chép trong ngày.";
        }
        return "Gợi ý nội dung báo cáo ngày {$dmy} (sao chép dán thẳng vào tab Báo cáo ngày):\n\n"
            . "- Công tác giải mã mật khẩu: Hiện quản lý tổng {$gm['tong']} yêu cầu (đang xử lý: {$gm['dang_xu_ly']}, tạm dừng: {$gm['tam_dung']}, đã hoàn thành: {$gm['hoan_thanh']}; tiếp nhận mới trong ngày: {$gm['moi_hom_nay']}).\n"
            . "- Công tác điện mật: Hôm nay ghi nhận {$dm['file_hom_nay']} file (lũy kế tuần này: {$dm['file_tuan_nay']} file; tổng yêu cầu điện mật: {$dm['yeu_cau_tong']}).\n"
            . "- Nguồn Mục tiêu chung: Hôm nay tiếp nhận {$mtc['file_hom_nay']} file (tổng hệ thống: {$mtc['tong']} bản ghi).\n"
            . "- Văn bản đi (Lấy số Phòng): Năm {$snap['nam']} đã cấp {$scv['tong_nam']} số" . ($scv['so_gan_nhat'] ? " (gần nhất: {$scv['so_gan_nhat']})" : '') . ".\n"
            . "- Nhật ký công tác: Đã ghi nhận {$nk['tuan_nay']} bản ghi trong tuần này.";
    }

    // 2. Hướng dẫn sử dụng
    if (mb_strpos($q, 'hướng dẫn', 0, 'UTF-8') !== false || mb_strpos($q, 'cách dùng', 0, 'UTF-8') !== false || mb_strpos($q, 'chức năng', 0, 'UTF-8') !== false) {
        return "Bản đồ nhanh các chức năng & cách hỏi bộ tra cứu thông minh:\n"
            . "• Hỏi theo thời gian: \"hôm qua có gì?\", \"tuần trước xử lý bao nhiêu?\", \"thống kê tháng này\", \"báo cáo ngày 25/12\".\n"
            . "• Tra cứu từ khóa xuyên bảng: gõ trực tiếp tên đơn vị, mã số CV, chuyên án hoặc chủ đề (vd: \"tìm Phòng 4\", \"05/2026\", \"QDC\", \"ChinaTelecom\").\n"
            . "• Kết hợp cả hai: \"tìm Phòng 4 tuần này\", \"công văn tháng này\".\n"
            . "• Lối tắt nhanh: \"việc còn tồn & vướng mắc\", \"gợi ý báo cáo ngày\", \"tổng hợp công văn Phòng gần nhất\", \"tình hình nhật ký công tác\".";
    }

    // 3. Việc còn tồn / vướng mắc
    if (mb_strpos($q, 'vướng mắc', 0, 'UTF-8') !== false || mb_strpos($q, 'còn tồn', 0, 'UTF-8') !== false || mb_strpos($q, 'chưa xong', 0, 'UTF-8') !== false || mb_strpos($q, 'tồn đọng', 0, 'UTF-8') !== false) {
        $lines = [
            "Tổng hợp việc còn tồn và vướng mắc:",
            "- Giải mã mật khẩu đang xử lý: {$gm['dang_xu_ly']} | Tạm dừng: {$gm['tam_dung']} | Dừng: {$gm['dung']}",
        ];
        if (!empty($cv['ds_chua_xong'])) {
            $lines[] = "\nCông việc cá nhân chưa hoàn thành:";
            foreach ($cv['ds_chua_xong'] as $t) {
                $han = !empty($t['han_hoan_thanh']) ? " (hạn {$t['han_hoan_thanh']})" : '';
                $lines[] = "• {$t['tieu_de']}{$han}";
            }
        } else {
            $lines[] = "- Công việc cá nhân: Chưa ghi nhận đầu việc nào còn tồn.";
        }
        if (!empty($nk['vuong_mac'])) {
            $lines[] = "\nVướng mắc ghi nhận từ Nhật ký công tác:";
            foreach ($nk['vuong_mac'] as $vm) {
                $ng = date('d/m/Y', strtotime($vm['thoi_gian']));
                $lines[] = "• [{$ng} - {$vm['nguoi_ghi']}]: " . mb_substr((string)$vm['noi_dung'], 0, 140, 'UTF-8');
            }
        } else {
            $lines[] = "- Nhật ký công tác: Không thấy bản ghi nào gắn nhãn vướng mắc gần đây.";
        }
        return implode("\n", $lines);
    }

    // 4. Tra cứu xuyên bảng nếu người dùng nhập từ khóa cụ thể (ví dụ "tìm Phòng 4", "05/2026", "QDC"...)
    $kw = ai_extract_keyword($prompt);
    $isPureOverview = (mb_strpos($q, 'tổng quan', 0, 'UTF-8') !== false);
    $isCvShortcut = (mb_strpos($q, 'công văn', 0, 'UTF-8') !== false || mb_strpos($q, 'lấy số', 0, 'UTF-8') !== false || mb_strpos($q, 'số cv', 0, 'UTF-8') !== false) && mb_strlen($kw, 'UTF-8') < 2;
    $isNkShortcut = (mb_strpos($q, 'nhật ký', 0, 'UTF-8') !== false) && mb_strlen($kw, 'UTF-8') < 2 && !$range;

    if ($conn && !$isPureOverview && !$isCvShortcut && !$isNkShortcut && mb_strlen($kw, 'UTF-8') >= 2) {
        $hits = ai_cross_search($conn, $kw, $range);
        if ($hits) {
            $header = "Kết quả tra cứu thông minh cho \"{$kw}\"" . ($range ? " trong {$range['label']}" : '') . ":\n\n";
            return $header . implode("\n\n", $hits);
        }
        return "Không tìm thấy bản ghi nào khớp với từ khóa \"{$kw}\"" . ($range ? " trong {$range['label']}" : '') . " trên các bảng Giải mã, Lấy số Phòng, Nhật ký, Điện mật, KH–BC–CV và Công việc.\n\nGợi ý: thử rút ngắn từ khóa (vd: chỉ gõ mã số hoặc tên đơn vị).";
    }

    // 5. Nếu có khoảng thời gian cụ thể nhưng không có từ khóa riêng -> thống kê theo đúng khoảng thời gian đó
    if ($conn && $range && !$isPureOverview) {
        $rs = ai_range_stats($conn, $range);
        $lines = [
            "Thống kê hệ thống {$range['label']}:",
            "• Giải mã mật khẩu: {$rs['gm_moi']} yêu cầu mới (đã hoàn thành: {$rs['gm_ht']})",
            "• Điện mật: {$rs['dm_file']} file ghi nhận",
            "• Mục tiêu chung: {$rs['mtc_file']} file tiếp nhận",
            "• Lấy số Phòng: {$rs['cv_phong']} văn bản phát hành",
            "• Nhật ký công tác: {$rs['nk_cnt']} bản ghi",
        ];
        if (!empty($rs['cv_items'])) {
            $lines[] = "\nCông văn Phòng trong khoảng thời gian này:";
            foreach ($rs['cv_items'] as $ci) {
                $lines[] = "• [{$ci['so_cv']}] (" . date('d/m', strtotime($ci['ngay'])) . "): " . mb_substr((string)$ci['noi_dung'], 0, 90, 'UTF-8');
            }
        }
        if (!empty($rs['nk_items'])) {
            $lines[] = "\nGhi chép Nhật ký gần nhất trong khoảng thời gian này:";
            foreach ($rs['nk_items'] as $ni) {
                $lines[] = "• [" . date('d/m', strtotime($ni['thoi_gian'])) . " - {$ni['nguoi_ghi']}]: " . mb_substr((string)$ni['noi_dung'], 0, 110, 'UTF-8');
            }
        }
        return implode("\n", $lines);
    }

    // 6. Lối tắt Lấy số công văn Phòng
    if ($isCvShortcut) {
        $lines = [
            "Thống kê Lấy số Phòng năm {$snap['nam']}:",
            "- Tổng số công văn đã cấp: {$scv['tong_nam']} văn bản",
            "- Số gần nhất: " . ($scv['so_gan_nhat'] !== '' ? $scv['so_gan_nhat'] : 'Chưa có'),
            "- Số tự động dự kiến tiếp theo: {$scv['so_tiep_theo']}",
        ];
        if (!empty($scv['gan_nhat'])) {
            $lines[] = "\nCác công văn gần nhất:";
            foreach ($scv['gan_nhat'] as $item) {
                $nd = mb_substr((string)$item['noi_dung'], 0, 90, 'UTF-8');
                $lines[] = "• [{$item['so_cv']}] ({$item['ngay']}, {$item['do_mat']}): {$nd}" . ($item['noi_nhan'] ? " → {$item['noi_nhan']}" : '');
            }
        }
        return implode("\n", $lines);
    }

    // 7. Lối tắt Nhật ký công tác
    if ($isNkShortcut) {
        return "Tình hình Nhật ký công tác:\n"
            . "- Tổng bản ghi: {$nk['tong']}\n"
            . "- Bản ghi trong tuần này: {$nk['tuan_nay']}\n"
            . "- Số bản ghi nhắc tới vướng mắc: " . count($nk['vuong_mac']) . "\n\n"
            . "Mẹo: Bạn có thể hỏi trực tiếp kiểu \"nhật ký tuần trước\" hoặc gõ từ khóa để tra cứu xuyên bảng.";
    }

    // 8. Mặc định: Tổng quan hôm nay
    return "Tổng quan phần mềm ngày {$dmy}:\n"
        . "• Giải mã mật khẩu: {$gm['tong']} yêu cầu ({$gm['dang_xu_ly']} đang xử lý, {$gm['hoan_thanh']} hoàn thành, {$gm['moi_hom_nay']} mới hôm nay).\n"
        . "• Điện mật: {$dm['file_hom_nay']} file hôm nay / {$dm['file_tuan_nay']} file tuần này ({$dm['yeu_cau_tong']} yêu cầu).\n"
        . "• Mục tiêu chung: {$mtc['file_hom_nay']} file hôm nay (tổng {$mtc['tong']} bản ghi).\n"
        . "• Lấy số Phòng ({$snap['nam']}): {$scv['tong_nam']} văn bản đã cấp — số tiếp theo dự kiến: {$scv['so_tiep_theo']}.\n"
        . "• KH – BC – CV: {$snap['cvkhbc']['tong']} hồ sơ lưu trữ.\n"
        . "• Nhật ký công tác: {$nk['tuan_nay']} ghi chép tuần này (tổng {$nk['tong']}).\n\n"
        . "Mẹo tra cứu thông minh: bạn có thể gõ tự do theo từ khóa hoặc thời gian, ví dụ \"tìm Phòng 4\", \"hôm qua có gì?\", \"tuần trước\", \"báo cáo ngày 25/12\".";
}

// ---- Tùy chọn gọi API mở rộng (nếu người dùng cấu hình trong phiên & máy có mạng) ----
function ai_call_external(string $provider, string $apiKey, string $model, string $prompt, array $snap): ?string {
    if ($apiKey === '' || !function_exists('curl_init')) return null;
    $sysContext = "Bạn là trợ lý AI nội bộ tiếng Việt hỗ trợ cán bộ sử dụng phần mềm thống kê yêu cầu (giải mã mật khẩu, điện mật, mục tiêu chung, báo cáo ngày, lấy số Phòng, nhật ký công tác). Trả lời ngắn gọn, thực tế, rõ ràng bằng tiếng Việt dựa trên số liệu thực tế sau (JSON): "
        . json_encode($snap, JSON_UNESCAPED_UNICODE);

    if ($provider === 'gemini') {
        $m = $model !== '' ? $model : 'gemini-2.5-flash';
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($m) . ':generateContent?key=' . rawurlencode($apiKey);
        $payload = json_encode([
            'systemInstruction' => ['parts' => [['text' => $sysContext]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
        ], JSON_UNESCAPED_UNICODE);
        $headers = ['Content-Type: application/json'];
    } else {
        $m = $model !== '' ? $model : 'openai/gpt-4o-mini';
        $url = 'https://openrouter.ai/api/v1/chat/completions';
        $payload = json_encode([
            'model' => $m,
            'messages' => [
                ['role' => 'system', 'content' => $sysContext],
                ['role' => 'user', 'content' => $prompt],
            ],
        ], JSON_UNESCAPED_UNICODE);
        $headers = ['Content-Type: application/json', 'Authorization: Bearer ' . $apiKey];
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 25,
    ]);
    $raw = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if (!$raw || $http >= 400) return null;

    $data = json_decode($raw, true);
    if ($provider === 'gemini') {
        return $data['candidates'][0]['content']['parts'][0]['text'] ?? null;
    }
    return $data['choices'][0]['message']['content'] ?? null;
}

// Lưu cấu hình API trong SESSION (an toàn, không lộ khóa vào DB hay Git)
if (!isset($_SESSION['ai_cfg'])) {
    $_SESSION['ai_cfg'] = ['provider' => 'local', 'api_key' => '', 'model' => ''];
}

$flashOk = '';
$flashErr = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save_cfg') {
        $prov = (string)($_POST['provider'] ?? 'local');
        if (!in_array($prov, ['local', 'gemini', 'openrouter'], true)) $prov = 'local';
        $_SESSION['ai_cfg'] = [
            'provider' => $prov,
            'api_key' => trim((string)($_POST['api_key'] ?? '')),
            'model' => trim((string)($_POST['model'] ?? '')),
        ];
        $flashOk = $prov === 'local' ? 'Đã chuyển sang chế độ AI Nội bộ (Offline).' : 'Đã lưu cấu hình API tạm thời cho phiên đăng nhập này.';
    } elseif ($action === 'clear_history') {
        $st = $conn->prepare("DELETE FROM ai_agent_history WHERE nguoi_dung = ?");
        $st->bind_param('s', $curUser);
        $st->execute();
        $st->close();
        header('Location: ai_agent.php?msg=cleared');
        exit;
    } elseif ($action === 'ask') {
        $prompt = trim((string)($_POST['prompt'] ?? ''));
        if ($prompt === '') {
            $flashErr = 'Vui lòng nhập câu hỏi hoặc chọn một gợi ý nhanh.';
        } else {
            $snap = ai_collect_snapshot($conn, $curUser, $today, $curYear, $weekStart, $weekEnd);
            $cfg = $_SESSION['ai_cfg'];
            $usedMode = 'local';
            $reply = null;

            if ($cfg['provider'] !== 'local' && $cfg['api_key'] !== '') {
                $reply = ai_call_external($cfg['provider'], $cfg['api_key'], $cfg['model'], $prompt, $snap);
                if ($reply !== null && trim($reply) !== '') {
                    $usedMode = $cfg['provider'];
                }
            }
            if ($reply === null || trim($reply) === '') {
                $reply = ai_local_reply($prompt, $snap, $conn);
                if ($cfg['provider'] !== 'local' && $cfg['api_key'] !== '') {
                    $reply .= "\n\n(Lưu ý: Không gọi được API mở rộng nên hệ thống tự động trả lời bằng chế độ Nội bộ offline.)";
                }
            }

            $stIns = $conn->prepare("INSERT INTO ai_agent_history (nguoi_dung, role, content, mode) VALUES (?, 'user', ?, ?)");
            $stIns->bind_param('sss', $curUser, $prompt, $usedMode);
            $stIns->execute();
            $stIns->close();

            $stIns2 = $conn->prepare("INSERT INTO ai_agent_history (nguoi_dung, role, content, mode) VALUES (?, 'assistant', ?, ?)");
            $stIns2->bind_param('sss', $curUser, $reply, $usedMode);
            $stIns2->execute();
            $stIns2->close();

            header('Location: ai_agent.php#bottom');
            exit;
        }
    }
}

if (($_GET['msg'] ?? '') === 'cleared') $flashOk = 'Đã xóa lịch sử trò chuyện.';

$snapNow = ai_collect_snapshot($conn, $curUser, $today, $curYear, $weekStart, $weekEnd);
$stHist = $conn->prepare("SELECT * FROM ai_agent_history WHERE nguoi_dung = ? ORDER BY id ASC LIMIT 80");
$stHist->bind_param('s', $curUser);
$stHist->execute();
$history = $stHist->get_result()->fetch_all(MYSQLI_ASSOC);
$stHist->close();
$cfg = $_SESSION['ai_cfg'];
$conn->close();
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>AI Agent - Quản lý giải mã</title>
  <link rel="stylesheet" href="style.css?v=<?= @filemtime(__DIR__ . '/style.css') ?>">
  <style>
    .ai-wrap { width: 100%; max-width: 100%; min-width: 0; text-align: left; display: flex; flex-direction: column; gap: 16px; }
    .ai-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; }
    .ai-title { font-size: 1.35rem; font-weight: 700; color: #1f2340; display: flex; align-items: center; gap: 10px; }
    .mode-badge { font-size: 12px; font-weight: 600; padding: 4px 10px; border-radius: 99px; background: #e8f0fe; color: #1a56b8; border: 1px solid #c6dbfb; }
    .mode-badge.api { background: #dcf6ea; color: #0b7a53; border-color: #a6e3c6; }

    .ai-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; }
    .kpi { background: #f7f8fd; border: 1px solid #e1e6f4; border-radius: 10px; padding: 11px 14px; }
    .kpi-label { font-size: 12px; color: #64708f; }
    .kpi-val { font-size: 1.25rem; font-weight: 700; color: #1f2340; margin-top: 2px; }

    .alert { padding: 10px 14px; border-radius: 9px; font-size: 13.5px; font-weight: 500; }
    .alert-ok { background: #dcf6ea; color: #0b7a53; border: 1px solid #a6e3c6; }
    .alert-err { background: #ffe5e6; color: #b42329; border: 1px solid #f5b8bc; }

    .cfg-panel { display: none; background: #f6f8fd; border: 1px solid #d5dcef; border-radius: 10px; padding: 14px 16px; }
    .cfg-panel.open { display: block; }
    .cfg-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 10px; align-items: end; }
    .cfg-grid label { display: block; font-size: 12px; font-weight: 600; color: #4f5976; margin-bottom: 4px; }
    .cfg-grid select, .cfg-grid input { width: 100%; padding: 8px 10px; border: 1px solid #c9d1e4; border-radius: 7px; font: inherit; font-size: 13.5px; background: #fff; }

    .chat-card { background: #fff; border: 1px solid #dde2f0; border-radius: 12px; padding: 16px; display: flex; flex-direction: column; gap: 12px; min-height: 360px; max-height: 540px; overflow-y: auto; }
    .msg { max-width: 86%; padding: 11px 15px; border-radius: 12px; font-size: 14.5px; line-height: 1.55; white-space: pre-wrap; word-break: break-word; }
    .msg.user { align-self: flex-end; background: #4F29F0; color: #fff; border-bottom-right-radius: 4px; }
    .msg.assistant { align-self: flex-start; background: #f3f5fc; color: #1f2340; border: 1px solid #e1e6f4; border-bottom-left-radius: 4px; }
    .msg-meta { font-size: 11px; opacity: .68; margin-top: 4px; }

    .quick-row { display: flex; flex-wrap: wrap; gap: 7px; }
    .q-chip { padding: 6px 12px; border-radius: 99px; background: #eef1fa; color: #2a3450; border: 1px solid #d4dcf0; font: inherit; font-size: 13px; font-weight: 500; cursor: pointer; transition: .15s; }
    .q-chip:hover { background: #4F29F0; color: #fff; border-color: #4F29F0; }

    .ask-row { display: flex; gap: 10px; align-items: flex-end; }
    .ask-row textarea { flex: 1; min-height: 54px; max-height: 140px; padding: 11px 13px; border: 1px solid #c5cde2; border-radius: 9px; font: inherit; font-size: 14.5px; resize: vertical; outline: none; }
    .ask-row textarea:focus { border-color: #4F29F0; box-shadow: 0 0 0 3px rgba(79,41,240,0.12); }

    .btn-send { padding: 12px 22px; background: #4F29F0; color: #fff; border: none; border-radius: 9px; font: inherit; font-size: 14px; font-weight: 600; cursor: pointer; }
    .btn-send:hover { background: #3e1ed1; }
    .btn-ghost { padding: 7px 13px; background: #eef1f9; color: #36415c; border: 1px solid #d4dceb; border-radius: 8px; font: inherit; font-size: 13px; font-weight: 600; cursor: pointer; }
    .btn-ghost:hover { background: #e1e6f4; }
  </style>
</head>
<body>
  <div class="container">
    <div class="container-card">
      <?php require __DIR__ . '/sidebar.php'; ?>

      <div class="ai-wrap">
        <div class="ai-head">
          <div class="ai-title">
            <span>AI AGENT</span>
            <span class="mode-badge <?= $cfg['provider'] !== 'local' && $cfg['api_key'] !== '' ? 'api' : '' ?>">
              <?= $cfg['provider'] !== 'local' && $cfg['api_key'] !== '' ? 'API: ' . h(strtoupper($cfg['provider'])) : 'Chế độ Nội bộ (Offline)' ?>
            </span>
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap">
            <button type="button" class="btn-ghost" onclick="document.getElementById('cfgPanel').classList.toggle('open')">Cấu hình API (tùy chọn)</button>
            <form method="POST" style="margin:0" onsubmit="return confirm('Xóa toàn bộ lịch sử trò chuyện AI của bạn?');">
              <?= auth_csrf_field() ?>
              <input type="hidden" name="action" value="clear_history">
              <button type="submit" class="btn-ghost">Xóa lịch sử</button>
            </form>
          </div>
        </div>

        <?php if ($flashOk !== ''): ?><div class="alert alert-ok"><?= h($flashOk) ?></div><?php endif; ?>
        <?php if ($flashErr !== ''): ?><div class="alert alert-err"><?= h($flashErr) ?></div><?php endif; ?>

        <form method="POST" id="cfgPanel" class="cfg-panel">
          <?= auth_csrf_field() ?>
          <input type="hidden" name="action" value="save_cfg">
          <div class="cfg-grid">
            <div>
              <label>Nguồn xử lý</label>
              <select name="provider">
                <option value="local" <?= $cfg['provider'] === 'local' ? 'selected' : '' ?>>Nội bộ (Offline - không cần mạng)</option>
                <option value="gemini" <?= $cfg['provider'] === 'gemini' ? 'selected' : '' ?>>Google Gemini API</option>
                <option value="openrouter" <?= $cfg['provider'] === 'openrouter' ? 'selected' : '' ?>>OpenRouter API</option>
              </select>
            </div>
            <div>
              <label>API Key (lưu tạm trong phiên)</label>
              <input type="password" name="api_key" value="<?= h($cfg['api_key']) ?>" placeholder="Để trống nếu dùng chế độ Nội bộ">
            </div>
            <div>
              <label>Model (tùy chọn)</label>
              <input type="text" name="model" value="<?= h($cfg['model']) ?>" placeholder="VD: gemini-2.5-flash">
            </div>
            <div style="min-width:auto">
              <button type="submit" class="btn-send" style="padding:9px 16px">Lưu cấu hình</button>
            </div>
          </div>
        </form>

        <div class="ai-kpis">
          <div class="kpi"><div class="kpi-label">Yêu cầu giải mã</div><div class="kpi-val"><?= (int)$snapNow['giai_ma']['tong'] ?></div></div>
          <div class="kpi"><div class="kpi-label">Đang xử lý</div><div class="kpi-val"><?= (int)$snapNow['giai_ma']['dang_xu_ly'] ?></div></div>
          <div class="kpi"><div class="kpi-label">File điện mật tuần này</div><div class="kpi-val"><?= (int)$snapNow['dien_mat']['file_tuan_nay'] ?></div></div>
          <div class="kpi"><div class="kpi-label">Số CV Phòng (<?= $curYear ?>)</div><div class="kpi-val"><?= (int)$snapNow['so_cv_phong']['tong_nam'] ?></div></div>
          <div class="kpi"><div class="kpi-label">Nhật ký tuần này</div><div class="kpi-val"><?= (int)$snapNow['nhat_ky']['tuan_nay'] ?></div></div>
        </div>

        <div class="chat-card" id="chatBox">
          <?php if (!$history): ?>
            <div class="msg assistant">
              Xin chào <strong><?= h($curUser) ?></strong>! Tôi có thể giúp bạn tra cứu nhanh số liệu toàn hệ thống, tổng hợp việc còn tồn/vướng mắc, gợi ý nội dung báo cáo ngày, kiểm tra số công văn Phòng tiếp theo và hướng dẫn sử dụng từng chức năng. Hãy chọn một gợi ý nhanh hoặc nhập câu hỏi bên dưới.
            </div>
          <?php else: foreach ($history as $m): ?>
            <div class="msg <?= $m['role'] === 'user' ? 'user' : 'assistant' ?>">
              <?= h($m['content']) ?>
              <div class="msg-meta"><?= date('d/m H:i', strtotime($m['created_at'])) ?><?= $m['role'] === 'assistant' ? ' · ' . h($m['mode']) : '' ?></div>
            </div>
          <?php endforeach; endif; ?>
          <div id="bottom"></div>
        </div>

        <div class="quick-row">
          <?php
            $quick = [
              'Tổng quan hệ thống hôm nay',
              'Hôm qua có gì?',
              'Thống kê tuần trước',
              'Việc còn tồn & vướng mắc',
              'Gợi ý báo cáo ngày hôm nay',
              'Tổng hợp công văn Phòng gần nhất',
              'Hướng dẫn sử dụng phần mềm',
            ];
            foreach ($quick as $qp):
          ?>
            <button type="button" class="q-chip" onclick="sendQuick(<?= json_encode($qp, JSON_UNESCAPED_UNICODE) ?>)"><?= h($qp) ?></button>
          <?php endforeach; ?>
        </div>

        <form method="POST" id="askForm" class="ask-row">
          <?= auth_csrf_field() ?>
          <input type="hidden" name="action" value="ask">
          <textarea id="promptBox" name="prompt" placeholder="Hỏi theo thời gian hoặc gõ từ khóa xuyên bảng (vd: tìm Phòng 4, tuần trước, 05/2026, báo cáo ngày 25/12)... (Ctrl+Enter để gửi)"></textarea>
          <button type="submit" class="btn-send">Gửi</button>
        </form>
      </div>
    </div>
  </div>

  <script>
    (function () {
      var cb = document.getElementById('chatBox');
      if (cb) cb.scrollTop = cb.scrollHeight;
      var pb = document.getElementById('promptBox');
      var af = document.getElementById('askForm');
      if (pb && af) {
        pb.addEventListener('keydown', function (e) {
          if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
            e.preventDefault();
            if (pb.value.trim() !== '') af.submit();
          }
        });
      }
      window.sendQuick = function (text) {
        if (!pb || !af) return;
        pb.value = text;
        af.submit();
      };
    })();
  </script>
</body>
</html>