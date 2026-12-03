<?php
/**
 * tests/country_unknown_filter_test.php
 *
 * The Country filter's "Unknown" value (the editor's "Add 'Unknown'", Keitaro's
 * "Неизвестно") matches visitors whose country could not be resolved. It used
 * to be offered in the editor and never matched: an unresolved country in
 * include mode failed closed before the payload was read.
 *
 * Without a geo database every visitor is unresolved, so there the filter keeps
 * abstaining — "Unknown" must not send a whole campaign into a white page.
 *
 *     php tests/country_unknown_filter_test.php
 */

$repoRoot = dirname(__DIR__);
// The geo-readiness probe is guarded by function_exists(): the test decides it.
$GLOBALS['geoReady'] = true;
function orbitraCountryFilterGeoReady(): bool
{
    return (bool) $GLOBALS['geoReady'];
}
require_once $repoRoot . '/core/StreamFilters.php';
require_once $repoRoot . '/core/stream_match.php';
require_once $repoRoot . '/core/keitaro_import.php';

$passed = 0;
$failed = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  ok   $name\n";
    } else {
        $failed++;
        echo "  FAIL: $name" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}
$stream = static fn(array $filters, string $logic = 'and') => ['filters_json' => json_encode($filters), 'filters_logic' => $logic];
$visit = static fn(string $country) => ['ip' => '10.0.0.1', 'country' => $country, 'device' => 'mobile', 'userAgent' => 'x', 'params' => [], 'rawParams' => []];
$incl = [['name' => 'Country', 'mode' => 'include', 'payload' => ['NL', 'JP', 'Unknown']]];
$excl = [['name' => 'Country', 'mode' => 'exclude', 'payload' => ['Unknown']]];

echo "\n== with a geo database ==\n";
check('include NL,JP,Unknown: unresolved visitor matches', streamMatchesFilters($stream($incl), $visit('Unknown'), null) === true);
check('include NL,JP,Unknown: empty country matches', streamMatchesFilters($stream($incl), $visit(''), null) === true);
check('include NL,JP,Unknown: NL matches', streamMatchesFilters($stream($incl), $visit('NL'), null) === true);
check('include NL,JP,Unknown: RU does not', streamMatchesFilters($stream($incl), $visit('RU'), null) === false);
check('include NL only: unresolved still fails closed',
    streamMatchesFilters($stream([['name' => 'Country', 'mode' => 'include', 'payload' => ['NL']]]), $visit('Unknown'), null) === false);
check('exclude Unknown: unresolved visitor is kept out', streamMatchesFilters($stream($excl), $visit('Unknown'), null) === false);
check('exclude Unknown: RU passes', streamMatchesFilters($stream($excl), $visit('RU'), null) === true);
check('Keitaro spelling "Неизвестно" works too',
    streamMatchesFilters($stream([['name' => 'Country', 'mode' => 'include', 'payload' => ['Неизвестно']]]), $visit('Unknown'), null) === true);

echo "\n== without a geo database ==\n";
$GLOBALS['geoReady'] = false;
// Under OR with a filter that never matches, an abstaining Country leaves the
// stream closed: nobody is sent to the white page for being "unknown".
$orStream = $stream(array_merge($incl, [['name' => 'IP', 'mode' => 'include', 'payload' => ['1.2.3.4']]]), 'or');
check('OR interceptor: "Unknown" does not catch everyone', streamMatchesFilters($orStream, $visit(''), null) === false);
check('AND stream: Country abstains (as before)', streamMatchesFilters($stream($incl), $visit(''), null) === true);

echo "\n== Keitaro import ==\n";
$dropped = [];
$out = orbitraKeitaroBuildOrbitraFilters([['name' => 'country', 'mode' => 'accept', 'payload' => '["NL","JP","unknown"]']], $dropped);
check('country "unknown" imports as Unknown', ($out[0]['payload'] ?? null) === ['NL', 'JP', 'Unknown'], json_encode($out));

echo "\n" . str_repeat('-', 60) . "\n";
echo "$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
