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
    $page = orbitraReferrerPage($referrer);
    if ($page === null || preg_match('~^[a-z][a-z0-9+.\-]*://(?:[^/@]*@)?(\[[^\]]+\]|[^/:]+)~', $page, $m) !== 1) {
        return null;
    }
    $host = rtrim($m[1], '.');
    if (strncmp($host, 'www.', 4) === 0) {
        $host = substr($host, 4);
    }
    return $host !== '' ? $host : null;
}

/** Makes both available to SQL on this connection. */
function orbitraRegisterReferrerSql(PDO $pdo): void
{
    foreach (['orbitra_referrer_page' => 'orbitraReferrerPage', 'orbitra_referrer_domain' => 'orbitraReferrerDomain'] as $name => $fn) {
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
 */
function orbitraReferrerSql(string $table = 'clicks'): string
{
    return "COALESCE(CASE WHEN json_valid($table.parameters_json) THEN NULLIF(json_extract($table.parameters_json, '\$.se_referrer'), '') END, NULLIF($table.referer, ''))";
}
