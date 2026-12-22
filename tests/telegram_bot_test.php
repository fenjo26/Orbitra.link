<?php
// tests/telegram_bot_test.php
//
// The bot used to be a mute menu-less switch: the handler knew every command
// and seven languages, but Telegram never registered a quick-command menu, a
// bare /lang silently reset the chat to Russian, a bare /notify silently
// switched notifications OFF, nobody ever sent the daily summary the /daily
// toggle promised, and only two of the seven languages existed past the
// help text. This pins the interactive layer:
//
//   1. setMyCommands payloads — default menu + one per language, ten
//      commands, descriptions localized through botText().
//   2. /start greets with a one-tap language keyboard.
//   3. callback_query routing: lang:<code> switches language, camp:<id>
//      opens the campaign detail, notify/daily toggle their own column.
//   4. /lang and /notify /daily without arguments answer with the current
//      state instead of mutating it; a misspelled language is an error,
//      never a silent reset.
//   5. /campaigns carries one button per campaign; tapping it opens the
//      detail view.
//   6. notifyConversion respects the global switch, the per-chat switch,
//      and speaks the chat's language.
//   7. The daily summary sends exactly once per day, even when several
//      crons race the once-a-day claim.
//
// Run: php tests/telegram_bot_test.php

define('ORBITRA_TELEGRAM_NO_WEBHOOK', true);
define('ORBITRA_TELEGRAM_TEST_OUTBOX', true);

$testPassed = true;

function assertTrue($condition, $message) {
    global $testPassed;
    if (!$condition) {
        fwrite(STDERR, "FAILED: $message\n");
        $testPassed = false;
    } else {
        echo "✓ $message\n";
    }
    return $condition;
}

function assertEquals($expected, $actual, $message) {
    global $testPassed;
    if ($expected !== $actual) {
        fwrite(STDERR, "FAILED: $message\n");
        fwrite(STDERR, "  Expected: " . var_export($expected, true) . "\n");
        fwrite(STDERR, "  Actual:   " . var_export($actual, true) . "\n");
        $testPassed = false;
    } else {
        echo "✓ $message\n";
    }
    return $expected === $actual;
}

function assertContains($needle, $haystack, $message) {
    global $testPassed;
    if (strpos((string) $haystack, (string) $needle) === false) {
        fwrite(STDERR, "FAILED: $message\n");
        fwrite(STDERR, "  Expected to contain: " . var_export($needle, true) . "\n");
        $testPassed = false;
    } else {
        echo "✓ $message\n";
    }
}

function outboxReset() {
    $GLOBALS['orbitra_telegram_outbox'] = [];
}

function outboxMethods() {
    return array_map(fn($e) => $e['method'], $GLOBALS['orbitra_telegram_outbox'] ?? []);
}

function outboxLast($method) {
    for ($i = count($GLOBALS['orbitra_telegram_outbox'] ?? []) - 1; $i >= 0; $i--) {
        if ($GLOBALS['orbitra_telegram_outbox'][$i]['method'] === $method) {
            return $GLOBALS['orbitra_telegram_outbox'][$i]['params'];
        }
    }
    return null;
}

function msg(string $text, array $overrides = []): array {
    return array_merge([
        'message' => array_merge([
            'chat' => ['id' => '100'],
            'from' => ['username' => 'op', 'first_name' => 'Op'],
            'text' => $text,
        ], $overrides),
    ], $overrides);
}

function setChatFlag($pdo, string $chatId, string $column, $value): void {
    $pdo->prepare("UPDATE telegram_bot_chats SET {$column} = ? WHERE chat_id = ?")->execute([$value, $chatId]);
}

function chatFlag($pdo, string $chatId, string $column) {
    $stmt = $pdo->prepare("SELECT {$column} FROM telegram_bot_chats WHERE chat_id = ?");
    $stmt->execute([$chatId]);
    return $stmt->fetchColumn();
}

// --- Fixture: a private throwaway sqlite, no harness, no working DB ---------
$tmpDb = sys_get_temp_dir() . '/orbitra_telegram_test_' . getmypid() . '.sqlite';
@unlink($tmpDb);
$pdo = new PDO('sqlite:' . $tmpDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("
    CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT);
    CREATE TABLE telegram_bot_chats (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        chat_id TEXT NOT NULL UNIQUE,
        username TEXT, first_name TEXT,
        language TEXT DEFAULT 'ru',
        notify_conversions INTEGER DEFAULT 1,
        notify_daily INTEGER DEFAULT 1,
        notify_weekly INTEGER DEFAULT 0,
        notify_monthly INTEGER DEFAULT 0,
        notify_statuses TEXT NOT NULL DEFAULT '',
        is_active INTEGER DEFAULT 1,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE tg_digest_log (
        chat_id TEXT NOT NULL,
        period TEXT NOT NULL,
        period_key TEXT NOT NULL,
        sent_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (chat_id, period, period_key)
    );
    CREATE TABLE campaigns (id INTEGER PRIMARY KEY, name TEXT, alias TEXT, token TEXT, state TEXT, is_archived INTEGER DEFAULT 0);
    CREATE TABLE clicks (id INTEGER PRIMARY KEY, campaign_id INTEGER, ip TEXT, revenue REAL DEFAULT 0, cost REAL DEFAULT 0, is_conversion INTEGER DEFAULT 0, country TEXT, created_at TEXT, is_safe_page INTEGER DEFAULT 0);
    CREATE TABLE streams (id INTEGER PRIMARY KEY, campaign_id INTEGER, schema_type TEXT, schema_custom_json TEXT);
    CREATE TABLE conversions (id INTEGER PRIMARY KEY, click_id INTEGER, status TEXT, payout REAL DEFAULT 0, currency TEXT DEFAULT 'USD', created_at TEXT);
    CREATE TABLE traffic_sources (id INTEGER PRIMARY KEY, name TEXT, url TEXT, http_status TEXT, last_checked TEXT, status_message TEXT, is_archived INTEGER DEFAULT 0);
");

// CANARY + PDO preservation. Requiring telegram_bot.php pulls in config.php,
// which opens the working database into the same top-level $pdo variable —
// without the swap below this suite would silently run its fixture writes
// against the working DB. The canary proves the handle survived the require.
$pdo->exec("INSERT INTO settings (key, value) VALUES ('__fixture_canary', '1')");
$fixturePdo = $pdo;
require_once __DIR__ . '/../telegram_bot.php';
$pdo = $fixturePdo;
if ($pdo->query("SELECT value FROM settings WHERE key = '__fixture_canary'")->fetchColumn() !== '1') {
    fwrite(STDERR, "FATAL: fixture PDO was replaced during require — refusing to run against the working DB\n");
    exit(1);
}

// 1. Command menu payloads ---------------------------------------------------
$payloads = orbitraTelegramCommandPayloads();
assertEquals(10, count($payloads), 'setMyCommands payloads: default + 9 languages');
assertEquals(10, count($payloads['default']['commands']), 'menu carries all ten commands');
assertEquals('stats', $payloads['default']['commands'][0]['command'], 'stats is the first menu entry');
assertEquals('en', botText('en', 'cmd_stats') ? 'en' : '', 'en stats description resolves');
assertTrue($payloads['default']['commands'][0]['description'] !== $payloads['ru']['commands'][0]['description'],
    'menu descriptions are localized (ru ≠ en)');
assertEquals('ru', $payloads['ru']['language_code'], 'ru payload carries language_code');
assertTrue(!isset($payloads['default']['language_code']), 'default payload has no language_code');

outboxReset();
$results = orbitraTelegramRegisterCommands('TOKEN');
assertEquals(11, count(outboxMethods()), 'registration pushes 10 setMyCommands + 1 setChatMenuButton');
assertEquals('setMyCommands', outboxMethods()[0], 'all pushes are setMyCommands');
$menuBtn = outboxLast('setChatMenuButton');
assertTrue($menuBtn !== null && $menuBtn['menu_button']['type'] === 'commands',
    'menu button opens the quick-command list');

// 2. /start — welcome + language picker inline, then the pinned visual menu.
// A chat is admitted by the panel's one-time link code, never by being first.
outboxReset();
$pdo->exec("DELETE FROM telegram_bot_chats");
$pdo->exec("INSERT OR REPLACE INTO settings (key, value) VALUES ('telegram_link_code', 'LINKCODE1')");
$pdo->exec("INSERT OR REPLACE INTO settings (key, value) VALUES ('telegram_link_code_expires', '" . (time() + 600) . "')");
orbitraTelegramProcessUpdate($pdo, 'TOKEN', msg('/start LINKCODE1'));
$sends = array_values(array_filter($GLOBALS['orbitra_telegram_outbox'], fn($e) => $e['method'] === 'sendMessage'));
assertEquals(2, count($sends), '/start answers with welcome + pinned menu');
$startMsg = $sends[0]['params'];
assertContains('Orbitra', $startMsg['text'], '/start greets the operator');
$langButtons = 0;
foreach ($startMsg['reply_markup']['inline_keyboard'] as $row) {
    foreach ($row as $btn) {
        if (str_starts_with($btn['callback_data'], 'lang:')) $langButtons++;
    }
}
assertEquals(9, $langButtons, '/start keyboard offers all 9 languages');
assertEquals([3, 3, 3], array_map('count', $startMsg['reply_markup']['inline_keyboard']),
    'language picker is three even rows of three');

$menuMsg = $sends[1]['params'];
$replyKb = $menuMsg['reply_markup'];
assertTrue(($replyKb['is_persistent'] ?? false) === true, 'pinned menu is persistent');
assertTrue(($replyKb['resize_keyboard'] ?? false) === true, 'pinned menu resizes to compact rows');
$menuButtons = [];
foreach ($replyKb['keyboard'] as $row) {
    foreach ($row as $btn) {
        $menuButtons[] = $btn['text'];
    }
}
assertEquals(8, count($menuButtons), 'pinned menu carries 8 labeled buttons');
assertEquals('📊 Статистика', $menuButtons[0], 'menu labels are readable, not slash syntax');
assertTrue(botText('ru', 'kbd_hint') !== 'kbd_hint', 'kbd placeholder key is localized');
assertEquals('ru', chatFlag($pdo, '100', 'language'), 'new chat defaults to ru');

// A tap on a menu label arrives as that text: it must resolve to the command.
$pdo->exec("INSERT INTO clicks (campaign_id, ip, revenue, cost, is_conversion, country, created_at)
            VALUES (1, '9.9.9.9', 2.0, 0.5, 0, 'DE', datetime('now'))");
outboxReset();
orbitraTelegramProcessUpdate($pdo, 'TOKEN', msg('📊 Статистика'));
$tapped = outboxLast('sendMessage');
assertTrue($tapped !== null && strpos($tapped['text'], '❓') !== 0,
    'tapping a menu label routes to its command');
assertContains('Статистика', $tapped['text'], 'label tap runs the stats command');

// 3. /lang — bare, invalid, callback ------------------------------------------
outboxReset();
orbitraTelegramProcessUpdate($pdo, 'TOKEN', msg('/lang'));
$last = end($GLOBALS['orbitra_telegram_outbox']);
assertTrue($last && $last['method'] === 'sendMessage' && isset($last['params']['reply_markup']),
    'bare /lang shows the picker instead of touching state');
assertEquals('ru', chatFlag($pdo, '100', 'language'), 'bare /lang leaves language alone');

outboxReset();
orbitraTelegramProcessUpdate($pdo, 'TOKEN', msg('/lang qq'));
$langMsg = outboxLast('sendMessage');
assertContains('qq', $langMsg['text'], 'invalid /lang names the bad argument');
assertContains('ru, en, uk, es, zh, fr, de', $langMsg['text'], 'invalid /lang lists valid codes');
assertEquals('ru', chatFlag($pdo, '100', 'language'), 'invalid /lang never silently resets to ru');

outboxReset();
orbitraTelegramProcessUpdate($pdo, 'TOKEN', ['callback_query' => [
    'id' => 'cb1', 'data' => 'lang:de',
    'from' => ['username' => 'op'],
    'message' => ['chat' => ['id' => '100']],
]]);
assertTrue(in_array('answerCallbackQuery', outboxMethods(), true), 'language tap answers the callback query');
assertEquals('de', chatFlag($pdo, '100', 'language'), 'lang:de callback switches language');
assertContains('Neue Conversion', botText('de', 'new_conversion') ?: '', 'de templates exist for later checks');

// 4. /notify and /daily — bare is read-only, on/off set, button toggles -------
// The lang:de test above switched the chat to German; the /notify wording
// assertions below are pinned to the Russian strings, so switch back first.
setChatFlag($pdo, '100', 'language', 'ru');
outboxReset();
setChatFlag($pdo, '100', 'notify_conversions', 1);
orbitraTelegramProcessUpdate($pdo, 'TOKEN', msg('/notify'));
assertContains('включены', outboxLast('sendMessage')['text'], 'bare /notify reports the enabled state (ru)');
assertEquals(1, chatFlag($pdo, '100', 'notify_conversions'), 'bare /notify changes nothing');

outboxReset();
orbitraTelegramProcessUpdate($pdo, 'TOKEN', msg('/notify off'));
assertEquals(0, chatFlag($pdo, '100', 'notify_conversions'), '/notify off disables');
assertContains('отключены', outboxLast('sendMessage')['text'], '/notify off confirms in Russian');

outboxReset();
orbitraTelegramProcessUpdate($pdo, 'TOKEN', msg('/notify nonsense'));
assertEquals(0, chatFlag($pdo, '100', 'notify_conversions'), 'unknown /notify argument changes nothing');

outboxReset();
orbitraTelegramProcessUpdate($pdo, 'TOKEN', ['callback_query' => [
    'id' => 'cb2', 'data' => 'notify', 'from' => [],
    'message' => ['chat' => ['id' => '100']],
]]);
assertEquals(1, chatFlag($pdo, '100', 'notify_conversions'), 'notify button toggles off→on');

setChatFlag($pdo, '100', 'notify_daily', 0);
outboxReset();
orbitraTelegramProcessUpdate($pdo, 'TOKEN', msg('/daily'));
assertContains('отключена', outboxLast('sendMessage')['text'], 'bare /daily reports the disabled state');
assertEquals(0, chatFlag($pdo, '100', 'notify_daily'), 'bare /daily changes nothing');

// 4b. /weekly and /monthly — same shape as /daily, their own columns --------
outboxReset();
orbitraTelegramProcessUpdate($pdo, 'TOKEN', msg('/weekly on'));
assertEquals(1, chatFlag($pdo, '100', 'notify_weekly'), '/weekly on enables');
assertContains('включена', outboxLast('sendMessage')['text'], '/weekly on confirms in Russian');

outboxReset();
orbitraTelegramProcessUpdate($pdo, 'TOKEN', msg('/monthly'));
assertContains('отключена', outboxLast('sendMessage')['text'], 'bare /monthly reports the disabled state');
assertEquals(0, chatFlag($pdo, '100', 'notify_monthly'), 'bare /monthly changes nothing');

outboxReset();
orbitraTelegramProcessUpdate($pdo, 'TOKEN', ['callback_query' => [
    'id' => 'cb4', 'data' => 'monthly', 'from' => [],
    'message' => ['chat' => ['id' => '100']],
]]);
assertEquals(1, chatFlag($pdo, '100', 'notify_monthly'), 'monthly button toggles off→on');

// 4c. Weekly/monthly digests — gate, send, once-per-window -------------------
require_once __DIR__ . '/../telegram_notify.php';
// Pinned clock (UTC, no admin user here → PHP default zone). A Monday/1st
// digest summarises the last COMPLETE week/month; clicks of the new period
// must stay out of it.
$sentCount = static fn (): int => count(array_filter($GLOBALS['orbitra_telegram_outbox'], fn($e) => $e['method'] === 'sendMessage'));
$utcZ = new DateTimeZone(date_default_timezone_get());
$mon = (new DateTimeImmutable('monday this week', $utcZ))->setTime(12, 0);
$fmt = static fn (DateTimeImmutable $d): string => $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
$pdo->exec("INSERT INTO clicks (campaign_id, ip, revenue, cost, is_conversion, country, created_at)
            VALUES (11, '5.6.7.8', 90.0, 30.0, 1, 'GR', '" . $fmt($mon->modify('-3 days')) . "')");
$pdo->exec("INSERT INTO clicks (campaign_id, ip, revenue, cost, is_conversion, country, created_at)
            VALUES (11, '5.6.7.9', 700.0, 0, 1, 'GR', '" . $fmt($mon->setTime(1, 0)) . "')");
$pdo->exec("INSERT INTO settings (key, value) VALUES ('telegram_bot_token', 'TOKEN')");
$pdo->exec("INSERT INTO settings (key, value) VALUES ('telegram_weekly_time', '21:00')");
setChatFlag($pdo, '100', 'notify_weekly', 1);
outboxReset();
orbitraTelegramMaybeSendPeriodic($pdo, 'weekly', $mon->getTimestamp());
assertEquals(0, $sentCount(), 'weekly digest waits for its time on Monday');

outboxReset();
orbitraTelegramMaybeSendPeriodic($pdo, 'weekly', $mon->setTime(21, 30)->getTimestamp());
$weeklyMsg = outboxLast('sendMessage');
assertContains('Итоги недели', $weeklyMsg['text'] ?? '', 'weekly digest sends on Monday after its time');
$w = AdminPushNotify::digestWindow('weekly', $mon->getTimestamp(), date_default_timezone_get());
$wstats = AdminPushNotify::windowStats($pdo, $w['from'], $w['to']);
assertEquals(90.0, (float)$wstats['revenue'], 'the weekly window is last week only (the new week\'s 700 stays out)');
assertContains('90.00', $weeklyMsg['text'] ?? '', 'weekly digest carries last week\'s revenue');
assertContains('$90.00', $weeklyMsg['text'] ?? '', 'weekly digest prints dollars while the tracker is in USD');
assertContains($w['label'], $weeklyMsg['text'] ?? '', 'weekly digest names its dates');

outboxReset();
orbitraTelegramMaybeSendPeriodic($pdo, 'weekly', $mon->modify('+2 days')->getTimestamp());
assertEquals(0, $sentCount(), 'weekly digest does not repeat inside the same week (marker)');

$pdo->exec("DELETE FROM tg_digest_log");
outboxReset();
orbitraTelegramMaybeSendPeriodic($pdo, 'weekly', $mon->modify('+2 days')->setTime(8, 0)->getTimestamp());
assertContains('Итоги недели', outboxLast('sendMessage')['text'] ?? '', 'a missed Monday catches up later in the week');

$first = (new DateTimeImmutable('first day of this month', $utcZ))->setTime(12, 0);
$pdo->exec("INSERT INTO clicks (campaign_id, ip, revenue, cost, is_conversion, country, created_at)
            VALUES (11, '5.6.7.10', 55.0, 0, 1, 'GR', '" . $fmt($first->modify('-5 days')) . "')");
$pdo->exec("INSERT INTO settings (key, value) VALUES ('telegram_monthly_time', '21:00')");
setChatFlag($pdo, '100', 'notify_monthly', 1);
outboxReset();
orbitraTelegramMaybeSendPeriodic($pdo, 'monthly', $first->getTimestamp());
assertEquals(0, $sentCount(), 'monthly digest waits for its time on the 1st');

outboxReset();
orbitraTelegramMaybeSendPeriodic($pdo, 'monthly', $first->setTime(22, 0)->getTimestamp());
$monthlyMsg = outboxLast('sendMessage');
assertContains('Итоги месяца', $monthlyMsg['text'] ?? '', 'monthly digest sends on the 1st after its time');
assertContains($first->modify('first day of previous month')->format('m.Y'), $monthlyMsg['text'] ?? '', 'monthly digest is about the previous month');
setChatFlag($pdo, '100', 'notify_weekly', 0);
setChatFlag($pdo, '100', 'notify_monthly', 0);

// 5. /campaigns with buttons, camp: callback, /campaign detail -----------------
// The name carries a Markdown metacharacter on purpose: legacy Markdown must
// never let an operator's campaign name eat the message's own *bold* markers.
$pdo->exec("INSERT INTO campaigns (id, name, alias, state) VALUES (11, 'Pocket_Final', 'pock', 'active')");
$pdo->exec("INSERT INTO campaigns (id, name, alias, state) VALUES (12, 'Archived One', 'arch', 'active')");
$pdo->exec("UPDATE campaigns SET is_archived = 1 WHERE id = 12");
$pdo->exec("INSERT INTO clicks (campaign_id, ip, revenue, cost, is_conversion, country, created_at)
            VALUES (11, '1.2.3.4', 4.5, 1.0, 1, 'DE', datetime('now'))");

outboxReset();
orbitraTelegramProcessUpdate($pdo, 'TOKEN', msg('/campaigns'));
$campsMsg = outboxLast('sendMessage');
assertContains('Pocket\\_Final', $campsMsg['text'], '/campaigns escapes Markdown in campaign names');
assertContains('Pocket_Final', $campsMsg['reply_markup']['inline_keyboard'][0][0]['text'],
    'button labels stay plain text (no escaping needed)');
assertTrue(strpos($campsMsg['text'], 'Archived One') === false, '/campaigns hides archived campaigns');
$campCallbacks = [];
foreach ($campsMsg['reply_markup']['inline_keyboard'] as $row) {
    foreach ($row as $btn) {
        if (str_starts_with($btn['callback_data'], 'camp:')) $campCallbacks[] = $btn['callback_data'];
    }
}
assertEquals(['camp:11'], $campCallbacks, 'one button per listed campaign');

outboxReset();
orbitraTelegramProcessUpdate($pdo, 'TOKEN', ['callback_query' => [
    'id' => 'cb3', 'data' => 'camp:11', 'from' => [],
    'message' => ['chat' => ['id' => '100']],
]]);
assertContains('Pocket\\_Final', outboxLast('sendMessage')['text'], 'camp: button opens the detail view');

outboxReset();
orbitraTelegramProcessUpdate($pdo, 'TOKEN', msg('/campaign 999'));
assertContains('❌', outboxLast('sendMessage')['text'], 'unknown /campaign ID answers with the not-found text');

// 6. /stats — today with data, and the empty case ------------------------------
outboxReset();
orbitraTelegramProcessUpdate($pdo, 'TOKEN', msg('/stats today'));
assertContains('📊', outboxLast('sendMessage')['text'], '/stats today answers with the stats block');
outboxReset();
orbitraTelegramProcessUpdate($pdo, 'TOKEN', msg('/stats'));
$statsUsd = outboxLast('sendMessage')['text'];
assertContains('📊', $statsUsd, 'bare /stats falls back to today');

// 6b. Money is in the tracker's currency. The bot used to print a hard-coded
// dollar on every install; without a currency setting the tracker is in USD.
// Signs only: the "today" total depends on the weekday the suite runs on.
assertContains('$', $statsUsd, 'with the default currency /stats prints dollars');
assertTrue(strpos($statsUsd, '₽') === false, 'the default currency is no ruble');
$pdo->exec("INSERT OR REPLACE INTO settings (key, value) VALUES ('currency', 'RUB')");
outboxReset();
orbitraTelegramProcessUpdate($pdo, 'TOKEN', msg('/stats today'));
$statsRub = outboxLast('sendMessage')['text'];
assertContains('₽', $statsRub, 'with the tracker in RUB /stats prints rubles');
assertTrue(strpos($statsRub, '$') === false, 'no dollar sign is left in /stats when the tracker is in RUB');

outboxReset();
orbitraTelegramProcessUpdate($pdo, 'TOKEN', msg('/campaigns'));
$campsRub = outboxLast('sendMessage')['text'];
assertContains('₽', $campsRub, '/campaigns shows revenue in the tracker currency');
assertTrue(strpos($campsRub, '$') === false, 'no dollar sign is left in /campaigns when the tracker is in RUB');

// A conversion is stored with the currency of its own payout: that is the
// sign its line gets, whatever the tracker's currency is.
$pdo->exec("INSERT INTO conversions (click_id, status, payout, currency, created_at)
            VALUES (11, 'lead', 12.5, 'EUR', datetime('now')), (11, 'sale', 3.0, 'USD', datetime('now'))");
outboxReset();
orbitraTelegramProcessUpdate($pdo, 'TOKEN', msg('/conversions'));
$convList = outboxLast('sendMessage')['text'];
assertContains('€12.50', $convList, '/conversions shows a payout in its own currency, not the tracker\'s');
assertContains('$3.00', $convList, '/conversions keeps a USD payout in dollars');

// 7. notifyConversion — global gate, per-chat gate, chat language --------------
require_once __DIR__ . '/../telegram_notify.php';
$pdo->exec("INSERT INTO clicks (id, campaign_id, ip, revenue, cost, is_conversion, country, created_at)
            VALUES (501, 11, '5.6.7.8', 7.5, 1.0, 1, 'BR', datetime('now'))");
$pdo->exec("INSERT OR REPLACE INTO settings (key, value) VALUES ('telegram_bot_token', 'TOKEN')");
$pdo->exec("INSERT OR REPLACE INTO settings (key, value) VALUES ('telegram_notify_conversions', '0')");

outboxReset();
notifyConversion($pdo, 501, 'lead', 7.5, 11, 'USD');
assertEquals([], outboxMethods(), 'global notifications switch off → nothing sent');

$pdo->exec("UPDATE settings SET value = '1' WHERE key = 'telegram_notify_conversions'");
setChatFlag($pdo, '100', 'notify_conversions', 0);
outboxReset();
notifyConversion($pdo, 501, 'lead', 7.5, 11, 'USD');
assertEquals([], outboxMethods(), 'chat opted out → nothing sent');

setChatFlag($pdo, '100', 'notify_conversions', 1);
setChatFlag($pdo, '100', 'language', 'de');
outboxReset();
notifyConversion($pdo, 501, 'lead', 7.5, 11, 'USD');
$convMsg = outboxLast('sendMessage');
assertTrue($convMsg !== null, 'subscribed chat receives the conversion push');
assertContains('🇧🇷', $convMsg['text'], 'conversion push carries the country flag');

// 7a. Per-chat status filter (notify_statuses): set from /notify's buttons,
// grouped like the channel rules ('hold' covers 'lead').
setChatFlag($pdo, '100', 'language', 'ru');
outboxReset();
orbitraTelegramProcessUpdate($pdo, 'TOKEN', msg('/notify'));
$notifyView = outboxLast('sendMessage');
assertContains('Статусы: *все*', $notifyView['text'], 'bare /notify shows the status filter (all by default)');
$cbData = array_merge(...array_map(fn($row) => array_column($row, 'callback_data'), $notifyView['reply_markup']['inline_keyboard']));
assertTrue(in_array('nst:hold', $cbData, true) && in_array('nst:all', $cbData, true), '/notify offers status buttons and "all"');

assertTrue(substr_count(json_encode($notifyView['reply_markup'], JSON_UNESCAPED_UNICODE), '✅') === 7, 'no filter: every status (and "all") is marked as arriving');
$tapStatus = static function (string $key) use ($pdo): void {
    orbitraTelegramProcessUpdate($pdo, 'TOKEN', ['callback_query' => [
        'id' => 'cbst_' . $key . random_int(1, 1000000), 'data' => 'nst:' . $key, 'from' => ['username' => 'op'],
        'message' => ['chat' => ['id' => '100'], 'message_id' => 77],
    ]]);
};
$arrives = static function (string $status) use ($pdo): bool {
    outboxReset();
    notifyConversion($pdo, 501, $status, 7.5, 11, 'USD');
    return outboxLast('sendMessage') !== null;
};

// The report: everything arrived, trash was switched off, the next lead was silent.
outboxReset();
$tapStatus('trash');
assertEquals('sale,deposit,registration,hold,rejected', chatFlag($pdo, '100', 'notify_statuses'), 'the first tap switches that status off and keeps the rest');
$edited = outboxLast('editMessageText');
assertTrue($edited !== null && (int) $edited['message_id'] === 77, 'the status tap redraws the same message');
$marks = json_encode($edited['reply_markup'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
assertContains('✅ Лид / холд', $marks, 'the lead is still marked');
assertContains('▫️ Треш', $marks, 'trash is unmarked');
assertTrue($arrives('lead') && $arrives('sale') && !$arrives('trash'), 'leads and sales arrive, trash does not');

$tapStatus('trash');
assertEquals('', chatFlag($pdo, '100', 'notify_statuses'), 'switching the last missing status on clears the filter');
foreach (['sale', 'deposit', 'registration', 'rejected', 'trash'] as $offKey) {
    $tapStatus($offKey);
}
assertEquals('hold', chatFlag($pdo, '100', 'notify_statuses'), 'leads only');
assertTrue($arrives('lead') && !$arrives('sale') && !$arrives('trash'), 'leads-only chat gets new leads and nothing else');
$tapStatus('hold');
assertEquals('hold', chatFlag($pdo, '100', 'notify_statuses'), 'the last status cannot be switched off (empty would mean all)');
orbitraTelegramProcessUpdate($pdo, 'TOKEN', ['callback_query' => [
    'id' => 'cbst4', 'data' => 'nst:all', 'from' => ['username' => 'op'],
    'message' => ['chat' => ['id' => '100'], 'message_id' => 77],
]]);
assertEquals('', chatFlag($pdo, '100', 'notify_statuses'), 'nst:all clears the filter');
orbitraTelegramProcessUpdate($pdo, 'TOKEN', ['callback_query' => [
    'id' => 'cbst5', 'data' => 'nst:bogus', 'from' => ['username' => 'op'],
    'message' => ['chat' => ['id' => '100'], 'message_id' => 77],
]]);
assertEquals('', chatFlag($pdo, '100', 'notify_statuses'), 'an unknown status key is ignored');
outboxReset();
notifyConversion($pdo, 501, 'sale', 7.5, 11, 'USD');
assertTrue(outboxLast('sendMessage') !== null, 'no filter → a sale arrives again');
setChatFlag($pdo, '100', 'language', 'de');

// 7b. The clock the bot prints is the panel's (#24). postback.php, the crons
// and the bot never set PHP's timezone, so a bare date() on those paths is the
// server's clock — UTC on a stock install — whatever the panel is set to. The
// panel's clock is the first admin's profile timezone.
$pdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT UNIQUE, password TEXT, role TEXT, timezone TEXT)");
$pdo->exec("INSERT INTO users (username, password, role, timezone) VALUES ('clock_admin', 'x', 'admin', 'Asia/Kathmandu')");
$serverTz = date_default_timezone_get();
date_default_timezone_set('UTC'); // the server of the report
// +05:45: its "H:i" is never equal to UTC's, so the server clock cannot pass for it.
$onClock = static function (string $zone, int $ts, string $format = 'H:i:s'): string {
    return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone($zone))->format($format);
};
$mentions = static function (string $text, array $candidates): bool {
    foreach ($candidates as $candidate) {
        if ($candidate !== '' && strpos($text, $candidate) !== false) {
            return true;
        }
    }
    return false;
};

outboxReset();
$t0 = time();
notifyConversion($pdo, 501, 'lead', 7.5, 11, 'USD');
$t1 = time();
$convClockText = (string) (outboxLast('sendMessage')['text'] ?? '');
assertTrue($mentions($convClockText, [$onClock('Asia/Kathmandu', $t0), $onClock('Asia/Kathmandu', $t1)]),
    'conversion push prints the panel\'s time');
assertTrue(!$mentions($convClockText, [$onClock('UTC', $t0), $onClock('UTC', $t1)]),
    'conversion push no longer prints the server\'s (UTC) time');

// Stored UTC times, listed on the panel's clock: 23:30 and 00:05 UTC are 05:15 and 05:50 in Kathmandu.
$pdo->exec("INSERT INTO conversions (click_id, status, payout, currency, created_at)
            VALUES (12, 'sale', 1.0, 'USD', '2026-01-15 23:30:00'), (13, 'lead', 2.0, 'USD', '2026-01-16 00:05:00')");
outboxReset();
orbitraTelegramProcessUpdate($pdo, 'TOKEN', msg('/conversions'));
$convClockList = (string) (outboxLast('sendMessage')['text'] ?? '');
assertTrue($mentions($convClockList, ['05:15']) && $mentions($convClockList, ['05:50']),
    '/conversions lists each conversion at its panel time');
assertTrue(!$mentions($convClockList, ['23:30', '00:05']), '/conversions no longer lists the stored UTC time');
$pdo->exec("DELETE FROM conversions WHERE click_id IN (12, 13)");

$pdo->exec("INSERT INTO traffic_sources (name, url, http_status, last_checked)
            VALUES ('Clock source', 'https://example.com', '200', '2026-01-15 23:30:00')");
outboxReset();
orbitraTelegramProcessUpdate($pdo, 'TOKEN', msg('/sources'));
$sourcesClock = (string) (outboxLast('sendMessage')['text'] ?? '');
assertTrue($mentions($sourcesClock, ['05:15']) && !$mentions($sourcesClock, ['23:30']),
    '/sources shows the check time on the panel clock');
$pdo->exec("DELETE FROM traffic_sources WHERE name = 'Clock source'");

// 7c. "Today" is the panel's day (#24). The stored times are UTC, and the
// day commands counted them on the server's clock: for a Moscow panel on a
// UTC server "today" started at 03:00. Pinned clock: 23:30 UTC on the 29th,
// which is 02:30 on the 30th in Moscow.
$pdo->exec("UPDATE users SET timezone = 'Europe/Moscow' WHERE username = 'clock_admin'");
$pinned = (new DateTimeImmutable('2026-11-29 23:30:00', new DateTimeZone('UTC')))->getTimestamp();
$pdo->exec("DELETE FROM clicks");
$pdo->exec("INSERT OR IGNORE INTO campaigns (id, name, alias) VALUES (11, 'Clock campaign', 'clock')");
$pdo->exec("INSERT INTO clicks (id, campaign_id, ip, revenue, is_conversion, created_at) VALUES
    (601, 11, '5.6.7.1', 10, 0, '2026-11-29 22:30:00'),
    (602, 11, '5.6.7.2', 20, 1, '2026-11-29 20:30:00'),
    (603, 11, '5.6.7.3', 40, 0, '2026-11-28 10:00:00')");
// 601 is 01:30 on the 30th in Moscow (today there), 602 is 23:30 on the 29th
// (yesterday there, today on a UTC clock), 603 is two days ago.
$reply = static function (callable $command): string {
    outboxReset();
    $command();
    return trim(preg_replace('/\s+/', ' ', (string) (outboxLast('sendMessage')['text'] ?? '')));
};
$says = static function (string $text, string ...$needles): bool {
    foreach ($needles as $needle) {
        if (strpos($text, $needle) === false) {
            return false;
        }
    }
    return true;
};
$stats = static fn (string $period): string => $reply(fn () => handleStats($pdo, 'TOKEN', '100', 'en', $period, $pinned));

$today = $stats('today');
assertTrue($says($today, 'Clicks: *1*', '10.00'), '/stats today counts the panel\'s day (got ' . $today . ')');
$yesterday = $stats('yesterday');
assertTrue($says($yesterday, 'Clicks: *1*', '20.00'), '/stats yesterday is the panel\'s yesterday (got ' . $yesterday . ')');
$week = $stats('7d');
assertTrue($says($week, 'Clicks: *3*'), '/stats 7d covers the last seven panel days (got ' . $week . ')');
$month = $stats('30d');
assertTrue($says($month, 'Clicks: *3*'), '/stats 30d covers the last thirty panel days (got ' . $month . ')');
$campaigns = $reply(fn () => handleCampaigns($pdo, 'TOKEN', '100', 'en', $pinned));
assertTrue($says($campaigns, '👆 1 | 🎯 0 | ', '10.00'), '/campaigns shows today\'s numbers on the panel\'s day (got ' . $campaigns . ')');
$detail = $reply(fn () => handleCampaignDetail($pdo, 'TOKEN', '100', 'en', '11', $pinned));
assertTrue($says($detail, 'Clicks: *1*'), 'the campaign detail counts the panel\'s day (got ' . $detail . ')');
$top = $reply(fn () => handleTop($pdo, 'TOKEN', '100', 'en', $pinned));
assertTrue($says($top, '| 👆 1'), '/top ranks today\'s campaigns on the panel\'s day (got ' . $top . ')');

// Back to the server clock for the sections below: with no users table the
// panel's timezone falls back to PHP's default.
date_default_timezone_set($serverTz);
$pdo->exec("DROP TABLE users");

// 8. Daily summary — due gate, exactly-once claim ------------------------------
setChatFlag($pdo, '100', 'language', 'ru');
$pdo->exec("INSERT OR REPLACE INTO settings (key, value) VALUES ('telegram_daily_time', '00:00')");
$pdo->exec("INSERT OR REPLACE INTO settings (key, value) VALUES ('telegram_daily_last_sent', '')");
setChatFlag($pdo, '100', 'notify_daily', 1);

outboxReset();
orbitraTelegramMaybeSendDaily($pdo);
assertTrue(in_array('sendMessage', outboxMethods(), true), 'daily summary sends when due');
assertContains('Ежедневная сводка', outboxLast('sendMessage')['text'], 'summary is in the chat language');
$dailyText = outboxLast('sendMessage')['text'];
assertContains('₽', $dailyText, 'the daily summary shows money in the tracker currency (RUB since section 6b)');
assertTrue(strpos($dailyText, '$') === false, 'no dollar sign is left in the daily summary when the tracker is in RUB');
$claimed = $pdo->query("SELECT value FROM settings WHERE key = 'telegram_daily_last_sent'")->fetchColumn();
assertEquals(date('Y-m-d'), $claimed, 'summary claim recorded for today');

outboxReset();
orbitraTelegramMaybeSendDaily($pdo);
assertEquals([], outboxMethods(), 'second call the same day sends nothing');

$pdo->exec("UPDATE settings SET value = '23:59' WHERE key = 'telegram_daily_time'");
$pdo->exec("UPDATE settings SET value = '" . date('Y-m-d', strtotime('-1 day')) . "' WHERE key = 'telegram_daily_last_sent'");
outboxReset();
orbitraTelegramMaybeSendDaily($pdo);
assertEquals([], outboxMethods(), 'before the configured time nothing sends');

setChatFlag($pdo, '100', 'notify_daily', 0);
$pdo->exec("UPDATE settings SET value = '00:00' WHERE key = 'telegram_daily_time'");
outboxReset();
orbitraTelegramMaybeSendDaily($pdo);
assertEquals([], outboxMethods(), 'no subscribed chats → no summary and no day claim');

// Allowlist (audit #5) ----------------------------------------------------------
$stranger = static fn(string $text, string $id = '777') => msg($text, ['message' => [
    'message_id' => 1, 'chat' => ['id' => $id], 'from' => ['username' => 'stranger', 'first_name' => 'S'], 'text' => $text,
]]);
$isChat = static function (string $id) use ($pdo): bool {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM telegram_bot_chats WHERE chat_id = ?');
    $stmt->execute([$id]);
    return (int) $stmt->fetchColumn() === 1;
};
$setCode = static function (string $code, int $ttl) use ($pdo): void {
    $pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('telegram_link_code', ?)")->execute([$code]);
    $pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('telegram_link_code_expires', ?)")->execute([(string) (time() + $ttl)]);
};

outboxReset();
orbitraTelegramProcessUpdate($pdo, 'TOKEN', $stranger('/stats'));
assertTrue(!$isChat('777'), 'unknown chat is not registered');
assertEquals(['sendMessage'], outboxMethods(), 'unknown chat only gets the refusal');
assertContains('/start', outboxLast('sendMessage')['text'], 'refusal explains how to connect');

$pdo->exec("DELETE FROM telegram_bot_chats");
$pdo->exec("DELETE FROM settings WHERE key IN ('telegram_chat_policy', 'telegram_link_code', 'telegram_link_code_expires')");
orbitraTelegramProcessUpdate($pdo, 'TOKEN', $stranger('/start'));
assertTrue(!$isChat('777'), 'empty table: the first chat to write is NOT made the owner');

$setCode('GOODCODE', 600);
orbitraTelegramProcessUpdate($pdo, 'TOKEN', $stranger('/start WRONGCODE'));
assertTrue(!$isChat('777'), 'wrong code is refused');
$setCode('OLDCODE1', -5);
orbitraTelegramProcessUpdate($pdo, 'TOKEN', $stranger('/start OLDCODE1'));
assertTrue(!$isChat('777'), 'expired code is refused');
$setCode('GOODCODE', 600);
outboxReset();
orbitraTelegramProcessUpdate($pdo, 'TOKEN', $stranger('/start goodcode'));
assertTrue($isChat('777'), 'valid code (case-insensitive) admits the chat');
assertContains('Orbitra', outboxLast('sendMessage') ? $GLOBALS['orbitra_telegram_outbox'][0]['params']['text'] : '', 'admitted chat gets the welcome');
orbitraTelegramProcessUpdate($pdo, 'TOKEN', $stranger('/start GOODCODE', '778'));
assertTrue(!$isChat('778'), 'a code works once');
assertEquals('restricted', $pdo->query("SELECT value FROM settings WHERE key = 'telegram_chat_policy'")->fetchColumn(), 'policy recorded as restricted');

// Cleanup
@unlink($tmpDb);
echo $testPassed ? "\nALL TESTS PASSED\n" : "\nSOME TESTS FAILED\n";
exit($testPassed ? 0 : 1);
