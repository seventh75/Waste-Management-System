<?php
require_once 'config.php';
requireAuth();

function fetchMonitoringSnapshot(PDO $pdo): array
{
    $bins = $pdo->query("
        SELECT wb.bin_id, wb.bin_code, wb.location, sr.reading_id, sr.recorded_at,
               sr.distance_cm, sr.presence_cm, sr.fill_percent, sr.weight_kg, sr.ir_detected,
               sr.bin_status, sr.led_on, sr.buzzer_on, sr.lid_state, sr.lcd_message
        FROM waste_bins wb
        LEFT JOIN sensor_readings sr ON sr.reading_id = (
            SELECT s2.reading_id FROM sensor_readings s2 WHERE s2.bin_id = wb.bin_id ORDER BY s2.reading_id DESC LIMIT 1
        )
        WHERE wb.is_active = 1
        ORDER BY wb.bin_code ASC
    ")->fetchAll();

    $recentReadings = $pdo->query("
        SELECT sr.*, wb.bin_code
        FROM sensor_readings sr
        JOIN waste_bins wb ON wb.bin_id = sr.bin_id
        ORDER BY sr.reading_id DESC LIMIT 15
    ")->fetchAll();

    return [
        'ok'              => true,
        'time'            => date('h:i:s A'),
        'bins'            => $bins,
        'recent_readings' => $recentReadings,
    ];
}

if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(fetchMonitoringSnapshot($pdo));
    exit;
}

$snap           = fetchMonitoringSnapshot($pdo);
$bins           = $snap['bins'];
$recentReadings = $snap['recent_readings'];

ob_start();
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <span class="text-muted small">Live telemetry auto-updates every 5 seconds from ESP32 POST requests.</span>
  <span class="badge bg-info text-dark" id="sync-time">Last Sync: <?= e($snap['time']) ?></span>
</div>

<div class="row g-4 mb-4" id="live-bins">
  <?php foreach ($bins as $bin): ?>
    <?php
      $fill = (float)($bin['fill_percent'] ?? 0);
      $barClass = $fill >= 90 ? 'bg-danger' : ($fill >= 70 ? 'bg-warning' : 'bg-success');
    ?>
    <div class="col-12 col-lg-6">
      <div class="card card-clean h-100">
        <div class="card-header bg-white d-flex justify-content-between align-items-center py-3">
          <div>
            <h5 class="mb-0 fw-bold"><i class="bi bi-trash-fill me-2 fs-4"></i><?= e($bin['bin_code']) ?></h5>
            <small class="text-muted"><?= e($bin['location'] ?: 'Assigned Station') ?></small>
          </div>
          <?= statusBadge($bin['bin_status'] ?? null) ?>
        </div>
        <div class="card-body">
          <div class="d-flex justify-content-between mb-1 fw-semibold">
            <span class="h6"><i class="bi bi-bar-chart-steps me-2"></i>Fill Percentage</span>
            <span class="h6"><?= number_format($fill, 1) ?>%</span>
          </div>
          <div class="progress mb-3" style="height: 40px;">
            <div class="progress-bar <?= $barClass ?>" style="width: <?= min(100, max(0, $fill)) ?>%;"><?= number_format($fill, 0) ?>%</div>
          </div>
          <div class="row text-center g-2 mb-3">
            <div class="col-6 bg-light rounded p-3">
              <i class="fa-solid fa-weight-scale fs-4 mb-2"></i>
              <div class="small text-muted">Load Cell Weight</div>
              <div class="fs-4 fw-bold"><?= $bin['weight_kg'] !== null ? number_format((float)$bin['weight_kg'], 2) . ' kg' : 'N/A' ?></div>
              <small class="text-muted">Ultrasonic: <?= $bin['distance_cm'] !== null ? number_format((float)$bin['distance_cm'], 1) . ' cm' : 'N/A' ?></small>
            </div>
            <div class="col-6 bg-light rounded p-3">
              <i class="bi bi-broadcast-pin fs-4 text-primary mb-2"></i>
              <div class="small text-muted">IR &amp; Indicators</div>
              <div class="mt-1">
                <span class="badge <?= (int)($bin['ir_detected'] ?? 0) === 1 ? 'bg-primary' : 'bg-secondary' ?>">
                  IR: <?= (int)($bin['ir_detected'] ?? 0) === 1 ? 'DETECTED' : 'CLEAR' ?>
                </span>
              </div>
              <small class="text-muted d-block mt-1">
                LED: <?= (int)($bin['led_on'] ?? 0) === 1 ? 'ON' : 'OFF' ?> | Buzzer: <?= (int)($bin['buzzer_on'] ?? 0) === 1 ? 'ON' : 'OFF' ?>
                <?= !empty($bin['lid_state']) ? ' | Lid: ' . e($bin['lid_state']) : '' ?>
              </small>
            </div>
          </div>
          <div class="lcd-screen"><?= e($bin['lcd_message'] ?: 'No LCD message') ?></div>
        </div>
        <div class="card-footer bg-warning small text-dark p-2">
          <span class="fw-bold mx-2"><i class="bi bi-clock-history me-1"></i>Recorded at:</span><?= e($bin['recorded_at'] ?: 'Never') ?>
        </div>
      </div>
    </div>
  <?php endforeach; ?>
</div>

<div class="card card-clean p-4">
  <h5 class="fw-bold mb-3"><i class="bi bi-broadcast-pin fs-4 me-2"></i>Raw Sensor Readings (Latest 15)</h5>
  <div class="table-responsive">
    <table class="table table-sm table-hover lms-table align-middle">
      <thead class="table-light">
        <tr>
          <th>Bin</th>
          <th>Time</th>
          <th>Dist (cm)</th>
          <th>Fill %</th>
          <th>Weight (kg)</th>
          <th>IR</th>
          <th>Status</th>
          <th>LCD Message</th>
        </tr>
      </thead>
      <tbody id="raw-readings-body">
        <?php foreach ($recentReadings as $r): ?>
          <tr>
            <td class="fw-bold"><?= e($r['bin_code']) ?></td>
            <td class="small"><?= e($r['recorded_at']) ?></td>
            <td><?= e($r['distance_cm'] ?? '-') ?></td>
            <td><?= e($r['fill_percent'] ?? '-') ?>%</td>
            <td><?= e($r['weight_kg'] ?? '-') ?></td>
            <td><?= (int)($r['ir_detected'] ?? 0) === 1 ? 'Yes' : 'No' ?></td>
            <td><?= statusBadge($r['bin_status']) ?></td>
            <td class="small font-monospace"><?= e($r['lcd_message']) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<script>
function escMon(s) {
  return String(s ?? '').replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;');
}

function monBadge(status) {
  const map = {
    full: '<span class="badge bg-danger">FULL</span>',
    near_full: '<span class="badge bg-warning text-dark">NEARLY FULL</span>',
    error: '<span class="badge bg-dark">SENSOR ERROR</span>',
    normal: '<span class="badge bg-success">AVAILABLE</span>'
  };
  return map[status] || '<span class="badge bg-secondary">NO DATA</span>';
}

setInterval(async () => {
  try {
    const res = await fetch('monitoring.php?ajax=1', { cache: 'no-store' });
    if (!res.ok) return;
    const data = await res.json();
    if (!data || !data.ok) return;
    document.getElementById('sync-time').textContent = 'Last Sync: ' + data.time;

    document.getElementById('live-bins').innerHTML = data.bins.map((bin) => {
      const fill = Math.min(100, Math.max(0, parseFloat(bin.fill_percent ?? 0)));
      const barClass = fill >= 90 ? 'bg-danger' : (fill >= 70 ? 'bg-warning' : 'bg-success');
      const lidPart = bin.lid_state ? ` | Lid: ${escMon(bin.lid_state)}` : '';
      return `
        <div class="col-12 col-lg-6">
          <div class="card card-clean h-100">
            <div class="card-header bg-white d-flex justify-content-between align-items-center py-3">
              <div>
                <h5 class="mb-0 fw-bold"><i class="bi bi-trash-fill me-2 fs-4"></i>${escMon(bin.bin_code)}</h5>
                <small class="text-muted">${escMon(bin.location || 'Assigned Station')}</small>
              </div>
              ${monBadge(bin.bin_status)}
            </div>
            <div class="card-body">
              <div class="d-flex justify-content-between mb-1 fw-semibold">
                <span class="h6"><i class="bi bi-bar-chart-steps me-2"></i>Fill Percentage</span>
                <span class="h6">${fill.toFixed(1)}%</span>
              </div>
              <div class="progress mb-3" style="height: 40px;">
                <div class="progress-bar ${barClass}" style="width: ${fill}%;">${Math.round(fill)}%</div>
              </div>
              <div class="row text-center g-2 mb-3">
                <div class="col-6 bg-light rounded p-3">
                  <i class="fa-solid fa-weight-scale fs-4 mb-2"></i>
                  <div class="small text-muted">Load Cell Weight</div>
                  <div class="fs-4 fw-bold">${bin.weight_kg !== null ? parseFloat(bin.weight_kg).toFixed(2) + ' kg' : 'N/A'}</div>
                  <small class="text-muted">Ultrasonic: ${bin.distance_cm !== null ? parseFloat(bin.distance_cm).toFixed(1) + ' cm' : 'N/A'}</small>
                </div>
                <div class="col-6 bg-light rounded p-3">
                  <i class="bi bi-broadcast-pin fs-4 text-primary mb-2"></i>
                  <div class="small text-muted">IR &amp; Indicators</div>
                  <div class="mt-1"><span class="badge ${Number(bin.ir_detected ?? 0) === 1 ? 'bg-primary' : 'bg-secondary'}">IR: ${Number(bin.ir_detected ?? 0) === 1 ? 'DETECTED' : 'CLEAR'}</span></div>
                  <small class="text-muted d-block mt-1">LED: ${Number(bin.led_on ?? 0) === 1 ? 'ON' : 'OFF'} | Buzzer: ${Number(bin.buzzer_on ?? 0) === 1 ? 'ON' : 'OFF'}${lidPart}</small>
                </div>
              </div>
              <div class="lcd-screen">${escMon(bin.lcd_message || 'No LCD message')}</div>
            </div>
            <div class="card-footer bg-warning small text-dark p-2">
              <span class="fw-bold mx-2"><i class="bi bi-clock-history me-1"></i>Recorded at:</span>${escMon(bin.recorded_at || 'Never')}
            </div>
          </div>
        </div>`;
    }).join('');

    document.getElementById('raw-readings-body').innerHTML = data.recent_readings.map((r) => `
      <tr>
        <td class="fw-bold">${escMon(r.bin_code)}</td>
        <td class="small">${escMon(r.recorded_at)}</td>
        <td>${escMon(r.distance_cm ?? '-')}</td>
        <td>${escMon(r.fill_percent ?? '-')}%</td>
        <td>${escMon(r.weight_kg ?? '-')}</td>
        <td>${Number(r.ir_detected ?? 0) === 1 ? 'Yes' : 'No'}</td>
        <td>${monBadge(r.bin_status)}</td>
        <td class="small font-monospace">${escMon(r.lcd_message)}</td>
      </tr>`).join('');
  } catch (_) {}
}, 5000);
</script>
<?php
$content = ob_get_clean();
$pageTitle = 'Waste Level Monitoring';
$activePage = 'monitoring';
require 'layout.php';
