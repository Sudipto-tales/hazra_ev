<?php

/**
 * Road matching: turns a 15-second GPS trace into the streets that were ridden.
 *
 * **Matching, not directions.** A directions call answers "what is the fastest
 * way from A to B" and will happily invent a bypass nobody took. A matcher is
 * given the whole trace and returns the road chain that best *explains* it —
 * an HMM whose emissions are fix-to-road distances and whose transitions
 * compare road distance against the straight-line hop. At a 15 s interval and
 * 40 km/h the hops are ~165 m, which is exactly the range where the wrong
 * parallel street becomes plausible, so every signal that disambiguates
 * (timestamps, per-point accuracy radius) is sent rather than defaulted.
 *
 * Three engines, one interface:
 *
 * | Engine | Two-wheeler | Hosting |
 * | --- | --- | --- |
 * | Mapbox `/matching/v5` | no — `mapbox/driving` is the closest profile | hosted, token, 100 coords + 50 m radius per request, 300 req/min |
 * | OSRM `/match` | needs a forked `motorcycle.lua`; stock profiles are car/bike/foot and `bike` is a *bicycle* | self-hosted (or the no-SLA demo) |
 * | Valhalla `/trace_attributes` | `motorcycle` and `motor_scooter` costings ship with it | self-hosted; costing chosen per request; per-fix matched/unmatched verdict |
 *
 * **Off unless switched on.** `MATCH_ENABLED` defaults to false — unset or
 * blank both mean disabled — and the current product decision is to draw the
 * raw GPS trace. While disabled nothing here touches the network and
 * [self::forDay] returns null without reading `route_geometry`, so geometry
 * cached by an earlier matched run is not served either. The code is kept so
 * matching can be opted into by config later.
 *
 * Mapbox speaks the OSRM wire format, so it rides the OSRM path, but its terms
 * require matched results to be displayed on a Mapbox map; our maps are Google
 * Maps (web) and flutter_map (app), so Mapbox is not usable as things stand.
 * Valhalla is the better matcher for a two-wheeler fleet and needs a VPS.
 * OSRM stays the engine default because the mobile client already speaks it.
 * Setup, licensing and the cron job that fills the cache:
 * `website/docs/road-matching.md`.
 *
 * **Display only.** Matched geometry is drawn; it is never measured. Paid and
 * reported distance is haversine over the raw fixes (`Engine::chainDistance`),
 * and `distanceKm` here is the length of the drawn line, nothing more.
 *
 * Every failure returns null and the caller keeps the raw trace. A matcher
 * being down is a degraded map, never an error screen. [self::lastError] says
 * why, for `php vayu match` to print.
 *
 * Every MATCH_* value is read through [self::setting], which treats an empty
 * string as unset: `.env.example` ships `MATCH_BASE_URL=` blank, and a blank
 * that leaked through as a value made the base URL "" and the chunk size 2.
 */
final class MapMatch
{
    public const ENGINE_OSRM     = 'osrm';
    public const ENGINE_VALHALLA = 'valhalla';
    public const ENGINE_MAPBOX   = 'mapbox';

    /** Fixes closer than this add nothing and eat the per-request budget. */
    private const MIN_POINT_SPACING_M = 8.0;

    /**
     * A run of fixes staying inside this radius is a parked vehicle, and gets
     * collapsed to its two endpoints before anything else.
     *
     * Distance thinning alone does not catch it: a phone parked with 15 m
     * accuracy drifts in ~13 m steps, so every fix clears
     * [self::MIN_POINT_SPACING_M] against the *last kept* point while the whole
     * cluster spans twelve metres. Ten of those fill a request with a blob the
     * matcher cannot resolve, and the trace that carried real information never
     * gets sent.
     *
     * Well under `stop_radius_metres` (75 m by default) so this only removes
     * standing still, never slow riding.
     */
    private const STATIONARY_RADIUS_M = 20.0;

    /** Shorter runs than this are drift, not a dwell, and are left alone. */
    private const STATIONARY_MIN_FIXES = 4;

    /**
     * Per-point GPS uncertainty handed to the matcher, clamped from the fix's
     * own reported accuracy. On OSRM `radiuses` *is* this number (a standard
     * deviation; OSRM searches a multiple of it). On Valhalla it is the
     * per-point `accuracy`, the sigma of the emission model.
     */
    private const MIN_RADIUS_M = 6.0;
    private const MAX_RADIUS_M = 45.0;

    /**
     * Valhalla's per-point `radius` (and Mapbox's `radiuses`) is a different
     * thing from self-hosted OSRM's: it is a
     * **hard candidate cutoff** — meili searches `max(radius, accuracy)` and
     * nothing beyond it. Android's reported accuracy is a 68 % radius, so
     * sending it as the cutoff (what this code used to do) left roughly one
     * fix in three with its true road outside the circle: unmatched, or worse,
     * snapped to the only road that was inside. The search circle is therefore
     * a multiple of the accuracy, floored so a confident fix on a wide road
     * still reaches the centreline, and capped below Valhalla's default
     * `service_limits.trace.max_search_radius` (100 m).
     */
    private const CUTOFF_SEARCH_FACTOR = 3.0;
    private const CUTOFF_MIN_SEARCH_M = 20.0;
    private const VALHALLA_MAX_SEARCH_M = 75.0;

    /** Mapbox rejects a radius above 50 m (documented range 0.0–50.00). */
    private const MAPBOX_MAX_RADIUS_M = 50.0;

    /** Mapbox returns 422 TooManyCoordinates above 100 per request. */
    private const MAPBOX_MAX_COORDINATES = 100;

    /** Mapbox's Map Matching profiles; anything else is a 404 ProfileNotFound. */
    private const MAPBOX_PROFILES = [
        'mapbox/driving', 'mapbox/driving-traffic', 'mapbox/cycling', 'mapbox/walking',
    ];

    /**
     * Default per-request coordinate budget, per engine. Self-hosted OSRM
     * allows 100 (`--max-matching-size`), and the public demo host caps /match
     * at **10**, so this is an env knob rather than a constant.
     *
     * Valhalla's own ceiling is `service_limits.trace.max_shape` (16 000) and
     * `trace.max_distance` (200 km of trace). 500 thinned fixes is two hours of
     * riding at ~150 m a fix — well inside both — and a longer window gives the
     * HMM more context, so far fewer seams than at 100.
     */
    private const DEFAULT_MAX_COORDINATES_OSRM = 100;
    private const DEFAULT_MAX_COORDINATES_VALHALLA = 500;
    private const VALHALLA_MAX_SHAPE = 16000;

    /**
     * Valhalla costings that take a GPS trace. Anything else in MATCH_PROFILE
     * (typically `driving`, left over from an OSRM setup) would make every
     * request a 400 and every day silently raw, so it falls back to the
     * two-wheeler default instead.
     */
    private const VALHALLA_COSTINGS = [
        'motor_scooter', 'motorcycle', 'auto', 'bicycle', 'pedestrian',
        'bus', 'taxi', 'truck',
    ];

    /**
     * Below this share of fixes landing on the road, the match is a guess, and
     * drawing a guess as a solid road is worse than drawing the honest raw
     * trace. **Valhalla only**, and computed from `matched_points[].type`.
     *
     * Why not the engines' own confidence numbers:
     *
     * - OSRM's `confidence` is a product of per-transition probabilities, so it
     *   decays with the length of the trace and is not comparable between
     *   requests: measured against this dataset, chunks that matched real
     *   streets to within 8 % of the raw distance came back at 0.002, 0.089,
     *   0.258 and 0.486. It is still reported; it never decides anything.
     * - Valhalla's `confidence_score` is **always exactly 1.0 for the best
     *   path**: it is `best_raw_score / this_raw_score` (thor
     *   `trace_route_action.cc`, 3.9.x), i.e. only meaningful for alternates.
     *   This code used to gate on it at 0.30, which therefore never rejected
     *   anything.
     *
     * `matched_points` is one entry per input fix, typed `matched`,
     * `interpolated` (too close to its neighbour to need its own state, drawn
     * on the matched path) or `unmatched` (no road inside its search circle, or
     * the HMM could not reach it). The share of the first two is what this
     * gate reads, and it is the number reported as `confidence`.
     */
    private const MIN_MATCHED_FRACTION = 0.70;

    /**
     * The gate that actually works on both engines: how far the matched road
     * length may drift from the thinned raw length.
     *
     * Above the ceiling the matcher detoured to reach fixes that are not on the
     * network — a field, a factory yard, a trace recorded indoors — and the
     * "road" it drew is fiction. Below the floor it discarded most of the trace
     * and matched a fragment. Snapping legitimately shortens a noisy trace, so
     * the floor is the looser of the two.
     */
    private const MIN_DISTANCE_RATIO = 0.4;
    private const MAX_DISTANCE_RATIO = 2.5;

    private const DEFAULT_TIMEOUT = 12;

    // ------------------------------------------------------------ public API

    /**
     * Cached matched geometry for one employee-day, matching on a miss.
     *
     * Returns null when matching is disabled, the day has nothing to match, or
     * every engine call failed — all three mean "draw the raw trace".
     *
     * `$allowBuild = false` serves the cache and nothing else. That is the mode
     * a fan-out read wants: matching a day costs seconds, so a twenty-person
     * team map that filled its own misses inline would be a forty-second
     * request. Those misses are for `php vayu match` to fill, not a page load.
     *
     * @return array{engine: string, profile: string, status: string, confidence: float,
     *               distanceKm: float, segments: array<int, array>}|null
     */
    public static function forDay(
        string $employeeId,
        string $workDate,
        bool $force = false,
        bool $allowBuild = true,
    ): ?array {
        self::$lastError = null;
        self::$lastStatus = 0;

        // Disabled means raw trace everywhere, including days matched while it
        // was on: the cache is not read, only left in place (it revalidates
        // itself on point count, engine and profile if matching returns).
        if (!self::enabled()) {
            return null;
        }

        $sourceCount = (int) (db_fetch_one(
            "SELECT point_count FROM day_routes WHERE employee_id = ? AND work_date = ?",
            [$employeeId, $workDate],
        )['point_count'] ?? 0);

        if ($sourceCount < 2) {
            return null;
        }

        $cached = db_fetch_one(
            "SELECT * FROM route_geometry WHERE employee_id = ? AND work_date = ?",
            [$employeeId, $workDate],
        );

        // A late offline batch moves point_count; an ops profile change moves
        // engine/profile. Either makes the stored geometry a different answer
        // to a different question.
        $fresh = $cached
            && !$force
            && (int) $cached['source_point_count'] === $sourceCount
            && $cached['engine'] === self::engine()
            && $cached['profile'] === self::profile();

        if ($fresh) {
            return self::present($cached);
        }

        if (!$allowBuild) {
            // A stale row is still the wrong answer, so it is not served as a
            // consolation prize — the raw trace is honest, stale roads are not.
            return null;
        }

        return self::build($employeeId, $workDate, $sourceCount);
    }

    /**
     * Drops the cached geometry. Called wherever the raw route is rebuilt —
     * re-matching is deliberately *not* done there, because ingest is a write
     * path and the matcher is a network hop.
     */
    public static function invalidate(string $employeeId, string $workDate): void
    {
        db_execute(
            "DELETE FROM route_geometry WHERE employee_id = ? AND work_date = ?",
            [$employeeId, $workDate],
        );
    }

    /**
     * Strictly opt-in: only an explicit truthy MATCH_ENABLED (`true`, `1`,
     * `yes`, `on`) turns matching on. Unset, blank, or anything else is off, so
     * an environment that never heard of the key never calls a public matcher.
     */
    public static function enabled(): bool
    {
        return filter_var(self::setting('MATCH_ENABLED', 'false'), FILTER_VALIDATE_BOOLEAN);
    }

    public static function engine(): string
    {
        $engine = strtolower((string) self::setting('MATCH_ENGINE', self::ENGINE_OSRM));

        return match ($engine) {
            self::ENGINE_VALHALLA => self::ENGINE_VALHALLA,
            self::ENGINE_MAPBOX   => self::ENGINE_MAPBOX,
            default               => self::ENGINE_OSRM,
        };
    }

    /**
     * **On OSRM this is a label, not a selector.** The profile is compiled into
     * the graph by `osrm-extract`, and the URL segment is ignored — the public
     * demo answers `/match/v1/banana/...` exactly as it answers `/driving/`.
     * So a MATCH_PROFILE of `motorcycle` pointed at a car graph yields car
     * routing while every payload claims otherwise. Two-wheeler routing on OSRM
     * is an infrastructure decision (build the graph from a motorcycle.lua),
     * never a config one.
     *
     * On Valhalla it *is* a selector: costing is chosen per request, so one
     * host serves motor_scooter, motorcycle and auto from the same tiles.
     *
     * On Mapbox it is a selector among four car/bike/foot profiles; there is no
     * two-wheeler profile, so `mapbox/driving` is the default. A bare `driving`
     * is accepted and prefixed; anything unknown falls back to the default
     * rather than turning every request into a 404.
     */
    public static function profile(): string
    {
        $configured = (string) self::setting('MATCH_PROFILE', '');

        if (self::engine() === self::ENGINE_VALHALLA) {
            $costing = strtolower($configured);

            return in_array($costing, self::VALHALLA_COSTINGS, true) ? $costing : 'motor_scooter';
        }

        if (self::engine() === self::ENGINE_MAPBOX) {
            $profile = strtolower($configured);
            if ($profile !== '' && !str_contains($profile, '/')) {
                $profile = 'mapbox/' . $profile;
            }

            return in_array($profile, self::MAPBOX_PROFILES, true) ? $profile : 'mapbox/driving';
        }

        return $configured !== '' ? $configured : 'driving';
    }

    public static function baseUrl(): string
    {
        $default = match (self::engine()) {
            self::ENGINE_VALHALLA => 'http://127.0.0.1:8002',
            self::ENGINE_MAPBOX   => 'https://api.mapbox.com/matching/v5',
            default               => 'https://router.project-osrm.org',
        };

        return rtrim((string) self::setting('MATCH_BASE_URL', $default), '/');
    }

    public static function timeout(): int
    {
        $seconds = (int) self::setting('MATCH_TIMEOUT_SECONDS', (string) self::DEFAULT_TIMEOUT);

        return $seconds >= 1 ? $seconds : self::DEFAULT_TIMEOUT;
    }

    /**
     * Set MATCH_MAX_COORDINATES=10 when pointing at router.project-osrm.org.
     * A value that is not a usable number falls back to the engine default
     * rather than to 2, which would turn every segment into directions queries.
     */
    public static function maxCoordinates(): int
    {
        [$default, $ceiling] = match (self::engine()) {
            self::ENGINE_VALHALLA => [self::DEFAULT_MAX_COORDINATES_VALHALLA, self::VALHALLA_MAX_SHAPE],
            self::ENGINE_MAPBOX   => [self::MAPBOX_MAX_COORDINATES, self::MAPBOX_MAX_COORDINATES],
            default               => [self::DEFAULT_MAX_COORDINATES_OSRM, PHP_INT_MAX],
        };

        $configured = (int) self::setting('MATCH_MAX_COORDINATES', (string) $default);

        return $configured < 2 ? $default : min($configured, $ceiling);
    }

    /**
     * MATCH_ACCESS_TOKEN — Mapbox only. A secret: it is appended to the
     * request URL and nowhere else, and [self::redact] scrubs it from every
     * diagnostic. Never echo it, never put it in `.env.example`.
     */
    private static function accessToken(): string
    {
        return (string) self::setting('MATCH_ACCESS_TOKEN', '');
    }

    /**
     * Scrubs the access token from any string bound for a log or a terminal:
     * both the literal value and any `access_token=` query parameter.
     */
    public static function redact(string $text): string
    {
        $token = self::accessToken();
        if ($token !== '') {
            $text = str_replace([$token, rawurlencode($token)], '[redacted]', $text);
        }

        return (string) preg_replace('/(access_token=)[^&\s"]+/', '$1[redacted]', $text);
    }

    /**
     * HTTP status of the most recent matcher call (0 for a transport
     * failure). `php vayu match` stops its batch on 429 instead of spending
     * the rest of the run on requests that will be refused too.
     */
    public static function lastStatus(): int
    {
        return self::$lastStatus;
    }

    /**
     * Why the most recent match attempt fell back to the raw trace, or null
     * if it did not. Diagnostics for `php vayu match`; never sent on the wire.
     */
    public static function lastError(): ?string
    {
        return self::$lastError;
    }

    /**
     * The effective configuration, for `php vayu match --check`.
     *
     * @return array{enabled: bool, engine: string, profile: string, baseUrl: string,
     *               timeoutSeconds: int, maxCoordinates: int, tokenSet: bool}
     */
    public static function describe(): array
    {
        return [
            'enabled'        => self::enabled(),
            'engine'         => self::engine(),
            'profile'        => self::profile(),
            'baseUrl'        => self::baseUrl(),
            'timeoutSeconds' => self::timeout(),
            'maxCoordinates' => self::maxCoordinates(),
            'tokenSet'       => self::accessToken() !== '',
        ];
    }

    /**
     * Can this host reach the matcher? Valhalla answers `GET /status` with its
     * version and tileset timestamp; OSRM and Mapbox have no status route, so
     * they are probed with a real two-point match in Bardhaman (on Mapbox
     * that is one billable request).
     *
     * @return array{ok: bool, detail: string}
     */
    public static function probe(): array
    {
        if (self::engine() === self::ENGINE_VALHALLA) {
            $body = self::http('GET', self::baseUrl() . '/status');
            if ($body === null) {
                return ['ok' => false, 'detail' => (string) self::$lastError];
            }

            $built = isset($body['tileset_last_modified'])
                ? gmdate('Y-m-d H:i\Z', (int) $body['tileset_last_modified'])
                : 'unknown';

            return [
                'ok'     => true,
                'detail' => 'valhalla ' . ($body['version'] ?? '?') . ', tiles built ' . $built,
            ];
        }

        $body = self::http('GET', self::osrmUrl([
            ['lat' => 23.2330, 'lng' => 87.8609, 'ts' => 1_700_000_000, 'accuracy' => 10.0],
            ['lat' => 23.2343, 'lng' => 87.8606, 'ts' => 1_700_000_015, 'accuracy' => 10.0],
        ]));

        if ($body === null) {
            return ['ok' => false, 'detail' => (string) self::$lastError];
        }

        return ['ok' => true, 'detail' => self::engine() . ' answered code=' . ($body['code'] ?? '?')];
    }

    /**
     * Test seam: replaces the network. The callable receives
     * `(string $method, string $url, ?array $json)` and returns the decoded
     * body, or null for any failure. Pass null to restore curl.
     */
    public static function useTransport(?callable $transport): void
    {
        self::$transport = $transport;
    }

    /** @var callable|null */
    private static $transport = null;

    private static ?string $lastError = null;

    private static int $lastStatus = 0;

    /**
     * env() with an empty string treated as unset. env() already skips blanks
     * in $_ENV/$_SERVER, but a variable exported blank by the process (a CI
     * runner, a container `-e MATCH_BASE_URL=`) comes through getenv() as "".
     */
    private static function setting(string $key, string $default): string
    {
        $value = trim((string) env($key, $default));

        return $value === '' ? $default : $value;
    }

    // -------------------------------------------------------------- building

    private static function build(string $employeeId, string $workDate, int $sourceCount): ?array
    {
        // Mocked (fake-GPS) fixes are not snapped to roads: a spoofed teleport
        // has no road to match, and the raw trace still draws them flagged
        // (route tuple slot 7). Pre-039 fixes are all is_mocked = 0.
        $rows = db_fetch_all(
            "SELECT s.seq, f.lat, f.lng, f.recorded_at, f.accuracy_m
               FROM location_fixes f
               JOIN work_sessions s ON s.id = f.session_id
              WHERE s.employee_id = ? AND s.work_date = ? AND f.is_mocked = 0
              ORDER BY s.seq, f.recorded_at, f.id",
            [$employeeId, $workDate],
        );

        if (!$rows) {
            self::invalidate($employeeId, $workDate);
            return null;
        }

        /** @var array<int, array<int, array>> $bySeq */
        $bySeq = [];
        foreach ($rows as $row) {
            $bySeq[(int) $row['seq']][] = [
                'lat'      => (float) $row['lat'],
                'lng'      => (float) $row['lng'],
                'ts'       => (int) strtotime($row['recorded_at']),
                'accuracy' => (float) $row['accuracy_m'],
            ];
        }

        $segments = [];
        $matchedCount = 0;
        $matchableCount = 0;
        $distance = 0.0;
        $confidence = 1.0;

        foreach ($bySeq as $seq => $fixes) {
            if (count($fixes) < 2) {
                continue;
            }
            $matchableCount++;

            self::$lastStatus = -1;
            $matched = self::matchSegment($fixes);

            // A gate rejecting a segment is an answer and is cached as
            // "partial". A matcher that was unreachable, rate limited or
            // erroring is not: caching that would freeze a half-raw day until
            // its point count next changed. Stop here (no point spending more
            // requests into a 429) and let the next read or cron run retry.
            if ($matched === null && self::transientFailure()) {
                return null;
            }

            // The fallback is the raw session trace, encoded the same way, so
            // the client draws one kind of thing and the seam is a flag on the
            // segment rather than a different field.
            $points = $matched['points'] ?? array_map(
                static fn(array $f) => [$f['lat'], $f['lng']],
                $fixes,
            );

            $segmentDistance = self::pathDistanceKm($points);
            $distance += $segmentDistance;

            if ($matched !== null) {
                $matchedCount++;
                $confidence = min($confidence, $matched['confidence']);
            }

            $segments[] = [
                'seq'        => $seq,
                'polyline'   => Polyline::encode($points),
                'pointCount' => count($points),
                'distanceKm' => round($segmentDistance, 4),
                'matched'    => $matched !== null,
                // OSRM often reports 0 here even on a good match; `ratio` is the
                // number this code actually trusted, so both are sent.
                'confidence' => $matched === null ? 0.0 : round($matched['confidence'], 3),
                'ratio'      => $matched === null ? null : round($matched['ratio'], 3),
            ];
        }

        if ($matchableCount === 0) {
            self::invalidate($employeeId, $workDate);
            return null;
        }

        $status = match (true) {
            $matchedCount === 0              => 'failed',
            $matchedCount < $matchableCount  => 'partial',
            default                          => 'ok',
        };

        // A day where nothing matched is not worth a cache row: the next read
        // should retry, because the usual cause is a matcher that was down.
        if ($status === 'failed') {
            self::invalidate($employeeId, $workDate);
            return null;
        }

        $record = [
            'engine'              => self::engine(),
            'profile'             => self::profile(),
            'status'              => $status,
            'segments'            => $segments,
            'confidence'          => round($matchedCount === 0 ? 0.0 : $confidence, 3),
            'matched_distance_km' => round($distance, 4),
            'source_point_count'  => $sourceCount,
        ];

        db_execute(
            "INSERT INTO route_geometry
                (employee_id, work_date, engine, profile, status, segments,
                 confidence, matched_distance_km, source_point_count, matched_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (employee_id, work_date) DO UPDATE SET
                engine = excluded.engine,
                profile = excluded.profile,
                status = excluded.status,
                segments = excluded.segments,
                confidence = excluded.confidence,
                matched_distance_km = excluded.matched_distance_km,
                source_point_count = excluded.source_point_count,
                matched_at = excluded.matched_at",
            [
                $employeeId, $workDate, $record['engine'], $record['profile'], $record['status'],
                json_encode($record['segments']), $record['confidence'], $record['matched_distance_km'],
                $sourceCount, Wire::now(),
            ],
        );

        return self::present($record);
    }

    /** Was the last matcher failure the network's fault rather than the trace's? */
    private static function transientFailure(): bool
    {
        $status = self::$lastStatus;

        return $status === 0 || $status === 429 || $status >= 500;
    }

    /** @param array<string, mixed> $row a DB row or a freshly built record */
    private static function present(array $row): array
    {
        $segments = is_string($row['segments'])
            ? Wire::json($row['segments'], [])
            : $row['segments'];

        return [
            'engine'     => (string) $row['engine'],
            'profile'    => (string) $row['profile'],
            'status'     => (string) $row['status'],
            'confidence' => Wire::float($row['confidence']),
            'distanceKm' => Wire::float($row['matched_distance_km']),
            'segments'   => $segments,
        ];
    }

    // -------------------------------------------------------------- matching

    /**
     * One session segment, matched end to end.
     *
     * A chunk that fails poisons the whole segment rather than being stitched
     * to its snapped neighbours: half road, half chord reads as a rendering bug
     * and hides the fact that the matcher failed at all.
     *
     * @param array<int, array{lat: float, lng: float, ts: int, accuracy: float}> $fixes
     * @return array{points: array<int, array{0: float, 1: float}>, confidence: float, ratio: float}|null
     */
    private static function matchSegment(array $fixes): ?array
    {
        $thinned = self::thin(self::collapseStationary($fixes));
        if (count($thinned) < 2) {
            self::$lastError = 'fewer than 2 fixes after thinning';
            return null;
        }

        $valhalla = self::engine() === self::ENGINE_VALHALLA;
        $points = [];
        $confidence = 1.0;

        foreach (self::chunk($thinned) as $chunk) {
            $part = $valhalla
                ? self::valhallaMatch($chunk)
                : self::osrmMatch($chunk);

            if ($part === null || count($part['points']) < 2) {
                self::$lastError ??= 'matcher returned no geometry';
                return null;
            }

            $confidence = min($confidence, $part['confidence']);
            self::append($points, $part['points']);
        }

        if (count($points) < 2) {
            self::$lastError = 'matched geometry has fewer than 2 points';
            return null;
        }

        if ($valhalla && $confidence < self::MIN_MATCHED_FRACTION) {
            self::$lastError = sprintf(
                'only %.0f%% of fixes matched a road (needs %.0f%%)',
                $confidence * 100,
                self::MIN_MATCHED_FRACTION * 100,
            );
            return null;
        }

        $rawKm = self::pathDistanceKm(array_map(
            static fn(array $f) => [$f['lat'], $f['lng']],
            $thinned,
        ));

        if ($rawKm <= 0.0) {
            self::$lastError = 'raw trace has zero length';
            return null;
        }

        $ratio = self::pathDistanceKm($points) / $rawKm;

        if ($ratio < self::MIN_DISTANCE_RATIO || $ratio > self::MAX_DISTANCE_RATIO) {
            self::$lastError = sprintf(
                'matched/raw length ratio %.2f outside %.1f–%.1f',
                $ratio,
                self::MIN_DISTANCE_RATIO,
                self::MAX_DISTANCE_RATIO,
            );
            return null;
        }

        return ['points' => $points, 'confidence' => $confidence, 'ratio' => $ratio];
    }

    /**
     * OSRM `/match/v1/{profile}/{coords}`, or Mapbox
     * `/matching/v5/{profile}/{coords}` — the same request and the same
     * response shape, so one path serves both.
     */
    private static function osrmMatch(array $chunk): ?array
    {
        $body = self::http('GET', self::osrmUrl($chunk));

        return $body === null ? null : self::parseOsrm($body);
    }

    /**
     * The GET URL for one chunk. Public for the test suite; anything that
     * logs it must go through [self::redact] first, because on Mapbox it
     * carries the access token.
     *
     * `timestamps` is the signal that stops the matcher choosing a road the
     * rider could not have covered in fifteen seconds; both engines demand them
     * strictly increasing, which a device clock does not guarantee, so
     * [self::monotonic] repairs the sequence rather than dropping fixes.
     * `tidy=true` collapses the near-duplicate fixes a stationary phone emits,
     * which otherwise make the matcher spin in place.
     *
     * OSRM only: `gaps=ignore` (a tracking trace legitimately has holes and
     * without it OSRM refuses the request instead of returning several
     * matchings) and `annotations=false`. Mapbox documents neither value, so
     * they are not sent there — it splits at gaps into several matchings by
     * itself.
     *
     * `radiuses` means different things on the two hosts. Self-hosted OSRM
     * reads it as the fix's standard deviation and searches a multiple of it.
     * Mapbox documents it as "the maximum distance a coordinate can be moved"
     * — a hard cutoff, default 5 m, capped at **50** — so there it gets the
     * same widened search circle as Valhalla, clamped to 50.
     */
    public static function osrmUrl(array $chunk): string
    {
        $mapbox = self::engine() === self::ENGINE_MAPBOX;

        $coords = [];
        $radiuses = [];
        foreach ($chunk as $fix) {
            $coords[] = self::num((float) $fix['lng']) . ',' . self::num((float) $fix['lat']);
            $radiuses[] = self::num($mapbox
                ? self::searchRadius((float) $fix['accuracy'], self::MAPBOX_MAX_RADIUS_M)
                : self::radius((float) $fix['accuracy']));
        }

        $query = [
            'geometries' => 'polyline6',
            'overview'   => 'full',
            'radiuses'   => implode(';', $radiuses),
            'timestamps' => implode(';', self::monotonic($chunk)),
            'tidy'       => 'true',
        ];

        if ($mapbox) {
            // Profile is `mapbox/driving`: the slash is a path separator, so
            // each part is encoded on its own.
            $path = '/' . implode('/', array_map('rawurlencode', explode('/', self::profile())));
            $query['access_token'] = self::accessToken();
        } else {
            $path = '/match/v1/' . rawurlencode(self::profile());
            $query['gaps'] = 'ignore';
            $query['annotations'] = 'false';
        }

        return self::baseUrl() . $path . '/' . implode(';', $coords) . '?' . http_build_query($query);
    }

    /**
     * Reads an OSRM/Mapbox match response. Public for the test suite.
     *
     * Geometry is polyline6 because that is what was asked for; Mapbox's own
     * default would be precision 5, which this codec would misread by 10x.
     * `NoMatch` / `NoSegment` arrive as HTTP 200 with a non-Ok `code`.
     *
     * @return array{points: array<int, array{0: float, 1: float}>, confidence: float}|null
     */
    public static function parseOsrm(array $body): ?array
    {
        if (($body['code'] ?? null) !== 'Ok') {
            self::$lastError = self::engine() . ' code ' . (string) ($body['code'] ?? '?');
            return null;
        }

        $matchings = $body['matchings'] ?? null;
        if (!is_array($matchings) || $matchings === []) {
            self::$lastError = self::engine() . ' returned no matchings';
            return null;
        }

        // A trace with gaps comes back as several matchings, in trace order,
        // so concatenating them is correct.
        $points = [];
        $confidence = 1.0;

        foreach ($matchings as $matching) {
            if (!is_array($matching) || !is_string($matching['geometry'] ?? null)) {
                continue;
            }
            self::append($points, Polyline::decode($matching['geometry']));
            $confidence = min($confidence, (float) ($matching['confidence'] ?? 0.0));
        }

        if ($points === []) {
            self::$lastError = self::engine() . ' matchings carry no geometry';
            return null;
        }

        return ['points' => $points, 'confidence' => $confidence];
    }

    /**
     * Valhalla `/trace_attributes` with `shape_match=map_snap`.
     *
     * `trace_attributes` rather than `trace_route` because only the former
     * returns per-fix `matched_points`, and a matched road with no per-fix
     * verdict is a line this code has no way to distrust.
     */
    private static function valhallaMatch(array $chunk): ?array
    {
        $body = self::http('POST', self::baseUrl() . '/trace_attributes', self::valhallaRequest($chunk));

        return $body === null ? null : self::parseValhalla($body);
    }

    /**
     * The `/trace_attributes` body for one chunk. Public for the test suite.
     *
     * - `time` (epoch seconds, forced increasing): meili prunes candidate
     *   routes longer than `max_route_time_factor` × the elapsed time, which is
     *   what stops a 15-second hop being explained by a 3 km loop.
     * - `accuracy` is the emission sigma, `radius` the hard search cutoff —
     *   see [self::CUTOFF_SEARCH_FACTOR]. Both are integers because Valhalla
     *   parses them as `unsigned int` and would truncate a float anyway.
     * - `ignore_oneways` / `ignore_restrictions`: this is reconstructing where
     *   a rider *went*, not advising where they *may* go. A scooter ridden 200 m
     *   against a one-way is common, and obeying the sign makes the matcher
     *   invent a detour round the block. Valhalla documents both options as
     *   being for exactly this. Access rules (footways, private) still apply.
     * - `filters` keep the response to the polyline and the per-fix type.
     *   Without them every edge comes back with ~40 attributes.
     *
     * @param array<int, array{lat: float, lng: float, ts: int, accuracy: float}> $chunk
     */
    public static function valhallaRequest(array $chunk): array
    {
        $shape = [];
        $timestamps = self::monotonic($chunk);

        foreach (array_values($chunk) as $i => $fix) {
            $accuracy = self::radius((float) $fix['accuracy']);
            $search = self::searchRadius((float) $fix['accuracy'], self::VALHALLA_MAX_SEARCH_M);

            $shape[] = [
                'lat'      => round((float) $fix['lat'], 6),
                'lon'      => round((float) $fix['lng'], 6),
                'time'     => (int) $timestamps[$i],
                'accuracy' => (int) ceil($accuracy),
                'radius'   => (int) ceil($search),
            ];
        }

        $costing = self::profile();

        return [
            'shape'           => $shape,
            'costing'         => $costing,
            'costing_options' => [
                $costing => [
                    'ignore_oneways'      => true,
                    'ignore_restrictions' => true,
                ],
            ],
            'shape_match'     => 'map_snap',
            'filters'         => [
                'attributes' => ['shape', 'matched.type'],
                'action'     => 'include',
            ],
        ];
    }

    /**
     * Reads a `/trace_attributes` response. Public for the test suite.
     *
     * `shape` is an encoded polyline at **precision 6** (Valhalla's only
     * precision — `kPolylinePrecision = 1E6`), so the shared [Polyline] codec
     * decodes it unchanged. Only the best path is read; `alternate_paths` is
     * empty unless alternates were asked for, and they are not.
     *
     * `confidence` is the share of fixes typed `matched` or `interpolated` —
     * see [self::MIN_MATCHED_FRACTION] for why not `confidence_score`.
     *
     * @return array{points: array<int, array{0: float, 1: float}>, confidence: float}|null
     */
    public static function parseValhalla(array $body): ?array
    {
        if (!is_string($body['shape'] ?? null) || $body['shape'] === '') {
            self::$lastError = 'valhalla response has no shape';
            return null;
        }

        $matchedPoints = $body['matched_points'] ?? null;
        if (!is_array($matchedPoints) || $matchedPoints === []) {
            // Without per-fix types there is nothing to gate on, and an
            // ungated road is exactly what this class exists to avoid.
            self::$lastError = 'valhalla response has no matched_points';
            return null;
        }

        $onRoad = 0;
        foreach ($matchedPoints as $point) {
            $type = is_array($point) ? ($point['type'] ?? null) : null;
            if ($type === 'matched' || $type === 'interpolated') {
                $onRoad++;
            }
        }

        $points = Polyline::decode($body['shape']);
        if (count($points) < 2) {
            self::$lastError = 'valhalla shape decodes to fewer than 2 points';
            return null;
        }

        return ['points' => $points, 'confidence' => $onRoad / count($matchedPoints)];
    }

    // ------------------------------------------------------------- internals

    /**
     * Collapses each parked run to its arrival and departure fix.
     *
     * The endpoints are both kept rather than one averaged point: the matcher
     * uses the time between consecutive coordinates, and folding a
     * twenty-minute stop into a single fix would make the following hop look
     * like a twenty-minute crawl down whatever road it landed on.
     */
    private static function collapseStationary(array $fixes): array
    {
        $total = count($fixes);
        if ($total < self::STATIONARY_MIN_FIXES) {
            return $fixes;
        }

        $out = [];
        $i = 0;

        while ($i < $total) {
            $anchor = $fixes[$i];
            $end = $i;

            // Measured against the anchor, not the previous fix, so a slow
            // drift out of the car park is not mistaken for standing still.
            while ($end + 1 < $total) {
                $next = $fixes[$end + 1];
                $metres = Geo::distanceM($anchor['lat'], $anchor['lng'], $next['lat'], $next['lng']);

                if ($metres > self::STATIONARY_RADIUS_M) {
                    break;
                }
                $end++;
            }

            if ($end - $i + 1 >= self::STATIONARY_MIN_FIXES) {
                $out[] = $fixes[$i];
                $out[] = $fixes[$end];
            } else {
                for ($k = $i; $k <= $end; $k++) {
                    $out[] = $fixes[$k];
                }
            }

            $i = $end + 1;
        }

        return $out;
    }

    /**
     * Drops fixes closer than [self::MIN_POINT_SPACING_M] to the last one kept.
     * First and last always survive so the segment keeps its endpoints.
     */
    private static function thin(array $fixes): array
    {
        $out = [$fixes[0]];
        $last = count($fixes) - 1;

        for ($i = 1; $i < $last; $i++) {
            $previous = $out[count($out) - 1];
            $metres = Geo::distanceM(
                $previous['lat'], $previous['lng'],
                $fixes[$i]['lat'], $fixes[$i]['lng'],
            );

            if ($metres >= self::MIN_POINT_SPACING_M) {
                $out[] = $fixes[$i];
            }
        }

        $out[] = $fixes[$last];

        return $out;
    }

    /**
     * Splits into requests the engine will accept, overlapping by one
     * coordinate so consecutive chunks meet on the same road instead of at two
     * independently guessed points.
     *
     * The hops are spread evenly rather than packed greedily. Packing leaves a
     * runt at the end — 83 points at a limit of 10 ends on a chunk of two —
     * and a two-point chunk is a directions query with no trace to match, which
     * fails often enough that it alone would sink whole days.
     */
    private static function chunk(array $fixes): array
    {
        $limit = self::maxCoordinates();
        $total = count($fixes);

        if ($total <= $limit) {
            return [$fixes];
        }

        // A chunk of L points covers L-1 hops, and the shared point means the
        // hops, not the points, are what has to be divided up.
        $hops = $total - 1;
        $count = (int) ceil($hops / ($limit - 1));

        $out = [];
        $start = 0;

        for ($i = 0; $i < $count; $i++) {
            $take = (int) ceil(($hops - $start) / ($count - $i));
            $end = $start + $take;
            $out[] = array_slice($fixes, $start, $end - $start + 1);
            $start = $end;   // the overlap
        }

        return $out;
    }

    /**
     * Epoch seconds, forced strictly increasing. A device clock can stall or
     * step back between fixes; OSRM rejects the whole request when it does.
     *
     * @return array<int, int>
     */
    private static function monotonic(array $fixes): array
    {
        $out = [];
        $previous = null;

        foreach ($fixes as $fix) {
            $ts = (int) $fix['ts'];
            if ($previous !== null && $ts <= $previous) {
                $ts = $previous + 1;
            }
            $out[] = $ts;
            $previous = $ts;
        }

        return $out;
    }

    private static function radius(float $accuracy): float
    {
        return max(self::MIN_RADIUS_M, min(self::MAX_RADIUS_M, $accuracy));
    }

    /**
     * The widened hard-cutoff circle for engines whose radius is a cutoff
     * rather than a sigma (Valhalla, Mapbox). See [self::CUTOFF_SEARCH_FACTOR].
     */
    private static function searchRadius(float $accuracy, float $cap): float
    {
        $search = self::radius($accuracy) * self::CUTOFF_SEARCH_FACTOR;

        return max(self::CUTOFF_MIN_SEARCH_M, min($cap, $search));
    }

    /**
     * Appends, dropping a repeated join point so a chunk seam does not leave a
     * zero-length dot in the polyline.
     */
    private static function append(array &$target, array $addition): void
    {
        if ($addition === []) {
            return;
        }

        if ($target !== []) {
            $last = $target[count($target) - 1];
            if (Geo::distanceM($last[0], $last[1], $addition[0][0], $addition[0][1]) < 1.0) {
                array_shift($addition);
            }
        }

        foreach ($addition as $point) {
            $target[] = $point;
        }
    }

    private static function pathDistanceKm(array $points): float
    {
        $total = 0.0;

        for ($i = 1, $n = count($points); $i < $n; $i++) {
            $total += Geo::distanceKm(
                $points[$i - 1][0], $points[$i - 1][1],
                $points[$i][0], $points[$i][1],
            );
        }

        return $total;
    }

    /** Six decimals is ~11 cm — finer than GPS resolves, and it keeps the URL short. */
    private static function num(float $value): string
    {
        return rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.') ?: '0';
    }

    /**
     * One request. Every transport failure — DNS, TLS, timeout, 5xx, malformed
     * JSON — is the same answer to the caller: null, keep the raw trace. The
     * reason goes to [self::lastError]; Valhalla's 4xx bodies carry an
     * `error_code` and `error` worth surfacing (e.g. 171 "No suitable edges
     * near location", 444 "failed to snap the shape points").
     *
     * **No retries.** A 429 (Mapbox: 300 requests/minute) is a null like any
     * other failure: this runs inside a page request, and sleeping to retry
     * would hold the admin's map hostage to someone else's quota. The cron
     * batch sees [self::lastStatus] and stops.
     *
     * Every message is passed through [self::redact]: the Mapbox URL carries
     * the access token, and curl's own errors can echo parts of the URL.
     */
    private static function http(string $method, string $url, ?array $json = null): ?array
    {
        if (self::$transport !== null) {
            // The seam returns either a decoded body (status 200) or
            // ['__status' => int, 'body' => ?array] to simulate an HTTP error.
            $result = (self::$transport)($method, $url, $json);
            if (!is_array($result)) {
                self::$lastStatus = 0;
                self::$lastError = 'transport returned nothing';
                return null;
            }
            if (isset($result['__status'])) {
                return self::finish((int) $result['__status'], $result['body'] ?? null);
            }
            return self::finish(200, $result);
        }

        $ch = curl_init($url);
        if ($ch === false) {
            self::$lastError = 'curl_init failed';
            return null;
        }

        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => self::timeout(),
            CURLOPT_CONNECTTIMEOUT => min(5, self::timeout()),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT      => 'hazra-ev/1.0 (+route matching)',
        ];

        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = json_encode($json ?? []);
            $options[CURLOPT_HTTPHEADER] = ['Content-Type: application/json'];
        }

        curl_setopt_array($ch, $options);

        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if (!is_string($response)) {
            self::$lastStatus = 0;
            self::$lastError = self::redact('request failed: ' . ($curlError !== '' ? $curlError : 'no response'));
            return null;
        }

        $decoded = json_decode($response, true);

        return self::finish($status, is_array($decoded) ? $decoded : null);
    }

    /** Status + decoded body → the body, or null with the reason recorded. */
    private static function finish(int $status, ?array $decoded): ?array
    {
        self::$lastStatus = $status;

        if ($status !== 200) {
            $detail = is_array($decoded)
                ? trim(($decoded['error_code'] ?? '') . ' ' . ($decoded['error'] ?? $decoded['message'] ?? ''))
                : '';
            $label = $status === 429 ? 'HTTP 429 rate limited' : 'HTTP ' . $status;
            self::$lastError = self::redact($label . ($detail !== '' ? ': ' . $detail : ''));
            return null;
        }

        if ($decoded === null) {
            self::$lastError = 'response was not JSON';
            return null;
        }

        return $decoded;
    }
}
