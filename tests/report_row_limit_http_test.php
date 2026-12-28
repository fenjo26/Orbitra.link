<?php
/**
 * tests/report_row_limit_http_test.php
 *
 * campaign_report returns as many rows as asked for, says when there are more,
 * and still names thousands of ids (they used to be one bound variable each).
 *
 *     php tests/report_row_limit_http_test.php
 */

$repoRoot = dirname(__DIR__);
require_once $repoRoot . '/tests/lib/http.php';
require_once $repoRoot . '/core/ReportMetrics.php';

$testPassed = true;
function assertTrue($condition, string $message): void {
    global $testPassed;
    if (!$condition) { fwrite(STDERR, "FAILED: $message\n"); $testPassed = false; }
    else { echo "✓ $message\n"; }
}

$before = ini_get('memory_limit');
ini_set('memory_limit', '256M');
$small = orbitraReportRowCap();
ini_set('memory_limit', '-1');
assertTrue($small > 2000 && $small < 100000 && orbitraReportRowCap() === 100000, "the cap follows memory_limit (256M: $small)");
ini_set('memory_limit', $before);

$harness = new OrbitraTestHarness($repoRoot);
$harness->useProductionRouter();
$harness->start();

try {
    $pdo = $harness->getPdo();
    $pdo->prepare("INSERT INTO users (username, password, role, is_active, permissions_json) VALUES ('rl_admin', ?, 'admin', 1, '{}')")
        ->execute([password_hash('pass123', PASSWORD_DEFAULT)]);
    $resp = $harness->postWithHeaders('/api.php?action=login', json_encode(['username' => 'rl_admin', 'password' => 'pass123']), ['Content-Type: application/json']);
    preg_match('/ORBITRASESSID=([^;]+)/', $resp['headers']['Set-Cookie'] ?? '', $m);
    $cookie = 'Cookie: ORBITRASESSID=' . ($m[1] ?? '');

    $pdo->exec("INSERT INTO campaigns (id, name, alias) VALUES (701, 'Long', 'rl_701')");
    $pdo->exec("WITH RECURSIVE g(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM g WHERE i < 2501)
        INSERT INTO clicks (id, campaign_id, ip, user_agent, parameters_json, created_at)
        SELECT 'rl' || i, 701, '1.1.1.1', 'UA', json_object('ad_id', CAST(600000 + i AS TEXT)), '2026-12-20 12:00:00' FROM g");
    $pdo->exec("INSERT INTO ad_entities (platform, level, external_id, name, status, last_seen_at) SELECT 'facebook', 'ad', CAST(600000 + id AS TEXT), 'Ad name', 'ACTIVE', '2026-12-20 12:00:00' FROM (SELECT 2501 AS id)");

    $report = static fn(string $q) => json_decode($harness->getWithHeaders("/api.php?action=campaign_report&date_from=2026-12-20&date_to=2026-12-20&timezone=UTC$q", [$cookie])['body'], true)['data'] ?? [];
    $all = $report('&group_by=campaign_id,ad_id&limit=100000');
    assertTrue(count($all['rows'] ?? []) === 2501 && $all['truncated'] === false, 'every group, past the former 2,000');
    $byAd = array_column(array_map(static fn($r) => ['id' => $r['dim_ids'][1], 'campaign' => $r['dims'][0], 'ad' => $r['dims'][1]], $all['rows'] ?? []), null, 'id');
    assertTrue(($byAd['602501']['campaign'] ?? '') === 'Long' && ($byAd['602501']['ad'] ?? '') === 'Ad name', 'campaign and ad names are resolved');
    $default = $report('&group_by=ad_id');
    assertTrue(count($default['rows'] ?? []) === 2000 && $default['truncated'] === true, 'without a limit: 2,000 and a flag');
    $short = $report('&group_by=ad_id&limit=5');
    assertTrue(count($short['rows'] ?? []) === 5 && $short['truncated'] === true, 'a short limit');
} finally {
    $harness->stop();
}

echo $testPassed ? "\nALL TESTS PASSED\n" : "\nTESTS FAILED\n";
exit($testPassed ? 0 : 1);
