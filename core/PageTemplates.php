<?php
// core/PageTemplates.php
//
// Built-in English example pages for local landings and local offers.
//
// Templates are static multi-page sites bundled in
// assets/page-templates/{landings,offers}/<slug>/ with a meta.json manifest
// (pages, assets/css, assets/js, assets/img). Applying one creates a real local
// landing/offer row (same column set as orbitraLocalLandingCreate /
// orbitraLocalOfferCreate) and copies the template's files server-side — no ZIP
// upload needed.
//
// Actions:
//   page_template_list     GET  ?kind=landing|offer  -> manifests, each with the
//                                page addresses and preview images (see
//                                orbitraPageTemplateDescribe)
//   page_template_apply    POST {kind, template_id, name?, group_id?, geo?, payout_*?}
//   page_template_preview  GET/POST {kind, template_id} -> index.html contents
//                                (kept for older callers; the panel shows the
//                                template itself in an iframe instead)
//
// Safety: templates ship only static assets (orbitraCopyStaticDir drops PHP),
// slugs go through orbitraValidateLandingSlug, and offer dirs are id-based.

require_once __DIR__ . '/LocalPageActions.php';
require_once __DIR__ . '/landing_path.php';
require_once __DIR__ . '/resource_access.php';

/** Project root holding assets/, landings/ and offers/. Test-overridable via $GLOBALS. */
function orbitraPageTemplateRoot(): string
{
    $root = $GLOBALS['orbitra_page_templates_root'] ?? dirname(__DIR__);
    return rtrim((string) $root, '/\\');
}

function orbitraPageTemplateKinds(): array
{
    return ['landing' => 'landings', 'offer' => 'offers'];
}

/** Web address of a template's own page: the template folder is public static content. */
function orbitraPageTemplateUrl(string $kind, string $templateId, string $page = 'index.html'): string
{
    $dirName = orbitraPageTemplateKinds()[$kind] ?? 'landings';
    return '/assets/page-templates/' . $dirName . '/' . $templateId . '/' . ltrim($page, '/');
}

/** File name of a page's preview screenshot under assets/page-templates/previews/. */
function orbitraPageTemplatePreviewName(string $kind, string $templateId, string $page = 'index.html'): string
{
    $suffix = $page === 'index.html' ? '' : '-' . preg_replace('/\.html?$/', '', $page);
    return $kind . '-' . $templateId . $suffix . '.jpg';
}

/** Web address of a page's preview screenshot (1280x800 JPEG), or null without one. */
function orbitraPageTemplatePreviewImage(string $kind, string $templateId, string $page = 'index.html'): ?string
{
    $name = orbitraPageTemplatePreviewName($kind, $templateId, $page);
    $file = orbitraPageTemplateRoot() . '/assets/page-templates/previews/' . $name;
    return is_file($file) ? '/assets/page-templates/previews/' . $name : null;
}

/**
 * A manifest as the panel receives it: the meta.json fields unchanged, plus the
 * address of every page and of its preview screenshot. A manifest without
 * `pages` describes its index.html only, exactly as it did before.
 */
function orbitraPageTemplateDescribe(string $kind, string $templateId, array $meta): array
{
    $pages = [];
    foreach ((array) ($meta['pages'] ?? []) as $page) {
        if (is_string($page) && $page !== '') {
            $pages[] = $page;
        }
    }
    if ($pages === []) {
        $pages = ['index.html'];
    }
    $meta['url'] = orbitraPageTemplateUrl($kind, $templateId, 'index.html');
    $meta['preview_image'] = orbitraPageTemplatePreviewImage($kind, $templateId, 'index.html');
    $meta['pages_info'] = [];
    foreach ($pages as $page) {
        $meta['pages_info'][] = [
            'page' => $page,
            'url' => orbitraPageTemplateUrl($kind, $templateId, $page),
            'preview_image' => orbitraPageTemplatePreviewImage($kind, $templateId, $page),
        ];
    }
    return $meta;
}

/** Resolve a (kind, template_id) pair to its on-disk directory, traversal-safe. */
function orbitraPageTemplateDir(string $kind, string $templateId): ?string
{
    $dirName = orbitraPageTemplateKinds()[$kind] ?? null;
    if ($dirName === null || !preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $templateId)) {
        return null;
    }
    $dir = orbitraPageTemplateRoot() . '/assets/page-templates/' . $dirName . '/' . $templateId;
    return is_dir($dir) ? $dir : null;
}

/** Read + validate a template manifest. */
function orbitraPageTemplateMeta(string $kind, string $templateId): ?array
{
    $dir = orbitraPageTemplateDir($kind, $templateId);
    if ($dir === null || !is_file($dir . '/meta.json')) {
        return null;
    }
    $meta = json_decode((string) @file_get_contents($dir . '/meta.json'), true);
    if (!is_array($meta) || empty($meta['id']) || empty($meta['name'])) {
        return null;
    }
    // The manifest's own kind must agree with the requested one.
    if (!empty($meta['kind']) && $meta['kind'] !== $kind) {
        return null;
    }
    if (!is_file($dir . '/index.html')) {
        return null;
    }
    return $meta;
}

/** All bundled templates for a kind, sorted by id. */
function orbitraPageTemplateList(string $kind): array
{
    $dirName = orbitraPageTemplateKinds()[$kind] ?? null;
    if ($dirName === null) {
        return [];
    }
    $base = orbitraPageTemplateRoot() . '/assets/page-templates/' . $dirName;
    $out = [];
    foreach ((array) glob($base . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $meta = orbitraPageTemplateMeta($kind, basename($dir));
        if ($meta !== null) {
            $out[] = orbitraPageTemplateDescribe($kind, basename($dir), $meta);
        }
    }
    usort($out, static fn($a, $b) => strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? '')));
    return $out;
}

/** index.html contents for previewing a template before applying it. */
function orbitraPageTemplatePreview(string $kind, string $templateId): array
{
    $dir = orbitraPageTemplateDir($kind, $templateId);
    if (orbitraPageTemplateMeta($kind, $templateId) === null || $dir === null) {
        return ['ok' => false, 'message' => 'Template not found'];
    }
    $html = @file_get_contents($dir . '/index.html');
    if ($html === false) {
        return ['ok' => false, 'message' => 'Template preview unavailable'];
    }
    return ['ok' => true, 'data' => ['kind' => $kind, 'template_id' => $templateId, 'html' => $html]];
}

function orbitraPageTemplateUniqueSlug(PDO $pdo, string $base): string
{
    $base = rtrim(substr($base ?: 'landing', 0, 60), '-_');
    $check = orbitraValidateLandingSlug($pdo, $base, null);
    if ($check['ok']) {
        return $check['value'];
    }
    for ($n = 2; $n <= 99; $n++) {
        $check = orbitraValidateLandingSlug($pdo, $base . '-' . $n, null);
        if ($check['ok']) {
            return $check['value'];
        }
    }
    return '';
}

/**
 * Create a local landing/offer from a built-in template.
 * Returns the same envelope shape as orbitraLocalLandingCreate/OfferCreate.
 */
function orbitraPageTemplateApply(PDO $pdo, array $in): array
{
    $kind = (string) ($in['kind'] ?? '');
    $templateId = trim((string) ($in['template_id'] ?? ''));
    if (!isset(orbitraPageTemplateKinds()[$kind]) || $templateId === '') {
        return ['ok' => false, 'message' => 'kind (landing|offer) and template_id are required'];
    }
    $meta = orbitraPageTemplateMeta($kind, $templateId);
    if ($meta === null) {
        return ['ok' => false, 'message' => 'Template not found'];
    }
    $srcDir = orbitraPageTemplateDir($kind, $templateId);
    $name = trim((string) ($in['name'] ?? '')) ?: (string) $meta['name'];
    $rawGroup = array_key_exists('group_id', $in) && !empty($in['group_id']) ? (int) $in['group_id'] : null;

    if ($kind === 'landing') {
        $groupId = orbitraScopedGroupId($pdo, 'landings', null, $rawGroup);
        $slugBase = trim((string) ($in['slug'] ?? '')) ?: (string) ($meta['id'] ?? '');
        $slug = orbitraPageTemplateUniqueSlug($pdo, orbitraSlugify($slugBase));
        if ($slug === '') {
            return ['ok' => false, 'message' => 'Could not allocate a unique slug for this template'];
        }
        $stmt = $pdo->prepare(
            "INSERT INTO landings (name, group_id, type, url, action_payload, action_type, state, slug, redirect_type)
             VALUES (?, ?, 'local', '', NULL, '', 'active', ?, 'redirect')"
        );
        $stmt->execute([$name, $groupId, $slug]);
        $newId = (int) $pdo->lastInsertId();
        orbitraStampOwner($pdo, 'landings', $newId);
        // Insert first so orbitraLandingDir() resolves the fresh slug.
        $destDir = orbitraLandingDir($pdo, $newId);
        $files = orbitraCopyStaticDir($srcDir, $destDir);
        // Manifests are metadata for the panel, not page files.
        @unlink($destDir . '/meta.json');
        $files = array_values(array_diff($files, ['meta.json']));
        if (function_exists('logAudit')) {
            logAudit($pdo, 'CREATE', 'Landing', $newId, 'Built-in template landing: ' . $name . " ({$templateId})");
        }
        return ['ok' => true, 'data' => [
            'id' => $newId, 'name' => $name, 'type' => 'local',
            'slug' => $slug, 'template_id' => $templateId, 'files' => $files,
        ]];
    }

    // Offer
    $groupId = orbitraScopedGroupId($pdo, 'offers', null, $rawGroup);
    $geo = array_key_exists('geo', $in) ? (string) $in['geo'] : '';
    $payoutType = array_key_exists('payout_type', $in) && $in['payout_type'] !== ''
        ? (string) $in['payout_type'] : (string) ($meta['payout_type'] ?? 'cpa');
    $payoutValue = array_key_exists('payout_value', $in) && $in['payout_value'] !== ''
        ? (float) $in['payout_value'] : (float) ($meta['payout_value'] ?? 0);
    $notes = trim((string) ($in['notes'] ?? '')) ?: 'Built-in example offer: ' . (string) ($meta['name'] ?? '');
    $stmt = $pdo->prepare(
        "INSERT INTO offers
         (name, group_id, affiliate_network_id, url, redirect_type, is_local, geo,
          payout_type, payout_value, payout_auto, allow_rebills, capping_limit,
          capping_timezone, alt_offer_id, notes, values_json, country_values,
          tg_channel_id, tg_window_days, tg_welcome, tg_bot_id, state)
         VALUES (?, ?, NULL, '', 'redirect', 1, ?, ?, ?, 0, 0, 0, 'UTC', NULL, ?, '[]', '{}', '', 0, '', 0, 'active')"
    );
    $stmt->execute([$name, $groupId, $geo, $payoutType, $payoutValue, $notes]);
    $newId = (int) $pdo->lastInsertId();
    orbitraStampOwner($pdo, 'offers', $newId);
    $destDir = orbitraPageTemplateRoot() . '/offers/' . $newId;
    $files = orbitraCopyStaticDir($srcDir, $destDir);
    @unlink($destDir . '/meta.json');
    $files = array_values(array_diff($files, ['meta.json']));
    if (function_exists('logAudit')) {
        logAudit($pdo, 'CREATE', 'Offer', $newId, 'Built-in template offer: ' . $name . " ({$templateId})");
    }
    return ['ok' => true, 'data' => [
        'id' => $newId, 'name' => $name, 'is_local' => 1,
        'geo' => $geo, 'template_id' => $templateId, 'files' => $files,
    ]];
}
