<?php
// tests/stream_flow_test.php
//
// Flow diagram data (orbitraStreamFlow in core/stream_stats.php): hits per
// (stream, landing, offer) for a period, raw clicks plus the frozen rollup
// half past the stats seam. The seam is cached per process, so each mode runs
// in its own child process.
//
// Run: php tests/stream_flow_test.php

require_once __DIR__ . '/../core/stream_stats.php';

$mode = $argv[1] ?? '';
if ($mode === '') {
    $failed = 0;
    foreach (['raw', 'frozen'] as $child) {
        passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . $child, $code);
        $failed += $code === 0 ? 0 : 1;
    }
    echo $failed === 0 ? "ALL PASSED\n" : "$failed MODE(S) FAILED\n";
    exit($failed === 0 ? 0 : 1);
}

$failures = 0;
$assert = function (string $label, $got, $expected) use (&$failures, $mode) {
    $ok = $got === $expected;
    echo ($ok ? '  ok   ' : '  FAIL ') . "[$mode] $label";
    if (!$ok) {
        echo ' — got ' . var_export($got, true) . ', expected ' . var_export($expected, true);
        $failures++;
    }
    echo "\n";
};

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT)");
$pdo->exec("CREATE TABLE clicks (id INTEGER PRIMARY KEY, campaign_id INTEGER, stream_id INTEGER, landing_id INTEGER, offer_id INTEGER,
    is_conversion INTEGER DEFAULT 0, created_at DATETIME)");
$pdo->exec("CREATE TABLE stats_place_country (hour_utc INTEGER, campaign_id INTEGER, stream_id INTEGER, offer_id INTEGER, landing_id INTEGER,
    source_id INTEGER, country_id INTEGER, is_safe INTEGER, clicks INTEGER, conv_clicks INTEGER)");

$now = strtotime('2026-12-10 12:00:00 UTC');
$add = static function (int $n, int $stream, ?int $landing, ?int $offer, string $at, int $conv = 0, int $campaign = 1) use ($pdo): void {
    $ins = $pdo->prepare('INSERT INTO clicks (campaign_id, stream_id, landing_id, offer_id, is_conversion, created_at) VALUES (?, ?, ?, ?, ?, ?)');
    for ($i = 0; $i < $n; $i++) {
        $ins->execute([$campaign, $stream, $landing, $offer, $i < $conv ? 1 : 0, $at]);
    }
};
// Today: stream 10 → landing 5 (8 hits, 3 went on to offer 7, 1 converted),
// stream 11 → offer 8 direct (4), stream 12 action (2, no landing/offer).
$add(5, 10, 5, null, '2026-12-10 10:00:00');
$add(3, 10, 5, 7, '2026-12-10 10:05:00', 1);
$add(4, 11, null, 8, '2026-12-10 10:10:00');
$add(2, 12, null, null, '2026-12-10 10:15:00');
$add(9, 10, 5, 7, '2026-12-10 10:20:00', 0, 2); // another campaign
$add(6, 10, 5, 7, '2026-12-08 10:00:00');       // outside "today"

if ($mode === 'frozen') {
    // Everything through 09:00 today is frozen; rollup rows carry that half.
    $seamHour = (int) (strtotime('2026-12-10 09:00:00 UTC') / 3600);
    $pdo->prepare("INSERT INTO settings (key, value) VALUES ('stats_frozen_through_hour', ?)")->execute([(string) $seamHour]);
    $pdo->prepare('INSERT INTO stats_place_country VALUES (?, 1, 10, 7, 5, 0, 0, 0, 10, 2)')->execute([$seamHour - 2]);
    $pdo->prepare('INSERT INTO stats_place_country VALUES (?, 1, 10, 7, 5, 0, 0, 0, 99, 0)')->execute([$seamHour - 200]); // outside
    // A raw click before the seam is already in the rollup: must not double count.
    $add(1, 10, 5, 7, '2026-12-10 08:30:00');
}

$edges = orbitraStreamFlow($pdo, 1, 'today', 0, $now);
$byKey = [];
foreach ($edges as $e) {
    $byKey[$e['stream_id'] . '/' . $e['landing_id'] . '/' . $e['offer_id']] = [$e['visitors'], $e['conversions']];
}
$frozen = $mode === 'frozen';
$assert('landing without offer (stayed on the landing)', $byKey['10/5/0'] ?? null, [5, 0]);
$assert('landing → offer', $byKey['10/5/7'] ?? null, $frozen ? [13, 3] : [3, 1]);
$assert('direct offer: landing 0', $byKey['11/0/8'] ?? null, [4, 0]);
$assert('action: no landing, no offer', $byKey['12/0/0'] ?? null, [2, 0]);
$assert('other campaigns and other days excluded', count($byKey), 4);
$assert('largest edge first', $edges[0]['visitors'], $frozen ? 13 : 5);

exit($failures === 0 ? 0 : 1);
