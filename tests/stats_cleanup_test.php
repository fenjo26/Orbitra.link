<?php
/**
 * Settings → Statistics cleanup (core/stats_cleanup.php).
 *
 *  - "older than N days" removes raw clicks AND the frozen hourly rollups of
 *    the same hours, keeps everything newer, and lifts the watermark so the
 *    freeze never re-folds the emptied hours;
 *  - conversions scope deletes by conversion time and the delete trigger
 *    takes them back out of frozen rollups;
 *  - "all" empties clicks, conversions and rollups, and the current hour stays
 *    raw-read (new clicks after the clear are visible immediately);
 *  - a pending conversions rebuild blocks click deletion.
 *
 * Usage: php tests/stats_cleanup_test.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/lib/http.php';
require_once __DIR__ . '/../core/stats_cleanup.php';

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
    $pdo = $harness->getPdo();
    $now = time();
    $ts = static fn(int $daysAgo): string => gmdate('Y-m-d H:i:s', $now - $daysAgo * 86400);
    $hour = static fn(int $daysAgo): int => intdiv($now - $daysAgo * 86400, 3600);
    $count = static fn(string $sql): int => (int) $pdo->query($sql)->fetchColumn();
    $watermark = static fn(): int => (int) $pdo->query("SELECT value FROM settings WHERE key = 'stats_frozen_through_hour'")->fetchColumn();

    $seed = static function () use ($pdo, $ts, $hour): void {
        $pdo->exec('DELETE FROM conversions');
        $pdo->exec('DELETE FROM clicks');
        $pdo->exec('DELETE FROM stats_place_country');
        $pdo->exec('DELETE FROM stats_device');
        $pdo->exec("UPDATE settings SET value = '0' WHERE key = 'stats_frozen_through_hour'");
        foreach ([100, 45, 10] as $age) {
            $pdo->exec("INSERT INTO clicks (id, campaign_id, ip, created_at) VALUES ('c{$age}', 1, '203.0.113.1', '{$ts($age)}')");
            $pdo->exec("INSERT INTO conversions (click_id, status, payout, campaign_id, created_at) VALUES ('c{$age}', 'sale', 5, 1, '{$ts($age)}')");
            $pdo->exec("INSERT INTO stats_place_country (hour_utc, campaign_id, clicks) VALUES ({$hour($age)}, 1, 7)");
            $pdo->exec("INSERT INTO stats_device (hour_utc, campaign_id, clicks) VALUES ({$hour($age)}, 1, 7)");
        }
    };

    // --- clicks older than 30 days --------------------------------------
    $seed();
    $r = orbitraStatsCleanup($pdo, 'clicks', 30, $now);
    check($r['clicks'] === 2 && $count('SELECT COUNT(*) FROM clicks') === 1, 'clicks: two old clicks removed, recent one kept');
    check($count('SELECT COUNT(*) FROM conversions') === 3, 'clicks: conversions untouched');
    check($count('SELECT COUNT(*) FROM stats_place_country') === 1 && $count('SELECT COUNT(*) FROM stats_device') === 1, 'clicks: rollups of the old hours removed, recent kept');
    check($watermark() === $hour(30) - 1, 'clicks: watermark lifted to just below the cutoff');

    // --- conversions older than 30 days ---------------------------------
    $seed();
    $r = orbitraStatsCleanup($pdo, 'conversions', 30, $now);
    check($r['conversions'] === 2 && $count('SELECT COUNT(*) FROM conversions') === 1, 'conversions: two old removed, recent kept');
    check($count('SELECT COUNT(*) FROM clicks') === 3 && $watermark() === 0, 'conversions: clicks and watermark untouched');

    // --- everything -----------------------------------------------------
    $seed();
    $r = orbitraStatsCleanup($pdo, 'all', 0, $now);
    check($count('SELECT COUNT(*) FROM clicks') === 0 && $count('SELECT COUNT(*) FROM conversions') === 0, 'all: clicks and conversions empty');
    check($count('SELECT COUNT(*) FROM stats_place_country') === 0 && $count('SELECT COUNT(*) FROM stats_device') === 0, 'all: rollups empty');
    check($watermark() === intdiv($now, 3600) - 1, 'all: current hour stays raw-read');

    // --- rebuild guard --------------------------------------------------
    $seed();
    $pdo->exec("INSERT OR REPLACE INTO settings (key, value) VALUES ('conversions_rebuild_state', 'pending')");
    $blocked = false;
    try {
        orbitraStatsCleanup($pdo, 'clicks', 30, $now);
    } catch (RuntimeException $e) {
        $blocked = $e->getMessage() === 'conversions_rebuild_pending';
    }
    check($blocked && $count('SELECT COUNT(*) FROM clicks') === 3, 'pending rebuild blocks click deletion');
    $pdo->exec("UPDATE settings SET value = 'done' WHERE key = 'conversions_rebuild_state'");
} finally {
    $harness->stop();
}

echo $failures === 0 ? "\nAll checks passed.\n" : "\n{$failures} check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
