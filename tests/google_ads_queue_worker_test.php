<?php
// Runs the real postback_queue_cron.php against scratch SQLite with DNS/cURL
// stubbed (tests/fixtures/postback_queue_transport.php): Google Ads upload rows
// are signed at send time from their auth_ref connection, classified by
// GoogleAdsConversions::evaluate(), and never leave a gclid or token behind.
//
//     php tests/google_ads_queue_worker_test.php

$repoRoot = dirname(__DIR__);
$failed = 0;
$check = static function (bool $condition, string $label) use (&$failed): void {
    echo ($condition ? '  ok  ' : 'FAIL  ') . $label . "\n";
    if (!$condition) {
        $failed++;
    }
};

$tmp = sys_get_temp_dir() . '/orbitra_google_queue_' . bin2hex(random_bytes(8));
foreach (['', '/core', '/aggregator_engines', '/var', '/var/locks'] as $dir) {
    mkdir($tmp . $dir, 0700);
}

try {
    copy($repoRoot . '/postback_queue_cron.php', $tmp . '/postback_queue_cron.php');
    copy($repoRoot . '/core/MetaCapiResponse.php', $tmp . '/core/MetaCapiResponse.php');
    copy($repoRoot . '/core/GoogleAdsConversions.php', $tmp . '/core/GoogleAdsConversions.php');
    copy($repoRoot . '/aggregator_engines/GoogleAdsEngine.php', $tmp . '/aggregator_engines/GoogleAdsEngine.php');
    copy(__DIR__ . '/fixtures/postback_queue_transport.php', $tmp . '/transport.php');
    file_put_contents($tmp . '/config.php', "<?php\ndate_default_timezone_set('UTC');\n"
        . '$pdo = new PDO("sqlite:" . __DIR__ . "/queue.sqlite", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);' . "\n");

    $pdo = new PDO('sqlite:' . $tmp . '/queue.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT, updated_at TEXT)");
    $pdo->exec("CREATE TABLE oauth_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, provider TEXT, access_token TEXT, expires_at TEXT)");
    $pdo->exec("CREATE TABLE aggregator_connections (id INTEGER PRIMARY KEY, name TEXT, engine TEXT, credentials_json TEXT)");
    $pdo->exec("CREATE TABLE s2s_postbacks_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT, conversion_id INTEGER, url TEXT, method TEXT,
        status TEXT, attempts INTEGER DEFAULT 0, next_retry_at TEXT, payload_json TEXT,
        content_type TEXT, proxy_url TEXT, headers_json TEXT, auth_ref TEXT, http_code INTEGER, status_code INTEGER,
        last_error TEXT, response TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT
    )");

    // A cached, unexpired access token: the worker must use it without a
    // token-endpoint round trip (the transport fixture would reject one).
    $refresh = 'fixture-refresh-token';
    $accessToken = 'ya29.fixture-access-token';
    $pdo->prepare("INSERT INTO aggregator_connections (id, name, engine, credentials_json) VALUES (1, 'Acc', 'google_ads', ?)")
        ->execute([json_encode(['customer_id' => '1234567890', 'login_customer_id' => '5550001111', 'refresh_token' => $refresh,
            'developer_token' => 'fixture-dev-token', 'client_id' => 'c', 'client_secret' => 's'])]);
    $pdo->prepare("INSERT INTO oauth_tokens (provider, access_token, expires_at) VALUES (?, ?, ?)")
        ->execute(['google_ads_' . substr(sha1($refresh), 0, 12), $accessToken, date('Y-m-d H:i:s', time() + 3000)]);

    $gclid = 'Cj0KCQiFixtureGclidMustStayPrivate';
    $failure = static fn(string $code): string => json_encode([
        'partialFailureError' => ['code' => 3, 'message' => 'Partial failure',
            'details' => [['errors' => [['errorCode' => ['conversionUploadError' => $code],
                'message' => 'reason', 'trigger' => ['stringValue' => $gclid]]]]]],
        'results' => [new stdClass()],
        'jobId' => '42',
    ]);
    $cases = [
        'accepted' => ['http' => 200, 'body' => json_encode(['results' => [['gclid' => $gclid]], 'jobId' => '7']), 'status' => 'delivered'],
        'duplicate' => ['http' => 200, 'body' => $failure('CLICK_CONVERSION_ALREADY_EXISTS'), 'status' => 'delivered'],
        'click-not-found' => ['http' => 200, 'body' => $failure('CLICK_NOT_FOUND'), 'status' => 'pending'],
        'expired' => ['http' => 200, 'body' => $failure('EXPIRED_EVENT'), 'status' => 'failed'],
        'unauthenticated' => ['http' => 401, 'body' => '{"error":{"code":401,"status":"UNAUTHENTICATED","message":"bad"}}', 'status' => 'pending'],
        'server-error' => ['http' => 500, 'body' => '<html>oops ' . $gclid . '</html>', 'status' => 'pending'],
    ];
    file_put_contents($tmp . '/transport_cases.json', json_encode($cases));

    $insert = $pdo->prepare("INSERT INTO s2s_postbacks_log
        (url, method, status, attempts, next_retry_at, payload_json, content_type, proxy_url, headers_json, auth_ref)
        VALUES (?, 'POST', 'pending', 0, datetime('now', '-1 minute'), ?, 'application/json', NULL, NULL, ?)");
    $body = json_encode(['conversions' => [['gclid' => $gclid, 'conversionAction' => 'customers/1234567890/conversionActions/111',
        'conversionDateTime' => '2026-12-01 10:00:00+00:00', 'orderId' => 'c1_lead']], 'partialFailure' => true, 'validateOnly' => false]);
    $ids = [];
    foreach (array_keys($cases) as $name) {
        $insert->execute(['https://googleads.googleapis.com/v26/customers/1234567890:uploadClickConversions?fixture=' . $name, $body, 'google_ads:1']);
        $ids[$name] = (int) $pdo->lastInsertId();
    }
    // A row whose connection was deleted: permanent failure without any HTTP call.
    $insert->execute(['https://googleads.googleapis.com/v26/customers/1234567890:uploadClickConversions?fixture=accepted', $body, 'google_ads:99']);
    $orphanId = (int) $pdo->lastInsertId();

    $disabled = 'gethostbyname,curl_init,curl_setopt,curl_exec,curl_getinfo,curl_error,curl_close';
    $proc = proc_open([PHP_BINARY, '-d', 'disable_functions=' . $disabled,
        '-d', 'auto_prepend_file=' . $tmp . '/transport.php', $tmp . '/postback_queue_cron.php'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $tmp);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    $check($code === 0 && !str_contains($out, 'postback_queue error:'), 'worker exits cleanly');

    $select = $pdo->prepare('SELECT * FROM s2s_postbacks_log WHERE id = ?');
    $stored = '';
    foreach ($cases as $name => $case) {
        $select->execute([$ids[$name]]);
        $row = $select->fetch(PDO::FETCH_ASSOC);
        $select->closeCursor();
        $check($row['status'] === $case['status'], "$name: status {$case['status']} (got {$row['status']}: {$row['last_error']})");
        $stored .= $row['response'] . $row['last_error'];
    }
    $select->execute([$ids['click-not-found']]);
    $cnf = $select->fetch(PDO::FETCH_ASSOC);
    $select->closeCursor();
    $check(str_contains((string) $cnf['last_error'], 'CLICK_NOT_FOUND'), 'retry reason names the Google error code');
    $check($cnf['next_retry_at'] > gmdate('Y-m-d H:i:s', time() + 45), 'retry waits out the backoff');

    $select->execute([$orphanId]);
    $orphan = $select->fetch(PDO::FETCH_ASSOC);
    $check($orphan['status'] === 'failed' && str_contains((string) $orphan['last_error'], 'deleted'), 'deleted connection fails permanently');

    $calls = array_map(static fn($line) => json_decode($line, true), file($tmp . '/transport_calls.jsonl', FILE_IGNORE_NEW_LINES));
    $check(count($calls) === count($cases), 'one upload per due row, none for the orphan');
    $headers = $calls[0]['headers'] ?? [];
    $check(in_array('Authorization: Bearer ' . $accessToken, $headers, true), 'request signed with the cached access token');
    $check(in_array('developer-token: fixture-dev-token', $headers, true), 'developer token sent');
    $check(in_array('login-customer-id: 5550001111', $headers, true), 'manager login-customer-id sent');
    $check(($calls[0]['body'] ?? null) === $body, 'body sent verbatim');

    foreach ([$gclid, $accessToken, 'fixture-dev-token'] as $secret) {
        $check(!str_contains($stored . $out, $secret), 'queue diagnostics and worker output do not expose ' . substr($secret, 0, 12) . '…');
    }
    $tokenRows = $pdo->query("SELECT COUNT(*) FROM s2s_postbacks_log WHERE headers_json IS NOT NULL")->fetchColumn();
    $check((int) $tokenRows === 0, 'no token persisted in the queue');
} finally {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($tmp);
}

echo $failed === 0 ? "\nALL TESTS PASSED\n" : "\n$failed TESTS FAILED\n";
exit($failed === 0 ? 0 : 1);
