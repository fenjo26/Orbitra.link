<?php
/**
 * Referrer domain / Referrer dimensions of campaign_report.
 *
 * Usage: php tests/referrer_report_test.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/lib/http.php';
require_once dirname(__DIR__) . '/core/ReferrerDimension.php';

$failures = 0;
function check($condition, string $label): void
{
    global $failures;
    echo ($condition ? 'PASS: ' : 'FAIL: ') . $label . "\n";
    if (!$condition) {
        $failures++;
    }
}

foreach ([
    ['https://WWW.Site.com/Page.html?x=1#a', 'site.com', 'https://www.site.com/Page.html'],
    ['https://site.com', 'site.com', 'https://site.com/'],
    ['https://site.com?x=1', 'site.com', 'https://site.com/'],
    ['http://site.com:8080/a', 'site.com', 'http://site.com:8080/a'],
    ['android-app://com.google.android.gm/', 'com.google.android.gm', 'android-app://com.google.android.gm/'],
    ['garbage', null, 'garbage'],
    ['', null, null],
    [null, null, null],
] as [$raw, $domain, $page]) {
    check(orbitraReferrerDomain($raw) === $domain && orbitraReferrerPage($raw) === $page, 'parse ' . var_export($raw, true));
}

$harness = new OrbitraTestHarness(dirname(__DIR__));
$harness->useProductionRouter();
$harness->start();
try {
    $pdo = $harness->getPdo();
    $cid = 740001;
    $pdo->exec("INSERT INTO campaigns (id, name, alias, token, state, is_archived) VALUES ($cid, 'Ref', 'refcamp', 'reftok', 'active', 0)");
    $ins = $pdo->prepare("INSERT INTO clicks (id, campaign_id, ip, referer, parameters_json, created_at) VALUES (?, $cid, '203.0.113.1', ?, ?, datetime('now'))");
    foreach ([
        ['https://site-a.com/', '{}'],
        ['https://www.site-a.com/?utm_source=x', '{}'],
        ['https://site-a.com/post.html?id=1', '{}'],
        ['https://site-a.com/post.html?id=2', ''],
        ['https://site-b.com/', 'not json'],
        // kclient / tracking.js: the header is the landing, se_referrer the source
        ['https://my-landing.com/', '{"se_referrer":"https://site-b.com/x"}'],
        // the script saw no referrer: the header is the site itself → Unknown
        ['https://my-landing.com/', '{"page_url":"https://my-landing.com/a"}'],
        ['', '{}'],
        [null, null],
    ] as $i => [$ref, $json]) {
        $ins->execute(["ref-$i", $ref, $json]);
    }
    $pdo->prepare("INSERT INTO users (username, password, role, is_active, permissions_json) VALUES ('ref', ?, 'admin', 1, '{}')")->execute([password_hash('pass12345', PASSWORD_DEFAULT)]);
    $login = $harness->postWithHeaders('/api.php?action=login', json_encode(['username' => 'ref', 'password' => 'pass12345']), ['Content-Type: application/json']);
    preg_match('/ORBITRASESSID=([^;]+)/', $login['headers']['Set-Cookie'] ?? '', $m);
    $report = static function (string $groupBy, array $filters = []) use ($harness, $cid, $m): array {
        $q = http_build_query(['action' => 'campaign_report', 'campaign_id' => $cid, 'group_by' => $groupBy, 'filters' => json_encode($filters)]);
        $r = json_decode($harness->getWithHeaders('/api.php?' . $q, ['Cookie: ORBITRASESSID=' . ($m[1] ?? '')])['body'], true);
        $rows = [];
        foreach ($r['data']['rows'] ?? [] as $row) {
            $rows[implode(' > ', $row['dims'])] = (int) $row['clicks'];
        }
        ksort($rows);
        return $rows;
    };
    $got = $report('referrer_domain');
    check($got === ['Unknown' => 3, 'site-a.com' => 4, 'site-b.com' => 2], 'by domain ' . json_encode($got));
    $got = $report('referrer_domain,referrer', [['field' => 'referrer_domain', 'op' => 'eq', 'value' => 'https://www.Site-A.com/any']]);
    check($got === ['site-a.com > https://site-a.com/' => 1, 'site-a.com > https://site-a.com/post.html' => 2, 'site-a.com > https://www.site-a.com/' => 1], 'domain → page, filtered by a pasted URL ' . json_encode($got, JSON_UNESCAPED_SLASHES));
    $got = $report('referrer', [['field' => 'referrer', 'op' => 'in', 'value' => 'https://site-b.com/x?y=1']]);
    check($got === ['https://site-b.com/x' => 1], 'filter by page ' . json_encode($got, JSON_UNESCAPED_SLASHES));
} catch (\Throwable $e) {
    check(false, 'unexpected exception: ' . $e->getMessage());
} finally {
    $harness->stop();
}
echo $failures === 0 ? "Referrer report tests passed\n" : "$failures check(s) FAILED\n";
exit($failures === 0 ? 0 : 1);
