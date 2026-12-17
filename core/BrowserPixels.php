<?php
/**
 * Browser pixel: the tracker puts a click's Meta / TikTok pixel code on the
 * pages it serves for it — local landings, local offers (including LeadForge
 * offer pages and their thank-you page), action HTML — and hands the same code
 * to tracking.js on external landings. One landing or offer works with a
 * different pixel in every campaign or ad account; nobody edits the page when
 * the ad account changes.
 *
 * Which pixels, both at once (deduplicated by id):
 *   1. the campaign's: campaign_pixels rows with browser_pixel = 1 and
 *      is_active = 1 (a Pixel Vault profile attached to the campaign carries
 *      the switch; migration 100). No token needed.
 *   2. the link's: a pixel id in the click URL, Keitaro-style — ?pixel=,
 *      ?pixel_id=, ?pixelid=, ?fbpixel=, ?fb_pixel= for Meta (digits),
 *      ?tt_pixel=, ?ttpixel=, ?tiktok_pixel= for TikTok. One campaign, many ad
 *      accounts, each ad carrying its own pixel. Events: PageView + Lead.
 *
 * Events (a profile fires those in its "Events" list):
 *   - PageView: every served page;
 *   - Lead (Meta) / SubmitForm (TikTok): when a form on the page is submitted,
 *     once per click (fired again on the next page if the submit navigated away
 *     before the request left), and on load of a thank-you page
 *     (thank_you.php / success.php of a bundle, see index.php
 *     orbitraRunBundlePhp) or when tracking.js reports a lead.
 *     eventID is "<click id>_lead" — the id the server-side CAPI event of a
 *     "lead" postback carries — so every copy, browser or server, counts once.
 * Purchase and other money events stay server-side (postback → CAPI).
 *
 * A pixel id already present in the page (pasted by hand, or by a Keitaro-
 * style {pixel} macro) is not injected a second time.
 */

const ORBITRA_LINK_PIXEL_PARAMS = [
    'facebook' => ['pixel', 'pixel_id', 'pixelid', 'fbpixel', 'fb_pixel'],
    'tiktok' => ['tt_pixel', 'ttpixel', 'tiktok_pixel'],
];

function orbitraBrowserPixelIdValid(string $type, string $id): bool
{
    return $type === 'facebook'
        ? preg_match('/^\d{8,20}$/', $id) === 1
        : preg_match('/^[A-Z0-9]{10,30}$/', $id) === 1;
}

/** The campaign's Pixel Vault / campaign pixels with the browser switch on. */
function orbitraBrowserPixelsForCampaign(PDO $pdo, int $campaignId): array
{
    static $cache = [];
    if ($campaignId <= 0) {
        return [];
    }
    $key = spl_object_id($pdo) . ':' . $campaignId;
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $out = [];
    try {
        $stmt = $pdo->prepare("SELECT type, pixel_id, events FROM campaign_pixels
            WHERE campaign_id = ? AND is_active = 1 AND browser_pixel = 1 AND type IN ('facebook', 'tiktok')
            ORDER BY id");
        $stmt->execute([$campaignId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $type = (string) $r['type'];
            $id = trim((string) ($r['pixel_id'] ?? ''));
            if (!orbitraBrowserPixelIdValid($type, $id)) {
                continue;
            }
            $events = array_values(array_filter(array_map('trim', explode(',', (string) ($r['events'] ?? 'PageView,Lead')))));
            $out[] = ['type' => $type, 'pixel_id' => $id, 'events' => $events ?: ['PageView', 'Lead']];
        }
    } catch (\Throwable $e) {
        $out = []; // migration 100 not applied yet
    }
    return $cache[$key] = $out;
}

/** Pixels named in the click's own link parameters. */
function orbitraBrowserPixelsFromParams(array $params): array
{
    $out = [];
    foreach (ORBITRA_LINK_PIXEL_PARAMS as $type => $keys) {
        foreach ($keys as $k) {
            $id = trim((string) ($params[$k] ?? ''));
            if ($id !== '' && orbitraBrowserPixelIdValid($type, $id)) {
                $out[] = ['type' => $type, 'pixel_id' => $id, 'events' => ['PageView', 'Lead']];
            }
        }
    }
    return $out;
}

/** Campaign pixels + link pixels, one entry per id (the campaign's settings win). */
function orbitraBrowserPixelsCollect(PDO $pdo, int $campaignId, array $params): array
{
    $seen = [];
    $out = [];
    foreach (array_merge(orbitraBrowserPixelsForCampaign($pdo, $campaignId), orbitraBrowserPixelsFromParams($params)) as $p) {
        $k = $p['type'] . ':' . $p['pixel_id'];
        if (!isset($seen[$k])) {
            $seen[$k] = true;
            $out[] = $p;
        }
    }
    return $out;
}

/** [campaign id, click params] of a click: this request's when it routed it, else the stored row. */
function orbitraBrowserPixelClickContext(PDO $pdo, string $clickId): array
{
    if ($clickId === '') {
        return [0, []];
    }
    if (isset($GLOBALS['clickId'], $GLOBALS['campaignId']) && (string) $GLOBALS['clickId'] === $clickId) {
        return [(int) $GLOBALS['campaignId'], is_array($GLOBALS['clickParams'] ?? null) ? $GLOBALS['clickParams'] : []];
    }
    try {
        $stmt = $pdo->prepare("SELECT campaign_id, parameters_json FROM clicks WHERE id = ? LIMIT 1");
        $stmt->execute([$clickId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!$row) {
            return [0, []];
        }
        $params = json_decode((string) ($row['parameters_json'] ?? ''), true);
        return [(int) $row['campaign_id'], is_array($params) ? $params : []];
    } catch (\Throwable $e) {
        return [0, []];
    }
}

/**
 * The pixel JavaScript (no <script> tag), or '' when nothing is left to inject.
 * $leadOnLoad: the page itself is the lead (a thank-you page).
 */
function orbitraBrowserPixelJs(array $pixels, string $clickId, string $html = '', bool $leadOnLoad = false): string
{
    $fb = $tt = [];
    $fbView = $ttView = $fbLead = $ttLead = false;
    foreach ($pixels as $p) {
        if ($html !== '' && stripos($html, $p['pixel_id']) !== false) {
            continue; // already on the page
        }
        $ev = array_map('strtolower', $p['events']);
        $view = in_array('pageview', $ev, true);
        $lead = in_array('lead', $ev, true) || in_array('submitform', $ev, true);
        if ($p['type'] === 'facebook') {
            $fb[] = $p['pixel_id'];
            $fbView = $fbView || $view;
            $fbLead = $fbLead || $lead;
        } elseif ($p['type'] === 'tiktok') {
            $tt[] = $p['pixel_id'];
            $ttView = $ttView || $view;
            $ttLead = $ttLead || $lead;
        }
    }
    if (!$fb && !$tt) {
        return '';
    }
    $js = '';
    if ($fb) {
        $js .= "!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};"
            . "if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;"
            . "s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');";
        foreach ($fb as $id) {
            $js .= 'fbq("init",' . json_encode($id) . ');';
        }
        if ($fbView) {
            $js .= 'fbq("track","PageView");';
        }
    }
    if ($tt) {
        $js .= '!function(w,d,t){w.TiktokAnalyticsObject=t;var ttq=w[t]=w[t]||[];ttq.methods=["page","track","identify","instances","debug","on","off","once","ready","alias","group","enableCookie","disableCookie","holdConsent","revokeConsent","grantConsent"];'
            . 'ttq.setAndDefer=function(t,e){t[e]=function(){t.push([e].concat(Array.prototype.slice.call(arguments,0)))}};'
            . 'for(var i=0;i<ttq.methods.length;i++)ttq.setAndDefer(ttq,ttq.methods[i]);'
            . 'ttq.instance=function(t){for(var e=ttq._i[t]||[],n=0;n<ttq.methods.length;n++)ttq.setAndDefer(e,ttq.methods[n]);return e};'
            . 'ttq.load=function(e,n){var r="https://analytics.tiktok.com/i18n/pixel/events.js";ttq._i=ttq._i||{},ttq._i[e]=[],ttq._i[e]._u=r,ttq._t=ttq._t||{},ttq._t[e]=+new Date,ttq._o=ttq._o||{},ttq._o[e]=n||{};'
            . 'n=d.createElement("script");n.type="text/javascript",n.async=!0,n.src=r+"?sdkid="+e+"&lib="+t;e=d.getElementsByTagName("script")[0];e.parentNode.insertBefore(n,e)};';
        foreach ($tt as $id) {
            $js .= 'ttq.load(' . json_encode($id) . ');';
        }
        if ($ttView) {
            $js .= 'ttq.page();';
        }
        $js .= '}(window,document,"ttq");';
    }
    if (($fbLead && $fb) || ($ttLead && $tt)) {
        $eid = json_encode($clickId . '_lead');
        $key = json_encode('orbitra_lead_' . $clickId);
        $fire = '';
        if ($fbLead && $fb) {
            $fire .= 'try{fbq("track","Lead",{},{eventID:E})}catch(x){}';
        }
        if ($ttLead && $tt) {
            $fire .= 'try{ttq.track("SubmitForm",{},{event_id:E})}catch(x){}';
        }
        // window.OrbitraPixelLead(): one way to say "this was the lead", for
        // tracking.js (KTracking.reportConversion) and the page's own code.
        // "done" in sessionStorage keeps it to once per click per tab; the
        // networks drop any repeat by eventID anyway.
        $js .= '(function(){var E=' . $eid . ',K=' . $key . ';'
            . 'function g(){try{return sessionStorage.getItem(K)}catch(x){return null}}'
            . 'function s(v){try{sessionStorage.setItem(K,v)}catch(x){}}'
            . 'function f(){' . $fire . '}'
            . 'window.OrbitraPixelLead=function(){if(g()==="done")return;f();s("done")};'
            . ($leadOnLoad ? 'window.OrbitraPixelLead();' : 'if(g()==="pending"){f();s("done")}')
            // data-orbitra-lead="manual" anywhere on the page (or
            // window.orbitra_lead_manual = true): an AJAX form that must only
            // count a lead the server accepted — no Lead on submit; the page
            // calls window.OrbitraPixelLead() on success.
            . 'document.addEventListener("submit",function(){if(window.orbitra_lead_manual||document.querySelector("[data-orbitra-lead=manual]"))return;if(g()==="done")return;s("pending");f();setTimeout(function(){s("done")},1500)},true);'
            . '})();';
    }
    return $js;
}

/** Back-compat wrapper: the pixel as a <script> tag, or ''. */
function orbitraBrowserPixelScript(array $pixels, string $clickId, string $html = '', bool $leadOnLoad = false): string
{
    $js = orbitraBrowserPixelJs($pixels, $clickId, $html, $leadOnLoad);
    return $js === '' ? '' : '<script data-orbitra-pixel="1">' . $js . '</script>';
}

/** Put the click's browser pixels into a served page (no-op without any). */
function orbitraInjectBrowserPixels(string $html, PDO $pdo, string $clickId, bool $leadOnLoad = false): string
{
    if ($html === '' || $clickId === '' || str_contains($html, 'data-orbitra-pixel="1"')) {
        return $html;
    }
    [$campaignId, $params] = orbitraBrowserPixelClickContext($pdo, $clickId);
    $pixels = orbitraBrowserPixelsCollect($pdo, $campaignId, $params);
    if (!$pixels) {
        return $html;
    }
    return orbitraBrowserPixelInsert($html, orbitraBrowserPixelScript($pixels, $clickId, $html, $leadOnLoad));
}

/** $script into <head> (else after <body>, else in front). Pure string work. */
function orbitraBrowserPixelInsert(string $html, string $script): string
{
    if ($script === '' || str_contains($html, 'data-orbitra-pixel="1"')) {
        return $html;
    }
    if (preg_match('/<\/head>/i', $html)) {
        return preg_replace_callback('/<\/head>/i', static fn($m) => $script . $m[0], $html, 1);
    }
    if (preg_match('/<body\b[^>]*>/i', $html)) {
        return preg_replace_callback('/<body\b[^>]*>/i', static fn($m) => $m[0] . $script, $html, 1);
    }
    return $script . $html;
}

/**
 * Is this bundle page the thank-you page — the page a form handler sends the
 * visitor to once the lead is accepted? By file name, .php / .html / .htm:
 * thank_you, thank-you, thankyou, thanks, thx, success, order_success,
 * spasibo, and the common translations (merci, gracias, danke, grazie,
 * obrigado, dziekujemy, tesekkurler).
 */
function orbitraBrowserPixelIsThankYouPage(string $path): bool
{
    $base = strtolower(basename(parse_url($path, PHP_URL_PATH) ?? $path));
    if (preg_match('/^(.+)\.(php|html?)$/', $base, $m) !== 1) {
        return false;
    }
    return preg_match('/^(thank[-_]?you|thanks|thx|success|order[-_]?success|success[-_]?page|spasibo|merci|gracias|danke|grazie|obrigado|dziekujemy|tesekkurler)$/', $m[1]) === 1;
}

/**
 * Wrap a thank-you page's output: the pixels (PageView + Lead on load) go in
 * when the page is flushed. The pixel list is read now; the buffer callback
 * only does string work, so it is safe even if the page calls exit.
 */
function orbitraBrowserPixelThankYouStart(PDO $pdo, string $page, string $clickId): void
{
    if ($clickId === '' || !orbitraBrowserPixelIsThankYouPage($page)) {
        return;
    }
    [$campaignId, $params] = orbitraBrowserPixelClickContext($pdo, $clickId);
    $pixels = orbitraBrowserPixelsCollect($pdo, $campaignId, $params);
    if (!$pixels) {
        return;
    }
    ob_start(static function ($buffer) use ($pixels, $clickId) {
        $buffer = (string) $buffer;
        if (stripos($buffer, '<html') === false && stripos($buffer, '<body') === false) {
            return $buffer; // not a page (a redirect, JSON)
        }
        return orbitraBrowserPixelInsert($buffer, orbitraBrowserPixelScript($pixels, $clickId, $buffer, true));
    });
}

/** For tracking.js (Click API info): ['js' => …, 'ids' => […]] or null. */
function orbitraBrowserPixelInfo(PDO $pdo, int $campaignId, array $params, string $clickId): ?array
{
    if ($clickId === '') {
        return null;
    }
    $pixels = orbitraBrowserPixelsCollect($pdo, $campaignId, $params);
    $js = orbitraBrowserPixelJs($pixels, $clickId);
    if ($js === '') {
        return null;
    }
    return ['js' => $js, 'ids' => array_values(array_map(static fn($p) => $p['pixel_id'], $pixels))];
}
