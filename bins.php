<?php
require_once 'config.php';
requireAuth();

$flash = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'add') {
        $code  = strtoupper(trim($_POST['bin_code'] ?? ''));
        $loc   = trim($_POST['location'] ?? '');
        $maxKg = max(0.5, (float)($_POST['max_weight_kg'] ?? 10.0));
        if (!preg_match('/^[A-Za-z0-9_-]{1,20}$/', $code)) {
            $flash = ['danger', 'Bin code must be 1-20 letters, numbers, dashes, or underscores (e.g. BIN_03).'];
        } else {
            $exists = $pdo->prepare('SELECT bin_id FROM waste_bins WHERE bin_code = :c LIMIT 1');
            $exists->execute(['c' => $code]);
            if ($exists->fetch()) {
                $flash = ['warning', "Bin code {$code} already exists."];
            } else {
                $pdo->beginTransaction();
                $pdo->prepare('INSERT INTO waste_bins (bin_code, location, max_weight_kg, is_active) VALUES (:c, :l, :m, 1)')
                    ->execute(['c' => $code, 'l' => $loc ?: null, 'm' => $maxKg]);
                $newBinId = (int)$pdo->lastInsertId();
                $pdo->prepare('INSERT INTO devices (bin_id, device_code, is_online) VALUES (:b, :dc, 0)')
                    ->execute(['b' => $newBinId, 'dc' => 'ESP32_' . $code]);
                $pdo->commit();
                $flash = ['success', "Added bin {$code} and registered device node ESP32_{$code}."];
            }
        }
    } elseif ($action === 'update') {
        $id     = (int)($_POST['bin_id'] ?? 0);
        $loc    = trim($_POST['location'] ?? '');
        $maxKg  = max(0.5, (float)($_POST['max_weight_kg'] ?? 10.0));
        $active = isset($_POST['is_active']) ? 1 : 0;
        $stmt   = $pdo->prepare('UPDATE waste_bins SET location = :l, max_weight_kg = :m, is_active = :a WHERE bin_id = :id');
        $stmt->execute(['l' => $loc ?: null, 'm' => $maxKg, 'a' => $active, 'id' => $id]);
        $flash  = ['success', 'Updated bin configuration.'];
    }
}

$bins = $pdo->query('SELECT * FROM waste_bins ORDER BY bin_id ASC')->fetchAll();

ob_start();
?>
<?php if ($flash): ?>
  <div class="alert alert-<?= e($flash[0]) ?> alert-dismissible fade show">
    <?= e($flash[1]) ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
  </div>
<?php endif; ?>

<div class="row g-4">
  <div class="col-12 col-lg-4">
    <div class="card card-clean p-4">
      <h5 class="fw-bold mb-3"><i class="bi bi-trash-fill me-2"></i>Register New Waste Bin</h5>
      <form method="post">
        <input type="hidden" name="action" value="add">
        <div class="mb-3">
          <label class="form-label">Bin Code (must match ESP32) <span class="req">*</span></label>
          <input type="text" name="bin_code" class="form-control" placeholder="e.g. BIN_03" pattern="[A-Za-z0-9_-]{1,20}" required>
        </div>
        <div class="mb-3">
          <label class="form-label">Location / Station</label>
          <input type="text" name="location" class="form-control" placeholder="e.g. Main Hallway - Dry Waste">
        </div>
        <div class="mb-3">
          <label class="form-label">Max Load Limit (kg)</label>
          <input type="number" step="0.5" min="0.5" max="20" name="max_weight_kg" class="form-control" value="10.0" required>
        </div>
        <button type="submit" class="btn btn-success w-100"><i class="bi bi-plus-lg me-1"></i>Add Waste Bin</button>
      </form>
    </div>
  </div>

  <div class="col-12 col-lg-8">
    <div class="card card-clean p-4">
      <h5 class="fw-bold mb-3"><i class="bi bi-check-circle-fill me-2"></i>Registered Waste Bins</h5>
      <div class="table-responsive">
        <table class="table lms-table align-middle">
          <thead class="table-light">
            <tr>
              <th>ID</th>
              <th>Bin Code</th>
              <th>Location</th>
              <th>Max (kg)</th>
              <th>Status</th>
              <th>Installed</th>
              <th>Action</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($bins as $b): ?>
              <?php $fid = 'bin-form-' . (int)$b['bin_id']; ?>
              <tr>
                <td><?= (int)$b['bin_id'] ?></td>
                <td class="h6 mb-0"><?= e($b['bin_code']) ?></td>
                <td><input form="<?= $fid ?>" type="text" name="location" class="form-control form-control-sm" value="<?= e($b['location']) ?>"></td>
                <td><input form="<?= $fid ?>" type="number" step="0.5" min="0.5" max="20" name="max_weight_kg" class="form-control form-control-sm" style="width:85px;" value="<?= e($b['max_weight_kg'] ?? '10.00') ?>"></td>
                <td>
                  <div class="form-check form-switch">
                    <input form="<?= $fid ?>" class="form-check-input" type="checkbox" name="is_active" <?= (int)$b['is_active'] === 1 ? 'checked' : '' ?>>
                    <label class="form-check-label small"><?= (int)$b['is_active'] === 1 ? 'Active' : 'Inactive' ?></label>
                  </div>
                </td>
                <td class="small text-muted"><?= e($b['installed_at']) ?></td>
                <td>
                  <form id="<?= $fid ?>" method="post">
                    <input type="hidden" name="action" value="update">
                    <input type="hidden" name="bin_id" value="<?= (int)$b['bin_id'] ?>">
                    <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-save me-1"></i>Save</button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>
<?php
$content = ob_get_clean();
$pageTitle = 'Bin Management';
$activePage = 'bins';
require 'layout.php';
