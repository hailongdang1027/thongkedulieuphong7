<?php
/** Chuẩn hóa danh sách dạng dữ liệu và số file theo từng nhiệm vụ. */
function tdh_parse_count($value): int {
    if (is_numeric($value)) return max(0, (int)$value);
    if (!preg_match('/\d[\d.,]*/', (string)$value, $m)) return 0;
    return max(0, (int)str_replace(['.', ','], '', $m[0]));
}

function tdh_normalize_details($rows): array {
    if (!is_array($rows)) return [];
    $out = []; $index = [];
    foreach ($rows as $row) {
        if (!is_array($row)) continue;
        $name = trim((string)($row['ten'] ?? ''));
        $received = max(0, (int)($row['nhan'] ?? 0));
        $completed = min($received, max(0, (int)($row['hoan_thanh'] ?? 0)));
        if ($name === '') continue;
        $key = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
        if (isset($index[$key])) {
            $i = $index[$key];
            $out[$i]['nhan'] += $received;
            $out[$i]['hoan_thanh'] += $completed;
        } else {
            $index[$key] = count($out);
            $out[] = ['ten' => $name, 'nhan' => $received, 'hoan_thanh' => $completed];
        }
    }
    return $out;
}

function tdh_details_from_row(array $row): array {
    $raw = $row['chi_tiet_dang_du_lieu'] ?? '';
    if (is_string($raw) && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $details = tdh_normalize_details($decoded);
            if ($details) return $details;
        }
    }
    // Dữ liệu cũ chỉ có một trường dạng dữ liệu/tổng số: giữ nguyên như một mục,
    // không tự suy đoán cách chia số lượng khi tên chứa nhiều loại.
    $name = trim((string)($row['dang_du_lieu'] ?? ''));
    if ($name === '') return [];
    return [[
        'ten' => $name,
        'nhan' => tdh_parse_count($row['so_luong'] ?? 0),
        'hoan_thanh' => min(tdh_parse_count($row['so_luong'] ?? 0), max(0, (int)($row['so_luong_hoan_thanh'] ?? 0)))
    ]];
}

function tdh_post_details(): array {
    return tdh_normalize_details($_POST['chi_tiet_dang_du_lieu'] ?? []);
}

function tdh_totals(array $details): array {
    $received = 0; $completed = 0;
    foreach ($details as $item) {
        $received += (int)$item['nhan'];
        $completed += (int)$item['hoan_thanh'];
    }
    return [$received, $completed];
}
?>