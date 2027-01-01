<?php
// Issue #36: an ad with spend but no clicks must not overwrite the cost of
// other ads in its ad set.
// Run: php tests/cost_zero_click_ad_test.php

require_once __DIR__ . '/../core/ClickParams.php';
require_once __DIR__ . '/../core/CurrencyRates.php';
require_once __DIR__ . '/../core/CostImporter.php';

$passed = 0;
$failed = 0;

function check(string $name, bool $condition, string $detail = ''): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  ok   $name\n";
    } else {
        $failed++;
        echo "  FAIL $name" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

function freshDb(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec("CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT, updated_at DATETIME)");
    $pdo->exec("CREATE TABLE agencies (
        id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT,
        fee_percent REAL NOT NULL DEFAULT 0, fee_model TEXT NOT NULL DEFAULT 'percent',
        contacts TEXT DEFAULT '', payment_terms TEXT DEFAULT '', notes TEXT DEFAULT ''
    )");
    $pdo->exec("CREATE TABLE aggregator_connections (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT, engine TEXT, credentials_json TEXT, field_mapping_json TEXT,
        agency_id INTEGER, is_active INTEGER DEFAULT 1
    )");
    $pdo->exec("CREATE TABLE clicks (
        id TEXT PRIMARY KEY, campaign_id INTEGER, ip TEXT,
        cost REAL DEFAULT 0, fee REAL NOT NULL DEFAULT 0, revenue REAL DEFAULT 0,
        parameters_json TEXT, created_at DATETIME
    )");
    $pdo->exec("CREATE TABLE cost_records (
        id INTEGER PRIMARY KEY AUTOINCREMENT, connection_id INTEGER, external_id TEXT,
        source_campaign_id TEXT, ad_id TEXT, adset_id TEXT, amount REAL, fee_amount REAL NOT NULL DEFAULT 0, impressions INTEGER, platform_clicks INTEGER,
        currency TEXT, click_date DATE, raw_json TEXT, zone_id TEXT NOT NULL DEFAULT '', is_matched INTEGER DEFAULT 0
    )");
    $pdo->exec("INSERT INTO settings (key, value) VALUES ('currency', 'USD')");
    return $pdo;
}


function addClick(PDO $pdo, string $id, string $date, array $params): void
{
    $pdo->prepare("INSERT INTO clicks (id, campaign_id, ip, parameters_json, created_at) VALUES (?, 1, '1.1.1.1', ?, ?)")
        ->execute([$id, json_encode($params), $date . ' 12:00:00']);
}

function rec(string $ad, float $amount, string $adset = '201', string $date = '2026-10-12'): array
{
    return [
        'external_id' => "{$ad}_{$adset}_{$date}", 'source_campaign_id' => '100',
        'ad_id' => $ad, 'adset_id' => $adset,
        'amount' => $amount, 'currency' => 'USD', 'date' => $date, 'raw_json' => '{}',
    ];
}

function db(float $feePercent = 0.0): PDO
{
    $pdo = freshDb();
    $pdo->exec("INSERT INTO agencies (name, fee_percent) VALUES ('A', $feePercent)");
    $pdo->exec("INSERT INTO aggregator_connections (name, engine, credentials_json, field_mapping_json, agency_id) VALUES ('fb', 'facebook', '{\"timezone\":\"UTC\"}', '{}', 1)");
    return $pdo;
}

function cost(PDO $pdo, string $like = '%'): float
{
    $s = $pdo->prepare("SELECT COALESCE(SUM(cost), 0) FROM clicks WHERE id LIKE ?");
    $s->execute([$like]);
    return round((float) $s->fetchColumn(), 6);
}

function matched(PDO $pdo, string $ad): int
{
    return (int) $pdo->query("SELECT is_matched FROM cost_records WHERE ad_id = '$ad'")->fetchColumn();
}

function same(string $name, $got, $want): void
{
    check($name, is_float($want) ? abs($got - $want) < 0.0001 : $got === $want, 'got ' . json_encode($got) . ', want ' . json_encode($want));
}

$d = '2026-10-12';
$opts = ['exclude_safe_page' => false];

echo "the scenario from the issue\n";
$pdo = db();
$ads = ['301' => [7.45, 5], '302' => [13.09, 8], '303' => [5.26, 7], '304' => [0.13, 1], '305' => [0.01, 0]];
$records = [];
foreach ($ads as $ad => [$amount, $clicks]) {
    $records[] = rec((string) $ad, $amount);
    for ($i = 0; $i < $clicks; $i++) {
        addClick($pdo, "a{$ad}_$i", $d, ['campaign_id' => '100', 'adset_id' => '201', 'ad_id' => (string) $ad]);
    }
}
$stats = CostImporter::import($pdo, 1, $records, [], $opts);
same('the day keeps its spend', cost($pdo), 25.93);
same('each ad keeps its own', cost($pdo, 'a302%'), 13.09);
same('the ad without clicks is unmatched', [matched($pdo, '305'), $stats['matched'], $stats['unmatched']], [0, 4, 1]);
$stats = CostImporter::import($pdo, 1, $records, [], $opts);
same('re-sync changes nothing', cost($pdo), 25.93);
same('re-sync counts each row once', [$stats['matched'], $stats['unmatched']], [4, 1]);

// What an older version left behind.
$pdo->exec("UPDATE clicks SET cost = 0.01 / 21");
$pdo->exec("UPDATE cost_records SET is_matched = 1");
CostImporter::rematch($pdo, 1, $d, $d);
same('rematch restores damaged history', cost($pdo), 25.93);
same('rematch marks the ad unmatched', matched($pdo, '305'), 0);

$pdo->exec("UPDATE clicks SET cost = 0.01 / 21");
$pdo->exec("UPDATE cost_records SET is_matched = 1");
$records[1]['amount'] = 14.09;
CostImporter::import($pdo, 1, $records, [], $opts);
same('a day with new spend repairs itself on sync', cost($pdo), 26.93);

echo "clicks without an ad id\n";
$pdo = db();
addClick($pdo, 'own', $d, ['campaign_id' => '100', 'adset_id' => '201', 'ad_id' => '301']);
addClick($pdo, 'free1', $d, ['campaign_id' => '100', 'adset_id' => '201', 'ad_id' => '{{ad.id}}']);
addClick($pdo, 'free2', $d, ['campaign_id' => '100', 'adset_id' => '201', 'creative' => 'summer_video']);
$records = [rec('301', 10), rec('302', 4), rec('303', 6)];
CostImporter::import($pdo, 1, $records, [], $opts);
same('own click keeps its spend', cost($pdo, 'own'), 10.0);
same('siblings are summed on ad-less clicks', cost($pdo, 'free%'), 10.0);
$records[1]['amount'] = 5;
$stats = CostImporter::import($pdo, 1, $records, [], $opts);
same('one changed sibling: the unchanged one still counts', cost($pdo, 'free%'), 11.0);
same('rows are counted once', [$stats['matched'], $stats['updated']], [3, 1]);
addClick($pdo, 'late302', $d, ['campaign_id' => '100', 'adset_id' => '201', 'ad_id' => '302']);
$records[1]['amount'] = 7;
CostImporter::import($pdo, 1, $records, [], $opts);
same('an ad that got its click leaves the shared set', [cost($pdo, 'late302'), cost($pdo, 'free%')], [7.0, 6.0]);
CostImporter::rematch($pdo, 1, $d, $d);
same('rematch agrees', [cost($pdo, 'late302'), cost($pdo, 'free%'), cost($pdo, 'own')], [7.0, 6.0, 10.0]);

echo "campaign level\n";
$pdo = db();
addClick($pdo, 'otherset', $d, ['campaign_id' => '100', 'adset_id' => '202']);
addClick($pdo, 'bare', $d, ['campaign_id' => '100']);
CostImporter::import($pdo, 1, [rec('', 8, '202'), rec('', 3, '203'), rec('', 2, '204')], [], $opts);
same('another ad set is not overwritten', cost($pdo, 'otherset'), 8.0);
same('ad set rows are summed on bare clicks', cost($pdo, 'bare'), 5.0);

echo "agency fee\n";
$pdo = db(10);
addClick($pdo, 'free', $d, ['campaign_id' => '100', 'adset_id' => '201']);
CostImporter::import($pdo, 1, [rec('301', 100), rec('302', 50)], [], $opts);
$pdo->exec("UPDATE agencies SET fee_percent = 20");
CostImporter::import($pdo, 1, [rec('301', 100), rec('302', 60)], [], $opts);
same('a new percent does not touch the unchanged sibling', cost($pdo), 182.0);

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
