<?php
/**
 * FarmToFork AI - Live MySQL Star-Schema Telemetry Ingestion API + Real-Time Analytics
 *
 * Executes live on every incoming reading inside an InnoDB transaction:
 *  1. API Key auth (hash_equals) & DHT22 physical bounds guard
 *  2. Priority HACCP rule triage (RUL-01 to RUL-04)
 *  3. Rolling Z-Score early drift detection (clean cold baseline + dim_stage_baseline seed)
 *  4. Thermal Velocity (C/min) & Dual-Sensor Door Physics check (dT >= +0.35C & dRH <= -4.0%)
 *  5. Arrhenius Q10 remaining shelf-life calculation (168h base @ 2.0C, Q10 = 4.0)
 *  6. Concurrency-safe SHA-256 hash chaining (SELECT ... FOR UPDATE)
 *  7. Pre-built google_sheets_payloads for client relay to Apps Script / Live_Logs
 */

declare(strict_types=1);

date_default_timezone_set('Asia/Kuala_Lumpur');
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);
if (function_exists('set_time_limit')) {
    @set_time_limit(120);
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const GOOGLE_SHEETS_WEBAPP_URL = 'https://script.google.com/macros/s/AKfycbzmNCbPkGeA3iJCHYpDEP732erpUOF_xrnG_R0y8qHEbbWUKw9zxURKPTxcng1Xv2K_/exec';
const ENABLE_SERVER_SIDE_GOOGLE_SYNC = false;

// Live predictive algorithm parameters
const Z_STD_FLOOR_C           = 0.25;
const Z_ANOMALY_THRESHOLD     = 2.50;
const Z_MIN_ROLLING_SAMPLES   = 5;
const DOOR_PHYSICS_DT_MIN     = 0.35;
const DOOR_PHYSICS_DRH_MAX    = -4.0;
const DOOR_PHYSICS_MAX_MIN    = 60.0;
const Q10_FACTOR              = 4.0;
const Q10_BASE_HOURS_AT_2C    = 168.0;
const Q10_REF_TEMP_C          = 2.0;

function apiRespond(int $httpCode, array $body): void
{
    http_response_code($httpCode);
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function requiredString(array $data, string $key, int $maxLength): string
{
    $value = trim((string)($data[$key] ?? ''));
    if ($value === '' || strlen($value) > $maxLength) {
        throw new InvalidArgumentException("Invalid or missing field: {$key}");
    }
    return $value;
}

function nullableNumeric(array $data, string $key): ?float
{
    if (!array_key_exists($key, $data) || $data[$key] === null || $data[$key] === '') {
        return null;
    }
    return is_numeric($data[$key]) ? (float)$data[$key] : null;
}

function computeRollingBaseline(PDO $pdo, string $shipmentId, string $stageId): array
{
    // Strictly isolate clean, closed-door refrigerated rows so room-temp desk logs NEVER poison Z-Score.
    $histStmt = $pdo->prepare(
        "SELECT temp_c
         FROM fact_chain_telemetry
         WHERE shipment_id = ?
           AND door_status = 'CLOSED'
           AND rule_id = 'RUL-01'
           AND (z_flag IS NULL OR z_flag = 'NORMAL')
           AND temp_c BETWEEN -5.00 AND 4.00
         ORDER BY block_id DESC
         LIMIT 20"
    );
    $histStmt->execute([$shipmentId]);
    $rows = $histStmt->fetchAll(PDO::FETCH_COLUMN);

    if (count($rows) >= Z_MIN_ROLLING_SAMPLES) {
        $temps = array_map('floatval', $rows);
        $n = count($temps);
        $mean = array_sum($temps) / $n;
        $sumSq = 0.0;
        foreach ($temps as $val) {
            $sumSq += ($val - $mean) ** 2;
        }
        $sampleStd = sqrt($sumSq / ($n - 1));
        return [
            'mean'   => round($mean, 2),
            'std'    => round(max($sampleStd, Z_STD_FLOOR_C), 3),
            'source' => 'ROLLING_LIVE'
        ];
    }

    // Cold-start fallback: use clean corridor stage baseline table.
    $seedStmt = $pdo->prepare(
        'SELECT baseline_mean, baseline_std
         FROM dim_stage_baseline
         WHERE stage_id = ?'
    );
    $seedStmt->execute([$stageId]);
    $seed = $seedStmt->fetch(PDO::FETCH_ASSOC);

    if ($seed) {
        return [
            'mean'   => round((float)$seed['baseline_mean'], 2),
            'std'    => round(max((float)$seed['baseline_std'], Z_STD_FLOOR_C), 3),
            'source' => 'STAGE_SEED'
        ];
    }

    return [
        'mean'   => 2.64,
        'std'    => Z_STD_FLOOR_C,
        'source' => 'STAGE_SEED'
    ];
}

function processOneReading(PDO $pdo, array $reading, string $defaultTrigger): array
{
    $shipmentId = requiredString($reading, 'shipment_id', 15);
    $stageId    = requiredString($reading, 'stage_id', 10);
    $deviceId   = requiredString($reading, 'device_id', 25);

    if (!array_key_exists('temp_c', $reading) || !is_numeric($reading['temp_c'])) {
        throw new InvalidArgumentException('A valid temp_c reading is required.');
    }
    if (!array_key_exists('humidity_rh', $reading) || !is_numeric($reading['humidity_rh'])) {
        throw new InvalidArgumentException('A valid humidity_rh reading is required.');
    }

    $temp = (float)$reading['temp_c'];
    $humidity = (float)$reading['humidity_rh'];
    if ($temp < -40.0 || $temp > 80.0) {
        throw new InvalidArgumentException('Temperature is outside the DHT22 validation range.');
    }
    if ($humidity < 0.0 || $humidity > 100.0) {
        throw new InvalidArgumentException('Humidity must be between 0 and 100 percent.');
    }

    $doorStatus = strtoupper(trim((string)($reading['door_status'] ?? 'CLOSED')));
    if (!in_array($doorStatus, ['OPEN', 'CLOSED'], true)) {
        throw new InvalidArgumentException('door_status must be OPEN or CLOSED.');
    }

    $tz = new DateTimeZone('Asia/Kuala_Lumpur');
    $nowDt = new DateTimeImmutable('now', $tz);
    $recordedAt = $nowDt->format('Y-m-d H:i:s');
    $tempSql = number_format($temp, 2, '.', '');
    $humiditySql = number_format($humidity, 2, '.', '');

    // Resolve shipment & lock row for concurrency safety.
    $shipmentStmt = $pdo->prepare(
        'SELECT s.fleet_id, fl.carrier_name, fl.truck_plate, fl.driver_name
         FROM dim_shipment s
         INNER JOIN dim_fleet fl ON fl.fleet_id = s.fleet_id
         WHERE s.shipment_id = ?
         FOR UPDATE'
    );
    $shipmentStmt->execute([$shipmentId]);
    $shipment = $shipmentStmt->fetch(PDO::FETCH_ASSOC);
    if (!$shipment) {
        throw new InvalidArgumentException("Unknown shipment_id: {$shipmentId}");
    }
    $fleetId = (string)$shipment['fleet_id'];

    $stageStmt = $pdo->prepare(
        'SELECT stage_id, stage_order, stage_name, lat, lng
         FROM dim_supply_stage
         WHERE stage_id = ?'
    );
    $stageStmt->execute([$stageId]);
    $stage = $stageStmt->fetch(PDO::FETCH_ASSOC);
    if (!$stage) {
        throw new InvalidArgumentException("Unknown stage_id: {$stageId}");
    }

    // 1. Server-side Priority HACCP classification (RUL-01 to RUL-04).
    if ($doorStatus === 'OPEN') {
        $ruleId = 'RUL-04';
    } elseif ($temp > 5.0) {
        $ruleId = 'RUL-03';
    } elseif ($temp > 4.0) {
        $ruleId = 'RUL-02';
    } else {
        $ruleId = 'RUL-01';
    }

    $ruleStmt = $pdo->prepare(
        'SELECT alert_status, fefo_action
         FROM dim_haccp_rule
         WHERE rule_id = ?'
    );
    $ruleStmt->execute([$ruleId]);
    $rule = $ruleStmt->fetch(PDO::FETCH_ASSOC);
    if (!$rule) {
        throw new RuntimeException("HACCP rule {$ruleId} is missing from dim_haccp_rule.");
    }

    $alertStatus = (string)$rule['alert_status'];
    $isSimulator = ($deviceId === 'WEB-SIMULATOR');
    $readingMode = $isSimulator
        ? 'SIMULATOR'
        : strtoupper(trim((string)($reading['reading_mode'] ?? 'LIVE')));
    $demoMode = strtoupper(trim((string)($reading['demo_mode'] ?? 'NORMAL')));
    $sensorStatus = strtoupper(trim((string)($reading['sensor_status'] ?? 'OK')));
    $rawTemp = nullableNumeric($reading, 'raw_temp_c');
    $rawHumidity = nullableNumeric($reading, 'raw_humidity_rh');

    if ($isSimulator) {
        $sensorStatus = 'OK';
        $rawTemp = $temp;
        $rawHumidity = $humidity;
        if ($doorStatus === 'OPEN') {
            $demoMode = 'DOOR_TAMPER';
        } elseif ($alertStatus === 'HACCP_BREACH') {
            $demoMode = 'HACCP_BREACH';
        } elseif ($alertStatus === 'EARLY_WARNING') {
            $demoMode = 'EARLY_WARNING';
        } else {
            $demoMode = 'NORMAL';
        }
    } else {
        if (!in_array($readingMode, ['LIVE', 'DEMO'], true)) {
            throw new InvalidArgumentException('reading_mode must be LIVE or DEMO.');
        }
        if (!in_array($demoMode, ['NORMAL', 'EARLY_WARNING', 'HACCP_BREACH', 'DOOR_TAMPER'], true)) {
            throw new InvalidArgumentException('Invalid demo_mode.');
        }
        if ($sensorStatus !== 'OK' && $sensorStatus !== 'ERROR') {
            throw new InvalidArgumentException('sensor_status must be OK or ERROR.');
        }
        if ($sensorStatus === 'OK') {
            $rawTemp = $rawTemp ?? $temp;
            $rawHumidity = $rawHumidity ?? $humidity;
        } else {
            $rawTemp = null;
            $rawHumidity = null;
        }
    }

    if ($sensorStatus === 'OK' && ($rawTemp === null || $rawHumidity === null)) {
        throw new InvalidArgumentException('Sensor marked OK but raw readings are missing.');
    }
    if ($sensorStatus === 'ERROR' && ($rawTemp !== null || $rawHumidity !== null)) {
        throw new InvalidArgumentException('Sensor marked ERROR but raw readings were supplied.');
    }

    // 2. Fetch latest prior block for SHA-256 chaining + live Velocity & Door Physics.
    $previousStmt = $pdo->prepare(
        'SELECT block_id, recorded_at, temp_c, humidity_rh, door_status, block_hash
         FROM fact_chain_telemetry
         WHERE shipment_id = ?
         ORDER BY block_id DESC
         LIMIT 1
         FOR UPDATE'
    );
    $previousStmt->execute([$shipmentId]);
    $previous = $previousStmt->fetch(PDO::FETCH_ASSOC);
    $previousHash = $previous
        ? strtolower(trim((string)$previous['block_hash']))
        : str_repeat('0', 64);

    // 3. LIVE Rolling Z-Score calculation.
    $baseline = computeRollingBaseline($pdo, $shipmentId, $stageId);
    $priorMean = (float)$baseline['mean'];
    $priorStd  = (float)$baseline['std'];
    $baselineSource = (string)$baseline['source'];
    $zScore = round(abs($temp - $priorMean) / $priorStd, 2);
    $zFlag = ($zScore > Z_ANOMALY_THRESHOLD) ? 'ANOMALY' : 'NORMAL';

    // 4. LIVE Thermal Velocity & Dual-Sensor Door Physics check.
    $deltaT = null;
    $deltaRh = null;
    $thermalVelocity = null;
    $doorPhysicsFlag = 'NORMAL';

    if ($previous) {
        $prevTemp = (float)$previous['temp_c'];
        $prevHum  = (float)$previous['humidity_rh'];
        $deltaT   = round($temp - $prevTemp, 2);
        $deltaRh  = round($humidity - $prevHum, 2);

        $prevDt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string)$previous['recorded_at'], $tz);
        if ($prevDt !== false) {
            $deltaSec = $nowDt->getTimestamp() - $prevDt->getTimestamp();
            $deltaMin = $deltaSec / 60.0;

            if ($deltaSec >= 3 && $deltaMin <= 1440.0) {
                $thermalVelocity = round($deltaT / $deltaMin, 4);
            }
            if ($deltaSec >= 0 && $deltaMin <= DOOR_PHYSICS_MAX_MIN
                && $deltaT >= DOOR_PHYSICS_DT_MIN && $deltaRh <= DOOR_PHYSICS_DRH_MAX) {
                $doorPhysicsFlag = ($doorStatus === 'CLOSED') ? 'PHYSICS_TAMPER' : 'CONFIRMED_OPEN';
            }
        }
    }

    // 5. LIVE Arrhenius Q10 Shelf-Life Decay calculation.
    $q10Raw = Q10_BASE_HOURS_AT_2C / pow(Q10_FACTOR, ($temp - Q10_REF_TEMP_C) / 10.0);
    $instantQ10Hrs = round(max(0.1, min(Q10_BASE_HOURS_AT_2C, $q10Raw)), 1);

    // 6. Combined Enhanced Alert Status & FEFO Action.
    $enhancedAlertStatus = $alertStatus;
    $enhancedFefoAction  = (string)$rule['fefo_action'];

    if ($doorStatus === 'OPEN' || $doorPhysicsFlag === 'PHYSICS_TAMPER') {
        $enhancedAlertStatus = 'TAMPER_ALERT';
        if ($doorPhysicsFlag === 'PHYSICS_TAMPER') {
            $enhancedFefoAction = 'Audit Bypassed Door (Physics)';
        }
    } elseif ($temp > 5.0) {
        $enhancedAlertStatus = 'HACCP_BREACH';
        $enhancedFefoAction = 'Hold / 3PL SLA Claim (' . number_format($instantQ10Hrs, 1) . 'h Q10)';
    } elseif ($temp > 4.0 || $zFlag === 'ANOMALY') {
        $enhancedAlertStatus = 'EARLY_WARNING';
        $enhancedFefoAction = ($temp <= 4.0 && $zFlag === 'ANOMALY')
            ? 'Early Z Drift Check / Prep FEFO'
            : 'FEFO Local Route (' . number_format($instantQ10Hrs, 1) . 'h Q10)';
    }

    // 7. SHA-256 Chain Hash (exact 9-field payload preserved for 100% backward compatibility).
    $hashPayload = implode('|', [
        $shipmentId,
        $stageId,
        $fleetId,
        $ruleId,
        $recordedAt,
        $tempSql,
        $humiditySql,
        $doorStatus,
        $previousHash
    ]);
    $blockHash = hash('sha256', $hashPayload);

    $insertStmt = $pdo->prepare(
        'INSERT INTO fact_chain_telemetry
            (shipment_id, stage_id, fleet_id, rule_id, device_id, recorded_at,
             temp_c, humidity_rh, door_status, prev_hash, block_hash,
             prior_mean_c, prior_std_c, baseline_source, z_score, z_flag,
             delta_t_c, thermal_velocity_c_min, delta_rh, door_physics_flag,
             instant_q10_life_hrs, enhanced_alert_status)
         VALUES
            (:shipment_id, :stage_id, :fleet_id, :rule_id, :device_id, :recorded_at,
             :temp_c, :humidity_rh, :door_status, :prev_hash, :block_hash,
             :prior_mean_c, :prior_std_c, :baseline_source, :z_score, :z_flag,
             :delta_t_c, :thermal_velocity_c_min, :delta_rh, :door_physics_flag,
             :instant_q10_life_hrs, :enhanced_alert_status)'
    );
    $insertStmt->execute([
        ':shipment_id'            => $shipmentId,
        ':stage_id'               => $stageId,
        ':fleet_id'               => $fleetId,
        ':rule_id'                => $ruleId,
        ':device_id'              => $deviceId,
        ':recorded_at'            => $recordedAt,
        ':temp_c'                 => $tempSql,
        ':humidity_rh'            => $humiditySql,
        ':door_status'            => $doorStatus,
        ':prev_hash'              => $previousHash,
        ':block_hash'             => $blockHash,
        ':prior_mean_c'           => number_format($priorMean, 2, '.', ''),
        ':prior_std_c'            => number_format($priorStd, 3, '.', ''),
        ':baseline_source'        => $baselineSource,
        ':z_score'                => number_format($zScore, 2, '.', ''),
        ':z_flag'                 => $zFlag,
        ':delta_t_c'              => $deltaT === null ? null : number_format($deltaT, 2, '.', ''),
        ':thermal_velocity_c_min' => $thermalVelocity === null ? null : number_format($thermalVelocity, 4, '.', ''),
        ':delta_rh'               => $deltaRh === null ? null : number_format($deltaRh, 2, '.', ''),
        ':door_physics_flag'      => $doorPhysicsFlag,
        ':instant_q10_life_hrs'   => number_format($instantQ10Hrs, 1, '.', ''),
        ':enhanced_alert_status'  => $enhancedAlertStatus
    ]);

    return [
        'block_id'               => (int)$pdo->lastInsertId(),
        'shipment_id'            => $shipmentId,
        'fleet_id'               => $fleetId,
        'carrier_name'           => (string)$shipment['carrier_name'],
        'truck_plate'            => (string)$shipment['truck_plate'],
        'driver_name'            => (string)$shipment['driver_name'],
        'stage_id'               => $stageId,
        'stage_order'            => (int)$stage['stage_order'],
        'stage_name'             => (string)$stage['stage_name'],
        'lat'                    => round((float)$stage['lat'], 6),
        'lng'                    => round((float)$stage['lng'], 6),
        'device_id'              => $deviceId,
        'recorded_at'            => $recordedAt,
        'temp_c'                 => $tempSql,
        'humidity_rh'            => $humiditySql,
        'door_status'            => $doorStatus,
        'rule_id'                => $ruleId,
        'alert_status'           => $alertStatus,
        'enhanced_alert_status'  => $enhancedAlertStatus,
        'fefo_action'            => $enhancedFefoAction,
        'prior_mean_c'           => $priorMean,
        'prior_std_c'            => $priorStd,
        'baseline_source'        => $baselineSource,
        'z_score'                => $zScore,
        'z_flag'                 => $zFlag,
        'delta_t_c'              => $deltaT,
        'thermal_velocity_c_min' => $thermalVelocity,
        'delta_rh'               => $deltaRh,
        'door_physics_flag'      => $doorPhysicsFlag,
        'instant_q10_life_hrs'   => $instantQ10Hrs,
        'reading_mode'           => $readingMode,
        'demo_mode'              => $demoMode,
        'sensor_status'          => $sensorStatus,
        'raw_temp_c'             => $rawTemp === null ? null : number_format($rawTemp, 2, '.', ''),
        'raw_humidity_rh'        => $rawHumidity === null ? null : number_format($rawHumidity, 1, '.', ''),
        'upload_trigger'         => $defaultTrigger,
        'block_hash'             => $blockHash
    ];
}

function buildGoogleSheetsPayload(array $record): array
{
    $googleStages = [
        1 => 'Farm Packhouse',
        2 => 'Reefer Transit',
        3 => 'Cold Hub Arrival',
        4 => 'Retail Display'
    ];
    $stageOrder = (int)$record['stage_order'];
    if (!isset($googleStages[$stageOrder])) {
        throw new RuntimeException('Unsupported stage order for Google Sheets: ' . $stageOrder);
    }

    $carrierId = (string)$record['carrier_name'];
    if (preg_match('/^(Carrier\s+[A-Z])/', $carrierId, $matches)) {
        $carrierId = $matches[1];
    }

    $trigger = (string)$record['upload_trigger'];
    if (!in_array($trigger, ['MANUAL', 'AUTO', 'SIMULATOR'], true)) {
        $trigger = 'MANUAL';
    }

    return [
        'Timestamp'              => $record['recorded_at'],
        'Device_ID'              => $record['device_id'],
        'Carrier_ID'             => $carrierId,
        'Stage'                  => $googleStages[$stageOrder],
        'Temp_C'                 => (float)$record['temp_c'],
        'Humidity_RH'            => (float)$record['humidity_rh'],
        'Door_Status'            => $record['door_status'],
        'Lat_Lng'                => number_format((float)$record['lat'], 6, '.', '') . ',' . number_format((float)$record['lng'], 6, '.', ''),
        'Alert_Status'           => $record['enhanced_alert_status'],
        'Reading_Mode'           => $record['reading_mode'],
        'Demo_Mode'              => $record['demo_mode'],
        'Sensor_Status'          => $record['sensor_status'],
        'Raw_Temp_C'             => $record['raw_temp_c'] === null ? null : (float)$record['raw_temp_c'],
        'Raw_Humidity_RH'        => $record['raw_humidity_rh'] === null ? null : (float)$record['raw_humidity_rh'],
        'Upload_Trigger'         => $trigger,
        // Live real-time algorithm outputs for Code.gs & Looker Studio
        'Z_Score'                => (float)$record['z_score'],
        'Z_Flag'                 => $record['z_flag'],
        'Thermal_Velocity_C_Min' => $record['thermal_velocity_c_min'],
        'Door_Physics_Flag'      => $record['door_physics_flag'],
        'Instant_Q10_Life_Hrs'   => (float)$record['instant_q10_life_hrs'],
        'Baseline_Source'        => $record['baseline_source']
    ];
}

function googleResponseFromCurl(string $url, ?string $postBody = null): array
{
    $ch = curl_init($url);
    if ($ch === false) {
        return ['ok' => false, 'message' => 'Unable to initialize cURL.'];
    }

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 18,
        CURLOPT_FOLLOWLOCATION => ($postBody === null),
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'FarmToFork-AI-AwardSpace/1.0'
    ];
    if ($postBody !== null) {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = $postBody;
        $options[CURLOPT_HTTPHEADER] = [
            'Content-Type: application/json; charset=utf-8',
            'Accept: application/json'
        ];
    }
    curl_setopt_array($ch, $options);
    $raw = curl_exec($ch);
    $curlError = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    if (!is_string($raw)) {
        return ['ok' => false, 'http_code' => $status, 'message' => $curlError ?: 'No response from Google Apps Script.'];
    }

    $headerText = substr($raw, 0, $headerSize);
    $body = substr($raw, $headerSize);
    $location = '';
    if (preg_match_all('/^Location:\s*(.+?)\s*$/im', $headerText, $matches) && !empty($matches[1])) {
        $location = trim((string)end($matches[1]));
    }

    return [
        'ok' => true,
        'http_code' => $status,
        'body' => trim($body),
        'location' => $location
    ];
}

function sendToGoogleSheets(array $payload): array
{
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        return ['ok' => false, 'message' => 'Could not encode Google Sheets payload.'];
    }

    $post = googleResponseFromCurl(GOOGLE_SHEETS_WEBAPP_URL, $json);
    if (!$post['ok']) {
        return $post;
    }

    $body = (string)($post['body'] ?? '');
    $finalCode = (int)($post['http_code'] ?? 0);

    if ($finalCode >= 300 && $finalCode < 400) {
        $location = (string)($post['location'] ?? '');
        if ($location === '') {
            return ['ok' => false, 'http_code' => $finalCode, 'message' => 'Google Apps Script redirected without a Location header. The row may already have been appended; do not retry blindly.'];
        }
        $host = strtolower((string)parse_url($location, PHP_URL_HOST));
        if ($host !== 'script.googleusercontent.com') {
            return ['ok' => false, 'http_code' => $finalCode, 'message' => 'Unexpected Google response redirect host: ' . $host];
        }
        $get = googleResponseFromCurl($location, null);
        if (!$get['ok']) {
            return ['ok' => false, 'http_code' => (int)($get['http_code'] ?? 0), 'message' => 'Apps Script POST may have completed, but its redirected response could not be read: ' . (string)($get['message'] ?? 'Unknown error')];
        }
        $body = (string)($get['body'] ?? '');
        $finalCode = (int)($get['http_code'] ?? 0);
    }

    $response = json_decode($body, true);
    if ($finalCode !== 200) {
        return ['ok' => false, 'http_code' => $finalCode, 'message' => 'Google Apps Script returned HTTP ' . $finalCode . ($body !== '' ? ': ' . substr($body, 0, 350) : '.')];
    }
    if (!is_array($response)) {
        return ['ok' => false, 'http_code' => $finalCode, 'message' => 'Google Apps Script did not return valid JSON.'];
    }
    if (($response['status'] ?? '') !== 'SUCCESS') {
        return ['ok' => false, 'http_code' => $finalCode, 'message' => (string)($response['message'] ?? 'Google Apps Script rejected the row.'), 'response' => $response];
    }

    return ['ok' => true, 'http_code' => $finalCode, 'block_id' => (int)($response['block_id'] ?? 0), 'chain_audit' => (string)($response['chain_audit'] ?? '')];
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    apiRespond(204, []);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiRespond(405, ['status' => 'ERROR', 'message' => 'POST requests only.']);
}

try {
    require_once __DIR__ . '/db.php';
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        throw new RuntimeException('PDO connection is unavailable.');
    }
    if (!isset($API_KEY) || trim((string)$API_KEY) === '') {
        throw new RuntimeException('API key is not configured in db.php.');
    }

    $rawBody = file_get_contents('php://input');
    $data = json_decode($rawBody ?: '', true);
    if (!is_array($data)) {
        apiRespond(400, ['status' => 'ERROR', 'message' => 'Request body must be a JSON object.']);
    }

    $providedKey = (string)($data['api_key'] ?? '');
    if ($providedKey === '' || !hash_equals((string)$API_KEY, $providedKey)) {
        apiRespond(401, ['status' => 'ERROR', 'message' => 'Unauthorized. Check the API key configured on the device or simulator.']);
    }

    $trigger = strtoupper(trim((string)($data['upload_trigger'] ?? '')));
    if ($trigger === '') {
        $trigger = (($data['device_id'] ?? '') === 'WEB-SIMULATOR') ? 'SIMULATOR' : 'MANUAL';
    }
    if (!in_array($trigger, ['MANUAL', 'AUTO', 'SIMULATOR'], true)) {
        $trigger = 'MANUAL';
    }

    if (isset($data['readings'])) {
        if (!is_array($data['readings']) || count($data['readings']) < 1 || count($data['readings']) > 100) {
            apiRespond(400, ['status' => 'ERROR', 'message' => 'readings must contain between 1 and 100 records.']);
        }
        $readings = $data['readings'];
    } else {
        $readings = [$data];
    }

    foreach ($readings as $reading) {
        if (!is_array($reading)) {
            apiRespond(400, ['status' => 'ERROR', 'message' => 'Each reading must be a JSON object.']);
        }
    }

    usort($readings, static function (array $a, array $b): int {
        $byShipment = strcmp((string)($a['shipment_id'] ?? ''), (string)($b['shipment_id'] ?? ''));
        if ($byShipment !== 0) return $byShipment;
        return strcmp((string)($a['stage_id'] ?? ''), (string)($b['stage_id'] ?? ''));
    });

    $pdo->beginTransaction();
    $inserted = [];
    foreach ($readings as $reading) {
        $inserted[] = processOneReading($pdo, $reading, $trigger);
    }
    $pdo->commit();

    $googlePayloads = [];
    $googleResults = [];
    $googleSuccessCount = 0;
    $googlePendingCount = 0;
    $googleFailedCount = 0;

    foreach ($inserted as $record) {
        $recordStatus = 'FAILED';
        $sheetBlockId = null;
        $message = null;

        try {
            $googlePayload = buildGoogleSheetsPayload($record);
            $googlePayloads[] = [
                'mysql_block_id' => $record['block_id'],
                'shipment_id' => $record['shipment_id'],
                'stage_id' => $record['stage_id'],
                'payload' => $googlePayload
            ];

            if (ENABLE_SERVER_SIDE_GOOGLE_SYNC) {
                $sync = sendToGoogleSheets($googlePayload);
                if (!empty($sync['ok'])) {
                    $recordStatus = 'SUCCESS';
                    $sheetBlockId = $sync['block_id'] ?? null;
                    $googleSuccessCount++;
                } else {
                    $recordStatus = 'FAILED';
                    $message = $sync['message'] ?? 'Google Sheets sync failed.';
                    $googleFailedCount++;
                }
            } else {
                $recordStatus = 'CLIENT_RELAY_REQUIRED';
                $message = 'AwardSpace outbound port 443 disabled; client should POST google_sheets_payloads to google_sheets.webapp_url.';
                $googlePendingCount++;
            }
        } catch (Throwable $googleException) {
            $recordStatus = 'FAILED';
            $message = $googleException->getMessage();
            $googleFailedCount++;
        }

        $googleResults[] = [
            'mysql_block_id' => $record['block_id'],
            'shipment_id' => $record['shipment_id'],
            'stage_id' => $record['stage_id'],
            'status' => $recordStatus,
            'google_sheet_block_id' => $sheetBlockId,
            'message' => $message
        ];
    }

    if (ENABLE_SERVER_SIDE_GOOGLE_SYNC) {
        $googleStatus = $googleFailedCount === 0
            ? 'SUCCESS'
            : ($googleSuccessCount > 0 ? 'PARTIAL' : 'FAILED');
    } else {
        $googleStatus = $googleFailedCount > 0
            ? ($googlePendingCount > 0 ? 'PARTIAL' : 'FAILED')
            : 'CLIENT_RELAY_REQUIRED';
    }

    apiRespond(200, [
        'status' => 'SUCCESS',
        'inserted_count' => count($inserted),
        'block_id' => $inserted[count($inserted) - 1]['block_id'],
        'upload_trigger' => $trigger,
        'google_sheets' => [
            'status' => $googleStatus,
            'webapp_url' => GOOGLE_SHEETS_WEBAPP_URL,
            'sent_count' => $googleSuccessCount,
            'pending_relay_count' => $googlePendingCount,
            'failed_count' => $googleFailedCount,
            'records' => $googleResults
        ],
        'google_sheets_payloads' => $googlePayloads,
        'records' => $inserted
    ]);

} catch (InvalidArgumentException $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    apiRespond(422, ['status' => 'ERROR', 'message' => $exception->getMessage()]);
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[FarmToFork AI] Telemetry ingestion failed: ' . $exception->getMessage());
    apiRespond(500, ['status' => 'ERROR', 'message' => 'Telemetry could not be stored. Check the AwardSpace PHP error log.']);
}
