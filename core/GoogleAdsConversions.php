<?php

// Server-side conversion upload to Google Ads (offline click conversions,
// ConversionUploadService.UploadClickConversions). The counterpart of
// FacebookConversions / TikTokConversions for Google traffic: a postback on a
// click that arrived with gclid / gbraid / wbraid becomes a conversion of the
// chosen conversion action, so Smart Bidding optimises on real leads and sales.
//
// Configuration lives on a campaign pixel of type 'google_ads':
//   - connection_id — the Google Ads cost connection (aggregator_connections,
//     engine 'google_ads') whose OAuth refresh token signs the upload;
//   - mapping_json  — {tracker status => conversion action}, the action given as
//     its resource name customers/{cid}/conversionActions/{id} (or a bare id, then
//     the connection's own customer). Unmapped statuses are not sent;
//   - proxy_url     — optional egress proxy (else the connection's proxy).
//
// Live events ride the S2S retry queue like Meta CAPI. Google access tokens live
// an hour, so a queue row never stores one: it carries auth_ref
// 'google_ads:<connection id>' and the worker (postback_queue_cron.php) mints the
// Authorization header at send time through authorizeQueueRow().

require_once __DIR__ . '/../aggregator_engines/GoogleAdsEngine.php';

if (!function_exists('orbitraPostbackTransactionActive')) {
    /**
     * Whether a SQLite transaction is really open on this connection. Canonical
     * copy and rationale: core/PostbackDelivery.php (PHP < 8.4 cannot see a raw
     * BEGIN through PDO::inTransaction()).
     */
    function orbitraPostbackTransactionActive(PDO $pdo): bool
    {
        if (PHP_VERSION_ID >= 80400) {
            return $pdo->inTransaction();
        }
        try {
            $started = $pdo->exec('BEGIN DEFERRED');
            if ($started === false) {
                return str_contains((string) ($pdo->errorInfo()[2] ?? ''), 'within a transaction');
            }
        } catch (\Throwable $e) {
            return str_contains($e->getMessage(), 'within a transaction');
        }
        try {
            $pdo->exec('ROLLBACK');
        } catch (\Throwable $e) {
        }
        return false;
    }
}

class GoogleAdsConversions
{
    public const AUTH_REF_PREFIX = 'google_ads:';

    /** Click identifiers Google accepts, in order of preference. */
    private const CLICK_ID_KEYS = ['gclid', 'gbraid', 'wbraid'];

    /**
     * Conversion upload error codes that mean "the same conversion is already in
     * Google Ads" — a resend after a lost response. Counted as delivered.
     */
    private const DUPLICATE_CODES = ['CLICK_CONVERSION_ALREADY_EXISTS', 'DUPLICATE_ORDER_ID'];

    /**
     * Codes worth retrying: the click is not visible to the upload service yet
     * (fresh clicks take hours), the conversion action was just created, or the
     * API itself is busy. The queue backoff (1m … 24h) covers a full day.
     */
    private const RETRYABLE_CODES = [
        'CLICK_NOT_FOUND', 'TOO_RECENT_CONVERSION_ACTION', 'TOO_RECENT_EVENT',
        'CONCURRENT_MODIFICATION', 'INTERNAL_ERROR', 'TRANSIENT_ERROR',
        'RESOURCE_EXHAUSTED', 'RESOURCE_TEMPORARILY_EXHAUSTED', 'DEADLINE_EXCEEDED',
        'OAUTH_TOKEN_EXPIRED', 'OAUTH_TOKEN_INVALID',
    ];

    /** Codes that only say the click identifier itself is unusable (test button). */
    private const CLICK_ONLY_CODES = [
        'UNPARSEABLE_GCLID', 'CLICK_NOT_FOUND', 'INVALID_CUSTOMER_FOR_CLICK',
        'EXPIRED_EVENT', 'CONVERSION_PRECEDES_EVENT', 'UNPARSEABLE_GBRAID', 'UNPARSEABLE_WBRAID',
    ];

    /** Tracker statuses offered in the mapping editor. */
    public static function mappableStatuses(): array
    {
        return ['lead', 'registration', 'deposit', 'sale', 'rejected', 'trash'];
    }

    public static function isConfigured(array $pixel): bool
    {
        return (int) ($pixel['connection_id'] ?? 0) > 0;
    }

    /**
     * The conversion action this tracker status is uploaded as, or null. Unlike
     * Meta/TikTok there is no default table: Google conversion actions are the
     * advertiser's own objects, so only an explicit mapping sends anything.
     */
    public static function resolveAction(array $pixel, string $status): ?string
    {
        $needle = strtolower(trim($status));
        if ($needle === '' || empty($pixel['mapping_json'])) {
            return null;
        }
        $decoded = json_decode((string) $pixel['mapping_json'], true);
        if (!is_array($decoded)) {
            return null;
        }
        $mapping = array_change_key_case($decoded, CASE_LOWER);
        $action = trim((string) ($mapping[$needle] ?? ''));
        return $action === '' ? null : $action;
    }

    /**
     * Normalise a mapped action to [owner customer id, resource name]. A bare id
     * belongs to the connection's customer; a resource name keeps its owner (an
     * action owned by the manager account under cross-account tracking is
     * uploaded to the manager).
     *
     * @return array{0:string,1:string}|null
     */
    public static function actionResource(string $action, string $connectionCustomerId): ?array
    {
        $action = trim($action);
        if (preg_match('#^customers/(\d+)/conversionActions/(\d+)$#', $action, $m)) {
            return [$m[1], $action];
        }
        $cid = GoogleAdsEngine::cidDigits($connectionCustomerId);
        if ($cid !== '' && preg_match('/^\d+$/', $action)) {
            return [$cid, 'customers/' . $cid . '/conversionActions/' . $action];
        }
        return null;
    }

    /**
     * The click identifier to upload with: gclid wins, then the iOS app/web
     * identifiers gbraid and wbraid.
     *
     * @return array{0:string,1:string}|null [field name, value]
     */
    public static function clickIdentifier(array $clickParams): ?array
    {
        foreach (self::CLICK_ID_KEYS as $key) {
            $value = trim((string) ($clickParams[$key] ?? ''));
            if ($value !== '' && strlen($value) <= 512 && !preg_match('/[\s{}]/', $value)) {
                return [$key, $value];
            }
        }
        return null;
    }

    public static function uploadUrl(string $customerId): string
    {
        return GoogleAdsEngine::API_BASE . GoogleAdsEngine::API_VERSION
            . '/customers/' . GoogleAdsEngine::cidDigits($customerId) . ':uploadClickConversions';
    }

    public static function isUploadRequest(string $url): bool
    {
        $parts = parse_url($url);
        return ($parts['host'] ?? '') === 'googleads.googleapis.com'
            && preg_match('#/customers/\d+:uploadClickConversions$#', (string) ($parts['path'] ?? '')) === 1;
    }

    /** Google's conversion timestamp format: yyyy-mm-dd hh:mm:ss+00:00. */
    public static function formatTime(int $timestamp): string
    {
        return gmdate('Y-m-d H:i:s', $timestamp) . '+00:00';
    }

    /**
     * The UploadClickConversions request body for one conversion.
     *
     * @param array{0:string,1:string} $clickIdentifier
     */
    public static function buildPayload(string $actionResource, array $clickIdentifier, array $ctx, bool $validateOnly = false): array
    {
        [$idField, $idValue] = $clickIdentifier;
        $conversion = [
            $idField => $idValue,
            'conversionAction' => $actionResource,
            'conversionDateTime' => self::formatTime((int) ($ctx['event_time'] ?? time())),
        ];
        $payout = (float) ($ctx['payout'] ?? 0);
        if ($payout > 0) {
            $conversion['conversionValue'] = round($payout, 4);
            $conversion['currencyCode'] = strtoupper((string) ($ctx['currency'] ?? 'USD'));
        }
        // order_id makes a resend idempotent on Google's side (DUPLICATE_ORDER_ID),
        // and it is the same event id Meta/TikTok deduplicate on.
        $orderId = trim((string) ($ctx['event_id'] ?? ''));
        if ($orderId !== '') {
            $conversion['orderId'] = substr($orderId, 0, 100);
        }
        return [
            'conversions' => [$conversion],
            // Without partialFailure one bad row fails the whole request with a
            // bare 400; with it the per-row reason comes back in partialFailureError.
            'partialFailure' => true,
            'validateOnly' => $validateOnly,
        ];
    }

    /** The Google Ads cost connection a pixel points at, with decoded credentials. */
    public static function loadConnection(PDO $pdo, int $connectionId): ?array
    {
        if ($connectionId <= 0) {
            return null;
        }
        $stmt = $pdo->prepare("SELECT id, name, credentials_json FROM aggregator_connections WHERE id = ? AND engine = 'google_ads' LIMIT 1");
        $stmt->execute([$connectionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!$row) {
            return null;
        }
        $credentials = json_decode((string) ($row['credentials_json'] ?? ''), true);
        if (!is_array($credentials)) {
            return null;
        }
        return ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'credentials' => $credentials];
    }

    /**
     * Resolve everything needed to upload this conversion, or explain why not.
     *
     * @return array{action:string,customer_id:string,click_id:array}|array{skip:string}
     */
    public static function prepare(PDO $pdo, array $pixel, array $ctx): array
    {
        $action = self::resolveAction($pixel, (string) ($ctx['status'] ?? ''));
        if ($action === null) {
            return ['skip' => 'unmapped'];
        }
        $connection = self::loadConnection($pdo, (int) ($pixel['connection_id'] ?? 0));
        if ($connection === null) {
            return ['skip' => 'connection'];
        }
        $resource = self::actionResource($action, (string) ($connection['credentials']['customer_id'] ?? ''));
        if ($resource === null) {
            return ['skip' => 'action'];
        }
        $clickParams = is_array($ctx['click_params'] ?? null) ? $ctx['click_params'] : [];
        $clickId = self::clickIdentifier($clickParams);
        if ($clickId === null) {
            return ['skip' => 'click_id'];
        }
        return ['action' => $resource[1], 'customer_id' => $resource[0], 'click_id' => $clickId];
    }

    public static function enqueue(PDO $pdo, array $pixel, array $click, array $ctx, ?int $conversionId): bool
    {
        if (!self::isConfigured($pixel)) {
            return false;
        }
        $prepared = self::prepare($pdo, $pixel, $ctx);
        if (isset($prepared['skip'])) {
            if ($prepared['skip'] !== 'unmapped') {
                self::logSkipped($pdo, $pixel, (string) ($ctx['status'] ?? ''), $conversionId, $prepared['skip']);
            }
            return false;
        }
        $payload = self::buildPayload($prepared['action'], $prepared['click_id'], $ctx);
        $stmt = $pdo->prepare("
            INSERT INTO s2s_postbacks_log
                (conversion_id, url, method, status, attempts, next_retry_at, postback_id,
                 payload_json, content_type, proxy_url, headers_json, auth_ref, updated_at)
            VALUES (?, ?, 'POST', 'pending', 0, datetime('now'), NULL, ?, 'application/json', ?, NULL, ?, datetime('now'))
        ");
        $stmt->execute([
            $conversionId,
            self::uploadUrl($prepared['customer_id']),
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            trim((string) ($pixel['proxy_url'] ?? '')) ?: null,
            self::AUTH_REF_PREFIX . (int) $pixel['connection_id'],
        ]);
        return true;
    }

    /**
     * Whether an existing queue row already carries this conversion (same upload
     * customer, conversion action and order id). Used by the postback path so a
     * repeated postback does not upload twice.
     */
    public static function rowMatches(array $row, string $customerId, string $actionResource, string $orderId): bool
    {
        if (!self::sameUploadCustomer((string) ($row['url'] ?? ''), $customerId)) {
            return false;
        }
        $payload = json_decode((string) ($row['payload_json'] ?? ''), true);
        $conversion = is_array($payload) ? ($payload['conversions'][0] ?? null) : null;
        return is_array($conversion)
            && ($conversion['conversionAction'] ?? '') === $actionResource
            && ($conversion['orderId'] ?? '') === substr($orderId, 0, 100);
    }

    /** Same customer even when the row was queued under an older API version. */
    private static function sameUploadCustomer(string $url, string $customerId): bool
    {
        return self::isUploadRequest($url)
            && str_ends_with((string) parse_url($url, PHP_URL_PATH), '/customers/' . GoogleAdsEngine::cidDigits($customerId) . ':uploadClickConversions');
    }

    /**
     * Headers and proxy for a queued upload, minted at send time.
     *
     * @return array{headers:string[],proxy_url:string}
     * @throws GoogleAdsAuthError
     */
    public static function authorizeQueueRow(PDO $pdo, string $authRef): array
    {
        if (!str_starts_with($authRef, self::AUTH_REF_PREFIX)) {
            throw new GoogleAdsAuthError('Unknown auth reference ' . $authRef, false);
        }
        $connection = self::loadConnection($pdo, (int) substr($authRef, strlen(self::AUTH_REF_PREFIX)));
        if ($connection === null) {
            throw new GoogleAdsAuthError('Google Ads connection was deleted — reconnect the account and re-save the campaign pixel.', false);
        }
        return self::authorize($connection['credentials']);
    }

    /**
     * @return array{headers:string[],proxy_url:string}
     * @throws GoogleAdsAuthError
     */
    public static function authorize(array $credentials): array
    {
        try {
            $accessToken = GoogleAdsEngine::getAccessToken($credentials);
        } catch (\Throwable $e) {
            // A revoked refresh token is fixed by reconnecting the account — keep
            // retrying through the backoff window so a same-day reconnect still
            // delivers the conversion.
            throw new GoogleAdsAuthError($e->getMessage(), true);
        }
        $headers = [
            'Authorization: Bearer ' . $accessToken,
            'developer-token: ' . trim((string) ($credentials['developer_token'] ?? '')),
        ];
        $login = GoogleAdsEngine::loginCustomerId($credentials);
        if ($login !== '') {
            $headers[] = 'login-customer-id: ' . $login;
        }
        return ['headers' => $headers, 'proxy_url' => trim((string) ($credentials['proxy_url'] ?? ''))];
    }

    /**
     * Interpret an UploadClickConversions response.
     *
     * @return array{success:bool,retryable:bool,message:string,codes:string[],response_json:?string}
     */
    public static function evaluate(int $httpCode, $body, string $curlError): array
    {
        if ($curlError !== '') {
            return self::verdict(false, true, 'Transport error: ' . self::scrub($curlError), [], null);
        }
        $decoded = is_string($body) ? json_decode($body, true) : null;

        if ($httpCode < 200 || $httpCode >= 300) {
            $error = is_array($decoded) ? ($decoded['error'] ?? $decoded[0]['error'] ?? null) : null;
            $codes = self::errorCodes($error);
            $message = 'HTTP ' . $httpCode . (is_array($error) ? ': ' . self::scrub(GoogleAdsEngine::errorMessage($error)) : '');
            $retryable = $httpCode === 0 || $httpCode === 401 || $httpCode === 429 || $httpCode >= 500
                || (bool) array_intersect($codes, self::RETRYABLE_CODES);
            return self::verdict(false, $retryable, $message, $codes, self::summary($codes, $message, null));
        }
        if (!is_array($decoded)) {
            return self::verdict(false, true, 'Unreadable Google Ads response (HTTP ' . $httpCode . ')', [], null);
        }

        $jobId = isset($decoded['jobId']) ? (string) $decoded['jobId'] : null;
        $failure = $decoded['partialFailureError'] ?? null;
        if (!is_array($failure) || (int) ($failure['code'] ?? 0) === 0) {
            return self::verdict(true, false, 'Google Ads accepted the conversion.', [], self::summary([], 'accepted', $jobId));
        }
        $codes = self::errorCodes($failure);
        $message = self::scrub(GoogleAdsEngine::errorMessage($failure));
        if ($codes && !array_diff($codes, self::DUPLICATE_CODES)) {
            return self::verdict(true, false, 'Already uploaded: ' . $message, $codes, self::summary($codes, $message, $jobId));
        }
        $retryable = $codes && !array_diff($codes, self::RETRYABLE_CODES);
        return self::verdict(false, $retryable, $message, $codes, self::summary($codes, $message, $jobId));
    }

    /**
     * What the queue keeps of a response: error codes, the scrubbed message and
     * Google's job id. Never the echoed conversion — it carries the gclid, a
     * visitor-level identifier the logs must not hold (same rule as
     * MetaCapiResponse's sanitised diagnostics).
     */
    private static function summary(array $codes, string $message, ?string $jobId): string
    {
        return json_encode(array_filter([
            'provider' => 'google_ads',
            'codes' => $codes ?: null,
            'message' => substr($message, 0, 500),
            'job_id' => $jobId,
        ], static fn($v) => $v !== null), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Strip anything shaped like a click identifier or bearer token from text. */
    private static function scrub(string $text): string
    {
        $text = preg_replace('/\b(gclid|gbraid|wbraid)\s*[=:]\s*"?[A-Za-z0-9_\-.~]+"?/i', '$1=[redacted]', $text) ?? $text;
        $text = preg_replace('/\bya29\.[A-Za-z0-9_\-.]+/', '[token]', $text) ?? $text;
        return preg_replace('/Bearer\s+[A-Za-z0-9_\-.~+\/=]+/i', 'Bearer [token]', $text) ?? $text;
    }

    /** Whether every error only concerns the click identifier (test with a fake gclid). */
    public static function onlyClickErrors(array $codes): bool
    {
        return $codes !== [] && !array_diff($codes, self::CLICK_ONLY_CODES);
    }

    /**
     * Upload directly (test button). validateOnly checks credentials, developer
     * token and the conversion action without recording a conversion.
     *
     * @return array{success:bool,retryable:bool,message:string,codes:string[],response_json:?string}
     */
    public static function send(array $credentials, string $customerId, array $payload, string $proxyUrl = ''): array
    {
        try {
            $auth = self::authorize($credentials);
        } catch (GoogleAdsAuthError $e) {
            return self::verdict(false, $e->retryable, $e->getMessage(), [], null);
        }
        $ch = curl_init(self::uploadUrl($customerId));
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $auth['headers']),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $proxy = trim($proxyUrl) !== '' ? trim($proxyUrl) : $auth['proxy_url'];
        if ($proxy !== '') {
            GoogleAdsEngine::applyProxy($ch, ['proxy_url' => $proxy]);
        }
        $body = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);
        return self::evaluate($httpCode, $body, $curlError);
    }

    /**
     * Enabled "Import from clicks" conversion actions visible to the connection's
     * customer — what the mapping editor offers.
     *
     * @return array<int,array{resource_name:string,id:string,name:string,owner_customer_id:string,category:string}>
     */
    public static function listConversionActions(array $credentials): array
    {
        $customerId = GoogleAdsEngine::cidDigits($credentials['customer_id'] ?? '');
        if ($customerId === '') {
            throw new RuntimeException('Google Ads connection has no customer ID.');
        }
        $accessToken = GoogleAdsEngine::getAccessToken($credentials);
        $url = GoogleAdsEngine::API_BASE . GoogleAdsEngine::API_VERSION . "/customers/$customerId/googleAds:searchStream";
        $rows = GoogleAdsEngine::searchStream($url, $credentials, $accessToken,
            "SELECT conversion_action.resource_name, conversion_action.id, conversion_action.name, "
            . "conversion_action.owner_customer, conversion_action.category "
            . "FROM conversion_action "
            . "WHERE conversion_action.type = 'UPLOAD_CLICKS' AND conversion_action.status = 'ENABLED' "
            . "ORDER BY conversion_action.name");
        $actions = [];
        foreach ($rows as $row) {
            $action = $row['conversionAction'] ?? [];
            $resource = (string) ($action['resourceName'] ?? '');
            if (!preg_match('#^customers/(\d+)/conversionActions/(\d+)$#', $resource, $m)) {
                continue;
            }
            $owner = (string) ($action['ownerCustomer'] ?? '');
            $actions[] = [
                'resource_name' => $resource,
                'id' => $m[2],
                'name' => (string) ($action['name'] ?? $m[2]),
                'owner_customer_id' => preg_match('#^customers/(\d+)$#', $owner, $o) ? $o[1] : $m[1],
                'category' => (string) ($action['category'] ?? ''),
            ];
        }
        return $actions;
    }

    /** @return string[] distinct error code values (CLICK_NOT_FOUND, …) */
    public static function errorCodes($error): array
    {
        if (!is_array($error)) {
            return [];
        }
        $codes = [];
        foreach ((array) ($error['details'] ?? []) as $detail) {
            foreach ((array) ($detail['errors'] ?? []) as $item) {
                foreach ((array) ($item['errorCode'] ?? []) as $value) {
                    if (is_string($value) && $value !== '') {
                        $codes[] = $value;
                    }
                }
            }
        }
        if (!$codes && isset($error['status']) && is_string($error['status'])) {
            $codes[] = $error['status']; // gRPC status (RESOURCE_EXHAUSTED, INTERNAL, …)
        }
        return array_values(array_unique($codes));
    }

    private static function verdict(bool $success, bool $retryable, string $message, array $codes, ?string $responseJson): array
    {
        return [
            'success' => $success,
            'retryable' => $retryable,
            'message' => $message,
            'codes' => $codes,
            'response_json' => $responseJson,
        ];
    }

    /**
     * Leave a trace when a mapped status could not be uploaded, so "Google Ads
     * shows no conversions" is diagnosable from the system log.
     */
    private static function logSkipped(PDO $pdo, array $pixel, string $status, ?int $conversionId, string $reason): void
    {
        $inTransaction = orbitraPostbackTransactionActive($pdo);
        $messages = [
            'click_id' => "Google Ads conversions: status '{$status}' not uploaded — the click has no gclid/gbraid/wbraid (auto-tagging off, or not Google traffic).",
            'connection' => "Google Ads conversions: status '{$status}' not uploaded — the pixel's Google Ads connection no longer exists.",
            'action' => "Google Ads conversions: status '{$status}' not uploaded — the mapped conversion action is not valid.",
        ];
        try {
            $stmt = $pdo->prepare("INSERT INTO system_logs (level, message, context) VALUES (?, ?, ?)");
            $stmt->execute([
                $reason === 'click_id' ? 'INFO' : 'WARNING',
                $messages[$reason] ?? "Google Ads conversions: status '{$status}' not uploaded ({$reason}).",
                json_encode([
                    'campaign_id' => (int) ($pixel['campaign_id'] ?? 0),
                    'connection_id' => (int) ($pixel['connection_id'] ?? 0),
                    'conversion_id' => $conversionId,
                    'status' => $status,
                ], JSON_UNESCAPED_UNICODE),
            ]);
        } catch (\Throwable $e) {
            if ($inTransaction && !orbitraPostbackTransactionActive($pdo)) {
                throw $e;
            }
            // Logging must never break delivery.
        }
    }
}

class GoogleAdsAuthError extends RuntimeException
{
    public bool $retryable;

    public function __construct(string $message, bool $retryable)
    {
        parent::__construct($message);
        $this->retryable = $retryable;
    }
}
