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
//   stats_hot_clicks the clicks of closed hours that converted or have a
//                    conversion, real revenue or a PWA screen: just their
//                    dimensions.
//   stats_hot_view*  the same pair for any other set of report fields (sub_id_1,
//                    city, country + zone ...). A set is added when a report
//                    first asks for it and dropped when nobody has for a month.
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

const ORBITRA_HOT_TABLES = ['stats_hot_hours', 'stats_hot_place', 'stats_hot_device', 'stats_hot_clicks',
    'stats_hot_views', 'stats_hot_view_hours', 'stats_hot_view_rows', 'stats_hot_view_clicks'];
const ORBITRA_HOT_VIEWS = 12;              // field sets kept at once, the latest used win
const ORBITRA_HOT_VIEW_FIELDS = 4;         // fields in one set
const ORBITRA_HOT_VIEW_DAYS = 30;          // a set nobody asked for this long goes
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
        // conv_clicks: every converted click is in stats_hot_clicks with its flag.
        unset($metrics['pwa_screen_views'], $metrics['conv_clicks'], $metrics['cost_micro'], $metrics['fee_micro']);
        $metrics['cost'] = 'COALESCE(SUM(cl.cost), 0)';
        $metrics['fee'] = 'COALESCE(SUM(cl.fee), 0)';
        // Sent straight to an offer, without a landing.
        $metrics['straight_offers'] = 'COALESCE(SUM(CASE WHEN NOT COALESCE(cl.landing_id > 0, 0) AND (cl.offer_id > 0 OR COALESCE(cl.direct_offer, 0) = 1) THEN 1 ELSE 0 END), 0)';
        $metrics['cost_clicks'] = 'COALESCE(SUM(CASE WHEN cl.cost > 0 THEN 1 ELSE 0 END), 0)';
        $metrics['ad_clicks'] = "COALESCE(SUM(CASE WHEN COALESCE(cl.ad_ref, '') <> '' THEN 1 ELSE 0 END), 0)";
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
        unset($columns['id']);
        return array_keys($columns);
    }

    /** What a report part over single clicks may ask of stats_hot_clicks. */
    function orbitraHotClickColumns(): array
    {
        return array_values(array_unique(array_merge(['id', 'created_at', 'popup_clicked', 'is_conversion', 'offer_at', 'direct_offer'],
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
        $columns = orbitraHotWatchedColumns();
        $changed = implode(' OR ', array_map(static fn($c) => "OLD.$c IS NOT NEW.$c", $columns));
        // A later event of a click that is already there needs nothing: were its
        // dimensions changed, its hour would be stale and the rebuild renew it.
        // A click with a malformed time is skipped: its hour is never ready.
        $columnsSql = implode(', ', orbitraHotClickColumns());
        $add = static fn(string $id): string => "INSERT INTO stats_hot_clicks (hour_utc, $columnsSql)
                SELECT CAST(strftime('%s', created_at) AS INTEGER) / 3600, $columnsSql FROM clicks
                WHERE id = $id AND " . orbitraHotCanonicalSql('created_at') . " AND NOT EXISTS (SELECT 1 FROM stats_hot_clicks WHERE id = $id);";
        $event = $add('NEW.click_id');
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
            // The click's own copies belong to the old hour: both hours are stale
            // now, and the build of the new one makes them again.
            'hot_clicks_moved' => 'CREATE TRIGGER IF NOT EXISTS hot_clicks_moved AFTER UPDATE OF created_at ON clicks
                WHEN OLD.created_at IS NOT NEW.created_at BEGIN
                UPDATE conversions SET click_created_at = NEW.created_at WHERE click_id = NEW.id;
                DELETE FROM stats_hot_clicks WHERE id = NEW.id;
                DELETE FROM stats_hot_view_clicks WHERE id = NEW.id; END',
            // The converted flag changes for days after the click, so it is kept up
            // to date on the copy instead of invalidating the hour.
            'hot_clicks_conv' => "CREATE TRIGGER IF NOT EXISTS hot_clicks_conv AFTER UPDATE OF is_conversion ON clicks
                WHEN OLD.is_conversion IS NOT NEW.is_conversion BEGIN
                UPDATE stats_hot_clicks SET is_conversion = NEW.is_conversion WHERE id = NEW.id;
                {$add('NEW.id')} END",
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
            $tables = "'" . implode("', '", ORBITRA_HOT_TABLES) . "'";
            return (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE (type = 'trigger' AND name IN ($names)) OR (type = 'table' AND name IN ($tables))")->fetchColumn()
                === count(orbitraHotTriggers()) + count(ORBITRA_HOT_TABLES);
        } catch (\Throwable $e) {
            return false;
        }
    }

    function orbitraHotDropTriggers(PDO $pdo, string $pattern): void
    {
        foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'trigger' AND name GLOB '$pattern'")->fetchAll(PDO::FETCH_COLUMN) as $name) {
            $pdo->exec("DROP TRIGGER IF EXISTS \"$name\"");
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
            orbitraHotDropTriggers($pdo, 'hot_*');
            // The triggers must go even if the table has: clicks fail on them.
            if ($pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'stats_hot_hours'")->fetchColumn()) {
                $pdo->exec('DELETE FROM stats_hot_hours');
            }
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
        // Never pull a table from under a trigger: every click would fail. They
        // can still be there when the state was lost or could not be read.
        if ($pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'trigger' AND name GLOB 'hot_*' LIMIT 1")->fetchColumn()) {
            orbitraHotDisable($pdo);
            return false;
        }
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
            orbitraHotDropTriggers($pdo, 'hot_*');
            $pdo->exec('CREATE TABLE IF NOT EXISTS stats_hot_hours (
                hour_utc INTEGER PRIMARY KEY,
                state INTEGER NOT NULL DEFAULT 0,   -- 0 stale, 1 ready, 2 being built, 3 cannot be rolled up
                built_at INTEGER NOT NULL DEFAULT 0
            )');
            $pdo->exec('DELETE FROM stats_hot_hours');
            $type = static fn(string $c): string => str_ends_with($c, '_id') || in_array($c, ['is_safe_page', 'popup_clicked', 'is_conversion', 'direct_offer'], true) ? ' INTEGER' : ' TEXT';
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
            // Field values keep the type the expression gave them (no column type):
            // a filter must compare as it does against the clicks themselves.
            $fields = implode(', ', array_map(static fn($i) => "v$i", range(1, ORBITRA_HOT_VIEW_FIELDS)));
            $pdo->exec('CREATE TABLE IF NOT EXISTS stats_hot_views (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                fields TEXT NOT NULL UNIQUE,        -- JSON list of SQL expressions over clicks
                last_used INTEGER NOT NULL,
                status INTEGER NOT NULL DEFAULT 0   -- 0 new, 1 in use, 2 refused: nearly a value per click, 3 being dropped
            )');
            $pdo->exec('CREATE TABLE IF NOT EXISTS stats_hot_view_hours (view_id INTEGER NOT NULL, hour_utc INTEGER NOT NULL,
                state INTEGER NOT NULL DEFAULT 0, built_at INTEGER NOT NULL DEFAULT 0, UNIQUE (view_id, hour_utc))');
            $pdo->exec("CREATE TABLE IF NOT EXISTS stats_hot_view_rows (view_id INTEGER NOT NULL, hour_utc INTEGER NOT NULL,
                created_at TEXT NOT NULL, campaign_id INTEGER, is_safe_page INTEGER, $fields, $metrics)");
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_stats_hot_view_rows ON stats_hot_view_rows(view_id, hour_utc)');
            $pdo->exec("CREATE TABLE IF NOT EXISTS stats_hot_view_clicks (view_id INTEGER NOT NULL, hour_utc INTEGER NOT NULL, id TEXT NOT NULL,
                created_at TEXT, campaign_id INTEGER, is_safe_page INTEGER, is_conversion INTEGER, $fields, UNIQUE (id, view_id))");
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_stats_hot_view_clicks ON stats_hot_view_clicks(view_id, hour_utc)');
            $pdo->exec('DELETE FROM stats_hot_view_hours');
            $pdo->exec('UPDATE stats_hot_views SET status = 0');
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

    /**
     * Disk space of the rollup, noted every ten minutes for System status: an
     * operator who sees the file grow should see what with. Rows times their
     * usual size; asking SQLite for the pages would read them all.
     */
    function orbitraHotNoteSize(PDO $pdo): void
    {
        [$at] = array_map('intval', explode(':', orbitraStatsSetting($pdo, 'stats_hot_size', '0:0')));
        if ($at > time() - 600) {
            return;
        }
        $rows = 0;
        foreach (['stats_hot_place', 'stats_hot_device', 'stats_hot_clicks', 'stats_hot_view_rows', 'stats_hot_view_clicks'] as $table) {
            $rows += (int) $pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn();
        }
        $pdo->prepare("INSERT INTO settings (key, value, updated_at) VALUES ('stats_hot_size', ?, datetime('now'))
                       ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = datetime('now')")->execute([time() . ':' . $rows * 150]);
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
     * Put a query's result into a temporary table and return its row count. An
     * hour of a busy tracker may have a hundred thousand buckets: they never
     * pass through PHP, whose memory limit would kill the whole cron tick. The
     * temporary table is another file, so clicks are written meanwhile.
     */
    function orbitraHotStage(PDO $pdo, string $select): int
    {
        $pdo->exec('DROP TABLE IF EXISTS temp.hot_stage');
        $pdo->exec("CREATE TEMP TABLE hot_stage AS $select");
        return (int) $pdo->query('SELECT MAX(rowid) FROM temp.hot_stage')->fetchColumn();
    }

    /**
     * Copy the staged rows in short transactions: clicks are written in between.
     * $while is a condition checked with every piece: once a change has made the
     * build stale, its rows must not get in. A click that moved to another hour
     * would block its own new copy there (one row per id).
     */
    function orbitraHotCopyStaged(PDO $pdo, string $table, array $columns, int $rows, string $while, string $conflict = ''): void
    {
        $list = implode(', ', $columns);
        try {
            for ($from = 1; $from <= $rows; $from += 2000) {
                $pdo->exec("INSERT $conflict INTO main.$table ($list) SELECT $list FROM temp.hot_stage WHERE rowid BETWEEN $from AND " . ($from + 1999) . " AND $while");
            }
        } finally {
            orbitraHotUnstage($pdo);
        }
    }

    /** The cron keeps its connection for a minute: give the disk space back now. */
    function orbitraHotUnstage(PDO $pdo): void
    {
        try {
            $pdo->exec('DROP TABLE IF EXISTS temp.hot_stage');
        } catch (\Throwable $e) {
        }
    }

    function orbitraHotBuildingSql(int $hour, ?int $view = null): string
    {
        return $view === null
            ? "EXISTS (SELECT 1 FROM main.stats_hot_hours WHERE hour_utc = $hour AND state = 2)"
            : "EXISTS (SELECT 1 FROM main.stats_hot_hours WHERE hour_utc = $hour AND state = 1)"
                . " AND EXISTS (SELECT 1 FROM main.stats_hot_view_hours WHERE view_id = $view AND hour_utc = $hour AND state = 2)";
    }

    /** One hour of clicks summed per bucket; `odd` counts clicks with a malformed time. */
    function orbitraHotHourSelect(int $hour, array $keySelects, array $groupBy, array $lead): string
    {
        $selects = [];
        foreach (orbitraHotMetrics() as $name => $expr) {
            $selects[] = "$expr AS $name";
        }
        return 'SELECT ' . implode(', ', array_merge($lead, $keySelects, $selects))
            . ', SUM(NOT ' . orbitraHotCanonicalSql('cl.created_at') . ') AS odd FROM clicks cl WHERE ' . orbitraHotHourSql($hour)
            . ' GROUP BY ' . implode(', ', $groupBy);
    }

    function orbitraHotHourSql(int $hour): string
    {
        return "cl.created_at >= '" . gmdate('Y-m-d H:i:s', $hour * 3600) . "' AND cl.created_at < '" . gmdate('Y-m-d H:i:s', ($hour + 1) * 3600) . "'";
    }

    /** Condition: the click belongs into stats_hot_clicks. */
    function orbitraHotEventSql(PDO $pdo): string
    {
        $has = ['cl.is_conversion = 1'];
        foreach (['conversions', 'revenue_records', 'pwa_screen_views'] as $events) {
            if ($pdo->query("SELECT 1 FROM $events LIMIT 1")->fetchColumn()) {
                $has[] = "EXISTS (SELECT 1 FROM $events e WHERE e.click_id = cl.id)";
            }
        }
        return '(' . implode(' OR ', $has) . ')';
    }

    /**
     * Build one hour. Returns false when its clicks changed meanwhile (it stays
     * stale). Reports ignore the hour until the very last statement, so its rows
     * may be written in pieces.
     */
    function orbitraHotBuildHour(PDO $pdo, int $hour): bool
    {
        // From here on any change of the hour's clicks turns 2 back into 0, and
        // the triggers add clicks that get an event.
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $pdo->exec('UPDATE stats_hot_hours SET state = 2, built_at = ' . time() . " WHERE hour_utc = $hour");
            $pdo->exec("UPDATE stats_hot_view_hours SET state = 0, built_at = 0 WHERE hour_utc = $hour");
            foreach (['stats_hot_place', 'stats_hot_device', 'stats_hot_clicks'] as $table) {
                $pdo->exec("DELETE FROM $table WHERE hour_utc = $hour");
            }
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
        $lead = ["$hour AS hour_utc", "'" . gmdate('Y-m-d H:i:s', $hour * 3600) . "' AS created_at"];
        $odd = 0;
        foreach (['stats_hot_place', 'stats_hot_device'] as $table) {
            $keys = orbitraHotKeys($table);
            $rows = orbitraHotStage($pdo, orbitraHotHourSelect($hour, array_map(static fn($k) => "cl.$k AS $k", $keys), array_map(static fn($k) => "+cl.$k", $keys), $lead));
            $odd += (int) $pdo->query('SELECT SUM(odd) FROM temp.hot_stage')->fetchColumn();
            orbitraHotCopyStaged($pdo, $table, array_merge(['hour_utc', 'created_at'], $keys, array_keys(orbitraHotMetrics())), $rows, orbitraHotBuildingSql($hour));
        }
        if ($odd === 0) {
            $columns = orbitraHotClickColumns();
            $rows = orbitraHotStage($pdo, "SELECT $hour AS hour_utc, " . implode(', ', $columns) . ' FROM clicks cl WHERE '
                . orbitraHotHourSql($hour) . ' AND ' . orbitraHotEventSql($pdo));
            // IGNORE: a copy a trigger has made meanwhile is the newer one.
            orbitraHotCopyStaged($pdo, 'stats_hot_clicks', array_merge(['hour_utc'], $columns), $rows, orbitraHotBuildingSql($hour), 'OR IGNORE');
        }

        // Ready only if nothing touched the hour since the first statement.
        return $pdo->exec('UPDATE stats_hot_hours SET state = ' . ($odd === 0 ? 1 : 3) . " WHERE hour_utc = $hour AND state = 2") === 1 && $odd === 0;
    }

    // ---- field sets ("views") --------------------------------------------------

    /** Apply $change to SQL outside its quoted strings: a parameter may be called "clicks.campaign_id". */
    function orbitraHotOutsideQuotes(string $sql, callable $change): string
    {
        $parts = preg_split("/('(?:[^']|'')*')/", $sql, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $part) {
            $parts[$i] = $i % 2 === 0 ? $change($part) : $part;
        }
        return implode('', $parts);
    }

    /** The columns of $alias an expression reads. */
    function orbitraHotColumnsOf(string $field, string $alias): array
    {
        preg_match_all('/\b' . $alias . '\.(\w+)/', (string) preg_replace("/'(?:[^']|'')*'/", "''", $field), $m);
        return array_values(array_unique($m[1]));
    }

    /**
     * A field expression for the builder and the triggers. Broken JSON becomes
     * NULL there: an error inside a trigger would refuse the visitor's click.
     */
    function orbitraHotFieldSql(string $field, string $row): string
    {
        $guarded = str_contains($field, 'json_valid(');     // orbitraParamJsonSql() checks itself
        return orbitraHotOutsideQuotes($field, static function (string $sql) use ($row, $guarded): string {
            if (!$guarded) {
                $sql = str_replace('clicks.parameters_json', 'CASE WHEN json_valid(clicks.parameters_json) THEN clicks.parameters_json END', $sql);
            }
            return (string) preg_replace('/\bclicks\./', "$row.", $sql);
        });
    }

    /** @return array<string,string> the triggers that keep one view right */
    function orbitraHotViewTriggers(int $id, array $fields): array
    {
        $values = [];
        $changed = [];
        $columns = [];
        for ($i = 0; $i < ORBITRA_HOT_VIEW_FIELDS; $i++) {
            $values[] = isset($fields[$i]) ? orbitraHotFieldSql($fields[$i], 'k') : 'NULL';
        }
        foreach ($fields as $field) {
            $changed[] = '(' . orbitraHotFieldSql($field, 'OLD') . ') IS NOT (' . orbitraHotFieldSql($field, 'NEW') . ')';
            $columns = array_merge($columns, orbitraHotColumnsOf($field, 'clicks'));
        }
        $names = implode(', ', array_map(static fn($i) => "v$i", range(1, ORBITRA_HOT_VIEW_FIELDS)));
        $add = static fn(string $click): string => "INSERT INTO stats_hot_view_clicks (view_id, hour_utc, id, created_at, campaign_id, is_safe_page, is_conversion, $names)
                SELECT $id, CAST(strftime('%s', k.created_at) AS INTEGER) / 3600, k.id, k.created_at, k.campaign_id, k.is_safe_page, k.is_conversion, " . implode(', ', $values) . "
                FROM clicks k WHERE k.id = $click AND " . orbitraHotCanonicalSql('k.created_at') . "
                    AND NOT EXISTS (SELECT 1 FROM stats_hot_view_clicks WHERE id = $click AND view_id = $id);";
        $event = $add('NEW.click_id');
        $triggers = [
            'conv' => "AFTER INSERT ON conversions BEGIN $event END",
            'conv_upd' => "AFTER UPDATE OF click_id ON conversions BEGIN $event END",
            'rev' => "AFTER INSERT ON revenue_records BEGIN $event END",
            'rev_upd' => "AFTER UPDATE OF click_id ON revenue_records BEGIN $event END",
            'screen' => "AFTER INSERT ON pwa_screen_views BEGIN $event END",
            'flag' => "AFTER UPDATE OF is_conversion ON clicks WHEN OLD.is_conversion IS NOT NEW.is_conversion BEGIN
                UPDATE stats_hot_view_clicks SET is_conversion = NEW.is_conversion WHERE id = NEW.id AND view_id = $id; {$add('NEW.id')} END",
        ];
        // Columns the hour itself watches already invalidate everything.
        $own = array_diff(array_unique($columns), orbitraHotWatchedColumns());
        if ($own) {
            $triggers['field'] = 'AFTER UPDATE OF ' . implode(', ', $own) . ' ON clicks WHEN ' . implode(' OR ', $changed) . " BEGIN
                UPDATE stats_hot_view_hours SET state = 0 WHERE view_id = $id AND state != 0
                    AND hour_utc = CAST(strftime('%s', OLD.created_at) AS INTEGER) / 3600; END";
        }
        $ddl = [];
        foreach ($triggers as $name => $body) {
            $ddl["hot_view_{$id}_$name"] = "CREATE TRIGGER IF NOT EXISTS hot_view_{$id}_$name $body";
        }
        return $ddl;
    }

    /**
     * Stop a view at once: no ready hour and no trigger in one transaction, so a
     * report that is about to read it falls back to the clicks. Its rows go in
     * orbitraHotSyncViews(), as time allows.
     */
    function orbitraHotStopView(PDO $pdo, int $id, int $status): void
    {
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $pdo->exec("DELETE FROM stats_hot_view_hours WHERE view_id = $id");
            orbitraHotDropTriggers($pdo, "hot_view_{$id}_*");
            $pdo->exec("UPDATE stats_hot_views SET status = $status WHERE id = $id");
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    function orbitraHotViewIsGuarded(PDO $pdo, int $id, array $fields): bool
    {
        $names = array_keys(orbitraHotViewTriggers($id, $fields));
        return (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name IN ('" . implode("', '", $names) . "')")->fetchColumn() === count($names);
    }

    /** Start new views, drop the ones nobody uses. */
    function orbitraHotSyncViews(PDO $pdo, float $until): void
    {
        $views = $pdo->query('SELECT id, fields, last_used, status FROM stats_hot_views ORDER BY last_used DESC, id')->fetchAll(PDO::FETCH_ASSOC);
        $inUse = 0;
        foreach ($views as $view) {
            $id = (int) $view['id'];
            $status = (int) $view['status'];
            $expired = (int) $view['last_used'] < time() - ORBITRA_HOT_VIEW_DAYS * 86400;
            if ($status < 2 && ($expired || ++$inUse > ORBITRA_HOT_VIEWS)) {
                orbitraHotStopView($pdo, $id, $status = 3);
            }
            if ($status >= 2) {
                $gone = orbitraHotDeleteRows($pdo, 'stats_hot_view_rows', "view_id = $id", $until)
                    && orbitraHotDeleteRows($pdo, 'stats_hot_view_clicks', "view_id = $id", $until);
                // A refused set stays listed, or the next report would ask for it again.
                if ($gone && ($status === 3 || $expired)) {
                    $pdo->exec("DELETE FROM stats_hot_views WHERE id = $id");
                }
                continue;
            }
            if ($status === 1 && !orbitraHotViewIsGuarded($pdo, $id, json_decode($view['fields'], true))) {
                orbitraHotStopView($pdo, $id, 0);   // lost a trigger: start over
                $view['status'] = 0;
            }
            if ((int) $view['status'] === 0) {
                $pdo->exec('BEGIN IMMEDIATE');
                try {
                    foreach (orbitraHotViewTriggers($id, json_decode($view['fields'], true)) as $ddl) {
                        $pdo->exec($ddl);
                    }
                    $pdo->exec("UPDATE stats_hot_views SET status = 1 WHERE id = $id");
                    $pdo->exec('COMMIT');
                } catch (\Throwable $e) {
                    // An expression SQLite does not take in a trigger: raw reports.
                    $pdo->exec('ROLLBACK');
                    $pdo->exec("UPDATE stats_hot_views SET status = 2 WHERE id = $id");
                }
            }
        }
    }

    /** One hour of one view; the hour itself is ready. */
    function orbitraHotBuildView(PDO $pdo, int $id, array $fields, int $hour): bool
    {
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $pdo->exec("INSERT INTO stats_hot_view_hours (view_id, hour_utc, state, built_at) VALUES ($id, $hour, 2, " . time() . ')
                ON CONFLICT (view_id, hour_utc) DO UPDATE SET state = 2, built_at = excluded.built_at');
            foreach (['stats_hot_view_rows', 'stats_hot_view_clicks'] as $table) {
                $pdo->exec("DELETE FROM $table WHERE hour_utc = $hour AND view_id = $id");
            }
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
        $names = [];
        $values = [];
        foreach (array_values($fields) as $i => $field) {
            $names[] = 'v' . ($i + 1);
            $values[] = orbitraHotFieldSql($field, 'cl') . ' AS v' . ($i + 1);
        }
        // A value per click (an external id, an IP) would be a copy, not a
        // summary. One bucket over the limit is enough to know.
        $hourClicks = (int) $pdo->query("SELECT SUM(clicks) FROM stats_hot_place WHERE hour_utc = $hour")->fetchColumn();
        $most = $hourClicks >= 5000 ? intdiv($hourClicks, 2) : PHP_INT_MAX - 1;
        $rows = orbitraHotStage($pdo, orbitraHotHourSelect($hour, array_merge(['cl.campaign_id AS campaign_id', 'cl.is_safe_page AS is_safe_page'], $values),
            array_merge(['+cl.campaign_id', '+cl.is_safe_page'], $names),
            ["$id AS view_id", "$hour AS hour_utc", "'" . gmdate('Y-m-d H:i:s', $hour * 3600) . "' AS created_at"]) . ' LIMIT ' . ($most + 1));
        if ($rows > $most) {
            orbitraHotUnstage($pdo);
            orbitraHotStopView($pdo, $id, 2);
            return false;
        }
        orbitraHotCopyStaged($pdo, 'stats_hot_view_rows', array_merge(['view_id', 'hour_utc', 'created_at', 'campaign_id', 'is_safe_page'], $names, array_keys(orbitraHotMetrics())), $rows, orbitraHotBuildingSql($hour, $id));
        $rows = orbitraHotStage($pdo, "SELECT $id AS view_id, $hour AS hour_utc, id, created_at, campaign_id, is_safe_page, is_conversion, " . implode(', ', $values)
            . ' FROM clicks cl WHERE ' . orbitraHotHourSql($hour) . ' AND ' . orbitraHotEventSql($pdo));
        orbitraHotCopyStaged($pdo, 'stats_hot_view_clicks', array_merge(['view_id', 'hour_utc', 'id', 'created_at', 'campaign_id', 'is_safe_page', 'is_conversion'], $names), $rows, orbitraHotBuildingSql($hour, $id), 'OR IGNORE');
        return $pdo->exec("UPDATE stats_hot_view_hours SET state = 1 WHERE view_id = $id AND hour_utc = $hour AND " . orbitraHotBuildingSql($hour, $id)) === 1;
    }

    /**
     * The view that answers for these fields, or null; then the set is noted and
     * the cron starts one.
     *
     * @param string[] $fields expressions over `clicks`
     * @return ?array{id:int, fields:string[]}
     */
    function orbitraHotFindView(PDO $pdo, array $fields): ?array
    {
        sort($fields);
        $best = null;
        $known = false;
        foreach ($pdo->query('SELECT id, fields, last_used, status FROM stats_hot_views')->fetchAll(PDO::FETCH_ASSOC) as $view) {
            $has = json_decode($view['fields'], true) ?: [];
            $known = $known || $has === $fields;
            if ((int) $view['status'] === 1 && !array_diff($fields, $has) && ($best === null || count($has) < count($best['fields']))) {
                $best = ['id' => (int) $view['id'], 'fields' => $has, 'last_used' => (int) $view['last_used']];
            }
        }
        $note = null;
        if ($best !== null) {
            if (!orbitraHotViewIsGuarded($pdo, $best['id'], $best['fields'])) {
                $best = null;
                $known = true;
            } elseif ($best['last_used'] < time() - 3600) {
                $note = ['UPDATE stats_hot_views SET last_used = ? WHERE id = ?', [time(), $best['id']]];
            }
        }
        if ($best === null) {
            $json = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $note = $known
                ? ['UPDATE stats_hot_views SET last_used = ? WHERE fields = ?', [time(), $json]]
                : ['INSERT OR IGNORE INTO stats_hot_views (last_used, fields) VALUES (?, ?)', [time(), $json]];
        }
        if ($note !== null) {
            // A note, not worth waiting for: the next report will leave it.
            $timeout = (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn();
            try {
                $pdo->exec('PRAGMA busy_timeout = 100');
                $pdo->prepare($note[0])->execute($note[1]);
            } catch (\Throwable $e) {
            } finally {
                $pdo->exec("PRAGMA busy_timeout = $timeout");
            }
        }
        return $best;
    }

    /**
     * How the rollup can answer a report, or null: read the clicks.
     *
     * @param string   $alias   the report's alias of clicks
     * @param string[] $fields  every expression over clicks it groups or filters
     *                          by, each exactly as it stands in the SQL. Campaign
     *                          scope and the safe-page rule need not be listed.
     * @param bool $anyFields   false when the report needs more of a click than
     *                          stats_hot_view_clicks keeps
     */
    function orbitraHotPlan(PDO $pdo, string $alias, array $fields, ?string $fromUtc, ?string $toUtc, string $tz, bool $readsFrozen = true, bool $anyFields = true): ?array
    {
        $always = ['campaign_id', 'is_safe_page', 'created_at'];
        $columns = [];
        $own = [];
        $byTime = false;
        foreach (array_unique($fields) as $field) {
            if (str_contains((string) preg_replace("/'(?:[^']|'')*'/", "''", $field), 'orbitra_')) {
                return null;    // computed by PHP: neither a trigger nor the cron can
            }
            $reads = orbitraHotColumnsOf($field, $alias);
            $byTime = $byTime || in_array('created_at', $reads, true);
            $columns = array_merge($columns, $reads);
            if (array_diff($reads, $always)) {
                $own[$field] = orbitraHotOutsideQuotes($field, static fn($sql) => (string) preg_replace('/\b' . $alias . '\./', 'clicks.', $sql));
            }
        }
        foreach (['stats_hot_place', 'stats_hot_device'] as $table) {
            if (!array_diff($columns, $always, orbitraHotKeys($table))) {
                $hot = orbitraHotPeriod($pdo, $fromUtc, $toUtc, $byTime ? $tz : null, $readsFrozen);
                return $hot === null ? null : ['table' => $table] + $hot;
            }
        }
        if (!$anyFields || count(array_unique($own)) > ORBITRA_HOT_VIEW_FIELDS || getenv('ORBITRA_HOT_STATS') === '0' || !orbitraHotEnabled($pdo)) {
            return null;
        }
        $view = orbitraHotFindView($pdo, array_values(array_unique($own)));
        $hot = $view === null ? null : orbitraHotPeriod($pdo, $fromUtc, $toUtc, $byTime ? $tz : null, $readsFrozen, $view['id']);
        if ($hot === null) {
            return null;
        }
        // A plain column compares by its type (offer_id = '101' finds 101), the
        // untyped v1..v4 do not: give the type back. Expressions have none.
        $types = null;
        $names = [];
        foreach ($own as $field => $canonical) {
            $name = $alias . '.v' . (array_search($canonical, $view['fields'], true) + 1);
            if (preg_match('/^clicks\.(\w+)$/', $canonical, $m)) {
                $types ??= array_column($pdo->query('PRAGMA table_info(clicks)')->fetchAll(PDO::FETCH_ASSOC), 'type', 'name');
                if (preg_match('/INT|TEXT|REAL/i', (string) ($types[$m[1]] ?? ''), $type)) {
                    $name = "CAST($name AS " . (strtoupper($type[0]) === 'INT' ? 'INTEGER' : strtoupper($type[0])) . ')';
                }
            }
            $names[$field] = $name;
        }
        return ['table' => 'stats_hot_view_rows', 'view' => $view['id'], 'names' => $names] + $hot;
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
        if ($budgetSeconds <= 0) {
            return $result;     // the queue took the whole tick
        }
        // The freeze owns the conversions table until its rebuild is done.
        if (orbitraStatsSetting($pdo, 'conversions_rebuild_state', 'done') !== 'done') {
            return $result;
        }
        $until = $startedAt + $budgetSeconds;
        $isOn = orbitraHotEnabled($pdo);
        $version = orbitraStatsSetting($pdo, 'stats_hot_state', '');
        $wanted = orbitraHotWanted($pdo, $isOn);
        // On paper but not in fact: a trigger is missing. Copies of clicks it
        // should have kept right may be wrong, so everything starts over.
        $isBroken = $version !== '' && ($version !== ORBITRA_HOT_VERSION || !$isOn);
        if (!$wanted || $isBroken) {
            if ($version !== '') {
                orbitraHotDisable($pdo);
                return $result;     // the tables go on a later tick
            }
            orbitraHotPurge($pdo, $until);
            return $result;
        }
        if (!$isOn) {
            // Tables of an earlier run first have to go.
            if (!orbitraHotPurge($pdo, $until)) {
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
        foreach (['stats_hot_view_hours', 'stats_hot_view_rows', 'stats_hot_view_clicks'] as $table) {
            // By view: that is how these are indexed.
            orbitraHotDeleteRows($pdo, $table, "view_id IN (SELECT id FROM stats_hot_views) AND hour_utc < $first", $until);
        }

        orbitraHotSyncViews($pdo, $until);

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
        $next = $pdo->prepare('SELECT h.hour_utc, v.id, v.fields
            FROM stats_hot_views v CROSS JOIN stats_hot_hours h
            LEFT JOIN stats_hot_view_hours vh ON vh.view_id = v.id AND vh.hour_utc = h.hour_utc
            WHERE v.status = 1 AND h.state = 1 AND COALESCE(vh.state, 0) != 1 AND COALESCE(vh.built_at, 0) < ?
            ORDER BY (COALESCE(vh.built_at, 0) > 0), h.hour_utc DESC LIMIT 1');
        $viewHours = 0;
        while (microtime(true) < $until) {
            $next->execute([time() - ORBITRA_HOT_COOLDOWN_SECONDS]);
            $work = $next->fetch(PDO::FETCH_NUM);
            $next->closeCursor();
            if (!$work) {
                break;
            }
            $viewHours += (int) orbitraHotBuildView($pdo, (int) $work[1], json_decode($work[2], true), (int) $work[0]);
        }

        orbitraHotNoteSize($pdo);
        $counts = $pdo->query('SELECT COALESCE(SUM(state = 1), 0), COALESCE(SUM(state != 1), 0) FROM stats_hot_hours')->fetch(PDO::FETCH_NUM);
        [$result['ready'], $result['stale']] = [(int) $counts[0], (int) $counts[1]];
        if ($log !== null) {
            $log("hot rollup: {$result['built']} hours built, {$result['ready']} ready, {$result['stale']} to go; $viewHours hours of other report fields");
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
    function orbitraHotPeriod(PDO $pdo, ?string $fromUtc, ?string $toUtc, ?string $bucketTz = null, bool $readsFrozen = true, ?int $view = null): ?array
    {
        if (getenv('ORBITRA_HOT_STATS') === '0' || !orbitraHotEnabled($pdo) || ($bucketTz !== null && orbitraTzOffsetSeconds($bucketTz) % 3600 !== 0)) {
            return null;
        }
        // Frozen hours belong to the other rollup. A report that does not read
        // that one gets their clicks, as far as they are still there.
        $from = max($fromUtc ?? '', $readsFrozen ? (orbitraStatsSeamUtc($pdo) ?? '') : '');
        $to = $toUtc ?? "\u{10FFFF}";     // sorts after any text a broken date may hold
        $fromTs = $from !== '' ? strtotime($from . ' UTC') : 0;
        $toTs = $toUtc === null ? 253402300800 : strtotime($to . ' UTC');
        if ($fromTs === false || $toTs === false || $toTs <= $fromTs) {
            return null;
        }
        if ($from === '' && $toUtc === null && $pdo->query('SELECT 1 FROM clicks WHERE created_at IS NULL LIMIT 1')->fetchColumn()) {
            return null;    // "all time" counts clicks without a date, the parts would not
        }
        // Whole hours only; a day edge inside an hour is read from the clicks.
        $ready = 'hour_utc >= ' . (int) ceil($fromTs / 3600) . ' AND hour_utc < ' . intdiv($toTs, 3600) . ' AND state = 1'
            . ($view !== null ? " AND hour_utc IN (SELECT hour_utc FROM stats_hot_view_hours WHERE view_id = $view AND state = 1)" : '');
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
    function orbitraHotFrom(array $hot, string $part, string $alias): string
    {
        if ($part === 'raw') {
            return "({$hot['ranges']}) hot_r CROSS JOIN clicks $alias ON $alias.created_at >= hot_r.lo AND $alias.created_at < hot_r.hi";
        }
        $view = isset($hot['view']) ? " AND b.view_id = {$hot['view']}" : '';
        $table = $part === 'hot' ? ($hot['table'] ?? 'stats_hot_place') : ($view !== '' ? 'stats_hot_view_clicks' : 'stats_hot_clicks');
        return "(SELECT b.* FROM (SELECT hour_utc AS h FROM stats_hot_hours WHERE {$hot['ready']}) hot_h
                 CROSS JOIN $table b ON b.hour_utc = hot_h.h$view) $alias";
    }

    /**
     * FROM source with every click of the period that has an event (and, in hours
     * that are not ready, the others too): for reports that join conversions.
     * Not for plans with a view.
     */
    function orbitraHotEventClicks(array $hot, string $alias): string
    {
        $columns = implode(', ', array_map(static fn($c) => "src.$c", orbitraHotClickColumns()));
        return "(SELECT $columns FROM " . orbitraHotFrom($hot, 'event', 'src') . " UNION ALL SELECT $columns FROM " . orbitraHotFrom($hot, 'raw', 'src') . ") $alias";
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
     *        [name, expression over $alias + joins, expression over the frozen rollup];
     *        a 4th item is what the clicks with events add to the rollup's part
     *        (by default: everything for conversion figures, nothing for others)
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
        string $common = ''
    ): string {
        $raw = $rollup = $event = [];
        foreach ($columns as $column) {
            [$name, $rawExpr, $frozenExpr] = $column;
            $isEvent = preg_match('/\b(cv|cva|cvt|rr|rra|pv|icv|isv|acv)\.|pwa_screen_views|\bis_conversion\b/', $rawExpr) === 1
                || str_contains($frozenExpr, 'real_rev');     // a plain 0 without revenue records
            $raw[] = "$rawExpr AS $name";
            $rollup[] = (!isset($column[3]) && ($isEvent || $rawExpr === '0') ? '0' : orbitraHotExpr($frozenExpr)) . " AS $name";
            $event[] = ($column[3] ?? ($isEvent ? $rawExpr : '0')) . " AS $name";
        }
        // On the rollup a field is a ready column, not the expression.
        $named = static fn(string $sql): string => strtr($sql, $hot['names'] ?? []);
        $part = static fn(string $part, array $selects, string $joins, string $keys, string $where, string $groupBy): string
            => "SELECT $keys" . implode(', ', $selects) . ' FROM ' . orbitraHotFrom($hot, $part, $alias) . " $common $joins $where $groupBy";
        return $part('raw', $raw, $joins, $keySelect, orbitraHotRawWhere($where), $groupBy)
            . ' UNION ALL ' . $part('hot', $rollup, '', $named($keySelect), $named($where), $named($groupBy))
            . ' UNION ALL ' . $part('event', $event, $joins, $named($keySelect), $named($where), $named($groupBy));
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
