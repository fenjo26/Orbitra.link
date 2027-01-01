<?php
/**
 * Migration 97: the offers/landings lists join clicks on offer_id/landing_id
 * plus the period. Without (offer_id, created_at) / (landing_id, created_at)
 * SQLite built an AUTOMATIC index over all of clicks on every request — on a
 * 5 GB clicks table the dashboard's Offers block never loaded.
 *
 * Pins: the migration leaves the build flag (and builds nothing itself), the
 * spool-worker step builds one index per call and finishes on 'done', the
 * production offers/landings SQL reads clicks once by time (it no longer
 * depends on these indexes), a locked build fails quietly, and a back-off
 * window is respected.
 *
 * Usage: php tests/clicks_report_index_test.php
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
$harness->start();
try {
    $harness->seedTestData();
    $work = $harness->getWorkingDir();
    require_once $work . '/core/ClicksReportIndexes.php';
    require_once $work . '/core/ReportMetrics.php';
    $pdo = $harness->getPdo();

    $setting = static function (string $key) use ($pdo) {
        $s = $pdo->prepare('SELECT value FROM settings WHERE key = ?');
        $s->execute([$key]);
        $v = $s->fetchColumn();
        $s->closeCursor();
        return $v;
    };
    $hasIndex = static function (string $name) use ($pdo): bool {
        $s = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = ?");
        $s->execute([$name]);
        $v = (bool) $s->fetchColumn();
        $s->closeCursor();
        return $v;
    };
    $plan = static function (string $sql) use ($pdo): string {
        $rows = $pdo->query('EXPLAIN QUERY PLAN ' . $sql)->fetchAll(PDO::FETCH_ASSOC);
        return implode("\n", array_map(fn($r) => (string) $r['detail'], $rows));
    };
    $period = "AND cl.created_at >= '2026-12-13 00:00:00' AND cl.created_at < '2026-12-14 00:00:00'";
    $offersSql = orbitraOffersWithStatsSql($period, null, null);
    $landingsSql = orbitraLandingsWithStatsSql($period, null, null);

    // Migration 97 only flags; the web request never builds.
    check($setting('clicks_report_index_state') === 'pending', 'migration 97 left clicks_report_index_state = pending');
    check(!$hasIndex('idx_clicks_offer_created') && !$hasIndex('idx_clicks_landing_created'),
        'no report index is built inside the migration');
    check((bool) preg_match('/AUTOMATIC[^\n]*\(offer_id=/', $plan($offersSql)), 'before the build the offers list falls back to an AUTOMATIC index (the bug)');

    // A build that cannot take the write lock fails quietly (no exception
    // into the spool worker) and builds nothing.
    $dbPath = (string) $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'];
    $locker = new PDO('sqlite:' . $dbPath);
    $locker->exec('BEGIN IMMEDIATE');
    $stepPdo = new PDO('sqlite:' . $dbPath);
    $stepPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $stepPdo->exec('PRAGMA busy_timeout = 50');
    $logs = [];
    $logger = function (string $m) use (&$logs): void { $logs[] = $m; };
    try {
        $failed = orbitraClicksReportIndexStep($stepPdo, null, $logger);
    } catch (\Throwable $e) {
        $failed = 'threw: ' . $e->getMessage();
    }
    $locker->exec('ROLLBACK');
    $locker = null;
    check($failed === null, 'a build that cannot take the write lock returns null (got ' . var_export($failed, true) . ')');
    check(!$hasIndex('idx_clicks_offer_created'), 'nothing was built under the foreign lock');

    // Inside a back-off window the step does not even try.
    $pdo->exec("INSERT OR REPLACE INTO settings (key, value) VALUES ('clicks_report_index_retry_at', '" . (time() + 3600) . "')");
    $logCount = count($logs);
    check(orbitraClicksReportIndexStep($pdo, null, $logger) === null && count($logs) === $logCount && !$hasIndex('idx_clicks_offer_created'),
        'inside the back-off window the step does nothing');
    $pdo->exec("DELETE FROM settings WHERE key = 'clicks_report_index_retry_at'");

    // One build per call, then done.
    check(orbitraClicksReportIndexStep($pdo) === 'idx_clicks_offer_created', 'first tick builds the offer index');
    check($setting('clicks_report_index_state') === 'pending', 'state stays pending while the landing index is missing');
    check(orbitraClicksReportIndexStep($pdo) === 'idx_clicks_landing_created', 'second tick builds the landing index');
    check($setting('clicks_report_index_state') === 'done', 'state is done once both exist');
    check(orbitraClicksReportIndexStep($pdo) === null, 'a done state is a no-op');

    $offersPlan = $plan($offersSql);
    $landingsPlan = $plan($landingsSql);
    // The lists read the period's clicks once, in order of time, and join the
    // entities to the totals. Searching (or walking) a per-entity index visits
    // the table in random order: 36 s against 6 s on 2M clicks.
    foreach (['offers' => $offersPlan, 'landings' => $landingsPlan] as $list => $listPlan) {
        check(preg_match('/(SCAN cl\b(?! USING INDEX)|SEARCH cl USING INDEX idx_clicks_created_at)/', $listPlan) === 1
            && !preg_match('/AUTOMATIC[^\n]*\((offer|landing)_id=.*\n.*\bcl\b/', $listPlan),
            "the production $list SQL reads clicks by time, not per entity\n$listPlan");
    }
} catch (\Throwable $e) {
    check(false, 'unexpected exception: ' . $e->getMessage());
} finally {
    $harness->stop();
}

echo $failures === 0 ? "Clicks report index tests passed\n" : "$failures check(s) FAILED\n";
exit($failures === 0 ? 0 : 1);
