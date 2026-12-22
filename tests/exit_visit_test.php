<?php
/**
 * Keitaro-compatible ?exit=1 and "sub_id_N on the conversion updates the click".
 *
 * GitHub discussion #31: a custom backfix sends the Back button to a campaign
 * link again. Without a way to say "this is the same visitor" every backfix
 * hop is a new click, the traffic source's click count inflates and a lead
 * made after the backfix lands on the backfix click instead of the original.
 *
 *   - /alias?exit=1 with the tracker's click cookie reuses that click: same
 *     subid in the redirect, no new clicks row, sub_id_N on the URL tag it.
 *   - ?exit=1 without a known click (no cookie, bogus cookie) is counted as a
 *     normal click — dropping it would orphan a later conversion.
 *   - click.php follows the same rule.
 *   - a postback / pixel conversion carrying sub_id_N writes it onto the
 *     click; an unresolved network macro ({sub2}) is ignored.
 *
 * Runs over real HTTP against the production router (php -S).
 * Usage: php tests/exit_visit_test.php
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

$getNoFollow = static function (string $path, array $headers = []) use ($harness): array {
    $ctx = stream_context_create(['http' => [
        'timeout' => 10,
        'ignore_errors' => true,
        'follow_location' => 0,
        'max_redirects' => 0,
        'header' => implode("\r\n", $headers),
    ]]);
    $body = @file_get_contents($harness->getBaseUrl() . $path, false, $ctx);
    $code = 0;
    $flat = [];
    $setCookies = [];
    foreach (($http_response_header ?? []) as $h) {
        if (preg_match('#^HTTP/\d\.\d (\d+)#', $h, $m)) {
            $code = (int) $m[1];
        }
        if (strpos($h, ':') !== false) {
            [$k, $v] = explode(':', $h, 2);
            $flat[trim($k)] = trim($v);
            if (strcasecmp(trim($k), 'Set-Cookie') === 0 && preg_match('/^\s*([^=]+)=([^;]*)/', $v, $c)) {
                $setCookies[$c[1]] = urldecode($c[2]);
            }
        }
    }
    return ['code' => $code, 'body' => (string) $body, 'headers' => $flat, 'cookies' => $setCookies];
};

try {
    $seed = $harness->seedTestData();
    $campaignId = (int) $seed['campaign_id'];
    $postbackKey = (string) $seed['postback_key'];
    $seedClickId = (string) $seed['click_id'];
    $pdo = $harness->getPdo();

    // Every request its own row unless exit=1 says otherwise — keeps the
    // debounce guard out of the picture.
    $harness->setSetting('click_debounce_seconds', '0');
    $harness->setSetting('ignore_prefetch', '0');

    $offerId = 991001;
    $pdo->prepare("INSERT INTO offers (id, name, url, is_local, state, is_archived) VALUES (?, 'Exit Offer', 'https://offer.example/post?cid={subid}', 0, 'active', 0)")
        ->execute([$offerId]);
    $streamId = 991002;
    $pdo->prepare("INSERT INTO streams (id, campaign_id, offer_id, name, type, position, schema_type, schema_custom_json, is_active, collect_clicks)
                   VALUES (?, ?, ?, 'Exit Stream', 'regular', 1, 'redirect', ?, 1, 1)")
        ->execute([$streamId, $campaignId, $offerId, json_encode(['offers' => [['id' => $offerId, 'weight' => 100]]])]);

    $ua = 'Mozilla/5.0 ExitVisitTest';
    $baseHeaders = ['User-Agent: ' . $ua, 'X-Forwarded-For: 203.0.113.55'];
    $cidOf = static function (array $resp): string {
        parse_str((string) parse_url($resp['headers']['Location'] ?? '', PHP_URL_QUERY), $q);
        return (string) ($q['cid'] ?? '');
    };
    $rowCount = static function () use ($pdo, $campaignId, $seedClickId): int {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM clicks WHERE campaign_id = ? AND id != ?');
        $stmt->execute([$campaignId, $seedClickId]);
        $n = (int) $stmt->fetchColumn();
        $stmt->closeCursor();
        return $n;
    };
    $paramsOf = static function (string $clickId) use ($pdo): array {
        $stmt = $pdo->prepare('SELECT parameters_json FROM clicks WHERE id = ?');
        $stmt->execute([$clickId]);
        $raw = $stmt->fetchColumn();
        $stmt->closeCursor();
        $decoded = json_decode((string) $raw, true);
        return is_array($decoded) ? $decoded : [];
    };

    // --- 1. The original click from the traffic source ------------------------
    $first = $getNoFollow('/testcamp?sub_id_1=fb-ad-7', $baseHeaders);
    $originalCid = $cidOf($first);
    check($first['code'] === 302 && $originalCid !== '', "first visit redirects with a cid ($originalCid)");
    check($rowCount() === 1, 'first visit writes one clicks row');

    // A direct-offer redirect (no landing) must leave the cookie by itself.
    check(($first['cookies']['orbitra_exit'] ?? null) === $originalCid, 'direct-offer redirect sets the orbitra_exit cookie');
    check(!isset($first['cookies']['orbitra_click']), 'and leaves the landing cookie alone');
    $real = $getNoFollow('/testcamp?exit=1', array_merge($baseHeaders, ['Cookie: orbitra_exit=' . ($first['cookies']['orbitra_exit'] ?? '')]));
    check($cidOf($real) === $originalCid && $rowCount() === 1, 'exit hop with the cookie the tracker really set adds no click');

    $cpToken = (string) $pdo->query('SELECT token FROM campaigns WHERE id = ' . $campaignId)->fetchColumn();
    $cpUrl = '/click.php?token=' . urlencode($cpToken) . '&redirect=0';
    $cpFirst = $getNoFollow($cpUrl, ['User-Agent: ' . $ua . ' cp', 'X-Forwarded-For: 203.0.113.56']);
    $cpCid = (string) ($cpFirst['cookies']['orbitra_exit'] ?? '');
    $cpBefore = $rowCount();
    $cpAgain = $getNoFollow($cpUrl . '&exit=1', ['User-Agent: ' . $ua . ' cp', 'X-Forwarded-For: 203.0.113.56', 'Cookie: orbitra_exit=' . $cpCid]);
    check($cpCid !== '' && (json_decode($cpAgain['body'], true)['click_id'] ?? null) === $cpCid && $rowCount() === $cpBefore,
        'click.php sets the cookie too and honours it');
    $pdo->prepare('DELETE FROM clicks WHERE id = ?')->execute([$cpCid]);

    // --- 2. Backfix hop with the tracker cookie + exit=1 ----------------------
    $exit = $getNoFollow('/testcamp?exit=1&sub_id_10=backfix_lp2',
        array_merge($baseHeaders, ['Cookie: orbitra_click=' . $originalCid]));
    check($exit['code'] === 302, 'exit visit is still served (302 to the offer)');
    check($cidOf($exit) === $originalCid, 'exit visit carries the ORIGINAL cid (' . $cidOf($exit) . ')');
    check($rowCount() === 1, 'exit visit writes no new clicks row (rows: ' . $rowCount() . ')');
    $p = $paramsOf($originalCid);
    check(($p['sub_id_10'] ?? null) === 'backfix_lp2', 'exit visit tagged the original click with sub_id_10');
    check(($p['sub_id_1'] ?? null) === 'fb-ad-7', 'the traffic-source sub_id_1 is untouched');

    // The legacy cookie names are honoured too.
    $exitLegacy = $getNoFollow('/testcamp?exit=1', array_merge($baseHeaders, ['Cookie: subid=' . $originalCid]));
    check($cidOf($exitLegacy) === $originalCid && $rowCount() === 1, 'the subid cookie works the same way');

    // --- 3. exit=1 without a known click is a normal click ---------------------
    $noCookie = $getNoFollow('/testcamp?exit=1', $baseHeaders);
    $noCookieCid = $cidOf($noCookie);
    check($noCookieCid !== '' && $noCookieCid !== $originalCid, 'exit=1 without a cookie gets its own cid');
    check($rowCount() === 2, 'exit=1 without a cookie is counted (rows: ' . $rowCount() . ')');

    $bogus = $getNoFollow('/testcamp?exit=1', array_merge($baseHeaders, ['Cookie: orbitra_click=does-not-exist-123']));
    check($cidOf($bogus) !== 'does-not-exist-123' && $rowCount() === 3, 'a cookie naming no real click is ignored and counted');

    $junk = $getNoFollow('/testcamp?exit=1', array_merge($baseHeaders, ['Cookie: orbitra_click=' . rawurlencode("x' OR 1=1 --")]));
    check($junk['code'] === 302 && $rowCount() === 4, 'a malformed cookie value is ignored and counted');

    // Without exit=1 the cookie changes nothing: a returning visitor is a click.
    $plain = $getNoFollow('/testcamp', array_merge($baseHeaders, ['Cookie: orbitra_click=' . $originalCid]));
    check($cidOf($plain) !== $originalCid && $rowCount() === 5, 'without exit=1 the same visitor is a new click');

    // --- 4. click.php follows the same rule ------------------------------------
    $token = (string) $pdo->query('SELECT token FROM campaigns WHERE id = ' . $campaignId)->fetchColumn();
    $cp = $getNoFollow('/click.php?token=' . urlencode($token) . '&redirect=0&exit=1&sub_id_11=cp_tag',
        array_merge($baseHeaders, ['Cookie: orbitra_click=' . $originalCid]));
    $cpJson = json_decode($cp['body'], true);
    check(is_array($cpJson) && ($cpJson['click_id'] ?? null) === $originalCid, 'click.php exit=1 returns the original click_id');
    check($rowCount() === 5, 'click.php exit=1 writes no new row (rows: ' . $rowCount() . ')');
    check(($paramsOf($originalCid)['sub_id_11'] ?? null) === 'cp_tag', 'click.php exit=1 tagged the click');

    // --- 5. sub_id_N on the conversion updates the click -----------------------
    $pb = $harness->get("/{$postbackKey}/postback?subid={$originalCid}&status=lead&payout=10&sub_id_12=bf_lead&sub_id_13=%7Bsub2%7D&sub_id_1=");
    check($pb['code'] === 200, 'postback with sub_id_N answered 200');
    $p = $paramsOf($originalCid);
    check(($p['sub_id_12'] ?? null) === 'bf_lead', 'postback sub_id_12 written onto the click');
    check(!array_key_exists('sub_id_13', $p), 'an unresolved {sub2} macro is not written');
    check(($p['sub_id_1'] ?? null) === 'fb-ad-7', 'an empty sub_id_1 does not erase the source value');
    check($harness->hasConversionForClick($originalCid), 'the conversion landed on the ORIGINAL click');

    $px = $harness->get("/pixel.gif?action=conversion&subid={$originalCid}&status=lead&payout=0&tid=px-1&sub_id_14=px_tag");
    check($px['code'] === 200, 'pixel conversion answered 200');
    check(($paramsOf($originalCid)['sub_id_14'] ?? null) === 'px_tag', 'pixel conversion sub_id_14 written onto the click');

    // --- 6. kclient.php: ?exit=1 on the page restores, no Click API call -------
    require_once dirname(__DIR__) . '/kclient.php';
    $rowsBeforeKc = $rowCount();
    $_GET = ['exit' => '1', 'sub_id_15' => 'kc_tag'];
    $_COOKIE = ['orbitra_subid' => $originalCid];
    $kc = (new KClickClient($harness->getBaseUrl(), $token))->disableSessions();
    check($kc->getSubid() === $originalCid, 'kclient exit=1 restores the original subid from the cookie');
    check($rowCount() === $rowsBeforeKc, 'kclient exit=1 sends no new click');
    check(($paramsOf($originalCid)['sub_id_15'] ?? null) === 'kc_tag', 'kclient exit=1 tagged the click via action=update');
    $convUrl = (string) $kc->getConversionUrl('lead', 5, ['sub_id_16' => 'kc_lead', 'evil' => 'x']);
    check(strpos($convUrl, 'sub_id_16=kc_lead') !== false && strpos($convUrl, 'evil') === false,
        'getConversionUrl() passes sub_id_N and drops unknown keys');

    $_GET = ['exit' => '1'];
    $_COOKIE = [];
    $kcFresh = (new KClickClient($harness->getBaseUrl(), $token))->disableSessions();
    $freshSubid = $kcFresh->getSubid();
    check($freshSubid !== null && $freshSubid !== $originalCid && $rowCount() === $rowsBeforeKc + 1,
        'kclient exit=1 with no known click registers a normal click');
    $_GET = [];
} finally {
    $harness->stop();
}

echo "\n" . ($failures === 0 ? 'ALL PASSED' : "$failures FAILED") . "\n";
exit($failures === 0 ? 0 : 1);
