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
 * Two narrower tools sit next to it: one campaign's clicks + conversions for
 * the last N hours (orbitraStatsCleanupCampaign) and hand-picked conversions
 * (orbitraDeleteConversions).
 *
 * The cutoff is aligned to a whole UTC hour so the raw and rollup sides agree
 * exactly; days = 0 means everything.
 */

require_once __DIR__ . '/conversion_clicks.php';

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
            orbitraStatsCleanupAssertNoRebuild($pdo);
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
            orbitraKeepConvertedClicks($pdo, $whereSql, $params);
            $result['clicks'] = orbitraStatsCleanupChunked($pdo, 'clicks', $whereSql, $params);

            // Treat the emptied hours as frozen. Capped below the current hour
            // so clicks arriving right after an "all time" clear are read raw.
            $newWatermark = min($cutoffHour, $currentHour) - 1;
            $pdo->prepare("UPDATE settings SET value = ?, updated_at = datetime('now')
                           WHERE key = 'stats_frozen_through_hour' AND CAST(value AS INTEGER) < ?")
                ->execute([(string) $newWatermark, $newWatermark]);
        }
        orbitraPurgeOrphanConversionClicks($pdo);

        return $result;
    }

    /**
     * One campaign's statistics — for a test run through a live campaign
     * ("click from the ad cabinet, whole chain, then wipe it"). Always clicks
     * and conversions together: conversions without their clicks would hang
     * in the reports with nothing to attach to.
     *
     * The window is "the last N hours", aligned DOWN to a whole UTC hour so
     * the raw rows and the campaign's rollup rows of the same hours go
     * together. A conversion belongs to the window by its CLICK's time, so a
     * late conversion (rebill) of an older, real click survives. The global
     * freeze watermark is not touched: frozen hours lose this campaign's
     * rollup rows, unfrozen ones simply have nothing left to fold.
     *
     * @param int $hours 0 = the campaign's whole history
     * @return array{clicks: int, conversions: int, rollup_rows: int, since: ?string}
     */
    function orbitraStatsCleanupCampaign(PDO $pdo, int $campaignId, int $hours, ?int $now = null): array
    {
        if ($campaignId <= 0) {
            throw new InvalidArgumentException('Invalid campaign');
        }
        if ($hours < 0 || $hours > 87600) {
            throw new InvalidArgumentException('Invalid hours');
        }
        $now = $now ?? time();
        $sinceHour = $hours > 0 ? intdiv($now - $hours * 3600, 3600) : null;
        $since = $sinceHour !== null ? gmdate('Y-m-d H:i:s', $sinceHour * 3600) : null;

        orbitraStatsCleanupAssertNoRebuild($pdo);

        $result = ['clicks' => 0, 'conversions' => 0, 'rollup_rows' => 0, 'since' => $since];

        // Rollups first, as in the global cleanup: the conversion deletes
        // below then find no frozen bucket of these hours to decrement.
        foreach (['stats_place_country', 'stats_device'] as $table) {
            try {
                $sql = "DELETE FROM {$table} WHERE campaign_id = ?" . ($sinceHour !== null ? ' AND hour_utc >= ?' : '');
                $stmt = $pdo->prepare($sql);
                $stmt->execute($sinceHour !== null ? [$campaignId, $sinceHour] : [$campaignId]);
                $result['rollup_rows'] += $stmt->rowCount();
            } catch (\Throwable $e) {
                // Pre-2.1 install without rollup tables: nothing to clear.
            }
        }

        if ($since !== null) {
            // Conversions are kept apart from the window of their click; the
            // click_id branch catches rows whose denorm snapshot is missing.
            $convWhere = '(campaign_id = ? AND COALESCE(click_created_at, created_at) >= ?)
                OR click_id IN (SELECT id FROM clicks WHERE campaign_id = ? AND created_at >= ?)';
            $convParams = [$campaignId, $since, $campaignId, $since];
            $clickWhere = 'campaign_id = ? AND created_at >= ?';
            $clickParams = [$campaignId, $since];
        } else {
            $convWhere = 'campaign_id = ? OR click_id IN (SELECT id FROM clicks WHERE campaign_id = ?)';
            $convParams = [$campaignId, $campaignId];
            $clickWhere = 'campaign_id = ?';
            $clickParams = [$campaignId];
        }

        $result['conversions'] = orbitraStatsCleanupChunked($pdo, 'conversions', $convWhere, $convParams);
        $result['clicks'] = orbitraStatsCleanupChunked($pdo, 'clicks', $clickWhere, $clickParams);
        orbitraPurgeOrphanConversionClicks($pdo);

        return $result;
    }

    /**
     * Hand-picked conversions (a test lead, a duplicate). The delete trigger
     * takes each one out of its frozen rollup bucket; the clicks they hung on
     * get is_conversion / revenue recomputed from what remains.
     *
     * @param int[] $ids
     * @return array{conversions: int, rows: array<int, array<string, mixed>>}
     */
    function orbitraDeleteConversions(PDO $pdo, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
        if (!$ids) {
            throw new InvalidArgumentException('No conversions selected');
        }
        if (count($ids) > 500) {
            throw new InvalidArgumentException('Too many conversions at once');
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $select = $pdo->prepare("SELECT id, click_id, campaign_id, status, payout, created_at FROM conversions WHERE id IN ($in)");
        $select->execute($ids);
        $rows = $select->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            return ['conversions' => 0, 'rows' => []];
        }

        $pdo->beginTransaction();
        try {
            $delete = $pdo->prepare("DELETE FROM conversions WHERE id IN ($in)");
            $delete->execute($ids);
            $deleted = $delete->rowCount();
            require_once __DIR__ . '/ClickRevenue.php';
            orbitraRecomputeClickTotals($pdo, array_column($rows, 'click_id'));
            orbitraPurgeOrphanConversionClicks($pdo);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        return ['conversions' => $deleted, 'rows' => $rows];
    }

    /**
     * Until the migration-86 rebuild drops the FK, a click delete could
     * cascade into conversions — the same guard cleanup_cron.php keeps.
     */
    function orbitraStatsCleanupAssertNoRebuild(PDO $pdo): void
    {
        $rebuild = '';
        try {
            $rebuild = (string) $pdo->query("SELECT value FROM settings WHERE key = 'conversions_rebuild_state'")->fetchColumn();
        } catch (\Throwable $e) {
        }
        if (in_array($rebuild, ['pending', 'copying'], true)) {
            throw new RuntimeException('conversions_rebuild_pending');
        }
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
