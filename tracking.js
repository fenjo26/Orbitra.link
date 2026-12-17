/*!
 * Orbitra Tracking Script — Keitaro "Скрипт отслеживания" compatible.
 *
 * Put the code from the campaign's Tracking tab between <head> and </head> of
 * your site (hosted elsewhere — for a landing uploaded into the tracker this
 * is not needed, the tracker tracks it natively):
 *
 *   <script>
 *     var orbitra_db_url = 'https://your-tracker.com';
 *     var orbitra_campaign_token = 'CAMPAIGN_TOKEN';
 *   </script>
 *   <script src="https://your-tracker.com/tracking.js"></script>
 *
 * API (Keitaro-compatible):
 *   KTracking.ready(function (subid, token) { … })         — click is registered
 *   KTracking.reportConversion(revenue, 'lead', params, cb)— postback to the tracker
 *   KTracking.update({ sub_id_1: 'value' })                — merge params onto the click
 *
 * The offer link macro: an element with data-orbitra-offer (or an <a> with
 * href="{offer}") gets the stream's offer URL once the click is registered:
 *   <a href="{offer}" data-orbitra-offer>BUY NOW</a>
 *
 * On a multi-page site the click is remembered per campaign in localStorage
 * and continued on every following page (?_subid=): one visitor browsing the
 * site = one click and one session recording, not one per page.
 */
(function () {
    'use strict';

    if (window.KTracking) { return; }

    var cfg = window.orbitra_db_url || '';
    var token = window.orbitra_campaign_token || '';
    var base = String(cfg).replace(/\/+$/, '');

    var state = { subid: null, offerUrl: null, ready: false, cbs: [], loadTs: Date.now() };

    // === Session continuation (organic sites) ===
    // The click of THIS campaign, remembered on the site's own origin (a
    // tracker-domain cookie is third-party here and modern browsers drop it).
    // Sent as ?_subid= on every following page: the tracker answers with the
    // SAME click instead of registering a new one, so a visitor browsing the
    // site is one visit and one session recording, not one per page.
    //
    // Glued ONLY when this really is the next page of the same visit — a new
    // paid click must never be swallowed by yesterday's localStorage entry:
    //   · the referrer is this site (an internal navigation);
    //   · less than 30 minutes since the last page (a session, GA-style);
    //   · the tracker cross-checks ad markers (fbclid/gclid/…/sub_id) and
    //     re-registers whenever they changed or appeared.
    // The tracker also ignores ?_subid= entirely unless the campaign switched
    // "one click per visit" on — so an upgrade changes nothing by default.
    var subidKey = 'orbitra_click_' + token;
    var CONTINUE_WINDOW_MS = 30 * 60 * 1000;

    function rememberSubid(id) {
        if (!id) { return; }
        try { localStorage.setItem(subidKey, JSON.stringify({ s: id, t: Date.now() })); } catch (e) { /* private mode */ }
        try { document.cookie = 'orbitra_subid=' + encodeURIComponent(id) + '; path=/; max-age=86400; SameSite=Lax'; } catch (e) {}
    }

    function readStoredSubid() {
        try {
            var rec = JSON.parse(localStorage.getItem(subidKey) || 'null');
            if (rec && rec.s && (Date.now() - rec.t) < CONTINUE_WINDOW_MS) { return String(rec.s); }
        } catch (e) { /* malformed or private mode */ }
        return null;
    }

    // A long read on one page must not expire the visit: refresh the stamp
    // every time the visitor actually does something on a later page.
    function touchStoredSubid() {
        try {
            var rec = JSON.parse(localStorage.getItem(subidKey) || 'null');
            if (rec && rec.s) { localStorage.setItem(subidKey, JSON.stringify({ s: rec.s, t: Date.now() })); }
        } catch (e) { /* ignore */ }
    }

    function sameSiteReferrer() {
        if (!document.referrer) { return false; }
        try { return new URL(document.referrer).host === window.location.host; } catch (e) { return false; }
    }

    function rememberedSubid() {
        // Keitaro convention: a ?_subid= already in the page URL (a link the
        // tracker once appended it to) continues that click too — it is
        // tracker-issued, so the referrer/time gates do not apply to it.
        try {
            var m = window.location.search.match(/[?&]_subid=([A-Za-z0-9_\-]{1,64})/);
            if (m) { return decodeURIComponent(m[1]); }
        } catch (e) { /* malformed search */ }
        return (sameSiteReferrer() && readStoredSubid()) || null;
    }

    function prepareMatching(done) {
        if (!base || window.OrbitraMatching || window.orbitra_meta_matching === false) { done(); return; }
        var settled = false;
        function finish() { if (!settled) { settled = true; done(); } }
        var script = document.createElement('script');
        script.src = base + '/meta-matching.js';
        script.onload = script.onerror = finish;
        (document.head || document.documentElement).appendChild(script);
        setTimeout(finish, 2000); // A blocked helper must not block the click.
    }

    function readCookie(name) {
        try {
            var m = document.cookie.match(new RegExp('(?:^|;\\s*)' + name + '=([^;]*)'));
            return m ? decodeURIComponent(m[1]) : null;
        } catch (e) { return null; }
    }

    function fireReady() {
        state.ready = true;
        state.cbs.forEach(function (cb) {
            try { cb(state.subid, token); } catch (e) { /* user callback */ }
        });
        state.cbs = [];
        applyOfferLinks();
    }

    // Landing time for the tracker's Time-since-LP-click metric: appended to
    // the tracker's own transition link only — a raw offer URL would pass the
    // parameter straight through to the affiliate network.
    // The same link carries the page it sits on (_page) for {exit_url}: a
    // cross-site Referer reaches the tracker as the bare origin.
    function withLandingTime(url) {
        if (String(url).indexOf('_lp=1') === -1) { return url; }
        var out = url + (String(url).indexOf('?') === -1 ? '?' : '&') + '_page=' + encodeURIComponent(String(window.location.href));
        var elapsed = Math.round((Date.now() - state.loadTs) / 1000);
        if (elapsed <= 0) { return out; }
        return out + '&_lt=' + Math.min(elapsed, 604800);
    }

    // First page of this visit on the site ({entry_url}); per tab, like the
    // session itself. Falls back to the current page where storage is blocked.
    function entryUrl() {
        var here = String(window.location.href);
        try {
            var stored = window.sessionStorage.getItem('orbitra_entry_url');
            if (stored) { return stored; }
            window.sessionStorage.setItem('orbitra_entry_url', here);
        } catch (e) { /* storage blocked */ }
        return here;
    }

    // {offer} macro: any link carrying it (or data-orbitra-offer) points to the
    // stream's offer — via the tracker's signed transition, so the click and its
    // LP CTR are counted on the tracker side.
    function applyOfferLinks() {
        if (!state.offerUrl) { return; }
        var url = withLandingTime(state.offerUrl);
        var links = document.querySelectorAll('a[href="{offer}"], [data-orbitra-offer]');
        for (var i = 0; i < links.length; i++) {
            links[i].setAttribute('href', url);
        }
    }

    function registerClick() {
        if (!base || !token) {
            fireReady();
            return;
        }
        var params = [];
        var skip = { _subid: 1, _token: 1, _new: 1, _reset: 1, page_url: 1, entry_url: 1 };
        var hasKeyword = false;
        window.location.search.replace(/^\?/, '').split('&').forEach(function (pair) {
            if (!pair) { return; }
            var kv = pair.split('=');
            var k = decodeURIComponent(kv[0] || '');
            if (!k || skip[k]) { return; }
            if (k === 'keyword') { hasKeyword = true; }
            params.push(encodeURIComponent(k) + '=' + encodeURIComponent(decodeURIComponent(kv.slice(1).join('=') || '')));
        });
        if (document.referrer) { params.push('se_referrer=' + encodeURIComponent(document.referrer)); }
        // The page title is only the default keyword — one the visitor's URL
        // already carries must reach the tracker (a later duplicate wins).
        if (document.title && !hasKeyword) { params.push('keyword=' + encodeURIComponent(document.title)); }
        params.push('page_url=' + encodeURIComponent(String(window.location.href)));
        params.push('entry_url=' + encodeURIComponent(entryUrl()));
        var matching = window.OrbitraMatching ? window.OrbitraMatching.getContext()
            : (window.orbitra_meta_matching === false ? { meta_matching: '0' } : {});
        Object.keys(matching).forEach(function (key) {
            params.push(encodeURIComponent(key) + '=' + encodeURIComponent(matching[key]));
        });

        var url = base + '/click_api/v3?token=' + encodeURIComponent(token) + '&info=1' + (params.length ? '&' + params.join('&') : '');
        var known = rememberedSubid();
        if (known) { url += '&_subid=' + encodeURIComponent(known); }

        var xhr = new XMLHttpRequest();
        xhr.open('GET', url, true);
        xhr.timeout = 8000;
        xhr.onload = function () {
            var decoded = null;
            try { decoded = JSON.parse(xhr.responseText); } catch (e) { decoded = null; }
            if (decoded && decoded.info) {
                if (decoded.info.matching && window.OrbitraMatching) {
                    decoded.info.matching.endpoint = base + '/pixel.gif?action=matching';
                    window.OrbitraMatching.start(decoded.info.matching);
                }
                if (decoded.info.sub_id) {
                    state.subid = String(decoded.info.sub_id);
                    rememberSubid(state.subid);
                }
                // offer_link is the signed tracker-side transition (continues the
                // click); url is the raw offer template — signed wins.
                if (decoded.info.offer_link) { state.offerUrl = String(decoded.info.offer_link); }
                else if (decoded.info.url) { state.offerUrl = String(decoded.info.url); }
                // Conversion popup (Settings → Plugins): the tracker already
                // decided this click gets one and shipped the whole config in
                // this response — loading the shared /popup.js is all that is
                // left. An absent key means the plugin is off for this visit.
                var popupCfg = decoded.info.popup;
                if (popupCfg && popupCfg.script && popupCfg.offer && popupCfg.endpoint
                        && !document.querySelector('script[data-orbitra-popup]')) {
                    var pop = document.createElement('script');
                    pop.src = String(popupCfg.script);
                    pop.defer = true;
                    pop.charset = 'utf-8';
                    pop.setAttribute('data-orbitra-popup', JSON.stringify(popupCfg));
                    (document.head || document.documentElement).appendChild(pop);
                }
                // Browser pixels (Pixel Vault "browser pixel" on the campaign, or
                // ?pixel= in the link): the same Meta / TikTok code the tracker
                // puts on its own pages. A page that already carries one of the
                // ids (pasted by hand) is left alone — no double PageView.
                var pxCfg = decoded.info.pixels;
                if (pxCfg && pxCfg.js && !document.querySelector('script[data-orbitra-pixel]')) {
                    var pageSrc = document.documentElement ? document.documentElement.innerHTML : '';
                    var pasted = (pxCfg.ids || []).some(function (id) { return id && pageSrc.indexOf(String(id)) !== -1; });
                    if (!pasted) {
                        var px = document.createElement('script');
                        px.setAttribute('data-orbitra-pixel', '1');
                        px.text = String(pxCfg.js);
                        (document.head || document.documentElement).appendChild(px);
                    }
                }
                // Session recording (landing editor → Session recordings): present
                // only when this click was sampled for recording.
                // Browser check (Settings → Bot protection): signals for the bot verdict.
                var bcCfg = decoded.info.bc;
                if (bcCfg && bcCfg.script && bcCfg.endpoint && !document.querySelector('script[data-orbitra-bc]')) {
                    var bcs = document.createElement('script');
                    bcs.src = String(bcCfg.script);
                    bcs.defer = true;
                    bcs.setAttribute('data-orbitra-bc', JSON.stringify(bcCfg));
                    (document.head || document.documentElement).appendChild(bcs);
                }
                var replayCfg = decoded.info.replay;
                if (replayCfg && replayCfg.script && replayCfg.endpoint
                        && !document.querySelector('script[data-orbitra-replay]')) {
                    var rr = document.createElement('script');
                    rr.src = String(replayCfg.script);
                    rr.defer = true;
                    rr.charset = 'utf-8';
                    rr.setAttribute('data-orbitra-replay', JSON.stringify(replayCfg));
                    (document.head || document.documentElement).appendChild(rr);
                }
            }
            fireReady();
        };
        xhr.onerror = xhr.ontimeout = function () {
            // CSP or offline: the click may still land via the pixel fallback.
            if (!readCookie('orbitra_subid')) {
                new Image().src = base + '/pixel.gif?token=' + encodeURIComponent(token) + '&js=0' + (params.length ? '&' + params.join('&') : '');
            }
            fireReady();
        };
        try { xhr.send(null); } catch (e) { fireReady(); }
    }

    function toQueryString(obj) {
        var parts = [];
        Object.keys(obj || {}).forEach(function (key) {
            var value = obj[key];
            if (value === null || value === undefined) { return; }
            parts.push(encodeURIComponent(key) + '=' + encodeURIComponent(String(value)));
        });
        return parts.join('&');
    }

    window.KTracking = {
        ready: function (cb) {
            if (state.ready) { cb(state.subid, token); }
            else { state.cbs.push(cb); }
        },

        // KTracking.reportConversion(revenue, status [, params [, cb]])
        // A 'lead' also fires the browser pixels' Lead with the CAPI eventID
        // (window.OrbitraPixelLead, core/BrowserPixels.php) — counted once.
        reportConversion: function (revenue, status, params, cb) {
            if (String(status || '').toLowerCase() === 'lead' && typeof window.OrbitraPixelLead === 'function') {
                try { window.OrbitraPixelLead(); } catch (e) { /* the conversion still goes */ }
            }
            var query = {
                action: 'conversion',
                status: status,
                payout: revenue || 0,
                // This method is invoked where the event happened, unlike the
                // acquisition URL saved on a click. An explicit real URL wins.
                event_source_url: (params && params.event_source_url) || window.location.href
            };
            if (state.subid) { query.subid = state.subid; }
            if (params && typeof params === 'object') {
                if (params.tid) { query.tid = params.tid; }
                for (var i = 1; i <= 30; i++) {
                    if (params['sub_id_' + i] !== undefined) { query['sub_id_' + i] = params['sub_id_' + i]; }
                }
            }
            var url = base + '/pixel.gif?' + toQueryString(query);
            var img = new Image();
            var fired = false;
            function done() { if (!fired) { fired = true; if (typeof cb === 'function') { cb(); } } }
            img.onload = done;
            img.onerror = done;
            img.src = url;
            setTimeout(done, 3000); // mail-client style safety net
        },

        // Merge parameters (sub_id_1 … sub_id_30) onto the current click.
        update: function (params) {
            if (!state.subid || !params) { return; }
            var query = { action: 'update', subid: state.subid };
            for (var i = 1; i <= 30; i++) {
                if (params['sub_id_' + i] !== undefined) { query['sub_id_' + i] = params['sub_id_' + i]; }
            }
            new Image().src = base + '/pixel.gif?' + toQueryString(query);
        },

        getSubid: function () { return state.subid; },
        getExternalId: function () { return window.OrbitraMatching ? window.OrbitraMatching.getExternalId() : null; }
    };

    // === Cookie-consent API stub (always present) ===
    // The real implementation lives in /replay.js, which the tracker injects
    // ONLY for visitors it decided to record — so a cookie banner calling
    // OrbitraReplay.consent() must not die with "undefined" on everyone
    // else. The stub remembers the answer in localStorage; when the recorder
    // loads later (or on the next page) it picks the stored consent up.
    if (!window.OrbitraReplay) {
        window.OrbitraReplay = {
            consent: function () {
                try { localStorage.setItem('orbitra_replay_consent', '1'); } catch (e) { /* private mode */ }
            },
            revoke: function () {
                try { localStorage.removeItem('orbitra_replay_consent'); } catch (e) { /* private mode */ }
            }
        };
    }

    // === Time on the landing, for every visitor ===
    // The offer-link _lt only measures visitors who clicked through, so a page
    // that bores everyone away reports nothing — precisely the page you need to
    // find. This heartbeats to /pixel.gif?action=lp while the page is open and
    // flushes once more as it goes away, so a bounce leaves a number too.
    // Only VISIBLE time accumulates: a tab parked in the background all morning
    // is not engagement. The endpoint stores MAX(), so duplicate and
    // out-of-order beacons are harmless.
    var dwell = { ms: 0, mark: state.loadTs, off: document.hidden === true, depth: 0, sent: -1, sentDepth: -1, pa: 0, sentPa: -1 };

    // Pointer activity — the behavioural bot hint the reports surface as
    // "possible bots". One first mousemove / touchstart / pointerdown flips
    // the flag and detaches all three listeners; after that the signal costs
    // nothing. Scroll and typing deliberately do NOT count: scripts generate
    // them far more easily than they fake a pointer.
    function ptrSeen() {
        dwell.pa = 1;
        document.removeEventListener('mousemove', ptrSeen);
        document.removeEventListener('touchstart', ptrSeen);
        document.removeEventListener('pointerdown', ptrSeen);
    }
    document.addEventListener('mousemove', ptrSeen);
    document.addEventListener('touchstart', ptrSeen);
    document.addEventListener('pointerdown', ptrSeen);

    function dwellAcc() {
        var now = Date.now();
        if (!dwell.off) { dwell.ms += now - dwell.mark; }
        dwell.mark = now;
    }

    function dwellDeep() {
        try {
            var d = document.documentElement, b = document.body || {};
            var h = Math.max(d.scrollHeight || 0, b.scrollHeight || 0, d.offsetHeight || 0);
            var v = window.innerHeight || d.clientHeight || 0;
            var y = window.pageYOffset || d.scrollTop || 0;
            var p = h > v ? Math.round(((y + v) / h) * 100) : 100;
            if (p > dwell.depth) { dwell.depth = p < 0 ? 0 : (p > 100 ? 100 : p); }
        } catch (e) { /* exotic document */ }
    }

    function dwellSend() {
        var subid = state.subid || readCookie('orbitra_subid');
        if (!subid) { return; }   // nothing to attribute the time to yet
        dwellAcc();
        var t = Math.round(dwell.ms / 1000);
        // Only a CHANGED reading is worth a request: pagehide, beforeunload and
        // visibilitychange all fire on the same exit, and three identical
        // beacons tell the tracker nothing it does not already have. A pointer
        // event counts as a change too — the first mousemove after minutes of
        // stillness must go out even when time and depth did not move.
        if (t <= dwell.sent && dwell.depth <= dwell.sentDepth && dwell.pa === dwell.sentPa) { return; }
        if (t < dwell.sent) { t = dwell.sent; }
        dwell.sent = t;
        dwell.sentDepth = dwell.depth;
        dwell.sentPa = dwell.pa;
        var url = base + '/pixel.gif?action=lp&subid=' + encodeURIComponent(subid)
            + '&t=' + t + '&s=' + dwell.depth + '&pa=' + dwell.pa + '&_=' + Date.now();
        // sendBeacon, not Image(): the last flush races the navigation to the
        // offer, and a request that has not left the browser dies with the page.
        try { if (navigator.sendBeacon && navigator.sendBeacon(url)) { return; } } catch (e) {}
        try { if (window.fetch) { fetch(url, { keepalive: true, mode: 'no-cors' }).catch(function () {}); return; } } catch (e) {}
        var img = new Image();
        img.src = url;
    }

    function initDwell() {
        document.addEventListener('visibilitychange', function () {
            dwellAcc();
            dwell.off = document.hidden === true;
            dwell.mark = Date.now();
            if (dwell.off) { dwellDeep(); dwellSend(); }
        });
        window.addEventListener('pagehide', function () { dwellDeep(); dwellSend(); touchStoredSubid(); });
        window.addEventListener('beforeunload', function () { dwellDeep(); dwellSend(); });
        document.addEventListener('visibilitychange', function () {
            if (document.hidden) { touchStoredSubid(); }
        });
        try { window.addEventListener('scroll', dwellDeep, { passive: true }); }
        catch (e) { window.addEventListener('scroll', dwellDeep); }
        dwellDeep();
        // 5s / 15s / 30s / 1m, then every minute: a visitor who kills the
        // browser still leaves the last checkpoint behind.
        var steps = [5, 15, 30, 60], step = 0;
        (function next() {
            var prev = step > 0 ? steps[step - 1] : 0;
            var wait = step < steps.length ? (steps[step] - prev) : 60;
            setTimeout(function () { step++; dwellDeep(); dwellSend(); next(); }, wait * 1000);
        })();
    }

    // === Thank-you page mode (Orbitra Pixel) ===
    //   <script>… var orbitra_conversion = 'lead'; </script>   (or {status, revenue, tid})
    // The page is not a new visit: no click is registered. The click of the
    // landing is found — ?subid= / ?_subid= / ?clickid= in the URL (the
    // tracker's {subid} macro), else what this script remembered on the
    // landing (this site's localStorage / cookie, 7 days) — the conversion is
    // reported on it (no tid: a reload updates the same conversion instead of
    // adding one), and the click's Meta / TikTok pixels fire Lead with the
    // CAPI eventID.
    var conversionCfg = window.orbitra_conversion;

    function landingSubid() {
        try {
            var m = window.location.search.match(/[?&](?:_subid|subid|clickid|click_id)=([A-Za-z0-9_.\-]{6,80})/);
            if (m) { return decodeURIComponent(m[1]); }
        } catch (e) { /* malformed search */ }
        try {
            var rec = JSON.parse(localStorage.getItem(subidKey) || 'null');
            if (rec && rec.s && (Date.now() - rec.t) < 7 * 86400000) { return String(rec.s); }
        } catch (e) { /* private mode */ }
        return readCookie('orbitra_subid') || readCookie('orbitra_click') || null;
    }

    function runConversion() {
        var cfg = typeof conversionCfg === 'object' && conversionCfg ? conversionCfg : { status: String(conversionCfg) };
        var status = String(cfg.status || 'lead');
        var subid = landingSubid();
        if (!subid) {
            if (window.console) { console.warn('[Orbitra Pixel] thank-you page: no click found (open it from the landing, or pass ?subid={subid})'); }
            fireReady();
            return;
        }
        state.subid = subid;
        var isLead = status.toLowerCase() === 'lead';
        var xhr = new XMLHttpRequest();
        xhr.open('GET', base + '/pixel.gif?action=browser_pixels&subid=' + encodeURIComponent(subid) + (isLead ? '&lead=1' : ''), true);
        xhr.timeout = 6000;
        function report() {
            var extra = {};
            if (cfg.tid) { extra.tid = cfg.tid; }
            window.KTracking.reportConversion(cfg.revenue || 0, status, extra);
            fireReady();
        }
        xhr.onload = function () {
            try {
                var px = JSON.parse(xhr.responseText).pixels;
                if (px && px.js && !document.querySelector('script[data-orbitra-pixel]')) {
                    var src = document.documentElement ? document.documentElement.innerHTML : '';
                    var pasted = (px.ids || []).some(function (id) { return id && src.indexOf(String(id)) !== -1; });
                    if (!pasted) {
                        var s = document.createElement('script');
                        s.setAttribute('data-orbitra-pixel', '1');
                        s.text = String(px.js);
                        (document.head || document.documentElement).appendChild(s);
                    }
                }
            } catch (e) { /* pixels are a bonus; the conversion still goes */ }
            report();
        };
        xhr.onerror = xhr.ontimeout = report;
        try { xhr.send(null); } catch (e) { report(); }
    }

    function boot() {
        if (conversionCfg) {
            try { runConversion(); } catch (e) { fireReady(); }
            return;
        }
        try { initDwell(); } catch (e) {}
        prepareMatching(function () { try { registerClick(); } catch (e) { fireReady(); } });
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
