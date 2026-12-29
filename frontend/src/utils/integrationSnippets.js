/**
 * Campaign-level integration snippet builders — pure functions, no React.
 *
 * Single source of truth for the code the campaign editor's Tracking tab shows,
 * so the pieces can never drift apart. Every builder takes
 *   { trackerUrl, campaign }  where campaign = { id, alias, token, url }
 * (url = the campaign link WITH the traffic-source macros already appended)
 * and an optional per-method options object, and returns a code string.
 */

const cid = () => (window.crypto && crypto.randomUUID)
    ? crypto.randomUUID()
    : Math.random().toString(36).slice(2) + Date.now().toString(36);

/** Countdown visual themes — shared by the generated snippet and the editor's
 *  live preview, so what you preview is exactly what ships. */
export const COUNTDOWN_THEMES = {
    purple:  { gradient: 'linear-gradient(135deg,#667eea 0%,#764ba2 100%)', cta: '#22c55e' },
    emerald: { gradient: 'linear-gradient(135deg,#10b981 0%,#065f46 100%)', cta: '#fbbf24' },
    fire:    { gradient: 'linear-gradient(135deg,#f97316 0%,#dc2626 100%)', cta: '#111827' },
    dark:    { gradient: 'linear-gradient(135deg,#374151 0%,#111827 100%)', cta: '#f05a3e' },
};

/** Exit-intent CTA button presets. */
export const EXIT_BUTTON_COLORS = [
    { value: '#22c55e', labelKey: 'tracking.colorGreen' },
    { value: '#3b82f6', labelKey: 'tracking.colorBlue' },
    { value: '#f05a3e', labelKey: 'tracking.colorCoral' },
];

/** Our own reference for the PHP client — the panel links it the way Keitaro
 *  links theirs at the bottom of the KClient block. */
export const KCLIENT_PHP_DOCS_URL =
    'https://github.com/fenjo26/Orbitra.link/blob/main/docs/tracking-client-php.md';

/** method id => locale key with the "where do I paste this" instruction. */
export const METHOD_INSTALL_HINTS = {
    kclient_js: 'tracking.instKclientJs',
    kclient_php: 'tracking.instKclientPhp',
    tracking_script: 'tracking.instTrackingScript',
    banner_script: 'tracking.instBanner',
    banner_iframe: 'tracking.instBanner',
    campaign_url: 'tracking.instCampaignUrl',
    link: 'tracking.instAdSnippet',
    iframe: 'tracking.instAdSnippet',
    script: 'tracking.instAdSnippet',
    pixel: 'tracking.instPixel',
    countdown: 'tracking.instWidgets',
    back_button: 'tracking.instBackButton',
    exit_intent: 'tracking.instWidgets',
    wordpress: 'tracking.instWordpress',
};

/** Escapes text destined for a double-quoted HTML attribute or innerHTML. */
const esc = (s) => String(s ?? '')
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;').replace(/'/g, '&#39;');

/** Keitaro-style pass-through of the page's referrer, title and query string.
 *  Emits a JS expression fragment; the trailing ` + '` re-opens the string
 *  literal so callers can continue with their own query params / markup. */
const pagePassthrough = () =>
    `' + encodeURIComponent(document.referrer) + '&page_url=' + encodeURIComponent(location.href) + '&default_keyword=' + encodeURIComponent(document.title) + '&'+window.location.search.replace('?', '&') + '`;

export const INTEGRATION_METHODS = [
    { id: 'kclient_js', group: 'site' },
    { id: 'kclient_php', group: 'site' },
    { id: 'tracking_script', group: 'site' },
    { id: 'banner_script', group: 'banner' },
    { id: 'banner_iframe', group: 'banner' },
    { id: 'campaign_url', group: 'ads' },
    { id: 'link', group: 'ads' },
    { id: 'iframe', group: 'ads' },
    { id: 'script', group: 'ads' },
    { id: 'pixel', group: 'misc' },
    { id: 'countdown', group: 'misc' },
    { id: 'back_button', group: 'misc' },
    { id: 'exit_intent', group: 'misc' },
    { id: 'wordpress', group: 'misc' },
];

export function buildSnippet(methodId, ctx, opts = {}) {
    switch (methodId) {
        case 'kclient_js': return kclientJs(ctx, opts);
        case 'kclient_php': return kclientPhp(ctx, opts);
        case 'tracking_script': return trackingScript(ctx, opts);
        case 'banner_script': return bannerScript(ctx, opts);
        case 'banner_iframe': return bannerIframe(ctx, opts);
        case 'campaign_url': return ctx.campaign.url || '';
        case 'link': return linkSnippet(ctx, opts);
        case 'iframe': return iframeSnippet(ctx, opts);
        case 'script': return scriptSnippet(ctx, opts);
        case 'pixel': return pixelSnippet(ctx, opts);
        case 'countdown': return countdownSnippet(ctx, opts);
        case 'back_button': return backButtonSnippet(ctx, opts);
        case 'exit_intent': return exitIntentSnippet(ctx, opts);
        case 'wordpress': return wordpressSnippet(ctx, opts);
        default: return '';
    }
}

/** Base64 option: eval(atob(...)) keeps tracker keywords out of the page source.
 *  `js` must be plain JavaScript: eval() does not parse HTML, so a <script> tag
 *  in the payload is a SyntaxError and nothing loads (issue #33). */
export function obfuscateBase64(js) {
    // btoa chokes on non-ASCII; tracker URLs and hex tokens are ASCII-only.
    return `<script type="application/javascript">eval(atob('${window.btoa(js)}'));</script>`;
}

// ————————————————————————————————————————————————————————————————
// Site integrations (KClient family)
// ————————————————————————————————————————————————————————————————

function kclientJs({ trackerUrl, campaign }, opts = {}) {
    if (opts.base64) {
        // No <noscript> pixel here: it would put the tracker address back into
        // the source, and firing it from JS would count every visit twice.
        return obfuscateBase64(`window.orbitra_db_url='${trackerUrl}';window.orbitra_campaign_token='${campaign.token}';(function(d){var s=d.createElement('script');s.src='${trackerUrl}/kclient.js';(d.head||d.documentElement).appendChild(s);})(document);`);
    }
    return `<!-- Orbitra Tracking Client JS — put this in the <head> of a site on a third-party host -->\n<script>\n  var orbitra_db_url = '${trackerUrl}';\n  var orbitra_campaign_token = '${campaign.token}';\n</script>\n<script src="${trackerUrl}/kclient.js"></script>\n<noscript><img src="${trackerUrl}/pixel.gif?token=${campaign.token}" alt="" /></noscript>`;
}

function kclientPhp({ trackerUrl, campaign }, opts = {}) {
    const sendParams = opts.sendParams !== false;
    const paramsLine = sendParams
        ? `$client->sendAllParams();`
        : `// $client->sendAllParams();   // disabled: UTM/SubID from the page URL are not passed through`;

    // One snippet that works as pasted, with the alternatives sitting next to
    // it as comments — the way Keitaro ships KClient. What the visitor gets
    // (a local page, a redirect, the white page) is the campaign's stream
    // talking, not this code, so there is nothing to choose here.
    return `<?php\n`
        + `require_once dirname(__FILE__) . '/kclient.php';\n`
        + `$client = new KClickClient('${trackerUrl}', '${campaign.token}');\n`
        + `${paramsLine}\n`
        + `// $client->debug();            // show errors while testing\n`
        + `// $client->execute();          // run, print the output, keep the page going\n`
        + `$client->executeAndBreak();     // stop the page if the tracker redirects or returns content\n`
        + `?>\n`;
}

/** Secondary pages of the same site: pick the click back up instead of
 *  registering a new one. The tracker appends _subid to the URL it sends the
 *  visitor to, so restoreFromQuery() is the default; restoreFromSession() is
 *  the fallback when the site's own links drop the parameter. */
export function kclientPhpSecondary({ trackerUrl, campaign }) {
    return `<?php\n`
        + `require_once dirname(__FILE__) . '/kclient.php';\n`
        + `$client = new KClickClient('${trackerUrl}', '${campaign.token}');\n`
        + `$client->restoreFromQuery();\n`
        + `// $client->restoreFromSession();   // when internal links do not carry _subid\n`
        + `?>\n`;
}

/** The offer link, for a button the page draws itself. */
export function kclientPhpOfferLink() {
    return `<a href="<?= $client->getOffer() ?>">link</a>`;
}

/** Advanced: the same URL in a variable, when the markup is built elsewhere. */
export function kclientPhpGetOffer() {
    return `<?php\n`
        + `$offerLink = $client->getOffer();\n`
        + `// $offerLink = $client->getOffer(42);   // a specific offer of the stream\n`
        + `?>\n`;
}

function trackingScript({ trackerUrl, campaign }) {
    return `<!-- Tracking script — into the <head> of every page of the site -->\n<script>\n  var orbitra_db_url = '${trackerUrl}';\n  var orbitra_campaign_token = '${campaign.token}';\n</script>\n<script src="${trackerUrl}/tracking.js"></script>\n\n<!-- "Thank you" page: use THIS instead of the code above (Orbitra Pixel, thank-you mode).\n     The lead goes to the click from the landing; a reload does not add a second one. -->\n<!--\n<script>\n  var orbitra_db_url = '${trackerUrl}';\n  var orbitra_campaign_token = '${campaign.token}';\n  var orbitra_conversion = 'lead';\n</script>\n<script src="${trackerUrl}/tracking.js"></script>\n-->\n\n<!-- Offer button (the script fills in the link and the landing time): -->\n<!-- <a href="{offer}" data-orbitra-offer>BUY NOW</a> -->`;
}

// ————————————————————————————————————————————————————————————————
// Banner blocks
// ————————————————————————————————————————————————————————————————

function bannerScript({ trackerUrl, campaign }, opts = {}) {
    const w = opts.width || 300;
    const h = opts.height || 250;
    return `<!-- Banner block (script): stream content in "Show as HTML" mode -->\n<div id="orbitra-banner" style="width:${w}px;height:${h}px;overflow:hidden"></div>\n<script>\n  var orbitra_db_url = '${trackerUrl}';\n  var orbitra_campaign_token = '${campaign.token}';\n</script>\n<script src="${trackerUrl}/banner.js"></script>`;
}

function bannerIframe({ trackerUrl, campaign }, opts = {}) {
    const w = opts.width || 300;
    const h = opts.height || 250;
    return `<!-- Banner block (iframe): the campaign in a frame, compatible with RTB codes -->\n<iframe src="${trackerUrl}/${campaign.alias}" width="${w}" height="${h}" frameborder="0" scrolling="no" marginwidth="0" marginheight="0"></iframe>`;
}

// ————————————————————————————————————————————————————————————————
// Ad-network snippets
// ————————————————————————————————————————————————————————————————

function linkSnippet({ campaign }) {
    const id = cid();
    return `<span id="${id}"></span>\n<script type="application/javascript">\ndocument.getElementById('${id}').innerHTML = '<a href="${campaign.url}?se_referrer=${pagePassthrough()}">Link</a>';\n</script>`;
}

function iframeSnippet({ campaign }) {
    const id = cid();
    return `<div id="${id}"></div>\n<script type="application/javascript">\ndocument.getElementById('${id}').innerHTML = '<iframe sandbox="allow-top-navigation allow-scripts allow-popups allow-forms" frameborder="0" width="100%" height="100%" src="${campaign.url}?se_referrer=${pagePassthrough()}&frm=frame"></iframe>';\n</script>`;
}

function scriptSnippet({ campaign }) {
    const id = cid();
    return `<span id="${id}"></span><script type="application/javascript">\nvar d=document;var s=d.createElement('script');\ns.src='${campaign.url}?se_referrer=${pagePassthrough()}&frm=script&_cid=${id}';\nif (document.currentScript) { document.currentScript.parentNode.insertBefore(s, document.currentScript); } else { d.getElementsByTagName('head')[0].appendChild(s); }\n</script>`;
}

// ————————————————————————————————————————————————————————————————
// Misc widgets
// ————————————————————————————————————————————————————————————————

function pixelSnippet({ trackerUrl, campaign }, opts = {}) {
    if (opts.pixelType === 'conversion') {
        const status = opts.convStatus || 'lead';
        const payout = parseFloat(opts.payout) > 0 ? `&payout=${parseFloat(opts.payout)}` : '';
        const subid = opts.subidParam || '{subid}';
        return `<!-- Conversion pixel: on the "Thank you" page, after the form/order.\n     ${esc(subid)} is substituted by your mailing platform / CRM (click id). -->\n<img src="${trackerUrl}/pixel.gif?action=conversion&subid=${esc(subid)}&status=${esc(status)}${payout}" width="1" height="1" border="0" alt="" />`;
    }
    return `<!-- Click pixel: email-open and banner-impression tracking.\n     Click parameters (sub_id_1 etc.) can be added to the query string. -->\n<img src="${trackerUrl}/pixel.gif?campaign_id=${campaign.id}" width="1" height="1" border="0" alt="" />`;
}

function countdownSnippet({ trackerUrl, campaign }, opts = {}) {
    const hours = Math.max(0, parseInt(opts.hours, 10) || 0);
    const minutes = Math.max(0, parseInt(opts.minutes, 10) || 0);
    const totalSeconds = Math.max(60, hours * 3600 + minutes * 60);
    const headerText = opts.headerText || 'OFFER EXPIRES IN';
    const buttonText = opts.buttonText || 'GET SPECIAL OFFER';
    const offerUrl = opts.offerUrl || 'https://your-offer.com';
    const theme = COUNTDOWN_THEMES[opts.theme] || COUNTDOWN_THEMES.purple;
    const expireRedirect = opts.expireAction === 'redirect'
        ? (opts.expireUrl || offerUrl)
        : '';
    const onExpire = expireRedirect
        ? `window.location.href = ${JSON.stringify(expireRedirect)};`
        : `document.getElementById('ltt-countdown').innerHTML = '<h2>OFFER EXPIRED</h2>';`;

    return `<!-- Orbitra Countdown Widget — insert before the landing's closing </body> -->\n<div id="ltt-countdown" style="font-family:sans-serif;text-align:center;padding:20px;\n    background:${theme.gradient};color:white;border-radius:12px;max-width:400px;\n    margin:0 auto;box-shadow:0 10px 40px rgba(0,0,0,0.2);">\n    <div style="font-size:14px;text-transform:uppercase;letter-spacing:2px;margin-bottom:10px;">\n        ${esc(headerText)}\n    </div>\n    <div id="ltt-timer" style="font-size:48px;font-weight:bold;">\n        <span id="ltt-hours">00</span>:<span id="ltt-minutes">00</span>:<span id="ltt-seconds">00</span>\n    </div>\n    <a id="ltt-cta" href="#" style="display:inline-block;margin-top:20px;padding:14px 40px;\n        background:${theme.cta};color:white;text-decoration:none;border-radius:8px;font-weight:600;\n        font-size:16px;transition:transform 0.2s;">\n        ${esc(buttonText)}\n    </a>\n</div>\n\n<script>\n(function() {\n    var trackerUrl = '${trackerUrl}';\n    var campaignId = '${campaign.id}';\n    var redirectUrl = ${JSON.stringify(offerUrl)};\n    var totalSeconds = ${totalSeconds};\n\n    var endTime = new Date().getTime() + totalSeconds * 1000;\n\n    document.getElementById('ltt-cta').href = trackerUrl + '/click.php?campaign_id=' + campaignId + '&url=' + encodeURIComponent(redirectUrl);\n\n    function updateTimer() {\n        var distance = endTime - new Date().getTime();\n        if (distance < 0) {\n            ${onExpire}\n            return;\n        }\n        document.getElementById('ltt-hours').textContent = String(Math.floor(distance / 3600000)).padStart(2, '0');\n        document.getElementById('ltt-minutes').textContent = String(Math.floor((distance % 3600000) / 60000)).padStart(2, '0');\n        document.getElementById('ltt-seconds').textContent = String(Math.floor((distance % 60000) / 1000)).padStart(2, '0');\n    }\n\n    updateTimer();\n    setInterval(updateTimer, 1000);\n})();\n</script>`;
}

/** Appends sub1=back_button so returns show up as their own row in reports.
 *  Leaves the URL alone when it already carries a sub1 or is empty. */
export function tagBackButtonUrl(url) {
    const u = String(url || '').trim();
    if (!u || /[?&]sub1=/.test(u)) return u;
    const hashAt = u.indexOf('#');
    const base = hashAt >= 0 ? u.slice(0, hashAt) : u;
    const hash = hashAt >= 0 ? u.slice(hashAt) : '';
    return base + (base.includes('?') ? '&' : '?') + 'sub1=back_button' + hash;
}

/** Back Button Trap.
 *
 *  Browsers (Chrome, Edge, Safari) skip history entries a page added before the
 *  visitor touched it, so a trap armed on load is silently ignored by the real
 *  Back button. The trap is therefore armed by the first click / tap / key
 *  press — exactly when the browser starts honouring it.
 *
 *  Pressing Back lands on the marked "base" entry; the page replaces itself
 *  with trapUrl (location.replace), so a second Back leaves normally instead of
 *  looping. The return is counted by the tracker link itself (sub1=back_button),
 *  never by a second background request: that request double-counted, and from
 *  an https landing to an http tracker it was blocked as mixed content anyway.
 *  Empty trap URL = this campaign's own link. */
function backButtonSnippet({ campaign }, opts = {}) {
    const rawUrl = String(opts.trapUrl || '').trim() || campaign.url || 'https://your-special-offer.com';
    const trapUrl = opts.logClick !== false ? tagBackButtonUrl(rawUrl) : rawUrl;
    const delay = Math.max(0, parseInt(opts.delay, 10) || 0);
    const delayLines = delay > 0
        ? `\n    var readyAt = Date.now() + ${delay * 1000}; // activation delay: ${delay} s`
        : '';
    const delayCheck = delay > 0 ? ' || Date.now() < readyAt' : '';

    return `<!-- Orbitra Back Button Trap — paste before the landing's closing </body> -->
<!-- Works after the visitor has clicked or tapped the page once (browser rule).
     To test: open the landing, click anywhere on it, then press Back. -->
<script>
(function () {
    // Where to send a visitor who presses Back:
    var trapUrl = ${JSON.stringify(trapUrl)};${delayLines}

    var armed = false, fired = false;

    function arm() {
        if (armed${delayCheck}) return;
        armed = true;
        try {
            var st = history.state && typeof history.state === 'object' ? history.state : {};
            history.replaceState(Object.assign({}, st, { orbitraTrap: 'base' }), '', location.href);
            history.pushState({ orbitraTrap: 'guard' }, '', location.href);
        } catch (e) {}
    }

    ['pointerdown', 'touchend', 'keydown', 'click'].forEach(function (type) {
        window.addEventListener(type, arm, { capture: true, passive: true });
    });

    window.addEventListener('popstate', function (e) {
        if (fired || !e.state || e.state.orbitraTrap !== 'base') return;
        fired = true;
        location.replace(trapUrl);
    });
})();
</script>`;
}

function exitIntentSnippet({ trackerUrl, campaign }, opts = {}) {
    const offerUrl = opts.offerUrl || 'https://your-offer.com';
    const heading = opts.heading || 'Wait! Special Offer!';
    const text = opts.text || "Don't miss this exclusive deal just for you!";
    const buttonText = opts.popupButtonText || 'CLAIM 50% OFF';
    const buttonColor = opts.buttonColor || '#22c55e';
    const showDelay = Math.max(0, parseInt(opts.showDelay, 10) || 0);
    const closeOnBackdrop = opts.closeOnBackdrop !== false;
    const activateLine = showDelay > 0
        ? `var activateAt = new Date().getTime() + ${showDelay * 1000};`
        : `var activateAt = 0;`;
    const backdropClose = closeOnBackdrop
        ? `\n    document.getElementById('ltt-exit-popup').addEventListener('click', function(e) {\n        if (e.target === this) { this.classList.remove('show'); }\n    });`
        : '';

    return `<!-- Orbitra Exit Intent Popup — insert before the landing's closing </body> -->\n<style>\n.ltt-exit-popup { display:none; position:fixed; top:0; left:0; width:100%; height:100%;\n    background:rgba(0,0,0,0.7); z-index:99999; justify-content:center; align-items:center; }\n.ltt-exit-popup.show { display:flex; }\n.ltt-exit-content { background:white; padding:40px; border-radius:16px; max-width:500px;\n    text-align:center; position:relative; box-shadow:0 20px 60px rgba(0,0,0,0.3); }\n.ltt-exit-close { position:absolute; top:15px; right:20px; font-size:24px; cursor:pointer;\n    color:#999; border:none; background:none; }\n.ltt-exit-btn { display:inline-block; margin-top:20px; padding:16px 40px; background:${buttonColor};\n    color:white; text-decoration:none; border-radius:8px; font-weight:600; font-size:18px; }\n</style>\n\n<div id="ltt-exit-popup" class="ltt-exit-popup">\n    <div class="ltt-exit-content">\n        <button class="ltt-exit-close" onclick="document.getElementById('ltt-exit-popup').classList.remove('show')">&times;</button>\n        <h2 style="margin:0 0 15px;font-size:28px;">${esc(heading)}</h2>\n        <p style="font-size:16px;color:#666;margin-bottom:10px;">${esc(text)}</p>\n        <a id="ltt-exit-cta" href="#" class="ltt-exit-btn">${esc(buttonText)}</a>\n    </div>\n</div>\n\n<script>\n(function() {\n    var trackerUrl = '${trackerUrl}';\n    var campaignId = '${campaign.id}';\n    var offerUrl = ${JSON.stringify(offerUrl)};\n    var shown = false;\n    ${activateLine}\n\n    document.getElementById('ltt-exit-cta').href = trackerUrl + '/click.php?campaign_id=' + campaignId + '&url=' + encodeURIComponent(offerUrl);\n${backdropClose}\n\n    document.addEventListener('mouseout', function(e) {\n        if (shown) return;\n        if (new Date().getTime() < activateAt) return;\n        if (e.clientY < 10 && e.relatedTarget === null) {\n            shown = true;\n            document.getElementById('ltt-exit-popup').classList.add('show');\n            fetch(trackerUrl + '/click.php?campaign_id=' + campaignId + '&sub1=exit_popup&redirect=0');\n        }\n    });\n})();\n</script>`;
}

function wordpressSnippet({ campaign }) {
    return `<!-- WordPress: tracker shortcodes (Orbitra plugin) -->\n[orbitra_link campaign_id="${campaign.id}" text="Click Here"]\n\n<!-- Multiple offers / geo redirect: -->\n[orbitra_link campaign_id="${campaign.id}" text="Buy" text_ru="Купить" geo_redirect="RU:https://offer1.com,DE:https://offer2.com"]\n\n<!-- Conversion from the "Thank you" page (Contact Form 7 etc.): -->\n[send_postback]`;
}
