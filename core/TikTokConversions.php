<?php

// Server-side conversion delivery to TikTok Events API. Like Meta CAPI, live
// events ride the existing S2S retry queue so an ad-network postback never waits
// for TikTok. The access token is kept in headers_json and never exposed by the
// Pixel Vault list endpoint.

if (!function_exists('orbitraPostbackTransactionActive')) {
    /**
     * Whether a SQLite transaction is really open on this connection.
     *
     * PHP < 8.4 cannot see a transaction started with a raw BEGIN through
     * PDO::exec() — inTransaction() stays false for its whole life (php bug
     * #81227, only fixed in 8.4). The transaction guards in this file exist
     * to detect an automatic SQLite rollback mid-transaction, so they must
     * ask the real state, not PDO's tracking. Canonical copy lives in
     * core/PostbackDelivery.php; the function_exists guard keeps this file
     * loadable on its own (test fixtures copy files one by one).
     */
    function orbitraPostbackTransactionActive(PDO $pdo): bool
    {
        if (PHP_VERSION_ID >= 80400) {
            return $pdo->inTransaction();
        }
        try {
            $started = $pdo->exec('BEGIN DEFERRED');
            if ($started === false) {
                // Non-exception error mode: the failure text is in errorInfo().
                return str_contains((string) ($pdo->errorInfo()[2] ?? ''), 'within a transaction');
            }
        } catch (\Throwable $e) {
            return str_contains($e->getMessage(), 'within a transaction');
        }
        try {
            $pdo->exec('ROLLBACK'); // undoes only the probe's own BEGIN
        } catch (\Throwable $e) {
            // Nothing left to undo; the connection is still in autocommit.
        }
        return false;
    }
}

class TikTokConversions
{
    private const ENDPOINT = 'https://business-api.tiktok.com/open_api/v1.3/pixel/track/';

    public static function defaultMapping(): array
    {
        return [
            'lead' => 'SubmitForm',
            'sale' => 'CompletePayment',
            'deposit' => 'CompletePayment',
            'registration' => 'CompleteRegistration',
            'rejected' => '',
            'trash' => '',
        ];
    }

    /**
     * Which TikTok event (if any) this tracker status should produce for this pixel.
     * mapping_json wins; otherwise the default table; a status mapped to '' is
     * explicitly suppressed.
     *
     * For custom/unmapped statuses, we still check mapping_json first — an operator
     * can configure a TikTok event for any status, including ones not yet mapped to a
     * conversion type. Only if there's no explicit mapping do we fall back to the
     * defaults, which return null for unknown statuses.
     */
    public static function resolveEvent(array $pixel, string $status): ?string
    {
        $needle = strtolower(trim($status));
        if ($needle === '') {
            return null;
        }

        // Check pixel-level mapping first.
        $mapping = [];
        if (!empty($pixel['mapping_json'])) {
            $decoded = json_decode((string) $pixel['mapping_json'], true);
            if (is_array($decoded)) {
                $mapping = array_change_key_case($decoded, CASE_LOWER);
            }
        }

        if (array_key_exists($needle, $mapping)) {
            $event = trim((string) $mapping[$needle]);
            return $event === '' ? null : $event;
        }

        $event = self::defaultMapping()[$needle] ?? '';
        return $event === '' ? null : $event;
    }

    public static function buildPayload(array $pixel, array $click, array $ctx): array
    {
        $clickParams = is_array($ctx['click_params'] ?? null) ? $ctx['click_params'] : [];
        $extra = is_array($ctx['extra'] ?? null) ? $ctx['extra'] : [];

        $pageUrl = trim((string) ($pixel['event_source_url'] ?? ''));
        if ($pageUrl !== '') {
            $pageUrl = str_replace(
                ['{campaign_url}', '{landing_url}', '{offer_url}', '{clickid}'],
                [(string) ($ctx['campaign_url'] ?? ''), (string) ($ctx['landing_url'] ?? ''), (string) ($ctx['offer_url'] ?? ''), (string) ($click['id'] ?? '')],
                $pageUrl
            );
        }
        if ($pageUrl === '' || !preg_match('#^https?://#i', $pageUrl)) {
            $pageUrl = (string) ($click['referer'] ?? $ctx['campaign_url'] ?? '');
        }
        if ($pageUrl === '' || !preg_match('#^https?://#i', $pageUrl)) {
            $pageUrl = 'https://localhost/';
        }

        $user = [];
        if (!empty($click['ip'])) {
            $user['ip'] = (string) $click['ip'];
        }
        if (!empty($click['user_agent'])) {
            $user['user_agent'] = (string) $click['user_agent'];
        }
        $email = strtolower(trim((string) ($extra['email'] ?? $extra['em'] ?? $clickParams['email'] ?? '')));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $user['email'] = hash('sha256', $email);
        }
        $phone = preg_replace('/\D+/', '', (string) ($extra['phone'] ?? $extra['ph'] ?? $clickParams['phone'] ?? ''));
        if ($phone !== '') {
            $user['phone_number'] = hash('sha256', $phone);
        }
        if (!empty($click['id'])) {
            $user['external_id'] = hash('sha256', (string) $click['id']);
        }

        $context = [
            'page' => ['url' => $pageUrl],
            'user' => $user,
        ];
        $ttclid = trim((string) ($clickParams['ttclid'] ?? ''));
        if ($ttclid !== '') {
            $context['ad'] = ['callback' => $ttclid];
        }

        $properties = [];
        $payout = (float) ($ctx['payout'] ?? 0);
        if ($payout > 0) {
            $properties['value'] = round($payout, 4);
            $properties['currency'] = strtoupper((string) ($ctx['currency'] ?? 'USD'));
        }

        // TikTok flags missing content_id as a Critical diagnostic (it also
        // feeds the catalog-matching / Video Shopping Ads CPA improvement) —
        // the browser pixel already sends it, this mirrors the same value
        // server-side so the CAPI-side SubmitForm/Purchase events carry it too.
        $contentId = trim((string) ($ctx['content_id'] ?? ''));
        if ($contentId !== '') {
            $properties['content_type'] = 'product';
            $properties['content_id'] = $contentId;
            $properties['contents'] = [[
                'content_id' => $contentId,
                'content_type' => 'product',
            ]];
        }

        return [
            'pixel_code' => (string) ($pixel['pixel_id'] ?? ''),
            'event' => (string) ($ctx['event_name'] ?? 'SubmitForm'),
            'event_id' => (string) ($ctx['event_id'] ?? ('orbitra_' . bin2hex(random_bytes(6)))),
            'timestamp' => gmdate('c', (int) ($ctx['event_time'] ?? time())),
            'context' => $context,
            'properties' => $properties ?: new stdClass(),
        ];
    }

    public static function enqueue(PDO $pdo, array $pixel, array $click, array $ctx, ?int $conversionId): bool
    {
        if (empty($pixel['pixel_id']) || empty($pixel['token'])) {
            return false;
        }
        $event = self::resolveEvent($pixel, (string) ($ctx['status'] ?? ''));
        if ($event === null) {
            // Same silent-drop hazard as the Meta path: leave a trace behind.
            self::logSkippedStatus($pdo, $pixel, (string) ($ctx['status'] ?? ''), $conversionId);
            return false;
        }
        $ctx['event_name'] = $event;
        $payload = self::buildPayload($pixel, $click, $ctx);
        $stmt = $pdo->prepare("
            INSERT INTO s2s_postbacks_log
                (conversion_id, url, method, status, attempts, next_retry_at, postback_id,
                 payload_json, content_type, proxy_url, headers_json, updated_at)
            VALUES (?, ?, 'POST', 'pending', 0, datetime('now'), NULL, ?, 'application/json', ?, ?, datetime('now'))
        ");
        $stmt->execute([
            $conversionId,
            self::ENDPOINT,
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            trim((string) ($pixel['proxy_url'] ?? '')) ?: null,
            json_encode(['Access-Token' => (string) $pixel['token']], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);
        return true;
    }

    /**
     * Record a conversion that produced no CAPI event, so an unmapped or shadowed
     * status is diagnosable instead of silently dropped.
     */
    private static function logSkippedStatus(PDO $pdo, array $pixel, string $status, ?int $conversionId): void
    {
        $inTransaction = orbitraPostbackTransactionActive($pdo);
        try {
            $needle = strtolower(trim($status));
            if ($needle === '') {
                return;
            }

            $mapping = [];
            if (!empty($pixel['mapping_json'])) {
                $decoded = json_decode((string) $pixel['mapping_json'], true);
                if (is_array($decoded)) {
                    $mapping = array_change_key_case($decoded, CASE_LOWER);
                }
            }
            $deliberate = array_key_exists($needle, $mapping)
                || array_key_exists($needle, self::defaultMapping());

            $stmt = $pdo->prepare("INSERT INTO system_logs (level, message, context) VALUES (?, ?, ?)");
            $stmt->execute([
                $deliberate ? 'INFO' : 'WARNING',
                $deliberate
                    ? "TikTok Events API: status '{$status}' is mapped to no event - conversion not sent."
                    : "TikTok Events API: status '{$status}' has no event mapping - conversion NOT sent. "
                        . "A custom conversion type named after a built-in status shadows the built-in mapping.",
                json_encode([
                    'pixel_id'      => (string) ($pixel['pixel_id'] ?? ''),
                    'conversion_id' => $conversionId,
                    'status'        => $status,
                ], JSON_UNESCAPED_UNICODE),
            ]);
        } catch (\Throwable $e) {
            if ($inTransaction && !orbitraPostbackTransactionActive($pdo)) {
                throw $e;
            }
            // Logging must never break delivery.
        }
    }

    public static function send(array $pixel, array $payload): array
    {
        $ch = curl_init(self::ENDPOINT);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Access-Token: ' . (string) ($pixel['token'] ?? '')],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);

        // The queue worker honours the row's proxy; the direct path used by the test
        // button did not, so a profile behind a dead proxy tested healthy and then
        // failed in production. Same transport on both paths.
        $proxy = trim((string) ($pixel['proxy_url'] ?? ''));
        if ($proxy !== '') {
            require_once __DIR__ . '/FacebookConversions.php';
            FacebookConversions::applyProxy($ch, $proxy);
        }

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);
        $decoded = is_string($response) ? json_decode($response, true) : null;
        $success = $curlError === '' && $httpCode >= 200 && $httpCode < 300 && (int) ($decoded['code'] ?? -1) === 0;
        return [
            'success' => $success,
            'message' => $success
                ? 'TikTok accepted the event.'
                : (string) ($decoded['message'] ?? ($curlError !== '' ? $curlError : 'HTTP ' . $httpCode)),
            'response' => is_array($decoded) ? $decoded : null,
        ];
    }
}
