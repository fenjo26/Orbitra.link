<?php
require_once 'config.php';

$host = $_SERVER['HTTP_HOST'];
// Remove port if exists (e.g. localhost:8080)
$host = preg_replace('/:\d+$/', '', $host);

// Route based on Domain
$stmt = $pdo->prepare("SELECT * FROM domains WHERE name = ? LIMIT 1");
$stmt->execute([$host]);
$domain = $stmt->fetch();
// A parked domain (row found) leaves the statement mid-scan, and an open
// statement holds a WAL read snapshot until it is reset — the whole click
// flow below (include index.php) would then run with the log pinned. A miss
// exhausts the cursor by itself; a hit must be released here.
$stmt->closeCursor();

// A manually disabled domain serves nothing: 404 the whole host before any
// routing, tracking included.
if ($domain && strtolower((string)($domain['status'] ?? 'OK')) === 'disabled') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('404 Not Found');
}

// Admin panel / admin API visibility on this host. A parked domain with
// admin_access=0 keeps tracking (campaign aliases, /r/, postback, click API)
// but the panel and api.php answer 404, so the admin surface stays on the
// hosts the operator manages the tracker from. Hosts that are not parked
// are unaffected.
$adminAllowed = !$domain || (int)($domain['admin_access'] ?? 1) === 1;
$orbitraDenyAdmin = static function (): void {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('404 Not Found');
};

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// The built-in server hands out any file that exists. Same denials as nginx and
// .htaccess: the database, tracker sources, uploads' storage, dotfiles.
$orbitraDeniedUri = rawurldecode((string) $uri);
if ($orbitraDeniedUri !== '/data/orbitra-extension.zip'
    && (preg_match('#^/+(?:cli|tests|core|vendor|migrations|aggregator_engines|var|geo|data|landings|_internal_assets)(?:/|$)#i', $orbitraDeniedUri)
        || preg_match('#\.(?:sqlite|sqlite3|db)(?:-wal|-shm|-journal)?$|\.(?:env|log|bak|sql|sh|md|phar|lock)$#i', $orbitraDeniedUri)
        || preg_match('#/\.(?!well-known(?:/|$))#', $orbitraDeniedUri))
    && file_exists(__DIR__ . $orbitraDeniedUri)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('404 Not Found');
}

// Fast-fail common browser static asset requests that shouldn't trigger tracking.
// A miss is not necessarily a 404: a local landing's relative paths arrive at the
// domain root, so hand the request to index.php, which resolves it against the
// landing the visitor was shown and 404s itself if that leads nowhere.
if (preg_match('/\.(ico|png|jpg|jpeg|gif|bmp|webp|avif|css|js|mjs|json|woff|woff2|ttf|otf|eot|svg|map|webmanifest|mp4|webm|m4v|ogv|mp3|ogg|wav|m4a)$/i', $uri)) {
    $file = __DIR__ . $uri;
    if (!file_exists($file)) {
        include 'index.php';
        exit;
    }
}

if ($domain) {
    if ($uri === '/') {
        // A domain bound to a PWA landing (domains.pwa_landing_id) hands its
        // root to index.php, which logs the organic click and serves the
        // store page from "/" — it takes precedence over campaign parking on
        // the root path, matching the production router where index.php sees
        // the domain row first. Explicit ?campaign_id= still wins inside
        // index.php.
        if (!empty($domain['pwa_landing_id'])) {
            include 'index.php';
            exit;
        }
        if (!empty($domain['root_landing_id'])) {
            include 'index.php';
            exit;
        }
        if ($domain['index_campaign_id']) {
            $_GET['campaign_id'] = $domain['index_campaign_id'];
            include 'index.php';
            exit;
        }
    }
    else {
        // The bundles' own routes, /lander/<slug>/… and /offers/<id>/…: a
        // PWA shown by its own path lives there. Production nginx hands every
        // unknown path to index.php; the dev router used to drop these into
        // the panel on a domain with nothing bound to its root.
        if (preg_match('#^/(?:lander|offers)/#', $uri)) {
            include 'index.php';
            exit;
        }

        // Static site bound to domain root: delegate unknown paths directly to
        // index.php without injecting $_GET['campaign'], so index.php can check
        // real campaign aliases first and otherwise serve the site's HTML pages.
        if (!empty($domain['root_landing_id'])
            && $uri !== '/admin' && $uri !== '/admin.php' && $uri !== '/api.php'
            && strpos($uri, '/frontend/dist/') !== 0
            && !file_exists(__DIR__ . $uri)) {
            include 'index.php';
            exit;
        }

        // Fallback for subpaths on this domain. Route aliased campaign or 404
        if (preg_match('#^/([^/]+)$#', $uri, $matches) && $uri !== '/admin' && $uri !== '/api.php') {
            $alias = $matches[1];
            // Set for index.php consumption
            $_GET['campaign'] = $alias;
            // Also pass catch_404 info in case alias fails
            if ($domain['catch_404'] && $domain['index_campaign_id']) {
                $_GET['fallback_campaign_id'] = $domain['index_campaign_id'];
            }
            include 'index.php';
            exit;
        }

        // Catch 404 for deeper paths (if the requested path is not a file)
        if ($domain['catch_404'] && $domain['index_campaign_id'] && !file_exists(__DIR__ . $uri) && $uri !== '/admin' && $uri !== '/api.php') {
            $_GET['campaign_id'] = $domain['index_campaign_id'];
            include 'index.php';
            exit;
        }
    }
}

// A local offer's HTML pages go through index.php on every host, as nginx and
// .htaccess route them (macros, <base>, browser pixel, Lead on thank-you):
// offers/<id>/ is a real directory, so the file-exists fall-through below
// would otherwise serve them raw.
if (preg_match('#^/offers/[^/]+/.*\.(?:s?html?|xhtml|svg|xml)$#i', (string) $uri)) {
    include 'index.php';
    exit;
}

// Second hop of a double meta refresh redirect: a tracker page on any host,
// never the admin panel (index.php answers it before anything else).
if (($uri === '/' || $uri === '') && isset($_GET['_dm'])) {
    include 'index.php';
    exit;
}

// Serve admin panel for root
if ($uri === '/' || $uri === '') {
    if (!$adminAllowed) {
        $orbitraDenyAdmin();
    }
    include 'admin.php';
    exit;
}

// Standard Routing
if (preg_match('#^/r/.*#', $uri)) {
    include 'index.php';
    exit;
}
elseif (preg_match('#^/' . preg_quote($postback_key) . '/postback/?(?:\?.*)?$#', $_SERVER["REQUEST_URI"])) {
    include 'postback.php';
    exit;
}
// Any other /<key>/postback carries a key this installation does not use —
// answered with a 404 of its own, never the panel's catch-all 200.
elseif (preg_match('#^/[^/]+/postback/?(?:\?.*)?$#', $_SERVER["REQUEST_URI"])) {
    require_once __DIR__ . '/core/postback_key.php';
    orbitraRejectUnknownPostbackKey($pdo);
}
elseif ($uri === '/api.php') {
    if (!$adminAllowed) {
        $orbitraDenyAdmin();
    }
    include 'api.php';
    exit;
}
elseif ($uri === '/click_api/v3' || $uri === '/click_api/v3/') {
    require_once __DIR__ . '/core/click_api.php';
    orbitraClickApiV3($pdo);
    exit;
}
// LeadForge bridge + CRM ingest: the generated order.php / thank_you.php run
// inside index.php's in-process route (steered by the orbitra_lp / orbitra_lo
// cookies), and /crm-ingest is index.php's public POST endpoint. The push
// endpoints (/push_subscribe, /push_unsubscribe, /push-unsubscribe) are the
// same kind of public index.php route — without this, the single-segment
// alias branch below swallows them and answers empty 200s (the trap /crm-ingest
// already documented; nginx deployments never see it because they route
// everything to index.php directly, Apache/router.php ones do).
elseif (preg_match('#^/(order|thank_you)\.php$#', $uri)
    || in_array($uri, ['/crm-ingest', '/push_subscribe', '/push_unsubscribe', '/push-unsubscribe'], true)) {
    include 'index.php';
    exit;
}
// Support for root aliases even when domain is not parked (e.g., localhost testing)
// Real files at the domain root (sw.js, banner.js, …) must NOT enter the alias
// branch: matching it skips the static-file branch later in this chain, and the
// request dies as an empty 200 — that killed /sw.js (service worker). This
// mirrors Apache's RewriteCond !-f.
elseif (preg_match('#^/([^/]+)$#', $uri, $matches)
    && !file_exists(__DIR__ . $uri)
    && !in_array($uri, ['/', '/admin', '/admin.php', '/router.php', '/api.php', '/click.php', '/postback.php', '/robots.txt', '/favicon.ico', '/crm-ingest'], true)) {
    $alias = $matches[1];

    // Check if it's a valid campaign alias before consuming it. The statement
    // must be released BEFORE the include: a found row leaves the cursor
    // mid-scan, an open cursor holds a WAL read snapshot until request end,
    // and the whole click flow below used to run with the log pinned by this
    // very lookup (measured: avg 0.9 ms, p99 7 ms per click — the single
    // largest reader on the router path; ТЗ 1.9.7).
    $stmtAlias = $pdo->prepare("SELECT id FROM campaigns WHERE alias = ? LIMIT 1");
    $stmtAlias->execute([$alias]);
    $aliasExists = (bool) $stmtAlias->fetchColumn();
    $stmtAlias->closeCursor();
    if ($aliasExists) {
        $_GET['campaign'] = $alias;
        include 'index.php';
        exit;
    }
}
elseif ($uri === '/api.php') {
    include 'api.php';
    exit;
}
elseif (preg_match('#^/frontend/dist/(assets/.+)$#', $uri)) {
    // Serve Vite build assets
    $file = __DIR__ . $uri;
    if (file_exists($file)) {
        $ext = pathinfo($file, PATHINFO_EXTENSION);
        $contentTypes = [
            'js' => 'application/javascript',
            'css' => 'text/css',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'svg' => 'image/svg+xml',
            'woff' => 'font/woff',
            'woff2' => 'font/woff2',
        ];
        $contentType = $contentTypes[$ext] ?? 'application/octet-stream';
        header("Content-Type: $contentType");
        header("Cache-Control: no-store, no-cache, must-revalidate");
        readfile($file);
        exit;
    }
}
elseif (preg_match('#^/frontend/dist/vite\.svg$#', $uri)) {
    $file = __DIR__ . '/frontend/dist/vite.svg';
    if (file_exists($file)) {
        header("Content-Type: image/svg+xml");
        readfile($file);
        exit;
    }
}
elseif (file_exists(__DIR__ . $uri) && $uri !== '/' && $uri !== '/admin.php' && $uri !== '/router.php') {
    return false; // serve the requested resource as-is.
}
else {
    if (!$adminAllowed) {
        $orbitraDenyAdmin();
    }
    include 'admin.php'; // Default to admin panel if no resource is found or asked for index
}
