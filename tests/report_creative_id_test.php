<?php
/**
 * "Creative ID" in Analytics -> Reports (api.php?action=campaign_report), end to
 * end through the production router: real clicks on a campaign link, then the
 * report grouped by creative_id.
 *
 * The row used to read the `creative` URL parameter alone — the key the Google
 * Ads template fills. The built-in Facebook template passes the ad as ad_id
 * ({{ad.id}}), and Keitaro's own "Creative ID" filter reads creative_id, so a
 * Facebook campaign grouped as "Unknown" while its clicks carried the id all
 * along in parameters_json and in the indexed clicks.ad_ref.
 *
 * Covered: ad_id alone (Facebook), creative alone (Google Ads), creative_id
 * alone (Keitaro), creative wins over ad_id (TikTok passes both), and a click
 * that carries none of them stays Unknown.
 *
 * Usage: php tests/report_creative_id_test.php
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
                   VALUES (?, 'CRC Offer', 'https://crc-net.example/track', 0, 'active', 0)")->execute([$oid]);
    $pdo->prepare("INSERT INTO campaigns (id, name, alias, token, state, is_archived)
                   VALUES (?, 'CRC Camp', 'crc$cid', '', 'active', 0)")->execute([$cid]);
    $schema = json_encode([
        'offers' => [['id' => $oid, 'weight' => 100, 'state' => 'active']],
    ]);
    $pdo->prepare("INSERT INTO streams (id, campaign_id, offer_id, name, type, position, schema_type, schema_custom_json, is_active, collect_clicks, offer_selection)
                   VALUES (?, ?, NULL, 'CRC Stream', 'regular', 1, 'redirect', ?, 1, 1, 'after')")->execute([$sid, $cid, $schema]);
    foreach (['stats_enabled' => '1', 'ignore_prefetch' => '0'] as $k => $v) {
        $pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)")->execute([$k, $v]);
    }

    // A scripted visitor per link. Distinct addresses: a repeat from one
    // address is a non-unique click and may be folded by the uniqueness rules.
    $visit = function (string $query, int $n) use ($harness, $cid): int {
        $url = $harness->getBaseUrl() . "/crc$cid$query";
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
        'fb' => $visit('?ad_id=23851234567', 61),
        'google' => $visit('?creative=g-778899', 62),
        'keitaro' => $visit('?creative_id=kt-42', 63),
        'tiktok' => $visit('?ad_id=1770&creative=tt-cre-9', 64),
        'none' => $visit('', 65),
    ];
    check(count(array_filter($codes, static fn($c) => $c >= 400)) === 0,
        'every campaign link answers (got ' . json_encode($codes) . ')');

    $rows = $pdo->query("SELECT id, parameters_json, ad_ref FROM clicks WHERE campaign_id = $cid ORDER BY rowid")->fetchAll(PDO::FETCH_ASSOC);
    check(count($rows) === 5, 'five clicks, five rows (got ' . count($rows) . ')');
    $adRefs = array_map(static fn($r) => (string) $r['ad_ref'], $rows);
    check($adRefs === ['23851234567', 'g-778899', 'kt-42', '1770', ''],
        'clicks.ad_ref holds the ad id for the first four links (got ' . json_encode($adRefs) . ')');

    // Admin API key for the report.
    $pdo->prepare('INSERT INTO users (username, password, role) VALUES (?, ?, ?)')
        ->execute(['crc_admin', password_hash('x', PASSWORD_DEFAULT), 'admin']);
    $adminId = (int) $pdo->lastInsertId();
    $apiKey = 'crc_key_' . bin2hex(random_bytes(8));
    $pdo->prepare('INSERT INTO user_api_keys (user_id, api_key, key_name, permissions) VALUES (?, ?, ?, ?)')
        ->execute([$adminId, $apiKey, 'crc_admin', 'full']);

    $now = time();
    $dates = '&date_from=' . gmdate('Y-m-d', $now - 86400) . '&date_to=' . gmdate('Y-m-d', $now + 86400);
    $report = static function (string $groupBy) use ($harness, $apiKey, $cid, $dates): array {
        $resp = $harness->getWithHeaders(
            "/api.php?action=campaign_report&campaign_id=$cid&group_by=" . urlencode($groupBy) . $dates,
            ['Authorization: Bearer ' . $apiKey]
        );
        $json = json_decode($resp['body'], true);
        if (!is_array($json) || ($json['status'] ?? '') !== 'success') {
            throw new RuntimeException('Non-JSON or failed report: status=' . $resp['status'] . ' body=' . substr($resp['body'], 0, 300));
        }
        $byDim = [];
        foreach ($json['data']['rows'] ?? [] as $row) {
            $byDim[implode(' → ', $row['dims'])] = (int) $row['clicks'];
        }
        return $byDim;
    };

    // 1. One level.
    $byCreative = $report('creative_id');
    check(($byCreative['23851234567'] ?? 0) === 1, 'ad_id alone (the Facebook template) groups as that ad id');
    check(($byCreative['g-778899'] ?? 0) === 1, 'creative alone (the Google Ads template) groups as that creative');
    check(($byCreative['kt-42'] ?? 0) === 1, 'creative_id alone (Keitaro) groups as that id');
    check(($byCreative['tt-cre-9'] ?? 0) === 1 && !isset($byCreative['1770']),
        'creative wins over ad_id when a link carries both (TikTok)');
    check(($byCreative['Unknown'] ?? 0) === 1 && count($byCreative) === 5,
        'the click without an id stays Unknown, once (got ' . json_encode($byCreative) . ')');

    // 2. Creative -> day, the everyday two-level cut.
    $byCreativeDay = $report('creative_id,day');
    check(count($byCreativeDay) === 5
        && array_sum($byCreativeDay) === 5
        && count(array_filter(array_keys($byCreativeDay), static fn($k) => str_starts_with($k, '23851234567 →'))) === 1,
        'creative_id,day keeps the ad rows (got ' . json_encode($byCreativeDay) . ')');

    echo "\nDone: $failures failure(s)\n";
    exit($failures > 0 ? 1 : 0);
} finally {
    $harness->stop();
}
