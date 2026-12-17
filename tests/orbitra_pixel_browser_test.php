<?php
/**
 * Orbitra Pixel in a real browser (headless Chrome), the way a buyer uses it:
 * a landing on ANOTHER site with the card's code → the click registers and
 * the campaign's Facebook pixel lands on the page; then that site's thank-you
 * page with the thank-you code (no subid in its URL) → the lead is recorded on
 * the landing's click and the pixel fires Lead on load.
 *
 * Skips (exit 0) when Google Chrome is not installed.
 *
 *     php tests/orbitra_pixel_browser_test.php
 */
require_once __DIR__ . '/lib/http.php';

$chrome = null;
foreach (['/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser'] as $c) {
    if (is_file($c)) {
        $chrome = $c;
        break;
    }
}
if ($chrome === null) {
    echo "SKIP: Chrome not found\n";
    exit(0);
}

$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $failed += $ok ? 0 : 1;
};

$harness = new OrbitraTestHarness(dirname(__DIR__));
$harness->useProductionRouter();
$harness->start();
$site = sys_get_temp_dir() . '/orbitra_px_site_' . bin2hex(random_bytes(4));
$profile = sys_get_temp_dir() . '/orbitra_px_chrome_' . bin2hex(random_bytes(4));
mkdir($site);
mkdir($profile);
$sitePort = 0;
$siteProc = null;
try {
    $pdo = $harness->getPdo();
    $tracker = rtrim($harness->getBaseUrl(), '/');
    $pdo->exec("INSERT OR REPLACE INTO settings (key, value) VALUES ('postback_key', 'pxkey')");
    $pdo->prepare("INSERT INTO campaigns (name, alias, token, state, is_archived) VALUES ('PX browser', 'pxbrowser', 'pxb-tok', 'active', 0)")->execute();
    $cid = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO offers (name, url, is_local, state, is_archived) VALUES ('PX offer', 'https://example.com/offer?s={subid}', 0, 'active', 0)")->execute();
    $offerId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO streams (campaign_id, name, type, position, schema_type, action_payload, schema_custom_json, is_active, collect_clicks)
        VALUES (?, 's', 'regular', 1, 'redirect', '', ?, 1, 1)")->execute([$cid, json_encode(['offers' => [['id' => $offerId, 'weight' => 100]]])]);
    $pdo->prepare("INSERT INTO campaign_pixels (campaign_id, type, pixel_id, token, events, is_active, browser_pixel) VALUES (?, 'facebook', '2222222222', '', 'PageView,Lead', 1, 1)")->execute([$cid]);
    $pdo = null;

    // The buyer's own site: the card's two snippets, verbatim shape.
    $head = "<script>\n  var orbitra_db_url = '$tracker';\n  var orbitra_campaign_token = 'pxb-tok';\n</script>\n<script src=\"$tracker/tracking.js\"></script>";
    $headTy = "<script>\n  var orbitra_db_url = '$tracker';\n  var orbitra_campaign_token = 'pxb-tok';\n  var orbitra_conversion = 'lead';\n</script>\n<script src=\"$tracker/tracking.js\"></script>";
    file_put_contents("$site/landing.html", "<!DOCTYPE html><html><head><title>LP</title>$head</head><body><a href=\"{offer}\" data-orbitra-offer>Order</a></body></html>");
    file_put_contents("$site/thanks.html", "<!DOCTYPE html><html><head><title>Thanks</title>$headTy</head><body>Thank you</body></html>");
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $sitePort = (int) explode(':', stream_socket_get_name($sock, false))[1];
    fclose($sock);
    $siteProc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$sitePort", '-t', $site], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    usleep(400000);

    $dump = static function (string $url) use ($chrome, $profile): string {
        $cmd = [$chrome, '--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check',
            '--user-data-dir=' . $profile, '--virtual-time-budget=8000', '--dump-dom', $url];
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($p);
        return (string) $out;
    };

    $lp = $dump("http://127.0.0.1:$sitePort/landing.html?utm_source=fb");
    $check('landing: the campaign pixel is on the page', str_contains($lp, 'data-orbitra-pixel') && str_contains($lp, 'fbq("init","2222222222")'), substr($lp, 0, 600));
    $check('landing: offer button filled through the tracker', preg_match('#href="' . preg_quote($tracker, '#') . '[^"]*_lp=1#', $lp) === 1);

    $pdo = $harness->getPdo();
    $click = $pdo->query("SELECT id FROM clicks WHERE campaign_id = $cid ORDER BY created_at DESC LIMIT 1")->fetchColumn();
    $check('landing: the click is registered', is_string($click) && $click !== '');

    $ty = $dump("http://127.0.0.1:$sitePort/thanks.html");
    $check('thank-you: pixel with Lead on load', str_contains($ty, 'fbq("init","2222222222")') && str_contains($ty, 'window.OrbitraPixelLead();'), substr($ty, 0, 600));
    $check('thank-you: Lead carries the landing click id', is_string($click) && str_contains($ty, '"' . $click . '_lead"'));
    usleep(500000);
    $conv = $pdo->prepare("SELECT status FROM conversions WHERE click_id = ?");
    $conv->execute([(string) $click]);
    $check('thank-you: lead recorded on the landing click', $conv->fetchColumn() === 'lead');
    $clicksAfter = (int) $pdo->query("SELECT COUNT(*) FROM clicks WHERE campaign_id = $cid")->fetchColumn();
    $check('thank-you: no new click registered', $clicksAfter === 1, (string) $clicksAfter);

    $dump("http://127.0.0.1:$sitePort/thanks.html");
    usleep(500000);
    $n = $pdo->prepare("SELECT COUNT(*) FROM conversions WHERE click_id = ?");
    $n->execute([(string) $click]);
    $check('thank-you reload: still one lead', (int) $n->fetchColumn() === 1);
} catch (\Throwable $e) {
    echo '  FAIL ' . $e->getMessage() . "\n";
    $failed++;
} finally {
    if (is_resource($siteProc)) {
        proc_terminate($siteProc);
    }
    $harness->stop();
    exec('rm -rf ' . escapeshellarg($site) . ' ' . escapeshellarg($profile));
}

echo $failed === 0 ? "\nALL PASSED\n" : "\n$failed FAILED\n";
exit($failed === 0 ? 0 : 1);
