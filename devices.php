<?php
require_once 'config.php';
requireAuth();

function fetchDevicesSnapshot(PDO $pdo): array
{
    $rows = $pdo->query("
        SELECT wb.bin_id, wb.bin_code, wb.location, wb.is_active,
               d.device_code, d.board_type, d.firmware_mode, d.ip_address, d.wifi_rssi,
               d.lid_state AS dev_lid_state, d.last_seen_at,
               sr.recorded_at, sr.distance_cm, sr.presence_cm, sr.weight_kg, sr.ir_detected,
               sr.bin_status, sr.led_on, sr.buzzer_on, sr.lid_state,
               TIMESTAMPDIFF(SECOND, COALESCE(d.last_seen_at, sr.recorded_at), NOW()) AS seconds_ago
        FROM waste_bins wb
        LEFT JOIN devices d ON d.bin_id = wb.bin_id
        LEFT JOIN sensor_readings sr ON sr.reading_id = (
            SELECT s2.reading_id FROM sensor_readings s2 WHERE s2.bin_id = wb.bin_id ORDER BY s2.reading_id DESC LIMIT 1
        )
        ORDER BY wb.bin_code ASC
    ")->fetchAll();

    foreach ($rows as &$r) {
        $sec = $r['seconds_ago'];
        $r['is_online'] = ($sec !== null && (int)$sec <= 30);
    }
    return ['ok' => true, 'time' => date('h:i:s A'), 'devices' => $rows];
}

if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(fetchDevicesSnapshot($pdo));
    exit;
}

$snap    = fetchDevicesSnapshot($pdo);
$devices = $snap['devices'];

ob_start();
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <span class="text-muted small">Device connectivity &amp; hardware component health updates every 5 seconds.</span>
  <span class="badge bg-info text-dark" id="dev-sync-time">Last Sync: <?= e($snap['time']) ?></span>
</div>

<div class="row g-4" id="devices-grid">
  <?php foreach ($devices as $d): ?>
    <?php
      $sec = $d['seconds_ago'];
      $isOnline = $d['is_online'];
      $usOk = ($d['distance_cm'] !== null && $d['bin_status'] !== 'error');
      $hxOk = ($d['weight_kg'] !== null);
      $irOk = ($d['ir_detected'] !== null);
      $lidActive = ($d['firmware_mode'] === 'touchless_lid' || !empty($d['lid_state']));
    ?>
    <div class="col-12 col-lg-6">
      <div class="card card-clean">
        <div class="card-header d-flex justify-content-between align-items-center py-3">
          <div>
            <h5 class="mb-0 fw-bold"><i class="bi bi-broadcast-pin me-2"></i><?= e($d['device_code'] ?: ('ESP32_' . $d['bin_code'])) ?> (<?= e($d['bin_code']) ?>)</h5>
            <small class="text-muted">
              <?= e($d['location'] ?: 'Local LAN Node') ?>
              <?php if (!empty($d['ip_address'])): ?>
                • IP: <code><?= e($d['ip_address']) ?></code>
              <?php endif; ?>
              <?php if ($d['wifi_rssi'] !== null): ?>
                • RSSI: <?= (int)$d['wifi_rssi'] ?> dBm
              <?php endif; ?>
            </small>
          </div>
          <?php if ($isOnline): ?>
            <span class="badge-status badge-low fs-6"><i class="bi bi-wifi"></i> ONLINE (<?= (int)$sec ?>s ago)</span>
          <?php else: ?>
            <span class="badge-status badge-full fs-6"><i class="bi bi-wifi-off"></i> OFFLINE</span>
          <?php endif; ?>
        </div>
        <div class="card-body">
          <table class="table table-striped lms-table align-middle mb-0 table-responsive">
            <thead>
              <tr>
                <th>Hardware Component</th>
                <th>State</th>
                <th>Latest Value</th>
              </tr>
            </thead>
            <tbody>
              <tr>
                <td class="h6">HC-SR04 #1 (Fill)</td>
                <td><?= $usOk ? '<span class="badge-status badge-low">OK</span>' : '<span class="badge-status badge-full">ERROR / NO ECHO</span>' ?></td>
                <td><?= $d['distance_cm'] !== null ? number_format((float)$d['distance_cm'], 2) . ' cm' : '---' ?></td>
              </tr>
              <tr>
                <td class="h6">HX711 + 20kg Load Cell</td>
                <td><?= $hxOk ? '<span class="badge-status badge-low">OK</span>' : '<span class="badge-status badge-nearly">DISCONNECTED</span>' ?></td>
                <td><?= $d['weight_kg'] !== null ? number_format((float)$d['weight_kg'], 3) . ' kg' : 'N/A' ?></td>
              </tr>
              <tr>
                <td class="h6">FC-51 IR Deposit Sensor</td>
                <td><?= $irOk ? '<span class="badge-status badge-low">ACTIVE</span>' : '<span class="badge-status badge-mut">N/A</span>' ?></td>
                <td><?= (int)($d['ir_detected'] ?? 0) === 1 ? 'Triggered' : 'Idle / Clear' ?></td>
              </tr>
              <tr>
                <td class="h6">KY-016 RGB LED Indicator</td>
                <td><?= (int)($d['led_on'] ?? 0) === 1 ? '<span class="badge-status bg-info text-dark">ILLUMINATED</span>' : '<span class="badge-status badge-mut">OFF</span>' ?></td>
                <td>Status: <?= strtoupper(e($d['bin_status'] ?? 'unknown')) ?></td>
              </tr>
              <tr>
                <td class="h6">Piezo / Active Buzzer</td>
                <td><?= (int)($d['buzzer_on'] ?? 0) === 1 ? '<span class="badge-status badge-full">SOUNDING</span>' : '<span class="badge-status badge-mut">SILENT</span>' ?></td>
                <td><?= (int)($d['buzzer_on'] ?? 0) === 1 ? 'Alert Active' : 'Standby' ?></td>
              </tr>
              <?php if ($lidActive): ?>
                <tr>
                  <td class="h6">Touchless Lid &amp; HC-SR04 #2</td>
                  <td><span class="badge-status badge-low"><?= e($d['lid_state'] ?: 'CLOSED') ?></span></td>
                  <td>Presence: <?= $d['presence_cm'] !== null ? number_format((float)$d['presence_cm'], 1) . ' cm' : 'Clear' ?></td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
        <div class="card-footer bg-warning p-2 small text-dark">
          <span class="fw-bold mx-2"><i class="bi bi-clock-history me-1"></i>Last Heartbeat:</span> <?= e($d['last_seen_at'] ?: ($d['recorded_at'] ?: 'No packets received yet')) ?>
        </div>
      </div>
    </div>
  <?php endforeach; ?>
</div>

<script>
function escDev(s) {
  return String(s ?? '').replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;');
}

setInterval(async () => {
  try {
    const res = await fetch('devices.php?ajax=1', { cache: 'no-store' });
    if (!res.ok) return;
    const payload = await res.json();
    if (!payload || !payload.ok) return;
    document.getElementById('dev-sync-time').textContent = 'Last Sync: ' + payload.time;

    document.getElementById('devices-grid').innerHTML = payload.devices.map((d) => {
      const usOk = d.distance_cm !== null && d.bin_status !== 'error';
      const hxOk = d.weight_kg !== null;
      const irOk = d.ir_detected !== null;
      const lidActive = d.firmware_mode === 'touchless_lid' || !!d.lid_state;
      const onlinePill = d.is_online
        ? `<span class="badge-status badge-low fs-6"><i class="bi bi-wifi"></i> ONLINE (${Number(d.seconds_ago)}s ago)</span>`
        : `<span class="badge-status badge-full fs-6"><i class="bi bi-wifi-off"></i> OFFLINE</span>`;
      const lidRow = lidActive ? `
        <tr>
          <td class="h6">Touchless Lid &amp; HC-SR04 #2</td>
          <td><span class="badge-status badge-low">${escDev(d.lid_state || 'CLOSED')}</span></td>
          <td>Presence: ${d.presence_cm !== null ? parseFloat(d.presence_cm).toFixed(1) + ' cm' : 'Clear'}</td>
        </tr>` : '';
      return `
        <div class="col-12 col-lg-6">
          <div class="card card-clean">
            <div class="card-header d-flex justify-content-between align-items-center py-3">
              <div>
                <h5 class="mb-0 fw-bold"><i class="bi bi-broadcast-pin me-2"></i>${escDev(d.device_code || ('ESP32_' + d.bin_code))} (${escDev(d.bin_code)})</h5>
                <small class="text-muted">
                  ${escDev(d.location || 'Local LAN Node')}
                  ${d.ip_address ? `• IP: <code>${escDev(d.ip_address)}</code>` : ''}
                  ${d.wifi_rssi !== null ? `• RSSI: ${Number(d.wifi_rssi)} dBm` : ''}
                </small>
              </div>
              ${onlinePill}
            </div>
            <div class="card-body">
              <table class="table table-striped lms-table align-middle mb-0 table-responsive">
                <thead><tr><th>Hardware Component</th><th>State</th><th>Latest Value</th></tr></thead>
                <tbody>
                  <tr><td class="h6">HC-SR04 #1 (Fill)</td><td>${usOk ? '<span class="badge-status badge-low">OK</span>' : '<span class="badge-status badge-full">ERROR / NO ECHO</span>'}</td><td>${d.distance_cm !== null ? parseFloat(d.distance_cm).toFixed(2) + ' cm' : '---'}</td></tr>
                  <tr><td class="h6">HX711 + 20kg Load Cell</td><td>${hxOk ? '<span class="badge-status badge-low">OK</span>' : '<span class="badge-status badge-nearly">DISCONNECTED</span>'}</td><td>${d.weight_kg !== null ? parseFloat(d.weight_kg).toFixed(3) + ' kg' : 'N/A'}</td></tr>
                  <tr><td class="h6">FC-51 IR Deposit Sensor</td><td>${irOk ? '<span class="badge-status badge-low">ACTIVE</span>' : '<span class="badge-status badge-mut">N/A</span>'}</td><td>${Number(d.ir_detected ?? 0) === 1 ? 'Triggered' : 'Idle / Clear'}</td></tr>
                  <tr><td class="h6">KY-016 RGB LED Indicator</td><td>${Number(d.led_on ?? 0) === 1 ? '<span class="badge-status bg-info text-dark">ILLUMINATED</span>' : '<span class="badge-status badge-mut">OFF</span>'}</td><td>Status: ${escDev((d.bin_status || 'unknown').toUpperCase())}</td></tr>
                  <tr><td class="h6">Piezo / Active Buzzer</td><td>${Number(d.buzzer_on ?? 0) === 1 ? '<span class="badge-status badge-full">SOUNDING</span>' : '<span class="badge-status badge-mut">SILENT</span>'}</td><td>${Number(d.buzzer_on ?? 0) === 1 ? 'Alert Active' : 'Standby'}</td></tr>
                  ${lidRow}
                </tbody>
              </table>
            </div>
            <div class="card-footer bg-warning p-2 small text-dark">
              <span class="fw-bold mx-2"><i class="bi bi-clock-history me-1"></i>Last Heartbeat:</span> ${escDev(d.last_seen_at || d.recorded_at || 'No packets received yet')}
            </div>
          </div>
        </div>`;
    }).join('');
  } catch (_) {}
}, 5000);
</script>
<?php
$content = ob_get_clean();
$pageTitle = 'Sensor and Device Monitoring';
$activePage = 'devices';
require 'layout.php';
