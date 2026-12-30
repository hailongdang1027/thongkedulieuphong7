<?php
require_once __DIR__ . '/auth.php';
auth_require_login();
require_once __DIR__ . '/db_connect.php';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Chi tiết kịch bản</title>
  <link rel="stylesheet" href="style.css">
  <style>
    .scenario-table { width: 100%; border-collapse: collapse; margin-top: 20px; }
    .scenario-table th, .scenario-table td { border: 1px solid #ddd; padding: 12px; text-align: left; }
    .scenario-table th { background-color: #217346; color: white; }
    .scenario-table tr:nth-child(even) { background-color: #f9f9f9; }
    .back-btn {
      display: inline-block; padding: 10px 20px; background-color: #6c757d; color: white;
      text-decoration: none; border-radius: 5px; margin-bottom: 20px; font-family: 'Poppins', sans-serif;
    }
    .back-btn:hover { background-color: #5a6268; }
    .btn-action { padding: 5px 10px; border: none; border-radius: 3px; cursor: pointer; text-decoration: none; font-size: 13px; color: white; }
    .btn-edit { background-color: #ffc107; color: #000; }
    .btn-delete { background-color: #dc3545; }
    .btn-edit:hover { background-color: #e0a800; }
    .btn-delete:hover { background-color: #c82333; }
  </style>
</head>
<body>
  <div class="container">
    <div class="container-card">
      <a href="index.php" class="back-btn">⬅ Quay lại danh sách yêu cầu</a>

      <?php
      $giaima_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
      if ($giaima_id <= 0) {
          echo "<h2>Không tìm thấy yêu cầu!</h2>";
          exit;
      }

      $taskStmt = $conn->prepare("SELECT trich_yeu, ten_chuyen_an, dang_du_lieu, ket_qua FROM testgiaima WHERE id = ?");
      $taskStmt->bind_param('i', $giaima_id);
      $taskStmt->execute();
      $task_row = $taskStmt->get_result()->fetch_assoc();
      $taskStmt->close();

      $titleRaw = trim((string)($task_row['trich_yeu'] ?? ''));
      if ($titleRaw === '') $titleRaw = trim((string)($task_row['ten_chuyen_an'] ?? ''));
      if ($titleRaw === '') $titleRaw = trim((string)($task_row['dang_du_lieu'] ?? 'Không xác định'));
      $task_name = htmlspecialchars($titleRaw, ENT_QUOTES, 'UTF-8');
      $task_ket_qua = trim((string)($task_row['ket_qua'] ?? ''));

      echo "<h1 class='heading-text'>Các kịch bản của yêu cầu: <span style='color:#217346'>{$task_name}</span></h1>";
      echo "<p style='margin-bottom:14px;font-size:15px'>Kết quả (mật khẩu) của yêu cầu: <strong>" . ($task_ket_qua !== '' ? htmlspecialchars($task_ket_qua, ENT_QUOTES, 'UTF-8') : 'Chưa có') . "</strong></p>";

      $scStmt = $conn->prepare("SELECT id, noi_dung FROM chi_tiet_kich_ban WHERE giaima_id = ? ORDER BY id ASC");
      $scStmt->bind_param('i', $giaima_id);
      $scStmt->execute();
      $result = $scStmt->get_result();

      if ($result && $result->num_rows > 0) {
          echo "<table class='scenario-table'>";
          echo "<tr><th style='width: 50px'>STT</th><th>Nội dung kịch bản</th><th style='width: 120px'>Thao tác</th></tr>";

          $stt = 1;
          while ($row = $result->fetch_assoc()) {
              $noi_dung_hien_thi = nl2br(htmlspecialchars((string)$row['noi_dung'], ENT_QUOTES, 'UTF-8'));
              $noi_dung_goc = htmlspecialchars((string)$row['noi_dung'], ENT_QUOTES, 'UTF-8');
              $delete_form = "<form method='POST' action='delete_scenario.php' style='display:inline;margin:0' onsubmit='return confirm(\"Bạn có chắc chắn muốn xóa kịch bản này không?\")'><input type='hidden' name='id' value='" . (int)$row['id'] . "'><input type='hidden' name='task_id' value='" . (int)$giaima_id . "'>" . auth_csrf_field() . "<button type='submit' class='btn-action btn-delete'>Xóa</button></form>";

              echo "<tr>";
              echo "<td>{$stt}</td>";
              echo "<td>{$noi_dung_hien_thi}</td>";
              echo "<td>
                      <button class='btn-action btn-edit trigger-edit' data-id='" . (int)$row['id'] . "' data-noidung='{$noi_dung_goc}'>Sửa</button>
                      {$delete_form}
                    </td>";
              echo "</tr>";
              $stt++;
          }
          echo "</table>";
      } else {
          echo "<div style='padding: 20px; background: #fff3cd; color: #856404; border: 1px solid #ffeeba; border-radius: 5px;'>";
          echo "Yêu cầu này hiện chưa có kịch bản nào. Hãy quay lại và bấm '+ Thêm KB' nhé!";
          echo "</div>";
      }
      $scStmt->close();
      $conn->close();
      ?>

      <div id="editScenarioModal" class="modal">
        <div class="modal-content">
          <span class="close-edit-btn">&times;</span>
          <form action="update_scenario.php" method="POST" class="grid-form"><?= auth_csrf_field() ?>
            <input type="hidden" id="edit-scenario-id" name="id">
            <input type="hidden" name="giaima_id" value="<?= (int)$giaima_id ?>">

            <div class="form-group full-width">
              <label for="edit-noi-dung">Nội dung kịch bản:</label>
              <textarea id="edit-noi-dung" name="noi_dung" rows="3" required></textarea>
            </div>

            <button class="add-task-btn full-width" type="submit" style="background-color: #ffc107; color: #000;">Cập nhật Kịch bản</button>
          </form>
        </div>
      </div>
    </div>
  </div>

  <script>
    var editModal = document.getElementById("editScenarioModal");
    var closeEditBtn = document.querySelector(".close-edit-btn");
    document.querySelectorAll(".trigger-edit").forEach(function(btn) {
      btn.onclick = function() {
        document.getElementById("edit-scenario-id").value = this.getAttribute("data-id");
        document.getElementById("edit-noi-dung").value = this.getAttribute("data-noidung");
        editModal.style.display = "block";
      };
    });
    closeEditBtn.onclick = function() { editModal.style.display = "none"; };
    window.onclick = function(event) { if (event.target == editModal) editModal.style.display = "none"; };
  </script>
</body>
</html>