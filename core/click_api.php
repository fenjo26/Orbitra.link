<?php
// Keitaro-like Click API (minimal v3 compatibility layer).
// Entry point: /click_api/v3?token=...&log=1&info=1
//
// Design notes:
// - Must work with Orbitra's default Nginx config (try_files -> /index.php).
//   So index.php routes /click_api/v3 here explicitly.
// - Token is stored on campaigns.token (imported from Keitaro dumps).
// - Returns JSON describing what headers (Location) would be sent, plus optional info/log.
//
// This intentionally does NOT attempt to fully implement Keitaro's uniqueness_cookie flow yet.

require_once __DIR__ . '/geo_databases.php';
require_once __DIR__ . '/Device.php';
require_once __DIR__ . '/UserAgent.php';
require_once __DIR__ . '/OfferUrl.php';
require_once __DIR__ . '/offer_cap.php';
require_once __DIR__ . '/CloakDetector.php';
require_once __DIR__ . '/StreamFilters.php';
require_once __DIR__ . '/ip_access.php';
require_once __DIR__ . '/PopupConfig.php';
require_once __DIR__ . '/SessionReplay.php';
require_once __DIR__ . '/BrowserCheck.php';
require_once __DIR__ . '/click_logger.php';
// The router's stream matcher: this API's own copy answered "matched" for
// most filter types (see orbitraClickApiStreamMatchesFilters).
require_once __DIR__ . '/stream_match.php';

function orbitraClickApiGetSettings(PDO $pdo): array
{
    $settings = [];
    try {
        // Only the keys the Click API consumes (see index.php for the
        // sibling change): SELECT * moved megabytes on grown installs.
        $stmtSets = $pdo->query("SELECT key, value FROM settings WHERE key IN ("
            . "'postback_key', 'stats_enabled', 'ignore_prefetch', 'click_api_enabled')");
        if ($stmtSets) {
            foreach ($stmtSets->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (isset($row['key'])) {
                    $settings[(string) $row['key']] = (string) ($row['value'] ?? '');
                }
            }
        }
    } catch (Throwable $e) {
        // ignore
    }
    // Dev/test safety net, same as index.php (see core/settings_guard.php).
    if (getenv('ORBITRA_SETTINGS_GUARD') === '1') {
        require_once __DIR__ . '/settings_guard.php';
        $settings = new OrbitraSettingsGuard($settings);
    }
    return $settings;
}

// index.php defines issueLpToken() before routing here, but router.php does not —
// and the {offer} macro in an action landing's body needs a signed transition
// token for the click this API just logged. Same implementation, guarded.
if (!function_exists('issueLpToken')) {
    function issueLpToken($clickId, $secret, $ttl = 86400)
    {
        $payload = base64_encode(json_encode(['c' => $clickId, 'e' => time() + (int) $ttl]));
        $payload = rtrim(strtr($payload, '+/', '-_'), '=');
        $sig = substr(hash_hmac('sha256', $payload, $secret), 0, 32);
        return $payload . '.' . $sig;
    }
}

// Shared click-parameter capture: the same whitelist + source aliases the
// redirect path uses. Capturing only the legacy Keitaro keys here used to drop
// ad_id/adset_id/campaign_id — the very keys cost import matches on — for every
// click arriving through this API (KClient PHP/JS, Tracking Script, banners).
require_once __DIR__ . '/ClickParams.php';

function orbitraClickApiGenerateUuid(): string
{
    // ТЗ 1.9.8: the single time-ordered generator (was inline uuid4).
    return orbitraGenerateClickId();
}

function orbitraClickApiGetClientIp(): string
{
    // Allows overriding via Click API param (for testing/integrations).
    $ipFromQuery = trim((string) ($_GET['ip'] ?? ''));
    if ($ipFromQuery !== '' && filter_var($ipFromQuery, FILTER_VALIDATE_IP)) {
        return $ipFromQuery;
    }

    return orbitraClientIp();
}

function orbitraClickApiGetUserAgent(): string
{
    $uaFromQuery = (string) ($_GET['user_agent'] ?? $_GET['ua'] ?? '');
    if (trim($uaFromQuery) !== '') {
        return $uaFromQuery;
    }
    return (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
}

/**
 * Do the IP and User-Agent of this request really belong to one visitor?
 *
 * Only then may the debounce compare them. A server-side integration that does
 * not forward the visitor's IP (or sits behind a proxy and forwards a private
 * or Cloudflare edge address) shows one address for everybody: collapsing its
 * repeats would merge different people into one click.
 */
function orbitraClickApiVisitorIdentified(string $ip, string $userAgent): bool
{
    if (trim($userAgent) === ''
        || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
        || orbitraIpIsCloudflare($ip)) {
        return false;
    }
    if (filter_var(trim((string) ($_GET['ip'] ?? '')), FILTER_VALIDATE_IP) !== false) {
        return true;
    }
    // No forwarded IP: only a browser calling directly (tracking.js, kclient.js)
    // is its own visitor. Browsers send Accept-Language, HTTP libraries do not;
    // a forwarded User-Agent also means a server is calling.
    return trim((string) ($_GET['user_agent'] ?? $_GET['ua'] ?? '')) === ''
        && trim((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')) !== '';
}

/**
 * Did the caller tell us the visitor's Accept-Language at all? KClient PHP
 * forwards it as `language` (sent even when empty, so "the visitor has none"
 * stays visible). Older clients never sent the key: the request's own header
 * is the client server's, and "empty" there must not read as a bot signal.
 */
function orbitraClickApiAcceptLanguageUnknown(): bool
{
    return !array_key_exists('language', $_GET)
        && trim((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')) === '';
}

function orbitraClickApiDetectAcceptLanguageRaw(): string
{
    $langFromQuery = trim((string) ($_GET['language'] ?? ''));
    if ($langFromQuery !== '') {
        return $langFromQuery;
    }
    return trim((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''));
}

function orbitraClickApiNormalizeLanguageCode(string $value): string
{
    $value = strtolower(trim($value));
    if ($value === '' || $value === '*') {
        return 'Unknown';
    }

    $value = explode(',', $value)[0];
    $value = explode(';', $value)[0];
    $value = trim($value);
    if ($value === '') {
        return 'Unknown';
    }

    $primary = preg_split('/[-_]/', $value)[0] ?? '';
    $primary = preg_replace('/[^a-z]/', '', $primary);
    if ($primary === '') {
        return 'Unknown';
    }

    return $primary;
}

function orbitraClickApiExtractLanguageCodes(string $headerValue): array
{
    if ($headerValue === '') {
        return [];
    }
    $result = [];
    foreach (explode(',', $headerValue) as $rawPart) {
        $normalized = orbitraClickApiNormalizeLanguageCode($rawPart);
        if ($normalized === 'Unknown') {
            continue;
        }
        if (!in_array($normalized, $result, true)) {
            $result[] = $normalized;
        }
    }
    return $result;
}

function orbitraClickApiGetDeviceType(string $ua): string
{
    return orbitraDetectDeviceType($ua);
}

function orbitraClickApiNormalizeGeoString($value, string $default = ''): string
{
    if (!is_string($value)) {
        return $default;
    }
    $value = trim($value);
    if ($value === '' || $value === '-' || strtolower($value) === 'unknown') {
        return $default;
    }
    return $value;
}

function orbitraClickApiFillGeoData(array &$target, array $source): void
{
    foreach (['country_code', 'region', 'city', 'zipcode', 'timezone'] as $key) {
        if ((empty($target[$key]) || $target[$key] === 'Unknown') && !empty($source[$key])) {
            $target[$key] = (string) $source[$key];
        }
    }

    if ($target['latitude'] === null && array_key_exists('latitude', $source)) {
        $target['latitude'] = orbitraGeoCoordinate($source['latitude'], -90, 90);
    }
    if ($target['longitude'] === null && array_key_exists('longitude', $source)) {
        $target['longitude'] = orbitraGeoCoordinate($source['longitude'], -180, 180);
    }
}

function orbitraClickApiGetGeoData(string $ip): array
{
    orbitraGeoMigrateMisplacedProxy(dirname(__DIR__));

    // Local databases only, as in index.php getGeoData(); shared with click.php.
    $geo = [
        'country_code' => 'Unknown',
        'region' => '',
        'city' => '',
        'latitude' => null,
        'longitude' => null,
        'zipcode' => '',
        'timezone' => '',
        'asn' => '',
        'isp' => '',
        'is_proxy' => 0,
        'proxy_type' => '',
        'proxy_threat' => '',
        'proxy_provider' => '',
        'proxy_fraud_score' => null,
        'carrier' => '',
        'connection_type' => '',
    ];

    if (in_array($ip, ['127.0.0.1', '::1'], true)) {
        $geo['country_code'] = 'Local';
        return $geo;
    }

    // An operator-uploaded Keitaro geo file goes first, as in index.php.
    $keitaroGeo = orbitraLookupKeitaroGeo($ip, dirname(__DIR__));
    if ($keitaroGeo) {
        orbitraClickApiFillGeoData($geo, $keitaroGeo);
    }
    $ip2locRecord = null;

    $ip2locCandidates = [
        __DIR__ . '/../geo/IP2LOCATION-LITE-DB11.BIN',
        __DIR__ . '/../geo/IP2LOCATION-LITE.BIN',
    ];
    $ip2locDb = null;
    foreach ($ip2locCandidates as $candidate) {
        if (file_exists($candidate)) {
            $ip2locDb = $candidate;
            break;
        }
    }

    $ip2locHeader = $ip2locDb ? orbitraGeoBinHeader($ip2locDb) : null;
    if ($ip2locDb !== null && ($ip2locHeader['product_code'] ?? null) !== 2 && class_exists('\\IP2Location\\Database')) {
        try {
            $db = new \IP2Location\Database($ip2locDb, \IP2Location\Database::FILE_IO);
            $records = $db->lookup($ip, \IP2Location\Database::ALL);
            if ($records && is_array($records)) {
                $ip2locRecord = $records;
                orbitraClickApiFillGeoData($geo, [
                    'country_code' => orbitraClickApiNormalizeGeoString($records['countryCode'] ?? $records['country_code'] ?? '', ''),
                    'region' => orbitraClickApiNormalizeGeoString($records['regionName'] ?? $records['region_name'] ?? '', ''),
                    'city' => orbitraClickApiNormalizeGeoString($records['cityName'] ?? $records['city_name'] ?? '', ''),
                    'latitude' => $records['latitude'] ?? null,
                    'longitude' => $records['longitude'] ?? null,
                    'zipcode' => orbitraClickApiNormalizeGeoString($records['zipCode'] ?? $records['zipcode'] ?? '', ''),
                    'timezone' => orbitraClickApiNormalizeGeoString($records['timeZone'] ?? $records['timezone'] ?? '', ''),
                ]);
            }
        } catch (Throwable $e) {
            // ignore
        }
    }

    $maxMindDb = __DIR__ . '/../geo/GeoLite2-City.mmdb';
    if (file_exists($maxMindDb) && class_exists('\\GeoIp2\\Database\\Reader')) {
        try {
            $reader = new \GeoIp2\Database\Reader($maxMindDb);
            $record = $reader->city($ip);
            orbitraClickApiFillGeoData($geo, [
                'country_code' => orbitraClickApiNormalizeGeoString($record->country->isoCode ?? '', ''),
                'region' => orbitraClickApiNormalizeGeoString($record->mostSpecificSubdivision->name ?? '', ''),
                'city' => orbitraClickApiNormalizeGeoString($record->city->name ?? '', ''),
                'latitude' => $record->location->latitude ?? null,
                'longitude' => $record->location->longitude ?? null,
                'timezone' => orbitraClickApiNormalizeGeoString($record->location->timeZone ?? '', ''),
            ]);
        } catch (Throwable $e) {
            // ignore
        }
    }

    $sxGeoDat = __DIR__ . '/../var/geoip/SxGeoCity/SxGeoCity.dat';
    $sxGeoParser = __DIR__ . '/SxGeo.php';
    if (file_exists($sxGeoDat) && file_exists($sxGeoParser)) {
        require_once $sxGeoParser;
        try {
            if (class_exists('OrbitraSxGeo')) {
                $sxGeo = new OrbitraSxGeo($sxGeoDat);
                $country = $sxGeo->getCountry($ip);
                orbitraClickApiFillGeoData($geo, [
                    'country_code' => orbitraClickApiNormalizeGeoString((string) $country, ''),
                ]);
            }
        } catch (Throwable $e) {
            // ignore
        }
    }

    $maxMindAsnDb = __DIR__ . '/../geo/GeoLite2-ASN.mmdb';
    if (file_exists($maxMindAsnDb) && class_exists('\\GeoIp2\\Database\\Reader')) {
        try {
            $reader = new \GeoIp2\Database\Reader($maxMindAsnDb);
            $record = $reader->asn($ip);
            if (!empty($record->autonomousSystemNumber)) {
                $geo['asn'] = 'AS' . (int) $record->autonomousSystemNumber;
            }
            $geo['isp'] = orbitraClickApiNormalizeGeoString($record->autonomousSystemOrganization ?? '', '');
        } catch (Throwable $e) {
            // try the IP2Location ASN database below
        }
    }

    if ($geo['asn'] === '' || $geo['isp'] === '') {
        $asnRecord = orbitraLookupIp2LocationAsn($ip, dirname(__DIR__));
        if ($geo['asn'] === '') {
            $asnValue = orbitraClickApiNormalizeGeoString($asnRecord['asn'] ?? '', '');
            if ($asnValue !== '') {
                $geo['asn'] = stripos($asnValue, 'AS') === 0 ? $asnValue : 'AS' . $asnValue;
            }
        }
        if ($geo['isp'] === '') {
            $geo['isp'] = orbitraClickApiNormalizeGeoString($asnRecord['as'] ?? '', '');
        }
    }

    $proxyRecord = orbitraLookupIp2Proxy($ip, dirname(__DIR__));
    if (!empty($proxyRecord)) {
        $geo['is_proxy'] = (int) ($proxyRecord['isProxy'] ?? 0);
        $geo['proxy_type'] = orbitraClickApiNormalizeGeoString($proxyRecord['proxyType'] ?? '', '');
        $geo['proxy_threat'] = orbitraClickApiNormalizeGeoString($proxyRecord['threat'] ?? '', '');
        $geo['proxy_provider'] = orbitraClickApiNormalizeGeoString($proxyRecord['provider'] ?? '', '');
        $geo['proxy_fraud_score'] = is_numeric($proxyRecord['fraudScore'] ?? null)
            ? (int) $proxyRecord['fraudScore']
            : null;
        if ($geo['asn'] === '') {
            $proxyAsn = orbitraClickApiNormalizeGeoString($proxyRecord['asn'] ?? '', '');
            if ($proxyAsn !== '') {
                $geo['asn'] = stripos($proxyAsn, 'AS') === 0 ? $proxyAsn : 'AS' . $proxyAsn;
            }
        }
        if ($geo['isp'] === '') {
            $geo['isp'] = orbitraClickApiNormalizeGeoString($proxyRecord['isp'] ?? ($proxyRecord['as'] ?? ''), '');
        }
    }

    // No external lookup for an unresolved country, region or city. This copy
    // used to call ip-api.com synchronously here (2 s timeout). The router
    // dropped that on purpose — "a blocking request to a third party is not
    // [acceptable]" (getGeoData() in index.php): the free tier throttles at 45
    // requests a minute, and every throttled click then paid the whole timeout.
    // An install without a geo database reads "Unknown" here exactly as it does
    // on the redirect path.
    if ($geo['isp'] === '' && !empty($keitaroGeo['isp'])) {
        $geo['isp'] = (string) $keitaroGeo['isp'];
    }
    // Mobile operator / connection type, when a source for them exists.
    $network = orbitraLookupNetwork($ip, dirname(__DIR__), $ip2locRecord);
    $geo['carrier'] = $network['carrier'];
    $geo['connection_type'] = $network['connection_type'];

    if ($geo['country_code'] === '') {
        $geo['country_code'] = 'Unknown';
    }

    return $geo;
}

function orbitraClickApiSelectWeightedItem(array $items): ?array
{
    if (empty($items)) {
        return null;
    }
    $items = array_values(array_filter($items, function($it) {
        if (isset($it['state']) && ($it['state'] === 'disabled' || $it['state'] === 'paused')) return false;
        if (isset($it['is_active']) && ($it['is_active'] === false || $it['is_active'] === 0 || $it['is_active'] === '0')) return false;
        return true;
    }));
    if (empty($items)) {
        return null;
    }
    $totalW = 0;
    foreach ($items as $it) {
        $w = (int) ($it['weight'] ?? 0);
        if ($w < 0) $w = 0;
        $totalW += $w;
    }
    if ($totalW > 0) {
        $rand = mt_rand(1, (int) $totalW);
        $curW = 0;
        foreach ($items as $it) {
            $curW += max(0, (int) ($it['weight'] ?? 0));
            if ($rand <= $curW) {
                return $it;
            }
        }
    }
    return $items[0];
}

function orbitraClickApiStreamMatchesFilters(array $stream, string $ip, string $country, string $deviceType, array $languageCodes, string $userAgent, array $geoData, string $acceptLanguageRaw, PDO $pdo, array $rawParams = [], array $clickParams = []): bool
{
    // The router's own matcher (core/stream_match.php), on the visitor exactly
    // as index.php builds it. This used to be a shortened copy that answered
    // "matched" for the OS, Browser, IP, ISP, Keyword, Referer, Weekday and
    // Time filters and knew neither the unknown-country policy nor the global
    // Bot ISP list — so a KClient / Tracking Script / banner click landed in a
    // stream those filters were meant to keep it out of, and the same campaign
    // routed differently depending on the entry point.
    require_once __DIR__ . '/click_logger.php';
    // Uniqueness for the "Unique" stream filter: one indexed read, and only
    // when some stream of the campaign filters on it.
    $isUniqueForFilter = null;
    if (orbitraStreamsNeedUniqueness([$stream]) && (int) ($stream['campaign_id'] ?? 0) > 0) {
        $stmtCamp = $pdo->prepare('SELECT uniqueness_hours, uniqueness_method FROM campaigns WHERE id = ? LIMIT 1');
        $stmtCamp->execute([(int) $stream['campaign_id']]);
        $uniqCamp = $stmtCamp->fetch(PDO::FETCH_ASSOC);
        $stmtCamp->closeCursor();
        if ($uniqCamp && (int) ($uniqCamp['uniqueness_hours'] ?? 0) > 0) {
            $isUniqueForFilter = !orbitraFindUniquenessConflict($pdo, (int) $stream['campaign_id'], $ip, $userAgent,
                (int) $uniqCamp['uniqueness_hours'], (string) ($uniqCamp['uniqueness_method'] ?? ''));
        }
    }
    $visitor = [
        'ip' => $ip,
        'country' => $country,
        'device' => $deviceType,
        'os' => orbitraUaOsFamily($userAgent),
        'isUnique' => $isUniqueForFilter,
        'browser' => orbitraUaBrowserFamily($userAgent),
        'languageCodes' => $languageCodes,
        'userAgent' => $userAgent,
        // The client forwards the visitor's Referer as se_referrer; the
        // request's own header belongs to the calling server.
        'referer' => orbitraCloakVisitorHeadersFromParams($rawParams)['http_referer'],
        'params' => $clickParams,
        'rawParams' => $rawParams,
        'timezone' => (string) ($geoData['timezone'] ?? ''),
        'isp' => (string) ($geoData['isp'] ?? ''),
        'asn' => (string) ($geoData['asn'] ?? ''),
        'carrier' => (string) ($geoData['carrier'] ?? ''),
        'connectionType' => (string) ($geoData['connection_type'] ?? ''),
        'isProxy' => (int) ($geoData['is_proxy'] ?? 0),
        'proxyType' => (string) ($geoData['proxy_type'] ?? ''),
        'proxyThreat' => (string) ($geoData['proxy_threat'] ?? ''),
        'proxyProvider' => (string) ($geoData['proxy_provider'] ?? ''),
        'proxyFraudScore' => $geoData['proxy_fraud_score'] ?? null,
        'acceptLanguage' => $acceptLanguageRaw,
        // An older client never sent the language key: "empty" is not a bot signal.
        'acceptLanguageUnknown' => orbitraClickApiAcceptLanguageUnknown(),
    ];
    return streamMatchesFilters($stream, $visitor, $pdo);
}

function orbitraClickApiV3(PDO $pdo): void
{
    // Ensure optional GeoIP dependencies can autoload (index.php loads it too, but router.php does not).
    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (file_exists($autoload)) {
        require_once $autoload;
    }

    // Heal double-"?" query strings BEFORE the token read below: the token is
    // the first query pair on these URLs and is exactly what a malformed
    // concatenation corrupts. No-op for normal traffic.
    require_once __DIR__ . '/ClickParams.php';
    orbitraHealQueryString($_GET, $_SERVER['QUERY_STRING'] ?? '');

    $token = trim((string) ($_GET['token'] ?? ''));
    $wantLog = ((string) ($_GET['log'] ?? '0')) === '1';
    $wantInfo = ((string) ($_GET['info'] ?? '0')) === '1';
    $forceRedirectOffer = ((string) ($_GET['force_redirect_offer'] ?? '0')) === '1';

    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');

    if ($token === '') {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Unauthorized (missing token)']);
        return;
    }

    $settings = orbitraClickApiGetSettings($pdo);
    if (($settings['click_api_enabled'] ?? '1') === '0') {
        http_response_code(409);
        echo json_encode(['status' => 'error', 'message' => 'Click API disabled']);
        return;
    }

    // Apply ignore_prefetch consistently with the other click entry points: a
    // speculative request is answered normally but its click is not logged. The
    // helper is loaded by index.php for this path; require once keeps it safe if
    // the file is ever reached another way.
    if (!function_exists('orbitraShouldSkipClickOnPrefetch')) {
        require_once __DIR__ . '/prefetch.php';
    }
    $prefetchSkipClick = orbitraShouldSkipClickOnPrefetch($settings['ignore_prefetch'] ?? '1');
    // kclient.php calls server-to-server, so the visitor's "X-Purpose: preview"
    // (Facebook's app preloading the page) arrives as a parameter. The client
    // only sends it after marking its own page no-store.
    if (!$prefetchSkipClick && ($settings['ignore_prefetch'] ?? '1') === '1'
        && is_string($_GET['x_purpose'] ?? null)) {
        $prefetchSkipClick = orbitraIsPrefetch(['HTTP_X_PURPOSE' => $_GET['x_purpose']]);
    }

    $stmt = $pdo->prepare("SELECT * FROM campaigns WHERE is_archived = 0 AND token = ? LIMIT 1");
    $stmt->execute([$token]);
    $campaign = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    if (!$campaign) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Unauthorized (campaign not found)']);
        return;
    }

    // Stopped campaigns must not take traffic. The lookup is token-keyed (no
    // ID probing possible) and is_archived is filtered in the WHERE above, so
    // only the state gate is needed here.
    $campaignState = strtolower((string) ($campaign['state'] ?? 'active'));
    if ($campaignState === 'disabled' || $campaignState === 'paused') {
        http_response_code(503);
        echo json_encode(['status' => 'error', 'message' => 'Campaign is not accepting traffic']);
        return;
    }

    // Signed test link (?_t=…): answer with the same routing the campaign URL
    // would produce, but never write a clicks row. tracking.js forwards the
    // landing's query params here, so a test that went through an external
    // landing stays a test.
    $isTestClick = false;
    $testGeoOverride = '';
    if (isset($_GET['_t'])) {
        require_once __DIR__ . '/test_links.php';
        $testSecret = (string) ($settings['postback_key'] ?? '');
        if ($testSecret === '') {
            $testSecret = 'orbitra_secret';
        }
        $testSigCampaign = orbitraValidTestSignature((string) $_GET['_t'], $pdo, $testSecret);
        if ($testSigCampaign !== null && (int) ($testSigCampaign['id'] ?? 0) === (int) ($campaign['id'] ?? 0)) {
            $isTestClick = true;
            if (isset($_GET['_geo']) && preg_match('/^[A-Za-z]{2}$/', (string) $_GET['_geo']) === 1) {
                $testGeoOverride = strtoupper((string) $_GET['_geo']);
            }
        }
    }

    $log = [];
    $campaignId = (int) ($campaign['id'] ?? 0);
    if ($wantLog) {
        $log[] = "Processing campaign {$campaignId}";
    }

    // Session continuation (organic sites): tracking.js remembers its click in
    // localStorage and sends ?_subid= on every following page. A live click of
    // THIS campaign continues — same sub_id, no new clicks row, no re-rotation
    // — so a visitor browsing five pages is one click and one recording, not
    // five. Opt-in: the campaign's "one click per visit" switch must be on, or
    // an upgrade would silently change everyone's click numbers. A request
    // carrying NEW ad markers (a different fbclid, a fresh sub_id_N) is a new
    // campaign entry, not a page of the same visit — the paid click is never
    // swallowed by a remembered one. Anything else (no row, other campaign,
    // stale, bot) falls through to the normal registration below.
    $contSubid = trim((string) ($_GET['_subid'] ?? ''));
    if ($contSubid !== '' && !$isTestClick && preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $contSubid) === 1
            && orbitraReplayCampaignConfig($pdo, $campaignId)['session_continue']) {
        $contClick = null;
        try {
            $stmtCont = $pdo->prepare("SELECT id, campaign_id, stream_id, landing_id, offer_id, is_bot, is_safe_page, parameters_json, created_at
                                       FROM clicks WHERE id = ? LIMIT 1");
            $stmtCont->execute([$contSubid]);
            $contClick = $stmtCont->fetch(PDO::FETCH_ASSOC);
            $stmtCont->closeCursor();
        } catch (Throwable $e) {
            $contClick = null;
        }
        $contWindowHours = (int) ($campaign['uniqueness_hours'] ?? 0);
        if ($contWindowHours <= 0) {
            $contWindowHours = 24;
        }
        $contWindowHours = min($contWindowHours, 168);
        $contFresh = $contClick
            && strtotime((string) $contClick['created_at'] . ' UTC') >= time() - $contWindowHours * 3600;
        // Ad-marker cross-check: compare the markers of THIS request against
        // the ones the remembered click was registered with. Same values (a
        // site propagating its own ?utm through internal links) → still the
        // same visit; anything new or changed → a fresh registration.
        $contMarkersSame = true;
        if ($contClick && $contFresh && (int) $contClick['campaign_id'] === $campaignId) {
            $contStoredParams = json_decode((string) ($contClick['parameters_json'] ?? '{}'), true);
            if (!is_array($contStoredParams)) {
                $contStoredParams = [];
            }
            foreach (array_merge($_GET, $_POST) as $contK => $contV) {
                if (!is_string($contK) || !preg_match('/^(fbclid|gclid|ttclid|twclid|msclkid|wbraid|gbraid|dlclid|ad_id|adset_id|campaign_id|utm_[a-z0-9_]+|sub_id(_[a-z0-9]+)?)$/i', $contK)) {
                    continue;
                }
                if (!array_key_exists($contK, $contStoredParams)
                        || (string) $contStoredParams[$contK] !== (string) $contV) {
                    $contMarkersSame = false;
                    break;
                }
            }
        }
        if ($contClick && $wantLog) {
            $log[] = "Continuation lookup for {$contSubid}: "
                . ((int) $contClick['campaign_id'] === $campaignId && $contFresh && $contMarkersSame ? 'continue' : 'register anew');
        }
        if ($contClick && (int) $contClick['campaign_id'] === $campaignId && $contFresh && $contMarkersSame
                && (int) ($contClick['is_bot'] ?? 0) !== 1 && (int) ($contClick['is_safe_page'] ?? 0) !== 1) {
            // The signed landing→offer transition rebuilt for the continued
            // click: {offer} links on every page resolve to the same offer.
            $contOfferLink = null;
            $contOfferId = (int) ($contClick['offer_id'] ?? 0);
            if ($contOfferId > 0) {
                $lpScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $lpHost = (string) ($_SERVER['HTTP_HOST'] ?? '');
                if ($lpHost !== '') {
                    $lpSecret = $settings['postback_key'] ?? '';
                    if ($lpSecret === '') {
                        $lpSecret = 'orbitra_secret';
                    }
                    $contOfferLink = $lpScheme . '://' . $lpHost . '/?_lp=1'
                        . '&_token=' . urlencode(issueLpToken($contSubid, $lpSecret))
                        . '&offer_id=' . $contOfferId;
                }
            }
            $contResp = [
                'body' => null,
                'contentType' => 'text/html; charset=utf-8',
                'headers' => [],
                'status' => '200',
                'cookies_ttl' => (int) ($campaign['uniqueness_hours'] ?? 24),
                'uniqueness_cookie' => null,
                'info' => [
                    'campaign_id' => $campaignId,
                    'stream_id' => $contClick['stream_id'] !== null ? (int) $contClick['stream_id'] : null,
                    'sub_id' => $contSubid,
                    'type' => 'none',
                    'url' => null,
                    'offer_link' => $contOfferLink,
                    'landing_id' => $contClick['landing_id'] !== null ? (int) $contClick['landing_id'] : null,
                    'offer_id' => $contOfferId > 0 ? $contOfferId : null,
                    'continued' => true,
                ],
            ];
            // The conversion popup rides the continued response too: an
            // organic visitor is on page 3 when the campaign decides to show one.
            $contPopup = orbitraPopupPayloadForClick($pdo, $contSubid);
            if ($contPopup !== null) {
                $cpScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $cpHost = (string) ($_SERVER['HTTP_HOST'] ?? '');
                $contPopup['offer'] = $contOfferLink;
                $contPopup['endpoint'] = $cpScheme . '://' . $cpHost . '/pixel.gif';
                $contPopup['script'] = $cpScheme . '://' . $cpHost . '/popup.js';
                $ppImg = (string) ($contPopup['image'] ?? '');
                if ($ppImg !== '' && $ppImg[0] === '/' && substr($ppImg, 0, 2) !== '//') {
                    $contPopup['image'] = $cpScheme . '://' . $cpHost . $ppImg;
                }
                if ($contPopup['offer'] !== null) {
                    $contResp['info']['popup'] = $contPopup;
                }
            }
            // Browser pixels (core/BrowserPixels.php): every page of the visit.
            require_once __DIR__ . '/BrowserPixels.php';
            [$contPxCampaign, $contPxParams] = orbitraBrowserPixelClickContext($pdo, (string) $contSubid);
            $contPixels = orbitraBrowserPixelInfo($pdo, $contPxCampaign, array_merge($contPxParams, array_filter($_GET, 'is_scalar')), (string) $contSubid);
            if ($contPixels !== null) {
                $contResp['info']['pixels'] = $contPixels;
            }
            // Recording: the same click_id appends to the same recording file,
            // so the pages of the visit glue into one session.
            $contReplay = orbitraReplayArm($pdo, $contSubid);
            if ($contReplay !== null) {
                $rrScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $rrHost = (string) ($_SERVER['HTTP_HOST'] ?? '');
                if ($rrHost !== '') {
                    $contReplay['endpoint'] = $rrScheme . '://' . $rrHost . '/pixel.gif';
                    $contReplay['script'] = $rrScheme . '://' . $rrHost . '/replay.js';
                    $contResp['info']['replay'] = $contReplay;
                }
            }
            if ($wantLog) {
                $contResp['log'] = $log;
            }
            echo json_encode($contResp, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            return;
        }
    }

    $ip = orbitraClickApiGetClientIp();
    $userAgent = orbitraClickApiGetUserAgent();
    $acceptLanguageRaw = orbitraClickApiDetectAcceptLanguageRaw();
    $languageCodes = orbitraClickApiExtractLanguageCodes($acceptLanguageRaw);
    $language = $languageCodes[0] ?? 'Unknown';
    $deviceType = orbitraClickApiGetDeviceType($userAgent);

    if ($wantLog) {
        $log[] = "IP: {$ip}";
        $log[] = "UserAgent: {$userAgent}";
        $log[] = "Language: {$acceptLanguageRaw}";
    }

    $geoData = orbitraClickApiGetGeoData($ip);
    $country = (string) ($geoData['country_code'] ?? 'Unknown');
    // A valid ?_geo= on a test link overrides the resolved country for the
    // stream filters below and the {country} macro.
    if ($testGeoOverride !== '') {
        $country = $testGeoOverride;
    }

    // Shared capture: standard keys, sub_id_N, ad-network IDs, click ids and
    // the campaign source's declared aliases — identical to redirect visits.
    // ($_GET was healed at the top of this handler, before the token read.)
    $incomingParams = array_merge($_GET, $_POST);
    // External clients forward their browser cookies explicitly. Never create a
    // visitor identity from the PHP client's server-to-server HTTP connection.
    $clickParams = orbitraCollectClickParams($pdo, $incomingParams, $_COOKIE, $campaign['source_id'] ?? null, false, $campaignId);
    $parametersJson = json_encode($clickParams, JSON_UNESCAPED_UNICODE);

    $clickId = orbitraClickApiGenerateUuid();
    $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');

    // Streams selection (Intercepting -> Regular -> Fallback).
    $stmt = $pdo->prepare("SELECT * FROM streams WHERE campaign_id = ? AND is_active = 1 ORDER BY position ASC, id ASC");
    $stmt->execute([$campaignId]);
    $allStreams = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Cloak "gate" streams (pass_clean_to_next): a clean visitor is treated as
    // not matching, so selection continues to the streams after it — same rule
    // as the redirect router in index.php. No JS challenge on this path: the
    // Click API is server-to-server and never renders one.
    $cloakGateVisitor = [
        'ip' => $ip,
        'user_agent' => $userAgent,
        'asn' => $geoData['asn'] ?? '',
        'isp' => $geoData['isp'] ?? '',
        'is_proxy' => $geoData['is_proxy'] ?? 0,
        'proxy_type' => $geoData['proxy_type'] ?? '',
        'proxy_threat' => $geoData['proxy_threat'] ?? '',
        'proxy_provider' => $geoData['proxy_provider'] ?? '',
        'proxy_fraud_score' => $geoData['proxy_fraud_score'] ?? null,
        'accept_language' => $acceptLanguageRaw,
        'accept_language_unknown' => orbitraClickApiAcceptLanguageUnknown(),
        'pdo' => $pdo,
    ] + orbitraCloakVisitorHeadersFromParams($incomingParams);
    $streamSelectable = function (array $stream) use ($ip, $country, $deviceType, $languageCodes, $userAgent, $geoData, $acceptLanguageRaw, $pdo, $cloakGateVisitor, $settings, $wantLog, &$log, $incomingParams, $clickParams): bool {
        if (!orbitraClickApiStreamMatchesFilters($stream, $ip, $country, $deviceType, $languageCodes, $userAgent, $geoData, $acceptLanguageRaw, $pdo, $incomingParams, $clickParams)) {
            return false;
        }
        if (($stream['schema_type'] ?? '') === 'cloak') {
            $schema = json_decode((string) ($stream['schema_custom_json'] ?? '{}'), true);
            if (is_array($schema) && filter_var($schema['pass_clean_to_next'] ?? false, FILTER_VALIDATE_BOOL)) {
                $decision = orbitraCloakDecision($schema, $cloakGateVisitor, $settings, (string) $country, (string) $deviceType, '');
                if (empty($decision['show_safe'])) {
                    if ($wantLog) $log[] = "Cloak gate #{$stream['id']}: clean visitor, passing to the next stream";
                    return false;
                }
            }
        }
        return true;
    };

    $selectedStream = null;
    foreach ($allStreams as $stream) {
        if (($stream['type'] ?? 'regular') === 'intercepting') {
            if ($wantLog) $log[] = "Checking stream #{$stream['id']} (intercepting)";
            if ($streamSelectable($stream)) {
                $selectedStream = $stream;
                if ($wantLog) $log[] = "Accepted by filters (intercepting)";
                break;
            }
        }
    }

    if (!$selectedStream) {
        $eligible = [];
        foreach ($allStreams as $stream) {
            if (($stream['type'] ?? 'regular') !== 'regular') continue;
            if ($wantLog) $log[] = "Checking stream #{$stream['id']} (regular)";
            if ($streamSelectable($stream)) {
                $eligible[] = $stream;
                if ($wantLog) $log[] = "Accepted by filters (regular)";
            }
        }

        if (!empty($eligible)) {
            if (($campaign['rotation_type'] ?? 'position') === 'weight') {
                $selectedStream = orbitraClickApiSelectWeightedItem($eligible);
                if ($wantLog) $log[] = "Selected stream by weight: #{$selectedStream['id']}";
            } else {
                $selectedStream = $eligible[0];
                if ($wantLog) $log[] = "Selected stream by position: #{$selectedStream['id']}";
            }
        }
    }

    if (!$selectedStream) {
        foreach ($allStreams as $stream) {
            if (($stream['type'] ?? '') === 'fallback') {
                if ($wantLog) $log[] = "Checking stream #{$stream['id']} (fallback)";
                if ($streamSelectable($stream)) {
                    $selectedStream = $stream;
                    if ($wantLog) $log[] = "Accepted by filters (fallback)";
                    break;
                }
            }
        }
    }

    if (!$selectedStream) {
        http_response_code(404);
        $resp = [
            'body' => null,
            'contentType' => 'application/json; charset=utf-8',
            'headers' => [],
            'status' => '404',
        ];
        if ($wantLog) {
            $resp['log'] = array_merge($log, ['No stream matched']);
        }
        if ($wantInfo) {
            $resp['info'] = [
                'campaign_id' => $campaignId,
                'stream_id' => null,
                'sub_id' => $clickId,
                'type' => 'none',
                'url' => null,
            ];
        }
        echo json_encode($resp, JSON_UNESCAPED_UNICODE);
        return;
    }

    $streamId = (int) ($selectedStream['id'] ?? 0);
    $schemaType = $selectedStream['schema_type'] ?? 'redirect';
    $customSchema = json_decode((string) ($selectedStream['schema_custom_json'] ?? '{}'), true);
    if (!is_array($customSchema)) $customSchema = [];

    $landingIdToLog = null;
    $offerIdToLog = 0;
    $landingType = null;
    $landingUrl = null;
    $landingAction = null;
    $landingActionType = '';
    $offerUrl = null;
    $finalUrl = null;
    $skipClickLogging = false;
    // Action landing (Keitaro «Показать как HTML/текст»): the stream's content —
    // a banner, a text block — is delivered as the response body for the client
    // (banner.js / KClient JS/PHP) to inject into the site, instead of a redirect.
    $actionBody = null;
    $actionContentType = 'text/html; charset=utf-8';

    $routeSchemaType = $schemaType;
    if ($schemaType === 'cloak') {
        $cloakConfig = [
            'detect_datacenter' => $customSchema['detect_datacenter'] ?? true,
            'detect_vpn' => $customSchema['detect_vpn'] ?? true,
            'detect_bots' => $customSchema['detect_bots'] ?? true,
            'detect_ua' => $customSchema['detect_ua'] ?? true,
            'sensitivity' => $customSchema['sensitivity'] ?? 'medium',
        ];
        $cloakVisitor = [
            'ip' => $ip,
            'user_agent' => $userAgent,
            'asn' => $geoData['asn'] ?? '',
            'isp' => $geoData['isp'] ?? '',
            'is_proxy' => $geoData['is_proxy'] ?? 0,
            'proxy_type' => $geoData['proxy_type'] ?? '',
            'proxy_threat' => $geoData['proxy_threat'] ?? '',
            'proxy_provider' => $geoData['proxy_provider'] ?? '',
            'proxy_fraud_score' => $geoData['proxy_fraud_score'] ?? null,
            'accept_language' => $acceptLanguageRaw,
            'accept_language_unknown' => orbitraClickApiAcceptLanguageUnknown(),
            'pdo' => $pdo,
        ] + orbitraCloakVisitorHeadersFromParams($incomingParams);

        // Compute cloak routing decision using shared function (W1)
        $jsFailure = (string) ($_GET['_ocjf'] ?? '');
        $cloakDecision = orbitraCloakDecision(
            $customSchema,
            $cloakVisitor,
            $settings,
            $country,
            $deviceType,
            $jsFailure
        );

        $cloakShowSafe = $cloakDecision['show_safe'];
        $cloakVerdict = $cloakDecision['verdict'];
        $cloakReasons = $cloakDecision['reasons'];
        $skipClickLogging = $cloakDecision['skip_click_log'];
        $routeSchemaType = $cloakShowSafe ? 'cloak_safe' : 'landing_offer';

        if ($wantLog) {
            $log[] = $cloakShowSafe
                ? 'Cloak decision: Safe Page' . ($skipClickLogging ? ' (click logging skipped)' : '')
                : 'Cloak decision: Money Page';
        }

        // Keep error_log logging for post-mortems
        if ($cloakVerdict) {
            $cloakVisitorCtx = [
                'ip' => $ip,
                'user_agent' => $userAgent,
                'asn' => $geoData['asn'] ?? '',
                'isp' => $geoData['isp'] ?? '',
            ];
            logCloakEvent(
                strtoupper($cloakVerdict),
                $campaignId,
                $streamId,
                $cloakVisitorCtx,
                $cloakReasons,
                $cloakDecision['sensitivity']
            );
        }
    }

    if ($routeSchemaType === 'cloak_safe') {
        $safeLandingId = (int) ($customSchema['safe_landing_id'] ?? 0);
        $safeOfferId = (int) ($customSchema['safe_offer_id'] ?? 0);
        $safeMode = (string) ($customSchema['safe_mode'] ?? '');
        if (!in_array($safeMode, ['landing', 'offer', 'url', 'html'], true)) {
            $safeMode = $safeLandingId > 0
                ? 'landing'
                : ($safeOfferId > 0
                    ? 'offer'
                    : (!empty($customSchema['safe_url']) ? 'url' : 'html'));
        }

        if ($safeMode === 'landing' && $safeLandingId > 0) {
            $stmtL = $pdo->prepare("SELECT type, url, action_payload, action_type, slug FROM landings WHERE id = ?");
            $stmtL->execute([$safeLandingId]);
            $land = $stmtL->fetch(PDO::FETCH_ASSOC);
            $stmtL->closeCursor();
            if ($land) {
                $landingIdToLog = $safeLandingId;
                $landingType = $land['type'] ?? null;
                $landingUrl = $land['url'] ?? null;
                $landingAction = $land['action_payload'] ?? null;
                $landingActionType = (string) ($land['action_type'] ?? '');
                if (in_array($landingType, ['redirect', 'preload'], true) && $landingUrl) {
                    $finalUrl = $landingUrl;
                } elseif ($landingType === 'local' && !empty($land['slug'])) {
                    $finalUrl = '/lander/' . rawurlencode((string) $land['slug']) . '/';
                } elseif ($landingType === 'action'
                    && in_array($landingActionType, ['show_html', 'show_text'], true)) {
                    $actionBody = (string) $landingAction;
                    $actionContentType = $landingActionType === 'show_text'
                        ? 'text/plain; charset=utf-8'
                        : 'text/html; charset=utf-8';
                }
            } else {
                $actionBody = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Welcome</title></head><body><h1>Page</h1><p>Content is loading.</p></body></html>';
            }
        } elseif ($safeMode === 'offer' && $safeOfferId > 0) {
            // A local offer as the white page. The Click API cannot serve the
            // archive itself — the tracker's public /offers/<id>/ route does.
            // Relative on purpose: this endpoint is served by index.php on the
            // same host, exactly like the /lander/ redirect above.
            $stmtSafeOffer = $pdo->prepare("SELECT is_local FROM offers WHERE id = ? LIMIT 1");
            $stmtSafeOffer->execute([$safeOfferId]);
            $safeOfferRow = $stmtSafeOffer->fetch();
            $stmtSafeOffer->closeCursor();
            if ($safeOfferRow && (int) ($safeOfferRow['is_local'] ?? 0) === 1) {
                $finalUrl = '/offers/' . $safeOfferId . '/';
            } else {
                $actionBody = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Welcome</title></head><body><h1>Page</h1><p>Content is loading.</p></body></html>';
            }
        } elseif ($safeMode === 'url' && !empty($customSchema['safe_url'])) {
            $finalUrl = (string) $customSchema['safe_url'];
        } else {
            $actionBody = !empty($customSchema['safe_html'])
                ? (string) $customSchema['safe_html']
                : '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Welcome</title></head><body><h1>Page</h1><p>Content is loading.</p></body></html>';
        }
    } elseif ($routeSchemaType === 'landing_offer') {
        $pickedLanding = orbitraClickApiSelectWeightedItem($customSchema['landings'] ?? []);
        $pickedOffer = orbitraClickApiSelectWeightedItem(orbitraApplyOfferCaps($pdo, $customSchema['offers'] ?? []));
        if ($pickedLanding) $landingIdToLog = (int) ($pickedLanding['id'] ?? 0) ?: null;
        if ($pickedOffer) $offerIdToLog = (int) ($pickedOffer['id'] ?? 0);

        if ($landingIdToLog) {
            $stmtL = $pdo->prepare("SELECT type, url, action_payload, action_type FROM landings WHERE id = ?");
            $stmtL->execute([$landingIdToLog]);
            $land = $stmtL->fetch(PDO::FETCH_ASSOC);
            $stmtL->closeCursor();
            if ($land) {
                $landingType = $land['type'] ?? null;
                $landingUrl = $land['url'] ?? null;
                $landingAction = $land['action_payload'] ?? null;
                $landingActionType = (string) ($land['action_type'] ?? '');
            }
        }
        if ($offerIdToLog) {
            $off = orbitraGetOfferDestination($pdo, (int) $offerIdToLog);
            if ($off) {
                $offerUrl = $off['url'] ?? null;
                // A direct local offer carries no URL — the tracker's public
                // /offers/<id>/ route serves its uploaded page instead.
                if ((string) $offerUrl === '' && (int) ($off['is_local'] ?? 0) === 1) {
                    $offerUrl = '/offers/' . $offerIdToLog . '/';
                }
            }
        }

        if ($forceRedirectOffer && $offerUrl) {
            $finalUrl = $offerUrl;
        } else if ($landingType === 'action') {
            // Show the stream's content on the page the client is already on. The
            // click stays put; {offer} inside the payload is resolved below to a
            // signed transition link, so the banner click continues THIS click.
            if ($landingActionType === 'show_html' || $landingActionType === 'show_text') {
                $actionBody = (string) $landingAction;
                $actionContentType = $landingActionType === 'show_text'
                    ? 'text/plain; charset=utf-8'
                    : 'text/html; charset=utf-8';
            }
            // do_nothing / not_found / to_campaign: nothing to render — matches
            // Keitaro, where a "Do nothing" stream leaves the site untouched.
        } else if ($landingType === 'redirect' && $landingUrl) {
            $finalUrl = $landingUrl;
        } else if ($offerUrl) {
            $finalUrl = $offerUrl;
        }
    } else if ($routeSchemaType === 'action') {
        // Click API cannot "render" local/preload/action streams reliably.
        $finalUrl = null;
    } else {
        // redirect schema
        $pickedOffer = orbitraClickApiSelectWeightedItem(orbitraApplyOfferCaps($pdo, $customSchema['offers'] ?? []));
        if ($pickedOffer) {
            $offerIdToLog = (int) ($pickedOffer['id'] ?? 0);
        } else {
            $offerIdToLog = orbitraOfferCapSingle($pdo, (int) ($selectedStream['offer_id'] ?? 0));
        }

        if ($offerIdToLog) {
            $off = orbitraGetOfferDestination($pdo, (int) $offerIdToLog);
            if ($off) {
                $offerUrl = $off['url'] ?? null;
                // Same direct-local-offer fallback as the landing_offer schema.
                if ((string) $offerUrl === '' && (int) ($off['is_local'] ?? 0) === 1) {
                    $offerUrl = '/offers/' . $offerIdToLog . '/';
                }
                $finalUrl = $offerUrl;
            }
        }
    }

    // Debounce: a repeat inside click_debounce_seconds (a double tap, a reload)
    // reuses the stored click, so every id below — redirect macros, the signed
    // offer link, info.sub_id — points at a row that exists. Same rule as
    // index.php and click.php; window 0 switches it off.
    $isDebounced = false;
    if (!$isTestClick && orbitraClickApiVisitorIdentified($ip, $userAgent)) {
        $debounceId = orbitraFindClickApiDuplicate($pdo, $campaignId, $ip, $userAgent, $clickParams, orbitraClickDebounceSeconds($pdo));
        if ($debounceId !== null) {
            $isDebounced = true;
            $clickId = $debounceId;
            if ($wantLog) {
                $log[] = "Duplicate within the debounce window, reusing click {$clickId}";
            }
        }
    }

    // Stream-level "Collect clicks" (see index.php): a no-collect stream is
    // answered without a clicks row — the returned URL carries a sub_id that
    // will not resolve, by design.
    $streamCollectsClicks = !$selectedStream || (int) ($selectedStream['collect_clicks'] ?? 1) === 1;

    // Log click (if stats are enabled; a prefetch hit is answered but skipped,
    // and a test click never logs).
    $statsEnabled = ($settings['stats_enabled'] ?? '1') !== '0';
    if ($statsEnabled && !$isDebounced && !$prefetchSkipClick && !$skipClickLogging && $streamCollectsClicks && !$isTestClick) {
        try {
            // Build click row using shared module
            $clickCtx = [
                'click_id' => $clickId,
                'campaign_id' => $campaignId,
                'offer_id' => $offerIdToLog,
                'stream_id' => $streamId,
                'source_id' => $campaign['source_id'] ?? null,
                'landing_id' => $landingIdToLog,
                'ip' => $ip,
                'user_agent' => $userAgent,
                'referer' => $referer,
                'country' => $country,
                'country_code' => $country,
                'region' => $geoData['region'] ?? '',
                'city' => $geoData['city'] ?? '',
                'latitude' => $geoData['latitude'] ?? null,
                'longitude' => $geoData['longitude'] ?? null,
                'zipcode' => $geoData['zipcode'] ?? '',
                'timezone' => $geoData['timezone'] ?? '',
                'device_type' => $deviceType,
                'os' => orbitraUaOsFamily((string) $userAgent),
                'browser' => orbitraUaBrowserFamily((string) $userAgent),
                'language' => $language,
                'accept_language_raw' => $acceptLanguageRaw,
                'parameters_json' => $parametersJson,
                // Connection data for every click, as in the router (index.php).
                'isp' => !in_array(trim((string) ($geoData['isp'] ?? '')), ['', '-'], true) ? (string) $geoData['isp'] : null,
                'asn' => !in_array(trim((string) ($geoData['asn'] ?? '')), ['', '-'], true) ? (string) $geoData['asn'] : null,
                'proxy_type' => !in_array(trim((string) ($geoData['proxy_type'] ?? '')), ['', '-'], true) ? (string) $geoData['proxy_type'] : null,
                'carrier' => (string) ($geoData['carrier'] ?? ''),
                'connection_type' => (string) ($geoData['connection_type'] ?? ''),
            ];
            if (!empty($clickCtxExternalPwaId)) {
                $clickCtx['external_pwa_id'] = (int) $clickCtxExternalPwaId;
            }

            // Add cloak observability fields for cloak streams (W1)
            if (isset($cloakDecision) && $schemaType === 'cloak') {
                $cloakClickCtx = orbitraCloakClickContext($cloakDecision, $geoData ?? []);
                $clickCtx = array_merge($clickCtx, $cloakClickCtx);
            }

            // Honesty flags for the report metrics — computed BEFORE the insert
            // and written by the same INSERT, one commit (load ТЗ part 2).
            require_once __DIR__ . '/ClickFlags.php';
            $clickRow = orbitraBuildClickRow(orbitraMergeClickFlags(
                $clickCtx + ['campaign' => $campaign], // its price is the click's spend
                orbitraComputeClickFlags($pdo, $ip, $userAgent, $campaign, $streamId, $geoData)
            ));

            // Persist click using shared module
            orbitraPersistClick($pdo, $clickRow);

            // The browser-check verdict row still needs the click to exist.
            orbitraBcPersistPending($pdo, $clickId);

            // Time-since-LP-click starts here for external landings too: the
            // click carries the landing the visitor is being sent to, and the
            // signed offer_link closes the pair on the /?_lp=1 transition.
            if ($landingIdToLog) {
                try {
                    $pdo->prepare("UPDATE clicks SET landing_at = datetime('now') WHERE id = ? AND landing_at IS NULL")->execute([$clickId]);
                } catch (Throwable $e) {
                    // Timing is a nice-to-have.
                }
            }
        } catch (Throwable $e) {
            if ($wantLog) {
                $log[] = "DB insert failed: " . $e->getMessage();
            }
        }
    } elseif ($statsEnabled && !$isDebounced && !$prefetchSkipClick && !$isTestClick && ($skipClickLogging || !$streamCollectsClicks)) {
        // Click was suppressed - record it for visibility (W3.3)
        $verdict = 'unknown';
        $reasons = '';

        if (isset($cloakDecision) && $schemaType === 'cloak') {
            $verdict = $cloakDecision['verdict'] ?? 'unknown';
            $reasons = !empty($cloakDecision['reasons']) ? implode(',', $cloakDecision['reasons']) : '';
        }

        orbitraRecordSuppressedHit(
            $pdo,
            (int) $campaignId,
            $streamId,
            $verdict,
            $reasons
        );
    }

    $headers = [];
    // A signed landing→offer transition for the click just logged: the {offer}
    // macro inside an action landing's body and the clients' getOffer() both use
    // it, so the follow-up click continues THIS click instead of creating a new one.
    $offerTransitionLink = null;
    if ($offerUrl && $offerIdToLog) {
        $lpScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $lpHost = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($lpHost !== '') {
            $lpSecret = $settings['postback_key'] ?? '';
            if ($lpSecret === '') {
                $lpSecret = 'orbitra_secret';
            }
            $offerTransitionLink = $lpScheme . '://' . $lpHost . '/?_lp=1'
                . '&_token=' . urlencode(issueLpToken($clickId, $lpSecret))
                . '&offer_id=' . (int) $offerIdToLog;
            // The test signature rides the transition too: the /?_lp=1 test
            // branch then redirects without trying to resolve the (nonexistent)
            // test click row.
            if ($isTestClick && !empty($_GET['_t'])) {
                $offerTransitionLink .= '&_t=' . urlencode((string) $_GET['_t']);
                if ($testGeoOverride !== '') {
                    $offerTransitionLink .= '&_geo=' . urlencode($testGeoOverride);
                }
            }
        }
    }

    if ($finalUrl) {
        // Macro replacement — the same set index.php substitutes on the redirect
        // path. {clickid} alone is not enough: the stream editor documents
        // {subid}, {ip} and {country} as working in a direct destination URL,
        // and an offer URL written with {subid} (the Keitaro spelling, and the
        // one most networks ask for) reached the network empty when the visitor
        // arrived through KClient instead of the campaign link — so the
        // conversion postback had no click to attach itself to.
        $clickMacros = ['{clickid}', '{subid}', '{ip}', '{country}'];
        $clickValues = [$clickId, $clickId, urlencode((string) $ip), urlencode((string) $country)];

        // {tracker_campaign_name}, {referrer}, {exit_url}, {entry_url}. The
        // request's own Referer belongs to the integration, not the visitor —
        // the visitor's pages arrive as se_referrer / page_url / entry_url.
        $trackerMacroContext = [
            'campaign_id' => (int) ($campaign['id'] ?? 0),
            'campaign_name' => (string) ($campaign['name'] ?? ''),
            'user_agent' => (string) $userAgent,
            'device_type' => (string) $deviceType,
        ];

        $offerUrlMacros = orbitraResolveOfferUrlMacros(
            $offerUrl ?? '', $clickId, $offerIdToLog, $clickParams,
            ['ip' => $ip, 'country' => $country] + $trackerMacroContext
        );

        $resolved = orbitraApplyTrackerContextMacros((string) $finalUrl, $trackerMacroContext, $clickParams);
        $resolved = str_replace($clickMacros, $clickValues, $resolved);
        foreach ($clickParams as $key => $val) {
            $resolved = str_replace('{' . $key . '}', urlencode((string) $val), $resolved);
        }
        if ($offerIdToLog) {
            $resolved = str_replace('{offer_id}', (string) $offerIdToLog, $resolved);
            // {offer} inside a landing's URL: the absolute signed transition
            // (same link as offer_link) — a relative one would resolve against
            // the landing's own domain, and the direct offer URL would skip
            // the tracker entirely.
            if ($offerTransitionLink !== null) {
                $resolved = str_replace('{offer}', urlencode($offerTransitionLink), $resolved);
            } else {
                $resolved = str_replace('{offer}', urlencode($offerUrlMacros), $resolved);
            }
        }

        // Drop macros the click carried no value for — same cleanup as the
        // index.php redirect path (a literal "{utm_term}" must not reach the
        // affiliate network).
        $resolved = preg_replace('#\{[a-zA-Z0-9_]+\}#', '', $resolved);

        if (!preg_match('#^(https?:)?//#i', $resolved) && !preg_match('#^/#', $resolved) && !preg_match('#^(mailto|tel):#i', $resolved)) {
            $resolved = 'http://' . ltrim($resolved, '/');
        }

        $headers[] = "Location: {$resolved}";
        if ($wantLog) {
            $log[] = "Send headers: Location: {$resolved}";
        }
    } else if ($actionBody !== null) {
        // The action landing's content carries the banner. {offer} was already
        // resolved into the signed transition link above.
        $actionBody = str_replace(
            ['{clickid}', '{subid}', '{ip}', '{country}'],
            [$clickId, $clickId, urlencode((string) $ip), urlencode((string) $country)],
            $actionBody
        );
        foreach ($clickParams as $key => $val) {
            $actionBody = str_replace('{' . $key . '}', urlencode((string) $val), $actionBody);
        }
        if ($offerTransitionLink !== null) {
            $actionBody = str_replace('{offer}', $offerTransitionLink, $actionBody);
            $actionBody = str_replace('{offer_id}', (string) $offerIdToLog, $actionBody);
        }
        if ($wantLog) {
            $log[] = "Action landing body: " . strlen($actionBody) . " bytes";
        }
    } else if ($wantLog) {
        $log[] = "No Location header (action/local landing or URL not found)";
    }

    $resp = [
        'body' => $actionBody,
        'contentType' => $actionContentType,
        'headers' => $headers,
        'status' => '200',
        'cookies_ttl' => (int) ($campaign['uniqueness_hours'] ?? 24),
        'uniqueness_cookie' => null,
    ];

    if ($wantInfo) {
        $resp['info'] = [
            'campaign_id' => $campaignId,
            'stream_id' => $streamId ?: null,
            'sub_id' => $clickId,
            'type' => $headers ? 'location' : ($actionBody !== null ? ($actionContentType === 'text/plain; charset=utf-8' ? 'text' : 'html') : 'none'),
            // Mirror Keitaro-ish semantics: `url` is the (unresolved) destination template.
            'url' => $finalUrl,
            // The signed, ready-to-use offer link (what {offer} in a body resolves
            // to); getOffer()-style clients should prefer it over `url`.
            'offer_link' => $offerTransitionLink,
            'landing_id' => $landingIdToLog,
            'offer_id' => $offerIdToLog ?: null,
            'matching' => orbitraMetaMatchingConfig($pdo, $clickId),
        ];
        if ($prefetchSkipClick) {
            $resp['info']['prefetch'] = true;
        }
        // Conversion popup config for tracking.js / kclient on external sites:
        // no extra request, rides the same response. null when the plugin is
        // off for this click (bot / safe page / campaign override) — absent
        // key means the client does nothing at all.
        $popupPayload = orbitraPopupPayloadForClick($pdo, (string) $clickId);
        if ($popupPayload !== null) {
            $lpSchemePx = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $lpHostPx = (string) ($_SERVER['HTTP_HOST'] ?? '');
            // Same signed transition {offer} resolves to; when the stream
            // defers the offer choice to the hop, the bare token link lets
            // /?_lp=1 pick it — identical to a landing's {offer} macro.
            $popupPayload['offer'] = $offerTransitionLink !== null
                ? $offerTransitionLink
                : ($lpHostPx !== '' ? $lpSchemePx . '://' . $lpHostPx . '/?_lp=1&_token=' . urlencode(issueLpToken($clickId, $settings['postback_key'] ?? 'orbitra_secret')) : null);
            $popupPayload['endpoint'] = $lpSchemePx . '://' . $lpHostPx . '/pixel.gif';
            $popupPayload['script'] = $lpSchemePx . '://' . $lpHostPx . '/popup.js';
            $ppImage = (string) ($popupPayload['image'] ?? '');
            if ($ppImage !== '' && $ppImage[0] === '/' && substr($ppImage, 0, 2) !== '//') {
                $popupPayload['image'] = $lpSchemePx . '://' . $lpHostPx . $ppImage;
            }
            if ($popupPayload['offer'] !== null) {
                $resp['info']['popup'] = $popupPayload;
            }
        }
        // Session recording (landing editor → Session recordings): armed only
        // when the click's landing records and the click was sampled.
        // Browser pixels for the external landing (core/BrowserPixels.php):
        // the campaign's, plus one named in the link (raw query — the Click
        // API keeps only declared parameters on the click).
        require_once __DIR__ . '/BrowserPixels.php';
        $pixelInfo = orbitraBrowserPixelInfo($pdo, (int) $campaignId, array_merge($clickParams, array_filter($incomingParams, 'is_scalar')), (string) $clickId);
        if ($pixelInfo !== null) {
            $resp['info']['pixels'] = $pixelInfo;
        }
        // Browser check collector for external pages (core/BrowserCheck.php).
        $bcPayload = orbitraBcArm($pdo, (string) $clickId);
        if ($bcPayload !== null) {
            $bcScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $bcHost = (string) ($_SERVER['HTTP_HOST'] ?? '');
            if ($bcHost !== '') {
                $bcPayload['endpoint'] = $bcScheme . '://' . $bcHost . '/pixel.gif';
                $bcPayload['script'] = $bcScheme . '://' . $bcHost . '/bc.js';
                $resp['info']['bc'] = $bcPayload;
            }
        }
        $replayPayload = orbitraReplayArm($pdo, (string) $clickId);
        if ($replayPayload !== null) {
            $rrScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $rrHost = (string) ($_SERVER['HTTP_HOST'] ?? '');
            if ($rrHost !== '') {
                $replayPayload['endpoint'] = $rrScheme . '://' . $rrHost . '/pixel.gif';
                $replayPayload['script'] = $rrScheme . '://' . $rrHost . '/replay.js';
                $resp['info']['replay'] = $replayPayload;
            }
        }
    }

    if ($wantLog) {
        $resp['log'] = $log;
    }

    echo json_encode($resp, JSON_UNESCAPED_UNICODE);
}
