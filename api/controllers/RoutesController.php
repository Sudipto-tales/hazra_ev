<?php

require_once __DIR__ . '/../support/V1Controller.php';

/**
 * One route; a single track is the n = 1 case. Always returns RouteTrack[].
 *
 * `subject=team` returns one element per employee, empty tracks included, so
 * the map legend can still list who did not work.
 *
 * Points are a flat [lat, lng, t, acc, spd, sessionIdx, heading, isMocked]
 * tuple array rather than objects — roughly a 4x size reduction on the largest payload in the system.
 * `t` is epoch seconds. `simplify=` is metres of Douglas-Peucker tolerance:
 * send 8 for the overview and 0 when the user zooms in. Simplification never
 * erases a mocked (fake-GPS) stretch: see Geo::simplify. Days cached before
 * slot 7 existed carry 7-slot tuples; absent slot 7 means false.
 *
 * `matched` carries the road-matched geometry beside the raw trace — never
 * instead of it. Both are sent so the client can draw the raw fixes faint under
 * the snapped road, which is how an admin tells "rode down a side street" apart
 * from "the matcher guessed". It is null for today (the trace is still being
 * written, so nothing about it is cacheable yet), when `snap=0`, and whenever
 * matching was unavailable.
 */
final class RoutesController extends V1Controller
{
    public function index(): never
    {
        $date = $this->dateParam();
        $employeeIds = $this->targets();
        $simplify = $this->hasQuery('simplify') ? (float) $this->query('simplify') : 8.0;

        // Today is still being written, so it reads live; any other date reads
        // the drawn route that was built when the session closed.
        $live = $date >= Ctx::today();

        // Matching a live day would cache an answer that is wrong by the next
        // batch, so `snap` only ever applies to a closed one.
        $snap = !$live
            && MapMatch::enabled()
            && ($this->hasQuery('snap') ? Wire::bool($this->query('snap')) : true);

        // One employee is a page the admin is waiting on and a single matcher
        // round trip; a team is a fan-out where filling every miss inline turns
        // one slow request into N of them. The team map therefore serves the
        // cache only, and `php vayu match` is what keeps it warm.
        $allowBuild = count($employeeIds) === 1;

        $tracks = [];
        foreach ($employeeIds as $employeeId) {
            $tracks[] = $this->track($employeeId, $date, $simplify, $live, $snap, $allowBuild);
        }

        if ($live) {
            Envelope::noStore();
        } else {
            header('Cache-Control: ' . Envelope::IMMUTABLE);
        }

        Envelope::ok($tracks, [
            'date'     => $date,
            'total'    => count($tracks),
            'simplify' => $simplify,
            'snap'     => $snap,
        ]);
    }

    // ------------------------------------------------------------- internals

    /** `employeeIds=a,b,c` narrows a team request without a second route. */
    private function targets(): array
    {
        $subject = Ctx::subject($this->query('subject'));

        if (!$this->hasQuery('employeeIds')) {
            return $subject['ids'];
        }

        $requested = array_values(array_filter(array_map('trim', explode(',', (string) $this->query('employeeIds')))));
        $allowed = array_flip($subject['ids']);

        $ids = array_values(array_filter($requested, static fn(string $id) => isset($allowed[$id])));

        if (!$ids) {
            Envelope::invalid('employeeIds matched nothing this token may read', 'employeeIds');
        }

        return $ids;
    }

    private function track(
        string $employeeId,
        string $date,
        float $simplify,
        bool $live,
        bool $snap,
        bool $allowBuild,
    ): array {
        $points = $live
            ? $this->livePoints($employeeId, $date, $simplify)
            : $this->storedPoints($employeeId, $date, $simplify);

        $sessions = db_fetch_all(
            "SELECT *, " . Engine::MOCKED_FIX_COUNT_SQL . "
               FROM work_sessions WHERE employee_id = ? AND work_date = ? ORDER BY seq",
            [$employeeId, $date],
        );

        $track = [
            'employeeId'      => $employeeId,
            'date'            => $date,
            'points'          => $points['tuples'],
            'sessions'        => array_map([Present::class, 'session'], $sessions),
            'stops'           => [],
            'visits'          => [],
            'totalDistanceKm' => $points['distanceKm'],
            // Cached; a miss matches on this read and stores the result, so the
            // first admin to open a day pays for it and nobody after them does.
            'matched'         => $snap
                ? MapMatch::forDay($employeeId, $date, false, $allowBuild)
                : null,
        ];

        if ($this->wants('stops') || $this->includes() === []) {
            $track['stops'] = array_map(
                [Present::class, 'stop'],
                db_fetch_all(
                    "SELECT * FROM stop_records WHERE employee_id = ? AND work_date = ? ORDER BY arrival",
                    [$employeeId, $date],
                ),
            );
        }

        if ($this->wants('visits') || $this->includes() === []) {
            $track['visits'] = array_map(
                static fn(array $v) => Present::visit($v),
                db_fetch_all(
                    "SELECT * FROM company_visits WHERE employee_id = ? AND work_date = ? ORDER BY arrival",
                    [$employeeId, $date],
                ),
            );
        }

        return $track;
    }

    private function storedPoints(string $employeeId, string $date, float $simplify): array
    {
        $row = db_fetch_one(
            "SELECT * FROM day_routes WHERE employee_id = ? AND work_date = ?",
            [$employeeId, $date],
        );

        if (!$row) {
            return ['tuples' => [], 'distanceKm' => 0.0];
        }

        // A route cached before slot 7 existed but AFTER 039 started storing
        // mocked fixes would serve those fixes as real. Such a row is stale:
        // rebuild it once, here, and read the fresh one. A pre-039 day has no
        // mocked fix, so it costs one indexed EXISTS and is never rewritten.
        if (self::lacksMockedSlot($row['polyline']) && self::dayHasMockedFix($employeeId, $date)) {
            Engine::buildDayRoute($employeeId, $date);
            $row = db_fetch_one(
                "SELECT * FROM day_routes WHERE employee_id = ? AND work_date = ?",
                [$employeeId, $date],
            ) ?: $row;
        }

        // A day cached before slot 6 / slot 7 existed is padded to the full
        // eight-slot tuple: an absent heading is null and an absent isMocked is
        // false — exactly what they meant — so every track has one shape.
        $tuples = array_map(
            static fn(array $t): array => count($t) >= 8 ? $t : array_replace([null, null, null, null, null, null, null, false], $t),
            Wire::json($row['polyline'], []),
        );

        // The stored polyline is already simplified at ~8 m; a coarser request
        // thins it further, a finer one cannot recover points that are gone.
        if ($simplify > 8.0) {
            $tuples = Geo::simplify($tuples, $simplify);
        }

        return ['tuples' => $tuples, 'distanceKm' => Wire::float($row['total_distance_km'])];
    }

    /** True when a cached polyline's tuples predate slot 7 (`isMocked`). */
    private static function lacksMockedSlot(?string $polyline): bool
    {
        $first = Wire::json($polyline, [])[0] ?? null;

        return is_array($first) && count($first) < 8;
    }

    private static function dayHasMockedFix(string $employeeId, string $date): bool
    {
        return (bool) db_fetch_one(
            "SELECT 1 FROM location_fixes f
               JOIN work_sessions s ON s.id = f.session_id
              WHERE s.employee_id = ? AND s.work_date = ? AND f.is_mocked = 1
              LIMIT 1",
            [$employeeId, $date],
        );
    }

    private function livePoints(string $employeeId, string $date, float $simplify): array
    {
        $rows = db_fetch_all(
            "SELECT f.lat, f.lng, f.recorded_at, f.accuracy_m, f.speed_kmh, f.heading_deg, f.is_mocked, s.seq
               FROM location_fixes f
               JOIN work_sessions s ON s.id = f.session_id
              WHERE s.employee_id = ? AND s.work_date = ?
              ORDER BY f.recorded_at, f.id",
            [$employeeId, $date],
        );

        $tuples = [];

        // The same headline rule Engine::buildDayRoute caches, pinned to the
        // day's own algorithm version so a live read of an old day is never
        // measured by a newer rule than the one it was stored under. Through v2
        // that is the fix-derived figure under the accuracy / minimum-step
        // gates; from v3 it is the client odometer summed off the session rows.
        $distance = Engine::liveDayDistanceKm($employeeId, $date, $rows);

        foreach ($rows as $row) {
            $tuples[] = [
                (float) $row['lat'],
                (float) $row['lng'],
                strtotime($row['recorded_at']),
                round((float) $row['accuracy_m'], 1),
                round((float) $row['speed_kmh'], 1),
                (int) $row['seq'],
                // Slot 6 — heading (02 §3.7). Additive: a six-element tuple is
                // still valid, and null means unknown, never due north.
                ($row['heading_deg'] ?? null) === null ? null : round((float) $row['heading_deg'], 1),
                // Slot 7 — isMocked (02 §3.7), additive bool. Slot 6 is always
                // emitted alongside it (null when unknown).
                (bool) (int) ($row['is_mocked'] ?? 0),
            ];
        }

        return [
            'tuples'     => Geo::simplify($tuples, $simplify),
            'distanceKm' => Wire::float($distance),
        ];
    }
}
