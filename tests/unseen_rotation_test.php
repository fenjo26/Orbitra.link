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

echo $failed === 0 ? "\nALL PASSED\n" : "\n$failed FAILED\n";
exit($failed === 0 ? 0 : 1);
