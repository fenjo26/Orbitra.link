<?php
/**
 * Profile clock format (migration 98): '24h' by default, '12h' stored on
 * save, unknown values ignored, and the login response carries it so the
 * panel can format every timestamp without another request.
 *
 * Usage: php tests/profile_time_format_test.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/lib/http.php';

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
try {
    $pdo = $harness->getPdo();
    $pdo->prepare("INSERT INTO users (username, password, role, is_active, timezone) VALUES ('tf_user', ?, 'admin', 1, 'UTC')")
        ->execute([password_hash('pass123', PASSWORD_DEFAULT)]);

    $login = static function () use ($harness) {
        try { $harness->getPdo()->exec('DELETE FROM rate_limits'); } catch (\Throwable $e) {}
        $resp = $harness->postWithHeaders('/api.php?action=login', json_encode(['username' => 'tf_user', 'password' => 'pass123']), ['Content-Type: application/json']);
        $body = json_decode($resp['body'], true);
        preg_match('/ORBITRASESSID=([^;]+)/', $resp['headers']['Set-Cookie'] ?? '', $m);
        return [['Cookie' => 'ORBITRASESSID=' . ($m[1] ?? ''), 'X-CSRF-TOKEN' => $body['data']['csrf_token'] ?? ''], $body];
    };
    $get = static function (array $ctx) use ($harness) {
        $r = $harness->getWithHeaders('/api.php?action=profile_settings', ['Cookie: ' . $ctx['Cookie']]);
        return json_decode($r['body'], true) ?: [];
    };
    $post = static function (array $ctx, array $payload) use ($harness) {
        $r = $harness->postWithHeaders('/api.php?action=profile_settings', json_encode($payload),
            ['Cookie: ' . $ctx['Cookie'], 'X-CSRF-TOKEN: ' . $ctx['X-CSRF-TOKEN'], 'Content-Type: application/json']);
        return json_decode($r['body'], true) ?: [];
    };

    [$ctx, $loginBody] = $login();
    check(($loginBody['data']['time_format'] ?? null) === '24h', 'login response carries time_format, 24h by default');
    check(($get($ctx)['data']['time_format'] ?? null) === '24h', 'profile reads 24h by default');

    $r = $post($ctx, ['language' => 'en', 'timezone' => 'UTC', 'first_day_of_week' => 1, 'time_format' => '12h']);
    check(($r['status'] ?? null) === 'success', 'profile saves 12h');
    check(($get($ctx)['data']['time_format'] ?? null) === '12h', 'profile reads 12h back');

    $post($ctx, ['language' => 'en', 'timezone' => 'UTC', 'first_day_of_week' => 1, 'time_format' => 'bogus']);
    check(($get($ctx)['data']['time_format'] ?? null) === '12h', 'an unknown value keeps the stored format');

    $post($ctx, ['language' => 'en', 'timezone' => 'UTC', 'first_day_of_week' => 0]);
    check(($get($ctx)['data']['time_format'] ?? null) === '12h', 'a save without time_format keeps it');

    [, $loginBody] = $login();
    check(($loginBody['data']['time_format'] ?? null) === '12h', 'the next login carries 12h');
} catch (\Throwable $e) {
    check(false, 'unexpected exception: ' . $e->getMessage());
} finally {
    $harness->stop();
}

echo $failures === 0 ? "Profile time format tests passed\n" : "$failures check(s) FAILED\n";
exit($failures === 0 ? 0 : 1);
