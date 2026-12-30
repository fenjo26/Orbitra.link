<?php
// tests/admin_push_test.php
//
// AdminPushNotify — web push to the operator's own devices (the panel PWA).
// Covers the subscriber upsert, settings validation, the conversion dispatch
// filters (statuses / campaigns / enabled), dead-endpoint aging, and the
// digest gate (due-time check + once-per-period sent marker).
//
// Delivery never touches the network: a subclass overrides the protected
// deliver() seam and scripts per-call responses.
//
// Run: php tests/admin_push_test.php

$repoRoot = dirname(__DIR__);
require_once $repoRoot . '/core/AdminPushNotify.php';

$failures = 0;
$check = static function (string $label, $expected, $actual) use (&$failures): void {
    $ok = $expected === $actual;
    echo ($ok ? '  ok   ' : '  FAIL ') . $label;
    if (!$ok) {
        echo ' — expected ' . var_export($expected, true) . ', got ' . var_export($actual, true);
        $failures++;
    }
    echo "\n";
};

/** Scriptable stand-in for the HTTP delivery seam. */
class CapturingNotifier extends AdminPushNotify
{
    /** @var array every deliver() call: [device, message] */
    public static array $calls = [];
    /** @var array|null queued response for the next call (defaults to ok) */
    public static ?array $script = null;

    protected static function deliver(PDO $pdo, array $device, array $message): array
    {
        self::$calls[] = ['device' => $device, 'message' => $message];
        $res = self::$script ?? ['ok' => true, 'code' => 201, 'dead' => false, 'error' => null];
        self::$script = null;
        return $res;
    }

    public static function reset(): void
    {
        self::$calls = [];
        self::$script = null;
    }
}

// --- sandbox -----------------------------------------------------------------

$tmp = sys_get_temp_dir() . '/orbitra_admin_push_' . getmypid();
@mkdir($tmp, 0775, true);
$pdo = new PDO('sqlite:' . $tmp . '/db.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA busy_timeout = 2000;');
foreach ([
    "CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT UNIQUE, language TEXT DEFAULT 'en', timezone TEXT DEFAULT 'UTC', is_active INTEGER DEFAULT 1)",
    "CREATE TABLE campaigns (id INTEGER PRIMARY KEY, name TEXT)",
    "CREATE TABLE offers (id INTEGER PRIMARY KEY, name TEXT)",
    "CREATE TABLE clicks (id TEXT PRIMARY KEY, offer_id INTEGER, country_code TEXT, campaign_id INTEGER,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP, is_conversion INTEGER DEFAULT 0, revenue REAL DEFAULT 0, cost REAL DEFAULT 0,
        is_safe_page INTEGER DEFAULT 0)",
    // The digests apply the dashboard's safe-page predicate, which reads streams.
    "CREATE TABLE streams (id INTEGER PRIMARY KEY, campaign_id INTEGER, schema_type TEXT, schema_custom_json TEXT)",
    "CREATE TABLE admin_push_subs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        endpoint TEXT NOT NULL UNIQUE,
        p256dh TEXT NOT NULL,
        auth TEXT NOT NULL,
        user_agent TEXT NOT NULL DEFAULT '',
        is_active INTEGER NOT NULL DEFAULT 1,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        last_seen DATETIME
    )",
    "CREATE TABLE admin_push_settings (
        user_id INTEGER PRIMARY KEY,
        conv_enabled INTEGER NOT NULL DEFAULT 1,
        conv_statuses TEXT NOT NULL DEFAULT '',
        conv_campaigns TEXT NOT NULL DEFAULT '',
        digest_daily INTEGER NOT NULL DEFAULT 0,
        digest_weekly INTEGER NOT NULL DEFAULT 0,
        digest_monthly INTEGER NOT NULL DEFAULT 0,
        digest_time TEXT NOT NULL DEFAULT '21:00',
        updated_at DATETIME
    )",
    "CREATE TABLE admin_push_digest_log (
        user_id INTEGER NOT NULL,
        period TEXT NOT NULL,
        period_key TEXT NOT NULL,
        sent_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, period, period_key)
    )",
] as $sql) {
    $pdo->exec($sql);
}
register_shutdown_function(static function () use ($tmp): void {
    @unlink($tmp . '/db.sqlite');
    @rmdir($tmp);
});

$mkUser = static function (string $name, string $lang = 'en', string $tz = 'UTC') use ($pdo): int {
    $pdo->prepare("INSERT INTO users (username, language, timezone) VALUES (?, ?, ?)")->execute([$name, $lang, $tz]);
    return (int) $pdo->lastInsertId();
};
$sub = static function (int $userId, string $ep = 'https://fcm.example/ep') use ($pdo): array {
    return CapturingNotifier::subscribe($pdo, $userId, [
        'endpoint' => $ep,
        'keys' => ['p256dh' => 'BKey', 'auth' => 'AKey'],
        'user_agent' => 'TestAgent/1.0',
    ]);
};

// --- subscribe ----------------------------------------------------------------

echo "subscribe\n";
$u1 = $mkUser('alice');
$u2 = $mkUser('bob');

$r1 = $sub($u1);
$check('subscribe returns an id', true, $r1['id'] > 0);
$sub($u1); // same user, same endpoint
$check('re-subscribe upserts instead of duplicating', 1, (int) $pdo->query("SELECT COUNT(*) FROM admin_push_subs")->fetchColumn());
$r2 = $sub($u2); // same endpoint, another user
$check('another user on the same endpoint rebinds the row', $u2, (int) $pdo->query("SELECT user_id FROM admin_push_subs")->fetchColumn());
$check('rebind keeps one row', 1, (int) $pdo->query("SELECT COUNT(*) FROM admin_push_subs")->fetchColumn());

$bad = CapturingNotifier::subscribe($pdo, $u1, ['endpoint' => 'http://insecure.example/ep', 'keys' => ['p256dh' => 'x', 'auth' => 'y']]);
$check('a non-https endpoint is refused', true, isset($bad['error']));
$bad = CapturingNotifier::subscribe($pdo, $u1, ['endpoint' => 'https://ok.example/ep']);
$check('missing keys are refused', true, isset($bad['error']));

// --- settings ------------------------------------------------------------------

echo "\nsettings\n";
$s = CapturingNotifier::saveSettings($pdo, $u1, [
    'conv_statuses' => ['sale', 'deposit', 'bogus'],
    'conv_campaigns' => '7, 12, x, 7',
    'digest_time' => '09:30',
    'digest_daily' => 1,
]);
$check('unknown statuses are dropped from the filter', 'sale,deposit', $s['conv_statuses']);
$check('campaign ids are deduped and junk dropped', '7,12', $s['conv_campaigns']);
$check('digest time accepted', '09:30', $s['digest_time']);
$check('daily digest flagged', 1, $s['digest_daily']);
$s = CapturingNotifier::saveSettings($pdo, $u1, ['digest_time' => '25:99']);
$check('an out-of-range digest time keeps the stored one', '09:30', $s['digest_time']);
$s = CapturingNotifier::saveSettings($pdo, $u1, ['conv_enabled' => 0]);
$check('absent keys keep their stored value (absent = keep)', 'sale,deposit', $s['conv_statuses']);
CapturingNotifier::saveSettings($pdo, $u1, ['conv_enabled' => 1]);

// --- dispatch filters ------------------------------------------------------------

echo "\nconversion dispatch\n";
$pdo->exec("INSERT INTO campaigns (id, name) VALUES (5, 'FB GR Casino'), (9, 'TT Slots')");
$pdo->exec("INSERT INTO offers (id, name) VALUES (3, 'Casino GR')");
$pdo->prepare("INSERT INTO clicks (id, offer_id, country_code, campaign_id) VALUES ('cid1', 3, 'GR', 5)")->execute();

// Fresh users/devices for the filter matrix (the rebound row belongs to bob).
$pdo->exec("DELETE FROM admin_push_subs");
$ua = $mkUser('filter-all'); // no filters
$ub = $mkUser('filter-sale'); // statuses = sale only
$uc = $mkUser('filter-camp9'); // campaigns = 9 only
$ud = $mkUser('filter-off'); // conv_enabled = 0
$sub($ua, 'https://fcm.example/a');
$sub($ub, 'https://fcm.example/b');
$sub($uc, 'https://fcm.example/c');
$sub($ud, 'https://fcm.example/d');
CapturingNotifier::saveSettings($pdo, $ub, ['conv_statuses' => ['sale']]);
CapturingNotifier::saveSettings($pdo, $uc, ['conv_campaigns' => '9']);
CapturingNotifier::saveSettings($pdo, $ud, ['conv_enabled' => 0]);

CapturingNotifier::reset();
$sent = CapturingNotifier::dispatch($pdo, 'cid1', 'deposit', 120.0, 'USD', 5);
$check('deposit reaches the unfiltered user only (sale-only and camp9 skip)', 1, $sent);
$check('the notification carries the status and payout', true, strpos(CapturingNotifier::$calls[0]['message']['title'], 'DEPOSIT') !== false);
$check('the notification carries campaign and offer names', true, strpos(CapturingNotifier::$calls[0]['message']['text'], 'FB GR Casino') !== false && strpos(CapturingNotifier::$calls[0]['message']['text'], 'Casino GR') !== false);
$check('the flag emoji doubles as the country', true, strpos(CapturingNotifier::$calls[0]['message']['title'], "\u{1F1EC}\u{1F1F7}") !== false);

CapturingNotifier::reset();
$sent = CapturingNotifier::dispatch($pdo, 'cid1', 'sale', 80.0, 'USD', 5);
$check('sale reaches both the unfiltered and sale-only users', 2, $sent);

// Filter keys are status groups: 'hold' takes a 'lead', 'sale' an 'approved'.
CapturingNotifier::saveSettings($pdo, $ub, ['conv_statuses' => ['hold']]);
CapturingNotifier::reset();
$sent = CapturingNotifier::dispatch($pdo, 'cid1', 'lead', 0.0, 'USD', 5);
$check('a hold-only user receives a new lead', 2, $sent);
CapturingNotifier::saveSettings($pdo, $ub, ['conv_statuses' => ['sale']]);
CapturingNotifier::reset();
$sent = CapturingNotifier::dispatch($pdo, 'cid1', 'approved', 80.0, 'USD', 5);
$check('a sale-only user receives an approved', 2, $sent);

CapturingNotifier::reset();
$sent = CapturingNotifier::dispatch($pdo, 'cid1', 'sale', 80.0, 'USD', 9);
$check('sale on campaign 9 matches all three filter users', 3, $sent);
$tags = array_map(static fn ($c) => $c['message']['tag'] ?? '', CapturingNotifier::$calls);
$check('the conversion tag is pinned to click + status', true, strpos($tags[0] ?? '', 'orbitra-conv-cid1-sale') === 0);
$check('a conversion tap-through targets the conversions view', true,
    array_reduce(CapturingNotifier::$calls, static fn ($acc, $c) => $acc && ($c['message']['link_url'] === '?tab=conversions'), true));
// A different conversion must NOT share the tray slot with the previous one
// (five conversions in a row = five notifications, not one replacing the rest).
$pdo->prepare("INSERT INTO clicks (id, offer_id, country_code, campaign_id) VALUES ('cid2', 3, 'GR', 5)")->execute();
CapturingNotifier::reset();
CapturingNotifier::dispatch($pdo, 'cid2', 'sale', 10.0, 'USD', 5);
$tag2 = CapturingNotifier::$calls[0]['message']['tag'] ?? '';
$check('a second conversion gets a different tray tag', true, $tag2 !== '' && $tag2 !== $tags[0] && strpos($tag2, 'orbitra-conv-cid2-sale') === 0);

// The time in the push is the panel's clock, not the server's (#24): the
// push is sent from postback.php, which never sets PHP's timezone. The
// panel's clock is the first admin's profile timezone.
$pdo->exec("ALTER TABLE users ADD COLUMN role TEXT DEFAULT 'user'");
$clockAdmin = $mkUser('clock-admin', 'en', 'Asia/Kathmandu');
$pdo->prepare("UPDATE users SET role = 'admin' WHERE id = ?")->execute([$clockAdmin]);
$sub($clockAdmin, 'https://fcm.example/k');
$serverTz = date_default_timezone_get();
date_default_timezone_set('UTC'); // the server of the report
CapturingNotifier::reset();
$t0 = time();
CapturingNotifier::dispatch($pdo, 'cid1', 'sale', 80.0, 'USD', 9);
$t1 = time();
date_default_timezone_set($serverTz);
$clockTexts = array_values(array_map(static fn ($c) => (string) $c['message']['text'],
    array_filter(CapturingNotifier::$calls, static fn ($c) => ($c['device']['endpoint'] ?? '') === 'https://fcm.example/k')));
$onClock = static function (string $zone, int $ts): string {
    return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone($zone))->format('H:i');
};
$pushTime = count($clockTexts) === 1 ? substr($clockTexts[0], -5) : '';
$check('the push prints the panel\'s time, not the server\'s (UTC) [got ' . var_export($pushTime, true) . ', panel '
    . $onClock('Asia/Kathmandu', $t0) . ', server ' . $onClock('UTC', $t0) . ']', true,
    in_array($pushTime, [$onClock('Asia/Kathmandu', $t0), $onClock('Asia/Kathmandu', $t1)], true)
        && $pushTime !== $onClock('UTC', $t0));
// A user of its own, so the device counts of the checks below stay as they were.
$pdo->prepare("DELETE FROM admin_push_subs WHERE user_id = ?")->execute([$clockAdmin]);
$pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$clockAdmin]);

// Dead endpoint: a 404 retires the device, the others still get their push.
CapturingNotifier::reset();
CapturingNotifier::$script = ['ok' => false, 'code' => 404, 'dead' => true, 'error' => 'gone'];
$sent = CapturingNotifier::dispatch($pdo, 'cid1', 'sale', 80.0, 'USD', 9);
$check('the dead device does not count, the others do', 2, $sent);
$check('the dead device is retired', 0, (int) $pdo->query("SELECT COUNT(*) FROM admin_push_subs WHERE is_active = 1 AND endpoint LIKE '%/a'")->fetchColumn());
$check('a delivered device got its last_seen stamped', 1, (int) $pdo->query("SELECT COUNT(*) FROM admin_push_subs WHERE endpoint LIKE '%/b' AND last_seen IS NOT NULL")->fetchColumn());

// --- digests ---------------------------------------------------------------------

echo "\ndigests\n";
$pdo->exec("DELETE FROM admin_push_settings");
$pdo->exec("DELETE FROM admin_push_digest_log");
$pdo->exec("UPDATE admin_push_subs SET is_active = 1");
$ue = $mkUser('digest-user', 'ru', 'UTC');
$sub($ue, 'https://fcm.example/e');
// Pinned clock: Monday of the current ISO week, 12:00 UTC. The daily
// digest sums that Monday; the weekly one the COMPLETE week before it
// (Mon..Sun) — a Monday digest must not report the few hours of the new week.
$monday = (new DateTimeImmutable('monday this week', new DateTimeZone('UTC')))->setTime(12, 0);
$pinned = $monday->getTimestamp();
$utcAt = static fn (DateTimeImmutable $d): string => $d->format('Y-m-d H:i:s');
$pdo->exec("UPDATE clicks SET revenue = 100, created_at = '" . $utcAt($monday->setTime(10, 0)) . "' WHERE id = 'cid1'");
$pdo->exec("UPDATE clicks SET created_at = '" . $utcAt($monday->modify('-30 days')) . "' WHERE id != 'cid1'");
$pdo->exec("INSERT INTO clicks (id, offer_id, country_code, campaign_id, revenue, created_at)
            VALUES ('c-lastweek', 3, 'GR', 5, 50, '" . $utcAt($monday->modify('-3 days')) . "')");
// A white-page hit of a cloaked campaign (default: excluded from reports)
// must not inflate the digest — the same rule the dashboard applies.
$pdo->exec("INSERT INTO streams (campaign_id, schema_type, schema_custom_json) VALUES (77, 'cloak', '{\"mode\":\"x\"}')");
$pdo->exec("INSERT INTO clicks (id, offer_id, country_code, campaign_id, revenue, is_safe_page, created_at)
            VALUES ('c-safe', 3, 'GR', 77, 1000, 1, '" . $utcAt($monday->setTime(9, 0)) . "')");
CapturingNotifier::saveSettings($pdo, $ue, ['digest_daily' => 1, 'digest_weekly' => 1, 'digest_time' => '00:00']);

CapturingNotifier::reset();
$sent = CapturingNotifier::runDigests($pdo, $pinned);
$check('due daily + weekly digests both send', 2, $sent);
$digestTags = array_map(static fn ($c) => $c['message']['tag'] ?? '', CapturingNotifier::$calls);
$check('digest tags are per period + window', true,
    strpos($digestTags[0] ?? '', 'orbitra-digest-') === 0 && $tags !== $digestTags);
$check('a digest tap-through targets the dashboard', true,
    array_reduce(CapturingNotifier::$calls, static fn ($acc, $c) => $acc && ($c['message']['link_url'] === '?tab=dashboard'), true));
$bodies = array_map(static fn ($c) => $c['message']['title'] . ' ' . $c['message']['text'], CapturingNotifier::$calls);
$getBody = static function (string $needle) use ($bodies): string {
    foreach ($bodies as $b) {
        if (strpos($b, $needle) !== false) {
            return $b;
        }
    }
    return '';
};
$daily = $getBody('Итоги дня');
$check('the daily digest is labelled in the user language (ru)', true, $daily !== '');
$check('the daily digest sums today only', true, strpos($daily, '100.00') !== false && strpos($daily, '150.00') === false);
$check('the daily digest skips excluded safe-page hits', true, strpos($daily, '1 100.00') === false);
$weekly = $getBody('Итоги недели');
$check('the weekly digest covers the last complete week, not this one', true,
    strpos($weekly, '50.00') !== false && strpos($weekly, '100.00') === false && strpos($weekly, '150.00') === false);
$lastMon = $monday->modify('-7 days');
$check('the weekly digest names its dates', true,
    strpos($weekly, $lastMon->format('d.m') . '–' . $monday->modify('-1 day')->format('d.m.Y')) !== false);

$sent = CapturingNotifier::runDigests($pdo, $pinned + 3600);
$check('a second tick the same day sends nothing (sent-marker)', 0, $sent);

// Not yet due: 23:59 with the local clock at noon.
CapturingNotifier::reset();
$pdo->exec("DELETE FROM admin_push_digest_log");
CapturingNotifier::saveSettings($pdo, $ue, ['digest_daily' => 1, 'digest_weekly' => 0, 'digest_time' => '23:59']);
$noon = strtotime(date('Y-m-d') . ' 12:00:00 UTC');
$check('a digest before digest_time is not sent', 0, CapturingNotifier::runDigests($pdo, $noon));
$late = strtotime(date('Y-m-d') . ' 23:59:30 UTC');
$check('the same digest fires after digest_time', 1, CapturingNotifier::runDigests($pdo, $late));

// A user with digests on but no devices sends nothing.
$pdo->exec("DELETE FROM admin_push_digest_log");
$uf = $mkUser('no-device');
CapturingNotifier::saveSettings($pdo, $uf, ['digest_daily' => 1, 'digest_time' => '00:00']);
$check('digest without devices is a no-op', 0, CapturingNotifier::runDigests($pdo));

// --- test send --------------------------------------------------------------------

// --- digest windows: local timezone, complete periods, DST -------------------

echo "\ndigest windows\n";
$at = static fn (string $local): int => (new DateTimeImmutable($local, new DateTimeZone('Europe/Athens')))->getTimestamp();
$w = CapturingNotifier::digestWindow('daily', $at('2026-10-20 21:00'), 'Europe/Athens');
$check('daily = the local day (Athens, UTC+3)', ['2026-10-19 21:00:00', '2026-10-20 21:00:00'], [$w['from'], $w['to']]);
$w = CapturingNotifier::digestWindow('weekly', $at('2026-10-26 10:00'), 'Europe/Athens');
$check('weekly on Monday = the previous Mon..Sun, across the DST switch', ['2026-10-18 21:00:00', '2026-10-25 22:00:00'], [$w['from'], $w['to']]);
$check('weekly label', '19.10–25.10.2026', $w['label']);
$w = CapturingNotifier::digestWindow('weekly', $at('2026-10-25 23:00'), 'Europe/Athens');
$check('weekly on a Sunday = the week before the current one', ['2026-10-11 21:00:00', '2026-10-18 21:00:00'], [$w['from'], $w['to']]);
$w = CapturingNotifier::digestWindow('monthly', $at('2026-11-01 09:00'), 'Europe/Athens');
$check('monthly on the 1st = the whole previous month', ['2026-09-30 21:00:00', '2026-10-31 22:00:00'], [$w['from'], $w['to']]);
$check('monthly label', '10.2026', $w['label']);
$w = CapturingNotifier::digestWindow('monthly', $at('2026-03-01 09:00'), 'Europe/Athens');
$check('monthly after February = Feb 1..Mar 1', ['2026-01-31 22:00:00', '2026-02-28 22:00:00'], [$w['from'], $w['to']]);

// Catch-up: weekly is due on Monday after the time, and on any later day of
// the week regardless of the time (cron was down / digest switched on late).
$pdo->exec("DELETE FROM admin_push_digest_log");
CapturingNotifier::saveSettings($pdo, $ue, ['digest_daily' => 0, 'digest_weekly' => 1, 'digest_time' => '21:00']);
CapturingNotifier::reset();
$check('weekly waits for the time on Monday', 0, CapturingNotifier::runDigests($pdo, $pinned));
$check('weekly catches up on Wednesday morning', 1, CapturingNotifier::runDigests($pdo, $monday->modify('+2 days')->setTime(8, 0)->getTimestamp()));
$check('…and only once that week', 0, CapturingNotifier::runDigests($pdo, $monday->modify('+3 days')->setTime(22, 0)->getTimestamp()));

// Callers (api.php admin_push_test, postback.php, TelegramFunnel) require only
// AdminPushNotify.php. It must bring its own sender: the stubbed deliver()
// above hides a missing require, which shipped once as a 500 on the test
// button and conversion pushes that silently never left.
$probe = shell_exec(escapeshellarg(PHP_BINARY) . " -r " . escapeshellarg(
    "require " . var_export(__DIR__ . "/../core/AdminPushNotify.php", true) . "; echo class_exists('PushSender', false) && class_exists('PushBase', false) ? 'yes' : 'no';"
));
$check("AdminPushNotify.php alone loads the real sender", "yes", trim((string) $probe));

echo "\ntest send\n";
CapturingNotifier::reset();
$res = CapturingNotifier::sendTest($pdo, $ue);
$check('test push reaches the user devices', 1, count($res['results']));
$check('test result is ok', true, !empty($res['results'][0]['ok']));

// ---------------------------------------------------------------------------------
echo "\n";
if ($failures > 0) {
    echo "FAILED: {$failures} assertion(s)\n";
    exit(1);
}
echo "All admin push tests passed.\n";
