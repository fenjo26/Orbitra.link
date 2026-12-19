<?php
// tests/page_templates_test.php — built-in page templates (core/PageTemplates.php)
// Run: php tests/page_templates_test.php

require_once __DIR__ . '/../core/PageTemplates.php';

if (!function_exists('orbitraLandingEditableExtensions')) {
    function orbitraLandingEditableExtensions(): array
    {
        return ['html', 'htm', 'css', 'js', 'mjs', 'json', 'txt', 'md', 'xml', 'svg', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'ico'];
    }
}

$failures = 0;
$assert = function (string $label, $cond, string $detail = '') use (&$failures) {
    if ($cond) { echo "  ok  $label\n"; } else { $failures++; echo "FAIL  $label" . ($detail !== '' ? " — $detail" : '') . "\n"; }
};

// Every regular file under a directory, as relative paths.
$templateFiles = static function (string $dir): array {
    $out = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        $out[] = str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1));
    }
    sort($out);
    return $out;
};

$_SESSION = ['user_id' => 1, 'role' => 'admin'];
$tmpDb = sys_get_temp_dir() . '/orbitra_page_templates_test_' . getmypid() . '.sqlite';
@unlink($tmpDb);
$pdo = new PDO('sqlite:' . $tmpDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE landings (
    id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, group_id INTEGER, type TEXT DEFAULT 'local',
    url TEXT DEFAULT '', action_payload TEXT, action_type TEXT DEFAULT '', state TEXT DEFAULT 'active',
    slug TEXT DEFAULT '', redirect_type TEXT DEFAULT 'redirect', owner_user_id INTEGER
)");
$pdo->exec("CREATE TABLE offers (
    id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, group_id INTEGER, affiliate_network_id INTEGER,
    url TEXT DEFAULT '', redirect_type TEXT DEFAULT 'redirect', is_local INTEGER DEFAULT 0, geo TEXT DEFAULT '',
    payout_type TEXT DEFAULT 'cpa', payout_value REAL DEFAULT 0, payout_auto INTEGER DEFAULT 0,
    allow_rebills INTEGER DEFAULT 0, capping_limit INTEGER DEFAULT 0, capping_timezone TEXT DEFAULT 'UTC',
    alt_offer_id INTEGER, notes TEXT DEFAULT '', values_json TEXT DEFAULT '[]',
    country_values TEXT DEFAULT '{}', tg_channel_id TEXT DEFAULT '', tg_window_days INTEGER DEFAULT 0,
    tg_welcome TEXT DEFAULT '', tg_bot_id INTEGER DEFAULT 0, state TEXT DEFAULT 'active',
    owner_user_id INTEGER
)");

// ---- listing -------------------------------------------------------------------
$landings = orbitraPageTemplateList('landing');
$offers = orbitraPageTemplateList('offer');
$landingIds = array_column($landings, 'id');
$offerIds = array_column($offers, 'id');
$assert('4 landing templates with the expected ids',
    $landingIds === ['dating-quiz', 'ecom-best-sellers', 'giveaway-game', 'insurance-quiz'], json_encode($landingIds));
$assert('4 offer templates with the expected ids',
    $offerIds === ['dating-signup', 'ecom-storefront', 'giveaway-claim', 'insurance-quotes'], json_encode($offerIds));
$assert('invalid kind lists nothing', orbitraPageTemplateList('nope') === []);
$assert('traversal id rejected', orbitraPageTemplateMeta('landing', '../offers/ecom-storefront') === null);
$assert('kind mismatch rejected', orbitraPageTemplateMeta('offer', 'ecom-best-sellers') === null);

// ---- listing carries page and preview addresses --------------------------------
$ptRoot = orbitraPageTemplateRoot() . '/assets/page-templates';
foreach (array_merge($landings, $offers) as $tpl) {
    $kind = $tpl['kind'];
    $dir = $ptRoot . '/' . ($kind === 'landing' ? 'landings' : 'offers') . '/' . $tpl['id'];
    $expected = $kind === 'landing' ? '/assets/page-templates/landings/' . $tpl['id'] . '/index.html'
                                   : '/assets/page-templates/offers/' . $tpl['id'] . '/index.html';
    $assert("{$tpl['id']}: url points at the template page", ($tpl['url'] ?? '') === $expected, json_encode($tpl['url'] ?? null));
    $assert("{$tpl['id']}: index preview image address", is_string($tpl['preview_image'] ?? null)
        && str_starts_with($tpl['preview_image'], '/assets/page-templates/previews/' . $kind . '-' . $tpl['id'] . '.jpg')
        && is_file($ptRoot . substr($tpl['preview_image'], strlen('/assets/page-templates'))), json_encode($tpl['preview_image'] ?? null));
    $pagesInfo = $tpl['pages_info'] ?? null;
    $assert("{$tpl['id']}: pages_info lists every page", is_array($pagesInfo) && array_column($pagesInfo, 'page') === ($tpl['pages'] ?? null), json_encode($pagesInfo));
    foreach ((array) $pagesInfo as $p) {
        $expectedName = $kind . '-' . $tpl['id'] . ($p['page'] === 'index.html' ? '' : '-' . preg_replace('/\.html?$/', '', $p['page'])) . '.jpg';
        $assert("{$tpl['id']}/{$p['page']}: page url", ($p['url'] ?? '') === str_replace('index.html', $p['page'], $expected), json_encode($p['url'] ?? null));
        $assert("{$tpl['id']}/{$p['page']}: preview image exists", ($p['preview_image'] ?? '') === '/assets/page-templates/previews/' . $expectedName
            && is_file($ptRoot . '/previews/' . $expectedName), json_encode($p['preview_image'] ?? null));
    }
}
$bare = orbitraPageTemplateDescribe('landing', 'single-page', ['id' => 'single-page', 'name' => 'Single page']);
$assert('manifest without pages describes index.html only',
    array_column($bare['pages_info'], 'page') === ['index.html']
    && !array_key_exists('pages', $bare) && $bare['pages_info'][0]['url'] === '/assets/page-templates/landings/single-page/index.html');
$assert('missing preview image is reported as null', orbitraPageTemplatePreviewImage('landing', 'no-such-template') === null);

// ---- preview action (kept for older callers) -----------------------------------
$prev = orbitraPageTemplatePreview('landing', 'ecom-best-sellers');
$assert('preview returns HTML with {offer} macro', !empty($prev['ok']) && str_contains((string) $prev['data']['html'], '{offer}'));
$assert('unknown preview fails', empty(orbitraPageTemplatePreview('landing', 'nope')['ok']));

// ---- apply a landing -----------------------------------------------------------
$srcLanding = $ptRoot . '/landings/ecom-best-sellers';
$srcLandingFiles = array_values(array_diff($templateFiles($srcLanding), ['meta.json']));
$res = orbitraPageTemplateApply($pdo, ['kind' => 'landing', 'template_id' => 'ecom-best-sellers']);
$assert('apply landing succeeds', !empty($res['ok']), json_encode($res));
$lpId = (int) ($res['data']['id'] ?? 0);
$lpDir = orbitraLandingDir($pdo, $lpId);
$assert('landing slug from template id', ($res['data']['slug'] ?? '') === 'ecom-best-sellers');
$copied = is_dir($lpDir) ? $templateFiles($lpDir) : [];
sort($copied);
$assert('landing copied every template file, manifest excluded',
    $copied === $srcLandingFiles && !in_array('meta.json', $res['data']['files'] ?? ['meta.json'], true),
    'copied=' . json_encode($copied) . ' expected=' . json_encode($srcLandingFiles));
$assert('landing keeps its sub-folders (assets/css, assets/js, assets/img)',
    in_array('assets/css/style.css', $copied, true) && in_array('assets/js/main.js', $copied, true
) && count(array_filter($copied, static fn($f) => str_starts_with($f, 'assets/img/'))) > 0, json_encode($copied));
// Preview screenshots live outside the template folders: applying must never copy them.
$assert('landing copy contains no preview images and no service files',
    !array_filter($copied, static fn($f) => str_contains($f, 'preview') || str_ends_with($f, '.php') || $f === 'meta.json'), json_encode($copied));
$assert('landing index.html keeps the {offer} macro', str_contains((string) @file_get_contents($lpDir . '/index.html'), '{offer}'));

$res2 = orbitraPageTemplateApply($pdo, ['kind' => 'landing', 'template_id' => 'ecom-best-sellers']);
$assert('second apply uniquifies slug', !empty($res2['ok']) && ($res2['data']['slug'] ?? '') === 'ecom-best-sellers-2', json_encode($res2));

// ---- apply an offer ------------------------------------------------------------
$srcOffer = $ptRoot . '/offers/ecom-storefront';
$srcOfferFiles = array_values(array_diff($templateFiles($srcOffer), ['meta.json']));
$meta = orbitraPageTemplateMeta('offer', 'ecom-storefront');
$off = orbitraPageTemplateApply($pdo, ['kind' => 'offer', 'template_id' => 'ecom-storefront']);
$assert('apply offer succeeds', !empty($off['ok']), json_encode($off));
$offId = (int) ($off['data']['id'] ?? 0);
$offDir = orbitraPageTemplateRoot() . '/offers/' . $offId;
$row = $pdo->query("SELECT * FROM offers WHERE id = {$offId}")->fetch(PDO::FETCH_ASSOC);
$assert('offer is_local with meta payout', (int) ($row['is_local'] ?? 0) === 1
    && (string) ($row['payout_type'] ?? '') === (string) ($meta['payout_type'] ?? '~')
    && (float) ($row['payout_value'] ?? 0) === (float) ($meta['payout_value'] ?? -1), json_encode($row));
$copiedOffer = is_dir($offDir) ? $templateFiles($offDir) : [];
sort($copiedOffer);
$assert('offer copied every page and asset, manifest and previews excluded',
    $copiedOffer === $srcOfferFiles, 'copied=' . json_encode($copiedOffer) . ' expected=' . json_encode($srcOfferFiles));
foreach ((array) ($meta['pages'] ?? []) as $p) {
    $assert("offer page copied: {$p}", is_file($offDir . '/' . $p));
}
$assert('offer copy contains no preview images', !array_filter($copiedOffer, static fn($f) => str_contains($f, 'preview')), json_encode($copiedOffer));

$assert('bad apply rejected', empty(orbitraPageTemplateApply($pdo, ['kind' => 'landing', 'template_id' => 'nope'])['ok'])
    && empty(orbitraPageTemplateApply($pdo, ['kind' => 'nope', 'template_id' => 'ecom-best-sellers'])['ok']));

// ---- cleanup -------------------------------------------------------------------
foreach ([$lpDir, orbitraLandingDir($pdo, (int) ($res2['data']['id'] ?? 0)), $offDir] as $d) {
    if (!is_dir($d)) continue;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($d);
}
@unlink($tmpDb);
echo $failures === 0 ? "All page template tests passed\n" : "{$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
