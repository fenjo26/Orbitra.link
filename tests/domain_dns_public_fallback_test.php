<?php
/**
 * Domain DNS public-resolver fallback.
 *
 * A domain registered today answered the server's resolver with the
 * registrar's parking IP (NameSilo: 172.232.24.161). After the nameservers
 * were switched to Cloudflare, every public resolver returned Cloudflare
 * edge IPs, but the server's resolver kept the cached delegation and the
 * Domains page showed "Wrong IP" for hours. The resolver now cross-checks a
 * wrong/empty local answer against public DNS.
 *
 * Run: php tests/domain_dns_public_fallback_test.php
 */

require_once __DIR__ . '/../core/DomainDnsResolver.php';

$passed = 0;
$failed = 0;
function check(string $name, bool $ok): void
{
    global $passed, $failed;
    if ($ok) { $passed++; echo "  ✓ $name\n"; } else { $failed++; echo "  ✗ $name\n"; }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE domains (id INTEGER PRIMARY KEY, name TEXT, cloudflare_proxy INTEGER DEFAULT 0, ssl_status TEXT)");
$pdo->exec("INSERT INTO domains (id, name) VALUES (1, 'trambotai.net'), (2, 'parked.net'), (3, 'direct.net'), (4, 'fresh.net'), (5, 'ok.net')");

$server = '177.93.141.123';
$parking = fn() => '172.232.24.161';
$publicCalls = 0;
$publicCf = function () use (&$publicCalls) { $publicCalls++; return ['104.21.15.34', '172.67.161.75']; };

// 1. Stale local parking IP, public DNS already on Cloudflare -> active
$r = orbitraResolveDomainDnsState($pdo, ['id' => 1, 'name' => 'trambotai.net', 'cloudflare_proxy' => 0], $server, $parking, $publicCf);
check('stale parking IP resolved via public DNS is active', $r['status'] === 'active');
check('reason is cloudflare', $r['reason'] === 'cloudflare');
check('reported IP is the public one', $r['ip'] === '104.21.15.34');
check('cloudflare flag stored', (int) $pdo->query("SELECT cloudflare_proxy FROM domains WHERE id = 1")->fetchColumn() === 1);

// 2. Public DNS agrees on a wrong IP -> still wrong_ip with the local IP
$r = orbitraResolveDomainDnsState($pdo, ['id' => 2, 'name' => 'parked.net'], $server, $parking, fn() => ['172.232.24.161']);
check('genuinely wrong IP stays pending', $r['status'] === 'pending' && $r['reason'] === 'wrong_ip:172.232.24.161');

// 3. Public DNS points straight at the server -> direct
$r = orbitraResolveDomainDnsState($pdo, ['id' => 3, 'name' => 'direct.net'], $server, $parking, fn() => [$server]);
check('public answer matching server IP is direct', $r['status'] === 'active' && $r['reason'] === 'direct');

// 4. Local negative cache (no resolve), public DNS resolves -> active
$r = orbitraResolveDomainDnsState($pdo, ['id' => 4, 'name' => 'fresh.net'], $server, fn($n) => $n, $publicCf);
check('cached NXDOMAIN overridden by public DNS', $r['status'] === 'active' && $r['reason'] === 'cloudflare');

// 5. Public DNS unreachable -> keep the local result
$r = orbitraResolveDomainDnsState($pdo, ['id' => 2, 'name' => 'parked.net'], $server, $parking, fn() => []);
check('offline public DNS keeps local wrong_ip', $r['reason'] === 'wrong_ip:172.232.24.161');

// 6. A correct local answer never calls public DNS
$publicCalls = 0;
$r = orbitraResolveDomainDnsState($pdo, ['id' => 5, 'name' => 'ok.net'], $server, fn() => $server, $publicCf);
check('correct local answer is direct', $r['reason'] === 'direct');
check('public DNS not queried when local answer is fine', $publicCalls === 0);

// 7. Unknown server IP short-circuits as before
$r = orbitraResolveDomainDnsState($pdo, ['id' => 5, 'name' => 'ok.net'], '', $parking, $publicCf);
check('empty server IP stays unknown', $r['status'] === 'unknown');

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
