<?php
// Run: php tests/mcp_key_scopes_test.php
//
// MCP keys limited to a list of tools, the MCP write journal and the per-key
// rate limit, over the real mcp.php HTTP endpoint (proc_open dispatch to
// cli/api_invoke.php, as on a production server).
//
// What these guard:
//   - a key limited to tools sees only those in tools/list and gets
//     "Unknown tool" for the rest; a read key never sees write tools;
//   - the limit cannot be sidestepped by using the same key on api.php or
//     admin_api.php directly;
//   - every write lands in mcp_write_log ('ok' / 'error'), and a write whose
//     journal row cannot be written is not made at all;
//   - each key has its own budget of 120 tool calls a minute.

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

$harness = new OrbitraTestHarness(dirname(__DIR__));
$harness->useProductionRouter();
$harness->start();
$server = null;

try {
    $harness->get('/nonexistent-boot-probe');
    $pdo = $harness->getPdo();
    $dir = $harness->getWorkingDir();

    copy(dirname(__DIR__) . '/mcp.php', $dir . '/mcp.php');
    @mkdir($dir . '/mcp');
    copy(dirname(__DIR__) . '/mcp/tools.json', $dir . '/mcp/tools.json');
    @mkdir($dir . '/cli');
    copy(dirname(__DIR__) . '/cli/api_invoke.php', $dir . '/cli/api_invoke.php');
    if (!is_file($dir . '/admin_api.php')) {
        copy(dirname(__DIR__) . '/admin_api.php', $dir . '/admin_api.php');
    }

    $cols = array_column($pdo->query('PRAGMA table_info(user_api_keys)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    check(in_array('allowed_tools', $cols, true), 'migration adds user_api_keys.allowed_tools');
    check((bool) $pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='mcp_write_log'")->fetchColumn(),
        'migration creates mcp_write_log');

    $scopedTools = json_encode(['orbitra_list_traffic_sources', 'orbitra_create_traffic_source']);
    $pdo->exec("INSERT INTO users (id, username, password, role, is_active) VALUES (1, 'scope_admin', 'unused', 'admin', 1)");
    $pdo->prepare("INSERT INTO user_api_keys (user_id, key_name, api_key, permissions, allowed_tools) VALUES
        (1, 'agent', 'SCOPED_WRITE', 'write', ?),
        (1, 'full write', 'FULL_WRITE', 'write', NULL),
        (1, 'plain read', 'PLAIN_READ', 'read', NULL)")->execute([$scopedTools]);
    $pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('mcp_php_binary', ?)")->execute([PHP_BINARY]);

    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if (!$socket) {
        throw new RuntimeException($error);
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $server = proc_open([PHP_BINARY, '-S', $address, '-t', $dir],
        [0 => ['pipe', 'r'], 1 => ['file', $dir . '/mcp-http.log', 'a'], 2 => ['file', $dir . '/mcp-http.log', 'a']],
        $pipes, $dir);
    if (!is_resource($server)) {
        throw new RuntimeException('Could not start the MCP test server');
    }
    fclose($pipes[0]);
    $ready = false;
    for ($i = 0; $i < 50; $i++) {
        $probe = @file_get_contents("http://$address/mcp.php", false, stream_context_create(['http' => ['ignore_errors' => true]]));
        if (is_string($probe) && strpos($probe, 'send JSON-RPC') !== false) {
            $ready = true;
            break;
        }
        usleep(100000);
    }
    if (!$ready) {
        throw new RuntimeException('MCP test server did not start: ' . substr((string) @file_get_contents($dir . '/mcp-http.log'), -500));
    }

    $post = static function (string $url, array $payload, array $headers = []) : array {
        $raw = file_get_contents($url, false, stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\n" . implode('', array_map(fn ($h) => $h . "\r\n", $headers)),
            'content' => json_encode($payload),
            'ignore_errors' => true,
            'timeout' => 20,
        ]]));
        $status = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) {
                $status = (int) $m[1];
            }
        }
        return [$status, json_decode((string) $raw, true), (string) $raw];
    };
    $listTools = static function (string $key) use ($post, $address): array {
        [, $env] = $post("http://$address/mcp.php?k=$key", ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        $out = [];
        foreach ($env['result']['tools'] ?? [] as $t) {
            $out[$t['name']] = $t;
        }
        return $out;
    };
    $call = static function (string $tool, array $args, string $key) use ($post, $address): array {
        [, $env] = $post("http://$address/mcp.php?k=$key", ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $args ?: new stdClass()]]);
        return [
            'isError' => (bool) ($env['result']['isError'] ?? false),
            'envelopeError' => $env['error']['message'] ?? null,
            'text' => (string) ($env['result']['content'][0]['text'] ?? ''),
        ];
    };

    // --- tools/list follows the key --------------------------------------------
    $scopedList = $listTools('SCOPED_WRITE');
    check(array_keys($scopedList) === ['orbitra_list_traffic_sources', 'orbitra_create_traffic_source']
        || (count($scopedList) === 2 && isset($scopedList['orbitra_list_traffic_sources'], $scopedList['orbitra_create_traffic_source'])),
        'a limited key lists exactly its tools (got ' . implode(',', array_keys($scopedList)) . ')');
    check(($scopedList['orbitra_list_traffic_sources']['annotations']['readOnlyHint'] ?? null) === true,
        'read tools carry readOnlyHint');
    check(($scopedList['orbitra_create_traffic_source']['annotations']['readOnlyHint'] ?? null) === false,
        'write tools are not marked read-only');

    $readList = $listTools('PLAIN_READ');
    check(isset($readList['orbitra_list_campaigns']) && !isset($readList['orbitra_create_campaign']) && !isset($readList['orbitra_delete_offer']),
        'a read key does not see write tools');
    check(($listTools('FULL_WRITE')['orbitra_delete_offer']['annotations']['destructiveHint'] ?? null) === true,
        'delete tools are marked destructive for a write key');

    // --- calls outside the list do not exist ------------------------------------
    $denied = $call('orbitra_list_campaigns', [], 'SCOPED_WRITE');
    check(is_string($denied['envelopeError']) && strpos($denied['envelopeError'], 'Unknown tool') !== false,
        'a tool outside the list answers Unknown tool');

    // --- a write is journaled ---------------------------------------------------
    $created = $call('orbitra_create_traffic_source', ['name' => 'Scoped Source'], 'SCOPED_WRITE');
    check(!$created['isError'], 'the limited key can call a listed write tool: ' . substr($created['text'], 0, 200));
    check((int) $pdo->query("SELECT COUNT(*) FROM traffic_sources WHERE name = 'Scoped Source'")->fetchColumn() === 1,
        'the traffic source was created');
    $logRow = $pdo->query("SELECT * FROM mcp_write_log ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
    check(($logRow['tool'] ?? '') === 'orbitra_create_traffic_source' && ($logRow['status'] ?? '') === 'ok'
        && ($logRow['key_name'] ?? '') === 'agent' && strpos((string) ($logRow['arguments'] ?? ''), 'Scoped Source') !== false
        && !empty($logRow['finished_at']),
        'the write is journaled as ok with key name and arguments');

    $readCall = $call('orbitra_list_traffic_sources', [], 'SCOPED_WRITE');
    check(!$readCall['isError'], 'a listed read tool works');
    check((int) $pdo->query('SELECT COUNT(*) FROM mcp_write_log')->fetchColumn() === 1, 'reads are not journaled');

    // A failing write is journaled as error.
    $bad = $call('orbitra_api_request', ['action' => 'definitely_not_an_action', 'method' => 'POST', 'body' => ['x' => 1, 'api_key' => 'secret-value']], 'FULL_WRITE');
    $badRow = $pdo->query("SELECT * FROM mcp_write_log ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
    check(($badRow['tool'] ?? '') === 'orbitra_api_request' && in_array($badRow['status'] ?? '', ['ok', 'error'], true),
        'a POST through orbitra_api_request is journaled and finished (status ' . ($badRow['status'] ?? '-') . ')');
    check(strpos((string) ($badRow['arguments'] ?? ''), 'secret-value') === false, 'secret-looking arguments are redacted in the journal');
    $call('orbitra_api_request', ['action' => 'campaigns', 'method' => 'GET'], 'FULL_WRITE');
    check((int) $pdo->query("SELECT COUNT(*) FROM mcp_write_log WHERE tool = 'orbitra_api_request'")->fetchColumn() === 1,
        'a GET through orbitra_api_request is not journaled');

    // --- no journal row, no write -----------------------------------------------
    $pdo->exec('ALTER TABLE mcp_write_log RENAME TO mcp_write_log_saved');
    $pdo->exec('CREATE VIEW mcp_write_log AS SELECT * FROM mcp_write_log_saved');
    $blocked = $call('orbitra_create_traffic_source', ['name' => 'Unjournaled Source'], 'SCOPED_WRITE');
    check($blocked['isError'] && strpos($blocked['text'], 'not made') !== false, 'a write whose journal row fails is refused');
    check((int) $pdo->query("SELECT COUNT(*) FROM traffic_sources WHERE name = 'Unjournaled Source'")->fetchColumn() === 0,
        '...and nothing was created');
    $pdo->exec('DROP VIEW mcp_write_log');
    $pdo->exec('ALTER TABLE mcp_write_log_saved RENAME TO mcp_write_log');

    // --- the limit cannot be sidestepped through the REST API --------------------
    [$st] = $post("http://$address/api.php?action=traffic_sources", [], ['X-Api-Key: SCOPED_WRITE']);
    check($st === 403, "api.php refuses a limited key over HTTP (HTTP $st)");
    [$st2] = $post("http://$address/api.php?action=traffic_sources", [], ['X-Api-Key: FULL_WRITE']);
    check($st2 !== 403, "api.php still accepts an unlimited key (HTTP $st2)");
    [$st3] = $post("http://$address/admin_api.php?route=/campaigns/1/update_costs", [], ['X-Api-Key: SCOPED_WRITE']);
    check($st3 === 403, "admin_api.php refuses a limited key (HTTP $st3)");

    // --- per-key rate limit -------------------------------------------------------
    $keyId = (int) $pdo->query("SELECT id FROM user_api_keys WHERE api_key = 'SCOPED_WRITE'")->fetchColumn();
    $bucket = 'mcp_key:' . $keyId . ':' . intdiv(time(), 60);
    $pdo->prepare('INSERT OR REPLACE INTO mcp_rate_limits (bucket, hits, expires_at) VALUES (?, 500, ?)')->execute([$bucket, time() + 120]);
    $limited = $call('orbitra_list_traffic_sources', [], 'SCOPED_WRITE');
    check($limited['isError'] && stripos($limited['text'], 'rate limit') !== false, 'a key over 120 calls a minute is refused');
    $other = $call('orbitra_list_traffic_sources', [], 'FULL_WRITE');
    check(!$other['isError'], 'another key keeps its own budget');
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    $pdo = null;
    $harness->stop();
}
exit($failures ? 1 : 0);
