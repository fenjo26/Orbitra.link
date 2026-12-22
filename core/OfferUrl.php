<?php
// Runtime offer destinations shared by the tracker and both Click APIs.
// Keep offers.url as entered: changing a network must affect existing offers
// without rewriting their URLs or persisting visitor-specific macro values.

function orbitraGetOfferDestination(PDO $pdo, int $offerId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT o.*, n.offer_params
         FROM offers o
         LEFT JOIN affiliate_networks n ON n.id = o.affiliate_network_id
         WHERE o.id = ? LIMIT 1'
    );
    $stmt->execute([$offerId]);
    $offer = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    if (!$offer) {
        return null;
    }

    // Network state is not a traffic-routing switch. Use the association as
    // stored; the archive/delete handlers detach offers themselves.
    if (empty($offer['is_local'])) {
        $offer['url'] = orbitraAppendOfferParams(
            (string) ($offer['url'] ?? ''),
            (string) ($offer['offer_params'] ?? '')
        );
    }

    // Telegram-channel offer: the destination is the AD-FUNNEL bot's deep link
    // with the click id (core/TelegramFunnel.php binds the visitor on /start).
    // Never the admin bot. The stored url stays empty; tg_channel_id marks the
    // type. A missing/disabled bot leaves the url empty rather than sending
    // visitors to a dead t.me link.
    if ((string) ($offer['tg_channel_id'] ?? '') !== '' && trim((string) ($offer['url'] ?? '')) === '') {
        require_once __DIR__ . '/TelegramFunnel.php';
        $offer['url'] = TelegramFunnel::deepLink($pdo, (int) ($offer['tg_bot_id'] ?? 0));
        $offer['is_telegram'] = true;
    }
    return $offer;
}

/** Append network defaults without decoding/rebuilding the destination URL. */
function orbitraAppendOfferParams(string $url, string $params): string
{
    $params = trim($params);
    if ($url === '' || $params === '') {
        return $url;
    }

    // Local paths and non-HTTP destinations do not have an affiliate query.
    // Scheme-less hosts and protocol-relative URLs follow the tracker's usual
    // URL rules. Do not reinterpret full LeadForge endpoints as URL suffixes.
    if (preg_match('~^(?:/(?!/)|\./|\.\./|[?#])~', $url)
        || (preg_match('~^[a-z][a-z0-9+.-]*:~i', $url)
            && !preg_match('~^https?://~i', $url)
            && !preg_match('~^[a-z0-9.-]+:\d+(?:[/?#]|$)~i', $url))
        || preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', ltrim($params, '?&'))
        || preg_match('~[\x00-\x1F\x7F#]~', $params)) {
        return $url;
    }

    // A fragment belongs after the complete query. Keep every original byte,
    // including escaped values, duplicate keys, empty values and delimiters.
    $fragmentAt = strpos($url, '#');
    $fragment = $fragmentAt === false ? '' : substr($url, $fragmentAt);
    $destination = $fragmentAt === false ? $url : substr($url, 0, $fragmentAt);

    // Some bundled network templates use /{subid} or /{source}/{subid}.
    // Insert those at the end of the path, before an existing query/fragment.
    if ($params[0] === '/') {
        $suffixParts = explode('?', $params, 2);
        $pathSuffix = $suffixParts[0];
        $queryAt = strpos($destination, '?');
        $path = $queryAt === false ? $destination : substr($destination, 0, $queryAt);
        $query = $queryAt === false ? '' : substr($destination, $queryAt);
        if (!str_ends_with($path, $pathSuffix)) {
            $path .= str_ends_with($path, '/') ? substr($pathSuffix, 1) : $pathSuffix;
        }
        $destination = $path . $query;
        $params = $suffixParts[1] ?? '';
    }

    $params = ltrim($params, '?&');
    $queryAt = strpos($destination, '?');
    $existingKeys = [];
    if ($queryAt !== false) {
        foreach (explode('&', substr($destination, $queryAt + 1)) as $part) {
            $existingKeys[urldecode(explode('=', $part, 2)[0])] = true;
        }
    }

    $additional = [];
    foreach (explode('&', $params) as $part) {
        $key = urldecode(explode('=', $part, 2)[0]);
        if ($key !== '' && !isset($existingKeys[$key])) {
            // Compare against the offer's keys only: repeated network values
            // (e.g. tags[]=a&tags[]=b) are intentional and remain in order.
            $additional[] = $part;
        }
    }
    if ($additional) {
        $separator = $queryAt === false ? '?' : (preg_match('~[?&]$~', $destination) ? '' : '&');
        $destination .= $separator . implode('&', $additional);
    }
    return $destination . $fragment;
}

/**
 * Tracker-context macros — values the tracker knows about the click, as
 * opposed to parameters the traffic source sent:
 *
 *   {tracker_campaign_id}    the Orbitra campaign's id
 *   {tracker_campaign_name}  the Orbitra campaign's name ({campaign_name} stays
 *                            the ad network's campaign name, a click parameter)
 *   {referrer} / {referer}   where the visitor came from (se_referrer the site
 *                            integration forwarded, else the request Referer)
 *   {exit_url}               the page the visitor left for the offer
 *   {entry_url}              the first page of the visitor's session on the site
 *   {user_agent}             the visitor's User-Agent
 *   {device}                 what the source sent as device=, else the detected type
 *   {creative} / {ad_campaign}  short spellings of {creative_id} /
 *                            {ad_campaign_id}; a parameter of that very name wins
 *
 * $context: campaign_id, campaign_name, referrer, exit_url, user_agent,
 * device_type (all optional).
 * $params: the click's stored parameters — page_url / entry_url / se_referrer
 * are what kclient.js, tracking.js and the link snippets send.
 *
 * Browsers trim a cross-site Referer to the bare origin, so the full page URLs
 * come from the JS integrations; the Referer is the fallback.
 *
 * @return array<string,string> macro => url-encoded value
 */
function orbitraTrackerContextMacroValues(array $context, array $params = []): array
{
    $pick = static function (...$candidates): string {
        foreach ($candidates as $value) {
            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }
        return '';
    };
    // se_referrer is the referrer the site's own page saw; the request header
    // on a hop from that site is only the site itself.
    $referrer = $pick($params['se_referrer'] ?? null, $context['referrer'] ?? null);
    $exitUrl = $pick($context['exit_url'] ?? null, $params['page_url'] ?? null, $referrer);
    $entryUrl = $pick($params['entry_url'] ?? null, $params['page_url'] ?? null, $context['exit_url'] ?? null, $referrer);
    $campaignId = (int) ($context['campaign_id'] ?? 0);

    $values = [
        '{tracker_campaign_id}' => $campaignId > 0 ? (string) $campaignId : '',
        '{tracker_campaign_name}' => urlencode($pick($context['campaign_name'] ?? null)),
        '{referrer}' => urlencode($referrer),
        // The spelling the affiliate-network editor has always offered.
        '{referer}' => urlencode($referrer),
        '{exit_url}' => urlencode($exitUrl),
        '{entry_url}' => urlencode($entryUrl),
    ];
    // Only when there is a value: an unknown one stays for the caller's own
    // leftover-macro policy.
    $known = [
        '{user_agent}' => $pick($context['user_agent'] ?? null),
        '{device}' => $pick($params['device'] ?? null, $context['device_type'] ?? null),
        '{creative}' => $pick($params['creative'] ?? null, $params['creative_id'] ?? null),
        '{ad_campaign}' => $pick($params['ad_campaign'] ?? null, $params['ad_campaign_id'] ?? null),
    ];
    foreach ($known as $macro => $value) {
        if ($value !== '') {
            $values[$macro] = urlencode($value);
        }
    }
    return $values;
}

/** Substitute the tracker-context macros (see above) in a destination URL. */
function orbitraApplyTrackerContextMacros(string $url, array $context, array $params = []): string
{
    if (strpos($url, '{') === false) {
        return $url;
    }
    $values = orbitraTrackerContextMacroValues($context, $params);
    return str_replace(array_keys($values), array_values($values), $url);
}

/** Campaign name by id for {tracker_campaign_name}; cached per request. */
function orbitraCampaignNameById(PDO $pdo, int $campaignId): string
{
    static $cache = [];
    if ($campaignId <= 0) {
        return '';
    }
    if (!array_key_exists($campaignId, $cache)) {
        try {
            $stmt = $pdo->prepare('SELECT name FROM campaigns WHERE id = ? LIMIT 1');
            $stmt->execute([$campaignId]);
            $cache[$campaignId] = (string) ($stmt->fetchColumn() ?: '');
            $stmt->closeCursor();
        } catch (\Throwable $e) {
            $cache[$campaignId] = '';
        }
    }
    return $cache[$campaignId];
}

/**
 * Tracker context for a click already stored in the clicks table (landing →
 * offer hop, CAPI, click inspector). $exitUrl: the page the visitor left from,
 * when the caller knows it.
 */
function orbitraTrackerContextFromClickRow(PDO $pdo, array $click, string $exitUrl = ''): array
{
    $campaignId = (int) ($click['campaign_id'] ?? 0);
    return [
        'campaign_id' => $campaignId,
        'campaign_name' => orbitraCampaignNameById($pdo, $campaignId),
        'referrer' => (string) ($click['referer'] ?? ''),
        'exit_url' => $exitUrl,
        'user_agent' => (string) ($click['user_agent'] ?? ''),
        'device_type' => (string) ($click['device_type'] ?? ''),
    ];
}

/** Resolve an offer after composition, before embedding it in a landing URL. */
function orbitraResolveOfferUrlMacros($url, $clickId, $offerId, $params, array $context = []): string
{
    // Tracker context first: a visitor-sent ?referrer= cannot override it.
    $url = orbitraApplyTrackerContextMacros((string) $url, $context, is_array($params) ? $params : []);
    $url = str_replace(['{clickid}', '{subid}'], [$clickId, $clickId], (string) $url);
    if (isset($context['ip'])) {
        $url = str_replace('{ip}', urlencode((string) $context['ip']), $url);
    }
    if (isset($context['country'])) {
        $url = str_replace('{country}', urlencode((string) $context['country']), $url);
    }
    if (!empty($params) && is_array($params)) {
        foreach ($params as $key => $val) {
            $url = str_replace('{' . $key . '}', urlencode((string) $val), $url);
        }
    }
    if ($offerId) {
        $url = str_replace('{offer_id}', (string) $offerId, $url);
    }
    // Preserve the existing tracker policy for unavailable macros.
    $url = preg_replace('#\{[a-zA-Z0-9_]+\}#', '', (string) $url);
    if ($url !== '' && !preg_match('#^(https?:)?//#i', $url) && !preg_match('#^/#', $url) && !preg_match('#^(mailto|tel):#i', $url)) {
        $url = 'http://' . ltrim($url, '/');
    }
    return $url;
}
