#include <Arduino.h>
#include "esp_camera.h"
#include "esp_heap_caps.h"

#include <string>
#include <Preferences.h>   // flash storage for the settings (part of the ESP32 core)
#include <WiFi.h>
#include <WiFiMulti.h>
#include <HTTPClient.h>
#include "img_converters.h"              // fmt2jpg()

#if __has_include(<esp_arduino_version.h>)
#include <esp_arduino_version.h>        // ESP_ARDUINO_VERSION_MAJOR/MINOR/PATCH
#endif

// This sketch needs the esp32 Arduino core 3.x (the esp-tflite-micro component
// it uses does not build on 2.x). Better a clear message than pages of errors.
// (Check yours: Arduino IDE > Tools > Board > Boards Manager > "esp32", or
// `arduino-cli core list`; the version is also printed at boot.)
#if defined(ESP_ARDUINO_VERSION_MAJOR) && ESP_ARDUINO_VERSION_MAJOR < 3
#error "ESP32_CAM_TFLite_Person needs the esp32 Arduino core 3.x - update it in the Boards Manager"
#endif

// Every per-camera setting (the GPIO, the thresholds, and the optional live
// view: Wi-Fi, the relay, ...) lives in the board's FLASH, not in the source. A
// freshly flashed board has none and asks for them on the serial port; after
// that, each boot shows them and waits 5 s for a "y" to change them.
// What the settings are: settings_schema.h. How they are typed, checked and
// stored: settings_logic.h (plain C++, unit-tested on a desktop — see tests/cpp/).
// The glue to the real flash and serial port is the "Settings glue" block below.
#include "settings_logic.h"
#include "settings_schema.h"
// The board's own setup WiFi (F-21: configure a board without a cable). An optional build-time default for
// its master password comes from a git-ignored file next to the sketch (Arduino/templates/setup_credentials.
// example.h); it must be seen BEFORE the setup headers, which read the macro it defines.
#if defined(__has_include)
#if __has_include("setup_credentials.local.h")
#include "setup_credentials.local.h"
#endif
#endif
#include "setup_mode.h"    // the setup WiFi: access point, DNS, the form (what runs it is the "Settings glue" block below)
#include "scene_logic.h"   // darkness + motion gate: when is it worth running the model?
#include "report_logic.h"  // what is sent to the relay for the dashboard, and the connection that carries it
#include "remote_log.h"    // what this board reports to the relay's log (see the glue block below)
#include <esp_system.h>    // esp_reset_reason()
#include <errno.h>
#include <lwip/sockets.h>  // recv(): notice a connection the relay has closed (see WifiUplinkEnv::isOpen())

// The TFLite Micro headers and the model. ALL #includes belong up here, before the first function of
// the file: Arduino generates a prototype for every function and inserts them before the first one,
// so a function whose signature uses a type from a header included LATER (dequantize() takes a
// TfLiteTensor) does not compile. tests/node/test_sketch_includes.js checks this.
#include "tensorflow/lite/micro/micro_interpreter.h"
#include "tensorflow/lite/micro/micro_mutable_op_resolver.h"
#include "tensorflow/lite/schema/schema_generated.h"

#include "person_detect_model_data.h"

// ── Live view ───────────────────────────────────────────────────────────
// The detector also joins Wi-Fi (any of several networks, like the recorder)
// and keeps ONE connection open to the
// relay, pushing its 96x96 grayscale picture and the numbers behind its alarm
// line up it. The dashboard shows them under the camera the detector belongs to,
// so the camera can be aimed and the thresholds tuned with visual confirmation.
// The detector connects OUT, so it can sit behind a NAT router: it serves
// nothing, and has no port, user or password for anyone to be given.
//
// A detector is installed where nobody can plug a cable in, so everything it has
// to say about itself — why it cannot reach the relay, what the relay answered,
// a camera or model that would not start, a picture it could not encode — goes
// to the relay's log file too, not only to the serial port (remote logging glue
// below). Detection never waits for any of it: all networking runs in its own
// tasks, and while the relay cannot be reached the detector works exactly as before.

// FW_GIT is the git revision this binary was built from: ota-deploy.sh writes it into
// fw_version.h (gitignored) just before compiling. A sketch built by hand has none and says "dev".
// The over-the-air update compares it with the version the relay publishes (see ota.h).
#if __has_include("fw_version.h")
#include "fw_version.h"
#endif
#ifndef FW_GIT
#define FW_GIT "dev"
#endif
#define FW_BUILD FW_GIT   // which firmware build wrote a log line (review ARD-019: __DATE__ __TIME__ dropped — leaks the build moment and breaks reproducible builds)

// ── Developer switches (not per-camera settings: edit here and re-flash) ──
// These are the switches F-29 T5c keeps compile-time, each with its reason in settings_schema.h and
// docs/SETTINGS_KEYS.md. The pin map, the camera driver's boot values, the task stacks and the serial
// port used to live here too — they are settings now (PIN_*, CAM_*, STK_*, SER_*, BOOT_FAIL_MS,
// defaults = the old values below), so a board can be re-mapped without a re-flash.
// Print person/no-person scores for every inference.
#define PRINT_DETECTION_SCORES 1
// Print startup and initialization information.
#define PRINT_STARTUP_INFO 1
// Print the scene gate's readings (average brightness and motion sum) for EVERY frame.
// Off by default (it is a lot of output); switch it on while choosing DARK_THRESH
// and MOTION_THRESH: watch the numbers in the dark, in daylight, and when you walk by.
#define PRINT_SCENE_READINGS 0
// Tensor arena size: the base size used by the Espressif v1.3.3
// person-detection example. Tied to the model compiled in below.
#define TENSOR_ARENA_SIZE (100 * 1024)

using esp32cam_settings::PersonSettings;

// The camera's settings, filled in by setupSettings() at the very start of
// setup() and only read afterwards.
PersonSettings g_cfg;

// What remote_log.h provides (the same file the recorder uses).
using esp32cam_logic::LogLevel;
using esp32cam_logic::LogUplink;
using esp32cam_logic::RemoteLog;
using esp32cam_logic::RemoteLogConfig;
using esp32cam_logic::LOG_MSG_MAX;
using esp32cam_logic::LOG_SITE_MAX;
using esp32cam_logic::formatCallSite;
using esp32cam_logic::isAbnormalReset;
using esp32cam_logic::logLevelFromInt;
using esp32cam_logic::resetReasonName;

// ── Remote logging glue ─────────────────────────────────────────────────
// A detector is installed where nobody can plug a cable in: when something goes wrong there is nobody to read
// what the board printed. Everything this sketch reports about itself — why it cannot reach the relay, what
// the relay answered, a camera or a model that would not start, a picture it could not encode, when the alarm
// line moved — is therefore ALSO sent to the relay (POST /log), which writes it into its log file on the Pi
// with the call site, the free heap, the Wi-Fi signal and the uptime. The serial port still gets everything,
// and is all that remains while the relay cannot be reached.
//
// What to send and when, the in-memory queue, the retry and give-up policy: remote_log.h (the same file the
// recorder uses), plain C++ unit-tested on a desktop. This block supplies the clock, the serial port and the
// HTTP call. The HTTP request runs in its OWN background task, never in loop(): over weak Wi-Fi it can take
// seconds, and detection must never wait for it.
//
// Usage anywhere below:  RLOG_INFO("connected, RSSI %d", rssi);  — printf-style, at levels RLOG_DEBUG /
// RLOG_INFO / RLOG_WARN / RLOG_ERROR. (Not LOG_*: the ESP32 toolchain's syslog headers define those names.)
//
// Since F-29 (T5b) what the log sends and how it retries are settings (LOG_MIN_LEVEL, LOG_ECHO,
// LOG_RETRY_MAX, LOG_RETRY_SEC, LOG_FLUSH_SEC, LOG_REPEAT_SEC), each with the old hard-coded value as
// its default. There is still no LOG_ENABLED switch: remote logging is always on (a detector is
// installed where nobody can read a serial port), and the defaults make every board that is updated
// keep logging exactly as before.

void logEcho(void*, LogLevel, const char* line) {
  Serial.println(line);
}

// Clamps LOG_RETRY_MAX into the uint8_t the log engine takes. The setting is range-checked when it is
// stored, so this only matters for a value read before the settings are loaded.
uint8_t remoteLogMaxRetries(int retries) {
  return (uint8_t)(retries < 0 ? 0 : (retries > 255 ? 255 : retries));
}

// The log's configuration. Remote delivery is off until the settings are loaded (the instance below starts
// that way: there is no relay address yet) and on from remoteLogConfigure() on.
RemoteLogConfig remoteLogConfigFor(bool remote) {
  RemoteLogConfig c;
  c.remoteEnabled   = remote;
  c.remoteMinLevel  = logLevelFromInt(g_cfg.logMinLevel);
  c.echoAlways      = g_cfg.logEcho;
  c.flushIntervalMs = g_cfg.logFlushSec * 1000UL;
  c.retryPeriodMs   = g_cfg.logRetrySec * 1000UL;
  c.maxRetries      = remoteLogMaxRetries(g_cfg.logRetryMax);
  c.repeatWindowMs  = g_cfg.logRepeatSec * 1000UL;
  return c;
}

// Built before the settings exist: serial only. remoteLogConfigure() applies the real configuration.
RemoteLog remoteLogInstance(remoteLogConfigFor(false), logEcho, nullptr);
SemaphoreHandle_t remoteLogMutex = nullptr;   // guards remoteLogInstance: loop() and the tasks log, one task sends

// Holds the mutex for the duration of a scope. (A no-op before remoteLogStart() creates it — setup() is
// single-threaded until then.)
struct RemoteLogLock {
  RemoteLogLock()  { if (remoteLogMutex) xSemaphoreTake(remoteLogMutex, portMAX_DELAY); }
  ~RemoteLogLock() { if (remoteLogMutex) xSemaphoreGive(remoteLogMutex); }
};

void logWrite(LogLevel level, const char *file, int line, const char *func, const char *fmt, ...)
    __attribute__((format(printf, 5, 6)));

void logWrite(LogLevel level, const char *file, int line, const char *func, const char *fmt, ...) {
  char msg[LOG_MSG_MAX * 2];   // formatted at full length; the core cuts it cleanly to fit
  va_list ap;
  va_start(ap, fmt);
  vsnprintf(msg, sizeof(msg), fmt, ap);
  va_end(ap);

  char site[LOG_SITE_MAX];
  formatCallSite(site, sizeof(site), file, line, func);

  int32_t rssi = (WiFi.status() == WL_CONNECTED) ? (int32_t)WiFi.RSSI() : 0;
  RemoteLogLock lock;
  remoteLogInstance.log(level, millis(), site, msg, (int32_t)ESP.getFreeHeap(), rssi);
}

#define RLOG_DEBUG(...) logWrite(LogLevel::Debug, __FILE__, __LINE__, __func__, __VA_ARGS__)
#define RLOG_INFO(...)  logWrite(LogLevel::Info,  __FILE__, __LINE__, __func__, __VA_ARGS__)
#define RLOG_WARN(...)  logWrite(LogLevel::Warn,  __FILE__, __LINE__, __func__, __VA_ARGS__)
#define RLOG_ERROR(...) logWrite(LogLevel::Error, __FILE__, __LINE__, __func__, __VA_ARGS__)

// One HTTP delivery. true only for a 2xx answer — the relay says 200 only once the entries are in its file,
// so anything else (no connection, wrong key, relay can't write its log) leaves them in memory for a retry.
bool postLogBatch(const std::string &body, String &detail) {
  HTTPClient http;
  std::string url = person_report::buildLogUrl(g_cfg.serverHost, g_cfg.httpPort);
  http.begin(String(url.c_str()));
  http.setTimeout(g_cfg.httpTimeoutMs);
  http.addHeader("Content-Type", "application/json");
  http.addHeader("X-Api-Key", g_cfg.apiKey.c_str());
  int code = http.POST((uint8_t *)body.data(), body.size());
  detail = (code > 0) ? String("HTTP ") + code : http.errorToString(code);
  http.end();
  return code >= 200 && code < 300;
}

// One pass of the delivery task: ask the core whether a delivery is due, make the HTTP request if so
// (OUTSIDE the lock — it can be slow), and report the outcome.
void remoteLogPump() {
  uint32_t now = millis();
  bool wifiUp = WiFi.status() == WL_CONNECTED;
  std::string body;
  uint32_t lastSeq = 0;
  bool send;
  {
    RemoteLogLock lock;
    remoteLogInstance.tick(now, (int32_t)ESP.getFreeHeap(), wifiUp ? (int32_t)WiFi.RSSI() : 0);
    send = remoteLogInstance.prepareBatch(now, wifiUp, g_cfg.detectorId.c_str(), FW_BUILD, body, lastSeq);
  }
  if (!send) return;

  String detail;
  bool ok = postLogBatch(body, detail);

  uint8_t failed;
  bool gaveUp;
  {
    RemoteLogLock lock;
    remoteLogInstance.onSendResult(millis(), ok, lastSeq);
    failed = remoteLogInstance.failedAttempts();
    gaveUp = remoteLogInstance.uplinkState() == LogUplink::GaveUp;
  }
  if (ok) return;

  // Reported on the serial port ONLY: logging a logging failure through the same channel would feed itself.
  if (gaveUp) {
    Serial.printf("[log] giving up on remote logging after %u failed deliveries (%s) — serial only until the relay is reachable again\n",
                  (unsigned)failed, detail.c_str());
  } else {
    Serial.printf("[log] could not deliver log entries (%s) — delivery %u failed, retrying in %u s\n",
                  detail.c_str(), (unsigned)failed, (unsigned)g_cfg.logRetrySec);
  }
}

void remoteLogTask(void *) {
  for (;;) {
    vTaskDelay(pdMS_TO_TICKS(250));
    remoteLogPump();
  }
}

// Applies the log's real configuration. Call once, right after setupSettings(): from then on what is logged
// is queued for the relay (and delivered as soon as Wi-Fi and the task below are up).
void remoteLogConfigure() {
  remoteLogInstance.reconfigure(remoteLogConfigFor(true));
}

// Starts the delivery task. Called from startNetwork(), after the camera and the model have their memory.
// Pinned to core 0 (where the Wi-Fi stack runs) so it never competes with loop() on core 1. The stack
// size is STK_LOG_B (an Expert setting; the default is the 8192 the code always used).
void remoteLogStart() {
  remoteLogMutex = xSemaphoreCreateMutex();
  if (!remoteLogMutex) return;   // no mutex, no safe way to share: serial only
  xTaskCreatePinnedToCore(remoteLogTask, "remoteLog", g_cfg.stkLogBytes, nullptr, 1, nullptr, 0);
}

// The uplink to the relay just came up: if remote logging had been given up on, resume it.
void remoteLogRelayReachable() {
  bool resumed;
  {
    RemoteLogLock lock;
    resumed = remoteLogInstance.onRelayReachable();
  }
  if (resumed) RLOG_INFO("remote logging resumed — the relay is reachable again");
}
// ── end of remote logging glue ──────────────────────────────────────────


// ============================================================
// AI Thinker ESP32-CAM pin configuration
// ============================================================

// The pin map is a set of settings now (F-29 T5c): PIN_PWDN, PIN_RESET, PIN_XCLK, PIN_SIOD, PIN_SIOC,
// PIN_Y9..PIN_Y2, PIN_VSYNC, PIN_HREF, PIN_PCLK — loaded into g_cfg by setupSettings(), with the
// defaults being exactly the AI-Thinker wiring the #defines below used to hold:
//   PWDN 32   RESET -1  XCLK 0   SIOD 26  SIOC 27
//   Y9 35  Y8 34  Y7 39  Y6 36  Y5 21  Y4 19  Y3 18  Y2 5
//   VSYNC 25  HREF 23  PCLK 22
// initCamera() below reads them from g_cfg, so a rewired or different board can be re-mapped from
// the dashboard (Expert tier, a restart applies it) instead of by re-flashing.


// ============================================================
// Model parameters
// ============================================================

constexpr int IMAGE_WIDTH  = 96;
constexpr int IMAGE_HEIGHT = 96;
constexpr int IMAGE_CHANNELS = 1;
constexpr int IMAGE_SIZE =
    IMAGE_WIDTH * IMAGE_HEIGHT * IMAGE_CHANNELS;


// ============================================================
// TFLite Micro globals
// ============================================================

const tflite::Model *model = nullptr;

tflite::MicroInterpreter *interpreter = nullptr;

TfLiteTensor *input = nullptr;

uint8_t *tensor_arena = nullptr;


// ============================================================
// Detection state
// ============================================================

bool personDetected = false;


// ============================================================
// Scene gate (darkness + motion)
// ============================================================
//
// Every frame is sampled (every 10th pixel in both directions) for its average
// brightness and its change since the previous frame; the model only runs on
// frames that are bright enough and have seen motion lately — see scene_logic.h.

// The scene logic's picture size and the model's must be the same thing: the motion area settings
// (MOTION_X0..MOTION_Y1) are limited to the former and index the latter.
static_assert(IMAGE_WIDTH == person_scene::FRAME_SIZE && IMAGE_HEIGHT == person_scene::FRAME_SIZE,
              "scene_logic.h FRAME_SIZE must equal the model's input size");

person_scene::SceneSampler g_sampler(IMAGE_WIDTH, IMAGE_HEIGHT);
person_scene::SceneGate g_gate;

// The motion map's raster bytes (#169, MOTION_MAP): the per-cell change the sampler collects
// while it walks the picture. One reusable buffer, written by the detection loop (core 1) and
// copied under reportMutex into the snapshot the uplink task sends.
std::vector<uint8_t> g_motionMapCells;

// Hands the DARK_THRESH / MOTION_THRESH / MOTION_HOLD_S / MOTION_EMA_LEN / MOTION_EMA_PCT / MOTION_CLIP /
// DARK_HYST settings to the gate, the sensing raster's step (SAMPLE_STEP, #202) and the motion area
// (MOTION_X0 / Y0 / X1 / Y1) to the sampler.
void configureScene()
{
    person_scene::SceneConfig scene;
    scene.darkBelow = g_cfg.darkThreshold;
    scene.darkHysteresis = g_cfg.darkHysteresis;
    scene.motionAtLeast = g_cfg.motionThreshold;
    scene.holdMs = g_cfg.motionHoldSec * 1000UL;
    scene.motionEmaFrames = g_cfg.motionEmaLength;
    scene.motionEmaPercent = g_cfg.motionEmaPercent;
    scene.motionClipFactor = g_cfg.motionClipFactor;
    g_gate.configure(scene);

    // The raster's step first (#202): the motion area below is judged against the step in force -
    // an area that was usable at 10 can be too small for a coarser raster (the settings rule
    // refuses that set, this is the sampler's own second line of defence).
    if (!g_sampler.setStep(g_cfg.sceneSampleStep))
    {
        // Not reachable: the settings bounds keep the step at 1..96. The sampler keeps its step.
        RLOG_WARN("sensing raster step %d is not usable: keeping %d px", g_cfg.sceneSampleStep, g_sampler.cellStep());
    }
    if (!g_sampler.setMotionArea(g_cfg.motionArea))
    {
        // Not reachable: the settings rule refuses such an area. The sampler keeps the whole picture.
        RLOG_WARN("motion area %d,%d - %d,%d is not usable: watching the whole picture for motion",
                  g_cfg.motionArea.x0, g_cfg.motionArea.y0, g_cfg.motionArea.x1, g_cfg.motionArea.y1);
    }

    // The motion map's raster (#169): one byte per sample cell, sized once here so the
    // detection loop never allocates. analyze() would size it on demand too; this keeps
    // even the first mapped frame allocation-free.
    g_motionMapCells.assign(g_sampler.sampleCount(), 0);
}


// ============================================================
// Camera initialization
// ============================================================

// Power-cycles the OV2640 through its PWDN pin. ESP.restart() resets the ESP32 but NOT the camera
// module: the sensor keeps its supply and whatever state it was in, and the driver's probe can then
// fail with ESP_ERR_NOT_SUPPORTED ("Detected camera not supported") until the board is power-cycled by
// hand. Pulsing PWDN gives the sensor the clean start a cold boot would.
static void cameraPowerCycle()
{
    pinMode(g_cfg.pinPwdn, OUTPUT);
    digitalWrite(g_cfg.pinPwdn, HIGH);   // power down
    delay(100);
    digitalWrite(g_cfg.pinPwdn, LOW);    // power up
    delay(100);
}

static bool initCameraOnce()
{
    // Zero-initialize: camera_config_t has gained fields (sccb_i2c_port, fb_location, grab_mode, ...)
    // across esp32-camera versions, and a stack variable holds whatever the previous code left there.
    // That differs between a cold boot and a software restart - exactly "works after a power-cycle,
    // fails after a settings-change restart" (same fix as in ESP32_CAM_Recorder).
    camera_config_t config = {};

    config.ledc_channel = LEDC_CHANNEL_0;
    config.ledc_timer   = LEDC_TIMER_0;

    // The pin map (PIN_* settings): the AI-Thinker board's wiring by default.
    config.pin_d0 = g_cfg.pinY2;
    config.pin_d1 = g_cfg.pinY3;
    config.pin_d2 = g_cfg.pinY4;
    config.pin_d3 = g_cfg.pinY5;
    config.pin_d4 = g_cfg.pinY6;
    config.pin_d5 = g_cfg.pinY7;
    config.pin_d6 = g_cfg.pinY8;
    config.pin_d7 = g_cfg.pinY9;

    config.pin_xclk = g_cfg.pinXclk;
    config.pin_pclk = g_cfg.pinPclk;
    config.pin_vsync = g_cfg.pinVsync;
    config.pin_href = g_cfg.pinHref;

    config.pin_sccb_sda = g_cfg.pinSiod;
    config.pin_sccb_scl = g_cfg.pinSioc;

    config.pin_pwdn = g_cfg.pinPwdn;
    config.pin_reset = g_cfg.pinReset;

    // The picture the dashboard shows, and the numbers beside it, can only be as fast as the camera hands
    // over frames. 20 MHz is what the recorder runs its camera at; at 15 MHz the sensor itself was slower.
    // (CAM_XCLK_HZ, an Expert setting; the default is this value.)
    config.xclk_freq_hz = g_cfg.camXclkHz;

    // The v1.3.3 model expects 96x96 grayscale input.
    config.pixel_format = PIXFORMAT_GRAYSCALE;
    config.frame_size = FRAMESIZE_96X96;

    config.jpeg_quality = 12;

    // Two buffers (9 KB each) and always the NEWEST frame: with one buffer that is refilled only after
    // the loop has returned it, every frame that arrives while the loop is busy is lost and the rate
    // roughly halves (about 4.7 pictures a second was measured). The camera now keeps capturing on its
    // own and esp_camera_fb_get() returns the latest finished frame, never an old one.
    // (CAM_FB_COUNT, an Expert setting; the default is this value.)
    config.fb_count = g_cfg.camFbCount;
    config.fb_location = CAMERA_FB_IN_PSRAM;
    config.grab_mode = CAMERA_GRAB_LATEST;

    cameraPowerCycle();

    esp_err_t err = esp_camera_init(&config);

    if (err != ESP_OK)
    {
        esp_camera_deinit();   // release anything a half-done init took, so a retry starts clean

        RLOG_ERROR(
            "Camera init failed: 0x%x (%s)%s",
            (unsigned)err,
            esp_err_to_name(err),
            person_report::cameraErrorHint((int)err)
        );

        return false;
    }

    // Orientation: keep this identical to ESP32_CAM_Recorder, which leaves the sensor at its default
    // (no flip/mirror) and looks upright in this mounting. The person-detection model also expects
    // upright images. CAM_VFLIP / CAM_HMIRROR (1 = on) are settings, the same names as the recorder's,
    // so both boards of a camera are turned together (flip + mirror = 180-degree rotation).
    sensor_t *sensor = esp_camera_sensor_get();

    if (sensor)
    {
        sensor->set_vflip(sensor, g_cfg.camVflip ? 1 : 0);
        sensor->set_hmirror(sensor, g_cfg.camHmirror ? 1 : 0);
    }

    return true;
}

// A few attempts, each with a fresh power-cycle of the sensor, before the caller gives up and restarts.
// (CAM_INIT_TRIES, an Expert setting; the default is the 3 the code always used.)
bool initCamera()
{
    for (int attempt = 1; attempt <= g_cfg.camInitTries; attempt++)
    {
        if (initCameraOnce()) return true;

        if (attempt < g_cfg.camInitTries) RLOG_WARN("camera init attempt %d/%d failed - power-cycling the sensor and retrying", attempt, g_cfg.camInitTries);
    }

    return false;
}


// ============================================================
// TFLite Micro initialization
// ============================================================

bool initTFLite()
{
    // The tensor arena (100 KB) is the biggest user of internal RAM. Internal RAM is also what Wi-Fi, the
    // camera driver and the task stacks (16 KB network + 8 KB log) need, and there is not enough for all of
    // them - with the arena inside, the live view could not start. So the arena goes to PSRAM (slower
    // inference, but the board has 4 MB of it) and falls back to internal RAM only if there is no PSRAM.
    // Build with -DTENSOR_ARENA_IN_PSRAM=0 (or change the default below) to put it back in internal RAM.
#ifndef TENSOR_ARENA_IN_PSRAM
#define TENSOR_ARENA_IN_PSRAM 1
#endif

    tensor_arena = nullptr;

    if (TENSOR_ARENA_IN_PSRAM && psramFound())
    {
        tensor_arena = (uint8_t *)heap_caps_malloc(
            TENSOR_ARENA_SIZE,
            MALLOC_CAP_SPIRAM | MALLOC_CAP_8BIT
        );
    }

    if (!tensor_arena)
    {
        tensor_arena = (uint8_t *)heap_caps_malloc(
            TENSOR_ARENA_SIZE,
            MALLOC_CAP_INTERNAL | MALLOC_CAP_8BIT
        );
    }

    if (!tensor_arena)
    {
        RLOG_ERROR(
            "Could not allocate the %d byte tensor arena - the largest free internal block is only %u bytes",
            TENSOR_ARENA_SIZE,
            (unsigned)heap_caps_get_largest_free_block(MALLOC_CAP_INTERNAL | MALLOC_CAP_8BIT)
        );

        return false;
    }

    RLOG_INFO(
        "tensor arena: %d bytes in %s",
        TENSOR_ARENA_SIZE,
        esp_ptr_external_ram(tensor_arena) ? "PSRAM" : "internal RAM"
    );

#if PRINT_STARTUP_INFO
    Serial.printf(
        "Tensor arena: %d bytes\n",
        TENSOR_ARENA_SIZE
    );
#endif


    // --------------------------------------------------------
    // Load model
    // --------------------------------------------------------

    model = tflite::GetModel(
        g_person_detect_model_data
    );

    if (model->version() != TFLITE_SCHEMA_VERSION)
    {
        RLOG_ERROR(
            "Model schema version %d, expected %d - the model does not match the TFLite library",
            (int)model->version(),
            TFLITE_SCHEMA_VERSION
        );

        return false;
    }


    // --------------------------------------------------------
    // Register only the operators required by this model.
    //
    // These are the same five operators used by Espressif's
    // v1.3.3 person-detection example.
    // --------------------------------------------------------

    static tflite::MicroMutableOpResolver<5> resolver;

    resolver.AddAveragePool2D();
    resolver.AddConv2D();
    resolver.AddDepthwiseConv2D();
    resolver.AddReshape();
    resolver.AddSoftmax();


    // --------------------------------------------------------
    // Create interpreter
    // --------------------------------------------------------

    static tflite::MicroInterpreter static_interpreter(
        model,
        resolver,
        tensor_arena,
        TENSOR_ARENA_SIZE
    );

    interpreter = &static_interpreter;


    // --------------------------------------------------------
    // Allocate model tensors
    // --------------------------------------------------------

    if (interpreter->AllocateTensors() != kTfLiteOk)
    {
        RLOG_ERROR(
            "AllocateTensors() failed - the %d byte tensor arena is too small for the model",
            TENSOR_ARENA_SIZE
        );

        return false;
    }


    // --------------------------------------------------------
    // Get model input
    // --------------------------------------------------------

    input = interpreter->input(0);

#if PRINT_STARTUP_INFO
    Serial.printf(
        "Model input: %d x %d x %d\n",
        input->dims->data[1],
        input->dims->data[2],
        input->dims->data[3]
    );
#endif

    return true;
}


// ── Relay settings link ─────────────────────────────────────────────────
// The Wi-Fi and HTTP half of "ask the relay for the settings this board is
// missing" (see RemoteFill in settings_logic.h, which makes every decision; this
// only joins Wi-Fi and makes one request). It reads what it needs straight from
// flash, because g_cfg can't be loaded yet — that is the whole situation. It runs
// before the camera and the live view start, so nothing else competes
// for the radio or the heap. It needs real Wi-Fi, so the desktop tests don't run
// it; the settings glue below is tested against a fake of this class.
class RelaySettingsLink : public esp32cam_settings::IRemoteLink {
public:
  RelaySettingsLink(esp32cam_settings::ISettingsStore& store, const char* type, const char* idKey)
      : store_(store), type_(type), idKey_(idKey) {}

  void startConnecting() override {
    std::vector<esp32cam_settings::WifiNet> nets;
    std::string err;
    esp32cam_settings::parseWifiList(store_.get("WIFI"), nets, err);
    WiFi.mode(WIFI_STA);
    for (size_t i = 0; i < nets.size(); i++) multi_.addAP(nets[i].ssid.c_str(), nets[i].pass.c_str());
  }

  bool online() override { return multi_.run(4000) == WL_CONNECTED; }

  esp32cam_settings::FetchResult fetch(const std::string& needKeys, std::string& line) override {
    // Every value read here was checked by RemoteFill (remoteFillPossible) before it started.
    std::string url = "http://" + store_.get("SERVER_HOST") + ":" + store_.get("HTTP_PORT") +
                      "/device-settings/" + type_ + "/" + store_.get(idKey_) + "?need=" + needKeys;
    HTTPClient http;
    http.begin(String(url.c_str()));
    // The boot's recovery path, before the settings (and so HTTP_TMO_MS) can be loaded: g_cfg still
    // holds its member defaults, which are the values the sketch used before the settings existed.
    http.setTimeout(g_cfg.httpTimeoutMs);
    http.addHeader("X-Api-Key", store_.get("API_KEY").c_str());
    int code = http.GET();
    esp32cam_settings::FetchResult result = esp32cam_settings::FetchResult::Failed;
    if (code == 200) {
      line = http.getString().c_str();
      result = esp32cam_settings::FetchResult::Got;
    } else if (code == 404) {
      result = esp32cam_settings::FetchResult::NothingStaged;   // nothing staged on the relay (yet)
    }
    http.end();
    return result;
  }

private:
  esp32cam_settings::ISettingsStore& store_;
  std::string type_;
  std::string idKey_;
  WiFiMulti multi_;   // its own: the sketch's global one is for the camera's normal connection
};

// ── Settings glue ───────────────────────────────────────────────────────
// Connects the settings engine (settings_logic.h) to the real flash storage and
// the real serial port, and runs the start-up conversation. All the decisions —
// what is missing, what is valid, what to print, the 5 s window — are made in
// settings_logic.h and unit-tested there; this block only supplies the flash,
// the serial port and the clock, and is itself tested against fakes of them
// (tests/cpp/test_person_settings_glue.cpp compiles this very block).
using esp32cam_settings::BootConfigFlow;
using esp32cam_settings::IConsole;
using esp32cam_settings::ISettingsStore;
using esp32cam_settings::PERSON_SCHEMA;
using esp32cam_settings::RemoteFill;
using esp32cam_settings::loadPersonSettings;
using esp32cam_settings::personRemotePrerequisites;
using esp32cam_setup::ArduinoSetupHardware;
using esp32cam_setup::SetupBoot;
using esp32cam_setup::SetupOptions;
using esp32cam_setup::SetupStep;

// How long boot waits for a "y" (change settings?) before starting normally, and how long a board that
// is MISSING settings (typically after a firmware update added one) may take to join Wi-Fi and wait for
// the relay to supply them (RemoteFill) — settings since F-29 (BOOT_SER_WIN_MS, BOOT_WIFI_MS,
// BOOT_RELAY_MS, BOOT_POLL_MS), read in setupSettings() with these old values as their defaults.
const char* const SETTINGS_NAMESPACE = "espcam";   // flash (NVS) namespace the settings live in
const char* const BOARD_TYPE = "detector";         // the relay's word for this board; also names its setup WiFi

// The settings in flash, via the core's Preferences library (NVS). Survives
// uploading a new sketch; wiped by "Erase All Flash Before Sketch Upload".
class PreferencesStore : public ISettingsStore {
public:
  PreferencesStore() : ok_(prefs_.begin(SETTINGS_NAMESPACE, false)) {}
  ~PreferencesStore() { prefs_.end(); }
  bool ok() const { return ok_; }

  bool has(const std::string& key) override { return prefs_.isKey(key.c_str()); }
  std::string get(const std::string& key) override {
    String v = prefs_.getString(key.c_str(), "");
    return std::string(v.c_str());
  }
  bool set(const std::string& key, const std::string& value) override {
    return prefs_.putString(key.c_str(), value.c_str()) == value.size();
  }
  void clearAll() override { prefs_.clear(); }

private:
  Preferences prefs_;
  bool ok_;
};

// The serial port: bytes in without waiting, lines out.
class SerialConsole : public IConsole {
public:
  int read() override { return Serial.available() > 0 ? Serial.read() : -1; }
  void println(const std::string& line) override { Serial.println(line.c_str()); }
};

void restartBoard() {
  Serial.flush();
  delay(500);
  ESP.restart();   // does not return
}

// ── The serial port's own settings (SER_BAUD, SER_RXBUF_B) ─────────────
// These two are settings like every other (Hardware & internals, Expert tier, Apply::Reboot), but the
// boot conversation itself needs the serial port, so they are read straight from flash BEFORE the
// settings engine runs. A stored value is used while it is valid; otherwise — absent, damaged, or the
// flash unreadable — the key's default is used, which is exactly what the sketch did before the value
// became a setting. Whatever is wrong here is reported by the settings conversation right after (it
// refuses to run on a stored value it cannot accept).
// Both are static, and the parameter type is written out in full: Arduino generates a prototype at
// the top of the sketch, where the file's `using esp32cam_settings::ISettingsStore` has not happened
// yet — the qualified name is the only spelling that compiles there.
static long long earlySerialSetting(esp32cam_settings::ISettingsStore& flash, const char* key) {
  const esp32cam_settings::KeyMeta* meta = esp32cam_settings::findMeta(PERSON_SCHEMA.meta, PERSON_SCHEMA.metaCount, key);
  if (!meta || !meta->defaultValue) return 0;   // only defaulted keys are read here
  const esp32cam_settings::KeyDef* def = esp32cam_settings::findKey(PERSON_SCHEMA, key);
  if (!def) return 0;
  std::string value = meta->defaultValue;
  if (flash.has(key)) {
    std::string stored = flash.get(key);
    std::string err;
    if (esp32cam_settings::validateStored(*def, stored, err)) value = stored;
  }
  long long v = 0;
  esp32cam_settings::parseInt(value, v);
  return v;
}

// Opens the flash alone, reads the serial port's two settings and configures the port with them.
// Call once, before Serial.begin().
static void earlySerialSetup() {
  PreferencesStore store;
  Serial.setRxBufferSize(static_cast<size_t>(earlySerialSetting(store, "SER_RXBUF_B")));
  Serial.begin(static_cast<unsigned long>(earlySerialSetting(store, "SER_BAUD")));
}

// Shows the settings, asks for any that are missing (or lets the user change
// them within the 5 s window), then loads them into g_cfg. If settings were
// changed the board restarts instead of returning, so the new values start clean.
//
// A board that cannot reach the relay (a blank one), or whose SETUP_MODE switch was turned on from the
// dashboard, also opens its OWN setup WiFi and waits there, with no timeout, until someone saves the
// form or leaves setup mode (all of it in setup_boot.h, unit-tested). A board that is neither is left
// exactly as it was: `setupBoot` then does nothing at all. The camera and the model are not started yet
// at this point, so a detector in setup is offline, like a recorder.
void setupSettings() {
  PreferencesStore store;
  SerialConsole console;
  if (!store.ok()) {
    Serial.println("WARNING: the flash settings storage could not be opened - settings can't be read or saved.");
  }

  // The boot conversation's waits and the setup WiFi's tuning are settings (BOOT_*, SETUP_*), read
  // through the defaults view: a board that stored nothing — or whose flash could not be opened —
  // gets the values the sketch used before they were settings.
  esp32cam_settings::DefaultingStore defaults(store, PERSON_SCHEMA.meta, PERSON_SCHEMA.metaCount);
  const uint32_t serialWindowMs = (uint32_t)esp32cam_settings::storedInt(defaults, "BOOT_SER_WIN_MS");
  const uint32_t wifiConnectMs  = (uint32_t)esp32cam_settings::storedInt(defaults, "BOOT_WIFI_MS");
  const uint32_t relayWindowMs  = (uint32_t)esp32cam_settings::storedInt(defaults, "BOOT_RELAY_MS");
  const uint32_t relayPollMs    = (uint32_t)esp32cam_settings::storedInt(defaults, "BOOT_POLL_MS");

  // The setup WiFi's retry, grace, channel, station count and request timeout (SETUP_RETRY_MS,
  // SETUP_GRACE_MS, SETUP_AP_CHAN, SETUP_MAX_STA, SETUP_RQ_TMO_MS); SetupOptions' member defaults are
  // the same values, so this only overrides what the board has stored.
  SetupOptions setupOpts;
  setupOpts.retryMs = (uint32_t)esp32cam_settings::storedInt(defaults, "SETUP_RETRY_MS");
  setupOpts.graceMs = (uint32_t)esp32cam_settings::storedInt(defaults, "SETUP_GRACE_MS");
  setupOpts.net.apChannel = (int)esp32cam_settings::storedInt(defaults, "SETUP_AP_CHAN");
  setupOpts.net.apMaxStations = (int)esp32cam_settings::storedInt(defaults, "SETUP_MAX_STA");
  setupOpts.net.requestTimeoutMs = (uint32_t)esp32cam_settings::storedInt(defaults, "SETUP_RQ_TMO_MS");

  ArduinoSetupHardware setupHardware;
  SetupBoot setupBoot(PERSON_SCHEMA, store, personRemotePrerequisites(), BOARD_TYPE, setupHardware, setupOpts);
  if (setupBoot.armed()) {
    // Configured, so there is nothing to ask on the serial port: serve the setup WiFi until the owner is done.
    while (setupBoot.step(millis()) == SetupStep::Running) delay(5);
    setupBoot.stop();
    restartBoard();
    return;
  }

  BootConfigFlow flow(PERSON_SCHEMA, store, console, serialWindowMs);
  // Missing settings can also come from the relay (staged there by the operator), so a firmware
  // update that needs one more setting doesn't need a USB cable. Only gaps are ever filled, and
  // only if nobody types: see RemoteFill in settings_logic.h.
  RelaySettingsLink link(store, BOARD_TYPE, "DETECTOR_ID");
  RemoteFill remote(PERSON_SCHEMA, store, link, console, personRemotePrerequisites(),
                    wifiConnectMs, relayWindowMs, relayPollMs);
  flow.attachRemote(&remote, serialWindowMs);
  BootConfigFlow::Status status;
  while ((status = flow.step(millis())) == BootConfigFlow::Running) {
    // A blank board has its setup WiFi open while the serial prompt keeps working: whichever is used first wins.
    if (setupBoot.step(millis()) == SetupStep::Restart) {
      restartBoard();
      return;
    }
    delay(5);
  }
  setupBoot.stop();   // the serial conversation was first (or the board was not in setup): the setup WiFi is not needed

  if (status == BootConfigFlow::Restart) {
    restartBoard();
    return;
  }

  std::string err;
  if (!loadPersonSettings(store, g_cfg, err)) {
    // Not reachable after the conversation above (it only lets the boot go on
    // when everything is valid), but the detector must never run on bad settings.
    Serial.printf("The stored settings can't be used (%s). Restarting so they can be fixed...\n", err.c_str());
    restartBoard();
  }
}
// ── end of settings glue ────────────────────────────────────────────────

// ── Settings changed from the dashboard ─────────────────────────────────
// The dashboard's CALIBRATE page queues a change on the relay (DARK_THRESH, MOTION_THRESH,
// DETECT_THRESH ...); this asks for it every half minute (from the network task), stores it, reports
// back and restarts so the new values start clean. Every rule - all or nothing, the settings that
// connect the board to the relay stay serial-only - is in settings_logic.h (unit-tested);
// settings_sync.h is only the HTTP part. Names only in the log: values can be passwords.
#include "settings_sync.h"

static PreferencesStore* g_syncStore = nullptr;
static SettingsSync* g_sync = nullptr;

void settingsSyncTick() {
  if (!g_cfg.syncEnabled) return;   // SYNC_ENABLED=0: the dashboard can not reconfigure this board (serial only)
  if (!g_sync) {   // created on first use, in the task that uses it, with the SYNC_* settings' schedule
    g_syncStore = new PreferencesStore();
    g_sync = new SettingsSync(esp32cam_settings::PERSON_SCHEMA, *g_syncStore, "detector",
                              esp32cam_settings::personLockedKeys(), g_cfg.syncFirstSec, g_cfg.syncCheckSec);
  }
  if (g_sync->tick(g_cfg.serverHost, g_cfg.httpPort, g_cfg.apiKey, g_cfg.detectorId)) {
    if (g_sync->rebootRequested()) RLOG_INFO("restart requested from the dashboard - restarting");
    else RLOG_INFO("settings changed from the dashboard (%s) - restarting to apply them", g_sync->changedNames().c_str());
    restartBoard();
  }
}
// ── end of settings changed from the dashboard ──────────────────────────

// ── Finding the relay again ─────────────────────────────────────────────
// When the uplink has been down for RELAY_DOWN_MS (the router gave the Pi another address), look for
// the relay on the network, store the address it answers from as SERVER_HOST and restart.
// Decisions: relay_find_logic.h (unit-tested); the UDP and flash calls: relay_find.h.
#define RELAY_FIND_INFO(...) RLOG_INFO(__VA_ARGS__)
#define RELAY_FIND_WARN(...) RLOG_WARN(__VA_ARGS__)
#include "relay_find.h"
#include "relay_health.h"

RelayHealth g_relayHealth;   // when the relay was last CONFIRMED alive (set by WifiUplinkEnv, read by relayFindTick)
static PreferencesStore* g_findStore = nullptr;
static RelayFind* g_find = nullptr;

void relayFindTick() {
  if (!g_cfg.relayFindEnabled) return;   // RF_ENABLED=0: SERVER_HOST stays whatever it is (serial only)
  if (!g_find) {   // created on first use, in the task that uses it, with the RF_* settings' port and timings
    g_findStore = new PreferencesStore();
    g_find = new RelayFind(*g_findStore, g_cfg.relayFindPort,
                           g_cfg.relayFindFirstSec * 1000UL, g_cfg.relayFindOkSec * 1000UL,
                           g_cfg.relayFindRetryMinSec * 1000UL, g_cfg.relayFindRetryMaxSec * 1000UL);
  }
  if (g_find->tick(g_cfg.serverHost, g_cfg.apiKey, g_relayHealth.isDown(millis(), g_cfg.relayDownMs))) restartBoard();
}
// ── end of finding the relay again ──────────────────────────────────────

// Which Arduino-ESP32 core and ESP-IDF built this firmware — the first thing to
// know when something behaves differently from another board.
void printCoreVersion() {
#ifdef ESP_ARDUINO_VERSION_MAJOR
  Serial.printf("Arduino-ESP32 core %d.%d.%d, ESP-IDF %s\n", ESP_ARDUINO_VERSION_MAJOR,
                ESP_ARDUINO_VERSION_MINOR, ESP_ARDUINO_VERSION_PATCH, ESP.getSdkVersion());
#else
  Serial.printf("Arduino-ESP32 core 1.x (very old), ESP-IDF %s\n", ESP.getSdkVersion());
#endif
}


// ============================================================
// Internal-RAM diagnostics and early Wi-Fi bring-up
// ============================================================

// The Wi-Fi driver needs ~50-70 KB of INTERNAL RAM (some of it DMA-capable) to initialise. The camera
// driver, the tensor arena and the task stacks all draw from the same pool, so Wi-Fi must get its share
// FIRST. This line shows where the internal RAM goes.
static void logInternalHeap(const char *stage)
{
    RLOG_INFO(
        "internal RAM after %s: free %u, largest block %u, lowest ever %u",
        stage,
        (unsigned)heap_caps_get_free_size(MALLOC_CAP_INTERNAL | MALLOC_CAP_8BIT),
        (unsigned)heap_caps_get_largest_free_block(MALLOC_CAP_INTERNAL | MALLOC_CAP_8BIT),
        (unsigned)heap_caps_get_minimum_free_size(MALLOC_CAP_INTERNAL | MALLOC_CAP_8BIT)
    );
}

// Brings the Wi-Fi driver up before the camera and the model take their memory. Only the driver is
// initialised here; connecting is still done by the network task. Returns false if the driver could not
// start (the network task retries later, with a back-off).
static bool earlyWifiInit()
{
    if (!WiFi.mode(WIFI_STA))
    {
        RLOG_ERROR("Wi-Fi driver could not start even before the camera - internal RAM is too low");
        return false;
    }

    WiFi.setSleep(false);   // modem-sleep adds latency to every request

    return true;
}


// ============================================================
// Wi-Fi and the uplink to the relay
// ============================================================
//
// Everything network-related runs in background tasks on core 0 (where the Wi-Fi stack lives); the
// detection loop on core 1 only ever calls the three report*() hooks below, none of which waits for
// long. So a missing network, a slow link or an unreachable relay cannot delay a detection.
//
// The network task:
//   1. keeps Wi-Fi connected, choosing among the WIFI setting's networks (as the recorder does), and
//      says in the log when it connects, when it is lost and for how long;
//   2. keeps the UPLINK to the relay up and sends on it, several times a second, the 96x96 picture and
//      the readings (brightness, motion, person score, thresholds, alarm pin level). The detector
//      connects OUT, so it can sit behind a NAT router; the relay hands the picture to the dashboard.
//      All the decisions, and EVERY failure message, live in report_logic.h (UplinkSession: unit-tested
//      against a fake socket, and run against the real relay by tests/e2e/test_detector_firmware_e2e.js);
//      WifiUplinkEnv below only supplies the socket, the JPEG encoder and the snapshot;
//   3. checks for a firmware update (does nothing unless one is due);
//   4. writes a status line to the relay's log every ANN_HEARTBEAT seconds.
// The remoteLog task (see the remote logging glue above) delivers the log entries to the relay.

WiFiMulti wifiMulti;

// ── The detection loop's snapshot ────────────────────────────
// The loop drops its latest readings and frame here (three tiny functions, none of which waits for
// long); the network task takes them from here to send. Created in startNetwork(); until then, and
// with the live view off, the hooks do nothing.

person_report::Snapshot reportSnap;           // guarded by reportMutex
uint8_t *reportFrame = nullptr;               // the frame that belongs to reportSnap
SemaphoreHandle_t reportMutex = nullptr;

// Called by the detection loop for every good frame. `mapCells` (optional, #169) carries the
// motion map's raster bytes while the MOTION_MAP setting is on and the frame has a previous
// picture to differ from; null leaves the snapshot's map invalid, so nothing extra goes on the wire.
void reportSceneFrame(const uint8_t *gray, int brightness, uint32_t motion, uint32_t motionLimit, person_scene::SceneState state, const std::vector<uint8_t> *mapCells = nullptr)
{
    if (!reportMutex || !reportFrame || xSemaphoreTake(reportMutex, pdMS_TO_TICKS(2)) != pdTRUE)
    {
        return;
    }

    memcpy(reportFrame, gray, IMAGE_SIZE);
    reportSnap.valid = true;
    reportSnap.seq++;
    reportSnap.brightness = brightness;
    reportSnap.motion = motion;
    reportSnap.motionLimit = motionLimit;
    reportSnap.gate = person_report::gateFor(state, g_cfg.darkThreshold, g_cfg.motionThreshold);
    reportSnap.detected = personDetected;
    reportSnap.map.valid = mapCells != nullptr &&
                           static_cast<size_t>(g_sampler.cellCols()) * static_cast<size_t>(g_sampler.cellRows()) == mapCells->size();
    if (reportSnap.map.valid)
    {
        reportSnap.map.step = g_sampler.cellStep();
        reportSnap.map.cols = g_sampler.cellCols();
        reportSnap.map.rows = g_sampler.cellRows();
        reportSnap.map.cells = *mapCells;
    }
    xSemaphoreGive(reportMutex);
}

// Called after every inference.
void reportScore(float score)
{
    if (!reportMutex || xSemaphoreTake(reportMutex, pdMS_TO_TICKS(2)) != pdTRUE)
    {
        return;
    }

    reportSnap.hasScore = true;
    reportSnap.score = score;
    reportSnap.scoreAtMs = millis();
    xSemaphoreGive(reportMutex);
}

// Called whenever the alarm GPIO changes.
void reportPersonState(bool detected)
{
    if (reportMutex && xSemaphoreTake(reportMutex, pdMS_TO_TICKS(2)) == pdTRUE)
    {
        reportSnap.detected = detected;
        xSemaphoreGive(reportMutex);
    }

    // The relay's log keeps when the alarm line moved — what you want to know the morning after.
    RLOG_INFO("alarm line GPIO %d %s", g_cfg.personGpio, detected ? "HIGH: person detected" : "LOW: clear");
}

// ── Firmware update ─────────────────────────────────────────
// Over-the-air updates, server-driven: the network task asks the relay every minute or so which
// firmware is current and, when it differs from FW_GIT, downloads it, flashes it and restarts. What it
// decides: ota_logic.h (unit-tested); the HTTP and flash calls: ota.h. Its messages go to the remote
// log, so the relay's log file shows each step. The timing and the response bounds are the OTA_*
// settings (read when the updater is built below); the check only runs while OTA_ENABLED=1.
#define OTA_INFO(...) RLOG_INFO(__VA_ARGS__)
#define OTA_WARN(...) RLOG_WARN(__VA_ARGS__)
#include "ota.h"

// Built on first use, in the network task (after the settings are loaded), so its timing and bounds
// come from the OTA_* settings; the defaults (esp32cam_ota::defaultTiming() / defaultOtaLimits()) hold
// the values the sketch hard-coded before F-29. A board with OTA_ENABLED=0 never gets this far, and no
// check resurrects the update behind the setting's back.
static OtaUpdater* g_ota = nullptr;

static void otaTick()
{
    if (!g_cfg.otaEnabled) return;

    if (!g_ota)
    {
        esp32cam_ota::OtaTiming timing = esp32cam_ota::defaultTiming();
        timing.checkMs = g_cfg.otaCheckSec * 1000UL;
        timing.retryMs = g_cfg.otaRetrySec * 1000UL;

        esp32cam_ota::OtaLimits limits = esp32cam_ota::defaultOtaLimits();
        limits.versionReplyMaxBytes = g_cfg.otaVerMaxBytes;
        limits.firmwareMinBytes = g_cfg.otaFwMinBytes;
        limits.firmwareMaxBytes = g_cfg.otaFwMaxBytes;
        limits.versionReplyIdleMs = g_cfg.otaVerIdleMs;
        limits.downloadIdleMs = g_cfg.otaDlIdleMs;

        g_ota = new OtaUpdater("detector", timing, limits);
    }

    g_ota->tick(g_cfg.serverHost, g_cfg.httpPort, g_cfg.apiKey, g_cfg.detectorId);
}

// ── Uplink glue ─────────────────────────────────────────────
// What UplinkSession (report_logic.h) needs from the board: a socket, the JPEG encoder, the detection
// loop's snapshot, the board's address and signal, and the log.
class WifiUplinkEnv : public person_report::IUplinkEnv
{
public:
    uint32_t nowMs() override
    {
        return millis();
    }

    // Opens the TCP connection, telling a DNS failure from a connect failure (they have different cures).
    bool open(const std::string &host, int port, uint32_t timeoutMs, std::string &why) override
    {
        client_.stop();

        IPAddress ip;

        if (!WiFi.hostByName(host.c_str(), ip))
        {
            why = "cannot resolve '" + host + "' (DNS) - put the relay's IP address in SERVER_HOST";

            return false;
        }

        if (!client_.connect(ip, (uint16_t)port, (int32_t)timeoutMs))
        {
            char buf[120];

            snprintf(
                buf, sizeof(buf),
                "TCP connect failed - relay down, wrong SERVER_HOST/HTTP_PORT, or a firewall (Wi-Fi %d dBm)",
                (int)WiFi.RSSI()
            );

            why = buf;

            return false;
        }

        client_.setNoDelay(true);   // small messages, several a second: don't hold them back to fill a packet
        // g_relayHealth is NOT confirmed here: a bare TCP connect is no proof the peer is the relay.
        // relayReachable() (called by the uplink session after a 101) and the poll (HTTP 200) confirm
        // the relay. Setting it on connect alone meant a wrong host that accepted TCP on :8080 (a
        // router returning 404) kept relayDown from ever going true, so relay-find never ran.

        return true;
    }

    // Open while the relay has not closed its end. WiFiClient::connected() cannot say: it counts an
    // orderly close (a FIN) as still connected, and only a failed write shows it. So look at the socket
    // itself: a peek that returns 0 IS a close — which is how a relay that refuses and hangs up, or one
    // that is restarted, is noticed at once instead of two messages later.
    bool isOpen() override
    {
        if (!client_.connected())
        {
            return false;
        }

        int fd = client_.fd();

        if (fd < 0)
        {
            return false;
        }

        uint8_t c;
        int n = recv(fd, &c, 1, MSG_PEEK | MSG_DONTWAIT);

        if (n > 0)
        {
            return true;    // something is waiting to be read: still open (as connected() counts it)
        }

        if (n == 0)
        {
            return false;   // orderly close by the relay
        }

        bool open = errno == EWOULDBLOCK || errno == EAGAIN;   // nothing to read yet = open; anything else = broken

        if (open)
        {
            // not confirmed here either: the uplink session calls isOpen() during the
            // handshake (right after receiving a 404), and a wrong host that keeps the
            // connection open must not reset the relay-down timer.
        }

        return open;
    }

    // Writes everything or reports how far it got. A relay that accepts nothing for stallMs is given up
    // on (STREAM_WR_TMO_S) — as in the recorder's push connection.
    size_t send(const uint8_t *data, size_t len, uint32_t stallMs) override
    {
        size_t total = 0;
        uint32_t lastProgress = millis();

        while (total < len)
        {
            if (!client_.connected())
            {
                break;
            }

            size_t n = client_.write(data + total, len - total);

            if (n > 0)
            {
                total += n;
                lastProgress = millis();
            }
            else if ((uint32_t)(millis() - lastProgress) >= stallMs)
            {
                break;
            }
            else
            {
                delay(2);
            }
        }

        return total;
    }

    size_t receive(uint8_t *buf, size_t cap) override
    {
        int available = client_.available();

        if (available <= 0)
        {
            return 0;
        }

        int n = client_.read(buf, (size_t)available < cap ? (size_t)available : cap);

        return n > 0 ? (size_t)n : 0;
    }

    void close() override
    {
        client_.stop();
    }

    // The detection loop's latest readings and frame. The frame is copied only when it is a new one.
    bool takeSnapshot(person_report::Snapshot &snap, uint8_t *frame, uint32_t haveSeq) override
    {
        if (!reportMutex || !reportFrame || xSemaphoreTake(reportMutex, pdMS_TO_TICKS(20)) != pdTRUE)
        {
            return false;
        }

        bool valid = reportSnap.valid;

        if (valid)
        {
            snap = reportSnap;

            if (snap.seq != haveSeq)
            {
                memcpy(frame, reportFrame, IMAGE_SIZE);
            }
        }

        xSemaphoreGive(reportMutex);

        return valid;
    }

    bool encodeJpeg(const uint8_t *gray, std::string &jpeg) override
    {
        uint8_t *buf = nullptr;
        size_t len = 0;

        bool ok = fmt2jpg(
            (uint8_t *)gray, IMAGE_SIZE, IMAGE_WIDTH, IMAGE_HEIGHT, PIXFORMAT_GRAYSCALE,
            g_cfg.streamJpegQuality, &buf, &len
        );

        if (ok && buf && len > 0)
        {
            jpeg.assign((const char *)buf, len);
        }

        if (buf)
        {
            free(buf);
        }

        return ok && len > 0;
    }

    person_report::Telemetry telemetry() override
    {
        person_report::Telemetry t;

        t.ip = WiFi.localIP().toString().c_str();
        t.ssid = WiFi.SSID().c_str();
        t.rssi = WiFi.RSSI();
        t.heap = ESP.getFreeHeap();

        return t;
    }

    // The session's messages go to the log (serial + the relay's file). "%s" keeps a '%' in a message
    // from being read as a format.
    void log(person_report::Level level, const std::string &message) override
    {
        switch (level)
        {
        case person_report::Level::Debug:
            RLOG_DEBUG("%s", message.c_str());
            break;
        case person_report::Level::Info:
            RLOG_INFO("%s", message.c_str());
            break;
        case person_report::Level::Warn:
            RLOG_WARN("%s", message.c_str());
            break;
        case person_report::Level::Error:
        default:
            RLOG_ERROR("%s", message.c_str());
            break;
        }
    }

    void relayReachable() override
    {
        g_relayHealth.confirm(millis());   // the uplink handshake succeeded (101): the relay is confirmed
        remoteLogRelayReachable();
    }

private:
    WiFiClient client_;
};

// What the Wi-Fi is doing, once per event instead of once per pass.
// (review ARD-M1): the SSID is Personally Identifiable Information — it
// identifies the household — so it is masked before it goes into the remote
// log (the relay's logs/camera.log on the Pi). Uses only c_str() and C-string
// ops so the desktop glue tests (which compile this section against a fake
// String class that has only c_str()) still build.
String maskedSsid() {
  const char* s = WiFi.SSID().c_str();
  size_t len = strlen(s);
  if (len <= 4) return String("****");
  char buf[80];
  snprintf(buf, sizeof(buf), "%.2s***%s", s, s + len - 2);
  return String(buf);
}
void logWifi(const person_report::WifiEvent &ev)
{
    using person_report::WifiEvent;

    switch (ev.kind)
    {
    case WifiEvent::Connected:
        RLOG_INFO(
            "Wi-Fi connected to '%s', IP %s, %d dBm",
            maskedSsid().c_str(), WiFi.localIP().toString().c_str(), (int)WiFi.RSSI()
        );
        break;
    case WifiEvent::Reconnected:
        RLOG_INFO(
            "Wi-Fi back on '%s', IP %s, %d dBm (it was down for %s)",
            maskedSsid().c_str(), WiFi.localIP().toString().c_str(), (int)WiFi.RSSI(),
            person_report::formatDuration(ev.downForMs).c_str()
        );
        break;
    case WifiEvent::Lost:
        RLOG_WARN("Wi-Fi connection lost - reconnecting");
        break;
    case WifiEvent::StillDown:
        // The same words every time, so the log collapses the repeats; the status says what is wrong.
        RLOG_WARN("Wi-Fi still not connected: %s", person_report::wifiStatusName((int)WiFi.status()));
        break;
    default:
        break;
    }
}

// The periodic status: where the board is, how it is doing, how the link is. Two short lines (the log
// keeps 160 bytes per message).
void logHeartbeat(person_report::UplinkSession &session)
{
    RLOG_INFO(
        "heartbeat: Wi-Fi '%s', IP %s, %d dBm, up %s, free heap %u (lowest %u)",
        maskedSsid().c_str(), WiFi.localIP().toString().c_str(), (int)WiFi.RSSI(),
        person_report::formatDuration(millis()).c_str(),
        (unsigned)ESP.getFreeHeap(), (unsigned)ESP.getMinFreeHeap()
    );

    RLOG_INFO("heartbeat: %s", session.describe().c_str());

    // JPEG encoding, the HTTP calls of the firmware update and the uplink all run on this task's stack.
    unsigned left = (unsigned)uxTaskGetStackHighWaterMark(nullptr);

    if (left < 1024)
    {
        RLOG_WARN("the network task has only %u bytes of stack left at its worst - raise its size in startNetwork()", left);
    }
}
// ── end of uplink glue ──────────────────────────────────────

// ── The task ────────────────────────────────────────────────

// Says what one view poll's outcome means, when it is worth saying: ViewPollWatch collapses an outage
// into the first line, a repeat every few minutes and the recovery (report_logic.h, F-33). Before this,
// a refused or unanswered poll — the one thing that keeps a resting detector from ever hearing a WATCH
// ask — was retried in silence, and a board that could not check in looked exactly like a gone one.
void noteViewPoll(person_report::ViewPollWatch &watch, uint32_t now, bool ok, int code, const std::string &detail)
{
    person_report::ViewPollEvent ev = watch.update(now, ok, code);

    if (ev.kind == person_report::ViewPollEvent::None)
    {
        return;
    }

    const std::string line = person_report::describeViewPollEvent(ev, g_cfg.serverHost, g_cfg.httpPort, detail);

    if (person_report::viewPollEventLevel(ev) == person_report::Level::Info)
    {
        RLOG_INFO("%s", line.c_str());
    }
    else
    {
        RLOG_WARN("%s", line.c_str());
    }
}

// Asks the relay whether somebody wants the live view (GET /detector/<id>/view) and tells the gate what
// came back. 404 = an older relay without the switch: the gate then streams always (the old behaviour).
// Every other failure is said out loud once (and every few minutes while it lasts) — see noteViewPoll.
void pollViewSwitch(person_report::ViewGate &gate, person_report::ViewPollWatch &watch)
{
    HTTPClient http;
    // The poll also tells the relay which Wi-Fi network this board is on and how strong the signal is (it rests, so
    // it has no other connection to say it on).
    http.begin(String(person_report::buildViewUrl(g_cfg.serverHost, g_cfg.httpPort, g_cfg.detectorId, std::string(WiFi.SSID().c_str()), WiFi.RSSI()).c_str()));
    http.setTimeout(g_cfg.httpTimeoutMs);
    http.addHeader("X-Api-Key", g_cfg.apiKey.c_str());
    int code = http.GET();
    String body = (code > 0) ? http.getString() : String();   // a refusal's body says why (a small JSON error)
    String transport = (code <= 0) ? http.errorToString(code) : String();
    http.end();
    uint32_t now = millis();
    std::string detail;
    if (code <= 0)
    {
        detail = std::string(transport.c_str());
    }
    else if (code != 200)
    {
        detail = person_report::extractJsonError(std::string(body.c_str()));
    }

    if (code == 404)
    {
        noteViewPoll(watch, now, false, code, detail);
        gate.onRelayWithoutSwitch(now);
        return;
    }

    const bool answered = code == 200 && gate.onAnswer(now, std::string(body.c_str()));

    if (!answered)
    {
        if (code == 200) detail = std::string(body.c_str());   // not an answer of this kind: quote what came instead
        noteViewPoll(watch, now, false, code, detail);
        gate.onPollFailed(now);
        return;
    }

    noteViewPoll(watch, now, true, code, std::string());
    g_relayHealth.confirm(now);   // the relay answered: it is there, even though no picture stream is open
    remoteLogRelayReachable();    // a resting board has no uplink, so THIS is where its queued log lines go out
}

void networkTask(void *)
{
    WiFi.mode(WIFI_STA);
    WiFi.setSleep(false);   // modem-sleep adds latency to every request

    for (size_t i = 0; i < g_cfg.wifi.size(); i++)
    {
        wifiMulti.addAP(g_cfg.wifi[i].ssid.c_str(), g_cfg.wifi[i].pass.c_str());
    }

    WifiUplinkEnv env;
    person_report::UplinkConfig ucfg;

    ucfg.host = g_cfg.serverHost;
    ucfg.port = g_cfg.httpPort;
    ucfg.detectorId = g_cfg.detectorId;
    ucfg.apiKey = g_cfg.apiKey;
    ucfg.frameBytes = IMAGE_SIZE;
    ucfg.connectTimeoutMs = g_cfg.streamConnectTimeoutMs;
    ucfg.answerTimeoutMs = g_cfg.streamAnswerTimeoutMs;
    ucfg.writeStallMs = (uint32_t)g_cfg.streamWriteTimeoutSec * 1000UL;
    ucfg.minFrameGapMs = 1000UL / (uint32_t)g_cfg.streamMaxFps;    // STREAM_MAX_FPS is 1..30
    ucfg.heartbeatMs = g_cfg.streamHeartbeatMs;
    ucfg.retryFirstMs = (uint32_t)g_cfg.announceFirstRetrySec * 1000UL;
    ucfg.retryMaxMs = (uint32_t)g_cfg.announceRetrySec * 1000UL;
    ucfg.report.detectorId = g_cfg.detectorId;
    ucfg.report.fw = FW_BUILD;
    ucfg.report.gpioPin = g_cfg.personGpio;
    ucfg.report.darkBelow = g_cfg.darkThreshold;
    ucfg.report.motionAtLeast = g_cfg.motionThreshold;
    ucfg.report.holdSec = g_cfg.motionHoldSec;
    ucfg.report.motionArea = g_cfg.motionArea;
    ucfg.report.detectAt = g_cfg.detectThreshold;
    ucfg.report.clearAt = g_cfg.clearThreshold;
    ucfg.report.scoreFreshMs = g_cfg.scoreFreshMs;

    person_report::UplinkSession session(ucfg, env);
    person_report::WifiWatch wifiWatch(g_cfg.wifiDownReportMs);
    person_report::Every heartbeat((uint32_t)g_cfg.announceHeartbeatSec * 1000UL);
    // The live view's poll schedule (VIEW_IDLE_MS / VIEW_LIVE_MS / VIEW_RETRY_MS; the defaults are the
    // values the sketch used before the settings existed): streams only while somebody watches, so the
    // radio can rest.
    person_report::ViewGate viewGate(g_cfg.viewIdlePollMs, g_cfg.viewLivePollMs, g_cfg.viewRetryMs);
    person_report::ViewPollWatch viewPollWatch;   // the poll's failures, said once and then at intervals (F-33)
    bool radioAwake = true;

    for (;;)
    {
        // May block for several seconds while it scans / connects — fine, nothing else runs in this task
        // and detection is on the other core.
        // If the driver never initialised (not enough internal RAM), every wifiMulti.run() would retry the
        // init and print a burst of driver errors. Retry the init here, quietly, every 5 s instead.
        if (WiFi.getMode() != WIFI_STA && !WiFi.mode(WIFI_STA))
        {
            RLOG_WARN("Wi-Fi driver cannot start - not enough internal RAM, retrying");
            logInternalHeap("a failed Wi-Fi init");
            vTaskDelay(pdMS_TO_TICKS(5000));
            continue;
        }

        bool up = wifiMulti.run() == WL_CONNECTED;

        logWifi(wifiWatch.update(millis(), up));

        if (up)
        {
            // Firmware update check (does nothing unless one is due, and only while OTA_ENABLED=1).
            otaTick();

            // Calibration changes queued from the dashboard (does nothing unless an ask is due).
            settingsSyncTick();

            // The relay's address changed? (does nothing unless the uplink has been down for a while)
            relayFindTick();

            // Does somebody want to see the sensor values and the picture? (does nothing unless an ask is due)
            if (viewGate.pollDue(millis())) pollViewSwitch(viewGate, viewPollWatch);
        }

        const uint32_t nowMs = millis();
        const bool live = viewGate.live(nowMs);
        if (live != radioAwake)
        {
            radioAwake = live;
            WiFi.setSleep(!live);   // nobody watching: the Wi-Fi radio may rest between its beacons
        }
        session.setViewLeftS(viewGate.leftS(nowMs));
        if (live) session.step(up);
        else session.release();     // drops the link; the relay then sees an idle detector

        if (heartbeat.due(millis()))
        {
            logHeartbeat(session);
        }

        vTaskDelay(pdMS_TO_TICKS(!up ? 500 : live ? 10 : 200));
    }
}

// Starts the live view. Called from setup() AFTER the camera and the model have their memory (the Wi-Fi
// driver claims a lot of internal RAM, and the tensor arena needs one big block of it). Returns false,
// leaving the detector running without a live view, if it can't start — and says why, loudly.
bool startNetwork()
{
    reportFrame = (uint8_t *)malloc(IMAGE_SIZE);
    reportMutex = xSemaphoreCreateMutex();

    if (!reportFrame || !reportMutex)
    {
        RLOG_ERROR("live view OFF: out of memory for the picture snapshot (free heap %u bytes)", (unsigned)ESP.getFreeHeap());

        // The hooks do nothing unless both exist.
        free(reportFrame);
        reportFrame = nullptr;

        if (reportMutex)
        {
            vSemaphoreDelete(reportMutex);
            reportMutex = nullptr;
        }

        return false;
    }

    remoteLogStart();

    // 16 KB (STK_NET_B, an Expert setting): JPEG encoding, the HTTP calls of the firmware update (and
    // its flash writes) and the uplink all run on this stack. The heartbeat line reports how much of
    // it was ever left.
    if (xTaskCreatePinnedToCore(networkTask, "network", g_cfg.stkNetBytes, nullptr, 1, nullptr, 0) != pdPASS)
    {
        RLOG_ERROR("live view OFF: could not start the network task (free heap %u bytes)", (unsigned)ESP.getFreeHeap());

        return false;
    }

    RLOG_INFO(
        "live view starting: Wi-Fi, then the relay at %s:%d as '%s'",
        g_cfg.serverHost.c_str(), g_cfg.httpPort, g_cfg.detectorId.c_str()
    );

    return true;
}
// ── end of network task and start ───────────────────────────


// ============================================================
// GPIO / detection state
// ============================================================

void setPersonDetected(bool detected)
{
    // Avoid repeatedly calling digitalWrite() when the state
    // has not changed.
    if (detected == personDetected)
    {
        return;
    }

    personDetected = detected;

    digitalWrite(
        g_cfg.personGpio,
        personDetected ? HIGH : LOW
    );

    // The dashboard shows the level of this pin.
    reportPersonState(personDetected);

    Serial.println(
        personDetected
            ? ">>> PERSON DETECTED - GPIO HIGH <<<"
            : ">>> NO PERSON - GPIO LOW <<<"
    );
}

// Text printed after a cycle's score line (only with PRINT_DETECTION_SCORES).
void printVerdict(const char *text)
{
#if PRINT_DETECTION_SCORES
    Serial.println(text);
#else
    (void)text;
#endif
}

// Detection hysteresis
//
// If currently OFF:
//     turn ON at >= the DETECT_THRESH setting
//
// If currently ON:
//     stay ON until the score falls below the CLEAR_THRESH setting
void updateDetectionState(float personScore)
{
    if (!personDetected)
    {
        if (!(personScore >= g_cfg.detectThreshold))
        {
            printVerdict("");
            return;
        }

        printVerdict("   -> DETECT");
        setPersonDetected(true);
        return;
    }

    if (!(personScore < g_cfg.clearThreshold))
    {
        printVerdict("   -> PERSON");
        return;
    }

    printVerdict("   -> CLEAR");
    setPersonDetected(false);
}


// ============================================================
// Run one camera + inference cycle
// ============================================================

// Captures a frame, lets the scene gate look at it (darkness, motion) and — only
// if the gate says the model should run — copies it into the model's input
// tensor, converting camera uint8 pixels to model int8 the way the v1.3.3
// implementation does: by flipping the high bit.
// `run` says whether the tensor now holds a frame to run the model on.
// The frame buffer is always handed back before returning.
bool captureFrameIntoInput(bool &run)
{
    run = false;

    camera_fb_t *fb = esp_camera_fb_get();

    if (!fb)
    {
        RLOG_ERROR("ERROR: Camera capture failed: no frame from the camera (loose ribbon cable? supply browning out?)");

        return false;
    }

    if (
        fb->width != IMAGE_WIDTH ||
        fb->height != IMAGE_HEIGHT
    )
    {
        RLOG_ERROR(
            "ERROR: Unexpected frame size: %dx%d (the model needs %dx%d)",
            fb->width,
            fb->height,
            IMAGE_WIDTH,
            IMAGE_HEIGHT
        );

        esp_camera_fb_return(fb);

        return false;
    }

    // Look at the picture first: too dark (the model sees noise as people) or
    // nothing moving (nothing to find) means the model is not run at all.
    // With MOTION_MAP on (#169) the same walk collects the per-cell change for
    // the dashboard's motion map.
    const bool wantMap = g_cfg.motionMap;
    person_scene::SceneReading reading =
        g_sampler.analyze((const uint8_t *)fb->buf, wantMap ? &g_motionMapCells : nullptr);

    person_scene::SceneVerdict verdict =
        g_gate.update(millis(), reading, personDetected);

#if PRINT_SCENE_READINGS
    Serial.printf(
        "Brightness: %3d   Motion: %5u   Limit: %5u\n",
        reading.brightness,
        (unsigned)reading.motion,
        (unsigned)verdict.motionLimit
    );
#endif

    if (verdict.changed)
    {
        Serial.println(
            person_scene::describeScene(
                verdict.state, reading, g_gate.config(), verdict.motionLimit
            ).c_str()
        );
    }

    if (verdict.clearPerson)
    {
        // It went dark while a person was flagged: that can only be a false
        // detection, so don't keep the GPIO high for it.
        setPersonDetected(false);
    }

    if (verdict.run)
    {
        for (int i = 0; i < IMAGE_SIZE; i++)
        {
            input->data.int8[i] =
                ((uint8_t *)fb->buf)[i] ^ 0x80;
        }

        run = true;
    }

    // Hand the frame to the uplink (the dashboard's picture) together with the numbers the gate just
    // worked out. It sees every frame, also while detection is paused, so the picture never freezes;
    // never waits (see reportSceneFrame()). The motion map rides along only while MOTION_MAP is on
    // and the frame has a previous picture to differ from (the very first frame's map is all zeros
    // and would mean nothing).
    reportSceneFrame((const uint8_t *)fb->buf, reading.brightness, reading.motion, verdict.motionLimit, verdict.state,
                     (wantMap && reading.hasPrevious) ? &g_motionMapCells : nullptr);

    esp_camera_fb_return(fb);

    return true;
}

// Converts one quantized model output value to a floating point
// score — the same calculation Espressif's v1.3.3 example uses.
float dequantize(const TfLiteTensor *output, int8_t value)
{
    return (value - output->params.zero_point)
        * output->params.scale;
}

// Returns true only when the model ran and the scores are filled in. False
// means a failure OR that the scene gate paused detection for this frame
// (dark / nothing moving) — the caller just waits for the next frame either way.
bool detectPerson(
    float &personScore,
    float &noPersonScore
)
{
    bool run = false;

    if (!captureFrameIntoInput(run) || !run)
    {
        return false;
    }

    if (interpreter->Invoke() != kTfLiteOk)
    {
        RLOG_ERROR("ERROR: TFLite Invoke() failed");

        return false;
    }

    // v1.3.3 model output:
    //   index 0 = no person
    //   index 1 = person
    TfLiteTensor *output =
        interpreter->output(0);

    personScore =
        dequantize(output, output->data.int8[1]);

    noPersonScore =
        dequantize(output, output->data.int8[0]);

    reportScore(personScore);

    return true;
}


// ============================================================
// Arduino setup()
// ============================================================

// ── Boot report ─────────────────────────────────────────────
// The reset reason is the first thing to look at when a detector "just rebooted": a BROWNOUT means
// the power supply dipped, a watchdog means something hung, a PANIC means the firmware crashed.
void logBootInfo()
{
    int resetReason = (int)esp_reset_reason();

    if (isAbnormalReset(resetReason))
    {
        RLOG_ERROR("booted after an abnormal restart: %s", resetReasonName(resetReason));
    }
    else
    {
        RLOG_INFO("booted (%s)", resetReasonName(resetReason));
    }

    RLOG_INFO(
        "firmware built %s, detector id %s, free heap %u bytes, PSRAM %s",
        FW_BUILD,
        g_cfg.detectorId.c_str(),
        (unsigned)ESP.getFreeHeap(),
        psramFound() ? "yes" : "NO"
    );

#ifdef ESP_ARDUINO_VERSION_MAJOR
    RLOG_INFO(
        "Arduino-ESP32 core %d.%d.%d, ESP-IDF %s",
        ESP_ARDUINO_VERSION_MAJOR, ESP_ARDUINO_VERSION_MINOR, ESP_ARDUINO_VERSION_PATCH, ESP.getSdkVersion()
    );
#endif

    // Two lines, not one: the remote log's line buffer is 160 bytes and the suite guards every
    // logged line at <150 characters - with the motion map's state appended the worst case crossed
    // it (#169 round 1 catch), so the detection settings and the auto-calibration/map state part ways.
    RLOG_INFO(
        "settings: alarm GPIO %d, detect at %.0f%%, clear below %.0f%%, dark below %d, motion at %u, hold %u s, motion area %d,%d - %d,%d",
        g_cfg.personGpio,
        g_cfg.detectThreshold * 100.0f,
        g_cfg.clearThreshold * 100.0f,
        g_cfg.darkThreshold,
        (unsigned)g_cfg.motionThreshold,
        (unsigned)g_cfg.motionHoldSec,
        g_cfg.motionArea.x0, g_cfg.motionArea.y0, g_cfg.motionArea.x1, g_cfg.motionArea.y1
    );
    RLOG_INFO(
        "settings: motion EMA %u frames +%u%%, motion map %s, raster every %d px",
        (unsigned)g_cfg.motionEmaLength,
        (unsigned)g_cfg.motionEmaPercent,
        g_cfg.motionMap ? "on" : "off",
        g_cfg.sceneSampleStep
    );

    RLOG_INFO(
        "live view: relay %s:%d, at most %d pictures/s, JPEG quality %d",
        g_cfg.serverHost.c_str(), g_cfg.httpPort, g_cfg.streamMaxFps, g_cfg.streamJpegQuality
    );
}

// The detector cannot do its job (no camera, no model): say so where somebody will read it, then
// restart. This used to be an empty loop — a board that looked "operational" on a serial cable while
// its alarm line did nothing and the relay never heard a word. Restarting gives a transient fault
// (a camera that browned out at power-up) another chance, and every attempt leaves a line in the
// relay's log. The wait is BOOT_FAIL_MS (an Expert setting; the default is the 30000 the code
// always used).
void startupFailed(const char *what)   // does not return: it ends in a restart (no [[noreturn]]: Arduino's generated prototype would not carry it)
{
    RLOG_ERROR("%s - the detector cannot work, restarting in %u s", what, (unsigned)(g_cfg.bootFailRestartMs / 1000));

    startNetwork();   // so the line above can reach the relay's log before the restart

    uint32_t until = millis() + g_cfg.bootFailRestartMs;

    while ((int32_t)(millis() - until) < 0)
    {
        delay(100);
    }

    ESP.restart();

    while (true)
    {
        delay(1000);
    }
}
// ── end of boot report ──────────────────────────────────────

void setup()
{
    // SER_BAUD and SER_RXBUF_B are settings too (Hardware & internals), but the settings conversation
    // below needs the serial port first, so they are read straight from flash (see the settings glue):
    // stored values while valid, else the defaults the sketch always used. The receive buffer must be
    // big enough for a pasted settings line — the core's default 256 bytes would lose part of it.
    earlySerialSetup();

    delay(2000);

    printCoreVersion();

    // First of all, before the camera, the model or Wi-Fi start: show the
    // settings, ask for missing ones, or offer to change them. Returns only when
    // the boot should go on, with g_cfg filled in.
    setupSettings();

    // From now on what the sketch logs is also queued for the relay's log file (it goes out as soon
    // as Wi-Fi and the delivery task are up).
    remoteLogConfigure();
    logBootInfo();

    Serial.println();
    Serial.println("==============================");
    Serial.println("ESP32-CAM TFLite Micro");
    Serial.println("Person Detection v1.3.3");
    Serial.println("==============================");


#if PRINT_STARTUP_INFO

    Serial.printf(
        "PSRAM: %s\n",
        psramFound() ? "YES" : "NO"
    );

    Serial.printf(
        "Free PSRAM: %u bytes\n",
        ESP.getFreePsram()
    );

    Serial.printf(
        "Detection GPIO: %d\n",
        g_cfg.personGpio
    );

    Serial.printf(
        "Detection threshold: %.0f%%\n",
        g_cfg.detectThreshold * 100.0f
    );

    Serial.printf(
        "Clear threshold: %.0f%%\n",
        g_cfg.clearThreshold * 100.0f
    );

    Serial.printf(
        "Dark below brightness: %d (0 = check off)\n",
        g_cfg.darkThreshold
    );

    Serial.printf(
        "Motion threshold: %u (0 = check off), hold %u s\n",
        (unsigned)g_cfg.motionThreshold,
        (unsigned)g_cfg.motionHoldSec
    );

    Serial.printf(
        "Motion area: %d,%d - %d,%d (left, top - right, bottom; whole picture = 0,0 - %d,%d)\n",
        g_cfg.motionArea.x0, g_cfg.motionArea.y0, g_cfg.motionArea.x1, g_cfg.motionArea.y1,
        IMAGE_WIDTH, IMAGE_HEIGHT
    );

    Serial.printf(
        "Sensing raster: every %d px in both directions (%d samples on the %dx%d picture; SAMPLE_STEP, smaller = denser)\n",
        g_cfg.sceneSampleStep,
        ((IMAGE_WIDTH + g_cfg.sceneSampleStep - 1) / g_cfg.sceneSampleStep) *
        ((IMAGE_HEIGHT + g_cfg.sceneSampleStep - 1) / g_cfg.sceneSampleStep),
        IMAGE_WIDTH, IMAGE_HEIGHT
    );

    Serial.printf(
        "Motion auto-calibration: %u frames, threshold = average + %u%% (0 frames = off, fixed threshold)\n",
        (unsigned)g_cfg.motionEmaLength,
        (unsigned)g_cfg.motionEmaPercent
    );

#endif


    configureScene();

    // --------------------------------------------------------
    // GPIO
    // --------------------------------------------------------

    pinMode(
        g_cfg.personGpio,
        OUTPUT
    );

    // Start in the safe "no person" state.
    digitalWrite(
        g_cfg.personGpio,
        LOW
    );


    // --------------------------------------------------------
    // Camera
    // --------------------------------------------------------

    logInternalHeap("boot");

    // Wi-Fi gets its internal RAM before the camera and the tensor arena take theirs.
    earlyWifiInit();
    logInternalHeap("Wi-Fi driver init");

    if (!initCamera())
    {
        startupFailed("Camera initialization FAILED");
    }

    logInternalHeap("camera init");

    Serial.println(
        "Camera initialized."
    );


    // --------------------------------------------------------
    // TFLite Micro
    // --------------------------------------------------------

    if (!initTFLite())
    {
        startupFailed("TFLite initialization FAILED");
    }


    logInternalHeap("TFLite init");

    if (!startNetwork())
    {
        RLOG_ERROR("the live view could not start - the detector runs without it (see the line above)");
    }

    logInternalHeap("network task start");

    Serial.println();
    RLOG_INFO("Detector ready.");
    Serial.println();
}


// ============================================================
// Arduino loop()
// ============================================================

// Score as a rounded percentage, for the serial output.
int toPercent(float score)
{
    return (int)(score * 100.0f + 0.5f);
}

void loop()
{
    float personScore = 0.0f;
    float noPersonScore = 0.0f;

    if (detectPerson(
        personScore,
        noPersonScore
    ))
    {
#if PRINT_DETECTION_SCORES
        Serial.printf(
            "Person: %3d%%   "
            "No person: %3d%%",
            toPercent(personScore),
            toPercent(noPersonScore)
        );
#endif

        updateDetectionState(personScore);
    }

    // Give FreeRTOS a little breathing room.
    delay(g_cfg.loopDelayMs);
}
