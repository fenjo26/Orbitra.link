<?php
// tests/tracker_context_macros_test.php
//
// Tracker-context macros in an offer / Direct URL destination:
//   {tracker_campaign_id}, {tracker_campaign_name}  — the Orbitra campaign
//   {referrer} (+ legacy {referer})                 — where the visitor came from
//   {exit_url}                                      — page the visitor left for the offer
//   {entry_url}                                     — first page of the visit
//
// A real case: a partner wants the tracker campaign name in a SubID, the exit
// page in `keyword` and the entry page in `sub5` — all from the offer URL.
//
// Also: the JS integrations now send page_url / entry_url, keep a keyword the
// URL already carries, and stamp the landing→offer link with _page.
//
// Run: php tests/tracker_context_macros_test.php

$repoRoot = dirname(__DIR__);
require_once $repoRoot . '/core/OfferUrl.php';
require_once $repoRoot . '/core/ClickParams.php';
$failures = 0;

$assert = static function (string $label, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    echo ($ok ? '  ok   ' : '  FAIL ') . $label;
    if (!$ok) {
        echo ' — got ' . var_export($got, true) . ', expected ' . var_export($expected, true);
        $failures++;
    }
    echo "\n";
};
$assertTrue = static function (string $label, bool $cond) use ($assert): void {
    $assert($label, $cond, true);
};

echo "Offer URL: the partner's setup\n";
$offer = 'https://aff.example/go?sub1={subid}&sub2={tracker_campaign_name}&keyword={exit_url}&sub5={entry_url}';
$params = [
    'se_referrer' => 'https://www.google.com/',
    'page_url' => 'https://site.example/reviews/melbet?x=1',
    'entry_url' => 'https://site.example/',
];
$context = ['ip' => '203.0.113.9', 'country' => 'UA', 'campaign_id' => 7, 'campaign_name' => 'Мелбет UA', 'referrer' => 'https://site.example/'];
$assert(
    'campaign name, exit page and entry page land in their params',
    orbitraResolveOfferUrlMacros($offer, 'clk1', 5, $params, $context),
    'https://aff.example/go?sub1=clk1&sub2=' . urlencode('Мелбет UA')
        . '&keyword=' . urlencode('https://site.example/reviews/melbet?x=1')
        . '&sub5=' . urlencode('https://site.example/')
);

echo "Fallbacks\n";
$assert(
    '{referrer} prefers the page-seen se_referrer over the request header',
    orbitraResolveOfferUrlMacros('https://a.example/?r={referrer}', 'c', 1, $params, $context),
    'https://a.example/?r=' . urlencode('https://www.google.com/')
);
$assert(
    '{referer} (network-editor spelling) works too',
    orbitraResolveOfferUrlMacros('https://a.example/?r={referer}', 'c', 1, [], ['referrer' => 'https://site.example/p']),
    'https://a.example/?r=' . urlencode('https://site.example/p')
);
$plainLink = ['referrer' => 'https://site.example/page'];
$assert(
    'plain link (no JS): exit and entry fall back to the Referer',
    orbitraResolveOfferUrlMacros('https://a.example/?e={exit_url}&n={entry_url}', 'c', 1, [], $plainLink),
    'https://a.example/?e=' . urlencode('https://site.example/page') . '&n=' . urlencode('https://site.example/page')
);
$assert(
    'landing hop: the explicit exit page wins over the stored page_url',
    orbitraResolveOfferUrlMacros('https://a.example/?e={exit_url}&n={entry_url}', 'c', 1,
        ['page_url' => 'https://site.example/first'], ['exit_url' => 'https://site.example/cta']),
    'https://a.example/?e=' . urlencode('https://site.example/cta') . '&n=' . urlencode('https://site.example/first')
);
$assert(
    'no context at all: macros are dropped, not left literal',
    orbitraResolveOfferUrlMacros('https://a.example/?a={tracker_campaign_name}&b={tracker_campaign_id}&c={exit_url}', 'c', 1, [], []),
    'https://a.example/?a=&b=&c='
);
$assert(
    'a visitor-sent ?referrer= cannot override the tracker value',
    orbitraResolveOfferUrlMacros('https://a.example/?r={referrer}', 'c', 1, ['referrer' => 'evil'], ['referrer' => 'https://site.example/']),
    'https://a.example/?r=' . urlencode('https://site.example/')
);
$assert(
    '{campaign_name} keeps meaning the ad network\'s campaign name',
    orbitraResolveOfferUrlMacros('https://a.example/?c={campaign_name}', 'c', 1, ['campaign_name' => 'fb_camp'], ['campaign_name' => 'Tracker']),
    'https://a.example/?c=fb_camp'
);

echo "Affiliate-network editor macros\n";
$net = 'https://a.example/?c={creative}&a={ad_campaign}&d={device}&u={user_agent}';
$assert(
    'short spellings take the *_id parameters; device and User-Agent come from the click',
    orbitraResolveOfferUrlMacros($net, 'c', 1, ['creative_id' => '77', 'ad_campaign_id' => '55'], ['device_type' => 'Mobile', 'user_agent' => 'UA/1 x']),
    'https://a.example/?c=77&a=55&d=Mobile&u=' . urlencode('UA/1 x')
);
$assert(
    'a parameter of that very name wins',
    orbitraResolveOfferUrlMacros($net, 'c', 1, ['creative' => 'g1', 'creative_id' => '77', 'ad_campaign' => 'g2', 'ad_campaign_id' => '55', 'device' => 'm'], ['device_type' => 'Mobile']),
    'https://a.example/?c=g1&a=g2&d=m&u='
);

echo "Campaign name lookup from a stored click\n";
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE campaigns (id INTEGER PRIMARY KEY, name TEXT)');
$pdo->exec("INSERT INTO campaigns (id, name) VALUES (42, 'БК Леон')");
$ctx = orbitraTrackerContextFromClickRow($pdo, ['campaign_id' => 42, 'referer' => 'https://r.example/'], 'https://site.example/x');
$assert('name comes from the campaigns table', $ctx['campaign_name'], 'БК Леон');
$assert('exit url is carried', $ctx['exit_url'], 'https://site.example/x');
$assert('unknown campaign → empty name', orbitraCampaignNameById($pdo, 999), '');

echo "Click parameters\n";
$collected = orbitraCollectClickParams($pdo, [
    'page_url' => 'https://site.example/a', 'entry_url' => 'https://site.example/', 'se_referrer' => 'https://g.example/',
], [], null, false, 0);
$assert('page_url is stored with the click', $collected['page_url'] ?? null, 'https://site.example/a');
$assert('entry_url is stored with the click', $collected['entry_url'] ?? null, 'https://site.example/');
$assert('se_referrer is stored with the click', $collected['se_referrer'] ?? null, 'https://g.example/');

echo "JS integrations\n";
foreach (['kclient.js', 'tracking.js'] as $file) {
    $js = (string) file_get_contents($repoRoot . '/' . $file);
    $assertTrue("$file sends page_url", str_contains($js, "'page_url=' + encodeURIComponent(String(window.location.href))"));
    $assertTrue("$file sends entry_url", str_contains($js, "'entry_url=' + encodeURIComponent(entryUrl())"));
    $assertTrue("$file keeps a keyword the URL carries", str_contains($js, 'if (document.title && !hasKeyword)'));
    $assertTrue("$file stamps the offer link with _page", str_contains($js, "'_page=' + encodeURIComponent"));
}
require_once $repoRoot . '/core/integration_snippets.php';
$assertTrue('link snippets forward page_url', str_contains(orbitraPagePassthrough(), "&page_url='"));

echo "index.php wiring\n";
$index = (string) file_get_contents($repoRoot . '/index.php');
$assertTrue('main flow builds $trackerMacroContext', str_contains($index, '$trackerMacroContext = ['));
$assertTrue('direct URL path applies context macros', str_contains($index, 'orbitraApplyTrackerContextMacros((string) $finalUrl, $trackerMacroContext'));
$assertTrue('landing hop passes the exit page', str_contains($index, 'orbitraTrackerContextFromClickRow($pdo, $lpClick ?? [], orbitraLandingExitUrl())'));

if (!preg_match('/^function orbitraLandingExitUrl\(.*?\n\}/ms', $index, $m)) {
    echo "  FAIL could not extract orbitraLandingExitUrl\n";
    $failures++;
} else {
    eval($m[0]);
    $_GET = ['_page' => 'https://site.example/cta'];
    $_SERVER['HTTP_REFERER'] = 'https://site.example/';
    $assert('_page wins over the trimmed Referer', orbitraLandingExitUrl(), 'https://site.example/cta');
    $_GET = ['_page' => 'javascript:alert(1)'];
    $assert('non-http _page is ignored', orbitraLandingExitUrl(), 'https://site.example/');
    $_GET = [];
    unset($_SERVER['HTTP_REFERER']);
    $assert('nothing known → empty', orbitraLandingExitUrl(), '');
}

echo $failures === 0 ? "\nPASS: tracker context macros\n" : "\nFAIL: {$failures} assertion(s)\n";
exit($failures === 0 ? 0 : 1);
