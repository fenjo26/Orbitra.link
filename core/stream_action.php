<?php
// core/stream_action.php
//
// What a stream with schema "action" (or a landing of type "action") does to
// the visitor: an error status (403 / 404 / 500 / 503), show text, show HTML,
// nothing, or hand them to another campaign. It ends the request, so an entry
// point logs its click first.
//
// Shared by the redirect router (index.php) and click.php. click.php used to
// have no notion of a stream action: selected, such a stream answered
// "200 OK, no redirect" instead of its 404.

if (!function_exists('orbitraTrackerActionTypes')) {
    /**
     * Every action a stream or an action landing may store. The single list the
     * runtime, the save endpoint and the click log (ClickDestination) check
     * against — an unknown value means a legacy HTML payload.
     */
    function orbitraTrackerActionTypes(): array
    {
        return ['not_found', 'forbidden', 'server_error', 'unavailable', 'show_text', 'show_html', 'do_nothing', 'to_campaign'];
    }

    /**
     * The error page a status action answers with: the stock page nginx itself
     * serves, so a reviewer or a bot sees an ordinary misconfigured server, not
     * a tracker's custom page.
     */
    function orbitraTrackerStatusPage(int $code, string $reason): string
    {
        return "<html>\r\n<head><title>$code $reason</title></head>\r\n<body>\r\n"
            . "<center><h1>$code $reason</h1></center>\r\n<hr><center>nginx</center>\r\n</body>\r\n</html>\r\n";
    }
}

/**
 * Perform a landing/stream "action" and end the request.
 *
 * The five behaviours a tracker is expected to offer, shared by both places an
 * action can be configured: a stream with schema "action", and a landing of type
 * "action". Before this they diverged — a stream understood two of them and
 * silently fell through to "Do nothing." for anything else, while a landing just
 * echoed its payload as HTML whatever you meant by it.
 *
 * @param string $type    one of orbitraTrackerActionTypes()
 * @param string $payload text/HTML to show, or the target campaign id
 */
if (!function_exists('performTrackerAction')) {
    function performTrackerAction($type, $payload = '')
    {
        $type = trim((string) $type);
        // Anything unrecognised means an install from before action types existed,
        // where the payload was always treated as HTML.
        if ($type === '' || !in_array($type, orbitraTrackerActionTypes(), true)) {
            $type = $payload === '' ? 'do_nothing' : 'show_html';
        }

        switch ($type) {
            case 'not_found':
                http_response_code(404);
                header('Content-Type: text/html; charset=utf-8');
                echo '<!DOCTYPE html><html><head><title>404 Not Found</title></head><body><h1>404 Not Found</h1></body></html>';
                exit;

            case 'forbidden':
            case 'server_error':
            case 'unavailable':
                $status = [
                    'forbidden' => [403, 'Forbidden'],
                    'server_error' => [500, 'Internal Server Error'],
                    'unavailable' => [503, 'Service Temporarily Unavailable'],
                ][$type];
                http_response_code($status[0]);
                header('Content-Type: text/html');
                if ($type === 'unavailable') {
                    // "Come back later": crawlers keep the page instead of dropping it.
                    header('Retry-After: 3600');
                }
                echo orbitraTrackerStatusPage($status[0], $status[1]);
                exit;

            case 'show_text':
                header('Content-Type: text/plain; charset=utf-8');
                echo $payload;
                exit;

            case 'show_html':
                header('Content-Type: text/html; charset=utf-8');
                echo $payload;
                exit;

            case 'to_campaign':
                // Keitaro hands the visitor to another campaign without a redirect.
                // Doing that here would mean re-entering this script, which declares
                // its functions at file scope and cannot be included twice, so this is
                // a redirect instead. The click is recorded in both campaigns either
                // way; the visitor just makes one extra hop.
                $targetId = (int) $payload;
                if ($targetId <= 0) {
                    http_response_code(500);
                    header('Content-Type: text/plain; charset=utf-8');
                    echo 'Action "to_campaign" has no target campaign id configured.';
                    exit;
                }
                $query = $_GET;
                unset($query['campaign'], $query['campaign_id'], $query['fallback_campaign_id'], $query['_lp']);
                $query['campaign_id'] = $targetId;
                header('Location: /?' . http_build_query($query), true, 302);
                exit;

            case 'do_nothing':
            default:
                // Nothing to render and nowhere to send them: answer without a body
                // so the browser leaves the page as it is.
                http_response_code(204);
                exit;
        }
    }
}
