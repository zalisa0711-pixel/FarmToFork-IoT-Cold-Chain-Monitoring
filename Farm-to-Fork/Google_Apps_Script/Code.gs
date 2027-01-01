/************************************************************
 * FARMTOfORK AI - COLD-CHAIN MONITORING SYSTEM
 * Google Apps Script - Live Analytics Version 4.0
 *
 * Spreadsheet : FarmToFork_Live_Data
 * Sheet       : Live_Logs
 * Columns     : A-Y (25 columns: A-S preserved + T-Y live AI)
 ************************************************************/

// ==========================================================
// 1. CONFIGURATION
// ==========================================================

const SHEET_NAME = 'Live_Logs';
const TIME_ZONE = 'Asia/Kuala_Lumpur';
const GENESIS_HASH = '0'.repeat(64);

const EXPECTED_HEADERS = [
  'Block_ID',               // A (1)
  'Timestamp',              // B (2)
  'Device_ID',              // C (3)
  'Carrier_ID',             // D (4)
  'Stage',                  // E (5)
  'Temp_C',                 // F (6)
  'Humidity_RH',            // G (7)
  'Door_Status',            // H (8)
  'Lat_Lng',                // I (9)
  'Alert_Status',           // J (10)
  'FEFO_Action',            // K (11)
  'Chain_Audit',            // L (12)
  'Block_Hash',             // M (13)
  'Reading_Mode',           // N (14)
  'Demo_Mode',              // O (15)
  'Sensor_Status',          // P (16)
  'Raw_Temp_C',             // Q (17)
  'Raw_Humidity_RH',        // R (18)
  'Upload_Trigger',         // S (19)
  'Z_Score',                // T (20)
  'Z_Flag',                 // U (21)
  'Thermal_Velocity_C_Min', // V (22)
  'Door_Physics_Flag',      // W (23)
  'Instant_Q10_Life_Hrs',   // X (24)
  'Baseline_Source'         // Y (25)
];

const VALID_STAGES = [
  'Farm Packhouse',
  'Reefer Transit',
  'Cold Hub Arrival',
  'Retail Display'
];

const STAGE_SEED_MEANS = {
  'Farm Packhouse': 2.44,
  'Reefer Transit': 2.64,
  'Cold Hub Arrival': 2.81,
  'Retail Display': 2.95
};

const VALID_ALERTS = [
  'OK',
  'EARLY_WARNING',
  'HACCP_BREACH',
  'TAMPER_ALERT',
  'SENSOR_ERROR'
];

const VALID_DEMO_MODES = [
  'NORMAL',
  'EARLY_WARNING',
  'HACCP_BREACH',
  'DOOR_TAMPER'
];

// Live predictive algorithm constants (identical to ingest.php)
const Z_STD_FLOOR_C = 0.25;
const Z_ANOMALY_THRESHOLD = 2.50;
const Z_MIN_ROLLING_SAMPLES = 5;
const DOOR_PHYSICS_DT_MIN = 0.35;
const DOOR_PHYSICS_DRH_MAX = -4.0;
const DOOR_PHYSICS_MAX_MIN = 60.0;
const Q10_FACTOR = 4.0;
const Q10_BASE_HOURS_AT_2C = 168.0;
const Q10_REF_TEMP_C = 2.0;


// ==========================================================
// 2. MAIN POST FUNCTION
// ==========================================================

function doPost(e) {
  const lock = LockService.getScriptLock();

  if (!lock.tryLock(15000)) {
    return jsonResponse_({
      status: 'ERROR',
      message: 'Server busy. Please retry.'
    });
  }

  try {
    const ss = SpreadsheetApp.getActiveSpreadsheet();
    if (!ss) {
      throw new Error('Unable to access spreadsheet.');
    }

    const sheet = ss.getSheetByName(SHEET_NAME);
    if (!sheet) {
      throw new Error('Missing sheet: ' + SHEET_NAME);
    }

    validateAndEnsureHeaders_(sheet);

    const rawBody =
      (e && e.postData && e.postData.contents)
        ? e.postData.contents
        : '';

    if (!rawBody) {
      throw new Error('Empty POST request.');
    }

    let data;
    try {
      data = JSON.parse(rawBody);
    } catch (parseError) {
      throw new Error('Invalid JSON payload.');
    }

    if (!data || typeof data !== 'object' || Array.isArray(data)) {
      throw new Error('Invalid JSON object.');
    }

    // ------------------------------------------------------
    // 3. EXTRACT INCOMING DATA
    // ------------------------------------------------------

    const timestamp = normalizeTimestamp_(data.Timestamp);
    const deviceId = String(data.Device_ID || 'M5STICK-S3-01').trim();
    const carrierId = String(data.Carrier_ID || 'Carrier A').trim();
    const stage = String(data.Stage || '').trim();
    const doorStatus = String(data.Door_Status || '').toUpperCase().trim();
    const latLng = String(data.Lat_Lng || '').trim();
    const readingMode = String(data.Reading_Mode || '').toUpperCase().trim();
    const demoMode = String(data.Demo_Mode || '').toUpperCase().trim();
    const sensorStatus = String(data.Sensor_Status || 'ERROR').toUpperCase().trim();
    const incomingAlert = String(data.Alert_Status || '').toUpperCase().trim();
    const uploadTrigger = String(data.Upload_Trigger || '').toUpperCase().trim();

    const evalTemp = parseNullableNumber_(data.Temp_C);
    const evalHum = parseNullableNumber_(data.Humidity_RH);
    const rawTemp = parseNullableNumber_(data.Raw_Temp_C);
    const rawHum = parseNullableNumber_(data.Raw_Humidity_RH);

    // Optional pre-computed live analytics relayed from AwardSpace ingest.php
    const incomingZScore = parseNullableNumber_(data.Z_Score);
    const incomingZFlag = String(data.Z_Flag || '').toUpperCase().trim();
    const incomingVelocity = parseNullableNumber_(data.Thermal_Velocity_C_Min);
    const incomingDoorPhysics = String(data.Door_Physics_Flag || '').toUpperCase().trim();
    const incomingQ10 = parseNullableNumber_(data.Instant_Q10_Life_Hrs);
    const incomingBaselineSrc = String(data.Baseline_Source || '').toUpperCase().trim();

    // ------------------------------------------------------
    // 4. BASIC VALIDATION
    // ------------------------------------------------------

    if (!deviceId || !carrierId || !latLng) {
      throw new Error('Missing device, carrier or location information.');
    }

    if (VALID_STAGES.indexOf(stage) === -1) {
      throw new Error('Invalid supply-chain stage.');
    }

    if (doorStatus !== 'OPEN' && doorStatus !== 'CLOSED') {
      throw new Error('Invalid door status.');
    }

    if (
      readingMode !== 'LIVE' &&
      readingMode !== 'DEMO' &&
      readingMode !== 'SIMULATOR'
    ) {
      throw new Error('Invalid Reading_Mode.');
    }

    if (VALID_DEMO_MODES.indexOf(demoMode) === -1) {
      throw new Error('Invalid Demo_Mode.');
    }

    if (sensorStatus !== 'OK' && sensorStatus !== 'ERROR') {
      throw new Error('Invalid Sensor_Status.');
    }

    if (
      uploadTrigger !== 'MANUAL' &&
      uploadTrigger !== 'AUTO' &&
      uploadTrigger !== 'SIMULATOR'
    ) {
      throw new Error('Invalid Upload_Trigger. Expected MANUAL, AUTO or SIMULATOR.');
    }

    if (VALID_ALERTS.indexOf(incomingAlert) === -1) {
      throw new Error('Invalid Alert_Status.');
    }

    if (evalTemp !== null && (evalTemp < -40 || evalTemp > 80)) {
      throw new Error('Temperature outside valid range.');
    }

    if (evalHum !== null && (evalHum < 0 || evalHum > 100)) {
      throw new Error('Humidity outside valid range.');
    }

    // ------------------------------------------------------
    // 5. DHT22 SENSOR VALIDATION
    // ------------------------------------------------------

    if (sensorStatus === 'OK') {
      if (rawTemp === null || rawHum === null) {
        throw new Error('Sensor marked OK but raw readings are missing.');
      }
      if (rawTemp < -40 || rawTemp > 80) {
        throw new Error('Invalid raw DHT22 temperature.');
      }
      if (rawHum < 0 || rawHum > 100) {
        throw new Error('Invalid raw DHT22 humidity.');
      }
    } else {
      if (rawTemp !== null || rawHum !== null) {
        throw new Error('Sensor marked ERROR but raw readings were supplied.');
      }
    }

    // ------------------------------------------------------
    // 6. MODE-SPECIFIC VALIDATION (Compatible with Live AI)
    // ------------------------------------------------------

    if (readingMode === 'LIVE') {
      if (
        sensorStatus !== 'OK' ||
        rawTemp === null ||
        rawHum === null ||
        evalTemp === null ||
        evalHum === null
      ) {
        throw new Error('LIVE upload rejected: valid DHT22 readings required.');
      }

      if (demoMode !== 'NORMAL') {
        throw new Error('LIVE record must use NORMAL demo mode.');
      }

      if (doorStatus !== 'CLOSED') {
        throw new Error('Unexpected door state in LIVE mode.');
      }

      if (Math.abs(evalTemp - rawTemp) > 0.011) {
        throw new Error('LIVE temperature does not match raw sensor reading.');
      }

      if (Math.abs(evalHum - rawHum) > 0.11) {
        throw new Error('LIVE humidity does not match raw sensor reading.');
      }
    }

    if (readingMode === 'DEMO') {
      if (demoMode === 'NORMAL') {
        throw new Error('DEMO cannot use NORMAL mode.');
      }

      if (demoMode === 'EARLY_WARNING') {
        if (
          evalTemp === null ||
          doorStatus !== 'CLOSED' ||
          (incomingAlert !== 'EARLY_WARNING' && !(incomingAlert === 'TAMPER_ALERT' && incomingDoorPhysics === 'PHYSICS_TAMPER'))
        ) {
          throw new Error('Invalid EARLY_WARNING demonstration.');
        }
      } else if (demoMode === 'HACCP_BREACH') {
        if (
          evalTemp === null ||
          evalTemp <= 5.0 ||
          doorStatus !== 'CLOSED' ||
         (incomingAlert !== 'HACCP_BREACH' && !(incomingAlert === 'TAMPER_ALERT' && incomingDoorPhysics === 'PHYSICS_TAMPER'))
        ) {
          throw new Error('Invalid HACCP_BREACH demonstration.');
        }
      } else if (demoMode === 'DOOR_TAMPER') {
        if (doorStatus !== 'OPEN' || incomingAlert !== 'TAMPER_ALERT') {
          throw new Error('Invalid DOOR_TAMPER demonstration.');
        }

        if (sensorStatus === 'OK') {
          if (
            evalTemp === null ||
            evalHum === null ||
            Math.abs(evalTemp - rawTemp) > 0.011 ||
            Math.abs(evalHum - rawHum) > 0.11
          ) {
            throw new Error('Door-tamper readings do not match DHT22.');
          }
        } else if (evalTemp !== null || evalHum !== null) {
          throw new Error('Invalid readings while sensor is offline.');
        }
      }
    }

    if (readingMode === 'SIMULATOR') {
      if (deviceId !== 'WEB-SIMULATOR') {
        throw new Error('SIMULATOR mode is reserved for WEB-SIMULATOR records.');
      }

      if (
        sensorStatus !== 'OK' ||
        rawTemp === null ||
        rawHum === null ||
        evalTemp === null ||
        evalHum === null
      ) {
        throw new Error('Simulator records require valid temperature and humidity values.');
      }

      if (uploadTrigger !== 'SIMULATOR') {
        throw new Error('Simulator records must use SIMULATOR upload trigger.');
      }
    }

    // ------------------------------------------------------
    // 7. ROUND SENSOR VALUES
    // ------------------------------------------------------

    const tempValue = roundNullable_(evalTemp, 2);
    const humValue = roundNullable_(evalHum, 1);
    const rawTempValue = roundNullable_(rawTemp, 2);
    const rawHumValue = roundNullable_(rawHum, 1);

    // ------------------------------------------------------
    // 8. LIVE REAL-TIME ANALYTICS (Use ingest.php OR Compute)
    // ------------------------------------------------------

    const analytics = resolveLiveAnalytics_(
      sheet,
      timestamp,
      stage,
      tempValue,
      humValue,
      doorStatus,
      {
        zScore: incomingZScore,
        zFlag: incomingZFlag,
        velocity: incomingVelocity,
        doorPhysics: incomingDoorPhysics,
        q10Hrs: incomingQ10,
        baselineSource: incomingBaselineSrc
      }
    );

    // Escalate Alert_Status if live Z-Score or Door Physics flagged risk
    let alertStatus = incomingAlert;
    if (readingMode === 'LIVE' || readingMode === 'SIMULATOR') {
      if (doorStatus === 'OPEN' || analytics.doorPhysicsFlag === 'PHYSICS_TAMPER') {
        alertStatus = 'TAMPER_ALERT';
      } else if (tempValue !== null && tempValue > 5.0) {
        alertStatus = 'HACCP_BREACH';
      } else if (
        (tempValue !== null && tempValue > 4.0) ||
        analytics.zFlag === 'ANOMALY'
      ) {
        alertStatus = 'EARLY_WARNING';
      } else {
        alertStatus = 'OK';
      }
    }

    // ------------------------------------------------------
    // 9. FEFO ACTION
    // ------------------------------------------------------

    let fefoAction = 'Grade-A Retail';

    if (analytics.doorPhysicsFlag === 'PHYSICS_TAMPER') {
      fefoAction = 'Audit Bypassed Door (Physics)';
    } else if (alertStatus === 'TAMPER_ALERT') {
      fefoAction = 'Tamper Investigation';
    } else if (alertStatus === 'HACCP_BREACH') {
      fefoAction = 'Hold / 3PL SLA Claim';
    } else if (alertStatus === 'EARLY_WARNING') {
      if (tempValue !== null && tempValue <= 4.0 && analytics.zFlag === 'ANOMALY') {
        fefoAction = 'Early Z Drift Check / Prep FEFO';
      } else {
        fefoAction = 'FEFO Local Route';
      }
    } else if (alertStatus === 'SENSOR_ERROR') {
      fefoAction = 'Sensor Inspection';
    }

    // ------------------------------------------------------
    // 10. BLOCK ID AND PREVIOUS HASH
    // ------------------------------------------------------

    const chainInfo = getNextBlockInfo_(sheet);
    const blockId = chainInfo.blockId;
    const prevHash = chainInfo.prevHash;

    // ------------------------------------------------------
    // 11. SHA-256 CHAIN VERSION 3 (Backward Compatible)
    // ------------------------------------------------------

    const chainPayload = JSON.stringify([
      'FARMTOfORK_CHAIN_V3',
      blockId,
      timestamp,
      deviceId,
      carrierId,
      stage,
      tempValue !== null ? tempValue : 'NULL',
      humValue !== null ? humValue : 'NULL',
      doorStatus,
      latLng,
      alertStatus,
      fefoAction,
      readingMode,
      demoMode,
      sensorStatus,
      rawTempValue !== null ? rawTempValue : 'NULL',
      rawHumValue !== null ? rawHumValue : 'NULL',
      uploadTrigger,
      prevHash
    ]);

    const blockHash = computeSha256Hex_(chainPayload);
    const chainAudit = chainInfo.isLegacyAnchor
      ? 'V3_LEGACY_ANCHOR'
      : 'V3_CHAINED';

    // ------------------------------------------------------
    // 12. APPEND RECORD TO GOOGLE SHEETS (A-Y)
    // ------------------------------------------------------

    sheet.appendRow([
      blockId,                                                              // A: Block_ID
      timestamp,                                                            // B: Timestamp
      deviceId,                                                             // C: Device_ID
      carrierId,                                                            // D: Carrier_ID
      stage,                                                                // E: Stage
      tempValue !== null ? tempValue : '',                                  // F: Temp_C
      humValue !== null ? humValue : '',                                    // G: Humidity_RH
      doorStatus,                                                           // H: Door_Status
      latLng,                                                               // I: Lat_Lng
      alertStatus,                                                          // J: Alert_Status
      fefoAction,                                                           // K: FEFO_Action
      chainAudit,                                                           // L: Chain_Audit
      blockHash,                                                            // M: Block_Hash
      readingMode,                                                          // N: Reading_Mode
      demoMode,                                                             // O: Demo_Mode
      sensorStatus,                                                         // P: Sensor_Status
      rawTempValue !== null ? rawTempValue : '',                            // Q: Raw_Temp_C
      rawHumValue !== null ? rawHumValue : '',                              // R: Raw_Humidity_RH
      uploadTrigger,                                                        // S: Upload_Trigger
      analytics.zScore !== null ? analytics.zScore : '',                    // T: Z_Score
      analytics.zFlag,                                                      // U: Z_Flag
      analytics.thermalVelocity !== null ? analytics.thermalVelocity : '',  // V: Thermal_Velocity_C_Min
      analytics.doorPhysicsFlag,                                            // W: Door_Physics_Flag
      analytics.q10LifeHrs !== null ? analytics.q10LifeHrs : '',            // X: Instant_Q10_Life_Hrs
      analytics.baselineSource                                              // Y: Baseline_Source
    ]);

    SpreadsheetApp.flush();

    return jsonResponse_({
      status: 'SUCCESS',
      block_id: blockId,
      reading_mode: readingMode,
      demo_mode: demoMode,
      sensor_status: sensorStatus,
      alert_status: alertStatus,
      upload_trigger: uploadTrigger,
      z_score: analytics.zScore,
      z_flag: analytics.zFlag,
      thermal_velocity_c_min: analytics.thermalVelocity,
      door_physics_flag: analytics.doorPhysicsFlag,
      instant_q10_life_hrs: analytics.q10LifeHrs,
      baseline_source: analytics.baselineSource,
      block_hash: blockHash.substring(0, 16),
      chain_version: 'V3',
      chain_audit: chainAudit
    });

  } catch (err) {
    console.error('FarmToFork API error: ' + err.toString());
    return jsonResponse_({
      status: 'ERROR',
      message: err.toString()
    });
  } finally {
    lock.releaseLock();
  }
}


// ==========================================================
// 13. LIVE ANALYTICS ENGINE (PASS-THROUGH OR SHEET FALLBACK)
// ==========================================================

function resolveLiveAnalytics_(sheet, timestampStr, stage, tempC, humRh, doorStatus, incoming) {
  if (tempC === null) {
    return {
      zScore: null,
      zFlag: 'NORMAL',
      thermalVelocity: null,
      doorPhysicsFlag: 'NORMAL',
      q10LifeHrs: null,
      baselineSource: 'SENSOR_ERR'
    };
  }

  // If ingest.php already computed live metrics, trust & pass them through.
  if (incoming.zScore !== null && incoming.q10Hrs !== null) {
    return {
      zScore: roundNullable_(incoming.zScore, 2),
      zFlag: incoming.zFlag || (incoming.zScore > Z_ANOMALY_THRESHOLD ? 'ANOMALY' : 'NORMAL'),
      thermalVelocity: roundNullable_(incoming.velocity, 4),
      doorPhysicsFlag: incoming.doorPhysics || 'NORMAL',
      q10LifeHrs: roundNullable_(incoming.q10Hrs, 1),
      baselineSource: incoming.baselineSource || 'MYSQL_LIVE'
    };
  }

  // Otherwise compute all 4 algorithms live directly from Live_Logs history
  const lastRow = sheet.getLastRow();
  const cleanColdTemps = [];
  let prevTemp = null;
  let prevHum = null;
  let prevMs = null;

  if (lastRow >= 2) {
    const startRow = Math.max(2, lastRow - 99);
    const numRows = lastRow - startRow + 1;
    // Columns B(2)..J(10): Timestamp, Device, Carrier, Stage, Temp, Hum, Door, LatLng, Alert
    const hist = sheet.getRange(startRow, 2, numRows, 9).getValues();

    for (let i = hist.length - 1; i >= 0; i--) {
      const rTs = hist[i][0];
      const rTemp = parseNullableNumber_(hist[i][4]);
      const rHum = parseNullableNumber_(hist[i][5]);
      const rDoor = String(hist[i][6] || '').toUpperCase().trim();
      const rAlert = String(hist[i][8] || '').toUpperCase().trim();

      if (prevTemp === null && rTemp !== null && rHum !== null) {
        prevTemp = rTemp;
        prevHum = rHum;
        prevMs = parseTimestampMs_(rTs);
      }

      if (
        cleanColdTemps.length < 20 &&
        rTemp !== null &&
        rTemp >= -5.0 &&
        rTemp <= 4.0 &&
        rDoor === 'CLOSED' &&
        rAlert === 'OK'
      ) {
        cleanColdTemps.push(rTemp);
      }
    }
  }

  // 1. Rolling Z-Score (with 0.25C noise floor + stage cold-start seed)
  let priorMean = STAGE_SEED_MEANS[stage] !== undefined ? STAGE_SEED_MEANS[stage] : 2.64;
  let priorStd = Z_STD_FLOOR_C;
  let baselineSource = 'STAGE_SEED';

  if (cleanColdTemps.length >= Z_MIN_ROLLING_SAMPLES) {
    const n = cleanColdTemps.length;
    let sum = 0;
    for (let k = 0; k < n; k++) sum += cleanColdTemps[k];
    const mean = sum / n;
    let sumSq = 0;
    for (let k = 0; k < n; k++) sumSq += Math.pow(cleanColdTemps[k] - mean, 2);
    const sampleStd = Math.sqrt(sumSq / (n - 1));
    priorMean = mean;
    priorStd = Math.max(sampleStd, Z_STD_FLOOR_C);
    baselineSource = 'ROLLING_LIVE';
  }

  const zScore = roundNullable_(Math.abs(tempC - priorMean) / priorStd, 2);
  const zFlag = (zScore !== null && zScore > Z_ANOMALY_THRESHOLD) ? 'ANOMALY' : 'NORMAL';

  // 2. Thermal Velocity & 3. Door Physics Check
  let thermalVelocity = null;
  let doorPhysicsFlag = 'NORMAL';
  const nowMs = parseTimestampMs_(timestampStr);

  if (prevTemp !== null && prevHum !== null && humRh !== null && prevMs !== null && nowMs !== null) {
    const deltaT = tempC - prevTemp;
    const deltaRh = humRh - prevHum;
    const deltaSec = (nowMs - prevMs) / 1000.0;
    const deltaMin = deltaSec / 60.0;

    if (deltaSec >= 3 && deltaMin <= 1440.0) {
      thermalVelocity = roundNullable_(deltaT / deltaMin, 4);
    }

    if (
      deltaSec >= 0 &&
      deltaMin <= DOOR_PHYSICS_MAX_MIN &&
      deltaT >= DOOR_PHYSICS_DT_MIN &&
      deltaRh <= DOOR_PHYSICS_DRH_MAX
    ) {
      doorPhysicsFlag = (doorStatus === 'CLOSED') ? 'PHYSICS_TAMPER' : 'CONFIRMED_OPEN';
    }
  }

  // 4. Arrhenius Q10 Remaining Shelf Life
  const q10Raw = Q10_BASE_HOURS_AT_2C / Math.pow(Q10_FACTOR, (tempC - Q10_REF_TEMP_C) / 10.0);
  const q10LifeHrs = roundNullable_(Math.max(0.1, Math.min(Q10_BASE_HOURS_AT_2C, q10Raw)), 1);

  return {
    zScore: zScore,
    zFlag: zFlag,
    thermalVelocity: thermalVelocity,
    doorPhysicsFlag: doorPhysicsFlag,
    q10LifeHrs: q10LifeHrs,
    baselineSource: baselineSource
  };
}

function parseTimestampMs_(val) {
  if (val instanceof Date && !isNaN(val.getTime())) {
    return val.getTime();
  }
  const s = String(val || '').trim();
  const m = s.match(/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/);
  if (!m) return null;
  return Date.UTC(
    Number(m[1]),
    Number(m[2]) - 1,
    Number(m[3]),
    Number(m[4]),
    Number(m[5]),
    Number(m[6])
  );
}


// ==========================================================
// 14. VALIDATE & AUTO-EXPAND GOOGLE SHEETS HEADERS (A-Y)
// ==========================================================

function validateAndEnsureHeaders_(sheet) {
  // Validate existing A-R headers strictly.
  const existingHeaders = EXPECTED_HEADERS.slice(0, 18);
  const actualHeaders = sheet
    .getRange(1, 1, 1, 18)
    .getDisplayValues()[0]
    .map(function(value) {
      return String(value).trim();
    });

  for (let i = 0; i < existingHeaders.length; i++) {
    if (actualHeaders[i] !== existingHeaders[i]) {
      throw new Error(
        'Header mismatch at column ' + (i + 1) +
        '. Expected: ' + existingHeaders[i] +
        ', Found: ' + actualHeaders[i]
      );
    }
  }

  // Auto-add or verify columns S (19) through Y (25).
  let added = false;
  for (let colIdx = 19; colIdx <= EXPECTED_HEADERS.length; colIdx++) {
    const expectedName = EXPECTED_HEADERS[colIdx - 1];
    const cell = sheet.getRange(1, colIdx);
    const current = String(cell.getDisplayValue()).trim();
    if (current === '') {
      cell.setValue(expectedName);
      added = true;
    } else if (current !== expectedName) {
      throw new Error(
        'Header mismatch at column ' + colIdx +
        '. Expected: ' + expectedName + ', Found: ' + current
      );
    }
  }
  if (added) {
    SpreadsheetApp.flush();
  }
}


// ==========================================================
// 15. GET NEXT BLOCK INFORMATION
// ==========================================================

function getNextBlockInfo_(sheet) {
  const lastRow = sheet.getLastRow();

  if (lastRow < 2) {
    return {
      blockId: 1,
      prevHash: GENESIS_HASH,
      isLegacyAnchor: false
    };
  }

  const rows = sheet
    .getRange(2, 1, lastRow - 1, 13)
    .getValues();

  for (let i = rows.length - 1; i >= 0; i--) {
    const existingBlockId = rows[i][0];

    if (existingBlockId !== '' && existingBlockId !== null) {
      const numericBlockId = Number(existingBlockId);

      if (!Number.isSafeInteger(numericBlockId) || numericBlockId < 1) {
        throw new Error('Invalid previous Block_ID.');
      }

      const previousHash = String(rows[i][12] || '')
        .trim()
        .toLowerCase();

      const isFullHash = /^[a-f0-9]{64}$/.test(previousHash);
      const isLegacyHash = /^[a-f0-9]{12}$/.test(previousHash);

      if (!isFullHash && !isLegacyHash) {
        throw new Error(
          'Previous Block_Hash is missing or invalid. ' +
          'Upload stopped to protect the hash chain.'
        );
      }

      return {
        blockId: numericBlockId + 1,
        prevHash: previousHash,
        isLegacyAnchor: isLegacyHash
      };
    }
  }

  return {
    blockId: 1,
    prevHash: GENESIS_HASH,
    isLegacyAnchor: false
  };
}


// ==========================================================
// 16. PARSE NULLABLE NUMBERS
// ==========================================================

function parseNullableNumber_(value) {
  if (value === null || value === undefined || value === '') {
    return null;
  }

  if (typeof value === 'string' && value.trim() === '') {
    return null;
  }

  const num = Number(value);
  return Number.isFinite(num) ? num : null;
}


// ==========================================================
// 17. ROUND NUMBERS
// ==========================================================

function roundNullable_(value, decimals) {
  if (value === null || !Number.isFinite(value)) {
    return null;
  }

  const multiplier = Math.pow(10, decimals);
  return Math.round((value + Number.EPSILON) * multiplier) / multiplier;
}


// ==========================================================
// 18. MALAYSIA TIMESTAMP HANDLING
// ==========================================================

function normalizeTimestamp_(value) {
  const fallback = Utilities.formatDate(
    new Date(),
    TIME_ZONE,
    'yyyy-MM-dd HH:mm:ss'
  );

  if (value === null || value === undefined || value === '') {
    return fallback;
  }

  const timestamp = String(value).trim();
  const match = timestamp.match(
    /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/
  );

  if (!match || timestamp.indexOf('1970-') === 0) {
    return fallback;
  }

  const year = Number(match[1]);
  const month = Number(match[2]);
  const day = Number(match[3]);
  const hour = Number(match[4]);
  const minute = Number(match[5]);
  const second = Number(match[6]);

  const date = new Date(
    Date.UTC(year, month - 1, day, hour, minute, second)
  );

  if (
    date.getUTCFullYear() !== year ||
    date.getUTCMonth() !== month - 1 ||
    date.getUTCDate() !== day ||
    hour > 23 ||
    minute > 59 ||
    second > 59
  ) {
    return fallback;
  }

  return timestamp;
}


// ==========================================================
// 19. SHA-256 HASH GENERATION
// ==========================================================

function computeSha256Hex_(input) {
  const digest = Utilities.computeDigest(
    Utilities.DigestAlgorithm.SHA_256,
    input,
    Utilities.Charset.UTF_8
  );

  return digest.map(function(byte) {
    const unsignedByte = byte < 0 ? byte + 256 : byte;
    return ('0' + unsignedByte.toString(16)).slice(-2);
  }).join('');
}


// ==========================================================
// 20. JSON RESPONSE
// ==========================================================

function jsonResponse_(obj) {
  return ContentService
    .createTextOutput(JSON.stringify(obj))
    .setMimeType(ContentService.MimeType.JSON);
}


// ==========================================================
// 21. WEB APP HEALTH CHECK
// ==========================================================

function doGet() {
  return jsonResponse_({
    status: 'ONLINE',
    system: 'FarmToFork AI',
    version: '4.0',
    spreadsheet: SHEET_NAME,
    timezone: TIME_ZONE,
    features: ['LIVE_Z_SCORE', 'THERMAL_VELOCITY', 'DOOR_PHYSICS', 'ARRHENIUS_Q10', 'SHA256_V3'],
    message: 'Cold-chain monitoring endpoint with live analytics is running.'
  });
}
