<?php
// Run: php tests/click_request_url_test.php
//
// A click keeps the full address the visitor opened on the tracker
// (parameters.request_url). The domain column holds only the host, and a
// catch-all domain (index_campaign_id + catch_404) sends every unique path to
// one campaign, so the path used to be lost. Also checked: the plain alias
// link, the query string, a visitor's own ?request_url= not overriding the
// tracker's value, and the {request_url} macro in the offer URL.
//
// Never follows an external redirect.

require_once __DIR__ . '/lib/http.php';
putenv('ORBITRA_CRON_SELF_HEAL=0');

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
    foreach (['is_safe_page' => 'INTEGER DEFAULT 0', 'is_bot' => 'INTEGER DEFAULT 0', 'is_proxy' => 'INTEGER DEFAULT 0',
              'landing_id' => 'INTEGER', 'campaign_id' => 'INTEGER', 'domain' => 'TEXT', 'direct_offer' => 'INTEGER DEFAULT 0'] as $col => $def) {
        try {
            $pdo->exec("ALTER TABLE clicks ADD COLUMN $col $def");
        } catch (PDOException $e) {
            // Column already present.
        }
    }
    $pdo->exec("INSERT OR REPLACE INTO settings (key, value) VALUES ('stats_enabled', '1'), ('ignore_prefetch', '0'), ('postback_key', 'testkey77')");

    $pdo->prepare("INSERT INTO campaigns (id, name, alias, token, state, rotation_type, is_archived) VALUES (77, 'Req URL', 'requrl', 'tok77', 'active', 'position', 0)")
        ->execute();
    $pdo->prepare("INSERT INTO streams (campaign_id, name, type, schema_type, schema_custom_json, is_active, collect_clicks, position)
        VALUES (77, 'Main', 'regular', 'redirect', ?, 1, 1, 1)")
        ->execute([json_encode(['offers' => [['url' => 'https://offer.example/?from={request_url}', 'weight' => 100]]])]);
    $pdo->exec("INSERT INTO domains (name, index_campaign_id, catch_404, is_noindex, status) VALUES ('127.0.0.1', 77, 1, 0, 'OK')");

    $n = 0;
    $visit = static function (string $path) use ($harness, &$n): string {
        $n++;
        $ctx = stream_context_create(['http' => [
            'timeout' => 8,
            'ignore_errors' => true,
            'follow_location' => 0,
            'header' => implode("\r\n", [
                'User-Agent: Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36',
                'X-Forwarded-For: 198.51.100.' . $n,
            ]),
        ]]);
        @file_get_contents($harness->getBaseUrl() . $path, false, $ctx);
        $lines = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?: []) : ($http_response_header ?? []);
        foreach ($lines as $line) {
            if (stripos($line, 'Location:') === 0) {
                return trim(substr($line, 9));
            }
        }
        return '';
    };
    $lastParams = static function () use ($pdo): array {
        $json = $pdo->query('SELECT parameters_json FROM clicks WHERE campaign_id = 77 ORDER BY rowid DESC LIMIT 1')->fetchColumn();
        return json_decode((string) $json, true) ?: [];
    };
    $hostBase = 'http://' . parse_url($harness->getBaseUrl(), PHP_URL_HOST) . ':' . parse_url($harness->getBaseUrl(), PHP_URL_PORT);

    // A unique path on a catch-all domain: the path is what the user needs.
    $location = $visit('/promo-fr-8812');
    $assert($hostBase . '/promo-fr-8812', $lastParams()['request_url'] ?? null, 'Catch-all domain: the unique path is kept');
    $assert('https://offer.example/?from=' . urlencode($hostBase . '/promo-fr-8812'), $location, '{request_url} macro in the offer URL');

    // The plain alias link, with a query string.
    $visit('/requrl?utm_source=x&sub_id_1=abc');
    $assert($hostBase . '/requrl?utm_source=x&sub_id_1=abc', $lastParams()['request_url'] ?? null, 'Alias link: path and query kept');

    // A visitor cannot plant their own value.
    $visit('/promo-2?request_url=https%3A%2F%2Fevil.example%2F');
    $assert($hostBase . '/promo-2?request_url=https%3A%2F%2Fevil.example%2F', $lastParams()['request_url'] ?? null, 'Query ?request_url= does not override the tracker value');
} finally {
    $harness->stop();
}

echo $failures === 0 ? "OK — {$checks} checks\n" : "FAILED — {$failures} of {$checks}\n";
exit($failures === 0 ? 0 : 1);
