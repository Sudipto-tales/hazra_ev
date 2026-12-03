<?php

/**
 * Fills the road-matched geometry cache.
 *
 * `GET /routes` for a single employee matches a miss inline; the team map
 * (`subject=team`) serves the cache only and never calls the matcher. So this
 * command is what keeps the team map snapped, and it is meant to run from cron.
 *
 *   php vayu match                       last 7 days, every employee
 *   php vayu match --days=30             wider window
 *   php vayu match --date=2026-08-19     one day
 *   php vayu match --employee=<id>       one employee
 *   php vayu match --force               re-match days already cached
 *   php vayu match --limit=40            match at most 40 days this run
 *   php vayu match --max-seconds=240     start no new day after 240 s
 *   php vayu match --check               print the effective config and probe the matcher
 *
 * **Idempotent.** Days whose cached geometry is still fresh (same point
 * count, engine and profile) are filtered out in SQL before anything is
 * counted, so re-running costs nothing and `--limit` only ever counts days that
 * actually need a matcher call. Each day is matched at most once until its
 * trace changes.
 *
 * **Bounded, for shared-hosting cron.** `--limit` caps the batch,
 * `--max-seconds` stops starting new days once the budget is spent (a day
 * already in flight finishes: at most chunks × MATCH_TIMEOUT_SECONDS), a 429
 * from the matcher ends the run at once, and a lock file makes an overlapping
 * run exit immediately instead of doubling the request rate.
 *
 * A day that fails for a transient reason (network, 429, 5xx) is not cached
 * and is picked up by the next run. A day the gates reject on every segment is
 * not cached either, so it is retried each run while it is inside the window;
 * `--days` bounds that cost.
 */
class MatchCommand
{
    private string $baseDir;
    private array $framework;

    public function __construct(string $baseDir, array $framework)
    {
        $this->baseDir = $baseDir;
        $this->framework = $framework;
    }

    public function run(array $args): void
    {
        global $pdo;

        require_once $this->baseDir . '/api/support/Wire.php';
        require_once $this->baseDir . '/api/support/Geo.php';
        require_once $this->baseDir . '/api/support/Polyline.php';
        require_once $this->baseDir . '/api/support/MapMatch.php';

        // Checked before the database is touched: matching is off by default,
        // and a cron entry left in place must exit 0 quietly rather than fail
        // (or fail on a DB hiccup) every run.
        if (!MapMatch::enabled() && !in_array('--check', $args, true)) {
            echo PHP_EOL . "  \033[33mRoad matching disabled\033[0m (MATCH_ENABLED is not true) — nothing to do; routes are drawn from the raw trace." . PHP_EOL . PHP_EOL;
            exit(0);
        }

        require_once $this->baseDir . '/config/db.php';

        if (!isset($pdo)) {
            echo PHP_EOL . "  \033[31mNo PDO connection.\033[0m" . PHP_EOL . PHP_EOL;
            exit(1);
        }

        $force = in_array('--force', $args, true);
        $days  = max(1, (int) ($this->option($args, 'days') ?? 7));
        $date  = $this->option($args, 'date');
        $employee = $this->option($args, 'employee');
        $limit = max(0, (int) ($this->option($args, 'limit') ?? 0));
        $maxSeconds = max(0, (int) ($this->option($args, 'max-seconds') ?? 0));

        echo PHP_EOL;

        if (in_array('--check', $args, true)) {
            $this->check();
            return;
        }

        $lock = $this->lock();
        if ($lock === null) {
            echo "  \033[33manother match run is in progress\033[0m — exiting." . PHP_EOL . PHP_EOL;
            exit(0);
        }

        $started = microtime(true);

        echo "  \033[1mMatching\033[0m \033[2m" . MapMatch::engine() . ' · ' . MapMatch::profile() . "\033[0m" . PHP_EOL;

        $rows = $this->pending($force, $days, $date, $employee, $limit);

        if (!$rows) {
            echo "  \033[2mnothing to match — every day in range is cached\033[0m" . PHP_EOL . PHP_EOL;
            return;
        }

        $ok = 0;
        $failed = 0;
        $stopped = null;

        foreach ($rows as $row) {
            if ($maxSeconds > 0 && (microtime(true) - $started) >= $maxSeconds) {
                $stopped = "time budget of {$maxSeconds}s spent";
                break;
            }

            $result = MapMatch::forDay($row['employee_id'], $row['work_date'], $force);

            if ($result === null) {
                $failed++;
                printf(
                    "  \033[31mfailed\033[0m   %s  %s  \033[2m%s\033[0m\n",
                    $row['work_date'],
                    $row['employee_id'],
                    MapMatch::redact((string) (MapMatch::lastError() ?? 'no matchable segment')),
                );

                if (MapMatch::lastStatus() === 429) {
                    $stopped = 'matcher rate limit (HTTP 429)';
                    break;
                }
                continue;
            }

            $ok++;
            printf(
                "  \033[32m%-8s\033[0m %s  %s  \033[2mconf %.2f · %.1f km drawn\033[0m\n",
                $result['status'],
                $row['work_date'],
                $row['employee_id'],
                $result['confidence'],
                $result['distanceKm'],
            );
        }

        echo PHP_EOL . "  \033[1m{$ok}\033[0m matched, \033[1m{$failed}\033[0m unmatched";
        if ($stopped !== null) {
            echo ", \033[33mstopped early: {$stopped}\033[0m";
        }
        printf(" \033[2m(%.1fs)\033[0m", microtime(true) - $started);
        echo PHP_EOL . PHP_EOL;
    }

    /**
     * Days with a drawn route and no fresh cached geometry. Driven off
     * day_routes, not location_fixes: a day with no drawn route has nothing to
     * match, and this keeps the scan off the fix table. The freshness test is
     * the same one MapMatch::forDay applies, so a day filtered here would have
     * been served from cache there.
     *
     * @return array<int, array{employee_id: string, work_date: string}>
     */
    private function pending(bool $force, int $days, ?string $date, ?string $employee, int $limit): array
    {
        $sql = "SELECT d.employee_id, d.work_date
                  FROM day_routes d
             LEFT JOIN route_geometry g
                    ON g.employee_id = d.employee_id AND g.work_date = d.work_date
                 WHERE d.point_count >= 2";
        $params = [];

        if (!$force) {
            $sql .= " AND (g.employee_id IS NULL
                           OR g.source_point_count <> d.point_count
                           OR g.engine <> ?
                           OR g.profile <> ?)";
            $params[] = MapMatch::engine();
            $params[] = MapMatch::profile();
        }

        if ($date !== null) {
            $sql .= " AND d.work_date = ?";
            $params[] = $date;
        } else {
            // Today is excluded: its trace is still being written, so a cached
            // match would be stale by the next batch.
            $sql .= " AND d.work_date < ? AND d.work_date >= ?";
            $params[] = date('Y-m-d');
            $params[] = date('Y-m-d', strtotime("-{$days} days"));
        }

        if ($employee !== null) {
            $sql .= " AND d.employee_id = ?";
            $params[] = $employee;
        }

        // Newest first: yesterday is the day an admin is most likely to open.
        $sql .= " ORDER BY d.work_date DESC, d.employee_id";

        if ($limit > 0) {
            $sql .= " LIMIT " . $limit;
        }

        return db_fetch_all($sql, $params) ?: [];
    }

    /** `--check`: the effective config (token shown only as set/unset) and one probe. */
    private function check(): void
    {
        $config = MapMatch::describe();

        echo "  \033[1mRoad matching\033[0m" . PHP_EOL;
        foreach ($config as $key => $value) {
            if (is_bool($value)) {
                $value = $value ? 'yes' : 'no';
            }
            printf("    %-15s %s\n", $key, MapMatch::redact((string) $value));
        }

        if (!$config['enabled']) {
            echo PHP_EOL . "  \033[33mRoad matching disabled\033[0m (MATCH_ENABLED is not true) — not probing." . PHP_EOL . PHP_EOL;
            return;
        }

        if ($config['engine'] === MapMatch::ENGINE_MAPBOX && !$config['tokenSet']) {
            echo PHP_EOL . "  \033[31mMATCH_ACCESS_TOKEN is not set\033[0m — Mapbox will answer 401." . PHP_EOL . PHP_EOL;
            exit(1);
        }

        $probe = MapMatch::probe();
        echo PHP_EOL . ($probe['ok'] ? "  \033[32mreachable\033[0m  " : "  \033[31munreachable\033[0m  ")
            . MapMatch::redact($probe['detail']) . PHP_EOL . PHP_EOL;

        if (!$probe['ok']) {
            exit(1);
        }
    }

    /**
     * Non-blocking exclusive lock, held until the process exits. Keyed on the
     * install path so two sites on one shared host do not block each other.
     *
     * @return resource|null
     */
    private function lock()
    {
        $path = rtrim(sys_get_temp_dir(), '/') . '/vayu-match-' . md5($this->baseDir) . '.lock';
        $handle = @fopen($path, 'c');

        if ($handle === false) {
            // No writable temp dir: run unlocked rather than not at all.
            return fopen('php://memory', 'r');
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }

        // Kept referenced for the life of the run so the lock is not released.
        $GLOBALS['__vayu_match_lock'] = $handle;

        return $handle;
    }

    private function option(array $args, string $name): ?string
    {
        foreach ($args as $arg) {
            if (str_starts_with($arg, "--{$name}=")) {
                return substr($arg, strlen($name) + 3);
            }
        }

        return null;
    }
}
