<?php
// core/ClickRevenue.php
//
// clicks.is_conversion / clicks.revenue — the per-click postback totals that
// Telegram reports, the Telegram bot, Zone Killer rules and a few legacy
// widgets read. They are derived from the conversions table ONLY: the
// Revenue Aggregator's "real" revenue lives in revenue_records and is reported
// separately (Real Revenue / Real ROI), never folded in here — the same FTD
// arriving both by postback and from the partner's cabinet would otherwise be
// counted twice.
//
// Shared by postback.php, the status remap in api.php and the schema
// migration that cleans aggregator amounts out of clicks.revenue.

if (!function_exists('orbitraClickTotalsStatuses')) {
    /**
     * Statuses that make a click a conversion / count toward its revenue:
     * the built-ins plus conversion types flagged record_conversion /
     * record_revenue.
     *
     * @return array{0: string[], 1: string[]} [conversion statuses, revenue statuses]
     */
    function orbitraClickTotalsStatuses(PDO $pdo): array
    {
        $convStatuses = ['sale', 'deposit', 'lead'];
        $revStatuses = ['sale', 'deposit', 'lead', 'registration'];
        try {
            $rows = $pdo->query('SELECT name, record_conversion, record_revenue FROM conversion_types')->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            $rows = []; // Older schema without custom conversion types.
        }
        foreach ($rows as $row) {
            if (!empty($row['record_conversion'])) {
                $convStatuses[] = (string) $row['name'];
            }
            if (!empty($row['record_revenue'])) {
                $revStatuses[] = (string) $row['name'];
            }
        }
        return [array_values(array_unique($convStatuses)), array_values(array_unique($revStatuses))];
    }

    /**
     * Recompute clicks.is_conversion and clicks.revenue from the conversions
     * of each given click.
     *
     * @param string[] $clickIds
     */
    function orbitraRecomputeClickTotals(PDO $pdo, array $clickIds): void
    {
        $clickIds = array_values(array_unique(array_filter(array_map('strval', $clickIds), 'strlen')));
        if (!$clickIds) {
            return;
        }
        [$convStatuses, $revStatuses] = orbitraClickTotalsStatuses($pdo);
        $inConv = implode(',', array_fill(0, count($convStatuses), '?'));
        $inRev = implode(',', array_fill(0, count($revStatuses), '?'));

        $totals = $pdo->prepare("
            SELECT
                SUM(CASE WHEN status IN ($inConv) THEN 1 ELSE 0 END) AS is_conv,
                SUM(CASE WHEN status IN ($inRev) AND payout > 0 THEN payout ELSE 0 END) AS total_rev
            FROM conversions WHERE click_id = ?
        ");
        $update = $pdo->prepare('UPDATE clicks SET is_conversion = ?, revenue = ? WHERE id = ?');

        foreach ($clickIds as $clickId) {
            $totals->execute(array_merge($convStatuses, $revStatuses, [$clickId]));
            $row = $totals->fetch(PDO::FETCH_ASSOC) ?: [];
            $totals->closeCursor();
            $update->execute([
                ((int) ($row['is_conv'] ?? 0)) > 0 ? 1 : 0,
                (float) ($row['total_rev'] ?? 0),
                $clickId,
            ]);
        }
    }
}
