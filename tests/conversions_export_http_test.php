<?php
/**
 * tests/conversions_export_http_test.php
 *
 * The conversion log's CSV must hold every conversion of the filters. It used
 * to be built in the browser from the loaded page, so a period of many days
 * came out as its 50 newest rows.
 *
 *     php tests/conversions_export_http_test.php
 */

$repoRoot = dirname(__DIR__);
require_once $repoRoot . '/tests/lib/http.php';

$testPassed = true;
function assertTrue($condition, string $message): void {
    global $testPassed;
    if (!$condition) { fwrite(STDERR, "FAILED: $message\n"); $testPassed = false; }
    else { echo "✓ $message\n"; }
}

$harness = new OrbitraTestHarness($repoRoot);
$harness->useProductionRouter();
$harness->start();

try {
    $pdo = $harness->getPdo();
    $user = $pdo->prepare("INSERT INTO users (username, password, role, is_active, permissions_json) VALUES (?, ?, ?, 1, ?)");
    $user->execute(['ce_admin', password_hash('pass123', PASSWORD_DEFAULT), 'admin', '{}']);

    $resp = $harness->postWithHeaders('/api.php?action=login', json_encode(['username' => 'ce_admin', 'password' => 'pass123']), ['Content-Type: application/json']);
    preg_match('/ORBITRASESSID=([^;]+)/', $resp['headers']['Set-Cookie'] ?? '', $m);
    $cookie = 'Cookie: ORBITRASESSID=' . ($m[1] ?? '');

    $pdo->exec("INSERT INTO campaigns (id, name, alias) VALUES (501, 'Dating, \"Main\"', 'ce_501'), (502, 'Other', 'ce_502')");
    $ins = $pdo->prepare("INSERT INTO conversions (click_id, tid, status, payout, currency, campaign_id, created_at) VALUES (?, ?, 'lead', 1.5, 'USD', ?, ?)");
    $clk = $pdo->prepare("INSERT INTO clicks (id, campaign_id, ip, language, region, city, device_type, os, browser, user_agent, referer, parameters_json, created_at)
        VALUES (?, 501, '1.1.1.1', ?, 'Bavaria', 'Munich', 'Mobile', 'Android', 'Chrome', 'UA/1', 'https://ref.example/', ?, '2026-12-16 08:00:00')");
    $clk->execute(['ce_16_1', 'de', '{"sub_id_1":"abc","utm_source":"fb","cost":"0.7","Status":"x","=bad":"1","Имя креатива":"К-7","Ad name":"A, 1","my-param":"h"}']);
    $clk->execute(['ce_16_2', 'ru', 'not json']);
    $clk->execute(['ce_16_3', 'Unknown', '{}']);
    // 13 days, 20 a day: far more than one page of the log.
    for ($day = 16; $day <= 28; $day++) {
        for ($i = 0; $i < 20; $i++) {
            $ins->execute(["ce_{$day}_$i", $i === 0 ? '=1+1' : "t{$day}_$i", 501, sprintf('2026-12-%02d 12:%02d:00', $day, $i)]);
        }
    }
    $ins->execute(['ce_before', 'x1', 501, '2026-12-15 12:00:00']);
    $ins->execute(['ce_other', 'x2', 502, '2026-12-20 12:00:00']);

    $filters = 'campaign_id=501&date_from=2026-12-16&date_to=2026-12-28&timezone=UTC';
    $list = json_decode($harness->getWithHeaders("/api.php?action=conversions&per_page=50&$filters", [$cookie])['body'], true);
    assertTrue(count($list['data'] ?? []) === 50 && ($list['pagination']['total'] ?? 0) === 260, 'the log still pages: 50 of 260');
    $page6 = json_decode($harness->getWithHeaders("/api.php?action=conversions&per_page=50&page=6&$filters", [$cookie])['body'], true);
    assertTrue(count($page6['data'] ?? []) === 10, 'the last page holds the remaining 10');

    $resp = $harness->getWithHeaders("/api.php?action=conversions_export&$filters", [$cookie]);
    assertTrue(strpos($resp['headers']['Content-Type'] ?? '', 'text/csv') === 0, 'the export is CSV');
    assertTrue(strpos($resp['headers']['Content-Disposition'] ?? '', 'conversions_2026-12-16_2026-12-28.csv') !== false, 'the file is named after the period');
    $lines = explode("\n", trim(substr($resp['body'], 3)));
    $rows = array_map(static fn($l) => str_getcsv($l, ',', '"', '\\'), $lines);
    $header = array_shift($rows);
    assertTrue(array_slice($header, 0, 13) === ['ID', 'Click ID', 'TID', 'Status', 'Payout', 'Currency', 'Campaign', 'Offer', 'Country', 'Source', 'Landing', 'IP', 'Created'], 'columns as before');
    assertTrue(count($rows) === 260, 'every conversion of the period, got ' . count($rows));
    $days = array_unique(array_map(static fn($r) => substr($r[12] ?? '', 0, 10), $rows));
    assertTrue(count($days) === 13 && min($days) === '2026-12-16' && max($days) === '2026-12-28', 'all 13 days are there');
    assertTrue(array_unique(array_column($rows, 6)) === ['Dating, "Main"'], 'a name with a comma stays in one cell; the campaign filter holds');
    assertTrue(in_array("'=1+1", array_column($rows, 2), true), 'a formula in a tid is neutralised');

    $by = [];
    foreach ($rows as $r) { $by[$r[1]] = array_combine($header, $r); }
    $c1 = $by['ce_16_1'];
    assertTrue([$c1['Language'], $c1['Region'], $c1['City'], $c1['Device'], $c1['OS'], $c1['Browser'], $c1['User Agent'], $c1['Referrer'], $c1['Click Time']]
        === ['de', 'Bavaria', 'Munich', 'Mobile', 'Android', 'Chrome', 'UA/1', 'https://ref.example/', '2026-12-16 08:00:00'], 'the click behind the conversion is in the file');
    assertTrue($c1['sub_id_1'] === 'abc' && $c1['utm_source'] === 'fb' && $c1['cost'] === '0.7', 'URL parameters have columns of their own');
    assertTrue($c1['Status'] === 'lead' && $c1['param_Status'] === 'x' && !in_array('=bad', $header, true), 'a parameter cannot replace a column or inject a header');
    assertTrue($by['ce_16_2']['Language'] === 'ru' && $by['ce_16_3']['Language'] === '' && $by['ce_28_5']['Language'] === '', 'broken parameters, unknown language and a missing click are fine');

    assertTrue(($c1['Имя креатива'] ?? '') === 'К-7' && ($c1['Ad name'] ?? '') === 'A, 1' && ($c1['my-param'] ?? '') === 'h', 'source aliases of any spelling are columns');

    // Language in the log itself.
    $call = static fn(string $q) => json_decode($harness->getWithHeaders("/api.php?action=$q", [$cookie])['body'], true);
    $de = $call("conversions&language=de&$filters");
    assertTrue(($de['pagination']['total'] ?? 0) === 1 && ($de['data'][0]['language'] ?? '') === 'de', 'the language filter and field');
    $sorted = $call("conversions&sort_by=language&sort_dir=desc&$filters");
    assertTrue(array_slice(array_column($sorted['data'] ?? [], 'language'), 0, 3) === ['ru', 'de', null], 'sorting by language, unknown last');
    assertTrue(($call('conversions_languages')['data'] ?? null) === ['de', 'ru'], 'the filter options');
    $deCsv = $harness->getWithHeaders("/api.php?action=conversions_export&language=de&$filters", [$cookie])['body'];
    assertTrue(count(explode("\n", trim($deCsv))) === 2, 'the export follows the language filter');

    require_once $repoRoot . '/core/logs_query.php';
    require_once $repoRoot . '/core/finance_masking.php';
    require_once $repoRoot . '/core/conversions_export.php';
    $pdo->exec("INSERT INTO conversions (click_id, tid, status, campaign_id, created_at) VALUES ('ce_hold', 'h1', 'my_hold', 502, '2026-12-20 12:00:00')");
    assertTrue(in_array('my_hold', $call('conversion_statuses')['data'] ?? [], true), 'custom statuses are offered');

    $masked = orbitraConversionsExportRow(['payout' => 5, 'x_params' => '{"cost":"0.7","k":"v"}'], ['cost', 'k'], ['costs' => false, 'revenue' => false, 'payout' => false]);
    assertTrue($masked['Payout'] === '' && $masked['cost'] === '' && $masked['k'] === 'v', 'money is blanked without the rights, in the parameters too');

    // Cleanup removes the clicks; the conversions keep what the click knew.
    require_once $repoRoot . '/core/stats_cleanup.php';
    orbitraStatsCleanup($pdo, 'clicks', 0);
    assertTrue((int) $pdo->query('SELECT COUNT(*) FROM clicks')->fetchColumn() === 0
        && (int) $pdo->query('SELECT COUNT(*) FROM conversion_clicks')->fetchColumn() === 3, 'only converted clicks leave a copy');
    $after = $harness->getWithHeaders("/api.php?action=conversions_export&language=de&$filters", [$cookie])['body'];
    assertTrue(strpos($after, 'Munich') !== false && strpos($after, 'К-7') !== false, 'the export still has the language, city and aliases');
    $deAfter = $call("conversions&language=de&$filters");
    assertTrue(($deAfter['data'][0]['language'] ?? '') === 'de' && ($call('conversions_languages')['data'] ?? null) === ['de', 'ru'], 'so do the log, its filter and the options');
    $sortedAfter = $call("conversions&sort_by=language&sort_dir=desc&$filters");
    assertTrue(($sortedAfter['data'][0]['language'] ?? '') === 'ru', 'and the sorting');
    orbitraStatsCleanup($pdo, 'conversions', 0);
    assertTrue((int) $pdo->query('SELECT COUNT(*) FROM conversion_clicks')->fetchColumn() === 0, 'a copy goes away with its conversions');

    $anon = $harness->getWithHeaders("/api.php?action=conversions_export&$filters", []);
    assertTrue(strpos($anon['body'], 'ce_16_1') === false, 'no export without a login');
} finally {
    $harness->stop();
}

echo $testPassed ? "\nALL TESTS PASSED\n" : "\nTESTS FAILED\n";
exit($testPassed ? 0 : 1);
