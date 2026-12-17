<?php
// Orbitra Pixel card backend (core/OrbitraPixel.php): campaign summary and the
// page check, with a stand-in fetcher.
//
//     php tests/orbitra_pixel_test.php

require_once __DIR__ . '/../core/OrbitraPixel.php';

$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $failed += $ok ? 0 : 1;
};

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE campaigns (id INTEGER PRIMARY KEY, name TEXT, alias TEXT, token TEXT, source_id INTEGER, domain_id INTEGER, popup_mode TEXT, popup_config TEXT)");
$pdo->exec("CREATE TABLE domains (id INTEGER PRIMARY KEY, name TEXT)");
$pdo->exec("CREATE TABLE pixel_profiles (id INTEGER PRIMARY KEY, name TEXT)");
$pdo->exec("CREATE TABLE campaign_pixels (id INTEGER PRIMARY KEY, campaign_id INTEGER, pixel_profile_id INTEGER, type TEXT, pixel_id TEXT, token TEXT, events TEXT, is_active INTEGER, browser_pixel INTEGER)");
$pdo->exec("INSERT INTO domains VALUES (1, 'go.example.com')");
$pdo->exec("INSERT INTO campaigns VALUES (5, 'Nutra IT', 'nit', 'TOKEN5', 0, 1, 'on', NULL), (6, 'Other', 'oth', 'TOKEN6', 0, NULL, NULL, NULL)");
$pdo->exec("INSERT INTO pixel_profiles VALUES (1, 'Main FB')");
$pdo->exec("INSERT INTO campaign_pixels VALUES (1, 5, 1, 'facebook', '1111111111', 'EAA', 'PageView,Lead', 1, 1), (2, 5, NULL, 'tiktok', 'CTT0000000001', '', 'PageView', 1, 0)");

$s = orbitraPixelSummary($pdo, 5);
$check('summary: campaign, token, domain', ($s['campaign']['token'] ?? '') === 'TOKEN5' && $s['campaign']['domain'] === 'go.example.com');
$check('summary: browser + capi flags per pixel', ($s['pixels'][0]['browser'] ?? null) === true && $s['pixels'][0]['capi'] === true
    && $s['pixels'][0]['name'] === 'Main FB' && $s['pixels'][1]['browser'] === false);
$check('summary: popup on', $s['popup'] === true);
$check('summary: unknown campaign → null', orbitraPixelSummary($pdo, 99) === null);

$page = static fn(string $body): callable => static fn(string $u): array => ['url' => $u, 'status' => 200, 'body' => $body, 'error' => '', 'reason' => ''];
$good = "<html><head><script>var orbitra_db_url='https://go.example.com'; var orbitra_campaign_token = 'TOKEN5';</script><script src=\"https://go.example.com/tracking.js\"></script></head></html>";
$r = orbitraPixelCheckPage($pdo, 5, 'https://lp.example/', $page($good));
$keys = array_column($r['checks'], 'key');
$check('good page → ok', $r['ok'] === true && in_array('script_ok', $keys, true) && in_array('token_ok', $keys, true) && in_array('mode_landing', $keys, true), json_encode($r));

$r = orbitraPixelCheckPage($pdo, 5, 'https://lp.example/', $page(str_replace('TOKEN5', 'TOKEN6', $good)));
$other = array_values(array_filter($r['checks'], static fn($c) => $c['key'] === 'token_other'));
$check('another campaign\'s code → token_other with its token', $r['ok'] === false && ($other[0]['value'] ?? '') === 'TOKEN6');

$r = orbitraPixelCheckPage($pdo, 5, 'https://lp.example/', $page('<html><head></head><body>hi</body></html>'));
$check('no code → script_missing + token_missing', $r['ok'] === false && array_column($r['checks'], 'key') === ['script_missing', 'token_missing', 'mode_landing']);

$ty = str_replace("var orbitra_campaign_token = 'TOKEN5';", "var orbitra_campaign_token = 'TOKEN5'; var orbitra_conversion = 'lead';", $good)
    . "<script>fbq('init','1111111111')</script>";
$r = orbitraPixelCheckPage($pdo, 5, 'https://lp.example/thanks', $page($ty));
$keys = array_column($r['checks'], 'key');
$check('thank-you mode recognised; hand-pasted pixel warned', in_array('mode_thankyou', $keys, true) && in_array('pasted', $keys, true));

$r = orbitraPixelCheckPage($pdo, 6, 'https://lp.example/', $page(str_replace('TOKEN5', 'TOKEN6', $good)));
$check('campaign without pixels → no_pixels hint', in_array('no_pixels', array_column($r['checks'], 'key'), true));

$r = orbitraPixelCheckPage($pdo, 5, 'https://lp.example/', static fn($u) => ['url' => $u, 'status' => 0, 'body' => '', 'error' => '', 'reason' => 'private address']);
$check('guard refusal → blocked', $r['error'] === 'blocked' && $r['fetched'] === false);
$r = orbitraPixelCheckPage($pdo, 5, 'ftp://x', $page($good));
$check('non-http URL → bad_url', $r['error'] === 'bad_url');

echo $failed === 0 ? "\nALL PASSED\n" : "\n$failed FAILED\n";
exit($failed === 0 ? 0 : 1);
