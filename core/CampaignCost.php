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
// conversions.campaign_cost keeps what each conversion added.
//
// The campaign's price never competes with spend known better: a price in the
// link wins, the triggers leave alone a click whose spend they did not write,
// and a cost import switches the price off (orbitraCampaignCostYield).
//
// campaigns.cost_apply = 0 means "saved before the field worked, and looks like
// a mistake or a second source of spend": not used until someone saves it again.

/** Spend of one new click by its campaign's price, 0 when it is not per click. */
function orbitraCampaignClickCost(array $campaign, ?int $uniqueInCampaign): float
{
    $value = is_numeric($campaign['cost_value'] ?? null) ? (float) $campaign['cost_value'] : 0.0;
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
    require_once __DIR__ . '/ReportMetrics.php';
    $columns = array_column($pdo->query('PRAGMA table_info(conversions)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('campaign_cost', $columns, true)) {
        $pdo->exec('ALTER TABLE conversions ADD COLUMN campaign_cost REAL');
    }
    $model = "UPPER(TRIM(c.cost_model))";
    // What one conversion costs by the campaign's price.
    $price = static function (string $r) use ($model): string {
        $bad = orbitraConversionStatusMatchSql("$r.status", 'rejected') . ' OR ' . orbitraConversionStatusMatchSql("$r.status", 'trash');
        $sale = orbitraConversionStatusMatchSql("$r.status", 'sale') . ' OR ' . orbitraConversionStatusMatchSql("$r.status", 'deposit');
        return "CASE WHEN $bad THEN 0.0
            WHEN $model = 'CPA' THEN c.cost_value
            WHEN $model = 'CPS' THEN CASE WHEN $sale THEN c.cost_value ELSE 0.0 END
            ELSE MAX(0.0, c.cost_value / 100.0 * COALESCE($r.payout, 0)) END";
    };
    // The click's spend is exactly what its conversions added so far, i.e.
    // nobody else (link, import, a person) has written it. $extra: the row that
    // is already gone from the table when a DELETE trigger runs.
    $own = static fn(string $r, string $extra = '0'): string => "ABS(COALESCE(k.cost, 0) - $extra
        - (SELECT COALESCE(SUM(o.campaign_cost), 0) FROM conversions o WHERE o.click_id = k.id)) < 0.000001";
    // Clicks made before the field started to work keep the spend they had.
    $since = "k.created_at >= COALESCE((SELECT value FROM settings WHERE key = 'campaign_cost_since'), '9999')";

    [$placeKey, $deviceKey, $gate] = orbitraStatsRowKeys();
    // Move the click, and the frozen totals when its hour is already folded.
    $move = static function (string $r, string $delta, string $if) use ($placeKey, $deviceKey, $gate): string {
        $micro = "CAST(ROUND(($delta) * 1000000, 0) AS INTEGER)";
        return "
        UPDATE stats_place_country SET cost_micro = cost_micro + $micro WHERE $if AND {$placeKey($r)} AND {$gate($r)};
        UPDATE stats_device SET cost_micro = cost_micro + $micro WHERE $if AND {$deviceKey($r)} AND {$gate($r)};
        UPDATE clicks SET cost = COALESCE(cost, 0) + ($delta) WHERE id = $r.click_id AND $if;";
    };
    $set = static fn(string $extraCondition): string => "
        UPDATE conversions SET campaign_cost = (SELECT {$price('NEW')} FROM clicks k JOIN campaigns c ON c.id = k.campaign_id WHERE k.id = NEW.click_id)
        WHERE id = NEW.id AND EXISTS (
            SELECT 1 FROM clicks k JOIN campaigns c ON c.id = k.campaign_id
            WHERE k.id = NEW.click_id AND $since AND c.cost_apply = 1
              AND typeof(c.cost_value) IN ('integer', 'real') AND c.cost_value > 0
              AND $model IN ('CPA', 'CPS', 'REVSHARE') AND {$own('NEW')}$extraCondition);";
    $now = '(SELECT COALESCE(campaign_cost, 0) FROM conversions WHERE id = NEW.id)';
    // A rejected conversion gives its part back even if the price has been
    // switched off or changed since, or the click itself is long deleted.
    $bad = orbitraConversionStatusMatchSql('NEW.status', 'rejected') . ' OR ' . orbitraConversionStatusMatchSql('NEW.status', 'trash');
    $refund = "
        UPDATE conversions SET campaign_cost = 0 WHERE id = NEW.id AND ($bad) AND COALESCE(campaign_cost, 0) <> 0
          AND (NOT EXISTS (SELECT 1 FROM clicks k WHERE k.id = NEW.click_id)
               OR EXISTS (SELECT 1 FROM clicks k WHERE k.id = NEW.click_id AND {$own('NEW')}));";

    $ddl = [
        'ins' => ['INSERT', $set('') . $move('NEW', $now, "$now <> 0")],
        // Changed by as much as the conversion's own part changed: 0 when the
        // click's spend is not ours.
        'upd' => ['UPDATE OF status, payout', $refund . $set('') . $move('NEW', "$now - COALESCE(OLD.campaign_cost, 0)", "$now <> COALESCE(OLD.campaign_cost, 0)")],
        'del' => ['DELETE', $move('OLD', '-OLD.campaign_cost',
            "COALESCE(OLD.campaign_cost, 0) <> 0 AND (NOT EXISTS (SELECT 1 FROM clicks k WHERE k.id = OLD.click_id)
                OR EXISTS (SELECT 1 FROM clicks k WHERE k.id = OLD.click_id AND {$own('OLD', 'OLD.campaign_cost')}))")],
    ];
    foreach ($ddl as $name => [$event, $body]) {
        $pdo->exec("DROP TRIGGER IF EXISTS conv_campaign_cost_$name");
        $pdo->exec("CREATE TRIGGER conv_campaign_cost_$name AFTER $event ON conversions BEGIN $body END");
    }
}

/** Campaigns whose own price is in use, by id. */
function orbitraCampaignCostPriced(PDO $pdo): array
{
    try {
        return array_column($pdo->query("SELECT id, cost_model, cost_value, cost_apply FROM campaigns
            WHERE cost_apply = 1 AND typeof(cost_value) IN ('integer', 'real') AND cost_value > 0")->fetchAll(PDO::FETCH_ASSOC), null, 'id');
    } catch (\Throwable $e) {
        return []; // a database without the column yet
    }
}

/**
 * Real spend has arrived from an ad account or a cost service. The campaign's
 * own price steps back: it is held (cost_apply = 0), and within the time the
 * spend covers it is taken off the clicks the spend did not reach — otherwise
 * the campaign would show both.
 *
 * @param array<array{ids: array, from: string, to: string}> $spans click ids
 *        that got spend, with the UTC bounds [from, to) of the day it was for
 */
function orbitraCampaignCostYield(PDO $pdo, array $spans): void
{
    $priced = $spans ? orbitraCampaignCostPriced($pdo) : [];
    if (!$priced) {
        return;
    }
    $reached = [];
    $times = [];
    foreach ($spans as $span) {
        foreach (array_chunk($span['ids'], 500) as $chunk) {
            $st = $pdo->prepare('SELECT id, campaign_id FROM clicks WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $st->execute($chunk);
            while ($r = $st->fetch(PDO::FETCH_NUM)) {
                if (isset($priced[$r[1]])) {
                    $reached[$r[1]][(string) $r[0]] = true;
                    $times[$r[1]][$span['from'] . '|' . $span['to']] = [$span['from'], $span['to']];
                }
            }
        }
    }
    if (!$reached) {
        return;
    }
    require_once __DIR__ . '/click_logger.php';
    $ownTransaction = !$pdo->inTransaction();
    if ($ownTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $since = "created_at >= COALESCE((SELECT value FROM settings WHERE key = 'campaign_cost_since'), '9999')";
        foreach ($times as $campaign => $intervals) {
            $price = orbitraCampaignClickCost($priced[$campaign], 1);
            $find = $price > 0
                ? $pdo->prepare("SELECT id, parameters_json FROM clicks WHERE campaign_id = ? AND created_at >= ? AND created_at < ? AND $since
                                 AND COALESCE(fee, 0) = 0 AND ABS(COALESCE(cost, 0) - $price) < 0.0000001")
                // Paid by result: the click's spend is what its conversions added.
                : $pdo->prepare("SELECT id, NULL FROM clicks WHERE campaign_id = ? AND created_at >= ? AND created_at < ? AND $since AND cost > 0
                                 AND ABS(cost - (SELECT COALESCE(SUM(campaign_cost), 0) FROM conversions WHERE click_id = clicks.id)) < 0.000001");
            $drop = [];
            foreach ($intervals as [$from, $to]) {
                $find->execute([$campaign, $from, $to]);
                while ($r = $find->fetch(PDO::FETCH_NUM)) {
                    // The same amount in the link is the source's word, not ours.
                    if (!isset($reached[$campaign][(string) $r[0]]) && ($r[1] === null || orbitraClickCost((string) $r[1]) <= 0)) {
                        $drop[] = (string) $r[0];
                    }
                }
            }
            foreach (array_chunk($drop, 500) as $chunk) {
                $in = implode(',', array_fill(0, count($chunk), '?'));
                $pdo->prepare("UPDATE clicks SET cost = 0 WHERE id IN ($in)")->execute($chunk);
                $pdo->prepare("UPDATE conversions SET campaign_cost = 0 WHERE campaign_cost <> 0 AND click_id IN ($in)")->execute($chunk);
            }
            $pdo->prepare('UPDATE campaigns SET cost_apply = 0 WHERE id = ?')->execute([$campaign]);
        }
        if ($ownTransaction) {
            $pdo->commit();
        }
    } catch (\Throwable $e) {
        if ($ownTransaction) {
            $pdo->rollBack();
        }
        // The import itself is what matters; leave a trace.
        error_log('Orbitra campaign price did not step back: ' . $e->getMessage());
    }
}

/**
 * Migration 102. Every campaign's price starts to work for new clicks, except
 * where switching it on silently would most likely show spend that never was:
 *   - a "price per click" that is really a payout: not below what one paid
 *     conversion of the campaign brings, or too large for any click;
 *   - a model paid by result (CPA, CPS, RevShare): in the Russian panel the
 *     field was called "reward model", so it may hold the campaign's income;
 *   - the campaign has had spend from another source.
 *
 * One transaction, with campaign_cost_since as the "done" mark: an interrupted
 * update starts over instead of leaving every doubtful price switched on.
 */
function orbitraCampaignCostMigrate(PDO $pdo): void
{
    $done = $pdo->query("SELECT 1 FROM settings WHERE key = 'campaign_cost_since'")->fetchColumn();
    $ownTransaction = !$pdo->inTransaction();
    if ($ownTransaction) {
        $pdo->exec('BEGIN IMMEDIATE');
    }
    try {
        $columns = array_column($pdo->query('PRAGMA table_info(campaigns)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('cost_apply', $columns, true)) {
            $pdo->exec('ALTER TABLE campaigns ADD COLUMN cost_apply INTEGER DEFAULT 1');
        }
        if (!$done) {
            orbitraCampaignCostHoldDoubtful($pdo);
            $pdo->prepare("INSERT OR IGNORE INTO settings (key, value) VALUES ('campaign_cost_since', ?)")->execute([gmdate('Y-m-d H:i:s')]);
        }
        orbitraCampaignCostTriggers($pdo);
        if ($ownTransaction) {
            $pdo->exec('COMMIT');
        }
    } catch (\Throwable $e) {
        if ($ownTransaction) {
            $pdo->exec('ROLLBACK');
        }
        throw $e;
    }
}

function orbitraCampaignCostHoldDoubtful(PDO $pdo): void
{
    // Too large for any click: over 5 dollars, in the tracker's currency.
    // Stored rates only, a migration must not wait for the network; the
    // figures are for the currencies the panel offered before this version.
    require_once __DIR__ . '/CurrencyRates.php';
    $currency = CurrencyRates::trackerCurrency($pdo);
    $rate = CurrencyRates::storedRate($pdo, $currency) ?? ['EUR' => 0.93, 'RUB' => 83, 'UAH' => 45][$currency] ?? null;
    $tooMuch = $rate !== null ? 5 * $rate : INF;

    $hold = [];
    $unsure = [];
    foreach ($pdo->query("SELECT id, cost_model, cost_value FROM campaigns
                          WHERE typeof(cost_value) IN ('integer', 'real') AND cost_value > 0")->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $perClick = orbitraCampaignClickCost($c, 1);
        if ($perClick <= 0 || $perClick > $tooMuch) {
            $hold[(int) $c['id']] = true;
        } else {
            $unsure[(int) $c['id']] = $perClick;
        }
    }
    if ($unsure) {
        // One pass over each table, however many campaigns there are.
        foreach ($pdo->query("SELECT campaign_id, AVG(payout) FROM conversions
                              WHERE typeof(payout) IN ('integer', 'real') AND payout > 0 GROUP BY campaign_id")->fetchAll(PDO::FETCH_NUM) as $r) {
            if (isset($unsure[(int) $r[0]]) && $unsure[(int) $r[0]] >= (float) $r[1]) {
                $hold[(int) $r[0]] = true;
            }
        }
        try {
            foreach ($pdo->query('SELECT DISTINCT campaign_id FROM stats_place_country WHERE cost_micro > 0')->fetchAll(PDO::FETCH_NUM) as $r) {
                $hold[(int) $r[0]] = true;
            }
        } catch (\Throwable $e) {
            // No rollups on this install: the raw clicks below say it.
        }
        $spent = $pdo->prepare('SELECT 1 FROM clicks WHERE campaign_id = ? AND cost > 0 LIMIT 1');
        foreach (array_keys(array_diff_key($unsure, $hold)) as $id) {
            $spent->execute([$id]);
            if ($spent->fetchColumn()) {
                $hold[$id] = true;
            }
            $spent->closeCursor();
        }
    }
    $set = $pdo->prepare('UPDATE campaigns SET cost_apply = 0 WHERE id = ?');
    foreach (array_keys($hold) as $id) {
        $set->execute([$id]);
    }
}
