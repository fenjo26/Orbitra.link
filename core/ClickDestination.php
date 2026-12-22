<?php
/**
 * Where a logged click was sent — the "Direction" column of the traffic log and
 * the click card, Keitaro-style.
 *
 * clicks has no column for the final URL, and the log used to show offers.url
 * as entered: "…click?pid=15&offer_id=150", without the network's
 * "&sub1={subid}" and with macros unresolved. That hid the one thing the column
 * is for — seeing that the click id really travels to the affiliate network —
 * and bot clicks, which got a stream action (404, text…), showed nothing at all.
 *
 * Read-side reconstruction from the same functions the redirect uses
 * (orbitraGetOfferDestination + orbitraResolveOfferUrlMacros), with the click's
 * own id, parameters, IP and country. It reflects the offer and network as they
 * are configured NOW: an offer URL edited after the click shows the new URL.
 *
 * Not every place has a URL, and the column has to say where the visitor went
 * all the same. An offer whose page the tracker itself serves (an uploaded
 * archive, a LeadForge page) has none; an offer or landing deleted after the
 * click has none left; and a click can carry nothing but the stream that took
 * it. All of those read "-" — an empty cell exactly where the reader looks for
 * the answer. So every destination also carries the NAME of the place (offer,
 * landing or stream), and the panel shows it wherever there is no URL.
 *
 * Returned per click id:
 *   kind    offer | direct_url | landing | action | safe_page | stream | none
 *           none — the tracker sent this click nowhere: a pixel impression on
 *           an outside site, a campaign whose streams all declined the visitor
 *   url     resolved destination (offer, or a redirect stream's own URL) or the
 *           landing's URL; '' when the place has none — a local offer, a local
 *           or action landing, an offer saved without a URL
 *   action  stream action type (not_found, show_text, show_html, do_nothing,
 *           to_campaign) when kind = action
 *   payload action payload (target campaign id for to_campaign), else ''
 *   name    what the place is called: the offer's, landing's or stream's name
 *           ('' for a URL of the stream's own and for a stream action; on a
 *           safe page, the white page's landing or offer when the row has one)
 *   id      that offer's / landing's / stream's id, else 0
 *   local   only on an offer with no URL that is local (is_local): its page is
 *           served by the tracker. An offer with no URL and without it is a
 *           broken one — the router had nowhere to send the visitor (unless a
 *           landing of the click took them on: then kind is landing)
 *   missing only when the offer / landing / stream of the click is deleted:
 *           true — nothing is left to show but the fact of it
 */

require_once __DIR__ . '/OfferUrl.php';

if (!function_exists('orbitraClickDestinations')) {
    /**
     * @param string[] $clickIds
     * @return array<string, array{kind:string,url:string,action:string,payload:string,name:string,id:int,local?:bool,missing?:bool}>
     */
    function orbitraClickDestinations(PDO $pdo, array $clickIds): array
    {
        $clickIds = array_values(array_unique(array_filter(array_map('strval', $clickIds), 'strlen')));
        if (!$clickIds) {
            return [];
        }

        $rows = [];
        foreach (array_chunk($clickIds, 200) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $pdo->prepare(
                "SELECT cl.id, cl.offer_id, cl.landing_id, cl.stream_id, cl.parameters_json, cl.ip,
                        cl.campaign_id, cl.referer, cl.user_agent, cl.device_type,
                        COALESCE(NULLIF(cl.country_code, ''), cl.country) AS country,
                        cl.is_safe_page, s.id AS stream_row_id, s.name AS stream_name,
                        s.schema_type, s.action_payload, s.schema_custom_json
                 FROM clicks cl
                 LEFT JOIN streams s ON s.id = cl.stream_id
                 WHERE cl.id IN ($in)"
            );
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $rows[(string) $r['id']] = $r;
            }
            $stmt->closeCursor();
        }

        $offerCache = [];
        $landingCache = [];
        // A landing by id — null once it is deleted. One read per landing per page.
        $landingRow = static function (int $landingId) use ($pdo, &$landingCache): ?array {
            if (!array_key_exists($landingId, $landingCache)) {
                $ls = $pdo->prepare('SELECT name, url FROM landings WHERE id = ? LIMIT 1');
                $ls->execute([$landingId]);
                $landingCache[$landingId] = $ls->fetch(PDO::FETCH_ASSOC) ?: null;
                $ls->closeCursor();
            }
            return $landingCache[$landingId];
        };
        $out = [];
        foreach ($rows as $id => $r) {
            $dest = ['kind' => 'none', 'url' => '', 'action' => '', 'payload' => '', 'name' => '', 'id' => 0];
            $urlLessOffer = null;
            $offerId = (int) ($r['offer_id'] ?? 0);
            $landingId = (int) ($r['landing_id'] ?? 0);
            $streamId = (int) ($r['stream_id'] ?? 0);
            $params = json_decode((string) ($r['parameters_json'] ?? ''), true);
            $params = is_array($params) ? $params : [];
            $macroContext = ['ip' => (string) ($r['ip'] ?? ''), 'country' => (string) ($r['country'] ?? '')]
                + orbitraTrackerContextFromClickRow($pdo, $r);

            if ($offerId > 0) {
                if (!array_key_exists($offerId, $offerCache)) {
                    try {
                        $offerCache[$offerId] = orbitraGetOfferDestination($pdo, $offerId);
                    } catch (\Throwable $e) {
                        $offerCache[$offerId] = null;
                    }
                }
                $offer = $offerCache[$offerId];
                $offerUrl = $offer ? trim((string) ($offer['url'] ?? '')) : '';
                if ($offerUrl !== '') {
                    $dest['kind'] = 'offer';
                    $dest['id'] = $offerId;
                    $dest['name'] = trim((string) ($offer['name'] ?? ''));
                    $dest['url'] = orbitraResolveOfferUrlMacros($offerUrl, $id, $offerId, $params, $macroContext);
                } elseif (!empty($r['is_safe_page'])) {
                    // A white page, not the money offer: only a LOCAL offer can
                    // land on a safe click with its id (the router shows its
                    // page), and that must not read as the offer the visitor bought from.
                    $dest['kind'] = 'safe_page';
                    $dest['id'] = $offerId;
                    $dest['name'] = trim((string) ($offer['name'] ?? ''));
                } elseif ($offer && !empty($offer['is_local'])) {
                    // A local offer: the page the tracker serves in place of a
                    // redirect — it has no URL by design.
                    $dest['kind'] = 'offer';
                    $dest['id'] = $offerId;
                    $dest['name'] = trim((string) ($offer['name'] ?? ''));
                    $dest['local'] = true;
                } elseif ($offer) {
                    // An offer saved without a URL that the tracker does not
                    // serve itself. Not "nowhere to go" yet: a landing of the
                    // click may have been what the router sent the visitor to —
                    // decided after the landing check below.
                    $urlLessOffer = $offer;
                } else {
                    $dest['kind'] = 'offer';
                    $dest['id'] = $offerId;
                    $dest['missing'] = true;
                }
            } elseif (!empty($r['is_safe_page'])) {
                $dest['kind'] = 'safe_page';
                // The white page can be a landing of the catalog: name it in
                // the tooltip, so "which white page did they see" has an answer.
                $landing = $landingId > 0 ? $landingRow($landingId) : null;
                if ($landing) {
                    $dest['id'] = $landingId;
                    $dest['name'] = trim((string) ($landing['name'] ?? ''));
                }
            } elseif (($r['schema_type'] ?? '') === 'redirect'
                && ($directUrl = orbitraStreamDirectUrl((string) ($r['schema_custom_json'] ?? ''))) !== '') {
                // A redirect stream that sends to a URL of its own (Direct URL
                // mode, or an offer entry carrying a URL): no offer_id lands
                // on the click, so the column used to show "-".
                $dest['kind'] = 'direct_url';
                $dest['url'] = orbitraResolveOfferUrlMacros($directUrl, $id, 0, $params, $macroContext);
            } elseif (($r['schema_type'] ?? '') === 'action') {
                $raw = trim((string) ($r['action_payload'] ?? ''));
                $type = $raw;
                $payload = '';
                if (strpos($raw, ':') !== false) {
                    [$type, $payload] = explode(':', $raw, 2);
                }
                $type = trim($type);
                // Same fallback as performTrackerAction(): unknown = legacy HTML.
                require_once __DIR__ . '/stream_action.php';
                if (!in_array($type, orbitraTrackerActionTypes(), true)) {
                    $payload = $raw;
                    $type = $raw === '' ? 'do_nothing' : 'show_html';
                }
                $dest['kind'] = 'action';
                $dest['action'] = $type;
                // Only the campaign id is worth showing; text/HTML bodies are not.
                $dest['payload'] = $type === 'to_campaign' ? trim($payload) : '';
            }

            // A landing-only click: the offer is chosen after the landing, or
            // none yet — or the click's offer has no URL, which leaves the
            // landing as the place the router sent the visitor to.
            if ($dest['kind'] === 'none' && $landingId > 0) {
                $dest['kind'] = 'landing';
                $dest['id'] = $landingId;
                $landing = $landingRow($landingId);
                if ($landing) {
                    $dest['name'] = trim((string) ($landing['name'] ?? ''));
                    // '' for a local or action landing: the tracker shows the
                    // page itself, and the name above says which.
                    $dest['url'] = trim((string) ($landing['url'] ?? ''));
                } else {
                    $dest['missing'] = true;
                }
            }

            // An offer saved without a URL and no landing to go on to: the
            // router had nowhere to send the visitor. Worth a name in the log —
            // it is a broken stream, not a missing record.
            if ($dest['kind'] === 'none' && $urlLessOffer !== null) {
                $dest['kind'] = 'offer';
                $dest['id'] = $offerId;
                $dest['name'] = trim((string) ($urlLessOffer['name'] ?? ''));
            }

            // Nothing more specific than the stream that took the click: a
            // redirect stream with several URLs of its own (which one is not
            // recorded), or a stream that had no offer or landing for the
            // visitor. The stream's name is still an answer to "where did they go".
            if ($dest['kind'] === 'none' && $streamId > 0) {
                $dest['kind'] = 'stream';
                $dest['id'] = $streamId;
                if ((int) ($r['stream_row_id'] ?? 0) <= 0) {
                    $dest['missing'] = true;
                } else {
                    $dest['name'] = trim((string) ($r['stream_name'] ?? ''));
                }
            }
            $out[$id] = $dest;
        }
        return $out;
    }
}

if (!function_exists('orbitraStreamDirectUrl')) {
    /**
     * The URL a redirect stream sends to without a tracker offer, as the
     * runtime picks it (index.php / click.php): Direct URL mode first, else an
     * offer entry that carries a URL. Several URL entries rotate, so only an
     * unambiguous one is returned; '' when the stream redirects to offers.
     */
    function orbitraStreamDirectUrl(string $schemaCustomJson): string
    {
        $custom = json_decode($schemaCustomJson, true);
        if (!is_array($custom)) {
            return '';
        }
        if (!empty($custom['direct_url']) || ($custom['redirect_mode'] ?? '') === 'direct_url') {
            return trim((string) ($custom['direct_url'] ?? ''));
        }
        $urls = [];
        foreach ((array) ($custom['offers'] ?? []) as $entry) {
            if (is_array($entry) && trim((string) ($entry['url'] ?? '')) !== '') {
                $urls[] = trim((string) $entry['url']);
            }
        }
        $urls = array_values(array_unique($urls));
        return count($urls) === 1 ? $urls[0] : '';
    }
}
