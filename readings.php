<?php
declare(strict_types=1);

require_once 'config.php';

header('Content-Type: application/json; charset=utf-8');

function respond(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body);
    exit;
}

$expectedToken = getenv('SMART_WASTE_API_TOKEN') ?: 'LOCAL_SMART_WASTE_DEV_TOKEN';
$providedToken = $_SERVER['HTTP_X_API_KEY'] ?? '';

if (!hash_equals($expectedToken, $providedToken)) {
    respond(401, ['ok' => false, 'error' => 'Unauthorized']);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $binCode = $_GET['bin_code'] ?? 'BIN_01';
    if (!is_string($binCode) || !preg_match('/^[A-Za-z0-9_-]{1,20}$/', $binCode)) {
        respond(400, ['ok' => false, 'error' => 'Invalid bin_code']);
    }
    $stmt = $pdo->prepare("
        SELECT wb.bin_id, wb.bin_code, wb.location, wb.max_weight_kg, wb.is_active,
               d.firmware_mode, d.ip_address, d.wifi_rssi, d.lid_state AS device_lid_state, d.last_seen_at,
               sr.reading_id, sr.recorded_at, sr.distance_cm, sr.presence_cm, sr.fill_percent, sr.weight_kg,
               sr.ir_detected, sr.bin_status, sr.led_on, sr.buzzer_on, sr.lid_state, sr.lcd_message
        FROM waste_bins wb
        LEFT JOIN devices d ON d.bin_id = wb.bin_id
        LEFT JOIN sensor_readings sr ON sr.reading_id = (
            SELECT s2.reading_id FROM sensor_readings s2 WHERE s2.bin_id = wb.bin_id ORDER BY s2.reading_id DESC LIMIT 1
        )
        WHERE wb.bin_code = :code
        LIMIT 1
    ");
    $stmt->execute(['code' => $binCode]);
    $row = $stmt->fetch();
    if (!$row) {
        respond(404, ['ok' => false, 'error' => 'Bin not found']);
    }
    respond(200, ['ok' => true, 'server_time' => date('Y-m-d H:i:s'), 'bin' => $row]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: GET, POST');
    respond(405, ['ok' => false, 'error' => 'Method not allowed']);
}

$rawBody = file_get_contents('php://input');
$data = json_decode($rawBody ?: '', true);
if (!is_array($data)) {
    respond(400, ['ok' => false, 'error' => 'Invalid JSON']);
}

$binCode = $data['bin_code'] ?? null;
if (!is_string($binCode) || !preg_match('/^[A-Za-z0-9_-]{1,20}$/', $binCode)) {
    respond(400, ['ok' => false, 'error' => 'Invalid bin_code']);
}

$distanceCm   = isset($data['distance_cm']) && is_numeric($data['distance_cm']) ? (float)$data['distance_cm'] : null;
$presenceCm   = isset($data['presence_cm']) && is_numeric($data['presence_cm']) ? (float)$data['presence_cm'] : null;
$fillPercent  = isset($data['fill_percent']) && is_numeric($data['fill_percent']) ? (float)$data['fill_percent'] : null;
$weightKg     = isset($data['weight_kg']) && is_numeric($data['weight_kg']) ? (float)$data['weight_kg'] : null;
$irDetected   = isset($data['ir_detected']) ? (int)filter_var($data['ir_detected'], FILTER_VALIDATE_BOOLEAN) : null;
$irEvent      = isset($data['ir_deposit_event']) ? (bool)filter_var($data['ir_deposit_event'], FILTER_VALIDATE_BOOLEAN) : false;
$ledOn        = isset($data['led_on']) ? (int)filter_var($data['led_on'], FILTER_VALIDATE_BOOLEAN) : null;
$buzzerOn     = isset($data['buzzer_on']) ? (int)filter_var($data['buzzer_on'], FILTER_VALIDATE_BOOLEAN) : null;
$lcdMessage   = isset($data['lcd_message']) && is_string($data['lcd_message']) ? mb_substr(trim($data['lcd_message']), 0, 100) : null;
$lidState     = isset($data['lid_state']) && is_string($data['lid_state']) ? mb_substr(trim($data['lid_state']), 0, 20) : null;
$firmwareMode = isset($data['firmware_mode']) && is_string($data['firmware_mode']) ? mb_substr(trim($data['firmware_mode']), 0, 30) : 'manual_lid';
$ipAddress    = isset($data['ip_address']) && is_string($data['ip_address'])
    ? mb_substr(trim($data['ip_address']), 0, 45)
    : ($_SERVER['REMOTE_ADDR'] ?? null);
$wifiRssi     = isset($data['wifi_rssi']) && is_numeric($data['wifi_rssi']) ? (int)$data['wifi_rssi'] : null;

$allowedStatuses = ['normal', 'near_full', 'full', 'error'];
$binStatus = in_array($data['bin_status'] ?? '', $allowedStatuses, true) ? $data['bin_status'] : 'normal';

try {
    $pdo->beginTransaction();

    $binStmt = $pdo->prepare('SELECT bin_id, location FROM waste_bins WHERE bin_code = :code AND is_active = 1 LIMIT 1');
    $binStmt->execute(['code' => $binCode]);
    $bin = $binStmt->fetch();

    if (!$bin) {
        $pdo->rollBack();
        respond(404, ['ok' => false, 'error' => 'Bin not found or inactive']);
    }

    $binId = (int)$bin['bin_id'];
    $location = $bin['location'] ?: $binCode;

    $prevStmt = $pdo->prepare('SELECT weight_kg, bin_status, ir_detected FROM sensor_readings WHERE bin_id = :id ORDER BY reading_id DESC LIMIT 1');
    $prevStmt->execute(['id' => $binId]);
    $prev = $prevStmt->fetch();

    $ins = $pdo->prepare(
        'INSERT INTO sensor_readings
            (bin_id, distance_cm, presence_cm, fill_percent, weight_kg, ir_detected, bin_status, led_on, buzzer_on, lid_state, lcd_message)
         VALUES
            (:bin_id, :distance_cm, :presence_cm, :fill_percent, :weight_kg, :ir_detected, :bin_status, :led_on, :buzzer_on, :lid_state, :lcd_message)'
    );
    $ins->execute([
        'bin_id'       => $binId,
        'distance_cm'  => $distanceCm,
        'presence_cm'  => $presenceCm,
        'fill_percent' => $fillPercent,
        'weight_kg'    => $weightKg,
        'ir_detected'  => $irDetected,
        'bin_status'   => $binStatus,
        'led_on'       => $ledOn,
        'buzzer_on'    => $buzzerOn,
        'lid_state'    => $lidState,
        'lcd_message'  => $lcdMessage,
    ]);
    $readingId = (int)$pdo->lastInsertId();

    // Keep devices heartbeat table up to date
    $deviceCode = 'ESP32_' . $binCode;
    $devUpsert = $pdo->prepare(
        'INSERT INTO devices (bin_id, device_code, firmware_mode, ip_address, wifi_rssi, lid_state, is_online, last_seen_at)
         VALUES (:bin_id, :dcode, :fmode, :ip, :rssi, :lid, 1, NOW())
         ON DUPLICATE KEY UPDATE
            firmware_mode = VALUES(firmware_mode),
            ip_address    = VALUES(ip_address),
            wifi_rssi     = VALUES(wifi_rssi),
            lid_state     = VALUES(lid_state),
            is_online     = 1,
            last_seen_at  = NOW()'
    );
    $devUpsert->execute([
        'bin_id' => $binId,
        'dcode'  => $deviceCode,
        'fmode'  => $firmwareMode,
        'ip'     => $ipAddress,
        'rssi'   => $wifiRssi,
        'lid'    => $lidState,
    ]);

    // Auto-record waste deposit on weight increase (>= 0.02 kg) OR latched IR deposit event
    $deltaKg = 0.0;
    if ($weightKg !== null && $prev && $prev['weight_kg'] !== null) {
        $deltaKg = round($weightKg - (float)$prev['weight_kg'], 3);
    }
    $newIrPulse = $irEvent || ($irDetected === 1 && (int)($prev['ir_detected'] ?? 0) === 0);

    if ($deltaKg >= 0.02 || $newIrPulse) {
        $recordedKg = $deltaKg >= 0.02 ? $deltaKg : 0.0;
        $note = match (true) {
            $deltaKg >= 0.02 && ($irEvent || $irDetected === 1) => 'IR + Load cell deposit',
            $deltaKg >= 0.02 => 'Load cell weight increase',
            default => 'IR beam deposit detected (light waste)',
        };
        $pdo->prepare(
            'INSERT INTO waste_records (bin_id, weight_added_kg, event_type, notes)
             VALUES (:bin_id, :kg, "deposit", :notes)'
        )->execute([
            'bin_id' => $binId,
            'kg'     => $recordedKg,
            'notes'  => $note,
        ]);
    }

    // Auto-create notification when transitioning into near_full, full, or error
    $prevStatus = $prev['bin_status'] ?? 'normal';
    if ($binStatus !== 'normal' && $binStatus !== $prevStatus) {
        $fillStr = $fillPercent !== null ? number_format($fillPercent, 0) . '%' : 'N/A';
        $wtStr   = $weightKg !== null ? number_format($weightKg, 2) . ' kg' : 'N/A';

        $notifMap = [
            'near_full' => ['bin_near_full', "{$binCode} is Nearly Full", "{$binCode} ({$location}) reached {$fillStr} fill ({$wtStr}). Schedule pickup soon."],
            'full'      => ['bin_full',      "{$binCode} is FULL!",       "URGENT: {$binCode} ({$location}) reached {$fillStr} capacity ({$wtStr}). Immediate collection needed."],
            'error'     => ['sensor_error',  "{$binCode} Sensor Error",  "Sensor malfunction detected on {$binCode} ({$location}). Inspect Ultrasonic, HX711, or IR wiring."],
        ];
        if (isset($notifMap[$binStatus])) {
            [$type, $title, $msg] = $notifMap[$binStatus];
            $pdo->prepare(
                'INSERT INTO notifications (bin_id, notification_type, channel, title, message, status, sent_at)
                 VALUES (:bin_id, :type, "dashboard", :title, :msg, "sent", NOW())'
            )->execute([
                'bin_id' => $binId,
                'type'   => $type,
                'title'  => $title,
                'msg'    => $msg,
            ]);
        }
    }

    $pdo->commit();
    respond(201, [
        'ok'          => true,
        'reading_id'  => $readingId,
        'bin_status'  => $binStatus,
        'server_time' => date('Y-m-d H:i:s'),
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    respond(500, ['ok' => false, 'error' => 'Server error: ' . $e->getMessage()]);
}
