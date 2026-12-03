<?php
// Run: php tests/map-match.php. Never connects to an application database or the network.
//
// Covers MapMatch (api/support/MapMatch.php), the display-only road matcher:
//
//   - settings   — blank / garbage MATCH_* values fall back to engine defaults
//                  instead of an empty base URL or 2-point chunks.
//   - valhalla   — /trace_attributes body (per-point accuracy + widened search
//                  radius, motor_scooter, ignore_oneways, filters) and response
//                  parsing (polyline6, matched_points fraction as the gate —
//                  confidence_score is always 1.0 for the best path).
//   - mapbox     — /matching/v5 URL (token present, redacted from every
//                  diagnostic), radius ≤ 50 m, ≤ 100 coordinates, polyline6,
//                  429 → null with no retry and no cache row.
//   - caching    — a day is matched once; fan-out reads ($allowBuild=false)
//                  never call the matcher; transient failures are not cached.
//   - default off — MATCH_ENABLED unset / blank / garbage is disabled; disabled
//                  means no matcher call, a cached row from an earlier matched
//                  run is not served (nor deleted), GET /routes answers
//                  matched: null + meta.snap false with an unchanged shape, and
//                  `php vayu match` exits 0 with a "disabled" message.
//
// Fixtures in tests/fixtures/mapmatch/ were recorded 2026-12-03 from public hosts:
//   trace-bardhaman.json            26 synthetic fixes along a real Bardhaman road
//                                   (sampled from a Valhalla route, ±6 m noise, 15 s apart)
//   valhalla-trace-attributes.json  valhalla1.openstreetmap.de /trace_attributes, the exact
//                                   body MapMatch::valhallaRequest() builds for that trace
//   valhalla-error-444.json         same host, the trace with every other fix moved 400 m
//   osrm-match.json                 router.project-osrm.org /match, first 10 fixes. Mapbox
//                                   /matching/v5 documents the same response shape (code,
//                                   matchings[].geometry/confidence, tracepoints).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/env.php';
require_once __DIR__ . '/../config/migration.php';
require_once __DIR__ . '/../core/ApiRequest.php';
require_once __DIR__ . '/../core/ApiController.php';
require_once __DIR__ . '/../api/support/bootstrap.php';
require_once __DIR__ . '/../api/controllers/RoutesController.php';
function db_query($sql, $params = []) { global $pdo; $q = $pdo->prepare($sql); $q->execute($params); return $q; }
function db_fetch_one($sql, $params = []) { return db_query($sql, $params)->fetch(PDO::FETCH_ASSOC); }
function db_fetch_all($sql, $params = []) { return db_query($sql, $params)->fetchAll(PDO::FETCH_ASSOC); }
function db_execute($sql, $params = []) { return db_query($sql, $params)->rowCount(); }
function check($condition, $message) { if (!$condition) throw new RuntimeException($message); }

$checks = 0;
function ok($condition, string $message): void { global $checks; check($condition, $message); $checks++; }

const MATCH_KEYS = ['MATCH_ENABLED', 'MATCH_ENGINE', 'MATCH_BASE_URL', 'MATCH_PROFILE',
    'MATCH_TIMEOUT_SECONDS', 'MATCH_MAX_COORDINATES', 'MATCH_ACCESS_TOKEN'];

/** Replaces every MATCH_* setting at once, so no case leaks into the next. */
function configure(array $settings): void {
    foreach (MATCH_KEYS as $key) {
        unset($_ENV[$key], $_SERVER[$key]);
        putenv($key);
    }
    foreach ($settings as $key => $value) {
        $_ENV[$key] = $value;
    }
}

function fixture(string $name): array {
    return json_decode(file_get_contents(__DIR__ . '/fixtures/mapmatch/' . $name), true, 512, JSON_THROW_ON_ERROR);
}

/** Fixes the way MapMatch::build() reads them. */
$trace = array_map(static fn(array $f) => [
    'lat' => (float) $f['lat'], 'lng' => (float) $f['lng'], 'ts' => (int) $f['ts'], 'accuracy' => (float) $f['accuracy'],
], fixture('trace-bardhaman.json'));

function inBardhaman(array $point): bool {
    return $point[0] > 23.20 && $point[0] < 23.28 && $point[1] > 87.82 && $point[1] < 87.90;
}

// ---------------------------------------------------------------- settings

// Strictly opt-in: production's .env may not carry the key at all.
configure([]);
ok(MapMatch::enabled() === false, 'Unset MATCH_ENABLED is disabled');
foreach (['', '   ', 'false', '0', 'no', 'off', 'maybe'] as $value) {
    configure(['MATCH_ENABLED' => $value]);
    ok(MapMatch::enabled() === false, "MATCH_ENABLED='{$value}' is disabled");
}
configure([]);
putenv('MATCH_ENABLED=');
ok(MapMatch::enabled() === false, 'A process-level blank MATCH_ENABLED is disabled');
putenv('MATCH_ENABLED');
foreach (['true', 'TRUE', '1', 'yes', 'on'] as $value) {
    configure(['MATCH_ENABLED' => $value]);
    ok(MapMatch::enabled() === true, "MATCH_ENABLED='{$value}' is enabled");
}
configure([]);
ok(MapMatch::describe()['enabled'] === false, 'describe() reports disabled by default');

configure([]);
ok(MapMatch::engine() === 'osrm', 'Engine defaults to osrm');
ok(MapMatch::maxCoordinates() === 100, 'OSRM default chunk is 100');

configure(['MATCH_ENGINE' => 'valhalla', 'MATCH_BASE_URL' => '', 'MATCH_MAX_COORDINATES' => '']);
ok(MapMatch::baseUrl() === 'http://127.0.0.1:8002', 'Blank MATCH_BASE_URL falls back to the engine default');
ok(MapMatch::maxCoordinates() === 500, 'Valhalla default chunk is 500');
ok(MapMatch::profile() === 'motor_scooter', 'Valhalla defaults to motor_scooter');

// A blank exported by the process reaches env() through getenv() as "".
configure(['MATCH_ENGINE' => 'valhalla']);
putenv('MATCH_MAX_COORDINATES=');
putenv('MATCH_TIMEOUT_SECONDS=');
ok(MapMatch::maxCoordinates() === 500, 'A process-level blank MATCH_MAX_COORDINATES is not read as 0 → 2');
ok(MapMatch::timeout() === 12, 'A process-level blank MATCH_TIMEOUT_SECONDS falls back to 12');

configure(['MATCH_ENGINE' => 'valhalla', 'MATCH_MAX_COORDINATES' => 'lots', 'MATCH_PROFILE' => 'driving']);
ok(MapMatch::maxCoordinates() === 500, 'Garbage MATCH_MAX_COORDINATES falls back to the default');
ok(MapMatch::profile() === 'motor_scooter', 'An OSRM profile name on Valhalla falls back to motor_scooter, not a 400');

configure(['MATCH_ENGINE' => 'valhalla', 'MATCH_PROFILE' => 'Motorcycle', 'MATCH_MAX_COORDINATES' => '99999']);
ok(MapMatch::profile() === 'motorcycle', 'A valid Valhalla costing is honoured, case-insensitively');
ok(MapMatch::maxCoordinates() === 16000, 'Valhalla chunk is capped at service_limits.trace.max_shape');

configure(['MATCH_ENGINE' => 'mapbox']);
ok(MapMatch::baseUrl() === 'https://api.mapbox.com/matching/v5', 'Mapbox base URL default');
ok(MapMatch::profile() === 'mapbox/driving', 'Mapbox profile default');
ok(MapMatch::maxCoordinates() === 100, 'Mapbox default chunk is 100');

configure(['MATCH_ENGINE' => 'mapbox', 'MATCH_PROFILE' => 'driving-traffic', 'MATCH_MAX_COORDINATES' => '500']);
ok(MapMatch::profile() === 'mapbox/driving-traffic', 'A bare Mapbox profile gets its mapbox/ prefix');
ok(MapMatch::maxCoordinates() === 100, 'Mapbox chunk is clamped to its 100-coordinate cap');

configure(['MATCH_ENGINE' => 'mapbox', 'MATCH_PROFILE' => 'motor_scooter']);
ok(MapMatch::profile() === 'mapbox/driving', 'An unknown Mapbox profile falls back to mapbox/driving, not a 404');

// ------------------------------------------------------- valhalla request

configure(['MATCH_ENGINE' => 'valhalla']);
$body = MapMatch::valhallaRequest($trace);

ok($body['costing'] === 'motor_scooter', 'Valhalla request costs as motor_scooter');
ok($body['shape_match'] === 'map_snap', 'Valhalla request uses map_snap');
ok($body['costing_options']['motor_scooter'] === ['ignore_oneways' => true, 'ignore_restrictions' => true],
    'A trace is reconstructed regardless of one-ways and turn restrictions');
ok($body['filters'] === ['attributes' => ['shape', 'matched.type'], 'action' => 'include'],
    'Only shape and matched.type are requested');
ok(count($body['shape']) === count($trace), 'One shape point per fix');

$first = $body['shape'][0];
ok(array_keys($first) === ['lat', 'lon', 'time', 'accuracy', 'radius'], 'Shape point carries lat/lon/time/accuracy/radius');
ok($first['lat'] === 23.232961 && $first['lon'] === 87.860872, 'Coordinates are sent at 6 dp');
ok(is_int($first['accuracy']) && is_int($first['radius']), 'accuracy and radius are integers (Valhalla parses unsigned int)');
ok($first['accuracy'] === 8 && $first['radius'] === 24, '8 m accuracy → 8 m sigma, 24 m search circle');
ok($body['shape'][3]['accuracy'] === 20 && $body['shape'][3]['radius'] === 60, '20 m accuracy → 60 m search circle');

$edge = MapMatch::valhallaRequest([
    ['lat' => 23.23, 'lng' => 87.86, 'ts' => 100, 'accuracy' => 2.0],
    ['lat' => 23.231, 'lng' => 87.86, 'ts' => 100, 'accuracy' => 300.0],
    ['lat' => 23.232, 'lng' => 87.86, 'ts' => 90, 'accuracy' => 10.0],
]);
ok($edge['shape'][0]['accuracy'] === 6 && $edge['shape'][0]['radius'] === 20, 'A tiny accuracy is floored (6 m sigma, 20 m search)');
ok($edge['shape'][1]['accuracy'] === 45 && $edge['shape'][1]['radius'] === 75, 'A huge accuracy is capped (45 m sigma, 75 m search < max_search_radius 100)');
ok(array_column($edge['shape'], 'time') === [100, 101, 102], 'Stalled and backwards timestamps are forced strictly increasing');

// ------------------------------------------------------ valhalla response

$parsed = MapMatch::parseValhalla(fixture('valhalla-trace-attributes.json'));
ok($parsed !== null, 'Recorded Valhalla response parses');
ok(count($parsed['points']) > count($trace), 'Matched shape follows the road (more vertices than fixes)');
ok(inBardhaman($parsed['points'][0]) && inBardhaman($parsed['points'][count($parsed['points']) - 1]),
    'Shape decodes at precision 6 into Bardhaman (precision 5 would land 10x off)');
ok(abs($parsed['confidence'] - 25 / 26) < 1e-9, 'Confidence is the matched share of fixes: 25 of 26');

$noTypes = fixture('valhalla-trace-attributes.json');
unset($noTypes['matched_points']);
ok(MapMatch::parseValhalla($noTypes) === null, 'No matched_points → nothing to gate on → null');
ok(MapMatch::parseValhalla(['shape' => '']) === null, 'Empty shape → null');

// --------------------------------------------------------- mapbox request

const TOKEN = 'pk.eyTESTONLYnotarealtoken.abc123';
configure(['MATCH_ENGINE' => 'mapbox', 'MATCH_ACCESS_TOKEN' => TOKEN]);

$chunk = array_slice($trace, 0, 10);
$chunk[1]['accuracy'] = 300.0;  // must clamp to 50
$chunk[2]['accuracy'] = 1.0;    // must floor to 20
$url = MapMatch::osrmUrl($chunk);
$parts = parse_url($url);
parse_str($parts['query'], $query);

ok(str_starts_with($url, 'https://api.mapbox.com/matching/v5/mapbox/driving/87.860872,23.232961;'),
    'Mapbox URL is /matching/v5/mapbox/driving/{lng,lat;...} with the slash unescaped');
ok($query['access_token'] === TOKEN, 'access_token is appended');
ok($query['geometries'] === 'polyline6' && $query['overview'] === 'full' && $query['tidy'] === 'true',
    'polyline6, overview=full, tidy=true');
ok(!isset($query['gaps']) && !isset($query['annotations']), 'OSRM-only gaps/annotations are not sent to Mapbox');

$radiuses = array_map('floatval', explode(';', $query['radiuses']));
$timestamps = explode(';', $query['timestamps']);
ok(count($radiuses) === 10 && count($timestamps) === 10, 'One radius and one timestamp per coordinate');
ok(max($radiuses) <= 50.0, 'No radius exceeds Mapbox\'s 50 m cap');
ok($radiuses[1] === 50.0 && $radiuses[2] === 20.0 && $radiuses[0] === 24.0, 'Radius is 3x accuracy, floored at 20, capped at 50');

$redacted = MapMatch::redact($url);
ok(!str_contains($redacted, TOKEN) && str_contains($redacted, 'access_token=[redacted]'), 'redact() strips the token from a URL');
ok(!str_contains(MapMatch::redact('401: Invalid token ' . TOKEN), TOKEN), 'redact() strips a bare token too');

// Self-hosted OSRM keeps its own semantics.
configure(['MATCH_ENGINE' => 'osrm', 'MATCH_ACCESS_TOKEN' => TOKEN]);
$osrmUrl = MapMatch::osrmUrl(array_slice($trace, 0, 3));
parse_str(parse_url($osrmUrl, PHP_URL_QUERY), $osrmQuery);
ok(str_starts_with($osrmUrl, 'https://router.project-osrm.org/match/v1/driving/'), 'OSRM URL shape unchanged');
ok(!isset($osrmQuery['access_token']), 'OSRM never receives the Mapbox token');
ok($osrmQuery['gaps'] === 'ignore' && $osrmQuery['radiuses'] === '8;12;15', 'OSRM keeps gaps=ignore and sigma radiuses');

// -------------------------------------------------------- mapbox response

configure(['MATCH_ENGINE' => 'mapbox', 'MATCH_ACCESS_TOKEN' => TOKEN]);
$osrmParsed = MapMatch::parseOsrm(fixture('osrm-match.json'));
ok($osrmParsed !== null && count($osrmParsed['points']) >= 10, 'Recorded OSRM-shaped response parses');
ok(inBardhaman($osrmParsed['points'][0]), 'Matching geometry decodes at precision 6 into Bardhaman');
ok(abs($osrmParsed['confidence'] - 0.861501696) < 1e-9, 'Engine confidence is reported as-is');
ok(MapMatch::parseOsrm(['code' => 'NoSegment', 'matchings' => []]) === null, 'NoSegment (HTTP 200) → null');
ok(str_contains((string) MapMatch::lastError(), 'NoSegment'), 'NoSegment is the recorded reason');

// ---------------------------------------------------------------- forDay

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA foreign_keys = ON');
Dialect::boot($pdo, 'sqlite');
foreach (glob(__DIR__ . '/../database/migrations/0*.php') as $file) {
    $before = get_declared_classes(); require_once $file;
    foreach (array_diff(get_declared_classes(), $before) as $class) if (is_subclass_of($class, Migration::class)) (new $class($pdo))->up();
}

$now = '2026-12-01T05:00:00Z';
$day = '2026-12-01';
db_execute('INSERT INTO organizations (id, name, timezone, created_at) VALUES (?, ?, ?, ?)', ['org', 'Test', 'Asia/Kolkata', $now]);
db_execute('INSERT INTO users (id, org_id, role, name, email, password_hash, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
    ['rep', 'org', 'employee', 'Field Rep', 'rep@test.example', 'x', $now, $now]);

// Two sessions: the 26-fix trace, then a short second ride continuing north.
$sessions = ['s1' => $trace, 's2' => array_map(static fn(int $k) => [
    'lat' => 23.2510 + $k * 0.0012, 'lng' => 87.8558, 'ts' => 1796461200 + $k * 15, 'accuracy' => 10.0,
], range(0, 5))];
$seq = 0;
$total = 0;
foreach ($sessions as $id => $fixes) {
    db_execute('INSERT INTO work_sessions (id, employee_id, client_id, work_date, seq, started_at, start_lat, start_lng) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [$id, 'rep', $id . '-client', $day, ++$seq, gmdate('Y-m-d\TH:i:s\Z', $fixes[0]['ts']), $fixes[0]['lat'], $fixes[0]['lng']]);
    foreach ($fixes as $i => $f) {
        $at = gmdate('Y-m-d\TH:i:s\Z', $f['ts']);
        db_execute('INSERT INTO location_fixes (session_id, employee_id, client_id, recorded_at, received_at, lat, lng, accuracy_m, speed_kmh) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$id, 'rep', "$id-fix-$i", $at, $at, $f['lat'], $f['lng'], $f['accuracy'], 20.0]);
        $total++;
    }
}
db_execute('INSERT INTO day_routes (employee_id, work_date, point_count, polyline) VALUES (?, ?, ?, ?)', ['rep', $day, $total, '[]']);

/** A matcher that snaps every fix to itself: ratio 1, so only the plumbing is under test. */
$calls = [];
$identity = static function (string $method, string $url, ?array $json) use (&$calls): ?array {
    $calls[] = $url;
    $path = explode('/', (string) parse_url($url, PHP_URL_PATH));
    $points = array_map(static function (string $pair) {
        [$lng, $lat] = array_map('floatval', explode(',', $pair));
        return [$lat, $lng];
    }, explode(';', end($path)));
    return ['code' => 'Ok', 'matchings' => [['confidence' => 0.42, 'geometry' => Polyline::encode($points)]]];
};

// Chunking: 26 fixes at a cap of 10 is 3 overlapping requests, none over 10.
configure(['MATCH_ENABLED' => 'true', 'MATCH_ENGINE' => 'mapbox', 'MATCH_ACCESS_TOKEN' => TOKEN, 'MATCH_MAX_COORDINATES' => '10']);
MapMatch::useTransport($identity);
$calls = [];
$result = MapMatch::forDay('rep', $day);
ok($result !== null && $result['status'] === 'ok', 'Mapbox day matches end to end: ' . MapMatch::lastError());
ok($result['engine'] === 'mapbox' && $result['profile'] === 'mapbox/driving', 'Cache row is labelled mapbox · mapbox/driving');
ok(count($result['segments']) === 2 && $result['segments'][0]['matched'] && $result['segments'][1]['matched'], 'Both sessions matched, one segment each');
ok(abs($result['confidence'] - 0.42) < 1e-9, 'Mapbox confidence is reported…');
$coordCounts = array_map(static fn(string $u) => count(explode(';', basename((string) parse_url($u, PHP_URL_PATH)))), $calls);
ok(max($coordCounts) <= 10, 'No request exceeds MATCH_MAX_COORDINATES');
ok(count($calls) === 4, 'Session 1 needs 3 requests at a cap of 10, session 2 one (got ' . count($calls) . ')');

// Cached: matched at most once.
$calls = [];
$again = MapMatch::forDay('rep', $day);
ok($again !== null && $calls === [], 'A second read is served from cache with no matcher call');
$calls = [];
ok(MapMatch::forDay('rep', $day, false, false) !== null && $calls === [], 'Fan-out read serves a fresh cache row');

// Default off: the same fresh cache row is not served, nothing is called, and
// the row survives so re-enabling serves it again without a matcher call.
configure([]);
$calls = [];
ok(MapMatch::forDay('rep', $day) === null && $calls === [], 'Disabled (unset): forDay returns null and makes no request');
ok(MapMatch::forDay('rep', $day, true) === null && $calls === [], 'Disabled: even $force makes no request');
ok(db_fetch_one('SELECT 1 FROM route_geometry WHERE employee_id = ? AND work_date = ?', ['rep', $day]) !== false,
    'Disabled: a cached row is left in place, not deleted');

/** GET /routes in a forked child (Envelope exits); the transport records to a file. */
function routesRequest(array $get): array {
    $tmp = tempnam(sys_get_temp_dir(), 'routes');
    $hits = tempnam(sys_get_temp_dir(), 'hits');
    $pid = pcntl_fork();
    if ($pid === 0) {
        MapMatch::useTransport(static function () use ($hits) { file_put_contents($hits, "x", FILE_APPEND); return null; });
        $_GET = $get;
        Ctx::impersonate(['id' => 'rep', 'org_id' => 'org', 'role' => 'employee']);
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
    $out['json'] = json_decode((string) $out['body'], true);
    $out['matcherCalls'] = strlen((string) file_get_contents($hits));
    @unlink($tmp); @unlink($hits);
    return $out;
}

if (function_exists('pcntl_fork')) {
    $off = routesRequest(['date' => $day]);
    ok($off['status'] === 200, 'GET /routes 200s with matching disabled: ' . $off['body']);
    $track = $off['json']['data'][0];
    ok(array_key_exists('matched', $track) && $track['matched'] === null, 'Disabled: matched is null even with a cached row');
    // The fixture's day_routes.polyline is '[]', so only the slot is checked here;
    // the raw points themselves are covered by tests/tracking-*.php.
    ok(is_array($track['points']) && array_key_exists('totalDistanceKm', $track), 'Disabled: the raw-trace fields are still served');
    ok($off['json']['meta']['snap'] === false, 'Disabled: meta.snap is false');
    ok($off['matcherCalls'] === 0, 'Disabled: GET /routes makes no matcher call');
    $offKeys = array_keys($track);

    configure(['MATCH_ENABLED' => 'true', 'MATCH_ENGINE' => 'mapbox', 'MATCH_ACCESS_TOKEN' => TOKEN, 'MATCH_MAX_COORDINATES' => '10']);
    $on = routesRequest(['date' => $day]);
    ok($on['json']['data'][0]['matched'] !== null && $on['matcherCalls'] === 0, 'Re-enabled: the kept cache row is served again, no request');
    ok(array_keys($on['json']['data'][0]) === $offKeys, 'RouteTrack keys are identical on and off — no shape change');
    ok(array_keys($on['json']['meta']) === array_keys($off['json']['meta']), 'meta keys are identical on and off');
} else {
    echo "map-match: pcntl unavailable, GET /routes checks skipped\n";
}

// `php vayu match` with matching off: clean exit 0 before the DB is touched.
foreach (['unset' => null, 'blank' => '', 'false' => 'false'] as $label => $value) {
    $env = array_diff_key(getenv(), array_flip(MATCH_KEYS));
    if ($value !== null) $env['MATCH_ENABLED'] = $value;
    $proc = proc_open([PHP_BINARY, __DIR__ . '/../vayu', 'match'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    $stdout = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    $exit = proc_close($proc);
    ok($exit === 0, "vayu match ({$label}) exits 0, got {$exit}: {$stdout}");
    ok(str_contains($stdout, 'Road matching disabled'), "vayu match ({$label}) says matching is disabled");
}
configure(['MATCH_ENABLED' => 'true', 'MATCH_ENGINE' => 'mapbox', 'MATCH_ACCESS_TOKEN' => TOKEN, 'MATCH_MAX_COORDINATES' => '10']);
MapMatch::useTransport($identity);

// Fan-out never builds: a stale row (trace grew) is null and costs nothing.
db_execute('UPDATE day_routes SET point_count = point_count + 1 WHERE employee_id = ? AND work_date = ?', ['rep', $day]);
$calls = [];
ok(MapMatch::forDay('rep', $day, false, false) === null && $calls === [], 'Fan-out read ($allowBuild=false) on a stale day returns null and makes no request');
db_execute('UPDATE day_routes SET point_count = point_count - 1 WHERE employee_id = ? AND work_date = ?', ['rep', $day]);

// Low confidence never decides on Mapbox (only the ratio gate does).
MapMatch::invalidate('rep', $day);
MapMatch::useTransport(static function (string $m, string $url, ?array $j) use ($identity) {
    $body = $identity($m, $url, $j);
    $body['matchings'][0]['confidence'] = 0.001;
    return $body;
});
ok(MapMatch::forDay('rep', $day)['status'] === 'ok', '…but never used to reject a Mapbox match');

// Ratio gate still applies: a matcher that draws a 10x detour is rejected.
MapMatch::invalidate('rep', $day);
MapMatch::useTransport(static function (string $m, string $url, ?array $j) {
    $path = explode('/', (string) parse_url($url, PHP_URL_PATH));
    $pairs = explode(';', end($path));
    [$lng, $lat] = array_map('floatval', explode(',', $pairs[0]));
    [$lng2, $lat2] = array_map('floatval', explode(',', end($pairs)));
    return ['code' => 'Ok', 'matchings' => [['confidence' => 0.99, 'geometry' => Polyline::encode([
        [$lat, $lng], [$lat + 0.05, $lng], [$lat2, $lng2],
    ])]]];
});
ok(MapMatch::forDay('rep', $day) === null, 'A detour outside the 0.4–2.5 ratio is drawn raw');
ok(str_contains((string) MapMatch::lastError(), 'ratio'), 'The ratio gate is the recorded reason');

// 429: null, no retry, nothing cached, the rest of the day not attempted.
MapMatch::invalidate('rep', $day);
$calls = [];
MapMatch::useTransport(static function (string $m, string $url, ?array $j) use (&$calls) {
    $calls[] = $url;
    return ['__status' => 429, 'body' => ['message' => 'Too Many Requests for ' . $url]];
});
ok(MapMatch::forDay('rep', $day) === null, '429 → null (draw the raw trace)');
ok(count($calls) === 1, '429 is not retried and stops the day (got ' . count($calls) . ' calls)');
ok(MapMatch::lastStatus() === 429, 'lastStatus() reports 429 for the cron batch to stop on');
ok(!str_contains((string) MapMatch::lastError(), TOKEN), 'The token in an echoed URL never reaches lastError: ' . MapMatch::lastError());
ok(db_fetch_one('SELECT 1 FROM route_geometry WHERE employee_id = ? AND work_date = ?', ['rep', $day]) === false,
    'A rate-limited day is not cached, so the next run retries it');

// Network down (transport null) is transient too.
MapMatch::useTransport(static fn() => null);
ok(MapMatch::forDay('rep', $day) === null, 'Unreachable matcher → null');
ok(db_fetch_one('SELECT 1 FROM route_geometry WHERE employee_id = ? AND work_date = ?', ['rep', $day]) === false,
    'An unreachable matcher caches nothing');

// --------------------------------------------------------- valhalla forDay

configure(['MATCH_ENABLED' => 'true', 'MATCH_ENGINE' => 'valhalla', 'MATCH_BASE_URL' => 'https://valhalla.example.test/']);
$sent = [];
MapMatch::useTransport(static function (string $method, string $url, ?array $json) use (&$sent) {
    $sent[] = [$method, $url, $json];
    // Session 1 gets the recorded response; session 2 (6 fixes) an error.
    return count($json['shape']) === 26 ? fixture('valhalla-trace-attributes.json') : ['__status' => 400, 'body' => fixture('valhalla-error-444.json')];
});
$v = MapMatch::forDay('rep', $day);
ok($sent[0][0] === 'POST' && $sent[0][1] === 'https://valhalla.example.test/trace_attributes', 'Valhalla is a POST to {base}/trace_attributes');
ok($v !== null && $v['status'] === 'partial', 'Session 1 matched from the recording, session 2 refused (444) → partial');
ok($v['segments'][0]['matched'] && abs($v['segments'][0]['confidence'] - 0.962) < 0.001, 'Segment confidence is the 25/26 matched share');
ok(!$v['segments'][1]['matched'], 'A 400 from Valhalla leaves that segment raw');
ok($v['engine'] === 'valhalla' && $v['profile'] === 'motor_scooter', 'Cached as valhalla · motor_scooter');

// The matched-share gate rejects a trace that mostly missed the road.
MapMatch::invalidate('rep', $day);
MapMatch::useTransport(static function (string $m, string $u, ?array $json) {
    $body = fixture('valhalla-trace-attributes.json');
    foreach ($body['matched_points'] as $i => &$p) { if ($i % 2) $p['type'] = 'unmatched'; }
    return count($json['shape']) === 26 ? $body : ['__status' => 400, 'body' => fixture('valhalla-error-444.json')];
});
ok(MapMatch::forDay('rep', $day) === null, 'Half the fixes unmatched → below 70 % → raw');

MapMatch::useTransport(null);

// Matching is display only: the stored measured distance is untouched by any of it.
ok((float) db_fetch_one('SELECT total_distance_km FROM day_routes WHERE employee_id = ?', ['rep'])['total_distance_km'] === 0.0,
    'day_routes.total_distance_km is never written by MapMatch');

configure([]);
echo "map-match: {$checks} checks passed\n";
