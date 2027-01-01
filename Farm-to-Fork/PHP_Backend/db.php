<?php
/**
 * FarmToFork AI - Shared MySQL connections and utility functions
 * AwardSpace hosting
 *
 * Keeps the original mysqli connection ($conn) for existing scripts
 * and adds a PDO connection ($pdo) for passport.php.
 *
 * Include using:
 * require_once __DIR__ . '/db.php';
 */

// ==================== DATABASE CONFIGURATION ====================
$DB_HOST = 'fdb1028.awardspace.net';
$DB_NAME = '4807796_farm644';
$DB_USER = '4807796_farm644';
$DB_PASS = 'XXXXXXXXXXXXX';

// Keep this identical to the key configured in your ingest.php / M5 firmware.
// If the previously shared value was a real active key, rotate it and update
// every component that uses it.
$API_KEY = 'XXXXXXXXXXX';

// ==================== MYSQL CONNECTIONS ====================
try {
    // Original mysqli connection: preserved for existing PHP scripts.
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $conn = new mysqli($DB_HOST, $DB_USER, $DB_PASS, $DB_NAME);
    $conn->set_charset('utf8mb4');
    $conn->query("SET time_zone = '+08:00'");

    // Additional PDO connection: supplies the $pdo variable required by
    // passport.php. This does not replace or remove the mysqli connection.
    $dsn = "mysql:host={$DB_HOST};dbname={$DB_NAME};charset=utf8mb4";
    $pdoOptions = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    $pdo = new PDO($dsn, $DB_USER, $DB_PASS, $pdoOptions);
    $pdo->exec("SET time_zone = '+08:00'");

} catch (Throwable $e) {
    error_log('[FarmToFork AI] Database connection failed: ' . $e->getMessage());
    http_response_code(500);
    exit('FarmToFork AI database connection failed. Check db.php configuration and hosting error log.');
}

// ==================== ORIGINAL HASH FUNCTION ====================
if (!function_exists('makeBlockHash')) {
    function makeBlockHash($prev, $device, $carrier, $stage, $temp, $hum, $door, $lat, $lng, $alert) {
        $t   = number_format((float)$temp, 2, '.', '');
        $h   = number_format((float)$hum, 1, '.', '');
        $la  = number_format((float)$lat, 6, '.', '');
        $ln  = number_format((float)$lng, 6, '.', '');
        $raw = "$prev|$device|$carrier|$stage|$t|$h|$door|$la|$ln|$alert";
        return hash('sha256', $raw);
    }
}

// ==================== ORIGINAL BUSINESS ACTION FUNCTION ====================
if (!function_exists('mapBusinessAction')) {
    function mapBusinessAction($alert) {
        if ($alert === 'OK') return 'Grade-A Retail';
        if ($alert === 'EARLY_WARNING' || $alert === 'RH_OUT_OF_SPEC') return 'FEFO Local Route';
        if ($alert === 'TAMPER_ALERT') return 'Tamper Investigation';
        return 'Hold / 3PL SLA Claim';
    }
}

