# API plan

Target: **one endpoint per data shape**, not one per screen. Where two callers want the
same shape at a different scope, the scope is a parameter — never a second route. Where a
caller wants the same shape with an extra join, the join is an `include`, not a second
route.

Base: `/api/v1`. JSON, UTC ISO-8601 timestamps, durations as **integer seconds**,
distances as **kilometres (double)**, money never typed as a number (see §7.4 of the data
doc — `dealValue` / `paymentReceived` are free text as the seller typed them).

---

## 1. Conventions

### 1.1 Envelope

```jsonc
{
  "data": {},                  // or []
  "meta": { "total": 128, "nextCursor": "eyJ...", "serverTime": "..." },
  "error": null
}
```

Errors: `{"data": null, "error": {"code": "REPORT_NOT_FOUND", "message": "...", "field": null}}`
with a matching HTTP status. `code` is stable and machine-readable; `message` is never
parsed by the client.

### 1.2 The three parameters that collapse the route table

| Param | Values | Meaning |
| --- | --- | --- |
| `subject` | `me` · `<employeeId>` · `team` | Whose data. `me` resolves from the token, so the employee app never sends an id. `team` is admin-only |
| `include` | comma list, per-endpoint | Opt-in joins and sub-collections. Default is the smallest useful payload |
| `range` / `from` / `to` / `date` / `month` | | Time scope. `range` accepts `thisWeek thisMonth lastMonth custom`; `custom` requires `from`+`to` |

`subject` is authorised, not trusted: an employee token may only ever resolve `me`.
Passing `subject=team` with an employee token is `403`, not an empty list.

### 1.3 Pagination

Cursor-based on every unbounded collection (`reports`, `notifications`, `locations`,
`employees`). `?limit=` (default 50, max 200) + `?cursor=`. `limit=0` returns
`meta.total` with an empty `data` — that is how badge counts are fetched.

### 1.4 Caching and delta sync

- `ETag` + `If-None-Match` on every GET. `304` on the catalogue, config, companies and
  closed historical days is where most of the traffic saving lives.
- Historical days are immutable once `endTime` is set → `Cache-Control: private, max-age=86400`.
- Today's day view and the dashboard are `no-store`.
- `?updatedSince=` on `products`, `companies`, `notifications` for incremental pulls.

### 1.5 Idempotency

Every POST that can be retried from an offline queue takes an `Idempotency-Key` header
carrying the device-generated `clientId`. The server returns the **original** result for a
repeated key. Applies to: report submit, session open/close, location batch.

### 1.6 Realtime

The admin dashboard and roster are the only true live surfaces. Serve them over
`GET /api/v1/stream` (SSE) with event types `member.status`, `member.fix`, `report.filed`,
`alert.longStop`. Polling `GET /employees?include=liveStatus` stays the fallback and the
cold-start path — the SSE payloads are the same objects, so there is no second model.

**`/stream` has no client at all — stated 2026-11-04.** `StreamController` is built and
routed, but nothing consumes it. The live map is **Flutter-admin only**: there is no PHP/web
map page and none planned (`04-ADMIN-PANEL-SPEC.md` stands as written and the PHP admin
panel keeps **no** tracking surface). The Flutter admin instead polls
`GET /employees?include=liveStatus,summary` every **15 s** — shipped 2026-11-04,
`mobile_app/lib/widgets/auto_refresh.dart` (`autoRefreshInterval = Duration(seconds: 15)`)
driving `HttpAdminRepository.overview()`. No Dart SSE client was written and none is queued.

So treat `/stream` as **uninvested-in**. Keep its payloads field-for-field consistent with
the polling shapes below — that is free, because `member.status` is already emitted straight
out of `Engine::liveStatus()` — but spend no effort on it, and never let a capability exist
only there. Anything an admin must see has to arrive through
`GET /employees?include=liveStatus` or it does not arrive. The open single-threaded-SAPI
blocker on `/stream` consequently stays open and unprioritised: with no client, it blocks
nothing.

### 1.7 Authorisation matrix

| Role | Reads | Writes |
| --- | --- | --- |
| Employee | `subject=me` only; catalogue where `active=true`; companies; config (read-only) | own sessions, own fixes, own reports, own preferences |
| Admin | any `subject`; full catalogue incl. delisted | employees, products, report reviews, config |

---

## 2. Bootstrap — kill four cold-start round trips

```
GET /api/v1/bootstrap
```

```jsonc
{
  "principal": { "type": "employee", "...": "Employee or AdminUser" },
  "config":       { "...": "TrackingConfig", "version": 9 },   // §3.12 — 7 → 9, v8 folded in
  "preferences":  { "...": "device preferences" },
  "counters":     { "unreadNotifications": 3, "pendingReviews": 11 },
  "serverTime":   "2026-08-18T09:12:44Z"
}
```

Replaces `profile()` + `config()` + notification badge + `pendingReviewCount()` at launch.
Both shells call it; `principal.type` decides which one boots.

---

## 3. Endpoints

### 3.1 Auth

| Method | Path | Notes |
| --- | --- | --- |
| `POST` | `/auth/login` | `{email, password, device:{id, platform, appVersion, pushToken}}` → `{accessToken, refreshToken, expiresIn, principal}` |
| `POST` | `/auth/refresh` | |
| `POST` | `/auth/logout` | Revokes the device's push token too |
| `PUT` | `/me/device` | Re-register a rotated push token |

One login route for both shells. The role comes back in `principal.type`; the client does
not pick it. (Today's role-select screen is a UI affordance only.)

**Passwords** (built 2026-08-27):

| Method | Path | Notes |
| --- | --- | --- |
| `POST` | `/me/password` | `{currentPassword, newPassword, refreshToken?}`. **403** (not 401) on wrong current password — a 401 would trigger the client's refresh-and-replay. The caller's own `refreshToken` is spared; every other device is signed out |
| `POST` | `/employees/{id}/password` | admin reset. Optional `password`, else generated; revokes all refresh tokens for that account |

`POST /employees` takes `password` optionally; omitted → the server generates one and
returns `temporaryPassword` on that response only. `principal.mustChangePassword` (on `/me`
and the login payload) is true exactly while the account is on a generated password —
advisory, nothing gates on it. There is **no email forgot-password flow**; admin reset is
the only recovery path.

### 3.2 Principal and preferences

| Method | Path | Returns |
| --- | --- | --- |
| `GET` | `/me` | `Employee` or `AdminUser`, discriminated by `type` |
| `PATCH` | `/me` | Self-editable fields only (avatar, phone) |
| `GET` | `/me/preferences` | §11 of the data doc |
| `PATCH` | `/me/preferences` | Partial |

**Three preference fields became server-fixed and read-only on 2026-11-05 (built, in the
working tree, not deployed).** `highAccuracyMode`, `syncOnMobileData` and `batterySaver`
were employee-settable tracking flags. **The response shape is unchanged** — all nine
preference fields are still on the wire — but `Present::preferences()` now returns them as
literal `true, true, false` (`Present.php:95-97`) rather than reading the stored columns,
and they are gone from `MeController::updatePreferences()`'s writable column map, so a
`PATCH` carrying them is **ignored, not rejected**. Ignored rather than 422'd on purpose: an
old build sending them is not making an error, and failing the whole save would cost that
employee their theme and notification settings too. A body of **only** retired fields gets a
`200` with the current values, via the existing `if ($sets)` guard.

Why they went: tracking config is org-wide and admin-only, and an employee who can soften
their own capture settings can soften their own odometer. Verified before being written
down: **the three were already inert** — nothing in `location_service.dart` read any of them,
so removing them changed no capture behaviour and they were **not** the cause of the
under-counted distance that started the universal-distance work. The columns stay in the
database for now. The client still holds all three in `settings_controller.dart`; removing
them there is an open mobile-agent item.

### 3.3 Employees — **one route serves roster, dashboard, and member-by-id**

```
GET /employees?query=&status=&active=&date=&include=liveStatus,summary&limit=&cursor=
GET /employees/{id}?date=&include=liveStatus,summary
POST /employees
PATCH /employees/{id}
```

- Bare `GET /employees` → `Employee[]` (the roster).
- `include=liveStatus,summary&date=today` → `TeamMember[]`, and `meta.totals` carries the
  whole `TeamOverview` aggregate:

```jsonc
"meta": {
  "date": "2026-08-18",
  "totals": {
    "headcount": 12, "presentCount": 9, "absentCount": 3,
    "workingCount": 6, "idleCount": 2, "offlineCount": 1,
    "totalDistanceKm": 214.8, "totalVisits": 31, "totalReports": 24,
    "pendingReviewCount": 11, "longStopCount": 2, "attendancePercent": 75.0
  }
}
```

  So **the admin dashboard is this endpoint**, not a separate `/dashboard`. `query`
  matches name / employeeCode / region / department (all four, unchanged from the mock).
- `GET /employees/{id}?include=liveStatus,summary` is `memberById()` — the n = 1 case.
- `include=liveStatus` also carries **`activity`** — the one derived enum the live map maps
  1:1 to a marker icon. Additive and read-time only; `status`, `movement` and
  `locationHealth` keep their existing names, meanings and values beside it. Defined once in
  §3.14. **Specced 2026-11-04, not built.** It must flow through `Present::teamMember`, not
  only through the SSE `member.status` payload, because the Flutter admin polls *this*
  endpoint every 15 s and has no SSE client (§1.6).
- `PATCH /employees/{id}` covers both the edit form and the active toggle
  (`{"active": false}`), so `setEmployeeActive` is not its own route.

`department` and `region` accept `""` and are omitted from the request when untouched.

### 3.4 Days — **one route serves employee Home and the admin day view**

```
GET /days/{subject}?date=&include=sessions,stops,visits,reports,activity,summary,lastFix,sync,attendance
```

| Caller | Call | Yields |
| --- | --- | --- |
| Employee Home | `/days/me?include=sessions,summary,activity,visits,stops,lastFix,sync` | `HomeSnapshot` |
| Admin employee detail | `/days/{id}?date=…&include=…,reports,attendance` | `EmployeeDay` |
| Employee activity tab | `/days/me?date=…&include=activity` | `ActivityEvent[]` |

`status`, `movement` and `locationHealth` are always present — they are the payload's
reason for existing. `sync` is only meaningful for `me` and is omitted for an admin
subject (the admin sees queue depth via `RouteTrack.queuedCount` instead).

**`activity` — specced 2026-11-04, not built.** The day view carries the same derived
`activity` enum as `liveStatus` (§3.14), *alongside* and never instead of `status` /
`movement` / `locationHealth`. It is a pure read-time function of state the response already
contains, so it needs no include flag of its own: whatever includes produce the live fields
produce `activity` too. On a past date it resolves from that day's stored state by the same
rules, which is why a settled day reads `ended` rather than `offline`.

`dayState` (`open | closedByEmployee | closedBySystem`) is **always present**, not an
include — `Wire.homeSnapshot` defaults a missing value to `open`, so making it opt-in
would read a locked day as workable. `?include=closeout` adds the `DayCloseout` object.

`nonWorkingDay` (boolean) is **always present** on both `/days/me` and the admin
`/days/{id}` mirror (added 2026-11-08, `DaysController::show` → `Engine::isNonWorkingDay`,
the same rule the `POST /tracking/sessions` 409 guard uses). `true` on a holiday
(`one_time` or `yearly`) or a weekend day per `organizations.weekend_days`. Additive and
non-breaking; mobile reads it tolerantly (defaults `false`) and uses it to grey out Start
Work **before** the tap, with the `NON_WORKING_DAY` 409 as the backstop. Consumed in the
2026-11-08 mobile holiday-calendar tranche (`home_snapshot.isNonWorkingDay`).

This replaces `home()`, `activity()` and `employeeDay()`.

**Day closeout and reopen** (built 2026-08-27):

```
POST /days/{subject}/closeout   {clientId, endedAt, declaredDistanceKm, declaredVisits,
                                 rating, tags[], feedback}  → DayCloseout (at data root)
                                 Idempotency-Key: clientId
                                 409 DAY_ALREADY_CLOSED when a closeout with
                                 reopened_at IS NULL already exists
                                 403 unless subject resolves to self
POST /days/{id}/reopen          {date, reason}  → {dayState:"open", date}
                                 admin only; reason mandatory; 404 DAY_NOT_CLOSED
```

`tags[]` ∈ `traffic | vehicleIssue | customerUnavailable | weather | noLeads | goodDay`.
Declared figures sit beside the GPS-measured ones and never overwrite `attendance_days` —
the gap is the signal. `POST /tracking/sessions` returns **409 `DAY_CLOSED`** (after the
`clientId` replay check) when the day is locked, and **409 `NON_WORKING_DAY`** when today is a
holiday or weekend (§3.11). Midnight force-close is the
`php vayu days:close` console command reading each org's own timezone — **not scheduled
on prod yet**, so `closedBySystem` is not emitted until the cron is installed.

### 3.5 Attendance — **one route serves both calendars and the team matrix**

```
GET /attendance?subject=me|{id}|team&month=&from=&to=&format=list|grid
```

| Caller | Call | Yields |
| --- | --- | --- |
| Employee calendar | `?subject=me&month=2026-08` | `Attendance[]` |
| Employee day tap | `?subject=me&from=2026-08-18&to=2026-08-18` | `Attendance[]` of length ≤ 1 (`attendanceForDate`) |
| Admin employee calendar | `?subject={id}&month=…` | `Attendance[]` |
| Admin attendance matrix | `?subject=team&month=…&format=grid` | `TeamAttendanceGrid` |

`format=grid` pivots server-side and returns `byDayKey` maps keyed `yyyymmdd`, exactly as
the matrix consumes them — the client does no date arithmetic.

Each `Attendance` embeds a `summary` object of the nine `DaySummary` fields rather than
repeating them at the top level, which is the §12 de-duplication made concrete.

#### Attendance is BINARY as of 2026-11-08 — `partial` is RETIRED (built, untracked, NOT deployed)

> **Breaking shape change, per project rule 3.** Built by web-agent 2026-11-08 (migration
> `038_holiday_recurrence_binary_attendance.php` + `Engine`/`AttendanceController`/
> `StatisticsController`/`TrackingController` changes). **Untracked in git, applied on SQLite
> by `tests/attendance-binary-holidays.php`, NOT on production** (which still grades against
> the old threshold). Reported `web-20261108T221358Z`.

`Engine::classifyDay` is now a two-outcome rule, in this order:
**holiday → weekend → (no session: future `no_data`, past `absent`) → `present`.** The old
4-hour `FULL_DAY_SECONDS` threshold is **gone** (the constant was removed) and the `partial`
status is **retired** — `classifyDay` never emits it and no attendance/day endpoint ever puts
`partial` on the wire again. A one-way data migration (038) folded historical
`attendance_days.status = 'partial'` → `'present'`. `worked_seconds` is still computed and
still feeds the `summary` tiles and statistics averages; it simply **no longer decides the
status**.

- `GET /attendance?format=grid` — `partialDays` is now **ALWAYS `0`**. The key is retained so
  the current mobile parser does not break; **treat it as deprecated**, slated for removal in a
  later step once no client reads it. Any day that would have been `partial` is now `present`,
  and `attendancePercent = presentDays * 100 / (presentDays + absentDays)` — partial no longer
  enters the sum. **mobile-agent: stop rendering a partial bucket.**

#### 3.5a Admin holiday calendar & weekend rest days — NEW, admin-only (built, untracked, NOT deployed)

Five new routes on `HolidaysController` (`gateway.php:81-86`, all `auth`, admin role enforced
in-controller). This is the write path mobile's calendar "yearly holiday" and "weekly rest
day" options need — holidays were create-time-only before, `weekend_days` was seed-time only.
The two shared engine helpers `Engine::isNonWorkingDay()` / `Engine::holidayOn()` are the
single source of the holiday/weekend rule that `classifyDay`, the statistics denominator and
the session guard all read.

```
GET    /admin/holidays?year=YYYY
POST   /admin/holidays            {date, name, recurrence}
DELETE /admin/holidays?date=YYYY-MM-DD
GET    /admin/weekend-days
PUT    /admin/weekend-days        {weekendDays:[int 1..7]}
```

| Call | Returns |
| --- | --- |
| `GET /admin/holidays?year=YYYY` | `data:[{date:"YYYY-MM-DD", name, recurrence:"one_time"\|"yearly"}]`, `meta:{year,total}`. `yearly` entries are projected onto `year` (Feb-29 omitted in a non-leap year); `one_time` filtered to that year; sorted by `date`. `year` defaults to the org's current year; `422 field:year` on a non-`YYYY` value |
| `POST /admin/holidays` | `201 {date,name,recurrence}`. Upserts on the PK `(org_id,date)` so re-posting a date edits it. `422 field:recurrence` on a value other than `one_time`/`yearly`; `422 field:date` on a bad date; `422 field:name` on empty. Create re-derives the stored status of every employee-day already worked on the affected date(s) so a rolled-up `present` flips to `holiday` |
| `DELETE /admin/holidays?date=YYYY-MM-DD` | `204`. Deletes by PK; forgiving for `yearly` — a projected date resolves to its stored anchor by month-day. `404 HOLIDAY_NOT_FOUND` if none. Re-derives the affected date(s) the same way |
| `GET /admin/weekend-days` | `data:{weekendDays:[int,...]}` — ISO weekday numbers 1=Mon..7=Sun, read from `organizations.weekend_days` |
| `PUT /admin/weekend-days` | `200 {weekendDays:[int,...]}` (deduped, sorted, persisted as the JSON array the seeder writes). Each value validated ∈ 1..7, else `422 field:weekendDays` (also on a non-list or a non-integer). After a change, **today and any open session** in the org are re-derived — closed historical days are NOT retroactively re-derived (the read-time stance `ConfigController::rederiveOpenDays` already takes) |

**Recurrence model.** A holiday is `one_time` (its stored `date` is the single occurrence) or
`yearly` (only the month-day of `date` matters, matched at read time via the portable
`SUBSTR(date, 6, 5)` — **not** `strftime`, because prod is MariaDB and `Dialect::dml` rewrites
only upsert syntax, not functions). The PK stays `(org_id, date)`; `date` is the anchor and the
uniqueness key.

**Why `/admin/weekend-days` is its own route, not folded into `PUT /config`:** `weekend_days`
lives on `organizations`, not `tracking_configs`, so putting it in `ConfigController`'s field
map would have mixed two tables. The dated holidays and the weekly rest days now have one
owning controller.

### 3.6 Statistics — **one route, two scopes**

```
GET /statistics?subject=me|{id}|team&range=&from=&to=&include=perEmployee,daily
```

- `subject=me|{id}` → `PeriodStatistics`
- `subject=team&include=perEmployee` → `TeamStatistics` (`perEmployee` = `EmployeeMetric[]`)

Same field names in both, which is already true of the models. `include=daily` adds the
`dailyDistance` `DailyMetric[]` series; the chart is the only caller that needs it, so it
is opt-in.

**Attendance percentages shift with the binary model (2026-11-08, built/untracked/not
deployed).** The response shape is unchanged. Values move for two reasons: days that were
`partial` now count as `present` (the numerator rises), and `calendarWorkingDays()` routes
every candidate day through `Engine::isNonWorkingDay`, so a **yearly** holiday drops out of
the working-day denominator on *every* year it falls, not only its anchor year. The internal
`present + partial` sum still exists in `StatisticsController` but `partial` is permanently `0`
now, so it is just `present`.

### 3.7 Routes — **one route, single track is n = 1**

```
GET /routes?date=&subject=me|{id}|team&employeeIds=a,b,c&include=stops,visits,sessions&simplify=&snap=0|1
```

Always returns `RouteTrack[]`. `subject={id}` returns one element; `subject=team` returns
one per active employee, **empty tracks included** so the map legend can still list who
did not work. Replaces `route()` + `teamRoutes()`.

Each `RouteTrack` carries a **`matched`** object beside the raw `points` (built
2026-08-21): the day's trace resolved onto the road network, encoded as polyline6, one
`segments` entry per work session (sessions are never joined across a break). `matched` is
`null` for today's still-open day, when `snap=0`, when `MATCH_ENABLED=false`, and whenever
the matcher was unavailable — all four mean "draw the raw trace". Geometry is cached per
employee-day in `route_geometry` (first single-employee read fills a miss; `subject=team`
serves cache-only; `php vayu match` backfills). `points` stays authoritative; both are
sent so an admin tells "rode down a side street" apart from "the matcher guessed".

**Road matching is OFF by default — the raw trace is the product decision (2026-12-03).**
`MapMatch::enabled()` reads `MATCH_ENABLED` with a default of `'false'`; only `true/1/yes/on`
turns it on (`api/support/MapMatch.php:266-268`). Disabled means `matched: null` and
`meta.snap: false` on every day: cached `route_geometry` rows are **neither served nor
deleted** (re-validated against point count, engine and profile if matching is switched back
on), and `php vayu match` exits 0 without touching the DB. The app's own OSRM fallback is
off by default too (`MapConfig.snapToRoads`, opt in with `--dart-define=SNAP_TO_ROADS=true`),
so by default both clients draw the raw trace. Distance never depends on matching either way.
No shape change. Value-level notes for when it is on: `matched.engine` is
`osrm | valhalla | mapbox`; Mapbox profiles read `mapbox/driving` etc. (Mapbox's terms require
display on a Mapbox map — neither admin map is one; see board TODO); on Valhalla,
`segments[].confidence` is now **the share of fixes matched or interpolated** (gate ≥ 0.70),
not the constant 1.0 it used to be. No client gates on `confidence`.

`simplify=` (metres, Douglas–Peucker) is the one real payload lever here — a 1 000-point
day compresses to ~150 points with no visible change to the polyline. Send
`simplify=8` for the overview and `simplify=0` when the user zooms in.
`points` are delivered as a flat `[lat, lng, t, acc, spd, sessionIdx, heading, isMocked]`
tuple array, not objects — that is roughly a 4× size reduction on the largest payload in the
system.

**Slot 7 — `isMocked` (user-approved 2026-12-04; BUILT 2026-12-04 on both sides, in-tree,
NOT committed, NOT deployed — verified by docs-agent 2026-12-04).** User decision 2026-12-04: fake-GPS
(mocked) points stay visible on the route map, marked as fake, but never count as working
time.

```
[lat, lng, t, acc, spd, sessionIdx, heading, isMocked]
   0    1   2    3    4       5          6        7     <- slot 7 is new, optional, bool
```

- **`isMocked`: bool.** `true` when the stored fix has `location_fixes.is_mocked = 1`
  (migration 039).
- **Additive.** Older clients ignore extra slots. **When slot 7 is absent, clients treat it
  as `false`.**
- **When slot 7 is sent, slot 6 is present** (`null` if heading is unknown).
- Applies to **every endpoint that returns fix tuples or points for drawing a trace**. Checked
  2026-12-04 by docs-agent: the only one in `website/api/` is `GET /routes` (all `subject=`
  forms, including `team`). Two server paths build it, and both need the slot:
  `RoutesController::livePoints` (today, read live from `location_fixes`) and
  `RoutesController::storedPoints` (every other date; it serves the tuples cached in
  `day_routes` by `Engine::buildDayRoute`). **Built:** both emit slot 7 as a JSON bool
  (`(bool) (int) is_mocked`); slot 6 is always present (null when unknown). Cached tuples
  shorter than 8 slots are padded on read (heading `null`, `isMocked` `false`), and a cached
  row with no slot 7 on a day that has mocked fixes is treated as stale and rebuilt once via
  `Engine::buildDayRoute` (`RoutesController::lacksMockedSlot` / `dayHasMockedFix`).
  `Geo::simplify` is mocked-aware: it simplifies each run of equal mocked-ness separately, so
  every mocked run keeps its first and last point at every `simplify=`; a trace with no
  mocked point is byte-identical to before. web-agent confirmed 2026-12-04 that `GET /routes`
  is the only trace endpoint. `lastFix` (`GET /days`, `GET /employees`, the stream) is a
  `Present::fix` object, not a tuple, and is **unchanged**: it has no `isMocked` key and
  still shows the newest fix, mocked or not. Changing that is an open proposal awaiting the
  user (board TODO, "Pending user decision 2026-12-04"); nothing here specifies it.
- No historical trace changes: every row stored before 039 has `is_mocked = 0`.
- **Client rendering (mobile, client-only, no wire change; BUILT 2026-12-04):**
  `Wire.routeTrack` reads slot 7 (absent/null = false; `true`/`1`/`"1"` = true). Mocked
  runs are red dashed with a hollow red ring on each mocked fix, on the route map, both
  renderers, and the live team map trails, with a **"Fake GPS"** legend entry shown only
  when the track has one.

**Slot 6 — `heading` (specced 2026-11-04, not built).** Degrees clockwise from true north,
`0`–`359.9`, or **`null` when unknown**. See §3.11 for why unknown is `null` and not `0`.
The slot is **optional and purely additive**: a 6-element tuple is still valid and still
means exactly what it meant before, so every existing reader indexing slots 0–5 is
unaffected. A consumer of slot 6 must treat "absent" and "present but `null`" as the same
thing. This is what makes a direction-of-travel vehicle icon possible on the admin map;
nothing stores heading today.

**Slot 5 differs by direction, and always has.** On this read path slot 5 is `sessionIdx` —
the session `seq`; `Engine.php` builds `[$lat, $lng, $t, $acc, $spd, (int) $row['seq']]`. On
the §3.11 **write** path slot 5 is the device `clientId`, because the accepted/rejected
response has to name each fix (`TrackingController::normaliseFix()` reads `$fix[5]` as the
id). The two tuples share a *layout*, not a *field list*. Do not "unify" them — the
asymmetry is load-bearing on both sides. `heading` is slot 6 on both. **Slot 7 `isMocked`
is on both too:** the write tuple since 2026-12-03 (§3.11) and this read tuple since
2026-12-04 (above, built in-tree). The per-session `mockedFixCount` stays as the count; slot 7 says which
points. *(Corrected 2026-12-04: this paragraph used to say the read tuple did not carry it.)*

### 3.8 Reports — **one route serves three lists**

```
GET  /reports?subject=me|{id}|all&date=&from=&to=&status=&decision=&company=&query=
             &include=employee,review,sales,images&limit=&cursor=
GET  /reports/{id}?include=employee,review,sales,images
POST /reports                       (Idempotency-Key)
POST /reports/{id}/images           (multipart, or exchange for presigned PUTs)
POST /reports/{id}/review           (admin)
```

| Caller | Call |
| --- | --- |
| Employee "today" | `?subject=me&date=today` |
| Employee history | `?subject=me` (newest first, cursor-paged) |
| Admin employee reports | `?subject={id}` |
| Admin review inbox | `?subject=all&decision=pending&include=employee,review` |
| Nav badge | `?subject=all&decision=pending&limit=0` → `meta.total` |

That last line replaces `pendingReviewCount()`. `company=` filters on the free-text
`companyName`; the filter chips are built from `meta.facets.companies` returned alongside,
because with an open text field there is no master list to enumerate.

`POST /reports/{id}/review` returns the `ReportReview` and flips the report's `status` to
`reviewed` in the same response, so the client never re-reads.

#### `?include=images` — the read path, shipped and deployed 2026-11-05

Built in `7c0de0b`, live on production since the 2026-11-05T06:32Z deploy (run 41981030777),
with the client half published in mobile **0.1.7+8** at 06:40:11Z the same day. It closes
the gap where attachments uploaded fine and could never be read back
(`ReportsController::hydrate()` used to select only `COUNT(*)`). Additive on both consumers:
a pre-0.1.7 app and the website are unaffected.

`images` is an array of `Present::image` objects — `id`, `reportId`, `url`, `thumbnailUrl`,
`width`, `height`, `bytes`, `capturedAt`, `latitude?`, `longitude?` — ordered by `position`,
not by insertion. The presenter already existed for the upload response and is reused
verbatim; there is no second shape.

**Absent ≠ empty, and they must stay distinguishable:**

| payload | means |
| --- | --- |
| `images` key **absent** | the caller did not ask |
| `images: []` | asked, and this report has no photos |

`Present::report` omits the key entirely rather than emitting `null`, and the client decodes
with `containsKey`. Collapsing absent to `[]` would make every list row look like a report
with no photos — the same bug in a new costume.

`imageCount` is **unchanged, always sent, and keeps its meaning**, so no caller has to opt in.
The two can disagree for a moment when an upload lands between a list read and a detail read;
the client prefers the array where it has one (`VisitReport.visibleImageCount`) so it never
draws more slots than it has URLs for. List calls deliberately do not ask for the include —
a card only needs the count.

Image `url`/`thumbnailUrl` are document-root relative (`storage/uploads/…`) like every other
image URL here, and resolve against the **API origin**, not `baseUrl`. Resolving against
`baseUrl` yields `/api/v1/storage/…` — a 404 that reads as a missing file rather than a wrong
path. `thumbnailUrl` is plumbed end to end but **nothing generates thumbnails**, so it is
`null` on every row today and clients load full images.

**Attachment files are served unauthenticated, and that is a property of the contract, not an
oversight to discover later.** `.htaccess:10` denies only `storage/apk`, and the
front-controller rewrite at `:11-13` is `!-f`/`!-d` guarded, so an existing file under
`storage/uploads/` is served by Apache and never reaches `index.php` or any token check.
`storage/uploads/reports/<report-uuid>/<image-uuid>.<ext>` is therefore an **unguessable
capability URL**: both segments are UUIDv4 (`ReportsController.php:167`, `:195-196`), so the
tree is not enumerable, but anything holding a URL can fetch it without credentials. These are
customer-site photographs and this presenter also exposes their `latitude`/`longitude`, so
whether that stays acceptable — versus signed URLs or an authenticated streaming route — is an
open decision on the board, not a settled one. Verified reachable 2026-11-05: docroot is
`website/`, `/storage/` → 403 (listing off, not a subtree deny), a nonexistent upload path →
the router's own 404. A genuinely uploaded file has not yet been fetched back over HTTP.

#### `saleLine.imageUrl` — unconditional, resolved at read time

`Present::saleLine` gained `imageUrl`: the catalogue photograph for that product **and**
colour, relative to the API origin, `null` when the catalogue has no photo (the client then
falls back to its painted `ProductArtwork`). Not behind an include — it is one batched query
for the whole page and the admin needs it wherever a sale line is drawn.

Resolution order: first image of that colour by `position` → the product's `hero_image` → null.
Colour is matched by **name**, which is exact rather than a guess: `product_colors` carries
`UNIQUE (product_id, name)` and `color_name` was copied from it at sale time.

**This is a deliberate, recorded exception to standing rule 3** ("what the seller typed is
what gets stored"). `productName` / `colorName` / `colorArgb` stay frozen at sale time so a
renamed product cannot rewrite history. `imageUrl` is **not denormalised** — it is resolved at
read time, so **re-shooting a colour's photo changes the photo shown on older reports**. That
is intended: a product photo is not history, storing the URL at sale time would pin a report to
a file that may later be replaced or deleted, and the employee-side sale card already read the
live catalogue — this makes the admin's view agree with it instead of inventing a third
behaviour.

No N+1: `hydrate()` does a fixed number of queries whatever the row count, pinned by a counting
PDO in `website/tests/report-images.php` (7 queries for 2 reports / 6 sale lines / 4
attachments).

### 3.9 Catalogue — **one route, role decides visibility**

```
GET   /products?category=&query=&includeDelisted=&updatedSince=&limit=&cursor=
GET   /products/{id}
POST  /products                     (admin)
PATCH /products/{id}                (admin)
```

- Employee token: `active=true` products only; `includeDelisted` is ignored (not an error —
  it is a no-op for a role that could never see them).
- Admin token: `includeDelisted=true` returns the full list with an `active` flag.

`PATCH /products/{id}` covers both the edit form and the listed/delisted switch, so
`setProductActive()` and `delistedProductIds()` both disappear — `active` is a field on the
product, not a side-channel set. Delisting never deletes: reports that already reference a
product keep reading correctly because `ProductSaleLine` denormalises the name.

Creating or updating a product fans out an `AppNotification` to the field team — that is
the point of the screen, so it is a server-side side effect, not a second client call.

### 3.10 Companies

```
GET /companies?query=&updatedSince=&include=branches
```

Reference data for visit detection. Small, changes rarely, `ETag` + `updatedSince` make it
effectively free after the first pull.

### 3.11 Tracking write path — **new, and the highest-volume surface**

```
POST  /tracking/sessions              {clientId, startedAt, fix}          → WorkSession
PATCH /tracking/sessions/{id}         {endedAt, fix, reason: pause|end, measuredDistanceKm?}   → WorkSession
POST  /tracking/locations             {sessionId, fixes:[...], measuredDistanceKm?}            → accepted/rejected
POST  /tracking/health                {locationHealth, permission, isOnline}
POST  /tracking/watch                 {employeeIds:[...], ttlSeconds?}    → watch deadlines
                                      admin only — specced 2026-11-04, not built
```

- **`POST /tracking/locations` is the only batched endpoint.** Body carries up to
  `config.syncBatchSize` fixes (default 50) as the same flat tuple array §3.7 uses.
  Response: `{"accepted": ["id"...], "rejected": [{"id":"…","reason":"JUMP"|"DUPLICATE"|"MALFORMED"}]}`
  so the device can drop them from its queue with certainty.
- Accuracy is **never** a rejection reason. A low-accuracy fix (`accuracy_m >
  minAccuracyMetres`) is **stored like any other** — a weak-GPS stretch must leave a trail,
  not a gap — and low-accuracy is classified at read time by comparing the stored
  `accuracy_m` against `config.min_accuracy_metres`, so an admin retuning the threshold
  reclassifies existing fixes without any rewrite. The server rejects only on `JUMP`
  (`maxJumpKmh`), `DUPLICATE` (`UNIQUE (employee_id, client_id)`) and `MALFORMED`
  (missing id/latitude/longitude). The device may still filter on `minAccuracyMetres`
  before upload as an optimisation, never as the guarantee.
- **`minAccuracyMetres` has a second read-time use, shipped 2026-11-05: it also decides
  which fixes are *measured*.** `Engine::chainDistanceKm` (`api/support/Engine.php:304`;
  it was `:193` until the universal-distance tranche moved it, and the v1 body it
  dispatches to is now the private `chainDistanceV1()` at `:262`)
  skips a fix worse than the threshold when summing derived distance — the session
  odometer, `day_routes.total_distance_km` and today's not-yet-cached route alike. The fix
  is **still stored and still drawn**; only the measurement skips it, and the leg across it
  is measured once from the last *accepted* anchor instead of detouring out to the bad fix
  and back. This is **not** a return to accuracy-based rejection at ingest — the rule above
  is unchanged and `tests/tracking-ingest.php` still pins it. Like every threshold, it is
  read-time: retuning it re-derives distance on the next refresh and rewrites no fix.
  See §3.12 for the second gate that pairs with it.
- Sessions carry a `clientId` because they are opened offline. A repeated open with the
  same `clientId` returns the existing session — that is what makes "Start Day" safe to
  retry on a dead network.
- **`POST /tracking/sessions` gains a `409 {"error":{"code":"NON_WORKING_DAY"}}` guard
  (2026-11-08, built/untracked/not deployed).** Returned when today is a holiday or a weekend
  per `Engine::isNonWorkingDay`. It sits **right after** the existing `409 DAY_CLOSED` check
  (`TrackingController:69-77`) and, like it, runs only for a genuinely new session — an offline
  retry of an already-opened session still replays its original result through the `clientId`
  check first, so a legitimately-opened day is never blocked. **mobile-agent: handle this like
  `DAY_CLOSED` on Start Day — both are 409 conflicts on the same button.**
- Stops and visits are **derived server-side** from the fix chain. The client never posts
  them; posting them would let two devices disagree about what a stop is.
- `POST /tracking/health` is what turns a `TeamMember` red on the admin dashboard while the
  employee's GPS is off. Cheap, fire-and-forget, no response body needed.
- **`poorAccuracy` is accepted-and-inert since 2026-11-05 — request shape unchanged,
  behaviour changed.** Weak GPS is no longer a status anybody is shown. `TrackingController`
  keeps `poor_accuracy` in its accepted set (`:362`) on purpose — builds already in the
  field (0.1.7) send it, and a 422 on a fire-and-forget ping would only litter their logs —
  but it is deliberately absent from the new `OFFLINE_HEALTH` map (`:36`), so it writes no
  timeline row and colours nothing. It was never in `BLIND_HEALTH` either, so it now has no
  visible effect anywhere on the server.
- **The five outage values write a paired timeline row.** Entering an outage writes
  `title = 'Offline'` with the reason as the subtitle (`Engine::logAlert`, `is_alert = 1`);
  any non-outage value — `poor_accuracy` included — closes it with
  `title = 'Back online'` and the gap length as the subtitle (`Engine::logRecovery`,
  `is_alert = 0`). Both rows carry `type = 'tracking_issue'`, so **that type now has two
  senses and `is_alert` is the only thing that separates them.** One row per transition, not
  per ping. No migration and no enum change. See `03-DATABASE-SCHEMA.md` §12.
- **A dangling `Offline` row is a known hole.** The recovery row is only written when the
  device comes back and says so, so a killed app, a dead phone or location left off until
  morning leaves the outage open forever. Owned by Phase 3 of
  `09-SESSION-DARK-TIME-PLAN.md`, which must close it at the **same last-evidence
  timestamp** it stamps the session with.

#### Fix wire shape — `heading`, additive only (**shipped and deployed 2026-11-04T18:20Z**)

The flat tuple grows exactly one slot:

```
[lat, lng, t, acc, spd, clientId, heading]
   0    1   2    3    4      5        6      <- slot 6 is new, optional, nullable
```

- The object form gains **`headingDeg`** under the same rules.
- `Present::fix` returns **`headingDeg: float|null`** — built, `Present.php:226`, null-preserving
  (`heading_deg` NULL is **not** 0). Ingest reads slot 6 or the object key
  (`TrackingController.php:557`, `:538`).
- **Old clients must keep working unchanged.** A 6-slot tuple is a complete, valid fix and
  means precisely what it meant before. No version negotiation, no new endpoint, no
  deprecation: `TrackingController::normaliseFix()` already accepts `count($fix) >= 3` and
  resolves absent slots to defaults, so slot 6 is a widening the existing parser tolerates
  by construction. Server-side the only change is reading `$fix[6] ?? $fix['headingDeg'] ??
  null` and passing it through. Do not make slot 6 required on any path, ever.

**`heading_deg` is nullable, and `null` is not `0`.** `0` means **due north**. A stationary
device has no heading; Android reports `-1` and iOS can report `NaN` when it has none; a
synthetic heartbeat fix has none either. All of those are **unknown**, and all of them must
store and transmit `null`. Coalescing unknown to `0` would swing a direction-of-travel
marker to point north on every parked fix, and the client cannot tell that apart from a
genuine northward heading — it would render missing data as data. The validation is
therefore: accept `0 <= heading < 360` and store it; store **`null`** for absent, `null`,
negative, `NaN`, or `>= 360`. Never substitute a default. Storage is
`heading_deg real NULL` — `03-DATABASE-SCHEMA.md` §5.

**`measuredDistanceKm` (built with migration 037 / algo v3, committed `e3fadaa` 2026-11-07;
documented here 2026-12-04, it had never been written into this plan).** Optional number on
`POST /tracking/locations` and `PATCH /tracking/sessions/{id}`: the device's ABSOLUTE
odometer for this session (its resume baseline plus what it measured since).
`TrackingController::applyClientOdometer` stores `max(stored, reported)` into
`work_sessions.client_distance_km`, so replays and out-of-order batches are harmless and a
device handoff never loses distance. Ignored for sessions below algo v3; absent,
non-numeric or negative never fails the batch.

#### Fix wire shape — slot 7 `isMocked`, additive only (**BUILT 2026-12-03 on both sides, in-tree, NOT committed, NOT deployed** — verified by docs-agent 2026-12-04)

Built: server reads tuple slot 7 / object key `isMocked` (`TrackingController::normaliseFix`) and stores `location_fixes.is_mocked` (migration 039, `Engine::ingest`); the app always sends slot 6 (null when unknown) and slot 7
(`TrackingRepository` tuple + object encoders), and `headingDeg` + `isMocked` on the object form.
`website/tests/tracking-mocked.php` passes (re-run by docs-agent 2026-12-04).

Additive and non-breaking. The tuple grows one more slot:

```
[lat, lng, t, acc, spd, clientId, heading, isMocked]
   0    1   2    3    4      5        6        7      <- slot 7 is new, optional, bool
```

- **`isMocked`: bool, optional, per fix.** True when the OS flagged the fix as coming from a
  mock-location provider (Android `Position.isMocked`).
- **Sending slot 7 requires slot 6 (heading) to be present, as `null` when unknown.**
- **Absent or `null` means `false`**, so 6-slot and 7-slot tuples from older apps stay valid
  and mean exactly what they meant before.
- **Object form** (session open/close `fix` objects): key **`isMocked: bool`**, optional,
  default `false`.
- **Mocked fixes are stored and shown on the trace (flagged, §3.7 slot 7), but never count
  toward any distance figure, nor (specified 2026-12-04) as worked-time evidence** (§3.12 v4
  item 5). Not a rejection reason — the record must exist.
- **A mocked fix is never JUMP-rejected and is never the JUMP anchor** for the next fix
  (`Engine::ingest`), so a spoofed position cannot get the next real fix rejected.
- Read side: the session object carries `mockedFixCount` (§3.12 v4), and **`GET /routes`
  tuple slot 7 flags each point** (§3.7, specified 2026-12-04).
- Version skew: a server **without** 039 (production today) runs the old `normaliseFix()`,
  which ignores extra slots, so an 8-slot tuple is **accepted, with `isMocked` silently
  dropped** — the fix then counts as real. Nothing breaks, but mocked fixes are only excluded
  once the server half is deployed. **The new code writes `is_mocked`, so migration 039 must
  run (`vayu db:sync`) with the code deploy**; in the seconds between code and `db:sync`,
  ingest can 500 and the phone's durable queue retries.

#### Live watch — pull-on-batch (specced 2026-11-04, not built)

A watch makes one device drain faster while an admin is actually looking at it. There is
**no push dependency**: no FCM, no silent notification, no second transport. The device
learns it is being watched in the reply to a batch it was going to send anyway.

```
POST /tracking/watch          admin only
  {"employeeIds": ["<uuid>", "<uuid>", …], "ttlSeconds": 120}      ttlSeconds optional
```

`employeeIds` is a **list**, deliberately: opening a map of eight people is **one** call, not
eight. Response, standard envelope:

```jsonc
{
  "data": {
    "ttlSeconds": 120,
    "watchedUntil": "2026-11-04T18:57:30Z",   // server now + ttlSeconds; the deadline for every id below
    "watching": [
      {"employeeId": "e1", "watchingUntil": "2026-11-04T18:57:30Z", "extended": true},
      {"employeeId": "e2", "watchingUntil": "2026-11-04T18:57:30Z", "extended": false}
    ],
    "rejected": [
      {"employeeId": "e9", "reason": "NOT_FOUND"}   // NOT_FOUND | NOT_IN_ORG | INACTIVE
    ]
  },
  "meta": {"requestedCount": 3, "watchingCount": 2}
}
```

- `ttlSeconds` **defaults to 120** and **clamps** to `30..600`. Clamp, not `422`: an admin's
  map must never fail to open over a slider value. A malformed (non-integer) `ttlSeconds` is
  `422 VALIDATION_FAILED` on the field; an out-of-range integer is silently clamped and the
  response's `ttlSeconds` tells the caller what it actually got.
- An empty or missing `employeeIds`, or a non-list, is `422 VALIDATION_FAILED` on
  `employeeIds`. A list longer than 200 is `422` (the roster cap `GET /employees` already
  uses). Unknown ids do **not** fail the call — they come back in `rejected`, so one stale
  id cannot stop a map of eight from going live.
- `watchingUntil` / `watchedUntil` are **absolute ISO-8601 UTC**, never durations. The device
  compares them to its own clock minutes after they were issued, so a relative value would
  be wrong by exactly the latency this whole mechanism is about.
- `extended` is `true` when that employee was already being watched and the deadline moved
  later. The watch row is **per employee, not per admin** (`03` §4a), so two admins watching
  the same employee extend one shared deadline rather than each holding a private TTL.
  Last writer wins and the deadline only ever moves forward within an active window.
- **Re-POST to keep a watch alive.** The map should re-watch at roughly `ttlSeconds / 2`
  (60 s at the default) so one dropped call does not drop out of live mode. There is no
  unwatch call: closing the map stops re-posting and the TTL expires on its own. An explicit
  unwatch would need the device to be told, which is exactly the thing we cannot do.
- A watch **never** changes what is stored, derived, or returned about any fix. It changes
  one thing: how often the device talks. Board rule 2 holds unchanged.

**`POST /tracking/locations` carries the deadline back.**

```jsonc
{
  "data": {"accepted": ["c1","c2"], "rejected": [{"id":"c3","reason":"JUMP"}]},
  "meta": {"sessionId": "s1", "liveUntil": "2026-11-04T18:57:30Z"}
}
```

**`liveUntil` goes in `meta`, not in `data` — decided, not open.** `data` is the per-batch
verdict, the two lists the device walks to clear its queue; its `{accepted, rejected}` shape
stays byte-identical so that path is untouched by this feature. `liveUntil` is a statement
about the *device*, not about the batch, and `meta` on this response already carries
`sessionId`, so it is a sibling of something exactly like it rather than a new envelope.
`liveUntil` is `null` when nobody is watching; an older server omits it entirely, and a
client must treat absent and `null` identically.

**Device behaviour — this and nothing else:**

- While `now < liveUntil`, the drain timer runs at `config.liveSyncIntervalSeconds`
  (default **15 s**) instead of `config.syncIntervalSeconds` (default **300 s**).
- When `liveUntil` passes, or comes back `null`/absent, the timer returns to
  `syncIntervalSeconds`. No ramp, no hysteresis — the TTL is the hysteresis.
- **GPS capture cadence is untouched.** `locationIntervalSeconds`, `distanceFilterMetres`,
  the adaptive moving/stationary accuracy state machine and the ~5 min heartbeat all stay
  exactly where they are. A watch costs **radio time, not GPS time**: roughly 20× the
  request count for the watched minutes, and not one extra fix.
- Existing early-flush (`_queue.length >= syncBatchSize`) is unchanged and still wins when
  it binds first.

**Latency — stated plainly, because it is the cost of having no push.** The device only finds
out it is being watched **when it next posts a batch**. Entering live mode therefore takes
**up to one full drain interval — 300 s at the default** — floored in practice by the
existing ~5 min heartbeat, which guarantees a post even from a parked, distance-filtered
device. There is no way around that without a push channel, and we chose not to have one.
**Once live, it is genuinely 15 s.**

That has a UI obligation attached, not just a caveat: **the admin map must always show each
marker's real fix age** and must never present a marker as live merely because a watch was
requested. `Fmt.freshness` (`mobile_app/lib/core/utils/formatters.dart`, shipped 2026-11-04)
counts seconds for exactly this reason — a stamp that rounds to "just now" is
indistinguishable from a screen that has stopped updating. A watch is a request for
freshness, not a claim of it.

### 3.12 Configuration — **breaking: `TrackingConfig` version 7 → 9, one bump (v8 folded in)**

> **SHIPPED AND DEPLOYED.** `031_tracking_config_v9.php` applied on production
> (`migrated 031_tracking_config_v9`, deploy-server.yml run **41886059371**,
> **2026-11-04T18:20:03Z**); re-deployed clean since (`nothing to migrate` on runs
> 41886191521, 41952699831 and 41981030777). The client half shipped in mobile **0.1.5+6**
> and is superseded by 0.1.6/0.1.7. The archaeology below is kept because it explains the
> filename and the single bump; the served `version` has **not** been read back off
> production (`GET /config` needs an admin token nobody in the repo holds).

```
GET /config          → TrackingConfig + {version, updatedAt, updatedBy}
PUT /config          → admin only, full object
```

Every field is writable over the API including the six the UI marks read-only — the UI
restriction is a product decision, and tuning `maxJumpKmh` must not need an app release.
`version` lets the device short-circuit: `If-None-Match` → `304` is the normal case.

Propagation: the device re-reads config at login and at each session start. A change is
**read-time only** — stored fixes are never rewritten, and stop / long-stop classification
is re-evaluated against the config in force at read time. Say so in the admin UI (it
already does).

#### Why 9 and not 8 — one bump, not two

**Version 8 never reached production.** It was specced here on 2026-11-03
(`syncIntervalSeconds`, `distanceFilterMetres`) and web-agent did write the code on the same
day — migration `031_tracking_config_v8.php`, `ConfigController::FIELDS`,
`Present::config()`, `Ctx.php` seeding `version = 8`, plus `tests/config-v8.php` — and the
mobile half is written too (`Wire.config` parses both fields with a v7 fallback, `_drain`
runs off `syncIntervalSeconds`). All of it is **committed** (`532ee70`) and passes on
SQLite.

**Deployment: established 2026-11-04 — v8 DID reach production. The bump is 8 → 9.**
Earlier revisions of this section, and the board, said production still served 7. That was
wrong. The evidence:

- `origin/website` (the deploy branch, which is the `website/` tree) is at `f7661de`,
  *"website: sync website/ from main@532ee70"*, committed **2026-11-02T19:26:50Z**, and that
  tree **contains** `database/migrations/031_tracking_config_v8.php`.
- The `deploy-server.yml` workflow ran **2026-11-02T19:27:39Z** — 49 s later — and succeeded.
  It does `git reset --hard origin/website` and then `php vayu db:sync`, which applies
  pending migrations against the production MariaDB.

So 031 applied, production serves **version 8**, and clients **have** seen an 8 — the mobile
client already parses both v8 fields. Nothing in the rest of this section changes: the four
fields, the dead band, the validation table and the one-migration-one-deploy rule all stand.
Only the starting point moves, 7 → 8.

**This is why the v9 migration must NOT reuse the v8 filename.** The migration ledger keys
on filename, and `031_tracking_config_v8.php` is already recorded as applied in production,
so a retarget under the same name would be **silently skipped** and the two new columns
would never land. It ships as `031_tracking_config_v9.php` for exactly that reason, with
every step idempotent and a version floor that handles 7 → 9 and 8 → 9 identically.

Confirm with an authenticated `GET /api/v1/config` → `version` before and after the deploy
anyway; the above is inferred from deploy history, not read off the server. Either way v9 is one migration and one deploy.

Rather than ship 8 and then immediately ship 9, **v8 is folded into v9**: its two fields are
carried over unchanged, the version constant becomes **9** everywhere 8 appears today, and
production goes **7 → 9 in a single breaking bump without ever serving 8**. Everything in
this section lands together or not at all. The practical change for web-agent is small —
retarget the existing, already-written v8 work to `9` and add the two new fields beside it —
but it must be one deploy. Do **not** deploy 031 as-is first.

#### The four fields

| Field | Type | Default | Status | Meaning |
| --- | --- | --- | --- | --- |
| `syncIntervalSeconds` | int | `300` | carried over from the unshipped v8 | How often the client drains its queued fixes to `POST /tracking/locations` (the mobile `_drain` batch timer). **Independent of `locationIntervalSeconds`** — that is GPS *capture* cadence, this is *upload* cadence. Two separate knobs; moving one must never be assumed to move the other. |
| `distanceFilterMetres` | int | `20` | carried over from the unshipped v8 | GPS distance filter — the OS suppresses fixes until the device moves this far. Already a local field in the mobile `TrackingConfig`; v9 makes it server-driven so an admin can widen it to save battery on slow routes. **No longer device-side only (2026-11-05):** it is also the server's minimum-step gate for derived distance — see the interaction note below before widening it. |
| `movementExitSpeedKmh` | double | `3` | **NEW in v9** | Upper edge of the movement **dead band**. Enter `moving` at `>= movementExitSpeedKmh`; enter `stationary` at `< movementSpeedThresholdKmh`; **hold the current state in between.** |
| `liveSyncIntervalSeconds` | int | `15` | **NEW in v9** | Drain cadence a device uses while an admin is actively watching it (§3.11 live watch). Applies only while `now < liveUntil`; `syncIntervalSeconds` applies otherwise. |

All four are plain scalar fields on the existing `TrackingConfig` object — same `ETag` /
`If-None-Match` / `304` path as every other field, no new endpoint, no new envelope.

#### The movement dead band — what `movementExitSpeedKmh` actually fixes

Today movement is classified off **one fix against one threshold with no hysteresis**:

```php
// website/api/support/Engine.php — liveStatus(), ~line 770
$movement = (float) $lastFix['speed_kmh'] >= (float) $config['movement_speed_threshold_kmh']
    ? 'moving'
    : 'stationary';
```

One noisy fix either side of 2 km/h therefore flips the marker, and the next fix flips it
back. GPS speed noise at walking pace is comfortably ±1 km/h, so this flickers in normal use.

v9 replaces the single comparison with a two-threshold dead band over the **previous**
state:

```
speed >= movementExitSpeedKmh   (3)    → moving
speed <  movementSpeedThresholdKmh (2) → stationary
otherwise                              → unchanged (hold whatever it was)
no previous state and in the band      → stationary   (the cold-start default)
```

`movementSpeedThresholdKmh` keeps its existing name, default (2) and meaning — the lower
edge. Nothing about it changes, so an admin who already tuned it is not surprised. The
device-side equivalent already exists and is already debounced (`_evaluateMovement`, 90 s
hold window, `mobile_app/lib/services/location_service.dart`); v9 is what lets the server's
answer stop disagreeing with the phone's.

#### v10 — five more config fields and seven more payload fields (**BUILT, NOT COMMITTED, NOT DEPLOYED**)

> **Corrected 2026-12-04:** 036 is now committed (`fce01e1`, 2026-11-06), as are 037 and 038.
> docs-agent has not verified which migrations production has applied. The banner below is
> the 2026-11-06 state, kept for the record.
>
> **Status, precisely.** `036_universal_distance_engine.php` is **untracked in git** — not
> committed, not on `main`, not deployed — and the `Engine`, `ConfigController`, `Present`,
> `Ctx`, `TrackingController` and `RoutesController` changes beside it are unstaged
> modifications. **Production serves v9.** 036 floors `tracking_configs.version` to 10, so
> deploying it costs the fleet exactly one full `GET /config` per device. Reported
> 2026-11-05T18:31Z, verified and merged 2026-11-06.

The universal distance engine (cycling / road / train; walking explicitly out of scope).
All additions, no removals, no shape changes. The hard rule it is built under, recorded
because it constrains every future option: **no Google Maps, no routing API, no OSRM, no
Valhalla and no road-network length may ever contribute to measured distance.** Haversine
over consecutive GPS fixes is the only distance engine; `MapMatch` / `matched.distanceKm`
stays visualisation-only and is never the headline number.

| Field | Type | Default | Meaning |
| --- | --- | --- | --- |
| `minStepMetres` | double | `15` | **The server's minimum measurement step, now a separate knob from `distanceFilterMetres`.** The two were one column doing two opposite jobs: capture wants to go *down* (10 m) so a winding track keeps its corners; measurement wants to stay *up* (15 m) so a parked phone's ~13 m drift at 15 m accuracy is never booked as travel. `0` disables the floor — a documented escape hatch. Clamped `0..500` |
| `accuracyGoodMetres` | double | `20` | Upper edge of the **good** accuracy band. Bands are good `0..accuracyGoodMetres`, moderate up to `minAccuracyMetres`, **poor** above it. There is deliberately **no** `accuracyModerateMetres`: it and `minAccuracyMetres` were the same boundary, and two columns for one fact drift until the engine's "poor" and the map's "rough" disagree about the same fix |
| `accuracyStepFactor` | double | `1.0` | Scales the measurement step by the fix's own reported error: the step is `max(minStepMetres, accuracyStepFactor * accuracy_m)`. A weak 40 m fix that moved 200 m is travel and counts; one that moved 25 m cannot be told from noise and does not. `0` restores a flat `minStepMetres` floor. Clamped `0..5` |
| `gpsGapWarningSeconds` | int | `60` | A quiet stretch longer than this is a **WARNING** gap |
| `gpsGapIncompleteSeconds` | int | `180` | A quiet stretch longer than this is an **INCOMPLETE** gap; its distance goes to `incompleteDistanceKm` and never into the headline figure |

Two new 422s, both judged on **post-write** values so moving both sides of a pair at once
succeeds: `accuracyGoodMetres <= minAccuracyMetres` and
`gpsGapIncompleteSeconds > gpsGapWarningSeconds`. Four DB `CHECK`s back them.

**Gap classification is displacement-aware, not elapsed-time-only, and that is load-bearing.**
A genuinely parked vehicle emits nothing until the device heartbeat fires at **300 s** —
past the 180 s incomplete line — so time alone would mark every lunch break and every long
customer visit as broken coverage and make `gpsCoveragePercent` meaningless. A 300 s gap
with 5 m of displacement is a parked vehicle; a 180 s gap with 5 km of displacement is a
train leaving a tunnel. The tunnel case is also why gap detection cannot live at ingest:
5 km in 3 minutes is ~100 km/h, under `maxJumpKmh` 180, so `ingest()` accepts it and would
book a straight 5 km chord.

**New payload fields.** `Session` gains `verifiedDistanceKm`, `incompleteDistanceKm`,
`gpsCoveragePercent`, `distanceAlgoVersion`; `DaySummary` gains the first three.
`distanceKm` is **untouched and still means the verified figure** — never verified +
incomplete. **That holds for v1/v2 rows only:** from v3 the headline is the client odometer,
and from v4 the higher of the two — see the v3 and v4 subsections below.

> **The three distance fields are nullable and `null` is not `0`.** It means the row
> predates the engine and no coverage was ever computed. They must render as "not
> measured", never as 0 or 100 %. `Present::nullableFloat()` exists for exactly this
> (`Present.php:132`) because `Wire::float` would substitute a default — the same
> discipline `location_fixes.heading_deg` follows in v9.

**Historical rows are frozen by `distance_algo_version`**, which defaults to `1` on
`work_sessions` / `day_routes`. A session created before 036 keeps v1 — today's code
verbatim, preserved as the private `Engine::chainDistanceV1()` — so no stored historical
distance moves and no backfill is needed. `startSession()` stamps the current version at
creation and `recompute()` never upgrades an existing v1 row. `RoutesController::livePoints()`
measures with `Engine::dayAlgoVersion()` rather than the current default, so a live read of
an old day cannot disagree with its cached row. v1 rows leave the three reporting columns
**NULL**.

**One default change with a client consequence.** `Ctx::config()`'s materialising INSERT
now writes `location_interval_seconds = 10`, `distance_filter_metres = 10`,
`min_accuracy_metres = 30` and `version = 10` explicitly (`Ctx.php:169-172`), rather than
relying on column defaults — neither driver can change an existing column's `DEFAULT`
without rewriting the table, and SQLite cannot at all. **Org rows an admin has already
tuned are untouched**, which was the requirement. **Updated 2026-12-04:** the mobile
client's pre-fetch fallbacks now read `locationIntervalSeconds 10`, `distanceFilterMetres 10`,
`maxJumpKmh 100` (`tracking_config.dart:5-15`, changed 2026-12-03). Existing org rows keep
their saved values and override these — updating them is an open admin/web-agent item.

**Not built on either side (reported as a work order, verified absent):** a transport-mode
endpoint. Mode is employee-selected metadata for analytics and drawing only — it must never
select a different distance algorithm and must never vary capture config per employee — and
`session_transport_modes` exists as a table in 036 with **nothing writing to it**. The
endpoint shape is unspecified; it needs to be designed here before either side codes it.
Also not built: `source` (`STREAM | HEARTBEAT`) on the fix wire shape. The column exists in
036 and the server needs it to tell "parked, sampling slowly" from "signal lost", but the
device does not send it — `_onHeartbeat()` still builds its fix through the same `_toLog()`
as a movement sample, so the two are indistinguishable on the wire. **036 should not deploy
ahead of that**, or gap classification falls back to displacement alone for the one case it
was added to disambiguate.

#### Algo v3 — client odometer is the headline (**BUILT**, migration 037, committed `e3fadaa` 2026-11-07; documented here 2026-12-04)

Recorded after the fact, from the code — no inbox report ever announced it. For a session
stamped `distance_algo_version >= 3` (`Engine::CLIENT_ODOMETER_ALGO`), the headline `distanceKm` is `work_sessions.client_distance_km`, written by
`measuredDistanceKm` (§3.11). While that is `NULL` (no report yet, or an old client) the
headline falls back to the fix-chain verified figure (`Engine::sessionHeadlineKm`).
v3 derives the chain exactly like v2; only the headline source changes. The day headline for
a day whose `dayAlgoVersion` (MIN across its sessions) is ≥ 3 is the **sum of the session
headlines** (`Engine::liveDayDistanceKm` and the `buildDayRoute` path). Session
objects gained **`clientDistanceKm: double|null`** (`Present::session`) — transparency only;
consumers read `distanceKm`.

#### Algo v4 — headline = max(client, verified); `isMocked`; `mockedFixCount` (**items 1–4 BUILT 2026-12-03 in-tree, NOT committed, NOT deployed; items 5–6 BUILT 2026-12-04 in-tree, NOT committed, NOT deployed**)

**Additive and non-breaking.** No field removed, no type changed, no config change.

Built (verified 2026-12-04): `Engine::DISTANCE_ALGO_VERSION = 4`,
`Engine::sessionHeadlineKm`, `Engine::MOCKED_FIX_COUNT_SQL` selected by every session read
(`TrackingController`, `RoutesController`, `DaysController` session queries),
`Present::session` → `mockedFixCount` (`Present.php:216`). Mobile: `WorkSession` /
`EmployeeDay` / `RouteTrack.mockedFixCount` and a "Fake GPS: N points" badge.

1. **Headline distance.** For sessions stamped `distance_algo_version >= 4`, the session
   headline `distanceKm` = **`max(clientDistanceKm, verifiedDistanceKm)`**.
   - `verifiedDistanceKm` is the server's fix-chain figure **with mocked fixes excluded**.
   - Reason: when the app is killed and restarts, the phone's odometer can miss distance that
     the server's stored fixes still cover; the higher figure is the better one.
   - **v1–v3 rows are never recalculated** (the existing `distance_algo_version` freeze).
   - A `null` client figure still falls back to verified (as in v3).
2. **Mocked fixes** (slot 7 / `isMocked`, §3.11) are stored and shown on the trace, but never
   count toward any distance figure. As built, **in every algo version** they are dropped
   before `chainDistance` (verified distance, GPS gap and coverage detection) and before
   stop/visit derivation (`Engine::chainDistance`, `Engine::deriveStops`). Removing them first means a mocked
   stretch between distant real fixes becomes a GPS gap: its distance goes to
   `incompleteDistanceKm` and coverage drops. A spoofed dwell cannot become a stop or a
   company visit. No historical figure moves: every pre-039 row has `is_mocked = 0`.
3. **Additive response field `mockedFixCount: int`** on session objects — everywhere
   `clientDistanceKm` / `verifiedDistanceKm` are presented today, which in code is
   `Present::session` (reached via `GET /days` sessions,
   `GET /routes?include=sessions` and the `/tracking/sessions` responses). The number of
   mocked fixes stored for the session; **`0` for old rows** (not null). Admin clients use it
   to flag fake-GPS use. `DaySummary` does not carry `clientDistanceKm` today and is not
   specified to gain `mockedFixCount`.
4. **Client behaviour, no wire change — odometer persistence.** The app saves its running
   odometer state on the device and resumes it after a process restart, instead of
   restarting from the server's last stored value. Device-only; `measuredDistanceKm`
   semantics (absolute per-session km, server keeps the max) are unchanged.

5. **Worked time excludes mocked fixes (user-approved 2026-12-04; BUILT 2026-12-04 in-tree,
   NOT committed, NOT deployed — verified by docs-agent).**
   User decision 2026-12-04: fake-GPS points stay visible on the route map, marked as fake,
   but **never count as working time**. Mocked fixes are not evidence of work: the
   evidence-bounded worked seconds — `Engine::sessionLastFixes` / `sessionWorkedSeconds`
   (§3.16) and the day `worked_seconds` (`workedDuration`) — **ignore them, in every algo
   version**. No historical figure moves, because every row before migration 039 has
   `is_mocked = 0`. Built in `Engine::sessionLastFixes` (`AND f.is_mocked = 0`), so worked
   time, the day rollup and `days:close` stamps are all bounded by the last REAL fix;
   `tools/blast-radius-worked-seconds.sql` mirrors it. Road matching (`MapMatch`, off by
   default) also skips mocked fixes. Suite `tests/tracking-mocked-trace.php`.
   - **How this reads under §3.16's rule** (docs-agent note, not a redesign): worked time is
     `started_at → last evidence`, and an interior span between two fixes counts in full. So
     excluding mocked fixes from evidence trims a **trailing** mocked stretch (always on an
     open session; on a closed one only when the tail past the last real fix exceeds
     `offlineThresholdMinutes`), and a session with only mocked fixes contributes **0**. A
     mocked stretch **between** real fixes, or **before** the first real fix, still sits inside
     `[started_at, last real fix]` and still counts. Whether to deduct those is an open
     proposal awaiting the user (board TODO, "Pending user decision 2026-12-04").
6. **Unchanged by the 2026-12-04 decision:**
   - mocked fixes still count in `pointCount` / `locationPoints` (raw stored count);
   - they stay excluded from distance and stops (item 2);
   - the live `lastFix` behaviour (`GET /days`, `GET /employees`, stream; offline status) is
     **unchanged** (confirmed by web-agent 2026-12-04); a change is an open proposal awaiting
     the user (board TODO);
   - the route trace draws them, now flagged by `GET /routes` slot 7 (§3.7).
   - Mobile admin route map: mocked points/segments drawn red dashed with hollow rings and a
     legend entry **"Fake GPS"** (built 2026-12-04). Client-only, no wire change.

Deployment: new sessions get v4 from the constant (now 4 in-tree); sessions already open at
deploy keep their stamped version. Migration 039 must run with the code deploy (§3.11).

#### Validation — clamp or 422, stated per rule

| Rule | On violation | Why |
| --- | --- | --- |
| `syncIntervalSeconds <= offlineThresholdMinutes * 60 / 2` | **`422 VALIDATION_FAILED`**, `field: "syncIntervalSeconds"` | Carried over from the v8 spec and already implemented (`ConfigController`). A device must post at least twice inside the offline window or it is flagged offline *between its own uploads*. At the default `offlineThresholdMinutes = 10` the ceiling is 300 s, which is the default. If `offlineThresholdMinutes` moves on the same write, **validate the pair together** against the post-write values. Keep the DB `CHECK (sync_interval_seconds <= offline_threshold_minutes * 30)` as the backstop. |
| `movementExitSpeedKmh >= movementSpeedThresholdKmh` | **`422 VALIDATION_FAILED`**, `field: "movementExitSpeedKmh"` | An inverted band is not a band — it would make both predicates true at once and the "hold" case unreachable. Equality is legal and simply means "no dead band", i.e. today's behaviour. Validate the pair together when either side moves. Mirrors the existing `long_stop_threshold_minutes >= stop_threshold_minutes` discipline. |
| `liveSyncIntervalSeconds < syncIntervalSeconds` | **clamp** to `syncIntervalSeconds - 1`, no error | A live interval at or above the normal one makes "live" meaningless but breaks nothing and loses no data, so it must not fail an admin's save. Clamp silently and return the corrected value — the response is the acknowledgement. |
| `liveSyncIntervalSeconds` range | **clamp** to `5..120` | Below 5 s is a battery and rate-limit hazard; above 120 s is not live. Same reasoning: clamp, do not reject. |
| `movementExitSpeedKmh` range | **clamp** to `0..50` | Out-of-range here is a typo, not an intent. |

Non-numeric input on any of the four is `422 VALIDATION_FAILED` on that field — clamping
applies to numbers out of range, never to garbage.

#### What web-agent must touch for v9

- `GET /config` serves all four fields at `version: 9`.
- `PUT /config` accepts all four on the admin **"tracking rules"** update path
  (`ConfigController::FIELDS`), with the validation above.
- Storage columns and the `tracking_config_history` mirror: `03-DATABASE-SCHEMA.md` §4.
- Seed `version = 9` at **all three** insert sites that currently seed 8 —
  `api/support/Ctx.php` (lazy insert), `database/seeds/001_bootstrap_admin.php`,
  `database/demo/seed.php` — plus the migration-time floor/bump so a device holding a v7
  (or v8) ETag re-pulls.
- `Engine::liveStatus()` uses the dead band (above) and emits `activity` (§3.14).
- **Report before shipping.** Two consumers, breaking shape change.

#### Version skew — both directions, explicitly

| Situation | Behaviour |
| --- | --- |
| **v9 client, v7 server** (today's production) | The server omits all four fields. The client resolves each to its **local default** — 300 / 20 / 3 / 15 — which is what the app already does: `Wire.config` uses `integerOr(raw, fallback)` precisely so a missing key cannot become `0` (a 0 s drain timer). It reads `version: 7`, nothing is null, nothing crashes, and the app behaves exactly as it does now. Same path already proven for `autoCloseAfterMinutes`. No fallback *to* the server is needed: the defaults are the shipped behaviour. |
| **v7 client, v9 server** | The server sends four fields the old client does not parse; unknown keys are ignored, so it keeps its hard-coded 5-min drain and 20 m filter and is unaffected. The one real consequence: **a v7 client cannot be put into live mode.** It ignores `liveUntil` and keeps draining every 300 s, so an admin watching it sees 5-minute-old fixes however many times they re-watch. That is a correctness-preserving degradation, not a break — and it is the reason the admin map must display real fix age (§3.11) rather than assume a watch worked. |
| v8 client | Does not exist. 8 was never deployed (above). |

#### Interactions that already held and still hold

**`syncBatchSize` (default 50).** If `syncIntervalSeconds` is high enough that more than
`syncBatchSize` fixes accumulate between scheduled drains, the client's existing early-flush
(`_queue.length >= syncBatchSize`) fires and uploads immediately. That is **expected, not an
error** — the interval is an upper bound on latency, the batch size a cap on request size,
and whichever binds first wins. The server must accept an early batch exactly like a timed
one. Unchanged by `liveSyncIntervalSeconds`, which only shortens the interval.

**`distanceFilterMetres` and offline detection.** A wide distance filter can suppress fixes
for minutes when an employee is parked, but it **cannot by itself starve the offline
detector**: the mobile client forces a fix into the queue every ~5 min
(`_heartbeatInterval`, `location_service.dart`) regardless of movement. So
`distanceFilterMetres` is safe to raise without touching `offlineThresholdMinutes` /
`locationUnavailableThresholdMinutes`. Do not treat a quiet distance-filtered stretch as
grounds to lower the offline threshold. That same heartbeat is what floors live-mode entry
latency at ~5 min (§3.11).

**`distanceFilterMetres` is a server-side gate too, and that couples battery to the
odometer (shipped 2026-11-05).** It was device-side only until `Engine::chainDistanceKm`
(`api/support/Engine.php:304`, v1 body at `:262`) started using it as the **minimum
step** for derived distance: a hop shorter than it contributes 0 km **and does not move the anchor**, which is
what stops a parked device booking jitter as travel while still letting a genuinely slow
walk accumulate until it clears the gate. The practical consequence for whoever turns the
knob: **widening it to save battery also coarsens the odometer.** Tight, winding or
on-foot routes measure shorter at 50 m than at 20 m, and the effect lands on
`work_sessions.distance_km`, `attendance_days.distance_km`, `day_routes.total_distance_km`
and the live route together, because all four now go through the one helper. A
non-positive value disables the gate rather than zeroing the day. Same shape, corrected
value — not a breaking change.

**Two further config fields are PLANNED and not built** — `autoCloseAfterMinutes` and
`staleCloseAfterMinutes`, with an ordering invariant against `offlineThresholdMinutes`, and
an unresolved v10-or-v11 question that decides how many fleet-wide ETag invalidations they
cost. See **§3.16** and `09-SESSION-DARK-TIME-PLAN.md`. Nothing about them is servable
today; `autoCloseAfterMinutes` in particular is a client constant the server has never sent.

### 3.13 Notifications

```
GET   /notifications?unreadOnly=&updatedSince=&limit=&cursor=
PATCH /notifications/{id}            {"read": true}
POST  /notifications/read-all
```

Badge count comes from `/bootstrap` at launch and from `limit=0&unreadOnly=true`
afterwards; push delivers the increments.

### 3.14 `activity` — one derived enum the map maps 1:1 to an icon

> **BUILT AND DEPLOYED.** `Engine::activity()` implements the eight-row precedence
> table below verbatim, and it shipped with config **v9**, applied on production
> **2026-11-04T18:20:03Z** (`migrated 031_tracking_config_v9`, deploy-server.yml run
> 41886059371). The header here said "Specced 2026-11-04, not built" until
> **2026-11-06**, by which point it had been live for two days — the same class of
> stale banner `04-ADMIN-PANEL-SPEC.md` carried. The client half shipped in mobile
> **0.1.5+6** and is carried forward in 0.1.6/0.1.7.
>
> One thing in §3.4 is still **not** built and is tracked on the board: the key
> collision in `DaysController`, where `activity` carries this string enum at `:53`
> and is then overwritten by the activity-**event array** at `:114` under
> `?include=activity`. The rename (`activityState`) is open.

Added to **four** payloads, all of them read paths:

| Payload | Where |
| --- | --- |
| `liveStatus` | `Engine::liveStatus()` return, surfaced via `include=liveStatus` (§3.3) |
| `teamMember` | **`Present::teamMember()`** — this is the one the Flutter admin actually polls (§1.6) |
| day view | `GET /days/{subject}` (§3.4) |
| SSE `member.status` | `StreamController` — kept consistent, but it has no client (§1.6) |

```
activity: moving | stopped | idle | location_unavailable | offline | paused | ended | not_started
```

#### It is derived, additive and read-time only

- **Additive.** `status` (`WorkStatus`), `movement` (`MovementStatus`) and `locationHealth`
  (`LocationHealth`) keep their current names, values and meanings, and keep being sent.
  Nothing that reads them today changes. `activity` sits beside them.
- **Derived.** There is no `activity` column, no `activity` enum type in the database, and
  nothing writes it. It is a **pure function** of state that already exists.
- **Read-time only.** Thresholds are applied when the response is built and **never rewrite
  stored fixes** — board rule 2, unchanged. Retuning `offlineThresholdMinutes` reclassifies
  every past and present response on the next read and touches no row.

It exists for one reason: the live map needs **one** value to pick **one** icon. Without it
the client has to combine three enums plus two timestamps plus an open-stop lookup to decide
what to draw, which means that logic gets written twice — once in Dart and once in whatever
reads the API next — and the two copies drift. `activity` collapses it into the response,
once, on the side that owns the thresholds.

#### Inputs it reads

Exactly these, and nothing else:

| Input | Source |
| --- | --- |
| today's sessions for the employee | `work_sessions (employee_id, work_date)` |
| the open session, if any | `open_sessions` partial index (`ended_at IS NULL`) |
| last fix `received_at` and `recorded_at` | `location_fixes`, last row for the day |
| `locationHealth` | `device_health.location_health` |
| open stop, if any | `stop_records` via the `open_stops` partial index (`departure IS NULL`) |
| last fix `speed_kmh` + previous `movement` | for the dead band |
| `dayState` | `day_closeouts` (§3.4) |
| thresholds | `tracking_configs` — `offlineThresholdMinutes`, `locationUnavailableThresholdMinutes`, `movementSpeedThresholdKmh`, `movementExitSpeedKmh` |

Every one of those is already loaded by `Engine::liveStatus()` or sits one partial-index
lookup away. `activity` adds **no new query** beyond what the open-stop lookup already costs
the dashboard (`openStopDuration` is already presented, so that row is already fetched).

#### Derivation, in precedence order

First match wins. Evaluate top to bottom — the order is the specification, not a hint.

| # | Condition | `activity` |
| --- | --- | --- |
| 1 | **No session today** (no rows for the work date) | `not_started` |
| 2 | Open session **and** `locationHealth` ∈ (`service_disabled`, `permission_denied`, `permission_denied_forever`, `background_denied`) | `location_unavailable` |
| 3 | Open session **and** last fix **`received_at`** older than `offlineThresholdMinutes` | `offline` |
| 4 | Open session **and** last fix **`recorded_at`** older than `locationUnavailableThresholdMinutes` | `location_unavailable` |
| 5 | Open session **and** an **open `stop_records` row** (`departure IS NULL`) | `stopped` |
| 6 | Open session **and** movement is `moving` under the §3.12 dead band | `moving` |
| 7 | Open session **and** stationary, but no open stop yet | `idle` |
| 8 | **No** open session, sessions exist — `dayState = open` | `paused` |
| 8b | **No** open session, sessions exist — `dayState` closed (`closedByEmployee`/`closedBySystem`) | `ended` |

Notes on the order, because each position is a decision:

- **2 before 3.** A device with permission revoked is not "offline" — we know exactly why
  it is silent, and the admin's action is different (call the employee about permissions,
  not about network). A known cause beats an inferred one.
- **3 before 4.** `received_at` (server clock) before `recorded_at` (device clock). If
  nothing has *arrived*, that is `offline` — a network statement. If batches are arriving
  but the fixes inside them are stale, the radio works and the GPS does not, which is
  `location_unavailable`. The two timestamps distinguish a dead network from a dead GPS, and
  that is why both exist on `location_fixes`.
- **5 before 6/7.** An open stop is the authoritative answer about a standing employee, and
  it already carries dwell time.
- **6 and 7 are the same branch.** Both mean "moving around under GPS, not settled at a
  stop"; the dead band is the only thing separating them.
- **8 vs 8b.** Between sessions the day is `paused`; once closed out it is `ended`. The
  existing `dayState` already distinguishes these, so `activity` must not invent a third
  reading. A reopened day goes back to `paused`.

#### Rule 5 gets stop hysteresis for free

Rule 5 reads the **existing** `stop_records` table through the **existing** `open_stops`
partial index. Those rows are only created once a fix cluster has persisted for
`stopThresholdMinutes` within `stopRadiusMetres` — so **dwell time is already encoded in the
row's existence**. (Cluster membership is tested against the run's **running centroid**, not
its immutable first fix — `Engine::clusterStops`, reworked 2026-11-09; ordinary stationary
jitter drifting past the first-fix radius used to shatter a long stop into sub-threshold
fragments that were dropped at the `stopThresholdMinutes` gate. Derived-behaviour change
only — no wire-shape change, `reconcileStops()` keys unchanged.) Rule 5 therefore inherits stop hysteresis with **no new dwell tracking,
no new timer, no new state**: a brief pause at a traffic light never opens a stop row and so
never reads `stopped`, while a genuine 10-minute halt does. Do not add a parallel dwell
mechanism for `activity`; if the stop rules need tuning, tune `stopThresholdMinutes` and
every consumer moves together.

Together with the §3.12 dead band on rule 6, that gives both halves of the flicker fix:
speed noise is damped by the dead band, and short halts are damped by the stop threshold.

#### Mapping (informative, not contract)

The client owns its icons; this is only here so the enum's purpose is unambiguous.
`moving` → vehicle icon rotated by `headingDeg` (§3.11) when non-null, unrotated when null ·
`stopped` → pin with dwell duration · `idle` → hollow dot · `location_unavailable` → grey
marker with a GPS-off badge · `offline` → grey marker with last-seen age · `paused` → marker
at last fix, muted · `ended` → day-summary marker · `not_started` → not on the map.

---

### 3.15 Website-only admin surface — **listed, not specified**

`website/api/` has two consumers, and this document describes one of them. Everything in
§1–§3.14 and §4 is the **mobile contract**: shapes the Flutter app codes against, where a
change is breaking and has to be reported before it ships. The PHP admin panel calls a
second set of routes on the same base path that no `mobile_app/` repository touches —
app releases, dealer locations, content/posts/settings, warranty, account deletion,
message delivery, and since 2026-11-05 messaging configuration and webhook events.

They are listed here for one reason: so that reading this file cannot leave anyone
believing `/api/v1` is only what §3 describes. **The rules above are not claimed over
them** — not one-shape-per-endpoint, not the `include`/`subject` conventions, not the
three standing rules. Shapes live in the controllers and in `website/docs/`.

Added 2026-11-05 (on `main`, **not deployed**; requires migrations 032–035 and an
`APP_KEY` — see `03` §14). All admin-authenticated except where noted:

| Route | Notes |
| --- | --- |
| `GET` · `PUT /admin/messaging/config` | provider registry + per-event delivery chains. **No secret field is ever returned** — a stored credential reads back as a hint only |
| `POST /admin/messaging/secrets/{provider}/rotate` | |
| `POST /admin/messaging/test` | test sends are flagged `is_test` and filterable, so they never pollute real delivery stats |
| `GET /admin/webhook-events` · `GET /admin/webhook-events/{id}` | inbound callback log, refusals included |
| `POST /admin/webhook-events/{id}/replay` | verified-but-matched-nothing calls only; idempotent via each handler's status-rank guard |
| `POST /admin/message-delivery/{channel}/{id}/code` | reveals a **live** OTP to an admin; off by default, audited per reveal, rate-capped. The code is never in a listing payload |
| `POST /whatsapp/webhook/msg91` | **public**, token-authenticated (`X-WA-Webhook-Token`) |

Two existing behaviours widened, both additive:

- `GET /admin/message-delivery` accepts `channel=email` and `tests=only|exclude`, and its
  rows carry `attempt_group`, `chain_position`, `is_test` and `canReveal`.
- `POST /warranty/otp/send` accepts an optional `email`. Absent or malformed → empty, and
  the chain's email step is skipped rather than failing. **This one is public**, reached by
  the two warranty forms, not by the app.

Nothing the Flutter app reads changed shape in any of this.

---

### 3.16 Session and dark-time accounting — **item 3 BUILT NOT DEPLOYED, items 1–2 PLANNED**

> **Nothing in this section is servable today, but item 3 is written.** Items (1) and (2)
> below are PLANNED — no column, field or value for them exists in `website/` or in any
> released mobile build. Item **(3)** — Phase 1, the worked-time arithmetic — is
> **code-complete in the working tree with a green suite, not committed, not deployed**, so
> the values it corrects have not moved on the wire yet. It never had a shape to change.
>
> Full record, with the defects, the ten gaps and the reasoning: **`09-SESSION-DARK-TIME-PLAN.md`**.
> Added 2026-11-06; item 3's status corrected the same day when Phase 1's report was
> verified and drained.

The rule the whole design rests on: **`ended_at` is the last moment we have evidence for —
never the clock at the moment of detection.** And its corollary, which is the half that
decides the arithmetic: **an interior dark gap, bracketed by fixes on both sides, counts as
worked time; a trailing dark tail that no fix ever follows does not.** Dark time is only
"worked" when it sits between two known-good fixes.

Three contract items, in the phase order they would land in.

**(1) PLANNED — two new `TrackingConfig` fields (Phase 2).** Both plain scalars on the
existing object, same `ETag` / `If-None-Match` / `304` path as every other field, no new
endpoint and no new envelope — exactly as §3.12's four were.

| Field | Type | Default | Meaning |
| --- | --- | --- | --- |
| `autoCloseAfterMinutes` | int | `30` | Client auto-pause threshold. **It already exists as a client constant** (`mobile_app/lib/core/config/tracking_config.dart:19`) and is served by nobody: it is absent from `ConfigController::FIELDS` and has no column, so every device falls back to its hard-coded 30 and client and server cannot agree on one number. This is the open "config-defaults migration" task on the board |
| `staleCloseAfterMinutes` | int | > `autoCloseAfterMinutes` | Threshold for the PLANNED server-side stale-session watchdog (item 2). Strictly greater than the client's, so a device that is still alive always closes its own session first and the server's sweep stays a backstop rather than a competitor |

Ordering invariant, which is the part that must not be left as a convention:

```
staleCloseAfterMinutes > autoCloseAfterMinutes > offlineThresholdMinutes
```

Enforced as a **`422 VALIDATION_FAILED` on the offending field**, judged against
**post-write** values through the existing `$effective()` closure, exactly as
`syncIntervalSeconds <= offlineThresholdMinutes * 60 / 2` already is (§3.12's validation
table) — plus a **DB `CHECK` as the backstop**, the same discipline
`CHECK (sync_interval_seconds <= offline_threshold_minutes * 30)` follows today.

**Version: unresolved, and consequential.** Config is at **v10** in the working tree
(`036_universal_distance_engine.php` floors `version` to 10) — **untracked in git, not on
`main`, not deployed; production serves v9.** These two fields either fold into that
unshipped v10 or land as a v11. `version` backs the ETag, so each bump costs the fleet
exactly one full `GET /config` per device: folding into v10 is free, v11 is a second
fleet-wide re-pull plus a window where a device sees v10 without `autoCloseAfterMinutes`
and keeps today's bug. The decision point is a production `db:sync` reporting
`migrated 036_universal_distance_engine` — after that the ledger keys on the filename and a
retarget is **silently skipped**, the same trap §3.12 documents for v8 → v9. See
`09` §7.1.

**(2) PLANNED — `end_reason`, carrying a new `stale_provisional` value (Phase 3).**

**This is a new field on a new column, not a new value on an existing enum.** There is no
`end_reason` anywhere on the server today — no column on `work_sessions`, no key in
`Present::session()`, zero occurrences across `website/api/` and all 36 migrations. The Dart
`SessionEndReason { manual, pause, auto }` is **client-local and never round-trips**:
`PATCH /tracking/sessions/{id}` validates `reason ∈ {pause, end}` and then never uses the
value, so `pause` and `end` do the identical thing and the server cannot tell an automatic
close from a human one. That is the evidence anyone would want in an hours dispute.

```
end_reason: manual | pause | auto | stale_provisional        # PLANNED
```

`stale_provisional` means "closed because nothing arrived, not because anyone said so", and
it is a **permission marker, not a label**: only a `stale_provisional` session may be
reopened and extended by a late batch. A session an employee closed is a declaration and
must never be silently reopened. The server cannot distinguish "offline but still queuing
fixes locally" from "dead" — which is why the client's own watchdog requires GPS-unusable
**and** offline — so the server's close has to be reversible: reopen, extend,
`Engine::recompute`. Safe because `UNIQUE (employee_id, client_id)` already makes fix replay
idempotent and `recompute` is already idempotent.

Also PLANNED for Phase 4 and **needing no API change**: the client stamping last-evidence
time rather than the detection moment. `PATCH /tracking/sessions/{id}` already accepts and
honours `endedAt`; the client currently sends `_now` into it from the auto-pause path. The
wire is already capable of the correct behaviour.

**(3) BUILT 2026-11-06, NOT DEPLOYED — Phase 1 changes `worked_seconds` VALUES without
changing the wire shape.**

> **2026-12-04, built in-tree, not deployed:** mocked fixes (`is_mocked = 1`) are **not evidence**.
> `sessionLastFixes` / `sessionWorkedSeconds` ignore them in every algo version — §3.12 v4
> item 5. Line numbers below are the 2026-11-06 ones and have since moved; find the
> functions by name. `CloseDaysCommand` also stamps from
> `sessionLastFixes`, so auto-close `ended_at` and the stop/visit/closeout caps follow the
> same rule.

Implemented in `Engine::sessionWorkedSeconds()` (`api/support/Engine.php:852`), summed by
`rollupDay()` (`:895-913`), with `CloseDaysCommand` stamping last evidence per session
(`core/Console/CloseDaysCommand.php:217`). Suites:
`website/tests/session-worked-time.php` and `website/tests/worked-time-blast-radius.php`.
**Working tree only — the two implementation files are unstaged and the three new files are
untracked, so production still serves the old arithmetic.** Verified by `docs-agent`
2026-11-06: both suites pass, every PHP suite in `website/tests/` exits 0, and the revert
experiment fails 20 assertions against pre-fix behaviour while leaving the interior-gap and
599/600 s boundary cases untouched.

**One read dependency is new and is not visible on the wire:** `rollupDay()` now reads
`Ctx::config()` for `offline_threshold_minutes` (`Engine.php:904`). Always satisfied in
production; it fatals against a partial schema or an org with no `tracking_configs` row,
which is what it changed in `tests/account-deletion.php`.

Same field, same type, same key, every payload that carries it unchanged. What changes is
the number: worked time becomes `started_at → last evidence` instead of
`started_at → ended_at ?? now`, so an open session stops accruing against the clock and a
force-closed day stops being stamped at a flat local `23:59:59`.

**Same shape, corrected value — not breaking.** Identical framing to the derived-distance
gates (§3.12), and the same consequence: a day whose device went dark and never came back
will report **fewer** hours, and any test, export or copy asserting that hours keep growing
while a phone is dead was asserting the bug. Two further things follow, and they are not the
same thing: the `rollupDay` half takes effect **immediately on deploy** (`recompute()` runs
on every accepted batch), while the midnight stamping is **latent until the `days:close`
cron is installed on production**, which it is not. And neither is retroactive — a closed
historical day keeps the figure it was written with until something recomputes it, exactly
as the distance gates are not retroactive.

**Two things about item 3 that a consumer should know before the deploy.** First, an
**open** session now caps at its last fix with **no threshold grace**, so a healthy
in-progress day reports worked time up to one `syncIntervalSeconds` (300 s) behind wall
clock, sawtoothing back on each accepted batch. A closed session is treated differently —
its declared `ended_at` stands unless the tail from the last fix exceeds
`offlineThresholdMinutes`. That asymmetry is deliberate but **unresolved as a product
decision**: correct for a timesheet, potentially reads as a stalled clock on a live roster.
See `09` §7.4; the user has not ruled on it. Second, the **blast radius on historical days
has not been measured** — nobody has counted how many stored `attendance_days` rows move or
flip `present` → `partial`. The user asked for that number before deploying; the deliverable
is the read-only `website/tools/blast-radius-worked-seconds.sql`, which only the user can run
(no prod access from the repo, and the local database has 0 rows in every tracking table).

**One cache header is now unsound and is the only place this reaches the wire.**
`GET /attendance` sends `Cache-Control: private, max-age=86400` for any window ending before
today, on the stated premise that such a window "can no longer change"
(`AttendanceController::cache()`). Phase 1 falsifies the premise: a past day's `status` can
move, and because the fix is non-retroactive it moves at an arbitrary later moment. A client
can show a stale attendance verdict for up to 24 h. **`GET /days` and `GET /statistics` send
no cache header and are unaffected.** Needs a ruling before deploy — leave it, drop to
`no-store` for past windows while a backfill runs, or replace `max-age` with an ETag over
the covered rollup rows. See `09` §7.5.

**What Phase 1 does NOT move, which is the reassuring half:** `endTime` and `joiningTime`
are the declaration and are untouched, `day_closeouts` never snapshotted worked time (it
freezes `measured_distance_km` and `measured_visits` only), so **no signed declaration is
contradicted** — unlike the distance backfill. The visible consequence is that a day can
read "joined 09:00, ended 18:00" with 3.5 h worked; honest, and unexplained on every screen
that shows both.

---

## 4. What this collapses

| Repository method | Endpoint |
| --- | --- |
| `EmployeeRepository.profile()` | `GET /me` (or `/bootstrap`) |
| `.home()` | `GET /days/me` |
| `.activity({date})` | `GET /days/me?include=activity` |
| `.reports({date})` | `GET /reports?subject=me` |
| `.reportById(id)` | `GET /reports/{id}` |
| `.attendance({month})` | `GET /attendance?subject=me&month=` |
| `.attendanceForDate(date)` | `GET /attendance?subject=me&from=&to=` |
| `.statistics({range,from,to})` | `GET /statistics?subject=me` |
| `.companies()` | `GET /companies` |
| `.products({category,query})` | `GET /products` |
| `.productById(id)` | `GET /products/{id}` |
| `.notifications()` | `GET /notifications` |
| `.markNotificationRead(id)` | `PATCH /notifications/{id}` |
| `.markAllNotificationsRead()` | `POST /notifications/read-all` |
| `.submitReport(draft)` | `POST /reports` |
| `AdminRepository.profile()` | `GET /me` |
| `.overview({date})` | `GET /employees?include=liveStatus,summary` → `meta.totals` |
| `.team({query,status})` | `GET /employees` |
| `.memberById(id)` | `GET /employees/{id}?include=liveStatus,summary` |
| `.employeeDay({id,date})` | `GET /days/{id}` |
| `.route({id,date})` | `GET /routes?subject={id}` |
| `.teamRoutes({date,ids})` | `GET /routes?subject=team` |
| `.employeeAttendance({id,month})` | `GET /attendance?subject={id}` |
| `.employeeReports(id,{date})` | `GET /reports?subject={id}` |
| `.teamAttendance({month})` | `GET /attendance?subject=team&format=grid` |
| `.teamStatistics({range})` | `GET /statistics?subject=team` |
| `.inbox({decision,employeeId,date,query})` | `GET /reports?subject=all&include=employee,review` |
| `.inboxItem(reportId)` | `GET /reports/{id}?include=employee,review` |
| `.reviewReport({id,decision,note})` | `POST /reports/{id}/review` |
| `.pendingReviewCount()` | `GET /reports?decision=pending&limit=0` |
| `.products()` / `.productById()` | `GET /products` (role widens visibility) |
| `.delistedProductIds()` | — folded into `Product.active` |
| `.saveProduct(draft)` | `POST /products` · `PATCH /products/{id}` |
| `.setProductActive(id,active)` | `PATCH /products/{id}` |
| `.saveEmployee(draft)` | `POST /employees` · `PATCH /employees/{id}` |
| `.setEmployeeActive(id,active)` | `PATCH /employees/{id}` |
| `.config()` / `.saveConfig()` | `GET /config` · `PUT /config` |
| *(not in either repository)* | `POST /auth/*`, `POST /tracking/*`, `POST /reports/{id}/images`, `GET /me/preferences`, `GET /bootstrap`, `GET /stream` |

**39 repository methods collapse onto 17 paths.** A further 12 paths cover what no mock
ever needed — auth, the location ingest write path, image upload, preferences, bootstrap
and the SSE stream — for 29 total.

The four heaviest screens each render from a single request: Home is `GET /days/me`, the
dashboard is `GET /employees?include=liveStatus,summary`, the review inbox is
`GET /reports?subject=all`, the admin day view is `GET /days/{id}`.

---

## 5. Repository seam — what actually changes in the app

`EmployeeRepository` and `AdminRepository` stay exactly as they are. An HTTP
implementation maps method → route using the table above; no widget changes, which is the
whole point of the seam. Two notes for whoever writes it:

1. `delistedProductIds()` becomes `products.where(!active).map(id).toSet()` computed in the
   HTTP repository, so the interface does not have to change on day one. Drop the method in
   a later pass.
2. `attendanceForDate()` should hit the same cached month the calendar already pulled
   rather than issuing a request — it is a lookup, not a fetch.
