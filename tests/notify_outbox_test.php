<?php
/**
 * Conversion alerts do not get lost (core/NotifyOutbox.php).
 *
 * Field report (2026-12-23): two leads at night, one reached Telegram, the
 * other did not. Two holes: a lead recorded by the CRM vault (LeadForge,
 * /crm-ingest) was never announced, and a message Telegram did not take was
 * dropped without a retry.
 *
 * REAL HTTP test with a stand-in for api.telegram.org, like
 * postback_notify_dedupe_test.php; the cron runs as its own process.
 *
 * Run with: php tests/notify_outbox_test.php
 */

require_once __DIR__ . '/lib/http.php';

$failures = 0;
$check = static function (string $name, bool $ok) use (&$failures): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . PHP_EOL;
    $failures += $ok ? 0 : 1;
};

$stubDir = sys_get_temp_dir() . '/orbitra_outbox_stub_' . bin2hex(random_bytes(4));
mkdir($stubDir, 0700, true);
file_put_contents($stubDir . '/stub.php', '<?php
$mode = (string) @file_get_contents(__DIR__ . "/mode.txt");
$body = json_decode(file_get_contents("php://input"), true) ?: [];
header("Content-Type: application/json");
if (!str_contains($_SERVER["REQUEST_URI"], "sendMessage")) { echo "{\"ok\":true,\"result\":{}}"; return; }
$reply = ["ok" => true, "result" => ["message_id" => 1]];
if ($mode === "down") $reply = ["ok" => false, "error_code" => 502, "description" => "Bad Gateway"];
if ($mode === "limit") $reply = ["ok" => false, "error_code" => 429, "description" => "Too Many Requests", "parameters" => ["retry_after" => 300]];
if ($mode === "blocked") $reply = ["ok" => false, "error_code" => 403, "description" => "Forbidden: bot was blocked by the user"];
if ($mode === "markdown" && isset($body["parse_mode"])) $reply = ["ok" => false, "error_code" => 400, "description" => "Bad Request: can\'t parse entities"];
if ($reply["ok"]) file_put_contents(__DIR__ . "/log.txt", json_encode($body) . "\n", FILE_APPEND | LOCK_EX);
echo json_encode($reply);
');
$mode = static fn(string $m) => file_put_contents($stubDir . '/mode.txt', $m);
$sent = static function () use ($stubDir): array {
    $rows = is_file($stubDir . '/log.txt') ? file($stubDir . '/log.txt', FILE_IGNORE_NEW_LINES) : [];
    @unlink($stubDir . '/log.txt');
    return array_map(static fn($r) => json_decode($r, true), $rows);
};
$sock = stream_socket_server('tcp://127.0.0.1:0');
$stubPort = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
fclose($sock);
$null = [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
$stub = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $stubPort, $stubDir . '/stub.php'], $null, $stubPipes);
usleep(300000);

$harness = new OrbitraTestHarness(__DIR__ . '/..');
try {
    $harness->start();
    $seed = $harness->seedTestData();
    $key = $seed['postback_key'];
    $clickId = $seed['click_id'];
    $dir = $harness->getWorkingDir();
    $pdo = $harness->getPdo();

    $apiFile = $dir . '/core/telegram_api.php';
    file_put_contents($apiFile, str_replace('https://api.telegram.org', 'http://127.0.0.1:' . $stubPort, (string) file_get_contents($apiFile)));
    copy(__DIR__ . '/../telegram_poll_cron.php', $dir . '/telegram_poll_cron.php');

    $harness->setSetting('telegram_bot_token', 'TESTTOKEN');
    $harness->setSetting('telegram_notify_conversions', '1');
    $pdo->exec("INSERT OR IGNORE INTO telegram_bot_chats (chat_id, username, first_name, notify_conversions, is_active) VALUES ('111', 't', 't', 1, 1)");
    // The digests go out on the first cron run after midnight: not what is tested here.
    $pdo->exec('UPDATE telegram_bot_chats SET notify_daily = 0, notify_weekly = 0, notify_monthly = 0');

    $cron = static function () use ($dir): void {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dir . '/telegram_poll_cron.php') . ' --once 2>&1');
    };
    $due = static fn() => $pdo->exec("UPDATE notify_outbox SET next_try_at = 0 WHERE state = 'pending'");
    $pending = static fn(): int => (int) $pdo->query("SELECT COUNT(*) FROM notify_outbox WHERE state = 'pending'")->fetchColumn();
    $ingest = static fn(array $lead) => $harness->postWithHeaders('/crm-ingest', json_encode($lead), ['Content-Type' => 'application/json']);
    $pb = static fn(string $q) => $harness->get("/{$key}/postback?subid={$clickId}&{$q}");

    // 1. QA lead: silent.
    $mode('ok');
    $ingest(['click_id' => $clickId, 'status' => 'lead', 'is_qa_test' => 1]);
    $cron();
    $check('QA lead → no alert', count($sent()) === 0);

    // 2. A lead through the CRM vault, then the network's postback about it.
    $ingest(['click_id' => $clickId, 'status' => 'lead', 'payout' => 10, 'network' => 'test']);
    $check('CRM lead is recorded', $harness->hasConversionForClick($clickId));
    $check('the visitor request itself sends nothing', count($sent()) === 0);
    $pb('status=lead&payout=10');
    $cron();
    $msgs = $sent();
    $check('CRM lead + same-status postback → exactly one alert', count($msgs) === 1);
    $check('the alert names the status', str_contains((string) ($msgs[0]['text'] ?? ''), 'lead'));
    $cron();
    $check('next cron tick repeats nothing', count($sent()) === 0);
    $ingest(['click_id' => $clickId, 'status' => 'lead', 'payout' => 10, 'network' => 'test']);
    $cron();
    $check('same lead submitted again → no second alert', count($sent()) === 0);

    // 3. Telegram is down: kept, retried, delivered once.
    $mode('down');
    $check('postback still answers 200 while Telegram is down', (int) $pb('status=sale&payout=10')['code'] === 200);
    $check('undelivered alert is queued', $pending() === 1);
    $due();
    $cron();
    $check('still down → stays queued', $pending() === 1);
    $mode('ok');
    $due();
    $cron();
    $cron();
    $check('Telegram is back → delivered once', count($sent()) === 1 && $pending() === 0);

    // 4. Rate limit: Telegram's own pause is respected.
    $mode('limit');
    $pb('status=deposit&payout=5&tid=t1');
    $wait = (int) $pdo->query("SELECT next_try_at - created_at FROM notify_outbox WHERE state = 'pending'")->fetchColumn();
    $check('429 waits as long as Telegram asked', $wait >= 299);

    // 5. After a day the message is given up.
    $pdo->exec("UPDATE notify_outbox SET created_at = created_at - 90000 WHERE state = 'pending'");
    $due();
    $cron();
    $check('given up after a day', $pending() === 0);

    // 6. A chat that blocked the bot is not retried.
    $mode('blocked');
    $pb('status=deposit&payout=5&tid=t2');
    $check('blocked bot → nothing queued', $pending() === 0);

    // 7. Broken Markdown falls back to plain text.
    $mode('markdown');
    $sent();
    $pdo->exec("UPDATE campaigns SET name = 'GR_test*1'");
    $pb('status=deposit&payout=5&tid=t3');
    $msgs = $sent();
    $check('unparsable Markdown → sent as plain text', count($msgs) === 1 && !isset($msgs[0]['parse_mode']));
    $check('plain text keeps the campaign name readable', str_contains((string) ($msgs[0]['text'] ?? ''), 'GR_test*1'));

    // 8. No bot token in the queue table.
    $check('the token is not stored in the queue', !str_contains(json_encode($pdo->query('SELECT * FROM notify_outbox')->fetchAll()), 'TESTTOKEN'));
} finally {
    $harness->stop();
    proc_terminate($stub);
    proc_close($stub);
    foreach (['stub.php', 'mode.txt', 'log.txt'] as $f) {
        @unlink($stubDir . '/' . $f);
    }
    @rmdir($stubDir);
}

echo $failures === 0 ? "PASS\n" : "FAILED: {$failures}\n";
exit($failures === 0 ? 0 : 1);
