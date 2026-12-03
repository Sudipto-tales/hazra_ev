# Road matching (admin route map)

`api/support/MapMatch.php` snaps a finished day's GPS trace onto streets so the
admin route map draws roads instead of straight chords between fixes.

## Status: disabled by default — raw trace is the product decision

- **Off unless explicitly enabled.** `MATCH_ENABLED` defaults to `false`; unset,
  blank or any non-truthy value means disabled. Only `true` / `1` / `yes` / `on`
  turns it on.
- **Current product decision: draw the raw GPS route.** No environment should
  set `MATCH_ENABLED=true` today. The code below is kept, unused, so matching
  can be switched on later by config alone.
- **While disabled:**
  - no matcher is called from any path (no network);
  - `GET /routes` returns `matched: null` and `meta.snap: false`. The response
    shape is the same as when matching is on;
  - `route_geometry` rows cached by an earlier matched run are **not served**.
    They are left in place, not deleted. They are checked again against point
    count, engine and profile if matching is ever switched back on;
  - `php vayu match` exits 0 with "Road matching disabled", so a leftover cron
    entry neither fails nor touches the database. `--check` prints the config
    and does not probe.
- **Licensing caveat (Mapbox).** Mapbox's Map Matching terms say results "must
  be displayed on a Mapbox map using one of the Mapbox libraries or SDKs". Our
  maps are Google Maps (web) and `flutter_map` (app), so `MATCH_ENGINE=mapbox`
  is **not usable** unless the maps move to Mapbox or Mapbox confirms otherwise
  in writing. Self-hosted Valhalla or OSRM have no such restriction (OSM data,
  ODbL attribution).

### Opting in later

1. Choose an engine you are allowed to use (see the table below). In practice
   this means self-hosted Valhalla (`motor_scooter`) on a VPS.
2. Add `MATCH_ENABLED=true` plus that engine's `MATCH_*` lines to the
   environment. For production that is the `PROD_ENV_FILE` GitHub secret,
   because `.env.example` does not reach production.
3. Deploy, then run `php vayu match --check` (prints the config and probes the
   matcher) and `php vayu match --days=7` once to fill the cache.
4. Add the cron job below.

**Display only.** Measured and paid distance is haversine over the raw fixes
(`Engine::chainDistance`). Matched geometry and `matched.distanceKm` never feed
it. `GET /routes` sends `matched` beside the raw `points`, never instead of them.

## Engines

| `MATCH_ENGINE` | Where it runs | Notes |
| --- | --- | --- |
| `mapbox` | Hosted, `api.mapbox.com/matching/v5` | **Not usable with our Google Maps / flutter_map displays (licence, see above).** Token in `MATCH_ACCESS_TOKEN`. 100 coordinates and 50 m radius per request (clamped here). Rate limit 300 req/min. No two-wheeler profile, so it uses `mapbox/driving`. |
| `valhalla` | Self-hosted (needs a VPS + Docker) | `motor_scooter` costing, 500-point chunks, per-fix matched/unmatched gate. |
| `osrm` | Self-hosted, or the public demo for testing | Demo has no SLA and caps at 10 coordinates. |

All engines fail the same way: on any error the day keeps its raw trace.

> **Mapbox terms:** see the licensing caveat above. Kept in code only in case
> the maps ever move to Mapbox.

## Caching: each day is matched at most once

Matches are stored per employee-day in `route_geometry`, keyed on the day's
point count, the engine and the profile. A row is served until one of those
changes.

- **Team map** (`GET /routes?subject=team`) reads the cache only
  (`$allowBuild = false`) and never calls the matcher.
- **Single-employee map** matches a miss inline once, then serves the cache.
- **Today** is never matched, because its trace is still being written.
- **`php vayu match`** fills the cache. It is meant to run from cron.

A day that failed for a transient reason (network, HTTP 429, 5xx) is not
cached, so the next run retries it. A 429 is never retried inside a request.

## `php vayu match`

```
php vayu match --check                    effective config + one probe request
php vayu match                            last 7 days, every uncached day
php vayu match --days=3 --limit=60 --max-seconds=240
php vayu match --date=2026-12-01 --employee=<id> --force
```

- **Idempotent.** Days with a fresh cache row are filtered out in SQL, so a
  re-run costs nothing and `--limit` counts only days that need a request.
- **Bounded.** `--limit` caps the batch. `--max-seconds` stops starting new days
  once the budget is spent; a day already in flight finishes, which takes at
  most chunks × `MATCH_TIMEOUT_SECONDS`. A 429 ends the run. A lock file makes an
  overlapping run exit at once.
- **Diagnostics.** Each failed day prints its reason. Tokens are redacted.

## Hostinger cron (hPanel → Advanced → Cron Jobs → Custom)

Only once matching is opted into. While disabled the command is a no-op that
exits 0.

Find the PHP CLI path once over SSH with `which php`. On Hostinger it is usually
`/usr/bin/php`; some plans use a versioned binary such as
`/opt/alt/php83/usr/bin/php`. Your home directory is `/home/u<number>`; run
`echo $HOME` to see it.

Run once a night, after the working day has closed:

```
cd /home/u123456789/domains/hazraelectricalbike.com/public_html && /usr/bin/php vayu match --days=3 --limit=60 --max-seconds=240 >> /home/u123456789/vayu-match.log 2>&1
```

- `--days=3` catches late offline batches and limits how often a day the gates
  reject gets retried.
- `--limit=60 --max-seconds=240` keeps one run inside shared-hosting execution
  limits. Raise `--limit` if the log shows "stopped early" every night.
- Trim the log now and then, or drop the `>>` redirect once it is stable.

## Mapbox setup (only if the licensing caveat is resolved)

1. Create a Mapbox account and a **dedicated** access token. Map Matching needs
   only the default public scopes. Give it no other scopes and no URL
   restriction: requests come from the server, with no browser `Referer`.
2. Add these lines to the `PROD_ENV_FILE` GitHub secret. `.env.example` does not
   reach production. Use no inline comments.
   ```
   MATCH_ENABLED=true
   MATCH_ENGINE=mapbox
   MATCH_PROFILE=mapbox/driving
   MATCH_ACCESS_TOKEN=<token>
   MATCH_MAX_COORDINATES=100
   MATCH_TIMEOUT_SECONDS=12
   ```
3. Deploy (`deploy-server.yml`). Over SSH, run `php vayu match --check`, then
   `php vayu match --days=7` once to warm the cache.
4. Add the cron job above.

## Request volume

One request per 100 thinned fixes, with chunks overlapping by one fix:
`ceil((n − 1) / 99)` per work session. Parked runs are collapsed and fixes
closer than 8 m are dropped before counting. A rider moving about four hours
at 15 s per fix comes to roughly 10 requests a day.

## Tests

`php tests/map-match.php` covers settings fallbacks, Valhalla request and
response, Mapbox URL, clamps and token redaction, polyline6 decoding from
recorded fixtures (`tests/fixtures/mapmatch/`), 429 → null, the caching
rules, and default-off behaviour: unset or blank is disabled, no request is made, a cached
row is not served, `GET /routes` keeps its shape, and `php vayu match` exits 0.
It uses no network.
