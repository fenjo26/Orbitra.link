<?php
/**
 * The proxy server-side events of a pixel go through: pixel_profiles.proxy_url
 * (Pixel Vault) and its copy on each campaign, campaign_pixels.proxy_url, which
 * is what postback.php delivers with. An empty campaign value means "the
 * profile's proxy"; a campaign may carry its own instead.
 */

/**
 * One canonical scheme://user:pass@host:port, from that form, host:port or the
 * host:port:user:pass providers export. '' stays '' (no proxy); null = not a
 * proxy address. Refused rather than stored: the senders skip a proxy they
 * cannot parse, and the event would leave from the server's own IP.
 */
function orbitraPixelProxyNormalize(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (strlen($raw) > 1000 || preg_match('/[\x00-\x20\x7f]/', $raw)) {
        return null;
    }
    $scheme = 'http';
    if (preg_match('~^([a-z][a-z0-9+.-]*)://~i', $raw, $m)) {
        $scheme = strtolower($m[1]);
        $raw = substr($raw, strlen($m[0]));
    }
    if (!in_array($scheme, ['http', 'https', 'socks5', 'socks5h', 'socks4'], true)) {
        return null;
    }
    $raw = rtrim($raw, '/');
    $user = $pass = null;
    // The last @: provider passwords contain unencoded ones.
    $at = strrpos($raw, '@');
    if ($at !== false) {
        [$user, $pass] = array_pad(explode(':', substr($raw, 0, $at), 2), 2, '');
        $raw = substr($raw, $at + 1);
    } elseif (preg_match('~^([A-Za-z0-9.\-]+:\d{1,5}):([^:]+):(.+)$~', $raw, $m)) {
        [, $raw, $user, $pass] = $m;
    }
    if ($user === '' || !preg_match('~^([A-Za-z0-9.\-_]+|\[[0-9A-Fa-f:.]+\]):(\d{1,5})$~', $raw, $m)
        || (int) $m[2] < 1 || (int) $m[2] > 65535) {
        return null;
    }
    $auth = $user === null ? '' : rawurlencode(rawurldecode($user)) . ':' . rawurlencode(rawurldecode((string) $pass)) . '@';
    return $scheme . '://' . $auth . $m[1] . ':' . (int) $m[2];
}

/** The address without its login and password, for lists, test results and journals. */
function orbitraPixelProxyMask(string $proxy): string
{
    $proxy = trim($proxy);
    if ($proxy === '') {
        return '';
    }
    $url = orbitraPixelProxyNormalize($proxy);
    if ($url === null) {
        return '***'; // not parseable: no telling which part is the password
    }
    return (string) preg_replace('~^([a-z0-9+.-]+://)[^@]*@~', '$1***@', $url);
}

/** Whose proxy a campaign's pixel uses: 'profile', 'campaign' (its own) or 'none'. */
function orbitraPixelProxySource(string $campaignProxy, string $profileProxy): string
{
    if (trim($campaignProxy) === '') {
        return 'none';
    }
    $canonical = static fn(string $p): string => orbitraPixelProxyNormalize($p) ?? trim($p);
    return $canonical($campaignProxy) === $canonical($profileProxy) ? 'profile' : 'campaign';
}

/**
 * Proxy a campaign keeps when its Vault profile is edited or replaced: its own
 * stays, one inherited from the profile (or none) follows the profile.
 */
function orbitraPixelProxyAfterSync(string $campaignProxy, string $oldProfileProxy, string $newProfileProxy): string
{
    $campaignProxy = trim($campaignProxy);
    $canonical = static fn(string $p): string => orbitraPixelProxyNormalize($p) ?? trim($p);
    return $campaignProxy === '' || $canonical($campaignProxy) === $canonical($oldProfileProxy)
        ? trim($newProfileProxy)
        : $campaignProxy;
}
