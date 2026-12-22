<?php
// The "Direction" of a click whose place has no URL — and of a click that
// recorded nothing but its stream.
//
// An offer uploaded to the tracker (is_local, an archive or a LeadForge page),
// a landing the tracker shows itself, an offer or landing deleted after the
// click, a stream with several rotating URLs of its own or with nothing to
// send the visitor to: the log, the dashboard's "Recent clicks" and the click
// card all read "-" for them — an empty cell where the reader looks for where
// the visitor went. Every destination now carries the NAME of the place
// (offer / landing / stream) next to the URL it may or may not have.
//
//     php tests/click_destination_name_test.php

require_once __DIR__ . '/../core/ClickDestination.php';

$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $failed += $ok ? 0 : 1;
};

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE clicks (id TEXT PRIMARY KEY, campaign_id INTEGER, offer_id INTEGER, landing_id INTEGER, stream_id INTEGER,
    parameters_json TEXT, ip TEXT, user_agent TEXT, device_type TEXT, referer TEXT, country TEXT, country_code TEXT, is_safe_page INTEGER DEFAULT 0)");
$pdo->exec("CREATE TABLE streams (id INTEGER PRIMARY KEY, name TEXT, schema_type TEXT, action_payload TEXT, schema_custom_json TEXT)");
$pdo->exec("CREATE TABLE offers (id INTEGER PRIMARY KEY, name TEXT, url TEXT, is_local INTEGER DEFAULT 0, affiliate_network_id INTEGER)");
$pdo->exec("CREATE TABLE landings (id INTEGER PRIMARY KEY, name TEXT, url TEXT, type TEXT)");
$pdo->exec("CREATE TABLE affiliate_networks (id INTEGER PRIMARY KEY, offer_params TEXT)");
$pdo->exec("CREATE TABLE campaigns (id INTEGER PRIMARY KEY, name TEXT, alias TEXT, domain_id INTEGER, source_id INTEGER)");

$pdo->exec("INSERT INTO campaigns (id, name) VALUES (1, 'GT Casino')");
$pdo->exec("INSERT INTO affiliate_networks (id, offer_params) VALUES (1, '&sub1={subid}')");

// id => [name, url, is_local, network]
foreach ([
    1 => ['Winner Casino', 'https://go.example/?offer=1', 0, 1],       // a network offer
    2 => ['Winner Casino (upload)', null, 1, null],                     // an uploaded page: no URL at all
    3 => ['Broken offer', '', 0, null],                                 // saved without a URL
] as $id => [$name, $url, $local, $network]) {
    $pdo->prepare('INSERT INTO offers (id, name, url, is_local, affiliate_network_id) VALUES (?, ?, ?, ?, ?)')
        ->execute([$id, $name, $url, $local, $network]);
}
// id => [name, url, type]
foreach ([
    1 => ['Preland GT', 'https://pre.example/gt', 'redirect'],
    2 => ['Preland (upload)', null, 'local'],
] as $id => [$name, $url, $type]) {
    $pdo->prepare('INSERT INTO landings (id, name, url, type) VALUES (?, ?, ?, ?)')->execute([$id, $name, $url, $type]);
}
// id => [name, type, payload, custom]
foreach ([
    1 => ['Основной поток', 'redirect', '', json_encode(['offers' => [['url' => 'https://a.example/'], ['url' => 'https://b.example/']]])],
    2 => ['', 'cloak', '', json_encode(['offers' => []])],
    3 => ['Money', 'cloak', '', json_encode(['offers' => [['id' => 1, 'weight' => 100]]])],
    4 => ['For bots', 'action', 'not_found', '{}'],
    5 => ['White page', 'cloak', '', json_encode(['safe_mode' => 'landing'])],
] as $id => [$name, $type, $payload, $custom]) {
    $pdo->prepare('INSERT INTO streams (id, name, schema_type, action_payload, schema_custom_json) VALUES (?, ?, ?, ?, ?)')
        ->execute([$id, $name, $type, $payload, $custom]);
}

// id => [offer, landing, stream, safe]
$clicks = [
    'local-offer' => [2, null, 1, 0],
    'no-url-offer' => [3, null, 1, 0],
    'deleted-offer' => [777, null, 1, 0],
    'local-landing' => [null, 2, 1, 0],
    'remote-landing' => [null, 1, 1, 0],
    'deleted-landing' => [null, 888, 1, 0],
    'rotating-urls' => [null, null, 1, 0],
    'nothing-recorded' => [null, null, 3, 0],
    'unnamed-stream' => [null, null, 2, 0],
    'deleted-stream' => [null, null, 999, 0],
    'no-stream' => [null, null, null, 0],
    'no-url-offer-landing' => [3, 1, 1, 0],
    'safe-local-offer' => [2, null, 5, 1],
    'safe-landing' => [null, 1, 5, 1],
    'safe-html' => [null, null, 5, 1],
    'network-offer' => [1, null, 3, 0],
    'legacy-safe-offer' => [1, null, 5, 1],
    'action' => [null, null, 4, 0],
];
$ins = $pdo->prepare('INSERT INTO clicks (id, campaign_id, offer_id, landing_id, stream_id, parameters_json, ip, referer, country, country_code, is_safe_page)
    VALUES (?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
foreach ($clicks as $id => [$offer, $landing, $stream, $safe]) {
    $ins->execute([$id, $offer, $landing, $stream, '{}', '190.143.236.46', '', 'Guatemala', 'GT', $safe]);
}

$d = orbitraClickDestinations($pdo, array_keys($clicks));
$of = static fn (string $id) => $d[$id] ?? null;
$json = static fn (string $id) => json_encode($d[$id] ?? null);

echo "An offer whose page the tracker serves\n";
$check('local offer is the offer, not "-"', ($of('local-offer')['kind'] ?? '') === 'offer', $json('local-offer'));
$check('…named, with no URL to show', ($of('local-offer')['name'] ?? '') === 'Winner Casino (upload)' && ($of('local-offer')['url'] ?? 'x') === '', $json('local-offer'));
$check('…flagged local (page served by the tracker)', ($of('local-offer')['local'] ?? false) === true && ($of('local-offer')['id'] ?? 0) === 2, $json('local-offer'));
$check('an offer saved without a URL is named the same way, not flagged local', ($of('no-url-offer')['kind'] ?? '') === 'offer'
    && ($of('no-url-offer')['name'] ?? '') === 'Broken offer' && !array_key_exists('local', $of('no-url-offer')), $json('no-url-offer'));
// The router sends such a click on to a landing of the click when there is one (index.php): the landing is where the visitor went.
$check('…but with a landing on the click, the landing is where they went', ($of('no-url-offer-landing')['kind'] ?? '') === 'landing'
    && ($of('no-url-offer-landing')['url'] ?? '') === 'https://pre.example/gt' && ($of('no-url-offer-landing')['id'] ?? 0) === 1, $json('no-url-offer-landing'));

echo "Deleted after the click\n";
$check('deleted offer → offer, missing', ($of('deleted-offer')['kind'] ?? '') === 'offer' && ($of('deleted-offer')['missing'] ?? false) === true
    && ($of('deleted-offer')['id'] ?? 0) === 777 && ($of('deleted-offer')['name'] ?? 'x') === '', $json('deleted-offer'));
$check('deleted landing → landing, missing', ($of('deleted-landing')['kind'] ?? '') === 'landing' && ($of('deleted-landing')['missing'] ?? false) === true
    && ($of('deleted-landing')['id'] ?? 0) === 888, $json('deleted-landing'));
$check('deleted stream → stream, missing', ($of('deleted-stream')['kind'] ?? '') === 'stream' && ($of('deleted-stream')['missing'] ?? false) === true
    && ($of('deleted-stream')['id'] ?? 0) === 999, $json('deleted-stream'));

echo "Landings\n";
$check('uploaded landing → its name, no URL', ($of('local-landing')['kind'] ?? '') === 'landing'
    && ($of('local-landing')['name'] ?? '') === 'Preland (upload)' && ($of('local-landing')['url'] ?? 'x') === '', $json('local-landing'));
$check('landing with a URL → URL and name', ($of('remote-landing')['kind'] ?? '') === 'landing'
    && ($of('remote-landing')['url'] ?? '') === 'https://pre.example/gt' && ($of('remote-landing')['name'] ?? '') === 'Preland GT', $json('remote-landing'));

echo "Only the stream is known\n";
$check('several rotating URLs → the stream, no URL guessed', ($of('rotating-urls')['kind'] ?? '') === 'stream'
    && ($of('rotating-urls')['name'] ?? '') === 'Основной поток' && ($of('rotating-urls')['url'] ?? 'x') === ''
    && !isset($of('rotating-urls')['missing']), $json('rotating-urls'));
$check('a stream that offered nothing → the stream', ($of('nothing-recorded')['kind'] ?? '') === 'stream'
    && ($of('nothing-recorded')['name'] ?? '') === 'Money', $json('nothing-recorded'));
$check('an unnamed stream is not a deleted one', ($of('unnamed-stream')['kind'] ?? '') === 'stream'
    && ($of('unnamed-stream')['name'] ?? 'x') === '' && !isset($of('unnamed-stream')['missing']), $json('unnamed-stream'));
$check('no stream at all (a pixel impression) → none', $of('no-stream') === ['kind' => 'none', 'url' => '', 'action' => '', 'payload' => '', 'name' => '', 'id' => 0], $json('no-stream'));

echo "The safe page is never read as the money offer\n";
$check('a local offer picked as the white page → safe page', ($of('safe-local-offer')['kind'] ?? '') === 'safe_page', $json('safe-local-offer'));
$check('…and the white page is named', ($of('safe-local-offer')['name'] ?? '') === 'Winner Casino (upload)' && ($of('safe-local-offer')['id'] ?? 0) === 2, $json('safe-local-offer'));
$check('a landing picked as the white page → safe page, named', ($of('safe-landing')['kind'] ?? '') === 'safe_page'
    && ($of('safe-landing')['name'] ?? '') === 'Preland GT', $json('safe-landing'));
$check('inline white page → safe page, no name', ($of('safe-html')['kind'] ?? '') === 'safe_page' && ($of('safe-html')['name'] ?? 'x') === '', $json('safe-html'));

echo "What already worked keeps working\n";
$check('network offer → resolved URL (network sub1 + click id)', ($of('network-offer')['kind'] ?? '') === 'offer'
    && ($of('network-offer')['url'] ?? '') === 'https://go.example/?offer=1&sub1=network-offer', $json('network-offer'));
$check('…and now its name', ($of('network-offer')['name'] ?? '') === 'Winner Casino' && ($of('network-offer')['id'] ?? 0) === 1, $json('network-offer'));
$check('a remote offer on a legacy safe row still resolves to its URL', ($of('legacy-safe-offer')['kind'] ?? '') === 'offer'
    && ($of('legacy-safe-offer')['url'] ?? '') === 'https://go.example/?offer=1&sub1=legacy-safe-offer', $json('legacy-safe-offer'));
$check('stream action → action', ($of('action')['kind'] ?? '') === 'action' && ($of('action')['action'] ?? '') === 'not_found', $json('action'));

echo "Input\n";
$check('no ids → empty', orbitraClickDestinations($pdo, []) === [] && orbitraClickDestinations($pdo, ['', '0']) === []);
$check('unknown ids are simply absent', !isset($d['nope']) && count($d) === count($clicks));
$check('ids are asked for once', count(orbitraClickDestinations($pdo, ['local-offer', 'local-offer', 'action'])) === 2);

echo $failed === 0 ? "\nALL PASSED\n" : "\n$failed FAILED\n";
exit($failed === 0 ? 0 : 1);
