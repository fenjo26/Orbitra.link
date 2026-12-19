<?php
/**
 * "Unseen first" rotation: a stream switch (schema_custom.rotate_unseen) that
 * sends a returning visitor to a landing / offer of the stream they have not
 * been shown yet, instead of rolling the weights again.
 *
 * Push, pop and in-page traffic brings the same people back many times; a
 * plain weighted pick shows the 70%-weight landing to most of them again and
 * again. With the switch on:
 *   - the weighted pick runs over the items this visitor has NOT seen;
 *   - once they have seen every item, they get the one seen longest ago, so
 *     the stream cycles through its items instead of repeating the favourite.
 *
 * Memory is the orbitra_seen cookie on the tracking domain (30 days, the last
 * ORBITRA_SEEN_MAX items per kind): no database read or write on the click
 * path. A visitor who clears cookies or changes browser simply starts over —
 * the same trade-off every cookie-based tracker makes. The cookie is not
 * signed: editing it only changes what that one visitor is shown.
 *
 * Items are keyed by their catalog id; an offer entry carrying its own URL
 * (no id) by a short hash of the URL.
 *
 * "Keep for visitor" (schema_custom.rotate_sticky) is the opposite switch: a
 * returning visitor — including one who just reloads the page — gets the
 * landing / offer this stream showed them last time, as long as it is still
 * eligible (enabled, not capped). Otherwise the ordinary weighted pick runs
 * and its result becomes the new binding. Memory is the orbitra_stick cookie
 * (30 days, the last ORBITRA_STICK_MAX stream bindings), keyed per stream: the
 * same landing in another stream or campaign is rotated independently, so a
 * split test elsewhere is not skewed. The two switches are exclusive; sticky
 * wins if both are somehow set.
 *
 * schema_custom.rotate_sticky_ttl (whole hours) limits the binding: within
 * that time of the visitor's latest visit they get the same landing / offer,
 * after it the "unseen first" pick runs over what they were shown (and its
 * result becomes the new binding). Without the limit the binding has no end.
 * While the limit is on, every pick is also remembered in orbitra_seen.
 */

const ORBITRA_SEEN_COOKIE = 'orbitra_seen';
const ORBITRA_SEEN_MAX = 30;
const ORBITRA_SEEN_TTL = 2592000; // 30 days
const ORBITRA_STICK_COOKIE = 'orbitra_stick';
const ORBITRA_STICK_MAX = 40;

/** Now, overridable (as a unix time) by tests through $GLOBALS['orbitra_now']. */
function orbitraNow(): int
{
    $override = $GLOBALS['orbitra_now'] ?? null;
    return is_int($override) && $override > 0 ? $override : time();
}

/** The binding's limit in whole hours for this stream's schema_custom; 0 = none. */
function orbitraStickyTtl($schemaCustom): int
{
    $ttl = is_array($schemaCustom) ? ($schemaCustom['rotate_sticky_ttl'] ?? 0) : 0;
    return is_numeric($ttl) && (int) $ttl > 0 ? (int) $ttl : 0;
}

/** Is a binding last written at $ts still held under $ttlHours (0 = always)? */
function orbitraStickyHeld(int $ttlHours, ?int $ts): bool
{
    if ($ttlHours <= 0) {
        return true;
    }
    // No time on the entry: a binding written before the limit existed.
    return $ts !== null && (orbitraNow() - $ts) < $ttlHours * 3600;
}

/** Is the switch on for this stream's schema_custom? */
function orbitraUnseenEnabled($schemaCustom): bool
{
    return is_array($schemaCustom) && !empty($schemaCustom['rotate_unseen']);
}

/** Is "keep for visitor" on for this stream's schema_custom? */
function orbitraStickyEnabled($schemaCustom): bool
{
    return is_array($schemaCustom) && !empty($schemaCustom['rotate_sticky']);
}

/**
 * Parse the sticky cookie: "<streamId><kind>:<key>[@<unix time>]" entries
 * joined by '|', oldest first; kind l = landing, o = offer, s = the stream a
 * campaign ("<campaignId>s") sent the visitor to. The time is when the
 * binding was last served; entries without it predate the limit.
 * @return array<string, array{k: string, t: ?int, g: string}> slot ("12l") => binding
 */
function orbitraStickParseFull(string $raw): array
{
    $map = [];
    foreach (explode('|', $raw) as $part) {
        if (preg_match('/^(\d{1,12}[los]):([A-Za-z0-9]{1,16})(?:@(\d{1,12}))?(?:#([a-f0-9]{4}))?$/', $part, $m) !== 1) {
            continue;
        }
        unset($map[$m[1]]); // a re-written slot moves to the newest end
        $map[$m[1]] = ['k' => $m[2], 't' => ($m[3] ?? '') !== '' ? (int) $m[3] : null, 'g' => $m[4] ?? ''];
    }
    return array_slice($map, -ORBITRA_STICK_MAX, null, true);
}

/** The same cookie as slot => item key. @return array<string, string> */
function orbitraStickParse(string $raw): array
{
    $keys = [];
    foreach (orbitraStickParseFull($raw) as $slot => $binding) {
        $keys[$slot] = $binding['k'];
    }
    return $keys;
}

/** @param array<string, string> $map slot => key  @param array<string, int> $times slot => unix time  @param array<string, string> $tags slot => ad tag */
function orbitraStickSerialize(array $map, array $times = [], array $tags = []): string
{
    $parts = [];
    foreach (array_slice($map, -ORBITRA_STICK_MAX, null, true) as $slot => $key) {
        $parts[] = $slot . ':' . $key
            . (isset($times[$slot]) ? '@' . (int) $times[$slot] : '')
            . (!empty($tags[$slot]) ? '#' . $tags[$slot] : '');
    }
    return implode('|', $parts);
}

/** The name of the click parameter that tells one ad from another; '' when not set. */
function orbitraStickyParam($schemaCustom): string
{
    $name = is_array($schemaCustom) ? ($schemaCustom['rotate_sticky_param'] ?? '') : '';
    return is_string($name) && preg_match('/^[A-Za-z0-9_]{1,64}$/', $name) === 1 ? $name : '';
}

/**
 * The visitor's tag for the stream's ad parameter: 4 hex of the parameter's
 * value in this click, '' when the stream names none or the click carries no
 * value (a landing's /?_lp=1 hop, a reload without the parameter).
 */
function orbitraStickyTag($schemaCustom, array $params): string
{
    $name = orbitraStickyParam($schemaCustom);
    if ($name === '' || !isset($params[$name]) || !is_scalar($params[$name])) {
        return '';
    }
    return sprintf('%04x', crc32(substr((string) $params[$name], 0, 64)) & 0xFFFF);
}

/**
 * Is the binding still the visitor's: written within the limit, and for the
 * same ad. A binding without a tag (made before the parameter was set) and a
 * click without one both keep it; two different tags do not.
 */
function orbitraStickyBindingHeld($schemaCustom, array $binding, string $tag): bool
{
    if (!orbitraStickyHeld(orbitraStickyTtl($schemaCustom), $binding['t'] ?? null)) {
        return false;
    }
    return $tag === '' || ($binding['g'] ?? '') === '' || $tag === $binding['g'];
}

/**
 * Pick for a sticky stream: while held, the remembered item if it is still in
 * the list and $pick still accepts it (not paused / disabled / capped), else
 * a fresh weighted pick over the whole list. Once the binding's limit has
 * passed ($held false), $seenKeys decides: an item not shown yet, the one
 * shown longest ago once all were, and the plain weights as the last resort.
 */
function orbitraStickyPick(array $items, string $rememberedKey, callable $pick, bool $held = true, array $seenKeys = []): ?array
{
    if (!$items) {
        return null;
    }
    if ($held) {
        if ($rememberedKey !== '') {
            foreach ($items as $it) {
                if (orbitraSeenKey($it) === $rememberedKey && $pick([$it]) !== null) {
                    return $it;
                }
            }
        }
        return $pick($items);
    }
    return orbitraUnseenPick($items, $seenKeys, $pick) ?? $pick($items);
}

/** Store slot => key in the sticky cookie, stamped as served now and tagged with the ad (no-op for an empty key). */
function orbitraStickRemember(string $slot, string $key, string $tag = ''): void
{
    if ($key === '') {
        return;
    }
    $stick = orbitraStickParseFull((string) ($_COOKIE[ORBITRA_STICK_COOKIE] ?? ''));
    unset($stick[$slot]);
    $stick[$slot] = ['k' => $key, 't' => orbitraNow(), 'g' => $tag];
    $keys = [];
    $times = [];
    $tags = [];
    foreach ($stick as $s => $b) {
        $keys[$s] = $b['k'];
        if ($b['t'] !== null) {
            $times[$s] = $b['t'];
        }
        if ($b['g'] !== '') {
            $tags[$s] = $b['g'];
        }
    }
    $value = orbitraStickSerialize($keys, $times, $tags);
    if (!headers_sent()) {
        // Re-sent on every pick, also when unchanged: that refreshes the 30
        // days from the visitor's latest visit.
        setcookie(ORBITRA_STICK_COOKIE, $value, [
            'expires' => time() + ORBITRA_SEEN_TTL,
            'path' => '/',
            'secure' => function_exists('orbitraIsHttps') ? orbitraIsHttps() : false,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    $_COOKIE[ORBITRA_STICK_COOKIE] = $value;
}

/** Is "keep for visitor" on for this stream row (schema_custom_json)? */
function orbitraStreamIsSticky(array $stream): bool
{
    $schema = json_decode((string) ($stream['schema_custom_json'] ?? ''), true);
    return orbitraStickyEnabled($schema);
}

/**
 * The campaign's split between its regular streams by weight. A visitor the
 * campaign already sent to a sticky stream goes back to that stream while it
 * still matches them; otherwise $pick rolls the weights, and landing in a
 * sticky stream binds the visitor to it. Without this, "keep for visitor"
 * only held inside one stream: a reload could roll a different stream — and
 * with it a different landing — whenever the split is between streams.
 */
function orbitraStickyStreamPick(array $streams, int $campaignId, callable $pick, array $params = []): ?array
{
    if ($campaignId <= 0 || !$streams) {
        return $pick($streams);
    }
    $slot = $campaignId . 's';
    $binding = orbitraStickParseFull((string) ($_COOKIE[ORBITRA_STICK_COOKIE] ?? ''))[$slot] ?? null;
    if ($binding !== null && $binding['k'] !== '') {
        foreach ($streams as $st) {
            if ((string) (int) ($st['id'] ?? 0) === $binding['k'] && orbitraStreamIsSticky($st)) {
                $schema = json_decode((string) ($st['schema_custom_json'] ?? ''), true);
                $tag = orbitraStickyTag($schema, $params);
                // Past the stream's limit, or from another ad, the split rolls
                // again, so a visitor can move on to a stream with a landing
                // they have not seen.
                if (orbitraStickyBindingHeld($schema, $binding, $tag)) {
                    orbitraStickRemember($slot, $binding['k'], $tag !== '' ? $tag : ($binding['g'] ?? ''));
                    return $st;
                }
                break;
            }
        }
    }
    $picked = $pick($streams);
    if (is_array($picked) && (int) ($picked['id'] ?? 0) > 0 && orbitraStreamIsSticky($picked)) {
        $tag = orbitraStickyTag(json_decode((string) ($picked['schema_custom_json'] ?? ''), true), $params);
        orbitraStickRemember($slot, (string) (int) $picked['id'], $tag);
    }
    return $picked;
}

/** @return array{l: string[], o: string[]} oldest first */
function orbitraSeenParse(string $raw): array
{
    $seen = ['l' => [], 'o' => []];
    foreach (explode('|', $raw) as $part) {
        if (preg_match('/^([lo]):([A-Za-z0-9,]{0,800})$/', $part, $m) !== 1) {
            continue;
        }
        $keys = array_values(array_filter(explode(',', $m[2]), static fn($k) => preg_match('/^[A-Za-z0-9]{1,16}$/', $k) === 1));
        $seen[$m[1]] = array_slice(array_values(array_unique($keys)), -ORBITRA_SEEN_MAX);
    }
    return $seen;
}

function orbitraSeenSerialize(array $seen): string
{
    $parts = [];
    foreach (['l', 'o'] as $kind) {
        if (!empty($seen[$kind])) {
            $parts[] = $kind . ':' . implode(',', $seen[$kind]);
        }
    }
    return implode('|', $parts);
}

/** The key an item of a stream's landings / offers list is remembered by, or '' */
function orbitraSeenKey($item): string
{
    if (!is_array($item)) {
        return '';
    }
    if (!empty($item['id']) && preg_match('/^\d{1,12}$/', (string) $item['id']) === 1) {
        return (string) (int) $item['id'];
    }
    if (!empty($item['url']) && is_string($item['url'])) {
        return 'u' . substr(md5($item['url']), 0, 10);
    }
    return '';
}

/**
 * Pick from $items preferring ones whose key is not in $seenKeys (oldest
 * first). $pick is the stream's ordinary weighted picker; it also drops paused
 * and disabled items, so it decides what is eligible here too.
 */
function orbitraUnseenPick(array $items, array $seenKeys, callable $pick): ?array
{
    if (!$items) {
        return null;
    }
    $seenSet = array_flip($seenKeys);
    $unseen = array_values(array_filter($items, static fn($it) => !isset($seenSet[orbitraSeenKey($it)])));
    $picked = $unseen ? $pick($unseen) : null;
    if ($picked !== null) {
        return $picked;
    }
    // Everything eligible has been seen: the one seen longest ago.
    $byKey = [];
    foreach ($items as $it) {
        $k = orbitraSeenKey($it);
        if ($k !== '' && !isset($byKey[$k])) {
            $byKey[$k] = $it;
        }
    }
    foreach ($seenKeys as $k) {
        if (isset($byKey[$k]) && $pick([$byKey[$k]]) !== null) {
            return $byKey[$k];
        }
    }
    return $pick($items);
}

/** Move $key to the newest end of the list, trimmed to ORBITRA_SEEN_MAX. */
function orbitraSeenPush(array $keys, string $key): array
{
    if ($key === '') {
        return $keys;
    }
    $keys = array_values(array_filter($keys, static fn($k) => $k !== $key));
    $keys[] = $key;
    return array_slice($keys, -ORBITRA_SEEN_MAX);
}

/**
 * The click-path entry point. Picks with $pick as usual when neither of the
 * stream's switches is on; "keep for visitor" re-serves the item this stream
 * showed the visitor last; "unseen first" prefers unseen items and remembers
 * the choice in the cookie. $kind: 'l' landings, 'o' offers. $streamId keys
 * the sticky binding; without it (0) the sticky switch is ignored.
 */
function orbitraRotatePick(array $items, $schemaCustom, string $kind, callable $pick, int $streamId = 0, array $params = []): ?array
{
    if ($streamId > 0 && orbitraStickyEnabled($schemaCustom)) {
        // Read from $_COOKIE on every call (it is updated below), so a landing
        // and an offer picked in one request both land in the cookie.
        $stick = orbitraStickParseFull((string) ($_COOKIE[ORBITRA_STICK_COOKIE] ?? ''));
        $slot = $streamId . $kind;
        $ttl = orbitraStickyTtl($schemaCustom);
        $tag = orbitraStickyTag($schemaCustom, $params);
        $binding = $stick[$slot] ?? null;
        // No binding yet: the plain weights, not the unseen pick (what was seen
        // in other streams does not matter here) — unless the click comes from
        // an ad and the ad's own binding is what is missing.
        $held = $binding === null ? $tag === '' : orbitraStickyBindingHeld($schemaCustom, $binding, $tag);
        $picked = orbitraStickyPick($items, (string) ($binding['k'] ?? ''), $pick, $held, orbitraSeenLoad()[$kind] ?? []);
        // A click without the ad parameter keeps the binding's tag rather than
        // wiping it (the landing's /?_lp=1 hop, a reload).
        orbitraStickRemember($slot, $picked !== null ? orbitraSeenKey($picked) : '', $tag !== '' ? $tag : (string) ($binding['g'] ?? ''));
        if ($picked !== null && ($ttl > 0 || $tag !== '')) {
            // What a limited or ad-bound binding showed counts as seen, for the
            // pick that follows once it is not held.
            orbitraSeenRemember($kind, orbitraSeenKey($picked));
        }
        return $picked;
    }
    if (!orbitraUnseenEnabled($schemaCustom)) {
        return $pick($items);
    }
    $seen = orbitraSeenLoad();
    $picked = orbitraUnseenPick($items, $seen[$kind] ?? [], $pick);
    if ($picked !== null) {
        orbitraSeenRemember($kind, orbitraSeenKey($picked));
    }
    return $picked;
}

/** The seen lists of this request: parsed once, then kept up to date by orbitraSeenRemember(). */
function orbitraSeenLoad(): array
{
    static $seen = null;
    static $raw = null;
    $cookie = (string) ($_COOKIE[ORBITRA_SEEN_COOKIE] ?? '');
    if ($seen === null || $cookie !== $raw) {
        $seen = orbitraSeenParse($cookie);
        $raw = $cookie;
    }
    return $seen;
}

/** Move $key to the newest end of the $kind list and send the seen cookie with it. */
function orbitraSeenRemember(string $kind, string $key): void
{
    if ($key === '') {
        return;
    }
    $seen = orbitraSeenLoad();
    $seen[$kind] = orbitraSeenPush($seen[$kind] ?? [], $key);
    $raw = orbitraSeenSerialize($seen);
    if (!headers_sent()) {
        // Sent with the full value on every pick; the browser keeps the last
        // Set-Cookie of a name.
        setcookie(ORBITRA_SEEN_COOKIE, $raw, [
            'expires' => time() + ORBITRA_SEEN_TTL,
            'path' => '/',
            'secure' => function_exists('orbitraIsHttps') ? orbitraIsHttps() : false,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    $_COOKIE[ORBITRA_SEEN_COOKIE] = $raw;
}
