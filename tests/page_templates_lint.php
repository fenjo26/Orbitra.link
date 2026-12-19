<?php
// tests/page_templates_lint.php — automatic check of the built-in page templates
// (assets/page-templates/{landings,offers}/<id>/) against the requirements of
// TZ-page-templates-v2.md, sections 5, 6 and 10.
//
// Run:      php tests/page_templates_lint.php [--partial] [--only=<id>[,<id>...]]
// Exit code: 0 when every check passes, 1 when any check fails, 2 on usage errors.
//
//   --partial   Skip the checks that only make sense for the finished set:
//               4 landings + 4 offers and a preview screenshot for every page.
//   --only=...  Check only the listed template ids.
//
// The linter only reads files. ORBITRA_LINT_ROOT overrides the project root
// (used by the linter's own smoke test on a copy).

$root = rtrim((string) (getenv('ORBITRA_LINT_ROOT') ?: dirname(__DIR__)), '/\\');
$ptRoot = $root . '/assets/page-templates';
$partial = in_array('--partial', $argv, true);
$only = [];
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--only=')) {
        $only = array_values(array_filter(array_map('trim', explode(',', substr($arg, 7)))));
    }
}

const LINT_WHITELIST = ['html', 'htm', 'css', 'js', 'mjs', 'json', 'txt', 'md', 'xml', 'svg', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'ico', 'bmp', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'mp4', 'webm', 'mp3', 'ogg', 'wav'];
const LINT_RASTER = ['webp', 'jpg', 'jpeg', 'png', 'gif', 'avif'];
const LINT_SAMPLE_COMMENT = '<!-- Sample content: brands, people, reviews, prices and statistics are fictional. Replace them with real, verifiable data before running traffic. -->';
const LINT_TYPE_BY_KIND = [
    'landing' => ['listicle', 'quiz', 'interactive', 'calculator'],
    'offer' => ['storefront', 'signup', 'prize-claim', 'lead-form'],
];
// Macros the tracker does not substitute (TZ 5.2): they would stay as literal text.
const LINT_FORBIDDEN_MACROS = ['country', 'city', 'device', 'os', 'browser', 'price', 'currency', 'postback'];
const LINT_REQUIRED_HEAD = ['og:title', 'og:description', 'og:image'];

$errors = [];
$stats = [];
function lintFail(array &$bag, string $tpl, string $where, string $rule, string $problem): void
{
    $bag[] = [$tpl, $where, $rule, $problem];
}

/** All regular files of a directory, as [relativePath => absolutePath]. */
function lintFiles(string $dir): array
{
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $out[str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1))] = $f->getPathname();
    }
    ksort($out);
    return $out;
}

/** Split a tag attribute string into [lowerName => decodedValue] ('' for valueless attributes). */
function lintAttrs(string $s): array
{
    $attrs = [];
    if (preg_match_all('/([a-zA-Z_:][a-zA-Z0-9_:.-]*)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/s', $s, $m, PREG_SET_ORDER)) {
        foreach ($m as $a) {
            $v = $a[2] ?? '';
            if (isset($a[3]) && $a[3] !== '') { $v = $a[3]; }
            if (isset($a[4]) && $a[4] !== '') { $v = $a[4]; }
            $attrs[strtolower($a[1])] = html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
    }
    return $attrs;
}

/** All tags of an HTML fragment: [[name, attrs, offset], ...]. */
function lintTags(string $html): array
{
    $tags = [];
    if (preg_match_all('/<([a-zA-Z][a-zA-Z0-9]*)((?:"[^"]*"|\'[^\']*\'|[^>"\'])*)>/s', $html, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
        foreach ($m as $t) {
            $tags[] = [strtolower($t[1][0]), lintAttrs($t[2][0]), $t[0][1]];
        }
    }
    return $tags;
}

function lintExt(string $path): string
{
    return strtolower(pathinfo($path, PATHINFO_EXTENSION));
}

/** Path of a relative URL inside the template folder, or null when it points outside it. */
function lintResolve(string $ref): ?string
{
    $ref = trim(html_entity_decode($ref, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $ref = preg_replace('/[?#].*$/', '', $ref);
    if ($ref === '' || $ref === null) { return null; }
    if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $ref) || str_starts_with($ref, '//') || str_starts_with($ref, '/')) { return null; }
    $parts = [];
    foreach (explode('/', $ref) as $seg) {
        if ($seg === '' || $seg === '.') { continue; }
        if ($seg === '..') { return null; }
        $parts[] = rawurldecode($seg);
    }
    return $parts ? implode('/', $parts) : null;
}

function lintWordCount(string $text): int
{
    preg_match_all('/\p{L}[\p{L}\p{N}\'’-]*/u', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $w);
    return count($w[0]);
}

// mbstring is not assumed: character length and prefix without it.
function lintLen(string $s): int
{
    return preg_match_all('/./us', $s);
}

function lintCut(string $s, int $n): string
{
    preg_match('/^.{0,' . $n . '}/us', $s, $m);
    return $m[0] ?? '';
}

function lintHasEmoji(string $s): bool
{
    return preg_match('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{2190}-\x{21FF}\x{FE0F}\x{200D}\x{2460}-\x{24FF}]/u', $s) === 1;
}

/** Count English words of a page: everything except header, footer, nav, forms' machinery and non-text blocks. */
function lintBodyText(string $html): string
{
    $s = preg_replace('/<!--.*?-->/s', '', $html);
    $s = preg_replace('/<(script|style|noscript|svg|template)\b[^>]*>.*?<\/\1\s*>/is', '', $s);
    $s = preg_replace('/<(script|style|noscript|svg|template)\b[^>]*\/>/is', '', $s);
    $s = preg_replace('/<header\b[^>]*>.*?<\/header\s*>/is', '', $s);
    $s = preg_replace('/<footer\b[^>]*>.*?<\/footer\s*>/is', '', $s);
    $s = preg_replace('/<nav\b[^>]*>.*?<\/nav\s*>/is', '', $s);
    return $s;
}

/**
 * Lint one HTML page. Returns [errors added to $errors, info used for statistics].
 */
function lintPage(string $html, string $file, string $tplId, string $kind, string $dir, array $files, array &$errors): array
{
    $short = $tplId . '/' . $file;
    $fail = static function (string $rule, string $problem) use (&$errors, $tplId, $short): void {
        lintFail($errors, $tplId, $short, $rule, $problem);
    };
    $info = ['words' => 0, 'sections' => 0, 'images' => 0, 'style_attrs' => 0, 'lines' => substr_count($html, "\n") + 1];

    // ---- 3. HTML basics ---------------------------------------------------
    if (preg_match('/^\s*<!DOCTYPE html>/i', $html) !== 1) { $fail('3 HTML', 'must start with <!DOCTYPE html>'); }
    if (strpos($html, LINT_SAMPLE_COMMENT) === false || strpos($html, LINT_SAMPLE_COMMENT) > 400) {
        $fail('6.3 Content', 'the "Sample content" comment is missing from the top of the page');
    }
    if (preg_match('/<html\b[^>]*\blang="en"[^>]*>/i', $html) !== 1) { $fail('3 HTML', '<html lang="en"> is missing'); }
    if (preg_match('/<head\b[^>]*>(.*?)<\/head\s*>/is', $html, $hm) !== 1) {
        $fail('3 HTML', '<head> is missing');
        $head = '';
    } else {
        $head = $hm[1];
    }
    $headTags = lintTags($head);
    $title = '';
    $metas = [];
    foreach ($headTags as [$name, $attrs]) {
        if ($name === 'title') { $title = 'tag'; }
        if ($name === 'meta' && isset($attrs['name'])) { $metas[$attrs['name']] = $attrs['content'] ?? ''; }
        if ($name === 'meta' && isset($attrs['property'])) { $metas[$attrs['property']] = $attrs['content'] ?? ''; }
    }
    if (preg_match('/<title\b[^>]*>(.*?)<\/title\s*>/is', $head, $tm) !== 1 || trim(strip_tags($tm[1])) === '') { $fail('3 HTML', '<title> is missing or empty'); }
    if (!isset($metas['viewport']) || stripos($metas['viewport'], 'width=device-width') === false) { $fail('3 HTML', 'meta viewport is missing'); }
    if (trim($metas['description'] ?? '') === '') { $fail('3 HTML', 'meta description is missing or empty'); }
    foreach (LINT_REQUIRED_HEAD as $og) {
        if (trim($metas[$og] ?? '') === '') { $fail('6.8 Head', 'meta property="' . $og . '" is missing or empty'); }
    }
    $iconOk = false;
    $themeOk = isset($metas['theme-color']) && preg_match('/^#[0-9a-f]{3,8}$/i', $metas['theme-color']) === 1;
    if (!$themeOk) { $fail('6.8 Head', 'meta name="theme-color" with a hex colour is missing'); }
    $headNoTitle = preg_replace('/<title\b[^>]*>.*?<\/title\s*>/is', '', $head);
    if (lintHasEmoji(strip_tags($headNoTitle))) { $fail('5 Emoji', 'emoji in <head>'); }

    // ---- 8. Scripts: external only, JSON-LD is the one inline exception ----
    $scripts = [];
    if (preg_match_all('/<script\b([^>]*)>(.*?)<\/script\s*>/is', $html, $sm, PREG_SET_ORDER)) {
        foreach ($sm as $s) {
            $attrs = lintAttrs($s[1]);
            $type = strtolower($attrs['type'] ?? '');
            if ($type === 'application/ld+json') {
                $decoded = json_decode(trim($s[2]), true);
                if (!is_array($decoded)) { $fail('3 HTML', 'JSON-LD does not parse: ' . json_last_error_msg()); }
                continue;
            }
            if (trim($s[2]) !== '') { $fail('8 Scripts', 'inline <script> is not allowed (only application/ld+json)'); }
            if (!isset($attrs['src'])) { $fail('8 Scripts', '<script> without src and without content'); continue; }
            $scripts[] = $attrs['src'];
        }
    }
    if (preg_match_all('/<script\b[^>]*\/>/i', $html)) { $fail('8 Scripts', 'self-closing <script/> is not valid HTML'); }
    if (!$scripts) { $fail('6.5 Interactive', 'the page does not load assets/js/main.js'); }

    // Everything below works on the markup only: no comments, scripts or styles.
    $markup = preg_replace('/<!--.*?-->/s', '', $html);
    $markup = preg_replace('/<script\b[^>]*>.*?<\/script\s*>/is', '', $markup);
    $markup = preg_replace('/<style\b[^>]*>.*?<\/style\s*>/is', '', $markup);
    $tags = lintTags($markup);

    // ids first: a link may point at a section further down the page.
    $ids = [];
    foreach ($tags as [, $a]) {
        if (isset($a['id']) && $a['id'] !== '') {
            if (isset($ids[$a['id']])) { $fail('3 HTML', 'duplicate id "' . $a['id'] . '"'); }
            $ids[$a['id']] = true;
        }
    }
    $h1 = 0;
    $rasters = [];
    $offerLinks = 0;
    $sectionCount = preg_match_all('/<section\b/i', $markup);
    $sectionCount += preg_match('/<header\b/i', $markup) ? 1 : 0;
    $sectionCount += preg_match('/<footer\b/i', $markup) ? 1 : 0;
    $info['sections'] = $sectionCount;
    $bodyAttrs = null;

    foreach ($tags as [$name, $attrs, $offset]) {
        if (isset($attrs['style'])) { $info['style_attrs']++; }
        foreach ($attrs as $an => $av) {
            if (str_starts_with($an, 'on') && strlen($an) > 2 && preg_match('/^on[a-z]+$/', $an)) {
                $fail('6.8 Code', 'inline event handler ' . $an . '= is not allowed');
            }
        }
        if ($name === 'body') { $bodyAttrs = $attrs; }
        if ($name === 'h1') { $h1++; }
        if (isset($attrs['id'])) {
            if (trim($attrs['id']) === '' || preg_match('/^\d/', $attrs['id'])) { $fail('6.7 A11y', 'empty or invalid id'); }
        }

        // ---- 4. Foreign hosts in every URL-bearing attribute ---------------
        foreach (['src', 'href', 'srcset', 'poster', 'action', 'data'] as $a) {
            if (isset($attrs[$a]) && preg_match('#(https?:)?//#i', preg_replace('/^\/\//', '//', $attrs[$a])) && !($name === 'svg' && $a === 'xmlns')) {
                $fail('4 Foreign hosts', '<' . $name . ' ' . $a . '> points to another host: ' . substr($attrs[$a], 0, 60));
            }
        }
        if (isset($attrs['srcset'])) {
            foreach (explode(',', $attrs['srcset']) as $cand) {
                $u = trim(explode(' ', trim($cand))[0]);
                $p = lintResolve($u);
                if ($p !== null && !isset($files[$p])) { $fail('9 Links', 'srcset file does not exist: ' . $u); }
            }
        }
        if (isset($attrs['style']) && preg_match('/url\(\s*["\']?(https?:)?\/\//i', $attrs['style'])) { $fail('4 Foreign hosts', 'style attribute loads a remote URL'); }
        if (lintHasEmoji((string) ($attrs['alt'] ?? '')) || lintHasEmoji((string) ($attrs['aria-label'] ?? '')) || lintHasEmoji((string) ($attrs['title'] ?? ''))) {
            $fail('5 Emoji', 'emoji in alt/aria-label/title');
        }

        // ---- 3. Images -------------------------------------------------------
        if ($name === 'img') {
            foreach (['alt', 'width', 'height'] as $a) {
                if (!array_key_exists($a, $attrs)) { $fail('3 HTML', '<img> without ' . $a . ' (' . substr($attrs['src'] ?? '', 0, 40) . ')'); }
            }
            if (!isset($attrs['loading'])) { $fail('6.4 Images', '<img> without loading="lazy|eager" (' . substr($attrs['src'] ?? '', 0, 40) . ')'); }
            $src = $attrs['src'] ?? '';
            $p = lintResolve($src);
            if ($src !== '' && $p === null) { $fail('9 Links', 'img src is not a template file: ' . $src); }
            if ($p !== null && !isset($files[$p])) { $fail('9 Links', 'img file does not exist: ' . $src); }
            if ($p !== null && in_array(lintExt($p), LINT_RASTER, true)) { $rasters[$p] = true; }
        }

        // ---- 10. Links -------------------------------------------------------
        if ($name === 'link' && isset($attrs['href'])) {
            $p = lintResolve($attrs['href']);
            if ($p !== null && !isset($files[$p])) { $fail('9 Links', '<link> file does not exist: ' . $attrs['href']); }
            if (in_array($attrs['rel'] ?? '', ['icon', 'shortcut icon', 'apple-touch-icon'], true) && $p !== null && str_starts_with($p, 'assets/img/')) { $iconOk = true; }
        }
        if (in_array($name, ['script', 'source', 'video', 'audio', 'iframe', 'embed'], true) && isset($attrs['src'])) {
            $p = lintResolve($attrs['src']);
            if ($p === null || !isset($files[$p])) { $fail('9 Links', '<' . $name . ' src> does not resolve to a template file: ' . $attrs['src']); }
        }
        if ($name === 'form' && isset($attrs['action'])) {
            $p = lintResolve($attrs['action']);
            if ($p === null || !isset($files[$p])) { $fail('9 Links', 'form action does not resolve to a template file: ' . $attrs['action']); }
        }
        if ($name === 'a' && !isset($attrs['href'])) { $fail('9 Links', '<a> without href'); }
        if ($name === 'a' && isset($attrs['href'])) {
            $href = $attrs['href'];
            if (str_starts_with($href, '{offer}')) {
                $offerLinks++;
                if ($kind === 'offer') { $fail('7 Macros', '{offer} must not be used in an offer'); }
                if (preg_match('#\{offer\}&?[a-z0-9_]+=#i', $href) === 0 && $href !== '{offer}') {
                    $fail('7 Macros', 'unexpected text after {offer}: ' . $href);
                }
            } elseif ($href !== '' && $href[0] === '#') {
                $id = substr($href, 1);
                if ($id === '') { $fail('9 Links', 'empty href="#" is forbidden'); }
                elseif (!isset($ids[$id])) { $fail('9 Links', 'href="#' . $id . '" — no element with that id on the page'); }
            } elseif (preg_match('/^(mailto|tel):/i', $href)) {
                // allowed
            } elseif (preg_match('/^[a-z][a-z0-9+.-]*:/i', $href) || str_starts_with($href, '//')) {
                $fail('9 Links', 'unsupported link scheme: ' . substr($href, 0, 50));
            } else {
                $p = lintResolve($href);
                if ($p === null || !isset($files[$p])) { $fail('9 Links', 'href does not resolve to a template file: ' . $href); }
                elseif (lintExt($p) === 'php') { $fail('9 Links', 'link to a PHP file: ' . $href); }
            }
        }
        if ($name === 'use' && isset($attrs['href']) && $attrs['href'][0] === '#' && !isset($ids[substr($attrs['href'], 1)])) {
            // Symbols live at the top of the page, so they are already collected.
            $fail('6.2 Icons', '<use href="' . $attrs['href'] . '"> — no such <symbol>');
        }

        // ---- 10. Forms: labels ------------------------------------------------
        if (in_array($name, ['input', 'select', 'textarea'], true) && !in_array(strtolower($attrs['type'] ?? ''), ['hidden', 'submit', 'button', 'reset'], true)) {
            $hasLabel = isset($attrs['aria-label']) || isset($attrs['aria-labelledby'])
                || (isset($attrs['id']) && preg_match('/<label\b[^>]*\bfor\s*=\s*["\']' . preg_quote($attrs['id'], '/') . '["\']/i', $markup) === 1);
            if (!$hasLabel) { $fail('10 Forms', 'field without <label for> or aria-label: name="' . ($attrs['name'] ?? '?') . '"'); }
        }
    }
    if (!$iconOk) { $fail('6.8 Head', 'favicon from assets/img/ is missing'); }

    // ---- 3. Headings ------------------------------------------------------
    if ($h1 !== 1) { $fail('3 HTML', 'exactly one <h1> expected, found ' . $h1); }

    // ---- 10. Body macros --------------------------------------------------
    if ($bodyAttrs === null) { $fail('6.9 Tracker', '<body> tag is missing'); }
    else {
        if (($bodyAttrs['data-subid'] ?? null) !== '{subid}') { $fail('6.9 Tracker', '<body> needs data-subid="{subid}"'); }
        if (($bodyAttrs['data-token'] ?? null) !== '{token}') { $fail('6.9 Tracker', '<body> needs data-token="{token}"'); }
    }

    // ---- 7. Macros --------------------------------------------------------
    $outside = preg_replace('/\s+/', ' ', $markup);
    if (preg_match_all('/\{([^{}]*)\}/', $outside, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $m) {
            $inner = $m[1];
            if (!preg_match('/^[a-z0-9_]{1,40}$/', $inner)) { $fail('7 Macros', 'unknown macro {' . substr($inner, 0, 30) . '}'); }
            elseif (in_array($inner, LINT_FORBIDDEN_MACROS, true)) { $fail('7 Macros', 'the tracker does not substitute {' . $inner . '}'); }
            if (str_contains($inner, ' ')) { $fail('7 Macros', 'macro written with spaces: {' . $inner . '}'); }
        }
    }
    if (preg_match('/\{\{/', $outside)) { $fail('7 Macros', 'double braces {{...}} outside <script>'); }
    if ($kind === 'landing' && $offerLinks < 3) { $fail('6.9 Tracker', 'a landing needs at least 3 href="{offer}" links, found ' . $offerLinks); }
    $info['offer_links'] = $offerLinks;

    // ---- 6.3 Banned placeholders in visible text --------------------------
    $text = preg_replace('/<(script|style|noscript|svg|template)\b[^>]*>.*?<\/\1\s*>/is', '', $markup);
    $visible = $text;
    foreach ($tags as [$name, $attrs]) {
        foreach (['alt', 'aria-label', 'title', 'placeholder'] as $a) { if (isset($attrs[$a])) { $visible .= ' ' . $attrs[$a]; } }
    }
    $visible = html_entity_decode(strip_tags($visible), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if (lintHasEmoji($visible)) { $fail('5 Emoji', 'emoji in visible text'); }
    $banned = [
        'lorem ipsum' => '/lorem\s+ipsum/iu',
        'Demo' => '/\bdemo\b/iu',
        'Example' => '/\bexamples?\b/iu',
        'Template' => '/\btemplates?\b/iu',
        'Sample' => '/\bsamples?\b/iu',
        'Replace…' => '/\breplace\s+(this|these|them|it|the|all|prices?|text|with)\b/iu',
        'Your text here' => '/your\s+text\s+here/iu',
        'TODO' => '/\bTODO\b/iu',
    ];
    foreach ($banned as $label => $re) {
        if (preg_match($re, $visible, $bm)) { $fail('6.3 Content', 'forbidden wording "' . $label . '" ("' . $bm[0] . '")'); }
    }
    if (preg_match('/\b(watch(?:ing|ed)\s+now|only\s+\d+\s+(?:left|remaining|tickets?|spots?)|hurry\s+up|hurry[,!]|\d[\d,.]*\s+(?:members|users|viewers|shoppers)\s+(?:online|watching|viewing)|viewing\s+(?:this|the\s+page)\s+right\s+now)\b/i', $visible, $sm)) {
        $fail('6.3 Content', 'made-up scarcity wording ("' . $sm[0] . '")');
    }

    // ---- 10. Forms --------------------------------------------------------
    // Offers: every form is a real <form> that ends on thanks.html. A landing
    // has no thank-you page and must not ship a <form> at all — the tracker's
    // browser pixel sends a Lead on every submit event (core/BrowserPixels.php).
    $formCount = preg_match_all('/<form\b[^>]*>(.*?)<\/form\s*>/is', $markup, $forms, PREG_SET_ORDER);
    if ($kind === 'landing' && $formCount > 0) {
        $fail('5.3 Forms', 'a landing must not contain a <form> (a submit event fires a Lead); validate newsletter input with a type="button" control instead');
    }
    foreach ($forms as $f) {
        if ($kind === 'landing') { break; }
        $inner = $f[1];
        preg_match_all('/<input\b([^>]*)>/is', $inner, $ins, PREG_SET_ORDER);
        $names = [];
        foreach ($ins as $in) { $a = lintAttrs($in[1]); $names[strtolower($a['name'] ?? '')] = true; }
        if (!isset($names['subid'])) { $fail('6.9 Tracker', 'a <form> is missing <input type="hidden" name="subid">'); }
        if (!isset($names['token'])) { $fail('6.9 Tracker', 'a <form> is missing <input type="hidden" name="token">'); }
        if (!str_contains($html, 'thanks.html')) { $fail('10 Forms', 'a page with a <form> must lead to thanks.html'); }
        if (stripos($html, '<noscript') === false) { $fail('6.5 Forms', 'a page with a <form> needs <noscript>'); }
        // Input modes: no card fields.
        // Card fields are recognised by their machine names, not by visible text
        // ("gift card" is a legitimate thing to write on a giveaway page).
        if (preg_match('/\b(?:name|id|autocomplete|placeholder)\s*=\s*["\'][^"\']*\b(cvv|cvc|cvc2|card_?number|card_?expiry|exp_?date|cc_?num)\b/i', $inner, $cm)) {
            $fail('5.3 Forms', 'card-related field found ("' . $cm[1] . '") — bank card input is not allowed');
        }
    }

    // ---- 12. Budgets ------------------------------------------------------
    if ($info['style_attrs'] > 3) { $fail('12 Budget', $info['style_attrs'] . ' style="..." attributes (max 3)'); }

    // ---- 11. Volume -------------------------------------------------------
    $info['words'] = lintWordCount(strip_tags(lintBodyText($markup)));
    $min = 500;
    if ($kind === 'offer' && !in_array($file, ['index.html', 'product.html', 'signup.html'], true)) { $min = 120; }
    if ($info['words'] < $min) { $fail('11 Volume', $info['words'] . ' words in the body, ' . $min . ' expected'); }
    $minSections = $kind === 'landing' ? 8 : ($file === 'index.html' ? 6 : 1);
    if ($sectionCount < $minSections) { $fail('11 Volume', $sectionCount . ' sections, ' . $minSections . ' expected'); }
    $info['images'] = count($rasters);
    return $info;
}

/** Lint one template folder. Returns its statistics row. */
function lintTemplate(string $kind, string $id, string $dir, string $ptRoot, bool $partial, array &$errors): array
{
    $fail = static function (string $where, string $rule, string $problem) use (&$errors, $id): void {
        lintFail($errors, $id, $where, $rule, $problem);
    };
    $files = lintFiles($dir);
    $total = 0;
    foreach ($files as $p) { $total += filesize($p); }

    // ---- 1. Manifest ------------------------------------------------------
    $metaRaw = $files['meta.json'] ?? null;
    if ($metaRaw === null) { $fail('meta.json', '1 Structure', 'meta.json is missing'); return []; }
    $meta = json_decode((string) file_get_contents($metaRaw), true);
    if (!is_array($meta)) { $fail('meta.json', '1 Structure', 'meta.json is not valid JSON'); return []; }
    if (($meta['id'] ?? '') !== $id) { $fail('meta.json', '1 Structure', 'id "' . ($meta['id'] ?? '') . '" does not match the folder name "' . $id . '"'); }
    if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', (string) ($meta['id'] ?? ''))) { $fail('meta.json', '1 Structure', 'id uses characters outside [a-z0-9_-]'); }
    if (($meta['kind'] ?? '') !== $kind) { $fail('meta.json', '1 Structure', 'kind must be "' . $kind . '"'); }
    foreach (['name', 'vertical', 'type', 'tagline', 'description', 'accent'] as $f) {
        if (trim((string) ($meta[$f] ?? '')) === '') { $fail('meta.json', '1 Structure', 'field "' . $f . '" is missing or empty'); }
    }
    if (!in_array($meta['type'] ?? '', LINT_TYPE_BY_KIND[$kind], true)) { $fail('meta.json', '1 Structure', 'type must be one of: ' . implode(', ', LINT_TYPE_BY_KIND[$kind])); }
    if (isset($meta['tagline']) && lintLen((string) $meta['tagline']) > 90) { $fail('meta.json', '1 Structure', 'tagline is longer than 90 characters'); }
    if (isset($meta['description']) && lintLen((string) $meta['description']) > 220) { $fail('meta.json', '1 Structure', 'description is longer than 220 characters'); }
    if (isset($meta['accent']) && preg_match('/^#[0-9a-f]{6}$/i', (string) $meta['accent']) !== 1) { $fail('meta.json', '1 Structure', 'accent must be a hex colour like #2563eb'); }
    $pages = $meta['pages'] ?? [];
    if (!is_array($pages) || !$pages || $pages[0] !== 'index.html') { $fail('meta.json', '1 Structure', 'pages must be a list starting with index.html'); $pages = is_array($pages) ? $pages : []; }
    if ($kind === 'offer') {
        foreach (['payout_type', 'payout_value'] as $f) { if (!array_key_exists($f, $meta)) { $fail('meta.json', '1 Structure', 'offer manifest is missing "' . $f . '"'); } }
        if (!in_array('thanks.html', $pages, true)) { $fail('meta.json', '1 Structure', 'an offer must have thanks.html'); }
    }
    $htmlFiles = array_values(array_filter(array_keys($files), static fn($p) => str_ends_with($p, '.html') && !str_contains($p, '/')));
    foreach ($pages as $p) {
        if (!isset($files[$p])) { $fail('meta.json', '1 Structure', 'page listed in manifest does not exist: ' . $p); }
        if (!in_array($p, $htmlFiles, true)) { $fail('meta.json', '1 Structure', 'page must sit in the template root: ' . $p); }
    }
    foreach ($htmlFiles as $p) { if (!in_array($p, $pages, true)) { $fail($p, '1 Structure', 'HTML page is not listed in meta.json pages'); } }
    if (!$pages) { $pages = $htmlFiles; }
    $credits = $meta['credits'] ?? [];
    if (!is_array($credits)) { $fail('meta.json', '1 Structure', 'credits must be a list'); $credits = []; }
    $credited = [];
    foreach ($credits as $c) {
        if (!is_array($c) || empty($c['file']) || empty($c['source']) || empty($c['license'])) { $fail('meta.json', '1 Structure', 'each credit needs file, source and license'); continue; }
        $credited[$c['file']] = true;
        if (!isset($files[$c['file']])) { $fail('meta.json', '1 Structure', 'credit points to a missing file: ' . $c['file']); }
        if (preg_match('#^https://(images\.unsplash\.com|www\.pexels\.com|pixabay\.com|cdn\.pixabay\.com)/#', (string) $c['source']) !== 1) { $fail('meta.json', '6.4 Images', 'credit source must be an Unsplash/Pexels/Pixabay URL: ' . substr((string) $c['source'], 0, 50)); }
    }

    // ---- 2. Files ---------------------------------------------------------
    $jsBytes = 0; $cssBytes = 0;
    foreach ($files as $rel => $path) {
        $ext = lintExt($rel);
        if ($rel === 'meta.json') { continue; }
        if (!in_array($ext, LINT_WHITELIST, true)) { $fail($rel, '2 Files', 'extension .' . $ext . ' is not in the copy whitelist'); }
        $size = filesize($path);
        if ($size > 512 * 1024) { $fail($rel, '2 Files', 'file is larger than 512 KB (' . ceil($size / 1024) . ' KB)'); }
        if (str_ends_with($rel, '.js')) { $jsBytes += $size; }
        if (str_ends_with($rel, '.css')) { $cssBytes += $size; }
        if (in_array($ext, LINT_RASTER, true)) {
            $dim = @getimagesize($path);
            if ($dim === false) { $fail($rel, '2 Files', 'not a readable image'); continue; }
            $long = max($dim[0], $dim[1]);
            $limit = $long > 700 ? 120 : 60;
            if ($size > $limit * 1024) { $fail($rel, '6.4 Images', $size . ' bytes for a ' . $dim[0] . 'x' . $dim[1] . ' image (max ' . $limit . ' KB)'); }
            if ($long > 1200) { $fail($rel, '6.4 Images', 'long side ' . $long . ' px, 1200 px is the maximum'); }
            if (str_starts_with($rel, 'assets/img/') && !isset($credited[$rel])) { $fail($rel, '6.4 Images', 'downloaded photo is not listed in meta.json credits'); }
        }
        if (in_array($ext, ['html', 'css', 'js'], true)) {
            $raw = (string) file_get_contents($path);
            if (lintHasEmoji($raw)) { $fail($rel, '5 Emoji', 'emoji found'); }
            if ($ext === 'html') { continue; }
            // 4. Foreign hosts inside CSS and JS string literals
            if ($ext === 'css') {
                if (preg_match('/(https?:)?\/\//i', preg_replace('/\/\*.*?\*\//s', '', $raw)) && preg_match('/url\(\s*["\']?(?:https?:)?\/\//i', preg_replace('/\/\*.*?\*\//s', '', $raw))) { $fail($rel, '4 Foreign hosts', 'url() loads a remote URL'); }
                if (preg_match('/@import\s+["\']?(?:https?:)?\/\//i', $raw)) { $fail($rel, '4 Foreign hosts', '@import loads a remote stylesheet'); }
                if (preg_match_all('/url\(\s*["\']?([^"\')\s]+)["\']?\s*\)/i', preg_replace('/\/\*.*?\*\//s', '', $raw), $um, PREG_SET_ORDER)) {
                    foreach ($um as $u) {
                        if (str_starts_with($u[1], 'data:')) { $fail($rel, '2 Files', 'base64 data: URL — keep assets as files'); continue; }
                        if (str_starts_with($u[1], '#')) { continue; }
                        $p = lintResolve(lintExt($u[1]) ? $u[1] : dirname($rel) . '/' . $u[1]);
                        if ($p === null) { $fail($rel, '4 Foreign hosts', 'url() is not a template-relative path: ' . $u[1]); }
                        elseif (!isset($files[$p])) { $fail($rel, '9 Links', 'url() file does not exist: ' . $u[1]); }
                    }
                }
            }
        }
    }
    if ($total > 2.5 * 1024 * 1024) { $fail('folder', '2 Files', 'template folder is larger than 2.5 MB (' . round($total / 1048576, 2) . ' MB)'); }
    if ($jsBytes > 60 * 1024) { $fail('assets/js', '12 Budget', 'JS is larger than 60 KB (' . ceil($jsBytes / 1024) . ' KB)'); }
    if ($cssBytes > 45 * 1024) { $fail('assets/css', '12 Budget', 'CSS is larger than 45 KB (' . ceil($cssBytes / 1024) . ' KB)'); }

    // ---- Pages ------------------------------------------------------------
    $agg = ['words' => 0, 'sections' => 0, 'images' => [], 'html_lines' => 0, 'offer_links' => 0];
    $pagesOk = array_values(array_filter($pages, static fn($p) => isset($files[$p])));
    foreach ($pagesOk as $p) {
        $info = lintPage((string) file_get_contents($files[$p]), $p, $id, $kind, $dir, $files, $errors);
        $agg['words'] += $info['words'];
        $agg['sections'] = max($agg['sections'], $info['sections']);
        $agg['html_lines'] += $info['lines'];
    }
    // Distinct raster photos referenced from all pages (6.4.4).
    $referenced = [];
    foreach ($pagesOk as $p) {
        $html = (string) file_get_contents($files[$p]);
        $markup = preg_replace('/<!--.*?-->/s', '', $html);
        if (preg_match_all('/<img\b[^>]*\bsrc\s*=\s*["\']([^"\']+)["\']/i', $markup, $im)) {
            foreach ($im[1] as $src) { $rp = lintResolve($src); if ($rp !== null && in_array(lintExt($rp), LINT_RASTER, true)) { $referenced[$rp] = true; } }
        }
    }
    $minPhotos = $kind === 'landing' ? 8 : ($id === 'dating-signup' ? 20 : 12);
    if (count($referenced) < $minPhotos) { $fail('folder', '6.4 Images', count($referenced) . ' distinct photos referenced, ' . $minPhotos . ' expected'); }

    // ---- 1. Previews ------------------------------------------------------
    if (!$partial) {
        foreach ($pagesOk as $p) {
            $name = $kind . '-' . $id . ($p === 'index.html' ? '' : '-' . preg_replace('/\.html?$/', '', $p)) . '.jpg';
            $pv = $ptRoot . '/previews/' . $name;
            if (!is_file($pv)) { $fail($p, '1 Previews', 'preview screenshot is missing: previews/' . $name); continue; }
            $size = filesize($pv);
            $dim = @getimagesize($pv);
            if ($size > 90 * 1024) { $fail($p, '1 Previews', 'preview is larger than 90 KB (' . ceil($size / 1024) . ' KB)'); }
            if ($dim === false || $dim[0] !== 1280 || $dim[1] !== 800) { $fail($p, '1 Previews', 'preview must be 1280x800'); }
            if ($dim === false || ($dim[2] ?? 0) !== IMAGETYPE_JPEG) { $fail($p, '1 Previews', 'preview must be a JPEG'); }
        }
    }

    return [
        'kind' => $kind, 'id' => $id, 'pages' => count($pagesOk),
        'sections' => $agg['sections'], 'words' => $agg['words'], 'images' => count($referenced),
        'size' => $total, 'html' => $agg['html_lines'], 'js' => $jsBytes, 'css' => $cssBytes,
    ];
}

// =============================================================================
// Main
// =============================================================================
if (!is_dir($ptRoot)) { fwrite(STDERR, "No assets/page-templates directory under $root\n"); exit(2); }
$found = [];
foreach (['landing' => 'landings', 'offer' => 'offers'] as $kind => $folder) {
    foreach ((array) glob($ptRoot . '/' . $folder . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $id = basename($dir);
        if ($id[0] === '_' || ($only && !in_array($id, $only, true))) { continue; }
        $found[] = [$kind, $id, $dir];
    }
}
if (!$only && !$partial) {
    $landings = count(array_filter($found, static fn($t) => $t[0] === 'landing'));
    $offers = count(array_filter($found, static fn($t) => $t[0] === 'offer'));
    if ($landings !== 4 || $offers !== 4) { $errors[] = ['set', 'assets/page-templates', '0 Set', 'expected 4 landings and 4 offers, found ' . $landings . ' and ' . $offers]; }
}
foreach ($found as [$kind, $id, $dir]) {
    $row = lintTemplate($kind, $id, $dir, $ptRoot, $partial, $errors);
    if ($row) { $stats[] = $row; }
}

// ---- Statistics table ------------------------------------------------------
if ($stats) {
    echo "Template                Pages  Sections  Words  Photos  Folder KB  HTML lines  CSS KB  JS KB\n";
    echo str_repeat('-', 104) . "\n";
    foreach ($stats as $s) {
        printf("%-24s %5d  %8d  %5d  %6d  %9.0f  %10d  %6.1f  %5.1f\n",
            $s['id'], $s['pages'], $s['sections'], $s['words'], $s['images'], $s['size'] / 1024, $s['html'], $s['css'] / 1024, $s['js'] / 1024);
    }
    echo "\n";
}
if (!$errors) {
    echo "OK: page templates pass every check" . ($partial ? " (partial mode: preview screenshots and the 4+4 set were not checked)" : '') . ".\n";
    exit(0);
}
echo "Problems (" . count($errors) . "):\n";
printf("%-24s %-34s %-18s %s\n", 'Template', 'File / page', 'Rule', 'Problem');
echo str_repeat('-', 120) . "\n";
foreach ($errors as [$tpl, $where, $rule, $problem]) {
    printf("%-24s %-34s %-18s %s\n", lintCut($tpl, 24), lintCut($where, 34), $rule, $problem);
}
exit(1);
