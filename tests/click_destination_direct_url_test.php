<?php
// The "Direction" of a click sent by a redirect stream to a URL of its own
// (Direct URL mode, or an offer entry carrying a URL): no offer_id lands on
// the click, and the log used to show "-" (demo campaign → nintendo.com).
//
//     php tests/click_destination_direct_url_test.php

require_once __DIR__ . '/../core/ClickDestination.php';

$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $failed += $ok ? 0 : 1;
};

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE clicks (id TEXT PRIMARY KEY, offer_id INTEGER, landing_id INTEGER, parameters_json TEXT, ip TEXT, user_agent TEXT, device_type TEXT,
    campaign_id INTEGER, referer TEXT, country_code TEXT, country TEXT, is_safe_page INTEGER DEFAULT 0, stream_id INTEGER)");
$pdo->exec("CREATE TABLE streams (id INTEGER PRIMARY KEY, name TEXT, schema_type TEXT, action_payload TEXT, schema_custom_json TEXT)");
$pdo->exec("CREATE TABLE offers (id INTEGER PRIMARY KEY, name TEXT, url TEXT, is_local INTEGER DEFAULT 0, affiliate_network_id INTEGER)");
$pdo->exec("CREATE TABLE landings (id INTEGER PRIMARY KEY, name TEXT, url TEXT)");
$pdo->exec("CREATE TABLE affiliate_networks (id INTEGER PRIMARY KEY, offer_params TEXT)");
$pdo->exec("CREATE TABLE campaigns (id INTEGER PRIMARY KEY, name TEXT, alias TEXT, domain_id INTEGER, source_id INTEGER)");

$streams = [
    1 => ['Direct URL', 'redirect', json_encode(['landings' => [], 'offers' => [], 'redirect_mode' => 'direct_url', 'direct_url' => 'https://www.nintendo.com/?s={subid}'])],
    2 => ['Own URL', 'redirect', json_encode(['offers' => [['url' => 'https://own.example/x', 'weight' => 100]]])],
    3 => ['Rotating URLs', 'redirect', json_encode(['offers' => [['url' => 'https://a.example/'], ['url' => 'https://b.example/']]])],
    4 => ['Tracker offer', 'redirect', json_encode(['offers' => [['id' => 9, 'weight' => 100]]])],
];
foreach ($streams as $id => [$name, $type, $custom]) {
    $pdo->prepare('INSERT INTO streams (id, name, schema_type, action_payload, schema_custom_json) VALUES (?, ?, ?, \'\', ?)')->execute([$id, $name, $type, $custom]);
}
$pdo->exec("INSERT INTO offers (id, name, url) VALUES (9, 'Offer Nine', 'https://offer.example/?cid={clickid}')");
foreach ([['c1', 1, null], ['c2', 2, null], ['c3', 3, null], ['c4', 4, 9]] as [$cid, $sid, $oid]) {
    $pdo->prepare("INSERT INTO clicks (id, offer_id, parameters_json, ip, campaign_id, country_code, stream_id) VALUES (?, ?, '{}', '1.2.3.4', 1, 'GR', ?)")
        ->execute([$cid, $oid, $sid]);
}

$d = orbitraClickDestinations($pdo, ['c1', 'c2', 'c3', 'c4']);
$check('direct URL mode → direct_url', ($d['c1']['kind'] ?? '') === 'direct_url', json_encode($d['c1'] ?? null));
$check('macros resolved with the click id', ($d['c1']['url'] ?? '') === 'https://www.nintendo.com/?s=c1', (string) ($d['c1']['url'] ?? ''));
$check('offer entry with its own URL', ($d['c2']['kind'] ?? '') === 'direct_url' && $d['c2']['url'] === 'https://own.example/x');
// Not guessed — but no longer "-": the click is named by its stream (tests/click_destination_name_test.php).
$check('two rotating URLs are not guessed', ($d['c3']['kind'] ?? '') === 'stream' && ($d['c3']['url'] ?? 'x') === '' && ($d['c3']['name'] ?? '') === 'Rotating URLs', json_encode($d['c3'] ?? null));
$check('tracker offer unchanged', ($d['c4']['kind'] ?? '') === 'offer' && $d['c4']['url'] === 'https://offer.example/?cid=c4', json_encode($d['c4'] ?? null));
$check('the offer goes by its name too', ($d['c4']['name'] ?? '') === 'Offer Nine' && ($d['c4']['id'] ?? 0) === 9);

echo $failed === 0 ? "\nALL PASSED\n" : "\n$failed FAILED\n";
exit($failed === 0 ? 0 : 1);
