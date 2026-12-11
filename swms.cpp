/*
 * Smart Waste Management System (SWMS) - Phase 2 ESP32 CMS Telemetry Sketch
 * Supports BOTH Manual-Lid (1x HC-SR04) and Touchless-Lid (2x HC-SR04 + 2x Servos)
 * via ENABLE_TOUCHLESS_LID below, and posts JSON telemetry to readings.php.
 *
 * Target Hardware:
 *   - 38-Pin ESP32 DevKitC V4 / NodeMCU-32S (ESP-WROOM-32, Core esp32 3.3.x)
 *   - Library: LiquidCrystal_I2C 2.0.0
 *   - Arduino IDE Upload Settings: Board=ESP32 Dev Module, FlashMode=DIO, FlashFreq=40MHz
 *   - Hardware Safety: Leave Col 62 (CMD / GPIO11) empty even if misprinted 'GND';
 *     use Col 45a (Top) & Col 58j (Bot) for GND.
 */

#include <Arduino.h>
#include <WiFi.h>
#include <HTTPClient.h>
#include <Wire.h>
#include <LiquidCrystal_I2C.h>
#include <math.h>
#include <stdlib.h>
#include <string.h>

// ============================================================================
// Hardware Variant & Network Configuration (EDIT WIFI CREDENTIALS BEFORE UPLOAD)
// ============================================================================
#ifndef ENABLE_TOUCHLESS_LID
#define ENABLE_TOUCHLESS_LID false  // true = 2x HC-SR04 + Dual Servos | false = Manual Lid
#endif

const char* WIFI_SSID     = "YOUR_WIFI_SSID";
const char* WIFI_PASSWORD = "YOUR_WIFI_PASSWORD";

// Match your XAMPP server's LAN IPv4 address & folder name:
const char* READINGS_URL  = "http://192.168.254.101/smart_waste/readings.php";
const char* API_TOKEN     = "LOCAL_SMART_WASTE_DEV_TOKEN";

// Change to "BIN_02" for the second waste bin
const char* BIN_CODE      = "BIN_01";

const unsigned long WIFI_RETRY_MS   = 5000UL;
const unsigned long HTTP_POST_MS    = 5000UL;
const uint16_t      HTTP_TIMEOUT_MS = 2500U;

// ============================================================================
// LCD Display Size Selection (2004 = 20x4 default, 1602 = 16x2, 1604 = 16x4)
// ============================================================================
#ifndef SWMS_LCD_MODE
#define SWMS_LCD_MODE 2004
#endif

#if SWMS_LCD_MODE == 1602
const uint8_t LCD_COLS = 16;
const uint8_t LCD_ROWS = 2;
#elif SWMS_LCD_MODE == 2004
const uint8_t LCD_COLS = 20;
const uint8_t LCD_ROWS = 4;
#elif SWMS_LCD_MODE == 1604
const uint8_t LCD_COLS = 16;
const uint8_t LCD_ROWS = 4;
#else
#error "Unsupported SWMS_LCD_MODE. Use 1602, 2004, or 1604."
#endif

// ============================================================================
// Pin Definitions (100%-Grouped Strapping-Safe 38-Pin ESP32 Layout)
// ============================================================================
const uint8_t PIN_I2C_SDA     = 21;  // IO21 - I2C LCD SDA
const uint8_t PIN_I2C_SCL     = 22;  // IO22 - I2C LCD SCL
const uint8_t PIN_TRIG        = 18;  // IO18 - HC-SR04 #1 Fill TRIG
const uint8_t PIN_ECHO        = 19;  // IO19 - HC-SR04 #1 Fill ECHO (via R4/R5 divider)
const uint8_t PIN_HX711_DT    = 33;  // IO33 - HX711 DT (3.3V via Col 43 hub)
const uint8_t PIN_HX711_SCK   = 25;  // IO25 - HX711 PD_SCK
const uint8_t PIN_RGB_R       = 4;   // IO4  - KY-016 R
const uint8_t PIN_RGB_G       = 16;  // IO16 - KY-016 G
const uint8_t PIN_RGB_B       = 17;  // IO17 - KY-016 B
const uint8_t PIN_BUZZER      = 23;  // IO23 - Piezo Buzzer
const uint8_t PIN_IR_SENSOR   = 34;  // IO34 - FC-51 IR OUT (3.3V Active-LOW)
const uint8_t PIN_ONBOARD_LED = 2;   // IO2  - Onboard Blue LED heartbeat

#if ENABLE_TOUCHLESS_LID
const uint8_t PIN_LID_TRIG    = 32;  // IO32 - HC-SR04 #2 Presence TRIG
const uint8_t PIN_LID_ECHO    = 35;  // IO35 - HC-SR04 #2 Presence ECHO (via R6/R7 divider)
const uint8_t PIN_SERVO_LEFT  = 26;  // IO26 - Left Lid Servo PWM (LEDC Ch 12)
const uint8_t PIN_SERVO_RIGHT = 27;  // IO27 - Right Mirrored Lid Servo PWM (LEDC Ch 13)
#endif

// ============================================================================
// Prototype Settings & Constants
// ============================================================================
const uint8_t LCD_FALLBACK_ADDR = 0x27;

const float DEFAULT_EMPTY_DISTANCE_CM = 21.0f;
const float DEFAULT_FULL_DISTANCE_CM  = 3.5f;

const int THRESHOLD_NEARLY_FULL = 70;
const int THRESHOLD_FULL        = 90;

const bool    RGB_COMMON_ANODE = false;
const uint8_t YELLOW_MIX_R     = 255;
const uint8_t YELLOW_MIX_G     = 120;

const float         DEFAULT_HX711_SCALE      = 107.0f;
const float         DEFAULT_MAX_WEIGHT_GRAMS = 10000.0f;
const float         HX711_DEADBAND_G         = 5.0f;
const float         MAX_LOAD_CELL_GRAMS      = 20000.0f;
const unsigned long HX711_TIMEOUT_MS         = 2500UL;
const unsigned long HX711_RECONNECT_MS       = 2000UL;
const uint8_t       HX711_RING_SIZE          = 5;

const bool     BUZZER_IS_PASSIVE = false;
const bool     BUZZER_ACTIVE_LOW = false;
const uint16_t BUZZER_TONE_HZ    = 2000;

const unsigned long SAMPLE_INTERVAL_MS      = 500UL;
const unsigned long TELEMETRY_INTERVAL_MS   = 1000UL;
const unsigned long ERROR_BLINK_MS          = 500UL;
const unsigned long HEARTBEAT_BLINK_MS      = 500UL;
const unsigned long PULSE_TIMEOUT_US        = 30000UL;
const uint8_t       SAMPLE_COUNT            = 5;
const unsigned long SAMPLE_SPACING_MS       = 30UL;
const uint8_t       MAX_CONSEC_ERRORS       = 3;
const unsigned long ULTRASONIC_CROSSTALK_MS = 35UL;

const bool          IR_ACTIVE_LOW        = true;
const unsigned long IR_DEBOUNCE_MS       = 60UL;
const unsigned long IR_REARM_COOLDOWN_MS = 600UL;
const unsigned long IR_BANNER_MS         = 2000UL;

#if ENABLE_TOUCHLESS_LID
const float         LID_TRIGGER_CM           = 30.0f;
const unsigned long LID_PRESENCE_INTERVAL_MS = 120UL;
const uint8_t       LID_PRESENCE_HITS_REQ    = 2;
const unsigned long LID_HOLD_OPEN_MS         = 4000UL;
const unsigned long LID_CLOSE_SETTLE_MS      = 500UL;
const bool          LOCK_LID_WHEN_FULL       = true;

const uint8_t       SERVO_LEDC_CH_L          = 12;
const uint8_t       SERVO_LEDC_CH_R          = 13;
const uint32_t      SERVO_PWM_HZ             = 50UL;
const uint8_t       SERVO_PWM_BITS           = 14;
const uint16_t      SERVO_MIN_US             = 500U;
const uint16_t      SERVO_MAX_US             = 2400U;
const uint8_t       SERVO_CLOSED_DEG         = 0;
const uint8_t       SERVO_OPEN_DEG           = 90;
const bool          SERVO_RIGHT_MIRRORED     = true;
const uint8_t       SERVO_STEP_DEG           = 2;
const unsigned long SERVO_STEP_INTERVAL_MS   = 18UL;
const unsigned long SERVO_RELAX_DELAY_MS     = 350UL;
#endif

// ============================================================================
// State & Globals
// ============================================================================
enum BinStatus {
  STATUS_AVAILABLE = 0,
  STATUS_NEARLY_FULL,
  STATUS_FULL,
  STATUS_ERROR
};

LiquidCrystal_I2C lcdStorage(LCD_FALLBACK_ADDR, LCD_COLS, LCD_ROWS);
LiquidCrystal_I2C* lcd = nullptr;
uint8_t lcdAddress = 0;

float emptyDistCm = DEFAULT_EMPTY_DISTANCE_CM;
float fullDistCm  = DEFAULT_FULL_DISTANCE_CM;

float         lastValidDistCm      = -1.0f;
int           lastFillPct          = 0;
int           lastWeightPct        = 0;
int           lastEffectivePct     = 0;
bool          statusDrivenByWeight = false;
bool          hasValidReading      = false;
uint8_t       consecutiveErrors    = 0;
BinStatus     currentStatus        = STATUS_ERROR;
BinStatus     prevStatus           = STATUS_AVAILABLE;
bool          buzzerMuted          = false;
bool          buzzerToneActive     = false;

portMUX_TYPE  hx711Mux          = portMUX_INITIALIZER_UNLOCKED;
float         hx711Scale        = DEFAULT_HX711_SCALE;
float         maxWeightGrams    = DEFAULT_MAX_WEIGHT_GRAMS;
int32_t       hx711TareOffset   = 0;
bool          hx711Connected    = false;
bool          hx711HasTared     = false;
int32_t       hx711Ring[HX711_RING_SIZE] = { 0 };
uint8_t       hx711RingCount    = 0;
uint8_t       hx711RingIdx      = 0;
float         lastWeightGrams   = 0.0f;
unsigned long lastHx711SampleMs = 0;
unsigned long lastHx711ProbeMs  = 0;

unsigned long lastSampleMs         = 0;
unsigned long lastTelemetryMs      = 0;
unsigned long lastWifiRetryMs      = 0;
unsigned long lastHttpPostMs       = 0;
unsigned long lastErrBlinkMs       = 0;
bool          errBlinkState        = false;
unsigned long lastHeartbeatMs      = 0;
bool          heartbeatState       = false;
unsigned long lastUltrasonicPingMs = 0;
bool          hasPingedUltrasonic  = false;

bool          irLastRaw          = false;
bool          irDebouncedActive  = false;
unsigned long irLastChangeMs     = 0;
unsigned long irLastDepositMs    = 0;
bool          irHasDepositedOnce = false;
bool          irBannerActive     = false;
unsigned long irBannerStartMs    = 0;
uint32_t      wasteDepositCount  = 0;
bool          irDepositPending   = false;  // Latched until server acknowledges POST

#if ENABLE_TOUCHLESS_LID
uint8_t       lidCurrentDeg        = SERVO_CLOSED_DEG;
uint8_t       lidTargetDeg         = SERVO_CLOSED_DEG;
unsigned long lidLastStepMs        = 0;
unsigned long lidTargetReachedMs   = 0;
unsigned long lidClosedAtMs        = 0;
unsigned long lidHoldUntilMs       = 0;
bool          lidServosRelaxed     = true;
bool          lidManualOverride    = false;
unsigned long lastPresenceSampleMs = 0;
float         lastPresenceDistCm   = -1.0f;
bool          hasPresenceReading   = false;
uint8_t       presenceHitCount     = 0;
#endif

char cachedLcdLines[4][21] = { "", "", "", "" };

struct BuzzerState {
  BinStatus     patternStatus;
  uint8_t       step;
  unsigned long stepStartMs;
  unsigned long lastRepeatMs;
  bool          outputOn;
};

BuzzerState bzState = { STATUS_AVAILABLE, 0, 0, 0, false };

bool isUltrasonicError();
int  computeWeightPercent(float grams);
void refreshBinStatus();
void updateLcdStatus();

// ============================================================================
// RGB LED & Buzzer Helpers
// ============================================================================
void setRgbChannel(uint8_t pin, uint8_t level) {
  uint8_t outVal = RGB_COMMON_ANODE ? (uint8_t)(255 - level) : level;
  analogWrite(pin, outVal);
}

void setRgbColor(uint8_t r, uint8_t g, uint8_t b) {
  setRgbChannel(PIN_RGB_R, r);
  setRgbChannel(PIN_RGB_G, g);
  setRgbChannel(PIN_RGB_B, b);
}

bool isAnyLedOn() {
  switch (currentStatus) {
    case STATUS_AVAILABLE:
    case STATUS_NEARLY_FULL:
    case STATUS_FULL:
      return true;
    case STATUS_ERROR:
    default:
      return errBlinkState;
  }
}

void setBuzzerOutput(bool on) {
  if (bzState.outputOn == on) {
    return;
  }
  bzState.outputOn = on;

  if (BUZZER_IS_PASSIVE) {
    if (on) {
      tone(PIN_BUZZER, BUZZER_TONE_HZ);
      buzzerToneActive = true;
    } else {
      if (buzzerToneActive) {
        noTone(PIN_BUZZER);
        buzzerToneActive = false;
        delay(20);
      }
      pinMode(PIN_BUZZER, OUTPUT);
      digitalWrite(PIN_BUZZER, BUZZER_ACTIVE_LOW ? HIGH : LOW);
    }
  } else {
    if (buzzerToneActive) {
      noTone(PIN_BUZZER);
      buzzerToneActive = false;
      delay(20);
      pinMode(PIN_BUZZER, OUTPUT);
    }
    digitalWrite(PIN_BUZZER, (on ^ BUZZER_ACTIVE_LOW) ? HIGH : LOW);
  }
}

void forceBuzzerOff() {
  bzState.outputOn = true;
  setBuzzerOutput(false);
}

const char* statusToString(BinStatus status) {
  switch (status) {
    case STATUS_AVAILABLE:   return "AVAILABLE";
    case STATUS_NEARLY_FULL: return "NEARLY FULL";
    case STATUS_FULL:        return "FULL";
    case STATUS_ERROR:       return "SENSOR_ERROR";
    default:                 return "UNKNOWN";
  }
}

const char* dbBinStatusString(BinStatus status) {
  switch (status) {
    case STATUS_AVAILABLE:   return "normal";
    case STATUS_NEARLY_FULL: return "near_full";
    case STATUS_FULL:        return "full";
    case STATUS_ERROR:
    default:                 return "error";
  }
}

void applyStatusLeds(BinStatus status, bool errorPhaseOn) {
  switch (status) {
    case STATUS_AVAILABLE:
      setRgbColor(0, 255, 0);
      break;
    case STATUS_NEARLY_FULL:
      setRgbColor(YELLOW_MIX_R, YELLOW_MIX_G, 0);
      break;
    case STATUS_FULL:
      setRgbColor(255, 0, 0);
      break;
    case STATUS_ERROR:
    default:
      setRgbColor(0, 0, errorPhaseOn ? 255 : 0);
      break;
  }
}

// ============================================================================
// Native Zero-Dependency HX711 Driver (Channel A, Gain 128)
// ============================================================================
void hx711Begin() {
  pinMode(PIN_HX711_SCK, OUTPUT);
  digitalWrite(PIN_HX711_SCK, LOW);
  pinMode(PIN_HX711_DT, INPUT);
}

bool hx711IsReady() {
  return digitalRead(PIN_HX711_DT) == LOW;
}

bool hx711ReadRaw(int32_t& outRaw, unsigned long timeoutMs) {
  unsigned long startMs = millis();
  while (!hx711IsReady()) {
    if (millis() - startMs >= timeoutMs) {
      return false;
    }
    yield();
  }

  uint32_t raw = 0;
  for (uint8_t bit = 0; bit < 24; ++bit) {
    portENTER_CRITICAL(&hx711Mux);
    digitalWrite(PIN_HX711_SCK, HIGH);
    delayMicroseconds(1);
    uint8_t b = (uint8_t)digitalRead(PIN_HX711_DT);
    digitalWrite(PIN_HX711_SCK, LOW);
    portEXIT_CRITICAL(&hx711Mux);
    delayMicroseconds(1);
    raw = (raw << 1) | (b & 0x01U);
  }

  portENTER_CRITICAL(&hx711Mux);
  digitalWrite(PIN_HX711_SCK, HIGH);
  delayMicroseconds(1);
  digitalWrite(PIN_HX711_SCK, LOW);
  portEXIT_CRITICAL(&hx711Mux);
  delayMicroseconds(1);

  if (raw & 0x00800000UL) {
    raw |= 0xFF000000UL;
  }
  int32_t signedVal = (int32_t)raw;

  if (signedVal == 0 || signedVal == -1 ||
      signedVal == 0x7FFFFFL || signedVal == (int32_t)0xFF800000L) {
    return false;
  }

  outRaw = signedVal;
  return true;
}

bool hx711ReadAverage(int32_t& outAvg, uint8_t count, unsigned long perSampleTimeoutMs) {
  if (count == 0) {
    return false;
  }
  int64_t sum = 0;
  for (uint8_t i = 0; i < count; ++i) {
    int32_t sample = 0;
    if (!hx711ReadRaw(sample, perSampleTimeoutMs)) {
      return false;
    }
    sum += sample;
  }
  outAvg = (int32_t)(sum / count);
  return true;
}

void hx711ResetRing(int32_t initialVal) {
  hx711Ring[0]   = initialVal;
  hx711RingCount = 1;
  hx711RingIdx   = 1 % HX711_RING_SIZE;
}

int32_t hx711PushAndFilter(int32_t rawSample) {
  hx711Ring[hx711RingIdx] = rawSample;
  hx711RingIdx = (uint8_t)((hx711RingIdx + 1) % HX711_RING_SIZE);
  if (hx711RingCount < HX711_RING_SIZE) {
    ++hx711RingCount;
  }

  int32_t sorted[HX711_RING_SIZE];
  for (uint8_t i = 0; i < hx711RingCount; ++i) {
    sorted[i] = hx711Ring[i];
  }
  for (uint8_t i = 1; i < hx711RingCount; ++i) {
    int32_t key = sorted[i];
    int8_t j = (int8_t)i - 1;
    while (j >= 0 && sorted[j] > key) {
      sorted[j + 1] = sorted[j];
      --j;
    }
    sorted[j + 1] = key;
  }
  return sorted[hx711RingCount / 2];
}

float computeWeightGrams(int32_t filteredRaw) {
  if (fabsf(hx711Scale) < 0.01f) {
    return 0.0f;
  }
  float grams = (float)(filteredRaw - hx711TareOffset) / hx711Scale;
  if (fabsf(grams) < HX711_DEADBAND_G || grams < 0.0f) {
    grams = 0.0f;
  }
  return grams;
}

bool updateHx711(unsigned long now) {
  if (hx711Connected) {
    if (hx711IsReady()) {
      int32_t sample = 0;
      if (hx711ReadRaw(sample, 10UL)) {
        lastHx711SampleMs = now;
        int32_t filtered = hx711PushAndFilter(sample);
        lastWeightGrams = computeWeightGrams(filtered);
        return true;
      }
    }
    if (now - lastHx711SampleMs >= HX711_TIMEOUT_MS) {
      hx711Connected = false;
      lastHx711ProbeMs = now;
      Serial.println(F("[HX711] Signal timeout (disconnected)."));
      return true;
    }
  } else if (now - lastHx711ProbeMs >= HX711_RECONNECT_MS) {
    lastHx711ProbeMs = now;
    if (hx711IsReady()) {
      int32_t sample = 0;
      if (hx711ReadRaw(sample, 10UL)) {
        hx711Connected = true;
        lastHx711SampleMs = now;
        if (!hx711HasTared) {
          hx711TareOffset = sample;
          hx711HasTared = true;
        }
        hx711ResetRing(sample);
        lastWeightGrams = computeWeightGrams(sample);
        Serial.print(F("[HX711] Online! Offset="));
        Serial.println(hx711TareOffset);
        return true;
      }
    }
  }
  return false;
}

void tareHx711() {
  int32_t avg = 0;
  Serial.println(F("[CAL] Taring HX711 scale..."));
  if (!hx711ReadAverage(avg, 10, 250UL)) {
    Serial.println(F("[CAL] Tare failed: HX711 not responding."));
    return;
  }
  hx711Connected = true;
  hx711HasTared = true;
  hx711TareOffset = avg;
  hx711ResetRing(avg);
  lastHx711SampleMs = millis();
  lastWeightGrams = 0.0f;
  refreshBinStatus();
  applyStatusLeds(currentStatus, errBlinkState);
  Serial.print(F("[CAL] Tare complete! Offset="));
  Serial.println(hx711TareOffset);
}

void calibrateHx711Scale(float knownGrams) {
  if (knownGrams < 10.0f) {
    Serial.println(F("[CAL] Usage: c<grams> (e.g. c1000 for 1 kg)."));
    return;
  }
  if (!hx711HasTared) {
    Serial.println(F("[CAL] Tare empty scale first with 'z'."));
    return;
  }
  int32_t avg = 0;
  if (!hx711ReadAverage(avg, 10, 250UL)) {
    Serial.println(F("[CAL] Calibration failed: HX711 not responding."));
    return;
  }
  int32_t delta = avg - hx711TareOffset;
  if (labs((long)delta) < 100L) {
    Serial.println(F("[CAL] Rejected: raw delta too small."));
    return;
  }
  hx711Scale = (float)delta / knownGrams;
  hx711Connected = true;
  hx711ResetRing(avg);
  lastHx711SampleMs = millis();
  lastWeightGrams = computeWeightGrams(avg);
  refreshBinStatus();
  applyStatusLeds(currentStatus, errBlinkState);
  Serial.print(F("[CAL] New scale = "));
  Serial.print(hx711Scale, 2);
  Serial.println(F(" counts/g"));
}

// ============================================================================
// I2C Scan & Multi-LCD Management
// ============================================================================
void lcdSetCursorSafe(uint8_t col, uint8_t row) {
  if (lcd == nullptr) {
    return;
  }
  uint8_t c = (col < LCD_COLS) ? col : (uint8_t)(LCD_COLS - 1);
  uint8_t r = (row < LCD_ROWS) ? row : (uint8_t)(LCD_ROWS - 1);

#if SWMS_LCD_MODE == 1604
  static const uint8_t kRowOffsets16x4[4] = { 0x00, 0x40, 0x10, 0x50 };
  lcd->setCursor((uint8_t)(kRowOffsets16x4[r] + c), 0);
#else
  lcd->setCursor(c, r);
#endif
}

void invalidateLcdCache() {
  for (uint8_t r = 0; r < 4; ++r) {
    cachedLcdLines[r][0] = '\0';
  }
}

void writeLcdRow(uint8_t row, const char* text) {
  if (lcd == nullptr || row >= LCD_ROWS) {
    return;
  }

  char padded[21];
  size_t len = (text != nullptr) ? strlen(text) : 0;
  for (uint8_t i = 0; i < LCD_COLS; ++i) {
    padded[i] = (i < len && text[i] != '\0') ? text[i] : ' ';
  }
  padded[LCD_COLS] = '\0';

  if (strncmp(cachedLcdLines[row], padded, LCD_COLS) != 0) {
    lcdSetCursorSafe(0, row);
    lcd->print(padded);
    memcpy(cachedLcdLines[row], padded, (size_t)LCD_COLS + 1);
  }
}

void buildLcdSummary(char* outBuf, size_t outLen) {
  char statusPart[24];
  switch (currentStatus) {
    case STATUS_AVAILABLE:
      snprintf(statusPart, sizeof(statusPart), "AVAILABLE");
      break;
    case STATUS_NEARLY_FULL:
      snprintf(statusPart, sizeof(statusPart), statusDrivenByWeight ? "HEAVY LOAD" : "NEARLY FULL");
      break;
    case STATUS_FULL:
      snprintf(statusPart, sizeof(statusPart), statusDrivenByWeight ? "HEAVY! EMPTY" : "FULL! EMPTY");
      break;
    case STATUS_ERROR:
    default:
      snprintf(statusPart, sizeof(statusPart), "SENSOR ERR");
      break;
  }

  if (hx711Connected) {
    snprintf(
      outBuf, outLen,
      "%s | %d%% | %.2fkg | %s",
      BIN_CODE,
      constrain(lastEffectivePct, 0, 100),
      (double)(lastWeightGrams / 1000.0f),
      statusPart
    );
  } else {
    snprintf(
      outBuf, outLen,
      "%s | %d%% | %s",
      BIN_CODE,
      constrain(lastEffectivePct, 0, 100),
      statusPart
    );
  }
}

void initLcdFromI2cScan(bool showSplash) {
  Wire.begin(PIN_I2C_SDA, PIN_I2C_SCL);

  uint8_t foundFallback = 0;
  uint8_t found0x3F     = 0;
  uint8_t foundInRange  = 0;

  for (uint8_t addr = 0x08; addr <= 0x77; ++addr) {
    Wire.beginTransmission(addr);
    if (Wire.endTransmission() == 0) {
      if (addr == LCD_FALLBACK_ADDR) {
        foundFallback = addr;
      } else if (addr == 0x3F) {
        found0x3F = addr;
      } else if (addr >= 0x20 && addr <= 0x3F && foundInRange == 0) {
        foundInRange = addr;
      }
    }
    yield();
  }

  uint8_t selectedAddr = foundFallback ? foundFallback : (found0x3F ? found0x3F : foundInRange);
  lcd = nullptr;
  lcdAddress = 0;
  invalidateLcdCache();

  if (selectedAddr == 0) {
    Serial.println(F("[LCD] WARNING: No I2C LCD detected."));
    return;
  }

  lcdAddress = selectedAddr;
  lcdStorage = LiquidCrystal_I2C(lcdAddress, LCD_COLS, LCD_ROWS);
  lcd = &lcdStorage;
  lcd->init();
  lcd->backlight();

  if (showSplash) {
    char topLine[32];
    snprintf(topLine, sizeof(topLine), "SWMS %-10.10s", BIN_CODE);
    writeLcdRow(0, topLine);
    writeLcdRow(1, "Connecting WiFi");
    for (uint8_t r = 2; r < LCD_ROWS; ++r) {
      writeLcdRow(r, "");
    }
    delay(900);
    invalidateLcdCache();
  }
}

void updateLcdStatus() {
  if (lcd == nullptr) {
    return;
  }

  char line0[32];
  char line1[32];
  char line2[32];
  char line3[32];
  uint32_t dispDep = (wasteDepositCount <= 9999UL) ? wasteDepositCount : 9999UL;

  if (irBannerActive) {
    snprintf(line0, sizeof(line0), "%-6.6s DEP #%-4lu", BIN_CODE, (unsigned long)dispDep);
  } else {
    snprintf(
      line0, sizeof(line0),
      "%-6.6s %-3.3s #%4lu",
      BIN_CODE,
      (WiFi.status() == WL_CONNECTED) ? "LAN" : "OFF",
      (unsigned long)dispDep
    );
  }

#if SWMS_LCD_MODE == 1604 || SWMS_LCD_MODE == 1602
  if (isUltrasonicError()) {
    snprintf(line1, sizeof(line1), "Fill:ERR ---cm");
  } else {
    snprintf(line1, sizeof(line1), "Fill:%3d%% %4.1fcm", constrain(lastFillPct, 0, 100), (double)constrain(lastValidDistCm, 0.0f, 99.9f));
  }
  if (!hx711Connected) {
    snprintf(line2, sizeof(line2), "Wt: N/A (HX711)");
  } else {
    float g = lastWeightGrams < 0.0f ? 0.0f : lastWeightGrams;
    snprintf(line2, sizeof(line2), "Wt:%5.2fkg (%2d%%)", (double)constrain(g / 1000.0f, 0.0f, 99.99f), constrain(lastWeightPct, 0, 100));
  }
#else
  if (isUltrasonicError()) {
    snprintf(line1, sizeof(line1), "Fill: ERR (---.- cm)");
  } else {
    snprintf(line1, sizeof(line1), "Fill: %3d%% (%4.1f cm)", constrain(lastFillPct, 0, 100), (double)constrain(lastValidDistCm, 0.0f, 99.9f));
  }
  if (!hx711Connected) {
    snprintf(line2, sizeof(line2), "Weight: N/A (HX711)");
  } else {
    float g = lastWeightGrams < 0.0f ? 0.0f : lastWeightGrams;
    snprintf(line2, sizeof(line2), "Wt:%5.2fkg (%3d%%)", (double)constrain(g / 1000.0f, 0.0f, 99.99f), constrain(lastWeightPct, 0, 100));
  }
#endif

  switch (currentStatus) {
    case STATUS_AVAILABLE:
      snprintf(line3, sizeof(line3), "Status: AVAILABLE");
      break;
    case STATUS_NEARLY_FULL:
      snprintf(line3, sizeof(line3), statusDrivenByWeight ? "Status: HEAVY LOAD" : "Status: NEARLY FULL");
      break;
    case STATUS_FULL:
      snprintf(line3, sizeof(line3), statusDrivenByWeight ? "Status: HEAVY! EMPTY" : "Status: FULL! EMPTY");
      break;
    case STATUS_ERROR:
    default:
      snprintf(line3, sizeof(line3), "Status: SENSOR ERR");
      break;
  }

  writeLcdRow(0, line0);
  if (LCD_ROWS >= 4) {
    writeLcdRow(1, line1);
    writeLcdRow(2, line2);
    writeLcdRow(3, line3);
  } else if (LCD_ROWS == 2) {
    writeLcdRow(1, line3);
  }
}

// ============================================================================
// Optional Touchless Lid Drivers (HC-SR04 #2 + Dual Mirrored LEDC Servos)
// ============================================================================
#if ENABLE_TOUCHLESS_LID
uint32_t servoDegToDuty(uint8_t deg) {
  uint8_t clamped = (deg > 180) ? 180 : deg;
  uint32_t pulseUs = SERVO_MIN_US + ((uint32_t)(SERVO_MAX_US - SERVO_MIN_US) * clamped) / 180UL;
  const uint32_t maxCounts = 1UL << SERVO_PWM_BITS;
  return (pulseUs * maxCounts + 10000UL) / 20000UL;
}

void servoWritePair(uint8_t leftDeg) {
  uint8_t clampedL = (leftDeg > 180) ? 180 : leftDeg;
  uint8_t rightDeg = SERVO_RIGHT_MIRRORED ? (uint8_t)(180 - clampedL) : clampedL;
  ledcWrite(PIN_SERVO_LEFT, servoDegToDuty(clampedL));
  ledcWrite(PIN_SERVO_RIGHT, servoDegToDuty(rightDeg));
}

void servoRelax() {
  ledcWrite(PIN_SERVO_LEFT, 0);
  ledcWrite(PIN_SERVO_RIGHT, 0);
}

void initLidServos() {
  ledcAttachChannel(PIN_SERVO_LEFT, SERVO_PWM_HZ, SERVO_PWM_BITS, SERVO_LEDC_CH_L);
  ledcAttachChannel(PIN_SERVO_RIGHT, SERVO_PWM_HZ, SERVO_PWM_BITS, SERVO_LEDC_CH_R);
  lidCurrentDeg      = SERVO_CLOSED_DEG;
  lidTargetDeg       = SERVO_CLOSED_DEG;
  lidServosRelaxed   = false;
  servoWritePair(SERVO_CLOSED_DEG);
  unsigned long now  = millis();
  lidLastStepMs      = now;
  lidTargetReachedMs = now;
  lidClosedAtMs      = now;
}

bool isLidClosedAndSettled(unsigned long now) {
  return (lidCurrentDeg == SERVO_CLOSED_DEG) &&
         (lidTargetDeg == SERVO_CLOSED_DEG) &&
         (now - lidClosedAtMs >= LID_CLOSE_SETTLE_MS);
}

void updateLidServos(unsigned long now) {
  if (lidCurrentDeg != lidTargetDeg) {
    if (lidServosRelaxed || (now - lidLastStepMs >= SERVO_STEP_INTERVAL_MS)) {
      if (lidCurrentDeg < lidTargetDeg) {
        uint8_t diff = (uint8_t)(lidTargetDeg - lidCurrentDeg);
        lidCurrentDeg = (uint8_t)(lidCurrentDeg + ((diff < SERVO_STEP_DEG) ? diff : SERVO_STEP_DEG));
      } else {
        uint8_t diff = (uint8_t)(lidCurrentDeg - lidTargetDeg);
        lidCurrentDeg = (uint8_t)(lidCurrentDeg - ((diff < SERVO_STEP_DEG) ? diff : SERVO_STEP_DEG));
      }
      servoWritePair(lidCurrentDeg);
      lidServosRelaxed = false;
      lidLastStepMs    = now;
      if (lidCurrentDeg == lidTargetDeg) {
        lidTargetReachedMs = now;
        if (lidCurrentDeg == SERVO_CLOSED_DEG) {
          lidClosedAtMs = now;
        }
      }
    }
  } else if (!lidServosRelaxed && (now - lidTargetReachedMs >= SERVO_RELAX_DELAY_MS)) {
    servoRelax();
    lidServosRelaxed = true;
  }
}

const char* currentLidStateStr() {
  if (LOCK_LID_WHEN_FULL && currentStatus == STATUS_FULL && !lidManualOverride) return "LOCKED";
  if (lidTargetDeg == SERVO_OPEN_DEG || lidCurrentDeg > SERVO_CLOSED_DEG)      return "OPEN";
  return "CLOSED";
}
#endif

// ============================================================================
// IR, Ultrasonic, Weight Fusion & Buzzer
// ============================================================================
bool readIrRawTriggered() {
  int val = digitalRead(PIN_IR_SENSOR);
  return IR_ACTIVE_LOW ? (val == LOW) : (val == HIGH);
}

void updateIrSensor(unsigned long now) {
  bool raw = readIrRawTriggered();
  if (raw != irLastRaw) {
    irLastRaw      = raw;
    irLastChangeMs = now;
  }

  if ((now - irLastChangeMs >= IR_DEBOUNCE_MS) && (raw != irDebouncedActive)) {
    irDebouncedActive = raw;
    if (irDebouncedActive) {
      bool cooldownElapsed = !irHasDepositedOnce || (now - irLastDepositMs >= IR_REARM_COOLDOWN_MS);
      if (cooldownElapsed) {
        ++wasteDepositCount;
        irHasDepositedOnce = true;
        irLastDepositMs    = now;
        irBannerActive     = true;
        irBannerStartMs    = now;
        irDepositPending   = true;
#if ENABLE_TOUCHLESS_LID
        if (lidTargetDeg == SERVO_OPEN_DEG) {
          lidHoldUntilMs = now + LID_HOLD_OPEN_MS;
        }
#endif
        updateLcdStatus();
      }
    }
  }

  if (irBannerActive && (now - irBannerStartMs >= IR_BANNER_MS)) {
    irBannerActive = false;
    updateLcdStatus();
  }
}

bool readUltrasonicSingleCm(uint8_t trigPin, uint8_t echoPin, unsigned long timeoutUs, float& outCm) {
  if (hasPingedUltrasonic) {
    unsigned long elapsed = millis() - lastUltrasonicPingMs;
    if (elapsed < ULTRASONIC_CROSSTALK_MS) {
      delay(ULTRASONIC_CROSSTALK_MS - elapsed);
    }
  }

  digitalWrite(trigPin, LOW);
  delayMicroseconds(2);
  digitalWrite(trigPin, HIGH);
  delayMicroseconds(10);
  digitalWrite(trigPin, LOW);

  unsigned long durationUs = pulseIn(echoPin, HIGH, timeoutUs);
  hasPingedUltrasonic      = true;
  lastUltrasonicPingMs     = millis();

  if (durationUs == 0) {
    return false;
  }
  float cm = ((float)durationUs * 0.0343f) / 2.0f;
  if (cm < 2.0f || cm > 400.0f) {
    return false;
  }
  outCm = cm;
  return true;
}

bool readUltrasonicMedianCm(float& outMedianCm) {
  float samples[SAMPLE_COUNT];
  uint8_t validCount = 0;

  for (uint8_t i = 0; i < SAMPLE_COUNT; ++i) {
    float cm = 0.0f;
    if (readUltrasonicSingleCm(PIN_TRIG, PIN_ECHO, PULSE_TIMEOUT_US, cm)) {
      samples[validCount++] = cm;
    }
    if (i + 1 < SAMPLE_COUNT) {
      delay(SAMPLE_SPACING_MS);
    }
  }

  if (validCount == 0) {
    return false;
  }

  for (uint8_t i = 1; i < validCount; ++i) {
    float key = samples[i];
    int8_t j = (int8_t)i - 1;
    while (j >= 0 && samples[j] > key) {
      samples[j + 1] = samples[j];
      --j;
    }
    samples[j + 1] = key;
  }

  outMedianCm = (validCount % 2 == 1)
    ? samples[validCount / 2]
    : 0.5f * (samples[(validCount / 2) - 1] + samples[validCount / 2]);
  return true;
}

#if ENABLE_TOUCHLESS_LID
void updatePresenceAndLid(unsigned long now) {
  if ((now - lastPresenceSampleMs >= LID_PRESENCE_INTERVAL_MS) &&
      (!hasPingedUltrasonic || (now - lastUltrasonicPingMs >= ULTRASONIC_CROSSTALK_MS))) {
    lastPresenceSampleMs = now;
    float presCm = 0.0f;
    if (readUltrasonicSingleCm(PIN_LID_TRIG, PIN_LID_ECHO, 12000UL, presCm)) {
      hasPresenceReading = true;
      lastPresenceDistCm = presCm;
      if (presCm <= LID_TRIGGER_CM) {
        if (presenceHitCount < 255) ++presenceHitCount;
        if (presenceHitCount >= LID_PRESENCE_HITS_REQ) {
          if (LOCK_LID_WHEN_FULL && currentStatus == STATUS_FULL && !lidManualOverride) {
            lidTargetDeg = SERVO_CLOSED_DEG;
          } else {
            lidTargetDeg   = SERVO_OPEN_DEG;
            lidHoldUntilMs = now + LID_HOLD_OPEN_MS;
          }
        }
      } else {
        presenceHitCount = 0;
      }
    } else {
      hasPresenceReading = false;
      presenceHitCount   = 0;
    }
  }

  if (!lidManualOverride && lidTargetDeg == SERVO_OPEN_DEG && (long)(now - lidHoldUntilMs) >= 0) {
    lidTargetDeg = SERVO_CLOSED_DEG;
  }
}
#endif

int computeFillPercent(float distCm) {
  float span = emptyDistCm - fullDistCm;
  if (span <= 0.1f) {
    return 0;
  }
  float rawPct = ((emptyDistCm - distCm) / span) * 100.0f;
  return (int)(constrain(rawPct, 0.0f, 100.0f) + 0.5f);
}

bool isUltrasonicError() {
  return !hasValidReading || (consecutiveErrors >= MAX_CONSEC_ERRORS);
}

int computeWeightPercent(float grams) {
  if (!hx711Connected || maxWeightGrams <= 1.0f || grams <= 0.0f) {
    return 0;
  }
  float rawPct = (grams / maxWeightGrams) * 100.0f;
  return (int)(constrain(rawPct, 0.0f, 100.0f) + 0.5f);
}

BinStatus classifyStatus(int fillPct) {
  if (fillPct < THRESHOLD_NEARLY_FULL) return STATUS_AVAILABLE;
  if (fillPct < THRESHOLD_FULL)        return STATUS_NEARLY_FULL;
  return STATUS_FULL;
}

void refreshBinStatus() {
  lastWeightPct = computeWeightPercent(lastWeightGrams);

  if (isUltrasonicError()) {
    if (hx711Connected && lastWeightPct >= THRESHOLD_FULL) {
      lastEffectivePct     = lastWeightPct;
      statusDrivenByWeight = true;
      currentStatus        = STATUS_FULL;
    } else {
      lastEffectivePct     = lastWeightPct;
      statusDrivenByWeight = false;
      currentStatus        = STATUS_ERROR;
    }
    return;
  }

  if (lastWeightPct > lastFillPct) {
    lastEffectivePct     = lastWeightPct;
    statusDrivenByWeight = true;
  } else {
    lastEffectivePct     = lastFillPct;
    statusDrivenByWeight = false;
  }
  currentStatus = classifyStatus(lastEffectivePct);
}

void resetBuzzerPattern(BinStatus status, unsigned long now) {
  bzState.patternStatus = status;
  bzState.step          = 0;
  bzState.stepStartMs   = now;
  bzState.lastRepeatMs  = now;
  setBuzzerOutput(false);
}

void updateBuzzer(unsigned long now) {
  if (buzzerMuted || currentStatus == STATUS_AVAILABLE || currentStatus == STATUS_ERROR) {
    if (bzState.patternStatus != currentStatus) {
      bzState.patternStatus = currentStatus;
      bzState.step = 0;
    }
    setBuzzerOutput(false);
    return;
  }

  if (bzState.patternStatus != currentStatus) {
    resetBuzzerPattern(currentStatus, now);
  }

  if (currentStatus == STATUS_NEARLY_FULL) {
    switch (bzState.step) {
      case 0: setBuzzerOutput(true);  bzState.stepStartMs = now; bzState.step = 1; break;
      case 1: if (now - bzState.stepStartMs >= 120UL)  { setBuzzerOutput(false); bzState.stepStartMs = now; bzState.step = 2; } break;
      case 2: if (now - bzState.stepStartMs >= 120UL)  { setBuzzerOutput(true);  bzState.stepStartMs = now; bzState.step = 3; } break;
      case 3: if (now - bzState.stepStartMs >= 120UL)  { setBuzzerOutput(false); bzState.lastRepeatMs = now; bzState.step = 4; } break;
      case 4: if (now - bzState.lastRepeatMs >= 10000UL) { setBuzzerOutput(true); bzState.stepStartMs = now; bzState.step = 5; } break;
      case 5: if (now - bzState.stepStartMs >= 120UL)  { setBuzzerOutput(false); bzState.lastRepeatMs = now; bzState.step = 4; } break;
      default: bzState.step = 4; setBuzzerOutput(false); break;
    }
  } else if (currentStatus == STATUS_FULL) {
    switch (bzState.step) {
      case 0: setBuzzerOutput(true);  bzState.stepStartMs = now; bzState.lastRepeatMs = now; bzState.step = 1; break;
      case 1: if (now - bzState.stepStartMs >= 200UL)  { setBuzzerOutput(false); bzState.stepStartMs = now; bzState.step = 2; } break;
      case 2: if (now - bzState.stepStartMs >= 150UL)  { setBuzzerOutput(true);  bzState.stepStartMs = now; bzState.step = 3; } break;
      case 3: if (now - bzState.stepStartMs >= 200UL)  { setBuzzerOutput(false); bzState.step = 4; } break;
      case 4: if (now - bzState.lastRepeatMs >= 2000UL) { bzState.step = 0; } break;
      default: bzState.step = 0; setBuzzerOutput(false); break;
    }
  }
}

// ============================================================================
// Local Wi-Fi & HTTP POST to readings.php
// ============================================================================
void ensureWifiConnected(unsigned long now) {
  if (WiFi.status() == WL_CONNECTED) {
    return;
  }
  if (now - lastWifiRetryMs < WIFI_RETRY_MS) {
    return;
  }
  lastWifiRetryMs = now;

  Serial.print(F("[WiFi] Connecting to "));
  Serial.println(WIFI_SSID);
  WiFi.mode(WIFI_STA);
  WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
}

void sendReadingToServer() {
  if (WiFi.status() != WL_CONNECTED) {
    Serial.println(F("[HTTP] Skipped POST: Wi-Fi not connected."));
    return;
  }

  char lcdSummary[96];
  buildLcdSummary(lcdSummary, sizeof(lcdSummary));

  char distJson[24];
  char presJson[24];
  char fillJson[24];
  char weightJson[24];

  if (isUltrasonicError()) {
    snprintf(distJson, sizeof(distJson), "null");
    if (hx711Connected && currentStatus == STATUS_FULL) {
      snprintf(fillJson, sizeof(fillJson), "%d", constrain(lastEffectivePct, 0, 100));
    } else {
      snprintf(fillJson, sizeof(fillJson), "null");
    }
  } else {
    snprintf(distJson, sizeof(distJson), "%.2f", (double)lastValidDistCm);
    snprintf(fillJson, sizeof(fillJson), "%d", constrain(lastEffectivePct, 0, 100));
  }

#if ENABLE_TOUCHLESS_LID
  if (hasPresenceReading) {
    snprintf(presJson, sizeof(presJson), "%.2f", (double)lastPresenceDistCm);
  } else {
    snprintf(presJson, sizeof(presJson), "null");
  }
  const char* lidStr = currentLidStateStr();
  const char* fwMode = "touchless_lid";
#else
  snprintf(presJson, sizeof(presJson), "null");
  const char* lidStr = "MANUAL";
  const char* fwMode = "manual_lid";
#endif

  if (hx711Connected) {
    float kg = lastWeightGrams / 1000.0f;
    if (kg < 0.0f) kg = 0.0f;
    snprintf(weightJson, sizeof(weightJson), "%.3f", (double)kg);
  } else {
    snprintf(weightJson, sizeof(weightJson), "null");
  }

  char safeLcd[101];
  size_t sIdx = 0;
  for (size_t i = 0; lcdSummary[i] != '\0' && sIdx + 2 < sizeof(safeLcd); ++i) {
    char ch = lcdSummary[i];
    if (ch == '"' || ch == '\\') {
      safeLcd[sIdx++] = '\\';
    }
    safeLcd[sIdx++] = ch;
  }
  safeLcd[sIdx] = '\0';

  String ipStr = WiFi.localIP().toString();
  long rssiVal = WiFi.RSSI();

  char payload[600];
  snprintf(
    payload, sizeof(payload),
    "{\"bin_code\":\"%s\",\"distance_cm\":%s,\"presence_cm\":%s,\"fill_percent\":%s,\"weight_kg\":%s,"
    "\"ir_detected\":%s,\"ir_deposit_event\":%s,\"bin_status\":\"%s\",\"led_on\":%s,\"buzzer_on\":%s,"
    "\"lid_state\":\"%s\",\"firmware_mode\":\"%s\",\"ip_address\":\"%s\",\"wifi_rssi\":%ld,\"lcd_message\":\"%s\"}",
    BIN_CODE,
    distJson,
    presJson,
    fillJson,
    weightJson,
    irDebouncedActive ? "true" : "false",
    irDepositPending ? "true" : "false",
    dbBinStatusString(currentStatus),
    isAnyLedOn() ? "true" : "false",
    bzState.outputOn ? "true" : "false",
    lidStr,
    fwMode,
    ipStr.c_str(),
    rssiVal,
    safeLcd
  );

  WiFiClient client;
  HTTPClient http;
  http.setConnectTimeout(1500);
  http.setTimeout(HTTP_TIMEOUT_MS);

  if (!http.begin(client, READINGS_URL)) {
    Serial.println(F("[HTTP] Failed to initialize HTTP client."));
    return;
  }

  http.addHeader("Content-Type", "application/json");
  http.addHeader("X-API-Key", API_TOKEN);

  int httpCode = http.POST((uint8_t*)payload, strlen(payload));
  if (httpCode > 0) {
    String response = http.getString();
    Serial.print(F("[HTTP] POST "));
    Serial.print(BIN_CODE);
    Serial.print(F(" -> "));
    Serial.print(httpCode);
    Serial.print(F(" | "));
    Serial.println(response);
    if (httpCode == 200 || httpCode == 201) {
      irDepositPending = false;
    }
  } else {
    Serial.print(F("[HTTP] POST failed: "));
    Serial.println(http.errorToString(httpCode));
  }

  http.end();
}

// ============================================================================
// Serial Commands & Telemetry
// ============================================================================
void printTelemetry(bool isTransition) {
  if (isTransition) {
    Serial.print(F("[ALERT] Status -> "));
    Serial.println(statusToString(currentStatus));
  }
  Serial.print(F("[SWMS] Bin="));
  Serial.print(BIN_CODE);
  Serial.print(F(" | Dist="));
  if (isUltrasonicError()) Serial.print(F("--- cm"));
  else { Serial.print(lastValidDistCm, 1); Serial.print(F(" cm")); }
  Serial.print(F(" | Eff="));
  Serial.print(lastEffectivePct);
  Serial.print(F("% | Wt="));
  if (hx711Connected) { Serial.print(lastWeightGrams / 1000.0f, 2); Serial.print(F(" kg")); }
  else Serial.print(F("N/A"));
  Serial.print(F(" | IR="));
  Serial.print(irDebouncedActive ? F("DET") : F("CLR"));
  Serial.print(F(" | WiFi="));
  Serial.println(WiFi.status() == WL_CONNECTED ? WiFi.localIP().toString() : F("Disconnected"));
}

float parseSerialFloatArg() {
  delay(15);
  char numBuf[16];
  uint8_t idx = 0;
  while (Serial.available() > 0 && idx < sizeof(numBuf) - 1) {
    int peeked = Serial.peek();
    if (peeked == ' ' || peeked == '\t') { Serial.read(); continue; }
    if ((peeked >= '0' && peeked <= '9') || peeked == '.') numBuf[idx++] = (char)Serial.read();
    else break;
  }
  numBuf[idx] = '\0';
  return (idx > 0) ? (float)atof(numBuf) : 0.0f;
}

void handleSerialCommands() {
  while (Serial.available() > 0) {
    char c = (char)Serial.read();
    if (c == '\r' || c == '\n' || c == ' ') continue;
    if (c >= 'A' && c <= 'Z') c = (char)(c - 'A' + 'a');

    switch (c) {
      case 'z': tareHx711(); updateLcdStatus(); break;
      case 'c': calibrateHx711Scale(parseSerialFloatArg()); updateLcdStatus(); break;
      case 'w': {
        float newMaxG = parseSerialFloatArg();
        if (newMaxG >= 100.0f && newMaxG <= MAX_LOAD_CELL_GRAMS) {
          maxWeightGrams = newMaxG;
          refreshBinStatus();
          updateLcdStatus();
        }
        break;
      }
      case 'e':
        if (!isUltrasonicError() && lastValidDistCm > fullDistCm + 2.0f) {
          emptyDistCm = lastValidDistCm;
          lastFillPct = computeFillPercent(lastValidDistCm);
          refreshBinStatus();
          updateLcdStatus();
        }
        break;
      case 'f':
        if (!isUltrasonicError() && lastValidDistCm >= 2.0f && lastValidDistCm < emptyDistCm - 2.0f) {
          fullDistCm = lastValidDistCm;
          lastFillPct = computeFillPercent(lastValidDistCm);
          refreshBinStatus();
          updateLcdStatus();
        }
        break;
#if ENABLE_TOUCHLESS_LID
      case 'o':
        lidManualOverride = !lidManualOverride;
        lidTargetDeg = lidManualOverride ? SERVO_OPEN_DEG : SERVO_CLOSED_DEG;
        break;
#endif
      case 'm':
        buzzerMuted = !buzzerMuted;
        if (buzzerMuted) forceBuzzerOff();
        else resetBuzzerPattern(currentStatus, millis());
        updateLcdStatus();
        break;
      case 'd':
        initLcdFromI2cScan(false);
        updateLcdStatus();
        break;
      case 'p':
        sendReadingToServer();
        break;
      default:
        break;
    }
  }
}

void setup() {
  Serial.begin(115200);
  delay(150);

  pinMode(PIN_RGB_R, OUTPUT);
  pinMode(PIN_RGB_G, OUTPUT);
  pinMode(PIN_RGB_B, OUTPUT);
  setRgbColor(0, 0, 0);

  pinMode(PIN_ONBOARD_LED, OUTPUT);
  digitalWrite(PIN_ONBOARD_LED, LOW);

  pinMode(PIN_BUZZER, OUTPUT);
  forceBuzzerOff();

  pinMode(PIN_TRIG, OUTPUT);
  digitalWrite(PIN_TRIG, LOW);
  pinMode(PIN_ECHO, INPUT);

#if ENABLE_TOUCHLESS_LID
  pinMode(PIN_LID_TRIG, OUTPUT);
  digitalWrite(PIN_LID_TRIG, LOW);
  pinMode(PIN_LID_ECHO, INPUT);
  initLidServos();
#endif

  pinMode(PIN_IR_SENSOR, INPUT);
  irLastRaw         = readIrRawTriggered();
  irDebouncedActive = irLastRaw;
  irLastChangeMs    = millis();

  hx711Begin();
  initLcdFromI2cScan(true);

  int32_t tareAvg = 0;
  if (hx711ReadAverage(tareAvg, 5, 250UL)) {
    hx711Connected    = true;
    hx711HasTared     = true;
    hx711TareOffset   = tareAvg;
    lastHx711SampleMs = millis();
    hx711ResetRing(tareAvg);
  } else {
    hx711Connected   = false;
    lastHx711ProbeMs = millis();
  }

  unsigned long now = millis();
  WiFi.mode(WIFI_STA);
  WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
  lastWifiRetryMs = now;
  lastSampleMs    = now - SAMPLE_INTERVAL_MS;
  lastTelemetryMs = now;
  lastHttpPostMs  = now;
  lastErrBlinkMs  = now;
  lastHeartbeatMs = now;
}

void loop() {
  unsigned long now = millis();

  ensureWifiConnected(now);
  handleSerialCommands();
  updateIrSensor(now);

  if (updateHx711(now)) {
    refreshBinStatus();
    applyStatusLeds(currentStatus, errBlinkState);
    updateLcdStatus();
  }

#if ENABLE_TOUCHLESS_LID
  updateLidServos(now);
  updatePresenceAndLid(now);
  bool canPingFill = isLidClosedAndSettled(now);
#else
  bool canPingFill = true;
#endif

  if (canPingFill && (now - lastSampleMs >= SAMPLE_INTERVAL_MS)) {
    lastSampleMs = now;

    float medianCm = 0.0f;
    if (readUltrasonicMedianCm(medianCm)) {
      consecutiveErrors = 0;
      hasValidReading   = true;
      lastValidDistCm   = medianCm;
      lastFillPct       = computeFillPercent(medianCm);
    } else if (consecutiveErrors < 255) {
      ++consecutiveErrors;
    }

    refreshBinStatus();
#if ENABLE_TOUCHLESS_LID
    if (LOCK_LID_WHEN_FULL && currentStatus == STATUS_FULL && !lidManualOverride) {
      lidTargetDeg = SERVO_CLOSED_DEG;
    }
#endif
    applyStatusLeds(currentStatus, errBlinkState);
    updateLcdStatus();
  }

  if (currentStatus == STATUS_ERROR && (now - lastErrBlinkMs >= ERROR_BLINK_MS)) {
    lastErrBlinkMs = now;
    errBlinkState  = !errBlinkState;
    applyStatusLeds(STATUS_ERROR, errBlinkState);
  }

  if (now - lastHeartbeatMs >= HEARTBEAT_BLINK_MS) {
    lastHeartbeatMs = now;
    heartbeatState  = !heartbeatState;
    digitalWrite(PIN_ONBOARD_LED, heartbeatState ? HIGH : LOW);
  }

  updateBuzzer(now);

  if (now - lastHttpPostMs >= HTTP_POST_MS) {
    lastHttpPostMs = now;
    sendReadingToServer();
  }

  bool transitioned = (currentStatus != prevStatus);
  if (transitioned || (now - lastTelemetryMs >= TELEMETRY_INTERVAL_MS)) {
    lastTelemetryMs = now;
    prevStatus      = currentStatus;
    printTelemetry(transitioned);
  }
}
