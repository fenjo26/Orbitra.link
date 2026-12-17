<?php
// Offer conversion cap (core/offer_cap.php).
//
//     php tests/offer_cap_test.php

require_once __DIR__ . '/../core/offer_cap.php';

$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $failed += $ok ? 0 : 1;
};

// 2026-12-17 10:00 UTC = 13:00 Moscow, 2026-12-17 02:00 Los Angeles
$now = (new DateTimeImmutable('2026-12-17 10:00:00', new DateTimeZone('UTC')))->getTimestamp();

$fresh = static function (): PDO {
    orbitraOfferCapResetCache();
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE offers (id INTEGER PRIMARY KEY, capping_limit INTEGER DEFAULT 0, capping_timezone TEXT DEFAULT 'UTC',
        alt_offer_id INTEGER, state TEXT DEFAULT 'active', is_archived INTEGER DEFAULT 0)");
    $pdo->exec("CREATE TABLE conversions (id INTEGER PRIMARY KEY, offer_id INTEGER, status TEXT, created_at TEXT)");
    $pdo->exec("CREATE TABLE conversion_types (name TEXT, affect_cap INTEGER DEFAULT 1)");
    return $pdo;
};
$conv = static function (PDO $pdo, int $offer, string $at, string $status = 'lead', int $n = 1): void {
    for ($i = 0; $i < $n; $i++) {
        $pdo->prepare("INSERT INTO conversions (offer_id, status, created_at) VALUES (?, ?, ?)")->execute([$offer, $status, $at]);
    }
};

$check('day start UTC', orbitraOfferCapDayStartUtc('UTC', $now) === '2026-12-17 00:00:00');
$check('day start Moscow', orbitraOfferCapDayStartUtc('Europe/Moscow', $now) === '2026-12-16 21:00:00');
$check('day start LA', orbitraOfferCapDayStartUtc('America/Los_Angeles', $now) === '2026-12-17 08:00:00');
$check('bad timezone → UTC', orbitraOfferCapDayStartUtc('Mars/Base', $now) === '2026-12-17 00:00:00');

// 1: cap 3, alt 2. 2: no cap. 3: cap 1, alt 4 (paused). 5: no row data.
$pdo = $fresh();
$pdo->exec("INSERT INTO offers (id, capping_limit, alt_offer_id) VALUES (1, 3, 2), (2, 0, NULL), (3, 1, 4), (6, 2, NULL)");
$pdo->exec("INSERT INTO offers (id, state) VALUES (4, 'paused')");
$conv($pdo, 1, '2026-12-17 01:00:00', 'lead', 2);
$conv($pdo, 1, '2026-12-16 23:59:59', 'lead', 5); // yesterday
$check('under the cap → itself', orbitraOfferCapResolve($pdo, 1, $now) === 1);
$check('no cap → itself', orbitraOfferCapResolve($pdo, 2, $now) === 2);

$pdo = $fresh();
$pdo->exec("INSERT INTO offers (id, capping_limit, alt_offer_id) VALUES (1, 3, 2), (2, 0, NULL), (3, 1, 4), (6, 2, NULL), (7, 1, 8), (8, 1, 7)");
$pdo->exec("INSERT INTO offers (id, state) VALUES (4, 'paused')");
$pdo->exec("INSERT INTO conversion_types (name, affect_cap) VALUES ('trash', 0)");
$conv($pdo, 1, '2026-12-17 01:00:00', 'lead', 2);
$conv($pdo, 1, '2026-12-17 02:00:00', 'trash', 4);   // does not count
$check('excluded type does not count', orbitraOfferCapCount($pdo, 1, 'UTC', $now) === 2);
$conv($pdo, 1, '2026-12-17 03:00:00', 'rejected');    // counts
orbitraOfferCapResetCache();
$check('cap reached → alternative', orbitraOfferCapResolve($pdo, 1, $now) === 2);
$conv($pdo, 3, '2026-12-17 03:00:00');
$check('alternative paused → nowhere (0)', orbitraOfferCapResolve($pdo, 3, $now) === 0);
$conv($pdo, 6, '2026-12-17 03:00:00', 'sale', 2);
$check('capped without alternative → 0', orbitraOfferCapResolve($pdo, 6, $now) === 0);
$conv($pdo, 7, '2026-12-17 03:00:00');
$conv($pdo, 8, '2026-12-17 03:00:00');
$check('alternatives in a loop → 0, no hang', orbitraOfferCapResolve($pdo, 7, $now) === 0);

$list = [['id' => 1, 'weight' => 60], ['id' => 6, 'weight' => 30], ['id' => 9, 'weight' => 10], ['url' => 'https://x.example/', 'weight' => 5]];
$out = orbitraApplyOfferCaps($pdo, $list, $now);
$ids = array_map(static fn($i) => $i['id'] ?? 'url', $out);
$check('capped → alt, capped w/o alt dropped, others kept', $ids === [2, 9, 'url'], json_encode($ids));
$check('alt keeps the weight and notes the source', ($out[0]['weight'] ?? 0) === 60 && ($out[0]['capped_from'] ?? 0) === 1);

$all = orbitraApplyOfferCaps($pdo, [['id' => 6, 'weight' => 100]], $now);
$check('everything capped, nowhere to go → list unchanged', $all === [['id' => 6, 'weight' => 100]]);
$check('nothing capped → same array', orbitraApplyOfferCaps($pdo, [['id' => 2, 'weight' => 1]], $now) === [['id' => 2, 'weight' => 1]]);
$check('single legacy offer → alt', orbitraOfferCapSingle($pdo, 1, $now) === 2);
$check('single legacy offer, nowhere → keeps it', orbitraOfferCapSingle($pdo, 6, $now) === 6);

// Moscow day: a conversion at 22:00 UTC on the 16th is "today" in Moscow.
$pdo = $fresh();
$pdo->exec("INSERT INTO offers (id, capping_limit, capping_timezone, alt_offer_id) VALUES (1, 1, 'Europe/Moscow', 2), (2, 0, 'UTC', NULL)");
$conv($pdo, 1, '2026-12-16 22:00:00');
$check('timezone decides what "today" is', orbitraOfferCapResolve($pdo, 1, $now) === 2);

echo $failed === 0 ? "\nALL PASSED\n" : "\n$failed FAILED\n";
exit($failed === 0 ? 0 : 1);
