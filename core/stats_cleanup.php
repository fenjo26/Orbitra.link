<?php
/**
 * Manual statistics cleanup — Settings → "Очистка статистики" (admin only).
 *
 * Reports read two stores: raw `clicks` / `conversions` for hours after the
 * freeze watermark and the hourly rollups (stats_place_country /
 * stats_device) for hours at or below it. Deleting raw rows alone would
 * leave every frozen hour in the reports, so each scope clears both sides:
 *
 *  - conversions: DELETE by conversion time; the conv_stats_del trigger
 *    already takes each one back out of its frozen rollup bucket.
 *  - clicks: DELETE raw clicks before the cutoff AND the rollup rows of those
 *    hours (rollups also carry the conversion counters of those clicks —
 *    without their clicks they have nowhere to be reported). The watermark is
 *    then moved up to the cutoff, so the freeze never re-folds the emptied
 *    hours out of the conversions that outlive their clicks.
 *  - all: both of the above.
 *
 * The cutoff is aligned to a whole UTC hour so the raw and rollup sides agree
 * exactly; days = 0 means everything.
 */

if (!function_exists('orbitraStatsCleanup')) {

    /**
     * @param string $scope 'clicks' | 'conversions' | 'all'
     * @param int    $days  delete data older than this many days; 0 = all of it
     * @return array{clicks: int, conversions: int, rollup_rows: int, cutoff: ?string}
     */
    function orbitraStatsCleanup(PDO $pdo, string $scope, int $days, ?int $now = null): array
    {
        if (!in_array($scope, ['clicks', 'conversions', 'all'], true)) {
            throw new InvalidArgumentException('Unknown cleanup scope');
        }
        if ($days < 0 || $days > 3650) {
            throw new InvalidArgumentException('Invalid days');
        }
        $now = $now ?? time();
        $currentHour = intdiv($now, 3600);
        // Exclusive bound: everything strictly before this hour goes.
        $cutoffHour = $days > 0 ? intdiv($now - $days * 86400, 3600) : $currentHour + 1;
        $cutoff = gmdate('Y-m-d H:i:s', $cutoffHour * 3600);

        $withClicks = $scope !== 'conversions';
        $withConversions = $scope !== 'clicks';

        if ($withClicks) {
            // Until the migration-86 rebuild drops the FK, a click delete could
            // cascade into conversions — the same guard cleanup_cron.php keeps.
            $rebuild = '';
            try {
                $rebuild = (string) $pdo->query("SELECT value FROM settings WHERE key = 'conversions_rebuild_state'")->fetchColumn();
            } catch (\Throwable $e) {
            }
            if (in_array($rebuild, ['pending', 'copying'], true)) {
                throw new RuntimeException('conversions_rebuild_pending');
            }
        }

        $result = ['clicks' => 0, 'conversions' => 0, 'rollup_rows' => 0, 'cutoff' => $days > 0 ? $cutoff : null];

        if ($withClicks) {
            // Rollups first: the conversion deletes below then find no frozen
            // bucket to decrement for these hours, which is the intended end state.
            foreach (['stats_place_country', 'stats_device'] as $table) {
                try {
                    $stmt = $pdo->prepare("DELETE FROM {$table} WHERE hour_utc < ?");
                    $stmt->execute([$cutoffHour]);
                    $result['rollup_rows'] += $stmt->rowCount();
                } catch (\Throwable $e) {
                    // Pre-2.1 install without rollup tables: nothing to clear.
                }
            }
        }

        $whereSql = $days > 0 ? 'created_at < ?' : '1 = 1';
        $params = $days > 0 ? [$cutoff] : [];

        if ($withConversions) {
            $result['conversions'] = orbitraStatsCleanupChunked($pdo, 'conversions', $whereSql, $params);
        }
        if ($withClicks) {
            $result['clicks'] = orbitraStatsCleanupChunked($pdo, 'clicks', $whereSql, $params);

            // Treat the emptied hours as frozen. Capped below the current hour
            // so clicks arriving right after an "all time" clear are read raw.
            $newWatermark = min($cutoffHour, $currentHour) - 1;
            $pdo->prepare("UPDATE settings SET value = ?, updated_at = datetime('now')
                           WHERE key = 'stats_frozen_through_hour' AND CAST(value AS INTEGER) < ?")
                ->execute([(string) $newWatermark, $newWatermark]);
        }

        return $result;
    }

    /**
     * Delete in rowid chunks, one implicit transaction each, so the tracker's
     * click writes are never blocked behind one multi-million-row statement.
     */
    function orbitraStatsCleanupChunked(PDO $pdo, string $table, string $whereSql, array $params, int $chunk = 5000): int
    {
        $stmt = $pdo->prepare("DELETE FROM {$table} WHERE rowid IN (SELECT rowid FROM {$table} WHERE {$whereSql} LIMIT {$chunk})");
        $total = 0;
        do {
            $stmt->execute($params);
            $deleted = $stmt->rowCount();
            $total += $deleted;
        } while ($deleted >= $chunk);
        return $total;
    }
}
