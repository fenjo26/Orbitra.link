<?php
/**
 * The click_debounce_seconds window on /click_api/v3 (tracking.js, kclient.js,
 * kclient.php): a repeat reuses the stored click, a new ad marker does not, and
 * a server that does not forward the visitor's IP is never collapsed.
 *
 * Usage: php tests/click_api_debounce_test.php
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
    $pdo = $harness->getPdo();
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $cid = 710001;
    $token = 'apideb' . bin2hex(random_bytes(8));
    $pdo->prepare("INSERT INTO campaigns (id, name, alias, token, state, is_archived) VALUES (?, 'API debounce', 'apideb', ?, 'active', 0)")
        ->execute([$cid, $token]);
    $pdo->prepare("INSERT INTO offers (id, name, url, is_local, state, is_archived) VALUES (?, 'O', 'https://offer.example/?cid={subid}', 0, 'active', 0)")
        ->execute([$cid + 1]);
    $pdo->prepare("INSERT INTO streams (id, campaign_id, offer_id, name, type, position, schema_type, is_active, collect_clicks) VALUES (?, ?, ?, 'S', 'regular', 1, 'redirect', 1, 1)")
        ->execute([$cid + 2, $cid, $cid + 1]);
    // A wide window keeps the "inside" cases stable on a slow machine.
    $harness->setSetting('click_debounce_seconds', '10');

    $call = static function (array $params, array $headers) use ($harness, $token): array {
        $ctx = stream_context_create(['http' => ['timeout' => 10, 'ignore_errors' => true, 'header' => implode("\r\n", $headers)]]);
        $body = file_get_contents($harness->getBaseUrl() . '/click_api/v3?' . http_build_query(['token' => $token, 'info' => 1] + $params), false, $ctx);
        return json_decode((string) $body, true) ?: [];
    };
    $sub = static fn(array $r): string => (string) ($r['info']['sub_id'] ?? '');
    $count = static function () use ($pdo, $cid): int {
        return (int) $pdo->query("SELECT COUNT(*) FROM clicks WHERE campaign_id = $cid")->fetchColumn();
    };
    $browser = static fn(string $ip, string $ua = 'Mozilla/5.0 ApiDebounce'): array =>
        ["User-Agent: $ua", "X-Forwarded-For: $ip", 'Accept-Language: en-US'];

    // Browser integrations (tracking.js / kclient.js)
    $a1 = $call(['fbclid' => 'AD1'], $browser('203.0.113.10'));
    $a2 = $call(['fbclid' => 'AD1'], $browser('203.0.113.10'));
    check($sub($a1) !== '' && $sub($a1) === $sub($a2), 'a reload reuses the sub_id');
    check($count() === 1, 'a reload adds no row');
    check(strpos((string) ($a2['headers'][0] ?? ''), $sub($a1)) !== false, 'the redirect carries the stored id');
    check($sub($call([], $browser('203.0.113.10'))) === $sub($a1), 'the next page without markers reuses the click');

    $b = $call(['fbclid' => 'AD2'], $browser('203.0.113.10'));
    check($sub($b) !== $sub($a1) && $count() === 2, 'another fbclid is its own click');
    check($sub($call(['fbclid' => 'AD1'], $browser('203.0.113.10'))) === $sub($a1), 'a repeat of the first ad finds the first click, not the latest');
    check($sub($call(['fbclid' => 'AD1'], $browser('203.0.113.10', 'Mozilla/5.0 Other'))) !== $sub($a1) && $count() === 3, 'another browser is its own click');

    // kclient.php: the server forwards the visitor
    $server = ['User-Agent: PHP'];
    $visitor = ['ip' => '203.0.113.20', 'user_agent' => 'Mozilla/5.0 K', 'language' => 'en'];
    check($sub($call($visitor, $server)) === $sub($call($visitor, $server)) && $count() === 4, 'kclient.php: a reload adds no row');

    // Integrations where the address is not the visitor's
    $n = $count();
    foreach ([
        'no ip forwarded' => [['user_agent' => 'Mozilla/5.0 K'], ['User-Agent: PHP', 'X-Forwarded-For: 203.0.113.30']],
        'neither ip nor UA forwarded' => [[], ['User-Agent: GuzzleHttp/7', 'X-Forwarded-For: 203.0.113.31']],
        'private ip forwarded' => [['ip' => '10.0.0.5', 'user_agent' => 'Mozilla/5.0 K'], $server],
        'Cloudflare edge ip forwarded' => [['ip' => '172.68.10.10', 'user_agent' => 'Mozilla/5.0 K'], $server],
    ] as $label => [$params, $headers]) {
        $x = $sub($call($params, $headers));
        $y = $sub($call($params, $headers));
        $n += 2;
        check($x !== '' && $x !== $y && $count() === $n, "$label: visitors are not merged");
    }

    // The window itself
    $harness->setSetting('click_debounce_seconds', '1');
    $w1 = $sub($call([], $browser('203.0.113.40')));
    sleep(3);
    check($sub($call([], $browser('203.0.113.40'))) !== $w1, 'after the window it is a new click');
    $harness->setSetting('click_debounce_seconds', '0');
    $z1 = $sub($call([], $browser('203.0.113.41')));
    check($sub($call([], $browser('203.0.113.41'))) !== $z1, 'window 0 records every request');
} catch (\Throwable $e) {
    check(false, 'unexpected exception: ' . $e->getMessage());
} finally {
    $harness->stop();
}

echo $failures === 0 ? "Click API debounce tests passed\n" : "$failures check(s) FAILED\n";
exit($failures === 0 ? 0 : 1);
