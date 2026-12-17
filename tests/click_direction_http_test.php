<?php
// Run: php tests/click_direction_http_test.php
//
// The "Direction" of real clicks, from the real router to the real API.
//
// A click sent to an offer uploaded to the tracker has no URL to show — the
// page is served at the campaign link itself — and the log, the dashboard and
// the click card all answered "-" for it. Same for a click whose stream holds
// several URLs of its own, and for a pixel impression, which no stream took.
// core/ClickDestination.php now names the place next to the URL it may or may
// not have (tests/click_destination_name_test.php covers the function); this
// is the same through index.php, pixel.gif and api.php.
//
// Never follows an external redirect.

require_once __DIR__ . '/lib/http.php';
// Inherited by the sandboxed server: nothing here may touch the developer's crontab.
putenv('ORBITRA_CRON_SELF_HEAL=0');
require_once __DIR__ . '/../core/ClickDestination.php';

$failures = 0;
$checks = 0;
$assert = static function ($expected, $actual, string $label) use (&$failures, &$checks): void {
    $checks++;
    if ($expected !== $actual) {
        $failures++;
        fwrite(STDERR, "FAIL: {$label}\n  expected: " . var_export($expected, true)
            . "\n  actual:   " . var_export($actual, true) . "\n");
    }
};

$harness = new OrbitraTestHarness(dirname(__DIR__));
$harness->useProductionRouter();

try {
    $harness->start();
    $pdo = $harness->getPdo();
    // The harness skips migrations: the click columns the router writes.
    foreach (['is_safe_page' => 'INTEGER DEFAULT 0', 'is_bot' => 'INTEGER DEFAULT 0', 'is_proxy' => 'INTEGER DEFAULT 0',
              'landing_id' => 'INTEGER', 'campaign_id' => 'INTEGER', 'domain' => 'TEXT', 'direct_offer' => 'INTEGER DEFAULT 0'] as $col => $def) {
        try {
            $pdo->exec("ALTER TABLE clicks ADD COLUMN $col $def");
        } catch (PDOException $e) {
            // Column already present.
        }
    }
    $pdo->exec("INSERT OR REPLACE INTO settings (key, value) VALUES ('stats_enabled', '1'), ('ignore_prefetch', '0')");
    $harness->setPostbackKey('testkey42');
    $pdo->prepare('INSERT INTO users (username, password, role, is_active, permissions_json) VALUES (?, ?, ?, 1, ?)')
        ->execute(['dir_admin', password_hash('pass123', PASSWORD_DEFAULT), 'admin', json_encode(new stdClass())]);

    $workingDir = dirname($pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file']);
    $seed = static function (string $alias, string $streamName, string $schemaType, array $custom, string $payload = '') use ($pdo): array {
        $campaignId = random_int(10000, 99999);
        $pdo->prepare("INSERT INTO campaigns (id, name, alias, token, state, rotation_type, is_archived) VALUES (?, ?, ?, ?, 'active', 'position', 0)")
            ->execute([$campaignId, 'Direction ' . $alias, $alias, 'tok_' . $alias]);
        $pdo->prepare("INSERT INTO streams (campaign_id, name, type, schema_type, schema_custom_json, action_payload, is_active, collect_clicks, position)
            VALUES (?, ?, 'regular', ?, ?, ?, 1, 1, 1)")
            ->execute([$campaignId, $streamName, $schemaType, json_encode($custom), $payload]);
        return [$campaignId, (int) $pdo->lastInsertId()];
    };
    // A unique visitor per request: no debounce, no uniqueness. Redirects are
    // not followed: the offer hosts do not exist, and the 302 is the answer.
    $visit = static function (string $path, string $userAgent, int $n) use ($harness): array {
        $ctx = stream_context_create(['http' => [
            'timeout' => 8,
            'ignore_errors' => true,
            'follow_location' => 0,
            'header' => implode("\r\n", ['User-Agent: ' . $userAgent, 'X-Forwarded-For: 203.0.113.' . $n, 'Accept-Language: es-GT,es;q=0.9']),
        ]]);
        $body = @file_get_contents($harness->getBaseUrl() . '/' . ltrim($path, '/'), false, $ctx);
        if ($body === false) {
            throw new RuntimeException('Local test server did not answer ' . $path);
        }
        $lines = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?: []) : ($http_response_header ?? []);
        $code = 0;
        $location = '';
        foreach ($lines as $line) {
            if (preg_match('#^HTTP/\d\.\d (\d{3})#', $line, $match)) {
                $code = (int) $match[1];
            } elseif (stripos($line, 'Location:') === 0) {
                $location = trim(substr($line, 9));
            }
        }
        return ['code' => $code, 'body' => $body, 'location' => $location];
    };
    $latestClick = static function (int $campaignId) use ($pdo): string {
        $stmt = $pdo->prepare('SELECT id FROM clicks WHERE campaign_id = ? ORDER BY rowid DESC LIMIT 1');
        $stmt->execute([$campaignId]);
        $id = $stmt->fetchColumn();
        $stmt->closeCursor();
        if ($id === false) {
            throw new RuntimeException("No click recorded for campaign $campaignId");
        }
        return (string) $id;
    };
    $destination = static function (string $clickId) use ($pdo): array {
        return orbitraClickDestinations($pdo, [$clickId])[$clickId] ?? [];
    };
    $browserUa = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/130.0.0.0 Mobile Safari/537.36';
    $botUa = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

    // ===== An offer uploaded to the tracker =====
    $localOfferId = random_int(10000, 99999);
    $pdo->prepare("INSERT INTO offers (id, name, url, is_local, state, is_archived) VALUES (?, ?, '', 1, 'active', 0)")
        ->execute([$localOfferId, 'Winner PWA (upload)']);
    $offerDir = $workingDir . '/offers/' . $localOfferId;
    @mkdir($offerDir, 0755, true);
    file_put_contents($offerDir . '/index.html', '<!DOCTYPE html><html><body>Order form</body></html>');

    // --- Money page: the local offer is where the visitor went -----------------
    [$campaignId, $streamId] = $seed('dirmoney', 'Основной поток', 'redirect', ['offers' => [['id' => $localOfferId, 'weight' => 100]]]);
    $resp = $visit('/dirmoney', $browserUa, 1);
    $assert(200, $resp['code'], 'Local offer money page: answered 200');
    $assert(true, strpos($resp['body'], 'Order form') !== false, 'Local offer money page: the uploaded page is served');
    $d = $destination($latestClick($campaignId));
    $assert('offer', $d['kind'] ?? null, 'Money page local offer → the offer, not "-"');
    $assert('Winner PWA (upload)', $d['name'] ?? null, 'Money page local offer → named');
    $assert(['url' => '', 'local' => true, 'id' => $localOfferId], ['url' => $d['url'] ?? null, 'local' => $d['local'] ?? null, 'id' => $d['id'] ?? null], 'Money page local offer → no URL, flagged local, the offer id');
    $moneyClick = $latestClick($campaignId);

    // --- The same offer as the cloak's white page: still "Safe page", never the money offer ---
    [$campaignId, $streamId] = $seed('dirwhite', 'Cloak', 'cloak', [
        'detect_datacenter' => false, 'detect_vpn' => false, 'detect_bots' => false, 'detect_ua' => true, 'sensitivity' => 'high',
        'safe_mode' => 'offer', 'safe_offer_id' => $localOfferId,
        'offers' => [['id' => $localOfferId, 'weight' => 100]],
    ]);
    $resp = $visit('/dirwhite', $botUa, 2);
    $assert(true, strpos($resp['body'], 'Order form') !== false, 'White page local offer: the uploaded page is served');
    $d = $destination($latestClick($campaignId));
    $assert('safe_page', $d['kind'] ?? null, 'A local offer picked as the white page → safe page');
    $assert('Winner PWA (upload)', $d['name'] ?? null, '…and the white page is named');
    $whiteClick = $latestClick($campaignId);

    // ===== A stream with several URLs of its own =====
    [$campaignId, $streamId] = $seed('dirrotating', 'Основной поток', 'redirect', ['offers' => [['url' => 'https://a.example/', 'weight' => 50], ['url' => 'https://b.example/', 'weight' => 50]]]);
    $resp = $visit('/dirrotating', $browserUa, 3);
    $assert(302, $resp['code'], 'Rotating URLs: redirected');
    $assert(true, in_array($resp['location'], ['https://a.example/', 'https://b.example/'], true), 'Rotating URLs: to one of the stream\'s own URLs');
    $d = $destination($latestClick($campaignId));
    $assert(['stream', 'Основной поток', ''], [$d['kind'] ?? null, $d['name'] ?? null, $d['url'] ?? null], 'Several rotating URLs → the stream, no URL guessed');
    $rotatingClick = $latestClick($campaignId);

    // ===== A pixel impression on an outside site: no stream, nothing sent =====
    $resp = $visit('/pixel.gif?campaign_id=' . $campaignId, $browserUa, 4);
    $assert(200, $resp['code'], 'Pixel impression: answered 200');
    $pixelClick = $latestClick($campaignId);
    $assert(true, $pixelClick !== $rotatingClick, 'Pixel impression: its own click row');
    $d = $destination($pixelClick);
    $assert('none', $d['kind'] ?? null, 'Pixel impression → none');

    // ===== The same through the API the panel reads =====
    $resp = $harness->postWithHeaders('/api.php?action=login', json_encode(['username' => 'dir_admin', 'password' => 'pass123']), ['Content-Type: application/json']);
    preg_match('/ORBITRASESSID=([^;]+)/', $resp['headers']['Set-Cookie'] ?? '', $m);
    if (empty($m[1])) {
        throw new RuntimeException('Could not log in: ' . $resp['body']);
    }
    $cookie = 'Cookie: ORBITRASESSID=' . $m[1];

    $logs = json_decode($harness->getWithHeaders('/api.php?action=logs&type=traffic&dashboard=true', [$cookie])['body'], true);
    $assert('success', $logs['status'] ?? null, 'action=logs: answered');
    $byId = [];
    foreach ($logs['data'] ?? [] as $row) {
        $byId[(string) $row['id']] = $row['destination'] ?? null;
    }
    $logMoney = $byId[$moneyClick] ?? [];
    $assert(['offer', 'Winner PWA (upload)', '', true], [$logMoney['kind'] ?? null, $logMoney['name'] ?? null, $logMoney['url'] ?? null, $logMoney['local'] ?? null], 'action=logs: the local offer click is the named offer');
    $assert('safe_page', $byId[$whiteClick]['kind'] ?? null, 'action=logs: the white page is the safe page');
    $assert('stream', $byId[$rotatingClick]['kind'] ?? null, 'action=logs: several URLs → the stream');
    $assert(['none', ''], [$byId[$pixelClick]['kind'] ?? null, $byId[$pixelClick]['name'] ?? null], 'action=logs: the pixel impression is none');

    $card = json_decode($harness->getWithHeaders('/api.php?action=click_details&id=' . urlencode($moneyClick), [$cookie])['body'], true);
    $md = $card['data']['destination'] ?? [];
    $assert(['offer', 'Winner PWA (upload)', '', true], [$md['kind'] ?? null, $md['name'] ?? null, $md['url'] ?? null, $md['local'] ?? null], 'action=click_details: the local offer is named on the click card');

    $campaignLogs = json_decode($harness->getWithHeaders('/api.php?action=campaign_logs&campaign_id=' . $campaignId, [$cookie])['body'], true);
    $campaignById = [];
    foreach ($campaignLogs['data'] ?? [] as $row) {
        $campaignById[(string) $row['id']] = $row['destination'] ?? null;
    }
    $assert('stream', $campaignById[$rotatingClick]['kind'] ?? null, 'action=campaign_logs: the campaign click log carries the stream');
    $assert('none', $campaignById[$pixelClick]['kind'] ?? null, 'action=campaign_logs: …and the pixel impression');

    echo $checks . " checks, $failures failed\n";
} finally {
    $harness->stop();
}
exit($failures === 0 ? 0 : 1);
