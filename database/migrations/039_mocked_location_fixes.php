<?php

/**
 * Mock-location flag per fix, and algo v4's headline rule.
 *
 * `location_fixes.is_mocked` records what the device's OS said about each fix:
 * Android's `isMock` / `isFromMockProvider`, iOS's simulated-location flag. It
 * rides on the wire as tuple slot 7 of `POST /tracking/locations`
 * (`[lat, lng, t, acc, spd, clientId, heading, isMocked]`) and as an optional
 * `isMocked` key on the object form (session open/close `fix`). Absent or null
 * means false, which is what lets a 6- or 7-slot tuple from an older app keep
 * meaning exactly what it meant before.
 *
 * **Stored, never rejected.** A mocked fix is evidence that someone was
 * spoofing, and dropping it would destroy the evidence. It is kept, counted
 * (`mockedFixCount` on the session object, 02 §3.12 "Algo v4"), never
 * rejected by the JUMP gate, and excluded from every derivation in EVERY algo
 * version: verified distance, gap classification and stop/visit clustering.
 * See `Engine::chainDistance` and `Engine::deriveStops`. That restates nothing
 * historical: every pre-039 row is 0.
 *
 * **Why NOT NULL DEFAULT 0, not nullable.** Unlike `heading_deg` (031), there
 * is no "unknown" worth distinguishing: an old client could not report a mock
 * provider, and the server has always treated its fixes as real. 0 is the
 * truthful reading of every existing row, so `addColumn` stamping 0 is a
 * backfill that restates nothing — and no existing algo branch reads the
 * column, so no historical distance can move.
 *
 * Algo v4 (`Engine::DISTANCE_ALGO_VERSION = 4`) needs no column of its own:
 * `work_sessions.distance_algo_version` already exists (036) and new sessions
 * are stamped with the constant at open. v4 changes only the headline, to
 * `max(client_distance_km, verified)` — see `Engine::sessionHeadlineKm`.
 *
 * Dialect: `{bool}` is TINYINT(1) on MySQL/MariaDB and INTEGER on SQLite; both
 * accept an ADD COLUMN with a NOT NULL constant default without a rebuild.
 */
class MockedLocationFixes extends Migration
{
    public function up()
    {
        $this->addColumn('location_fixes', 'is_mocked', '{bool} NOT NULL DEFAULT 0');
    }

    public function down()
    {
        // Left in place: dropping a column rewrites the table on both drivers
        // and location_fixes is the largest table in the system. The same call
        // 038, 037, 036, 031 and 010 make.
    }
}
