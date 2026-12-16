<?php
/**
 * tests/unmatched_postback_alert_test.php
 *
 * The "lost postback" Telegram alert fires only for a postback that came
 * through the keyed route and cannot be attributed, at most once a minute
 * per reason and once a day per click id.
 *
 * Field report (2026-12-16): a network kept re-sending a postback for a click
 * the tracker never had. The answer was 404, the network retried for hours,
 * and every retry past the minute posted the same alert again. Now the
 * unknown click is answered 200 (rejected, nothing to retry) and the alert
 * names each click id once a day.
 *
 * Field report (2026-12-01, review of the alert's first version): the alert
 * was described as "valid postback key, but no usable click id" and switched
 * on by default, yet nothing checked the key. /postback.php answers without
 * one (the panel's own postback tester posts there), so anyone could post
 * subid=anything in a loop and flood the owner's chats, one message per
 * distinct subid.
 *
 * REAL HTTP test: the production router runs postback.php, and a second PHP
 * server stands in for api.telegram.org and logs every sendMessage.
 *
 * Run with: php tests/unmatched_postback_alert_test.php
 */

require_once __DIR__ . '/lib/http.php';
// The two rules on their own: this file has no side effects on load.
require_once __DIR__ . '/../core/PostbackAlertGate.php';

$failures = 0;
$check = static function (string $name, bool $ok) use (&$failures): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . PHP_EOL;
    if (!$ok) {
        $failures++;
    }
};

// --- The rule on its own ------------------------------------------------------
echo "== which requests qualify ==\n";
$allowed = 'orbitraUnmatchedPostbackAlertAllowed';
$check('keyed route, S2S', $allowed('/testkey42/postback?subid=x', 'testkey42', 'postback') === true);
$check('keyed route with a trailing slash', $allowed('/testkey42/postback/?subid=x', 'testkey42', 'postback') === true);
$check('keyed route, key with slashes around it', $allowed('/testkey42/postback', '/testkey42/', 'postback') === true);
$check('legacy /postback.php (no key)', $allowed('/postback.php?subid=x', 'testkey42', 'postback') === false);
$check('another key', $allowed('/nope/postback?subid=x', 'testkey42', 'postback') === false);
$check('key only as a query parameter', $allowed('/postback.php?postback_key=testkey42&subid=x', 'testkey42', 'postback') === false);
$check('browser pixel', $allowed('/testkey42/postback?subid=x', 'testkey42', 'pixel') === false);
$check('CLI replay (no URI)', $allowed('', 'testkey42', 'postback') === false);
$check('no key configured', $allowed('/postback?subid=x', '', 'postback') === false);
$check('a prefix of the key is not the key', $allowed('/testkey42x/postback', 'testkey42', 'postback') === false);

echo "== how often ==\n";
$claim = 'orbitraUnmatchedPostbackAlertClaim';
$t = 1_800_000_000;
[$ok, $st] = $claim([], 'nf', 'A', $t);
$check('first lost click: alert', $ok === true);
[$ok, $st2] = $claim($st, 'nf', 'B', $t + 10);
$check('another click within the minute: quiet', $ok === false);
[$ok, $st] = $claim($st, 'nf', 'A', $t + 120);
$check('the same click retried after the minute: still quiet', $ok === false);
[$ok, $st] = $claim($st, 'nf', 'B', $t + 130);
$check('the click muted by the minute: named on its first retry after it', $ok === true);
[$ok, $st] = $claim($st, 'nf', 'A', $t + 86401);
$check('the same click a day later: one more alert', $ok === true);
[$ok, ] = $claim($st, 'other', 'A', $t + 86402);
$check('another reason is counted on its own', $ok === true);
[$ok, ] = $claim(['nf' => $t], 'nf', 'C', $t + 5);
$check('old flat cooldown file is still honoured', $ok === false);
$big = ['reasons' => [], 'ids' => []];
for ($i = 0; $i < 2100; $i++) { $big['ids']['nf|x' . $i] = $t + $i; }
[, $st] = $claim($big, 'nf', 'new', $t + 3000);
$check('remembered ids are capped', count($st['ids']) === 2000 && isset($st['ids']['nf|new']));

$gatePdo = new PDO('sqlite::memory:');
$fileA = orbitraUnmatchedPostbackCooldownFile($gatePdo, '/a');
$check('cooldown file: one per installation, in the temp dir',
    $fileA === orbitraUnmatchedPostbackCooldownFile($gatePdo, '/a')
    && $fileA !== orbitraUnmatchedPostbackCooldownFile($gatePdo, '/b')
    && strpos($fileA, rtrim(sys_get_temp_dir(), '/\\') . '/orbitra_unmatched_pb_') === 0
    && substr($fileA, -5) === '.json');

// --- Telegram stand-in -------------------------------------------------------
$stubDir = sys_get_temp_dir() . '/orbitra_tg_stub_' . bin2hex(random_bytes(4));
mkdir($stubDir, 0700, true);
$stubLog = $stubDir . '/log.txt';
file_put_contents($stubDir . '/stub.php', '<?php
file_put_contents(__DIR__ . "/log.txt", $_SERVER["REQUEST_URI"] . " " . file_get_contents("php://input") . "\n", FILE_APPEND | LOCK_EX);
header("Content-Type: application/json");
echo "{\"ok\":true,\"result\":{\"message_id\":1}}";
');
$sock = stream_socket_server('tcp://127.0.0.1:0');
$stubPort = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
fclose($sock);
$stub = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $stubPort, $stubDir . '/stub.php'],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $stubPipes
);
usleep(300000);

$sends = static function () use ($stubLog): int {
    if (!is_file($stubLog)) {
        return 0;
    }
    return substr_count((string) file_get_contents($stubLog), 'sendMessage');
};
$resetSends = static function () use ($stubLog): void {
    @unlink($stubLog);
};

// The production router, as under nginx: /postback.php is served as a file.
$harness = new OrbitraTestHarness(__DIR__ . '/..');
$cooldownFile = null;
try {
    $harness->useProductionRouter();
    $harness->start();
    $seed = $harness->seedTestData();
    $key = $seed['postback_key'];

    $apiFile = $harness->getWorkingDir() . '/core/telegram_api.php';
    $src = (string) file_get_contents($apiFile);
    $check('telegram transport has the api.telegram.org base to redirect', strpos($src, 'https://api.telegram.org') !== false);
    file_put_contents($apiFile, str_replace('https://api.telegram.org', 'http://127.0.0.1:' . $stubPort, $src));

    $harness->setSetting('telegram_bot_token', 'TESTTOKEN');
    // No telegram_notify_unmatched_postbacks row on purpose: the alert is on by default.
    $harness->getPdo()->exec("INSERT OR IGNORE INTO telegram_bot_chats (chat_id, username, first_name, notify_conversions, is_active) VALUES ('111', 't', 't', 1, 1)");
    $cooldownFile = orbitraUnmatchedPostbackCooldownFile($harness->getPdo(), $harness->getWorkingDir());
    @unlink($cooldownFile);

    // 1. Keyed route, a click this tracker never issued: one alert.
    $resetSends();
    $code = $harness->get("/{$key}/postback?subid=no-such-click&status=sale&payout=10")['code'];
    $check('keyed route + unknown click id → 200 and one Telegram message', $code === 200 && $sends() === 1);
    $check('…the message names the subid', is_file($stubLog) && strpos((string) file_get_contents($stubLog), 'no-such-click') !== false);

    // 2. Another lost click within the minute: the chat stays quiet.
    $resetSends();
    $harness->get("/{$key}/postback?subid=another-lost-click&status=sale&payout=10");
    $check('second unknown click id within a minute → no second message', $sends() === 0);

    // 3. A different reason has its own minute.
    $resetSends();
    $code = $harness->get("/{$key}/postback?status=sale&payout=10")['code'];
    $check('keyed route + no subid → 400 and one Telegram message', $code === 400 && $sends() === 1);

    // 4. /postback.php answers without the key, like the panel's own postback
    //    tester: rejected, journaled, and never an alert.
    $resetSends();
    $code = $harness->get('/postback.php?subid=keyless-lost-click&status=sale&payout=10')['code'];
    $check('legacy /postback.php + unknown click id → 200 and no Telegram message', $code === 200 && $sends() === 0);
    $code = $harness->get('/postback.php?status=sale&payout=10')['code'];
    $check('legacy /postback.php + no subid → 400 and no Telegram message', $code === 400 && $sends() === 0);

    // 5. Switched off in the settings: silent even for the keyed route.
    $harness->setSetting('telegram_notify_unmatched_postbacks', '0');
    @unlink($cooldownFile);
    $resetSends();
    $code = $harness->get("/{$key}/postback?subid=third-lost-click&status=sale&payout=10")['code'];
    $check('alert switched off → 200 and no Telegram message', $code === 200 && $sends() === 0);

    // 6. A postback that does match is nobody's idea of lost.
    $harness->setSetting('telegram_notify_unmatched_postbacks', '1');
    $harness->setSetting('telegram_notify_conversions', '0');
    @unlink($cooldownFile);
    $resetSends();
    $code = $harness->get("/{$key}/postback?subid={$seed['click_id']}&status=lead&payout=3")['code'];
    $check('a matched postback → 200 and no alert', $code === 200 && $sends() === 0);

    // 7. The journal keeps every one of them, alert or not.
    $n = (int) $harness->getPdo()->query("SELECT COUNT(*) FROM incoming_postbacks_log WHERE matched = 0")->fetchColumn();
    $check('journal: all six unattributed postbacks are recorded', $n === 6);
} finally {
    @unlink($cooldownFile ?: '');
    $harness->stop();
    if (is_resource($stub)) {
        proc_terminate($stub);
        proc_close($stub);
    }
    @unlink($stubLog);
    @unlink($stubDir . '/stub.php');
    @rmdir($stubDir);
}

echo PHP_EOL;
if ($failures > 0) {
    echo "unmatched_postback_alert_test: $failures FAILED" . PHP_EOL;
    exit(1);
}
echo "unmatched_postback_alert_test: all assertions passed" . PHP_EOL;
