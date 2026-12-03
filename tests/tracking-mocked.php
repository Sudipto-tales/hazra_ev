<?php
// Run: php tests/tracking-mocked.php. Uses a throwaway file-backed SQLite DB so
// the forked request children can share it; never touches an application DB.
//
// Covers the mock-location flag and distance algorithm v4 (migration 039):
//
//   A  wire: tuple slot 7 `isMocked` and object key `isMocked` — 6-, 7- and
//      8-slot tuples and the object form, with the flag absent, null, true and
//      false. Absent/null is false, so an older app's batch means exactly what
//      it meant before. The flag is stored per fix on location_fixes.is_mocked.
//   B  open/close: the session `fix` object carries isMocked too; new sessions
//      are stamped v4; `mockedFixCount` is presented on the session object.
//   C  derivation, EVERY algo version: mocked fixes are stored (never JUMP-
//      rejected) but excluded from verified distance, form no stop, and a
//      mocked stretch reads as a GPS gap.
//   D  v4 headline = max(client, verified), both directions, NULL fallback;
//      rollup, day route and live day all agree.
//   E  a v3 row is unchanged: without mocked fixes it derives exactly as
//      before 039, and its headline is still the client figure alone.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../config/migration.php';
require_once __DIR__ . '/../config/migrate.php';
require_once __DIR__ . '/../core/ApiRequest.php';
require_once __DIR__ . '/../core/ApiController.php';
require_once __DIR__ . '/../api/support/bootstrap.php';
require_once __DIR__ . '/../api/controllers/TrackingController.php';

function db_query($sql, $params = []) { global $pdo; $q = $pdo->prepare(Dialect::dml($sql)); $q->execute($params); return $q; }
function db_fetch_one($sql, $params = []) { return db_query($sql, $params)->fetch(PDO::FETCH_ASSOC); }
function db_fetch_all($sql, $params = []) { return db_query($sql, $params)->fetchAll(PDO::FETCH_ASSOC); }
function db_execute($sql, $params = []) { return db_query($sql, $params)->rowCount(); }
function check($condition, $message) { if (!$condition) throw new RuntimeException($message); }
function near(float $actual, float $expected, float $tolerance, string $what): void {
    check(abs($actual - $expected) <= $tolerance,
        sprintf('%s: expected %.4f ± %.4f, got %.4f', $what, $expected, $tolerance, $actual));
}

$DBFILE = tempnam(sys_get_temp_dir(), 'mocked') . '.sqlite';

$pdo = new PDO('sqlite:' . $DBFILE, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA foreign_keys = ON');
Dialect::boot($pdo, 'sqlite');

foreach (migration_files() as $file) {
    $class = migration_class($file);
    if ($class !== null && is_subclass_of($class, Migration::class)) {
        (new $class($pdo))->up();
    }
}

$now = gmdate(Wire::TS);
// weekend_days '[]' so openSession's NON_WORKING_DAY guard never depends on
// which weekday the suite happens to run.
db_execute("INSERT INTO organizations (id, name, timezone, weekend_days, created_at) VALUES (?, ?, ?, '[]', ?)",
    ['org', 'Hazra EV', 'UTC', $now]);
db_execute('INSERT INTO users (id, org_id, role, name, email, password_hash, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
    ['emp1', 'org', 'employee', 'Rep One', 'emp1@test.example', password_hash('x', PASSWORD_BCRYPT), $now, $now]);

$emp1 = ['id' => 'emp1', 'org_id' => 'org', 'role' => 'employee'];
Ctx::impersonate($emp1);

// The column exists, is NOT NULL and defaults to 0 (existing rows are real).
$col = null;
foreach (db_fetch_all('PRAGMA table_info(location_fixes)') as $c) { if ($c['name'] === 'is_mocked') { $col = $c; } }
check($col !== null, '039 must add location_fixes.is_mocked');
check((int) $col['notnull'] === 1 && (string) $col['dflt_value'] === '0', 'is_mocked must be NOT NULL DEFAULT 0');
check(Engine::DISTANCE_ALGO_VERSION === 4, 'New sessions must be stamped v4');

/** Runs one controller call in a forked child so the Envelope's exit() does not end the suite. */
function request(string $controller, string $method, array $post, array $principal, array $params = []): array {
    global $DBFILE;
    $tmp = tempnam(sys_get_temp_dir(), 'resp');
    $pid = pcntl_fork();
    if ($pid === 0) {
        $GLOBALS['pdo'] = new PDO('sqlite:' . $DBFILE, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $GLOBALS['pdo']->exec('PRAGMA foreign_keys = ON');
        Dialect::boot($GLOBALS['pdo'], 'sqlite');
        $_SERVER = array_merge($_SERVER, ['CONTENT_TYPE' => 'application/x-www-form-urlencoded']);
        $_POST = $post;
        $_GET = [];
        Ctx::impersonate($principal);
        ob_start();
        register_shutdown_function(function () use ($tmp) {
            $code = http_response_code();
            $body = ob_get_contents();
            ob_end_clean();
            file_put_contents($tmp, json_encode(['status' => $code === false ? 200 : $code, 'body' => $body]));
        });
        $instance = new $controller();
        if ($params) {
            // V1Controller reads route params through param(); set them the
            // way the router does.
            $ref = new ReflectionObject($instance);
            while ($ref && !$ref->hasProperty('routeParams')) { $ref = $ref->getParentClass(); }
            if ($ref) { $p = $ref->getProperty('routeParams'); $p->setAccessible(true); $p->setValue($instance, $params); }
        }
        $instance->{$method}();
        exit;
    }
    pcntl_waitpid($pid, $st);
    $out = json_decode(file_get_contents($tmp), true);
    @unlink($tmp);
    $out['json'] = $out['body'] === '' ? null : json_decode($out['body'], true);
    return $out;
}

function mockedOf(string $clientId): ?int {
    $row = db_fetch_one('SELECT is_mocked FROM location_fixes WHERE client_id = ?', [$clientId]);
    return $row ? (int) $row['is_mocked'] : null;
}

// =============================================== B (part 1) — open, object form
$t0 = time() - 3600;
$open = request('TrackingController', 'openSession', [
    'clientId' => 'sess-a',
    'fix' => ['id' => 'open-fix', 'latitude' => 22.5700, 'longitude' => 88.3600, 'accuracy' => 10,
              'speedKmh' => 0, 'recordedAt' => gmdate(Wire::TS, $t0)],   // isMocked absent
], $emp1);
check($open['status'] === 201, 'openSession should 201, got ' . $open['status'] . ' ' . $open['body']);
$sessionId = $open['json']['data']['id'];
check($open['json']['data']['distanceAlgoVersion'] === 4, 'a new session must present distanceAlgoVersion 4');
check($open['json']['data']['mockedFixCount'] === 0, 'an opening fix without isMocked must count 0 mocked');
check(mockedOf('open-fix') === 0, 'object form, isMocked absent, must store 0');

// ================================================= A — tuples and object form
$p = fn(int $i) => [22.5700 + $i * 0.0001, 88.3600];       // ~11 m steps: never a JUMP
$t = fn(int $i) => $t0 + 10 * $i;

$batch = [
    // 6-slot — the oldest client: no heading, no flag.
    [$p(1)[0], $p(1)[1], $t(1), 10, 5.0, 'six'],
    // 7-slot — heading only.
    [$p(2)[0], $p(2)[1], $t(2), 10, 5.0, 'seven', 90.0],
    // 8-slot, every flag reading.
    [$p(3)[0], $p(3)[1], $t(3), 10, 5.0, 'eight-null', 90.0, null],
    [$p(4)[0], $p(4)[1], $t(4), 10, 5.0, 'eight-false', 90.0, false],
    [$p(5)[0], $p(5)[1], $t(5), 10, 5.0, 'eight-true', 90.0, true],
    [$p(6)[0], $p(6)[1], $t(6), 10, 5.0, 'eight-true-noheading', null, true],
    // Loose encodings a form/JSON layer may produce.
    [$p(7)[0], $p(7)[1], $t(7), 10, 5.0, 'eight-str-true', null, 'true'],
    [$p(8)[0], $p(8)[1], $t(8), 10, 5.0, 'eight-garbage', null, 'maybe'],
    // Object form.
    ['id' => 'obj-absent', 'latitude' => $p(9)[0],  'longitude' => $p(9)[1],  'accuracy' => 10, 'recordedAt' => gmdate(Wire::TS, $t(9))],
    ['id' => 'obj-null',   'latitude' => $p(10)[0], 'longitude' => $p(10)[1], 'accuracy' => 10, 'recordedAt' => gmdate(Wire::TS, $t(10)), 'isMocked' => null],
    ['id' => 'obj-true',   'latitude' => $p(11)[0], 'longitude' => $p(11)[1], 'accuracy' => 10, 'recordedAt' => gmdate(Wire::TS, $t(11)), 'isMocked' => true],
    ['id' => 'obj-false',  'latitude' => $p(12)[0], 'longitude' => $p(12)[1], 'accuracy' => 10, 'recordedAt' => gmdate(Wire::TS, $t(12)), 'isMocked' => false],
];

$post = request('TrackingController', 'locations', ['sessionId' => $sessionId, 'fixes' => $batch], $emp1);
check($post['status'] === 200, 'mixed batch should 200, got ' . $post['status'] . ' ' . $post['body']);
check(array_keys($post['json']['data']) === ['accepted', 'rejected'], 'data shape must stay {accepted, rejected}');
check(count($post['json']['data']['accepted']) === count($batch) && $post['json']['data']['rejected'] === [],
    'every fix must be accepted — a mocked fix is stored, never rejected: ' . $post['body']);

$expected = [
    'six' => 0, 'seven' => 0, 'eight-null' => 0, 'eight-false' => 0,
    'eight-true' => 1, 'eight-true-noheading' => 1, 'eight-str-true' => 1, 'eight-garbage' => 0,
    'obj-absent' => 0, 'obj-null' => 0, 'obj-true' => 1, 'obj-false' => 0,
];
foreach ($expected as $clientId => $flag) {
    check(mockedOf($clientId) === $flag, "{$clientId}: is_mocked should be {$flag}, got " . var_export(mockedOf($clientId), true));
}
check(abs((float) db_fetch_one("SELECT heading_deg FROM location_fixes WHERE client_id = 'seven'")['heading_deg'] - 90.0) < 0.001,
    'slot 6 still persists beside the new slot 7');

// A mocked teleport is NOT a JUMP in v4 (it is stored as evidence) and does not
// become the anchor: the next REAL fix, near the real chain, is still accepted.
$teleport = request('TrackingController', 'locations', ['sessionId' => $sessionId, 'fixes' => [
    [23.5700, 89.3600, $t(13), 5, 0.0, 'teleport', null, true],
    [$p(13)[0], $p(13)[1], $t(14), 10, 5.0, 'after-teleport'],
]], $emp1);
check($teleport['json']['data']['accepted'] === ['teleport', 'after-teleport'],
    'a v4 mocked teleport is stored and the following real fix is not rejected: ' . $teleport['body']);
check(mockedOf('teleport') === 1, 'the teleport is stored flagged');

// An unflagged teleport is still a JUMP — nothing about the real-fix gate moved.
$jump = request('TrackingController', 'locations', ['sessionId' => $sessionId, 'fixes' => [
    [23.5700, 89.3600, $t(15), 5, 0.0, 'real-jump'],
]], $emp1);
check($jump['json']['data']['rejected'] === [['id' => 'real-jump', 'reason' => 'JUMP']], 'a real teleport is still a JUMP');

// ============================================== B (part 2) — close, object form
$close = request('TrackingController', 'closeSession', [
    'reason' => 'end',
    'fix' => ['id' => 'close-fix', 'latitude' => $p(14)[0], 'longitude' => $p(14)[1], 'accuracy' => 10,
              'recordedAt' => gmdate(Wire::TS, $t(16)), 'isMocked' => true],
    'endedAt' => gmdate(Wire::TS, $t(17)),
], $emp1, ['id' => $sessionId]);
check($close['status'] === 200, 'closeSession should 200, got ' . $close['status'] . ' ' . $close['body']);
check(mockedOf('close-fix') === 1, 'close fix object with isMocked true must store 1');
check($close['json']['data']['mockedFixCount'] === 6,
    'mockedFixCount must count all six stored mocked fixes (4 batch + teleport + close), got ' . $close['json']['data']['mockedFixCount']);

// The replay of an open (same clientId) presents the count too.
$replay = request('TrackingController', 'openSession', ['clientId' => 'sess-a', 'fix' => ['latitude' => 0, 'longitude' => 0]], $emp1);
check($replay['json']['data']['mockedFixCount'] === 6, 'the clientId replay must present the same mockedFixCount');

// Present without the count column (a caller that did not select it) reads 0,
// and every other key is unchanged.
$bare = Present::session(db_fetch_one('SELECT * FROM work_sessions WHERE id = ?', [$sessionId]));
check($bare['mockedFixCount'] === 0, 'a row without mocked_fix_count presents 0');
check(array_keys($bare) === ['id', 'index', 'startTime', 'endTime', 'distanceKm', 'locationPoints',
    'startLatitude', 'startLongitude', 'verifiedDistanceKm', 'incompleteDistanceKm', 'gpsCoveragePercent',
    'distanceAlgoVersion', 'clientDistanceKm', 'mockedFixCount'], 'mockedFixCount must be the only new key');

// A v3 session still open across the deploy, fed by the new app: the flag is
// stored, a mocked teleport is never JUMP-rejected and never the anchor —
// the rule is per fix, not per algo version.
db_execute('INSERT INTO work_sessions (id, employee_id, client_id, work_date, seq, started_at, start_lat, start_lng, distance_algo_version)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', ['v3-live', 'emp1', 'v3-live-c', gmdate('Y-m-d'), 9, gmdate(Wire::TS, $t0), 22.57, 88.36, 3]);
$v3post = request('TrackingController', 'locations', ['sessionId' => 'v3-live', 'fixes' => [
    [22.5700, 88.3600, $t(1), 10, 5.0, 'v3-real'],
    [23.5700, 89.3600, $t(2), 10, 5.0, 'v3-teleport', null, true],
    [22.5701, 88.3600, $t(3), 10, 5.0, 'v3-after'],
]], $emp1);
check($v3post['json']['data']['accepted'] === ['v3-real', 'v3-teleport', 'v3-after'] && mockedOf('v3-teleport') === 1,
    'a v3 session stores a mocked teleport flagged and keeps the next real fix: ' . $v3post['body']);
check((float) db_fetch_one("SELECT verified_distance_km FROM work_sessions WHERE id = 'v3-live'")['verified_distance_km'] < 0.05,
    'the v3 teleport adds no distance');

// ===================================================== C/D/E — the derivation
$date = '2026-10-05';
$base = strtotime($date . 'T07:00:00Z');
$fixSeq = 0;

function at(float $northM, float $eastM = 0): array {
    return [22.5700 + $northM / 111_320.0, 88.3600 + $eastM / (111_320.0 * cos(deg2rad(22.57)))];
}
function makeSession(string $id, int $seq, int $algo, ?float $client = null, string $date = '2026-10-05'): void {
    db_execute('INSERT INTO work_sessions (id, employee_id, client_id, work_date, seq, started_at, start_lat, start_lng, distance_algo_version, client_distance_km)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$id, 'emp1', $id . '-c', $date, $seq, $date . 'T07:00:00Z', 22.57, 88.36, $algo, $client]);
}
function addFix(string $sessionId, array $pt, int $second, bool $mocked = false, string $date = '2026-10-05'): void {
    global $fixSeq;
    $ts = gmdate('Y-m-d\TH:i:s\Z', strtotime($date . 'T07:00:00Z') + $second);
    db_execute('INSERT INTO location_fixes (session_id, employee_id, client_id, recorded_at, received_at, lat, lng, accuracy_m, speed_kmh, source, is_mocked)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$sessionId, 'emp1', 'd-' . (++$fixSeq), $ts, $ts, $pt[0], $pt[1], 10, 0, 'STREAM', $mocked ? 1 : 0]);
}
/** The same chain into a session: 0..2 km real at 200 m/20 s, plus 6 mocked fixes 3 km east. */
function fillChain(string $sessionId): void {
    for ($i = 0; $i <= 10; $i++) {
        addFix($sessionId, at($i * 200), $i * 20);
        if ($i === 5) {
            for ($k = 1; $k <= 3; $k++) { addFix($sessionId, at($i * 200, 3000 + $k * 100), $i * 20 + $k * 2, true); }
        }
    }
    for ($k = 1; $k <= 3; $k++) { addFix($sessionId, at(2000, 3000 + $k * 100), 200 + $k * 5, true); }
}

// C — verified excludes mocked; the mocked detours are stored and counted.
makeSession('v4', 1, 4);
fillChain('v4');
Engine::refreshSession('v4');
$v4 = db_fetch_one("SELECT *, " . Engine::MOCKED_FIX_COUNT_SQL . " FROM work_sessions WHERE id = 'v4'");
near((float) $v4['verified_distance_km'], 2.0, 0.02, 'v4 verified must exclude the mocked detour');
near((float) $v4['distance_km'], 2.0, 0.02, 'v4 with no odometer falls back to verified');
check((int) $v4['point_count'] === 17, 'point_count stays the RAW stored count, mocked included');
check((int) $v4['mocked_fix_count'] === 6, 'six mocked fixes stored');
check(Present::session($v4)['mockedFixCount'] === 6, 'mockedFixCount is presented');
near((float) $v4['gps_coverage_percent'], 100.0, 0.01, 'interleaved mocked fixes do not open a gap between dense real fixes');

// C — the very same chain on a v3 row: mocked fixes are excluded there too
// (every version), and the result is exactly v3 over the real fixes alone —
// the v3 branch itself did not change.
makeSession('v3', 2, 3);
fillChain('v3');
Engine::refreshSession('v3');
$v3 = db_fetch_one("SELECT * FROM work_sessions WHERE id = 'v3'");
$realOnly = array_map(
    static fn(array $f) => ['lat' => $f['lat'], 'lng' => $f['lng'], 'accuracy_m' => $f['accuracy_m'],
                            'recorded_at' => $f['recorded_at'], 'source' => $f['source']],   // a pre-039 shaped row
    db_fetch_all("SELECT * FROM location_fixes WHERE session_id = 'v3' AND is_mocked = 0 ORDER BY recorded_at, id"),
);
$asBefore = Engine::chainDistance($realOnly, 3);
near((float) $v3['verified_distance_km'], $asBefore['verifiedKm'], 0.00005, 'v3 over its real fixes is exactly v3 as before 039');
near((float) $v3['verified_distance_km'], 2.0, 0.02, 'on v3 the mocked detour is excluded too');

// E — a v3 row with no mocked fixes (every row before 039) is byte-identical,
// and so is v1.
makeSession('v3clean', 3, 3, null, '2026-10-08');
makeSession('v1clean', 1, 1, null, '2026-10-09');
makeSession('v1mock', 2, 1, null, '2026-10-09');
foreach ($realOnly as $i => $f) {
    $sec = (int) (strtotime($f['recorded_at']) - $base);
    addFix('v3clean', [(float) $f['lat'], (float) $f['lng']], $sec, false, '2026-10-08');
    addFix('v1clean', [(float) $f['lat'], (float) $f['lng']], $sec, false, '2026-10-09');
}
fillChain('v1mock');
Engine::refreshSession('v3clean');
Engine::refreshSession('v1clean');
Engine::refreshSession('v1mock');
$v3clean = db_fetch_one("SELECT * FROM work_sessions WHERE id = 'v3clean'");
check(round($asBefore['verifiedKm'], 4) === (float) $v3clean['verified_distance_km']
    && round($asBefore['incompleteKm'], 4) === (float) $v3clean['incomplete_distance_km']
    && $asBefore['coveragePercent'] === (float) $v3clean['gps_coverage_percent'],
    'a v3 row without mocked fixes derives exactly as before');
near((float) db_fetch_one("SELECT distance_km FROM work_sessions WHERE id = 'v1mock'")['distance_km'],
    (float) db_fetch_one("SELECT distance_km FROM work_sessions WHERE id = 'v1clean'")['distance_km'], 0.00005,
    'v1: mocked fixes excluded too — same figure as the real chain alone');

// D — headline = max(client, verified), both directions, and v3 unchanged.
db_execute("UPDATE work_sessions SET client_distance_km = 5.0 WHERE id = 'v4'");
Engine::refreshSession('v4');
near((float) db_fetch_one("SELECT distance_km FROM work_sessions WHERE id = 'v4'")['distance_km'], 5.0, 0.0001,
    'v4: client above verified -> client wins');
db_execute("UPDATE work_sessions SET client_distance_km = 0.5 WHERE id = 'v4'");
Engine::refreshSession('v4');
near((float) db_fetch_one("SELECT distance_km FROM work_sessions WHERE id = 'v4'")['distance_km'], 2.0, 0.02,
    'v4: verified above client (odometer missed a kill/restart) -> verified wins');
db_execute("UPDATE work_sessions SET client_distance_km = 0.5 WHERE id = 'v3'");
Engine::refreshSession('v3');
near((float) db_fetch_one("SELECT distance_km FROM work_sessions WHERE id = 'v3'")['distance_km'], 0.5, 0.0001,
    'v3: headline is still the client figure alone, even when lower');

check(Engine::sessionHeadlineKm(['distance_algo_version' => 4, 'client_distance_km' => null], 1.25) === 1.25, 'v4 NULL client -> verified');
check(Engine::sessionHeadlineKm(['distance_algo_version' => 4, 'client_distance_km' => '3.5'], 1.25) === 3.5, 'v4 client > verified');
check(Engine::sessionHeadlineKm(['distance_algo_version' => 4, 'client_distance_km' => '0.5'], 1.25) === 1.25, 'v4 verified > client');
check(Engine::sessionHeadlineKm(['distance_algo_version' => 3, 'client_distance_km' => '0.5'], 1.25) === 0.5, 'v3 unchanged');
check(Engine::sessionHeadlineKm(['distance_algo_version' => 2, 'client_distance_km' => '9'], 1.25) === 1.25, 'v2 unchanged');

// Day rollup, cached route and live day agree on one headline (v3 + v4 day,
// as on the deploy day): v4 2.0 (max) + v3 0.5 (client).
Engine::recompute('emp1', $date);
$day   = db_fetch_one("SELECT * FROM attendance_days WHERE employee_id = 'emp1' AND work_date = ?", [$date]);
$route = db_fetch_one("SELECT * FROM day_routes WHERE employee_id = 'emp1' AND work_date = ?", [$date]);
$liveRows = db_fetch_all("SELECT f.lat, f.lng, f.accuracy_m, f.recorded_at, f.source, f.is_mocked FROM location_fixes f
                            JOIN work_sessions s ON s.id = f.session_id
                           WHERE s.employee_id = 'emp1' AND s.work_date = ? ORDER BY f.recorded_at, f.id", [$date]);
near((float) $day['distance_km'], 2.5, 0.02, 'day rollup = sum of session headlines');
near((float) $route['total_distance_km'], (float) $day['distance_km'], 0.0001, 'route and rollup agree');
near(Engine::liveDayDistanceKm('emp1', $date, $liveRows), (float) $day['distance_km'], 0.0001, 'live day and rollup agree');
check((int) $route['distance_algo_version'] === 3, 'a day straddling v3/v4 is pinned to the older version');
near((float) $route['verified_distance_km'], 4.0, 0.04,
    'the day verified sum is mock-free for both the v4 and the v3 session');

// A v1 day: the live route measures the raw day fixes, and drops mocked ones.
$v1Rows = db_fetch_all("SELECT f.lat, f.lng, f.accuracy_m, f.recorded_at, f.source, f.is_mocked FROM location_fixes f
                          JOIN work_sessions s ON s.id = f.session_id
                         WHERE s.id = 'v1mock' ORDER BY f.recorded_at, f.id");
near(Engine::chainDistanceKm($v1Rows, 1),
    (float) db_fetch_one("SELECT distance_km FROM work_sessions WHERE id = 'v1clean'")['distance_km'], 0.00005,
    'v1 day chain excludes mocked fixes');

// C — a mocked stretch between distant real fixes is a GPS gap.
$gapDate = '2026-10-06';
makeSession('gap4', 1, 4, null, $gapDate);
addFix('gap4', at(0), 0, false, $gapDate);
addFix('gap4', at(100), 20, false, $gapDate);
for ($k = 1; $k <= 10; $k++) { addFix('gap4', at(100 + $k * 150), 20 + $k * 25, true, $gapDate); }   // 250 s spoofed
addFix('gap4', at(1600), 300, false, $gapDate);
Engine::refreshSession('gap4');
$gap4 = db_fetch_one("SELECT * FROM work_sessions WHERE id = 'gap4'");
$gaps = db_fetch_all("SELECT * FROM session_gps_gaps WHERE session_id = 'gap4'");
check(count($gaps) === 1 && $gaps[0]['classification'] === 'INCOMPLETE',
    'a 280 s mocked stretch with 1.5 km real displacement is one INCOMPLETE gap');
near((float) $gap4['verified_distance_km'], 0.1, 0.01, 'only the real 100 m before the spoof is verified');
near((float) $gap4['incomplete_distance_km'], 1.5, 0.02, 'the spoofed stretch is incomplete, never verified');

// C — mocked fixes never form a stop (so never a fake visit), any version;
// a REAL dwell on v3 still forms one.
$stopDate = '2026-10-07';
makeSession('stop4', 1, 4, null, $stopDate);
makeSession('stop3', 2, 3, null, $stopDate);
addFix('stop4', at(0), 0, false, $stopDate);
addFix('stop3', at(0), 0, false, $stopDate);
makeSession('stop3real', 3, 3, null, $stopDate);
addFix('stop3real', at(0), 0, false, $stopDate);
for ($k = 1; $k <= 15; $k++) {
    addFix('stop4', at(5000), $k * 60, true, $stopDate);       // 15 min parked, all spoofed
    addFix('stop3', at(9000), 2000 + $k * 60, true, $stopDate);
    addFix('stop3real', at(20), 4000 + $k * 60, false, $stopDate);
}
Engine::deriveStops('emp1', $stopDate);
check((int) db_fetch_one("SELECT COUNT(*) c FROM stop_records WHERE session_id = 'stop4'")['c'] === 0,
    'v4: a spoofed dwell must not become a stop');
check((int) db_fetch_one("SELECT COUNT(*) c FROM stop_records WHERE session_id = 'stop3'")['c'] === 0,
    'v3: a spoofed dwell must not become a stop either');
check((int) db_fetch_one("SELECT COUNT(*) c FROM stop_records WHERE session_id = 'stop3real'")['c'] === 1,
    'v3: a real dwell still forms a stop');

@unlink($DBFILE);
echo "tracking-mocked: all checks passed\n";
