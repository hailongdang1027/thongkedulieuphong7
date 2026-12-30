<?php
require_once __DIR__ . '/auth.php';
auth_require_login();
require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/task_data_helpers.php';

function et_null_str($v, int $maxLen = 0): ?string {
    $s = trim((string)$v);
    if ($s === '') return null;
    return $maxLen > 0 ? mb_substr($s, 0, $maxLen) : $s;
}
function et_null_date($v): ?string {
    $s = trim((string)$v);
    return (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && strtotime($s)) ? $s : null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = intval($_POST['id'] ?? 0);
    $details = tdh_post_details();
    [$so_luong_int, $so_luong_hoan_thanh] = tdh_totals($details);
    $so_luong = (string)$so_luong_int;
    $dang_du_lieu = implode(', ', array_column($details, 'ten'));
    $chi_tiet_dang_du_lieu = json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $trang_thai = (string)($_POST['trang_thai'] ?? 'dang_xu_ly');
    $cong_van = intval($_POST['cong_van'] ?? 0);
    $so_cong_van = $cong_van === 1 ? et_null_str($_POST['so_cong_van'] ?? '', 100) : null;
    $ten_chuyen_an = et_null_str($_POST['ten_chuyen_an'] ?? '', 255);
    $thong_tin_doi_tuong = et_null_str($_POST['thong_tin_doi_tuong'] ?? '');
    $trich_yeu = et_null_str($_POST['trich_yeu'] ?? '', 500);

    $nguoi_thuc_hien = trim((string)($_POST['nguoi_thuc_hien'] ?? ''));
    if ($nguoi_thuc_hien === '') {
        $nguoi_thuc_hien = auth_current_username();
    }
    $nguoi_thuc_hien = mb_substr($nguoi_thuc_hien, 0, 100);

    $thong_tin_trao_doi = (string)($_POST['thong_tin_trao_doi'] ?? '');
    $ket_qua = et_null_str($_POST['ket_qua'] ?? '');
    $don_vi_gui = et_null_str($_POST['don_vi_gui'] ?? '', 255);
    $noi_tra_loi = trim((string)($_POST['noi_tra_loi'] ?? ''));
    if ($noi_tra_loi === '' && $don_vi_gui !== null) {
        $noi_tra_loi = $don_vi_gui;
    }

    $ngay_nhan = et_null_date($_POST['ngay_nhan'] ?? '');
    $ngay_nhan_yc = et_null_date($_POST['ngay_nhan_yeu_cau'] ?? '');
    $han_yeu_cau = et_null_date($_POST['han_yeu_cau'] ?? '');

    $stmt = $conn->prepare("UPDATE testgiaima SET
        dang_du_lieu=?, so_luong=?, so_luong_hoan_thanh=?, chi_tiet_dang_du_lieu=?,
        trang_thai=?, cong_van=?, so_cong_van=?, ten_chuyen_an=?, thong_tin_doi_tuong=?,
        trich_yeu=?, nguoi_thuc_hien=?, thong_tin_trao_doi=?, ket_qua=?,
        don_vi_gui=?, noi_tra_loi=?, ngay_nhan=?, ngay_nhan_yeu_cau=?, han_yeu_cau=?
        WHERE id=?");

    $stmt->bind_param(
        "ssississssssssssssi",
        $dang_du_lieu, $so_luong, $so_luong_hoan_thanh, $chi_tiet_dang_du_lieu,
        $trang_thai, $cong_van, $so_cong_van, $ten_chuyen_an, $thong_tin_doi_tuong,
        $trich_yeu, $nguoi_thuc_hien, $thong_tin_trao_doi, $ket_qua,
        $don_vi_gui, $noi_tra_loi, $ngay_nhan, $ngay_nhan_yc, $han_yeu_cau, $id
    );

    $stmt->execute();
    $stmt->close();
    $conn->close();

    header("Location: index.php");
    exit();
} else {
    header("Location: index.php");
    exit();
}
?>