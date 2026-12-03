<?php
// Run: php tests/tracking-mocked-trace.php. Uses a throwaway file-backed SQLite
// DB; never touches an application DB.
//
// Fake-GPS (mocked) fixes stay VISIBLE on the route map, flagged, and never
// count as working time (user decision 2026-12-04, 02 §3.7 / §3.12):
//
//   A  Geo::simplify is mocked-aware: a mocked stretch (even a single mocked fix
//      lying on the straight line between real ones) survives Douglas-Peucker,
//      and a trace with no mocked fix simplifies exactly as before.
//   B  the cached day route (Engine::buildDayRoute) carries slot 7 `isMocked`
//      as a bool on every tuple, slot 6 always present beside it.
//   C  GET /routes — stored (past day) and live (today) — returns eight-slot
//      tuples with a correct slot 7; a coarser `simplify=` keeps the mocked
//      stretch; a day cached before slot 7 is padded to eight slots (false),
//      and a STALE cache (mocked fixes stored, no slot 7) is rebuilt on read.
//   D  worked time ignores mocked fixes in EVERY algo version (1-4): a mocked
//      tail is a dark tail, mocked-only sessions work 0, while the same real
//      chain alone gives exactly the same figure; point_count still counts
//      mocked fixes.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../config/migration.php';
require_once __DIR__ . '/../config/migrate.php';
require_once __DIR__ . '/../core/ApiRequest.php';
require_once __DIR__ . '/../core/ApiController.php';
require_once __DIR__ . '/../api/support/bootstrap.php';
require_once __DIR__ . '/../api/controllers/RoutesController.php';

function db_query($sql, $params = []) { global $pdo; $q = $pdo->prepare(Dialect::dml($sql)); $q->execute($params); return $q; }
function db_fetch_one($sql, $params = []) { return db_query($sql, $params)->fetch(PDO::FETCH_ASSOC); }
function db_fetch_all($sql, $params = []) { return db_query($sql, $params)->fetchAll(PDO::FETCH_ASSOC); }
function db_execute($sql, $params = []) { return db_query($sql, $params)->rowCount(); }
// No .env is read: matching stays disabled (its default), so `matched` is null.
if (!function_exists('env')) { function env($key, $default = null) { return $default; } }
function check($condition, $message) { if (!$condition) throw new RuntimeException($message); }

$DBFILE = tempnam(sys_get_temp_dir(), 'mtrace') . '.sqlite';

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
db_execute("INSERT INTO organizations (id, name, timezone, weekend_days, created_at) VALUES (?, ?, ?, '[]', ?)",
    ['org', 'Hazra EV', 'UTC', $now]);
db_execute('INSERT INTO users (id, org_id, role, name, email, password_hash, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
    ['emp1', 'org', 'employee', 'Rep One', 'emp1@test.example', password_hash('x', PASSWORD_BCRYPT), $now, $now]);
$emp1 = ['id' => 'emp1', 'org_id' => 'org', 'role' => 'employee'];
Ctx::impersonate($emp1);
check((int) Ctx::config()['offline_threshold_minutes'] === 10, 'expected the documented 10-minute offline threshold');

function at(float $northM, float $eastM = 0): array {
    return [22.5700 + $northM / 111_320.0, 88.3600 + $eastM / (111_320.0 * cos(deg2rad(22.57)))];
}
function tuple(array $pt, int $t, ?bool $mocked = null): array {
    $tuple = [$pt[0], $pt[1], $t, 10.0, 0.0, 1, null];
    if ($mocked !== null) { $tuple[] = $mocked; }
    return $tuple;
}

// ===================================================== A — Geo::simplify

// 21 fixes on one straight line, 100 m apart.
$line = [];
for ($i = 0; $i <= 20; $i++) { $line[] = tuple(at($i * 100), $i * 10); }
$plain = Geo::simplify($line, 8.0);
check(count($plain) === 2, 'a straight real line simplifies to its two endpoints, got ' . count($plain));

$flaggedFalse = array_map(static fn(array $t) => [...$t, false], $line);
check(Geo::simplify($flaggedFalse, 8.0) === [$flaggedFalse[0], $flaggedFalse[20]],
    'slot 7 = false everywhere simplifies exactly like a 7-slot trace');

// A single mocked fix ON the line would vanish under plain Douglas-Peucker.
$single = $flaggedFalse;
$single[10][7] = true;
$out = Geo::simplify($single, 8.0);
check(in_array($single[10], $out, true), 'a lone collinear mocked fix must survive simplification');
check($out === [$single[0], $single[9], $single[10], $single[11], $single[20]],
    'the real/mocked seams are kept on both sides of a mocked run');

// A mocked stretch keeps at least its first and last fix, at any tolerance.
$stretch = $flaggedFalse;
for ($i = 6; $i <= 14; $i++) { $stretch[$i][7] = true; }
foreach ([8.0, 50.0, 10_000.0] as $tol) {
    $mockedKept = array_values(array_filter(Geo::simplify($stretch, $tol), static fn(array $t) => $t[7] === true));
    check(count($mockedKept) >= 2 && $mockedKept[0] === $stretch[6] && end($mockedKept) === $stretch[14],
        "tolerance {$tol}: a mocked stretch must keep its first and last fix");
}
check(Geo::simplify($stretch, 0.0) === $stretch, 'tolerance 0 returns every point');

// A real zig-zag with no mocked fix: byte-identical to the pre-change result.
$zig = [];
for ($i = 0; $i <= 30; $i++) { $zig[] = tuple(at($i * 50, ($i % 3) * 7.0), $i * 5); }
$zigFlagged = array_map(static fn(array $t) => [...$t, false], $zig);
$a = Geo::simplify($zig, 8.0);
$b = array_map(static fn(array $t) => array_slice($t, 0, 7), Geo::simplify($zigFlagged, 8.0));
check($a === $b, 'a trace with no mocked fix simplifies exactly as before');

// ============================================ fixtures for B, C, D

function makeSession(string $id, int $seq, int $algo, string $date, string $start, ?string $end): void {
    db_execute('INSERT INTO work_sessions (id, employee_id, client_id, work_date, seq, started_at, ended_at, start_lat, start_lng, distance_algo_version)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$id, 'emp1', $id . '-c', $date, $seq, $start, $end, 22.57, 88.36, $algo]);
}
$fixSeq = 0;
function addFix(string $sessionId, array $pt, string $ts, bool $mocked = false): void {
    global $fixSeq;
    db_execute('INSERT INTO location_fixes (session_id, employee_id, client_id, recorded_at, received_at, lat, lng, accuracy_m, speed_kmh, heading_deg, source, is_mocked)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$sessionId, 'emp1', 'f-' . (++$fixSeq), $ts, $ts, $pt[0], $pt[1], 10, 20, null, 'STREAM', $mocked ? 1 : 0]);
}
function ts(string $date, int $seconds): string { return gmdate(Wire::TS, strtotime($date . 'T07:00:00Z') + $seconds); }

/**
 * Real fixes every 60 s along a straight line from 07:00 to 08:00, then
 * $mockedTail mocked fixes (one a minute) continuing the same line to 09:00.
 * One mocked fix is also placed ON the line mid-way through the real chain so
 * Douglas-Peucker would drop it if it were not mocked-aware.
 */
function fillDay(string $sessionId, string $date, bool $withMocked): void {
    for ($m = 0; $m <= 60; $m++) {
        addFix($sessionId, at($m * 300), ts($date, $m * 60));
        if ($withMocked && $m === 30) { addFix($sessionId, at(30 * 300 + 150), ts($date, 30 * 60 + 30), true); }
    }
    if ($withMocked) {
        for ($m = 61; $m <= 120; $m++) { addFix($sessionId, at($m * 300), ts($date, $m * 60), true); }
    }
}

// ============================================ B — cached route carries slot 7

$past = '2026-10-05';
makeSession('route', 1, 4, $past, ts($past, 0), ts($past, 7200));
fillDay('route', $past, true);
Engine::recompute('emp1', $past);
$stored = json_decode(db_fetch_one("SELECT polyline FROM day_routes WHERE employee_id = 'emp1' AND work_date = ?", [$past])['polyline'], true);
foreach ($stored as $i => $t) {
    check(count($t) === 8, "stored tuple {$i} must have 8 slots, got " . count($t));
    check(array_key_exists(6, $t) && $t[6] === null, "stored tuple {$i}: slot 6 present (null heading)");
    check(is_bool($t[7]), "stored tuple {$i}: slot 7 must be a bool");
}
$storedMocked = array_values(array_filter($stored, static fn(array $t) => $t[7] === true));
check(count($storedMocked) >= 3, 'the cached route keeps the lone mocked fix and both ends of the mocked tail, got ' . count($storedMocked));
check(in_array(strtotime(ts($past, 30 * 60 + 30)), array_column($storedMocked, 2), true),
    'the lone collinear mocked fix survives the 8 m cache simplification');
check(end($stored)[7] === true && end($stored)[2] === strtotime(ts($past, 7200)), 'the mocked tail end is drawn and flagged');
check(in_array(false, array_column($stored, 7), true), 'real fixes carry slot 7 = false');
check((int) db_fetch_one("SELECT point_count FROM work_sessions WHERE id = 'route'")['point_count'] === 122,
    'point_count still includes mocked fixes (61 real + 61 mocked)');

// ============================================ C — GET /routes, stored and live

/** GET /routes in a forked child (Envelope exits). */
function routesRequest(array $get): array {
    global $DBFILE;
    $tmp = tempnam(sys_get_temp_dir(), 'routes');
    $pid = pcntl_fork();
    if ($pid === 0) {
        $GLOBALS['pdo'] = new PDO('sqlite:' . $DBFILE, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        Dialect::boot($GLOBALS['pdo'], 'sqlite');
        $_GET = $get;
        Ctx::impersonate(['id' => 'emp1', 'org_id' => 'org', 'role' => 'employee']);
        ob_start();
        register_shutdown_function(function () use ($tmp) {
            $code = http_response_code();
            $body = ob_get_contents();
            ob_end_clean();
            file_put_contents($tmp, json_encode(['status' => $code === false ? 200 : $code, 'body' => $body]));
        });
        (new RoutesController())->index();
        exit;
    }
    pcntl_waitpid($pid, $st);
    $out = json_decode(file_get_contents($tmp), true);
    @unlink($tmp);
    $out['json'] = json_decode((string) $out['body'], true);
    return $out;
}

function assertTrack(array $points, string $what): array {
    check(count($points) > 0, "{$what}: points must not be empty");
    foreach ($points as $i => $t) {
        check(count($t) === 8, "{$what}: tuple {$i} must have 8 slots, got " . count($t));
        check(array_key_exists(6, $t), "{$what}: tuple {$i} must carry slot 6 beside slot 7");
        check(is_bool($t[7]), "{$what}: tuple {$i} slot 7 must be a JSON bool");
    }
    return array_values(array_filter($points, static fn(array $t) => $t[7] === true));
}

if (!function_exists('pcntl_fork')) {
    echo "tracking-mocked-trace: pcntl unavailable, GET /routes checks skipped\n";
} else {
    foreach (['8' => 3, '200' => 2] as $simplify => $atLeast) {
        $r = routesRequest(['date' => $past, 'simplify' => $simplify]);
        check($r['status'] === 200, "stored GET /routes simplify={$simplify} must 200: " . $r['body']);
        $mocked = assertTrack($r['json']['data'][0]['points'], "stored simplify={$simplify}");
        check(count($mocked) >= $atLeast, "stored simplify={$simplify}: mocked fixes must survive thinning, got " . count($mocked));
    }

    // A day cached before slot 7 (seven-slot tuples) and before slot 6 (six):
    // padded to eight, isMocked false, heading null.
    $legacy = '2026-10-04';
    makeSession('legacy', 1, 3, $legacy, ts($legacy, 0), ts($legacy, 600));
    db_execute("INSERT INTO day_routes (employee_id, work_date, point_count, total_distance_km, min_lat, max_lat, min_lng, max_lng, polyline, first_fix_at, last_fix_at, distance_algo_version)
                VALUES ('emp1', ?, 2, 1.0, 22.57, 22.58, 88.36, 88.36, ?, ?, ?, 3)",
        [$legacy, json_encode([[22.57, 88.36, 1, 5.0, 0.0, 1, 90.0], [22.58, 88.36, 2, 5.0, 0.0, 1]]), ts($legacy, 0), ts($legacy, 600)]);
    $r = routesRequest(['date' => $legacy, 'simplify' => '0']);
    $pts = $r['json']['data'][0]['points'];
    check($pts === [[22.57, 88.36, 1, 5, 0, 1, 90, false], [22.58, 88.36, 2, 5, 0, 1, null, false]],
        'legacy cached tuples are padded to eight slots: ' . json_encode($pts));
    $legacyPoly = fn() => db_fetch_one("SELECT polyline FROM day_routes WHERE employee_id = 'emp1' AND work_date = ?", [$legacy])['polyline'];
    check(count(json_decode($legacyPoly(), true)[0]) === 7, 'a pre-039 cached day (no mocked fix) is served padded, never rewritten');

    // A STALE cache: built after 039 stored mocked fixes but before slot 7
    // existed (dev/staging). Served as-is it would draw mocked fixes as real,
    // so GET /routes rebuilds it once and serves the flagged route.
    $fresh = db_fetch_one("SELECT polyline FROM day_routes WHERE employee_id = 'emp1' AND work_date = ?", [$past])['polyline'];
    $stale = json_encode(array_map(static fn(array $t) => array_slice($t, 0, 7), json_decode($fresh, true)));
    db_execute("UPDATE day_routes SET polyline = ? WHERE employee_id = 'emp1' AND work_date = ?", [$stale, $past]);
    $r = routesRequest(['date' => $past, 'simplify' => '8']);
    check($r['status'] === 200, 'stale cached GET /routes must 200: ' . $r['body']);
    $mocked = assertTrack($r['json']['data'][0]['points'], 'stale cache');
    check(count($mocked) >= 3, 'a stale cached route is rebuilt and its mocked fixes flagged, got ' . count($mocked));
    check(db_fetch_one("SELECT polyline FROM day_routes WHERE employee_id = 'emp1' AND work_date = ?", [$past])['polyline'] === $fresh,
        'the stale row is rewritten to the current eight-slot route');

    // Live (today): same rules on the uncached path.
    $today = Ctx::today();
    makeSession('live', 1, 4, $today, ts($today, 0), null);
    fillDay('live', $today, true);
    foreach (['0' => 61, '8' => 3, '500' => 2] as $simplify => $atLeast) {
        $r = routesRequest(['date' => $today, 'simplify' => $simplify]);
        check($r['status'] === 200, "live GET /routes simplify={$simplify} must 200: " . $r['body']);
        $mocked = assertTrack($r['json']['data'][0]['points'], "live simplify={$simplify}");
        check(count($mocked) >= $atLeast, "live simplify={$simplify}: expected >= {$atLeast} mocked points, got " . count($mocked));
    }
    $all = routesRequest(['date' => $today, 'simplify' => '0'])['json']['data'][0]['points'];
    $flags = array_column($all, 7, 2);
    check($flags[strtotime(ts($today, 30 * 60 + 30))] === true && $flags[strtotime(ts($today, 30 * 60))] === false
        && $flags[strtotime(ts($today, 61 * 60))] === true,
        'live slot 7 is true exactly on the mocked fixes');
}

// ============================================ D — worked time, every version

// For each algo version: one day with the real chain alone, one with the same
// real chain plus mocked fixes (interior + a 1 h mocked tail), both closed at
// 09:00 (ended_at), and one open session with mocked fixes only.
$base = strtotime('2026-11-02T00:00:00Z');
foreach ([1, 2, 3, 4] as $v) {
    $clean  = gmdate('Y-m-d', $base + ($v * 3) * 86400);
    $dirty  = gmdate('Y-m-d', $base + ($v * 3 + 1) * 86400);
    $fake   = gmdate('Y-m-d', $base + ($v * 3 + 2) * 86400);

    makeSession("clean{$v}", 1, $v, $clean, ts($clean, 0), ts($clean, 7200));
    fillDay("clean{$v}", $clean, false);
    makeSession("dirty{$v}", 1, $v, $dirty, ts($dirty, 0), ts($dirty, 7200));
    fillDay("dirty{$v}", $dirty, true);
    makeSession("fake{$v}", 1, $v, $fake, ts($fake, 0), null);
    for ($m = 0; $m <= 30; $m++) { addFix("fake{$v}", at($m * 300), ts($fake, $m * 60), true); }

    // The real chain is unchanged: 07:00 -> last real fix 08:00, the 1 h
    // dark tail to the 09:00 declaration exceeds the 10 min threshold.
    check(Engine::dayWorkedSeconds('emp1', $clean) === 3600, "v{$v}: the real chain alone works 3600 s");
    check(Engine::dayWorkedSeconds('emp1', $dirty) === 3600,
        "v{$v}: a mocked tail must not extend worked time, got " . Engine::dayWorkedSeconds('emp1', $dirty));
    check(Engine::sessionLastFixes('emp1', $dirty) === ["dirty{$v}" => ts($dirty, 3600)],
        "v{$v}: sessionLastFixes is the last REAL fix");
    check(Engine::dayWorkedSeconds('emp1', $fake) === 0, "v{$v}: a session with only mocked fixes works 0 s");
    check(Engine::sessionLastFixes('emp1', $fake) === [], "v{$v}: mocked-only session has no evidence horizon");

    foreach ([$clean, $dirty, $fake] as $d) { Engine::recompute('emp1', $d); }
    $row = static fn(string $d) => db_fetch_one("SELECT * FROM attendance_days WHERE employee_id = 'emp1' AND work_date = ?", [$d]);
    check((int) $row($clean)['worked_seconds'] === 3600 && (int) $row($dirty)['worked_seconds'] === 3600,
        "v{$v}: rolled-up worked_seconds ignores mocked fixes");
    check((int) $row($fake)['worked_seconds'] === 0, "v{$v}: rolled-up mocked-only day works 0 s");
    check($row($clean)['status'] === $row($dirty)['status'], "v{$v}: same verdict with or without mocked fixes");
    check((int) db_fetch_one("SELECT point_count FROM work_sessions WHERE id = ?", ["dirty{$v}"])['point_count'] === 122,
        "v{$v}: point_count still counts mocked fixes");
}

@unlink($DBFILE);
echo "tracking-mocked-trace: all checks passed\n";
