<?php
/**
 * Facebook's app preloads a landing with "X-Purpose: preview". Through
 * kclient.php the mark must reach the tracker: the preload writes no click,
 * is not cacheable, and does not replace the visitor's saved click.
 * A real page with kclient.php is served over HTTP by a second php -S.
 *
 * Usage: php tests/kclient_preload_test.php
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
$site = sys_get_temp_dir() . '/orbitra_preload_' . bin2hex(random_bytes(6));
mkdir($site);
$proc = null;

try {
    $pdo = $harness->getPdo();
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $cid = 720001;
    $token = 'preload' . bin2hex(random_bytes(8));
    $pdo->prepare("INSERT INTO campaigns (id, name, alias, token, state, is_archived) VALUES (?, 'Preload', 'preload', ?, 'active', 0)")->execute([$cid, $token]);
    $pdo->prepare("INSERT INTO offers (id, name, url, is_local, state, is_archived) VALUES (?, 'O', 'https://offer.example/', 0, 'active', 0)")->execute([$cid + 1]);
    $pdo->prepare("INSERT INTO streams (id, campaign_id, offer_id, name, type, position, schema_type, is_active, collect_clicks) VALUES (?, ?, ?, 'S', 'regular', 1, 'redirect', 1, 1)")->execute([$cid + 2, $cid, $cid + 1]);
    $harness->setSetting('click_debounce_seconds', '0');
    $harness->setSetting('ignore_prefetch', '1');

    copy(dirname(__DIR__) . '/kclient.php', $site . '/kclient.php');
    $make = '<?php %s require __DIR__ . "/kclient.php"; $c = new KClickClient(' . var_export($harness->getBaseUrl() . '/', true) . ', ' . var_export($token, true) . '); $c->sendAllParams(); $c->execute(); echo "LANDING";';
    file_put_contents($site . '/index.php', sprintf($make, ''));
    file_put_contents($site . '/late.php', sprintf($make, 'echo str_repeat("x", 9000); flush();'));

    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
    fclose($sock);
    $proc = proc_open([PHP_BINARY, '-d', 'output_buffering=0', '-S', "127.0.0.1:$port", '-t', $site],
        [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
    for ($i = 0; $i < 50 && !($up = @fsockopen('127.0.0.1', $port)); $i++) {
        usleep(100000);
    }

    $open = static function (string $page, array $headers = []) use ($port): array {
        $ch = curl_init("http://127.0.0.1:$port/$page?fbclid=AD1");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 15,
            CURLOPT_USERAGENT => 'Mozilla/5.0 [FB_IAB/FB4A;FBAV/569.0;]', CURLOPT_HTTPHEADER => $headers]);
        $raw = (string) curl_exec($ch);
        $size = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        return ['headers' => strtolower(substr($raw, 0, $size)), 'body' => substr($raw, $size)];
    };
    $count = static fn(): int => (int) $pdo->query("SELECT COUNT(*) FROM clicks WHERE campaign_id = $cid")->fetchColumn();

    $p = $open('index.php', ['X-Purpose: preview']);
    check(strpos($p['body'], 'LANDING') !== false, 'the preload still gets the page');
    check($count() === 0, 'the preload writes no click');
    check(strpos($p['headers'], 'no-store') !== false, 'the preload is marked no-store');
    check(strpos($p['headers'], 'orbitra_subid') === false, 'the preload does not set the click cookie');

    $r = $open('index.php');
    check($count() === 1, 'the real open is counted');
    check(strpos($r['headers'], 'orbitra_subid') !== false, 'the real open saves its click');

    $open('late.php', ['X-Purpose: preview']);
    check($count() === 2, 'headers already sent: counted, because no-store cannot be guaranteed');

    $harness->setSetting('ignore_prefetch', '0');
    $q = $open('index.php', ['X-Purpose: preview']);
    check($count() === 3 && strpos($q['headers'], 'orbitra_subid') !== false, 'ignore_prefetch off: the preload counts as before');
} catch (\Throwable $e) {
    check(false, 'unexpected exception: ' . $e->getMessage());
} finally {
    if (is_resource($proc)) {
        proc_terminate($proc);
    }
    $harness->stop();
    array_map('unlink', glob($site . '/*'));
    @rmdir($site);
}

echo $failures === 0 ? "KClient preload tests passed\n" : "$failures check(s) FAILED\n";
exit($failures === 0 ? 0 : 1);
