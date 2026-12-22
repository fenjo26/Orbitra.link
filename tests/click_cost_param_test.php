<?php
/**
 * cost= in the link becomes the click's cost (what reports sum), on every
 * click entry point; anything that is not a sane price does not.
 *
 * Usage: php tests/click_cost_param_test.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/lib/http.php';
require_once dirname(__DIR__) . '/core/click_logger.php';

$failures = 0;
function check($condition, string $label): void
{
    global $failures;
    echo ($condition ? 'PASS: ' : 'FAIL: ') . $label . "\n";
    if (!$condition) {
        $failures++;
    }
}

foreach ([['0.11', 0.11], ['0,11', 0.11], ['.5', 0.5], ['2', 2.0], ['0', 0.0], ['{cost}', 0.0], ['0ю11', 0.0],
    ['-5', 0.0], ['1e9', 0.0], ['10001', 0.0], ['', 0.0], [['1'], 0.0]] as [$raw, $want]) {
    check(orbitraClickCost(json_encode(['cost' => $raw])) === $want, 'cost=' . json_encode($raw, JSON_UNESCAPED_UNICODE) . " → $want");
}
check(!array_key_exists('cost', orbitraBuildClickRow(['parameters_json' => '{}'])), 'no cost: the column is not written');

$harness = new OrbitraTestHarness(dirname(__DIR__));
$harness->useProductionRouter();
$harness->start();
try {
    $pdo = $harness->getPdo();
    $cid = 730001;
    $token = 'cost' . bin2hex(random_bytes(8));
    $pdo->prepare("INSERT INTO traffic_sources (id, name, parameters_json) VALUES (?, 'S', ?)")
        ->execute([$cid, json_encode([['alias' => 'cost', 'param' => 'bid', 'macro' => '{bid}']])]);
    $pdo->prepare("INSERT INTO campaigns (id, name, alias, token, state, is_archived, source_id) VALUES (?, 'Cost', 'costcamp', ?, 'active', 0, ?)")->execute([$cid, $token, $cid]);
    $pdo->prepare("INSERT INTO offers (id, name, url, is_local, state, is_archived) VALUES (?, 'O', 'https://offer.example/', 0, 'active', 0)")->execute([$cid + 1]);
    $pdo->prepare("INSERT INTO streams (id, campaign_id, offer_id, name, type, position, schema_type, is_active, collect_clicks) VALUES (?, ?, ?, 'S', 'regular', 1, 'redirect', 1, 1)")->execute([$cid + 2, $cid, $cid + 1]);
    $harness->setSetting('click_debounce_seconds', '0');
    $n = 0;
    foreach ([
        'campaign link' => '/costcamp?cost=0.11',
        'source parameter mapped to cost' => '/costcamp?bid=0.11',
        'click.php' => "/click.php?token=$token&cost=0.11",
        'Click API' => "/click_api/v3?token=$token&cost=0.11",
    ] as $label => $path) {
        file_get_contents($harness->getBaseUrl() . $path, false, stream_context_create(['http' => [
            'follow_location' => 0, 'ignore_errors' => true, 'timeout' => 15,
            'header' => "User-Agent: Mozilla/5.0 Cost\r\nX-Forwarded-For: 203.0.113." . (50 + $n)]]));
        $n++;
        $row = $pdo->query("SELECT COUNT(*) c, SUM(cost) s FROM clicks WHERE campaign_id = $cid")->fetch(PDO::FETCH_ASSOC);
        check((int) $row['c'] === $n && abs((float) $row['s'] - 0.11 * $n) < 1e-9, "$label: the click carries its cost");
    }
} catch (\Throwable $e) {
    check(false, 'unexpected exception: ' . $e->getMessage());
} finally {
    $harness->stop();
}

echo $failures === 0 ? "Click cost tests passed\n" : "$failures check(s) FAILED\n";
exit($failures === 0 ? 0 : 1);
