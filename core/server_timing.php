<?php
/**
 * Server-Timing: how long this tracker spent on the request, from the moment
 * PHP received it to the moment the response headers leave — the click's own
 * cost, without the network. Visible in the browser's DevTools (Network →
 * Timing) and in `curl -sI`:
 *
 *     Server-Timing: app;dur=6.4
 *
 * Named "app", not after the tracker: a response header naming Orbitra would
 * be one more fingerprint for link checkers and ad moderation.
 * Always on: one header with a number, no setting needed.
 */
function orbitraServerTimingStart(): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    header_register_callback(static function (): void {
        $start = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? 0);
        if ($start <= 0) {
            return;
        }
        $ms = max(0.0, (microtime(true) - $start) * 1000);
        header('Server-Timing: app;dur=' . number_format($ms, 1, '.', ''), false);
    });
}
