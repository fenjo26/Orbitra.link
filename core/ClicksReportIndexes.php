<?php
// core/ClicksReportIndexes.php
//
// Report indexes on clicks that the offers and landings lists need
// (migration 97). Both lists LEFT JOIN clicks on offer_id / landing_id plus
// the period on created_at. Migration 19 gave campaigns their
// (campaign_id, created_at) index, but nothing gave one to offers or
// landings on installs created by config.php (database.sql's
// idx_clicks_offer_id never reached them). Without it SQLite answers the
// join with an AUTOMATIC index — rebuilt over the clicks table on every
// request, every dashboard poll. On a 5 GB clicks table the Offers block
// simply never loaded.
//
// Like idx_clicks_ip_ua_created (migration 55), the build never runs inside a
// web request: CREATE INDEX holds the write lock for minutes on a big table.
// cli/click_spool_cron.php calls orbitraClicksReportIndexStep() once per tick;
// clicks keep spooling while the lock is held and are replayed right after.
// One index per tick keeps each lock window to a single build.

if (!function_exists('orbitraClicksReportIndexes')) {
    /** name => CREATE INDEX statement, in build order. */
    function orbitraClicksReportIndexes(): array
    {
        return [
            'idx_clicks_offer_created'   => 'CREATE INDEX IF NOT EXISTS idx_clicks_offer_created ON clicks(offer_id, created_at)',
            'idx_clicks_landing_created' => 'CREATE INDEX IF NOT EXISTS idx_clicks_landing_created ON clicks(landing_id, created_at)',
        ];
    }
}

if (!function_exists('orbitraClicksReportIndexStep')) {
    /**
     * Builds at most ONE missing report index. Driven by the settings flag
     * clicks_report_index_state ('pending' -> 'done'); absent flag = nothing
     * to do, so a database that never ran migration 97 is left alone.
     *
     * A failed build (disk full, I/O error) sets clicks_report_index_retry_at
     * one hour out: a build that dies after minutes must not be retried every
     * minute. The disk check up front defers the same way.
     *
     * @param string|null $dbFile the SQLite file, for the free-space check
     * @return string|null the index built this call, or null
     */
    function orbitraClicksReportIndexStep(PDO $pdo, ?string $dbFile = null, ?callable $log = null): ?string
    {
        $log = $log ?? static function (string $m): void {};
        $setting = static function (string $key) use ($pdo) {
            $stmt = $pdo->prepare('SELECT value FROM settings WHERE key = ?');
            $stmt->execute([$key]);
            $v = $stmt->fetchColumn();
            $stmt->closeCursor();
            return $v;
        };
        $put = static function (string $key, string $value) use ($pdo): void {
            $pdo->prepare('INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)')->execute([$key, $value]);
        };

        if ($setting('clicks_report_index_state') !== 'pending') {
            return null;
        }
        $retryAt = (int) $setting('clicks_report_index_retry_at');
        if ($retryAt > time()) {
            return null;
        }

        $existing = [];
        foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'clicks'")->fetchAll(PDO::FETCH_COLUMN) as $n) {
            $existing[(string) $n] = true;
        }

        $built = null;
        foreach (orbitraClicksReportIndexes() as $name => $sql) {
            if (isset($existing[$name])) {
                continue;
            }
            // The new B-tree is written before the old pages are freed; with
            // the disk nearly full the build fails after minutes of holding
            // the write lock. A third of the database file is a generous
            // upper bound for a two-column integer/text index.
            if ($dbFile !== null && is_file($dbFile)) {
                $free = @disk_free_space(dirname($dbFile));
                $need = (int) (filesize($dbFile) / 3);
                if ($free !== false && $free < $need) {
                    $put('clicks_report_index_retry_at', (string) (time() + 3600));
                    $log("$name build deferred: " . round($free / 1048576) . ' MB free, needs ~' . round($need / 1048576) . ' MB');
                    return null;
                }
            }
            $log("Building $name (one-time; blocks writes while it runs)...");
            $started = microtime(true);
            try {
                $pdo->exec($sql);
            } catch (\Throwable $e) {
                // A lock conflict fails fast and may leave the back-off
                // unwritable too — then the next tick simply tries again.
                try {
                    $put('clicks_report_index_retry_at', (string) (time() + 3600));
                } catch (\Throwable $ignored) {
                }
                $log("$name build failed, retry later: " . $e->getMessage());
                return null;
            }
            $log("$name built in " . round(microtime(true) - $started, 1) . ' s');
            $existing[$name] = true;
            $built = $name;
            if ($name === 'idx_clicks_offer_created' && isset($existing['idx_clicks_offer_id'])) {
                // database.sql installs carry clicks(offer_id): a strict
                // prefix of the new index, so every click insert was paying
                // for a B-tree no query needs anymore.
                try {
                    $pdo->exec('DROP INDEX IF EXISTS idx_clicks_offer_id');
                } catch (\Throwable $e) {
                    // Harmless to keep; retried with the next build.
                }
            }
            break; // one build per tick
        }

        $allBuilt = true;
        foreach (array_keys(orbitraClicksReportIndexes()) as $name) {
            if (!isset($existing[$name])) {
                $allBuilt = false;
                break;
            }
        }
        if ($allBuilt) {
            $put('clicks_report_index_state', 'done');
            $pdo->prepare("DELETE FROM settings WHERE key = 'clicks_report_index_retry_at'")->execute();
        }
        return $built;
    }
}
