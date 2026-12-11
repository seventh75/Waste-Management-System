<?php
require_once 'config.php';
requireAuth();

$flash = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'create') {
        $binId    = (int)$_POST['bin_id'];
        $schedRaw = str_replace('T', ' ', trim($_POST['scheduled_at'] ?? ''));
        if (strlen($schedRaw) === 16) {
            $schedRaw .= ':00';
        }
        $assigned = trim($_POST['assigned_to'] ?? '') ?: 'Unassigned';
        $notes    = trim($_POST['notes'] ?? '') ?: null;

        $pdo->beginTransaction();
        $pdo->prepare(
            'INSERT INTO collection_schedules (bin_id, scheduled_at, assigned_to, status, notes)
             VALUES (:b, :s, :a, "scheduled", :n)'
        )->execute(['b' => $binId, 's' => $schedRaw, 'a' => $assigned, 'n' => $notes]);

        $pdo->prepare(
            'INSERT INTO notifications (bin_id, notification_type, channel, title, message, status, recipient, sent_at)
             VALUES (:b, "collection_reminder", "dashboard", "Collection Scheduled", :msg, "sent", :rec, NOW())'
        )->execute([
            'b'   => $binId,
            'msg' => "Pickup scheduled at {$schedRaw} assigned to {$assigned}.",
            'rec' => $assigned,
        ]);
        $pdo->commit();

        $flash = ['success', 'Collection schedule created and reminder notification logged.'];
    } elseif ($action === 'complete') {
        $schedId = (int)$_POST['schedule_id'];
        $weight  = max(0.0, (float)($_POST['weight_collected_kg'] ?? 0));

        $sched = $pdo->prepare('SELECT * FROM collection_schedules WHERE schedule_id = :id');
        $sched->execute(['id' => $schedId]);
        $row = $sched->fetch();

        if ($row && $row['status'] === 'scheduled') {
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE collection_schedules SET status = "completed" WHERE schedule_id = :id')->execute(['id' => $schedId]);
            $pdo->prepare(
                'INSERT INTO collection_logs (bin_id, schedule_id, collected_by, weight_collected_kg, notes)
                 VALUES (:b, :sid, :by, :kg, :notes)'
            )->execute([
                'b'     => $row['bin_id'],
                'sid'   => $schedId,
                'by'    => $row['assigned_to'],
                'kg'    => $weight,
                'notes' => 'Completed scheduled pickup #' . $schedId,
            ]);
            $pdo->commit();
            $flash = ['success', "Schedule #{$schedId} marked completed and recorded in collection logs."];
        }
    } elseif ($action === 'cancel') {
        $schedId = (int)$_POST['schedule_id'];
        $pdo->prepare('UPDATE collection_schedules SET status = "cancelled" WHERE schedule_id = :id AND status = "scheduled"')->execute(['id' => $schedId]);
        $flash = ['warning', "Schedule #{$schedId} cancelled."];
    }
}

$bins = $pdo->query('SELECT bin_id, bin_code, location FROM waste_bins WHERE is_active = 1')->fetchAll();
$schedules = $pdo->query("
    SELECT cs.*, wb.bin_code, wb.location
    FROM collection_schedules cs
    JOIN waste_bins wb ON wb.bin_id = cs.bin_id
    ORDER BY FIELD(cs.status, 'scheduled', 'completed', 'cancelled'), cs.scheduled_at ASC
")->fetchAll();

ob_start();
?>
<?php if ($flash): ?>
  <div class="alert alert-<?= e($flash[0]) ?> alert-dismissible fade show">
    <?= e($flash[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button>
  </div>
<?php endif; ?>

<div class="row g-4">
  <div class="col-12 col-lg-4">
    <div class="card card-clean p-4">
      <h5 class="fw-bold mb-3"><i class="bi bi-calendar-event me-2"></i>Schedule New Collection</h5>
      <form method="post">
        <input type="hidden" name="action" value="create">
        <div class="mb-3">
          <label class="form-label">Target Waste Bin <span class="req">*</span></label>
          <select name="bin_id" class="form-select" required>
            <?php foreach ($bins as $b): ?>
              <option value="<?= (int)$b['bin_id'] ?>"><?= e($b['bin_code']) ?> — <?= e($b['location']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="mb-3">
          <label class="form-label">Scheduled Date &amp; Time <span class="req">*</span></label>
          <input type="datetime-local" name="scheduled_at" class="form-control" required>
        </div>
        <div class="mb-3">
          <label class="form-label">Assigned Collector <span class="req">*</span></label>
          <input type="text" name="assigned_to" class="form-control" placeholder="e.g. Utility Team A" required>
        </div>
        <div class="mb-3">
          <label class="form-label">Notes</label>
          <textarea name="notes" class="form-control" placeholder="Type your notes..." rows="2"></textarea>
        </div>
        <button type="submit" class="btn btn-success w-100"><i class="bi bi-plus-lg me-2"></i>Create Schedule</button>
      </form>
    </div>
  </div>

  <div class="col-12 col-lg-8">
    <div class="card card-clean p-4">
      <h5 class="fw-bold mb-3"><i class="bi bi-calendar3 me-2"></i>Collection Schedules</h5>
      <div class="table-responsive">
        <table class="table align-middle table-striped lms-table">
          <thead class="table-light">
            <tr>
              <th>ID</th>
              <th>Bin</th>
              <th>Scheduled At</th>
              <th>Assigned To</th>
              <th>Status</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($schedules as $s): ?>
              <?php
                $badge = match ($s['status']) {
                    'completed' => 'bg-success',
                    'cancelled' => 'bg-secondary',
                    default     => 'bg-warning text-dark',
                };
              ?>
              <tr>
                <td>#<?= (int)$s['schedule_id'] ?></td>
                <td class="fw-bold"><?= e($s['bin_code']) ?></td>
                <td><?= e($s['scheduled_at']) ?></td>
                <td><?= e($s['assigned_to']) ?></td>
                <td><span class="badge <?= $badge ?>"><?= strtoupper(e($s['status'])) ?></span></td>
                <td>
                  <?php if ($s['status'] === 'scheduled'): ?>
                    <form method="post" class="d-inline-flex gap-1">
                      <input type="hidden" name="action" value="complete">
                      <input type="hidden" name="schedule_id" value="<?= (int)$s['schedule_id'] ?>">
                      <input type="number" step="0.01" min="0" name="weight_collected_kg" class="form-control form-control-sm" style="width: 85px;" placeholder="kg" required>
                      <button type="submit" class="btn btn-sm btn-success">Done</button>
                    </form>
                    <form method="post" class="d-inline">
                      <input type="hidden" name="action" value="cancel">
                      <input type="hidden" name="schedule_id" value="<?= (int)$s['schedule_id'] ?>">
                      <button type="submit" class="btn btn-sm btn-outline-danger">Cancel</button>
                    </form>
                  <?php else: ?>
                    <span class="text-muted small">—</span>
                  <?php endif; ?>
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
$pageTitle = 'Collection Schedule Management';
$activePage = 'schedules';
require 'layout.php';
