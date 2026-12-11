<?php
require_once 'config.php';
requireAuth();

function fetchLandingSnapshot(PDO $pdo): array
{
    $bins = $pdo->query("
        SELECT wb.bin_id, wb.bin_code, wb.location, wb.max_weight_kg, wb.is_active,
               sr.reading_id, sr.fill_percent, sr.weight_kg, sr.distance_cm, sr.presence_cm,
               sr.ir_detected, sr.bin_status, sr.led_on, sr.buzzer_on, sr.lid_state, sr.lcd_message,
               sr.recorded_at,
               TIMESTAMPDIFF(SECOND, COALESCE(d.last_seen_at, sr.recorded_at), NOW()) AS seconds_ago
        FROM waste_bins wb
        LEFT JOIN devices d ON d.bin_id = wb.bin_id
        LEFT JOIN sensor_readings sr ON sr.reading_id = (
            SELECT s2.reading_id FROM sensor_readings s2 WHERE s2.bin_id = wb.bin_id ORDER BY s2.reading_id DESC LIMIT 1
        )
        WHERE wb.is_active = 1
        ORDER BY wb.bin_code ASC
    ")->fetchAll();

    $availableCount = 0;
    $nearFullCount  = 0;
    $fullCount      = 0;
    $errorCount     = 0;
    $onlineCount    = 0;

    foreach ($bins as &$b) {
        $sec = $b['seconds_ago'];
        $online = ($sec !== null && (int)$sec <= 30);
        $b['is_online'] = $online;
        if ($online) {
            ++$onlineCount;
        }
        switch ($b['bin_status'] ?? '') {
            case 'normal':    ++$availableCount; break;
            case 'near_full': ++$nearFullCount;  break;
            case 'full':      ++$fullCount;      break;
            case 'error':     ++$errorCount;     break;
        }
    }
    unset($b);

    $todayCollected = (float)$pdo->query("SELECT COALESCE(SUM(weight_collected_kg), 0) FROM collection_logs WHERE DATE(collected_at) = CURDATE()")->fetchColumn();
    $pendingScheds  = (int)$pdo->query("SELECT COUNT(*) FROM collection_schedules WHERE status = 'scheduled'")->fetchColumn();

    $chartRows = $pdo->query("
        SELECT DATE(detected_at) AS day_label,
               COALESCE(SUM(CASE WHEN event_type = 'deposit' THEN weight_added_kg ELSE 0 END), 0) AS deposited_kg
        FROM waste_records
        WHERE detected_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
        GROUP BY DATE(detected_at)
        ORDER BY day_label ASC
    ")->fetchAll();

    $recentActivities = $pdo->query("
        SELECT * FROM (
            SELECT
                sr.recorded_at AS event_time,
                'Sensor Update' AS activity,
                CONCAT(wb.bin_code, ': ', COALESCE(CONCAT(ROUND(sr.fill_percent, 0), '%'), 'N/A')) AS details,
                sr.fill_percent AS fill_pct,
                sr.bin_status AS raw_status
            FROM sensor_readings sr
            JOIN waste_bins wb ON wb.bin_id = sr.bin_id

            UNION ALL

            SELECT
                wr.detected_at AS event_time,
                CASE wr.event_type
                    WHEN 'deposit' THEN 'Waste Deposit'
                    WHEN 'removed' THEN 'Waste Removed'
                    ELSE 'Manual Entry'
                END AS activity,
                CONCAT(
                    wb.bin_code, ': ',
                    COALESCE(CONCAT(ROUND(wr.weight_added_kg, 2), ' kg'), '0 kg'),
                    CASE WHEN wr.waste_type IS NOT NULL AND wr.waste_type != ''
                        THEN CONCAT(' (', wr.waste_type, ')') ELSE '' END
                ) AS details,
                NULL AS fill_pct,
                NULL AS raw_status
            FROM waste_records wr
            JOIN waste_bins wb ON wb.bin_id = wr.bin_id

            UNION ALL

            SELECT
                cl.collected_at AS event_time,
                'Collection Pickup' AS activity,
                CONCAT(
                    wb.bin_code, ': ',
                    COALESCE(CONCAT(ROUND(cl.weight_collected_kg, 2), ' kg'), '0 kg'),
                    CASE WHEN cl.collected_by IS NOT NULL AND cl.collected_by != ''
                        THEN CONCAT(' by ', cl.collected_by) ELSE '' END
                ) AS details,
                0 AS fill_pct,
                'normal' AS raw_status
            FROM collection_logs cl
            JOIN waste_bins wb ON wb.bin_id = cl.bin_id
        ) AS combined_activities
        ORDER BY event_time DESC
        LIMIT 10
    ")->fetchAll();

    return [
        'ok'           => true,
        'time'         => date('h:i:s A'),
        'unread_count' => getUnreadNotificationCount($pdo),
        'kpis'         => [
            'total_bins'         => count($bins),
            'available_bins'     => $availableCount,
            'near_full_bins'     => $nearFullCount,
            'full_bins'          => $fullCount,
            'error_bins'         => $errorCount,
            'online_nodes'       => $onlineCount,
            'today_collected_kg' => round($todayCollected, 2),
            'pending_schedules'  => $pendingScheds,
        ],
        'bins'              => $bins,
        'recent_activities' => $recentActivities,
        'chart_days'        => array_column($chartRows, 'day_label'),
        'chart_weights'     => array_map('floatval', array_column($chartRows, 'deposited_kg')),
    ];
}

if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(fetchLandingSnapshot($pdo));
    exit;
}

$snap             = fetchLandingSnapshot($pdo);
$kpis             = $snap['kpis'];
$bins             = $snap['bins'];
$recentActivities = $snap['recent_activities'];
$labels           = $snap['chart_days'];
$values           = $snap['chart_weights'];

function renderWasteLevelBadge(?float $fillPct, ?string $rawStatus): string
{
    if ($rawStatus === 'error') {
        return '<span class="badge bg-dark">Error</span>';
    }
    if ($fillPct === null) {
        return '<span class="badge bg-secondary">Event</span>';
    }
    if ($fillPct >= 90) {
        return '<span class="badge bg-danger">Full</span>';
    }
    if ($fillPct >= 70) {
        return '<span class="badge bg-warning text-dark">High</span>';
    }
    if ($fillPct >= 35) {
        return '<span class="badge bg-info text-dark">Medium</span>';
    }
    return '<span class="badge bg-success">Low</span>';
}

ob_start();
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <span class="text-muted small">
    Live hardware dashboard refreshes automatically every 5 seconds from ESP32 nodes.
    (<strong id="online-nodes-label"><?= (int)$kpis['online_nodes'] ?>/<?= (int)$kpis['total_bins'] ?></strong> online)
  </span>
  <span class="badge bg-info text-dark" id="landing-sync-time">Last Sync: <?= e($snap['time']) ?></span>
</div>

<!-- Live Status Alert Strip -->
<div id="landing-alerts" class="mb-3">
  <?php foreach ($bins as $bin): ?>
    <?php $st = $bin['bin_status'] ?? null; ?>
    <?php if ($st === 'full'): ?>
      <div class="alert alert-danger py-2 px-3 mb-2">
        <strong>ALERT — <?= e($bin['bin_code']) ?> is FULL!</strong>
        <?= e($bin['location'] ?: 'Bin') ?> reached <?= number_format((float)($bin['fill_percent'] ?? 0), 0) ?>% (<?= number_format((float)($bin['weight_kg'] ?? 0), 2) ?> kg). Immediate pickup required.
      </div>
    <?php elseif ($st === 'near_full'): ?>
      <div class="alert alert-warning py-2 px-3 mb-2">
        <strong>Warning — <?= e($bin['bin_code']) ?> is NEARLY FULL.</strong>
        <?= e($bin['location'] ?: 'Bin') ?> is at <?= number_format((float)($bin['fill_percent'] ?? 0), 0) ?>%. Schedule pickup soon.
      </div>
    <?php elseif ($st === 'error'): ?>
      <div class="alert alert-dark py-2 px-3 mb-2">
        <strong>Sensor Error — <?= e($bin['bin_code']) ?>.</strong>
        Inspect ultrasonic, HX711, or IR wiring.
      </div>
    <?php endif; ?>
  <?php endforeach; ?>
</div>

<!-- KPI Row (Fixed distinct counts + live IDs) -->
<div class="row g-3 mb-4">
  <div class="col-6 col-md-4 col-xl-2">
    <div class="stat-card mb-0" style="background-color: #268d3c;">
      <i class="bi bi-trash-fill stat-icon"></i>
      <div>
        <div class="fs-3 fw-bold text-light" id="kpi-total-bins"><?= (int)$kpis['total_bins'] ?></div>
        <small class="text-light stat-label">Total Bins</small>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-4 col-xl-2">
    <div class="stat-card mb-0" style="background-color: #3cac20;">
      <i class="bi bi-check-circle-fill stat-icon"></i>
      <div>
        <div class="fs-3 fw-bold text-light" id="kpi-available"><?= (int)$kpis['available_bins'] ?></div>
        <small class="text-light stat-label">Available</small>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-4 col-xl-2">
    <div class="stat-card bg-warning mb-0">
      <i class="bi bi-exclamation-triangle-fill stat-icon text-dark"></i>
      <div>
        <div class="fs-3 fw-bold text-dark" id="kpi-near-full"><?= (int)$kpis['near_full_bins'] ?></div>
        <small class="text-dark stat-label">Near-Full</small>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-4 col-xl-2">
    <div class="stat-card bg-danger mb-0">
      <i class="bi bi-exclamation-octagon-fill stat-icon"></i>
      <div>
        <div class="fs-3 fw-bold text-light" id="kpi-full"><?= (int)$kpis['full_bins'] ?></div>
        <small class="text-light stat-label">Full Bins</small>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-4 col-xl-2">
    <div class="stat-card mb-0" style="background-color: #045224;">
      <i class="bi bi-truck stat-icon"></i>
      <div>
        <div class="fs-4 fw-bold text-light" id="kpi-collected-today"><?= number_format((float)$kpis['today_collected_kg'], 2) ?> kg</div>
        <small class="text-light stat-label">Collected Today</small>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-4 col-xl-2">
    <div class="stat-card bg-info mb-0">
      <i class="bi bi-calendar-event-fill stat-icon text-dark"></i>
      <div>
        <div class="fs-3 fw-bold text-dark" id="kpi-pending-scheds"><?= (int)$kpis['pending_schedules'] ?></div>
        <small class="text-dark stat-label">Pending Pickups</small>
      </div>
    </div>
  </div>
</div>

<!-- Live Bin Status Cards -->
<div class="row g-4 mb-4" id="landing-bins-grid">
  <?php foreach ($bins as $bin): ?>
    <?php
      $fill = (float)($bin['fill_percent'] ?? 0);
      $barColor = $fill >= 90 ? 'bg-danger' : ($fill >= 70 ? 'bg-warning' : 'bg-success');
    ?>
    <div class="col-12 col-lg-6">
      <div class="card card-clean h-100">
        <div class="card-header bg-white d-flex justify-content-between align-items-center py-3">
          <div>
            <h5 class="mb-0 fw-bold">
              <i class="bi bi-trash-fill me-2 fs-5"></i><?= e($bin['bin_code']) ?>
              <span class="badge ms-1 <?= $bin['is_online'] ? 'bg-success-subtle text-success border border-success' : 'bg-secondary-subtle text-secondary border' ?>">
                <?= $bin['is_online'] ? 'ONLINE' : 'OFFLINE' ?>
              </span>
            </h5>
            <small class="text-muted"><?= e($bin['location'] ?: 'Unassigned Location') ?></small>
          </div>
          <?= statusBadge($bin['bin_status'] ?? null) ?>
        </div>
        <div class="card-body">
          <div class="d-flex justify-content-between small fw-semibold mb-1">
            <span class="fs-6"><i class="bi bi-bar-chart-steps me-2"></i>Fill Level</span>
            <span class="fs-6"><?= number_format($fill, 1) ?>%</span>
          </div>
          <div class="progress mb-3 mt-2" style="height: 36px;">
            <div class="progress-bar <?= $barColor ?>" style="width: <?= min(100, max(0, $fill)) ?>%;">
              <?= number_format($fill, 0) ?>%
            </div>
          </div>
          <div class="row text-center g-2 mb-3">
            <div class="col-4 bg-light rounded p-2">
              <i class="fa-solid fa-weight-hanging"></i>
              <div class="small text-muted mt-1">Weight</div>
              <div class="fw-bold"><?= $bin['weight_kg'] !== null ? number_format((float)$bin['weight_kg'], 2) . ' kg' : 'N/A' ?></div>
            </div>
            <div class="col-4 bg-light rounded p-2">
              <i class="bi bi-arrows text-dark"></i>
              <div class="small text-muted mt-1">Distance</div>
              <div class="fw-bold"><?= $bin['distance_cm'] !== null ? number_format((float)$bin['distance_cm'], 1) . ' cm' : 'N/A' ?></div>
            </div>
            <div class="col-4 bg-light rounded p-2">
              <i class="bi bi-broadcast-pin text-primary"></i>
              <div class="small text-muted mt-1">IR / Lid</div>
              <div class="fw-bold">
                <?= (int)($bin['ir_detected'] ?? 0) === 1 ? 'DETECTED' : 'CLEAR' ?>
                <?php if (!empty($bin['lid_state'])): ?>
                  <div class="small text-muted fw-normal">Lid: <?= e($bin['lid_state']) ?></div>
                <?php endif; ?>
              </div>
            </div>
          </div>
          <div class="lcd-screen"><?= e($bin['lcd_message'] ?: 'Waiting for ESP32 telemetry...') ?></div>
        </div>
        <div class="card-footer bg-warning small text-dark p-2">
          <span class="fw-bold mx-2"><i class="bi bi-clock-history me-1"></i>Last update:</span><?= e($bin['recorded_at'] ?: 'Never') ?>
        </div>
      </div>
    </div>
  <?php endforeach; ?>
</div>

<!-- Analytics Charts Row -->
<div class="row g-4 mb-4">
  <div class="col-12 col-lg-5">
    <div class="card card-clean p-4 h-100">
      <h6 class="fw-bold mb-3"><i class="bi bi-bar-chart-fill me-2 text-success"></i>Live Bin Fill Comparison (%)</h6>
      <canvas id="fillChart" height="160"></canvas>
    </div>
  </div>
  <div class="col-12 col-lg-7">
    <div class="card card-clean p-4 h-100">
      <h6 class="fw-bold mb-3"><i class="fa-solid fa-truck me-2 text-primary"></i>7-Day Waste Deposit Trend (kg)</h6>
      <canvas id="wasteChart" height="160"></canvas>
    </div>
  </div>
</div>

<!-- Recent Activities and Trash Bin Monitoring -->
<div class="row g-4">
  <div class="col-lg-6">
    <div class="card card-clean shadow-sm w-100 h-100">
      <div class="card-body">
        <h2 class="h6 card-title ms-2 mt-2 mb-3">
          <i class="bi bi-clock-history me-2"></i>Recent Waste Management Activities
        </h2>
        <div class="table-responsive">
          <table class="table table-striped align-middle mb-0">
            <thead>
              <tr>
                <th>Date &amp; Time</th>
                <th>Activity</th>
                <th>Details</th>
                <th>Level</th>
              </tr>
            </thead>
            <tbody id="recent-activities-body">
              <?php if (empty($recentActivities)): ?>
                <tr><td colspan="4" class="text-center text-muted py-4">No recent activities found.</td></tr>
              <?php else: ?>
                <?php foreach ($recentActivities as $act): ?>
                  <tr>
                    <td class="small text-nowrap"><?= e($act['event_time']) ?></td>
                    <td class="fw-semibold"><?= e($act['activity']) ?></td>
                    <td><?= e($act['details']) ?></td>
                    <td><?= renderWasteLevelBadge($act['fill_pct'] !== null ? (float)$act['fill_pct'] : null, $act['raw_status'] ?? null) ?></td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>

  <div class="col-lg-6">
    <div class="card card-clean shadow-sm w-100 h-100">
      <div class="card-body">
        <h2 class="h6 card-title ms-2 mt-2 mb-3">
          <i class="bi bi-trash3-fill me-2"></i>Trash Bin Monitoring Summary
        </h2>
        <div class="table-responsive">
          <table class="table table-striped align-middle mb-0">
            <thead>
              <tr>
                <th>Bin</th>
                <th>Fill</th>
                <th>Weight</th>
                <th>Distance</th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody id="bin-monitoring-body">
              <?php if (empty($bins)): ?>
                <tr><td colspan="5" class="text-center text-muted py-4">No bins registered.</td></tr>
              <?php else: ?>
                <?php foreach ($bins as $row): ?>
                  <tr>
                    <td class="fw-bold"><?= e($row['bin_code']) ?></td>
                    <td><?= $row['fill_percent'] !== null ? number_format((float)$row['fill_percent'], 1) . '%' : 'N/A' ?></td>
                    <td><?= $row['weight_kg'] !== null ? number_format((float)$row['weight_kg'], 2) . ' kg' : 'N/A' ?></td>
                    <td><?= $row['distance_cm'] !== null ? number_format((float)$row['distance_cm'], 1) . ' cm' : 'N/A' ?></td>
                    <td><?= statusBadge($row['bin_status'] ?? null) ?></td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
</div>

<div class="toast-container position-fixed bottom-0 end-0 p-3" id="landing-toasts"></div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
<script>
const notifiedAlerts = new Set();

function escHtml(str) {
  return String(str ?? '')
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#039;');
}

function statusBadgeHtml(status) {
  const map = {
    full: '<span class="badge bg-danger">FULL</span>',
    near_full: '<span class="badge bg-warning text-dark">NEARLY FULL</span>',
    error: '<span class="badge bg-dark">SENSOR ERROR</span>',
    normal: '<span class="badge bg-success">AVAILABLE</span>'
  };
  return map[status] || '<span class="badge bg-secondary">NO DATA</span>';
}

function activityLevelBadgeHtml(fillPct, rawStatus) {
  if (rawStatus === 'error') return '<span class="badge bg-dark">Error</span>';
  if (fillPct === null || fillPct === undefined) return '<span class="badge bg-secondary">Event</span>';
  const f = parseFloat(fillPct);
  if (f >= 90) return '<span class="badge bg-danger">Full</span>';
  if (f >= 70) return '<span class="badge bg-warning text-dark">High</span>';
  if (f >= 35) return '<span class="badge bg-info text-dark">Medium</span>';
  return '<span class="badge bg-success">Low</span>';
}

function pushToast(title, body, variant) {
  const c = document.getElementById('landing-toasts');
  if (!c) return;
  const el = document.createElement('div');
  el.className = `toast align-items-center text-bg-${variant} border-0 show`;
  el.innerHTML = `<div class="d-flex"><div class="toast-body"><strong>${escHtml(title)}:</strong> ${escHtml(body)}</div><button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button></div>`;
  c.appendChild(el);
  setTimeout(() => el.remove(), 6000);
}

const fillChart = new Chart(document.getElementById('fillChart'), {
  type: 'bar',
  data: {
    labels: <?= json_encode(array_column($bins, 'bin_code')) ?>,
    datasets: [{
      label: 'Fill (%)',
      data: <?= json_encode(array_map(fn($b) => round((float)($b['fill_percent'] ?? 0), 1), $bins)) ?>,
      backgroundColor: <?= json_encode(array_map(fn($b) => ((float)($b['fill_percent'] ?? 0) >= 90 ? '#dc3545' : ((float)($b['fill_percent'] ?? 0) >= 70 ? '#ffc107' : '#238b45')), $bins)) ?>,
      borderRadius: 6
    }]
  },
  options: { responsive: true, scales: { y: { beginAtZero: true, max: 100 } } }
});

const wasteChart = new Chart(document.getElementById('wasteChart'), {
  type: 'bar',
  data: {
    labels: <?= json_encode($labels ?: ['No Data']) ?>,
    datasets: [{
      label: 'Waste Deposited (kg)',
      data: <?= json_encode($values ?: [0]) ?>,
      backgroundColor: '#198754',
      borderRadius: 6
    }]
  },
  options: { responsive: true, scales: { y: { beginAtZero: true } } }
});

setInterval(async () => {
  try {
    const res = await fetch('landing.php?ajax=1', { cache: 'no-store' });
    if (!res.ok) return;
    const d = await res.json();
    if (!d || !d.ok) return;

    document.getElementById('landing-sync-time').textContent = 'Last Sync: ' + d.time;
    document.getElementById('online-nodes-label').textContent = `${d.kpis.online_nodes}/${d.kpis.total_bins}`;
    document.getElementById('kpi-total-bins').textContent = d.kpis.total_bins;
    document.getElementById('kpi-available').textContent = d.kpis.available_bins;
    document.getElementById('kpi-near-full').textContent = d.kpis.near_full_bins;
    document.getElementById('kpi-full').textContent = d.kpis.full_bins;
    document.getElementById('kpi-collected-today').textContent = Number(d.kpis.today_collected_kg).toFixed(2) + ' kg';
    document.getElementById('kpi-pending-scheds').textContent = d.kpis.pending_schedules;
    if (window.updateSwmsUnreadBadges) window.updateSwmsUnreadBadges(d.unread_count);

    let alertsHtml = '';
    const cardsHtml = d.bins.map((bin) => {
      const fill = Math.min(100, Math.max(0, parseFloat(bin.fill_percent ?? 0)));
      const barCls = fill >= 90 ? 'bg-danger' : (fill >= 70 ? 'bg-warning' : 'bg-success');
      const wt = bin.weight_kg !== null ? parseFloat(bin.weight_kg).toFixed(2) + ' kg' : 'N/A';
      const dist = bin.distance_cm !== null ? parseFloat(bin.distance_cm).toFixed(1) + ' cm' : 'N/A';
      const irTxt = Number(bin.ir_detected ?? 0) === 1 ? 'DETECTED' : 'CLEAR';
      const lidHtml = bin.lid_state ? `<div class="small text-muted fw-normal">Lid: ${escHtml(bin.lid_state)}</div>` : '';
      const onBadge = bin.is_online
        ? '<span class="badge ms-1 bg-success-subtle text-success border border-success">ONLINE</span>'
        : '<span class="badge ms-1 bg-secondary-subtle text-secondary border">OFFLINE</span>';

      if (bin.bin_status === 'full') {
        alertsHtml += `<div class="alert alert-danger py-2 px-3 mb-2"><strong>ALERT — ${escHtml(bin.bin_code)} is FULL!</strong> ${escHtml(bin.location || 'Bin')} reached ${fill.toFixed(0)}% (${escHtml(wt)}). Immediate pickup required.</div>`;
        const key = `${bin.bin_code}:full:${bin.reading_id}`;
        if (!notifiedAlerts.has(key)) { notifiedAlerts.add(key); pushToast(`${bin.bin_code} FULL`, `${fill.toFixed(0)}% capacity (${wt})`, 'danger'); }
      } else if (bin.bin_status === 'near_full') {
        alertsHtml += `<div class="alert alert-warning py-2 px-3 mb-2"><strong>Warning — ${escHtml(bin.bin_code)} is NEARLY FULL.</strong> ${escHtml(bin.location || 'Bin')} is at ${fill.toFixed(0)}%. Schedule pickup soon.</div>`;
        const key = `${bin.bin_code}:near_full:${bin.reading_id}`;
        if (!notifiedAlerts.has(key)) { notifiedAlerts.add(key); pushToast(`${bin.bin_code} Nearly Full`, `${fill.toFixed(0)}% capacity`, 'warning'); }
      } else if (bin.bin_status === 'error') {
        alertsHtml += `<div class="alert alert-dark py-2 px-3 mb-2"><strong>Sensor Error — ${escHtml(bin.bin_code)}.</strong> Inspect ultrasonic, HX711, or IR wiring.</div>`;
      }

      return `
        <div class="col-12 col-lg-6">
          <div class="card card-clean h-100">
            <div class="card-header bg-white d-flex justify-content-between align-items-center py-3">
              <div>
                <h5 class="mb-0 fw-bold"><i class="bi bi-trash-fill me-2 fs-5"></i>${escHtml(bin.bin_code)} ${onBadge}</h5>
                <small class="text-muted">${escHtml(bin.location || 'Unassigned Location')}</small>
              </div>
              ${statusBadgeHtml(bin.bin_status)}
            </div>
            <div class="card-body">
              <div class="d-flex justify-content-between small fw-semibold mb-1">
                <span class="fs-6"><i class="bi bi-bar-chart-steps me-2"></i>Fill Level</span>
                <span class="fs-6">${fill.toFixed(1)}%</span>
              </div>
              <div class="progress mb-3 mt-2" style="height: 36px;">
                <div class="progress-bar ${barCls}" style="width: ${fill}%;">${Math.round(fill)}%</div>
              </div>
              <div class="row text-center g-2 mb-3">
                <div class="col-4 bg-light rounded p-2">
                  <i class="fa-solid fa-weight-hanging"></i>
                  <div class="small text-muted mt-1">Weight</div>
                  <div class="fw-bold">${escHtml(wt)}</div>
                </div>
                <div class="col-4 bg-light rounded p-2">
                  <i class="bi bi-arrows text-dark"></i>
                  <div class="small text-muted mt-1">Distance</div>
                  <div class="fw-bold">${escHtml(dist)}</div>
                </div>
                <div class="col-4 bg-light rounded p-2">
                  <i class="bi bi-broadcast-pin text-primary"></i>
                  <div class="small text-muted mt-1">IR / Lid</div>
                  <div class="fw-bold">${escHtml(irTxt)}${lidHtml}</div>
                </div>
              </div>
              <div class="lcd-screen">${escHtml(bin.lcd_message || 'Waiting for ESP32 telemetry...')}</div>
            </div>
            <div class="card-footer bg-warning small text-dark p-2">
              <span class="fw-bold mx-2"><i class="bi bi-clock-history me-1"></i>Last update:</span>${escHtml(bin.recorded_at || 'Never')}
            </div>
          </div>
        </div>`;
    }).join('');

    document.getElementById('landing-alerts').innerHTML = alertsHtml;
    document.getElementById('landing-bins-grid').innerHTML = cardsHtml;

    document.getElementById('bin-monitoring-body').innerHTML = d.bins.length
      ? d.bins.map((r) => `
          <tr>
            <td class="fw-bold">${escHtml(r.bin_code)}</td>
            <td>${r.fill_percent !== null ? parseFloat(r.fill_percent).toFixed(1) + '%' : 'N/A'}</td>
            <td>${r.weight_kg !== null ? parseFloat(r.weight_kg).toFixed(2) + ' kg' : 'N/A'}</td>
            <td>${r.distance_cm !== null ? parseFloat(r.distance_cm).toFixed(1) + ' cm' : 'N/A'}</td>
            <td>${statusBadgeHtml(r.bin_status)}</td>
          </tr>`).join('')
      : '<tr><td colspan="5" class="text-center text-muted py-4">No bins registered.</td></tr>';

    document.getElementById('recent-activities-body').innerHTML = d.recent_activities.length
      ? d.recent_activities.map((a) => `
          <tr>
            <td class="small text-nowrap">${escHtml(a.event_time)}</td>
            <td class="fw-semibold">${escHtml(a.activity)}</td>
            <td>${escHtml(a.details)}</td>
            <td>${activityLevelBadgeHtml(a.fill_pct, a.raw_status)}</td>
          </tr>`).join('')
      : '<tr><td colspan="4" class="text-center text-muted py-4">No recent activities found.</td></tr>';

    fillChart.data.labels = d.bins.map((b) => b.bin_code);
    fillChart.data.datasets[0].data = d.bins.map((b) => Math.round((parseFloat(b.fill_percent ?? 0)) * 10) / 10);
    fillChart.data.datasets[0].backgroundColor = d.bins.map((b) => {
      const f = parseFloat(b.fill_percent ?? 0);
      return f >= 90 ? '#dc3545' : (f >= 70 ? '#ffc107' : '#238b45');
    });
    fillChart.update('none');

    wasteChart.data.labels = d.chart_days.length ? d.chart_days : ['No Data'];
    wasteChart.data.datasets[0].data = d.chart_weights.length ? d.chart_weights : [0];
    wasteChart.update('none');
  } catch (_) {}
}, 5000);
</script>
<?php
$content = ob_get_clean();
$pageTitle = 'Dashboard & Analytics';
$activePage = 'dashboard';
require 'layout.php';
