<?php
/**
 * External security report against v2.6.5 — one check per finding:
 *
 *  C1  PHP reaches a landing or an offer only from an admin (editor and ZIP);
 *  H1  an uploaded page opened by a signed-in operator is sandboxed once the
 *      install has a non-admin account; visitors get no such header;
 *  H2  a landing gets a host-wide service worker only where it owns the root;
 *  M1  a user can be deactivated, which ends sessions and API keys at once;
 *  M2  command-line scripts answer nothing over the web;
 *  M3  state-changing GETs need the CSRF token;
 *  M4  extension statistics respect the campaign scope;
 *  M5  admin_api.php update_costs respects the campaign scope;
 *  L2  the dev router does not hand out the database;
 *  I1  the session id changes on login.
 *
 * Usage: php tests/security_report_265_test.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/lib/http.php';
date_default_timezone_set('UTC');

$failures = 0;
function check($condition, string $label): void
{
    global $failures;
    echo ($condition ? 'PASS: ' : 'FAIL: ') . $label . "\n";
    if (!$condition) {
        $failures++;
    }
}

/** A server over the same sandbox with another entry point ('' = plain files, like nginx's PHP handler). */
function startSide(string $dir, string $router): array
{
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $addr = stream_socket_get_name($s, false);
    fclose($s);
    $cmd = [PHP_BINARY, '-S', $addr, '-t', $dir];
    if ($router !== '') {
        $cmd[] = $dir . '/' . $router;
    }
    $p = proc_open($cmd, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $dir,
        array_merge(array_filter(getenv(), 'is_string'), ['ORBITRA_CRON_SELF_HEAL' => '0']));
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', (int) substr(strrchr($addr, ':'), 1)); $i++) {
        usleep(100000);
    }
    return [$p, 'http://' . $addr];
}

$harness = new OrbitraTestHarness(dirname(__DIR__));
$harness->useProductionRouter();
$harness->start();
$jars = [];
$side = [];
$tmpZip = tempnam(sys_get_temp_dir(), 'seczip');
try {
    $pdo = $harness->getPdo();
    $base = $harness->getBaseUrl();
    $dir = $harness->getWorkingDir();
    // The sandbox holds the web entry points only: add what this test asks for.
    foreach (array_merge(glob(dirname(__DIR__) . '/*_cron.php'), [dirname(__DIR__) . '/migrate_archive.php', dirname(__DIR__) . '/check_google_ads_oauth.php', dirname(__DIR__) . '/mcp.php']) as $f) {
        copy($f, $dir . '/' . basename($f));
    }
    [$side[], $front] = startSide($dir, 'index.php');
    [$side[], $plain] = startSide($dir, '');

    $mk = static function (string $name, string $role, array $perms) use ($pdo): int {
        $pdo->prepare("INSERT INTO users (username, password, role, is_active, permissions_json, timezone) VALUES (?, ?, ?, 1, ?, 'UTC')")
            ->execute([$name, password_hash('Passw0rd!!', PASSWORD_DEFAULT), $role, json_encode($perms)]);
        return (int) $pdo->lastInsertId();
    };
    $request = static function (string $url, $body = null, array $headers = [], ?string $jar = null): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($jar !== null) {
            curl_setopt($ch, CURLOPT_COOKIEJAR, $jar);
            curl_setopt($ch, CURLOPT_COOKIEFILE, $jar);
        }
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = (string) curl_exec($ch);
        $size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        return ['code' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'head' => substr($raw, 0, $size), 'body' => substr($raw, $size)];
    };
    $token = [];
    $call = static function (string $who, string $action, $body = null, bool $csrf = true, array $extra = []) use (&$jars, &$token, $base, $request): array {
        $jars[$who] = $jars[$who] ?? tempnam(sys_get_temp_dir(), 'secjar');
        $headers = $extra;
        if ($csrf && !empty($token[$who])) {
            $headers[] = 'X-CSRF-Token: ' . $token[$who];
        }
        if (is_array($body) && !array_filter($body, static fn($v) => $v instanceof CURLFile)) {
            $headers[] = 'Content-Type: application/json';
            $body = json_encode($body);
        }
        $r = $request($base . '/api.php?action=' . $action, $body, $headers, $jars[$who]);
        $r['json'] = json_decode($r['body'], true) ?: [];
        if ($action === 'login') {
            $token[$who] = $r['json']['data']['csrf_token'] ?? null;
        }
        return $r;
    };
    $ok = static fn(array $r): bool => ($r['json']['status'] ?? '') === 'success';

    $adminId = $mk('r_admin', 'admin', []);

    // --- H1, single-user install: nothing changes -----------------------------
    $call('admin', 'login', ['username' => 'r_admin', 'password' => 'Passw0rd!!']);
    $r = $call('admin', 'local_landing_create', ['name' => 'Report', 'slug' => 'report-land', 'html' => '<h1>x</h1>']);
    check($ok($r), 'admin creates a landing');
    $landingId = (int) ($r['json']['data']['id'] ?? 0);
    $r = $request($front . '/lander/report-land/', null, ['Cookie: ORBITRASESSID=abc']);
    check($r['code'] === 200 && stripos($r['head'], 'Content-Security-Policy') === false, 'H1: only admins on the install — the page is not sandboxed');

    $editorId = $mk('r_editor', 'user', ['landings' => 'full', 'offers' => 'full', 'campaigns' => ['access' => 'none']]);
    $scopedId = $mk('r_scoped', 'user', ['campaigns' => ['access' => 'selected', 'items' => [5556]]]);

    // --- I1 -------------------------------------------------------------------
    $call('editor', 'check_setup');
    $call('editor', 'landings'); // 401, but the session cookie is issued
    $before = @file_get_contents($jars['editor']);
    $r = $call('editor', 'login', ['username' => 'r_editor', 'password' => 'Passw0rd!!']);
    check($ok($r), 'editor logs in');
    preg_match('/ORBITRASESSID\s+(\S+)/', (string) $before, $m1);
    preg_match('/ORBITRASESSID=([^;\s]+)/', $r['head'], $m2);
    check(!empty($m2[1]) && ($m1[1] ?? '') !== $m2[1], 'I1: login issues a new session id');

    // --- C1 -------------------------------------------------------------------
    $php = '<?php echo 7*7;';
    $op = ['id' => $landingId, 'landing_id' => $landingId, 'op' => 'create', 'path' => 'x.php', 'content' => $php];
    check(!$ok($call('editor', 'landing_file_op', $op)), 'C1: a non-admin cannot create a PHP file in a landing');
    check($ok($call('editor', 'landing_file_op', ['path' => 'note.txt'] + $op)), 'C1: a non-admin still creates other files');
    $r = $call('editor', 'landing_file_op', ['id' => $landingId, 'landing_id' => $landingId, 'op' => 'rename', 'from' => 'note.txt', 'path' => 'note.txt', 'to' => 'y.php', 'new_path' => 'y.php']);
    check(!$ok($r) && !is_file($dir . '/landings/report-land/y.php'), 'C1: nor rename a file to .php');
    $r = $call('editor', 'local_offer_create', ['name' => 'Report offer', 'html' => '<h1>x</h1>']);
    $offerId = (int) ($r['json']['data']['id'] ?? 0);
    check($offerId > 0 && !$ok($call('editor', 'offer_file_op', ['id' => $offerId, 'offer_id' => $offerId] + $op)), 'C1: nor create one in an offer');
    foreach (['x.php', 'x.phtml', '.htaccess'] as $entry) {
        @unlink($tmpZip);
        $zip = new ZipArchive();
        $zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('index.html', '<h1>zip</h1>');
        $zip->addFromString($entry, $entry === '.htaccess' ? 'Options -Indexes' : $php);
        $zip->close();
        foreach (['upload_landing' => $landingId, 'upload_offer' => $offerId] as $act => $id) {
            $fields = ['id' => (string) $id, 'landing_id' => (string) $id, 'offer_id' => (string) $id];
            foreach (['file', 'zip', 'archive'] as $f) {
                $fields[$f] = new CURLFile($tmpZip, 'application/zip', 'a.zip');
            }
            $r = $call('editor', $act . '&id=' . $id, $fields);
            check(!$ok($r) && strpos($r['json']['message'] ?? '', 'administrator') !== false, "C1: $act refuses an archive with $entry from a non-admin");
        }
    }
    check($ok($call('admin', 'landing_file_op', $op)), 'C1: an admin still creates PHP');
    $r = $request($front . '/lander/report-land/x.php');
    check($r['body'] === '49', 'C1: and it runs');
    $r = $call('editor', 'save_landing_file', ['id' => $landingId, 'path' => 'x.php', 'content' => '<?php echo 1;']);
    check(!$ok($r) && strpos((string) file_get_contents($dir . '/landings/report-land/x.php'), '7*7') !== false, 'C1: a non-admin cannot edit it');

    // --- H1 -------------------------------------------------------------------
    $call('editor', 'landing_file_op', ['path' => 'p.svg', 'content' => '<svg xmlns="http://www.w3.org/2000/svg"/>'] + $op);
    foreach (['', 'p.svg'] as $f) {
        $r = $request($front . '/lander/report-land/' . $f, null, ['Cookie: ORBITRASESSID=abc']);
        check($r['code'] === 200 && preg_match('/^Content-Security-Policy: sandbox (.*)$/mi', $r['head'], $m) === 1
            && strpos($m[1], 'allow-same-origin') === false, "H1: '/$f' is sandboxed for a signed-in operator");
        $r = $request($front . '/lander/report-land/' . $f);
        check($r['code'] === 200 && stripos($r['head'], 'Content-Security-Policy') === false, "H1: '/$f' is untouched for a visitor");
    }
    $r = $request($base . '/admin.php', null, [], $jars['admin']);
    check(stripos($r['head'], 'Content-Security-Policy') === false && stripos($r['head'], 'Cross-Origin-Opener-Policy: same-origin-allow-popups') !== false,
        'H1: the panel is not sandboxed and cuts foreign openers off');
    $pdo->exec("INSERT OR REPLACE INTO settings (key, value) VALUES ('admin_path', 'secret-panel-x')");
    $r = $request($front . '/secret-panel-x', null, [], $jars['admin']);
    check($r['code'] === 200 && stripos($r['head'], 'X-Frame-Options: DENY') !== false && stripos($r['head'], 'Content-Security-Policy') === false,
        'H1: nor behind the secret path, which goes through index.php');
    $pdo->exec("DELETE FROM settings WHERE key = 'admin_path'");
    foreach (['LandingEditor', 'OfferEditor'] as $c) {
        $src = (string) file_get_contents(dirname(__DIR__) . "/frontend/src/components/$c.jsx");
        check(preg_match('/<iframe[^>]*?sandbox="([^"]*)"/s', str_replace('=>', '', $src), $m) === 1 && strpos($m[1], 'same-origin') === false, "H1: $c previews in a sandboxed frame");
    }

    // --- H2 -------------------------------------------------------------------
    $call('editor', 'landing_file_op', ['path' => 'sw.js', 'content' => 'self.x=1'] + $op);
    $call('editor', 'landing_file_op', ['path' => 'evil.js', 'content' => 'self.x=1'] + $op);
    $swa = static fn(array $r): bool => stripos($r['head'], 'Service-Worker-Allowed') !== false;
    $r = $request($front . '/lander/report-land/sw.js', null, ['Service-Worker: script']);
    check($r['code'] === 200 && !$swa($r), 'H2: a landing worker keeps its own folder scope');
    $r = $request($front . '/evil.js', null, ['Service-Worker: script', 'Cookie: orbitra_lp=' . $landingId]);
    check($r['code'] === 403, 'H2: nor can it be registered from the root through the landing cookie');
    $r = $request($front . '/evil.js', null, ['Cookie: orbitra_lp=' . $landingId]);
    check($r['code'] === 200, 'H2: the same file as an ordinary script still loads');
    $pdo->prepare("INSERT INTO domains (name, pwa_landing_id) VALUES ('store.test', ?)")->execute([$landingId]);
    $r = $request($front . '/lander/report-land/sw.js', null, ['Host: store.test', 'Service-Worker: script']);
    check($swa($r), 'H2: a PWA bound to its domain gets the root scope');
    $r = $request($front . '/lander/report-land/sw.js', null, ['Host: store.test', 'Service-Worker: script', 'Cookie: ORBITRASESSID=abc']);
    check(!$swa($r), 'H2: but not in a browser signed in to the panel there');
    require_once dirname(__DIR__) . '/core/nginx_config.php';
    $nginx = orbitraBuildNginxConfig([]);
    foreach (['nginx_config' => $nginx, 'install.sh' => (string) file_get_contents(dirname(__DIR__) . '/install.sh')] as $n => $conf) {
        check(strpos($conf, 'add_header Service-Worker-Allowed') === false, "H2: $n does not add the header to every asset");
        check(strpos($conf, '[a-z_]+_cron|migrate_archive|check_google_ads_oauth') !== false, "M2: $n closes the command-line scripts");
        check(strpos($conf, 'location ~ ^/landings/ {') !== false, "H1: $n does not serve the landing storage raw");
    }

    // --- M2: without a router, the way nginx's PHP handler reaches a file -----
    foreach (array_merge(array_map('basename', glob($dir . '/*_cron.php')), ['migrate_archive.php', 'check_google_ads_oauth.php']) as $f) {
        $r = $request($plain . '/' . $f);
        // A worker that had its own guard answers 200 with a one-line refusal.
        check(is_file($dir . '/' . $f) && ($r['code'] === 404 || preg_match('/\bCLI\b|command line/i', substr($r['body'], 0, 200)) === 1), "M2: $f does not run over the web");
    }

    // --- M3 -------------------------------------------------------------------
    foreach (['check_update', 'check_ssl_status', 'force_check_all_dns', 'check_domain_dns&id=1', 'check_source_url&id=1'] as $a) {
        check($call('admin', $a, null, false)['code'] === 403, "M3: $a needs the token");
    }
    check($call('admin', 'check_source_url&id=1')['code'] === 200, 'M3: and works with it');
    check($call('admin', 'landings', null, false)['code'] === 200, 'M3: a plain read does not');
    check($call('admin', 'landings', null, false, ['Sec-Fetch-Site: cross-site'])['code'] === 403, 'M3: unless another site navigates to it');

    // --- M4, M5 ---------------------------------------------------------------
    $pdo->exec("INSERT INTO campaigns (id, name, alias, token, state, is_archived) VALUES (5555, 'Foreign', 'c5555', 't5555', 'active', 0), (5556, 'Mine', 'c5556', 't5556', 'active', 0)");
    foreach ([5555, 5556] as $c) {
        $pdo->prepare("INSERT INTO clicks (id, ip, user_agent, campaign_id, parameters_json, created_at) VALUES (?, '1.1.1.1', 'ua', ?, '{\"campaign_id\":\"777\"}', datetime('now'))")
            ->execute(['click' . $c, $c]);
    }
    $pdo->exec("INSERT INTO user_api_keys (user_id, key_name, api_key, permissions) VALUES ($scopedId, 'k', 'scoped-key-1', 'write'), ($adminId, 'k', 'admin-key-1', 'write'), ($editorId, 'k', 'editor-key-1', 'write')");
    $json = 'Content-Type: application/json';
    foreach (['scoped-key-1' => 1, 'admin-key-1' => 2, 'editor-key-1' => 0] as $key => $expected) {
        $r = $request($base . '/api.php?action=extension_deep_stats', json_encode(['api_key' => $key, 'entities' => [['type' => 'campaign', 'id' => '777']]]), [$json]);
        $j = json_decode($r['body'], true);
        check(($j['status'] ?? '') === 'success' && (int) $j['data']['totals']['clicks'] === $expected, "M4: deep stats show $key $expected click(s)");
        $r = $request($base . '/api.php?action=extension_ads_stats', json_encode(['campaign_ids' => ['777']]), [$json, 'X-Api-Key: ' . $key]);
        $j = json_decode($r['body'], true);
        check(($j['status'] ?? '') === 'success' && (int) ($j['data']['campaigns']['777']['clicks'] ?? 0) === $expected, "M4: ads stats show $key $expected click(s)");
    }
    $push = static fn(string $key, int $campaign): int => $request($base . "/admin_api.php?route=/campaigns/$campaign/update_costs",
        json_encode(['start_date' => gmdate('Y-m-d'), 'end_date' => gmdate('Y-m-d'), 'cost' => 9]), [$json, 'X-Api-Key: ' . $key])['code'];
    check($push('scoped-key-1', 5555) === 403, 'M5: costs of a campaign outside the scope are refused');
    check((float) $pdo->query("SELECT COALESCE(cost, 0) FROM clicks WHERE id = 'click5555'")->fetchColumn() === 0.0, 'M5: and nothing is written');
    check($push('scoped-key-1', 5556) === 200, 'M5: the own campaign is accepted');
    check($push('admin-key-1', 5555) === 200, 'M5: an admin key reaches every campaign');

    // --- M1 -------------------------------------------------------------------
    $active = static fn(int $id): int => (int) $pdo->query("SELECT is_active FROM users WHERE id = $id")->fetchColumn();
    check($call('editor', 'landings')['code'] === 200, 'M1: the editor works before');
    check($ok($call('admin', 'save_user', ['id' => $editorId, 'username' => 'r_editor'])) && $active($editorId) === 1, 'M1: a partial save does not deactivate');
    check($ok($call('admin', 'save_user', ['id' => $editorId, 'username' => 'r_editor', 'is_active' => 0])) && $active($editorId) === 0, 'M1: is_active = 0 is stored');
    check($call('editor', 'landings')['code'] === 401, 'M1: the open session ends');
    check($request($base . '/api.php?action=landings', null, ['X-Api-Key: editor-key-1'])['code'] === 401, 'M1: the API key stops in api.php');
    check($request($plain . '/mcp.php', '{"jsonrpc":"2.0","id":1,"method":"tools/list"}', [$json, 'Authorization: Bearer editor-key-1'])['code'] === 401, 'M1: in mcp.php');
    check($push('editor-key-1', 5555) === 401, 'M1: and in admin_api.php');
    check($ok($call('admin', 'save_user', ['id' => $editorId, 'username' => 'r_editor'])) && $active($editorId) === 0, 'M1: a partial save does not reactivate');
    $r = $call('admin', 'save_user', ['id' => $adminId, 'username' => 'r_admin', 'is_active' => 0]);
    check(($r['json']['code'] ?? '') === 'cannot_deactivate_self' && $active($adminId) === 1, 'M1: nobody locks themselves out');

    // --- Panel access of domains added without an explicit choice --------------
    $access = static fn(string $n): int => (int) $pdo->query('SELECT admin_access FROM domains WHERE name = ' . $pdo->quote($n))->fetchColumn();
    $panelHost = '127.0.0.1';
    foreach (['new.test' => 0, $panelHost => 1] as $n => $expected) {
        check($ok($call('admin', 'save_domain', ['name' => $n])) && $access($n) === $expected, "domains: $n is added with admin_access=$expected");
    }
    $newId = (int) $pdo->query("SELECT id FROM domains WHERE name = 'new.test'")->fetchColumn();
    check($ok($call('admin', 'save_domain', ['id' => $newId, 'name' => 'new.test'])) && $access('new.test') === 0, 'domains: an update without admin_access keeps the denial');
    check($ok($call('admin', 'save_domain', ['id' => $newId, 'name' => 'new.test', 'admin_access' => 1])) && $access('new.test') === 1, 'domains: an explicit choice is stored');
    check($ok($call('admin', 'save_domain', ['id' => $newId, 'name' => 'new.test'])) && $access('new.test') === 1, 'domains: and kept as well');

    // --- L2 -------------------------------------------------------------------
    foreach (glob($dir . '/*.sqlite') as $f) {
        check($request($base . '/' . basename($f))['code'] === 404, 'L2: the dev router does not serve ' . basename($f));
    }
    check($request($base . '/core/nginx_config.php')['code'] === 404 && $request($base . '/%6candings/report-land/index.html')['code'] === 404,
        'L2: nor sources and landing storage, however the path is encoded');
} finally {
    foreach ($side as $p) {
        if (is_resource($p)) {
            proc_terminate($p);
        }
    }
    $harness->stop();
    foreach ($jars as $j) {
        @unlink($j);
    }
    @unlink($tmpZip);
}

echo $failures === 0 ? "\nALL PASSED\n" : "\n$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
