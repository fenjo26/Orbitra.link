<?php
// Double meta refresh (core/double_meta.php): the /?_dm= hop must never be an
// open redirect, and both pages must strip the referrer.
//
//     php tests/double_meta_test.php

require_once __DIR__ . '/../core/double_meta.php';

$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $failed += $ok ? 0 : 1;
};

$url = 'https://offer.example/go?cid=abc&sub=1&q=привет';
$secret = 'k3y';
$now = 1_800_000_000;

$token = orbitraDoubleMetaIssue($url, $secret, $now);
$check('round trip', orbitraDoubleMetaVerify($token, $secret, $now) === $url);
$check('still valid inside the TTL', orbitraDoubleMetaVerify($token, $secret, $now + ORBITRA_DOUBLE_META_TTL) === $url);
$check('expired after the TTL', orbitraDoubleMetaVerify($token, $secret, $now + ORBITRA_DOUBLE_META_TTL + 1) === null);
$check('another key rejects it', orbitraDoubleMetaVerify($token, 'other', $now) === null);
$check('no key rejects everything', orbitraDoubleMetaVerify($token, '', $now) === null);

[$payload, $sig] = explode('.', $token, 2);
$forged = rtrim(strtr(base64_encode(json_encode(['u' => 'https://evil.example/', 'e' => $now + 100])), '+/', '-_'), '=');
$check('swapped payload rejected', orbitraDoubleMetaVerify($forged . '.' . $sig, $secret, $now) === null);
$check('garbage rejected', orbitraDoubleMetaVerify('not-a-token', $secret, $now) === null);

$js = orbitraDoubleMetaIssue('javascript:alert(1)', $secret, $now);
$check('javascript: destination refused even when signed', orbitraDoubleMetaVerify($js, $secret, $now) === null);
$rel = orbitraDoubleMetaIssue('/lp/offer?x=1', $secret, $now);
$check('same-host path allowed', orbitraDoubleMetaVerify($rel, $secret, $now) === '/lp/offer?x=1');
$proto = orbitraDoubleMetaIssue('//offer.example/x', $secret, $now);
$check('protocol-relative allowed', orbitraDoubleMetaVerify($proto, $secret, $now) === '//offer.example/x');

$page = orbitraDoubleMetaPage('https://a.example/?x=1&y="2"');
$check('page has no-referrer meta', str_contains($page, '<meta name="referrer" content="no-referrer">'));
$check('page escapes the URL', str_contains($page, 'url=https://a.example/?x=1&amp;y=&quot;2&quot;'), $page);

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT)");
$check('no postback_key → no secret', orbitraDoubleMetaSecret($pdo) === '');
$pdo->exec("INSERT INTO settings (key, value) VALUES ('postback_key', 'abc')");
$check('postback_key is the secret', orbitraDoubleMetaSecret($pdo) === 'abc');
$check('no pdo → no secret', orbitraDoubleMetaSecret(null) === '');

echo $failed === 0 ? "\nALL PASSED\n" : "\n$failed FAILED\n";
exit($failed === 0 ? 0 : 1);
