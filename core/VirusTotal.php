<?php
// core/VirusTotal.php
//
// Domain reputation for link checks: the domains the tracker sends traffic to
// — each checked link's own host and the host its redirect chain ends on — are
// looked up in VirusTotal, and a domain that antivirus engines flag raises an
// alert before an ad platform or a browser blocks it.
//
// Rules:
// - Only the domain REPORT is read (GET /api/v3/domains/{domain}). A URL is
//   never submitted: a submitted URL becomes public on VirusTotal together with
//   its offer parameters and sub ids.
// - The owner's own API key. The free public key allows 4 lookups a minute and
//   500 a day, so a pass does at most ORBITRA_VT_PER_PASS lookups and the day is
//   capped by virustotal_daily_limit. Every domain is re-read once a day.
// - A domain is "flagged" when at least `threshold` engines call it malicious
//   (default 2 — a single engine is often a false positive).
//
// Runs from link_checks_cron.php after the link pass; alerts go to the same
// Telegram chats as link check alerts (notify_link_checks).

/** Lookups per cron pass: the public API's per-minute rate. */
const ORBITRA_VT_PER_PASS = 4;
/** Hours before a domain is looked up again. */
const ORBITRA_VT_RECHECK_HOURS = 24;
/** Minutes before a failed lookup (network, 5xx) is retried. */
const ORBITRA_VT_ERROR_RETRY_MIN = 60;
const ORBITRA_VT_API = 'https://www.virustotal.com/api/v3/domains/';

require_once __DIR__ . '/AutomationNotify.php';

if (!function_exists('orbitraVtSettings')) {

    function orbitraVtSettingValues(PDO $pdo, array $keys): array
    {
        $values = [];
        try {
            $in = implode(',', array_fill(0, count($keys), '?'));
            $stmt = $pdo->prepare("SELECT key, value FROM settings WHERE key IN ($in)");
            $stmt->execute($keys);
            foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $key => $value) {
                $values[(string) $key] = (string) $value;
            }
        } catch (\Throwable $e) {
        }
        return $values;
    }

    function orbitraVtSetSetting(PDO $pdo, string $key, string $value): void
    {
        $pdo->prepare("INSERT INTO settings (key, value, updated_at) VALUES (?, ?, datetime('now'))
            ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = datetime('now')")
            ->execute([$key, $value]);
    }

    function orbitraVtApiKey(PDO $pdo): string
    {
        return trim(orbitraVtSettingValues($pdo, ['virustotal_api_key'])['virustotal_api_key'] ?? '');
    }

    /** The switch panel. The key itself never leaves the server — only a hint. */
    function orbitraVtSettings(PDO $pdo): array
    {
        $v = orbitraVtSettingValues($pdo, ['virustotal_api_key', 'virustotal_enabled', 'virustotal_threshold', 'virustotal_daily_limit']);
        $key = trim($v['virustotal_api_key'] ?? '');
        $threshold = (int) ($v['virustotal_threshold'] ?? 2);
        $limit = (int) ($v['virustotal_daily_limit'] ?? 450);
        return [
            'enabled' => ($v['virustotal_enabled'] ?? '0') === '1',
            'has_key' => $key !== '',
            'key_hint' => $key !== '' ? '…' . substr($key, -4) : '',
            'threshold' => $threshold >= 1 ? min($threshold, 50) : 2,
            'daily_limit' => $limit >= 1 ? min($limit, 1000000) : 450,
        ];
    }

    /** Save; an empty api_key keeps the stored one, clear_key removes it. */
    function orbitraVtSaveSettings(PDO $pdo, array $input): array
    {
        $current = orbitraVtSettings($pdo);
        $key = trim((string) ($input['api_key'] ?? ''));
        if (!empty($input['clear_key'])) {
            orbitraVtSetSetting($pdo, 'virustotal_api_key', '');
        } elseif ($key !== '') {
            if (!preg_match('/^[A-Za-z0-9]{16,128}$/', $key)) {
                throw new InvalidArgumentException('invalid_key');
            }
            orbitraVtSetSetting($pdo, 'virustotal_api_key', $key);
            orbitraVtSetSetting($pdo, 'virustotal_last_error', '');
            orbitraVtSetSetting($pdo, 'virustotal_cooldown_until', '');
        }
        $threshold = (int) ($input['threshold'] ?? $current['threshold']);
        $limit = (int) ($input['daily_limit'] ?? $current['daily_limit']);
        orbitraVtSetSetting($pdo, 'virustotal_enabled', !empty($input['enabled']) ? '1' : '0');
        orbitraVtSetSetting($pdo, 'virustotal_threshold', (string) ($threshold >= 1 ? min($threshold, 50) : $current['threshold']));
        orbitraVtSetSetting($pdo, 'virustotal_daily_limit', (string) ($limit >= 1 ? min($limit, 1000000) : $current['daily_limit']));
        return orbitraVtSettings($pdo);
    }

    function orbitraVtEnsureTable(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS domain_reputation (
            domain TEXT PRIMARY KEY,
            status TEXT,
            malicious INTEGER DEFAULT 0,
            suspicious INTEGER DEFAULT 0,
            harmless INTEGER DEFAULT 0,
            undetected INTEGER DEFAULT 0,
            engines INTEGER DEFAULT 0,
            reputation INTEGER,
            flagged_by TEXT,
            analysis_at DATETIME,
            checked_at DATETIME,
            flagged_since DATETIME,
            error TEXT
        )');
    }

    /** A URL or host → the domain looked up: lower case, no www., no IPs. */
    function orbitraVtNormalizeHost(string $urlOrHost): ?string
    {
        $raw = trim($urlOrHost);
        if ($raw === '') {
            return null;
        }
        $host = str_contains($raw, '://') ? (string) parse_url($raw, PHP_URL_HOST) : $raw;
        $host = strtolower(rtrim(trim($host, '[]'), '.'));
        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) || !str_contains($host, '.')
            || !preg_match('/^[a-z0-9.-]{1,253}$/', $host) || $host === 'localhost') {
            return null;
        }
        return $host;
    }

    /**
     * Domains of the checked links: host => labels of the links that use it
     * (their own address or where their chain ends).
     *
     * @return array<string,string[]>
     */
    function orbitraVtScopeHosts(PDO $pdo): array
    {
        $hosts = [];
        try {
            $rows = $pdo->query('SELECT label, url, final_url FROM link_checks WHERE is_enabled = 1')->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return [];
        }
        foreach ($rows as $row) {
            foreach ([(string) $row['url'], (string) ($row['final_url'] ?? '')] as $url) {
                $host = orbitraVtNormalizeHost($url);
                if ($host !== null) {
                    $hosts[$host][] = (string) $row['label'];
                }
            }
        }
        foreach ($hosts as $host => $labels) {
            $hosts[$host] = array_values(array_unique($labels));
        }
        return $hosts;
    }

    /** Default transport: [http code, body, transport error]. */
    function orbitraVtHttpGet(string $url, string $apiKey): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['x-apikey: ' . $apiKey, 'Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        return [$code, is_string($body) ? $body : '', $error];
    }

    /**
     * Look one domain up. $fetch(url, key) → [code, body, error] (tests).
     *
     * @return array{ok:bool,status:string,malicious:int,suspicious:int,harmless:int,undetected:int,engines:int,
     *               reputation:?int,flagged_by:string[],analysis_at:?string,error:string,quota:bool,auth:bool}
     */
    function orbitraVtLookup(string $domain, string $apiKey, int $threshold, ?callable $fetch = null): array
    {
        [$code, $body, $error] = $fetch !== null
            ? $fetch(ORBITRA_VT_API . rawurlencode($domain), $apiKey)
            : orbitraVtHttpGet(ORBITRA_VT_API . rawurlencode($domain), $apiKey);
        $result = [
            'ok' => false, 'status' => 'error', 'malicious' => 0, 'suspicious' => 0, 'harmless' => 0,
            'undetected' => 0, 'engines' => 0, 'reputation' => null, 'flagged_by' => [], 'analysis_at' => null,
            'error' => '', 'quota' => false, 'auth' => false,
        ];
        if ($error !== '') {
            $result['error'] = 'transport: ' . $error;
            return $result;
        }
        $decoded = json_decode($body, true);
        if ($code === 404) {
            // VirusTotal has never seen the domain: no verdict, not an error.
            $result['ok'] = true;
            $result['status'] = 'unknown';
            return $result;
        }
        if ($code !== 200 || !is_array($decoded) || !isset($decoded['data']['attributes'])) {
            $apiCode = is_array($decoded) ? (string) ($decoded['error']['code'] ?? '') : '';
            $result['quota'] = $code === 429 || $apiCode === 'QuotaExceededError' || $apiCode === 'TooManyRequestsError';
            $result['auth'] = $code === 401 || $apiCode === 'WrongCredentialsError' || $apiCode === 'AuthenticationRequiredError';
            $result['error'] = 'HTTP ' . $code . ($apiCode !== '' ? ' ' . $apiCode : '');
            return $result;
        }
        $attrs = $decoded['data']['attributes'];
        $stats = is_array($attrs['last_analysis_stats'] ?? null) ? $attrs['last_analysis_stats'] : [];
        foreach (['malicious', 'suspicious', 'harmless', 'undetected'] as $field) {
            $result[$field] = max(0, (int) ($stats[$field] ?? 0));
        }
        $result['engines'] = array_sum(array_map('intval', $stats));
        $result['reputation'] = isset($attrs['reputation']) ? (int) $attrs['reputation'] : null;
        foreach ((array) ($attrs['last_analysis_results'] ?? []) as $engine => $verdict) {
            if (is_array($verdict) && ($verdict['category'] ?? '') === 'malicious') {
                $result['flagged_by'][] = substr((string) ($verdict['engine_name'] ?? $engine), 0, 60);
            }
        }
        sort($result['flagged_by']);
        $result['flagged_by'] = array_slice($result['flagged_by'], 0, 20);
        $result['analysis_at'] = isset($attrs['last_analysis_date']) ? gmdate('Y-m-d H:i:s', (int) $attrs['last_analysis_date']) : null;
        $result['ok'] = true;
        $result['status'] = $result['malicious'] >= $threshold ? 'flagged' : 'clean';
        return $result;
    }

    /**
     * One pass: look up the domains that are due, within the per-pass and daily
     * budget, and alert on changes. $opts: fetch, broadcast, now (tests).
     */
    function orbitraVtPass(PDO $pdo, array $opts = []): array
    {
        $stats = ['looked_up' => 0, 'flagged' => 0, 'cleared' => 0, 'skipped' => ''];
        $settings = orbitraVtSettings($pdo);
        $apiKey = orbitraVtApiKey($pdo);
        if (!$settings['enabled'] || $apiKey === '') {
            $stats['skipped'] = 'disabled';
            return $stats;
        }
        $now = (int) ($opts['now'] ?? time());
        $runtime = orbitraVtSettingValues($pdo, ['virustotal_cooldown_until', 'virustotal_day', 'virustotal_day_count']);
        $cooldown = (int) ($runtime['virustotal_cooldown_until'] ?? 0);
        if ($cooldown > $now) {
            $stats['skipped'] = 'cooldown';
            return $stats;
        }
        $today = gmdate('Y-m-d', $now);
        $used = ($runtime['virustotal_day'] ?? '') === $today ? (int) ($runtime['virustotal_day_count'] ?? 0) : 0;
        if ($used >= $settings['daily_limit']) {
            $stats['skipped'] = 'daily_limit';
            return $stats;
        }

        orbitraVtEnsureTable($pdo);
        $scope = orbitraVtScopeHosts($pdo);
        if ($scope === []) {
            return $stats;
        }
        $known = [];
        foreach ($pdo->query('SELECT * FROM domain_reputation')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $known[(string) $row['domain']] = $row;
        }
        // Due: never looked up first, then the oldest; failed lookups after an hour.
        $due = [];
        foreach (array_keys($scope) as $host) {
            $row = $known[$host] ?? null;
            if ($row === null || empty($row['checked_at'])) {
                $due[$host] = 0;
                continue;
            }
            $checked = strtotime((string) $row['checked_at'] . ' UTC') ?: 0;
            $wait = ($row['status'] ?? '') === 'error' ? ORBITRA_VT_ERROR_RETRY_MIN * 60 : ORBITRA_VT_RECHECK_HOURS * 3600;
            if ($now - $checked >= $wait) {
                $due[$host] = $checked;
            }
        }
        asort($due);

        $upsert = $pdo->prepare('INSERT INTO domain_reputation
                (domain, status, malicious, suspicious, harmless, undetected, engines, reputation, flagged_by, analysis_at, checked_at, flagged_since, error)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(domain) DO UPDATE SET status = excluded.status, malicious = excluded.malicious,
                suspicious = excluded.suspicious, harmless = excluded.harmless, undetected = excluded.undetected,
                engines = excluded.engines, reputation = excluded.reputation, flagged_by = excluded.flagged_by,
                analysis_at = excluded.analysis_at, checked_at = excluded.checked_at,
                flagged_since = excluded.flagged_since, error = excluded.error');
        $nowSql = gmdate('Y-m-d H:i:s', $now);
        $events = [];
        $stoppedBy = '';
        foreach (array_keys($due) as $host) {
            if ($stats['looked_up'] >= ORBITRA_VT_PER_PASS || $used >= $settings['daily_limit']) {
                break;
            }
            $lookup = orbitraVtLookup($host, $apiKey, $settings['threshold'], $opts['fetch'] ?? null);
            $stats['looked_up']++;
            $used++;
            if ($lookup['auth']) {
                $stoppedBy = 'auth';
                orbitraVtSetSetting($pdo, 'virustotal_last_error', 'auth');
                orbitraVtSetSetting($pdo, 'virustotal_cooldown_until', (string) ($now + 3600));
                break;
            }
            if ($lookup['quota']) {
                $stoppedBy = 'quota';
                // Per-minute rate or the day's quota: wait, and do not record the domain as failed.
                orbitraVtSetSetting($pdo, 'virustotal_last_error', 'quota');
                orbitraVtSetSetting($pdo, 'virustotal_cooldown_until', (string) ($now + 600));
                break;
            }
            $previous = $known[$host] ?? null;
            $wasFlagged = ($previous['status'] ?? '') === 'flagged';
            $status = $lookup['ok'] ? $lookup['status'] : 'error';
            if (!$lookup['ok'] && $previous !== null) {
                // A failed lookup keeps the last verdict; only the error and the time change.
                $pdo->prepare('UPDATE domain_reputation SET checked_at = ?, error = ?, status = CASE WHEN status IN (\'flagged\', \'clean\', \'unknown\') THEN status ELSE \'error\' END WHERE domain = ?')
                    ->execute([$nowSql, $lookup['error'], $host]);
                // Retry in an hour, not in a day: pretend the check is older.
                if (in_array($previous['status'] ?? '', ['flagged', 'clean', 'unknown'], true)) {
                    $pdo->prepare('UPDATE domain_reputation SET checked_at = ? WHERE domain = ?')
                        ->execute([gmdate('Y-m-d H:i:s', $now - ORBITRA_VT_RECHECK_HOURS * 3600 + ORBITRA_VT_ERROR_RETRY_MIN * 60), $host]);
                }
                continue;
            }
            $flaggedSince = $status === 'flagged' ? ($wasFlagged ? ($previous['flagged_since'] ?? $nowSql) : $nowSql) : null;
            $upsert->execute([
                $host, $status, $lookup['malicious'], $lookup['suspicious'], $lookup['harmless'], $lookup['undetected'],
                $lookup['engines'], $lookup['reputation'], json_encode($lookup['flagged_by']), $lookup['analysis_at'],
                $nowSql, $flaggedSince, $lookup['ok'] ? null : $lookup['error'],
            ]);
            if ($status === 'flagged' && !$wasFlagged) {
                $stats['flagged']++;
                $events[] = ['kind' => 'flagged', 'domain' => $host, 'lookup' => $lookup, 'labels' => $scope[$host]];
            } elseif ($wasFlagged && $status === 'clean') {
                $stats['cleared']++;
                $events[] = ['kind' => 'cleared', 'domain' => $host, 'lookup' => $lookup, 'labels' => $scope[$host]];
            }
        }
        orbitraVtSetSetting($pdo, 'virustotal_day', $today);
        orbitraVtSetSetting($pdo, 'virustotal_day_count', (string) $used);
        orbitraVtSetSetting($pdo, 'virustotal_last_run_at', $nowSql);
        if ($stats['looked_up'] > 0 && $stoppedBy === '') {
            orbitraVtSetSetting($pdo, 'virustotal_last_error', '');
        }
        $stats['skipped'] = $stoppedBy;
        orbitraVtNotify($pdo, $events, $opts['broadcast'] ?? null);
        return $stats;
    }

    /** One Telegram message per change, to the link check chats. */
    function orbitraVtNotify(PDO $pdo, array $events, ?callable $broadcast = null): int
    {
        $sent = 0;
        foreach ($events as $event) {
            $build = static function (string $lang) use ($event): string {
                $names = implode(', ', array_slice($event['labels'], 0, 5));
                if (count($event['labels']) > 5) {
                    $names .= ', ' . orbitraLinkChecksText($lang, 'more', ['count' => count($event['labels']) - 5]);
                }
                if ($event['kind'] === 'cleared') {
                    return orbitraLinkChecksText($lang, 'vt_cleared', ['domain' => $event['domain']]);
                }
                return orbitraLinkChecksText($lang, 'vt_flagged', [
                    'domain' => $event['domain'],
                    'count' => $event['lookup']['malicious'],
                    'total' => $event['lookup']['engines'],
                    'engines' => implode(', ', array_slice($event['lookup']['flagged_by'], 0, 5)),
                    'names' => $names,
                ]);
            };
            $sent += $broadcast !== null ? (int) $broadcast($build)
                : orbitraAutomationBroadcast($pdo, $build, ['flag' => 'notify_link_checks']);
        }
        return $sent;
    }

    /**
     * Reputation of the domains a list of link check rows touches, attached as
     * row['reputation'] = ['url' => …|null, 'final' => …|null].
     */
    function orbitraVtAttach(PDO $pdo, array $rows): array
    {
        $hosts = [];
        foreach ($rows as $row) {
            foreach ([(string) ($row['url'] ?? ''), (string) ($row['final_url'] ?? '')] as $url) {
                $host = orbitraVtNormalizeHost($url);
                if ($host !== null) {
                    $hosts[$host] = true;
                }
            }
        }
        $known = [];
        if ($hosts !== []) {
            try {
                $in = implode(',', array_fill(0, count($hosts), '?'));
                $stmt = $pdo->prepare("SELECT domain, status, malicious, suspicious, engines, flagged_by, checked_at, analysis_at
                    FROM domain_reputation WHERE domain IN ($in)");
                $stmt->execute(array_keys($hosts));
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $rep) {
                    $known[(string) $rep['domain']] = orbitraVtPublicRow($rep);
                }
            } catch (\Throwable $e) {
                // Table not created yet (feature never used).
            }
        }
        foreach ($rows as $i => $row) {
            $urlHost = orbitraVtNormalizeHost((string) ($row['url'] ?? ''));
            $finalHost = orbitraVtNormalizeHost((string) ($row['final_url'] ?? ''));
            $rows[$i]['reputation'] = [
                'url' => $urlHost !== null ? ($known[$urlHost] ?? null) : null,
                'final' => $finalHost !== null && $finalHost !== $urlHost ? ($known[$finalHost] ?? null) : null,
            ];
        }
        return $rows;
    }

    function orbitraVtPublicRow(array $rep): array
    {
        $flaggedBy = json_decode((string) ($rep['flagged_by'] ?? ''), true);
        return [
            'domain' => (string) $rep['domain'],
            'status' => (string) $rep['status'],
            'malicious' => (int) $rep['malicious'],
            'suspicious' => (int) ($rep['suspicious'] ?? 0),
            'engines' => (int) $rep['engines'],
            'flagged_by' => is_array($flaggedBy) ? $flaggedBy : [],
            'checked_at_ts' => !empty($rep['checked_at']) ? (strtotime($rep['checked_at'] . ' UTC') ?: null) : null,
            'flagged_since_ts' => !empty($rep['flagged_since']) ? (strtotime($rep['flagged_since'] . ' UTC') ?: null) : null,
        ];
    }

    /** Settings card data: switch panel, today's usage, coverage, flagged domains. */
    function orbitraVtStatus(PDO $pdo): array
    {
        $settings = orbitraVtSettings($pdo);
        $runtime = orbitraVtSettingValues($pdo, ['virustotal_day', 'virustotal_day_count', 'virustotal_last_error',
            'virustotal_last_run_at', 'virustotal_cooldown_until']);
        $scope = orbitraVtScopeHosts($pdo);
        $flagged = [];
        $checked = 0;
        try {
            orbitraVtEnsureTable($pdo);
            foreach ($pdo->query('SELECT * FROM domain_reputation ORDER BY malicious DESC, domain')->fetchAll(PDO::FETCH_ASSOC) as $rep) {
                $host = (string) $rep['domain'];
                if (!isset($scope[$host])) {
                    continue;
                }
                if (!empty($rep['checked_at'])) {
                    $checked++;
                }
                if ($rep['status'] === 'flagged') {
                    $flagged[] = orbitraVtPublicRow($rep) + ['used_by' => array_slice($scope[$host], 0, 10)];
                }
            }
        } catch (\Throwable $e) {
        }
        $cooldown = (int) ($runtime['virustotal_cooldown_until'] ?? 0);
        return $settings + [
            'used_today' => ($runtime['virustotal_day'] ?? '') === gmdate('Y-m-d') ? (int) ($runtime['virustotal_day_count'] ?? 0) : 0,
            'last_error' => (string) ($runtime['virustotal_last_error'] ?? ''),
            'last_run_ts' => !empty($runtime['virustotal_last_run_at']) ? (strtotime($runtime['virustotal_last_run_at'] . ' UTC') ?: null) : null,
            'cooldown_until_ts' => $cooldown > time() ? $cooldown : null,
            'domains_total' => count($scope),
            'domains_checked' => $checked,
            'flagged' => $flagged,
        ];
    }

    /** "Test key": one lookup of a well-known domain. */
    function orbitraVtTestKey(string $apiKey, ?callable $fetch = null): array
    {
        $lookup = orbitraVtLookup('google.com', $apiKey, 2, $fetch);
        if ($lookup['ok']) {
            return ['ok' => true, 'error' => ''];
        }
        return ['ok' => false, 'error' => $lookup['auth'] ? 'auth' : ($lookup['quota'] ? 'quota' : $lookup['error'])];
    }
}
