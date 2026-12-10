<?php

// ТЗ 2.1: the freeze seam helpers (orbitraStatsSeamUtc/...).
require_once __DIR__ . '/ReportMetrics.php';

/**
 * Per-stream traffic counters for the campaign editor's Streams tab — the
 * "where does the traffic inside this campaign go" answer, next to each
 * stream, Keitaro-style (hits / unique / bots for a period).
 *
 * Counts every hit, safe-page ones included: the question is routing (how
 * much fell into the white vs the money stream), not the money-side funnel
 * that the reports' safe-page exclusion is for.
 */

require_once __DIR__ . '/logs_query.php';

const ORBITRA_STREAM_STATS_PERIODS = ['today', 'yesterday', '7d', '30d'];

/**
 * Panel-local period → [utcFrom, utcTo]. $now is injectable for tests.
 *
 * @return array{0:string,1:string}
 */
function orbitraStreamStatsRange(string $period, int $tzOffsetSeconds, ?int $now = null): array
{
    $now = $now ?? time();
    $localToday = gmdate('Y-m-d', $now + $tzOffsetSeconds);
    $daysBack = ['today' => 0, 'yesterday' => 1, '7d' => 6, '30d' => 29][$period] ?? 0;
    $fromDay = gmdate('Y-m-d', strtotime($localToday . ' UTC') - $daysBack * 86400);
    $toDay = $period === 'yesterday' ? $fromDay : $localToday;

    return [
        orbitraLogsUtcBound($fromDay, $tzOffsetSeconds, false),
        orbitraLogsUtcBound($toDay, $tzOffsetSeconds, true),
    ];
}

/**
 * @return array{period:string,total:int,streams:array<int,array>,other:?array}
 *   streams: stream_id => [visitors, unique, bots, conversions, share]
 *   other:   hits whose stream no longer exists (deleted, or recorded before
 *            stream IDs became stable on save) — shown so totals add up.
 */
function orbitraStreamStats(PDO $pdo, int $campaignId, string $period, int $tzOffsetSeconds, ?int $now = null): array
{
    if (!in_array($period, ORBITRA_STREAM_STATS_PERIODS, true)) {
        $period = 'today';
    }
    [$from, $to] = orbitraStreamStatsRange($period, $tzOffsetSeconds, $now);

    // ТЗ 2.1: periods reaching past the freeze seam take the frozen half from
    // the rollups. Named placeholders only (:r_*/:f_*); conversions use
    // conv_clicks — clicks with at least one conversion, the same semantics
    // as the raw is_conversion flag.
    $seam = orbitraStatsSeamUtc($pdo);
    $seamHour = $seam !== null ? orbitraStatsSeamHour($pdo) : 0;
    $fromHour = (int) (strtotime($from . ' UTC') / 3600);
    $toHour = (int) (strtotime($to . ' UTC') / 3600);
    if ($seam !== null && $fromHour <= $seamHour) {
        $stmt = $pdo->prepare("
            SELECT stream_id,
                   SUM(visitors) AS visitors,
                   SUM(uniq) AS uniq,
                   SUM(bots) AS bots,
                   SUM(conversions) AS conversions
            FROM (
                SELECT cl.stream_id AS stream_id,
                       COUNT(*) AS visitors,
                       COALESCE(SUM(cl.uniq_stream), 0) AS uniq,
                       COALESCE(SUM(cl.is_bot), 0) AS bots,
                       COALESCE(SUM(cl.is_conversion), 0) AS conversions
                FROM clicks cl
                WHERE cl.campaign_id = :r_camp AND cl.created_at >= :r_from AND cl.created_at <= :r_to
                  AND cl.created_at >= :r_seam
                GROUP BY cl.stream_id
                UNION ALL
                SELECT stream_id,
                       SUM(clicks) AS visitors,
                       SUM(uniq_stream) AS uniq,
                       SUM(bots) AS bots,
                       SUM(conv_clicks) AS conversions
                FROM stats_place_country
                WHERE campaign_id = :f_camp AND hour_utc <= :f_seam
                  AND hour_utc >= :f_from AND hour_utc <= :f_to
                GROUP BY stream_id
            ) GROUP BY stream_id
        ");
        $stmt->execute([
            ':r_camp' => $campaignId, ':f_camp' => $campaignId,
            ':r_from' => $from, ':r_to' => $to,
            ':r_seam' => $seam,
            ':f_seam' => (string) $seamHour,
            ':f_from' => (string) $fromHour, ':f_to' => (string) $toHour,
        ]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $stmt = $pdo->prepare("
            SELECT cl.stream_id,
                   COUNT(*) AS visitors,
                   COALESCE(SUM(cl.uniq_stream), 0) AS uniq,
                   COALESCE(SUM(cl.is_bot), 0) AS bots,
                   COALESCE(SUM(cl.is_conversion), 0) AS conversions
            FROM clicks cl
            WHERE cl.campaign_id = ? AND cl.created_at >= ? AND cl.created_at <= ?
            GROUP BY cl.stream_id
        ");
        $stmt->execute([$campaignId, $from, $to]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    $live = $pdo->prepare("SELECT id FROM streams WHERE campaign_id = ?");
    $live->execute([$campaignId]);
    $liveIds = array_flip(array_map('intval', $live->fetchAll(PDO::FETCH_COLUMN)));

    $total = 0;
    foreach ($rows as $r) {
        $total += (int) $r['visitors'];
    }
    $share = static fn(int $n) => $total > 0 ? round($n * 100 / $total, 1) : 0.0;

    $streams = [];
    $other = null;
    foreach ($rows as $r) {
        $sid = (int) ($r['stream_id'] ?? 0);
        $entry = [
            'visitors' => (int) $r['visitors'],
            'unique' => (int) $r['uniq'],
            'bots' => (int) $r['bots'],
            'conversions' => (int) $r['conversions'],
        ];
        if ($sid > 0 && isset($liveIds[$sid])) {
            $entry['share'] = $share($entry['visitors']);
            $streams[$sid] = $entry;
        } else {
            // Unique IPs cannot be summed across groups; the other bucket's
            // unique is an upper bound, which is fine for a "leftovers" row.
            $other = $other ?? ['visitors' => 0, 'unique' => 0, 'bots' => 0, 'conversions' => 0];
            foreach (['visitors', 'unique', 'bots', 'conversions'] as $k) {
                $other[$k] += $entry[$k];
            }
        }
    }
    if ($other !== null) {
        $other['share'] = $share($other['visitors']);
    }

    return ['period' => $period, 'from' => $from, 'to' => $to, 'total' => $total, 'streams' => $streams, 'other' => $other];
}

/**
 * Where a campaign's traffic went, edge by edge, for the editor's flow
 * diagram: hits per (stream, landing, offer) for a period. landing_id 0 means
 * no landing (a direct offer, an action, a direct URL, a safe page without
 * one); offer_id 0 means no offer reached — with "offer after the click" that
 * is the visitor who stayed on the landing, so landing → offer edges show the
 * landing's real click-through. Same raw/frozen split as orbitraStreamStats().
 *
 * @return array<int,array{stream_id:int,landing_id:int,offer_id:int,visitors:int,conversions:int}>
 */
function orbitraStreamFlow(PDO $pdo, int $campaignId, string $period, int $tzOffsetSeconds, ?int $now = null): array
{
    if (!in_array($period, ORBITRA_STREAM_STATS_PERIODS, true)) {
        $period = 'today';
    }
    [$from, $to] = orbitraStreamStatsRange($period, $tzOffsetSeconds, $now);
    $seam = orbitraStatsSeamUtc($pdo);
    $seamHour = $seam !== null ? orbitraStatsSeamHour($pdo) : 0;
    $fromHour = (int) (strtotime($from . ' UTC') / 3600);
    $toHour = (int) (strtotime($to . ' UTC') / 3600);
    $raw = "SELECT COALESCE(cl.stream_id, 0) AS stream_id, COALESCE(cl.landing_id, 0) AS landing_id,
                   COALESCE(cl.offer_id, 0) AS offer_id, COUNT(*) AS visitors,
                   COALESCE(SUM(cl.is_conversion), 0) AS conversions
            FROM clicks cl
            WHERE cl.campaign_id = :r_camp AND cl.created_at >= :r_from AND cl.created_at <= :r_to%s
            GROUP BY 1, 2, 3";
    if ($seam !== null && $fromHour <= $seamHour) {
        $stmt = $pdo->prepare("
            SELECT stream_id, landing_id, offer_id, SUM(visitors) AS visitors, SUM(conversions) AS conversions
            FROM (
                " . sprintf($raw, ' AND cl.created_at >= :r_seam') . "
                UNION ALL
                SELECT stream_id, landing_id, offer_id, SUM(clicks) AS visitors, SUM(conv_clicks) AS conversions
                FROM stats_place_country
                WHERE campaign_id = :f_camp AND hour_utc <= :f_seam AND hour_utc >= :f_from AND hour_utc <= :f_to
                GROUP BY stream_id, landing_id, offer_id
            ) GROUP BY stream_id, landing_id, offer_id
        ");
        $stmt->execute([
            ':r_camp' => $campaignId, ':f_camp' => $campaignId, ':r_from' => $from, ':r_to' => $to,
            ':r_seam' => $seam, ':f_seam' => (string) $seamHour,
            ':f_from' => (string) $fromHour, ':f_to' => (string) $toHour,
        ]);
    } else {
        $stmt = $pdo->prepare(sprintf($raw, ''));
        $stmt->execute([':r_camp' => $campaignId, ':r_from' => $from, ':r_to' => $to]);
    }
    $edges = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ((int) $row['visitors'] <= 0) {
            continue;
        }
        $edges[] = [
            'stream_id' => (int) $row['stream_id'],
            'landing_id' => (int) $row['landing_id'],
            'offer_id' => (int) $row['offer_id'],
            'visitors' => (int) $row['visitors'],
            'conversions' => (int) $row['conversions'],
        ];
    }
    usort($edges, static fn(array $a, array $b): int => $b['visitors'] <=> $a['visitors']);
    return $edges;
}

/**
 * Save a campaign's streams keeping their IDs.
 *
 * The editor used to DELETE every stream and INSERT them again, so each save
 * minted new IDs: clicks already recorded kept pointing at the old ones, the
 * report's "Stream" grouping splintered into bare numbers (27, 28, 30 …) with
 * no name, per-stream history reset, and catch_404_stream_id pointed at a
 * stream that no longer existed. Now a payload stream carrying the id of one
 * of this campaign's streams is updated in place; anything else is inserted;
 * streams missing from the payload are deleted.
 *
 * @param callable $rowValues fn(array $stream): array — the 13 column values
 *        after campaign_id, in ORBITRA_STREAM_SAVE_COLUMNS order
 * @return array<int,int> payload index => stream id
 */
const ORBITRA_STREAM_SAVE_COLUMNS = [
    'offer_id', 'weight', 'is_active', 'type', 'position', 'filters_json', 'filters_logic',
    'schema_type', 'action_payload', 'schema_custom_json', 'offer_selection', 'name', 'collect_clicks',
];

/**
 * A stream's schema_custom is an OBJECT: {offers:[...], landings:[...], auto:{...},
 * cloak fields...}. API clients (and the MCP schema before 1.8.9) also sent a bare
 * list of offers — [{"id":170,"weight":100}]. The runtime then fell back to
 * streams.offer_id, so clicks worked, but the editor reads schema_custom.offers
 * and showed the stream as having no offer; anything added in the panel was then
 * dropped, because JSON.stringify discards named keys set on a JS array.
 *
 * A non-empty list of items is read as the offers list; anything that is not an
 * array becomes an empty object.
 */
function orbitraNormalizeSchemaCustom($custom): array
{
    if (is_string($custom)) {
        $custom = $custom === '' ? [] : json_decode($custom, true);
    }
    if (!is_array($custom) || $custom === []) {
        return [];
    }
    if (array_is_list($custom)) {
        $offers = array_values(array_filter($custom, 'is_array'));
        return $offers ? ['offers' => $offers] : [];
    }
    return $custom;
}

/** schema_custom_json as stored: always a JSON object, '{}' when empty. */
function orbitraEncodeSchemaCustom($custom): string
{
    $norm = orbitraNormalizeSchemaCustom($custom);
    return $norm === [] ? '{}' : (string) json_encode($norm);
}

function orbitraSaveCampaignStreams(PDO $pdo, int $campaignId, array $streams, callable $rowValues): array
{
    $existing = $pdo->prepare("SELECT id FROM streams WHERE campaign_id = ?");
    $existing->execute([$campaignId]);
    $existingIds = array_flip(array_map('intval', $existing->fetchAll(PDO::FETCH_COLUMN)));

    $cols = ORBITRA_STREAM_SAVE_COLUMNS;
    $insert = $pdo->prepare(
        'INSERT INTO streams (campaign_id, ' . implode(', ', $cols) . ') VALUES (?' . str_repeat(', ?', count($cols)) . ')'
    );
    $update = $pdo->prepare(
        'UPDATE streams SET ' . implode(', ', array_map(fn($c) => "$c = ?", $cols)) . ' WHERE id = ? AND campaign_id = ?'
    );

    $kept = [];
    $map = [];
    foreach (array_values($streams) as $i => $str) {
        $values = array_values($rowValues($str));
        $sid = (int) ($str['id'] ?? 0);
        // A duplicated stream in the editor carries its source's id: the
        // first occurrence keeps it, the copy becomes a new stream.
        if ($sid > 0 && isset($existingIds[$sid]) && !isset($kept[$sid])) {
            $update->execute(array_merge($values, [$sid, $campaignId]));
        } else {
            $insert->execute(array_merge([$campaignId], $values));
            $sid = (int) $pdo->lastInsertId();
        }
        $kept[$sid] = true;
        $map[$i] = $sid;
    }

    $keepIds = array_keys($kept);
    if ($keepIds) {
        $ph = implode(',', array_fill(0, count($keepIds), '?'));
        $pdo->prepare("DELETE FROM streams WHERE campaign_id = ? AND id NOT IN ($ph)")
            ->execute(array_merge([$campaignId], $keepIds));
    } else {
        $pdo->prepare("DELETE FROM streams WHERE campaign_id = ?")->execute([$campaignId]);
    }

    return $map;
}
