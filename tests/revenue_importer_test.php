<?php
// tests/revenue_importer_test.php
//
// Revenue Aggregator, revenue side (core/RevenueImporter.php):
//   - a keyless record re-fetched on every sync is ONE row, not one per sync
//     (the old importer re-inserted it each time and Real Revenue kept growing);
//   - a restated record (hold → approved, chargeback) is updated, not skipped;
//   - amounts land in the tracker currency, the original is kept;
//   - clicks.revenue is never touched by the aggregator — postbacks only;
//   - migration 92 repairs what the old importer left behind.
//
// Run: php tests/revenue_importer_test.php

$repoRoot = dirname(__DIR__);
require_once $repoRoot . '/core/RevenueImporter.php';
require_once $repoRoot . '/core/ClickRevenue.php';

$failures = 0;
$assert = static function (string $label, $got, $expected) use (&$failures): void {
    $ok = is_float($expected) ? abs((float) $got - $expected) < 0.0001 : $got === $expected;
    echo ($ok ? '  ok   ' : '  FAIL ') . $label;
    if (!$ok) {
        echo ' — got ' . var_export($got, true) . ', expected ' . var_export($expected, true);
        $failures++;
    }
    echo "\n";
};

/** Tracker in RUB, 1 USD = 90 RUB, 1 USD = 0.9 EUR. Legacy revenue_records schema. */
$makeDb = static function (): PDO {
    CurrencyRates::flush();
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT, updated_at DATETIME)');
    $pdo->prepare('INSERT INTO settings (key, value) VALUES (?, ?)')->execute(['currency', 'RUB']);
    $pdo->prepare('INSERT INTO settings (key, value) VALUES (?, ?)')->execute(['fx_rates_json', json_encode(['USD' => 1, 'RUB' => 90, 'EUR' => 0.9])]);
    $pdo->prepare('INSERT INTO settings (key, value) VALUES (?, ?)')->execute(['fx_rates_updated_at', (string) time()]);
    $pdo->exec('CREATE TABLE clicks (id TEXT PRIMARY KEY, is_conversion INTEGER DEFAULT 0, revenue REAL DEFAULT 0)');
    $pdo->exec('CREATE TABLE conversions (id INTEGER PRIMARY KEY, click_id TEXT, status TEXT, payout REAL)');
    $pdo->exec('CREATE TABLE conversion_types (name TEXT, record_conversion INTEGER, record_revenue INTEGER)');
    $pdo->exec("CREATE TABLE revenue_records (
        id INTEGER PRIMARY KEY AUTOINCREMENT, connection_id INTEGER NOT NULL, external_id TEXT, click_id TEXT,
        player_id TEXT, event_type TEXT DEFAULT 'ftd', amount REAL DEFAULT 0.00, currency TEXT DEFAULT 'USD',
        country TEXT, brand TEXT, sub_id TEXT, event_date DATE, raw_json TEXT, is_matched INTEGER DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("INSERT INTO clicks (id) VALUES ('c1'), ('c2')");
    return $pdo;
};
$sum = static fn(PDO $pdo): float => (float) $pdo->query('SELECT COALESCE(SUM(amount), 0) FROM revenue_records')->fetchColumn();
$count = static fn(PDO $pdo): int => (int) $pdo->query('SELECT COUNT(*) FROM revenue_records')->fetchColumn();

echo "Keyless aggregated rows (e.g. Affilka statistics)\n";
$pdo = $makeDb();
$fetch = [
    ['click_id' => 'c1', 'event_type' => 'ftd', 'event_date' => '2026-12-07', 'amount' => 100, 'currency' => 'USD'],
];
$s1 = RevenueImporter::import($pdo, 1, $fetch);
$s2 = RevenueImporter::import($pdo, 1, $fetch);
$s3 = RevenueImporter::import($pdo, 1, $fetch);
$assert('three syncs of the same row → one record', $count($pdo), 1);
$assert('amount converted USD → RUB (100 × 90)', $sum($pdo), 9000.0);
$assert('first sync inserts', $s1['new'], 1);
$assert('re-sync is unchanged, not new', [$s2['new'], $s3['unchanged']], [0, 1]);
$row = $pdo->query('SELECT * FROM revenue_records')->fetch(PDO::FETCH_ASSOC);
$assert('original amount kept', (float) $row['amount_original'], 100.0);
$assert('original currency kept', $row['currency_original'], 'USD');
$assert('stored currency is the tracker one', $row['currency'], 'RUB');
$assert('matched to its click', (int) $row['is_matched'], 1);

$fetch[0]['amount'] = 150; // the day's total grew
$s4 = RevenueImporter::import($pdo, 1, $fetch);
$assert('a restated total updates the row', [$s4['updated'], $count($pdo), $sum($pdo)], [1, 1, 13500.0]);

$two = [
    ['click_id' => 'c2', 'event_type' => 'deposit', 'event_date' => '2026-12-07', 'amount' => 10, 'currency' => 'EUR'],
    ['click_id' => 'c2', 'event_type' => 'deposit', 'event_date' => '2026-12-07', 'amount' => 20, 'currency' => 'EUR'],
];
RevenueImporter::import($pdo, 1, $two);
RevenueImporter::import($pdo, 1, $two);
$c2 = $pdo->query("SELECT amount, amount_original FROM revenue_records WHERE click_id = 'c2'")->fetchAll(PDO::FETCH_ASSOC);
$assert('same identity twice in one fetch → summed into one row', count($c2), 1);
$assert('summed and converted: 30 EUR = 3000 RUB', (float) $c2[0]['amount'], 3000.0);
$assert('summed original', (float) $c2[0]['amount_original'], 30.0);

echo "Records with the cabinet's id\n";
$pdo = $makeDb();
RevenueImporter::import($pdo, 1, [['external_id' => 'tx-1', 'click_id' => 'c1', 'amount' => 50, 'currency' => 'RUB', 'event_type' => 'hold']]);
$s = RevenueImporter::import($pdo, 1, [['external_id' => 'tx-1', 'click_id' => 'c1', 'amount' => 50, 'currency' => 'RUB', 'event_type' => 'approved']]);
$assert('hold → approved updates the same row', [$count($pdo), $s['updated'], $pdo->query('SELECT event_type FROM revenue_records')->fetchColumn()], [1, 1, 'approved']);
RevenueImporter::import($pdo, 1, [['external_id' => 'tx-1', 'click_id' => 'c1', 'amount' => -50, 'currency' => 'RUB', 'event_type' => 'chargeback']]);
$assert('chargeback restates the amount', $sum($pdo), -50.0);
RevenueImporter::import($pdo, 2, [['external_id' => 'tx-1', 'click_id' => 'c1', 'amount' => 5, 'currency' => 'RUB']]);
$assert('the same id in another connection is another record', $count($pdo), 2);

echo "Unknown currency and unmatched clicks\n";
$pdo = $makeDb();
RevenueImporter::import($pdo, 1, [['external_id' => 'x', 'click_id' => 'nope', 'amount' => 7, 'currency' => 'XYZ']]);
$row = $pdo->query('SELECT amount, currency, is_matched FROM revenue_records')->fetch(PDO::FETCH_ASSOC);
$assert('no rate → amount kept in its own currency', [(float) $row['amount'], $row['currency']], [7.0, 'XYZ']);
$assert('unknown click → unmatched', (int) $row['is_matched'], 0);
$pdo->exec("INSERT INTO clicks (id) VALUES ('nope')");
$assert('rematch attaches it once the click exists', RevenueImporter::rematch($pdo), 1);

echo "clicks.revenue is postbacks only\n";
$pdo = $makeDb();
$pdo->exec("INSERT INTO conversions (click_id, status, payout) VALUES ('c1', 'sale', 40)");
orbitraRecomputeClickTotals($pdo, ['c1']);
RevenueImporter::import($pdo, 1, [['external_id' => 'a', 'click_id' => 'c1', 'amount' => 1, 'currency' => 'USD']]);
$click = $pdo->query("SELECT is_conversion, revenue FROM clicks WHERE id = 'c1'")->fetch(PDO::FETCH_ASSOC);
$assert('aggregator import leaves clicks.revenue at the postback total', [(int) $click['is_conversion'], (float) $click['revenue']], [1, 40.0]);
$pdo->exec("INSERT INTO conversions (click_id, status, payout) VALUES ('c1', 'rejected', 99)");
$pdo->exec("INSERT INTO conversion_types (name, record_conversion, record_revenue) VALUES ('approved', 1, 1)");
$pdo->exec("INSERT INTO conversions (click_id, status, payout) VALUES ('c1', 'approved', 5)");
orbitraRecomputeClickTotals($pdo, ['c1']);
$assert('recompute: built-in + custom revenue statuses, rejected excluded', (float) $pdo->query("SELECT revenue FROM clicks WHERE id = 'c1'")->fetchColumn(), 45.0);

echo "Migration 92 on legacy data\n";
$pdo = $makeDb();
$ins = $pdo->prepare('INSERT INTO revenue_records (connection_id, external_id, click_id, event_type, amount, currency, event_date) VALUES (?,?,?,?,?,?,?)');
for ($i = 0; $i < 4; $i++) { // a keyless row the old cron re-inserted 4 times
    $ins->execute([1, null, 'c1', 'ftd', 100, 'USD', '2026-12-01']);
}
$ins->execute([1, 'tx-9', 'c2', 'ftd', 10, 'EUR', '2026-12-01']);
$ins->execute([1, 'tx-9', 'c2', 'ftd', 10, 'EUR', '2026-12-01']); // same id twice
$ins->execute([1, 'r-1', 'c2', 'ftd', 500, 'RUB', '2026-12-01']);
// The old importer added aggregator amounts into clicks.revenue.
$pdo->exec("UPDATE clicks SET revenue = 400 WHERE id = 'c1'");
$pdo->exec("INSERT INTO conversions (click_id, status, payout) VALUES ('c2', 'sale', 25)");
$pdo->exec("UPDATE clicks SET revenue = 25 + 20 + 500 WHERE id = 'c2'");

$m = RevenueImporter::migrateLegacy($pdo);
$assert('duplicates removed (3 keyless + 1 repeated id)', $m['deleted'], 4);
$assert('rows left', $count($pdo), 3);
$assert('keyless row got its key', $m['keyed'] >= 1, true);
$assert('amounts converted: 100 USD + 10 EUR + 500 RUB', $sum($pdo), 9000.0 + 1000.0 + 500.0);
$assert('clicks.revenue back to postbacks only', [
    (float) $pdo->query("SELECT revenue FROM clicks WHERE id = 'c1'")->fetchColumn(),
    (float) $pdo->query("SELECT revenue FROM clicks WHERE id = 'c2'")->fetchColumn(),
], [0.0, 25.0]);
$dupThrows = false;
try {
    $pdo->exec("INSERT INTO revenue_records (connection_id, external_id, amount) VALUES (1, 'r-1', 1)");
} catch (\PDOException $e) {
    $dupThrows = true;
}
$assert('UNIQUE(connection_id, external_id) enforced', $dupThrows, true);
$again = RevenueImporter::migrateLegacy($pdo);
$assert('migration is idempotent', [$again['deleted'], $again['converted'], $count($pdo)], [0, 0, 3]);
RevenueImporter::import($pdo, 1, [['click_id' => 'c1', 'event_type' => 'ftd', 'event_date' => '2026-12-01', 'amount' => 100, 'currency' => 'USD']]);
$assert('the next sync of the migrated keyless row matches it, no new row', $count($pdo), 3);

echo "Wiring\n";
foreach (['aggregator_cron.php', 'api.php'] as $file) {
    $src = (string) file_get_contents($repoRoot . '/' . $file);
    $assert("$file imports through RevenueImporter", str_contains($src, 'RevenueImporter::import('), true);
    $assert("$file no longer inserts revenue_records itself", str_contains($src, 'INSERT INTO revenue_records'), false);
    $assert("$file no longer adds into clicks.revenue", str_contains($src, 'revenue = revenue +'), false);
}
$pb = (string) file_get_contents($repoRoot . '/postback.php');
$assert('postback.php uses the shared recompute', str_contains($pb, 'orbitraRecomputeClickTotals($pdo, [$clickId])'), true);
$cfg = (string) file_get_contents($repoRoot . '/config.php');
$assert('migration 92 runs the repair', str_contains($cfg, 'RevenueImporter::migrateLegacy($pdo)'), true);

echo $failures === 0 ? "\nPASS: revenue importer\n" : "\nFAIL: {$failures} assertion(s)\n";
exit($failures === 0 ? 0 : 1);
