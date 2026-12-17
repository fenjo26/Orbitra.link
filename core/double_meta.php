<?php
/**
 * Double meta refresh: the visitor reaches the destination through two meta
 * refresh pages, the second one served by the tracker itself under /?_dm=…
 *
 * What it is for: the destination (an offer, an affiliate network, a landing on
 * another domain) should not learn where the visitor came from — the ad source,
 * the placement, a landing page. A plain 302 passes the original referrer
 * through; a single meta refresh leaves the tracker page as the referrer. Both
 * pages here also carry Referrer-Policy: no-referrer, so a modern browser sends
 * no referrer at all, and an old one that ignores the policy shows only the
 * tracker's own hop page.
 *
 * The hop URL carries the destination, so it is signed and short-lived:
 * without the signature /?_dm= would be an open redirect on every tracking
 * domain, the first thing ad moderation and link scanners flag. No signing key
 * → no hop: the visitor gets a single no-referrer meta refresh instead of a
 * forgeable token.
 */

const ORBITRA_DOUBLE_META_TTL = 300;

/** Signing key, or '' when the tracker has none (then no hop is issued). */
function orbitraDoubleMetaSecret(?PDO $pdo): string
{
    if (!$pdo) {
        return '';
    }
    try {
        $key = $pdo->query("SELECT value FROM settings WHERE key = 'postback_key' LIMIT 1")->fetchColumn();
    } catch (\Throwable $e) {
        return '';
    }
    return is_string($key) ? $key : '';
}

function orbitraDoubleMetaIssue(string $url, string $secret, ?int $now = null): string
{
    $payload = rtrim(strtr(base64_encode(json_encode(
        ['u' => $url, 'e' => ($now ?? time()) + ORBITRA_DOUBLE_META_TTL],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    )), '+/', '-_'), '=');
    return $payload . '.' . substr(hash_hmac('sha256', 'dm|' . $payload, $secret), 0, 32);
}

/** @return string|null the destination, or null when the token is forged, malformed or expired */
function orbitraDoubleMetaVerify(string $token, string $secret, ?int $now = null): ?string
{
    if ($secret === '' || preg_match('/^([A-Za-z0-9_-]+)\.([a-f0-9]{32})$/', $token, $m) !== 1) {
        return null;
    }
    if (!hash_equals(substr(hash_hmac('sha256', 'dm|' . $m[1], $secret), 0, 32), $m[2])) {
        return null;
    }
    $json = base64_decode(strtr($m[1], '-_', '+/') . str_repeat('=', (4 - strlen($m[1]) % 4) % 4), true);
    $data = $json === false ? null : json_decode($json, true);
    if (!is_array($data) || !isset($data['u'], $data['e']) || !is_string($data['u']) || (int) $data['e'] < ($now ?? time())) {
        return null;
    }
    // Only web destinations: the token is signed by us, but a stray
    // javascript: or data: URL must never become a navigation target.
    if (preg_match('#^(https?:)?//#i', $data['u']) !== 1 && preg_match('#^/(?!/)#', $data['u']) !== 1) {
        return null;
    }
    return $data['u'];
}

/** A no-referrer meta refresh page to $url. */
function orbitraDoubleMetaPage(string $url): string
{
    $esc = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
    return '<!DOCTYPE html><html><head><meta charset="utf-8">'
        . '<meta name="robots" content="noindex,nofollow">'
        . '<meta name="referrer" content="no-referrer">'
        . '<meta http-equiv="refresh" content="0;url=' . $esc . '">'
        . '<title></title></head><body></body></html>';
}

/** First hop: send the visitor to the tracker's signed /?_dm= page. */
function orbitraDoubleMetaSend(?PDO $pdo, string $url): void
{
    $secret = orbitraDoubleMetaSecret($pdo);
    $next = $secret === '' ? $url : '/?_dm=' . orbitraDoubleMetaIssue($url, $secret);
    header('Content-Type: text/html; charset=utf-8');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
    echo orbitraDoubleMetaPage($next);
}

/** Second hop (/?_dm=…): verify and refresh on to the destination. */
function orbitraDoubleMetaHop(?PDO $pdo, string $token): void
{
    $url = orbitraDoubleMetaVerify($token, orbitraDoubleMetaSecret($pdo));
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    if ($url === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Not found';
        return;
    }
    header('Content-Type: text/html; charset=utf-8');
    header('Referrer-Policy: no-referrer');
    echo orbitraDoubleMetaPage($url);
}
