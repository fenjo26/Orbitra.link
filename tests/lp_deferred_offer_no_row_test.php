<?php
// tests/lp_deferred_offer_no_row_test.php
//
// "After the click" (offer_selection='after') picks the offer on /?_lp=1 from
// the click's stream. Before 2.4.5 that stream came only from the clicks row,
// so every click WITHOUT a row answered "Landing transition failed: no offer
// attached to this stream" — while the same setup on "Before the click"
// worked. Reported by a user testing through the campaign test link.
//
//   1. Campaign test link (no row) + a plain /?_lp=1 button  → offer.
//   2. Campaign test link + /?_lp=1&_t=… (signed test hop)    → offer.
//   3. Stream with "Collect clicks" off (no row)              → offer.
//   4. A tampered stream cookie is refused                    → 404.
//   5. A stale orbitra_offer from an earlier visit is cleared on the landing.
//   6. Regression: a normal logged click still gets its offer bound.
//
// Run: php tests/lp_deferred_offer_no_row_test.php

$testPassed = true;

function check(bool $ok, string $message): void
{
    global $testPassed;
    if ($ok) {
        echo "✓ $message\n";
    } else {
        fwrite(STDERR, "FAILED: $message\n");
        $testPassed = false;
    }
}

require_once __DIR__ . '/lib/http.php';
require_once dirname(__DIR__) . '/core/test_links.php';

$harness = new OrbitraTestHarness(dirname(__DIR__));
$harness->useProductionRouter();
$harness->start();

/** First response only, with the cookies it sets (name => value, '' = deleted). */
$request = function (string $path, array $cookies = [], string $ip = '203.0.113.50') use ($harness): array {
    $headers = [
        'User-Agent: Mozilla/5.0 (iPhone; CPU iPhone OS 16_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/16.0 Mobile/15E148 Safari/604.1',
        "X-Forwarded-For: $ip",
        'Accept-Language: en-US,en;q=0.9',
    ];
    if ($cookies) {
        $pairs = [];
        foreach ($cookies as $k => $v) {
            $pairs[] = $k . '=' . rawurlencode((string) $v);
        }
        $headers[] = 'Cookie: ' . implode('; ', $pairs);
    }
    $ctx = stream_context_create(['http' => [
        'timeout' => 8, 'ignore_errors' => true, 'follow_location' => 0,
        'header' => implode("\r\n", $headers),
    ]]);
    $body = @file_get_contents($harness->getBaseUrl() . '/' . ltrim($path, '/'), false, $ctx);
    $lines = function_exists('http_get_last_response_headers')
        ? (http_get_last_response_headers() ?: [])
        : ($http_response_header ?? []);
    $code = 0; $location = ''; $set = [];
    foreach ($lines as $h) {
        if (preg_match('#^HTTP/\d(?:\.\d)? (\d{3})#', (string) $h, $m)) $code = (int) $m[1];
        if (stripos((string) $h, 'Location:') === 0) $location = trim(substr((string) $h, 9));
        if (preg_match('#^Set-Cookie:\s*([^=;]+)=([^;]*)#i', (string) $h, $m)) {
            $val = rawurldecode($m[2]);
            $set[$m[1]] = ($val === 'deleted') ? '' : $val;
        }
    }
    return ['code' => $code, 'body' => (string) $body, 'location' => $location, 'cookies' => $set];
};

try {
    $pdo = $harness->getPdo();
    $key = 'deferred_no_row_key';
    $pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('postback_key', ?)")->execute([$key]);
    $pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('ignore_prefetch', '0')")->execute();
    $pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('stats_enabled', '1')")->execute();
    $pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('click_debounce_seconds', '0')")->execute();

    $base = random_int(100000, 899999) * 10;
    $oid = $base + 1; $lid = $base + 2; $staleOid = $base + 3;
    $pdo->prepare("INSERT INTO offers (id, name, url, is_local, state, is_archived) VALUES (?, 'Deferred Offer', 'https://pp-deferred.example/go', 0, 'active', 0)")->execute([$oid]);
    $pdo->prepare("INSERT INTO offers (id, name, url, is_local, state, is_archived) VALUES (?, 'Stale Offer', 'https://pp-stale.example/go', 0, 'active', 0)")->execute([$staleOid]);
    $pdo->prepare("INSERT INTO landings (id, name, url, type, action_type, action_payload, state, is_archived)
                   VALUES (?, 'Deferred LP', '', 'action', 'show_html', '<html><body>DEFERRED_LP <a href=\"/?_lp=1\">go</a></body></html>', 'active', 0)")->execute([$lid]);
    $schema = json_encode([
        'landings' => [['id' => $lid, 'weight' => 100, 'state' => 'active']],
        'offers'   => [['id' => $oid, 'weight' => 100, 'state' => 'active']],
    ]);
    $makeCampaign = function (int $cid, int $sid, int $collect) use ($pdo, $schema): string {
        $alias = 'defer' . $cid;
        $pdo->prepare("INSERT INTO campaigns (id, name, alias, token, state, is_archived) VALUES (?, ?, ?, '', 'active', 0)")
            ->execute([$cid, "Deferred $cid", $alias]);
        $pdo->prepare("INSERT INTO streams (id, campaign_id, offer_id, name, type, position, schema_type, schema_custom_json, is_active, collect_clicks, offer_selection)
                       VALUES (?, ?, NULL, 'After stream', 'regular', 1, 'landing_offer', ?, 1, ?, 'after')")->execute([$sid, $cid, $schema, $collect]);
        return $alias;
    };
    $rowCount = fn (int $cid): int => (int) $pdo->query("SELECT COUNT(*) FROM clicks WHERE campaign_id = $cid")->fetchColumn();

    // --- 1 + 2. Campaign test link ---
    $cidT = $base + 10;
    $aliasT = $makeCampaign($cidT, $base + 11, 1);
    $sig = orbitraTestSignature(['id' => $cidT, 'alias' => $aliasT], $key);
    $lp = $request("/$aliasT?_t=" . rawurlencode($sig), ['orbitra_offer' => $staleOid]);
    check($lp['code'] === 200 && strpos($lp['body'], 'DEFERRED_LP') !== false, 'Test link serves the landing');
    check(!empty($lp['cookies']['orbitra_lp_stream']), 'Deferred landing view sets the signed stream cookie');
    check(array_key_exists('orbitra_offer', $lp['cookies']) && $lp['cookies']['orbitra_offer'] === '', 'A stale orbitra_offer is cleared on a deferred landing');
    check($rowCount($cidT) === 0, 'Test click writes no clicks row');
    $jar = ['orbitra_click' => $lp['cookies']['orbitra_click'] ?? '', 'orbitra_lp_stream' => $lp['cookies']['orbitra_lp_stream'] ?? ''];

    $hop = $request("/$aliasT?_lp=1", $jar);
    check($hop['code'] === 302 && strpos($hop['location'], 'pp-deferred.example') !== false,
        "Plain /?_lp=1 after a test click reaches the offer (got {$hop['code']} " . substr($hop['body'] ?: $hop['location'], 0, 90) . ')');

    $hopT = $request("/$aliasT?_lp=1&_t=" . rawurlencode($sig), $jar);
    check($hopT['code'] === 302 && strpos($hopT['location'], 'pp-deferred.example') !== false,
        "Signed test hop /?_lp=1&_t= reaches the offer (got {$hopT['code']} " . substr($hopT['body'] ?: $hopT['location'], 0, 90) . ')');
    check($rowCount($cidT) === 0, 'The test hop still writes nothing');

    // --- 3. "Collect clicks" off ---
    $cidN = $base + 20;
    $aliasN = $makeCampaign($cidN, $base + 21, 0);
    $lpN = $request("/$aliasN", [], '203.0.113.51');
    check($lpN['code'] === 200 && $rowCount($cidN) === 0, 'Collect-clicks-off landing is served with no row');
    $jarN = ['orbitra_click' => $lpN['cookies']['orbitra_click'] ?? '', 'orbitra_lp_stream' => $lpN['cookies']['orbitra_lp_stream'] ?? ''];
    $hopN = $request("/$aliasN?_lp=1", $jarN, '203.0.113.51');
    check($hopN['code'] === 302 && strpos($hopN['location'], 'pp-deferred.example') !== false,
        "Collect-clicks-off /?_lp=1 reaches the offer (got {$hopN['code']} " . substr($hopN['body'] ?: $hopN['location'], 0, 90) . ')');

    // --- 4. Tampered cookie: another stream id with the old signature ---
    [, $mac] = explode('.', $jarN['orbitra_lp_stream'], 2);
    $hopBad = $request("/$aliasN?_lp=1", ['orbitra_click' => $jarN['orbitra_click'], 'orbitra_lp_stream' => ($base + 11) . '.' . $mac], '203.0.113.51');
    check($hopBad['code'] === 404, 'A stream cookie with an edited stream id is refused');
    // Valid cookie replayed onto another click id is refused too.
    $hopReplay = $request("/$aliasN?_lp=1", ['orbitra_click' => 'someone-else', 'orbitra_lp_stream' => $jarN['orbitra_lp_stream']], '203.0.113.51');
    check($hopReplay['code'] === 404, 'A stream cookie replayed onto another click id is refused');

    // --- 6. Regression: logged click ---
    $cidL = $base + 30;
    $aliasL = $makeCampaign($cidL, $base + 31, 1);
    $lpL = $request("/$aliasL", [], '203.0.113.52');
    $row = $pdo->query("SELECT * FROM clicks WHERE campaign_id = $cidL")->fetch(PDO::FETCH_ASSOC);
    check((bool) $row && empty($row['offer_id']), 'Logged deferred click has no offer before the hop');
    $hopL = $request("/$aliasL?_lp=1", ['orbitra_click' => (string) ($row['id'] ?? '')], '203.0.113.52');
    $row2 = $pdo->query("SELECT offer_id FROM clicks WHERE campaign_id = $cidL")->fetch(PDO::FETCH_ASSOC);
    check($hopL['code'] === 302 && (int) ($row2['offer_id'] ?? 0) === $oid, 'Logged click: hop reaches the offer and binds offer_id');
} catch (\Throwable $e) {
    fwrite(STDERR, 'FAILED: ' . $e->getMessage() . "\n");
    $testPassed = false;
}

$harness->stop();
echo $testPassed ? "\nAll deferred-offer checks passed\n" : "\nSOME CHECKS FAILED\n";
exit($testPassed ? 0 : 1);
