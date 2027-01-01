<?php
/**
 * Proxy of a Pixel Vault profile (core/pixel_proxy.php, migration 104), over HTTP
 * and through the MCP tools:
 *  - attached campaigns inherit it and follow its changes, their own proxy stays;
 *  - a test event really goes through it, attached or not;
 *  - its password never reaches lists, test results or the MCP journal.
 *
 * Usage: php tests/pixel_profile_proxy_test.php
 */
require_once __DIR__ . '/lib/http.php';
require_once __DIR__ . '/../core/pixel_proxy.php';

$failed = 0;
$check = static function (string $label, bool $ok, $detail = '') use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $label . ($ok ? '' : ' — ' . json_encode($detail, JSON_UNESCAPED_SLASHES)) . "\n";
    $failed += $ok ? 0 : 1;
};

// --- unit ---------------------------------------------------------------------
foreach ([
    '' => '',
    '1.2.3.4:8080' => 'http://1.2.3.4:8080',
    '1.2.3.4:8080:bob:s3cret' => 'http://bob:s3cret@1.2.3.4:8080',
    'socks5://1.2.3.4:1080:bob:s3cret' => 'socks5://bob:s3cret@1.2.3.4:1080',
    'socks5://bob:p@ss/w#d@px.example:1080' => 'socks5://bob:p%40ss%2Fw%23d@px.example:1080',
    'http://bob:p%40ss@px.example:80/' => 'http://bob:p%40ss@px.example:80',
    'http://[::1]:8080' => 'http://[::1]:8080',
    'ftp://1.2.3.4:21' => null,
    'px.example' => null,
    'http://1.2.3.4:99999' => null,
    'not a proxy' => null,
] as $in => $want) {
    $check("normalize '$in'", orbitraPixelProxyNormalize((string) $in) === $want, orbitraPixelProxyNormalize((string) $in));
}
$check('mask drops login and password', orbitraPixelProxyMask('1.2.3.4:80:bob:s3cret') === 'http://***@1.2.3.4:80');
$check('mask hides what it cannot parse', orbitraPixelProxyMask('bob:s3cret@host') === '***');

// --- a proxy that records the request line and hangs up --------------------------
$proxyLog = tempnam(sys_get_temp_dir(), 'pxlog');
$probe = stream_socket_server('tcp://127.0.0.1:0');
$proxyAddr = stream_socket_get_name($probe, false);
fclose($probe);
$proxyCode = '$s=stream_socket_server("tcp://' . $proxyAddr . '");while($c=@stream_socket_accept($s,120)){'
    . '$h="";while(($l=fgets($c))!==false&&trim($l)!==""){$h.=$l;}'
    . 'file_put_contents(' . var_export($proxyLog, true) . ',$h."\n",FILE_APPEND);fwrite($c,"HTTP/1.1 502 Bad Gateway\r\n\r\n");fclose($c);}';
$null = ['file', '/dev/null', 'a'];
$proxy = proc_open([PHP_BINARY, '-r', $proxyCode], [0 => ['pipe', 'r'], 1 => $null, 2 => $null], $proxyPipes);
$hits = static function () use ($proxyLog): string {
    $log = (string) file_get_contents($proxyLog);
    file_put_contents($proxyLog, '');
    return $log;
};
$goodProxy = "http://bob:s3cret@$proxyAddr";

$harness = new OrbitraTestHarness(dirname(__DIR__));
$harness->useProductionRouter();
$harness->start();
$jar = tempnam(sys_get_temp_dir(), 'pxjar');
$server = null;
try {
    $harness->get('/nonexistent-boot-probe');
    $pdo = $harness->getPdo();
    $base = $harness->getBaseUrl();
    $dir = $harness->getWorkingDir();
    $root = dirname(__DIR__);
    copy("$root/mcp.php", "$dir/mcp.php");
    @mkdir("$dir/mcp");
    copy("$root/mcp/tools.json", "$dir/mcp/tools.json");
    @mkdir("$dir/cli");
    copy("$root/cli/api_invoke.php", "$dir/cli/api_invoke.php");

    $user = $pdo->prepare("INSERT INTO users (id, username, password, role, is_active, permissions_json, timezone) VALUES (?, ?, ?, ?, 1, '{}', 'UTC')");
    $user->execute([901, 'px_admin', password_hash('AdminPass123', PASSWORD_DEFAULT), 'admin']);
    $user->execute([902, 'px_user', 'unused', 'user']);
    $pdo->exec("INSERT INTO user_api_keys (user_id, key_name, api_key, permissions) VALUES
        (901, 'w', 'PX_WRITE', 'write'), (901, 'r', 'PX_READ', 'read'), (902, 'u', 'PX_USER', 'write')");
    $pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('mcp_php_binary', ?)")->execute([PHP_BINARY]);
    foreach ([1 => 'pa', 2 => 'pb', 3 => 'pc'] as $id => $alias) {
        $pdo->prepare("INSERT INTO campaigns (id, name, alias, token, state, is_archived) VALUES (?, ?, ?, ?, 'active', 0)")->execute([900 + $id, $alias, $alias, "$alias-tok"]);
    }

    $csrf = '';
    $http = static function (string $url, ?array $body, array $headers = []) use ($jar): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers), CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_TIMEOUT => 40]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        $raw = (string) curl_exec($ch);
        return [$raw, json_decode($raw, true) ?: []];
    };
    $call = static function (string $action, ?array $body = null) use ($http, $base, &$csrf): array {
        [$raw, $json] = $http("$base/api.php?action=$action", $body, $csrf !== '' ? ["X-CSRF-Token: $csrf"] : []);
        return $json + ['_raw' => $raw];
    };
    $csrf = (string) ($call('login', ['username' => 'px_admin', 'password' => 'AdminPass123'])['data']['csrf_token'] ?? '');
    $row = static fn(int $cid): array => $pdo->query("SELECT * FROM campaign_pixels WHERE campaign_id = $cid")->fetch(PDO::FETCH_ASSOC) ?: [];
    $proxyOf = static fn(int $cid) => $row($cid)['proxy_url'] ?? null;

    // --- panel ------------------------------------------------------------------
    $bad = $call('save_pixel_profile', ['name' => 'Bad', 'pixel_id' => '1', 'token' => 't', 'proxy_url' => 'nonsense']);
    $check('an unusable proxy is refused', ($bad['status'] ?? '') === 'error' && str_contains($bad['message'], 'Proxy'), $bad);
    $saved = $call('save_pixel_profile', ['traffic_source' => 'facebook', 'niche' => 'Nutra', 'name' => 'BM 1', 'pixel_id' => '111', 'token' => 'EAATEST',
        'events' => 'Lead', 'browser_pixel' => 1, 'proxy_url' => "$proxyAddr:bob:s3cret"]);
    $p1 = (int) ($saved['data']['id'] ?? 0);
    $check('profile saved, proxy canonical', $pdo->query("SELECT proxy_url FROM pixel_profiles WHERE id = $p1")->fetchColumn() === $goodProxy, $saved);

    $test = $call('pixel_profile_test_event', ['id' => $p1]);
    $log = $hits();
    $check('unattached profile: the test event goes through its proxy', str_contains($log, 'CONNECT graph.facebook.com:443'), $log);
    $check('with its login and password', str_contains($log, base64_encode('bob:s3cret')), $log);
    $check('the test result has no password', !str_contains($test['_raw'], 's3cret') && str_contains($test['_raw'], '***@'), $test);

    foreach ([901, 902, 903] as $cid) {
        $call('attach_pixel_profile', ['campaign_id' => $cid, 'pixel_profile_id' => $p1]);
    }
    $check('attaching inherits the proxy', $proxyOf(901) === $goodProxy, $row(901));

    $own = 'socks5://own:pw@9.9.9.9:1080';
    $px = $row(902);
    $form = ['campaign_id' => 902, 'id' => $px['id'], 'type' => 'facebook', 'pixel_id' => '111', 'token' => 'EAATEST', 'events' => 'Lead', 'mapping_json' => '{"lead":"Lead"}'];
    $call('save_campaign_pixel', $form + ['proxy_url' => $own]);
    $check('a campaign can have its own proxy', $proxyOf(902) === $own, $row(902));
    $card = static fn(int $cid): array => $call("campaign_pixels&campaign_id=$cid")['data'][0] ?? [];
    $check('the campaign shows whose proxy is in use', ($card(901)['proxy_source'] ?? '') === 'profile' && ($card(902)['proxy_source'] ?? '') === 'campaign'
        && ($card(902)['proxy_masked'] ?? '') === 'socks5://***@9.9.9.9:1080' && !array_key_exists('profile_proxy', $card(902)), $card(902));
    $call('attach_pixel_profile', ['campaign_id' => 902, 'pixel_profile_id' => $p1]);
    $check('re-attaching the same profile keeps it and the mapping', $proxyOf(902) === $own && $row(902)['mapping_json'] === '{"lead":"Lead"}', $row(902));

    $call('save_pixel_profile', ['id' => $p1, 'proxy_url' => 'http://new:pw@8.8.4.4:3128']);
    $check('a new profile proxy reaches inheriting campaigns only',
        $proxyOf(901) === 'http://new:pw@8.8.4.4:3128' && $proxyOf(902) === $own, [$proxyOf(901), $proxyOf(902)]);
    $stored = $pdo->query("SELECT niche, name, events, token, browser_pixel FROM pixel_profiles WHERE id = $p1")->fetch(PDO::FETCH_NUM);
    $check('the edit touched nothing else', array_map('strval', $stored) === ['Nutra', 'BM 1', 'Lead', 'EAATEST', '1'], $stored);

    $form['id'] = $row(902)['id'];
    $call('save_campaign_pixel', $form + ['proxy_url' => '']);
    $check('clearing the campaign field returns to the profile proxy', $proxyOf(902) === 'http://new:pw@8.8.4.4:3128', $row(902));

    $p2 = (int) ($call('save_pixel_profile', ['name' => 'BM 2', 'pixel_id' => '222', 'token' => 'EAB'])['data']['id'] ?? 0);
    $call('attach_pixel_profile', ['campaign_id' => 903, 'pixel_profile_id' => $p2]);
    $check('another profile does not get the old one\'s proxy', $proxyOf(903) === '', $row(903));
    $form3 = ['campaign_id' => 903, 'id' => $row(903)['id'], 'type' => 'facebook', 'pixel_id' => '111'];
    $call('save_campaign_pixel', $form3 + ['pixel_profile_id' => $p1, 'proxy_url' => '']);
    $call('save_campaign_pixel', $form3 + ['pixel_profile_id' => $p2, 'proxy_url' => 'http://new:pw@8.8.4.4:3128']);
    $check('same when switched in the Integrations form', $proxyOf(903) === '', $row(903));

    $copy = (int) ($call('save_pixel_profile', ['duplicate_from_id' => $p1])['data']['id'] ?? 0);
    $check('a duplicate carries the proxy', $pdo->query("SELECT proxy_url FROM pixel_profiles WHERE id = $copy")->fetchColumn() === 'http://new:pw@8.8.4.4:3128');
    $listed = array_column($call('pixel_profiles_list')['data'] ?? [], null, 'id');
    $check('the admin panel gets the proxy for its form', ($listed[$p1]['proxy_url'] ?? '') === 'http://new:pw@8.8.4.4:3128', $listed);
    $call('save_pixel_profile', ['id' => $p1, 'proxy_url' => '']);
    $check('removing the profile proxy clears it in campaigns', $proxyOf(901) === '', $row(901));

    // --- MCP (also what the built-in assistant dispatches) ------------------------
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $server = proc_open([PHP_BINARY, '-S', $address, '-t', $dir], [0 => ['pipe', 'r'], 1 => $null, 2 => $null], $pipes, $dir);
    for ($i = 0; $i < 50 && !@file_get_contents("http://$address/mcp.php", false, stream_context_create(['http' => ['ignore_errors' => true]])); $i++) {
        usleep(100000);
    }
    $rpc = static function (string $tool, array $args, string $key) use ($address): array {
        $raw = (string) file_get_contents("http://$address/mcp.php?k=$key", false, stream_context_create(['http' => [
            'method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'ignore_errors' => true, 'timeout' => 40,
            'content' => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args ?: new stdClass()]])]]));
        $r = json_decode($raw, true)['result'] ?? [];
        $text = (string) ($r['content'][0]['text'] ?? $raw);
        return ['error' => (bool) ($r['isError'] ?? true), 'text' => $text, 'json' => json_decode($text, true) ?: []];
    };

    $res = $rpc('orbitra_save_pixel_profile', ['id' => $p1, 'proxy_url' => $goodProxy], 'PX_WRITE');
    $check('MCP sets a proxy by id', !$res['error'] && $proxyOf(901) === $goodProxy, $res);
    $res = $rpc('orbitra_attach_pixel_profile', ['campaign_id' => 903, 'pixel_profile_id' => $p1, 'proxy_url' => $own], 'PX_WRITE');
    $check('MCP attaches with the campaign\'s own proxy', !$res['error'] && $proxyOf(903) === $own && !str_contains($res['text'], 'pw@'), $res);
    $res = $rpc('orbitra_list_pixel_profiles', [], 'PX_READ');
    $mine = array_column($res['json']['data'] ?? [], null, 'id')[$p1] ?? [];
    $sources = array_column($mine['campaigns'] ?? [], 'proxy_source', 'campaign_id');
    $check('MCP list: masked, with whose proxy each campaign uses', !str_contains($res['text'], 's3cret') && !str_contains($res['text'], 'own:pw')
        && ($mine['proxy_masked'] ?? '') === "http://***@$proxyAddr" && ($sources[901] ?? '') === 'profile' && ($sources[903] ?? '') === 'campaign', $mine);
    $rpc('orbitra_attach_pixel_profile', ['campaign_id' => 903, 'pixel_profile_id' => $p1, 'proxy_url' => ''], 'PX_WRITE');
    $check('MCP returns a campaign to the profile proxy', $proxyOf(903) === $goodProxy, $row(903));
    $hits();
    $res = $rpc('orbitra_test_pixel_profile', ['id' => $p1], 'PX_WRITE');
    $check('MCP test event goes through the proxy', str_contains($hits(), 'CONNECT graph.facebook.com:443') && !str_contains($res['text'], 's3cret'), $res);
    $check('a read key cannot save', $rpc('orbitra_save_pixel_profile', ['id' => $p1, 'proxy_url' => ''], 'PX_READ')['error'] && $proxyOf(901) === $goodProxy);
    $res = $rpc('orbitra_save_pixel_profile', ['id' => $p1, 'proxy_url' => ''], 'PX_USER');
    $check('a non-admin key cannot edit a shared profile', $res['error'] && $proxyOf(901) === $goodProxy, $res);
    $res = $rpc('orbitra_list_pixel_profiles', [], 'PX_USER');
    $check('a non-admin sees no password and no campaign list', !str_contains($res['text'], 's3cret') && !str_contains($res['text'], 'campaign_name'), $res);
    $journal = json_encode($pdo->query('SELECT arguments, result FROM mcp_write_log')->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_SLASHES);
    $check('the MCP journal has the address, not the password', str_contains($journal, $proxyAddr) && !str_contains($journal, 's3cret') && !str_contains($journal, 'own:pw'), $journal);
} finally {
    foreach ([$server, $proxy] as $p) {
        if (is_resource($p)) {
            proc_terminate($p);
        }
    }
    $harness->stop();
    @unlink($jar);
    @unlink($proxyLog);
}
echo $failed ? "\n$failed FAILED\n" : "\nAll passed\n";
exit($failed ? 1 : 0);
