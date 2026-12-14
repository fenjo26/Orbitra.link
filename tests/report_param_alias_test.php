<?php
/**
 * A URL parameter declared on a traffic source, grouped in Analytics -> Reports
 * (api.php?action=campaign_report, group_by=param_<name>), end to end through
 * the production router.
 *
 * The source maps ?creo= to the alias "Creative", and the click stores the
 * value under the ALIAS ({"Creative": "..."}). The click log therefore shows a
 * "Creative" column, while the report's "+ URL Param" read $.creo and grouped
 * every click as Unknown (user report, 2026-12-14).
 *
 * Covered: group by the URL name (creo), by the alias (Creative), by the alias
 * in another case (creative), a filter on the URL name, a baseline parameter
 * that is not aliased (utm_content), and a click without the parameter.
 *
 * Usage: php tests/report_param_alias_test.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/lib/http.php';

$failures = 0;
function check(bool $condition, string $label): void
{
    global $failures;
    echo ($condition ? 'PASS: ' : 'FAIL: ') . $label . "\n";
    if (!$condition) {
        $failures++;
    }
}

$harness = new OrbitraTestHarness(dirname(__DIR__));
$harness->useProductionRouter();
try {
    $harness->start();
    $pdo = $harness->getPdo();

    $cid = random_int(400000, 499996);
    $sid = $cid + 1;
    $oid = $cid + 2;

    $pdo->prepare("INSERT INTO offers (id, name, url, is_local, state, is_archived)
                   VALUES (?, 'RPA Offer', 'https://rpa-net.example/track', 0, 'active', 0)")->execute([$oid]);
    $srcId = $cid + 3;
    $pdo->prepare("INSERT INTO traffic_sources (id, name, template, parameters_json) VALUES (?, 'RPA FB', 'custom', ?)")
        ->execute([$srcId, json_encode([
            ['alias' => 'Campaign ID', 'param' => 'campaign_id', 'macro' => '{{campaign.id}}'],
            ['alias' => 'Creative', 'param' => 'creo', 'macro' => '{{ad.name}}'],
        ])]);
    $pdo->prepare("INSERT INTO campaigns (id, name, alias, token, state, is_archived, source_id)
                   VALUES (?, 'RPA Camp', 'rpa$cid', '', 'active', 0, ?)")->execute([$cid, $srcId]);
    $schema = json_encode([
        'offers' => [['id' => $oid, 'weight' => 100, 'state' => 'active']],
    ]);
    $pdo->prepare("INSERT INTO streams (id, campaign_id, offer_id, name, type, position, schema_type, schema_custom_json, is_active, collect_clicks, offer_selection)
                   VALUES (?, ?, NULL, 'RPA Stream', 'regular', 1, 'redirect', ?, 1, 1, 'after')")->execute([$sid, $cid, $schema]);
    foreach (['stats_enabled' => '1', 'ignore_prefetch' => '0'] as $k => $v) {
        $pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)")->execute([$k, $v]);
    }

    // A scripted visitor per link. Distinct addresses: a repeat from one
    // address is a non-unique click and may be folded by the uniqueness rules.
    $visit = function (string $query, int $n) use ($harness, $cid): int {
        $url = $harness->getBaseUrl() . "/rpa$cid$query";
        $ctx = stream_context_create(['http' => [
            'timeout' => 8,
            'ignore_errors' => true,
            'follow_location' => 0,
            'header' => implode("\r\n", [
                'User-Agent: Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15',
                'X-Forwarded-For: 203.0.113.' . $n,
                'Accept-Language: en-US,en;q=0.9',
            ]),
        ]]);
        $body = @file_get_contents($url, false, $ctx);
        $lines = function_exists('http_get_last_response_headers')
            ? (http_get_last_response_headers() ?: [])
            : ($http_response_header ?? []);
        $code = 0;
        foreach ($lines as $h) {
            if (preg_match('#^HTTP/\d\.\d (\d{3})#', (string) $h, $m)) {
                $code = (int) $m[1];
            }
        }
        return $code;
    };

    $codes = [
        $visit('?creo=ad-red&utm_content=u1', 71),
        $visit('?creo=ad-red', 72),
        $visit('?creo=ad-blue&utm_content=u1', 73),
        $visit('', 74),
    ];
    check(count(array_filter($codes, static fn($c) => $c >= 400)) === 0,
        'every campaign link answers (got ' . json_encode($codes) . ')');

    $stored = $pdo->query("SELECT parameters_json FROM clicks WHERE campaign_id = $cid ORDER BY rowid")->fetchAll(PDO::FETCH_COLUMN);
    check(count($stored) === 4, 'four clicks, four rows (got ' . count($stored) . ')');
    $first = json_decode((string) ($stored[0] ?? ''), true) ?: [];
    check(($first['Creative'] ?? null) === 'ad-red',
        'the click stores creo under the source alias "Creative" (got ' . ($stored[0] ?? 'none') . ')');

    // Clicks recorded before 2.4.4 hold the alias only — the case the report's
    // name resolution exists for. Reproduce it on every row.
    $pdo->exec("UPDATE clicks SET parameters_json = json_remove(parameters_json, '$.creo') WHERE campaign_id = $cid");

    $pdo->prepare('INSERT INTO users (username, password, role) VALUES (?, ?, ?)')
        ->execute(['rpa_admin', password_hash('x', PASSWORD_DEFAULT), 'admin']);
    $adminId = (int) $pdo->lastInsertId();
    $apiKey = 'rpa_key_' . bin2hex(random_bytes(8));
    $pdo->prepare('INSERT INTO user_api_keys (user_id, api_key, key_name, permissions) VALUES (?, ?, ?, ?)')
        ->execute([$adminId, $apiKey, 'rpa_admin', 'full']);

    $now = time();
    $dates = '&date_from=' . gmdate('Y-m-d', $now - 86400) . '&date_to=' . gmdate('Y-m-d', $now + 86400);
    $report = static function (string $groupBy, ?array $filters = null) use ($harness, $apiKey, $cid, $dates): array {
        $url = "/api.php?action=campaign_report&campaign_id=$cid&group_by=" . urlencode($groupBy) . $dates;
        if ($filters !== null) {
            $url .= '&filters=' . urlencode(json_encode($filters));
        }
        $resp = $harness->getWithHeaders($url, ['Authorization: Bearer ' . $apiKey]);
        $json = json_decode($resp['body'], true);
        if (!is_array($json) || ($json['status'] ?? '') !== 'success') {
            throw new RuntimeException('Non-JSON or failed report: status=' . $resp['status'] . ' body=' . substr($resp['body'], 0, 300));
        }
        $byDim = [];
        foreach ($json['data']['rows'] ?? [] as $row) {
            $byDim[implode(' → ', $row['dims'])] = (int) $row['clicks'];
        }
        ksort($byDim);
        return $byDim;
    };
    $expected = ['Unknown' => 1, 'ad-blue' => 1, 'ad-red' => 2];

    foreach (['param_creo' => 'the URL name', 'param_Creative' => 'the alias', 'param_creative' => 'the alias in lower case'] as $layer => $what) {
        $got = $report($layer);
        check($got === $expected, "grouped by $what ($layer) shows the values (got " . json_encode($got) . ')');
    }

    $filtered = $report('param_creo', [['field' => 'param_creo', 'op' => 'eq', 'value' => 'ad-red']]);
    check($filtered === ['ad-red' => 2], 'a filter on the URL name keeps only that value (got ' . json_encode($filtered) . ')');

    $utm = $report('param_utm_content');
    check($utm === ['Unknown' => 2, 'u1' => 2], 'a baseline parameter without an alias still groups (got ' . json_encode($utm) . ')');

    $two = $report('param_creo,param_utm_content');
    check(($two['ad-red → u1'] ?? 0) === 1 && ($two['ad-red → Unknown'] ?? 0) === 1 && array_sum($two) === 4,
        'two parameter layers nest (got ' . json_encode($two) . ')');

    // An alias with a space ("Campaign ID") is reached through its URL name.
    $visit('?creo=ad-red&campaign_id=777', 75);
    $camp = $report('param_campaign_id');
    check(($camp['777'] ?? 0) === 1, 'campaign_id finds the value stored under "Campaign ID" (got ' . json_encode($camp) . ')');

    echo "\nDone: $failures failure(s)\n";
    exit($failures > 0 ? 1 : 0);
} finally {
    $harness->stop();
}
