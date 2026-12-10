<?php
/**
 * tests/virustotal_test.php
 *
 * VirusTotal domain reputation for link checks (core/VirusTotal.php): host
 * normalisation, response parsing, the per-pass / daily budget, the daily
 * re-check, alerts on flagged / cleared, quota and auth handling, and the
 * verdicts attached to link check rows. No network: the transport is injected.
 *
 *     php tests/virustotal_test.php
 */

require_once __DIR__ . '/../core/VirusTotal.php';

$passed = 0;
$failed = 0;
function check(string $name, bool $condition, string $detail = ''): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  ok   $name\n";
    } else {
        $failed++;
        echo "  FAIL $name" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

function vtReport(int $malicious, int $total = 90, array $engines = []): array
{
    $results = [];
    foreach ($engines as $engine) {
        $results[$engine] = ['category' => 'malicious', 'engine_name' => $engine, 'result' => 'phishing'];
    }
    $results['CleanEngine'] = ['category' => 'harmless', 'engine_name' => 'CleanEngine'];
    return [200, json_encode(['data' => ['attributes' => [
        'last_analysis_stats' => ['malicious' => $malicious, 'suspicious' => 0, 'harmless' => $total - $malicious - 10, 'undetected' => 10],
        'last_analysis_results' => $results,
        'last_analysis_date' => 1765000000,
        'reputation' => -5,
    ]]]), ''];
}

echo "Hosts\n";
check('URL → host without www', orbitraVtNormalizeHost('https://WWW.Offer.Example.com/path?x=1') === 'offer.example.com');
check('bare host', orbitraVtNormalizeHost('land.example.org.') === 'land.example.org');
check('IP addresses are skipped', orbitraVtNormalizeHost('http://203.0.113.5/') === null);
check('single-label hosts are skipped', orbitraVtNormalizeHost('http://localhost/') === null);
check('empty', orbitraVtNormalizeHost('') === null);

echo "\nLookup parsing\n";
$fetch = static fn(string $url, string $key) => vtReport(3, 90, ['Fortinet', 'BitDefender', 'Kaspersky']);
$r = orbitraVtLookup('bad.example', 'k', 2, $fetch);
check('3 malicious ≥ threshold 2 → flagged', $r['ok'] && $r['status'] === 'flagged' && $r['malicious'] === 3 && $r['engines'] === 90);
check('engines that flagged it, sorted', $r['flagged_by'] === ['BitDefender', 'Fortinet', 'Kaspersky']);
check('analysis date', $r['analysis_at'] === gmdate('Y-m-d H:i:s', 1765000000));
$r = orbitraVtLookup('x.example', 'k', 2, static fn() => vtReport(1, 90, ['OneEngine']));
check('one engine under threshold → clean', $r['status'] === 'clean' && $r['malicious'] === 1);
$r = orbitraVtLookup('new.example', 'k', 2, static fn() => [404, '{"error":{"code":"NotFoundError"}}', '']);
check('unknown to VirusTotal → unknown, not an error', $r['ok'] && $r['status'] === 'unknown');
$r = orbitraVtLookup('x.example', 'k', 2, static fn() => [401, '{"error":{"code":"WrongCredentialsError"}}', '']);
check('bad key → auth', !$r['ok'] && $r['auth']);
$r = orbitraVtLookup('x.example', 'k', 2, static fn() => [429, '{"error":{"code":"QuotaExceededError"}}', '']);
check('rate limit → quota', !$r['ok'] && $r['quota']);
$r = orbitraVtLookup('x.example', 'k', 2, static fn() => [0, '', 'Could not resolve host']);
check('transport error', !$r['ok'] && !$r['quota'] && !$r['auth'] && str_contains($r['error'], 'transport'));
$seenUrl = '';
orbitraVtLookup('a.example', 'secret-key', 2, static function (string $url, string $key) use (&$seenUrl) {
    $seenUrl = $url;
    return vtReport(0);
});
check('only the domain report endpoint is called', $seenUrl === 'https://www.virustotal.com/api/v3/domains/a.example');

echo "\nPass\n";
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE link_checks (id INTEGER PRIMARY KEY, label TEXT, url TEXT, final_url TEXT, is_enabled INTEGER)');
$links = [
    ['Offer A', 'https://net.example/click?o=1&sub=abc', 'https://bad.example/land'],
    ['Offer B', 'https://net.example/click?o=2', 'https://good1.example/'],
    ['Domain C', 'https://good2.example/', 'https://good2.example/'],
    ['Offer D', 'https://good3.example/x', null],
    ['Offer E', 'https://good4.example/x', null],
];
foreach ($links as $i => [$label, $url, $final]) {
    $pdo->prepare('INSERT INTO link_checks (id, label, url, final_url, is_enabled) VALUES (?, ?, ?, ?, 1)')->execute([$i + 1, $label, $url, $final]);
}
$pdo->exec("INSERT INTO link_checks (id, label, url, final_url, is_enabled) VALUES (99, 'Off', 'https://off.example/', NULL, 0)");

$scope = orbitraVtScopeHosts($pdo);
check('scope: own and final hosts of enabled links', array_keys($scope) == ['net.example', 'bad.example', 'good1.example', 'good2.example', 'good3.example', 'good4.example']);
check('scope: labels per host', $scope['net.example'] === ['Offer A', 'Offer B']);

$calls = [];
$verdicts = ['bad.example' => 5];
$fetch = static function (string $url, string $key) use (&$calls, &$verdicts) {
    $domain = rawurldecode(substr($url, strlen(ORBITRA_VT_API)));
    $calls[] = $domain;
    return vtReport($verdicts[$domain] ?? 0, 90, ($verdicts[$domain] ?? 0) > 0 ? ['EngineX', 'EngineY'] : []);
};
$messages = [];
$broadcast = static function (callable $build) use (&$messages) {
    $messages[] = $build('ru');
    return 1;
};

$stats = orbitraVtPass($pdo, ['fetch' => $fetch, 'broadcast' => $broadcast]);
check('disabled without settings', $stats['skipped'] === 'disabled' && $calls === []);

orbitraVtSaveSettings($pdo, ['enabled' => true, 'api_key' => str_repeat('a', 64), 'threshold' => 2, 'daily_limit' => 450]);
$settings = orbitraVtSettings($pdo);
check('key stored, only a hint exposed', $settings['has_key'] && $settings['key_hint'] === '…aaaa' && !in_array(str_repeat('a', 64), $settings, true));
try {
    orbitraVtSaveSettings($pdo, ['enabled' => true, 'api_key' => "bad key\r\nX: y"]);
    check('malformed key refused', false);
} catch (InvalidArgumentException $e) {
    check('malformed key refused', true);
}
check('empty key on save keeps the stored one', orbitraVtSaveSettings($pdo, ['enabled' => true, 'api_key' => ''])['has_key']);

$now = 1765100000;
$stats = orbitraVtPass($pdo, ['fetch' => $fetch, 'broadcast' => $broadcast, 'now' => $now]);
check('at most 4 lookups per pass (free API rate)', $stats['looked_up'] === 4 && count($calls) === 4, (string) $stats['looked_up']);
check('flagged domain alerted once', $stats['flagged'] === 1 && count($messages) === 1);
check('alert names domain, count and the links using it', str_contains($messages[0], 'bad.example') && str_contains($messages[0], '5 из 90') && str_contains($messages[0], 'Offer A'));
check('offer URL with parameters never in the alert', !str_contains($messages[0], 'sub=abc'));

$stats = orbitraVtPass($pdo, ['fetch' => $fetch, 'broadcast' => $broadcast, 'now' => $now + 60]);
check('next pass covers the rest', $stats['looked_up'] === 2 && count($calls) === 6);
$stats = orbitraVtPass($pdo, ['fetch' => $fetch, 'broadcast' => $broadcast, 'now' => $now + 120]);
check('nothing due until a day passes', $stats['looked_up'] === 0 && count($calls) === 6);

$rows = orbitraVtAttach($pdo, [
    ['url' => 'https://net.example/click?o=1', 'final_url' => 'https://bad.example/land'],
    ['url' => 'https://good2.example/', 'final_url' => 'https://good2.example/'],
    ['url' => 'https://unseen.example/', 'final_url' => null],
]);
check('row: final domain verdict attached', ($rows[0]['reputation']['final']['status'] ?? '') === 'flagged' && ($rows[0]['reputation']['final']['malicious'] ?? 0) === 5);
check('row: own domain clean', ($rows[0]['reputation']['url']['status'] ?? '') === 'clean');
check('row: same final domain not repeated', $rows[1]['reputation']['final'] === null && ($rows[1]['reputation']['url']['status'] ?? '') === 'clean');
check('row: unseen domain has no verdict', $rows[2]['reputation']['url'] === null);

$status = orbitraVtStatus($pdo);
check('status: coverage and flagged list', $status['domains_total'] === 6 && $status['domains_checked'] === 6
    && count($status['flagged']) === 1 && $status['flagged'][0]['used_by'] === ['Offer A']);
check('status: usage today counted', $status['used_today'] === 0 || $status['used_today'] === 6);

// A day later the bad domain is clean: one "cleared" alert.
$verdicts['bad.example'] = 0;
$messages = [];
$day = $now + 86400 + 300;
orbitraVtPass($pdo, ['fetch' => $fetch, 'broadcast' => $broadcast, 'now' => $day]);
orbitraVtPass($pdo, ['fetch' => $fetch, 'broadcast' => $broadcast, 'now' => $day + 60]);
check('cleared domain alerted', count($messages) === 1 && str_contains($messages[0], 'bad.example') && str_contains($messages[0], 'чистый'), json_encode($messages, JSON_UNESCAPED_UNICODE));
$flaggedRow = $pdo->query("SELECT status, flagged_since FROM domain_reputation WHERE domain = 'bad.example'")->fetch(PDO::FETCH_ASSOC);
check('cleared row: status clean, flagged_since reset', $flaggedRow['status'] === 'clean' && $flaggedRow['flagged_since'] === null);

echo "\nBudget, quota, auth\n";
$pdo->exec("UPDATE domain_reputation SET checked_at = NULL");
orbitraVtSaveSettings($pdo, ['enabled' => true, 'daily_limit' => 3]);
$pdo->exec("DELETE FROM settings WHERE key IN ('virustotal_day', 'virustotal_day_count')");
$before = count($calls);
orbitraVtPass($pdo, ['fetch' => $fetch, 'broadcast' => $broadcast, 'now' => $day + 600]);
$stats = orbitraVtPass($pdo, ['fetch' => $fetch, 'broadcast' => $broadcast, 'now' => $day + 660]);
check('daily limit caps lookups', count($calls) - $before === 3 && $stats['skipped'] === 'daily_limit', (string) (count($calls) - $before));

orbitraVtSaveSettings($pdo, ['enabled' => true, 'daily_limit' => 450]);
$quotaCalls = 0;
$quota = static function () use (&$quotaCalls) {
    $quotaCalls++;
    return [429, '{"error":{"code":"QuotaExceededError"}}', ''];
};
$stats = orbitraVtPass($pdo, ['fetch' => $quota, 'broadcast' => $broadcast, 'now' => $day + 720]);
check('quota stops the pass after one call', $quotaCalls === 1 && $stats['skipped'] === 'quota');
$stats = orbitraVtPass($pdo, ['fetch' => $quota, 'broadcast' => $broadcast, 'now' => $day + 780]);
check('then waits out a cooldown', $quotaCalls === 1 && $stats['skipped'] === 'cooldown');
check('quota is not recorded as a domain failure',
    (int) $pdo->query("SELECT COUNT(*) FROM domain_reputation WHERE status = 'error'")->fetchColumn() === 0);

$pdo->exec("DELETE FROM settings WHERE key = 'virustotal_cooldown_until'");
$stats = orbitraVtPass($pdo, ['fetch' => static fn() => [401, '{"error":{"code":"WrongCredentialsError"}}', ''], 'broadcast' => $broadcast, 'now' => $day + 900]);
check('bad key surfaces as auth error', $stats['skipped'] === 'auth' && orbitraVtStatus($pdo)['last_error'] === 'auth');

$pdo->exec("DELETE FROM settings WHERE key = 'virustotal_cooldown_until'");
$pdo->exec("UPDATE domain_reputation SET checked_at = NULL");
orbitraVtPass($pdo, ['fetch' => static fn() => [503, '', ''], 'broadcast' => $broadcast, 'now' => $day + 1000]);
$kept = $pdo->query("SELECT status FROM domain_reputation WHERE domain = 'good1.example'")->fetchColumn();
check('a failed lookup keeps the last verdict', in_array($kept, ['clean'], true), (string) $kept);

check('test key: ok', orbitraVtTestKey('k', static fn() => vtReport(0))['ok']);
check('test key: auth', orbitraVtTestKey('k', static fn() => [401, '{}', ''])['error'] === 'auth');

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
