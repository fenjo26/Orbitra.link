<?php
/**
 * 2.4.4 — URL parameters on the click, end to end through the production router.
 *
 * 1. Undeclared parameters are kept on a redirect visit under their own name;
 *    the tracker's service keys (_t, token, …) are not.
 * 2. A declared parameter with an alias is kept under BOTH names ("Creative"
 *    and "creo"), so {creo} in the offer URL resolves (it used to go empty).
 * 3. "Fill in past clicks" (api backfill_source_click_params) recovers the
 *    source's parameters from the landing_page_url an old click saved,
 *    without touching values the click already had.
 * 4. Logs: the click_id filter finds a click outside the date range.
 *
 * Usage: php tests/click_params_244_test.php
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
                   VALUES (?, 'CP4 Offer', 'https://cp4-net.example/track?cr={creo}&px={Pixel}&f={foo}', 0, 'active', 0)")->execute([$oid]);
    $srcId = $cid + 3;
    $pdo->prepare("INSERT INTO traffic_sources (id, name, template, parameters_json) VALUES (?, 'CP4 FB', 'custom', ?)")
        ->execute([$srcId, json_encode([
            ['alias' => 'Campaign ID', 'param' => 'campaign_id', 'macro' => '{{campaign.id}}'],
            ['alias' => 'Creative', 'param' => 'creo', 'macro' => '{{ad.name}}'],
            ['alias' => 'Pixel', 'param' => 'pixel', 'macro' => '123'],
        ])]);
    $pdo->prepare("INSERT INTO campaigns (id, name, alias, token, state, is_archived, source_id)
                   VALUES (?, 'CP4 Camp', 'cp4$cid', '', 'active', 0, ?)")->execute([$cid, $srcId]);
    $schema = json_encode([
        'offers' => [['id' => $oid, 'weight' => 100, 'state' => 'active']],
    ]);
    $pdo->prepare("INSERT INTO streams (id, campaign_id, offer_id, name, type, position, schema_type, schema_custom_json, is_active, collect_clicks, offer_selection)
                   VALUES (?, ?, NULL, 'CP4 Stream', 'regular', 1, 'redirect', ?, 1, 1, 'after')")->execute([$sid, $cid, $schema]);
    foreach (['stats_enabled' => '1', 'ignore_prefetch' => '0'] as $k => $v) {
        $pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)")->execute([$k, $v]);
    }

    // A scripted visitor per link. Distinct addresses: a repeat from one
    // address is a non-unique click and may be folded by the uniqueness rules.
    $visit = function (string $query, int $n) use ($harness, $cid): array {
        $url = $harness->getBaseUrl() . "/cp4$cid$query";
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
        $location = '';
        foreach ($lines as $h) {
            if (preg_match('#^HTTP/\d\.\d (\d{3})#', (string) $h, $m)) {
                $code = (int) $m[1];
            }
            if (stripos((string) $h, 'Location:') === 0) {
                $location = trim(substr((string) $h, 9));
            }
        }
        return [$code, $location];
    };

    // 1 + 2. A visit with declared, undeclared and service parameters.
    [$code, $location] = $visit('?creo=t3&pixel=777&foo=bar&_t=svc&token=zzz&bad%20key=1', 81);
    check($code >= 300 && $code < 400, "the campaign link redirects (got $code)");
    $row = $pdo->query("SELECT id, parameters_json FROM clicks WHERE campaign_id = $cid ORDER BY rowid DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $p = json_decode((string) ($row['parameters_json'] ?? ''), true) ?: [];
    check(($p['Creative'] ?? null) === 't3' && ($p['creo'] ?? null) === 't3',
        'a declared parameter is kept under the alias and the URL name (got ' . ($row['parameters_json'] ?? 'none') . ')');
    check(($p['Pixel'] ?? null) === '777' && ($p['pixel'] ?? null) === '777', 'the same for pixel -> Pixel');
    check(($p['foo'] ?? null) === 'bar', 'an undeclared parameter is kept under its own name');
    check(!isset($p['_t']) && !isset($p['token']) && !isset($p['bad key']),
        'service keys and unaddressable names are not kept');
    check(str_contains($location, 'cr=t3') && str_contains($location, 'px=777') && str_contains($location, 'f=bar'),
        '{creo}, {Pixel} and an undeclared {foo} resolve in the offer URL (got ' . $location . ')');

    // 3. Backfill from landing_page_url.
    $oldId = 'cp4old-' . bin2hex(random_bytes(6));
    $oldParams = [
        'utm_source' => 'fb',
        'creo' => 'kept-value',
        'landing_page_url' => 'https://cp4.example/t1?creo=from-url&pixel=555&utm_source=fb&extra_key=x1',
    ];
    $pdo->prepare("INSERT INTO clicks (id, campaign_id, ip, created_at, parameters_json) VALUES (?, ?, '198.51.100.9', datetime('now', '-3 days'), ?)")
        ->execute([$oldId, $cid, json_encode($oldParams)]);
    $otherId = 'cp4oth-' . bin2hex(random_bytes(6));
    $pdo->prepare("INSERT INTO clicks (id, campaign_id, ip, created_at, parameters_json) VALUES (?, 999999, '198.51.100.10', datetime('now', '-3 days'), ?)")
        ->execute([$otherId, json_encode(['landing_page_url' => 'https://x.example/?creo=nope'])]);

    $pdo->prepare('INSERT INTO users (username, password, role) VALUES (?, ?, ?)')
        ->execute(['cp4_admin', password_hash('x', PASSWORD_DEFAULT), 'admin']);
    $adminId = (int) $pdo->lastInsertId();
    $apiKey = 'cp4_key_' . bin2hex(random_bytes(8));
    $pdo->prepare('INSERT INTO user_api_keys (user_id, api_key, key_name, permissions) VALUES (?, ?, ?, ?)')
        ->execute([$adminId, $apiKey, 'cp4_admin', 'full']);
    $auth = ['Authorization: Bearer ' . $apiKey, 'Content-Type: application/json'];

    $cursor = 0;
    $updated = 0;
    for ($i = 0; $i < 50; $i++) {
        $resp = $harness->postWithHeaders('/api.php?action=backfill_source_click_params',
            json_encode(['source_id' => $srcId, 'cursor' => $cursor]), $auth);
        $json = json_decode($resp['body'], true);
        if (($json['status'] ?? '') !== 'success') {
            check(false, 'backfill answers success (got ' . substr($resp['body'], 0, 300) . ')');
            break;
        }
        $updated += (int) $json['data']['updated'];
        $cursor = (int) $json['data']['cursor'];
        if (!empty($json['data']['done'])) {
            break;
        }
    }
    $after = json_decode((string) $pdo->query("SELECT parameters_json FROM clicks WHERE id = " . $pdo->quote($oldId))->fetchColumn(), true) ?: [];
    check($updated >= 1, "backfill reports updated clicks (got $updated)");
    check(($after['Creative'] ?? null) === 'from-url' && ($after['Pixel'] ?? null) === '555' && ($after['extra_key'] ?? null) === 'x1',
        'the old click gains Creative, Pixel and the undeclared key from its URL (got ' . json_encode($after) . ')');
    check(($after['creo'] ?? null) === 'kept-value', 'a value the click already had is not overwritten');
    $other = json_decode((string) $pdo->query("SELECT parameters_json FROM clicks WHERE id = " . $pdo->quote($otherId))->fetchColumn(), true) ?: [];
    check(!isset($other['Creative']) && !isset($other['creo']), 'a click of another campaign is left alone');

    // Running it again changes nothing.
    $resp = $harness->postWithHeaders('/api.php?action=backfill_source_click_params',
        json_encode(['source_id' => $srcId, 'cursor' => 0]), $auth);
    $json = json_decode($resp['body'], true);
    check(($json['data']['updated'] ?? -1) === 0, 'a second run updates nothing (got ' . substr($resp['body'], 0, 200) . ')');

    // The report now groups the old click by its recovered creative.
    $now = time();
    $resp = $harness->getWithHeaders("/api.php?action=campaign_report&campaign_id=$cid&group_by=param_creo&date_from="
        . gmdate('Y-m-d', $now - 7 * 86400) . '&date_to=' . gmdate('Y-m-d', $now + 86400), $auth);
    $rep = json_decode($resp['body'], true);
    $dims = [];
    foreach ($rep['data']['rows'] ?? [] as $r) {
        $dims[implode(' → ', $r['dims'])] = (int) $r['clicks'];
    }
    check(($dims['t3'] ?? 0) === 1 && ($dims['kept-value'] ?? 0) === 1,
        'report by creo shows the new and the backfilled click (got ' . json_encode($dims) . ')');

    // 4. Logs: click_id outside the date range.
    $today = gmdate('Y-m-d');
    $resp = $harness->getWithHeaders("/api.php?action=logs&type=traffic&limit=10&date_from=$today&date_to=$today&click_id=" . urlencode(strtoupper(' ' . $oldId . ' ')), $auth);
    $logs = json_decode($resp['body'], true);
    $ids = array_map(static fn($r) => $r['click_id'] ?? $r['id'] ?? '', $logs['data'] ?? []);
    check($ids === [$oldId], 'the click_id filter finds a 3-day-old click with today\'s range, trimmed and case-insensitive (got ' . json_encode($ids) . ')');

    echo "\nDone: $failures failure(s)\n";
    exit($failures > 0 ? 1 : 0);
} finally {
    $harness->stop();
}
