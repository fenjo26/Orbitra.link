<?php
// core/CampaignChanges.php
//
// Change log ("campaign diary", GitHub issue #27): what the operator did and
// when — "CPC 0.12 → 0.15", "added creative #4", "paused the ad set in the
// cabinet" — so the charts can show each change as a marker and the tracker
// can put the numbers before it next to the numbers after it.
//
// An entry belongs to one object: a campaign, an offer, a landing or a
// traffic source (entity_type / entity_id). Many work with local offers and
// barely touch campaigns; an offer's before/after counts that offer's traffic
// across every campaign. Access follows the object's own resource.
//
// Two kinds of events share one timeline:
//   - manual entries (table campaign_changes), written by a person: the
//     intent, and everything the tracker cannot see (bids and creatives in the
//     ad account);
//   - automatic events read from the logs the tracker already keeps — rule
//     firings (campaign_rule_log), rotation passes (stream_rotation_log),
//     state toggles and quick stream actions (audit_logs). They are never
//     copied into campaign_changes: one fact, one place.
//
// Impact (before / after) is counted by CLICK date: conversions are joined to
// the clicks of each window, whenever their postback arrived. That is the
// only honest way to compare CR or approve across a change — counted by
// conversion date, the "after" window would still be collecting the "before"
// window's late approves. The price is that a fresh "after" window is not
// final yet: postbacks for its clicks are still arriving, which the result
// says (after_closed / maturity_hours) instead of hiding.

class CampaignChanges
{
    // entity_type => [table, clicks column, resource of the access map].
    public const ENTITIES = [
        'campaign' => ['campaigns', 'campaign_id', 'campaigns'],
        'offer' => ['offers', 'offer_id', 'offers'],
        'landing' => ['landings', 'landing_id', 'landings'],
        'source' => ['traffic_sources', 'source_id', 'sources'],
    ];

    public const CATEGORIES = ['bid', 'creative', 'landing', 'offer', 'stream', 'budget', 'geo', 'targeting', 'external', 'other'];

    // Before/after windows the UI offers, in hours: 1, 3, 7 days for paid
    // traffic, 14 and 30 for organic / SEO, where a change takes weeks to show.
    public const WINDOWS = [24, 72, 168, 336, 720];

    // Postbacks keep arriving for days; an "after" window younger than this
    // is flagged as still settling.
    public const MATURITY_HOURS = 48;

    public static function ensureTable(PDO $pdo): void
    {
        // campaign_id mirrors entity_id for campaign entries (0 otherwise):
        // the column the first build of migration 93 created, kept so a table
        // made by it upgrades in place.
        $pdo->exec("CREATE TABLE IF NOT EXISTS campaign_changes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            entity_type TEXT NOT NULL DEFAULT 'campaign',
            entity_id INTEGER NOT NULL DEFAULT 0,
            campaign_id INTEGER NOT NULL DEFAULT 0,
            stream_id INTEGER,
            changed_at DATETIME NOT NULL,
            category TEXT NOT NULL DEFAULT 'other',
            title TEXT NOT NULL,
            note TEXT,
            payload_json TEXT,
            source TEXT NOT NULL DEFAULT 'manual',
            user_id INTEGER,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
        $cols = array_column($pdo->query('PRAGMA table_info(campaign_changes)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('entity_type', $cols, true)) {
            $pdo->exec("ALTER TABLE campaign_changes ADD COLUMN entity_type TEXT NOT NULL DEFAULT 'campaign'");
        }
        if (!in_array('entity_id', $cols, true)) {
            $pdo->exec('ALTER TABLE campaign_changes ADD COLUMN entity_id INTEGER NOT NULL DEFAULT 0');
            $pdo->exec("UPDATE campaign_changes SET entity_id = campaign_id WHERE entity_type = 'campaign'");
        }
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_campaign_changes_entity_time ON campaign_changes(entity_type, entity_id, changed_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_campaign_changes_time ON campaign_changes(changed_at)');
    }

    /** Is $type one of ENTITIES? */
    public static function isEntity(string $type): bool
    {
        return isset(self::ENTITIES[$type]);
    }

    /** Does the object exist (archived ones count — their history stays readable)? */
    public static function entityExists(PDO $pdo, string $type, int $id): bool
    {
        if (!self::isEntity($type) || $id <= 0) {
            return false;
        }
        try {
            $st = $pdo->prepare('SELECT 1 FROM ' . self::ENTITIES[$type][0] . ' WHERE id = ? LIMIT 1');
            $st->execute([$id]);
            return (bool) $st->fetchColumn();
        } catch (\Throwable $e) {
            return false;
        }
    }

    // ---- input -------------------------------------------------------------

    /**
     * 'Y-m-d H:i[:s]' (or ISO 'Y-m-dTH:i') in $tz → UTC 'Y-m-d H:i:s'.
     * Empty means now. Null on garbage.
     */
    public static function toUtc(?string $local, string $tz): ?string
    {
        $local = trim((string) $local);
        if ($local === '') {
            return gmdate('Y-m-d H:i:s');
        }
        $local = str_replace('T', ' ', $local);
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $local)) {
            return null;
        }
        if (strlen($local) === 16) {
            $local .= ':00';
        }
        try {
            $dt = new DateTime($local, new DateTimeZone($tz));
        } catch (\Throwable $e) {
            return null;
        }
        $dt->setTimezone(new DateTimeZone('UTC'));
        return $dt->format('Y-m-d H:i:s');
    }

    /** UTC 'Y-m-d H:i:s' → 'Y-m-d H:i:s' in $tz (exact, DST-aware). */
    public static function toLocal(string $utc, string $tz): string
    {
        try {
            $dt = new DateTime($utc, new DateTimeZone('UTC'));
            $dt->setTimezone(new DateTimeZone($tz));
            return $dt->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return $utc;
        }
    }

    /**
     * Validate a save payload. Returns [row, error].
     */
    public static function normalize(array $in, string $tz): array
    {
        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '') {
            return [null, 'title_required'];
        }
        if (mb_strlen($title) > 200) {
            $title = mb_substr($title, 0, 200);
        }
        $category = (string) ($in['category'] ?? 'other');
        if (!in_array($category, self::CATEGORIES, true)) {
            $category = 'other';
        }
        $changedAt = self::toUtc(isset($in['changed_at']) ? (string) $in['changed_at'] : '', $tz);
        if ($changedAt === null) {
            return [null, 'bad_time'];
        }
        // A change cannot be recorded for the future: markers there would
        // claim an impact that has not happened. A minute of clock skew is fine.
        if (strtotime($changedAt . ' UTC') > time() + 60) {
            return [null, 'future_time'];
        }
        $note = trim((string) ($in['note'] ?? ''));
        if (mb_strlen($note) > 4000) {
            $note = mb_substr($note, 0, 4000);
        }
        $payload = $in['payload'] ?? ($in['payload_json'] ?? null);
        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            $payload = is_array($decoded) ? $decoded : null;
        }
        $payloadJson = is_array($payload) && $payload ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null;
        if ($payloadJson !== null && strlen($payloadJson) > 20000) {
            $payloadJson = null;
        }
        $streamId = isset($in['stream_id']) && (int) $in['stream_id'] > 0 ? (int) $in['stream_id'] : null;
        $source = (string) ($in['source'] ?? 'manual');
        if (!in_array($source, ['manual', 'editor'], true)) {
            $source = 'manual';
        }
        return [[
            'stream_id' => $streamId,
            'changed_at' => $changedAt,
            'category' => $category,
            'title' => $title,
            'note' => $note !== '' ? $note : null,
            'payload_json' => $payloadJson,
            'source' => $source,
        ], null];
    }

    // ---- CRUD --------------------------------------------------------------

    /** Insert or update; returns [row, error]. */
    public static function save(PDO $pdo, string $type, int $entityId, array $in, string $tz, ?int $userId): array
    {
        self::ensureTable($pdo);
        [$row, $err] = self::normalize($in, $tz);
        if ($err) {
            return [null, $err];
        }
        // A stream narrows a campaign entry only.
        if ($type !== 'campaign') {
            $row['stream_id'] = null;
        } elseif ($row['stream_id'] !== null) {
            $st = $pdo->prepare('SELECT 1 FROM streams WHERE id = ? AND campaign_id = ?');
            $st->execute([$row['stream_id'], $entityId]);
            if (!$st->fetchColumn()) {
                $row['stream_id'] = null;
            }
        }
        $campaignCol = $type === 'campaign' ? $entityId : 0;
        $id = isset($in['id']) ? (int) $in['id'] : 0;
        if ($id > 0) {
            $st = $pdo->prepare('UPDATE campaign_changes SET stream_id = ?, changed_at = ?, category = ?, title = ?, note = ?,
                    payload_json = COALESCE(?, payload_json), updated_at = CURRENT_TIMESTAMP
                WHERE id = ? AND entity_type = ? AND entity_id = ?');
            $st->execute([$row['stream_id'], $row['changed_at'], $row['category'], $row['title'], $row['note'],
                $row['payload_json'], $id, $type, $entityId]);
            if ($st->rowCount() === 0) {
                return [null, 'not_found'];
            }
        } else {
            $st = $pdo->prepare('INSERT INTO campaign_changes
                (entity_type, entity_id, campaign_id, stream_id, changed_at, category, title, note, payload_json, source, user_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $st->execute([$type, $entityId, $campaignCol, $row['stream_id'], $row['changed_at'], $row['category'], $row['title'],
                $row['note'], $row['payload_json'], $row['source'], $userId]);
            $id = (int) $pdo->lastInsertId();
        }
        return [self::get($pdo, $type, $entityId, $id, $tz), null];
    }

    public static function delete(PDO $pdo, string $type, int $entityId, int $id): bool
    {
        self::ensureTable($pdo);
        $st = $pdo->prepare('DELETE FROM campaign_changes WHERE id = ? AND entity_type = ? AND entity_id = ?');
        $st->execute([$id, $type, $entityId]);
        return $st->rowCount() > 0;
    }

    public static function get(PDO $pdo, string $type, int $entityId, int $id, string $tz): ?array
    {
        $st = $pdo->prepare('SELECT ch.*, u.username AS author, ' . self::nameSql() . ' AS entity_name FROM campaign_changes ch
            LEFT JOIN users u ON u.id = ch.user_id WHERE ch.id = ? AND ch.entity_type = ? AND ch.entity_id = ?');
        $st->execute([$id, $type, $entityId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? self::present($r, $tz) : null;
    }

    /** The object's name, whatever its type. */
    private static function nameSql(): string
    {
        $parts = [];
        foreach (self::ENTITIES as $type => [$table]) {
            $parts[] = "WHEN '$type' THEN (SELECT name FROM $table WHERE id = ch.entity_id)";
        }
        return 'CASE ch.entity_type ' . implode(' ', $parts) . ' END';
    }

    private static function present(array $r, string $tz): array
    {
        $type = (string) ($r['entity_type'] ?? 'campaign');
        $entityId = (int) ($r['entity_id'] ?? $r['campaign_id']);
        $name = isset($r['entity_name']) && $r['entity_name'] !== null ? (string) $r['entity_name'] : null;
        return [
            'id' => (int) $r['id'],
            'kind' => 'manual',
            'entity_type' => $type,
            'entity_id' => $entityId,
            'entity_name' => $name,
            // Campaign entries keep the campaign_* keys the first UI read.
            'campaign_id' => $type === 'campaign' ? $entityId : null,
            'campaign_name' => $type === 'campaign' ? $name : null,
            'stream_id' => $r['stream_id'] !== null ? (int) $r['stream_id'] : null,
            'changed_at' => (string) $r['changed_at'],
            'local_time' => self::toLocal((string) $r['changed_at'], $tz),
            'category' => (string) $r['category'],
            'title' => (string) $r['title'],
            'note' => $r['note'] !== null ? (string) $r['note'] : null,
            'payload' => $r['payload_json'] ? (json_decode((string) $r['payload_json'], true) ?: null) : null,
            'source' => (string) $r['source'],
            'author' => isset($r['author']) && $r['author'] !== null ? (string) $r['author'] : null,
        ];
    }

    // ---- timeline ----------------------------------------------------------

    /**
     * Manual entries of the given objects, and (optionally) the tracker's
     * automatic events of the given campaigns, between two UTC moments,
     * oldest first.
     *
     * @param array $filters entity_type => null (every object of that type the
     *                       caller may see) | int[] (these ids). A type that is
     *                       absent is not included at all.
     */
    public static function timeline(PDO $pdo, array $filters, ?string $fromUtc, ?string $toUtc, string $tz, bool $withAuto, int $limit = 500): array
    {
        self::ensureTable($pdo);
        $limit = max(1, min(2000, $limit));
        [$entWhere, $entParams] = self::entityWhere($filters);
        if ($entWhere === null) {
            return [];
        }
        [$timeWhere, $timeParams] = self::between('ch.changed_at', $fromUtc, $toUtc);
        $sql = "SELECT ch.*, u.username AS author, " . self::nameSql() . " AS entity_name
                  FROM campaign_changes ch
             LEFT JOIN users u ON u.id = ch.user_id
                 WHERE $entWhere $timeWhere
              ORDER BY ch.changed_at DESC, ch.id DESC
                 LIMIT $limit";
        $st = $pdo->prepare($sql);
        $st->execute(array_merge($entParams, $timeParams));
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = self::present($r, $tz);
        }
        if ($withAuto && array_key_exists('campaign', $filters)) {
            $out = array_merge($out, self::autoEvents($pdo, $filters['campaign'], $fromUtc, $toUtc, $tz, $limit));
        }
        usort($out, static fn($a, $b) => strcmp($a['changed_at'], $b['changed_at']) ?: strcmp((string) $a['id'], (string) $b['id']));
        return $out;
    }

    /** [sql, params] OR-ing the filters; sql null when nothing can match. */
    private static function entityWhere(array $filters): array
    {
        $or = [];
        $params = [];
        foreach ($filters as $type => $ids) {
            if (!self::isEntity((string) $type)) {
                continue;
            }
            if ($ids === null) {
                $or[] = 'ch.entity_type = ?';
                $params[] = $type;
                continue;
            }
            $ids = array_values(array_unique(array_filter(array_map('intval', (array) $ids), static fn($v) => $v > 0)));
            if (!$ids) {
                continue;
            }
            $or[] = '(ch.entity_type = ? AND ch.entity_id IN (' . implode(',', array_fill(0, count($ids), '?')) . '))';
            $params[] = $type;
            array_push($params, ...$ids);
        }
        return $or ? ['(' . implode(' OR ', $or) . ')', $params] : [null, []];
    }

    /** Rule firings, rotation passes, state toggles and quick stream actions. */
    public static function autoEvents(PDO $pdo, ?array $campaignIds, ?string $fromUtc, ?string $toUtc, string $tz, int $limit = 500): array
    {
        $out = [];
        $names = self::campaignNames($pdo, $campaignIds);

        // Rules that acted (a notify-only firing changed nothing).
        try {
            [$cw, $cp] = self::inList('campaign_id', $campaignIds);
            [$tw, $tp] = self::between('created_at', $fromUtc, $toUtc);
            $st = $pdo->prepare("SELECT id, campaign_id, rule_name, target_type, target_name, action, message, created_at
                FROM campaign_rule_log WHERE status = 'ok' $cw $tw ORDER BY created_at DESC LIMIT $limit");
            $st->execute(array_merge($cp, $tp));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $title = trim((string) $r['rule_name']) !== '' ? (string) $r['rule_name'] : (string) $r['action'];
                $target = trim((string) $r['target_name']);
                $out[] = self::autoRow('rule', 'rule:' . $r['id'], (int) $r['campaign_id'], $names, (string) $r['created_at'], $tz,
                    $title . ($target !== '' ? ' → ' . $target : ''), (string) ($r['message'] ?? ''), ['action' => $r['action'], 'target_type' => $r['target_type']]);
            }
        } catch (\Throwable $e) {
            // No rules table yet.
        }

        // Rotation optimiser: one pass writes a row per item; one event per pass.
        try {
            [$cw, $cp] = self::inList('campaign_id', $campaignIds);
            [$tw, $tp] = self::between('created_at', $fromUtc, $toUtc);
            $st = $pdo->prepare("SELECT campaign_id, created_at, MIN(id) AS id, COUNT(*) AS items,
                    GROUP_CONCAT(COALESCE(item_name, '') || ' ' || CAST(old_weight AS TEXT) || '→' || CAST(new_weight AS TEXT), '; ') AS detail
                FROM stream_rotation_log WHERE 1 = 1 $cw $tw
                GROUP BY campaign_id, created_at ORDER BY created_at DESC LIMIT $limit");
            $st->execute(array_merge($cp, $tp));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[] = self::autoRow('rotation', 'rotation:' . $r['id'], (int) $r['campaign_id'], $names, (string) $r['created_at'], $tz,
                    'rotation', mb_substr((string) $r['detail'], 0, 500), ['items' => (int) $r['items']]);
            }
        } catch (\Throwable $e) {
            // No rotation table yet.
        }

        // State toggles and quick stream actions (weights, stream on/off).
        try {
            [$cw, $cp] = self::inList('CAST(resource_id AS INTEGER)', $campaignIds);
            [$tw, $tp] = self::between('created_at', $fromUtc, $toUtc);
            $st = $pdo->prepare("SELECT id, resource_id, context, created_at FROM audit_logs
                WHERE resource = 'Campaign' AND action = 'UPDATE'
                  AND (context LIKE 'State:%' OR context LIKE 'campaign_set_%' OR context LIKE 'stream_set_%')
                  $cw $tw ORDER BY created_at DESC LIMIT $limit");
            $st->execute(array_merge($cp, $tp));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ctx = (string) $r['context'];
                $out[] = self::autoRow('action', 'audit:' . $r['id'], (int) $r['resource_id'], $names, (string) $r['created_at'], $tz,
                    mb_substr($ctx, 0, 200), '', null);
            }
        } catch (\Throwable $e) {
            // audit_logs missing: nothing to add.
        }
        return $out;
    }

    private static function autoRow(string $source, string $key, int $campaignId, array $names, string $utc, string $tz, string $title, string $note, ?array $payload): array
    {
        return [
            'id' => $key,
            'kind' => 'auto',
            'entity_type' => 'campaign',
            'entity_id' => $campaignId,
            'entity_name' => $names[$campaignId] ?? null,
            'campaign_id' => $campaignId,
            'campaign_name' => $names[$campaignId] ?? null,
            'stream_id' => null,
            'changed_at' => $utc,
            'local_time' => self::toLocal($utc, $tz),
            'category' => 'auto',
            'title' => $title,
            'note' => $note !== '' ? $note : null,
            'payload' => $payload,
            'source' => $source,
            'author' => null,
        ];
    }

    private static function campaignNames(PDO $pdo, ?array $ids): array
    {
        try {
            [$w, $p] = self::inList('id', $ids);
            $st = $pdo->prepare("SELECT id, name FROM campaigns WHERE 1 = 1 $w");
            $st->execute($p);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(int) $r['id']] = (string) $r['name'];
            }
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    private static function inList(string $col, ?array $ids): array
    {
        if ($ids === null) {
            return ['', []];
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) {
            return [' AND 1 = 0', []];
        }
        return [' AND ' . $col . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids];
    }

    private static function between(string $col, ?string $fromUtc, ?string $toUtc): array
    {
        $w = '';
        $p = [];
        if ($fromUtc) {
            $w .= " AND $col >= ?";
            $p[] = $fromUtc;
        }
        if ($toUtc) {
            $w .= " AND $col <= ?";
            $p[] = $toUtc;
        }
        return [$w, $p];
    }

    // ---- impact ------------------------------------------------------------

    /**
     * Raw numbers of one object (optionally one stream of a campaign) for
     * clicks in [fromUtc, toUtc), conversions joined to those clicks whatever
     * their arrival time.
     */
    public static function windowMetrics(PDO $pdo, string $type, int $entityId, ?int $streamId, string $fromUtc, string $toUtc): array
    {
        $col = 'cl.' . self::ENTITIES[$type][1];
        $agg = orbitraConversionAggregateSql('payout');
        $safe = orbitraSafePagePredicate('cl.');
        $streamWhere = ($streamId && $type === 'campaign') ? ' AND cl.stream_id = ?' : '';
        $sql = "SELECT COUNT(cl.id) AS clicks,
                       COALESCE(SUM(cl.cost), 0) AS cost,
                       COALESCE(SUM(cva.cnt_any), 0) AS conversions,
                       COALESCE(SUM(cva.cnt_sale), 0) AS sales,
                       COALESCE(SUM(cva.cnt_hold), 0) AS leads,
                       COALESCE(SUM(cva.rev_all), 0) AS revenue,
                       COALESCE(SUM(cva.rev_sale), 0) AS revenue_confirmed
                  FROM clicks cl
             LEFT JOIN $agg cva ON cva.click_id = cl.id
                 WHERE $col = ? AND cl.created_at >= ? AND cl.created_at < ? AND $safe $streamWhere";
        $params = [$entityId, $fromUtc, $toUtc];
        if ($streamWhere) {
            $params[] = $streamId;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $clicks = (int) ($row['clicks'] ?? 0);
        $cost = (float) ($row['cost'] ?? 0);
        $conv = (int) ($row['conversions'] ?? 0);
        $sales = (int) ($row['sales'] ?? 0);
        $revenue = (float) ($row['revenue'] ?? 0);
        $profit = $revenue - $cost;
        return [
            'clicks' => $clicks,
            'conversions' => $conv,
            'leads' => (int) ($row['leads'] ?? 0),
            'sales' => $sales,
            'cost' => round($cost, 4),
            'revenue' => round($revenue, 4),
            'profit' => round($profit, 4),
            'cr' => $clicks > 0 ? round($conv / $clicks * 100, 4) : 0.0,
            'approve' => $conv > 0 ? round($sales / $conv * 100, 4) : null,
            'epc' => $clicks > 0 ? round($revenue / $clicks, 6) : 0.0,
            'cpc' => $clicks > 0 ? round($cost / $clicks, 6) : 0.0,
            'roi' => $cost > 0 ? round($profit / $cost * 100, 4) : null,
        ];
    }

    /**
     * Before / after one change. Each window is $hours long, clipped at the
     * neighbouring manual change so two changes in a row do not blend, and
     * the "after" window is clipped at now.
     *
     * @param array $change a row as present() returns it (manual)
     * @param string[] $neighbours UTC moments of the campaign's other manual changes
     */
    public static function impactFor(PDO $pdo, array $change, int $hours, array $neighbours, ?int $now = null): array
    {
        $now = $now ?? time();
        $t = strtotime($change['changed_at'] . ' UTC');
        $prev = null;
        $next = null;
        foreach ($neighbours as $n) {
            $nt = strtotime($n . ' UTC');
            if ($nt < $t && ($prev === null || $nt > $prev)) {
                $prev = $nt;
            }
            if ($nt > $t && ($next === null || $nt < $next)) {
                $next = $nt;
            }
        }
        $beforeFrom = $t - $hours * 3600;
        $beforeClipped = false;
        if ($prev !== null && $prev > $beforeFrom) {
            $beforeFrom = $prev;
            $beforeClipped = true;
        }
        // Nor before the traffic began: a 30-day window over a campaign with
        // 6 days of clicks would spread 6 days of volume over 30 and make
        // every per-hour figure "before" five times too small.
        $type = (string) ($change['entity_type'] ?? 'campaign');
        $entityId = (int) ($change['entity_id'] ?? $change['campaign_id']);
        $firstClick = self::firstClickAt($pdo, $type, $entityId,
            !empty($change['stream_id']) ? (int) $change['stream_id'] : null, gmdate('Y-m-d H:i:s', $beforeFrom));
        if ($firstClick !== null && $firstClick > $beforeFrom && $firstClick < $t) {
            $beforeFrom = $firstClick;
            $beforeClipped = true;
        }
        $afterTo = $t + $hours * 3600;
        $afterClipped = false;
        if ($next !== null && $next < $afterTo) {
            $afterTo = $next;
            $afterClipped = true;
        }
        $afterClosed = $afterTo <= $now;
        if (!$afterClosed) {
            $afterTo = $now;
        }
        $fmt = static fn(int $ts) => gmdate('Y-m-d H:i:s', $ts);
        $streamId = $change['stream_id'] ?? null;
        $sid = $streamId ? (int) $streamId : null;
        $before = self::windowMetrics($pdo, $type, $entityId, $sid, $fmt($beforeFrom), $fmt($t));
        $after = self::windowMetrics($pdo, $type, $entityId, $sid, $fmt($t), $fmt(max($t, $afterTo)));

        $beforeHours = max(0.0, ($t - $beforeFrom) / 3600);
        $afterHours = max(0.0, ($afterTo - $t) / 3600);
        $deltas = [];
        foreach (['clicks', 'conversions', 'sales', 'cost', 'revenue', 'profit'] as $k) {
            // Volumes compare per hour: windows clipped to different lengths
            // would otherwise read as a drop or a jump.
            $b = $beforeHours > 0 ? $before[$k] / $beforeHours : null;
            $a = $afterHours > 0 ? $after[$k] / $afterHours : null;
            $deltas[$k] = self::pct($b, $a);
        }
        foreach (['cr', 'approve', 'epc', 'cpc', 'roi'] as $k) {
            $deltas[$k] = $k === 'roi'
                ? (($before[$k] !== null && $after[$k] !== null) ? round($after[$k] - $before[$k], 2) : null) // points
                : self::pct($before[$k], $after[$k]);
        }
        // No traffic on either side (a landing nobody visited in the window):
        // no delta means anything — not even "0%".
        $noData = $before['clicks'] === 0 && $after['clicks'] === 0;
        if ($noData) {
            $deltas = array_fill_keys(array_keys($deltas), null);
        }
        $maturity = ($now - $afterTo) / 3600;
        return [
            'change_id' => $change['id'],
            'window_hours' => $hours,
            'before' => $before + ['from' => $fmt($beforeFrom), 'to' => $fmt($t), 'hours' => round($beforeHours, 2), 'clipped' => $beforeClipped],
            'after' => $after + ['from' => $fmt($t), 'to' => $fmt($afterTo), 'hours' => round($afterHours, 2), 'clipped' => $afterClipped],
            'delta' => $deltas,
            'after_closed' => $afterClosed,
            // Hours since the after window ended: below MATURITY_HOURS its
            // postbacks are still arriving and approves are understated.
            'maturity_hours' => $afterClosed ? round($maturity, 1) : 0.0,
            'settling' => !$noData && (!$afterClosed || $maturity < self::MATURITY_HOURS),
            // Too few events for a delta to mean anything.
            'low_sample' => !$noData && (min($before['clicks'], $after['clicks']) < 100 || min($before['conversions'], $after['conversions']) < 5),
            'no_data' => $noData,
        ];
    }

    /** Unix time of the object's first click at or after $fromUtc, or null. */
    private static function firstClickAt(PDO $pdo, string $type, int $entityId, ?int $streamId, string $fromUtc): ?int
    {
        $col = self::ENTITIES[$type][1];
        $useStream = $streamId && $type === 'campaign';
        $sql = "SELECT MIN(created_at) FROM clicks WHERE $col = ? AND created_at >= ?" . ($useStream ? ' AND stream_id = ?' : '');
        $st = $pdo->prepare($sql);
        $st->execute($useStream ? [$entityId, $fromUtc, $streamId] : [$entityId, $fromUtc]);
        $v = $st->fetchColumn();
        return $v ? (int) strtotime($v . ' UTC') : null;
    }

    private static function pct($before, $after): ?float
    {
        if ($before === null || $after === null) {
            return null;
        }
        $before = (float) $before;
        $after = (float) $after;
        if (abs($before) < 1e-9) {
            return abs($after) < 1e-9 ? 0.0 : null;
        }
        return round(($after - $before) / abs($before) * 100, 2);
    }

    /** Impact of every manual change of one object (newest first). */
    public static function impactTable(PDO $pdo, string $type, int $entityId, int $hours, string $tz, int $limit = 100): array
    {
        return self::impactOverview($pdo, [$type => [$entityId]], $hours, $tz, $limit);
    }

    /**
     * Impact of the newest manual changes across the filtered objects — the
     * report's "Impact" table. Neighbour clipping stays per object: a change
     * to offer A never cuts the window of a change to campaign B.
     */
    public static function impactOverview(PDO $pdo, array $filters, int $hours, string $tz, int $limit = 50): array
    {
        self::ensureTable($pdo);
        [$entWhere, $entParams] = self::entityWhere($filters);
        if ($entWhere === null) {
            return [];
        }
        $limit = max(1, min(500, $limit));
        $st = $pdo->prepare("SELECT ch.*, u.username AS author, " . self::nameSql() . " AS entity_name FROM campaign_changes ch
            LEFT JOIN users u ON u.id = ch.user_id
            WHERE $entWhere ORDER BY ch.changed_at DESC, ch.id DESC LIMIT $limit");
        $st->execute($entParams);
        $rows = array_map(static fn($r) => self::present($r, $tz), $st->fetchAll(PDO::FETCH_ASSOC));
        if (!$rows) {
            return [];
        }
        // Neighbours: every manual change of the same object, not only the
        // ones in this page of results.
        $moments = [];
        $nb = $pdo->prepare('SELECT changed_at FROM campaign_changes WHERE entity_type = ? AND entity_id = ?');
        foreach ($rows as $r) {
            $k = $r['entity_type'] . ':' . $r['entity_id'];
            if (!isset($moments[$k])) {
                $nb->execute([$r['entity_type'], $r['entity_id']]);
                $moments[$k] = $nb->fetchAll(PDO::FETCH_COLUMN);
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['change' => $r, 'impact' => self::impactFor($pdo, $r, $hours, $moments[$r['entity_type'] . ':' . $r['entity_id']])];
        }
        return $out;
    }

}
