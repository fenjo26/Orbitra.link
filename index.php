<?php
// index.php - Обработчик кликов
require_once 'config.php';
// ТЗ 1.9.8: the click-id generator (UUIDv7) lives here; needed before the
// PWA organic click id at line ~990, so file scope, not inside a function
// (the FETCH_KEY_PAIR lesson).
require_once __DIR__ . '/core/click_logger.php';
// ORB-016: the alias-free X-Accel location resolves through this symlink;
// serveLandingAsset() ensures it before handing a file off to nginx.
require_once __DIR__ . '/core/accel_symlink.php';
require_once __DIR__ . '/core/server_timing.php';
orbitraServerTimingStart();
require_once __DIR__ . '/core/double_meta.php';
require_once __DIR__ . '/core/unseen_rotation.php';
require_once __DIR__ . '/core/offer_cap.php';
require_once __DIR__ . '/core/BrowserPixels.php';
// Everything below can print an uploaded page on the panel's own origin.
// admin.php, reached through the secret path, takes the header off again.
require_once __DIR__ . '/core/panel_isolation.php';
orbitraSendContentIsolation($pdo);

// Second hop of a "Double meta refresh" redirect (core/double_meta.php). Runs
// before every path, domain-root and campaign handler: the hop is a signed
// one-shot page on whatever tracking domain served the first hop, and a site
// or PWA owning that domain's root must not swallow it.
if (isset($_GET['_dm']) && in_array(parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), ['/', '/index.php'], true)) {
    orbitraDoubleMetaHop($pdo ?? null, (string) $_GET['_dm']);
    exit;
}

// /favicon.ico. Claude's connector list (and browsers) take a site's icon from
// here, and Orbitra used to answer 404, so a connector on the tracker showed a
// placeholder. The Orbitra icon is served only where the panel itself may be
// served (the bare IP, or a parked domain with admin_access allowed): on a
// tracking-only domain a tracker's icon is a fingerprint that link checkers
// and ad moderation look for, so those keep answering 404. The file lives in
// core/, which nginx never serves directly.
//
// A domain whose root is a site or a PWA answers with ITS OWN icon first: the
// site's favicon.ico from the archive, or the app icon of the PWA bound to
// the root. The brand icon used to win on every admin-accessible host, so a
// PWA on its own domain showed the tracker's logo in the tab and the bookmarks
// — the store page declared an Apple touch icon only, which left the browser
// to ask for /favicon.ico. The functions below are declared further down this
// file; at file scope they are callable here.
if (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) === '/favicon.ico') {
    require_once __DIR__ . '/core/admin_access.php';
    $orbitraFavicon = __DIR__ . '/core/branding/favicon.png';

    $orbitraFavHost = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
    $orbitraFavRow = [];
    if ($orbitraFavHost !== '') {
        try {
            $orbitraFavStmt = $pdo->prepare("SELECT root_landing_id, pwa_landing_id, pwa_root FROM domains WHERE LOWER(name) = ? LIMIT 1");
            $orbitraFavStmt->execute([$orbitraFavHost]);
            $orbitraFavRow = $orbitraFavStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $orbitraFavStmt->closeCursor();
        } catch (\Throwable $e) {
            // A database that has not run migrations 90 and 91 yet has neither column:
            // every PWA binding opens from the root there.
            try {
                $orbitraFavStmt = $pdo->prepare("SELECT pwa_landing_id FROM domains WHERE LOWER(name) = ? LIMIT 1");
                $orbitraFavStmt->execute([$orbitraFavHost]);
                $orbitraFavRow = $orbitraFavStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                $orbitraFavStmt->closeCursor();
            } catch (\Throwable $e2) {
                $orbitraFavRow = [];
            }
        }
    }

    // A static site on the root: its own favicon.ico, when the archive ships one.
    if (!empty($orbitraFavRow['root_landing_id'])) {
        $orbitraFavSiteDir = orbitraResolveRootLandingDir($pdo, (int) $orbitraFavRow['root_landing_id']);
        if ($orbitraFavSiteDir !== null && is_file($orbitraFavSiteDir . '/favicon.ico')) {
            serveLandingAsset((int) $orbitraFavRow['root_landing_id'], '/favicon.ico', $orbitraFavSiteDir);
        }
    }

    // A PWA on the root: its app icon, whatever name the browser asks it under.
    // (A PWA shown by its own /lander/<slug>/ path takes no root, so it is not
    // the domain's icon either.) The icon goes through serveLandingAsset() for
    // the same reason every other asset does — extension whitelist and path
    // containment — and only from the two content trees (/uploads, /assets)
    // or the landing's own folder, so a crafted icon_url can never make this
    // read a tracker file.
    if (!empty($orbitraFavRow['pwa_landing_id']) && (int) ($orbitraFavRow['pwa_root'] ?? 1) === 1) {
        $orbitraFavPwaId = (int) $orbitraFavRow['pwa_landing_id'];
        try {
            $orbitraFavIconStmt = $pdo->prepare("SELECT config_json FROM landings WHERE id = ? AND is_archived = 0 AND type = 'local' LIMIT 1");
            $orbitraFavIconStmt->execute([$orbitraFavPwaId]);
            $orbitraFavCfg = json_decode((string) $orbitraFavIconStmt->fetchColumn(), true);
            $orbitraFavIconStmt->closeCursor();
        } catch (\Throwable $e) {
            $orbitraFavCfg = null;
        }
        $orbitraFavIcon = (is_array($orbitraFavCfg) && !empty($orbitraFavCfg['pwa']))
            ? (is_string($orbitraFavCfg['icon_url'] ?? null) && trim($orbitraFavCfg['icon_url']) !== ''
                ? trim($orbitraFavCfg['icon_url'])
                : (is_string($orbitraFavCfg['icon'] ?? null) ? trim($orbitraFavCfg['icon']) : ''))
            : '';
        $orbitraFavServe = null; // [content root, path inside it]
        if ($orbitraFavIcon !== '' && $orbitraFavIcon[0] === '/') {
            $orbitraFavIconPath = (string) parse_url($orbitraFavIcon, PHP_URL_PATH);
            if (strpos($orbitraFavIconPath, '/uploads/') === 0) {
                $orbitraFavServe = [__DIR__ . '/uploads', substr($orbitraFavIconPath, strlen('/uploads'))];
            } elseif (strpos($orbitraFavIconPath, '/assets/') === 0) {
                $orbitraFavServe = [__DIR__ . '/assets', substr($orbitraFavIconPath, strlen('/assets'))];
            }
        } elseif ($orbitraFavIcon !== '' && strpos($orbitraFavIcon, '/') === false && strpos($orbitraFavIcon, '..') === false) {
            // An older landing keeps its icon as a bare file name in its own folder.
            $orbitraFavServe = [orbitraLandingDir($pdo, $orbitraFavPwaId), '/' . $orbitraFavIcon];
        }
        if ($orbitraFavServe !== null) {
            serveLandingAsset($orbitraFavPwaId, $orbitraFavServe[1], $orbitraFavServe[0]);
        }
    }

    if (is_file($orbitraFavicon) && orbitraHostAdminAllowed($pdo, $_SERVER['HTTP_HOST'] ?? '')) {
        header('Content-Type: image/png');
        header('Content-Length: ' . filesize($orbitraFavicon));
        header('Cache-Control: public, max-age=86400');
        readfile($orbitraFavicon);
        exit;
    }
    http_response_code(404);
    exit;
}

// /.well-known/traffic-advice — the official file Chrome fetches before
// routing a navigation through its prefetch proxy (Settings → Bots →
// "Search engines (SEO)"). With prefetch_proxy_traffic=1 the tracker answers
// [{"user_agent":"prefetch-proxy","disallow":true}]: Chrome then loads the
// page from the visitor's own IP, so geo/click attribution stays intact (a
// prefetched KClient landing otherwise loads through the proxy and its click
// never reaches the tracker). Off (or any other value) → 404, the file is
// simply not published. nginx routes the path here (core/nginx_config.php)
// because the generic dotfile deny would swallow it.
if (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) === '/.well-known/traffic-advice') {
    require_once __DIR__ . '/core/prefetch.php';
    $trafficAdviceValue = '';
    try {
        $trafficAdviceStmt = $pdo->prepare("SELECT value FROM settings WHERE key = 'prefetch_proxy_traffic' LIMIT 1");
        $trafficAdviceStmt->execute();
        $trafficAdviceValue = (string) $trafficAdviceStmt->fetchColumn();
    } catch (Throwable $trafficAdviceError) {
        // Unreadable settings: publish nothing, same as "off".
    }
    orbitraServeTrafficAdvice($trafficAdviceValue);
    exit;
}

// Landing assets debug mode. Set to true via environment variable or setting
// to diagnose issues with CSS/JS loading on landing pages.
// Enable with: putenv('ORBITRA_LANDING_DEBUG=1') or in settings table
$orbitraLandingDebug = (filter_var(getenv('ORBITRA_LANDING_DEBUG') ?: 'false', FILTER_VALIDATE_BOOLEAN) ||
                        (!empty($_GET['orbitra_debug_assets']) && $_GET['orbitra_debug_assets'] === '1'));

// Keep tracker diagnostics in one predictable application-owned file. Without
// this, error_log() may land in an FPM/Apache journal whose path varies by host.
$orbitraLogDir = __DIR__ . '/var/logs';
if (!is_dir($orbitraLogDir)) {
    @mkdir($orbitraLogDir, 0775, true);
}
if (is_dir($orbitraLogDir) && is_writable($orbitraLogDir)) {
    ini_set('log_errors', '1');
    ini_set('error_log', $orbitraLogDir . '/php_errors.log');
}

if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}
require_once __DIR__ . '/core/geo_databases.php';
require_once __DIR__ . '/core/Device.php';
require_once __DIR__ . '/core/UserAgent.php';
require_once __DIR__ . '/core/OfferUrl.php';
// The stream matcher (streamMatchesFilters) — same code the simulator runs.
require_once __DIR__ . '/core/stream_match.php';
// Gate mode of a cloak stream (orbitraCloakGatePassesThrough) and the cloak JS
// challenge tokens live in core/cloak_gate.php, shared with click.php and the simulator.
require_once __DIR__ . '/core/cloak_gate.php';
// Stream / landing actions (performTrackerAction) — shared with click.php.
require_once __DIR__ . '/core/stream_action.php';
// Cloaking detector (datacenter/VPN ASN + UA heuristics + bot blocklists). Lazy: only
// consulted when a stream with schema_type='cloak' is selected.
require_once __DIR__ . '/core/CloakDetector.php';
// Shared prefetch / preload detection (ignore_prefetch setting), used here and by
// click.php / core/click_api.php so all three entry points behave identically.
require_once __DIR__ . '/core/prefetch.php';
// CRM lead vault. Loaded unconditionally: the LeadForge order.php bridge below
// executes inside this process and calls orbitraCrmRecordLead() directly, and
// the public /crm-ingest route answers stand-alone landings deployed elsewhere.
require_once __DIR__ . '/core/CrmVault.php';
// Conversion popups (Settings → Plugins): whether THIS click gets one, and its
// client config. Shared with core/click_api.php (info.popup) — require at file
// scope, never inside a function, or a lazy include would vanish from callers.
require_once __DIR__ . '/core/PopupConfig.php';
require_once __DIR__ . '/core/SessionReplay.php';
require_once __DIR__ . '/core/BrowserCheck.php';
// IP access control with secure Cloudflare-aware client IP resolution.
require_once __DIR__ . '/core/ip_access.php';
require_once __DIR__ . '/session_bootstrap.php';

/**
 * Sentinel strings that geo databases return in place of a value they do not carry.
 *
 * IP2Location LITE answers every field its .BIN does not include with the literal
 * sentence "This parameter is unavailable in selected .BIN data file". Passed
 * through, it becomes the ISP of every single visitor, which silently disables
 * every ISP/ASN blocklist — nothing ever matches a filter rule again.
 */
function orbitraIsGeoSentinel(string $value): bool
{
    $lower = strtolower($value);

    if ($lower === '' || $lower === '-' || $lower === 'unknown' || $lower === 'n/a' || $lower === '?') {
        return true;
    }

    return str_contains($lower, 'unavailable in selected')
        || str_contains($lower, 'not supported')
        || str_contains($lower, 'invalid ip address')
        || str_contains($lower, 'demo version')
        || str_contains($lower, 'this parameter is unavailable');
}

function normalizeGeoString($value, $default = '')
{
    if (!is_string($value)) {
        return $default;
    }
    $value = trim($value);
    if (orbitraIsGeoSentinel($value)) {
        return $default;
    }
    return $value;
}

function fillGeoData(array &$target, array $source)
{
    $stringKeys = ['country_code', 'region', 'city', 'zipcode', 'timezone', 'isp', 'asn'];
    foreach ($stringKeys as $key) {
        if ((empty($target[$key]) || $target[$key] === 'Unknown') && !empty($source[$key])) {
            // Same door the sentinel came through: a provider's placeholder must not
            // become a real-looking value just because it arrived from a fallback DB.
            $candidate = normalizeGeoString((string) $source[$key], '');
            if ($candidate !== '') {
                $target[$key] = $candidate;
            }
        }
    }

    if ($target['latitude'] === null && array_key_exists('latitude', $source)) {
        $target['latitude'] = orbitraGeoCoordinate($source['latitude'], -90, 90);
    }
    if ($target['longitude'] === null && array_key_exists('longitude', $source)) {
        $target['longitude'] = orbitraGeoCoordinate($source['longitude'], -180, 180);
    }
}

// Получение расширенных GEO данных из локальных БД
function getGeoData($ip)
{
    $geo = [
        'country_code' => 'Unknown',
        'region' => '',
        'city' => '',
        'latitude' => null,
        'longitude' => null,
        'zipcode' => '',
        'timezone' => '',
        'isp' => '',
        'asn' => '',
        'is_proxy' => 0,
        'proxy_type' => '',
        'proxy_threat' => '',
        'proxy_provider' => '',
        'proxy_fraud_score' => null,
        // Mobile operator and connection type — filled only when a source
        // that knows them is installed (orbitraLookupNetwork()).
        'carrier' => '',
        'connection_type' => '',
    ];

    if (in_array($ip, ['127.0.0.1', '::1'])) {
        $geo['country_code'] = 'Local';
        return $geo;
    }

    orbitraGeoMigrateMisplacedProxy(__DIR__);

    // 0. A Keitaro geo file the operator uploaded himself goes first: it was
    // installed deliberately, on top of the bundled free databases, which
    // then only fill what it lacks (coordinates, ZIP, time zone, ASN).
    $keitaroGeo = orbitraLookupKeitaroGeo($ip, __DIR__);
    if ($keitaroGeo) {
        fillGeoData($geo, $keitaroGeo);
    }
    $ip2locRecord = null;

    // 1. IP2Location (DB11) - приоритет для расширенных полей
    $ip2locCandidates = [
        __DIR__ . '/geo/IP2LOCATION-LITE-DB11.BIN',
        __DIR__ . '/geo/IP2LOCATION-LITE.BIN', // legacy path
    ];
    $ip2locDb = null;
    foreach ($ip2locCandidates as $candidate) {
        if (file_exists($candidate)) {
            $ip2locDb = $candidate;
            break;
        }
    }

    $ip2locHeader = $ip2locDb ? orbitraGeoBinHeader($ip2locDb) : null;
    if ($ip2locDb && ($ip2locHeader['product_code'] ?? null) !== 2 && class_exists('\IP2Location\Database')) {
        try {
            $db = new \IP2Location\Database($ip2locDb, \IP2Location\Database::FILE_IO);
            $records = $db->lookup($ip, \IP2Location\Database::ALL);
            if ($records && is_array($records)) {
                $ip2locRecord = $records;
                fillGeoData($geo, [
                    'country_code' => normalizeGeoString($records['countryCode'] ?? $records['country_code'] ?? '', ''),
                    'region' => normalizeGeoString($records['regionName'] ?? $records['region_name'] ?? '', ''),
                    'city' => normalizeGeoString($records['cityName'] ?? $records['city_name'] ?? '', ''),
                    'latitude' => $records['latitude'] ?? null,
                    'longitude' => $records['longitude'] ?? null,
                    'zipcode' => normalizeGeoString($records['zipCode'] ?? $records['zipcode'] ?? '', ''),
                    'timezone' => normalizeGeoString($records['timeZone'] ?? $records['timezone'] ?? '', ''),
                    // Present only in commercial IP2Location DBs with ISP field.
                    'isp' => normalizeGeoString($records['isp'] ?? '', ''),
                ]);
            }
        } catch (\Exception $e) {
            // Фолбек при ошибке базы
        }
    }

    // 2. MaxMind
    $maxMindDb = __DIR__ . '/geo/GeoLite2-City.mmdb';
    $readerClass = '\GeoIp2\Database\Reader';
    if (file_exists($maxMindDb) && class_exists($readerClass)) {
        try {
            $reader = new $readerClass($maxMindDb);
            $record = $reader->city($ip);
            fillGeoData($geo, [
                // @phpstan-ignore-next-line
                'country_code' => normalizeGeoString($record->country->isoCode ?? '', ''),
                // @phpstan-ignore-next-line
                'region' => normalizeGeoString($record->mostSpecificSubdivision->name ?? '', ''),
                // @phpstan-ignore-next-line
                'city' => normalizeGeoString($record->city->name ?? '', ''),
                // @phpstan-ignore-next-line
                'latitude' => $record->location->latitude ?? null,
                // @phpstan-ignore-next-line
                'longitude' => $record->location->longitude ?? null,
                // @phpstan-ignore-next-line
                'timezone' => normalizeGeoString($record->location->timeZone ?? '', ''),
            ]);
        } catch (\Exception $e) {
            // Фолбек при ошибке базы (например, IP не найден)
        }
    }

    // 2b. MaxMind GeoLite2-ASN (бесплатная) — определяет сеть/провайдера (ISP).
    // Опциональна: если файла нет, поля isp/asn останутся пустыми и фильтр ISP
    // просто пропускает трафик.
    if ($geo['isp'] === '' || $geo['asn'] === '') {
        $asnDb = __DIR__ . '/geo/GeoLite2-ASN.mmdb';
        if (file_exists($asnDb) && class_exists($readerClass)) {
            try {
                $asnReader = new $readerClass($asnDb);
                // @phpstan-ignore-next-line
                $asnRecord = $asnReader->asn($ip);
                // @phpstan-ignore-next-line
                $org = normalizeGeoString($asnRecord->autonomousSystemOrganization ?? '', '');
                // @phpstan-ignore-next-line
                $asNumber = $asnRecord->autonomousSystemNumber ?? null;
                if ($geo['isp'] === '' && $org !== '') {
                    $geo['isp'] = $org;
                }
                if ($geo['asn'] === '' && $asNumber !== null) {
                    $geo['asn'] = 'AS' . $asNumber;
                }
            } catch (\Exception $e) {
                // IP не найден в ASN-базе — оставляем поля пустыми
            }
        }
    }

    // 2c. Optional IP2Location ASN LITE fallback. MaxMind remains first because
    // existing installations already use it, while this provider can be added
    // with the same IP2Location token or the universal upload control.
    if ($geo['asn'] === '' || $geo['isp'] === '') {
        $asnRecord = orbitraLookupIp2LocationAsn($ip, __DIR__);
        $asnNumber = normalizeGeoString($asnRecord['asn'] ?? '', '');
        $asName = normalizeGeoString($asnRecord['as'] ?? $asnRecord['asName'] ?? '', '');
        if ($geo['asn'] === '' && $asnNumber !== '') {
            $geo['asn'] = stripos($asnNumber, 'AS') === 0 ? $asnNumber : 'AS' . $asnNumber;
        }
        if ($geo['isp'] === '' && $asName !== '') {
            $geo['isp'] = $asName;
        }
    }

    // 2d. IP2Proxy is not a geolocation replacement. Its dedicated parser adds
    // explicit VPN/proxy/datacenter signals for the cloak detector.
    $proxyRecord = orbitraLookupIp2Proxy($ip, __DIR__);
    if (!empty($proxyRecord)) {
        $geo['is_proxy'] = (int) ($proxyRecord['isProxy'] ?? 0);
        $geo['proxy_type'] = normalizeGeoString($proxyRecord['proxyType'] ?? '', '');
        $geo['proxy_threat'] = normalizeGeoString($proxyRecord['threat'] ?? '', '');
        $geo['proxy_provider'] = normalizeGeoString($proxyRecord['provider'] ?? '', '');
        $fraudScore = $proxyRecord['fraudScore'] ?? null;
        $geo['proxy_fraud_score'] = is_numeric($fraudScore) ? (int) $fraudScore : null;

        if ($geo['isp'] === '') {
            $geo['isp'] = normalizeGeoString($proxyRecord['isp'] ?? $proxyRecord['as'] ?? '', '');
        }
        if ($geo['asn'] === '') {
            $proxyAsn = normalizeGeoString($proxyRecord['asn'] ?? '', '');
            if ($proxyAsn !== '') {
                $geo['asn'] = stripos($proxyAsn, 'AS') === 0 ? $proxyAsn : 'AS' . $proxyAsn;
            }
        }
    }

    // 3. Sypex
    $sxGeoDat = __DIR__ . '/var/geoip/SxGeoCity/SxGeoCity.dat';
    $sxGeoParser = __DIR__ . '/core/SxGeo.php';
    $sxGeoClass = '\OrbitraSxGeo';
    if (file_exists($sxGeoDat) && file_exists($sxGeoParser)) {
        require_once $sxGeoParser;
        try {
            if (class_exists($sxGeoClass)) {
                $sxGeo = new $sxGeoClass($sxGeoDat);
                fillGeoData($geo, orbitraSypexFields($sxGeo, $ip, $geo['country_code']));
            }
        } catch (\Exception $e) {
            // Фолбек при ошибке базы
        }
    }

    // 4. Geo enrichment from external APIs is DISABLED in the click path.
    //
    // The condition below used to call ip-api.com synchronously while the visitor
    // waited, which caused stalls when the API throttled (45 req/min free tier)
    // or when DNS resolution exceeded the timeout. Moving enrichment out of the
    // request path is required for stable click handling.
    //
    // Future: a queue + cron worker pattern (like the S2S postback queue) can
    // backfill city/region on stored clicks. The worker would:
    // - Cache results per IP with a TTL
    // - Be opt-in with a configurable endpoint
    // - Include CURLOPT_CONNECTTIMEOUT + circuit breaker
    //
    // For now, serve from local databases only. An incomplete city/region is
    // acceptable; a blocking request to a third party is not.

    // 5. Mobile operator / connection type, when a source for them exists.
    $network = orbitraLookupNetwork($ip, __DIR__, $ip2locRecord);
    $geo['carrier'] = $network['carrier'];
    $geo['connection_type'] = $network['connection_type'];

    if ($geo['country_code'] === '') {
        $geo['country_code'] = 'Unknown';
    }
    return $geo;
}

// Canonical device taxonomy shared with click.php and the Click API.
function getDeviceType($userAgent)
{
    return orbitraDetectDeviceType((string) $userAgent);
}

// Coarse families stored in clicks.os / clicks.browser — see core/UserAgent.php.
function detectOs($userAgent)
{
    return orbitraUaOsFamily((string) $userAgent);
}

function detectBrowser($userAgent)
{
    return orbitraUaBrowserFamily((string) $userAgent);
}

// Replace tracking macros in an offer URL and ensure it has a scheme.
//
// This is the landing→offer hop (/?_lp=1). It must substitute exactly what the
// main click flow substitutes: the stream editor tells the user that {subid},
// {clickid}, {ip}, {country} and the extracted parameters work in a destination
// URL, and this destination is the same one, reached one hop later. {subid} in
// particular used to travel to the affiliate network as the literal string,
// which breaks its sub-id parsing for every landing-page funnel.
//
// $context carries the originating click's own dimensions ('ip', 'country').
function applyOfferMacros($url, $clickId, $offerId, $params, array $context = [])
{
    return orbitraResolveOfferUrlMacros($url, $clickId, $offerId, $params, $context);
}

/**
 * The page a landing → offer hop (/?_lp=1) left from, for {exit_url}.
 * kclient.js / tracking.js append it as _page — a cross-site Referer header
 * carries the origin only. Anything that is not an http(s) URL is ignored.
 */
function orbitraLandingExitUrl(): string
{
    foreach ([$_GET['_page'] ?? null, $_SERVER['HTTP_REFERER'] ?? null] as $candidate) {
        if (!is_string($candidate)) {
            continue;
        }
        $candidate = trim($candidate);
        if ($candidate !== '' && preg_match('#^https?://#i', $candidate)) {
            return substr($candidate, 0, 512);
        }
    }
    return '';
}

// Render the visitor response for a final destination URL according to the offer's
// redirect_type. The default ("redirect") is the classic HTTP 302. The other types
// return an HTML document so the browser performs the navigation client-side — useful
// when an ad network blocks server-side redirects or when the destination needs to
// receive data in the request body. $url is assumed already macro-substituted.
function renderRedirectResponse($type, $url)
{
    $type = strtolower((string) ($type ?? ''));
    if ($type === '' || $type === 'redirect') {
        header('Location: ' . $url, true, 302);
        return;
    }

    $escUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
    $jsUrl  = json_encode($url); // safely quoted for embedding in a JS string literal

    if ($type === 'js') {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html><head><meta charset="utf-8">'
            . '<meta name="robots" content="noindex,nofollow"><title></title>'
            . '<script>window.location.href=' . $jsUrl . ';</script>'
            . '</head><body></body></html>';
        return;
    }

    if ($type === 'meta_refresh') {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html><head><meta charset="utf-8">'
            . '<meta name="robots" content="noindex,nofollow">'
            . '<meta http-equiv="refresh" content="0;url=' . $escUrl . '">'
            . '<title></title></head><body></body></html>';
        return;
    }

    if ($type === 'double_meta') {
        orbitraDoubleMetaSend($GLOBALS['pdo'] ?? null, $url);
        return;
    }

    if ($type === 'iframe' || $type === 'frame') {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html><head><meta charset="utf-8">'
            . '<meta name="robots" content="noindex,nofollow"><title></title>'
            . '<style>html,body{margin:0;padding:0;height:100%;overflow:hidden}'
            . 'iframe{border:0;width:100vw;height:100vh;position:fixed;inset:0}</style>'
            . '</head><body><iframe src="' . $escUrl . '" allowfullscreen></iframe>'
            . '</body></html>';
        return;
    }

    if ($type === 'form_submit') {
        // Move the query string into hidden POST fields so the destination receives
        // the data in the request body rather than the URL.
        $parsed  = parse_url($url);
        $scheme  = $parsed['scheme'] ?? 'https';
        // Keep userinfo/port — dropping the port silently sent the visitor to :443
        // for offers hosted on a non-standard port.
        $authority = '';
        if (isset($parsed['user']) && $parsed['user'] !== '') {
            $authority .= $parsed['user'];
            if (isset($parsed['pass']) && $parsed['pass'] !== '') {
                $authority .= ':' . $parsed['pass'];
            }
            $authority .= '@';
        }
        $authority .= ($parsed['host'] ?? '');
        if (isset($parsed['port']) && $parsed['port']) {
            $authority .= ':' . (int) $parsed['port'];
        }
        $action = $scheme . '://' . $authority . ($parsed['path'] ?? '');
        parse_str($parsed['query'] ?? '', $qsFields);
        // parse_str() turns "a[]=1&a[]=2" into an array; emit one field per value so
        // nothing is lost and (string) never gets handed an array.
        $hidden = '';
        $addField = function ($name, $value) use (&$hidden) {
            $hidden .= '<input type="hidden" name="' . htmlspecialchars((string) $name, ENT_QUOTES) . '"'
                . ' value="' . htmlspecialchars((string) $value, ENT_QUOTES) . '">';
        };
        foreach ($qsFields as $name => $value) {
            if (is_array($value)) {
                foreach ($value as $sub) {
                    if (!is_array($sub)) {
                        $addField($name . '[]', $sub);
                    }
                }
            } else {
                $addField($name, $value);
            }
        }
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html><head><meta charset="utf-8">'
            . '<meta name="robots" content="noindex,nofollow"><title></title></head><body>'
            . '<form id="orbitra-redirect-form" method="POST" action="' . htmlspecialchars($action, ENT_QUOTES) . '">'
            . $hidden . '</form>'
            . '<script>document.getElementById("orbitra-redirect-form").submit();</script>'
            . '</body></html>';
        return;
    }

    if ($type === 'curl_proxy') {
        // Serve a remote page through this server with a <base> tag so its relative
        // assets resolve. Mirrors the landings "preload" behaviour, applied to an offer.
        //
        // One of the places the tracker makes a server-side request to a stored
        // URL, so it goes through the shared guard (core/url_guard.php): http/https
        // only, every redirect hop public, the request pinned to the vetted address.
        // Offer URLs are admin-set, but an admin account should not be a pivot
        // into the LAN.
        require_once __DIR__ . '/core/url_guard.php';
        $page = orbitraUrlGuardFetch($url, [
            CURLOPT_USERAGENT => $_SERVER['HTTP_USER_AGENT'] ?? 'Mozilla/5.0',
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 8,
        ], 'orbitraUrlGuardResolve');

        if ($page['reason'] !== '' || $page['error'] !== '' || $page['body'] === '') {
            // Don't proxy something we couldn't vet or fetch; a blank page is
            // worse than a redirect.
            header('Location: ' . $url, true, 302);
            return;
        }
        $html = $page['body'];

        $baseTag = '<base href="' . $escUrl . '">';
        $htmlWithBase = preg_replace('/<head>/i', "<head>\n" . $baseTag, $html, 1);
        if ($htmlWithBase === $html) {
            $htmlWithBase = $baseTag . "\n" . $html;
        }
        header('Content-Type: text/html; charset=utf-8');
        echo $htmlWithBase;
        return;
    }

    // Unknown type — fall back to the safe default.
    header('Location: ' . $url, true, 302);
}

/**
 * Stream a file directly with Range request support.
 * Used as fallback when X-Accel-Redirect is not available or nginx config is missing.
 *
 * @param string $file Absolute path to the file
 * @param string $mimeType MIME type of the file
 */
function orbitraStreamAssetFile(string $file, string $mimeType): void
{
    $size = filesize($file);
    $mtime = filemtime($file);
    $etag = '"' . dechex($mtime) . '-' . dechex($size) . '"';

    header('Content-Type: ' . $mimeType);
    header('X-Content-Type-Options: nosniff');
    header('Accept-Ranges: bytes');
    header('ETag: ' . $etag);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
    header('Cache-Control: public, max-age=3600');

    $ifNoneMatch = trim($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');
    $ifModifiedSince = strtotime($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '') ?: 0;
    if ($ifNoneMatch === $etag || ($ifNoneMatch === '' && $ifModifiedSince >= $mtime)) {
        http_response_code(304);
        exit;
    }

    // Range request support
    $range = $_SERVER['HTTP_RANGE'] ?? '';
    if ($range !== '') {
        $parts = explode('-', substr($range, 6)); // "bytes="
        $start = (int)($parts[0] ?? 0);
        $end = (int)($parts[1] ?? ($size - 1));
        if ($end >= $size) {
            $end = $size - 1;
        }
        $length = $end - $start + 1;

        header('HTTP/1.1 206 Partial Content');
        header('Content-Length: ' . $length);
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);

        $fp = fopen($file, 'rb');
        fseek($fp, $start);
        echo fread($fp, $length);
        fclose($fp);
        exit;
    }

    header('Content-Length: ' . $size);
    readfile($file);
    exit;
}

/**
 * Stream a landing's sw.js with the {vapid_public} token substituted.
 *
 * The worker is the one landing asset whose bytes are per-request: the token
 * feeds pushsubscriptionchange (the browser rotating the subscription on its
 * own), so a VAPID key rotation has to reach already-installed PWAs without
 * regenerating statics — the same serve-time macro the page HTML gets. The
 * ETag therefore covers the SUBSTITUTED body: a raw mtime-size ETag would let
 * the generic 304 below pin an installed app to the previous key forever.
 */
function orbitraStreamSwFile(string $file, string $mimeType): void
{
    $body = (string) file_get_contents($file);
    try {
        $vapidRow = ($GLOBALS['pdo'] ?? null)?->query("SELECT value FROM settings WHERE key = 'vapid_public_key' LIMIT 1")->fetchColumn();
        if (is_string($vapidRow) && $vapidRow !== '') {
            $body = str_replace('{vapid_public}', $vapidRow, $body);
        }
    } catch (\Throwable $e) {
        // A missing settings row leaves the token literal; the worker treats
        // an unusable key as "cannot re-subscribe" and skips the handler body.
    }

    $mtime = filemtime($file);
    $etag = '"sw' . dechex((int) $mtime) . '-' . substr(md5($body), 0, 10) . '"';

    header('Content-Type: ' . $mimeType);
    header('X-Content-Type-Options: nosniff');
    header('ETag: ' . $etag);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
    header('Cache-Control: public, max-age=3600');

    $ifNoneMatch = trim($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');
    if ($ifNoneMatch === $etag) {
        http_response_code(304);
        exit;
    }

    header('Content-Length: ' . strlen($body));
    echo $body;
    exit;
}

/**
 * Serve a file belonging to a local landing, addressed from the domain root.
 *
 * Local landings are printed at the campaign URL while their files sit in
 * /landings/<id>/, so "<img src="a.png">" arrives here as a request for "/a.png".
 * If the visitor's orbitra_lp cookie points at a landing that owns that file, we
 * serve it and exit; otherwise we return and let the caller 404 as before.
 *
 * Range requests are honoured because Safari refuses to play a <video> whose
 * source cannot answer with 206, and landing pages routinely embed mp4.
 */
function serveLandingAsset($landingId, $uriPath, $baseDir = null)
{
    static $mimeTypes = [
        'ico' => 'image/x-icon',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'bmp' => 'image/bmp',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'svg' => 'image/svg+xml',
        'css' => 'text/css',
        'js' => 'application/javascript',
        'mjs' => 'application/javascript',
        'json' => 'application/json',
        'map' => 'application/json',
        'webmanifest' => 'application/manifest+json',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'eot' => 'application/vnd.ms-fontobject',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'm4v' => 'video/x-m4v',
        'ogv' => 'video/ogg',
        'mp3' => 'audio/mpeg',
        'ogg' => 'audio/ogg',
        'wav' => 'audio/wav',
        'm4a' => 'audio/mp4',
        'txt' => 'text/plain',
        'pdf' => 'application/pdf',
        'xml' => 'application/xml',
    ];

    if ($landingId <= 0) {
        return;
    }

    // Whitelist by extension: this must never hand back .php, .htaccess or the
    // tracker's own files, whatever the landing directory happens to contain.
    $ext = strtolower(pathinfo(parse_url($uriPath, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION));
    if ($ext === '' || !isset($mimeTypes[$ext])) {
        return;
    }

    // A NUL byte in the request ("%00") is a probe, not a path: realpath()
    // throws on it in PHP 8, which turned the request into a 500 instead of
    // the 404 the caller answers when this function returns.
    $assetRel = ltrim((string) rawurldecode($uriPath), '/');
    if (strpos($assetRel, "\0") !== false) {
        return;
    }

    // $pdo is global here (index.php bootstraps config.php which builds it);
    // orbitraLandingDir resolves the landing's slug→dir, falling back to id.
    // $baseDir overrides the resolution — local offers pass offers/<id>.
    $assetPdo = $GLOBALS['pdo'] ?? null;
    if (is_string($baseDir)) {
        $resolved = rtrim($baseDir, '/');
    } elseif ($assetPdo instanceof PDO) {
        $resolved = orbitraLandingDir($assetPdo, $landingId);
    } else {
        $resolved = __DIR__ . '/landings/' . (int) $landingId;
    }
    $root = realpath($resolved);
    if ($root === false) {
        return;
    }

    // realpath() collapses "..", so the prefix check below is what actually
    // contains the request — a crafted "/../../config.php" cannot escape.
    $file = realpath($root . '/' . $assetRel);
    if ($file === false || !is_file($file) || strpos($file, $root . DIRECTORY_SEPARATOR) !== 0) {
        // Legacy single-nested archives: retry the subdirectory that holds the
        // index, so pages served from there get their css/js/images too. The
        // containment check applies to the candidate exactly as to the root hit.
        $nestedHit = false;
        foreach ((array) glob($root . '/*', GLOB_ONLYDIR) as $sub) {
            $subBase = basename($sub);
            if ($subBase === '__MACOSX' || $subBase[0] === '.') {
                continue;
            }
            $candidate = realpath($sub . '/' . $assetRel);
            if ($candidate !== false && is_file($candidate) && strpos($candidate, $root . DIRECTORY_SEPARATOR) === 0) {
                $file = $candidate;
                $nestedHit = true;
                break;
            }
        }
        if (!$nestedHit) {
            return;
        }
    }

    $size = filesize($file);
    $mtime = filemtime($file);
    $etag = '"' . dechex($mtime) . '-' . dechex($size) . '"';

    header('Content-Type: ' . $mimeTypes[$ext]);
    header('X-Content-Type-Options: nosniff');
    header('Accept-Ranges: bytes');
    header('ETag: ' . $etag);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
    // Short TTL rather than "immutable": re-uploading a landing keeps its id, so
    // a year-long cache would pin visitors to the files it replaced.
    header('Cache-Control: public, max-age=3600');
    // A service worker may only be registered with a scope wider than its own
    // directory when its script response allows it. The direct domain→PWA
    // serving registers a landing's sw.js (which lives under /lander/<slug>/)
    // with { scope: '/' } so the root store page is controlled — without this
    // header the browser rejects that registration. Default-scope
    // registrations are unaffected: the header only lifts the cap.
    // On a host that also serves the panel the wide scope is a panel takeover,
    // so it is granted only where core/panel_isolation.php allows it.
    $isWorkerRequest = strtolower(trim((string) ($_SERVER['HTTP_SERVICE_WORKER'] ?? ''))) === 'script';
    if ($isWorkerRequest || basename($file) === 'sw.js') {
        // Offer calls pass offers/<id> as $baseDir: that id is not a landing's.
        $isOfferDir = is_string($baseDir) && strpos($file, (string) realpath(__DIR__ . '/offers') . DIRECTORY_SEPARATOR) === 0;
        $rootWorker = !($assetPdo instanceof PDO)
            || orbitraRootWorkerAllowed($assetPdo, $isOfferDir ? 0 : (int) $landingId);
        if ($rootWorker && basename($file) === 'sw.js') {
            header('Service-Worker-Allowed: /');
        }
        // A script requested from the root ("/x.js", resolved by cookie) has the
        // root scope by default, header or not. Under /lander/<slug>/ and
        // /offers/<id>/ the default scope is the page's own folder.
        $requestPath = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        if ($isWorkerRequest && !$rootWorker && !preg_match('#^/(?:lander|offers)/[^/]+/#', $requestPath)) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
            exit('Service worker is not allowed on this host');
        }
    }

    // sw.js skips the generic 304 below: its ETag must cover the substituted
    // body ({vapid_public}), and orbitraStreamSwFile answers 304s itself.
    if (basename($file) !== 'sw.js') {
        $ifNoneMatch = trim($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');
        $ifModifiedSince = strtotime($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '') ?: 0;
        if ($ifNoneMatch === $etag || ($ifNoneMatch === '' && $ifModifiedSince >= $mtime)) {
            http_response_code(304);
            exit;
        }
    }

    // A service worker is streamed by PHP itself instead of being handed to
    // nginx below. X-Accel-Redirect only carries a fixed set of upstream
    // headers into the response — the `Service-Worker-Allowed: /` set above
    // (and `X-Content-Type-Options`) is dropped on the way — and without that
    // allowance the browser REJECTS the { scope: '/' } registration that a
    // domain-bound PWA store makes, so no service worker means no push
    // subscription. The worker-cost argument for X-Accel does not apply here:
    // sw.js is a few KB, and a visitor fetches it once per install.
    if (basename($file) === 'sw.js') {
        if ($GLOBALS['orbitraLandingDebug'] ?? false) {
            header('X-Orbitra-Asset-Source: php_stream');
            header('X-Orbitra-Asset-Fallback: service_worker_scope_header');
        }
        orbitraStreamSwFile($file, $mimeTypes[$ext]);
    }

    // X-Accel-Redirect drops headers PHP sets, and three kinds of request depend
    // on them: a worker script (an nginx config from before 2.6.6 adds
    // Service-Worker-Allowed to every asset), a document type that can run
    // scripts and must stay sandboxed, and a font or module asked for by a
    // sandboxed page (Origin: null), which needs CORS on a public file.
    $opaqueOrigin = ($_SERVER['HTTP_ORIGIN'] ?? '') === 'null';
    if ($opaqueOrigin) {
        header('Access-Control-Allow-Origin: *');
    }
    if ($isWorkerRequest || $opaqueOrigin
        || (in_array($ext, ['svg', 'xml'], true) && $assetPdo instanceof PDO && orbitraContentIsolated($assetPdo))) {
        orbitraStreamAssetFile($file, $mimeTypes[$ext]);
    }

    // ORB-013: Use X-Accel-Redirect to hand off file serving to nginx.
    // Previously, PHP read and echoed the file with readfile(), which kept
    // a PHP-FPM worker occupied for the entire transfer. With 30 assets on a
    // landing page, this meant 30 concurrent PHP processes and 30 database
    // connections for a single page view.
    //
    // Now, PHP resolves the path (with all security checks intact), sends an
    // X-Accel-Redirect header to an internal nginx location, and exits immediately.
    // nginx serves the file with sendfile (zero-copy) and PHP is free to handle
    // the next request.
    //
    // The internal location is configured in nginx config:
    // location /_internal_assets/ {
    //     internal;
    //     alias /var/www/orbitra/;
    // }

    $docRoot = realpath(__DIR__);
    if ($docRoot === false) {
        // Fallback to direct serving if we can't resolve the docroot
        if ($GLOBALS['orbitraLandingDebug'] ?? false) {
            header('X-Orbitra-Asset-Fallback: docroot-failed');
        }
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            return;
        }
        fpassthru($handle);
        fclose($handle);
        exit;
    }

    // Build the internal path for nginx X-Accel-Redirect
    // The path must be relative to the document root
    $internalPath = str_replace($docRoot . '/', '', $file);
    // URL-encode the path for the header
    $internalPath = implode('/', array_map('rawurlencode', explode('/', $internalPath)));

    // Debug headers for troubleshooting landing asset issues
    // Enable with: putenv('ORBITRA_LANDING_DEBUG=1') or add ?orbitra_debug_assets=1 to URL
    if ($GLOBALS['orbitraLandingDebug'] ?? false) {
        header('X-Orbitra-Asset-Debug: 1');
        header('X-Orbitra-Asset-File: ' . $file);
        header('X-Orbitra-Asset-Internal: /_internal_assets/' . $internalPath);
        header('X-Orbitra-Asset-Size: ' . $size);
        header('X-Orbitra-Asset-LandingId: ' . $landingId);
    }

    // ORB-013: Automatic fail-safe for broken nginx configs.
    // Detect and guard against the nested regex bug that causes 500 redirect loops.
    // After git pull, users get fixed nginx templates BUT /etc/nginx stays broken
    // until nginx_sync.php runs. This detection ensures immediate asset delivery.
    if (!defined('ORBITRA_NGINX_CONFIG_PATH')) {
        define('ORBITRA_NGINX_CONFIG_PATH', '/etc/nginx/sites-available/orbitra');
    }
    if (file_exists(ORBITRA_NGINX_CONFIG_PATH)) {
        $config = @file_get_contents(ORBITRA_NGINX_CONFIG_PATH);
        if ($config !== false) {
            // Check 1: Missing _internal_assets location at all
            if (strpos($config, 'location /_internal_assets/') === false) {
                if ($GLOBALS['orbitraLandingDebug'] ?? false) {
                    header('X-Orbitra-Asset-Source: php_stream');
                    header('X-Orbitra-Asset-Fallback: nginx_config_missing');
                }
                orbitraStreamAssetFile($file, $mimeTypes[$ext]);
            }
            // Check 2: BROKEN CONFIG - nested regex inside _internal_assets causes 500 loop!
            // Pattern matches: location /_internal_assets/ { ... location ~* ... }
            // This breaks alias inheritance and causes redirect loops → 500 errors
            elseif (preg_match('#location\s+/_internal_assets/\s*\{[^}]*location\s*~[*\s]#s', $config)) {
                if ($GLOBALS['orbitraLandingDebug'] ?? false) {
                    header('X-Orbitra-Asset-Source: php_stream');
                    header('X-Orbitra-Asset-Fallback: broken_nested_regex_detected');
                }
                orbitraStreamAssetFile($file, $mimeTypes[$ext]);
            }
        }
    }

    // Check if we should use fallback mode (nginx not synced or non-standard port)
    // Enable via environment variable or when X-Accel-Redirect is known to fail
    $useFallback = (getenv('ORBITRA_ASSET_FALLBACK') === '1');

    if ($useFallback) {
        // Direct file serving as fallback when nginx is not configured
        if ($GLOBALS['orbitraLandingDebug'] ?? false) {
            header('X-Orbitra-Asset-Fallback: forced-fallback-mode');
        }
        header('Content-Length: ' . $size);
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            return;
        }
        fpassthru($handle);
        fclose($handle);
        exit;
    }

    // ORB-016: the alias-free nginx location resolves /_internal_assets/<rel>
    // through a self-pointing symlink in the app root. Without it (an install
    // that lost the checkout symlink and cannot recreate it) nginx would 404
    // every handoff the moment the regenerated config goes live — ensure it
    // here and stream from PHP when even that is impossible.
    if (!orbitraEnsureAccelSymlink()) {
        if ($GLOBALS['orbitraLandingDebug'] ?? false) {
            header('X-Orbitra-Asset-Source: php_stream');
            header('X-Orbitra-Asset-Fallback: accel_symlink_missing');
        }
        orbitraStreamAssetFile($file, $mimeTypes[$ext]);
    }

    header('X-Accel-Redirect: /_internal_assets/' . $internalPath);
    header('Content-Length: ' . $size);
    exit;
}

/**
 * The handler files inside an uploaded landing/offer bundle that the tracker
 * runs on their own URL.
 *
 * A LeadForge bundle is not a single page. The form posts to order.php, which
 * answers with a relative `Location: success.php` (thank_you.php on older
 * packs), and a few networks name their sender send.php, lucky.php or lemon.php
 * instead. Every one of them is a form handler no static server can run, so all
 * of them need the same in-process execution — miss one and the lead reaches the
 * network while the visitor still lands on a 404, which is exactly how
 * success.php behaved before it was on this list.
 *
 * api.php is included only for the routes that carry the bundle's id in the URL
 * (/offers/<id>/..., /lander/<slug>/...). The domain-root bridge must never
 * claim it: /api.php is the tracker's own admin API, and an Ezaff bundle — whose
 * sender is named api.php — would otherwise shadow it for every visitor holding
 * a bundle cookie.
 */
function orbitraBundleHandlers(bool $withApi = false): array
{
    $handlers = ['order.php', 'thank_you.php', 'success.php', 'send.php', 'lucky.php', 'lemon.php'];
    if ($withApi) {
        $handlers[] = 'api.php';
    }
    return $handlers;
}

/**
 * Run a .php file from a landing/offer bundle on its own URL
 * (/lander/<slug>/<file>.php or /offers/<id>/<file>.php) and exit.
 *
 * "Allow PHP landings" used to mean only the bundle's index.php (inside a real
 * click) and the LeadForge handlers above; any other .php the operator wrote —
 * form.php, step2.php — was neither executed nor served, it just 404'd. Every
 * .php that sits inside the bundle's own folder now runs here, behind the same
 * switch, path containment and execution budget. Only these two routes do it:
 * they carry the bundle in the URL, so a file can never shadow one of the
 * tracker's own scripts the way it could at the domain root (/api.php,
 * /admin.php), where the bridge stays limited to orbitraBundleHandlers().
 *
 * Handlers keep their network-actor time floor and run exactly as before. Any
 * other page gets $rawClick like a click-flow index.php does, filled from the
 * click cookies the visitor carries (empty when there are none) — there is no
 * fresh click on this route, so a page must not assume one.
 *
 * @param string $root    realpath of the bundle's content directory
 * @param string $rest    path relative to $root, already URL-decoded
 * @param array  $context extra $rawClick fields (landing_id / offer_id)
 */
function orbitraRunBundlePhp(PDO $pdo, string $root, string $rest, array $context, callable $notFound, int $offerId = 0): void
{
    $target = realpath($root . '/' . $rest);
    if ($target === false || !is_file($target)
        || strpos($target, $root . DIRECTORY_SEPARATOR) !== 0
        || strtolower(pathinfo($target, PATHINFO_EXTENSION)) !== 'php') {
        $notFound();
    }
    $isHandler = in_array(strtolower(basename($rest)), orbitraBundleHandlers(true), true);

    require_once __DIR__ . '/core/PhpLanding.php';
    if (!PhpLanding::enabled($pdo)) {
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        echo ($isHandler
                ? 'This page has an order handler written in PHP, which is disabled on this tracker. '
                : 'This page is written in PHP, which is disabled on this tracker. ')
            . 'Enable it in Settings -> General -> "Allow PHP landings".';
        exit;
    }
    // Handlers call the CPA network (curl, up to ~15s) and the CRM vault
    // before answering, so they keep the floor the root bridge gives them.
    $timeout = PhpLanding::timeout($pdo);
    @set_time_limit($isHandler ? max($timeout, 25) : $timeout);
    if ($offerId > 0) {
        orbitraDefineOfferContext($offerId, $root);
    }

    $cookieClick = (string) ($_COOKIE['orbitra_click'] ?? $_COOKIE['orbitra_subid'] ?? '');
    $rawClick = new OrbitraRawClick(array_merge(
        $cookieClick !== '' ? ['click_id' => $cookieClick, 'subid' => $cookieClick] : [],
        $context
    ));
    // A thank-you page is the lead: the click's browser pixels fire Lead on
    // load (core/BrowserPixels.php). LeadForge passes ?subid= to it.
    require_once __DIR__ . '/core/BrowserPixels.php';
    $tyClick = (string) ($_GET['subid'] ?? '');
    if (preg_match('/^[A-Za-z0-9_.-]{6,80}$/', $tyClick) !== 1) {
        $tyClick = (string) ($_COOKIE['orbitra_click'] ?? $_COOKIE['orbitra_subid'] ?? '');
    }
    orbitraBrowserPixelThankYouStart($pdo, basename($rest), $tyClick);
    unset($cookieClick, $timeout, $isHandler, $tyClick);
    require $target;
    exit;
}

/**
 * Log the organic visit behind a PWA opened cold, i.e. without the click
 * cookie the campaign flow would normally set first: the /lander/<slug>/
 * campaign link and the domain-root bridge both hand the store to visitors
 * who never saw a ?campaign_id= redirect, and their offer hop needs a click
 * to recover (cookie) or it fails with "original click not found".
 *
 * Attribution goes to the archived orbitra-pwa-organic system campaign, the
 * same row the domain-root bridge uses. Returns the fresh click id, or ''
 * when stats are off, the request is a prefetch probe, or the system
 * campaign could not be resolved (the page still serves, no-click macros).
 *
 * Deliberately mirrors the domain-root bridge's inline block (the caller
 * around the PWA root serve) — keep the two in sync. /lander/ skips the
 * logging for ?_preview= requests so the operator's own look-sees stay out
 * of the stats; the root bridge has no such parameter by construction.
 */
function orbitraLogPwaOrganicVisit(PDO $pdo, int $landingId): string
{
    $pwaSettings = [];
    try {
        foreach ($pdo->query("SELECT key, value FROM settings WHERE key IN ('stats_enabled', 'ignore_prefetch')") as $pwaSetRow) {
            $pwaSettings[$pwaSetRow['key']] = $pwaSetRow['value'];
        }
    } catch (\Throwable $e) {
        // Unreadable settings default to the same values the campaign flow assumes.
    }
    $pwaStatsEnabled = isset($pwaSettings['stats_enabled']) ? (int) $pwaSettings['stats_enabled'] : 1;
    if (!$pwaStatsEnabled || orbitraShouldSkipClickOnPrefetch($pwaSettings['ignore_prefetch'] ?? '1')) {
        return '';
    }

    $pwaOrganicId = 0;
    try {
        $pwaOrganicId = (int) $pdo->query("SELECT id FROM campaigns WHERE alias = 'orbitra-pwa-organic' LIMIT 1")->fetchColumn();
    } catch (\Throwable $e) {
        $pwaOrganicId = 0;
    }
    if ($pwaOrganicId === 0) {
        try {
            $pdo->prepare("INSERT INTO campaigns (name, alias, token, is_archived, archived_at, state)
                SELECT 'PWA organic (system)', 'orbitra-pwa-organic', 'organic', 1, datetime('now'), 'active'
                WHERE NOT EXISTS (SELECT 1 FROM campaigns WHERE alias = 'orbitra-pwa-organic')")->execute();
            $pwaOrganicId = (int) $pdo->query("SELECT id FROM campaigns WHERE alias = 'orbitra-pwa-organic' LIMIT 1")->fetchColumn();
        } catch (\Throwable $e) {
            return '';
        }
    }
    if ($pwaOrganicId === 0) {
        return '';
    }

    $pwaIp = orbitraClientIp();
    $pwaUserAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $pwaReferer = $_SERVER['HTTP_REFERER'] ?? '';
    $pwaGeo = getGeoData($pwaIp);
    $pwaDeviceType = getDeviceType($pwaUserAgent);
    $pwaClickId = generateUuid();
    $pwaParamsJson = json_encode(
        orbitraCollectClickParams($pdo, $_GET, $_COOKIE, null, true, $pwaOrganicId),
        JSON_UNESCAPED_UNICODE
    );

    if (!function_exists('orbitraBuildClickRow')) {
        require_once __DIR__ . '/core/click_logger.php';
    }
    $pwaClickCtx = [
        'click_id' => $pwaClickId,
        'campaign_id' => $pwaOrganicId,
        'offer_id' => null,
        'stream_id' => null,
        'source_id' => null,
        'landing_id' => $landingId,
        'ip' => $pwaIp,
        'user_agent' => $pwaUserAgent,
        'referer' => $pwaReferer,
        'country' => $pwaGeo['country_code'],
        'country_code' => $pwaGeo['country_code'],
        'region' => $pwaGeo['region'],
        'city' => $pwaGeo['city'],
        'latitude' => $pwaGeo['latitude'],
        'longitude' => $pwaGeo['longitude'],
        'zipcode' => $pwaGeo['zipcode'],
        'timezone' => $pwaGeo['timezone'],
        'device_type' => $pwaDeviceType,
        'os' => detectOs($pwaUserAgent),
        'browser' => detectBrowser($pwaUserAgent),
        'language' => (extractLanguageCodes(detectAcceptLanguageRaw())[0] ?? 'Unknown'),
        'accept_language_raw' => detectAcceptLanguageRaw(),
        'parameters_json' => $pwaParamsJson,
    ];
    // Honesty flags computed BEFORE the insert and written by it — one commit
    // (load ТЗ part 2); the system campaign configures no uniqueness of its own.
    require_once __DIR__ . '/core/ClickFlags.php';
    $pwaClickCtx = orbitraMergeClickFlags(
        $pwaClickCtx,
        orbitraComputeClickFlags($pdo, $pwaIp, $pwaUserAgent, ['id' => $pwaOrganicId], 0, is_array($pwaGeo) ? $pwaGeo : [])
    );
    $pwaClickRow = orbitraBuildClickRow($pwaClickCtx);
    if (orbitraPersistClick($pdo, $pwaClickRow)) {
        orbitraMetaRememberBrowserClick($pdo, $pwaClickId, json_decode($pwaParamsJson, true) ?: []);
    }

    // The browser-check verdict row still needs the click to exist.
    orbitraBcPersistPending($pdo, $pwaClickId);

    $pwaSecure = orbitraIsHttps();
    $pwaCookieOpts = ['expires' => time() + 86400, 'path' => '/', 'secure' => $pwaSecure, 'httponly' => false, 'samesite' => 'Lax'];
    setcookie('orbitra_click', $pwaClickId, $pwaCookieOpts);
    setcookie('subid', $pwaClickId, $pwaCookieOpts);
    setcookie('orbitra_lp', (string) $landingId, $pwaCookieOpts);
    setcookie('orbitra_pwa_click', $pwaClickId, ['expires' => time() + 2592000, 'path' => '/', 'secure' => $pwaSecure, 'httponly' => false, 'samesite' => 'Lax']);
    try {
        $pdo->prepare("UPDATE clicks SET landing_at = datetime('now') WHERE id = ? AND landing_at IS NULL")->execute([$pwaClickId]);
    } catch (\Throwable $e) {
        // Timing is a nice-to-have.
    }
    return $pwaClickId;
}

/**
 * Serve a local landing at /lander/<slug>/, the way Keitaro does.
 *
 * Keitaro publishes a local landing at /lander/<name>/ and injects a <base> tag
 * into the served HTML so the page's own relative paths resolve inside that
 * directory — which is exactly why its documentation requires the landing not to
 * ship a <base> of its own. Orbitra's Folder field already advertised this URL,
 * but nothing answered it: a landing's files were reachable only during a real
 * click, through the orbitra_lp cookie. This is the route that makes the label
 * true, and what the editor's preview loads.
 *
 * Not a click for non-PWA pages, and never a click for ?_preview= look-sees
 * or for a visitor who already carries a click cookie: those serve exactly as
 * before. A PWA landing opened COLD is the exception — the /lander/<slug>/
 * campaign link and a bookmarked store both arrive with no click to their
 * name, so orbitraLogPwaOrganicVisit() writes the organic click + cookies the
 * offer hop rides on. The landing's index.php is not executed as the page
 * here — it needs the click context this route deliberately does not have.
 * Any .php requested by name (/lander/<slug>/form.php, the LeadForge
 * handlers) does run, via orbitraRunBundlePhp(), when PHP landings are on.
 */
function orbitraServeLanderPath(PDO $pdo, string $slug, string $rest): void
{
    $notFound = function () {
        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
        echo "<!doctype html><html><head><title>404 Not Found</title></head><body><h1>404 Not Found</h1></body></html>";
        exit;
    };

    try {
        $stmt = $pdo->prepare("SELECT id, type, config_json FROM landings WHERE slug = ? AND is_archived = 0 LIMIT 1");
        $stmt->execute([$slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        $row = null;
    }
    if (!$row || ($row['type'] ?? '') !== 'local') {
        $notFound();
    }

    $id = (int) $row['id'];
    $rest = trim(rawurldecode($rest), '/');
    if ($rest === '') {
        $rest = 'index.html';
    }

    // Any .php in the landing's folder runs on its own URL — the LeadForge
    // handlers (a cloned form posts to a relative order.php the <base> below
    // resolves right back here) and whatever the operator wrote by hand. The
    // asset whitelist a few lines down never serves .php, so without this the
    // file would only 404. Same switch and budget as the click flow; the slug
    // in this URL names the landing, so no cookie is involved.
    if (preg_match('/\.php$/i', $rest)) {
        $bridgeRoot = realpath(orbitraLandingContentDir(orbitraLandingDir($pdo, $id)));
        if ($bridgeRoot === false) {
            $notFound();
        }
        orbitraRunBundlePhp($pdo, $bridgeRoot, $rest, ['landing_id' => $id], $notFound);
    }

    // Anything that is not a page goes through the same extension whitelist and
    // path containment the click flow uses. serveLandingAsset() exits when it
    // serves and simply returns when it will not.
    if (!preg_match('/\.html?$/i', $rest)) {
        serveLandingAsset($id, '/' . $rest);
        $notFound();
    }

    $root = realpath(orbitraLandingDir($pdo, $id));
    if ($root === false) {
        $notFound();
    }
    $file = realpath($root . '/' . $rest);
    if ($file === false || !is_file($file) || strpos($file, $root . DIRECTORY_SEPARATOR) !== 0) {
        if ($rest === 'index.html' && is_file($root . '/index.php')) {
            http_response_code(503);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'This landing is written in PHP. A PHP landing runs only inside a real click, '
                . 'where the tracker can give it the click context, so it cannot be previewed here.';
            exit;
        }
        $notFound();
    }

    $html = (string) file_get_contents($file);

    // Renderer auto-heal for PWA landings: their statics were written by
    // whatever renderer version was live at save time, and a renderer upgrade
    // (layout or bug fix) would otherwise never reach an already-created
    // landing. The HTML serves through this route on every install, so check
    // the version marker here and regenerate once behind a non-blocking lock —
    // workers that lose the race serve the stale page this one last time.
    require_once __DIR__ . '/core/PwaLanding.php';
    if (PwaLanding::isPwa($row)
        && strpos($html, 'name="orbitra-renderer" content="' . PwaLanding::RENDERER_VERSION . '"') === false) {
        $regenLock = __DIR__ . '/var/locks/pwa-regen-' . $id . '.lock';
        @mkdir(dirname($regenLock), 0775, true);
        $regenFp = @fopen($regenLock, 'c');
        if ($regenFp && @flock($regenFp, LOCK_EX | LOCK_NB)) {
            try {
                PwaLanding::generate($pdo, $id);
                $html = (string) file_get_contents($file);
            } catch (\Throwable $e) {
                // Regeneration is best-effort; the stale page still serves.
            }
            @flock($regenFp, LOCK_UN);
        }
        if ($regenFp) {
            fclose($regenFp);
        }
    }

    // The <base> Keitaro adds. Relative paths in the page ("img/a.png") resolve
    // under the landing's folder instead of the domain root, which is where they
    // would otherwise be requested from — and 404.
    $base = '<base href="/lander/' . htmlspecialchars($slug, ENT_QUOTES) . '/">';

    // Remove any existing <base> tag first to avoid conflicts.
    // Many landing pages have their own <base> pointing to their original domain,
    // which would break all relative paths. Ours must win.
    $html = preg_replace('/<base\s+[^>]*>/i', '', $html);

    if (preg_match('/<head[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
        $at = $m[0][1] + strlen($m[0][0]);
        $html = substr($html, 0, $at) . "\n" . $base . substr($html, $at);
    } else {
        $html = $base . "\n" . $html;
    }

    // A PWA opened COLD here — via the /lander/<slug>/ campaign link or a
    // bookmarked store — has no click to its name: no cookie, empty {subid},
    // and its offer hop would fail with "original click not found". Give the
    // visit the same organic click + cookies the domain-root bridge writes.
    // ?_preview= look-sees and visitors who already carry a click stay
    // uncounted, exactly as before this block existed.
    $freshPwaClickId = '';
    // An in-app-escape hit (?subid=<click id>&_ext=1) carries its own click:
    // it must adopt that one, not mint an organic visit (see below). The
    // _ext=1 marker is REQUIRED — a bare ?subid= of some other flow must not
    // adopt a foreign click here.
    $escapeCarriedClickId = '';
    if (($_GET['_ext'] ?? '') === '1'
        && preg_match('/^[A-Za-z0-9._-]{1,64}$/', (string) ($_GET['subid'] ?? '')) === 1) {
        try {
            $escStmt = $pdo->prepare("SELECT id FROM clicks WHERE id = ? LIMIT 1");
            $escStmt->execute([trim((string) $_GET['subid'])]);
            $escRow = $escStmt->fetchColumn();
            if (is_string($escRow) && $escRow !== '') {
                $escapeCarriedClickId = $escRow;
            }
        } catch (\Throwable $e) {
        }
    }
    if (PwaLanding::isPwa($row)
        && !isset($_GET['_preview'])
        && $escapeCarriedClickId === ''
        && trim((string) ($_COOKIE['orbitra_click'] ?? '')) === ''
        && trim((string) ($_COOKIE['orbitra_pwa_click'] ?? '')) === '') {
        $freshPwaClickId = orbitraLogPwaOrganicVisit($pdo, $id);
    }

    // Macros resolve from the orbitra_click cookie the click flow set before
    // redirecting a PWA landing here. No cookie (preview, direct hit) → the
    // placeholders take their no-click forms: {subid} empty so funnel beacons
    // stay silent, {lp_url} plain so the /?_lp=1 cookie fallback still works
    // for a real visitor. applyLandingMacros() covers {offer}, {subid},
    // {lp_url} and friends in one pass. The freshly logged organic click (if
    // any) rides the same path — setcookie() does not populate $_COOKIE this
    // request, so its id is carried separately.
    $landerClickId = $freshPwaClickId !== ''
        ? $freshPwaClickId
        : trim((string) ($_COOKIE['orbitra_click'] ?? ''));
    if ($landerClickId === '') {
        // Installed PWAs reopen for weeks: the long-lived cookie set on the
        // original PWA click keeps their funnel attributed.
        $landerClickId = trim((string) ($_COOKIE['orbitra_pwa_click'] ?? ''));
    }
    if ($landerClickId === '' && $escapeCarriedClickId !== '') {
        // The webview escape round-trip: the external browser has an empty
        // cookie jar, so the landing adopts the click the escape URL carried
        // and re-sets the cookies the funnel (offer hop, beacons) expects.
        // Validated above against the clicks table; cookies are httpsonly-free
        // on purpose — the client funnel reads nothing from them, the /?_lp=1
        // hop only needs the server to see them on the NEXT request.
        $landerClickId = $escapeCarriedClickId;
        $escSecure = orbitraIsHttps();
        $escOpts = ['expires' => time() + 2592000, 'path' => '/', 'secure' => $escSecure, 'httponly' => false, 'samesite' => 'Lax'];
        setcookie('orbitra_click', $landerClickId, $escOpts);
        setcookie('subid', $landerClickId, $escOpts);
    }
    $landerToken = '';
    if ($landerClickId !== '') {
        $landerSecret = 'orbitra_secret';
        try {
            $landerSecretRow = $pdo->query("SELECT value FROM settings WHERE key = 'postback_key' LIMIT 1")->fetchColumn();
            if (is_string($landerSecretRow) && $landerSecretRow !== '') {
                $landerSecret = $landerSecretRow;
            }
        } catch (\Throwable $e) {
            // A wrong key only rejects tokens, never accepts — same policy as
            // the /?_lp=1 verifier.
        }
        $landerToken = issueLpToken($landerClickId, $landerSecret);
    }
    $html = applyLandingMacros($html, $landerClickId, '', '', [], $landerToken);
    // A thank-you page of the bundle (thanks.html, spasibo.html…): the pixels
    // go in with Lead fired on load; the generic injection below then sees
    // them and adds nothing (core/BrowserPixels.php).
    if ($landerClickId !== '' && orbitraBrowserPixelIsThankYouPage($rest)) {
        $html = orbitraInjectBrowserPixels($html, $pdo, $landerClickId, true);
    }
    $html = orbitraInjectPopup(orbitraInjectLpTimer($html, $landerClickId), $landerClickId);

    // The binding's offer closes the offer hop the same way the root bridge
    // does: a cold PWA click carries no stream, so a bare /?_lp=1 hop would
    // honestly answer "no offer attached". The host serving this /lander/
    // request picks the domain — a campaign link rides the bound domain — and
    // its pwa_offer_id decorates every lp link the macros just rendered. No
    // matching binding (panel-host preview on an unbound host) → links stay
    // bare and the hop answers honestly instead of guessing an offer.
    $landerBindingOfferId = 0;
    $landerHost = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
    if ($landerHost !== '') {
        try {
            $stmtLanderOffer = $pdo->prepare("SELECT pwa_offer_id FROM domains
                                              WHERE LOWER(name) = ? AND pwa_landing_id = ? AND pwa_offer_id IS NOT NULL
                                              LIMIT 1");
            $stmtLanderOffer->execute([$landerHost, $id]);
            $landerBindingOfferId = (int) $stmtLanderOffer->fetchColumn();
        } catch (\Throwable $e) {
            $landerBindingOfferId = 0;
        }
    }
    if ($landerBindingOfferId > 0) {
        $html = str_replace('/index.php?_lp=1', '/index.php?_lp=1&offer_id=' . $landerBindingOfferId, $html);
    }

    // The VAPID public key feeds the in-app push subscription screen. It is
    // served as a macro (never baked into the statics) so a key rotation
    // reaches every already-generated PWA on its next view. Empty until the
    // operator generates keys — the subscribe screen simply stays hidden then.
    $vapidPublic = '';
    try {
        $vapidRow = $pdo->query("SELECT value FROM settings WHERE key = 'vapid_public_key' LIMIT 1")->fetchColumn();
        if (is_string($vapidRow) && $vapidRow !== '') {
            $vapidPublic = $vapidRow;
        }
    } catch (\Throwable $e) {
        // Missing settings table row is fine — the screen stays hidden.
    }
    $html = str_replace('{vapid_public}', $vapidPublic, $html);

    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo $html;
    exit;
}

/**
 * Serve a PWA landing at the domain root — the direct "domain = store" binding.
 *
 * A domains.pwa_landing_id domain hands its root page straight to the PWA
 * landing, skipping the campaign→stream hop and the 302 into /lander/<slug>/:
 * the install URL stays "https://domain.com/", which is the whole point of the
 * binding. The click row, cookies and landing_at are written by the caller
 * before this runs, exactly as the click flow does before its own 302.
 *
 * The page is the landing's generated index.html with three serve-time
 * adjustments, all mirroring orbitraServeLanderPath():
 *   - <base href="/"> replaces the lander folder base, so relative asset paths
 *     resolve at the root and reach serveLandingAsset() through the orbitra_lp
 *     cookie the caller set.
 *   - The service-worker registration moves to /lander/<slug>/sw.js with an
 *     explicit { scope: '/' }: registering the relative "sw.js" here would
 *     resolve to /sw.js, which is the admin panel's own worker file on disk.
 *     The lander path is served with Service-Worker-Allowed: / (see
 *     serveLandingAsset), so the wide scope is accepted and the worker — whose
 *     script assumes nothing about its directory — still controls "/".
 *   - Macros ({subid}, {lp_url}, {vapid_public}) resolve from the fresh click
 *     the caller just logged, passed in rather than read back from $_COOKIE
 *     (setcookie does not populate $_COOKIE within the same request).
 *
 * The renderer auto-heal is the same flock-guarded regeneration the lander
 * route runs, so renderer upgrades reach root-bound PWA landings too.
 *
 * Returns without serving when the binding does not resolve into a live PWA
 * (landing deleted/archived, folder gone) — the caller falls through to the
 * normal routing, exactly like an unbound domain.
 */
function orbitraServePwaRoot(PDO $pdo, $landingId, string $clickId, int $offerId = 0): void
{
    $landingId = (int) $landingId;
    if ($landingId <= 0) {
        return;
    }

    try {
        $stmt = $pdo->prepare("SELECT id, type, is_archived, slug, config_json FROM landings WHERE id = ? LIMIT 1");
        $stmt->execute([$landingId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        $row = null;
    }
    if (!$row || ($row['type'] ?? '') !== 'local' || (int) ($row['is_archived'] ?? 0) === 1) {
        return;
    }
    $slug = (string) ($row['slug'] ?? '');
    if ($slug === '' || !preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $slug)) {
        return;
    }

    require_once __DIR__ . '/core/PwaLanding.php';
    if (!PwaLanding::isPwa($row)) {
        return;
    }

    $root = realpath(orbitraLandingDir($pdo, $landingId));
    $file = $root === false ? false : realpath($root . '/index.html');
    if ($root === false || $file === false || !is_file($file) || strpos($file, $root . DIRECTORY_SEPARATOR) !== 0) {
        return;
    }
    $html = (string) file_get_contents($file);

    // Renderer auto-heal: regenerate stale statics once behind a non-blocking
    // lock, the same deal the /lander/ route offers.
    if (strpos($html, 'name="orbitra-renderer" content="' . PwaLanding::RENDERER_VERSION . '"') === false) {
        $regenLock = __DIR__ . '/var/locks/pwa-regen-' . $landingId . '.lock';
        @mkdir(dirname($regenLock), 0775, true);
        $regenFp = @fopen($regenLock, 'c');
        if ($regenFp && @flock($regenFp, LOCK_EX | LOCK_NB)) {
            try {
                PwaLanding::generate($pdo, $landingId);
                $html = (string) file_get_contents($file);
            } catch (\Throwable $e) {
                // Regeneration is best-effort; the stale page still serves.
            }
            @flock($regenFp, LOCK_UN);
        }
        if ($regenFp) {
            fclose($regenFp);
        }
    }

    // Root base: relative paths in the page ("manifest.webmanifest", icons)
    // resolve against "/" and reach serveLandingAsset() via the orbitra_lp
    // cookie the caller set — the same passthrough an inline local landing
    // uses. Any <base> the page shipped is stripped first.
    $html = preg_replace('/<base\s+[^>]*>/i', '', $html);
    if (preg_match('/<head[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
        $at = $m[0][1] + strlen($m[0][0]);
        $html = substr($html, 0, $at) . "\n" . '<base href="/">' . substr($html, $at);
    } else {
        $html = '<base href="/">' . "\n" . $html;
    }

    // The worker cannot be registered by its relative name here: with the root
    // base that is "/sw.js", the admin panel's own service worker file. Point
    // the registration at the landing's own script with an explicit root
    // scope; serveLandingAsset() allows the wide scope for sw.js responses.
    $html = str_replace(
        "navigator.serviceWorker.register('sw.js')",
        "navigator.serviceWorker.register('/lander/" . rawurlencode($slug) . "/sw.js', { scope: '/' })",
        $html
    );

    // Macros resolve from the click the caller just logged (passed in — a
    // setcookie() in this request is invisible to $_COOKIE). No cookie on a
    // prefetch-skipped visit means empty {subid}, so funnel beacons stay
    // silent — the same no-click semantics the lander route serves previews
    // with.
    $rootToken = '';
    if ($clickId !== '') {
        $rootSecret = 'orbitra_secret';
        try {
            $rootSecretRow = $pdo->query("SELECT value FROM settings WHERE key = 'postback_key' LIMIT 1")->fetchColumn();
            if (is_string($rootSecretRow) && $rootSecretRow !== '') {
                $rootSecret = $rootSecretRow;
            }
        } catch (\Throwable $e) {
            // A wrong key only rejects tokens, never accepts.
        }
        $rootToken = issueLpToken($clickId, $rootSecret);
    }
    $html = applyLandingMacros($html, $clickId, '', '', [], $rootToken);
    $html = orbitraInjectPopup(orbitraInjectLpTimer($html, $clickId), $clickId);

    // A direct domain has no stream, so the organic click carries no offer and
    // a plain /?_lp=1 would honestly answer "no offer attached". The binding's
    // offer (domains.pwa_offer_id) closes that gap: every lp link the macros
    // just rendered — token-signed and bare alike — gains an explicit
    // offer_id, which the /?_lp=1 handler already accepts as its first
    // resolution source (and attributes to the click on the way through).
    if ($offerId > 0) {
        $html = str_replace('/index.php?_lp=1', '/index.php?_lp=1&offer_id=' . $offerId, $html);
    }

    // VAPID public key for the in-app push subscription screen — a macro, never
    // baked into the statics, so a key rotation reaches this page too.
    $vapidPublic = '';
    try {
        $vapidRow = $pdo->query("SELECT value FROM settings WHERE key = 'vapid_public_key' LIMIT 1")->fetchColumn();
        if (is_string($vapidRow) && $vapidRow !== '') {
            $vapidPublic = $vapidRow;
        }
    } catch (\Throwable $e) {
        // Missing settings row is fine — the screen stays hidden.
    }
    $html = str_replace('{vapid_public}', $vapidPublic, $html);

    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo $html;
    exit;
}

/**
 * Resolve a root-bound local landing's on-disk content directory.
 *
 * Returns null when the binding is stale (landing deleted, archived, or not a
 * local bundle, or its directory is gone), so both the page router and the
 * cookie-less asset passthrough treat it identically to an unbound domain.
 */
function orbitraResolveRootLandingDir(PDO $pdo, int $landingId): ?string
{
    if ($landingId <= 0) {
        return null;
    }
    // One request asks up to twice (asset passthrough, then the page router),
    // and every request on a bound domain asks at least once: two queries each
    // time on the click path is a price not worth paying for a repeat answer.
    static $resolved = [];
    if (array_key_exists($landingId, $resolved)) {
        return $resolved[$landingId];
    }
    try {
        $stmt = $pdo->prepare("SELECT id, type, is_archived FROM landings WHERE id = ? LIMIT 1");
        $stmt->execute([$landingId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return $resolved[$landingId] = null;
    }
    if (!$row || ($row['type'] ?? '') !== 'local' || (int) ($row['is_archived'] ?? 0) === 1) {
        return $resolved[$landingId] = null;
    }
    $root = realpath(orbitraLandingContentDir(orbitraLandingDir($pdo, $landingId)));
    return $resolved[$landingId] = (($root !== false && is_dir($root)) ? $root : null);
}

/**
 * Serve a multi-page static site bound to a tracking domain's root
 * (domains.root_landing_id).
 *
 * Unlike /lander/<slug>/ and inline campaign pages, the browser URL already
 * matches the bundle's directory tree ("/", "/about.html", "/blog/post.html"),
 * so no <base href="/lander/..."> tag or root-relative path rewriting is
 * injected — relative links, root-relative paths, subfolder pages and #anchors
 * all resolve natively.
 *
 * Page views here are NOT logged as campaign clicks, matching /lander/<slug>/,
 * while macros ({subid}, {offer}, {lp_url}) still resolve when a click cookie
 * is present. PHP pages (index.php, name.php behind /name) run with PHP
 * landings on, after any HTML page of the same name, with $rawClick filled
 * from that same cookie — empty for a visitor who did not come via a click. X-Robots-Tag is NOT hardcoded here: the domain's own is_noindex
 * setting (emitted in the domain-overrides block) governs crawler indexing.
 *
 * Returns false without exiting when the binding is stale or when a path is
 * not found and $fallthroughOnMiss is true (e.g. domain has Catch 404 enabled).
 */
function orbitraServeRootLanding(PDO $pdo, int $landingId, string $uriPath, bool $fallthroughOnMiss = false): bool
{
    $root = orbitraResolveRootLandingDir($pdo, $landingId);
    if ($root === null) {
        return false;
    }

    $decoded = rawurldecode($uriPath);
    if (strpos($decoded, "\0") !== false) {
        http_response_code(400);
        header('Content-Type: text/plain; charset=utf-8');
        exit('400 Bad Request');
    }

    $rel = ltrim($decoded, '/');
    // Reject dotfiles and hidden directories (.git, .env, .htaccess, ..).
    if ($rel !== '' && preg_match('#(^|/)\.#', $rel)) {
        if ($fallthroughOnMiss) {
            return false;
        }
        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
        echo "<!doctype html><html><head><title>404 Not Found</title></head><body><h1>404 Not Found</h1></body></html>";
        exit;
    }

    $resolveHtml = static function (string $candidate) use ($root): ?string {
        $real = realpath($candidate);
        if ($real === false || !is_file($real)) {
            return null;
        }
        if (strpos($real, $root . DIRECTORY_SEPARATOR) !== 0) {
            return null;
        }
        if (!preg_match('/\.html?$/i', $real)) {
            return null;
        }
        return $real;
    };
    // PHP pages of the site (issue #28 follow-up): index.php as a directory
    // index and name.php behind the clean URL /name. Only after the HTML
    // candidates, so a bundle shipping both keeps serving its static page.
    // A literal /name.php URL never gets here — the web server's own PHP
    // location answers it, and the domain-root bridge only takes the
    // LeadForge handler names — so a site file cannot shadow a tracker script.
    $resolvePhp = static function (string $candidate) use ($root): ?string {
        $real = realpath($candidate);
        if ($real === false || !is_file($real) || strpos($real, $root . DIRECTORY_SEPARATOR) !== 0) {
            return null;
        }
        return strtolower(pathinfo($real, PATHINFO_EXTENSION)) === 'php' ? $real : null;
    };
    $resolveIndex = static function (string $dir) use ($resolveHtml, $resolvePhp): ?string {
        return $resolveHtml($dir . '/index.html') ?? $resolveHtml($dir . '/index.htm') ?? $resolvePhp($dir . '/index.php');
    };

    $file = null;
    if ($rel === '') {
        $file = $resolveIndex($root);
    } elseif (substr($rel, -1) === '/') {
        $file = $resolveIndex($root . '/' . rtrim($rel, '/'));
    } elseif (preg_match('/\.html?$/i', $rel)) {
        $file = $resolveHtml($root . '/' . $rel);
    } else {
        // Clean URLs: /about -> about.html, or /blog -> 301 /blog/ when blog/index.html exists
        // so relative asset links inside the subdirectory resolve against /blog/.
        $file = $resolveHtml($root . '/' . $rel . '.html')
            ?? $resolveHtml($root . '/' . $rel . '.htm')
            ?? $resolvePhp($root . '/' . $rel . '.php');
        if ($file === null) {
            $dirIndex = $resolveIndex($root . '/' . $rel);
            if ($dirIndex !== null) {
                $target = '/' . ltrim($uriPath, '/') . '/';
                $qs = (string) ($_SERVER['QUERY_STRING'] ?? '');
                if ($qs !== '') {
                    $target .= '?' . $qs;
                }
                header('Location: ' . $target, true, 301);
                exit;
            }
        }
    }

    $statusCode = 200;
    if ($file === null) {
        if ($fallthroughOnMiss) {
            return false;
        }
        $custom404 = $resolveHtml($root . '/404.html') ?? $resolveHtml($root . '/404.htm');
        if ($custom404 !== null) {
            $file = $custom404;
            $statusCode = 404;
        } else {
            http_response_code(404);
            header('Content-Type: text/html; charset=utf-8');
            echo "<!doctype html><html><head><title>404 Not Found</title></head><body><h1>404 Not Found</h1></body></html>";
            exit;
        }
    }

    $siteClickId = trim((string) ($_COOKIE['orbitra_click'] ?? ''));
    if ($siteClickId === '') {
        $siteClickId = trim((string) ($_COOKIE['orbitra_pwa_click'] ?? ''));
    }
    $siteToken = '';
    if ($siteClickId !== '') {
        $siteSecret = 'orbitra_secret';
        try {
            $siteSecretRow = $pdo->query("SELECT value FROM settings WHERE key = 'postback_key' LIMIT 1")->fetchColumn();
            if (is_string($siteSecretRow) && $siteSecretRow !== '') {
                $siteSecret = $siteSecretRow;
            }
        } catch (\Throwable $e) {
            // A wrong key only rejects tokens, never accepts.
        }
        $siteToken = issueLpToken($siteClickId, $siteSecret);
    }

    $isPhpPage = strtolower(pathinfo($file, PATHINFO_EXTENSION)) === 'php';
    if ($isPhpPage) {
        // A root site is not a campaign click, so the page sees the same
        // context its HTML macros get: the visitor's click cookie when there
        // is one (a visitor who came through a campaign), otherwise nothing —
        // $rawClick->get() answers null and {subid} / {offer} resolve empty.
        require_once __DIR__ . '/core/PhpLanding.php';
        if (!PhpLanding::enabled($pdo)) {
            http_response_code(503);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'This site is written in PHP, which is disabled on this tracker. '
                . 'Enable it in Settings -> General -> "Allow PHP landings" if you trust its code.';
            exit;
        }
        @set_time_limit(PhpLanding::timeout($pdo));
        $rawClick = new OrbitraRawClick($siteClickId === '' ? ['landing_id' => $landingId] : [
            'click_id' => $siteClickId,
            'subid' => $siteClickId,
            'landing_id' => $landingId,
            'offer' => '/index.php?_lp=1&_token=' . rawurlencode($siteToken),
        ]);
        // Isolated scope: the page must not overwrite this function's locals.
        $runPage = static function (string $__file, PDO $pdo, OrbitraRawClick $rawClick): string {
            ob_start();
            try {
                require $__file;
            } finally {
                $out = (string) ob_get_clean();
            }
            return $out;
        };
        $html = $runPage($file, $pdo, $rawClick);
        unset($runPage);
    } else {
        $html = (string) file_get_contents($file);
    }
    $html = applyLandingMacros($html, $siteClickId, '', '', [], $siteToken);
    $html = orbitraInjectPopup(orbitraInjectLpTimer($html, $siteClickId), $siteClickId);

    // Pin orbitra_lp to this landing (and drop any stale offer cookie) so
    // follow-up asset and order-bridge requests resolve against this site.
    // Cookie-less visitors still get assets through the domainRootLandingId
    // passthrough before the static-extension 404 guard.
    if (!headers_sent()) {
        $secure = orbitraIsHttps();
        $opts = ['expires' => time() + 86400, 'path' => '/', 'secure' => $secure, 'httponly' => false, 'samesite' => 'Lax'];
        setcookie('orbitra_lp', (string) $landingId, $opts);
        setcookie('orbitra_lo', '', ['expires' => time() - 3600, 'path' => '/']);
    }

    // A PHP page may have answered with its own status (a Location redirect)
    // or content type; only fill in what it left unset.
    $pageSetType = false;
    foreach ($isPhpPage ? headers_list() : [] as $sentHeader) {
        if (stripos($sentHeader, 'Content-Type:') === 0) {
            $pageSetType = true;
        }
    }
    if (!$isPhpPage || $statusCode !== 200 || in_array(http_response_code(), [200, false], true)) {
        http_response_code($statusCode);
    }
    if (!$pageSetType) {
        header('Content-Type: text/html; charset=utf-8');
    }
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo $html;
    exit;
}

/**
 * "After the click" streams pick the offer only on /?_lp=1, from the stream the
 * click came through. That stream normally comes from the clicks row, but some
 * clicks have none: a campaign test link, a stream with "Collect clicks" off,
 * stats switched off, a click still waiting in the spool. Before 2.4.5 every
 * one of those answered "no offer attached to this stream" while the same
 * setup on "Before the click" worked (its offer rides in orbitra_offer).
 * This cookie carries the stream id for them. It is signed and bound to the
 * click id, so it can neither be replayed onto another click nor edited to
 * point at another campaign's stream and read its offer URL.
 */
function orbitraLpStreamCookieValue(string $clickId, int $streamId, string $secret): string
{
    return $streamId . '.' . substr(hash_hmac('sha256', 'lp_stream|' . $clickId . '|' . $streamId, $secret), 0, 32);
}

/** @return int the stream id the signed cookie names for this click, 0 if absent or forged */
function orbitraLpStreamFromCookie(string $clickId, string $secret): int
{
    $raw = (string) ($_COOKIE['orbitra_lp_stream'] ?? '');
    if ($clickId === '' || preg_match('/^(\d{1,10})\.([a-f0-9]{32})$/', $raw, $m) !== 1) {
        return 0;
    }
    $streamId = (int) $m[1];
    return hash_equals(orbitraLpStreamCookieValue($clickId, $streamId, $secret), $raw) ? $streamId : 0;
}

/**
 * Picks the offer for a deferred ("after the click") stream from the same
 * weighted list the stream would have used on the first hop. $requireAfter
 * keeps a "Before the click" stream whose click simply has no offer from
 * getting one invented here; the signed cookie is only ever set for a
 * deferred stream, so that path does not need the check.
 */
function orbitraPickDeferredOffer(PDO $pdo, int $streamId, bool $requireAfter): int
{
    if ($streamId <= 0) {
        return 0;
    }
    try {
        $stmt = $pdo->prepare("SELECT schema_custom_json, offer_selection FROM streams WHERE id = ? LIMIT 1");
        $stmt->execute([$streamId]);
        $stream = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return 0;
    }
    if (!$stream || ($requireAfter && ($stream['offer_selection'] ?? 'before') !== 'after')) {
        return 0;
    }
    $schema = json_decode($stream['schema_custom_json'] ?? '{}', true);
    $schema = is_array($schema) ? $schema : [];
    $picked = orbitraRotatePick(orbitraApplyOfferCaps($pdo, is_array($schema['offers'] ?? null) ? $schema['offers'] : []), $schema, 'o', 'selectWeightedItem', $streamId);
    return ($picked && !empty($picked['id'])) ? (int) $picked['id'] : 0;
}

/**
 * Sign a click id so a landing on another domain can prove which click it came from.
 *
 * The landing→offer link (/?_lp=1) resolves the visitor's click from the
 * orbitra_click cookie. That works for a local landing, which is served from the
 * tracker's own domain, but a redirect landing lives somewhere else entirely and
 * never sees that cookie — so its offer link had no way to identify the click and
 * simply failed. The tracker therefore appends _subid and _token to a redirect
 * landing's URL, and accepts the token in place of the cookie.
 *
 * Signed rather than just passed along: without a signature anyone could hand the
 * tracker an arbitrary click id and attribute their traffic to someone else's click.
 */
function issueLpToken($clickId, $secret, $ttl = 86400)
{
    $payload = base64_encode(json_encode(['c' => $clickId, 'e' => time() + (int) $ttl]));
    $payload = rtrim(strtr($payload, '+/', '-_'), '=');
    $sig = substr(hash_hmac('sha256', $payload, $secret), 0, 32);
    return $payload . '.' . $sig;
}

/** @return string|null the click id, or null if the token is forged, malformed or expired */
function verifyLpToken($token, $secret)
{
    if (!is_string($token) || strpos($token, '.') === false) {
        return null;
    }
    [$payload, $sig] = explode('.', $token, 2);
    $expected = substr(hash_hmac('sha256', $payload, $secret), 0, 32);
    if (!hash_equals($expected, (string) $sig)) {
        return null;
    }
    $json = base64_decode(strtr($payload, '-_', '+/') . str_repeat('=', (4 - strlen($payload) % 4) % 4), true);
    $data = $json === false ? null : json_decode($json, true);
    if (!is_array($data) || empty($data['c']) || empty($data['e'])) {
        return null;
    }
    if ((int) $data['e'] < time()) {
        return null;
    }
    return (string) $data['c'];
}

/**
 * Substitute tracker macros in a local landing's HTML.
 *
 * Keitaro-compatible: a landing's buy button is written as
 *
 *     <a href="{offer}">Buy</a>
 *
 * and {offer} becomes the URL of the offer bound to this stream, with the click
 * id already in it. Without this the macro reached the browser verbatim and the
 * button led nowhere, which is the single most common thing to get wrong when
 * moving a landing over from Keitaro.
 *
 * Only the tracker's own macros are touched — never a blanket sweep of every
 * {...} in the page, or a landing using JS template literals, Vue or Angular
 * would be mangled. Anything not recognised is left exactly as it was.
 */
// === Local offers ===
// A local offer's uploaded archive lives in offers/<id>/ and is served inline
// at the moment the tracker would redirect to the offer — the same machinery
// local landings use (macros, PhpLanding, asset passthrough), one directory root.

/** Directory of a local offer's uploaded archive. */
function orbitraOfferDir($offerId)
{
    return __DIR__ . '/offers/' . (int) $offerId;
}

/**
 * Tell the PHP inside a local offer's bundle where that bundle lives.
 *
 * A local offer is served at the campaign's URL ("/pr6sxv41"), not at its own
 * directory, so nothing in $_SERVER tells a file in the bundle which URL prefix
 * its siblings are reachable under — __DIR__ answers that for the filesystem and
 * has no URL equivalent. These three constants are that equivalent, and a bundle
 * can use them while staying runnable on its own:
 *
 *     defined('ORBITRA_OFFER_URL') ? ORBITRA_OFFER_URL . 'order.php' : 'order.php'
 *
 * Defined once per request, before any bundle code runs. Outside Orbitra they are
 * simply undefined and the bundle keeps its relative paths.
 */
function orbitraDefineOfferContext(int $offerId, string $dir): void
{
    if (!defined('ORBITRA_OFFER_ID')) {
        define('ORBITRA_OFFER_ID', $offerId);
    }
    if (!defined('ORBITRA_OFFER_URL')) {
        define('ORBITRA_OFFER_URL', '/offers/' . $offerId . '/');
    }
    if (!defined('ORBITRA_OFFER_PATH')) {
        define('ORBITRA_OFFER_PATH', rtrim(strtr($dir, '\\', '/'), '/') . '/');
    }
}

/**
 * Point a served bundle's relative *.php form actions at the bundle's own URL.
 *
 * A local offer's page is printed at the campaign URL ("/pr6sxv41"), which has no
 * trailing segment, so the browser resolves the action LeadForge writes — a bare
 * "order.php" — against the domain root and posts the lead to /order.php. The
 * domain-root bridge does answer that, but only for a visitor whose bundle cookie
 * or Referer survived, and one network's sender is named api.php, which at the
 * root is the tracker's own admin API. Rewriting the action to
 * /offers/<id>/order.php puts the bundle's id in the URL itself, so the POST
 * needs neither cookie nor Referer and cannot collide with a tracker endpoint.
 *
 * Deliberately narrow. A <base> tag would do all of this in one line, but it also
 * turns every "#order" anchor into a navigation away from the campaign URL, and
 * those buttons are the whole interaction on a lead lander. So only form actions
 * are touched, only while they are relative, only when they point at a .php file,
 * and never when they climb out of the bundle with "..". An action that is
 * already absolute, external, or aimed at a static page is left exactly as it was.
 */
function orbitraAbsolutizeBundleActions($html, string $urlBase)
{
    if (!is_string($html) || $html === '' || stripos($html, '.php') === false) {
        return $html;
    }

    $resolve = static function ($value) use ($urlBase) {
        $trimmed = trim((string) $value);
        if ($trimmed === '' || $trimmed[0] === '/' || $trimmed[0] === '#' || $trimmed[0] === '?') {
            return null;
        }
        // A scheme ("https:", "mailto:", "javascript:"), a climb out of the
        // bundle, or a macro the tracker has not resolved: not ours to rewrite.
        if (strpos($trimmed, '..') !== false || strpos($trimmed, '{') !== false
            || preg_match('#^[A-Za-z][A-Za-z0-9+.-]*:#', $trimmed)) {
            return null;
        }
        $path = explode('?', explode('#', $trimmed, 2)[0], 2)[0];
        if (!preg_match('/\.php$/i', $path)) {
            return null;
        }
        return $urlBase . preg_replace('#^\./#', '', $trimmed);
    };

    // The action itself, plus the lock attribute LeadForge's validation layer
    // restores it from when a cloned sender script overwrites it.
    $html = preg_replace_callback(
        '/<form\b[^>]*>/i',
        static function (array $tag) use ($resolve) {
            return preg_replace_callback(
                '/\b(data-leadforge-action-lock|action)\s*=\s*(["\'])(.*?)\2/is',
                static function (array $attr) use ($resolve) {
                    $next = $resolve($attr[3]);
                    return $next === null ? $attr[0] : $attr[1] . '=' . $attr[2] . $next . $attr[2];
                },
                $tag[0]
            );
        },
        $html
    ) ?? $html;

    // Inline copies of the senders LeadForge pins ("currentRequestModify =
    // 'order.php'", "form.action = 'order.php'"). An external .js keeps its
    // relative path and keeps working through the domain-root bridge.
    return preg_replace_callback(
        '/((?:currentRequestModify|\.action)\s*=\s*)(["\'])(.*?)\2/is',
        static function (array $m) use ($resolve) {
            $next = $resolve($m[3]);
            return $next === null ? $m[0] : $m[1] . $m[2] . $next . $m[2];
        },
        $html
    ) ?? $html;
}

/**
 * Rewrite absolute asset paths to relative paths for correct base tag resolution.
 * Converts: href="/css/style.css" → href="./css/style.css"
 * Skips: External URLs (http://, https://, //), protocols (mailto:, tel:), anchors (#)
 *
 * @param string $html The HTML content
 * @return string HTML with rewritten asset paths
 */
function orbitraRewriteAssetPaths(string $html): string
{
    if ($html === '') {
        return $html;
    }

    // Patterns to skip (external URLs, protocols, anchors, macros)
    $shouldSkip = function($path) {
        if ($path === '' || $path[0] === '#' || $path[0] === '?') {
            return true;
        }
        // URLs with scheme (http:, javascript:, mailto:, tel:)
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $path)) {
            return true;
        }
        // Protocol-relative URLs, parent paths, macros
        if (strpos($path, '//') === 0 || strpos($path, '..') !== false || strpos($path, '{') !== false) {
            return true;
        }
        return false;
    };

    $rewrite = function($matches) use ($shouldSkip) {
        $value = $matches[2];
        if ($shouldSkip($value)) {
            return $matches[0];
        }
        // Convert /path to ./path
        if (strpos($value, '/') === 0) {
            return $matches[1] . '="./' . ltrim($value, '/') . '"' . $matches[3];
        }
        return $matches[0];
    };

    // Process href, src, poster, cite, background, data-src
    $html = preg_replace_callback(
        '/\s(href|src|poster|data-src|cite|background)\s*=\s*(["\'])([^\2]+?)\2/i',
        $rewrite,
        $html
    ) ?? $html;

    return $html;
}

/**
 * Inject a <base> tag into HTML to ensure relative paths resolve correctly.
 * Used for local offers and landings served inline at campaign URLs,
 * where the browser is at /campaignAlias but assets live at /offers/<id>/
 * or /lander/<slug>/. Without <base>, all relative assets 404 in Incognito.
 *
 * @param string $html The HTML content
 * @param string $baseUrl The base URL (e.g., "/offers/123/" or "/lander/my-landing/")
 * @return string HTML with injected <base> tag
 */
function orbitraInjectBaseTag(string $html, string $baseUrl): string
{
    if ($html === '') {
        return $html;
    }

    // Remove any existing <base> tag first to avoid conflicts.
    // Many landing pages have their own <base> pointing to their original domain,
    // which would break all relative paths. Ours must win.
    $html = preg_replace('/<base\s+[^>]*>/i', '', $html);

    $base = '<base href="' . htmlspecialchars($baseUrl, ENT_QUOTES) . '">';

    // Insert after <head> tag if present, otherwise prepend to HTML
    if (preg_match('/<head[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
        $at = $m[0][1] + strlen($m[0][0]);
        $html = substr($html, 0, $at) . "\n" . $base . substr($html, $at);
    } else {
        // No <head> tag found - prepend to HTML
        $html = $base . "\n" . $html;
    }

    // Inject anchor link polyfill to fix smooth scrolling with <base> tag
    // The <base> tag breaks anchor links (<a href="#form">) by making them
    // reload the page. This JavaScript polyfill restores smooth scrolling.
    $anchorPolyfill = '<script>document.addEventListener("DOMContentLoaded",function(){document.querySelectorAll(\'a[href^="#"]\').forEach(function(link){link.addEventListener("click",function(e){var t=this.getAttribute("href").substring(1),el=document.getElementById(t);if(el){e.preventDefault();el.scrollIntoView({behavior:"smooth"});if(history.pushState){history.pushState(null,null,"#"+t);}}});});});</script>';

    // Inject before closing </body> tag, or at end if no body tag
    if (preg_match('/<\/body>/i', $html)) {
        $html = preg_replace('/<\/body>/i', $anchorPolyfill . '</body>', $html);
    } else {
        $html = $html . $anchorPolyfill;
    }

    return $html;
}

/**
 * The landing dwell timer — the client half of /pixel.gif?action=lp.
 *
 * Every visitor gets a number, not only the ones who press the offer button:
 * that is the whole point. "Time since LP click" needs a click to exist, so a
 * landing nobody engages with reports nothing, and the operator cannot tell a
 * bad landing from bad traffic. This script heartbeats while the page is open
 * and flushes once more as it goes away.
 *
 * Rules it follows, and why:
 *   - only VISIBLE time accumulates. A tab left open in the background for an
 *     hour is not an hour of reading, and averages built from that are worse
 *     than no averages.
 *   - sendBeacon first. The last flush races the navigation to the offer; an
 *     Image() request that has not left the browser is cancelled by it (the
 *     PWA funnel already lost diagnostics that way).
 *   - heartbeats at 5/15/30/60s and then every minute, so a visitor who closes
 *     the tab, kills the browser or loses signal still leaves the last
 *     checkpoint behind. The endpoint keeps MAX(), so extra beacons are free.
 *   - scroll depth rides along: "3 seconds, 8 %" and "3 seconds, 100 %" are
 *     different verdicts on the same landing.
 *
 * @param string $clickId the click this page belongs to; empty → no script
 * @param string $base    tracker origin for landings hosted elsewhere ('' = same origin)
 */
function orbitraLpTimerScript($clickId, $base = '')
{
    $clickId = trim((string) $clickId);
    if ($clickId === '') {
        return '';
    }
    $js = "<script>(function(){var u=" . json_encode($base . '/pixel.gif', JSON_UNESCAPED_SLASHES)
        . ",k=" . json_encode($clickId, JSON_UNESCAPED_SLASHES) . ";"
        . "var ms=0,mark=Date.now(),off=document.hidden===true,depth=0,sent=-1,sentD=-1,pa=0,sentP=-1;"
        . "function acc(){var n=Date.now();if(!off){ms+=n-mark;}mark=n;}"
        . "function secs(){acc();return Math.round(ms/1000);}"
        . "function deep(){try{var d=document.documentElement,b=document.body||{},"
        . "h=Math.max(d.scrollHeight||0,b.scrollHeight||0,d.offsetHeight||0),"
        . "v=window.innerHeight||d.clientHeight||0,y=window.pageYOffset||d.scrollTop||0,"
        . "p=h>v?Math.round(((y+v)/h)*100):100;if(p>depth){depth=p<0?0:(p>100?100:p);}}catch(e){}}"
        // Pointer activity — the behavioural bot hint. One first mousemove,
        // touchstart or pointerdown flips pa to 1 and detaches all three
        // listeners: the signal costs nothing after that. Scroll and typing
        // deliberately do NOT count — scripts generate them far more easily
        // than they fake a pointer.
        . "function ptr(){pa=1;try{document.removeEventListener('mousemove',ptr);"
        . "document.removeEventListener('touchstart',ptr);"
        . "document.removeEventListener('pointerdown',ptr);}catch(e){}}"
        . "try{document.addEventListener('mousemove',ptr,{passive:true});"
        . "document.addEventListener('touchstart',ptr,{passive:true});"
        . "document.addEventListener('pointerdown',ptr,{passive:true});}catch(e){}"
        . "function send(){var t=secs();if(t<=sent&&depth<=sentD&&pa===sentP){return;}if(t<sent){t=sent;}sent=t;sentD=depth;sentP=pa;"
        . "var q=u+'?action=lp&subid='+encodeURIComponent(k)+'&t='+t+'&s='+depth+'&pa='+pa+'&_='+Date.now();"
        . "try{if(navigator.sendBeacon&&navigator.sendBeacon(q)){return;}}catch(e){}"
        . "try{if(window.fetch){fetch(q,{keepalive:true,mode:'no-cors'}).catch(function(){});return;}}catch(e){}"
        . "var i=new Image();i.src=q;}"
        . "document.addEventListener('visibilitychange',function(){acc();off=document.hidden===true;"
        . "mark=Date.now();if(off){deep();send();}});"
        . "window.addEventListener('pagehide',function(){deep();send();});"
        . "window.addEventListener('beforeunload',function(){deep();send();});"
        . "try{window.addEventListener('scroll',deep,{passive:true});}catch(e){window.addEventListener('scroll',deep);}"
        . "deep();"
        . "var steps=[5,15,30,60],i=0;(function next(){var prev=i>0?steps[i-1]:0;"
        . "var wait=i<steps.length?(steps[i]-prev):60;setTimeout(function(){i++;deep();send();next();},wait*1000);})();"
        . "})();</script>";
    return $js;
}

/** Append the dwell timer to a landing body (no-op without a click). */
function orbitraInjectLpTimer($html, $clickId)
{
    if (is_string($html) && $html !== '' && isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO
        && function_exists('orbitraInjectMetaMatching')) {
        $html = orbitraInjectMetaMatching($html, $GLOBALS['pdo'], (string) $clickId);
    }
    $script = orbitraLpTimerScript($clickId);
    if ($script === '' || !is_string($html) || $html === '') {
        return $html;
    }
    if (preg_match('/<\/body>/i', $html)) {
        $html = preg_replace('/<\/body>/i', $script . '</body>', $html, 1);
    } else {
        $html = $html . $script;
    }
    // Session recording rides every place the dwell timer is injected; it is a
    // no-op unless the landing records and this click was sampled. The browser
    // check collector likewise — a no-op when the mode is off or the cloak
    // step already checked this visit.
    return orbitraInjectBrowserCheck(orbitraInjectReplay($html, $clickId), $clickId);
}

/**
 * Conversion popup injection — the popup twin of the LP timer above. Same
 * insertion point (before </body>), same guard style, but everything the
 * client needs rides one script tag: core/PopupConfig.php decides whether
 * THIS click gets a popup at all (bot / safe page / campaign override /
 * global switch), and the signed offer transition is minted here with the
 * same secret and verifier the /?_lp=1 handler uses.
 */
function orbitraInjectPopup($html, $clickId)
{
    if (!is_string($html) || $html === '' || !isset($GLOBALS['pdo']) || !($GLOBALS['pdo'] instanceof PDO)) {
        return $html;
    }
    $clickId = trim((string) $clickId);
    if ($clickId === '') {
        return $html;
    }
    $payload = orbitraPopupPayloadForClick($GLOBALS['pdo'], $clickId);
    if ($payload === null) {
        return $html;
    }
    // The button target: the same signed landing→offer transition {offer}
    // resolves to, so a popup press completes the funnel like any CTA.
    $ppSecret = 'orbitra_secret';
    try {
        $ppSecretRow = $GLOBALS['pdo']->query("SELECT value FROM settings WHERE key = 'postback_key' LIMIT 1")->fetchColumn();
        if (is_string($ppSecretRow) && $ppSecretRow !== '') {
            $ppSecret = $ppSecretRow;
        }
    } catch (\Throwable $e) {
        // Same fallback contract as the /?_lp=1 handler: the constant only
        // rejects tokens, never accepts forged ones.
    }
    $payload['offer'] = '/index.php?_lp=1&_token=' . urlencode(issueLpToken($clickId, $ppSecret));
    $payload['endpoint'] = '/pixel.gif';
    $script = orbitraPopupScriptTag($payload, '/popup.js');
    if ($script === '') {
        return $html;
    }
    if (preg_match('/<\/body>/i', $html)) {
        return preg_replace('/<\/body>/i', $script . '</body>', $html, 1);
    }
    return $html . $script;
}

function orbitraOfferIsLocal(PDO $pdo, $offerId): bool
{
    static $cache = [];
    $offerId = (int) $offerId;
    if ($offerId <= 0) {
        return false;
    }
    if (!isset($cache[$offerId])) {
        try {
            $stmt = $pdo->prepare("SELECT is_local FROM offers WHERE id = ? LIMIT 1");
            $stmt->execute([$offerId]);
            $cache[$offerId] = ((int) ($stmt->fetchColumn() ?? 0)) === 1;
        } catch (\Throwable $e) {
            $cache[$offerId] = false;
        }
    }
    return $cache[$offerId];
}

/**
 * Session-recording injection for local offers — the one thing orbitraServeLocalOffer
 * adds on top of macro/base-tag processing.
 *
 * Landings and organic sites get the recorder through orbitraInjectLpTimer(); a local
 * offer deliberately takes ONLY the recorder, not that whole stack:
 *   - the LP dwell timer would overwrite lp_seconds/lp_scroll with offer-page dwell
 *     and change every landing's engagement numbers on its own;
 *   - conversion popups are a landing tool — an overlay over an offer's order form
 *     is a conversion risk, not a feature.
 *
 * A click that came through a landing arms via that landing's recording switch (or
 * the campaign's when the landing was never configured); a direct-to-offer click
 * arms via the campaign switch alone. Being the same click id, the offer page
 * continues the landing's recording — the player shows the hop, and heatmap points
 * arrive with the offer's own path so the page selector keeps them apart.
 */
function orbitraInjectReplayForLocalOffer($html, PDO $pdo, string $clickId)
{
    if (!is_string($html) || $html === '' || stripos($html, 'data-orbitra-replay') !== false) {
        return $html;
    }
    $payload = orbitraReplayArm($pdo, $clickId);
    if ($payload === null) {
        return $html;
    }
    $payload['endpoint'] = '/pixel.gif';
    $script = orbitraReplayScriptTag($payload, '/replay.js');
    if ($script === '') {
        return $html;
    }
    if (preg_match('/<\/body>/i', $html)) {
        return preg_replace('/<\/body>/i', $script . '</body>', $html, 1);
    }
    return $html . $script;
}

/** Serve a local offer's index page; false when the caller should keep redirecting. */
function orbitraServeLocalOffer(PDO $pdo, $offerId, $clickId, array $clickParams, array $settings): bool
{
    $offerId = (int) $offerId;
    if ($offerId <= 0 || !orbitraOfferIsLocal($pdo, $offerId)) {
        return false;
    }
    $dir = orbitraOfferDir($offerId);
    if (!is_dir($dir)) {
        return false;
    }
    // Same nested-folder/statcache resolution as landings.
    $dir = orbitraLandingContentDir($dir);

    // Assets of this page resolve against the offer's directory; the landing
    // cookie must go, or the landing the visitor came from would answer instead.
    if (!headers_sent()) {
        $secure = orbitraIsHttps();
        $opts = ['expires' => time() + 86400, 'path' => '/', 'secure' => $secure, 'httponly' => false, 'samesite' => 'Lax'];
        setcookie('orbitra_lo', (string) $offerId, $opts);
        setcookie('orbitra_click', (string) $clickId, $opts);
        setcookie('orbitra_subid', (string) $clickId, $opts);
        setcookie('subid', (string) $clickId, $opts);
        setcookie('orbitra_lp', '', ['expires' => time() - 3600, 'path' => '/']);
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['orbitra_lo'] = (string) $offerId;
        $_SESSION['orbitra_click'] = (string) $clickId;
        $_SESSION['orbitra_subid'] = (string) $clickId;
        $_SESSION['subid'] = (string) $clickId;
    }

    if (file_exists($dir . '/index.php')) {
        require_once __DIR__ . '/core/PhpLanding.php';
        if (!PhpLanding::enabled($pdo)) {
            http_response_code(503);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'This offer is written in PHP, which is disabled on this tracker. '
                . 'Enable it in Settings -> General -> "Allow PHP landings" if you trust its code.';
            exit;
        }
        @set_time_limit(PhpLanding::timeout($pdo));
        orbitraDefineOfferContext($offerId, $dir);
        $rawClick = new OrbitraRawClick(array_merge(
            $clickParams,
            [
                'click_id' => $clickId,
                'subid' => $clickId,
                'offer_id' => $offerId,
            ]
        ));
        ob_start();
        require $dir . '/index.php';
        $content = ob_get_clean();
        $processed = orbitraAbsolutizeBundleActions(
            applyLandingMacros(
                $content,
                $clickId,
                $offerId,
                '',
                $clickParams,
                issueLpToken($clickId, $settings['postback_key'] ?? 'orbitra_secret')
            ),
            '/offers/' . $offerId . '/'
        );
        // Text A/B tests of this offer's page: swap the tested text for this
        // visit's variant (core/TextTests.php). Never touches the offer's files.
        require_once __DIR__ . '/core/TextTests.php';
        $processed = orbitraApplyOfferTextTests($pdo, $processed, $offerId, $clickId);
        echo orbitraInjectReplayForLocalOffer(orbitraInjectMetaMatching(orbitraInjectBaseTag(orbitraRewriteAssetPaths($processed), '/offers/' . $offerId . '/'), $pdo, (string) $clickId), $pdo, (string) $clickId);
        exit;
    }

    if (file_exists($dir . '/index.html')) {
        $processed = orbitraAbsolutizeBundleActions(
            applyLandingMacros(
                file_get_contents($dir . '/index.html'),
                $clickId,
                $offerId,
                '',
                $clickParams,
                issueLpToken($clickId, $settings['postback_key'] ?? 'orbitra_secret')
            ),
            '/offers/' . $offerId . '/'
        );
        // Text A/B tests of this offer's page: swap the tested text for this
        // visit's variant (core/TextTests.php). Never touches the offer's files.
        require_once __DIR__ . '/core/TextTests.php';
        $processed = orbitraApplyOfferTextTests($pdo, $processed, $offerId, $clickId);
        echo orbitraInjectReplayForLocalOffer(orbitraInjectMetaMatching(orbitraInjectBaseTag(orbitraRewriteAssetPaths($processed), '/offers/' . $offerId . '/'), $pdo, (string) $clickId), $pdo, (string) $clickId);
        exit;
    }

    // An archive without an index is not servable — let the caller decide.
    return false;
}

/**
 * A local offer's own address, /offers/<id>/ — the offer twin of /lander/<slug>/.
 * Cloaked streams that use a local offer as their Safe Page send bots here from
 * click.php and the Click API, which cannot serve the archive themselves. Same
 * rules as the lander route: not a click, nothing logged, the PHP index is not
 * executed as the page (no click context here) — but any .php requested by
 * name runs via orbitraRunBundlePhp(), the LeadForge handlers included. The orbitra_lo cookie is set
 * while serving, so the page's relative assets and the LeadForge order.php
 * bridge keep resolving for a visitor standing on this URL.
 */
function orbitraServeOfferPath(PDO $pdo, int $offerId, string $rest): void
{
    $notFound = function () {
        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
        echo "<!doctype html><html><head><title>404 Not Found</title></head><body><h1>404 Not Found</h1></body></html>";
        exit;
    };

    if ($offerId <= 0) {
        $notFound();
    }
    try {
        $stmt = $pdo->prepare("SELECT is_local, state FROM offers WHERE id = ? LIMIT 1");
        $stmt->execute([$offerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        $row = null;
    }
    if (!$row || (int) ($row['is_local'] ?? 0) !== 1 || ($row['state'] ?? '') === 'archived') {
        $notFound();
    }

    $root = realpath(orbitraLandingContentDir(orbitraOfferDir($offerId)));
    if ($root === false) {
        $notFound();
    }

    $rest = trim(rawurldecode($rest), '/');
    if ($rest === '') {
        $rest = 'index.html';
    }

    // Same .php handling as /lander/<slug>/: a LeadForge form on this page
    // posts to a relative order.php the <base> below resolves to
    // /offers/<id>/order.php, the handler's relative "Location: success.php"
    // resolves back here too, and a hand-written step2.php opens the same way.
    // The id in the URL names the offer, so a cookie-less browser is covered.
    if (preg_match('/\.php$/i', $rest)) {
        orbitraRunBundlePhp($pdo, $root, $rest, ['offer_id' => $offerId], $notFound, $offerId);
    }

    // Anything that is not a page goes through the same extension whitelist
    // and path containment the click flow uses. serveOfferAsset() exits when
    // it serves and simply returns when it will not.
    if (!preg_match('/\.html?$/i', $rest)) {
        serveOfferAsset($offerId, '/' . $rest);
        $notFound();
    }

    $file = realpath($root . '/' . $rest);
    if ($file === false || !is_file($file) || strpos($file, $root . DIRECTORY_SEPARATOR) !== 0) {
        if ($rest === 'index.html' && is_file($root . '/index.php')) {
            http_response_code(503);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'This offer page is written in PHP. A PHP page runs only inside a real click, '
                . 'where the tracker can give it the click context, so it cannot be previewed here.';
            exit;
        }
        $notFound();
    }

    $html = (string) file_get_contents($file);

    // Same <base> the lander route injects: relative paths must resolve inside
    // the offer's folder, and /offers/<id>/... is exactly what this route answers.
    $base = '<base href="/offers/' . $offerId . '/">';
    if (preg_match('/<head[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
        $at = $m[0][1] + strlen($m[0][0]);
        $html = substr($html, 0, $at) . "\n" . $base . substr($html, $at);
    } else {
        $html = $base . "\n" . $html;
    }

    // No stream picked an offer for this view, so the macro resolves to the same
    // entry point a hand-written landing uses.
    $html = str_replace('{offer}', '/?_lp=1', $html);

    // The click's browser pixels on the offer's sub-pages too; a thank-you page
    // fires Lead on load (core/BrowserPixels.php). ?subid= is what LeadForge
    // and most handlers append when they redirect to the thank-you page.
    $opClick = (string) ($_GET['subid'] ?? '');
    if (preg_match('/^[A-Za-z0-9_.-]{6,80}$/', $opClick) !== 1) {
        $opClick = trim((string) ($_COOKIE['orbitra_click'] ?? $_COOKIE['orbitra_subid'] ?? ''));
    }
    if ($opClick !== '') {
        $html = orbitraInjectBrowserPixels($html, $pdo, $opClick, orbitraBrowserPixelIsThankYouPage($rest));
    }

    if (!headers_sent()) {
        $secure = orbitraIsHttps();
        $opts = ['expires' => time() + 86400, 'path' => '/', 'secure' => $secure, 'httponly' => false, 'samesite' => 'Lax'];
        setcookie('orbitra_lo', (string) $offerId, $opts);
        setcookie('orbitra_lp', '', ['expires' => time() - 3600, 'path' => '/']);
    }

    header('Content-Type: text/html; charset=utf-8');
    echo $html;
    exit;
}

/** Asset passthrough for a local offer's directory (mirror of serveLandingAsset). */
function serveOfferAsset($offerId, $uriPath)
{
    serveLandingAsset((int) $offerId, $uriPath, orbitraOfferDir($offerId));
}

function applyLandingMacros($html, $clickId, $offerId, $offerUrl, array $clickParams = [], $lpToken = '')
{
    if (!is_string($html) || $html === '' || strpos($html, '{') === false) {
        return $html;
    }

    $macros = [
        '{clickid}' => (string) $clickId,
        '{subid}' => (string) $clickId,
        '{click_id}' => (string) $clickId,
        '{sub_id}' => (string) $clickId,
        '{sub1}' => (string) $clickId,
        '{subid1}' => (string) $clickId,
        '{data1}' => (string) $clickId,
        '{external_id}' => (string) $clickId,
        '{{clickid}}' => (string) $clickId,
        '{{subid}}' => (string) $clickId,
        '{{click_id}}' => (string) $clickId,
        '{{sub_id}}' => (string) $clickId,
        '{{sub1}}' => (string) $clickId,
        '{{subid1}}' => (string) $clickId,
        '{{data1}}' => (string) $clickId,
        // Consumed by the JS adapter; harmless on a landing that doesn't use it.
        '{token}' => (string) $lpToken,
        '{{token}}' => (string) $lpToken,
        '{offer_id}' => (string) ($offerId ?: ''),
        '{{offer_id}}' => (string) ($offerId ?: ''),
        // Not url-encoded: this lands in an href, so it has to stay a usable URL.
        // {offer} is the signed landing→offer transition (Keitaro parity): the
        // click passes through /?_lp=1, which completes the funnel (offer_at)
        // and accepts appended sub_id_N / offer_id params. Appending anything
        // to the advertiser's direct URL (the pre-1.6.14 behaviour) silently
        // skipped both.
        '{offer}' => (string) $lpToken !== '' ? '/index.php?_lp=1&_token=' . urlencode((string) $lpToken) : '/index.php?_lp=1',
        '{{offer}}' => (string) $lpToken !== '' ? '/index.php?_lp=1&_token=' . urlencode((string) $lpToken) : '/index.php?_lp=1',
        // LP→offer transition with the signed token bound to THIS click — the
        // macro PWA landings use for their CTAs and redirect timers. Routed
        // through /index.php (not /) so SPA-fallback vhosts cannot eat the
        // transition; an empty token resolves to the plain /index.php?_lp=1,
        // whose cookie fallback still resolves a real visitor's click.
        '{lp_url}' => (string) $lpToken !== '' ? '/index.php?_lp=1&_token=' . urlencode((string) $lpToken) : '/index.php?_lp=1',
        '{{lp_url}}' => (string) $lpToken !== '' ? '/index.php?_lp=1&_token=' . urlencode((string) $lpToken) : '/index.php?_lp=1',
    ];

    foreach ($clickParams as $key => $val) {
        if (is_scalar($val)) {
            $escaped = htmlspecialchars((string) $val, ENT_QUOTES, 'UTF-8');
            $macros['{' . $key . '}'] = $escaped;
            $macros['{{' . $key . '}}'] = $escaped;
        }
    }

    return str_replace(array_keys($macros), array_values($macros), $html);
}

function normalizeLanguageCode($value)
{
    if (!is_string($value)) {
        return 'Unknown';
    }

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

function extractLanguageCodes($headerValue)
{
    if (!is_string($headerValue)) {
        return [];
    }

    $result = [];
    foreach (explode(',', $headerValue) as $rawPart) {
        $normalized = normalizeLanguageCode($rawPart);
        if ($normalized === 'Unknown') {
            continue;
        }
        if (!in_array($normalized, $result, true)) {
            $result[] = $normalized;
        }
    }
    return $result;
}

function detectAcceptLanguageRaw()
{
    if (!isset($_SERVER['HTTP_ACCEPT_LANGUAGE'])) {
        return '';
    }
    return trim((string) $_SERVER['HTTP_ACCEPT_LANGUAGE']);
}

function generateChallengeToken($campaignId, $alias, $secret) {
    $payload = json_encode(['cid' => $campaignId, 'alias' => $alias, 'ts' => time()]);
    $encoded = base64_encode($payload);
    $sig = hash_hmac('sha256', $encoded, $secret);
    return [$encoded, $sig];
}

function validateChallengeToken($ct, $cs, $secret, $campaignId) {
    if (empty($ct) || empty($cs)) return false;
    $expectedSig = hash_hmac('sha256', $ct, $secret);
    if (!hash_equals($expectedSig, $cs)) return false;
    $payload = json_decode(base64_decode($ct), true);
    if (!is_array($payload)) return false;
    // TTL: 15 minutes
    if (!isset($payload['ts']) || (time() - $payload['ts']) > 900) return false;
    // Campaign match
    if (!isset($payload['cid']) || (int)$payload['cid'] !== (int)$campaignId) return false;
    return true;
}

// --- Cloaking: JS execution step --------------------------------------------
//
// The ASN/UA layers in CloakDetector are passive — they only see the request. A
// moderator driving a real residential connection with a normal browser string
// passes them. This step adds an active check: serve the SAFE page to everyone
// first, require JavaScript to execute, and only then send the visitor to the
// money page. Explicit browser automation remains blocked through webdriver.
//
// Anything that does not execute JavaScript (curl, most crawlers, naive scrapers)
// simply keeps looking at the white page. Opt-in — off unless js_challenge is set,
// because it costs every real visitor one extra round trip.



/**
 * Render the safe page plus the silent probe. $safeHtml is shown as-is; the probe
 * navigates to $nextUrl when JavaScript runs in a non-WebDriver browser.
 */
function renderCloakJsChallenge($safeHtml, $nextUrl, $webdriverUrl, $collectBrowserSignals = false)
{
    // Browser check (core/BrowserCheck.php): the collector is inlined and its
    // signals ride the next URL as `_ocb`, so the server can judge them before
    // the money page. Empty when the mode is off or the stream opted out.
    $bcCollector = $collectBrowserSignals && function_exists('orbitraBcCollectorSource') ? orbitraBcCollectorSource() : '';
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
    $jsNext = json_encode($nextUrl, $jsonFlags) ?: '""';
    $jsWebdriver = json_encode($webdriverUrl, $jsonFlags) ?: '""';

    ob_start();
    if ($bcCollector !== '') {
        echo '<script>' . $bcCollector . '</script>';
    }
    ?>
<script>
(function () {
    // Browser-check signals for the next request (see renderCloakJsChallenge).
    function withSignals(u) {
        try {
            if (window.OrbitraBC) {
                var s = window.OrbitraBC.encode();
                if (s) return u + (u.indexOf('?') >= 0 ? '&' : '?') + '_ocb=' + s;
            }
        } catch (e) { /* the check simply sees nothing */ }
        return u;
    }
    try {
        // webdriver is an explicit automation signal. Privacy settings, empty
        // plugin lists, canvas restrictions and background tabs are not: all of
        // those occur in legitimate browsers and caused residential false positives.
        if (navigator.webdriver === true) {
            window.location.replace(<?php echo $jsWebdriver; ?>);
            return;
        }

        // A small timer proves that JavaScript ran without relying on rAF, which is
        // commonly paused for background tabs and embedded/in-app browsers.
        setTimeout(function () {
            window.location.replace(withSignals(<?php echo $jsNext; ?>));
        }, 60);
    } catch (e) {
        // Any exception: stay on the safe page.
    }
})();
</script>
<?php
    $probeScript = (string) ob_get_clean();
    if (preg_match('/<\/body\s*>/i', (string) $safeHtml)) {
        echo preg_replace_callback(
            '/<\/body\s*>/i',
            static fn($match) => $probeScript . $match[0],
            (string) $safeHtml,
            1
        );
        return;
    }
    echo (string) $safeHtml . $probeScript;
}

// logCloakEvent() lives in core/click_logger.php now (guarded there with
// function_exists): core/click_api.php calls it on its router entry, where
// index.php's own definitions are never loaded.

function renderChallengePage($campaign, $settings, $ct, $cs, $queryString) {
    $challengeType = $campaign['challenge_type'] ?? 'none';
    $campaignAlias = htmlspecialchars($campaign['alias'] ?? '');
    $siteKeyV2 = htmlspecialchars($settings['recaptcha_v2_site_key'] ?? '');
    $siteKeyV3 = htmlspecialchars($settings['recaptcha_v3_site_key'] ?? '');
    $siteKeyTurnstile = htmlspecialchars($settings['turnstile_site_key'] ?? '');
    $thresholdV3 = (float)($settings['recaptcha_v3_threshold'] ?? 0.5);
    $customCode = $campaign['challenge_custom_code'] ?? '';
    $ctEnc = htmlspecialchars($ct);
    $csEnc = htmlspecialchars($cs);
    // Pass original query params (except challenge fields) so they survive the POST
    $qs = htmlspecialchars($queryString);

    header('Content-Type: text/html; charset=utf-8');
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Please verify</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f5f7fa;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif}
.card{background:#fff;border-radius:12px;padding:40px 32px;box-shadow:0 4px 24px rgba(0,0,0,.08);max-width:400px;width:90%;text-align:center}
.icon{font-size:48px;margin-bottom:16px}
h2{font-size:20px;font-weight:600;color:#1a1a2e;margin-bottom:8px}
p{color:#6b7280;font-size:14px;line-height:1.5;margin-bottom:24px}
.btn{display:inline-block;background:#4f46e5;color:#fff;border:none;border-radius:8px;padding:12px 28px;font-size:15px;font-weight:600;cursor:pointer;width:100%}
.btn:hover{background:#4338ca}
.recaptcha-wrap{display:flex;justify-content:center;margin-bottom:16px}
</style>
</head>
<body>
<div class="card">
  <div class="icon">🛡️</div>
  <h2>Quick verification</h2>
  <p>Please confirm you're human to continue.</p>
  <form method="POST" action="?<?php echo $qs; ?>" id="challenge-form">
    <input type="hidden" name="_ct" value="<?php echo $ctEnc; ?>">
    <input type="hidden" name="_cs" value="<?php echo $csEnc; ?>">
    <?php if ($challengeType === 'recaptcha_v2' && $siteKeyV2): ?>
    <div class="recaptcha-wrap">
      <div class="g-recaptcha" data-sitekey="<?php echo $siteKeyV2; ?>"></div>
    </div>
    <button type="submit" class="btn">Continue &rarr;</button>
    <?php elseif ($challengeType === 'recaptcha_v3' && $siteKeyV3): ?>
    <button type="submit" class="btn" id="submit-btn">Continue &rarr;</button>
    <input type="hidden" name="g-recaptcha-response" id="g-recaptcha-response">
    <?php elseif ($challengeType === 'turnstile' && $siteKeyTurnstile): ?>
    <div class="recaptcha-wrap">
      <div class="cf-turnstile" data-sitekey="<?php echo $siteKeyTurnstile; ?>" data-callback="onTurnstileSuccess"></div>
    </div>
    <button type="submit" class="btn" id="submit-btn" style="display:none">Continue &rarr;</button>
    <?php elseif ($challengeType === 'custom' && $customCode): ?>
    <?php echo $customCode; ?>
    <?php else: ?>
    <button type="submit" class="btn">Continue &rarr;</button>
    <?php endif; ?>
  </form>
</div>
<?php if ($challengeType === 'recaptcha_v2' && $siteKeyV2): ?>
<script src="https://www.google.com/recaptcha/api.js" async defer></script>
<?php elseif ($challengeType === 'recaptcha_v3' && $siteKeyV3): ?>
<script src="https://www.google.com/recaptcha/api.js?render=<?php echo $siteKeyV3; ?>"></script>
<script>
grecaptcha.ready(function(){
  document.getElementById('submit-btn').addEventListener('click', function(e){
    e.preventDefault();
    grecaptcha.execute('<?php echo $siteKeyV3; ?>', {action:'verify'}).then(function(token){
      document.getElementById('g-recaptcha-response').value = token;
      document.getElementById('challenge-form').submit();
    });
  });
});
</script>
<?php elseif ($challengeType === 'turnstile' && $siteKeyTurnstile): ?>
<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
<script>
function onTurnstileSuccess(token) {
  document.getElementById('challenge-form').submit();
}
setTimeout(function(){
  var btn = document.getElementById('submit-btn');
  if(btn) btn.style.display = 'inline-block';
}, 2500);
</script>
<?php endif; ?>
</body>
</html>
<?php
    exit;
}

function verifyChallengeResponse($challengeType, $settings, $postData) {
    if ($challengeType === 'recaptcha_v2') {
        $secretKey = $settings['recaptcha_v2_secret_key'] ?? '';
        $response = $postData['g-recaptcha-response'] ?? '';
        if (empty($secretKey) || empty($response)) return false;
        $ch = curl_init('https://www.google.com/recaptcha/api/siteverify');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query(['secret' => $secretKey, 'response' => $response]));
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        $result = curl_exec($ch);
        if (!$result) return false;
        $data = json_decode($result, true);
        return !empty($data['success']);
    } elseif ($challengeType === 'recaptcha_v3') {
        $secretKey = $settings['recaptcha_v3_secret_key'] ?? '';
        $response = $postData['g-recaptcha-response'] ?? '';
        $threshold = (float)($settings['recaptcha_v3_threshold'] ?? 0.5);
        if (empty($secretKey) || empty($response)) return false;
        $ch = curl_init('https://www.google.com/recaptcha/api/siteverify');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query(['secret' => $secretKey, 'response' => $response]));
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        $result = curl_exec($ch);
        if (!$result) return false;
        $data = json_decode($result, true);
        return !empty($data['success']) && ($data['score'] ?? 0) >= $threshold;
    } elseif ($challengeType === 'turnstile') {
        $secretKey = $settings['turnstile_secret_key'] ?? '';
        $response = $postData['cf-turnstile-response'] ?? '';
        if (empty($secretKey) || empty($response)) return false;
        $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
            'secret' => $secretKey,
            'response' => $response,
            'remoteip' => $_SERVER['REMOTE_ADDR'] ?? ''
        ]));
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        $result = curl_exec($ch);
        if (!$result) return false;
        $data = json_decode($result, true);
        return !empty($data['success']);
    } elseif ($challengeType === 'custom') {
        // Custom challenge: trust a hidden field _challenge_ok=1 submitted by user's own code
        return !empty($postData['_challenge_ok']);
    }
    return true; // no challenge type
}

// ТЗ 1.9.8: one generator for every entry point — see core/click_logger.php
// (UUIDv7, time-ordered: inserts append to the PK index right edge).
function generateUuid()
{
    return orbitraGenerateClickId();
}

// Маршрутизация:
// 1) campaign query param: site.com/r/my-camp
// 2) alias from root path: site.com/my-camp
// 3) direct campaign_id от паркованного домена: явный ?campaign_id= либо
//    index_campaign_id домена (корень / и catch_404-пути)
//
// Heal double-"?" query strings (Facebook Ads URL parameters with a leading
// "?", cloakers concatenating onto a URL that already had one) BEFORE any
// routing key is read: the first query pair is what a double "?" corrupts, so
// healing later would recover params for a click the router already rejected.
// No-op for normal traffic — a valid query string contains no literal '?'.
require_once __DIR__ . '/core/ClickParams.php';
orbitraHealQueryString($_GET, $_SERVER['QUERY_STRING'] ?? '');

$alias = $_GET['campaign'] ?? '';
$directCampaignId = $_GET['campaign_id'] ?? null;
$fallbackCampaignId = $_GET['fallback_campaign_id'] ?? null;
$requestHost = $_SERVER['HTTP_HOST'] ?? '';

// === DOMAIN OVERRIDES & SECURITY ===
if ($requestHost) {
    // Look up the domain settings (fall back to legacy columns if a DB has not
    // yet run migrations 90 and 91 during an in-flight upgrade).
    try {
        $stmt = $pdo->prepare("SELECT is_noindex, https_only, index_campaign_id, catch_404, pwa_landing_id, pwa_offer_id, pwa_root, root_landing_id, status FROM domains WHERE name = ? LIMIT 1");
        $stmt->execute([explode(':', $requestHost)[0]]); // Strip port if present
        $domainInfo = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        $stmt = $pdo->prepare("SELECT is_noindex, https_only, index_campaign_id, catch_404, pwa_landing_id, pwa_offer_id, status FROM domains WHERE name = ? LIMIT 1");
        $stmt->execute([explode(':', $requestHost)[0]]);
        $domainInfo = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    // A manually disabled domain serves nothing: 404 the whole host before any
    // routing, tracking included. router.php gives the same verdict on the dev
    // server; in production this file IS the router nginx hands every unknown
    // path to, so the verdict has to live here too.
    if ($domainInfo && strtolower((string) ($domainInfo['status'] ?? 'OK')) === 'disabled') {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        exit('404 Not Found');
    }

    if ($domainInfo) {
        // Enforce HTTPS
        if (!empty($domainInfo['https_only'])) {
            $isSecure = orbitraIsHttps();
            if (!$isSecure) {
                // Determine the requested URL to reconstruct the HTTPS equivalent
                $redirectUrl = 'https://' . $requestHost . $_SERVER['REQUEST_URI'];
                header('HTTP/1.1 301 Moved Permanently');
                header('Location: ' . $redirectUrl);
                exit;
            }
        }

        // Enforce Noindex (Bot Blocking)
        if (!empty($domainInfo['is_noindex'])) {
            header('X-Robots-Tag: noindex, nofollow');

            // Intercept robots.txt directly
            $uriPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
            if ($uriPath === '/robots.txt') {
                header('Content-Type: text/plain');
                echo "User-agent: *\nDisallow: /\n";
                exit;
            }
        }

        // The domain's own campaign (domains.index_campaign_id). router.php
        // resolves it before including this script on the dev server; production
        // nginx hands "/" straight here, where nothing used to set it — a parked
        // domain's "Campaign to serve on the root path" answered
        // "Campaign not specified." With catch_404 the same campaign also takes
        // the host's dead paths, and the alias lookup further down still runs
        // first, so a live alias keeps winning over the domain's campaign.
        // Only $directCampaignId is set, not $_GET: the routing id must not leak
        // into the click's captured parameters, and an explicit ?campaign_id= in
        // the URL keeps winning over the domain setting.
        $domainRootCampaign = (int) ($domainInfo['index_campaign_id'] ?? 0);
        if ($domainRootCampaign > 0 && empty($_GET['campaign_id'])) {
            $domainPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
            if ($domainPath === '/' || $domainPath === '' || $domainPath === false || !empty($domainInfo['catch_404'])) {
                $directCampaignId = $domainRootCampaign;
            }
        }

        // Direct "domain root = this PWA store" binding (domains.pwa_landing_id).
        // Only remembered here; the serving block further down (after the _lp
        // handler, before campaign resolution) turns it into the organic click
        // plus the store page at "/". The root-path condition is not applied
        // yet so that a plain "/" request and "/?_lp=1" can be told apart
        // there.
        $domainPwaLandingId = (int) ($domainInfo['pwa_landing_id'] ?? 0);
        // The offer a bound PWA's {lp_url} transitions to (see the serving
        // block) — remembered alongside the landing id, consumed only when
        // the binding actually serves the root.
        $domainPwaOfferId = (int) ($domainInfo['pwa_offer_id'] ?? 0);
        // Where the bound PWA lives on this domain: from the root (the only
        // way before, and the default) or only by its own /lander/<slug>/ path.
        // A PWA shown by its own path takes no root: "/" is left to a site,
        // a campaign or the ordinary routing, exactly like an unbound domain.
        $domainPwaRoot = (int) ($domainInfo['pwa_root'] ?? 1) === 1;
        // Direct "domain root = multi-page static site" binding
        // (domains.root_landing_id). Served from "/" and its subpaths after
        // tracker routes, explicit campaign params, live aliases and PWA root.
        $domainRootLandingId = (int) ($domainInfo['root_landing_id'] ?? 0);
        $domainHasCatch404 = !empty($domainInfo['catch_404']) && $domainRootCampaign > 0;
    }
}
// ===================================

// === EXTERNAL PWA RETURN: /eflow/<campaign-alias> (stage 4.1) ===
// The third-party PWA builder sends the visitor back here after the install:
// ?subid=<clickId>&eid=<eid>. We stamp the click's external funnel columns
// (install + eid for the outbound postback) and continue to the offer through
// the same signed /?_lp=1 transition a landing's CTA uses — the visitor keeps
// flowing through the campaign's own offer selection.
{
    $eflowPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    if (preg_match('~^/eflow/([A-Za-z0-9_.-]+)/?$~', (string) $eflowPath, $eflowMatch)) {
        $eflowAlias = $eflowMatch[1];
        $eflowSubid = trim((string) ($_GET['subid'] ?? ''));
        $eflowEid = trim((string) ($_GET['eid'] ?? ''));
        try {
            $eflowStmt = $pdo->prepare("SELECT id FROM campaigns WHERE alias = ? LIMIT 1");
            $eflowStmt->execute([$eflowAlias]);
            $eflowCampaignId = (int) $eflowStmt->fetchColumn();
        } catch (\Throwable $e) {
            $eflowCampaignId = 0;
        }
        if ($eflowCampaignId > 0 && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $eflowSubid) === 1) {
            try {
                $eflowClick = $pdo->prepare("SELECT id, external_pwa_id FROM clicks WHERE id = ? LIMIT 1");
                $eflowClick->execute([$eflowSubid]);
                $eflowRow = $eflowClick->fetch(PDO::FETCH_ASSOC);
                if ($eflowRow) {
                    $pdo->prepare("UPDATE clicks SET external_install_at = datetime('now'), external_eid = NULLIF(?, '') WHERE id = ? AND external_install_at IS NULL")
                        ->execute([$eflowEid, $eflowSubid]);
                    if ((int) ($eflowRow['external_pwa_id'] ?? 0) > 0) {
                        $pdo->prepare("UPDATE external_pwas SET installs = installs + 1 WHERE id = ?")->execute([(int) $eflowRow['external_pwa_id']]);
                    }
                }
            } catch (\Throwable $e) {
            }
            // Continue into the campaign flow with the ORIGINAL click: the
            // /?_lp=1 handler below verifies the token and resolves the
            // domain binding's offer; the visitor lands on the offer exactly
            // as after "our own" PWA install.
            $_GET['_lp'] = '1';
            $_GET['subid'] = $eflowSubid;
            $_REQUEST['_lp'] = '1';
            $_REQUEST['subid'] = $eflowSubid;
            // The token is minted here for this click (same secret the
            // click flow uses); /?_lp=1 verifies it below.
            $eflowSecret = 'orbitra_secret';
            try {
                $eflowSecretRow = $pdo->query("SELECT value FROM settings WHERE key = 'postback_key' LIMIT 1")->fetchColumn();
                if (is_string($eflowSecretRow) && $eflowSecretRow !== '') {
                    $eflowSecret = $eflowSecretRow;
                }
            } catch (\Throwable $e) {
            }
            $_GET['_token'] = issueLpToken($eflowSubid, $eflowSecret);
            $_REQUEST['_token'] = $_GET['_token'];
            // Fall through: the _lp handler below takes it from here.
        } else {
            http_response_code(404);
            echo 'Unknown campaign.';
            exit;
        }
    }
}

// === SECRET ADMIN PATH ===
// Runs before any campaign routing: the panel must win over an alias lookup, and
// it must be reachable on every host — the parked domains and the bare server IP
// alike — so that parking or deleting a domain can never lock anyone out.
require_once __DIR__ . '/core/admin_path.php';
if (orbitraTryServeAdminPath($pdo, parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH))) {
    exit;
}
// =========================

// === PREVENT DOUBLE CLICKS FROM BACKGROUND FETCHES ===
$staticExts = '/\.(ico|png|jpg|jpeg|gif|bmp|webp|avif|css|js|mjs|json|woff|woff2|ttf|otf|eot|svg|map|webmanifest|mp4|webm|m4v|ogv|mp3|ogg|wav|m4a)$/i';
$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);

// Keitaro-compatible Click API endpoint (v3).
// Must be handled here because the default Nginx config routes unknown paths to index.php.
if ($uriPath === '/click_api/v3' || $uriPath === '/click_api/v3/') {
    require_once __DIR__ . '/core/click_api.php';
    orbitraClickApiV3($pdo);
    exit;
}

// === Postback endpoint: /<postback_key>/postback ===
// The postback_key is configurable from Settings and overrides the default
// from config.php, so changing it in the panel takes effect immediately.
$pbKey = (string) ($postback_key ?? '');
if ($pbKey !== '' && ($uriPath === '/' . $pbKey . '/postback'
                   || $uriPath === '/' . $pbKey . '/postback/')) {
    require __DIR__ . '/postback.php';
    exit;
}
// Any other /<key>/postback came with a key this installation does not use:
// the old one after a rotation, or a typo in a network's cabinet.
if (preg_match('#^/[^/]+/postback/?$#', $uriPath)) {
    require_once __DIR__ . '/core/postback_key.php';
    orbitraRejectUnknownPostbackKey($pdo);
}

// === Tracking pixel: /pixel.gif (Keitaro-compatible) ===
// One invisible image, two jobs:
//   /pixel.gif?campaign_id=42[&click params]  — email/impression pixel: logs a
//                                               click for the campaign, no redirect
//   /pixel.gif?action=conversion&subid=S&status=lead[&payout=&currency=&tid=]
//                                             — registers a conversion on click S
// Must sit BEFORE the Sec-Fetch-Dest image guard below, which exists precisely
// to 404 stray image probes — this one is a legitimate image.
if ($uriPath === '/pixel.gif') {
    if (($_GET['action'] ?? '') === 'matching') {
        orbitraHandleMetaMatching($pdo);
        exit;
    }
    if (($_GET['action'] ?? '') === 'bc') {
        // Browser-check signals from /bc.js on a landing (core/BrowserCheck.php).
        orbitraBcIngest($pdo);
        exit;
    }
    if (($_GET['action'] ?? '') === 'rr') {
        // Session recording batches from /replay.js (core/SessionReplay.php).
        orbitraReplayIngest($pdo);
        exit;
    }
    if (($_GET['action'] ?? '') === 'browser_pixels') {
        // Orbitra Pixel on a thank-you page (tracking.js, orbitra_conversion):
        // the click's Meta / TikTok pixels with Lead fired on load. Pixel ids
        // are public page content, so no proof beyond the click id is asked.
        require_once __DIR__ . '/core/BrowserPixels.php';
        header('Access-Control-Allow-Origin: *');
        header('Cache-Control: no-store');
        header('Content-Type: application/json; charset=utf-8');
        $bpSubid = (string) ($_GET['subid'] ?? '');
        if (preg_match('/^[A-Za-z0-9_.-]{6,80}$/', $bpSubid) !== 1) {
            echo json_encode(['pixels' => null]);
            exit;
        }
        [$bpCampaign, $bpParams] = orbitraBrowserPixelClickContext($pdo, $bpSubid);
        $bpPixels = orbitraBrowserPixelsCollect($pdo, $bpCampaign, $bpParams);
        $bpJs = orbitraBrowserPixelJs($bpPixels, $bpSubid, '', ($_GET['lead'] ?? '') === '1');
        echo json_encode(['pixels' => $bpJs === '' ? null : [
            'js' => $bpJs,
            'ids' => array_values(array_map(static fn($p) => $p['pixel_id'], $bpPixels)),
        ]], JSON_UNESCAPED_SLASHES);
        exit;
    }
    $orbitraPixelGif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
    $orbitraPixelHeaders = function () {
        if (headers_sent()) {
            return;
        }
        header('Content-Type: image/gif');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
    };

    if (($_GET['action'] ?? '') === 'conversion') {
        // Full postback semantics (status mapping, tid upsert, outbound S2S)
        // live in postback.php; it die()s on bad input, so the shutdown function
        // guarantees the browser still gets its pixel either way.
        define('ORBITRA_INSIDE_PIXEL_GIF', true);
        $pxBaseObLevel = ob_get_level();
        register_shutdown_function(function () use ($orbitraPixelGif, $orbitraPixelHeaders, $pxBaseObLevel) {
            while (ob_get_level() > $pxBaseObLevel) { @ob_end_clean(); }
            // Browser pixel compatibility must not hide a failed durable enqueue.
            if (http_response_code() < 500) { http_response_code(200); }
            $orbitraPixelHeaders();
            echo $orbitraPixelGif;
        });
        ob_start();
        require __DIR__ . '/postback.php';
        while (ob_get_level() > $pxBaseObLevel) { @ob_end_clean(); }
        exit;
    }

    if (($_GET['action'] ?? '') === 'update') {
        // KTracking.update({sub_id_N: …}) — merge parameters onto an existing
        // click. No new click, no conversion: the pixel just answers with the GIF.
        $pxSubid = trim((string) ($_GET['subid'] ?? ''));
        if ($pxSubid !== '') {
            try {
                $stmtPxSel = $pdo->prepare("SELECT parameters_json FROM clicks WHERE id = ? LIMIT 1");
                $stmtPxSel->execute([$pxSubid]);
                $pxRow = $stmtPxSel->fetch(PDO::FETCH_ASSOC);
                if ($pxRow) {
                    $pxExisting = json_decode((string) ($pxRow['parameters_json'] ?? ''), true);
                    if (!is_array($pxExisting)) {
                        $pxExisting = [];
                    }
                    $pxAllowed = array_merge(
                        ['keyword', 'cost', 'currency', 'external_id', 'creative_id', 'ad_campaign_id', 'source'],
                        orbitraLandingUpdatableParamKeys()
                    );
                    [$pxExisting, $pxDirty] = orbitraMergeClickParamUpdates($pxExisting, $_GET, $pxAllowed);
                    if ($pxDirty) {
                        $stmtPxUpd = $pdo->prepare("UPDATE clicks SET parameters_json = ? WHERE id = ?");
                        $stmtPxUpd->execute([json_encode($pxExisting, JSON_UNESCAPED_UNICODE), $pxSubid]);
                    }
                }
            } catch (\Throwable $e) {
                // The pixel must answer with the image no matter what.
            }
        }
        $orbitraPixelHeaders();
        echo $orbitraPixelGif;
        exit;
    }

    if (($_GET['action'] ?? '') === 'pushview') {
        // The device SHOWED a notification (the SW beacons this from its push
        // handler, the moment showNotification runs — stage 2.3). First show
        // per delivery wins (NULL-guarded): a coalesced renotify must not
        // pump the counter.
        $pvMid = (int) ($_GET['mid'] ?? 0);
        $pvSid = (int) ($_GET['sid'] ?? 0);
        if ($pvMid > 0 && $pvSid > 0) {
            try {
                $pdo->prepare("UPDATE push_sends SET viewed_at = datetime('now')
                               WHERE message_id = ? AND subscription_id = ? AND ok = 1 AND viewed_at IS NULL")
                    ->execute([$pvMid, $pvSid]);
            } catch (\Throwable $e) {
            }
        }
        $orbitraPixelHeaders();
        echo $orbitraPixelGif;
        exit;
    }

    if (($_GET['action'] ?? '') === 'pwa') {
        // PWA landing funnel beacons (core/PwaLanding.php pages): intent = tap
        // on Install, install = appinstalled / first iOS standalone open,
        // open = standalone reopen, screen = a funnel step became visible
        // (renderer v16, the configurable in-browser flow). The click row is
        // the dedup gate: the timestamped columns are only written while NULL,
        // so a repeated or replayed beacon for the same click cannot inflate
        // the funnel.
        $pwaSubid = trim((string) ($_GET['subid'] ?? ''));
        $pwaKind = (string) ($_GET['kind'] ?? '');
        $pwaReason = substr(trim((string) ($_GET['reason'] ?? '')), 0, 32);
        if ($pwaSubid !== '' && in_array($pwaKind, ['intent', 'install', 'open', 'prompt', 'decline', 'pushfail', 'screen', 'pushclick', 'inapp_escape', 'inapp_return'], true)) {
            try {
                if ($pwaKind === 'intent') {
                    $pdo->prepare("UPDATE clicks SET pwa_intent_at = datetime('now') WHERE id = ? AND pwa_intent_at IS NULL")
                        ->execute([$pwaSubid]);
                } elseif ($pwaKind === 'inapp_escape') {
                    // The landing tried to leave the FB/IG/TikTok webview for a
                    // real browser (renderer v19). Paired with inapp_return it
                    // gives the funnel card its escape success rate.
                    $pdo->prepare("UPDATE clicks SET pwa_inapp_escape_at = datetime('now') WHERE id = ? AND pwa_inapp_escape_at IS NULL")
                        ->execute([$pwaSubid]);
                } elseif ($pwaKind === 'inapp_return') {
                    // The visitor re-opened the SAME click in a real browser
                    // (the &subid= escape URL) — the escape actually worked.
                    $pdo->prepare("UPDATE clicks SET pwa_ext_return_at = datetime('now') WHERE id = ? AND pwa_ext_return_at IS NULL")
                        ->execute([$pwaSubid]);
                } elseif ($pwaKind === 'install') {
                    $pdo->prepare("UPDATE clicks SET pwa_install_at = datetime('now') WHERE id = ? AND pwa_install_at IS NULL")
                        ->execute([$pwaSubid]);
                } elseif ($pwaKind === 'prompt') {
                    // The native permission dialog was shown (NOTIFICATION_REQUEST).
                    $pdo->prepare("UPDATE clicks SET push_prompted_at = datetime('now') WHERE id = ? AND push_prompted_at IS NULL")
                        ->execute([$pwaSubid]);
                } elseif ($pwaKind === 'decline') {
                    // Permission denied or the dialog dismissed — still counts as
                    // a funnel answer; the visitor keeps flowing to the offer.
                    // The reason (denied/dismissed) rides the same first stamp.
                    $pdo->prepare("UPDATE clicks SET push_declined_at = datetime('now'), push_fail_reason = NULLIF(?, '') WHERE id = ? AND push_declined_at IS NULL")
                        ->execute([$pwaReason, $pwaSubid]);
                } elseif ($pwaKind === 'pushfail') {
                    // A technical cause (nokey/unsupported/insecure/error/timeout):
                    // recorded once per click WITHOUT a funnel timestamp — this
                    // was never a visitor answer, it is the pipe reporting why
                    // there is no subscriber row behind this click.
                    $pdo->prepare("UPDATE clicks SET push_fail_reason = NULLIF(?, '') WHERE id = ? AND push_fail_reason IS NULL")
                        ->execute([$pwaReason, $pwaSubid]);
                } elseif ($pwaKind === 'screen') {
                    // A flow screen became visible. `screen` is the step id the
                    // RENDERER baked into the page (^[a-z0-9_]{1,32}$) — never
                    // free-form visitor input. entry = first screen this click
                    // ever saw (NULL-guarded like every funnel column), last =
                    // the current step, and the raw view row feeds the
                    // per-screen counts — capped per click, so a parked tab
                    // cycling screens cannot pump the table.
                    $pwaScreen = (string) ($_GET['screen'] ?? '');
                    if (preg_match('/^[a-z0-9_]{1,32}$/', $pwaScreen) === 1) {
                        $pdo->prepare("UPDATE clicks SET pwa_entry_screen = ? WHERE id = ? AND pwa_entry_screen IS NULL")
                            ->execute([$pwaScreen, $pwaSubid]);
                        $pdo->prepare("UPDATE clicks SET pwa_last_screen = ? WHERE id = ?")
                            ->execute([$pwaScreen, $pwaSubid]);
                        $screenStmt = $pdo->prepare("SELECT landing_id,
                                (SELECT COUNT(*) FROM pwa_screen_views v WHERE v.click_id = clicks.id) AS views
                            FROM clicks WHERE id = ? LIMIT 1");
                        $screenStmt->execute([$pwaSubid]);
                        $screenRow = $screenStmt->fetch(PDO::FETCH_ASSOC);
                        if ($screenRow && (int) $screenRow['views'] < 100) {
                            $pdo->prepare("INSERT INTO pwa_screen_views (click_id, landing_id, screen) VALUES (?, ?, ?)")
                                ->execute([
                                    $pwaSubid,
                                    $screenRow['landing_id'] !== null ? (int) $screenRow['landing_id'] : null,
                                    $pwaScreen,
                                ]);
                        }
                    }
                } elseif ($pwaKind === 'pushclick') {
                    // A push notification was tapped (the SW beacons this from
                    // notificationclick). Throttled like 'open' — one count per
                    // 10 minutes per click, a reopened notification must not
                    // pump it. sid/mid attribute the tap to the delivery:
                    // push_sends.clicked_at is only ever set once.
                    $pushClickStmt = $pdo->prepare("SELECT push_click_at FROM clicks WHERE id = ?");
                    $pushClickStmt->execute([$pwaSubid]);
                    $lastPushClick = (string) ($pushClickStmt->fetchColumn() ?: '');
                    if ($lastPushClick === '' || strtotime($lastPushClick) < time() - 600) {
                        $pdo->prepare("UPDATE clicks SET push_clicks = COALESCE(push_clicks, 0) + 1, push_click_at = datetime('now') WHERE id = ?")
                            ->execute([$pwaSubid]);
                    }
                    $pwaSid = (int) ($_GET['sid'] ?? 0);
                    $pwaMid = (int) ($_GET['mid'] ?? 0);
                    if ($pwaSid > 0 && $pwaMid > 0) {
                        $pdo->prepare("UPDATE push_sends SET clicked_at = datetime('now')
                                       WHERE message_id = ? AND subscription_id = ? AND ok = 1 AND clicked_at IS NULL")
                            ->execute([$pwaMid, $pwaSid]);
                    }
                } else {
                    // Standalone reopen — throttled to one count per 10 minutes
                    // per click, so a parked tab cannot pump the counter.
                    $openStmt = $pdo->prepare("SELECT pwa_open_at FROM clicks WHERE id = ? LIMIT 1");
                    $openStmt->execute([$pwaSubid]);
                    $lastOpen = (string) ($openStmt->fetchColumn() ?: '');
                    if ($lastOpen === '' || strtotime($lastOpen) < time() - 600) {
                        $pdo->prepare("UPDATE clicks SET pwa_open_at = datetime('now'), pwa_open_count = COALESCE(pwa_open_count, 0) + 1 WHERE id = ?")
                            ->execute([$pwaSubid]);
                    }
                }
            } catch (\Throwable $e) {
                // The pixel must answer with the image no matter what.
            }
        }
        $orbitraPixelHeaders();
        echo $orbitraPixelGif;
        exit;
    }

    if (($_GET['action'] ?? '') === 'lp') {
        // Time on the landing, for EVERY visitor — not only the ones who
        // clicked through to the offer.
        //
        // landing_at/offer_at answer "how long before the offer click", which
        // is silent about the visitor who read two lines and left: exactly the
        // one who tells you the landing (or the audience buying it) is wrong.
        // The landing's injected timer heartbeats here while the page is open
        // and flushes once more on pagehide/hidden, so a bounce still leaves a
        // number behind.
        //
        //   t — VISIBLE seconds (a backgrounded tab does not accumulate)
        //   s — deepest scroll reached, 0-100 %
        //   pa — pointer activity seen on the page: 1 once the visitor moved
        //       the mouse / touched the screen, 0 when the whole visit went
        //       by without either. A hint for the possible-bots metric, not a
        //       verdict — scroll and typing alone do not set it.
        //
        // MAX() is the dedup gate: heartbeats arrive repeatedly and out of
        // order (sendBeacon gives no ordering guarantee), and a replayed or
        // forged-low value must never shrink what was already recorded. The
        // upper bounds keep a fabricated beacon from poisoning the averages.
        $lpBeaconSubid = trim((string) ($_GET['subid'] ?? ''));
        if ($lpBeaconSubid !== '') {
            $lpBeaconSeconds = max(0, min((int) ($_GET['t'] ?? 0), 86400));
            $lpBeaconScroll = max(0, min((int) ($_GET['s'] ?? 0), 100));
            // Absent stays NULL (not measured); 0/1 clamp to 0/1. MAX() keeps
            // the same once-true-stays-true semantics as the timers above.
            $lpBeaconPointer = array_key_exists('pa', $_GET)
                ? ((int) ($_GET['pa'] ?? 0) > 0 ? 1 : 0)
                : null;
            try {
                // A landing served by this tracker already has the
                // authoritative landing_at; COALESCE only fills the external
                // (kclient.js / tracking.js) case, where nothing else ever
                // writes it — and only once, so later heartbeats cannot walk
                // the start of the visit forward.
                // CAST, not a bare placeholder: PDO binds these as STRINGS,
                // and SQLite's type ordering puts any text above any number —
                // so MAX(42, '10') would answer '10' and a stale heartbeat
                // would quietly shrink a visit that had already been measured.
                $pdo->prepare(
                    "UPDATE clicks
                        SET lp_seconds = MAX(COALESCE(lp_seconds, 0), CAST(? AS INTEGER)),
                            lp_scroll  = MAX(COALESCE(lp_scroll, 0), CAST(? AS INTEGER)),
                            pointer_activity = CASE WHEN ? IS NULL THEN pointer_activity
                                                     ELSE MAX(COALESCE(pointer_activity, 0), CAST(? AS INTEGER)) END,
                            landing_at = COALESCE(landing_at, ?)
                      WHERE id = ?"
                )->execute([
                    $lpBeaconSeconds,
                    $lpBeaconScroll,
                    $lpBeaconPointer,
                    $lpBeaconPointer,
                    gmdate('Y-m-d H:i:s', time() - $lpBeaconSeconds),
                    $lpBeaconSubid,
                ]);
            } catch (\Throwable $e) {
                // The pixel must answer with the image no matter what.
            }
        }
        $orbitraPixelHeaders();
        echo $orbitraPixelGif;
        exit;
    }

    if (($_GET['action'] ?? '') === 'popup') {
        // Conversion popup funnel. popup.js beacons the same invisible image
        // the landing timer uses:
        //   e=shown  — the popup was actually rendered (post-gate)
        //   e=click  — the visitor pressed the offer button; the button's href
        //              is the signed /?_lp=1 transition, so the offer funnel
        //              (offer_at, conversions) completes on its own hop
        //   e=close  — the visitor dismissed it
        //   v=<variant> — which design×text combination was rendered, so
        //              reports can split conversions by variant.
        // Same MAX/first-write discipline as the lp timer: once shown stays
        // shown, and the variant recorded with `shown` wins over a later one.
        $ppSubid = trim((string) ($_GET['subid'] ?? ''));
        if ($ppSubid !== '') {
            $ppEvent = (string) ($_GET['e'] ?? '');
            $ppVariant = preg_replace('/[^A-Za-z0-9._-]/', '', (string) ($_GET['v'] ?? ''));
            if (strlen((string) $ppVariant) > 48) {
                $ppVariant = substr((string) $ppVariant, 0, 48);
            }
            try {
                if ($ppEvent === 'shown') {
                    $pdo->prepare(
                        "UPDATE clicks
                            SET popup_shown = 1,
                                popup_variant = COALESCE(popup_variant, NULLIF(?, ''))
                          WHERE id = ?"
                    )->execute([$ppVariant, $ppSubid]);
                } elseif ($ppEvent === 'click') {
                    $pdo->prepare(
                        "UPDATE clicks
                            SET popup_clicked = 1,
                                popup_shown = MAX(COALESCE(popup_shown, 0), 1),
                                popup_variant = COALESCE(popup_variant, NULLIF(?, ''))
                          WHERE id = ?"
                    )->execute([$ppVariant, $ppSubid]);
                } elseif ($ppEvent === 'close') {
                    $pdo->prepare(
                        "UPDATE clicks
                            SET popup_closed = 1,
                                popup_shown = MAX(COALESCE(popup_shown, 0), 1)
                          WHERE id = ?"
                    )->execute([$ppSubid]);
                }
            } catch (\Throwable $e) {
                // The pixel must answer with the image no matter what.
            }
        }
        $orbitraPixelHeaders();
        echo $orbitraPixelGif;
        exit;
    }

    // Impression click. The campaign comes by numeric id (the snippets Orbitra
    // generates), by alias (hand-made links) or by campaign token (JS clients,
    // which only ever hold the token). A pixel must answer with the image even
    // when the campaign is missing, so failures fall through to the GIF.
    $orbitraPixelCampaign = null;
    try {
        if ((int) ($_GET['campaign_id'] ?? 0) > 0) {
            $stmtPx = $pdo->prepare("SELECT * FROM campaigns WHERE is_archived = 0 AND id = ? LIMIT 1");
            $stmtPx->execute([(int) $_GET['campaign_id']]);
            $orbitraPixelCampaign = $stmtPx->fetch(PDO::FETCH_ASSOC) ?: null;
            $stmtPx->closeCursor();
        } elseif (!empty($_GET['token'])) {
            $stmtPx = $pdo->prepare("SELECT * FROM campaigns WHERE is_archived = 0 AND token = ? LIMIT 1");
            $stmtPx->execute([trim((string) $_GET['token'])]);
            $orbitraPixelCampaign = $stmtPx->fetch(PDO::FETCH_ASSOC) ?: null;
            $stmtPx->closeCursor();
        } elseif (!empty($_GET['campaign'])) {
            $stmtPx = $pdo->prepare("SELECT * FROM campaigns WHERE is_archived = 0 AND alias = ? LIMIT 1");
            $stmtPx->execute([trim((string) $_GET['campaign'])]);
            $orbitraPixelCampaign = $stmtPx->fetch(PDO::FETCH_ASSOC) ?: null;
            $stmtPx->closeCursor();
        }
    } catch (\Throwable $e) {
        $orbitraPixelCampaign = null;
    }

    if ($orbitraPixelCampaign) {
        require_once __DIR__ . '/core/click_api.php';
        require_once __DIR__ . '/core/ClickParams.php';

        $pxIp = orbitraClickApiGetClientIp();
        $pxUa = orbitraClickApiGetUserAgent();
        $pxAcceptLanguage = orbitraClickApiDetectAcceptLanguageRaw();
        $pxGeo = orbitraClickApiGetGeoData($pxIp);
        $pxClickId = orbitraClickApiGenerateUuid();
        // The same capture whitelist the campaign router uses: standard keys plus
        // whatever the campaign's traffic source declares (ad_id & co for costs).
        // The pixel's own routing params are stripped first — campaign_id/token are
        // how THIS request found the campaign, not attributes of the click.
        $pxIncoming = array_merge($_GET, $_POST);
        unset($pxIncoming['campaign_id'], $pxIncoming['campaign'], $pxIncoming['token'], $pxIncoming['action'], $pxIncoming['js'], $pxIncoming['subid'], $pxIncoming['status'], $pxIncoming['payout'], $pxIncoming['tid']);
        $pxParams = orbitraCollectClickParams($pdo, $pxIncoming, $_COOKIE, $orbitraPixelCampaign['source_id'] ?? null, false, (int) $orbitraPixelCampaign['id']);
        $pxParamsJson = json_encode($pxParams, JSON_UNESCAPED_UNICODE);

        try {
            if (!function_exists('orbitraUaHash')) {
                require_once __DIR__ . '/core/click_logger.php';
            }
            // Columns and placeholders are generated from ONE array — the
            // hand-maintained 22-placeholder VALUES beside a 23-column list is
            // how the pixel silently stopped writing clicks (acceptance
            // round 2, blocker 3).
            $pxRow = [
                'id' => $pxClickId,
                'campaign_id' => (int) $orbitraPixelCampaign['id'],
                'offer_id' => null,
                'stream_id' => null,
                'source_id' => $orbitraPixelCampaign['source_id'] ?? null,
                'ip' => $pxIp,
                'user_agent' => $pxUa,
                'ua_hash' => orbitraUaHash($pxUa),
                'referer' => (string) ($_SERVER['HTTP_REFERER'] ?? ''),
                'country' => (string) ($pxGeo['country_code'] ?? 'Unknown'),
                'country_code' => (string) ($pxGeo['country_code'] ?? 'Unknown'),
                'region' => $pxGeo['region'] ?? '',
                'city' => $pxGeo['city'] ?? '',
                'latitude' => $pxGeo['latitude'] ?? null,
                'longitude' => $pxGeo['longitude'] ?? null,
                'zipcode' => $pxGeo['zipcode'] ?? '',
                'timezone' => $pxGeo['timezone'] ?? '',
                // v1.6.2 semantics (acceptance round 3): the detected device
                // kind goes to device_type, while os and browser stay
                // 'Unknown' — the pixel never fingerprinted either.
                'device_type' => orbitraClickApiGetDeviceType($pxUa),
                'os' => 'Unknown',
                'browser' => 'Unknown',
                'language' => ($pxLangCodes = orbitraClickApiExtractLanguageCodes($pxAcceptLanguage)) ? $pxLangCodes[0] : 'Unknown',
                'accept_language_raw' => $pxAcceptLanguage,
                'parameters_json' => $pxParamsJson,
            ];
            // Honesty flags go into the SAME insert (load ТЗ part 2): no
            // separate post-insert UPDATE doubling the disk write.
            require_once __DIR__ . '/core/ClickFlags.php';
            $pxRow = orbitraMergeClickFlags(
                $pxRow,
                orbitraComputeClickFlags($pdo, $pxIp, $pxUa, $orbitraPixelCampaign ?? [], 0, is_array($pxGeo ?? null) ? $pxGeo : [])
            );
            // The same spend a click through the link would carry.
            require_once __DIR__ . '/core/CampaignCost.php';
            $pxCost = orbitraClickCost($pxParamsJson) ?: orbitraCampaignClickCost($orbitraPixelCampaign, isset($pxRow['uniq_campaign']) ? (int) $pxRow['uniq_campaign'] : null);
            if ($pxCost > 0) {
                $pxRow['cost'] = $pxCost;
            }
            $stmtPxIns = $pdo->prepare(
                'INSERT INTO clicks (' . implode(', ', array_keys($pxRow)) . ')
                 VALUES (' . implode(', ', array_fill(0, count($pxRow), '?')) . ')'
            );
            $stmtPxIns->execute(array_values($pxRow));

            // The browser-check verdict row still needs the click to exist.
            orbitraBcPersistPending($pdo, $pxClickId);
        } catch (\Throwable $e) {
            // A duplicate/DB hiccup must not break the pixel — the image goes
            // out. But a click that silently vanished is undiagnosable, so
            // leave a trace (acceptance round 2: the broken INSERT swallowed
            // its own error with nothing in any log).
            error_log('Orbitra pixel click logging failed: ' . $e->getMessage());
        }
    }

    $orbitraPixelHeaders();
    echo $orbitraPixelGif;
    exit;
}

// === Push subscribe ingest: POST /push_subscribe (own-VAPID base) ===
// The generated PWA posts the browser PushSubscription here after the visitor
// accepts the permission prompt. Same exposure model as the conversion pixel:
// attaches to an existing click when one is named, never creates clicks.
// UNIQUE(endpoint) makes re-subscribes idempotent — keys rotate in place.
if ($uriPath === '/push_subscribe') {
    header('Content-Type: application/json; charset=utf-8');
    $pushBody = json_decode((string) file_get_contents('php://input'), true);
    $pushEndpoint = is_array($pushBody) ? trim((string) ($pushBody['endpoint'] ?? '')) : '';
    $pushKeys = is_array($pushBody['keys'] ?? null) ? $pushBody['keys'] : [];
    if ($pushEndpoint === '' || !preg_match('#^https://#', $pushEndpoint) || strlen($pushEndpoint) > 2000
        || empty($pushKeys['p256dh']) || empty($pushKeys['auth'])) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Invalid subscription']);
        exit;
    }
    // Key-shape gate (jellydash PushSubscriptionValidator contract): a
    // malformed p256dh/auth would be stored and then hard-fail PushSender's
    // AES128GCM layer on every send, burning queue retries forever. Browser
    // shape: p256dh = 65-byte uncompressed EC point, auth = 16 bytes, both
    // base64url; endpoint without credentials or fragment.
    $pushEndpointParts = parse_url($pushEndpoint);
    $pushKeysOk = is_array($pushEndpointParts)
        && !isset($pushEndpointParts['user'])
        && !isset($pushEndpointParts['pass'])
        && !isset($pushEndpointParts['fragment']);
    foreach (['p256dh' => 65, 'auth' => 16] as $pushKeyName => $pushKeyBytes) {
        $pushKeyVal = (string) ($pushKeys[$pushKeyName] ?? '');
        $pushKeyRaw = preg_match('/^[A-Za-z0-9_-]+$/', $pushKeyVal) === 1
            ? base64_decode(strtr($pushKeyVal, '-_', '+/'), true)
            : false;
        $pushKeysOk = $pushKeysOk && $pushKeyRaw !== false && strlen($pushKeyRaw) === $pushKeyBytes;
    }
    if (!$pushKeysOk) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Invalid subscription']);
        exit;
    }
    $pushSubid = trim((string) ($_GET['subid'] ?? ($pushBody['subid'] ?? '')));
    try {
        $pushCountry = '';
        try {
            require_once __DIR__ . '/core/click_api.php';
            $pushGeo = orbitraClickApiGetGeoData(orbitraClickApiGetClientIp());
            $pushCountry = (string) ($pushGeo['country_code'] ?? '');
        } catch (\Throwable $e) {
            // Geo is a nice-to-have on the subscriber row.
        }
        // The subscriber's local clock zone (stage 2.5): validated against
        // DateTimeZone so a garbage string never reaches the delivery worker.
        $pushTz = (string) ($pushBody['tz'] ?? '');
        if ($pushTz !== '') {
            try {
                new DateTimeZone($pushTz);
            } catch (\Throwable $e) {
                $pushTz = '';
            }
        }
        $stmtPush = $pdo->prepare("
            INSERT INTO push_subscriptions (click_id, endpoint, p256dh, auth, expiration_time, user_agent, country_code, language, timezone)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(endpoint) DO UPDATE SET
                -- COALESCE, not a plain overwrite: the worker's own repair
                -- paths (activate self-heal, pushsubscriptionchange) re-post
                -- the SAME endpoint with no subid, and a bare assignment would
                -- wipe the click attribution the attributed call just stored.
                -- An attribution is only ever gained here, never lost.
                click_id = COALESCE(excluded.click_id, push_subscriptions.click_id),
                p256dh = excluded.p256dh,
                auth = excluded.auth,
                expiration_time = excluded.expiration_time,
                timezone = COALESCE(NULLIF(excluded.timezone, ''), push_subscriptions.timezone),
                is_active = 1,
                last_seen_at = datetime('now')
        ");
        $stmtPush->execute([
            $pushSubid !== '' ? $pushSubid : null,
            $pushEndpoint,
            (string) $pushKeys['p256dh'],
            (string) $pushKeys['auth'],
            !empty($pushBody['expirationTime']) ? (int) $pushBody['expirationTime'] : null,
            (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
            $pushCountry,
            substr((string) ($_GET['lang'] ?? ($pushBody['lang'] ?? '')), 0, 16),
            $pushTz !== '' ? $pushTz : null,
        ]);
        if ($pushSubid !== '') {
            // The click row is the dedup gate, same as every pwa_* flag.
            $pdo->prepare("UPDATE clicks SET push_subscribed_at = datetime('now') WHERE id = ? AND push_subscribed_at IS NULL")
                ->execute([$pushSubid]);
        }
        echo json_encode(['status' => 'success']);
    } catch (\Throwable $e) {
        error_log('push_subscribe failed: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Subscribe failed']);
    }
    exit;
}

// === Push unsubscribe: POST /push_unsubscribe (idempotent) ===
// Called by the landing SW's tray "Unsubscribe" action and by the public
// page below. Same trust model as /push_subscribe: the endpoint URL is a
// high-entropy secret on its own, and the only effect is deactivating the
// base row (is_active = 0) — the subscription keys are not touched, so an
// accidental deactivation is repairable from the panel.
if ($uriPath === '/push_unsubscribe') {
    header('Content-Type: application/json; charset=utf-8');
    $unsubBody = [];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $unsubBody = json_decode((string) file_get_contents('php://input'), true) ?: [];
    }
    $unsubEndpoint = trim((string) ($unsubBody['endpoint'] ?? ($_GET['endpoint'] ?? '')));
    if ($unsubEndpoint === '' || !preg_match('#^https://#', $unsubEndpoint) || strlen($unsubEndpoint) > 2000) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Invalid subscription']);
        exit;
    }
    try {
        $stmtUnsub = $pdo->prepare("UPDATE push_subscriptions SET is_active = 0 WHERE endpoint = ?");
        $stmtUnsub->execute([$unsubEndpoint]);
        echo json_encode(['status' => 'success']);
    } catch (\Throwable $e) {
        error_log('push_unsubscribe failed: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Unsubscribe failed']);
    }
    exit;
}

// === Public unsubscribe page: GET /push-unsubscribe?endpoint=<urlencoded> ===
// The page the operator can link from anywhere (a push body, a lander). The
// deactivate itself is a POST behind a button — an emailed/prefetched GET
// link must never silently unsubscribe the person it was sent to. Rendered
// standalone (no panel SPA): the recipient has no panel session.
if ($uriPath === '/push-unsubscribe') {
    header('Content-Type: text/html; charset=utf-8');
    $unsubPageDict = [
        'en' => ['t' => 'Unsubscribe from notifications', 'p' => 'You will no longer receive push notifications from this app.', 'b' => 'Unsubscribe', 'd' => 'You are unsubscribed.', 'e' => 'Could not unsubscribe — please try again.', 'n' => 'Open any notification from this app and tap “Unsubscribe”, or use the link that came with it.'],
        'ru' => ['t' => 'Отписка от уведомлений', 'p' => 'Вы больше не будете получать пуш-уведомления от этого приложения.', 'b' => 'Отписаться', 'd' => 'Вы отписаны.', 'e' => 'Не удалось отписаться — попробуйте ещё раз.', 'n' => 'Откройте любое уведомление от приложения и нажмите «Отписаться», либо воспользуйтесь ссылкой из уведомления.'],
        'uk' => ['t' => 'Відписка від сповіщень', 'p' => 'Ви більше не отримуватимете пуш-сповіщення від цього застосунку.', 'b' => 'Відписатися', 'd' => 'Ви відписані.', 'e' => 'Не вдалося відписатися — спробуйте ще раз.', 'n' => 'Відкрийте будь-яке сповіщення від застосунку та натисніть «Відписатися», або скористайтеся посиланням зі сповіщення.'],
        'es' => ['t' => 'Cancelar notificaciones', 'p' => 'Ya no recibirás notificaciones push de esta aplicación.', 'b' => 'Desuscribirse', 'd' => 'Estás desuscrito.', 'e' => 'No se pudo completar — inténtalo de nuevo.', 'n' => 'Abre cualquier notificación de esta app y toca «Desuscribirse», o usa el enlace que la acompañaba.'],
        'de' => ['t' => 'Benachrichtigungen abbestellen', 'p' => 'Du erhältst keine Push-Benachrichtigungen mehr von dieser App.', 'b' => 'Abbestellen', 'd' => 'Du bist abbestellt.', 'e' => 'Hat nicht geklappt — bitte erneut versuchen.', 'n' => 'Öffne eine beliebige Benachrichtigung dieser App und tippe auf „Abbestellen“, oder nutze den Link daraus.'],
        'fr' => ['t' => 'Se désabonner des notifications', 'p' => 'Vous ne recevrez plus de notifications push de cette application.', 'b' => 'Se désabonner', 'd' => 'Vous êtes désabonné.', 'e' => 'Échec de la désinscription — réessayez.', 'n' => 'Ouvrez une notification de cette app et touchez « Se désabonner », ou utilisez le lien fourni.'],
        'zh' => ['t' => '取消通知订阅', 'p' => '您将不再收到此应用的推送通知。', 'b' => '取消订阅', 'd' => '已取消订阅。', 'e' => '取消订阅失败，请重试。', 'n' => '打开此应用的任意通知并点击“取消订阅”，或使用通知中的链接。'],
        'ko' => ['t' => '알림 구독 취소', 'p' => '이 앱의 푸시 알림을 더 이상 받지 않습니다.', 'b' => '구독 취소', 'd' => '구독이 취소되었습니다.', 'e' => '구독을 취소하지 못했습니다. 다시 시도해 주세요.', 'n' => '이 앱의 알림을 하나 열고 “구독 취소”를 누르거나, 알림에 포함된 링크를 이용하세요.'],
        'vi' => ['t' => 'Hủy nhận thông báo', 'p' => 'Bạn sẽ không còn nhận thông báo đẩy từ ứng dụng này.', 'b' => 'Hủy đăng ký', 'd' => 'Bạn đã hủy đăng ký.', 'e' => 'Không thể hủy đăng ký — vui lòng thử lại.', 'n' => 'Mở một thông báo bất kỳ của ứng dụng này và nhấn “Hủy đăng ký”, hoặc dùng link đi kèm thông báo.'],
        'pt' => ['t' => 'Cancelar notificações', 'p' => 'Você não receberá mais notificações push deste aplicativo.', 'b' => 'Cancelar inscrição', 'd' => 'Sua inscrição foi cancelada.', 'e' => 'Não foi possível cancelar a inscrição — tente novamente.', 'n' => 'Abra qualquer notificação deste aplicativo e toque em “Cancelar inscrição” ou use o link que veio com ela.'],
        'tr' => ['t' => 'Bildirim aboneliğinden çık', 'p' => 'Bu uygulamadan artık anlık bildirim almayacaksınız.', 'b' => 'Abonelikten çık', 'd' => 'Abonelikten çıktınız.', 'e' => 'Abonelikten çıkılamadı — lütfen tekrar deneyin.', 'n' => 'Bu uygulamadan gelen herhangi bir bildirimi açıp “Abonelikten çık” düğmesine dokunun veya bildirimle gelen linki kullanın.'],
    ];
    $unsubLang = 'en';
    foreach (explode(',', (string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')) as $unsubCandidate) {
        $unsubCandidate = strtolower(substr(trim($unsubCandidate), 0, 2));
        if (isset($unsubPageDict[$unsubCandidate])) {
            $unsubLang = $unsubCandidate;
            break;
        }
    }
    $u = $unsubPageDict[$unsubLang];
    $unsubHasEndpoint = trim((string) ($_GET['endpoint'] ?? '')) !== '';
    $unsubEndpointJson = json_encode(trim((string) ($_GET['endpoint'] ?? '')));
    $unsubStringsJson = json_encode($u, JSON_UNESCAPED_UNICODE);
    echo '<!DOCTYPE html><html lang="' . htmlspecialchars($unsubLang, ENT_QUOTES) . '"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>' . htmlspecialchars($u['t'], ENT_QUOTES) . '</title>'
        . '<style>body{margin:0;font-family:Roboto,-apple-system,\'Segoe UI\',Arial,sans-serif;background:#0d1117;color:#fff;min-height:100vh;display:flex;align-items:center;justify-content:center;text-align:center}'
        . '.c{padding:32px 24px;max-width:380px}h1{font-size:19px;margin:0 0 10px;font-weight:600}p{font-size:14px;line-height:1.55;color:rgba(255,255,255,.65);margin:0 0 22px}'
        . 'button{background:#01875f;color:#fff;border:none;border-radius:22px;padding:12px 34px;font-size:15px;font-weight:500;cursor:pointer}'
        . '#r{margin-top:16px;font-size:14px;min-height:20px}</style></head><body><div class="c">'
        . '<h1>' . htmlspecialchars($u['t'], ENT_QUOTES) . '</h1><p id="p">' . htmlspecialchars($unsubHasEndpoint ? $u['p'] : $u['n'], ENT_QUOTES) . '</p>'
        . ($unsubHasEndpoint ? '<button type="button" id="go">' . htmlspecialchars($u['b'], ENT_QUOTES) . '</button><div id="r"></div>' : '')
        . '<script>var S=' . $unsubStringsJson . ',E=' . $unsubEndpointJson . ';'
        . 'var b=document.getElementById("go");if(b)b.onclick=function(){b.disabled=true;'
        . 'fetch("/push_unsubscribe",{method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify({endpoint:E})})'
        . '.then(function(r){return r.ok;}).then(function(ok){document.getElementById("r").textContent=ok?S.d:S.e;'
        . 'document.getElementById("r").style.color=ok?"#10b981":"#ef4444";if(ok)document.getElementById("p").textContent="";},function(){document.getElementById("r").textContent=S.e;b.disabled=false;});};'
        . '</script></div></body></html>';
    exit;
}

/**
 * Constant-time verification of an /crm-ingest HMAC signature (audit #19).
 *
 * The expected value is the lowercase hex SHA-256 HMAC of the raw request body
 * under the operator's `crm_ingest_secret`; the header is normalized (trimmed,
 * lowercased) so uppercase hex or stray whitespace in a sender's framing does
 * not turn an honest signature into a rejection. Pure function, unit-testable
 * in isolation from the router.
 */
function orbitraCrmIngestSignatureValid(string $rawBody, string $secret, string $headerValue): bool
{
    $headerValue = strtolower(trim($headerValue));
    if ($headerValue === '') {
        return false;
    }
    return hash_equals($headerValue, hash_hmac('sha256', $rawBody, $secret));
}

// === CRM lead ingest: POST /crm-ingest (LeadForge /crm-ingest route) ===
// The public counterpart of the pixel's conversion endpoint: a LeadForge
// landing deployed on foreign hosting POSTs its full lead snapshot here.
// Same exposure model as /pixel.gif?action=conversion — anyone can call it,
// so it attaches to existing clicks only and creates none; QA-flagged leads
// are stored for the CRM audit trail but never touch analytics.
if ($uriPath === '/crm-ingest') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Access-Control-Allow-Origin: *');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'POST method required']);
        exit;
    }
    $rawBody = (string) file_get_contents('php://input');
    if (strlen($rawBody) > 131072) {
        http_response_code(413);
        echo json_encode(['status' => 'error', 'message' => 'Payload too large']);
        exit;
    }
    // Optional HMAC gate (audit #19). While settings carry no crm_ingest_secret
    // the endpoint stays public (rate-limited below, as before). The moment the
    // operator saves a non-empty secret, every request must present an
    // 'X-Orbitra-Signature' header — hash_hmac('sha256', rawBody, secret) — or
    // it is answered 401 without any further processing: no rate-limit
    // bookkeeping, no JSON parsing, no lead storage. Setting the secret is
    // therefore what switches the endpoint into "signed requests only" mode.
    // The campaign flow's full settings map is loaded further down; this early
    // route reads its one key directly, the same way the pixel and privacy
    // routes do. A settings read is deliberately NOT fail-open here: if the
    // table is unreadable the secret reads as empty and the endpoint keeps its
    // historical public behavior instead of locking every sender out.
    $crmIngestSecret = '';
    try {
        $crmSecretStmt = $pdo->prepare("SELECT value FROM settings WHERE key = 'crm_ingest_secret' LIMIT 1");
        $crmSecretStmt->execute();
        $crmIngestSecret = trim((string) ($crmSecretStmt->fetchColumn() ?: ''));
    } catch (\Throwable $e) {
        // Unreadable settings = no secret configured = public endpoint.
    }
    if ($crmIngestSecret !== ''
        && !orbitraCrmIngestSignatureValid($rawBody, $crmIngestSecret, (string) ($_SERVER['HTTP_X_ORBITRA_SIGNATURE'] ?? ''))
    ) {
        // Same neutral body shape as the neighboring error responses; the
        // message does not reveal whether a secret is configured at all.
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
        exit;
    }
    // Application-level rate limit (60 requests/min per IP). Without a
    // crm_ingest_secret the endpoint is deliberately unauthenticated (same
    // exposure model as the conversion pixel), so the per-IP cap is the only
    // brake on a write flood; with a secret it stays on as a second layer
    // behind the signature check above. Reuses the
    // rate_limits table api.php already creates lazily — same schema, simple
    // INSERT + COUNT keyed on the client IP and the current minute bucket.
    // Fail-open on DB trouble: ingest is best-effort, a broken store must not
    // take the endpoint down with it.
    try {
        $ingestIp = orbitraClientIp();
        $ingestBucket = gmdate('YmdHi');
        $pdo->exec("CREATE TABLE IF NOT EXISTS rate_limits (key VARCHAR(255) PRIMARY KEY, count INTEGER, expires_at DATETIME)");
        $pdo->prepare("DELETE FROM rate_limits WHERE expires_at < datetime('now')")->execute();
        $rlKey = 'crm_ingest:' . $ingestIp . ':' . $ingestBucket;
        $pdo->prepare("INSERT INTO rate_limits (key, count, expires_at) VALUES (?, 1, datetime('now', '+120 seconds'))
                       ON CONFLICT(key) DO UPDATE SET count = count + 1")->execute([$rlKey]);
        $rlStmt = $pdo->prepare("SELECT count FROM rate_limits WHERE key = ?");
        $rlStmt->execute([$rlKey]);
        $ingestCount = (int) ($rlStmt->fetchColumn() ?: 0);
        if ($ingestCount > 60) {
            http_response_code(429);
            echo json_encode(['status' => 'error', 'message' => 'Too many requests']);
            exit;
        }
    } catch (\Throwable $ingestRlError) {
        // Rate-limit bookkeeping failed — admit the request anyway.
    }
    $ingest = json_decode($rawBody, true);
    if (!is_array($ingest)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'JSON body required']);
        exit;
    }
    $ingest['ip'] = $ingest['ip'] ?? orbitraClientIp();
    $ingest['user_agent'] = $ingest['user_agent'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? '');
    $res = orbitraCrmRecordLead($pdo, $ingest, false);
    echo json_encode(['status' => $res['ok'] ? 'success' : 'error', 'message' => $res['message'], 'data' => ['lead_id' => $res['lead_id']]]);
    exit;
}

// A local landing's own address, /lander/<slug>/, matching Keitaro. Must come
// before the click handling below: this path is a look at the landing, not a
// visit to a campaign, and nothing about it should be logged as traffic.
if ($uriPath !== null && preg_match('#^/lander/([A-Za-z0-9][A-Za-z0-9_-]{0,63})(?:/(.*))?$#', $uriPath, $landerMatch)) {
    orbitraServeLanderPath($pdo, strtolower($landerMatch[1]), $landerMatch[2] ?? '');
}

// Local landing asset passthrough (Keitaro-compatible).
// A local landing's HTML is printed at the campaign URL ("/" or "/alias"), but its
// files live in /landings/<id>/. Relative paths inside the landing ("img/a.png")
// are therefore requested from the domain root, where nothing exists — which is
// why every image, font and video used to 404. Resolve such requests against the
// landing the visitor was actually shown, remembered in the orbitra_lp cookie.
// This keeps uploaded landings working untouched, exactly as they do in Keitaro.
// The offer cookie wins when both are set: a visitor who clicked from a local
// landing to a local offer is now on the offer's page, so its assets resolve
// against offers/<id>, not against the landing they came from.
// Local-offer / local-landing order bridge (LeadForge): the generated
// handlers (orbitraBundleHandlers()) are form senders no static server can run.
// The asset passthrough below deliberately never serves .php, so they get the
// same in-process execution the landing's own index.php gets — gated by the same
// "Allow PHP landings" switch and execution budget. The cookies say which
// uploaded page the visitor is actually on (offer wins, as with assets); the
// Referer is the fallback when no cookie does (blocked cookies, or a form
// posted absolute from a /lander/<slug>/ preview, which sets no cookies).
if ($uriPath !== null) {
    $orbitraBridgeFile = strtolower(basename(parse_url($uriPath, PHP_URL_PATH) ?? ''));
    if (in_array($orbitraBridgeFile, orbitraBundleHandlers(), true)) {
        $orbitraBridgeRoot = '';
        // Which offer, when it is an offer: the handler gets ORBITRA_OFFER_URL
        // and friends the same way it would on the offer's own route.
        $orbitraBridgeOffer = 0;
        if (!empty($_COOKIE['orbitra_lo']) && orbitraOfferIsLocal($pdo, (int) $_COOKIE['orbitra_lo'])) {
            $orbitraBridgeOffer = (int) $_COOKIE['orbitra_lo'];
            $orbitraBridgeRoot = orbitraLandingContentDir(orbitraOfferDir($orbitraBridgeOffer));
        } elseif (!empty($_COOKIE['orbitra_lp'])) {
            $orbitraBridgeRoot = orbitraLandingContentDir(orbitraLandingDir($pdo, (int) $_COOKIE['orbitra_lp']));
        }
        // No cookie names the page: cookies are blocked, or a hand-written
        // landing posted an absolute /order.php straight off its /lander/<slug>/
        // preview, which deliberately sets none. The Referer still says where
        // the form lives, and its slug / offer id goes through the same
        // resolvers the cookie path uses — a Referer is no easier to forge
        // than a cookie, which was never an auth boundary here either.
        if ($orbitraBridgeRoot === '' && !empty($_SERVER['HTTP_REFERER'])) {
            $orbitraRefPath = (string) (parse_url($_SERVER['HTTP_REFERER'], PHP_URL_PATH) ?? '');
            if (preg_match('#^/lander/([A-Za-z0-9][A-Za-z0-9_-]{0,63})#', $orbitraRefPath, $orbitraRefMatch)) {
                try {
                    $orbitraRefStmt = $pdo->prepare("SELECT id, type FROM landings WHERE slug = ? AND is_archived = 0 LIMIT 1");
                    $orbitraRefStmt->execute([strtolower($orbitraRefMatch[1])]);
                    $orbitraRefRow = $orbitraRefStmt->fetch(PDO::FETCH_ASSOC);
                } catch (\Throwable $e) {
                    $orbitraRefRow = null;
                }
                if ($orbitraRefRow && ($orbitraRefRow['type'] ?? '') === 'local') {
                    $orbitraBridgeRoot = orbitraLandingContentDir(orbitraLandingDir($pdo, (int) $orbitraRefRow['id']));
                }
            } elseif (preg_match('#^/offers/(\d+)#', $orbitraRefPath, $orbitraRefMatch)
                && orbitraOfferIsLocal($pdo, (int) $orbitraRefMatch[1])) {
                $orbitraBridgeOffer = (int) $orbitraRefMatch[1];
                $orbitraBridgeRoot = orbitraLandingContentDir(orbitraOfferDir($orbitraBridgeOffer));
            }
        }
        if ($orbitraBridgeRoot === '' && !empty($domainRootLandingId)) {
            $rootDir = orbitraResolveRootLandingDir($pdo, (int) $domainRootLandingId);
            if ($rootDir !== null) {
                $orbitraBridgeRoot = $rootDir;
            }
        }
        if ($orbitraBridgeRoot !== '' && is_file($orbitraBridgeRoot . '/' . $orbitraBridgeFile)) {
            require_once __DIR__ . '/core/PhpLanding.php';
            if (!PhpLanding::enabled($pdo)) {
                http_response_code(503);
                header('Content-Type: text/plain; charset=utf-8');
                echo 'This page has an order handler written in PHP, which is disabled on this tracker. '
                    . 'Enable it in Settings -> General -> "Allow PHP landings".';
                exit;
            }
            // The order bridge is a network actor: it calls the CPA network
            // (curl, up to ~15s) and the CRM vault before redirecting. The
            // generic landing budget (3s default) would kill a healthy lead
            // mid-flight, so bridge files get a floor of their own.
            @set_time_limit(max(PhpLanding::timeout($pdo), 25));
            if ($orbitraBridgeOffer > 0) {
                orbitraDefineOfferContext($orbitraBridgeOffer, $orbitraBridgeRoot);
            }
            require $orbitraBridgeRoot . '/' . $orbitraBridgeFile;
            exit;
        }
    }
}

// A local offer's own address, /offers/<id>/ — see orbitraServeOfferPath().
// Comes after the order.php bridge (a form on that page posts to a relative
// order.php the bridge must run, using the cookie this route sets) and before
// the cookie passthrough: the id in the URL, not the cookie, decides here.
if ($uriPath !== null && preg_match('#^/offers/(\d+)(?:/(.*))?$#', $uriPath, $offerMatch)) {
    orbitraServeOfferPath($pdo, (int) $offerMatch[1], $offerMatch[2] ?? '');
}

// Root-bound static site (domains.root_landing_id): its own files are served
// straight from the bound landing, ahead of the cookie passthrough — the site
// owns this host's root, so a visitor carrying another landing's orbitra_lp
// cookie from an earlier campaign visit must not be handed that landing's
// css/style.css here. No cookie or Referer is needed at all (first visit in
// Incognito, bots, direct asset links). Only paths with a file extension are
// looked at: the rest are campaign aliases or the site's clean URLs, and both
// are resolved further down without touching the landing row.
if (!empty($domainRootLandingId) && $uriPath !== null && $uriPath !== '/'
    && preg_match('#\.[A-Za-z0-9]{1,10}$#', $uriPath)) {
    $rootAssetDir = orbitraResolveRootLandingDir($pdo, (int) $domainRootLandingId);
    if ($rootAssetDir !== null) {
        serveLandingAsset((int) $domainRootLandingId, $uriPath, $rootAssetDir);
    }
}

if (!empty($_COOKIE['orbitra_lo']) && $uriPath !== null && $uriPath !== '/') {
    serveOfferAsset((int) $_COOKIE['orbitra_lo'], $uriPath);
}
if (!empty($_COOKIE['orbitra_lp']) && $uriPath !== null && $uriPath !== '/') {
    serveLandingAsset((int) $_COOKIE['orbitra_lp'], $uriPath);
}

/**
 * Resolve landing/offer from campaign alias in referer.
 * Searches all active streams for the campaign and finds first local landing.
 *
 * @param PDO $pdo Database connection
 * @param string $refererPath The path from HTTP_REFERER
 * @return array|null ['type' => 'landing'|'offer', 'id' => int, 'slug' => string|null]|null
 */
function orbitraResolveCampaignContext(PDO $pdo, string $refererPath): ?array
{
    // Extract alias from referer (e.g., "/bd86o7dw" → "bd86o7dw")
    $alias = basename(parse_url($refererPath, PHP_URL_PATH) ?? '');
    if ($alias === '' || preg_match('/\./', $alias)) {
        return null; // Skip file requests
    }

    try {
        // Find campaign by alias
        $stmt = $pdo->prepare("SELECT id FROM campaigns WHERE alias = ? AND is_archived = 0 LIMIT 1");
        $stmt->execute([$alias]);
        $campaignId = $stmt->fetchColumn();
        if (!$campaignId) {
            return null;
        }

        // Get all active streams for this campaign
        $stmt = $pdo->prepare("SELECT schema_custom_json FROM streams WHERE campaign_id = ? AND is_active = 1 ORDER BY position ASC");
        $stmt->execute([$campaignId]);
        $streams = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($streams as $stream) {
            $customSchema = json_decode($stream['schema_custom_json'] ?? '{}', true);
            if (!is_array($customSchema)) {
                continue;
            }

            // Search landings array for first local landing
            $landings = $customSchema['landings'] ?? [];
            foreach ($landings as $landing) {
                $landingId = (int) ($landing['id'] ?? 0);
                if ($landingId > 0) {
                    // Verify it's a local landing
                    $checkStmt = $pdo->prepare("SELECT slug, type FROM landings WHERE id = ? LIMIT 1");
                    $checkStmt->execute([$landingId]);
                    $land = $checkStmt->fetch(PDO::FETCH_ASSOC);
                    if ($land && ($land['type'] ?? '') === 'local') {
                        return [
                            'type' => 'landing',
                            'id' => $landingId,
                            'slug' => $land['slug'] ?? null
                        ];
                    }
                }
            }

            // Also check for local offers in offers array
            $offers = $customSchema['offers'] ?? [];
            foreach ($offers as $offer) {
                $offerId = (int) ($offer['id'] ?? 0);
                if ($offerId > 0) {
                    $checkStmt = $pdo->prepare("SELECT is_local FROM offers WHERE id = ? LIMIT 1");
                    $checkStmt->execute([$offerId]);
                    if (((int) ($checkStmt->fetchColumn() ?? 0)) === 1) {
                        return [
                            'type' => 'offer',
                            'id' => $offerId,
                            'slug' => null
                        ];
                    }
                }
            }
        }
    } catch (\Throwable $e) {
        // Fall through to 404 on error
    }

    return null;
}

// === Referer fallback for Incognito/Private mode (no cookies) ===
// When a browser blocks cookies or is in Incognito mode, the orbitra_lo/orbitra_lp
// cookies are not sent with asset requests. Check HTTP_REFERER to recover the
// bundle ID from the preview URL (/offers/<id>/ or /lander/<slug>/) or from
// campaign context.
if ($uriPath !== null && $uriPath !== '/' && empty($_COOKIE['orbitra_lo']) && empty($_COOKIE['orbitra_lp'])) {
    $referer = $_SERVER['HTTP_REFERER'] ?? '';
    if ($referer !== '') {
        $refererPath = parse_url($referer, PHP_URL_PATH) ?? '';
        // Check for /offers/<id>/ pattern in referer
        if (preg_match('#^/offers/(\d+)/#', $refererPath, $refMatch)) {
            $offerId = (int) $refMatch[1];
            if ($offerId > 0 && orbitraOfferIsLocal($pdo, $offerId)) {
                serveOfferAsset($offerId, $uriPath);
                // If we get here, the asset wasn't found - fall through to 404
            }
        }
        // Check for /lander/<slug>/ pattern in referer
        elseif (preg_match('#^/lander/([a-z0-9_-]+)/#i', $refererPath, $refMatch)) {
            $landingSlug = $refMatch[1];
            try {
                $stmt = $pdo->prepare("SELECT id FROM landings WHERE slug = ? AND type = 'local' LIMIT 1");
                $stmt->execute([$landingSlug]);
                $landingId = $stmt->fetchColumn();
                if ($landingId !== false && (int) $landingId > 0) {
                    serveLandingAsset((int) $landingId, $uriPath);
                    // If we get here, the asset wasn't found - fall through to 404
                }
            } catch (\Throwable $e) {
                // Fall through to 404
            }
        }
        // NEW: Campaign context fallback - resolve campaign alias to landing/offer
        elseif ($campaignCtx = orbitraResolveCampaignContext($pdo, $refererPath)) {
            if ($campaignCtx['type'] === 'landing') {
                serveLandingAsset($campaignCtx['id'], $uriPath);
            } elseif ($campaignCtx['type'] === 'offer') {
                serveOfferAsset($campaignCtx['id'], $uriPath);
            }
            // If we get here, the asset wasn't found - fall through to 404
        }
    }
}

if (preg_match($staticExts, $uriPath)) {
    http_response_code(404);
    exit;
}

// Fetch Dest Header Check (Modern browsers tell us if they just want an image)
if (isset($_SERVER['HTTP_SEC_FETCH_DEST'])) {
    $dest = $_SERVER['HTTP_SEC_FETCH_DEST'];
    if (in_array($dest, ['image', 'style', 'script', 'font', 'manifest', 'video', 'audio', 'track'])) {
        http_response_code(404);
        exit;
    }
}
// =====================================================

if (empty($alias) && isset($_SERVER['REQUEST_URI'])) {
    $uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (preg_match('#^/r/([^/]+)$#', $uri, $matches)) {
        $alias = $matches[1];
    } elseif (preg_match('#^/([^/]+)$#', $uri, $matches)) {
        $candidate = $matches[1];
        $reservedPaths = ['admin', 'admin.php', 'api.php', 'click.php', 'postback.php', 'router.php', 'robots.txt', 'favicon.ico'];
        if (!in_array($candidate, $reservedPaths, true)) {
            $alias = $candidate;
        }
    }
}

// === Landing → Offer transition (Keitaro-compatible /?_lp=1) ===
// When a visitor clicks an offer link on a local landing, resolve the offer
// bound to their original click (remembered via cookie when the landing was
// shown) and redirect to it. Runs before campaign resolution so it works even
// on a bare "/?_lp=1" link without campaign parameters.
if (isset($_GET['_lp'])) {
    // A signed token wins over the cookie: it is the only thing a landing hosted
    // on another domain can carry, and it is proof rather than a claim. A bare
    // _subid is NOT accepted — accepting an unsigned click id from the URL would
    // let anyone attribute a visit to any click they like. A local landing that
    // carries the click in a cookie does not need _subid at all.
    // This block runs before the settings map is loaded, so the signing key is
    // read on its own rather than silently falling back to a constant — which
    // would make every token verifiable by anyone running Orbitra.
    $lpSecret = 'orbitra_secret';
    try {
        $lpSecretRow = $pdo->query("SELECT value FROM settings WHERE key = 'postback_key' LIMIT 1")->fetchColumn();
        if (is_string($lpSecretRow) && $lpSecretRow !== '') {
            $lpSecret = $lpSecretRow;
        }
    } catch (\Throwable $e) {
        // Falls back to the constant; a wrong key only rejects tokens, never accepts.
    }
    // Signed TEST transition (?_lp=1&_t=…): a test click has no clicks row to
    // resolve, so the normal path below cannot serve it. Validate the test
    // signature, take the offer the test visit bound (orbitra_offer cookie) or
    // an explicit ?offer_id=, and redirect without writing anything — the same
    // no-log rule the test visit itself follows.
    if (!empty($_GET['_t'])) {
        require_once __DIR__ . '/core/test_links.php';
        $lpTestCampaign = orbitraValidTestSignature((string) $_GET['_t'], $pdo, $lpSecret);
        if ($lpTestCampaign !== null) {
            $lpTestOfferId = 0;
            if (isset($_GET['offer_id']) && (int) $_GET['offer_id'] > 0) {
                $lpTestOfferId = (int) $_GET['offer_id'];
            } elseif (isset($_COOKIE['orbitra_offer']) && (int) $_COOKIE['orbitra_offer'] > 0) {
                $lpTestOfferId = (int) $_COOKIE['orbitra_offer'];
            }
            if ($lpTestOfferId <= 0) {
                // "After the click": the test visit bound no offer, only the
                // stream (signed cookie, bound to the test click id).
                $lpTestRef = !empty($_GET['_token']) ? (string) (verifyLpToken((string) $_GET['_token'], $lpSecret) ?? '') : '';
                if ($lpTestRef === '') {
                    $lpTestRef = (string) ($_COOKIE['orbitra_click'] ?? '');
                }
                $lpTestOfferId = orbitraPickDeferredOffer($pdo, orbitraLpStreamFromCookie($lpTestRef, $lpSecret), false);
            }
            if ($lpTestOfferId <= 0) {
                http_response_code(404);
                die('Test landing transition failed: no offer bound to the test click. Pass ?offer_id= or open the campaign test link first.');
            }
            $lpTestOffer = orbitraGetOfferDestination($pdo, (int) $lpTestOfferId);
            if (!$lpTestOffer || (empty($lpTestOffer['url']) && empty($lpTestOffer['is_local']))) {
                http_response_code(404);
                die('Test landing transition failed: offer not found.');
            }
            $lpTestClickId = 'test-' . generateUuid();
            // A test click has no row to update, but the landing's sub_id_N
            // still reach the offer URL so the test shows what a real visitor gets.
            [$lpTestParams] = orbitraMergeClickParamUpdates([], $_GET, orbitraLandingUpdatableParamKeys());
            if (!empty($lpTestOffer['is_local'])) {
                orbitraServeLocalOffer($pdo, (int) $lpTestOfferId, $lpTestClickId, $lpTestParams, ['postback_key' => $lpSecret]);
            }
            $lpTestUrl = applyOfferMacros($lpTestOffer['url'], $lpTestClickId, (int) $lpTestOfferId, $lpTestParams, [
                'ip'      => orbitraClientIp(),
                // The _geo override rides along from the test link; an empty
                // country leaves the {country} macro to the offer's own logic.
                'country' => (string) ($_GET['_geo'] ?? ''),
                'exit_url' => orbitraLandingExitUrl(),
            ]);
            renderRedirectResponse($lpTestOffer['redirect_type'] ?? 'redirect', $lpTestUrl);
            exit;
        }
        // An invalid _t falls through to the normal path, which answers
        // "original click not found" for lack of a row — the honest verdict
        // for a stale signature.
    }
    $lpClickId = '';
    if (!empty($_GET['_token'])) {
        $lpClickId = (string) (verifyLpToken((string) $_GET['_token'], $lpSecret) ?? '');
        if ($lpClickId === '') {
            http_response_code(400);
            die('Landing transition failed: the _token is invalid or has expired.');
        }
    }
    if ($lpClickId === '') {
        $lpClickId = $_COOKIE['orbitra_click'] ?? ($_COOKIE['subid'] ?? '');
    }
    if ($lpClickId === '') {
        http_response_code(400);
        die('Landing transition failed: original click not found. A landing on another domain must carry a signed _token (see docs/landing-pages.md); a local landing recovers the click from its cookie.');
    }

    $lpClick = null;
    try {
        $stmt = $pdo->prepare("SELECT * FROM clicks WHERE id = ? LIMIT 1");
        $stmt->execute([$lpClickId]);
        $lpClick = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (\Throwable $e) {
        $lpClick = null;
    }

    // Determine the offer: explicit ?offer_id=X wins, then the click's logged
    // offer, then the offer remembered in the cookie (covers stats-disabled).
    $lpOfferId = 0;
    if (isset($_GET['offer_id']) && (int) $_GET['offer_id'] > 0) {
        $lpOfferId = (int) $_GET['offer_id'];
    } elseif ($lpClick && (int) ($lpClick['offer_id'] ?? 0) > 0) {
        $lpOfferId = (int) $lpClick['offer_id'];
    } elseif (isset($_COOKIE['orbitra_offer']) && (int) $_COOKIE['orbitra_offer'] > 0) {
        $lpOfferId = (int) $_COOKIE['orbitra_offer'];
    }

    // Nothing bound yet: this is a stream configured to pick the offer after the
    // click, so the choice happens now, from the same weighted list the stream
    // would have used earlier.
    if ($lpOfferId === 0 && $lpClick && !empty($lpClick['stream_id'])) {
        $lpOfferId = orbitraPickDeferredOffer($pdo, (int) $lpClick['stream_id'], true);
    }
    // No clicks row to read the stream from (test link, "Collect clicks" off,
    // stats off, click still in the spool): the landing view left the stream
    // in a signed cookie bound to this click id.
    if ($lpOfferId === 0 && !$lpClick) {
        $lpOfferId = orbitraPickDeferredOffer($pdo, orbitraLpStreamFromCookie((string) $lpClickId, $lpSecret), false);
    }

    if ($lpOfferId <= 0) {
        http_response_code(404);
        die('Landing transition failed: no offer attached to this stream.');
    }

    $lpOffer = orbitraGetOfferDestination($pdo, (int) $lpOfferId);
    if (!$lpOffer || (empty($lpOffer['url']) && empty($lpOffer['is_local']))) {
        http_response_code(404);
        die('Landing transition failed: offer not found.');
    }

    // Restore tracking params from the original click for macro substitution.
    $lpParams = [];
    if ($lpClick && !empty($lpClick['parameters_json'])) {
        $decoded = json_decode($lpClick['parameters_json'], true);
        if (is_array($decoded)) {
            $lpParams = $decoded;
        }
    }

    // Keitaro parity: sub_id_1..sub_id_30 on the transition link update the
    // click. A landing that lets the visitor choose (product, plan, answer)
    // appends them — /?_lp=1&_token=…&sub_id_5=Blue — and the offer URL's
    // {sub_id_5} carries the choice to the network. The click row is updated
    // too, so reports and postback macros see the same value. Only the
    // visitor's own click can be touched: the click id above came from a
    // signed token or this browser's cookie, never from the URL. With stats
    // off there is no row to update, but the values still reach the offer URL.
    [$lpParams, $lpParamsChanged] = orbitraMergeClickParamUpdates($lpParams, $_GET, orbitraLandingUpdatableParamKeys());
    if ($lpClick && $lpParamsChanged) {
        try {
            $pdo->prepare("UPDATE clicks SET parameters_json = ? WHERE id = ?")
                ->execute([json_encode($lpParams, JSON_UNESCAPED_UNICODE), $lpClickId]);
        } catch (\Throwable $e) {
            // The redirect still carries the new values; only the stored copy is stale.
        }
    }

    // Attribute the click to whichever offer it ends up going to — either an
    // explicit override, or the one just picked for a stream that defers the
    // choice. Without this the click stays offer-less in reports and an incoming
    // conversion has nothing to credit.
    $lpShouldAttribute = $lpClick && $lpOfferId > 0 && $lpOfferId !== (int) ($lpClick['offer_id'] ?? 0);
    if ($lpShouldAttribute) {
        try {
            $pdo->prepare("UPDATE clicks SET offer_id = ? WHERE id = ?")->execute([$lpOfferId, $lpClickId]);
        } catch (\Throwable $e) {
            // non-critical
        }
    }

    // The landing→offer transition completes the Time-since-LP-click pair.
    // A JS/PHP client that knows how long the visitor spent on the landing
    // appends _lt (seconds): it backfills landing_at for clicks whose landing
    // view never went through this tracker (a pure KClient site with no
    // landing entity). A tracker-side landing_at (the authoritative serve
    // time) is never overwritten.
    $lpLandingBackfill = null;
    if (isset($_GET['_lt']) && preg_match('/^\d{1,6}$/', (string) $_GET['_lt'])) {
        $lpElapsed = min((int) $_GET['_lt'], 604800);
        if ($lpElapsed > 0) {
            $lpLandingBackfill = gmdate('Y-m-d H:i:s', time() - $lpElapsed);
        }
    }
    try {
        if ($lpLandingBackfill !== null) {
            $pdo->prepare("UPDATE clicks SET offer_at = datetime('now'), landing_at = COALESCE(landing_at, ?) WHERE id = ? AND offer_at IS NULL")
                ->execute([$lpLandingBackfill, $lpClickId]);
        } else {
            $pdo->prepare("UPDATE clicks SET offer_at = datetime('now') WHERE id = ? AND offer_at IS NULL")->execute([$lpClickId]);
        }
    } catch (\Throwable $e) {
        // non-critical
    }

    $lpUrl = applyOfferMacros($lpOffer['url'], $lpClickId, $lpOfferId, $lpParams, [
        'ip'      => $lpClick['ip'] ?? null,
        'country' => $lpClick['country'] ?? null,
    ] + orbitraTrackerContextFromClickRow($pdo, $lpClick ?? [], orbitraLandingExitUrl()));

    // A local offer is served from the tracker instead of the redirect — the
    // landing→offer click then lands on the offer's own uploaded page.
    if (!empty($lpOffer['is_local'])) {
        orbitraServeLocalOffer($pdo, $lpOfferId, $lpClickId, $lpParams, ['postback_key' => $lpSecret]);
    }

    renderRedirectResponse($lpOffer['redirect_type'] ?? 'redirect', $lpUrl);
    exit;
}

// === Direct "domain root = PWA store" (domains.pwa_landing_id) ===
// A domain bound to a PWA landing serves its store page straight from "/" —
// no campaign, no stream, no 302 into /lander/<slug>/ — so the install URL
// stays clean. The visit still becomes a real click, attributed to the
// archived system campaign (migration 47) with the landing as its landing, so
// funnel beacons, {lp_url} signing and the push subscription all attribute
// exactly like the campaign-served flow. Dispatch
// sits here because everything with a better claim has already answered:
// admin path, static assets, click API, pixel, postback, /lander/ and the
// /?_lp=1 transition (an offer button must never be swallowed by the store
// page). Campaign routing must also win whenever the URL is explicit about
// it — ?campaign=/?campaign_id=/?fallback_campaign_id= — mirroring how an
// explicit campaign_id beats the parked-domain setting.
$orbitraRootPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (!empty($domainPwaLandingId)
    && !empty($domainPwaRoot)
    && ($orbitraRootPath === '/' || $orbitraRootPath === '' || $orbitraRootPath === false)
    && empty($_GET['campaign']) && empty($_GET['campaign_id']) && empty($_GET['fallback_campaign_id'])
    && !isset($_GET['_lp'])) {
    // Validate the binding before anything is written: an archived landing,
    // a deleted folder or a config that lost its `pwa` key falls through to
    // the ordinary routing (same verdict an unbound domain gets).
    $domainPwa = null;
    try {
        $stmtPwa = $pdo->prepare("SELECT id, type, is_archived, slug, config_json FROM landings WHERE id = ? LIMIT 1");
        $stmtPwa->execute([(int) $domainPwaLandingId]);
        $domainPwa = $stmtPwa->fetch(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        $domainPwa = null;
    }
    $domainPwaOk = $domainPwa
        && ($domainPwa['type'] ?? '') === 'local'
        && (int) ($domainPwa['is_archived'] ?? 0) === 0
        && (string) ($domainPwa['slug'] ?? '') !== '';
    if ($domainPwaOk) {
        require_once __DIR__ . '/core/PwaLanding.php';
        $domainPwaOk = PwaLanding::isPwa($domainPwa);
    }
    unset($domainPwa);

    if ($domainPwaOk) {
        // The campaign flow loads the settings map further down; this block
        // only needs two of them, read on their own.
        $pwaSettings = [];
        try {
            foreach ($pdo->query("SELECT key, value FROM settings WHERE key IN ('stats_enabled', 'ignore_prefetch')") as $pwaSetRow) {
                $pwaSettings[$pwaSetRow['key']] = $pwaSetRow['value'];
            }
        } catch (\Throwable $e) {
            // Unreadable settings default to the same values the campaign flow assumes.
        }
        $pwaStatsEnabled = isset($pwaSettings['stats_enabled']) ? (int) $pwaSettings['stats_enabled'] : 1;

        if ($pwaStatsEnabled && !orbitraShouldSkipClickOnPrefetch($pwaSettings['ignore_prefetch'] ?? '1')) {
            // Organic clicks still attribute to a real campaign row: the
            // clicks table carries a genuine FK on campaign_id (enforced on
            // builds compiled with foreign keys on), so a bare 0 is not
            // portable. Migration 47 seeds the archived system campaign —
            // hidden from the campaigns table, present for attribution — and
            // it is recreated here if an operator ever deleted it. Without a
            // resolvable id the store still serves, just with no-click
            // macros ({subid} empty keeps the funnel beacons silent).
            $pwaOrganicId = 0;
            try {
                $pwaOrganicId = (int) $pdo->query("SELECT id FROM campaigns WHERE alias = 'orbitra-pwa-organic' LIMIT 1")->fetchColumn();
            } catch (\Throwable $e) {
                $pwaOrganicId = 0;
            }
            if ($pwaOrganicId === 0) {
                try {
                    $pdo->prepare("INSERT INTO campaigns (name, alias, token, is_archived, archived_at, state)
                        SELECT 'PWA organic (system)', 'orbitra-pwa-organic', 'organic', 1, datetime('now'), 'active'
                        WHERE NOT EXISTS (SELECT 1 FROM campaigns WHERE alias = 'orbitra-pwa-organic')")->execute();
                    $pwaOrganicId = (int) $pdo->query("SELECT id FROM campaigns WHERE alias = 'orbitra-pwa-organic' LIMIT 1")->fetchColumn();
                } catch (\Throwable $e) {
                    $pwaOrganicId = 0;
                }
            }

            // Same visitor capture the campaign flow runs — the click row wants
            // the same geo/device shape. No campaign uniqueness window or
            // browser debounce applies: the system campaign configures none,
            // and a "/" navigation is one request per visit.
            $pwaIp = orbitraClientIp();
            $pwaUserAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
            $pwaReferer = $_SERVER['HTTP_REFERER'] ?? '';
            $pwaGeo = getGeoData($pwaIp);
            $pwaDeviceType = getDeviceType($pwaUserAgent);
            $pwaClickId = generateUuid();
            $pwaParamsJson = json_encode(
                orbitraCollectClickParams($pdo, $_GET, $_COOKIE, null, true, $pwaOrganicId),
                JSON_UNESCAPED_UNICODE
            );

            if ($pwaOrganicId > 0) {
                if (!function_exists('orbitraBuildClickRow')) {
                    require_once __DIR__ . '/core/click_logger.php';
                }
                $pwaClickCtx = [
                    'click_id' => $pwaClickId,
                    'campaign_id' => $pwaOrganicId,
                    'offer_id' => null,
                    'stream_id' => null,
                    'source_id' => null,
                    'landing_id' => (int) $domainPwaLandingId,
                    'ip' => $pwaIp,
                    'user_agent' => $pwaUserAgent,
                    'referer' => $pwaReferer,
                    'country' => $pwaGeo['country_code'],
                    'country_code' => $pwaGeo['country_code'],
                    'region' => $pwaGeo['region'],
                    'city' => $pwaGeo['city'],
                    'latitude' => $pwaGeo['latitude'],
                    'longitude' => $pwaGeo['longitude'],
                    'zipcode' => $pwaGeo['zipcode'],
                    'timezone' => $pwaGeo['timezone'],
                    'device_type' => $pwaDeviceType,
                    'os' => detectOs($pwaUserAgent),
                    'browser' => detectBrowser($pwaUserAgent),
                    'language' => (extractLanguageCodes(detectAcceptLanguageRaw())[0] ?? 'Unknown'),
                    'accept_language_raw' => detectAcceptLanguageRaw(),
                    'parameters_json' => $pwaParamsJson,
                ];
                // Same honesty flags the campaign flow writes — computed BEFORE
                // the insert and written by it, one commit (load ТЗ part 2).
                require_once __DIR__ . '/core/ClickFlags.php';
                $pwaClickRow = orbitraBuildClickRow(orbitraMergeClickFlags(
                    $pwaClickCtx,
                    orbitraComputeClickFlags($pdo, $pwaIp, $pwaUserAgent, ['id' => $pwaOrganicId], 0, is_array($pwaGeo) ? $pwaGeo : [])
                ));
                if (orbitraPersistClick($pdo, $pwaClickRow)) {
                    orbitraMetaRememberBrowserClick($pdo, $pwaClickId, json_decode($pwaParamsJson, true) ?: []);
                }

                // The browser-check verdict row still needs the click to exist.
                orbitraBcPersistPending($pdo, $pwaClickId);

                // The cookies the funnel rides on: fresh attribution plus the
                // long-lived PWA cookie installed apps keep for weeks, and
                // orbitra_lp so the page's relative asset paths resolve through
                // serveLandingAsset() — identical to the click flow's landing
                // branch, orbitra_offer excepted (no stream, no offer yet).
                $pwaSecure = orbitraIsHttps();
                $pwaCookieOpts = ['expires' => time() + 86400, 'path' => '/', 'secure' => $pwaSecure, 'httponly' => false, 'samesite' => 'Lax'];
                setcookie('orbitra_click', $pwaClickId, $pwaCookieOpts);
                setcookie('subid', $pwaClickId, $pwaCookieOpts);
                setcookie('orbitra_lp', (string) $domainPwaLandingId, $pwaCookieOpts);
                setcookie('orbitra_pwa_click', $pwaClickId, ['expires' => time() + 2592000, 'path' => '/', 'secure' => $pwaSecure, 'httponly' => false, 'samesite' => 'Lax']);
                try {
                    $pdo->prepare("UPDATE clicks SET landing_at = datetime('now') WHERE id = ? AND landing_at IS NULL")->execute([$pwaClickId]);
                } catch (\Throwable $e) {
                    // Timing is a nice-to-have.
                }
            }

            orbitraServePwaRoot($pdo, $domainPwaLandingId, $pwaOrganicId > 0 ? $pwaClickId : '', $domainPwaOfferId);
            // orbitraServePwaRoot exits when it serves. Reaching this line
            // means the binding went stale between the check above and the
            // serve (deleted folder/archived landing): fall through with the
            // click already logged — a rare double-count the alternative
            // (serving a 404 to a working store) does not justify.
        }
        // A stats-disabled install or a prefetch probe falls through to the
        // normal routing without logging anything.
    }
    unset($domainPwaOk, $domainPwa);
}

// === Direct "domain root = static site" (domains.root_landing_id) ===
// Serves a multi-page local landing directly from "/" and its subpaths without
// /lander/<slug>/ prefixes. Tracker routes (admin, API, postback, click API,
// pixel, /lander/, /offers/, /?_lp=1), explicit ?campaign=/?campaign_id=,
// /r/<alias>, live single-segment campaign aliases and PWA root all keep
// winning above this block.
if (!empty($domainRootLandingId)
    && empty($_GET['campaign']) && empty($_GET['campaign_id']) && empty($_GET['fallback_campaign_id'])
    && !isset($_GET['_lp'])
    && !preg_match('#^/r/#', (string) ($uriPath ?? ''))) {
    $rootClaimedByAlias = false;
    if (!empty($alias)) {
        try {
            // Only a live campaign keeps its alias: an archived one answers
            // "Campaign not found." by itself, and must not take a site page
            // (or the site's own 404 page) down with it.
            $stmtAliasCheck = $pdo->prepare("SELECT 1 FROM campaigns WHERE alias = ? AND is_archived = 0 LIMIT 1");
            $stmtAliasCheck->execute([$alias]);
            $rootClaimedByAlias = (bool) $stmtAliasCheck->fetchColumn();
            $stmtAliasCheck->closeCursor();
        } catch (\Throwable $e) {
            $rootClaimedByAlias = false;
        }
    }
    if (!$rootClaimedByAlias) {
        // When Catch 404 is enabled with a default campaign, a missing site
        // path falls through to that campaign instead of returning a static 404.
        orbitraServeRootLanding($pdo, (int) $domainRootLandingId, (string) ($uriPath ?? '/'), !empty($domainHasCatch404));
    }
}

if (empty($alias) && !$directCampaignId) {
    die("Campaign not specified.");
}

$campaign = null;

// 1. Поиск кампании. Сначала по алиасу, затем по прямому ID (fallback для 404)
if (!empty($alias)) {
    $stmt = $pdo->prepare("SELECT * FROM campaigns WHERE alias = ? LIMIT 1");
    $stmt->execute([$alias]);
    $campaign = $stmt->fetch();
    $stmt->closeCursor();
}

if (!$campaign && $directCampaignId) {
    $stmt = $pdo->prepare("SELECT * FROM campaigns WHERE id = ? LIMIT 1");
    $stmt->execute([$directCampaignId]);
    $campaign = $stmt->fetch();
    $stmt->closeCursor();
}

if (!$campaign && $fallbackCampaignId) {
    $stmt = $pdo->prepare("SELECT * FROM campaigns WHERE id = ? LIMIT 1");
    $stmt->execute([$fallbackCampaignId]);
    $campaign = $stmt->fetch();
    $stmt->closeCursor();
}

if (!$campaign) {
    // Bug 2 (docs/TZ_SSL_CHAIN_AND_PRIVACY.md): scan protection. An unknown
    // alias/campaign used to answer "Campaign not found." with a 200 — an
    // unambiguous tracker signature for anyone probing the domain. With the
    // protection enabled the operator chooses what a probe sees: a 302 away,
    // a plain 404, or a blank 200. Service routes never reach this branch:
    // landing paths, local offers and the LeadForge handlers all exit earlier
    // in the router, /.well-known/acme-challenge/ is served by nginx, and the
    // panel / postbacks are separate entry files.
    $privacy = [];
    try {
        $stmtPrivacy = $pdo->query("SELECT key, value FROM settings WHERE key IN ('privacy_enabled', 'privacy_action', 'privacy_redirect_url')");
        foreach ($stmtPrivacy->fetchAll() as $pRow) {
            $privacy[$pRow['key']] = $pRow['value'];
        }
    } catch (\Throwable $e) {
        // Unreadable settings must not change what a visitor sees — fall
        // through to the default response below.
    }
    if (($privacy['privacy_enabled'] ?? '0') === '1') {
        $action = in_array(($privacy['privacy_action'] ?? 'redirect'), ['redirect', '404', 'blank'], true)
            ? $privacy['privacy_action']
            : 'redirect';
        if ($action === 'redirect') {
            $target = trim((string) ($privacy['privacy_redirect_url'] ?? ''));
            // A configured-but-invalid target degrades to a 404 rather than a
            // redirect to a broken URL — the api validates on save, this only
            // guards against a hand-edited settings row.
            if ($target !== '' && filter_var($target, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $target)) {
                header('Location: ' . $target, true, 302);
                exit;
            }
            http_response_code(404);
            exit;
        }
        if ($action === 'blank') {
            http_response_code(200);
            exit;
        }
        http_response_code(404);
        exit;
    }
    die("Campaign not found.");
}

// A campaign paused from the panel (state='disabled') stops serving right
// away — same visibility to a visitor as a deleted campaign, reversible from
// the campaigns table toggle. 'paused' is accepted for symmetry: the panel
// currently only writes active/disabled, but the value exists in the schema.
// Postbacks for clicks recorded before the stop are unaffected — the postback
// route is handled above and never reaches this branch.
$campaignState = strtolower((string) ($campaign['state'] ?? 'active'));
if ($campaignState === 'disabled' || $campaignState === 'paused') {
    http_response_code(503);
    die("Campaign is disabled.");
}
// Archived campaigns are gone for traffic purposes: answer 404, same as an
// unknown alias, so archived URLs stop being distinguishable from dead ones.
if ((int) ($campaign['is_archived'] ?? 0) === 1) {
    http_response_code(404);
    die("Campaign not found.");
}

$campaignId = $campaign['id'];

// === Social link preview: an enabled campaign answers social preview bots
// (facebookexternalhit, telegrambot, whatsapp, …) with a static og:* card
// instead of the click flow. Humans are never affected — no delay, no extra
// page. See core/SocialPreview.php.
require_once __DIR__ . '/core/SocialPreview.php';
if (orbitraSocialPreviewServe($pdo, $campaign, (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''))) {
    exit;
}

// 2. Сбор данных
$ip = orbitraClientIp();
$userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
$referer = $_SERVER['HTTP_REFERER'] ?? '';
$geoData = getGeoData($ip);
$country = $geoData['country_code'];
$countryCode = $geoData['country_code'];
$region = $geoData['region'];
$city = $geoData['city'];
$latitude = $geoData['latitude'];
$longitude = $geoData['longitude'];
$zipcode = $geoData['zipcode'];
$timezone = $geoData['timezone'];
$deviceType = getDeviceType($userAgent);
$os = detectOs($userAgent);
$browser = detectBrowser($userAgent);
$acceptLanguageRaw = detectAcceptLanguageRaw();
$languageCodes = extractLanguageCodes($acceptLanguageRaw);
$language = $languageCodes[0] ?? 'Unknown';
$clickId = generateUuid();



// Extra tracking parameters extraction (Keitaro standards).
// The full list — including the ad-network IDs cost import matches on and the
// Meta click identifiers CAPI needs — lives in core/ClickParams.php, shared with
// click.php so the two entry points cannot capture different things.
// ($_GET was healed at the top of the routing block — see the
// orbitraHealQueryString call before $alias is read.)
require_once __DIR__ . '/core/ClickParams.php';
$incomingParams = array_merge($_GET, $_POST);
// keepUndeclared: a visitor's own link — every parameter it carries is kept,
// so one added to the traffic source later still has its history.
$clickParams = orbitraCollectClickParams($pdo, $incomingParams, $_COOKIE, $campaign['source_id'] ?? null, true, (int) $campaignId, true);
// The address the visitor actually opened on the tracker: host, path and
// query. A domain whose campaign takes every path (catch_404) routes
// /any-unique-path to one campaign, and nothing else on the click kept that
// path — the domain column holds only the host. Capped so a junk URI cannot
// bloat the row.
if (!empty($_SERVER['HTTP_HOST'])) {
    $clickParams['request_url'] = substr(
        (orbitraIsHttps() ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . ($_SERVER['REQUEST_URI'] ?? '/'),
        0,
        2048
    );
}
// {tracker_campaign_name}, {referrer}, {exit_url}, {entry_url} — see core/OfferUrl.php.
$trackerMacroContext = [
    'campaign_id' => (int) $campaignId,
    'campaign_name' => (string) ($campaign['name'] ?? ''),
    'referrer' => (string) $referer,
    'user_agent' => (string) $userAgent,
    'device_type' => (string) $deviceType,
];

$parametersJson = json_encode($clickParams, JSON_UNESCAPED_UNICODE);

// Uniqueness is not probed here unconditionally. This block used to run
// orbitraFindUniquenessConflict() on every click and store the answer in
// $isUnique, which nothing read: the clicks row gets its uniq_* flags from
// orbitraComputeClickFlags(). The "Unique" stream filter reads the answer, so
// it is computed below — only for a campaign that has such a filter.

// Load system settings — ONLY the keys the click path consumes. The old
// SELECT * transferred every settings row per click; settings grows with
// installs (long macro lists, 2.0 AI presets, operator-edited blobs) and on
// the load stand the tracker measured ~50 ms per click on this query alone
// (DIAG_STEP1_FAIL follow-up). Keyed lookups are index seeks and never
// touch the blobs. Keep the list in step with the $settings[...] reads
// below.
$settings = [];
$stmtSets = $pdo->query("SELECT key, value FROM settings WHERE key IN ("
    . "'postback_key', 'stats_enabled', 'ignore_prefetch',"
    . " 'recaptcha_v2_site_key', 'recaptcha_v2_secret_key',"
    . " 'recaptcha_v3_site_key', 'recaptcha_v3_secret_key', 'recaptcha_v3_threshold',"
    . " 'turnstile_site_key', 'turnstile_secret_key',"
    // the whole $settings array is passed into the cloak pipeline:
    // orbitraBcMode (browser_check_mode — absent key reads as 'off' and
    // silently disables the browser check), orbitraCloakDecision
    // (bot_isp_list).
    . " 'browser_check_mode', 'bot_isp_list')");
foreach ($stmtSets->fetchAll() as $row) {
    $settings[$row['key']] = $row['value'];
}

// === Signed test link (?_t=…) ===
// A valid signature turns the visit into a test click: the full routing
// pipeline runs (so the operator sees exactly where traffic goes) but nothing
// is written — no clicks row, no uniqueness, no debounce. ?_geo= and ?_dbg=1
// ride on a valid signature only: without one they are ignored, so a visitor
// cannot rewrite their own country or read the campaign's stream structure.
$isTestClick = false;
$testGeoOverride = '';
if (isset($_GET['_t']) || isset($_GET['_geo']) || isset($_GET['_dbg'])) {
    require_once __DIR__ . '/core/test_links.php';
    $testSigCampaign = orbitraValidTestSignature((string) ($_GET['_t'] ?? ''), $pdo, (string) ($settings['postback_key'] ?? ''));
    if ($testSigCampaign !== null && (int) ($testSigCampaign['id'] ?? 0) === (int) $campaignId) {
        $isTestClick = true;
        if (isset($_GET['_geo']) && preg_match('/^[A-Za-z]{2}$/', (string) $_GET['_geo']) === 1) {
            // Overrides the resolved country BEFORE the visitor context is
            // built: stream filters, cloak country rules and {country} macros
            // all see the test country, exactly as a visitor from there would.
            $testGeoOverride = strtoupper((string) $_GET['_geo']);
            $country = $testGeoOverride;
            $countryCode = $testGeoOverride;
        }
    }
}

// Prefetch guard (ignore_prefetch): a speculative request is not counted as a
// click, but the campaign itself is served — killing the request here used to
// leave the browser showing the cached "Prefetch ignored." body instead of the
// landing until a manual refresh.
$isPrefetchRequest = orbitraShouldSkipClickOnPrefetch($settings['ignore_prefetch'] ?? '1');

// === BOT CHALLENGE VERIFICATION ===
$challengeType = $campaign['challenge_type'] ?? 'none';
if ($challengeType !== 'none') {
    $challengeSecret = $settings['postback_key'] ?? 'orbitra_secret';

    // Build query string without challenge fields to preserve original params
    $originalParams = array_diff_key($_GET, array_flip(['_ct', '_cs', '_challenge_ok']));
    $originalQs = http_build_query($originalParams);

    // Check if this is a POST with a valid challenge token
    $isVerifiedPost = false;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $postCt = $_POST['_ct'] ?? '';
        $postCs = $_POST['_cs'] ?? '';

        if (validateChallengeToken($postCt, $postCs, $challengeSecret, $campaignId)) {
            // Token is valid — verify the captcha response
            if (verifyChallengeResponse($challengeType, $settings, $_POST)) {
                $isVerifiedPost = true;
            } else {
                // Failed captcha — show challenge again
                [$ct, $cs] = generateChallengeToken($campaignId, $campaign['alias'] ?? '', $challengeSecret);
                renderChallengePage($campaign, $settings, $ct, $cs, $originalQs);
                exit;
            }
        }
    }

    if (!$isVerifiedPost) {
        // Not verified — show challenge page
        [$ct, $cs] = generateChallengeToken($campaignId, $campaign['alias'] ?? '', $challengeSecret);
        renderChallengePage($campaign, $settings, $ct, $cs, $originalQs);
        exit;
    }
}
// === END BOT CHALLENGE ===

// 3. Выбор потока (Keitaro Logic: Intercepting -> Regular -> Fallback)
$stmt = $pdo->prepare("SELECT * FROM streams WHERE campaign_id = ? AND is_active = 1 ORDER BY position ASC, id ASC");
$stmt->execute([$campaignId]);
$allStreams = $stmt->fetchAll();

// isBot() used to live here, defined and never called — it duplicated a check that
// CloakDetector::matchedBotList() already performs against the same bot_ips /
// bot_signatures tables, inside the cloak pipeline that actually runs. Removed
// rather than wired up: two copies of a blocklist check drift.

// Stream matching (streamMatchesFilters and its helpers) lives in core/stream_match.php,
// shared with the campaign simulator; required at the top of this file.


/**
 * The trace's destination preview: the same macro substitution the redirect
 * performs below ({clickid}/{subid}/{ip}/{country}, tracking params, offer
 * macros, leftover-{macro} strip, scheme fix) applied to a copy — the real
 * $finalUrl stays untouched for the actual redirect.
 */
function orbitraTestPreviewUrl(string $url, $offerIdToLog, string $offerUrlMacros, string $clickId, array $clickParams, string $ip, string $country, string $offerTransitionAbs = '', array $trackerContext = []): string
{
    if ($url === '') {
        return '';
    }
    $url = orbitraApplyTrackerContextMacros($url, $trackerContext, $clickParams);
    $url = str_replace(
        ['{clickid}', '{subid}', '{ip}', '{country}'],
        [$clickId, $clickId, urlencode($ip), urlencode($country)],
        $url
    );
    foreach ($clickParams as $key => $val) {
        $url = str_replace('{' . $key . '}', urlencode((string) $val), $url);
    }
    if ($offerTransitionAbs !== '') {
        // The trace must show the visitor's real path: {offer} in a landing
        // URL becomes the signed transition, not the advertiser's direct URL.
        $url = str_replace('{offer}', urlencode($offerTransitionAbs), $url);
    }
    if (!empty($offerIdToLog)) {
        $url = str_replace('{offer_id}', $offerIdToLog, $url);
        if ($offerTransitionAbs === '') {
            $url = str_replace('{offer}', urlencode($offerUrlMacros), $url);
        }
    }
    $url = (string) preg_replace('#\{[a-zA-Z0-9_]+\}#', '', $url);
    if (!preg_match('#^(https?:)?//#i', $url) && !preg_match('#^/#', $url) && !preg_match('#^(mailto|tel):#i', $url)) {
        $url = 'http://' . ltrim($url, '/');
    }
    return $url;
}

/**
 * The ?_dbg=1 answer: a standalone page explaining where THIS test click went
 * and why — every stream, every filter vote, the winning stream, the
 * destination with macros substituted. English on purpose: router-facing
 * answers ("Campaign is disabled.") are English, and the reader is the
 * operator who opened the panel-generated link.
 */
function orbitraRenderTestTrace(array $ctx): void
{
    $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

    $campaign = $ctx['campaign'];
    $visitor = $ctx['visitor'];
    $selected = $ctx['selected'];
    $selectedId = (int) ($selected['id'] ?? 0);

    // Names for the outcome block (offer / landing rows).
    $offerName = null;
    if (!empty($ctx['offer_id'])) {
        try {
            $stmt = $ctx['pdo']->prepare("SELECT name FROM offers WHERE id = ? LIMIT 1");
            $stmt->execute([(int) $ctx['offer_id']]);
            $offerName = $stmt->fetchColumn() ?: null;
            $stmt->closeCursor();
        } catch (\Throwable $ignored) {
        }
    }
    $landingName = null;
    if (!empty($ctx['landing_id'])) {
        try {
            $stmt = $ctx['pdo']->prepare("SELECT name FROM landings WHERE id = ? LIMIT 1");
            $stmt->execute([(int) $ctx['landing_id']]);
            $landingName = $stmt->fetchColumn() ?: null;
            $stmt->closeCursor();
        } catch (\Throwable $ignored) {
        }
    }

    $rows = '';
    foreach ($ctx['streams_trace'] as $st) {
        $isSelected = $st['id'] === $selectedId;
        $verdict = $isSelected
            ? '<span style="color:#16a34a;font-weight:700">SELECTED</span>'
            : ($st['matched']
                ? '<span style="color:#2563eb">passed</span>'
                : '<span style="color:#dc2626">rejected</span>');
        $filterLines = '';
        if ($st['filters'] === []) {
            $filterLines = '<div style="color:#64748b">no filters — always passes</div>';
        } else {
            foreach ($st['filters'] as $ft) {
                $color = $ft['result'] === 'match' ? '#16a34a' : ($ft['result'] === 'no-match' ? '#dc2626' : '#94a3b8');
                $note = $ft['note'] !== '' ? ' <i style="color:#94a3b8">(' . $e($ft['note']) . ')</i>' : '';
                $payload = $ft['payload'] !== '' ? ' <b>' . $e($ft['payload']) . '</b>' : '';
                $filterLines .= '<div style="margin:2px 0">'
                    . $e($ft['name']) . ' · ' . $e($ft['mode']) . $payload . ' → '
                    . '<span style="color:' . $color . ';font-weight:600">' . $e($ft['result']) . '</span>'
                    . $note . '</div>';
            }
        }
        $rows .= '<div style="border:1px solid #e2e8f0;border-radius:8px;padding:10px 14px;margin:8px 0">'
            . '<div style="display:flex;gap:10px;align-items:baseline;flex-wrap:wrap">'
            . '<b>#' . $e($st['id']) . ' ' . $e($st['name']) . '</b>'
            . '<span style="color:#64748b">' . $e($st['type']) . ' · ' . $e($st['schema']) . ' · filters: ' . $e($st['logic']) . '</span>'
            . '<span style="margin-left:auto">' . $verdict . '</span></div>'
            . '<div style="margin-top:6px;font-size:13px">' . $filterLines . '</div></div>';
    }
    if ($rows === '') {
        $rows = '<div style="color:#dc2626">No active streams on this campaign.</div>';
    }

    // Outcome text by destination kind.
    $outcome = [];
    if (!empty($ctx['action'])) {
        $outcome[] = 'stream action: <b>' . $e($ctx['action']) . '</b>';
    }
    if ($ctx['schema_type'] === 'cloak') {
        $outcome[] = 'cloak verdict: <b>' . ($ctx['cloak_safe'] ? 'safe page' : 'money page') . '</b>';
    }
    if (!empty($ctx['landing_id'])) {
        $outcome[] = 'landing <b>#' . $e($ctx['landing_id']) . ($landingName !== null ? ' ' . $e($landingName) : '') . '</b> (' . $e($ctx['landing_type'] ?: '?') . ')';
    }
    if (!empty($ctx['offer_id'])) {
        $outcome[] = 'offer <b>#' . $e($ctx['offer_id']) . ($offerName !== null ? ' ' . $e($offerName) : '') . '</b>';
    }
    if (!empty($ctx['final_url_raw'])) {
        $outcome[] = 'destination: <a href="' . $e($ctx['final_url']) . '" style="word-break:break-all">' . $e($ctx['final_url']) . '</a>'
            . ' <span style="color:#64748b">(' . $e($ctx['redirect_type']) . ', macros substituted with the test click id)</span>';
    } elseif ($ctx['landing_type'] === 'local' || $ctx['landing_type'] === 'action' || $ctx['landing_type'] === 'preload') {
        $outcome[] = 'destination: the landing is served by the tracker itself (' . $e($ctx['landing_type']) . ')';
    } else {
        $outcome[] = 'destination: <span style="color:#dc2626">none — the campaign has no URL to send the visitor to</span>';
    }
    $outcomeHtml = '<div style="margin:4px 0">' . implode('</div><div style="margin:4px 0">', $outcome) . '</div>';

    $geoNote = $ctx['test_geo_override'] !== ''
        ? ' <span style="color:#b45309">(overridden by _geo=' . $e($ctx['test_geo_override']) . ')</span>'
        : '';

    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Orbitra — routing trace</title></head>'
        . '<body style="font:14px/1.5 -apple-system,Segoe UI,Roboto,sans-serif;color:#0f172a;max-width:880px;margin:24px auto;padding:0 16px">'
        . '<h1 style="font-size:20px;margin:0 0 4px">Routing trace — test click</h1>'
        . '<div style="color:#64748b;margin-bottom:16px">Nothing was logged: no clicks row, no uniqueness, no debounce. Add <b>_geo=XX</b> to reroute as another country.</div>'
        . '<h2 style="font-size:15px;margin:16px 0 4px">Campaign</h2>'
        . '<div>#' . $e($campaign['id'] ?? '') . ' <b>' . $e($campaign['name'] ?? '') . '</b>'
        . ' · alias <b>/' . $e($campaign['alias'] ?? '') . '</b>'
        . ' · state ' . $e($campaign['state'] ?? 'active')
        . ' · rotation ' . $e($ctx['rotation']) . '</div>'
        . '<h2 style="font-size:15px;margin:16px 0 4px">Test visitor</h2>'
        . '<div>' . $e($visitor['ip'] ?? '') . ' · country <b>' . $e($ctx['country']) . '</b>' . $geoNote
        . ' · ' . $e($visitor['device'] ?? '') . ' / ' . $e($visitor['os'] ?? '') . ' / ' . $e($visitor['browser'] ?? '')
        . ' · lang ' . $e(is_array($visitor['languageCodes'] ?? null) ? implode(',', $visitor['languageCodes']) : '')
        . '</div>'
        . '<h2 style="font-size:15px;margin:16px 0 4px">Streams (in position order)</h2>'
        . $rows
        . '<h2 style="font-size:15px;margin:16px 0 4px">Outcome</h2>'
        . $outcomeHtml
        . '<div style="color:#64748b;margin-top:16px;font-size:13px">Test click id: ' . $e($ctx['click_id']) . '</div>'
        . '</body></html>';
    exit;
}

$selectedStream = null;

// Контекст посетителя для сопоставления фильтров потоков
// Uniqueness (the "Unique" stream filter): one indexed read, and only
// when some stream of this campaign actually filters on it.
$isUniqueForFilter = null;
if (orbitraStreamsNeedUniqueness($allStreams) && (int) ($campaign['uniqueness_hours'] ?? 0) > 0) {
    $isUniqueForFilter = !orbitraFindUniquenessConflict($pdo, (int) $campaignId, $ip, $userAgent, (int) $campaign['uniqueness_hours'], (string) ($campaign['uniqueness_method'] ?? ''));
}
$visitor = [
    'ip' => $ip,
    'country' => $country,
    'device' => $deviceType,
    'os' => $os,
    'browser' => $browser,
    'languageCodes' => $languageCodes,
    'userAgent' => $userAgent,
    'referer' => $referer,
    'params' => $clickParams,
    // Raw query (GET + POST) for the Parameter filter, which may name any key.
    'rawParams' => $incomingParams,
    'timezone' => $timezone,
    'isp' => $geoData['isp'] ?? '',
    'asn' => $geoData['asn'] ?? '',
    'carrier' => $geoData['carrier'] ?? '',
    'connectionType' => $geoData['connection_type'] ?? '',
    'isProxy' => $geoData['is_proxy'] ?? 0,
    'proxyType' => $geoData['proxy_type'] ?? '',
    'proxyThreat' => $geoData['proxy_threat'] ?? '',
    'proxyProvider' => $geoData['proxy_provider'] ?? '',
    'proxyFraudScore' => $geoData['proxy_fraud_score'] ?? null,
    'acceptLanguage' => $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '',
    // The global Bot ISP list, already loaded with the settings: the "Bot"
    // stream filter consults it (CloakDetector::detectBotFilter).
    'botIspList' => $settings['bot_isp_list'] ?? '',
    'isUnique' => $isUniqueForFilter,
];

// A cloak stream with "send clean visitors to the next stream" acts as a gate:
// a suspicious visitor is caught by it (and gets its safe page below), a clean
// one is treated as if the stream did not match, so selection carries on to
// the streams after it. Its verdict is computed here, at selection time —
// the only point where "the next stream" still exists.
$cloakGateCtx = [
    'ip' => $ip,
    'user_agent' => $userAgent,
    'asn' => $geoData['asn'] ?? '',
    'isp' => $geoData['isp'] ?? '',
    'is_proxy' => $geoData['is_proxy'] ?? 0,
    'proxy_type' => $geoData['proxy_type'] ?? '',
    'proxy_threat' => $geoData['proxy_threat'] ?? '',
    'proxy_provider' => $geoData['proxy_provider'] ?? '',
    'proxy_fraud_score' => $geoData['proxy_fraud_score'] ?? null,
    'accept_language' => $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '',
];
$streamSelectable = function ($s) use ($visitor, $pdo, $cloakGateCtx, $settings, $countryCode, $deviceType, $campaignId) {
    return streamMatchesFilters($s, $visitor, $pdo)
        && !orbitraCloakGatePassesThrough($s, $cloakGateCtx, $settings, (string) $countryCode, (string) $deviceType, $campaignId);
};

// Пытаемся найти перехватывающий
foreach ($allStreams as $stream) {
    if (($stream['type'] ?? 'regular') === 'intercepting') {
        if ($streamSelectable($stream)) {
            $selectedStream = $stream;
            break;
        }
    }
}

// Если не найден перехватывающий, отбираем обычные
if (!$selectedStream) {
    $regular = array_filter($allStreams, function ($s) use ($streamSelectable) {
        return ($s['type'] ?? 'regular') === 'regular' && $streamSelectable($s);
    });

    if (!empty($regular)) {
        if (($campaign['rotation_type'] ?? 'position') === 'weight') {
            // A visitor bound to a "keep for visitor" stream returns to it
            // (core/unseen_rotation.php); everyone else rolls the weights.
            $selectedStream = orbitraStickyStreamPick($regular, (int) $campaignId, 'selectWeightedItem', is_array($incomingParams ?? null) ? $incomingParams : []);
        } else {
            $selectedStream = reset($regular);
        }
    }
}

// Если не найден обычный, берем замыкающий
if (!$selectedStream) {
    foreach ($allStreams as $stream) {
        if (($stream['type'] ?? '') === 'fallback') {
            if ($streamSelectable($stream)) {
                $selectedStream = $stream;
                break;
            }
        }
    }
}

// Универсальная функция для выбора элемента с весами
function selectWeightedItem($items)
{
    if (empty($items))
        return null;
    $items = array_values(array_filter($items, function($it) {
        if (isset($it['state']) && ($it['state'] === 'disabled' || $it['state'] === 'paused')) return false;
        if (isset($it['is_active']) && ($it['is_active'] === false || $it['is_active'] === 0 || $it['is_active'] === '0')) return false;
        return true;
    }));
    if (empty($items))
        return null;
    $totalW = 0;
    foreach ($items as $it) {
        $w = (int) ($it['weight'] ?? 0);
        if ($w < 0) $w = 0;
        $totalW += $w;
    }
    if ($totalW > 0) {
        $rand = mt_rand(1, (int) $totalW);
        $curW = 0;
        foreach ($items as $item) {
            $curW += max(0, (int) ($item['weight'] ?? 0));
            if ($rand <= $curW) {
                return $item;
            }
        }
    }
    return reset($items);
}

// 4. Определение финального оффера/лендинга
$offerIdToLog = 0;
$landingIdToLog = null;
// Set when the visitor is sent to a URL that is not a catalog offer (stream
// "Direct URL", or an offer entry carrying its own url). Such a hop has no
// offer_id, so without this flag the reports' Clicks never counted it.
$directOfferToLog = false;
$finalUrl = '';
$offerRedirectType = 'redirect';
$landingRedirectType = 'redirect';
$actionToPerfrom = null;
$skipClickLogging = false;
$deferredSafeHtml = null;

if ($selectedStream) {
    $schemaType = $selectedStream['schema_type'] ?? 'redirect';
    $customSchema = json_decode($selectedStream['schema_custom_json'] ?? '{}', true);
    if (!is_array($customSchema))
        $customSchema = [];

    if ($schemaType === 'action') {
        $actionToPerfrom = $selectedStream['action_payload'] ?? 'do_nothing';
    } else if ($schemaType === 'landing_offer') {
        $selectedLanding = orbitraRotatePick($customSchema['landings'] ?? [], $customSchema, 'l', 'selectWeightedItem', (int) ($selectedStream['id'] ?? 0), is_array($incomingParams ?? null) ? $incomingParams : []);

        // "After the click" defers the choice to the moment the visitor leaves the
        // landing, so a slot that ran out of cap while they were reading is not
        // already burned on them. The click is logged without an offer and gets
        // one when /?_lp=1 fires.
        // Guarded on a landing: with none, there is no /?_lp=1 hop to come back
        // through, so a deferred offer would leave the click with nothing to
        // redirect to. A stream configured that way is misconfigured either
        // way; picking the offer now at least still sends the visitor somewhere.
        $deferOffer = ($selectedStream['offer_selection'] ?? 'before') === 'after'
            && $selectedLanding !== null;
        $selectedOffer = $deferOffer ? null : orbitraRotatePick(orbitraApplyOfferCaps($pdo, $customSchema['offers'] ?? []), $customSchema, 'o', 'selectWeightedItem', (int) ($selectedStream['id'] ?? 0), is_array($incomingParams ?? null) ? $incomingParams : []);

        if ($selectedOffer)
            $offerIdToLog = $selectedOffer['id'] ?? 0;
        if ($selectedLanding)
            $landingIdToLog = $selectedLanding['id'] ?? null;

        $landingType = null;
        $landingUrl = null;
        $landingAction = null;
        $landingActionType = '';
        $offerUrl = null;

        if ($landingIdToLog) {
            $stmt = $pdo->prepare("SELECT type, url, action_payload, action_type, redirect_type FROM landings WHERE id = ?");
            $stmt->execute([$landingIdToLog]);
            $land = $stmt->fetch();
            $stmt->closeCursor();
            if ($land) {
                $landingType = $land['type'];
                $landingUrl = $land['url'];
                $landingAction = $land['action_payload'];
                $landingActionType = $land['action_type'] ?? '';
                $landingRedirectType = $land['redirect_type'] ?? 'redirect';
            }
        }

        if ($offerIdToLog) {
            $off = orbitraGetOfferDestination($pdo, (int) $offerIdToLog);
            if ($off) {
                $offerUrl = $off['url'];
                $offerRedirectType = $off['redirect_type'] ?? 'redirect';
            }
        }

        if ($landingType === 'redirect' && !empty($landingUrl)) {
            $finalUrl = $landingUrl;
            $offerRedirectType = $landingRedirectType;
        } else if (!empty($offerUrl) && ($landingType === null || $landingType === 'redirect')) {
            $finalUrl = $offerUrl;
        }
    } else if ($schemaType === 'cloak') {
        // Load shared click-logging module (needed for orbitraCloakDecision)
        require_once __DIR__ . '/core/click_logger.php';

        // Cloaking: route suspicious visitors (bots / moderators / datacenter traffic)
        // to a safe page, real visitors to the money page. The detector's verdict is
        // computed once here; the chosen branch reuses the same landing/offer serving
        // logic as the landing_offer and redirect schemas.

        // Compute cloak routing decision using shared function (W1)
        $jsFailure = (string) ($_GET['_ocjf'] ?? '');
        $cloakDecision = orbitraCloakDecision(
            $customSchema,
            [
                'ip' => $ip,
                'user_agent' => $userAgent,
                'asn' => $geoData['asn'] ?? '',
                'isp' => $geoData['isp'] ?? '',
                'is_proxy' => $geoData['is_proxy'] ?? 0,
                'proxy_type' => $geoData['proxy_type'] ?? '',
                'proxy_threat' => $geoData['proxy_threat'] ?? '',
                'proxy_provider' => $geoData['proxy_provider'] ?? '',
                'proxy_fraud_score' => $geoData['proxy_fraud_score'] ?? null,
                'accept_language' => $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '',
            ] + orbitraCloakVisitorHeaders(),
            $settings,
            (string) $countryCode,
            (string) $deviceType,
            $jsFailure
        );

        $cloakShowSafe = $cloakDecision['show_safe'];
        $cloakVerdict = $cloakDecision['verdict'];
        $cloakReasons = $cloakDecision['reasons'];
        $skipClickLogging = $cloakDecision['skip_click_log'];

        // Keep error_log logging for post-mortems (spec: logCloakEvent stays as-is)
        $cloakVisitorCtx = [
            'ip' => $ip,
            'user_agent' => $userAgent,
            'asn' => $geoData['asn'] ?? '',
            'isp' => $geoData['isp'] ?? '',
        ];
        if ($cloakVerdict) {
            logCloakEvent(
                strtoupper($cloakVerdict),
                $campaignId ?? '?',
                $selectedStream['id'] ?? '?',
                $cloakVisitorCtx,
                $cloakReasons,
                $cloakDecision['sensitivity']
            );
        }

        // Optional active step: a visitor who passed the passive layers still has to
        // prove it runs a real browser before the money page is served. See
        // renderCloakJsChallenge(). Off by default — it adds a round trip.
        // A DNS-verified search crawler (SEO-shield mode) skips the challenge:
        // it IS a crawler, no JS probe will ever make it more of one.
        $jsChallengeEnabled = filter_var($customSchema['js_challenge'] ?? false, FILTER_VALIDATE_BOOL);
        if (!$cloakShowSafe && $jsChallengeEnabled && empty($cloakDecision['verified_search_bot'])) {
            $cloakSecret = $settings['postback_key'] ?? 'orbitra_secret';
            $jsToken = $_GET['_ocj'] ?? '';
            $jsSig   = $_GET['_ocs'] ?? '';

            if (!validateCloakJsToken($jsToken, $jsSig, $cloakSecret, $campaignId)) {
                // Not yet verified: show the safe page and probe in the background.
                [$newToken, $newSig] = generateCloakJsToken($campaignId, $cloakSecret);
                $nextParams = array_diff_key($_GET, array_flip(['_ocj', '_ocs', '_ocjf', '_ocb']));
                $nextParams['_ocj'] = $newToken;
                $nextParams['_ocs'] = $newSig;
                $nextUrl = '?' . http_build_query($nextParams);

                $webdriverParams = array_diff_key($nextParams, array_flip(['_ocj', '_ocs']));
                $webdriverParams['_ocjf'] = 'webdriver';
                $webdriverUrl = '?' . http_build_query($webdriverParams);

                // The preloader has its own per-stream setting (js_challenge_html,
                // issue #18). safe_html stays the fallback so campaigns saved before
                // the dedicated setting existed keep showing the same page.
                $challengeHtml = '';
                if (isset($customSchema['js_challenge_html']) && $customSchema['js_challenge_html'] !== '') {
                    $challengeHtml = (string) $customSchema['js_challenge_html'];
                } elseif (isset($customSchema['safe_html']) && $customSchema['safe_html'] !== '') {
                    $challengeHtml = (string) $customSchema['safe_html'];
                } else {
                    $challengeHtml = '<!DOCTYPE html><html><head><meta charset="utf-8">'
                        . '<title>Welcome</title></head><body><h1>Page</h1>'
                        . '<p>Content is loading.</p></body></html>';
                }
                renderCloakJsChallenge(
                    $challengeHtml,
                    $nextUrl,
                    $webdriverUrl,
                    orbitraBcMode($settings) !== 'off' && orbitraBcStreamAllows($customSchema)
                );
                exit;
            }
        }

        if ($cloakShowSafe) {
            // --- Safe page ---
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
                $stmt = $pdo->prepare("SELECT type, url, action_payload, action_type, redirect_type FROM landings WHERE id = ?");
                $stmt->execute([$safeLandingId]);
                $safeLand = $stmt->fetch();
                $stmt->closeCursor();
                if ($safeLand) {
                    $landingIdToLog = $safeLandingId;
                    $landingType = $safeLand['type'];
                    $landingUrl = $safeLand['url'];
                    $landingAction = $safeLand['action_payload'];
                    $landingActionType = $safeLand['action_type'] ?? '';
                    $landingRedirectType = $safeLand['redirect_type'] ?? 'redirect';
                    if ($landingType === 'redirect' && !empty($landingUrl)) {
                        $finalUrl = $landingUrl;
                        $offerRedirectType = $landingRedirectType;
                    }
                }
                if (!$safeLand) {
                    $deferredSafeHtml = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Welcome</title></head><body><h1>Page</h1><p>Content is loading.</p></body></html>';
                }
            } elseif ($safeMode === 'offer' && $safeOfferId > 0) {
                // A local offer as the white page: mark it as the click's offer
                // and let the direct local-offer branch at the redirect stage
                // serve the uploaded archive inline, with the same macros and
                // orbitra_lo cookie handling a money-page offer gets.
                if (orbitraOfferIsLocal($pdo, $safeOfferId)) {
                    $offerIdToLog = $safeOfferId;
                } else {
                    $deferredSafeHtml = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Welcome</title></head><body><h1>Page</h1><p>Content is loading.</p></body></html>';
                }
            } elseif ($safeMode === 'url' && !empty($customSchema['safe_url'])) {
                $finalUrl = (string) $customSchema['safe_url'];
            } else {
                // Defer output until after the optional click insert. Enabled
                // no-log streams skip that insert; an explicit false keeps the
                // checkbox reversible even for inline HTML safe pages.
                $deferredSafeHtml = isset($customSchema['safe_html']) && $customSchema['safe_html'] !== ''
                    ? $customSchema['safe_html']
                    : '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Welcome</title></head><body><h1>Page</h1><p>Content is loading.</p></body></html>';
            }
        } else {
            // --- Money page --- behaves like the landing_offer schema: a weighted landing
            // and/or offer selection. Falls back to a plain redirect if only an offer is set.
            $selectedLanding = orbitraRotatePick($customSchema['landings'] ?? [], $customSchema, 'l', 'selectWeightedItem', (int) ($selectedStream['id'] ?? 0), is_array($incomingParams ?? null) ? $incomingParams : []);
            // "behaves like the landing_offer schema" was true of everything here
            // except this: the money page used to pick the offer eagerly and
            // ignore offer_selection outright, so the setting did nothing on a
            // cloak stream even once the editor exposed it. Same rule, same
            // landing guard — and the /?_lp=1 handler already resolves a
            // deferred offer for any stream, cloak included, so nothing else
            // needs to change for the hop to complete.
            $deferOffer = ($selectedStream['offer_selection'] ?? 'before') === 'after'
                && $selectedLanding !== null;
            $selectedOffer = $deferOffer ? null : orbitraRotatePick(orbitraApplyOfferCaps($pdo, $customSchema['offers'] ?? []), $customSchema, 'o', 'selectWeightedItem', (int) ($selectedStream['id'] ?? 0), is_array($incomingParams ?? null) ? $incomingParams : []);
            if ($selectedOffer) {
                $offerIdToLog = $selectedOffer['id'] ?? 0;
            }
            if ($selectedLanding) {
                $landingIdToLog = $selectedLanding['id'] ?? null;
            }

            if ($landingIdToLog) {
                $stmt = $pdo->prepare("SELECT type, url, action_payload, action_type, redirect_type FROM landings WHERE id = ?");
                $stmt->execute([$landingIdToLog]);
                $land = $stmt->fetch();
                $stmt->closeCursor();
                if ($land) {
                    $landingType = $land['type'];
                    $landingUrl = $land['url'];
                    $landingAction = $land['action_payload'];
                    $landingActionType = $land['action_type'] ?? '';
                    $landingRedirectType = $land['redirect_type'] ?? 'redirect';
                }
            }
            if ($offerIdToLog) {
                $off = orbitraGetOfferDestination($pdo, (int) $offerIdToLog);
                if ($off) {
                    $offerUrl = $off['url'];
                    $offerRedirectType = $off['redirect_type'] ?? 'redirect';
                }
            }

            if ($landingType === 'redirect' && !empty($landingUrl)) {
                $finalUrl = $landingUrl;
                $offerRedirectType = $landingRedirectType;
            } else if (!empty($offerUrl) && ($landingType === null || $landingType === 'redirect')) {
                $finalUrl = $offerUrl;
            }
        }
    } else { // redirect
        if (!empty($customSchema['direct_url']) || ($customSchema['redirect_mode'] ?? '') === 'direct_url') {
            $directUrl = trim((string) ($customSchema['direct_url'] ?? ''));
            if ($directUrl !== '') {
                $finalUrl = $directUrl;
                $offerUrl = $directUrl;
                $directOfferToLog = true;
                $offerRedirectType = $customSchema['redirect_type'] ?? 'redirect';
            }
        }

        if (empty($finalUrl)) {
            $selectedOffer = orbitraRotatePick(orbitraApplyOfferCaps($pdo, $customSchema['offers'] ?? []), $customSchema, 'o', 'selectWeightedItem', (int) ($selectedStream['id'] ?? 0), is_array($incomingParams ?? null) ? $incomingParams : []);

            // Support direct URL inside offers array or lookup from offers table
            if ($selectedOffer) {
                if (!empty($selectedOffer['url'])) {
                    $finalUrl = $selectedOffer['url'];
                    $offerUrl = $selectedOffer['url'];
                    $directOfferToLog = true;
                    $offerRedirectType = $selectedOffer['redirect_type'] ?? 'redirect';
                } else {
                    $offerIdToLog = $selectedOffer['id'] ?? 0;
                }
            } else {
                $offerIdToLog = orbitraOfferCapSingle($pdo, (int) ($selectedStream['offer_id'] ?? 0));
            }

            if ($offerIdToLog && empty($finalUrl)) {
                $offer = orbitraGetOfferDestination($pdo, (int) $offerIdToLog);
                if ($offer) {
                    $finalUrl = $offer['url'];
                    $offerUrl = $offer['url'];
                    $offerRedirectType = $offer['redirect_type'] ?? 'redirect';
                }
            }
        }
    }
}

// 5. Логирование клика
$statsEnabled = isset($settings['stats_enabled']) ? (int) $settings['stats_enabled'] : 1;

$streamIdToLog = $selectedStream['id'] ?? null;
$sourceIdToLog = $campaign['source_id'] ?? null;

// Browser Debounce: collapse duplicate background requests fired within a
// 2-second window. Keyed by ip + user agent — IP alone collapsed different
// people behind one mobile carrier NAT, and the second visitor used to get a
// redirect carrying a freshly generated subid with no clicks row behind it,
// so their conversions had nothing to attach to. On a hit the stored click id
// is reused before the redirect step: the row is not rewritten, the stream
// and offer chosen above stay as they are (same browser, window from the
// click_debounce_seconds setting, 2 s by default, 0 = every request its own
// row — the "each request recorded separately" load-test mode).
// A test click never debounces: it has no row to reuse, and consecutive test
// opens must each see the full routing.
if (!function_exists('orbitraFindDebounceDuplicate')) {
    require_once __DIR__ . '/core/click_logger.php';
}
$debounceWindow = orbitraClickDebounceSeconds($pdo);
// ?exit=1 (Keitaro-compatible): a backfix / exit hop of a visitor who already
// has a click carries that click instead of a new one — same reuse path as a
// debounce hit, so nothing below writes a row. See orbitraExitVisitClickId().
$exitVisitId = $isTestClick ? null : orbitraExitVisitClickId($pdo, $_GET, $_COOKIE);
if ($exitVisitId !== null && !$isPrefetchRequest) {
    orbitraApplyExitVisitUpdates($pdo, $exitVisitId, $_GET);
}
$debounceId = $exitVisitId ?? (($isTestClick || $debounceWindow === 0)
    ? null
    : orbitraFindDebounceDuplicate($pdo, (int) $campaignId, $ip, $userAgent, $debounceWindow));
$isDebounced = $debounceId !== null;
if ($isDebounced) {
    $clickId = $debounceId;
}

// Stream-level "Collect clicks": the stream still serves its destination,
// but the visit never reaches the stats — the same skip path prefetch and the
// cloak safe page use. No clicks row also means no sub_id: conversions from
// this stream have nothing to attach to, which is the point for white pages.
$streamCollectsClicks = !$selectedStream || (int) ($selectedStream['collect_clicks'] ?? 1) === 1;

// A prefetch hit serves the campaign but never reaches the stats. A test
// click is the same idea one level up: serve everything, record nothing.
if ($statsEnabled && !$isDebounced && !$isPrefetchRequest && !$skipClickLogging && $streamCollectsClicks && !$isTestClick) {
    // Build click row using shared module
    $clickCtx = [
        'click_id' => $clickId,
        'campaign_id' => $campaignId,
        'offer_id' => $offerIdToLog,
        'direct_offer' => $directOfferToLog,
        'stream_id' => $streamIdToLog,
        'source_id' => $sourceIdToLog,
        'landing_id' => $landingIdToLog,
        'ip' => $ip,
        'user_agent' => $userAgent,
        'referer' => $referer,
        'country' => $country,
        'country_code' => $countryCode,
        'region' => $region,
        'city' => $city,
        'latitude' => $latitude,
        'longitude' => $longitude,
        'zipcode' => $zipcode,
        'timezone' => $timezone,
        'device_type' => $deviceType,
        'os' => $os,
        'browser' => $browser,
        'language' => $language,
        'accept_language_raw' => $acceptLanguageRaw,
        'parameters_json' => $parametersJson,
        'domain' => $_SERVER['HTTP_HOST'] ?? '',
        // Connection data for EVERY click, not only cloak streams: the geo
        // lookup already resolved it (ASN / IP2Proxy databases), it just was
        // never stored, so ISP / ASN / proxy read "-" on every non-cloak click.
        // A cloak stream's own context below still overrides these.
        'isp' => !in_array(trim((string) ($geoData['isp'] ?? '')), ['', '-'], true) ? (string) $geoData['isp'] : null,
        'asn' => !in_array(trim((string) ($geoData['asn'] ?? '')), ['', '-'], true) ? (string) $geoData['asn'] : null,
        'proxy_type' => !in_array(trim((string) ($geoData['proxy_type'] ?? '')), ['', '-'], true) ? (string) $geoData['proxy_type'] : null,
        'carrier' => (string) ($geoData['carrier'] ?? ''),
        'connection_type' => (string) ($geoData['connection_type'] ?? ''),
    ];

    // Add cloak observability fields for cloak streams (W1)
    if (isset($cloakDecision) && $schemaType === 'cloak') {
        $cloakClickCtx = orbitraCloakClickContext($cloakDecision, $geoData ?? []);
        $clickCtx = array_merge($clickCtx, $cloakClickCtx);
    } elseif (!empty($streamIdToLog) && isset($GLOBALS['orbitraBotFilterHits'][(int) $streamIdToLog])) {
        // The stream was chosen because its "Bot" filter judged the visit a
        // bot: log the signals, so "everything goes to bots" is explainable
        // from the click log instead of a mystery.
        $clickCtx = array_merge($clickCtx, orbitraBotFilterClickContext($GLOBALS['orbitraBotFilterHits'][(int) $streamIdToLog]));
    }

    // Load shared click-logging module if not already loaded (moved from cloak section)
    if (!function_exists('orbitraBuildClickRow')) {
        require_once __DIR__ . '/core/click_logger.php';
    }

    // Honesty flags for the report metrics (bots/proxies/uniqueness) are
    // computed BEFORE the insert and written by the same INSERT — one commit,
    // one set of pages in the WAL (load ТЗ part 2: the separate post-insert
    // UPDATE doubled every click's disk write).
    require_once __DIR__ . '/core/ClickFlags.php';
    $clickCtx = orbitraMergeClickFlags(
        $clickCtx,
        orbitraComputeClickFlags($pdo, $ip, $userAgent, $campaign ?? [], $streamIdToLog ?? 0, is_array($geoData ?? null) ? $geoData : [])
    );

    $clickCtx['campaign'] = $campaign ?: []; // its price is the click's spend
    $clickRow = orbitraBuildClickRow($clickCtx);

    // Persist click using shared module
    if (orbitraPersistClick($pdo, $clickRow)) {
        orbitraMetaRememberBrowserClick($pdo, $clickId, $clickParams);
    }

    // The browser-check verdict row still needs the click to exist.
    orbitraBcPersistPending($pdo, $clickId);
    orbitraRememberExitClick((string) $clickId);
} elseif ($statsEnabled && !$isDebounced && !$isPrefetchRequest && !$isTestClick && ($skipClickLogging || !$streamCollectsClicks)) {
    // Click was suppressed - record it for visibility (W3.3)
    // This covers dont_record_safe_clicks=true and collect_clicks=0 cases
    if (!function_exists('orbitraRecordSuppressedHit')) {
        require_once __DIR__ . '/core/click_logger.php';
    }

    $verdict = 'unknown';
    $reasons = '';

    if (isset($cloakDecision) && $schemaType === 'cloak') {
        $verdict = $cloakDecision['verdict'] ?? 'unknown';
        $reasons = !empty($cloakDecision['reasons']) ? implode(',', $cloakDecision['reasons']) : '';
    }

    orbitraRecordSuppressedHit(
        $pdo,
        (int) $campaignId,
        $streamIdToLog,
        $verdict,
        $reasons
    );
}

// The absolute, signed landing→offer transition — what {offer} resolves to
// whenever the destination hands the link to a page that lives on another
// host (redirect landing URL params; preload pages get <base href> pointing
// at the remote origin). Absolute on purpose: a relative path would resolve
// against the landing's own domain. Built once here, after the schema
// branches have chosen the landing and before the _dbg trace and the
// redirect, so every consumer (trace, {offer} in a landing URL) sees the
// same link. Local/action landings build their own relative link inside
// applyLandingMacros — their HTML is served from this domain.
$lpTransitionAbs = '';
if (!empty($landingIdToLog) && in_array((string) ($landingType ?? ''), ['redirect', 'preload'], true)) {
    $lpHostOut = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if ($lpHostOut !== '') {
        $lpTransitionAbs = (orbitraIsHttps() ? 'https' : 'http') . '://' . $lpHostOut
            . '/index.php?_lp=1&_token=' . rawurlencode(issueLpToken($clickId, $settings['postback_key'] ?? 'orbitra_secret'));
        if ($isTestClick && !empty($_GET['_t'])) {
            // The test signature rides along, keeping the hop no-log.
            $lpTransitionAbs .= '&_t=' . rawurlencode((string) $_GET['_t']);
            if ($testGeoOverride !== '') {
                $lpTransitionAbs .= '&_geo=' . rawurlencode($testGeoOverride);
            }
        }
        if (!empty($offerIdToLog)) {
            $lpTransitionAbs .= '&offer_id=' . (int) $offerIdToLog;
        }
    }
}

// ?_dbg=1 on a valid test link: answer with the routing trace instead of
// sending the visitor anywhere. Placed after the destination was resolved but
// before anything is served or the no-stream die, so every destination kind
// (redirect, action, cloak branch, no streams at all) is covered by one page.
if ($isTestClick && ($_GET['_dbg'] ?? '') === '1') {
    orbitraRenderTestTrace([
        'campaign' => $campaign,
        'visitor' => $visitor,
        'country' => $country,
        'test_geo_override' => $testGeoOverride,
        'streams_trace' => orbitraTraceStreams($allStreams, $visitor, $pdo),
        'selected' => $selectedStream,
        'rotation' => (string) ($campaign['rotation_type'] ?? 'position'),
        'offer_id' => $offerIdToLog,
        'landing_id' => $landingIdToLog,
        'landing_type' => $landingType ?? null,
        'final_url_raw' => $finalUrl,
        'final_url' => orbitraTestPreviewUrl(
            (string) $finalUrl,
            $offerIdToLog,
            orbitraResolveOfferUrlMacros($offerUrl ?? '', $clickId, $offerIdToLog, $clickParams ?? [], ['ip' => $ip, 'country' => $country] + $trackerMacroContext),
            $clickId,
            $clickParams ?? [],
            (string) $ip,
            (string) $country,
            $lpTransitionAbs,
            $trackerMacroContext
        ),
        'redirect_type' => $offerRedirectType,
        'action' => $actionToPerfrom,
        'schema_type' => (string) ($selectedStream['schema_type'] ?? 'redirect'),
        'cloak_safe' => isset($cloakShowSafe) ? $cloakShowSafe : null,
        'click_id' => $clickId,
        'pdo' => $pdo,
    ]);
}

if (!$selectedStream) {
    die("Do nothing.");
}

if ($deferredSafeHtml !== null) {
    header('Content-Type: text/html; charset=utf-8');
    echo $deferredSafeHtml;
    exit;
}

// 6. Редирект или Выполнение действия
if ($actionToPerfrom) {
    // A stream action stores "type" or "type:payload" — the second form carries
    // the text, HTML or target campaign id the action needs.
    $streamActionType = $actionToPerfrom;
    $streamActionPayload = '';
    if (strpos($actionToPerfrom, ':') !== false) {
        [$streamActionType, $streamActionPayload] = explode(':', $actionToPerfrom, 2);
    }
    if (trim($streamActionType) === 'show_html') {
        $streamActionPayload = orbitraInjectMetaMatching($streamActionPayload, $pdo, (string) $clickId);
    }
    performTrackerAction($streamActionType, $streamActionPayload);
} else {
    $offerUrlMacros = orbitraResolveOfferUrlMacros(
        $offerUrl ?? '', $clickId, $offerIdToLog, $clickParams ?? [],
        ['ip' => $ip, 'country' => $country] + $trackerMacroContext
    );

    // Remember this click so a landing's offer link (/?_lp=1) can resolve the
    // bound offer later. Must be set before any landing output.
    if (!empty($landingIdToLog) && !headers_sent()) {
        $lpSecure = orbitraIsHttps();
        $lpCookieOpts = ['expires' => time() + 86400, 'path' => '/', 'secure' => $lpSecure, 'httponly' => false, 'samesite' => 'Lax'];
        setcookie('orbitra_click', $clickId, $lpCookieOpts);
        setcookie('subid', $clickId, $lpCookieOpts);
        if (!empty($offerIdToLog)) {
            setcookie('orbitra_offer', (string) $offerIdToLog, $lpCookieOpts);
        } elseif (!empty($deferOffer) && !empty($streamIdToLog)) {
            // "After the click": no offer yet, so /?_lp=1 needs the stream —
            // and must find it even when this click leaves no clicks row.
            // An orbitra_offer left by an earlier "Before the click" visit
            // would outrank the stream on a row-less click and send the
            // visitor to that old offer, so it goes.
            setcookie('orbitra_offer', '', ['expires' => time() - 3600] + $lpCookieOpts);
            $lpStreamSecret = (string) ($settings['postback_key'] ?? '');
            setcookie('orbitra_lp_stream', orbitraLpStreamCookieValue(
                (string) $clickId, (int) $streamIdToLog, $lpStreamSecret !== '' ? $lpStreamSecret : 'orbitra_secret'
            ), $lpCookieOpts);
        }
        // Time-since-LP-click starts here: remember when the landing was shown.
        // Every landing type counts — a redirect landing hands the visitor to an
        // external page whose offer link (signed /?_lp=1) closes the same pair.
        try {
            $pdo->prepare("UPDATE clicks SET landing_at = datetime('now') WHERE id = ? AND landing_at IS NULL")->execute([$clickId]);
        } catch (\Throwable $e) {
            // Timing is a nice-to-have.
        }
        // Lets serveLandingAsset() find the files behind this page's relative
        // paths, which the browser will request from the domain root.
        if (($landingType ?? '') === 'local') {
            setcookie('orbitra_lp', (string) $landingIdToLog, $lpCookieOpts);
            // The landing is the page in play now — a leftover offer cookie from
            // an earlier visit would steal its asset requests.
            setcookie('orbitra_lo', '', ['expires' => time() - 3600, 'path' => '/']);
        }
    }

    if (isset($landingType) && $landingType !== 'redirect') {
        if ($landingType === 'local') {
            // A PWA landing (config_json.pwa) must answer from its own
            // /lander/<slug>/ scope: that folder IS the manifest scope, and
            // Chrome only offers the install prompt to a page inside it. The
            // cookies written above ride on this 302, so the served page's
            // macros resolve the click exactly as an inline page would.
            require_once __DIR__ . '/core/PwaLanding.php';
            try {
                $pwaStmt = $pdo->prepare("SELECT slug, config_json FROM landings WHERE id = ? LIMIT 1");
                $pwaStmt->execute([$landingIdToLog]);
                $pwaRow = $pwaStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            } catch (\Throwable $e) {
                $pwaRow = [];
            }
            if (PwaLanding::isPwa($pwaRow) && (string) ($pwaRow['slug'] ?? '') !== '') {
                // Installed PWAs reopen for weeks — keep a long-lived
                // attribution cookie beside the standard 24h one; the lander
                // route prefers the fresh orbitra_click when both exist.
                setcookie('orbitra_pwa_click', $clickId, ['expires' => time() + 2592000, 'path' => '/', 'secure' => orbitraIsHttps(), 'httponly' => false, 'samesite' => 'Lax']);
                header('Location: /lander/' . rawurlencode((string) $pwaRow['slug']) . '/', true, 302);
                exit;
            }

            // Resolves through single-nested folders and drops statcache — the
            // very first click after an upload must find the files too.
            $landingDir = orbitraLandingContentDir(orbitraLandingDir($pdo, $landingIdToLog));

            // Fetch landing slug for <base> tag injection (Incognito fix)
            $landingSlug = '';
            try {
                $slugStmt = $pdo->prepare("SELECT slug FROM landings WHERE id = ? LIMIT 1");
                $slugStmt->execute([$landingIdToLog]);
                $landingSlug = (string) ($slugStmt->fetchColumn() ?? '');
            } catch (\Throwable $e) {
                $landingSlug = '';
            }

            if (file_exists($landingDir . '/index.php')) {
                require_once __DIR__ . '/core/PhpLanding.php';
                if (!PhpLanding::enabled($pdo)) {
                    // The file is there but the feature is off — say so instead of
                    // serving source or a blank page.
                    http_response_code(503);
                    header('Content-Type: text/plain; charset=utf-8');
                    echo 'This landing is written in PHP, which is disabled on this tracker. '
                        . 'Enable it in Settings -> General -> "Allow PHP landings" if you trust its code.';
                    exit;
                }

                // A hung landing otherwise occupies a PHP-FPM worker until the
                // server's own limit, which on a small box means the site stops
                // answering. set_time_limit is disallowed inside the landing itself.
                @set_time_limit(PhpLanding::timeout($pdo));

                // Keitaro-compatible: the click is reachable as $rawClick->get('...').
                // 'offer' matches the HTML {offer} macro: the signed transition,
                // so parameters appended to it (sub_id_N, offer_id) reach the tracker.
                $lpOfferVar = '/index.php?_lp=1&_token=' . rawurlencode(issueLpToken($clickId, $settings['postback_key'] ?? 'orbitra_secret'));
                $rawClick = new OrbitraRawClick(array_merge(
                    $clickParams ?? [],
                    [
                        'click_id' => $clickId,
                        'subid' => $clickId,
                        'campaign_id' => $campaignId ?? null,
                        'offer_id' => $offerIdToLog,
                        'landing_id' => $landingIdToLog,
                        'offer' => $lpOfferVar,
                    ]
                ));

                ob_start();
                require $landingDir . '/index.php';
                $landingOutput = ob_get_clean();
                $processed = applyLandingMacros(
                    $landingOutput,
                    $clickId,
                    $offerIdToLog,
                    $offerUrlMacros,
                    $clickParams ?? [],
                    issueLpToken($clickId, $settings['postback_key'] ?? 'orbitra_secret')
                );
                // Text A/B tests: swap the tested text for this visit's variant
                // (core/TextTests.php). Never touches the landing's files.
                require_once __DIR__ . '/core/TextTests.php';
                $processed = orbitraApplyTextTests($pdo, $processed, $landingIdToLog, $clickId);
                // Inject <base> tag so assets resolve correctly in Incognito/Private mode
                echo orbitraInjectPopup(orbitraInjectLpTimer(orbitraInjectBaseTag(orbitraRewriteAssetPaths($processed), '/lander/' . ($landingSlug !== '' ? htmlspecialchars($landingSlug, ENT_QUOTES) : $landingIdToLog) . '/'), $clickId), $clickId);
            } else if (file_exists($landingDir . '/index.html')) {
                $processed = applyLandingMacros(
                    file_get_contents($landingDir . '/index.html'),
                    $clickId,
                    $offerIdToLog,
                    $offerUrlMacros,
                    $clickParams ?? [],
                    issueLpToken($clickId, $settings['postback_key'] ?? 'orbitra_secret')
                );
                // Text A/B tests: swap the tested text for this visit's variant
                // (core/TextTests.php). Never touches the landing's files.
                require_once __DIR__ . '/core/TextTests.php';
                $processed = orbitraApplyTextTests($pdo, $processed, $landingIdToLog, $clickId);
                // Inject <base> tag so assets resolve correctly in Incognito/Private mode
                echo orbitraInjectPopup(orbitraInjectLpTimer(orbitraInjectBaseTag(orbitraRewriteAssetPaths($processed), '/lander/' . ($landingSlug !== '' ? htmlspecialchars($landingSlug, ENT_QUOTES) : $landingIdToLog) . '/'), $clickId), $clickId);
            } else {
                die("Local landing files not found in " . $landingDir);
            }
            exit;
        } else if ($landingType === 'action') {
            $payload = applyLandingMacros(
                (string) $landingAction,
                $clickId,
                $offerIdToLog,
                $offerUrlMacros,
                $clickParams ?? [],
                issueLpToken($clickId, $settings['postback_key'] ?? 'orbitra_secret')
            );
            // An HTML action IS a landing being shown by the tracker, so it
            // gets the same dwell timer an uploaded landing does. The other
            // action types (redirect, 404, plain text, hand-off to another
            // campaign) have no page to spend time on.
            if (($landingActionType ?? '') === 'show_html') {
                $payload = orbitraInjectPopup(orbitraInjectLpTimer($payload, $clickId), $clickId);
            }
            performTrackerAction($landingActionType ?? '', $payload);
        } else if ($landingType === 'preload') {
            // {offer} must be the ABSOLUTE transition here: the served page
            // carries <base href="$url"> pointing at the remote host, so a
            // relative link would resolve against the landing's own domain.
            $url = str_replace(
                ['{clickid}', '{offer_id}', '{offer}'],
                [$clickId, $offerIdToLog, $lpTransitionAbs !== '' ? $lpTransitionAbs : $offerUrlMacros],
                $landingUrl
            );
            // The page is fetched by the server and handed to the visitor, so it
            // goes through the same guard as the "curl_proxy" offer type — and
            // with timeouts, so an unresponsive upstream cannot hold a worker.
            require_once __DIR__ . '/core/url_guard.php';
            $page = orbitraUrlGuardFetch($url, [
                CURLOPT_USERAGENT => $userAgent,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT => 8,
            ], 'orbitraUrlGuardResolve');
            if ($page['reason'] !== '' || $page['error'] !== '' || $page['body'] === '') {
                // What cannot be vetted or fetched falls back to a plain redirect.
                header('Location: ' . $url, true, 302);
                exit;
            }
            $html = $page['body'];

            $baseTag = '<base href="' . htmlspecialchars($url) . '">';
            $htmlWithBase = preg_replace('/<head>/i', "<head>\n" . $baseTag, $html, 1);
            if ($htmlWithBase === $html) {
                $htmlWithBase = $baseTag . "\n" . $html;
            }
            echo orbitraInjectMetaMatching($htmlWithBase, $pdo, (string) $clickId);
            exit;
        }
    }

    // A selected landing is always the destination, regardless of whether an
    // offer is attached to the stream. Local / action / preload landings were
    // already served above; redirect landings (and any landing carrying a URL)
    // redirect here. This makes "landing only" streams work without an offer.
    if (!$finalUrl && !empty($landingIdToLog) && !empty($landingUrl)) {
        $finalUrl = $landingUrl;
        // The destination is the landing rather than the offer, so the landing's
        // own redirect method (http/js/meta_refresh/double_meta) applies on the final hop.
        $offerRedirectType = $landingRedirectType;
    }

    // A landing on another domain cannot read this tracker's cookies, so its
    // offer link has nothing to identify the visitor with. Hand it a signed
    // token (and the raw subid, which Keitaro-shaped snippets expect) that
    // /?_lp=1 will accept in the cookie's place. This runs for EVERY redirect
    // landing: the schema branches fold the landing URL into $finalUrl long
    // before the catch-all above, so guarding the append on "!$finalUrl"
    // (the original shape) left every landing_offer / cloak stream without
    // the pair — the docs promise it since v0.9.3.4.
    if (!empty($landingIdToLog) && ($landingType ?? '') === 'redirect' && $finalUrl !== '' && strpos($finalUrl, '_token=') === false) {
        $lpSecretOut = $settings['postback_key'] ?? 'orbitra_secret';
        $lpPair = '_subid=' . rawurlencode($clickId)
            . '&_token=' . rawurlencode(issueLpToken($clickId, $lpSecretOut));
        // A test click rides its signature along, so the landing's
        // /?_lp=1 hop (and tracking.js, which forwards query params to the
        // Click API) stays test-mode too: nothing gets logged downstream.
        if ($isTestClick && !empty($_GET['_t'])) {
            $lpPair .= '&_t=' . rawurlencode((string) $_GET['_t']);
            if ($testGeoOverride !== '') {
                $lpPair .= '&_geo=' . rawurlencode($testGeoOverride);
            }
        }
        // Insert before the fragment — appending after "#anchor" would hide
        // the pair from the landing's server side entirely.
        $lpAnchorPos = strpos($finalUrl, '#');
        if ($lpAnchorPos === false) {
            $finalUrl .= (strpos($finalUrl, '?') === false ? '?' : '&') . $lpPair;
        } else {
            $lpHead = substr($finalUrl, 0, $lpAnchorPos);
            $finalUrl = $lpHead . (strpos($lpHead, '?') === false ? '?' : '&') . $lpPair . substr($finalUrl, $lpAnchorPos);
        }
    }

    // Default behavior is redirect. Use redirect=0 for debug/integration checks.
    $shouldRedirect = ($_GET['redirect'] ?? '1') !== '0';

    // A direct local offer has no URL to redirect to — its uploaded page IS the
    // destination and is served below, so an empty URL must not die on the way
    // there. This is what makes "Direct Local Offer" streams (and a local offer
    // picked as the cloak Safe Page) reachable at all.
    $pendingLocalOffer = $shouldRedirect && !empty($offerIdToLog) && orbitraOfferIsLocal($pdo, $offerIdToLog);
    if (!$finalUrl && !$pendingLocalOffer) {
        die("URL not found.");
    }

    // A NULL url on the picked offer (e.g. a direct local offer reached this
    // point) must not leak into the macro substitution below.
    if ($finalUrl === null) {
        $finalUrl = '';
    }

    // Подстановка макросов.
    //
    // Direct-URL macros: the stream editor tells the user that {subid}, {clickid},
    // {country}, {ip} and {sub_id_1}..{sub_id_30} work in a direct destination URL,
    // so all of them have to be substituted here — {subid} used to travel to the
    // affiliate network as the literal string.
    $finalUrl = orbitraApplyTrackerContextMacros((string) $finalUrl, $trackerMacroContext, $clickParams ?? []);
    $finalUrl = str_replace(
        ['{clickid}', '{subid}', '{ip}', '{country}'],
        [$clickId, $clickId, urlencode((string) $ip), urlencode((string) $country)],
        $finalUrl
    );

    // Replace all extracted tracking parameters (e.g. {sub_id_1}, {keyword})
    if (!empty($clickParams)) {
        foreach ($clickParams as $key => $val) {
            $finalUrl = str_replace('{' . $key . '}', urlencode((string) $val), $finalUrl);
        }
    }

    if ($offerIdToLog) {
        $finalUrl = str_replace('{offer_id}', $offerIdToLog, $finalUrl);
    }
    if ($lpTransitionAbs !== '') {
        // {offer} inside a landing's URL: the absolute signed transition, so
        // the landing's CTA hops back through the tracker (funnel counted,
        // sub_id_N / offer_id appended to it work). urlencode() because the
        // link travels as a parameter value on the landing's own URL.
        $finalUrl = str_replace('{offer}', urlencode($lpTransitionAbs), $finalUrl);
    } elseif ($offerIdToLog) {
        // A {offer} in a non-landing destination (direct URL stream) keeps the
        // old meaning: the configured offer's own URL.
        $finalUrl = str_replace('{offer}', urlencode($offerUrlMacros), $finalUrl);
    }

    // Drop macros the click carried no value for ("{utm_term}" and friends):
    // the "Add All Tracking Parameters" preset can add more macros than the
    // traffic source actually sends, and a literal "{...}" traveling to the
    // affiliate network breaks its sub-id parsing. Keitaro cleans leftovers
    // the same way.
    $finalUrl = preg_replace('#\{[a-zA-Z0-9_]+\}#', '', $finalUrl);

    // Ensure URL has a scheme (http/https) to prevent relative redirects back to the index
    if ($finalUrl !== '' && !preg_match('#^(https?:)?//#i', $finalUrl) && !preg_match('#^/#', $finalUrl) && !preg_match('#^(mailto|tel):#i', $finalUrl)) {
        $finalUrl = 'http://' . ltrim($finalUrl, '/');
    }

    // A local offer replaces the redirect: the visitor stays on the tracker and
    // gets the offer's uploaded page inline (same machinery as local landings).
    if ($shouldRedirect && !empty($offerIdToLog) && orbitraOfferIsLocal($pdo, $offerIdToLog)) {
        orbitraServeLocalOffer($pdo, $offerIdToLog, $clickId, $clickParams ?? [], $settings);
    }

    if ($shouldRedirect) {
        renderRedirectResponse($offerRedirectType, $finalUrl);
    } else {
        header('Content-Type: application/json');
        header('Access-Control-Allow-Origin: *');
        echo json_encode([
            'status' => 'ok',
            'click_id' => $clickId,
            'url' => $finalUrl,
            'redirect_type' => $offerRedirectType,
        ]);
    }
    exit;
}
