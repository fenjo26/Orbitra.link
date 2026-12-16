<?php
/**
 * cli/db_maintenance.php — the operator script for a grown database.
 *
 * Runs the real script (ORBITRA_DBM_TEST=1: no root, no crontab, no
 * systemctl) against a throwaway database with lots of deleted rows and
 * pins: status runs and recommends compact; fix --retention writes the
 * setting and refuses out-of-range values; backup is a full, readable copy;
 * compact shrinks the file, keeps every row, switches the database to
 * incremental auto-vacuum + WAL, keeps the original next to it and leaves no
 * old -wal/-shm beside the new file.
 *
 * Usage: php tests/db_maintenance_test.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$failures = 0;
function check($condition, string $label): void
{
    global $failures;
    echo ($condition ? 'PASS: ' : 'FAIL: ') . $label . "\n";
    if (!$condition) {
        $failures++;
    }
}

// Which processes block compact. The real case: the script was started as
// `sudo php .../db_maintenance.php compact`; that sudo and the shell running
// ps carry the Orbitra path too and must never count (waiting for its own
// parent is what hung compact for 3 minutes).
define('ORBITRA_DBM_LIB', true);
$argv = ['db_maintenance.php', 'status'];
require __DIR__ . '/../cli/db_maintenance.php';
$psFixture = <<<PS
      1       0 /sbin/init
    900       1 /usr/sbin/cron -f
   1000     900 /bin/sh -c sudo php /var/www/orbitra/cli/db_maintenance.php compact
   1001    1000 sudo php /var/www/orbitra/cli/db_maintenance.php compact
   1002    1001 php /var/www/orbitra/cli/db_maintenance.php compact
   1003    1002 sh -c ps -eo pid=,ppid=,args= 2>/dev/null; pgrep -f '/var/www/orbitra/.*\.php'
   2000     900 /bin/sh -c flock -n /tmp/x /usr/bin/php /var/www/orbitra/cli/click_spool_cron.php
   2001    2000 flock -n /tmp/x /usr/bin/php /var/www/orbitra/cli/click_spool_cron.php
   2002    2001 /usr/bin/php8.3 /var/www/orbitra/cli/click_spool_cron.php
   3000       1 php-fpm: pool www
   4000       1 php /var/www/other-site/artisan queue:work
   5000       1 vim /var/www/orbitra/config.php
PS;
$busy = dbmBusyProcesses('/var/www/orbitra', '/nonexistent/orbitra_db.sqlite', $psFixture, 1002, '/nonexistent-proc');
check(array_keys($busy) === [2002], 'only the running cron job blocks compact, never the script, its sudo or its shell (got ' . implode(',', array_keys($busy)) . ')');
$busy = dbmBusyProcesses('/var/www/orbitra', '/nonexistent/orbitra_db.sqlite', str_replace('   2002    2001 /usr/bin/php8.3 /var/www/orbitra/cli/click_spool_cron.php', '', $psFixture), 1002, '/nonexistent-proc');
check($busy === [], 'with the cron job finished nothing blocks compact');

// A process holding the database file open counts even when it is not an
// Orbitra script (an Apache child with mod_php).
$procDir = sys_get_temp_dir() . '/orbitra_dbm_proc_' . getmypid();
$fakeDb = $procDir . '/orbitra_db.sqlite';
@mkdir($procDir . '/7000/fd', 0777, true);
@mkdir($procDir . '/1002/fd', 0777, true);
touch($fakeDb);
@symlink(realpath($fakeDb), $procDir . '/7000/fd/5');
@symlink(realpath($fakeDb), $procDir . '/1002/fd/5');
$busy = dbmBusyProcesses('/var/www/orbitra', $fakeDb, $psFixture . "\n   7000       1 /usr/sbin/apache2 -k start", 1002, $procDir);
check(isset($busy[7000]) && !isset($busy[1002]), 'a web server process with the database open blocks compact; the script itself does not');
exec('rm -rf ' . escapeshellarg($procDir));

$work = sys_get_temp_dir() . '/orbitra_dbm_' . getmypid();
@mkdir($work . '/cli', 0777, true);
copy(__DIR__ . '/../cli/db_maintenance.php', $work . '/cli/db_maintenance.php');
$db = $work . '/orbitra_db.sqlite';

$run = static function (string $args) use ($work): array {
    $out = [];
    exec('ORBITRA_DBM_TEST=1 ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($work . '/cli/db_maintenance.php') . ' ' . $args . ' 2>&1', $out, $rc);
    return [$rc, implode("\n", $out)];
};

try {
    $pdo = new PDO('sqlite:' . $db);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT, updated_at TEXT)');
    $pdo->exec('CREATE TABLE clicks (id TEXT PRIMARY KEY, created_at TEXT, payload BLOB)');
    $pdo->exec("INSERT INTO settings (key, value) VALUES ('stats_raw_retention_days', '60'), ('stats_converted_retention_days', '365')");
    $pdo->exec("WITH RECURSIVE c(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM c WHERE i < 30000)
                INSERT INTO clicks SELECT 'c' || i, datetime('now', '-' || (i % 90) || ' days'), randomblob(1000) FROM c");
    $pdo->exec("DELETE FROM clicks WHERE CAST(substr(id, 2) AS INTEGER) % 3 != 0");
    $pdo->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchAll();
    $keptRows = (int) $pdo->query('SELECT COUNT(*) FROM clicks')->fetchColumn();
    $pdo = null;
    clearstatcache();
    $sizeBefore = filesize($db);

    [$rc, $out] = $run('status');
    check($rc === 0, 'status runs');
    check(str_contains($out, 'db_maintenance.php compact'), 'status recommends compact for a file full of empty space');
    check(str_contains($out, 'fix --retention=40'), 'status recommends a shorter raw retention above 45 days');

    [$rc, $out] = $run('fix --retention=20');
    check($rc !== 0, 'retention below 31 days is refused');
    [$rc, $out] = $run('fix --retention=40');
    $p = new PDO('sqlite:' . $db);
    check($rc === 0 && $p->query("SELECT value FROM settings WHERE key = 'stats_raw_retention_days'")->fetchColumn() === '40',
        'fix --retention=40 stores 40 days');
    $p = null;

    [$rc, $out] = $run('backup --dir=' . escapeshellarg($work . '/bk'));
    $backups = glob($work . '/bk/orbitra_backup_*.sqlite');
    check($rc === 0 && count($backups) === 1, 'backup writes one file');
    if ($backups) {
        $b = new PDO('sqlite:' . $backups[0]);
        check((int) $b->query('SELECT COUNT(*) FROM clicks')->fetchColumn() === $keptRows, 'the backup holds every row');
        check(filesize($backups[0]) < $sizeBefore / 2, 'the backup leaves the empty space out');
        $b = null;
    }

    [$rc, $out] = $run('compact --yes');
    clearstatcache();
    check($rc === 0, $rc === 0 ? "compact succeeds" : "compact succeeds\n$out");
    check(filesize($db) < $sizeBefore / 2, 'compact shrinks the file (' . $sizeBefore . ' -> ' . filesize($db) . ')');
    $n = new PDO('sqlite:' . $db);
    check((int) $n->query('SELECT COUNT(*) FROM clicks')->fetchColumn() === $keptRows, 'every row survives compact');
    check((int) $n->query('PRAGMA auto_vacuum')->fetchColumn() === 2, 'the compacted database shrinks by itself from now on (auto_vacuum = INCREMENTAL)');
    check(strtolower((string) $n->query('PRAGMA journal_mode')->fetchColumn()) === 'wal', 'the compacted database is in WAL mode');
    check($n->query("SELECT value FROM settings WHERE key = 'stats_raw_retention_days'")->fetchColumn() === '40', 'settings survive compact');
    $n = null;
    $olds = glob($db . '.before-compact-*');
    check(count(array_filter($olds, fn($f) => !preg_match('/-(wal|shm)$/', $f))) === 1, 'the original is kept next to it');
    check(!file_exists($db . '.compact-tmp'), 'no temp copy is left behind');

    [$rc, $out] = $run('compact --yes');
    check($rc === 0 && str_contains($out, 'nothing to do'), 'a second compact has nothing to do');
} catch (\Throwable $e) {
    check(false, 'unexpected exception: ' . $e->getMessage());
} finally {
    foreach (array_merge(glob($work . '/bk/*') ?: [], glob($work . '/cli/*') ?: [], glob($work . '/*') ?: []) as $f) {
        if (is_file($f)) {
            @unlink($f);
        }
    }
    @rmdir($work . '/bk');
    @rmdir($work . '/cli');
    @rmdir($work);
}

echo $failures === 0 ? "DB maintenance tests passed\n" : "$failures check(s) FAILED\n";
exit($failures === 0 ? 0 : 1);
