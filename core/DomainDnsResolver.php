<?php
/**
 * DomainDnsResolver - Shared DNS resolution and state determination.
 *
 * Consolidates the DNS checking logic that was duplicated across three
 * api.php handlers (domains, check_domain_dns, force_check_all_dns).
 * Adds Cloudflare-aware detection to resolve ORB-004.
 */
require_once __DIR__ . '/CloudDetector.php';

/**
 * Resolve a domain's DNS state with Cloudflare awareness.
 *
 * @param PDO $pdo Database connection
 * @param array $domain Domain row (must include id, name, cloudflare_proxy, dns_status, dns_reason)
 * @param string $serverIp The tracker's origin server IP
 * @return array{status: string, reason: string, ip: string, cloudflare_proxy: int|null}
 *
 * Status values:
 * - 'active': Domain is reachable (direct or via Cloudflare)
 * - 'pending': DNS check failed or wrong IP
 *
 * Reason values:
 * - 'direct': Direct connection to origin IP
 * - 'cloudflare': Resolves to Cloudflare edge IP
 * - 'local': Localhost environment
 * - 'no_resolve': Domain does not resolve at all
 * - 'wrong_ip:<actual_ip>': Resolves to wrong IP
 */
function orbitraResolveDomainDnsState(PDO $pdo, array $domain, string $serverIp, ?callable $systemResolver = null, ?callable $publicResolver = null): array
{
    $domainName = $domain['name'] ?? '';
    $domainId = (int) ($domain['id'] ?? 0);
    $currentCloudflareFlag = (int) ($domain['cloudflare_proxy'] ?? 0);

    // Perform DNS lookup through the server's own resolver
    $domainIp = $systemResolver !== null ? (string) $systemResolver($domainName) : (string) @gethostbyname($domainName);
    $domainIp = trim($domainIp);
    $serverIp = trim($serverIp);

    $updateCloudflareFlag = null;

    // If server IP detection failed, return 'unknown' status
    if ($serverIp === '') {
        return [
            'status' => 'unknown',
            'reason' => 'server_ip_unknown',
            'ip' => $domainIp === $domainName ? '' : $domainIp,
            'cloudflare_proxy' => null,
        ];
    }

    [$status, $reason] = orbitraClassifyDomainIp($domainIp, $domainName, $serverIp);

    // The server's resolver can hold a stale answer for a long time: a domain
    // registered today first answers with the registrar's parking IP, and the
    // old delegation (NS TTL in .net/.com is 48h) stays cached after the
    // nameservers are switched to Cloudflare. Every public resolver already
    // has the new records while the tracker keeps reporting "Wrong IP". When
    // the local answer is wrong or empty, ask public resolvers before
    // reporting it.
    if ($status === 'pending' && $serverIp !== '127.0.0.1' && $domainName !== '') {
        $publicIps = $publicResolver !== null ? (array) $publicResolver($domainName) : orbitraPublicDnsResolveA($domainName);
        $publicBest = null;
        foreach ($publicIps as $publicIp) {
            $publicIp = trim((string) $publicIp);
            [$publicStatus, $publicReason] = orbitraClassifyDomainIp($publicIp, $domainName, $serverIp);
            if ($publicStatus === 'active') {
                $publicBest = [$publicIp, $publicStatus, $publicReason];
                break;
            }
        }
        if ($publicBest !== null) {
            [$domainIp, $status, $reason] = $publicBest;
        }
    }

    if ($status === 'active' && $reason === 'cloudflare' && $currentCloudflareFlag !== 1) {
        // Set cloudflare_proxy flag and ssl_status to cloudflare if not already set
        $updateCloudflareFlag = 1;
        try {
            $pdo->prepare("UPDATE domains SET cloudflare_proxy = 1, ssl_status = 'cloudflare' WHERE id = ?")
                ->execute([$domainId]);
        } catch (\Throwable $e) {
            // Non-critical: the flag will be set on the next check
        }
    }

    return [
        'status' => $status,
        'reason' => $reason,
        'ip' => $domainIp,
        'cloudflare_proxy' => $updateCloudflareFlag,
    ];
}

/**
 * Classify one resolved IP against the tracker's server IP.
 *
 * @return array{0: string, 1: string} [status, reason]
 */
function orbitraClassifyDomainIp(string $domainIp, string $domainName, string $serverIp): array
{
    // 1. Resolution failed (gethostbyname returns the name itself)
    if ($domainIp === '' || $domainIp === $domainName || !filter_var($domainIp, FILTER_VALIDATE_IP)) {
        return ['pending', 'no_resolve'];
    }
    // 2. Direct match to origin IP
    if ($domainIp === $serverIp) {
        return ['active', 'direct'];
    }
    // 3. Cloudflare edge IP detected
    if (CloudDetector::isCloudflareIp($domainIp)) {
        return ['active', 'cloudflare'];
    }
    // 4. Localhost environment (only when server IP is explicitly set to 127.0.0.1)
    if ($serverIp === '127.0.0.1' || $domainIp === '127.0.0.1') {
        return ['active', 'local'];
    }
    // 5. Wrong IP
    return ['pending', 'wrong_ip:' . $domainIp];
}

/**
 * Resolve a domain's A records through public DNS-over-HTTPS resolvers
 * (Cloudflare, then Google), bypassing the server's resolver cache.
 * Returns an empty list when neither answers (offline install, firewall);
 * the caller then keeps the local result.
 *
 * @return string[]
 */
function orbitraPublicDnsResolveA(string $domainName): array
{
    // Circuit breaker for this request: "Check all" walks every domain, and on
    // a host whose firewall drops outbound DoH each lookup would wait out both
    // connect timeouts (~4 s) — minutes for a few hundred parked domains. One
    // failure of both resolvers switches the fallback off until the next
    // request; the local result stands, exactly as before the fallback.
    static $unavailable = false;
    static $answers = [];
    if ($unavailable || !function_exists('curl_init') || !preg_match('/^[a-z0-9.-]+$/i', $domainName)) {
        return [];
    }
    $cacheKey = strtolower($domainName);
    if (isset($answers[$cacheKey])) {
        return $answers[$cacheKey];
    }
    $endpoints = [
        'https://cloudflare-dns.com/dns-query?type=A&name=',
        'https://dns.google/resolve?type=A&name=',
    ];
    foreach ($endpoints as $endpoint) {
        $ch = curl_init($endpoint . rawurlencode($domainName));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Accept: application/dns-json'],
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }
        if ($body === false || $code !== 200) {
            continue;
        }
        $json = json_decode((string) $body, true);
        if (!is_array($json) || !isset($json['Status'])) {
            continue;
        }
        $ips = [];
        foreach ((array) ($json['Answer'] ?? []) as $answer) {
            // type 1 = A; CNAME hops (type 5) are skipped
            if ((int) ($answer['type'] ?? 0) === 1 && filter_var($answer['data'] ?? '', FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $ips[] = $answer['data'];
            }
        }
        if (count($answers) < 1000) {
            $answers[$cacheKey] = $ips;
        }
        return $ips;
    }
    $unavailable = true;
    return [];
}

/**
 * Compute the age (in seconds) of a SQLite CURRENT_TIMESTAMP dns_checked_at value.
 *
 * SQLite's CURRENT_TIMESTAMP is always UTC ("YYYY-MM-DD HH:MM:SS" with no offset),
 * while api.php switches PHP's default timezone to the user's configured timezone.
 * Calling bare strtotime() on it shifts the timestamp by the timezone offset:
 * in UTC-X zones the cache appears to be in the future (negative age) and never
 * expires for hours; in UTC+X zones every row looks stale on every request.
 */
function orbitraDnsCheckedAtAge(?string $checkedAt, ?int $now = null): int
{
    if ($checkedAt === null) {
        return 0;
    }
    $trimmed = trim($checkedAt);
    if ($trimmed === '') {
        return 0;
    }

    $hasOffset = preg_match('/(?:Z|[+-]\d{2}:?\d{2}|GMT|UTC)$/i', $trimmed) === 1;
    $cachedTime = strtotime($hasOffset ? $trimmed : $trimmed . ' UTC');
    if ($cachedTime === false) {
        return 0;
    }

    return ($now ?? time()) - $cachedTime;
}

/**
 * DNS cache TTL in seconds for a cached dns_status.
 *
 * - Active domains: 30 minutes.
 * - Freshly added pending/unknown domains (< 2 hours old): 60 seconds, so a
 *   newly added domain whose first check ran before DNS propagated does not
 *   stay stuck on "Awaiting DNS" for half an hour.
 * - Older pending/unknown domains (>= 2 hours old, e.g. abandoned/unparked):
 *   30 minutes, so large installs with many dead domains do not keep PHP-FPM
 *   workers busy re-checking them every minute.
 */
function orbitraDnsCacheTtlForStatus(?string $status, ?string $createdAt = null, ?int $now = null): int
{
    if ($status === 'active') {
        return 1800;
    }

    if ($createdAt !== null && trim($createdAt) !== '') {
        $domainAge = orbitraDnsCheckedAtAge($createdAt, $now);
        if ($domainAge >= 0 && $domainAge < 7200) {
            return 60;
        }
    }

    return 1800;
}
