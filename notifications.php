<?php
require_once 'config.php';
requireAuth(isset($_GET['ajax']));

if (($_GET['ajax'] ?? '') === 'badge') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'unread_count' => getUnreadNotificationCount($pdo)]);
    exit;
}

$flash = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'mark_read') {
        $nid = (int)($_POST['notification_id'] ?? 0);
        $pdo->prepare('UPDATE notifications SET read_at = NOW() WHERE notification_id = :id')->execute(['id' => $nid]);
    } elseif ($action === 'mark_all_read') {
        $pdo->query('UPDATE notifications SET read_at = NOW() WHERE read_at IS NULL');
        $flash = ['success', 'All notifications marked as read.'];
    } elseif ($action === 'create_manual') {
        $binId = ($_POST['bin_id'] ?? '') !== '' ? (int)$_POST['bin_id'] : null;
        $pdo->prepare(
            'INSERT INTO notifications (bin_id, notification_type, channel, title, message, status, recipient, sent_at)
             VALUES (:b, :type, :chan, :title, :msg, "sent", :rec, NOW())'
        )->execute([
            'b'     => $binId,
            'type'  => $_POST['notification_type'] ?? 'system',
            'chan'  => $_POST['channel'] ?? 'dashboard',
            'title' => trim($_POST['title'] ?? 'System Notice'),
            'msg'   => trim($_POST['message'] ?? ''),
            'rec'   => trim($_POST['recipient'] ?? '') ?: null,
        ]);
        $flash = ['success', 'Notification created and dispatched.'];
    }
}

$filterType = $_GET['type'] ?? '';
$whereSql = '';
$params = [];
if ($filterType !== '') {
    $whereSql = 'WHERE n.notification_type = :type';
    $params['type'] = $filterType;
}

$stmt = $pdo->prepare("
    SELECT n.*, wb.bin_code
    FROM notifications n
    LEFT JOIN waste_bins wb ON wb.bin_id = n.bin_id
    {$whereSql}
    ORDER BY n.created_at DESC, n.notification_id DESC
    LIMIT 50
");
$stmt->execute($params);
$notifications = $stmt->fetchAll();

if (($_GET['ajax'] ?? '') === '1') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok'            => true,
        'unread_count'  => getUnreadNotificationCount($pdo),
        'notifications' => $notifications,
    ]);
    exit;
}

$bins = $pdo->query('SELECT bin_id, bin_code FROM waste_bins ORDER BY bin_code')->fetchAll();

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
      <h5 class="fw-bold mb-3"><i class="bi bi-exclamation-triangle-fill me-2"></i>Send / Log Alert</h5>
      <form method="post">
        <input type="hidden" name="action" value="create_manual">
        <div class="mb-2">
          <label class="form-label">Related Bin (Optional)</label>
          <select name="bin_id" class="form-select">
            <option value="">System-Wide (No Specific Bin)</option>
            <?php foreach ($bins as $b): ?>
              <option value="<?= (int)$b['bin_id'] ?>"><?= e($b['bin_code']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="mb-2">
          <label class="form-label">Notification Type <span class="text-danger">*</span></label>
          <select name="notification_type" class="form-select">
            <option value="system">system</option>
            <option value="bin_near_full">bin_near_full</option>
            <option value="bin_full">bin_full</option>
            <option value="collection_reminder">collection_reminder</option>
            <option value="sensor_error">sensor_error</option>
          </select>
        </div>
        <div class="mb-2">
          <label class="form-label">Channel <span class="text-danger">*</span></label>
          <select name="channel" class="form-select">
            <option value="dashboard">dashboard</option>
            <option value="email">email</option>
            <option value="sms">sms</option>
          </select>
        </div>
        <div class="mb-2">
          <label class="form-label">Recipient (Optional)</label>
          <input type="text" name="recipient" class="form-control" placeholder="Email, phone, or staff name">
        </div>
        <div class="mb-2">
          <label class="form-label">Title <span class="text-danger">*</span></label>
          <input type="text" name="title" class="form-control" maxlength="120" required>
        </div>
        <div class="mb-3">
          <label class="form-label">Message <span class="text-danger">*</span></label>
          <textarea name="message" class="form-control" rows="3" maxlength="500" placeholder="Type your message here..." required></textarea>
        </div>
        <button type="submit" class="btn btn-md btn-primary w-100"><i class="bi bi-plus-lg me-2"></i>Create Notification</button>
      </form>
    </div>
  </div>

  <div class="col-12 col-lg-8">
    <div class="card card-clean p-4">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h5 class="fw-bold mb-0"><i class="bi bi-bell-fill me-2"></i>Notifications &amp; Alerts Log</h5>
        <div class="d-flex gap-2">
          <form method="get" class="d-flex gap-1">
            <select name="type" class="form-select form-select-sm" onchange="this.form.submit()">
              <option value="">All Types</option>
              <?php foreach (['bin_near_full', 'bin_full', 'collection_reminder', 'sensor_error', 'system'] as $t): ?>
                <option value="<?= $t ?>" <?= $filterType === $t ? 'selected' : '' ?>><?= $t ?></option>
              <?php endforeach; ?>
            </select>
          </form>
          <form method="post">
            <input type="hidden" name="action" value="mark_all_read">
            <button type="submit" class="btn btn-sm btn-outline-success"><i class="bi bi-check-circle me-1"></i>Mark All Read</button>
          </form>
        </div>
      </div>

      <div class="list-group" id="notif-feed">
        <?php if (!$notifications): ?>
          <div class="text-muted text-center py-4">No notifications recorded yet.</div>
        <?php endif; ?>
        <?php foreach ($notifications as $n): ?>
          <?php
            $isUnread = ($n['read_at'] === null);
            $typeBadge = match ($n['notification_type']) {
                'bin_full'            => 'bg-danger',
                'bin_near_full'       => 'bg-warning text-dark',
                'sensor_error'        => 'bg-dark',
                'collection_reminder' => 'bg-info text-dark',
                default               => 'bg-secondary',
            };
          ?>
          <div class="list-group-item <?= $isUnread ? 'list-group-item-light border-start border-4 border-primary' : '' ?>">
            <div class="d-flex justify-content-between align-items-start">
              <div>
                <span class="badge <?= $typeBadge ?> me-1"><?= e($n['notification_type']) ?></span>
                <?php if ($n['bin_code']): ?>
                  <span class="badge border text-dark me-1"><?= e($n['bin_code']) ?></span>
                <?php endif; ?>
                <span class="badge bg-light text-muted border"><?= e($n['channel']) ?> (<?= e($n['status']) ?>)</span>
                <h6 class="mt-2 mb-1 fw-bold"><?= e($n['title']) ?></h6>
                <p class="mb-1 small"><?= e($n['message']) ?></p>
                <small class="text-muted">Created: <?= e($n['created_at']) ?> <?= $n['recipient'] ? '• To: ' . e($n['recipient']) : '' ?></small>
              </div>
              <?php if ($isUnread): ?>
                <form method="post">
                  <input type="hidden" name="action" value="mark_read">
                  <input type="hidden" name="notification_id" value="<?= (int)$n['notification_id'] ?>">
                  <button type="submit" class="btn btn-sm btn-outline-primary">Mark Read</button>
                </form>
              <?php else: ?>
                <span class="badge bg-light text-muted border">Read</span>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</div>

<script>
function escNotif(s) {
  return String(s ?? '').replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;');
}

const currentFilter = <?= json_encode($filterType) ?>;
setInterval(async () => {
  try {
    const url = 'notifications.php?ajax=1' + (currentFilter ? '&type=' + encodeURIComponent(currentFilter) : '');
    const res = await fetch(url, { cache: 'no-store' });
    if (!res.ok) return;
    const data = await res.json();
    if (!data || !data.ok) return;
    if (window.updateSwmsUnreadBadges) window.updateSwmsUnreadBadges(data.unread_count);

    const feed = document.getElementById('notif-feed');
    if (!data.notifications.length) {
      feed.innerHTML = '<div class="text-muted text-center py-4">No notifications recorded yet.</div>';
      return;
    }
    feed.innerHTML = data.notifications.map((n) => {
      const isUnread = n.read_at === null;
      const badgeMap = {
        bin_full: 'bg-danger',
        bin_near_full: 'bg-warning text-dark',
        sensor_error: 'bg-dark',
        collection_reminder: 'bg-info text-dark'
      };
      const bCls = badgeMap[n.notification_type] || 'bg-secondary';
      return `
        <div class="list-group-item ${isUnread ? 'list-group-item-light border-start border-4 border-primary' : ''}">
          <div class="d-flex justify-content-between align-items-start">
            <div>
              <span class="badge ${bCls} me-1">${escNotif(n.notification_type)}</span>
              ${n.bin_code ? `<span class="badge border text-dark me-1">${escNotif(n.bin_code)}</span>` : ''}
              <span class="badge bg-light text-muted border">${escNotif(n.channel)} (${escNotif(n.status)})</span>
              <h6 class="mt-2 mb-1 fw-bold">${escNotif(n.title)}</h6>
              <p class="mb-1 small">${escNotif(n.message)}</p>
              <small class="text-muted">Created: ${escNotif(n.created_at)} ${n.recipient ? '• To: ' + escNotif(n.recipient) : ''}</small>
            </div>
            ${isUnread ? `<form method="post"><input type="hidden" name="action" value="mark_read"><input type="hidden" name="notification_id" value="${Number(n.notification_id)}"><button type="submit" class="btn btn-sm btn-outline-primary">Mark Read</button></form>` : '<span class="badge bg-light text-muted border">Read</span>'}
          </div>
        </div>`;
    }).join('');
  } catch (_) {}
}, 5000);
</script>
<?php
$content = ob_get_clean();
$pageTitle = 'Notifications and Alerts';
$activePage = 'notifications';
require 'layout.php';
