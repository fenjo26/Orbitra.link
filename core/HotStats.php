<?php
// core/HotStats.php
//
// Hourly rollup of RECENT clicks, for reports on big databases.
//
// The frozen rollup (core/stats_freeze.php) only covers hours past the raw
// retention window, so "last 7 days" still read every click: 17 million rows on
// a tracker with 2.5M clicks a day. Recent hours cannot simply be frozen,
// because their clicks still change: the visitor reaches the offer later, ad
// spend is imported, the browser check marks a bot.
//
// So this rollup is a cache that knows when it is wrong:
//
//   stats_hot_hours  one row per closed hour. state 1 = the rollup rows of the
//                    hour are exact; anything else = read its clicks.
//   stats_hot_place, stats_hot_device
//                    the click-side counters of the hour, per bucket.
//
// Triggers on `clicks` set an hour back to 0 in the same transaction that
// changes a click of it. A report is ONE statement (one snapshot) that reads
// ready hours from the rollup and every other hour from the clicks, so it
// always equals the all-raw report; a stale hour costs time, not correctness.
//
//   stats_hot_clicks the clicks of closed hours that have a conversion, real
//                    revenue or a PWA screen: just their dimensions.
//
// Conversions, real revenue and PWA screens are never rolled up: they are few,
// arrive for days, and are read live. stats_hot_clicks is what they join:
// finding each one's click in the clicks table itself would be a random read
// of a table many times larger than the memory.
//
// Nothing of this exists on a small tracker: the tables and triggers appear
// when the last week holds ORBITRA_HOT_MIN_CLICKS clicks (setting
// stats_hot_rollup = auto; 'on' / 'off' force it). Raw clicks, retention and
// the freeze watermark are not touched.

const ORBITRA_HOT_TABLES = ['stats_hot_hours', 'stats_hot_place', 'stats_hot_device', 'stats_hot_clicks'];
const ORBITRA_HOT_VERSION = 'v1';          // bump when a metric or a key changes
const ORBITRA_HOT_MIN_CLICKS = 300000;     // in 7 days: switches itself on
const ORBITRA_HOT_KEEP_CLICKS = 100000;    // in 7 days: below this, off again
const ORBITRA_HOT_SETTLE_SECONDS = 900;    // an hour is rolled up this long after it closed
const ORBITRA_HOT_COOLDOWN_SECONDS = 300;  // ...and again no sooner than this

if (!function_exists('orbitraHotEnabled')) {

    /** Rollup key columns: the clicks columns themselves, NULLs kept, so report expressions run on them unchanged. */
    function orbitraHotKeys(string $table): array
    {
        return $table === 'stats_hot_device'
            ? ['campaign_id', 'device_type', 'os', 'browser', 'is_safe_page']
            : ['campaign_id', 'stream_id', 'offer_id', 'landing_id', 'source_id', 'country', 'country_code', 'is_safe_page'];
    }

    /** Click-side counters: the freeze's own expressions; money unrounded. */
    function orbitraHotMetrics(): array
    {
        require_once __DIR__ . '/stats_freeze.php';
        $metrics = orbitraStatsFreezeClickMetrics();
        unset($metrics['pwa_screen_views'], $metrics['cost_micro'], $metrics['fee_micro']);
        $metrics['cost'] = 'COALESCE(SUM(cl.cost), 0)';
        $metrics['fee'] = 'COALESCE(SUM(cl.fee), 0)';
        $metrics['last_click'] = "COALESCE(MAX(cl.created_at), '')";
        return $metrics;
    }

    /** Every clicks column a counter or a key is computed from. */
    function orbitraHotWatchedColumns(): array
    {
        $columns = ['created_at' => true];
        foreach (array_merge(orbitraHotKeys('stats_hot_place'), orbitraHotKeys('stats_hot_device')) as $key) {
            $columns[$key] = true;
        }
        foreach (orbitraHotMetrics() as $expr) {
            preg_match_all('/\bcl\.(\w+)/', $expr, $m);
            foreach ($m[1] as $column) {
                $columns[$column] = true;
            }
        }
        // is_conversion changes with every conversion, for days: its counter is
        // kept exact by hot_clicks_conv instead of invalidating the hour.
        unset($columns['id'], $columns['is_conversion']);
        return array_keys($columns);
    }

    /** What a report part over single clicks may ask of stats_hot_clicks. */
    function orbitraHotClickColumns(): array
    {
        return array_values(array_unique(array_merge(['id', 'created_at', 'popup_clicked'],
            orbitraHotKeys('stats_hot_place'), orbitraHotKeys('stats_hot_device'))));
    }

    /**
     * 1 when a click time is a real 'Y-m-d H:i:s', else 0 (also for NULL). Only
     * then do "the hour it sorts into" and "the hour it means" agree.
     */
    function orbitraHotCanonicalSql(string $column): string
    {
        return "COALESCE($column = strftime('%Y-%m-%d %H:%M:%S', $column), 0)";
    }

    /** @return array<string,string> trigger name => DDL */
    function orbitraHotTriggers(): array
    {
        // state != 0 keeps a bulk change cheap: the first click of an hour
        // writes, the rest only look. A created_at in another format cannot be
        // placed in an hour, so it invalidates all of them (written as a key
        // range: for a normal date it must not walk the hours on every click).
        $stale = static fn(string $row): string => "UPDATE stats_hot_hours SET state = 0
                WHERE state != 0 AND hour_utc = CAST(strftime('%s', $row.created_at) AS INTEGER) / 3600;
            UPDATE stats_hot_hours SET state = 0
                WHERE hour_utc >= CASE WHEN " . orbitraHotCanonicalSql("$row.created_at") . " THEN 9223372036854775807 ELSE 0 END AND state != 0;";
        $move = static fn(string $table): string => "UPDATE $table SET conv_clicks = conv_clicks + COALESCE(NEW.is_conversion, 0) - COALESCE(OLD.is_conversion, 0)
                WHERE hour_utc = CAST(strftime('%s', NEW.created_at) AS INTEGER) / 3600 AND "
            . implode(' AND ', array_map(static fn($k) => "$k IS NEW.$k", orbitraHotKeys($table))) . '; ';
        $columns = orbitraHotWatchedColumns();
        $changed = implode(' OR ', array_map(static fn($c) => "OLD.$c IS NOT NEW.$c", $columns));
        // A later event of a click that is already there needs nothing: were its
        // dimensions changed, its hour would be stale and the rebuild renew it.
        // A click with a malformed time is skipped: its hour is never ready.
        $columnsSql = implode(', ', orbitraHotClickColumns());
        $event = "INSERT INTO stats_hot_clicks (hour_utc, $columnsSql)
                SELECT CAST(strftime('%s', created_at) AS INTEGER) / 3600, $columnsSql FROM clicks
                WHERE id = NEW.click_id AND " . orbitraHotCanonicalSql('created_at') . " AND NOT EXISTS (SELECT 1 FROM stats_hot_clicks WHERE id = NEW.click_id);";
        return [
            'hot_event_conv' => "CREATE TRIGGER IF NOT EXISTS hot_event_conv AFTER INSERT ON conversions BEGIN $event END",
            'hot_event_conv_upd' => "CREATE TRIGGER IF NOT EXISTS hot_event_conv_upd AFTER UPDATE OF click_id ON conversions BEGIN $event
                UPDATE conversions SET click_created_at = (SELECT created_at FROM clicks WHERE id = NEW.click_id) WHERE id = NEW.id; END",
            'hot_event_rev' => "CREATE TRIGGER IF NOT EXISTS hot_event_rev AFTER INSERT ON revenue_records BEGIN $event END",
            'hot_event_rev_upd' => "CREATE TRIGGER IF NOT EXISTS hot_event_rev_upd AFTER UPDATE OF click_id ON revenue_records BEGIN $event END",
            'hot_event_screen' => "CREATE TRIGGER IF NOT EXISTS hot_event_screen AFTER INSERT ON pwa_screen_views BEGIN $event END",
            'hot_clicks_ins' => "CREATE TRIGGER IF NOT EXISTS hot_clicks_ins AFTER INSERT ON clicks BEGIN {$stale('NEW')} END",
            'hot_clicks_del' => "CREATE TRIGGER IF NOT EXISTS hot_clicks_del AFTER DELETE ON clicks BEGIN {$stale('OLD')} END",
            'hot_clicks_upd' => 'CREATE TRIGGER IF NOT EXISTS hot_clicks_upd AFTER UPDATE OF ' . implode(', ', $columns)
                . " ON clicks WHEN $changed BEGIN {$stale('OLD')} {$stale('NEW')} END",
            // Conversions carry a copy of the click's time; reports pick them by it.
            'hot_clicks_moved' => 'CREATE TRIGGER IF NOT EXISTS hot_clicks_moved AFTER UPDATE OF created_at ON clicks
                WHEN OLD.created_at IS NOT NEW.created_at BEGIN
                UPDATE conversions SET click_created_at = NEW.created_at WHERE click_id = NEW.id; END',
            // Ready hour: move the counter of the click's bucket. An hour being
            // built may or may not have read the change, so it starts over.
            'hot_clicks_conv' => 'CREATE TRIGGER IF NOT EXISTS hot_clicks_conv AFTER UPDATE OF is_conversion ON clicks
                WHEN OLD.is_conversion IS NOT NEW.is_conversion AND ' . orbitraHotCanonicalSql('NEW.created_at') . ' BEGIN
                UPDATE stats_hot_hours SET state = 0
                    WHERE state = 2 AND hour_utc = CAST(strftime(\'%s\', NEW.created_at) AS INTEGER) / 3600; '
                . $move('stats_hot_place') . $move('stats_hot_device') . ' END',
        ];
    }

    /**
     * May reports use the rollup? Checks that the triggers are really there:
     * without them (a restored or rebuilt table) the rollup would go stale
     * silently.
     */
    function orbitraHotEnabled(PDO $pdo): bool
    {
        try {
            if (orbitraStatsSetting($pdo, 'stats_hot_state', '') !== ORBITRA_HOT_VERSION) {
                return false;
            }
            $names = "'" . implode("', '", array_keys(orbitraHotTriggers())) . "'";
            return (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name IN ($names)")->fetchColumn() === count(orbitraHotTriggers());
        } catch (\Throwable $e) {
            return false;
        }
    }

    function orbitraHotSetState(PDO $pdo, string $state): void
    {
        $pdo->prepare("INSERT INTO settings (key, value, updated_at) VALUES ('stats_hot_state', ?, datetime('now'))
                       ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = datetime('now')")->execute([$state]);
    }

    /**
     * Stop using the rollup: short, so it may run under live traffic. The
     * tables stay for reports that are already running (with no hours listed
     * they read every click); orbitraHotPurge() removes them later.
     */
    function orbitraHotDisable(PDO $pdo): void
    {
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            foreach (array_keys(orbitraHotTriggers()) as $name) {
                $pdo->exec("DROP TRIGGER IF EXISTS $name");
            }
            $pdo->exec('DELETE FROM stats_hot_hours');
            orbitraHotSetState($pdo, '');
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    /** Delete rows in short transactions: clicks are written in between. True when none are left. */
    function orbitraHotDeleteRows(PDO $pdo, string $table, string $where, float $until): bool
    {
        do {
            $deleted = $pdo->exec("DELETE FROM $table WHERE rowid IN (SELECT rowid FROM $table WHERE $where LIMIT 5000)");
        } while ($deleted > 0 && microtime(true) < $until);
        return $deleted === 0;
    }

    /** Remove what a switched-off rollup left. True when nothing is left. */
    function orbitraHotPurge(PDO $pdo, float $until): bool
    {
        $present = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name IN ('" . implode("', '", ORBITRA_HOT_TABLES) . "')")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($present as $table) {
            if (!orbitraHotDeleteRows($pdo, $table, '1', $until)) {
                return false;
            }
        }
        foreach ($present as $table) {
            $pdo->exec("DROP TABLE $table");
        }
        return true;
    }

    /**
     * Start with no hour ready. Buckets a previous run left are not read, and
     * each hour's are replaced when it is built.
     */
    function orbitraHotEnable(PDO $pdo): void
    {
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            foreach (array_keys(orbitraHotTriggers()) as $name) {
                $pdo->exec("DROP TRIGGER IF EXISTS $name");
            }
            $pdo->exec('CREATE TABLE IF NOT EXISTS stats_hot_hours (
                hour_utc INTEGER PRIMARY KEY,
                state INTEGER NOT NULL DEFAULT 0,   -- 0 stale, 1 ready, 2 being built, 3 cannot be rolled up
                built_at INTEGER NOT NULL DEFAULT 0
            )');
            $pdo->exec('DELETE FROM stats_hot_hours');
            $type = static fn(string $c): string => str_ends_with($c, '_id') || $c === 'is_safe_page' || $c === 'popup_clicked' ? ' INTEGER' : ' TEXT';
            $metrics = implode(', ', array_map(
                static fn($m) => $m . (['cost' => ' REAL', 'fee' => ' REAL', 'last_click' => ' TEXT'][$m] ?? ' INTEGER') . ' NOT NULL DEFAULT 0',
                array_keys(orbitraHotMetrics())
            ));
            foreach (['stats_hot_place', 'stats_hot_device'] as $table) {
                // created_at is the start of the hour, so period expressions
                // (strftime over cl.created_at) run on a bucket as on a click.
                // Keys have the types of the clicks columns: filters arrive
                // from PDO as text and rely on the column to compare as a number.
                $pdo->exec("CREATE TABLE IF NOT EXISTS $table (hour_utc INTEGER NOT NULL, created_at TEXT NOT NULL, "
                    . implode(', ', array_map(static fn($k) => $k . $type($k), orbitraHotKeys($table))) . ", $metrics)");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_{$table}_hour ON $table(hour_utc)");
            }
            $pdo->exec('CREATE TABLE IF NOT EXISTS stats_hot_clicks (hour_utc INTEGER NOT NULL, '
                . implode(', ', array_map(static fn($c) => $c === 'id' ? 'id TEXT PRIMARY KEY' : $c . $type($c), orbitraHotClickColumns())) . ')');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_stats_hot_clicks_hour ON stats_hot_clicks(hour_utc)');
            foreach (orbitraHotTriggers() as $ddl) {
                $pdo->exec($ddl);
            }
            orbitraHotSetState($pdo, ORBITRA_HOT_VERSION);
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    /** Should this install have the rollup? */
    function orbitraHotWanted(PDO $pdo, bool $isOn): bool
    {
        $mode = orbitraStatsSetting($pdo, 'stats_hot_rollup', 'auto');
        if ($mode === 'on' || $mode === 'off') {
            return $mode === 'on';
        }
        // Reads at most that many index entries, never the clicks.
        $probe = $pdo->prepare('SELECT 1 FROM clicks WHERE created_at >= ? ORDER BY created_at LIMIT 1 OFFSET '
            . ($isOn ? ORBITRA_HOT_KEEP_CLICKS : ORBITRA_HOT_MIN_CLICKS));
        $probe->execute([gmdate('Y-m-d H:i:s', time() - 7 * 86400)]);
        return (bool) $probe->fetchColumn();
    }

    /**
     * Build one hour. Returns false when its clicks changed meanwhile (it stays
     * stale). Reports ignore the hour until the very last statement, so its rows
     * are written in short transactions: clicks wait for none of this.
     */
    function orbitraHotBuildHour(PDO $pdo, int $hour): bool
    {
        $inBatches = static function (array $items, int $size, callable $write) use ($pdo): void {
            foreach (array_chunk($items, $size) as $batch) {
                $pdo->exec('BEGIN IMMEDIATE');
                try {
                    array_walk($batch, static fn($item) => $write($item));
                    $pdo->exec('COMMIT');
                } catch (\Throwable $e) {
                    $pdo->exec('ROLLBACK');
                    throw $e;
                }
            }
        };

        // From here on any change of the hour's clicks turns 2 back into 0, and
        // the triggers add clicks that get an event.
        $inBatches([1], 1, static function () use ($pdo, $hour): void {
            $pdo->exec('UPDATE stats_hot_hours SET state = 2, built_at = ' . time() . " WHERE hour_utc = $hour");
            foreach (['stats_hot_place', 'stats_hot_device', 'stats_hot_clicks'] as $table) {
                $pdo->exec("DELETE FROM $table WHERE hour_utc = $hour");
            }
        });
        $from = gmdate('Y-m-d H:i:s', $hour * 3600);
        $to = gmdate('Y-m-d H:i:s', ($hour + 1) * 3600);
        $insert = static function (string $table, array $columns) use ($pdo): callable {
            $stmt = $pdo->prepare("INSERT OR REPLACE INTO $table (" . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')');
            return static function (array $row) use ($stmt): void {
                foreach (array_values($row) as $i => $value) {
                    // Bound by type: '5' as text would not equal the id 5.
                    $stmt->bindValue($i + 1, is_float($value) ? sprintf('%.17G', $value) : $value,
                        $value === null ? PDO::PARAM_NULL : (is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR));
                }
                $stmt->execute();
            };
        };

        $metrics = orbitraHotMetrics();
        $selects = [];
        foreach ($metrics as $name => $expr) {
            $selects[] = "$expr AS $name";
        }
        $odd = 0;
        foreach (['stats_hot_place', 'stats_hot_device'] as $table) {
            $keys = orbitraHotKeys($table);
            $rows = $pdo->query("SELECT $hour AS hour_utc, '$from' AS created_at, " . implode(', ', array_map(static fn($k) => "cl.$k AS $k", $keys)) . ', ' . implode(', ', $selects)
                . ', SUM(NOT ' . orbitraHotCanonicalSql('cl.created_at') . ") AS odd
                FROM clicks cl WHERE cl.created_at >= '$from' AND cl.created_at < '$to'
                GROUP BY " . implode(', ', array_map(static fn($k) => "+cl.$k", $keys)))->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as &$row) {
                $odd += (int) $row['odd'];
                unset($row['odd']);
            }
            unset($row);
            $inBatches($rows, 2000, $insert($table, array_merge(['hour_utc', 'created_at'], $keys, array_keys($metrics))));
        }

        // The clicks that already have an event.
        $hasEvents = [];
        foreach (['conversions', 'revenue_records', 'pwa_screen_views'] as $events) {
            if ($pdo->query("SELECT 1 FROM $events LIMIT 1")->fetchColumn()) {
                $hasEvents[] = "EXISTS (SELECT 1 FROM $events e WHERE e.click_id = cl.id)";
            }
        }
        if ($hasEvents && $odd === 0) {
            $columns = orbitraHotClickColumns();
            $clicks = $pdo->query("SELECT $hour AS hour_utc, " . implode(', ', $columns) . " FROM clicks cl
                WHERE cl.created_at >= '$from' AND cl.created_at < '$to' AND (" . implode(' OR ', $hasEvents) . ')')->fetchAll(PDO::FETCH_NUM);
            $inBatches($clicks, 2000, $insert('stats_hot_clicks', array_merge(['hour_utc'], $columns)));
        }

        // Ready only if nothing touched the hour since the first statement.
        return $pdo->exec('UPDATE stats_hot_hours SET state = ' . ($odd === 0 ? 1 : 3) . " WHERE hour_utc = $hour AND state = 2") === 1 && $odd === 0;
    }

    /**
     * One minute's work, called by cli/click_spool_cron.php: switch the rollup
     * on or off, add the hours that closed, rebuild stale ones, newest first.
     *
     * @return array{on:bool, built:int, ready:int, stale:int}
     */
    function orbitraHotTick(PDO $pdo, float $budgetSeconds, ?callable $log = null): array
    {
        $startedAt = microtime(true);
        $result = ['on' => false, 'built' => 0, 'ready' => 0, 'stale' => 0];
        // The freeze owns the conversions table until its rebuild is done.
        if (orbitraStatsSetting($pdo, 'conversions_rebuild_state', 'done') !== 'done') {
            return $result;
        }
        $until = $startedAt + $budgetSeconds;
        $isOn = orbitraHotEnabled($pdo);
        $version = orbitraStatsSetting($pdo, 'stats_hot_state', '');
        $wanted = orbitraHotWanted($pdo, $isOn);
        if (!$wanted || ($version !== '' && $version !== ORBITRA_HOT_VERSION)) {
            if ($version !== '') {
                orbitraHotDisable($pdo);
                return $result;     // the tables go on a later tick
            }
            orbitraHotPurge($pdo, $until);
            return $result;
        }
        if (!$isOn) {
            // Tables of an older version first have to go.
            if ($version === '' && !orbitraHotPurge($pdo, $until)) {
                return $result;
            }
            orbitraHotEnable($pdo);
        }
        $result['on'] = true;

        // Every closed hour from the first raw one: no gaps, because reports
        // read "before the first" and "after the last" as plain ranges.
        $last = intdiv(time() - ORBITRA_HOT_SETTLE_SECONDS, 3600) - 1;
        $seam = (int) orbitraStatsSetting($pdo, 'stats_frozen_through_hour', '0');
        $oldest = $pdo->prepare('SELECT MIN(created_at) FROM clicks WHERE created_at >= ?');
        $oldest->execute([gmdate('Y-m-d H:i:s', max($seam + 1, $last - 400 * 24) * 3600)]);
        $oldestAt = strtotime((string) $oldest->fetchColumn() . ' UTC');
        $oldest->closeCursor();
        $first = $oldestAt ? intdiv($oldestAt, 3600) : $last + 1;
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $pdo->exec("DELETE FROM stats_hot_hours WHERE hour_utc < $first OR hour_utc > $last");
            if ($first <= $last) {
                $pdo->exec("WITH RECURSIVE h(n) AS (SELECT $first UNION ALL SELECT n + 1 FROM h WHERE n < $last)
                    INSERT OR IGNORE INTO stats_hot_hours (hour_utc) SELECT n FROM h");
            }
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }

        foreach (['stats_hot_place', 'stats_hot_device', 'stats_hot_clicks'] as $table) {
            orbitraHotDeleteRows($pdo, $table, "hour_utc < $first", $until);
        }

        $next = $pdo->prepare('SELECT hour_utc FROM stats_hot_hours WHERE state != 1 AND built_at < ?
                               ORDER BY (built_at > 0), hour_utc DESC LIMIT 1');
        while ((microtime(true) - $startedAt) < $budgetSeconds) {
            $next->execute([time() - ORBITRA_HOT_COOLDOWN_SECONDS]);
            $hour = $next->fetchColumn();
            $next->closeCursor();
            if ($hour === false) {
                break;
            }
            if (orbitraHotBuildHour($pdo, (int) $hour)) {
                $result['built']++;
            }
        }
        $counts = $pdo->query('SELECT COALESCE(SUM(state = 1), 0), COALESCE(SUM(state != 1), 0) FROM stats_hot_hours')->fetch(PDO::FETCH_NUM);
        [$result['ready'], $result['stale']] = [(int) $counts[0], (int) $counts[1]];
        if ($log !== null) {
            $log("hot rollup: {$result['built']} hours built, {$result['ready']} ready, {$result['stale']} to go");
        }
        return $result;
    }

    /**
     * The rollup's share of a report period, or null when the report should run
     * on raw clicks as always (off, nothing ready, or buckets that do not line
     * up with whole hours).
     *
     * @param ?string $fromUtc   inclusive 'Y-m-d H:i:s', null = open
     * @param ?string $toUtc     exclusive, null = open
     * @param ?string $bucketTz  SQLite offset modifier when the report groups by
     *                           local time; half-hour zones cannot use the rollup then
     * @param bool $readsFrozen  the caller adds the frozen rollup itself
     * @return ?array{ready:string, ranges:string, from:string, to:string}
     *
     * ORBITRA_HOT_STATS=0 in the environment compares a report with its raw form.
     */
    function orbitraHotPeriod(PDO $pdo, ?string $fromUtc, ?string $toUtc, ?string $bucketTz = null, bool $readsFrozen = true): ?array
    {
        if (getenv('ORBITRA_HOT_STATS') === '0' || !orbitraHotEnabled($pdo) || ($bucketTz !== null && orbitraTzOffsetSeconds($bucketTz) % 3600 !== 0)) {
            return null;
        }
        // Frozen hours belong to the other rollup. A report that does not read
        // that one gets their clicks, as far as they are still there.
        $from = max($fromUtc ?? '', $readsFrozen ? (orbitraStatsSeamUtc($pdo) ?? '') : '');
        $to = $toUtc ?? '9999-12-31 00:00:00';
        $fromTs = $from !== '' ? strtotime($from . ' UTC') : 0;
        $toTs = strtotime($to . ' UTC');
        if ($fromTs === false || $toTs === false || $toTs <= $fromTs) {
            return null;
        }
        if ($from === '' && $toUtc === null && $pdo->query('SELECT 1 FROM clicks WHERE created_at IS NULL LIMIT 1')->fetchColumn()) {
            return null;    // "all time" counts clicks without a date, the parts would not
        }
        // Whole hours only; a day edge inside an hour is read from the clicks.
        $ready = 'hour_utc >= ' . (int) ceil($fromTs / 3600) . ' AND hour_utc < ' . intdiv($toTs, 3600) . ' AND state = 1';
        if (!$pdo->query("SELECT 1 FROM stats_hot_hours WHERE $ready LIMIT 1")->fetchColumn()) {
            return null;
        }
        $start = static fn(string $hour): string => "strftime('%Y-%m-%d %H:%M:%S', ($hour) * 3600, 'unixepoch')";
        // Should the hours be reset before the report runs, the list is empty and
        // the second range alone covers the whole period.
        $ranges = "SELECT MAX({$start('hour_utc')}, '$from') AS lo, MIN({$start('hour_utc + 1')}, '$to') AS hi
                       FROM stats_hot_hours WHERE NOT ($ready) AND hour_utc >= " . intdiv($fromTs, 3600) . ' AND hour_utc * 3600 < ' . $toTs . "
                   UNION ALL SELECT MAX(COALESCE({$start('last')}, ''), '$from'), '$to' FROM (SELECT MAX(hour_utc) + 1 AS last FROM stats_hot_hours)
                   UNION ALL SELECT '$from', MIN(COALESCE({$start('first')}, '$from'), '$to') FROM (SELECT MIN(hour_utc) AS first FROM stats_hot_hours)";
        return ['ready' => $ready, 'ranges' => $ranges, 'from' => $from, 'to' => $to];
    }

    /** A per-click conversion aggregate limited to clicks of the period (rows without a usable click time stay in). */
    function orbitraHotConversions(array $hot, string $aggregateSql): string
    {
        return str_replace('FROM conversions', "FROM (SELECT * FROM conversions
            WHERE (click_created_at >= '{$hot['from']}' AND click_created_at < '{$hot['to']}') OR click_created_at IS NULL OR click_created_at < '1')", $aggregateSql);
    }

    /**
     * FROM sources that replace "clicks $alias" in the three parts of a report:
     *   raw   clicks of the hours that are not ready
     *   hot   rollup buckets of the ready hours
     *   event clicks of the ready hours that have a conversion, revenue or screen
     */
    function orbitraHotFrom(array $hot, string $part, string $alias, string $table = 'stats_hot_place'): string
    {
        if ($part === 'raw') {
            return "({$hot['ranges']}) hot_r CROSS JOIN clicks $alias ON $alias.created_at >= hot_r.lo AND $alias.created_at < hot_r.hi";
        }
        if ($part === 'hot') {
            return "(SELECT b.* FROM (SELECT hour_utc AS h FROM stats_hot_hours WHERE {$hot['ready']}) hot_h
                     CROSS JOIN $table b ON b.hour_utc = hot_h.h) $alias";
        }
        return "(SELECT e.* FROM (SELECT hour_utc AS h FROM stats_hot_hours WHERE {$hot['ready']}) hot_h
                 CROSS JOIN stats_hot_clicks e ON e.hour_utc = hot_h.h) $alias";
    }

    /**
     * WHERE text for the raw part. Its dates are already in the ranges; the
     * unary plus keeps SQLite from searching the index by them instead, which
     * would read the whole period once per range.
     */
    function orbitraHotRawWhere(string $where): string
    {
        return (string) preg_replace('/(?<![+\w])(\w+\.created_at)(?=\s*(>=|<))/', '+$1', $where);
    }

    /**
     * The raw half of a report as its three parts, joined with UNION ALL.
     *
     * @param string $keySelect 'expr AS name, ' for the grouping columns ('' = none)
     * @param array<array{0:string,1:string,2:string}> $columns
     *        [name, expression over $alias + joins, expression over the frozen rollup]
     * @param string $joins     joins the per-click expressions need, keyed on the click id
     * @param string $where     'WHERE ...' over $alias; its positional
     *                          parameters must be passed three times
     * @param string $common    joins every part needs (campaigns)
     */
    function orbitraHotHalves(
        array $hot,
        string $keySelect,
        array $columns,
        string $joins,
        string $where,
        string $groupBy,
        string $alias = 'cl',
        string $table = 'stats_hot_place',
        string $common = ''
    ): string {
        $raw = $rollup = $event = [];
        foreach ($columns as [$name, $rawExpr, $frozenExpr]) {
            $isEvent = preg_match('/\b(cv|cva|cvt|rr|rra|pv)\.|pwa_screen_views/', $rawExpr) === 1
                || str_contains($frozenExpr, 'real_rev');     // a plain 0 without revenue records
            $raw[] = "$rawExpr AS $name";
            $rollup[] = ($isEvent || $rawExpr === '0' ? '0' : orbitraHotExpr($frozenExpr)) . " AS $name";
            $event[] = ($isEvent ? $rawExpr : '0') . " AS $name";
        }
        $part = static fn(string $part, array $selects, string $joins, string $where): string
            => "SELECT $keySelect" . implode(', ', $selects) . ' FROM ' . orbitraHotFrom($hot, $part, $alias, $table)
                . " $common $joins $where $groupBy";
        return $part('raw', $raw, $joins, orbitraHotRawWhere($where))
            . ' UNION ALL ' . $part('hot', $rollup, '', $where)
            . ' UNION ALL ' . $part('event', $event, $joins, $where);
    }

    /** The frozen rollup's expression on a hot bucket: same counters, unrounded money. */
    function orbitraHotExpr(string $frozenExpr): string
    {
        return str_replace(
            ['SUM(cost_micro) / 1000000.0', 'SUM(fee_micro) / 1000000.0'],
            ['SUM(cost)', 'SUM(fee)'],
            $frozenExpr
        );
    }
}
