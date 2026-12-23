<?php
/**
 * Any URL parameter is kept without being declared, whatever way the click
 * came, and can be grouped and filtered by on every analytics endpoint.
 *
 * Usage: php tests/any_param_test.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/lib/http.php';

$failures = 0;
function check($condition, string $label): void
{
    global $failures;
    echo ($condition ? 'PASS: ' : 'FAIL: ') . $label . "\n";
    if (!$condition) {
        $failures++;
    }
}

$harness = new OrbitraTestHarness(dirname(__DIR__));
$harness->useProductionRouter();
$harness->start();
try {
    $harness->get('/nonexistent-boot-probe');
    $pdo = $harness->getPdo();
    $pdo->exec("INSERT INTO campaigns (id, name, alias, token, state, is_archived) VALUES
        (770001, 'Any', 'anyp', 'anytok', 'active', 0), (770002, 'Foreign', 'anyf', 'anyftok', 'active', 0)");
    $pdo->exec("INSERT INTO streams (campaign_id, name, type, schema_type, action_payload, is_active, weight) VALUES (770001, 's', 'regular', 'redirect', 'https://example.com/', 1, 100)");
    $agent = static fn(string $ip) => ['User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0 Safari/537.36', 'X-Forwarded-For: ' . $ip, 'CF-Connecting-IP: ' . $ip];
    $last = static fn(): array => json_decode((string) $pdo->query('SELECT parameters_json FROM clicks WHERE campaign_id = 770001 ORDER BY rowid DESC LIMIT 1')->fetchColumn(), true) ?: [];
    $count = static fn(): int => (int) $pdo->query('SELECT COUNT(*) FROM clicks WHERE campaign_id = 770001')->fetchColumn();

    $harness->getWithHeaders('/anyp?asdfg=556', $agent('203.0.113.10'));
    check(($last()['asdfg'] ?? '') === '556', 'campaign link: an undeclared parameter is kept');

    $before = $count();
    $harness->getWithHeaders('/click.php?token=anytok&asdfg=557&url=x', $agent('203.0.113.11'));
    check($count() === $before + 1 && ($last()['asdfg'] ?? '') === '557' && !isset($last()['url']), 'click.php: kept, its own fields are not ' . json_encode($last()));

    $before = $count();
    $page = rawurlencode('https://site.com/a?asdfg=558&password=secret&token=abc');
    $harness->getWithHeaders("/click_api/v3?token=anytok&info=1&js=1&page_url=$page&entry_url=$page&asdfg=558", $agent('203.0.113.12'));
    $p = $last();
    check($count() === $before + 1 && ($p['asdfg'] ?? '') === '558', 'site script: the parameter of the page is kept ' . json_encode($p));
    check(!isset($p['info'], $p['js']) && !isset($p['info']) && !isset($p['js']) && !isset($p['password']) && !isset($p['token']), 'site script: service fields and secrets are not');

    require_once dirname(__DIR__) . '/core/ClickParams.php';
    check(orbitraBackfillClickParams($pdo, ['page_url' => 'https://site.com/?old=1&utm_source=x', 'utm_source' => 'kept'], null) === ['old' => '1'], 'old clicks of a site script: recovered from the page address');

    $pdo->exec("INSERT INTO clicks (id, campaign_id, ip, parameters_json) VALUES ('anyf1', 770002, '1.1.1.1', '{\"foreign_only\":\"1\"}'), ('anyb', 770001, '1.1.1.1', 'not json')");
    $users = static function (string $name, string $role, array $perm) use ($pdo): string {
        $pdo->prepare('INSERT INTO users (username, password, role, is_active, permissions_json) VALUES (?, ?, ?, 1, ?)')->execute([$name, password_hash('x', PASSWORD_DEFAULT), $role, json_encode($perm)]);
        $key = 'key_' . $name . '_123456789';
        $pdo->prepare('INSERT INTO user_api_keys (user_id, api_key, key_name, permissions) VALUES (?, ?, ?, ?)')->execute([(int) $pdo->lastInsertId(), $key, $name, 'read']);
        return $key;
    };
    $admin = $users('anyadmin', 'admin', []);
    $limited = $users('anylim', 'user', ['campaigns' => ['access' => 'selected', 'items' => [770001]]]);
    $api = static function (string $key, array $q) use ($harness): array {
        return json_decode($harness->getWithHeaders('/api.php?' . http_build_query($q), ['Authorization: Bearer ' . $key])['body'], true) ?: [];
    };
    $names = array_column($api($admin, ['action' => 'report_params'])['data'] ?? [], null, 'key');
    check(($names['asdfg']['clicks'] ?? 0) === 3 && $names['asdfg']['example'] === '558' && !isset($names['page_url']) && isset($names['foreign_only']), 'the list names what clicks carry, with an example');
    check(!in_array('foreign_only', array_column($api($limited, ['action' => 'report_params'])['data'] ?? [], 'key'), true), 'the list keeps to the campaigns one may see');

    $flt = json_encode([['field' => 'param_asdfg', 'operator' => 'equals', 'value' => '556']]);
    $r = $api($admin, ['action' => 'campaign_report', 'campaign_id' => 770001, 'group_by' => 'param_asdfg', 'filters' => json_encode([['field' => 'param_asdfg', 'op' => 'in', 'value' => '556,557']])]);
    check(array_map(static fn($x) => $x['dims'][0], $r['data']['rows'] ?? []) == ['556', '557'] || array_map(static fn($x) => $x['dims'][0], $r['data']['rows'] ?? []) == ['557', '556'], 'Reports: grouped and filtered by it');
    check(($api($admin, ['action' => 'trends', 'filters' => $flt])['data']['totals']['clicks'] ?? 0) === 1, 'Trends: filtered');
    check(($api($admin, ['action' => 'analytics_insights', 'report' => 'heatmap', 'filters' => $flt])['data']['data']['totals']['clicks'] ?? 0) === 1, 'Insights: filtered');
    foreach (['significance', 'fatigue', 'organic', 'advice'] as $report) {
        check(($api($admin, ['action' => 'analytics_insights', 'report' => $report, 'dimension' => 'param_asdfg'])['data']['data']['dimension'] ?? '') === 'param_asdfg', "Insights: $report by it");
    }
    check(($api($admin, ['action' => 'analytics_compare', 'series' => json_encode([['id' => 'a', 'filters' => json_decode($flt, true)]])])['data']['series'][0]['totals']['clicks'] ?? 0) === 1, 'Compare: filtered');
    $c = $api($admin, ['action' => 'cohort', 'filters' => $flt]);
    check(array_sum(array_column($c['data']['rows'] ?? [], 'clicks')) === 1, 'Cohort: filtered ' . json_encode($c['message'] ?? ''));
} catch (\Throwable $e) {
    check(false, 'unexpected exception: ' . $e->getMessage() . ' @' . $e->getLine());
} finally {
    $harness->stop();
}
echo $failures === 0 ? "Any-parameter tests passed\n" : "$failures check(s) FAILED\n";
exit($failures === 0 ? 0 : 1);
