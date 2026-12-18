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
 *  - one campaign, last N hours: its clicks, their conversions and its rollup
 *    rows go; a fresh rebill of an older click and other campaigns stay;
 *  - hand-picked conversions: only those go, the click totals are recomputed;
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

    // --- one campaign, last 24 hours ------------------------------------
    $hAgo = static fn(int $h): string => gmdate('Y-m-d H:i:s', $now - $h * 3600);
    $seedCampaigns = static function () use ($pdo, $hAgo, $now): void {
        $pdo->exec('DELETE FROM conversions');
        $pdo->exec('DELETE FROM clicks');
        $pdo->exec('DELETE FROM stats_place_country');
        $pdo->exec('DELETE FROM stats_device');
        $pdo->exec("UPDATE settings SET value = '0' WHERE key = 'stats_frozen_through_hour'");
        // Campaign 1: a test click 2h ago with a lead, a real click 3 days ago
        // with a sale and a rebill that came in 1h ago. Campaign 2: a click
        // 2h ago with a lead (must survive).
        foreach ([['t1', 1, 2], ['r1', 1, 72], ['o2', 2, 2]] as [$id, $camp, $age]) {
            $pdo->exec("INSERT INTO clicks (id, campaign_id, ip, created_at) VALUES ('{$id}', {$camp}, '203.0.113.1', '{$hAgo($age)}')");
            $pdo->exec("INSERT INTO stats_place_country (hour_utc, campaign_id, clicks) VALUES (" . intdiv($now - $age * 3600, 3600) . ", {$camp}, 1)");
            $pdo->exec("INSERT INTO stats_device (hour_utc, campaign_id, clicks) VALUES (" . intdiv($now - $age * 3600, 3600) . ", {$camp}, 1)");
        }
        $pdo->exec("INSERT INTO conversions (click_id, tid, status, payout, created_at) VALUES ('t1', 'a', 'lead', 0, '{$hAgo(2)}')");
        $pdo->exec("INSERT INTO conversions (click_id, tid, status, payout, created_at) VALUES ('r1', 'a', 'sale', 10, '{$hAgo(70)}')");
        $pdo->exec("INSERT INTO conversions (click_id, tid, status, payout, created_at) VALUES ('r1', 'b', 'sale', 10, '{$hAgo(1)}')");
        $pdo->exec("INSERT INTO conversions (click_id, tid, status, payout, created_at) VALUES ('o2', 'a', 'lead', 0, '{$hAgo(2)}')");
    };
    $seedCampaigns();
    check($count("SELECT COUNT(*) FROM conversions WHERE campaign_id = 1 AND click_created_at IS NOT NULL") === 3, 'campaign: denorm filled campaign and click time');
    $r = orbitraStatsCleanupCampaign($pdo, 1, 24, $now);
    check($r['clicks'] === 1 && $count("SELECT COUNT(*) FROM clicks WHERE id = 't1'") === 0, 'campaign 24h: the test click removed');
    check($r['conversions'] === 1 && $count("SELECT COUNT(*) FROM conversions WHERE click_id = 't1'") === 0, 'campaign 24h: its lead removed');
    check($count("SELECT COUNT(*) FROM conversions WHERE click_id = 'r1'") === 2, 'campaign 24h: fresh rebill of an older click kept');
    check($count("SELECT COUNT(*) FROM clicks WHERE campaign_id = 2") === 1 && $count("SELECT COUNT(*) FROM conversions WHERE click_id = 'o2'") === 1, 'campaign 24h: other campaign untouched');
    check($count('SELECT COUNT(*) FROM stats_place_country WHERE campaign_id = 1') === 1 && $count('SELECT COUNT(*) FROM stats_place_country WHERE campaign_id = 2') === 1, 'campaign 24h: only its recent rollup rows removed');
    check($watermark() === 0, 'campaign 24h: watermark untouched');

    $seedCampaigns();
    $r = orbitraStatsCleanupCampaign($pdo, 1, 0, $now);
    check($count('SELECT COUNT(*) FROM clicks WHERE campaign_id = 1') === 0 && $count('SELECT COUNT(*) FROM conversions WHERE campaign_id = 1') === 0, 'campaign all-time: clicks and conversions gone');
    check($count('SELECT COUNT(*) FROM stats_device WHERE campaign_id = 1') === 0 && $count('SELECT COUNT(*) FROM stats_device WHERE campaign_id = 2') === 1, 'campaign all-time: its rollups gone, others kept');
    check($count('SELECT COUNT(*) FROM clicks') === 1 && $count('SELECT COUNT(*) FROM conversions') === 1, 'campaign all-time: other campaign untouched');

    // --- hand-picked conversions ----------------------------------------
    $seedCampaigns();
    $pdo->exec("UPDATE clicks SET is_conversion = 1, revenue = 20 WHERE id = 'r1'");
    $rebillId = (int) $pdo->query("SELECT id FROM conversions WHERE click_id = 'r1' AND tid = 'b'")->fetchColumn();
    $r = orbitraDeleteConversions($pdo, [$rebillId, 999999]);
    check($r['conversions'] === 1 && $count("SELECT COUNT(*) FROM conversions WHERE click_id = 'r1'") === 1, 'pick: only the chosen conversion removed');
    check((float) $pdo->query("SELECT revenue FROM clicks WHERE id = 'r1'")->fetchColumn() === 10.0
        && $count("SELECT is_conversion FROM clicks WHERE id = 'r1'") === 1, 'pick: click revenue recomputed from what is left');
    $lastId = (int) $pdo->query("SELECT id FROM conversions WHERE click_id = 'r1'")->fetchColumn();
    orbitraDeleteConversions($pdo, [$lastId]);
    check($count("SELECT is_conversion FROM clicks WHERE id = 'r1'") === 0, 'pick: click no longer a conversion once its last one is gone');
    $refused = false;
    try {
        orbitraDeleteConversions($pdo, []);
    } catch (InvalidArgumentException $e) {
        $refused = true;
    }
    check($refused, 'pick: empty selection refused');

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
