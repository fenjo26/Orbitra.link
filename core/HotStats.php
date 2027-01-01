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
                WHERE hour_utc >= CASE WHEN $row.created_at NOT GLOB '????-??-?? ??:??:??' THEN 0 ELSE 9223372036854775807 END AND state != 0;";
        $move = static fn(string $table): string => "UPDATE $table SET conv_clicks = conv_clicks + COALESCE(NEW.is_conversion, 0) - COALESCE(OLD.is_conversion, 0)
                WHERE hour_utc = CAST(strftime('%s', NEW.created_at) AS INTEGER) / 3600 AND "
            . implode(' AND ', array_map(static fn($k) => "$k IS NEW.$k", orbitraHotKeys($table))) . '; ';
        $columns = orbitraHotWatchedColumns();
        $changed = implode(' OR ', array_map(static fn($c) => "OLD.$c IS NOT NEW.$c", $columns));
        // A later event of a click that is already there needs nothing: were its
        // dimensions changed, its hour would be stale and the rebuild renew it.
        $columnsSql = implode(', ', orbitraHotClickColumns());
        $event = "INSERT INTO stats_hot_clicks (hour_utc, $columnsSql)
                SELECT CAST(strftime('%s', created_at) AS INTEGER) / 3600, $columnsSql FROM clicks
                WHERE id = NEW.click_id AND NOT EXISTS (SELECT 1 FROM stats_hot_clicks WHERE id = NEW.click_id);";
        return [
            'hot_event_conv' => "CREATE TRIGGER IF NOT EXISTS hot_event_conv AFTER INSERT ON conversions BEGIN $event END",
            'hot_event_conv_upd' => "CREATE TRIGGER IF NOT EXISTS hot_event_conv_upd AFTER UPDATE OF click_id ON conversions BEGIN $event END",
            'hot_event_rev' => "CREATE TRIGGER IF NOT EXISTS hot_event_rev AFTER INSERT ON revenue_records BEGIN $event END",
            'hot_event_rev_upd' => "CREATE TRIGGER IF NOT EXISTS hot_event_rev_upd AFTER UPDATE OF click_id ON revenue_records BEGIN $event END",
            'hot_event_screen' => "CREATE TRIGGER IF NOT EXISTS hot_event_screen AFTER INSERT ON pwa_screen_views BEGIN $event END",
            'hot_clicks_ins' => "CREATE TRIGGER IF NOT EXISTS hot_clicks_ins AFTER INSERT ON clicks BEGIN {$stale('NEW')} END",
            'hot_clicks_del' => "CREATE TRIGGER IF NOT EXISTS hot_clicks_del AFTER DELETE ON clicks BEGIN {$stale('OLD')} END",
            'hot_clicks_upd' => 'CREATE TRIGGER IF NOT EXISTS hot_clicks_upd AFTER UPDATE OF ' . implode(', ', $columns)
                . " ON clicks WHEN $changed BEGIN {$stale('OLD')} {$stale('NEW')} END",
            // Ready hour: move the counter of the click's bucket. An hour being
            // built may or may not have read the change, so it starts over.
            'hot_clicks_conv' => 'CREATE TRIGGER IF NOT EXISTS hot_clicks_conv AFTER UPDATE OF is_conversion ON clicks
                WHEN OLD.is_conversion IS NOT NEW.is_conversion BEGIN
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

    function orbitraHotDisable(PDO $pdo): void
    {
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            foreach (array_keys(orbitraHotTriggers()) as $name) {
                $pdo->exec("DROP TRIGGER IF EXISTS $name");
            }
            foreach (ORBITRA_HOT_TABLES as $table) {
                $pdo->exec("DROP TABLE IF EXISTS $table");
            }
            orbitraHotSetState($pdo, '');
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    function orbitraHotEnable(PDO $pdo): void
    {
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            // From scratch: whatever is there was built by another version or
            // ran without its triggers.
            foreach (array_keys(orbitraHotTriggers()) as $name) {
                $pdo->exec("DROP TRIGGER IF EXISTS $name");
            }
            foreach (ORBITRA_HOT_TABLES as $table) {
                $pdo->exec("DROP TABLE IF EXISTS $table");
            }
            $pdo->exec('CREATE TABLE stats_hot_hours (
                hour_utc INTEGER PRIMARY KEY,
                state INTEGER NOT NULL DEFAULT 0,   -- 0 stale, 1 ready, 2 being built, 3 cannot be rolled up
                built_at INTEGER NOT NULL DEFAULT 0
            )');
            $metrics = implode(', ', array_map(
                static fn($m) => $m . (['cost' => ' REAL', 'fee' => ' REAL', 'last_click' => ' TEXT'][$m] ?? ' INTEGER') . ' NOT NULL DEFAULT 0',
                array_keys(orbitraHotMetrics())
            ));
            foreach (['stats_hot_place', 'stats_hot_device'] as $table) {
                // created_at is the start of the hour, so period expressions
                // (strftime over cl.created_at) run on a bucket as on a click.
                // Keys have the types of the clicks columns: filters arrive
                // from PDO as text and rely on the column to compare as a number.
                $pdo->exec("CREATE TABLE $table (hour_utc INTEGER NOT NULL, created_at TEXT NOT NULL, "
                    . implode(', ', array_map(static fn($k) => $k . (str_ends_with($k, '_id') || $k === 'is_safe_page' ? ' INTEGER' : ' TEXT'), orbitraHotKeys($table)))
                    . ", $metrics)");
                $pdo->exec("CREATE INDEX idx_{$table}_hour ON $table(hour_utc)");
            }
            $pdo->exec('CREATE TABLE stats_hot_clicks (hour_utc INTEGER NOT NULL, '
                . implode(', ', array_map(static fn($c) => $c . match (true) {
                    $c === 'id' => ' TEXT PRIMARY KEY',
                    str_ends_with($c, '_id'), $c === 'is_safe_page', $c === 'popup_clicked' => ' INTEGER',
                    default => ' TEXT',
                }, orbitraHotClickColumns())) . ')');
            $pdo->exec('CREATE INDEX idx_stats_hot_clicks_hour ON stats_hot_clicks(hour_utc)');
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

    /** Build one hour. Returns false when its clicks changed meanwhile (it stays stale). */
    function orbitraHotBuildHour(PDO $pdo, int $hour): bool
    {
        // From here on any change of the hour's clicks turns 2 back into 0.
        $pdo->exec("UPDATE stats_hot_hours SET state = 2, built_at = " . time() . " WHERE hour_utc = $hour");
        $from = gmdate('Y-m-d H:i:s', $hour * 3600);
        $to = gmdate('Y-m-d H:i:s', ($hour + 1) * 3600);

        // The heavy part is a plain read: clicks keep being written.
        $metrics = orbitraHotMetrics();
        $selects = [];
        foreach ($metrics as $name => $expr) {
            $selects[] = "$expr AS $name";
        }
        $rows = [];
        $odd = 0;
        foreach (['stats_hot_place', 'stats_hot_device'] as $table) {
            $keys = orbitraHotKeys($table);
            $stmt = $pdo->query('SELECT ' . implode(', ', array_map(static fn($k) => "cl.$k AS $k", $keys)) . ', ' . implode(', ', $selects)
                . ", SUM(cl.created_at NOT GLOB '????-??-?? ??:??:??') AS odd
                FROM clicks cl WHERE cl.created_at >= '$from' AND cl.created_at < '$to'
                GROUP BY " . implode(', ', array_map(static fn($k) => "+cl.$k", $keys)));
            $rows[$table] = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows[$table] as &$row) {
                $odd += (int) $row['odd'];
                unset($row['odd']);
            }
            unset($row);
        }

        // The clicks with events. Ones whose event arrives from now on are added
        // by the triggers; here only what was there before.
        $hasEvents = [];
        foreach (['conversions', 'revenue_records', 'pwa_screen_views'] as $events) {
            if ($pdo->query("SELECT 1 FROM $events LIMIT 1")->fetchColumn()) {
                $hasEvents[] = "EXISTS (SELECT 1 FROM $events e WHERE e.click_id = cl.id)";
            }
        }
        $clickColumns = orbitraHotClickColumns();
        $eventClicks = !$hasEvents ? [] : $pdo->query('SELECT ' . implode(', ', $clickColumns) . " FROM clicks cl
            WHERE cl.created_at >= '$from' AND cl.created_at < '$to' AND (" . implode(' OR ', $hasEvents) . ')')->fetchAll(PDO::FETCH_NUM);

        $bind = static function (PDOStatement $insert, array $values): void {
            foreach ($values as $i => $value) {
                // Bound by type: '5' as text would not equal the id 5.
                $insert->bindValue($i + 1, is_float($value) ? sprintf('%.17G', $value) : $value,
                    $value === null ? PDO::PARAM_NULL : (is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR));
            }
            $insert->execute();
        };

        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $state = (int) $pdo->query("SELECT state FROM stats_hot_hours WHERE hour_utc = $hour")->fetchColumn();
            $ready = $state === 2 && $odd === 0;
            if ($ready) {
                foreach ($rows as $table => $tableRows) {
                    $pdo->exec("DELETE FROM $table WHERE hour_utc = $hour");
                    $columns = array_merge(orbitraHotKeys($table), array_keys($metrics));
                    $insert = $pdo->prepare("INSERT INTO $table (hour_utc, created_at, " . implode(', ', $columns) . ')
                        VALUES (' . implode(', ', array_fill(0, count($columns) + 2, '?')) . ')');
                    foreach ($tableRows as $row) {
                        $bind($insert, array_merge([$hour, $from], array_values($row)));
                    }
                }
                // A row without its click would count an orphaned conversion.
                $pdo->exec("DELETE FROM stats_hot_clicks WHERE hour_utc = $hour AND NOT EXISTS (SELECT 1 FROM clicks WHERE clicks.id = stats_hot_clicks.id)");
                $insert = $pdo->prepare('INSERT OR REPLACE INTO stats_hot_clicks (hour_utc, ' . implode(', ', $clickColumns) . ')
                    VALUES (' . implode(', ', array_fill(0, count($clickColumns) + 1, '?')) . ')');
                foreach ($eventClicks as $row) {
                    $bind($insert, array_merge([$hour], $row));
                }
            }
            if ($state === 2) {
                $pdo->exec('UPDATE stats_hot_hours SET state = ' . ($ready ? 1 : 3) . " WHERE hour_utc = $hour");
            }
            $pdo->exec('COMMIT');
            return $ready;
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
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
        $isOn = orbitraHotEnabled($pdo);
        if (!orbitraHotWanted($pdo, $isOn)) {
            if (orbitraStatsSetting($pdo, 'stats_hot_state', '') !== '') {
                orbitraHotDisable($pdo);
            }
            return $result;
        }
        if (!$isOn) {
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
            foreach (ORBITRA_HOT_TABLES as $table) {
                // stats_hot_clicks already holds events of the running hour.
                $pdo->exec("DELETE FROM $table WHERE hour_utc < $first" . ($table === 'stats_hot_clicks' ? '' : " OR hour_utc > $last"));
            }
            if ($first <= $last) {
                $pdo->exec("WITH RECURSIVE h(n) AS (SELECT $first UNION ALL SELECT n + 1 FROM h WHERE n < $last)
                    INSERT OR IGNORE INTO stats_hot_hours (hour_utc) SELECT n FROM h");
            }
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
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
        // Whole hours only; a day edge inside an hour is read from the clicks.
        $ready = 'hour_utc >= ' . (int) ceil($fromTs / 3600) . ' AND hour_utc < ' . intdiv($toTs, 3600) . ' AND state = 1';
        if (!$pdo->query("SELECT 1 FROM stats_hot_hours WHERE $ready LIMIT 1")->fetchColumn()) {
            return null;
        }
        $start = static fn(string $hour): string => "strftime('%Y-%m-%d %H:%M:%S', ($hour) * 3600, 'unixepoch')";
        $ranges = "SELECT MAX({$start('hour_utc')}, '$from') AS lo, MIN({$start('hour_utc + 1')}, '$to') AS hi
                       FROM stats_hot_hours WHERE NOT ($ready) AND hour_utc >= " . intdiv($fromTs, 3600) . ' AND hour_utc * 3600 < ' . $toTs . "
                   UNION ALL SELECT MAX({$start('last')}, '$from'), '$to' FROM (SELECT MAX(hour_utc) + 1 AS last FROM stats_hot_hours)
                   UNION ALL SELECT '$from', MIN({$start('first')}, '$to') FROM (SELECT MIN(hour_utc) AS first FROM stats_hot_hours)";
        return ['ready' => $ready, 'ranges' => $ranges, 'from' => $from, 'to' => $to];
    }

    /** A per-click conversion aggregate limited to clicks of the period (rows without a known click time stay in). */
    function orbitraHotConversions(array $hot, string $aggregateSql): string
    {
        return str_replace('FROM conversions', "FROM (SELECT * FROM conversions
            WHERE (click_created_at >= '{$hot['from']}' AND click_created_at < '{$hot['to']}') OR click_created_at IS NULL)", $aggregateSql);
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
            $isEvent = preg_match('/\b(cv|cva|cvt|rr|rra|pv)\.|pwa_screen_views/', $rawExpr) === 1;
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
