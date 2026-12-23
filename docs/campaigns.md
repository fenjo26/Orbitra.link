# Campaigns and Streams

A campaign is the URL traffic arrives on plus a set of **streams** that decide where each visitor goes. The **Campaigns** section is in the top menu.

## The campaign editor

The editor opens full-screen. On a wide screen (1280px and up) it is split into two panels: campaign settings on the left, streams on the right; on a narrower screen it becomes a single column.

### Settings tabs

| Tab | What is there |
|---|---|
| **General** | Name, alias (6 characters, generated automatically), campaign URL, domain, group, traffic source, state, test link; lower on the tab — the [social link preview](#social-link-preview) card and the [Zone Killer](push-pop-networks.md#zone-killer) rule |
| **Finance** | Cost model, uniqueness, stream rotation type |
| **Parameters** | Which link parameters the tracker saves into the click (`keyword`, `cost`, `external_id`, `creative_id`, `ad_campaign_id`, `source`, `sub_id_1` … `sub_id_30`) and which source parameters to take them from |
| **Integrations** | Pixels (Facebook / TikTok etc., see [Facebook / Meta](facebook.md)) and connecting cost synchronization ([Costs](costs.md)) |
| **Tracking** | Integration code generator: the tracking script, `kclient.js`, `kclient.php`, the pixel, banners (script / iframe), the WordPress plugin, widgets (a countdown timer, the "back button", exit-intent). Available after the first save — the code contains the campaign token |
| **Popup** | The campaign's own [conversion popup](conversion-popups.md): on/off (a dot on the tab while on), a live preview, four steps and an *Advanced* section |
| **Rules** | The campaign's own [rules](#campaign-rules): notify in Telegram, pause the campaign, switch an offer or landing off in the split — a tab of their own (they used to sit at the bottom of **General**) |
| **S2S Postbacks** | Outgoing postbacks to the traffic source, a postback tester, re-sending missed conversions — see [Postbacks and conversions](postbacks.md) |
| **Notes & changes** | The campaign note (free-form text) and the [change log](guide-change-log.md): what was changed and when, with the numbers before and after each change |

### Cost models

The **Finance** tab: what you pay for and how much. This is your spend on traffic, not the partner network's payout. The price becomes the spend of **new** clicks; past reports do not change.

| Model | Spend of a click |
|---|---|
| CPC (and CPV after a Keitaro import) | the amount for every click |
| CPuC | the amount for a click unique to the campaign |
| CPM | a thousandth of the amount for every click: the tracker sees visits, not impressions |
| CPA | the amount for every conversion except rejected and trash |
| CPS | the amount for every approved sale or deposit |
| RevShare | a percent of the click's revenue |

A price in the link (`cost={cost}`) wins over the campaign's. RevShare is counted from the payouts of conversions other than rejected and trash. "Update costs" replaces the spend of the whole period. When spend arrives from an ad account or a cost service, the campaign's price switches itself off, and on those days it is taken off the clicks the import did not reach, so nothing is counted twice ([Costs](costs.md)). Leave 0 if spend comes from an ad account or the traffic is free.

Before this version the field was saved but did nothing. After the update it starts to work by itself, except for amounts that look like a mistake: a click price not below the average payout or too large, a CPA / CPS / RevShare model, or a campaign that already has spend. Such campaigns carry a ⚠ mark in the list and ask you to confirm the amount on the Finance tab.

### Uniqueness

- **Method:** IP, IP + User-Agent, or Cookies.
- **Period:** in hours.
- Uniqueness is computed in three scopes — per campaign, per stream, and globally; all three are visible in reports.

### Campaign state

A stopped campaign (`paused` / `disabled`) responds with `503`, an archived one with `404`. This applies to the alias URL, `click.php`, and the Click API.

## Social link preview

A card on the editor's **General** tab. When enabled, a social or messenger preview bot hitting the campaign URL — `facebookexternalhit`, `telegrambot`, `whatsapp`, `twitterbot` and the other link-preview fetchers — gets a minimal `og:*` card with your title, description and image instead of the click flow. Every human is routed exactly as always: no delay, no different page.

Search crawlers (googlebot & co) deliberately keep seeing the real campaign answer — this is only the messengers' preview fetchers; full bot handling is [cloaking](cloaking.md)'s job. The one-time disclaimer records that platform rules on custom previews are the operator's responsibility.

## Streams

A stream is a routing rule: filters (who it matches) + a schema (what to show).

### Types and order

1. **Intercepting** — checked first. Suited for bots, white pages, exceptions.
2. **Regular** — the main traffic. Selected by position or by weight (the rotation type on the "Finance" tab).
3. **Default** — when nothing above matched.

Saving a campaign does not recreate its streams: each stream keeps a stable ID, so click history does not scatter across old numbers. New streams are named "Stream 1", "Stream 2" … The chevron on a card collapses the stream; the state is remembered per campaign.

Each stream card shows visits, uniques, bots, and the share of campaign traffic for today / yesterday / 7 / 30 days. This makes it easy to see how much traffic went to the white stream and how much to the money stream.

### Filters

| Filter | How it works |
|---|---|
| **Country** | A list of countries or a geo profile (EU, CIS…). If the country cannot be determined and "include" mode is on, the filter does not let the visitor through — but only when a geo database is installed; without one the filter abstains |
| **Device** | Desktop / mobile / tablets |
| **Operating system**, **Browser** | Values are chosen from the list the tracker actually recognizes, including in-app browsers (TikTok, Facebook, Instagram, Telegram, WebView). You can type your own value and press Enter |
| **Browser language** | `en` — any English, `en-IN` — English (India) only. The entire `Accept-Language` is considered, not just the first language |
| **Bot** | The bot detector at maximum sensitivity (the same one used in cloaking) |
| **IP address** | Addresses and CIDR, IPv4 and IPv6 |
| **Provider (ISP)** | Compared against the visitor's ISP and ASN (requires the ASN database) |
| **Connection type** | `mobile`, `wifi` (fixed broadband), `dialup`, `corporate`. Needs a source that knows it: a commercial IP2Location BIN or an uploaded mobile-operator list (see [Administration → Geo databases](administration.md#geo-databases)). Without one the filter does not vote |
| **Mobile operator** | Substring match on the visitor's operator (`megafon`, `vodafone`, `t-mobile`). Same sources as the connection type. A visitor with no operator is simply "not this operator" |
| **Referer**, **Keyword** | Compared against the click's value |
| **URL parameter** | Any link parameter by name. Case-insensitive exact match, `*` — any characters, "Empty" — the parameter is missing or empty |
| **Day of week**, **Time** | By the visitor's local time (time zone from the geo database; without it, server time) |

A stream's filters are combined with **AND** (all must match) or **OR** (one is enough). A filter that cannot reach a decision (no geo database, no ISP data) does not vote: under "AND" it does not block the stream, under "OR" it does not open it.

**A trick against TikTok moderation** via "URL parameter": add `xxx=__PLACEMENT__` to the campaign URL; on an intercepting stream with a white page, set a "URL parameter" filter on `xxx` with the values `__PLACEMENT__` and "Empty". In a real click the network substitutes the macro's value, while a moderator opening the bare link arrives with `__PLACEMENT__` or without the parameter.

### Schemas

| Schema | What happens |
|---|---|
| **Direct redirect to offer** | A redirect to an offer from the catalog (several offers rotated by weight) or to a direct URL. Every such transition is a click |
| **Landing + Offer** | Shows a landing from which the visitor goes on to the offer. The offer is optional |
| **Action** | Do nothing, 404, 403, 500, 503, show text, show HTML, send to another campaign (the click is written to both). 403 / 500 / 503 answer with nginx's stock error page, like an ordinary server; 503 adds `Retry-After: 3600`, so crawlers treat the page as temporarily down rather than gone |
| **Cloaking** | Splits traffic between a safe page and a money page — see [Cloaking](cloaking.md) |

A new stream starts as *Direct redirect to offer*, so it shows offers only. To add a landing, switch the stream's schema to *Landing + Offer* (the hint under the offers does it in one click): the stream gains a **Landings** block next to **Offers**, as in Keitaro's "Landings and offers" schema.

**Offer selection** in the "Landing + Offer" schema:

- **After the click** (the default for new streams) — the offer is chosen when the visitor actually leaves the landing. LP clicks, LP CTR, and time to offer are honest. Works on the campaign test link and on a stream with "Collect clicks" off too (since v2.4.5).
- **Before the click** — every landing view counts as a click to the offer (legacy behavior, LP CTR around 100%).

**Returning visitor** (three options under the offers in *Direct redirect to offer*, *Landing + Offer* and the cloaking money page) decides what a visitor who comes back gets:

- **Pick anew every time** (default) — the weights are rolled on every visit, a page reload included.
- **Unseen first** — a landing and an offer of this stream they have not been shown yet. The weights still decide among the unseen ones. Once the visitor has seen every item, they get the one seen longest ago, so the stream cycles instead of repeating the favourite. Made for push, pop and in-page traffic, where the same people come back many times. Memory is the `orbitra_seen` cookie on the tracking domain (30 days, the last 30 items).
- **Keep for the visitor** — the same landing and offer this stream showed them last time, also when they just reload the page a second later. If that landing or offer has since been disabled or hit its cap, the weights pick a new one and that becomes the binding. When the campaign splits traffic between streams by weight, a visitor bound to a stream with this option stays in that stream too. Memory is the `orbitra_stick` cookie on the tracking domain, per stream, 30 days.
- **Keep for (hours)** — a time limit on "Keep for the visitor", empty by default (no limit). Within that many hours of the visitor's latest visit they get the same landing and offer; after it, one of the stream they have not been shown yet (all seen: the one seen longest ago), which becomes the new binding and restarts the time. Each visit restarts the time too, so it counts from the visitor's last visit, not the first one. The limit applies to the stream binding of a weight split the same way. What a limited binding shows is also written to `orbitra_seen`, as with "Unseen first".
- **Ad parameter** — the name of the click parameter that tells one ad from another (e.g. `creative`, `sub_id_2`). A visitor arriving with another value of it is not held by the binding made for the previous ad: they get a landing and offer not shown to them yet, within the time limit too, and that becomes the new binding. A click that carries no value of the parameter (a landing's offer link, a reload) keeps the binding. Works without a time limit as well; empty means the ad does not matter.

Both memories are cookies: no extra database work per click, and a visitor in another browser, in incognito or after clearing cookies starts over. They apply to clicks through the campaign link (`index.php`), including the deferred offer at `/?_lp=1`; the Click API (`kclient.php`) and `click.php` keep the plain weighted pick.

How to build the offer link on the landing itself (`{offer}`, `/?_lp=1`, passing `sub_id_N` to the offer) is covered in [Landing pages](landing-pages.md).

### Offer redirect types

Set on the offer. Macros and the SSRF check are the same for all types.

| Type | Behavior |
|---|---|
| HTTP redirect | 302, the default |
| JS redirect | An HTML page that navigates via JavaScript |
| Meta Refresh | A `<meta http-equiv="refresh">` tag |
| Double Meta Refresh | Two meta refresh pages with no referrer, the second one on the tracker (`/?_dm=…`): the offer and the network see neither the ad source nor your landing |
| Iframe | The offer in a full-page iframe on your domain |
| Form Submit | An auto-submitted POST form: tracking data in the request body |
| curl proxy | The offer page served through your server with a `<base>` tag |

**Double Meta Refresh** is also available on redirect landings, and a Keitaro stream with "Double meta" arrives as it is on import (it used to be simplified to Meta Refresh). The `/?_dm=` page is signed with the tracker's postback key and lives 5 minutes, so it cannot be used as an open redirect: a forged or expired link answers 404.

**curl proxy** is the one type where the server itself fetches the offer page, so it follows the same rule as [preload landings](landing-pages.md#preload-landings): the URL and every redirect must point to a public address, otherwise the visitor gets a plain redirect.

### Rotation with auto-optimization

The **Auto** switch next to a stream's offer or landing list enables automatic weight recalculation by a metric: confirmed sales, CR, EPV, EPC, or ROI (ROI requires costs). Configurable: the window in days, the minimum number of sales before taking part in the split, the lower and upper bounds of the share, and the recalculation interval. Recalculation is done by the `rotation_optimiser_cron.php` cron; the decision log is visible in the stream card. While "Auto" is on, manual weight entry is locked.

When **Telegram reports** is on in the conditions, the optimiser sends a message to the admin bot's alert chats (those with `/notify on`) when weights move — which items, old → new share, the metric behind it — at most once an hour per list. Every move stays in the stream card's log. The campaign list marks campaigns with auto-optimisation on with a ⇄ icon.

### Campaign rules

Campaign editor → **Rules** tab: "if these numbers over the last N hours, then …". Ready rules (*Offer spends without sales*, *Campaign in the red*, *Traffic stopped*, *Stop-loss*) open the form prefilled.

- **What to watch** — the campaign as a whole, or each offer / each landing that is on in the campaign's stream rotations, separately.
- **Conditions** — up to 5, all must hold: spend, clicks, conversions, sales, registrations, deposits, revenue, profit, ROI, CR, EPC. Numbers are the report's own (safe-page traffic excluded the same way). ROI with no spend never fires.
- **Then** — *only notify in Telegram*; *pause the campaign* (same as the pause toggle; the ad network keeps spending — the form warns); *switch it off in the split* (the offer/landing gets paused in every stream of the campaign; the last enabled item of a stream is never switched off).
- **Do not repeat for** — the same target is not acted on again by this rule for that long; **Check** — how often.

**Check now** shows which targets would fire right now without doing anything. The rule's history is under the list. Rules run from `rotation_optimiser_cron.php`, so existing installs need no new crontab line. The campaign list marks campaigns with active rules with a ⚡ icon.


### Flow diagram

**List / Flow** in the streams header switches the pane to a diagram of the campaign's routing for the selected period: campaign → streams (in their order, coloured by type) → landings → offers and actions (404, 403, safe page, direct URL…). A ribbon's width is its share of the campaign's traffic; a configured route that carried nothing in the period is a thin dashed line, so a brand-new campaign still shows where traffic *would* go. Each node shows its visits, share and conversions; a landing also shows its CTR — with *offer after the click*, the offer ribbons out of a landing are real transitions, so the gap between what enters and what leaves is the landing's drop-off. Hover a node to highlight its routes, click a stream to open its card. Traffic of deleted streams is its own node so the totals add up. Data: `campaign_stream_stats&flow=1` (hits per stream × landing × offer, frozen statistics included).

### Other stream settings

- **Collect clicks** — when disabled, the visitor still gets a direction, but the click is not written (there is nothing to attach a conversion to).

**Bot Challenge** is a campaign setting, not a stream one: a human check (reCAPTCHA v2/v3 or your own code) before a stream is chosen.

## Test link

The **Test link** row on the "General" tab produces a campaign URL signed with `?_t=<id>:<hmac>`. Real routing works along it — streams, filters, rotation, landings, offers — but the click is not recorded, so statistics stay clean.

- `&_geo=DE` — override the visitor's country: test geo streams without a VPN.
- `&_dbg=1` — instead of a redirect, a trace page: every stream with its type, schema, and each filter's vote (matched / did not match / abstained and why), the selected stream, and the final URL with macros substituted.

The signature is derived from the installation's postback key, so it survives a campaign token change; changing the postback key revokes all test links. An invalid or foreign signature turns the request into an ordinary click.

## Traffic simulation

**⚙ → Traffic simulation**: set an IP, User-Agent, country, device, language, and URL parameters — the panel will show which stream fired and why, without recording anything.

The simulation runs the same code as a live click — the stream filters (`core/stream_match.php`) and the cloak verdict (`orbitraCloakDecision`), including the cloak card's country, device and Bot ISP rules and its gate mode ("send clean visitors to the next stream"). It reads the **saved** configuration, so save the campaign first. To check a real request end to end, open the signed test link with `&_dbg=1` (above).

## Click API and campaign tokens

Every campaign has a token (32 hex characters). Integration scripts (`click.php`, `kclient.php`, `tracking.js`, Click API v3 `/click_api/v3`) address the campaign by token, not by ID. Tokens are transferred on import from Keitaro, so already-installed scripts keep working. The token can be reissued in the editor. For details on the PHP client, see [Tracking Client (PHP)](tracking-client-php.md).

## Duplicate protection

- A repeat click from the same visitor (campaign + IP + User-Agent) within 2 seconds is not written as a second row; the redirect receives the ID of the already-recorded click. The window is the **Duplicate-click window** setting (**Settings → System**, 0–10 seconds, default 2): `0` records every request as its own row. For load tests of the "each request recorded separately" kind (CPA.RIP), set it to `0` — otherwise repeats inside the window are legitimately collapsed into the first click and the per-request check fails.
- The same window applies to the Click API (`tracking.js`, `kclient.js`, `kclient.php`), but a request with a new ad marker (another `fbclid`, `gclid`, `utm_*`, `sub_id_N`) is always its own click. If a server-side integration does not forward the visitor's real IP (the `ip` parameter), repeats are not collapsed: otherwise different people would merge into one click.
- Browser prefetch/prerender requests are served but not written. `kclient.php` also passes on the Facebook app's preload mark (`X-Purpose: preview`); this needs the current `kclient.php` file on the landing.
- If the database is busy (`database is locked`), the click goes to `var/spool/clicks.log`, and the `cli/click_spool_cron.php` cron writes it within a minute.
- A postback that arrives for such a click before it lands is not lost: it is accepted with `200`, shown in **Logs → Incoming postbacks** as *Waiting for click*, and processed by the same cron as soon as the click is in the database — with the time the postback was received. If the click never arrives, the row is closed as *No click found* after two hours.

## Bulk operations

Campaign copying, bulk deletion, import, moving a group of campaigns to another domain (`bulk_set_campaign_domain`, also in [MCP](mcp.md)), renaming groups right in the list.
