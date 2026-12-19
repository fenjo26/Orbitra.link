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
$check('sticky offer bound apart from the landing', $offer === 5 && str_contains($_COOKIE[ORBITRA_STICK_COOKIE], '50l:' . $first) && str_contains($_COOKIE[ORBITRA_STICK_COOKIE], '50o:5'));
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

echo $failed === 0 ? "\nALL PASSED\n" : "\n$failed FAILED\n";
exit($failed === 0 ? 0 : 1);
