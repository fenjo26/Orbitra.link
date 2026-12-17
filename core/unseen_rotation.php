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
 */

const ORBITRA_SEEN_COOKIE = 'orbitra_seen';
const ORBITRA_SEEN_MAX = 30;
const ORBITRA_SEEN_TTL = 2592000; // 30 days

/** Is the switch on for this stream's schema_custom? */
function orbitraUnseenEnabled($schemaCustom): bool
{
    return is_array($schemaCustom) && !empty($schemaCustom['rotate_unseen']);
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
 * The click-path entry point. Picks with $pick as usual when the stream's
 * switch is off; otherwise prefers unseen items and remembers the choice in
 * the cookie. $kind: 'l' landings, 'o' offers.
 */
function orbitraRotatePick(array $items, $schemaCustom, string $kind, callable $pick): ?array
{
    if (!orbitraUnseenEnabled($schemaCustom)) {
        return $pick($items);
    }
    static $seen = null;
    if ($seen === null) {
        $seen = orbitraSeenParse((string) ($_COOKIE[ORBITRA_SEEN_COOKIE] ?? ''));
    }
    $picked = orbitraUnseenPick($items, $seen[$kind] ?? [], $pick);
    if ($picked !== null) {
        $seen[$kind] = orbitraSeenPush($seen[$kind] ?? [], orbitraSeenKey($picked));
        if (!headers_sent()) {
            // Re-sent with the full value on every pick of the request; the
            // browser keeps the last Set-Cookie of a name.
            setcookie(ORBITRA_SEEN_COOKIE, orbitraSeenSerialize($seen), [
                'expires' => time() + ORBITRA_SEEN_TTL,
                'path' => '/',
                'secure' => function_exists('orbitraIsHttps') ? orbitraIsHttps() : false,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            $_COOKIE[ORBITRA_SEEN_COOKIE] = orbitraSeenSerialize($seen);
        }
    }
    return $picked;
}
