<?php
/**
 * The campaign's price (Finance tab) as spend: per click, per result, link
 * price first, and which old prices migration 102 holds back.
 *
 * Usage: php tests/campaign_cost_test.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/lib/http.php';
require_once dirname(__DIR__) . '/core/click_logger.php';
require_once dirname(__DIR__) . '/core/CampaignCost.php';

$failures = 0;
function check($condition, string $label): void
{
    global $failures;
    echo ($condition ? 'PASS: ' : 'FAIL: ') . $label . "\n";
    if (!$condition) {
        $failures++;
    }
}
$row = static fn(string $model, $value, array $ctx = [], int $apply = 1) => orbitraBuildClickRow(
    $ctx + ['campaign' => ['cost_model' => $model, 'cost_value' => $value, 'cost_apply' => $apply]])['cost'] ?? null;
check($row('CPC', '0.12') === 0.12 && $row('CPM', 3) === 0.003, 'CPC and CPM');
check($row('CPuC', 0.2, ['uniq_campaign' => 1]) === 0.2 && $row('CPuC', 0.2, ['uniq_campaign' => 0]) === null, 'CPuC: only a unique click');
check($row('CPA', 10) === null && $row('CPC', 0) === null && $row('CPC', 5, [], 0) === null, 'nothing for models by result, zero and a held price');
check($row('CPC', 0.12, ['parameters_json' => '{"cost":"0.5"}']) === 0.5 && $row('CPC', 0.12, ['parameters_json' => '{"cost":"{cost}"}']) === 0.12, 'the price in the link wins, an unfilled macro does not');

$harness = new OrbitraTestHarness(dirname(__DIR__));
$harness->useProductionRouter();
$harness->start();
try {
    $harness->get('/nonexistent-boot-probe');
    $pdo = $harness->getPdo();
    $pdo->exec("INSERT INTO campaigns (id, name, alias, token, state, is_archived, cost_model, cost_value) VALUES
        (760001, 'Click', 'cc1', 'cctok1', 'active', 0, 'CPC', 0.25), (760002, 'A', 'cc2', 'cctok2', 'active', 0, 'CPA', 4),
        (760003, 'S', 'cc3', 'cctok3', 'active', 0, 'CPS', 6), (760004, 'R', 'cc4', 'cctok4', 'active', 0, 'RevShare', 40)");
    $pdo->exec("INSERT INTO streams (campaign_id, name, type, schema_type, action_payload, is_active, weight) VALUES (760001, 's', 'regular', 'redirect', 'https://example.com/', 1, 100)");
    $harness->getWithHeaders('/cc1', ['User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0 Safari/537.36']);
    $cost = $pdo->query('SELECT cost FROM clicks WHERE campaign_id = 760001')->fetchAll(PDO::FETCH_COLUMN);
    check(count($cost) === 1 && (float) $cost[0] === 0.25, 'a visit to the campaign link carries its price ' . json_encode($cost));

    $costOf = static fn(string $id) => (float) $pdo->query("SELECT cost FROM clicks WHERE id = '$id'")->fetchColumn();
    foreach ([760002, 760003, 760004] as $c) {
        $pdo->exec("INSERT INTO clicks (id, campaign_id, ip, created_at) VALUES ('cc$c', $c, '1.1.1.1', datetime('now', '+1 minute')), ('old$c', $c, '1.1.1.1', '2020-01-01 00:00:00')");
        foreach (['cc', 'old'] as $p) {
            $pdo->exec("INSERT INTO conversions (click_id, tid, status, payout, campaign_id) VALUES ('$p$c', 'x', 'lead', 50, $c)");
        }
    }
    check([$costOf('cc760002'), $costOf('cc760003'), $costOf('cc760004')] === [4.0, 0.0, 20.0], 'a lead: CPA pays, CPS does not, RevShare takes its percent');
    $pdo->exec("UPDATE conversions SET status = 'sale' WHERE click_id LIKE 'cc76%'");
    check($costOf('cc760003') === 6.0, 'approved: CPS pays');
    $pdo->exec("UPDATE conversions SET status = 'rejected' WHERE click_id LIKE 'cc76%'");
    check([$costOf('cc760002'), $costOf('cc760003'), $costOf('cc760004')] === [0.0, 0.0, 0.0], 'rejected: nothing is owed');
    check($costOf('old760002') === 0.0, 'clicks from before the update keep their spend');

    // --- spend known better is never touched
    $pdo->exec("INSERT INTO clicks (id, campaign_id, ip, created_at, cost) VALUES ('link2', 760002, '1.1.1.1', datetime('now', '+1 minute'), 0.5), ('link3', 760003, '1.1.1.1', datetime('now', '+1 minute'), 0.75), ('imp2', 760002, '1.1.1.1', datetime('now', '+1 minute'), 0)");
    foreach (['link2', 'link3', 'imp2'] as $c) {
        $pdo->exec("INSERT INTO conversions (click_id, tid, status, payout) VALUES ('$c', 'y', 'lead', 50)");
    }
    check([$costOf('link2'), $costOf('link3'), $costOf('imp2')] === [0.5, 0.75, 4.0], 'a price from the link survives a conversion');
    $pdo->exec("UPDATE clicks SET cost = 3.33 WHERE id = 'imp2'");
    $pdo->exec("UPDATE conversions SET status = 'rejected' WHERE click_id IN ('link2', 'link3', 'imp2')");
    check([$costOf('link2'), $costOf('link3'), $costOf('imp2')] === [0.5, 0.75, 3.33], 'imported spend survives a changed status');
    $pdo->exec("INSERT INTO clicks (id, campaign_id, ip, created_at) VALUES ('two', 760002, '1.1.1.1', datetime('now', '+1 minute')), ('neg', 760004, '1.1.1.1', datetime('now', '+1 minute'))");
    $pdo->exec("INSERT INTO conversions (click_id, tid, status, payout) VALUES ('two', 'a', 'lead', 1), ('two', 'b', 'sale', 1), ('neg', 'a', 'sale', -100)");
    $was = $costOf('two');
    $pdo->exec("DELETE FROM conversions WHERE click_id = 'two' AND tid = 'a'");
    check($was === 8.0 && $costOf('two') === 4.0 && $costOf('neg') === 0.0, 'two conversions, one deleted; a refund is not negative spend');

    // --- a frozen hour: the totals reports read move too
    $pdo->exec("INSERT INTO clicks (id, campaign_id, ip, created_at) VALUES ('frz', 760002, '1.1.1.1', datetime('now', '+1 minute'))");
    $hour = (int) $pdo->query("SELECT CAST(strftime('%s', created_at) / 3600 AS INTEGER) FROM clicks WHERE id = 'frz'")->fetchColumn();
    $pdo->exec("INSERT INTO stats_place_country (hour_utc, campaign_id, stream_id, offer_id, landing_id, source_id, country_id, is_safe) VALUES ($hour, 760002, 0, 0, 0, 0, 0, 0)");
    $pdo->exec("UPDATE settings SET value = '$hour' WHERE key = 'stats_frozen_through_hour'");
    $pdo->exec("INSERT INTO conversions (click_id, tid, status, payout) VALUES ('frz', 'z', 'sale', 50)");
    $micro = static fn() => (int) $pdo->query("SELECT cost_micro FROM stats_place_country WHERE hour_utc = $hour AND campaign_id = 760002")->fetchColumn();
    $a = $micro();
    $pdo->exec("UPDATE conversions SET status = 'trash' WHERE click_id = 'frz'");
    check($a === 4000000 && $micro() === 0, "frozen totals follow the conversion ($a)");
    $pdo->exec("UPDATE settings SET value = '0' WHERE key = 'stats_frozen_through_hour'");
    $pdo->exec("DELETE FROM stats_place_country");

    // --- a cost import takes over from the price
    $pdo->exec("INSERT INTO campaigns (id, name, alias, token, state, is_archived, cost_model, cost_value) VALUES (760020, 'Imp', 'cc20', 't20', 'active', 0, 'CPC', 0.5)");
    for ($i = 1; $i <= 5; $i++) {
        $pdo->exec("INSERT INTO clicks (id, campaign_id, ip, created_at, cost) VALUES ('i$i', 760020, '1.1.1.1', datetime('now', '+1 minute'), " . ($i <= 3 ? 1 : 0.5) . ")");
    }
    $day = [gmdate('Y-m-d H:i:s', time() - 3600), gmdate('Y-m-d H:i:s', time() + 3600)];
    $pdo->exec("INSERT INTO clicks (id, campaign_id, ip, created_at, cost, parameters_json) VALUES ('ilink', 760020, '1.1.1.1', datetime('now', '+1 minute'), 0.5, '{\"cost\":\"0.5\"}'), ('ilater', 760020, '1.1.1.1', datetime('now', '+1 day'), 0.5, '{}')");
    orbitraCampaignCostYield($pdo, [['ids' => ['i1', 'i2', 'i3'], 'from' => $day[0], 'to' => $day[1]]]);
    check($costOf('ilink') === 0.5 && $costOf('ilater') === 0.5, 'import: a price from the link and days it does not cover stay');
    $pdo->exec("DELETE FROM clicks WHERE id IN ('ilink', 'ilater')");
    check((float) $pdo->query('SELECT SUM(cost) FROM clicks WHERE campaign_id = 760020')->fetchColumn() === 3.0
        && (int) $pdo->query('SELECT cost_apply FROM campaigns WHERE id = 760020')->fetchColumn() === 0, 'import: the campaign shows the account\'s 3.00, not 4.00');

    // Paid by result: unmatched clicks give up what conversions added.
    $pdo->exec("INSERT INTO campaigns (id, name, alias, token, state, is_archived, cost_model, cost_value) VALUES (760022, 'ImpA', 'cc22', 't22', 'active', 0, 'CPA', 5)");
    $pdo->exec("INSERT INTO clicks (id, campaign_id, ip, created_at) VALUES ('ca', 760022, '1.1.1.1', datetime('now', '+1 minute')), ('cb', 760022, '1.1.1.1', datetime('now', '+1 minute')), ('cc', 760022, '1.1.1.1', datetime('now', '+2 day'))");
    $pdo->exec("INSERT INTO conversions (click_id, tid, status, payout) VALUES ('ca', 'q', 'sale', 9), ('cb', 'q', 'sale', 9), ('cc', 'q', 'sale', 9)");
    $pdo->exec("UPDATE clicks SET cost = 3 WHERE id = 'ca'");
    orbitraCampaignCostYield($pdo, [['ids' => ['ca'], 'from' => $day[0], 'to' => $day[1]]]);
    check([$costOf('ca'), $costOf('cb'), $costOf('cc')] === [3.0, 0.0, 5.0], 'import: conversion prices step back too');
    $pdo->exec("UPDATE conversions SET status = 'rejected' WHERE click_id IN ('ca', 'cb', 'cc')");
    check([$costOf('ca'), $costOf('cb'), $costOf('cc')] === [3.0, 0.0, 0.0], 'a rejected conversion gives its part back after the price is off');

    // --- a conversion between the two steps of freezing an hour
    require_once dirname(__DIR__) . '/core/ReportMetrics.php';
    require_once dirname(__DIR__) . '/core/stats_freeze.php';
    $pdo->exec("INSERT INTO campaigns (id, name, alias, token, state, is_archived, cost_model, cost_value) VALUES (760023, 'Race', 'cc23', 't23', 'active', 0, 'CPA', 4)");
    $pdo->exec("INSERT INTO clicks (id, campaign_id, ip, created_at, cost) VALUES ('race', 760023, '1.1.1.1', datetime('now', '+3 hour'), 0), ('race2', 760023, '1.1.1.1', datetime('now', '+3 hour'), 0)");
    $pdo->exec("INSERT INTO conversions (click_id, tid, status, payout) VALUES ('race2', 'r', 'sale', 9)");
    $hour = intdiv(time() + 3 * 3600, 3600);
    $read = orbitraStatsReadHourMetrics($pdo, $hour);
    $pdo->exec("INSERT INTO conversions (click_id, tid, status, payout) VALUES ('race', 'r', 'sale', 9)");
    orbitraStatsCommitFrozenHour($pdo, $hour, $read);
    $sum = static fn(string $t) => (int) $pdo->query("SELECT SUM(cost_micro) FROM $t WHERE campaign_id = 760023")->fetchColumn();
    $frozen = [$sum('stats_place_country'), $sum('stats_device')];
    $pdo->exec("UPDATE conversions SET status = 'rejected' WHERE click_id = 'race'");
    check($frozen === [8000000, 8000000] && $sum('stats_place_country') === 4000000 && $sum('stats_device') === 4000000, 'freezing: nothing lost, nothing below zero ' . json_encode($frozen));
    $pdo->exec("UPDATE settings SET value = '0' WHERE key = 'stats_frozen_through_hour'");
    foreach (['stats_place_country', 'stats_device'] as $t) {
        $pdo->exec("DELETE FROM $t");
    }

    // --- the pixel path
    $pdo->exec("INSERT INTO campaigns (id, name, alias, token, state, is_archived, cost_model, cost_value) VALUES (760021, 'Px', 'cc21', 't21', 'active', 0, 'CPC', 0.35)");
    $harness->getWithHeaders('/pixel.gif?campaign_id=760021', ['User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0']);
    check((float) $pdo->query('SELECT cost FROM clicks WHERE campaign_id = 760021')->fetchColumn() === 0.35, 'the pixel carries the price');

    // --- migration: which old prices start to work by themselves
    // As an interrupted update leaves it: the column is there, the mark is not.
    foreach (['conv_campaign_cost_ins', 'conv_campaign_cost_upd', 'conv_campaign_cost_del'] as $t) {
        $pdo->exec("DROP TRIGGER $t");
    }
    $pdo->exec("DELETE FROM settings WHERE key = 'campaign_cost_since'");
    $pdo->exec('UPDATE campaigns SET cost_apply = 1');
    $pdo->exec("INSERT INTO campaigns (id, name, alias, token, state, is_archived, cost_model, cost_value) VALUES
        (760011, 'ok', 'cm1', 't1', 'active', 0, 'CPC', 0.3), (760012, 'huge', 'cm2', 't2', 'active', 0, 'CPC', 25),
        (760013, 'payout', 'cm3', 't3', 'active', 0, 'CPC', 2), (760014, 'imported', 'cm4', 't4', 'active', 0, 'CPC', 0.3)");
    $pdo->exec("INSERT INTO clicks (id, campaign_id, ip, cost) VALUES ('m13', 760013, '1.1.1.1', 0), ('m14', 760014, '1.1.1.1', 0.7)");
    $pdo->exec("INSERT INTO conversions (click_id, tid, status, payout, campaign_id) VALUES ('m13', 'x', 'sale', 2, 760013)");
    $pdo->exec("UPDATE conversions SET payout = 'abc' WHERE click_id = 'cc760003'");
    $pdo->exec('PRAGMA user_version = 101');
    $harness->get('/nonexistent-migrate-probe'); // the panel's own upgrade
    check((int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name LIKE 'conv_campaign_cost_%'")->fetchColumn() === 3, 'the upgrade restores the triggers');
    $apply = $pdo->query('SELECT id, cost_apply FROM campaigns WHERE id BETWEEN 760002 AND 760014')->fetchAll(PDO::FETCH_KEY_PAIR);
    check(array_map('intval', $apply) === [760002 => 0, 760003 => 0, 760004 => 0, 760011 => 1, 760012 => 0, 760013 => 0, 760014 => 0], 'migration holds back payouts, models by result and doubled spend ' . json_encode($apply));

    // --- saving: untouched stays held, a changed or confirmed price works
    $pdo->prepare("INSERT INTO users (username, password, role) VALUES ('ccadm', ?, 'admin')")->execute([password_hash('x', PASSWORD_DEFAULT)]);
    $pdo->prepare('INSERT INTO user_api_keys (user_id, api_key, key_name, permissions) VALUES (?, ?, ?, ?)')->execute([(int) $pdo->lastInsertId(), 'cckey_1234567890', 'k', 'write']);
    $save = static function (array $extra) use ($harness, $pdo): int {
        $harness->postWithHeaders('/api.php?action=save_campaign', json_encode($extra + ['id' => 760012, 'name' => 'huge', 'alias' => 'cm2', 'cost_model' => 'CPC', 'cost_value' => 25, 'streams' => []]),
            ['Content-Type: application/json', 'Authorization: Bearer cckey_1234567890']);
        return (int) $pdo->query('SELECT cost_apply FROM campaigns WHERE id = 760012')->fetchColumn();
    };
    check($save(['cost_apply' => 0]) === 0, 'saving something else does not confirm the price');
    check($save(['cost_apply' => 1]) === 1, 'the confirmation works');
    $pdo->exec('UPDATE campaigns SET cost_apply = 0 WHERE id = 760012');
    check($save(['cost_value' => 0.4]) === 1, 'a new amount works without a confirmation');

    // --- who may not see spend cannot change it
    $pdo->exec("UPDATE campaigns SET cost_apply = 0, cost_value = 25 WHERE id = 760012");
    $pdo->prepare("INSERT INTO users (username, password, role, is_active, permissions_json) VALUES ('cclim', ?, 'user', 1, ?)")->execute([password_hash('x', PASSWORD_DEFAULT),
        json_encode(['campaigns' => ['access' => 'full'], 'finance' => ['show_costs' => false]])]);
    $pdo->prepare('INSERT INTO user_api_keys (user_id, api_key, key_name, permissions) VALUES (?, ?, ?, ?)')->execute([(int) $pdo->lastInsertId(), 'cclim_1234567890', 'k', 'write']);
    $res = $harness->postWithHeaders('/api.php?action=save_campaign', json_encode(['id' => 760012, 'name' => 'renamed', 'alias' => 'cm2', 'cost_model' => 'CPM', 'cost_apply' => 1, 'streams' => []]),
        ['Content-Type: application/json', 'Authorization: Bearer cclim_1234567890']);
    $c = $pdo->query('SELECT name, cost_model, cost_value, cost_apply FROM campaigns WHERE id = 760012')->fetch(PDO::FETCH_NUM);
    check($c[0] === 'renamed' && $c[1] === 'CPC' && (float) $c[2] === 25.0 && (int) $c[3] === 0, 'hidden spend: the price stays as it was ' . json_encode($c));

    $harness->postWithHeaders('/api.php?action=save_campaign', json_encode(['name' => 'by limited', 'alias' => 'cclimnew', 'cost_model' => 'CPC', 'cost_value' => 12.5, 'streams' => []]),
        ['Content-Type: application/json', 'Authorization: Bearer cclim_1234567890']);
    check((float) $pdo->query("SELECT cost_value FROM campaigns WHERE alias = 'cclimnew'")->fetchColumn() === 0.0, 'hidden spend: no price on a new campaign either');

    // --- a copy keeps the price held
    $harness->postWithHeaders('/api.php?action=copy_campaign', json_encode(['id' => 760012]), ['Content-Type: application/json', 'Authorization: Bearer cckey_1234567890']);
    check((string) $pdo->query("SELECT cost_apply FROM campaigns WHERE name LIKE 'Copy #% renamed'")->fetchColumn() === '0', 'a copy of a held price is held');
} catch (\Throwable $e) {
    check(false, 'unexpected exception: ' . $e->getMessage() . ' @' . $e->getLine());
} finally {
    $harness->stop();
}
echo $failures === 0 ? "Campaign cost tests passed\n" : "$failures check(s) FAILED\n";
exit($failures === 0 ? 0 : 1);
