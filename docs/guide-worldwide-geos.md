# The whole world on one server

## What this is about

A common line about self-hosted trackers: "the farther the GEO is from the server, the more traffic you lose, so run one server per region". There is some truth in it, but the loss happens on the network, not in the tracker. This page explains where the loss comes from and how to run worldwide traffic through one Orbitra server.

## Where the delay comes from

Orbitra processes a click in a few milliseconds: in the load test (4 vCPU, 480 clicks per second) the median was 4–6.5 ms. The rest of the time the visitor waits for the network.

You can see the tracker's own share on any click: every response carries `Server-Timing: app;dur=6.4` — milliseconds spent inside the tracker, without the network. In the browser: DevTools → Network → the request → Timing; in a terminal: `curl -sI https://your-domain/alias | grep -i server-timing`.

Light in optical fibre covers about 100 km per millisecond one way. Real routes are longer than a straight line, so a round trip (RTT) comes out roughly like this:

| Server in Frankfurt → visitor in | RTT, roughly |
|---|---|
| Warsaw | 15–25 ms |
| Istanbul | 40–60 ms |
| Mumbai | 110–150 ms |
| São Paulo | 180–220 ms |
| Jakarta | 170–220 ms |

A new visitor needs three round trips to the server, not one: open a TCP connection, agree on encryption (TLS), and only then send the request. For Jakarta that is 3 × ~200 ms, about 0.6 s before the first byte of the redirect. Push and pop traffic on phones partly closes the tab in that time. That is the "traffic lost far from the server".

## What to do

### 1. Put Cloudflare's proxy in front of the tracking domains

Connect Cloudflare under **⚙ → Integrations → Cloudflare** and turn the proxy on (the orange cloud); details in [Cloudflare](cloudflare.md). What changes:

- the visitor opens TCP and TLS with the nearest Cloudflare node (in Jakarta, in Jakarta): tens of milliseconds instead of hundreds;
- only the request itself travels to your server, over a connection Cloudflare already holds open;
- on a far GEO one long round trip is left instead of three: about 0.25 s instead of 0.6 s.

Behind Cloudflare, Orbitra still sees the visitor's real IP: nginx trusts `CF-Connecting-IP` only from Cloudflare's own networks. GEO, filters and cloaking work as they do without the proxy.

Set the zone's SSL mode to **Full** or **Full (strict)** ([setting up Strict](CLOUDFLARE_FULL_STRICT_SSL.md)). Flexible also works, but then the leg from Cloudflare to your server is not encrypted.

### 2. Serve the heavy part from the edge

Orbitra serves images, styles and scripts of local landings with `Cache-Control: public` for an hour. Cloudflare caches them on its nodes, so the second and later visitors from a region get them nearby. The landing HTML is not cached, because it carries the macros of one particular click, and that is how it should be.

### 3. Don't add hops you don't need

Every redirect type other than HTTP 302 is an HTML page of its own:

| Redirect type | Extra round trips |
|---|---|
| HTTP 302 | 0 |
| JS redirect, Meta Refresh | 0 to the tracker, but the browser parses a page first |
| Double Meta Refresh | +1 (the second page is on the tracker) |

On far GEOs, use JS, Meta and Double Meta only where you need them: the source blocks server-side redirects, or the referrer has to be hidden.

### 4. Put the server at the traffic's centre of mass

| Main traffic | Where to put the server |
|---|---|
| Europe, CIS, Turkey, Middle East, Africa | Frankfurt, Amsterdam |
| North and Latin America | US East (New York, Virginia, Miami) |
| South-East Asia, India, Australia | Singapore |
| A mix of everything | Frankfurt or Amsterdam: closest to most GEOs |

A second tracker for a separate region is worth it once that region is a large share of your traffic and its loss shows in the numbers (see below). That means two separate trackers, each with its own database and campaigns.

### 5. Check the loss in numbers

For the same period, compare clicks in the network's dashboard with clicks in an Orbitra report grouped by country. There is always some gap: network bots that never follow the redirect, prefetch, duplicates. So compare GEOs with each other, not with zero. If a far GEO's gap is clearly larger than a near one's, turn Cloudflare on and check again a couple of days later.

For Facebook and TikTok the **Click loss** column in the reports does this: 1 − tracker visits / platform clicks.

## In short

- The tracker handles a click in milliseconds; the delay on far GEOs is the network.
- Cloudflare's proxy on the tracking domain removes two of the three round trips to the server.
- Don't use JS, Meta and Double Meta without a reason: on far GEOs every hop shows.
- Put the server near most of your traffic; add a second one when the numbers say so.
