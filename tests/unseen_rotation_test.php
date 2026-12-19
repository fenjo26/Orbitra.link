<?php
// "Unseen first" rotation (core/unseen_rotation.php).
//
//     php tests/unseen_rotation_test.php

require_once __DIR__ . '/../core/unseen_rotation.php';

$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $failed += $ok ? 0 : 1;
};

// Same eligibility rule as index.php's selectWeightedItem, deterministic:
// the heaviest active item.
$pick = static function (array $items): ?array {
    $items = array_values(array_filter($items, static fn($it) => !in_array($it['state'] ?? 'active', ['disabled', 'paused'], true)));
    if (!$items) {
        return null;
    }
    usort($items, static fn($a, $b) => (int) ($b['weight'] ?? 0) <=> (int) ($a['weight'] ?? 0));
    return $items[0];
};

$items = [['id' => 1, 'weight' => 70], ['id' => 2, 'weight' => 20], ['id' => 3, 'weight' => 10]];

$check('nothing seen → the ordinary pick', (orbitraUnseenPick($items, [], $pick)['id'] ?? 0) === 1);
$check('favourite seen → next unseen', (orbitraUnseenPick($items, ['1'], $pick)['id'] ?? 0) === 2);
$check('two seen → the last unseen', (orbitraUnseenPick($items, ['1', '2'], $pick)['id'] ?? 0) === 3);
$check('all seen → seen longest ago', (orbitraUnseenPick($items, ['2', '3', '1'], $pick)['id'] ?? 0) === 2);
$check('a paused unseen item is not picked', (orbitraUnseenPick([['id' => 1, 'weight' => 5], ['id' => 2, 'weight' => 9, 'state' => 'paused']], ['1'], $pick)['id'] ?? 0) === 1);
$check('all seen, oldest paused → next oldest',
    (orbitraUnseenPick([['id' => 1, 'weight' => 5], ['id' => 2, 'state' => 'paused'], ['id' => 3]], ['2', '3', '1'], $pick)['id'] ?? 0) === 3);
$check('empty list → null', orbitraUnseenPick([], ['1'], $pick) === null);

$check('url entry keyed by hash', orbitraSeenKey(['url' => 'https://a.example/']) === 'u' . substr(md5('https://a.example/'), 0, 10));
$check('id wins over url', orbitraSeenKey(['id' => '7', 'url' => 'https://a.example/']) === '7');
$check('url entries rotate too', (orbitraUnseenPick(
    [['url' => 'https://a.example/', 'weight' => 9], ['url' => 'https://b.example/', 'weight' => 1]],
    [orbitraSeenKey(['url' => 'https://a.example/'])], $pick)['url'] ?? '') === 'https://b.example/');

$seen = orbitraSeenParse('l:1,2,3|o:9,u0123456789|x:5|o:bad!');
$check('cookie parses', $seen['l'] === ['1', '2', '3'] && $seen['o'] === ['9', 'u0123456789'], json_encode($seen));
$check('round trip', orbitraSeenParse(orbitraSeenSerialize($seen)) === $seen);
$check('garbage cookie → empty', orbitraSeenParse('<script>') === ['l' => [], 'o' => []]);

$keys = [];
for ($i = 1; $i <= ORBITRA_SEEN_MAX + 5; $i++) {
    $keys = orbitraSeenPush($keys, (string) $i);
}
$check('list trimmed to the newest', count($keys) === ORBITRA_SEEN_MAX && $keys[0] === '6');
$check('re-seen moves to the newest end', array_slice(orbitraSeenPush(['1', '2', '3'], '1'), -1) === ['1'] && orbitraSeenPush(['1', '2', '3'], '1') === ['2', '3', '1']);

$check('switch off → ordinary pick, no memory', (orbitraRotatePick($items, [], 'l', $pick)['id'] ?? 0) === 1 && !isset($_COOKIE[ORBITRA_SEEN_COOKIE]));
$_COOKIE[ORBITRA_SEEN_COOKIE] = 'l:1';
$sc = ['rotate_unseen' => true];
$a = orbitraRotatePick($items, $sc, 'l', $pick)['id'] ?? 0;
$b = orbitraRotatePick($items, $sc, 'l', $pick)['id'] ?? 0;
$c = orbitraRotatePick($items, $sc, 'l', $pick)['id'] ?? 0;
$check('switch on → cycles 2, 3, then the oldest (1)', [$a, $b, $c] === [2, 3, 1], json_encode([$a, $b, $c]));
$o = orbitraRotatePick([['id' => 5], ['id' => 6]], $sc, 'o', $pick)['id'] ?? 0;
$check('offers remembered apart from landings', $o === 5);


// --- "Keep for visitor" (schema_custom.rotate_sticky) -----------------------
// A random picker, so "same item again" is the binding, not the weights.
$rand = static function (array $items) use ($pick): ?array {
    $items = array_values(array_filter($items, static fn($it) => $pick([$it]) !== null));
    return $items ? $items[array_rand($items)] : null;
};
$flat = [['id' => 1, 'weight' => 1], ['id' => 2, 'weight' => 1], ['id' => 3, 'weight' => 1], ['id' => 4, 'weight' => 1]];

$check('remembered item re-served', (orbitraStickyPick($flat, '3', $rand)['id'] ?? 0) === 3);
$check('remembered item paused → fresh pick', (orbitraStickyPick([['id' => 1], ['id' => 2, 'state' => 'paused']], '2', $pick)['id'] ?? 0) === 1);
$check('remembered item gone from the list → fresh pick', (orbitraStickyPick($items, '9', $pick)['id'] ?? 0) === 1);
$check('sticky empty list → null', orbitraStickyPick([], '1', $pick) === null);

$stick = orbitraStickParse('12l:3|12o:u0123456789|bad|7x:1|12l:4');
$check('sticky cookie parses, re-written slot newest', $stick === ['12o' => 'u0123456789', '12l' => '4'], json_encode($stick));
$check('sticky round trip', orbitraStickParse(orbitraStickSerialize($stick)) === $stick);
$big = [];
for ($i = 1; $i <= ORBITRA_STICK_MAX + 5; $i++) {
    $big[$i . 'l'] = '1';
}
$check('sticky cookie trimmed to the newest', count(orbitraStickParse(orbitraStickSerialize($big))) === ORBITRA_STICK_MAX
    && array_key_first(orbitraStickParse(orbitraStickSerialize($big))) === '6l');

unset($_COOKIE[ORBITRA_STICK_COOKIE]);
$ss = ['rotate_sticky' => true];
$first = orbitraRotatePick($flat, $ss, 'l', $rand, 50)['id'] ?? 0;
$same = true;
for ($i = 0; $i < 20; $i++) {
    $same = $same && (orbitraRotatePick($flat, $ss, 'l', $rand, 50)['id'] ?? 0) === $first;
}
$check('sticky on → the same landing on every revisit', $first > 0 && $same, (string) $first);
$offer = orbitraRotatePick([['id' => 5], ['id' => 6]], $ss, 'o', $pick, 50)['id'] ?? 0;
$check('sticky offer bound apart from the landing', $offer === 5 && str_contains($_COOKIE[ORBITRA_STICK_COOKIE], '50l:' . $first) && str_contains($_COOKIE[ORBITRA_STICK_COOKIE], '50o:5'),
    (string) $offer . ' ' . $_COOKIE[ORBITRA_STICK_COOKIE]);
$check('another stream rotates on its own', isset(orbitraStickParse($_COOKIE[ORBITRA_STICK_COOKIE])['50l'])
    && !isset(orbitraStickParse($_COOKIE[ORBITRA_STICK_COOKIE])['51l']));
$paused = array_map(static fn($it) => $it['id'] === $first ? $it + ['state' => 'paused'] : $it, $flat);
$moved = orbitraRotatePick($paused, $ss, 'l', $rand, 50)['id'] ?? 0;
$check('bound landing paused → rebinds to another', $moved > 0 && $moved !== $first
    && (orbitraRotatePick($paused, $ss, 'l', $rand, 50)['id'] ?? 0) === $moved);
$_COOKIE[ORBITRA_SEEN_COOKIE] = '';
$check('sticky wins over unseen when both set', (orbitraRotatePick($flat, ['rotate_sticky' => true, 'rotate_unseen' => true], 'l', $rand, 50)['id'] ?? 0) === $moved
    && ($_COOKIE[ORBITRA_SEEN_COOKIE] ?? '') === '');
$check('no stream id → sticky ignored (ordinary pick)', (orbitraRotatePick($items, $ss, 'l', $pick)['id'] ?? 0) === 1);

// --- Stream split by weight: a sticky stream keeps its visitor -------------
$sj = static fn(bool $sticky) => json_encode($sticky ? ['rotate_sticky' => true] : []);
$streams = [
    ['id' => 21, 'weight' => 50, 'schema_custom_json' => $sj(true)],
    ['id' => 22, 'weight' => 50, 'schema_custom_json' => $sj(true)],
];
$_COOKIE[ORBITRA_STICK_COOKIE] = '';
$firstStream = (int) (orbitraStickyStreamPick($streams, 7, $rand)['id'] ?? 0);
$sameStream = true;
for ($i = 0; $i < 20; $i++) {
    $sameStream = $sameStream && (int) (orbitraStickyStreamPick($streams, 7, $rand)['id'] ?? 0) === $firstStream;
}
$check('sticky streams: the visitor stays in the stream the split gave them', $firstStream > 0 && $sameStream, (string) $firstStream);
$check('the binding is stored per campaign', (orbitraStickParse($_COOKIE[ORBITRA_STICK_COOKIE])['7s'] ?? '') === (string) $firstStream);
$other = array_values(array_filter($streams, static fn($st) => $st['id'] !== $firstStream));
$check('bound stream no longer matches → another one', (int) (orbitraStickyStreamPick($other, 7, $rand)['id'] ?? 0) === $other[0]['id']);
$_COOKIE[ORBITRA_STICK_COOKIE] = '7s:31';
$plain = [['id' => 31, 'weight' => 1, 'schema_custom_json' => $sj(false)], ['id' => 32, 'weight' => 9, 'schema_custom_json' => $sj(false)]];
$check('a stream without the switch does not hold the visitor', (int) (orbitraStickyStreamPick($plain, 7, $pick)['id'] ?? 0) === 32);
$_COOKIE[ORBITRA_STICK_COOKIE] = '';
orbitraStickyStreamPick($plain, 7, $pick);
$check('landing in a plain stream stores no binding', !isset(orbitraStickParse($_COOKIE[ORBITRA_STICK_COOKIE] ?? '')['7s']));

// --- Binding with a limit (schema_custom.rotate_sticky_ttl, hours) ---------
// Within the limit: the same item; after it: one not shown yet; all shown:
// the one shown longest ago.
$now = 1700000000;
$GLOBALS['orbitra_now'] = $now;
$st = ['rotate_sticky' => true, 'rotate_sticky_ttl' => 24];
$check('limit read from the schema; none without it', orbitraStickyTtl($st) === 24 && orbitraStickyTtl(['rotate_sticky' => true]) === 0
    && orbitraStickyTtl(['rotate_sticky_ttl' => 'abc']) === 0 && orbitraStickyTtl(['rotate_sticky_ttl' => '-5']) === 0 && orbitraStickyTtl('x') === 0);
$check('no limit → always held', orbitraStickyHeld(0, null) && orbitraStickyHeld(0, 1));
$check('limit: held within, not after', orbitraStickyHeld(24, $now - 23 * 3600 + 60) && !orbitraStickyHeld(24, $now - 24 * 3600));
$check('limit: a binding without a time is not held', !orbitraStickyHeld(24, null));

$_COOKIE[ORBITRA_STICK_COOKIE] = '';
$_COOKIE[ORBITRA_SEEN_COOKIE] = '';
$first = orbitraRotatePick($flat, $st, 'l', $rand, 60)['id'] ?? 0;
$stamp = orbitraStickParseFull($_COOKIE[ORBITRA_STICK_COOKIE])['60l'];
$check('the binding is stamped with the time', ($stamp['k'] ?? '') === (string) $first && ($stamp['t'] ?? 0) === $now, $_COOKIE[ORBITRA_STICK_COOKIE]);
$check('what the binding shows is remembered as seen', orbitraSeenParse($_COOKIE[ORBITRA_SEEN_COOKIE])['l'] === [(string) $first], $_COOKIE[ORBITRA_SEEN_COOKIE]);
$GLOBALS['orbitra_now'] = $now + 3600;
$check('an hour later → the same landing', (orbitraRotatePick($flat, $st, 'l', $rand, 60)['id'] ?? 0) === $first);
$check('every visit restarts the limit', (orbitraStickParseFull($_COOKIE[ORBITRA_STICK_COOKIE])['60l']['t'] ?? 0) === $now + 3600);
$GLOBALS['orbitra_now'] = $now + 3600 + 24 * 3600;
$second = orbitraRotatePick($flat, $st, 'l', $rand, 60)['id'] ?? 0;
$check('24 hours after the last visit → a landing not shown yet', $second > 0 && $second !== $first, "$first → $second");
$check('the new landing is the binding now', (orbitraStickParseFull($_COOKIE[ORBITRA_STICK_COOKIE])['60l']['k'] ?? '') === (string) $second);
$check('right after → holds the new landing', (orbitraRotatePick($flat, $st, 'l', $rand, 60)['id'] ?? 0) === $second);
$shown = [$first, $second];
for ($i = 0; $i < 2; $i++) {
    $GLOBALS['orbitra_now'] += 24 * 3600;
    $shown[] = orbitraRotatePick($flat, $st, 'l', $rand, 60)['id'] ?? 0;
}
$rest = array_slice($shown, 2, 2);
sort($rest);
$expected = array_values(array_diff([1, 2, 3, 4], array_slice($shown, 0, 2)));
sort($expected);
$check('every visit past the limit shows a landing not shown yet', $rest === $expected, json_encode($shown));
$check('what is shown now is remembered as seen', orbitraSeenParse($_COOKIE[ORBITRA_SEEN_COOKIE])['l'] === array_map('strval', $shown), $_COOKIE[ORBITRA_SEEN_COOKIE]);
$GLOBALS['orbitra_now'] += 24 * 3600;
$check('all shown → the one shown longest ago', (orbitraRotatePick($flat, $st, 'l', $rand, 60)['id'] ?? 0) === $first);
$_COOKIE[ORBITRA_STICK_COOKIE] = '60l:9@' . ($GLOBALS['orbitra_now'] - 2 * 86400);
$_COOKIE[ORBITRA_SEEN_COOKIE] = 'l:9';
$check('expired binding to a removed landing → the weights', (orbitraRotatePick($flat, $st, 'l', $pick, 60)['id'] ?? 0) === 1);

$_COOKIE[ORBITRA_STICK_COOKIE] = '';
$_COOKIE[ORBITRA_SEEN_COOKIE] = '';
$off = orbitraRotatePick([['id' => 5], ['id' => 6]], $st, 'o', $pick, 60)['id'] ?? 0;
$check('offers are limited apart from the landings', $off === 5 && orbitraStickyHeld(24, orbitraStickParseFull($_COOKIE[ORBITRA_STICK_COOKIE])['60o']['t']));

// A binding written before the limit existed (no time in the cookie) is not
// held once the stream gets a limit, but still is for a stream without one.
$_COOKIE[ORBITRA_STICK_COOKIE] = '60l:' . $first . '|61l:' . $first;
$_COOKIE[ORBITRA_SEEN_COOKIE] = 'l:' . $first;
$expected = $first === 1 ? 2 : 1; // the heaviest of the other three
$check('old binding + limit → not held, an unseen one', (orbitraRotatePick($flat, $st, 'l', $pick, 60)['id'] ?? 0) === $expected);
$check('an unlimited binding writes nothing to the seen cookie', (orbitraRotatePick($flat, $ss, 'l', $rand, 61)['id'] ?? 0) === $first
    && ($_COOKIE[ORBITRA_SEEN_COOKIE] ?? '') === 'l:' . $first . ',' . $expected);
$check('limit without the switch does nothing', !isset(orbitraStickParseFull($_COOKIE[ORBITRA_STICK_COOKIE])['62l'])
    && (orbitraRotatePick($items, ['rotate_sticky_ttl' => 24], 'l', $pick, 62)['id'] ?? 0) === 1);

// --- Stream split: the limit applies to the stream binding too -------------
$streams = [
    ['id' => 21, 'weight' => 50, 'schema_custom_json' => json_encode(['rotate_sticky' => true, 'rotate_sticky_ttl' => 24])],
    ['id' => 22, 'weight' => 50, 'schema_custom_json' => json_encode(['rotate_sticky' => true, 'rotate_sticky_ttl' => 24])],
];
$_COOKIE[ORBITRA_STICK_COOKIE] = '';
$firstStream = (int) (orbitraStickyStreamPick($streams, 7, $rand)['id'] ?? 0);
$GLOBALS['orbitra_now'] = $now + 2 * 3600;
$check('stream binding held within the limit', (int) (orbitraStickyStreamPick($streams, 7, $rand)['id'] ?? 0) === $firstStream);
$GLOBALS['orbitra_now'] = $now + 30 * 3600;
$sameOrNot = [];
for ($i = 0; $i < 20; $i++) {
    // Bound again by each pick, so reset the clock each time to stay expired.
    $GLOBALS['orbitra_now'] += 30 * 3600;
    $sameOrNot[] = (int) (orbitraStickyStreamPick($streams, 7, $rand)['id'] ?? 0);
}
$check('stream binding past the limit → the split rolls again', count(array_unique($sameOrNot)) === 2, json_encode($sameOrNot));

// --- Ad parameter (schema_custom.rotate_sticky_param) ----------------------
// Another ad = another value of the parameter: not held, an unseen landing —
// within the time limit too. No value in the click keeps the binding.
$GLOBALS['orbitra_now'] = $now;
$ad = ['rotate_sticky' => true, 'rotate_sticky_ttl' => 24, 'rotate_sticky_param' => 'creative'];
$check('ad tag: 4 hex of the value; none without the parameter or a value',
    orbitraStickyTag($ad, ['creative' => 'red']) === sprintf('%04x', crc32('red') & 0xFFFF)
    && orbitraStickyTag($ad, ['creative' => 'blue']) !== orbitraStickyTag($ad, ['creative' => 'red'])
    && orbitraStickyTag($ad, []) === '' && orbitraStickyTag($ad, ['creative' => ['x']]) === ''
    && orbitraStickyTag(['rotate_sticky' => true], ['creative' => 'red']) === ''
    && orbitraStickyTag(['rotate_sticky_param' => 'bad name!'], ['bad name!' => 'x']) === ''
    && orbitraStickyParam($ad) === 'creative');
$check('cookie with a tag round trips', orbitraStickParseFull('60l:3@1700000000#a1b2|60o:5#a1b2|60s:7')
    === ['60l' => ['k' => '3', 't' => 1700000000, 'g' => 'a1b2'], '60o' => ['k' => '5', 't' => null, 'g' => 'a1b2'], '60s' => ['k' => '7', 't' => null, 'g' => '']]);

$_COOKIE[ORBITRA_STICK_COOKIE] = '';
$_COOKIE[ORBITRA_SEEN_COOKIE] = '';
$fromRed = orbitraRotatePick($flat, $ad, 'l', $rand, 60, ['creative' => 'red'])['id'] ?? 0;
$check('the binding remembers the ad', (orbitraStickParseFull($_COOKIE[ORBITRA_STICK_COOKIE])['60l']['g'] ?? '') === orbitraStickyTag($ad, ['creative' => 'red']));
$check('same ad an hour later → the same landing', (orbitraRotatePick($flat, $ad, 'l', $rand, 60, ['creative' => 'red'])['id'] ?? 0) === $fromRed);
$check('no parameter in the click → the same landing', (orbitraRotatePick($flat, $ad, 'l', $rand, 60)['id'] ?? 0) === $fromRed);
$check('another parameter in the click → the same landing', (orbitraRotatePick($flat, $ad, 'l', $rand, 60, ['utm_campaign' => 'x'])['id'] ?? 0) === $fromRed);
$fromBlue = orbitraRotatePick($flat, $ad, 'l', $rand, 60, ['creative' => 'blue'])['id'] ?? 0;
$check('another ad within the limit → a landing not shown', $fromBlue > 0 && $fromBlue !== $fromRed, "$fromRed → $fromBlue");
$check('the new ad is the binding now', (orbitraStickParseFull($_COOKIE[ORBITRA_STICK_COOKIE])['60l']['g'] ?? '') === orbitraStickyTag($ad, ['creative' => 'blue']));
$check('the same new ad again → held', (orbitraRotatePick($flat, $ad, 'l', $rand, 60, ['creative' => 'blue'])['id'] ?? 0) === $fromBlue);
$check('a click without the ad parameter does not wipe the tag', (orbitraRotatePick($flat, $ad, 'l', $rand, 60)['id'] ?? 0) === $fromBlue
    && (orbitraRotatePick($flat, $ad, 'l', $rand, 60, ['creative' => 'red'])['id'] ?? 0) !== $fromBlue);
$back = orbitraRotatePick($flat, $ad, 'l', $rand, 60, ['creative' => 'red'])['id'] ?? 0;
$check('back to the first ad → not its old landing, an unseen one', $back !== $fromBlue && !in_array($back, [$fromRed, $fromBlue], true));
$check('what each ad showed is remembered as seen', count(orbitraSeenParse($_COOKIE[ORBITRA_SEEN_COOKIE])['l']) === 3, $_COOKIE[ORBITRA_SEEN_COOKIE]);
$noLimitAd = ['rotate_sticky' => true, 'rotate_sticky_param' => 'creative'];
$_COOKIE[ORBITRA_STICK_COOKIE] = '';
$_COOKIE[ORBITRA_SEEN_COOKIE] = '';
$a = orbitraRotatePick($flat, $noLimitAd, 'l', $rand, 61, ['creative' => 'red'])['id'] ?? 0;
$b = orbitraRotatePick($flat, $noLimitAd, 'l', $rand, 61, ['creative' => 'blue'])['id'] ?? 0;
$check('ad parameter without a time limit works the same way', $a > 0 && $b !== $a
    && (orbitraRotatePick($flat, $noLimitAd, 'l', $rand, 61, ['creative' => 'blue'])['id'] ?? 0) === $b
    && count(orbitraSeenParse($_COOKIE[ORBITRA_SEEN_COOKIE])['l']) === 2);
$legacy = ['rotate_sticky' => true, 'rotate_sticky_param' => 'creative'];
$_COOKIE[ORBITRA_STICK_COOKIE] = '62l:3';
$_COOKIE[ORBITRA_SEEN_COOKIE] = '';
$check('a binding from before the parameter was set still holds', (orbitraRotatePick($flat, $legacy, 'l', $rand, 62, ['creative' => 'red'])['id'] ?? 0) === 3);

// Stream split: a visitor from another ad is not kept in the bound stream.
$streams = [
    ['id' => 21, 'weight' => 50, 'schema_custom_json' => json_encode(['rotate_sticky' => true, 'rotate_sticky_param' => 'creative'])],
    ['id' => 22, 'weight' => 50, 'schema_custom_json' => json_encode(['rotate_sticky' => true, 'rotate_sticky_param' => 'creative'])],
];
$_COOKIE[ORBITRA_STICK_COOKIE] = '';
$firstStream = (int) (orbitraStickyStreamPick($streams, 7, $rand, ['creative' => 'red'])['id'] ?? 0);
$check('stream binding: same ad → the same stream', (int) (orbitraStickyStreamPick($streams, 7, $rand, ['creative' => 'red'])['id'] ?? 0) === $firstStream);
$moved = [];
for ($i = 0; $i < 20; $i++) {
    // Bound again by each pick, so switch the ad every time to stay unheld.
    $moved[] = (int) (orbitraStickyStreamPick($streams, 7, $rand, ['creative' => $i % 2 ? 'red' : 'blue'])['id'] ?? 0);
}
$check('stream binding: another ad → the split rolls again', count(array_unique($moved)) === 2, json_encode($moved));
$boundStream = (int) (orbitraStickyStreamPick($streams, 7, $rand, ['creative' => 'red'])['id'] ?? 0);
$check('stream binding: without the ad parameter → held', (int) (orbitraStickyStreamPick($streams, 7, $rand)['id'] ?? 0) === $boundStream);
unset($GLOBALS['orbitra_now']);

echo $failed === 0 ? "\nALL PASSED\n" : "\n$failed FAILED\n";
exit($failed === 0 ? 0 : 1);
