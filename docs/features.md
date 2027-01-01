# Orbitra Features

A short overview with links to detailed pages. The per-version change history is in the [CHANGELOG](../CHANGELOG.md).

## Traffic

- **Campaigns and streams** — intercepting, regular, and default streams; rotation by position or weight; 14 filter types (country, device, OS, browser, language with regions, bot, IP, ISP, connection type, referer, keyword, URL parameter, day of week, time); AND / OR logic. → [Campaigns and streams](campaigns.md)
- **Schemas** — direct redirect to offer, landing + offer, action (404, text, HTML, another campaign), cloaking. Redirect types: HTTP, JS, Meta Refresh, Double Meta Refresh (no referrer), iframe, POST form, curl proxy.
- **Rotation auto-optimization** — offer and landing weights recalculated by sales, CR, EPV, EPC, or ROI.
- **Unseen first** — a returning visitor gets a landing / offer of the stream they have not seen yet, then the one seen longest ago; for push, pop and in-page traffic. → [Campaigns and streams](campaigns.md)
- **Test links** — real routing without recording a click, country override with `_geo`, tracing with `_dbg`.
- **Browser check** — catches bots, moderators' VMs, emulators and anti-detect browsers by contradictions the browser reports (software GPU, phone UA on a desktop platform, phone without touch); Off / Observe / Soft / Strict in Settings → Bots, never used for uniqueness. → [Browser check](browser-check.md)
- **Cloaking** — data centers, VPNs and proxies, bot lists, User-Agent heuristics, JavaScript verification, a "clean visitors to the next stream" mode. → [Cloaking](cloaking.md)
- **Landing pages** — local (ZIP and the built-in editor), external, preload, action, PHP; the `{offer}` macro, passing the choice made on the landing into `sub_id_N`, time on page. → [Landing pages](landing-pages.md), [Tracking Client (PHP)](tracking-client-php.md)
- **PWA landing pages and Web Push** — a store-style app builder with a rich native install sheet (your screenshots inside Chrome's install prompt, a live install-readiness check), a screen funnel, a localized offline page and in-app-browser guidance, your own subscriber base and push campaigns on your own VAPID keys with push-click tracking, per-message CTR, geo/language targeting, banner images and one-tap unsubscribe. → [PWA and Web Push](pwa-push.md), [PWA Funnel](pwa-funnel.md), [Content gallery](content-gallery.md)
- **Conversion popups** — each campaign's own popup with the offer button (editor → Popup tab): template, text & amount, image, timing, a live preview and a readiness hint; popup funnel statistics and a design × text variant dimension; Integrations → Conversion popups holds the overview and the template for new popups. → [Conversion popups](conversion-popups.md)
- **Orbitra Pixel** — one snippet for landings hosted outside Orbitra (Tilda, WordPress, any server): counts the click, puts the campaign's Facebook / TikTok pixels on the page, and on the thank-you page counts the lead in the tracker and in the pixels at once (no double counting with CAPI); with a built-in installation check. → [Orbitra Pixel](orbitra-pixel.md)
- **Session recordings and click heatmaps** — Clarity-style replays of real visits (mouse, scroll, clicks) recorded on your own server: per-landing switch and, since v1.8.3, a per-campaign switch for whole sites with `tracking.js` (multi-page visits glued into one click and one recording, per-page click heatmaps, filters by traffic source and page); local offers uploaded to Orbitra record too — the offer page continues the landing's recording, and a direct-to-offer click records under the campaign switch; share of visitors, recording window, storage limits that overwrite the oldest recordings; an opt-in EU cookie-consent mode (`OrbitraReplay.consent()` / `revoke()`); form fields masked in the browser; click heatmap and scroll map per landing. → [Session recordings](session-recordings.md)
- **Social link preview** — messenger and social preview bots get your og:* card instead of the click flow; humans are routed as always. → [Campaigns and streams](campaigns.md#social-link-preview)
- **Click API** — Keitaro-compatible campaign tokens, `click.php`, Click API v3, `kclient.php`.

## Conversions and money

- **Postbacks** — status training, built-in aliases, custom conversion types, currency conversion, an incoming-postback log. → [Postbacks and conversions](postbacks.md)
- **S2S to the source** — a queue with retries, a tester, re-sending missed conversions, auto-filling the source postback.
- **Conversions API** — Meta and TikTok, with reliable delivery and confirmation. → [Facebook / Meta](facebook.md)
- **Costs** — Facebook, TikTok (including without a developer app, via MCP), Google Ads with MCC, Dolphin / Fbtool, unmatched-cost diagnostics. → [Costs](costs.md)
- **Push & pop networks** — spend import from AdMaven, PropellerAds, Kadam, Galaxion, HilltopAds, Adsterra and Clickadu, per campaign and — where the network reports it — per zone (site). → [Push & pop networks](push-pop-networks.md)
- **Zone Killer** — per-campaign rules that surface (and in auto mode block through the network's API) the zones burning money; dry-run by default, with a block journal. → [Push & pop networks](push-pop-networks.md#zone-killer)
- **Revenue aggregator** — pulls revenue from affiliate-network dashboards without postbacks.

## Leads and orders (form offers)

- **LeadForge** — upload landing ZIPs (one or 50+ at once), it detects the source network and foreign scripts, then rebuilds the landing in one of three modes (Auto, Cross network swap, Raw clone patch): a generated `order.php` sends each lead straight to the network's API (Dr.Cash, Webvork, Leadbit, Everad, KMA, TerraLeads, LemonAD, Lucky.online, Ezaff, AdCombo or any custom POST API), with a GEO phone mask and validation, a localised thank-you page, the click-ID bridge and an end-to-end Auto QA score. Saved as a landing and/or a local offer. → [LeadForge guide](guide-leadforge.md), [Landing pages](landing-pages.md#leadforge-20-landing-analyzer-js-validation--multi-network-bridge)
- **CRM and anti-shaving vault** — every lead with the phone as typed and as delivered (E.164), the exact network request and response, attribution and the network's status from the postback; shave suspects, lost-in-transit and duplicate badges, an evidence pack for the network's support, manual leads, CSV export and a signed `/crm-ingest` endpoint for external forms. → [CRM guide](guide-crm.md)

## Analytics

- Dashboard, campaign list with customizable columns, a report builder with ~40 dimensions, trends, cohorts. → [Reports, logs, and metrics](reports.md)
- The dashboard has a **Countries (Top 10)** block; the columns of its top 10 tables are the user's pick (clicks, unique clicks, conversions by default; cost, revenue and profit for those with the finance right), and rows without data in the period are hidden by default.
- **Reports** is an item of the main menu: the campaign report over all campaigns or one, and the conversions log with filters by geo, campaign, offer and site.
- Dashboard data blocks are clickable: a row in the Campaigns / Offers / Landings / Sources tops opens that entity's settings (a campaign — straight in its multi-tab editor; a PWA landing — in its own constructor). → [Reports, logs, and metrics](reports.md)
- A Keitaro-style click log: columns and filters on any parameter, CSV up to 100,000 rows, a click card with full device detail and the real direction.
- An honest landing funnel: real clicks through, time to offer, time on page, "possible bots".

## Infrastructure

- **Domains and SSL** — automatic Let's Encrypt, Cloudflare (multiple accounts), Namecheap and Dynadot with purchase and parking, backorder. → [Domains and SSL](domains.md)
- **A static site on the domain root** — a multi-page local landing served from `/` and its own paths, with clean URLs and its own `404.html`; bound in the domain form or right in the landing editor. Every domain root has one owner (a campaign, a site or a PWA opening from it), shown in the domain list's **Used by** column. → [Domains and SSL](domains.md)
- **A PWA: from the domain root or by its own path** — a switch under the domain select in the PWA builder, each way with its address; by its own path the PWA leaves the root free for a site or a campaign. → [PWA and Web Push](pwa-push.md)
- **One-command install** on Ubuntu / Debian, updates from the panel. → [Installation and updates](deployment.md)
- **Link checks** — the tracker opens its offers and domains on a schedule, follows the redirects and reports what stopped working; Telegram alerts, optional proxies. → [Link checks](link-checks.md)
- **Migration from Keitaro** with token preservation. → [Migrating from Keitaro](keitaro-migration.md)
- **Migration from Binom** via the v2 Public API — no dump file, the panel pulls campaigns with paths, rules and weights straight from the live tracker. → [Migrating from Binom](binom-migration.md)

## Management

- Users with per-resource permissions and access to individual campaigns, two-factor login, API keys. → [Administration](administration.md)
- **Telegram bot** — notifications, a digest, commands with statistics. → [Telegram bot](telegram.md)
- **AI assistant** — a chat in the panel on your own API key: reads the reports, writes variants for a landing text A/B test, sets stream shares and rotation weights, switches streams and campaigns — under the signed-in user's rights and with a confirmation in plain words before anything changes. → [AI assistant](ai-assistant.md)
- **MCP** — connecting Claude and other AI assistants to the tracker. → [MCP](mcp.md)
- **REST API** — ~360 actions. → [REST API](api.md)
- A Facebook Ads Manager extension, 11 interface languages, themes.

## v1.7.1 additions

- **TikTok cost timezone**: spend is laid out by the ad account's own calendar day (was UTC); OAuth connects pick timezone/currency up automatically; `aggregator_cron.php --rematch --days=30` re-spreads history.
- **Agencies**: the reseller's commission is written into every import — ROI includes it from the first sync, history never rewrites.
- **Ad names & platform metrics in reports**: names instead of ids, status chips, Impressions / platform clicks / CPM / CTR / **Click loss** (1 − tracker visitors / platform clicks).
- **Creatives library**: the gallery's Creatives tab — platform-synced files with spend/revenue/ROI, dHash families (a manual draft picks up metrics when an ad starts running it), tags, per-day series, campaign-report grouping, Telegram top/worst digest with burnout alerts, MCP tools.
- **In-app browser escape** (PWA renderer v19+): intent:// / x-safari exit with click continuity and a success-rate metric.
- **Push engagement**: honest "viewed" events from the device, conversion attribution per push (window, last click wins), {offer.value} macros from the offer's per-country table, sending at the subscriber's local time with quiet hours.
- **FB comment cleaner**: rule sets (stop words with whole-word mode, admin regexes, links/contacts/emoji/repeats/length), dry-run by default, hide by default, journal with restore, auto-pause on rate limits.
- **External PWA builders** (PWA.Group / TSL.app / custom) as weighted stream targets with `/eflow/<campaign>` return and `{eid}` postbacks.
- **Telegram channels as offers** on separate funnel bots (never the admin bot): `t.me/<funnel bot>?start=<subid>` deep links, join-request invites, auto-approval within the offer window, `tg_join` conversions, inbound postbacks by `tg_user_id` + `channel_id`.
- **Conversion alerts to channels**: rule-based alerts through the admin bot — chosen chat, statuses and campaigns, HTML template with ad-name macros, test send and log.


## v1.7.3 additions

- **Operator web push**: the panel installs as an app (navbar Install pill / iOS guidance); every user can subscribe their own devices and receive conversion pushes (status/campaign filters) and day/week/month digests at their profile-local time. → [PWA and Web Push](pwa-push.md)
- **Notifications page**: push (personal) + Telegram (admin: chats with per-chat toggles, link codes, digest schedule, channel rules) in one place, with entries from the avatar/gear menus, the Profile and the Push page; deep links `?tab=notifications&sub=…`.
- **Telegram weekly/monthly digests**: the last complete week (Mon–Sun) and month, dated titles, `/weekly` `/monthly` commands in every interface language, once-per-window delivery with catch-up.
- **Digest honesty**: windows in the reader's timezone (push — profile; Telegram — first admin), safe-page hits of cloaked campaigns excluded, unique tray tags per conversion, tap-throughs to the conversions view / dashboard.

## v1.7.4 additions

- **Push delivery hardening**: the operator push sender loads on every path (the *Send test* button, conversion pushes from postbacks, funnel alerts), not only in the digest cron; on macOS a repeated notification tag no longer arrives as a silent Notification Center update — the worker retires the previous same-tag notification first, and every test push has its own tag.
- **Mobile drawer account block**: the burger menu in a narrow or installed panel opens with the user, *Notifications* (→ *Push to your phone*), *Profile* and — when offered — *Install*, mirroring the desktop avatar menu.
- **Masked secrets for API-key readers**: `api.php?action=settings` called with an API key returns every credential as `********` + the last 4 characters; posting a masked value back never overwrites the stored secret.

## v1.7.5 additions

- **PHP security banner ("php2shell")**: the panel judges the running interpreter against the October 2026 advisory (CVE-2026-109618/109619, unauthenticated RCE, fixed in 8.5.12 / 8.4.27 / 8.3.36 / 8.2.35) and shows a red dashboard banner with branch-specific fix commands until the server is patched; EOL branches (8.1 and older) are pointed at the installer's PHP-upgrade path, distro backports (`apt changelog | grep 109618`) explain the dismiss button, and the in-panel updater prints the same advisory after updating. → [Deployment: Updating PHP](deployment.md)

## v1.7.7 additions

- **Paste-safe patch block in the PHP banner**: pasting the command block whole used to die at apt's `Continue? [Y/n]` (the next line was consumed as the answer and apt aborted); the block is now fully non-interactive — `NEEDRESTART_MODE=a apt install -y --only-upgrade 'php8.X-*'` — with `-y` answering the confirmation and `NEEDRESTART_MODE=a` answering the Ubuntu 22.04+ service-restart dialog.

## v1.7.6 additions

- **Runnable patch command in the PHP banner**: the v1.7.5 instruction `apt upgrade 'php*'` made apt expand the glob to the whole php section of the Ubuntu archive and abort on conflicts before upgrading anything; the banner, the updater notice and the docs now print `apt install --only-upgrade 'php8.X-*'` (only installed packages of your branch) and restart php-fpm with nginx without naming apache2 on servers that do not have it.

## v1.8.0 additions

- **Push & pop network spend import**: AdMaven, PropellerAds, Kadam, Galaxion (per campaign × zone) and HilltopAds, Adsterra, Clickadu (per campaign) in a *Push/Pop networks* card; zone rows attribute only to clicks carrying both the zone and the network campaign id, leftover zone spend sums onto the campaign's zone-less clicks. → [Push & pop networks](push-pop-networks.md)
- **Zone Killer**: per-campaign rules that surface — and in auto mode block through the network's API — the zones burning money; dry-run by default, block cap per run, append-only journal, Telegram notify. Blocking: AdMaven, HilltopAds, PropellerAds, Kadam, Galaxion; Adsterra/Clickadu copy the list for a manual blacklist. → [Push & pop networks](push-pop-networks.md#zone-killer)
- **Social link preview**: messenger/social preview bots get your og:* card instead of the click flow; humans are routed as always, search crawlers are not touched. → [Campaigns and streams](campaigns.md#social-link-preview)
- **Conversion popups**: a per-campaign plugin (editor → Popup tab, off by default): a popup with the offer button after a delay and real visitor activity; 7 verticals × 29 languages, three designs, a live preview and a readiness hint, popup funnel metrics and the design × text variant dimension; Integrations → Conversion popups is the overview + the template for new popups, and `kclient.php` injects the popup itself. → [Conversion popups](conversion-popups.md)
- **Conversion notifications no longer arrive twice**: a repeat postback with the same status is still stored and logged but stays silent; a new conversion or a status change (lead → sale) notifies as before.

## v1.8.1 additions

- **Session recordings and click heatmaps**: Clarity-style replays of real visits on your own server — per-landing switch, share of visitors, recording window, storage limits overwriting the oldest; rage clicks, a click heatmap and a scroll map per landing. → [Session recordings](session-recordings.md)

## v1.8.2 additions

- **Browser check**: bots, moderators' VMs, emulators and anti-detect browsers caught by contradictions the browser reports about itself (a software GPU, a phone User-Agent on a desktop platform, a phone without touch); Off / Observe / Soft / Strict, never used for uniqueness. → [Browser check](browser-check.md)

## v1.8.3 additions

- **Session recordings for whole sites (organic traffic)**: a per-campaign switch (campaign → Integrations) records sites tracked with `tracking.js` on every page — multi-page visits, page transitions in the player, the entry/last page and a page counter in the list, filters by campaign, traffic source, page substring and multi-page, and a click heatmap per page. → [Session recordings](session-recordings.md)
- **One click per visit** (opt-in): internal navigations of a site glue into a single click and a single recording — same-site referrer, a 30-minute window, and ad markers (`fbclid`, `gclid`, `utm_*`, `sub_id_N`…) re-checked against the remembered click, so a new paid click always gets its own click and attribution. Off by default; an update changes nobody's numbers.
- **Cookie-consent mode for recordings (EU)**: until the site's banner calls `OrbitraReplay.consent()` (the stub always exists in `tracking.js`; a `revoke()` stops recording), nothing is written — not even heatmap clicks. The recorder also picks up the localStorage key `orbitra_replay_consent=1` directly.
