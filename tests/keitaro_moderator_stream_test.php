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

echo "\n== what the release check caught ==\n";
// A User-Agent string carries ";" and ", " of its own: cutting it like an IP
// list left fragments, the first of which matched every browser of the OS.
$winUa = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
$uaOut = orbitraKeitaroBuildOrbitraFilters([['name' => 'user_agent', 'mode' => 'accept', 'payload' => json_encode([$winUa])]]);
check('a full User-Agent string stays whole', $uaOut === [['name' => 'UserAgent', 'mode' => 'include', 'payload' => [$winUa]]], json_encode($uaOut));
check('it matches only that string, not every Windows browser',
    orbitraUserAgentFilterMatches($uaOut[0]['payload'], $winUa) === true
    && orbitraUserAgentFilterMatches($uaOut[0]['payload'], 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:120.0) Gecko/20100101 Firefox/120.0') === false);
$uaLines = orbitraKeitaroBuildOrbitraFilters([['name' => 'user_agent', 'mode' => 'accept', 'payload' => $winUa . "\nokhttp/4.9.2\n"]]);
check('a plain-text User-Agent list is cut on line breaks only', $uaLines[0]['payload'] === [$winUa, 'okhttp/4.9.2'], json_encode($uaLines));
$ipOut = orbitraKeitaroBuildOrbitraFilters([['name' => 'ip', 'mode' => 'accept', 'payload' => '1.2.3.4;5.6.7.8']]);
check('an IP list is still cut on ";"', $ipOut[0]['payload'] === ['1.2.3.4', '5.6.7.8'], json_encode($ipOut));

// Keitaro's own "Creative ID" / "Ad Campaign ID" filters read URL parameters.
$paramOut = orbitraKeitaroBuildOrbitraFilters([
    ['name' => 'creative_id', 'mode' => 'accept', 'payload' => '["{{baner_id}}"]'],
    ['name' => 'ad_campaign_id', 'mode' => 'accept', 'payload' => '["{{campaign_id}}"]'],
], $dropped, $approx);
check('creative_id / ad_campaign_id → Parameter filters', $paramOut === [
    ['name' => 'Parameter', 'mode' => 'include', 'param' => 'creative_id', 'payload' => ['{{baner_id}}']],
    ['name' => 'Parameter', 'mode' => 'include', 'param' => 'ad_campaign_id', 'payload' => ['{{campaign_id}}']],
], json_encode($paramOut));
check('…and are not counted as dropped', $dropped === [], json_encode($dropped));

// Bot and Proxy both land on "Bot yes, medium": written once.
$dropped = [];
$approx = [];
$botOut = orbitraKeitaroBuildOrbitraFilters([
    ['name' => 'bot', 'mode' => 'accept', 'payload' => '1'],
    ['name' => 'proxy', 'mode' => 'accept', 'payload' => '1'],
], $dropped, $approx, 'or');
check('Bot + Proxy → one Bot filter', count($botOut) === 1 && ($botOut[0]['sensitivity'] ?? '') === 'medium', json_encode($botOut));
check('proxy still reported approximate', ($approx['proxy → Bot'] ?? 0) === 1, json_encode($approx));

// Orbitra files the BSDs and SunOS under OS "Unknown": a "Linux" family made
// from them would never match.
$freebsdUa = 'Mozilla/5.0 (X11; FreeBSD amd64; rv:120.0) Gecko/20100101 Firefox/120.0';
check('Orbitra sees a FreeBSD visitor as OS Unknown (the premise)', orbitraUaOsFamily($freebsdUa) === 'Unknown');
$bsd = orbitraKeitaroBuildOrbitraFilters([['name' => 'os', 'mode' => 'accept', 'payload' => '["FreeBSD","SunOS"]']]);
check('FreeBSD / SunOS → User Agent text, not the Linux family', $bsd === [['name' => 'UserAgent', 'mode' => 'include', 'payload' => ['FreeBSD', 'SunOS']]], json_encode($bsd));
check('…and the FreeBSD visitor is caught', orbitraUserAgentFilterMatches($bsd[0]['payload'], $freebsdUa) === true);
$distros = orbitraKeitaroBuildOrbitraFilters([['name' => 'os', 'mode' => 'accept', 'payload' => '["Kubuntu","VectorLinux","ArchLinux"]']]);
check('every Linux distribution folds into Linux', $distros === [['name' => 'OS', 'mode' => 'include', 'payload' => ['Linux']]], json_encode($distros));

// "Mobile/" sits in every Android Chrome UA ("… Mobile Safari/537.36").
$iOSafari = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';
$androidChrome = 'Mozilla/5.0 (Linux; Android 13; SM-A536B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36';
$ms = orbitraKeitaroBuildOrbitraFilters([['name' => 'browser', 'mode' => 'accept', 'payload' => '["Mobile Safari"]']]);
check('Mobile Safari → an iPhone-Safari pattern', count($ms) === 1 && $ms[0]['name'] === 'UserAgent' && $ms[0]['payload'] === ['/Mobile\/[0-9A-Za-z]+ Safari/'], json_encode($ms));
check('…matches Safari on an iPhone', orbitraUserAgentFilterMatches($ms[0]['payload'], $iOSafari) === true);
check('…and does not pull in Android Chrome', orbitraUserAgentFilterMatches($ms[0]['payload'], $androidChrome) === false);

// A short name with no signature must not become a bare "contains": "IE"
// sits inside "like Gecko", "Go" inside "Gecko".
$short = orbitraKeitaroBuildOrbitraFilters([['name' => 'browser', 'mode' => 'accept', 'payload' => '["Go"]']], $dropped, $approx, 'or');
check('an unknown browser name becomes a whole-word pattern', $short === [['name' => 'UserAgent', 'mode' => 'include', 'payload' => ['/\bGo\b/']]], json_encode($short));
check('…that does not match "Gecko"', orbitraUserAgentFilterMatches($short[0]['payload'], $androidChrome) === false);
check('IE is the Internet Explorer family', orbitraKeitaroBrowserFamily('IE') === 'Internet Explorer');
$fam = orbitraKeitaroBuildOrbitraFilters([['name' => 'browser', 'mode' => 'accept', 'payload' => '["Yandex Browser","Samsung Internet","Chrome"]']]);
check('names the matcher knows stay verbatim; "Samsung Internet" becomes its "Samsung Browser"',
    $fam === [['name' => 'Browser', 'mode' => 'include', 'payload' => ['Yandex Browser', 'Samsung Browser', 'Chrome']]], json_encode($fam));
check('…"Samsung Browser" is what the matcher compares',
    browserMatchesToken('Samsung Browser', 'Samsung Browser', 'Mozilla/5.0 (Linux; Android 13) SamsungBrowser/22.0 Chrome/120 Mobile Safari/537.36')
    && !browserMatchesToken('Samsung Internet', 'Samsung Browser', 'Mozilla/5.0 (Linux; Android 13) SamsungBrowser/22.0 Chrome/120 Mobile Safari/537.36'));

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
