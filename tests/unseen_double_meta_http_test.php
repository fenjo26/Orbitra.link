<?php
// End to end through index.php: "Unseen first" rotation on a redirect stream,
// and the double meta refresh redirect type with its signed /?_dm= hop.
//
//     php tests/unseen_double_meta_http_test.php

require_once __DIR__ . '/lib/http.php';

$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $failed += $ok ? 0 : 1;
};

$rawHeader = static function (array $resp, string $prefix): ?string {
    $found = null;
    foreach ($resp['headers'] as $k => $h) {
        if (is_int($k) && stripos($h, $prefix) === 0) {
            $found = trim(substr($h, strlen($prefix)));
        }
    }
    return $found;
};

// The harness helper follows redirects; these checks need the 302 itself.
$get = static function (OrbitraTestHarness $h, string $path, array $headers): array {
    $ch = curl_init(rtrim($h->getBaseUrl(), '/') . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 10]);
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hsize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    return ['code' => $code, 'headers' => preg_split('/\r?\n/', trim(substr($raw, 0, $hsize))), 'body' => substr($raw, $hsize)];
};

$harness = new OrbitraTestHarness(dirname(__DIR__));
try {
    $harness->start();
    $data = $harness->seedTestData();
    $pdo = $harness->getPdo();

    // Three offers, weights 80 / 15 / 5, "Unseen first" on.
    $ids = [];
    foreach ([['A', 80], ['B', 15], ['C', 5]] as [$name, $w]) {
        $pdo->prepare("INSERT INTO offers (name, url, is_local, state, is_archived) VALUES (?, ?, 0, 'active', 0)")
            ->execute(["Unseen $name", "https://offer.example/$name"]);
        $ids[$name] = ['id' => (int) $pdo->lastInsertId(), 'weight' => $w];
    }
    $campaignId = $data['campaign_id'];
    $pdo->prepare("INSERT INTO streams (campaign_id, name, type, position, schema_type, schema_custom_json, is_active, collect_clicks)
        VALUES (?, 'unseen', 'regular', 1, 'redirect', ?, 1, 1)")
        ->execute([$campaignId, json_encode(['offers' => array_values($ids), 'rotate_unseen' => true])]);

    $ua = 'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';
    $cookie = '';
    $got = [];
    for ($i = 0; $i < 4; $i++) {
        $headers = [$ua, 'X-Forwarded-For: 8.8.4.' . (10 + $i)];
        if ($cookie !== '') {
            $headers[] = 'Cookie: orbitra_seen=' . $cookie;
        }
        $resp = $get($harness, "/?campaign_id=$campaignId", $headers);
        $got[] = basename((string) ($rawHeader($resp, 'Location:') ?? ''));
        $set = $rawHeader($resp, 'Set-Cookie: orbitra_seen=');
        if ($set !== null) {
            $cookie = explode(';', $set, 2)[0];
        }
    }
    $check('four visits: three different offers, then the one seen longest ago',
        count(array_unique(array_slice($got, 0, 3))) === 3 && $got[3] === $got[0], json_encode($got));
    $timing = $rawHeader($resp, 'Server-Timing:');
    $check('click redirect carries Server-Timing: app;dur=<ms>', is_string($timing) && preg_match('/^app;dur=\d+\.\d$/', $timing) === 1, (string) $timing);
    $check('seen cookie lists the offer ids', $cookie !== '' && str_contains(urldecode($cookie), 'o:'), $cookie);

    // "Keep for visitor": four equal-weight offers in a second campaign. With
    // its cookie the visitor gets the first offer on every revisit (page
    // reloads included); a visitor without the cookie is rolled afresh.
    $stickIds = [];
    foreach (['S1', 'S2', 'S3', 'S4'] as $name) {
        $pdo->prepare("INSERT INTO offers (name, url, is_local, state, is_archived) VALUES (?, ?, 0, 'active', 0)")
            ->execute(["Sticky $name", "https://offer.example/$name"]);
        $stickIds[] = ['id' => (int) $pdo->lastInsertId(), 'weight' => 25];
    }
    $pdo->prepare("INSERT INTO campaigns (name, alias, token, state, is_archived) VALUES ('Sticky', 'stickycamp', 'sticky-token', 'active', 0)")->execute();
    $stickCampaign = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO streams (campaign_id, name, type, position, schema_type, schema_custom_json, is_active, collect_clicks)
        VALUES (?, 'sticky', 'regular', 1, 'redirect', ?, 1, 1)")
        ->execute([$stickCampaign, json_encode(['offers' => $stickIds, 'rotate_sticky' => true])]);
    $stickStream = (int) $pdo->lastInsertId();
    $stickCookie = '';
    $stickGot = [];
    for ($i = 0; $i < 8; $i++) {
        $headers = [$ua, 'X-Forwarded-For: 8.8.5.' . (10 + $i)];
        if ($stickCookie !== '') {
            $headers[] = 'Cookie: orbitra_stick=' . $stickCookie;
        }
        $resp = $get($harness, "/?campaign_id=$stickCampaign", $headers);
        $stickGot[] = basename((string) ($rawHeader($resp, 'Location:') ?? ''));
        $set = $rawHeader($resp, 'Set-Cookie: orbitra_stick=');
        if ($set !== null) {
            $stickCookie = explode(';', $set, 2)[0];
        }
    }
    $check('sticky: eight visits with the cookie → one and the same offer',
        $stickGot[0] !== '' && count(array_unique($stickGot)) === 1, json_encode($stickGot));
    $check('sticky cookie names the stream and the offer',
        str_contains(urldecode($stickCookie), $stickStream . 'o:'), $stickCookie);

    // The split between two sticky streams by weight: a reload must not
    // roll the other stream (and with it the other offer).
    $pdo->prepare("INSERT INTO campaigns (name, alias, token, state, is_archived, rotation_type) VALUES ('Sticky split', 'stickysplit', 'sticky-split', 'active', 0, 'weight')")->execute();
    $splitCampaign = (int) $pdo->lastInsertId();
    foreach ([0, 1] as $n) {
        $pdo->prepare("INSERT INTO streams (campaign_id, name, type, position, weight, schema_type, schema_custom_json, is_active, collect_clicks)
            VALUES (?, ?, 'regular', ?, 50, 'redirect', ?, 1, 1)")
            ->execute([$splitCampaign, "split$n", $n + 1, json_encode(['offers' => [$stickIds[$n] + ['weight' => 100]], 'rotate_sticky' => true])]);
    }
    $splitCookie = '';
    $splitGot = [];
    for ($i = 0; $i < 8; $i++) {
        $headers = [$ua, 'X-Forwarded-For: 8.8.6.' . (10 + $i)];
        if ($splitCookie !== '') {
            $headers[] = 'Cookie: orbitra_stick=' . $splitCookie;
        }
        $resp = $get($harness, "/?campaign_id=$splitCampaign", $headers);
        $splitGot[] = basename((string) ($rawHeader($resp, 'Location:') ?? ''));
        $set = $rawHeader($resp, 'Set-Cookie: orbitra_stick=');
        if ($set !== null) {
            $splitCookie = explode(';', $set, 2)[0];
        }
    }
    $check('sticky split: eight visits → the same stream and offer',
        $splitGot[0] !== '' && count(array_unique($splitGot)) === 1, json_encode($splitGot));
    $check('sticky split: the cookie binds the campaign to the stream',
        str_contains(urldecode($splitCookie), $splitCampaign . 's:'), $splitCookie);

    // Double meta: a campaign whose offer uses it.    // Double meta: a campaign whose offer uses it.
    $pdo->prepare("INSERT INTO offers (name, url, is_local, state, is_archived, redirect_type) VALUES ('DM', 'https://dm.example/x?a=1&b=2', 0, 'active', 0, 'double_meta')")->execute();
    $dmOffer = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO campaigns (name, alias, token, state, is_archived) VALUES ('DM', 'dmcamp', 'dm-token', 'active', 0)")->execute();
    $dmCampaign = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO streams (campaign_id, name, type, position, schema_type, schema_custom_json, is_active, collect_clicks)
        VALUES (?, 'dm', 'regular', 1, 'redirect', ?, 1, 1)")
        ->execute([$dmCampaign, json_encode(['offers' => [['id' => $dmOffer, 'weight' => 100]]])]);
    $pdo = null;

    $first = $get($harness, "/?campaign_id=$dmCampaign", [$ua, 'X-Forwarded-For: 8.8.4.40', 'Referer: https://adsource.example/zone/123']);
    $check('first hop is a page, not a 302', $first['code'] === 200, (string) $first['code']);
    $check('first hop: no-referrer policy', $rawHeader($first, 'Referrer-Policy:') === 'no-referrer');
    $hop = preg_match('#url=(/\?_dm=[A-Za-z0-9_.-]+)#', $first['body'], $m) === 1 ? $m[1] : '';
    $check('first hop refreshes to the tracker /?_dm= page', $hop !== '', substr($first['body'], 0, 300));
    $check('the offer URL is not in the first page', !str_contains($first['body'], 'dm.example'));

    $second = $get($harness, $hop, [$ua]);
    $check('second hop: 200 with no-referrer', $second['code'] === 200 && $rawHeader($second, 'Referrer-Policy:') === 'no-referrer');
    $check('second hop refreshes to the offer', str_contains($second['body'], 'url=https://dm.example/x?a=1&amp;b=2'), substr($second['body'], 0, 300));

    // Offer cap: offer CAP (cap 1, alt ALT) already has a conversion today.
    $pdo = $harness->getPdo();
    $pdo->prepare("INSERT INTO offers (name, url, is_local, state, is_archived) VALUES ('ALT', 'https://alt.example/', 0, 'active', 0)")->execute();
    $altOffer = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO offers (name, url, is_local, state, is_archived, capping_limit, capping_timezone, alt_offer_id) VALUES ('CAP', 'https://cap.example/', 0, 'active', 0, 1, 'UTC', ?)")->execute([$altOffer]);
    $capOffer = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO campaigns (name, alias, token, state, is_archived) VALUES ('CAP', 'capcamp', 'cap-token', 'active', 0)")->execute();
    $capCampaign = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO streams (campaign_id, name, type, position, schema_type, schema_custom_json, is_active, collect_clicks)
        VALUES (?, 'cap', 'regular', 1, 'redirect', ?, 1, 1)")
        ->execute([$capCampaign, json_encode(['offers' => [['id' => $capOffer, 'weight' => 100]]])]);
    $pdo = null;
    $before = $get($harness, "/?campaign_id=$capCampaign", [$ua, 'X-Forwarded-For: 8.8.4.50']);
    $check('under the cap → the offer', ($rawHeader($before, 'Location:') ?? '') === 'https://cap.example/', (string) $rawHeader($before, 'Location:'));
    $pdo = $harness->getPdo();
    $pdo->prepare("INSERT INTO conversions (click_id, status, offer_id) VALUES ('cap-test-click', 'lead', ?)")->execute([$capOffer]);
    $pdo = null;
    $after = $get($harness, "/?campaign_id=$capCampaign", [$ua, 'X-Forwarded-For: 8.8.4.51']);
    $check('cap reached → the alternative offer', ($rawHeader($after, 'Location:') ?? '') === 'https://alt.example/', (string) $rawHeader($after, 'Location:'));

    $tampered = $get($harness, preg_replace('/.$/', '0', $hop) === $hop ? preg_replace('/.$/', '1', $hop) : preg_replace('/.$/', '0', $hop), [$ua]);
    $check('tampered token → 404', $tampered['code'] === 404, (string) $tampered['code']);
} catch (\Throwable $e) {
    echo '  FAIL ' . $e->getMessage() . "\n";
    $failed++;
} finally {
    $harness->stop();
}

echo $failed === 0 ? "\nALL PASSED\n" : "\n$failed FAILED\n";
exit($failed === 0 ? 0 : 1);
