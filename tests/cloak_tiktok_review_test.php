<?php
// TikTok / ByteDance moderation detection: the ASN signal (tiktok_review_asn),
// the prefix-feed signal (tiktok_review_range), the opt-in hard-signal switch
// (settings key bot_tiktok_review_hard_signal / config tiktok_review_hard_signal),
// the TikTokSpider crawler UA — and the guarantee that a real visitor in the
// TikTok in-app browser (a mobile carrier ASN, musical_ly / BytedanceWebview
// UA) is never flagged by any of it.
//
// The range feed is a FIXTURE: IpRanges::useDir() points at a temp directory,
// so nothing here depends on this install's var/ipranges or on the network.

require_once __DIR__ . '/../core/CloakDetector.php';
require_once __DIR__ . '/../core/IpRanges.php';

$failures = [];
$cases = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$failures, &$cases): void {
    $cases++;
    if (!$ok) {
        $failures[] = $name . ($detail !== '' ? " — {$detail}" : '');
    }
};

$browserUa = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/127.0.0.0 Safari/537.36';
// Real TikTok in-app browser (iOS), as the UA parsers in core/UserAgent.php and
// core/stream_match.php recognise it.
$tiktokInAppUa = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 '
    . '(KHTML, like Gecko) Mobile/15E148 musical_ly_35.1.0 JsSdk/2.0 NetType/4G Channel/App Store '
    . 'ByteLocale/en Region/US ByteFullLocale/en isDarkMode/0 WKWebView/1 BytedanceWebview/d8a21c6';

$tmpDir = sys_get_temp_dir() . '/orbitra_tiktok_review_' . getmypid();
@mkdir($tmpDir, 0775, true);
file_put_contents($tmpDir . '/bytedance_ranges.txt', "71.18.1.0/24\n# comment\n2605:340::/48\nnot-a-prefix\n");
IpRanges::useDir($tmpDir);
register_shutdown_function(static function () use ($tmpDir) {
    foreach (glob($tmpDir . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($tmpDir);
});

$visitor = static function (array $o = []) use ($browserUa): array {
    return array_merge([
        'ip' => '73.1.2.3',
        'user_agent' => $browserUa,
        'asn' => 'AS7922',
        'isp' => 'Comcast Cable Communications LLC',
        'accept_language' => 'en-US,en;q=0.9',
    ], $o);
};
$config = static function (string $sensitivity, array $o = []): array {
    return array_merge([
        'detect_datacenter' => true, 'detect_vpn' => true, 'detect_bots' => true,
        'detect_ua' => true, 'sensitivity' => $sensitivity,
        'tiktok_review_hard_signal' => false,
    ], $o);
};
$codes = static fn(array $r): array => array_map([CloakDetector::class, 'reasonCode'], $r['reasons']);
$reviewCodes = static fn(array $r): array => array_values(array_filter(
    $codes($r),
    static fn($c) => in_array($c, ['tiktok_review_asn', 'tiktok_review_range'], true)
));

// ── Bundled ASN data ───────────────────────────────────────────────────────
$asnFile = json_decode((string) file_get_contents(__DIR__ . '/../core/data/asn_blocklist.json'), true);
$tt = array_map('intval', $asnFile['tiktok_review'] ?? []);
foreach ([396986, 138699, 11983, 150436, 137718] as $asn) {
    $check("AS{$asn} is in tiktok_review", in_array($asn, $tt, true));
}
foreach ([139190, 135330] as $asn) {
    $check("AS{$asn} (not ByteDance) must stay out of tiktok_review", !in_array($asn, $tt, true));
}
$dc = array_map('intval', $asnFile['datacenter_hosting'] ?? []);
$check('ByteDance ASNs are not in datacenter_hosting (opt-in design, like Meta)', array_intersect($tt, $dc) === []);

// ── ASN signal ─────────────────────────────────────────────────────────────
foreach ($tt as $asn) {
    $r = CloakDetector::detect($visitor(['asn' => "AS{$asn}", 'isp' => '']), $config('high'));
    $check("AS{$asn} produces tiktok_review_asn", $reviewCodes($r) === ['tiktok_review_asn'], implode(',', $r['reasons']));
}
$asnOnly = $visitor(['asn' => 'AS396986', 'isp' => '']);
$r = CloakDetector::detect($asnOnly, $config('medium'));
$check('evidence is the ASN', in_array('tiktok_review_asn:AS396986', $r['reasons'], true), implode(',', $r['reasons']));

// default (soft): needs a second signal on medium, ignored on low, alone on high
foreach ([['low', false], ['medium', false], ['high', true]] as [$sens, $expect]) {
    $r = CloakDetector::detect($asnOnly, $config($sens));
    $check("ASN hit, soft, {$sens}", (bool) $r['is_suspicious'] === $expect, implode(',', $r['reasons']));
}
$r = CloakDetector::detect($visitor(['asn' => 'AS396986', 'isp' => '', 'accept_language' => '']), $config('medium'));
$check('ASN hit + a second soft signal blocks medium by default', $r['is_suspicious'] === true);

// opted in (hard): conclusive at every sensitivity
foreach (['low', 'medium', 'high'] as $sens) {
    $r = CloakDetector::detect($asnOnly, $config($sens, ['tiktok_review_hard_signal' => true]));
    $check("ASN hit, hard, {$sens}", $r['is_suspicious'] === true, implode(',', $r['reasons']));
}

// the layer switch: no datacenter detection, no signal
$r = CloakDetector::detect($asnOnly, $config('high', ['detect_datacenter' => false, 'tiktok_review_hard_signal' => true]));
$check('detect_datacenter=false silences the signal', $reviewCodes($r) === [], implode(',', $r['reasons']));

// ── Range feed signal (works without GeoLite2-ASN) ─────────────────────────
$rangeOnly = $visitor(['ip' => '71.18.1.77', 'asn' => '', 'isp' => '']);
$r = CloakDetector::detect($rangeOnly, $config('high'));
$check('feed IPv4 hit gives tiktok_review_range:CIDR', in_array('tiktok_review_range:71.18.1.0/24', $r['reasons'], true), implode(',', $r['reasons']));
$r = CloakDetector::detect($visitor(['ip' => '2605:340::1234', 'asn' => '', 'isp' => '']), $config('high'));
$check('feed IPv6 hit', in_array('tiktok_review_range:2605:340::/48', $r['reasons'], true), implode(',', $r['reasons']));
$r = CloakDetector::detect($visitor(['ip' => '71.18.2.1', 'asn' => '', 'isp' => '']), $config('high'));
$check('IP outside the feed: no signal', $reviewCodes($r) === [], implode(',', $r['reasons']));
foreach ([['medium', false], ['low', false]] as [$sens, $expect]) {
    $r = CloakDetector::detect($rangeOnly, $config($sens));
    $check("range hit, soft, {$sens}", (bool) $r['is_suspicious'] === $expect);
}
foreach (['low', 'medium', 'high'] as $sens) {
    $r = CloakDetector::detect($rangeOnly, $config($sens, ['tiktok_review_hard_signal' => true]));
    $check("range hit, hard, {$sens}", $r['is_suspicious'] === true);
}
// ASN and range both hit: ONE signal, so default medium is not tipped over by a double count
$both = $visitor(['ip' => '71.18.1.77', 'asn' => 'AS396986', 'isp' => '']);
$r = CloakDetector::detect($both, $config('medium'));
$check('ASN + range count as a single signal', $reviewCodes($r) === ['tiktok_review_asn'], implode(',', $r['reasons']));
$check('ASN + range do not block medium by default', $r['is_suspicious'] === false);
// missing feed file: silent
IpRanges::useDir($tmpDir . '/missing');
$r = CloakDetector::detect($rangeOnly, $config('high'));
$check('missing feed file: no signal, no crash', $reviewCodes($r) === []);
IpRanges::useDir($tmpDir);

// ── Real TikTok users must never trip it ───────────────────────────────────
$carriers = [
    ['AS21928', 'T-Mobile USA, Inc.', '172.58.10.20'],
    ['AS7922', 'Comcast Cable Communications LLC', '73.1.2.3'],
    ['AS25513', 'MTS PJSC', '85.26.1.2'],
    ['AS55836', 'Reliance Jio Infocomm Limited', '49.36.1.2'],
];
foreach ($carriers as [$asn, $isp, $ip]) {
    foreach (['low', 'medium', 'high'] as $sens) {
        $r = CloakDetector::detect(
            $visitor(['ip' => $ip, 'asn' => $asn, 'isp' => $isp, 'user_agent' => $tiktokInAppUa]),
            $config($sens, ['tiktok_review_hard_signal' => true])
        );
        $check("TikTok in-app UA on {$asn} ({$sens}) is clean", $r['is_suspicious'] === false && $r['reasons'] === [], implode(',', $r['reasons']));
    }
}
// the in-app UA alone says nothing about the network: the same UA from a ByteDance ASN is still a hit
$r = CloakDetector::detect($visitor(['asn' => 'AS138699', 'isp' => '', 'user_agent' => $tiktokInAppUa]), $config('low', ['tiktok_review_hard_signal' => true]));
$check('network signal does not depend on the UA', $r['is_suspicious'] === true);

// ── Crawler UA ─────────────────────────────────────────────────────────────
$spiderUa = 'Mozilla/5.0 (Linux; Android 5.0) AppleWebKit/537.36 (KHTML, like Gecko) Mobile Safari/537.36 (compatible; TikTokSpider; ttspider-feedback@tiktok.com)';
$r = CloakDetector::detect($visitor(['user_agent' => $spiderUa]), $config('low'));
$check('TikTokSpider UA is a hard crawler signal', $r['is_suspicious'] === true && in_array('crawler_or_tool_ua:tiktokspider', $r['reasons'], true), implode(',', $r['reasons']));
$r = CloakDetector::detect($visitor(['user_agent' => 'Mozilla/5.0 (compatible; Bytespider; spider-feedback@bytedance.com)']), $config('low'));
$check('Bytespider stays a hard crawler signal', $r['is_suspicious'] === true);

// ── Settings row drives the default when the config does not say ───────────
$memo = new ReflectionProperty(CloakDetector::class, 'tiktokReviewHardSignal');
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT)');
$pdo->exec('CREATE TABLE bot_ips (id INTEGER PRIMARY KEY, ip_or_cidr TEXT NOT NULL)');
$pdo->exec('CREATE TABLE bot_signatures (id INTEGER PRIMARY KEY, signature TEXT NOT NULL)');
$noOverride = $config('medium');
unset($noOverride['tiktok_review_hard_signal']);
foreach ([[null, false], ['0', false], ['1', true]] as [$stored, $expect]) {
    $pdo->exec('DELETE FROM settings');
    if ($stored !== null) {
        $pdo->prepare("INSERT INTO settings (key, value) VALUES ('bot_tiktok_review_hard_signal', ?)")->execute([$stored]);
    }
    $memo->setValue(null, null);
    $r = CloakDetector::detect($asnOnly + ['pdo' => $pdo], $noOverride);
    $check('settings bot_tiktok_review_hard_signal=' . var_export($stored, true) . ' on medium', (bool) $r['is_suspicious'] === $expect);
}
$memo->setValue(null, null);
// the setting is independent of the Meta/range one
$pdo->exec('DELETE FROM settings');
$pdo->exec("INSERT INTO settings (key, value) VALUES ('bot_iprange_hard_signal', '1')");
$memo->setValue(null, null);
$r = CloakDetector::detect($asnOnly + ['pdo' => $pdo], $noOverride);
$check('bot_iprange_hard_signal does not turn the TikTok signal hard', $r['is_suspicious'] === false);
$memo->setValue(null, null);

if ($failures) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}
echo "CloakDetector TikTok review tests passed ({$cases} cases)." . PHP_EOL;
