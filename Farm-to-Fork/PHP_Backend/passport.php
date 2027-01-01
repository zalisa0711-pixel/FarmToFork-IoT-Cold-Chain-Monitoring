<?php
// FarmToFork AI — Authorized Manager Cold-Chain Passport (Live Analytics + DO/PO Auth)
declare(strict_types=1);

session_start();
date_default_timezone_set('Asia/Kuala_Lumpur');

require_once __DIR__ . '/db.php';

// Logout handler
if (isset($_GET['logout'])) {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            (bool)$params['secure'],
            (bool)$params['httponly']
        );
    }
    session_destroy();
    header('Location: passport.php');
    exit;
}

$shipments = $pdo->query(
    "SELECT s.*, f.carrier_name, f.truck_plate, f.driver_name
     FROM dim_shipment s
     INNER JOIN dim_fleet f ON s.fleet_id = f.fleet_id
     ORDER BY s.shipment_id ASC"
)->fetchAll(PDO::FETCH_ASSOC);

$validShipmentIds = array_column($shipments, 'shipment_id');
$shipmentMetaMap = [];
foreach ($shipments as $s) {
    $shipmentMetaMap[$s['shipment_id']] = [
        'do_number'    => (string)($s['do_number'] ?? ''),
        'po_number'    => (string)($s['po_number'] ?? ''),
        'produce_type' => (string)($s['produce_type'] ?? ''),
        'carrier_name' => (string)($s['carrier_name'] ?? ''),
        'truck_plate'  => (string)($s['truck_plate'] ?? '')
    ];
}

// Handle Manager / Authorized Personnel Login (Staff ID + DO or PO Number)
$loginError = '';
$lastStaffInput = '';
$lastDocInput = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['manager_login'])) {
    $staffId = strtoupper(trim((string)($_POST['staff_id'] ?? '')));
    $docNo   = strtoupper(trim((string)($_POST['doc_number'] ?? '')));
    $lastStaffInput = $staffId;
    $lastDocInput   = $docNo;

    if ($staffId === '' || $docNo === '') {
        $loginError = 'Please enter both your Staff / Manager ID and DO or PO Number.';
    } else {
        $staffStmt = $pdo->prepare(
            'SELECT staff_id, full_name, role_title
             FROM dim_personnel
             WHERE UPPER(staff_id) = ?
             LIMIT 1'
        );
        $staffStmt->execute([$staffId]);
        $staff = $staffStmt->fetch(PDO::FETCH_ASSOC);

        $docStmt = $pdo->prepare(
            'SELECT shipment_id, do_number, po_number
             FROM dim_shipment
             WHERE UPPER(do_number) = ? OR UPPER(po_number) = ?
             LIMIT 1'
        );
        $docStmt->execute([$docNo, $docNo]);
        $matchedShipment = $docStmt->fetch(PDO::FETCH_ASSOC);

        if ($staff && $matchedShipment) {
            session_regenerate_id(true);
            $_SESSION['f2f_staff'] = [
                'staff_id'    => (string)$staff['staff_id'],
                'full_name'   => (string)$staff['full_name'],
                'role_title'  => (string)$staff['role_title'],
                'doc_number'  => $docNo,
                'shipment_id' => (string)$matchedShipment['shipment_id'],
                'login_time'  => date('Y-m-d H:i:s')
            ];
            header('Location: passport.php?shipment=' . urlencode((string)$matchedShipment['shipment_id']));
            exit;
        } elseif (!$staff) {
            $loginError = 'Unrecognized Staff / Manager ID. Access restricted to authorized personnel.';
        } else {
            $loginError = 'No active shipment matches DO/PO Number "' . $docNo . '".';
        }
    }
}

$authUser = $_SESSION['f2f_staff'] ?? null;
$isLoggedIn = is_array($authUser) && !empty($authUser['staff_id']);

// Protect simulator POST actions behind active manager session
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sim_action'])) {
    if (!$isLoggedIn) {
        header('Location: passport.php');
        exit;
    }

    $selectedShipment = trim((string)($_POST['shipment_id'] ?? $authUser['shipment_id']));
    if ($selectedShipment !== 'ALL' && !in_array($selectedShipment, $validShipmentIds, true)) {
        header('Location: passport.php?shipment=' . urlencode((string)$authUser['shipment_id']) . '&sim_notice=' . urlencode('Invalid shipment selection.') . '&sim_status=error');
        exit;
    }

    $presets = [
        'full_ok' => [
            ['STG-01', 2.45, 91.0, 'CLOSED'],
            ['STG-02', 2.65, 90.5, 'CLOSED'],
            ['STG-03', 2.85, 89.5, 'CLOSED'],
            ['STG-04', 2.95, 89.0, 'CLOSED']
        ],
        'early_z' => [
            ['STG-02', 3.75, 87.5, 'CLOSED']
        ],
        'warn_fefo' => [
            ['STG-02', 4.65, 84.0, 'CLOSED']
        ],
        'breach_sla' => [
            ['STG-03', 6.85, 78.0, 'CLOSED']
        ],
        'tamper_door' => [
            ['STG-02', 4.20, 82.0, 'OPEN']
        ],
        'stealth_physics' => [
            ['STG-02', 2.65, 91.0, 'CLOSED'],
            ['STG-02', 3.55, 83.0, 'CLOSED']
        ]
    ];

    $action = (string)$_POST['sim_action'];
    if (!isset($presets[$action])) {
        header('Location: passport.php?shipment=' . urlencode($selectedShipment) . '&sim_notice=' . urlencode('Unknown simulator action.') . '&sim_status=error');
        exit;
    }

    $targetShipments = ($selectedShipment === 'ALL') ? $validShipmentIds : [$selectedShipment];
    $readings = [];
    foreach ($targetShipments as $shipmentId) {
        foreach ($presets[$action] as $step) {
            $readings[] = [
                'shipment_id' => $shipmentId,
                'stage_id'    => $step[0],
                'device_id'   => 'WEB-SIMULATOR',
                'temp_c'      => $step[1],
                'humidity_rh' => $step[2],
                'door_status' => $step[3]
            ];
        }
    }

    $requestScheme = 'http';
    $apiUrl = $requestScheme . '://' . $_SERVER['HTTP_HOST']
        . rtrim(dirname($_SERVER['PHP_SELF']), '/\\') . '/ingest.php';
    $payload = json_encode([
        'api_key' => $API_KEY,
        'upload_trigger' => 'SIMULATOR',
        'readings' => $readings
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    $ch = curl_init($apiUrl);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 90
    ]);
    $responseBody = curl_exec($ch);
    $curlError = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $responseData = is_string($responseBody) ? json_decode($responseBody, true) : null;
    if ($responseBody === false || $curlError !== '') {
        $notice = 'Simulator request failed: ' . ($curlError ?: 'No response from ingestion API.');
        $noticeStatus = 'error';
    } elseif ($httpCode !== 200 || !is_array($responseData) || ($responseData['status'] ?? '') !== 'SUCCESS') {
        $serverMessage = is_array($responseData) ? (string)($responseData['message'] ?? 'Unexpected ingestion response.') : 'Ingestion endpoint did not return valid JSON.';
        $notice = 'Simulator rejected: ' . $serverMessage;
        $noticeStatus = 'error';
    } else {
        $lastRec = !empty($responseData['records']) ? end($responseData['records']) : null;
        $extra = '';
        if (is_array($lastRec)) {
            $extra = ' | Live Z=' . ($lastRec['z_score'] ?? '--')
                . ', Q10=' . ($lastRec['instant_q10_life_hrs'] ?? '--') . 'h'
                . ', Physics=' . ($lastRec['door_physics_flag'] ?? 'NORMAL');
        }
        $notice = 'Inserted ' . (int)($responseData['inserted_count'] ?? 0)
            . ' block(s) via live engine' . $extra;
        $noticeStatus = 'success';
    }

    header('Location: passport.php?shipment=' . urlencode($selectedShipment)
        . '&sim_notice=' . urlencode($notice) . '&sim_status=' . $noticeStatus);
    exit;
}

// =========================================================================
// GATE SCREEN: RENDER MANAGER AUTHENTICATION IF NOT LOGGED IN
// =========================================================================
if (!$isLoggedIn):
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>FarmToFork AI — Authorized Personnel Verification</title>
  <style>
    :root {
      --bg-top: #0D2B20;
      --bg-base: #050F0B;
      --card: rgba(10, 26, 20, 0.88);
      --border: rgba(16, 185, 129, 0.34);
      --text: #F1F5F9;
      --muted: #94A3B8;
      --ok: #10B981;
      --breach: #EF4444;
      --cyan: #38BDF8;
    }
    * { box-sizing: border-box; margin: 0; padding: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
    body {
      background:
        linear-gradient(180deg, rgba(6, 20, 15, 0.78) 0%, rgba(5, 15, 11, 0.90) 60%, rgba(4, 12, 9, 0.96) 100%),
        url('bg.jpg') center / cover no-repeat fixed,
        radial-gradient(circle at 50% 0%, var(--bg-top) 0%, var(--bg-base) 70%);
      color: var(--text);
      min-height: 100vh;
      padding: 18px;
      display: flex;
      align-items: center;
      justify-content: center;
    }
    .gate-wrap { width: 100%; max-width: 420px; display: flex; flex-direction: column; gap: 14px; }
    .gate-card {
      background: var(--card);
      backdrop-filter: blur(16px);
      -webkit-backdrop-filter: blur(16px);
      border: 1px solid var(--border);
      border-radius: 18px;
      padding: 24px 20px;
      box-shadow: 0 18px 40px rgba(0,0,0,0.55);
    }
    .gate-head { display: flex; align-items: center; gap: 12px; margin-bottom: 16px; }
    .logo-badge {
      position: relative; width: 46px; height: 46px; border-radius: 12px; overflow: hidden;
      background: linear-gradient(135deg, rgba(16,185,129,0.28), rgba(6,182,212,0.18));
      border: 1px solid rgba(16,185,129,0.55); display: grid; place-items: center; flex-shrink: 0;
    }
    .gate-head h1 { font-size: 18px; font-weight: 800; color: #FFF; }
    .gate-head p { font-size: 11.5px; color: var(--ok); margin-top: 2px; font-weight: 600; }
    .lock-pill {
      display: inline-block; padding: 4px 10px; border-radius: 99px;
      background: rgba(56, 189, 248, 0.14); border: 1px solid rgba(56, 189, 248, 0.38);
      color: #BAE6FD; font-size: 10.5px; font-weight: 700; letter-spacing: 0.5px; margin-bottom: 12px;
    }
    .gate-desc { font-size: 12.5px; color: #CBD5E1; line-height: 1.45; margin-bottom: 18px; }
    .field { margin-bottom: 14px; }
    .field label {
      display: block; font-size: 11px; font-weight: 700; text-transform: uppercase;
      letter-spacing: 0.6px; color: #A7F3D0; margin-bottom: 6px;
    }
    .field input {
      width: 100%; padding: 11px 12px; border-radius: 10px;
      background: rgba(5, 15, 11, 0.92); color: #FFF;
      border: 1px solid rgba(16, 185, 129, 0.38); font-size: 14px; font-weight: 600;
      outline: none;
    }
    .field input:focus { border-color: var(--ok); box-shadow: 0 0 0 3px rgba(16,185,129,0.18); }
    .btn-submit {
      width: 100%; padding: 12px; border-radius: 11px; border: 1px solid var(--ok);
      background: linear-gradient(135deg, #10B981, #059669); color: #02160F;
      font-size: 14px; font-weight: 800; cursor: pointer; margin-top: 4px;
    }
    .err-alert {
      background: rgba(239,68,68,0.2); border: 1px solid var(--breach);
      color: #FECACA; padding: 10px 12px; border-radius: 10px;
      font-size: 12px; line-height: 1.4; margin-bottom: 14px;
    }
    .hint-box {
      margin-top: 16px; padding-top: 12px; border-top: 1px solid rgba(255,255,255,0.08);
      font-size: 11px; color: var(--muted); line-height: 1.45;
    }
    .footer { text-align: center; font-size: 10.5px; color: #CBD5E1; }
  </style>
</head>
<body>
  <div class="gate-wrap">
    <div class="gate-card">
      <div class="gate-head">
        <div class="logo-badge">
          <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#10B981" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M12 2L19 6V12C19 16.5 16 20.5 12 22C8 20.5 5 16.5 5 12V6L12 2Z"/>
            <path d="M12 7V17M8.5 9.5L15.5 14.5M15.5 9.5L8.5 14.5" stroke="#38BDF8" stroke-width="1.6"/>
          </svg>
        </div>
        <div>
          <h1>FarmToFork AI</h1>
          <p>B2B Cold-Chain Control Tower</p>
        </div>
      </div>

      <span class="lock-pill">🔒 AUTHORIZED PERSONNEL ONLY</span>
      <p class="gate-desc">
        Cold-chain telemetry, predictive anomaly metrics, and 3PL SLA audit records are restricted. Verify your Staff ID and Delivery Order (DO) or Purchase Order (PO) number to unlock this shipment ledger.
      </p>

      <?php if ($loginError !== ''): ?>
        <div class="err-alert"><?php echo htmlspecialchars($loginError, ENT_QUOTES, 'UTF-8'); ?></div>
      <?php endif; ?>

      <form method="POST" autocomplete="off">
        <div class="field">
          <label for="staff_id">Manager / Personnel ID</label>
          <input id="staff_id" name="staff_id" type="text" required
                 placeholder="e.g. MGR-001 or QA-002"
                 value="<?php echo htmlspecialchars($lastStaffInput, ENT_QUOTES, 'UTF-8'); ?>" />
        </div>
        <div class="field">
          <label for="doc_number">Delivery Order (DO) or Purchase Order (PO)</label>
          <input id="doc_number" name="doc_number" type="text" required
                 placeholder="e.g. DO-CH-2026-004 or PO-KV-8841"
                 value="<?php echo htmlspecialchars($lastDocInput, ENT_QUOTES, 'UTF-8'); ?>" />
        </div>
        <button type="submit" name="manager_login" value="1" class="btn-submit">
          Verify &amp; Unlock Cold-Chain Audit
        </button>
      </form>

      <div class="hint-box">
        Protected by PHP Session Access Control + PDO Prepared Statements • Cameron Highlands → Klang Valley SLA (1.0–4.0°C).
      </div>
    </div>
    <div class="footer">FarmToFork AI • M5StickS3 + MySQL Star Schema • SHA-256 &amp; Live Analytics</div>
  </div>
</body>
</html>
<?php
exit;
endif;

// =========================================================================
// AUTHORIZED MANAGER VIEW
// =========================================================================
$defaultShipment = (string)($authUser['shipment_id'] ?? 'SHP-004');
$requestedShipment = isset($_GET['shipment']) ? trim((string)$_GET['shipment']) : $defaultShipment;
if ($requestedShipment !== 'ALL' && !in_array($requestedShipment, $validShipmentIds, true)) {
    $requestedShipment = $defaultShipment;
}
$requestedBlock = isset($_GET['block']) ? trim((string)$_GET['block']) : '';
$csvUrl = 'export_csv.php';
$simNotice = isset($_GET['sim_notice']) ? trim((string)$_GET['sim_notice']) : '';
$simNoticeStatus = (($_GET['sim_status'] ?? '') === 'success') ? 'success' : 'error';
$metaJsonSafe = json_encode($shipmentMetaMap, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);
if (!is_string($metaJsonSafe) || $metaJsonSafe === '') {
    $metaJsonSafe = '{}';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>FarmToFork AI — Manager Cold-Chain Audit Portal</title>
  <style>
    :root {
      --bg-top: #0D2B20;
      --bg-base: #050F0B;
      --card: rgba(10, 26, 20, 0.84);
      --card-inner: rgba(5, 15, 11, 0.78);
      --border: rgba(16, 185, 129, 0.28);
      --text: #F1F5F9;
      --muted: #94A3B8;
      --ok: #10B981;
      --warn: #F59E0B;
      --breach: #EF4444;
      --tamper: #A855F7;
      --cyan: #06B6D4;
    }
    * { box-sizing: border-box; margin: 0; padding: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
    body {
      background:
        linear-gradient(180deg, rgba(6, 20, 15, 0.74) 0%, rgba(5, 15, 11, 0.87) 55%, rgba(4, 12, 9, 0.95) 100%),
        url('bg.jpg') center / cover no-repeat fixed,
        radial-gradient(circle at 50% 0%, var(--bg-top) 0%, var(--bg-base) 70%);
      color: var(--text);
      min-height: 100vh;
      padding: 14px;
      display: flex;
      justify-content: center;
    }
    .app { width: 100%; max-width: 480px; display: flex; flex-direction: column; gap: 12px; }
    .topbar {
      background: var(--card); backdrop-filter: blur(14px); -webkit-backdrop-filter: blur(14px);
      border: 1px solid var(--border); border-radius: 16px; padding: 12px 14px;
      display: flex; justify-content: space-between; align-items: center; gap: 8px;
      box-shadow: 0 10px 30px rgba(0,0,0,0.45);
    }
    .brand-wrap { display: flex; align-items: center; gap: 10px; }
    .logo-badge {
      position: relative; width: 38px; height: 38px; border-radius: 10px; overflow: hidden;
      background: linear-gradient(135deg, rgba(16,185,129,0.28), rgba(6,182,212,0.18));
      border: 1px solid rgba(16,185,129,0.55); display: grid; place-items: center; flex-shrink: 0;
    }
    .brand h1 { font-size: 15.5px; font-weight: 800; color: #FFF; }
    .brand p { font-size: 10.5px; color: var(--ok); margin-top: 1px; font-weight: 600; }
    .top-actions { display: flex; align-items: center; gap: 6px; }
    .live-pill {
      display: flex; align-items: center; gap: 5px;
      background: rgba(16, 185, 129, 0.16); border: 1px solid rgba(16, 185, 129, 0.45);
      color: #A7F3D0; padding: 6px 9px; border-radius: 18px; font-size: 10.5px; font-weight: 700; cursor: pointer;
    }
    .logout-btn {
      text-decoration: none; background: rgba(239, 68, 68, 0.16); border: 1px solid rgba(239, 68, 68, 0.45);
      color: #FECACA; padding: 6px 9px; border-radius: 18px; font-size: 10.5px; font-weight: 700;
    }
    .pulse-dot {
      width: 7px; height: 7px; border-radius: 50%; background: var(--ok);
      box-shadow: 0 0 8px var(--ok); animation: pulse 1.6s infinite;
    }
    @keyframes pulse { 0%, 100% { opacity: 1; transform: scale(1); } 50% { opacity: 0.4; transform: scale(1.3); } }
    .auth-strip {
      background: rgba(16, 185, 129, 0.12); border: 1px solid rgba(16, 185, 129, 0.35);
      border-radius: 12px; padding: 9px 12px; display: flex; justify-content: space-between; align-items: center;
      font-size: 11px; color: #D1FAE5; gap: 8px;
    }
    .auth-strip strong { color: #FFF; }
    .auth-doc {
      background: rgba(5, 15, 11, 0.72); border: 1px solid rgba(56, 189, 248, 0.4);
      color: #BAE6FD; padding: 3px 8px; border-radius: 8px; font-size: 10px; font-weight: 700; white-space: nowrap;
    }
    .produce-banner {
      position: relative; height: 116px; border-radius: 16px; overflow: hidden;
      border: 1px solid var(--border);
      background:
        linear-gradient(180deg, rgba(5, 15, 11, 0.12) 0%, rgba(5, 15, 11, 0.88) 100%),
        url('produce.jpg') center / cover no-repeat,
        linear-gradient(135deg, #114230 0%, #09241B 55%, #0D2E23 100%);
      padding: 12px 14px; display: flex; flex-direction: column; justify-content: space-between;
      box-shadow: 0 10px 26px rgba(0,0,0,0.4);
    }
    .banner-top { display: flex; justify-content: space-between; align-items: center; }
    .origin-chip {
      background: rgba(5, 15, 11, 0.72); backdrop-filter: blur(8px);
      border: 1px solid rgba(16, 185, 129, 0.45); color: #A7F3D0;
      font-size: 10px; font-weight: 700; letter-spacing: 0.5px; padding: 4px 9px; border-radius: 99px;
    }
    .lot-chip {
      background: rgba(5, 15, 11, 0.72); border: 1px solid rgba(255, 255, 255, 0.16);
      color: #E2E8F0; font-size: 10px; font-weight: 600; padding: 4px 8px; border-radius: 8px;
    }
    .banner-bottom { display: flex; justify-content: space-between; align-items: flex-end; gap: 8px; }
    .crop-title { font-size: 15px; font-weight: 800; color: #FFFFFF; text-shadow: 0 1px 4px rgba(0,0,0,0.7); }
    .crop-sub { font-size: 11px; color: #CBD5E1; margin-top: 2px; }
    .target-tag {
      font-size: 10px; font-weight: 700; color: #38BDF8;
      background: rgba(6, 182, 212, 0.16); border: 1px solid rgba(6, 182, 212, 0.4);
      padding: 4px 8px; border-radius: 8px; white-space: nowrap;
    }
    .card {
      background: var(--card); backdrop-filter: blur(14px); -webkit-backdrop-filter: blur(14px);
      border: 1px solid var(--border); border-radius: 16px; padding: 14px;
      box-shadow: 0 8px 24px rgba(0,0,0,0.36);
    }
    .section-label {
      font-size: 11px; font-weight: 700; text-transform: uppercase;
      letter-spacing: 0.8px; color: #A7F3D0; margin-bottom: 10px;
      display: flex; justify-content: space-between; align-items: center;
    }
    .selector-col { display: flex; flex-direction: column; gap: 8px; }
    .selector-row { display: flex; gap: 8px; align-items: center; }
    .selector-row select {
      flex: 1; background: rgba(6, 20, 15, 0.92); color: #FFF;
      border: 1px solid rgba(16,185,129,0.38); border-radius: 10px;
      padding: 9px 10px; font-size: 12px; font-weight: 600; width: 100%;
    }
    .icon-btn {
      background: rgba(255,255,255,0.08); border: 1px solid rgba(255,255,255,0.16);
      color: #FFF; border-radius: 10px; padding: 9px 11px; font-size: 12px; cursor: pointer; flex-shrink: 0;
    }
    .sim-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 6px; }
    .sim-btn {
      padding: 8px 6px; border-radius: 8px; font-size: 11px; font-weight: 700;
      cursor: pointer; text-align: center; border: 1px solid transparent;
    }
    .sim-ok { background: rgba(16,185,129,0.18); border-color: rgba(16,185,129,0.5); color: #A7F3D0; }
    .sim-z { background: rgba(56,189,248,0.18); border-color: rgba(56,189,248,0.5); color: #BAE6FD; }
    .sim-warn { background: rgba(245,158,11,0.18); border-color: rgba(245,158,11,0.5); color: #FDE68A; }
    .sim-breach { background: rgba(239,68,68,0.18); border-color: rgba(239,68,68,0.5); color: #FECACA; }
    .sim-tamper { background: rgba(168,85,247,0.18); border-color: rgba(168,85,247,0.5); color: #E9D5FF; }
    .sim-phys { background: rgba(236,72,153,0.18); border-color: rgba(236,72,153,0.5); color: #FBCFE8; }
    .hero-card { display: flex; align-items: center; gap: 14px; border-width: 1.5px; }
    .gauge-wrap { position: relative; width: 86px; height: 86px; flex-shrink: 0; }
    .gauge-wrap svg { transform: rotate(-90deg); width: 86px; height: 86px; }
    .gauge-center {
      position: absolute; inset: 0; display: flex; flex-direction: column;
      align-items: center; justify-content: center; text-align: center;
    }
    .gauge-score { font-size: 20px; font-weight: 800; line-height: 1; }
    .gauge-sub { font-size: 9px; color: var(--muted); text-transform: uppercase; margin-top: 2px; }
    .hero-info { flex: 1; }
    .status-pill {
      display: inline-block; padding: 3px 9px; border-radius: 99px;
      font-size: 10px; font-weight: 800; letter-spacing: 0.5px; margin-bottom: 6px;
    }
    .hero-title { font-size: 15.5px; font-weight: 800; color: #FFF; line-height: 1.25; }
    .hero-desc { font-size: 12px; color: #CBD5E1; margin-top: 4px; line-height: 1.35; }
    .stepper { display: grid; grid-template-columns: repeat(4, 1fr); gap: 5px; margin-top: 4px; }
    .step {
      text-align: center; padding: 8px 4px; border-radius: 10px;
      background: var(--card-inner); border: 1px solid rgba(255,255,255,0.08);
      font-size: 10px; color: var(--muted);
    }
    .step .step-icon { font-size: 15px; display: block; margin-bottom: 3px; }
    .step.done { border-color: rgba(16,185,129,0.38); color: #A7F3D0; }
    .step.current {
      background: rgba(16,185,129,0.22); border-color: var(--ok);
      color: #FFF; font-weight: 700; box-shadow: 0 0 12px rgba(16,185,129,0.22);
    }
    .kpi-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 9px; }
    .kpi {
      background: var(--card-inner); border: 1px solid rgba(255,255,255,0.08);
      border-radius: 12px; padding: 11px 12px;
    }
    .kpi-lbl { font-size: 10px; color: var(--muted); text-transform: uppercase; letter-spacing: 0.5px; }
    .kpi-val { font-size: 18px; font-weight: 800; margin-top: 3px; }
    .kpi-hint { font-size: 10px; color: var(--muted); margin-top: 2px; line-height: 1.3; }
    .algo-card { border-color: rgba(56, 189, 248, 0.42); }
    .spark-box {
      background: var(--card-inner); border: 1px solid rgba(255,255,255,0.08);
      border-radius: 12px; padding: 10px;
    }
    .spark-svg { width: 100%; height: 78px; display: block; overflow: visible; }
    .hash-panel {
      background: rgba(4, 12, 9, 0.9); border: 1px solid rgba(16,185,129,0.28);
      border-radius: 12px; padding: 11px; font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    }
    .hash-row { font-size: 11px; color: var(--muted); margin-bottom: 6px; word-break: break-all; }
    .hash-row strong { color: #A7F3D0; display: block; font-size: 10px; margin-bottom: 2px; }
    .crypto-actions { display: flex; gap: 8px; margin-top: 8px; }
    .btn-verify {
      flex: 1; background: rgba(16,185,129,0.2); border: 1px solid var(--ok);
      color: #A7F3D0; padding: 8px; border-radius: 8px; font-size: 11px; font-weight: 700; cursor: pointer;
    }
    .btn-tamper {
      flex: 1; background: rgba(168,85,247,0.18); border: 1px solid var(--tamper);
      color: #E9D5FF; padding: 8px; border-radius: 8px; font-size: 11px; font-weight: 700; cursor: pointer;
    }
    .verify-banner {
      margin-top: 8px; padding: 8px 10px; border-radius: 8px; font-size: 11.5px;
      font-weight: 700; display: none; line-height: 1.35;
    }
    .meta-row {
      display: flex; justify-content: space-between; align-items: center;
      padding: 7px 0; border-bottom: 1px solid rgba(255,255,255,0.07); font-size: 12px;
    }
    .meta-row:last-child { border-bottom: none; }
    .meta-k { color: var(--muted); }
    .meta-v { font-weight: 600; text-align: right; }
    .map-btn {
      color: #38BDF8; text-decoration: none; font-weight: 700;
      background: rgba(56,189,248,0.14); padding: 3px 8px; border-radius: 6px; font-size: 11px;
    }
    .trail-item {
      display: flex; justify-content: space-between; align-items: center;
      padding: 9px 10px; border-radius: 10px; margin-bottom: 6px;
      background: var(--card-inner); border: 1px solid rgba(255,255,255,0.06);
      font-size: 12px; cursor: pointer;
    }
    .trail-item:hover { border-color: rgba(16,185,129,0.5); }
    .trail-item.selected { border-color: var(--ok); background: rgba(16,185,129,0.16); }
    .err-box {
      background: rgba(239,68,68,0.22); border: 1px solid var(--breach);
      color: #FECACA; padding: 11px; border-radius: 12px; font-size: 12px; display: none; line-height: 1.4;
    }
    .cache-note { text-align: center; font-size: 10.5px; color: var(--warn); display: none; }
    .footer {
      text-align: center; font-size: 10.5px; color: #CBD5E1;
      text-shadow: 0 1px 3px rgba(0,0,0,0.8); padding: 4px 0 12px;
    }
  </style>
</head>
<body data-csv="<?php echo htmlspecialchars($csvUrl, ENT_QUOTES, 'UTF-8'); ?>"
      data-shipment="<?php echo htmlspecialchars($requestedShipment, ENT_QUOTES, 'UTF-8'); ?>"
      data-block="<?php echo htmlspecialchars($requestedBlock, ENT_QUOTES, 'UTF-8'); ?>">
  <div class="app">
    <div class="topbar">
      <div class="brand-wrap">
        <div class="logo-badge">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#10B981" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M12 2L19 6V12C19 16.5 16 20.5 12 22C8 20.5 5 16.5 5 12V6L12 2Z"/>
            <path d="M12 7V17M8.5 9.5L15.5 14.5M15.5 9.5L8.5 14.5" stroke="#38BDF8" stroke-width="1.6"/>
          </svg>
        </div>
        <div class="brand">
          <h1>FarmToFork AI</h1>
          <p>Authorized Manager Portal</p>
        </div>
      </div>
      <div class="top-actions">
        <button id="autoSyncBtn" class="live-pill" onclick="toggleAutoSync()">
          <span id="pulseDot" class="pulse-dot"></span>
          <span id="syncText">LIVE 10s</span>
        </button>
        <a href="passport.php?logout=1" class="logout-btn">Logout</a>
      </div>
    </div>

    <div class="auth-strip">
      <div>
        ✓ <strong><?php echo htmlspecialchars((string)$authUser['full_name'], ENT_QUOTES, 'UTF-8'); ?></strong>
        (<?php echo htmlspecialchars((string)$authUser['staff_id'], ENT_QUOTES, 'UTF-8'); ?>) •
        <?php echo htmlspecialchars((string)$authUser['role_title'], ENT_QUOTES, 'UTF-8'); ?>
      </div>
      <span class="auth-doc"><?php echo htmlspecialchars((string)$authUser['doc_number'], ENT_QUOTES, 'UTF-8'); ?></span>
    </div>

    <div class="produce-banner">
      <div class="banner-top">
        <span class="origin-chip">📍 CAMERON HIGHLANDS • 1,500M</span>
        <span id="lotBadge" class="lot-chip">LOT #<?php echo htmlspecialchars($requestedShipment, ENT_QUOTES, 'UTF-8'); ?></span>
      </div>
      <div class="banner-bottom">
        <div>
          <div id="cropTitle" class="crop-title">Highland Strawberries &amp; Lettuce</div>
          <div id="cropSub" class="crop-sub">Cold-Chain Corridor → Klang Valley</div>
        </div>
        <span class="target-tag">1.0–4.0°C SLA</span>
      </div>
    </div>

    <div id="errorBox" class="err-box"></div>
    <?php if ($simNotice !== ''): ?>
      <div class="card" style="font-size:12px; line-height:1.4; border-color:<?php echo $simNoticeStatus === 'success' ? 'rgba(16,185,129,0.65)' : 'rgba(239,68,68,0.75)'; ?>; color:<?php echo $simNoticeStatus === 'success' ? '#A7F3D0' : '#FECACA'; ?>;">
        <?php echo htmlspecialchars($simNotice, ENT_QUOTES, 'UTF-8'); ?>
      </div>
    <?php endif; ?>
    <div id="cacheNote" class="cache-note">Showing cached offline snapshot (retrying sync...)</div>

    <div class="card selector-col">
      <div class="section-label" style="margin-bottom:2px;">
        <span>Shipment &amp; Telemetry Block Filter</span>
        <span style="color:var(--ok); font-size:10px;">Star Schema</span>
      </div>
      <div class="selector-row">
        <select id="shipmentSelect" onchange="changeShipment(this.value)">
          <?php foreach ($shipments as $s): ?>
            <option value="<?php echo htmlspecialchars((string)$s['shipment_id'], ENT_QUOTES, 'UTF-8'); ?>" <?php echo $requestedShipment === $s['shipment_id'] ? 'selected' : ''; ?>>
              <?php echo htmlspecialchars($s['shipment_id'] . ' • ' . ($s['do_number'] ? $s['do_number'] . ' • ' : '') . $s['carrier_name'] . ' (' . $s['truck_plate'] . ')', ENT_QUOTES, 'UTF-8'); ?>
            </option>
          <?php endforeach; ?>
          <option value="ALL" <?php echo $requestedShipment === 'ALL' ? 'selected' : ''; ?>>ALL FLEETS (Multi-Carrier View)</option>
        </select>
      </div>
      <div class="selector-row">
        <select id="blockSelect" onchange="selectBlock(this.value)">
          <option>Loading telemetry blocks...</option>
        </select>
        <button class="icon-btn" title="Sync Now" onclick="loadTelemetry(true)">↻</button>
      </div>
    </div>

    <div class="card">
      <div class="section-label">
        <span>Live Engine Scenario Controls</span>
        <span id="simTargetBadge" style="color:#FFF; font-size:10px;">Target: <?php echo $requestedShipment === 'ALL' ? 'ALL FLEETS' : htmlspecialchars($requestedShipment, ENT_QUOTES, 'UTF-8'); ?></span>
      </div>
      <form method="POST" class="sim-grid">
        <input type="hidden" id="simShipmentInput" name="shipment_id" value="<?php echo htmlspecialchars($requestedShipment, ENT_QUOTES, 'UTF-8'); ?>" />
        <button type="submit" name="sim_action" value="full_ok" class="sim-btn sim-ok">▶ 4-Stage OK Baseline</button>
        <button type="submit" name="sim_action" value="early_z" class="sim-btn sim-z">⚡ Early Z-Drift (3.75°C)</button>
        <button type="submit" name="sim_action" value="warn_fefo" class="sim-btn sim-warn">⚠ FEFO Warn (4.65°C)</button>
        <button type="submit" name="sim_action" value="breach_sla" class="sim-btn sim-breach">🔥 SLA Breach (6.85°C)</button>
        <button type="submit" name="sim_action" value="tamper_door" class="sim-btn sim-tamper">🚪 Door OPEN Tamper</button>
        <button type="submit" name="sim_action" value="stealth_physics" class="sim-btn sim-phys">🕵 Stealth Door Physics</button>
      </form>
    </div>

    <div id="heroCard" class="card hero-card">
      <div class="gauge-wrap">
        <svg viewBox="0 0 88 88">
          <circle cx="44" cy="44" r="36" fill="none" stroke="rgba(255,255,255,0.12)" stroke-width="8"></circle>
          <circle id="gaugeArc" cx="44" cy="44" r="36" fill="none" stroke="#10B981" stroke-width="8"
                  stroke-linecap="round" stroke-dasharray="226.2" stroke-dashoffset="20"></circle>
        </svg>
        <div class="gauge-center">
          <div id="gaugeScore" class="gauge-score">--%</div>
          <div class="gauge-sub">Integrity</div>
        </div>
      </div>
      <div class="hero-info">
        <span id="statusPill" class="status-pill">SYNCING</span>
        <div id="heroTitle" class="hero-title">Connecting to Ledger...</div>
        <div id="heroDesc" class="hero-desc">Verifying live Cameron Highlands cold-chain telemetry.</div>
      </div>
    </div>

    <div class="card">
      <div class="section-label">
        <span>Cold-Chain Corridor Journey</span>
        <span id="stageBadge" style="color:#FFF;">--</span>
      </div>
      <div class="stepper">
        <div id="st0" class="step"><span class="step-icon">🌱</span>Pre-Cool</div>
        <div id="st1" class="step"><span class="step-icon">🚚</span>Linehaul</div>
        <div id="st2" class="step"><span class="step-icon">🏭</span>Cold Hub</div>
        <div id="st3" class="step"><span class="step-icon">🛒</span>Retail DC</div>
      </div>
    </div>

    <div class="kpi-grid">
      <div class="kpi">
        <div class="kpi-lbl">Chamber Temp</div>
        <div id="kTemp" class="kpi-val">-- °C</div>
        <div class="kpi-hint">HACCP Target: 1.0–4.0 °C</div>
      </div>
      <div class="kpi">
        <div class="kpi-lbl">Relative Humidity</div>
        <div id="kHumid" class="kpi-val" style="color:var(--cyan);">-- %</div>
        <div class="kpi-hint">Optimal Leafy: 85–95%</div>
      </div>
      <div class="kpi">
        <div class="kpi-lbl">3PL SLA Exposure</div>
        <div id="kSlaVal" class="kpi-val">--</div>
        <div id="kSlaHint" class="kpi-hint">Financial impact</div>
      </div>
      <div class="kpi">
        <div class="kpi-lbl">Chain Integrity</div>
        <div id="kAudit" class="kpi-val">--</div>
        <div id="kDoorHint" class="kpi-hint">Chamber Door: --</div>
      </div>
    </div>

    <div class="card algo-card">
      <div class="section-label">
        <span>Live Real-Time Analytics Engine</span>
        <span style="color:#38BDF8; font-size:10px;">PHP + MySQL Live</span>
      </div>
      <div class="kpi-grid">
        <div class="kpi">
          <div class="kpi-lbl">Rolling Z-Score</div>
          <div id="aZScore" class="kpi-val">--</div>
          <div id="aZHint" class="kpi-hint">Baseline: --</div>
        </div>
        <div class="kpi">
          <div class="kpi-lbl">Thermal Velocity</div>
          <div id="aVel" class="kpi-val">--</div>
          <div id="aVelHint" class="kpi-hint">Rate of heat rise</div>
        </div>
        <div class="kpi">
          <div class="kpi-lbl">Door Physics Check</div>
          <div id="aPhys" class="kpi-val">--</div>
          <div id="aPhysHint" class="kpi-hint">ΔT &amp; ΔRH check</div>
        </div>
        <div class="kpi">
          <div class="kpi-lbl">Arrhenius Q₁₀ Life</div>
          <div id="aQ10" class="kpi-val">--</div>
          <div id="aQ10Hint" class="kpi-hint">168h base @ 2.0°C</div>
        </div>
      </div>
    </div>

    <div class="card">
      <div class="section-label">
        <span>Corridor Temp Curve vs. 5.0°C Limit</span>
        <span style="color:var(--muted); font-size:10px;">Recent 24 Blocks</span>
      </div>
      <div class="spark-box">
        <svg id="sparkSvg" class="spark-svg" viewBox="0 0 360 78" preserveAspectRatio="none"></svg>
      </div>
    </div>

    <div id="cryptoCard" class="card">
      <div class="section-label">
        <span>SHA-256 Cryptographic Proof</span>
        <span style="color:var(--ok); font-size:10px;">Anti-Spoof Ledger</span>
      </div>
      <div class="hash-panel">
        <div class="hash-row">
          <strong>RECORDED BLOCK HASH (MYSQL):</strong>
          <span id="storedHash">--</span>
        </div>
        <div class="hash-row" style="margin-bottom:0;">
          <strong>LIVE COMPUTED SHA-256 DIGEST:</strong>
          <span id="computedHash" style="color:#38BDF8;">Click Verify to compute payload digest...</span>
        </div>
      </div>
      <div class="crypto-actions">
        <button class="btn-verify" onclick="runCryptoVerify(false)">✓ Verify SHA-256</button>
        <button class="btn-tamper" onclick="runCryptoVerify(true)">⚠ Simulate Tamper</button>
      </div>
      <div id="verifyBanner" class="verify-banner"></div>
    </div>

    <div class="card">
      <div class="section-label">
        <span>Batch Provenance &amp; Fleet Metadata</span>
        <span id="blockNumTag" style="color:#FFF;">#--</span>
      </div>
      <div class="meta-row"><span class="meta-k">Shipment ID</span><span id="mShipment" class="meta-v">--</span></div>
      <div class="meta-row"><span class="meta-k">DO / PO Document</span><span id="mDocNo" class="meta-v">--</span></div>
      <div class="meta-row"><span class="meta-k">Destination Hub</span><span id="mDest" class="meta-v">--</span></div>
      <div class="meta-row"><span class="meta-k">Recorded Time (MYT)</span><span id="mTime" class="meta-v">--</span></div>
      <div class="meta-row"><span class="meta-k">3PL Carrier &amp; Plate</span><span id="mCarrier" class="meta-v">--</span></div>
      <div class="meta-row"><span class="meta-k">Assigned Driver</span><span id="mDriver" class="meta-v">--</span></div>
      <div class="meta-row"><span class="meta-k">Edge IoT Node</span><span id="mDevice" class="meta-v">--</span></div>
      <div class="meta-row"><span class="meta-k">FEFO Routing</span><span id="mFefo" class="meta-v">--</span></div>
      <div class="meta-row"><span class="meta-k">Checkpoint GPS</span><span id="mGps" class="meta-v">--</span></div>
    </div>

    <div class="card">
      <div class="section-label">
        <span>Audit Trail (Tap Any Block)</span>
        <span id="totalCount" style="color:var(--muted);">0 Blocks</span>
      </div>
      <div id="trailList"></div>
    </div>

    <div class="footer">FarmToFork AI • M5StickS3 + MySQL Star Schema • Live Z-Score, Q₁₀ &amp; SHA-256</div>
  </div>

  <script id="shipmentMetaJson" type="application/json"><?php echo $metaJsonSafe; ?></script>

  <script>
    window.onerror = function(msg, url, line) {
      var box = document.getElementById("errorBox");
      if (box) {
        box.textContent = "Script error (line " + line + "): " + msg;
        box.style.display = "block";
      }
    };

    var SHIPMENT_META = {};
    try {
      var metaEl = document.getElementById("shipmentMetaJson");
      if (metaEl && metaEl.textContent) {
        SHIPMENT_META = JSON.parse(metaEl.textContent);
      }
    } catch (metaErr) {
      SHIPMENT_META = {};
    }

    var CSV_URL = (document.body.getAttribute("data-csv") || "").trim();
    var INITIAL_BLOCK = (document.body.getAttribute("data-block") || "").trim();
    var activeShipment = (document.body.getAttribute("data-shipment") || "SHP-004").trim();
    var rawRows = [];
    var allRows = [];
    var currentRow = null;
    var autoSync = true;
    var syncTimer = null;

    function esc(str) {
      var s = String(str == null ? "" : str);
      return s
        .split("&").join("&amp;")
        .split("<").join("&lt;")
        .split(">").join("&gt;")
        .split('"').join("&quot;")
        .split("'").join("&#39;");
    }

    function sha256Hex(input) {
      var ascii = unescape(encodeURIComponent(String(input == null ? "" : input)));
      function rightRotate(v, amount) { return (v >>> amount) | (v << (32 - amount)); }
      var mathPow = Math.pow, maxWord = mathPow(2, 32);
      var result = "", words = [], asciiBitLength = ascii.length * 8;
      var hash = [], k = [];
      var primeCounter = 0, isComposite = {};
      for (var candidate = 2; primeCounter < 64; candidate++) {
        if (!isComposite[candidate]) {
          for (var i = 0; i < 313; i += candidate) isComposite[i] = candidate;
          hash[primeCounter] = (mathPow(candidate, 0.5) * maxWord) | 0;
          k[primeCounter++] = (mathPow(candidate, 1 / 3) * maxWord) | 0;
        }
      }
      ascii += String.fromCharCode(128);
      while (ascii.length % 64 - 56) ascii += String.fromCharCode(0);
      for (var i = 0; i < ascii.length; i++) {
        var j = ascii.charCodeAt(i);
        words[i >> 2] |= j << ((3 - i) % 4) * 8;
      }
      words[words.length] = (asciiBitLength / maxWord) | 0;
      words[words.length] = asciiBitLength;
      for (var j = 0; j < words.length;) {
        var w = words.slice(j, j += 16), oldHash = hash.slice(0);
        for (var i = 0; i < 64; i++) {
          var w15 = w[i - 15], w2 = w[i - 2];
          var a = hash[0], e = hash[4];
          var temp1 = hash[7]
            + (rightRotate(e, 6) ^ rightRotate(e, 11) ^ rightRotate(e, 25))
            + ((e & hash[5]) ^ ((~e) & hash[6]))
            + k[i]
            + (w[i] = (i < 16) ? w[i] : (
              w[i - 16]
              + (rightRotate(w15, 7) ^ rightRotate(w15, 18) ^ (w15 >>> 3))
              + w[i - 7]
              + (rightRotate(w2, 17) ^ rightRotate(w2, 19) ^ (w2 >>> 10))
            ) | 0);
          var temp2 = (rightRotate(a, 2) ^ rightRotate(a, 13) ^ rightRotate(a, 22))
            + ((a & hash[1]) ^ (a & hash[2]) ^ (hash[1] & hash[2]));
          hash.unshift((temp1 + temp2) | 0);
          hash.pop();
          hash[4] = (hash[4] + temp1) | 0;
        }
        for (var i = 0; i < 8; i++) hash[i] = (hash[i] + oldHash[i]) | 0;
      }
      for (var i = 0; i < 8; i++) {
        for (var j = 3; j + 1; j--) {
          var b = (hash[i] >> (j * 8)) & 255;
          result += ((b < 16) ? "0" : "") + b.toString(16);
        }
      }
      return result;
    }

    function parseCSV(text) {
      var clean = String(text == null ? "" : text);
      if (clean.charCodeAt(0) === 0xFEFF) clean = clean.slice(1);
      var rows = [], row = [], cell = "", inQuotes = false;
      var LF = String.fromCharCode(10), CR = String.fromCharCode(13);
      for (var i = 0; i < clean.length; i++) {
        var c = clean[i], next = clean[i + 1];
        if (inQuotes) {
          if (c === '"' && next === '"') { cell += '"'; i++; }
          else if (c === '"') { inQuotes = false; }
          else { cell += c; }
        } else {
          if (c === '"') { inQuotes = true; }
          else if (c === ",") { row.push(cell.trim()); cell = ""; }
          else if (c === LF || (c === CR && next === LF)) {
            if (c === CR) i++;
            row.push(cell.trim());
            if (row.some(function(v) { return v !== ""; })) rows.push(row);
            row = []; cell = "";
          } else if (c !== CR) { cell += c; }
        }
      }
      if (cell.length > 0 || row.length > 0) {
        row.push(cell.trim());
        if (row.some(function(v) { return v !== ""; })) rows.push(row);
      }
      return rows;
    }

    function changeShipment(shp) {
      activeShipment = shp;
      currentRow = null;
      document.getElementById("simShipmentInput").value = shp;
      document.getElementById("simTargetBadge").textContent =
        (shp === "ALL") ? "Target: ALL FLEETS" : "Target: " + shp;
      applyShipmentFilter(null);
    }

    function toggleAutoSync() {
      autoSync = !autoSync;
      document.getElementById("syncText").textContent = autoSync ? "LIVE 10s" : "PAUSED";
      document.getElementById("pulseDot").style.background = autoSync ? "#10B981" : "#94A3B8";
      document.getElementById("pulseDot").style.animation = autoSync ? "pulse 1.6s infinite" : "none";
      if (autoSync) {
        loadTelemetry(false);
        syncTimer = setInterval(function() { loadTelemetry(false); }, 10000);
      } else if (syncTimer) {
        clearInterval(syncTimer);
      }
    }

    function effectiveAlert(r) {
      return String(r.Enhanced_Alert_Status || r.Alert_Status || "OK").trim().toUpperCase();
    }

    function getStatusConfig(r) {
      var valStr = "RM " + Number(r.Cargo_Value_RM || 25000).toLocaleString();
      var alert = effectiveAlert(r);
      var phys  = String(r.Door_Physics_Flag || "").toUpperCase();
      var zFlag = String(r.Z_Flag || "").toUpperCase();

      if (String(r.Chain_Audit || "").toUpperCase() === "TAMPERED") {
        return {
          color: "#EF4444", bg: "rgba(239,68,68,0.22)", score: 10,
          pill: "DATA SPOOFING DETECTED", title: "Database Record Tampered!",
          desc: "SHA-256 hash mismatch detected! Record was altered after ingestion.",
          sla: valStr + " Claim", slaRisk: true
        };
      }
      if (alert === "TAMPER_ALERT" || phys === "PHYSICS_TAMPER") {
        return {
          color: "#A855F7", bg: "rgba(168,85,247,0.18)", score: 15,
          pill: phys === "PHYSICS_TAMPER" ? "STEALTH DOOR PHYSICS TAMPER" : "TAMPER ALERT",
          title: phys === "PHYSICS_TAMPER" ? "Bypassed Door Caught via Physics" : "Chamber Door Opened Mid-Transit",
          desc: phys === "PHYSICS_TAMPER"
            ? "Switch reported CLOSED, but simultaneous ΔT spike + ΔRH plunge exposed an unlogged opening."
            : "Unauthorized reefer door breach detected. Inspect cargo seal immediately.",
          sla: valStr + " Claim", slaRisk: true
        };
      }
      if (alert === "HACCP_BREACH") {
        return {
          color: "#EF4444", bg: "rgba(239,68,68,0.18)", score: 42,
          pill: "HACCP BREACH (>5.0°C)", title: "Thermal Excursion — Hold Cargo",
          desc: "Cold-chain limit exceeded. Divert from Grade-A retail & trigger 3PL SLA audit.",
          sla: valStr + " Risk", slaRisk: true
        };
      }
      if (alert === "EARLY_WARNING") {
        var isZOnly = (parseFloat(r.Temp_C) <= 4.0 && zFlag === "ANOMALY");
        return {
          color: "#F59E0B", bg: "rgba(245,158,11,0.18)", score: 78,
          pill: isZOnly ? "EARLY Z-SCORE DRIFT" : "EARLY WARNING (FEFO)",
          title: isZOnly ? "Early Cooling Drift Detected (<4.0°C)" : "Priority FEFO Local Route",
          desc: isZOnly
            ? "Rolling Z-Score flagged abnormal warming before crossing 4.0°C. Inspect compressor early."
            : "Thermal drift (4.1–5.0°C). Divert to nearby Klang Valley retail while Q₁₀ hours remain.",
          sla: "RM 0 (Mitigated)", slaRisk: false
        };
      }
      return {
        color: "#10B981", bg: "rgba(16,185,129,0.16)", score: 98,
        pill: "HACCP VERIFIED FRESH", title: "Optimal Cold-Chain Integrity",
        desc: "Continuous 1.0–4.0°C refrigeration verified with live anomaly & SHA-256 checks.",
        sla: "RM 0 Exposure", slaRisk: false
      };
    }

    function updateStepper(stageOrder) {
      var numericOrder = parseInt(stageOrder, 10);
      var idx;
      if (!isNaN(numericOrder)) {
        idx = Math.max(0, Math.min(3, numericOrder - 1));
      } else {
        var stageText = String(stageOrder || "").toLowerCase();
        if (stageText.indexOf("stg-02") !== -1 || stageText.indexOf("transit") !== -1 || stageText.indexOf("linehaul") !== -1) idx = 1;
        else if (stageText.indexOf("stg-03") !== -1 || stageText.indexOf("hub") !== -1 || stageText.indexOf("consolidation") !== -1) idx = 2;
        else if (stageText.indexOf("stg-04") !== -1 || stageText.indexOf("retail") !== -1 || stageText.indexOf("receiving") !== -1) idx = 3;
        else idx = 0;
      }
      for (var i = 0; i < 4; i++) {
        var el = document.getElementById("st" + i);
        el.classList.remove("done", "current");
        if (i < idx) el.classList.add("done");
        if (i === idx) el.classList.add("current");
      }
    }

    function renderSparkline(selectedId) {
      var svg = document.getElementById("sparkSvg");
      var chronological = allRows.slice().reverse().slice(-24);
      if (chronological.length < 2) {
        svg.innerHTML = '<text x="12" y="42" fill="#94A3B8" font-size="11">Add at least 2 telemetry blocks to render curve...</text>';
        return;
      }
      var W = 360, H = 78, minT = 0, maxT = 8.5;
      var yMap = function(t) { return H - ((Math.max(minT, Math.min(maxT, t)) - minT) / (maxT - minT)) * H; };
      var xMap = function(i) { return (i / (chronological.length - 1)) * (W - 12) + 6; };
      var limitY = yMap(5.0).toFixed(1);
      var pts = chronological.map(function(r, i) {
        return xMap(i).toFixed(1) + "," + yMap(parseFloat(r.Temp_C) || 3).toFixed(1);
      }).join(" ");

      var markerHtml = "";
      var selIdx = chronological.findIndex(function(r) { return String(r.Block_ID) === String(selectedId); });
      if (selIdx >= 0) {
        var cx = xMap(selIdx).toFixed(1);
        var cy = yMap(parseFloat(chronological[selIdx].Temp_C) || 3).toFixed(1);
        var tVal = parseFloat(chronological[selIdx].Temp_C);
        var dotColor = tVal > 5 ? "#EF4444" : (tVal > 4 ? "#F59E0B" : "#10B981");
        markerHtml = '<circle cx="' + cx + '" cy="' + cy + '" r="5" fill="' + dotColor + '" stroke="#FFFFFF" stroke-width="2" />';
      }
      svg.innerHTML =
        '<line x1="0" y1="' + limitY + '" x2="' + W + '" y2="' + limitY + '" stroke="#EF4444" stroke-width="1.2" stroke-dasharray="4,3" />' +
        '<text x="4" y="' + Math.max(10, limitY - 3) + '" fill="#FCA5A5" font-size="9" font-weight="700">5.0°C HACCP LIMIT</text>' +
        '<polyline fill="none" stroke="#10B981" stroke-width="2.2" stroke-linejoin="round" points="' + pts + '" />' +
        markerHtml;
    }

    function showVerifyMessage(message, tone) {
      var banner = document.getElementById("verifyBanner");
      var styles = {
        success: { background: "rgba(16,185,129,0.22)", border: "1px solid #10B981", color: "#A7F3D0" },
        warning: { background: "rgba(245,158,11,0.20)", border: "1px solid #F59E0B", color: "#FDE68A" },
        danger:  { background: "rgba(239,68,68,0.22)", border: "1px solid #EF4444", color: "#FECACA" },
        demo:    { background: "rgba(168,85,247,0.22)", border: "1px solid #A855F7", color: "#E9D5FF" }
      };
      var style = styles[tone] || styles.warning;
      banner.style.display = "block";
      banner.style.background = style.background;
      banner.style.border = style.border;
      banner.style.color = style.color;
      banner.textContent = message;
    }

    function runCryptoVerify(simulateTamper) {
      if (!currentRow) return;
      var r = currentRow;
      var storedHash = String(r.Block_Hash || "").trim().toLowerCase();
      var canonicalPayload = String(r.Hash_Payload || "");

      if (simulateTamper) {
        if (!canonicalPayload) {
          document.getElementById("computedHash").textContent = "Canonical payload unavailable";
          showVerifyMessage("LOCAL DEMONSTRATION ONLY: export_csv.php did not provide Hash_Payload.", "demo");
          return;
        }
        var alteredPayload = canonicalPayload;
        var tempText = String(r.Temp_C == null ? "" : r.Temp_C);
        if (tempText && alteredPayload.indexOf(tempText) !== -1) {
          alteredPayload = alteredPayload.replace(tempText, "2.10_FAKED");
        } else {
          alteredPayload += "|SIMULATED_TAMPER";
        }
        document.getElementById("computedHash").textContent = sha256Hex(alteredPayload);
        showVerifyMessage("LOCAL SIMULATION: altering the temperature produces a completely different SHA-256 digest (MySQL row untouched).", "demo");
        return;
      }

      if (!canonicalPayload || !storedHash) {
        document.getElementById("computedHash").textContent = "Cannot compute — payload/hash missing";
        showVerifyMessage("INDEPENDENT VERIFICATION UNAVAILABLE: missing Hash_Payload or Block_Hash.", "warning");
        return;
      }

      var digest = sha256Hex(canonicalPayload).toLowerCase();
      document.getElementById("computedHash").textContent = digest;

      if (String(r.Chain_Audit || "").toUpperCase() === "TAMPERED" || digest !== storedHash) {
        showVerifyMessage("SPOOFING / TAMPER EVIDENCE: Block #" + r.Block_ID + " does not match its stored SHA-256 hash!", "danger");
      } else if (String(r.Chain_Audit || "").toUpperCase() !== "VERIFIED") {
        showVerifyMessage("PAYLOAD HASH MATCHES, server status: " + (r.Chain_Audit || "not supplied") + ".", "warning");
      } else {
        showVerifyMessage("CRYPTOGRAPHICALLY VERIFIED: Block #" + r.Block_ID + " digest matches MySQL SHA-256 hash and server chain audit is VERIFIED.", "success");
      }
    }

    function selectBlock(blockId) { renderBlock(blockId); }

    function renderBlock(blockId) {
      var r = allRows.find(function(x) { return String(x.Block_ID) === String(blockId); }) || allRows[0];
      if (!r) return;
      currentRow = r;

      document.getElementById("lotBadge").textContent = "LOT #" + r.Shipment_ID;
      document.getElementById("cropTitle").textContent = r.Produce_Type || "Highland Fresh Produce";
      document.getElementById("cropSub").textContent = (r.Origin_Hub || "Cameron Highlands") + " → " + (r.Destination_Hub || "Klang Valley");

      document.getElementById("blockSelect").value = r.Block_ID;
      document.getElementById("blockNumTag").textContent = "Block #" + r.Block_ID;
      document.getElementById("stageBadge").textContent = r.Stage || r.Stage_ID || "--";

      var cfg = getStatusConfig(r);
      var hero = document.getElementById("heroCard");
      hero.style.borderColor = cfg.color;
      hero.style.background = "linear-gradient(135deg, " + cfg.bg + ", rgba(10,26,20,0.88))";

      var circumference = 226.2;
      var offset = circumference - (cfg.score / 100) * circumference;
      var arc = document.getElementById("gaugeArc");
      arc.style.stroke = cfg.color;
      arc.style.strokeDashoffset = offset.toFixed(1);
      document.getElementById("gaugeScore").textContent = cfg.score + "%";
      document.getElementById("gaugeScore").style.color = cfg.color;

      var pill = document.getElementById("statusPill");
      pill.textContent = cfg.pill;
      pill.style.background = cfg.bg;
      pill.style.color = cfg.color;
      pill.style.border = "1px solid " + cfg.color;

      document.getElementById("heroTitle").textContent = cfg.title;
      document.getElementById("heroDesc").textContent = cfg.desc;

      updateStepper(r.Stage_Order || r.Stage_ID || r.Stage);

      var tNum = parseFloat(r.Temp_C);
      var kTemp = document.getElementById("kTemp");
      kTemp.textContent = isNaN(tNum) ? r.Temp_C : (tNum.toFixed(2) + " °C");
      kTemp.style.color = tNum > 5.0 ? "#EF4444" : (tNum > 4.0 ? "#F59E0B" : "#10B981");

      document.getElementById("kHumid").textContent = r.Humidity_RH + "%";

      var kSlaVal = document.getElementById("kSlaVal");
      kSlaVal.textContent = cfg.sla;
      kSlaVal.style.color = cfg.slaRisk ? "#EF4444" : "#10B981";
      document.getElementById("kSlaHint").textContent = "3PL SLA financial impact";

      var kAudit = document.getElementById("kAudit");
      kAudit.textContent = r.Chain_Audit || "NOT AUDITED";
      kAudit.style.color = String(r.Chain_Audit || "").toUpperCase() === "VERIFIED" ? "#10B981" :
        (String(r.Chain_Audit || "").toUpperCase() === "TAMPERED" ? "#EF4444" : "#F59E0B");
      document.getElementById("kDoorHint").textContent = "Chamber Door: " + r.Door_Status;

      // Live Real-Time Algorithm Telemetry Panel
      var zNum = parseFloat(r.Z_Score);
      var aZScore = document.getElementById("aZScore");
      var aZHint  = document.getElementById("aZHint");
      if (!isNaN(zNum)) {
        var zFlag = String(r.Z_Flag || (zNum > 2.5 ? "ANOMALY" : "NORMAL")).toUpperCase();
        aZScore.textContent = zNum.toFixed(2) + " σ";
        aZScore.style.color = (zFlag === "ANOMALY") ? "#F59E0B" : "#10B981";
        aZHint.textContent = zFlag + " • " + (r.Baseline_Source || "LIVE") + (r.Prior_Mean_C ? (" (μ=" + r.Prior_Mean_C + "°C)") : "");
      } else {
        aZScore.textContent = "Legacy";
        aZScore.style.color = "#94A3B8";
        aZHint.textContent = "Update export_csv.php";
      }

      var vNum = parseFloat(r.Thermal_Velocity_C_Min);
      var aVel = document.getElementById("aVel");
      var aVelHint = document.getElementById("aVelHint");
      if (!isNaN(vNum)) {
        aVel.textContent = (vNum >= 0 ? "+" : "") + vNum.toFixed(3) + " °C/m";
        aVel.style.color = vNum >= 0.05 ? "#EF4444" : (vNum > 0.02 ? "#F59E0B" : "#38BDF8");
        aVelHint.textContent = (r.Delta_T_C !== "" && r.Delta_T_C != null) ? ("Step ΔT: " + (parseFloat(r.Delta_T_C) >= 0 ? "+" : "") + r.Delta_T_C + "°C") : "Rate of heat rise";
      } else if (r.Delta_T_C !== "" && r.Delta_T_C != null) {
        var dtNum = parseFloat(r.Delta_T_C);
        aVel.textContent = (dtNum >= 0 ? "+" : "") + dtNum.toFixed(2) + " °C";
        aVel.style.color = dtNum >= 0.35 ? "#F59E0B" : "#38BDF8";
        aVelHint.textContent = "Burst step ΔT (<3s interval)";
      } else {
        aVel.textContent = "--";
        aVel.style.color = "#94A3B8";
        aVelHint.textContent = "First block or legacy";
      }

      var physFlag = String(r.Door_Physics_Flag || "").toUpperCase();
      var aPhys = document.getElementById("aPhys");
      var aPhysHint = document.getElementById("aPhysHint");
      if (physFlag) {
        aPhys.textContent = physFlag === "PHYSICS_TAMPER" ? "TAMPER!" : (physFlag === "CONFIRMED_OPEN" ? "OPEN" : "NORMAL");
        aPhys.style.color = physFlag === "PHYSICS_TAMPER" ? "#EC4899" : (physFlag === "CONFIRMED_OPEN" ? "#A855F7" : "#10B981");
        var dRhStr = (r.Delta_RH !== "" && r.Delta_RH != null) ? ("ΔRH " + r.Delta_RH + "%") : "ΔT/ΔRH OK";
        aPhysHint.textContent = physFlag === "PHYSICS_TAMPER" ? ("Switch CLOSED • " + dRhStr) : dRhStr;
      } else {
        aPhys.textContent = "NORMAL";
        aPhys.style.color = "#94A3B8";
        aPhysHint.textContent = "Pre-upgrade block";
      }

      var q10Num = parseFloat(r.Instant_Q10_Life_Hrs);
      if (isNaN(q10Num) && !isNaN(tNum)) {
        q10Num = Math.min(168.0, Math.max(0.1, 168.0 / Math.pow(4.0, (tNum - 2.0) / 10.0)));
      }
      var aQ10 = document.getElementById("aQ10");
      var aQ10Hint = document.getElementById("aQ10Hint");
      if (!isNaN(q10Num)) {
        aQ10.textContent = q10Num.toFixed(1) + " hrs";
        aQ10.style.color = q10Num < 90 ? "#EF4444" : (q10Num < 130 ? "#F59E0B" : "#10B981");
        aQ10Hint.textContent = (q10Num / 24.0).toFixed(1) + " days left (Q₁₀=4.0)";
      } else {
        aQ10.textContent = "--";
        aQ10Hint.textContent = "168h base @ 2.0°C";
      }

      document.getElementById("storedHash").textContent = r.Block_Hash;
      document.getElementById("computedHash").textContent = "Click Verify to compute payload digest...";
      document.getElementById("verifyBanner").style.display = "none";

      document.getElementById("cryptoCard").style.borderColor =
        (String(r.Chain_Audit || "").toUpperCase() === "TAMPERED") ? "rgba(239,68,68,0.65)" : "rgba(168,85,247,0.45)";

      var meta = SHIPMENT_META[r.Shipment_ID] || {};
      var doNo = r.DO_Number || meta.do_number || "--";
      var poNo = r.PO_Number || meta.po_number || "--";

      document.getElementById("mShipment").textContent = (r.Shipment_ID || "--") + (r.Produce_Type ? " (" + r.Produce_Type + ")" : "");
      document.getElementById("mDocNo").textContent = doNo + " / " + poNo;
      document.getElementById("mDest").textContent = r.Destination_Hub || "--";
      document.getElementById("mTime").textContent = r.Timestamp || "--";
      document.getElementById("mCarrier").textContent = r.Carrier_ID || "--";
      document.getElementById("mDriver").textContent = r.Driver_Name || "--";
      document.getElementById("mDevice").textContent = r.Device_ID || "--";
      document.getElementById("mFefo").textContent = r.FEFO_Action || "--";

      var gpsEl = document.getElementById("mGps");
      if (r.Lat_Lng) {
        gpsEl.innerHTML = '<a class="map-btn" target="_blank" href="https://maps.google.com/?q=' + encodeURIComponent(r.Lat_Lng) + '">' + esc(r.Lat_Lng) + ' ↗</a>';
      } else {
        gpsEl.textContent = "--";
      }

      renderSparkline(r.Block_ID);

      document.querySelectorAll(".trail-item").forEach(function(el) {
        el.classList.toggle("selected", el.getAttribute("data-id") === String(r.Block_ID));
      });
    }

    function applyShipmentFilter(preferredBlockId) {
      allRows = rawRows.filter(function(r) {
        return activeShipment === "ALL" || r.Shipment_ID === activeShipment;
      });
      allRows.sort(function(a, b) {
        return (parseInt(b.Block_ID, 10) || 0) - (parseInt(a.Block_ID, 10) || 0);
      });

      document.getElementById("totalCount").textContent = allRows.length + " Blocks";

      var select = document.getElementById("blockSelect");
      var trail = document.getElementById("trailList");

      if (allRows.length === 0) {
        select.innerHTML = '<option>No logs yet — click a Scenario button below!</option>';
        trail.innerHTML = '<div style="font-size:12px; color:#94A3B8; text-align:center; padding:10px;">Shipment ' + esc(activeShipment) + ' has 0 telemetry blocks yet. Click "4-Stage OK Baseline" above to start!</div>';
        document.getElementById("lotBadge").textContent = "LOT #" + activeShipment;
        document.getElementById("heroTitle").textContent = "Ready for Telemetry";
        document.getElementById("heroDesc").textContent = "Use the live scenario controls above or press M5StickS3 to log data.";
        document.getElementById("statusPill").textContent = "STANDBY";
        document.getElementById("gaugeScore").textContent = "--%";
        return;
      }

      select.innerHTML = allRows.map(function(r) {
        return '<option value="' + esc(r.Block_ID) + '">Block #' + esc(r.Block_ID) + ' • ' + esc(r.Shipment_ID) + ' • ' + esc(effectiveAlert(r)) + ' (' + esc(r.Temp_C) + '°C)</option>';
      }).join("");

      trail.innerHTML = allRows.slice(0, 10).map(function(r) {
        var cfg = getStatusConfig(r);
        var auditColor = r.Chain_Audit === "VERIFIED" ? "#10B981" : "#EF4444";
        var zTag = r.Z_Score ? (" • Z=" + r.Z_Score) : "";
        return '<div class="trail-item" data-id="' + esc(r.Block_ID) + '">' +
          '<div><strong>#' + esc(r.Block_ID) + '</strong> • ' + esc(r.Stage) +
          '<div style="font-size:10px; color:#94A3B8; margin-top:2px;">' + esc(r.Shipment_ID) + ' • ' + esc(r.Carrier_ID) + esc(zTag) + '</div></div>' +
          '<div style="text-align:right;"><div style="color:' + cfg.color + '; font-weight:800;">' + esc(r.Temp_C) + '°C</div>' +
          '<div style="font-size:10px; color:' + auditColor + '; font-weight:700;">' + esc(r.Chain_Audit) + '</div></div></div>';
      }).join("");

      var targetBlock = preferredBlockId || (currentRow ? currentRow.Block_ID : allRows[0].Block_ID);
      renderBlock(targetBlock);
    }

    document.getElementById("trailList").addEventListener("click", function(ev) {
      var item = ev.target.closest ? ev.target.closest(".trail-item") : null;
      if (item) {
        var bid = item.getAttribute("data-id");
        if (bid) selectBlock(bid);
      }
    });

    function hydrateData(csvText, fromCache) {
      var cleanText = String(csvText == null ? "" : csvText);
      if (cleanText.charCodeAt(0) === 0xFEFF) cleanText = cleanText.slice(1);
      cleanText = cleanText.trim();
      if (!cleanText) throw new Error("export_csv.php returned an empty response.");
      if (cleanText.charAt(0) === "<") {
        throw new Error("Database bridge returned HTML instead of CSV. Check export_csv.php and db.php.");
      }

      var parsed = parseCSV(cleanText);
      if (parsed.length < 1 || !parsed[0].length) throw new Error("CSV header row is missing.");

      var headers = parsed[0].map(function(h) {
        var s = String(h || "");
        if (s.charCodeAt(0) === 0xFEFF) s = s.slice(1);
        return s.trim();
      });
      var requiredHeaders = ["Block_ID", "Shipment_ID", "Temp_C", "Alert_Status"];
      var missingHeaders = requiredHeaders.filter(function(h) { return headers.indexOf(h) === -1; });
      if (missingHeaders.length) {
        throw new Error("export_csv.php is missing required columns: " + missingHeaders.join(", ") + ".");
      }

      rawRows = parsed.slice(1).map(function(cols) {
        var obj = {};
        headers.forEach(function(h, i) { obj[h] = cols[i] == null ? "" : cols[i]; });
        return obj;
      }).filter(function(row) {
        return String(row.Block_ID || "").trim() !== "";
      });

      try { document.getElementById("cacheNote").style.display = fromCache ? "block" : "none"; } catch (e) {}
      applyShipmentFilter(currentRow ? currentRow.Block_ID : INITIAL_BLOCK);
    }

    var telemetryRequestInFlight = false;

    async function loadTelemetry(manual) {
      if (telemetryRequestInFlight) return;
      telemetryRequestInFlight = true;
      var err = document.getElementById("errorBox");
      err.style.display = "none";

      try {
        if (!CSV_URL) throw new Error("MySQL export endpoint is not configured.");
        var sep = CSV_URL.indexOf("?") !== -1 ? "&" : "?";
        var res = await fetch(CSV_URL + sep + "_t=" + Date.now(), {
          method: "GET",
          cache: "no-store",
          headers: { "Accept": "text/csv" }
        });
        if (!res.ok) throw new Error("HTTP " + res.status + " from export_csv.php");
        var responseText = await res.text();
        hydrateData(responseText, false);
        try { localStorage.setItem("f2f_mysql_csv", responseText); } catch (storageError) {}
      } catch (e) {
        var cached = null;
        try { cached = localStorage.getItem("f2f_mysql_csv"); } catch (storageError) {}
        if (cached) {
          try {
            hydrateData(cached, true);
            err.textContent = "Live MySQL sync unavailable. Showing last snapshot: " + e.message;
            err.style.display = "block";
          } catch (cacheError) {
            err.textContent = "Sync error: " + e.message;
            err.style.display = "block";
          }
        } else {
          err.textContent = "Sync error: " + e.message;
          err.style.display = "block";
        }
      } finally {
        telemetryRequestInFlight = false;
      }
    }

    loadTelemetry(false);
    syncTimer = setInterval(function() { loadTelemetry(false); }, 10000);
  </script>
</body>
</html>
