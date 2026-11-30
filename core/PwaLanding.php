<?php
/**
 * PwaLanding — generator of static PWA landings (a Google Play style store page).
 *
 * A PWA landing is a plain `landings` row (type 'local') whose config_json
 * carries the `pwa` key. generate() renders that config into three static
 * files inside the landing dir:
 *
 *   index.html            — the store page itself; serve-time placeholders
 *                           ({subid}, {lp_url}) are replaced by the lander
 *                           route on every request, never baked in: the
 *                           service worker serves navigations network-first,
 *                           so a cached page can never pin a stale click.
 *   manifest.webmanifest  — name/icon/start_url/scope "./", display standalone.
 *   sw.js                 — scope defaults to /lander/<slug>/ (the script's own
 *                           directory), so it never touches the admin panel's
 *                           root sw.js or any other landing on the domain.
 *
 * Why the click flow redirects to /lander/<slug>/ instead of serving the page
 * inline at the domain root: Chrome only offers the install prompt when the
 * page is inside the manifest scope, and the scope is this landing's own
 * folder. The click row, cookies and landing_at are written before the 302.
 *
 * The funnel beacons (intent / install / open) POST nothing — they are
 * 1x1-pixel GETs to /pixel.gif?action=pwa&kind=...&subid=<click id>; the
 * click row is the dedup gate on the server side.
 */

class PwaLanding
{
    /**
     * Bumped whenever the rendered output changes meaningfully (layout, bug
     * fixes in the markup). Embedded as a meta marker into every generated
     * page; the lander route regenerates stale statics on the next view, so
     * renderer upgrades reach already-created PWA landings without a re-save.
     */
    public const RENDERER_VERSION = 22;

    /** Keys the constructor is allowed to persist; everything else is dropped. */
    private static function configKeys(): array
    {
        return [
            'pwa', 'app_name', 'developer', 'category', 'lang', 'icon', 'icon_url',
            'screens', 'description', 'downloads', 'ads_label', 'button_text',
            'version', 'updated', 'tags', 'rating_counts', 'comments',
            'whats_new_enabled', 'whats_new_text', 'support_enabled',
            'support_email', 'support_address', 'verified_badge', 'theme_mode',
            'color_scheme', 'store_style', 'ios_flow', 'preloader', 'bottom_menu', 'show_header',
            'show_share', 'auto_redirect', 'decline_redirect', 'install_redirect', 'push_enabled',
            'app_action', 'app_campaign_id', 'app_screen_type', 'app_screen_title', 'app_screen_text', 'app_screen_button',
            'app_screen_image', 'app_screen_custom_html', 'app_screen_custom_js',
            'custom_css', 'custom_head_code', 'custom_body_code', 'custom_js',
            'animation_glow', 'show_live_badge', 'sound_enabled', 'vibration_enabled',
            'action_target', 'action_campaign_id', 'action_url',
            'inapp_escape', 'rtl', 'poster_video_url', 'funnel',
        ];
    }

    public static function defaultConfig(): array
    {
        return [
            'pwa'                    => true,
            'app_name'               => '',
            'developer'              => '',
            'category'               => 'Casino',
            'lang'                   => 'en',
            'icon'                   => '',
            'icon_url'               => '',
            'screens'                => [],
            'description'            => '',
            'downloads'              => '1M+',
            'ads_label'              => 'Contains ads',
            'button_text'            => 'Install',
            'version'                => '1.0.0',
            'updated'                => '',
            'tags'                   => [],
            'rating_counts'          => [4200, 480, 120, 30, 15],
            'comments'               => [],
            'whats_new_enabled'      => false,
            'whats_new_text'         => '',
            'support_enabled'        => false,
            'support_email'          => '',
            'support_address'        => '',
            'verified_badge'         => true,
            'theme_mode'             => 'light',
            'color_scheme'           => 'green',
            'store_style'            => 'auto',
            'push_enabled'           => false,
            'ios_flow'               => 'default',
            'preloader'              => true,
            'bottom_menu'            => false,
            'show_header'            => true,
            'show_share'             => false,
            'auto_redirect'          => 0,
            'decline_redirect'       => 0,
            'install_redirect'       => 0,
            'animation_glow'         => true,
            'show_live_badge'        => true,
            'sound_enabled'          => true,
            'vibration_enabled'      => true,
            'app_action'             => 'store',
            'app_screen_type'        => 'lobby',
            'app_screen_title'       => '',
            'app_screen_text'        => '',
            'app_screen_button'      => 'Play now',
            'app_screen_image'       => '',
            'app_screen_custom_html' => '',
            'app_screen_custom_js'   => '',
            'app_campaign_id'        => 0,
            'custom_css'             => '',
            'custom_head_code'       => '',
            'custom_body_code'       => '',
            'custom_js'              => '',
            'action_target'          => 'to_offer',
            'action_campaign_id'     => 0,
            'action_url'             => '',
            'rtl'                    => false,
            'poster_video_url'       => '',
            // Auto-leave the FB/IG/TikTok in-app browser into a real one
            // (Android intent://, iOS 17+ x-safari-https://). On by default:
            // PWAs cannot be installed inside a webview, so every webview
            // visitor is a guaranteed funnel loss without it. The escape URL
            // carries the click id, so the real browser continues the SAME
            // click (index.php reads &subid= when the cookie jar is empty).
            'inapp_escape'           => true,
            // The in-browser funnel: ordered screen steps (the first enabled
            // one is what a cold visitor sees first). Legacy configs have no
            // funnel key — normalizeFunnel() synthesizes [store] for them.
            'funnel'                 => [['id' => 'store', 'type' => 'store', 'enabled' => true]],
        ];
    }

    /** Decode a landings.config_json value into a normalized config array. */
    public static function configFromRow(array $landingRow): array
    {
        $decoded = json_decode((string) ($landingRow['config_json'] ?? ''), true);
        if (!is_array($decoded) || empty($decoded['pwa'])) {
            return [];
        }
        return self::normalizeConfig($decoded);
    }

    public static function isPwa(array $landingRow): bool
    {
        return self::configFromRow($landingRow) !== [];
    }

    /** Whitelist + coerce: the generator must survive any hand-edited JSON. */
    public static function normalizeConfig($config): array
    {
        if (!is_array($config) || empty($config['pwa'])) {
            return [];
        }
        $c = array_intersect_key($config, array_flip(self::configKeys()));
        $d = self::defaultConfig();
        foreach ($d as $k => $v) {
            if (!array_key_exists($k, $c) || $c[$k] === null) {
                $c[$k] = $v;
            }
        }
        foreach (['screens', 'tags'] as $listKey) {
            $c[$listKey] = array_values(array_filter(array_map(
                static fn ($v) => is_scalar($v) ? (string) $v : '',
                is_array($c[$listKey]) ? $c[$listKey] : []
            )));
        }
        if (!is_array($c['rating_counts'])) {
            $c['rating_counts'] = $d['rating_counts'];
        }
        $c['rating_counts'] = array_pad(array_slice(array_map('intval', $c['rating_counts']), 0, 5), 5, 0);
        if (!is_array($c['comments'])) {
            $c['comments'] = [];
        }
        $clean = [];
        foreach ($c['comments'] as $cm) {
            if (!is_array($cm)) {
                continue;
            }
            $clean[] = [
                'name'   => (string) ($cm['name'] ?? ''),
                'text'   => (string) ($cm['text'] ?? ''),
                'stars'  => max(1, min(5, (int) ($cm['stars'] ?? 5))),
                'likes'  => max(0, (int) ($cm['likes'] ?? 0)),
                'date'   => (string) ($cm['date'] ?? ''),
                'reply'  => (string) ($cm['reply'] ?? ''),
            ];
        }
        $c['comments'] = $clean;
        foreach (['preloader', 'bottom_menu', 'show_header', 'show_share', 'support_enabled', 'whats_new_enabled', 'verified_badge', 'push_enabled'] as $bKey) {
            $c[$bKey] = !empty($c[$bKey]);
        }
        foreach (['auto_redirect', 'decline_redirect', 'install_redirect'] as $tKey) {
            $c[$tKey] = max(0, min(180, (int) $c[$tKey]));
        }
        $c['icon_url'] = is_string($c['icon_url'] ?? null) ? trim($c['icon_url']) : '';
        if (!in_array($c['theme_mode'], ['light', 'dark'], true)) {
            $c['theme_mode'] = 'light';
        }
        if (!in_array($c['store_style'], ['auto', 'google_play', 'app_store'], true)) {
            $c['store_style'] = 'auto';
        }
        // What the INSTALLED app does when opened (the store page is only the
        // pre-install face): store = keep showing the listing, offer =
        // straight redirect into the funnel, campaign = redirect into a chosen
        // campaign (its streams/rotation distribute the traffic), screen = a
        // custom in-app screen with a CTA into the funnel.
        if (!in_array($c['app_action'], ['store', 'offer', 'screen', 'campaign'], true)) {
            $c['app_action'] = 'store';
        }
        $c['app_campaign_id'] = max(0, (int) ($c['app_campaign_id'] ?? 0));
        $c['app_screen_type'] = (string) ($c['app_screen_type'] ?? 'lobby');
        if (!in_array($c['app_screen_type'], ['lobby', 'slot', 'wheel', 'custom'], true)) {
            $c['app_screen_type'] = 'lobby';
        }
        $c['app_screen_custom_html'] = (string) ($c['app_screen_custom_html'] ?? '');
        $c['app_screen_custom_js']   = (string) ($c['app_screen_custom_js'] ?? '');
        $c['custom_css']             = (string) ($c['custom_css'] ?? '');
        $c['custom_head_code']       = (string) ($c['custom_head_code'] ?? '');
        $c['custom_body_code']       = (string) ($c['custom_body_code'] ?? '');
        $c['custom_js']              = (string) ($c['custom_js'] ?? '');
        $c['animation_glow']         = (bool) ($c['animation_glow'] ?? true);
        $c['show_live_badge']        = (bool) ($c['show_live_badge'] ?? true);
        $c['sound_enabled']          = (bool) ($c['sound_enabled'] ?? true);
        $c['vibration_enabled']      = (bool) ($c['vibration_enabled'] ?? true);
        $c['inapp_escape']           = (bool) ($c['inapp_escape'] ?? true);
        // RTL for Arabic/Hebrew/Farsi geos (stage 4.3): dir="rtl" on <html>;
        // poster_video_url swaps the store screen's static icon block for a
        // looping <video> from the media library (creative library picker).
        $c['rtl']                     = (bool) ($c['rtl'] ?? false);
        $c['poster_video_url']        = trim((string) ($c['poster_video_url'] ?? ''));

        $c['action_target'] = (string) ($c['action_target'] ?? 'to_offer');
        if (!in_array($c['action_target'], ['to_offer', 'to_campaign', 'to_url', 'not_found'], true)) {
            $c['action_target'] = 'to_offer';
        }
        $c['action_campaign_id'] = max(0, (int) ($c['action_campaign_id'] ?? 0));
        $c['action_url'] = trim((string) ($c['action_url'] ?? ''));

        if (!in_array($c['ios_flow'], ['default', 'instruction'], true)) {
            $c['ios_flow'] = 'instruction';
        }
        $schemes = array_keys(self::colorSchemes());
        if (!in_array($c['color_scheme'], $schemes, true)) {
            $c['color_scheme'] = 'green';
        }
        $c['funnel'] = self::normalizeFunnel($c['funnel'] ?? null);
        return $c;
    }

    /** Screens a flow step of type "screen" may use. */
    public const FLOW_TEMPLATES = ['lobby', 'slot', 'wheel', 'custom'];

    /** How many operator-defined ("screen") steps one funnel may hold. */
    public const FLOW_MAX_SCREENS = 5;

    /**
     * Validate the funnel step list. Absent/invalid → legacy default ([store]):
     * every pre-funnel config keeps rendering exactly what it rendered before.
     * The generator must survive hand-edited JSON like the rest of the config.
     */
    private static function normalizeFunnel($funnel): array
    {
        $default = [['id' => 'store', 'type' => 'store', 'enabled' => true]];
        if (!is_array($funnel)) {
            return $default;
        }
        $clean = [];
        $seenIds = [];
        $seenBuiltin = [];
        $screens = 0;
        foreach ($funnel as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $type = (string) ($raw['type'] ?? '');
            if (!in_array($type, ['store', 'instructions', 'push', 'screen'], true)) {
                continue;
            }
            if ($type !== 'screen') {
                // One listing, one instructions screen, one push card.
                if (isset($seenBuiltin[$type])) {
                    continue;
                }
                $seenBuiltin[$type] = true;
                $id = $type;
            } else {
                if ($screens >= self::FLOW_MAX_SCREENS) {
                    continue;
                }
                $id = (string) ($raw['id'] ?? '');
                if (preg_match('/^[a-z0-9_]{1,32}$/', $id) !== 1 || isset($seenIds[$id]) || in_array($id, ['store', 'instructions', 'push'], true)) {
                    $id = 'scr_' . ($screens + 1) . '_' . substr(bin2hex(random_bytes(3)), 0, 4);
                }
                while (isset($seenIds[$id])) {
                    $id .= 'x';
                }
                $screens++;
            }
            $seenIds[$id] = true;
            $step = ['id' => $id, 'type' => $type, 'enabled' => !empty($raw['enabled'])];
            if ($type === 'screen') {
                $template = (string) ($raw['template'] ?? 'lobby');
                if (!in_array($template, self::FLOW_TEMPLATES, true)) {
                    $template = 'lobby';
                }
                $step['template'] = $template;
                foreach (['title', 'text', 'button', 'image'] as $key) {
                    $step[$key] = mb_substr(trim((string) ($raw[$key] ?? '')), 0, 300);
                }
                $step['image'] = (string) ($raw['image'] ?? '');
                // Raw HTML/JS: rendered verbatim inside the step's own section,
                // same trust level as the existing custom screen fields.
                $step['custom_html'] = (string) ($raw['custom_html'] ?? '');
                $step['custom_js'] = (string) ($raw['custom_js'] ?? '');
                foreach (['custom_html', 'custom_js'] as $key) {
                    if (strlen($step[$key]) > 65536) {
                        $step[$key] = substr($step[$key], 0, 65536);
                    }
                }
            }
            $clean[] = $step;
        }
        return $clean === [] ? $default : $clean;
    }

    public static function colorSchemes(): array
    {
        return [
            'green'  => '#01875f',
            'blue'   => '#1a73e8',
            'purple' => '#7c4dff',
            'red'    => '#d93025',
            'orange' => '#e8710a',
            'pink'   => '#d01884',
        ];
    }

    /**
     * Render config → static files in the landing dir. Only writes the three
     * owned files; uploaded images referenced by the config live beside them.
     *
     * @return array list of written file names
     * @throws RuntimeException when the landing dir cannot be resolved/created
     */
    public static function generate(PDO $pdo, int $landingId): array
    {
        require_once __DIR__ . '/landing_path.php';
        $stmt = $pdo->prepare("SELECT id, config_json FROM landings WHERE id = ? LIMIT 1");
        $stmt->execute([$landingId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException("Landing #$landingId not found");
        }
        $config = self::configFromRow($row);
        if ($config === []) {
            throw new RuntimeException("Landing #$landingId has no PWA config");
        }

        $dir = orbitraLandingDir($pdo, $landingId);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            throw new RuntimeException("Cannot create landing dir: $dir");
        }

        // Screens that actually exist on disk — a media-library URL (leading
        // '/') lives outside this dir and is kept as-is; a config referencing
        // a deleted local file must not ship broken strips.
        $config['screens'] = array_values(array_filter(
            $config['screens'],
            static function ($f) use ($dir) {
                if ($f === '') {
                    return false;
                }
                return $f[0] === '/' || is_file($dir . '/' . $f);
            }
        ));
        // Icon: media-library URL wins; legacy relative filename must exist.
        $config['icon'] = ($config['icon'] !== '' && is_file($dir . '/' . $config['icon']))
            ? $config['icon']
            : '';
        if ($config['icon_url'] !== '' && $config['icon_url'][0] !== '/') {
            $config['icon_url'] = '';
        }

        $files = [
            'index.html'           => self::renderIndex($config, $landingId),
            'manifest.webmanifest' => self::renderManifest($config, $dir),
            'sw.js'                => self::renderSw($landingId, $config),
        ];
        foreach ($files as $name => $content) {
            if (@file_put_contents($dir . '/' . $name, $content) === false) {
                throw new RuntimeException("Cannot write $name into $dir");
            }
        }
        return array_keys($files);
    }

    /**
     * Render a config into standalone preview HTML for the constructor's live
     * pane. The exact production renderer runs — preview must never drift
     * from what generate() ships — with two neutralizations: the click macros
     * become inert ({subid} → '' keeps beacons silent, {lp_url} → '#' keeps
     * the redirect timers harmless inside the admin iframe) and, for the iOS
     * view, the UA-gated instruction overlay is forced via a flag the
     * generated script understands.
     *
     * Unlike generate() this performs NO disk checks: icon/screens entries are
     * rendered as configured so the operator sees the draft, not the filter.
     */
    public static function renderPreview(array $config, string $platform = 'auto', string $view = 'auto'): string
    {
        $c = self::normalizeConfig($config);
        if ($c === []) {
            throw new InvalidArgumentException('Invalid PWA config');
        }
        $html = self::renderIndex($c, 0);
        $html = str_replace('{subid}', '', $html);
        $html = str_replace('{lp_url}', '#', $html);
        $html = str_replace(['{clickid}', '{token}', '{offer}', '{sub_id}'], '#', $html);
        // No VAPID in preview: the subscribe screen stays hidden, the page is
        // about looks, not about collecting subscriptions from the operator.
        $html = str_replace('{vapid_public}', '', $html);
        if ($platform === 'ios') {
            // The flag must exist BEFORE the store-picking script in <head>
            // executes: appending it at the end left data-store on
            // google_play, so both preview toggles showed the same layout.
            // Injected this early it also drives the install-button behavior
            // (instruction overlay instead of the native prompt).
            $html = preg_replace(
                '/<head[^>]*>/i',
                "$0\n<script>window.__PWA_FORCE_IOS = true;</script>",
                $html,
                1
            );
        }
        if ($view === 'screen' || ($view === 'auto' && ($c['app_action'] ?? '') === 'screen')) {
            $html = preg_replace(
                '/<head[^>]*>/i',
                "$0\n<script>window.__PWA_FORCE_APP_SCREEN = true;</script>",
                $html,
                1
            );
        }
        // Preview forcing: 'store' or any funnel step id opens the page on
        // that exact screen. 'screen' is already handled above via
        // __PWA_FORCE_APP_SCREEN; 'auto' lets the page pick its own first step
        // (the production cold-visit behaviour), so both are skipped here.
        if ($view !== 'auto' && $view !== 'screen'
            && preg_match('/^[a-z0-9_]{1,32}$/', $view) === 1) {
            $html = preg_replace(
                '/<head[^>]*>/i',
                "$0\n<script>window.__PWA_FORCE_SCREEN = " . json_encode($view) . ";</script>",
                $html,
                1
            );
        }
        return $html;
    }

    // ------------------------------------------------------------------
    // Rendering
    // ------------------------------------------------------------------

    private static function esc(?string $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }

    /**
     * Buckets follow the frontend/editor convention: index 0 = 5-star count,
     * index 4 = 1-star count. Weighing index $i with $i stars instead would
     * flip every listing's average to ~1.2 and make the histogram upside down.
     */
    private static function ratingAvg(array $counts): float
    {
        $sum = 0;
        $total = 0;
        for ($i = 0; $i < 5; $i++) {
            $n = (int) ($counts[$i] ?? 0);
            $sum += $n * (5 - $i);
            $total += $n;
        }
        return $total > 0 ? round($sum / $total, 1) : 0.0;
    }

    private static function ratingTotal(array $counts): int
    {
        return array_sum(array_map('intval', $counts));
    }

    private static function starsSvg(float $avg, string $color, int $size = 14): string
    {
        $full = (int) floor($avg);
        $half = ($avg - $full) >= 0.5 ? 1 : 0;
        $out = '';
        for ($i = 1; $i <= 5; $i++) {
            $fill = $i <= $full ? 1 : ($i === $full + 1 && $half ? 0.5 : 0);
            $id = 'hs' . $i . '_' . mt_rand();
            $out .= '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24"><defs><linearGradient id="' . $id . '">'
                . '<stop offset="' . ($fill * 100) . '%" stop-color="' . $color . '"/>'
                . '<stop offset="' . ($fill * 100) . '%" stop-color="rgba(128,128,128,.35)"/>'
                . '</linearGradient></defs>'
                . '<path fill="url(#' . $id . ')" d="M12 17.3l6.2 3.7-1.7-7 5.5-4.7-7.2-.6L12 2 9.2 8.7 2 9.3l5.5 4.7-1.7 7z"/></svg>';
        }
        return $out;
    }

    private static function iconSrc(array $c): string
    {
        return $c['icon_url'] !== '' ? $c['icon_url'] : $c['icon'];
    }

    private static function iconMime(string $src): string
    {
        return str_ends_with(strtolower($src), '.webp') ? 'image/webp' : 'image/png';
    }

    /**
     * Manifest screenshots for Chrome's rich install sheet. The store strip's
     * shot list is reused: every entry that resolves to a readable local file
     * (a relative name inside the landing dir, or a web-root path such as
     * /uploads/media/... or /assets/pwa-presets/...) and passes Chrome's sheet
     * constraints is declared; everything else is skipped so one bad shot
     * cannot knock the whole sheet back to the plain prompt.
     */
    private static function manifestScreenshots(array $c, string $dir): array
    {
        $root = dirname(__DIR__);
        $out = [];
        foreach ($c['screens'] as $src) {
            if (!is_string($src) || $src === '' || preg_match('#^[a-z][a-z0-9+.-]*://#i', $src) === 1) {
                continue;
            }
            $path = null;
            if ($src[0] === '/') {
                $norm = (string) preg_replace('#/+#', '/', $src);
                if (strpos($norm, '/../') !== false || strpos($norm, '/./') !== false) {
                    continue;
                }
                if (is_file($root . $norm)) {
                    $path = $root . $norm;
                }
            } elseif (is_file($dir . '/' . $src)) {
                $path = $dir . '/' . $src;
            }
            if ($path === null) {
                continue;
            }
            // getimagesize() reads the header only and needs no GD — the same
            // gate the media library upload already trusts.
            $info = @getimagesize($path);
            if (!is_array($info) || (int) ($info[0] ?? 0) < 1 || (int) ($info[1] ?? 0) < 1) {
                continue;
            }
            $w = (int) $info[0];
            $h = (int) $info[1];
            // Chrome's rich-install constraints: every side 320..3840px and
            // the longer side at most 2.3x the shorter.
            if ($w < 320 || $h < 320 || $w > 3840 || $h > 3840 || max($w, $h) > 2.3 * min($w, $h)) {
                continue;
            }
            $out[] = [
                'src'         => $src,
                'sizes'       => $w . 'x' . $h,
                'type'        => (string) ($info['mime'] ?? 'image/png'),
                'form_factor' => $h >= $w ? 'narrow' : 'wide',
            ];
        }
        return $out;
    }

    private static function renderManifest(array $c, string $dir): string
    {
        $scheme = self::colorSchemes()[$c['color_scheme']] ?? '#01875f';
        $bg = $c['theme_mode'] === 'dark' ? '#0f1114' : '#ffffff';
        $appName = $c['app_name'] !== '' ? $c['app_name'] : 'App';
        $icons = [];
        $iconSrc = self::iconSrc($c);
        if ($iconSrc !== '') {
            // The same file declared at both standard sizes plus a maskable
            // slot: Android crops maskable icons into the round launcher
            // shape, and a 192 entry stops older devices from upscaling.
            // There is no GD in the runtime to downscale for real, so the
            // source PNG is declared as-is — browsers scale, and Chrome
            // accepts a size mismatch rather than dropping the icon.
            $mime = self::iconMime($iconSrc);
            $icons = [
                [
                    'src'     => $iconSrc,
                    'sizes'   => '192x192',
                    'type'    => $mime,
                    'purpose' => 'any',
                ],
                [
                    'src'     => $iconSrc,
                    'sizes'   => '512x512',
                    'type'    => $mime,
                    'purpose' => 'any',
                ],
                [
                    'src'     => $iconSrc,
                    'sizes'   => '512x512',
                    'type'    => $mime,
                    'purpose' => 'maskable',
                ],
            ];
        }
        // id + display_override + screenshots + description feed Chrome's rich
        // install sheet (Android 94+, desktop 105+): with them the native
        // prompt becomes a store-like card with shots and copy instead of a
        // bare icon+name line. The description macros resolve exactly like
        // the page copy so the two can never disagree.
        $manifest = [
            'id'               => './',
            'name'             => $appName,
            'short_name'       => mb_substr($appName, 0, 12),
            'lang'             => $c['lang'],
            'start_url'        => './',
            'scope'            => './',
            'display'          => 'standalone',
            'display_override' => ['standalone', 'minimal-ui', 'browser'],
            'orientation'      => 'portrait',
            'background_color' => $bg,
            'theme_color'      => $scheme,
            'icons'            => $icons,
        ];
        $description = str_replace(
            ['{value}', '{value1}', '{value2}'],
            [$appName, $c['developer'], $c['developer']],
            (string) $c['description']
        );
        if ($description !== '') {
            $manifest['description'] = $description;
        }
        $screenshots = self::manifestScreenshots($c, $dir);
        if ($screenshots !== []) {
            $manifest['screenshots'] = $screenshots;
        }
        return json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    }

    private static function renderSw(int $landingId, array $c = []): string
    {
        $cache = 'orbitra-pwa-' . (int) $landingId . '-v' . time();
        // The SW is generated per landing, so visitor-facing strings can be
        // baked in the landing's own language at render time — same dict the
        // store page uses. Defaults keep a hand-called renderSw() (tests)
        // self-sufficient.
        $dict = self::langDict();
        $lang = isset($c['lang'], $dict[$c['lang']]) ? $c['lang'] : 'en';
        $t = $dict[$lang];
        $scheme = self::colorSchemes()[$c['color_scheme'] ?? 'green'] ?? '#01875f';
        $offlineHtml = '<!DOCTYPE html><html lang="' . self::esc($lang) . '"' . (!empty($c['rtl']) ? ' dir="rtl"' : '') . '><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . self::esc($t['offline_title']) . '</title>'
            . '<style>body{margin:0;font-family:Roboto,-apple-system,\'Segoe UI\',Arial,sans-serif;background:#0d1117;color:#fff;min-height:100vh;display:flex;align-items:center;justify-content:center;text-align:center}'
            . '.o-card{padding:32px 24px;max-width:340px}.o-card h1{font-size:18px;margin:0 0 8px;font-weight:600}'
            . '.o-card p{font-size:14px;line-height:1.5;color:rgba(255,255,255,.65);margin:0 0 20px}'
            . '.o-card button{background:' . self::esc($scheme) . ';color:#fff;border:none;border-radius:22px;padding:12px 32px;font-size:15px;font-weight:500;cursor:pointer}</style>'
            . '</head><body><div class="o-card"><h1>' . self::esc($t['offline_title']) . '</h1>'
            . '<p>' . self::esc($t['offline_text']) . '</p>'
            . '<button type="button" onclick="location.reload()">' . self::esc($t['offline_retry']) . '</button>'
            . '</div></body></html>';
        $sw = <<<'SW'
// Generated by Orbitra. Scope = this landing's own directory (the script's
// folder), so it never controls the admin panel or a sibling landing.
var CACHE = '__CACHE__';
var OFFLINE_HTML = __OFFLINE_HTML__;
var UNSUB = __UNSUB__;
var UNSUBED = __UNSUBED__;
var UNSUBED_TEXT = __UNSUBED_TEXT__;
self.addEventListener('install', function (e) { self.skipWaiting(); });
self.addEventListener('activate', function (e) {
    e.waitUntil(clients.claim().then(function () {
        // Belt and braces. If permission is ALREADY granted when this worker
        // activates, repair the subscription without being asked: it costs one
        // local check, and it means a page that navigated to the offer before
        // it could hand the job over does not leave the base empty. No subid
        // here, so the row lands without click attribution — the next open's
        // handover supplies it, and the ingest upserts on endpoint.
        var pm = self.registration.pushManager;
        if (!pm || !pm.permissionState) return;
        return pm.permissionState({ userVisibleOnly: true }).then(function (state) {
            if (state !== 'granted') return;
            return orbitraSubscribe('', '');
        }).catch(function () {});
    }));
});
self.addEventListener('fetch', function (e) {
    var req = e.request;
    if (req.method !== 'GET') return;
    var url = new URL(req.url);
    if (url.origin !== location.origin) return;
    var accepts = req.headers.get('accept') || '';
    if (req.mode === 'navigate' || accepts.indexOf('text/html') !== -1) {
        // Navigations always go to the network: the served HTML carries the
        // fresh click macros ({subid}/{lp_url}). Offline serves a dedicated
        // page, NOT the cached listing — a stale listing would beacon a stale
        // subid into the funnel and its CTA dies on the next redirect anyway;
        // the page's Retry button reloads the moment the network returns.
        e.respondWith(fetch(req).catch(function () {
            return new Response(OFFLINE_HTML, { headers: { 'Content-Type': 'text/html; charset=utf-8' } });
        }));
        return;
    }
    e.respondWith(caches.open(CACHE).then(function (cache) {
        return cache.match(req).then(function (hit) {
            if (hit) return hit;
            return fetch(req).then(function (res) {
                if (res && res.ok && url.href.indexOf(self.registration.scope) === 0) {
                    cache.put(req, res.clone());
                }
                return res;
            });
        });
    }));
});
// The worker MUST own a push listener or the browser discards every message
// the sender delivers — a subscription without this handler receives pushes
// that are never displayed. Payload shape = core/PushSender.php:
// { title, body, icon, image, tag, renotify, data: { url, message_id, subid, sid } }.
self.addEventListener('push', function (e) {
    var data = {};
    try { data = e.data ? e.data.json() : {}; } catch (err) { data = {}; }
    var d = (data && data.data) || {};
    var opts = {
        body: data.body || '',
        tag: data.tag || 'orbitra',
        renotify: true,
        // data passthrough: the click handler beacons kind=pushclick with
        // these ids so a tap lands on the click row AND the push_sends row.
        data: {
            url: d.url || './',
            subid: d.subid || '',
            mid: d.message_id || 0,
            sid: d.sid || 0
        },
        // The tray's unsubscribe shortcut. iOS ignores actions (tapping the
        // notification itself still opens); Android Chrome shows the button.
        actions: [{ action: 'unsub', title: UNSUB }]
    };
    if (data.icon) opts.icon = data.icon;
    if (data.image) opts.image = data.image;
    // "Shown" beacon: showNotification below is what puts the notification on
    // the device, so this moment IS the view event of the delivery funnel
    // (stage 2.3) — the server counts push_sends.viewed_at from it, and
    // shown% = views/sent becomes honest. Fails silently: a beacon lost to a
    // flaky network must never cost the visitor their notification.
    var viewPing = (opts.data.sid && opts.data.mid)
        ? fetch('/pixel.gif?action=pushview&mid=' + encodeURIComponent(opts.data.mid)
            + '&sid=' + encodeURIComponent(opts.data.sid)
            + '&_=' + Date.now(), { credentials: 'omit' }).catch(function () {})
        : null;
    e.waitUntil(Promise.all([
        self.registration.showNotification(data.title || '', opts)
    ].concat(viewPing ? [viewPing] : [])));
});
self.addEventListener('notificationclick', function (e) {
    var d = e.notification.data || {};
    e.notification.close();
    if (e.action === 'unsub') {
        // "Unsubscribe" in the tray: deactivate THIS browser's subscription
        // server-side (idempotent — the endpoint is the key), then confirm
        // with one quiet notification. No navigation: the visitor stays
        // wherever they are.
        e.waitUntil(self.registration.pushManager.getSubscription().then(function (sub) {
            if (!sub) return null;
            return fetch('/push_unsubscribe', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ endpoint: sub.endpoint })
            });
        }).then(function (res) {
            if (!res || !res.ok) return null;
            return self.registration.showNotification(UNSUBED, { body: UNSUBED_TEXT, tag: 'orbitra-unsub' });
        }).catch(function () {}));
        return;
    }
    var url = d.url || './';
    // A tap on the notification = a push click. The beacon rides ahead of the
    // focus/open so it always leaves the browser (waitUntil), and the server
    // throttles to one count per 10 minutes per click — a notification the
    // visitor keeps reopening must not pump the counter.
    var ping = d.subid
        ? fetch('/pixel.gif?action=pwa&kind=pushclick&subid=' + encodeURIComponent(d.subid)
            + '&mid=' + encodeURIComponent(d.mid || 0)
            + '&sid=' + encodeURIComponent(d.sid || 0)
            + '&_=' + Date.now(), { credentials: 'omit' }).catch(function () {})
        : Promise.resolve();
    e.waitUntil(ping.then(function () {
        return self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
            for (var i = 0; i < list.length; i++) {
                var client = list[i];
                if ('focus' in client) {
                    client.focus();
                    if (url && url !== './' && 'navigate' in client) {
                        try { client.navigate(url); } catch (err) {}
                    }
                    return;
                }
            }
            return self.clients.openWindow(url);
        });
    }));
});
// ---------------------------------------------------------------------------
// Subscription ownership lives HERE, not in the page.
//
// The page used to hold pushManager.subscribe() itself and wait for it before
// sending the visitor to the offer. That is a race the page always loses: the
// app action navigates this document away, and the navigation aborts the
// in-flight subscribe. Raising the page's fail-safe (10s -> 45s) only widened
// the window; production still lost every iOS subscriber to it. A worker is
// not tied to a document, so it can finish the subscribe and post it while the
// visitor is already on the offer domain. On iOS it also sidesteps the
// transient-activation rule that binds subscribe() to a user gesture.
//
// {vapid_public} is substituted at serve time by the asset server
// (orbitraStreamSwFile), never baked into the stored statics, so a key
// rotation reaches already-installed PWAs on the next worker check.
var VAPID = '{vapid_public}';
function vapidUsable() { return /^[A-Za-z0-9_-]{80,120}$/.test(VAPID); }
function urlB64ToU8(b64) {
    var raw = atob(b64.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((b64.length + 3) % 4));
    var arr = new Uint8Array(raw.length);
    for (var i = 0; i < raw.length; i++) arr[i] = raw.charCodeAt(i);
    return arr;
}
// A subscription is bound to the VAPID key it was created with: after a key
// rotation in the panel it keeps 403-ing forever, so it reads as a miss and is
// replaced rather than re-sent.
function swKeyMatches(sub) {
    try {
        var have = sub.options && sub.options.applicationServerKey;
        if (!have) return false;
        var a = new Uint8Array(have);
        var b = urlB64ToU8(VAPID);
        if (a.length !== b.length) return false;
        for (var i = 0; i < a.length; i++) { if (a[i] !== b[i]) return false; }
        return true;
    } catch (e) { return false; }
}
// The worker reports its own outcome. The page cannot: it is navigating away
// at that exact moment, and its beacon dies with it — which is precisely why
// a fired fail-safe left push_fail_reason NULL and left us blind.
function swBeacon(kind, reason, subid) {
    if (!subid) return Promise.resolve();
    var url = '/pixel.gif?action=pwa&kind=' + encodeURIComponent(kind)
        + (reason ? '&reason=' + encodeURIComponent(reason) : '')
        + '&subid=' + encodeURIComponent(subid) + '&_=' + Date.now();
    return fetch(url, { credentials: 'omit' }).then(function () {}).catch(function () {});
}
function orbitraSubscribe(subid, lang) {
    if (!vapidUsable()) { return swBeacon('pushfail', 'nokey', subid).then(function () { return false; }); }
    if (!self.registration.pushManager) { return swBeacon('pushfail', 'unsupported', subid).then(function () { return false; }); }
    return self.registration.pushManager.getSubscription().then(function (sub) {
        if (sub && !swKeyMatches(sub)) { return sub.unsubscribe().then(function () { return null; }); }
        return sub;
    }).then(function (sub) {
        if (sub) return sub;
        return self.registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: urlB64ToU8(VAPID) });
    }).then(function (sub) {
        var s = sub.toJSON();
        // The subscriber's own clock zone (stage 2.5): "send at local time"
        // and the quiet hours are computed against it. Intl works in workers;
        // a refused/absent Intl degrades to an empty string → server falls
        // back to the geo-derived zone.
        var tz = '';
        try { tz = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) {}
        return fetch('/push_subscribe?lang=' + encodeURIComponent(lang || ''), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ subid: subid || '', endpoint: s.endpoint, keys: s.keys, expirationTime: s.expirationTime || null, tz: tz })
        }).then(function (res) {
            // res.ok, not "the fetch settled": the ingest answers 400 on a
            // malformed key pair, and treating that as success burned the one
            // prompt this browser had while storing nothing.
            if (res && res.ok) return true;
            return swBeacon('pushfail', 'http' + ((res && res.status) || 0), subid).then(function () { return false; });
        });
    }).catch(function (err) {
        var why = (err && err.name) ? String(err.name).slice(0, 24) : 'error';
        return swBeacon('pushfail', why, subid).then(function () { return false; });
    });
}
// The page hands the job over and leaves immediately; waitUntil keeps this
// worker alive until the subscribe and the POST are done.
self.addEventListener('message', function (e) {
    var d = e.data || {};
    if (!d || d.type !== 'orbitra-subscribe') return;
    var port = (e.ports && e.ports[0]) || null;
    e.waitUntil(orbitraSubscribe(d.subid || '', d.lang || '').then(function (ok) {
        if (!port) return;
        try { port.postMessage({ type: 'orbitra-subscribe-result', ok: !!ok }); } catch (err) {}
    }));
});
// The browser rotating the subscription on its own (key expiry, permission
// re-grant) runs the same path — without it the device silently drops out of
// the base. No subid here: the ingest upserts on endpoint and leaves clicks
// alone.
self.addEventListener('pushsubscriptionchange', function (e) {
    e.waitUntil(orbitraSubscribe('', ''));
});
SW;
        return str_replace(
            ['__CACHE__', '__OFFLINE_HTML__', '__UNSUB__', '__UNSUBED__', '__UNSUBED_TEXT__'],
            [
                $cache,
                json_encode($offlineHtml, JSON_UNESCAPED_UNICODE),
                json_encode($t['unsub'], JSON_UNESCAPED_UNICODE),
                json_encode($t['unsubed_title'], JSON_UNESCAPED_UNICODE),
                json_encode($t['unsubed_text'], JSON_UNESCAPED_UNICODE),
            ],
            $sw
        );
    }

    /**
     * Minimal visitor-facing strings for the install instruction overlay & store chrome.
     */
    private static function langDict(): array
    {
        return [
            'en' => [
                0 => 'Install the app', 1 => 'Open this page in Safari', 2 => 'Tap the Share button', 3 => "Tap 'Add to Home Screen'", 4 => 'Launch the app from your home screen', 5 => 'Installing…', 6 => 'Close',
                7 => 'Open the browser menu', 8 => 'Tap "Add to Home screen"', 9 => 'Confirm to install',
                'push_title' => 'Enable notifications', 'push_text' => 'Get bonuses and updates right on your phone', 'push_allow' => 'Allow', 'push_later' => 'Not now',
                'inapp_title' => 'Open this page in your browser', 'inapp_text' => 'Apps can’t be installed from inside this app. Open the link in your browser and tap Install.',
                'inapp_step_ios' => 'Tap the ⋯ button and choose “Open in Safari”', 'inapp_step_android' => 'Tap the ⋮ menu and choose “Open in Chrome”',
                'offline_title' => 'No connection', 'offline_text' => 'This app needs the internet. Check your connection and try again.', 'offline_retry' => 'Retry',
                'unsub' => 'Unsubscribe', 'unsubed_title' => 'Notifications off', 'unsubed_text' => 'You will no longer receive notifications from this app.',
                'get' => 'GET', 'in_app_purchases' => 'In-App Purchases', 'ratings_reviews' => 'Ratings & Reviews', 'see_all' => 'See All',
                'whats_new' => "What's New", 'version_history' => 'Version History', 'version' => 'Version', 'preview' => 'Preview',
                'information' => 'Information', 'provider' => 'Provider', 'size' => 'Size', 'category' => 'Category',
                'compatibility' => 'Compatibility', 'compatibility_val' => 'Works on this iPhone', 'languages' => 'Languages', 'languages_val' => 'English and 6 more',
                'age_rating' => 'Age Rating', 'age_val' => '17+', 'chart_rank' => '#1 in', 'developer_response' => 'Developer Response',
                'ratings_count_label' => 'RATINGS', 'age_label' => 'AGE', 'chart_label' => 'CHART', 'dev_label' => 'DEVELOPER', 'lang_label' => 'LANGUAGE', 'size_label' => 'SIZE',
                'today' => 'Today', 'games' => 'Games', 'apps' => 'Apps', 'arcade' => 'Arcade', 'search' => 'Search', 'about_app' => 'About this app', 'reviews' => 'Reviews', 'support' => 'Support',
                'reviews_label' => 'reviews', 'downloads_label' => 'Downloads', 'more' => 'more', 'less' => 'less'
            ],
            'ru' => [
                0 => 'Установите приложение', 1 => 'Откройте страницу в Safari', 2 => 'Нажмите кнопку «Поделиться»', 3 => 'Выберите «На экран “Домой”»', 4 => 'Запустите приложение с домашнего экрана', 5 => 'Установка…', 6 => 'Закрыть',
                7 => 'Откройте меню браузера', 8 => 'Нажмите «На экран “Домой”»', 9 => 'Подтвердите установку',
                'push_title' => 'Включите уведомления', 'push_text' => 'Получайте бонусы и обновления прямо на телефон', 'push_allow' => 'Разрешить', 'push_later' => 'Не сейчас',
                'inapp_title' => 'Откройте страницу в браузере', 'inapp_text' => 'Установить приложение внутри этого приложения нельзя. Откройте ссылку в браузере и нажмите «Установить».',
                'inapp_step_ios' => 'Нажмите ⋯ и выберите «Открыть в Safari»', 'inapp_step_android' => 'Нажмите меню ⋮ и выберите «Открыть в Chrome»',
                'offline_title' => 'Нет соединения', 'offline_text' => 'Приложению нужен интернет. Проверьте соединение и попробуйте снова.', 'offline_retry' => 'Повторить',
                'unsub' => 'Отписаться', 'unsubed_title' => 'Уведомления отключены', 'unsubed_text' => 'Вы больше не будете получать уведомления от этого приложения.',
                'get' => 'ЗАГРУЗИТЬ', 'in_app_purchases' => 'Встроенные покупки', 'ratings_reviews' => 'Оценки и отзывы', 'see_all' => 'См. все',
                'whats_new' => 'Что нового', 'version_history' => 'История версий', 'version' => 'Версия', 'preview' => 'Предпросмотр',
                'information' => 'Информация', 'provider' => 'Продавец', 'size' => 'Размер', 'category' => 'Категория',
                'compatibility' => 'Совместимость', 'compatibility_val' => 'Работает на этом iPhone', 'languages' => 'Языки', 'languages_val' => 'Русский и еще 6',
                'age_rating' => 'Возраст', 'age_val' => '17+', 'chart_rank' => '#1 в', 'developer_response' => 'Ответ разработчика',
                'ratings_count_label' => 'ОЦЕНОК', 'age_label' => 'ВОЗРАСТ', 'chart_label' => 'ЧАРТ', 'dev_label' => 'РАЗРАБОТЧИК', 'lang_label' => 'ЯЗЫК', 'size_label' => 'РАЗМЕР',
                'today' => 'Сегодня', 'games' => 'Игры', 'apps' => 'Приложения', 'arcade' => 'Arcade', 'search' => 'Поиск', 'about_app' => 'О приложении', 'reviews' => 'Отзывы', 'support' => 'Поддержка',
                'reviews_label' => 'отзывов', 'downloads_label' => 'Загрузок', 'more' => 'ещё', 'less' => 'свернуть'
            ],
            'uk' => [
                0 => 'Встановіть застосунок', 1 => 'Відкрийте сторінку в Safari', 2 => 'Натисніть кнопку «Поділитися»', 3 => 'Виберіть «На екран “Додому”»', 4 => 'Запустіть застосунок з головного екрана', 5 => 'Встановлення…', 6 => 'Закрити',
                7 => 'Відкрийте меню браузера', 8 => 'Натисніть «На екран “Додому”»', 9 => 'Підтвердьте встановлення',
                'push_title' => 'Увімкніть повідомлення', 'push_text' => 'Отримуйте бонуси та новини прямо на телефон', 'push_allow' => 'Дозволити', 'push_later' => 'Не зараз',
                'inapp_title' => 'Відкрийте сторінку в браузері', 'inapp_text' => 'Встановити застосунок усередині цього застосунку неможливо. Відкрийте посилання у браузері та натисніть «Встановити».',
                'inapp_step_ios' => 'Натисніть ⋯ і виберіть «Відкрити в Safari»', 'inapp_step_android' => 'Натисніть меню ⋮ і виберіть «Відкрити в Chrome»',
                'offline_title' => 'Немає з’єднання', 'offline_text' => 'Застосунку потрібен інтернет. Перевірте з’єднання та спробуйте ще раз.', 'offline_retry' => 'Повторити',
                'unsub' => 'Відписатися', 'unsubed_title' => 'Сповіщення вимкнено', 'unsubed_text' => 'Ви більше не отримуватимете сповіщення від цього застосунку.',
                'get' => 'ОТРИМАТИ', 'in_app_purchases' => 'Вбудовані покупки', 'ratings_reviews' => 'Оцінки та відгуки', 'see_all' => 'Див. всі',
                'whats_new' => 'Що нового', 'version_history' => 'Історія версій', 'version' => 'Версія', 'preview' => 'Попередній перегляд',
                'information' => 'Інформація', 'provider' => 'Розробник', 'size' => 'Розмір', 'category' => 'Категорія',
                'compatibility' => 'Сумісність', 'compatibility_val' => 'Працює на цьому iPhone', 'languages' => 'Мови', 'languages_val' => 'Українська та ще 6',
                'age_rating' => 'Вік', 'age_val' => '17+', 'chart_rank' => '#1 в', 'developer_response' => 'Відповідь розробника',
                'ratings_count_label' => 'ОЦІНОК', 'age_label' => 'ВІК', 'chart_label' => 'ЧАРТ', 'dev_label' => 'РОЗРОБНИК', 'lang_label' => 'МОВА', 'size_label' => 'РОЗМІР',
                'today' => 'Сьогодні', 'games' => 'Ігри', 'apps' => 'Додатки', 'arcade' => 'Arcade', 'search' => 'Пошук', 'about_app' => 'Про застосунок', 'reviews' => 'Відгуки', 'support' => 'Підтримка',
                'reviews_label' => 'відгуків', 'downloads_label' => 'Завантажень', 'more' => 'ще', 'less' => 'згорнути'
            ],
            'es' => [
                0 => 'Instala la aplicación', 1 => 'Abre esta página en Safari', 2 => 'Toca el botón Compartir', 3 => 'Toca «Añadir a inicio»', 4 => 'Abre la aplicación desde tu pantalla de inicio', 5 => 'Instalando…', 6 => 'Cerrar',
                7 => 'Abre el menú del navegador', 8 => 'Toca «Añadir a inicio»', 9 => 'Confirma la instalación',
                'push_title' => 'Activa las notificaciones', 'push_text' => 'Recibe bonos y novedades en tu teléfono', 'push_allow' => 'Permitir', 'push_later' => 'Ahora no',
                'inapp_title' => 'Abre esta página en tu navegador', 'inapp_text' => 'No se puede instalar la aplicación desde dentro de esta app. Abre el enlace en tu navegador y toca Instalar.',
                'inapp_step_ios' => 'Toca ⋯ y elige «Abrir en Safari»', 'inapp_step_android' => 'Toca el menú ⋮ y elige «Abrir en Chrome»',
                'offline_title' => 'Sin conexión', 'offline_text' => 'Esta aplicación necesita internet. Comprueba tu conexión e inténtalo de nuevo.', 'offline_retry' => 'Reintentar',
                'unsub' => 'Desuscribirse', 'unsubed_title' => 'Notificaciones desactivadas', 'unsubed_text' => 'Ya no recibirás notificaciones de esta aplicación.',
                'get' => 'OBTENER', 'in_app_purchases' => 'Compras dentro de la app', 'ratings_reviews' => 'Valoraciones y reseñas', 'see_all' => 'Ver todo',
                'whats_new' => 'Novedades', 'version_history' => 'Historial de versiones', 'version' => 'Versión', 'preview' => 'Vista previa',
                'information' => 'Información', 'provider' => 'Proveedor', 'size' => 'Tamaño', 'category' => 'Categoría',
                'compatibility' => 'Compatibilidad', 'compatibility_val' => 'Funciona en este iPhone', 'languages' => 'Idiomas', 'languages_val' => 'Español y 6 más',
                'age_rating' => 'Edad', 'age_val' => '17+', 'chart_rank' => '#1 en', 'developer_response' => 'Respuesta del desarrollador',
                'ratings_count_label' => 'VALORACIONES', 'age_label' => 'EDAD', 'chart_label' => 'LISTAS', 'dev_label' => 'DESARROLLADOR', 'lang_label' => 'IDIOMA', 'size_label' => 'TAMAÑO',
                'today' => 'Hoy', 'games' => 'Juegos', 'apps' => 'Apps', 'arcade' => 'Arcade', 'search' => 'Buscar', 'about_app' => 'Información de la app', 'reviews' => 'Reseñas', 'support' => 'Soporte',
                'reviews_label' => 'reseñas', 'downloads_label' => 'Descargas', 'more' => 'más', 'less' => 'menos'
            ],
            'de' => [
                0 => 'App installieren', 1 => 'Öffne diese Seite in Safari', 2 => 'Tippe auf „Teilen“', 3 => 'Tippe auf „Zum Home-Bildschirm“', 4 => 'Öffne die App vom Home-Bildschirm', 5 => 'Wird installiert…', 6 => 'Schließen',
                7 => 'Öffne das Browser-Menü', 8 => 'Tippe auf „Zum Home-Bildschirm“', 9 => 'Bestätige die Installation',
                'push_title' => 'Benachrichtigungen aktivieren', 'push_text' => 'Erhalte Boni und Updates direkt aufs Handy', 'push_allow' => 'Erlauben', 'push_later' => 'Später',
                'inapp_title' => 'Öffne diese Seite im Browser', 'inapp_text' => 'Apps lassen sich aus dieser App heraus nicht installieren. Öffne den Link im Browser und tippe auf Installieren.',
                'inapp_step_ios' => 'Tippe auf ⋯ und wähle „In Safari öffnen“', 'inapp_step_android' => 'Tippe auf das Menü ⋮ und wähle „In Chrome öffnen“',
                'offline_title' => 'Keine Verbindung', 'offline_text' => 'Diese App braucht das Internet. Prüfe deine Verbindung und versuche es erneut.', 'offline_retry' => 'Erneut versuchen',
                'unsub' => 'Abbestellen', 'unsubed_title' => 'Benachrichtigungen aus', 'unsubed_text' => 'Du erhältst keine Benachrichtigungen mehr von dieser App.',
                'get' => 'LADEN', 'in_app_purchases' => 'In-App-Käufe', 'ratings_reviews' => 'Bewertungen & Rezensionen', 'see_all' => 'Alle anzeigen',
                'whats_new' => 'Neuheiten', 'version_history' => 'Versionsverlauf', 'version' => 'Version', 'preview' => 'Vorschau',
                'information' => 'Informationen', 'provider' => 'Entwickler', 'size' => 'Größe', 'category' => 'Kategorie',
                'compatibility' => 'Kompatibilität', 'compatibility_val' => 'Funktioniert auf diesem iPhone', 'languages' => 'Sprachen', 'languages_val' => 'Deutsch und 6 weitere',
                'age_rating' => 'Alter', 'age_val' => '17+', 'chart_rank' => '#1 in', 'developer_response' => 'Entwicklerantwort',
                'ratings_count_label' => 'BEWERTUNGEN', 'age_label' => 'ALTER', 'chart_label' => 'CHARTS', 'dev_label' => 'ENTWICKLER', 'lang_label' => 'SPRACHE', 'size_label' => 'GRÖSSE',
                'today' => 'Heute', 'games' => 'Spiele', 'apps' => 'Apps', 'arcade' => 'Arcade', 'search' => 'Suchen', 'about_app' => 'Über diese App', 'reviews' => 'Bewertungen', 'support' => 'Support',
                'reviews_label' => 'Bewertungen', 'downloads_label' => 'Downloads', 'more' => 'Mehr', 'less' => 'Weniger'
            ],
            'fr' => [
                0 => 'Installer l’application', 1 => 'Ouvrez cette page dans Safari', 2 => 'Touchez le bouton Partager', 3 => 'Touchez « Sur l’écran d’accueil »', 4 => 'Lancez l’application depuis l’écran d’accueil', 5 => 'Installation…', 6 => 'Fermer',
                7 => 'Ouvrez le menu du navigateur', 8 => 'Touchez « Sur l’écran d’accueil »', 9 => 'Confirmez l’installation',
                'push_title' => 'Activez les notifications', 'push_text' => 'Recevez bonus et actualités sur votre téléphone', 'push_allow' => 'Autoriser', 'push_later' => 'Plus tard',
                'inapp_title' => 'Ouvrez cette page dans votre navigateur', 'inapp_text' => 'Impossible d’installer l’application depuis cette application. Ouvrez le lien dans votre navigateur et touchez Installer.',
                'inapp_step_ios' => 'Touchez ⋯ et choisissez « Ouvrir dans Safari »', 'inapp_step_android' => 'Touchez le menu ⋮ et choisissez « Ouvrir dans Chrome »',
                'offline_title' => 'Pas de connexion', 'offline_text' => 'Cette application a besoin d’internet. Vérifiez votre connexion et réessayez.', 'offline_retry' => 'Réessayer',
                'unsub' => 'Se désabonner', 'unsubed_title' => 'Notifications désactivées', 'unsubed_text' => 'Vous ne recevrez plus de notifications de cette application.',
                'get' => 'OBTENIR', 'in_app_purchases' => 'Achats intégrés', 'ratings_reviews' => 'Notes et avis', 'see_all' => 'Tout afficher',
                'whats_new' => 'Nouveautés', 'version_history' => 'Historique des versions', 'version' => 'Version', 'preview' => 'Aperçu',
                'information' => 'Informations', 'provider' => 'Fournisseur', 'size' => 'Taille', 'category' => 'Catégorie',
                'compatibility' => 'Compatibilité', 'compatibility_val' => 'Fonctionne sur cet iPhone', 'languages' => 'Langues', 'languages_val' => 'Français et 6 autres',
                'age_rating' => 'Âge', 'age_val' => '17+', 'chart_rank' => '#1 dans', 'developer_response' => 'Réponse du développeur',
                'ratings_count_label' => 'NOTES', 'age_label' => 'ÂGE', 'chart_label' => 'CLASSEMENT', 'dev_label' => 'DÉVELOPPEUR', 'lang_label' => 'LANGUE', 'size_label' => 'TAILLE',
                'today' => 'Aujourd’hui', 'games' => 'Jeux', 'apps' => 'Apps', 'arcade' => 'Arcade', 'search' => 'Rechercher', 'about_app' => 'À propos de cette appli', 'reviews' => 'Avis', 'support' => 'Assistance',
                'reviews_label' => 'avis', 'downloads_label' => 'Téléchargements', 'more' => 'plus', 'less' => 'moins'
            ],
            'zh' => [
                0 => '安装应用', 1 => '在 Safari 中打开此页面', 2 => '点击“分享”按钮', 3 => '点击“添加到主屏幕”', 4 => '从主屏幕启动应用', 5 => '安装中…', 6 => '关闭',
                7 => '打开浏览器菜单', 8 => '点击“添加到主屏幕”', 9 => '确认安装',
                'push_title' => '开启通知', 'push_text' => '在手机上第一时间获取奖励和更新', 'push_allow' => '允许', 'push_later' => '暂不',
                'inapp_title' => '在浏览器中打开此页面', 'inapp_text' => '无法在此应用内安装应用。请在浏览器中打开链接，然后点击“安装”。',
                'inapp_step_ios' => '点击 ⋯ 按钮，选择“在 Safari 中打开”', 'inapp_step_android' => '点击 ⋮ 菜单，选择“在 Chrome 中打开”',
                'offline_title' => '无网络连接', 'offline_text' => '此应用需要网络。请检查连接后重试。', 'offline_retry' => '重试',
                'unsub' => '取消订阅', 'unsubed_title' => '通知已关闭', 'unsubed_text' => '您将不再收到此应用的通知。',
                'get' => '获取', 'in_app_purchases' => 'App 内购买项目', 'ratings_reviews' => '评分及评论', 'see_all' => '查看全部',
                'whats_new' => '新功能', 'version_history' => '版本历史记录', 'version' => '版本', 'preview' => '预览',
                'information' => '信息', 'provider' => '开发商', 'size' => '大小', 'category' => '类目',
                'compatibility' => '兼容性', 'compatibility_val' => '可在此 iPhone 上使用', 'languages' => '语言', 'languages_val' => '中文等 6 种',
                'age_rating' => '年龄分级', 'age_val' => '17+', 'chart_rank' => '#1 位于', 'developer_response' => '开发者回复',
                'ratings_count_label' => '份评分', 'age_label' => '年龄', 'chart_label' => '排行榜', 'dev_label' => '开发商', 'lang_label' => '语言', 'size_label' => '大小',
                'today' => 'Today', 'games' => '游戏', 'apps' => 'App', 'arcade' => 'Arcade', 'search' => '搜索', 'about_app' => '关于此 App', 'reviews' => '评论', 'support' => '技术支持',
                'reviews_label' => '条评价', 'downloads_label' => '下载量', 'more' => '更多', 'less' => '收起'
            ],
        ];
    }

    /**
     * One "app screen" template — lobby / slot / wheel / custom HTML. Shared
     * by the installed-app screen (app_action=screen, $p='') and by funnel
     * steps of type "screen": $p prefixes every element id so several
     * instances of the same template can live on one page without colliding;
     * the page JS wires the interactive engines scoped to their own section,
     * never by a bare document id. $flowId non-empty marks the wrapper as a
     * flow step; $lazyJs defers the step's custom JS to its first activation
     * instead of page parse — an ad pixel must not fire for a screen the
     * visitor never actually reached.
     */
    private static function appScreenHtml(array $f, string $p, array $ctx, string $wrapId, bool $hidden, string $flowId = '', bool $lazyJs = false): string
    {
        $appName = (string) $ctx['appName'];
        $iconInner = (string) $ctx['iconInner'];
        $template = in_array($f['template'] ?? '', self::FLOW_TEMPLATES, true) ? $f['template'] : 'lobby';
        $appTitle = ($f['title'] ?? '') !== '' ? $f['title'] : $appName;
        $appText = (string) ($f['text'] ?? '');
        $appBtn = ($f['button'] ?? '') !== '' ? $f['button'] : 'Play now';

        $wrapClass = [
            'custom' => 'appscr-custom-mode',
            'slot'   => 'appscr-game-mode appscr-slot-mode',
            'wheel'  => 'appscr-game-mode appscr-wheel-mode',
            'lobby'  => '',
        ][$template];
        $attr = ' id="' . self::esc($wrapId) . '"'
            . ($wrapClass !== '' ? ' class="' . self::esc($wrapClass) . '"' : '')
            . ($hidden ? ' hidden' : '')
            . ($flowId !== '' ? ' data-flow-screen="' . self::esc($flowId) . '"' : '');

        if ($template === 'custom') {
            $customHtml = ($f['custom_html'] ?? '') !== ''
                ? $f['custom_html']
                : '<div style="display:flex;min-height:100vh;align-items:center;justify-content:center;flex-direction:column;gap:16px;padding:24px;text-align:center;background:#0d1117;color:#fff;">'
                . '<h2>' . self::esc($appTitle) . '</h2>'
                . ($appText !== '' ? '<p style="color:rgba(255,255,255,0.7);max-width:400px;">' . nl2br(self::esc($appText)) . '</p>' : '')
                . '<button type="button" class="appscr-cta-btn install-trigger" style="max-width:280px;">' . self::esc($appBtn) . '</button>'
                . '</div>';
            $inner = '<div class="appscr-custom-container">' . $customHtml . '</div>';
        } elseif ($template === 'slot') {
            $inner = '<div class="appscr-shell slot-shell">'
                . '<header class="appscr-header">'
                . '<div class="appscr-user-badge">'
                . '<div class="appscr-avatar">' . $iconInner . '</div>'
                . '<div class="appscr-user-details">'
                . '<div class="appscr-user-name">' . self::esc($appName) . '</div>'
                . '<div class="appscr-user-sub">● VIP 777</div>'
                . '</div>'
                . '</div>'
                . '<div class="appscr-header-right">'
                . '<div class="appscr-balance-pill"><span class="appscr-coin-icon">🪙</span><span class="appscr-coin-val pwa-slot-balance" id="' . $p . 'pwa-slot-balance">5,000 COINS</span></div>'
                . '</div>'
                . '</header>'
                . '<div class="pwa-slot-cabinet">'
                . '<div class="pwa-jackpot-ribbon"><span class="jackpot-glow">⚡ MEGA JACKPOT ⚡</span><span class="jackpot-val" id="' . $p . 'pwa-slot-jackpot">$250,000.00</span></div>'
                . '<div class="pwa-slot-window">'
                . '<div class="pwa-slot-payline"></div>'
                . '<div class="pwa-slot-reels">'
                . '<div class="pwa-reel" id="' . $p . 'pwa-reel-0"><div class="pwa-reel-strip"><div class="pwa-sym">🍒</div><div class="pwa-sym">🔔</div><div class="pwa-sym">💎</div><div class="pwa-sym">7️⃣</div><div class="pwa-sym">👑</div><div class="pwa-sym">🍇</div><div class="pwa-sym">7️⃣</div><div class="pwa-sym">⭐</div></div></div>'
                . '<div class="pwa-reel" id="' . $p . 'pwa-reel-1"><div class="pwa-reel-strip"><div class="pwa-sym">🔔</div><div class="pwa-sym">7️⃣</div><div class="pwa-sym">🍒</div><div class="pwa-sym">👑</div><div class="pwa-sym">💎</div><div class="pwa-sym">7️⃣</div><div class="pwa-sym">⭐</div><div class="pwa-sym">🍇</div></div></div>'
                . '<div class="pwa-reel" id="' . $p . 'pwa-reel-2"><div class="pwa-reel-strip"><div class="pwa-sym">👑</div><div class="pwa-sym">💎</div><div class="pwa-sym">7️⃣</div><div class="pwa-sym">🍒</div><div class="pwa-sym">🔔</div><div class="pwa-sym">7️⃣</div><div class="pwa-sym">🍇</div><div class="pwa-sym">⭐</div></div></div>'
                . '</div>'
                . '</div>'
                . '<div class="pwa-slot-controls">'
                . '<div class="pwa-slot-status pwa-slot-msg" id="' . $p . 'pwa-slot-msg">TAP SPIN TO WIN THE JACKPOT!</div>'
                . '<button type="button" id="' . $p . 'pwa-slot-spin-btn" class="pwa-slot-spin-btn"><span class="spin-glow"></span><span class="spin-txt">🎰 SPIN NOW!</span></button>'
                . '<div class="pwa-slot-spins-left">🎁 1 FREE SPIN AVAILABLE</div>'
                . '</div>'
                . '</div>'
                . '<div id="' . $p . 'pwa-slot-win-modal" class="pwa-modal-overlay pwa-slot-win-modal" hidden>'
                . '<div class="pwa-modal-card">'
                . '<div class="pwa-modal-confetti">🎉</div>'
                . '<div class="pwa-modal-badge">🏆 BIG WINNER!</div>'
                . '<h2 class="pwa-modal-title">' . self::esc($appTitle !== '' ? $appTitle : 'JACKPOT WON: $1,500!') . '</h2>'
                . '<p class="pwa-modal-text">' . self::esc($appText !== '' ? $appText : 'Congratulations! Your exclusive welcome bonus has been activated.') . '</p>'
                . '<div class="pwa-modal-timer">⚡ Offer expires in: <span class="pwa-countdown">04:59</span></div>'
                . '<button type="button" id="' . $p . 'pwa-slot-claim" class="appscr-cta-btn install-trigger pwa-slot-claim">'
                . '<span class="appscr-cta-lbl">' . self::esc($appBtn !== '' ? $appBtn : 'CLAIM BONUS & PLAY') . '</span>'
                . '<span class="appscr-cta-arrow">➔</span>'
                . '</button>'
                . '</div>'
                . '</div>'
                . '</div>'
                . '</div>';
        } elseif ($template === 'wheel') {
            $inner = '<div class="appscr-shell wheel-shell">'
                . '<header class="appscr-header">'
                . '<div class="appscr-user-badge">'
                . '<div class="appscr-avatar">' . $iconInner . '</div>'
                . '<div class="appscr-user-details">'
                . '<div class="appscr-user-name">' . self::esc($appName) . '</div>'
                . '<div class="appscr-user-sub">● VIP CLUB</div>'
                . '</div>'
                . '</div>'
                . '<div class="appscr-header-right">'
                . '<div class="appscr-balance-pill"><span class="appscr-coin-icon">💎</span><span class="appscr-coin-val">VIP BONUS</span></div>'
                . '</div>'
                . '</header>'
                . '<div class="pwa-wheel-stage">'
                . '<div class="pwa-wheel-headline">' . self::esc($appTitle !== '' ? $appTitle : 'LUCKY BONUS WHEEL') . '</div>'
                . '<div class="pwa-wheel-subhead">' . self::esc($appText !== '' ? $appText : 'Spin the wheel to unlock your exclusive welcome bonus!') . '</div>'
                . '<div class="pwa-wheel-container">'
                . '<div class="pwa-wheel-pointer">▼</div>'
                . '<svg id="' . $p . 'pwa-wheel-disc" class="pwa-wheel-disc" viewBox="0 0 360 360">'
                . '<g transform="translate(180,180)">'
                . '<path d="M0,0 L0,-170 A170,170 0 0,1 120.2,-120.2 Z" fill="#e74c3c"/>'
                . '<text transform="rotate(22.5) translate(0,-115) rotate(-22.5)" fill="#fff" font-size="13" font-weight="bold" text-anchor="middle">$500</text>'
                . '<path d="M0,0 L120.2,-120.2 A170,170 0 0,1 170,0 Z" fill="#f39c12"/>'
                . '<text transform="rotate(67.5) translate(0,-115) rotate(-67.5)" fill="#fff" font-size="13" font-weight="bold" text-anchor="middle">100 FS</text>'
                . '<path d="M0,0 L170,0 A170,170 0 0,1 120.2,120.2 Z" fill="#8e44ad"/>'
                . '<text transform="rotate(112.5) translate(0,-115) rotate(-112.5)" fill="#fff" font-size="13" font-weight="bold" text-anchor="middle">200%</text>'
                . '<path d="M0,0 L120.2,120.2 A170,170 0 0,1 0,170 Z" fill="#27ae60"/>'
                . '<text transform="rotate(157.5) translate(0,-115) rotate(-157.5)" fill="#fff" font-size="13" font-weight="bold" text-anchor="middle">50 FS</text>'
                . '<path d="M0,0 L0,170 A170,170 0 0,1 -120.2,120.2 Z" fill="#e67e22"/>'
                . '<text transform="rotate(202.5) translate(0,-115) rotate(-202.5)" fill="#fff" font-size="13" font-weight="bold" text-anchor="middle">$100</text>'
                . '<path d="M0,0 L-120.2,120.2 A170,170 0 0,1 -170,0 Z" fill="#2980b9"/>'
                . '<text transform="rotate(247.5) translate(0,-115) rotate(-247.5)" fill="#fff" font-size="13" font-weight="bold" text-anchor="middle">VIP</text>'
                . '<path d="M0,0 L-170,0 A170,170 0 0,1 -120.2,-120.2 Z" fill="#16a085"/>'
                . '<text transform="rotate(292.5) translate(0,-115) rotate(-292.5)" fill="#fff" font-size="13" font-weight="bold" text-anchor="middle">250 FS</text>'
                . '<path d="M0,0 L-120.2,-120.2 A170,170 0 0,1 0,-170 Z" fill="#d35400"/>'
                . '<text transform="rotate(337.5) translate(0,-115) rotate(-337.5)" fill="#fff" font-size="13" font-weight="bold" text-anchor="middle">JACKPOT</text>'
                . '<circle r="36" fill="#1e272e" stroke="#ffd700" stroke-width="4"/>'
                . '</g>'
                . '</svg>'
                . '<button type="button" id="' . $p . 'pwa-wheel-spin-btn" class="pwa-wheel-spin-btn">SPIN</button>'
                . '</div>'
                . '<div class="pwa-wheel-spins-hint">⚡ 1 FREE SPIN REMAINING</div>'
                . '</div>'
                . '<div id="' . $p . 'pwa-wheel-win-modal" class="pwa-modal-overlay pwa-wheel-win-modal" hidden>'
                . '<div class="pwa-modal-card">'
                . '<div class="pwa-modal-confetti">🎁</div>'
                . '<div class="pwa-modal-badge">🎉 WINNER!</div>'
                . '<h2 class="pwa-modal-title">JACKPOT + 250 FREE SPINS!</h2>'
                . '<p class="pwa-modal-text">Your prize has been reserved! Claim it now before it expires.</p>'
                . '<div class="pwa-modal-timer">⚡ Reservation expires in: <span class="pwa-countdown">04:59</span></div>'
                . '<button type="button" id="' . $p . 'pwa-wheel-claim" class="appscr-cta-btn install-trigger pwa-wheel-claim">'
                . '<span class="appscr-cta-lbl">' . self::esc($appBtn !== '' ? $appBtn : 'CLAIM BONUS & PLAY') . '</span>'
                . '<span class="appscr-cta-arrow">➔</span>'
                . '</button>'
                . '</div>'
                . '</div>'
                . '</div>'
                . '</div>';
        } else {
            // Native Lobby / Dashboard
            $catLower = strtolower((string) $ctx['category']);
            if (strpos($catLower, 'sport') !== false || strpos($catLower, 'bet') !== false) {
                $tilesHtml = '<div class="appscr-tile install-trigger"><span class="appscr-tile-icon">⚽</span><span class="appscr-tile-name">Live Match</span><span class="appscr-tile-badge">LIVE 78\'</span></div>'
                    . '<div class="appscr-tile active install-trigger"><span class="appscr-tile-icon">🔥</span><span class="appscr-tile-name">Top Express</span><span class="appscr-tile-badge gold">+35% BOOST</span></div>'
                    . '<div class="appscr-tile install-trigger"><span class="appscr-tile-icon">🎯</span><span class="appscr-tile-name">Quick Bet</span><span class="appscr-tile-badge">1-CLICK</span></div>';
                $balancePill = '<span class="appscr-coin-icon">🏆</span><span class="appscr-coin-val">FREE BET: $50</span>';
                $tab2Name = 'Matches';
                $tab2Icon = '⚽';
            } elseif (strpos($catLower, 'dating') !== false || strpos($catLower, 'love') !== false) {
                $tilesHtml = '<div class="appscr-tile install-trigger"><span class="appscr-tile-icon">💃</span><span class="appscr-tile-name">New Match</span><span class="appscr-tile-badge gold">HOT</span></div>'
                    . '<div class="appscr-tile active install-trigger"><span class="appscr-tile-icon">💬</span><span class="appscr-tile-name">Chat Now</span><span class="appscr-tile-badge">3 NEW</span></div>'
                    . '<div class="appscr-tile install-trigger"><span class="appscr-tile-icon">❤️</span><span class="appscr-tile-name">Nearby</span><span class="appscr-tile-badge">2 KM</span></div>';
                $balancePill = '<span class="appscr-coin-icon">💖</span><span class="appscr-coin-val">99+ LIKES</span>';
                $tab2Name = 'Likes';
                $tab2Icon = '❤️';
            } elseif (strpos($catLower, 'shop') !== false || strpos($catLower, 'market') !== false || strpos($catLower, 'ecom') !== false) {
                $tilesHtml = '<div class="appscr-tile install-trigger"><span class="appscr-tile-icon">🛍️</span><span class="appscr-tile-name">Flash Sale</span><span class="appscr-tile-badge gold">-70%</span></div>'
                    . '<div class="appscr-tile active install-trigger"><span class="appscr-tile-icon">🚚</span><span class="appscr-tile-name">Free Delivery</span><span class="appscr-tile-badge">24H</span></div>'
                    . '<div class="appscr-tile install-trigger"><span class="appscr-tile-icon">🛒</span><span class="appscr-tile-name">My Cart</span><span class="appscr-tile-badge">3 ITEMS</span></div>';
                $balancePill = '<span class="appscr-coin-icon">🛒</span><span class="appscr-coin-val">3 ITEMS</span>';
                $tab2Name = 'Cart';
                $tab2Icon = '🛒';
            } elseif (strpos($catLower, 'fit') !== false) {
                $tilesHtml = '<div class="appscr-tile install-trigger"><span class="appscr-tile-icon">🔥</span><span class="appscr-tile-name">HIIT Burn</span><span class="appscr-tile-badge">25 MIN</span></div>'
                    . '<div class="appscr-tile active install-trigger"><span class="appscr-tile-icon">💪</span><span class="appscr-tile-name">Daily Plan</span><span class="appscr-tile-badge gold">DAY 1</span></div>'
                    . '<div class="appscr-tile install-trigger"><span class="appscr-tile-icon">🥗</span><span class="appscr-tile-name">Diet Guide</span><span class="appscr-tile-badge">PRO</span></div>';
                $balancePill = '<span class="appscr-coin-icon">🔥</span><span class="appscr-coin-val">DAY 1 ACTIVE</span>';
                $tab2Name = 'Workouts';
                $tab2Icon = '🏋️';
            } else {
                $tilesHtml = '<div class="appscr-tile install-trigger"><span class="appscr-tile-icon">🎰</span><span class="appscr-tile-name">Mega 777</span><span class="appscr-tile-badge">JACKPOT</span></div>'
                    . '<div class="appscr-tile active install-trigger"><span class="appscr-tile-icon">🎁</span><span class="appscr-tile-name">Daily Wheel</span><span class="appscr-tile-badge gold">FREE SPIN</span></div>'
                    . '<div class="appscr-tile install-trigger"><span class="appscr-tile-icon">💎</span><span class="appscr-tile-name">VIP Royal</span><span class="appscr-tile-badge">HOT</span></div>';
                $balancePill = '<span class="appscr-coin-icon">🪙</span><span class="appscr-coin-val">10,000 COINS</span>';
                $tab2Name = 'Games';
                $tab2Icon = '🎮';
            }

            $heroImage = (string) ($f['image'] ?? '');
            $heroBg = $heroImage !== ''
                ? '<div class="appscr-hero-wrap"><img class="appscr-hero-img" src="' . self::esc($heroImage) . '" alt="" onerror="this.parentNode.style.display=\'none\'"><div class="appscr-hero-vignette"></div></div>'
                : '<div class="appscr-hero-wrap appscr-hero-gradient"><div class="appscr-hero-vignette"></div></div>';

            $inner = '<div class="appscr-bg-canvas">'
                . $heroBg
                . '<div class="appscr-shell">'
                . '<header class="appscr-header">'
                . '<div class="appscr-user-badge">'
                . '<div class="appscr-avatar">' . $iconInner . '</div>'
                . '<div class="appscr-user-details">'
                . '<div class="appscr-user-name">' . self::esc($appName) . '</div>'
                . '<div class="appscr-user-sub">● VIP CLUB</div>'
                . '</div>'
                . '</div>'
                . '<div class="appscr-header-right">'
                . '<div class="appscr-balance-pill">' . $balancePill . '</div>'
                . '<div class="appscr-bell">🔔</div>'
                . '</div>'
                . '</header>'
                . '<div class="appscr-ticker-wrap">'
                . '<div class="appscr-ticker-content">🔥 <span>Alex M. won $4,200</span> • <span>Elena R. won 250 FS</span> • <span>David K. won $1,850</span> • <span>Sarah W. unlocked VIP</span></div>'
                . '</div>'
                . '<div class="appscr-body">'
                . '<div class="appscr-main-card">'
                . '<div class="appscr-card-badges">'
                . '<span class="appscr-badge-live">● LIVE BONUS</span>'
                . '<span class="appscr-badge-rtp">⚡ INSTANT ACCESS</span>'
                . '</div>'
                . '<h1 class="appscr-headline">' . self::esc($appTitle) . '</h1>'
                . ($appText !== '' ? '<p class="appscr-subtext">' . nl2br(self::esc($appText)) . '</p>' : '')
                . '<div class="appscr-cta-wrap">'
                . '<button type="button" id="' . $p . 'pwa-app-cta" class="appscr-cta-btn install-trigger">'
                . '<span class="appscr-cta-glow"></span>'
                . '<span class="appscr-cta-lbl">' . self::esc($appBtn) . '</span>'
                . '<span class="appscr-cta-arrow">➔</span>'
                . '</button>'
                . '<div class="appscr-trust-row">'
                . '<span>🔒 256-Bit SSL</span><span>•</span><span>⚡ Instant Payouts</span><span>•</span><span>🎯 18+</span>'
                . '</div>'
                . '</div>'
                . '</div>'
                . '<div class="appscr-lobby-section">'
                . '<div class="appscr-section-head"><span>POPULAR TODAY</span><span class="appscr-see-all">ALL &gt;</span></div>'
                . '<div class="appscr-tiles-row">' . $tilesHtml . '</div>'
                . '</div>'
                . '</div>'
                . '<nav class="appscr-tabbar">'
                . '<div class="appscr-tab active"><span class="appscr-tab-icon">🏠</span><span>Lobby</span></div>'
                . '<div class="appscr-tab"><span class="appscr-tab-icon">' . $tab2Icon . '</span><span>' . $tab2Name . '</span></div>'
                . '<div class="appscr-tab"><span class="appscr-tab-icon">🎁</span><span>Bonuses</span></div>'
                . '<div class="appscr-tab"><span class="appscr-tab-icon">👤</span><span>Account</span></div>'
                . '</nav>'
                . '</div>'
                . '</div>'
                . '</div>';
        }

        $jsTag = '';
        if (($f['custom_js'] ?? '') !== '') {
            if ($lazyJs) {
                $jsTag = '<script type="text/plain" data-flow-js="' . self::esc($flowId) . '">' . $f['custom_js'] . '</script>';
            } elseif ($template === 'custom') {
                $jsTag = '<script>' . $f['custom_js'] . '</script>';
            }
        }
        return '<div' . $attr . '>' . $inner . $jsTag . '</div>';
    }

    /**
     * The install-instructions screen as a flow step. Both platform lists
     * render; CSS keyed on data-store (set by the UA sniff in <head>) shows
     * the Safari steps on iOS and the Chrome menu steps everywhere else.
     */
    private static function instructionsStepHtml(array $t, array $c): string
    {
        $btn = ($c['button_text'] ?? '') !== '' ? $c['button_text'] : $t[0];
        return '<div id="pwa-flow-instructions" class="flow-instr" data-flow-screen="instructions" hidden>'
            . '<div class="flow-instr-card">'
            . '<h3>' . self::esc($t[0]) . '</h3>'
            . '<ol class="flow-instr-ios"><li>' . self::esc($t[1]) . '</li><li>' . self::esc($t[2]) . '</li>'
            . '<li>' . self::esc($t[3]) . '</li><li>' . self::esc($t[4]) . '</li></ol>'
            . '<ol class="flow-instr-android"><li>' . self::esc($t[7] ?? $t[0]) . '</li><li>' . self::esc($t[8] ?? $t[0]) . '</li><li>' . self::esc($t[9] ?? $t[0]) . '</li></ol>'
            . '<button type="button" class="install-trigger flow-instr-btn">' . self::esc($btn) . '</button>'
            . '</div></div>';
    }

    /**
     * The push card as a flow step. The standalone card keeps its own markup
     * and gating (the offer belongs to the installed app); this one is for
     * operators who want to ask in the browser flow, at a chosen position.
     */
    private static function flowPushStepHtml(array $t): string
    {
        return '<div id="pwa-flow-push" class="ios-overlay" data-flow-screen="push" hidden><div class="ios-card">'
            . '<h3>' . self::esc($t['push_title']) . '</h3>'
            . '<p class="ios-push-text">' . self::esc($t['push_text']) . '</p>'
            . '<button type="button" id="pwa-flow-push-allow" class="ios-push-allow">' . self::esc($t['push_allow']) . '</button>'
            . '<button type="button" id="pwa-flow-push-later" class="ios-push-later">' . self::esc($t['push_later']) . '</button>'
            . '</div></div>';
    }
    private static function renderIndex(array $c, int $landingId): string
    {
        $scheme = self::colorSchemes()[$c['color_scheme']] ?? '#01875f';
        $dark = $c['theme_mode'] === 'dark';
        $bg = $dark ? '#000000' : '#ffffff';
        $surface = $dark ? '#1c1c1e' : '#f2f2f7';
        $text = $dark ? '#ffffff' : '#000000';
        $muted = $dark ? '#8e8e93' : '#8e8e93';
        $border = $dark ? '#38383a' : '#e5e5ea';
        $appName = $c['app_name'] !== '' ? $c['app_name'] : 'App';
        $storeStyle = $c['store_style'] ?? 'auto';

        // Description macros resolve at generation time: the name/developer are
        // static page content here, unlike the click macros below.
        $description = str_replace(
            ['{value}', '{value1}', '{value2}'],
            [$appName, $c['developer'], $c['developer']],
            (string) $c['description']
        );
        $avg = self::ratingAvg($c['rating_counts']);
        $total = self::ratingTotal($c['rating_counts']);
        $dict = self::langDict();
        $lang = isset($dict[$c['lang']]) ? $c['lang'] : 'en';
        $t = $dict[$lang];

        $cfgForJs = [
            'auto'       => (int) $c['auto_redirect'],
            'decline'    => (int) $c['decline_redirect'],
            'install'    => (int) $c['install_redirect'],
            'push'       => !empty($c['push_enabled']),
            'appAction'  => $c['app_action'],
            'instrIos'   => $c['ios_flow'] === 'instruction',
            'sound'      => !empty($c['sound_enabled']),
            'vibration'  => !empty($c['vibration_enabled']),
        ];

        $iconSrc = self::iconSrc($c);
        $iconHtml = $iconSrc !== ''
            ? '<img class="app-icon" src="' . self::esc($iconSrc) . '" alt="" onerror="this.style.display=\'none\'">'
            : '<div class="app-icon app-icon-fallback">' . self::esc(mb_substr($appName, 0, 1)) . '</div>';
        // Poster video (stage 4.3): a looping clip from the media/creative
        // library replaces the static screenshots block — same size slot as
        // the shots, muted/autoplay/playsinline so mobile browsers allow it.
        if (!empty($c['poster_video_url'])) {
            $iconHtml .= '<video class="shot poster-video" src="' . self::esc($c['poster_video_url']) . '" autoplay muted loop playsinline onerror="this.style.display=\'none\'"></video>';
        }

        $screensHtml = '';
        foreach ($c['screens'] as $shot) {
            $screensHtml .= '<img class="shot" loading="lazy" src="' . self::esc($shot) . '" alt="" onerror="this.style.display=\'none\'">';
        }

        $tagsHtml = '';
        foreach ($c['tags'] as $tag) {
            if ($tag === '') {
                continue;
            }
            $tagsHtml .= '<span class="tag">' . self::esc($tag) . '</span>';
        }

        $histogram = '';
        $maxCount = max(1, max($c['rating_counts']));
        for ($i = 5; $i >= 1; $i--) {
            $n = (int) ($c['rating_counts'][5 - $i] ?? 0);
            $pct = (int) round($n / $maxCount * 100);
            $histogram .= '<div class="hrow"><span class="hnum">' . $i . '</span>'
                . '<span class="hbar"><span class="hfill" style="width:' . $pct . '%"></span></span></div>';
        }

        // Ratings count short format — top-chart apps show hundreds of
        // thousands of ratings, so totals render compactly (K/M).
        $totalFormatted = $total >= 1000000
            ? round($total / 1000000, 1) . 'M'
            : ($total >= 1000 ? round($total / 1000, 1) . 'K' : (string) $total);

        $glowClass = $c['animation_glow'] ? ' btn-glow-active' : '';
        $liveBadgeHtml = $c['show_live_badge'] ? '<span class="gp-live-counter">🟢 14.8K live</span>' : '';
        $liveBadgeIos = $c['show_live_badge'] ? '<span class="ios-live-counter">🟢 14.8K live</span>' : '';

        // ------------------------------------------------------------------
        // GOOGLE PLAY LAYOUT
        // ------------------------------------------------------------------
        $gpPage = '';
        if ($c['show_header']) {
            $gpPage .= '<header class="gp-head">'
                . '<div class="gp-search"><svg class="gp-search-ic" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg><span>' . self::esc($appName) . '</span></div>'
                . '<span class="gp-avatar">' . self::esc(mb_substr($appName, 0, 1)) . '</span>'
                . '</header>';
        }
        // Store-genre stats strip: rating | downloads | content rating, three
        // columns with hairline dividers — the structural signature of a
        // modern store listing (labels are localized, no store branding).
        $gpStatsCols = '<div class="gp-stat gp-stat-rating"><span class="gp-avg">' . number_format($avg, 1, '.', '') . '</span>'
            . '<span class="mini-stars gp-stat-stars">' . self::starsSvg($avg, 'var(--pwa-star)', 13) . '</span>'
            . '<span class="gp-stat-sub">' . $totalFormatted . ' ' . self::esc($t['reviews_label'] ?? 'reviews') . '</span></div>';
        if (trim((string) $c['downloads']) !== '') {
            $gpStatsCols .= '<div class="gp-stat"><span class="gp-stat-val"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>' . self::esc($c['downloads']) . '</span>'
                . '<span class="gp-stat-sub">' . self::esc($t['downloads_label'] ?? 'Downloads') . '</span></div>';
        }
        $gpStatsCols .= '<div class="gp-stat"><span class="gp-stat-val"><span class="gp-age-box">' . self::esc($t['age_val'] ?? '17+') . '</span></span>'
            . '<span class="gp-stat-sub">' . self::esc($t['age_rating'] ?? 'Age Rating') . '</span></div>';
        $gpPage .= '<section class="hero gp-hero">'
            . '<div class="hero-row">'
            . $iconHtml
            . '<div class="hero-info">'
            . '<h1 class="app-name">' . self::esc($appName) . ($c['verified_badge'] ? ' <svg class="badge" width="14" height="14" viewBox="0 0 24 24"><path fill="#1a73e8" d="M12 1l2.4 2.5 3.4-.5 1 3.3 3 1.6-1.3 3.1 1.3 3.1-3 1.6-1 3.3-3.4-.5L12 23l-2.4-2.5-3.4.5-1-3.3-3-1.6 1.3-3.1L2.2 9.9l3-1.6 1-3.3 3.4.5z"/><path fill="#fff" d="M10.6 16.2L7 12.6l1.4-1.4 2.2 2.2 5-5 1.4 1.4z"/></svg>' : '')
            . '</h1>'
            . '<div class="dev">' . self::esc($c['developer']) . '</div>'
            . '<div class="sub">' . self::esc($c['ads_label']) . ' · ' . self::esc($c['category']) . ($liveBadgeHtml !== '' ? ' ' . $liveBadgeHtml : '') . '</div>'
            . '</div></div>'
            . '<div class="gp-stats">' . $gpStatsCols . '</div>'
            . '<div class="gp-action-row">'
            . '<button type="button" id="pwa-install-btn" class="install-btn install-trigger' . $glowClass . '">' . self::esc($c['button_text']) . '</button>'
            . '<button type="button" class="gp-icon-btn" aria-label="Share"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="18" cy="5" r="3"></circle><circle cx="6" cy="12" r="3"></circle><circle cx="18" cy="19" r="3"></circle><line x1="8.59" y1="13.51" x2="15.42" y2="17.49"></line><line x1="15.41" y1="6.51" x2="8.59" y2="10.49"></line></svg></button>'
            . '<button type="button" class="gp-icon-btn" aria-label="Details"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="16" x2="12" y2="12"></line><line x1="12" y1="8" x2="12.01" y2="8"></line></svg></button>'
            . '</div>'
            . '<div id="pwa-installing" class="installing" hidden>' . self::esc($t[5]) . '</div>'
            . '</section>';

        // Description snippet under the action row: three clamped lines with a
        // localized more/less toggle (the button only appears when the text
        // actually overflows — short blurbs render without it).
        if ($description !== '') {
            $gpPage .= '<section class="block gp-snippet">'
                . '<p class="desc clamp">' . nl2br(self::esc($description)) . '</p>'
                . '<button type="button" class="clamp-toggle" hidden data-more="' . self::esc($t['more'] ?? 'more') . '" data-less="' . self::esc($t['less'] ?? 'less') . '">' . self::esc($t['more'] ?? 'more') . '</button>'
                . '</section>';
        }

        if ($screensHtml !== '') {
            $gpPage .= '<section class="shots">' . $screensHtml . '</section>';
        }
        if ($c['whats_new_enabled'] && trim((string) $c['whats_new_text']) !== '') {
            $gpPage .= '<section class="block"><h2>' . self::esc($t['whats_new'] ?? 'What’s new') . '</h2><p class="desc">' . nl2br(self::esc($c['whats_new_text'])) . '</p></section>';
        }
        if ($description !== '') {
            $gpPage .= '<section class="block"><h2>' . self::esc($t['about_app'] ?? 'About this app') . '</h2><p class="desc">' . nl2br(self::esc($description)) . '</p>'
                . ($tagsHtml !== '' ? '<div class="tags">' . $tagsHtml . '</div>' : '')
                . '</section>';
        }
        if ($total > 0) {
            $gpPage .= '<section class="block"><h2>' . self::esc($t['ratings_reviews'] ?? 'Ratings and reviews') . '</h2><div class="ratings-row">'
                . '<div class="big-avg">' . number_format($avg, 1, '.', '') . '</div><div class="hist">' . $histogram . '</div>'
                . '</div></section>';
        }

        $gpReviewsHtml = '';
        foreach (array_slice($c['comments'], 0, 6) as $cm) {
            $gpReviewsHtml .= '<div class="review">'
                . '<div class="review-head">'
                . '<span class="avatar">' . self::esc(mb_substr($cm['name'] !== '' ? $cm['name'] : 'A', 0, 1)) . '</span>'
                . '<span class="review-name">' . self::esc($cm['name']) . '</span>'
                . '<span class="review-meta">' . self::esc($cm['date']) . '</span>'
                . '</div>'
                . '<div class="review-stars">' . self::starsSvg((float) $cm['stars'], 'var(--pwa-star)') . '<span class="review-likes">♡ ' . (int) $cm['likes'] . '</span></div>'
                . '<div class="review-text">' . nl2br(self::esc($cm['text'])) . '</div>'
                . ($cm['reply'] !== ''
                    ? '<div class="review-reply"><div class="reply-author">' . self::esc($c['developer']) . '</div>' . nl2br(self::esc($cm['reply'])) . '</div>'
                    : '')
                . '</div>';
        }
        if ($gpReviewsHtml !== '') {
            $gpPage .= '<section class="block"><div class="block-head-row"><h2>' . self::esc($t['reviews'] ?? 'Reviews') . '</h2><span class="gp-see-all">' . self::esc($t['see_all'] ?? 'See All') . '</span></div>'
                . '<div class="gp-reviews-scroll">' . $gpReviewsHtml . '</div></section>';
        }
        if ($c['support_enabled'] && ($c['support_email'] !== '' || $c['support_address'] !== '')) {
            $gpPage .= '<section class="block"><h2>' . self::esc($t['support'] ?? 'Support') . '</h2><p class="desc">'
                . ($c['support_email'] !== '' ? self::esc($c['support_email']) . '<br>' : '')
                . self::esc($c['support_address'])
                . '</p></section>';
        }
        if ($c['bottom_menu']) {
            $gpPage .= '<nav class="bottom-menu"><span>🎮</span><span>📱</span><span>🔍</span><span>📚</span></nav>';
        }

        // ------------------------------------------------------------------
        // APPLE APP STORE LAYOUT
        // ------------------------------------------------------------------
        $iosReviewsCardsHtml = '';
        foreach (array_slice($c['comments'], 0, 10) as $cm) {
            $iosReviewsCardsHtml .= '<div class="ios-rev-card">'
                . '<div class="ios-rev-header">'
                . '<span class="ios-rev-title">' . self::esc($cm['name'] !== '' ? $cm['name'] : 'User') . '</span>'
                . '<span class="ios-rev-date">' . self::esc($cm['date']) . '</span>'
                . '</div>'
                . '<div class="ios-rev-stars">' . self::starsSvg((float) $cm['stars'], '#fbbc04', 12) . '</div>'
                . '<div class="ios-rev-body">' . nl2br(self::esc($cm['text'])) . '</div>'
                . ($cm['reply'] !== ''
                    ? '<div class="ios-rev-reply"><div class="ios-reply-head">' . self::esc($t['developer_response'] ?? 'Developer Response') . '</div>' . nl2br(self::esc($cm['reply'])) . '</div>'
                    : '')
                . '</div>';
        }

        $iosPage = '<div class="ios-store-wrap">'
            . '<header class="ios-nav">'
            . '<span class="ios-nav-back"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"></polyline></svg> ' . self::esc($t['apps'] ?? 'Apps') . '</span>'
            . '<span class="ios-nav-share"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 12v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8"/><polyline points="16 6 12 2 8 6"/><line x1="12" y1="2" x2="12" y2="15"/></svg></span>'
            . '</header>'
            . '<section class="ios-hero">'
            . $iconHtml
            . '<div class="ios-hero-info">'
            . '<h1 class="ios-app-title">' . self::esc($appName) . '</h1>'
            . '<div class="ios-app-subtitle">' . self::esc($c['category']) . ' · ' . self::esc($c['developer']) . ' ' . $liveBadgeIos . '</div>'
            . '<div class="ios-action-row">'
            . '<button type="button" id="pwa-install-btn-ios" class="ios-get-btn install-trigger' . $glowClass . '">' . self::esc($t['get'] ?? 'GET') . '</button>'
            . '<button type="button" class="ios-more-btn">···</button>'
            . '</div>'
            . '<div class="ios-in-app-text">' . self::esc($c['ads_label']) . '</div>'
            . '</div>'
            . '</section>'
            . '<section class="ios-metrics-ribbon">'
            . '<div class="ios-metric-col"><span class="ios-m-top">' . $totalFormatted . ' ' . self::esc($t['ratings_count_label'] ?? 'RATINGS') . '</span><span class="ios-m-main">' . number_format($avg, 1, '.', '') . '</span><span class="ios-m-sub mini-stars">' . self::starsSvg($avg, '#8e8e93', 10) . '</span></div>'
            . '<div class="ios-metric-col"><span class="ios-m-top">' . self::esc($t['age_label'] ?? 'AGE') . '</span><span class="ios-m-main">17+</span><span class="ios-m-sub">' . self::esc($t['age_rating'] ?? 'Years Old') . '</span></div>'
            . '<div class="ios-metric-col"><span class="ios-m-top">' . self::esc($t['chart_label'] ?? 'CHART') . '</span><span class="ios-m-main">#1</span><span class="ios-m-sub">' . self::esc(mb_strimwidth((string)$c['category'], 0, 14, '…')) . '</span></div>'
            . '<div class="ios-metric-col"><span class="ios-m-top">' . self::esc($t['dev_label'] ?? 'DEVELOPER') . '</span><span class="ios-m-main"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg></span><span class="ios-m-sub">' . self::esc(mb_strimwidth((string)$c['developer'], 0, 14, '…')) . '</span></div>'
            . '<div class="ios-metric-col"><span class="ios-m-top">' . self::esc($t['lang_label'] ?? 'LANGUAGE') . '</span><span class="ios-m-main">' . strtoupper(self::esc($lang)) . '</span><span class="ios-m-sub">+6 More</span></div>'
            . '<div class="ios-metric-col"><span class="ios-m-top">' . self::esc($t['size_label'] ?? 'SIZE') . '</span><span class="ios-m-main">48.2</span><span class="ios-m-sub">MB</span></div>'
            . '</section>';

        if ($screensHtml !== '') {
            $iosPage .= '<section class="ios-block"><div class="ios-block-header"><h2>' . self::esc($t['preview'] ?? 'Preview') . '</h2><span class="ios-device-tag">iPhone</span></div>'
                . '<div class="shots ios-shots">' . $screensHtml . '</div></section>';
        }

        if ($description !== '') {
            $iosPage .= '<section class="ios-block">'
                . '<p class="desc clamp">' . nl2br(self::esc($description)) . '</p>'
                . '<button type="button" class="clamp-toggle" hidden data-more="' . self::esc($t['more'] ?? 'more') . '" data-less="' . self::esc($t['less'] ?? 'less') . '">' . self::esc($t['more'] ?? 'more') . '</button>'
                . ($tagsHtml !== '' ? '<div class="tags">' . $tagsHtml . '</div>' : '')
                . '</section>';
        }

        if ($total > 0 || $iosReviewsCardsHtml !== '') {
            $iosPage .= '<section class="ios-block">'
                . '<div class="ios-block-header"><h2>' . self::esc($t['ratings_reviews'] ?? 'Ratings & Reviews') . '</h2><span class="ios-link">' . self::esc($t['see_all'] ?? 'See All') . '</span></div>'
                . '<div class="ratings-row ios-ratings-summary">'
                . '<div class="big-avg">' . number_format($avg, 1, '.', '') . '<div class="ios-out-of">out of 5</div></div>'
                . '<div class="hist">' . $histogram . '<div class="ios-ratings-total">' . $totalFormatted . ' ' . self::esc($t['ratings_count_label'] ?? 'Ratings') . '</div></div>'
                . '</div>'
                . ($iosReviewsCardsHtml !== '' ? '<div class="ios-reviews-scroll">' . $iosReviewsCardsHtml . '</div>' : '')
                . '</section>';
        }

        // What's New sits after the ratings block — the same section order a
        // real product page uses (preview → description → ratings → version
        // history → information).
        if ($c['whats_new_enabled'] && trim((string) $c['whats_new_text']) !== '') {
            $iosPage .= '<section class="ios-block">'
                . '<div class="ios-block-header"><h2>' . self::esc($t['whats_new'] ?? 'What’s New') . '</h2><span class="ios-link">' . self::esc($t['version_history'] ?? 'Version History') . '</span></div>'
                . '<div class="ios-ver-line">' . self::esc($t['version'] ?? 'Version') . ' ' . self::esc($c['version']) . ' · 2d ago</div>'
                . '<p class="desc">' . nl2br(self::esc($c['whats_new_text'])) . '</p>'
                . '</section>';
        }

        $iosPage .= '<section class="ios-block ios-info-table">'
            . '<div class="ios-block-header"><h2>' . self::esc($t['information'] ?? 'Information') . '</h2></div>'
            . '<div class="ios-info-row"><span class="ios-info-label">' . self::esc($t['provider'] ?? 'Provider') . '</span><span class="ios-info-val">' . self::esc($c['developer'] !== '' ? $c['developer'] : 'Orbitra LLC') . '</span></div>'
            . '<div class="ios-info-row"><span class="ios-info-label">' . self::esc($t['size'] ?? 'Size') . '</span><span class="ios-info-val">48.2 MB</span></div>'
            . '<div class="ios-info-row"><span class="ios-info-label">' . self::esc($t['category'] ?? 'Category') . '</span><span class="ios-info-val">' . self::esc($c['category']) . '</span></div>'
            . '<div class="ios-info-row"><span class="ios-info-label">' . self::esc($t['compatibility'] ?? 'Compatibility') . '</span><span class="ios-info-val">' . self::esc($t['compatibility_val'] ?? 'Works on this iPhone') . '</span></div>'
            . '<div class="ios-info-row"><span class="ios-info-label">' . self::esc($t['languages'] ?? 'Languages') . '</span><span class="ios-info-val">' . self::esc($t['languages_val'] ?? 'English and 6 more') . '</span></div>'
            . '<div class="ios-info-row"><span class="ios-info-label">' . self::esc($t['age_rating'] ?? 'Age Rating') . '</span><span class="ios-info-val">' . self::esc($t['age_val'] ?? '17+') . '</span></div>'
            . '</section>';

        if ($c['bottom_menu']) {
            $iosPage .= '<nav class="ios-tab-bar">'
                . '<div class="ios-tab-item"><span class="ios-tab-icon">📰</span><span>' . self::esc($t['today'] ?? 'Today') . '</span></div>'
                . '<div class="ios-tab-item active"><span class="ios-tab-icon">🚀</span><span>' . self::esc($t['games'] ?? 'Games') . '</span></div>'
                . '<div class="ios-tab-item"><span class="ios-tab-icon">📱</span><span>' . self::esc($t['apps'] ?? 'Apps') . '</span></div>'
                . '<div class="ios-tab-item"><span class="ios-tab-icon">🕹️</span><span>' . self::esc($t['arcade'] ?? 'Arcade') . '</span></div>'
                . '<div class="ios-tab-item"><span class="ios-tab-icon">🔍</span><span>' . self::esc($t['search'] ?? 'Search') . '</span></div>'
                . '</nav>';
        }
        $iosPage .= '</div>';

        $preloader = $c['preloader']
            ? '<div id="pwa-preloader" class="preloader"><span class="spin"></span></div>'
            : '';
        $share = $c['show_share']
            ? '<div class="share-row"><span class="share-btn">👍</span><span class="share-btn">🔗</span><span class="share-btn">✉️</span></div>'
            : '';

        // Install-instructions overlay — the fallback for every browser without
        // a native install prompt. Both platform lists render and CSS keyed on
        // data-store (the UA sniff in <head>) shows the right one: the Safari
        // steps on iOS, the browser-menu steps on Android Firefox/Opera. The
        // iOS list only exists while ios_flow=instruction ("default" relies on
        // the browser's own Add-to-Home-Screen affordances); the Android list
        // is unconditional — it is the only instruction those browsers ever get.
        $instrOverlay = '<div id="pwa-instr" class="ios-overlay" hidden><div class="ios-card">'
            . '<h3>' . self::esc($t[0]) . '</h3>'
            . ($c['ios_flow'] === 'instruction'
                ? '<ol class="flow-instr-ios"><li>' . self::esc($t[1]) . '</li><li>' . self::esc($t[2]) . '</li>'
                . '<li>' . self::esc($t[3]) . '</li><li>' . self::esc($t[4]) . '</li></ol>'
                : '')
            . '<ol class="flow-instr-android"><li>' . self::esc($t[7] ?? $t[0]) . '</li><li>' . self::esc($t[8] ?? $t[0]) . '</li><li>' . self::esc($t[9] ?? $t[0]) . '</li></ol>'
            . '<button type="button" id="pwa-instr-close">' . self::esc($t[6]) . '</button>'
            . '</div></div>';

        // In-app webview card (Instagram/Facebook/TikTok built-in browsers and
        // generic WebView containers): installation is impossible there and
        // the visit would burn on a dead Install button. One dismissible card
        // explains how to reopen the page in a real browser; the funnel
        // underneath keeps running (beacons, auto-redirect) for operators who
        // prefer to send the visitor on anyway.
        $inappOverlay = '<div id="pwa-inapp" class="ios-overlay" hidden><div class="ios-card">'
            . '<h3>' . self::esc($t['inapp_title']) . '</h3>'
            . '<p class="ios-push-text">' . self::esc($t['inapp_text']) . '</p>'
            . '<ol class="flow-instr-ios"><li>' . self::esc($t['inapp_step_ios']) . '</li></ol>'
            . '<ol class="flow-instr-android"><li>' . self::esc($t['inapp_step_android']) . '</li></ol>'
            . '<button type="button" id="pwa-inapp-close">' . self::esc($t[6]) . '</button>'
            . '</div></div>';

        // Push subscription screen (NOTIFICATION_* funnel step): shown by the
        // page JS only when the serve-time {vapid_public} macro carries a key
        // — no keys configured, no screen. Markup/strings stay inert otherwise.
        $pushScreen = '';
        if ($c['push_enabled']) {
            $pushScreen = '<div id="pwa-push" class="ios-overlay" hidden><div class="ios-card">'
                . '<h3>' . self::esc($t['push_title']) . '</h3>'
                . '<p class="ios-push-text">' . self::esc($t['push_text']) . '</p>'
                . '<button type="button" id="pwa-push-allow" class="ios-push-allow">' . self::esc($t['push_allow']) . '</button>'
                . '<button type="button" id="pwa-push-later" class="ios-push-later">' . self::esc($t['push_later']) . '</button>'
                . '</div></div>';
        }

        // In-app screen for app_action=screen: what the INSTALLED app shows
        // instead of the store listing. The CTA leads into the funnel.
        $iconInner = $iconSrc !== ''
            ? '<img src="' . self::esc($iconSrc) . '" alt="">'
            : '<span class="appscr-avatar-txt">' . self::esc(mb_substr($appName, 0, 1)) . '</span>';
        $appScreen = '';
        if ($c['app_action'] === 'screen') {
            $appScreen = self::appScreenHtml(
                [
                    'template'    => $c['app_screen_type'],
                    'title'       => $c['app_screen_title'],
                    'text'        => $c['app_screen_text'],
                    'button'      => $c['app_screen_button'],
                    'image'       => $c['app_screen_image'],
                    'custom_html' => $c['app_screen_custom_html'],
                    'custom_js'   => $c['app_screen_custom_js'],
                ],
                '',
                ['appName' => $appName, 'iconInner' => $iconInner, 'category' => $c['category']],
                'pwa-app-screen',
                true
            );
        }

        // ------------------------------------------------------------------
        // FUNNEL STEPS — the configurable in-browser flow. The first enabled
        // step is what a cold visitor sees first ("store" by default, so every
        // legacy config renders exactly what it always did). The store markup
        // is already on the page; instructions/push/screen steps render here.
        // A push step without push tech configured would be a dead end the
        // visitor cannot get past, so it never joins the flow.
        // ------------------------------------------------------------------
        $flowIds = [];
        $flowScreensHtml = '';
        foreach ($c['funnel'] as $flowStep) {
            if (empty($flowStep['enabled'])) {
                continue;
            }
            if ($flowStep['type'] === 'store') {
                $flowIds[] = $flowStep['id'];
                continue;
            }
            if ($flowStep['type'] === 'instructions') {
                $flowIds[] = $flowStep['id'];
                $flowScreensHtml .= self::instructionsStepHtml($t, $c);
                continue;
            }
            if ($flowStep['type'] === 'push') {
                if (empty($c['push_enabled'])) {
                    continue;
                }
                $flowIds[] = $flowStep['id'];
                $flowScreensHtml .= self::flowPushStepHtml($t);
                continue;
            }
            $flowIds[] = $flowStep['id'];
            $flowScreensHtml .= self::appScreenHtml(
                $flowStep,
                'fs' . $flowStep['id'] . '_',
                ['appName' => $appName, 'iconInner' => $iconInner, 'category' => $c['category']],
                'pwa-flow-' . $flowStep['id'],
                true,
                $flowStep['id'],
                true
            );
        }
        $cfgForJs['flow'] = $flowIds;
        // The two serve-time placeholders stay literal in the source: the
        // lander route replaces them per request, so the SW's network-first
        // navigation rule always pairs a fresh page with a fresh click id.
        $js = <<<'JS'
(function () {
  var cfg = __CFG_JSON__;
  var subid = '__SUBID__';
  var lpUrl = '__LP_URL__';
  var campaignUrl = '__CAMPAIGN_URL__';
  var VAPID = '__VAPID_PUBLIC__';
  var isStandalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
  // __PWA_FORCE_IOS is set only by the constructor's iOS preview.
  var isIOS = window.__PWA_FORCE_IOS === true
    || /iPad|iPhone|iPod/.test(navigator.userAgent)
    || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  // In-app webviews (Instagram/Facebook/TikTok built-in browsers, generic
  // Android WebView, iOS WKWebView outside Safari) cannot install PWAs —
  // that visit gets the "open in a real browser" card instead of a dead
  // Install button. Known iOS browser tokens are excluded so Chrome/Firefox/
  // Edge on iOS (all WebKit, all with their own token) never match.
  var isAndroid = /Android/i.test(navigator.userAgent);
  var inAppWebview = (function () {
    var ua = navigator.userAgent || '';
    if (/Instagram|FBAN|FBAV|FB_IAB|TikTok|Snapchat|musical_ly|LinkedIn|Pinterest|barcelona|okhttp/i.test(ua)) return true;
    if (isAndroid && /;\s*wv\)/.test(ua)) return true;
    if (isIOS && /AppleWebKit/.test(ua) && !/Safari|CriOS|FxiOS|EdgiOS|OPiOS|Opt\/|DuckDuckGo|Yandex|GSA\/|GoogleSearch/.test(ua)) return true;
    return false;
  })();
  var installingEl = document.getElementById('pwa-installing');

  // The escape round-trip's second half: this page was opened in a REAL
  // browser from the &subid=…&_ext=1 URL the webview left behind. One beacon
  // closes the loop (escapes vs returns = the success rate in the funnel
  // card), then the escape params leave the address bar — a copy-pasted or
  // reloaded link must not re-beacon. sendBeacon: replaceState alone does not
  // keep the request alive, but the pair runs in one tick before any
  // navigation here, so the plain beacon path is enough.
  try {
    var extMark = new URL(location.href);
    if (extMark.searchParams.get('_ext') === '1' && !inAppWebview) {
      beacon('inapp_return');
      extMark.searchParams.delete('_ext');
      history.replaceState(null, '', extMark.toString());
    }
  } catch (e) {}

  // THE registration, and it runs before anything else in this IIFE.
  //
  // It used to sit at the BOTTOM, inside a window.load listener — below the
  // standalone branch, which ends in `return`. So in the installed app (the
  // only place that ever asks for notifications) the IIFE returned before this
  // line was ever reached and NO service worker was registered. iOS gives a
  // Home Screen web app its own storage partition, so the registration Safari
  // made on the store page did not carry over either: inside the app there was
  // no worker at all, navigator.serviceWorker.ready never resolved, and the
  // push flow sat there until the fail-safe fired and threw the visitor at the
  // offer. That is the whole "I press Allow and nothing happens" report.
  //
  // Registering first also removes the window.load dependency: a visitor can
  // answer the card a second after the app opens, long before load fires on a
  // slow network.
  if ('serviceWorker' in navigator) {
    // Sandbox previews (constructor iframe without allow-same-origin) throw on
    // the property ACCESS itself — .catch() would not help.
    try { navigator.serviceWorker.register('sw.js').catch(function () {}); } catch (e) {}
  }

  function beacon(kind, reason) {
    // sendBeacon, not new Image(): every funnel answer here is followed in the
    // same tick by performAppAction() -> window.location, and a navigation
    // CANCELS an image request that has not left the browser yet. That is why
    // a fired 45s fail-safe still left push_fail_reason NULL in production —
    // the diagnosis died with the page it was diagnosing.
    if (!subid) return;
    var url = '/pixel.gif?action=pwa&kind=' + encodeURIComponent(kind)
      + (reason ? '&reason=' + encodeURIComponent(reason) : '')
      + '&subid=' + encodeURIComponent(subid) + '&_=' + Date.now();
    try { if (navigator.sendBeacon && navigator.sendBeacon(url)) return; } catch (e) {}
    try { if (window.fetch) { fetch(url, { keepalive: true, mode: 'no-cors' }).catch(function () {}); return; } } catch (e) {}
    var img = new Image();
    img.src = url;
  }
  function redirect() { if (lpUrl) window.location.href = lpUrl; }
  function later(sec, fn) { if (sec > 0) setTimeout(fn, sec * 1000); else fn(); }

  // Synthesized audio & haptics for casino/gaming atmosphere
  function playTick() {
    if (!cfg.sound) return;
    try {
      var ctx = new (window.AudioContext || window.webkitAudioContext)();
      var osc = ctx.createOscillator();
      var g = ctx.createGain();
      osc.type = 'triangle';
      osc.frequency.setValueAtTime(600, ctx.currentTime);
      osc.frequency.exponentialRampToValueAtTime(150, ctx.currentTime + 0.04);
      g.gain.setValueAtTime(0.2, ctx.currentTime);
      g.gain.exponentialRampToValueAtTime(0.01, ctx.currentTime + 0.04);
      osc.connect(g);
      g.connect(ctx.destination);
      osc.start();
      osc.stop(ctx.currentTime + 0.04);
    } catch (e) {}
  }

  function playWin() {
    if (!cfg.sound) return;
    try {
      var ctx = new (window.AudioContext || window.webkitAudioContext)();
      [523.25, 659.25, 783.99, 1046.50].forEach(function (freq, i) {
        var osc = ctx.createOscillator();
        var g = ctx.createGain();
        osc.type = 'triangle';
        osc.frequency.value = freq;
        g.gain.setValueAtTime(0.25, ctx.currentTime + i * 0.1);
        g.gain.exponentialRampToValueAtTime(0.01, ctx.currentTime + i * 0.1 + 0.35);
        osc.connect(g);
        g.connect(ctx.destination);
        osc.start(ctx.currentTime + i * 0.1);
        osc.stop(ctx.currentTime + i * 0.1 + 0.35);
      });
    } catch (e) {}
  }

  function vib(pat) {
    if (!cfg.vibration) return;
    if (navigator.vibrate) try { navigator.vibrate(pat); } catch (e) {}
  }

  function startTimer() {
    var els = document.querySelectorAll('.pwa-countdown');
    if (!els.length) return;
    var sec = 299;
    var t = setInterval(function () {
      sec--;
      if (sec < 0) { clearInterval(t); return; }
      var m = String(Math.floor(sec / 60)).padStart(2, '0');
      var s = String(sec % 60).padStart(2, '0');
      for (var i = 0; i < els.length; i++) els[i].textContent = m + ':' + s;
    }, 1000);
  }

  // Expose helpers globally so custom mini-games & tracking scripts can call them
  window.orbitraRedirect = redirect;
  window.orbitraBeacon = beacon;
  window.redirect = redirect;
  window.beacon = beacon;

  // --- Flow: the configurable in-browser funnel -----------------------------
  // cfg.flow lists the enabled step ids in operator order; the first one is
  // what a cold visitor sees. Every activation beacons kind=screen so the
  // tracker can report views per screen, and runs the step's own script on
  // FIRST activation (parse-time would fire ad pixels for screens the
  // visitor never reached).
  var flow = [];
  try { if (cfg.flow && cfg.flow.length) flow = cfg.flow.slice(); } catch (e) {}
  var flowIdx = -1;
  var flowJsDone = {};
  function flowElFor(id) {
    var els = document.querySelectorAll('[data-flow-screen]');
    for (var i = 0; i < els.length; i++) {
      if (els[i].getAttribute('data-flow-screen') === id) return els[i];
    }
    return null;
  }
  function beaconScreen(id) {
    if (!subid) return;
    var url = '/pixel.gif?action=pwa&kind=screen&screen=' + encodeURIComponent(id)
      + '&subid=' + encodeURIComponent(subid) + '&_=' + Date.now();
    try { if (navigator.sendBeacon && navigator.sendBeacon(url)) return; } catch (e) {}
    try { if (window.fetch) { fetch(url, { keepalive: true, mode: 'no-cors' }).catch(function () {}); return; } } catch (e) {}
    var img = new Image();
    img.src = url;
  }
  function runFlowJs(id) {
    if (flowJsDone[id]) return;
    flowJsDone[id] = true;
    var nodes = document.querySelectorAll('script[data-flow-js]');
    for (var i = 0; i < nodes.length; i++) {
      if (nodes[i].getAttribute('data-flow-js') !== id) continue;
      try { (new Function(nodes[i].textContent))(); } catch (e) {}
    }
  }
  function flowPushWorth() {
    // A push step with nothing left to ask (no key, no support, answered
    // before) must not become a dead end — flowNext() skips it instead.
    if (!cfg.push || !VAPID || !('PushManager' in window) || !('Notification' in window)) return false;
    try { if (localStorage.getItem('orbitra_push_done')) return false; } catch (e) {}
    return Notification.permission === 'default';
  }
  function showFlowScreen(id) {
    var el = flowElFor(id);
    if (!el) {
      // The store listing is plain page content, not a [data-flow-screen]
      // section. Showing it means hiding every funnel overlay AND dropping the
      // flow-first gate (data-flow-first CSS hides .store-layout while a funnel
      // step is the first screen), so the base page shows through.
      if (id === 'store') {
        var ov = document.querySelectorAll('[data-flow-screen]');
        for (var oi = 0; oi < ov.length; oi++) { ov[oi].hidden = true; }
        document.documentElement.setAttribute('data-flow-first', 'store');
        flowIdx = flow.indexOf(id); beaconScreen(id);
      }
      return;
    }
    var els = document.querySelectorAll('[data-flow-screen]');
    for (var i = 0; i < els.length; i++) { els[i].hidden = els[i] !== el; }
    flowIdx = flow.indexOf(id);
    if (flowIdx < 0) flowIdx = 0; // preview forcing a step outside cfg.flow
    beaconScreen(id);
    runFlowJs(id);
  }
  function flowNext() {
    if (flowIdx < 0) return false;
    for (var i = flowIdx + 1; i < flow.length; i++) {
      if (flow[i] === 'push' && !flowPushWorth()) continue;
      showFlowScreen(flow[i]);
      return true;
    }
    return false;
  }
  function flowExhausted() {
    // The flow ran out after an answer that leaves no screen to show (the
    // push card). A browser visit's funnel job is done — hand the visitor
    // to the offer; the screen app action keeps them on the page instead,
    // matching what the installed app would do.
    if (cfg.appAction === 'screen') { showAppScreen(); return; }
    redirect();
  }
  window.orbitraFlow = {
    next: flowNext,
    goto: function (id) { showFlowScreen(String(id)); }
  };

  var preloader = document.getElementById('pwa-preloader');
  if (preloader) { setTimeout(function () { preloader.classList.add('done'); }, 600); }

  var deferred = null;
  function instrOverlay(show) {
    var el = document.getElementById('pwa-instr');
    if (el) el.hidden = !show;
  }
  var closeBtn = document.getElementById('pwa-instr-close');
  if (closeBtn) closeBtn.addEventListener('click', function () { instrOverlay(false); });
  var inappEl = document.getElementById('pwa-inapp');
  var inappClose = document.getElementById('pwa-inapp-close');
  if (inappClose) inappClose.addEventListener('click', function () { if (inappEl) inappEl.hidden = true; });

  // --- Push subscription (NOTIFICATION_* funnel step) ----------------------
  // Self-healing like any production push client: a visitor who already
  // granted permission re-syncs the browser subscription on every open, so a
  // POST lost to the funnel redirect (or a rotated VAPID key) repairs itself
  // instead of silently dropping the subscriber. orbitra_push_done marks only
  // answers the visitor actually gave — a transport failure must not burn
  // the one prompt forever.
  var pushDone = false;
  try { pushDone = !!localStorage.getItem('orbitra_push_done'); } catch (e) {}
  function pushSupported() {
    return cfg.push && VAPID && 'PushManager' in window && 'Notification' in window;
  }
  function pushAvailable() {
    return pushSupported() && Notification.permission !== 'denied' && !pushDone;
  }
  var pushBusy = false;
  var pushSettled = false;
  function afterPush(markDone) {
    // The visitor answered the prompt INSIDE the installed app — mark the
    // offer as made and hand control to the configured app action. Guarded:
    // the fail-safe timer and the real completion callback both land here,
    // and running performAppAction() twice would fire two redirects.
    // markDone=false leaves orbitra_push_done unset so the next standalone
    // open retries via the silent sync instead of never asking again.
    if (pushSettled) return;
    pushSettled = true;
    if (markDone) {
      try { localStorage.setItem('orbitra_push_done', '1'); } catch (e) {}
    }
    var el = document.getElementById('pwa-push');
    if (el) el.hidden = true;
    var flowPushEl = document.getElementById('pwa-flow-push');
    if (flowPushEl) flowPushEl.hidden = true;
    // In the browser flow the card is a step: advance past it. Only when the
    // flow is out of steps does the configured app action take over (and an
    // exhausted cold flow hands the visitor to the offer — see
    // flowExhausted; the standalone open has flowIdx < 0 and keeps the
    // legacy behavior exactly).
    if (flowIdx >= 0) {
      if (flowNext()) return;
      flowExhausted();
      return;
    }
    performAppAction();
  }
  function swReady(ms) {
    // ready has no timeout of its own — an unregistered or wedged worker hangs
    // here forever. A miss is its own diagnosis ('noreg'), not a failed
    // subscription, and the two need completely different fixes.
    if (!('serviceWorker' in navigator)) return Promise.resolve(null);
    return Promise.race([
      navigator.serviceWorker.ready,
      new Promise(function (res) { setTimeout(function () { res(null); }, ms || 5000); })
    ]).catch(function () { return null; });
  }
  // Hand the subscription to the worker and walk away. The worker finishes
  // subscribe() + POST /push_subscribe under waitUntil, so it survives the
  // navigation this page is about to make — see the long note in sw.js. The
  // visitor never waits for the network: no fail-safe timer, no 45s stall.
  function delegateSubscribe(reg) {
    if (!reg) return false;
    var worker = reg.active || navigator.serviceWorker.controller;
    if (!worker || !worker.postMessage) return false;
    try {
      worker.postMessage({ type: 'orbitra-subscribe', subid: subid, lang: navigator.language || '' });
      return true;
    } catch (e) { return false; }
  }
  // The HANDOVER is the only thing the visitor waits for — a local postMessage
  // to an already-activated worker, normally single-digit milliseconds. What
  // used to be waited on (subscribe + POST, a push-service round trip that can
  // take tens of seconds on a cold iOS install) now happens inside the worker
  // after this page is gone. The cap exists only so a worker that never
  // activates cannot hold the app: it reports 'noreg' and the visitor goes.
  function startSubscribe(next) {
    var settled = false;
    function go(why) {
      if (settled) return;
      settled = true;
      if (why) beacon('pushfail', why);
      if (next) next();
    }
    setTimeout(function () { go('noreg'); }, 8000);
    swReady(8000).then(function (reg) {
      if (!reg) return go('noreg');
      if (!delegateSubscribe(reg)) return go('noworker');
      go(null);
    });
  }
  function enablePush() {
    if (pushBusy) return;
    pushBusy = true;
    beacon('prompt'); // the permission dialog is about to be shown
    Notification.requestPermission().then(function (perm) {
      if (perm !== 'granted') {
        beacon('decline', Notification.permission === 'denied' ? 'denied' : 'dismissed');
        afterPush(true);
        return;
      }
      // Granted is the visitor's answer, so the prompt is spent either way —
      // and a granted permission means the next standalone open re-runs the
      // silent sync below, which repairs anything that did not land now.
      startSubscribe(function () { afterPush(true); });
    }).catch(function () {
      // requestPermission itself threw: no answer was given, so leave the card
      // available for the next open.
      beacon('pushfail', 'prompt');
      afterPush(false);
    });
  }
  function showPush() {
    // The notification offer belongs to the INSTALLED app, never to the store
    // listing — asking on the listing burns the one permission prompt the
    // browser grants before the visitor has installed anything. The caller
    // already checks isStandalone; this second gate is what a CSS or markup
    // regression has to get past to put the card back on the listing.
    if (!isStandalone) return;
    var el = document.getElementById('pwa-push');
    if (el) el.hidden = false;
  }
  function showAppScreen() {
    var el = document.getElementById('pwa-app-screen');
    if (el) el.hidden = false;
  }
  function performAppAction() {
    // What the INSTALLED app does on open: 'offer' = straight into the
    // funnel, 'screen' = custom in-app screen whose CTA leads there,
    // 'store' = keep showing the listing (useful while testing).
    if (cfg.appAction === 'campaign') { if (campaignUrl) window.location.href = campaignUrl; return; }
    if (cfg.appAction === 'offer') { redirect(); return; }
    if (cfg.appAction === 'screen') { showAppScreen(); return; }
  }
  var appCta = document.getElementById('pwa-app-cta');
  if (appCta) appCta.addEventListener('click', function () { beacon('intent'); redirect(); });
  var pushAllow = document.getElementById('pwa-push-allow');
  var pushLater = document.getElementById('pwa-push-later');
  if (pushAllow) pushAllow.addEventListener('click', enablePush);
  if (pushLater) pushLater.addEventListener('click', afterPush);
  // The flow's own push card (shown in the browser flow, not standalone):
  // same permission machinery, but "Not now" answers the step and advances.
  var flowPushAllow = document.getElementById('pwa-flow-push-allow');
  var flowPushLater = document.getElementById('pwa-flow-push-later');
  if (flowPushAllow) flowPushAllow.addEventListener('click', enablePush);
  if (flowPushLater) flowPushLater.addEventListener('click', function () { afterPush(false); });

  // --- Slot & wheel engines: one factory per container ----------------------
  // The templates exist in several copies on one page (the installed-app
  // screen plus every funnel "screen" step), so element ids are prefixed per
  // copy and the engines query scoped to their own section — never by a bare
  // document id. The claim buttons stay global .install-trigger handles.
  function wireSlotEngine(root) {
    if (!root) return;
    var slotSpinBtn = root.querySelector('.pwa-slot-spin-btn');
    if (!slotSpinBtn) return;
    var slotWinModal = root.querySelector('.pwa-slot-win-modal');
    var slotMsg = root.querySelector('.pwa-slot-msg');
    var slotBalance = root.querySelector('.pwa-slot-balance');
    var reels = root.querySelectorAll('.pwa-reel');
    var r0 = reels[0], r1 = reels[1], r2 = reels[2];
    var isSlotSpinning = false;
    slotSpinBtn.addEventListener('click', function () {
      if (isSlotSpinning) return;
      isSlotSpinning = true;
      beacon('intent');
      vib([40, 30, 40]);
      slotSpinBtn.disabled = true;
      if (slotMsg) slotMsg.textContent = 'SPINNING THE REELS...';
      if (r0) r0.classList.add('spinning');
      if (r1) setTimeout(function(){ r1.classList.add('spinning'); }, 150);
      if (r2) setTimeout(function(){ r2.classList.add('spinning'); }, 300);

      var tickInterval = setInterval(playTick, 180);

      setTimeout(function () {
        if (r0) { r0.classList.remove('spinning'); r0.querySelector('.pwa-reel-strip').style.transform = 'translateY(-240px)'; vib(30); }
      }, 1400);
      setTimeout(function () {
        if (r1) { r1.classList.remove('spinning'); r1.querySelector('.pwa-reel-strip').style.transform = 'translateY(-240px)'; vib(30); }
      }, 1700);
      setTimeout(function () {
        clearInterval(tickInterval);
        if (r2) { r2.classList.remove('spinning'); r2.querySelector('.pwa-reel-strip').style.transform = 'translateY(-240px)'; }
        if (slotBalance) slotBalance.textContent = '25,000 COINS!';
        if (slotMsg) slotMsg.textContent = '🎉 JACKPOT WINNER!';
        playWin();
        vib([80, 50, 150, 50, 200]);
        setTimeout(function () {
          if (slotWinModal) slotWinModal.hidden = false;
          startTimer();
          isSlotSpinning = false;
        }, 500);
      }, 2000);
    });
  }

  function wireWheelEngine(root) {
    if (!root) return;
    var wheelSpinBtn = root.querySelector('.pwa-wheel-spin-btn');
    if (!wheelSpinBtn) return;
    var wheelDisc = root.querySelector('.pwa-wheel-disc');
    var wheelWinModal = root.querySelector('.pwa-wheel-win-modal');
    var isWheelSpinning = false;
    wheelSpinBtn.addEventListener('click', function () {
      if (isWheelSpinning) return;
      isWheelSpinning = true;
      beacon('intent');
      vib([50, 40, 50]);
      wheelSpinBtn.disabled = true;
      if (wheelDisc) {
        var targetDeg = 1800 + 337.5;
        wheelDisc.style.transition = 'transform 3.5s cubic-bezier(0.12, 0.95, 0.2, 1)';
        wheelDisc.style.transform = 'rotate(' + targetDeg + 'deg)';
      }
      var wTick = setInterval(playTick, 240);
      setTimeout(function () {
        clearInterval(wTick);
        playWin();
        vib([100, 60, 200]);
        if (wheelWinModal) wheelWinModal.hidden = false;
        startTimer();
        isWheelSpinning = false;
      }, 3700);
    });
  }

  wireSlotEngine(document.getElementById('pwa-app-screen'));
  wireWheelEngine(document.getElementById('pwa-app-screen'));
  var flowContainers = document.querySelectorAll('[data-flow-screen]');
  for (var fci = 0; fci < flowContainers.length; fci++) {
    wireSlotEngine(flowContainers[fci]);
    wireWheelEngine(flowContainers[fci]);
  }

  function handleInstallClick() {
    beacon('intent');
    // A CTA inside the browser flow advances to the next step; the native
    // install prompt fires once the flow is out of steps (the operator
    // decides where that happens by ordering the funnel).
    if (flowIdx >= 0 && flowNext()) return;
    if (isStandalone || window.__PWA_FORCE_APP_SCREEN === true) { later(0, redirect); return; }
    if (isIOS) { if (cfg.instrIos) instrOverlay(true); return; }
    if (deferred) {
      if (installingEl) installingEl.hidden = false;
      deferred.prompt();
      deferred.userChoice.then(function (choice) {
        deferred = null;
        if (choice && choice.outcome === 'accepted') {
          // appinstalled fires separately and drives the redirect.
        } else {
          if (installingEl) installingEl.hidden = true;
          if (cfg.decline > 0) later(cfg.decline, redirect);
        }
      });
    } else {
      // No native prompt here (Firefox/Opera on Android, webviews): show the
      // browser-menu instructions for THIS platform — the overlay carries
      // both lists and data-store CSS picks the Android one.
      instrOverlay(true);
    }
  }

  var triggers = document.querySelectorAll('.install-trigger');
  for (var i = 0; i < triggers.length; i++) {
    triggers[i].addEventListener('click', handleInstallClick);
  }

  window.addEventListener('beforeinstallprompt', function (e) {
    e.preventDefault();
    deferred = e;
    if (installingEl) installingEl.hidden = true;
  });
  window.addEventListener('appinstalled', function () {
    beacon('install');
    instrOverlay(false);
    if (installingEl) installingEl.hidden = false;
    // The store page never asks for notifications — the installed app does
    // (see the standalone branch). Straight to the offer per config here.
    later(cfg.install, redirect);
  });

  if (window.__PWA_FORCE_APP_SCREEN === true) {
    showAppScreen();
  }

  if (isStandalone) {
    beacon('open');
    if (isIOS) {
      // No beforeinstallprompt on iOS: the first standalone launch IS the
      // install confirmation. The server NULL-guard dedups anyway.
      var key = 'orbitra_pwa_installed';
      try {
        if (!localStorage.getItem(key)) { beacon('install'); localStorage.setItem(key, '1'); }
      } catch (e) { beacon('install'); }
    }
    // Diagnostic, not a funnel answer: report once per browser WHY this device
    // can never see the push card (nokey / unsupported / insecure). It rides
    // its own beacon kind so it never touches the funnel timestamps.
    if (cfg.push && !pushSupported()) {
      var pushWhy = !VAPID ? 'nokey'
        : (!('PushManager' in window) ? (window.isSecureContext ? 'unsupported' : 'insecure') : 'unsupported');
      try {
        if (!localStorage.getItem('orbitra_push_fail_seen')) {
          localStorage.setItem('orbitra_push_fail_seen', '1');
          beacon('pushfail', pushWhy);
        }
      } catch (e) { /* private mode: skip rather than beacon on every open */ }
    }
    // The installed app is the right place for the push offer — once per
    // browser. After the answer (or with push disabled) the configured app
    // action takes over.
    // A visitor who already granted permission gets the silent sync first: it
    // counts a subscription whose POST was lost to a redirect (or that
    // predates a VAPID rotation) without spending another prompt. Only an
    // unanswered visitor still sees the card.
    if (pushSupported() && Notification.permission === 'granted') {
      // Already granted: re-hand the subscription to the worker on every open.
      // Idempotent — the worker reuses a healthy subscription and the ingest
      // upserts on endpoint — so this is what repairs a POST lost to an
      // earlier redirect, or a subscription orphaned by a VAPID rotation.
      // Nothing is awaited: the app action fires now and the worker finishes
      // behind it, which is the entire point of moving the job into sw.js.
      startSubscribe(performAppAction);
      return;
    }
    if (pushAvailable()) { showPush(); return; }
    performAppAction();
    return;
  }

  // Cold (browser) visit: open the first funnel step. With the default
  // [store] funnel this re-creates today's behavior — plus the screen-view
  // beacon every step now sends. The auto-redirect timer stays global: it
  // fires into the offer no matter which step is on screen.
  if (inAppWebview && cfg.inapp_escape) {
    // Leave the FB/IG/TikTok webview for a real browser. A PWA cannot be
    // installed inside a webview, so staying means a guaranteed funnel loss;
    // the escape carries the click id, so the real browser continues THIS
    // click (the landing reads &subid= when its cookie jar is empty — see
    // index.php). Android goes through an intent (Chrome, with the current
    // URL as the fallback when Chrome is absent); iOS 17+ understands the
    // x-safari- scheme; older iOS keeps the instruction card below. The
    // beacon fires first: the very next line navigates away, and a beacon
    // sent after navigation dies with the page.
    beacon('inapp_escape');
    var escUrl = new URL(location.href);
    if (subid) { escUrl.searchParams.set('subid', subid); }
    escUrl.searchParams.set('_ext', '1');
    var iosMajor = 0;
    var osM = /OS (\d+)[_]/.exec(navigator.userAgent || '');
    if (osM) { iosMajor = parseInt(osM[1], 10) || 0; }
    if (isAndroid) {
      var escTarget = escUrl.toString();
      location.href = 'intent://' + escTarget.replace(/^https?:\/\//, '')
        + '#Intent;scheme=https;package=com.android.chrome;S.browser_fallback_url='
        + encodeURIComponent(escTarget) + ';end';
    } else if (isIOS && iosMajor >= 17) {
      location.href = escUrl.toString().replace(/^https:/, 'x-safari-https:');
    } else {
      // iOS <17 has no scheme hook: the instruction card stays the answer.
      if (inappEl) inappEl.hidden = false;
    }
  } else if (inAppWebview && inappEl) {
    inappEl.hidden = false;
  }
  if (window.__PWA_FORCE_SCREEN) {
    showFlowScreen(String(window.__PWA_FORCE_SCREEN));
  } else if (flow.length > 0) {
    showFlowScreen(flow[0]);
  }
  if (cfg.auto > 0) {
    setTimeout(redirect, cfg.auto * 1000);
  }

  // Store-genre description clamp: the more/less button only appears when the
  // text actually overflows the 3-line clamp (scrollHeight beats the clamped
  // clientHeight); short blurbs stay button-less.
  Array.prototype.forEach.call(document.querySelectorAll('.clamp'), function (el) {
    var btn = el.parentNode ? el.parentNode.querySelector('.clamp-toggle') : null;
    if (!btn) { return; }
    var more = btn.getAttribute('data-more') || 'more';
    var less = btn.getAttribute('data-less') || 'less';
    if (el.scrollHeight > el.clientHeight + 2) { btn.hidden = false; }
    btn.addEventListener('click', function () {
      var open = el.classList.toggle('open');
      btn.textContent = open ? less : more;
    });
  });

})();
JS;
        $targetActionUrl = '{lp_url}';
        if (($c['action_target'] ?? '') === 'to_campaign' && (int) ($c['action_campaign_id'] ?? 0) > 0) {
            $targetActionUrl = '/?campaign_id=' . (int) $c['action_campaign_id'] . '&subid={subid}';
        } elseif (($c['action_target'] ?? '') === 'to_url' && trim((string) ($c['action_url'] ?? '')) !== '') {
            $targetActionUrl = trim((string) $c['action_url']);
        } elseif (($c['action_target'] ?? '') === 'not_found') {
            $targetActionUrl = '/404';
        }

        // app_action=campaign: opening the installed app goes straight into the
        // chosen campaign (its own rotation splits the traffic); empty until a
        // campaign is picked, in which case the open falls back to the listing.
        $campaignUrl = '';
        if (($c['app_action'] ?? '') === 'campaign' && (int) ($c['app_campaign_id'] ?? 0) > 0) {
            $campaignUrl = '/?campaign_id=' . (int) $c['app_campaign_id'] . '&subid={subid}';
        }

        $js = str_replace(
            ['__CFG_JSON__', '__SUBID__', '__LP_URL__', '__CAMPAIGN_URL__', '__VAPID_PUBLIC__'],
            [json_encode($cfgForJs, JSON_UNESCAPED_UNICODE), '{subid}', $targetActionUrl, $campaignUrl, '{vapid_public}'],
            $js
        );

        $css = <<<CSS
:root{--pwa-primary:$scheme;--pwa-bg:$bg;--pwa-surface:$surface;--pwa-text:$text;--pwa-muted:$muted;--pwa-border:$border;--pwa-star:#fbbc04}
*{box-sizing:border-box;margin:0;padding:0}
/* The overlays below (.ios-overlay, .pwa-modal-overlay) set display:flex,
   and an AUTHOR display rule beats the UA sheet's [hidden]{display:none}
   whatever the specificity. Without this line the install hint, the push
   prompt and the win modals render on the store page from the first paint
   and never go away when the JS sets el.hidden = true. !important so no
   later rule (or a preset's custom CSS) can win it back. */
[hidden]{display:none!important}
body{font-family:Roboto,-apple-system,'Segoe UI',Arial,sans-serif;background:var(--pwa-bg);color:var(--pwa-text);padding-bottom:64px;-webkit-font-smoothing:antialiased}

/* Store style switching */
html[data-store="app_store"] body{font-family:-apple-system,BlinkMacSystemFont,"SF Pro Display","SF Pro Text","Helvetica Neue",sans-serif}
html[data-store="app_store"] .store-gp{display:none!important}
html[data-store="app_store"] .store-ios{display:block!important}
html:not([data-store="app_store"]) .store-gp{display:block!important}
html:not([data-store="app_store"]) .store-ios{display:none!important}
/* Funnel flow: hide the store listing from first paint when a non-store step
   opens the funnel; [data-flow-screen] sections are full-screen overlays. */
html[data-flow-first]:not([data-flow-first="store"]) .store-layout{display:none!important}
[data-flow-screen]{position:fixed;inset:0;background:#070a10;z-index:40;overflow-y:auto;overflow-x:hidden;color:#fff;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;-webkit-font-smoothing:antialiased}
.flow-instr{background:var(--pwa-bg);color:var(--pwa-text);display:flex;align-items:center;justify-content:center;padding:24px;z-index:45}
.flow-instr-card{max-width:420px;width:100%}
.flow-instr-card h3{font-size:17px;margin-bottom:12px}
.flow-instr-card ol{padding-left:20px;font-size:14px;line-height:1.7}
.flow-instr-btn{margin-top:14px;background:var(--pwa-primary);color:#fff;border:none;border-radius:22px;padding:11px 26px;font-size:14px;font-weight:500;width:100%;cursor:pointer}
html[data-store="app_store"] .flow-instr-android{display:none!important}
html:not([data-store="app_store"]) .flow-instr-ios{display:none!important}

.preloader{position:fixed;inset:0;background:var(--pwa-bg);display:flex;align-items:center;justify-content:center;z-index:50;transition:opacity .35s;opacity:1}
.preloader.done{opacity:0;pointer-events:none}
.spin{width:34px;height:34px;border-radius:50%;border:3px solid var(--pwa-border);border-top-color:var(--pwa-primary);animation:pspin .8s linear infinite}
@keyframes pspin{to{transform:rotate(360deg)}}

/* Google Play Styles */
.gp-head{display:flex;align-items:center;gap:12px;padding:10px 14px;position:sticky;top:0;background:var(--pwa-bg);z-index:10}
.gp-search{flex:1;display:flex;align-items:center;gap:10px;background:var(--pwa-surface);border-radius:22px;padding:10px 16px;font-size:14px;color:var(--pwa-muted);white-space:nowrap;overflow:hidden}
.gp-search-ic{flex:none;opacity:.75}
.gp-avatar{width:32px;height:32px;border-radius:50%;background:var(--pwa-primary);color:#fff;display:flex;align-items:center;justify-content:center;font-size:14px;font-weight:600;flex:none}
.gp-hero .app-icon{width:64px;height:64px;border-radius:14px}
.gp-stats{display:flex;padding:14px 10px 2px}
.gp-stat{flex:1;display:flex;flex-direction:column;align-items:center;text-align:center;padding:0 8px;position:relative}
.gp-stat:not(:last-child)::after{content:'';position:absolute;right:0;top:14%;height:72%;width:1px;background:color-mix(in srgb, var(--pwa-muted) 50%, transparent)}
.gp-avg{font-size:18px;font-weight:600;color:var(--pwa-text);letter-spacing:-0.3px;line-height:1.25}
.gp-stat-stars{margin:2px 0}
.gp-stat-val{display:flex;align-items:center;justify-content:center;gap:4px;font-size:15px;font-weight:600;color:var(--pwa-text);min-height:28px}
.gp-stat-val svg{flex:none}
.gp-age-box{display:flex;align-items:center;justify-content:center;min-width:26px;height:26px;padding:0 4px;border:1.5px solid var(--pwa-muted);border-radius:6px;font-size:11px;font-weight:700}
.gp-stat-sub{font-size:11px;color:var(--pwa-muted);margin-top:2px}
.gp-action-row{display:flex;gap:12px;align-items:center;padding:12px 16px 6px}
.gp-action-row .install-btn{flex:1;width:auto;margin:0}
.gp-icon-btn{width:44px;height:44px;border-radius:50%;border:1px solid var(--pwa-border);background:transparent;color:var(--pwa-muted);display:flex;align-items:center;justify-content:center;flex:none;cursor:pointer}
.gp-icon-btn:active{background:var(--pwa-surface)}
.gp-snippet{padding-top:16px}
.clamp{display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden}
.clamp.open{display:block;-webkit-line-clamp:unset;overflow:visible}
.clamp-toggle{background:none;border:none;color:var(--pwa-muted);font-size:13px;font-weight:600;padding:6px 0 0;cursor:pointer}
.block-head-row{display:flex;align-items:center;justify-content:space-between}
.block-head-row h2{margin-bottom:0}
.gp-see-all{color:var(--pwa-primary);font-size:13px;font-weight:600}
.gp-reviews-scroll{display:flex;gap:10px;overflow-x:auto;padding:12px 0 8px;scrollbar-width:none}
.gp-reviews-scroll::-webkit-scrollbar{display:none}
.gp-reviews-scroll .review{width:276px;flex:none;border:1px solid var(--pwa-border);border-radius:14px;padding:12px}
.hero{padding:14px 16px 4px}
.hero-row{display:flex;gap:14px}
.app-icon{width:84px;height:84px;border-radius:18px;object-fit:cover;flex:none;background:var(--pwa-surface)}
.app-icon-fallback{display:flex;align-items:center;justify-content:center;font-size:38px;font-weight:700;color:#fff;background:var(--pwa-primary)}
.hero-info{min-width:0}
.app-name{font-size:21px;line-height:1.2;font-weight:500;word-break:break-word}
.badge{vertical-align:middle;margin-left:2px}
.dev{color:var(--pwa-primary);font-size:13px;margin-top:3px}
.sub{color:var(--pwa-muted);font-size:12px;margin-top:3px}
.mini-stars{display:inline-flex;gap:1px}
.install-btn{margin:16px 0 6px;background:var(--pwa-primary);color:#fff;border:none;border-radius:22px;padding:11px 38px;font-size:15px;font-weight:500;width:100%;cursor:pointer}
.installing{color:var(--pwa-primary);font-size:13px;text-align:center;padding-bottom:8px}
.shots{display:flex;gap:10px;overflow-x:auto;padding:12px 16px;scrollbar-width:none}
.shots::-webkit-scrollbar{display:none}
.shots .shot{height:230px;border-radius:10px;flex:none;max-width:82vw;object-fit:cover}
.block{padding:18px 16px 4px}
.block h2{font-size:16px;font-weight:500;margin-bottom:10px}
.desc{font-size:14px;line-height:1.5;color:var(--pwa-text);white-space:normal}
.tags{display:flex;flex-wrap:wrap;gap:8px;margin-top:12px}
.tag{border:1px solid var(--pwa-border);border-radius:8px;padding:6px 12px;font-size:12px;color:var(--pwa-muted)}
.ratings-row{display:flex;gap:18px;align-items:center}
.big-avg{font-size:44px;font-weight:400}
.hist{flex:1}
.hrow{display:flex;align-items:center;gap:8px;margin:2px 0}
.hnum{font-size:12px;color:var(--pwa-muted);width:8px}
.hbar{flex:1;height:6px;background:var(--pwa-surface);border-radius:3px;overflow:hidden}
.hfill{display:block;height:100%;background:var(--pwa-primary)}
.review{padding:12px 0;border-bottom:1px solid var(--pwa-border)}
.review:last-child{border-bottom:none}
.review-head{display:flex;align-items:center;gap:10px}
.avatar{width:32px;height:32px;border-radius:50%;background:var(--pwa-primary);color:#fff;display:flex;align-items:center;justify-content:center;font-size:14px;font-weight:500;flex:none}
.review-name{font-size:14px;font-weight:500;flex:1}
.review-meta{font-size:12px;color:var(--pwa-muted)}
.review-stars{display:flex;align-items:center;gap:8px;margin:6px 0 4px}
.review-likes{font-size:12px;color:var(--pwa-muted)}
.review-text{font-size:14px;line-height:1.45}
.review-reply{margin-top:10px;background:var(--pwa-surface);border-radius:10px;padding:10px 12px;font-size:13px;line-height:1.4}
.reply-author{font-weight:500;margin-bottom:4px}
.bottom-menu{position:fixed;left:0;right:0;bottom:0;background:var(--pwa-bg);border-top:1px solid var(--pwa-border);display:flex;justify-content:space-around;padding:12px 0;font-size:20px;z-index:20}
.share-row{display:flex;gap:14px;padding:6px 16px 12px}
.share-btn{width:42px;height:42px;border-radius:50%;background:var(--pwa-surface);display:flex;align-items:center;justify-content:center;font-size:18px}

/* Apple App Store Styles */
.ios-store-wrap{padding-top:4px}
.ios-nav{display:flex;align-items:center;justify-content:space-between;padding:10px 16px 6px;position:sticky;top:0;background:var(--pwa-bg);z-index:10}
.ios-nav-back{color:var(--pwa-primary);font-size:16px;display:flex;align-items:center;gap:4px;font-weight:400;cursor:pointer}
.ios-nav-share{color:var(--pwa-primary);font-size:16px;cursor:pointer}
.ios-hero{display:flex;gap:16px;padding:12px 18px 16px;align-items:flex-start}
.ios-hero .app-icon{width:112px;height:112px;border-radius:24px;border:0.5px solid var(--pwa-border);box-shadow:0 6px 16px rgba(0,0,0,0.08)}
.ios-hero-info{flex:1;min-width:0}
.ios-app-title{font-size:21px;font-weight:700;letter-spacing:-0.4px;line-height:1.2;color:var(--pwa-text)}
.ios-app-subtitle{font-size:13px;color:var(--pwa-muted);margin-top:3px;font-weight:400}
.ios-action-row{display:flex;align-items:center;gap:10px;margin-top:12px}
.ios-get-btn{background:var(--pwa-primary);color:#fff;border:none;border-radius:18px;padding:6px 20px;font-size:14px;font-weight:700;letter-spacing:0.3px;cursor:pointer}
.ios-more-btn{width:30px;height:30px;border-radius:50%;background:var(--pwa-surface);border:none;color:var(--pwa-primary);font-weight:700;font-size:14px;display:flex;align-items:center;justify-content:center;cursor:pointer}
.ios-in-app-text{font-size:9px;color:var(--pwa-muted);margin-top:4px}
.ios-metrics-ribbon{display:flex;overflow-x:auto;padding:14px 16px;border-top:0.5px solid var(--pwa-border);border-bottom:0.5px solid var(--pwa-border);margin:4px 0 16px;scrollbar-width:none}
.ios-metrics-ribbon::-webkit-scrollbar{display:none}
.ios-metric-col{flex:1;min-width:76px;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;position:relative;padding:0 8px}
.ios-metric-col:not(:last-child)::after{content:'';position:absolute;right:0;top:15%;height:70%;width:0.5px;background:var(--pwa-border)}
.ios-m-top{font-size:10px;font-weight:600;color:var(--pwa-muted);letter-spacing:0.2px}
.ios-m-main{font-size:19px;font-weight:700;color:var(--pwa-text);margin:2px 0 1px;display:flex;align-items:center;justify-content:center;height:24px}
.ios-m-sub{font-size:11px;color:var(--pwa-muted)}
.ios-block{padding:14px 18px;border-bottom:0.5px solid var(--pwa-border)}
.ios-block-header{display:flex;align-items:center;justify-content:space-between;margin-bottom:10px}
.ios-block-header h2{font-size:19px;font-weight:700;color:var(--pwa-text)}
.ios-link{color:var(--pwa-primary);font-size:14px;font-weight:400;cursor:pointer}
.ios-device-tag{font-size:12px;color:var(--pwa-muted);font-weight:500}
.ios-ver-line{font-size:13px;color:var(--pwa-muted);margin-bottom:8px}
.ios-shots .shot{height:320px;border-radius:18px;border:0.5px solid var(--pwa-border);box-shadow:0 4px 16px rgba(0,0,0,0.06)}
.ios-ratings-summary .big-avg{font-size:52px;font-weight:700;letter-spacing:-1px}
.ios-out-of{font-size:13px;color:var(--pwa-muted);font-weight:500;margin-top:-6px}
.ios-ratings-total{font-size:12px;color:var(--pwa-muted);text-align:right;margin-top:4px}
.ios-reviews-scroll{display:flex;gap:12px;overflow-x:auto;margin-top:16px;padding-bottom:6px;scrollbar-width:none}
.ios-reviews-scroll::-webkit-scrollbar{display:none}
.ios-rev-card{width:290px;flex:none;background:var(--pwa-surface);border-radius:14px;padding:14px 16px}
.ios-rev-header{display:flex;justify-content:space-between;align-items:center;margin-bottom:4px}
.ios-rev-title{font-size:13px;font-weight:600;color:var(--pwa-text)}
.ios-rev-date{font-size:11px;color:var(--pwa-muted)}
.ios-rev-stars{display:flex;gap:1px;margin-bottom:6px}
.ios-rev-body{font-size:13px;line-height:1.4;color:var(--pwa-text)}
.ios-rev-reply{margin-top:10px;background:rgba(0,0,0,0.04);border-radius:10px;padding:8px 10px;font-size:12px}
.ios-reply-head{font-weight:600;margin-bottom:2px}
.ios-info-table{padding-bottom:6px}
.ios-info-row{display:flex;justify-content:space-between;align-items:center;padding:10px 0;font-size:13px;border-bottom:0.5px solid var(--pwa-border)}
.ios-info-row:last-child{border-bottom:none}
.ios-info-label{color:var(--pwa-muted)}
.ios-info-val{color:var(--pwa-text);font-weight:500;text-align:right;max-width:60%}
.ios-tab-bar{position:fixed;left:0;right:0;bottom:0;background:var(--pwa-bg);border-top:0.5px solid var(--pwa-border);display:flex;justify-content:space-around;padding:8px 0 20px;z-index:20}
.ios-tab-item{display:flex;flex-direction:column;align-items:center;gap:3px;font-size:10px;color:var(--pwa-muted);font-weight:500}
.ios-tab-item.active{color:var(--pwa-primary)}
.ios-tab-icon{font-size:18px}

/* Instruction Overlay */
.ios-overlay{position:fixed;inset:0;background:rgba(0,0,0,.55);display:flex;align-items:flex-end;justify-content:center;z-index:60}
.ios-card{background:var(--pwa-bg);color:var(--pwa-text);border-radius:18px 18px 0 0;padding:22px 20px;max-width:420px;width:100%}
.ios-card h3{font-size:17px;margin-bottom:12px}
.ios-card ol{padding-left:20px;font-size:14px;line-height:1.7}
.ios-card button{margin-top:14px;background:var(--pwa-surface);border:none;border-radius:20px;padding:10px 26px;font-size:14px;color:var(--pwa-text);width:100%;cursor:pointer}
.ios-push-text{font-size:14px;line-height:1.45;color:var(--pwa-muted);margin-bottom:4px}
.ios-push-allow{background:var(--pwa-primary)!important;color:#fff!important}
.ios-push-later{background:transparent!important;color:var(--pwa-muted)!important;margin-top:8px!important}
/* Native In-App Screen Styles (app_action=screen) */
#pwa-app-screen{position:fixed;inset:0;background:#070a10;z-index:40;overflow-y:auto;overflow-x:hidden;color:#fff;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;-webkit-font-smoothing:antialiased}
.appscr-bg-canvas{min-height:100%;position:relative;display:flex;flex-direction:column;background:radial-gradient(circle at 50% 20%, rgba(26,115,232,0.15), transparent 70%), #070a10}
.appscr-hero-wrap{position:absolute;top:0;left:0;right:0;height:48%;max-height:360px;overflow:hidden;pointer-events:none;z-index:0}
.appscr-hero-img{width:100%;height:100%;object-fit:cover;object-position:top center}
.appscr-hero-gradient{background:linear-gradient(180deg, var(--pwa-primary) 0%, rgba(7,10,16,0.9) 100%)}
.appscr-hero-vignette{position:absolute;inset:0;background:linear-gradient(to bottom, rgba(7,10,16,0.1) 0%, rgba(7,10,16,0.7) 65%, #070a10 100%)}
.appscr-shell{position:relative;z-index:1;flex:1;display:flex;flex-direction:column;padding:12px 16px 72px;max-width:440px;margin:0 auto;width:100%;box-sizing:border-box}
.appscr-header{display:flex;align-items:center;justify-content:space-between;padding:4px 0 10px;gap:8px}
.appscr-user-badge{display:flex;align-items:center;gap:8px;background:rgba(255,255,255,0.08);backdrop-filter:blur(14px);-webkit-backdrop-filter:blur(14px);padding:4px 10px 4px 4px;border-radius:24px;border:1px solid rgba(255,255,255,0.14)}
.appscr-avatar{width:32px;height:32px;border-radius:50%;overflow:hidden;background:var(--pwa-primary);display:flex;align-items:center;justify-content:center;font-weight:700;font-size:14px;color:#fff;border:1.5px solid rgba(255,255,255,0.3)}
.appscr-avatar img{width:100%;height:100%;object-fit:cover}
.appscr-avatar-txt{display:flex;align-items:center;justify-content:center;width:100%;height:100%;font-size:16px;font-weight:700}
.appscr-user-name{font-size:12px;font-weight:700;line-height:1.2;color:#fff;max-width:105px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.appscr-user-sub{font-size:9px;color:#00e676;font-weight:700;letter-spacing:0.4px}
.appscr-header-right{display:flex;align-items:center;gap:6px}
.appscr-balance-pill{display:flex;align-items:center;gap:4px;background:rgba(245,176,65,0.18);border:1px solid rgba(245,176,65,0.45);border-radius:18px;padding:5px 9px;font-size:10px;font-weight:800;color:#ffd700;backdrop-filter:blur(12px)}
.appscr-bell{width:30px;height:30px;border-radius:50%;background:rgba(255,255,255,0.08);border:1px solid rgba(255,255,255,0.12);display:flex;align-items:center;justify-content:center;font-size:13px}
.appscr-body{flex:1;display:flex;flex-direction:column;justify-content:flex-end;padding-top:70px}
.appscr-main-card{background:rgba(18,24,38,0.8);backdrop-filter:blur(22px);-webkit-backdrop-filter:blur(22px);border:1px solid rgba(255,255,255,0.14);border-radius:20px;padding:18px 16px 16px;box-shadow:0 16px 40px rgba(0,0,0,0.55);text-align:center}
.appscr-card-badges{display:flex;align-items:center;justify-content:center;gap:6px;margin-bottom:10px;flex-wrap:wrap}
.appscr-badge-live{background:#e74c3c;color:#fff;font-size:9px;font-weight:800;padding:2px 7px;border-radius:8px;letter-spacing:0.4px;animation:pwaPulse 1.8s infinite}
.appscr-badge-rtp{background:rgba(255,255,255,0.12);color:#ffd700;font-size:9px;font-weight:700;padding:2px 7px;border-radius:8px}
.appscr-headline{font-size:19px;font-weight:800;line-height:1.25;color:#ffffff;text-shadow:0 2px 12px rgba(0,0,0,0.7);margin-bottom:6px}
.appscr-subtext{font-size:12px;line-height:1.45;color:rgba(255,255,255,0.8);margin-bottom:14px}
.appscr-cta-wrap{margin-top:8px}
.appscr-cta-btn{display:flex;align-items:center;justify-content:center;gap:8px;width:100%;padding:14px 20px;font-size:15px;font-weight:800;text-transform:uppercase;letter-spacing:0.4px;color:#fff;background:linear-gradient(135deg, var(--pwa-primary) 0%, color-mix(in srgb, var(--pwa-primary) 70%, #fff) 100%);border:none;border-radius:26px;cursor:pointer;box-shadow:0 8px 24px rgba(0,0,0,0.45), 0 0 20px color-mix(in srgb, var(--pwa-primary) 40%, transparent);position:relative;overflow:hidden;transition:transform 0.15s ease}
.appscr-cta-btn:active{transform:scale(0.98)}
.appscr-cta-arrow{font-size:16px;transition:transform 0.2s}
.appscr-trust-row{display:flex;align-items:center;justify-content:center;gap:6px;font-size:9px;color:rgba(255,255,255,0.55);margin-top:8px;font-weight:500}
.appscr-lobby-section{margin-top:14px}
.appscr-section-head{display:flex;align-items:center;justify-content:space-between;font-size:10px;font-weight:700;color:rgba(255,255,255,0.5);letter-spacing:0.5px;margin-bottom:8px;padding:0 2px}
.appscr-see-all{color:var(--pwa-primary);cursor:pointer}
.appscr-tiles-row{display:grid;grid-template-columns:repeat(3, 1fr);gap:6px}
.appscr-tile{background:rgba(255,255,255,0.06);border:1px solid rgba(255,255,255,0.1);border-radius:12px;padding:10px 4px;display:flex;flex-direction:column;align-items:center;text-align:center;gap:3px;cursor:pointer;transition:all 0.15s}
.appscr-tile:active{transform:scale(0.95)}
.appscr-tile.active{background:rgba(255,255,255,0.12);border-color:var(--pwa-primary);box-shadow:0 4px 14px rgba(0,0,0,0.3)}
.appscr-tile-icon{font-size:20px;margin-bottom:1px}
.appscr-tile-name{font-size:10px;font-weight:700;color:#fff;line-height:1.2}
.appscr-tile-badge{font-size:7.5px;font-weight:800;padding:1px 4px;border-radius:5px;background:rgba(255,255,255,0.12);color:rgba(255,255,255,0.8)}
.appscr-tile-badge.gold{background:rgba(245,176,65,0.25);color:#ffd700}
.appscr-tabbar{position:fixed;left:0;right:0;bottom:0;background:rgba(8,12,18,0.92);backdrop-filter:blur(16px);-webkit-backdrop-filter:blur(16px);border-top:1px solid rgba(255,255,255,0.1);display:flex;justify-content:space-around;padding:6px 0 14px;z-index:50}
.appscr-tab{display:flex;flex-direction:column;align-items:center;gap:2px;font-size:9px;color:rgba(255,255,255,0.45);font-weight:600;cursor:pointer}
.appscr-tab.active{color:var(--pwa-primary)}
.appscr-tab-icon{font-size:16px}
@keyframes pwaPulse{0%,100%{opacity:1;transform:scale(1)}50%{opacity:0.8;transform:scale(1.05)}}

/* Custom App Screen Mode */
.appscr-custom-mode{min-height:100vh;background:#0d1117;color:#fff;overflow-y:auto}
.appscr-custom-container{width:100%;min-height:100vh}

/* Slot Machine Mode */
.appscr-slot-mode{background:radial-gradient(circle at 50% 30%, #1a103c 0%, #080612 100%)}
.slot-shell{display:flex;flex-direction:column;align-items:center;min-height:100vh;justify-content:space-between;padding-bottom:30px}
.pwa-slot-cabinet{width:100%;max-width:380px;background:linear-gradient(180deg, #241442 0%, #120924 100%);border:2px solid #ffd700;border-radius:24px;padding:16px;box-shadow:0 0 35px rgba(255,215,0,0.25), 0 20px 50px rgba(0,0,0,0.8);margin:auto 0}
.pwa-jackpot-ribbon{display:flex;flex-direction:column;align-items:center;gap:2px;background:linear-gradient(90deg, #d35400, #f39c12, #d35400);padding:6px 12px;border-radius:12px;margin-bottom:14px;box-shadow:0 4px 15px rgba(243,156,18,0.4)}
.jackpot-glow{font-size:10px;font-weight:900;letter-spacing:1px;color:#fff;text-shadow:0 1px 4px rgba(0,0,0,0.6)}
.jackpot-val{font-size:18px;font-weight:900;color:#fff;font-family:monospace;letter-spacing:0.5px}
.pwa-slot-window{background:#000;border:3px solid #3d2375;border-radius:16px;padding:8px;position:relative;overflow:hidden;box-shadow:inset 0 0 20px rgba(0,0,0,0.9)}
.pwa-slot-payline{position:absolute;left:0;right:0;top:50%;height:3px;background:linear-gradient(90deg, transparent, #ff007f, #ffd700, #ff007f, transparent);transform:translateY(-50%);z-index:10;pointer-events:none;box-shadow:0 0 10px #ff007f}
.pwa-slot-reels{display:grid;grid-template-columns:repeat(3, 1fr);gap:8px;height:120px;overflow:hidden}
.pwa-reel{background:#180d30;border-radius:10px;overflow:hidden;position:relative;display:flex;justify-content:center}
.pwa-reel-strip{display:flex;flex-direction:column;transition:transform 0.4s cubic-bezier(0.1, 0.9, 0.2, 1);will-change:transform}
.pwa-sym{height:80px;display:flex;align-items:center;justify-content:center;font-size:42px;user-select:none}
.pwa-reel.spinning .pwa-reel-strip{animation:reelRoll 0.18s linear infinite;filter:blur(2px)}
@keyframes reelRoll{0%{transform:translateY(0)}100%{transform:translateY(-240px)}}
.pwa-slot-controls{margin-top:16px;display:flex;flex-direction:column;align-items:center;gap:10px}
.pwa-slot-status{font-size:11px;font-weight:800;color:#ffd700;letter-spacing:0.5px;min-height:16px;text-align:center}
.pwa-slot-spin-btn{width:100%;padding:16px 24px;border:none;border-radius:30px;background:linear-gradient(135deg, #ff007f 0%, #ff7700 100%);color:#fff;font-size:18px;font-weight:900;letter-spacing:1px;cursor:pointer;box-shadow:0 8px 25px rgba(255,0,127,0.5), inset 0 2px 0 rgba(255,255,255,0.4);position:relative;overflow:hidden;transition:transform 0.1s}
.pwa-slot-spin-btn:active{transform:scale(0.97)}
.pwa-slot-spins-left{font-size:10px;color:rgba(255,255,255,0.6);font-weight:700}

/* Wheel Mode */
.appscr-wheel-mode{background:radial-gradient(circle at 50% 30%, #152238 0%, #070c14 100%)}
.wheel-shell{display:flex;flex-direction:column;align-items:center;min-height:100vh;justify-content:space-between;padding-bottom:30px}
.pwa-wheel-stage{display:flex;flex-direction:column;align-items:center;margin:auto 0;width:100%}
.pwa-wheel-headline{font-size:22px;font-weight:900;color:#ffd700;letter-spacing:0.5px;text-shadow:0 2px 10px rgba(255,215,0,0.4);text-align:center}
.pwa-wheel-subhead{font-size:12px;color:rgba(255,255,255,0.7);margin-top:4px;margin-bottom:20px;text-align:center;max-width:320px}
.pwa-wheel-container{position:relative;width:290px;height:290px;display:flex;align-items:center;justify-content:center}
.pwa-wheel-pointer{position:absolute;top:-10px;left:50%;transform:translateX(-50%);font-size:26px;color:#ffd700;z-index:20;filter:drop-shadow(0 4px 8px rgba(0,0,0,0.8))}
.pwa-wheel-disc{width:100%;height:100%;filter:drop-shadow(0 10px 30px rgba(0,0,0,0.7));will-change:transform}
.pwa-wheel-spin-btn{position:absolute;width:68px;height:68px;border-radius:50%;background:radial-gradient(circle, #ffd700 0%, #e67e22 100%);color:#1e272e;font-weight:900;font-size:14px;border:3px solid #fff;cursor:pointer;box-shadow:0 4px 15px rgba(0,0,0,0.5);z-index:15;display:flex;align-items:center;justify-content:center}
.pwa-wheel-spins-hint{font-size:11px;color:#ffd700;font-weight:800;margin-top:20px;letter-spacing:0.5px}

/* Win Modals */
.pwa-modal-overlay{position:fixed;inset:0;background:rgba(0,0,0,0.85);backdrop-filter:blur(10px);-webkit-backdrop-filter:blur(10px);display:flex;align-items:center;justify-content:center;z-index:100;padding:20px}
.pwa-modal-card{background:linear-gradient(180deg, #1f2a44 0%, #0d1424 100%);border:2px solid #ffd700;border-radius:24px;padding:28px 20px 22px;text-align:center;max-width:360px;width:100%;box-shadow:0 0 50px rgba(255,215,0,0.35);animation:pwaPop 0.3s cubic-bezier(0.175, 0.885, 0.32, 1.275)}
.pwa-modal-confetti{font-size:48px;margin-bottom:6px;animation:pwaPulse 1.2s infinite}
.pwa-modal-timer{display:inline-flex;align-items:center;gap:6px;background:rgba(231,76,60,0.18);border:1px solid rgba(231,76,60,0.45);color:#ff6b6b;font-size:11px;font-weight:800;padding:5px 12px;border-radius:14px;margin-bottom:16px;letter-spacing:0.5px}
.pwa-countdown{font-family:monospace;font-size:12px;color:#fff}
.appscr-ticker-wrap{background:rgba(0,0,0,0.45);border-bottom:1px solid rgba(255,255,255,0.08);padding:6px 0;overflow:hidden;white-space:nowrap;font-size:10.5px;color:#ffd700;font-weight:600}
.appscr-ticker-content{display:inline-block;padding-left:100%;animation:tickerScroll 24s linear infinite}
.appscr-ticker-content span{color:rgba(255,255,255,0.85);margin:0 8px}
.gp-live-counter, .ios-live-counter{display:inline-flex;align-items:center;gap:4px;font-size:11px;color:#00e676;font-weight:700;margin-left:6px;animation:pwaPulse 2s infinite}
.btn-glow-active{position:relative;overflow:hidden;box-shadow:0 0 22px color-mix(in srgb, var(--pwa-primary) 50%, transparent)!important}
.btn-glow-active::after{content:'';position:absolute;top:-50%;left:-50%;width:200%;height:200%;background:linear-gradient(60deg, transparent, rgba(255,255,255,0.3), transparent);transform:rotate(25deg);animation:shimmerGlow 3s infinite}
@keyframes shimmerGlow{0%{transform:translateX(-100%) rotate(25deg)}100%{transform:translateX(100%) rotate(25deg)}}
@keyframes tickerScroll{0%{transform:translateX(0)}100%{transform:translateX(-100%)}}
@keyframes pwaPop{0%{transform:scale(0.8);opacity:0}100%{transform:scale(1);opacity:1}}
CSS;

        $customCssBlock = $c['custom_css'] !== '' ? "\n/* Custom Styles */\n" . $c['custom_css'] . "\n" : '';
        $customHead = $c['custom_head_code'] !== '' ? "\n" . $c['custom_head_code'] . "\n" : '';
        $customBody = $c['custom_body_code'] !== '' ? "\n" . $c['custom_body_code'] . "\n" : '';
        $customJsBlock = $c['custom_js'] !== '' ? "\n<script>\n" . $c['custom_js'] . "\n</script>\n" : '';

        return '<!DOCTYPE html>
<html lang="' . self::esc($lang) . '"' . (!empty($c['rtl']) ? ' dir="rtl"' : '') . '>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="orbitra-renderer" content="' . self::RENDERER_VERSION . '">
<title>' . self::esc($appName) . '</title>
<meta name="theme-color" content="' . self::esc($scheme) . '">
<link rel="manifest" href="manifest.webmanifest">
' . ($iconSrc !== '' ? '<link rel="icon" type="' . self::iconMime($iconSrc) . '" href="' . self::esc($iconSrc) . '">' . "\n" . '<link rel="apple-touch-icon" href="' . self::esc($iconSrc) . '">' : '') . '
<script>
(function(){
  var isIOS = window.__PWA_FORCE_IOS === true
    || /iPad|iPhone|iPod/.test(navigator.userAgent)
    || (navigator.platform === "MacIntel" && navigator.maxTouchPoints > 1);
  var storeStyle = ' . json_encode($storeStyle) . ';
  var effective = (storeStyle === "app_store" || (storeStyle === "auto" && isIOS)) ? "app_store" : "google_play";
  document.documentElement.setAttribute("data-store", effective);
  // First funnel step != store: hide both store layouts from the very first
  // paint (this script runs before the body exists), so a custom first screen
  // never flashes the listing underneath.
  var flowFirst = ' . json_encode($flowIds[0] ?? null) . ';
  if (flowFirst && flowFirst !== "store") document.documentElement.setAttribute("data-flow-first", flowFirst);
})();
</script>
<style>' . $css . $customCssBlock . '</style>
' . $customHead . '
</head>
<body>
' . $customBody . '
' . $preloader . '
<div class="store-layout store-gp">' . $gpPage . '</div>
<div class="store-layout store-ios">' . $iosPage . '</div>
' . $share . '
        ' . $instrOverlay . '
        ' . $inappOverlay . '
' . $pushScreen . '
' . $appScreen . '
' . $flowScreensHtml . '
<script>
' . $js . '
</script>
' . $customJsBlock . '
</body>
</html>
';
    }
}
