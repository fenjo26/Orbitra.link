<?php
/**
 * tests/keitaro_moderator_stream_test.php
 *
 * A Keitaro "white page" interceptor imported into Orbitra (client report
 * 2026-12-01). The stream had 17 filters with "Отношение: ИЛИ" — browsers
 * (OkHttp, Headless Chrome, Opera Mini…), browser versions, an OS list in
 * Keitaro's names (OS X, Ubuntu, Fedora, Windows Phone, Tizen…), device
 * "Desktop" and "Неизвестен", proxy, referrers, unreplaced {{macros}} in
 * sub_ids. Before the fix the import:
 *   - ignored filter_or, so all 17 had to match at once and nobody was caught;
 *   - kept "Ubuntu"/"OS X"/"OkHttp" verbatim, which no Orbitra family equals;
 *   - dropped browser_version and proxy;
 *   - turned device "Неизвестен" into desktop.
 *
 *     php tests/keitaro_moderator_stream_test.php
 */

$repoRoot = dirname(__DIR__);
require_once $repoRoot . '/core/StreamFilters.php';
require_once $repoRoot . '/core/keitaro_import.php';
require_once $repoRoot . '/core/stream_match.php';
require_once $repoRoot . '/core/UserAgent.php';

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
$byName = static function (array $filters, string $name): array {
    return array_values(array_filter($filters, static fn($f) => ($f['name'] ?? '') === $name));
};

echo "\n== filter_or ==\n";
check('filter_or=1 → or', orbitraKeitaroStreamFilterLogic(['filter_or' => '1']) === 'or');
check('filter_or=0 → and', orbitraKeitaroStreamFilterLogic(['filter_or' => 0]) === 'and');
check('no column → and', orbitraKeitaroStreamFilterLogic([]) === 'and');

$keitaro = [
    ['name' => 'browser_version', 'mode' => 'accept', 'payload' => '["63.0.3239.84","31.0.1650.63"]'],
    ['name' => 'browser', 'mode' => 'accept', 'payload' => '["@empty","OkHttp","Android Browser","Internet Explorer","Headless Chrome","UC Browser","Opera Mini","Openwave Mobile Browser"]'],
    ['name' => 'device_type', 'mode' => 'accept', 'payload' => '["desktop"]'],
    ['name' => 'device_type', 'mode' => 'accept', 'payload' => '["unknown"]'],
    ['name' => 'os', 'mode' => 'accept', 'payload' => '["OS X","GNU/Linux","неизвестно","VectorLinux","kubuntu","ArchLinux","Ubuntu","Fedora","CyanogenMod","Chrome OS","Windows Phone","Mac","Tizen","Windows RT","Linux i686","Linux x86_64","Unknown"]'],
    ['name' => 'proxy', 'mode' => 'accept', 'payload' => '1'],
    ['name' => 'referrer', 'mode' => 'accept', 'payload' => '["target.my.com","*spamgt*","moder.odkl.ru"]'],
    ['name' => 'sub_id_1', 'mode' => 'accept', 'payload' => '["{{age}}"]'],
    ['name' => 'ip', 'mode' => 'accept', 'payload' => "5.164.208.39\n5.61.20.135"],
];

echo "\n== mapping under OR ==\n";
$dropped = [];
$approx = [];
$out = orbitraKeitaroBuildOrbitraFilters($keitaro, $dropped, $approx, 'or');

$ua = array_merge(...array_map(static fn($f) => $f['payload'], $byName($out, 'UserAgent')));
check('browser versions → UserAgent regex', in_array('/\/63\.0\.3239\.84(?![\d])/', $ua, true), json_encode($ua));
check('OkHttp / Headless Chrome / Opera Mini → UA signatures',
    in_array('okhttp', $ua, true) && in_array('HeadlessChrome', $ua, true) && in_array('Opera Mini', $ua, true), json_encode($ua));
check('@empty browser → UA @empty', in_array('@empty', $ua, true));
$browser = $byName($out, 'Browser');
check('Internet Explorer stays a Browser family', count($browser) === 1 && $browser[0]['payload'] === ['Internet Explorer'], json_encode($browser));
$os = $byName($out, 'OS');
check('OS list folds to families', count($os) === 1 && $os[0]['payload'] === ['macOS', 'Linux', 'Unknown'], json_encode($os));
check('Windows Phone / Tizen / RT → UA', in_array('Windows Phone', $ua, true) && in_array('Tizen', $ua, true), json_encode($ua));
check('CyanogenMod → UA, not the whole Android family', in_array('CyanogenMod', $ua, true), json_encode($ua));
$dev = $byName($out, 'Device');
check('device unknown is not carried as desktop', count($dev) === 1 && $dev[0]['payload'] === ['Desktop'], json_encode($dev));
check('device unknown reported', ($dropped['device: unknown'] ?? 0) === 1, json_encode($dropped));
$bot = $byName($out, 'Bot');
check('proxy → Bot medium', count($bot) === 1 && ($bot[0]['sensitivity'] ?? '') === 'medium', json_encode($bot));
check('proxy reported approximate', ($approx['proxy → Bot'] ?? 0) === 1, json_encode($approx));
check('nothing else dropped', array_keys($dropped) === ['device: unknown'], json_encode($dropped));

echo "\n== mixed OS list under AND keeps one filter ==\n";
$dropped = [];
$approx = [];
$andOut = orbitraKeitaroBuildOrbitraFilters([
    ['name' => 'os', 'mode' => 'accept', 'payload' => '["Ubuntu","Tizen"]'],
], $dropped, $approx, 'and');
check('AND include: OS only, UA part reported', count($andOut) === 1 && $andOut[0]['name'] === 'OS'
    && count($dropped) === 1, json_encode([$andOut, $dropped]));
$dropped = [];
$exOut = orbitraKeitaroBuildOrbitraFilters([
    ['name' => 'os', 'mode' => 'reject', 'payload' => '["Ubuntu","Tizen"]'],
], $dropped, $approx, 'and');
check('AND exclude: split into OS + UserAgent (exclude both)', count($exOut) === 2 && $exOut[1]['name'] === 'UserAgent'
    && $exOut[1]['mode'] === 'exclude' && $dropped === [], json_encode([$exOut, $dropped]));
$onlyUa = orbitraKeitaroBuildOrbitraFilters([
    ['name' => 'browser', 'mode' => 'accept', 'payload' => '["OkHttp"]'],
], $dropped, $approx, 'and');
check('browser with only non-family names → one UserAgent filter', count($onlyUa) === 1 && $onlyUa[0]['name'] === 'UserAgent');

echo "\n== routing of the imported stream ==\n";
// Bot/proxy need the detector's tables; routing is checked on the rest.
$routing = array_values(array_filter($out, static fn($f) => $f['name'] !== 'Bot'));
$stream = ['filters_json' => json_encode($routing), 'filters_logic' => 'or'];
$visit = static function (string $uaStr, array $extra = []) use ($stream): bool {
    $v = array_merge([
        'ip' => '85.26.164.10', 'country' => 'RU',
        'device' => strtolower(orbitraDetectDeviceType($uaStr)),
        'os' => orbitraUaOsFamily($uaStr), 'browser' => orbitraUaBrowserFamily($uaStr),
        'userAgent' => $uaStr, 'referer' => '', 'params' => [], 'rawParams' => [],
    ], $extra);
    return streamMatchesFilters($stream, $v, null);
};
$iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';
$android = 'Mozilla/5.0 (Linux; Android 13; SM-A536B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36';
check('real iPhone → not intercepted (goes to the offer)', $visit($iphone, ['rawParams' => ['sub_id_1' => '35']]) === false);
check('real Android Chrome → not intercepted', $visit($android, ['rawParams' => ['sub_id_1' => '35']]) === false);
check('iPhone with unreplaced {{age}} → white', $visit($iphone, ['rawParams' => ['sub_id_1' => '{{age}}']]) === true);
check('Android from target.my.com → white', $visit($android, ['referer' => 'https://target.my.com/x']) === true);
check('Ubuntu desktop → white', $visit('Mozilla/5.0 (X11; Ubuntu; Linux x86_64; rv:120.0) Gecko/20100101 Firefox/120.0') === true);
check('okhttp → white', $visit('okhttp/4.9.2') === true);
check('Chrome/63.0.3239.84 on Android → white',
    $visit('Mozilla/5.0 (Linux; Android 8.0; SM-G950F) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/63.0.3239.84 Mobile Safari/537.36') === true);
check('Opera Mini → white', $visit('Opera/9.80 (Android; Opera Mini/36.2.2254/119.132; U; id) Presto/2.12.423 Version/12.16') === true);
check('moderator IP → white', $visit($iphone, ['ip' => '5.61.20.135']) === true);
check('same stream under AND would catch nobody real', streamMatchesFilters(['filters_json' => $stream['filters_json']],
    ['ip' => '85.26.164.10', 'device' => 'desktop', 'os' => 'Linux', 'browser' => 'Chrome',
     'userAgent' => 'Mozilla/5.0 (X11; Linux x86_64) Chrome/120', 'referer' => '', 'params' => [], 'rawParams' => []], null) === false);

echo "\n" . str_repeat('-', 60) . "\n";
echo "$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
