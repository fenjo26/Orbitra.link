<?php
// core/CampaignCost.php
//
// The price set in the campaign editor (Finance tab: model + amount) as spend
// on the campaign's clicks. Until 2.6 the two fields were saved and never read.
//
//   CPC / CPV   the amount on every click
//   CPuC        the amount on a click that is unique for the campaign
//   CPM         a thousandth on every click: the tracker sees visits, not
//               impressions, so one visit counts as one impression
//   CPA         the amount for every conversion of the click
//   CPS         the amount for every approved sale or deposit
//   RevShare    that percent of what the click earned
//
// The first four are written with the click (core/click_logger.php). The last
// three depend on what happens later, so database triggers write them: they
// cover every way a conversion arrives — postback, CRM, bot, import, by hand.
//
// A price in the link (cost={cost}) wins over the campaign's; cost import and
// "Update costs" replace whatever the click holds.
//
// campaigns.cost_apply = 0 means "saved before the field worked, and looks like
// a mistake or a second source of spend": not used until someone saves it again.

require_once __DIR__ . '/ReportMetrics.php';

/** Spend of one new click by its campaign's price, 0 when it is not per click. */
function orbitraCampaignClickCost(array $campaign, ?int $uniqueInCampaign): float
{
    $value = (float) ($campaign['cost_value'] ?? 0);
    if ($value <= 0 || (int) ($campaign['cost_apply'] ?? 1) !== 1) {
        return 0.0;
    }
    switch (strtoupper(trim((string) ($campaign['cost_model'] ?? 'CPC')))) {
        case '':
        case 'CPC':
        case 'CPV':
            return $value;
        case 'CPUC':
            return $uniqueInCampaign === 0 ? 0.0 : $value;
        case 'CPM':
            return $value / 1000;
        default:
            return 0.0;
    }
}

/** (Re)creates the triggers of the models paid by result. Idempotent. */
function orbitraCampaignCostTriggers(PDO $pdo): void
{
    $bad = orbitraConversionStatusMatchSql('cv.status', 'rejected') . ' OR ' . orbitraConversionStatusMatchSql('cv.status', 'trash');
    $sale = orbitraConversionStatusMatchSql('cv.status', 'sale') . ' OR ' . orbitraConversionStatusMatchSql('cv.status', 'deposit');
    // Clicks made before the field started to work keep the spend they had.
    $body = static fn(string $row): string => "
        UPDATE clicks SET cost = (
            SELECT CASE UPPER(c.cost_model)
                WHEN 'CPA' THEN c.cost_value * (SELECT COUNT(*) FROM conversions cv WHERE cv.click_id = clicks.id AND NOT ($bad))
                WHEN 'CPS' THEN c.cost_value * (SELECT COUNT(*) FROM conversions cv WHERE cv.click_id = clicks.id AND ($sale))
                ELSE c.cost_value / 100.0 * (SELECT COALESCE(SUM(cv.payout), 0) FROM conversions cv WHERE cv.click_id = clicks.id AND NOT ($bad))
            END FROM campaigns c WHERE c.id = clicks.campaign_id)
        WHERE id = $row.click_id
          AND created_at >= COALESCE((SELECT value FROM settings WHERE key = 'campaign_cost_since'), '9999')
          AND EXISTS (SELECT 1 FROM campaigns c WHERE c.id = clicks.campaign_id AND c.cost_apply = 1 AND c.cost_value > 0
                      AND UPPER(c.cost_model) IN ('CPA', 'CPS', 'REVSHARE'));";
    foreach (['ins' => ['INSERT', 'NEW'], 'upd' => ['UPDATE OF status, payout', 'NEW'], 'del' => ['DELETE', 'OLD']] as $name => [$event, $row]) {
        $pdo->exec("DROP TRIGGER IF EXISTS conv_campaign_cost_$name");
        $pdo->exec("CREATE TRIGGER conv_campaign_cost_$name AFTER $event ON conversions BEGIN {$body($row)} END");
    }
}

/**
 * Migration 102. Every campaign's price starts to work for new clicks, except
 * where switching it on silently would most likely show spend that never was:
 *   - a "price per click" that is really a payout: not below what one paid
 *     conversion of the campaign brings, or too large for any click;
 *   - a model paid by result (CPA, CPS, RevShare): in the Russian panel the
 *     field was called "reward model", so it may hold the campaign's income;
 *   - spend already arrives another way, and unmatched clicks would get both.
 */
function orbitraCampaignCostMigrate(PDO $pdo): void
{
    $columns = array_column($pdo->query('PRAGMA table_info(campaigns)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('cost_apply', $columns, true)) {
        $pdo->exec('ALTER TABLE campaigns ADD COLUMN cost_apply INTEGER DEFAULT 1');
        // Too large for any click: over 5 dollars, in the tracker's currency.
        // Stored rates only, a migration must not wait for the network; the
        // figures are for the currencies the panel offered before this version.
        require_once __DIR__ . '/CurrencyRates.php';
        $currency = CurrencyRates::trackerCurrency($pdo);
        $rate = CurrencyRates::storedRate($pdo, $currency) ?? ['EUR' => 0.93, 'RUB' => 83, 'UAH' => 45][$currency] ?? null;
        $tooMuch = $rate !== null ? 5 * $rate : INF;
        $hold = $pdo->prepare('UPDATE campaigns SET cost_apply = 0 WHERE id = ?');
        $payout = $pdo->prepare('SELECT AVG(payout) FROM conversions WHERE campaign_id = ? AND payout > 0');
        $spend = $pdo->prepare("SELECT 1 FROM clicks WHERE campaign_id = ? AND created_at >= datetime('now', '-30 days') AND cost > 0 LIMIT 1");
        foreach ($pdo->query('SELECT id, cost_model, cost_value FROM campaigns WHERE cost_value > 0')->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $id = (int) $c['id'];
            $perClick = orbitraCampaignClickCost($c, 1);
            $payout->execute([$id]);
            $average = (float) $payout->fetchColumn();
            $spend->execute([$id]);
            if ($perClick <= 0 || $perClick > $tooMuch || ($average > 0 && $perClick >= $average) || $spend->fetchColumn()) {
                $hold->execute([$id]);
            }
        }
    }
    $pdo->prepare("INSERT OR IGNORE INTO settings (key, value) VALUES ('campaign_cost_since', ?)")->execute([gmdate('Y-m-d H:i:s')]);
    orbitraCampaignCostTriggers($pdo);
}
