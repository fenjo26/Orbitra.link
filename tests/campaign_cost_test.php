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

    // --- migration: which old prices start to work by themselves
    foreach (['conv_campaign_cost_ins', 'conv_campaign_cost_upd', 'conv_campaign_cost_del'] as $t) {
        $pdo->exec("DROP TRIGGER $t");
    }
    $pdo->exec('ALTER TABLE campaigns DROP COLUMN cost_apply');
    $pdo->exec("INSERT INTO campaigns (id, name, alias, token, state, is_archived, cost_model, cost_value) VALUES
        (760011, 'ok', 'cm1', 't1', 'active', 0, 'CPC', 0.3), (760012, 'huge', 'cm2', 't2', 'active', 0, 'CPC', 25),
        (760013, 'payout', 'cm3', 't3', 'active', 0, 'CPC', 2), (760014, 'imported', 'cm4', 't4', 'active', 0, 'CPC', 0.3)");
    $pdo->exec("INSERT INTO clicks (id, campaign_id, ip, cost) VALUES ('m13', 760013, '1.1.1.1', 0), ('m14', 760014, '1.1.1.1', 0.7)");
    $pdo->exec("INSERT INTO conversions (click_id, tid, status, payout, campaign_id) VALUES ('m13', 'x', 'sale', 2, 760013)");
    orbitraCampaignCostMigrate($pdo);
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
} catch (\Throwable $e) {
    check(false, 'unexpected exception: ' . $e->getMessage() . ' @' . $e->getLine());
} finally {
    $harness->stop();
}
echo $failures === 0 ? "Campaign cost tests passed\n" : "$failures check(s) FAILED\n";
exit($failures === 0 ? 0 : 1);
