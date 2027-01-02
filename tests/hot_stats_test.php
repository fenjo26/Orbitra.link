<?php
/**
 * core/HotStats.php: the recent-hours rollup never changes a number.
 *
 * Every report action runs twice over the same randomised database, with the
 * rollup and without (ORBITRA_HOT_STATS=0), and must answer the same: after the
 * first build, after clicks / conversions / spend change behind its back,
 * after the rebuild, and with a part of the period frozen.
 *
 * Usage: php tests/hot_stats_test.php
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
    foreach (['click_spool_cron.php', 'api_invoke.php'] as $f) {
        copy(__DIR__ . '/../cli/' . $f, "$work/cli/$f");
    }
    $seed = (int) (getenv('SEED') ?: random_int(1, 1000000));
    echo "SEED=$seed\n";
    mt_srand($seed);
    $chance = static fn(int $pct, $yes, $no = null) => mt_rand(1, 100) <= $pct ? $yes : $no;

    $pdo->exec('PRAGMA foreign_keys = OFF');
    for ($i = 101; $i <= 108; $i++) {
        $pdo->exec("INSERT INTO campaigns (id, name, alias, source_id) VALUES ($i, 'C$i', 'r$i', " . ($i % 3 ? 100 + $i % 3 : 'NULL') . ')');
        $pdo->exec("INSERT INTO offers (id, name, url) VALUES ($i, 'O$i', 'https://e.com')");
        $pdo->exec("INSERT INTO landings (id, name, type, url) VALUES ($i, 'L$i', 'redirect', 'https://e.com')");
        $pdo->exec("INSERT INTO traffic_sources (id, name) VALUES ($i, 'S$i')");
    }
    $pdo->exec("INSERT INTO streams (campaign_id, schema_type, schema_custom_json) VALUES (101, 'cloak', '{\"exclude_safe_from_reports\":true}')");
    $pdo->exec("INSERT OR REPLACE INTO users (id, username, password, role) VALUES (1, 'u', 'x', 'admin')");
    $pdo->exec("INSERT INTO user_api_keys (user_id, key_name, api_key, permissions) VALUES (1, 'b', 'hotkey00000000000000000000000000', 'write')");

    $number = 0;
    $addClick = static function (?int $ts = null) use ($pdo, $chance, &$number): string {
        static $stmt = null;
        $ts ??= time() - mt_rand(0, 9 * 86400);
        $at = static fn(int $t): string => gmdate('Y-m-d H:i:s', $t);
        $row = [
            'id' => 'hot-' . $number++, 'campaign_id' => mt_rand(101, 108), 'stream_id' => $chance(80, mt_rand(1, 5)),
            'offer_id' => $chance(70, mt_rand(101, 107)), 'landing_id' => $chance(60, mt_rand(101, 107), $chance(20, 0)),
            'source_id' => $chance(70, mt_rand(101, 103)), 'ip' => '1.1.1.1', 'referer' => $chance(50, 'https://x.y', $chance(50, '')),
            'country' => $chance(90, 'X'), 'country_code' => $chance(90, ['US', 'DE', 'BR'][mt_rand(0, 2)], $chance(50, '')),
            'device_type' => $chance(90, ['mobile', 'desktop'][mt_rand(0, 1)]), 'os' => $chance(90, 'iOS', ''), 'browser' => $chance(90, 'Safari'),
            'cost' => $chance(80, mt_rand(0, 99999) / 1000000, 0), 'fee' => $chance(20, 0.000123, 0),
            'is_bot' => $chance(10, 1, 0), 'is_proxy' => $chance(10, 1, 0), 'is_safe_page' => $chance(20, 1, $chance(10, null, 0)),
            'uniq_campaign' => $chance(50, 1, 0), 'uniq_stream' => $chance(50, 1, 0), 'uniq_global' => $chance(50, 1, 0),
            'landing_at' => $chance(60, $at($ts)), 'offer_at' => $chance(40, $at($ts + mt_rand(1, 90))),
            'lp_seconds' => $chance(40, mt_rand(0, 60)), 'lp_scroll' => $chance(40, mt_rand(0, 100)),
            'pointer_activity' => $chance(50, mt_rand(0, 1)), 'direct_offer' => $chance(10, 1, 0),
            'pwa_intent_at' => $chance(10, $at($ts)), 'pwa_install_at' => $chance(5, $at($ts)), 'pwa_open_count' => $chance(10, 2, 0),
            'push_subscribed_at' => $chance(5, $at($ts)), 'external_install_at' => $chance(5, $at($ts)),
            'popup_shown' => $chance(20, 1), 'popup_clicked' => $chance(10, 1), 'popup_closed' => $chance(10, 1),
            'city' => $chance(80, ['Paris', 'Rome'][mt_rand(0, 1)]), 'ad_ref' => $chance(70, (string) mt_rand(1, 5), ''), 'domain' => $chance(50, 'T.example.com'),
            'parameters_json' => json_encode(['sub_id_1' => 'z' . mt_rand(1, 9), 'sub_id_2' => $chance(50, mt_rand(1, 4)), 'zone' => $chance(80, 'q' . mt_rand(1, 6), ''), 'ad_id' => (string) mt_rand(1, 5), 'bid' => [2.5, 0.1, 3, '2.5'][mt_rand(0, 3)], 'clicks.campaign_id' => 'm' . mt_rand(1, 3)]), 'created_at' => $at($ts),
        ];
        $stmt ??= $pdo->prepare('INSERT INTO clicks (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')');
        $stmt->execute(array_values($row));
        return $row['id'];
    };
    $addConversion = static function (string $clickId) use ($pdo): void {
        static $tid = 0;
        $status = ['sale', 'lead', 'rejected', 'trash', 'deposit', 'registration'][mt_rand(0, 5)];
        $pdo->prepare('INSERT INTO conversions (click_id, tid, status, payout) VALUES (?, ?, ?, ?)')->execute([$clickId, 't' . $tid++, $status, mt_rand(1, 900) / 100]);
        $pdo->prepare('UPDATE clicks SET is_conversion = 1 WHERE id = ?')->execute([$clickId]);
    };
    $pdo->beginTransaction();
    for ($i = 0; $i < 4000; $i++) {
        $id = $addClick();
        if (mt_rand(1, 10) === 1) {
            $addConversion($id);
        }
        if (mt_rand(1, 30) === 1) {
            $pdo->prepare('INSERT INTO pwa_screen_views (click_id, screen) VALUES (?, ?)')->execute([$id, 'a']);
        }
    }
    $pdo->commit();

    // One process per variant answers every request; the two run side by side.
    $day = static fn(int $ago): string => gmdate('Y-m-d', time() - $ago * 86400);
    $requests = [];
    $periods = ['today' => ['date_range' => 'today'], '7d' => ['date_range' => 'last_7_days'], 'all' => [],
        'camp' => ['date_range' => 'last_7_days', 'campaign_id' => 101],
        'custom' => ['date_range' => 'custom', 'custom_from' => $day(8), 'custom_to' => $day(2)]];
    foreach (['metrics', 'chart', 'campaigns', 'offers', 'landings', 'traffic_sources', 'top_countries'] as $action) {
        foreach ($periods as $name => $params) {
            $requests["$action/$name"] = [$action, $params];
        }
    }
    foreach (['campaigns', 'offers', 'landings'] as $action) {
        $requests["$action/dates"] = [$action, ['date_from' => $day(8), 'date_to' => $day(1), 'limit' => 5]];
    }
    foreach (['country', 'campaign_id,offer_id', 'stream_id', 'source_id', 'landing_id', 'device_type,os', 'browser', 'day', 'hour', 'campaign_id,day', 'sub_id_1', 'day,sub_id_1',
        'sub_id_2', 'param_zone', 'campaign_id,param_zone,country', 'city', 'isp', 'creative', 'domain', 'lp_dwell', 'country,device_type'] as $group) {
        $requests["report/$group"] = ['campaign_report', ['group_by' => $group, 'date_from' => $day(8), 'date_to' => $day(0)]];
    }
    foreach ([['field' => 'country', 'op' => 'eq', 'value' => 'US'], ['field' => 'offer_id', 'op' => 'in', 'value' => '101,102'], ['field' => 'browser', 'op' => 'neq', 'value' => 'Safari'],
        ['field' => 'sub_id_2', 'op' => 'eq', 'value' => '3'], ['field' => 'sub_id_1', 'op' => 'in', 'value' => 'z1,z2'], ['field' => 'param_zone', 'op' => 'contains', 'value' => 'q']] as $i => $filter) {
        $requests["report/filter$i"] = ['campaign_report', ['group_by' => 'campaign_id', 'date_from' => $day(8), 'date_to' => $day(0), 'filters' => json_encode([$filter])]];
    }
    foreach (['day', 'hour', 'day_of_week', 'month'] as $group) {
        $requests["trends/$group"] = ['trends', ['group_by' => $group, 'date_from' => $day(8), 'date_to' => $day(0)]];
    }
    $requests['trends/filter'] = ['trends', ['group_by' => 'day', 'date_from' => $day(8), 'date_to' => $day(0), 'filters' => json_encode([['field' => 'offer_id', 'operator' => 'in', 'value' => '101,103']])]];
    $requests['trends/device'] = ['trends', ['group_by' => 'day', 'date_from' => $day(8), 'date_to' => $day(0), 'filters' => json_encode([['field' => 'device_type', 'operator' => 'equals', 'value' => 'mobile']])]];
    // A plain column next to a parameter: both live in a field set, filters arrive as text.
    foreach (['eq' => '101', 'neq' => '101', 'in' => '101,102', 'not_in' => '101,102'] as $op => $value) {
        $requests["report/city-offer-$op"] = ['campaign_report', ['group_by' => 'city', 'date_from' => $day(8), 'date_to' => $day(0),
            'filters' => json_encode([['field' => 'offer_id', 'op' => $op, 'value' => $value]])]];
    }
    $requests['trends/device-offer'] = ['trends', ['group_by' => 'day', 'date_from' => $day(8), 'date_to' => $day(0), 'filters' => json_encode([
        ['field' => 'device_type', 'operator' => 'equals', 'value' => 'mobile'], ['field' => 'offer_id', 'operator' => 'in', 'value' => '101,103']])]];
    $requests['cohort/param-offer'] = ['cohort', ['granularity' => 'month', 'date_from' => $day(8), 'date_to' => $day(0), 'filters' => json_encode([
        ['field' => 'param_zone', 'operator' => 'contains', 'value' => 'q'], ['field' => 'offer_id', 'operator' => 'equals', 'value' => '101']])]];
    $requests['insights/advice-sub-offer'] = ['analytics_insights', ['report' => 'advice', 'dimension' => 'sub_id_1', 'date_from' => $day(4), 'date_to' => $day(0),
        'filters' => json_encode([['field' => 'offer_id', 'operator' => 'in', 'value' => '101,103']])]];
    $requests['report/param_bid'] = ['campaign_report', ['group_by' => 'param_bid', 'date_from' => $day(8), 'date_to' => $day(0)]];
    $requests['report/param_mycid'] = ['campaign_report', ['group_by' => 'param_mycid', 'date_from' => $day(8), 'date_to' => $day(0)]];
    $pdo->exec("UPDATE traffic_sources SET parameters_json = '[{\"parameter\":\"mycid\",\"alias\":\"clicks.campaign_id\",\"value\":\"{x}\"}]' WHERE id = 101");
    $requests['trends/param'] = ['trends', ['group_by' => 'day', 'date_from' => $day(8), 'date_to' => $day(0), 'filters' => json_encode([['field' => 'param_zone', 'operator' => 'equals', 'value' => 'q2']])]];
    foreach (['summary', 'heatmap', 'funnel', 'advice', 'significance', 'fatigue', 'delay', 'payback', 'forecast'] as $report) {
        $requests["insights/$report"] = ['analytics_insights', ['report' => $report, 'date_from' => $day(4), 'date_to' => $day(0)]];
    }
    foreach (['sub_id_1', 'country', 'param_zone'] as $dimension) {
        $requests["insights/advice-$dimension"] = ['analytics_insights', ['report' => 'advice', 'dimension' => $dimension, 'date_from' => $day(4), 'date_to' => $day(0)]];
    }
    $requests['insights/funnel-offer'] = ['analytics_insights', ['report' => 'funnel', 'date_from' => $day(4), 'date_to' => $day(0), 'filters' => json_encode([['field' => 'offer_id', 'operator' => 'in', 'value' => '101,103']])]];
    $requests['cohort'] = ['cohort', ['granularity' => 'month', 'date_from' => $day(8), 'date_to' => $day(0)]];
    $requests['cohort/filter'] = ['cohort', ['granularity' => 'quarter', 'date_from' => $day(8), 'date_to' => $day(0), 'filters' => json_encode([['field' => 'country_code', 'operator' => 'equals', 'value' => 'US']])]];
    $requests['cohort/param'] = ['cohort', ['granularity' => 'month', 'date_from' => $day(8), 'date_to' => $day(0), 'filters' => json_encode([['field' => 'param_zone', 'operator' => 'equals', 'value' => 'q2']])]];
    $requests['compare'] = ['analytics_compare', ['group_by' => 'day', 'date_from' => $day(3), 'date_to' => $day(0), 'compare_from' => $day(8), 'compare_to' => $day(5), 'pacing_cutoff_hour' => 12]];

    $ask = static function (array $requests) use ($work): array {
        $answers = [];
        foreach (array_chunk($requests, 4, true) as $chunk) {
            $running = [];
            foreach ($chunk as $name => [$action, $params]) {
                foreach (['hot' => '1', 'raw' => '0'] as $variant => $env) {
                    $proc = proc_open([PHP_BINARY, "$work/cli/api_invoke.php"], [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes, $work,
                        ['ORBITRA_HOT_STATS' => $env] + getenv());
                    fwrite($pipes[0], json_encode(['method' => 'GET', 'action' => $action, 'params' => $params, 'api_key' => 'hotkey00000000000000000000000000']));
                    fclose($pipes[0]);
                    $running[] = [$name, $variant, $proc, $pipes[1]];
                }
            }
            foreach ($running as [$name, $variant, $proc, $out]) {
                $answers[$name][$variant] = json_decode((string) stream_get_contents($out), true);
                proc_close($proc);
            }
        }
        return $answers;
    };
    $difference = static function ($a, $b, string $path = '') use (&$difference): ?string {
        if (is_array($a) && is_array($b)) {
            foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $key) {
                if ($key === 'server_time') {
                    continue;
                }
                if (!array_key_exists($key, $a) || !array_key_exists($key, $b)) {
                    return "$path.$key only on one side";
                }
                if (($found = $difference($a[$key], $b[$key], "$path.$key")) !== null) {
                    return $found;
                }
            }
            return null;
        }
        if ($a === $b || (is_numeric($a) && is_numeric($b) && abs($a - $b) <= 1e-6 * max(1, abs($b)))) {
            return null;
        }
        // Ratios are rounded for display: the last digit of an exact half may
        // fall either way, depending on the order the money was summed in.
        if (is_numeric($a) && is_numeric($b) && abs($a - $b) < 0.0101 && !preg_match('/\.(cost|fee|revenue\w*|real_revenue)$/', $path)) {
            return null;
        }
        return "$path hot=" . json_encode($a) . ' raw=' . json_encode($b);
    };
    // Rows with equal click counts may swap places; compare them by identity.
    $normal = static function (array $answer): array {
        foreach (['data', 'rows'] as $key) {
            if (isset($answer[$key][0]) && is_array($answer[$key][0])) {
                usort($answer[$key], static fn($x, $y) => strcmp(json_encode([$x['id'] ?? null, $x['dim_1'] ?? null, $x['dim_2'] ?? null, $x['country_code'] ?? null, $x['name'] ?? null]),
                    json_encode([$y['id'] ?? null, $y['dim_1'] ?? null, $y['dim_2'] ?? null, $y['country_code'] ?? null, $y['name'] ?? null])));
            }
        }
        return $answer;
    };
    $compare = static function (string $stage, ?string $only = null) use ($ask, $requests, $difference, $normal): void {
        $bad = [];
        $set = $only === null ? $requests : array_filter($requests, static fn($n) => preg_match($only, $n) === 1, ARRAY_FILTER_USE_KEY);
        foreach ($ask($set) as $name => $pair) {
            if (($pair['raw']['status'] ?? '') !== 'success' || ($pair['hot']['status'] ?? '') !== 'success') {
                $bad[] = "$name: " . substr((string) json_encode($pair), 0, 300);
            } elseif (($found = $difference($normal($pair['hot']), $normal($pair['raw']))) !== null) {
                $bad[] = "$name$found";
            }
        }
        check($bad === [], "$stage: " . count($set) . ' reports equal the raw ones' . ($bad ? "\n    " . implode("\n    ", array_slice($bad, 0, 12)) : ''));
    };
    $cron = static function () use ($work): string {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$work/cli/click_spool_cron.php") . ' --checkpoint-budget=0 --freeze-budget=5 2>&1', $out);
        return implode("\n", $out);
    };
    $hours = static fn(string $where): int => (int) $pdo->query("SELECT COUNT(*) FROM stats_hot_hours WHERE $where")->fetchColumn();
    $set = static fn(string $key, string $value) => $pdo->prepare('INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)')->execute([$key, $value]);

    // --- a small tracker has none of it ---------------------------------------
    $cron();
    check((int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name LIKE '%stats_hot%' OR name LIKE 'hot_%'")->fetchColumn() === 0,
        'few clicks: no tables, no triggers');

    // --- first build -------------------------------------------------------------
    $set('stats_hot_rollup', 'on');
    $log = $cron();
    check($hours('state = 1') > 200 && $hours('state != 1') === 0, 'every closed hour is ready (' . $hours('state = 1') . ') ' . (str_contains($log, 'deferred') ? $log : ''));
    $compare('after the build');
    // More sets than are kept at once: the test keeps them all.
    $asked = $pdo->query('SELECT fields FROM stats_hot_views')->fetchAll(PDO::FETCH_COLUMN);
    check(count($asked) >= 8, 'reports by other fields asked for ' . count($asked) . ' field sets');
    $cron();
    $views = $pdo->query('SELECT COUNT(*) FROM stats_hot_views WHERE status = 1')->fetchColumn();
    check($hours('state = 1') * $views === (int) $pdo->query('SELECT COUNT(*) FROM stats_hot_view_hours WHERE state = 1')->fetchColumn() && $views >= 8,
        "a tick later all hours of $views sets are ready");
    $compare('with field sets');
    check((int) explode(':', (string) $pdo->query("SELECT value FROM settings WHERE key = 'stats_hot_size'")->fetchColumn())[1] > 0, 'its size is noted for System status');

    // --- changes behind its back ------------------------------------------------
    $pick = static fn(): string => 'hot-' . mt_rand(0, 3999);
    for ($i = 0; $i < 12; $i++) {
        $addConversion($pick());
    }
    check($hours('state != 1') === 0, 'conversions do not make an hour stale');
    check((int) $pdo->query('SELECT COUNT(*) FROM stats_hot_view_hours WHERE state != 1')->fetchColumn() === 0, 'nor the field sets');
    $compare('after conversions', '~/(7d|camp)$|^trends|^insights|^cohort|report/(country|device_type,os|day|sub_id_2|param_zone)$~');
    // A parameter that arrives later changes its own field sets only.
    $pdo->exec("UPDATE clicks SET parameters_json = json_set(parameters_json, '$.zone', 'late') WHERE id IN ('{$pick()}', '{$pick()}')");
    $pdo->exec("UPDATE clicks SET parameters_json = json_set(parameters_json, '$.unrelated', 1) WHERE id = '{$pick()}'");
    $staleSets = (int) $pdo->query('SELECT COUNT(DISTINCT view_id) FROM stats_hot_view_hours WHERE state != 1')->fetchColumn();
    $zoneSets = (int) $pdo->query("SELECT COUNT(*) FROM stats_hot_views WHERE status = 1 AND fields LIKE '%zone%'")->fetchColumn();
    check($hours('state != 1') === 0 && $staleSets === $zoneSets && $zoneSets > 0, "a late parameter makes only its field sets stale ($staleSets of $views)");
    $compare('after a late parameter', '~zone|param~');
    $pdo->exec("UPDATE clicks SET parameters_json = '{broken' WHERE id = '{$pick()}'");
    check(true, 'broken JSON does not refuse the click');
    $pdo->exec("UPDATE clicks SET parameters_json = '{}' WHERE parameters_json = '{broken'");
    $pdo->exec("UPDATE clicks SET is_conversion = 1 WHERE id = '{$pick()}'");
    $pdo->exec("UPDATE conversions SET status = 'sale', payout = payout + 1 WHERE id % 9 = 0");
    $pdo->exec('DELETE FROM conversions WHERE id % 11 = 0');
    $orphan = (string) $pdo->query('SELECT click_id FROM conversions ORDER BY id DESC LIMIT 1 OFFSET 20')->fetchColumn();
    $pdo->exec("DELETE FROM clicks WHERE id = '$orphan'");
    $pdo->exec("INSERT INTO revenue_records (connection_id, click_id, amount) VALUES (1, '{$pick()}', 7.5), (1, NULL, 3.25)");
    $pdo->exec("UPDATE revenue_records SET click_id = '{$pick()}' WHERE click_id IS NULL");
    $pdo->exec("UPDATE clicks SET offer_at = '2026-12-31 00:00:00', offer_id = 103 WHERE id = '{$pick()}'");
    $pdo->exec("UPDATE clicks SET cost = cost + 0.5 WHERE id IN ('{$pick()}', '{$pick()}')");
    $pdo->exec("UPDATE clicks SET is_bot = 1 - is_bot WHERE id = '{$pick()}'");
    $pdo->exec("DELETE FROM clicks WHERE id = '{$pick()}'");
    $pdo->exec("INSERT INTO pwa_screen_views (click_id, screen) VALUES ('{$pick()}', 'b')");
    $addClick(time() - 3 * 86400);
    $stale = $hours('state != 1');
    check($stale >= 4 && $stale <= 9, "changed clicks make only their hours stale ($stale)");
    $compare('with stale hours');
    $before = $hours('state != 1');
    $pdo->exec('UPDATE clicks SET cost = cost, is_bot = is_bot');
    check($hours('state != 1') === $before, 'writing the same values again changes nothing');
    $pdo->exec('UPDATE stats_hot_hours SET built_at = 1');
    $cron();
    check($hours('state != 1') === 0, 'the cron rebuilds them');
    $compare('after the rebuild');

    // --- a change while an hour is being built ----------------------------------
    require_once $work . '/core/HotStats.php';
    function orbitraStatsSetting(PDO $pdo, string $key, string $default): string    // from config.php
    {
        $value = $pdo->query('SELECT value FROM settings WHERE key = ' . $pdo->quote($key))->fetchColumn();
        return $value === false || $value === null || $value === '' ? $default : (string) $value;
    }
    check(orbitraHotEnabled($pdo), 'the rollup is in use');
    $hour = (int) $pdo->query('SELECT hour_utc FROM stats_hot_hours ORDER BY hour_utc LIMIT 1 OFFSET 50')->fetchColumn();
    $clickId = $addClick($hour * 3600 + 5);
    $pdo->exec("UPDATE stats_hot_hours SET state = 2 WHERE hour_utc = $hour");
    $pdo->exec("UPDATE clicks SET lp_scroll = 177 WHERE id = '$clickId'");
    check($hours("hour_utc = $hour AND state = 0") === 1, 'a change during the build sends the hour back');

    // --- an hour that cannot be rolled up is read raw -----------------------------
    $pdo->exec("UPDATE clicks SET created_at = replace(created_at, ' ', 'T') WHERE id = '$clickId'");
    check($hours('state = 1') === 0, 'a date in a foreign format distrusts every hour');
    $pdo->exec('UPDATE stats_hot_hours SET built_at = 0');
    $cron();
    check($hours('state = 3') === 1 && $hours('state = 1') > 200, 'its hour stays raw, the others are rebuilt');
    $compare('with an odd date', '~/(7d|all)$~');

    // --- a conversion on that click must not land in the hour its date names -----
    $addConversion($clickId);
    // ...nor be lost when its date sorts after every year.
    $far = $addClick();
    $pdo->exec("UPDATE clicks SET created_at = 'invalid-date' WHERE id = '$far'");
    $pdo->exec('UPDATE stats_hot_hours SET built_at = 0');
    $cron();
    $compare('a date that is no date', '~/all$~');
    $pdo->exec("DELETE FROM clicks WHERE id = '$far'");
    $pdo->exec('UPDATE stats_hot_hours SET built_at = 0');
    $cron();
    $compare('a conversion on the odd click', '~/(7d|all)$|^trends/day~');

    // --- leftovers of a click whose events changed ---------------------------------
    $pdo->exec("DELETE FROM clicks WHERE id = '$clickId'");
    $rebuild = static function () use ($pdo, $cron): void {
        $pdo->exec('UPDATE stats_hot_hours SET built_at = 0');
        $cron();
    };
    $rebuild();
    check($hours('state != 1') === 0, 'all hours ready again');
    $moved = $addClick($hour * 3600 + 7);
    $kept = $addClick($hour * 3600 + 9);
    $pdo->exec("UPDATE clicks SET offer_id = 101, campaign_id = 101, is_safe_page = 0, popup_clicked = NULL WHERE id IN ('$moved', '$kept')");
    $addConversion($moved);
    $addConversion($kept);
    $rebuild();
    $pdo->exec("DELETE FROM conversions WHERE click_id = '$kept'");
    $pdo->exec("UPDATE clicks SET offer_id = 102, is_safe_page = 1, popup_clicked = 1 WHERE id = '$kept'");
    $pdo->exec("UPDATE clicks SET created_at = '" . gmdate('Y-m-d H:i:s') . "' WHERE id = '$moved'");
    $rebuild();
    $addConversion($kept);
    $compare('a click with new dimensions, another in a new hour', '~/(7d|all|camp)$|report/(campaign_id,offer_id|day)$~');

    // To a newer closed hour, which is built before the old one.
    $pdo->exec("UPDATE clicks SET created_at = '" . gmdate('Y-m-d H:i:s', ($hour + 30) * 3600 + 11) . "' WHERE id = '$kept'");
    $rebuild();
    check((int) $pdo->query("SELECT COUNT(*) FROM stats_hot_clicks WHERE id = '$kept' AND hour_utc = " . ($hour + 30))->fetchColumn() === 1, 'a converted click follows its new hour');
    $compare('moved between closed hours', '~/(7d|all)$|report/(city|param_zone)$~');

    // --- a field set that lost a trigger, one that is dropped -----------------------
    $setId = (int) $pdo->query("SELECT id FROM stats_hot_views WHERE status = 1 AND fields LIKE '%zone%' LIMIT 1")->fetchColumn();
    $pdo->exec("DROP TRIGGER hot_view_{$setId}_conv");
    $addConversion($pick());
    $compare('with a field set that lost its trigger', '~zone|param~');
    $cron();
    check((int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'hot_view_{$setId}_conv'")->fetchColumn() === 1, 'the cron restores it');
    $compare('and after that', '~zone|param~');
    $pdo->exec("UPDATE stats_hot_views SET last_used = 1 WHERE id = $setId");
    $cron();
    check((int) $pdo->query("SELECT (SELECT COUNT(*) FROM stats_hot_views WHERE id = $setId) + (SELECT COUNT(*) FROM stats_hot_view_rows WHERE view_id = $setId)
        + (SELECT COUNT(*) FROM stats_hot_view_clicks WHERE view_id = $setId) + (SELECT COUNT(*) FROM sqlite_master WHERE name GLOB 'hot_view_{$setId}_*')")->fetchColumn() === 0,
        'an unused set leaves nothing behind');

    // --- a conversion moved to another click ----------------------------------------
    $old = $addClick(time() - 30 * 86400);
    $addConversion($old);
    $pdo->exec("UPDATE conversions SET click_id = '{$pick()}' WHERE click_id = '$old'");
    $pdo->exec("DELETE FROM clicks WHERE id = '$old'");
    $compare('a conversion moved to a recent click', '~/7d$~');

    // --- clicks without any date ------------------------------------------------------
    $undated = $addClick(time() - 86400);
    $pdo->exec("UPDATE clicks SET created_at = NULL WHERE id = '$undated'");
    check($hours('state = 1') === 0, 'losing the date distrusts every hour');
    $addConversion($undated);
    $rebuild();
    $compare('with an undated click', '~/(7d|all)$~');
    $pdo->exec("DELETE FROM clicks WHERE id = '$undated'");
    $rebuild();

    // --- the hours reset between planning a report and running it -------------------
    require_once $work . '/core/ReportMetrics.php';
    $plan = orbitraHotPeriod($pdo, null, null);
    $count = static fn(): int => (int) $pdo->query(orbitraDashboardMetricsSqlSeam('payout', 'amount', null, '', '', 'global', null, '+00:00', $plan))->fetch(PDO::FETCH_ASSOC)['clicks'];
    $all = (int) $pdo->query('SELECT COUNT(*) FROM clicks')->fetchColumn();
    check($count() === $all, 'planned report counts every click');
    orbitraHotDisable($pdo);
    check($count() === $all, 'and still does when the rollup is switched off under it');
    orbitraHotEnable($pdo);
    check($count() === $all, 'and when it starts over');
    $rebuild();

    // --- no value column in revenue_records --------------------------------------------
    check(str_contains(orbitraHotHalves($plan, '', [['real', 'COALESCE(SUM(0), 0)', 'SUM(real_rev_micro) / 1000000.0']], '', '', ''), 'real_rev_micro') === false,
        'without revenue records nothing asks the rollup for them');

    // --- a value per click in a busy hour: refused, and never held in PHP ------------
    $busy = intdiv(time(), 3600) - 30;
    $busyAt = gmdate('Y-m-d H:i:s', $busy * 3600 + 60);
    $pdo->exec("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 30000)
        INSERT INTO clicks (id, campaign_id, ip, user_agent, language, created_at)
        SELECT 'busy-' || i, (SELECT MIN(id) FROM campaigns), '10.0.0.1', 'x' || i, 'l' || (i % 12000), '$busyAt' FROM n");
    orbitraHotBuildHour($pdo, $busy);
    $tryView = static function (string $field) use ($pdo, $busy): array {
        $pdo->prepare('INSERT OR REPLACE INTO stats_hot_views (last_used, fields, status) VALUES (?, ?, 1)')->execute([time(), json_encode([$field])]);
        $id = (int) $pdo->lastInsertId();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $built = orbitraHotBuildView($pdo, $id, [$field], $busy);
        $state = [$built, (int) $pdo->query("SELECT status FROM stats_hot_views WHERE id = $id")->fetchColumn(),
            (int) $pdo->query("SELECT COUNT(*) FROM stats_hot_view_rows WHERE view_id = $id AND hour_utc = $busy")->fetchColumn() >= 12000,
            memory_get_peak_usage() - $before < 4 * 1048576];
        orbitraHotStopView($pdo, $id, 3);
        return $state;
    };
    check($tryView('clicks.user_agent') === [false, 2, false, true], 'a value per click is refused without loading the hour');
    check($tryView('clicks.language') === [true, 1, true, true], '12,000 values in an hour are summed without loading them');
    $other = new PDO('sqlite:' . $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_NUM)[2]);
    $other->exec('BEGIN IMMEDIATE');
    check(orbitraHotStage($pdo, 'SELECT id FROM clicks LIMIT 10') === 10, 'summing does not need the write lock');
    $other->exec('ROLLBACK');
    unset($other);
    $pdo->exec("DELETE FROM clicks WHERE id LIKE 'busy-%'");
    $rebuild();

    // --- a click moved to another hour between summing an hour and storing it ---------
    $h1 = intdiv(time(), 3600) - 40;
    $h2 = $h1 + 3;
    $mover = $addClick($h1 * 3600 + 100);
    $addConversion($mover);
    $pdo->exec("UPDATE stats_hot_hours SET state = 2 WHERE hour_utc = $h1");
    $pdo->exec("DELETE FROM stats_hot_clicks WHERE hour_utc = $h1");
    $columns = orbitraHotClickColumns();
    $staged = orbitraHotStage($pdo, "SELECT $h1 AS hour_utc, " . implode(', ', $columns) . " FROM clicks cl WHERE id = '$mover'");
    $pdo->exec("UPDATE clicks SET created_at = '" . gmdate('Y-m-d H:i:s', $h2 * 3600 + 100) . "' WHERE id = '$mover'");
    orbitraHotCopyStaged($pdo, 'stats_hot_clicks', array_merge(['hour_utc'], $columns), $staged, orbitraHotBuildingSql($h1), 'OR IGNORE');
    check($staged === 1 && $pdo->query("SELECT COUNT(*) FROM stats_hot_clicks WHERE id = '$mover'")->fetchColumn() == 0, 'a build that went stale stores nothing');
    orbitraHotBuildHour($pdo, $h2);
    orbitraHotBuildHour($pdo, $h1);
    check((int) $pdo->query("SELECT hour_utc FROM stats_hot_clicks WHERE id = '$mover'")->fetchColumn() === $h2, 'the moved click is found in its new hour');
    $rebuild();
    $compare('a click moved during the build', '~/7d$~');

    // --- triggers without the state or the tables: clicks must always be accepted ----
    $hotTriggers = static fn(): int => (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name GLOB 'hot_*'")->fetchColumn();
    $hotTable = static fn(): bool => (bool) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'stats_hot_hours'")->fetchColumn();
    $set('stats_hot_state', '');
    $tries = 0;
    do {
        $cron();
        $addClick(time() - 7200);
        check($hotTriggers() === 0 || $hotTable(), 'state lost: no trigger without its table');
    } while (!orbitraHotEnabled($pdo) && ++$tries < 5);
    check(orbitraHotEnabled($pdo), 'state lost: the rollup comes back');
    $pdo->exec('DROP TABLE stats_hot_hours');
    $cron();
    $addClick(time() - 7200);
    check($hotTriggers() === 0 || $hotTable(), 'table lost: the next tick takes the triggers off');
    for ($tries = 0; !orbitraHotEnabled($pdo) && $tries < 5; $tries++) {
        $cron();
    }
    $rebuild();
    $compare('after starting over', '~/7d$~');

    // --- next to the frozen rollup ---------------------------------------------
    $set('stats_raw_retention_days', '5');
    $pdo->exec('UPDATE stats_hot_hours SET built_at = 0');
    $cron();
    $frozen = (int) $pdo->query("SELECT value FROM settings WHERE key = 'stats_frozen_through_hour'")->fetchColumn();
    check($frozen > 0 && $hours("hour_utc <= $frozen") === 0 && $hours('state = 1') > 100, 'frozen hours leave the recent rollup, the others are ready');
    $compare('across the freeze seam');

    // --- a half-hour timezone --------------------------------------------------
    $pdo->exec("UPDATE users SET timezone = 'Asia/Kolkata'");
    $compare('in a half-hour timezone', '~/(7d|today|custom|dates)$|report/(country|day|hour|sub_id_1)$|^trends|^cohort|^insights~');

    // --- lost triggers, switching off --------------------------------------------
    $pdo->exec('DROP TRIGGER hot_event_conv');
    check(orbitraHotEnabled($pdo) === false, 'without its triggers the rollup is not used');
    $cron();
    check((int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name LIKE 'hot_%'")->fetchColumn() === 0, 'the cron first takes the other triggers off');
    $log = $cron();
    check(orbitraHotEnabled($pdo) === true && $hours('state = 1') > 100, 'and then starts it from scratch' . (orbitraHotEnabled($pdo) ? '' : "\n$log"));
    $set('stats_hot_rollup', 'off');
    $cron();
    check($hours('1') === 0 && orbitraHotEnabled($pdo) === false, 'off: not used any more');
    $cron();
    check((int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name LIKE '%stats_hot%' OR name LIKE 'hot_%'")->fetchColumn() === 0,
        'a tick later the tables and triggers are gone');
} catch (\Throwable $e) {
    check(false, 'unexpected exception: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $harness->stop();
}

echo $failures === 0 ? "Hot stats tests passed\n" : "$failures check(s) FAILED\n";
exit($failures === 0 ? 0 : 1);
