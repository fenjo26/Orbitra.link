<?php
/**
 * tests/crm_export_http_test.php
 *
 * The CRM's CSV must hold every lead of the filters (it was built in the
 * browser from the 200 loaded ones), with the LeadForge form fields and the
 * click's parameters, and without the network's raw exchange.
 *
 *     php tests/crm_export_http_test.php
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
    $addUser = $pdo->prepare("INSERT INTO users (username, password, role, is_active, permissions_json) VALUES (?, ?, ?, 1, '{}')");
    $addUser->execute(['crm_admin', password_hash('pass123', PASSWORD_DEFAULT), 'admin']);
    $addUser->execute(['crm_user', password_hash('pass123', PASSWORD_DEFAULT), 'user']);
    $login = static function (string $name) use ($harness): string {
        $resp = $harness->postWithHeaders('/api.php?action=login', json_encode(['username' => $name, 'password' => 'pass123']), ['Content-Type: application/json']);
        preg_match('/ORBITRASESSID=([^;]+)/', $resp['headers']['Set-Cookie'] ?? '', $m);
        return 'Cookie: ORBITRASESSID=' . ($m[1] ?? '');
    };
    $cookie = $login('crm_admin');

    $pdo->exec("INSERT INTO campaigns (id, name, alias) VALUES (601, 'Nutra #1, DE', 'crm_601')");
    $pdo->exec("INSERT INTO clicks (id, campaign_id, ip, user_agent, language, city, parameters_json, created_at)
        VALUES ('lead_0', 601, '1.1.1.1', 'UA', 'de', 'Berlin', '{\"sub_id_1\":\"from_click\",\"Креатив\":\"К-7\"}', '2026-12-10 09:00:00')");
    $ins = $pdo->prepare("INSERT INTO crm_leads (click_id, campaign_id, network, customer_name, raw_phone, clean_phone, product, price, status, sub_data_json, network_request_json, created_at)
        VALUES (?, 601, 'custom', ?, '030 123', '+4930123', 'Cream', 49, ?, ?, '{\"api_key\":\"TOPSECRET\"}', ?)");
    for ($i = 0; $i < 620; $i++) {
        $ins->execute(["lead_$i", $i === 0 ? 'Анна #5, "VIP"' : "Name $i", $i % 2 ? 'sale' : 'lead',
            $i === 0 ? '{"sub_id_1":"from_form","quantity":"3"}' : '{}', $i < 300 ? '2026-12-10 10:00:00' : '2026-12-20 10:00:00']);
    }

    $export = static function (string $q) use ($harness, $cookie): array {
        $resp = $harness->getWithHeaders("/api.php?action=crm_leads_export&timezone=UTC$q", [$cookie]);
        $h = fopen('php://memory', 'w+');
        fwrite($h, substr($resp['body'], 3));
        rewind($h);
        $header = fgetcsv($h, 0, ',', '"', '\\') ?: [];
        $rows = [];
        while (($r = fgetcsv($h, 0, ',', '"', '\\')) !== false) { $rows[] = array_combine($header, $r); }
        return [$resp, $header, $rows];
    };

    [$resp, $header, $rows] = $export('');
    assertTrue(count($rows) === 620, 'every lead, got ' . count($rows));
    assertTrue(array_slice($header, 0, 16) === ['ID', 'Date', 'SubID', 'Customer', 'Raw Phone', 'E.164 Phone', 'Network', 'Network Lead', 'Campaign', 'Status', 'S2S', 'Suspect', 'Duplicate', 'QA', 'Payout', 'Currency'], 'the former columns keep their places');
    $lead = array_column($rows, null, 'SubID')['lead_0'];
    assertTrue($lead['Customer'] === 'Анна #5, "VIP"' && $lead['Campaign'] === 'Nutra #1, DE' && $lead['E.164 Phone'] === '+4930123', 'names with # , " and the phone survive');
    assertTrue($lead['Product'] === 'Cream' && $lead['Language'] === 'de' && $lead['City'] === 'Berlin', 'the order and the click');
    assertTrue($lead['quantity'] === '3' && $lead['Креатив'] === 'К-7' && $lead['sub_id_1'] === 'from_form', 'form fields and aliases; the lead wins over the click');
    assertTrue(strpos($resp['body'], 'TOPSECRET') === false, 'the raw network exchange stays out');

    assertTrue(count($export('&status=approved')[2]) === 310, 'the status filter');
    [$resp, , $rows] = $export('&date_from=2026-12-10&date_to=2026-12-10');
    assertTrue(count($rows) === 300 && strpos($resp['headers']['Content-Disposition'] ?? '', 'orbitra_crm_leads_2026-12-10_2026-12-10.csv') !== false, 'the period');
    $list = json_decode($harness->getWithHeaders('/api.php?action=crm_leads&per_page=100&page=3&timezone=UTC&date_from=2026-12-10&date_to=2026-12-10', [$cookie])['body'], true);
    assertTrue(count($list['data'] ?? []) === 100 && ($list['pagination']['total'] ?? 0) === 300 && ($list['kpi']['total'] ?? 0) === 300, 'the list pages and follows the period');

    $denied = $harness->getWithHeaders('/api.php?action=crm_leads_export', [$login('crm_user')]);
    assertTrue(strpos($denied['body'], 'lead_1') === false, 'admins only, like the list');
} finally {
    $harness->stop();
}

echo $testPassed ? "\nALL TESTS PASSED\n" : "\nTESTS FAILED\n";
exit($testPassed ? 0 : 1);
