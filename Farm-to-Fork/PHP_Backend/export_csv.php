<?php
/**
 * FarmToFork AI - MySQL Star Schema CSV Export (Live Analytics + DO/PO Edition)
 *
 * Exports telemetry with shipment (incl. DO/PO), fleet, stage, HACCP metadata,
 * and live real-time analytics columns (Rolling Z-Score, Thermal Velocity,
 * Door Physics, Arrhenius Q10 Shelf Life, Enhanced Alert Status).
 * Recalculates the per-shipment SHA-256 chain independently for audit display.
 *
 * Important: fputcsv() receives an explicit empty escape character so
 * PHP deprecation notices cannot contaminate the CSV response.
 */

// Never allow PHP warnings/notices to be written into the CSV response.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

try {
    require_once __DIR__ . '/db.php';

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        throw new RuntimeException('PDO database connection ($pdo) is not available.');
    }

    $sql = "SELECT
                f.block_id,
                f.shipment_id,
                f.stage_id,
                f.fleet_id,
                f.rule_id,
                f.device_id,
                f.recorded_at,
                f.temp_c,
                f.humidity_rh,
                f.door_status,
                f.prev_hash,
                f.block_hash,
                f.prior_mean_c,
                f.prior_std_c,
                f.baseline_source,
                f.z_score,
                f.z_flag,
                f.delta_t_c,
                f.thermal_velocity_c_min,
                f.delta_rh,
                f.door_physics_flag,
                f.instant_q10_life_hrs,
                f.enhanced_alert_status,
                s.do_number,
                s.po_number,
                s.produce_type,
                s.cargo_value_rm,
                s.origin_hub,
                s.destination_hub,
                fl.carrier_name,
                fl.truck_plate,
                fl.driver_name,
                st.stage_order,
                st.stage_name,
                st.location_zone,
                st.lat,
                st.lng,
                r.alert_status,
                r.fefo_action
            FROM fact_chain_telemetry f
            INNER JOIN dim_shipment s ON f.shipment_id = s.shipment_id
            INNER JOIN dim_fleet fl ON f.fleet_id = fl.fleet_id
            INNER JOIN dim_supply_stage st ON f.stage_id = st.stage_id
            INNER JOIN dim_haccp_rule r ON f.rule_id = r.rule_id
            ORDER BY f.shipment_id ASC, f.block_id ASC";

    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

    // Recalculate SHA-256 chain independently for each shipment.
    $expectedPrev = [];

    foreach ($rows as &$row) {
        $shipmentId = (string)$row['shipment_id'];

        if (!array_key_exists($shipmentId, $expectedPrev)) {
            $expectedPrev[$shipmentId] = str_repeat('0', 64);
        }

        $payload = sprintf(
            "%s|%s|%s|%s|%s|%.2f|%.2f|%s|%s",
            $row['shipment_id'],
            $row['stage_id'],
            $row['fleet_id'],
            $row['rule_id'],
            $row['recorded_at'],
            (float)$row['temp_c'],
            (float)$row['humidity_rh'],
            $row['door_status'],
            $expectedPrev[$shipmentId]
        );

        $calculatedHash = hash('sha256', $payload);
        $storedPrevHash = strtolower(trim((string)$row['prev_hash']));
        $storedBlockHash = strtolower(trim((string)$row['block_hash']));
        $expectedPreviousHash = strtolower($expectedPrev[$shipmentId]);

        $isValid = hash_equals($expectedPreviousHash, $storedPrevHash)
            && hash_equals($calculatedHash, $storedBlockHash);

        $row['chain_audit'] = $isValid ? 'VERIFIED' : 'TAMPERED';
        $row['hash_payload'] = $payload;

        // Enrich FEFO action when live predictive algorithms escalated the event.
        $enhancedAlert = trim((string)($row['enhanced_alert_status'] ?? ''));
        if ($enhancedAlert === '') {
            $enhancedAlert = (string)$row['alert_status'];
        }
        $row['resolved_enhanced_alert'] = $enhancedAlert;

        $fefoAction = (string)$row['fefo_action'];
        $physFlag = strtoupper(trim((string)($row['door_physics_flag'] ?? '')));
        $zFlag = strtoupper(trim((string)($row['z_flag'] ?? '')));
        $q10Val = $row['instant_q10_life_hrs'];

        if ($physFlag === 'PHYSICS_TAMPER') {
            $fefoAction = 'Audit Bypassed Door (Physics)';
        } elseif ($enhancedAlert === 'EARLY_WARNING' && (float)$row['temp_c'] <= 4.0 && $zFlag === 'ANOMALY') {
            $fefoAction = 'Early Z Drift Check / Prep FEFO';
        } elseif ($q10Val !== null && $q10Val !== '' && in_array($enhancedAlert, ['EARLY_WARNING', 'HACCP_BREACH'], true)) {
            $fefoAction .= ' (' . number_format((float)$q10Val, 1, '.', '') . 'h Q10)';
        }
        $row['resolved_fefo_action'] = $fefoAction;

        // Continue from the stored hash so a broken link remains visible
        // in subsequent records instead of silently resetting the chain.
        $expectedPrev[$shipmentId] = $storedBlockHash;
    }
    unset($row);

    // Only send CSV headers after the database query and audit calculation
    // have completed successfully.
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: inline; filename="telemetry_star_schema.csv"');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');

    $output = fopen('php://output', 'w');
    if ($output === false) {
        throw new RuntimeException('Unable to open CSV output stream.');
    }

    $csvHeaders = [
        'Block_ID',
        'Timestamp',
        'Shipment_ID',
        'DO_Number',
        'PO_Number',
        'Produce_Type',
        'Cargo_Value_RM',
        'Origin_Hub',
        'Destination_Hub',
        'Carrier_ID',
        'Driver_Name',
        'Device_ID',
        'Stage',
        'Stage_Order',
        'Lat_Lng',
        'Temp_C',
        'Humidity_RH',
        'Door_Status',
        'Alert_Status',
        'Enhanced_Alert_Status',
        'FEFO_Action',
        'Prior_Mean_C',
        'Prior_Std_C',
        'Baseline_Source',
        'Z_Score',
        'Z_Flag',
        'Delta_T_C',
        'Thermal_Velocity_C_Min',
        'Delta_RH',
        'Door_Physics_Flag',
        'Instant_Q10_Life_Hrs',
        'Chain_Audit',
        'Block_Hash',
        'Hash_Payload'
    ];

    // The fifth argument is deliberately '' (no proprietary escape char).
    fputcsv($output, $csvHeaders, ',', '"', '');

    foreach ($rows as $row) {
        $csvRow = [
            $row['block_id'],
            $row['recorded_at'],
            $row['shipment_id'],
            $row['do_number'] ?? '',
            $row['po_number'] ?? '',
            $row['produce_type'],
            $row['cargo_value_rm'],
            $row['origin_hub'],
            $row['destination_hub'],
            $row['carrier_name'] . ' (' . $row['truck_plate'] . ')',
            $row['driver_name'],
            $row['device_id'],
            'Stage ' . $row['stage_order'] . ': ' . $row['stage_name'],
            $row['stage_order'],
            $row['lat'] . ', ' . $row['lng'],
            $row['temp_c'],
            $row['humidity_rh'],
            $row['door_status'],
            $row['alert_status'],
            $row['resolved_enhanced_alert'],
            $row['resolved_fefo_action'],
            $row['prior_mean_c'] ?? '',
            $row['prior_std_c'] ?? '',
            $row['baseline_source'] ?? '',
            $row['z_score'] ?? '',
            $row['z_flag'] ?? '',
            $row['delta_t_c'] ?? '',
            $row['thermal_velocity_c_min'] ?? '',
            $row['delta_rh'] ?? '',
            $row['door_physics_flag'] ?? '',
            $row['instant_q10_life_hrs'] ?? '',
            $row['chain_audit'],
            $row['block_hash'],
            $row['hash_payload']
        ];

        fputcsv($output, $csvRow, ',', '"', '');
    }

    fclose($output);

} catch (Throwable $exception) {
    error_log('[FarmToFork AI] CSV export failed: ' . $exception->getMessage());

    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
    }

    echo 'CSV export failed. Check the AwardSpace PHP error log for details.';
}
