<?php
// tests/campaign_changes_test.php
//
// Campaign change log (core/CampaignChanges.php, issue #27): save / list /
// delete, validation, the timeline's automatic events, campaign scope, and
// the before/after impact (by click date, windows clipped at neighbours).
// Run: php tests/campaign_changes_test.php

$repoRoot = dirname(__DIR__);
require_once $repoRoot . '/tests/lib/http.php';
require_once $repoRoot . '/core/CampaignChanges.php';

$failures = [];
$checks = 0;
$check = static function (string $name, $expected, $actual) use (&$failures, &$checks) {
    $checks++;
    if ($expected !== $actual) {
        $failures[] = "$name: expected " . var_export($expected, true) . ', got ' . var_export($actual, true);
    }
};

// --- pure helpers ----------------------------------------------------------
$check('toUtc Kyiv winter', '2026-01-10 10:00:00', CampaignChanges::toUtc('2026-01-10 12:00', 'Europe/Kyiv'));
$check('toUtc ISO T form', '2026-07-10 09:30:00', CampaignChanges::toUtc('2026-07-10T12:30', 'Europe/Kyiv'));
$check('toUtc garbage', null, CampaignChanges::toUtc('yesterday', 'UTC'));
$check('toLocal back', '2026-07-10 12:30:00', CampaignChanges::toLocal('2026-07-10 09:30:00', 'Europe/Kyiv'));
[, $e] = CampaignChanges::normalize(['title' => ''], 'UTC');
$check('empty title rejected', 'title_required', $e);
[, $e] = CampaignChanges::normalize(['title' => 'x', 'changed_at' => gmdate('Y-m-d H:i', time() + 7200)], 'UTC');
$check('future time rejected', 'future_time', $e);
[$r] = CampaignChanges::normalize(['title' => 'x', 'category' => 'nonsense'], 'UTC');
$check('unknown category -> other', 'other', $r['category']);

$harness = new OrbitraTestHarness($repoRoot);
$harness->useProductionRouter();
$harness->start();

try {
    $pdo = $harness->getPdo();
    $pdo->exec("UPDATE users SET timezone = 'UTC'");
    $insertUser = static function (string $u, string $role, array $perms) use ($pdo) {
        $pdo->prepare("INSERT INTO users (username, password, role, is_active, permissions_json, timezone) VALUES (?, ?, ?, 1, ?, 'UTC')")
            ->execute([$u, password_hash('pass123', PASSWORD_DEFAULT), $role, json_encode($perms ?: new stdClass())]);
        return (int) $pdo->lastInsertId();
    };
    $login = static function (string $u) use ($harness) {
        try { $harness->getPdo()->exec('DELETE FROM rate_limits'); } catch (\Throwable $e) {}
        $resp = $harness->postWithHeaders('/api.php?action=login', json_encode(['username' => $u, 'password' => 'pass123']), ['Content-Type: application/json']);
        $body = json_decode($resp['body'], true);
        preg_match('/ORBITRASESSID=([^;]+)/', $resp['headers']['Set-Cookie'] ?? '', $m);
        return ['Cookie' => 'ORBITRASESSID=' . ($m[1] ?? ''), 'X-CSRF-TOKEN' => $body['data']['csrf_token'] ?? ''];
    };
    $get = static function (string $q, array $ctx) use ($harness) {
        $r = $harness->getWithHeaders("/api.php?action=$q", ['Cookie: ' . $ctx['Cookie']]);
        return json_decode($r['body'], true) ?: ['_raw' => $r['body'], '_code' => $r['code']];
    };
    $post = static function (string $a, array $ctx, array $payload) use ($harness) {
        $r = $harness->postWithHeaders("/api.php?action=$a", json_encode($payload),
            ['Cookie: ' . $ctx['Cookie'], 'X-CSRF-TOKEN: ' . $ctx['X-CSRF-TOKEN'], 'Content-Type: application/json']);
        return json_decode($r['body'], true) ?: ['_raw' => $r['body'], '_code' => $r['code']];
    };

    $adminId = $insertUser('cc_admin', 'admin', []);
    $admin = $login('cc_admin');

    $pdo->exec("INSERT INTO campaigns (name, alias, token, state) VALUES ('CC main', 'ccmain', 'cctok1', 'active')");
    $cid = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO campaigns (name, alias, token, state) VALUES ('CC other', 'ccother', 'cctok2', 'active')");
    $cid2 = (int) $pdo->lastInsertId();

    // Traffic: 200 clicks in the 24h before the change (CR 5%), 200 after (CR 10%).
    $t = time() - 5 * 86400; // change 5 days ago: the after window is closed and mature
    $changeAt = gmdate('Y-m-d H:i:s', $t);
    $ins = $pdo->prepare("INSERT INTO clicks (id, campaign_id, ip, created_at, cost) VALUES (?, ?, '1.1.1.1', ?, 0.1)");
    $conv = $pdo->prepare("INSERT INTO conversions (click_id, status, payout, campaign_id, created_at) VALUES (?, ?, 10, ?, ?)");
    for ($i = 0; $i < 200; $i++) {
        $ts = gmdate('Y-m-d H:i:s', $t - 3600 * 20 + $i * 60);
        $ins->execute(["b$i", $cid, $ts]);
        if ($i % 20 === 0) {
            $conv->execute(["b$i", 'sale', $cid, gmdate('Y-m-d H:i:s', $t + 86400 * 2)]); // late postback, still "before"
        }
        $ts = gmdate('Y-m-d H:i:s', $t + 3600 + $i * 60);
        $ins->execute(["a$i", $cid, $ts]);
        if ($i % 10 === 0) {
            $conv->execute(["a$i", 'lead', $cid, $ts]);
        }
    }

    // --- save ------------------------------------------------------------
    $saved = $post('campaign_change_save', $admin, [
        'campaign_id' => $cid, 'category' => 'bid', 'title' => 'CPC 0.12 → 0.15',
        'note' => 'raised bid', 'changed_at' => gmdate('Y-m-d H:i:s', $t), 'payload' => ['old' => 0.12, 'new' => 0.15],
    ]);
    $check('save ok', 'success', $saved['status'] ?? null);
    $chId = (int) ($saved['data']['id'] ?? 0);
    $check('save returns author', 'cc_admin', $saved['data']['author'] ?? null);
    $check('save keeps UTC', $changeAt, $saved['data']['changed_at'] ?? null);
    $check('save payload', 0.15, $saved['data']['payload']['new'] ?? null);
    $foreignStream = $post('campaign_change_save', $admin, ['campaign_id' => $cid, 'title' => 'x', 'stream_id' => 999999]);
    $check('stream of another campaign dropped', true, array_key_exists('stream_id', $foreignStream['data'] ?? []) && $foreignStream['data']['stream_id'] === null);
    $noTitle = $post('campaign_change_save', $admin, ['campaign_id' => $cid, 'title' => ' ']);
    $check('blank title error', 'title_required', $noTitle['code'] ?? null);

    // --- timeline + auto events -----------------------------------------
    $pdo->prepare("INSERT INTO campaign_rule_log (rule_id, campaign_id, rule_name, target_type, target_id, target_name, action, status, message, created_at)
        VALUES (1, ?, 'Stop bad offer', 'offers', 5, 'Offer X', 'disable_item', 'ok', 'CR < 1%', ?)")->execute([$cid, gmdate('Y-m-d H:i:s', $t + 7200)]);
    $pdo->prepare("INSERT INTO campaign_rule_log (rule_id, campaign_id, rule_name, target_type, target_id, target_name, action, status, message, created_at)
        VALUES (1, ?, 'Notify', 'campaign', 0, '', 'notify', 'notified', '', ?)")->execute([$cid, gmdate('Y-m-d H:i:s', $t + 7300)]);
    $pdo->prepare("INSERT INTO audit_logs (action, resource, resource_id, context, created_at) VALUES ('UPDATE', 'Campaign', ?, 'State: paused (panel toggle)', ?)")
        ->execute([(string) $cid, gmdate('Y-m-d H:i:s', $t + 7400)]);

    $from = gmdate('Y-m-d', $t - 86400);
    $to = gmdate('Y-m-d');
    $tl = $get("campaign_changes&campaign_id=$cid&date_from=$from&date_to=$to", $admin);
    $items = $tl['data']['items'] ?? [];
    $kinds = array_count_values(array_map(static fn($i) => $i['kind'] . ':' . $i['source'], $items));
    $check('timeline manual entries', 2, $kinds['manual:manual'] ?? 0);
    $check('rule that acted is an event', 1, $kinds['auto:rule'] ?? 0);
    $check('state toggle is an event', 1, $kinds['auto:action'] ?? 0);
    $check('timeline oldest first', $changeAt, $items[0]['changed_at'] ?? null);
    $noAuto = $get("campaign_changes&campaign_id=$cid&auto=0", $admin)['data']['items'] ?? [];
    $check('auto=0 hides events', 0, count(array_filter($noAuto, static fn($i) => $i['kind'] === 'auto')));
    $outside = $get("campaign_changes&campaign_id=$cid&date_from=" . gmdate('Y-m-d', $t - 30 * 86400) . '&date_to=' . gmdate('Y-m-d', $t - 20 * 86400), $admin)['data']['items'] ?? [];
    $check('date bounds respected', 0, count($outside));

    // --- impact ----------------------------------------------------------
    $imp = $get("campaign_change_impact&campaign_id=$cid&id=$chId&window=24", $admin);
    $row = $imp['data']['rows'][0]['impact'] ?? [];
    $check('impact before clicks', 200, $row['before']['clicks'] ?? null);
    $check('impact after clicks', 200, $row['after']['clicks'] ?? null);
    $check('late postback counts for its click (before)', 10, $row['before']['conversions'] ?? null);
    $check('impact after conversions', 20, $row['after']['conversions'] ?? null);
    $check('CR delta +100%', 100.0, (float) ($row['delta']['cr'] ?? -1));
    $check('after window closed', true, $row['after_closed'] ?? null);
    $check('mature after 5 days', false, $row['settling'] ?? null);
    $check('approve before 100%', 100.0, (float) ($row['before']['approve'] ?? -1));

    // Neighbour clipping: a second change 2h after the first clips its after window.
    $second = $post('campaign_change_save', $admin, ['campaign_id' => $cid, 'title' => 'new creative', 'category' => 'creative',
        'changed_at' => gmdate('Y-m-d H:i:s', $t + 7200)]);
    $imp2 = $get("campaign_change_impact&campaign_id=$cid&id=$chId&window=24", $admin)['data']['rows'][0]['impact'] ?? [];
    $check('after clipped at next change', true, $imp2['after']['clipped'] ?? null);
    $check('clipped after is 2h', 2.0, (float) ($imp2['after']['hours'] ?? 0));
    // A 30-day window over 20 hours of "before" traffic starts at the first
    // click, so the per-hour volumes stay comparable.
    $wide = $get("campaign_change_impact&campaign_id=$cid&id=$chId&window=720", $admin)['data']['rows'][0]['impact'] ?? [];
    $check('30d before window starts at the first click', 20.0, (float) ($wide['before']['hours'] ?? 0));
    $check('30d before clipped flag', true, $wide['before']['clipped'] ?? null);
    $check('clicks per hour comparable (before 10/h vs after 30/h, after clipped at the 2h neighbour)', 200.0, (float) ($wide['delta']['clicks'] ?? 0));
    $table = $get("campaign_change_impact&campaign_id=$cid&window=72", $admin)['data']['rows'] ?? [];
    $check('impact table has every manual change', 3, count($table));

    // A fresh change: after window still open → settling.
    $fresh = $post('campaign_change_save', $admin, ['campaign_id' => $cid2, 'title' => 'just now']);
    $impF = $get("campaign_change_impact&campaign_id=$cid2&id=" . (int) $fresh['data']['id'] . '&window=24', $admin)['data']['rows'][0]['impact'] ?? [];
    // That campaign has no clicks at all yet: "no traffic", not "settling".
    $check('fresh change without traffic: no_data', true, $impF['no_data'] ?? null);
    $check('fresh change without traffic: not settling', false, $impF['settling'] ?? null);
    // With traffic around it, a fresh change is settling.
    $pdo->prepare("INSERT INTO clicks (id, campaign_id, ip, created_at) VALUES ('fresh-b', ?, '3.3.3.3', ?)")->execute([$cid2, gmdate('Y-m-d H:i:s', time() - 3600)]);
    $fresh2 = $post('campaign_change_save', $admin, ['campaign_id' => $cid2, 'title' => 'fresh with traffic']);
    $impF2 = $get("campaign_change_impact&campaign_id=$cid2&id=" . (int) $fresh2['data']['id'] . '&window=24', $admin)['data']['rows'][0]['impact'] ?? [];
    $check('fresh change with traffic: settling', true, $impF2['settling'] ?? null);
    $check('fresh change after open', false, $impF['after_closed'] ?? null);

    // --- scope -----------------------------------------------------------
    $insertUser('cc_scoped', 'user', ['campaigns' => ['access' => 'selected', 'mode' => 'full', 'groups' => [], 'items' => [$cid2]]]);
    $scoped = $login('cc_scoped');
    $all = $get('campaign_changes&auto=0', $scoped);
    $seen = array_values(array_unique(array_map(static fn($i) => $i['campaign_id'], $all['data']['items'] ?? [])));
    $check('scoped user sees only their campaign', [$cid2], $seen);
    $check('scoped user: foreign campaign log refused', 'error', $get("campaign_changes&campaign_id=$cid", $scoped)['status'] ?? null);
    $check('scoped user: foreign save refused', 'error', $post('campaign_change_save', $scoped, ['campaign_id' => $cid, 'title' => 'x'])['status'] ?? null);
    $check('scoped user: foreign impact refused', 'error', $get("campaign_change_impact&campaign_id=$cid", $scoped)['status'] ?? null);

    // --- offers, landings, sources (the same log for any object) ---------
    $pdo->exec("INSERT INTO offers (name, url, state) VALUES ('CC offer', 'https://x.test/o', 'active')");
    $oid = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO offers (name, url, state) VALUES ('CC other offer', 'https://x.test/o2', 'active')");
    $oid2 = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO landings (name, url, type, state) VALUES ('CC landing', 'https://x.test/l', 'external', 'active')");
    $lid = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO traffic_sources (name) VALUES ('CC source')");
    $sid = (int) $pdo->lastInsertId();
    // Offer traffic through two campaigns: its before/after counts both.
    $insO = $pdo->prepare("INSERT INTO clicks (id, campaign_id, offer_id, ip, created_at) VALUES (?, ?, ?, '2.2.2.2', ?)");
    for ($i = 0; $i < 30; $i++) {
        $insO->execute(["ob$i", $i % 2 ? $cid : $cid2, $oid, gmdate('Y-m-d H:i:s', $t - 3600 * 10 + $i * 60)]);
        $insO->execute(["oa$i", $i % 2 ? $cid : $cid2, $oid, gmdate('Y-m-d H:i:s', $t + 600 + $i * 60)]);
    }
    $offerSave = $post('campaign_change_save', $admin, ['entity_type' => 'offer', 'entity_id' => $oid, 'category' => 'offer',
        'title' => 'Payout 18 → 20', 'changed_at' => $changeAt, 'stream_id' => 5]);
    $check('offer entry saved', 'success', $offerSave['status'] ?? null);
    $check('offer entry type', 'offer', $offerSave['data']['entity_type'] ?? null);
    $check('offer entry name', 'CC offer', $offerSave['data']['entity_name'] ?? null);
    $check('stream ignored for an offer', true, array_key_exists('stream_id', $offerSave['data'] ?? []) && $offerSave['data']['stream_id'] === null);
    $check('offer entry is not a campaign entry', true, array_key_exists('campaign_id', $offerSave['data'] ?? []) && $offerSave['data']['campaign_id'] === null);
    $check('landing entry saved', 'success', $post('campaign_change_save', $admin, ['entity_type' => 'landing', 'entity_id' => $lid, 'title' => 'New headline'])['status'] ?? null);
    $check('source entry saved', 'success', $post('campaign_change_save', $admin, ['entity_type' => 'source', 'entity_id' => $sid, 'title' => 'Raised bid in the network'])['status'] ?? null);
    $check('unknown object refused', 'error', $post('campaign_change_save', $admin, ['entity_type' => 'offer', 'entity_id' => 999999, 'title' => 'x'])['status'] ?? null);
    $check('write without an object refused', 'error', $post('campaign_change_save', $admin, ['entity_type' => 'all', 'title' => 'x'])['status'] ?? null);
    $offerImp = $get("campaign_change_impact&entity_type=offer&entity_id=$oid&window=24", $admin)['data']['rows'][0]['impact'] ?? [];
    $check('offer impact counts its clicks across campaigns (before)', 30, $offerImp['before']['clicks'] ?? null);
    $check('offer impact counts its clicks across campaigns (after)', 30, $offerImp['after']['clicks'] ?? null);
    $offerLog = $get("campaign_changes&entity_type=offer&entity_id=$oid", $admin)['data']['items'] ?? [];
    $check('offer log has only its own entry', ['Payout 18 → 20'], array_column($offerLog, 'title'));
    $check('another offer has an empty log', [], $get("campaign_changes&entity_type=offer&entity_id=$oid2", $admin)['data']['items'] ?? null);

    // entity_type=all: everything the caller sees; *_ids narrow it.
    $allTypes = array_values(array_unique(array_column($get('campaign_changes&auto=0', $admin)['data']['items'] ?? [], 'entity_type')));
    sort($allTypes);
    $check('all: every type', ['campaign', 'landing', 'offer', 'source'], $allTypes);
    $onlyOffers = $get("campaign_changes&entity_type=all&offer_ids=$oid&auto=0", $admin)['data']['items'] ?? [];
    $check('all + offer_ids: that offer only', ['offer'], array_values(array_unique(array_column($onlyOffers, 'entity_type'))));
    $overview = $get('campaign_change_impact&entity_type=all&window=24', $admin)['data']['rows'] ?? [];
    $check('overview impact spans types', true, count(array_unique(array_map(static fn($r) => $r['change']['entity_type'], $overview))) >= 3);

    // Access follows the object's resource.
    $insertUser('cc_offers_only', 'user', ['campaigns' => ['access' => 'none'], 'offers' => ['access' => 'full']]);
    $oo = $login('cc_offers_only');
    $check('no campaigns access: campaign log refused', 403, $harness->getWithHeaders("/api.php?action=campaign_changes&campaign_id=$cid", ['Cookie: ' . $oo['Cookie']])['code']);
    $check('no campaigns access: offer log allowed', 'success', $get("campaign_changes&entity_type=offer&entity_id=$oid", $oo)['status'] ?? null);
    $ooAll = array_values(array_unique(array_column($get('campaign_changes&auto=0', $oo)['data']['items'] ?? [], 'entity_type')));
    sort($ooAll);
    $check('no campaigns access: all mode drops campaigns', false, in_array('campaign', $ooAll, true));
    $check('offers user can record on an offer', 'success', $post('campaign_change_save', $oo, ['entity_type' => 'offer', 'entity_id' => $oid, 'title' => 'x'])['status'] ?? null);
    $insertUser('cc_offers_ro', 'user', ['offers' => ['access' => 'read']]);
    $oro = $login('cc_offers_ro');
    $roOffer = $harness->postWithHeaders('/api.php?action=campaign_change_save', json_encode(['entity_type' => 'offer', 'entity_id' => $oid, 'title' => 'x']),
        ['Cookie: ' . $oro['Cookie'], 'X-CSRF-TOKEN: ' . $oro['X-CSRF-TOKEN'], 'Content-Type: application/json']);
    $check('offers read-only: write forbidden', 403, $roOffer['code']);
    $insertUser('cc_offers_sel', 'user', ['offers' => ['access' => 'selected', 'mode' => 'full', 'groups' => [], 'items' => [$oid2]]]);
    $osel = $login('cc_offers_sel');
    $check('offer outside scope refused', 'error', $get("campaign_changes&entity_type=offer&entity_id=$oid", $osel)['status'] ?? null);
    $oselAll = $get('campaign_changes&entity_type=all&types=offer&auto=0', $osel)['data']['items'] ?? [];
    $check('scoped offers user: all mode hides foreign offers', [], $oselAll);

    // --- delete ----------------------------------------------------------
    $del = $post('campaign_change_delete', $admin, ['campaign_id' => $cid, 'id' => (int) $second['data']['id']]);
    $check('delete ok', 'success', $del['status'] ?? null);
    $delAgain = $post('campaign_change_delete', $admin, ['campaign_id' => $cid, 'id' => (int) $second['data']['id']]);
    $check('delete twice -> error', 'error', $delAgain['status'] ?? null);
    $wrongCamp = $post('campaign_change_delete', $admin, ['campaign_id' => $cid2, 'id' => $chId]);
    $check('delete via another campaign refused', 'error', $wrongCamp['status'] ?? null);

    // --- read-only user cannot write --------------------------------------
    $insertUser('cc_ro', 'user', ['campaigns' => ['access' => 'selected', 'mode' => 'read', 'groups' => [], 'items' => [$cid]]]);
    $ro = $login('cc_ro');
    $roSave = $harness->postWithHeaders('/api.php?action=campaign_change_save', json_encode(['campaign_id' => $cid, 'title' => 'x']),
        ['Cookie: ' . $ro['Cookie'], 'X-CSRF-TOKEN: ' . $ro['X-CSRF-TOKEN'], 'Content-Type: application/json']);
    $check('read-only user: save forbidden', 403, $roSave['code']);
    $check('read-only user: list allowed', 'success', $get("campaign_changes&campaign_id=$cid", $ro)['status'] ?? null);

} finally {
    $harness->stop();
}

echo "campaign_changes_test: $checks checks, " . count($failures) . " failures\n";
foreach ($failures as $f) {
    echo "  FAIL $f\n";
}
exit($failures ? 1 : 0);
