<?php
/**
 * Every time the panel prints comes in the request's timezone (#24).
 *
 * The reports always shifted their dates in SQL. The plain lists handed out
 * the stored UTC string and the components printed it as it was, so every
 * panel outside UTC read its domains, leads, users, alert logs and worker
 * stamps hours off. The same mix broke two checks that compare a stored time
 * with "now": a healthy Telegram poller read as stale east of UTC, and the ad
 * status cache never counted as fresh.
 *
 * HTTP-level through the production router on a real schema: one row per
 * list, all stamped 23:30 UTC on 2026-11-15, read in New York (18:30 the same
 * day) and — with no picker timezone — in the signed-in user's own zone
 * (Kathmandu, 05:15 on the 16th). The stored value must ride along as
 * <column>_utc, the click log's contract.
 *
 * Usage: php tests/panel_timezone_test.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/lib/http.php';

$failures = 0;
function check(bool $condition, string $label): void
{
    global $failures;
    echo ($condition ? 'PASS: ' : 'FAIL: ') . $label . "\n";
    if (!$condition) {
        $failures++;
    }
}

$harness = new OrbitraTestHarness(dirname(__DIR__));
$harness->useProductionRouter();
$harness->start();
try {
    $pdo = $harness->getPdo();

    // The aggregator actions load their engines on every call; the harness
    // copies only the panel's core, so without them the request dies empty.
    $work = (string) $harness->getWorkingDir();
    @mkdir($work . '/aggregator_engines', 0777, true);
    foreach (glob(dirname(__DIR__) . '/aggregator_engines/*.php') ?: [] as $engine) {
        copy($engine, $work . '/aggregator_engines/' . basename($engine));
    }

    // The signed-in user: an admin on +05:45, a zone whose clock is never
    // equal to UTC's, so the server clock cannot pass for the panel's.
    $pdo->prepare('INSERT INTO users (username, password, role, timezone) VALUES (?, ?, ?, ?)')
        ->execute(['tz_admin', password_hash('x', PASSWORD_DEFAULT), 'admin', 'Asia/Kathmandu']);
    $adminId = (int) $pdo->lastInsertId();
    $key = 'test_key_' . bin2hex(random_bytes(8));
    $pdo->prepare('INSERT INTO user_api_keys (user_id, api_key, key_name, permissions) VALUES (?, ?, ?, ?)')
        ->execute([$adminId, $key, 'tz', 'full']);
    $auth = ['Authorization: Bearer ' . $key];

    $call = static function (string $path, string $tz = 'America/New_York') use ($harness, $auth): array {
        if ($tz !== '') {
            $path .= (strpos($path, '?') === false ? '?' : '&') . 'timezone=' . rawurlencode($tz);
        }
        $json = json_decode((string) $harness->getWithHeaders($path, $auth)['body'], true);
        return is_array($json) ? $json : [];
    };
    $setSetting = static function (string $k, string $v) use ($pdo): void {
        $pdo->prepare("INSERT INTO settings (key, value, updated_at) VALUES (?, ?, datetime('now'))
                       ON CONFLICT(key) DO UPDATE SET value = excluded.value")->execute([$k, $v]);
    };
    $seed = static function (string $table, string $columns, array $values) use ($pdo): int {
        $pdo->prepare("INSERT INTO {$table} ({$columns}) VALUES (" . implode(', ', array_fill(0, count($values), '?')) . ')')
            ->execute($values);
        return (int) $pdo->lastInsertId();
    };

    $utc = '2026-11-15 23:30:00';
    $newYork = '2026-11-15 18:30:00';
    $kathmandu = '2026-11-16 05:15:00';

    $pdo->prepare('UPDATE users SET last_login = ? WHERE id = ?')->execute([$utc, $adminId]);
    $seed('domains', 'name, created_at', ['tz-test.example', $utc]);
    $sourceId = $seed('traffic_sources', 'name, last_checked, created_at', ['TZ source', $utc, $utc]);
    $seed('backorder_domains', 'name, last_checked_at, created_at', ['tz-back.example', $utc, $utc]);
    $campaignId = $seed('campaigns', 'name, alias, created_at', ['TZ campaign', 'tz-camp', $utc]);
    $seed('zone_blocks', 'campaign_id, connection_id, zone_id, action, created_at', [$campaignId, 0, '12345', 'block', $utc]);
    $ruleId = $seed('tg_notify_rules', 'chat_id, name, created_at', ['-100123', 'TZ rule', $utc]);
    $seed('tg_notify_log', 'rule_id, click_id, status, ok, created_at', [$ruleId, 'tz-click', 'sale', 1, $utc]);
    $seed('crm_leads', 'click_id, raw_phone, clean_phone, created_at', ['tz-lead', '+79990001100', '+79990001100', $utc]);
    $seed('aggregator_sync_logs', 'connection_id, status, created_at', [0, 'ok', $utc]);
    $seed('comment_log', 'created_at', [$utc]);
    $seed('push_messages', 'created_at', [$utc]);
    $seed('admin_push_subs', 'user_id, endpoint, p256dh, auth, created_at, last_seen',
        [$adminId, 'https://fcm.example/tz', 'BKey', 'AKey', $utc, $utc]);
    $seed('push_subscriptions', 'endpoint, p256dh, auth, created_at, last_seen_at',
        ['https://fcm.example/sub', 'BKey', 'AKey', $utc, $utc]);

    $rowOf = static function (array $rows, string $key, $value): ?array {
        foreach ($rows as $row) {
            if (is_array($row) && ($row[$key] ?? null) == $value) {
                return $row;
            }
        }
        return null;
    };
    $expectTime = static function (string $label, ?array $row, string $column, string $expected) use (&$failures, $utc): void {
        $got = $row === null ? 'ROW MISSING' : json_encode([$row[$column] ?? null, $row[$column . '_utc'] ?? null]);
        check($row !== null && ($row[$column] ?? null) === $expected && ($row[$column . '_utc'] ?? null) === $utc,
            "{$label}: {$column} = {$expected}, stored UTC next to it (got {$got})");
    };

    echo "--- lists, read in the picker's timezone (New York)\n";
    $res = $call('/api.php?action=users');
    $row = $rowOf($res['data'] ?? [], 'id', $adminId);
    $expectTime('users', $row, 'last_login', $newYork);
    // A time the database stamped itself: the stored value is whatever it is,
    // the printed one has to be the same instant in the picker's zone.
    $inZone = static function (string $stored, string $zone): string {
        return (new DateTimeImmutable($stored, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($zone))->format('Y-m-d H:i:s');
    };
    check($row !== null && isset($row['created_at_utc']) && $row['created_at'] === $inZone($row['created_at_utc'], 'America/New_York'),
        'users: created_at is the stored stamp moved into the picker\'s zone');
    $row = $rowOf($call('/api.php?action=domains')['data'] ?? [], 'name', 'tz-test.example');
    $expectTime('domains', $row, 'created_at', $newYork);

    $sources = $call('/api.php?action=traffic_sources');
    $expectTime('traffic_sources', $rowOf($sources['data'] ?? [], 'id', $sourceId), 'last_checked', $newYork);
    $expectTime('get_traffic_source', $call('/api.php?action=get_traffic_source&id=' . $sourceId)['data'] ?? null, 'last_checked', $newYork);

    $expectTime('backorder_domains', $rowOf($call('/api.php?action=backorder_domains')['data'] ?? [], 'name', 'tz-back.example'), 'last_checked_at', $newYork);
    $blocks = $call('/api.php?action=zone_blocks&campaign_id=' . $campaignId);
    $expectTime('zone_blocks', $blocks['data']['blocks'][0] ?? null, 'created_at', $newYork);
    $logResp = $harness->postWithHeaders('/api.php?action=tg_notify_rules&timezone=America/New_York',
        json_encode(['op' => 'log', 'id' => $ruleId]), array_merge($auth, ['Content-Type: application/json']));
    $log = json_decode((string) $logResp['body'], true);
    $expectTime('tg_notify_rules log', $log['data'][0] ?? null, 'created_at', $newYork);
    $expectTime('crm_leads', $rowOf($call('/api.php?action=crm_leads')['data'] ?? [], 'click_id', 'tz-lead'), 'created_at', $newYork);
    $aggLogs = $call('/api.php?action=aggregator_sync_logs');
    $expectTime('aggregator_sync_logs', ($aggLogs['data'] ?? [])[0] ?? null, 'created_at', $newYork);
    check(is_array($aggLogs['data'] ?? null) && count($aggLogs['data']) === 1,
        'aggregator_sync_logs: the seeded row came back (got ' . substr(json_encode($aggLogs), 0, 220) . ')');
    $expectTime('comment_log', ($call('/api.php?action=comment_log')['data'] ?? [])[0] ?? null, 'created_at', $newYork);
    $expectTime('push_messages', ($call('/api.php?action=push_messages')['data']['rows'] ?? [])[0] ?? null, 'created_at', $newYork);
    $subscribers = $call('/api.php?action=push_subscribers');
    $subscriber = $rowOf($subscribers['data']['rows'] ?? [], 'endpoint', 'https://fcm.example/sub');
    $expectTime('push_subscribers', $subscriber, 'created_at', $newYork);
    $expectTime('push_subscribers', $subscriber, 'last_seen_at', $newYork);
    $devices = $call('/api.php?action=admin_push_state');
    $expectTime('admin_push_state', $rowOf($devices['data']['devices'] ?? [], 'endpoint', 'https://fcm.example/tz'), 'last_seen', $newYork);

    echo "--- worker stamps\n";
    $setSetting('backorder_cron_last_ping_at', $utc);
    $setSetting('backorder_cron_last_checked_at', $utc);
    $info = $call('/api.php?action=backorder_cron_info');
    check(($info['data']['last_checked_at'] ?? null) === $newYork && ($info['data']['last_checked_at_utc'] ?? null) === $utc
        && ($info['data']['last_ping_at'] ?? null) === $newYork,
        'backorder_cron_info: last checked / last ping in the panel timezone (got ' . json_encode([$info['data']['last_checked_at'] ?? null, $info['message'] ?? null]) . ')');
    $setSetting('postback_queue_last_ping_at', $utc);
    $pq = $call('/api.php?action=postback_queue_info');
    check(($pq['data']['last_ping_at'] ?? null) === $newYork && ($pq['data']['last_ping_at_utc'] ?? null) === $utc,
        'postback_queue_info: last ping in the panel timezone, stored UTC next to it');

    // The poller stamps in UTC. Read without the zone the stamp fell into PHP's
    // current one — the signed-in user's — so a poller that had just run read
    // as stale by the user's offset from Greenwich, and the card said the bot
    // was not connected. Read without a picker timezone: that is how the card
    // loads, and the user's zone has to be east of UTC for the bug to show.
    $setSetting('telegram_mode', 'polling');
    $setSetting('telegram_poll_last_run', gmdate('Y-m-d H:i:s'));
    $tg = $call('/api.php?action=telegram_settings', '');
    $stamp = $tg['data']['diagnostics']['poll_last_run_utc'] ?? '';
    check(($tg['data']['diagnostics']['poll_stale'] ?? true) === false && ($tg['data']['connected'] ?? false) === true,
        'telegram_settings: a poller that has just run is not stale for a panel on +05:45');
    check($stamp !== '' && ($tg['data']['diagnostics']['poll_last_run'] ?? '') === $inZone($stamp, 'Asia/Kathmandu'),
        'telegram_settings: the last run is printed in the signed-in user\'s timezone');

    echo "--- report days are days of the picked timezone\n";
    // 20:00 UTC on Nov 30: Dec 1 in Bangkok, still November in New York.
    $edge = '2026-11-30 20:00:00';
    $edgeCampaign = $seed('campaigns', 'name, alias, created_at', ['TZ edge', 'tz-edge', '2026-10-10 12:00:00']);
    $seed('clicks', 'id, campaign_id, ip, user_agent, country_code, parameters_json, created_at',
        ['tz-edge-click', $edgeCampaign, '1.1.1.1', 'UA', 'US', '{}', $edge]);
    $seed('postback_logs', 'click_id, created_at', ['tz-edge-click', $edge]);
    $filters = rawurlencode(json_encode([['field' => 'campaign_id', 'operator' => 'equals', 'value' => (string) $edgeCampaign]]));
    $cohortSum = static function (string $day, string $to, string $tz, string $metric) use ($call, $filters): array {
        $res = $call("/api.php?action=cohort&date_from=$day&date_to=$to&filters=$filters", $tz);
        $out = [];
        array_walk_recursive($res, static function ($v, $k) use (&$out, $metric): void {
            if ($k === $metric && (float) $v !== 0.0) {
                $out[] = (float) $v;
            }
        });
        return [$res['status'] ?? '', $out !== []];
    };
    check($cohortSum('2026-12-01', '2026-12-01', 'Asia/Bangkok', 'clicks') === ['success', true], 'cohort: the click is on Dec 1 in Bangkok');
    check($cohortSum('2026-12-01', '2026-12-01', 'UTC', 'clicks') === ['success', false], 'cohort: …and not on Dec 1 in UTC');
    check($cohortSum('2026-11-30', '2026-11-30', 'UTC', 'clicks') === ['success', true], 'cohort: …but on Nov 30 in UTC');

    $seed('revenue_records', 'connection_id, external_id, click_id, amount, currency, event_date, is_matched',
        [1, 'tz-rev', 'tz-edge-click', 55, 'USD', '2026-12-01', 1]);
    $cells = json_encode($call("/api.php?action=cohort&date_from=2026-11-01&date_to=2026-12-31&filters=$filters")['data'] ?? []);
    $periodOf = static function ($node, $key = null) use (&$periodOf) {
        if (!is_array($node)) {
            return null;
        }
        if ((float) ($node['real_revenue'] ?? 0) === 55.0 && (isset($node['period']) || isset($node['period_index']) || is_int($key))) {
            return $node['period_index'] ?? $node['period'] ?? $key;
        }
        foreach ($node as $k => $child) {
            $found = $periodOf($child, $k);
            if ($found !== null) {
                return $found;
            }
        }
        return null;
    };
    $period = $periodOf(json_decode($cells, true));
    check((int) $period === 2, 'cohort: partner revenue of Dec 1 is December in New York too (M2 of an October launch, got ' . json_encode($period) . ')');

    // A campaign older than a year: the default of 12 months drops its click,
    // the panel asks for 120. converting_clicks feeds the CR of the total row.
    $oldCampaign = $seed('campaigns', 'name, alias, created_at', ['Old', 'old-cohort', '2025-02-10 12:00:00']);
    $seed('clicks', 'id, campaign_id, ip, user_agent, country_code, parameters_json, created_at',
        ['old-cohort-click', $oldCampaign, '1.1.1.1', 'UA', 'US', '{}', '2026-12-05 12:00:00']);
    $oldFilter = rawurlencode(json_encode([['field' => 'campaign_id', 'operator' => 'equals', 'value' => (string) $oldCampaign]]));
    $oldRows = $call("/api.php?action=cohort&date_from=2026-11-01&date_to=2026-12-31&max_periods=120&filters=$oldFilter")['data']['rows'] ?? [];
    check(count($oldRows) === 1 && $oldRows[0]['period_index'] === 22 && $oldRows[0]['clicks'] === 1 && $oldRows[0]['converting_clicks'] === 0,
        'cohort: a campaign 22 months old keeps its clicks');

    $seed('conversions', 'click_id, status, payout, created_at', ['old-cohort-click', 'sale', 10, '2026-12-05 13:00:00']);
    $oldRows = $call("/api.php?action=cohort&date_from=2026-11-01&date_to=2026-12-31&max_periods=120&filters=$oldFilter")['data']['rows'] ?? [];
    check(($oldRows[0]['conversions'] ?? 0) === 1 && $oldRows[0]['campaigns_active'] === 1, 'cohort: a campaign with a click and a conversion is one active campaign');
    $seed('revenue_records', 'connection_id, external_id, click_id, amount, currency, event_date, is_matched',
        [1, 'old-late', 'old-cohort-click', 20, 'USD', '2027-01-15', 1]);
    $oldRows = $call("/api.php?action=cohort&date_from=2026-11-01&date_to=2026-12-31&max_periods=120&filters=$oldFilter")['data']['rows'] ?? [];
    check(count($oldRows) === 2 && (float) $oldRows[1]['real_revenue'] === 20.0 && $oldRows[1]['campaigns_active'] === 1, 'cohort: late partner revenue alone makes its campaign active');

    foreach ([['Asia/Bangkok', 1], ['America/New_York', 0]] as [$zone, $expected]) {
        $pb = $call('/api.php?action=postback_logs&date_from=2026-12-01&date_to=2026-12-01', $zone);
        check((int) ($pb['pagination']['total'] ?? -1) === $expected, "postback_logs: Dec 1 in $zone holds $expected row(s)");
    }

    require_once dirname(__DIR__) . '/core/CostImporter.php';
    $night = strtotime('2026-12-29 21:32:00 UTC');
    check(CostImporter::lastAccountDay('2026-12-29', 'Asia/Bangkok', $night) === '2026-12-30', 'cost sync: a Bangkok account is asked for its own today');
    check(CostImporter::lastAccountDay('2026-12-29', 'America/New_York', $night) === '2026-12-29'
        && CostImporter::lastAccountDay('2026-12-29', null, $night) === '2026-12-29', 'cost sync: other accounts keep the server\'s day');

    echo "--- no picker timezone: the signed-in user's own\n";
    $row = $rowOf($call('/api.php?action=users', '')['data'] ?? [], 'id', $adminId);
    $expectTime('users', $row, 'last_login', $kathmandu);
    $row = $rowOf($call('/api.php?action=domains', '')['data'] ?? [], 'name', 'tz-test.example');
    $expectTime('domains', $row, 'created_at', $kathmandu);
} finally {
    $harness->stop();
}

echo $failures === 0 ? "ALL PASS\n" : "$failures FAILURES\n";
exit($failures === 0 ? 0 : 1);
