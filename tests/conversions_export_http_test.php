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
    assertTrue($header === ['ID', 'Click ID', 'TID', 'Status', 'Payout', 'Currency', 'Campaign', 'Offer', 'Country', 'Source', 'Landing', 'IP', 'Created'], 'columns as before');
    assertTrue(count($rows) === 260, 'every conversion of the period, got ' . count($rows));
    $days = array_unique(array_map(static fn($r) => substr($r[12] ?? '', 0, 10), $rows));
    assertTrue(count($days) === 13 && min($days) === '2026-12-16' && max($days) === '2026-12-28', 'all 13 days are there');
    assertTrue(array_unique(array_column($rows, 6)) === ['Dating, "Main"'], 'a name with a comma stays in one cell; the campaign filter holds');
    assertTrue(in_array("'=1+1", array_column($rows, 2), true), 'a formula in a tid is neutralised');

    $anon = $harness->getWithHeaders("/api.php?action=conversions_export&$filters", []);
    assertTrue(strpos($anon['body'], 'ce_16_1') === false, 'no export without a login');
} finally {
    $harness->stop();
}

echo $testPassed ? "\nALL TESTS PASSED\n" : "\nTESTS FAILED\n";
exit($testPassed ? 0 : 1);
