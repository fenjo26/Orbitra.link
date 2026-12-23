<?php
// core/ReferrerDimension.php
//
// The "Referrer domain" and "Referrer" report dimensions: which site, and
// which page of it, the click came from. Browsers trim a cross-site Referer to
// the bare origin unless the site allows more, so for many sources the page is
// just the home page — the domain is still right.

/** The page without its query string and fragment: those differ on every visit
 *  (?h=…, ?utm_…) and would put each click into a row of its own. */
function orbitraReferrerPage(?string $referrer): ?string
{
    $referrer = trim((string) $referrer);
    if ($referrer === '') {
        return null;
    }
    $page = substr($referrer, 0, strcspn($referrer, '?#'));
    if (preg_match('~^([a-z][a-z0-9+.\-]*)://([^/]+)(.*)$~is', $page, $m) !== 1) {
        return $page !== '' ? $page : null;
    }
    return strtolower($m[1]) . '://' . strtolower($m[2]) . ($m[3] !== '' ? $m[3] : '/');
}

/** The site: host in lower case, without port and "www.". */
function orbitraReferrerDomain(?string $referrer): ?string
{
    // The same few referrers repeat on every click of a report.
    static $seen = [];
    if ($referrer !== null && isset($seen[$referrer])) {
        return $seen[$referrer];
    }
    if (count($seen) > 5000) {
        $seen = [];
    }
    $page = orbitraReferrerPage($referrer);
    if ($page === null || preg_match('~^[a-z][a-z0-9+.\-]*://(?:[^/@]*@)?(\[[^\]]+\]|[^/:]+)~', $page, $m) !== 1) {
        return null;
    }
    $host = rtrim($m[1], '.');
    if (strncmp($host, 'www.', 4) === 0) {
        $host = substr($host, 4);
    }
    if ($host === '') {
        return null;
    }
    return $seen[$referrer] = $host;
}

/** Makes both available to SQL on this connection. */
function orbitraRegisterReferrerSql(PDO $pdo): void
{
    if (method_exists($pdo, 'createFunction')) {
        $pdo->createFunction('orbitra_internal_move', 'orbitraIsInternalMove', 2);
    } else {
        $pdo->sqliteCreateFunction('orbitra_internal_move', 'orbitraIsInternalMove', 2);
    }
    foreach (['orbitra_channel' => 'orbitraReferrerChannel', 'orbitra_referrer_page' => 'orbitraReferrerPage', 'orbitra_referrer_domain' => 'orbitraReferrerDomain'] as $name => $fn) {
        if (method_exists($pdo, 'createFunction')) {
            $pdo->createFunction($name, $fn, 1);
        } else {
            $pdo->sqliteCreateFunction($name, $fn, 1);
        }
    }
}

/**
 * The click's referrer, as {referrer} resolves it: the page a site integration
 * (kclient, tracking.js) saw comes first, because the request header of such a
 * click is the landing itself; the header is the source for campaign links.
 *
 * A click with page_url came from such a script. If the script saw no referrer,
 * there was none (typed in, an app): the header names the site's own page and
 * must not stand in for it.
 */
function orbitraReferrerSql(string $table = 'clicks'): string
{
    $param = static fn(string $key): string => "CASE WHEN json_valid($table.parameters_json) THEN NULLIF(json_extract($table.parameters_json, '\$.$key'), '') END";
    return 'COALESCE(' . $param('se_referrer') . ', CASE WHEN (' . $param('page_url') . ") IS NULL THEN NULLIF($table.referer, '') END)";
}

/**
 * 1 (an int: SQLite would get a PHP bool as text) when the click is a move between pages of one site: without "one click
 * per visit" the script registers every opened page as a click of its own.
 */
function orbitraIsInternalMove(?string $referrer, ?string $page): int
{
    $from = orbitraReferrerDomain($referrer);
    $to = orbitraReferrerDomain($page);
    if ($from === null || $to === null) {
        return 0;
    }
    if ($from === $to || str_ends_with($from, '.' . $to)) {
        return 1;
    }
    // shop.com → blog.shop.com too, but google.com → sites.google.com is a search.
    return str_ends_with($to, '.' . $from) && orbitraReferrerChannel($from) === 'site' ? 1 : 0;
}

/** Kind of site a visitor came from. */
function orbitraReferrerChannel(?string $domain): string
{
    if ($domain === null || $domain === '') {
        return 'direct';
    }
    // No referrer, but the link carries a tag: a QR code, a flyer, a messenger.
    if ($domain === '#tag') {
        return 'tagged';
    }
    $d = '.' . $domain;
    if ($domain === '#email' || preg_match('/^\.(e\.mail|mail|webmail|outlook|com\.google\.android\.gm)(\.|$)/', $d)) {
        return 'email';
    }
    // AI first: gemini.google.com is not Google Search.
    if (preg_match('/\.(chatgpt\.com|openai\.com|perplexity\.ai|claude\.ai|gemini\.google\.com|copilot\.microsoft\.com|deepseek\.com|grok\.com|you\.com|poe\.com)$/', $d)) {
        return 'ai';
    }
    // Mail and other services of a search company are not its search.
    if (!preg_match('/^\.(docs|drive|accounts|classroom)\./', $d)
        && preg_match('/\.(google|bing|yandex|ya|duckduckgo|yahoo|baidu|seznam|naver|ecosia|startpage|qwant|rambler|sogou|search\.brave|googlequicksearchbox)(\.[a-z]{2,3}){0,2}$/', $d)) {
        return 'search';
    }
    if (preg_match('/\.(facebook\.com|fb\.com|instagram\.com|t\.co|twitter\.com|x\.com|vk\.com|ok\.ru|t\.me|telegram\.org|tiktok\.com|youtube\.com|pinterest\.[a-z.]+|reddit\.com|linkedin\.com|lnkd\.in|threads\.net|quora\.com|whatsapp\.com)$/', $d)) {
        return 'social';
    }
    return 'site';
}
