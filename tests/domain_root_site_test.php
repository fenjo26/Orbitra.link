<?php
// tests/domain_root_site_test.php
//
// Direct "domain root = multi-page static site" binding
// (domains.root_landing_id, migration 90). A bound domain serves a local
// landing archive straight from "/" and its subpaths (HTML pages, subfolders,
// clean URLs, CSS/JS/images without cookies, optional 404.html) without
// /lander/<slug>/ prefixes, while preserving every tracker route and campaign
// alias.
//
// Run: php tests/domain_root_site_test.php

require_once __DIR__ . '/lib/http.php';
require_once __DIR__ . '/../core/PwaLanding.php';
require_once __DIR__ . '/../core/landing_path.php';

$testPassed = true;
function assertTrue($condition, string $message): bool {
    global $testPassed;
    if (!$condition) {
        fwrite(STDERR, "FAILED: $message\n");
        $testPassed = false;
    } else {
        echo "✓ $message\n";
    }
    return (bool) $condition;
}
function assertContains(string $needle, $haystack, string $message): bool {
    global $testPassed;
    if (strpos((string) $haystack, $needle) === false) {
        fwrite(STDERR, "FAILED: $message\n  Expected to contain: $needle\n  Actual: " . substr((string) $haystack, 0, 200) . "\n");
        $testPassed = false;
    } else {
        echo "✓ $message\n";
    }
    return true;
}
function assertNotContains(string $needle, $haystack, string $message): bool {
    global $testPassed;
    if (strpos((string) $haystack, $needle) !== false) {
        fwrite(STDERR, "FAILED: $message\n  Must NOT contain: $needle\n");
        $testPassed = false;
    } else {
        echo "✓ $message\n";
    }
    return true;
}
function cleanupDir(string $dir): void {
    if (!is_dir($dir)) {
        return;
    }
    foreach (array_reverse(glob($dir . '/*') ?: []) as $item) {
        is_dir($item) ? cleanupDir($item) : @unlink($item);
    }
    @rmdir($dir);
}

$repoRoot = dirname(__DIR__);
$harness = new OrbitraTestHarness($repoRoot);
$madeDirs = [];

// Force PHP direct asset streaming so we can assert on actual asset bodies
// under php -S (which does not process nginx's X-Accel-Redirect).
putenv('ORBITRA_ASSET_FALLBACK=1');

try {
    $harness->start();
    // Trigger migrations on the sandboxed DB.
    $harness->get('/nonexistent-boot-probe');
    $pdo = $harness->getPdo();

    // ------------------------------------------------------------------
    // 1. Migration 90 adds domains.root_landing_id.
    // ------------------------------------------------------------------
    $dcols = $pdo->query("PRAGMA table_info(domains)")->fetchAll(PDO::FETCH_COLUMN, 1);
    assertTrue(in_array('root_landing_id', $dcols, true), 'migration 90 added domains.root_landing_id');

    // ------------------------------------------------------------------
    // Seed a multi-page local landing inside the sandbox working dir.
    // ------------------------------------------------------------------
    $slug = 'static-site-' . bin2hex(random_bytes(4));
    $pdo->prepare("INSERT INTO landings (name, url, type, state, slug, is_archived) VALUES (?, '', 'local', 'active', ?, 0)")
        ->execute(['Corp Static Site', $slug]);
    $siteLandingId = (int) $pdo->lastInsertId();

    $siteDir = $harness->getWorkingDir() . '/landings/' . $slug;
    @mkdir($siteDir . '/css', 0775, true);
    @mkdir($siteDir . '/img', 0775, true);
    @mkdir($siteDir . '/blog', 0775, true);
    $madeDirs[] = $siteDir;

    file_put_contents($siteDir . '/index.html', '<!doctype html><html><head><title>Home</title><link rel="stylesheet" href="/css/style.css"></head><body><h1>Home Page</h1><a href="about.html">About</a><a href="{offer}">CTA</a><span>{subid}</span></body></html>');
    file_put_contents($siteDir . '/about.html', '<!doctype html><html><head><title>About</title></head><body><h1>About Us</h1><p>sub={subid}</p></body></html>');
    file_put_contents($siteDir . '/blog/index.html', '<!doctype html><html><head><title>Blog</title><link rel="stylesheet" href="sub.css"></head><body><h1>Blog Index</h1></body></html>');
    file_put_contents($siteDir . '/blog/post-1.html', '<!doctype html><html><head><title>Post 1</title></head><body><h1>First Post</h1></body></html>');
    file_put_contents($siteDir . '/404.html', '<!doctype html><html><head><title>Custom 404</title></head><body><h1>Custom Missing Page</h1></body></html>');
    file_put_contents($siteDir . '/css/style.css', 'body { color: #123456; }');
    file_put_contents($siteDir . '/blog/sub.css', '.post { margin: 12px; }');
    file_put_contents($siteDir . '/img/logo.png', "\x89PNG\r\n\x1a\nFAKEPNG");
    file_put_contents($siteDir . '/.env', 'SECRET=never-expose');
    file_put_contents($siteDir . '/secret.php', '<?php echo "LEAKED_PHP";');

    // Also seed campaigns + settings for precedence and macro tests.
    $seedCampaign = static function (int $cid, string $alias, int $oid, string $offerUrl, int $sid) use ($pdo): void {
        $pdo->prepare("INSERT INTO campaigns (id, name, alias, token, state, is_archived) VALUES (?, ?, ?, ?, 'active', 0)")
            ->execute([$cid, "Camp $cid", $alias, "tok$cid"]);
        $pdo->prepare("INSERT INTO offers (id, name, url, is_local, state, is_archived) VALUES (?, ?, ?, 0, 'active', 0)")
            ->execute([$oid, "Offer $oid", $offerUrl]);
        $pdo->prepare("INSERT INTO streams (id, campaign_id, offer_id, name, type, position, schema_type, schema_custom_json, is_active, collect_clicks) VALUES (?, ?, ?, ?, 'regular', 1, 'redirect', ?, 1, 1)")
            ->execute([$sid, $cid, $oid, "Stream $sid", json_encode(['offers' => [['id' => $oid, 'weight' => 100]]])]);
    };
    $seedCampaign(42, 'rootcamp', 4200, 'https://offers.example.com/root-campaign', 420);
    $seedCampaign(9, 'othercamp', 900, 'https://offers.example.com/other-campaign', 90);
    foreach ([['postback_key', 'testkey90'], ['ignore_prefetch', '0'], ['stats_enabled', '1']] as [$k, $v]) {
        $pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)")->execute([$k, $v]);
    }

    $pdo->prepare("INSERT INTO domains (name, index_campaign_id, catch_404, is_noindex, root_landing_id, status) VALUES ('127.0.0.1', 42, 0, 0, ?, 'OK')")
        ->execute([$siteLandingId]);

    $getNoFollow = static function (string $path, array $headers = []) use ($harness): array {
        $ctx = stream_context_create(['http' => [
            'timeout' => 5,
            'ignore_errors' => true,
            'follow_location' => 0,
            'max_redirects' => 0,
            'header' => implode("\r\n", $headers),
        ]]);
        $body = @file_get_contents($harness->getBaseUrl() . $path, false, $ctx);
        $raw = $http_response_header ?? [];
        $code = 0;
        $flat = [];
        foreach ($raw as $h) {
            if (preg_match('#^HTTP/\d\.\d (\d+)#', $h, $m)) {
                $code = (int) $m[1];
            }
            if (strpos($h, ':') !== false) {
                [$k, $v] = explode(':', $h, 2);
                $flat[strtolower(trim($k))] = trim($v);
            }
        }
        return ['code' => $code, 'body' => (string) $body, 'headers' => $flat, 'raw' => $raw];
    };

    $clicksBefore = (int) $pdo->query("SELECT COUNT(*) FROM clicks")->fetchColumn();

    // ------------------------------------------------------------------
    // 2. Root "/" and secondary pages without /lander/<slug>/.
    // ------------------------------------------------------------------
    $home = $getNoFollow('/');
    assertTrue($home['code'] === 200, 'root "/" serves 200 (outranks index_campaign_id)');
    assertContains('Home Page', $home['body'], 'root "/" renders index.html');
    assertNotContains('<base href="/lander/', $home['body'], 'no /lander/<slug>/ <base> tag injected');
    assertContains('href="/css/style.css"', $home['body'], 'root-relative paths are preserved untouched');
    assertContains('/index.php?_lp=1', $home['body'], '{offer} macro resolved on root page');
    assertNotContains('{subid}', $home['body'], '{subid} macro stripped/resolved on root page');
    assertTrue(!isset($home['headers']['x-robots-tag']), 'is_noindex=0 does NOT force X-Robots-Tag: noindex');
    $rawHomeHeaders = implode("\n", $home['raw']);
    assertContains('orbitra_lp=' . $siteLandingId, $rawHomeHeaders, 'root response sets orbitra_lp cookie');

    $about = $getNoFollow('/about.html');
    assertTrue($about['code'] === 200, '/about.html serves 200 directly at domain root');
    assertContains('About Us', $about['body'], '/about.html renders secondary page');
    assertNotContains('{subid}', $about['body'], 'macros resolved on /about.html');

    $aboutClean = $getNoFollow('/about');
    assertTrue($aboutClean['code'] === 200, 'clean URL /about resolves about.html');
    assertContains('About Us', $aboutClean['body'], 'clean URL /about renders about.html body');

    // Macro resolution with existing click cookie.
    $aboutClick = $getNoFollow('/about.html', ['Cookie: orbitra_click=clk_site_123']);
    assertContains('sub=clk_site_123', $aboutClick['body'], '{subid} resolves from orbitra_click cookie on secondary page');

    // ------------------------------------------------------------------
    // 3. Subfolders and trailing-slash redirect.
    // ------------------------------------------------------------------
    $blogRedirect = $getNoFollow('/blog?utm_source=test');
    assertTrue($blogRedirect['code'] === 301 && ($blogRedirect['headers']['location'] ?? '') === '/blog/?utm_source=test',
        '/blog redirects 301 to /blog/ preserving query string');

    $blogIndex = $getNoFollow('/blog/');
    assertTrue($blogIndex['code'] === 200, '/blog/ serves blog/index.html');
    assertContains('Blog Index', $blogIndex['body'], '/blog/ renders subdirectory index');

    $blogPost = $getNoFollow('/blog/post-1.html');
    assertTrue($blogPost['code'] === 200 && strpos($blogPost['body'], 'First Post') !== false,
        '/blog/post-1.html serves nested page');

    // ------------------------------------------------------------------
    // 4. Assets served WITHOUT cookies or Referer (Incognito / bot safe).
    // ------------------------------------------------------------------
    $css = $getNoFollow('/css/style.css');
    assertTrue($css['code'] === 200 && strpos($css['body'], '#123456') !== false,
        '/css/style.css serves 200 with body without cookies or Referer');

    $subCss = $getNoFollow('/blog/sub.css');
    assertTrue($subCss['code'] === 200 && strpos($subCss['body'], 'margin: 12px') !== false,
        '/blog/sub.css serves nested CSS without cookies');

    $png = $getNoFollow('/img/logo.png');
    assertTrue($png['code'] === 200 && strpos($png['body'], 'FAKEPNG') !== false,
        '/img/logo.png serves image without cookies');

    $missingCss = $getNoFollow('/css/missing.css');
    assertTrue($missingCss['code'] === 404, 'missing static asset returns 404');

    // None of the static site views above should have logged a click.
    $clicksAfter = (int) $pdo->query("SELECT COUNT(*) FROM clicks")->fetchColumn();
    assertTrue($clicksAfter === $clicksBefore, 'static site page and asset views do NOT count as campaign clicks');

    // ------------------------------------------------------------------
    // 5. Missing pages: custom 404.html, default 404, and Catch 404.
    // ------------------------------------------------------------------
    $missCustom = $getNoFollow('/nonexistent-page');
    assertTrue($missCustom['code'] === 404 && strpos($missCustom['body'], 'Custom Missing Page') !== false,
        'missing page serves site 404.html with HTTP 404 when catch_404=0');

    unlink($siteDir . '/404.html');
    $missDefault = $getNoFollow('/a/b/nonexistent');
    assertTrue($missDefault['code'] === 404 && strpos($missDefault['body'], 'Campaign not specified') === false,
        'missing deep path without 404.html returns clean HTTP 404');

    // Enable catch_404=1 -> missing page falls through to index_campaign_id.
    $pdo->exec("UPDATE domains SET catch_404 = 1 WHERE name = '127.0.0.1'");
    $missCatch = $getNoFollow('/not-in-site');
    assertTrue($missCatch['code'] === 302 && strpos($missCatch['headers']['location'] ?? '', 'offers.example.com/root-campaign') !== false,
        'with catch_404=1, missing site path falls through to index_campaign_id');
    // Existing site page still wins over catch_404.
    $aboutStillWins = $getNoFollow('/about.html');
    assertTrue($aboutStillWins['code'] === 200 && strpos($aboutStillWins['body'], 'About Us') !== false,
        'with catch_404=1, existing site page /about.html still serves from root site');
    $pdo->exec("UPDATE domains SET catch_404 = 0 WHERE name = '127.0.0.1'");

    // ------------------------------------------------------------------
    // 6. Security: dotfiles, traversal, and arbitrary PHP files blocked.
    // ------------------------------------------------------------------
    $dotEnv = $getNoFollow('/.env');
    assertTrue($dotEnv['code'] === 404 && strpos($dotEnv['body'], 'never-expose') === false,
        '/.env inside landing bundle is blocked with 404');

    $traversal = $getNoFollow('/%2e%2e/config.php');
    assertTrue($traversal['code'] === 404 && strpos($traversal['body'], 'PDO') === false,
        'path traversal /%2e%2e/config.php is blocked with 404');

    $phpFile = $getNoFollow('/secret.php');
    assertTrue($phpFile['code'] === 404 && strpos($phpFile['body'], 'LEAKED_PHP') === false,
        'arbitrary .php file inside static site is not executed or leaked');

    // ------------------------------------------------------------------
    // 7. is_noindex=1 respected on root static site.
    // ------------------------------------------------------------------
    $pdo->exec("UPDATE domains SET is_noindex = 1 WHERE name = '127.0.0.1'");
    $noindexHome = $getNoFollow('/');
    assertTrue($noindexHome['code'] === 200 && strpos($noindexHome['headers']['x-robots-tag'] ?? '', 'noindex') !== false,
        'is_noindex=1 emits X-Robots-Tag: noindex on root static site');
    $robots = $getNoFollow('/robots.txt');
    assertTrue($robots['code'] === 200 && strpos($robots['body'], 'Disallow: /') !== false,
        'is_noindex=1 still intercepts /robots.txt');
    $pdo->exec("UPDATE domains SET is_noindex = 0 WHERE name = '127.0.0.1'");

    // ------------------------------------------------------------------
    // 7b. A PHP landing as the root site (issue #28 follow-up): index.php
    //     and name.php behind /name run, after any HTML of the same name,
    //     with $rawClick from the click cookie (empty without one).
    // ------------------------------------------------------------------
    $phpSlug = 'php-site-' . bin2hex(random_bytes(4));
    $pdo->prepare("INSERT INTO landings (name, url, type, state, slug, is_archived) VALUES (?, '', 'local', 'active', ?, 0)")
        ->execute(['PHP Root Site', $phpSlug]);
    $phpLandingId = (int) $pdo->lastInsertId();
    $phpDir = $harness->getWorkingDir() . '/landings/' . $phpSlug;
    @mkdir($phpDir . '/shop', 0775, true);
    $madeDirs[] = $phpDir;
    file_put_contents($phpDir . '/index.php', '<?php echo "<html><body>PHP_HOME click=" . var_export($rawClick->get("click_id"), true) . " lp=" . $rawClick->get("landing_id") . " pdo=" . ($pdo instanceof PDO ? 1 : 0) . " sub={subid}</body></html>";');
    file_put_contents($phpDir . '/form.php', '<?php echo "PHP_FORM_PAGE";');
    file_put_contents($phpDir . '/both.html', 'BOTH_HTML_WINS');
    file_put_contents($phpDir . '/both.php', '<?php echo "BOTH_PHP_RAN";');
    file_put_contents($phpDir . '/shop/index.php', '<?php echo "PHP_SHOP_INDEX";');
    file_put_contents($phpDir . '/go.php', '<?php header("Location: https://example.com/next"); echo "moving";');
    $pdo->prepare("UPDATE domains SET root_landing_id = ? WHERE name = '127.0.0.1'")->execute([$phpLandingId]);
    $pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('allow_php_landings', '1')")->execute();

    $phpHome = $getNoFollow('/');
    assertTrue($phpHome['code'] === 200, 'PHP root site: "/" answers 200 instead of 503');
    assertContains('PHP_HOME click=NULL lp=' . $phpLandingId . ' pdo=1', $phpHome['body'], 'PHP root site: index.php runs with an empty click context and $pdo');
    assertNotContains('{subid}', $phpHome['body'], 'PHP root site: macros resolve in PHP output');
    assertContains('orbitra_lp=' . $phpLandingId, implode("\n", $phpHome['raw']), 'PHP root site: orbitra_lp cookie set');
    $phpCookie = $getNoFollow('/', ['Cookie: orbitra_click=clk-root-1']);
    assertContains("PHP_HOME click='clk-root-1'", $phpCookie['body'], 'PHP root site: $rawClick carries the click cookie');
    assertContains('sub=clk-root-1', $phpCookie['body'], 'PHP root site: {subid} resolves from the click cookie');
    assertContains('PHP_FORM_PAGE', $getNoFollow('/form')['body'], 'PHP root site: clean URL /form runs form.php');
    assertContains('PHP_SHOP_INDEX', $getNoFollow('/shop/')['body'], 'PHP root site: shop/index.php is a directory index');
    assertTrue($getNoFollow('/shop')['code'] === 301, 'PHP root site: /shop redirects to /shop/ for a PHP index');
    $both = $getNoFollow('/both');
    assertTrue(strpos($both['body'], 'BOTH_HTML_WINS') !== false && strpos($both['body'], 'BOTH_PHP_RAN') === false, 'PHP root site: HTML wins over PHP of the same name');
    $go = $getNoFollow('/go');
    assertTrue($go['code'] === 302 && ($go['headers']['location'] ?? '') === 'https://example.com/next', 'PHP root site: a page redirect keeps its status and Location');
    $phpLiteral = $getNoFollow('/form.php');
    assertTrue(strpos($phpLiteral['body'], 'PHP_FORM_PAGE') === false, 'PHP root site: a literal /form.php URL is still not executed');
    $pdo->exec("UPDATE settings SET value = '0' WHERE key = 'allow_php_landings'");
    $phpOff = $getNoFollow('/');
    assertTrue($phpOff['code'] === 503 && strpos($phpOff['body'], 'Allow PHP landings') !== false
        && strpos($phpOff['body'], 'PHP_HOME') === false, 'PHP root site: switched off answers 503 and runs nothing');
    $pdo->exec("UPDATE settings SET value = '1' WHERE key = 'allow_php_landings'");
    $pdo->prepare("UPDATE domains SET root_landing_id = ? WHERE name = '127.0.0.1'")->execute([$siteLandingId]);

    // ------------------------------------------------------------------
    // 8. Tracker route precedence ALWAYS wins over root static site.
    // ------------------------------------------------------------------
    $aliasResp = $getNoFollow('/othercamp');
    assertTrue($aliasResp['code'] === 302 && strpos($aliasResp['headers']['location'] ?? '', 'offers.example.com/other-campaign') !== false,
        'live campaign alias /othercamp wins over root static site');

    $explicitCamp = $getNoFollow('/?campaign_id=9');
    assertTrue($explicitCamp['code'] === 302 && strpos($explicitCamp['headers']['location'] ?? '', 'offers.example.com/other-campaign') !== false,
        'explicit /?campaign_id=9 wins over root static site');

    $rPrefix = $getNoFollow('/r/othercamp');
    assertTrue($rPrefix['code'] === 302 && strpos($rPrefix['headers']['location'] ?? '', 'offers.example.com/other-campaign') !== false,
        '/r/othercamp wins over root static site');

    $lpResp = $getNoFollow('/?_lp=1');
    assertTrue($lpResp['code'] === 400 && strpos($lpResp['body'], 'Landing transition failed') !== false,
        '/?_lp=1 reaches landing transition handler (not swallowed by index.html)');

    $landerResp = $getNoFollow('/lander/' . $slug . '/about.html');
    assertTrue($landerResp['code'] === 200 && strpos($landerResp['body'], 'About Us') !== false,
        '/lander/<slug>/about.html continues working alongside root binding');

    // ------------------------------------------------------------------
    // 8b. Review fixes: archived aliases, a foreign cookie, NUL bytes, XML.
    // ------------------------------------------------------------------
    // An ARCHIVED campaign keeps its alias in the table but answers
    // "Campaign not found." on its own. It is not a live alias, so it must
    // neither take a site page down nor replace the site's own 404.
    $pdo->prepare("INSERT INTO campaigns (id, name, alias, token, state, is_archived) VALUES (61, 'Archived camp', 'contact', 'tok61', 'active', 1)")->execute();
    $pdo->prepare("INSERT INTO campaigns (id, name, alias, token, state, is_archived) VALUES (62, 'Archived camp 2', 'archived-only-page', 'tok62', 'active', 1)")->execute();
    file_put_contents($siteDir . '/contact.html', '<!doctype html><html><body><h1>Contact Page</h1></body></html>');
    $archivedAlias = $getNoFollow('/contact');
    assertTrue($archivedAlias['code'] === 200 && strpos($archivedAlias['body'], 'Contact Page') !== false,
        'clean URL named like an ARCHIVED campaign alias serves the site page');
    $archivedDead = $getNoFollow('/archived-only-page');
    assertTrue($archivedDead['code'] === 404,
        'an archived campaign alias with no site page answers 404');
    assertNotContains('Campaign not found', $archivedDead['body'],
        'an archived alias no longer leaks the tracker\'s "Campaign not found." on a site domain');
    unlink($siteDir . '/contact.html');

    // The site owns its host's root: an orbitra_lp cookie some other landing
    // left after an earlier campaign visit must not swap the site's own asset.
    $otherSlug = 'other-lp-' . bin2hex(random_bytes(4));
    $pdo->prepare("INSERT INTO landings (name, url, type, state, slug, is_archived) VALUES ('Other LP', '', 'local', 'active', ?, 0)")
        ->execute([$otherSlug]);
    $otherLandingId = (int) $pdo->lastInsertId();
    $otherDir = $harness->getWorkingDir() . '/landings/' . $otherSlug;
    @mkdir($otherDir . '/css', 0775, true);
    $madeDirs[] = $otherDir;
    file_put_contents($otherDir . '/index.html', '<html><body>OTHER</body></html>');
    file_put_contents($otherDir . '/css/style.css', 'body { color: OTHER-LANDING; }');
    $foreignCookie = $getNoFollow('/css/style.css', ['Cookie: orbitra_lp=' . $otherLandingId]);
    assertTrue($foreignCookie['code'] === 200 && strpos($foreignCookie['body'], '#123456') !== false,
        'with a foreign orbitra_lp cookie, /css/style.css still comes from the site');
    assertNotContains('OTHER-LANDING', $foreignCookie['body'],
        'a foreign landing\'s same-named asset is not served on the site domain');

    // "%00" in an asset path: 404, never a 500 out of realpath().
    $nulByte = $getNoFollow('/about.html%00.css');
    assertTrue($nulByte['code'] === 404 && stripos($nulByte['body'], 'Fatal error') === false,
        'NUL byte in an asset path answers 404, not a fatal error');

    // A sitemap is part of what a static site ships.
    file_put_contents($siteDir . '/sitemap.xml', '<?xml version="1.0"?><urlset><url><loc>https://site.example/</loc></url></urlset>');
    $sitemap = $getNoFollow('/sitemap.xml');
    assertTrue($sitemap['code'] === 200 && strpos($sitemap['body'], '<urlset>') !== false,
        'sitemap.xml from the site archive is served');

    // The site's own favicon.ico wins over the tracker's brand icon on this
    // host; with none in the archive the brand icon stays the answer.
    $brandIcon = (string) file_get_contents(dirname(__DIR__) . '/core/branding/favicon.png');
    $favNoFile = $getNoFollow('/favicon.ico');
    assertTrue($favNoFile['code'] === 200 && $favNoFile['body'] === $brandIcon,
        '/favicon.ico of a site domain without a favicon in the archive answers the brand icon');
    file_put_contents($siteDir . '/favicon.ico', 'SITE-FAVICON-' . $slug);
    $favSite = $getNoFollow('/favicon.ico');
    assertTrue($favSite['code'] === 200 && strpos($favSite['body'], 'SITE-FAVICON-') !== false,
        '/favicon.ico of a site domain answers the site\'s own favicon.ico');
    unlink($siteDir . '/favicon.ico');

    // ------------------------------------------------------------------
    // 9. Stale binding (archived landing) falls through cleanly.
    // ------------------------------------------------------------------
    $pdo->prepare("UPDATE landings SET is_archived = 1 WHERE id = ?")->execute([$siteLandingId]);
    $staleRoot = $getNoFollow('/');
    assertTrue($staleRoot['code'] === 302 && strpos($staleRoot['headers']['location'] ?? '', 'offers.example.com/root-campaign') !== false,
        'archived root_landing_id falls through to index_campaign_id');
    $staleAsset = $getNoFollow('/css/style.css');
    assertTrue($staleAsset['code'] === 404, 'archived root_landing_id stops serving assets');
    $pdo->prepare("UPDATE landings SET is_archived = 0 WHERE id = ?")->execute([$siteLandingId]);

    // ------------------------------------------------------------------
    // 10. API validation and absent=keep contract via api.php (with a
    //     production-router harness where /api.php is served directly).
    // ------------------------------------------------------------------
    $harness->stop();
    $apiHarness = new OrbitraTestHarness($repoRoot);
    $apiHarness->useProductionRouter();
    $apiHarness->start();
    try {
        $apdo = $apiHarness->getPdo();
        $apdo->prepare("INSERT INTO users (username, password, role, is_active, permissions_json) VALUES (?, ?, 'admin', 1, '{}')")
            ->execute(['root_site_admin', password_hash('pass123', PASSWORD_DEFAULT)]);
        try { $apdo->exec('DELETE FROM rate_limits'); } catch (\Throwable $e) {}
        $loginResp = $apiHarness->postWithHeaders('/api.php?action=login', json_encode(['username' => 'root_site_admin', 'password' => 'pass123']), ['Content-Type: application/json']);
        $loginJson = json_decode($loginResp['body'], true) ?: [];
        assertTrue(($loginJson['status'] ?? '') === 'success', 'admin login succeeded for API checks');
        preg_match('/ORBITRASESSID=([^;]+)/', $loginResp['headers']['Set-Cookie'] ?? '', $sm);
        $sessCookie = 'ORBITRASESSID=' . ($sm[1] ?? '');
        $csrfToken = (string) ($loginJson['data']['csrf_token'] ?? '');

        $apiPost = static function (string $action, array $payload) use ($apiHarness, $sessCookie, $csrfToken): array {
            $resp = $apiHarness->postWithHeaders('/api.php?action=' . urlencode($action), json_encode($payload), [
                'Content-Type: application/json',
                'Cookie: ' . $sessCookie,
                'X-CSRF-Token: ' . $csrfToken,
            ]);
            return json_decode($resp['body'], true) ?: ['raw' => $resp['body']];
        };
        $apiGet = static function (string $action) use ($apiHarness, $sessCookie): array {
            $resp = $apiHarness->getWithHeaders('/api.php?action=' . urlencode($action), [
                'Cookie: ' . $sessCookie,
            ]);
            return json_decode($resp['body'], true) ?: ['raw' => $resp['body']];
        };

        // Seed valid & invalid landing types in the API harness DB.
        $apdo->exec("INSERT INTO landings (name, url, type, state, slug, is_archived) VALUES ('Corp Static Site', '', 'local', 'active', 'corp-site', 0)");
        $validLpId = (int) $apdo->lastInsertId();
        $apdo->exec("INSERT INTO landings (name, url, type, state, is_archived) VALUES ('Ext LP', 'https://ext.example', 'redirect', 'active', 0)");
        $redirectLpId = (int) $apdo->lastInsertId();
        $apdo->exec("INSERT INTO landings (name, url, type, state, is_archived) VALUES ('Arch LP', '', 'local', 'active', 1)");
        $archivedLpId = (int) $apdo->lastInsertId();
        $apdo->prepare("INSERT INTO landings (name, url, type, state, slug, config_json, is_archived) VALUES ('PWA LP', '', 'local', 'active', 'pwa-test-90', ?, 0)")
            ->execute([json_encode(['pwa' => true])]);
        $pwaLpId = (int) $apdo->lastInsertId();

        $r1 = $apiPost('save_domain', ['name' => 'bad1.example.test', 'root_landing_id' => $redirectLpId]);
        assertTrue(($r1['status'] ?? '') === 'error' && ($r1['code'] ?? '') === 'landing_not_local',
            'save_domain rejects redirect landing for root_landing_id');

        $r2 = $apiPost('save_domain', ['name' => 'bad2.example.test', 'root_landing_id' => $archivedLpId]);
        assertTrue(($r2['status'] ?? '') === 'error' && ($r2['code'] ?? '') === 'landing_archived',
            'save_domain rejects archived landing for root_landing_id');

        $r3 = $apiPost('save_domain', ['name' => 'bad3.example.test', 'root_landing_id' => $pwaLpId]);
        assertTrue(($r3['status'] ?? '') === 'error' && ($r3['code'] ?? '') === 'landing_is_pwa',
            'save_domain rejects PWA landing for root_landing_id');

        $r4 = $apiPost('save_domain', ['name' => 'bad4.example.test', 'root_landing_id' => 999999]);
        assertTrue(($r4['status'] ?? '') === 'error' && ($r4['code'] ?? '') === 'landing_not_found',
            'save_domain rejects nonexistent landing for root_landing_id');

        // Create a domain with root_landing_id directly via save_domain.
        $rCreate = $apiPost('save_domain', ['name' => 'site.example.test', 'root_landing_id' => $validLpId]);
        assertTrue(($rCreate['status'] ?? '') === 'success', 'save_domain creates domain with valid root_landing_id');
        $domId = (int) $apdo->query("SELECT id FROM domains WHERE name = 'site.example.test' LIMIT 1")->fetchColumn();
        assertTrue((int) $apdo->query("SELECT root_landing_id FROM domains WHERE id = $domId")->fetchColumn() === $validLpId,
            'created domain persisted root_landing_id');

        // Edit existing domain: absent root_landing_id keeps binding.
        $apiPost('save_domain', ['id' => $domId, 'name' => 'site.example.test']);
        $kept = (int) $apdo->query("SELECT root_landing_id FROM domains WHERE id = $domId")->fetchColumn();
        assertTrue($kept === $validLpId, 'save_domain omits root_landing_id -> keeps existing binding');

        // GET domains returns root_landing_name and root_landing_slug.
        $domList = $apiGet('domains');
        $foundRow = null;
        foreach (($domList['data'] ?? []) as $dRow) {
            if ((int) ($dRow['id'] ?? 0) === $domId) {
                $foundRow = $dRow;
                break;
            }
        }
        assertTrue(is_array($foundRow) && ($foundRow['root_landing_name'] ?? '') === 'Corp Static Site' && ($foundRow['root_landing_slug'] ?? '') === 'corp-site',
            'GET domains includes root_landing_name and root_landing_slug');

        // GET landings_simple includes slug for the domain picker.
        $lpList = $apiGet('landings_simple');
        $foundLp = null;
        foreach (($lpList['data'] ?? []) as $lRow) {
            if ((int) ($lRow['id'] ?? 0) === $validLpId) {
                $foundLp = $lRow;
                break;
            }
        }
        assertTrue(is_array($foundLp) && ($foundLp['slug'] ?? '') === 'corp-site' && (int) ($foundLp['is_pwa'] ?? 1) === 0,
            'GET landings_simple includes slug and is_pwa=0 for local landing');

        // Detach binding by passing empty string.
        $apiPost('save_domain', ['id' => $domId, 'name' => 'site.example.test', 'root_landing_id' => '']);
        $detached = $apdo->query("SELECT root_landing_id FROM domains WHERE id = $domId")->fetchColumn();
        assertTrue($detached === null || $detached === '' || $detached === false,
            'save_domain with empty root_landing_id detaches binding');

        // ------------------------------------------------------------------
        // One owner per domain root. The root — what a visit to "/" opens —
        // is held by at most one of: a PWA, a site, the Index page campaign.
        // A new owner is refused with code domain_root_taken and the holder
        // in the way; the holder that is already there re-saves as before.
        // ------------------------------------------------------------------
        $holderOf = static function (array $r) use (&$testPassed): string {
            return (($r['status'] ?? '') === 'error' && ($r['code'] ?? '') === 'domain_root_taken') ? (string) ($r['holder'] ?? '') : '';
        };
        $apdo->prepare("INSERT INTO campaigns (id, name, alias, token, state, is_archived) VALUES (77, 'Root camp 77', 'rootcamp77', 'tok77', 'active', 0)")->execute();

        // A site holds the root: a PWA and a campaign are both refused.
        $apdo->prepare("UPDATE domains SET root_landing_id = ?, index_campaign_id = NULL, pwa_landing_id = NULL WHERE id = ?")->execute([$validLpId, $domId]);
        assertTrue($holderOf($apiPost('save_pwa_domain_binding', ['domain_id' => $domId, 'landing_id' => $pwaLpId])) === 'site',
            'a PWA cannot take the root of a domain that already serves a site');
        assertTrue((int) $apdo->query("SELECT pwa_landing_id FROM domains WHERE id = $domId")->fetchColumn() === 0,
            'the refused PWA binding wrote nothing');
        assertTrue($holderOf($apiPost('save_domain', ['id' => $domId, 'name' => 'site.example.test', 'index_campaign_id' => 77])) === 'site',
            'an Index page campaign cannot take the root of a domain that already serves a site');

        // A campaign holds the root: a site and a PWA are refused, and the
        // campaign itself still saves.
        $apdo->prepare("UPDATE domains SET root_landing_id = NULL, index_campaign_id = 77 WHERE id = ?")->execute([$domId]);
        assertTrue($holderOf($apiPost('save_domain', ['id' => $domId, 'name' => 'site.example.test', 'root_landing_id' => $validLpId, 'index_campaign_id' => 77])) === 'campaign',
            'a site cannot take the root of a domain whose root is an Index page campaign');
        assertTrue($holderOf($apiPost('save_pwa_domain_binding', ['domain_id' => $domId, 'landing_id' => $pwaLpId])) === 'campaign',
            'a PWA cannot take the root of a domain whose root is an Index page campaign');
        assertTrue(($apiPost('save_domain', ['id' => $domId, 'name' => 'site.example.test', 'index_campaign_id' => 77])['status'] ?? '') === 'success',
            're-saving the campaign that already holds the root is not a conflict');

        // A free root: the PWA binds, re-binding the same PWA is fine, and
        // another PWA is refused — it used to overwrite the first one silently.
        $apdo->prepare("UPDATE domains SET index_campaign_id = NULL WHERE id = ?")->execute([$domId]);
        assertTrue(($apiPost('save_pwa_domain_binding', ['domain_id' => $domId, 'landing_id' => $pwaLpId])['status'] ?? '') === 'success',
            'a PWA binds to a domain with a free root');
        assertTrue(($apiPost('save_pwa_domain_binding', ['domain_id' => $domId, 'landing_id' => $pwaLpId, 'offer_id' => null])['status'] ?? '') === 'success',
            're-binding the PWA that already holds the root is not a conflict');
        $apdo->prepare("INSERT INTO landings (name, url, type, state, slug, config_json, is_archived) VALUES ('PWA LP 2', '', 'local', 'active', 'pwa-test-90b', ?, 0)")
            ->execute([json_encode(['pwa' => true])]);
        $otherPwaId = (int) $apdo->lastInsertId();
        assertTrue($holderOf($apiPost('save_pwa_domain_binding', ['domain_id' => $domId, 'landing_id' => $otherPwaId])) === 'pwa',
            'another PWA cannot take the root held by a PWA');
        assertTrue((int) $apdo->query("SELECT pwa_landing_id FROM domains WHERE id = $domId")->fetchColumn() === $pwaLpId,
            'the first PWA keeps its domain');
        assertTrue($holderOf($apiPost('save_domain', ['id' => $domId, 'name' => 'site.example.test', 'index_campaign_id' => 77])) === 'pwa',
            'an Index page campaign cannot take the root held by a PWA');
        assertTrue($holderOf($apiPost('save_domain', ['id' => $domId, 'name' => 'site.example.test', 'root_landing_id' => $validLpId, 'index_campaign_id' => ''])) === 'pwa',
            'a site cannot take the root held by a PWA');

        // A brand-new domain cannot get a site and a campaign on its root at once.
        $apdo->prepare("UPDATE domains SET pwa_landing_id = NULL WHERE id = ?")->execute([$domId]);
        $both = $apiPost('save_domain', ['name' => 'both.example.test', 'root_landing_id' => $validLpId, 'index_campaign_id' => 77]);
        assertTrue($holderOf($both) === 'campaign' && (int) $apdo->query("SELECT COUNT(*) FROM domains WHERE name = 'both.example.test'")->fetchColumn() === 0,
            'a new domain cannot get a site and an Index page campaign on its root at once');

        // ------------------------------------------------------------------
        // A PWA may live by its own /lander/<slug>/ path on a domain instead of
        // taking its root (domains.pwa_root = 0, migration 91). Such a PWA is
        // no owner of the root — a site or a campaign may hold it — and only
        // the domain's one PWA slot is taken.
        // ------------------------------------------------------------------
        $dcols91 = $apdo->query('PRAGMA table_info(domains)')->fetchAll(PDO::FETCH_COLUMN, 1);
        assertTrue(in_array('pwa_root', $dcols91, true), 'migration 91 added domains.pwa_root');
        $bindingState = static function () use ($apdo, $domId): array {
            return $apdo->query("SELECT pwa_landing_id, pwa_root, root_landing_id, index_campaign_id FROM domains WHERE id = $domId")->fetch(PDO::FETCH_ASSOC);
        };
        // pwa_config_get takes the landing in the query string, next to the
        // action: the shared $apiGet helper percent-encodes the whole argument,
        // so the request is made directly here.
        $publicLink = static function (int $landingId) use ($apiHarness, $sessCookie): string {
            $resp = $apiHarness->getWithHeaders('/api.php?action=pwa_config_get&id=' . $landingId, ['Cookie: ' . $sessCookie]);
            $body = json_decode($resp['body'], true);
            return (string) ($body['data']['public_url'] ?? ('?' . ($body['message'] ?? 'no answer')));
        };

        $apdo->prepare("UPDATE domains SET root_landing_id = ?, pwa_landing_id = NULL, index_campaign_id = NULL WHERE id = ?")->execute([$validLpId, $domId]);
        assertTrue($holderOf($apiPost('save_pwa_domain_binding', ['domain_id' => $domId, 'landing_id' => $pwaLpId, 'root' => false])) === '',
            'a PWA shown by its own path binds to a domain whose root is a site');
        $state = $bindingState();
        assertTrue((int) $state['pwa_landing_id'] === $pwaLpId && (int) $state['pwa_root'] === 0 && (int) $state['root_landing_id'] === $validLpId,
            'the binding is stored with pwa_root = 0 and the site is left untouched');
        assertTrue($publicLink($pwaLpId) === 'https://site.example.test/lander/pwa-test-90/',
            'the link of a PWA in its own path is the domain plus /lander/<slug>/');
        assertTrue($holderOf($apiPost('save_pwa_domain_binding', ['domain_id' => $domId, 'landing_id' => $pwaLpId, 'root' => true])) === 'site',
            'moving that PWA to the root is refused while the site holds it');
        assertTrue($holderOf($apiPost('save_pwa_domain_binding', ['domain_id' => $domId, 'landing_id' => $otherPwaId, 'root' => false])) === 'pwa',
            'another PWA cannot take the domain, not even by its own path: a domain holds one PWA');

        // A campaign on the root above a PWA shown by its own path: allowed.
        assertTrue(($apiPost('save_domain', ['id' => $domId, 'name' => 'site.example.test', 'root_landing_id' => '', 'index_campaign_id' => 77])['status'] ?? '') === 'success',
            'an Index page campaign may take the root above a PWA shown by its own path');
        assertTrue($holderOf($apiPost('save_pwa_domain_binding', ['domain_id' => $domId, 'landing_id' => $pwaLpId, 'root' => true])) === 'campaign',
            'moving the PWA to the root is refused while a campaign holds it');
        // The root freed, the PWA moves to it, and the link follows.
        assertTrue(($apiPost('save_domain', ['id' => $domId, 'name' => 'site.example.test', 'index_campaign_id' => '', 'root_landing_id' => ''])['status'] ?? '') === 'success',
            'the root is freed again');
        assertTrue(($apiPost('save_pwa_domain_binding', ['domain_id' => $domId, 'landing_id' => $pwaLpId, 'root' => true])['status'] ?? '') === 'success',
            'with the root free the PWA moves to it');
        assertTrue((int) $bindingState()['pwa_root'] === 1 && $publicLink($pwaLpId) === 'https://site.example.test/',
            'a PWA on the root is stored with pwa_root = 1 and its link is the domain root');
        // A request without "root" keeps the old meaning: the PWA takes the root.
        $apdo->prepare("UPDATE domains SET pwa_landing_id = NULL, pwa_root = 1 WHERE id = ?")->execute([$domId]);
        $apiPost('save_pwa_domain_binding', ['domain_id' => $domId, 'landing_id' => $pwaLpId]);
        assertTrue((int) $bindingState()['pwa_root'] === 1, 'a binding request without "root" takes the root, as it always did');

        // ------------------------------------------------------------------
        // The landing editor's own binding: landing_domain_options to list the
        // domains, save_landing_domain_binding to bind the site to a root or
        // to unbind it.
        // ------------------------------------------------------------------
        $apdo->prepare("UPDATE domains SET root_landing_id = NULL, pwa_landing_id = NULL, index_campaign_id = NULL, pwa_root = 1 WHERE id = ?")->execute([$domId]);
        $siteOpt = null;
        foreach (($apiGet('landing_domain_options')['data']['domains'] ?? []) as $o) {
            if ((int) $o['id'] === $domId) {
                $siteOpt = $o;
            }
        }
        assertTrue(is_array($siteOpt) && array_key_exists('root_landing_id', $siteOpt) && array_key_exists('pwa_landing_id', $siteOpt)
            && array_key_exists('pwa_root', $siteOpt) && array_key_exists('index_campaign_id', $siteOpt),
            'landing_domain_options carries what holds each root and the PWA binding');
        assertTrue(($apiPost('save_landing_domain_binding', ['domain_id' => $domId, 'landing_id' => $validLpId])['status'] ?? '') === 'success'
            && (int) $bindingState()['root_landing_id'] === $validLpId,
            'a site binds to a domain root from the landing editor');
        $apiPost('save_landing_domain_binding', ['domain_id' => $domId, 'landing_id' => null, 'current_landing_id' => 99999]);
        assertTrue((int) $bindingState()['root_landing_id'] === $validLpId,
            'an unbind that names another landing leaves the site where it is');
        assertTrue(($apiPost('save_landing_domain_binding', ['domain_id' => $domId, 'landing_id' => null, 'current_landing_id' => $validLpId])['status'] ?? '') === 'success'
            && $bindingState()['root_landing_id'] === null,
            'the site unbinds from the landing editor');
        assertTrue($holderOf($apiPost('save_landing_domain_binding', ['domain_id' => $domId, 'landing_id' => 999999])) === ''
            && ($apiPost('save_landing_domain_binding', ['domain_id' => $domId, 'landing_id' => 999999])['status'] ?? '') === 'error',
            'a landing that does not exist is refused by the landing editor binding');
        $apiPost('save_pwa_domain_binding', ['domain_id' => $domId, 'landing_id' => $pwaLpId, 'root' => true]);
        assertTrue($holderOf($apiPost('save_landing_domain_binding', ['domain_id' => $domId, 'landing_id' => $validLpId])) === 'pwa',
            'a site cannot take the root held by a PWA opening from it');
        $apiPost('save_pwa_domain_binding', ['domain_id' => $domId, 'landing_id' => $pwaLpId, 'root' => false]);
        assertTrue(($apiPost('save_landing_domain_binding', ['domain_id' => $domId, 'landing_id' => $validLpId])['status'] ?? '') === 'success'
            && (int) $bindingState()['root_landing_id'] === $validLpId && (int) $bindingState()['pwa_landing_id'] === $pwaLpId,
            'a site takes the root above a PWA shown by its own path');
        $apdo->prepare("UPDATE domains SET root_landing_id = NULL, pwa_landing_id = NULL, index_campaign_id = NULL, pwa_root = 1 WHERE id = ?")->execute([$domId]);

        // The picker and the list say who holds what, so the panel can switch
        // taken domains off and show the counts.
        $apdo->prepare("UPDATE domains SET root_landing_id = ?, pwa_landing_id = ? WHERE id = ?")->execute([$validLpId, $pwaLpId, $domId]);
        $optRow = null;
        foreach (($apiGet('pwa_domain_options')['data']['domains'] ?? []) as $opt) {
            if ((int) $opt['id'] === $domId) {
                $optRow = $opt;
            }
        }
        assertTrue(is_array($optRow) && array_key_exists('index_campaign_id', $optRow) && array_key_exists('root_landing_id', $optRow)
            && (int) $optRow['root_landing_id'] === $validLpId && (int) $optRow['pwa_landing_id'] === $pwaLpId,
            'pwa_domain_options rows carry index_campaign_id and root_landing_id next to the PWA binding');
        $listRow = null;
        foreach (($apiGet('domains')['data'] ?? []) as $lr) {
            if ((int) $lr['id'] === $domId) {
                $listRow = $lr;
            }
        }
        assertTrue(is_array($listRow) && array_key_exists('campaigns', $listRow) && (int) $listRow['campaigns'] === 0,
            'the domains list carries the number of campaigns riding each domain');

        // ------------------------------------------------------------------
        // Deleting a landing frees the root it held. A "delete" is an archive,
        // and it used to leave the binding on the domain: the root stopped
        // opening the landing, yet the domain went on counting as taken.
        // ------------------------------------------------------------------
        $apdo->prepare("INSERT INTO landings (name, url, type, state, slug, is_archived) VALUES ('Site Two', '', 'local', 'active', 'site-two', 0)")->execute();
        $siteTwoId = (int) $apdo->lastInsertId();
        $apdo->prepare("INSERT INTO domains (name, status, root_landing_id) VALUES ('rel-site.example.test', 'OK', ?)")->execute([$validLpId]);
        $relSite = (int) $apdo->lastInsertId();
        $apdo->prepare("INSERT INTO domains (name, status, pwa_landing_id) VALUES ('rel-pwa.example.test', 'OK', ?)")->execute([$pwaLpId]);
        $relPwa = (int) $apdo->lastInsertId();

        $del = $apiPost('delete_landing', ['id' => $validLpId]);
        assertTrue(($del['status'] ?? '') === 'success' && (int) ($del['data']['roots_released'] ?? 0) >= 1,
            'deleting a site landing reports the domain roots it released');
        assertTrue($apdo->query("SELECT root_landing_id FROM domains WHERE id = $relSite")->fetchColumn() === null,
            'deleting a site landing takes it off every domain root');
        $del = $apiPost('delete_landing', ['id' => $pwaLpId]);
        assertTrue(($del['status'] ?? '') === 'success',
            'deleting a PWA landing succeeds');
        assertTrue($apdo->query("SELECT pwa_landing_id FROM domains WHERE id = $relPwa")->fetchColumn() === null,
            'deleting a PWA landing unbinds it from every domain');

        // The freed root takes a new landing right away.
        $r = $apiPost('save_domain', ['id' => $relSite, 'name' => 'rel-site.example.test', 'root_landing_id' => $siteTwoId]);
        assertTrue(($r['status'] ?? '') === 'success',
            'a domain whose site was deleted takes a new landing on its root');
        // The picker does not switch a domain off for an archived holder either.
        $optFree = null;
        foreach (($apiGet('pwa_domain_options')['data']['domains'] ?? []) as $opt) {
            if ((int) $opt['id'] === $relPwa) {
                $optFree = $opt;
            }
        }
        assertTrue(is_array($optFree) && empty($optFree['pwa_landing_id']) && empty($optFree['root_landing_id']),
            'pwa_domain_options reports the domain of a deleted PWA as free');

        // A bulk delete frees roots the same way.
        $apdo->prepare("INSERT INTO domains (name, status, root_landing_id) VALUES ('rel-bulk1.example.test', 'OK', ?)")->execute([$siteTwoId]);
        $apdo->prepare("INSERT INTO landings (name, url, type, state, slug, is_archived) VALUES ('Site Three', '', 'local', 'active', 'site-three', 0)")->execute();
        $siteThreeId = (int) $apdo->lastInsertId();
        $apdo->prepare("INSERT INTO domains (name, status, root_landing_id) VALUES ('rel-bulk2.example.test', 'OK', ?)")->execute([$siteThreeId]);
        $bulk = $apiPost('bulk_delete_landings', ['ids' => [$siteTwoId, $siteThreeId]]);
        assertTrue(($bulk['status'] ?? '') === 'success' && (int) ($bulk['data']['roots_released'] ?? 0) >= 2,
            'a bulk delete releases every root the landings held');
        assertTrue((int) $apdo->query("SELECT COUNT(*) FROM domains WHERE root_landing_id IN ($siteTwoId, $siteThreeId)")->fetchColumn() === 0,
            'no domain keeps a binding to a landing deleted in bulk');

        // A binding left dangling by an older version (the landing was archived
        // before deletes freed roots) is not an owner any more.
        $apdo->prepare("INSERT INTO domains (name, status, root_landing_id) VALUES ('legacy.example.test', 'OK', ?)")->execute([$validLpId]);
        $legacy = (int) $apdo->lastInsertId();
        $apdo->prepare("INSERT INTO landings (name, url, type, state, slug, config_json, is_archived) VALUES ('PWA LP 3', '', 'local', 'active', 'pwa-test-90c', ?, 0)")
            ->execute([json_encode(['pwa' => true])]);
        $thirdPwaId = (int) $apdo->lastInsertId();
        assertTrue(($apiPost('save_pwa_domain_binding', ['domain_id' => $legacy, 'landing_id' => $thirdPwaId])['status'] ?? '') === 'success',
            'an archived landing left on a domain does not block a new owner');
    } finally {
        $apiHarness->stop();
    }

} finally {
    $harness->stop();
    foreach ($madeDirs as $d) {
        cleanupDir($d);
    }
}

if (!$testPassed) {
    exit(1);
}
echo "\nAll domain_root_site_test assertions passed.\n";
