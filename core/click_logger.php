<?php
// core/click_logger.php
//
// Shared click-logging module used by all three entry points:
// - index.php (main click handler)
// - click.php (lightweight click handler for integrations)
// - core/click_api.php (Keitaro-compatible Click API)
//
// Extracts the duplicated INSERT logic into one place to prevent drift.
// The three paths have differences in prefetch and debounce handling - those
// differences are preserved by the parameterised functions below.

require_once __DIR__ . '/CloakDetector.php';
require_once __DIR__ . '/Device.php';

if (!function_exists('logCloakEvent')) {
    /**
     * Post-mortem cloak event line in the PHP error log. Kept next to the
     * shared click logger so core/click_api.php (which never passes through
     * index.php's definitions on its router entry) can call it too.
     */
    function logCloakEvent($stage, $campaignId, $streamId, array $visitor, array $reasons, $sensitivity)
    {
        $clean = static function ($value) {
            return preg_replace('/[\r\n]+/', ' ', (string) $value);
        };
        error_log(sprintf(
            'Orbitra cloak [campaign=%s stream=%s]: stage=%s ip=%s asn=%s isp=%s proxy=%s provider=%s ua=%.80s reasons=[%s] sensitivity=%s',
            $clean($campaignId),
            $clean($streamId),
            $clean($stage),
            $clean($visitor['ip'] ?? ''),
            $clean($visitor['asn'] ?? ''),
            $clean($visitor['isp'] ?? ''),
            $clean($visitor['proxy_type'] ?? ''),
            $clean($visitor['proxy_provider'] ?? ''),
            $clean($visitor['user_agent'] ?? ''),
            implode(', ', array_map($clean, $reasons)),
            $clean($sensitivity)
        ));
    }
}

/**
 * Build the complete click row array for INSERT.
 *
 * Single source of truth for the clicks table schema. Any new column
 * must be added here to be persisted by all entry points.
 *
 * @param array $ctx Context containing:
 *   - click_id: string UUID
 *   - campaign_id: int
 *   - offer_id: int|null (0 becomes null for foreign key safety)
 *   - stream_id: int|null
 *   - source_id: int|null
 *   - landing_id: int|null
 *   - ip: string
 *   - user_agent: string
 *   - referer: string
 *   - country: string (full country name)
 *   - country_code: string (ISO code)
 *   - region: string
 *   - city: string
 *   - latitude: float|null
 *   - longitude: float|null
 *   - zipcode: string
 *   - timezone: string
 *   - device_type: string
 *   - os: string
 *   - browser: string
 *   - language: string
 *   - accept_language_raw: string
 *   - parameters_json: string
 *   - cloak_verdict: string|null (W1: 'money', 'passive_safe', 'targeting_safe', 'js_safe')
 *   - cloak_reasons: string|null (W1: comma-separated reason codes)
 *   - is_safe_page: int (W1: 1 if safe page, 0 otherwise)
 *   - isp: string|null (W1: ISP from geo lookup)
 *   - asn: string|null (W1: ASN with 'AS' prefix)
 *   - proxy_type: string|null (W1: IP2Proxy proxy type)
 *   - cloak_sensitivity: string|null (W1: sensitivity level)
 * @return array Column => value map for INSERT
 */
/**
 * A Host header as a storable domain: lower-case, port and trailing dot
 * dropped, '' for anything that is not a plain hostname or IP (the header is
 * visitor-controlled).
 */
function orbitraNormalizeClickDomain(string $host): string
{
    $host = strtolower(trim($host));
    $host = preg_replace('/:\d+$/', '', $host);
    $host = rtrim((string) $host, '.');
    if ($host === '' || strlen($host) > 253 || !preg_match('/^[a-z0-9.\-]+$/', $host)) {
        return '';
    }
    return $host;
}

function orbitraBuildClickRow(array $ctx): array
{
    // Foreign key safety: offer_id must be NULL, not 0, for the foreign key
    $offerId = isset($ctx['offer_id']) && $ctx['offer_id'] > 0 ? (int) $ctx['offer_id'] : null;

    $row = [
        'id' => (string) ($ctx['click_id'] ?? ''),
        'campaign_id' => (int) ($ctx['campaign_id'] ?? 0),
        'offer_id' => $offerId,
        'stream_id' => isset($ctx['stream_id']) ? (int) $ctx['stream_id'] : null,
        'source_id' => isset($ctx['source_id']) ? (int) $ctx['source_id'] : null,
        'landing_id' => isset($ctx['landing_id']) ? (int) $ctx['landing_id'] : null,
        'ip' => (string) ($ctx['ip'] ?? ''),
        'user_agent' => (string) ($ctx['user_agent'] ?? ''),
        'ua_hash' => orbitraUaHash((string) ($ctx['user_agent'] ?? '')),
        'referer' => (string) ($ctx['referer'] ?? ''),
        'country' => (string) ($ctx['country'] ?? ''),
        'country_code' => (string) ($ctx['country_code'] ?? ''),
        'region' => (string) ($ctx['region'] ?? ''),
        'city' => (string) ($ctx['city'] ?? ''),
        'latitude' => isset($ctx['latitude']) ? (float) $ctx['latitude'] : null,
        'longitude' => isset($ctx['longitude']) ? (float) $ctx['longitude'] : null,
        'zipcode' => (string) ($ctx['zipcode'] ?? ''),
        'timezone' => (string) ($ctx['timezone'] ?? ''),
        'device_type' => (string) ($ctx['device_type'] ?? ''),
        'os' => (string) ($ctx['os'] ?? ''),
        'browser' => (string) ($ctx['browser'] ?? ''),
        'language' => (string) ($ctx['language'] ?? ''),
        'accept_language_raw' => (string) ($ctx['accept_language_raw'] ?? ''),
        'parameters_json' => (string) ($ctx['parameters_json'] ?? ''),
        // W1: Cloak observability columns
        'cloak_verdict' => isset($ctx['cloak_verdict']) ? (string) $ctx['cloak_verdict'] : null,
        'cloak_reasons' => isset($ctx['cloak_reasons']) ? (string) $ctx['cloak_reasons'] : null,
        'is_safe_page' => isset($ctx['is_safe_page']) ? (int) $ctx['is_safe_page'] : 0,
        'isp' => isset($ctx['isp']) ? (string) $ctx['isp'] : null,
        'asn' => isset($ctx['asn']) ? (string) $ctx['asn'] : null,
        'proxy_type' => isset($ctx['proxy_type']) ? (string) $ctx['proxy_type'] : null,
        'cloak_sensitivity' => isset($ctx['cloak_sensitivity']) ? (string) $ctx['cloak_sensitivity'] : null,
    ];
    // Sent to a non-catalog URL (stream Direct URL): counts as an offer click
    // in the reports (migration 53). Only written when set, so writers and
    // tests that predate the column keep inserting unchanged rows.
    if (!empty($ctx['direct_offer']) && $offerId === null) {
        $row['direct_offer'] = 1;
    }
    // The tracker host the click arrived on (migration 59). Same "only when
    // set" rule: writers that do not know the host (Click API, CRM imports)
    // and test schemas without the column insert unchanged rows.
    $domain = orbitraNormalizeClickDomain((string) ($ctx['domain'] ?? ''));
    if ($domain !== '') {
        $row['domain'] = $domain;
    }
    // The ad-level platform id, copied out of parameters_json into an indexed
    // column (migration 63) so the creative library can aggregate by ad
    // without json_extract over every click. First real value from the same
    // candidate list CostImporter::DEFAULT_KEYS matches on — an unreplaced
    // macro (__CID__, {{ad.id}}) is skipped, not stored.
    $adRef = orbitraClickAdRef((string) ($ctx['parameters_json'] ?? ''));
    if ($adRef !== '') {
        $row['ad_ref'] = $adRef;
    }
    // The click's price sent by the traffic source (cost={cost} in the link).
    // Reports sum this column, not the stored parameters. An imported or
    // manually entered spend overwrites it later. "Only when set" again.
    // Without one, the campaign's own price (core/CampaignCost.php).
    $cost = orbitraClickCost((string) ($ctx['parameters_json'] ?? ''));
    if ($cost <= 0 && (float) ($ctx['campaign']['cost_value'] ?? 0) > 0) {
        require_once __DIR__ . '/CampaignCost.php';
        $cost = orbitraCampaignClickCost($ctx['campaign'], isset($ctx['uniq_campaign']) ? (int) $ctx['uniq_campaign'] : null);
    }
    if ($cost > 0) {
        $row['cost'] = $cost;
    }
    // External PWA builder (stage 4.1): which service this click left for —
    // the /eflow/<campaign> return and the {eid} postback key on it. Same
    // "only when set" rule as domain/ad_ref.
    if (!empty($ctx['external_pwa_id'])) {
        $row['external_pwa_id'] = (int) $ctx['external_pwa_id'];
    }
    // Mobile operator / connection type (migration 80). "Only when set" again:
    // they exist only where a source for them is installed, and test schemas
    // without the columns keep inserting unchanged rows.
    foreach (['carrier', 'connection_type'] as $networkColumn) {
        $networkValue = trim((string) ($ctx[$networkColumn] ?? ''));
        if ($networkValue !== '') {
            $row[$networkColumn] = mb_substr($networkValue, 0, 120);
        }
    }
    // Honesty flags (is_bot / is_proxy / uniq_*) — computed BEFORE the insert
    // (orbitraComputeClickFlags) so the click is one commit and one set of
    // pages in the WAL instead of INSERT + a second full UPDATE. "Only when
    // set" again: writers that do not compute them (Click API, CRM imports,
    // older test schemas) keep inserting unchanged rows.
    foreach (['is_bot', 'is_proxy', 'uniq_campaign', 'uniq_stream', 'uniq_global'] as $flagColumn) {
        if (isset($ctx[$flagColumn])) {
            $row[$flagColumn] = (int) $ctx[$flagColumn];
        }
    }
    return $row;
}

/**
 * The ad id a click's parameters carry, '' when they carry none — see
 * orbitraBuildClickRow(). Candidate order mirrors CostImporter's ad level;
 * keep the two lists in step (a key never captured here can never be joined).
 */
function orbitraClickAdRef(string $parametersJson): string
{
    if ($parametersJson === '') {
        return '';
    }
    $params = json_decode($parametersJson, true);
    if (!is_array($params)) {
        return '';
    }
    foreach (['ad_id', 'creative_id', 'creative'] as $key) {
        $value = trim((string) ($params[$key] ?? ''));
        if ($value === '' || strpos($value, '__') !== false || strpos($value, '{') !== false || strpos($value, '}') !== false) {
            continue;
        }
        return $value;
    }
    return '';
}

/**
 * The price of one click its `cost` parameter carries, in the tracker's
 * currency (no rate lookup here: that may go to the network, and this is the
 * redirect path). "0,11" is read as 0.11. An unreplaced macro ({cost}), a
 * negative or an absurd value counts as no cost: the link is public, and one
 * forged click must not ruin a report.
 */
function orbitraClickCost(string $parametersJson): float
{
    $params = $parametersJson !== '' ? json_decode($parametersJson, true) : null;
    $raw = is_array($params) ? ($params['cost'] ?? null) : null;
    if (!is_scalar($raw)) {
        return 0.0;
    }
    $raw = str_replace(',', '.', trim((string) $raw));
    if (preg_match('/^\d{1,6}(\.\d+)?$/', $raw) !== 1 && preg_match('/^\.\d+$/', $raw) !== 1) {
        return 0.0;
    }
    $cost = (float) $raw;
    return $cost <= 10000 ? $cost : 0.0;
}

/**
 * Whether a failure looks like a transient SQLite lock (SQLITE_BUSY /
 * SQLITE_LOCKED, surfaced as "database is locked" / "database table is
 * locked") rather than a permanent data error. Only these are retried:
 * busy_timeout already queues the writer for 5s (web) / 30s (cli) before
 * giving up, so a retry pays off only when the holder released the lock
 * right around the timeout — a constraint violation would fail identically
 * every time.
 */
function orbitraIsSqliteLockError(\Throwable $e): bool
{
    $msg = (string) $e->getMessage();
    return stripos($msg, 'database is locked') !== false
        || stripos($msg, 'database table is locked') !== false;
}

/**
 * The click id — UUIDv7 (48-bit unix_ms timestamp + version 7 + random tail),
 * the same 36-char shape as the uuid4 it replaced. Time-ordered ids append
 * to the right edge of the clicks PK index instead of landing on random
 * pages: measured 0.79 → 0.014 distinct dirty PK pages per click on a
 * 2M-row base (docs/loadtest-2026-11/DIAG-RANDOM-WRITES.md, ТЗ 1.9.8).
 * The single generator for EVERY entry point — index.php, click.php,
 * core/click_api.php and the tests all call this one. Old uuid4 rows are
 * never touched; a mixed-history index keeps working because every NEW
 * insert lands in the monotonic right edge.
 */
function orbitraGenerateClickId(): string
{
    try {
        $rand = random_bytes(10);
    } catch (\Exception $e) {
        // Fallback if random_bytes fails (rare)
        $rand = openssl_random_pseudo_bytes(10);
    }
    $ms = (int) (microtime(true) * 1000);
    // 6 bytes of big-endian millisecond timestamp + 10 random bytes; pack('J')
    // yields 8 bytes, the top two of which are zero for any realistic clock.
    $bytes = substr(pack('J', $ms), 2) . $rand;
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x70); // version 7
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80); // variant 10xx
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}

/**
 * crc32 of a user agent — the compact (ip, ua) probe key behind
 * idx_clicks_ip_ua_created (load ТЗ, acceptance blocker 2). A full
 * (ip, user_agent, created_at) index stores the whole agent string and grows
 * to ~40% of the clicks table; the 4-byte hash keeps it at a third of that.
 * Every probe still compares the exact user_agent column, so a crc32
 * collision can only cost a few candidate rows, never a wrong verdict.
 */
function orbitraUaHash(string $userAgent): int
{
    return crc32($userAgent);
}

/**
 * The id of the most recent click with this exact ip + user agent inside the
 * window — or null. Two probes, both driven by idx_clicks_ip_ua_created
 * (ip, ua_hash, created_at):
 *
 *   1. hashed rows — ua_hash = crc32(ua), exact seek, scope in SQL;
 *   2. rows written before migration 55 (ua_hash IS NULL). The scope filter
 *      deliberately stays OUT of that SQL: with a campaign_id equality in
 *      the query the planner can pick idx_clicks_campaign_created and range
 *      over the campaign's whole window — the very scan this exists to end —
 *      for as long as legacy rows remain inside it (roughly the uniqueness
 *      horizon after an upgrade). Without the scope the seek returns the
 *      visitor's own handful of NULL-hash rows (usually none) and the scope
 *      is checked here in PHP.
 *
 * Without the index both probes still run — as the old range scans, which is
 * what the hash index exists to end. Returns on the first hit and closes
 * every cursor it opens — see orbitraFindUniquenessConflict() for why an
 * open cursor breaks the INSERT that may follow.
 *
 * @param array $scope column => value pairs, e.g. ['campaign_id' => 5],
 *        [] for the global probe
 * @param string $timeCond "created_at >= ?" (with $timeBound) or an inline
 *        SQLite expression such as "created_at >= datetime('now', '-2 seconds')"
 *        (with $timeBound = null)
 */
function orbitraUaMatchFindId(PDO $pdo, array $scope, string $ip, string $userAgent, string $timeCond, ?string $timeBound, string $excludeId = ''): ?string
{
    $hashedConds = ['ip = ?', 'ua_hash = ?', 'user_agent = ?', $timeCond];
    $hashedParams = [$ip, orbitraUaHash($userAgent), $userAgent];
    if ($timeBound !== null) {
        $hashedParams[] = $timeBound;
    }
    foreach ($scope as $scopeColumn => $scopeValue) {
        $hashedConds[] = "$scopeColumn = ?";
        $hashedParams[] = $scopeValue;
    }
    if ($excludeId !== '') {
        $hashedConds[] = 'id != ?';
        $hashedParams[] = $excludeId;
    }
    // INDEXED BY (see orbitraClicksIpIndexHint): without sqlite_stat1 the
    // planner may prefer campaign_created for the scoped variants — a range
    // scan of the whole window on a one-campaign tracker (stand incident
    // 2026-11-21). The hint chain falls back to ip_created while ip_ua is
    // still being built; both serve ip=? as the leading term.
    $stmt = $pdo->prepare('SELECT id FROM clicks' . orbitraClicksIpIndexHint($pdo) . ' WHERE ' . implode(' AND ', $hashedConds) . ' LIMIT 1');
    $stmt->execute($hashedParams);
    $id = $stmt->fetchColumn();
    $stmt->closeCursor();
    if ($id !== false) {
        return (string) $id;
    }

    // Legacy rows: seek by ip + NULL hash only, scope in PHP.
    $legacyConds = ['ip = ?', 'ua_hash IS NULL', 'user_agent = ?', $timeCond];
    $legacyParams = [$ip, $userAgent];
    if ($timeBound !== null) {
        $legacyParams[] = $timeBound;
    }
    $stmt = $pdo->prepare('SELECT id, campaign_id, stream_id FROM clicks' . orbitraClicksIpIndexHint($pdo) . ' WHERE ' . implode(' AND ', $legacyConds));
    $stmt->execute($legacyParams);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    foreach ($rows as $row) {
        if ($excludeId !== '' && (string) $row['id'] === $excludeId) {
            continue;
        }
        foreach ($scope as $scopeColumn => $scopeValue) {
            if ((string) ($row[$scopeColumn] ?? '') !== (string) $scopeValue) {
                continue 2;
            }
        }
        return (string) $row['id'];
    }
    return null;
}

/** Boolean convenience wrapper over orbitraUaMatchFindId(). */
function orbitraUaMatchExists(PDO $pdo, array $scope, string $ip, string $userAgent, string $timeCond, ?string $timeBound, string $excludeId = ''): bool
{
    return orbitraUaMatchFindId($pdo, $scope, $ip, $userAgent, $timeCond, $timeBound, $excludeId) !== null;
}

/**
 * One batched step of the ua_hash backfill for rows written before
 * migration 55 (acceptance round 2, blocker 4). Without it the NULL-hash
 * probes stay slow on installs with mobile traffic until every legacy row
 * ages out of its uniqueness window — up to a day or more.
 *
 * Only rows inside the widest possible uniqueness window are hashed: a probe
 * never looks further back than that, so older NULL-hash rows can never be
 * matched and are not worth rewriting. Batches advance by rowid with the
 * marker kept in settings (clicks_ua_backfill_rowid) — a repeated
 * "LIMIT over ua_hash IS NULL" would rescan the window from the start on
 * every batch, since the table has no index on that column by design.
 *
 * Hashing runs in PHP through orbitraUaHash() — the exact function the
 * writers use. Computing crc32 inside SQLite (a registered function) stores
 * a 32-bit sign-truncated integer on some PDO builds, and a probe carrying
 * the positive PHP crc32 would never match it. Each batch commits on its
 * own, so click writers never wait longer than one batch. The caller (the
 * click spool worker) runs this with a per-tick time budget and lets the
 * next tick continue where the marker stands; when a step finds nothing
 * left, it deletes the marker and the caller flips the state flag to done.
 *
 * @return int rows hashed during this step
 */
function orbitraBackfillUaHashStep(PDO $pdo, float $budgetSeconds = 40.0, int $batchRows = 5000): int
{
    $maxHours = 24;
    try {
        $widest = $pdo->query('SELECT MAX(uniqueness_hours) FROM campaigns')->fetchColumn();
        if ($widest !== null && (int) $widest > 0) {
            $maxHours = max(24, min((int) $widest, 744));
        }
    } catch (\Throwable $e) {
        // No campaigns table (never on a migrated install) — default window.
    }
    $windowStart = gmdate('Y-m-d H:i:s', time() - $maxHours * 3600);

    $lastRowid = (int) ($pdo->query("SELECT value FROM settings WHERE key = 'clicks_ua_backfill_rowid'")->fetchColumn() ?: 0);

    $select = $pdo->prepare('SELECT rowid, user_agent FROM clicks WHERE rowid > ? AND created_at >= ? AND ua_hash IS NULL ORDER BY rowid LIMIT ?');
    $update = $pdo->prepare('UPDATE clicks SET ua_hash = ? WHERE rowid = ?');
    $marker = $pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('clicks_ua_backfill_rowid', ?)");
    $markerDone = static function () use ($pdo): void {
        $pdo->prepare("DELETE FROM settings WHERE key = 'clicks_ua_backfill_rowid'")->execute();
    };

    $startedAt = microtime(true);
    $hashed = 0;
    while ((microtime(true) - $startedAt) < $budgetSeconds) {
        $select->execute([$lastRowid, $windowStart, $batchRows]);
        $rows = $select->fetchAll(PDO::FETCH_ASSOC);
        $select->closeCursor();
        if (!$rows) {
            // Walked past every in-window legacy row — the backfill is done.
            $markerDone();
            return $hashed;
        }
        $pdo->beginTransaction();
        try {
            foreach ($rows as $row) {
                $update->execute([orbitraUaHash((string) $row['user_agent']), (int) $row['rowid']]);
                $hashed++;
            }
            $lastRowid = (int) end($rows)['rowid'];
            $marker->execute([(string) $lastRowid]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        if (count($rows) < $batchRows) {
            $markerDone();
            return $hashed;
        }
    }
    return $hashed;
}

/**
 * Campaign uniqueness check for the click path (index.php).
 *
 * This is the inline SELECT the router used to run, moved here so the read
 * cursor is closed before returning. A single-row ->fetch() that FINDS a row
 * leaves the statement open, and an open statement holds a WAL read snapshot:
 * the click INSERT later in the same request then fails immediately with
 * SQLITE_BUSY_SNAPSHOT ("database is locked") the moment any other writer
 * commits in between — busy_timeout does not apply to that error, so the
 * click went to the spool for up to a minute. Only returning visitors were
 * affected: for unique visitors the SELECT runs to completion (no row) and
 * releases the snapshot by itself.
 *
 * IP_UA campaigns probe the (ip, ua_hash) index — see orbitraUaMatchFindId();
 * scanning every click of a busy carrier IP and comparing agents row by row
 * used to cost seconds per click.
 *
 * @param int $uniquenessHours Campaign uniqueness window in hours (> 0)
 * @param string $uniquenessMethod 'IP' or 'IP_UA'
 */
/**
 * The INDEXED BY suffix that pins ip-leading probes to an ip-leading index.
 *
 * Without sqlite_stat1 the planner estimates idx_clicks_campaign_created
 * (campaign_id=?, created_at>?) cheaper than any ip index (ip=?) for the
 * IP-only uniqueness/flags probes — on a one-campaign tracker that is the
 * whole 24 h window scanned per click (the 2026-11-21 stand incident:
 * 0/144k successful responses at 480 rps, 100% CPU). The hint makes the
 * choice deterministic; the chain prefers the surviving index of the
 * migration-84 handoff (ip_ua once built, ip_created while it is pending)
 * and re-probes on a prepare miss (the spool worker can flip the pair
 * between requests on a persistent connection). Cached per PDO handle.
 */
function orbitraClicksIpIndexHint(PDO $pdo): string
{
    static $cache = null;
    $cache ??= new WeakMap();
    if (isset($cache[$pdo])) {
        return $cache[$pdo];
    }
    foreach(['idx_clicks_ip_ua_created', 'idx_clicks_ip_created'] as $candidate) {
        try {
            $probe = $pdo->prepare("SELECT 1 FROM clicks INDEXED BY {$candidate} LIMIT 0");
            $probe->execute();
            $probe->closeCursor();
            return $cache[$pdo] = " INDEXED BY {$candidate}";
        } catch (\Throwable $e) {
            // not built (yet) — try the other side of the handoff
        }
    }
    return $cache[$pdo] = '';
}
function orbitraFindUniquenessConflict(PDO $pdo, int $campaignId, string $ip, string $userAgent, int $uniquenessHours, string $uniquenessMethod): bool
{
    $timeAgo = date('Y-m-d H:i:s', time() - ($uniquenessHours * 3600));
    if ($uniquenessMethod !== 'IP_UA') {
        // IP-only: the first click of this IP inside the window settles it —
        // always through an ip-leading index, pinned with INDEXED BY (see
        // orbitraClicksIpIndexHint): without sqlite_stat1 the planner prefers
        // idx_clicks_campaign_created (two constrained terms) over any ip
        // index (one term), which on a one-campaign tracker scans the whole
        // 24 h window per click — the stand incident of 2026-11-21.
        $stmt = $pdo->prepare("SELECT id FROM clicks" . orbitraClicksIpIndexHint($pdo) . " WHERE ip = ? AND created_at >= ? AND campaign_id = ? LIMIT 1");
        $stmt->execute([$ip, $timeAgo, $campaignId]);
        $found = (bool) $stmt->fetch();
        $stmt->closeCursor();
        return $found;
    }
    return orbitraUaMatchExists($pdo, ['campaign_id' => $campaignId], $ip, $userAgent, 'created_at >= ?', $timeAgo);
}

/**
 * Keitaro-compatible "exit" visit (?exit=1): a secondary hop of a visitor the
 * tracker already counted — a custom backfix that sends the Back button to a
 * campaign link, an exit-intent redirect, a second offer in the same funnel.
 *
 * The router serves the visit as usual (stream selection, landing, offer,
 * macros), but no clicks row is written: the visit carries the visitor's
 * ORIGINAL click id, so the traffic source keeps exactly one click and a
 * conversion made after the backfix still lands on that click.
 *
 * The original click is read from the tracker's own first-party cookies
 * (orbitra_exit, set for every recorded click by orbitraRememberExitClick(),
 * then orbitra_click / orbitra_subid / subid), never from a URL parameter — an
 * unsigned id in the URL would let anyone attribute a visit to any click (the
 * same rule the /?_lp=1 transition follows). The id must exist in clicks.
 *
 * Returns the click id to reuse, or null when the request is not an exit
 * visit or the visitor has no known click — then the visit is counted as a
 * normal click: dropping it would leave a later conversion with nothing to
 * attach to.
 */
function orbitraExitVisitClickId(PDO $pdo, array $get, array $cookies): ?string
{
    $flag = $get['exit'] ?? null;
    if (!is_scalar($flag) || !in_array(strtolower(trim((string) $flag)), ['1', 'true', 'yes'], true)) {
        return null;
    }
    foreach (['orbitra_exit', 'orbitra_click', 'orbitra_subid', 'subid'] as $name) {
        $candidate = $cookies[$name] ?? null;
        if (!is_string($candidate)) {
            continue;
        }
        $candidate = trim($candidate);
        if ($candidate === '' || strlen($candidate) > 64 || preg_match('/^[A-Za-z0-9_-]+$/', $candidate) !== 1) {
            continue;
        }
        try {
            $stmt = $pdo->prepare('SELECT id FROM clicks WHERE id = ? LIMIT 1');
            $stmt->execute([$candidate]);
            $found = $stmt->fetchColumn();
            $stmt->closeCursor();
        } catch (\Throwable $e) {
            return null;
        }
        if (is_string($found) && $found !== '') {
            return $found;
        }
    }
    return null;
}

/**
 * Remember a recorded click for a later ?exit=1 hop.
 *
 * A cookie of its own on purpose: orbitra_click / subid are only written when a
 * landing or a local offer page is shown, so a direct-offer redirect left
 * nothing for the exit visit to find — and those cookies also drive the
 * /?_lp=1 transition and asset routing, which must not change for direct
 * redirects. Nothing but orbitraExitVisitClickId() reads orbitra_exit.
 */
function orbitraRememberExitClick(string $clickId): void
{
    if ($clickId === '' || headers_sent()) {
        return;
    }
    $secure = function_exists('orbitraIsHttps') && orbitraIsHttps();
    setcookie('orbitra_exit', $clickId, ['expires' => time() + 86400, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
}

/**
 * Merge sub_id_1..30 onto a click's stored parameters in ONE statement.
 *
 * json_patch inside the UPDATE instead of read → merge → write: a browser
 * fbp/fbc update, a pixel action=update or a second postback for the same
 * click arriving in between would otherwise be overwritten. Same value rules
 * as orbitraMergeClickParamUpdates(): empty and non-scalar values are ignored,
 * values are capped at 512 bytes.
 */
function orbitraPatchClickSubIds(PDO $pdo, string $clickId, array $incoming): void
{
    if (!function_exists('orbitraMergeClickParamUpdates')) {
        require_once __DIR__ . '/ClickParams.php';
    }
    [$patch] = orbitraMergeClickParamUpdates([], $incoming, orbitraLandingUpdatableParamKeys());
    $json = $patch ? json_encode($patch, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : false;
    if ($json === false) {
        return;
    }
    $pdo->prepare("UPDATE clicks SET parameters_json = json_patch(
            CASE WHEN json_valid(parameters_json) THEN parameters_json ELSE '{}' END, ?)
        WHERE id = ?")->execute([$json, $clickId]);
}

/**
 * Apply ?sub_id_N= values of an exit visit to the reused click — the same
 * "sub_id_1..30 update the click" rule as the /?_lp=1 transition and the
 * pixel's action=update. Lets a backfix link tag the original click
 * (?exit=1&sub_id_10=backfix_lp2) without counting a new one, so reports can
 * split conversions that came through the backfix by that sub_id.
 */
function orbitraApplyExitVisitUpdates(PDO $pdo, string $clickId, array $get): void
{
    try {
        orbitraPatchClickSubIds($pdo, $clickId, $get);
    } catch (\Throwable $e) {
        // Tagging is best-effort: the visit itself is already served.
    }
}

/**
 * Browser debounce lookup for the click path (index.php / click.php).
 *
 * The debounce key is campaign_id + ip + user_agent, window in whole seconds
 * (settings key click_debounce_seconds, default 2, see
 * orbitraClickDebounceSeconds()). IP alone collapsed different people behind
 * one mobile carrier NAT (CGNAT): the second visitor got no clicks row but
 * still a redirect with a freshly generated subid, so their conversions had
 * nothing to attach to.
 *
 * Returns the stored click id of the duplicate so the caller can serve the
 * redirect with a subid that actually exists in the database (the row itself
 * is never rewritten), or null when the visit is not a duplicate.
 *
 * The window is an int on purpose: it is interpolated into the WHERE clause,
 * so only a validated integer ever reaches the SQL.
 */
function orbitraFindDebounceDuplicate(PDO $pdo, int $campaignId, string $ip, string $userAgent, int $windowSeconds = 2): ?string
{
    $windowSeconds = max(0, min($windowSeconds, 10));
    return orbitraUaMatchFindId($pdo, ['campaign_id' => $campaignId], $ip, $userAgent, "created_at >= datetime('now', '-" . $windowSeconds . " seconds')", null);
}

/**
 * Debounce lookup for the Click API (/click_api/v3: tracking.js, kclient.js,
 * kclient.php). Same key and window as orbitraFindDebounceDuplicate(), with one
 * extra rule this API already follows for ?_subid=: a request carrying a new or
 * changed ad marker (another fbclid, sub_id_N, utm_*) is a new campaign entry
 * and always gets its own click. A repeat without markers — the next page of
 * the site opened within the window — reuses the click.
 *
 * @param array $clickParams this request's parameters as orbitraCollectClickParams()
 *        stores them, so both sides of the comparison went through the same rules
 */
function orbitraFindClickApiDuplicate(PDO $pdo, int $campaignId, string $ip, string $userAgent, array $clickParams, int $windowSeconds): ?string
{
    $windowSeconds = max(0, min($windowSeconds, 10));
    if ($windowSeconds === 0) {
        return null;
    }
    $markers = [];
    foreach ($clickParams as $key => $value) {
        if (preg_match('/^(fbclid|gclid|ttclid|twclid|msclkid|wbraid|gbraid|dlclid|external_id|ad_id|adset_id|campaign_id|utm_[a-z0-9_]+|sub_id(_[a-z0-9]+)?)$/i', (string) $key)) {
            $markers[$key] = (string) $value;
        }
    }
    $stmt = $pdo->prepare('SELECT id, parameters_json FROM clicks' . orbitraClicksIpIndexHint($pdo)
        . " WHERE ip = ? AND ua_hash = ? AND user_agent = ? AND campaign_id = ?
              AND created_at >= datetime('now', '-" . $windowSeconds . " seconds')
            ORDER BY created_at DESC LIMIT 20");
    $stmt->execute([$ip, orbitraUaHash($userAgent), $userAgent, $campaignId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    foreach ($rows as $row) {
        $stored = json_decode((string) ($row['parameters_json'] ?? ''), true);
        $stored = is_array($stored) ? $stored : [];
        foreach ($markers as $key => $value) {
            if (!isset($stored[$key]) || !is_scalar($stored[$key]) || (string) $stored[$key] !== $value) {
                continue 2;
            }
        }
        return (string) $row['id'];
    }
    return null;
}

/**
 * The click-debounce window in whole seconds (settings key
 * click_debounce_seconds, 0-10, default 2 — the behaviour Orbitra always
 * shipped). 0 disables the guard entirely: every request writes its own row,
 * which is what "each request recorded separately" load-test criteria
 * (CPA.RIP) expect. Cached per request; garbage falls back to the default
 * rather than silently turning the guard off.
 */
function orbitraClickDebounceSeconds(PDO $pdo): int
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    try {
        $value = $pdo->query("SELECT value FROM settings WHERE key = 'click_debounce_seconds' LIMIT 1")->fetchColumn();
    } catch (\Throwable $e) {
        return $cached = 2;
    }
    if ($value === false || !ctype_digit(trim((string) $value))) {
        return $cached = 2;
    }
    return $cached = max(0, min(10, (int) $value));
}

/**
 * Append a click row to the on-disk spool (var/spool/clicks.log).
 *
 * Last-resort sink for clicks that could not be inserted even after the lock
 * retries: the row is serialized as one JSON object per line and replayed by
 * cli/click_spool_cron.php. The spool lives under var/ (not web-readable per
 * the nginx rules) and the .log suffix matches the project's file convention.
 *
 * @param array $row Click row from orbitraBuildClickRow()
 * @return bool True if the line was written
 */
function orbitraSpoolClick(array $row): bool
{
    $dir = __DIR__ . '/../var/spool';
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    // The visit time, not the replay time: the table's DEFAULT
    // CURRENT_TIMESTAMP would stamp the click when the cron lands it, minutes
    // or (after a long divert) hours after the visit. Same UTC format.
    if (empty($row['created_at'])) {
        $row['created_at'] = gmdate('Y-m-d H:i:s');
    }
    // Visitors send arbitrary bytes (a broken User-Agent, a cp1251 referer).
    // Without the SUBSTITUTE flag json_encode refuses the whole row and the
    // click is lost; with it only the broken bytes become U+FFFD.
    $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($line === false) {
        return false;
    }
    $line .= "\n";
    $path = $dir . '/clicks.log';
    // The replay cron renames the spool away before it touches the database,
    // so the lock here is only ever held for a rename, never for a replay. A
    // writer that opened the file just before that rename would append to the
    // batch already taken — after locking, confirm the handle still is the
    // live spool (same inode as the path) and reopen otherwise.
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $fp = @fopen($path, 'ab');
        if (!$fp) {
            return false;
        }
        if (!flock($fp, LOCK_EX)) {
            fclose($fp);
            return false;
        }
        clearstatcache(true, $path);
        $live = @stat($path);
        $mine = fstat($fp);
        if ($live !== false && $mine !== false && $live['ino'] === $mine['ino']) {
            $ok = fwrite($fp, $line) === strlen($line);
            if (!$ok) {
                // A full disk can take half a line; the next click would be
                // glued to it and both would be unreadable.
                @ftruncate($fp, (int) $mine['size']);
            }
            flock($fp, LOCK_UN);
            fclose($fp);
            return $ok;
        }
        flock($fp, LOCK_UN);
        fclose($fp);
    }
    return false;
}

/**
 * How many clicks wait in the spool and how many were given up on.
 *
 * For System status, so it must stay cheap exactly when the spool is huge:
 * files are never loaded into memory, and past $exactBytes the count is
 * extrapolated from the average line length of the first megabyte.
 *
 * @return array{queued:int,dead:int,estimated:bool}
 */
function orbitraClickSpoolStats(?string $dir = null, int $exactBytes = 16777216): array
{
    $dir = $dir ?? __DIR__ . '/../var/spool';
    $estimated = false;
    $count = static function (string $file, int $offset = 0) use ($exactBytes, &$estimated): int {
        clearstatcache(true, $file);
        $left = (is_file($file) ? (int) @filesize($file) : 0) - $offset;
        $fp = $left > 0 ? @fopen($file, 'rb') : false;
        if (!$fp) {
            return 0;
        }
        fseek($fp, $offset);
        $limit = $left > $exactBytes ? 1048576 : $left;
        $lines = 0;
        $read = 0;
        while ($read < $limit && ($chunk = fread($fp, min(262144, $limit - $read))) !== false && $chunk !== '') {
            $lines += substr_count($chunk, "\n");
            $read += strlen($chunk);
        }
        fclose($fp);
        if ($read > 0 && $read < $left) {
            $estimated = true;
            return (int) round($lines * ($left / $read));
        }
        return $lines;
    };
    $queued = $count($dir . '/clicks.log');
    foreach (glob($dir . '/clicks.processing.*.log') ?: [] as $batch) {
        $queued += $count($batch, (int) @file_get_contents($batch . '.pos'));
    }
    $dead = $count($dir . '/clicks.dead.log');
    return ['queued' => $queued, 'dead' => $dead, 'estimated' => $estimated];
}

/**
 * Persist a click row to the database.
 *
 * Wraps the INSERT in error handling so click logging failures never
 * break the redirect/landing response. If the row cannot be written (most
 * often "database is locked" after the busy_timeout ran out) it goes to the
 * file spool, and cli/click_spool_cron.php lands it within a minute. There is
 * no in-request retry: the INSERT already waited out busy_timeout, and every
 * retry would add that wait to the visitor's redirect again.
 *
 * @param PDO $pdo Database connection
 * @param array $row Click row from orbitraBuildClickRow()
 * @return bool True if INSERT succeeded, false otherwise (row spooled or lost)
 */
function orbitraPersistClick(PDO $pdo, array $row): bool
{
    // ТЗ 2.1: during a background VACUUM the exclusive lock means every
    // INSERT would burn the full busy_timeout before falling to the spool.
    // A pid flag file (var/cache/vacuum.running) checked with file_exists —
    // no database query — sends the click straight to the spool instead.
    $vacuumFlag = dirname(__DIR__) . '/var/cache/vacuum.running';
    $walDivertFlag = dirname(__DIR__) . '/var/cache/wal_divert';
    if (is_file($vacuumFlag) || is_file($walDivertFlag)) {
        if (orbitraSpoolClick($row)) {
            return true;
        }
        error_log('Orbitra click lost: the spool is not writable, id=' . (string) ($row['id'] ?? ''));
        return false;
    }

    $columns = array_keys($row);
    $placeholders = array_fill(0, count($columns), '?');
    $sql = "
        INSERT INTO clicks (" . implode(', ', $columns) . ")
        VALUES (" . implode(', ', $placeholders) . ")
    ";

    try {
        $insertStmt = $pdo->prepare($sql);
        $t0 = microtime(true);
        $insertStmt->execute(array_values($row));
        // ORBITRA_WAL_TRACE (off by default): the click INSERT/commit time
        // for the >500 ms slow-click lines config.php writes at shutdown.
        if (isset($GLOBALS['__orbitraWalTrace'])) {
            $GLOBALS['ORBITRA_WAL_TRACE_INSERT_MS'] = (microtime(true) - $t0) * 1000.0;
        }
        return true;
    } catch (\Throwable $e) {
        // Never let click logging break the redirect/landing. Log and
        // continue, but keep the row on disk so the spool cron can still
        // land it in the database later.
        error_log('Orbitra click logging failed: ' . $e->getMessage());
        if (orbitraSpoolClick($row)) {
            error_log('Orbitra click spooled for retry: id=' . (string) ($row['id'] ?? ''));
        } else {
            error_log('Orbitra click lost: the spool is not writable, id=' . (string) ($row['id'] ?? ''));
        }
        return false;
    }
}

/**
 * The headers the cloak detector consumes, for a DIRECT browser hit
 * (index.php / click.php): read from $_SERVER only. Sec-Purpose is a
 * forbidden header name, so page JavaScript can never forge it — the browser
 * itself announces "Prefetch; anonymous-client-ip" for preload-proxy hits.
 *
 * @return array{http_referer:string,sec_purpose:string}
 */
function orbitraCloakVisitorHeaders(): array
{
    $referer = isset($_SERVER['HTTP_REFERER']) ? (string) $_SERVER['HTTP_REFERER'] : '';
    $secPurpose = isset($_SERVER['HTTP_SEC_PURPOSE']) ? (string) $_SERVER['HTTP_SEC_PURPOSE'] : '';
    return [
        'http_referer' => substr(trim($referer), 0, 512),
        'sec_purpose' => substr(trim($secPurpose), 0, 128),
    ];
}

/**
 * The same headers for a SERVER-TO-SERVER hit (Click API): the client's own
 * HTTP connection belongs to the calling server, so the visitor's originals
 * arrive as forwarded params — kclient's sendAllParams() sends se_referrer
 * and sec_purpose. Forwarded params win; $_SERVER is the fallback.
 *
 * @param array $params merged request params ($_GET + $_POST)
 * @return array{http_referer:string,sec_purpose:string}
 */
function orbitraCloakVisitorHeadersFromParams(array $params): array
{
    $referer = (string) ($params['se_referrer'] ?? '');
    $secPurpose = (string) ($params['sec_purpose'] ?? '');
    if ($referer === '' && isset($_SERVER['HTTP_REFERER'])) {
        $referer = (string) $_SERVER['HTTP_REFERER'];
    }
    if ($secPurpose === '' && isset($_SERVER['HTTP_SEC_PURPOSE'])) {
        $secPurpose = (string) $_SERVER['HTTP_SEC_PURPOSE'];
    }
    return [
        'http_referer' => substr(trim($referer), 0, 512),
        'sec_purpose' => substr(trim($secPurpose), 0, 128),
    ];
}

/**
 * Compute the cloak routing decision.
 *
 * Centralises the verdict computation that was duplicated across
 * index.php, click.php, and core/click_api.php. Returns all the
 * information needed for logging and routing.
 *
 * @param array $customSchema Stream's schema_custom_json (cloak config)
 * @param array $visitorCtx Visitor context: ip, user_agent, asn, isp, proxy_type, etc.
 * @param array $settings Global settings (for bot_isp_list, sensitivity defaults)
 * @param string $countryCode Visitor's country code (e.g., 'IN', 'US', 'Unknown')
 * @param string $deviceType Visitor's device type (mobile, tablet, desktop)
 * @param string $jsFailure Value of _ocjf query param ('' or 'webdriver')
 * @return array Array with keys:
 *   - show_safe: bool - should visitor see safe page?
 *   - verdict: string - 'money', 'passive_safe', 'targeting_safe', 'js_safe', or null
 *   - reasons: string[] - reason codes that led to the verdict
 *   - skip_click_log: bool - should this click be suppressed?
 *   - geo_ready: bool - was geo data available for targeting?
 *   - sensitivity: string - sensitivity level used for decision
 *   - verified_search_bot: bool - SEO-shield mode: a search crawler whose
 *     reverse+forward DNS verified; it bypasses targeting and JS challenge
 */
function orbitraCloakDecision(
    array $customSchema,
    array $visitorCtx,
    array|OrbitraSettingsGuard $settings,
    string $countryCode,
    string $deviceType,
    string $jsFailure = ''
): array {
    // Extract cloak config with defaults
    $cloakConfig = [
        'detect_datacenter' => $customSchema['detect_datacenter'] ?? true,
        'detect_vpn' => $customSchema['detect_vpn'] ?? true,
        'detect_bots' => $customSchema['detect_bots'] ?? true,
        'detect_ua' => $customSchema['detect_ua'] ?? true,
        'sensitivity' => $customSchema['sensitivity'] ?? 'medium',
        // SEO-traffic rule: a search-engine referer is required (soft signal).
        'search_referrer' => filter_var($customSchema['search_referrer'] ?? false, FILTER_VALIDATE_BOOL),
    ];

    $cloakVisitor = [
        'ip' => (string) ($visitorCtx['ip'] ?? ''),
        'user_agent' => (string) ($visitorCtx['user_agent'] ?? ''),
        'asn' => (string) ($visitorCtx['asn'] ?? ''),
        'isp' => (string) ($visitorCtx['isp'] ?? ''),
        'is_proxy' => (int) ($visitorCtx['is_proxy'] ?? 0),
        'proxy_type' => (string) ($visitorCtx['proxy_type'] ?? ''),
        'proxy_threat' => (string) ($visitorCtx['proxy_threat'] ?? ''),
        'proxy_provider' => (string) ($visitorCtx['proxy_provider'] ?? ''),
        'proxy_fraud_score' => isset($visitorCtx['proxy_fraud_score']) ? (int) $visitorCtx['proxy_fraud_score'] : null,
        'accept_language' => (string) ($visitorCtx['accept_language'] ?? ''),
        'http_referer' => (string) ($visitorCtx['http_referer'] ?? ''),
        'sec_purpose' => (string) ($visitorCtx['sec_purpose'] ?? ''),
        'pdo' => $visitorCtx['pdo'] ?? null,
    ];

    // Verdict: start with money, flip to safe if any layer triggers
    $showSafe = false;
    $verdict = 'money';
    $reasons = [];
    // Set by the passive layer in SEO-shield mode: a search crawler whose
    // reverse+forward DNS verified. Such a visitor must see the money page —
    // geo/device targeting below would safe it, but Googlebot legitimately
    // crawls from US IPs with a desktop UA.
    $verifiedSearchBot = false;

    // Layer 1: JS challenge webdriver failure
    $jsChallengeEnabled = filter_var($customSchema['js_challenge'] ?? false, FILTER_VALIDATE_BOOL);
    if ($jsChallengeEnabled && $jsFailure === 'webdriver') {
        $showSafe = true;
        $verdict = 'js_safe';
        $reasons[] = 'webdriver';
    }

    // Layer 1b: browser check (core/BrowserCheck.php). Signals arrive with the
    // JS step as `_ocb`; the verdict is remembered for the click row either
    // way, and in soft / strict mode a contradiction sends the visitor to the
    // safe page here — before the money page is ever served.
    if (!$showSafe && $jsChallengeEnabled && $jsFailure === '' && isset($_GET['_ocb'])) {
        require_once __DIR__ . '/BrowserCheck.php';
        $bc = orbitraBcFromCloakRequest($customSchema, $settings, $visitorCtx, $countryCode);
        if ($bc !== null && $bc['verdict'] === 'bot' && $bc['acting']) {
            $showSafe = true;
            $verdict = 'js_safe';
            foreach ($bc['acting'] as $bcCode) {
                $reasons[] = 'bc_' . $bcCode;
            }
        }
    }

    // Layer 2: Passive detection layers (datacenter, VPN, bots, UA)
    if (!$showSafe) {
        $passiveVerdict = CloakDetector::detect($cloakVisitor, $cloakConfig);
        $verifiedSearchBot = !empty($passiveVerdict['verified_search_bot']);
        if ($passiveVerdict['is_suspicious']) {
            $showSafe = true;
            $verdict = 'passive_safe';
            $reasons = array_merge($reasons, $passiveVerdict['reasons']);
        } elseif ($verifiedSearchBot) {
            // Not suspicious — but keep the verification visible in the log.
            $reasons = array_merge($reasons, $passiveVerdict['reasons']);
        }
    }

    // Layer 3: Targeting filters (country, device, ISP) - hard rules.
    // Skipped for a VERIFIED search crawler: it is exactly the visitor an
    // SEO-shield stream wants on the money page, and its crawl origin (US
    // IPs, desktop UA) must not be held against it.
    // A Chrome prefetch-proxy request targets by the geofeed's country —
    // the egress IP is geo-located near the visitor, while MaxMind would
    // read it as whatever datacenter the egress sits in.
    if (!$showSafe && !$verifiedSearchBot) {
        $prefetchCountry = CloakDetector::prefetchProxyCountry($cloakVisitor);
        if ($prefetchCountry !== null) {
            $countryCode = $prefetchCountry;
        }
        // W4: Check if geo data was available for targeting
        $geoReady = !empty($countryCode) && strtoupper($countryCode) !== 'UNKNOWN';
        $targetingReasons = CloakDetector::targetingReasons(
            $customSchema,
            $countryCode,
            $deviceType,
            ($visitorCtx['isp'] ?? '') . ' ' . ($visitorCtx['asn'] ?? ''),
            (string) ($settings['bot_isp_list'] ?? ''),
            $geoReady
        );
        if (!empty($targetingReasons)) {
            $showSafe = true;
            $verdict = 'targeting_safe';
            $reasons = array_merge($reasons, $targetingReasons);
        }
    }

    // Layer 4: JS re-check (if we haven't already failed on webdriver)
    if (!$showSafe && $jsChallengeEnabled && $jsFailure === 'webdriver') {
        $showSafe = true;
        $verdict = 'js_safe';
        if (!in_array('webdriver', $reasons, true)) {
            $reasons[] = 'webdriver';
        }
    }

    // Determine if click should be skipped (suppression)
    $skipClickLog = CloakDetector::shouldSkipSafePageClick($customSchema, $showSafe);

    // Check if geo data was available
    $geoReady = !empty($countryCode) && $countryCode !== 'Unknown';

    return [
        'show_safe' => $showSafe,
        'verdict' => $showSafe ? $verdict : null,
        'reasons' => $reasons,
        'skip_click_log' => $skipClickLog,
        'geo_ready' => $geoReady,
        'sensitivity' => $cloakConfig['sensitivity'],
        'verified_search_bot' => $verifiedSearchBot,
    ];
}

/**
 * Build cloak-specific context fields for click logging.
 *
 * Extracts the cloak verdict information into the format expected
 * by orbitraBuildClickRow(). Called after orbitraCloakDecision().
 *
 * @param array $decision Return value from orbitraCloakDecision()
 * @param array $geoData Geo data from orbitraClickApiGetGeoData() or equivalent
 * @return array Context fields for orbitraBuildClickRow()
 */
function orbitraCloakClickContext(array $decision, array $geoData = []): array
{
    $verdict = $decision['verdict'];
    $reasonsString = !empty($decision['reasons']) ? implode(',', $decision['reasons']) : '';

    return [
        'cloak_verdict' => $verdict,
        'cloak_reasons' => $reasonsString,
        'is_safe_page' => $decision['show_safe'] ? 1 : 0,
        'isp' => (string) ($geoData['isp'] ?? ''),
        'asn' => (string) ($geoData['asn'] ?? ''),
        'proxy_type' => (string) ($geoData['proxy_type'] ?? ''),
        'cloak_sensitivity' => (string) ($decision['sensitivity'] ?? ''),
    ];
}

/**
 * Record a suppressed hit when a click is not persisted.
 *
 * Called when a click is suppressed due to dont_record_safe_clicks=true
 * or collect_clicks=0. Uses a single INSERT ... ON CONFLICT DO UPDATE
 * for minimal overhead on the click path.
 *
 * @param PDO $pdo Database connection
 * @param int $campaignId Campaign ID
 * @param int|null $streamId Stream ID (may be null for some cases)
 * @param string $verdict Cloak verdict (e.g., 'targeting_safe', 'passive_safe', 'js_safe')
 * @param string $reason Comma-separated reason codes (empty string for no reason)
 * @return bool True if record succeeded, false otherwise
 */
function orbitraRecordSuppressedHit(PDO $pdo, int $campaignId, ?int $streamId, string $verdict, string $reason = ''): bool
{
    try {
        $day = gmdate('Y-m-d'); // UTC day for consistent aggregation
        $stmt = $pdo->prepare("
            INSERT INTO cloak_suppressed_stats (campaign_id, stream_id, day, verdict, reason, hits)
            VALUES (?, ?, ?, ?, ?, 1)
            ON CONFLICT (campaign_id, stream_id, day, verdict, reason)
            DO UPDATE SET hits = hits + 1
        ");
        $stmt->execute([$campaignId, $streamId, $day, $verdict, $reason]);
        return true;
    } catch (\Throwable $e) {
        // Don't break the click path for stats recording failures
        error_log('Orbitra suppressed-hit recording failed: ' . $e->getMessage());
        return false;
    }
}
