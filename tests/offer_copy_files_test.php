<?php
// tests/offer_copy_files_test.php
//
// copy_offer clones a local offer's files (offers/<id>/, nested dirs
// included) along with the row, and keeps the columns the old fixed INSERT
// dropped (country_values). Run: php tests/offer_copy_files_test.php

$repoRoot = dirname(__DIR__);
require_once $repoRoot . '/tests/lib/http.php';

$failures = [];
$checks = 0;
$check = static function (string $name, $expected, $actual) use (&$failures, &$checks) {
    $checks++;
    if ($expected !== $actual) {
        $failures[] = "$name: expected " . var_export($expected, true) . ', got ' . var_export($actual, true);
    }
};

$harness = new OrbitraTestHarness($repoRoot);
$harness->useProductionRouter();
$harness->start();
$offersRoot = ($harness->getWorkingDir() ?? $repoRoot) . '/offers';
$made = [];

try {
    $pdo = $harness->getPdo();
    try { $pdo->exec('DELETE FROM rate_limits'); } catch (\Throwable $e) {}
    $pdo->prepare("INSERT INTO users (username, password, role, is_active, permissions_json) VALUES (?, ?, 'admin', 1, '{}')")
        ->execute(['copy_admin', password_hash('pass123', PASSWORD_DEFAULT)]);
    $resp = $harness->postWithHeaders('/api.php?action=login',
        json_encode(['username' => 'copy_admin', 'password' => 'pass123']), ['Content-Type: application/json']);
    $body = json_decode($resp['body'], true);
    preg_match('/ORBITRASESSID=([^;]+)/', $resp['headers']['Set-Cookie'] ?? '', $m);
    $headers = ['Cookie: ORBITRASESSID=' . ($m[1] ?? ''), 'X-CSRF-TOKEN: ' . ($body['data']['csrf_token'] ?? ''), 'Content-Type: application/json'];

    $pdo->prepare("INSERT INTO offers (name, url, is_local, state, country_values) VALUES (?, '', 1, 'active', ?)")
        ->execute(['Local offer to copy', '{"UA":1}']);
    $srcId = (int) $pdo->lastInsertId();
    $srcDir = $offersRoot . '/' . $srcId;
    $made[] = $srcDir;
    @mkdir($srcDir . '/assets/img', 0775, true);
    file_put_contents($srcDir . '/index.html', '<html>pixel 123</html>');
    file_put_contents($srcDir . '/assets/img/a.png', 'PNG');

    $r = $harness->postWithHeaders('/api.php?action=copy_offer', json_encode(['id' => $srcId]), $headers);
    $copy = json_decode($r['body'], true);
    $newId = (int) ($copy['id'] ?? 0);
    $dstDir = $offersRoot . '/' . $newId;
    $made[] = $dstDir;

    $check('copy succeeds', 'success', $copy['status'] ?? null);
    $check('files_copied reported', 2, $copy['files_copied'] ?? null);
    $check('index.html cloned', '<html>pixel 123</html>', @file_get_contents($dstDir . '/index.html'));
    $check('nested asset cloned', 'PNG', @file_get_contents($dstDir . '/assets/img/a.png'));
    $row = $pdo->query("SELECT is_local, country_values FROM offers WHERE id = $newId")->fetch(PDO::FETCH_ASSOC);
    $check('copy stays local', 1, (int) ($row['is_local'] ?? 0));
    $check('country_values copied', '{"UA":1}', $row['country_values'] ?? null);

    // Editing the copy leaves the original alone.
    file_put_contents($dstDir . '/index.html', '<html>pixel 456</html>');
    $check('original untouched', '<html>pixel 123</html>', file_get_contents($srcDir . '/index.html'));

    // A remote offer (no directory) copies without creating one.
    $pdo->exec("INSERT INTO offers (name, url, state) VALUES ('Remote offer', 'https://example.com', 'active')");
    $remoteId = (int) $pdo->lastInsertId();
    $rc = json_decode($harness->postWithHeaders('/api.php?action=copy_offer', json_encode(['id' => $remoteId]), $headers)['body'], true);
    $check('remote copy succeeds', 'success', $rc['status'] ?? null);
    $check('remote copy has no dir', false, is_dir($offersRoot . '/' . (int) ($rc['id'] ?? 0)));
} finally {
    $rm = static function (string $d) use (&$rm) {
        if (!is_dir($d)) return;
        foreach (scandir($d) as $e) {
            if ($e === '.' || $e === '..') continue;
            is_dir("$d/$e") ? $rm("$d/$e") : unlink("$d/$e");
        }
        rmdir($d);
    };
    foreach ($made as $d) $rm($d);
    $harness->stop();
}

echo "offer_copy_files_test: $checks checks, " . count($failures) . " failures\n";
foreach ($failures as $f) echo "  FAIL $f\n";
exit($failures ? 1 : 0);
