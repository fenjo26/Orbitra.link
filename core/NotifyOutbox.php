<?php
/**
 * NotifyOutbox — conversion alerts that must not get lost.
 *
 * Two kinds of rows, both worked off once a minute by telegram_poll_cron.php:
 *
 *   event    a conversion recorded inside a visitor's request (LeadForge's
 *            order.php, /crm-ingest). The buyer must not wait for Telegram, so
 *            the announcement itself is left to the cron.
 *   message  a bot message Telegram did not take because of the network, a
 *            rate limit or its own 5xx. Retried with growing pauses for a day.
 *
 * A timeout does not prove the message was not delivered, so a retry can
 * repeat one. That is the better mistake: a missed lead stays unnoticed.
 */

require_once __DIR__ . '/telegram_api.php';

class NotifyOutbox
{
    private const GIVE_UP_AFTER = 86400;
    private const KEEP_FOR = 30 * 86400;

    /** Announce one conversion on every channel the operator has set up. */
    public static function announce(PDO $pdo, string $clickId, string $status, float $payout, string $currency, int $campaignId, ?int $eventTs = null): void
    {
        // Channels are independent: a failure in one must not silence the next,
        // and none of them may break the caller.
        try {
            require_once __DIR__ . '/../telegram_notify.php';
            notifyConversion($pdo, $clickId, $status, $payout, $campaignId, $currency, $eventTs);
        } catch (\Throwable $e) {
        }
        // Channel alerts: rule-based, per chat / status / campaign.
        try {
            require_once __DIR__ . '/TelegramNotifyRules.php';
            TelegramNotifyRules::dispatch($pdo, $clickId, $status, $payout, $currency, $campaignId);
        } catch (\Throwable $e) {
        }
        // The operator's own devices (panel PWA web push).
        try {
            require_once __DIR__ . '/AdminPushNotify.php';
            AdminPushNotify::dispatch($pdo, $clickId, $status, $payout, $currency, $campaignId);
        } catch (\Throwable $e) {
        }
    }

    /** Leave the announcement of a conversion to the next cron tick. */
    public static function queueConversion(PDO $pdo, string $clickId, string $status, float $payout, string $currency, int $campaignId): void
    {
        self::add($pdo, 'event', [
            'click_id' => $clickId, 'status' => $status, 'payout' => $payout,
            'currency' => $currency, 'campaign_id' => $campaignId,
        ], time(), '');
    }

    /** Send a bot message now; keep it for a retry when Telegram is unreachable. */
    public static function sendMessage(PDO $pdo, string $token, string $chatId, string $text): void
    {
        [$state, $error, $wait] = self::attempt($token, $chatId, $text);
        if ($state === 'sent') {
            return;
        }
        if ($state === 'failed') {
            error_log('Orbitra: Telegram refused an alert for chat ' . $chatId . ': ' . $error);
            return;
        }
        self::add($pdo, 'message', ['chat_id' => $chatId, 'text' => $text], time() + max(60, $wait), $error);
    }

    /** Work off everything that is due. Safe against overlapping crons. */
    public static function flush(PDO $pdo, int $limit = 20): int
    {
        try {
            $stmt = $pdo->prepare("SELECT * FROM notify_outbox WHERE state = 'pending' AND next_try_at <= ? ORDER BY id LIMIT " . $limit);
            $stmt->execute([time()]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
        } catch (\Throwable $e) {
            return 0; // nothing was ever queued on this install
        }
        $done = 0;
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $attempts = (int) $row['attempts'] + 1;
            $retryAt = time() + min(3600, 60 * (2 ** min(6, $attempts)));
            $data = json_decode((string) $row['payload_json'], true) ?: [];
            $isEvent = $row['kind'] === 'event';

            // Claim the row: only one process gets rowCount() = 1. An event is
            // closed before it is announced; its messages retry on their own.
            $claim = $pdo->prepare("UPDATE notify_outbox SET attempts = ?, next_try_at = ?, state = ? WHERE id = ? AND state = 'pending' AND attempts = ?");
            $claim->execute([$attempts, $retryAt, $isEvent ? 'sent' : 'pending', $id, (int) $row['attempts']]);
            if ($claim->rowCount() !== 1) {
                continue;
            }
            $done++;
            if ($isEvent) {
                self::announce(
                    $pdo,
                    (string) $data['click_id'],
                    (string) $data['status'],
                    (float) $data['payout'],
                    (string) $data['currency'],
                    (int) $data['campaign_id'],
                    (int) $row['created_at']
                );
                continue;
            }
            // Read now, not at queue time: the bot may have been reconnected,
            // and the token does not belong in a second table.
            $token = (string) $pdo->query("SELECT value FROM settings WHERE key = 'telegram_bot_token'")->fetchColumn();
            [$state, $error, $wait] = $token === ''
                ? ['failed', 'bot is not connected', 0]
                : self::attempt($token, (string) $data['chat_id'], (string) $data['text']);
            if ($state === 'retry') {
                $state = time() - (int) $row['created_at'] > self::GIVE_UP_AFTER ? 'failed' : 'pending';
            }
            $pdo->prepare("UPDATE notify_outbox SET state = ?, last_error = ?, next_try_at = ? WHERE id = ?")
                ->execute([$state, $error, max($retryAt, time() + $wait), $id]);
        }
        $pdo->prepare("DELETE FROM notify_outbox WHERE state != 'pending' AND created_at < ?")->execute([time() - self::KEEP_FOR]);
        return $done;
    }

    /** @return array{0:string,1:string,2:int} sent|retry|failed, error, seconds Telegram asked to wait */
    private static function attempt(string $token, string $chatId, string $text): array
    {
        $params = ['chat_id' => $chatId, 'text' => $text, 'parse_mode' => 'Markdown', 'disable_web_page_preview' => true];
        $res = orbitraTelegramApi($token, 'sendMessage', $params);
        // A campaign name can break Markdown ("*" inside the bold part), and
        // Telegram then rejects the whole message. Plain text always passes.
        if ((int) ($res['error_code'] ?? 0) === 400 && stripos((string) ($res['description'] ?? ''), 'parse') !== false) {
            unset($params['parse_mode']);
            $params['text'] = preg_replace('/\\\\([\\\\_*\[`])|[*`]/', '$1', $text);
            $res = orbitraTelegramApi($token, 'sendMessage', $params);
        }
        if ($res['ok'] ?? false) {
            return ['sent', '', 0];
        }
        $code = (int) ($res['error_code'] ?? 0);
        $error = $res === null ? 'no answer from Telegram' : substr((string) ($res['description'] ?? 'unknown error'), 0, 300);
        $retry = $res === null || $code === 0 || $code === 429 || $code >= 500;
        return [$retry ? 'retry' : 'failed', $error, (int) ($res['parameters']['retry_after'] ?? 0)];
    }

    private static function add(PDO $pdo, string $kind, array $payload, int $nextTryAt, string $error): void
    {
        $insert = static function () use ($pdo, $kind, $payload, $nextTryAt, $error): void {
            $pdo->prepare("INSERT INTO notify_outbox (kind, payload_json, next_try_at, last_error, created_at) VALUES (?, ?, ?, ?, ?)")
                ->execute([$kind, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $nextTryAt, $error, time()]);
        };
        try {
            try {
                $insert();
            } catch (\Throwable $e) {
                // First use on this install: the table is created on demand.
                $pdo->exec("CREATE TABLE IF NOT EXISTS notify_outbox (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    kind TEXT NOT NULL,
                    payload_json TEXT NOT NULL,
                    state TEXT NOT NULL DEFAULT 'pending',
                    attempts INTEGER NOT NULL DEFAULT 0,
                    next_try_at INTEGER NOT NULL,
                    last_error TEXT NOT NULL DEFAULT '',
                    created_at INTEGER NOT NULL
                )");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_notify_outbox_due ON notify_outbox(state, next_try_at)");
                $insert();
            }
        } catch (\Throwable $e) {
            error_log('Orbitra: could not queue an alert: ' . $e->getMessage());
        }
    }
}
