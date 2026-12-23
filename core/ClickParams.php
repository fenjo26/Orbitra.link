<?php
// core/ClickParams.php
//
// One place that decides what ends up in clicks.parameters_json.
//
// Why this is shared: index.php (the redirect path) and click.php (the Click API
// path) each used to build the list themselves, and both only kept a fixed set of
// sub_id_* keys. Nothing captured ad_id / adset_id / campaign_id — which meant the
// traffic-source templates advertised {{ad.id}} and {{adset.id}} to the user while
// the tracker threw the values away. Cost import then matched zero clicks and every
// campaign showed spend 0 / ROI ∞.
//
// It also captures the platform click identifiers (fbclid and friends) plus the
// Meta browser cookies (_fbp / _fbc), which is what server-side Conversions API
// deduplication and attribution need. See core/FacebookConversions.php.

require_once __DIR__ . '/MetaMatching.php';

if (!function_exists('orbitraClickParamKeys')) {

    /**
     * Normalize malformed query strings that contain a literal '?' — a valid
     * query string never does. Facebook Ads (URL parameters box with a leading
     * "?") and third-party cloakers concatenate a second "?" onto a URL that
     * already had one; PHP's own parse then swallows everything between the two
     * "?" into the FIRST param's value ("c=tk4u2h?utm=x&ad_id=1" → c holds
     * "tk4u2h?utm=x", ad_id is lost from the routing keys).
     *
     * Handles:
     * - "c=tk4u2h?utm_source=facebook" → ["c" => "tk4u2h", "utm_source" => "facebook"]
     * - "??param=value" → ["param" => "value"]
     * - "utm_a=1?utm_b=2&x=3" → ["utm_a" => "1", "utm_b" => "2", "x" => "3"]
     *
     * Values decoded by parse_str that legitimately contain '?' (from %3F) are
     * preserved as-is.
     *
     * @param string $queryString The raw query string from $_SERVER['QUERY_STRING']
     * @return array Normalized key-value pairs (later segments override earlier)
     */
    function orbitraNormalizeQueryString(string $queryString): array
    {
        if ($queryString === '' || $queryString === '?') {
            return [];
        }

        $queryString = ltrim($queryString, '?');

        // A literal '?' separates what should have been independent params.
        // Each segment is parsed as its own query string.
        $segments = explode('?', $queryString);
        $result = [];

        foreach ($segments as $segment) {
            if (trim($segment) === '') {
                continue;
            }

            parse_str($segment, $parsed);

            foreach ((array) $parsed as $key => $value) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * Detect and auto-heal malformed query strings in the incoming request.
     * Returns true if any $_GET entry was recovered or repaired.
     *
     * MUST run before campaign routing: the first query pair is usually the
     * routing key (token / campaign / campaign_id), and an add-if-missing merge
     * would leave its corrupted value in place — the click would still be lost.
     * Normalized values therefore REPLACE $_GET's, which is safe because the
     * function only runs when the query string contains a literal '?' and is
     * broken by definition.
     *
     * @param array $getArray $_GET (or a copy), modified in place
     * @param string|null $queryString Raw query string; defaults to $_SERVER['QUERY_STRING']
     * @return bool True if healing changed anything
     */
    function orbitraHealQueryString(array &$getArray, ?string $queryString = null): bool
    {
        if ($queryString === null) {
            $queryString = $_SERVER['QUERY_STRING'] ?? '';
        }

        // A valid query string contains no literal '?': its presence is the
        // double-"?" smell. Normal traffic never enters the healing path.
        if (strpos($queryString, '?') === false) {
            return false;
        }

        $normalized = orbitraNormalizeQueryString($queryString);
        if (empty($normalized)) {
            return false;
        }

        $healed = false;
        foreach ($normalized as $key => $value) {
            if (!array_key_exists($key, $getArray) || $getArray[$key] !== $value) {
                $getArray[$key] = $value;
                $healed = true;
            }
        }

        return $healed;
    }

    /** Baseline keys, kept for backward compatibility with existing installs. */
    function orbitraClickParamKeys(): array
    {
        static $keys = null;
        if ($keys !== null) {
            return $keys;
        }

        $keys = ['keyword', 'cost', 'currency', 'external_id', 'creative_id', 'ad_campaign_id', 'source', 'subid'];

        for ($i = 1; $i <= 30; $i++) {
            $keys[] = 'sub_id_' . $i;
            $keys[] = 'sub' . $i;
        }

        // Ad-network attribution IDs. These are the keys cost import matches on —
        // see CostImporter::DEFAULT_KEYS, which must stay in sync with this list.
        $keys = array_merge($keys, [
            'ad_id', 'adset_id', 'campaign_id',
            'ad_name', 'adset_name', 'campaign_name',
            'adgroup', 'adgroupid', 'adgroup_id', 'ad_group_id', 'campaignid', 'creative',
            'site', 'site_id', 'placement', 'utm_placement', 'widget', 'section',
            'matchtype', 'device', 'loc_physical', 'cpc',
            // Push/pop zone (site) ids — the level those networks bill at. The
            // Keitaro source pack writes every network's zone macro into
            // `source`; the built-in PropellerAds template uses `zone`. See
            // CostImporter::ZONE_KEYS, which must stay in sync with these.
            'zone', 'zone_id', 'zoneid', 'sub_source_id',
        ]);

        // Platform click identifiers. fbclid is the one Meta's Conversions API
        // needs; the rest are captured so the same mechanism works for other
        // networks without another migration.
        $keys = array_merge($keys, [
            'fbclid', 'gclid', 'gbraid', 'wbraid', 'ttclid', 'msclkid',
            'twclid', 'rdt_cid', 'li_fat_id', 'epik', 'obclid', 'ScCid', 'yclid',
        ]);

        // UTM tags — cheap to keep and routinely the only thing a manual campaign sets.
        foreach (['source', 'medium', 'campaign', 'content', 'term'] as $utm) {
            $keys[] = 'utm_' . $utm;
        }

        // Visitor pages the site integrations report (kclient.js, tracking.js,
        // link/iframe/script snippets): the referrer the page saw, the page the
        // click came from and the first page of the visit. A cross-site Referer
        // header is trimmed to the origin, so these are the only full URLs —
        // they feed {referrer}, {exit_url} and {entry_url}.
        $keys = array_merge($keys, ['se_referrer', 'page_url', 'entry_url']);

        $keys = array_values(array_unique($keys));
        return $keys;
    }

    /**
     * Parameters declared on the campaign's traffic source, as {param => alias}.
     * A source template can name anything — this is how a custom network's macro
     * reaches parameters_json under a predictable alias.
     */
    function orbitraSourceParamAliases(PDO $pdo, $sourceId): array
    {
        static $cache = [];

        $sourceId = (int) $sourceId;
        if ($sourceId <= 0) {
            return [];
        }
        if (isset($cache[$sourceId])) {
            return $cache[$sourceId];
        }

        $aliases = [];
        try {
            $stmt = $pdo->prepare("SELECT parameters_json FROM traffic_sources WHERE id = ? LIMIT 1");
            $stmt->execute([$sourceId]);
            $decoded = json_decode((string) $stmt->fetchColumn(), true);
            if (is_array($decoded)) {
                foreach ($decoded as $entry) {
                    if (!is_array($entry)) {
                        continue;
                    }
                    $param = trim((string) ($entry['param'] ?? ''));
                    $alias = trim((string) ($entry['alias'] ?? $param));
                    if ($param !== '' && $alias !== '') {
                        $aliases[$param] = $alias;
                    }
                }
            }
        } catch (\Throwable $e) {
            // A missing/!legacy traffic_sources row must not break click logging.
        }

        $cache[$sourceId] = $aliases;
        return $aliases;
    }

    if (!defined('ORBITRA_UNDECLARED_PARAM_MAX')) {
        define('ORBITRA_UNDECLARED_PARAM_MAX', 30);
    }

    /**
     * Whether an undeclared URL parameter may be kept on the click.
     *
     * Left out: names a report or log could not address (only letters, digits,
     * "_" and "-", up to 64 chars), the tracker's own routing and service keys
     * (anything starting with "_", campaign tokens, test/debug switches), and
     * the Meta identifiers, which orbitraMetaCapture validates on its own.
     */
    function orbitraUndeclaredParamAllowed(string $key): bool
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $key)) {
            return false;
        }
        static $service = null;
        if ($service === null) {
            $service = array_flip([
                'token', 'api_token', 'campaign', 'campaign_alias', 'c', 'action', 'offer_id',
                'fallback_campaign_id', 'redirect', 'force_redirect_offer', 'orbitra_debug_assets',
                'fbclid', 'fbc', 'fbp', 'meta_external_id', 'landing_page_url', 'meta_matching',
                // Secrets a site may carry in its own address.
                'password', 'passwd', 'pwd', 'access_token', 'refresh_token', 'id_token', 'auth_token',
                'client_secret', 'sessid', 'phpsessid',
            ]);
        }
        return !isset($service[strtolower($key)]);
    }

    /** Query parameters of the page a site script reported, [] when there are none. */
    function orbitraPageUrlParams($pageUrl): array
    {
        $query = is_string($pageUrl) ? (string) (parse_url($pageUrl, PHP_URL_QUERY) ?? '') : '';
        return $query === '' ? [] : orbitraNormalizeQueryString($query);
    }

    /**
     * Build the parameter map for one click.
     *
     * @param array $incoming  $_GET merged with $_POST
     * @param array $cookies   $_COOKIE
     * @param mixed $sourceId  campaigns.source_id, or null
     * @param bool  $keepUndeclared  also keep URL parameters that neither the
     *        baseline list nor the source declares (flows where the request IS
     *        the visitor's link — see orbitraUndeclaredParamAllowed for what is
     *        left out). Elsewhere (tracking.js, kclient, the pixel) the request
     *        also carries service fields, so undeclared parameters are read from
     *        the address of the visitor's page (page_url) instead.
     */
    function orbitraCollectClickParams(PDO $pdo, array $incoming, array $cookies = [], $sourceId = null, bool $browserContext = true, int $campaignId = 0, bool $keepUndeclared = false): array
    {
        $maxValueLength = 512;
        $maxKeys = 120;

        $params = [];

        $store = function (string $key, $value) use (&$params, $maxValueLength, $maxKeys) {
            if (count($params) >= $maxKeys || $key === '') {
                return;
            }
            // Meta opaque identifiers are validated separately, never truncated
            // or supplied through an unrelated traffic-source alias.
            if (in_array($key, ['fbclid', 'fbc', 'fbp', 'meta_external_id', 'landing_page_url', 'meta_matching'], true)) {
                return;
            }
            if (is_array($value)) {
                $value = json_encode($value, JSON_UNESCAPED_UNICODE);
            }
            $value = (string) $value;
            if ($value === '') {
                return;
            }
            if (strlen($value) > $maxValueLength) {
                $value = substr($value, 0, $maxValueLength);
            }
            $params[$key] = $value;
        };

        foreach (orbitraClickParamKeys() as $key) {
            if (isset($incoming[$key])) {
                $store($key, $incoming[$key]);
            }
        }

        // Source-declared parameters. Applied after the baseline so an explicit
        // template mapping wins when both name the same alias.
        foreach (orbitraSourceParamAliases($pdo, $sourceId) as $param => $alias) {
            if (isset($incoming[$param])) {
                if (in_array($alias, ['fbclid', 'fbc', 'fbp'], true)) {
                    $incoming[$alias] = $incoming[$param];
                }
                $store($alias, $incoming[$param]);
                // Keep the URL name too when the alias differs ("creo" next to
                // "Creative"): offer/landing macros are written with the name
                // the link carries ({creo}), and the click log and reports can
                // then find the value under either name. Before 2.4.4 only the
                // alias was kept, so {creo} resolved empty.
                if ($param !== $alias && !isset($params[$param])) {
                    $store($param, $incoming[$param]);
                }
            }
        }

        // Undeclared URL parameters (2.4.4). A parameter added to the traffic
        // source later used to be lost for every click before the edit — the
        // value was in the link, the CRM got it, the tracker had nothing to
        // report. Kept under their own name, after everything declared, within
        // a budget of their own so a junk-laden link cannot crowd out the rest.
        $undeclared = ($keepUndeclared ? $incoming : []) + orbitraPageUrlParams($incoming['page_url'] ?? null);
        if ($undeclared) {
            $extra = 0;
            foreach ($undeclared as $key => $value) {
                if ($extra >= ORBITRA_UNDECLARED_PARAM_MAX) {
                    break;
                }
                $key = (string) $key;
                if (isset($params[$key]) || !is_scalar($value) || !orbitraUndeclaredParamAllowed($key)) {
                    continue;
                }
                $before = count($params);
                $store($key, $value);
                if (count($params) > $before) {
                    $extra++;
                }
            }
        }

        // Legacy alias: a bare ?subid= is sub_id_1 unless one was sent explicitly.
        if (isset($params['subid']) && !isset($params['sub_id_1'])) {
            $params['sub_id_1'] = $params['subid'];
        }

        $params = array_merge($params, orbitraMetaCapture($pdo, $incoming, $cookies, $browserContext, $campaignId));

        return $params;
    }
}

if (!function_exists('orbitraMergeClickParamUpdates')) {
    /**
     * Merge visitor-supplied updates onto a click's stored parameters.
     *
     * Shared by the two places that let a page amend its own click after the
     * fact: the landing→offer hop (/?_lp=1&sub_id_5=…, Keitaro's "sub_id_1..30
     * update the click") and the pixel's action=update (KTracking.update).
     * Only keys in $allowed are taken; empty and non-scalar values are ignored
     * (an empty value never erases what the traffic source sent), and values
     * are capped at the same 512 bytes the click itself stores.
     *
     * @return array{0: array, 1: bool} [merged params, whether anything changed]
     */
    function orbitraMergeClickParamUpdates(array $existing, array $incoming, array $allowed): array
    {
        $changed = false;
        foreach ($allowed as $key) {
            if (!isset($incoming[$key]) || !is_scalar($incoming[$key])) {
                continue;
            }
            $value = substr((string) $incoming[$key], 0, 512);
            if ($value === '') {
                continue;
            }
            if (!array_key_exists($key, $existing) || (string) $existing[$key] !== $value) {
                $existing[$key] = $value;
                $changed = true;
            }
        }
        return [$existing, $changed];
    }

    /** sub_id_1 … sub_id_30 — the keys a landing may update on its way to the offer. */
    function orbitraLandingUpdatableParamKeys(): array
    {
        $keys = [];
        for ($i = 1; $i <= 30; $i++) {
            $keys[] = 'sub_id_' . $i;
        }
        return $keys;
    }
}

if (!function_exists('orbitraParamStorageKeys')) {

    /**
     * The keys a URL parameter can sit under in clicks.parameters_json.
     *
     * A traffic source maps a URL parameter to an alias, and the click stores
     * the value under the ALIAS (orbitraSourceParamAliases above): with
     * {alias: "Creative", param: "creo"} a visit with ?creo=ad-7 is saved as
     * {"Creative": "ad-7"}. The click log lists keys as stored, so it shows a
     * "Creative" column; a report grouped by the URL name "creo" read $.creo
     * and put every click under Unknown.
     *
     * Returns the name itself first, then every alias some source gives to a
     * parameter of that name. A name that matches a source's param or alias
     * case-insensitively counts too, so "creative" finds the "Creative" key.
     *
     * @return string[] at most 8 keys, never empty for a non-empty name
     */
    function orbitraParamStorageKeys(PDO $pdo, string $name): array
    {
        $name = trim($name);
        if ($name === '') {
            return [];
        }
        $keys = [$name];
        $lower = strtolower($name);

        try {
            $rows = $pdo->query("SELECT parameters_json FROM traffic_sources
                                 WHERE parameters_json IS NOT NULL AND parameters_json <> ''")
                ->fetchAll(PDO::FETCH_COLUMN);
        } catch (\Throwable $e) {
            $rows = [];
        }
        foreach ($rows as $raw) {
            $decoded = json_decode((string) $raw, true);
            if (!is_array($decoded)) {
                continue;
            }
            foreach ($decoded as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                // Same reading as orbitraSourceParamAliases(): an empty alias
                // falls back to the parameter name.
                $param = trim((string) ($entry['param'] ?? ''));
                $alias = trim((string) ($entry['alias'] ?? $param));
                if ($alias === '') {
                    $alias = $param;
                }
                if ($param === '' || $alias === '') {
                    continue;
                }
                if (strtolower($param) === $lower || strtolower($alias) === $lower) {
                    $keys[] = $alias;
                }
            }
        }

        $out = [];
        foreach ($keys as $k) {
            // A quote or backslash cannot be written into a JSON path safely.
            if (strlen($k) > 128 || strpbrk($k, "\"\\") !== false || in_array($k, $out, true)) {
                continue;
            }
            $out[] = $k;
        }
        return array_slice($out, 0, 8);
    }

    /**
     * SQL that reads a URL parameter from a click, whichever key it was stored
     * under (see orbitraParamStorageKeys). Empty strings read as NULL, so the
     * report's COALESCE(..., 'Unknown') buckets them with missing values.
     */
    function orbitraParamJsonSql(PDO $pdo, string $name, string $column = 'clicks.parameters_json'): ?string
    {
        $parts = [];
        foreach (orbitraParamStorageKeys($pdo, $name) as $key) {
            // One click with broken JSON must not fail the whole report.
            $parts[] = "CASE WHEN json_valid($column) THEN NULLIF(json_extract($column, " . $pdo->quote('$."' . $key . '"') . "), '') END";
        }
        if (!$parts) {
            return null;
        }
        return count($parts) === 1 ? $parts[0] : 'COALESCE(' . implode(', ', $parts) . ')';
    }
}

if (!function_exists('orbitraBackfillClickParams')) {

    /**
     * Parameters a click can still gain from the landing URL it saved.
     *
     * Clicks that went through the Meta capture keep the full page URL
     * (landing_page_url). Its query string is the link the visitor opened, so
     * a parameter declared on the traffic source AFTER the click — or one the
     * tracker did not keep before 2.4.4 — can be recovered from it. Read with
     * the source's CURRENT declarations; existing keys are never overwritten.
     *
     * @return array the keys to add (empty when there is nothing new)
     */
    function orbitraBackfillClickParams(PDO $pdo, array $stored, $sourceId): array
    {
        $url = (string) ($stored['landing_page_url'] ?? '');
        // Clicks of a site script keep it as page_url.
        $incoming = orbitraPageUrlParams($url) + orbitraPageUrlParams($stored['page_url'] ?? null);
        if (!$incoming) {
            return [];
        }
        // No Meta capture here: those keys come from the visit itself.
        $incoming['meta_matching'] = '0';
        $recovered = orbitraCollectClickParams($pdo, $incoming, [], $sourceId, false, 0, true);
        unset($recovered['meta_matching']);

        $add = [];
        foreach ($recovered as $key => $value) {
            if (!array_key_exists($key, $stored)) {
                $add[$key] = $value;
            }
        }
        return $add;
    }

    /**
     * One batch of the backfill for the campaigns using a traffic source.
     *
     * Walks clicks by rowid in fixed windows — the cost of a call does not
     * grow with the table, and the caller repeats with the returned cursor
     * until done. Only clicks of campaigns whose CURRENT source is $sourceId.
     *
     * @param string $scopeSql extra AND-condition on clicks (campaign access scope), or ''
     * @return array{scanned:int, updated:int, cursor:int, done:bool, max_rowid:int}
     */
    function orbitraBackfillSourceClickParamsBatch(PDO $pdo, int $sourceId, int $cursor, int $window = 5000, string $scopeSql = ''): array
    {
        $stmt = $pdo->prepare('SELECT id FROM campaigns WHERE source_id = ?');
        $stmt->execute([$sourceId]);
        $campaignIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        $maxRowid = (int) $pdo->query('SELECT COALESCE(MAX(rowid), 0) FROM clicks')->fetchColumn();
        if (!$campaignIds) {
            return ['scanned' => 0, 'updated' => 0, 'cursor' => $maxRowid, 'done' => true, 'max_rowid' => $maxRowid];
        }

        $in = implode(',', $campaignIds);
        $scope = $scopeSql !== '' ? " AND ($scopeSql)" : '';
        $rows = $pdo->query(
            "SELECT rowid AS rid, id, campaign_id, parameters_json FROM clicks
             WHERE rowid > " . (int) $cursor . "
             ORDER BY rowid LIMIT " . max(100, $window)
        )->fetchAll(PDO::FETCH_ASSOC);

        $updates = [];
        $last = $cursor;
        foreach ($rows as $row) {
            $last = (int) $row['rid'];
            if (!in_array((int) $row['campaign_id'], $campaignIds, true)) {
                continue;
            }
            $raw = (string) ($row['parameters_json'] ?? '');
            if ($raw === '' || strpos($raw, 'page_url') === false) {
                continue;
            }
            $stored = json_decode($raw, true);
            if (!is_array($stored)) {
                continue;
            }
            $add = orbitraBackfillClickParams($pdo, $stored, $sourceId);
            if ($add) {
                $updates[(string) $row['id']] = json_encode($stored + $add, JSON_UNESCAPED_UNICODE);
            }
        }

        $updated = 0;
        if ($updates) {
            // The scope check runs in the UPDATE itself: a scoped user cannot
            // touch another owner's clicks even if they share the source.
            $upd = $pdo->prepare("UPDATE clicks SET parameters_json = ? WHERE id = ? AND campaign_id IN ($in)$scope");
            $pdo->beginTransaction();
            try {
                foreach ($updates as $id => $json) {
                    $upd->execute([$json, $id]);
                    $updated += $upd->rowCount();
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
        }

        return [
            'scanned' => count($rows),
            'updated' => $updated,
            'cursor' => $last,
            'done' => count($rows) < max(100, $window) || $last >= $maxRowid,
            'max_rowid' => $maxRowid,
        ];
    }
}
