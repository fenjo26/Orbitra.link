<?php
/**
 * Analytics → Insights (action=analytics_insights): every report over seeded
 * clicks with known answers, campaign scope, hidden finances, bad input.
 *
 * Usage: php tests/analytics_insights_test.php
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
$harness->useProductionRouter();
$harness->start();
try {
    $pdo = $harness->getPdo();
    $pdo->exec("INSERT INTO campaigns (id, name, alias, token, state, is_archived) VALUES
        (750001, 'Winner', 'ins1', 'instok1', 'active', 0), (750002, 'Loser', 'ins2', 'instok2', 'active', 0),
        (750003, 'Even', 'ins3', 'instok3', 'active', 0), (750004, 'Foreign', 'ins4', 'instok4', 'active', 0),
        (750005, 'Daily', 'ins5', 'instok5', 'active', 0)");
    $n = 0;
    $click = static function (int $cid, string $at, array $o = []) use ($pdo, &$n): string {
        static $st = null, $cv = null;
        $st ??= $pdo->prepare('INSERT INTO clicks (id, campaign_id, offer_id, landing_id, offer_at, ip, created_at, is_safe_page, cost, is_conversion, ad_ref, parameters_json)
                               VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?)');
        $cv ??= $pdo->prepare('INSERT INTO conversions (click_id, tid, status, payout, campaign_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $id = 'ins-' . (++$n);
        $st->execute([$id, $cid, $o['offer'] ?? null, $o['landing'] ?? null, $o['offer_at'] ?? null, '10.1.' . intdiv($n, 250) . '.' . ($n % 250),
            $at, $o['cost'] ?? 0, isset($o['pay']) ? 1 : 0, $o['ad'] ?? null, json_encode($o['params'] ?? new stdClass())]);
        if (isset($o['pay'])) {
            $when = gmdate('Y-m-d H:i:s', strtotime($at . ' UTC') + ($o['delay'] ?? 300));
            $cv->execute([$id, 't' . $n, $o['status'] ?? 'sale', $o['pay'], $cid, $when, $when]);
        }
        return $id;
    };

    $users = static function (string $name, string $role, array $perm) use ($pdo): string {
        $pdo->prepare('INSERT INTO users (username, password, role, is_active, permissions_json) VALUES (?, ?, ?, 1, ?)')
            ->execute([$name, password_hash('x', PASSWORD_DEFAULT), $role, json_encode($perm)]);
        $key = 'key_' . $name . bin2hex(random_bytes(6));
        $pdo->prepare('INSERT INTO user_api_keys (user_id, api_key, key_name, permissions) VALUES (?, ?, ?, ?)')
            ->execute([(int) $pdo->lastInsertId(), $key, $name, 'read']);
        return $key;
    };
    $admin = $users('insadmin', 'admin', []);
    $raw = static function (string $key, array $q) use ($harness): array {
        $r = $harness->getWithHeaders('/api.php?' . http_build_query($q + ['action' => 'analytics_insights', 'timezone' => 'UTC']), ['Authorization: Bearer ' . $key]);
        return json_decode($r['body'], true) ?: ['status' => 'bad', 'body' => substr($r['body'], 0, 600), 'code' => $r['code']];
    };
    $get = static function (array $q, array $campaigns) use ($raw, $admin): array {
        $r = $raw($admin, $q + ['filters' => json_encode([['field' => 'campaign_id', 'operator' => 'in', 'value' => implode(',', $campaigns)]])]);
        if (($r['status'] ?? '') !== 'success') {
            echo json_encode($r) . "\n";
        }
        return $r['data']['data'] ?? [];
    };
    $abc = [750001, 750002, 750003];

    // Payout 10. Winner: 20 sales for 100; Loser: 1 sale for 100; Even: 10 for 100.
    $pdo->beginTransaction();
    foreach ([[750001, 20], [750002, 1], [750003, 10]] as [$cid, $sales]) {
        for ($i = 0; $i < 200; $i++) {
            $click($cid, sprintf('2026-06-%02d %02d:15:00', 1 + $i % 10, $i % 24), ['cost' => 0.5, 'offer' => $cid] + ($i < $sales ? ['pay' => 10, 'delay' => $i === 0 ? 200000 : 300] : []));
        }
    }
    $pdo->commit();
    $range = ['date_from' => '2026-06-01', 'date_to' => '2026-06-10'];

    // --- advice
    $a = $get(['report' => 'advice'] + $range, $abc);
    $by = array_column($a['rows'] ?? [], null, 'name');
    check(($by['Winner']['verdict'] ?? '') === 'scale', 'advice: 20 sales where 10 break even → scale');
    check(($by['Loser']['verdict'] ?? '') === 'stop' && $by['Loser']['reason'] === 'loses_money', 'advice: 1 sale where 10 are needed → stop');
    check(($by['Even']['verdict'] ?? '') === 'wait', 'advice: break-even → wait');
    check(($a['wasted_cost'] ?? 0) == 90 && ($by['Winner']['roi'] ?? 0) == 100, 'advice: loss and ROI');

    // One large payout among cheap leads is a profit, not a loss.
    $pdo->beginTransaction();
    foreach ([[750001, 100, 5, 200], [750002, 1, 500, 200], [750003, 0, 0, 100]] as [$cid, $paid, $sum, $cost]) {
        for ($i = 0; $i < 200; $i++) {
            $click($cid, '2025-08-05 12:00:00', ['cost' => $cost / 200] + ($i < $paid ? ['pay' => $sum] : []));
        }
    }
    $pdo->commit();
    $mix = $get(['report' => 'advice', 'date_from' => '2025-08-01', 'date_to' => '2025-08-10'], $abc);
    $mb = array_column($mix['rows'], null, 'id');
    check($mb['750002']['verdict'] === 'wait' && $mb['750003']['verdict'] === 'stop' && $mix['wasted_cost'] == 100, 'advice: a profitable row is never stopped nor subtracted from the loss');

    // --- rejected conversions are not income
    $click(750003, '2026-06-02 10:00:00', ['pay' => 1000, 'status' => 'rejected']);
    $a = $get(['report' => 'advice'] + $range, [750003]);
    check(($a['rows'][0]['revenue'] ?? 0) == 100, 'advice: a rejected conversion brings no revenue');

    // --- significance
    $s = $get(['report' => 'significance'] + $range, $abc);
    $sb = array_column($s['rows'] ?? [], null, 'id');
    check(($sb['750001']['verdict'] ?? '') === 'leader' && ($sb['750002']['verdict'] ?? '') === 'worse', 'significance: 20/200 beats 1/200');
    check(($sb['750003']['verdict'] ?? '') === 'unclear' && $s['verdict'] === 'unclear' && $s['more_clicks_needed'] > 0, 'significance: 20/200 vs 11/201 is not proven, more clicks named');
    $s2 = $get(['report' => 'significance'] + $range, [750001, 750002]);
    check(($s2['verdict'] ?? '') === 'winner', 'significance: a clear pair has a winner');

    $pdo->beginTransaction();
    foreach ([[1, 200, 30], [2, 28, 15]] as [$offer, $n1, $k1]) {
        for ($i = 0; $i < $n1; $i++) {
            $click(750001, '2025-08-15 12:00:00', ['offer' => $offer] + ($i < $k1 ? ['pay' => 1] : []));
        }
    }
    $pdo->commit();
    $fresh = $get(['report' => 'significance', 'date_from' => '2025-08-14', 'date_to' => '2025-08-16'], [750001]);
    check($fresh['verdict'] === 'unclear' && array_column($fresh['rows'], 'verdict', 'id')['2'] === 'little_data', 'significance: a fresh variant that converts better is not "worse"');

    // --- delay
    $d = $get(['report' => 'delay'] + $range, [750001]);
    check(($d['conversions'] ?? 0) === 20 && $d['buckets'][0]['count'] === 19 && $d['buckets'][4]['count'] === 1, 'delay: 19 within 10 minutes, one after 2.3 days');
    check(abs(($d['minutes']['p50'] ?? 0) - 5) < 0.2, 'delay: median 5 minutes');

    // --- payback: 200 clicks for 100, 190 at once, 10 more on day 2–3
    $p = $get(['report' => 'payback'] + $range, [750001]);
    $pd = array_column($p['points'] ?? [], null, 'day');
    check(($pd[0]['returned_pct'] ?? 0) == 190 && ($pd[3]['returned_pct'] ?? 0) == 200 && $p['payback_day'] === 0, 'payback: 190% on day 0, 200% by day 3');

    // --- heatmap
    $h = $get(['report' => 'heatmap', 'timezone' => 'Europe/Moscow'] + ['date_from' => '2026-06-01', 'date_to' => '2026-06-11'], [750001]);
    check(array_sum(array_column($h['cells'] ?? [], 'clicks')) === 200 && array_sum($h['weekday_days'] ?? []) === 11, 'heatmap: every click lands in a cell');
    $w = $get(['report' => 'heatmap'] + $range, [750001]);
    $cell = array_values(array_filter($w['cells'] ?? [], static fn($c) => $c['weekday'] === 1 && $c['hour'] === 0));
    check(($cell[0]['clicks'] ?? 0) > 0, 'heatmap: 2026-06-01 00:15 is Monday, hour 0');

    // --- funnel: two periods of 10 days, the landing got worse
    $pdo->beginTransaction();
    foreach ([['2026-05', 100], ['2026-04', 200]] as [$m, $pass]) {
        for ($i = 0; $i < 400; $i++) {
            $day = $m === '2026-05' ? 11 + $i % 10 : 1 + $i % 10;
            $at = sprintf('2026-05-%02d 12:00:00', $day);
            $click(750003, $at, ['landing' => 5] + ($i < $pass ? ['offer_at' => $at] : []) + ($i < 40 ? ['pay' => 10, 'status' => $i < 10 ? 'sale' : 'lead'] : []));
        }
    }
    $pdo->commit();
    $f = $get(['report' => 'funnel', 'date_from' => '2026-05-11', 'date_to' => '2026-05-20'], [750003]);
    $fs = array_column($f['steps'] ?? [], null, 'key');
    check([$fs['clicks']['count'], $fs['offer']['count'], $fs['conversion']['count'], $fs['sale']['count']] === [400, 100, 40, 10], 'funnel: steps');
    check($fs['offer']['rate'] == 25 && $fs['offer']['prev_rate'] == 50 && $f['worst_drop']['key'] === 'offer', 'funnel: the step that got worse is named');

    // --- fatigue: ad A fell from 10% to 3%, ad B did not
    $pdo->beginTransaction();
    foreach ([['A', 7, 30], ['A', 0, 9], ['B', 7, 30], ['B', 0, 28]] as [$ad, $shift, $k]) {
        for ($i = 0; $i < 300; $i++) {
            $click(750002, sprintf('2026-03-%02d 12:00:00', 8 - $shift + $i % 7), ['ad' => 'ad-' . $ad, 'cost' => 0.1] + ($i < $k ? ['pay' => 5] : []));
        }
    }
    $pdo->commit();
    $pdo->exec("INSERT INTO ad_entities (platform, level, external_id, name, status, last_seen_at) VALUES ('facebook', 'ad', 'ad-A', 'Ad A', 'ACTIVE', datetime('now'))");
    $t = $get(['report' => 'fatigue', 'date_from' => '2026-03-08', 'date_to' => '2026-03-14'], [750002]);
    $tb = array_column($t['rows'] ?? [], null, 'id');
    check(($tb['ad-A']['verdict'] ?? '') === 'tired' && $tb['ad-A']['reasons'] === ['cr'] && $tb['ad-A']['name'] === 'Ad A', 'fatigue: the ad that fell is tired');
    check(($tb['ad-B']['verdict'] ?? '') === 'ok', 'fatigue: the steady ad is fine');

    // --- fatigue: slow conversions. Same CR, but the recent ones have not arrived yet.
    $pdo->beginTransaction();
    foreach ([0, 7] as $back) {
        for ($i = 0; $i < 400; $i++) {
            $ts = time() - ($back + ($i % 7)) * 86400 - 3600 - $i;
            $late = $ts + 3 * 86400 > time();
            $click(750005, gmdate('Y-m-d H:i:s', $ts), ['ad' => 'ad-slow'] + ($i % 8 === 0 && !$late ? ['pay' => 5, 'delay' => 3 * 86400] : []));
        }
    }
    $pdo->commit();
    $slow = $get(['report' => 'fatigue', 'date_from' => gmdate('Y-m-d', time() - 6 * 86400), 'date_to' => gmdate('Y-m-d')], [750005]);
    check(!in_array($slow['rows'][0]['verdict'] ?? '', ['tired', 'watch'], true), 'fatigue: conversions still on their way are not a drop (' . json_encode($slow['rows'][0] ?? null) . ')');
    $pdo->exec('DELETE FROM conversions WHERE campaign_id = 750005');
    $pdo->exec('DELETE FROM clicks WHERE campaign_id = 750005');

    // --- forecast: 10 clicks a day, 20 on Saturdays, for 6 weeks
    $pdo->beginTransaction();
    for ($d = 42; $d >= 1; $d--) {
        $day = gmdate('Y-m-d', time() - $d * 86400);
        $count = gmdate('w', strtotime($day)) === '6' ? 20 : 10;
        for ($i = 0; $i < $count; $i++) {
            $click(750005, "$day 10:00:00", ['cost' => 1] + ($i === 0 ? ['pay' => 15] : []));
        }
    }
    $pdo->commit();
    $f = $get(['report' => 'forecast', 'horizon' => 7], [750005]);
    check(($f['enough_data'] ?? false) === true && abs($f['totals']['clicks'] - 80) < 6, 'forecast: a week of 80 clicks (' . json_encode($f['totals']['clicks'] ?? null) . ')');
    $sat = array_values(array_filter($f['days'] ?? [], static fn($x) => gmdate('w', strtotime($x['date'])) === '6'))[0]['clicks'] ?? 0;
    check($sat > 16, "forecast: Saturday stays the strong day ($sat)");
    check($f['totals']['low_clicks'] <= $f['totals']['clicks'] && $f['totals']['clicks'] <= $f['totals']['high_clicks'], 'forecast: the range contains the estimate');
    check(abs($f['totals']['profit'] - ($f['totals']['revenue'] - $f['totals']['cost'])) < 0.05, 'forecast: profit = revenue − cost');
    $short = $get(['report' => 'forecast'], [750001]);
    check(($short['enough_data'] ?? null) === false, 'forecast: no recent history → no forecast');

    // --- summary, dimensions by URL parameter
    $m = $get(['report' => 'summary'] + $range, $abc);
    check(isset($m['advice'], $m['hours'], $m['funnel'], $m['fatigue'], $m['delay'], $m['forecast']) && $m['advice']['stop'][0]['name'] === 'Loser', 'summary: all blocks');
    $click(750001, '2026-06-03 10:00:00', ['cost' => 60, 'params' => ['ad_name' => 'New Leads Ad 6']]);
    $a = $get(['report' => 'advice', 'dimension' => 'param_ad_name'] + $range, [750001]);
    check(($a['rows'][0]['name'] ?? '') === 'New Leads Ad 6' && $a['rows'][0]['verdict'] === 'stop' && $a['rows'][0]['reason'] === 'spend_no_sales', 'advice: by ad name, spend without a sale');

    // --- organic: page A grew, page B fell, C is steady; channels by referrer
    $pdo->beginTransaction();
    foreach ([['A', 100, 40], ['B', 30, 90], ['C', 50, 52]] as [$page, $now, $was]) {
        foreach ([[$now, 15], [$was, 5]] as [$count, $d0]) {
            for ($i = 0; $i < $count; $i++) {
                $ref = $i % 5 === 0 ? 'https://chatgpt.com/' : ($i % 5 === 1 ? '' : 'https://www.google.de/');
                $click(750005, sprintf('2026-01-%02d 12:00:00', $d0 + $i % 10), ['params' => ['entry_url' => "https://site.com/$page?utm=$i", 'se_referrer' => $ref]] + ($i < 5 && $d0 === 15 ? ['pay' => 2] : []));
            }
        }
    }
    $pdo->commit();
    $o = $get(['report' => 'organic', 'date_from' => '2026-01-15', 'date_to' => '2026-01-24'], [750005]);
    $ob = array_column($o['rows'] ?? [], null, 'id');
    check(array_map(static fn($p) => $ob["https://site.com/$p"]['verdict'] ?? null, ['A', 'B', 'C']) === ['grew', 'fell', 'steady'], 'organic: pages that grew, fell and stayed');
    check(($ob['https://site.com/A']['change_pct'] ?? 0) == 150 && $o['fell'][0]['id'] === 'https://site.com/B', 'organic: change in percent, query string dropped');
    $ch = array_column($o['channels'] ?? [], 'clicks', 'key');
    check($ch === ['search' => 108, 'ai' => 36, 'social' => 0, 'email' => 0, 'site' => 0, 'tagged' => 0, 'direct' => 36] && $o['totals']['clicks'] === 180 && $o['totals']['prev_clicks'] === 182, 'organic: search, AI and direct visits ' . json_encode($ch));
    $o2 = $get(['report' => 'organic', 'dimension' => 'referrer_domain', 'date_from' => '2026-01-15', 'date_to' => '2026-01-24'], [750005]);
    check(array_column($o2['channels'], 'clicks', 'key') === $ch && $o2['unknown_clicks'] === 36 && $o2['rows'][0]['id'] === 'google.de', 'organic: by referrer, same channels');
    $sm = $get(['report' => 'summary', 'date_from' => '2026-01-15', 'date_to' => '2026-01-24'], [750005]);
    check(($sm['traffic'] ?? '') === 'free' && $sm['organic']['grew'][0]['id'] === 'https://site.com/A', 'summary: free traffic recognised, pages included');
    // One visit = several page clicks: search → page 1 → page 2 (converts there);
    // and a visitor who typed the address, where the header names the site itself.
    $visit = static function (string $ip, string $at, string $page, string $entry, ?string $ref, bool $pay = false) use ($pdo, $click): void {
        $params = ['page_url' => "https://www.shop.com/$page", 'entry_url' => "https://www.shop.com/$entry"] + ($ref !== null ? ['se_referrer' => $ref] : []);
        $id = $click(750005, $at, ['params' => $params] + ($pay ? ['pay' => 7] : []));
        $pdo->prepare("UPDATE clicks SET ip = ?, referer = 'https://www.shop.com/' WHERE id = ?")->execute([$ip, $id]);
    };
    for ($i = 0; $i < 10; $i++) {
        $visit("10.7.0.$i", '2025-11-05 10:00:00', 'one', 'one', 'https://www.google.com/');
        $visit("10.7.0.$i", '2025-11-05 10:05:00', 'two', 'one', 'https://shop.com/one', $i < 4);
        $visit("10.8.0.$i", '2025-11-05 11:00:00', 'one', 'one', null);
    }
    $vq = ['report' => 'organic', 'date_from' => '2025-11-01', 'date_to' => '2025-11-10'];
    $vr = $get($vq, [750005]);
    $vc = array_column($vr['channels'], null, 'key');
    check($vr['totals']['clicks'] === 20 && $vc['search']['clicks'] === 10 && $vc['direct']['clicks'] === 10 && $vc['site']['clicks'] === 0, 'organic: pages of one visit are one visit, typed-in visits are direct');
    check($vc['search']['conversions'] === 4 && $vc['search']['revenue'] == 28 && $vr['rows'][0]['conversions'] === 4 && count($vr['rows']) === 1, 'organic: a conversion on page two belongs to the search visit');
    $vn = $raw($admin, $vq + ['filters' => '[{"field":"campaign_id","operator":"equals","value":"750005"}]'])['data']['needs']['items'];
    check(in_array('one_visit', array_column($vn, 'key'), true), 'needs: advises one click per visit');

    // A tagged link in the real world: no referrer, no page, only the tag.
    for ($i = 0; $i < 30; $i++) {
        $click(750004, '2026-02-05 12:00:00', ['params' => ['utm_source' => $i < 25 ? 'wall by the metro' : 'flyer']]);
    }
    for ($i = 0; $i < 5; $i++) {
        $click(750004, '2026-02-06 12:00:00', ['params' => ['utm_source' => 'may', 'utm_medium' => 'email']]);
    }
    $tag = $get(['report' => 'organic', 'date_from' => '2026-02-01', 'date_to' => '2026-02-10'], [750004]);
    check($tag['dimension'] === 'param_utm_source' && $tag['rows'][0]['id'] === 'wall by the metro' && $tag['rows'][0]['clicks'] === 25
        && array_column($tag['channels'], 'clicks', 'key')['tagged'] === 30 && array_column($tag['channels'], 'clicks', 'key')['email'] === 5, 'organic: links with a tag, no site needed');
    require_once dirname(__DIR__) . '/core/AnalyticsInsights.php';
    $kinds = [];
    foreach (['google.com', 'google.co.uk', 'yandex.ru', 'ya.ru', 'mail.google.com', 'gemini.google.com', 't.me', 'some-site.com', 'notgoogle.com', ''] as $host) {
        $kinds[] = orbitraReferrerChannel($host);
    }
    check($kinds === ['search', 'search', 'search', 'search', 'email', 'ai', 'social', 'site', 'site', 'direct'], 'organic: referrer kinds ' . json_encode($kinds));

    // --- what is missing: said in words the panel can act on
    $needs = static function (array $q, int $cid) use ($raw, $admin): array {
        $n = $raw($admin, $q + ['filters' => json_encode([['field' => 'campaign_id', 'operator' => 'equals', 'value' => (string) $cid]])])['data']['needs'] ?? [];
        return [array_column($n['items'] ?? [], 'state', 'key'), $n['blocked'] ?? null, $n['no_spend'] ?? null];
    };
    check($needs(['report' => 'advice'] + $range, 750001) === [[], false, false], 'needs: nothing to set up when all is there');
    check($needs(['report' => 'advice'] + $range, 750004) === [['clicks' => 'missing'], true, null], 'needs: no clicks → only that');
    for ($i = 0; $i < 20; $i++) {
        $click(750004, '2026-06-05 10:00:00', ['offer' => 1] + ($i < 3 ? ['pay' => 5] : []));
    }
    check($needs(['report' => 'advice'] + $range, 750004) === [['cost' => 'missing'], true, true], 'needs: free traffic has no spend, the money report is blocked');
    check($needs(['report' => 'funnel'] + $range, 750004) === [[], false, true], 'needs: the funnel does not ask for spend');
    check($needs(['report' => 'fatigue'] + $range, 750004) === [['ad_id' => 'missing', 'conversions' => 'partial'], true, true], 'needs: fatigue asks for ad ids');
    check($needs(['report' => 'significance'] + $range, 750004) === [['variants' => 'missing', 'conversions' => 'partial'], true, true], 'needs: one offer is nothing to compare');
    check($needs(['report' => 'delay'] + $range, 750004) === [['conversions' => 'partial'], false, true], 'needs: few conversions are shown with a warning');
    check($needs(['report' => 'forecast'], 750004)[1] === true, 'needs: forecast without history is blocked');

    for ($i = 0; $i < 30; $i++) {
        $click(750004, '2025-07-05 12:00:00', ['params' => ['utm_source' => 'old']]);
    }
    $gone = $raw($admin, ['report' => 'organic', 'date_from' => '2025-07-11', 'date_to' => '2025-07-20', 'dimension' => 'param_utm_source', 'filters' => '[{"field":"campaign_id","operator":"equals","value":"750004"}]'])['data'];
    check($gone['needs']['blocked'] === false && $gone['data']['rows'][0]['verdict'] === 'fell', 'needs: traffic that fell to zero is shown, not hidden');

    // --- one click with broken JSON does not break a report
    $bad = $click(750004, '2026-02-07 12:00:00');
    $pdo->prepare("UPDATE clicks SET parameters_json = 'not json' WHERE id = ?")->execute([$bad]);
    check(($get(['report' => 'organic', 'date_from' => '2026-02-01', 'date_to' => '2026-02-10'], [750004])['totals']['clicks'] ?? 0) === 36, 'broken JSON in a click is skipped');

    // --- a safe page hit is not where a visit began
    $safe = $click(750004, '2025-06-05 10:00:00', ['params' => ['page_url' => 'https://s.com/safe', 'entry_url' => 'https://s.com/safe', 'se_referrer' => 'https://www.google.com/']]);
    $pdo->prepare('UPDATE clicks SET is_safe_page = 1, ip = ? WHERE id = ?')->execute(['10.99.0.1', $safe]);
    $pdo->exec("INSERT INTO streams (campaign_id, name, type, schema_type, schema_custom_json, is_active) VALUES (750004, 'c', 'regular', 'cloak', '{\"exclude_safe_from_reports\":true}', 1)");
    $next = $click(750004, '2025-06-05 10:05:00', ['pay' => 50, 'params' => ['page_url' => 'https://s.com/b', 'entry_url' => 'https://s.com/a', 'se_referrer' => 'https://s.com/a']]);
    $pdo->prepare('UPDATE clicks SET ip = ? WHERE id = ?')->execute(['10.99.0.1', $next]);
    $sp = $get(['report' => 'organic', 'date_from' => '2025-06-01', 'date_to' => '2025-06-10'], [750004]);
    check(array_column($sp['channels'], 'conversions', 'key')['search'] === 0 && $sp['totals']['conversions'] === 1, 'organic: a safe page hit gets no conversions');
    check([orbitraIsInternalMove('https://shop.com/', 'https://blog.shop.com/'), orbitraIsInternalMove('https://blog.shop.com/', 'https://shop.com/'), orbitraIsInternalMove('https://www.google.com/', 'https://sites.google.com/x')] === [1, 1, 0], 'internal moves: subdomains both ways, a search is not one');

    // --- bad input
    check(($raw($admin, ['report' => 'nope'])['code'] ?? '') === 'bad_report', 'unknown report is refused');
    check(($raw($admin, ['report' => 'advice', 'dimension' => 'x);--'])['code'] ?? '') === 'bad_dimension', 'unknown dimension is refused');
    foreach (['summary', 'organic', 'advice', 'heatmap', 'funnel', 'fatigue', 'significance', 'delay', 'payback', 'forecast'] as $r) {
        $e = $raw($admin, ['report' => $r, 'date_from' => '2020-01-01', 'date_to' => '2020-01-02', 'filters' => '[{"field":"campaign_id","operator":"equals","value":"1"}]']);
        check(($e['status'] ?? '') === 'success', "$r: no data is not an error" . (($e['status'] ?? '') === 'success' ? '' : ' ' . json_encode($e)));
    }

    // --- a restricted user: own campaigns only, no money verdicts
    $limited = $users('inslimited', 'user', ['campaigns' => ['access' => 'selected', 'items' => [750002]], 'finance' => ['show_costs' => false, 'show_revenue' => false, 'show_payout' => false]]);
    $r = $raw($limited, ['report' => 'heatmap'] + $range);
    check(($r['data']['data']['totals']['clicks'] ?? 0) === 200, 'scope: only the assigned campaign is counted');
    check(array_key_exists('revenue', $r['data']['data']['totals'] ?? []) && $r['data']['data']['totals']['revenue'] === null && $r['data']['data']['cells'][0]['roi'] === null, 'finance: hidden amounts are null');
    foreach (['summary', 'advice', 'payback'] as $name) {
        check(($raw($limited, ['report' => $name] + $range)['data']['data'] ?? null) === ['finance_hidden' => true], "finance: $name says nothing when money is hidden");
    }
    $r = $raw($limited, ['report' => 'forecast', 'filters' => '[]']);
    check(($r['status'] ?? '') === 'success', 'finance: the forecast still answers');
    $r = $raw($limited, ['report' => 'significance', 'dimension' => 'os'] + $range)['data'];
    check(array_key_exists('epc_leader', $r['data']) && $r['data']['epc_leader'] === null && $r['needs']['no_spend'] === null, 'finance: no hint about earnings or spend');
} catch (\Throwable $e) {
    check(false, 'unexpected exception: ' . $e->getMessage() . ' @' . $e->getLine());
} finally {
    $harness->stop();
}
echo $failures === 0 ? "Analytics insights tests passed\n" : "$failures check(s) FAILED\n";
exit($failures === 0 ? 0 : 1);
