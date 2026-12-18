<?php
// Run: php tests/stats_cleanup_http_test.php
// Settings → Statistics cleanup, the two narrow tools, through the real
// router: an admin wipes one campaign and hand-picked conversions; a regular
// user is refused both. What exactly gets deleted is covered by
// tests/stats_cleanup_test.php.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/lib/http.php';
putenv('ORBITRA_CRON_SELF_HEAL=0');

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

try {
    $harness->start();
    $pdo = $harness->getPdo();
    foreach ([['sc_admin', 'admin'], ['sc_buyer', 'user']] as [$username, $role]) {
        $pdo->prepare('INSERT INTO users (username, password, role, is_active, permissions_json) VALUES (?, ?, ?, 1, ?)')
            ->execute([$username, password_hash('pass123', PASSWORD_DEFAULT), $role, '{}']);
    }
    $login = static function (string $username) use ($harness): array {
        $resp = $harness->postWithHeaders('/api.php?action=login', json_encode(['username' => $username, 'password' => 'pass123']), ['Content-Type: application/json']);
        preg_match('/ORBITRASESSID=([^;]+)/', $resp['headers']['Set-Cookie'] ?? '', $m);
        if (empty($m[1])) {
            throw new RuntimeException('Could not log in as ' . $username . ': ' . $resp['body']);
        }
        $body = json_decode($resp['body'], true);
        return ['cookie' => 'Cookie: ORBITRASESSID=' . $m[1], 'csrf' => (string) ($body['data']['csrf_token'] ?? '')];
    };
    $post = static fn (string $action, array $data, array $session): array => json_decode($harness->postWithHeaders('/api.php?action=' . $action, json_encode($data),
        [$session['cookie'], 'X-CSRF-TOKEN: ' . $session['csrf'], 'Content-Type: application/json'])['body'], true) ?? [];
    $count = static fn (string $sql): int => (int) $pdo->query($sql)->fetchColumn();

    $pdo->exec("INSERT INTO campaigns (id, name, alias, token, state, is_archived) VALUES (501, 'Live', 'sc-live', 'sc-tok-1', 'active', 0)");
    $pdo->exec("INSERT INTO campaigns (id, name, alias, token, state, is_archived) VALUES (502, 'Other', 'sc-other', 'sc-tok-2', 'active', 0)");
    $recent = gmdate('Y-m-d H:i:s', time() - 1800);
    foreach ([['sc1', 501], ['sc2', 502], ['sc3', 502]] as [$id, $camp]) {
        $pdo->exec("INSERT INTO clicks (id, campaign_id, ip, created_at) VALUES ('{$id}', {$camp}, '203.0.113.9', '{$recent}')");
        $pdo->exec("INSERT INTO conversions (click_id, tid, status, payout, created_at) VALUES ('{$id}', 'x', 'lead', 3, '{$recent}')");
    }

    $admin = $login('sc_admin');
    $buyer = $login('sc_buyer');

    $r = $post('cleanup_campaign_stats', ['campaign_id' => 501, 'hours' => 24], $buyer);
    check(($r['status'] ?? '') === 'error' && $count('SELECT COUNT(*) FROM clicks WHERE campaign_id = 501') === 1, 'buyer: campaign cleanup refused');
    $convId = (int) $pdo->query("SELECT id FROM conversions WHERE click_id = 'sc2'")->fetchColumn();
    $r = $post('cleanup_delete_conversions', ['ids' => [$convId]], $buyer);
    check(($r['status'] ?? '') === 'error' && $count('SELECT COUNT(*) FROM conversions') === 3, 'buyer: conversion delete refused');

    $r = $post('cleanup_campaign_stats', ['campaign_id' => 501, 'hours' => 5], $admin);
    check(($r['status'] ?? '') === 'error', 'admin: a period outside the list is refused');
    $r = $post('cleanup_campaign_stats', ['campaign_id' => 999, 'hours' => 24], $admin);
    check(($r['status'] ?? '') === 'error', 'admin: an unknown campaign is refused');

    $r = $post('cleanup_campaign_stats', ['campaign_id' => 501, 'hours' => 24], $admin);
    check(($r['status'] ?? '') === 'success' && ($r['data']['clicks'] ?? null) === 1 && ($r['data']['conversions'] ?? null) === 1, 'admin: campaign cleanup reports one click and one conversion');
    check($count('SELECT COUNT(*) FROM clicks') === 2 && $count('SELECT COUNT(*) FROM conversions') === 2, 'admin: only campaign 501 emptied');

    $r = $post('cleanup_delete_conversions', ['ids' => [$convId]], $admin);
    check(($r['status'] ?? '') === 'success' && ($r['data']['conversions'] ?? null) === 1, 'admin: picked conversion deleted');
    check($count("SELECT COUNT(*) FROM conversions WHERE click_id = 'sc2'") === 0 && $count("SELECT COUNT(*) FROM clicks WHERE id = 'sc2'") === 1, 'admin: its click kept');
    check($count("SELECT COUNT(*) FROM audit_logs WHERE action = 'DELETE_CONVERSIONS'") === 1
        && $count("SELECT COUNT(*) FROM audit_logs WHERE action = 'CLEAR_STATS' AND resource = 'Campaign' AND resource_id = 501") === 1, 'both actions are in the audit log');
} finally {
    $harness->stop();
}

echo $failures === 0 ? "\nAll checks passed.\n" : "\n{$failures} check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
