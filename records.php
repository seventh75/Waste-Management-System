<?php
require_once 'config.php';
requireAuth();

$flash = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formType = $_POST['form_type'] ?? '';
    if ($formType === 'collection_log') {
        $pdo->prepare(
            'INSERT INTO collection_logs (bin_id, collected_by, weight_collected_kg, notes)
             VALUES (:bin_id, :by, :kg, :notes)'
        )->execute([
            'bin_id' => (int)$_POST['bin_id'],
            'by'     => trim($_POST['collected_by'] ?? '') ?: 'Staff',
            'kg'     => max(0.0, (float)($_POST['weight_collected_kg'] ?? 0)),
            'notes'  => trim($_POST['notes'] ?? '') ?: null,
        ]);
        $flash = ['success', 'Waste collection pickup logged.'];
    } elseif ($formType === 'waste_record') {
        $pdo->prepare(
            'INSERT INTO waste_records (bin_id, weight_added_kg, event_type, waste_type, notes)
             VALUES (:bin_id, :kg, :etype, :wtype, :notes)'
        )->execute([
            'bin_id' => (int)$_POST['bin_id'],
            'kg'     => max(0.0, (float)($_POST['weight_added_kg'] ?? 0)),
            'etype'  => in_array($_POST['event_type'] ?? '', ['deposit', 'removed', 'manual_entry'], true) ? $_POST['event_type'] : 'manual_entry',
            'wtype'  => trim($_POST['waste_type'] ?? '') ?: null,
            'notes'  => trim($_POST['notes'] ?? '') ?: null,
        ]);
        $flash = ['success', 'Waste event record added.'];
    }
}

$bins = $pdo->query('SELECT bin_id, bin_code, location FROM waste_bins ORDER BY bin_code')->fetchAll();
$logs = $pdo->query("
    SELECT cl.*, wb.bin_code, wb.location
    FROM collection_logs cl
    JOIN waste_bins wb ON wb.bin_id = cl.bin_id
    ORDER BY cl.collected_at DESC, cl.collection_log_id DESC LIMIT 30
")->fetchAll();
$wasteRecords = $pdo->query("
    SELECT wr.*, wb.bin_code
    FROM waste_records wr
    JOIN waste_bins wb ON wb.bin_id = wr.bin_id
    ORDER BY wr.detected_at DESC, wr.waste_record_id DESC LIMIT 30
")->fetchAll();

ob_start();
?>
<?php if ($flash): ?>
  <div class="alert alert-<?= e($flash[0]) ?> alert-dismissible fade show">
    <?= e($flash[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button>
  </div>
<?php endif; ?>

<div class="row g-4 mb-4">
  <div class="col-12 col-lg-6">
    <div class="card card-clean p-4 h-100">
      <h5 class="fw-bold mb-3"><i class="fa-solid fa-truck me-2"></i>Record Bin Collection Pickup</h5>
      <form method="post">
        <input type="hidden" name="form_type" value="collection_log">
        <div class="row g-2">
          <div class="col-md-6 mb-2">
            <label class="form-label">Bin <span class="req">*</span></label>
            <select name="bin_id" class="form-select" required>
              <?php foreach ($bins as $b): ?>
                <option value="<?= (int)$b['bin_id'] ?>"><?= e($b['bin_code']) ?> — <?= e($b['location']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-6 mb-2">
            <label class="form-label">Collected By <span class="req">*</span></label>
            <input type="text" name="collected_by" class="form-control" placeholder="Collector name" required>
          </div>
          <div class="col-md-6 mb-2">
            <label class="form-label">Weight Collected (kg) <span class="req">*</span></label>
            <input type="number" step="0.001" min="0" name="weight_collected_kg" class="form-control" required>
          </div>
          <div class="col-md-6 mb-2">
            <label class="form-label">Notes</label>
            <input type="text" name="notes" class="form-control" placeholder="Optional remarks">
          </div>
        </div>
        <button type="submit" class="btn btn-success mt-2"><i class="bi bi-save me-2"></i>Save Collection Log</button>
      </form>
    </div>
  </div>

  <div class="col-12 col-lg-6">
    <div class="card card-clean p-4 h-100">
      <h5 class="fw-bold mb-3"><i class="bi bi-list-task me-2"></i>Manual Waste Event Entry</h5>
      <form method="post">
        <input type="hidden" name="form_type" value="waste_record">
        <div class="row g-2">
          <div class="col-md-6 mb-2">
            <label class="form-label">Bin <span class="req">*</span></label>
            <select name="bin_id" class="form-select" required>
              <?php foreach ($bins as $b): ?>
                <option value="<?= (int)$b['bin_id'] ?>"><?= e($b['bin_code']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-6 mb-2">
            <label class="form-label">Event Type <span class="req">*</span></label>
            <select name="event_type" class="form-select">
              <option value="deposit">Deposit</option>
              <option value="removed">Removed</option>
              <option value="manual_entry">Manual Entry</option>
            </select>
          </div>
          <div class="col-md-6 mb-2">
            <label class="form-label">Weight (kg) <span class="req">*</span></label>
            <input type="number" step="0.001" min="0" name="weight_added_kg" class="form-control" required>
          </div>
          <div class="col-md-6 mb-2">
            <label class="form-label">Waste Type</label>
            <input type="text" name="waste_type" class="form-control" placeholder="e.g. Plastic, Paper, Organic">
          </div>
          <div class="col-12 mb-2">
            <label class="form-label">Notes</label>
            <input type="text" name="notes" class="form-control" placeholder="Optional details">
          </div>
        </div>
        <button type="submit" class="btn btn-primary mt-2"><i class="bi bi-save me-2"></i>Save Waste Record</button>
      </form>
    </div>
  </div>
</div>

<div class="card card-clean p-4 mb-4">
  <h5 class="fw-bold mb-3"><i class="bi bi-list-check me-2"></i>Completed Collection Logs</h5>
  <div class="table-responsive">
    <table class="table table-hover lms-table align-middle">
      <thead class="table-light">
        <tr><th>Log #</th><th>Bin</th><th>Collected At</th><th>Collected By</th><th>Weight (kg)</th><th>Notes</th></tr>
      </thead>
      <tbody>
        <?php foreach ($logs as $l): ?>
          <tr>
            <td><?= (int)$l['collection_log_id'] ?></td>
            <td class="fw-bold"><?= e($l['bin_code']) ?></td>
            <td><?= e($l['collected_at']) ?></td>
            <td><?= e($l['collected_by']) ?></td>
            <td class="fw-bold text-success"><?= number_format((float)$l['weight_collected_kg'], 2) ?> kg</td>
            <td><?= e($l['notes']) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card card-clean p-4">
  <h5 class="fw-bold mb-3"><i class="bi bi-activity me-2"></i>Waste Deposit &amp; Event Records</h5>
  <div class="table-responsive">
    <table class="table table-sm lms-table table-hover align-middle">
      <thead class="table-light">
        <tr><th>Record #</th><th>Bin</th><th>Detected At</th><th>Event</th><th>Weight (kg)</th><th>Category</th><th>Notes</th></tr>
      </thead>
      <tbody>
        <?php foreach ($wasteRecords as $w): ?>
          <tr>
            <td><?= (int)$w['waste_record_id'] ?></td>
            <td class="fw-bold"><?= e($w['bin_code']) ?></td>
            <td><?= e($w['detected_at']) ?></td>
            <td><span class="badge bg-secondary"><?= e($w['event_type']) ?></span></td>
            <td><?= number_format((float)$w['weight_added_kg'], 3) ?> kg</td>
            <td><?= e($w['waste_type'] ?: '-') ?></td>
            <td class="small text-muted"><?= e($w['notes']) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php
$content = ob_get_clean();
$pageTitle = 'Waste Collection Records';
$activePage = 'records';
require 'layout.php';
