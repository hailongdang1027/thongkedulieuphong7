<?php
require_once __DIR__ . '/auth.php';
auth_require_login();
require_once __DIR__ . '/db_connect.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Quản lý giải mã</title>
  <link rel="stylesheet" href="style.css?v=<?= @filemtime(__DIR__ . '/style.css') ?>">
  <style>
    /* Bổ sung một chút CSS cho các nút nhỏ trong bảng */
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
    .link-sm { font-size: 12px; color: #0056b3; text-decoration: none; }
    .link-sm:hover { text-decoration: underline; }

/*=============== Danh sách nhiệm vụ dạng thẻ ===============*/
.task-grid {
  width: 100%;
  margin-top: 14px;
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(380px, 460px));
  justify-content: center;
  gap: 18px;
  text-align: left;
}

.task-card {
  display: flex;
  flex-direction: column;
  gap: 12px;
  background: #fff;
  border: 1px solid #e3e6f3;
  border-top: 4px solid #4F29F0;
  border-radius: 12px;
  padding: 16px 18px;
  box-shadow: 0 2px 8px rgba(40, 40, 100, 0.07);
  transition: box-shadow .2s, transform .2s;
}
.task-card:hover { box-shadow: 0 8px 22px rgba(40, 40, 100, 0.14); transform: translateY(-2px); }

.card-top { display: flex; justify-content: space-between; align-items: center; }
.card-id { font-weight: 600; color: #8a90a8; font-size: 13px; }
.card-title { font-size: 18px; font-weight: 600; color: #1f2340; line-height: 1.35; word-break: break-word; }

.badge { padding: 3px 12px; border-radius: 99px; font-size: 12.5px; font-weight: 600; white-space: nowrap; }
.st-dang_xu_ly { background: #e6f0ff; color: #2457c5; }
.st-tam_dung   { background: #fff3d6; color: #9a6700; }
.st-dung       { background: #ffe5e6; color: #c0262c; }
.st-hoan_thanh { background: #dcf6ea; color: #0b7a53; }

.card-meta {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px 16px;
  padding: 12px 0;
  border-top: 1px dashed #e3e6f3;
  border-bottom: 1px dashed #e3e6f3;
}
.card-meta dt { font-size: 12px; color: #8a90a8; margin-bottom: 2px; }
.card-meta dd { font-size: 14.5px; color: #1f2340; font-weight: 500; word-break: break-word; }
.span-2 { grid-column: span 2; }

.chip { display: inline-block; padding: 1px 10px; border-radius: 6px; font-size: 13px; font-weight: 600; }
.chip-yes { background: #ece9ff; color: #4F29F0; }
.chip-no  { background: #f0f1f5; color: #7b8196; }

.card-info { flex: 1; }
.card-info-label { font-size: 12px; color: #8a90a8; margin-bottom: 4px; }
.card-info-text { font-size: 14px; color: #2d3250; line-height: 1.5; background: #f7f8fc; border-radius: 8px; padding: 10px 12px; min-height: 44px; word-break: break-word; }
.muted { color: #a3a8bc; font-style: italic; }

.card-actions { display: flex; justify-content: space-between; align-items: center; gap: 10px; padding-top: 4px; }
.card-actions-left, .card-actions-right { display: flex; align-items: center; gap: 12px; }

.btn-kb { padding: 6px 12px; background: #217346; color: #fff; border: none; border-radius: 6px; font-size: 13px; font-family: inherit; cursor: pointer; transition: .2s; }
.btn-kb:hover { background: #1a5c38; }
.link-detail { font-size: 13px; color: #0b69c7; text-decoration: none; }
.link-detail:hover { text-decoration: underline; }

.act-edit, .act-del { font-size: 13px; font-weight: 600; text-decoration: none; padding: 5px 12px; border-radius: 6px; border: 1px solid; transition: .2s; }
.act-edit { color: #4F29F0; border-color: #cfc6fb; }
.act-edit:hover { background: #4F29F0; color: #fff; }
.act-del { color: #e5484d; border-color: #f6c7c9; }
.act-del:hover { background: #e5484d; color: #fff; }

.empty-state { grid-column: 1 / -1; text-align: center; padding: 40px 16px; color: #8a90a8; background: #fff; border-radius: 12px; }

@media (max-width: 480px) {
  .task-grid { grid-template-columns: 1fr; }
  .card-actions { flex-direction: column; align-items: stretch; }
  .card-actions-left, .card-actions-right { justify-content: space-between; }
}


    .data-type-rows { display:grid; gap:9px; margin:8px 0 10px; }
    .data-type-row { display:grid; grid-template-columns:minmax(120px,1.3fr) minmax(90px,1fr) minmax(110px,1fr) auto; gap:8px; align-items:end; padding:10px; border:1px solid #e3e6f3; border-radius:9px; background:#fafbff; }
    .data-type-row label { display:block; font-size:12px; color:#68708a; margin-bottom:4px; }
    .data-type-row input { width:100%; min-width:0; }
    .data-type-row .remove-type { background:#e5484d; color:#fff; border:0; border-radius:6px; padding:8px 10px; cursor:pointer; }
    @media(max-width:600px){.data-type-row{grid-template-columns:1fr 1fr}.data-type-row .type-name{grid-column:span 2}}

    /* Hai nút đầu trang: cùng kích thước, căn giữa, thẳng hàng */
    .toolbar-btns { display: flex; justify-content: center; align-items: center; gap: 14px; margin-bottom: 24px; flex-wrap: wrap; }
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

    /* Tab điều hướng */
    .tabs { display: flex; gap: 8px; margin-bottom: 24px; padding: 5px; background: #eef0fb; border-radius: 12px; }
    .tab { padding: 9px 22px; border-radius: 9px; text-decoration: none; color: #55597a; font-weight: 500; font-size: 15px; transition: .2s; }
    .tab:hover { color: #4F29F0; }
    .tab.active { background: #fff; color: #4F29F0; box-shadow: 0 2px 6px rgba(40,40,100,.12); }
  </style>
</head>
<body>
  <div class="container">
    <div class="container-card">
      <h1 class="heading-text">Quản lý giải mã</h1>
      <nav class="tabs">
        <a class="tab active" href="index.php">Danh sách nhiệm vụ</a>
        <a class="tab" href="cong_viec.php">Công việc</a>
        <a class="tab" href="thong_ke.php">Mật khẩu</a>
        <a class="tab" href="bao_cao_ngay.php">Báo cáo ngày</a>
        <a class="tab" href="dien_mat.php">Điện mật</a>
        <a class="tab" href="muc_tieu_chung.php">Mục tiêu chung</a>
        <a class="tab" href="cvkhbc.php" title="Kế hoạch – Báo cáo – Công văn">KH/BC/CV</a>
      </nav>
      <div style="display:flex;justify-content:flex-end;align-items:center;gap:12px;margin:-12px 0 18px;color:#55597a;font-size:13px;flex-wrap:wrap">
        <span>Đang đăng nhập: <strong><?= htmlspecialchars(auth_current_username(), ENT_QUOTES, 'UTF-8') ?></strong></span>
        <form method="POST" action="logout.php" style="margin:0"><?= auth_csrf_field() ?><button type="submit" style="border:1px solid #e5b7b7;background:#fff7f7;color:#b42318;border-radius:7px;padding:7px 12px;cursor:pointer">Đăng xuất</button></form>
      </div>
      
      <div class="toolbar-btns">
        <button type="button" class="open-modal-btn tb-btn tb-add">+ Thêm nhiệm vụ</button>
        <a href="export_excel.php" class="tb-btn tb-export">Xuất file Excel</a>
      </div>
      
      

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
              <label for="trang_thai">Trạng thái:</label>
              <select id="trang_thai" name="trang_thai" required>
                <option value="dang_xu_ly">Đang xử lý</option>
                <option value="tam_dung">Tạm dừng</option>
                <option value="dung">Dừng</option>
                <option value="">Đã hoàn thành</option>
              </select>
            </div>
            
            <div class="form-group">
              <label for="cong_van">Công văn (CV):</label>
              <select id="cong_van" name="cong_van" required>
                <option value="0">Không (0)</option>
                <option value="1">Có (1)</option>
              </select>
            </div>

            <div class="form-group">
              <label for="noi_tra_loi">Nơi trả lời:</label>
              <input type="text" id="noi_tra_loi" name="noi_tra_loi" placeholder="Nơi trả lời..." required>
            </div>

            <div class="form-group">
              <label for="ngay_nhan">Ngày nhận CV:</label>
              <input type="date" id="ngay_nhan" name="ngay_nhan">
            </div>

            <div class="form-group">
              <label for="ngay_nhan_yc">Ngày nhận YC:</label>
              <input type="date" id="ngay_nhan_yc" name="ngay_nhan_yeu_cau">
            </div>
            
            <div class="form-group full-width">
              <label for="thong_tin_trao_doi">Thông tin trao đổi:</label>
              <textarea id="thong_tin_trao_doi" name="thong_tin_trao_doi" rows="2" placeholder="Thông tin trao đổi..."></textarea>
            </div>
            
            <button class="add-task-btn full-width" type="submit">Lưu nhiệm vụ</button>
          </form>
        </div>
      </div>

      <div id="scenarioModal" class="modal">
        <div class="modal-content">
          <span class="close-scenario-btn">&times;</span>
          <form id="scenarioForm" action="add_kichban.php" method="POST" class="grid-form"><?= auth_csrf_field() ?>
            <input type="hidden" id="scenario-task-id" name="giaima_id">
            
            <div class="form-group full-width">
              <label for="noi_dung">Nội dung:</label>
              <textarea id="noi_dung" name="noi_dung" rows="3" placeholder="Ví dụ: Nhập nội dung..." required></textarea>
            </div>

            <div class="form-group full-width">
              <label for="ket_qua">Kết quả:</label>
              <textarea id="ket_qua" name="ket_qua" rows="2" placeholder="Kết quả..."></textarea>
            </div>
            
            <button class="add-task-btn full-width" type="submit">Lưu</button>
          </form>
        </div>
      </div>


      <h1 class="subheading-text">Danh sách nhiệm vụ</h1>
      <div class="task-grid">
          <?php
          // La ket noi da duoc khoi tao o dau trang.
          require_once 'task_data_helpers.php';
          $result = $conn->query("SELECT * FROM testgiaima ORDER BY created_at ASC");
          $fmt = function($d) { return ($d && strtotime($d)) ? date('d/m/Y', strtotime($d)) : '—'; };

          if ($result->num_rows > 0) {
              while ($row = $result->fetch_assoc()) {
                  $dang_du_lieu = htmlspecialchars($row['dang_du_lieu'] ?? '', ENT_QUOTES);
                  $so_luong = htmlspecialchars($row['so_luong'] ?? '', ENT_QUOTES);
                  $so_luong_hoan_thanh = (int)($row['so_luong_hoan_thanh'] ?? 0);
                  $data_details = tdh_details_from_row($row);
                  $data_details_json = htmlspecialchars(json_encode($data_details, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG), ENT_QUOTES, 'UTF-8');
                  $edit_args_json = htmlspecialchars(json_encode([$row['id'], $data_details, $row['trang_thai'] ?? '', $row['cong_van'] ?? '0', $row['thong_tin_trao_doi'] ?? '', $row['noi_tra_loi'] ?? '', $row['ngay_nhan'] ?? '', $row['ngay_nhan_yeu_cau'] ?? ''], JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG), ENT_QUOTES, 'UTF-8');
                  $details_html = '';
                  foreach ($data_details as $di) { $details_html .= '<div><dt>' . htmlspecialchars($di['ten'], ENT_QUOTES, 'UTF-8') . '</dt><dd>Nhận: ' . number_format($di['nhan']) . ' · Hoàn thành: ' . number_format($di['hoan_thanh']) . '</dd></div>'; }
                  $trang_thai = htmlspecialchars($row['trang_thai'] ?? '', ENT_QUOTES);
                  $cong_van = htmlspecialchars($row['cong_van'] ?? '0', ENT_QUOTES);
                  $thong_tin_trao_doi = htmlspecialchars($row['thong_tin_trao_doi'] ?? '', ENT_QUOTES);
                  $noi_tra_loi = htmlspecialchars($row['noi_tra_loi'] ?? '', ENT_QUOTES);
                  $ngay_nhan = htmlspecialchars($row['ngay_nhan'] ?? '', ENT_QUOTES);
                  $ngay_nhan_yc = htmlspecialchars($row['ngay_nhan_yeu_cau'] ?? '', ENT_QUOTES);

                  $tt_hien_thi = $trang_thai == 'dang_xu_ly' ? 'Đang xử lý' : ($trang_thai == 'tam_dung' ? 'Tạm dừng' : ($trang_thai == 'dung' ? 'Dừng' : 'Đã hoàn thành'));
                  $tt_class = $trang_thai !== '' ? $trang_thai : 'hoan_thanh';
                  $cv_text = $cong_van === '1' ? 'Có' : 'Không';
                  $cv_class = $cong_van === '1' ? 'yes' : 'no';
                  $info_html = $thong_tin_trao_doi !== '' ? nl2br($thong_tin_trao_doi) : '<span class="muted">Chưa có thông tin</span>';
                  $delete_form = "<form method='POST' action='delete_task.php' style='display:inline;margin:0' onsubmit='return confirm(\"Bạn có chắc chắn muốn xóa nhiệm vụ này?\")'><input type='hidden' name='id' value='" . (int)$row['id'] . "'>" . auth_csrf_field() . "<button type='submit' class='act-del' style='background:#fff;cursor:pointer'>Xóa</button></form>";

                  echo "
                  <article class='task-card'>
                    <div class='card-top'>
                      <span class='card-id'>Nhiệm vụ {$row['id']}</span>
                      <span class='badge st-{$tt_class}'>{$tt_hien_thi}</span>
                    </div>
                    <h3 class='card-title'>{$dang_du_lieu}</h3>

                    <dl class='card-meta'>
                      {$details_html}
                      <div><dt>Tổng file nhận</dt><dd>{$so_luong}</dd></div>
                      <div><dt>Tổng file đã giải mã</dt><dd>{$so_luong_hoan_thanh}</dd></div>
                      <div><dt>Công văn</dt><dd><span class='chip chip-{$cv_class}'>{$cv_text}</span></dd></div>
                      <div><dt>Ngày nhận CV</dt><dd>{$fmt($row['ngay_nhan'])}</dd></div>
                      <div><dt>Ngày nhận YC</dt><dd>{$fmt($row['ngay_nhan_yeu_cau'])}</dd></div>
                      <div class='span-2'><dt>Nơi trả lời</dt><dd>{$noi_tra_loi}</dd></div>
                    </dl>

                    <div class='card-info'>
                      <div class='card-info-label'>Thông tin trao đổi</div>
                      <div class='card-info-text'>{$info_html}</div>
                    </div>

                    <div class='card-actions'>
                      <div class='card-actions-left'>
                        <button type='button' class='btn-kb' onclick='openScenarioModal({$row['id']})'>+ Thêm KB</button>
                        <a href='view_scenarios.php?id={$row['id']}' class='link-detail'>Xem kịch bản</a>
                      </div>
                      <div class='card-actions-right'>
                        <a href='#' class='act-edit' onclick='openEditModal(...{$edit_args_json})'>Sửa</a>
                        {$delete_form}
                      </div>
                    </div>
                  </article>
                  ";
              }
          } else {
              echo "<div class='empty-state'>Chưa có nhiệm vụ!</div>";
          }
          $conn->close();
          ?>
        </div>

    </div>
  </div>

  <script>
    // === XỬ LÝ MODAL NHIỆM VỤ ===
    var taskModal = document.getElementById("taskModal");
    var openModalBtn = document.querySelector(".open-modal-btn");
    var closeBtn = document.querySelector(".close-btn");
    var dataTypeRows = document.getElementById('dataTypeRows');
    var typeRowIndex = 0;

    function addDataTypeRow(item = {}) {
        var idx = typeRowIndex++;
        var row = document.createElement('div');
        row.className = 'data-type-row';
        row.innerHTML = `
          <div class="type-name"><label>Tên dạng dữ liệu</label><input type="text" name="chi_tiet_dang_du_lieu[${idx}][ten]" value="${escapeHtml(item.ten || '')}" placeholder="Ví dụ: PDF" required></div>
          <div><label>Số file nhận</label><input type="number" min="0" step="1" name="chi_tiet_dang_du_lieu[${idx}][nhan]" value="${Number(item.nhan || 0)}" required></div>
          <div><label>Số file hoàn thành</label><input type="number" min="0" step="1" name="chi_tiet_dang_du_lieu[${idx}][hoan_thanh]" value="${Number(item.hoan_thanh || 0)}" required></div>
          <button type="button" class="remove-type" title="Xóa dòng">×</button>`;
        row.querySelector('.remove-type').addEventListener('click', () => {
          if (dataTypeRows.children.length <= 1) { alert('Mỗi nhiệm vụ cần ít nhất một dạng dữ liệu.'); return; }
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
        resetDataTypeRows([]);
        taskModal.style.display = "block";
    }
    closeBtn.onclick = function() { taskModal.style.display = "none"; }

    function openEditModal(id, details, trang_thai, cong_van, thong_tin_trao_doi, noi_tra_loi, ngay_nhan, ngay_nhan_yc) {
        document.getElementById('taskForm').reset();
        document.getElementById('taskForm').action = 'edit_task.php';
        document.getElementById('task-id').value = id;
        resetDataTypeRows(details || []);
        document.getElementById('trang_thai').value = trang_thai;
        document.getElementById('cong_van').value = cong_van;
        document.getElementById('thong_tin_trao_doi').value = thong_tin_trao_doi;
        document.getElementById('noi_tra_loi').value = noi_tra_loi;
        document.getElementById('ngay_nhan').value = ngay_nhan;
        document.getElementById('ngay_nhan_yc').value = ngay_nhan_yc;
        taskModal.style.display = "block";
    }

    // === XỬ LÝ MODAL KỊCH BẢN ===
    var scenarioModal = document.getElementById("scenarioModal");
    var closeScenarioBtn = document.querySelector(".close-scenario-btn");

    function openScenarioModal(taskId) {
        document.getElementById('scenarioForm').reset();
        // Gán ID của nhiệm vụ vào thẻ input ẩn
        document.getElementById('scenario-task-id').value = taskId;
        scenarioModal.style.display = "block";
    }

    closeScenarioBtn.onclick = function() { scenarioModal.style.display = "none"; }

    // Đóng modal khi click ra ngoài vùng xám
    window.onclick = function(event) { 
        if (event.target == taskModal) taskModal.style.display = "none"; 
        if (event.target == scenarioModal) scenarioModal.style.display = "none"; 
    }

    // Xác nhận xóa
    function confirmDelete(event) {
        if (!confirm('Xóa dữ liệu này? Toàn bộ kịch bản đi kèm cũng sẽ bị xóa!')) {
            event.preventDefault(); return false;
        }
        return true;
    }
  </script>
</body>
</html>
