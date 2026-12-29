<?php
/**
 * Browser pixel (core/BrowserPixels.php, migration 100), end to end:
 *  - a Pixel Vault profile saves without a CAPI token once the browser pixel
 *    is on, and is refused with neither;
 *  - attaching it to a campaign copies the switch;
 *  - the page the tracker serves for that campaign carries the pixel code
 *    (PageView, Lead on submit with eventID "<click>_lead");
 *  - another campaign with another profile gets its own pixel on the same page;
 *  - a pixel already pasted into the page is not injected twice.
 *
 * Usage: php tests/browser_pixel_http_test.php
 */
require_once __DIR__ . '/lib/http.php';
require_once __DIR__ . '/../core/BrowserPixels.php';

$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $failed += $ok ? 0 : 1;
};

// --- unit: script builder -----------------------------------------------------
$fbOnly = [['type' => 'facebook', 'pixel_id' => '1234567890', 'events' => ['PageView', 'Lead']]];
$s = orbitraBrowserPixelScript($fbOnly, 'clk1');
$check('meta: init + PageView', str_contains($s, 'fbq("init","1234567890")') && str_contains($s, 'fbq("track","PageView")'));
$check('meta: Lead with the CAPI event id', str_contains($s, '"clk1_lead"') && str_contains($s, 'fbq("track","Lead",{},{eventID:E})'));
$tt = [['type' => 'tiktok', 'pixel_id' => 'CABCDEF123', 'events' => ['PageView']]];
$s = orbitraBrowserPixelScript($tt, 'clk2');
$check('tiktok: load + page, no lead when not listed', str_contains($s, 'ttq.load("CABCDEF123")') && str_contains($s, 'ttq.page()') && !str_contains($s, 'SubmitForm'));
$check('pasted pixel skipped', orbitraBrowserPixelScript($fbOnly, 'c', '<script>fbq("init","1234567890")</script>') === '');

$check('link pixel: ?pixel= → Meta, ?tt_pixel= → TikTok, junk ignored',
    orbitraBrowserPixelsFromParams(['pixel' => '123456789012', 'tt_pixel' => 'CABC123DEF456', 'fbpixel' => '<x>'])
    === [['type' => 'facebook', 'pixel_id' => '123456789012', 'events' => ['PageView', 'Lead']],
         ['type' => 'tiktok', 'pixel_id' => 'CABC123DEF456', 'events' => ['PageView', 'Lead']]]);

// Thank-you page: Lead fires on load.
$tyPdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$tyPdo->exec("CREATE TABLE clicks (id TEXT PRIMARY KEY, campaign_id INTEGER, parameters_json TEXT)");
$tyPdo->exec("CREATE TABLE campaign_pixels (id INTEGER PRIMARY KEY, campaign_id INTEGER, type TEXT, pixel_id TEXT, events TEXT, is_active INTEGER, browser_pixel INTEGER)");
$tyPdo->exec("INSERT INTO clicks VALUES ('ty-click-1', 7, '{\"pixel\":\"555555555555\"}')");
ob_start();
orbitraBrowserPixelThankYouStart($tyPdo, 'thank_you.php', 'ty-click-1');
echo '<!DOCTYPE html><html><head><title>Thanks</title></head><body>ok</body></html>';
ob_end_flush();
$ty = (string) ob_get_clean();
$check('thank-you page: link pixel + Lead on load', str_contains($ty, 'fbq("init","555555555555")') && str_contains($ty, 'window.OrbitraPixelLead();'), $ty);
ob_start();
orbitraBrowserPixelThankYouStart($tyPdo, 'index.php', 'ty-click-1');
echo '<html><head></head><body>landing</body></html>';
$notTy = (string) ob_get_clean();
$check('other bundle pages are not wrapped', !str_contains($notTy, 'data-orbitra-pixel'));

foreach (['thank_you.php', 'thank-you.html', 'thankyou.htm', 'thanks.html', 'Spasibo.php', 'success.php', 'order_success.html', 'merci.html', '/offers/5/thanks.html?subid=1'] as $ok) {
    $check("thank-you page: $ok", orbitraBrowserPixelIsThankYouPage($ok));
}
foreach (['index.html', 'order.php', 'thanks.css', 'thanksgiving.html', 'success.js', 'about.html'] as $no) {
    $check("not a thank-you page: $no", !orbitraBrowserPixelIsThankYouPage($no));
}
$check('manual mode: submit listener checks data-orbitra-lead=manual / window.orbitra_lead_manual',
    str_contains(orbitraBrowserPixelJs($fbOnly, 'c'), 'document.querySelector("[data-orbitra-lead=manual]")')
    && str_contains(orbitraBrowserPixelJs($fbOnly, 'c'), 'window.orbitra_lead_manual'));

// --- HTTP ---------------------------------------------------------------------
$harness = new OrbitraTestHarness(dirname(__DIR__));
$harness->useProductionRouter();
$harness->start();
$jar = tempnam(sys_get_temp_dir(), 'pxjar');
try {
    $pdo = $harness->getPdo();
    $base = $harness->getBaseUrl();
    $pdo->exec("DELETE FROM users WHERE username = 'px_admin'");
    $pdo->prepare("INSERT INTO users (username, password, role, is_active, permissions_json, timezone) VALUES (?, ?, 'admin', 1, '{}', 'UTC')")
        ->execute(['px_admin', password_hash('AdminPass123', PASSWORD_DEFAULT)]);
    try { $pdo->exec("DELETE FROM rate_limits"); } catch (\Throwable $e) {}

    $csrf = '';
    $call = static function (string $action, ?array $body = null) use ($base, $jar, &$csrf): array {
        $ch = curl_init($base . '/api.php?action=' . $action);
        $headers = ['Content-Type: application/json'];
        if ($csrf !== '') {
            $headers[] = 'X-CSRF-Token: ' . $csrf;
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
            CURLOPT_HTTPHEADER => $headers, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_TIMEOUT => 20]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        $raw = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $json = json_decode($raw, true) ?: [];
        if ($action === 'login' && !empty($json['data']['csrf_token'])) {
            $csrf = $json['data']['csrf_token'];
        }
        return [$code, $json];
    };
    $page = static function (string $path) use ($base): string {
        $ch = curl_init($base . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
            CURLOPT_TIMEOUT => 20, CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36',
            CURLOPT_HTTPHEADER => ['X-Forwarded-For: 8.8.8.' . random_int(2, 250)]]);
        return (string) curl_exec($ch);
    };

    [$c] = $call('login', ['username' => 'px_admin', 'password' => 'AdminPass123']);
    $check('admin logs in', $c === 200);

    [, $j] = $call('save_pixel_profile', ['traffic_source' => 'facebook', 'name' => 'No token, no browser', 'pixel_id' => '1111111111', 'browser_pixel' => 0]);
    $check('neither token nor browser pixel → refused', ($j['status'] ?? '') === 'error', json_encode($j));
    [, $j] = $call('save_pixel_profile', ['traffic_source' => 'facebook', 'name' => 'Browser A', 'pixel_id' => '2222222222', 'events' => 'PageView,Lead', 'browser_pixel' => 1]);
    $check('no token + browser pixel → saved', ($j['status'] ?? '') === 'success', json_encode($j));
    $profileA = (int) ($j['data']['id'] ?? 0);
    [, $j] = $call('save_pixel_profile', ['traffic_source' => 'facebook', 'name' => 'Quick add', 'pixel_id' => '4444444444']);
    $check('quick add without token → saved as a browser pixel', ($j['status'] ?? '') === 'success'
        && (int) $pdo->query('SELECT browser_pixel FROM pixel_profiles WHERE id = ' . (int) ($j['data']['id'] ?? 0))->fetchColumn() === 1, json_encode($j));
    [, $j] = $call('save_pixel_profile', ['traffic_source' => 'tiktok', 'name' => 'Browser B', 'pixel_id' => 'CTIKTOK0001', 'events' => 'PageView', 'browser_pixel' => 1]);
    $profileB = (int) ($j['data']['id'] ?? 0);
    [, $j] = $call('pixel_profiles_list');
    $listed = array_values(array_filter($j['data'] ?? [], static fn($p) => (int) $p['id'] === $profileA));
    $check('list reports the switch', ($listed[0]['browser_pixel'] ?? null) === 1);

    // Two campaigns, one shared action page (show_html), one profile each.
    $html = '<!DOCTYPE html><html><head><title>Offer</title></head><body><form><input name=phone></form></body></html>';
    $ids = [];
    foreach (['pxa' => $profileA, 'pxb' => $profileB] as $alias => $profile) {
        $pdo->prepare("INSERT INTO campaigns (name, alias, token, state, is_archived) VALUES (?, ?, ?, 'active', 0)")->execute([$alias, $alias, $alias . '-tok']);
        $cid = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO streams (campaign_id, name, type, position, schema_type, action_payload, schema_custom_json, is_active, collect_clicks)
            VALUES (?, 'page', 'regular', 1, 'action', ?, '{}', 1, 1)")->execute([$cid, 'show_html:' . $html]);
        [, $j] = $call('attach_pixel_profile', ['campaign_id' => $cid, 'pixel_profile_id' => $profile]);
        $check("attach to $alias", ($j['status'] ?? '') === 'success', json_encode($j));
        $ids[$alias] = $cid;
    }
    $check('attach copies the switch', (int) $pdo->query("SELECT browser_pixel FROM campaign_pixels WHERE campaign_id = {$ids['pxa']}")->fetchColumn() === 1);

    $a = $page("/pxa");
    $check('campaign A page carries pixel A', str_contains($a, 'fbq("init","2222222222")') && str_contains($a, 'data-orbitra-pixel="1"'), substr($a, 0, 400));
    $check('pixel goes into <head>', (int) strpos($a, 'data-orbitra-pixel') < (int) strpos($a, '</head>'));
    $check('campaign A: Lead on submit with "<click>_lead"', preg_match('/"[0-9a-f-]{36}_lead"/', $a) === 1);
    $check('campaign A page has no pixel B', !str_contains($a, 'CTIKTOK0001'));
    $b = $page("/pxb");
    $check('campaign B (same page) carries its TikTok pixel', str_contains($b, 'ttq.load("CTIKTOK0001")') && !str_contains($b, '2222222222'));

    $l = $page("/pxb?pixel=987654321012");
    $check('link pixel joins the campaign pixel', str_contains($l, 'fbq("init","987654321012")') && str_contains($l, 'ttq.load("CTIKTOK0001")'), substr($l, 0, 300));

    // tracking.js path: Click API hands the pixels over.
    $ch = curl_init($base . '/click_api/v3?token=pxa-tok&info=1&pixel=123123123123');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_TIMEOUT => 20,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36',
        CURLOPT_HTTPHEADER => ['X-Forwarded-For: 8.8.8.77']]);
    $api = json_decode((string) curl_exec($ch), true) ?: [];
    $pxInfo = $api['info']['pixels'] ?? null;
    $check('Click API: pixels for tracking.js (campaign + link)', is_array($pxInfo)
        && in_array('2222222222', $pxInfo['ids'] ?? [], true) && in_array('123123123123', $pxInfo['ids'] ?? [], true)
        && str_contains((string) ($pxInfo['js'] ?? ''), 'OrbitraPixelLead'), json_encode($api['info'] ?? $api));

    // Local offer html sub-pages: pixel everywhere, Lead on load on the thank-you page.
    $pdo->prepare("INSERT INTO offers (name, url, is_local, state, is_archived) VALUES ('Local', '', 1, 'active', 0)")->execute();
    $localOffer = (int) $pdo->lastInsertId();
    $offerDir = $harness->getWorkingDir() . '/offers/' . $localOffer;
    @mkdir($offerDir, 0777, true);
    file_put_contents("$offerDir/index.html", '<html><head></head><body>offer</body></html>');
    file_put_contents("$offerDir/thanks.html", '<html><head><title>T</title></head><body>thanks</body></html>');
    file_put_contents("$offerDir/about.html", '<html><head><title>A</title></head><body>about</body></html>');
    $pdo->prepare("INSERT INTO clicks (id, campaign_id, ip, user_agent, country_code, parameters_json, created_at) VALUES ('px-offer-click-1', ?, '1.1.1.1', 'UA', 'US', '{}', datetime('now'))")->execute([$ids['pxa']]);
    $t = $page("/offers/$localOffer/thanks.html?subid=px-offer-click-1");
    $check('offer thanks.html: pixel + Lead on load', str_contains($t, 'fbq("init","2222222222")') && str_contains($t, 'window.OrbitraPixelLead();'), substr($t, 0, 300));
    $o = $page("/offers/$localOffer/about.html?subid=px-offer-click-1");
    $check('offer about.html: pixel, no Lead on load', str_contains($o, 'fbq("init","2222222222")') && !str_contains($o, 'window.OrbitraPixelLead();'), substr($o, 0, 300));

    // Switch off on the profile → synced to the campaign → no pixel.
    [, $j] = $call('save_pixel_profile', ['id' => $profileA, 'traffic_source' => 'facebook', 'name' => 'Browser A', 'pixel_id' => '2222222222', 'browser_pixel' => 0]);
    $check('turning the switch off with no token → refused', ($j['status'] ?? '') === 'error');
    [, $j] = $call('save_pixel_profile', ['id' => $profileA, 'traffic_source' => 'facebook', 'name' => 'Browser A', 'pixel_id' => '2222222222', 'token' => 'EAATOKEN', 'browser_pixel' => 0]);
    $check('…with a token → saved', ($j['status'] ?? '') === 'success', json_encode($j));
    $a2 = $page("/pxa");
    $check('switch off reaches the campaign: page served, no pixel', str_contains($a2, 'name=phone') && !str_contains($a2, 'data-orbitra-pixel'), substr($a2, 0, 300));

    // Event URL: macros are accepted; a campaign's own URL survives the profile.
    $save = static fn(string $url, array $more = []) => $call('save_pixel_profile', $more + ['id' => $profileA, 'traffic_source' => 'facebook',
        'name' => 'Browser A', 'pixel_id' => '2222222222', 'event_url' => $url])[1];
    $campaignUrl = static fn(): string => (string) $pdo->query("SELECT event_source_url FROM campaign_pixels WHERE campaign_id = {$ids['pxa']}")->fetchColumn();
    foreach (['{campaign_url}', '{landing_url}', '{offer_url}', '{campaign_url}/thanks?c={clickid}', 'https://shop.example/ok'] as $url) {
        $j = $save($url);
        $check("event URL $url saved and synced", ($j['status'] ?? '') === 'success' && $campaignUrl() === $url, json_encode($j) . ' ' . $campaignUrl());
    }
    foreach (['{unknown}', 'thanks', '{clickid}'] as $url) {
        $check("event URL $url refused", ($save($url)['status'] ?? '') === 'error');
    }
    $save('');
    $check('inherited event URL is cleared with the profile', $campaignUrl() === '');
    $pdo->exec("UPDATE campaign_pixels SET event_source_url = '{campaign_url}' WHERE campaign_id = {$ids['pxa']}");
    $save('');
    $check("campaign's own event URL survives a profile edit", $campaignUrl() === '{campaign_url}', $campaignUrl());
    $call('attach_pixel_profile', ['campaign_id' => $ids['pxa'], 'pixel_profile_id' => $profileA]);
    $check('…and re-attaching the profile', $campaignUrl() === '{campaign_url}', $campaignUrl());
    $call('attach_pixel_profile', ['campaign_id' => $ids['pxa'], 'pixel_profile_id' => $profileB]);
    $check('…but not a switch to another source', $campaignUrl() === '', $campaignUrl());

    // The campaigns list carries what its copy-link button needs.
    $pdo->exec("INSERT INTO traffic_sources (name, parameters_json) VALUES ('Src', '[{\"param\":\"utm_source\",\"macro\":\"fb\"}]')");
    $pdo->exec('UPDATE campaigns SET source_id = ' . (int) $pdo->lastInsertId() . " WHERE id = {$ids['pxa']}");
    [, $j] = $call('campaigns');
    $row = array_values(array_filter($j['data'] ?? [], static fn($c) => (int) $c['id'] === $ids['pxa']))[0] ?? [];
    $check('campaigns list: source parameters', str_contains((string) ($row['source_parameters_json'] ?? ''), 'utm_source'), json_encode($j['message'] ?? ''));
} catch (\Throwable $e) {
    echo '  FAIL ' . $e->getMessage() . "\n";
    $failed++;
} finally {
    $harness->stop();
    @unlink($jar);
}

echo $failed === 0 ? "\nALL PASSED\n" : "\n$failed FAILED\n";
exit($failed === 0 ? 0 : 1);
