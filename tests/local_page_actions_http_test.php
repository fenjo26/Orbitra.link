<?php
/**
 * tests/local_page_actions_http_test.php
 *
 * The four local-page actions over the real api.php, on the test server:
 * local_landing_create / local_landing_write_file /
 * local_offer_create / local_offer_write_file. These are what the AI
 * assistant and the MCP connector call to make or edit a local landing or
 * offer.
 *
 * The regression worth pinning: a helper in core/LocalPageActions.php once
 * shared its name with one of api.php's own functions, so the require inside
 * this case was a fatal "cannot redeclare" and all four actions answered
 * HTTP 500 with an empty body — from 2.1.3 to 2.2.9, while the unit tests
 * stayed green because they load the file without api.php.
 *
 * Run from the project root:
 *
 *     php tests/local_page_actions_http_test.php
 */

$repoRoot = dirname(__DIR__);
require_once $repoRoot . '/tests/lib/http.php';
date_default_timezone_set('UTC');

$passed = 0;
$failed = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  ok   $label\n";
    } else {
        $failed++;
        echo "  FAIL: $label" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

$harness = new OrbitraTestHarness($repoRoot);
$harness->useProductionRouter();
$harness->start();

try {
    $pdo = $harness->getPdo();
    $pdo->prepare("INSERT INTO users (username, password, role, is_active, permissions_json) VALUES (?, ?, 'admin', 1, '{}')")
        ->execute(['lp_admin', password_hash('pass123', PASSWORD_DEFAULT)]);

    $resp = $harness->postWithHeaders('/api.php?action=login', json_encode(['username' => 'lp_admin', 'password' => 'pass123']), ['Content-Type: application/json']);
    $body = json_decode($resp['body'], true);
    preg_match('/ORBITRASESSID=([^;]+)/', $resp['headers']['Set-Cookie'] ?? '', $m);
    $headers = [
        'Cookie: ORBITRASESSID=' . ($m[1] ?? ''),
        'Content-Type: application/json',
        'X-CSRF-Token: ' . ($body['data']['csrf_token'] ?? ''),
    ];
    $post = static function (string $action, array $payload) use ($harness, $headers): array {
        $r = $harness->postWithHeaders("/api.php?action=$action", json_encode($payload), $headers);
        return [$r['code'], json_decode($r['body'], true), $r['body']];
    };

    $html = '<!doctype html><html><head><meta charset="utf-8"><title>Test</title></head>'
        . '<body><h1>Local page test</h1></body></html>';

    echo "\n== local landing ==\n";
    [$code, $data, $raw] = $post('local_landing_create', ['name' => 'HTTP test landing', 'html' => $html]);
    $landingId = (int) ($data['data']['id'] ?? 0);
    check('local_landing_create: 200 and an id', $code === 200 && $landingId > 0, "HTTP $code " . substr($raw, 0, 160));
    check('index.html is listed', in_array('index.html', $data['data']['files'] ?? [], true));
    $landingDir = $harness->getWorkingDir() . '/landings/' . ($data['data']['slug'] ?? '');
    check('index.html is on disk with the given HTML', is_file("$landingDir/index.html") && str_contains((string) file_get_contents("$landingDir/index.html"), 'Local page test'));

    [$code, $data, $raw] = $post('local_landing_write_file', ['id' => $landingId, 'path' => 'index.html', 'content' => $html . '<!-- edited -->']);
    check('local_landing_write_file: 200', $code === 200 && ($data['status'] ?? '') === 'success', "HTTP $code " . substr($raw, 0, 160));
    check('the edited file is on disk', str_contains((string) @file_get_contents("$landingDir/index.html"), '<!-- edited -->'));

    [$code, $data, $raw] = $post('local_landing_write_file', ['id' => $landingId, 'path' => 'app.js', 'content' => 'window.lp = true;']);
    check('a new file can be added', $code === 200 && ($data['data']['created'] ?? false) === true && is_file("$landingDir/app.js"), "HTTP $code " . substr($raw, 0, 160));

    echo "\n== local offer ==\n";
    [$code, $data, $raw] = $post('local_offer_create', ['name' => 'HTTP test offer', 'html' => $html, 'url' => 'https://example.test/go']);
    $offerId = (int) ($data['data']['id'] ?? 0);
    check('local_offer_create: 200 and an id', $code === 200 && $offerId > 0, "HTTP $code " . substr($raw, 0, 160));

    [$code, $data, $raw] = $post('local_offer_write_file', ['id' => $offerId, 'path' => 'index.html', 'content' => $html . '<!-- offer edited -->']);
    $offerDir = $harness->getWorkingDir() . '/offers/' . $offerId;
    check('local_offer_write_file: 200', $code === 200 && ($data['status'] ?? '') === 'success', "HTTP $code " . substr($raw, 0, 160));
    check('the edited offer file is on disk', str_contains((string) @file_get_contents("$offerDir/index.html"), '<!-- offer edited -->'));

    echo "\n== errors are answers, not a fatal ==\n";
    [$code, $data, $raw] = $post('local_landing_write_file', ['id' => 999999, 'path' => 'index.html', 'content' => 'x']);
    check('unknown landing: a JSON error with a message', $code === 200 && ($data['status'] ?? '') === 'error' && ($data['message'] ?? '') !== '', "HTTP $code " . substr($raw, 0, 160));
} catch (Throwable $e) {
    $failed++;
    echo "  FAIL: exception — " . $e->getMessage() . "\n";
} finally {
    $harness->stop();
}

echo "\n" . str_repeat('-', 60) . "\n";
echo "$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
