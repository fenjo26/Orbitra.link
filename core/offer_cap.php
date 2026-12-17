<?php
/**
 * Offer conversion cap: offers.capping_limit conversions a day, the day taken
 * in offers.capping_timezone. Once an offer has that many conversions today
 * it leaves the rotation; with offers.alt_offer_id set, its share of the
 * stream goes to the alternative offer instead.
 *
 * What counts: every conversion of the offer created since the start of the
 * offer's day, except types whose "Affects the offer cap" switch is off
 * (conversion_types.affect_cap = 0). A lead later approved is one row, so it
 * counts once. Rejected leads count by default — the network counted them
 * against its cap when they were delivered; turn the switch off on that type
 * if your network does not.
 *
 * When every offer of a stream is capped and none has an alternative, the
 * stream keeps sending to them rather than dropping paid traffic on the
 * floor: set an alternative offer if overcap leads are worthless to you.
 *
 * Cost: offers without a cap cost one cached row read per request; a capped
 * offer adds one indexed COUNT (idx_conversions_offer_created, migration 99).
 */

const ORBITRA_OFFER_CAP_MAX_HOPS = 5;

/** Per-request caches (offer rows, today's counts); reset between tests. */
function &orbitraOfferCapCache(): array
{
    static $cache = ['rows' => [], 'counts' => []];
    return $cache;
}

function orbitraOfferCapResetCache(): void
{
    $c = &orbitraOfferCapCache();
    $c = ['rows' => [], 'counts' => []];
}

/** @return array{capping_limit:int, capping_timezone:string, alt_offer_id:int, usable:bool}|null */
function orbitraOfferCapRow(PDO $pdo, int $offerId): ?array
{
    $cache = &orbitraOfferCapCache()['rows'];
    $key = spl_object_id($pdo) . ':' . $offerId;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    $row = null;
    try {
        $stmt = $pdo->prepare("SELECT capping_limit, capping_timezone, alt_offer_id, state, is_archived FROM offers WHERE id = ?");
        $stmt->execute([$offerId]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if ($r) {
            $row = [
                'capping_limit' => max(0, (int) ($r['capping_limit'] ?? 0)),
                'capping_timezone' => (string) ($r['capping_timezone'] ?? 'UTC'),
                'alt_offer_id' => (int) ($r['alt_offer_id'] ?? 0),
                'usable' => (int) ($r['is_archived'] ?? 0) === 0
                    && !in_array((string) ($r['state'] ?? 'active'), ['disabled', 'paused', 'deleted'], true),
            ];
        }
    } catch (\Throwable $e) {
        $row = null; // a schema without the cap columns: no cap
    }
    return $cache[$key] = $row;
}

/** UTC 'Y-m-d H:i:s' of the start of "today" in $tz. */
function orbitraOfferCapDayStartUtc(string $tz, ?int $now = null): string
{
    try {
        $zone = new DateTimeZone($tz !== '' ? $tz : 'UTC');
    } catch (\Throwable $e) {
        $zone = new DateTimeZone('UTC');
    }
    $local = (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone($zone)->setTime(0, 0, 0);
    return $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/** Conversions of the offer that count against its cap, since the start of its day. */
function orbitraOfferCapCount(PDO $pdo, int $offerId, string $tz, ?int $now = null): int
{
    $cache = &orbitraOfferCapCache()['counts'];
    $since = orbitraOfferCapDayStartUtc($tz, $now);
    $key = spl_object_id($pdo) . ':' . $offerId . ':' . $since;
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    try {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM conversions
              WHERE offer_id = ? AND created_at >= ?
                AND status NOT IN (SELECT name FROM conversion_types WHERE affect_cap = 0)"
        );
        $stmt->execute([$offerId, $since]);
        $n = (int) $stmt->fetchColumn();
        $stmt->closeCursor();
    } catch (\Throwable $e) {
        $n = 0;
    }
    return $cache[$key] = $n;
}

function orbitraOfferCapReached(PDO $pdo, int $offerId, ?int $now = null): bool
{
    $row = orbitraOfferCapRow($pdo, $offerId);
    if (!$row || $row['capping_limit'] <= 0) {
        return false;
    }
    return orbitraOfferCapCount($pdo, $offerId, $row['capping_timezone'], $now) >= $row['capping_limit'];
}

/**
 * The offer to send to instead of $offerId: itself when under its cap, else
 * its alternative (followed through further capped alternatives), else 0 when
 * the cap is reached and there is nowhere to go.
 */
function orbitraOfferCapResolve(PDO $pdo, int $offerId, ?int $now = null): int
{
    $seen = [];
    $current = $offerId;
    for ($hop = 0; $hop <= ORBITRA_OFFER_CAP_MAX_HOPS; $hop++) {
        if ($current <= 0 || isset($seen[$current])) {
            return 0;
        }
        $seen[$current] = true;
        $row = orbitraOfferCapRow($pdo, $current);
        if ($current !== $offerId && (!$row || !$row['usable'])) {
            return 0; // a missing, paused or archived alternative is no way out
        }
        if (!orbitraOfferCapReached($pdo, $current, $now)) {
            return $current;
        }
        $current = $row['alt_offer_id'] ?? 0;
    }
    return 0;
}

/**
 * A stream's offers list with caps applied: a capped offer's entry points at
 * its alternative (same weight), or is dropped when it has none. If that
 * leaves nothing, the list comes back unchanged (see the header).
 * Entries carrying their own URL have no catalog row and pass through.
 */
function orbitraApplyOfferCaps(PDO $pdo, $items, ?int $now = null): array
{
    if (!is_array($items) || !$items) {
        return is_array($items) ? $items : [];
    }
    $out = [];
    $changed = false;
    foreach ($items as $item) {
        $id = is_array($item) ? (int) ($item['id'] ?? 0) : 0;
        if ($id <= 0 || !empty($item['url'])) {
            $out[] = $item;
            continue;
        }
        $to = orbitraOfferCapResolve($pdo, $id, $now);
        if ($to === $id) {
            $out[] = $item;
        } elseif ($to > 0) {
            $item['id'] = $to;
            $item['capped_from'] = $id;
            $out[] = $item;
            $changed = true;
        } else {
            $changed = true;
        }
    }
    if (!$changed) {
        return $items;
    }
    $anyEligible = false;
    foreach ($out as $it) {
        $st = is_array($it) ? (string) ($it['state'] ?? '') : '';
        $off = is_array($it) && isset($it['is_active']) && in_array($it['is_active'], [false, 0, '0'], true);
        if ($st !== 'disabled' && $st !== 'paused' && !$off) {
            $anyEligible = true;
            break;
        }
    }
    return $anyEligible ? $out : $items;
}

/** A single offer id (a stream's legacy offer field) with its cap applied; keeps the id when there is nowhere to go. */
function orbitraOfferCapSingle(PDO $pdo, int $offerId, ?int $now = null): int
{
    if ($offerId <= 0) {
        return $offerId;
    }
    $to = orbitraOfferCapResolve($pdo, $offerId, $now);
    return $to > 0 ? $to : $offerId;
}
