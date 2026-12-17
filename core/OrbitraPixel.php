<?php
/**
 * Orbitra Pixel — the Integrations card around tracking.js: one snippet for
 * every page of a landing on any domain (click, session recording, popup,
 * browser check, the campaign's Meta / TikTok pixels) and one for the
 * thank-you page (orbitra_conversion: the lead, in the tracker and in the
 * pixels). The script itself is tracking.js; this file only backs the card:
 *
 *   orbitraPixelSummary()   — what the snippet switches on for a campaign;
 *   orbitraPixelCheckPage() — fetch a page and say whether the code is right.
 */

require_once __DIR__ . '/BrowserPixels.php';

/** @return array|null null when the campaign does not exist */
function orbitraPixelSummary(PDO $pdo, int $campaignId): ?array
{
    $stmt = $pdo->prepare("SELECT c.id, c.name, c.alias, c.token, c.source_id, c.domain_id, d.name AS domain_name
        FROM campaigns c LEFT JOIN domains d ON d.id = c.domain_id WHERE c.id = ? LIMIT 1");
    $stmt->execute([$campaignId]);
    $c = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    if (!$c) {
        return null;
    }

    $pixels = [];
    try {
        $px = $pdo->prepare("SELECT cp.type, cp.pixel_id, COALESCE(cp.browser_pixel, 0) AS browser_pixel,
                CASE WHEN COALESCE(cp.token, '') <> '' THEN 1 ELSE 0 END AS has_token, pp.name AS profile_name
            FROM campaign_pixels cp LEFT JOIN pixel_profiles pp ON pp.id = cp.pixel_profile_id
            WHERE cp.campaign_id = ? AND cp.is_active = 1 AND cp.type IN ('facebook', 'tiktok') ORDER BY cp.id");
        $px->execute([$campaignId]);
        foreach ($px->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $pixels[] = [
                'type' => $r['type'],
                'pixel_id' => (string) $r['pixel_id'],
                'name' => (string) ($r['profile_name'] ?? ''),
                'browser' => (int) $r['browser_pixel'] === 1,
                'capi' => (int) $r['has_token'] === 1,
            ];
        }
    } catch (\Throwable $e) {
        $pixels = []; // migration 100 not applied yet
    }

    // Does the campaign's traffic source put a pixel id into the link?
    $linkParams = [];
    require_once __DIR__ . '/ClickParams.php';
    try {
        $declared = array_keys(orbitraSourceParamAliases($pdo, $c['source_id'] ?? null));
    } catch (\Throwable $e) {
        $declared = [];
    }
    foreach (ORBITRA_LINK_PIXEL_PARAMS as $names) {
        foreach ($names as $n) {
            if (in_array($n, $declared, true)) {
                $linkParams[] = $n;
            }
        }
    }

    require_once __DIR__ . '/SessionReplay.php';
    require_once __DIR__ . '/PopupConfig.php';
    $replay = (bool) (orbitraReplayCampaignConfig($pdo, $campaignId)['active'] ?? false);
    $popup = (orbitraPopupCampaignState($pdo, $campaignId)['mode'] ?? 'off') === 'on';

    return [
        'campaign' => [
            'id' => (int) $c['id'],
            'name' => (string) $c['name'],
            'token' => (string) $c['token'],
            'domain' => (string) ($c['domain_name'] ?? ''),
        ],
        'pixels' => $pixels,
        'link_params' => array_values(array_unique($linkParams)),
        'replay' => $replay,
        'popup' => $popup,
    ];
}

/**
 * Fetch $url and check the Orbitra Pixel on it.
 * @return array{ok: bool, fetched: bool, error: string, final_url: string, checks: array<int, array{key: string, state: string, value?: string}>}
 *   state: ok | warn | fail | info. The card turns each key into a sentence.
 */
function orbitraPixelCheckPage(PDO $pdo, int $campaignId, string $url, ?callable $fetch = null): array
{
    $summary = orbitraPixelSummary($pdo, $campaignId);
    $out = ['ok' => false, 'fetched' => false, 'error' => '', 'final_url' => $url, 'checks' => []];
    if ($summary === null) {
        $out['error'] = 'campaign_not_found';
        return $out;
    }
    if (!preg_match('#^https?://#i', $url)) {
        $out['error'] = 'bad_url';
        return $out;
    }
    if ($fetch === null) {
        require_once __DIR__ . '/url_guard.php';
        $fetch = static fn(string $u): array => orbitraUrlGuardFetch($u, [
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; OrbitraPixelCheck/1.0)',
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
        ], 'orbitraUrlGuardResolve');
    }
    $page = $fetch($url);
    $body = (string) ($page['body'] ?? '');
    $out['final_url'] = (string) ($page['url'] ?? $url);
    if (($page['reason'] ?? '') !== '' || ($page['error'] ?? '') !== '' || $body === '') {
        $out['error'] = ($page['reason'] ?? '') !== '' ? 'blocked' : (($page['error'] ?? '') !== '' ? 'unreachable' : 'empty');
        $out['error_detail'] = (string) (($page['reason'] ?? '') ?: ($page['error'] ?? ''));
        $out['status'] = (int) ($page['status'] ?? 0);
        return $out;
    }
    $out['fetched'] = true;
    $token = $summary['campaign']['token'];
    $checks = [];

    $hasScript = preg_match('#/tracking\.js\b#i', $body) === 1;
    $checks[] = ['key' => $hasScript ? 'script_ok' : 'script_missing', 'state' => $hasScript ? 'ok' : 'fail'];

    $tokens = [];
    if (preg_match_all('/orbitra_campaign_token\s*=\s*[\'"]([^\'"]+)[\'"]/i', $body, $m)) {
        $tokens = array_values(array_unique($m[1]));
    }
    if ($token !== '' && in_array($token, $tokens, true)) {
        $checks[] = ['key' => 'token_ok', 'state' => 'ok'];
    } elseif ($tokens) {
        $checks[] = ['key' => 'token_other', 'state' => 'fail', 'value' => $tokens[0]];
    } else {
        $checks[] = ['key' => 'token_missing', 'state' => 'fail'];
    }

    $isThankYou = preg_match('/orbitra_conversion\s*=/i', $body) === 1;
    $checks[] = ['key' => $isThankYou ? 'mode_thankyou' : 'mode_landing', 'state' => 'info'];

    // Pixel ids already pasted by hand: the tracker leaves those pages alone.
    foreach ($summary['pixels'] as $p) {
        if ($p['browser'] && $p['pixel_id'] !== '' && str_contains($body, $p['pixel_id'])) {
            $checks[] = ['key' => 'pasted', 'state' => 'warn', 'value' => $p['pixel_id']];
        }
    }
    if (!array_filter($summary['pixels'], static fn($p) => $p['browser']) && !$summary['link_params']) {
        $checks[] = ['key' => 'no_pixels', 'state' => 'info'];
    }

    $out['checks'] = $checks;
    $out['ok'] = $hasScript && $token !== '' && in_array($token, $tokens, true);
    return $out;
}
