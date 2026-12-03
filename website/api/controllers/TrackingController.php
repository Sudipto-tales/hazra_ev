<?php

require_once __DIR__ . '/../support/V1Controller.php';

/**
 * The write path, and the highest-volume surface in the system.
 *
 * Stops and visits are derived server-side from the fix chain; the client never
 * posts them, because posting them would let two devices disagree about what a
 * stop is. Sessions carry a clientId because they are opened offline — a
 * repeated open with the same clientId returns the existing session, which is
 * what makes "Start Day" safe to retry on a dead network.
 */
final class TrackingController extends V1Controller
{
    /** POST /tracking/watch — §3.11. A list, deliberately: one map, one call. */
    private const WATCH_MAX_IDS = 200;
    private const WATCH_TTL_DEFAULT = 120;
    private const WATCH_TTL_MIN = 30;
    private const WATCH_TTL_MAX = 600;

    /**
     * The health values that earn a row on the employee's timeline, and the
     * plain-language reason each one gets, keyed by the stored (snake_case)
     * value.
     *
     * These are the states where the day has no record at all while they last:
     * the device either cannot produce a fix or cannot deliver one. Both read
     * as "Offline" on the timeline, because that is what they are from the
     * record's point of view.
     *
     * `poor_accuracy` is deliberately absent. It is still accepted and still
     * stored on `device_health`, but it is a quality note about fixes that DID
     * arrive, not an outage — see `health()`.
     */
    private const OFFLINE_HEALTH = [
        'service_disabled'          => 'Device location was switched off',
        'permission_denied'         => 'Location permission was denied',
        'permission_denied_forever' => 'Location permission is blocked in system settings',
        'background_denied'         => 'Background location is not allowed',
        'no_internet'               => 'No internet connection, so fixes are queued on the device',
    ];


    /** POST /tracking/sessions — startTime comes from the first fix, not the tap. */
    public function openSession(): never
    {
        $this->requireEmployee();

        $clientId = (string) ($this->input('clientId') ?? '');

        if ($clientId === '') {
            Envelope::invalid('clientId is required so an offline retry is safe', 'clientId');
        }

        $existing = db_fetch_one(
            "SELECT *, " . Engine::MOCKED_FIX_COUNT_SQL . " FROM work_sessions WHERE employee_id = ? AND client_id = ?",
            [Ctx::id(), $clientId],
        );

        if ($existing) {
            Envelope::ok(Present::session($existing));
        }

        // Checked after the clientId replay, not before: a retry of a session
        // opened while the day was still open must keep succeeding. Only a
        // genuinely new session is refused.
        if (Engine::dayLock(Ctx::id(), Ctx::today())['state'] !== 'open') {
            Envelope::conflict('DAY_CLOSED', 'Today is closed. An admin has to reopen it before you can work it.');
        }

        // Mirrors the DAY_CLOSED guard above: checked only for a genuinely new
        // session, after the clientId replay, so an offline retry of a session
        // legitimately opened earlier still succeeds. A holiday or weekend is not
        // a day anyone can start work on.
        if (Engine::isNonWorkingDay(Ctx::orgId(), Ctx::today())) {
            Envelope::conflict('NON_WORKING_DAY', 'Today is a holiday. You can’t start work.');
        }

        $fix = $this->input('fix');

        if (!is_array($fix) || !isset($fix['latitude'], $fix['longitude'])) {
            Envelope::invalid('fix with latitude and longitude is required — a session starts at a GPS fix', 'fix');
        }

        $startedAt = Wire::ts((string) ($this->input('startedAt') ?? $fix['recordedAt'] ?? '')) ?? Wire::now();
        $workDate = Ctx::today();

        $seq = 1 + (int) (db_fetch_one(
            "SELECT COALESCE(MAX(seq), 0) AS s FROM work_sessions WHERE employee_id = ? AND work_date = ?",
            [Ctx::id(), $workDate],
        )['s'] ?? 0);

        $id = Uuid::v4();

        db_execute(
            // distance_algo_version is stamped here, at creation, and never
            // updated afterwards: it is what stops a later engine change from
            // restating this session's distance. The column defaults to 1 so
            // every session that predates migration 036 stays on the old rule.
            "INSERT INTO work_sessions
                (id, employee_id, client_id, work_date, seq, started_at, start_lat, start_lng,
                 distance_algo_version)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $id, Ctx::id(), $clientId, $workDate, $seq, $startedAt,
                (float) $fix['latitude'], (float) $fix['longitude'],
                Engine::DISTANCE_ALGO_VERSION,
            ],
        );

        $session = db_fetch_one("SELECT * FROM work_sessions WHERE id = ?", [$id]);

        // The opening fix is a fix like any other and belongs in the chain.
        Engine::ingest($session, [$fix + ['recordedAt' => $startedAt]]);

        Envelope::created(Present::session(db_fetch_one(
            "SELECT *, " . Engine::MOCKED_FIX_COUNT_SQL . " FROM work_sessions WHERE id = ?",
            [$id],
        )));
    }

    /** PATCH /tracking/sessions/{id} — reason pause|end; both close the session. */
    public function closeSession(): never
    {
        $this->requireEmployee();

        $session = db_fetch_one(
            "SELECT * FROM work_sessions WHERE id = ? AND employee_id = ?",
            [(string) $this->param('id'), Ctx::id()],
        );

        if (!$session) {
            Envelope::notFound('SESSION_NOT_FOUND', 'No such session for this employee');
        }

        $reason = (string) ($this->input('reason') ?? 'end');

        if (!in_array($reason, ['pause', 'end'], true)) {
            Envelope::invalid('reason must be pause or end', 'reason');
        }

        // The final odometer for the session rides on the close, stored before
        // any ingest or recompute below so every one of them reads it (v3,
        // migration 037).
        $this->applyClientOdometer($session);

        $fix = $this->input('fix');

        if (is_array($fix) && isset($fix['latitude'], $fix['longitude'])) {
            Engine::ingest($session, [$fix]);
        }

        if ($session['ended_at'] === null) {
            $endedAt = Wire::ts((string) ($this->input('endedAt') ?? '')) ?? Wire::now();

            db_execute("UPDATE work_sessions SET ended_at = ? WHERE id = ?", [$endedAt, $session['id']]);

            // An open stop cannot outlive its session.
            db_execute(
                "UPDATE stop_records SET departure = ? WHERE session_id = ? AND departure IS NULL",
                [$endedAt, $session['id']],
            );
            db_execute(
                "UPDATE company_visits SET departure = ?, status = 'completed'
                  WHERE session_id = ? AND departure IS NULL",
                [$endedAt, $session['id']],
            );
        }

        Engine::recompute(Ctx::id(), $session['work_date']);

        Envelope::ok(Present::session(db_fetch_one(
            "SELECT *, " . Engine::MOCKED_FIX_COUNT_SQL . " FROM work_sessions WHERE id = ?",
            [$session['id']],
        )));
    }

    /**
     * The only batched endpoint. Accepts up to config.syncBatchSize fixes.
     *
     * `fixes` may be objects, or the flat
     * [lat, lng, t, acc, spd, clientId, heading, isMocked] tuples — the tuple
     * form carries the device id in the sixth slot, because the
     * accepted/rejected response has to name them. Slots 6 and 7 are optional.
     */
    public function locations(): never
    {
        $this->requireEmployee();

        $sessionId = (string) ($this->input('sessionId') ?? '');

        $session = db_fetch_one(
            "SELECT * FROM work_sessions WHERE id = ? AND employee_id = ?",
            [$sessionId, Ctx::id()],
        );

        if (!$session) {
            Envelope::notFound('SESSION_NOT_FOUND', 'No such session for this employee');
        }

        $fixes = $this->input('fixes', []);

        if (!is_array($fixes) || !$fixes) {
            Envelope::invalid('fixes must be a non-empty array', 'fixes');
        }

        $batchSize = (int) Ctx::config()['sync_batch_size'];

        if (count($fixes) > $batchSize) {
            Envelope::invalid("At most {$batchSize} fixes per request — see config.syncBatchSize", 'fixes');
        }

        // The phone's odometer rides on the batch (v3, migration 037). Stored
        // before ingest so the recompute ingest triggers reads the new value;
        // ingest only recomputes when a fix is accepted, so a batch that moved
        // the odometer but landed no new fix recomputes explicitly below.
        $odometerChanged = $this->applyClientOdometer($session);

        $result = Engine::ingest($session, array_map([$this, 'normaliseFix'], $fixes));

        if ($odometerChanged && !$result['accepted']) {
            Engine::recompute($session['employee_id'], $session['work_date']);
        }

        // `data` stays byte-identical — {accepted, rejected}, the two lists the
        // device walks to clear its queue. `liveUntil` is a statement about the
        // DEVICE, not about this batch, so it rides in `meta` beside sessionId,
        // which is a statement exactly like it (§3.11). Absent and null mean
        // the same thing: nobody is watching.
        Envelope::ok($result, [
            'sessionId' => $session['id'],
            'liveUntil' => $this->liveUntil(Ctx::id()),
        ]);
    }

    /**
     * POST /tracking/watch — admin only. Makes watched devices drain faster.
     *
     * `employeeIds` is a list because opening a map of eight people is one call,
     * not eight. Unknown ids come back in `rejected` rather than failing the
     * call: one stale id must not stop a map of eight from going live. There is
     * no unwatch — closing the map stops re-posting and the TTL lapses, because
     * an explicit unwatch would have to be delivered to the device, which is
     * precisely the capability this design does not have.
     *
     * A watch changes how often a device talks and nothing else: not what is
     * stored, not what is derived, not what any endpoint returns about a fix.
     */
    public function watch(): never
    {
        $this->requireAdmin();

        $ids = $this->input('employeeIds');

        if (!is_array($ids) || !array_is_list($ids) || !$ids) {
            Envelope::invalid('employeeIds must be a non-empty list of employee ids', 'employeeIds');
        }

        if (count($ids) > self::WATCH_MAX_IDS) {
            Envelope::invalid(
                'At most ' . self::WATCH_MAX_IDS . ' employeeIds per request — the roster cap',
                'employeeIds',
            );
        }

        $ttl = $this->watchTtl();
        $now = Wire::now();

        // Absolute ISO-8601 UTC, never a duration: the device compares it to its
        // own clock minutes after it was issued, and a relative value would be
        // wrong by exactly the latency this mechanism exists to fix.
        $until = gmdate(Wire::TS, time() + $ttl);

        $wanted = [];
        $rejected = [];

        foreach ($ids as $raw) {
            $id = is_string($raw) || is_int($raw) ? (string) $raw : '';

            if ($id === '') {
                $rejected[] = ['employeeId' => '', 'reason' => 'NOT_FOUND'];
                continue;
            }

            $wanted[$id] = true;         // keys dedupe a repeated id
        }

        $users = [];
        $existing = [];

        if ($wanted) {
            [$userClause, $userParams] = $this->inClause('id', array_keys($wanted));

            foreach (db_fetch_all(
                "SELECT id, org_id, role, active, account_status FROM users WHERE {$userClause}",
                $userParams,
            ) as $row) {
                $users[$row['id']] = $row;
            }

            [$watchClause, $watchParams] = $this->inClause('employee_id', array_keys($wanted));

            foreach (db_fetch_all(
                "SELECT employee_id, watching_until FROM tracking_watches WHERE {$watchClause}",
                $watchParams,
            ) as $row) {
                $existing[$row['employee_id']] = (string) $row['watching_until'];
            }
        }

        $watching = [];

        foreach (array_keys($wanted) as $id) {
            $user = $users[$id] ?? null;
            $reason = match (true) {
                $user === null                        => 'NOT_FOUND',
                $user['org_id'] !== Ctx::orgId()      => 'NOT_IN_ORG',
                $user['role'] !== 'employee'          => 'NOT_FOUND',   // an admin is not a device
                !(int) $user['active']                => 'INACTIVE',
                ($user['account_status'] ?? 'active') !== 'active' => 'INACTIVE',
                default                               => null,
            };

            if ($reason !== null) {
                $rejected[] = ['employeeId' => $id, 'reason' => $reason];
                continue;
            }

            $previous = $existing[$id] ?? null;

            // One row per EMPLOYEE, not per admin (03 §4a), so two admins
            // watching the same person share one deadline. It moves forward
            // only: whoever is still watching keeps the device live and neither
            // admin can cut the other off. The CASE is in SQL so two concurrent
            // watch calls cannot lose one another's deadline.
            db_execute(
                "INSERT INTO tracking_watches (employee_id, watching_until, updated_at, updated_by)
                 VALUES (?, ?, ?, ?)
                 ON CONFLICT (employee_id) DO UPDATE SET
                    watching_until = CASE
                        WHEN excluded.watching_until > tracking_watches.watching_until
                        THEN excluded.watching_until ELSE tracking_watches.watching_until END,
                    updated_at = excluded.updated_at,
                    updated_by = excluded.updated_by",
                [$id, $until, $now, Ctx::id()],
            );

            // What the device will actually see — the forward-only deadline, not
            // necessarily this call's. `extended` says this call moved an
            // already-active watch later.
            $effective = $previous !== null && strcmp($previous, $until) > 0 ? $previous : $until;
            $extended = $previous !== null
                && strcmp($previous, $now) > 0
                && strcmp($until, $previous) > 0;

            $watching[] = [
                'employeeId'    => $id,
                'watchingUntil' => Wire::ts($effective),
                'extended'      => $extended,
            ];
        }

        Envelope::ok(
            [
                'ttlSeconds'   => $ttl,
                'watchedUntil' => Wire::ts($until),
                'watching'     => $watching,
                'rejected'     => $rejected,
            ],
            ['requestedCount' => count($ids), 'watchingCount' => count($watching)],
        );
    }

    /**
     * What turns a TeamMember red on the dashboard while the employee's GPS is
     * off. Cheap, fire-and-forget, no response body.
     *
     * `poor_accuracy` stays in the accepted set — older apps in the field send
     * it and a 422 on a fire-and-forget ping would be a pointless error in
     * their logs — and it is still stored. It simply never becomes a timeline
     * row, and it was never one of the BLIND_HEALTH values that colour the
     * dashboard, so it now has no visible effect anywhere.
     */
    public function health(): never
    {
        $this->requireEmployee();

        $health = Wire::unenum((string) ($this->input('locationHealth') ?? 'ok')) ?? 'ok';

        $allowed = ['ok', 'service_disabled', 'permission_denied', 'permission_denied_forever',
                    'background_denied', 'poor_accuracy', 'no_internet'];

        if (!in_array($health, $allowed, true)) {
            Envelope::invalid('Unknown locationHealth value', 'locationHealth');
        }

        $previous = db_fetch_one("SELECT location_health FROM device_health WHERE employee_id = ?", [Ctx::id()]);

        db_execute(
            "INSERT INTO device_health (employee_id, location_health, permission, is_online, reported_at)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (employee_id) DO UPDATE SET
                location_health = excluded.location_health,
                permission = excluded.permission,
                is_online = excluded.is_online,
                reported_at = excluded.reported_at",
            [
                Ctx::id(), $health,
                Wire::text($this->input('permission')),
                Wire::bool($this->input('isOnline', true)) ? 1 : 0,
                Wire::now(),
            ],
        );

        // Going dark is a timeline event, not just a status flag. Weak GPS is
        // not one: an approximate fix is still a recorded position, and a red
        // row the employee can do nothing about only makes an honest day look
        // like a suspect one. A weak fix is marked on the fix itself
        // (`low_accuracy`), which is where the admin's route map reads it.
        //
        // Two rows, and only on a transition — which is what makes this cheap,
        // since the ping only arrives when the device's answer changed:
        //
        //   into an outage   -> "Offline" (alert)
        //   out of an outage -> "Back online" (not an alert), closing the gap
        //
        // Without the second row an outage has a start and no end, and nobody
        // reading the day can tell a two-minute gap from a two-hour one.
        $was = $previous['location_health'] ?? 'ok';

        if (isset(self::OFFLINE_HEALTH[$health])) {
            if ($was !== $health) {
                Engine::logAlert(Ctx::id(), Ctx::today(), 'Offline', self::OFFLINE_HEALTH[$health]);
            }
        } elseif (isset(self::OFFLINE_HEALTH[$was])) {
            // Any non-outage value ends the outage, `poor_accuracy` included:
            // a device reporting weak GPS is a device that is reporting.
            Engine::logRecovery(Ctx::id(), Ctx::today(), 'Back online', $this->outageLength());
        }

        Envelope::noContent();
    }

    // ------------------------------------------------------------- internals

    /**
     * How long the outage that just ended lasted, in words.
     *
     * Measured from the newest `Offline` row of the day rather than from
     * `device_health.reported_at`, because that column was overwritten by this
     * very request. Matched on the title too: the sweeper's
     * "Day closed automatically" is an alert of the same type and would
     * otherwise be read as the start of the gap.
     *
     * A missing row is not an error — the outage may have begun before this
     * deploy, or on a day already rolled over — so it falls back to saying
     * only that tracking resumed.
     */
    private function outageLength(): string
    {
        $since = db_fetch_one(
            "SELECT occurred_at FROM activity_events
              WHERE employee_id = ? AND work_date = ? AND type = 'tracking_issue'
                AND is_alert = 1 AND title = 'Offline'
              ORDER BY occurred_at DESC LIMIT 1",
            [Ctx::id(), Ctx::today()],
        );

        if (!$since) {
            return 'Location and uploads are working again';
        }

        // Wire::seconds floors at 0, so a clock skew cannot produce a
        // negative gap here.
        $seconds = Wire::seconds($since['occurred_at'], Wire::now());

        if ($seconds < 60) {
            return 'Tracking was down for less than a minute';
        }

        $minutes = intdiv($seconds, 60);

        if ($minutes < 60) {
            return 'Tracking was down for ' . $minutes . ' minute' . ($minutes === 1 ? '' : 's');
        }

        $hours = intdiv($minutes, 60);
        $rest  = $minutes % 60;

        return 'Tracking was down for ' . $hours . ' hour' . ($hours === 1 ? '' : 's')
            . ($rest > 0 ? ' ' . $rest . ' min' : '');
    }

    private function requireEmployee(): void
    {
        if (Ctx::isAdmin()) {
            Envelope::forbidden('Tracking is written by employee devices');
        }
    }

    /**
     * ttlSeconds defaults to 120 and CLAMPS to 30..600 — an admin's map must
     * never fail to open over a slider value. Only a malformed (non-integer)
     * ttlSeconds is a 422; an out-of-range integer is silently clamped and the
     * response's ttlSeconds tells the caller what it actually got (§3.11).
     */
    private function watchTtl(): int
    {
        $raw = $this->input('ttlSeconds');

        if ($raw === null || $raw === '') {
            return self::WATCH_TTL_DEFAULT;
        }

        // A fractional value is not an integer number of seconds; 120.0 is.
        if (!is_numeric($raw) || (float) $raw !== (float) (int) (float) $raw) {
            Envelope::invalid('ttlSeconds must be an integer number of seconds', 'ttlSeconds');
        }

        return max(self::WATCH_TTL_MIN, min(self::WATCH_TTL_MAX, (int) (float) $raw));
    }

    /**
     * The live-watch deadline for this device, or null when nobody is watching.
     *
     * Exactly one primary-key lookup per batch — this is the ingest hot path
     * (03 §4a). A watch is an optimisation, never a reason to fail an upload,
     * so a missing table on a half-applied deploy reads as "not watched"
     * instead of turning every POST /tracking/locations into a 500.
     */
    private function liveUntil(string $employeeId): ?string
    {
        try {
            $row = db_fetch_one(
                "SELECT watching_until FROM tracking_watches WHERE employee_id = ?",
                [$employeeId],
            );
        } catch (PDOException) {
            return null;
        }

        if (!$row) {
            return null;
        }

        return strcmp((string) $row['watching_until'], Wire::now()) > 0
            ? Wire::ts($row['watching_until'])
            : null;
    }

    /**
     * Fold a reported `measuredDistanceKm` into the session's stored odometer.
     *
     * The client reports the ABSOLUTE kilometres it has measured for THIS
     * session (its baseline for a resumed session plus what it has measured
     * since). The stored value only ever moves up — `max(stored, reported)` —
     * which is what makes a replayed or out-of-order batch harmless and a device
     * handoff safe: the resuming phone's baseline is the server's current value,
     * so it reports at least as much and the first phone's distance is never
     * lost. Only v3 sessions (migration 037) carry an odometer; older sessions
     * ignore the field, and an absent or non-numeric value never fails the batch
     * — the fixes in it must still land.
     *
     * @return bool whether the stored odometer actually changed (a recompute is
     *              only worth running when it did)
     */
    private function applyClientOdometer(array $session): bool
    {
        if ((int) ($session['distance_algo_version'] ?? 1) < 3) {
            return false;
        }

        $reported = $this->input('measuredDistanceKm');

        if (!is_numeric($reported) || (float) $reported < 0) {
            return false;
        }

        $current = (float) ($session['client_distance_km'] ?? 0);
        $next    = max($current, (float) $reported);

        // A stale report that cannot raise an already-set value is a no-op; a
        // first report of 0 km (client not null yet) still writes, so the column
        // leaves NULL and the Engine stops falling back to the derived figure.
        if ($next <= $current && $session['client_distance_km'] !== null) {
            return false;
        }

        db_execute(
            "UPDATE work_sessions SET client_distance_km = ? WHERE id = ?",
            [round($next, 4), $session['id']],
        );

        return true;
    }

    private function normaliseFix(mixed $fix): array
    {
        if (!is_array($fix)) {
            return [];
        }

        // Object form.
        if (isset($fix['latitude']) || isset($fix['lat'])) {
            return [
                'id'         => $fix['id'] ?? $fix['clientId'] ?? '',
                'latitude'   => $fix['latitude'] ?? $fix['lat'],
                'longitude'  => $fix['longitude'] ?? $fix['lng'],
                'accuracy'   => $fix['accuracy'] ?? 0,
                'speedKmh'   => $fix['speedKmh'] ?? 0,
                // Optional and nullable. Engine::ingest normalises -1/NaN/out
                // of range to NULL — never to 0, which is due north.
                'headingDeg' => $fix['headingDeg'] ?? $fix['heading'] ?? null,
                'recordedAt' => $fix['recordedAt'] ?? null,
                // Optional, absent/null = false (migration 039). Parsed by
                // Engine::ingest, which also reads it off the raw open/close fix.
                'isMocked'   => $fix['isMocked'] ?? null,
            ];
        }

        // Tuple form: [lat, lng, t, acc, spd, clientId, heading, isMocked].
        //            0    1   2   3    4      5           6        7
        //                                     6 is new in v9, 7 in algo v4 (039)
        //
        // Slots 6 and 7 are widenings this parser tolerates by construction:
        // the count >= 3 gate and the ?? defaults mean a SIX- or SEVEN-slot
        // tuple from an older client is still a complete, valid fix meaning
        // exactly what it meant before — an absent or null slot 7 is a real
        // (not mocked) fix. No version negotiation, neither slot is required.
        if (array_is_list($fix) && count($fix) >= 3) {
            return [
                'id'         => (string) ($fix[5] ?? ''),
                'latitude'   => $fix[0],
                'longitude'  => $fix[1],
                'accuracy'   => $fix[3] ?? 0,
                'speedKmh'   => $fix[4] ?? 0,
                'headingDeg' => $fix[6] ?? $fix['headingDeg'] ?? null,
                'recordedAt' => is_numeric($fix[2]) ? gmdate(Wire::TS, (int) $fix[2]) : $fix[2],
                'isMocked'   => $fix[7] ?? null,
            ];
        }

        return [];
    }
}
