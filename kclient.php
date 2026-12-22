<?php
/**
 * kclient.php — KClient PHP, Keitaro-compatible.
 *
 * Download: open /kclient.php?download=1 in a browser (the file would otherwise
 * execute and return nothing) and save it next to your site's index.php.
 *
 * Place this file next to your site's index.php and put the tracking code from
 * the campaign's Tracking tab in the FIRST lines of index.php (before DOCTYPE):
 *
 *   <?php
 *   require_once dirname(__FILE__) . '/kclient.php';
 *   $client = new KClickClient('https://your-tracker.com', 'CAMPAIGN_TOKEN');
 *   $client->sendAllParams();
 *   $client->execute();
 *
 * The client talks to the tracker's Click API v3: one server-side request per
 * visit. The tracker resolves the campaign's streams (filters, weights,
 * landing/offer split) and answers with instructions this client carries out:
 *   - a Location header   → redirect (executeAndBreak / forceRedirectOffer)
 *   - a body              → stream content ("Show as HTML/text") — echo it, or
 *                           fetch it yourself with getContent()
 *   - neither             → "Do nothing": the visitor stays on your site
 *
 * The click id (subid) is kept in the PHP session and a cookie, so secondary
 * pages can restore it with restoreFromSession() / restoreFromQuery() without
 * creating a new click, and conversions can be posted back with the subid.
 *
 * To measure how long visitors stay — bounces included, not only the ones who
 * press the offer button — echo timerScript() once before </body>:
 *
 *   <?php echo $client->timerScript(); ?>
 *   </body>
 */

// The tracker serves this file to be downloaded — without this guard a direct
// request would simply execute the class definition and return an empty page.
if (isset($_GET['download'])) {
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="kclient.php"');
    header('Content-Length: ' . filesize(__FILE__));
    readfile(__FILE__);
    exit;
}

class KClickClient
{
    /** @var string tracker base URL, no trailing slash */
    private $apiBase;

    /** @var string campaign token (Campaign editor → Tracking tab) */
    private $token;

    /** @var array request parameters to pass through to the click */
    private $params = [];

    /** @var array|null decoded Click API response */
    private $response = null;

    /** @var string|null resolved Location header from the response */
    private $location = null;

    /** @var bool add force_redirect_offer=1 (redirect straight to the offer) */
    private $forceRedirect = false;

    /** @var bool keep the subid in the PHP session */
    private $useSessions = true;

    /** @var bool print the request log when debug() was called */
    private $debug = false;

    public function __construct($apiBase, $token)
    {
        $this->apiBase = rtrim((string) $apiBase, '/');
        $this->token = (string) $token;
    }

    // ------------------------------------------------------------------
    // Request building
    // ------------------------------------------------------------------

    /** Pass the current query string to the tracker (call before execute()). */
    public function sendAllParams()
    {
        foreach ($_GET as $key => $value) {
            if ($key === '' || $key[0] === '_') {
                continue; // client-internal params (_subid, _new, …)
            }
            $this->param($key, $value);
        }
        if (!empty($_SERVER['HTTP_REFERER'])) {
            $this->param('se_referrer', $_SERVER['HTTP_REFERER']);
        }
        // The page being served — {exit_url} / {entry_url} in the offer URL.
        if (!isset($this->params['page_url']) && !empty($_SERVER['HTTP_HOST'])) {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $this->param('page_url', $scheme . '://' . $_SERVER['HTTP_HOST'] . ($_SERVER['REQUEST_URI'] ?? '/'));
        }
        if (!empty($_SERVER['HTTP_USER_AGENT'])) {
            $this->param('user_agent', $_SERVER['HTTP_USER_AGENT']);
        }
        // Chrome's prefetch proxy announces itself with Sec-Purpose; the
        // tracker's cloak uses it (with the proxy geofeed) to keep such hits
        // out of the datacenter verdicts and to geo-target by the geofeed's
        // country. Server-to-server, the header does not carry over on its
        // own — forward it explicitly.
        if (!empty($_SERVER['HTTP_SEC_PURPOSE'])) {
            $this->param('sec_purpose', $_SERVER['HTTP_SEC_PURPOSE']);
        }
        return $this;
    }

    /** Pass a query-string-like parameter list: `param1=a&param2=b`. */
    public function params($queryString)
    {
        parse_str((string) $queryString, $parsed);
        foreach ((array) $parsed as $key => $value) {
            $this->param($key, $value);
        }
        return $this;
    }

    public function param($name, $value)
    {
        $this->params[(string) $name] = $value;
        return $this;
    }

    /** Use $keyword as the click keyword (Keitaro: source placeholder or title). */
    public function keyword($keyword)
    {
        return $this->param('keyword', $keyword);
    }

    /** Forward utm_* labels from the address bar. */
    public function sendUtmLabels()
    {
        foreach ($_GET as $key => $value) {
            if (strpos($key, 'utm_') === 0) {
                $this->param($key, $value);
            }
        }
        return $this;
    }

    /** Send the current page's URL as the referrer. */
    public function currentPageAsReferrer()
    {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? '';
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        if ($host !== '') {
            $this->param('se_referrer', $scheme . '://' . $host . $uri);
        }
        return $this;
    }

    /** If the stream selected an offer, redirect to it right away. */
    public function forceRedirectOffer()
    {
        $this->forceRedirect = true;
        return $this;
    }

    /** Stop storing the subid in the PHP session (restore needs it back). */
    public function disableSessions()
    {
        $this->useSessions = false;
        return $this;
    }

    public function debug()
    {
        $this->debug = true;
        return $this;
    }

    // ------------------------------------------------------------------
    // Restore (secondary pages — no new click)
    // ------------------------------------------------------------------

    /** Restore a previous visit from the session instead of creating a click. */
    public function restoreFromSession()
    {
        $this->startSession();
        if (!empty($_SESSION['orbitra_kclient_subid'])) {
            $this->clickId = $_SESSION['orbitra_kclient_subid'];
            if (!empty($_SESSION['orbitra_kclient_offer'])) {
                $this->offerUrl = $_SESSION['orbitra_kclient_offer'];
            }
            $this->restored = true;
            $this->restoreMatchingContext();
        }
        return $this;
    }

    /** Restore from the _subid the tracker appends to the URL it sent the
     *  visitor to (and that the site carries forward in its own links). */
    public function restoreFromQuery()
    {
        if (!empty($_GET['_subid'])) {
            $this->clickId = (string) $_GET['_subid'];
            $this->restored = true;

            // The URL carries the click, not the offer, so getOffer() would come
            // back empty on a secondary page — which is exactly where the
            // integration panel tells people to put this. When the same site
            // started the visit, the session still holds the offer for THIS
            // click; the id comparison is what keeps a stale session from
            // handing over some other click's offer.
            if ($this->offerUrl === null) {
                $this->startSession();
                if (!empty($_SESSION['orbitra_kclient_subid'])
                    && $_SESSION['orbitra_kclient_subid'] === $this->clickId
                    && !empty($_SESSION['orbitra_kclient_offer'])) {
                    $this->offerUrl = $_SESSION['orbitra_kclient_offer'];
                }
                if (($_SESSION['orbitra_kclient_subid'] ?? null) === $this->clickId) {
                    $this->restoreMatchingContext();
                }
            }
        }
        return $this;
    }

    // ------------------------------------------------------------------
    // Execution
    // ------------------------------------------------------------------

    /** Execute the campaign's instructions; the page keeps running (Do nothing). */
    public function execute()
    {
        $this->perform();
        if ($this->forceRedirect && $this->location !== null) {
            $this->redirect($this->location);
        }
        $this->armPopup();
        return $this;
    }

    /** popupScript() already printed by hand — the automatic copy stays out. */
    private $popupPrinted = false;
    private $popupArmed = false;

    /**
     * The conversion popup needs no line of code on the page: when the page
     * keeps running and the campaign has the popup switched on, its tag is
     * printed at the very end of the response (browsers run a script placed
     * after </html> just the same). Pages that are not HTML are left alone.
     */
    private function armPopup()
    {
        if ($this->popupArmed) {
            return;
        }
        $this->popupArmed = true;
        $self = $this;
        register_shutdown_function(function () use ($self) {
            $self->printPopupAtShutdown();
        });
    }

    /** @internal shutdown hook of armPopup() */
    public function printPopupAtShutdown()
    {
        if ($this->popupPrinted) {
            return;
        }
        foreach (headers_list() as $h) {
            if (stripos($h, 'content-type:') === 0 && stripos($h, 'text/html') === false) {
                return;
            }
            if (stripos($h, 'location:') === 0) {
                return;
            }
        }
        echo $this->popupScript();
        echo $this->replayScript();
        echo $this->browserCheckScript();
    }

    /** Execute and stop the page when the tracker said redirect / show content. */
    public function executeAndBreak()
    {
        $this->perform();
        if ($this->location !== null) {
            $this->redirect($this->location);
        }
        if ($this->response !== null && $this->response['body'] !== null) {
            header('Content-Type: ' . ($this->response['contentType'] ?? 'text/html; charset=utf-8'));
            echo $this->response['body'];
            if (strpos((string) ($this->response['contentType'] ?? 'text/html'), 'text/html') === 0) {
                echo $this->matchingScript();
            }
            exit;
        }
        $this->armPopup();
        return $this;
    }

    /**
     * The offer URL of the selected stream, or $default when the tracker did
     * not resolve one. A bare id — getOffer(42) — or array('offer_id' => N)
     * picks a specific offer of the stream (the URL carries offer_id — the
     * tracker honors it on the landing→offer transition).
     *
     * The bare-id form is what the integration panel documents, so it must
     * keep working: an id arrives as an int from PHP code and as a numeric
     * string from a template.
     */
    public function getOffer($opts = null, $default = null)
    {
        $this->perform();
        $url = $this->offerUrl;
        if (is_int($opts) || (is_string($opts) && ctype_digit($opts))) {
            $opts = array('offer_id' => (int) $opts);
        }
        if ($url !== null && is_array($opts) && !empty($opts['offer_id'])) {
            // The tracker already put its own offer_id on the transition link,
            // so appending a second one leaves the URL carrying both. Take the
            // existing one out first and the caller's choice is the only one
            // there — a parser that reads the FIRST occurrence would otherwise
            // silently send the visitor to the offer the tracker picked.
            $url = preg_replace('/([?&])offer_id=[^&]*/', '$1', (string) $url);
            $url = preg_replace('/[?&]+$/', '', str_replace(array('?&', '&&'), array('?', '&'), $url));
            $sep = strpos($url, '?') === false ? '?' : '&';
            $url = $url . $sep . 'offer_id=' . (int) $opts['offer_id'];
        }
        if ($url !== null && strpos((string) $url, '_lp=1') !== false) {
            // Landing time for the tracker's Time-since-LP-click metric. Only
            // on the tracker's own transition link — a raw offer URL would pass
            // the parameter straight through to the affiliate network.
            $elapsed = $this->landingElapsedSeconds();
            if ($elapsed !== null) {
                $sep = strpos((string) $url, '?') === false ? '?' : '&';
                $url = $url . $sep . '_lt=' . $elapsed;
            }
        }
        return $url !== null ? $url : $default;
    }

    /**
     * <script> that reports how long this visitor stayed — bounce included.
     *
     * getOffer()'s _lt only measures visitors who press the offer button, so a
     * page that bores everyone away reports nothing at all. Echo this once
     * before </body> and the tracker gets a "Time on LP" (and scroll depth) for
     * every visit, in the Logs and as a report dimension:
     *
     *     <?php echo $client->timerScript(); ?>
     *     </body>
     *
     * Returns '' when no click was registered — there would be nothing to
     * attribute the time to.
     */
    public function timerScript()
    {
        $this->perform();
        $clickId = (string) ($this->clickId !== null ? $this->clickId : '');
        if ($clickId === '') {
            return '';
        }
        $endpoint = rtrim((string) $this->apiBase, '/') . '/pixel.gif';
        return $this->matchingScript() . "<script>(function(){var u=" . json_encode($endpoint, JSON_UNESCAPED_SLASHES)
            . ",k=" . json_encode($clickId, JSON_UNESCAPED_SLASHES) . ";"
            . "var ms=0,mark=Date.now(),off=document.hidden===true,depth=0,sent=-1,sentD=-1;"
            . "function acc(){var n=Date.now();if(!off){ms+=n-mark;}mark=n;}"
            . "function deep(){try{var d=document.documentElement,b=document.body||{},"
            . "h=Math.max(d.scrollHeight||0,b.scrollHeight||0,d.offsetHeight||0),"
            . "v=window.innerHeight||d.clientHeight||0,y=window.pageYOffset||d.scrollTop||0,"
            . "p=h>v?Math.round(((y+v)/h)*100):100;if(p>depth){depth=p<0?0:(p>100?100:p);}}catch(e){}}"
            . "function send(){acc();var t=Math.round(ms/1000);if(t<=sent&&depth<=sentD){return;}"
            . "if(t<sent){t=sent;}sent=t;sentD=depth;"
            . "var q=u+'?action=lp&subid='+encodeURIComponent(k)+'&t='+t+'&s='+depth+'&_='+Date.now();"
            . "try{if(navigator.sendBeacon&&navigator.sendBeacon(q)){return;}}catch(e){}"
            . "try{if(window.fetch){fetch(q,{keepalive:true,mode:'no-cors'}).catch(function(){});return;}}catch(e){}"
            . "var i=new Image();i.src=q;}"
            . "document.addEventListener('visibilitychange',function(){acc();off=document.hidden===true;"
            . "mark=Date.now();if(off){deep();send();}});"
            . "window.addEventListener('pagehide',function(){deep();send();});"
            . "window.addEventListener('beforeunload',function(){deep();send();});"
            . "try{window.addEventListener('scroll',deep,{passive:true});}catch(e){window.addEventListener('scroll',deep);}"
            . "deep();var steps=[5,15,30,60],i=0;(function next(){var prev=i>0?steps[i-1]:0;"
            . "var wait=i<steps.length?(steps[i]-prev):60;setTimeout(function(){i++;deep();send();next();},wait*1000);})();"
            . "})();</script>";
    }

    /** browserCheckScript() already printed by hand — the automatic copy stays out. */
    private $bcPrinted = false;

    /**
     * <script> that reports browser-check signals (Settings → Bot protection)
     * for this click. Printed automatically at the end of the page; echo it
     * yourself to place it earlier: <?php echo $client->browserCheckScript(); ?>
     */
    public function browserCheckScript()
    {
        $this->perform();
        $info = is_array($this->response['info'] ?? null) ? $this->response['info'] : [];
        $bc = is_array($info['bc'] ?? null) ? $info['bc'] : null;
        if ($this->bcPrinted || $bc === null || empty($bc['script']) || empty($bc['endpoint'])) {
            return '';
        }
        $this->bcPrinted = true;
        return '<script src="' . htmlspecialchars((string) $bc['script'], ENT_QUOTES, 'UTF-8')
            . '" data-orbitra-bc="'
            . htmlspecialchars(json_encode($bc, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES, 'UTF-8')
            . '" defer charset="utf-8"></script>';
    }

    /** replayScript() already printed by hand — the automatic copy stays out. */
    private $replayPrinted = false;

    /**
     * <script> that records this visit (landing editor → Session recordings)
     * when the tracker sampled this click. Printed automatically with the
     * popup at the end of the page; echo it yourself to place it earlier:
     *     <?php echo $client->replayScript(); ?>
     */
    public function replayScript()
    {
        $this->perform();
        $info = is_array($this->response['info'] ?? null) ? $this->response['info'] : [];
        $replay = is_array($info['replay'] ?? null) ? $info['replay'] : null;
        if ($this->replayPrinted || $replay === null || empty($replay['script']) || empty($replay['endpoint'])) {
            return '';
        }
        $this->replayPrinted = true;
        return '<script src="' . htmlspecialchars((string) $replay['script'], ENT_QUOTES, 'UTF-8')
            . '" data-orbitra-replay="'
            . htmlspecialchars(json_encode($replay, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES, 'UTF-8')
            . '" defer charset="utf-8"></script>';
    }

    /**
     * <script> that shows the conversion popup (Settings → Plugins) when this
     * click qualifies for one. The tracker decides server-side — bot / safe
     * page / campaign override / global switch — and ships the whole config in
     * the Click API response, so this is a single tag, no extra request:
     *
     *     <?php echo $client->popupScript(); ?>
     *     </body>
     *
     * Returns '' when the plugin is off for this visit.
     */
    public function popupScript()
    {
        $this->perform();
        $info = is_array($this->response['info'] ?? null) ? $this->response['info'] : [];
        $popup = is_array($info['popup'] ?? null) ? $info['popup'] : null;
        if ($popup === null || empty($popup['script']) || empty($popup['offer']) || empty($popup['endpoint'])) {
            return '';
        }
        $this->popupPrinted = true;
        return '<script src="' . htmlspecialchars((string) $popup['script'], ENT_QUOTES, 'UTF-8')
            . '" data-orbitra-popup="'
            . htmlspecialchars(json_encode($popup, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES, 'UTF-8')
            . '" defer charset="utf-8"></script>';
    }

    /** Seconds since this session's visit began — null when unknown (sessions
     *  disabled, no visit stored yet, or a nonsensical clock). */
    private function landingElapsedSeconds()
    {
        if (!$this->useSessions) {
            return null;
        }
        $this->startSession();
        if (empty($_SESSION['orbitra_kclient_visit_ts']) || !is_numeric($_SESSION['orbitra_kclient_visit_ts'])) {
            return null;
        }
        $elapsed = time() - (int) $_SESSION['orbitra_kclient_visit_ts'];
        if ($elapsed <= 0) {
            return null;
        }
        return min($elapsed, 604800);
    }

    /** Stream content ("Show as HTML/text") — banner blocks, content injection. */
    public function getContent()
    {
        $this->perform();
        return $this->response['body'] ?? null;
    }

    public function getBody()      { return $this->getContent(); }
    public function getSubid()     { $this->perform(); return $this->clickId; }
    public function getHeaders()   { $this->perform(); return $this->response['headers'] ?? []; }

    /** Raw case-preserved identity for the operator's own Pixel init (not an event ID). */
    public function getExternalId()
    {
        if ((string) ($this->params['meta_matching'] ?? '1') === '0') { return null; }
        $this->perform();
        return $this->matching['meta_external_id'] ?? null;
    }

    /** Echo early in <head>, after consent, to collect cookies created later by a Pixel. */
    public function matchingScript()
    {
        if ((string) ($this->params['meta_matching'] ?? '1') === '0') { return ''; }
        $this->perform();
        if (!is_array($this->matching)) { return ''; }
        $config = $this->matching;
        $config['endpoint'] = $this->apiBase . '/pixel.gif?action=matching';
        return '<script src="' . htmlspecialchars($this->apiBase . '/meta-matching.js', ENT_QUOTES, 'UTF-8')
            . '" data-orbitra-matching="'
            . htmlspecialchars(json_encode($config, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES, 'UTF-8')
            . '"></script>';
    }

    /** Bot / uniqueness verdicts are decided server-side on redirect visits;
     *  the Click API does not expose them yet — null means "not available". */
    public function isBot()        { return null; }
    public function isUnique($type = 'campaign') { return null; }

    /**
     * Tracker-side conversion URL for this click (email pixels, thank-you pages).
     *
     * $params may carry tid and sub_id_1..30: the sub_id values are written
     * onto the click together with the conversion, e.g. a backfix page tags
     * its lead with array('sub_id_10' => 'backfix_lp2') — the original click
     * keeps its attribution, no second click is counted.
     */
    public function getConversionUrl($status = 'lead', $payout = 0, $params = array())
    {
        $this->perform();
        if ($this->clickId === null) {
            return null;
        }
        $url = $this->apiBase . '/pixel.gif?action=conversion'
            . '&subid=' . urlencode($this->clickId)
            . '&status=' . urlencode((string) $status)
            . '&payout=' . urlencode((string) $payout);
        $extra = array();
        foreach ((array) $params as $key => $value) {
            $key = (string) $key;
            if (($key === 'tid' || preg_match('/^sub_id_([1-9]|[12][0-9]|30)$/', $key) === 1)
                && is_scalar($value) && (string) $value !== '') {
                $extra[$key] = (string) $value;
            }
        }
        if ($extra) {
            $url .= '&' . http_build_query($extra);
        }
        return $url;
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    private $clickId = null;
    private $offerUrl = null;
    private $restored = false;
    private $executed = false;
    private $matching = null;

    private function restoreMatchingContext()
    {
        $stored = $_SESSION['orbitra_kclient_matching'] ?? null;
        // A site's session can contain multiple integrations. Never forward a
        // bearer capability minted by one tracker to a different tracker host.
        if (is_array($stored) && ($stored['subid'] ?? null) === $this->clickId
            && ($_SESSION['orbitra_kclient_matching_base'] ?? null) === $this->apiBase) {
            $this->matching = $stored;
        }
    }

    /** Visitor context, not the hosting server's IP/User-Agent. Explicit params win. */
    private function browserContext()
    {
        $context = [];
        if (!empty($_SERVER['HTTP_USER_AGENT'])) { $context['user_agent'] = $_SERVER['HTTP_USER_AGENT']; }
        // Reverse-proxy deployments must configure their trusted proxy/server
        // REMOTE_ADDR or explicitly param('ip', verifiedVisitorIp). Never trust
        // arbitrary forwarded headers from a public request here.
        if (filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP)) { $context['ip'] = $_SERVER['REMOTE_ADDR']; }
        if (!empty($_SERVER['HTTP_REFERER'])) { $context['se_referrer'] = $_SERVER['HTTP_REFERER']; }
        // The visitor's Accept-Language. Sent even when empty: "no language"
        // is a bot signal, and without the key the tracker cannot tell it
        // from an old client that never forwarded the header.
        $context['language'] = isset($_SERVER['HTTP_ACCEPT_LANGUAGE']) ? (string) $_SERVER['HTTP_ACCEPT_LANGUAGE'] : '';
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        if (!empty($_SERVER['HTTP_HOST'])) {
            $context['landing_page_url'] = $scheme . '://' . $_SERVER['HTTP_HOST'] . ($_SERVER['REQUEST_URI'] ?? '/');
        }
        // Facebook's app downloads a page before the visitor opens it and says so
        // with "X-Purpose: preview". Tell the tracker, so that download is not
        // counted as a click. no-store makes the app request the page again on
        // the real open; without it the visitor could see the preloaded copy,
        // whose click was never recorded — so when headers are already out, the
        // request is left to count as an ordinary click.
        if (strcasecmp((string) ($_SERVER['HTTP_X_PURPOSE'] ?? ''), 'preview') === 0 && !headers_sent()) {
            header('Cache-Control: no-store');
            $context['x_purpose'] = 'preview';
        }
        if ((string) ($this->params['meta_matching'] ?? '1') === '0') { return $context; }
        if (is_string($_GET['fbclid'] ?? null)) { $context['fbclid'] = $_GET['fbclid']; }
        foreach (['_fbp' => 'fbp', '_fbc' => 'fbc', 'orbitra_visitor' => 'meta_external_id'] as $cookie => $key) {
            if (is_string($_COOKIE[$cookie] ?? null) && $_COOKIE[$cookie] !== '') { $context[$key] = $_COOKIE[$cookie]; }
        }
        if (empty($context['meta_external_id']) && !empty($_SERVER['HTTP_USER_AGENT'])) {
            $context['meta_external_id'] = bin2hex(random_bytes(16));
        }
        return $context;
    }

    /**
     * Keitaro-compatible ?exit=1 on the page URL: a backfix / exit hop of a
     * visitor this site already registered. The previous click is restored
     * (session first, then the orbitra_subid cookie) instead of sending a new
     * one, and any ?sub_id_N= on the page URL is written onto that click
     * through the pixel's action=update — so a backfix page can tag the
     * original click without inflating the click count. A visitor with no
     * known click is counted normally.
     */
    private function restoreExitVisit()
    {
        $flag = $_GET['exit'] ?? null;
        if (!is_scalar($flag) || !in_array(strtolower(trim((string) $flag)), ['1', 'true', 'yes'], true)) {
            return false;
        }
        $this->restoreFromSession();
        if (!$this->restored) {
            $cookie = $_COOKIE['orbitra_subid'] ?? null;
            if (is_string($cookie) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $cookie) === 1) {
                $this->clickId = $cookie;
                $this->restored = true;
            }
        }
        if (!$this->restored) {
            return false;
        }
        $updates = [];
        for ($i = 1; $i <= 30; $i++) {
            $key = 'sub_id_' . $i;
            if (isset($_GET[$key]) && is_scalar($_GET[$key]) && (string) $_GET[$key] !== '') {
                $updates[$key] = (string) $_GET[$key];
            }
        }
        if ($updates) {
            $this->httpGet($this->apiBase . '/pixel.gif?action=update&subid=' . urlencode($this->clickId)
                . '&' . http_build_query($updates));
        }
        return true;
    }

    private function perform()
    {
        if ($this->executed || $this->restored) {
            return;
        }
        if ($this->restoreExitVisit()) {
            return;
        }
        $this->executed = true;

        $query = array_merge($this->browserContext(), [
            'token' => $this->token,
            'info'  => '1',
        ]);
        if ($this->forceRedirect) {
            $query['force_redirect_offer'] = '1';
        }
        foreach ($this->params as $key => $value) {
            $query[(string) $key] = $value;
        }

        $url = $this->apiBase . '/click_api/v3?' . http_build_query($query);
        $raw = $this->httpGet($url);

        if ($this->debug) {
            echo '<!-- KClickClient request: ' . htmlspecialchars($url, ENT_QUOTES) . ' -->';
        }

        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            if ($this->debug) {
                echo '<!-- KClickClient: no response from tracker -->';
            }
            return;
        }
        $this->response = $decoded;

        foreach ((array) ($decoded['headers'] ?? []) as $header) {
            if (stripos((string) $header, 'Location:') === 0) {
                $this->location = trim(substr((string) $header, 9));
                break;
            }
        }

        $info = $decoded['info'] ?? [];
        $this->matching = is_array($info['matching'] ?? null) ? $info['matching'] : null;
        if ($this->matching !== null && !empty($this->matching['meta_external_id'])) {
            $identity = (string) $this->matching['meta_external_id'];
            if (!headers_sent()) {
                setcookie('orbitra_visitor', $identity, [
                    'expires' => time() + 90 * 86400, 'path' => '/', 'samesite' => 'Lax',
                    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'httponly' => false,
                ]);
                $_COOKIE['orbitra_visitor'] = $identity;
            }
        }
        if (!empty($info['sub_id'])) {
            $this->clickId = (string) $info['sub_id'];
        }
        // A preload the tracker did not count: its id has no click behind it, so
        // it must not replace the visitor's real click in the session or cookie.
        $isPreload = !empty($info['prefetch']);
        if (!empty($info['sub_id']) && !$isPreload) {
            $this->startSession();
            $_SESSION['orbitra_kclient_subid'] = $this->clickId;
            $_SESSION['orbitra_kclient_matching'] = $this->matching;
            $_SESSION['orbitra_kclient_matching_base'] = $this->apiBase;
            // When this visit began — the source of the _lt landing-time
            // parameter getOffer() appends to the tracker's transition link.
            if (empty($_SESSION['orbitra_kclient_visit_ts'])) {
                $_SESSION['orbitra_kclient_visit_ts'] = time();
            }
            @setcookie('orbitra_subid', $this->clickId, time() + 86400, '/');
        }
        // offer_link is the signed tracker-side transition (continues this click);
        // url is the raw offer template — both valid, the signed one is better.
        if (!empty($info['offer_link'])) {
            $this->offerUrl = (string) $info['offer_link'];
        } elseif (!empty($info['url'])) {
            $this->offerUrl = (string) $info['url'];
        }
        if ($this->offerUrl !== null && !$isPreload) {
            $this->startSession();
            $_SESSION['orbitra_kclient_offer'] = $this->offerUrl;
        }
    }

    private function redirect($url)
    {
        header('Location: ' . $url, true, 302);
        exit;
    }

    private function startSession()
    {
        if (!$this->useSessions) {
            return;
        }
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
    }

    /** @return string|null */
    private function httpGet($url)
    {
        $timeout = 8;
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
            curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
            $body = curl_exec($ch);
            $err = curl_error($ch);
            // curl_close() is a no-op since PHP 8 and deprecated since 8.5 — skip it.
            if ($body === false) {
                if ($this->debug) {
                    echo '<!-- KClickClient curl error: ' . htmlspecialchars($err, ENT_QUOTES) . ' -->';
                }
                return null;
            }
            return (string) $body;
        }

        $ctx = stream_context_create(['http' => ['timeout' => $timeout]]);
        $result = @file_get_contents($url, false, $ctx);
        return is_string($result) ? $result : null;
    }
}
