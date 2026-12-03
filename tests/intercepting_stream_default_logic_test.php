<?php
/**
 * tests/intercepting_stream_default_logic_test.php
 *
 * A stream that does not say which filter logic it uses gets OR when it is
 * intercepting and AND otherwise — on the API (save_campaign) and in the MCP
 * normaliser, like in the editor, which has started intercepting streams on
 * OR since 2.2.10. The server used to fall back to AND unless "or" was
 * spelled out, so an interceptor made through the API, MCP or the assistant
 * caught almost nobody.
 *
 * The other half of the rule: a saved stream sent back without
 * filters_logic keeps the logic it was saved with. It used to fall back to
 * AND, quietly undoing an OR.
 *
 * Run from the project root:
 *
 *     php tests/intercepting_stream_default_logic_test.php
 */

$repoRoot = dirname(__DIR__);
require_once $repoRoot . '/core/StreamFilters.php';
require_once $repoRoot . '/core/McpTools.php';
require_once $repoRoot . '/tests/lib/http.php';
date_default_timezone_set('UTC');

$passed = 0;
$failed = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  ok   $label\n";
    } else {
        $failed++;
        echo "  FAIL: $label" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

echo "\n== the rule itself ==\n";
check('intercepting, nothing said → or', orbitraStreamLogicForSave(null, 'intercepting') === 'or');
check('regular, nothing said → and', orbitraStreamLogicForSave(null, 'regular') === 'and');
check('fallback, nothing said → and', orbitraStreamLogicForSave('', 'fallback') === 'and');
check('"and" said on an intercepting stream wins', orbitraStreamLogicForSave('and', 'intercepting') === 'and');
check('"or" said on a regular stream wins', orbitraStreamLogicForSave('or', 'regular') === 'or');
check('" OR " is read', orbitraStreamLogicForSave(' OR ', 'regular') === 'or');
check('garbage counts as nothing said', orbitraStreamLogicForSave('xor', 'intercepting') === 'or');
check('a saved stream keeps what it was saved with', orbitraStreamLogicForSave(null, 'regular', 'or') === 'or');
check('what is said beats what it was saved with', orbitraStreamLogicForSave('and', 'regular', 'or') === 'and');
check('an empty string is nothing said: the saved logic stands', orbitraStreamLogicForSave('', 'intercepting', 'and') === 'and');
check('a non-scalar is nothing said', orbitraStreamLogicForSave(['or'], 'regular') === 'and');

echo "\n== MCP normaliser (PHP) ==\n";
check('a new intercepting stream without the field → or', mcpNormalizeStream(['type' => 'intercepting'])['filters_logic'] === 'or');
check('a regular stream without the field → and', mcpNormalizeStream([])['filters_logic'] === 'and');
check('a stored OR comes through', mcpNormalizeStream(['filters_logic' => 'or'])['filters_logic'] === 'or');
check('an explicit and comes through', mcpNormalizeStream(['type' => 'intercepting', 'filters_logic' => 'and'])['filters_logic'] === 'and');

// ---- Node: the stdio server's twin on the same inputs -------------------------

$logicCases = [
    [null, 'intercepting', null],
    [null, 'regular', null],
    ['', 'fallback', null],
    ['and', 'intercepting', null],
    ['or', 'regular', null],
    [' OR ', 'regular', null],
    ['xor', 'intercepting', null],
    [null, 'regular', 'or'],
    ['and', 'regular', 'or'],
    ['', 'intercepting', 'and'],
    [['or'], 'regular', null],
];
$nodeBin = trim((string) getenv('NODE_BIN') ?: '');
if ($nodeBin === '' && function_exists('shell_exec')) {
    $nodeBin = trim((string) @shell_exec('command -v node 2>/dev/null'));
}
if ($nodeBin === '') {
    echo "  SKIP: node not found — the parity between mcp/src/streamMerge.js and core/StreamFilters.php was not checked.\n";
} else {
    $tmpDir = sys_get_temp_dir() . '/orbitra_stream_logic_' . getmypid();
    @mkdir($tmpDir);
    $casesFile = "$tmpDir/cases.json";
    file_put_contents($casesFile, json_encode($logicCases));
    $proc = proc_open([$nodeBin, __DIR__ . '/fixtures/stream_logic_runner.mjs', $casesFile],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__));
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);
    @unlink($casesFile);
    @rmdir($tmpDir);
    $js = json_decode((string) $stdout, true);
    check('node runner returned one result per case', is_array($js) && count($js) === count($logicCases),
        $exit !== 0 ? "exit $exit: " . substr(trim((string) $stderr), 0, 300) : substr((string) $stdout, 0, 200));
    if (is_array($js)) {
        foreach ($logicCases as $i => [$logic, $type, $stored]) {
            check("parity with node: " . json_encode([$logic, $type, $stored]),
                orbitraStreamLogicForSave($logic, $type, $stored) === ($js[$i] ?? null), (string) ($js[$i] ?? 'null'));
        }
    }
}

// ---- Over HTTP: what save_campaign stores ------------------------------------

$harness = new OrbitraTestHarness($repoRoot);
$harness->useProductionRouter();
$harness->start();

try {
    $pdo = $harness->getPdo();
    $pdo->prepare("INSERT INTO users (username, password, role, is_active, permissions_json) VALUES (?, ?, 'admin', 1, '{}')")
        ->execute(['logic_admin', password_hash('pass123', PASSWORD_DEFAULT)]);

    $resp = $harness->postWithHeaders('/api.php?action=login', json_encode(['username' => 'logic_admin', 'password' => 'pass123']), ['Content-Type: application/json']);
    $body = json_decode($resp['body'], true);
    preg_match('/ORBITRASESSID=([^;]+)/', $resp['headers']['Set-Cookie'] ?? '', $m);
    $headers = [
        'Cookie: ORBITRASESSID=' . ($m[1] ?? ''),
        'Content-Type: application/json',
        'X-CSRF-Token: ' . ($body['data']['csrf_token'] ?? ''),
    ];
    $post = static function (string $action, array $payload) use ($harness, $headers): array {
        $r = $harness->postWithHeaders("/api.php?action=$action", json_encode($payload), $headers);
        return [$r['code'], json_decode($r['body'], true), $r['body']];
    };

    $two = [
        ['name' => 'Device', 'mode' => 'include', 'payload' => ['desktop']],
        ['name' => 'Bot', 'mode' => 'include', 'payload' => ['yes']],
    ];
    $cid = 0;
    $logicOf = static function (string $name) use ($pdo, &$cid): string {
        $st = $pdo->prepare("SELECT filters_logic FROM streams WHERE campaign_id = ? AND name = ? LIMIT 1");
        $st->execute([$cid, $name]);
        return (string) $st->fetchColumn();
    };
    $ids = static function () use ($pdo, &$cid): array {
        $out = [];
        foreach ($pdo->query("SELECT id, name FROM streams WHERE campaign_id = " . (int) $cid)->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[$r['name']] = (int) $r['id'];
        }
        return $out;
    };

    echo "\n== save_campaign: new streams ==\n";
    [$code, $data, $raw] = $post('save_campaign', ['name' => 'Logic test', 'alias' => 'logic_test', 'streams' => [
        ['name' => 'A', 'type' => 'intercepting', 'filters' => $two],
        ['name' => 'B', 'type' => 'regular', 'filters' => $two],
        ['name' => 'C', 'type' => 'intercepting', 'filters' => $two, 'filters_logic' => 'and'],
        ['name' => 'D', 'type' => 'regular', 'filters' => $two, 'filters_logic' => 'or'],
    ]]);
    $cid = (int) ($data['data']['id'] ?? 0);
    check('campaign saved', $code === 200 && $cid > 0, "HTTP $code " . substr($raw, 0, 160));
    check('intercepting stream that says nothing → or', $logicOf('A') === 'or', $logicOf('A'));
    check('regular stream that says nothing → and', $logicOf('B') === 'and', $logicOf('B'));
    check('intercepting stream that says "and" → and', $logicOf('C') === 'and', $logicOf('C'));
    check('regular stream that says "or" → or', $logicOf('D') === 'or', $logicOf('D'));

    echo "\n== save_campaign: saved streams sent back without the field ==\n";
    $id = $ids();
    [$code, $data, $raw] = $post('save_campaign', ['id' => $cid, 'name' => 'Logic test', 'alias' => 'logic_test', 'streams' => [
        ['id' => $id['A'], 'name' => 'A', 'type' => 'intercepting', 'filters' => $two],
        ['id' => $id['B'], 'name' => 'B', 'type' => 'intercepting', 'filters' => $two],
        ['id' => $id['C'], 'name' => 'C', 'type' => 'intercepting', 'filters' => $two],
        ['id' => $id['D'], 'name' => 'D', 'type' => 'regular', 'filters' => $two, 'weight' => 55],
        // A new one in the same save.
        ['name' => 'E', 'type' => 'intercepting', 'filters' => $two],
    ]]);
    check('campaign re-saved', $code === 200, "HTTP $code " . substr($raw, 0, 160));
    check('the saved OR of a regular stream survives (it used to turn into AND)', $logicOf('D') === 'or', $logicOf('D'));
    check('the weight sent in the same save is stored', (int) $pdo->query("SELECT weight FROM streams WHERE id = " . (int) $id['D'])->fetchColumn() === 55);
    check('the explicit AND of an intercepting stream survives', $logicOf('C') === 'and', $logicOf('C'));
    check('the saved OR of an intercepting stream survives', $logicOf('A') === 'or', $logicOf('A'));
    check('a stream switched to intercepting without the field keeps its saved logic', $logicOf('B') === 'and', $logicOf('B'));
    check('a new intercepting stream in the same save → or', $logicOf('E') === 'or', $logicOf('E'));

    echo "\n== save_campaign: said explicitly ==\n";
    $id = $ids();
    [$code, $data, $raw] = $post('save_campaign', ['id' => $cid, 'name' => 'Logic test', 'alias' => 'logic_test', 'streams' => [
        ['id' => $id['A'], 'name' => 'A', 'type' => 'intercepting', 'filters' => $two, 'filters_logic' => 'and'],
        ['id' => $id['E'], 'name' => 'E', 'type' => 'intercepting', 'filters' => $two, 'filters_logic' => 'or'],
    ]]);
    check('campaign re-saved', $code === 200, "HTTP $code " . substr($raw, 0, 160));
    check('"and" said on the intercepting stream turns it to AND', $logicOf('A') === 'and', $logicOf('A'));
    check('"or" said keeps OR', $logicOf('E') === 'or', $logicOf('E'));
} catch (Throwable $e) {
    $failed++;
    echo "  FAIL: exception — " . $e->getMessage() . "\n";
} finally {
    $harness->stop();
}

echo "\n" . str_repeat('-', 60) . "\n";
echo "$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
