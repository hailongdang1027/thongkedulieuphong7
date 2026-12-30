<?php
$__sbCurrent = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
$__sbUser = function_exists('auth_current_username') ? auth_current_username() : '';
if ($__sbUser === '') {
    $__sbUser = 'Tài khoản';
}
$__sbNavItems = [
    ['href' => 'index.php',          'label' => 'Giải mã mật khẩu'],
    ['href' => 'cong_viec.php',      'label' => 'Công việc'],
    ['href' => 'bao_cao_ngay.php',   'label' => 'Báo cáo ngày'],
    ['href' => 'dien_mat.php',       'label' => 'Điện mật'],
    ['href' => 'muc_tieu_chung.php', 'label' => 'Mục tiêu chung'],
    ['href' => 'cvkhbc.php',         'label' => 'KH – BC – CV', 'title' => 'Kế hoạch – Báo cáo – Công văn'],
    ['href' => 'lay_so_phong.php',   'label' => 'Số Phòng'],
    ['href' => 'nhat_ky.php',        'label' => 'Nhật ký công tác'],
    ['href' => 'ai_agent.php',       'label' => 'AI Agent', 'title' => 'Trợ lý AI hỗ trợ toàn bộ phần mềm'],
];
?>
<aside class="app-sidebar" aria-label="Điều hướng chính">
  <div class="sb-brand">
    <span class="sb-brand-bar" aria-hidden="true"></span>
    <span class="sb-brand-text">PM thống kê yêu cầu</span>
  </div>

  <div class="sb-profile">
    <img class="sb-avatar" src="images/avatar-placeholder.svg" alt="Ảnh đại diện">
    <div class="sb-username"><?= htmlspecialchars($__sbUser, ENT_QUOTES, 'UTF-8') ?></div>
    <form method="POST" action="logout.php" class="sb-logout-form">
      <?= function_exists('auth_csrf_field') ? auth_csrf_field() : '' ?>
      <button type="submit" class="sb-logout-btn">Đăng xuất</button>
    </form>
  </div>

  <div class="sb-section-label">MENU QUẢN LÝ</div>
  <nav class="sb-nav">
    <?php foreach ($__sbNavItems as $__item):
      $__active = ($__sbCurrent === $__item['href']);
      $__titleAttr = !empty($__item['title']) ? ' title="' . htmlspecialchars($__item['title'], ENT_QUOTES, 'UTF-8') . '"' : '';
    ?>
      <a class="sb-link<?= $__active ? ' active' : '' ?>" href="<?= htmlspecialchars($__item['href'], ENT_QUOTES, 'UTF-8') ?>"<?= $__titleAttr ?>>
        <?= htmlspecialchars($__item['label'], ENT_QUOTES, 'UTF-8') ?>
      </a>
    <?php endforeach; ?>
  </nav>
</aside>