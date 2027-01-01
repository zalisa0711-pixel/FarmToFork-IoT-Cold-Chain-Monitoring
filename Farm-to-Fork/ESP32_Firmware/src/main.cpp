#include <M5Unified.h>
#include <WiFi.h>
#include <HTTPClient.h>
#include <WiFiClient.h>
#include <WiFiClientSecure.h>
#include <ArduinoJson.h>
#include <DHT.h>
#include <math.h>
#include <esp_system.h>

// =========================================================================
// ONLY EDIT THESE 3 LINES (keep the quotes " " around each one)
// =========================================================================
const char* WIFI_SSID     = "LISA S24U";
const char* WIFI_PASSWORD = "XXXXXXXXXXX";
const char* API_KEY       = "XXXXXXXXXXXX";

// =========================================================================
// COLD-BOX SINGLE-LOT MODE (Recommended for live Z-Score & Door Physics!)
// False = locks onto SHP-004 / STG-02 so every reading builds ONE clean
//         rolling baseline (hold BtnA=stage, hold BtnB=shipment anytime).
// True  = rotates/shuffles across all 4 stages & 6 shipments.
// =========================================================================
const bool AUTO_CYCLE_STAGES    = false;
const bool SHUFFLE_STAGES       = false;
const bool AUTO_CYCLE_SHIPMENTS = false;
const bool SHUFFLE_SHIPMENTS    = false;

const int  DEFAULT_STAGE_IDX    = 1; // 1 = STG-02 (Transit)
const int  DEFAULT_SHIPMENT_IDX = 3; // 3 = SHP-004 (DO-CH-2026-004)

// =========================================================================
// SERVER ADDRESSES (Already filled in — do not change)
// =========================================================================
const char* INGEST_URL  = "http://farmtofork.sportsontheweb.net/ingest.php";
const char* INGEST_HOST = "farmtofork.sportsontheweb.net";
const char* GOOGLE_SHEETS_FALLBACK_URL =
  "https://script.google.com/macros/s/AKfycbzmNCbPkGeA3iJCHYpDEP732erpUOF_xrnG_R0y8qHEbbWUKw9zxURKPTxcng1Xv2K_/exec";
const char* DEVICE_ID = "M5STICK-S3-01";

// =========================================================================
// TIMERS & CONNECTION RETRY SETTINGS
// 30000 ms = 30 sec (fast baseline & door-physics detection in cooler box)
// Change to 60000UL for 1-minute intervals during long trials.
// =========================================================================
const unsigned long SENSOR_INTERVAL_MS      = 2500UL;   // Read DHT22 every 2.5 sec
const unsigned long DISPLAY_INTERVAL_MS     = 1000UL;   // Tick countdown every 1 sec
const unsigned long AUTO_UPLOAD_INTERVAL_MS = 30000UL;  // Auto-send every 30 sec
const int           MYSQL_CONNECT_TIMEOUT   = 15000;    // Wait 15s (instead of default 5s)
const int           MYSQL_MAX_ATTEMPTS      = 2;        // Try twice before giving up

// =========================================================================
// DHT22 WIRING (Yellow -> GND | Orange -> G1 | Red -> 3.3V)
// =========================================================================
#define DHTPIN  1
#define DHTTYPE DHT22
DHT dht(DHTPIN, DHTTYPE);

// =========================================================================
// SUPPLY-CHAIN STAGES (Hold BtnA to switch stage manually)
// =========================================================================
struct StageInfo {
  const char* id;
  const char* shortLabel;
};

const int NUM_STAGES = 4;
const StageInfo STAGES[NUM_STAGES] = {
  {"STG-01", "Packhouse"},
  {"STG-02", "Transit"},
  {"STG-03", "Cold Hub"},
  {"STG-04", "Retail"}
};
int stageOrder[NUM_STAGES] = {0, 1, 2, 3};
int stageDeckPos           = 0;
int lastAutoSentStage      = -1;
int currentStageIdx        = DEFAULT_STAGE_IDX;

// =========================================================================
// SHIPMENTS (Hold BtnB to switch shipment manually)
// =========================================================================
const int NUM_SHIPMENTS = 6;
const char* SHIPMENTS[NUM_SHIPMENTS] = {
  "SHP-001", "SHP-002", "SHP-003", "SHP-004", "SHP-005", "SHP-006"
};
int shipmentOrder[NUM_SHIPMENTS] = {0, 1, 2, 3, 4, 5};
int shipmentDeckPos              = 0;
int lastAutoSentShipment         = -1;
int currentShipmentIdx           = DEFAULT_SHIPMENT_IDX;

// =========================================================================
// MODES (Short-click BtnB to switch; starts in real LIVE sensor mode)
// =========================================================================
enum DemoScenario {
  MODE_NORMAL        = 0,  // Real DHT22 sensor (LIVE)
  MODE_EARLY_WARNING = 1,  // Test 4.50 C warning (DEMO)
  MODE_HACCP_BREACH  = 2,  // Test 6.80 C breach (DEMO)
  MODE_DOOR_TAMPER   = 3   // Real DHT22 temp + test OPEN door (DEMO)
};
int currentDemoIdx = MODE_NORMAL;

// =========================================================================
// SENSOR, LIVE AI & SCREEN STATUS VARIABLES
// =========================================================================
float rawTempC      = NAN;   // ONLY real DHT22 temperature
float rawHumidityRH = NAN;   // ONLY real DHT22 humidity
bool  sensorValid   = false;

float currentTempC  = NAN;   // Value shown & sent (real or demo)
float currentHumRH  = NAN;

String readingMode   = "LIVE";
String demoModeName  = "NORMAL";
String sensorStatus  = "ERROR";
String doorStatus    = "CLOSED";
String alertStatus   = "SENSOR_ERROR";

// Live server-computed analytics echoed back from ingest.php
bool   hasLiveAi        = false;
float  liveZScore       = NAN;
String liveZFlag        = "NORMAL";
float  liveVelocity     = NAN;
String liveDoorPhysics  = "NORMAL";
float  liveQ10Hrs       = NAN;
String liveEnhancedAlrt = "";

String sqlStatusText = "SQL: READY";
bool   sqlOk         = true;
String gsStatusText  = "GS: WAITING";
bool   gsOk          = true;

unsigned long lastSensorReadMs  = 0;
unsigned long lastDisplayTickMs = 0;
unsigned long lastAutoUploadMs  = 0;
bool btnALongHandled = false;
bool btnBLongHandled = false;

// =========================================================================
// CARD-DECK SHUFFLE HELPER (Used only if AUTO_CYCLE_* & SHUFFLE_* = true)
// =========================================================================
void shuffleDeck(int* deck, int size, int avoidFirst) {
  for (int i = size - 1; i > 0; i--) {
    int j = (int)(esp_random() % (uint32_t)(i + 1));
    int tmp = deck[i];
    deck[i] = deck[j];
    deck[j] = tmp;
  }

  if (size > 1 && avoidFirst >= 0 && deck[0] == avoidFirst) {
    int swapIdx = 1 + (int)(esp_random() % (uint32_t)(size - 1));
    int tmp = deck[0];
    deck[0] = deck[swapIdx];
    deck[swapIdx] = tmp;
  }
}

int advanceDeckIndex(int* deck, int size, int& deckPos, int currentIdx, int& lastSentIdx, bool shouldShuffle) {
  lastSentIdx = currentIdx;
  if (!shouldShuffle) {
    return (currentIdx + 1) % size;
  }

  deckPos++;
  if (deckPos >= size) {
    shuffleDeck(deck, size, lastSentIdx);
    deckPos = 0;
  }
  if (deck[deckPos] == lastSentIdx) {
    deckPos++;
    if (deckPos >= size) {
      shuffleDeck(deck, size, lastSentIdx);
      deckPos = 0;
    }
  }
  return deck[deckPos];
}

// =========================================================================
// QUICK NETWORK DIAGNOSTIC (Prints IP, signal, and DNS lookup to Serial)
// =========================================================================
void printNetworkInfo() {
  IPAddress resolvedIp;
  bool dnsOk = WiFi.hostByName(INGEST_HOST, resolvedIp);
  Serial.printf("[NET] Local IP=%s | RSSI=%d dBm | DNS %s -> %s\n",
                WiFi.localIP().toString().c_str(),
                WiFi.RSSI(),
                INGEST_HOST,
                dnsOk ? resolvedIp.toString().c_str() : "FAILED");
}

// =========================================================================
// READ REAL DHT22 SENSOR (Never makes up random numbers)
// =========================================================================
void readGenuineDHT22() {
  float t = dht.readTemperature();
  float h = dht.readHumidity();

  if (!isnan(t) && !isnan(h) && t >= -40.0f && t <= 80.0f && h >= 0.0f && h <= 100.0f) {
    rawTempC      = t;
    rawHumidityRH = h;
    sensorValid   = true;
    sensorStatus  = "OK";
  } else {
    rawTempC      = NAN;
    rawHumidityRH = NAN;
    sensorValid   = false;
    sensorStatus  = "ERROR";
  }
}

// =========================================================================
// DECIDE LIVE vs DEMO VALUES & LOCAL ALERT PREVIEW
// =========================================================================
void evaluateSystemState() {
  switch (currentDemoIdx) {
    case MODE_NORMAL:
      readingMode  = "LIVE";
      demoModeName = "NORMAL";
      doorStatus   = "CLOSED";
      currentTempC = rawTempC;
      currentHumRH = rawHumidityRH;

      if (!sensorValid)          alertStatus = "SENSOR_ERROR";
      else if (currentTempC > 5) alertStatus = "HACCP_BREACH";
      else if (currentTempC > 4) alertStatus = "EARLY_WARNING";
      else                       alertStatus = "OK";
      break;

    case MODE_EARLY_WARNING:
      readingMode  = "DEMO";
      demoModeName = "EARLY_WARNING";
      doorStatus   = "CLOSED";
      currentTempC = 4.50f;
      currentHumRH = sensorValid ? rawHumidityRH : 84.0f;
      alertStatus  = "EARLY_WARNING";
      break;

    case MODE_HACCP_BREACH:
      readingMode  = "DEMO";
      demoModeName = "HACCP_BREACH";
      doorStatus   = "CLOSED";
      currentTempC = 6.80f;
      currentHumRH = sensorValid ? rawHumidityRH : 78.0f;
      alertStatus  = "HACCP_BREACH";
      break;

    case MODE_DOOR_TAMPER:
      readingMode  = "DEMO";
      demoModeName = "DOOR_TAMPER";
      doorStatus   = "OPEN";
      currentTempC = rawTempC;
      currentHumRH = rawHumidityRH;
      alertStatus  = "TAMPER_ALERT";
      break;
  }
}

// =========================================================================
// DRAW SCREEN (Sized cleanly for M5StickS3 135x240 IPS LCD)
// =========================================================================
void updateDisplay() {
  unsigned long elapsed = millis() - lastAutoUploadMs;
  unsigned long remSec = (elapsed >= AUTO_UPLOAD_INTERVAL_MS)
    ? 0UL
    : (AUTO_UPLOAD_INTERVAL_MS - elapsed) / 1000UL;
  unsigned int remMin = remSec / 60UL;
  unsigned int remS   = remSec % 60UL;

  const char* modeTag = "LOCK";
  if (AUTO_CYCLE_STAGES && AUTO_CYCLE_SHIPMENTS) {
    modeTag = (SHUFFLE_STAGES || SHUFFLE_SHIPMENTS) ? "SHF" : "CYC";
  } else if (AUTO_CYCLE_STAGES) {
    modeTag = SHUFFLE_STAGES ? "STG*" : "STG";
  } else if (AUTO_CYCLE_SHIPMENTS) {
    modeTag = SHUFFLE_SHIPMENTS ? "SHP*" : "SHP";
  }

  String shownAlert = (hasLiveAi && liveEnhancedAlrt.length() > 0 && readingMode == "LIVE" && sensorValid)
    ? liveEnhancedAlrt
    : alertStatus;

  M5.Display.startWrite();
  M5.Display.fillScreen(TFT_BLACK);
  M5.Display.setTextWrap(false);

  // Top mode banner (y: 0..21)
  uint16_t modeBg = (readingMode == "LIVE") ? TFT_DARKGREEN : TFT_ORANGE;
  uint16_t modeFg = (readingMode == "LIVE") ? TFT_WHITE : TFT_BLACK;
  M5.Display.fillRect(0, 0, M5.Display.width(), 22, modeBg);
  M5.Display.setTextColor(modeFg, modeBg);
  M5.Display.setTextSize(1);
  M5.Display.setCursor(4, 7);
  if (readingMode == "LIVE") {
    M5.Display.print("LIVE SENSOR | NORMAL");
  } else {
    M5.Display.printf("DEMO | %s", demoModeName.c_str());
  }

  // DHT22 health line (y: 26)
  M5.Display.setCursor(4, 26);
  if (sensorStatus == "OK") {
    M5.Display.setTextColor(TFT_GREEN, TFT_BLACK);
    M5.Display.print("DHT22 (G1): OK");
  } else {
    M5.Display.setTextColor(TFT_RED, TFT_BLACK);
    M5.Display.print("SENSOR ERROR (G1)");
  }

  // Temp & RH (size 2, y: 40 & 60)
  M5.Display.setCursor(4, 40);
  M5.Display.setTextSize(2);
  if (!isnan(currentTempC)) {
    uint16_t tc = (currentTempC > 5.0f) ? TFT_RED : ((currentTempC > 4.0f) ? TFT_ORANGE : TFT_CYAN);
    M5.Display.setTextColor(tc, TFT_BLACK);
    M5.Display.printf("%.2f C", currentTempC);
  } else {
    M5.Display.setTextColor(TFT_RED, TFT_BLACK);
    M5.Display.print("--.-- C");
  }

  M5.Display.setCursor(4, 60);
  if (!isnan(currentHumRH)) {
    M5.Display.setTextColor(TFT_SKYBLUE, TFT_BLACK);
    M5.Display.printf("%.1f %%RH", currentHumRH);
  } else {
    M5.Display.setTextColor(TFT_RED, TFT_BLACK);
    M5.Display.print("--.- %RH");
  }

  // Door, Shipment, Stage & Raw line (size 1)
  M5.Display.setTextSize(1);
  M5.Display.setCursor(4, 81);
  M5.Display.setTextColor(doorStatus == "OPEN" ? TFT_RED : TFT_GREEN, TFT_BLACK);
  M5.Display.printf("DOOR:%s | %s", doorStatus.c_str(), SHIPMENTS[currentShipmentIdx]);

  M5.Display.setCursor(4, 93);
  M5.Display.setTextColor(TFT_WHITE, TFT_BLACK);
  M5.Display.printf("%s: %s", STAGES[currentStageIdx].id, STAGES[currentStageIdx].shortLabel);

  M5.Display.setCursor(4, 105);
  M5.Display.setTextColor(TFT_LIGHTGREY, TFT_BLACK);
  if (readingMode == "DEMO") {
    if (sensorValid) {
      M5.Display.printf("RAW:%.1fC %.1f%%RH", rawTempC, rawHumidityRH);
    } else {
      M5.Display.print("RAW: SENSOR ERROR");
    }
  } else {
    M5.Display.printf("SLA:1.0-4.0C [%s]", modeTag);
  }

  // Alert banner (y: 118..137)
  uint16_t alertBg = (shownAlert == "OK") ? TFT_DARKGREEN
                   : ((shownAlert == "EARLY_WARNING") ? TFT_ORANGE : TFT_RED);
  M5.Display.fillRect(0, 118, M5.Display.width(), 20, alertBg);
  M5.Display.setTextColor(TFT_WHITE, alertBg);
  M5.Display.setCursor(4, 124);
  M5.Display.printf("ALERT: %s", shownAlert.c_str());

  // Live Server Analytics Lines (y: 143 & 156)
  M5.Display.setCursor(4, 143);
  if (hasLiveAi && !isnan(liveZScore)) {
    uint16_t zCol = (liveZFlag == "ANOMALY") ? TFT_ORANGE : TFT_GREEN;
    M5.Display.setTextColor(zCol, TFT_BLACK);
    if (!isnan(liveQ10Hrs)) {
      M5.Display.printf("Z:%.2f%s Q:%.1fh", liveZScore, (liveZFlag == "ANOMALY") ? "!" : " ", liveQ10Hrs);
    } else {
      M5.Display.printf("Z:%.2f (%s)", liveZScore, liveZFlag.c_str());
    }
  } else {
    M5.Display.setTextColor(TFT_LIGHTGREY, TFT_BLACK);
    M5.Display.print("Z:--.-- Q:--.-h");
  }

  M5.Display.setCursor(4, 156);
  if (hasLiveAi) {
    uint16_t pCol = (liveDoorPhysics == "PHYSICS_TAMPER") ? TFT_MAGENTA
                  : ((liveDoorPhysics == "CONFIRMED_OPEN") ? TFT_RED : TFT_SKYBLUE);
    M5.Display.setTextColor(pCol, TFT_BLACK);
    const char* pShort = (liveDoorPhysics == "PHYSICS_TAMPER") ? "TAMPER!"
                       : ((liveDoorPhysics == "CONFIRMED_OPEN") ? "OPEN" : "OK");
    if (!isnan(liveVelocity)) {
      M5.Display.printf("P:%s V:%+.2f/m", pShort, liveVelocity);
    } else {
      M5.Display.printf("P:%s V:--", pShort);
    }
  } else {
    M5.Display.setTextColor(TFT_LIGHTGREY, TFT_BLACK);
    M5.Display.print("P:-- V:--");
  }

  // Upload status lines (y: 172 & 185)
  M5.Display.setCursor(4, 172);
  M5.Display.setTextColor(sqlOk ? TFT_GREEN : TFT_RED, TFT_BLACK);
  M5.Display.print(sqlStatusText);

  M5.Display.setCursor(4, 185);
  M5.Display.setTextColor(gsOk ? TFT_GREEN : TFT_RED, TFT_BLACK);
  M5.Display.print(gsStatusText);

  // Countdown & button hints (y: 202 & 220)
  M5.Display.setCursor(4, 202);
  M5.Display.setTextColor(TFT_YELLOW, TFT_BLACK);
  M5.Display.printf("AUTO IN: %02u:%02u [%s]", remMin, remS, modeTag);

  M5.Display.setCursor(4, 220);
  M5.Display.setTextColor(TFT_LIGHTGREY, TFT_BLACK);
  M5.Display.print("A:Send/Stg B:Demo/Shp");

  M5.Display.endWrite();
}

// =========================================================================
// STEP 2 OF UPLOAD: SEND THE GOOGLE SHEET COPY STRAIGHT FROM M5STICKS3
// =========================================================================
bool relayPayloadToGoogleSheets(const char* gsUrl, const String& payloadJson, String& outSheetBlockId, int& outHttpCode) {
  WiFiClientSecure postClient;
  postClient.setInsecure();

  HTTPClient postHttp;
  const char* headerKeys[] = {"Location"};
  postHttp.collectHeaders(headerKeys, 1);
  // Handle Google's 302 redirect manually (POST -> GET) to avoid duplicate rows
  postHttp.setFollowRedirects(HTTPC_DISABLE_FOLLOW_REDIRECTS);
  postHttp.setConnectTimeout(15000);
  postHttp.setTimeout(15000);

  if (!postHttp.begin(postClient, gsUrl)) {
    outHttpCode = -1;
    return false;
  }

  postHttp.addHeader("Content-Type", "application/json");
  outHttpCode = postHttp.POST(payloadJson);
  String body = postHttp.getString();
  String redirectUrl = postHttp.header("Location");
  postHttp.end();

  if ((outHttpCode == 301 || outHttpCode == 302 || outHttpCode == 303) && redirectUrl.length() > 0) {
    WiFiClientSecure getClient;
    getClient.setInsecure();

    HTTPClient getHttp;
    getHttp.setConnectTimeout(15000);
    getHttp.setTimeout(15000);
    if (!getHttp.begin(getClient, redirectUrl)) {
      outHttpCode = -2;
      return false;
    }
    outHttpCode = getHttp.GET();
    body = getHttp.getString();
    getHttp.end();
  }

  Serial.printf("[GS HTTP %d] %s\n", outHttpCode, body.c_str());
  if (outHttpCode != 200) {
    return false;
  }

  JsonDocument gsDoc;
  if (deserializeJson(gsDoc, body) || gsDoc["status"] != "SUCCESS") {
    return false;
  }

  outSheetBlockId = String((int)(gsDoc["block_id"] | 0));
  return true;
}

// =========================================================================
// MAIN UPLOAD (called by BtnA "MANUAL" OR auto timer "AUTO")
// =========================================================================
void uploadTelemetry(const char* triggerType) {
  const char* stageToSend    = STAGES[currentStageIdx].id;
  const char* shipmentToSend = SHIPMENTS[currentShipmentIdx];

  if ((readingMode == "LIVE" || currentDemoIdx == MODE_DOOR_TAMPER) && !sensorValid) {
    sqlOk = false;
    gsOk  = false;
    sqlStatusText = "SQL: BLOCKED NO DHT";
    gsStatusText  = "GS: SKIPPED";
    Serial.printf("[%s BLOCKED] DHT22 error; staying on %s / %s.\n", triggerType, stageToSend, shipmentToSend);
    lastAutoUploadMs = millis();
    updateDisplay();
    return;
  }

  if (WiFi.status() != WL_CONNECTED) {
    sqlOk = false;
    gsOk  = false;
    sqlStatusText = "SQL: WIFI OFFLINE";
    gsStatusText  = "GS: WIFI OFFLINE";
    Serial.printf("[%s ERROR] Wi-Fi offline; reconnecting...\n", triggerType);
    WiFi.reconnect();
    lastAutoUploadMs = millis();
    updateDisplay();
    return;
  }

  printNetworkInfo();

  sqlOk = true;
  gsOk  = true;
  sqlStatusText = "SQL: UPLOADING...";
  gsStatusText  = "GS: WAITING...";
  updateDisplay();

  // Build JSON payload expected by ingest.php
  JsonDocument reqDoc;
  reqDoc["api_key"]        = API_KEY;
  reqDoc["shipment_id"]    = shipmentToSend;
  reqDoc["stage_id"]       = stageToSend;
  reqDoc["device_id"]      = DEVICE_ID;
  reqDoc["temp_c"]         = serialized(String(currentTempC, 2));
  reqDoc["humidity_rh"]    = serialized(String(currentHumRH, 1));
  reqDoc["door_status"]    = doorStatus;
  reqDoc["reading_mode"]   = readingMode;
  reqDoc["demo_mode"]      = demoModeName;
  reqDoc["sensor_status"]  = sensorStatus;
  reqDoc["upload_trigger"] = triggerType;

  if (sensorValid) {
    reqDoc["raw_temp_c"]      = serialized(String(rawTempC, 2));
    reqDoc["raw_humidity_rh"] = serialized(String(rawHumidityRH, 1));
  } else {
    reqDoc["raw_temp_c"]      = nullptr;
    reqDoc["raw_humidity_rh"] = nullptr;
  }

  String requestBody;
  serializeJson(reqDoc, requestBody);
  Serial.printf("[%s %s %s -> MYSQL] temp=%.2fC rh=%.1f%% mode=%s\n",
                triggerType, shipmentToSend, stageToSend,
                currentTempC, currentHumRH, readingMode.c_str());

  // 1) Send to AwardSpace MySQL (ingest.php) with 15s connect timeout + 1 retry
  int mysqlCode = -1;
  String mysqlResp = "";

  for (int attempt = 1; attempt <= MYSQL_MAX_ATTEMPTS; attempt++) {
    if (attempt > 1) {
      sqlStatusText = "SQL: RETRYING...";
      updateDisplay();
      Serial.println("[MYSQL] Connection failed; waiting 1.5s and retrying...");
      delay(1500);
    }

    WiFiClient mysqlClient;
    HTTPClient mysqlHttp;
    mysqlHttp.setConnectTimeout(MYSQL_CONNECT_TIMEOUT);
    mysqlHttp.setTimeout(15000);

    if (!mysqlHttp.begin(mysqlClient, INGEST_URL)) {
      mysqlCode = -1;
      continue;
    }

    mysqlHttp.addHeader("Content-Type", "application/json");
    mysqlCode = mysqlHttp.POST(requestBody);
    mysqlResp = mysqlHttp.getString();
    mysqlHttp.end();

    Serial.printf("[MYSQL ATTEMPT %d/%d -> HTTP %d] %s\n",
                  attempt, MYSQL_MAX_ATTEMPTS, mysqlCode, mysqlResp.c_str());

    if (mysqlCode > 0) {
      break;
    }
  }

  if (mysqlCode == 401) {
    sqlOk = false;
    gsOk  = false;
    sqlStatusText = "SQL: API KEY ERR 401";
    gsStatusText  = "GS: SKIPPED";
    lastAutoUploadMs = millis();
    updateDisplay();
    return;
  }

  if (mysqlCode != 200) {
    sqlOk = false;
    gsOk  = false;
    sqlStatusText = (mysqlCode == -1) ? "SQL: TIMEOUT (-1)" : ("SQL: HTTP ERR " + String(mysqlCode));
    gsStatusText  = "GS: SKIPPED";
    lastAutoUploadMs = millis();
    updateDisplay();
    return;
  }

  JsonDocument respDoc;
  DeserializationError err = deserializeJson(respDoc, mysqlResp);
  if (err || respDoc["status"] != "SUCCESS") {
    sqlOk = false;
    gsOk  = false;
    sqlStatusText = "SQL: BAD RESPONSE";
    gsStatusText  = "GS: SKIPPED";
    Serial.printf("[MYSQL JSON ERR] %s\n", err.c_str());
    lastAutoUploadMs = millis();
    updateDisplay();
    return;
  }

  // Extract live real-time analytics echoed back from ingest.php
  String mysqlBlock = String((int)(respDoc["block_id"] | 0));
  if (respDoc["records"][0].is<JsonObject>()) {
    JsonObject rec = respDoc["records"][0].as<JsonObject>();
    hasLiveAi        = true;
    liveZScore       = rec["z_score"].isNull() ? NAN : (float)rec["z_score"];
    liveZFlag        = String((const char*)(rec["z_flag"] | "NORMAL"));
    liveVelocity     = rec["thermal_velocity_c_min"].isNull() ? NAN : (float)rec["thermal_velocity_c_min"];
    liveDoorPhysics  = String((const char*)(rec["door_physics_flag"] | "NORMAL"));
    liveQ10Hrs       = rec["instant_q10_life_hrs"].isNull() ? NAN : (float)rec["instant_q10_life_hrs"];
    liveEnhancedAlrt = String((const char*)(rec["enhanced_alert_status"] | ""));

    Serial.printf("[LIVE AI] Z=%.2f (%s) | V=%.4f C/m | Phys=%s | Q10=%.1fh | Alert=%s\n",
                  isnan(liveZScore) ? -1.0f : liveZScore,
                  liveZFlag.c_str(),
                  isnan(liveVelocity) ? 0.0f : liveVelocity,
                  liveDoorPhysics.c_str(),
                  isnan(liveQ10Hrs) ? -1.0f : liveQ10Hrs,
                  liveEnhancedAlrt.c_str());
  }

  sqlOk = true;
  sqlStatusText = "SQL: #" + mysqlBlock + " OK";
  gsStatusText  = "GS: SENDING...";
  updateDisplay();

  // 2) Send the pre-built Google Sheet copy (now includes T-Y live AI fields!)
  if (!respDoc["google_sheets_payloads"][0]["payload"].is<JsonObject>()) {
    gsOk = false;
    gsStatusText = "GS: NO PAYLOAD";
  } else {
    const char* gsUrl = respDoc["google_sheets"]["webapp_url"] | GOOGLE_SHEETS_FALLBACK_URL;
    String gsPayload;
    serializeJson(respDoc["google_sheets_payloads"][0]["payload"], gsPayload);
    Serial.println("[GS SEND] " + gsPayload);

    String sheetBlock = "--";
    int gsCode = 0;
    bool ok = relayPayloadToGoogleSheets(gsUrl, gsPayload, sheetBlock, gsCode);

    if (ok) {
      gsOk = true;
      gsStatusText = "GS: #" + sheetBlock + " OK";
      Serial.printf("[DONE %s %s %s] MySQL #%s + GS #%s\n",
                    triggerType, shipmentToSend, stageToSend, mysqlBlock.c_str(), sheetBlock.c_str());
    } else {
      gsOk = false;
      gsStatusText = "GS: FAIL HTTP " + String(gsCode);
      Serial.println("[GS FAILED] HTTP code: " + String(gsCode));
    }
  }

  // Advance stage & shipment ONLY if auto-cycling is enabled
  if (String(triggerType) == "AUTO") {
    if (AUTO_CYCLE_STAGES) {
      currentStageIdx = advanceDeckIndex(stageOrder, NUM_STAGES, stageDeckPos,
                                         currentStageIdx, lastAutoSentStage, SHUFFLE_STAGES);
    }
    if (AUTO_CYCLE_SHIPMENTS) {
      currentShipmentIdx = advanceDeckIndex(shipmentOrder, NUM_SHIPMENTS, shipmentDeckPos,
                                            currentShipmentIdx, lastAutoSentShipment, SHUFFLE_SHIPMENTS);
    }
    if (AUTO_CYCLE_STAGES || AUTO_CYCLE_SHIPMENTS) {
      Serial.printf("[NEXT AUTO] %s / %s (%s)\n",
                    SHIPMENTS[currentShipmentIdx],
                    STAGES[currentStageIdx].id,
                    STAGES[currentStageIdx].shortLabel);
    }
  }

  lastAutoUploadMs = millis();
  updateDisplay();
}

// =========================================================================
// STARTUP & MAIN LOOP
// =========================================================================
void setup() {
  auto cfg = M5.config();
  M5.begin(cfg);
  Serial.begin(115200);

  M5.Display.setRotation(0);
  M5.Display.fillScreen(TFT_BLACK);
  M5.Display.setTextSize(1);
  M5.Display.setCursor(4, 20);
  M5.Display.println("FarmToFork AI");
  M5.Display.setCursor(4, 38);
  M5.Display.println("Starting sensor...");

  dht.begin();
  delay(2000);

  M5.Display.setCursor(4, 58);
  M5.Display.print("Connecting Wi-Fi");
  WiFi.mode(WIFI_STA);
  WiFi.setSleep(false);
  WiFi.setAutoReconnect(true);
  WiFi.begin(WIFI_SSID, WIFI_PASSWORD);

  int retries = 0;
  while (WiFi.status() != WL_CONNECTED && retries < 30) {
    delay(500);
    M5.Display.print(".");
    retries++;
  }

  if (AUTO_CYCLE_STAGES && SHUFFLE_STAGES) {
    shuffleDeck(stageOrder, NUM_STAGES, -1);
    stageDeckPos = 0;
    currentStageIdx = stageOrder[0];
  } else {
    currentStageIdx = DEFAULT_STAGE_IDX;
  }

  if (AUTO_CYCLE_SHIPMENTS && SHUFFLE_SHIPMENTS) {
    shuffleDeck(shipmentOrder, NUM_SHIPMENTS, -1);
    shipmentDeckPos = 0;
    currentShipmentIdx = shipmentOrder[0];
  } else {
    currentShipmentIdx = DEFAULT_SHIPMENT_IDX;
  }

  if (WiFi.status() == WL_CONNECTED) {
    printNetworkInfo();
    sqlOk = true;
    sqlStatusText = "SQL: WIFI READY";
    gsStatusText  = (AUTO_CYCLE_STAGES || AUTO_CYCLE_SHIPMENTS) ? "GS: READY (ROTATE)" : "GS: READY (LOCKED)";
  } else {
    sqlOk = false;
    gsOk  = false;
    sqlStatusText = "SQL: WIFI OFFLINE";
    gsStatusText  = "GS: WIFI OFFLINE";
  }

  readGenuineDHT22();
  evaluateSystemState();

  unsigned long now = millis();
  lastSensorReadMs  = now;
  lastDisplayTickMs = now;
  lastAutoUploadMs  = now;
  updateDisplay();
}

void loop() {
  M5.update();
  unsigned long now = millis();

  if (now - lastSensorReadMs >= SENSOR_INTERVAL_MS) {
    lastSensorReadMs = now;
    readGenuineDHT22();
    evaluateSystemState();
  }

  if (now - lastDisplayTickMs >= DISPLAY_INTERVAL_MS) {
    lastDisplayTickMs = now;
    updateDisplay();
  }

  if (now - lastAutoUploadMs >= AUTO_UPLOAD_INTERVAL_MS) {
    uploadTelemetry("AUTO");
  }

  if (M5.BtnA.pressedFor(700) && !btnALongHandled) {
    btnALongHandled = true;
    currentStageIdx = (currentStageIdx + 1) % NUM_STAGES;
    sqlStatusText = "STAGE: " + String(STAGES[currentStageIdx].id);
    updateDisplay();
  }

  if (M5.BtnA.wasReleased()) {
    if (!btnALongHandled) {
      uploadTelemetry("MANUAL");
    }
    btnALongHandled = false;
  }

  if (M5.BtnB.pressedFor(700) && !btnBLongHandled) {
    btnBLongHandled = true;
    currentShipmentIdx = (currentShipmentIdx + 1) % NUM_SHIPMENTS;
    sqlStatusText = "SHIP: " + String(SHIPMENTS[currentShipmentIdx]);
    updateDisplay();
  }

  if (M5.BtnB.wasReleased()) {
    if (!btnBLongHandled) {
      currentDemoIdx = (currentDemoIdx + 1) % 4;
      hasLiveAi = false;
      evaluateSystemState();
      updateDisplay();
    }
    btnBLongHandled = false;
  }

  delay(20);
}
