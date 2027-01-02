<?php
// cli/db_maintenance.php
//
// One script for an operator whose database has grown: shows what is going
// on and does the fixes, so nobody has to paste sqlite3 one-liners.
//
//   sudo php /var/www/orbitra/cli/db_maintenance.php                 status + what to do next
//   sudo php /var/www/orbitra/cli/db_maintenance.php fix             add missing crons
//   sudo php /var/www/orbitra/cli/db_maintenance.php fix --retention=40
//                                                                    + keep raw clicks 40 days
//   sudo php /var/www/orbitra/cli/db_maintenance.php fix --fast-reports=off
//                                                                    recent-hours rollup: auto (default), on, off
//   sudo php /var/www/orbitra/cli/db_maintenance.php backup          compact copy of the database
//   sudo php /var/www/orbitra/cli/db_maintenance.php compact         shrink the file (tracker off for minutes)
//
// Deliberately does NOT include config.php: that runs migrations and creates
// files, and as root every file it touched would end up owned by root, which
// breaks PHP-FPM (www-data). Only the database is opened, and anything this
// script creates is chowned to the database file's owner.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const DBM_CRON_USER = 'www-data';

$root = dirname(__DIR__);
$dbFile = $root . '/orbitra_db.sqlite';
$args = array_slice($argv, 1);
$command = 'status';
$opts = [];
foreach ($args as $a) {
    if (str_starts_with($a, '--')) {
        [$k, $v] = array_pad(explode('=', substr($a, 2), 2), 2, true);
        $opts[$k] = $v;
    } else {
        $command = $a;
    }
}

function dbmOut(string $s = ''): void { echo $s . PHP_EOL; }
function dbmOk(string $s): void { echo "  [ok]   $s" . PHP_EOL; }
function dbmWarn(string $s): void { echo "  [!!]   $s" . PHP_EOL; }
function dbmInfo(string $s): void { echo "         $s" . PHP_EOL; }
function dbmFail(string $s): void { fwrite(STDERR, "ERROR: $s" . PHP_EOL); exit(1); }
function dbmGb(float $bytes): string
{
    return $bytes >= 1073741824 ? number_format($bytes / 1073741824, 1) . ' GB' : number_format($bytes / 1048576) . ' MB';
}
// Tests only: no root, no crontab, no systemctl.
function dbmTestMode(): bool { return getenv('ORBITRA_DBM_TEST') === '1'; }
function dbmIsRoot(): bool { return function_exists('posix_geteuid') ? posix_geteuid() === 0 : trim((string) shell_exec('id -u')) === '0'; }
function dbmSh(string $cmd): string { return (string) shell_exec($cmd . ' 2>/dev/null'); }

/** Files root creates must belong to whoever owns the database (www-data). */
function dbmChownLike(string $path, string $like): void
{
    if (!dbmIsRoot() || !file_exists($path) || !file_exists($like)) {
        return;
    }
    @chown($path, fileowner($like));
    @chgrp($path, filegroup($like));
}

function dbmPdo(string $dbFile): PDO
{
    if (!is_file($dbFile)) {
        dbmFail("database not found: $dbFile");
    }
    // Opening a WAL database can create -wal/-shm; as root those would be
    // root-owned and PHP-FPM could no longer write. Hand them back on exit.
    static $registered = [];
    if (!isset($registered[$dbFile])) {
        $registered[$dbFile] = true;
        register_shutdown_function(static function () use ($dbFile): void {
            foreach (['-wal', '-shm'] as $sfx) {
                dbmChownLike($dbFile . $sfx, $dbFile);
            }
        });
    }
    $pdo = new PDO('sqlite:' . $dbFile);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA busy_timeout = 30000');
    return $pdo;
}

function dbmSetting(PDO $pdo, string $key): ?string
{
    try {
        $s = $pdo->prepare('SELECT value FROM settings WHERE key = ?');
        $s->execute([$key]);
        $v = $s->fetchColumn();
        return $v === false ? null : (string) $v;
    } catch (\Throwable $e) {
        return null;
    }
}

/** Bytes of real data: what a compacted copy will weigh. */
function dbmLiveBytes(PDO $pdo): int
{
    $page = (int) $pdo->query('PRAGMA page_size')->fetchColumn();
    $count = (int) $pdo->query('PRAGMA page_count')->fetchColumn();
    $free = (int) $pdo->query('PRAGMA freelist_count')->fetchColumn();
    return max(0, ($count - $free) * $page);
}

function dbmCrontab(): string
{
    return dbmIsRoot() ? dbmSh('crontab -u ' . DBM_CRON_USER . ' -l') : dbmSh('crontab -l');
}

function dbmRequiredCrons(string $root): array
{
    return [
        'click_spool_cron.php' => "* * * * * php $root/cli/click_spool_cron.php >> $root/var/logs/click_spool.log 2>&1 # orbitra-click-spool",
        'cleanup_cron.php'     => "41 3 * * * php $root/cli/cleanup_cron.php >> $root/var/logs/cleanup.log 2>&1 # orbitra-cleanup",
    ];
}

/** Script => present as a live (uncommented) line. */
function dbmCronState(string $root): array
{
    $tab = dbmCrontab();
    $state = [];
    foreach (array_keys(dbmRequiredCrons($root)) as $script) {
        $state[$script] = (bool) preg_match('/^[ \t]*[^#\s][^\n]*' . preg_quote($script, '/') . '/m', $tab);
    }
    return $state;
}

// --- status ---------------------------------------------------------------------
function dbmStatus(string $root, string $dbFile): void
{
    $pdo = dbmPdo($dbFile);
    $size = (int) filesize($dbFile);
    $live = dbmLiveBytes($pdo);
    $free = (float) disk_free_space(dirname($dbFile));
    $autoVacuum = (int) $pdo->query('PRAGMA auto_vacuum')->fetchColumn();
    $todo = [];

    dbmOut('Orbitra database: ' . $dbFile);
    dbmOut();
    dbmOut('Size');
    dbmInfo('file on disk:   ' . dbmGb($size));
    dbmInfo('real data:      ' . dbmGb($live) . '   (the rest is empty space left by deleted rows)');
    dbmInfo('free on disk:   ' . dbmGb($free));
    try {
        $oldest = $pdo->query('SELECT MIN(created_at) FROM clicks')->fetchColumn();
        if ($oldest) {
            dbmInfo('oldest click:   ' . $oldest . ' UTC (' . (int) ((time() - strtotime($oldest . ' UTC')) / 86400) . ' days ago)');
        }
    } catch (\Throwable $e) {
    }

    dbmOut();
    dbmOut('Crons (user ' . DBM_CRON_USER . ')');
    if (!dbmIsRoot()) {
        dbmInfo('run with sudo to read the ' . DBM_CRON_USER . ' crontab');
    }
    $missingCron = false;
    foreach (dbmCronState($root) as $script => $present) {
        if ($present) {
            dbmOk($script);
        } else {
            dbmWarn("$script is NOT scheduled");
            $missingCron = true;
        }
    }
    if ($missingCron) {
        $todo[] = 'sudo php ' . $root . '/cli/db_maintenance.php fix      (adds the missing crons)';
    }

    dbmOut();
    dbmOut('Old statistics');
    $wm = (int) (dbmSetting($pdo, 'stats_frozen_through_hour') ?? 0);
    $raw = (int) (dbmSetting($pdo, 'stats_raw_retention_days') ?? dbmSetting($pdo, 'stats_retention_days') ?? 0);
    if ($wm <= 0) {
        dbmWarn('old hours are not being folded into totals yet, so cleanup deletes nothing');
        dbmInfo('this is done by click_spool_cron.php; it starts on its own once that cron runs');
    } else {
        $lagHours = (int) floor(time() / 3600) - $wm;
        if ($lagHours > 48) {
            dbmWarn("folding into totals is $lagHours hours behind; it catches up a little every minute");
        } else {
            dbmOk('old hours are folded into totals (up to ' . gmdate('Y-m-d H:00', $wm * 3600) . ' UTC)');
        }
    }
    dbmInfo('raw clicks kept: ' . ($raw > 0 ? "$raw days" : 'default'));
    if ($raw > 45) {
        $todo[] = 'sudo php ' . $root . '/cli/db_maintenance.php fix --retention=40      (keep raw clicks 40 days; reports for older dates stay)';
    }

    dbmOut();
    dbmOut('Fast reports for recent days');
    $mode = dbmSetting($pdo, 'stats_hot_rollup') ?: 'auto';
    if ((dbmSetting($pdo, 'stats_hot_state') ?? '') === '') {
        dbmInfo($mode === 'off' ? 'switched off (fix --fast-reports=auto)' : 'not needed yet: starts by itself from 300,000 clicks a week');
    } else {
        $hot = $pdo->query('SELECT COALESCE(SUM(state = 1), 0), COUNT(*) FROM stats_hot_hours')->fetch(PDO::FETCH_NUM);
        dbmOk("$hot[0] of $hot[1] hours ready; reports read the others from the clicks");
        dbmInfo('disk space:     ' . dbmGb((float) (explode(':', dbmSetting($pdo, 'stats_hot_size') ?? '0:0')[1] ?? 0)) . '   (part of the database file; usually about 10% of the clicks, up to 25% with lighter traffic)');
    }

    dbmOut();
    dbmOut('Report indexes (2.4.1)');
    $state = dbmSetting($pdo, 'clicks_report_index_state');
    $have = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'index' AND name IN ('idx_clicks_offer_created', 'idx_clicks_landing_created')")->fetchAll(PDO::FETCH_COLUMN);
    if (count($have) === 2) {
        dbmOk('offers and landings indexes are built');
    } elseif ($state === null) {
        dbmWarn('not started: update Orbitra to 2.4.1 or newer');
    } else {
        dbmWarn('not built yet (' . count($have) . ' of 2); click_spool_cron.php builds them, see var/logs/click_spool.log');
        if ($free < $size / 3) {
            dbmWarn('not enough free disk for the build: needs about ' . dbmGb($size / 3));
        }
    }

    dbmOut();
    dbmOut('Shrinking the file');
    $wasted = $size - $live;
    if ($autoVacuum === 2) {
        dbmOk('automatic: freed space goes back to the disk by itself');
    } elseif ($wasted > 10 * 1048576 && $wasted > min(512 * 1048576, $size * 0.3)) {
        dbmWarn(dbmGb($wasted) . ' of empty space inside the file, and it is not returned automatically');
        $todo[] = 'sudo php ' . $root . '/cli/db_maintenance.php compact      (at night: the tracker is off for a few minutes)';
    } else {
        dbmInfo('not needed yet (little empty space); after cleanup removes old clicks, run status again');
    }

    dbmOut();
    if ($todo) {
        dbmOut('What to do, in this order (make a backup first):');
        dbmInfo('sudo php ' . $root . '/cli/db_maintenance.php backup');
        foreach ($todo as $t) {
            dbmInfo($t);
        }
    } else {
        dbmOut('Nothing to do.');
    }
}

// --- fix ------------------------------------------------------------------------
function dbmFix(string $root, string $dbFile, array $opts): void
{
    if (!dbmIsRoot() && !dbmTestMode()) {
        dbmFail('run with sudo: the crons belong to the ' . DBM_CRON_USER . ' user');
    }
    if (!dbmTestMode()) {
        $added = [];
        $tab = dbmCrontab();
        foreach (dbmCronState($root) as $script => $present) {
            if (!$present) {
                $tab = rtrim($tab) . "\n" . dbmRequiredCrons($root)[$script] . "\n";
                $added[] = $script;
            }
        }
        if ($added) {
            $tmp = tempnam(sys_get_temp_dir(), 'orbitra_cron_');
            file_put_contents($tmp, ltrim($tab));
            $out = dbmSh('crontab -u ' . DBM_CRON_USER . ' ' . escapeshellarg($tmp) . ' 2>&1; echo rc=$?');
            @unlink($tmp);
            if (!str_contains($out, 'rc=0')) {
                dbmFail('could not write the crontab: ' . trim($out));
            }
            foreach ($added as $s) {
                dbmOk("cron added: $s");
            }
        } else {
            dbmOk('crons are already in place');
        }
    }

    if (isset($opts['fast-reports'])) {
        if (!in_array($opts['fast-reports'], ['auto', 'on', 'off'], true)) {
            dbmFail('--fast-reports must be auto, on or off');
        }
        $pdo = dbmPdo($dbFile);
        $pdo->prepare("INSERT INTO settings (key, value, updated_at) VALUES ('stats_hot_rollup', ?, datetime('now'))
                       ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = datetime('now')")->execute([$opts['fast-reports']]);
        foreach (['-wal', '-shm'] as $sfx) {
            dbmChownLike($dbFile . $sfx, $dbFile);
        }
        dbmOk("fast reports: {$opts['fast-reports']}; applied by click_spool_cron.php within a minute");
    }

    if (isset($opts['retention'])) {
        $days = (int) $opts['retention'];
        if ($days < 31 || $days > 3650) {
            dbmFail('--retention must be between 31 and 3650 days (automation rules look 30 days back)');
        }
        $pdo = dbmPdo($dbFile);
        $converted = (int) (dbmSetting($pdo, 'stats_converted_retention_days') ?? 365);
        $old = dbmSetting($pdo, 'stats_raw_retention_days') ?? '(default)';
        $pdo->prepare("INSERT INTO settings (key, value, updated_at) VALUES ('stats_raw_retention_days', ?, datetime('now'))
                       ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = datetime('now')")->execute([(string) $days]);
        if ($converted < $days) {
            $pdo->prepare("INSERT INTO settings (key, value, updated_at) VALUES ('stats_converted_retention_days', ?, datetime('now'))
                           ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = datetime('now')")->execute([(string) $days]);
        }
        foreach (['-wal', '-shm'] as $sfx) {
            dbmChownLike($dbFile . $sfx, $dbFile);
        }
        dbmOk("raw clicks kept: $old -> $days days (the same field as Settings -> System)");
        dbmInfo('cleanup runs every night at 03:41 and removes older raw clicks step by step');
    }
}

// --- backup ---------------------------------------------------------------------
function dbmBackup(string $root, string $dbFile, array $opts): ?string
{
    $pdo = dbmPdo($dbFile);
    $live = dbmLiveBytes($pdo);
    $dir = is_string($opts['dir'] ?? null) ? rtrim($opts['dir'], '/') : (dbmIsRoot() ? '/root' : $root . '/var/backups');
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        dbmFail("cannot create $dir");
    }
    $free = (float) disk_free_space($dir);
    if ($free < $live * 1.05) {
        dbmFail('not enough free space in ' . $dir . ': the copy needs about ' . dbmGb($live) . ', free ' . dbmGb($free)
            . '. Use --dir=/other/disk');
    }
    $target = $dir . '/orbitra_backup_' . date('Y-m-d_Hi') . '.sqlite';
    dbmOut('Backing up to ' . $target . ' (about ' . dbmGb($live) . '; the tracker keeps working)...');
    $t0 = microtime(true);
    $pdo->exec('VACUUM INTO ' . $pdo->quote($target));
    @chmod($target, 0600);
    dbmOk('done in ' . round(microtime(true) - $t0) . ' s, ' . dbmGb((float) filesize($target)));
    dbmInfo('to download it, on your own computer:  scp root@YOUR_SERVER_IP:' . $target . ' ~/Downloads/');
    return $target;
}

// --- compact --------------------------------------------------------------------
function dbmServices(string $pattern): array
{
    $out = dbmSh('systemctl list-units --type=service --state=running --no-legend --plain ' . escapeshellarg($pattern));
    $units = [];
    foreach (preg_split('/\R/', trim($out)) as $line) {
        $u = strtok(trim($line), ' ');
        if ($u) {
            $units[] = $u;
        }
    }
    return $units;
}

/**
 * Services to stop so nothing writes the database: cron, and whatever runs
 * PHP for the web. PHP-FPM when there is one; otherwise Apache or LiteSpeed
 * (mod_php / lsphp run PHP inside the web server itself).
 */
function dbmServicesToStop(): array
{
    $web = dbmServices('php*-fpm*');
    if (!$web) {
        foreach (['apache2*', 'httpd*', 'lsws*', 'lshttpd*', 'openlitespeed*'] as $p) {
            $web = array_merge($web, dbmServices($p));
        }
    }
    return [dbmServices('cron*'), array_values(array_unique($web))];
}

/**
 * Processes that may still write the database, as pid => command line:
 *  - PHP interpreters running one of Orbitra's scripts (a cron job mid-run);
 *  - anything else holding the database file open (Linux /proc).
 * This script itself and its ancestors (the `sudo php ... compact` that
 * started it, the shell) never count: waiting for them waits forever.
 * $psOut / $self / $procDir are for tests.
 */
function dbmBusyProcesses(string $root, string $dbFile, ?string $psOut = null, ?int $self = null, ?string $procDir = null): array
{
    $self ??= getmypid();
    $psOut ??= dbmSh('ps -eo pid=,ppid=,args=');
    $procDir ??= '/proc';
    $parent = [];
    $args = [];
    foreach (preg_split('/\R/', trim($psOut)) as $line) {
        if (preg_match('/^\s*(\d+)\s+(\d+)\s+(.*)$/', $line, $m)) {
            $parent[(int) $m[1]] = (int) $m[2];
            $args[(int) $m[1]] = trim($m[3]);
        }
    }
    $mine = [$self => true];
    for ($p = $parent[$self] ?? 0, $guard = 0; $p > 1 && $guard < 64; $p = $parent[$p] ?? 0, $guard++) {
        $mine[$p] = true;
    }
    $busy = [];
    foreach ($args as $pid => $cmd) {
        if (isset($mine[$pid])) {
            continue;
        }
        $bin = basename((string) strtok($cmd, ' '));
        // php, php8.3, php-cgi, php-fpm workers are named "php-fpm: pool www".
        if (preg_match('/^php[\d.\-a-z]*:?$/i', $bin) && str_contains($cmd, $root . '/') && !str_starts_with($bin, 'php-fpm')) {
            $busy[$pid] = $cmd;
        }
    }
    // Who has the database (or its -wal/-shm) open right now.
    $targets = [];
    foreach (['', '-wal', '-shm'] as $sfx) {
        $rp = @realpath($dbFile . $sfx);
        if ($rp !== false) {
            $targets[$rp] = true;
        }
    }
    foreach (@glob($procDir . '/[0-9]*/fd/*', GLOB_NOSORT) ?: [] as $fd) {
        $pid = (int) basename(dirname($fd, 2));
        if (isset($mine[$pid]) || isset($busy[$pid])) {
            continue;
        }
        $link = @readlink($fd);
        if ($link !== false && isset($targets[$link])) {
            $busy[$pid] = $args[$pid] ?? trim(str_replace("\0", ' ', (string) @file_get_contents($procDir . "/$pid/cmdline")));
        }
    }
    ksort($busy);
    return $busy;
}

function dbmProcesses(string $root, string $dbFile): void
{
    $busy = dbmBusyProcesses($root, $dbFile);
    if (!$busy) {
        dbmOk('no other process is using the database');
        return;
    }
    dbmOut('Processes using the database:');
    foreach ($busy as $pid => $cmd) {
        dbmInfo("$pid  $cmd");
    }
}

function dbmCompact(string $root, string $dbFile, array $opts): void
{
    if (!dbmIsRoot() && !dbmTestMode()) {
        dbmFail('run with sudo: compacting stops PHP-FPM and cron for a few minutes');
    }
    $pdo = dbmPdo($dbFile);
    $size = (int) filesize($dbFile);
    $live = dbmLiveBytes($pdo);
    $autoVacuum = (int) $pdo->query('PRAGMA auto_vacuum')->fetchColumn();
    if ($autoVacuum === 2 && $size - $live < 256 * 1048576) {
        dbmOk('nothing to do: the file already shrinks by itself and has little empty space');
        return;
    }
    $free = (float) disk_free_space(dirname($dbFile));
    if ($free < $live * 1.1) {
        dbmFail('not enough free space: the compacted file needs about ' . dbmGb($live) . ', free ' . dbmGb($free)
            . '. Free some disk or lower raw click retention first (fix --retention=40) and wait for the nightly cleanup.');
    }

    dbmOut('Compacting: ' . dbmGb($size) . ' file -> about ' . dbmGb($live) . '.');
    dbmOut('The tracker will be OFF while this runs (minutes; longer on a slow disk). Clicks in that time are lost.');
    if (!isset($opts['yes'])) {
        echo 'Type yes to continue: ';
        $answer = trim((string) fgets(STDIN));
        if ($answer !== 'yes') {
            dbmOut('Cancelled.');
            return;
        }
    }
    $pdo = null;

    [$cron, $web] = dbmTestMode() ? [[], []] : dbmServicesToStop();
    if (!$web && !dbmTestMode()) {
        dbmWarn('no PHP-FPM, Apache or LiteSpeed service found to stop; the panel may keep running during the copy');
        dbmInfo('anything written then (new clicks) stays in the old file and is lost');
    }
    $stopped = [];
    $old = $dbFile . '.before-compact-' . date('Y-m-d_Hi');
    $new = $dbFile . '.compact-tmp';
    $swapped = false;
    try {
        foreach (array_merge($cron, $web) as $u) {
            dbmOut("Stopping $u...");
            dbmSh('systemctl stop ' . escapeshellarg($u));
            $stopped[] = $u;
        }
        // Cron jobs already running keep writing until they finish (a spool
        // tick lasts about a minute).
        if (!dbmTestMode()) {
            $deadline = time() + 180;
            $said = false;
            while (($busy = dbmBusyProcesses($root, $dbFile)) && time() < $deadline) {
                if (!$said) {
                    dbmOut('Waiting for ' . count($busy) . ' running Orbitra job(s) to finish...');
                    $said = true;
                }
                sleep(2);
            }
            if ($busy) {
                $list = '';
                foreach ($busy as $pid => $cmd) {
                    $list .= PHP_EOL . "           $pid  $cmd";
                }
                throw new RuntimeException('these processes still use the database after 3 minutes:' . $list
                    . PHP_EOL . '         stop them (kill PID) and run compact again');
            }
        }

        $pdo = dbmPdo($dbFile);
        $pdo->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchAll();
        @unlink($new);
        dbmOut('Writing the compacted copy...');
        $t0 = microtime(true);
        $pdo->exec('PRAGMA auto_vacuum = INCREMENTAL');
        $pdo->exec('VACUUM INTO ' . $pdo->quote($new));
        $pdo = null;

        $check = dbmPdo($new);
        $ok = (string) $check->query('PRAGMA quick_check')->fetchColumn();
        if ($ok !== 'ok') {
            throw new RuntimeException("the new copy failed its check ($ok); the original was not touched");
        }
        $check->exec('PRAGMA journal_mode = WAL');
        $check = null;
        dbmOk('copy written and checked in ' . round(microtime(true) - $t0) . ' s');

        // The old -wal/-shm belong to the old file: they travel with it, never
        // stay next to the new one.
        // link + rename: the database path never goes missing, so a process
        // opening it mid-swap cannot create an empty database there.
        if (!@link($dbFile, $old) && !@copy($dbFile, $old)) {
            throw new RuntimeException('could not keep the old file as ' . $old . '; the original was not touched');
        }
        foreach (['-wal', '-shm'] as $sfx) {
            if (file_exists($dbFile . $sfx)) {
                rename($dbFile . $sfx, $old . $sfx);
            }
        }
        if (!rename($new, $dbFile)) {
            throw new RuntimeException('could not put the compacted file in place; the original was not touched');
        }
        foreach (['', '-wal', '-shm'] as $sfx) {
            if (file_exists($dbFile . $sfx)) {
                dbmChownLike($dbFile . $sfx, $old);
                @chmod($dbFile . $sfx, fileperms($old) & 0777);
            }
        }
        $swapped = true;
    } catch (\Throwable $e) {
        @unlink($new);
        dbmWarn('compaction stopped: ' . $e->getMessage());
    } finally {
        foreach (array_reverse($stopped) as $u) {
            dbmOut("Starting $u...");
            dbmSh('systemctl start ' . escapeshellarg($u));
        }
    }
    if (!$swapped) {
        exit(1);
    }
    dbmOk('database: ' . dbmGb($size) . ' -> ' . dbmGb((float) filesize($dbFile)) . '; from now on it shrinks by itself');
    dbmInfo('the old file is kept as ' . $old);
    dbmInfo('open the panel, check clicks are coming in, then delete it:  rm ' . $old . '*');
}

// Tests include this file for its functions only.
if (defined('ORBITRA_DBM_LIB')) {
    return;
}
switch ($command) {
    case 'status':
        dbmStatus($root, $dbFile);
        break;
    case 'fix':
        dbmFix($root, $dbFile, $opts);
        break;
    case 'backup':
        dbmBackup($root, $dbFile, $opts);
        break;
    case 'processes':
        dbmProcesses($root, $dbFile);
        break;
    case 'compact':
        dbmCompact($root, $dbFile, $opts);
        break;
    default:
        dbmOut('Usage: sudo php ' . $root . '/cli/db_maintenance.php [status|fix [--retention=DAYS] [--fast-reports=auto|on|off]|backup [--dir=PATH]|compact [--yes]|processes]');
        exit(1);
}
