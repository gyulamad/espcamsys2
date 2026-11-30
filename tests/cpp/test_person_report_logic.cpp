// test_person_report_logic.cpp — unit tests for what the person detector tells the relay and how it
// keeps its connection to the relay up (ESP32_CAM_TFLite_Person/report_logic.h). No ESP32, no
// Arduino core: the connection runs against a FAKE environment (socket, clock, JPEG encoder, the
// detection loop's snapshot) that can fail on cue, so every way the link can go wrong is exercised —
// and checked to say what went wrong in its log line, which is the whole point: a detector that
// "just does not show up" used to leave no trace anywhere.
//
// Build & run (also done by run_tests.sh):
//   g++ -std=c++17 -Wall -Wextra -o build/test_person_report_logic test_person_report_logic.cpp

#include "framework.h"

#include <string.h>
#include <string>
#include <utility>
#include <vector>

#include "../../Arduino/ESP32_CAM_TFLite_Person/report_logic.h"

using namespace person_report;

static bool has(const std::string& s, const char* part) { return s.find(part) != std::string::npos; }

static Config cfg() {
    Config c;
    c.detectorId = "detector-1"; c.fw = "abc 1";
    c.gpioPin = 13; c.darkBelow = 40; c.motionAtLeast = 300; c.holdSec = 10; c.detectAt = 0.6f; c.clearAt = 0.5f;
    c.motionArea = person_scene::MotionArea(10, 20, 60, 90);
    return c;
}

static Snapshot snap() {
    Snapshot s;
    s.valid = true; s.seq = 7; s.brightness = 120; s.motion = 812; s.motionLimit = 300; s.gate = Gate::Active;
    s.hasScore = true; s.score = 0.74f; s.scoreAtMs = 1000; s.detected = true;
    return s;
}

static LinkStats link(uint32_t frames = 5, uint32_t fails = 1, uint32_t reconnects = 2, uint32_t heap = 91000) {
    LinkStats l; l.frames = frames; l.jpegFails = fails; l.reconnects = reconnects; l.heap = heap;
    return l;
}

// ── JSON strings ─────────────────────────────────────────────────────────

TEST(json_strings_are_escaped) {
    std::string out;
    appendJsonString(out, "a\"b\\c\n\t\r\x01 é");
    TEST_ASSERT_EQ(out, std::string("\"a\\\"b\\\\c\\n\\t\\r\\u0001 é\""), "quotes, backslashes, control characters escaped; UTF-8 passes through");
    std::string empty;
    appendJsonString(empty, "");
    TEST_ASSERT_EQ(empty, std::string("\"\""), "an empty string is two quotes");
}

TEST(log_url) {
    TEST_ASSERT_EQ(buildLogUrl("192.168.4.9", 8080), std::string("http://192.168.4.9:8080/log"), "the relay's log endpoint");
    TEST_ASSERT_EQ(buildViewUrl("192.168.4.9", 8080, "esp-1"), std::string("http://192.168.4.9:8080/detector/esp-1/view"), "the relay's live-view switch");
}

// ── the gate ─────────────────────────────────────────────────────────────

TEST(gate_names_and_mapping) {
    TEST_ASSERT_EQ(std::string(gateName(Gate::Dark)), std::string("dark"), "dark");
    TEST_ASSERT_EQ(std::string(gateName(Gate::Still)), std::string("still"), "still");
    TEST_ASSERT_EQ(std::string(gateName(Gate::Active)), std::string("active"), "active");
    TEST_ASSERT_EQ(std::string(gateName(Gate::Off)), std::string("off"), "off");
    using person_scene::SceneState;
    TEST_ASSERT(gateFor(SceneState::Dark, 40, 300) == Gate::Dark, "dark scene -> dark");
    TEST_ASSERT(gateFor(SceneState::Idle, 40, 300) == Gate::Still, "idle scene -> still");
    TEST_ASSERT(gateFor(SceneState::Active, 40, 300) == Gate::Active, "active scene -> active");
    TEST_ASSERT(gateFor(SceneState::Active, 0, 0) == Gate::Off, "both checks off -> the gate is off");
    TEST_ASSERT(gateFor(SceneState::Dark, 0, 300) == Gate::Dark, "only the motion check off: still reports the scene");
    TEST_ASSERT(gateFor(SceneState::Idle, 40, 0) == Gate::Still, "only the darkness check off: still reports the scene");
}

// ── the readings ─────────────────────────────────────────────────────────

TEST(status_json_carries_everything_the_dashboard_shows) {
    std::string j = buildStatusJson(cfg(), snap(), 1500, "192.168.4.37", -61, 123456, link());
    TEST_ASSERT(has(j, "\"ip\":\"192.168.4.37\""), "ip");
    TEST_ASSERT(has(j, "\"fw\":\"abc 1\""), "firmware build");
    TEST_ASSERT(has(j, "\"uptimeMs\":123456,\"rssi\":-61"), "uptime and signal");
    TEST_ASSERT(has(j, "\"gpio\":{\"pin\":13,\"high\":true}"), "alarm pin and its level");
    TEST_ASSERT(has(j, "\"scene\":{\"state\":\"active\",\"brightness\":120,\"motion\":812,\"darkBelow\":40,\"motionAtLeast\":300,\"motionLimit\":300,\"holdS\":10,\"area\":{\"x0\":10,\"y0\":20,\"x1\":60,\"y1\":90}}"), "the gate's readings, thresholds and the motion area");
    TEST_ASSERT(has(j, "\"person\":{\"score\":0.740,\"detectAt\":0.600,\"clearAt\":0.500,\"detected\":true}"), "score, thresholds and verdict");
    TEST_ASSERT(has(j, "\"link\":{\"frames\":5,\"jpegFails\":1,\"reconnects\":2,\"heap\":91000}"), "how the link is doing");
    TEST_ASSERT(j.front() == '{' && j.back() == '}', "one object");
    TEST_ASSERT(j.find('\n') == std::string::npos, "no line breaks");
    TEST_ASSERT(!has(j, "jpeg\":\"") && !has(j, "base64"), "the picture is never inside the readings");
    TEST_ASSERT(j.size() < 400, "small enough to send several times a second");
}

TEST(status_json_carries_the_motion_area_in_the_scene_object_whatever_its_size) {
    Config c = cfg();
    TEST_ASSERT(has(buildStatusJson(c, snap(), 1500, "x", 0, 0, link()), "\"area\":{\"x0\":10,\"y0\":20,\"x1\":60,\"y1\":90}}"), "the configured area closes the scene object");
    c.motionArea = person_scene::MotionArea();
    std::string j = buildStatusJson(c, snap(), 1500, "x", 0, 0, link());
    TEST_ASSERT(has(j, "\"area\":{\"x0\":0,\"y0\":0,\"x1\":96,\"y1\":96}}"), "the default is the whole 96x96 picture");
    TEST_ASSERT(has(j, "\"holdS\":10,\"area\""), "after the hold time, inside the scene object");
    // The longest scene the firmware can produce still fits the formatting buffer: nothing is cut off.
    c.darkBelow = 255; c.motionAtLeast = 1000000; c.holdSec = 3600;
    Snapshot s = snap(); s.brightness = 255; s.motion = 1000000; s.gate = Gate::Active;
    j = buildStatusJson(c, s, 1500, "x", 0, 0, link());
    TEST_ASSERT(has(j, "\"holdS\":3600,\"area\":{\"x0\":0,\"y0\":0,\"x1\":96,\"y1\":96}}"), "the largest numbers are printed whole");
    TEST_ASSERT(j.size() < MAX_STATUS_BYTES, "and the status is far below the relay's limit");
}

// ── the motion map (#169) ───────────────────────────────────────────────
//
// The raster rides in the scene object as standard base64 while MOTION_MAP is
// on; with the setting off (the default) the key is not in the message at all,
// which is the whole backward-compatibility story.

TEST(append_base64_encodes_the_standard_alphabet) {
    std::string out;
    appendBase64(out, std::vector<uint8_t>());
    TEST_ASSERT_EQ(out, std::string(""), "no bytes, no characters");
    const auto encode = [](std::vector<uint8_t> bytes) {
        std::string o;
        appendBase64(o, bytes);
        return o;
    };
    TEST_ASSERT_EQ(encode({'f', 'o', 'o'}), std::string("Zm9v"), "three bytes, no padding");
    TEST_ASSERT_EQ(encode({'f', 'o'}), std::string("Zm8="), "two bytes, one pad");
    TEST_ASSERT_EQ(encode({'f'}), std::string("Zg=="), "one byte, two pads");
    TEST_ASSERT_EQ(encode({'a', 'b'}), std::string("YWI="), "and the alphabet in between");
    TEST_ASSERT_EQ(encode({0x00, 0xFF}), std::string("AP8="), "zero and all-ones");
    TEST_ASSERT_EQ(encode({0xFF}), std::string("/w=="), "all-ones alone");
}

TEST(status_json_leaves_the_motion_map_out_while_it_is_off) {
    // MOTION_MAP's default: no map in the snapshot, no map key in the message -
    // the JSON is byte-for-byte what pre-#169 firmware sent.
    std::string j = buildStatusJson(cfg(), snap(), 1500, "x", 0, 0, link());
    TEST_ASSERT(has(j, "\"area\":{\"x0\":10,\"y0\":20,\"x1\":60,\"y1\":90}}"), "the scene object closes right after the area");
    TEST_ASSERT(!has(j, "\"map\""), "no map key at all");
}

TEST(status_json_carries_the_motion_map_in_the_scene_object_while_it_is_valid) {
    Snapshot s = snap();
    s.map.valid = true;
    s.map.step = 10; s.map.cols = 1; s.map.rows = 2;
    s.map.cells = {0x00, 0xFF};
    std::string j = buildStatusJson(cfg(), s, 1500, "x", 0, 0, link());
    TEST_ASSERT(has(j, "\"map\":{\"step\":10,\"cols\":1,\"rows\":2,\"cells\":\"AP8=\"}"), "the raster after the area, inside the scene object");
    TEST_ASSERT(has(j, "\"y1\":90},\"map\""), "the area no longer closes the scene: the map follows it");

    // A full 10x10 raster (the 96x96 picture at the sampler's step): 100 bytes -> 136 base64
    // characters ending in '==', and the message stays far under the relay's limit.
    s.map.cols = 10; s.map.rows = 10;
    s.map.cells.assign(100, 0);
    j = buildStatusJson(cfg(), s, 1500, "x", 0, 0, link());
    const size_t b64 = j.find("\"cells\":\"") + 9;
    const size_t end = j.find('"', b64);
    TEST_ASSERT_EQ((int)(end - b64), 136, "100 bytes encode to 136 base64 characters");
    TEST_ASSERT_EQ(j.substr(end - 2, 2), std::string("=="), "100 % 3 = 1: two pad characters");
    TEST_ASSERT(j.size() < MAX_STATUS_BYTES, "the mapped status is still far below the relay's limit");
    TEST_ASSERT(buildFrameMessage(j, nullptr, 0).size() > 0, "and the message builder accepts it");
}

TEST(status_json_sends_no_map_that_does_not_match_its_declared_shape) {
    Snapshot s = snap();
    s.map.valid = true;
    s.map.step = 10; s.map.cols = 10; s.map.rows = 10;
    s.map.cells.assign(7, 200);   // 7 bytes for a 100-cell raster: refuse, not truncate
    TEST_ASSERT(!has(buildStatusJson(cfg(), s, 1500, "x", 0, 0, link()), "\"map\""), "a short raster is left out whole");
    s.map.cols = 0;   // a nonsense shape is left out too
    TEST_ASSERT(!has(buildStatusJson(cfg(), s, 1500, "x", 0, 0, link()), "\"map\""), "a shapeless map is left out whole");
}

// ── the motion map's wire budget (#240) ──────────────────────────────
//
// A dense raster (#202: SAMPLE_STEP 1) makes the one-byte-per-cell map alone
// bigger than MAX_STATUS_BYTES, and the relay refuses a longer status: the
// readings never went out, the log flooded with "too long to send" and the
// relay dropped the node after 60 quiet seconds. The fix: the map rides
// regrouped onto the coarse grid it still fits on (per-block MAX), so the
// readings flow at every raster and the map keeps painting at the coarse
// grid's own step.

static MotionMap denseMap(int cols, int rows, int step) {
    MotionMap m;
    m.valid = true;
    m.step = step;
    m.cols = cols;
    m.rows = rows;
    m.cells.assign(static_cast<size_t>(cols) * static_cast<size_t>(rows), 0);
    return m;
}

TEST(fit_map_for_wire_passes_a_map_that_fits_through_unchanged) {
    MotionMap m = denseMap(10, 10, 10);
    m.cells[37] = 200;
    const MotionMap w = fitMapForWire(m);
    TEST_ASSERT(w.valid && w.step == 10 && w.cols == 10 && w.rows == 10, "a fitting raster is not touched");
    TEST_ASSERT(w.cells == m.cells, "byte for byte");
    // right at the cap: still unchanged
    MotionMap atCap = denseMap(32, 32, 3);
    atCap.cells[999] = 9;
    const MotionMap w2 = fitMapForWire(atCap);
    TEST_ASSERT(w2.cols == 32 && w2.rows == 32 && w2.step == 3 && w2.cells == atCap.cells, "1024 cells fit as they are");
    // an invalid map comes back as it is: the encoder's own guards leave it out
    MotionMap broken = denseMap(10, 10, 10);
    broken.cells.assign(7, 1);
    TEST_ASSERT(fitMapForWire(broken).cells.size() == 7, "a short raster is not regrouped, it is dropped by the encoder");
    broken.cols = 0;
    const MotionMap passed = fitMapForWire(broken);
    TEST_ASSERT(passed.cols == 0 && passed.cells.size() == 7, "a shapeless map is passed through untouched: the encoder's shape guard leaves it out");
}

TEST(fit_map_for_wire_regroups_a_dense_raster_to_the_strongest_change_per_block) {
    // The #240 shape: SAMPLE_STEP 1 on the 96x96 picture, 9216 cells, 12288 base64 characters alone.
    MotionMap m = denseMap(96, 96, 1);
    m.cells[52 * 96 + 37] = 0xFF;        // one hot pixel: fine column 37, row 52
    m.cells[0 * 96 + 0] = 0x10;          // another in the top-left block, weaker
    const MotionMap w = fitMapForWire(m);
    TEST_ASSERT(w.valid, "still a map");
    TEST_ASSERT(w.step == 3 && w.cols == 32 && w.rows == 32, "regrouped to 3px cells, 32x32");
    TEST_ASSERT(w.cells.size() == 1024, "1024 coarse cells: the cap");
    TEST_ASSERT(w.cells[17 * 32 + 12] == 0xFF, "the hot pixel (fine 37,52 -> coarse block 12,17) rides as the block's strongest change");
    TEST_ASSERT(w.cells[0] == 0x10, "the weaker pixel keeps its value in its own block");
    // a block with two movers carries the stronger one, not the sum, not the average
    MotionMap two = denseMap(96, 96, 1);
    two.cells[10 * 96 + 6] = 0x30;       // same coarse block as 40 below? fine 6,10 and 8,10: both in coarse column 2, row 3
    two.cells[10 * 96 + 8] = 0xC0;
    const MotionMap w3 = fitMapForWire(two);
    TEST_ASSERT(w3.cells[3 * 32 + 2] == 0xC0, "max, not average: the block reports its strongest change");
    // the fine map itself is untouched (the gate and the motion sum live on it)
    TEST_ASSERT(m.cells[52 * 96 + 37] == 0xFF, "the sampler's own raster is not modified");
}

TEST(fit_map_for_wire_handles_blocks_that_run_past_the_fine_grid) {
    // cols and rows the factor does not divide: the last block covers fewer fine cells.
    MotionMap m = denseMap(51, 21, 1);   // 1071 cells, factor 2 -> 26x11 coarse cells
    m.cells[20 * 51 + 50] = 0x77;        // the very last fine cell
    m.cells[0 * 51 + 1] = 0x20;          // first block, second column
    const MotionMap w = fitMapForWire(m);
    TEST_ASSERT(w.cols == 26 && w.rows == 11 && w.step == 2, "ceil(51/2)=26, ceil(21/2)=11");
    TEST_ASSERT(w.cells.size() == static_cast<size_t>(w.cols) * static_cast<size_t>(w.rows), "the declared shape matches the bytes");
    TEST_ASSERT(w.cells[10 * 26 + 25] == 0x77, "the edge block carries its one fine cell");
    TEST_ASSERT(w.cells[0] == 0x20, "and the first block its one mover");
    // a grid that does not fit until the factor nearly reaches the axis end still terminates
    MotionMap thin = denseMap(96, 3, 1);   // 288 cells fit, factor 1
    TEST_ASSERT(fitMapForWire(thin).cols == 96, "a thin raster that fits is not regrouped");
    MotionMap wide = denseMap(96, 40, 1);  // 3840 cells: factor 2 gives 48x20=960
    const MotionMap w4 = fitMapForWire(wide);
    TEST_ASSERT(w4.cols == 48 && w4.rows == 20 && w4.step == 2, "a wide raster regroups to the first grid that fits");
}

TEST(status_json_regroups_the_motion_map_that_would_not_fit_the_wire) {
    // The #240 regression pin: SAMPLE_STEP 1 + MOTION_MAP on used to produce a status the relay
    // refuses (12771 bytes), so nothing went out and the node was dropped after 60 quiet seconds.
    Snapshot s = snap();
    s.map = denseMap(96, 96, 1);
    s.map.cells[52 * 96 + 37] = 0xFF;
    const std::string j = buildStatusJson(cfg(), s, 1500, "x", 0, 0, link());
    TEST_ASSERT(has(j, "\"map\":{\"step\":3,\"cols\":32,\"rows\":32,\"cells\":\""), "the raster rides at its coarse grid's own step");
    TEST_ASSERT(!has(j, "\"step\":1,\"cols\":96"), "the dense grid itself never goes on the wire");
    TEST_ASSERT(j.size() < MAX_STATUS_BYTES, "the status is inside the relay's limit again");
    TEST_ASSERT(buildFrameMessage(j, nullptr, 0).size() > 0, "and the message builder accepts it: the readings go out");
    // a raster that fits the wire as it is keeps its exact old shape (backward compatibility)
    Snapshot fine = snap();
    fine.map = denseMap(10, 10, 10);
    TEST_ASSERT(has(buildStatusJson(cfg(), fine, 1500, "x", 0, 0, link()), "\"map\":{\"step\":10,\"cols\":10,\"rows\":10,\"cells\":\""), "a fitting raster is byte-identical to the pre-#240 messages");
}

TEST(strip_map_key_removes_the_map_and_nothing_else) {
    // The second line of defence is its own function, so it is pinned on its own: the map is the
    // last key of the scene object and its cells are pure base64, so the key ends at the first '"}'.
    std::string with = "{\"scene\":{\"state\":\"active\",\"area\":{\"x0\":0,\"y0\":0,\"x1\":96,\"y1\":96},\"map\":{\"step\":3,\"cols\":32,\"rows\":32,\"cells\":\"AP8=\"}},\"person\":{\"score\":null}}";
    std::string without = with;
    stripMapKey(without);
    TEST_ASSERT(!has(without, "\"map\""), "the map key is gone");
    TEST_ASSERT(has(without, "\"y1\":96}},\"person\""), "the scene object closes right after the area again");
    std::string intact = "{\"scene\":{\"area\":{\"x0\":0}}}";
    stripMapKey(intact);
    TEST_ASSERT_EQ(intact, std::string("{\"scene\":{\"area\":{\"x0\":0}}}"), "a message without a map is not touched");
}

TEST(status_json_with_its_largest_fields_and_a_capped_map_still_fits_the_wire) {
    // The cap is chosen so that even every number at its largest, a longest ssid and the capped
    // map together stay under what the relay accepts: the regrouping never has to give way.
    Config c = cfg();
    c.darkBelow = 255; c.motionAtLeast = 1000000; c.holdSec = 3600;
    c.fw = "0123456789abcdef0123456789abcdef";   // a long build id
    Snapshot s = snap();
    s.brightness = 255; s.motion = 1000000; s.motionLimit = 1000000;
    s.map = denseMap(96, 96, 1);
    const std::string j = buildStatusJson(c, s, 1500, "255.255.255.255", -128, 4294967295u, link(4294967295u, 4294967295u, 4294967295u, 4294967295u), "the-longest-ssid-the-board-can-carry-32ch");
    TEST_ASSERT(j.size() < MAX_STATUS_BYTES, "the worst case is still inside the cap");
    TEST_ASSERT(buildFrameMessage(j, nullptr, 0).size() > 0, "and goes out as a message");
    TEST_ASSERT(has(j, "\"map\":{\"step\":3,\"cols\":32,\"rows\":32"), "with the regrouped raster in it");
}

TEST(status_json_carries_both_the_set_motion_threshold_and_the_one_in_force) {
    // MOTION_THRESH is what the person set (the dashboard's stick edits it); the limit is what the frame was
    // judged against: higher with the auto-calibration on. The dashboard compares the reading with the limit.
    Config c = cfg(); c.motionAtLeast = 300;
    Snapshot s = snap(); s.motionLimit = 650;
    std::string j = buildStatusJson(c, s, 1000, "x", 0, 0, link());
    TEST_ASSERT(has(j, "\"motionAtLeast\":300,\"motionLimit\":650,\"holdS\""), "both, in that order");
    s.motionLimit = 0;
    TEST_ASSERT(has(buildStatusJson(c, s, 1000, "x", 0, 0, link()), "\"motionLimit\":0,"), "0 = the motion check is off");
    s = Snapshot();   // no frame yet: nothing was judged, the set threshold is the honest answer
    TEST_ASSERT(has(buildStatusJson(c, s, 1000, "x", 0, 0, link()), "\"motionAtLeast\":300,\"motionLimit\":300,"), "before the first frame");
    // the longest status line (every number at its largest) still fits the formatting buffer
    c.darkBelow = 255; c.motionAtLeast = 1000000; c.holdSec = 3600;
    s = snap(); s.brightness = 255; s.motion = 1000000; s.motionLimit = 1000000;
    TEST_ASSERT(has(buildStatusJson(c, s, 1000, "x", 0, 0, link()), "\"motionLimit\":1000000,\"holdS\":3600,\"area\""), "nothing cut off");
}

TEST(status_json_scores) {
    Snapshot s = snap();
    // SCORE_FRESH_MS is the cfg's field (a setting since F-29); the default is 1500.
    TEST_ASSERT_EQ((int)cfg().scoreFreshMs, 1500, "the default freshness (SCORE_FRESH_MS's default)");
    TEST_ASSERT(has(buildStatusJson(cfg(), s, 1000 + cfg().scoreFreshMs, "x", 0, 0, link()), "\"score\":0.740"), "a score exactly at the freshness limit is shown");
    TEST_ASSERT(has(buildStatusJson(cfg(), s, 1000 + cfg().scoreFreshMs + 1, "x", 0, 0, link()), "\"score\":null"), "an older score is not shown (model paused)");
    Config fresh = cfg(); fresh.scoreFreshMs = 60000;
    TEST_ASSERT(has(buildStatusJson(fresh, s, 30000, "x", 0, 0, link()), "\"score\":0.740"), "a longer SCORE_FRESH_MS keeps the score fresh for longer");
    s.hasScore = false;
    TEST_ASSERT(has(buildStatusJson(cfg(), s, 1000, "x", 0, 0, link()), "\"score\":null"), "no score yet");
    s = snap(); s.score = 1.7f;
    TEST_ASSERT(has(buildStatusJson(cfg(), s, 1000, "x", 0, 0, link()), "\"score\":1.000"), "a score above 1 is clamped");
    s.score = -0.2f;
    TEST_ASSERT(has(buildStatusJson(cfg(), s, 1000, "x", 0, 0, link()), "\"score\":0.000"), "a negative score is clamped");
    s = snap(); s.scoreAtMs = 0xFFFFFF00u;
    TEST_ASSERT(has(buildStatusJson(cfg(), s, 0x00000100u, "x", 0, 0, link()), "\"score\":0.740"), "freshness survives the millis() wrap");
}

TEST(status_json_other_states) {
    Snapshot s = snap();
    s.detected = false; s.gate = Gate::Dark; s.brightness = 3;
    std::string j = buildStatusJson(cfg(), s, 1000, "x", -70, 5, link());
    TEST_ASSERT(has(j, "\"high\":false") && has(j, "\"detected\":false"), "pin low and no person");
    TEST_ASSERT(has(j, "\"state\":\"dark\",\"brightness\":3"), "dark gate");
    Config c = cfg(); c.detectAt = 0.123456f; c.clearAt = 0.5f;
    TEST_ASSERT(has(buildStatusJson(c, snap(), 1000, "x", 0, 0, link()), "\"detectAt\":0.123"), "thresholds are printed with three decimals");
    c = cfg(); c.fw = "quote\" and \\ slash"; 
    TEST_ASSERT(has(buildStatusJson(c, snap(), 1000, "x", 0, 0, link()), "\"fw\":\"quote\\\" and \\\\ slash\""), "text fields are escaped");
}

// ── the wire format ──────────────────────────────────────────────────────

TEST(frame_message_layout_is_what_the_relay_reads) {
    const uint8_t jpeg[] = { 0xff, 0xd8, 0xff, 0xd9 };
    std::string m = buildFrameMessage("{\"a\":1}", jpeg, sizeof(jpeg));
    TEST_ASSERT_EQ(m.size(), (size_t)(4 + 1 + 2 + 7 + 4), "length prefix + type + status length + status + picture");
    TEST_ASSERT_EQ((int)(uint8_t)m[0] * 16777216 + (int)(uint8_t)m[1] * 65536 + (int)(uint8_t)m[2] * 256 + (int)(uint8_t)m[3], 1 + 2 + 7 + 4, "the length prefix counts the message only, big-endian");
    TEST_ASSERT_EQ((int)(uint8_t)m[4], 1, "message type 1 = frame");
    TEST_ASSERT_EQ(((int)(uint8_t)m[5] << 8) | (int)(uint8_t)m[6], 7, "status length, big-endian");
    TEST_ASSERT_EQ(m.substr(7, 7), std::string("{\"a\":1}"), "the status JSON");
    TEST_ASSERT_EQ((int)(uint8_t)m[14], 0xff, "then the picture");
    TEST_ASSERT_EQ((int)(uint8_t)m[17], 0xd9, "...to its last byte");
}

TEST(frame_message_without_a_picture_is_a_heartbeat) {
    std::string m = buildFrameMessage("{\"a\":1}", nullptr, 0);
    TEST_ASSERT_EQ(m.size(), (size_t)(4 + 1 + 2 + 7), "no picture bytes");
    TEST_ASSERT_EQ((int)(uint8_t)m[3], 10, "length prefix = 10");
    const uint8_t jpeg[] = { 0xff, 0xd8 };
    TEST_ASSERT_EQ(buildFrameMessage("{\"a\":1}", nullptr, 2).size(), (size_t)(4 + 1 + 2 + 7), "a null picture with a length is no picture");
    (void)jpeg;
}

TEST(frame_message_refuses_what_the_relay_would_refuse) {
    TEST_ASSERT(buildFrameMessage("", nullptr, 0).empty(), "an empty status is no message");
    TEST_ASSERT(buildFrameMessage(std::string(MAX_STATUS_BYTES + 1, 'x'), nullptr, 0).empty(), "a status over the limit is no message");
    TEST_ASSERT(!buildFrameMessage(std::string(MAX_STATUS_BYTES, 'x'), nullptr, 0).empty(), "a status at the limit is fine");
    std::vector<uint8_t> big(MAX_JPEG_BYTES + 1, 0xff);
    TEST_ASSERT(buildFrameMessage("{}", big.data(), big.size()).empty(), "a picture over the limit is no message");
    big.resize(MAX_JPEG_BYTES);
    TEST_ASSERT(!buildFrameMessage("{}", big.data(), big.size()).empty(), "a picture at the limit is fine");
}

TEST(uplink_request_is_what_the_relay_expects) {
    TEST_ASSERT_EQ(buildUplinkRequest("192.168.4.9", 8080, "detector-1", "s3cret"),
                   std::string("GET /detector/detector-1/uplink HTTP/1.1\r\n"
                               "Host: 192.168.4.9:8080\r\n"
                               "Connection: Upgrade\r\n"
                               "Upgrade: espcam-detector/1\r\n"
                               "X-Api-Key: s3cret\r\n\r\n"), "request line, host, upgrade headers, key, blank line");
}

// ── reading the relay's answer ───────────────────────────────────────────

TEST(json_error_extraction) {
    TEST_ASSERT_EQ(extractJsonError("{\"error\":\"wrong key\"}"), std::string("wrong key"), "plain");
    TEST_ASSERT_EQ(extractJsonError("{\"x\":1, \"error\" : \"a \\\"b\\\" c\\\\d\"}"), std::string("a \"b\" c\\d"), "spaces and escapes");
    TEST_ASSERT_EQ(extractJsonError("{\"error\":\"line\\nbreak\"}"), std::string("line break"), "a newline becomes a space");
    TEST_ASSERT_EQ(extractJsonError("{\"ok\":true}"), std::string(), "no error member");
    TEST_ASSERT_EQ(extractJsonError("{\"error\":\"never closed"), std::string(), "unterminated string is not trusted");
    TEST_ASSERT_EQ(extractJsonError("{\"error\""), std::string(), "no value");
    TEST_ASSERT_EQ(extractJsonError("<html>Cannot GET /x</html>"), std::string(), "not JSON at all");
    TEST_ASSERT_EQ(extractJsonError(""), std::string(), "empty");
}

TEST(uplink_head_accepted) {
    UplinkHead h = parseUplinkHead("HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: espcam-detector/1\r\n\r\n", false);
    TEST_ASSERT(h.kind == UplinkHead::Accepted && h.status == 101, "a 101 is the go-ahead");
    h = parseUplinkHead("HTTP/1.1 101 Switching Protocols\r\n\r\n\x01\x02 stream bytes already", false);
    TEST_ASSERT(h.kind == UplinkHead::Accepted, "bytes after the head do not matter");
}

TEST(uplink_head_incomplete) {
    TEST_ASSERT(parseUplinkHead("", false).kind == UplinkHead::Incomplete, "nothing yet");
    TEST_ASSERT(parseUplinkHead("HTTP/1.1 101 Switching Pro", false).kind == UplinkHead::Incomplete, "head not finished");
    TEST_ASSERT(parseUplinkHead("HTTP/1.1 101 Switching Protocols\r\n\r", false).kind == UplinkHead::Incomplete, "blank line not finished");
}

TEST(uplink_head_refused_reads_the_relays_reason) {
    std::string body = "{\"error\":\"wrong key: API_KEY on the board must equal camKey in the relay's config.js\"}";
    std::string all = "HTTP/1.1 401 Unauthorized\r\nContent-Type: application/json\r\nContent-Length: " + std::to_string(body.size()) + "\r\nConnection: close\r\n\r\n" + body;
    UplinkHead h = parseUplinkHead(all, false);
    TEST_ASSERT(h.kind == UplinkHead::Refused && h.status == 401, "a 401");
    TEST_ASSERT(has(h.detail, "wrong key") && has(h.detail, "camKey"), "carrying the relay's own words");
    h = parseUplinkHead(all.substr(0, all.size() - 20), false);
    TEST_ASSERT(h.kind == UplinkHead::Incomplete, "the body is announced but not all here: wait for it");
    h = parseUplinkHead(all.substr(0, all.size() - 20), true);
    TEST_ASSERT(h.kind == UplinkHead::Refused && h.status == 401, "...unless the relay has closed: then judge what there is");
    std::string lower = "HTTP/1.1 401 Unauthorized\r\ncontent-length: 5\r\n\r\n{\"er";
    TEST_ASSERT(parseUplinkHead(lower, false).kind == UplinkHead::Incomplete, "the header name is found in lower case too");
}

TEST(uplink_head_refused_without_json) {
    UplinkHead h = parseUplinkHead("HTTP/1.1 404 Not Found\r\nContent-Type: text/html\r\nContent-Length: 20\r\n\r\n<pre>Cannot GET /x</pre>", false);
    TEST_ASSERT(h.kind == UplinkHead::Refused && h.status == 404, "an HTML 404 (a relay that predates the uplink)");
    TEST_ASSERT_EQ(h.detail, std::string("Not Found"), "no JSON reason: the HTTP reason phrase is used");
    h = parseUplinkHead("HTTP/1.1 503 Service Unavailable\r\n\r\n", false);
    TEST_ASSERT(h.kind == UplinkHead::Refused && h.detail == "Service Unavailable", "no body at all");
    h = parseUplinkHead("HTTP/1.1 500 Internal\r\nContent-Length: 999999\r\n\r\nabc", false);
    TEST_ASSERT(h.kind == UplinkHead::Refused, "an absurd announced length is not waited for");
}

TEST(uplink_head_malformed) {
    UplinkHead h = parseUplinkHead("SSH-2.0-OpenSSH_9.2\r\n\r\n", false);
    TEST_ASSERT(h.kind == UplinkHead::Malformed && has(h.detail, "not HTTP: 'SSH-2.0") , "something that is not HTTP is quoted");
    h = parseUplinkHead("HTTP/1.1 abc Nope\r\n\r\n", false);
    TEST_ASSERT(h.kind == UplinkHead::Malformed, "a status that is not a number");
    h = parseUplinkHead("HTTP/1.1 99 Low\r\n\r\n", false);
    TEST_ASSERT(h.kind == UplinkHead::Malformed, "a status below 100");
    h = parseUplinkHead(std::string("\x16\x03\x01 binary garbage\r\n\r\n"), false);
    TEST_ASSERT(h.kind == UplinkHead::Malformed && has(h.detail, "..."), "binary bytes are shown as dots");
    h = parseUplinkHead(std::string(3000, 'x'), false);
    TEST_ASSERT(h.kind == UplinkHead::Malformed && has(h.detail, "over 2048"), "a head that never ends");
    h = parseUplinkHead("HTTP/1.1 101 Switch", true);
    TEST_ASSERT(h.kind == UplinkHead::Malformed && has(h.detail, "cut off"), "closed in the middle of the head");
}

TEST(uplink_head_closed_silently) {
    TEST_ASSERT(parseUplinkHead("", true).kind == UplinkHead::ClosedSilently, "the relay hung up without a word");
}

TEST(refusals_are_explained_with_what_to_do) {
    std::string e401 = explainRefusal(401, "wrong key: x", "10.0.0.1", 8080);
    TEST_ASSERT(has(e401, "10.0.0.1:8080") && has(e401, "HTTP 401") && has(e401, "wrong key: x") && has(e401, "API_KEY") && has(e401, "camKey"), "401: names the relay, the reason and both settings");
    std::string own = explainRefusal(401, "wrong key: API_KEY on the board must equal camKey in the relay's config.js", "10.0.0.1", 8080);
    TEST_ASSERT(own.find("camKey") == own.rfind("camKey"), "...but a relay that already says it is not repeated");
    std::string e404 = explainRefusal(404, "Not Found", "10.0.0.1", 8080);
    TEST_ASSERT(has(e404, "HTTP 404") && has(e404, "older than this firmware") && has(e404, "update and restart nodejs/camera-relay"), "404: a relay that is too old");
    TEST_ASSERT(has(explainRefusal(426, "x", "h", 1), "not the same version"), "426: version mismatch");
    TEST_ASSERT(has(explainRefusal(503, "too many", "h", 1), "HTTP 503") && has(explainRefusal(503, "too many", "h", 1), "too many"), "503: carries the reason");
    TEST_ASSERT(has(explainRefusal(418, "", "h", 2), "HTTP 418") && has(explainRefusal(418, "", "h", 2), "no reason given"), "anything else, even without a reason");
}

// ── small helpers ────────────────────────────────────────────────────────

TEST(wifi_status_names) {
    TEST_ASSERT(has(wifiStatusName(1), "NO_SSID_AVAIL") && has(wifiStatusName(1), "none of the WIFI networks is in range"), "no SSID in range");
    TEST_ASSERT(has(wifiStatusName(4), "CONNECT_FAILED") && has(wifiStatusName(4), "password"), "connect failed hints at the password");
    TEST_ASSERT(has(wifiStatusName(3), "CONNECTED"), "connected");
    TEST_ASSERT(has(wifiStatusName(6), "DISCONNECTED") && has(wifiStatusName(5), "CONNECTION_LOST") && has(wifiStatusName(0), "IDLE"), "the others");
    TEST_ASSERT(has(wifiStatusName(255), "NO_SHIELD") && has(wifiStatusName(2), "SCAN_COMPLETED"), "255 and 2");
    TEST_ASSERT(has(wifiStatusName(77), "unknown"), "an unknown number");
}

TEST(camera_errors_come_with_the_likely_cure) {
    TEST_ASSERT(has(cameraErrorHint(0x105), "ribbon cable") && has(cameraErrorHint(0x105), "5 V supply"), "ESP_ERR_NOT_FOUND: the cable and the supply");
    TEST_ASSERT_EQ(std::string(cameraErrorHint(0x20001)), std::string(cameraErrorHint(0x105)), "the camera component's own 'not detected' reads the same");
    TEST_ASSERT(has(cameraErrorHint(0x101), "PSRAM"), "out of memory points at PSRAM");
    TEST_ASSERT(has(cameraErrorHint(0x102), "already started"), "invalid state");
    TEST_ASSERT(has(cameraErrorHint(0x20002), "does not support") && has(cameraErrorHint(0x20004), "does not support"), "unsupported size / format");
    TEST_ASSERT_EQ(std::string(cameraErrorHint(0x999)), std::string(), "an unknown code adds nothing");
    TEST_ASSERT(cameraErrorHint(0x105)[0] == ' ' && cameraErrorHint(0x105)[1] == '-', "every hint is a suffix: it starts with ' - '");
}

TEST(durations) {
    TEST_ASSERT_EQ(formatDuration(0), std::string("0s"), "zero");
    TEST_ASSERT_EQ(formatDuration(42999), std::string("42s"), "seconds");
    TEST_ASSERT_EQ(formatDuration(185000), std::string("3m 05s"), "minutes");
    TEST_ASSERT_EQ(formatDuration(3 * 3600000u + 12 * 60000u), std::string("3h 12m"), "hours");
    TEST_ASSERT_EQ(formatDuration(2 * 86400000u + 5 * 3600000u), std::string("2d 5h"), "days");
}

TEST(wifi_watch_turns_transitions_into_events) {
    WifiWatch w(10000);
    TEST_ASSERT(w.update(100, false).kind == WifiEvent::None, "just booted, not connected yet: nothing to say");
    TEST_ASSERT(w.update(5000, false).kind == WifiEvent::None, "still within the first 10 s");
    WifiEvent e = w.update(10100, false);
    TEST_ASSERT(e.kind == WifiEvent::StillDown && e.downForMs == 10000, "10 s after boot with no Wi-Fi: say so, with how long");
    TEST_ASSERT(w.update(15000, false).kind == WifiEvent::None, "not again until another 10 s");
    e = w.update(20100, false);
    TEST_ASSERT(e.kind == WifiEvent::StillDown && e.downForMs == 20000, "and again");
    TEST_ASSERT(w.update(21000, true).kind == WifiEvent::Connected, "the first connection after boot");
    TEST_ASSERT(w.update(22000, true).kind == WifiEvent::None, "staying up is silent");
    TEST_ASSERT(w.update(30000, false).kind == WifiEvent::Lost, "losing it is said once");
    TEST_ASSERT(w.update(31000, false).kind == WifiEvent::None, "...not on every pass");
    e = w.update(40000, false);
    TEST_ASSERT(e.kind == WifiEvent::StillDown && e.downForMs == 10000, "still down: how long since it was lost");
    e = w.update(45000, true);
    TEST_ASSERT(e.kind == WifiEvent::Reconnected && e.downForMs == 15000, "back: how long it was gone");
    TEST_ASSERT(w.update(46000, true).kind == WifiEvent::None, "quiet again");
}

TEST(wifi_watch_connected_at_once) {
    WifiWatch w;
    TEST_ASSERT(w.update(0, true).kind == WifiEvent::Connected, "up on the very first look");
}

TEST(every_fires_once_per_period) {
    Every e(1000);
    TEST_ASSERT(!e.due(5000), "the first call only starts the clock");
    TEST_ASSERT(!e.due(5999), "not yet");
    TEST_ASSERT(e.due(6000), "a period later");
    TEST_ASSERT(!e.due(6500), "then quiet");
    TEST_ASSERT(e.due(7000), "and again");
    Every w(1000);
    w.due(0xFFFFFF00u);
    TEST_ASSERT(!w.due(0x000001FFu), "767 ms later, across the wrap: not yet");
    TEST_ASSERT(w.due(0x000003FFu), "1279 ms later, across the wrap: due");
}

// ── when to send ─────────────────────────────────────────────────────────

TEST(send_policy_pacing) {
    SendPolicy p(100, 1000);
    TEST_ASSERT(p.decide(0, false, 0) == SendPolicy::Nothing, "no frame seen yet: nothing to say");
    TEST_ASSERT(p.mayLook(0), "before anything was sent the snapshot may be looked at");
    TEST_ASSERT(p.decide(0, true, 5) == SendPolicy::Frame, "the first message goes out at once");
    p.onFrameSent(1000, 5);
    TEST_ASSERT(!p.mayLook(1050), "within the minimum gap: do not even look");
    TEST_ASSERT(p.decide(1050, true, 6) == SendPolicy::Nothing, "a new frame inside the gap waits");
    TEST_ASSERT(p.mayLook(1100), "gap over");
    TEST_ASSERT(p.decide(1100, true, 6) == SendPolicy::Frame, "a new frame after the gap is sent");
    TEST_ASSERT(p.decide(1100, true, 5) == SendPolicy::Nothing, "the same frame as before is not sent again, until the heartbeat");
    p.onFrameSent(1100, 6);
    TEST_ASSERT(p.decide(1999, true, 6) == SendPolicy::Nothing, "no new frame, heartbeat not due");
    TEST_ASSERT(p.decide(2100, true, 6) == SendPolicy::Heartbeat, "no new frame for a second: a heartbeat, so the relay knows we are alive");
    p.onHeartbeatSent(2100);
    TEST_ASSERT(p.sentSeq() == 6, "a heartbeat does not change which frame was sent");
    TEST_ASSERT(p.decide(2200, true, 6) == SendPolicy::Nothing, "and the next heartbeat is a second later");
    TEST_ASSERT(p.decide(2200, true, 7) == SendPolicy::Frame, "a new frame still goes at once");
}

TEST(send_policy_reset_and_wrap) {
    SendPolicy p(100, 1000);
    p.onFrameSent(500, 9);
    p.reset();
    TEST_ASSERT(p.decide(501, true, 9) == SendPolicy::Frame, "after a new connection even an old frame goes out at once");
    TEST_ASSERT(p.sentSeq() == 0, "so the snapshot hands the frame over again");
    SendPolicy w(100, 1000);
    w.onFrameSent(0xFFFFFFF0u, 1);
    TEST_ASSERT(w.decide(0x00000010u, true, 2) == SendPolicy::Nothing, "32 ms after, across the wrap: inside the gap");
    TEST_ASSERT(w.decide(0x00000070u, true, 2) == SendPolicy::Frame, "112 ms after, across the wrap: sent");
}

TEST(backoff_starts_short_doubles_and_caps) {
    TEST_ASSERT_EQ(backoffDelayMs(0, 2000, 30000), 0u, "no failure, no wait");
    TEST_ASSERT_EQ(backoffDelayMs(1, 2000, 30000), 2000u, "the first retry is soon");
    TEST_ASSERT_EQ(backoffDelayMs(2, 2000, 30000), 4000u, "doubles");
    TEST_ASSERT_EQ(backoffDelayMs(3, 2000, 30000), 8000u, "...");
    TEST_ASSERT_EQ(backoffDelayMs(4, 2000, 30000), 16000u, "...");
    TEST_ASSERT_EQ(backoffDelayMs(5, 2000, 30000), 30000u, "capped at the maximum (ANN_RETRY)");
    TEST_ASSERT_EQ(backoffDelayMs(1000000, 2000, 30000), 30000u, "and stays there, with no overflow");
    TEST_ASSERT_EQ(backoffDelayMs(1, 5000, 3000), 3000u, "a maximum below the first delay wins");
    TEST_ASSERT_EQ(backoffDelayMs(3, 1, 1), 1u, "tiny values");
}

// ══════════════════════════════════════════════════════════════════════════
// The connection, against a fake environment
// ══════════════════════════════════════════════════════════════════════════

struct FakeEnv : public IUplinkEnv {
    // clock
    uint32_t now = 1000;
    // the socket, as scripted
    std::vector<bool> openScript;             // results of the successive open() calls; the last one repeats
    std::string openWhy = "connection refused";
    uint32_t openCostMs = 0, sendCostMs = 0;
    size_t openCalls = 0, closeCalls = 0, sendCalls = 0;
    int failSendFrom = -1;                    // send() number N and later write nothing
    int partialSendAt = -1;                   // send() number N writes half
    bool isOpen_ = false, peerClosed = false;
    std::string host; int port = 0;
    std::string sent;                         // everything written to the socket
    std::string incoming;                     // what the relay "sent", waiting to be received
    size_t rxChunk = 4096;
    // the detection loop
    Snapshot snapshot;
    std::vector<uint8_t> frameData;
    size_t snapCalls = 0, framesCopied = 0;
    // the JPEG encoder
    bool jpegOk = true;
    std::string jpeg;
    size_t encodeCalls = 0;
    // the rest
    Telemetry tele;
    std::vector<std::pair<Level, std::string> > logs;
    int reachable = 0;

    FakeEnv() {
        snapshot = snap();
        snapshot.valid = true;
        frameData.assign(96 * 96, 0x42);
        jpeg = std::string("\xff\xd8\xff\xe0 jpeg bytes \xff\xd9", 4 + 12 + 2);
        tele.ip = "192.168.4.37"; tele.rssi = -58; tele.heap = 88000;
    }

    uint32_t nowMs() override { return now; }
    bool open(const std::string& h, int p, uint32_t, std::string& why) override {
        size_t i = openCalls++;
        now += openCostMs;
        host = h; port = p;
        bool ok = openScript.empty() ? true : openScript[i < openScript.size() ? i : openScript.size() - 1];
        if (!ok) { why = openWhy; return false; }
        isOpen_ = true; peerClosed = false; incoming.clear();
        return true;
    }
    bool isOpen() override { return isOpen_ && !(peerClosed && incoming.empty()); }
    size_t send(const uint8_t* data, size_t len, uint32_t) override {
        int n = (int)sendCalls++;
        now += sendCostMs;
        if (!isOpen_ || (failSendFrom >= 0 && n >= failSendFrom)) return 0;
        size_t w = (partialSendAt == n) ? len / 2 : len;
        sent.append((const char*)data, w);
        return w;
    }
    size_t receive(uint8_t* buf, size_t cap) override {
        size_t n = incoming.size();
        if (n > cap) n = cap;
        if (n > rxChunk) n = rxChunk;
        memcpy(buf, incoming.data(), n);
        incoming.erase(0, n);
        return n;
    }
    void close() override { closeCalls++; isOpen_ = false; }
    bool takeSnapshot(Snapshot& s, uint8_t* frame, uint32_t haveSeq) override {
        snapCalls++;
        if (!snapshot.valid) return false;
        s = snapshot;
        if (s.seq != haveSeq) { memcpy(frame, frameData.data(), frameData.size()); framesCopied++; }
        return true;
    }
    bool encodeJpeg(const uint8_t*, std::string& out) override {
        encodeCalls++;
        if (!jpegOk) return false;
        out = jpeg;
        return true;
    }
    Telemetry telemetry() override { return tele; }
    void log(Level l, const std::string& m) override { logs.push_back(std::make_pair(l, m)); }
    void relayReachable() override { reachable++; }

    // ── helpers for the tests ──
    bool logged(Level l, const char* part) const {
        for (size_t i = 0; i < logs.size(); i++) if (logs[i].first == l && has(logs[i].second, part)) return true;
        return false;
    }
    size_t countLogged(Level l, const char* part) const {
        size_t n = 0;
        for (size_t i = 0; i < logs.size(); i++) if (logs[i].first == l && has(logs[i].second, part)) n++;
        return n;
    }
    std::string lastLog() const { return logs.empty() ? std::string() : logs.back().second; }
    void relayAccepts() { incoming += "HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: espcam-detector/1\r\n\r\n"; }
    void relayRefuses(int status, const std::string& reason, const std::string& jsonError) {
        std::string body = jsonError.empty() ? std::string() : "{\"error\":\"" + jsonError + "\"}";
        incoming += "HTTP/1.1 " + std::to_string(status) + " " + reason + "\r\nContent-Type: application/json\r\nContent-Length: " + std::to_string(body.size()) + "\r\nConnection: close\r\n\r\n" + body;
        peerClosed = true;
    }
};

// One message parsed back out of the bytes the session wrote.
struct Wire {
    int type = 0;
    std::string status;
    std::string jpeg;
};

// The messages after the uplink request.
static std::vector<Wire> messagesIn(const std::string& sent) {
    std::vector<Wire> out;
    size_t pos = sent.find("\r\n\r\n");
    if (pos == std::string::npos) return out;
    pos += 4;
    while (pos + 4 <= sent.size()) {
        size_t len = ((size_t)(uint8_t)sent[pos] << 24) | ((size_t)(uint8_t)sent[pos + 1] << 16) | ((size_t)(uint8_t)sent[pos + 2] << 8) | (size_t)(uint8_t)sent[pos + 3];
        if (pos + 4 + len > sent.size() || len < 3) break;
        Wire w;
        w.type = (uint8_t)sent[pos + 4];
        size_t sl = ((size_t)(uint8_t)sent[pos + 5] << 8) | (size_t)(uint8_t)sent[pos + 6];
        w.status = sent.substr(pos + 7, sl);
        w.jpeg = sent.substr(pos + 7 + sl, len - 3 - sl);
        out.push_back(w);
        pos += 4 + len;
    }
    return out;
}

static UplinkConfig ucfg() {
    UplinkConfig c;
    c.host = "192.168.4.9"; c.port = 8080; c.detectorId = "detector-1"; c.apiKey = "s3cret";
    c.report = cfg();
    c.minFrameGapMs = 100; c.heartbeatMs = 1000; c.retryFirstMs = 2000; c.retryMaxMs = 30000;
    c.connectTimeoutMs = 4000; c.answerTimeoutMs = 5000; c.writeStallMs = 3000;
    return c;
}

// A session that is already streaming (accepted by the relay), the way most tests start: connected, the
// 101 read, and the first streaming pass done (so the first message, if there is a frame, is out).
static void bringUp(UplinkSession& s, FakeEnv& env) {
    s.step(true);          // connects, sends the request
    env.relayAccepts();
    s.step(true);          // reads the 101
    s.step(true);          // the first streaming pass
}

// Message i, or an empty one — so a failing assertion never turns into an out-of-range crash.
static Wire wireAt(const std::vector<Wire>& m, size_t i) { return i < m.size() ? m[i] : Wire(); }

// ── bringing the link up ─────────────────────────────────────────────────

TEST(session_waits_for_wifi_and_then_connects_at_once) {
    FakeEnv env;
    UplinkSession s(ucfg(), env);
    s.step(false);
    s.step(false);
    TEST_ASSERT_EQ(env.openCalls, (size_t)0, "no Wi-Fi: no connection attempt");
    TEST_ASSERT(s.state() == UplinkSession::State::WaitingForWifi, "waiting for Wi-Fi");
    TEST_ASSERT(has(s.describe(), "waiting for Wi-Fi"), "and says so");
    s.step(true);
    TEST_ASSERT_EQ(env.openCalls, (size_t)1, "Wi-Fi is up: connects at once");
    TEST_ASSERT(env.host == "192.168.4.9" && env.port == 8080, "to the configured relay");
    TEST_ASSERT_EQ(env.sent, buildUplinkRequest("192.168.4.9", 8080, "detector-1", "s3cret"), "the first thing sent is the uplink request, exactly");
    TEST_ASSERT(s.state() == UplinkSession::State::AwaitingAnswer, "now waiting for the relay's answer");
}

TEST(session_goes_streaming_when_the_relay_says_101) {
    FakeEnv env;
    UplinkSession s(ucfg(), env);
    bringUp(s, env);
    TEST_ASSERT(s.streaming(), "streaming");
    TEST_ASSERT(env.logged(Level::Info, "uplink to the relay at 192.168.4.9:8080 is up (attempt 1)"), "an INFO line says the link is up, where, and which attempt");
    TEST_ASSERT(env.logged(Level::Info, "as 'detector-1'") && env.logged(Level::Info, "up to 10 pictures/s"), "...as which detector and at what rate");
    TEST_ASSERT_EQ(env.reachable, 1, "the log is told the relay is reachable (so queued entries go out)");
    TEST_ASSERT(has(s.describe(), "relay link up for 0s"), "describe() says so");
}

TEST(session_accepts_an_answer_that_arrives_in_pieces) {
    FakeEnv env;
    env.rxChunk = 3;
    UplinkSession s(ucfg(), env);
    s.step(true);
    env.relayAccepts();
    int guard = 0;
    while (!s.streaming() && guard++ < 100) s.step(true);
    TEST_ASSERT(s.streaming(), "a 101 dribbling in three bytes at a time is still understood");
    env.now += 10;
}

TEST(session_ignores_bytes_after_the_head_and_drains_what_the_relay_sends) {
    FakeEnv env;
    UplinkSession s(ucfg(), env);
    s.step(true);
    env.relayAccepts();
    env.incoming += "unexpected extra bytes";
    s.step(true);
    TEST_ASSERT(s.streaming(), "extra bytes after the head do not matter");
    env.incoming += std::string(5000, 'x');
    env.now += 200;
    s.step(true);
    TEST_ASSERT(env.incoming.empty(), "anything the relay sends while streaming is drained so buffers never fill");
    TEST_ASSERT(s.streaming(), "...and ignored");
}

// ── the first messages ───────────────────────────────────────────────────

TEST(session_sends_a_frame_message_with_readings_and_picture) {
    FakeEnv env;
    UplinkSession s(ucfg(), env);
    bringUp(s, env);
    std::vector<Wire> m = messagesIn(env.sent);
    TEST_ASSERT_EQ(m.size(), (size_t)1, "the first message goes out at once");
    TEST_ASSERT_EQ(wireAt(m, 0).type, 1, "a frame message");
    TEST_ASSERT_EQ(wireAt(m, 0).jpeg, env.jpeg, "carrying the encoded picture, byte for byte");
    TEST_ASSERT(has(wireAt(m, 0).status, "\"ip\":\"192.168.4.37\"") && has(wireAt(m, 0).status, "\"rssi\":-58"), "the board's address and signal come from the environment");
    TEST_ASSERT(has(wireAt(m, 0).status, "\"scene\":{\"state\":\"active\",\"brightness\":120,\"motion\":812,\"darkBelow\":40,\"motionAtLeast\":300,\"motionLimit\":300,\"holdS\":10,\"area\":{\"x0\":10,\"y0\":20,\"x1\":60,\"y1\":90}}"), "the gate's readings, thresholds and the motion area");
    TEST_ASSERT(has(wireAt(m, 0).status, "\"gpio\":{\"pin\":13,\"high\":true}"), "the alarm pin level");
    TEST_ASSERT(has(wireAt(m, 0).status, "\"link\":{\"frames\":0,\"jpegFails\":0,\"reconnects\":0,\"heap\":88000}"), "link statistics, with the live heap");
    TEST_ASSERT(env.logged(Level::Info, "first picture sent to the relay (18 bytes of JPEG)"), "the first picture is logged, once the relay actually has it");
    TEST_ASSERT_EQ(s.stats().frames, 1u, "counted");
    TEST_ASSERT_EQ(env.framesCopied, (size_t)1, "the frame was copied out of the snapshot once");
}

TEST(session_paces_frames_and_sends_heartbeats_without_pictures) {
    FakeEnv env;
    UplinkSession s(ucfg(), env);
    bringUp(s, env);
    size_t encodes = env.encodeCalls;

    env.now += 50;  s.step(true);
    TEST_ASSERT_EQ(messagesIn(env.sent).size(), (size_t)1, "inside the minimum gap nothing is sent");

    env.now += 60;  s.step(true);
    TEST_ASSERT_EQ(messagesIn(env.sent).size(), (size_t)1, "the same frame is not sent twice");
    TEST_ASSERT_EQ(env.encodeCalls, encodes, "...nor encoded again");

    env.snapshot.seq = 8; env.snapshot.brightness = 99;
    env.now += 10;  s.step(true);
    std::vector<Wire> m = messagesIn(env.sent);
    TEST_ASSERT_EQ(m.size(), (size_t)2, "a new frame after the gap goes out");
    TEST_ASSERT(has(wireAt(m, 1).status, "\"brightness\":99") && !wireAt(m, 1).jpeg.empty(), "with its own readings and a picture");
    TEST_ASSERT_EQ(env.framesCopied, (size_t)2, "and was copied again");

    env.now += 500;  s.step(true);
    TEST_ASSERT_EQ(messagesIn(env.sent).size(), (size_t)2, "no new frame, heartbeat not due");
    size_t copied = env.framesCopied;
    env.now += 600;  s.step(true);
    m = messagesIn(env.sent);
    TEST_ASSERT_EQ(m.size(), (size_t)3, "no new frame for a second: a heartbeat");
    TEST_ASSERT(wireAt(m, 2).jpeg.empty() && has(wireAt(m, 2).status, "\"brightness\":99"), "readings only, no picture");
    TEST_ASSERT_EQ(env.framesCopied, copied, "a heartbeat does not copy the frame");
    TEST_ASSERT_EQ(s.stats().frames, 2u, "heartbeats are not counted as pictures");
    TEST_ASSERT_EQ(env.countLogged(Level::Info, "first picture"), (size_t)1, "the first-picture line appears once");
}

TEST(session_status_carries_link_statistics) {
    FakeEnv env;
    UplinkSession s(ucfg(), env);
    bringUp(s, env);
    env.snapshot.seq = 8; env.tele.heap = 70000;
    env.now += 200; s.step(true);
    std::vector<Wire> m = messagesIn(env.sent);
    TEST_ASSERT(has(wireAt(m, 1).status, "\"link\":{\"frames\":1,\"jpegFails\":0,\"reconnects\":0,\"heap\":70000}"), "frames sent so far and the heap at that moment");
}

TEST(session_sends_nothing_before_the_first_frame_exists) {
    FakeEnv env;
    env.snapshot.valid = false;
    UplinkSession s(ucfg(), env);
    bringUp(s, env);
    TEST_ASSERT_EQ(messagesIn(env.sent).size(), (size_t)0, "no frame yet: nothing to say");
    TEST_ASSERT(s.streaming(), "but the link stays up");
    env.snapshot.valid = true;
    env.now += 10; s.step(true);
    TEST_ASSERT_EQ(messagesIn(env.sent).size(), (size_t)1, "the first frame goes out as soon as there is one");
}

// ── Wi-Fi network and signal (the dashboard's Wi-Fi line) ────────────────

TEST(wifi_reading_needs_a_name_of_at_most_32_bytes_and_a_connected_signal) {
    TEST_ASSERT(isWifiReading("Home", -61), "an ordinary reading");
    TEST_ASSERT(isWifiReading(std::string(32, 'x'), -127), "the limits are inside");
    TEST_ASSERT(isWifiReading("Home", -1), "the other limit");
    TEST_ASSERT(!isWifiReading("", -61), "no name");
    TEST_ASSERT(!isWifiReading(std::string(33, 'x'), -61), "a name over 32 bytes is not a Wi-Fi name");
    TEST_ASSERT(!isWifiReading("Home", 0), "0 = not connected");
    TEST_ASSERT(!isWifiReading("Home", -128), "below the range");
    TEST_ASSERT(!isWifiReading("Home", 12), "positive");
}

TEST(percent_encode_keeps_unreserved_bytes_and_encodes_all_others) {
    TEST_ASSERT_EQ(percentEncode("HomeNet-5G_v2.~"), std::string("HomeNet-5G_v2.~"), "unreserved bytes stay");
    TEST_ASSERT_EQ(percentEncode("My Net"), std::string("My%20Net"), "a space");
    TEST_ASSERT_EQ(percentEncode("a&b=c#d?e/f%g+h"), std::string("a%26b%3Dc%23d%3Fe%2Ff%25g%2Bh"), "characters that mean something in a URL");
    TEST_ASSERT_EQ(percentEncode("Caf\xC3\xA9"), std::string("Caf%C3%A9"), "UTF-8 byte by byte, upper-case hex");
    TEST_ASSERT_EQ(percentEncode(std::string("a\0b", 3)), std::string("a%00b"), "a zero byte does not end the text");
    TEST_ASSERT_EQ(percentEncode("a\r\nb"), std::string("a%0D%0Ab"), "a line break cannot split the request");
    TEST_ASSERT_EQ(percentEncode(""), std::string(""), "empty stays empty");
}

TEST(view_url_carries_the_network_and_the_signal_when_there_is_a_reading) {
    TEST_ASSERT_EQ(buildViewUrl("192.168.4.9", 8080, "esp-1", "My Net", -61),
                   std::string("http://192.168.4.9:8080/detector/esp-1/view?ssid=My%20Net&rssi=-61"), "network and signal in the query");
}

TEST(view_url_has_no_query_without_a_reading) {
    const std::string plain = "http://192.168.4.9:8080/detector/esp-1/view";
    TEST_ASSERT_EQ(buildViewUrl("192.168.4.9", 8080, "esp-1", "", -61), plain, "no name");
    TEST_ASSERT_EQ(buildViewUrl("192.168.4.9", 8080, "esp-1", "Home", 0), plain, "not connected");
    TEST_ASSERT_EQ(buildViewUrl("192.168.4.9", 8080, "esp-1", std::string(40, 'x'), -50), plain, "a name that is too long");
}

TEST(status_json_carries_the_network_next_to_the_signal) {
    std::string j = buildStatusJson(cfg(), snap(), 1500, "192.168.4.37", -61, 123456, link(), "HomeNet");
    TEST_ASSERT(has(j, "\"rssi\":-61,\"ssid\":\"HomeNet\""), "ssid follows rssi");
}

TEST(status_json_leaves_the_network_out_when_it_is_not_a_reading) {
    TEST_ASSERT(!has(buildStatusJson(cfg(), snap(), 1500, "x", -61, 1, link()), "ssid"), "none given");
    TEST_ASSERT(!has(buildStatusJson(cfg(), snap(), 1500, "x", -61, 1, link(), ""), "ssid"), "empty");
    TEST_ASSERT(!has(buildStatusJson(cfg(), snap(), 1500, "x", 0, 1, link(), "Home"), "ssid"), "not connected (rssi 0)");
    TEST_ASSERT(!has(buildStatusJson(cfg(), snap(), 1500, "x", -61, 1, link(), std::string(33, 'x')), "ssid"), "longer than 32 bytes");
}

TEST(status_json_escapes_the_network_name) {
    std::string j = buildStatusJson(cfg(), snap(), 1500, "x", -61, 1, link(), "a\"b\\c\nd");
    TEST_ASSERT(has(j, "\"ssid\":\"a\\\"b\\\\c\\nd\""), "quote, backslash and line break are escaped, the JSON stays valid");
}

TEST(status_json_with_the_longest_possible_network_still_fits_the_wire_limit) {
    // The worst case: 32 bytes that each need a 6-character escape.
    std::string j = buildStatusJson(cfg(), snap(), 1500, "192.168.255.255", -127, 4294967295u, link(), std::string(32, '\x01'));
    TEST_ASSERT(has(j, "\"ssid\":"), "it is sent");
    TEST_ASSERT(j.size() < MAX_STATUS_BYTES / 2, "far below what the relay refuses");
}

TEST(session_reports_the_network_it_is_on) {
    FakeEnv env;
    env.tele.ssid = "HomeNet";
    UplinkSession s(ucfg(), env);
    bringUp(s, env);
    std::vector<Wire> m = messagesIn(env.sent);
    TEST_ASSERT(has(wireAt(m, 0).status, "\"rssi\":-58,\"ssid\":\"HomeNet\""), "the network comes from the environment, like the signal");
}

TEST(session_without_a_known_network_sends_none) {
    FakeEnv env;
    UplinkSession s(ucfg(), env);
    bringUp(s, env);
    TEST_ASSERT(!has(wireAt(messagesIn(env.sent), 0).status, "ssid"), "nothing is invented");
}

// ── JPEG trouble ─────────────────────────────────────────────────────────

TEST(session_without_a_jpeg_still_reports_the_numbers_and_says_why_there_is_no_picture) {
    FakeEnv env;
    env.jpegOk = false;
    UplinkSession s(ucfg(), env);
    bringUp(s, env);
    std::vector<Wire> m = messagesIn(env.sent);
    TEST_ASSERT_EQ(m.size(), (size_t)1, "the readings are sent anyway");
    TEST_ASSERT(wireAt(m, 0).jpeg.empty(), "without a picture");
    TEST_ASSERT(env.logged(Level::Warn, "could not encode the 96x96 frame as JPEG") && env.logged(Level::Warn, "low on memory"), "a WARN says the encoder failed and what that means");
    TEST_ASSERT_EQ(s.stats().jpegFails, 1u, "counted");
    TEST_ASSERT_EQ(s.stats().frames, 0u, "no picture was sent");
    TEST_ASSERT(!env.logged(Level::Info, "first picture"), "so no first-picture line");
    TEST_ASSERT(has(wireAt(m, 0).status, "\"jpegFails\":1"), "the board tells the relay about the failure in the very message that has no picture");
    env.snapshot.seq = 9; env.now += 200; s.step(true);
    m = messagesIn(env.sent);
    TEST_ASSERT(has(wireAt(m, 1).status, "\"jpegFails\":2"), "...and keeps counting");
    env.jpegOk = true;
    env.snapshot.seq = 10; env.now += 200; s.step(true);
    m = messagesIn(env.sent);
    TEST_ASSERT(!wireAt(m, 2).jpeg.empty() && env.logged(Level::Info, "first picture sent"), "when the encoder recovers pictures flow and the first one is logged");
}

TEST(session_treats_an_oversized_jpeg_as_a_failure) {
    FakeEnv env;
    env.jpeg = std::string(MAX_JPEG_BYTES + 1, 'x');
    env.jpeg[0] = (char)0xff; env.jpeg[1] = (char)0xd8;
    UplinkSession s(ucfg(), env);
    bringUp(s, env);
    TEST_ASSERT(wireAt(messagesIn(env.sent), 0).jpeg.empty(), "a picture the relay would refuse is not sent");
    TEST_ASSERT_EQ(s.stats().jpegFails, 1u, "it counts as a failure");
    TEST_ASSERT(s.streaming(), "and the link is not harmed");
}

// ── when the relay cannot be reached ─────────────────────────────────────

TEST(session_logs_why_it_could_not_connect_and_retries_with_backoff) {
    FakeEnv env;
    env.openScript.push_back(false);
    env.openWhy = "TCP connect to 192.168.4.9:8080 failed (nothing is listening there, a firewall drops it, or the relay is down)";
    UplinkSession s(ucfg(), env);
    s.step(true);
    TEST_ASSERT(s.state() == UplinkSession::State::Backoff, "in backoff");
    TEST_ASSERT(env.logged(Level::Warn, "could not reach the relay at 192.168.4.9:8080: TCP connect to 192.168.4.9:8080 failed"), "a WARN names the relay and the reason the board found");
    TEST_ASSERT(has(env.lastLog(), "retrying in 2 s"), "and when it will try again");
    TEST_ASSERT(has(s.describe(), "relay link down after 1 attempt: could not reach the relay"), "describe() carries the last failure");

    env.now += 1999; s.step(true);
    TEST_ASSERT_EQ(env.openCalls, (size_t)1, "not retried before the delay is over");
    env.now += 1; s.step(true);
    TEST_ASSERT_EQ(env.openCalls, (size_t)2, "retried after 2 s");
    TEST_ASSERT(has(env.lastLog(), "retrying in 4 s"), "the second wait is 4 s");
    env.now += 4000; s.step(true);
    TEST_ASSERT(has(env.lastLog(), "retrying in 8 s"), "then 8");
    env.now += 8000; s.step(true);
    TEST_ASSERT(has(env.lastLog(), "retrying in 16 s"), "then 16");
    env.now += 16000; s.step(true);
    TEST_ASSERT(has(env.lastLog(), "retrying in 30 s"), "then the cap (ANN_RETRY)");
    env.now += 30000; s.step(true);
    TEST_ASSERT(has(env.lastLog(), "retrying in 30 s") && env.openCalls == 6, "and it stays there");
}

TEST(session_connects_when_the_relay_comes_back) {
    FakeEnv env;
    env.openScript.push_back(false);
    env.openScript.push_back(false);
    env.openScript.push_back(true);
    UplinkSession s(ucfg(), env);
    s.step(true);
    env.now += 2000; s.step(true);
    env.now += 4000; s.step(true);
    TEST_ASSERT(s.state() == UplinkSession::State::AwaitingAnswer, "the third attempt got through");
    env.relayAccepts(); s.step(true);
    TEST_ASSERT(s.streaming(), "streaming");
    TEST_ASSERT(env.logged(Level::Info, "(attempt 3)"), "the log says it took three attempts");
}

TEST(session_blocking_connects_do_not_confuse_the_retry_clock) {
    FakeEnv env;
    env.openScript.push_back(false);
    env.openCostMs = 4000;     // a connect that times out takes its time
    UplinkSession s(ucfg(), env);
    s.step(true);
    uint32_t after = env.now;
    env.now = after + 1999; s.step(true);
    TEST_ASSERT_EQ(env.openCalls, (size_t)1, "the retry delay counts from when the failed attempt ENDED");
    env.now = after + 2000; s.step(true);
    TEST_ASSERT_EQ(env.openCalls, (size_t)2, "and then it retries");
}

TEST(session_reports_a_request_that_could_not_be_sent) {
    FakeEnv env;
    env.failSendFrom = 0;
    UplinkSession s(ucfg(), env);
    s.step(true);
    TEST_ASSERT(s.state() == UplinkSession::State::Backoff && env.closeCalls == 1, "the half-open socket is closed");
    TEST_ASSERT(env.logged(Level::Warn, "connected to the relay at 192.168.4.9:8080 but could not send it the uplink request"), "and the log says exactly that");
}

// ── when the relay refuses or does not answer properly ───────────────────

TEST(session_explains_a_wrong_key) {
    FakeEnv env;
    UplinkSession s(ucfg(), env);
    s.step(true);
    env.relayRefuses(401, "Unauthorized", "wrong key: API_KEY on the board must equal camKey in the relay's config.js");
    s.step(true);
    TEST_ASSERT(s.state() == UplinkSession::State::Backoff && env.closeCalls == 1, "refused: closed, backing off");
    TEST_ASSERT(env.logged(Level::Warn, "refused the uplink (HTTP 401)") && env.logged(Level::Warn, "wrong key") && env.logged(Level::Warn, "camKey in the relay's config.js"), "a WARN with the relay's own reason and the fix");
    TEST_ASSERT(!env.logged(Level::Warn, "s3cret"), "the key itself is never logged");
    TEST_ASSERT_EQ(env.reachable, 0, "a 401 refusal does NOT call relayReachable: the relay is not confirmed, so relay-find can still run if the address is wrong");
}

TEST(session_recognises_a_relay_that_predates_the_uplink) {
    FakeEnv env;
    UplinkSession s(ucfg(), env);
    s.step(true);
    env.incoming = "HTTP/1.1 404 Not Found\r\nContent-Type: text/html\r\nContent-Length: 28\r\n\r\n<pre>Cannot GET /detector</pre>";
    env.peerClosed = true;
    s.step(true);
    TEST_ASSERT(env.logged(Level::Warn, "HTTP 404") && env.logged(Level::Warn, "older than this firmware") && env.logged(Level::Warn, "update and restart nodejs/camera-relay"), "an HTML 404 is explained as a too-old relay");
    TEST_ASSERT_EQ(env.reachable, 0, "a 404 from a wrong host does NOT call relayReachable: the relay is not confirmed, so relay-find runs and discovers the real relay");
}

TEST(session_recognises_a_relay_that_just_hangs_up) {
    FakeEnv env;
    UplinkSession s(ucfg(), env);
    s.step(true);
    env.peerClosed = true;      // an old relay closes a connection it has no handler for, without a word
    s.step(true);
    TEST_ASSERT(env.logged(Level::Warn, "hung up without answering the uplink request") && env.logged(Level::Warn, "older than this firmware"), "named for what it is");
    TEST_ASSERT(s.state() == UplinkSession::State::Backoff, "and retried later");
}

TEST(session_gives_up_waiting_for_an_answer) {
    FakeEnv env;
    UplinkSession s(ucfg(), env);
    s.step(true);
    env.now += 4999; s.step(true);
    TEST_ASSERT(s.state() == UplinkSession::State::AwaitingAnswer, "still waiting after 4.999 s");
    env.now += 1; s.step(true);
    TEST_ASSERT(s.state() == UplinkSession::State::Backoff && env.closeCalls == 1, "after 5 s the connection is dropped");
    TEST_ASSERT(env.logged(Level::Warn, "did not answer the uplink request within 5 s") && env.logged(Level::Warn, "wrong HTTP_PORT, or a relay older than this firmware"), "and the log says what that usually means");
}

TEST(session_reports_an_answer_that_is_not_http) {
    FakeEnv env;
    UplinkSession s(ucfg(), env);
    s.step(true);
    env.incoming = "SSH-2.0-OpenSSH_9.2p1\r\n\r\n";
    s.step(true);
    TEST_ASSERT(env.logged(Level::Warn, "did not answer like a web server (not HTTP: 'SSH-2.0-OpenSSH_9.2p1") && env.logged(Level::Warn, "is HTTP_PORT really the relay's HTTP port?"), "the board quotes what it got and hints at a wrong port");
}

// ── losing the link ──────────────────────────────────────────────────────

TEST(session_logs_a_closed_connection_and_reconnects) {
    FakeEnv env;
    UplinkSession s(ucfg(), env);
    bringUp(s, env);
    env.now += 5 * 60000 + 7000;
    env.peerClosed = true;
    s.step(true);
    TEST_ASSERT(s.state() == UplinkSession::State::Backoff, "the close is noticed on the next pass");
    TEST_ASSERT(env.logged(Level::Warn, "lost the connection to the relay at 192.168.4.9:8080 after 5m 07s (the relay closed the connection); it had carried 1 picture — reconnecting"), "how long it was up, why it ended and how much it carried");
    TEST_ASSERT_EQ(s.stats().reconnects, 1u, "counted");

    env.now += 1999; s.step(true);
    TEST_ASSERT_EQ(env.openCalls, (size_t)1, "the first retry waits 2 s");
    env.now += 1; s.step(true);
    TEST_ASSERT_EQ(env.openCalls, (size_t)2, "then reconnects");
    env.relayAccepts(); s.step(true);
    TEST_ASSERT(s.streaming(), "streaming again");
    s.step(true);
    std::vector<Wire> m = messagesIn(env.sent.substr(env.sent.rfind("GET /detector")));
    TEST_ASSERT_EQ(m.size(), (size_t)1, "the first message on the new connection goes out at once, even for an old frame");
    TEST_ASSERT(has(wireAt(m, 0).status, "\"reconnects\":1"), "and tells the relay how often the link was lost");
    TEST_ASSERT(env.countLogged(Level::Info, "first picture") == 2, "each connection logs its first picture");
    TEST_ASSERT_EQ(env.reachable, 2, "the log learns the relay is reachable each time");
}

TEST(session_reports_a_write_that_stalls_or_is_cut_short) {
    {
        FakeEnv env;
        UplinkSession s(ucfg(), env);
        bringUp(s, env);
        env.failSendFrom = (int)env.sendCalls;     // the next send writes nothing
        env.snapshot.seq = 9; env.now += 200; s.step(true);
        TEST_ASSERT(s.state() == UplinkSession::State::Backoff && env.closeCalls == 1, "the link is dropped");
        TEST_ASSERT(env.logged(Level::Warn, "lost the connection") && env.logged(Level::Warn, "the relay stopped accepting data"), "a stalled write is named");
    }
    {
        FakeEnv env;
        UplinkSession s(ucfg(), env);
        bringUp(s, env);
        env.partialSendAt = (int)env.sendCalls;
        env.snapshot.seq = 9; env.now += 200; s.step(true);
        TEST_ASSERT(env.logged(Level::Warn, "only partly written"), "a half-written message means the stream is out of step: dropped, and said");
    }
}

TEST(session_second_failure_after_a_loss_waits_longer) {
    FakeEnv env;
    UplinkSession s(ucfg(), env);
    bringUp(s, env);
    env.peerClosed = true; s.step(true);                    // lost
    env.openScript.push_back(false);
    env.now += 2000; s.step(true);                          // retry fails
    TEST_ASSERT(has(env.lastLog(), "retrying in 4 s"), "the loss counted as the first failure, so the next wait is 4 s");
}

// ── Wi-Fi going away ─────────────────────────────────────────────────────

TEST(session_closes_the_link_when_wifi_drops_and_reconnects_at_once_when_it_is_back) {
    FakeEnv env;
    UplinkSession s(ucfg(), env);
    bringUp(s, env);
    env.now += 100;
    s.step(false);
    TEST_ASSERT(s.state() == UplinkSession::State::WaitingForWifi && env.closeCalls == 1, "the connection is closed");
    TEST_ASSERT(env.logged(Level::Warn, "Wi-Fi is down: the relay connection is closed"), "and the log says why");
    TEST_ASSERT_EQ(s.stats().reconnects, 1u, "counted as a loss");
    size_t logsBefore = env.logs.size();
    s.step(false);
    TEST_ASSERT_EQ(env.logs.size(), logsBefore, "said once, not on every pass");
    env.now += 20000;
    s.step(true);
    TEST_ASSERT_EQ(env.openCalls, (size_t)2, "Wi-Fi is back: reconnects immediately, no backoff (the relay did nothing wrong)");
}

TEST(session_wifi_drop_while_connecting_or_backing_off) {
    FakeEnv env;
    UplinkSession s(ucfg(), env);
    s.step(true);                      // AwaitingAnswer
    s.step(false);
    TEST_ASSERT(s.state() == UplinkSession::State::WaitingForWifi && env.closeCalls == 1, "a half-open attempt is closed");
    TEST_ASSERT_EQ(s.stats().reconnects, 0u, "that was never a link, so no loss");
    env.openScript.push_back(false);
    s.step(true);                      // fails -> Backoff
    s.step(false);
    TEST_ASSERT(s.state() == UplinkSession::State::WaitingForWifi, "backoff is dropped too");
    env.openScript.push_back(true);
    s.step(true);
    TEST_ASSERT_EQ(env.openCalls, (size_t)3, "and Wi-Fi returning starts a fresh attempt at once");
}

// ── the millis() wrap ────────────────────────────────────────────────────

TEST(session_works_across_the_millis_wrap) {
    FakeEnv env;
    env.now = 0xFFFFFF00u;                 // 256 ms before millis() wraps to zero
    env.openScript.push_back(false);
    env.openScript.push_back(true);
    UplinkSession s(ucfg(), env);
    s.step(true);
    TEST_ASSERT(s.state() == UplinkSession::State::Backoff, "failed just before the wrap");
    env.now += 1999; s.step(true);
    TEST_ASSERT_EQ(env.openCalls, (size_t)1, "waits 2 s, across the wrap");
    env.now += 1; s.step(true);
    TEST_ASSERT_EQ(env.openCalls, (size_t)2, "and then retries");
    env.relayAccepts(); s.step(true);
    TEST_ASSERT(s.streaming(), "streaming");
    s.step(true);
    TEST_ASSERT_EQ(messagesIn(env.sent).size(), (size_t)1, "the first message is out");
    env.now += 1000;                       // the clock is now past zero
    env.snapshot.seq = 99;
    s.step(true);
    TEST_ASSERT_EQ(messagesIn(env.sent).size(), (size_t)2, "a new frame is sent after the wrap");
    env.now += 1500;
    s.step(true);
    TEST_ASSERT_EQ(messagesIn(env.sent).size(), (size_t)3, "and a heartbeat follows when no new frame comes");
    TEST_ASSERT(s.streaming(), "all the way");
}

// ── describing the link ──────────────────────────────────────────────────

TEST(session_describes_itself_in_every_state) {
    FakeEnv env;
    UplinkSession s(ucfg(), env);
    TEST_ASSERT(has(s.describe(), "waiting for Wi-Fi"), "before Wi-Fi");
    s.step(true);
    TEST_ASSERT(has(s.describe(), "waiting for the relay's answer"), "while opening");
    env.relayAccepts(); s.step(true);
    s.step(true);                                         // the first picture
    env.snapshot.seq = 9; env.now += 3 * 3600000u + 12 * 60000u; s.step(true);   // and one more, hours later
    TEST_ASSERT(has(s.describe(), "relay link up for 3h 12m, 2 pictures sent, 0 JPEG failures, 0 reconnects"), "streaming: how long, how much, how many failures");
    env.peerClosed = true; s.step(true);
    TEST_ASSERT(has(s.describe(), "relay link down after 1 attempt: lost the connection after 3h 12m (the relay closed the connection)"), "after a loss");
    TEST_ASSERT(has(s.lastFailure(), "lost the connection"), "lastFailure() has it too");
}

// ── the live view gate ──────────────────────────────────────────────

TEST(view_answer_is_parsed_strictly) {
    ViewAnswer a = parseViewAnswer("view=1;stop=0;mins=10");
    TEST_ASSERT(a.ok && a.view && !a.stop && a.minutes == 10, "the relay's answer");
    a = parseViewAnswer("view=0;stop=1;mins=25\n");
    TEST_ASSERT(a.ok && !a.view && a.stop && a.minutes == 25, "a stop, trailing newline and all");
    a = parseViewAnswer(" mins=3 ; stop=0 ; view=1 ");
    TEST_ASSERT(a.ok && a.view && a.minutes == 3, "any order, spaces ignored");
    a = parseViewAnswer("view=1;stop=0");
    TEST_ASSERT(a.ok && a.view && a.minutes == 0, "an answer without a time: 0 = use the default");
    for (const char* bad : { "", "<html>404</html>", "view=2;stop=0", "view=1", "stop=0", "view=1;stop=x", "{\"view\":true}" }) {
        TEST_ASSERT(!parseViewAnswer(bad).ok, bad);
    }
    TEST_ASSERT_EQ(parseViewAnswer("view=1;stop=0;mins=abc").minutes, 0u, "a time that is not a number is not used");
    TEST_ASSERT_EQ(parseViewAnswer("view=1;stop=0;mins=99999").minutes, 0u, "nor a absurdly long one");
    TEST_ASSERT_EQ(parseViewAnswer("view=1;stop=0;mins=-5").minutes, 0u, "nor a negative one");
}

TEST(view_gate_rests_until_asked_and_asks_at_once_at_boot) {
    ViewGate g;
    TEST_ASSERT(!g.live(0) && g.leftS(0) == 0, "not streaming at boot");
    TEST_ASSERT(g.pollDue(5), "the first question goes out at once");
    TEST_ASSERT(g.onAnswer(5, "view=0;stop=0;mins=10"), "an answer");
    TEST_ASSERT(!g.live(6), "nobody is looking: it keeps resting");
    TEST_ASSERT(!g.pollDue(5 + 29999) && g.pollDue(5 + 30000), "and asks again after 30 s");
}

TEST(view_gate_streams_for_the_time_in_the_answer_and_asks_often_meanwhile) {
    ViewGate g;
    g.onAnswer(1000, "view=1;stop=0;mins=10");
    TEST_ASSERT(g.live(1001), "streaming");
    TEST_ASSERT_EQ(g.leftS(1000), 600, "ten minutes");
    TEST_ASSERT_EQ(g.leftS(1000 + 1), 600, "rounded up");
    TEST_ASSERT_EQ(g.leftS(1000 + 599001), 1, "the last second");
    TEST_ASSERT(g.live(1000 + 599999) && !g.live(1000 + 600000), "ends exactly at the deadline, by its own timer");
    TEST_ASSERT(!g.pollDue(1000 + 2999) && g.pollDue(1000 + 3000), "while streaming it asks every 3 s");
}

TEST(view_gate_every_yes_restarts_the_time_and_no_does_not_cut_it_short) {
    ViewGate g;
    g.onAnswer(0, "view=1;stop=0;mins=10");
    g.onAnswer(300000, "view=1;stop=0;mins=10");
    TEST_ASSERT(g.live(300000 + 599999), "the page kept asking: the time restarted");
    g.onAnswer(400000, "view=0;stop=0;mins=10");
    TEST_ASSERT(g.live(400001) && g.live(300000 + 599999), "a person who left (no more asks) does not cut the view short");
    TEST_ASSERT(!g.live(300000 + 600000), "it ends when the time since the last yes is up");
}

TEST(view_gate_stop_ends_it_now) {
    ViewGate g;
    g.onAnswer(0, "view=1;stop=0;mins=10");
    g.onAnswer(3000, "view=0;stop=1;mins=10");
    TEST_ASSERT(!g.live(3001) && g.leftS(3001) == 0, "the OFF button stops the view at once");
    TEST_ASSERT(!g.pollDue(3000 + 29999) && g.pollDue(3000 + 30000), "and it goes back to asking every 30 s");
    g.onAnswer(40000, "view=1;stop=0;mins=10");
    TEST_ASSERT(g.live(40001), "a new ON starts it again");
}

TEST(view_gate_uses_its_default_time_when_the_answer_has_none) {
    ViewGate g(30000, 3000, 10000, 7);
    g.onAnswer(0, "view=1;stop=0");
    TEST_ASSERT_EQ(g.leftS(0), 420, "seven minutes: the default");
}

TEST(view_gate_keeps_its_state_when_the_relay_cannot_be_asked) {
    ViewGate g;
    g.onAnswer(0, "view=1;stop=0;mins=10");
    g.onPollFailed(3000);
    TEST_ASSERT(g.live(3001), "a running view runs on until its own timer ends it");
    TEST_ASSERT(!g.pollDue(3000 + 9999) && g.pollDue(3000 + 10000), "it tries again soon");
    ViewGate idle;
    idle.onPollFailed(100);
    TEST_ASSERT(!idle.live(101) && !idle.pollDue(100 + 9999) && idle.pollDue(100 + 10000), "a resting board that cannot ask stays at rest and retries soon");
    TEST_ASSERT(!idle.onAnswer(200, "<html>Not Found</html>") && !idle.live(201), "an answer that is not one (an older relay) counts as no answer");
    TEST_ASSERT(!idle.pollDue(200 + 9999), "and is retried at the retry pace");
}

TEST(view_gate_works_across_the_millis_wrap) {
    ViewGate g;
    uint32_t t = 0xFFFFFFFFu - 1000;
    g.onAnswer(t, "view=1;stop=0;mins=1");
    TEST_ASSERT(g.live(t + 59999) && !g.live(t + 60000), "the deadline is wrap-safe");
    TEST_ASSERT_EQ(g.leftS(t + 1000), 59, "and so is the time left");
    TEST_ASSERT(g.pollDue(t + 3000), "and the next ask");
}

TEST(session_release_closes_the_link_quietly_and_a_later_step_reconnects_at_once) {
    FakeEnv env;
    UplinkSession s(ucfg(), env);
    bringUp(s, env);
    size_t logs = env.logs.size();
    s.release();
    TEST_ASSERT(env.closeCalls == 1 && !env.isOpen_, "the connection is closed");
    TEST_ASSERT(s.state() == UplinkSession::State::WaitingForWifi, "and the session waits");
    TEST_ASSERT_EQ(s.stats().reconnects, 0u, "resting is not a lost connection");
    TEST_ASSERT_EQ(env.logs.size(), logs, "and nothing is logged as a failure");
    s.release();
    TEST_ASSERT_EQ(env.closeCalls, (size_t)1, "releasing twice closes once");
    env.now += 60000;
    s.step(true);
    TEST_ASSERT_EQ(env.openCalls, (size_t)2, "the view is back: a new connection opens at once, no backoff");
}

TEST(status_json_reports_the_time_left_of_the_live_view) {
    LinkStats l = link();
    TEST_ASSERT(!has(buildStatusJson(cfg(), snap(), 1500, "x", 0, 0, l), "viewLeftS"), "not reported by default");
    l.viewLeftS = 541;
    TEST_ASSERT(has(buildStatusJson(cfg(), snap(), 1500, "x", 0, 0, l), "\"viewLeftS\":541"), "seconds left, for the dashboard's countdown");
    FakeEnv env;
    UplinkSession s(ucfg(), env);
    s.setViewLeftS(300);
    bringUp(s, env);
    std::vector<Wire> m = messagesIn(env.sent);
    TEST_ASSERT(m.size() == 1 && has(wireAt(m, 0).status, "\"viewLeftS\":300"), "the session sends it with every message");
}

TEST(view_gate_streams_all_the_time_for_a_relay_without_the_switch_until_it_is_updated) {
    ViewGate g;
    g.onRelayWithoutSwitch(100);
    TEST_ASSERT(g.live(101) && g.relayWithoutSwitch(), "an older relay: stream, as detectors always did");
    TEST_ASSERT_EQ(g.leftS(101), 0, "no timer to report");
    TEST_ASSERT(!g.pollDue(100 + 59999) && g.pollDue(100 + 60000), "it looks again in a minute");
    g.onAnswer(60100, "view=0;stop=0;mins=10");
    TEST_ASSERT(!g.live(60101) && !g.relayWithoutSwitch(), "the relay was updated: the switch works, nobody is looking, so it rests");
}

// ── the view poll's failures, in words (F-33) ────────────────────────
// A refused or unanswered poll is what keeps a resting detector from ever hearing a WATCH ask. Before
// F-33 it was retried in silence, so a board that could not check in looked exactly like a gone one.

TEST(view_poll_watch_says_once_and_then_at_intervals_while_the_poll_fails) {
    ViewPollWatch w;
    TEST_ASSERT(w.update(1000, false, -1).kind == ViewPollEvent::NoAnswer, "the first failure is said at once");
    TEST_ASSERT(w.update(2000, false, -1).kind == ViewPollEvent::None, "and the repeats are not said");
    TEST_ASSERT(w.update(1000 + 60000, false, -1).kind == ViewPollEvent::None, "nor a minute later (the interval is 5 min)");
    ViewPollEvent e = w.update(1000 + 300000, false, -1);
    TEST_ASSERT(e.kind == ViewPollEvent::NoAnswer && e.failingForMs == 300000, "five minutes in: said again, with how long it has been failing");
    e = w.update(1000 + 600000, false, -1);
    TEST_ASSERT(e.kind == ViewPollEvent::NoAnswer && e.failingForMs == 600000, "still failing ten minutes in");
    e = w.update(1000 + 600001, true, 200);
    TEST_ASSERT(e.kind == ViewPollEvent::Recovered && e.failingForMs == 600001, "the relay answers again: said once, with the length of the outage (from the first failure)");
    TEST_ASSERT(w.update(1000 + 600002, true, 200).kind == ViewPollEvent::None, "a healthy poll says nothing");
    TEST_ASSERT(!w.failing(), "and the watch is quiet again");
}

TEST(view_poll_watch_names_the_kind_of_every_failure) {
    ViewPollWatch w;
    TEST_ASSERT(w.update(0, false, 401).kind == ViewPollEvent::Refused, "an HTTP error is a refusal");
    TEST_ASSERT(w.update(300000, false, 404).kind == ViewPollEvent::LegacySwitch, "404 is the older-relay switch (it has its own words)");
    ViewPollWatch w2;
    TEST_ASSERT(w2.update(0, false, 200).kind == ViewPollEvent::NotOurAnswer, "a 200 that is not an answer of this kind");
    ViewPollWatch w3;
    TEST_ASSERT(w3.update(0, false, -11).kind == ViewPollEvent::NoAnswer, "no answer at all (a transport error)");
    TEST_ASSERT(w3.update(300000, false, 503).kind == ViewPollEvent::Refused, "the cause changed mid-outage: said with its new kind");
}

TEST(view_poll_watch_works_across_the_millis_wrap) {
    ViewPollWatch w;
    uint32_t t = 0xFFFFFFFFu - 2000;
    TEST_ASSERT(w.update(t, false, 401).kind == ViewPollEvent::Refused, "the first failure near the wrap");
    ViewPollEvent e = w.update(t + 300000, false, 401);
    TEST_ASSERT(e.kind == ViewPollEvent::Refused && e.failingForMs == 300000, "and the interval is wrap-safe");
}

TEST(view_poll_words_say_what_broke_and_what_it_costs) {
    ViewPollEvent e; e.kind = ViewPollEvent::NoAnswer;
    std::string s = describeViewPollEvent(e, "192.168.1.5", 8080, "connection refused");
    TEST_ASSERT(has(s, "could not reach the relay at 192.168.1.5:8080 (connection refused)"), "the address and the transport error");
    TEST_ASSERT(has(s, "relay down, wrong SERVER_HOST/HTTP_PORT, or a firewall"), "the usual causes");
    TEST_ASSERT(has(s, "a WATCH ask cannot reach the board"), "what the outage costs the dashboard");
    TEST_ASSERT(!has(s, "failing for"), "the first line of an outage does not say how long");

    e.failingForMs = 13 * 3600 * 1000u + 22 * 60 * 1000u;
    s = describeViewPollEvent(e, "192.168.1.5", 8080, "");
    TEST_ASSERT(has(s, "(the view polls have been failing for 13h 22m)"), "a repeated line carries the length of the outage");
    TEST_ASSERT(!has(s, " ()"), "no empty parentheses when there is no transport error");

    e.kind = ViewPollEvent::Refused; e.status = 401;
    s = describeViewPollEvent(e, "192.168.1.5", 8080, "wrong key: API_KEY on the board must equal camKey in the relay's config.js");
    TEST_ASSERT(has(s, "refused the view poll (HTTP 401)"), "the refusal and its code");
    TEST_ASSERT(has(s, "API_KEY on the board must equal camKey"), "the fix, mirroring the uplink's refusal hint");

    e.status = 429;
    s = describeViewPollEvent(e, "192.168.1.5", 8080, "too many wrong keys from this address: locked out, try again in 55 s");
    TEST_ASSERT(has(s, "locked out after wrong keys"), "a lockout is explained as such");

    e.status = 503;
    s = describeViewPollEvent(e, "192.168.1.5", 8080, "the relay already knows 64 detectors and accepts no more");
    TEST_ASSERT(has(s, "cannot take this detector's view poll (HTTP 503)"), "a full relay is said as such");

    e.status = 500; e.failingForMs = 0;
    s = describeViewPollEvent(e, "192.168.1.5", 8080, "no reason given");
    TEST_ASSERT(has(s, "HTTP 500") && has(s, "update nodejs/camera-relay and this firmware"), "an unexpected code says to update");

    e.kind = ViewPollEvent::NotOurAnswer; e.status = 200; e.failingForMs = 0;
    s = describeViewPollEvent(e, "192.168.1.5", 8080, "<html>Router Admin</html>");
    TEST_ASSERT(has(s, "does not understand ('<html>Router Admin</html>')"), "the foreign answer is quoted");
    TEST_ASSERT(has(s, "probably a relay older than this firmware"), "and its likely cause");

    e.kind = ViewPollEvent::LegacySwitch; e.status = 404;
    s = describeViewPollEvent(e, "192.168.1.5", 8080, "");
    TEST_ASSERT(has(s, "has no live view switch (HTTP 404)") && has(s, "streams all the time"), "the legacy state is announced, not hidden");

    e.kind = ViewPollEvent::Recovered; e.failingForMs = 65000;
    s = describeViewPollEvent(e, "192.168.1.5", 8080, "");
    TEST_ASSERT(has(s, "answered again (it had been failing for 1m 05s)"), "the recovery, with the outage's length");

    e.kind = ViewPollEvent::None;
    TEST_ASSERT(describeViewPollEvent(e, "x", 1).empty(), "None has no words");
    e.kind = ViewPollEvent::Recovered;
    TEST_ASSERT(viewPollEventLevel(e) == Level::Info, "a recovery is a note");
    e.kind = ViewPollEvent::LegacySwitch;
    TEST_ASSERT(viewPollEventLevel(e) == Level::Info, "the legacy switch is a note too");
    e.kind = ViewPollEvent::Refused; e.status = 401;
    TEST_ASSERT(viewPollEventLevel(e) == Level::Warn, "a refusal is a warning");
}

int main() {
    RUN_TEST(json_strings_are_escaped);
    RUN_TEST(log_url);
    RUN_TEST(gate_names_and_mapping);
    RUN_TEST(status_json_carries_everything_the_dashboard_shows);
    RUN_TEST(status_json_carries_the_motion_area_in_the_scene_object_whatever_its_size);
    RUN_TEST(append_base64_encodes_the_standard_alphabet);
    RUN_TEST(status_json_leaves_the_motion_map_out_while_it_is_off);
    RUN_TEST(status_json_carries_the_motion_map_in_the_scene_object_while_it_is_valid);
    RUN_TEST(status_json_sends_no_map_that_does_not_match_its_declared_shape);
    RUN_TEST(fit_map_for_wire_passes_a_map_that_fits_through_unchanged);
    RUN_TEST(fit_map_for_wire_regroups_a_dense_raster_to_the_strongest_change_per_block);
    RUN_TEST(fit_map_for_wire_handles_blocks_that_run_past_the_fine_grid);
    RUN_TEST(status_json_regroups_the_motion_map_that_would_not_fit_the_wire);
    RUN_TEST(strip_map_key_removes_the_map_and_nothing_else);
    RUN_TEST(status_json_with_its_largest_fields_and_a_capped_map_still_fits_the_wire);
    RUN_TEST(status_json_carries_both_the_set_motion_threshold_and_the_one_in_force);
    RUN_TEST(status_json_scores);
    RUN_TEST(status_json_other_states);
    RUN_TEST(frame_message_layout_is_what_the_relay_reads);
    RUN_TEST(frame_message_without_a_picture_is_a_heartbeat);
    RUN_TEST(frame_message_refuses_what_the_relay_would_refuse);
    RUN_TEST(uplink_request_is_what_the_relay_expects);
    RUN_TEST(json_error_extraction);
    RUN_TEST(uplink_head_accepted);
    RUN_TEST(uplink_head_incomplete);
    RUN_TEST(uplink_head_refused_reads_the_relays_reason);
    RUN_TEST(uplink_head_refused_without_json);
    RUN_TEST(uplink_head_malformed);
    RUN_TEST(uplink_head_closed_silently);
    RUN_TEST(refusals_are_explained_with_what_to_do);
    RUN_TEST(wifi_status_names);
    RUN_TEST(camera_errors_come_with_the_likely_cure);
    RUN_TEST(durations);
    RUN_TEST(wifi_watch_turns_transitions_into_events);
    RUN_TEST(wifi_watch_connected_at_once);
    RUN_TEST(every_fires_once_per_period);
    RUN_TEST(send_policy_pacing);
    RUN_TEST(send_policy_reset_and_wrap);
    RUN_TEST(backoff_starts_short_doubles_and_caps);
    RUN_TEST(session_waits_for_wifi_and_then_connects_at_once);
    RUN_TEST(session_goes_streaming_when_the_relay_says_101);
    RUN_TEST(session_accepts_an_answer_that_arrives_in_pieces);
    RUN_TEST(session_ignores_bytes_after_the_head_and_drains_what_the_relay_sends);
    RUN_TEST(session_sends_a_frame_message_with_readings_and_picture);
    RUN_TEST(session_paces_frames_and_sends_heartbeats_without_pictures);
    RUN_TEST(session_status_carries_link_statistics);
    RUN_TEST(wifi_reading_needs_a_name_of_at_most_32_bytes_and_a_connected_signal);
    RUN_TEST(percent_encode_keeps_unreserved_bytes_and_encodes_all_others);
    RUN_TEST(view_url_carries_the_network_and_the_signal_when_there_is_a_reading);
    RUN_TEST(view_url_has_no_query_without_a_reading);
    RUN_TEST(status_json_carries_the_network_next_to_the_signal);
    RUN_TEST(status_json_leaves_the_network_out_when_it_is_not_a_reading);
    RUN_TEST(status_json_escapes_the_network_name);
    RUN_TEST(status_json_with_the_longest_possible_network_still_fits_the_wire_limit);
    RUN_TEST(session_reports_the_network_it_is_on);
    RUN_TEST(session_without_a_known_network_sends_none);
    RUN_TEST(session_sends_nothing_before_the_first_frame_exists);
    RUN_TEST(session_without_a_jpeg_still_reports_the_numbers_and_says_why_there_is_no_picture);
    RUN_TEST(session_treats_an_oversized_jpeg_as_a_failure);
    RUN_TEST(session_logs_why_it_could_not_connect_and_retries_with_backoff);
    RUN_TEST(session_connects_when_the_relay_comes_back);
    RUN_TEST(session_blocking_connects_do_not_confuse_the_retry_clock);
    RUN_TEST(session_reports_a_request_that_could_not_be_sent);
    RUN_TEST(session_explains_a_wrong_key);
    RUN_TEST(session_recognises_a_relay_that_predates_the_uplink);
    RUN_TEST(session_recognises_a_relay_that_just_hangs_up);
    RUN_TEST(session_gives_up_waiting_for_an_answer);
    RUN_TEST(session_reports_an_answer_that_is_not_http);
    RUN_TEST(session_logs_a_closed_connection_and_reconnects);
    RUN_TEST(session_reports_a_write_that_stalls_or_is_cut_short);
    RUN_TEST(session_second_failure_after_a_loss_waits_longer);
    RUN_TEST(session_closes_the_link_when_wifi_drops_and_reconnects_at_once_when_it_is_back);
    RUN_TEST(session_wifi_drop_while_connecting_or_backing_off);
    RUN_TEST(session_works_across_the_millis_wrap);
    RUN_TEST(session_describes_itself_in_every_state);
    RUN_TEST(view_answer_is_parsed_strictly);
    RUN_TEST(view_gate_rests_until_asked_and_asks_at_once_at_boot);
    RUN_TEST(view_gate_streams_for_the_time_in_the_answer_and_asks_often_meanwhile);
    RUN_TEST(view_gate_every_yes_restarts_the_time_and_no_does_not_cut_it_short);
    RUN_TEST(view_gate_stop_ends_it_now);
    RUN_TEST(view_gate_uses_its_default_time_when_the_answer_has_none);
    RUN_TEST(view_gate_keeps_its_state_when_the_relay_cannot_be_asked);
    RUN_TEST(view_gate_works_across_the_millis_wrap);
    RUN_TEST(session_release_closes_the_link_quietly_and_a_later_step_reconnects_at_once);
    RUN_TEST(status_json_reports_the_time_left_of_the_live_view);
    RUN_TEST(view_gate_streams_all_the_time_for_a_relay_without_the_switch_until_it_is_updated);
    RUN_TEST(view_poll_watch_says_once_and_then_at_intervals_while_the_poll_fails);
    RUN_TEST(view_poll_watch_names_the_kind_of_every_failure);
    RUN_TEST(view_poll_watch_works_across_the_millis_wrap);
    RUN_TEST(view_poll_words_say_what_broke_and_what_it_costs);
    return test::summarize();
}
