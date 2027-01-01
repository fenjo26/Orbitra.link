<?php
/**
 * Click spool: core/click_logger.php → var/spool/clicks.log → cli/click_spool_cron.php.
 *
 *  - spooled rows land in the database, the spool and batch files are gone;
 *  - a row that keeps failing goes back with an attempt counter and is
 *    parked in clicks.dead.log after SPOOL_MAX_ATTEMPTS;
 *  - a writer that opened the spool just before the cron renamed it away
 *    reopens the live file instead of writing into the taken batch;
 *  - orbitraPersistClick() does not retry in-request (one busy wait, then spool).
 *
 * Usage: php tests/click_spool_test.php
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
    $pdo = $harness->getPdo();
    $work = $harness->getWorkingDir();
    @mkdir($work . '/cli', 0777, true);
    copy(__DIR__ . '/../cli/click_spool_cron.php', $work . '/cli/click_spool_cron.php');
    require_once $work . '/core/click_logger.php';

    $spool = $work . '/var/spool/clicks.log';
    $dead = $work . '/var/spool/clicks.dead.log';
    $runCron = static function () use ($work): void {
        // --checkpoint-budget=0: the spool flush is what is under test; the
        // WAL loop's default 55 s tick budget (mon201) would make every
        // call here block for most of a minute for nothing.
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($work . '/cli/click_spool_cron.php') . ' --quiet --checkpoint-budget=0 2>/dev/null');
    };
    $row = static fn(string $id, array $extra = []) => $extra + [
        'id' => $id, 'campaign_id' => 1, 'ip' => '203.0.113.7', 'created_at' => gmdate('Y-m-d H:i:s'),
    ];
    $clickExists = static function (string $id) use ($pdo): bool {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM clicks WHERE id = ?');
        $stmt->execute([$id]);
        return (int) $stmt->fetchColumn() === 1;
    };

    // --- 1. happy path ---------------------------------------------------------
    check(orbitraSpoolClick($row('spool-a')) && orbitraSpoolClick($row('spool-b')), 'rows spooled');
    file_put_contents($spool, "not json\n", FILE_APPEND);
    $runCron();
    check($clickExists('spool-a') && $clickExists('spool-b'), 'spooled rows landed in clicks');
    check(!is_file($spool) || filesize($spool) === 0, 'live spool emptied');
    check((glob($work . '/var/spool/clicks.processing.*') ?: []) === [], 'no batch file left behind');
    check(is_file($dead) && strpos((string) file_get_contents($dead), 'not json') !== false, 'unparsable line parked in clicks.dead.log');

    // --- 2. a failing row is retried, then parked ------------------------------
    @unlink($dead);
    orbitraSpoolClick($row('spool-bad', ['no_such_column' => 'x']));
    $runCron();
    $back = json_decode(trim((string) @file_get_contents($spool)), true);
    check(is_array($back) && ($back['_spool_attempts'] ?? 0) === 1, 'failing row back in the spool with attempts = 1');
    $back['_spool_attempts'] = 29;
    file_put_contents($spool, json_encode($back) . "\n");
    $runCron();
    check((!is_file($spool) || filesize($spool) === 0) && strpos((string) @file_get_contents($dead), 'spool-bad') !== false,
        'after the last attempt the row is parked, not replayed forever');

    // --- 3. writer vs. rename race -----------------------------------------------
    // A helper holds the spool lock, renames the file away (what the cron does)
    // and releases. The writer, blocked on flock meanwhile, must notice that its
    // handle is no longer the live spool and write to the new file.
    @unlink($spool);
    touch($spool);
    $taken = $work . '/var/spool/clicks.taken.log';
    $helper = sprintf(
        '$f=fopen(%s,"ab"); flock($f,LOCK_EX); echo "locked\n"; fflush(STDOUT); usleep(700000); rename(%s,%s); flock($f,LOCK_UN);',
        var_export($spool, true), var_export($spool, true), var_export($taken, true)
    );
    $proc = proc_open([PHP_BINARY, '-r', $helper], [1 => ['pipe', 'w']], $pipes);
    fgets($pipes[1]); // wait until the helper holds the lock
    $ok = orbitraSpoolClick($row('spool-race'));
    proc_close($proc);
    check($ok, 'writer succeeded after the rename');
    check(strpos((string) @file_get_contents($spool), 'spool-race') !== false, 'row went to the live spool');
    check(strpos((string) @file_get_contents($taken), 'spool-race') === false, 'row did not go into the taken batch');

    // --- 4. no in-request retry -------------------------------------------------
    $src = (string) file_get_contents(__DIR__ . '/../core/click_logger.php');
    $fn = substr($src, strpos($src, 'function orbitraPersistClick'));
    $fn = substr($fn, 0, strpos($fn, "\n}\n"));
    check(strpos($fn, 'usleep') === false && strpos($fn, 'while') === false, 'orbitraPersistClick has no retry loop');

    // --- 5. broken bytes do not lose the click ------------------------------------
    @unlink($spool);
    @unlink($dead);
    check(orbitraSpoolClick($row('spool-bytes', ['user_agent' => "Mozilla \xE9\xFF end"])), 'a row with invalid UTF-8 is spooled');
    $runCron();
    $ua = (string) $pdo->query("SELECT user_agent FROM clicks WHERE id = 'spool-bytes'")->fetchColumn();
    check(str_starts_with($ua, 'Mozilla ') && str_ends_with($ua, ' end'), 'it lands with only the broken bytes replaced');

    // --- 6. the click keeps the time of the visit ------------------------------------
    orbitraSpoolClick(['id' => 'spool-time', 'campaign_id' => 1, 'ip' => '203.0.113.7']);
    $visitedAt = json_decode((string) file_get_contents($spool), true)['created_at'] ?? '';
    check(preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $visitedAt) === 1, 'the spooled row carries the visit time');
    sleep(2);
    $runCron();
    check($pdo->query("SELECT created_at FROM clicks WHERE id = 'spool-time'")->fetchColumn() === $visitedAt,
        'created_at is the visit, not the replay');

    // --- 7. an unavailable database does not spend attempts -----------------------------
    for ($i = 0; $i < 5; $i++) {
        orbitraSpoolClick($row("spool-busy-$i"));
    }
    $batchesNow = static fn(): array => glob($work . '/var/spool/clicks.processing.*.log') ?: [];
    file_put_contents($work . '/var/cache/vacuum.running', (string) getmypid());
    $runCron();
    check(!$clickExists('spool-busy-0') && count($batchesNow()) === 1, 'during a VACUUM the batch waits untouched');
    $stats = orbitraClickSpoolStats($work . '/var/spool');
    check($stats === ['queued' => 5, 'dead' => 0, 'estimated' => false], 'System status counts the waiting batch');
    unlink($work . '/var/cache/vacuum.running');

    // --- 8. a replay cut short continues from where it stopped ---------------------------
    putenv('ORBITRA_SPOOL_TIME_BUDGET=0');
    $runCron();
    putenv('ORBITRA_SPOOL_TIME_BUDGET');
    check(count($batchesNow()) === 1 && !$clickExists('spool-busy-0'), 'out of time: nothing lost, the batch stays');
    $firstLine = strlen((string) fgets(fopen($batchesNow()[0], 'rb')));
    file_put_contents($batchesNow()[0] . '.pos', (string) $firstLine);
    check(orbitraClickSpoolStats($work . '/var/spool')['queued'] === 4, 'rows before the saved position are not counted');
    $runCron();
    check(!$clickExists('spool-busy-0') && $clickExists('spool-busy-1') && $clickExists('spool-busy-4'),
        'the next tick starts at the saved position');
    check((glob($work . '/var/spool/clicks.processing.*') ?: []) === [], 'batch and position file removed when done');

    // --- 9. the WAL guard: folds and goes on, stops only when it cannot fold -------------
    $many = '';
    for ($i = 0; $i < 11000; $i++) {
        $many .= json_encode($row("spool-wal-$i", ['user_agent' => str_repeat('u', 200)])) . "\n";
    }
    file_put_contents($spool, $many);
    $countWal = static fn(): int => (int) $pdo->query("SELECT COUNT(*) FROM clicks WHERE id LIKE 'spool-wal-%'")->fetchColumn();
    // A reader holding an old snapshot keeps the log from folding.
    $reader = new PDO('sqlite:' . $pdo->query("SELECT file FROM pragma_database_list WHERE name = 'main'")->fetchColumn());
    $reader->beginTransaction();
    $reader->query('SELECT COUNT(*) FROM clicks')->fetchColumn();
    putenv('ORBITRA_SPOOL_WAL_LIMIT=100000');
    $runCron();
    $partial = $countWal();
    check($partial < 11000, "an unfoldable WAL pauses the replay ($partial of 11000 written)");
    $runCron();
    check($countWal() === $partial, 'the next tick adds nothing while it still cannot fold');
    $reader->rollBack();
    $reader = null;
    $runCron();
    putenv('ORBITRA_SPOOL_WAL_LIMIT');
    check($countWal() === 11000, 'once it folds, one tick finishes the rest, though the file is still over the limit');

    // Many small batches count together.
    $reader = new PDO('sqlite:' . $pdo->query("SELECT file FROM pragma_database_list WHERE name = 'main'")->fetchColumn());
    $pdo->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchAll();
    $reader->beginTransaction();
    $reader->query('SELECT COUNT(*) FROM clicks')->fetchColumn();
    foreach ([1, 2, 3] as $b) {
        $many = '';
        for ($i = 0; $i < 3000; $i++) {
            $many .= json_encode($row("spool-small-$b-$i")) . "\n";
        }
        file_put_contents($work . "/var/spool/clicks.processing.2026010100000$b.1.log", $many);
    }
    $countSmall = static fn(): int => (int) $pdo->query("SELECT COUNT(*) FROM clicks WHERE id LIKE 'spool-small-%'")->fetchColumn();
    putenv('ORBITRA_SPOOL_WAL_LIMIT=100000');
    $runCron();
    $partial = $countSmall();
    check($partial > 0 && $partial < 9000, "three 3000-row batches do not slip under the check ($partial of 9000 written)");
    $reader->rollBack();
    $reader = null;
    // A divert does not keep clicks out of a database whose WAL folds.
    touch($work . '/var/cache/wal_divert');
    $runCron();
    putenv('ORBITRA_SPOOL_WAL_LIMIT');
    @unlink($work . '/var/cache/wal_divert');
    check($countSmall() === 9000, 'during a divert the replay goes on while the WAL folds');

    // --- 10. parked clicks can be given another try ------------------------------------
    file_put_contents($dead, json_encode($row('spool-parked', ['_spool_attempts' => 30])) . "\n");
    check(orbitraClickSpoolStats($work . '/var/spool')['dead'] === 1, 'parked clicks are counted');
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($work . '/cli/click_spool_cron.php') . ' --retry-dead', $out, $code);
    $runCron();
    check($code === 0 && !is_file($dead) && $clickExists('spool-parked'), '--retry-dead puts them back and the next tick writes them');

    // --- 11. a huge spool is estimated, not loaded ----------------------------------------
    $line = json_encode($row('spool-huge', ['user_agent' => str_repeat('u', 700)])) . "\n";
    $fp = fopen($spool, 'wb');
    for ($i = 0; $i < 300; $i++) {
        fwrite($fp, str_repeat($line, 1000));
    }
    fclose($fp);
    $before = memory_get_peak_usage();
    $t0 = microtime(true);
    $stats = orbitraClickSpoolStats($work . '/var/spool');
    check($stats['estimated'] && abs($stats['queued'] - 300000) < 3000, "300k queued clicks estimated as {$stats['queued']}");
    check(memory_get_peak_usage() - $before < 4194304 && microtime(true) - $t0 < 0.5, 'in little memory and time');
    unlink($spool);
} catch (\Throwable $e) {
    check(false, 'unexpected exception: ' . $e->getMessage());
} finally {
    $harness->stop();
}

echo $failures === 0 ? "Click spool tests passed\n" : "$failures check(s) FAILED\n";
exit($failures === 0 ? 0 : 1);
