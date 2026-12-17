<?php
/**
 * Browser pixel: the tracker puts a campaign's Meta / TikTok pixel code on the
 * pages it serves for that campaign — local landings, local offers (including
 * LeadForge offer pages), action HTML — so one landing or offer works with a
 * different pixel in every campaign and nobody edits the page when the ad
 * account changes.
 *
 * Which pixels: campaign_pixels rows of the click's campaign with
 * browser_pixel = 1 and is_active = 1 (a Pixel Vault profile attached to the
 * campaign carries the switch over; migration 100). A token is not needed —
 * this is the plain browser pixel for when CAPI is not an option.
 *
 * Events, by the profile's "Events" list:
 *   - PageView: fired on every served page;
 *   - Lead: fired when a form on the page is submitted (Meta "Lead", TikTok
 *     "SubmitForm"), once per click, and again on the next served page of the
 *     same click if the submit navigated away before the request left.
 *     eventID is "<click id>_lead" — the same id the server-side CAPI event
 *     for a "lead" postback carries, so with a token as well Meta and TikTok
 *     count the lead once.
 * Purchase and other money events stay server-side (postback → CAPI): the
 * browser never sees the sale.
 *
 * A pixel id already present in the page (pasted by hand) is not injected a
 * second time.
 */

/** Rows to inject for a campaign: [['type' => 'facebook'|'tiktok', 'pixel_id' => …, 'events' => […]], …] */
function orbitraBrowserPixelsForCampaign(PDO $pdo, int $campaignId): array
{
    static $cache = [];
    $key = spl_object_id($pdo) . ':' . $campaignId;
    if ($campaignId <= 0) {
        return [];
    }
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
            $id = trim((string) ($r['pixel_id'] ?? ''));
            // Meta ids are digits; TikTok ids are uppercase letters and digits.
            if (preg_match('/^[A-Za-z0-9]{6,40}$/', $id) !== 1) {
                continue;
            }
            $events = array_values(array_filter(array_map('trim', explode(',', (string) ($r['events'] ?? 'PageView,Lead')))));
            $out[] = ['type' => (string) $r['type'], 'pixel_id' => $id, 'events' => $events ?: ['PageView', 'Lead']];
        }
    } catch (\Throwable $e) {
        $out = []; // migration 100 not applied yet, or no pixels table
    }
    return $cache[$key] = $out;
}

/** The click's campaign: the one this request routed, else the click row. */
function orbitraBrowserPixelCampaignId(PDO $pdo, string $clickId): int
{
    if ($clickId === '') {
        return 0;
    }
    if (isset($GLOBALS['clickId'], $GLOBALS['campaignId']) && (string) $GLOBALS['clickId'] === $clickId) {
        return (int) $GLOBALS['campaignId'];
    }
    try {
        $stmt = $pdo->prepare("SELECT campaign_id FROM clicks WHERE id = ? LIMIT 1");
        $stmt->execute([$clickId]);
        $cid = $stmt->fetchColumn();
        $stmt->closeCursor();
        return (int) $cid;
    } catch (\Throwable $e) {
        return 0;
    }
}

function orbitraBrowserPixelScript(array $pixels, string $clickId, string $html = ''): string
{
    $fb = $tt = [];
    $fbView = $ttView = $fbLead = $ttLead = false;
    foreach ($pixels as $p) {
        if ($html !== '' && stripos($html, $p['pixel_id']) !== false) {
            continue; // already pasted into the page by hand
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
        // done: fired from this page; pending: submitted, the page may have
        // gone before the request left — fire again on the next page (the
        // networks drop the duplicate by eventID).
        $js .= '(function(){var E=' . $eid . ',K=' . $key . ';'
            . 'function g(){try{return sessionStorage.getItem(K)}catch(x){return null}}'
            . 'function s(v){try{sessionStorage.setItem(K,v)}catch(x){}}'
            . 'function f(){' . $fire . '}'
            . 'if(g()==="pending"){f();s("done")}'
            . 'document.addEventListener("submit",function(){if(g()==="done")return;s("pending");f();setTimeout(function(){s("done")},1500)},true);'
            . '})();';
    }
    return '<script data-orbitra-pixel="1">' . $js . '</script>';
}

/** Put the campaign's browser pixels into a served page (no-op without any). */
function orbitraInjectBrowserPixels(string $html, PDO $pdo, string $clickId): string
{
    if ($html === '' || $clickId === '' || str_contains($html, 'data-orbitra-pixel="1"')) {
        return $html;
    }
    $pixels = orbitraBrowserPixelsForCampaign($pdo, orbitraBrowserPixelCampaignId($pdo, $clickId));
    if (!$pixels) {
        return $html;
    }
    $script = orbitraBrowserPixelScript($pixels, $clickId, $html);
    if ($script === '') {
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
