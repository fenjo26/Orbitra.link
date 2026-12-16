<?php
// core/PostbackAlertGate.php
//
// Which unattributed postbacks are worth a Telegram alert, and how often.
// Kept apart from telegram_notify.php on purpose: that file pulls in the
// bot and config, this one has no side effects, so a test can load the two
// rules alone (tests/unmatched_postback_alert_test.php).

if (!function_exists('orbitraUnmatchedPostbackAlertAllowed')) {
    /**
     * Whether an unattributed postback is worth an alert at all: only a
     * request that came through the keyed route (/<postback_key>/postback)
     * proves the sender holds the key. /postback.php answers without one
     * (the panel's own postback tester uses it), so an alert on it would let
     * anyone flood the chats; the browser pixel is left out for the same
     * reason, and so are CLI replays, which carry no request URI.
     */
    function orbitraUnmatchedPostbackAlertAllowed(string $requestUri, string $postbackKey, string $source): bool
    {
        if ($source !== 'postback' || $postbackKey === '') {
            return false;
        }
        $prefix = '/' . trim($postbackKey, '/') . '/postback';
        $path = (string) parse_url($requestUri, PHP_URL_PATH);
        return $path === $prefix || $path === $prefix . '/';
    }
}

if (!function_exists('orbitraUnmatchedPostbackCooldownFile')) {
    /**
     * One alert per reason per minute for this installation, kept in a single
     * temp file: a network replaying a hundred lost clicks must not post a
     * hundred messages. The name carries the tracker's directory and its
     * database path, so two installations (or two test runs) never mute each
     * other.
     */
    function orbitraUnmatchedPostbackCooldownFile(PDO $pdo, string $trackerDir = __DIR__ . '/..'): string
    {
        $db = '';
        try {
            $db = (string) $pdo->query('PRAGMA database_list')->fetchColumn(2);
        } catch (\Throwable $e) {
        }
        return rtrim(sys_get_temp_dir(), '/\\') . '/orbitra_unmatched_pb_' . substr(md5($trackerDir . '|' . $db), 0, 12) . '.json';
    }
}

if (!function_exists('orbitraUnmatchedPostbackAlertClaim')) {
    /**
     * Decide whether this unattributed postback gets an alert, and return the
     * new cooldown state to store. Two limits:
     *  - one alert per reason per minute (a burst of distinct lost clicks is
     *    one message);
     *  - one alert per click id per day: a network that keeps re-sending the
     *    same lost postback (some retry for hours) is announced once, not on
     *    every retry after the minute runs out.
     * An id that was muted by the per-minute limit is not marked as seen, so
     * its first retry after the minute still names it once.
     * Pure function: the state is a plain array, read and written by the
     * caller. The old flat format ({reason: ts}) is read as the reasons map.
     *
     * @return array{0: bool, 1: array}
     */
    function orbitraUnmatchedPostbackAlertClaim(array $state, string $reason, ?string $clickId, int $now): array
    {
        $reasons = isset($state['reasons']) && is_array($state['reasons'])
            ? $state['reasons']
            : array_filter($state, 'is_int');
        $ids = isset($state['ids']) && is_array($state['ids']) ? $state['ids'] : [];

        $dayAgo = $now - 86400;
        $ids = array_filter($ids, static function ($ts) use ($dayAgo) {
            return is_int($ts) && $ts > $dayAgo;
        });

        $idKey = ($clickId !== null && $clickId !== '') ? $reason . '|' . $clickId : null;
        $allowed = !($idKey !== null && isset($ids[$idKey]))
            && !(isset($reasons[$reason]) && ($now - (int) $reasons[$reason]) < 60);

        if ($allowed) {
            $reasons[$reason] = $now;
            if ($idKey !== null) {
                $ids[$idKey] = $now;
                if (count($ids) > 2000) {
                    arsort($ids);
                    $ids = array_slice($ids, 0, 2000, true);
                }
            }
        }
        return [$allowed, ['reasons' => $reasons, 'ids' => $ids]];
    }
}
