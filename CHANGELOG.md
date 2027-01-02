# Changelog

All notable changes to **Orbitra Tracker** are listed here. The full release
notes for each version also live in [README.md](README.md) (English) and
[README.ru.md](README.ru.md) (Russian) under the *What's New* / *Что нового*
sections.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [2.7.0] — 2027-01-02

Brazilian Portuguese and Turkish, faster reports and panel, clicks no longer lost from the queue, clearer cohorts. No migrations.

### Added

- **Portuguese (Brazil) and Turkish**: the whole panel, with dates and numbers in the local format. Switch in Profile → Settings, in the setup wizard, or for a user in Users. A new install opens in the browser's language.
- **The same languages on the server side**: the Telegram bot (`/lang pt`, `/lang tr`), automation and link-check alerts, Telegram funnel bots, the push unsubscribe page and the AI assistant's answers.
- **Fast reports for recent days on big trackers.** From about 300,000 clicks a week, closed hours are kept as hourly totals, and reports read those instead of every click: the dashboard, the Campaigns / Offers / Landings / Sources lists, countries, the campaign report and all of Analytics (Trends, Compare, Cohorts, Insights except Organic). Any report field works, your own URL parameters included: a new set of fields is noted on the first report and built in the background. On a test database with 4 million clicks in 7 days, reports that took 7–20 s take 0.2–1 s. An hour whose clicks changed is read raw until it is rebuilt; conversions and revenue are always live. Switches on by itself; `cli/db_maintenance.php fix --fast-reports=off` switches it off.
- **System Status shows clicks that could not be written** to the database after 30 attempts, with the command that puts them back in the queue: `sudo php cli/click_spool_cron.php --retry-dead`. Until now they sat in `var/spool/clicks.dead.log` unnoticed.
- **Panel sections open faster**: resting the pointer on a menu item for 150 ms loads that section's code ahead. Passing over the menu loads nothing, and neither do slow connections (2G/3G) or a browser in data-saving mode.

### Changed

- **Campaigns, Offers and Landings lists on big databases**: clicks are summed in one pass instead of campaign by campaign. On a test database with 2 million clicks, a 7-day Campaigns list went from 25 s to 6.5 s, Offers from 36 s to 6.4 s.
- **Unique clicks in the Trends and Compare totals** are now counted as on the dashboard and in the rows above them: a click is marked unique when it arrives. The total used to count different IP addresses over the whole period, so it disagreed with both. The number changes for past periods too.
- **Cohorts are easier to read**: the matrix columns are calendar months with a total row, and rows are titled *Campaign launch month*. The previous view by campaign age (M0, M1…) is one click away, now with the month under each value, and the choice is remembered.
- **Cohorts** no longer read every click of the period three times.
- **Settings sections load separately**: opening System Status downloads 7 KB instead of 142 KB.

### Fixed

- **Clicks lost from the queue**: a click that arrived while the database was busy was dropped if its User-Agent or another field held broken characters. It is now kept, with only those characters replaced.
- **Queued clicks had the wrong time**: they were stamped with the moment they were written to the database, not the moment of the visit; after a long overload, statistics moved by hours.
- **The queue could refill the database journal**: the safeguard that pauses the replay when the journal grows never worked because of an undefined variable.
- **The minute task could stop halfway** with "database is locked" when a click arrived at the wrong moment, and the database journal was not folded until the next minute.
- **Healthy clicks were given up on** when the database took no writes for more than half an hour (compaction, full disk). Such waiting no longer counts as a failed attempt.
- **System Status could fail while the click queue was large**: the whole queue file was read into memory.
- **Offers and landings without traffic** showed 1 empty referrer instead of 0.
- **Active campaigns in Cohorts** counted a campaign twice when it had both clicks and conversions in a period.
- **"% of M0" in Cohorts** (now *% of launch*) took the first month of the chosen dates for 100% when the launch was outside them. Such rows now show dashes and a hint to pick earlier dates.
- **Cohorts dropped everything after a campaign's first 12 months**, so income from long-running campaigns was missing from the matrix and its summary.
- **The dashboard chart over a period older than the raw click retention** drew all those days as a single point.
- **Average time on landing and scroll depth** were cut to a whole number on the dashboard for such periods.
- **Documentation**: the `/lang` command reference listed 7 languages instead of all of them.

## [2.6.8] — 2027-01-01

Ad spend no longer disappears because of an ad without clicks. No migrations.

### Fixed

- **An ad with spend but no clicks no longer wipes out the cost of other ads in its ad set** ([#36](https://github.com/fenjo26/Orbitra.link/issues/36)). Its spend was written over the clicks of its neighbours, so a day that cost 24.00 could show 0.01. Such spend now goes only to clicks that carry no ad ID, where the spend of several ads is added up; if there are none, the row stays unmatched. Affects Facebook, TikTok and Google Ads. A day whose spend is still changing corrects itself on the next sync; for past days run `php aggregator_cron.php --rematch --days=30` once.

## [2.6.7] — 2027-01-01

A proxy per pixel: set it once in the Pixel Vault, and campaigns and AI agents use it.

One migration (104), applied automatically.

### Added

- **Proxy in Pixel Vault profiles** ([#35](https://github.com/fenjo26/Orbitra.link/issues/35)). Set it once and every campaign the pixel is attached to sends its server-side events through it. Changing it in the profile updates those campaigns; a proxy set in a campaign is kept. "Send test event" uses it, saved or not. The campaign's pixel card shows which proxy is in use and whose it is; TikTok pixels get the proxy field in the campaign too.
- **Pixel Vault for AI agents**: the MCP server and the built-in assistant can list pixels, save a pixel and its proxy, attach it to a campaign and send a test event (4 new tools, 79 in total). Tokens and proxy passwords are never shown to them in lists or test results.

### Fixed

- **Typing a proxy as `ip:port:user:pass` by hand** no longer garbles it after the first letter of the password; `socks5://ip:port:user:pass` works, and port 80 is not lost in "Separate fields".
- **Re-attaching the same Pixel Vault profile to a campaign** no longer erases the campaign's own proxy and event mapping.
- **The Pixel Vault test no longer returns the proxy password** to the browser, and the MCP write journal stores proxies without login and password.
- **Editing a Pixel Vault profile through the API** changes only the fields sent; the others used to be reset to defaults.

### Changed

- **Every proxy field explains itself**: a plain hint on what to paste, a line showing how the address was understood (type, address, login), and a message when it is not a proxy.
- **TON is no longer on the list of known crypto currencies**: the rate source stopped serving it, so it had no automatic rate. It can still be the tracker's currency: Settings → General → Other currency, code `TON`, and your own rate.

## [2.6.6] — 2026-12-30

Security update: fixes for an external security report. The serious findings need an account on the panel; an install used by admins only was not exposed to them.

No migrations.

### Security

- **Only an admin can add or change PHP in landings and offers**, in the editor and in ZIP archives. Write access to landings used to be enough to run code on the server. Everyone else keeps editing HTML, CSS, JS and images.
- **A landing or offer cannot act on behalf of the admin who opens it.** Editor previews are sandboxed. On installs with non-admin users, so is any uploaded page opened in a browser signed in to the panel. Visitors get the pages unchanged.
- **A landing no longer gets a service worker over the whole domain**, except a PWA or site bound to that domain.
- **Deactivating a user works.** The checkbox was ignored. Now it ends open sessions at once and stops the user's API keys, MCP and notifications. You cannot deactivate yourself or the last active admin.
- **Cron scripts and one-off tools in the web root no longer run from a browser.** `check_google_ads_oauth.php` showed parts of the Google Ads keys to anyone.
- **The Ads Manager extension and the cost API (Dolphin / Fbtool) follow the key owner's campaign access.**
- **New domains no longer open the panel unless you allow it**, however they are added: Cloudflare import, purchase, Keitaro or Binom import, API or MCP. Only the panel's form did this. Domains you already have are not changed. An API update that omits `admin_access` now keeps it instead of allowing access.
- **GET requests that change data need the CSRF token**, and the session id changes on sign-in.
- **The development router no longer serves the database and source files.** Production nginx never did.

## [2.6.5] — 2026-12-30

The KClient JS code with the Base64 option works.

No migrations. If a site uses the Base64 code, copy it again from the Tracking tab.

### Fixed

- **KClient JS: the code with the "Base64" option works.** The option encoded HTML tags and passed them to `eval`, so the browser stopped with a syntax error, `kclient.js` never loaded and no clicks were recorded. Sites that already use the Base64 code need it copied again from the Tracking tab. The option now also says what it does and does not hide: ad blockers block by domain, so against them use a tracker domain of your own. ([#33](https://github.com/fenjo26/Orbitra.link/issues/33))

## [2.6.4] — 2026-12-30

The panel's timezone in every report, full campaign links, macros in the Pixel Vault.

No migrations.

### Fixed

- **The copy-link button in the campaigns list copies the full link** with the URL parameters (`utm_*`, `sub_id_*`, ad network macros), the same one the campaign editor gives. It used to copy the bare address.
- **Pixel Vault: the Event URL accepts the macros** `{campaign_url}`, `{landing_url}`, `{offer_url}` and `{clickid}`. It used to answer "Event URL must be a valid URL".
- **Editing or switching a Pixel Vault profile no longer wipes the Event URL set in a campaign.** A URL inherited from the profile still follows the profile.
- **TikTok Events API: `{offer_url}` in the Event URL is filled in**, as it already was for Facebook.
- **Test events fill in `{campaign_url}`** when the campaign has a domain.
- **"Today" and the other date presets follow the panel's timezone.** They were counted by the computer's clock, so with Bangkok selected the panel stayed on the previous day until the computer's own midnight. Changing the timezone moves the selected preset at once.
- **The panel's timezone now applies to every report.** Cohorts cut days at UTC midnight, and west of UTC they put partner revenue of the 1st into the previous month. The CRM period, the campaign click log, stream statistics and the ad-attribution check ignored the timezone picked in the calendar. Cohorts, the creative library and the aggregator have the same calendar with a timezone as the other pages.
- **Spend of a new day arrives without waiting for the server's midnight** when the ad account's timezone is ahead of the server's.

## [2.6.3] — 2026-12-28

Exports without cut-offs: conversions, CRM leads, clicks and long reports.

Migration 103 adds one table; existing data is not changed.

### Added

- **The conversion log's CSV carries the click behind each conversion:** language, region, city, device, OS, browser, provider, stream, domain, referrer, User-Agent, the time of the click, and every URL parameter in a column of its own (`sub_id_1`, `utm_source`, ...). The former columns keep their names and places.
- **Language in the conversion log:** a column, sorting and a filter.
- **The conversion log's status filter offers custom statuses** that the log really holds, next to the six standard ones.
- **CRM: a period filter and pages.** The list used to stop at the 200 newest leads.
- **Converted clicks leave a trace.** When cleanup removes an old click that converted, its language, city, device, referrer and URL parameters are kept for the conversion log and the exports (migration 103). Clicks removed before this version cannot be recovered.

### Fixed

- **The conversion log's CSV holds the whole selected period.** The button saved only the page on screen (50 rows), so a range of days came out as its last day. The file is now written by the server (`action=conversions_export`) with the same filters and sorting; names with commas no longer shift the columns.
- **The CRM's CSV holds every lead of the filters** (`action=crm_leads_export`), not the 200 loaded ones, and is no longer cut off at a `#` in a name. It gained the landing, product, price, geo, IP, the click's data, the LeadForge form's extra fields and the URL parameters.
- **The campaign report is no longer cut at 2,000 rows.** It returns up to 100,000, or what the server's PHP memory holds (about 8,000 at 128 MB), and says when something did not fit. The table draws 1,000 rows at a time; totals and the CSV cover all of them.
- **The click log's CSV has no row limit** (it was 100,000).
- **CSV files open correctly in Excel everywhere:** offers, landings, traffic sources, affiliate networks and backorder domains garbled non-Latin names, and a separator in a column title shifted the report, trends and comparison files.

## [2.6.2] — 2026-12-28

Easier moving from other trackers, and fuller geo data from the free database.

No migrations.

### Added

- **Region and city from Sypex Geo City.** The free database always had them, but only the country was read. They fill in when IP2Location or MaxMind did not, for new clicks.

### Fixed

- **Archives that work in Keitaro are accepted on upload.** A file name with two dots (`photo..jpg`) or a leading slash is no longer refused with "Invalid filename in archive"; only a real `..` folder step is.
- **PHP 5 templates with `$str{0}`** (usually a bundled `SxGeo.php`) are rewritten to `$str[0]` on upload instead of being refused as unparseable.
- **A landing's own `SxGeo.php` no longer collides with the tracker's:** the built-in reader is now `OrbitraSxGeo`.

## [2.6.1] — 2026-12-24

Any URL parameter can be analysed on every analytics screen, without adding it to the campaign.

No migrations.

### Added

- **Any URL parameter in every analytics screen.** A link with `?asdfg=556` is enough: nothing has to be added to the campaign or the source. Parameters found in the clicks of the last 30 days are listed with an example and the number of clicks, and any other name can be typed. They work for grouping and filtering in Reports, as filters in Trends, Compare and Cohort, and as filters and groupings in Insights. In Reports any field or parameter can be pinned as a button of one's own in the *Quick* row.
- **Undeclared parameters are kept for every kind of click.** Until now only campaign links kept them; now also sites with `tracking.js` / `kclient` (read from the page's address) and `click.php`. Names that look like passwords or access tokens are not kept. Older clicks of such sites can be filled in with the traffic source's "recover parameters" action.
- **MCP:** `orbitra_report_params` lists the parameters; `param_<name>` works in reports, trends, compare, cohort and insights.

## [2.6.0] — 2026-12-23

Answers instead of tables in Analytics, for paid and free traffic alike, any currency for the tracker, and a campaign price that works.

Migration 102 runs by itself. **After updating:** open the campaigns marked ⚠ in the list and check the amount on the Finance tab. New clicks of other campaigns with an amount there will start to show spend. Update a local copy of the MCP server too: the remote one needs nothing.

### Added

- **Analytics → Insights: reports that answer a question.** *Overview* puts the main points in plain words. *Stop or scale* separates real losses and real winners from chance, by campaign, offer, ad and other groupings. *Hours and days* is an hour × weekday map. *Funnel* names the step that got worse. *Ad fatigue* finds ads whose CTR or CR fell. *Is it proven?* tells whether the best variant is really better and how many more clicks are needed. *Conversion delay* shows how long conversions take to arrive. *Payback* shows the share of spend returned by day 0, 1, 3, 7, 14, 30, 60 and 90. *Forecast* continues the last 8 weeks for up to 30 days, with a range, a reliability mark and how wrong the same method would have been last week. When data is short the reports say so instead of guessing. Users without access to amounts do not get the money verdicts. Tables export to CSV.
- **Insights for free traffic.** Search, social networks, mailings, app stores or a link on a flyer: choose "Free" and the reports about spend disappear. *Where people come from* shows pages, referring sites and link tags with the change against the previous period, and splits visits into search, AI chats, social, email, other sites and tagged links.
- **Reports say what they lack.** Instead of an empty table: which data is missing, how much there is now, how to set it up and a button to the right page. The same list goes to MCP.
- **Moves between a site's own pages are not visits.** In *Where people come from* they no longer count as visits from "another site"; a conversion on an inner page goes to the source the visitor came from. If such clicks are 5% or more, the reports suggest turning on "one click per visit".
- **Any currency for the tracker.** Settings → General used to offer USD, EUR, RUB and UAH only. Now it is a searchable list of 160+ currencies and USDT / USDC, or your own code (not bitcoin: the tracker keeps two decimals, small payouts would become zero). The rate updates by itself twice a day, with a second source in reserve, and can be replaced by your own. Before a change the panel warns that amounts already recorded are not converted. Yen, won and dong are shown without decimals. Ad platforms get payouts in dollars when the tracker counts in something they do not accept, such as USDT.
- **Creatives in Analytics.** The creative library with spend, revenue and ROI is now also a tab of Analytics (administrators), and Reports can be grouped by *Creative*, with the file's name and preview. The Gallery keeps its tab.
- **MCP and the AI assistant cover all of Analytics.** New read tools: `orbitra_insights`, `orbitra_trends`, `orbitra_analytics_compare`, `orbitra_cohort`, `orbitra_revenue_attribution`. `orbitra_campaign_report` now takes grouping, dates, filters and "all campaigns"; before, it could only return one campaign by country for all time.
- **Ad names and UTM tags are easier to reach in Reports and Trends.** Reports: quick buttons for ad campaign, adset and ad name (the first was labelled "Campaign Name" and read like the Orbitra campaign), a ready-made "Facebook Names (Campaign → AdSet → Ad)" preset, and `utm_source`, `utm_medium`, `utm_campaign`, `utm_content`, `utm_term` in the grouping and filter lists. Trends: the same names and UTM tags can now be used as filters. Works on clicks already recorded with these parameters.

### Changed

- **Settings: tabs on top, as in Analytics.** The side menu stood out of line with the page and took more than half of a phone screen. The content now has the full width.
- **The campaign's price now counts as spend.** The amount on the Finance tab was saved but never used, so spend and ROI stayed empty. Now it is written to every new click (CPC, CPuC, CPM) or when a conversion arrives (CPA, CPS, RevShare). Past clicks do not change. A price in the link wins; "Update costs" replaces it, and a cost import switches it off so nothing is counted twice. **After updating, check the Finance tab** of campaigns with an amount: those where it looks like a payout, or where spend already arrives another way, are held back, marked ⚠ in the list, and ask for a confirmation. The labels are now "What you pay for" and "How much you pay". Migration 102.

### Fixed

- **Reports by referrer: a typed-in visit to a site with the tracker script showed the site itself as the referrer.** Such visits are now Unknown, for clicks already recorded too.

## [2.5.11] — 2026-12-23

Lead notifications that no longer get lost, M1.top details found in reworked landings, and reports by referrer.

No migrations. After updating, check the status marks under your chat in the Telegram notifications: saved filters are kept.

### Added

- **Reports: group and filter by referrer.** Two new dimensions, "Referrer domain" (the site) and "Referrer" (the page on it), plus a ready-made "Referrers (Domain → Page)" preset. They work on clicks already recorded. `www.` and the query string are dropped so one page is one row; clicks without a referrer are shown as Unknown.
- **LeadForge finds the M1.top details in reworked landings and shows them before the build.** The webmaster ID, API key and product ID used to be read only from the original export's `index.html`; a landing already reworked for your own server failed with "missing" after the build. Analyze now looks through all HTML, PHP and JS files, and each M1 bundle card shows what was found and in which file, what is missing, and a field to type any value. If several different values are found, or the file does not mention M1, nothing is used until you pick one: a wrong product ID would send leads to another offer. The product ID is now set per bundle instead of once for the whole batch, and the API key is shown masked. If the landing keeps its own code that sends to M1 in a separate file, the card and the build log warn about possible double orders.

### Fixed

- **Notifications for leads that come through LeadForge or the CRM intake.** A LeadForge landing with CRM on (and `/crm-ingest`) wrote the conversion straight to the database without telling anyone, and the network postback that followed with the same status was taken for a repeat. Such a lead appeared in the statistics but never in Telegram, channel alerts or panel push. It is now announced within about a minute; the buyer does not wait for it. QA leads and leads entered by hand in the panel stay silent.
- **A conversion alert is no longer lost when Telegram does not answer.** The bot tried once and dropped the message on a timeout, a rate limit or a Telegram outage. It now retries with growing pauses for up to a day (rarely this can repeat a message). A campaign name that breaks Telegram's formatting is sent as plain text instead of being rejected.
- **Telegram notifications: switching one status off no longer silences the others.** With every status arriving, none of the status buttons was marked, and the first tap turned the filter into "only this one": tapping Trash to switch it off left the chat with nothing but trash, so new leads stopped arriving. Now a checkmark means the status arrives, all are marked by default, and a tap switches just that one off or on, both in the panel and in the bot's /notify. Saved filters are kept as they are: if a chat stopped getting leads, check its marks.
- **LeadForge: a failed build says why on the bundle card.** The card showed a bare code such as `m1_params_missing`, and the explanation (which M1 fields are missing and what to do) was only in the build log. A failed bundle also keeps its checkbox.
- **LeadForge: another network's API key is no longer sent to M1.** In Auto mode a batch with landings of different networks used the key from the settings for every bundle, so an M1 landing could be built with, for example, a Dr.Cash key.

## [2.5.10] — 2026-12-22

Click cost from the traffic source in the reports, working affiliate network macros, reliable archive download, and fewer duplicate clicks on script-connected landings.

No migrations.

### Fixed

- **The duplicate-click window now covers the Click API.** Settings → System → "Duplicate-click window" worked for campaign links and `click.php`, but not for landings connected through `tracking.js`, `kclient.js` or `kclient.php`: every reload or double tap there wrote another click. A repeat from the same IP and browser within the window (2 seconds by default, up to 10) now returns the first click's subid and adds no row. A request with a new ad marker (another `fbclid`, `gclid`, `utm_*`, `sub_id_N`) is always its own click, and server-side integrations that do not forward the visitor's real IP are left as they were, so different people are never merged. `0` still records every request.
- **`kclient.php`: Facebook's page preloading is no longer counted as a click.** Facebook's app can download a landing before the visitor opens it and marks that request `X-Purpose: preview`. Campaign links already skipped such requests, but `kclient.php` did not pass the mark to the tracker, so the preload and the real open could show up as two clicks with the same `fbclid`. The preload is now marked `no-store` and not counted, and it does not replace the visitor's saved click. Re-download `kclient.php` to your landing after updating the tracker; old copies keep working as before.
- **The click cost sent by the traffic source now reaches the reports.** `cost=0.11` in a campaign link was visible in the click log but never written to the click's cost, so Cost, Profit and ROI stayed at zero in reports, analytics and on the dashboard. It is now recorded for campaign links, `click.php` and the Click API. The value is read in the tracker's currency; an unreplaced `{cost}`, a negative value or one above 10,000 is ignored. Spend imported from an ad account or entered by hand still replaces it. Clicks recorded before the update are not recalculated.
- **Affiliate network parameters: `{creative}`, `{ad_campaign}`, `{user_agent}` and `{device}` now carry a value.** The editor listed these macros, but they reached the offer URL empty: the click stores the ids as `creative_id` and `ad_campaign_id`, and the User-Agent and detected device were never passed in. Both spellings of the id macros work now, and the editor lists `{creative_id}` and `{ad_campaign_id}`. A `device` the traffic source sent still wins over the detected one.
- **"Download archive" starts at once and only once.** The panel used to collect the whole ZIP in the page's memory with nothing on screen, and every extra click started another download, so several archives landed together later. The browser now downloads the file itself, with its own progress, and repeated clicks within a few seconds are ignored. Applies to local landings and offers.

## [2.5.9] — 2026-12-22

Keitaro-compatible `exit=1` for backfix and exit pages, `sub_id_N` on conversions, and TikTok / ByteDance moderation detection in the cloaker.

No migrations.

### Added

- **Backfix and exit pages: `exit=1` like in Keitaro.** A repeat visit of a visitor who is already counted — your own backfix that sends the Back button to a campaign link, an exit-intent redirect, a second offer in the same funnel — no longer counts as a new click when the URL carries `exit=1`. The campaign link (`/alias?exit=1`) and `click.php` route the visit as usual but reuse the visitor's original click from the tracker cookie and write no clicks row, so the traffic source keeps one click per visitor and a lead made after the backfix lands on the original click. On a site with `kclient.php` or `kclient.js`, `?exit=1` on the page restores the previous click (session or `orbitra_subid` cookie) instead of sending a new one. A visitor with no known click is counted normally, so a conversion never loses its click. `sub_id_N` on the same URL (`?exit=1&sub_id_10=backfix_lp2`) tags the original click (GitHub discussion #31).
- **`sub_id_N` on a conversion updates the click.** A postback or pixel conversion with `sub_id_1`…`sub_id_30` writes those values onto the click before the conversion is recorded, so a report grouped by that sub_id shows which page the lead came from — without a second click. `getConversionUrl()` in `kclient.php` takes a third argument for it: `getConversionUrl('lead', 0, array('sub_id_10' => 'backfix_lp2'))`. Empty values never erase what the traffic source sent, and an unresolved network macro (`{sub2}`, `[sub2]`, `%sub2%`) is ignored.
- **Cloaking: TikTok / ByteDance moderation detection (opt-in).** Until now the cloaker had dedicated handling for Meta and Telegram reviewers but nothing for TikTok — the only ByteDance signal was the `Bytespider` User-Agent, so a TikTok ad reviewer with an ordinary browser went straight to the offer. TikTok publishes neither reviewer IPs nor a reviewer User-Agent, so the detector now recognises ByteDance's own networks: by ASN (AS396986 Bytedance Inc., AS138699 TikTok Pte. Ltd., AS11983 TikTok U.S. Data Security, AS150436 BytePlus, AS137718 Volcano Engine, plus the currently silent AS137775 — each checked against bgp.he.net, PeeringDB and ipinfo; the sources are in `core/data/asn_blocklist.json`) and by the prefixes those ASNs announce (downloaded daily with the other IP feeds into `var/ipranges/bytedance_ranges.txt`, so it also works on installs without GeoLite2-ASN). A hit writes `tiktok_review_asn` / `tiktok_review_range` into the click log — one signal even when both match. Like a Meta range hit it is a soft signal by default (nothing changes on medium and low for existing installs); tick **Settings → Bots → "Count a ByteDance / TikTok network hit as a sure bot signal"** (settings key `bot_tiktok_review_hard_signal`, off by default, admin-only) and a hit sends the visitor to the safe page at any sensitivity. `TikTokSpider`, TikTok's link-preview crawler, joins `Bytespider` in the crawler User-Agent list. Real TikTok users are not affected: the in-app browser (`musical_ly`, `BytedanceWebview`) reaches you from the visitor's mobile carrier, and a TikTok User-Agent alone never produces the signal. A moderator on a home/mobile connection or a third-party VPN has no ByteDance network to detect. `CloakDetector::detect()` also accepts a `tiktok_review_hard_signal` config override. New test: `tests/cloak_tiktok_review_test.php`.

### Changed

- **Telegram notifications: clearer per-chat status chips.** A selected status chip now shows a checkmark, and under the chips the panel spells out what the chat gets: "Now arriving: Lead / hold" or "Now arriving: every status". The highlight color follows the theme, and with a red theme a selected chip was easy to read as "off" — a chat filtered to "Lead / hold" only looked like it had stopped getting notifications while the test message still went through.

## [2.5.8] — 2026-12-21

Recommended affiliate programs on the Affiliate networks page and more ways to support the project.

No migrations.

### Added

- **Affiliate networks: recommended programs.** The top of the "Affiliate networks" page has a block of four recommended affiliate programs — MapGroup (iGaming, magic link), Travelpayouts (travel: hotels, eSIM, car rental, tours), Advertise.net (betting, gambling, finance, dating, e-commerce, games) and PIN-UP Partners (betting and iGaming). Each card has a logo, a vertical tag, a short description in all 9 languages and opens in a new tab (`rel="sponsored"`). The block says plainly that these are affiliate links that support Orbitra. It can be collapsed to one line with the "Collapse" button, and the choice is remembered in the browser (`RecommendedAffiliatePrograms.jsx`).
- **Support page: GitHub Sponsors, Wise and PayPal.** Next to the USDT address the "Support" page now has a "More ways to support" card with links to GitHub Sponsors, Wise and PayPal. The same links are in `.github/FUNDING.yml`, which shows the "Sponsor" button on the GitHub repository page.

## [2.5.7] — 2026-12-20

Layout fix for the built-in page template picker cards.

No migrations.

### Fixed

- **Template picker 2×2 grid and button wrapping.** Changed the template cards grid in `PageTemplatePicker` from 3 columns on wide screens (`xl:grid-cols-3`) to 2×2 (`sm:grid-cols-2`) and allowed the action row to wrap (`flex-wrap`), preventing the "Use" button from clipping on localized labels (e.g. Russian "Предпросмотр" + "Использовать").

## [2.5.6] — 2026-12-20

Eight ready-made landing and offer page templates with an interactive preview picker, time-limited and ad-scoped "keep for visitor" stream binding, and wider top navbar link spacing.

No migrations.

### Added

- **Page templates v2: 8 photo-backed templates (21 pages) and preview picker.** Four single-page landings (`dating-quiz`, `ecom-best-sellers`, `giveaway-game`, `insurance-quiz`) and four multi-page offers (`dating-signup`, `ecom-storefront`, `giveaway-claim`, `insurance-quotes`) replace the old placeholder set (`_legacy` removed). The Landing and Offer editors feature a new template picker with 21 preview screenshots, a live Desktop/Mobile iframe preview with page switching, and tooltips on `{offer}` CTAs (`api.php` `page_template_list`, `page_template_preview`, `page_template_apply`; `core/PageTemplates.php`).
- **Streams: a time limit on "keep for visitor".** The stream's repeat-visit choice "Keep for the visitor" has a new field, "Keep for (hours)". Left empty, nothing changes: the visitor gets the same landing and offer as long as the cookie lives. With a limit — 24 in the common case — a visitor who comes back within that many hours of their latest visit sees the same landing and offer as last time; after it they get one of the stream they have not been shown yet (once they have seen them all, the one seen longest ago), and that becomes the new binding with the time starting again. A visitor who returns right after the first click keeps seeing the same landing; one who comes back from another ad a day later gets a different one. The limit also applies to the stream binding of a weight split: past it the split rolls again. Bindings made before the limit was set are not held once the stream gets one.
- **Streams: the ad in "keep for visitor".** The same block has an "Ad parameter" field: the name of the click parameter that tells one ad from another (`creative`, `sub_id_2`, `utm_content`…). A visitor who arrives with another value of it is not held by the binding made for the previous ad and gets a landing and offer they have not been shown yet — also within the time limit above. Back to the first ad, they are not given its old landing either. A click without the parameter (a landing's offer link, a reload) keeps the binding. Empty: the ad does not matter. No migrations.

### Changed

- **Top navigation spacing on ultrawide displays.** Raised the full-mode link gap cap in `Navbar` from `28px` to `160px` so extra horizontal space distributes between the navigation links instead of leaving wide empty margins on the sides.

## [2.5.5] — 2026-12-19

The theme follows the system's light or dark setting, every click keeps the full incoming URL, and the fixes for the 2.5.4 version display and the server setup 404.

No migrations.

### Added

- **Auto light/dark theme.** Settings → Branding has a new Auto / Light / Dark switch, set to Auto by default. In Auto, the chosen theme's light or dark half follows the system setting (macOS, Windows, iOS, Android), and it switches live when the system does. Light and Dark pin a half. The navbar sun/moon button is a manual pick and turns Auto off. Picking a theme card of the half that the system doesn't use also switches to manual. A custom theme has no halves and is never changed. The page loads in the right half from the first frame.
- **Incoming URL on every click.** A click now keeps the full address the visitor opened on the tracker: host, path and query (`request_url` in the click's parameters). Click details show it as "Incoming URL". The Domain field holds only the host, and a domain whose campaign catches every path (catch_404) sends each unique path to one campaign, so that path used to be lost. `{request_url}` also works as a macro in offer URLs. A visitor's own `?request_url=` never overrides it. Clicks recorded before this change have no value.

### Fixed

- **Current version showed 0.9.2.9 after updating to 2.5.4.** The 2.5.4 release shipped `version.php` empty, so `ORBITRA_VERSION` was undefined and the panel, `ping`, the Telegram bot and the server-setup command all fell back to the hardcoded `0.9.2.9` (the setup command then pointed at a tag `v0.9.2.9`). `version.php` is back at 2.5.4, and `tests/version_sync_test.php` now fails with a clear message when the file defines no version.
- **Server setup command 404** (#30): the panel's one-time `server_setup.sh` command pointed at the release tag, and some releases (2.5.2 among them) were published without one, so the download failed. The command now falls back to `main` when the tag is missing, and `cli/server_setup.sh` fetches its companion files (`orbitra-install-nginx-conf`, nginx limits, swap) from `main` when `ORBITRA_REF` is a missing tag or not set — a script downloaded by hand no longer stops with "cannot find cli/orbitra-install-nginx-conf".

## [2.5.4] — 2026-12-19

Orbitra installs with Docker: one container with everything the installer puts on a server, published to GitHub Container Registry.

No migrations. Nothing changes for servers installed with `install.sh`.

### Added

- **Docker image** `ghcr.io/fenjo26/orbitra` (linux/amd64 and linux/arm64): nginx, PHP-FPM 8.4, cron with the same background workers as `install.sh`, Certbot and the SSL / nginx helpers from `cli/server_setup.sh`, under supervisord. `docker-compose.yml` runs it with host networking (real visitor IPs) and a `/data` volume for the database, landings, offers, uploads, geo databases, logs and Let's Encrypt certificates. On start the container wires the volume in, runs the schema migrations, generates a private postback key on the first start, fetches the Sypex Geo database in the background and writes the nginx config for the parked domains; parking a domain in the panel reloads nginx and issues the certificate as on a bare server. Update with `docker compose pull && docker compose up -d`; the panel's Update button explains this instead of pulling into the container. Tags: `latest` and the version on releases, `main` on every push. See [Deployment → Docker](docs/deployment.md#docker-all-in-one-container).
- `cli/server_setup.sh`: `ORBITRA_SKIP_SWAP=1` skips the swap step (used by the image build: swap is the host's).

## [2.5.3] — 2026-12-19

A returning visitor can be kept on the landing and offer they already saw, LeadForge speaks M1.top, and the Telegram bot's conversion alerts can be limited to some statuses per chat.

Migration 101: `telegram_bot_chats.notify_statuses` (empty = every status, as before).

### Added

- **Streams: keep for visitor.** The stream's repeat-visit choice is now one of three: pick anew every time, unseen first (2.5.0), or keep for the visitor. Kept, a visitor who comes back — or just reloads the page — gets the same landing and offer of that stream as long as they are still enabled and under their cap; otherwise the weights pick a new one and that becomes the binding. When the campaign splits traffic between streams by weight, the visitor also stays in their stream. Cookie `orbitra_stick` on the tracking domain, per stream, 30 days. Not applied to the Click API (`kclient.php`) path.
- **LeadForge: M1.top adapter.** An M1 landing export is detected; webmaster ID, API key, product, landing_id, prokl_id, ldlId, langCode and landType are read from its `index.html` (the panel's fields, including the new optional Webmaster ID, override them). M1's client-side order scripts — the API key in plain text and a second send path — are removed, forms post to `order.php`, and an order counts as accepted only on `{"result":"ok"}`; a refusal (`error_type`) or an unreadable reply fails honestly without retry. The key never reaches the page or the CRM snapshot.
- **Telegram bot: status filter per chat.** Sale / approve, deposit, registration, lead / hold, rejected, trash — set on the Notifications page next to each chat or with the buttons `/notify` now shows in the bot. "Lead / hold" alone means new leads only, no status changes.

### Changed

- **Affiliate network preset M1.top** (was M1-shop.ru): `subid={s}`, the payout's own `{currency}` instead of a fixed RUB, `declined` → rejected, `trash` → trash.
- **"Sale / approve".** The sale group is labelled so in the Telegram rules, the per-chat filter, the bot and the panel push filter, which now shows names instead of bare keys.
- **LeadForge forms: one order per tap.** A second submit while the first is on its way no longer sends the network a duplicate lead.

### Fixed

- **Postback: `approve`, `reject`, `decline`, `cancel`** were recorded as `custom` — no revenue, and dropped by status-filtered Telegram rules — though reports already counted them as sale / rejected. They now map to sale and rejected.
- **Panel push: status filter.** It compared the raw status with the group keys, so "hold" never matched a `lead` and "sale" never an `approved`.
- **Postback currency in lowercase** (`usd` on a USD tracker) is stored as `USD`.

## [2.5.2] — 2026-12-18

Statistics cleanup gets two narrower tools: one campaign's statistics for a chosen recent period, and hand-picked conversions. A new partner, Gooproxy, joins the partners block.

No migrations.

### Added

- **Statistics cleanup: one campaign.** Settings → Statistics cleanup can now wipe a single campaign: its clicks of the last hour, 24 hours, 7 days or all time together with their conversions and that campaign's hourly report totals — for a test run sent through a live campaign straight from the ad cabinet. A conversion belongs to the window by its click's time, so a late conversion (rebill) of an older, real click stays. Other campaigns and the freeze watermark are not touched. Admin only, with a confirmation; new action `cleanup_campaign_stats`.
- **Statistics cleanup: individual conversions.** The same screen lists conversions newest first (filter by campaign, search by Click ID / TID / IP); tick any of them and delete. The delete trigger takes each one out of its frozen report bucket, the click stays and its `is_conversion` / revenue are recalculated from the conversions left. Admin only; every deleted row (id, click, campaign, status, payout) is written to the audit log. New action `cleanup_delete_conversions`.
- **Partners: Gooproxy.** Premium proxies from $0.35/GB with free test traffic for new users, in Support → partners (all 9 languages).

## [2.5.1] — 2026-12-17

Dashboard settings: blocks and columns are put in order by dragging, an odd top 10 table no longer leaves a gap beside it, and the link-monitoring strip says when it is off. The Update page reads as a report, and the PHP security advisory moved to the system log.

No migrations. Saved dashboard settings keep the order the dashboard showed until now.

### Changed

- **Dashboard settings: drag to order.** Data blocks, the top 10 table columns and the Recent clicks columns are now set by ticking and dragging by the ⋮⋮ grip (mouse or finger; the arrow keys on a focused grip move it too). Ticked items come first, numbered in order. Before, the order of the Recent clicks columns was the order the boxes had been ticked in, so swapping two meant unticking and re-ticking everything; the top 10 columns and the blocks could not be reordered at all.
- **No hole next to an odd table.** The dashboard's top 10 blocks follow the order set in the settings, two to a row; with an odd number, the last one takes the whole row (one block fills the width, three are two plus one). Saved settings keep the order the dashboard showed until now.

### Fixed

- **"Link monitoring" in the dashboard settings seemed to do nothing.** It is a strip under the metric cards, not a table, and it rendered nothing while the monitoring was off or nothing had been checked yet. It now has its own box below the blocks ("Link monitoring summary") and, when off or empty, says so; a click opens Notifications → Checks.
- **The Update page dumped the updater's whole answer as one paragraph.** The PHP advisory, git's file list and composer's chatter ran together into a wall of text. The report now reads as: each warning in its own yellow block with the commands as code on separate lines, the updater's own notes as a list (database backup, nginx, queue worker, geo database), and the raw git / composer output folded under "Technical log". The server joins the output with newlines and words the PHP advisory as a short paragraph with the commands on lines of their own; reports from older servers are read too.
- **The PHP security advisory no longer lands in the update report.** It was a paragraph of commands inside the "Update finished" box. It now only goes to the system log, and not at all when the distribution's PHP package already carries the fix as a backport (Ubuntu and Debian keep the old version number, 8.5.4 stays 8.5.4; the panel finds the CVE in the package changelog under `/usr/share/doc`).

## [2.5.0] — 2026-12-17

The browser pixel and Orbitra Pixel for landings outside the tracker, "Unseen first" rotation and Double Meta Refresh; the offer conversion cap now works, analytics with period comparison no longer times out on big databases, the traffic log always says where a click went, and Settings → Statistics cleanup actually deletes.

Migration 99 runs on update. The update rewrites the nginx config (local offer HTML pages now go through the tracker); if that step fails, finish it with `sudo php /var/www/orbitra/cli/nginx_sync.php`. The panel reloads onto the new build by itself.

### Added

- **Orbitra Pixel** (Integrations → Tracking & Sites): one snippet for landings outside Orbitra — counts the click, puts the campaign's Facebook / TikTok pixels on the page, and on the thank-you page (`orbitra_conversion = 'lead'`) counts the lead on the landing's click, in the tracker and in the pixels, without duplicates on reload. Built-in installation check.
- **Browser pixel** in the Pixel Vault: a Meta / TikTok profile can be a plain browser pixel (the CAPI token is optional); the tracker puts it on every page it serves for the campaign — PageView, Lead on form submit and on thank-you pages, with the CAPI event id so leads count once. A pixel id in the ad link (`?pixel=`, `?tt_pixel=`) is added too.
- **Unseen first** rotation in streams: a returning visitor gets a landing / offer they have not seen yet.
- **Double Meta Refresh** redirect type (no referrer reaches the offer); Keitaro double-meta streams import as is.
- **Lead detection for custom forms**: `data-orbitra-lead="manual"` on a form turns off Lead-on-submit; the page calls `window.OrbitraPixelLead()` on success. Thank-you pages recognised by name (`thanks`, `thank-you`, `spasibo`, `success`… as `.php` / `.html`), and a local offer's HTML pages now go through the tracker (nginx / .htaccess route) instead of being served as plain files.
- **Server-Timing** header on clicks: `app;dur=<ms>` — the tracker's own time, without the network.

### Fixed

- **Offer conversion cap and alternative offer** were saved but never applied; now a capped offer leaves the rotation or hands its share to the alternative offer (index.php, click.php, Click API). Migration 99.
- **The date-range panel opened cut off or out of reach.** The panel was drawn inside the card it sits in, and the card clips at its own edge: in Reports, as soon as the toolbar wrapped one row lower (the "By campaigns" grouping adds a quick-filter chip), the timezone and Apply ended up under the bottom of the card. On a phone the bottom sheet could land behind the table and take no taps. The panel is now drawn above the page: on desktop it opens under the trigger, or above it when the trigger sits low, never leaves the viewport and scrolls inside with the timezone and Apply pinned; on a phone it is a bottom sheet over a dimmed page.
- **Analytics with period comparison on a large database** could outrun PHP's time limit, and the panel then showed "no data for the period" over an empty 500. The request read the clicks of both ranges three times over and materialised every conversion ever recorded on each pass. The paced totals now come from the same pass as the rows, per-click revenue is one indexed lookup per click instead of the whole history, and the two actions raise PHP's time limit for the case that is still slow. On a 1.2M-click database the compared request went from 2.85 s to 1.33 s. When the request still fails, Trends says so ("Failed to load the data (HTTP 500)…") instead of showing an empty period.
- The campaign Tracking tab's thank-you example reported the lead before the click registered (and on a new click, with a random tid per reload); it now uses the thank-you mode.
- **The panel kept running the previous build after an in-panel update.** The tab was never reloaded, and the service worker answered its old chunks from cache, so an update without a version bump looked as if it had not landed (the Pixel Vault went on without the browser-pixel switch). The panel now reloads onto the new build itself and keeps the update's output on the Update page; that page also shows the installed commit.
- **"Direction" was empty for a click whose place has no URL.** An offer whose page the tracker itself serves (an uploaded archive, a LeadForge page), an offer or landing deleted after the click, a click that recorded only its stream, a pixel impression on an outside site — all read "-" in the traffic log, in Recent clicks and on the click card, exactly where the reader looks for where the visitor went. The API now sends the name of the place with its kind (`core/ClickDestination.php`: `destination.name`, `id`, `local`, `missing`). The panel shows the offer's or landing's name, marks a deleted one, signs a click that recorded only its stream with the stream ("Stream: Main"), answers "No redirect" for a pixel impression — and says when an offer has no URL at all, since then the visitor had nowhere to go. In Recent clicks on the dashboard, Direction now leads with the name of the offer or landing above the link, so the block reads without hovering; the traffic log keeps the link and carries the name in the tooltip.

- **Settings → Statistics cleanup did nothing.** The screen was a mock-up: the period select held no state, the three buttons had no handlers, and there was no server action behind them. They now call the new admin-only `cleanup_stats` action (`core/stats_cleanup.php`) after a confirmation and report how many clicks and conversions were removed. Clearing clicks also removes the hourly rollups of the same hours (reports read frozen hours from the rollups, so deleting raw clicks alone would have left them in the reports) and lifts the freeze watermark so those hours are never re-folded; clearing conversions relies on the existing delete trigger to take them out of the rollups. Deletes run in chunks so the tracker keeps writing clicks; clearing clicks is refused while the conversions-table rebuild (migration 86) is still running.

## [2.4.7] — 2026-12-16

A network no longer re-sends a postback for an unknown click for hours; campaigns can be viewed as a table on a phone.

### Fixed

- **A network re-sending a postback for an unknown click, for hours.** A postback whose click this tracker does not have was answered `404`; many networks take anything but 2xx as a failed delivery and retry, some for hours, and each retry landed in the postback log and the Telegram alerts again. It is now answered `200` with `Rejected: Click ID not found in database.`: still nothing is recorded and the log still shows it as rejected, but there is nothing left to retry. A click that may still be on its way (the spool) keeps its `503` / parked answer.
- **The lost-postback alert repeated itself.** It was limited to one message a minute per reason, so a retried postback came back every minute. Each unknown click id is now announced once a day; a burst of different ones is still one message a minute.

### Added

- **Campaigns on a phone: cards or table.** A "Cards / Table" switch above the campaign list (phones and narrow windows only, remembered per device). Table shows the desktop table with horizontal scrolling; the pause switch and the campaign name stay pinned on the left, so a badly converting campaign can be spotted and paused without scrolling a card feed. Cards remain the default.

## [2.4.6] — 2026-12-16

The panel opens faster on a full reload (F5, a new tab, the PWA from the home screen).

### Changed

- **The panel loads only what it shows.** Its script used to be a single 6.2 MB file: all nine interface languages (400–560 KB each) and every section of the panel, downloaded and parsed before the first screen appeared. The start bundle now holds the dashboard, the libraries it needs and English (the fallback for any missing key); the language you use arrives as its own file before the first render, so the panel never flashes English; every other section (Campaigns, Offers, Landings, Domains, Settings, the campaign editor, the AI assistant, …) is fetched the first time it is opened. A full reload now transfers about 1.7 MB instead of 6.2 MB — roughly 0.5 MB compressed instead of 1.8 MB.
- **Libraries are a chunk of their own** (React, Chart.js, axios): a release that changes only the panel's code no longer makes browsers download them again.

### Fixed

- **Scripts, styles and API answers were sent uncompressed.** install.sh's first nginx config had compression, but the config the panel generates (on every domain save, SSL issue and update) did not, and Debian's stock nginx.conf compresses HTML only. The generated vhost now turns on gzip for text, scripts, JSON and SVG.
- **Hashed build files are cached for a year.** `/frontend/dist/assets/` is served with `Cache-Control: public, max-age=31536000, immutable`; the file names change with every build, so a release is still picked up on the next reload. A missing chunk now answers 404 instead of the panel's HTML.
- **The service worker re-downloaded the whole bundle on every reload.** Build files were served stale-while-revalidate: the cached copy came first, and a background fetch of the same multi-megabyte file followed each time, competing with the panel's own data requests. Hashed files are now cache-first, with no network request at all once cached. Its cache (renamed, the old one is dropped) keeps the newest 80 files; before, every release added a full bundle to the browser's storage and nothing was ever removed.
- **A panel left open across an update** reloads itself once if a section it opens belongs to the removed build, instead of showing an empty page.

### Upgrading

No migration. The update rewrites the nginx config through the same path as before and reloads nginx; if that step fails on your server, everything keeps working on the old config — finish it with `sudo php /var/www/orbitra/cli/nginx_sync.php`. After the update, reload the panel once.

## [2.4.5] — 2026-12-14

The landing's offer button works with "After the click" when the click has no row.

### Fixed

- **"Landing transition failed: no offer attached to this stream" with offer selection "After the click".** The offer for such a stream is chosen on the landing → offer transition (`/?_lp=1`), and the stream was read only from the click's row in the database. A click without a row broke the transition: the campaign **test link**, a stream with **"Collect clicks" off**, statistics switched off, or a click still waiting in the spool. The same setup on "Before the click" worked, because its offer is remembered in a cookie. The landing view now leaves the stream in a signed cookie bound to the click (it cannot be edited or moved to another click), and the transition picks the offer from it when the row is missing — for a plain `/?_lp=1` button and for the signed test hop alike.
- **A stale offer from an earlier visit could win** on such a click: a browser that had been through a "Before the click" stream kept its `orbitra_offer` cookie. A deferred landing view now clears it.

### Upgrading

No migration, no change to landing code. Reported by a user — thank you.

## [2.4.4] — 2026-12-14

Every parameter of the link stays on the click, old clicks can be filled in, and logs find a click by its ID.

### Fixed

- **A parameter added to the traffic source later was lost for every earlier click.** Only the standard parameters and those declared on the source at the moment of the click were kept, so a value the CRM received (`creo=t3` in the link) was missing in the tracker, and reports showed Unknown. A visitor's link now keeps all of its parameters under their own names (up to 30 extra, letters/digits/`_`/`-`; the tracker's own service keys are left out).
- **`{creo}` in the offer URL resolved empty** when the source maps `creo` to an alias (`Creative`): the click kept the alias only. A source parameter is now kept under both names, so `{creo}` and `{Creative}` both work, and the click log and reports find it either way.

### Added

- **Traffic source → Parameters → "Fill in past clicks"**: reads the source's parameters for clicks recorded before, from the link each click saved (`landing_page_url`, present on clicks that went through the Meta capture). Values a click already has are never changed; running it twice changes nothing. Works in windows of 5,000 clicks, so a big database is fine.
- **Logs → Traffic: search by click ID.** Paste the subid a lead carries in the CRM — the date range is ignored for it, and the click card opens straight away.

### Upgrading

No migration. Clicks recorded from now on keep all link parameters; for earlier ones use "Fill in past clicks".

## [2.4.3] — 2026-12-14

Reports group by a traffic source's own parameters.

### Fixed

- **Grouping by a URL parameter showed only Unknown** for a parameter declared on the traffic source. The click stores such a value under the source's **alias** (`creo` → `Creative`), and the click log shows it under that name, but the report read the URL name and found nothing. Grouping and filters by `param_*` now read the URL name, every alias a traffic source gives it, and the alias in any letter case — `creo`, `Creative` and `creative` all give the same rows.

### Changed

- **Reports → Group by → "+ URL Param"**: an input with the parameter names recent clicks actually carry (with click counts) instead of a browser prompt. The column header shows the parameter (`creo`), not `param_creo`.
- **Traffic source → Parameters**: a value without `{…}` gets a note that the source will send it as plain text — the same in every click (a common slip: `creative_name_or_id` instead of `{{ad.name}}`). A line under the list explains that clicks store the value under the alias.

### Upgrading

No migration.

## [2.4.2] — 2026-12-13

12-hour clock and a maintenance script for big databases.

### Added

- **12-hour clock (AM/PM)**: Profile -> **Time format**, 24-hour (default, unchanged) or 12-hour. Per user. Applies to the dashboard (recent clicks, last update, hourly chart), the click log and click details, conversions, campaign reports by hour, trends, the change log, rules, system status and session recordings.
- **`cli/db_maintenance.php`** for a database that has grown:
  - `sudo php cli/db_maintenance.php` — size, real data vs empty space, free disk, crons, statistics folding, report indexes, and the commands to run next;
  - `fix [--retention=DAYS]` — adds missing `click_spool_cron` / `cleanup_cron` lines and optionally sets raw click retention;
  - `backup [--dir=PATH]` — a compact, consistent copy (`VACUUM INTO`) while the tracker keeps working;
  - `compact` — shrinks the file: stops cron and PHP-FPM for a few minutes, writes and checks a compacted copy in incremental auto-vacuum mode, swaps it in and keeps the original. Needs free space for the real data only, not 2.2× the file.

### Upgrading

One migration (98): `users.time_format`, `24h` for everyone.

## [2.4.1] — 2026-12-13

Faster dashboard on big databases.

### Fixed

- **Offers and Landings lists on big databases**: installs created by the panel had no index on `clicks.offer_id` / `clicks.landing_id`, so SQLite built a temporary index over the whole clicks table on every request — on a multi-gigabyte database the dashboard's Offers block timed out. New indexes `clicks(offer_id, created_at)` and `clicks(landing_id, created_at)`.
- **Dashboard requests no longer pile up**: a refresh tick is skipped while the previous round is still running; changing filters cancels the old round, and only the newest round updates the screen.
- **Duplicate postback queue cron**: the update added a second `postback_queue_cron.php` line next to the one `install.sh` schedules. An existing line now counts, and the duplicate is removed.

### Upgrading

One migration (97). It only sets a flag: the indexes are built by `cli/click_spool_cron.php`, one per minute, outside web requests. On a big clicks table each build takes minutes and blocks writes — clicks wait in the spool and are written right after. Needs free disk space of about a third of the database; with less, the build waits and retries every hour.

## [2.4.0] — 2026-12-11

MCP keys limited to a list of tools, a journal of every change made through MCP, and a per-key rate limit.

### Added

- **MCP keys limited to a list of tools**: in the API keys dialog, **Key with tool limits** creates a read or write key with ticked MCP tools. The key sees only those tools in `tools/list` (the rest answer `Unknown tool`) and works only through `mcp.php` — `api.php` and `admin_api.php` refuse it, so the list cannot be sidestepped through the REST API. Tools that delete data are marked red.
- **MCP write journal** (`mcp_write_log`): every MCP call that can change data is recorded with its key, tool and arguments before it runs, and finished as `ok` / `error`. If the record cannot be written, the change is not made. Password/token-looking arguments are masked. The latest entries show in the API keys dialog.
- **Per-key rate limit on `mcp.php`**: 120 tool calls a minute per key, each key with its own budget.

### Changed

- `tools/list` on `mcp.php` lists only what the key may call: read keys no longer see write tools. Tools now carry `readOnlyHint` / `destructiveHint` annotations.

### Upgrading

One migration (96): `user_api_keys.allowed_tools` and the `mcp_write_log` table. Existing keys are unchanged.

## [2.3.2] — 2026-12-11

The campaign report opens on today.

### Changed

- **Campaign report opens on today**: the report overlay started on the last 7 days, so checking today's numbers meant re-picking the period on every open. It now opens on today, also when opened from the campaign editor's Reports menu (a period picked earlier in the session no longer lingers there). Saved period presets live in Analytics.

## [2.3.1] — 2026-12-10

Fixes: the white page on iPhone Chrome, the click direction of direct-URL streams and the clipped List / Flow toggle.

### Fixed

- **White page on iPhone when switching sections**: `index.html` declared `lang="en"` over the localized UI, so Chrome offered — and on iOS auto-applied — "translate from English". Page translation swaps React's text nodes, and the next section switch threw `NotFoundError` and unmounted the panel. The panel now opts out of translation (`translate="no"`, `<meta name="google" content="notranslate">`), `<html lang>` follows the UI language, and `removeChild` / `insertBefore` tolerate nodes moved by a translation forced from the browser menu.
- **Click log direction for direct-URL redirect streams**: a stream that sends to a URL of its own (Direct URL mode, or an offer entry carrying a URL) puts no `offer_id` on the click, so the Direction column and the click card showed "-". It now resolves the stream's URL with the same macros as an offer; several rotating URLs are not guessed.
- **Streams header List / Flow toggle** was squeezed away by the period select next to it; it no longer shrinks and matches the select's look.

## [2.3.0] — 2026-12-10

Google Ads conversion upload and a working Google Ads cost import, VirusTotal domain reputation for link checks, 403 / 500 / 503 stream actions and a stream flow diagram.

### Added

- **Google Ads conversion upload** (offline click conversions): a campaign's Google Ads pixel can point at a Google Ads cost connection and map tracker statuses to "Import from clicks" conversion actions. Each postback is uploaded by the click's `gclid` / `gbraid` / `wbraid` through the S2S retry queue, with payout, currency and `orderId` = event ID (repeat postbacks never duplicate). The queue stores a connection reference (`auth_ref`), not a token; the worker mints the access token at send time. `CLICK_NOT_FOUND` is retried for a day, `CLICK_CONVERSION_ALREADY_EXISTS` counts as delivered, other errors are final with the Google error code in the S2S logs. **Check setup** runs a `validateOnly` upload. Strings in all nine locales. Migration 94 adds `campaign_pixels.connection_id` and `s2s_postbacks_log.auth_ref`.

- **VirusTotal domain reputation** for link checks: once a day the domains of the checked links — each link's own domain and the domain its redirect chain ends on — are looked up with the owner's VirusTotal key. A domain flagged by at least N engines (default 2) is marked in the list of checks, listed under *Flagged domains* and announced in the Link Monitoring Telegram chats (and again when it is clean). Only domain reports are read, never a submitted URL. Respects the free key's 4/min and a configurable daily limit; rate-limit and bad-key answers pause lookups. Migration 95 adds `domain_reputation`. Strings in all nine locales, bot messages in all nine languages.

- **403 / 500 / 503 actions** for streams and action landings, next to 404: each answers with nginx's stock error page (no tracker fingerprint), 503 with `Retry-After: 3600` so crawlers keep the page. One shared list of action types (`orbitraTrackerActionTypes()`) now backs the runtime, the save endpoint and the click log. Strings in all nine locales.

- **Stream flow diagram**: *List / Flow* in the campaign editor's streams header draws the campaign's routing for the selected period — campaign → streams → landings → offers / actions — with ribbon width = share of the campaign's traffic, dashed lines for configured routes without traffic, visits / share / conversions on every node and the CTR of each landing. Hover highlights a node's routes, a click on a stream opens it. Backed by `campaign_stream_stats&flow=1` (hits per stream × landing × offer, raw plus frozen statistics). Strings in all nine locales.

### Fixed

- **Google Ads cost import**: the engine called API v19, which Google has switched off, so every sync failed. It now uses v26 (supported until November 2027), shared with the OAuth account discovery. The GAQL query also named fields that do not exist (`segments.ad_group_ad`, `ad_group_ad.ad_id`), the response was read in snake_case while REST answers in camelCase (spend would have been 0), and only the first `searchStream` batch was read. All fixed; Google API errors now name the real reason (`UNRECOGNIZED_FIELD`, `DEVELOPER_TOKEN_NOT_APPROVED`, …).
- **Performance Max spend** is imported (campaign level, matched by `{campaignid}`): those campaigns have no ads, so the per-ad report never contained them.
- **Domains stuck on "Wrong IP" after moving to Cloudflare**: a freshly registered domain first answers with the registrar's parking IP, and the server's own resolver could keep that cached delegation for up to two days after the nameservers moved to Cloudflare. When the local answer is wrong or empty, the DNS check now cross-checks Cloudflare / Google DNS-over-HTTPS and trusts them if they point at the server or at Cloudflare. If neither answers (firewall, offline), the fallback switches itself off for the rest of the request, so "Check all" never waits on it per domain.
- **Queue health**: "queue stalled" now looks at rows that are due, not at rows waiting out a retry backoff.

## [2.2.17] — 2026-12-10

A PHP landing can be a domain's root site.

### Added

- **PHP root site** (issue #28 follow-up): with *Allow PHP landings* on, a local landing bound as the domain's **Root static site** may be PHP. `index.php` answers `/` and `folder/index.php` answers `/folder/`; `name.php` answers the clean URL `/name`. An HTML page of the same name still wins, so bundles that ship both are unchanged. The page gets `$rawClick` from the visitor's click cookie — empty when there is none, the same rule the root site's `{subid}` / `{offer}` macros follow — and its output goes through the same macro and popup pipeline. A page's own redirect or `Content-Type` is kept.

### Changed

- Binding a PHP landing as the root site used to answer 503 "cannot be served as a static root site"; with PHP landings off it now answers 503 naming the setting.
- A literal `/name.php` URL is still never executed at the root, so a site file cannot shadow `/api.php` or `/admin.php`.

## [2.2.16] — 2026-12-10

Bulk delete for groups, a Back button that works on iPhone, and PHP in local landings that does what the setting says.

### Added

- **Bulk delete in the Groups window**: checkboxes, select all (over the filtered list), search by name or ID, **Delete selected (N)**. Items of a deleted group are left ungrouped. The `delete_*_group` API actions accept an `ids` array (chunked, one transaction); a single `id` still works. Strings in all nine locales.
- **PHP in local landings and offers** (issue #28): with *Allow PHP landings* on, any `.php` file inside a local landing or offer runs at its own address — `/lander/<slug>/form.php`, `/offers/<id>/step2.php` — not only the LeadForge order handlers. Same switch, path containment and execution budget; the page gets `$rawClick` from the visitor's click cookies. At the domain root only the order handlers run, so a landing file can never shadow the tracker's own `/api.php` or `/admin.php`.
- The landing and offer **file editors create and edit `.php`** while PHP landings are allowed.

### Changed

- Every `.php` write from the editors — save, create, rename / move, single-file upload — gets the same scan as an uploaded archive: `exec`, `system`, `eval` and the like are refused, `ini_set` / `set_time_limit` are stripped with a warning. The offer editor used to save PHP unscanned.
- With PHP landings off, the editor says which setting enables `.php` instead of "This file type cannot be edited"; the setting's hint describes what PHP support covers.

### Fixed

- **Back and the iPhone edge swipe** left the panel for a blank page: sections now push browser history entries and are restored on Back, the campaign editor included (the unsaved-changes guard is kept).
- A last column dragged past the screen edge took its resize handle out of reach: widths are capped (Actions 320px, others 1200px) and stored widths are clamped on load.
- A `.php` file in a local landing other than the six LeadForge handler names returned 404 even with PHP landings allowed.

## [2.2.15] — 2026-12-09

The tracker learns what you did, not only what the numbers were: a change log with markers on the charts and a before/after for every change. Tables get coloured counts and columns that shrink.

### Added

- **Change log** ([guide](docs/guide-change-log.md), issue #27) for campaigns, offers, landings and traffic sources:
  - record a change with a category (bid, creative, landing, offer, stream, budget, GEO, targeting, in the ad account, other), a time (now or earlier), a note and — for campaigns — a stream; one-click presets;
  - where: the campaign editor's **Notes & changes** tab (the campaign note on top, the log below), the campaign row menu (**Record a change**), the offer row menu and the landing / source row actions (**Change log**), a click on a chart marker;
  - **tracker actions** in the same timeline, read from the existing logs: rules that acted, rotation passes, campaign and stream toggles;
  - after a save, the campaign editor offers to record the material edits (cost, stream weights, offers and landings in a stream, streams added, removed or switched off) — nothing is written without a click.
- **Before / after** for every change: equal windows of 1, 3, 7, 14 or 30 days, counted by click time (a late approve belongs to its click's window), volumes per hour, windows cut at the object's neighbouring change and at its first click; *postbacks still arriving*, *small sample* and *no traffic* flags. An offer, landing or source counts its traffic across every campaign.
- **Markers on the dashboard and Analytics charts** — one line per change in its category colour, following the page's campaign / offer / landing filters; several changes in one point show a count in the theme's text colour; tracker actions only on a one-campaign chart; a **Changes** toggle; personal marker colours.
- **Impact table** — in each log and in the report (**Impact**): this campaign's changes, or the newest changes of every visible object with a type filter; sortable deltas of CR, approve, EPC, ROI and profit, a reliability column, CSV export.
- **Coloured counts in tables** — Sales, Leads, Rejected, Trash, Registrations, Deposits and Conv in Campaigns, Offers, Landings and reports wear their status colour (zero stays plain). A click on the dot in a column header picks your own colour (personal; Settings → Conversion Types stays the shared default). Text colours are adjusted for contrast on light themes.
- **MCP and the AI assistant:** `orbitra_change_log`, `orbitra_record_change`, `orbitra_change_impact`.
- **Migration 93**: the `campaign_changes` table and an `audit_logs(resource, action, created_at)` index.

### Changed

- **Name, Group, Network and URL columns** can be dragged down to their heading's width — they were floored at their longest value, so a long campaign name kept the column wide. Long values end in an ellipsis with the full text on hover.
- The campaign editor's **Notes** tab is merged into **Notes & changes**.
- **Ready campaign rules** are laid out as an even grid under their caption.

### Fixed

- Status column headers ("Sales", "Leads"…) were cut to "Sa…" — the default width now leaves room for the colour dot.
- Six languages (de, es, fr, ko, vi, zh) lacked seven strings added in 2.2.13; all nine locales are complete again.

## [2.2.14] — 2026-12-09

Scaling with copies: an offer copy brings its files, campaign reports open in new tabs, and every browser tab stays in its own section.

### Added

- **A campaign report in a new tab** — the chart icon in a campaign row is a link (`?tab=campaigns#report/N`): middle-click or Ctrl/Cmd+click opens that campaign's report in a new tab, a plain click stays in place.
- **Each browser tab keeps its section** — the active section is remembered per tab (`sessionStorage`), so a refresh returns that tab to where it was, an open campaign editor included. A new tab still opens on the last section used.

### Fixed

- **Copying an offer left its files behind** — `copy_offer` created the row only, so a local offer's copy had no page. It now clones `offers/<id>/` with nested folders, the way landing copies already did.
- **Copying an offer dropped fields** — country values and the Telegram funnel settings are copied too; only the row's identity (id, dates, archive flag, import ids, owner) is not.

## [2.2.13] — 2026-12-08

The offer URL learns what the tracker knows about the click, campaigns open in new tabs, and the Revenue Aggregator stops inflating Real Revenue.

### Added

- **Tracker-context macros** in the offer URL, network parameters and Direct URL streams:
  - `{tracker_campaign_name}`, `{tracker_campaign_id}` — the Orbitra campaign. `{campaign_name}` keeps meaning the ad network's campaign name.
  - `{exit_url}` — the page the visitor left for the offer; `{entry_url}` — the first page of the visit; `{referrer}` — where the visitor came from. `{referer}`, which the network editor has always listed, now works too.
  - One substitution (`core/OfferUrl.php`) serves the redirect, `click.php`, both Click APIs, the landing → offer hop, the CAPI `offer_url` and the click inspector.
- **Full page addresses from the site integrations** — a browser sends another site only the page's origin, so KClient JS, the tracking script, KClient PHP and the link/iframe/script snippets send `page_url` and `entry_url`; the landing → offer link carries `_page`. With a plain link the macros fall back to the Referer.
- **A campaign in a new tab** — campaign names in the list are links: middle-click or Ctrl/Cmd+click opens the editor in a new tab (`?tab=campaign_editor&campaign_id=N`), a plain click stays in place.
- **Real Revenue explains itself** — while it is zero the card and the dashboard settings say it needs the Revenue Aggregator; the tooltip points to *Confirmed Revenue* for approved postback sales.

### Fixed

- **KClient JS and the tracking script replaced the link's `keyword` with the page title** — the title is now only the default.
- **Revenue Aggregator: duplicates on every sync** — a partner record without an id (e.g. Affilka statistics) was inserted again on every run, so Real Revenue kept growing. Every record now has a stable key — the cabinet's id, or a hash of click, type, date, player, sub id, brand and country — under `UNIQUE(connection_id, external_id)`.
- **Revenue Aggregator: restated amounts were ignored** — hold → approved, chargebacks and revshare recounts now update the record.
- **Revenue Aggregator: currencies were added up as is** — amounts are converted to the tracker currency like postback payouts; the original amount and currency are kept.
- **Revenue Aggregator: clicks.revenue mixed two sources** — the importer added partner amounts into it and the next postback overwrote them. `clicks.revenue` (Telegram reports, the bot, Zone Killer) is postback revenue only; Real Revenue is read from the aggregator's records. The cron and the manual *Sync now* share one importer.
- **Migration 92** repairs existing data: keys, duplicates (the newest row stays), currency, `clicks.revenue`.

### Docs

- *Offers and networks* (EN/RU): the tracker-context macros, with the example `&sub2={tracker_campaign_name}&keyword={exit_url}&sub5={entry_url}`.

## [2.2.12] — 2026-12-04

A campaign's report is one click from the list and easy to leave; the dependencies of the panel and of the MCP server are audited to zero.

### Added

- **Report icon in every campaign row** — next to the link, click-log and conversions icons. Opens the report for that campaign only (`#report/<id>`), whatever is ticked.
- **Quick grouping row in the report** — source, stream, offer, landing, country, device, OS, `sub_id_1…3`, creative ID, ad campaign ID, day; one click replaces the grouping. The report over all campaigns also offers *Campaign*. The grouping pill opens the Columns window.
- **← Back in the report header**, and `Esc` closes the report (not while the Columns window is open).

### Fixed

- **The report kept coming back** — the open report lives in the URL (`#report`), and Campaigns reads it on mount. Leaving Campaigns did not clear it, so after Offers → Campaigns the report was open again; clicking *Campaigns* in the top bar did nothing either, as the tab was already active. The hash is cleared when Campaigns unmounts, and a click on the top-bar item closes the report.
- **Creative ID showed Unknown for Facebook** — the grouping read the `creative` link parameter alone, which only the Google Ads template fills; the Facebook template passes the ad as `ad_id`, and Keitaro's *Creative ID* reads `creative_id`. The row now takes `creative`, and where the link carries none, the ad id the click already stores (`ad_id`, `creative_id`). A filter on *Creative ID* matches the same way. `tests/report_creative_id_test.php` sends real clicks through the router: 4 of its 9 checks fail on the old expression.
- **A clearer label in Russian and Ukrainian** — the report's dimension for the ad network's campaign is *ID рекламной кампании* / *ID рекламної кампанії*; it read *ID кампании* / *ID кампанії*, easy to mix up with the tracker's own campaign next to it in the Quick row.

### Security

- **`npm audit` is clean in the panel and in the MCP server** — every finding closed inside the declared ranges, by commits that sat on `main` without a version since 2026-12-03 and are released with this one.
  - `cross-spawn` 7.0.6 → 7.1.2 in both lock files — CVE-2026-137199, command injection on Windows. Not reachable from Orbitra's code (the dependency sits in the MCP SDK's stdio client and in ESLint); updated all the same.
  - `axios` 1.19.0 → 1.22.0 in the panel bundle, with in-range fixes of 88 build-time dependencies (vite 7.3.8, rollup 4.69.3, esbuild 0.28.2).
  - MCP server: `@modelcontextprotocol/sdk` 1.29.0 → 1.32.2 and `zod` 3.25.76 → 4.6.7 (GHSA-mrhx-c7xc-m3w5).
- **What an MCP client may notice** — a call without `arguments` is accepted instead of failing validation; a message over 10 MiB closes the transport; validation messages are zod's own ("Invalid input: expected number, received undefined at id"); an id beyond 9007199254740991 is refused instead of passed to the API. The 66 tool schemas are the same for clients: 65 byte-identical, and `orbitra_set_rotation_weights` spells out `landings.items` where it used a `$ref`.

### Docs

- *Analytics and comparison* (EN/RU): a section on a campaign's report from the list, with two screenshots, and which link parameters count as the creative.

## [2.2.11] — 2026-12-03

The AI assistant makes landing pages again, and the beginner guides catch up with the last month of features.

### Fixed

- **The AI assistant and MCP can create and edit local landings and offers** — `core/LocalPageActions.php` declared `orbitraActiveCampaignsUsingEntity()`, a name api.php already uses for its own delete guard. api.php loads that file for every landing or offer action the assistant runs, so "make a landing page", a copy, a translation or a single file edit died on a "cannot redeclare" fatal with nothing on the output; the chat then showed the misleading "This server disables proc_open()". The helper has a name of its own now. Broken since 2.1.3. The test suite stayed green through all of it: no test sent these actions through api.php, and the three tests that load the file on its own passed before the fix as well. `tests/local_page_actions_http_test.php` sends them now, and is red on 2.2.9 and 2.2.10, the last two releases with the bug.

### Added

- **Five beginner guides with screenshots, in English and Russian** — *Analytics and comparison*, *Campaign rules*, *Link checks*, *Team access* (users, "+ Selected" levels, groups, hidden finance) and *AI assistant in the panel* (connecting a provider, summaries, changing a split, a landing page in one message with a preview, a stop-loss rule).

### Changed

- **Intercepting streams start with OR everywhere** — the editor has started them on OR since 2.2.10; now the API (`save_campaign`), MCP and the assistant give a new intercepting stream OR too when the call does not say which logic to use, and a regular stream AND. An interceptor asked from an assistant ("set up a white-page catch: bots, desktop…") used to arrive with AND and catch almost nobody. A saved stream sent back without `filters_logic` keeps the logic it was saved with — it used to fall back to AND, quietly undoing an OR. One rule, `orbitraStreamLogicForSave()` in `core/StreamFilters.php`, with a twin in the Node MCP server; `tests/intercepting_stream_default_logic_test.php` pins it over HTTP and against that twin.
- **The wiki no longer publishes internal documents** — `cli/wiki_sync.py` skips specs and runbooks (`TZ_*`, `STAND_*`, `DIAG_*`, `acceptance-*`, load tests, the Media Core spec) and removes copies an earlier sync left there.

## [2.2.10] — 2026-12-03

Catching moderation: easier to set up, easier to check, and documented step by step. From the same Keitaro user's questions.

### Changed

- **A new intercepting stream starts with OR** — an interceptor is a list of things to catch (bots, moderator IPs, referrers, unreplaced `{{macros}}`…), and one hit is enough. Under the old default AND, "Desktop + Bot" sent only desktop bots to the white page, and switching Bot to "Deny" to make it "work" quietly sent bots to the offer. Regular streams still start with AND; streams already saved keep their logic.

### Fixed

- **"Unknown" in the Country filter matches** — the filter offered **Add 'Unknown'** (and the Keitaro import carries "Неизвестно" over to it), yet a visitor with an unresolved country never matched: include mode failed closed before the list was read. It matches now, in Allow and in Deny. Without a geo database every visitor is unresolved, so there the filter keeps not voting rather than sending a whole campaign to the white page.

### Added

- **Referer in Traffic Simulation** — a field in ⚙ → Traffic Simulation and in the campaign editor's simulator, so the Referrer filter can be checked like the rest. The API already took it.
- **The trace names the filter that matched** — under OR the simulation used to say only "matched at least one filter"; it now lists each filter that let the visit in, with the value it saw (`sub_id_1={{age}}`, the bot reason…).
- **Two guides, with screenshots, in English and Russian** — *White page for moderation* (two streams, Allow vs Deny, AND vs OR, a typical filter set, checking each kind of visit in the simulation, and the questions that keep coming up) and *Keitaro filters in Orbitra* (what each Keitaro filter becomes, for moving streams by hand).

## [2.2.9] — 2026-12-02

The same Keitaro user found the switch after 2.2.8, then asked what AND and OR actually do.

### Added

- **A hint under the AND / OR switch** — the first stream with filters in a campaign shows a short, closable note: AND means a visit must match every filter at once, OR means one is enough, with an example of why a moderation interceptor (bot, IP list, moderation referrer) needs OR. It is shown once per campaign, not in every stream, and closing it hides it everywhere for good; the hover hint on the switch stays. Translated into all 9 interface languages.

## [2.2.8] — 2026-12-02

Three small fixes to the editor. The first comes from a Keitaro user who was told to "press OR" in his stream and could not find the switch.

### Changed

- **AND / OR is always in view** — the switch next to *Filters* used to appear from the second filter on, so a stream with no filters yet, or one, showed nothing to press. It now sits in every stream the way Keitaro's "Relation" does; with one filter or none it changes nothing. New streams still start with AND.

- **Conversion popups moved to Integrations** — the overview (which campaigns run a popup and how it is doing) and the template for new popups left Settings → Plugins for a card of their own: Integrations → Conversion popups.

### Fixed

- **Radio buttons look like radio buttons again** — a global rule for inputs gave every radio the width and the padding of a text field, so they drew as little tiles ("the dots cannot be clicked"). Checkboxes and radios are now excluded from that rule.

## [2.2.7] — 2026-12-01

Popups that do not fight the landing, a postback log that shows what a network really sent, and a Telegram alert the day a subid breaks. The popup and log parts take what was useful in slimTDS v0.9.0; the rest comes from a user moving over from Keitaro.

### Added

- **Lost postback alerts in Telegram** — a postback that came through the keyed route but carries no click id, or one this tracker never issued, now pings the chats subscribed to conversion notifications: the reason, the subid it brought, the status and the amount. A subid macro a network never replaces is seen the same day, not at reconciliation. On by default (Integrations → Telegram), at most one message per reason a minute. Requests to `/postback.php` and browser pixels never alert: neither proves the sender holds the key, and an alert on them would let anyone flood the chats.

- **The incoming postback log shows the request** — Logs → Postbacks gains a **Request** column that unfolds the exact URL and parameters a network sent, so "we sent everything" can be checked against what arrived. The postback key in the path and token-like parameters (`token`, `secret`, `api_key`, `auth`, `sign`…) are shown as `[hidden]` until **Reveal keys** is pressed: a screenshot of the log for a support chat leaks nothing.

- **Popups speak 29 languages** (11 before) — Arabic, Hebrew, Hindi, Indonesian, Vietnamese, Thai, Korean, Japanese, Romanian, Czech, Hungarian, Dutch, Swedish, Greek, Bulgarian, Kazakh, Uzbek and Azerbaijani joined the built-in texts of all seven verticals, and Arabic and Hebrew get a right-to-left layout. A visitor from a Tier-2 country no longer gets an English popup.

- **Partners: CliProxy** — a proxies card on the Partners page.

### Changed

- **Three popup designs that are actually different** — Card is a bright card, Gift a dark showcase card with an accent strip, Alert a header bar in the accent color; until now Card and Gift differed by the button color alone. The settings preview shows each enabled design and switches between them when several are on.

- **A popup no longer fights the page** — it renders in its own Shadow DOM, so a landing's CSS cannot break its layout; it locks the page scroll while it is open, iOS Safari included, and puts everything back on close; and it waits until the visitor stops typing in a form instead of dropping over a half-filled order form.

- **A campaign is found, not looked for** — the Index page campaign of a domain is picked from a list with a search by name, alias or ID. A user with hundreds of campaigns called "Copy #N" reported scrolling that list by eye; Ctrl+F never saw a closed dropdown.

- **Landings are one click away in a stream** — a new stream starts as "Direct redirect to offer" and shows offers only, which read as "a landing cannot be added". A hint under the offers switches the stream to "Landing + Offer", where the **Landings** block sits next to **Offers**, as in Keitaro's "Landings and offers" schema.

- **Keitaro import: streams and landing pages are on by default** — a stream that shows a landing arrives empty unless its landing is imported with it, so the two now ride along with campaigns.

## [2.2.6] — 2026-12-01

Keitaro import: a "white page" stream with "Relation: OR" arrives working. Reported by a user moving a 17-filter moderator interceptor.

### Fixed

- **"Relation: OR" survives the import** — Keitaro keeps a stream's AND/OR in `keitaro_streams.filter_or`, and the importer ignored it, so every OR stream arrived as AND. A white-page interceptor with many filters (browsers, OS, referrers, unreplaced `{{macros}}`, IPs…) then needed all of them to match at once and caught nobody: moderators got the offer. The stream's logic is imported now, on a first import and on a re-import of the same dump.

- **Keitaro's OS list matches** — names such as OS X, Mac, GNU/Linux, Ubuntu, Kubuntu, Fedora, Arch Linux, Chrome OS, "Linux x86_64", "неизвестно" used to be stored verbatim and matched nobody, since Orbitra's OS filter knows families. They fold into macOS, Linux and Unknown. Systems without a family — Windows Phone, Windows RT, Tizen, BlackBerry, CyanogenMod and other Android firmwares, and the BSDs and SunOS, which Orbitra files under Unknown — become a User Agent filter on their signature, so they do not pull in all of Windows, Linux or Android.

- **Keitaro's browser list matches** — OkHttp, Headless Chrome, UC Browser, Opera Mini, Openwave, Android Browser, `@empty` and other names Orbitra has no browser family for become a User Agent filter on their signature; Chrome, Firefox, Safari, Edge, Opera, Internet Explorer and the rest stay a Browser filter. "Mobile Safari" is Safari on an iPhone or iPad only (the bare `Mobile/` sits in every Android Chrome UA too), and a name with no signature of its own is matched as whole words, so a short one cannot hide inside another word of a UA.

- **Full User-Agent strings stay whole** — a Keitaro User Agent list was cut like an IP list, on every `;`. "Mozilla/5.0 (Windows NT 10.0; Win64; x64) …" arrived as fragments, and the first one matched every Windows browser instead of the one string Keitaro had. The list is cut on line breaks only.

- **Creative ID and Ad Campaign ID filters are imported** — Keitaro's own filters on these two parameters become Orbitra's Parameter filter, so an unreplaced `{{macro}}` in `creative_id` or `ad_campaign_id` is caught without adding the filter back by hand.

- **Device "Unknown" is not imported as desktop** — the router reads every unrecognised device as desktop, so a Keitaro "Неизвестен" turned into "every desktop visitor". It is left out and named in the import report.

### Added

- **Browser versions and Proxy are imported** — a Keitaro browser-version list (`63.0.3239.84`) becomes a User Agent filter that matches that exact version; Proxy becomes the Bot filter at medium sensitivity, which weighs proxy and VPN signals. Both used to be dropped. Proxy is listed under "migrated approximately" in the report, and a stream with both Bot and Proxy gets one Bot filter, not two.

- **Assistants can set stream filters without guessing** — the campaign tools of the built-in assistant and the MCP connector now say in their schema that a stream has `filters_logic` (`and` / `or`) and what a filter looks like (`name`, `mode`, `payload`, `param` for Parameter, `sensitivity` for Bot). A model used to have to infer both from what `orbitra_get_campaign` returns.

A family part and a User Agent part go in as two filters only where that keeps the meaning (include under OR, exclude under AND); otherwise the part that does not fit is named in the report. Streams imported before 2.2.6 keep their old filters — re-run the import to update them.

## [2.2.5] — 2026-11-30

A multi-page static site can live on the root of a tracking domain, a domain root gets one owner, and a PWA chooses where it opens on its domain. Asked for in #25.

### Added

- **A multi-page static site on the root of a domain** — a local landing archive served straight from `/` and its own paths: `/about.html`, clean URLs such as `/about`, subfolders (`/blog/post-1.html`, with a 301 from `/blog` to `/blog/`), and a `404.html` of its own when the archive ships one. No `/lander/<slug>/` in the address bar. Pages are served without a `<base>` tag and without path rewriting, so relative links, root-relative paths and `#anchors` resolve natively; CSS, JS, images and fonts come from the archive with no cookie or Referer, so they load in Incognito and for crawlers. Page views are not counted as clicks. The binding is made from either side: the **Root static site** field in the domain form, or the **Domain** block in the landing editor. (#25)

- **A PWA opens from the domain root or by its own path** — a two-way switch under the domain select in the PWA builder, each way with the address it gives: `https://domain/` (the default) or `https://domain/lander/<slug>/`, which leaves the root free for a site or a campaign. The link the builder offers (its footer, the copy button, the Landings row menu) follows the choice.

- **One owner per domain root, and a "Used by" column** — the root of a domain is held by at most one of: the Index page campaign, a static site, or a PWA opening from it. The panel and the API refuse to add a second one (the API answers `domain_root_taken` and names the holder); the domain picker switches off the domains that cannot be taken; the domain list shows who holds each root and how many campaigns ride the domain. Campaigns and offers that ride a domain through their aliases are not owners, and neither are landings and PWAs opened by their own `/lander/<slug>/` path.

- **Two API actions for the landing editor's binding** — `landing_domain_options` and `save_landing_domain_binding`, the twins of the PWA binding's pair.

### Fixed

- **The PWA builder reaches its Reviews step** — "Next" carried a fixed index written for a three-step wizard; after the Screens step was inserted on September 7 it pointed at "Store", so the button was dead exactly there and Reviews could not be reached from the builder at all. "Next" is switched off on the last step now, taken from the step list, and dimmed when it is off.

- **A domain wears its PWA's icon, not the tracker's** — `/favicon.ico` answered with the brand icon on every host where the panel is allowed, and the store page declared an Apple touch icon only, so a PWA on its own domain showed the tracker's logo in the tab. The store page declares its app icon as the favicon, and `/favicon.ico` answers with it; a static site on the root answers with its own `favicon.ico`.

- **A bound PWA's link is the domain** — the public link carried `/lander/<slug>/` after the domain, against what the editor's own hint and the docs promised.

- **A few rough edges in the same router** — `%00` in an asset path answered a 500; a cookie left by another landing's campaign could swap the site's own asset; an archived campaign's alias kept a site page down; `.xml` files of an archive (a sitemap) were not served; and on the dev server `/lander/…` and `/offers/…` fell into the panel on a domain with nothing bound to its root.

### Changed

- **One Save button in every editor** — PWA landings, campaigns, offers, landings and traffic sources: it saves, flashes "Saved!" on the button and keeps the editor open; the operator closes the window when done. "Save and close" and the profile switch "Stay in editor after saving" are gone, with their strings in all nine languages.

- **Deleting a landing frees the root it held** — a delete is an archive, and it used to leave the binding on the domain: the root stopped opening the landing, yet the domain went on counting as taken. The site binding and the PWA binding come off every domain at once, and the domain takes a new landing right away. Restoring a landing from the archive does not give the root back. A binding left dangling by an older version is not an owner any more.

- **The domain form no longer stacks a site and a campaign** — picking one for the root lets go of the other, and with a site on the root "Catch 404" is cleared, since it needs the Index page campaign.

## [2.2.4] — 2026-11-29

Every time the panel shows is now in the panel's own timezone. An outside report (#24) found the server's UTC in the conversions log and in the Telegram conversion notification; the cause ran wider than the two, so the fix does too.

### Fixed

- **Times in the panel's timezone** — the reports always shifted their dates, but the plain lists handed out the stored UTC time and printed it as it was: the **conversions log**, domains, users, CRM leads, the logs of Telegram channel alerts and of the comment cleaner, the journal of blocked zones, the aggregator sync log, the check time of a traffic source URL and of a backordered domain, push subscribers and messages, the devices of the panel's own push, the first and last seen of an unmapped status, and the last run of the backorder, postback-queue and Telegram workers. Every panel outside UTC read them hours off. Each of them now comes in the timezone picked in the period calendar, or the signed-in user's profile zone when nothing is picked, and the stored value rides along as `created_at_utc`. In the API the shift is applied where the rows are handed to the client, never at the query, so everything that compares a time with the database keeps reading UTC. The aggregator revenue export follows. (#24)

- **Notifications on the panel's clock** — the Telegram conversion message, the `{time}` and `{date}` macros of channel alerts, the browser push and the bot's `/conversions` and `/sources` replies took `date()` on the server's clock: `postback.php`, the crons and the bot never set PHP's timezone. They read the panel's clock now, the first admin's profile zone that the digests already used. (#24)

- **The bot counts "today" on the panel's calendar** — `/stats`, `/campaigns`, `/campaign` and `/top` compared the stored UTC time with the server's date, so for a Moscow panel on a UTC server "today" started at 03:00. The day is the panel's now, and the queries filter on an interval instead of `DATE()`.

- **A working Telegram poller no longer reads as stale** — inside `api.php` PHP runs in the signed-in user's timezone, and the status card read the poller's UTC stamp without its zone: for every panel east of UTC the bot showed as not connected in polling mode. The poller, the backorder worker and the push worker stamp in UTC on every server now, and the card shows the last run in the panel's timezone.

- **The ad status cache counts as fresh again** — the age of a cached ad status was read the same way: east of UTC the cache never counted as fresh, so every toggle asked the platform; west of UTC a cached answer stayed fresh for hours.

- **Dates in the language of the interface** — the conversions log printed its dates in the Russian format whatever the language of the panel.

### Docs

- `docs/api.md` and its Russian mirror get a **Times** section: the request timezone, `<column>_utc`, day keys, and the exports that stay in UTC for another machine to read. `docs/telegram.md` says whose "today" the day commands count and where the time in a notification comes from; `docs/pwa-push.md` says the same for the push.

### Tests

- `tests/panel_timezone_test.php` reads one row of every affected list in two timezones and pins the poller check; `tests/telegram_bot_test.php` pins the bot's clock and its day; the conversions log and the three alert channels are covered in `tests/dashboard_blocks_test.php`, `tests/telegram_bot_test.php`, `tests/tg_funnel_test.php` and `tests/admin_push_test.php`.

## [2.2.3] — 2026-11-29

One addition from the follow-up to #23: the **Link checks** list gets a **Check** checkbox on every row, so a single offer or domain is switched on or off in one click, and a link switched off no longer leaves the list for good.

### Added

- **Link checks: a Check checkbox on every row** — switching the check for one offer or domain off meant finding a gear icon at the far end of a wide table, and the link then left the list for good: the server kept switched-off links out of it, so nothing could bring one back. Under **Notifications → Checks** every row now starts with **Check** (admins): clear it and the link stays in the list as **Not checked**, last under **Any status** and alone under the new **Switched off** filter; tick it and the link is back. A switched-off link is neither working nor broken: the status filters, the counts and the alerts leave it out. Switched back on, it is checked as a new link: the old verdict is dropped, and a failure is confirmed before it is reported again. `link_checks_list` takes `enabled` (`1` by default, `0`, `all`; a status filter always means links that are checked), and `link_checks_summary` carries the number of switched-off links as `disabled`. 9 languages; `tests/link_checks_per_link_switch_test.mjs`, `tests/link_checks_test.php`, `tests/link_checks_http_test.php`. (#23)

- **Finding the list** — it opens on **Needs attention**, which showed no rows at all while everything worked. "Nothing needs attention" now offers administrators **Show all links**, and the Integrations card says where a single link is switched off.

### Docs

- `docs/link-checks.md` and its Russian mirror describe the per-link switch and the `enabled` filter.

## [2.2.2] — 2026-11-29

Two fixes from outside reports. **Yandex Browser** becomes its own browser in reports and stream filters (#22), and money across the panel, the AI assistant and the Telegram bot is shown in the currency set in **Settings → General** instead of a hard-coded dollar (#22). The **Integrations → Link checks** card says why its settings did not load instead of showing an endless spinner (#23).

### Added

- **Yandex Browser as its own browser** — `orbitraUaBrowserFamily()` matched the generic `chrome/` token before the Yandex ones, so Yandex Browser was stored as Chrome on desktop and Android and as Safari on iOS, and never appeared in the browser report. It is detected before the Chrome rule now, as one family `Yandex`: desktop (`YaBrowser/`), the search app (`YaSearchBrowser/`, `YaApp_Android/`, `YaApp_iOS/`) and the older `YandexSearch/` builds. The stream editor's browser list carries a **Yandex** value, which had no effect before, and a Keitaro stream filter on "Yandex Browser" — imported with Keitaro's full name — matches it too. Backed by `tests/user_agent_parse_test.php` and `tests/keitaro_filters_extra_test.php`. (#22)
  **Note for existing campaigns:** a stream filtered on **Browser = Chrome** no longer takes Yandex Browser traffic; it goes to the next matching stream. Add **Yandex** to such a stream to keep the old routing. Clicks logged before the update keep the family they were stored with, so the browser report shows Yandex as a separate line from the day of the update on.

- **Money in the tracker's currency** — the panel keeps one currency in **Settings → General** (`USD`, `EUR`, `RUB`, `UAH`) and converts postback payouts and ad spend into it, but every money cell printed a hard-coded `$`. Tables, reports, cohorts, the CRM, the aggregator, the creatives library, the campaign editor and the AI assistant's cards now show that currency's sign (`₽`, `€`, `₴`; `$` for USD, as before), and a saved change reaches the money cells and the charts without a reload. An aggregator revenue record keeps the currency it arrived in and shows that currency's sign. `frontend/src/utils/currency.js` is the single table of signs, pinned by `tests/currency_symbol_test.mjs`. (#22)

- **The AI assistant and the Telegram bot quote the tracker's currency** — the assistant's system prompt names the currency (the model used to assume dollars); the bot's `/stats`, `/campaigns`, `/campaign`, `/top` and `/conversions` and the daily, weekly and monthly digests print its sign instead of `$`. A conversion line takes the sign of the currency its own payout was stored in. `CurrencyRates::symbol()` carries the panel's table for the messages PHP builds; `tests/currency_symbol_parity_test.php` keeps the two equal, `tests/telegram_bot_test.php` and `tests/ai_agent_test.php` cover the output.

### Fixed

- **Integrations → Link checks card** — the card loaded its settings with one request and swallowed every failure, so a 5xx, a gateway timeout or a blocked request left an empty panel with a spinner and no message. It now says what went wrong (the server's message or the HTTP status) with a **Retry** button and a link to the list of checks; a non-admin gets an "administrators only" line; a failed background poll leaves the open form as it is. 9 languages; `tests/link_checks_settings_card_test.mjs`. (#23)

- **Back what #22 dropped by accident** — two files of the pull request had been edited on a stale copy: Cohorts lost the Korean and Vietnamese number formats and the clean percent-axis labels, Offers lost the link-check mark next to the offer name. Both are back.

### Docs

- `docs/administration.md` and its Russian mirror say which currency the amounts are shown in; `docs/link-checks.md` and its mirror describe the card's failed-load message.

## [2.2.1] — 2026-11-28

Adds scheduled **Link checks** for offers and domains, hardens server-side URL fetches against private addresses (`core/url_guard.php`), introduces **Vietnamese (Tiếng Việt)** as the ninth interface language, and adds auto-saved metrics and named metric presets in **Analytics → Trends**.

### Added

- **Analytics → Trends: Auto-saved Metrics & Named Presets** — selected metrics in Trends now auto-save per signed-in user (`localStorage`) so reloads and tab switches preserve your exact choice (without demo mode overwriting it). Added a **Presets** bar inside the Metrics card to save, update, 1-click switch, and delete named metric sets across all 9 locales, backed by `tests/trends_metrics_storage_test.mjs`.

- **Vietnamese (Tiếng Việt) interface language** — the ninth panel language (#21). `frontend/src/locales/vi.js` carries every key of `en.js` with the same `{placeholders}` (`npm run check:i18n`: 9 locales in parity). Every surface that speaks the interface language follows it, per the checklist in `docs/architecture.md`: the language pickers (Profile, Setup Wizard, Users), `vi-VN` date and number formatting in Dashboard, Trends, Cohort and Compare, the Telegram bot (texts, `/lang` picker and the code lists in every language's help, the quick-command menu), the automation and link-check notifications, the funnel bot, the public push-unsubscribe page and the AI assistant (`AiAgent::LANGUAGE_NAMES`). The bot's `/lang` picker is now three even rows of three instead of four plus five. `tests/language_tables_parity_test.php` passes with Vietnamese; `tests/telegram_bot_test.php` counts one language more. Language count updated in both READMEs and the docs.

- **Link checks** — the tracker opens its own offers and domains on a schedule, follows the chain of redirects and reports what stopped working: an offer switched off, a 404 from the tracker, a redirect to another domain, a dead domain. The list with the reason in words, every hop of the chain and the history lives under **Notifications → Checks**; the count is on an indicator in the top bar and next to "Notifications", broken offers and domains get a red dot on their pages, and the dashboard carries a summary strip. Setup is one card, **Integrations → Link checks**: on/off (off by default — every check of an offer link is a click in the partner network's statistics), scope, interval, optional proxies (`socks5://user:pass@host:port`, with bulk import, pool rotation, tested at once and every ten minutes) and the worker's state. A failure is confirmed by a second check two minutes later before it counts; the first good look at an offer remembers its destination and a later detour to another domain is a warning; a dead proxy is reported once per proxy and never blamed on the links behind it. Alerts go to the Telegram chats that have "Link checks" on — one message per change of status, a digest when many fail at once, optionally pausing the confirmed-broken offer. The worker (`link_checks_cron.php`, dynamic cron interval) goes through `core/url_guard.php`, so no check is a door into the server's network. Schema 89; API actions `link_checks_*`, `link_check_now`, `check_proxies`, `save_check_proxy`, `test_check_proxy`, `delete_check_proxy`; MCP tools `orbitra_link_checks_summary`, `orbitra_link_checks_list`, `orbitra_link_check_now`; 9 languages; docs in `docs/link-checks.md`. Backed by `tests/link_checks_test.php`, `tests/link_checks_http_test.php`, and `tests/link_checks_cron_test.php`.

- **Partners catalog** — added `deiter-shop.ru` service catalog and **Portproof** proxies across all panel locales.

### Changed

- **Navbar** — keep the main tracker navigation visible when switching to **LeadForge** and **CRM** views.

### Fixed

- **Link checks** — fixed settings save behavior, added bulk proxy import and pool rotation, switched to dynamic cron scheduling, and refined UI copy across all locales.

### Security

- 🔐 **The server-side URL check can no longer be pointed at private addresses.** The traffic-source availability check — the button in the list, `check_all_source_urls`, the bot command `/checksources` and `check_sources_cron.php` — fetched operator-supplied URLs from the server with no public-address guard and followed redirects unchecked, so an account with access to traffic sources could make the server request LAN, localhost or cloud-metadata addresses and read the result off the status. The three copies of the check now share `core/url_guard.php`: http/https only; every hop of the redirect chain (up to 5) is vetted before the request, and private, loopback, link-local, carrier-grade-NAT and reserved ranges are refused as `error`; the request is pinned to the vetted address, so the resolver cannot hand back a different one. Redirect loops are reported instead of being followed. The cron and bot copies no longer relax TLS verification on local environments — the panel check never did. Backed by `tests/url_guard_test.php`.
- 🔐 **Preload landings and curl-proxy offers can no longer be pointed at private addresses.** A **Preload** landing was fetched by the server with no public-address guard and no timeouts, and its HTML was served to the visitor: an account that can edit landings could make the tracker fetch a LAN, localhost or cloud-metadata page and show it. The **curl proxy** offer type vetted only the first address and let curl follow redirects unchecked. Both now go through the same guarded fetch as the URL check — every hop vetted and pinned, 8-second limit — and fall back to a plain redirect when the page cannot be vetted or fetched. Backed by `tests/server_url_fetch_http_test.php`.

### Docs

- The API action catalogue in `docs/api.md` and `docs/ru/api.md` lists the three actions added in 2.2.0 (`analytics_compare`, `creatives_simple`, `traffic_sources_simple`): 371 → 374.

## [2.2.0] — 2026-11-27

Adds **Comparative Analysis** across the entire **Analytics** section: period-over-period overlays with dashed past curves and elapsed-hour pacing in **Trends**, a dedicated 4th **Compare** tab for multi-entity and custom-segment benchmarking, and period-comparison deltas in **Reports**.

### Added
- **Analytics → Trends: Period Comparison & KPI Delta Strip** — compare any range against the previous period, same weekdays a week ago (−7d), a month ago (−28d), or arbitrary custom dates. Current period renders as a solid continuous line with soft gradient fill; past period renders automatically as a dashed line in the same theme/dashboard color. Includes screenshot-style KPI delta cards above the chart, elapsed-hour **Pacing** for in-progress *Today vs Yesterday* comparisons, per-metric color/style customization popover, derived `ROI`, `EPC`, and `CPA` metrics, table row/total deltas, and paired CSV export.
- **Analytics → Compare (4th tab)** — side-by-side multi-series chart and benchmark table supporting up to 8 series across 6 modes: **Campaigns**, **Offers**, **Landings**, **Creatives**, **Periods** (multi-week/period overlay where past periods default to dashed lines), and **Segments** (freeform cross-entity filter combinations with optional per-series date ranges). Supports optional previous-period dashed overlays, secondary Y-axis metric, **Normalize (%)** index mode for cross-scale comparison, color-blind-safe Okabe–Ito high-contrast palette, per-series color/stroke/fill picker, saved presets (`localStorage`), and a summary table highlighting column leaders and baseline deltas.
- **Analytics → Reports: Period Comparison** — toggle period comparison (`Previous period`, `Week ago`, `Month ago`) in `CampaignReports` to display `DeltaBadge` changes under every metric cell across totals, subtotals, and leaf rows.
- **Shared Trends & Compare Backend (`core/AnalyticsTrends.php`)** — unified SQL engine powering `action=trends` (with `compare_from` / `compare_to` / `pacing_cutoff_hour`), batched `action=analytics_compare` (including `creative_asset_id` resolution via `creative_usages` → `clicks.ad_ref`), and lightweight `action=creatives_simple`, backed by `tests/analytics_compare_test.php`.
- **Full 8-language localization** — all new Analytics Compare & Trends strings added across `ru`, `en`, `uk`, `de`, `es`, `fr`, `ko`, and `zh`.

### Fixed
- **Analytics → Trends: race condition on single-day preset switch** — removed redundant date debouncing on `DateRangePicker` commits and added `AbortController` request cancellation in `TrendsPage` and `AnalyticsCompareView` so slower multi-day responses can never overwrite a newly selected single-day hourly view.

## [2.1.9] — 2026-11-26

Adds **Korean (한국어)** as the eighth interface language across the panel and server-side surfaces, centers the tracker navbar with adaptive spacing on wide screens, removes float noise from Analytics percent axes, and applies profile language immediately on login.

### Added
- **Korean interface language (한국어)** — the eighth panel locale (`frontend/src/locales/ko.js`, every key in parity with English) with the pickers in the profile, the setup wizard and Users. The server-side surfaces that speak the interface language follow it: the Telegram bot (texts, `/lang` picker, quick-command menu), the automation notifications, the funnel bot, the public push-unsubscribe page and the language the AI assistant answers in. Dates and numbers in Analytics are formatted for Korean as well.
- **`tests/language_tables_parity_test.php`** — pins the four server-side text tables and the three language lists to the panel's own list, key by key and placeholder by placeholder.

### Changed
- **Navbar: centered tracker navigation** — the tracker links row now sits centered in the free middle zone between the brand/suite switcher and the right controls, with fluid gaps that tighten before stepping down to icons and expand smoothly up to a comfortable cap on wide screens.

### Fixed
- **Login: profile language applied immediately** — `handleLogin` now dispatches `userUpdated` so `LanguageProvider` and `weekStart` adopt the signed-in user's profile language and week start without requiring a page reload.
- **Analytics → Trends: percent axis labels with float noise** (`3.6000000000000005%`). The axis printed Chart.js's raw tick values; the labels now go through Chart.js's own number formatter, which takes its digits from the tick step (`2.8%`, `2.9%`, `3.0%` …). The Cohort retention axis uses the same formatter.
- **Telegram bot: five languages answered `/allow` in English.** `allow_usage` and `allow_ok` existed only in Russian and English; Ukrainian, Spanish, Chinese, French and German now have their own, and every language's `/start` lists the `/allow` command.

## [2.1.8] — 2026-11-25

Hotfix release for a critical crash on the **Traffic Sources** tab, plus a `tracker-table` upgrade for **Affiliate Networks**.

### Fixed
- **Traffic Sources tab crash (`TypeError: Cannot read properties of undefined (reading 'length')`).** `TrafficSources.jsx` called `usePageTableSort` with mismatched arguments and destructured `{ sortedRows, handleSort }` instead of `{ sorted, onSort }`, causing the entire Sources view to fail to render since v2.1.6. Restored the proper hook call, added `orbitra_sources_sort` persistence, guarded non-array/empty-name rows, and wired `sortedSources` into `MobileCards`.

### Changed
- **Affiliate Networks table upgraded to `tracker-table`.** Added column sorting (`usePageTableSort`, persisted in `orbitra_networks_sort`), resizable fixed-layout columns (`useResizableTableColumns` + `ColumnResizeHandle`), aligned headers and cells, ellipsis clipping with hover tooltips for long Postback URLs and offer parameters, and standard `.status-badge` / `.action-buttons` styling matching Traffic Sources.

## [2.1.7] — 2026-11-24

Adds **Domain** as a first-class grouping and filtering dimension in **Analytics → Reports** (GitHub issue #20), expands report filters to all dimensions with multi-value `IN` / `NOT IN` matching, and fixes missing bot/proxy/funnel metrics in the Reports UI table rollups.

### Added
- **Domain grouping dimension in `Analytics → Reports`** (`api.php` `campaign_report`, `REPORT_DIMENSIONS`, all 7 locales). Listed under *Tracker entities*, supporting standalone and multi-level groupings (`Domain → Campaign`, `Domain → Country`, `Domain → Traffic Source`, `Campaign → Domain`, `Domain → Campaign → Country`, etc.), sorting, CSV export, saved grouping templates, and a quick `Domains (Domain → Campaign)` preset.
  - Uses historical attribution from `clicks.domain` (normalized to lowercase), so moving a campaign to a new tracking domain preserves historical click and conversion stats under the domain that originally served the click.
  - Historical rows without a recorded domain (`NULL`, empty, or whitespace) group cleanly under `Unknown` rather than being attributed to the campaign's current domain.
  - Operates on raw click rows (depth = `stats_raw_retention_days`); periods crossing the freeze seam automatically fall back to raw-only with `stats_seam.raw_available_from`, matching `City`, `ISP`, `ASN`, and `sub_id_*`.
- **Multi-value report filters (`IN` / `NOT IN`) and full dimension selector.** The Reports customizer Filters tab now offers all `REPORT_DIMENSIONS` (including `Domain`) instead of a hardcoded 10-field subset, plus `In list (a, b)` and `Not in list` operators (accepting comma/newline-separated strings or JSON arrays). Rollup-compatible `IN` / `NOT IN` filters also execute across the freeze seam in `core/campaign_report_seam.php`. Domain filter values normalize protocol, path, port, trailing dot, and case.
- **Active filter chips in the Reports toolbar** (`CampaignReports.jsx`) with one-click removal.
- **`domain` filter field in `action=cohort`** (`$allowedFilterFields`).

### Fixed
- **Bot, proxy, and secondary funnel metrics in Reports table & Totals.** `CampaignReports.jsx` previously dropped `bots`, `possible_bots`, `proxies`, `empty_referrers`, `bot_rate`, `unique_clicks_stream`, `unique_clicks_global`, `registrations`, `deposits`, `lp_measured`, `pwa_screen_views`, and derived rates (`ucr`, `uc_rate_stream`, `uc_rate_global`, `cr_registrations`, `cr_deposits`, `cr_regs_to_deps`, `cpr`, `cpd`) when building hierarchical subtotals and the grand total row. All are now aggregated and computed accurately at every level.

## [2.1.6] — 2026-11-24

A quality-of-life and reliability release: fresh installs on budget VPSes now
get an automatic swapfile safety net, and the Conversions and Sources tables
match the Reports table layout with sorting, resizing and clean cell clipping.

### Added
- **Adaptive swapfile safety net in `cli/server_setup.sh`**
  (`cli/server_setup_swap.sh`). On low-RAM VPSes (≤ 8 GiB RAM) that ship with
  no active swap, server setup now creates and persists a `/swapfile` (4 GiB
  when ≥ 20 GiB disk is free, 2 GiB when ≥ 8 GiB, 1 GiB when ≥ 5 GiB, skipped
  otherwise) and adds it to `/etc/fstab`. Idempotent and non-fatal: skips when
  swap is already active, `/swapfile` already exists, or the filesystem is
  incompatible (`btrfs`/`zfs`/container overlays), and rolls back the file on
  `swapon`/`mkswap` failure.
- **Server-side sorting in the Conversions table.** All sortable columns in
  `action=conversions` now sort server-side and align with the standard
  `tracker-table` layout used in Reports.

### Changed
- **Conversions table cell clipping & tooltips.** Long cell values clip with
  an ellipsis instead of wrapping or stretching columns, with full text shown
  on hover.
- **Sources table upgraded to `tracker-table`.** Columns are now sortable and
  resizable with clipped cells, matching other entity tables; the Offers
  toolbar search box is aligned consistently.

## [2.1.5] — 2026-11-24

An operator on 2.1.4 reported three things he could not find: texts on offers,
the traffic share per headline and the campaign rules. The rules were there —
two and a half screens down the campaign editor's **General** tab. The other
two did not exist for offers: text A/B tests lived on local landings only. This
release also adds a **Sources** filter (alongside **Landings**) in the
Conversions log and **eCPM** in Unit Economics across the Dashboard, Reports,
and entity tables.

### Added
- **Text A/B tests on local offers.** The offer editor has the **Text A/B**
  tab the landing editor always had: pick a headline, a button label or a
  paragraph of the offer's own page — an offer the tracker serves itself — and
  give it variants, typed or generated by the assistant. Every visit sees one
  of them, and each variant has its share of traffic in % (*Traffic*), exactly
  as on a landing. The goal follows the page: on a landing the best text is
  the one more visitors click on to the offer with; on an offer page the
  visitor has already arrived, so it is the one that converts better — the
  table shows **CR** instead of *To offer*, and **Auto** mode (Thompson
  sampling, re-weighed every 30 minutes, a 5% floor, a 🏆 at 100+ views and
  95%) follows the conversion rate. The offer's files are never changed. An
  offer that redirects to another server gets the explanation instead. The
  `text_test_*` actions take `offer_id` next to `landing_id` (a request naming
  both counts for the landing — one rule in the handler and in the access
  gate); the access rules are the offer's rights and scope, not the landing's;
  the three MCP tools accept `offer_id` too. Migration 88 adds
  `text_tests.offer_id`; an offer test stores `landing_id = 0`.
- **The campaign rules have a tab of their own.** They sat at the bottom of
  the editor's **General** tab, under the streams — 2.6 screens down on a
  campaign with a single stream — and nothing in the tab strip said they
  existed. **Rules** is a tab now, between *Creatives* and *S2S Postbacks*;
  until the campaign is saved, the tab says the rules work on a saved one.
- **Sources & Landings filters in the Conversions log.** Added the lightweight
  `traffic_sources_simple` endpoint, `source_id` filtering and `source_name`
  column to `action=conversions`, and exposed both **Sources** and **Landings**
  (previously labelled "Site") filters and columns across desktop, mobile cards
  and CSV export in all 7 locales.
- **eCPM in Unit Economics.** Added `ecpm` =
  `(lead/hold + reg + sale + dep revenue) / clicks × 1000` (excluding rejected
  and trash) in `orbitraComputeDerivedMetrics()`, Dashboard Unit Economics
  cards & chart, Reports (general & per-campaign, including group subtotals and
  grand totals), and Campaigns / Offers / Landings tables, with finance masking
  and numeric sorting.

### Fixed
- **Enter in a text test's field submitted the editor.** The **Text A/B** tab
  sits inside the landing editor's save form, so Enter in the test's name
  field saved the landing — and closed it under *Save & Close*; the offer
  editor would have done the same. Enter in a one-line field of a test is
  ignored now; the button saves.

### Tests
- `tests/offer_text_tests_test.php` — 50 checks: the engine on a scratch
  database (a test belongs to a landing or to an offer and cannot be moved
  between the two; the swap on an offer page; the goal — the stats,
  "probability best" and the re-weighing follow the conversion rate on an
  offer page and LP CTR on a landing), HTTP through the production router
  (candidates, saving, every served page carrying its click's variant,
  deletion, and the access rules for users without offers, without landings
  and with selected offers), and migration 88 on a 2.1.4-shaped `text_tests`.
  On 2.1.4 it fails on its first check.

### Docs
- `docs/campaigns.md` (EN, RU): the **Rules** tab in the tab table and in the
  rules section. `docs/landing-pages.md` and `docs/ru/guide-landings.md`: text
  tests on local offers. `docs/api.md` (EN, RU): the `text_test_*` actions.
  `docs/architecture.md` (EN, RU): schema 88 and what the rotation cron
  re-weighs.

## [2.1.4] — 2026-11-24

A report from one install — "the cloak stream lets US visitors through, and
the providers I added to the bot list keep going down the stream list" — turned
out to be three separate copies of the routing disagreeing with each other.
The live router was right; the panel's traffic simulator, the Click API and
click.php each carried a shortened private version of it. All of them now run
the router's own code. The same operator asked for the one thing the panel
never had: a way to get a landing's or offer's files back out.

### Added
- **Two stream filters: Unique Click and OS Version.** *Unique Click* (`unique` / `non-unique`) routes a visitor's first click in the campaign differently from a returning one, by the campaign's own uniqueness window — Keitaro imports map their uniqueness filter onto it. The uniqueness is read from the database only for a campaign that has such a filter (one indexed read). *OS Version* takes `iOS 15-18`, `iOS <=14`, `iOS 16.4` or `Android 10` and reads the version from the User-Agent: trustworthy for iOS, which is what makes `iOS <=9` on an intercepting stream a clean cut against fake old-iPhone bots; Android and Windows announce one fixed version on every newer system, so values for them separate browsers, not systems. `tests/unique_os_version_filter_test.php`.
- **Download a local landing's or offer's files as one ZIP.** The panel took an archive in and could never give it back — no backup, no copy to another install, no look at the real tree without a file manager on the server. **Download archive** now sits in the row of every local landing and local offer (desktop and mobile) and next to *Upload ZIP* in both editors; `landing_download` and `offer_download` serve the folder as it is stored, with the files named after the landing or offer itself (`landing-<name>.zip`, the UTF-8 spelling included). The archive is written in the request without temp files and without the `zip` extension, text is deflated and large files streamed, and a symlink planted in a landing folder is never followed. A read of the landing / offer resource: a user whose scope is "Selected" gets only their own items. `tests/local_archive_download_test.php` reads the archives back with a strict `ZipArchive`.

### Fixed
- **Traffic simulation answered differently from the live router.** "⚙ → Traffic simulation" (the campaign editor and the Traffic simulation page) carried a shortened private copy of the routing: it ran the passive cloak detector only — never the cloak card's country, device and Bot ISP rules, never gate mode — and treated the OS, Browser, IP, ISP, Keyword, Referer, Weekday and Time filters as always matched. A cloak stream with "Block: US, GB, NL, FI" therefore simulated a US visitor as "clean — passes on to the next stream" while the router sent it to the Safe Page. The simulator now runs the router's own code: the stream matcher moved verbatim from `index.php` to `core/stream_match.php`, and the verdict is `orbitraCloakDecision()`. The trace names the cloak signals (the same reasons the click log shows) and the streams a gate passes on. `tests/simulator_parity_test.php` drives the router and the simulator through HTTP and compares the answers.
- **Cloak country filter label was inverted.** The mode that sends the listed countries to the Safe Page was labelled "Block (not in the list)" in all 7 languages; it now reads "Block (in list)".
- **The stream filter "Bot" ignored the global Bot ISP list.** Settings → Bots keeps that list next to the bot IP and signature lists, and those two always fed the filter; the ISP list was read by the cloak card alone. An operator who pasted providers from the click log into it still watched them go down the stream list. `CloakDetector::detectBotFilter()` now counts a listed provider as a bot at every strictness and logs `bot_isp:<provider>`, the reason code the cloak card already uses. On the way: the hosting-keyword heuristic looked for "aws" as a substring, so "Lawson Networks" (l-AWS-on) read as a hosting provider — it is a whole word now; and a comma in a list entry (`Amazon.com, Inc.`) no longer keeps it from matching the same provider as the geo database spells it. `tests/bot_filter_isp_list_test.php`.
- **The Click API ignored most stream filters.** KClient JS/PHP, the Tracking Script and banners reach the campaign through Click API v3, whose matcher answered "matched" for the OS, Browser, IP, ISP, Keyword, Referer, Weekday and Time filters: a stream with "OS = iOS" took Windows visitors, one with "IP = 10.0.0.*" took every address, and the same campaign routed differently depending on the entry point. The API now runs the router's matcher (`core/stream_match.php`) on the same visitor context. `tests/click_api_filter_parity_test.php`.
- **`click.php` picked the first stream by position, whatever its filters said.** That is the handler behind the integration snippets — banners, WordPress shortcodes, the exit-intent link. It never looked at a stream's filters or type, had no notion of a stream action and did not resolve the network for an ordinary click, so with an intercepting "404 for bots" stream first it answered "200 OK, no redirect" to everybody, and a country stream took the whole world. It now selects as the router does (intercepting, then regular by position or weight, then fallback; filters; cloak gate mode), resolves ASN / ISP / proxy for every click, performs stream actions and serves Direct URL streams. `tests/click_php_stream_selection_test.php` drives the router and `click.php` through HTTP and compares the answers.
- **Domain DNS cache: UTC age, fresh-pending TTL, force-check refresh.** A cached answer's age was counted from a UTC stamp as if it were local time, a domain that had just gone to "pending" kept that answer longer than intended, and "Check now" could serve the cache instead of refreshing it.
- **A redundant uniqueness probe on every click.** The router ran `orbitraFindUniquenessConflict()` per click and stored the answer in `$isUnique`, which nothing read — the clicks row gets its `uniq_*` flags from `orbitraComputeClickFlags()`. Removed. `tests/router_uniqueness_probe_test.php`.

### Changed
- **No third-party lookup on the Click API click path.** `orbitraClickApiGetGeoData()` still called ip-api.com synchronously (2 s timeout) whenever country, region or city stayed unresolved — the redirect router dropped that on purpose, because the free tier throttles at 45 requests a minute and every throttled click paid the whole timeout. The Click API and `click.php` now read local databases only, like the router; an install without a geo database sees "Unknown" on every entry point alike.

## [2.1.3] — 2026-11-23

Reports move into Analytics as its first sub-tab so the main navigation bar keeps full text labels on 15" screens; the AI assistant and MCP server gain safe local landing/offer generation and file editing plus admin-only CRM tools; and the CRM "New Lead" button drops its duplicate `+` prefix.

### Added
- **AI & MCP local landing and offer tools (`core/LocalPageActions.php`).** Both the built-in AI assistant and external MCP clients can now list, read, create, copy and edit static files inside local landings and local offers (`orbitra_list_landing_files`, `orbitra_read_landing_file`, `orbitra_create_local_landing`, `orbitra_write_landing_file`, `orbitra_list_offer_files`, `orbitra_read_offer_file`, `orbitra_create_local_offer`, `orbitra_write_offer_file`). Safety invariants are enforced server-side on every call: PHP and executable extensions are always blocked (strict allowlist: `html`, `htm`, `css`, `js`, `mjs`, `json`, `txt`, `md`, `xml`, `svg`, max 512 KB), path traversal is rejected, resource scopes and audit logging are honoured, and writing into a landing or offer referenced by an active campaign's active stream is refused so live traffic is never overwritten — the assistant copies it first and shows an isolated HTML preview right inside the confirmation card. Covered by `tests/local_page_actions_test.php`.
- **Admin-only CRM (Anti-Shaving Vault) & LeadForge AI tools.** Added `orbitra_crm_leads`, `orbitra_crm_lead_evidence` and `orbitra_crm_update_lead` for admins, along with page context and guidance for CRM and LeadForge workflows.

### Changed
- **Reports moved into Analytics (`Reports | Trends | Cohorts`).** Removed the separate top-level Reports tab from the desktop and mobile navbar so Russian/longer-locale navigation bars keep full labels on 15" laptops instead of collapsing to icons. Reports is now the first sub-tab inside **Analytics** (defaulting to Reports when the user has campaign access, and remembering the last opened sub-view in `localStorage` under `orbitra_analytics_view`). Old `?tab=reports` links and saved tabs redirect automatically to Analytics → Reports; the Analytics nav item also highlights for Conversions; and `TrendsPage` no longer fires background `action=trends` requests while Reports or Cohorts is open.

### Fixed
- **Duplicate `+` in CRM "New Lead" buttons.** Removed the leading `+ ` from `crm.newLead` across all 7 locales and fallback labels in `CRMPage.jsx`, since the buttons already render a `<Plus>` icon.

## [2.1.2] — 2026-11-23

Three reports from one install on 2.1.1 — postback parameter aliases that
never saved, system settings that refused the retention fields, a report
table that could not be sorted — and a follow-up from the maintainer: the
postback key warning could only be resolved from the command line. A lint
pass over the panel's frontend found three more. A second batch answers an
operator's wish list for the dashboard and the reports: money in the top 10
tables, a countries table, no empty rows, reports in the main menu and
filters in the conversions log; reading that code for it found five more
bugs, the last five under *Fixed*. The assistant then learned the everyday
work — stream shares, streams on and off, starting and stopping a campaign,
weights inside a rotation — and on the way `orbitra_update_campaign` turned
out to replace streams where a caller asked it to patch one: that one is
first under *Fixed*.

### Fixed
- **`orbitra_update_campaign` replaced where a caller asked it to patch.** The
  tool handed the streams it was given to `save_campaign` as the campaign's
  whole list, which is what the editor sends. Asked for "give stream 3 seventy
  percent", a model sent `streams: [{id: 3, weight: 70}]`: the stream lost its
  offer, filters, type and name, and every stream not in that one-item list
  was deleted. Reproduced over the real endpoint before the fix — one such
  call left a three-stream campaign with a single bare stream. Streams are
  merged by id now: a stream that carries the id of an existing one is updated
  in place and keeps every field it did not send, one without an id is added,
  streams that were not mentioned stay, and `delete_stream_ids` is the only
  way to remove one. Postbacks are unchanged. The stdio server and the HTTP
  endpoint run the same fixtures in `tests/mcp_stream_merge_test.php`.
- **A postback sent to an old or mistyped key was answered with `200`.** Both
  front controllers let `/<anything>/postback` fall through to the panel's
  catch-all: nginx answered `200 Campaign not specified.`, Apache and the
  built-in server `200` with the panel's HTML. The network marked the
  conversion as delivered and never retried, and the tracker kept no trace of
  it. It is a `404 Invalid postback key` now — the status a network's postback
  log shows in red — and the request is listed in **Logs → Postbacks** as
  rejected with that reason, which is how a network still on a pre-rotation
  address becomes visible. `router.php` also accepts the trailing slash on the
  postback path, as `index.php` always did.
- **The first-run wizard left the public postback key in place.** `install.sh`
  replaces `fd12e72` with a random key; an install that starts from the
  panel's wizard did not, which is the one way the "public default" warning
  can appear on a fresh install. `setup_first_user` now rotates the public key
  itself — nobody has been handed a postback URL at that point — and carries
  the affiliate networks stored before it over to the new key. A key that is
  not the public one is left alone.
- **`postback_url` handed the postback key to any signed-in session.** The
  Postback page is admin-only and `global_settings` strips the key for
  non-admins; this action returned it to everyone. It answers `Forbidden` to a
  non-admin now.
- **An empty hand-typed postback key put the route back on the public
  default.** Saving the key field empty stored an empty key, and the router
  fell back to `fd12e72` without a word. Both settings writers refuse an empty
  or malformed key before writing anything — 8 to 64 Latin letters, digits,
  `-` or `_`, for a key that is actually changing; an odd legacy key that is
  not being changed still saves with the rest of the form.
- **Postback parameter aliases never saved — and never worked.** The Postback
  page kept its alias list in a state of its own that nothing loaded or sent:
  "Save" posted the untouched server value and answered with the
  copy-to-clipboard toast, and the list reset on every reload. Behind that,
  `postback.php` never read the `postback_aliases` setting — only its own
  hardcoded names worked — and the page listed seven aliases the handler had
  never accepted (`state`, `event`, `sum`, `amount`, `transaction_id`, `txid`,
  `order_id`). The list now lives with the rest of the saved settings. The
  built-in aliases are shown with a lock and cannot be removed; configured
  ones are validated on both sides (a parameter's own name, a built-in alias
  of another parameter, or anything outside `[A-Za-z0-9_]{1,64}` is refused
  by name) and are what the handler reads: own name → built-in aliases →
  configured ones, so adding an alias never changes how a postback that
  already resolved reads. A delayed postback's "superseded by a newer one"
  check compares `tid` through the same aliases. The default row a fresh
  install seeds (`transaction_id => tid` beside built-ins) stays inert: it was
  never active, and a `tid` alias switches on one conversion per transaction
  ID — add it on the page if that is what the network sends.
- **System settings: "Unknown settings keys were not saved:
  stats_raw_retention_days, stats_converted_retention_days".** The 2.1
  retention fields were whitelisted and validated in `save_settings` (the
  API/MCP writer, which is the one the test exercised), but the panel posts
  to `global_settings`, whose lists never got the two keys; its GET did not
  return them either, so the form showed its own defaults. Both keys are on
  the GET list and the POST whitelist now, checked by the one shared
  validation (`core/stats_retention.php`), and the old `stats_retention_days`
  name still reads and writes the raw window there. A refused window comes
  back as a code the panel translates, not as an English sentence — the
  panel never reached that check before.
- **Two retention readers left on the old key.** The cleanup cron's
  postback-log window and the browser-check GC read the pre-2.1
  `stats_retention_days` row, which nothing updates any more — they followed
  a stale value (256 days unless it had been changed before 2.1) instead of
  the window the panel shows. Both go through the shared reader now. Deleting
  raw clicks was not affected: it is gated by the freeze watermark, which the
  freeze cron already derives from the new key.
- **Report name header alignment** — the campaign report's first header was
  centred over left-aligned rows (the panel-wide centred-header rule beat the
  cell's own alignment). It opts out with `data-col` and lines up with its
  rows, the way the Trends headers do.
- **System status: raw `admin.walDivertActive`** — the WAL divert warning
  asked for a key in the `admin` section while its seven translations live
  under `dashboard`, so the status line would have printed the key itself
  whenever the divert is active.
- **Postback parameters table** — the headers took the panel-wide centred
  default while every value sat on the left edge of its column, so each
  header floated far right of its own values. They line up with their values
  now and the first two columns keep to their content's width. The
  `sale_status` / `lead_status` descriptions were a literal rendering of
  "Mapping: statuses for sale" ("Обучение: статусы для продажи", "estados en
  venta") in most languages; they now say what the parameter does.
- `SystemSettings.jsx` and `AdminPage.jsx`: one unused binding each — the
  files' only ESLint errors.
- **The domain form lost "Manage DNS via".** The v1.0.8 restyle of the
  Add/Edit modal replaced the account selector with a free-text *DNS provider*
  field, while the docs (English and Russian), the translations and
  `save_domain`'s `dns_account_id` kept describing it. With two or more
  Cloudflare, Namecheap or Dynadot accounts, a domain could not be pointed at
  one of them from the panel — only bought, imported or re-pointed in bulk
  from Integrations — and the Domains page still fetched the Cloudflare account
  list on every load for nothing. The selector is back, on a row of its own so
  account names are not cut off: the provider's default account, or an account
  of each connected provider. A pin whose account has been deleted is shown by
  number instead of quietly falling back, and a provider typed as free text
  in the meantime stays selectable, so a save does not wipe it.
- **A failed cohort load read as "No data".** When the cohort request failed —
  the server refused it, or the network did — the retention curve and the
  matrix both showed the empty state for a period without cohorts, and the
  reason went into a state nothing rendered. Both blocks say the load failed
  now, with the server's own reason under it when it sent one.
- **Revenue Aggregator: Create/Save could be clicked twice.** The forms set a
  `loading` flag that nothing read, so the button stayed live while its
  request was in flight and a second click sent it again. Both buttons are
  disabled until the answer comes back.
- **ESLint over the frontend: 162 errors in 41 files are none now.** Gone: 79
  unused `catch` bindings, six empty `catch` blocks (each says why it is
  empty), nine needless escapes and `Boolean()` calls, and 17 values that were
  written and never read — three of them turned out to be features nobody had
  wired up (the three entries above) and 14 were deleted, among them two
  backorder counters that had been write-only since the due-based checks and
  re-rendered the list on every batch, and a copy helper without a button
  since the first commit. Six were false positives of the linter itself and
  are handled where they come from: `no-unused-vars` now ignores capitalised
  parameters the way it already ignored capitalised variables (an icon
  received as `({ icon: Icon })` is "used" only as a JSX tag), and the code
  editor's find buttons carry a targeted disable. The hooks and helpers that
  seven component files exported next to their components live in modules of
  their own now (`utils/dateRange`, `utils/reportMetrics`, `common/sortRows`,
  `common/useCardMetrics`, `common/resizableColumns`, `dashboardMetrics` and
  `contexts/LanguageProvider`), so those files hot-reload as a whole; the 111
  files that import `useLanguage` keep their import path. `npm run lint`
  exits 0 for the first time. The 16 effects that set state are a warning
  rather than an error: the panel loads its data and syncs form state in
  effects throughout, and the rule cannot tell an async loader from a
  synchronous setState.

- **The dashboard's top blocks counted other campaigns' old clicks.** For a
  period reaching past the freeze seam (three days back by default: "Last 7
  days", "Last 30 days", the whole history), the offers, landings and sources
  lists built their frozen half without the dashboard's campaign filter and
  without the signed-in user's campaign scope — both were applied to the raw
  half only. Filtered to one campaign, the dashboard showed every campaign's
  frozen clicks in the offers block; a user limited to selected campaigns saw
  the old statistics of campaigns they had not been granted. The campaigns
  list had the mirror of it: filtered to one campaign, the other campaigns
  kept their frozen clicks. The filter and the scope bind both halves now.
- **The offers and landings lists showed money to users whose finance rights
  are off.** The campaigns list already sent cost, revenue and profit as
  `null` to such a user; these two lists sent them in full, and the
  conversions log sent every payout. All three mask the hidden families now:
  the tables drop the money columns, and a conversion's payout and an
  offer's payout rate show a dash.
- **The sources block counted conversions two different ways.** Inside the
  raw window it summed the per-click `is_conversion` flag — one, for a click
  with three conversions — and below the seam the conversion events, so the
  number jumped as soon as the period crossed the seam. Both halves now use
  the conversion aggregate the campaigns, offers and landings lists use.
- **The conversions log cut its days at UTC midnight.** The period calendar's
  time zone was sent with the request and never read, so "today" started at
  three in the morning in a +03:00 panel and kept yesterday's early
  conversions. A day is the picker's day now, as in the reports.
- **The campaign report's country layer named a country two ways.** The raw
  half grouped by `clicks.country`, the frozen half and the filters by the
  ISO code. The tracker writes the code into both columns, so it did not show
  on its own clicks — the two halves agreed by accident rather than by
  construction. Both group by `clicks.country_code` now.

### Added
- **A new postback key from the panel.** The warning about the public default
  key told the operator to run `php cli/generate_postback_key.php`. It now
  carries a **Create new key** button, and the same button sits under the key
  field for a key that has leaked. A confirmation in plain words comes first —
  the address changes, the links under Affiliate Networks follow it by
  themselves, the networks that already had the old address need the new one,
  and on a live install visitors inside the funnel and old test links do not
  survive — then one request (`rotate_postback_key`: admin, POST, CSRF) stores
  a random 24-hex key and rewrites every stored affiliate-network Postback URL
  in the same transaction. A page still showing a key that was already rotated
  elsewhere is told so instead of rotating twice. The result stays on screen
  until the next action, because it names the one thing left to do by hand. A
  key typed into the field and saved gets the same confirmation. The warning
  is keyed to the stored key, not to what is typed in the field.
- **Click-to-sort in the campaign report** (Reports → All campaigns and the
  per-campaign report). Click a column header to sort, click again to reverse.
  Rows are ordered inside their own level of the grouping, so a sorted child
  never leaves its parent; numbers start from the largest, names from A, empty
  cells (a dash) go last in both directions, and ties keep the report's own
  order. The sort is remembered per browser and falls back to the default
  once the sorted column leaves the set; a first click on **Clicks** goes
  straight to ascending, since the report already opens sorted by clicks.
  Column drag-reorder and resize are unchanged — the grip and the header's
  padding stay the drag sources, the label is the sort button.
- Report rows are keyed by their place in the tree instead of their position
  in the list. With index keys a sort reused one row's DOM for another, and
  in a multi-level report every cell that changed level or subtotal style
  animated for a quarter of a second (cells carry `transition: all`): rows
  slid between indentation levels after each click on a header.
- **Dashboard: a Countries (Top 10) block.** Across the full width, under the
  four entity blocks, on by default; switched in *Dashboard settings → Data
  blocks*. It follows the dashboard's period and campaign filter and the
  user's campaign scope, reads the same raw/frozen seam as the other blocks,
  and carries cost, revenue and profit. Unique clicks are counted across
  campaigns — one person is one unique — and per campaign when the dashboard
  is filtered to one, the rule the dashboard cards use. The block costs one
  more aggregate per dashboard poll, so it is asked for only while it is on
  screen.
- **Dashboard: the columns of the top 10 tables are the user's pick.**
  *Dashboard settings → Columns of the top 10 tables*: clicks, unique clicks
  and conversions — the three the tables always had, and the default — plus
  cost, revenue and profit for a user with the finance right. Profit is green
  or red; from 100,000 on, a number turns compact ("123K"). One column always
  stays on. When the picked columns are wider than the card, the table scrolls
  sideways inside the card instead of squeezing them into each other — every
  extra column needs room, and not every language's label is short.
- **Dashboard: "Hide rows without data".** On by default: a row with no
  clicks, conversions and money in the period is not shown in the top 10
  tables — the case in the report was a lone offer with three zeros in
  "Offers (Top 10)". The block header counts what was hidden ("Hidden empty:
  1"); the switch sits in the dashboard settings.
- **Reports in the main menu.** A new **Reports** item right after the
  dashboard: the campaign report over every campaign, or over the one picked
  next to the tabs, and the conversions log — two sections of one page. The
  report button on the Campaigns tab, the one in the campaign editor and the
  gear menu's "Conversions" entry work as before.
- **The conversions log filters by geo, campaign, offer and site.** Next to
  search and status: the country, the campaign, the offer and the site — the
  landing the click came through. They narrow each other and combine with the
  period. The table has **Geo** and **Site** columns, and so does the CSV
  export. The geo filter offers only the countries that have conversions
  inside the signed-in user's campaign scope. The campaign is fixed when the
  log opens from one campaign's editor.
- **Everyday actions for the assistant and for MCP.** Four tools that each do
  one job and touch nothing else: `orbitra_set_stream_weights` (the share of
  the streams you list, optionally switching the campaign to rotation by
  weight), `orbitra_set_stream_active` (streams on or off; the last enabled
  stream refuses and points at stopping the campaign),
  `orbitra_set_campaign_state` (start or stop; `sync_ads` pauses or resumes
  the ads at the traffic source as the panel's switch does, and without it the
  answer says they keep running) and `orbitra_set_rotation_weights` (weights
  of offers or landings inside one stream; refused while auto-optimisation
  manages the list unless `turn_off_auto` is passed). They rest on four
  `api.php` actions — `campaign_set_stream_weights`,
  `campaign_set_stream_active`, `campaign_set_state`,
  `stream_set_rotation_weights` (`core/CampaignQuickActions.php`) — that
  check every id against what is stored, refuse what would leave a campaign
  nothing to serve, honour the user's campaign scope and write a line to the
  audit log.
- **The assistant knows which page is open.** While the campaign, landing or
  offer editor is open the model is told the entity by id and name — the name
  looked up by the tracker inside the user's own scope, never sent by the
  browser — so "this campaign" or "here" needs no search, and the chat's
  first shortcut follows the page: *What to improve in this campaign?*, *Test
  headlines on this page*, *How is this offer doing?*.
- **Confirmations in plain words.** A waiting action shows what it will do
  instead of its raw arguments: a text test lists its variants with a checkbox
  each, stream shares and rotation weights come as "was 30% → will be 70%"
  rows with the streams' names, a rule reads as one sentence, a stop says
  whether the ads follow, a delete names the entity. When several actions
  wait together any of them can be left out, and the model is told what
  actually ran (`ai_chat_confirm` takes `edits` and `skip`). Once a change
  has run, the editor behind the chat reloads what it shows — the campaign
  editor when it holds no unsaved edits, the landing's Text A/B list — so a
  later Save cannot quietly bring the old stream shares back. A text test
  the assistant starts marks its variants as the model's on the HTTP
  endpoint too (the stdio server already did). A request the server refuses
  is shown with the server's own words instead of "network error".
- The docs said 41 MCP tools for two releases; the MCP guides and the README
  list all 52 now, including the campaign rules and the text tests that had
  never been added to them.

### Tests
- `tests/postback_aliases_test.php`, `tests/settings_parity_test.php` and
  `tests/postback_key_rotate_test.php`. The parity one also pins the class
  behind the settings report: every form field and payload key the panel posts
  to `global_settings` must be on the server's lists, GET and POST must be the
  same set of keys, and no runtime code may read the legacy retention key on
  its own. The first two fail on 2.1.1 with the reported symptoms.
- `tests/dashboard_blocks_test.php` — 33 checks over HTTP through the
  production router, on a database with a frozen hour: the resource lists
  honour the campaign filter and the campaign scope on both halves of the
  seam; the campaign report's country layer is one row per country;
  `top_countries` equals the all-raw reference and takes the filter, the scope
  and finance masking; the sources carry money; the offers and landings lists
  mask it; the conversions log filters by geo, campaign, offer and site and
  cuts its days in the picker's time zone. On 2.1.1 it fails 26 of the 33.
- `tests/mcp_stream_merge_test.php` (the stream merge in PHP and its Node twin
  on the same fixtures) and `tests/campaign_quick_actions_test.php` (the four
  everyday actions against an in-memory DB and over the real `mcp.php`
  endpoint: `update_campaign` with one partial stream, read-only keys, a user
  without campaign rights, a user with "own campaigns"). The assistant test
  gains the open-page line, the page lookup behind the user's scope and the
  narrowed confirmation.

### Docs
- `docs/api.md` and `docs/ru/api.md`: the action catalogue is regenerated by
  `cli/api_catalog.php` — it was 29 actions behind the code
  — and the table of actions describes `top_countries`, `conversions_countries`
  and the filters of `conversions`. `docs/reports.md` covers the Countries
  block, the column pick, the hidden empty rows, the Reports page and the
  conversions log; both READMEs list the new action.

## [2.1.1] — 2026-11-23

Hotfix: the v2.1.0 merge silently dropped the v2.0.4 Analytics frontend, and
three edits from the 2.1 line had landed in the wrong place.

### Fixed
- **Trends page restored** — merging `tz-2.1` into main took the branch's
  copy of `TrendsPage.jsx` and with it lost the entire v2.0.4 Analytics
  frontend (Cohorts were untouched, which is why they kept working): the
  pinned Total row, click-to-sort columns and the "Show me on an example"
  walkthrough with its 5-step tour are back, plus the client-side chart
  rebuild (metric toggles redraw at once, percentages on their own right
  axis, weekday names in the interface language) and the retention seam
  note ("data available from …"). Restored from v2.0.4 with the seam
  markers re-applied on top.
- **Crooked table headers** — the panel-wide centred-header rule
  (`.page-table th:not([data-col]) { text-align: center !important }`)
  beat the Trends table's inline right alignment, so headers floated left
  of the right-aligned numbers. The Trends headers now opt out via
  `data-col` and follow their column's alignment (Period left, metrics
  right), with `tabular-nums` on the cells.
- **Unique clicks disagreed across pages** — the Trends rows always summed
  `uniq_campaign`, ignoring the intended `$trendUniqCol` switch: without a
  campaign filter they must sum `uniq_global` (the dashboard-card rule — a
  person hit in two campaigns is one unique), with a campaign filter
  `uniq_campaign`. The 2.1 edit that was supposed to do this had misfired
  into a comment line, leaving the SQL unchanged. Pinned by a new test
  section (two campaigns, one returning visitor).
- **Trends seam marker** — the `stats_seam` block for `action=trends` had
  been pasted into `case 'check_source_url'` (where its variables do not
  exist) and the trends case emitted an undefined `$chartSeamMeta`, so the
  "raw clicks available from" note never showed and every trends request
  logged a PHP warning. Moved to its intended place; `check_source_url`
  is back to its plain success response.

## [2.1.0] — 2026-11-23

Daily statistics retention: raw clicks fold into compact hourly rollups,
conversions survive their clicks, reports span the seam with identical
numbers.

### Added
- **Hourly rollups** (`stats_place_country`, `stats_device`): every closed
  hour outside the raw-retention window is folded into compact per-bucket
  rows (~150 bytes, money in micro units ×1e6) by a background worker that
  rides the existing every-minute spool cron — no new crontab line needed.
  Reports read the rollups below the freeze watermark and raw clicks above
  it; the equivalence is verified by tests across every surface (dashboard
  cards, chart, campaign list, offers, landings, traffic sources, stream
  stats, campaign_report by country/device/multi-layer, with filters).
  Dimensions available over frozen periods: campaign, stream, offer,
  landing, source, country, device_type, os, browser. Anything else
  (sub_id, json parameters, time buckets) returns a clear
  "available for the last N days" marker.
- **Separate retention windows**: raw clicks (default 60 days, minimum 31
  for automation-rule lookback), converted clicks (default 365 days),
  conversions (forever). Existing installs keep their current value.
- **Conversions survive their clicks**: the `conversions` table is rebuilt
  without the ON DELETE CASCADE foreign key; converted clicks stay for
  their own longer window; conversion rows are never deleted by age.
- **Incremental vacuum** (optional, admin button): a one-time background
  VACUUM converts the database to `auto_vacuum = INCREMENTAL`; freed pages
  return to the OS in small doses from the spool cron. While the VACUUM
  runs, clicks spool up (no database writes) and replay after.
- **WAL disk-space divert**: when the WAL journal threatens to fill the
  partition (the forced RESTART tier fires but cannot converge under
  sustained load), a flag file diverts clicks to the spool — the journal
  stops growing, folds in one pass, the flag lifts. Postbacks for spooled
  clicks do not expire while the spool is non-empty. The spool drains in
  chunks gated by the WAL size (no oscillation). **Known degradation:**
  uniqueness and debounce cannot see spooled clicks — a returning visitor
  during the divert is counted as unique. This is deliberate: the
  alternative is losing the disk.
- **System Status**: Statistics rollup component (freeze watermark,
  backlog, conversion-rebuild state), vacuum state (mode, freelist,
  reclaimable bytes), WAL divert state + spool queue size.

### Changed
- **Unique clicks are the insert-time uniqueness flags everywhere** (Keitaro
  semantics). Rule: cross-campaign totals (dashboard cards, chart, Trends
  without a campaign filter) sum `uniq_global` — a person hit in three
  campaigns is ONE unique; campaign-scoped views (a campaign filter, campaign
  rows in lists) sum `uniq_campaign`; stream views sum `uniq_stream`. The
  flags honour the campaign's `uniqueness_method` (IP / IP+UA) and
  `uniqueness_hours` window; the previous `COUNT(DISTINCT ip)` ignored both.
  Long-period numbers change accordingly: a visitor returning weekly counts
  again after the window expires, not once per period. Metric tooltip
  updated in all 7 languages.
- **Traffic-source stats are pinned to the source recorded at click time**
  (`clicks.source_id`, inherited from the campaign when the click happened)
  instead of the campaign's CURRENT source. Re-pointing a campaign to a new
  traffic source no longer moves its whole click history to that source:
  numbers for campaigns whose source was changed will differ (old clicks
  stay with the old source).

### Changed (inherited from 2.0.3/2.0.4)
- **Unique clicks are the insert-time uniqueness flags everywhere** (Keitaro
  semantics). Rule: cross-campaign totals (dashboard cards, chart, Trends
  without a campaign filter) sum `uniq_global` — a person hit in three
  campaigns is ONE unique; campaign-scoped views (a campaign filter, campaign
  rows in lists) sum `uniq_campaign`; stream views sum `uniq_stream`. The
  flags honour the campaign's `uniqueness_method` (IP / IP+UA) and
  `uniqueness_hours` window; the previous `COUNT(DISTINCT ip)` ignored both.
  Long-period numbers change accordingly: a visitor returning weekly counts
  again after the window expires, not once per period. Metric tooltip
  updated in all 7 languages.
- **Traffic-source stats are pinned to the source recorded at click time**
  (`clicks.source_id`, inherited from the campaign when the click happened)
  instead of the campaign's CURRENT source. Re-pointing a campaign to a new
  traffic source no longer moves its whole click history to that source:
  numbers for campaigns whose source was changed will differ (old clicks
  stay with the old source).

## [2.0.3] — 2026-11-21

Trends and the dashboard now agree on every number; countries and languages
show as names, Keitaro-style (2.0.2 field report).

### Changed
- **Countries and languages are shown by name** — the click log, recent clicks
  on the dashboard, click details, the push base and the Country / Language
  layers of reports render "Germany" / "Russian" instead of `DE` / `ru`, in
  the UI language (`Intl.DisplayNames`; new `localizedLanguageName()` next to
  `localizedCountryName()` in `utils/countryNames.js`). The code stays in the
  tooltip and in click details ("Germany (DE)"); report grouping, filters and
  CSV keys still use the raw code. Codes the browser does not know render as
  they are.

### Fixed
- **Trends used UTC days, the dashboard used the report timezone** —
  `action=trends` compared `created_at` against `date_from 00:00:00` /
  `date_to 23:59:59` as UTC strings and bucketed with a bare `strftime`, so a
  UTC+3 account saw 87 634 clicks in Trends against 130 034 on the dashboard
  for the same day. Bounds now come from `orbitraLocalDayBoundsUtc()` (the
  helper `getDashboardFilters()` uses, half-open `[from, to+1)`) and buckets
  are `strftime(…, created_at, $dbTzOffset)`, the dashboard chart pattern —
  for day, hour, month and day-of-week alike.
- **Hourly Trends returned 24 zero hours** — SQL produced `YYYY-MM-DD HH:00`
  while the zero-filled axis was keyed `YYYY-MM-DD HH:00:00`, so no row ever
  matched. The SQL bucket is `%H:00:00` now.
- **Hourly over several days showed only the first day** — the axis is built
  for every hour of every day from `date_from` to `date_to`.
- **Trends ignored "Exclude Safe Page clicks from reports"** — it now applies
  `orbitraSafePagePredicate('cl.')`, the same per-campaign rule as the
  dashboard and every other report surface.
- Regression test: `tests/trends_report_test.php` (UTC+3 day bounds, hourly
  buckets, multi-day hourly axis, safe-page flag on/off, Trends = dashboard).

## [2.0.2] — 2026-11-21

Long sustained high load without pauses: the database log folds when traffic
subsides, clicks no longer wait for the fold.

### Changed
- **Sustained load no longer pauses clicks to compact the log** — the WAL
  checkpoint loop is now three tiers, rebuilt from what the load stands
  taught (mon198–mon202). Web connections never truncate the log anymore
  (`journal_size_limit = -1`): the mon201 stand caught the first click to
  commit after a fold truncating an 8 GB log down to 64 MB inside the
  request — a ~10 s writer pause. While the log is ≤ 1 GB, cheap zero-wait
  restarts keep it small exactly as before. Past 1 GB it folds only at a
  quiet moment — growth under 2 MB/s on average over the last 10 s (a rate,
  not a byte budget: background traffic of 50–100 rps must still fold, only
  real load may not) — and the `-wal` file itself shrinks only when the log
  is nearly still (< 0.2 MB/s). A forced fold exists for disk-space safety
  alone: log over 50% of the partition's free space or under 2 GB free; the
  mon198 fixed 8 GB cap is gone, because a cap is what pushed a gigabyte
  fold under load in mon201. Acceptance (mon202 stand): 480 rps × 15 min —
  0 errors out of 432k clicks, p99 146 ms, the log grew to 17.5 GB through
  the run and folded right after the load without a pause; the 40 rps
  aftermath folded in ~40 s. Known limitation, documented in
  [docs/deployment.md](docs/deployment.md): with a background above ~50
  unique clicks/s after a peak, the log compacts only when traffic subsides
  or when the space guard fires.

### Added
- **System status shows the log and the fold wait** — the WAL row now
  carries free disk space, a ⚠ once the log passes 10% of free space (the
  forced tier still has 2.5× headroom), and ⏳ "waiting for a quiet moment
  to compact the log" while a big log is deliberately held through load,
  with the live growth rate.

### Fixed
- **Stream filters: a string payload no longer turns every click into
  HTTP 500** — 2.0.0 field report: the campaign domain and every campaign
  link answered 500 (`TypeError` in `streamMatchesFilters()` — the trace
  closure type-hinted `array $payload` before its "no trace" early return).
  The editor always saves lists, but the API, the MCP tools / AI assistant,
  imports and hand-edited rows need not. Payloads are now read as comma
  lists everywhere (router, Click API, simulator — the three engines
  agree), non-object filter rows are skipped, and `save_campaign` stores
  normalized filters so new rows are lists.

### Internal
- Settings keyed-load safety net: `OrbitraSettingsGuard`
  (`ORBITRA_SETTINGS_GUARD=1`, dev/test only) wraps the settings array and
  fails loudly on an unknown key the keyed-load path would have silently
  defaulted; a parity test walks the click path against it
  (tz-1.9.8-settings-guard).
- `docs/DIAG_LONG_READERS_RUNBOOK.md` — the long-readers investigation
  runbook (method, round findings, the micro-bench, the round-5 tracing
  contract) preserved in the release tree; the diag code itself stays on
  the `archive/long-reads-round4` tag.

## [2.0.1] — 2026-11-21

Installation on minimal images without cron; the panel shows when background
tasks are not working.

### Fixed
- **Installation without the cron package** — minimal hoster images of
  Ubuntu/Debian can ship without cron, and every background worker (click
  spool, WAL checkpoints, postback/CAPI queue, SSL issuance, geo database
  updates, cost aggregation, push and Telegram delivery) is a line in the
  web user's crontab. `install.sh` now installs the cron package itself (a
  failure there is fatal, not a NOTE in the scroll), enables the service
  before any crontab is written, and verifies `crontab -u www-data -l`
  actually lists the click-spool worker before calling the install done.
  The one-time server setup (`cli/server_setup.sh` v3 — the command the
  panel's banner shows) does the same for existing servers and refuses to
  mark itself done when scheduling fails, so the banner stays up. Field
  report: a standard install on Ubuntu 26.04 whose background tasks had
  never run once.
- **"System status" tells "never configured" from "went stale"** — a missing
  `wal_checkpoint.json` heartbeat used to read as "the checkpoint has not
  run for over 5 minutes". It is now its own message ("Background tasks are
  not configured — cron is not installed or its jobs were never scheduled")
  carrying the cron diagnosis the panel asks the server for directly
  (crontab binary present, spool line scheduled, `systemctl is-active cron`
  — a read-only query, no sudo rule needed) and the same SSH command the
  banner shows. Background workers are also a first-class row in the
  components table.
- **The server-setup banner comes back when background tasks break** — an
  up-to-date setup marker no longer silences it: a gone cron package, a
  missing spool line, a down service, or a heartbeat that never appeared
  past a 15-minute grace window re-opens the banner with its own wording,
  whatever the server's setup version. A rebooted box (heartbeat briefly
  stale, cron healthy) does not trigger it. The in-panel update can never
  install a package — only the root-side command can, which is why the
  banner has to return.

### Added
- **Cloudflare zone provisioning on domain add** — with a Cloudflare API
  token connected, adding a domain can create its zone (checkbox, add-only),
  show the assigned name servers and set them at the registrar that holds
  it (Namecheap, Dynadot) — the last manual step of onboarding a fresh
  domain.
- **Trends: working Regexp / Regexp-exclude filters** — the filter modal
  offered them, but the backend had no case for them and silently ignored
  the selection.

### Internal
- `cli/os_matrix.sh`: the sudoers check extracted its rules from
  `install.sh`, which has delegated them to `cli/server_setup.sh` since
  1.6.0, so the check failed every run; it now extracts from
  `server_setup.sh` (path variables resolved to stock locations). A CRON
  column verifies per release that the cron package installs and a user
  crontab round-trips.
- Schema migration 85 drops `idx_clicks_date`, a duplicate of
  `idx_clicks_created_at` created by the legacy v7 migrations page, halving
  the per-click index maintenance cost on databases that have it. The
  migration-84 handoff test now shapes its snapshots at the version
  migration 84 upgrades from, not `latest - 1`.

## [2.0.0] — 2026-11-20

An AI assistant inside the panel, campaign rules, Telegram reports from the
rotation optimiser, text A/B tests on local landings and period comparison in
the campaign list.

### Added
- **AI assistant** — a chat behind a floating button on every page
  (`frontend/src/components/ai/`). Providers: OpenAI-compatible (OpenAI,
  Gemini, GLM / z.ai, DeepSeek, OpenRouter, Ollama, any URL) and Anthropic,
  in `core/AiClient.php`; the model list is read from the provider
  (`ai_models` → `GET /models`, chat models only, OpenRouter prices), each
  provider defaults to its economical model. Without a key the chat opens on
  an inline setup step for admins. The opening card (`ai_greeting`) is built
  from the tracker's own numbers in the panel language — no tokens. The
  agent (`core/AiAgent.php`) runs the MCP tool set with a per-user API key
  ("Orbitra AI assistant"), so role, resource access and campaign scope
  apply; one model turn per request; writes (or only deletions/bulk, by
  setting) wait for a Run click; chats are per user (`ai_chats`). Gemini 3
  thought signatures are echoed back on tool turns. Docs: `docs/ai-assistant.md`.
- **Campaign rules** (`core/CampaignRules.php`, campaign editor → Rules):
  target = campaign / each offer / each landing in the split; up to 5 ANDed
  conditions on report metrics; actions notify / pause campaign / switch the
  item off in every stream (never the last enabled one); cooldown, check
  interval, dry-run preview, journal (`campaign_rule_log`), audit rows and
  Telegram messages in each chat's bot language. Executed by
  `rotation_optimiser_cron.php`, so existing installs need no crontab change.
- **Rotation optimiser → Telegram**: `notify_tg` on an auto list (on by default
  for newly enabled lists) sends "weights moved" with old → new shares and the
  metric, throttled to once an hour per list.
- **Text A/B tests on local landings** (`core/TextTests.php`, landing editor →
  Text A/B): candidates read from the page, variants by hand or generated by
  the configured model, server-side swap when the landing is served
  (`orbitraApplyTextTests()` in both local-landing branches of `index.php`),
  deterministic variant per click, `text_test_hits`, stats on views / lp
  click-through / conversions, Thompson re-weighing with a 5% floor every
  30 minutes and a winner at 95%.
- **Period comparison** in the campaign list (`utils/periodCompare.js`): the
  same request for the previous equally long period and a delta under every
  metric (pp for rates, % otherwise, lower-is-better for costs).
- Campaign list badges for auto-optimisation and active rules
  (`auto_rotation`, `active_rules` on the `campaigns` action).
- MCP tools `orbitra_campaign_rules`, `orbitra_save_campaign_rule`,
  `orbitra_text_tests`, `orbitra_text_test_candidates`, `orbitra_save_text_test`.

- **Analytics → Trends: filter by site** (`Site (Source)`), the Keitaro `source` parameter the traffic-source templates fill with the site or zone — chart one site, or exclude one, with contains / equals / starts with.
- **GLM Coding Plan key for the AI assistant** — the `GLM — Coding Plan` provider rides your z.ai subscription through its own endpoint (no separate API balance), and GLM agent rounds run with the reasoning pass off, so tool-heavy answers come back in seconds instead of dying on a provider timeout.
- **UUIDv7 click ids.** Sequential-by-time ids cut the random-write share of every click roughly in half on big tables (the write-amplification study lives in `docs/loadtest-2026-11/`), and every ip probe is pinned to an ip-leading index so the query planner cannot fall back to a scan.

### Fixed
- **"Everything goes to bots" with the Click API (KClient PHP).** The client
  never forwarded the visitor's Accept-Language, so every visit reached the
  tracker "without a language" — a bot signal — and a Bot stream filter
  caught the whole campaign. `kclient.php` now sends it as `language` (empty
  when the visitor has none); for older clients that never send the key the
  Click API treats the language as unknown, not missing, so no signal fires.
  Re-download `kclient.php` from the tracker root to get the real signal back.
- **Bot stream filter strictness** — the filter ran the whole cloak detector
  at "any single signal", far stricter than Keitaro's Bot filter (bot
  database only). It now has a choice in the editor: Soft (hard signals
  only), Balanced (a hard signal or two soft ones; the default for new
  filters and for Keitaro imports) and Strict (the old behaviour, kept for
  filters saved before). Link to the bot settings from the same dialog.
- **Why a visit counted as a bot** is now logged: a stream picked by its Bot
  filter writes the signals into the click log Reason column (verdict
  `bot_filter`) and into the `?_dbg=1` trace.
- Keitaro import writes the Bot filter as `yes` + Balanced (it wrote `1`).

### Changed
- `mcp.php`'s tool layer moved to `core/McpTools.php` (shared with the panel
  agent); behaviour unchanged.
- Schema 81 → 83: `campaign_rules`, `campaign_rule_log`, `ai_chats`,
  `text_tests`, `text_test_variants`, `text_test_hits` (also self-healed).

Tests: `tests/campaign_rules_test.php`, `tests/ai_agent_test.php`,
`tests/text_tests_test.php`.

## [1.9.8] — 2026-11-20

A user migrating from Keitaro got "33 filter(s) not migrated (no Orbitra
equivalent): source ×27, user_agent ×3, search_engine ×2, isp ×1" and a
Language filter showing a value "empty" that matched nobody. Streams that
lost a filter in the import served traffic they used to keep out.

### Fixed
- **`@empty` in the Language filter** now means "the browser sent no
  language", as in Keitaro. The importer used to strip the `@` and save a fake
  language `empty`; a bare `empty` already saved that way is understood too,
  so imported streams start working after the update without a re-import.
- **Keitaro import maps many more filter types** instead of dropping them:
  `source` → Parameter `source`, `isp` → ISP, `user_agent` → User-Agent,
  `referrer` → Referer, `empty_referrer` → Referer "Empty", `keyword` →
  Keyword (Parameter `keyword` when it uses `@empty`), `os`, `browser`, `ip`
  (`;`/new-line lists), `connection_type`, `operator`. `search_engine` becomes
  a Referer filter on the engine's domain and is reported as an approximate
  migration so it gets a look.

### Added
- **User-Agent stream filter** (router, Click API, campaign simulator).
- **"Empty" checkbox** on the Language, Referer and User-Agent filters (it
  already existed on Parameter) — "no language", "direct visit", "no
  User-Agent".
- **Referer and User-Agent values** accept a `*` mask over the whole value and
  `/regex/`; plain text still means "contains".
- **IP filter** accepts CIDR (`1.2.3.0/24`, IPv6 too) and `a-b` ranges.
- Affiliate network template **MapGroup** (`sub1={subid}`): the ftd postback ships ready to copy, and the notes, in all 7 languages, give the reg (`status=lead&tid=reg`) and revshare (`status=revshare&payout={sum}&tid={transactionid}`) variants. MapGroup sends one postback per event, so reg and ftd use fixed `tid` values to stay separate conversions on one click.

## [1.9.7] — 2026-11-19

A user noticed recordings stopped at the landing: a local offer served by the
tracker never received the session recorder, so the offer half of the funnel
was invisible in recordings and heatmaps.

### Added
- **Session recordings on local offers** — `orbitraServeLocalOffer()` now
  appends the recorder to the offer page it serves (both the PHP and the
  static index), through a dedicated `orbitraInjectReplayForLocalOffer()`.
  Arming follows the click, unchanged: a visit that came through a landing
  continues **that landing's recording** (same click id — the player shows
  the hop to the offer, heatmap clicks land under the offer's own page
  path), a direct-to-offer click arms via the **campaign switch**
  (campaign → Integrations → Session recordings). Deliberately
  recorder-only: the LP dwell timer stays off offer pages (it would
  overwrite the landing's `lp_seconds`/`lp_scroll` with offer-page dwell)
  and so do conversion popups (an overlay over an order form is a
  conversion risk). External offers — a redirect to an affiliate URL —
  still cannot be recorded: the tracker does not serve that page.
  Test: `tests/local_offer_replay_test.php` (on/off + "recorder only");
  suite 161/161.
- Documentation: the "Where recording works" table in
  `docs/session-recordings.md` + RU gained the local-offer row, and the
  "straight to the offer" row now says what it always meant — an external
  offer URL; the feature summary in `docs/features.md` + RU updated.

### Partners
- Telegram Expert (desktop software) joined the wall, with their short link
  and `rel="nofollow sponsored"` mirroring how they marked ours (per-partner
  rel handling, the default stays clean).
- Huoxing Shop (火星小铺) account store, all 7 locales.

## [1.9.6] — 2026-11-18

Source: the CPA.RIP load test of 16–17.11.2026 (`docs/loadtest-2026-11/`), the
diagnosis and the two-patch experiment documented there. Measured on the test
VPS (4 vCPU, network storage, `fdatasync` p50 8.5 ms): a single click p50
24 ms → 3.8 ms, `fdatasync` per click 4.0 → 0.04; uniques passed 320 rps →
480 (3 of 3) plus 640 and 800 without errors; p99 at 160 rps 1 295 ms →
148 ms. Acceptance thresholds for the release: see `docs/TZ_LOAD_PERFORMANCE_2.md`.

### Added
- **Configurable duplicate-click window** — the `click_debounce_seconds`
  setting (Settings → System), whole seconds 0–10, default **2** = exactly the
  behaviour 1.9.5 shipped (a repeat of the same campaign + IP + User-Agent
  inside the window reuses the recorded click instead of writing a row).
  `0` records **every request as its own row** — the mode "each request
  recorded separately" load-test criteria (CPA.RIP) expect; without it a
  per-request check fails on legitimately collapsed repeats. Hint in all 7
  languages; documented in `docs/campaigns.md` and `docs/ru/campaigns.md`.
- **System status: WAL size and last background checkpoint.** The SQLite
  component row now shows the `-wal` file size and the time of the last
  background checkpoint, and a warning appears when the heartbeat is older
  than 5 minutes — meaning the every-minute click-spool cron is not running
  (spooled clicks and WAL cleanup both stall; the command to re-run server
  setup is in the banner at the top of the panel).
- **server_setup v2: nginx limits step** (`cli/server_setup_nginx_limits.sh`).
  Stock `worker_connections` (768 on Ubuntu 24.04, 1024 on Debian 12 — the
  values the load test saw failing with `768 worker_connections are not
  enough` at 320–480 rps) is raised to **4096**, and a top-level
  `worker_rlimit_nofile 16384` is added when absent. Hand-tuned values are
  never touched. Backup → `nginx -t` → rollback → reload; idempotent; a
  rejection or a missing nginx is a note, never a failure. Fresh installs get
  it through `install.sh` → `server_setup.sh` as before (nothing duplicated).
  Existing installs see the one-command banner framed as **recommended**
  ("raises the load limit"), not as an error, and it never blocks updates.

### Changed
- **WAL checkpoints: the background worker owns the WAL; web requests never
  wait.** Two acceptance rounds shaped this. Round 1: under load a reader
  almost always sits inside the WAL, so a PASSIVE checkpoint copies pages
  but never lets SQLite begin the log anew — the file only grew (~21 MB/s,
  gigabytes total), and a rare long TRUNCATE stalled every writer for
  seconds. Round 2 tried a short 250 ms RESTART both in the worker and, past
  256 MB, on web connections — the soak pair then showed the web-side wait
  itself parks every fpm worker in line for the same restart (23 281 errors,
  one per fuse firing), while without any wait the WAL grows ~550 MB/min.
  Final shape: the every-minute worker runs a PASSIVE pass every 2 seconds;
  an opportunistic RESTART with a **zero busy wait** runs only when the WAL
  is past **64 MB** AND over **30 s** have passed since the last attempt — a
  successful restart still blocks writers while it copies the accumulated
  frames (up to ~2 s on a slow disk), so it must be rare and large, not
  every pass (the regular-traffic check measured 17–22 restarts a minute
  pushing p95 to 840 ms at 100 rps before the rate limit); past 1 GB, at
  most once a minute, one forced RESTART with a **1 s busy wait** — the only
  wait anywhere in the design. Web requests do no checkpointing at all;
  System status warns when the WAL is over 1 GB or the worker's heartbeat is
  stale. After any successful RESTART, `journal_size_limit` folds the file
  back to 64 MB, so the WAL returns to normal as soon as the load drops. The
  pulse (`var/cache/wal_checkpoint.json`) records restarts ok/busy, forced
  attempts, natural restarts (passes where the -wal file got smaller — the
  log restarting without the RESTART machinery landing) and the longest
  block, counted for every forced call successful or not; System status
  shows the restart counters next to the WAL size.
- **One write per click.** The honesty flags (`is_bot`, `is_proxy`,
  `uniq_campaign/stream/global`) are computed BEFORE the insert and written
  by the same INSERT in all six entry points (router, click.php, pixel,
  Click API, both PWA bridges) — the separate post-insert UPDATE wrote the
  same pages to the WAL twice on every click. Values are identical to 1.9.5
  (pinned by test); the browser-check verdict is peeked before the insert
  and its row persisted right after, as before.
- **install.sh: WAL folded into the database before the backup copy.** With
  persistent connections most commits live in the `-wal` file, so a plain
  `cp` of the main file silently dropped every click since the last
  checkpoint when reinstalling (the acceptance reinstall-under-load
  experiment caught it: 302s answered, rows gone). php-fpm is now stopped
  before the tree is replaced, the WAL is checkpointed into the main
  database (with retries), and `-wal`/`-shm` are carried in the backup as
  belt and braces.
- **The server-setup banner command fails loudly.** It downloads the script
  first and runs it second: against a ref that does not exist yet (a release
  candidate), the old `curl | sudo bash` piped an empty script into bash —
  exit 0, zero output, nothing applied. Now curl's failure is visible and
  sudo never runs.
- **Persistent SQLite connection for web workers.** Every request used to
  open and close a database connection; when the last one closed, SQLite
  checkpointed the WAL and deleted the `-wal` file, so the next request
  rebuilt it — four disk syncs per click. Web workers (php-fpm, and the
  `php -S` test server) now keep one connection open per process; CLI
  processes stay non-persistent. A transaction abandoned by a crashed request
  is rolled back before the next request on the same worker. The deliberately
  short-lived handles (session bootstrap, `$freshPdo`, the replay DDL retry)
  stay non-persistent. **Consequence:** replacing the database file under a
  running php-fpm is now forbidden — `install.sh` stops php-fpm before the
  tree/database is replaced and starts it after the data restores, so no
  worker keeps writing into a deleted inode. An audit of the tree found no
  other place that swaps the file (the pre-update backup copies; the
  `VACUUM INTO` in `cli/add_antibot_stream.php` writes a copy).
- **WAL guard rails on every connection:** `wal_autocheckpoint = 10000`
  (~40 MB) on web connections, `journal_size_limit = 64 MB` everywhere. The
  every-minute worker (`cli/click_spool_cron.php`, already scheduled on all
  installs, single-flight through flock) runs the checkpoint passes described
  above after its regular work, until ~55 s into the tick. All existing
  PRAGMAs keep running per request (`busy_timeout`, `journal_mode`,
  `synchronous`, `foreign_keys`) — they are cheap and guarantee an identical
  connection state.

## [1.9.5] — 2026-11-16

### Added
- **Access by groups and single entities for campaigns, offers, landings and
  domains.** The permissions window has two new levels on these four
  sections: *Full + Selected* and *Read only + Selected*. The admin checks
  whole groups and/or individual items; the user sees those, plus whatever
  they created themselves, and nothing else — not in lists, not by direct
  link, not over the API. Groups are resolved live: an entity added to a
  granted group appears for the user, one taken out disappears. Offers,
  landings and domains now record their creator (`owner_user_id`, schema
  migration 81) the way campaigns already did. Statistics keep following the
  campaign scope.
- **"How access works" on the Users page** — a fold-away manual in all seven
  languages, and a one-line legend of the levels inside the permissions
  window.

### Changed
- **A user limited to selected entities cannot reshape what was shared with
  them.** Creating, renaming and deleting groups needs full access to the
  section; only an entity's creator can move it to another group; a campaign
  can only take offers, landings and a domain from the user's own scope
  (what an admin attached earlier stays). On the Domains page registrars,
  import, all-domain DNS checks and the SSL queue are full-access only.
- **Campaigns "Selected" may now create.** Such a user used to be unable to
  create a campaign at all; they now can, and own the result. The legacy
  "Own + Selected" level is shown as *Full + Selected* — the same thing.
- **The traffic and postback logs follow the campaign scope**; the
  tracker-wide logs (S2S, system, audit) are empty for a user limited to
  selected campaigns. Previously such a user read every campaign's clicks.
- **Offers and Landings: the row of group pills is gone**, the type pills
  stay. With groups now the unit access is granted by, a pill per group did
  not scale; the group select above the table does the same job.

### Fixed
- **The Update page can now confirm an update that landed behind a proxy
  timeout even when the push carried no version bump.** `check_update`
  reports the installed git commit alongside the version, and the 524
  re-check confirms on either changing — a pre-release push keeps the
  version identical, so before, the page always ended in the raw "Request
  failed with status code 524" error after a successful update. The error
  text also duplicated its message ("524: Request failed with status code
  524"); it doesn't anymore.
- **A deleted account kept working until its session expired**, and a
  demoted admin kept admin rights for as long. Every request now checks the
  account still exists and takes the role from the users table.
- **The archive ignored campaign scoping**: a user limited to their own
  campaigns could list and restore everyone's archived ones.
- **`check_ssl_status` could answer 500** ("undefined function") when a
  domain is not behind Cloudflare — the SSL helper was never loaded on that
  path.
- **Panel updates no longer race or look lost behind a proxy timeout.**
  A slow update cut by the proxy (Cloudflare 524 cuts the answer at ~100s
  while PHP keeps working) invited a second button press; two concurrent
  updates then raced on git, on the schema migration and on the pre-update
  database snapshot — the exact mix that corrupted one production database.
  Now `run_update` takes an exclusive lock and answers "already running",
  the geo-databases directory stopped appearing in `git status` (it made
  every update stash gigabytes of database files), and on a network error
  the Update page itself re-checks the installed version and reports the
  update that did land.

## [1.9.4] — 2026-11-15

### Fixed
- **A conversion reported while its click was still in the spool was lost.**
  A click whose INSERT hits a locked database goes to `var/spool/clicks.log`
  and lands within a minute; a postback (or a thank-you pixel) for it in that
  window got `404 Click ID not found` and nothing was recorded. Now, when the
  spool holds anything, the postback is parked in the incoming postbacks log
  as *Waiting for click* and answered `200` — only after the parked row is
  durably written, otherwise `503`. The spool cron replays it through
  `postback.php` itself once the click lands, so status mapping, attribution,
  CAPI and outgoing S2S postbacks are exactly those of a live postback. The
  conversion is stamped with the time the postback was **received**;
  duplicates still produce one conversion; a delayed postback never rolls
  back a newer status (it is closed as *Superseded*); a postback whose click
  never arrives is closed as *No click found* after two hours. With an idle
  spool an unknown subid is still an honest `404`. Migration 80 adds two
  small partial indexes for the queue.

### Added
- **Mobile operator and connection type.** The *Connection type* stream
  filter, which had no data source and always abstained, now works, and a
  new *Mobile operator* filter joins it. Both read from what the operator
  installs under **⚙ → Geo Databases**: a commercial IP2Location BIN that
  carries mobile carrier / usage type / net speed, or an uploaded
  mobile-operator list. The click stores `carrier` and `connection_type`
  (migration 80); both are shown in the click details and available as
  report groupings. Without such a source nothing changes: the filters
  abstain as before.
- **Upload of the Orbitra database files** (geo, bots, mobile
  operators) through the same upload control, as `.zip`, `.gz` or unpacked,
  recognised by content rather than by name. An uploaded geo file takes
  priority for country / region / city / ISP; an uploaded bot list counts as
  a blocklist hit in the bot filter and the cloak. Orbitra neither ships nor
  downloads these files — where they come from and whether you may use them
  is on whoever uploads them.
- **Install a database from a link.** The upload block in
  **⚙ → Geo Databases** gains a URL field: paste a direct link, and the
  panel downloads the file server-side — the browser upload limit does not
  apply, and the geo zip is ~200 MB — unpacks `.zip` / `.gz` on the fly and
  installs whatever the content turns out to be. Each Orbitra database row
  keeps a single *Install* / *Update* button that re-downloads its
  remembered URL (the project's own site is the built-in hint).

### Changed
- The top bar keeps its full layout up to ~1650px-wide windows before
  switching to icons (shipped right after v1.9.3 without a version bump).

## [1.9.3] — 2026-11-14

Bugfix release: the domain form no longer goes blank, and the top bar now
fits every window it serves instead of a fixed 1280px assumption.

### Fixed
- **White screen in the domain form when entering a custom SSL certificate
  or key path** (#19). The warning icon under the path fields used
  `AlertTriangle` without importing it from `lucide-react` — a leftover
  from when custom SSL support landed (August), crashing the page with
  `AlertTriangle is not defined` the moment either field was filled. The
  icon exists in lucide (alias `TriangleAlert`) and works in ~20 other
  files; only the import was missing. A scan of the other components found
  no more such cases.

### Changed
- **Navbar picks one of three layouts by measuring, not by breakpoint.**
  The hamburger used to appear at `xl` (1280px) while the full row with
  Russian labels needs ~1700px, so on 1280–1700px windows Domains, the
  gear menu, the theme toggle and the profile sat off-screen. Now the bar
  measures its own rows (which depend on the locale, the user's
  permissions and the username) and steps through: full (icons with
  labels) → icons-only (the active tab keeps its label, the rest show
  theirs on hover, the icons spread over the free space) → the drawer
  (always below 768px). The Landings icon changed from `Globe` to
  `LayoutTemplate` so it no longer duplicates Domains.

## [1.9.2] — 2026-11-12

Dashboard chart rebuilt around real values: every metric card can be drawn,
each family of metrics on its own auto-scaled axis, with per-user colours.

### Changed
- **Dashboard chart shows real values instead of "percent of the first
  point".** Every non-money series used to be divided by its own first
  non-zero bucket, so 22 offer clicks could sit above 28 clicks and the
  "Scale (%)" axis described nothing. Now clicks, unique clicks, offer
  clicks and bots share the left axis in real numbers (auto-scaled from 10
  to millions, `1.2M`-style ticks), money stays on the right axis, and
  conversions/leads/sales, ROI, rates and unit prices are drawn in their
  own scale, exact values in the tooltip. All lines are solid by default;
  bars / dashed / dotted are a per-metric choice. When profit goes negative
  both visible axes share one zero line.
- **Every metric card can be drawn on the chart** — 28 instead of 11. Leads,
  sales, bots, CR, CPA, CPC, CPV, CPL, CPS, EPC, EPV, approve %, LP CTR,
  bot % and the confirmed revenue/profit/ROI were cards only; the
  COD / Nutra preset could draw a single line (cost).
- Tooltip shows the change against the previous hour/day/month next to
  counts and money (`Clicks: 28 (−22%)`).
- The legend shows each series the way it is drawn (solid, dashed, dotted,
  bar), and an empty chart says how to add a series.

### Added
- **Chart colours and line styles in the dashboard gear menu**, saved to the
  signed-in user's profile on the server (`action=dashboard_chart_prefs`,
  table `user_dashboard_prefs`, created on first use — no action needed on
  existing installs). Per metric: a swatch palette, a custom colour and a
  line type (solid / dashed / dotted / dash-dot / bars). One-click
  **colour-blind friendly** preset (Okabe–Ito palette, every metric a unique
  colour + line type pair) and **Reset to theme colours**. The glow under an
  active metric card takes the colour of its line; the card itself stays in
  the theme's colours. All 7 locales.

### Fixed
- Hours/days that have not happened yet were drawn as zeros, so "today",
  "this week" and "this month" always ended in a fake collapse. The line now
  stops at the current bucket.
- `last 7 days` / `last 30 days` / `this week`: the chart started a day later
  than the cards and dropped the oldest day the cards were still counting.
  The axis now starts on the same anchor day as the click filter.
- Chart axis labels (weekdays, months) were hard-coded in Russian for every
  panel language; they are formatted in the user's language now.
- Curves no longer overshoot between points (a line could rise before the
  hour that actually had the data, or dip below zero).
- ROI without spend is a gap, not a 0 % point.
- A day with zero revenue drew fractional money ticks that all rounded to
  integers (`1 1 1 0 0 0`); the money axis now shows a clean 0 and 1.
- Finance masking: `profit_confirmed` and `roi_confirmed` reached users whose
  revenue is hidden (dashboard metrics API). They are masked like the rest
  of the revenue family.

## [1.9.1] — 2026-11-12

### Added
- Affiliate network editor: **"Count every deposit separately (RevShare, repeat deposits)"** checkbox under the Postback URL. It adds or removes `&tid=` and explains what to put there: with a per-deposit transaction ID every deposit on a click is its own conversion (reports show the sum), and a re-delivered postback with the same `tid` updates its row instead of counting twice. All 7 locales.
- Postback page: a hint under the "With TID" example with the same $20 + $30 + $50 = $100 explanation.
- Docs: *Several deposits on one click (RevShare)* section in the Postbacks guide (EN/RU).

### Fixed
- Wording of the "With TID" example label in de/fr/uk/zh.

## [1.9.0] — 2026-11-06

Cloaking: SEO-shield mode for search bots, the Chrome prefetch-proxy
exemption rebuilt on the proxy's own geofeed, a traffic-advice opt-out,
and two new partners on the wall.

### Added
- **SEO-shield mode: verified search bots see the money page**
  (Settings → Bots → Search engines (SEO)). A claimed
  Googlebot/Google-InspectionTool/Bingbot/YandexBot is verified by the
  engine's PUBLISHED IP LIST first (common-crawlers.json / bingbot.json,
  downloaded by the `ipranges` cron — Google's own recommended method, no DNS
  on the click path), then by reverse+forward DNS gated on the engine's ASN.
  A verified crawler gets the money page and bypasses geo/device targeting
  and the JS challenge (Googlebot legitimately crawls from US IPs); a claim
  that matches neither list nor ASN is the new hard signal
  `spoofed_search_bot`. The ASN gate also closes the slow-PTR DoS vector on
  the DNS path, and DNS verdicts (positive and negative) are cached on disk
  for a day — PHP-FPM wipes statics per request.
- **Referral source rule (soft signal).** Per-stream "From search only" in
  the cloak card: a referer outside search engines adds the soft signal
  `non_search_referrer` — it needs a second soft signal on medium and acts
  alone on high. Deliberately soft: a missing referer is also a bookmark,
  and a hard rule is what comparative cloaking detection looks for.
- **Opt out of the Chrome prefetch proxy (traffic-advice)** (Settings → Bots
  → Search engines (SEO)). Publishes `/.well-known/traffic-advice` with
  `disallow` for `prefetch-proxy`: Chrome loads the page from the visitor's
  own IP, so clicks keep their real geo and a prefetched KClient landing's
  click is no longer lost. nginx routes the path past the dotfile deny; the
  generator for static sites got the same option
  (`TrafficAdvice: disallow` in `tracker.txt`).
- New partners on the Feedback page: **Loopway** (proxies for media buying,
  20% off with code ORBITRA20) and **ZikCards** (US virtual cards for ad
  spend, $2 off the first card with code OPENGSC) — all 7 locales.

### Changed
- **The Chrome prefetch-proxy exemption now uses the proxy's own geofeed and
  requires the `Sec-Purpose: anonymous-client-ip` marker.** The previous
  feed pair (Google's user-triggered fetchers) was too broad: it also covers
  e.g. the Translate proxy, whose "visitors" are moderators — they arrived
  with an ordinary browser UA from Google IP space and slipped past the
  datacenter verdicts. Now: geofeed IP + unforgeable header, both required;
  the geofeed's country row feeds geo targeting for such requests.
- **kclient.php forwards `Sec-Purpose`** to the tracker so server-side
  landings classify prefetch-proxy hits correctly.

### Fixed
- **`bot_search_verify_money` was not in the global_settings whitelist**:
  the panel said "Saved" but the key was dropped on write and the toggle
  reverted after reload.

## [1.8.9] — 2026-11-04

The MCP stream-schema fix, the CRM phone upgrade and the LeadForge docs.

### Fixed
- **Streams created over the API/MCP showed no offer in the editor.** The MCP
  tool schema declared `schema_custom` as an array, so AI clients wrote a bare
  list of offers (`[{"id":170,"weight":100}]`) instead of the object the
  tracker uses (`{"offers":[...]}`). Clicks still worked (the redirect fell
  back to `streams.offer_id`), but the editor reads `schema_custom.offers`
  and showed an empty list — and offers added in the panel were lost on save,
  because named keys set on a JS array vanish in `JSON.stringify`. The MCP
  schema (Node server and `mcp/tools.json`) now describes the object;
  `save_campaign` turns a bare list into `{offers:[...]}` and stores an empty
  schema as `{}`; the editor reads both shapes, and a redirect stream with no
  offers list shows the `offer_id` it actually sends traffic to.

### Added
- **CRM phones follow the LeadForge geo rules.** Contact dial codes come from
  the same SSOT `geo_rules.json` the builder uses, and numbers are validated
  against the strict E.164 pattern of the selected country instead of one
  loose global regex (core/CrmVault.php).
- **LeadForge UI speaks all 7 panel languages** — the build console and the
  action buttons were Russian-only; the last fallback-only interface keys are
  defined in every locale, so nothing renders through a Russian fallback any
  more.
- New partner on the Feedback page: **Zooproxy**, with a 50%-off invitation
  code (all 7 locales).

### Docs
- **LeadForge and CRM beginner guides** (EN/RU, docs/guide-leadforge.md,
  guide-crm.md and docs/ru/) with screenshots.
- **Sizing table and a Keitaro comparison** derived from the 3.9M-click load
  test (README EN/RU).
- docs/index.md and docs/ru/index.md state the version they are current for;
  cli/wiki_sync.py warns when they drift from version.json.
- Tests: tests/stream_schema_custom_test.php,
  tests/leadforge2_test.php. No schema changes.

## [1.8.8] — 2026-11-03

Bug hunt from the documentation sprint: six fixes found while writing the
beginner guides, and the guides themselves.

### Fixed
- **Campaign report crashed to a white page** (since v1.7.1). The
  revenue-attribution banner's `useEffect` sat above the `dateFrom`/`dateTo`
  state it depended on — the deps array hit the temporal dead zone and the
  whole report overlay threw on every open. The effect now lives below the
  state it reads.
- **Margin always 0.00%.** The profitability column was rendered but never
  derived: report rows, the report TOTAL row and the campaigns-list TOTAL
  all showed zero. All three now compute profit ÷ revenue (rows already had
  the pieces; the aggregates were missing them).
- **Postback key rotation stranded affiliate networks.** Networks store
  their Postback URL with the key substituted; changing the key in Settings
  left every stored URL on the old key, so the link copied for the affiliate
  manager silently never fired. Both settings writers (`global_settings`,
  `save_settings`) now rewrite the `/{key}/postback` segment in every stored
  URL (core/postback_key.php), leaving look-alike keys untouched.
- **First-run wizard vs. reality.** The wizard hinted "minimum 6 characters"
  while the server requires 8, and the server's rejection came back in
  Russian even in an English/German/etc. interface. The wizard now checks
  for 8, and `setup_first_user` returns machine codes
  (`password_too_short`, …) that the frontend maps to localized messages.
  README (EN/RU) said 6 too — fixed.
- **Stale metric hints after the Keitaro-style click counting (v1.8.5).**
  EPC/CPC tooltips still said "per LP click"; the "Exclude Safe Page"
  toggle hint claimed safe hits never count as clicks (they do now, being
  visits to the campaign link). Reworded in all 7 panel languages, and the
  reports/cloaking docs say the same.
- **`?tab=media` / `?tab=push` deep links opened the dashboard.** Gallery
  and Push base were missing from the tab normalizer, so their deep links —
  and the restore after a reload — collapsed to the dashboard.
- **Dashboard Sources block showed 0 uniques.** The `traffic_sources`
  listing never computed `unique_clicks`; it now reports distinct IPs next
  to raw clicks.

### Added
- **17 beginner guides, English and Russian** (docs/guide-*.md, docs/ru/):
  first campaign step by step, domains, offers & affiliate networks,
  postbacks, streams, filters, cloaking, landings, PWA, pushes, gallery,
  creatives, geo databases, MCP — plus a 93-column metrics cheat sheet with
  formulas taken from the code, and an abbreviation glossary (CPA, RS, FTD,
  BL, COD, approve, hold, cap, EPC, ROAS…). Screenshots (webp, EN + RU
  interfaces) live in docs/images/guides; cli/wiki_sync.py maps them to the
  wiki's raw host so they render inline.
- Regression test for the batch: tests/postback_key_rotation_http_test.php
  (wizard error codes, key rotation rewrite on both writers, source
  uniques). Suite: 146/146.

No schema changes.

## [1.8.7] — 2026-11-02

### Added
- **Clickable dashboard data blocks.** A row in the *Campaigns / Offers /
  Landings / Sources* top-10 blocks now opens that entity's settings — the
  Keitaro habit the hover styling always promised but never delivered.
  Campaigns land straight in the multi-tab campaign editor; offers, landings
  and sources land on their page with the editor already open, and a PWA
  landing opens in its own constructor rather than an empty plain editor.
  The jump is permission-aware: a read-only user gets the plain list page
  instead of a form every save on would 403. A hover hint ("Open settings")
  ships in all 7 panel languages. Frontend only, no schema changes. See
  [docs/reports.md](docs/reports.md).

## [1.8.6] — 2026-10-31

### Added
- **Import from Binom (v2 Public API).** Admin → Migrations pulls affiliate
  networks, offers, landings, domains, traffic sources and campaigns with
  their whole structure (default paths → fallback streams, rules → filtered
  streams, direct-URL offers → real offers with weights) straight from a
  live Binom tracker — no dump file. Connection test with entity counts,
  dry-run preview, idempotent re-runs via `binom_id` columns (schema 79),
  and an import report that names everything that could not travel exactly
  (unmappable rule criteria, SMART hide-referrer, `markAsBot`). The tracker
  URL and API key are entered per import and never stored; every request
  re-checks the host against private/reserved addresses (SSRF). See
  [docs/binom-migration.md](docs/binom-migration.md).

### Fixed
- **Replays: the schema drift behind the panel 500s.** Installs that ran a
  pre-1.8.1 recordings build carry a `session_replays` without `campaign_id`
  — and the index DDL naming that column aborted the whole schema function,
  was swallowed, and left the table without its later columns too, so every
  `action=replays` call died on `no such column`. The self-heal now runs
  strictly columns-before-indexes, carries `campaign_id` in its ALTER list,
  runs the ALTERs on a dedicated connection, swallows only genuine
  duplicates, and records a failure's reason in system_logs (which is exactly
  how this root cause was finally seen). Migrations 76/78 no longer stamp
  the version over a failed DDL.

### Removed
- The October 2026 security banners (php2shell, system-package digest):
  ten days past disclosure, fresh installs ship current packages, and
  distro backports made the version-only verdict cry wolf at freshly
  patched servers. The updater's PHP advisory in the update report stays.

## [1.8.5] — 2026-10-29

### Changed
- **Clicks are counted the Keitaro way again: every visit to the campaign
  link is a click.** Since 7c7a428 `clicks` held only the visits that reached
  an offer, while Unique clicks still counted every visit — so the dashboard
  could read *27 clicks / 82 unique*, a 296 % unique rate. Clicks are now all
  hits (fallback, action and bot-filter streams included); unique clicks are
  a subset of them. The offer funnel keeps its own columns (Offer clicks,
  LP clicks). Applied to the dashboard cards, campaigns, offers, the report
  builder and the frontend totals rows.
- **EPC and CPC divide by clicks**, as in Keitaro (revenue ÷ clicks,
  cost ÷ clicks), instead of by LP clicks when a landing was in the chain.
  CR was already conversions ÷ clicks — with the click count above it now
  matches Keitaro too.

### Fixed
- **The dashboard chart shows only the metrics picked in dashboard settings.**
  A series whose card was hidden stayed on the chart with no card left to
  click it off; a metric switched on in settings now appears on the chart
  right away. Cards the chart cannot draw (CPA, EPC…) no longer pretend to be
  toggleable.
- **The in-panel updater again reports success after a good update.** v1.8.4
  dropped the success response while inserting the nginx self-heal step, so
  every successful update answered with an empty body and the panel showed
  the generic «Ошибка обновления» — the update itself always went through,
  only the report was lost (together with the PHP security notice it carried).

### Added
- **Custom JS-challenge preloader
  ([#18](https://github.com/fenjo26/Orbitra.link/issues/18))** — the loading
  page shown while the active browser verification runs is now its own
  per-stream setting (`js_challenge_html`) in the campaign editor's cloak
  card: the built-in page, or your own HTML with a ready spinner template
  and a live preview. Independent of the Safe Page; campaigns that reused
  `safe_html` keep their look until they configure a preloader. The
  verification probe is injected automatically and stays untouched.
- **"Offer clicks" (Переходы на оффер) on the dashboard** — a card, a
  settings checkbox and a chart line: direct-to-offer hops plus completed
  landing → offer transitions, the funnel that left `clicks` when clicks went
  back to counting every visit.
- **The dashboard chart runs the same SQL as the cards.** Cost was hard-coded
  to 0 on the chart (so Profit and ROI lines were wrong), conversions came
  from the per-click flag instead of conversion events, and clicks were
  counted differently from the card. The *This year* view also grouped by day
  under a 100-row limit and kept only the last day of each month.

## [1.8.4] — 2026-10-28

### Security
- **The generated nginx vhost no longer uses the `alias` directive.** The
  October 2026 nginx advisories (rated up to CVSS 9.2 — worker crashes and,
  in some cases, code execution) listed `alias` among the affected
  directives. Both locations that used it now resolve through `root`:
  - `/_internal_assets/` (landing asset delivery over X-Accel-Redirect) maps
    onto the app root through a self-pointing symlink
    `/var/www/orbitra/_internal_assets -> .` that ships with the checkout and
    is verified (and repaired) at request time by `core/accel_symlink.php`.
    PHP emits exactly the same URIs it always did, so a half-updated box —
    new code with the old nginx config, or the reverse — keeps serving assets
    (PHP streaming is the fallback, as before).
  - `/frontend/dist/` uses `root` directly (the URI prefix already spells the
    on-disk path).
  - The root wrapper's allowlist (`cli/orbitra-install-nginx-conf`) no longer
    accepts `alias` at all; `tests/nginx_install_wrapper_test.php` now feeds
    it as a rejected directive.
- **Existing installs are hardened automatically.** The in-panel updater now
  regenerates `/etc/nginx/sites-available/orbitra` right after a successful
  update and reloads nginx through the same verified path a domain save uses
  (root wrapper or legacy sudo, `nginx -t`, rollback on a bad config — no new
  privileges). If the rewrite fails on some host, the old config stays in
  place and the update output names the manual command
  (`sudo php cli/nginx_sync.php`).
- **Security digest banner** — a new dashboard banner (next to the PHP
  advisory one) about the OS-package half of October 2026: the nginx package
  itself, the kernel and the CA trust store, which the panel cannot update
  for the operator. It reads `nginx -v` when a shell is available and hides
  itself on a fixed build (≥ 1.31.7 mainline / ≥ 1.30.6 stable); dismissible,
  because distro builds backport fixes without changing the version number.
- The advisories themselves live in the **operating system packages** —
  `apt update && apt upgrade` and a reboot remain the operator's step. The
  tracker is not exposed to the PostgreSQL / Redis / Node.js items of the
  same digest: PHP + SQLite, no Node.js on the server.

### Added
- `api.php?action=security_digest` — the nginx package status behind the
  banner (local facts plus one `nginx -v` probe; no network, no state).
- i18n: the banner's strings in all 7 locales.

### Tests
- New `tests/nginx_alias_free_test.php` (no `alias` anywhere in the generated
  vhost, the wrapper accepts the alias-free config, the symlink helper
  creates / is idempotent / repairs a zip artifact / leaves a real directory
  alone) and `tests/security_digest_status_test.php` (version comparison).
  The extracted-function fixture of `tests/lp_offer_macros_test.php` now
  loads `core/accel_symlink.php`. Suite: 144/144.

## [1.8.3] — 2026-10-26

### Added
- **Session recordings for whole sites (organic traffic).** A campaign-level
  switch (campaign → Integrations → Session recordings) records sites that
  are not landings: SEO / direct / social sites with `tracking.js` on every
  page. A visit is recorded across pages — page transitions in the player,
  the entry and last page plus a page counter in the recordings list, and a
  click heatmap **per page** (a page selector switches both the points and
  the background frame). New list filters: campaign, traffic source
  (Google / Bing / Yandex / social / direct, derived from the recorded
  referrer), page substring (entry or last page) and *multi-page only*. The
  campaign switch also covers clicks reaching a landing without its own
  recording settings; a landing the operator has ever configured for
  recordings keeps full control of its clicks (off means off).
- **One click per visit** — opt-in (`Multi-page site: one click per visit`
  in the campaign card). `tracking.js` remembers its click in localStorage
  and sends `?_subid=` on the site's internal pages; Click API v3 answers
  with the same click — no new clicks row, no re-rotation, the signed offer
  transition rebuilt — so a visitor browsing the site is one click and one
  recording instead of one per page. Guards, so a paid click is never
  swallowed: the client glues only same-site referrers within 30 minutes
  (the stamp refreshes while the visitor stays), the server re-checks the
  ad markers (`fbclid`, `gclid`, `ttclid`, `msclkid`, `wbraid`, `gbraid`,
  `dlclid`, `utm_*`, `sub_id_N`, `ad_id`, `adset_id`, `campaign_id`) against
  the remembered click's parameters — new or changed values register a fresh
  click, identical values (a site propagating its own markers) still glue —
  and the whole mechanism is off by default, so an update changes nobody's
  numbers until the switch is ticked.
- **Cookie-consent mode for recordings (EU sites).** `Start only after
  cookie consent` in the campaign card: until the site's banner calls
  `OrbitraReplay.consent()`, nothing is written — not even heatmap clicks.
  `tracking.js` ships an always-present stub, so the call is safe on every
  page and for visitors that are not recorded; the recorder replaces it with
  the working implementation and polls the consent key, so consent given via
  the stub (or written directly as the localStorage key
  `orbitra_replay_consent=1`) starts recording on the current page.
  `OrbitraReplay.revoke()` withdraws consent and stops recording on the fly.

### Changed
- Heatmap points carry their own page path (the recorder sends it with every
  click), so a late batch from the previous page can no longer land its
  clicks on the new page's map.
- Session-continuation window follows the campaign's `uniqueness_hours`
  (24 h by default, capped at 7 days).

### Migration
- 78: `replay_campaign_settings` (the campaign switch: enabled, sample,
  window, consent, session_continue) and the multi-page columns
  (`session_replays.entry_url`, `session_replays.pages`,
  `replay_clicks.campaign_id`, `replay_clicks.page`). The DDL self-heals on
  every panel API call, as before.

### Tests
- `tests/session_continue_test.php` (new): fresh registration, same-click
  continuation, the ad-marker rules (a different `fbclid` and a changed
  `sub_id_N` register anew; the same value glues), the opt-in switch off
  ignoring `_subid`, foreign-campaign / stale / bot ids, the rebuilt offer
  transition. `tests/session_replay_test.php` §11: campaign-level arming
  with the consent flag, landing precedence, multi-page ingest
  (`entry_url`, `pages`, per-page heatmap points), campaign heatmap with the
  page filter, list filters (page, entry page, pages ≥ N, source) and the
  campaign config save round-trip.

Docs: `docs/session-recordings.md`, `docs/ru/session-recordings.md`.

## [1.8.2] — 2026-10-26

### Added
- **Browser check — bots, VMs and emulators caught by contradictions in the
  browser.** ⚙ → Settings → Bots gets a *Browser check* card with four modes:
  Off, Observe only, Soft (recommended) and Strict, each with its risk spelled
  out. A small collector (`/bc.js`) reads what the browser reports about
  itself — WebGL renderer, platform, touch support, Client Hints, timezone,
  language, window — and the server looks for contradictions. Hard evidence
  (Soft and Strict act on it): browser automation, a software / VM GPU
  (SwiftShader, llvmpipe, Basic Render Driver, VirtualBox, VMware), a phone
  User-Agent on a desktop platform, a phone without touch, Client Hints
  "not mobile" for an Android phone. Indirect signs (Strict only): timezone
  of another country, JS language vs Accept-Language, Android on x86, a
  desktop platform spoof, a zero-size desktop window. Real phones —
  including the FB / Instagram / TikTok in-app browsers, whose WebViews report
  a zero outer window — raise nothing; a missing signal never counts. In a
  cloak stream with the JavaScript check on, the signals ride the existing JS
  step as `_ocb` and a browser the mode acts on gets the safe page before the
  money page, with `bc_*` cloak reasons; everywhere else (landings, external
  pages via `tracking.js` / `kclient.js` / `kclient.php` →
  `browserCheckScript()`) the landing posts them to
  `POST /pixel.gif?action=bc` (HMAC-signed) and the click is marked
  `is_bot`, with no extra hop for anyone. The fingerprint is never used for
  uniqueness — identical phones share it — and is kept only as a diagnostic.
  The click card gets a *Browser check* section (verdict, each sign with its
  detail, GPU, platform, timezone, where it was checked); the card shows
  7-day stats and the most frequent signs; a cloak stream can opt out
  (*Browser check: Off for this stream*). Fresh installs start in Soft;
  installs updated to this version start Off and admins see a one-time
  banner (*Turn on soft mode* / *Learn more* / *Not now*), so an update never
  changes routing by itself. Migration 77 (`click_browser_checks`,
  `browser_check_mode`, `browser_check_offer_pending`). Test:
  `tests/browser_check_test.php`. Docs: `docs/browser-check.md`.

## [1.8.1] — 2026-10-26

### Added
- **Session recordings and click heatmaps.** Clarity / Webvisor-style replays
  of real visits on your landings, stored on your own server. Landing editor →
  new **Session recording** tab: the switch, the share of visitors to record
  (5 / 10 / 25 / 50 / 100 %, deterministic per click), the recording window
  (until switched off, 1 h, 24 h, 3 days, 7 days; recording stops by itself)
  and a daily size estimate from the landing's real traffic over the last
  24 hours. It saves with the landing's own Save button. Bots and safe-page
  visitors are never recorded: the server decides before the page ships, so
  they never even receive the recorder. ⚙ → Logs gets a **Session
  recordings** tab: filters by landing, period, device, minimum duration,
  went to offer, converted and rage clicks; sortable columns (time, visitor,
  landing, duration, clicks, scroll, outcome, size) and page-by-page
  pagination; checkboxes with bulk delete: the current page, picked rows, or
  every recording matching the filters across all pages (one click on
  *Select all N matching*); a player (rrweb) with click marks
  on the timeline, 1–8× speed and skip-inactivity; the traffic log's click
  card gets a *Session recording* button when that click was recorded. Per
  landing, a **click heatmap** (desktop / mobile, rage clicks ringed) drawn
  over the page's first frame from the newest recording, so no request
  reaches the live landing, and a **scroll map** from the dwell timer, which
  covers every measured visit, not only recorded ones. **Storage limits** are
  shared by all landings and shown wherever recording is switched on: keep
  1–30 days, at most 256 MB – 20 GB; when full, the oldest recordings are
  deleted first. Hard rails: 30 min / 5 MB per recording, no new recordings
  below 1 GB of free disk, armed rows that never got data are cleaned after
  2 h. Cleanup runs from the ingest path at most once a minute: no new cron,
  nothing to run on existing servers. Privacy: every form field is masked in
  the visitor's browser (the typed value never leaves the device);
  `orbitra-no-record` blocks an element, `orbitra-mask` masks its text. Works
  on uploaded and Show-HTML landings automatically, and on external pages via
  `tracking.js` / `kclient.js` / `kclient.php` (`$client->replayScript()`),
  all reading the Click API's new `info.replay`. The recorder is `/replay.js`
  (`@rrweb/record`, ≈25 KB gzip, built from `frontend/replay/recorder.js`
  with `npm run build:replay`); batches are gzip-compressed in the browser and
  posted to `POST /pixel.gif?action=rr`, accepted only for a click the server
  armed and only with its HMAC signature. Files live in
  `var/replays/<day>/<click>.ndjson.gz`. Migration 76 (`session_replays`,
  `replay_clicks`, `replay_landing_settings`). Test:
  `tests/session_replay_test.php`. Docs: `docs/session-recordings.md`.

## [1.8.0] — 2026-10-24

### Added
- **Push & pop network spend import.** Seven advertiser networks — AdMaven,
  PropellerAds, Kadam, Galaxion, HilltopAds, Adsterra, Clickadu — in a new
  "Push/Pop networks" card in ⚙ → Integrations, next to the Facebook /
  TikTok / Google cost cards: pick a network, paste the API key (Galaxion
  also accepts e-mail + password), "Check connection" shows the real balance,
  then spend syncs on a schedule or on demand. AdMaven, PropellerAds, Kadam
  and Galaxion report spend per campaign × zone (site); HilltopAds, Adsterra
  and Clickadu only per campaign — their zone endpoints return rows without a
  campaign id, so that spend spreads over the campaign's clicks and the
  connection card warns about it upfront. Zone rows attribute only to clicks
  carrying both the zone id and the network campaign id (bare zone ids are
  not unique across networks); zone spend with no such clicks sums onto the
  campaign's zone-less clicks — a missing zone macro no longer leaves one
  zone's spend overwriting another's. AdMaven always requests one day at a
  time (a week window no longer smears spend onto its last day), skipping
  campaigns a probe shows spent nothing. HilltopAds parses the real response
  shape (a list of rows per campaign), surfaces `status: "error"` bodies as a
  sync error instead of "no spend", and the connection check shows the actual
  balance. The campaign editor's Integrations tab now lists push/pop
  connections too — the filter used to admit only Facebook / Google / TikTok.
  New click parameter keys: `zone`, `zone_id`, `zoneid`, `sub_source_id`.
  Migration 72 (`cost_records.zone_id`). Tests: `tests/push_cost_engines_test.php`,
  `tests/push_cost_engines_more_test.php`.
- **Zone Killer — find and block zones that burn money.** A card on the
  campaign editor's General tab binds a push/pop cost connection and a rule:
  look-back window, minimum spend, and the kill conditions — zero conversions
  and/or ROI above a ceiling. Dry-run by default: candidates are listed with
  the same distributed cost/revenue the reports show, and the operator
  presses "Block selected". In auto mode `zone_rules_cron.php` executes
  candidates itself, capped per run, and notifies via Telegram. Blocking
  goes through each network's verified write API — AdMaven, HilltopAds,
  PropellerAds, Kadam and Galaxion; Adsterra and Clickadu have no zone write
  API, so their rules stay dry-run and the card copies the selected zones for
  a manual blacklist. Every block/unblock lands in an append-only journal
  with the metrics behind the decision. Migration 73 (`zone_rules`,
  `zone_blocks`). Test: `tests/zone_rules_test.php`.
- **Social link preview for campaigns.** A card on the editor's General tab:
  when enabled, a social or messenger preview bot hitting the campaign URL
  (facebookexternalhit, telegrambot, whatsapp, twitterbot and the rest of the
  preview fetchers — not search crawlers) gets a minimal og:* card with your
  title, description and image instead of the click flow; humans are routed
  exactly as always, with no delay. A one-time disclaimer records that
  platform rules on custom previews are the operator's responsibility.
  Migration 74 (`campaigns.preview_*`). Test: `tests/social_preview_test.php`.
- **Conversion popups — each campaign's own popup.** A popup with an offer
  button on your landings, configured on the editor's **Popup** tab (a dot
  on the tab while it is on): a readiness line that says in plain words
  whether the popup has somewhere to appear (with an *Open Integrations*
  button when it does not), a live preview, four steps — template (7
  vertical cards), text & amount, image, when to show — and an *Advanced*
  section (designs, animation, accent, languages, scroll depth, exit
  intent). Saves with the campaign's usual Save; a copied campaign carries
  its popup. **Settings → Plugins** is now the overview: campaigns with a
  popup (template, 7-day shows/clicks/CTR, *Configure* jumps straight to
  the tab) plus the template new popups start from. It appears wherever the
  visitor actually sees a page — tracker-served landings, "Show HTML"
  streams, external sites via `tracking.js` / `kclient.js`, and `kclient.php`
  now injects the popup itself with no line of code (sites running an old
  copy of the file need it updated once; the manual `popupScript()` call
  still works) — never on direct-to-offer redirects. Bots and safe-page
  visitors never load it at all (the server decides before a byte of popup
  code ships); the browser half additionally waits for the delay AND two
  distinct activity types, one of them pointer/touch — scroll or keyboard
  alone never qualify, same rule as the `pointer_activity` hint. The button
  is the signed `{offer}` transition, so a popup press completes the funnel
  like any CTA (and carries `sub_id_30=popup` for the network side). Texts:
  7 verticals × 11 languages with `{amount}` / `{currency}` / `{country}`
  macros resolved from the click's geo, amounts converted to the visitor's
  currency with "nice" rounding. Statistics from day one: `Popup shown /
  Popup CTR / Popup clicks / Popup closed / Popup conversions` in the report
  customizer and the `Popup variant` dimension (design × text). Upgraders:
  the old global switch is gone — if it was on, campaigns that relied on it
  become popup-on (migration 75); fresh installs start with popups off.
  Tests: `tests/conversion_popup_test.php`.

### Fixed
- **Conversion notifications no longer arrive twice.** Every postback used to
  fire the Telegram bot message, the channel alert rules and the panel push,
  even when it repeated a conversion already recorded with the same status — a
  network retry, or the thank-you pixel and the S2S postback reporting one
  conversion. Operators got two identical Telegram messages. Now a new
  conversion or a status change (lead → sale) notifies; a repeat is still
  stored and logged, but stays silent. The incoming-postback log also stops
  marking every fresh `tid` conversion as `updated`.
  Test: `tests/postback_notify_dedupe_test.php`.

### Removed
- Three legacy migration harnesses (`cf_accounts_migration`,
  `domains_migration_v23`, `settings_seed_v30_test`): their eval'd
  `config.php` block grows with every migration, so they had been fatally
  rotting since the PWA gallery seeding. The upgrade paths they covered are
  exercised by the current suite through the real `config.php`; the suite is
  139/139 green again.

## [1.7.7] — 2026-10-22

### Fixed

- 🛠️ **The PHP patch block is now paste-safe.** Pasting the v1.7.6 banner block as a whole died at apt's `Continue? [Y/n]`: the next pasted line (`systemctl …`) was consumed as the answer, apt read garbage instead of `Y`, printed `Abort.` and upgraded nothing — the resolution itself was correct (exactly the 11 installed php8.5 packages selected, everything else skipped; seen live on Ubuntu 26.04). The block now reads `NEEDRESTART_MODE=a apt install -y --only-upgrade 'php8.X-*'`: `-y` removes the confirmation, and `NEEDRESTART_MODE=a` answers the Ubuntu 22.04+ needrestart "which services should be restarted" dialog that would otherwise swallow the systemctl line. The updater notice and docs (EN/RU) carry the same form.

## [1.7.6] — 2026-10-22

### Fixed

- 🛠️ **The PHP patch command is now runnable as printed.** The v1.7.5 banner, updater notice and docs said `apt upgrade 'php*'` — but apt expands that glob to *every* php-named package in the Ubuntu archive (hundreds of PEAR/Symfony libraries, phpmyadmin and friends) and aborts in dependency resolution (php-apcu vs php-yac, php-imagick vs php-gmagick…) before upgrading a single installed package, so following the instruction patched nothing. Seen live on Ubuntu 26.04. Everything now prints `apt install --only-upgrade 'php8.X-*'` (the banner substitutes the actual branch; `--only-upgrade` touches only what is installed), and the restart line dropped `apache2` — it errored as "Unit apache2.service not found" on nginx-only servers. Docs (EN/RU) gained an explicit warning not to use the bare glob form.

## [1.7.5] — 2026-10-22

### Security

- 🛡️ **PHP interpreter advisory: CVE-2026-109618 / CVE-2026-109619 ("php2shell").** Two unauthenticated RCE bugs in PHP's request initialisation — public exploit, patched upstream on 2026-10-21 in 8.5.12 / 8.4.27 / 8.3.36 / 8.2.35 — affect every web-facing PHP application, a tracker included. The panel now judges the interpreter it runs on (`core/php_security.php`, exposed as `action=php_security`) and shows a red dashboard banner until the server reports a fixed version. The expandable instruction carries the branch-specific commands (`apt update && apt install --only-upgrade 'php8.X-*'` + PHP-FPM/web-server restarts), a note about distro backports (`apt changelog php-fpm | grep 109618` — which is why the banner is dismissible), the hosting-panel path (ispmanager and the like), and on EOL branches (8.1 and older, where no fix will ever come) the `sudo bash install.sh` PHP-upgrade path instead. Covered by `tests/php_security_status_test.php` (18-case version matrix).

### Changed

- 🔄 **The in-panel updater's PHP notice is advisory-aware.** The post-update message now distinguishes a merely old PHP (the soft 8.4+ hint, as before) from a vulnerable or EOL one (CVE numbers, exact commands) and writes a WARNING into the system log.
- 📚 `docs/deployment.md` / `docs/ru/deployment.md`: a *Security advisory* subsection under *Updating PHP* with both patch paths.

## [1.7.4] — 2026-10-20

### Security

- 🔐 **API keys no longer read secret settings in plain text.** `api.php?action=settings` called with an API key (MCP, scripts, integrations) now masks every credential — MaxMind licence, IP2Location token, VAPID private key/PEM, bot tokens, reCAPTCHA/Turnstile secrets, Cloudflare token and the like — as `********` plus the last 4 characters. The panel session still sees the real values. `save_settings` ignores a masked value posted back, so a read-modify-write through the API never overwrites a real secret with its mask; an empty value still clears a setting. `postback_key` and `vapid_public_key` stay readable. Covered by `tests/settings_secrets_test.php`.

### Fixed

- 🔔 **Operator pushes actually leave the server.** `AdminPushNotify` called the push sender without loading it: the *Send test* button died with a 500, and — worse — conversion pushes sent from the postback path failed silently inside its try/catch, so they never arrived at all. Only the digest cron happened to load the sender first. The class now loads its own sender on every path (api.php, postback.php, the Telegram funnel); a subprocess probe in `tests/admin_push_test.php` fails if the file stops being self-sufficient.
- 🍎 **macOS: a repeated notification no longer arrives silently.** Chrome on macOS shows a same-tag notification as a silent in-place update of the Notification Center entry — no banner, `renotify` notwithstanding. Every *Send test* used the tag `orbitra-test`, so from the second press on the pipe looked broken while the message was delivered. The panel service worker now closes the notification holding the same tag before showing (which also covers re-sent digests and repeated conversion postbacks), and each test push carries its own tag. The new worker activates after all panel windows are closed once.
- 🧭 **The mobile drawer grows an account block.** The avatar menu lives in the desktop-only bar, so an installed panel — which opens as a narrow window — had no way into Notifications or Profile without stretching the window. The burger menu now opens with the user, *Notifications* (→ *Push to your phone*), *Profile*, and — only when the browser offers it — *Install*.
- 🧹 Navbar: the duplicate *Notifications* entry in the gear menu is gone, and *Install app* moved from the top bar into the avatar menu (narrow bars stay clean; iOS keeps its guided steps from Notifications → Push).
- 📦 Release hygiene: the committed `frontend/dist` is again the local toolchain's output — a cloud-built bundle had slipped in after the release and would flip hashes on every rebuild.

## [1.7.3] — 2026-10-20

### Added

- 🔔 **Operator web push — notifications for you, not just your subscribers.** The panel installs as an app: when the browser offers it, an *Install* pill appears in the navbar (iOS Safari is guided through Share → Add to Home Screen). *Enable on this device* subscribes the browser through the panel service worker — the VAPID keypair is shared with the landing push base, and an admin can generate it right in the card, no detour to the Push page. Conversion pushes go out per postback with status/campaign filters (a subscribed user with no saved filters gets everything), and day/week/month digests arrive at the user's profile-local time.
- 📖 **The Notifications page.** Two subtabs: *Push на телефон* — personal, every signed-in user; *Telegram для команды* — admin-only, holding everything about where and what the admin bot writes: chats with per-chat toggles (conversions / day / week / month — the same columns `/notify` `/daily` `/weekly` `/monthly` flip), the one-time link code, the digest schedule and the channel rules. The bot *connection* (token, webhook/polling diagnostics) stays in Integrations with a link over. Entries: the avatar menu (which also grows Profile), the gear menu, a status card in the Profile, and a "these are landing subscribers" pointer on the Push page. Deep links `?tab=notifications&sub=…` work, including notification taps.
- ✈️ **Weekly and monthly Telegram digests** (migration 70): the last COMPLETE week (Mon–Sun) and month, titles carrying the dates. Sent Monday / the 1st at the chosen time in the first admin's profile timezone, once per window per chat (`tg_digest_log`), with catch-up after downtime; a chat enabled mid-week gets last week's digest once. `/weekly` and `/monthly` commands and inline buttons in all seven bot languages.
- 🎯 **Push tap-throughs.** A conversion notification opens the conversions view, a digest the dashboard; an already-open panel switches tabs in place via postMessage, a fresh window deep-links on boot.

### Fixed

- 📊 **Digest numbers now match the dashboard.** Weekly/monthly digests used to cover "period-to-date" but were sent at the period's very start (Monday evening showed Monday alone); they now summarise the last complete week/month. Windows are computed in the reader's timezone (push — the user's profile; Telegram — the first admin's; DST-safe), not UTC — for a UTC+3 operator the daily digest used to miss 00:00–03:00 local. Safe-page hits of cloaked campaigns are excluded (the dashboard's `orbitraSafePagePredicate`), in push, in the Telegram daily and in the periodic digests. The Telegram daily summary also sends at the admin's local time now, not the server's.
- 🔔 **Conversion pushes no longer overwrite each other** — every conversion carries its own tray tag (five conversions in a row are five notifications), digests have their own per-window slot.
- 👥 **Users page: the Created column showed `last_login`** — the admin saw their latest login instead of the account's creation date, and never-logged-in users showed a dash. Created is honest now, and Last login is its own column.
- 🔑 **"Remember me" on the login screen was a dead checkbox** — no state, never sent, and the session cookie died with the browser. Checking it now re-issues the cookie with a 30-day expiry and the idle limit honours it (TOTP step carries the flag too).
- 📦 Release hygiene: the committed `frontend/dist` bundle is now byte-reproducible from the committed source (the 1.7.2-class "fix in source, stale bundle" trap, caught before shipping).

## [1.7.2] — 2026-10-19

### Fixed

- 🔔 **Push base dialog actually fixed on installed panels.** The z-index/layout fix for the "New message" dialog went into 1.7.1 as source only — `frontend/dist` had been built half an hour earlier, so updated panels still showed the dialog under the navbar. Rebuilt the bundle; no other changes.

## [1.7.1] — 2026-10-19

### Added

- 💸 **TikTok spend lands by the ad account's own calendar day** (was UTC — for a UTC+3 cabinet about three hours of nightly spend carried the neighbouring day's clicks). Both OAuth flows pick the timezone and currency up from `/advertiser/info/`, and `php aggregator_cron.php --rematch --days=30` re-spreads stored history in place, without re-fetching anything from the platform.
- 🏦 **Agency commission, written into every import.** An agency (name, fee %, contacts) attaches to cost connections; `clicks.cost` carries spend WITH the fee from the first sync, `clicks.fee` carries the share, so ROI/CPC are honest immediately and changing the percent later never rewrites history. The Agencies tab compares them by spend, CPC, CPM and ROI; reports gain *Spend (cabinet)* and *Agency fee* columns in every grouping.
- 🏷 **Ad names, statuses and platform metrics in reports.** Grouping by ad/adset/campaign shows platform names instead of bare numeric ids, a status chip (DELETED, SYSTEM_STOP…), impressions, the platform's own click count, CPM, CTR — and **Click loss** = 1 − tracker visitors / platform clicks, the number that immediately exposes a cloaking or domain problem. A banner above the reports names the traffic source whose revenue cannot be tied to an ad id (an unreplaced `__CID__` / `{{ad.id}}` macro counts as missing) and jumps into its editor.
- 🎬 **Creatives library.** The gallery's new Creatives tab shows what your Facebook/TikTok ads actually run, with spend/revenue/ROI per period, a per-day series, the ads that ran each file with statuses and spend, near-duplicate families by perceptual hash (a draft you uploaded manually picks up metrics the moment an ad starts running it — no duplicate row), and your own tags. Files download in the background (mp4/webm up to 100 MB, signature-checked, through the connection's proxy), the daily metrics aggregate rebuilds after every cost sync, and everything surfaces where you work: campaign reports (a Creative grouping with previews), the campaign editor, the Ads Manager extension (lifetime CREATIVE ROI), the Telegram digest (top-3 / worst-3 + a burnout alert when ROI or CTR falls harder than the threshold on spend above the minimum) and MCP (`orbitra_creatives_top`, `orbitra_creative_detail`).
- 🎥 **Video upload in the gallery** — mp4/webm up to 100 MB next to the image types (10 MB), gated by file signature (`ftyp` / EBML) exactly like the creative worker; the Files tab and the media picker render playable previews.
- 🚪 **PWA landings auto-leave in-app browsers** (renderer v19+). Inside the Facebook/Instagram/TikTok webview a PWA cannot be installed at all, so the landing immediately exits: Android through an `intent://` into Chrome, iOS 17+ through `x-safari-https://` (older iOS keeps the instruction card). The escape URL carries the click id and the real browser continues the SAME click — no second click, no split funnel — and the funnel card shows the escape success rate. The builder also gains an RTL layout toggle and a poster **video** (from the media library) instead of a static image (renderer v20).
- 🔔 **Push engagement, honestly measured.** The service worker beacons the moment a notification is actually *shown* (`push_sends.viewed_at`), so *shown %* and CTR-from-views are facts, not inference. Conversions attribute to the push that earned them: within a configurable window (default 72 h) after the push click (or send), the last click winning, FTD = the subscriber's first deposit and repeats counted as re-deposits — the deposit stays attributed to the ad click too. `{offer.value}` / `{value1}` / `{value2}` macros resolve from the offer's per-country table (bonus / freespins / currency) by the subscriber's country, with a live preview in the message editor. Messages can send at the subscriber's local time, waiting out quiet hours (23:00–08:00 by default) instead of failing.
- 🧹 **FB comment cleaner.** Hides (or deletes) spam under your ad posts on a schedule: rule sets serve several FB connections, check stop words (whole-word mode — `кид` does not fire on `кидай мяч`), admin-only regexes (bounded subject + backtrack limit), links with a domain whitelist, contacts, emoji-only, char repeats and minimum length, all on normalized text (homoglyphs, leetspeak, zero-width). Exceptions always win, the page's own comments are never touched, dry-run and hide are the defaults, the journal has one-click Restore/Hide/Delete, and the worker auto-pauses on a >30% error rate or a Graph rate-limit code with a banner and a Telegram notice. Posts are discovered automatically from the ads' `effective_object_story_id` — nothing to configure.
- 🌐 **External PWA builders as stream targets.** A third-party service (PWA.Group, TSL.app or custom — the shipped catalog entries are templates to verify against the service's docs) rides the same weighted pool as landings, so the split gives "own PWA vs theirs" A/B in one funnel. The visitor returns to `/eflow/<campaign>?subid=&eid=`, the tracker stamps the install and continues to the offer, and conversions post back to the service with `subid` + `eid` through the reliable s2s queue. Campaign reports gain external installs.
- ✈️ **Telegram ad funnel on its own bots.** Ad visitors never touch the admin bot: funnel bots live in their own table, are polled by their own cron (`cli/tg_funnel_poll_cron.php`, works without a webhook/domain), and an offer of the Telegram type builds `t.me/<bot>?start=<subid>` links, hands out join-request invites, auto-approves the request and writes a `tg_join` conversion on the ad click. Partner postbacks without a click id (`tg_user_id` + `channel_id`) resolve through the last join binding. Channels are stored as numeric ids (`@name` never matched join updates — fixed).
- 📣 **Conversion alerts to Telegram channels** (through the admin bot): rule per chat with statuses, campaigns and an HTML template whose macros include the campaign, adset and ad names from the ad account; a Check button verifies the bot can post, a Test send previews the message, and a log keeps every delivery.

### Fixed

- 🔔 **Push base: the "New message" dialog no longer slides under the top navigation.** It was rendered inside the page with `z-50` while the navbar sits at `z-[1500]`, so on laptop-height screens the header and the Manual/On-event switch were hidden behind the menu. The dialog now portals to `<body>` above the navbar, is a little wider (900px), and keeps its title bar and Cancel/Save buttons pinned while only the fields scroll — nothing gets cut off at any screen height.
- 🖼 **PWA builder: the store-step preview actually shows the store.** Selecting the `store` step in the preview only logged the step id — the funnel overlays stayed on screen. Showing the store now hides every overlay and drops the flow-first gate, in the preview and in the constructor.

## [1.7.0] — 2026-10-16

### Added

- 📱 **Rich native install sheet for PWA landings.** The manifest now carries screenshots, a description, `id`, `lang` and `display_override` (renderer v17), so Chrome on Android (94+) and desktop (105+) shows a store-like install card with your screenshots instead of a bare icon-and-name prompt. Screenshots already in the builder are used as-is — every screenshot that passes Chrome's constraints (each side 320–3840px, side ratio ≤ 2.3) is declared, and existing landings regenerate their statics on the next view, no re-save needed. The builder's new **Install readiness** card shows live what the sheet will look like: icon, description, screenshot sizes (measured in the browser under the same rules the generator enforces), push keys and the bound domain.
- 🔔 **Push clicks are tracked, so push ROI is finally visible.** Tapping a notification beacons `kind=pushclick` from the service worker before the navigation leaves: the click row gains `push_clicks` + `push_click_at` (throttled to one count per 10 minutes, like reopen counting), the delivery row records `push_sends.clicked_at`, the Messages tab shows a **Push clicks** column with the click-through percentage, and the PWA funnel totals include the landing's push clicks. The `clicks.push_clicks` column had existed since migration 46 with nothing ever writing it.
- 🌍 **Geo and language targeting for push messages.** A message can be limited to comma lists of countries (ISO codes, matched against the subscriber's geo) and browser languages (2-letter codes matched by primary subtag — `en` matches a subscriber stored as `en-US`). Junk entries are dropped on save, never stored, and the filter applies both to "Send now" and to event-triggered sends.
- 🖼 **Banner image on notifications** — one field in the message form; Android Chrome shows it as a large picture, iOS ignores it silently.
- 🚪 **One-tap unsubscribe.** Every notification carries a localized "Unsubscribe" action button (baked into the landing's SW; iOS ignores actions — tapping the notification there still opens). It POSTs the browser's endpoint to the public idempotent `/push_unsubscribe` ingest, which sets `is_active = 0` — the keys stay, so the panel can re-activate. There is also a standalone public page `/push-unsubscribe?endpoint=…` (7 languages, Accept-Language aware): the deactivation sits behind a POST button, so a prefetched link never unsubscribes anyone.
- 📴 **A real offline page in the installed app.** Failed navigations serve a localized "No connection" card with a Retry button (renderer v18) instead of the stale cached store listing — the cached listing beaconed an outdated click id into the funnel and its CTA cannot work offline anyway.
- 🧭 **In-app browsers get guidance instead of a dead button.** Instagram, Facebook, TikTok and generic WebView visitors (and iOS WKWebView outside Safari) see a dismissible "open this page in your browser" card in the landing's own language; the funnel underneath keeps running — beacons and auto-redirect stay live for operators who prefer to send the visitor on.

### Fixed

- 🤖 **Android Firefox/Opera showed Safari install instructions.** Browsers without a native install prompt fell through to the iOS-only overlay — and with `ios_flow = default` the Install button did nothing at all there. The instructions overlay now carries both platform lists (CSS keyed on the UA sniff picks the right one), and `ios_flow` governs only the iOS list, as documented.
- 📨 **`/push_subscribe` answered an empty 200 through router.php** (Apache-style deployments): single-segment public paths were swallowed by the campaign-alias branch — the same class of bug `/crm-ingest` already documented. The push endpoints (`/push_subscribe`, `/push_unsubscribe`, `/push-unsubscribe`) now bypass the alias branch explicitly.

## [1.6.20] — 2026-10-16

### Fixed

- 🌍 **Geo Redirect, WordPress, Static site and App Config work for real visitors.** `api.php?action=detect_geo` and `?action=app_config` sat below the admin-IP allowlist and the login check, so every visitor without a panel session got `401 Unauthorized` — with no CORS header, which the browser reports only as "Failed to fetch". Both are now answered before any of that (`core/public_endpoints.php`), on every domain including tracking-only ones.
- ↩️ **Back Button Trap actually traps.** The Integrations page kept its own stale copy of the snippet that only reacted to a history entry marked `{trap:true}` — but Back lands on the entry *before* it, whose state is empty, so the handler never fired: the first Back press did nothing visible and the second left the page. Integrations now builds the widget with the same generator as the campaign editor (`utils/integrationSnippets.js`), so the two can no longer drift.
- ↩️ **The trap is armed by the visitor's first click / tap / key press.** Chrome, Edge and Safari skip history entries a page added before the visitor interacted with it, so a trap armed on load was ignored by the real Back button. Arming on the first gesture is exactly when browsers start honouring it; a second Back after the trap leaves normally (`location.replace`, no loop). The snippet and the panel say this in plain words, with how to test it.
- ↩️ **One return = one click.** The snippet used to `fetch` `click.php` and then open a campaign link that logged a click of its own — double counting, and from an https landing to an http tracker the fetch was blocked as mixed content anyway. Returns are now counted by the trap link alone, tagged `sub1=back_button`; an empty trap URL means this campaign's own link.
- 🖤 **Integration code is readable again.** The global `code` chip style painted a light pill behind every line of the dark code editor on the Integrations page.

### Changed

- 🧩 **Every code card on the Integrations page fills itself in.** Tracking Client (PHP/JS), Tracking Pixel and JS banner join the campaign picker (the token, the id and the campaign's own **https domain** go straight into the code — no more `CAMPAIGN_TOKEN` / `YOUR_ID`, and no bare `http://IP` that https landings refuse to load). WordPress and Static site get an App Config picker for `CONFIG_KEY`. When the panel itself is open over http or an IP, the card says so.
- 📝 **Clear descriptions everywhere.** Every card says what it does and where it goes — your own site, a landing on your hosting, or a landing uploaded to Orbitra (with where to paste it in the file editor, and that the tracking clients aren't needed there). Card subtitles, statuses and counters were hard-coded English; they are translated into all seven languages.
- 🧩 **Widgets on the Integrations page fill themselves in.** Countdown, Back Button Trap, Exit popup and the Geo / Device redirect scripts now open with a campaign picker: choose the campaign, copy, paste — no `YOUR_CAMPAIGN_ID` to edit by hand. Each card walks through it in three numbered steps and says where the code goes; custom texts, colours and delays stay in the campaign's Tracking tab.

## [1.6.19] — 2026-10-14

### Added

- ⏰ **Retention cleanup is scheduled for every install.** `install.sh` now adds the `cli/cleanup_cron.php` daily cron, and the update self-heal (`server_setup_status`) installs it for existing installs through the same idempotent marker pattern as the click-spool cron — until now the SystemSettings "log retention" / "archive retention" fields were saved on fresh installs while nothing ever purged, and the database grew forever

- 🌐 **Documentation is in English now.** The public repo's `docs/` tree is translated (the GitHub wiki publishes it — English page names via `cli/wiki_sync.py`), with the Russian versions kept in `docs/ru/` together with the internal Russian-only spec pages (ТЗ), which are no longer published to the wiki at all

### Fixed

- 📦 **The Keitaro dump command is back on the Migrations page.** A refactor (8d3bac8) dropped the server-side dump command together with the old steps, leaving scp commands that fetch a file nothing on the Keitaro server creates. Step 1 now shows the full command again — run it on the Keitaro server over SSH as root; it reads credentials from Keitaro's own `inventory.env`, works with a host or container MariaDB, dumps the settings tables only and refuses when none are found (identical to docs/keitaro-migration.md)
- 🔔 **The conversion-failure alert actually sends to Telegram.** `orbitraSendConversionAlert()` only wrote a log line while reporting success — a placeholder where the delivery should have been. It now sends through the panel's own bot (`core/telegram_api.php`) to every chat that turned conversion notifications on (`/notify on`); the cron's "Alert sent successfully" is finally true, and the log line stays
- 🔐 **Non-admins: `logs_param_keys` and `cohort` no longer 403.** Both actions fell into the resource-map's default-deny hole: a user with logs read access saw the traffic log fine but its parameter-column suggestions broke, and the Analytics cohort view was admin-only. `logs_param_keys` joins the logs read group, `cohort` rides the trends-style read whitelist (pinned by a RBAC test)
- 🗑️ **Dead "Update Costs" modal removed from the campaign editor.** Every input in it was uncontrolled and its Update button had no handler — including the "unique clicks only" checkbox that touched nothing. The working manual cost update (with the checkbox that does filter) lives in the Campaigns list and stays
- 📄 **`.env.example` stops telling people to copy it to `.env`.** PHP never reads that file; the variables belong in the PHP-FPM pool or the Apache VirtualHost. The file now says so, with concrete examples

## [1.6.18] — 2026-10-14

### Added

- 🛡️ **Opt-in: treat a hit in the datacenter/crawler IP ranges as a hard bot signal** (Settings → Bots, under "Datacenter & crawler IP ranges"; settings key `bot_iprange_hard_signal`, off by default). Until now an `iprange_datacenter` match was a soft signal: on medium (the Cloak stream default) it needed a second one, on low it was ignored. That is harmless for AWS/GCP/Azure, whose ASNs already give the hard `datacenter_asn`, but Meta (AS32934) and Telegram (AS62041) are not in `asn_blocklist.json`'s datacenter set — so a Meta/Telegram reviewer with an ordinary browser UA, coming from the provider's own published range, carried a single soft signal and reached the money page on medium. The same applies to installs without the GeoLite2-ASN database. With the box ticked, a range hit sends the visitor to the safe page at any sensitivity. Nothing changes for installs that leave it off; only admins can change it. The "Bot" filter stream is unaffected (it always runs on high). `CloakDetector::detect()` also accepts an `iprange_hard_signal` config override, mirroring `vpn_asn_signal`

### Changed

- The comments next to the range feed (`api.php` `bot_ips_feed`, `BotSettings.jsx`) said the `bot_ips` list only matches literal IPs; it has matched CIDR rows for a while. They now give the real reason the feed is not imported there: CIDR rows are scanned linearly, capped at 5000 per click

- 📚 **Documentation rebuilt as a wiki-ready `docs/` tree.** New pages (quick start, campaigns & streams, postbacks, costs, sources & networks, reports & logs, domains & SSL, Telegram bot, administration), rewritten index / features overview / architecture / REST API / cloaking / Keitaro migration / Cloudflare pages checked against the current code (schema 59, v1.6.17 — half of the docs were stuck on 0.9–1.5, with an `admin/admin` walkthrough and Docker instructions), `features.md` slimmed from a 260 KB version diary to a short overview with links (version history lives in CHANGELOG only), and six stale root files moved to `docs/archive/`. `cli/wiki_sync.py` publishes `docs/` as the GitHub wiki (36 pages, readable titles, sidebar, links rewritten); `cli/api_catalog.php` generates the API action list from the code (290 actions with their access level) and with `--check` verifies `docs/api.md` has not drifted

- 🤖 **`cli/add_antibot_stream.php`.** One-shot server script that adds an intercepting "Antibot" stream (Bot = yes → 404) to every active campaign that has none — Keitaro imports usually carry only a regular stream plus a fallback, and a fallback never intercepts a datacenter visitor an earlier stream already took. Dry run by default (lists the campaigns, writes nothing); `--apply` first writes a full DB copy (VACUUM INTO) and the inserted stream ids, `--rollback` deletes exactly those rows and nothing else. Existing streams are never touched. Run it as `www-data`

### Fixed

- 🧾 **The campaign click log still rendered the pre-1.6.17 format.** The "Click log" panel of a campaign (row action and editor) kept the old row: an unconditional "Money" badge, an always-visible "Verdict: —", no OS / browser / bot / domain / destination, no UTC on the time. It now shows the honest row the traffic log has: the stream that took the click ("EU (regular)"), OS and browser logos with the version on hover, the bot's name, IP and the click's domain, the real destination, UTC on the time hover — and the SAFE badge, verdict and reason chips only for clicks a cloak stream actually judged (`campaign_logs` attaches the parsed UA, destination and UTC time, as the traffic-log endpoint does). ISP / ASN / proxy stay visible for new clicks that carry them

## [1.6.17] — 2026-10-14

### Added

- 📱 **Click details: full device breakdown, Keitaro-style.** The click card now shows the OS with its version (iOS 26.6.2, Android 14, Windows 10/11), the browser with its version (Chrome (iOS) 154.0.8037.55), the device brand and model (Apple iPhone, Samsung SM-S918B), the in-app browser when the click came from Facebook / Instagram / TikTok / Messenger / Snapchat / Telegram and others, and the bot's name (bingbot, MJ12bot, GPTBot, curl…) in the previously always-empty "Bot / Scanner" row. It is parsed from the stored User-Agent when the card opens (`core/UserAgent.php`, ~16 µs), so it works for every click already in the database and adds nothing to the click path. Chrome's frozen parts (`Mac OS X 10_15_7`, `154.0.0.0`) and the reduced Android model `K` are shown as sent / left empty rather than guessed

- 🖥️ **Dashboard "Recent clicks", Keitaro-style.** New default columns: event ID, date and time, campaign, OS logo, browser logo, IP, destination. Hovering a logo shows the version (iOS 26.6.2, Chrome (iOS) 154.0.8037.55); in-app clicks show the app's logo (Facebook, Instagram, TikTok…) and bots a bot icon with the bot's name. A gear on the card opens the settings straight at the column picker; GEO, device type and the raw User-Agent remain available there. The old "OS" column was really the device type and is now labelled so. Saved column choices still equal to an old default move to the new one; customised ones are kept. Logos: Simple Icons (CC0)

- 📜 **Traffic log: OS and Browser columns.** Logo plus version text (iOS 26.6.2, Chrome (iOS) 154.0.8037.55, Facebook (Chrome WebView 120…), MJ12bot), full text on hover; on by default, removable in the column picker, also on mobile cards. A raw User-Agent column is available there too (off by default — it is wide). The CSV export gains `os` and `browser` (the stored family)

- ↔️ **Drag to reorder columns in Recent clicks and the traffic log; resize Recent clicks.** Same grip as the metric columns on Campaigns/Offers (`common/useColumnReorder.js`, one hook for both tables): drag a header by its grip to move it, drag its right edge to resize, double-click the edge to reset. Recent clicks keeps the order in the dashboard preferences and widths under `recent_clicks`; the traffic log keeps its order in the column list it already saved, so base and parameter columns now mix freely, and the CSV export follows the on-screen order. Turning a column on adds it at the end

- 🎯 **"Direction" shows where the visitor really went.** The traffic log, Recent clicks and the click card used to print the offer URL as entered (`…click?pid=15&offer_id=150`), without the network's `&sub1={subid}` and with macros unresolved, and showed nothing for bot clicks. Now: the URL the redirect actually used — offer + network params + the click's own id and parameters (`…offer_id=150&sub1=<click id>`, identical to the 302 `Location` in testing) — or what a non-offer stream did: `404 Not Found`, text, HTML, empty response, "to campaign #N", safe page. Rebuilt on read from the current offer/network settings (`core/ClickDestination.php`, one batched query per page), so it works for old clicks too
- 🌐 **Domain of the click** (migration 59, `clicks.domain`): the tracker host the click arrived on, as Keitaro's "Domain" — in the click card, as a Recent clicks column and a traffic-log column (off by default) and in the CSV. Written by the router and `click.php`; clicks from before the update and from the Click API have none
- 🔎 **Honest click card.** The stream that took the click is shown by name and kind — "EU (regular)", "Bots (fallback)" — which, with Direction, is the "why" for clicks routed by filters (Keitaro-style Bots/Antibot streams carry no cloak verdict). Uniqueness (campaign / stream / global) and the proxy flag are shown. Bots get their client as the browser ("curl 8.5.0", "MJ12bot 1.4.8"), and a stored `Unknown` reads in the panel's language instead of the English token

### Fixed

- 🍏 **Chrome, Firefox, Edge and Opera on iPhone were stored as Safari.** iOS browsers send `CriOS/`, `FxiOS/`, `EdgiOS/`, `OPiOS/` instead of `Chrome/`…, and the detector fell through to the `Safari/` token, so browser reports and stream browser filters counted them as Safari. They are now stored under their real family (existing clicks keep their old value). One detector serves the router, `click.php` and the Click API — which used to store `Unknown` OS and browser for every click

- ☁️ **"Cloaking: Route — Money" appeared on every click.** The card showed the cloak block whenever `is_safe_page` existed — and it is 0 on every click — so clicks no cloak ever judged read "Money" with an empty verdict. The block now appears only for clicks a cloak stream actually judged. In the traffic log, Route and Reason are hidden by default and come back automatically while the page holds cloak clicks (unless the columns were customised)
- 📡 **ISP / ASN / proxy type were stored only for cloak streams.** The geo lookup resolved them on every click (GeoLite2-ASN, IP2Proxy), but only a cloak stream wrote them, so every other click read "-". Now stored for every click in the router, `click.php` and the Click API; old clicks stay empty. Proxy type still needs an IP2Proxy database
- 🏷️ **The log's "SubID" column is "Sub ID 1".** It always showed the incoming `sub_id_1` parameter, not the click's own id that goes to the network (that is the click id) — the old label read like Keitaro's Subid and looked broken when empty

- 🕐 **The click card showed UTC while the tables showed panel time.** The same click read 13:41 in the card and 16:41 in the row it was opened from: the log shifts `created_at` to the panel timezone in SQL, the card printed the stored UTC. The card now shows the panel-timezone time with the zone named, plus a separate "Date and Time (UTC)" row — what networks and ad platforms report in; Landing shown / Offer transition shift the same way, so Time-to-offer is unchanged. Table time cells show UTC on hover. The card and the full traffic log now send the shared panel timezone (date picker, else profile), like the dashboard already did — before, the log silently used the profile timezone even when another one was picked. Verified for Europe/Moscow and America/New_York: dashboard row, log row and card agree

## [1.6.16] — 2026-10-13

### Added

- 📋 **Click log, Keitaro-style: parameter columns and filters.** Traffic-log columns are now selectable: base columns plus any click parameter (`ad_id`, `campaign_id`, `sub_id_N`, `ttclid`…) as its own column, with suggestions taken from parameters actually present in clicks over the last 14 days; the choice persists in the browser and the CSV export follows the visible columns. Parameter filters — equals / not equals / in list / not in list / is empty / is not empty, up to 5 conditions — are applied inside the shared logs query, so the page and the CSV always agree; "is empty" answers "which clicks arrived WITHOUT this parameter". Malformed filter names get a 400, never a silently dropped filter. The click-log button on a campaign row now opens the full traffic log pre-filtered to that campaign instead of the mini modal
- 📊 **Dense traffic-log table.** The traffic table now wears the compact `.tracker-table` layer (tight padding, light column dividers, hard cell clipping so a narrow column can never paint over its neighbour), with per-column fit floors: full timestamps (154px) and ad-network IDs (136px) always render in full — comparing those IDs against the ad platform's report is the column's purpose. The other log tabs keep the roomy `.page-table`
- 🔍 **"Sync Now" explains why spend did not match.** When imported spend matches no clicks, the integrations page shows the concrete reason — `no_spend` / `no_clicks` / `no_ids` / `macros` (unreplaced `__CID__`-style values) / `ids_differ` — with the date, click count and the actual IDs, on the same sync path for Facebook, TikTok and Google. Re-syncing an already attributed day no longer reports "matched 0" (unchanged rows are counted by their stored match), `adgroup_id` joins the baseline click keys, and the click card's Parameters section now lists every captured parameter, ad-network IDs first
- 🤝 **Partners block synced with orbitra.link/partners** — Helodata, Accsly.io, OpenGSC; Novproxy added

### Fixed

- 💰 **Unmatched cost rows retry on every sync.** An unchanged amount used to skip re-attribution regardless of outcome, so a row that missed once never retried — a late click, a fixed ad URL or a newly captured `adgroup_id` could never land its spend. Only matched-and-unchanged rows skip now. The diagnostic also reports "macros" only when no real ID survives: an optional dead macro (TikTok's `__CREATIVE_ID__`, which TikTok never fills) next to real campaign/ad IDs no longer masks the actual cause
- 📐 **Campaign editor: settings tabs and Streams headers line up.** In the two-pane view (xl+) the settings tab strip wraps onto 1–3 rows while the Streams toolbar is one, so their bottom borders sat at different heights with a step at the seam. Both bars now get the taller one's height, and the toolbar's drop shadow — a soft second line under the seam — is gone. Verified at 1280/1440/1920/2560

## [1.6.15] — 2026-10-12

### Added

- 🎯 **New stream filter: URL Parameter.** Filter by any parameter of the click link, by name — the Keitaro "Parameter" filter. Values match exactly (case-insensitive), `*` is a wildcard, and **Empty** matches a parameter that is missing or blank. This is the TikTok moderation trick: put `xxx=__PLACEMENT__` in the campaign link and send `__PLACEMENT__` + Empty to the white page on an intercepting stream — a real ad click arrives with the macro replaced, a bot or a reviewer opening the bare link does not. Works in the redirect router, the Click API (parameters forwarded by the PHP client), the `?_dbg=1` trace and the traffic simulator, which gets a "URL parameters" field. Keitaro import now converts `sub_id_N` and parameter filters instead of reporting them as dropped

### Fixed

- 🔽 **The chevron on a stream card now collapses the stream.** It only rotated its own icon; the card never folded. It now hides the stream's settings down to its header row, has its own up/down icon so it no longer looks like "move down", and the collapsed state is remembered per campaign in the browser
- 🎛 **One source of truth for layout across the whole panel.** The panel's own styles (buttons, fields, cards, modals, tables) used to outrank every Tailwind class in the markup, so layout classes were silently ignored: `hidden` didn't hide a button, `w-14` didn't narrow a field, `w-auto` didn't shrink a select. Layout (display, fluid width, margin, flex) now sits in Tailwind's base layer, and the classes in the markup take effect. The look stays authoritative and identical everywhere: padding, radius, fonts, colours and fixed sizes. Checked with a before/after screenshot comparison of every page at three widths. The visible effects are compact weight fields in streams, a filter select in Domain Monitoring that no longer stretches, and push-subscriber table columns at their intended widths
- 📐 **Campaign editor fits tablets and laptops.** The two-pane layout (settings beside streams) now starts at 1280px instead of 1024px. Between them the ~300px sidebar broke the Parameters tab (headers overlapping, values cut off) and pushed the Integrations buttons past the edge. Below 1280 the editor is one column. The settings pane now lays out by its own width, so the parameter list switches to a compact two-line row when it sits beside the streams
- 🗂 **All editor tabs are visible.** The tab strip scrolled sideways with a hidden scrollbar, so "S2S Postbacks" and "Notes" were invisible in the sidebar. The tabs now wrap onto a second row
- 🧩 **Stream cards wrap instead of crushing.** The stream header (type, name, weight, stats) wraps on narrow widths. The weight field no longer squeezes to an empty box, the streams toolbar wraps as one group, and the Safe Page source switch no longer clips "Inline HTML" on a phone
- 🔘 **Rounded editor header, no stray Close button.** The editor header had square corners on a rounded card, and the Close button meant for wide screens showed on every width and took a row of its own. The Report screen is a rounded card too, inset like the rest of the panel
- ✏️ **"Report" without the colon** in all seven languages. The button read "Report:", the report title "Report: — …" and its tooltip "Report:: name"

## [1.6.14] — 2026-10-12

### Changed

- 🔗 **`{offer}` on a landing is now the signed link through the tracker, exactly like Keitaro.** The macro used to expand to the advertiser's direct URL, so the button click skipped the tracker entirely: streams with "offer selection: before" (the default) silently showed **zero clicks** in reports — no Real LP clicks, no LP CTR, no time-to-offer — and anything appended to the macro (`{offer}&offer_id=…`, `{offer}&sub_id_5=…`) landed on a foreign domain. Now `{offer}` expands to `/index.php?_lp=1&_token=…`, the hop completes the funnel, and appended parameters reach the tracker: an offer switch (`&offer_id=`) and the 1.6.13 click updates (`&sub_id_N=`) both work straight on the macro. The same applies to a `{offer}` inside an external landing's URL — as an absolute link, since a relative one would resolve against the landing's own domain — and to the `?_dbg=1` trace, which now shows the transition. The price is one extra same-domain 302. Local, action, PHP and preload landings, the Click API and `click.php` are all covered

### Fixed

- 🧾 **External redirect landings now actually receive the documented `_subid`/`_token` pair.** The append existed since v0.9.3.4 but was guarded on a condition the landing_offer and cloak branches make unreachable, so a hand-made landing on another domain got no way back and its `/?_lp=1` hop answered "original click not found". The pair is now appended for every redirect landing, inserted before the URL fragment

## [1.6.13] — 2026-10-12

### Added

- 🛒 **Landings can pass a choice to the offer, Keitaro-style.** `sub_id_1` … `sub_id_30` on the landing→offer link (`/?_lp=1&sub_id_5=Blue%20Watch`, or `{lp_url}&sub_id_5=…` on a landing hosted elsewhere) now update the click, so `{sub_id_5}` in the offer URL carries the product, plan or quiz answer the visitor picked. The values are stored on the click too, so reports and postbacks see them. Only `sub_id_N` keys are accepted, an empty value never erases what the traffic source sent, values are capped at 512 bytes, and the click is still resolved only from the signed token or the visitor's own cookie. Test transitions substitute the values as well (nothing is written)

## [1.6.12] — 2026-10-11

### Added

- 🚪 **Cloaking can now act as a gate.** New checkbox on a cloak stream: "Send clean visitors to the next stream". Bots and moderators still get the Safe Page; real visitors are no longer locked into the cloak's own Money Page and continue down the stream list, so geo/device/language splitting lives in your ordinary streams. With the box ticked the Money Page block is hidden. Works in the redirect router, the Click API and click.php; the JS challenge still runs first when it is on
- 🎛️ **Device, OS, Browser and Language filters get a picker** like the country filter: the list shows exactly the values the tracker recognises — including the in-app browsers (TikTok, Facebook, Instagram, Telegram, WebView…) that were impossible to guess before. Free text is still accepted with Enter
- 🔎 **Full logs → click details**: the click id on the Logs page (traffic and postback tabs) now opens the same click card as Recent Clicks

### Changed

- 🌐 **The Language filter understands regions.** `en` still matches any English; `en-IN` now matches only English (India) instead of collapsing to `en`, so "exclude en-IN" finally keeps Indian traffic out of a Tier-1 English stream. A language counts wherever it appears in the browser's Accept-Language list. Existing filters written with a region (e.g. `en-US`) become as strict as they read — use the bare `en` for "any English"

## [1.6.11] — 2026-10-11

### Fixed

- 🩹 **The TikTok MCP connection crashed right after Authorize** with 'Class "TikTokMcpClient" not found': the MCP client class was loaded only by the login step, not by the callback that exchanges the authorization code for tokens nor by the connect action. It now loads once at startup with the rest of the core classes, and a source-level test guards the loading order

## [1.6.10] — 2026-10-11

### Fixed

- 🔑 **The TikTok MCP consent screen refused to authorize** with "Missing required parameter(s): resource": the MCP authorization spec (RFC 8707 resource indicators) requires the MCP server address in the login URL and in both token requests, and we didn't send it. The `resource` parameter now travels with the authorize URL, the code exchange and the token refresh — the Authorize button works

## [1.6.9] — 2026-10-11

### Fixed

- 🔒 **"Connect via TikTok MCP" on an HTTP panel ended in TikTok's cryptic "redirect_uris invalid"**: TikTok rejects non-HTTPS login addresses outright. The button now checks the panel address before anything is sent to TikTok and says in plain words what to do — add a domain with SSL on the Domains page and open the panel at https://your-domain — as a yellow card under the button and as a clear message in the login window. Verified against TikTok's registration endpoint: HTTPS is the only hard requirement — even a bare-IP https:// address registers fine, so no developer account was ever the issue

## [1.6.8] — 2026-10-11

TikTok spend import without a developer account: connect through TikTok's official MCP server in one click.

### Added

- 🎵 **Connect via TikTok MCP — no developer app**: a new button in the TikTok Costs panel signs you in through TikTok's official MCP server. The panel registers itself (dynamic client registration, PKCE), so there is no developer program to apply for and no token to paste. Ad accounts are discovered automatically; if the list can't be read, paste Advertiser IDs by hand (each is verified). Spend sync runs through the same report as the built-in connection (`report/integrated/get`), the 24-hour access token is refreshed by the same cron, and the 30-day authorization renews itself while the sync is alive

### Fixed

- 📌 **The TikTok integration guide was wrong in both directions**: it promised "No Developer App needed" and sent users to Events Manager for a token. Reading spend always requires a Marketing API token from a (free) developer app, and an Events Manager token only sends conversion events. The guide now describes the real path (Developer Portal → Apps & Agents → Direct Advertiser, Ads Management + Reporting scopes) in all 7 languages

## [1.6.7] — 2026-10-11

The calendar in the date picker follows the profile's first day of week.

### Fixed

- 📅 **The date picker calendar ignored the profile's First day of week** and always started on Sunday. Day headers, the month grid and the This Week preset now respect the setting (with Sunday selected, This Week runs Sunday to Saturday)
- 🔄 **Sunday reset itself to Monday** when the profile was reopened (0 was read as "no value"), and the setting never reached other devices: the sign-in response now carries `first_day_of_week`, and saving the profile updates the stored user so the calendar follows immediately without a reload

## [1.6.6] — 2026-10-10

Your timezone everywhere, sortable dashboard blocks, and bulk domain adds that no longer time out.

### Added

- ↕️ **Sortable dashboard blocks**: click a column header in Campaigns / Offers / Landings / Sources to sort by clicks, unique, conversions or name. The block sorts the whole list before taking its top 10, so a low-traffic campaign with a sale is one click away. The sort is remembered per block
- 💰 **Default Revshare conversion type**: `status=revshare` now goes to profit out of the box (no new conversion, no S2S, no cap). Installs that already map `revshare` are left as they are
- 🌍 **Full timezone list in the date picker**: the same ~350 zones as the profile, grouped by region, with your profile timezone pinned on top. The old 14-zone list had no Athens, Warsaw, Istanbul and many others

### Fixed

- 🕒 **Click times, charts and reports showed UTC**: with no timezone chosen in the date picker the panel sent `timezone=UTC`, which overrode the profile. Views now default to the profile timezone and reset to it on sign-in and on profile save
- ⏳ **Adding a pasted list of domains ended in a 524** behind a Cloudflare-proxied panel, although the domains were added. The dialog now closes at once, the list is saved one domain per request with progress above the table, and rows appear as they land. Cloudflare-proxied domains no longer run the certificate worker
- 💳 **Dynadot balance stayed a dash at zero**: a zero balance comes only as `€0.00` with the currency symbol; it is now parsed and shown as `EUR 0.00`
- 🧾 The server-setup card on the Update page says in plain words that no manual step is needed

### Upgrade notes

- Migration 58 adds a `Revshare` conversion type (status `revshare` → profit only) unless a type already maps `revshare` or is named so.
- If click times still look shifted after the update, re-save your profile once (or pick your timezone in the date picker): a UTC choice stored by the old picker is reset that way.

## [1.6.5] — 2026-10-09

Dynadot, a safe MCP for large accounts, and a smoother move off Keitaro.

### Added

- 🌐 **Dynadot integration** — accounts by API key with balance, domain import, buy-and-park, and automatic A records when a domain is added, like Namecheap. DNS is changed carefully: domains on their own name servers (e.g. Cloudflare) are left alone, a Dynadot DNS zone keeps every other record (MX, TXT…), and requests are serialised per key (Dynadot bans parallel callers)
- 🤖 **MCP for large accounts** — `orbitra_list_campaigns` is now compact (id, name, alias, domain, ready link) with id-range and domain filters and paging; it used to return ~130 stat fields per campaign, 1.4 MB for 360 campaigns, which no AI client could read. Stats moved to `orbitra_campaigns_stats`; `orbitra_list_domains` is compact too
- 🔁 **Bulk domain move** — new `bulk_set_campaign_domain` API action and MCP tool: any number of campaigns in one call, only the domain changes, every id is validated first, and the answer carries the old and new link of each campaign
- 🌍 **Geo banner for "Sypex only"** — the installer ships Sypex Geo Lite, so the "no geo database" warning never showed; a dismissible banner now suggests connecting MaxMind / IP2Location while Sypex is the only base
- 🧭 **Keitaro migration, step 3** — enter the Keitaro server IP once and copy ready `scp` commands for macOS/Linux and Windows

### Fixed

- 🛠 **MCP `update_campaign` silently damaged campaigns** — every call re-created the streams under new ids (detaching click history), dropped their names, turned OR filter logic into AND, reset offer selection and the bot challenge. All of it is now carried over
- 📦 **Keitaro import of `.sql.gz` imported nothing** — the upload temp file has no `.gz` name, so the dump was never unpacked; gzip is now detected by content. The file picker also accepts `.gz` (macOS greyed it out)
- 📋 **The Keitaro dump command broke on its own quoting** and needed a MariaDB client on the host — it now runs as-is, also when MariaDB lives only in the Keitaro Docker container, and never dumps the whole database by accident
- ⏱ **A slow domain save took the whole panel down with 504** — the request held the PHP session lock while the stock pool of 5 workers ran dry. The lock is released right after auth, nginx gives PHP 180 s, and the installer sizes the PHP-FPM pool from RAM
- 🐢 **Nginx rebuilds ran certbot once per domain** — with 99 imported domains the installer sat for minutes on "Nginx sync"; now one listing per rebuild, none at all as root
- 🌍 **The geo updater discarded every IP2Location / IP2Proxy database** on the cron and installer path (Composer autoloader not loaded)
- 🐧 **Install on Ubuntu 26.04** — PHP repositories without a build for the release are skipped instead of failing at step 1/5; re-running the installer from inside `/var/www/orbitra` no longer fails to clone
- 🎨 Settings menu sizes itself to the longest label in every locale; uk/zh translation slips fixed ("traffic", "clear", "conversions"); `/favicon.ico` is served on panel hosts only (tracking domains stay icon-less)

### Upgrade notes

- Migration 57 adds the `dynadot_accounts` table; update as usual.
- The PHP-FPM pool sizing and nginx `fastcgi_read_timeout 180s` reach existing servers when the installer is re-run (the timeout also on the next domain save); otherwise raise `pm.max_children` in `/etc/php/<ver>/fpm/pool.d/www.conf` by hand.
- MCP clients: reconnect the connector to pick up the new tool list.

## [1.6.4] — 2026-10-06

Test links and a behavioural bot hint.

### Added

- **Signed test links (`?_t=…`, `?_geo=XX`, `?_dbg=1`).** A campaign URL with
  a valid test signature runs the real routing pipeline — streams, filters,
  rotation, landings, offers — but never writes a clicks row: no click, no
  uniqueness probe, no debounce, the same skip-INSERT pattern prefetch and
  no-collect streams already use, so reports stay clean by construction. The
  gate lives in every entry point that could birth a click row: the campaign
  router (index.php), click.php, Click API v3 (tracking.js forwards the
  landing's query params, so a test through an external landing stays a
  test) and the `/?_lp=1` transition, where a test hop resolves the offer
  from the binding cookie or an explicit `?offer_id=` and redirects with a
  `test-` click id. `?_geo=XX` overrides the resolved country BEFORE the
  visitor context is built, so stream Country filters, cloak country rules
  and `{country}` macros all see the test country — geo-targeted streams are
  checked without a VPN. `?_dbg=1` answers with a routing-trace page instead
  of a redirect: every stream in position order with its type, schema and
  filter logic; each filter's vote (match / no-match / abstain, with the
  reason for abstentions); the winning stream marked SELECTED; the
  destination with macros substituted and the redirect type; campaigns
  without streams are covered too. The trace is produced by a pure observer
  pass (`orbitraTraceStreams()`) that re-evaluates the same filters against
  the same visitor context — the live selection is never touched. The
  signature is `id:hmac(sha256, 'test-link|id|alias', postback_key)[0:32]`
  (core/test_links.php): keyed by the instance postback key, so it survives
  campaign token rotation and covers every campaign; rotating the postback
  key retires all test links at once. `_geo` and `_dbg` are honoured only
  with a valid signature for THIS campaign — an invalid or stale one
  degrades to a normal logged click, so nothing about live traffic changes.
  The campaign editor gets a **Test link** row under the Campaign URL:
  server-computed signature from `get_campaign` (the postback key never
  reaches the panel), a `_geo` input, a `_dbg` checkbox and a copy button;
  `save_campaign` returns a fresh signature after an alias change.
- **`possible_bots` — a behavioural bot hint.** The landing timers
  (tracking.js, kclient.js and the tracker-injected LP timer) now record
  whether the visitor ever moved the mouse or touched the screen: one first
  `mousemove` / `touchstart` / `pointerdown` flips the flag and detaches the
  listeners, so the signal costs nothing after that; scroll and typing
  deliberately do not count — scripts generate them far more easily than
  they fake a pointer. The flag rides the existing `/pixel.gif?action=lp`
  heartbeat (`pa=0|1`) and is stored with MAX semantics: once 1 it stays 1,
  a replayed `pa=0` cannot un-flag, and a beacon without `pa` (an older
  script) leaves the column NULL. The new `pointer_activity` column
  (migration 56, nullable, no backfill — pre-migration clicks stay NULL) and
  the `possible_bots` metric count exactly the explicitly-zero rows: landing
  visits where the timer ran but not one pointer event arrived. The metric
  ships in the Traffic preset and the column catalog across every report
  surface — dashboard, campaigns list, campaign reports with dimensions,
  offers, landings — and is a hint to look closer at a source, never an
  exclusion: NULL rows never count and Visitors totals are untouched.
  Pinned in tests/pointer_activity_test.php and the report-metrics
  reference suite.
- **LICENSE ships with the repo** — the MIT license file both READMEs
  already linked to.

## [1.6.3] — 2026-09-25

Performance and click-integrity release, from a 480 rps load test on a
3.2M-click database (docs/TZ_LOAD_PERFORMANCE.md).

### Fixed

- **Returning visitors could lose their click for up to a minute.** The
  uniqueness and debounce lookups on the click path fetched a single row and
  never closed the cursor. In SQLite that leaves a WAL read snapshot open,
  and the click INSERT later in the same request then fails *immediately*
  with "database is locked" the moment any other writer commits — busy_timeout
  does not apply to that error. The click went to the on-disk spool and only
  the cron landed it within a minute, so a postback arriving in that window
  found no click to attach to. Only returning visitors were affected: for
  unique visitors the SELECT runs to completion and releases its snapshot by
  itself. The lookup now lives in `core/click_logger.php`
  (`orbitraFindUniquenessConflict()`) and closes the cursor, and the whole
  click path (index.php, click.php, core/click_api.php, postback surfaces)
  was audited for the same pattern.
- **The 2-second duplicate filter was keyed by IP only.** A second person
  behind the same mobile-carrier NAT within 2 seconds got no clicks row but
  still a redirect carrying a freshly generated subid — a conversion from
  that redirect had nothing to attach to. The key is now campaign + IP +
  user agent, and a duplicate reuses the stored click id: every subid handed
  out in a 302 exists in `clicks`, the row itself is not rewritten.

### Performance

- **Report date filters use the index.** `date(created_at, tz) >= date(…)`
  over the column defeated the `(campaign_id, created_at)` index and scanned
  the whole campaign history on every request. Dashboard presets, custom
  ranges and every other report surface now compare `created_at` against UTC
  bounds of the same local day (helpers in `core/ReportMetrics.php`), with
  the results verified identical to 1.6.2 — including at week and month
  edges — across +00:00, +03:00 and −05:00. On a 3.2M-click database the
  7-day campaigns list drops from ~4.6 s to ~3 s; short ranges over long
  history win more.
- **PWA screen views in the campaigns list are pre-aggregated** per click and
  LEFT JOINed, like the conversion and revenue aggregates, instead of a
  correlated COUNT executed once per click row.
- **IP_UA uniqueness checks seek an index.** Every click ran four
  uniqueness lookups (campaign, stream, global, router) that compared user
  agents row by row after an `(ip, created_at)` seek — a new visitor behind a
  busy carrier IP paid a full scan of that IP's 24-hour window, four times.
  Clicks now carry a `ua_hash` (crc32 of the agent, written at every insert
  point, spool replay included) and the probes seek
  `idx_clicks_ip_ua_created (ip, ua_hash, created_at)`. The index is built
  **once, by the click spool worker** (never inside a web request): on
  multi-million-click databases that takes minutes, during which clicks keep
  flowing through the spool and land when the build finishes. Right after
  the build the worker also hashes the pre-upgrade clicks inside the widest
  uniqueness window (short committed batches that resume across ticks), so
  mobile-NAT installs get the full fix within minutes, not a day; rows
  outside every window are never probed and stay untouched.

## [1.6.2] — 2026-09-22

Fix for 1.6.0 — no action required, update as usual.

### Fixed

- **False "certbot is not installed" warning on the Domains page.** 1.6.0's
  root setup (`cli/server_setup.sh`) replaced the blanket
  `NOPASSWD: /usr/bin/certbot` sudo rule with the fixed-argument
  `orbitra-issue-cert` helper, but the environment check kept probing
  `sudo -n certbot --help`. On every server where that setup had run — fresh
  installs and anyone who ran the command from the legacy-sudo banner — the
  check failed, the panel claimed certbot was missing, and the manual
  **Issue SSL** button was refused. The check now probes the route the issuer
  really uses (the helper when it is installed, the old certbot rule only on
  servers that predate it) and decides by exit code, so sudo-rs parse warnings
  on stderr cannot sway it. Background issuance by the cron worker was not
  affected.
- **A real sudo problem now says so.** The banner used to show the
  "install certbot" text for any failure other than a disabled shell. When
  certbot is present but the web user cannot run the helper, it now says that,
  with the one command that fixes it:
  `sudo bash /var/www/orbitra/cli/server_setup.sh`. The "use your hosting's
  tools" hint is no longer shown in that case.

## [1.6.1] — 2026-09-22

Panel polish follow-up to 1.6.0 — no action required, update as usual.

### Changed

- **One Users tab for everyone.** The tab (gear menu) now carries two sub-tabs:
  **Users** — the accounts table, visible to admins as before — and **Profile**,
  where every role manages its own account: login, email, language, timezone,
  password and two-factor authentication. Non-admins land on Profile directly
  and finally get self-service; the duplicate Profile sub-tab inside Settings
  is gone.
- **Timezone picker expanded** (profile and setup wizard): 246 zones grouped by
  region, with live UTC offsets that follow DST instead of hardcoded labels.
  A saved zone outside the list stays selectable and is never silently
  changed.

### Fixed

- **API-keys counter** in the Users table always showed 0 — the backend never
  computed it. It now counts the same keys the API modal lists.
- **System Status RAM** showed 0% / N/A on hosts that hide `/proc`
  (open_basedir panels). Added fallbacks (`free -b`, macOS, Windows); when a
  host hides everything, the tile says N/A instead of a meaningless 0%.
- **Manual Git update command** (Update page and the exec-disabled hint) now
  self-provisions the pinned Composer when `composer.phar` is missing, and no
  longer depends on a system-wide Composer.
- The API-keys modal is wider (820px) so key cards and the MCP config block
  stop wrapping; a role hint in the create/edit user modal explains the two
  roles, the protected install account and the granular permissions.

## [1.6.0] — 2026-09-22

Security release: every finding of the independent audit of v1.5.15, plus the
upgrade path for servers that already run Orbitra.

### Action required on servers installed before 1.6.0

- **One-time root step.** The in-panel update runs as the web user and cannot
  change sudoers. After updating, admins see a banner (dashboard and Update
  page) with one SSH command:
  `curl -fsSL https://raw.githubusercontent.com/fenjo26/Orbitra.link/v1.6.0/cli/server_setup.sh | sudo ORBITRA_REF=v1.6.0 bash`.
  It replaces the old `NOPASSWD: /usr/bin/certbot` and `cp … sites-available`
  rules (both let a web-user compromise become root) with argument-checking
  helpers, and schedules the click-spool worker. Idempotent; tracking is not
  interrupted. The banner disappears once `/etc/orbitra/server-setup-version`
  reports the required version. Until then the panel keeps working through the
  old rules.

### Security

- `profile_settings` acts only on the signed-in user (no `user_id` from the
  request); password change needs the current password.
- `settings`, `save_settings`, `save_telegram_settings` and any write through
  `global_settings` are admin-only; secrets are stripped for other roles.
  Unmapped actions are admin-only by default (`orbitraUnmappedAllowedActions`).
  Non-admins may create pixel profiles but not edit or duplicate shared ones.
- nginx vhost is written only through `orbitra-install-nginx-conf`, a root
  helper that reads the config on STDIN and installs it only if every
  directive is on its allowlist. Domain names and custom certificate paths
  that could inject directives are rejected.
- Certificates are issued/deleted through `orbitra-issue-cert` /
  `orbitra-delete-cert` (fixed arguments, no hooks).
- `/cli/*.php` refuse web requests; nginx and `.htaccess` deny `cli/`,
  `core/`, `vendor/`, `var/`, `geo/`, `data/` (except the extension download),
  SQLite `-wal/-shm/-journal`, `.sh/.md/.phar/.lock`.
- Telegram: webhook requires Telegram's secret token (existing webhooks get
  one automatically), polling installs reject webhook posts, chats join only
  with a one-time code from the panel (`/start CODE`) and can be disconnected
  there. Chats registered before 1.6.0 keep working.
- Admin IP allowlist fails closed, compares IPv6, and trusts forwarded headers
  only from Cloudflare or a private proxy. Domain flag "admin panel: deny"
  works under nginx.
- Login: 401/429 codes, failure-only limits per IP (5/5 min) and per account
  (20/15 min, cleared on success), optional TOTP two-factor login (codes are
  single-use).
- Stopped (`disabled`/`paused`) campaigns answer 503 and archived ones 404 on
  alias, `click.php` and Click API.
- Geo downloads verify TLS; `core/SxGeo.php` is a working reader again; the
  country filter in include mode no longer admits unknown countries when geo
  works.
- Smaller items: no exception details in `click.php` responses, neutral DB
  error, 8-char minimum passwords, `X-Frame-Options: DENY`, no CORS for
  unknown origins, `check_dns_debug.php` and `init_admin` removed, optional
  HMAC for `/crm-ingest`, bot ASN list cleaned, `composer.phar` pinned by
  SHA-256 instead of committed.

### Fixed

- Clicks are no longer lost on "database is locked": the row goes to
  `var/spool/clicks.log` and `cli/click_spool_cron.php` lands it within a
  minute (the panel schedules that cron itself when it is missing). The web
  request never waits for the replay.
- Keitaro import: campaign state, stream `action_payload`, `accept/reject`
  filter modes, a report of filters that could not be carried over, and the
  dump parser.

## [1.5.15] — 2026-09-18

### Added — geo databases out of the box

- **The installer ships a working geo database.** A fresh install downloads the
  free Sypex Geo City base (country/region/city, no keys) right after setup,
  running as www-data so the file is web-owned. A server without outbound
  access to sypexgeo.net still installs fine — it gets a NOTE, and the banner
  plus Settings → Geo databases offer the install later. A monthly cron
  (`# orbitra-geo`, `cli/geo_update.php`) keeps the base fresh; MaxMind and
  IP2Location/IP2Proxy editions download on the same schedule, but only when
  their account keys are saved in the panel.
- **Existing installs self-heal.** The panel updater, after a successful git
  pull, downloads the Sypex base when no geo database is installed at all, and
  says so in the update output. This is the answer for every "why is my
  country column empty / cloaking broken" report from installs set up before
  geo shipped.
- **"No geo database" banner** on every tab (next to the update banner): what
  breaks without a base (geo filters, country cloaking resolving everyone as
  Unknown), a one-click Sypex install (reuses the existing update action) and
  a link to the geo settings. Dismissible for deliberate no-database setups.
- The download/install logic moved to `core/geo_databases.php`
  (`orbitraUpdateSypex` / `orbitraUpdateMaxMind` / `orbitraUpdateIp2`,
  `orbitraGeoDatabasesInstalled`): the panel buttons, the CLI, the installer
  and the updater hook share one implementation with bounded timeouts and
  soft, non-fatal failures. `cli/geo_update.php` is idempotent and logs to
  `var/logs/geo_update.log`; `tests/geo_updaters_test.php` covers the Sypex
  path against a fixture zip, without network.

## [1.5.14] — 2026-09-18

### Fixed — a campaign save no longer re-creates its streams

- **Stream IDs are stable.** `save_campaign` deleted every stream and inserted
  it again, so each save minted new IDs. Clicks kept pointing at the old ones:
  the report grouped by Stream splintered into bare numbers (27, 28, 30 …)
  with no name, a renamed stream showed only the traffic since the rename,
  and `catch_404_stream_id` pointed at a stream that no longer existed. Streams
  are now updated in place by id (`orbitraSaveCampaignStreams()`,
  core/stream_stats.php); new ones are inserted, removed ones deleted, a
  duplicated stream becomes a new one, an id from another campaign is never
  reused. The save response returns `stream_ids` and the open editor adopts
  them, so a second save from the same editor keeps them too.
- **Old IDs in reports** now read "Deleted stream #27" instead of a bare
  number. History recorded under IDs re-minted before this release cannot be
  re-attributed — nothing recorded which new stream replaced which old one.

### Fixed — a Direct URL stream now has clicks

- **Clicks counted a catalog offer only.** A stream set to "Direct URL" sends
  the visitor to a link that is not a catalog offer, so the click has no
  `offer_id`, and every Clicks figure (campaigns list, reports, dashboard, CR,
  EPC, CPC) keys on `offer_id > 0` — direct-URL campaigns showed Clicks 0 next
  to thousands of Visitors. The router now flags such hops
  (`clicks.direct_offer`, migration 53) and the metrics count them as offer
  clicks. An offer entry that carries its own URL counts the same way. Action
  streams ("show text / empty") and safe pages still are not clicks.
- **Backfill:** existing clicks of streams configured with a Direct URL today
  are flagged by the migration. Clicks under stream IDs re-created by
  pre-1.5.14 saves cannot be tied to a stream and stay uncounted.
- The Ads Manager overlay extension counts Direct URL hops with the same
  predicate (`core/ExtensionStats.php`) — its numbers cannot disagree with the
  panel on direct-URL campaigns. The offer breakdown still groups by catalog
  offer, where a direct hop has no row.

### Changed — making the numbers self-explanatory

- New streams are named "Stream 1", "Stream 2" … instead of a row of
  identical "New stream" — identical names made the Stream grouping unreadable.
- A live stream without a name reads "Unnamed stream" in reports, distinct
  from "Deleted stream #N".
- Column tooltips for the metrics that had none: Margin, Unique clicks
  (campaign / stream / global), Conversions, Bots, Bot %, Proxies, Empty
  referrers, CR; the Clicks tooltip now says Direct URL counts and action
  streams do not. The Direct URL help in the stream editor says each hop is a
  click.

### Added — traffic split right on the Streams tab

- Each stream card shows Visits / Unique / Bots and its share of the
  campaign's traffic for Today / Yesterday / 7 days / 30 days
  (`action=campaign_stream_stats`), safe-page and bot hits included — the
  routing view: how much fell into the white stream and how much into the
  money one. Hits on deleted or re-minted streams are summed in one line above
  the cards so the shares add up.

### Added — logs: no more 100-row ceiling, stream per click, CSV export

- **Load more.** Logs → every tab now pages past the first 100 rows. Paging is
  keyset (`created_at` + `id` of the last row, returned as `next_cursor`), so
  clicks arriving while you read never shift a page and repeat rows the way an
  OFFSET would. `action=logs` also returns `has_more`; `offset` still works for
  the dashboard and MCP callers. `limit` is clamped to 1..500 (it was
  unbounded).
- **CSV export.** New `action=logs_export` (same `type` and filters as
  `logs`, plus `date_from`/`date_to` in panel time): streamed in 1,000-row
  batches, capped at 100,000 rows, `;`-separated UTF-8 with BOM so Excel opens
  it as columns. Finance masking applies; cells starting with `= + - @` are
  prefixed with `'` so a visitor-controlled user agent cannot run as a formula.
  Covered by the `logs` permission.
- **Stream column.** The traffic log shows which stream each click fell into
  (name + intercepting / regular / fallback) and filters by stream ID and date
  range — the per-row answer to "how much went to the white vs the money
  stream".
- **Fixed:** the hint under the log claimed a full export lived in
  Integrations; it never did. Reworded in all 7 locales.
- **Fixed:** the traffic filter bar disappeared together with the table when a
  filter matched nothing, leaving no way to clear it without a reload.
- Postbacks log: campaign names come from a JOIN instead of one query per row.

Query building moved to `core/logs_query.php`; tests in
`tests/logs_query_test.php`.

## [1.5.13] — 2026-09-17

### Fixed — the S2S status filter no longer breaks on an update

- **Filter compatibility for pre-1.5.11 setups.** The campaign S2S statuses
  filter compared its chips against the internal status only, so v1.5.11's
  aliases (`approved` → `sale`, was `custom`) silently stopped every filter
  tuned before them — conversions kept recording but nothing queued for the
  source (found in the field on a BIGO campaign). One shared matcher
  (`orbitraStatusFilterMatch()`, core/PostbackMacros.php) now drives both the
  live enqueue and the tester, and admits a conversion three ways: the
  internal status (`sale`), the network's own word (`approved` — a chip typed
  to match what the network sends), and the legacy `custom` chip for words the
  built-in alias moved out of custom. `mapStatus()` reports through a
  by-reference flag whether the built-in alias made the decision, so a word an
  explicit `sale_status=...` parameter mapped the same way does **not** sneak
  into a `custom` chip it never fed before v1.5.11 either.
- **Note:** the `{status}` macro in a postback URL still carries the internal
  status (`sale`) — not the network's original word.

### Added — repair and diagnostics for the missed window

- **Re-send missed conversions (campaign editor → S2S Postbacks).** A one-off
  button re-enqueues conversions from the last 72 hours that pass the current
  filter but never got a queue row — idempotent per (conversion, postback)
  pair, so pressing it twice queues nothing the second time. Deliberately a
  button, not a migration: it sends real requests to real networks, so an
  admin decides when. The URL is built by the same shared resolver as the live
  enqueue (macros, `{status:...}` transform, SSRF gate).
- **Tester explains compatibility matches.** Each postback verdict now says
  *why* it passed — `internal`, the network's own word, or the legacy
  `custom` chip — and suggests ticking the internal chip when a compat rule is
  what keeps the setup alive.
- **Template-placeholder detection.** Source-template URLs with unfilled
  slots (`bbg=xxx`, `event_id=[YOUR_AD_GROUP_CONVERSION_EVENT_ID]`,
  `appKey=your-parameter`) are flagged on the queued URL, and the v1.5.12
  source seeding never offers such a URL — neither the banner nor the
  auto-fill will paste a template that ships garbage to the source.

### Fixed — panel translations interpolate again

- `t()` now substitutes `{key}`/`{{key}}` from the object a call passes (only
  the passed keys; `null`/`undefined` collapse to an empty string instead of
  rendering "undefined"). This un-breaks 18 callsites that shipped literal
  `{from}`/`{filter}`/`{sec}`/`{name}` — the whole postback tester, the
  v1.5.12 source hint, conversion-type mapping messages and cloak diagnostics.
  `npm run check:i18n` grows a rule for it: a placeholder the code never
  passes fails the check (it renders as literal `{x}`), a dropped value warns.

## [1.5.12] — 2026-09-17

### Added — the traffic source's S2S postback reaches the campaign

- **Keitaro-style source S2S seeding.** Picking a traffic source that has a
  `postback_url` now seeds the campaign's S2S Postbacks automatically when
  the list is empty (URL, GET, and the source's own `postback_statuses`).
  Campaigns configured earlier get a one-click hint at the top of the S2S
  tab: "the source «X» accepts an S2S postback this campaign does not use
  yet" with an add button — so an existing setup does not have to re-pick
  its source. Switching sources never duplicates rows: with postbacks
  already configured the hint appears instead of a silent insert, and it
  disappears once the source's URL is present. Found in the field: a BIGO
  customer configured everything except the campaign postback because the
  panel never offered the source's URL.
- Note for upgrades from ≤ 1.5.10: v1.5.11's status aliases record
  `approved` as `sale` (it used to be `custom`), so a campaign S2S filter
  tuned to `custom` stops matching — tick the `sale` chip in the campaign's
  S2S Postbacks tab; the built-in postback tester shows the mismatch
  immediately.

## [1.5.11] — 2026-09-17

### Added — postbacks that explain themselves

- **Built-in status aliases.** The most common network status words now map
  out of the box: `approved`, `confirmed`, `accepted` and `converted` become
  `sale`; `declined`, `refused`, `cancelled` and `canceled` become `rejected`.
  They fire only as the last resort before `custom` — configured conversion
  types (values, or a type literally named that way) and explicit
  `{type}_status` parameters always win, so a deliberate mapping is never
  overridden. Before this, a BIGO/Dr. Cash-style "approved" conversion landed
  in `custom`: invisible in revenue counters and filtered out of campaign S2S
  postbacks listening for sale/rejected.
- **Postback tester in the campaign editor (S2S Postbacks tab).** One click
  fires a real postback at this server with a throwaway click, then shows a
  verdict for every stage a real conversion passes through: recording with
  the mapped status, whether each configured S2S postback's statuses filter
  admits that status, a live probe delivery to the target (HTTP code and
  timing, same transport the worker uses), unresolved macros such as
  `{external_id}` or `{sub_id_N}` that would ship to the source as literal
  text — Keitaro's own #1 FAQ failure — and whether the queue worker is
  alive (ping age, last error, cron installed). The throwaway click,
  conversion and queue rows are deleted afterwards; the incoming/system log
  entries stay as an audit trail. Admin-only; new system `postback_test`
  action.
- **S2S postbacks editor rebuilt for clarity.** Each postback is a card with
  a segmented GET/POST control (no more dropdown), an "insert macro" menu
  that drops `{subid}`, `{status}`, `{payout}`, `{sub_id_1..5}` and the other
  macros at the caret position, and statuses as toggle chips — the built-in
  sale/lead/rejected/registration/deposit/trash plus any custom status added
  inline — instead of a raw comma-separated text field. The stored value
  stays the same comma string the API has always used; this is presentation,
  not a data migration.
- **Update self-heals the queue worker cron.** After a successful in-panel
  update, a missing queue-worker cron is installed automatically (same
  idempotent routine the "Install cron" button uses, `postback_queue_enabled`
  flipped on), and a worker that has not pinged in the last three minutes
  reports its last error right in the update output. The cron's log path is
  unified to `var/logs/postback_queue.log` — the panel used to create its own
  `var/log`, leaving operators tailing the documented path with an empty file.

### Fixed

- **Postback tester verdicts read reality**: the self-postback commits
  through a separate connection, so the verdicts (and the cleanup) go through
  a dedicated fresh PDO handle instead of the request's snapshot-pinned one.
- The S2S queue matches its rows to campaign postback configs by
  `postback_id` rather than by searching the click id inside the substituted
  URL — a postback whose URL carries `{external_id}` (substituted from `tid`)
  instead of `{subid}` was reported as not queued.

## [1.5.10] — 2026-09-17

### Fixed — v1.5.9 broke every incoming postback on PHP < 8.4

- **Postbacks answered 500 on PHP 8.1–8.3.** v1.5.9 opens the conversion
  write transaction with a raw `BEGIN IMMEDIATE`, but before PHP 8.4
  PDO::SQLite cannot see a transaction started that way — `inTransaction()`
  stays false for its whole life (php bug #81227, only fixed in PHP 8.4). The
  new "transaction still alive" guards therefore rejected every write: the
  conversion rolled back, the affiliate network received 500/503 and retried,
  and the system log filled with `postback.php database error` once per
  second. Ubuntu 22.04 / Debian 12 / Ubuntu 24.04 install PHP 8.1 / 8.2 / 8.3
  by default, so every fresh v1.5.9 installation was affected (postbacks from
  networks that do not retry were lost until this fix). A new
  `orbitraPostbackTransactionActive()` helper asks SQLite itself on older PHP
  — a `BEGIN DEFERRED` probe fails with "cannot start a transaction within a
  transaction" exactly while a transaction is open, touching neither data nor
  locks — and keeps using `inTransaction()` on 8.4+. The automatic-rollback
  guards in `ConversionAttribution`, `FacebookConversions` and
  `TikTokConversions` use it too: on PHP < 8.4 they were inert, so the
  protection 7c19083 added is now version-independent. Pinned by
  `tests/postback_transaction_state_test.php`; the whole postback/CAPI suite
  passes on PHP 8.3 and 8.5.
- **Installer provisions a current PHP.** `install.sh` now installs PHP 8.5
  (falling back to 8.4) from ondrej/php on Ubuntu or packages.sury.org on
  Debian — Debian 13's own 8.4 is picked up without the external repository —
  and falls back to the distribution's packages when the repository cannot be
  added (offline installs, restricted mirrors). The bare `php` CLI alternative
  is pointed at the installed version (cron lines and Composer run plain
  `php`), and a server stuck below PHP 8.1 fails with a clear message instead
  of dying in Composer. Re-running `install.sh` on an existing server upgrades
  PHP in place: the nginx FPM socket and the pool settings are regenerated.
- **The in-panel update warns about an ageing interpreter.** `run_update`
  appends a warning with the upgrade path (`sudo bash install.sh`, see the new
  "Обновление PHP" section in `docs/deployment.md`) when the server runs PHP
  below 8.4, and records it in the system log.
- **Queue worker health timestamps are UTC.** The worker wrote its ping with
  server-local `date()` while the dashboard's `worker_health` banner parsed it
  as UTC, so on a non-UTC server a dead cron looked alive for hours (a
  UTC+3 server masked it for three). The ping and `last_checked_at` are
  written with `gmdate()` now, and the queue-settings reader parses them as
  UTC too.
- **S2S log shows `next_retry_at` in the panel timezone** — the logs API
  shifted only `created_at` to the panel timezone, so on UTC+N panels the
  "next attempt" column read N hours behind creation. Cosmetic; delivery was
  never affected.

## [1.5.9] — 2026-09-17

### Added — durable CAPI delivery + browser matching context (PR #16, thanks @lucasvaz013)

- **Durable, idempotent conversion delivery.** The conversion, click counters,
  the FX audit and the eligible Meta/TikTok queue events are now committed in
  one short SQLite transaction with fresh-snapshot retries on lock contention.
  A failed queue write rolls the whole unit back and the postback answers
  500 (503 when locked) instead of the old HTTP 200 after a silently lost CAPI
  event; CRM reconciliation, Telegram and outbound S2S preparation stay
  outside the transaction. Repeated postbacks reuse the original queue intent
  for the same conversion, pixel, event name and event ID.
- **Browser matching context preserved.** `fbclid`/`fbc`/`fbp` are captured as
  complete bounded values (no more truncation by the 512-byte tracking limit),
  a fresh ad click overrides a stale `_fbc` cookie, and cookies created after
  the first request are collected by `meta-matching.js` through a new signed,
  click-scoped `POST /pixel.gif?action=matching` endpoint. An anonymous
  `meta_external_id` is established at acquisition and hashed once for Meta;
  `tracking.js`, `kclient.js` and the PHP KClient share the capture.
- **Truthful event URLs.** `event_source_url` comes from the configured page,
  a new JSON map keyed by the final Meta event name, the new `{offer_url}`
  macro (resolved from the click's own offer) or an explicit `event_source_url`
  in the postback. The old acquisition-referrer fallback is gone: a Facebook
  referrer or the landing page is no longer presented as the producer's
  checkout. Pixels without a usable URL keep sending the event and log a
  configuration warning — configure the real event page when upgrading.
- **Confirmed delivery.** The queue worker and the manual send share Meta
  response validation: success requires HTTP 2xx, valid JSON without an API
  error and `events_received` matching the full batch; permanent
  authentication/validation errors stop retrying. Sanitized response
  summaries (fbtrace_id, warnings) are stored for diagnostics.
- **KClient fixes.** The PHP client forwards the visitor's real
  IP/User-Agent/landing URL and browser cookies instead of the hosting
  server's (the `ua` parameter it sent was never read by the Click API — now
  sent as `user_agent`), and exposes `getExternalId()`/`matchingScript()` for
  Pixel deduplication.
- **Migration 52 (additive):** an index on `s2s_postbacks_log(conversion_id)`
  for per-conversion deduplication and an internal `meta_matching_keys` table
  for the signing key. Nothing is replayed or rewritten; reverting needs no
  down-migration. Note for operators: postback response semantics are
  intentionally stricter — senders must retry on 5xx.
- **Editor hint:** the pixel event URL hint now mentions `{offer_url}` and the
  JSON event map (all seven locales).

## [1.5.8] — 2026-09-12

### Fixed — code editor contrast in light themes (PR #14, thanks @lucasvaz013)

- **Landing/offer code is readable again in light themes.** The shared code
  editor keeps a fixed dark surface, but the global unlayered `input, select,
  textarea` form rule overrode the textarea's `bg-transparent` with the theme's
  form background — its fixed light text landed on a light background, with
  contrast between 1.00:1 and 1.14:1 in the six light themes.
- **The fix lives in the design system.** A dedicated `.code-editor-textarea`
  class in `index.css` — placed right after the input rule it exempts, winning
  on specificity without `!important` — keeps the textarea transparent in every
  theme. Ordinary form fields are untouched, and the editor stays intentionally
  dark in all themes.

## [1.5.7] — 2026-09-10

### Fixed — affiliate-network parameters reach the offer destination (PR #12, thanks @lucasvaz013)

- **`offer_params` now apply at runtime.** An affiliate network promising
  `&subid={subid}` on its offers' URLs never delivered: every destination lookup
  loaded only `offers.url`. A new shared `core/OfferUrl.php` composes the
  network's parameters into the offer URL at click time across all seven
  registered-offer lookups — the tracker, both Click APIs and the legacy
  `click.php` endpoint, including landing→offer transitions — via one indexed
  `LEFT JOIN`, with no extra query and no rewrite of stored URLs.
- **No duplicates, no rewrites.** Parameters already present in an offer URL win
  over network defaults (compared by decoded key name; encoding, ordering and
  repeated fields are preserved), so existing manual `subid={subid}` workarounds
  stay valid. Editing a network takes effect on the next click. Local offers,
  LeadForge endpoints and the explicit-URL domain allowlist are untouched;
  path suffixes like `/{subid}` and `/{source}/{subid}` used by bundled network
  templates are supported.
- 🧪 Two new suites: 73 unit assertions and a 248-check HTTP regression suite —
  109 of those checks fail on the pre-fix baseline.

### Fixed — Telegram connection + stale SQLite cursors (PR #13, thanks @lucasvaz013)

- **"Connection error. Check the token." for a valid bot is gone.** Connecting
  could save the token and register the webhook, then die with
  `Cannot redeclare orbitraTelegramApi()` when the panel loaded the bot to push
  the command menu. The transport now lives once in `core/telegram_api.php`,
  loaded with `require_once` by the panel, the bot and everything downstream —
  include order no longer matters.
- **Fewer `db_locked` answers while Telegram is slow.** Completed single-row
  read cursors (shared bootstrap/authentication, timezone loading, Telegram
  config and housekeeping flows) are released before the request waits on the
  network, so a concurrent click or cron commit can no longer strand a stale WAL
  snapshot that rejects the following write.
- 🧪 One new deterministic integration suite:
  `tests/telegram_connection_test.php`.

## [1.5.6] — 2026-09-10

### Fixed — Namecheap Buy & Park: registration contacts + real pricing (PR #10, thanks @lucasvaz013)

- **Registration works for accounts whose Address Book contact has ID `0`.** The
  primary address on many accounts is `AddressId="0"`, which `empty()` silently
  rejected in `listAddresses` and which `trim(...) ?: saved` collapsed in the
  register handler — both keep ID `0` now.
- **`domains.create` receives the full contact set.** The `*AddressId` shortcut
  is not supported by the API ("Parameter RegistrantFirstName is Missing"); the
  client resolves the selected contact via `users.address.getInfo`, validates
  the nine required fields and sends all four roles in full, mapped per the API
  (`Zip` → `PostalCode`, `Organization` → `OrganizationName`). Contact lookups
  and registration go as form POST, so the API key no longer travels in the URL.
- **Real prices for regular domains.** `domains.check` reports
  `PremiumRegistrationPrice="0"` for regular names — the dialog now quotes a
  one-year `REGISTER` rate from `users.getPricing` (plus the supplied
  `AdditionalCost`) instead; premium domains keep their domain-specific price
  and fees. The currency is shown in the dialog and the confirmation; a missing,
  malformed or zero quote shows "Price unavailable" and disables the purchase
  button. Quotes are bound to the checked domain and account, and the
  purchase-time availability recheck skips the redundant pricing lookup.
- **Three new regression suites** — `namecheap_pricing_test.php`,
  `namecheap_registration_contact_test.php`, `namecheap_zero_address_test.php`
  (canned XML only, no purchases).

## [1.5.5] — 2026-09-09

### Added

- **Partners block on Feedback & Support.** A new full-width card below the
  contact grid lists partner services as linked logo tiles — Pay2.House
  (virtual cards for ad spend) and GroupBuySEO (group-buy access to SEO and
  marketing tools) to start with, extendable via a simple array in
  `FeedbackPage.jsx`. Logos live in `frontend/public/partners/`; the white
  Pay2.House wordmark sits on a dark chip so it survives every theme. New
  `feedback.partners*` i18n keys ship in all 7 locales.

## [1.5.4] — 2026-09-07

### Added — the PWA visit funnel: configurable screens, per-screen tracking & statistics

- **The in-browser funnel is now a configurable ordered list of screens**
  (`funnel` in the PWA config, docs/pwa-funnel.md). The first enabled step is
  what a cold visitor sees first — a custom screen instead of the store
  listing if the operator says so; the install-instructions screen
  (platform-aware: Safari steps on iOS, Chrome-menu steps elsewhere) and the
  push opt-in card can be placed at any position of the flow, and up to five
  own screens (the lobby / slot / wheel / custom-HTML templates) can be
  chained between them. A CTA inside the flow advances to the next step; the
  last step falls through to the native install prompt. Absent `funnel` key
  → legacy `[store]`, so every existing PWA renders exactly what it rendered
  before; the installed-app branch (standalone open, push sync, `app_action`)
  is untouched. `RENDERER_VERSION` 15 → 16 regenerates existing statics via
  the self-heal route on the next view.
- **Per-screen tracking.** Every flow-screen activation beacons
  `kind=screen`: `clicks.pwa_entry_screen` (NULL-guarded first screen) and
  `clicks.pwa_last_screen` on the click row, plus the raw 1:N view log
  `pwa_screen_views` (migration 51, capped at 100 rows per click). Each
  screen step takes its own tracking script that executes on the screen's
  first show — an ad pixel fires only if the visitor actually reached that
  screen. The slot/wheel engines became per-container factories, so several
  copies of a template coexist on one page (ids prefixed per step).
- **Per-screen statistics.** New `pwa_screen_views` metric on the dashboard,
  campaigns list, campaign reports, Landings and Offers tables; new
  `pwa_entry_screen` / `pwa_last_screen` Group By dimensions and filters in
  the report builder; and a per-landing funnel card on the Landings page
  (bar-chart button on PWA rows) showing views/uniques/entries/exits per
  screen and the screen→screen transition matrix (`pwa_funnel_stats`).
  The constructor became **funnel-first**: a dedicated "Screens" step owns the
  step builder (per-screen editors, funnel-step live preview), the store is
  just one toggleable step of the flow, and the "Store" / "Reviews" wizard
  steps — together with every listing-only section (screenshots, listing
  content, support, store style) — exist only while the store step is enabled
  in the funnel. The live preview defaults to the first enabled funnel step,
  and presets now fill a starter funnel ([custom screen → store]) instead of
  only the listing.

### Fixed — postback payouts in a foreign currency no longer mix into the base (PR #9)

- **`postback.php` now converts a payout to the account's base currency
  before recording it.** The payout used to be stored exactly as the
  affiliate network sent it, so revenue/ROI mixed currencies whenever a
  network paid in something other than the base — a UAH payout into a USD
  account read as a USD amount, deflating ROI by the rate gap. The
  conversion reuses `core/CurrencyRates.php` (the engine the cost importer
  already uses) and, when a conversion actually happened, stamps
  `fx_orig_payout` / `fx_orig_currency` / `fx_rate_used` into the click's
  `parameters_json`; an unknown currency pair is stored unchanged WITHOUT a
  fake audit stamp (`convert()` returns the input as-is, so the explicit
  pair check in front of it is load-bearing). Behavioral note for outbound
  integrations: the S2S macros `{payout}` / `{currency}` and the CAPI
  payload now carry the base-currency value instead of the raw network one —
  receivers that need the raw values take the new `{fx_orig_payout}` /
  `{fx_orig_currency}` macros.

## [1.5.3] — 2026-09-05

### Fixed — safe-page exclusion, the surfaces that were left out

- **The browser extension counted white-page hits; the panel did not.** The
  per-campaign safe-page exclusion added in v1.5.0 reached the six panel
  surfaces and stopped there. `core/ExtensionStats.php` (the Ads Manager
  overlay's deep stats) and `core/ExtensionAdsStats.php` (its per-ad live
  aggregate) filtered nothing at all, so a visitor who was shown the Safe Page
  was billed to the ad as a click and as spend — and, because a `safe_mode`
  of `landing` stamps the safe landing's id on the click row, as an **LP View**
  as well, whatever the campaign's "Exclude Safe Page clicks from reports"
  checkbox said. The operator therefore read one set of numbers in the overlay
  and a different set in the report opened next to it. All six click queries in
  `ExtensionStats` (`entityTotals`, `dailyHistory`, `landingBreakdown`,
  `offerBreakdown` and both halves of `pixelAccuracy`) and the
  `relevant_clicks` CTE in `ExtensionAdsStats` now carry
  `orbitraSafePagePredicate()`. Every query, not only the LP ones: CPC, EPC, CR
  and ROI all divide by clicks, so filtering the funnel columns alone would
  have traded one wrong number for an inconsistent set of them.
- **One implementation of the predicate instead of three.**
  `orbitraSafePagePredicate()` moved from `api.php` to `core/ReportMetrics.php`
  (under the same `function_exists` guard the rest of that file uses), which
  `api.php`, both extension stats files and now `core/CostImporter.php` all
  require. The cost importer's `safePagePredicate()` was a hand-copied mirror
  kept in step by hand because the cron never loads `api.php`; it delegates
  now, so there is nothing left to drift. The extension tests grew a `streams`
  table and an `is_safe_page` column and assert both branches — the default
  (key absent → excluded) and the checkbox explicitly unticked (→ counted).

### Fixed — the report checkbox says what it actually moves

- **The hint under "Exclude Safe Page clicks from reports" was wrong, and the column it moves was hidden by default.** Since the v1.5.1 funnel rework a safe-page hit is a visit, not a click: the checkbox drains it from Visitors and everything derived from that column — unique visitors, bots, empty referrers, cost and CPV — while Clicks, CPC and CR never contained safe hits at all, because a safe hit never reaches an offer. The hint text in all seven languages states exactly that now, and `visitors` joined the default report preset (right after Margin) so the column the checkbox moves is on screen without a custom setup.
- **The cloak report test asserts numbers, not life.** `tests/cloak_report_http_test.php` settled for `assertGreaterThan(0, clicks)` — the loose check that let the v1.5.1 funnel-semantics change slip through. It now verifies exact `visitors` and `unique_clicks` figures for both checkbox states.

## [1.5.2] — 2026-09-05

### Added

- **A boot screen that paints before the bundle parses.** The markup and its CSS
  live in `index.html` outside `#root`, so a cold load shows an orbit ring, the
  wordmark and a sweeping progress bar straight from the raw HTML instead of a
  bare line of text for as long as the bundle takes. The saved theme is stamped
  on `<html>` before first paint, so a dark theme is dark from the first frame
  (the CSS fallbacks carry the light values, because `index.css` has not parsed
  yet). Each theme gets a deliberate reading: terminal gets a mono wordmark, a
  blinking caret and a stepped sweep; aurora a wider, slower orbit and a glowing
  pip; green counter-rotates. `prefers-reduced-motion` stops every animation and
  fills the bar. `App.jsx` reuses the same classes for its own loading state, so
  the handover has no flash. Test: any cold load with the bundle request blocked.
- **Two new themes: Terminal and Aurora.** Terminal is a phosphor console —
  near-black glass, one green accent, scanline texture and tube vignette as fixed
  overlays clicks pass through, phosphor bleed on the primary buttons, tabular
  figures, all deliberately static. Aurora is cold light drifting over deep navy:
  slow background washes plus a static bloom under the navbar, disabled under
  reduced motion. Both are registered in the CSS, the theme whitelist and the
  Branding picker, and both have boot-screen treatments.
- **A two-column login.** The left column is an animated diagram of what the
  tracker actually does: a CLICK node feeding a CLOAK router, which fans out to
  OFFER A/B/C along solid lanes and to a SAFE PAGE along a dashed one. Eight pips
  ride fixed, staggered delays through SVG `animateMotion` — no timers, no React
  re-renders. The right column keeps the form and gains a footer with a live
  "Tracker online" indicator and the running version, driven by a new public
  `action=ping` (read-only, pre-auth by design). Hidden below `lg`; on a phone
  the form is the whole story.
- **A themed Dialog replacing native confirm/alert** on Check DNS, Issue SSL and
  the campaign editor's unsaved-changes guard (both exit paths — the UI back
  button and browser Back, with the history entry restored on "stay"). Native
  dialogs are browser chrome: unthemeable, white against dark themes.
- **The Telegram bot as a visual menu.** A pinned keyboard
  (`ReplyKeyboardMarkup`, `is_persistent` + `resize_keyboard`) carries eight
  readable labels — 📊 Статистика, 🏆 Топ, 📋 Кампании, 🔔 Конверсии, 🛎
  Уведомления, 📅 Сводка, 🌐 Язык, 📖 Помощь — localized across all seven
  languages; a tap sends the label and `orbitraTelegramResolveCommand()` maps it
  back to the command through the chat's language, so there is no slash syntax to
  memorize. The "/" quick-command menu (`setMyCommands`) is registered per
  language code plus a default, together with `setChatMenuButton`, on every bot
  save and once a day from the poller. Inline keyboards: a language picker under
  `/start` and `/lang`, one button per campaign on `/campaigns` (tap opens the
  detail view), state-and-toggle buttons on `/notify` and `/daily`. Language
  taps answer their callback query and re-pin the keyboard in the chosen
  language. `/start` now pins the menu immediately — `/start` is all the setup a
  new chat needs.
- **Conversion notifications and the daily summary speak seven languages.** Both
  were rewritten onto the bot's single translation table (`botText`) — they used
  to carry private ru/en copies — and the daily summary actually sends now: the
  `/daily` toggle stored a flag nobody ever read. Delivery runs from the poller
  cron before the mode gate, so both webhook and polling installs get it, guarded
  by an atomic once-a-day claim (`telegram_daily_last_sent`) that is safe under
  concurrent crons, and honours the panel's `telegram_daily_time`.
- **Bot-IP entries keep their origin.** `bot_ips.source` (migration 50)
  distinguishes hand-added entries from feed-imported ones, and Clear All purges
  the manual ones without wiping the imported feed with them. CIDR matching in
  the cloak detector is now binary prefix math over `inet_pton` — one
  implementation covers IPv4 and IPv6 and neither needs gmp, which is not
  installed everywhere and whose absence used to be fatal to click serving.
- **Snapchat Ads source template**, placed with the other API-integrated sources.
  Two details would have been got wrong by copying the Facebook entry and both
  fail silently: the ad set macro is `{{adSet.id}}` in camelCase, and Snapchat
  exposes no `{{ad.name}}` at all — `ad_name` takes `{{creative.name}}`.
- **Offer selection on the cloak money page.** The Landing+Offer schema had a
  before/after radio; the cloak branch rendered neither the control nor honoured
  it. Both halves are in place now, with a guard: the deferred choice applies
  only when a landing is actually presented, otherwise the click would go
  onward with no offer attached.
- `tests/telegram_bot_test.php` — 55 assertions over the menu payloads, callback
  routing, the no-mutation guarantees, notification gates and the daily claim.

### Changed

- **The cloak diagnostics strip answers "over which period?"** It mounts the
  shared `DateRangePicker` — presets, calendar, typed fields, timezone — instead
  of a fixed yesterday-to-today window; a label restates the resolved range and
  zone in full, and "View in click log" follows the selected window instead of a
  hardcoded 24 hours that disagreed with the counts above it.
- **Campaigns metric headers carry status colour dots**, resolved from the
  user's own configured conversion types, so a column is identifiable at a
  glance and shows the same colour on both surfaces. The definition moved to
  `utils/conversionColors.js` beside the resolver it belongs with. Approve %
  deliberately has no dot — it is a rate, not a status.
- **Profitability renamed to Margin** — it is profit ÷ revenue, where ROI is
  profit ÷ cost. Genuinely different, and both earn their column.
- **The update check no longer holds the panel.** The "notify me" toggle now
  means no request at all; good answers are cached in settings for an hour and
  failures for ten minutes, the timeout dropped from 10 s to 2 s, and the manual
  button forces a live check (floored at one per 30 s) — an unreachable GitHub
  no longer costs a PHP-FPM worker on every mount.

### Fixed

- **The bot mutated state silently.** A bare `/lang` reset the chat to Russian;
  a misspelled language did the same; a bare `/notify` switched conversion
  notifications OFF — an easy unsubscribe by accident. All three now answer with
  the current state and a toggle button instead of touching anything.
- **Slash arguments were parsed as part of the command.** "/notify off",
  "/stats 7d" and "/campaign 12" all fell through to "unknown command". The
  resolver takes the first word of typed input; everything after it is the
  argument.
- **The bot quoted version 0.9.2.9 forever.** `config.php` never pulls
  `version.php`, so `ORBITRA_VERSION` was undefined in bot context and every
  welcome fell back to the hardcoded default. The bot requires it (guarded) —
  the welcome now names the real build, which doubles as a deploy marker.
- **Inline button taps went nowhere.** `setWebhook` and the poller's
  `getUpdates` requested only `message` updates; both now also request
  `callback_query`, so taps answer on every install.
- Campaign names containing `_`, `*`, `` ` `` or `[` no longer eat the message's
  own Markdown markers — user input is escaped at every interpolation site in
  message texts.

## [1.5.1] — 2026-09-05

### Added

- **Time on the landing, measured for every visitor — not only the ones who
  clicked through.** The existing `landing_at`/`offer_at` pair produces a number
  only when the visitor pressed the CTA, so a landing that bores everyone away
  reported nothing at all — exactly the page an operator is looking for, and
  exactly the question "is this landing bad, or is this audience wrong for the
  offer?" needs answered. Every page the tracker serves (local landings, PWA
  store pages, an HTML action landing) now carries a small timer; sites hosted
  elsewhere get the same one inside `tracking.js` / `kclient.js`, and
  `kclient.php` gained `$client->timerScript()` for PHP pages. It `sendBeacon`s
  to `/pixel.gif?action=lp` at 5/15/30/60 seconds and every minute after that,
  plus a final flush on `pagehide` and on the tab going hidden — so a closed
  tab, a killed browser or a dropped connection still leaves the last
  checkpoint behind. Only VISIBLE time accumulates: a tab parked in the
  background for an hour is not an hour of reading. Deepest scroll depth rides
  along, because "3 seconds at 8 %" and "3 seconds at 100 %" are different
  verdicts on the same page. Migration 49 adds `clicks.lp_seconds` and
  `clicks.lp_scroll`; the endpoint writes through `MAX()`, so a late,
  out-of-order or replayed beacon can only raise the number and never shrink
  it, and a fabricated one stops at the ceiling (a day / 100 %). The Logs
  traffic tab gained a **Time on LP** column (under 5 s highlighted, scroll
  depth beside it) and the click details modal both rows. Reports gained the
  *Time on LP*, *LP bounce rate*, *LP scroll depth* and *LP measured visits*
  metrics plus a **Time on LP (bucket)** dimension (0-5s / 5-15s / 15-30s /
  30-60s / 1-3m / 3m+); a visit that never reported — a redirect landing on
  someone else's domain with no tracking script, a bot that runs no JS, a
  pre-feature row — groups as *Unknown* rather than being counted as zero, and
  the bounce-rate denominator is measured visits, not clicks. The older
  `lp_time` dimension is now labelled **Time to offer (bucket)**, which is what
  it always measured. Test: `tests/lp_dwell_test.php` (31 HTTP checks).


### Changed

- **Clicks mean the offer funnel.** A landing view whose visitor already has a
  pre-bound offer (`offer_selection='before'`) used to count as a click, so the
  funnel and every ratio read off a mixed denominator. Clicks are now the offer
  funnel — direct-to-offer hits plus landing views whose visitor left through
  the offer link (`offer_at` recorded) — while visitors stay all hits, and
  CPV/EPV divide by visitors. Mirrored across the campaigns list SQL, the
  report aggregator, `ReportMetrics`, the Campaigns/Offers/CampaignReports
  totals and the pinned expectations in `tests/report_metrics_test.php`.

### Fixed

- **The Telegram bot could never receive a message on a fresh install** — the panel
  built its webhook URL from the headers of whatever request saved the token
  (`$_SERVER['HTTPS']` and `HTTP_HOST`), and the installer hands out
  `http://<server-ip>/admin.php`. Telegram calls a webhook back only over HTTPS,
  on a resolvable domain, with a certificate it trusts, so `setWebhook` was
  refused every time; the refusal was stored as a bare `telegram_webhook_set=0`
  and thrown away. The operator saw "bot connected" and "connection error"
  together, `/start` reached nothing, and the panel answered *No chats connected.
  Send /start to the bot first* — the symptom, blamed on the user, with the cause
  nowhere on screen. Three parts to the fix:
  - **Polling mode.** `telegram_poll_cron.php` asks Telegram for its updates
    instead of waiting to be called, so the bot works on a bare IP, on plain HTTP
    and behind a proxy — no domain, no certificate, no inbound connection. One
    pass long-polls for most of a minute and exits, so cron supervises it; a
    `flock` keeps two ticks from fighting over the same update stream (Telegram
    answers the loser with 409), and the offset is advanced *before* an update is
    handled so one malformed message cannot be replayed forever. Registered by
    `install.sh`, and it exits immediately on installs that use a webhook.
    Commands live in one handler that both entry points call, so the webhook and
    the poller cannot drift apart.
  - **Correct scheme detection.** `orbitraPublicBaseUrl()` reads
    `X-Forwarded-Proto`, `X-Forwarded-Host`, `REQUEST_SCHEME` and the server port,
    not `$_SERVER['HTTPS']` alone — behind Cloudflare or any TLS-terminating proxy
    the origin sees plain HTTP, so a perfectly good HTTPS install was building an
    `http://` webhook URL and failing the same way. `session_bootstrap.php`
    already read that header; the two now agree. The panel picks a webhook when
    Telegram could actually reach one and polling otherwise, and either can be
    forced.
  - **The reason, on screen.** Connecting reports what Telegram actually said
    instead of a generic "connection error"; the status card shows which mode is
    in use, `getWebhookInfo`'s `last_error_message` (delivery failures nothing on
    this side can observe), and — in polling mode — when the worker last reported
    in, so a missing cron line stops looking like a working install.

- **The Campaigns table kept scrolling its name off-screen.** With thirty
  chosen columns the checkbox/ID/Status/Name block slid under the metrics, and
  a clipped name stub was all that remained of the row's identity. The leading
  identity columns now pin to the left edge while the metric columns scroll
  beneath — in the header, the body and the totals row — painting opaque row
  backgrounds (base, zebra, hover) so nothing shows through. Dragging the name
  out of the leading block unpins it, and an empty name renders as `#id`,
  mirroring the mobile card's subtitle.
- **A stale column-width map survived a column-geometry change.** Stored widths
  are keyed by column id, so a reworked geometry kept reading an old map and
  winning over the new defaults; the storage key is versioned now, and stale
  maps age out instead of beating the new code.
- **TikTok/Meta server-side events lacked `content_id`** (PR #8 by @buninsan) —
  payloads now carry it best-effort, resolved from the AdCombo landing
  `_config.php` convention (`$products`), with a graceful fallback to the
  previous payload wherever the convention does not apply.


## [1.5.0] — 2026-09-03

First public release of the PWA + web-push stack (53 commits since v1.4.1):
PWA landings, web push campaigns on your own base, the content gallery — see
[docs/pwa-push.md](docs/pwa-push.md) and [docs/content-gallery.md](docs/content-gallery.md)
for the full guides. Findings from the v1.4.1 acceptance pass on the test
server (PWA phases 1–4) and the delivery-hardening campaign that followed.

### Fixed

- **Safe-page exclusion is resolved per campaign** *(documented after the fact —
  this shipped in 1.5.0 with no changelog entry, so a tester reporting "white-page
  views are counted as LP Views" could not tell it had been fixed).*
  `orbitraSafePageExclusionNeeded()` answered one global yes/no: it counted cloak
  streams on **active** campaigns and never read `exclude_safe_from_reports` at
  all. So one campaign with the box ticked filtered every other campaign's
  numbers, unticking it changed nothing anywhere, and a paused or archived cloak
  campaign got no exclusion at all — which is how Safe Page impressions ended up
  in Clicks and in LP Views. It is replaced by `orbitraSafePagePredicate()`, a
  per-row SQL predicate resolved from each campaign's own setting (flag false →
  count; key absent → exclude, since the checkbox renders ticked; disagreeing
  streams → exclusion wins; no cloak stream → count), applied at all six report
  surfaces including trends, whose inlined copy also carried a bare
  `cl.is_safe_page = 0` that silently dropped every NULL row. The four
  `str_replace('WHERE ', 'AND ')` call sites became `orbitraWhereToJoinCondition()`
  in the same pass: the bare replace rewrote *every* `WHERE` in the string and the
  new predicate's own subquery 500'd the campaigns, landings and offers lists.

- **`{subid}` reached the affiliate network as a literal string on the landing→offer
  hop** — the `/?_lp=1` transition ran the destination URL through
  `applyOfferMacros()`, which substituted `{clickid}` but not `{subid}`, while the
  main click flow substituted both. Every funnel with a landing page in it and
  `{subid}` in the offer URL therefore sent `cid={subid}` instead of the click id,
  and the network's sub-id parsing had nothing to bind a conversion to. The two
  paths now substitute the same set — `{clickid}`, `{subid}`, `{ip}`, `{country}`,
  the extracted tracking parameters and `{offer_id}` — and both drop the macros a
  click carried no value for, so a leftover `{utm_term}` no longer travels either.
- **A domain-bound PWA could not register its service worker** — a PWA served from
  a domain root registers `/lander/<slug>/sw.js` with `{ scope: '/' }`, which the
  browser only accepts when the script response carries `Service-Worker-Allowed`.
  PHP set that header, but `sw.js` was then handed to nginx with `X-Accel-Redirect`,
  which carries only a fixed set of upstream headers into the response and dropped
  it (along with `X-Content-Type-Options`) — so no worker was installed and push
  subscription on a bound domain was impossible. Service workers are now streamed by
  PHP itself (a few KB, once per install, so the freed-worker argument for X-Accel
  does not apply), and the generated vhost — plus the `install.sh` baseline —
  restores both headers on the internal assets location as a second line of defence.
- **`session_lifetime` was dead weight, so the panel expired after 24 minutes** —
  the setting has been seeded at 86400 since migration 8, but nothing ever read it:
  PHP's own `gc_maxlifetime` default of 1440 seconds applied, and an admin who left
  the panel open came back to every request answering 401 at once. The bootstrap now
  resolves the lifetime (constant → environment `ORBITRA_SESSION_LIFETIME` → the
  settings table, clamped to 5 minutes … 30 days), applies it to `gc_maxlifetime`,
  sweeps its own session directory (which the distribution's cleanup cron never
  sees), stamps each request so an active session never looks stale to an
  mtime-based cleaner, and enforces the idle cut-off itself.
- **The push subscriber list reported "0 subscribers" with subscribers in it** —
  `push_subscribers` called `fetchColumn()` on a prepared but never executed
  `COUNT(*)`, which returns `false`, so `total` was always 0 and the page count with
  it (the list could not be paged past the first 50).
- **A busy database answered with a raw SQLite error** — the every-minute crons hold
  the write lock in bursts, and any action unlucky enough to collide with one showed
  the operator `SQLSTATE[HY000]: database is locked`, which reads like data loss.
  Lock contention now answers `503` with `Retry-After` and a plain "the database is
  busy, nothing was changed, repeat in a few seconds"; the SQLite message goes to the
  error log with the action that hit it.
- **`save_user` silently demoted a user when the request omitted `role`** — the
  round-trip that protects stored permissions did not cover the rest of the row, so
  a partial save reset the role to `user`, blanked the email and reset the language.
  Absent keys now keep their stored values, exactly as `permissions` already did.

- **The PWA editor's domain picker was empty for anyone who had saved once** —
  `pwa_domain_options` treated `landing_id` as a filter ("the domains bound to this
  landing"), and the editor passes the landing it is editing. Before the first save
  the select is disabled; after it, the endpoint answered with the domains bound to
  a landing that was bound to nothing — an empty list, so no domain could ever be
  chosen. The parameter is now accepted and ignored: the client already finds its
  own binding by matching each row's `pwa_landing_id`, which is why every row
  carries it. Older frontend bundles keep working without a rebuild.
- **Every domain could sit at "waiting for DNS" with an empty server IP** —
  `core/ssl_manager.php` carried a private copy of the server-address detection
  ladder that did not know about the `server_ip_override` setting. On a machine
  where autodetection fails (no outbound HTTP, or a NAT-private egress address),
  the operator would set the address by hand, watch the settings banner confirm it,
  and still see every certificate stall, because the SSL gate was comparing A
  records against an empty string. It now delegates to the ORB-005 detector in
  `core/server_ip.php` — the same one the banner reads — and that detector falls
  back to a stale cache entry rather than answering "unknown" when a lookup fails.
- **"Re-issue certificate" died on `database is locked`** — the button shells out
  to certbot for tens of seconds and then writes, with the 5-second lock wait meant
  for ordinary page requests. An every-minute cron holding the write lock turned it
  into a raw `SQLSTATE[HY000]: General error: 5 database is locked` and changed
  nothing. Certificate re-issue and domain deletion now wait longer and retry the
  write, through the shared helper in `core/db_retry.php` — the same treatment the
  SSL queue worker already gave itself.

### Fixed — push delivery hardening (live-device diagnostics campaign)

- **The installed app never registered its service worker** —
  `navigator.serviceWorker.register()` sat at the bottom of the page script,
  below the standalone-app branch, so in the installed app (the only place
  iOS asks for push permission) no worker ever existed, and iOS home-screen
  web apps get a separate storage partition, so the Safari registration never
  carried over. Registration is now the first statement of the script and the
  whole subscription runs inside the worker (`orbitraSubscribe`,
  `pushsubscriptionchange`, activate-time self-heal, all under `waitUntil`);
  the page posts a message and leaves for the offer.
- **A slow-device subscribe livelock** — the iOS cold subscribe (first APNs
  handshake on mobile data) could exceed the 10s fail-safe, which redirected
  mid-subscription and killed it every time. The fail-safe is now 45s and only
  arms after the user granted permission; the silent sync is capped at 30s and
  no longer re-shows the prompt to users who already said yes.
- **The VAPID `k=` parameter carried a JWK thumbprint instead of the key** —
  RFC 8292 §3.2 says `k=` is the raw public key itself: the push service
  verifies the JWT against the key carried in `k=`. Every provider answered
  403 BadJwtToken. (403)
- **Every request body was padded to a full record — 4100 bytes, over Apple's
  4096 limit** — minimal padding (the 0x02 delimiter alone) per RFC 8291; the
  single-record cap keeps any body at or under 4096. (413)
- **Key derivation ignored RFC 8291** — the secrets combined through one HKDF
  keyed by the record salt instead of HKDF-Extract(salt=auth_secret,
  IKM=ecdh_secret) plus the record-salt stage; receivers derived different
  keys and the GCM open failed silently. The test now also decrypts a captured
  web-push (npm) reference record byte-exact. (201, silent drop)
- **The aes128gcm header omitted the keyid** — for Web Push the keyid IS the
  sender's ephemeral public key, the receiver's only copy; the header went out
  with `idlen=0`, so no browser could run its ECDH half while the service
  answered 201. Record overhead is now 103 bytes, the payload ceiling 3993, a
  max record exactly 4096 on the wire; the roundtrip test reads the keyid off
  the record instead of knowing it out of band. (201, silent drop, any browser)
- **The subscribers-tab test banner lingered over Messages** — the
  "test push accepted" info line survived tab switches and read as if the
  message composer had sent something; saving a message only stores a
  template. Info and error clear on tab change.

### Added

- **PWA landings** — store-style constructor (icon/screenshots from the gallery,
  ratings, reviews, themes, live preview), generated `manifest.webmanifest` +
  `sw.js`, in-app screen, funnel beacons (`pwa_intent_at`/`pwa_install_at`/
  `pwa_open_at` + push funnel columns + `push_fail_reason`), push subscription
  inside the service worker with self-heal on every app open and automatic
  `pushsubscriptionchange` re-subscribe, renderer auto-regeneration on version
  bumps (`RENDERER_VERSION`), `{vapid_public}` substituted at serve time so key
  rotation reaches installed apps, direct **domain → PWA binding**
  (`domains.pwa_landing_id`/`pwa_offer_id`, root serving, organic visits logged
  to the hidden `orbitra-pwa-organic` campaign), landing/PWA duplication.
- **Web push sending** — self-hosted VAPID (RFC 8292) + aes128gcm encryption
  (RFC 8291) in pure PHP; `push_messages` (manual + event kind
  install/lead/sale with `delay_seconds`, segments `all`/`reg0`/`reg1dep0`/
  `reg1dep1`, macros expanded at send time), `push_queue` + `push_sends`,
  `cli/push_cron.php` (every minute: flock, batches ≤300, 429 Retry-After,
  401/403 one retry with a fresh JWT, 404/410 ages the subscription),
  subscriber list with filters/ops/CSV export and a per-subscriber **test
  send** bypassing the queue, queue health strip, `/push_subscribe` ingest
  with endpoint/key validation and attribution-preserving upsert.
- **Content gallery** — media library (`media_folders`/`media_assets`,
  webp/jpg/png/gif ≤10 MB, sha256-named storage, soft delete) with folders,
  drag-and-drop upload and a shared **MediaPicker** (size contracts with
  aspect-locked cropping producing exact-size assets) used by the PWA, landing
  and offer editors.
- `tests/push_sender_test.php` (crypto incl. web-push reference vector),
  `tests/push_macros_test.php`, `tests/push_cron_test.php`,
  `tests/pwa_landing_test.php`, `tests/domain_pwa_test.php`,
  `tests/push_base_test.php`, plus
  `tests/lp_offer_macros_test.php`, `tests/session_lifetime_test.php`,
  `tests/pwa_domain_options_test.php` and `tests/ssl_server_ip_override_test.php`
  covering the fixes above that are worth a regression guard.

## [1.4.1] — 2026-09-01

Bugfix release: two user-reported fixes, no schema changes.

### Fixed

- **Affiliate Networks page crash (issue #7)** — since v1.4.0 the page failed to
  render with `ReferenceError: canWriteResource is not defined`: commit 606ec24
  wrapped the Create button in a permission check but never imported the helper
  from `utils/permissions.js`, and the bundler silently left the bare identifier
  in the production bundle. The import is restored, the check is computed once as
  `canWriteNetworks`, and it now gates every mutation control on the page (create,
  row edit, row delete, bulk delete) — mirroring the write actions of the
  `networks` resource in `core/resource_access.php`. A repo-wide sweep confirmed
  no other module uses a `permissions.js` export without importing it.
- **System Status messages follow the panel language** — the disk/CPU/RAM warnings
  and the database-size recommendations returned by `action=system_status` were
  literal Russian strings, so every user saw "Критически мало места на диске!"
  regardless of the interface language. The API now emits stable `messageKey`
  codes (`diskCritical`, `diskWarning`, `cpuCritical`, `cpuWarning`, `ramCritical`,
  `ramWarning`, `dbOver500`, `dbGrowing`) — the same contract the geo-DB warning
  already used — and the System Status page resolves them through the translation
  dictionary (8 new keys across all 7 locales; the recommendations row learned the
  `messageKey` handling the warnings row already had).

## [1.4.0] — 2026-08-31

Two features in one release: honest landing-funnel metrics with landing→offer
timing (a community report about inflated offer transitions), and real
server-side role enforcement with per-campaign scoping (issue #6).

### Added — honest LP funnel & landing→offer timing

- **Honest transition counters** — *Real LP clicks*, *Real offer clicks* and
  *Real LP CTR* count only clicks whose offer transition (`offer_at`) is
  recorded. A landing view whose visitor never clicked the CTA is no longer an
  "offer transition"; direct-to-offer clicks keep counting as their own
  transition. The new columns sit alongside the legacy ones everywhere —
  campaigns list, the campaign report constructor (with hover hints), the
  offers and landings pages, and the Lander → Offer preset — and the legacy
  columns keep their historical meaning.
- **LP Time grouping** — a new report dimension buckets the landing→offer
  seconds into 0-3s / 3-10s / 10-30s / 30-60s / 60s+ bands. The 0-3s band is
  bot/double-click territory and is usually the answer to "the tracker shows
  transitions but the network sees none". Pairs that never close group as
  Unknown.
- **Landing→offer timing now covers every landing type** — `landing_at` is
  written for redirect and action landings as well (previously local only) and
  by Click API v3 when the stream sends the visitor to an external landing.
- **External landings report their landing time** — tracking.js, kclient.js
  and kclient.php append the visitor's elapsed seconds (`_lt`) to the tracker's
  signed `/?_lp=1` transition link (never to a raw offer URL, so nothing leaks
  to the network); click.php synthesizes the landing→offer pair on its own row,
  and the transition backfills `landing_at` only when the tracker never saw
  the landing view. kclient.js also gains the `data-orbitra-offer` / `{offer}`
  offer-link contract tracking.js already had.
- **Click details** show Landing shown at, Offer transition at and the
  computed Time to offer.

### Changed — LP funnel defaults

- **New landing_offer streams default to "Offer selection: After the click"** —
  the offer is bound (and the transition counted) when the visitor actually
  leaves through the offer link, so LP clicks and LP CTR measure the CTA
  instead of reading ~100% by construction. Existing streams keep their
  setting, and both editor options now carry plain-language captions stating
  exactly what they count.

### Security — roles enforced, per-campaign scoping (issue #6)

- **Permission levels are enforced server-side** for non-admins across
  campaigns, offers, landings, traffic sources, affiliate networks, domains
  and logs: `none` → 403 on everything including the simple picker lists
  (`campaigns_simple` used to hand every campaign to any logged-in user),
  `read` → every write action 403s. The UI mirrors the rule: write buttons are
  hidden for read-only users and the permission modal offers only the real
  levels (Full / Read only / None; the never-implemented Selected/Own modes
  are gone for the other resources).
- **API-key minting is admin-only** — `generate_api_key` / `delete_api_key`
  were open to any logged-in user, who could create a write key under any
  `user_id`, including the admin's.
- **Campaigns gain real per-campaign scoping**: Full / Read only /
  Own + Selected / Selected / None. Migration 42 adds `campaigns.owner_user_id`
  (legacy campaigns are backfilled to the first admin so upgrades never
  orphan them) and a shared scope resolver filters the campaigns list, the
  picker lists, get_campaign, every campaign mutation (save/delete/bulk/copy —
  a copy belongs to the copier), conversions, logs, click details, postback
  logs, trends, cohort, and the dashboard aggregates via
  `getDashboardFilters`. Assigned campaigns are picked in the Users modal
  (Own + Selected / Selected reveal a campaign checklist).
- **Globally destructive actions stay out of scoped users' reach** — clear
  stats, Keitaro SQL import, conversion import and retroactive remap are
  admin/full-only and are not scoped per campaign.

Pinned by `report_metrics_test` (57 checks), the new
`tests/lp_transition_timing_test.php` (31 HTTP checks across the landing view,
signed transition, `_lt` synthesis, honest counters and buckets) and the new
`tests/resource_access_test.php` (52 checks over the admin/full/read/none/
own/selected matrix).

## [1.3.11] — 2026-08-31

The parked-domain release: two community-issue fixes, both backend — no
frontend files changed, so no rebuild is needed. Reported in issues #4 and #5.

### Fixed — parked domains in production (issue #4)

- **A domain's root campaign now resolves in production** — `index_campaign_id`
  ("Campaign to serve on the root path" in the domain form) was honoured only
  by `router.php`, the dev-server entry point; production nginx hands `/` and
  every unknown path straight to `index.php`, which never selected the field,
  so a parked domain's root answered "Campaign not specified." The root now
  serves the domain's campaign, and `catch_404` (previously dev-only as well)
  sends the host's dead paths there too — the alias lookup still runs first,
  so a live alias keeps winning over the domain setting.
- **A Disabled domain 404s the whole host in production** — `router.php`
  already refused everything on a disabled domain; `index.php` silently kept
  serving it. Both entry points now agree.
- An explicit `?campaign_id=` in the URL still wins over the domain setting
  (the workaround from the report keeps working), and the routing id is
  assigned to `$directCampaignId` only — it must not leak into the click's
  captured parameters (`orbitraCollectClickParams` picks up `$_GET` for
  cost-matching). Pinned by `tests/domain_root_campaign_test.php`: 21 checks
  across child-process blocks and a real-HTTP e2e reproduction of the report.

### Fixed — private postback key on install (issue #5)

- **Fresh installs no longer ship the public default key.** The report's
  premise (the settings-table override living inside the migration closure,
  skipped once the schema is current) turned out to be a misreading — the
  override sits outside the closure and runs on every request, and
  `tests/postback_route_test.php` (its Test 4 covers exactly the rotation
  scenario) passes. The report's underlying concern stands, though: `fd12e72`
  is public, so an install that never rotated it accepts forged conversions.
  `install.sh` now runs `cli/generate_postback_key.php` as www-data after the
  ownership handover: it boots the database (a fresh install has none until
  the first request), replaces the default with a random 24-hex key, and the
  install summary prints the finished postback URL. A key the operator already
  changed survives a re-install, existing installs are untouched (rotate in
  Settings → Postback), and config.php now documents that the override is
  deliberately outside the migration closure.

## [1.3.10] — 2026-08-30

The mobile-usability release: two frontend fixes from tester Addendum VI,
both verified in a real browser at 390 / 768 / 1280 px.

### Fixed — Campaigns

- **The name looks like what it is on both surfaces** — the desktop table cell
  rendered the name in `--color-text-primary` at medium while the mobile card
  used `--color-primary` at semibold; both have always opened the editor, now
  both say so. Checked on the light default theme with the orange-red primary —
  the combination the addendum explicitly left unchecked. Landings/Offers keep
  their plain name cells on purpose: one surface first, per the addendum.

### Fixed — CampaignEditor rotation rows

- **Below 640px the row is a placed grid, not a wrapped flex line** — six
  passes of flex-wrap / order / basis each fixed their stated aim and left the
  row wrong: a wrapped desktop row is decided by content width, not design
  (§2.70, whose author never saw his own grid build run). The row is
  `grid-cols-[auto_1fr_auto]` with explicit placements — toggle | name, badges
  and weight | action rail — and `sm:` restores the original single flex row
  (`sm:contents` dissolves the rail); grid placements are inert in flex, so
  nothing at 640px and above moves.
- **The name wraps instead of truncating at phone width** — a truncated offer
  name told the reader nothing (§2.62's original complaint); `break-words`
  below sm keeps long names readable — a four-line wrap verified with zero
  horizontal overflow at 390px.

## [1.3.9] — 2026-08-28

The SSL-and-lead-integrity release: four audited bugs fixed, the domain
workflow rebuilt end to end.

### Fixed — SSL (Bug 1, docs/TZ_SSL_CHAIN_AND_PRIVACY.md)

- **incomplete_chain vs an unreadable file** — `orbitraChainVerdict()` is three-state (ok / incomplete_chain / chain_unreadable); unreadable keeps status installed with a stored warning and burns no retry attempt, shown as an amber warning in the panel. Reads and existence checks work through the web user (`orbitraReadPrivilegedFile` with sudoers rules for the PUBLIC chain files only — privkey never; `orbitraLetsEncryptCertExists` via `sudo certbot certificates` under the existing sudoers rule). The re-issue button really re-issues: `sudo certbot delete` (only when a line exists; exit code checked and surfaced) + `--force-renewal` on the manual path. Migration 41 resets the backoff of domains falsely failed with incomplete_chain; schema 40 → 41.
- **Certificates issue on save** — `orbitraRunSslWorkerNow()` replaces the four `> /dev/null &` fire-and-forget sites: the worker (separate process, lock-retried writes) runs synchronously with its outcome in the response; PHP-FPM gets `set_time_limit(120)`; the sync run caps at 3 domains so bulk pastes answer fast. The worker cron moves hourly → every 5 minutes (upgraded in place by `orbitraEnsureSslCron()`), is flock-guarded (`var/ssl_worker.lock`) against certbot lock collisions, and survives locked-SQLite runs (`orbitraSslWriteWithRetry`). The Add-Domain submit shows a spinner with honest copy (domains.parkingSsl ×7).
- **install.sh opens 80/443 in ufw** when it is active — a fresh cloud VM with an SSH-only firewall showed a perfectly green install that was unreachable from outside. Also ships `cli/ssl_diagnose.sh` (read-only, root-vs-web-user comparison with an automatic verdict).

### Fixed — LeadForge (Bug 4)

- **No more fabricated lead success** — the `default:` branch of the generated order.php returned `{"status":"ok"}` without any HTTP request for adapter-less networks (adcombo, m1, monsterleads, trafficlight were selectable). Now: error log event, CRM-vault snapshot, honest 502 to the visitor, no tracker conversion. `LeadForge::networks()` is the single source of truth (label/placeholder/currency/payout + adapter flag) served by `GET leadforge_networks`; the frontend's drifted hardcoded list is gone; `buildBundle` refuses unknown / adapter-less networks and custom without an endpoint URL. Real AdCombo adapter per the public Incoming Orders API; m1/monsterleads stay adapter-less on purpose (cabinet-only specs — a blind adapter ships fabricated fields). Selector gains a My affiliate networks group (active affiliate_networks rows, read-only) with endpoint prefill and built-in adapter suggestions by name signature — offered, never substituted silently.

### Fixed — settings (Bug 2)

- **Scan protection saves and works** — privacy_enabled/action/redirect_url added to both global_settings whitelists with cross-field validation (redirect requires a valid http(s) URL), admin-only writes, GET backfill; unknown settings keys fail loudly (`unknown_settings` + the ignored list) instead of being dropped with status:success. index.php applies the chosen 302 / 404 / blank to unknown-alias requests (service routes unaffected). Verified live per action on a repo copy.

### Fixed — Domains (Bug 3 + rebuild)

- Custom-SSL fields reachable (the gate omitted ssl_source while the Custom button clears cloudflare_proxy); the table joins the centred fixed-layout system (static 9-column colgroup, dividers, 0 overflowing cells); two-row toolbar with a separate bulk-actions bar; Add-Domain modal restructured (flex-auto labels, full-width toggles, SSL-mode block relocated); `.page-table th` left-align trap fixed for dual-class tables; domains.sslModeAutoHint ×7.

## [1.3.8] — 2026-08-28

Table-polish follow-up to v1.3.7: the ellipsis only appears where something
is actually hidden, and values line up under their headers.

### Fixed — table cells

- **Stray "…" markers** — `text-overflow` cannot elide an atomic inline box (a flex wrapper, an input, an icon button), so a cell made of controls drew an ellipsis beside fully visible content the moment the content box came up a fraction short. `td`/`th` clip by default now; only real-text cells (`.cell-text`: id, group, metrics, URL, totals) keep the ellipsis, where the title tooltip still shows the full value. Plain headers (Actions, Payout) opt in via `th.cell-text`; SortableTh's inner `.truncate` was always correct.
- **Checkbox column** — 40px minus two 14px side paddings left 12px for a 14px checkbox: permanent overflow, permanent "…" next to every checkbox. `.col-check` gets zero side padding; verified non-overflowing across the tracker tables.
- **Centred values** — every tracker-table value, numbers included, centres under its centred header (inline `textAlign: right` removed from Campaigns/Offers/Landings/CampaignReports; `.action-buttons` justifies centre); the report tree column keeps left alignment so its depth indents survive.

### Changed — code hygiene

- All 31 ESLint errors cleared in the four tracker-table components: optional catch bindings (with a reason comment where the error is intentionally ignored), dead `settingsOpen` state, an unused `nextSortState` import and the orphaned `entityLabel` helper removed, and the duplicate `epv` key dropped from the Campaigns totals object. The 5 `react-hooks/exhaustive-deps` warnings are deliberately kept — dependency changes alter runtime behaviour and need per-case analysis.

### Docs

- `docs/TZ_SSL_CHAIN_AND_PRIVACY.md` — specification for the next fix wave: SSL chains stuck in `failed / incomplete_chain` (unreadable cert files conflated with genuinely incomplete chains), privacy settings that never persist (whitelist gap + unimplemented feature), the custom-SSL fields hidden behind an inverted gate, and the LeadForge CPA network selector — including the four adapter-less networks (`adcombo`, `m1`, `monsterleads`, `trafficlight`) whose generated `order.php` returns a fake 200 without any HTTP request, silently dropping leads.

## [1.3.7] — 2026-08-27

Table-UX release: the campaigns table's fixed identity columns become full
peers of the metric columns, and every cell clips at its own boundary.

### Added — table columns

- **Full column reorder.** One unified, persisted column order
  (`orbitra_campaign_col_order`) drives the header, the body rows, the
  totals row and the colgroup — fixed columns (ID, Status, Campaign,
  Actions, Group) and metrics drag alike, and the order survives reloads.
  Header/body/colgroup desync is structurally impossible: there is only
  one list. The old metric-only reorder (which rewrote the customizer's
  visibility list) is replaced; reconciliation keeps the stored order in
  step with customizer and finance-filter changes without storage
  migrations — fixed ids always render, metrics only while visible, new
  metrics append.
- **Sort arrows and resize handles on the fixed columns.** ID, Status and
  Group show their sort arrows again (the columns always sorted on click —
  the affordance was hidden since v1.3.2), and all five carry resize
  handles with per-browser width persistence. Actions renders through the
  shared `SortableTh` with a new `sortable={false}` prop (grip + resize,
  no arrow — nothing to sort by); the checkbox column stays locked as the
  40px anchor.
- **Readable drags.** A column reorder shows a compact opaque chip naming
  the column (`setDragImage` + `.col-drag-ghost`) instead of the browser's
  translucent snapshot of a whole wide header floating over the table; the
  drop target highlights with an opaque card background and a primary
  bar instead of a washed-out tint.

### Fixed — tables

- **Narrowed columns stop painting over their neighbours.** `overflow` on
  `td` defaults to visible: with `table-layout: fixed` a narrowed column
  rendered its nowrap content straight over the neighbouring cell's text
  and icons, while only the header ever clipped (via `.resizable-th`).
  Every `.tracker-table` th/td now has `overflow: hidden` +
  `text-overflow: ellipsis` — long content becomes "Name…" or a hard cut
  at the cell border. Rows paint an opaque background (the hover class
  still swaps the whole row), and buttons/icons inside flex cells keep
  their size (`flex-shrink: 0`) and are clipped rather than deformed.
- **A long campaign name truncates inside its cell.** `truncate` is a
  no-op on inline boxes and the name was an inline `<span>` in a
  colgroup-fixed 300px cell — it rendered onto the Group and Actions
  cells. The span is `block` now; the full name stays in the tooltip.
- **Header labels centre within their column in every table**
  (`.tracker-table` and `.page-table`; data cells keep semantic
  alignment — numbers right, names left). Vertical middle alignment
  extends to `.page-table` — Domains, Networks, Sources, Trends and
  Conversions join the tables that already had it.
- **The Actions column is sized for its four controls** (150px, was the
  110 sized for three — the kebab landed on the Group column's text).
  The Namecheap toolbar buttons render disabled until the status
  resolves (including on failure) instead of popping in after the fetch
  and reflowing the toolbar.

## [1.3.6] — 2026-08-27

Bugfix-and-performance release porting the tester's addendum V — the 14 items
of that report that are real in this repository. Left out by decision: the
§1.39 metric-semantics rewrite (our formulas are pinned by the operator's
v0.9.9.2 resolution and tests), §1.40 safe-page per-campaign exclusion (the
tester's own port broke his panel with 500s and he reverted it), and the
bot-feed feature suite (a feature, not a fix — separate plan).

### Fixed — metrics

- **The Visitors column finally counts visitors.** `visitors` was a duplicate
  alias of `SUM(uniq_global)` at four query sites (two in `api.php`, two in
  `ReportMetrics.php`), so the panel could show Clicks *higher* than Visitors
  — an impossible relationship, since a click cannot happen without a visit.
  It is now `COUNT` over the same filtered rows; uniqueness keeps its own
  `unique_clicks_global` column. The pinned test expectation was asserting
  the old alias and is updated with a comment.
- **The Campaigns totals row agrees with the backend again.** `grandTotals`
  had no `visitors`/`unique_clicks_global` keys (the totals read 0 / dash
  while rows totalled correctly), and its own copies of `cpv`/`epv` divided
  by `lp_views` where the backend divides by clicks. The keys are added and
  the formulas now mirror `orbitraComputeDerivedMetrics`, including eCPC and
  eCPM which the totals row could not show at all.

### Fixed — backend

- **The deferred DNS refresh survives its second domain.** The v1.3.5
  deferred pass prepared its UPDATE once and reused the handle across
  iterations of `orbitraResolveDomainDnsState()` — which issues its own
  queries on the same connection between them. On the live FPM install the
  first domain refreshed and every one after failed with SQLITE error 21;
  error 5 (lock contention against the every-minute crons) simply lost the
  refresh. The statement is now prepared per iteration and the write retries
  three times with a 250 ms pause on a `locked` message. The same
  prepared-per-connection fix applies to the ad-credentials loop in
  `ad_entity_statuses`, which had the identical reuse shape.
- **New: ad-entity status cache (schema 40).** Every Ad/AdSet/Ad Campaign row
  in a report carries a live status toggle, fed by one Graph call per entity
  per open — roughly 25 requests on an ad-level report. Under a rate limit
  every call failed and every open retried all of them, so the account never
  got a window to clear the limit (1,064 logged `User request limit reached`
  errors on the tester's install). Successes now cache for 5 minutes and
  failures for 15; a cached failure serves nothing rather than a fabricated
  ACTIVE, and the panel's own toggle invalidates its row on success.

### Fixed — panel

- **The dashboard poll no longer fires on every tab.** Seven parallel
  requests every 10 seconds, gated on login alone — ~60,000 a day against
  the single SQLite writer, and the actual cause of "reports are slow"
  (the report SQL itself measures 47 ms). The interval is scoped to the
  Dashboard tab, slowed to 15 s, and skipped while the tab is hidden.
- **The date range survives reloads and navigation.** Campaigns persists its
  range in localStorage, the report overlay in sessionStorage (the Report
  button clears it, so every fresh open starts at the default). A stored
  preset is kept by id and re-derived through `getPresetDates()` on mount —
  "today" still means today tomorrow, not yesterday's dates under a today
  label. The picker passes its preset id as an optional third `onChange`
  argument and accepts an `initialPreset`, so a restored range highlights
  the right chip; the other four callers are unchanged.
- **A refresh inside a report returns to that report.** The overlay is
  mirrored in the URL hash (`#report`, `#report/<id>`), read on mount to
  seed both the overlay and the campaign selection, and kept in step via
  `replaceState` — Back still leaves the page rather than walking through
  every open and close.
- **The Campaigns Actions column fits its four controls** (three quick
  actions + kebab): 150px instead of the 110 sized for three, which landed
  the kebab on the Group column's text.
- **The Namecheap toolbar buttons no longer reflow the toolbar.** They
  rendered only after the status fetch resolved, so the layout depended on
  network timing. Both render from first paint, disabled until the status
  answers (including on failure — a dead check must not leave dead buttons).
- **Rotation rows wrap below `sm`.** The name block takes `basis-full` so
  name and badges get their own line with the weight and controls beneath;
  at phone width the three `flex-shrink-0` siblings squeezed the name to
  zero and `truncate` removed it entirely. `sm+` restores the single-row
  layout unchanged.
- **The rotation toolbar group wraps at all five schema sites** — the inner
  group holding AUTO / Split Evenly / Add had no wrap and ran past the card
  once Auto added a fifth control.
- **The Conditions popover is a bottom sheet below `lg`** (its 320px
  right-anchored panel hung off the left edge of a phone); the existing
  fixed backdrop provides the tap-outside exit. Desktop positioning is
  untouched behind `lg:` prefixes.
- **The date picker panel is a bottom sheet below `sm`** with
  non-shrinkable preset chips — `whitespace-nowrap` does not stop a flex
  child being squeezed, and the labels compressed into each other.

## [1.3.5] — 2026-08-26

Mobile-first bugfix release porting the tester's addendum IV — all 12 items
of that report that exist in this repository. His fork-only work (the
aurora theme arc, the ash theme removal, a content-fade wrapper) stays out,
as does the `user_preferences` infrastructure proposal, which needs its own
plan rather than a port.

### Fixed — mobile panel

- **Domains, Affiliate Networks and Traffic Sources render as stacked cards
  below `lg`.** The three pages were still seven-to-nine-column tables
  reached by dragging sideways on a phone. The complex cells — the domain
  status badge (a seven-branch conditional), the SSL cell, the actions row,
  the source URL cell (link + HTTP status + two conditional check buttons)
  — are extracted into shared render helpers both views call, so the
  desktop table and the mobile cards cannot drift apart.
- **Modals below 480px are full-height sheets** (`100dvh`, safe-area
  insets; `viewport-fit=cover` was already set). A centred floating card
  left the footer of tall forms below the fold with the page visible
  behind it. The sheet geometry is `!important` because several modals
  carry inline width/padding/border-radius on `.modal-content` — scoped to
  the media block only.
- **Mobile card titles clamp to two lines** instead of truncating to a
  shared prefix — `Facebook Ads - [IN] - P…` made four consecutive
  campaigns indistinguishable. Actions moved down to the subtitle row, so
  every card keeps one header shape.
- **Toolbar controls release their fixed widths below 480px**
  (`tb-release`/`tb-search`/`tb-hide-sm`): the fixed 140–260px inputs and
  selects share rows instead of stacking one per line, the main search
  takes a full row, and labels the icon already conveys (the word
  "Columns", "Search:"/"Status:") hide.
- **The report's pinned name column unpins below 480px** — at phone width
  it consumed most of the table. Implemented with an explicit
  `report-pinned-name` class on exactly the three left-pinned cells, not
  an attribute selector, so the bottom-pinned totals row cannot be caught.
- **The Conversions filter grid stops overflowing** — `auto-fit` collapses
  to one column below the `minmax` floor while the search cell still
  spanned two.
- **Five `min-width: auto` overflow traps fixed** (the Update page git
  block, the Campaign Reports and Trends tables, the Affiliate Networks
  table that had no scroll container at all): `overflow-x: auto` without a
  width constraint is a no-op when the flex item is free to grow instead.
  `<main>` gets `overflow-x: clip` — not `hidden`, which would create a
  scroll container and break sticky table headers — so one wide child can
  never drag the viewport sideways. The report table also gets
  `touch-action: pan-x` so iOS does not lock the sheet to one scroll axis.
- **84px top padding below 480px** — `pt-32` (128px) is sized for the
  desktop navbar and stranded the page title in empty space on phones.

### Fixed — backend

- **The domains endpoint honours its DNS cache TTL.** `$dnsCacheTtl` was
  computed and never consulted — a cached status was served "regardless of
  age", so it could be stale forever. Stale rows now serve their last known
  status instantly and are refreshed after the response via
  `fastcgi_finish_request()` (capped at the same 20 lookups; on non-FPM
  SAPIs the deferred pass falls back to an inline refresh with the
  remaining budget, so staleness cannot outlive the TTL on dev installs
  either). The per-lookup debug `error_log` is gone — it turned
  `php_errors.log`, the early-warning channel for click loss and the
  Cloudflare automation, into routine chatter.
- **The SSL queue selects `ssl_source`** and writes an
  `awaiting_dns_for_ssl_switch` reason into `ssl_error` when the Cloudflare
  auto-detect overrides an explicit Let's Encrypt/custom choice, instead of
  silently clearing it. The column was missing from the queue's own SELECT
  — a guard reading a column the query never fetched fails open and
  silent. The code is translated in all 7 locales.
- **Login failures return an `invalid_credentials` code** the frontend maps
  through `t()`, falling through verbatim for anything else — an English
  panel no longer greets a wrong password with Russian prose. The remaining
  ~54 localised `message` strings migrate incrementally, one handler at a
  time.

## [1.3.4] — 2026-08-26

Bugfix release porting the tester's addendum III — the part of that report
targeting this repository. His fork-only work (a themed `Dialog` component to
replace native `alert`/`confirm`, Cloudflare zone automation, the
`clicks_unsaved.jsonl` spill file) stays out, as do the two host-configuration
items (`ProtectSystem=full` drop-in, the `ssl-cert` group) which are documented
in `CERTBOT_SETUP.md` territory, not source.

### Fixed — domains & SSL

- **Import from Namecheap was dead on Domain Management.** The toolbar button
  wired `onClick={openImport}`, so React passed the `SyntheticEvent` as the
  account id; the `??` chain accepted it and `JSON.stringify` threw on the
  circular `__reactFiber$` reference — the request never left the browser and
  the modal showed a generic network error. The handler now accepts only a
  real numeric id (`typeof accountId === 'number'`) and falls through to the
  active account, so future miswiring is inert.
- **Opening and saving a domain reset its SSL configuration.** The edit modal
  never loaded `ssl_source`, `custom_ssl_cert` or `custom_ssl_key`, so Save
  wrote the defaults over the stored values — including wiping custom
  certificate paths. All three load from the row now (the list API already
  returns them via `SELECT d.*`).
- **The Cloudflare proxy toggle changed the tracker's row and nothing else.**
  `save_domain` never called `CloudflareApi::upsertDnsRecord()`, so turning
  the proxy off left the orange cloud in place, the SSL queue's pre-flight
  kept seeing edge IPs (`waiting_dns`), and the next hourly run's
  auto-detect flipped the flag back — a control that appeared dead and
  self-reverting. The previous flag is now read *before* the UPDATE and a real
  change is pushed to Cloudflare through `orbitraCloudflareSyncDomain()`
  (which gained a `$proxiedOverride` parameter; parking behaviour is
  unchanged). Success clears the cached `dns_status`/`dns_checked_at` (the A
  record just changed target) and the response carries `cloudflare_sync`;
  failure is `error_log()`ed without aborting the save.
- **The proxy toggle and the SSL Mode buttons contradicted each other.**
  `ssl_source` is now the single source of truth: the Cloudflare button
  highlights on `ssl_source` alone (it used to light simultaneously with
  Let's Encrypt when the proxy was on), every writer keeps both fields in
  step (proxy on promotes to `cloudflare_origin`, off demotes it back to
  `auto`, Custom clears the proxy — an origin cert behind the proxy is Full
  Strict, a different setup), and all writers use booleans instead of a
  boolean/number mix. On load, an auto-detected proxied domain
  (`ssl_source = 'auto'`, flag 1) still shows the flag on, so an unchanged
  save cannot silently flip it.
- **One locked write aborted the whole hourly SSL queue run.** The
  Cloudflare auto-detect UPDATE inside `orbitraProcessSslQueue()` ran without
  error handling, and a single contended SQLite write terminated the cron for
  every remaining domain. Wrapped in `try`/`catch (\Throwable)` +
  `error_log()`, matching the treatment the login and Namecheap counters
  already received.
- **Certificate source invisible in the SSL Status column.** The source
  (`letsencrypt` / `cloudflare_origin` / `custom` / `self_signed`) lived only
  in the icon's `title` attribute; it is now labelled beside the icon for the
  `cloudflare` and `installed` states.
- **Domain Management toolbar: labels wrapped mid-word and Check DNS ignored
  the theme.** The row wraps as a unit (`flex-wrap`) with `whitespace-nowrap`
  labels, and Check DNS is a `btn-secondary` instead of a hardcoded success
  fill that outshouted the primary action and broke under theming.

### Fixed — network & diagnostics

- **Namecheap and Cloudflare calls could stall on IPv6.** The tester measured
  `curl -6` failing outright on his host while `curl -4` succeeded;
  `CURLOPT_CONNECTTIMEOUT` applies per connection attempt, so a stalled AAAA
  connect consumed the whole `CURLOPT_TIMEOUT` budget before IPv4 was tried.
  `CURLOPT_IPRESOLVE_V4` is now set in `NamecheapClient`, `CloudflareApi`,
  `CloudDetector` and `CurrencyRates`, matching what the ad-API clients
  already did.
- **38 catch sites replaced the real error with a constant.** `t('common.networkError')`
  swallowed `e` at every failure site in the panel, discarding diagnostics the
  backend goes to real trouble to produce (the Namecheap IP-whitelist hint,
  HTTP statuses) and hiding client-side exceptions that never touched the
  network. All sites now prefer `e?.message` with the constant as fallback.

### Fixed — i18n

- **`domains.sslCloudflare` was defined twice in all 7 locales.** The SSL
  status tooltip (line ~891) silently overrode the SSL Mode button label
  (line ~837), so the button rendered the long tooltip text in every
  language. The status key is renamed `sslCloudflareStatus`, and a
  `sslSelfSigned` label joins the set for the status column.

## [1.3.3] — 2026-08-25

Bugfix release porting the portable half of the tester's addendum II. The
other half of that report (aurora/carbon/terminal/ash/slate-mono themes, the
neon retune, a 17-theme pre-paint) targeted the tester's own forked theme
system, which has never been part of this repository and stays out.

### Fixed — build size

- **Production builds shipped unminified.** `build.minify: false` in
  vite.config.js read like a debugging convenience that was never reverted.
  `minify: 'esbuild'` ships identical behaviour at 3.16 MB / 891 kB gzipped
  instead of 5.26 MB / 1.11 MB gzipped. The follow-on chunk-size warning is
  acknowledged; `manualChunks` vendor splitting was deliberately deferred
  because it touches import structure.
- **Rebuilds were not reproducible: content hashes changed on every build.**
  Tailwind v4's automatic source detection scanned `frontend/dist/` (tracked,
  so not ignored), so each build's output changed what the next build saw —
  a control rebuild could never come back clean. `@source not "../dist"` in
  index.css pins the scan surface; consecutive builds now produce
  byte-identical assets (and ~0.5 kB less CSS compiled out of build-output
  strings).

### Fixed — report dimensions

- **`isp` and `asn` were collected but unreachable** — populated clicks
  columns absent from `$allowed_dimensions` (campaign_report). Added with
  `NULLIF(..., '')` so unresolved lookups group as Unknown instead of
  forming a bucket of their own.
- **Seven dimensions added to the Group By picker**: Campaign Name, AdSet
  Name, Ad Name, UTM Placement, Source, ISP, ASN. The name/label dimensions
  resolve through the existing generic `param_*` / `custom_*`
  parameters_json handler (no backend entry needed); verified live —
  `param_source` groups real `google` clicks.
- **The picker's dimension list was the fourth copy of a list that must
  agree with three others** — label map, i18n map, and a hardcoded inline
  array that ended at `sub_id_5`; nothing enforced agreement, and a missing
  entry made the dimension invisible with no error. ReportCustomizerModal
  now declares a single `REPORT_DIMENSIONS` registry: the picker renders
  from it and both maps are derived. New labels added to all 7 locales.

### Fixed — panel chrome

- **The login screen ignored the theme system entirely** — a hardcoded gray
  gradient page, white card, indigo accents and slate borders meant the
  first screen of the product was a white rectangle on dark themes. Rebuilt
  on `--color-*` tokens across all 12 modes; the fake terminal in the
  password-recovery modal stays dark by design. `:root` also gained the
  missing `--color-warning-border` / `--color-danger-border` (light
  palettes inherited nothing before).
- **Dark themes flashed the light default on every cold load** — the
  attribute was only set once App.jsx's theme effect ran. index.html now
  applies the saved theme before first paint with a shape-checked inline
  script (no duplicated allowlist: an unknown id matches no CSS block and
  React canonicalizes on mount; `custom` is skipped), and paints a static
  splash inside `#root` that React replaces on mount.
- **Update and worker-health banners hardcoded six amber Tailwind classes**
  — unreadable on dark themes despite the warning tokens existing in every
  theme block. Both banners use the tokens now, banner text uses text
  tokens (the icon carries the signal), and the clickable area gained a
  keyboard path (role/tabIndex/Enter/Space).
- **Update dismissal never persisted** — the ✕ was component state only,
  so the banner returned on every reload. It now writes
  `orbitra_update_dismissed` with the version it dismissed, and the
  `check_update` response compares against `latest_version`: dismissing
  1.3.3 silences 1.3.3; 1.3.4 appears normally.
- **Boot and loading states hardcoded `bg-gray-900` / `border-blue-600`** —
  the boot screen drops its own background (inherits the themed body) and
  both spinners use the primary token.
- **Closing the report overlay left the campaign selection armed** —
  CampaignReports is rendered by Campaigns.jsx, so the list never unmounted
  and "Delete selected (1)" stayed live against rows scrolled out of view.
  `onClose` clears the selection now.

## [1.3.2] — 2026-08-25

Bugfix release ported from the tester's verified live install (the 13-item
addendum to the v1.3.0 audit). Server-side these changes are already running
and verified against a live Facebook-Ads account; this release brings the
repository level with them.

### Fixed — ad status reads (report play/pause toggles)

- **Graph v26 removed the `?ids=` batch parameter — every ad status read
  failed silently.** `fetchEntityStatuses()` (new in the aggregator engine)
  reads paused/active state one request per id
  (`/{entity-id}?fields=id,status,effective_status`): Graph answers
  `HTTP 500, code 100 "The ids query parameter is deprecated in v26.0+"` on
  the batch form and enforces v26 behaviour regardless of the requested
  version. Non-2xx answers now leave an `error_log()` line with the id and
  HTTP code — before the fix, the failure passed through four layers that
  each discarded it, and every toggle rendered ACTIVE, indistinguishable
  from "nothing is paused".
- **New `ad_entity_statuses` api.php action** — the read side the toggles
  were missing: internal (`tracker_`) campaigns answer from the campaigns
  table, ad / adset / ad-campaign ids from the Graph API through the same
  connection resolver as the toggle (extracted into
  `orbitraResolveFacebookConnectionId()`, shared so read and write can never
  disagree about whose token to use). Partial answers are success;
  `catch (\Throwable)` still returns whatever resolved locally.
- **`entityStatus` merge made the first value permanent** (CampaignReports)
  — `setEntityStatus(prev => ({ ...data.data, ...prev }))` spread `prev`
  last, so stale keys overrode every subsequent server read for the
  component's lifetime and a pause never survived reopening the report.
  Server wins by default now; only ids with a toggle in flight keep their
  optimistic value, and `togglingIds` joined the dependency array so the
  post-flight re-read reconciles a failed command.
- **`CURLOPT_IPRESOLVE_V4` on every Graph call the aggregator engine
  makes** — the engine had missed the §1.1 CAPI fix; `httpGet()` (account
  reads, insights, status reads) and `updateEntityStatus()` now pin IPv4
  like the rest of the Facebook paths.

### Fixed — panel

- **Entity ids leaking into Landings' saved metric columns** — the Offers
  guard (`FIXED_OFFER_COLUMN_IDS` + write-back repair) ported verbatim;
  Landings' fixed set is wider (`url`, `last_event`, `type`, `group_name`
  beyond `name`/`state`), so more ids could leak.
- **Campaigns `columnDefs` desynced from render order** — the colgroup
  listed `actions` last while the table drew it fifth, so every column
  after the mismatch drew at a neighbour's width with no error anywhere.
  The list now mirrors render order (with a comment stating the
  constraint), and the table layout changed with it: **Actions moved from
  the far right to fifth position** (with a dozen metric columns to the
  right, far-edge actions needed horizontal scrolling to reach), **the six
  fixed columns are locked** (no resize handles, explicit widths, one-time
  purge of stale stored widths — stored widths take precedence over
  `col.width`), sort chevrons hidden on ID / Status / Group, alias chips
  removed from the row and the mobile card (alias stays in the URL builders
  and search), the 320px name cap removed, and the row menu trimmed to
  Update costs / Duplicate / Clear stats / Delete (Edit, Copy link and
  Open in new tab duplicated the name click and the Actions icons).
- **Copy-link `window.alert()` replaced** — silent copy plus a transient
  toast; a new theme-aware `CampaignUrlModal` (URL as one continuous
  selectable run, macros highlighted) is the fallback shown only when
  `copyToClipboard()` returns false — on plain-HTTP panels that is the one
  surface where the URL can be selected by hand.
- **Three components bypassed `utils/clipboard` and failed silently on
  plain-HTTP installs** — Postback Settings, the Feedback page and the MCP
  page called `navigator.clipboard.writeText` directly; all three now go
  through the shared helper (execCommand fallback) and only report success
  when a transport actually worked.
- **`.modal-content`'s `overflow-y: auto` clipped the DateRangePicker
  popover in the Conversions Log** — Apply/Cancel and the timezone select
  were unreachable. Vertical scrolling moved inward to the conversions
  table's own wrapper; `overflow: visible` on this modal only. (Third
  distinct ancestor found clipping that popover; porting it to
  `document.body` remains the recommended upstream fix.)
- **Timezone chip wrapped mid-date** — the trigger button got
  `whitespace-nowrap`. (The last-segment + underscore rendering was already
  correct in the repo.)

### Operations

- **`install.sh` enables php-fpm `catch_workers_output`** — the stock
  pool config ships it commented, so every application `error_log()` line
  went to a discarded stderr; several silent failures in this batch were
  invisible for exactly that reason. Best-effort sed across the installed
  pools, non-fatal.
- **Rotation optimiser cron runs every minute** (was `*/5`) — a stream set
  to a 5-minute re-check interval must actually be re-checked every 5
  minutes; non-due streams are skipped cheaply.

### Changed (not regressions)

- **`floor_pct` removed from the optimisation conditions UI** — the panel
  exposes Metric / min confirmed sales / lookback days / cap % / re-check
  interval. `floor_pct` still ships at its default via `ROTATION_DEFAULTS`
  (spread first by `setAutoCfg`), so saved configs are unchanged and the
  cron's `floor_pct >= cap_pct` guard still holds.
- **Effective-status badges in the report** — rows badge `Disapproved` /
  `In review` only, states the toggle itself cannot show; parent pauses are
  deliberately not badged (the parent row already displays them).

## [1.3.1] — 2026-08-25

Bugfix release from a 22-item audit of a live Facebook-Ads COD setup
(India, cloak stream active): five silent data-corruption faults, the
timezone family, and a sweep of panel correctness issues.

### Fixed — cost & attribution

- **CostImporter matched UTC click dates against platform-timezone spend**
  — ad platforms report spend by the ad account's calendar day; comparing
  it to `date(created_at)` (UTC) put every pre-morning click on the wrong
  day, so a non-UTC account (here `Asia/Kolkata`) reconciled to nothing.
  The importer now resolves the account's timezone (explicit override →
  connection field mapping → engine credentials → cached live Graph
  lookup, one call cached for a day) and shifts `created_at` per spend day
  — evaluated on the day itself, so DST boundaries land correctly.
- **Cost no longer attributed to safe-page (cloaked) clicks** — reports
  exclude safe-page traffic, so spend spread over it vanished from every
  surface; attribution now targets money-side clicks, with a fallback to
  all clicks for periods that have none (pure crawler days), counted in
  the returned stats.
- **`campaign_report` ignored the safe-page exclusion** — v1.1.11 applied
  it to Campaigns, Landings, Offers and the dashboard but missed the
  report; on the audited data the report showed 363 clicks where ~90 were
  real, with every derived metric wrong to match.

### Fixed — CAPI delivery

- **Unmapped conversion statuses dropped silently** — `enqueue()` returned
  without a trace when `resolveEvent()` found no Meta event, which is what
  a custom conversion type shadowing a built-in status (`hold` in COD)
  does; both the Facebook and TikTok paths now write a system log line
  (INFO for deliberately blank mappings, WARNING otherwise).
- **Pixel Vault test button hardcoded `proxy_url => ''`** — the profile
  itself carries no proxy (it lives on `campaign_pixels`), so a dead proxy
  tested healthy and then failed in production; the test now exercises
  every distinct transport the profile is actually delivered through, with
  proxy credentials stripped from the response.
- **curl pinned to IPv4 with a 10s connect budget** — `graph.facebook.com`
  publishes unroutable AAAA records; curl burned its connect timeout on
  v6 and the failure read as a resolver fault. Applied to the direct CAPI
  send, the TikTok send (which also honors the row's proxy now) and the
  queue worker.
- **The queue worker and aggregator ship scheduled** — `install.sh` now
  installs `postback_queue_cron.php` (every minute; the worker takes a
  lock, so overlaps are free) and `aggregator_cron.php` (*/15), with the
  same marker/idempotent pattern as the existing crons.

### Fixed — timezones

- **Campaigns and the Conversions Log never sent `?timezone=`** — every
  timezone change issued a byte-identical request; both now send it and
  list it in their fetch dependencies.
- **One shared timezone store** — six components each kept a private
  `useState(localStorage)` copy, so two mounted views could show
  different periods and CampaignReports could disagree with itself; a
  `useTimezone` hook (module-level value + subscribers + cross-tab
  `storage` sync) replaces them all, and the dashboard refetches on a
  zone change.
- **`$dbTzOffset` no longer taken at request time** — the SQLite offset
  applied to *historical* conditions is now anchored to the midpoint of
  the requested range (exact for any range inside one DST period; a range
  straddling a transition picks the offset covering most of it, leaving
  at most an hour wrong at the boundary instead of a whole range).

### Fixed — panel correctness

- **Modals render beneath the navbar** — the navbar sits at z-1500 and
  five overlays overrode `.modal-overlay` downward (1100/1200) or skipped
  the class; the modal scale is documented in `index.css` (2000 overlays,
  2050 in-modal fullscreen panes, 2100 secondary modals) and every
  override removed or raised.
- **Column widths never persisted** — Chrome can fire
  `lostpointercapture` before `pointerup`; the reverting handler won the
  race, snapped the column back and the commit call returned at the
  guard. Both release paths commit now; the `moved` guard still rejects
  genuine orphaned drags.
- **Entity field ids leaked into Offers' metric columns** — restored
  metric ids are validated on load (and repaired once in storage) against
  the real metric table minus the fixed columns, so `name` / `state` /
  `affiliate_network_name` can no longer render as raw column names.
- **Totals footer misaligned** — Landings/Offers footer cells added
  `px-4 py-3` on top of the `.tracker-table tfoot td` rule; the 14px
  horizontal padding is now documented as a contract with the body cells.
- **Zero conversions in success green** — footer formatters in
  Landings/Offers match their row formatters (`0` renders plain).
- **SQLite integer booleans rendered as `0`** — `Boolean(...)` guards on
  the `is_local` / `is_template` conditional renders.
- **Campaign name suggestion is idempotent** — re-applying no longer
  echoes the traffic source into the product segment
  (`Facebook Ads - Facebook Ads - [IN]`); the parts the builder appends
  are stripped back off first, and an empty product is omitted rather
  than padded with a placeholder.
- **Timezone chip shows real city names** — tz-database underscores are
  stripped (`New_York` → `New York`).
- **IP2Location sentinel strings passed through as values** — the "This
  parameter is unavailable in selected .BIN data file" placeholder (and
  its relatives) became every visitor's ISP, disabling ISP-based bot
  filtering; `normalizeGeoString` treats them as empty, including on the
  fallback-DB fill path.
- **Dead `isBot()` removed from index.php** — defined and never called;
  `CloakDetector::matchedBotList()` already performs the same check
  against the same tables from every entry point (the
  `function_exists('isBot')` detour is gone from the detector too).
- **Unicode arrow glued to a variable in a log string** — the aggregator
  cron's `→` is now outside the interpolation.

### Added

- **Worker health** — a `worker_health` API action plus an amber panel
  banner (7 locales) surface the three failures that are invisible by
  design: the postback/CAPI queue worker not scheduled or stalled (pending
  events age), the cost aggregator not running on its cadence (heartbeat
  written by the cron), and custom conversion types shadowing a built-in
  status with no Meta event mapped.
- **Sortable Landings headers** — the byte-identical private
  `SortableTh` copies in Campaigns and Offers moved to one shared module
  (`common/SortableTh.jsx`, with `sortRows` / `nextSortState`), and
  Landings joins them.
- **`FacebookAdsEngine::accountTimezone()`** — reads the ad account's
  IANA timezone from Graph for the importer's live lookup.

## [1.3.0] — 2026-08-23

Working-analyzer release: resizable columns in every table, Click/Conversions
Log modals, `kclient.php` 2.0 for secondary pages, and honest test-suite green.

### Added

- **Resizable columns everywhere**: one shared `ColumnResize` module gives the
  Campaigns, Offers, Landings, Logs and Conversions tables (plus the campaign
  report and report customizer) drag-to-resize headers — widths persist per
  table and restore to default. `overflow:hidden` on the resize handle's
  header cell is load-bearing: without it the sticky header paints over the
  neighbouring handle.
- **Click Log and Conversions Log modals**: the Click Log keeps its cloak
  quick-filters (ALL/SAFE/MONEY) and W1/W2 detail fields, now in a modal
  reachable from both the Campaigns list and the stream cards in the campaign
  editor; a matching Conversions Log modal rides along.
- **Shared `campaignUrl` helper**: campaign URLs are built in one place by the
  Campaigns list and the campaign editor.
- **Domain column in the Campaigns table**: `api.php` now joins `domains` on
  `campaigns.domain_id` and selects the name.
- **`kclient.php` 2.0**: on secondary pages of the same site
  `restoreFromQuery()` picks the click back up from `_subid` and restores
  this click's offer from the session (id-matched, so a stale session cannot
  hand over another click's offer); `getOffer(42)` keeps working in the
  bare-id form the integration panel documents; choosing a specific offer
  now *replaces* the tracker's own `offer_id` on the transition link instead
  of appending a second one. New docs page `docs/tracking-client-php.md`,
  linked from the integration panel alongside Keitaro's.
- **KClient direct-destination macros**: `{subid}`, `{ip}` and `{country}`
  are substituted on the KClient path exactly like the campaign-link path —
  an offer URL written with `{subid}` no longer reaches the network empty.

### Fixed

- **Rotation optimiser cost-gating**: EPC is no longer cost-gated — earnings
  per click has no spend term, so EPC configs run on zero-cost campaigns;
  only ROI still requires cost. Pinned in the allocator and cron tests.
- **Test-suite hygiene**: four stale tests aligned with shipped behavior —
  the TikTok `resolveEvent` pixel-first signature (7483d75), unknown postback
  statuses now recording for retroactive mapping instead of a 400 (ORB-012),
  and the DNS/nginx regression tests skipping on hosts without the fixtures
  instead of failing red. The whole suite runs green.

## [1.2.0] — 2026-08-23

Mobile + PWA + rotation auto-optimiser release: the panel is finally usable on
a phone, installs to the home screen, ships content-hashed assets (the
"hard-reload after update" era is over), and streams can hand their
landing/offer weights to a cron that reweights them by real performance.

### Fixed

- **The panel was a 980px desktop on phones**: the frontend shipped no viewport
  meta at all, so mobile browsers rendered a virtual desktop and every `lg:`
  breakpoint already in the code never fired. One tag
  (`width=device-width, viewport-fit=cover`) plus the mobile layout below.
- **"Create stream" menu was dead on touchscreens**: opened on hover; now on
  click, with 44px touch targets.
- **router.php ate real root files**: `/sw.js` (and any real file at the domain
  root) fell into the campaign-alias branch and died as an empty 200; a
  `file_exists` guard mirrors Apache's `RewriteCond !-f`.

### Added

- **Mobile layout**: five list screens (Campaigns, Offers, Landings,
  Conversions, Logs) switch to card rows below `lg` via a shared MobileCards
  component; the campaign editor lays out in one column; pagination and report
  toolbars wrap.
- **PWA**: the manifest is served by admin.php itself so `start_url` always
  matches the real entry (/admin.php or the secret admin path — a static file
  could never cover both); icons 192/512 + maskable + apple-touch; installable
  to the home screen.
- **Service worker**: panel shell network-first (offline fallback only),
  hashed dist assets stale-while-revalidate; new builds swap on reload via an
  update toast — never mid-session. No skipWaiting.
- **Content-hashed build assets**: vite emits `index-[hash].js|css`, admin.php
  resolves them through `.vite/manifest.json` (also heals a stale shell after
  a partial deploy); the `?v=filemtime` cache-buster and the hard-reload
  advice are retired.
- **Rotation auto-optimiser**: an Auto toggle per stream landing/offer list
  with a metric (confirmed sales, CR, EPV, EPC, ROI); a */5 cron recomputes
  weights from the same report-metrics engine over a rolling 7-day window
  (safe-page clicks excluded, bots kept); moves are budgeted (cap 70%, floor
  5%, ≤20pp per run, warm-up items keep their share, rounding always totals
  100); every decision is audited per item in `stream_rotation_log` (migration
  39, keyed by a rotation key inside `schema_custom_json` — stream ids churn
  on campaign save); `save_campaign` sanitises auto configs (cost-dependent
  metrics require cost, clamps) and hands cron-owned weights back — the editor
  round-trips a stale copy that must never resurrect moved weights.
  `rotation_status` feeds the editor cost availability + recent decisions;
  install.sh schedules the cron.

## [1.1.11] — 2026-08-23

Cloak evidence + reconciliation release: every cloak reason now names the fact
that triggered it, the numbers finally agree across every report surface, and
the diagnostics panel survives databases the earlier migration build had
already stamped.

### Fixed

- **Cloak numbers disagreed between screens**: the date-filtered Campaigns list
  counted safe-page clicks (M+N) while Landings/Offers and the dashboard
  excluded them (M). All four surfaces now share `orbitraSafePageExclusionNeeded()`,
  and the filter is `COALESCE(is_safe_page, 0) = 0` everywhere — pre-observability
  rows (NULL = money-side) stay visible instead of silently vanishing (SQLite
  `= 0` excludes NULL).
- **`cloak_summary` window vs report timezone**: the panel floored its days in
  UTC while the Campaigns list bucketed in the report timezone; it now uses the
  same `$dbTzOffset` shift (users.timezone, `?timezone=` override) and returns
  the exact window it computed (`window: from/to/timezone`).
- **Diagnostics panel survives a degraded database**: missing
  `cloak_suppressed_stats` no longer fatals the panel (suppressed falls back to 0).

### Added

- **Evidence in every cloak reason**: `crawler_or_tool_ua:curl/`,
  `iprange_datacenter:52.95.0.0/8` (the matched CIDR — `IpRanges::match()`
  returns the list's own line), `bot_isp:hetzner`, `bot_blocklist:<rule>`,
  `geo_country:US`, `device_type:Mobile`, `ip2proxy_high_fraud:87`,
  `hosting_isp:aws`. Split on the first `:` (IPv6 CIDRs safe); commas/newlines
  stripped, evidence capped at 64 chars; pre-change rows without `:` stay valid.
  Threshold logic and aggregation go through `reasonCode()` so verdicts and
  grouping are unchanged.
- **Cloak panel → Click Log deep link**: the diagnostics card opens the log
  pre-filtered (route, 24h window, stream); the Click Log modal gets
  ALL/SAFE/MONEY tabs + hours/stream filters, and click details show ISP, ASN,
  proxy type, verdict and reasons.
- **Self-heal DDL for `cloak_suppressed_stats`**: databases stamped with the
  current schema version by an earlier build of the cloak migration never re-ran
  it and were missing the table (root cause of "empty cloak diagnostics"
  support cases); the table is recreated idempotently on every boot.
- **Bot-ISP blocklist in the Keitaro format**: one provider per line matched as
  a whole phrase (commas/dots/apostrophes belong to the name); a line splits on
  commas only when every segment is a plausible standalone entry (legacy
  format); generic corporate suffixes (inc/ltd/llc/limited/gmbh/corp/co/sa/ag/
  bv/oy/pty/plc/network/services) and sub-3-char entries are ignored by the
  router and warned about next to the settings textareas via the mirrored
  `frontend/src/utils/botIspList.js`; lookaround matching so "ZSCALER, INC."
  hits a dot-less haystack.
- **Group By star + last-applied** in the report customizer (starred default →
  last applied → country; stored under `orbitra_report_group_by`); the Report
  button in Campaigns follows a single ticked checkbox.

Suite: 45 PASS (4 known env-dependent fails). Locales at 3366-key parity (7
languages). dist rebuilt.

## [1.1.10] — 2026-08-23

Hotfix + editor usability release. The Landings table fix is critical for anyone on 1.1.9.

### Fixed
- 🩹 **CRITICAL: Landings table rendered as dashes (v1.1.9 regression)** — the table rewrite mapped `FIXED_LANDING_COLUMNS` into the cell renderer passing the column OBJECT where a string id is switched on; no case matched, so ID/Status/Name/Group/Type/URL/Last Event all fell through to `default: '-'`. The checkbox cell was also filtered from the body while its `<th>` stayed, shifting every metric one column left of its header. Rows now render every fixed column and the checkbox cell; header and body column counts match. (Offers.jsx audited — not affected: its rows render inline cells.)
- 🖱️ **Column drag-and-drop never started (Campaigns, Offers)** — three stacked causes: the grip lived inside the sort `<button>` and a native drag cannot begin on an interactive descendant; `SortableTh` was defined in the component body, so every render remounted its DOM and the dragover highlight cancelled the drag mid-flight; `handleThDragStart` dropped the event, so `dataTransfer.setData` was never called — Firefox refuses to start a drag without a payload. The grip is now its own drag source (`draggable` + `onDragStart` + grab cursors), the `<th>` remains the drop target with the highlight, `SortableTh`/`SortIcon` live at module scope (sort context via props), and the drag payload + `effectAllowed = 'move'` are set. CampaignReports.jsx has neither the button nor the remount problem and gets the Firefox payload fix only.
- 🎛️ **Navbar dropdowns rendered behind report overlays** — the navbar (`fixed top-0 z-[1000]`) forms a stacking context, so its gear and user-menu dropdowns (z-[100] inside) painted below the report overlay and the dashboard-settings overlay (both z-[1100]) exactly where the dropdowns open. The navbar layer is raised to z-[1500] — above page-level overlays, below true modals (z-[2000]); the mobile drawer and its backdrop move as a pair (1501/1499) to keep their original relation to the bar.

### Added
- 🔌 **Traffic-source-driven parameter buttons** — "Facebook Parameters" and "Add All Tracking Parameters" now derive from the campaign's traffic source (`traffic_sources.parameters_json`, the same `{alias, param, macro}` rows `orbitraSourceParamAliases()` reads): layer 1 emits `param={{macro}}` per source row in the source's order with no duplicate keys (campaign custom parameters appended, explicit beats template); layer 2 emits `param={alias}` plus the tracker-native macros the chips offer (`subid, clickid, country, ip, cost, sub_id_1..3`), skipping any alias the source already declares. The Direct-URL preset MERGES into the existing query instead of wiping it: hand-typed pairs are preserved verbatim (never re-encoded — `{macros}` must not become `%7B`), user values win on key collisions, no key is emitted twice, re-clicking is idempotent. Without a source picked, the Facebook defaults remain as a fallback with a one-line hint (new key, all 7 locales).
- ⚖️ **"Split Evenly" + live share badges in stream Offers/Landings lists** — a shared `isSchemaItemEnabled` helper mirrors `selectWeightedItem()`'s filter verbatim (`state` disabled/paused, `is_active` false/0/'0`), so what the button splits is exactly what the router rotates. The split gives the rounding remainder to the first enabled item so enabled weights total 100; paused rows keep their weight; nothing is rewritten on toggle — the button is the explicit action. The static `%` next to weight inputs is replaced by a live share badge (weight / enabled-total, one decimal, the same badge style the stream rows use, '—' while paused). Row dimming uses the same helper, so a `paused` item no longer looks active.

**AFTER UPDATING, HARD-RELOAD THE PANEL ONCE (Ctrl/Cmd+Shift+R)** — `index.js` has a stable filename and browsers cache the old build.

## [1.1.9] — 2026-08-22

Facebook tracking resilience, cloak geo-safety warnings and full metric parity on Landings/Offers.

### Added
- 🩹 **Auto-heal for double-`?` query strings** — a leading `?` in the Facebook Ads URL-parameters box (or a cloaker concatenating onto a URL that already had one) made PHP swallow every key between the two `?` into the first parameter's value — including the routing keys (`token` / `campaign`), so the click was lost before it could be logged. Healing now runs **before campaign routing** in all 3 entry points (index.php, click.php, Click API v3): the corrupted first value is repaired and every swallowed key is recovered; `utm_placement` is captured into `parameters_json`. Healing only triggers on a literal `?` in the query string — normal traffic is untouched.
- 📘 **"Facebook Parameters" copy button** in the campaign editor — copies the clean tracking-parameter string (strictly without the leading `?`), Meta macros plus the campaign's custom parameters, for direct pasting into Meta Ads Manager.
- ➡️ **"Add All Tracking Parameters" preset** for Direct-URL streams — appends the full macro set (`{subid}`, `{clickid}`, `{campaign_id}`, `{adset_id}`, `{ad_id}`, utm_*) in one click; unresolved `{macros}` are stripped from final redirect URLs (index.php + Click API) so literals never reach the affiliate network.
- 🔍 **Cloak observability (W1–W4, full spec)** — the cloak is no longer a black box:
  - **W1 verdict persistence** — clicks carry `cloak_verdict` (`money`/`passive_safe`/`targeting_safe`/`js_safe`), `cloak_reasons`, `is_safe_page`, `isp`, `asn`, `proxy_type`, `cloak_sensitivity`; a shared logger (`core/click_logger.php`) produces them identically on all three entry points.
  - **W2 surfaced in the UI** — Analytics → Clicks gets Route / Reason / Destination / ISP / ASN columns and campaign/route/reason filters; the campaign editor cloak card shows live diagnostics via the new `cloak_summary` endpoint.
  - **W3 no more silent zeros** — safe-page clicks are **logged by default** on new streams (`log_safe_clicks`, `is_safe_page=1`); legacy streams keep their old behavior via the schema-v38 migration; **Exclude Safe Page clicks from reports** (`exclude_safe_from_reports`) keeps metrics clean while the click log stays complete; every suppressed hit increments a per campaign/stream/day/verdict counter (`cloak_suppressed_stats`).
  - **W4 geo-targeting safety** — a country allow-list with no geo database no longer silently rejects 100% of traffic as `geo_country`: such visitors are marked `geo_unknown` with a configurable `geo_unknown_action` (`safe` default / `money`); the campaign editor and the Geo Databases page warn whenever filters run without a readable database (`geo_targeting_ready` in `global_settings`), including ASN-database degradation for the ISP blocklist.
  - Operator guide rewritten as `docs/cloak-how-it-works.md`.
- 📊 **Full 65+ metric parity on Landings/Offers** — registrations, deposits, bots/proxies, per-status revenue (hold/rejected/trash/registration/deposit), the real-revenue family, stream/global uniques and avg LP→offer time are actually selected and computed now: previously the SQL never fetched those counters, the new columns showed zeros and `real_roi` reported a bogus −100% on every row. Both pages get the customizable metric table (presets, column customizer, totals row) matching the Campaigns page.

### Fixed
- 🎛️ **Stream rotation honors per-item disable toggles** — an individually disabled (paused) offer or landing inside a custom stream schema no longer receives traffic; weighted selection filters inactive items before counting weights, in all 3 entry points.
- 🌍 **Locale parity in all 7 languages** — the Facebook-parameters keys, tracking-preset keys and "Group / Product" shipped English-only before (t() falls back to English); Chrome-extension floating widget remembers its drag position.
- 🖥️ **Admin system-status warnings render again** — `system_status` now returns `messageKey` (AdminPage renders `t(admin.${w.messageKey})`), fixing warnings that serialized to literal "message" keys.
- **AFTER UPDATING, HARD-RELOAD THE PANEL ONCE (Ctrl/Cmd+Shift+R)** — `index.js` has a stable filename and browsers cache the old build.

## [1.1.8] — 2026-08-19

Analytics: multi-select entity filters (campaigns, offers, landings) in Trends and Cohort — plus the fixes that made the earlier attempt invisible.

### Added
- 🎯 **Entity filters in Analytics** — multi-select dropdowns for campaigns, offers **and landings** (group selection, in-dropdown search, select all / clear) on both the Trends and Cohort views, with active-filter badges. Selections feed parameterized `IN (...)` queries through the whitelisted `campaign_id` / `offer_id` / `landing_id` fields; `landing_id` is newly accepted by both the trends and cohort filter whitelists.

### Fixed
- 🕳️ **The filters from the earlier attempt never appeared** — both feature commits changed only `frontend/src/` and never rebuilt `frontend/dist/`, so the panel kept serving the pre-feature bundle. The dist is rebuilt and committed now. **Hard-reload the panel once (Ctrl/Cmd+Shift+R) after updating** — `index.js` has a stable filename and browsers cache the old build.
- 🔁 **Cohort ignored the new filters** — its fetch `useEffect` listed only date/granularity dependencies and never re-ran when campaigns/offers/landings were selected; it is now keyed on the memoized `fetchCohort` callback.
- ⚡ **Dropdowns use the lightweight `*_simple` endpoints** — entity lists load via `campaigns_simple` / `offers_simple` (both now expose `group_id` for grouping) instead of the heavy report JOIN lists.
- 🌍 **"No results" translated** — the dropdown's hardcoded English empty-state string replaced with `analytics.noResults` across all 7 locales.

## [1.1.7] — 2026-08-19

Hotfix: landing assets behind nginx ended in redirect loops (500s) — a nested regex location broke the internal-asset hand-off.

### Fixed
- 🛟 **Nested regex location broke `/_internal_assets/`** — the generated vhost (and the `install.sh` baseline) placed a `location ~* \.(…)$` whitelist block *inside* the `/_internal_assets/` prefix location. A nested regex location under an `alias` breaks alias inheritance in nginx, so asset hand-offs looped into 500s. The block is flattened — no nested location; PHP keeps doing path resolution, the extension whitelist and MIME validation before the hand-off, so the security checks live where they already were.
- 🚑 **Fail-safe detects the broken config variant** — after a `git pull`, servers carry the fixed templates while `/etc/nginx` still holds the broken block until `nginx_sync.php` runs. The PHP fallback now pattern-matches the nested-regex variant (`X-Orbitra-Asset-Fallback: broken_nested_regex_detected`) and streams assets from PHP until the config is regenerated.
- 🧭 **vhost generation order** — `$needsSelfSigned` was computed *after* the Cloudflare-only block consumed it; the self-signed list is now built first and the Cloudflare-only block diffs `$selfSignedDomains` directly.

> Nginx servers: re-run `sudo php cli/nginx_sync.php` once to replace the broken location block.

## [1.1.6] — 2026-08-19

Landing assets are guaranteed to load across Incognito, WebView, blocked cookies and Cloudflare proxy, and SSL gets an explicit per-domain mode.

### Added
- 🔀 **SSL mode selector in Domains** — Let's Encrypt (auto-issued) / Cloudflare (proxy mode; the generated vhost restores the visitor's real IP from Cloudflare's IPv4+IPv6 ranges and honours `CF-Visitor` for HTTPS detection) / Custom (own certificate and key paths). UI strings in all 7 locales.
- 🧰 **Install smoke tests + landing diagnostics** — `install.sh` verifies the `_internal_assets` nginx location, ACME webroot writability, the self-signed certificate and nginx config syntax after install; `cli/check_landings.php` diagnoses landing/offer directory permissions, nginx completeness, ACME accessibility, SSL presence and a sample asset fetch.

### Fixed
- 🧩 **Intelligent HTML rewriter for served landings/offers** — absolute asset paths (`/css/style.css`) are rewritten to relative (`./css/style.css`) before the base tag is injected, and a JS polyfill keeps anchor-link smooth scrolling working under the base tag. Wired into every `orbitraInjectBaseTag()` call point.
- 🧭 **Campaign-aware referer fallback** — referer/conversion resolution understands campaign URLs (`/bd86o7dw`), resolving the landing or offer from the campaign's stream settings instead of only `/lander/<slug>` addresses.
- 🛟 **X-Accel-Redirect fail-safe** — when the nginx `/_internal_assets/` location is missing (config not synced), the tracker detects it and streams the asset directly from PHP with Range support (206 Partial Content) instead of failing.

### Removed
- 🗑️ **Bulk .txt/.csv import** — the upload buttons in Campaigns, Offers, Landings and Traffic Sources are removed by design; the Sources section stays reachable from the main navigation.

> Nginx servers should re-run `sudo php cli/nginx_sync.php` once for the Cloudflare-aware vhost blocks.

## [1.1.5] — 2026-08-19

SSL management rebuilt around per-domain verification and custom certificates, IP access control reworked with SUBID extraction in the traffic log, and a shared bulk-file-upload component across the panel.

### Added
- 🔐 **SSL management and verification (ORB-014)** — `core/ssl_manager.php` verifies certificate coverage per domain, the generated nginx vhost gains an HTTPS server block with a self-signed certificate for domains that are neither Let's Encrypt nor behind Cloudflare, and the Cloudflare Full (Strict) setup is documented in `docs/CLOUDFLARE_FULL_STRICT_SSL.md`. A 279-line regression test (`tests/nginx_config_regression_test.php`) locks the generated vhost shape, including server-block parsing and listen matching. **An existing nginx server needs `sudo php /var/www/orbitra/cli/nginx_sync.php` once** for the new vhost blocks.
- 📜 **Custom SSL certificates per domain** — upload your own certificate and key in domain settings (Domains UI, all 7 locales).
- 🧠 **SUBID extraction in the traffic log** — SUBID values are read from the click's parameters on the click path and in LeadForge; `tests/traffic_log_subid_test.php` and `tests/verify_traffic_subid.php` cover missing keys, malformed JSON and NULL parameters.
- 📤 **Bulk file upload** — a shared `BulkFileUpload` component with CSV parsing and per-file error handling, wired into Bot Settings, Branding, Campaigns, Landings, Offers and Traffic Sources, with matching `api.php` endpoints and a `cli/check_landings.php` inspector.

### Changed
- 🛡️ **IP access control reworked** (`core/ip_access.php`) alongside the traffic-log SUBID work.
- 📦 **Frontend bundle rebuilt** — the SSL and bulk-upload interfaces had been committed without a `dist` rebuild; this release ships them.

## [1.1.4] — 2026-08-19

Generated integration snippets spoke Russian to every user, regardless of the panel language.

### Fixed
- 🔤 **Tracking snippets now generate with English comments** — the code blocks in the campaign editor's Connection method (KClient JS/PHP, tracking script, banner blocks, click and conversion pixels, countdown / back-button / exit-intent widgets, WordPress shortcodes) carried Russian how-to comments hardcoded in the snippet templates, so an English- or German-language panel still produced pasteable code with Russian instructions. All template comments are now English, translated in place — deliberately not behind locale keys, because this is code the user pastes into their own site, not panel UI. The one remaining Russian string is intentional: `text_ru="Купить"` in the WordPress shortcode example demonstrates the multilingual parameter itself.

## [1.1.3] — 2026-08-19

Eight palette themes for the panel, hardcoded grays retired in favour of theme variables, and the repair of a frontend bundle that had shipped broken.

### Added
- 🎨 **Eight palette themes** — four color schemes, each in a light and a dark variant, selectable in Personalization: **Cobalt** (signal blue on white / on pure black), **Canary** (black CTAs on white; canary yellow on charcoal), **Parchment** (warm cream canvas with ink CTAs; ink canvas with cream surfaces), **Indigo** (violet-blue on a light canvas / on deep indigo). The palettes are ported from published brand design analyses under neutral color names — no brand names, marks, or fonts ship with them; the analyses themselves list Inter (already the app's stack) as the sanctioned substitute for their proprietary faces.

### Fixed
- 🌗 **Hardcoded grays retired** — leftover `bg-white` / `gray-*` Tailwind colors in Automation Settings, Admin Status and the campaign Tracking tab now use theme variables (`var(--color-bg-card)`, `var(--color-border)`, `var(--color-text-muted)`, …), so every theme — including the new dark palettes — paints those surfaces correctly instead of flashing light grays. The Tracking tab got more compact along the way: the options panel only renders for methods that have options, and the generated-code block went full-width with a compact copy button in its header.
- ➕ **A doubled "+ +" on the Add Cost Connection button** — the label string itself carried a literal `+` next to the `<Plus />` icon, in every locale.
- 🧱 **The Conversion Types page shipped broken since 1.1.2 — silently** — commit `7483d75` placed sibling JSX inside the page's `{!showForm ? (…) : (…)}` ternary without a fragment, so `ConversionTypesSettings.jsx` stopped compiling from that moment. Nothing flagged it because the shipped `frontend/dist` bundle predated the breakage: the 1.1.2 notes advertised the unmapped-statuses section, but the bundle users actually downloaded never contained it (0 references to its strings in the 1.1.2 `index.js`). The ternary's true branch is now wrapped in `<>…</>` and the bundle rebuilt — the unmapped-statuses UI reaches users for the first time.

## [1.1.2] — 2026-08-19

Postback observability and honest status mapping, routing consolidated into a single front controller, and performance work on the click path and analytics. Existing nginx servers need one `nginx_sync.php` run (see below).

### Added
- 📜 **Incoming postbacks log (ORB-001)** — every postback the tracker receives is now recorded as it arrives, before status mapping and attribution run, so a conversion that went missing or landed on the wrong status can be traced back to the exact request the network sent.
- 🧩 **Unmapped conversion statuses + retroactive mapping** — the Facebook and TikTok engines check custom status mappings before falling back to defaults, and a status that no rule maps is stored unmapped instead of being forced into a guess. A new section in Conversion Types Settings lists the unmapped statuses collected so far and lets you define a mapping for them; a mapping defined later is applied retroactively, reclassifying conversions already stored with that status.
- ⚡ **Landing assets via nginx X-Accel-Redirect (ORB-013)** — PHP resolves the asset path with its security checks, then hands the file to nginx through `X-Accel-Redirect`: nginx serves it with sendfile (zero-copy) while PHP is freed for the next request, so a landing page with 30 assets no longer ties up 30 PHP workers. The internal location serves only whitelisted asset types — everything else, including `.php`, gets `deny all`. **An existing nginx server needs `sudo php /var/www/orbitra/cli/nginx_sync.php` once** — the internal location lives in the vhost, not in the code. Apache installs need nothing manual.
- 🗂️ **Analytics performance indexes** — a new migration adds covering indexes on the `clicks` table for the analytics and trends filters, so grouped reports over large click volumes stop scanning the whole table.

### Fixed
- 🎯 **LeadForge no longer fabricates subids (ORB-011)** — the `bin2hex(random_bytes(8))` fallback that invented a subid for leads with no click context is gone. The subid is now verified tri-state against the `clicks` table: a lead with a stale or missing subid is rejected with a neutral customer-facing message and an entry in `system_logs`, while a lead is still accepted when the database is unreachable (remote deployments, DB errors) so availability never depends on the check.
- 🔒 **Cloudflare Flexible SSL redirect loop** — HTTPS detection goes through `orbitraIsHttps()`, which honours the `CF-Visitor` header, so the panel no longer bounces between HTTP and HTTPS behind Flexible SSL.
- 🌐 **One source of truth for the server's public IP (ORB-005)** — features that need the server's public address (SSL provisioning, integration hints) no longer each run their own detection with their own caching quirks.
- 🧱 **IntegrationsPage JSX fragment** — multiple sibling elements behind a conditional were wrapped in a fragment, fixing a render error on that page.

### Changed
- 🧭 **Routing consolidated into `index.php`** — `router.php` is deleted; `index.php` is the sole front controller and carries the two access guards ported from it: the Disabled Domain Guard (a 404 for domains marked disabled) and the Admin Access Guard (admin routes restricted per the domain's `admin_access` setting). The postback route and the conversion pixel path work through the front controller as well, returning a valid GIF with proper error codes, and are now covered by real-HTTP integration tests (ORB-010) instead of fakes.
- ⏱️ **Geo enrichment off the click path** — synchronous calls to external geo APIs during click processing are disabled; a click no longer waits on a third-party response before being redirected.

## [1.1.1] — 2026-08-18

A local offer hosted on the tracker could take a lead and then answer the buyer with a 404: the form's relative `order.php` never reached PHP at all.

### Fixed
- 🚨 **A local offer's form POST returned 404** — an uploaded offer is served inline at the campaign URL (`/pr6sxv41`), so the browser resolved the `action="order.php"` LeadForge writes against the domain root and posted to `/order.php`. Nginx claimed that path first: `snippets/fastcgi-php.conf` ends in `try_files $fastcgi_script_name =404` and nothing named `order.php` exists at the document root, so nginx answered with its own 404 and index.php's order bridge never ran. The generated vhost (`core/nginx_config.php`) and `install.sh`'s baseline now hand `/order.php`, `/offers/<id>/*.php` and `/lander/<slug>/*.php` to the front controller, which resolves the bundle and runs the handler in-process as it always intended to. **An existing server needs `sudo php /var/www/orbitra/cli/nginx_sync.php` once** — half of this fix lives in the vhost, not in the code.
- 🔁 **`success.php` was missing from the handler whitelist** — the generated `order.php` finishes with a relative `Location: success.php`, so the network could accept a lead and the buyer still land on a 404 one hop later. `orbitraBundleHandlers()` is now the single list every bridge reads: `order.php`, `thank_you.php`, `success.php`, `send.php`, `lucky.php`, `lemon.php` — plus `api.php` on the routes that carry the bundle's id in the URL, never at the domain root, where that name is the tracker's own admin API.
- 🎯 **Form actions are pinned to the offer's own URL** — a relative `*.php` action in a served offer becomes `/offers/<id>/order.php`, so the lead POST carries the offer id instead of depending on a cookie or a Referer surviving, and an Ezaff bundle's `api.php` sender can no longer collide with `/api.php`. In-page `#anchor` links, assets, and any absolute or external action are left alone — deliberately not a `<base>` tag, which would turn every "#order" button into a navigation off the campaign URL.
- 🔒 **Uploaded PHP is no longer executable straight off disk** — `/offers/<id>/order.php` used to go to PHP-FPM directly, running a file out of an uploaded archive outside the "Allow PHP landings" switch and its execution budget. Both bundle routes go through index.php now, and `/landings/<id>/*.php` — the storage directory behind `/lander/<slug>/`, not a public route — returns 404.

### Added
- 🧭 **`ORBITRA_OFFER_ID` / `ORBITRA_OFFER_URL` / `ORBITRA_OFFER_PATH`** — defined before any of a local offer's own PHP runs, on all three paths that execute it. A bundle that wants an absolute URL for itself can write `defined('ORBITRA_OFFER_URL') ? ORBITRA_OFFER_URL . 'order.php' : 'order.php'` and still work standalone.
- 🧪 **`tests/lander_order_route_test.php` grew to 50 checks** — `success.php` on both bridges, the offer-context constants, `/api.php` never claimed from a bundle, twelve form-action rewrite cases, and an assertion that the vhost generator and `install.sh` agree on the bundle routes *and* place them before the generic PHP handler.

## [1.1.0] — 2026-08-18

Conversion attribution for affiliate-network postbacks (Dr. Cash and every other `?subid=` integration) and the report query that had stopped parsing, plus conversion-failure monitoring, cloud-aware SSL provisioning, a Google Ads OAuth walkthrough, TikTok cost-connection fixes, and outbound TLS verification restored.

### Fixed
- 🚨 **Grouped reports returned a SQL error** — the `campaign_report` statement carried a `//` comment inside the SQL string. SQLite only understands `--` and `/* */`, so it rejected the whole statement and *every* layered report (Sub1…Sub30, Country, Day, Campaign, Offer…) failed instead of rendering. The guard it was attached to is now `HAVING COUNT(click_id) > 0`, and `tests/postback_attribution_test.php` fails if a `//` comment reappears there.
- 🔗 **Postback conversions were stored unlinked** — `postback.php` wrote only `click_id`/`status`/`payout`, leaving `conversions.campaign_id`, `offer_id`, `sub_id_1..5`, `ip` and `user_agent` NULL even though the matched click had all of them. The conversions log showed no campaign or offer, and its campaign/offer filters matched nothing. Every conversion is now stamped with its click's dimensions at ingestion (`core/ConversionAttribution.php`), and a repeat postback that only changes the status no longer rewrites the original attribution.
- 🎯 **`sub_id_1` is the click's own sub1, never the postback's `subid`** — `subid` is the tracker's click id (Dr. Cash carries it in `&sub1={subid}`); copying it into the sub1 dimension would give every conversion a unique Sub1 value. The sub dimensions are read from the click's `parameters_json`.
- 🔤 **Status words are matched case-insensitively** — a network sending `Approved` or `PENDING` used to be recorded as a conversion that belonged to no status group, which is how a campaign could show `Conversions: 1` with `Sales`, `Leads`, `Rejected` and `Trash` all at 0. Both `mapStatus()` and the report aggregates now lowercase before comparing, and the groups additionally cover `approve/accepted/paid`, `new/wait/waiting/processing`, `reject/decline/cancelled` and `spam/duplicate`.
- ↔️ **A status's own mapping rule wins** — with `trash_status=trash` *and* `rejected_status=rejected,trash` in the same postback URL, `status=trash` now stays Trash instead of going to whichever type happened to list it first.
- 📥 **CSV conversion import attributes rows too**, so a manual import cannot reintroduce unlinked records.
- 🧹 **Migration 33 backfills history** — existing conversions get `campaign_id`/`offer_id`/`sub_id_1..5`/`ip`/`user_agent` copied from their click. Rows whose click no longer exists are left untouched.

- 🔐 **Outbound TLS certificate verification restored** — `telegram_notify.php`, `telegram_bot.php`, `postback_queue_cron.php` and `core/LeadForge.php` issued cURL requests with `CURLOPT_SSL_VERIFYPEER => false`, accepting any certificate. Verification is now on by default and relaxed only when the environment explicitly says it is local (`APP_ENV=local`, `ORBITRA_ENV=dev`, `ORBITRA_SKIP_SSL_VERIFY=1`).
- 📊 **TikTok cost connection against API v1.3** — `advertiser/info/` is called with the `advertiser_ids` JSON array the current API expects, the Advertiser ID is accepted only as digits (smart quotes, zero-width characters and stray spaces from copy-paste are stripped), and failures name the cause instead of surfacing a bare code. The token field states that a **Marketing API** token with Ads Management / Reporting scope is required — an Events Manager token will not work.
- 🧯 **`core/SslConfig.php` did not parse** — it declared `private const` at file scope, outside any class, so the file was a syntax error from the moment it was added. Nothing required it yet, so the panel was unaffected, but it would have taken down any request that loaded it.

### Added
- 📡 **Conversion failure monitoring** — `core/ConversionMonitor.php` records why a conversion could not be created (unknown click, database error) to `var/logs/conversion_failures.log`, `api.php?action=conversion_monitoring` reports failure counts and rates over a window, and `conversion_monitor_cron.php` alerts through Telegram once the failure rate crosses a threshold. Run it every 5–15 minutes.
- 🔒 **Cloud-aware SSL provisioning** — `core/CloudDetector.php` recognises Cloudflare-proxied domains by IP range and response headers so Certbot is skipped where it cannot validate through the edge, `core/ssl_manager.php` checks DNS and passwordless-sudo prerequisites before requesting a certificate, and Domains gained a reissue action that reports why issuance failed. See `CERTBOT_SETUP.md` and `SECURITY_OPERATIONS_CHECKLIST.md`.
- 🛡 **`core/SslConfig.php`** — locates the system CA bundle across Debian, RedHat, Alpine and macOS layouts and builds stream contexts from it, for hosts whose PHP ships without a usable default.
- 🔑 **Google Ads 1-click OAuth setup guide** — an in-panel walkthrough for the Cloud project, redirect URI and developer token, plus `check_google_ads_oauth.php` as a CLI preflight that names the missing credentials. `.env.example` documents the variables.
- 🌐 **Locale coverage for the above** — SSL, Namecheap whitelist, TikTok token and Google Ads setup strings added across all seven languages.
- 🧪 **`tests/postback_attribution_test.php`** — the Dr. Cash path end to end: attribution payload, non-destructive re-postback, backfill, one-group-per-status, mixed-case status counting, and a Sub1 report row that carries clicks and conversions together.

## [1.0.9] — 2026-08-18

LeadForge 2.0 Reference Synchronization, 150-GEO validation engine, local PHP landing macro resolution, and complete OAuth setup guides.

### Added
- 🌍 **LeadForge 2.0 Reference Sync & 150-GEO Validation Engine** — validation rules for 150 countries with mobile operator prefixes, dynamic country switcher, live input digit-counter badges, Unicode name sanitation, and haptic feedback on mobile.
- 🔤 **Local PHP Landings & Offers Macro Resolution** — output-buffering macro substitution (`{subid}`, `{sub1}`, `{click_id}`, `{{subid}}`, `{data1}`, …) with cross-page Click ID hydration via cookies and sessions.
- 🌉 **Fail-Safe CPA Order Bridge (`order.php`)** — native support for 10 CPA networks (Dr.Cash, Webvork, Lucky.online, KMA.biz, TerraLeads, Leadbit, LemonAD, Everad, Ezaff, Custom Webhooks) with E.164 phone normalization, dual CRM logging, and multi-source Click ID resolution.
- 📖 **Setup guides & keys reference** — in-UI step-by-step instructions for **Google Ads**, **TikTok for Business** and **Facebook / Meta**, with 1-click copyable Authorized Redirect URIs and a Direct Token connection fallback.
- 🌐 **100% multilingual coverage** — translation parity across all 7 supported languages (EN, RU, UK, DE, ES, FR, ZH).

## [1.0.8] — 2026-08-18

LeadForge 2.0 Reference Synchronization, complete 150-GEO validation engine, dynamic country switching, interactive live counter badges, and universal multi-network CPA order bridge.

### Added
- 🌍 **Full 150-GEO Validation Dataset (`core/data/leadforge_geo_rules.json`)** — complete dataset derived directly from the reference LeadForge platform (`87.232.72.54`), covering 150 countries with exact international and national regexes, mobile network prefixes, min/max length constraints, dialing prefixes, trunk rules, and localized messages in 33 languages. Enriched with full rules for CIS countries (`RU`, `KZ`, `BY`, `UZ`, `UA`, `MD`, `GE`, `AM`, `AZ`, `KG`, `TJ`), India (`IN` +91), Europe, LATAM, and MENA/Asia.
- ⚡ **Reference JavaScript Validation Engine (`orbitra_adapter.js`)** — based on the reference validation template (`core/data/leadforge_validation_template.js`):
  - **Dynamic Country Switching**: Automatically updates validation rules, input masks, and counter helpers when a user changes the `<select name="country">` dropdown.
  - **Interactive Live Input Badge Counter**: Visual progress indicator showing digits entered and remaining (*«3 cifre inserite, 7 mancanti»* → *«Numero complete»*).
  - **Strict Unicode Name Validation**: Real-time filtering preventing numbers and invalid symbols in customer name fields.
  - **Haptic Vibration Feedback**: Device vibration on invalid input attempts on mobile browsers.
  - **Comprehensive Parameter Bridge**: Hydrates hidden tracking fields (`subid`, `click_id`, `sub1`..`sub5`, `utm_*`, `fbp`, `fbc`, `pub_sub_id`, etc.) across pages with cookie and `sessionStorage` fallback.
- 🚀 **Universal Multi-Network CPA Order Bridge (`order.php`)** — generated standalone handler with native integration for 10 affiliate networks:
  - **Dr.Cash**: `https://order.drcash.sh/v1/order` (Bearer token, client JSON, `sub1`..`sub5`).
  - **Webvork**: `https://api.webvork.com/v1/new-lead` & `api2` fallback (`utm_campaign` = `{subid}`).
  - **Lucky.online**: `https://lucky.online/api/v1/lead-create/webmaster` (`campaign_hash`, `subid1` / `subid`).
  - **KMA.biz**: `https://api.kma.biz/lead/add` (Bearer token, `data1`..`data5`).
  - **TerraLeads**: `https://t-api.org/api/lead/create` (SHA1 json+key checksum verification).
  - **Leadbit**: `http://wapi.leadbit.com/api/pub/new-order/{token}` (`flow_hash`, `sub1`..`sub5`).
  - **LemonAD**: `https://lemonad.com/api/v2/lead/create` (`click_id`).
  - **Everad**: `https://api.everad.com/campaigns/{offer_id}/order` (`X-Api-Key`, `sid1`).
  - **Ezaff**: `https://api.ezaff.com/send` (`click_id`, `pub_sub_id`).
  - **Custom Webhooks**: Full POST payload passthrough.
- 📱 **Automated E.164 Phone Normalization (`lf_normalize_phone`)** — standardizes local phone inputs into clean E.164 format with automatic prefix handling (stripping leading zeros, country dial code reconciliation).
- 💾 **Dual Logging & Failsafe Lead Storage** — simultaneously submits leads to the CPA network and logs complete raw lead snapshots into the Orbitra CRM Vault (`orbitraCrmRecordLead` / `/crm-ingest`), alongside local append logs (`leadforge.leads.log` & `orbitra_leads_backup.log`).
- 🧪 **Automated Synchronization Test Suite (`tests/leadforge_sync_test.php`)** — verified 150 GEO rules, adapter JS generation, order PHP generation across all 10 networks, and router containment.
- 📦 **Remote Reference Server Backup** — full `/opt/leadforge` directory archived locally to `remote_leadforge_backup/`.

## [1.0.7] — 2026-08-18

Modern Integrations Card Hub architecture, in-browser IDE & File Manager for local offers, and secure file operations API.

### Added
- 🗂️ **Modern Integrations Card Hub** — complete UI redesign of the Integrations page (`IntegrationsPage.jsx`) into a dual-mode Grid/Card Hub (Vercel & Stripe style). Replaces the old nested 240px double sidebar with a spacious responsive catalog. 25 integration services are organized across 4 categories (`Ads & Costs`, `Domains & SSL`, `Tracking & Sites`, `Tools & API`).
- ⚡ **Real-Time Live Status & Metrics** — dynamic pulsing status indicators on integration tiles display live connected account counts, real-time Namecheap balances, Cloudflare zone totals, Telegram bot connection state, and active API keys. Parallel data prefetching on mount (`loadOverviewData`) keeps every tile fresh immediately.
- 🔎 **Instant Hub Search & Category Filtering** — interactive category pills and real-time search filtering by title, subtitle, description, and keywords.
- 🖥️ **100% Full-Width Detail Configuration View** — opening any integration provides full screen width for complex forms, tables, and code snippets, complete with top breadcrumbs and `← Back to all integrations` navigation.
- 💻 **In-Browser IDE & File Manager for Local Offers** — `OfferEditor.jsx` now provides a full-featured code editor and asset manager for direct local offers (`is_local=1`): interactive file tree with file type icons, Monaco-style editor for HTML, CSS, JavaScript, PHP, JSON, XML with syntax highlighting, search & replace, code beautification, live multi-device preview (desktop/mobile iframe toggle), image preview, direct upload, replace, delete, download, and ZIP extraction with validation.
- 🛡️ **Secure Backend File Operations API** — new endpoints in `api.php` (`offer_files`, `offer_file_content`, `save_offer_file`, `offer_file_op`, `upload_offer_file`) equipped with tiered PHP security scanning, strict `realpath` containment to prevent path traversal, file whitelist validation, and automated test suite (`tests/offer_file_ops_test.php`).
- 🌐 **Full 7-Locale Parity** — all new hub headings, category filters, action buttons, and status texts localized across English (`en`), Russian (`ru`), German (`de`), Spanish (`es`), French (`fr`), Ukrainian (`uk`), and Chinese (`zh`).

## [1.0.6] — 2026-08-18

Multi-accounting for the DNS/registrar layer, delete safety for serving entities, and upload hardening — plus in-modal copy feedback the tester could actually see.

### Added
- ☁️ **Cloudflare multi-account** (migration 32) — the legacy single token
  (cf_api_token) becomes account #1 of a new `cloudflare_accounts` table and
  domains gain `dns_account_id`: the Domains page picks the account per domain,
  Integrations manages accounts (add / edit / delete, per-account SSL and proxy
  modes, zone import and repoint via the API).
- 🌍 **Namecheap multi-account** (migration 31) — the registrar mirror: the
  legacy `nc_api_key` becomes account #1 of `namecheap_accounts`; Integrations
  lists accounts with live balance checks plus add / rename / delete.
- 🔐 **OAuth preflight for TikTok and Google Ads** — `<engine>_oauth_status`
  joins Facebook's: without a configured app the 1-Click button disables with
  an amber card instead of dying mid-flow, and each network also takes a direct
  token connection (manual mode is the default for new credentials).
- 🛡️ **Delete guard for landings and offers in use** — deleting an entity still
  referenced by an active campaign stream is refused with `entity_in_use` plus
  the campaign list; the frontend localizes the refusal
  (utils/entityInUseError.js) instead of treating the HTTP-200 error body as a
  silent success.
- ⏱️ **Sub-hour cost sync** — `sync_interval_hours` accepts fractional values
  (0.5 / 0.333) for near-realtime aggregator ticks.

### Changed
- 🎨 **Custom theme contrast** — a picked primary now derives its inverse text
  colour by perceived brightness (the neon-lime primary gets dark text instead
  of unreadable white); leaving the custom theme clears the inline override so
  the built-in themes win again.
- 📋 **In-modal copy feedback (Users → API keys)** — the connector-URL and
  API-key copy buttons swap to a green check for 2 s and confirm with a banner
  inside the modal; the old page-level toast rendered behind the overlay, which
  read as "the button does nothing". Generate/delete-key notices moved in-modal
  for the same reason.
- 🧩 **Chrome extension 1.0.1** — RU/EN localization for the live overlay, a
  draft badge for campaigns without traffic yet, and the MutationObserver now
  ignores the extension's own injections so re-rendering stops scheduling
  refresh loops; rebuilt orbitra-extension.zip.

### Fixed
- 🔒 **Local offer upload hardening** — uploads pass a tiered PHP scan (hard
  block for dangerous constructs, soft sanitization for the rest); the
  `T_NAME_FULLY_QUALIFIED` hole — namespaced function calls invisible to the
  scanner — is closed, and archives land via stage-then-swap with realpath
  containment so symlink tricks can't escape the offer directory.
- 🔗 **order.php / thank_you.php bridge route** — bridge files of a local offer
  are served through a realpath containment check instead of a bare path join.

## [1.0.5] — 2026-08-17

Safe Page white pages: grouped selects, a Local Offer safe mode, and a critical fix that made direct local offers unreachable.

### Added
- 🛡️ **Safe Page: grouped selects** — the "Tracker Landing" picker in the cloaking
  Safe Page block now groups landings by their group (`<optgroup>`, groups sorted
  alphabetically, "No group" collected at the bottom), so a library of dozens of
  whites stays navigable; a 🔍 button next to the select opens the entity picker
  (instant search + group filter) in a new single-select mode — one click picks.
- 📦 **Safe Page: Local Offer mode** — a fourth tab "Local Offer" lets a LeadForge
  direct local offer (`is_local=1`) act as the white page: the new
  `safe_mode='offer'` + `safe_offer_id` stream fields are honoured by all three
  entry points (index.php serves the archive inline with full macro/cookie
  context; click.php and the Click API redirect to the new public
  `/offers/<id>/` address). A missing or non-local offer falls back to the
  default page, exactly like a missing safe landing. The picker hides the
  network/GEO columns when only local offers are listed.
- 🔗 **Public `/offers/<id>/` route** — the offer twin of `/lander/<slug>/`:
  serves a local offer's uploaded index (with `<base>` injection and the
  `orbitra_lo` cookie so relative assets and the order.php bridge keep working),
  404s unknown offers, never executes PHP indexes, and routes non-page files
  through the same extension whitelist and path containment as the click flow.

### Fixed
- 🚨 **Direct local offer streams died with "URL not found."** — the
  `die()` on an empty `$finalUrl` fired before the local-offer serving branch,
  so v1.0.4's marquee "Direct Local Offer" destination never actually worked
  for offer-only streams. The uploaded page is now served as intended; a
  `null` url no longer trips PHP 8.5's `str_replace(null)` deprecation, and the
  Click API answers with the offer's `/offers/<id>/` address instead of an
  empty URL on both the cloak money side and the redirect schema.
- ⚙️ **`allow_php_landings` seed missed on upgrades** — the v1.0.4 default rows
  were added without a schema bump, so databases already at schema 29
  (installed with 1.0.2) never received them and LeadForge builds failed with
  `php_landings_disabled`. Migration 30 inserts
  `allow_php_landings`/`php_landing_timeout` (`INSERT OR IGNORE`, an explicit
  `'0'` survives), and `PhpLanding::enabled()` now treats a missing row as
  enabled; Settings → General and the LeadForge panel follow the same
  default-on semantics.

## [1.0.4] — 2026-08-17

LeadForge tracker destinations, calendar viewport fix, Facebook OAuth preflight.

### Added
- 🎯 **LeadForge: Tracker destination** — every bundle can now be saved as a
  local lander (Landings), a **direct local offer** (Offers, `is_local=1`, files
  served from the tracker's own `/offers/<id>/` route with no landing record),
  or the linked lander+offer pair; an explicit "ZIP only" state replaces the
  old auto-save/auto-create checkboxes. Legacy API flags keep working.
- 📁 **Groups on the fly** — the group picker follows the destination (landing
  groups vs offer groups) and "+ New group" creates one inline without leaving
  the panel; a duplicate name selects the existing group. `new_group_name` is
  resolved once per batch in the API (per-bundle creation would trip
  `UNIQUE(name)`), with a fallback to the existing id.
- 💰 **Opt-in fixed payout** — LeadForge no longer hardcodes a payout into the
  build by default; real revenue comes from the network's S2S postback unless
  "Fixed payout" is checked.
- 🔵 **Facebook OAuth preflight** — `facebook_oauth_status` tells the
  Integrations UI whether a Meta app is configured at all: the 1-Click button
  disables with a warning instead of opening a popup guaranteed to fail; a
  collapsible hint explains where a long-lived token comes from.
- ⚙️ **PHP landings on by default** — LeadForge bundles live on
  order.php/thank_you.php and were unusable on a fresh install; the toggle and
  timeout are now exposed in Settings → General (both API whitelist spots were
  already in place).

### Fixed
- 📅 **Date-range calendar off-screen** — the 540px panel was right-aligned to
  its trigger, so on Landings (picker at the left edge of the toolbar) it
  opened ~300px past the left edge of the window. The panel now measures the
  viewport on open (and on resize) and hangs from the side that fits;
  Campaigns/Offers/CampaignReports keep their previous look.
- 🗄️ **Offer-group FK failure** — `auto_create_offer` copied a landing-group id
  into `offers.group_id` (`FOREIGN KEY … offer_groups`, `PRAGMA foreign_keys=ON`),
  so building with a group selected could fail the whole bundle; the offer now
  links a same-named offer group when one exists, else none.
- 📧 **landing_groups duplicate 500** — POSTing an existing group name returned
  a 500 (missing try/catch, unlike offer_groups); it now returns a clean error.

## [1.0.3] — 2026-08-17

Editor tooling, layout consistency and worldwide GEO coverage.

### Added
- 🔍 **Find & Replace in the landing code editor** — a VS Code-style widget
  over the textarea: `Ctrl/Cmd+F` find, `Ctrl/Cmd+H` replace, `Aa` / `\b` /
  `.*` modifiers, live `N of M` counter, Enter/Shift+Enter navigation with
  scroll-to-match (exact vertical math for the fixed line height, measured
  horizontal reveal for minified one-liners), single Replace and
  count-verified Replace All (literal mode splices the match list, so an
  empty-matching regex never smears the replacement between characters), and
  the query is pre-seeded from the editor selection.
- 🌍 **79-GEO phone-mask coverage** — `geoMasks()` grows from 13 to 79
  countries with mobile patterns and digit bounds; the LeadForge picker
  mirrors it grouped by Europe / Americas / Asia / MENA & Africa
  (`optgroup`s, localized region labels). Masks feed order.php generation,
  adapter validation and Auto QA scoring.
- 🧾 **CRM hover-copy** — SubID and phone copy buttons on row hover with
  check-mark feedback; Approval Rate moved under the Approved Sales KPI
  card; the Shave Suspects card got a rose tint and reports only
  lost-in-transit.

### Changed
- 🖥️ **Full-width CRM & LeadForge** — `max-w-7xl` dropped (the only two
  capped pages in the app), matching the dashboard; App.jsx no longer
  renders its generic `h1` above their hero headers.

### Fixed
- 🔐 **API key + browser session coexistence** — a key arriving on a
  signed-in browser request is honored only when it belongs to the same
  user (403 otherwise); the live session is never re-identified as
  `api_key`, so `extension_credentials` stays reachable for the panel
  browser; invalid keys now 401 even alongside a session.

## [1.0.2] — 2026-08-17

LeadForge grows from a one-shot forge into a two-stage compiler, and the CRM
becomes an anti-shaving evidence vault.

### Added
- 🔬 **LeadForge 2.0: Analyze → Build** — `leadforge_analyze` inspects up to
  15 ZIP/HTML/PHP bundles without touching a byte (source-network detection
  across 13 CPA signatures, forms and input-name inventory, foreign counters,
  UTF-8 checks, GEO from the `lang` attribute, ready-for-build cards), stages
  them for 24h, and `leadforge_build_batch` compiles the selected ones with a
  live execution console.
- 🔀 **Three integration modes** — **Auto** (detect + route to the recognized
  network), **Cross-Network** (cut the old network's `order.php` / `send.php`
  / `api.php` / `sender.php` handlers and re-seat the landing on the chosen
  target), **Raw** (strip FB/TikTok/GA/Yandex counters and hostile snippets —
  DevTools blockers, right-click disablers, back-redirects — inject the
  ClickID bridge and `{offer}` macros, no backend generated).
- 🛡️ **Live Auto QA with Confidence Score** — after each build a
  `QA-Test-Lead` (phone by GEO mask, e.g. `+39 333 000 1122` for IT) is
  posted through the real `/order.php` bridge; four checks worth 25% each
  (form structure, bridge response, dual logging, thank-you redirect) score
  the bundle 0–100%, re-runnable per landing via `leadforge_live_qa`. QA
  clicks and conversions are removed afterwards — analytics stays pristine,
  the vault row stays as reviewable evidence.
- 🗄️ **CRM Anti-Shaving Vault (migration 28)** — `crm_leads` stores the full
  snapshot: raw phone as typed vs the E.164 actually delivered, UTM / adset /
  ad attribution, product & price, and the exact network request/response
  dump (endpoint, payload, HTTP code, body, network lead id). Fed three ways:
  in-process from the generated order.php, via the public `POST /crm-ingest`
  endpoint for bundles hosted on foreign hosting, and manually from the
  panel. `leadforge_profiles` ships seeded with the six networks the engine
  speaks.
- 🚨 **S2S reconciliation & shave detector** — postbacks move every CRM row of
  the click to the network's verdict (`&reason=` is stored verbatim); a lead
  is flagged **Suspected Shave** only when provable: delivered a well-formed
  E.164 number, the network answered HTTP 200, and the verdict is still
  negative. Leads silent for 24h after a 200 flag as **Missing Network ACK**,
  same-phone-same-network repeats within 30 days mark as **Duplicate**. The
  Lead Inspector modal shows the three evidence tabs (Raw Lead Data / Network
  Transaction / Tracking Attribution) with an exportable evidence pack for a
  support ticket.
- 🧷 **orbitra_adapter.js 2.0** — the ClickID bridge reads the tracker's
  `orbitra_click` cookie as the last-resort subid, accepts `clickid` /
  `sub_id` aliases, persists captures across pages (sessionStorage + cookie)
  and enforces the real GEO phone mask (placeholder, input filtering,
  submit-blocking validation).
- 🌐 Full i18n for both pages across the 7 locales.

### Fixed
- 🧯 **order.php bridge died on the execution budget** — the generic PHP
  landing budget (3s default) killed generated handlers mid-network-call
  (curl waits up to 15s for the CPA network); bridge files now run with
  `max(PhpLanding::timeout, 25s)`.
- 🧭 **router.php swallowed service paths** — `/postback.php`, `/order.php`
  and `/crm-ingest` fell into the single-segment alias branch and answered
  empty 200s on the dev server (masked on Apache by the file-exists rewrite);
  the reserved-path list now matches index.php's.
- 🎨 **LeadForge & CRM follow the global theme system** — hardcoded
  amber/indigo/sky gradients replaced with theme primaries (`btn-primary` /
  `btn-secondary`, `color-mix` tints), text on primary uses
  `--color-text-inverse` (white vanished into neon's lime), the «3-in-1»
  header badges are gone and 17 dead icon imports pruned.

## [1.0.1] — 2026-08-17

TikTok gets the same 1-click entry Facebook has, plus fixes for the 1.0.0
follow-ups found in the field.

### Added
- 🎵 **1-Click TikTok for Business (OAuth 2.0)** — a popup login from the
  Pixel Vault discovers every accessible ad account and pixel
  (`/oauth2/advertiser/get/`, `/pixel/list/`), auto-imports the pixels into
  the vault and saves one spend-sync connection per selected cabinet
  (engine `tiktok`, checkboxes + sync interval). Tokens never reach the
  browser: the popup only carries an opaque flow id, mirroring the Facebook
  flow.
- 🔄 **Automatic TikTok token refresh** — TikTok access tokens live ~24h and
  the refresh token is single-use; `TikTokAdsEngine::ensureFreshToken()`
  refreshes on every scheduled/manual cost sync, writes the new pair to all
  sibling connections of the same login and propagates the access token to
  the imported pixel profiles and campaign pixel copies (old-token match).
  A dead refresh token throws, so the sync log names the real reason.
- 🗂️ **Pixel Vault source tabs** — All / Facebook / TikTok / Google Ads…
  filter chips with live counts, next to the existing niche filter.
- 🎯 **Pixel options name their network** — the campaign editor's pixel
  picker shows `pixel_id ( TikTok · Nutra / Name )`, so mixed-network vaults
  stay distinguishable.
- 📄 **TikTok Pixel snippet** — ready-made landing code in the Integrations
  library: the `{pixel}` campaign parameter (TikTok source template's
  `__PIXEL__`) is stored in a cookie and boots `ttq` on the landing or
  thank-you page.
- ⚙️ Optional App ID / App Secret fields on TikTok cost connections — they
  authorize the app for 1-click login and keep token refresh working
  (env `ORBITRA_TIKTOK_APP_ID`/`_APP_SECRET` also honoured).

### Fixed
- ⬜ **Campaigns white screen (TDZ)** — shipped in 1.0.0: the
  traffic-source filter state sat in an effect's dependency array above its
  `const` declarations, so every visit to Campaigns threw
  *Cannot access 'selectedGroupId' before initialization*. The state block
  moved above the pagination-reset effect.
- 🎨 **Dashboard stat cards** — 32px of air above Traffic Dynamics, active
  glow softened to `color-mix(… 25%, transparent)` with a 1px lift,
  theme-safe across all 5 themes.
- 🔍 **Traffic Sources search** — clearer icon sizing, a clear button and
  card-consistent input styling.

## [1.0.0] — 2026-08-17

The 1.0 milestone: Orbitra grows from a click tracker into a full funnel
suite — forge the landings, track the traffic, collect the leads.

### Added
- 🏗️ **LeadForge (landing forge)** — generates ready-to-upload landing
  packages; the order.php / thank_you.php form handlers are served through an
  in-process bridge in index.php (static hosting works), subid is carried via
  a hidden field or the orbitra_click cookie, and finished packages download
  through a tokenized endpoint.
- 🧲 **CRM capsule** — leads arrive via api.php `crm_lead` (a minimal click is
  created when the form post has none); LeadForge / Tracker / CRM are unified
  by a suite switcher in the navbar.
- 🎯 **TikTok Conversions API** — server-side events through
  core/TikTokConversions.php alongside the Facebook CAPI; pixel profiles
  (traffic source, niche, event set, test codes) drive both engines, and a
  schema_migrations panel reports applied versions (schema version 26, SQL
  reference kept in migrations/).
- 🔍 **Inline mini search** in Offers / Campaigns / Landings — the input lives
  in the header action group next to Create / Groups, filters live by name,
  URL, group, network and exact ID, with a one-click ✕ clear.
- 📄 **Universal table pagination** — shared PaginationToolbar (Showing X-Y
  of N rows · Page Size 25/50/100/250/All · First/Prev/pages/Next/Last) under
  the Campaigns, Offers and Landings tables; the page size is remembered in
  localStorage across tables while TOTAL rows stay computed over the whole
  filtered list.
- 🔀 **Traffic source filter in Campaigns** — an "All traffic sources"
  dropdown next to the group filter narrows the table instantly (client-side;
  rows already ship source_id/source_name), and TOTAL recomputes with it.

### Fixed
- **Navbar no longer clips on laptops** — the desktop menu moves to the xl
  breakpoint (1280px) with a compact NavItem; below it the hamburger opens the
  full drawer (suite switcher, navigation, settings) instead of links
  overflowing the right edge on 768–1280px screens.
- **Dashboard horizontal scroll is gone** — StatCards drop the negative-margin
  bleed for a responsive grid (2→7 columns by viewport), and the
  DashboardHeader campaign/date selectors stretch fluidly instead of the fixed
  300px that overlapped on tablets.
- **Stream weights are visible again** — with By-weight rotation every stream
  header carries the weight input plus a live share badge (e.g. 70.0%), a
  Total Stream Weight bar warns when the sum ≠ 100%, and Split Evenly hands
  out 100% across active streams in one click.
- **Traffic Sources page is fast** — the stats query aggregates clicks per
  source in a single subquery pass instead of joining the whole clicks table
  per source row (semantics unchanged), and the source editor caches its
  template list at module level so the modal opens instantly.
- **Copy buttons work on plain HTTP/IP installs** — the postback URL
  (Affiliate Networks), source URL and campaign-link copies now route through
  the shared execCommand-fallback util instead of raw navigator.clipboard
  (blocked outside HTTPS), and the postback code block is click-to-copy.
- Carries everything from the unreleased 0.9.9.2: universal CPV/EPV
  direct-vs-Lander funnel semantics (see the 0.9.9.2 entry below).

## [0.9.9.2] — 2026-08-17

### Fixed
- **Direct vs Lander funnel semantics in the report math** — CPV / EPV (and
  EPV confirmed) are now computed over ALL inbound visits, making them the
  universal unit economics: exact when a campaign mixes Lander streams with
  direct-to-offer streams, and no longer zeroed out on pure direct traffic
  where LP views don't exist. In a pure Lander flow every visit IS an LP
  view, so those values are unchanged.
- **LP CTR on direct offers** is now a dash (`null`) — there is no CTA to
  measure; the UI renders `—` instead of a made-up 0%/100%, and CSV leaves
  the cell empty. Division-by-zero guards cover every denominator.

### Changed
- Metric tooltips (column customizer) explain the dual semantics — universal
  CPV/EPV vs Lander-funnel EPC/CPC / LP CTR — in all 7 languages.
- `tests/report_metrics_test.php` pins the new math with hand-computed
  reference cases: a direct-flow stream, a mixed campaign row, and the
  canonical funnel (Lander parity proof).

## [0.9.9.1] — 2026-08-17

### Added
- 🛑 **Campaign switch stops real spend** — pausing a tracker campaign can now
  pause the linked Facebook campaigns / ad sets / ads through the Meta
  Marketing API (`sync_remote_ads` on `ad_entity_toggle_status`, entities
  resolved from `clicks.parameters_json` with the `ad_campaign_id` →
  `campaign_id` fallback); new `campaign_remote_links` endpoint powers a
  safety confirmation that lists the ad entities before stopping them.
- 📊 **Column grid (Line System)** — light vertical dividers across the
  high-density Campaigns / Reports / Landers / Offers tables (headers, cells
  and the totals footer); the Reports table adopted the tracker styling.
- 🪟 **Tabbed editors** — Affiliate Network and Traffic Source editors split
  into General / Parameters / Notes with a pinned header and footer.
- 📈 **EPV metric** (earnings per landing-page visit) with column hints in
  the report customizer.

### Changed
- The pause switch moved to a dedicated sortable **Status column**, away from
  the campaign name — a stray click on the name can no longer stop live ads.
- **EPC / CPC redefined per LP click** (was: all clicks), aligning the
  metrics with the landing-page funnel.

### Fixed
- **Modals fit the screen at 100% zoom** — the 100px overlay inset that
  pushed Save buttons below the fold is gone; only the modal body scrolls.
- **Copy buttons on plain-HTTP/IP installs** — `navigator.clipboard` is
  unavailable outside secure contexts; a shared `utils/clipboard.js` helper
  falls back to `execCommand` (network editor postback URL + macros,
  integration keys, landing snippets).
- Reports: the pinned name column no longer slides under sticky metric
  headers during horizontal scroll.

## [0.9.9.0] — 2026-08-17

### Added
- 🎮 **RedTrack-style play/pause** — toggle internal campaigns (a disabled
  campaign stops serving immediately, `index.php` answers 503) and real
  Facebook ads / ad sets / campaigns right from the Campaigns table and report
  rows (`campaign_id` / `ad_id` / `adset_id` / `ad_campaign_id` layers) via
  `FacebookAdsEngine::updateEntityStatus`; the owning ad account is resolved
  through `cost_records`, falling back to a single connected account. Reports
  now return raw `dim_ids` alongside display names.
- 🚦 **Per-stream "Collect clicks"** (schema v24, `streams.collect_clicks`,
  default on) — fallback / white-page streams serve their destination without
  writing a `clicks` row, consistently across `index.php`, `click.php` and the
  Click API; stream-header checkbox with a warning note in the editor, 7 locales.
- 🧩 **Ads Manager overlay extension** — row pills fused with attributed spend
  and verified revenue (`extension_ads_stats`), a per-entity deep-stats modal
  with daily history, landings & offers breakdown and Pixel/CAPI delivery
  accuracy (`extension_deep_stats`, 36-assertion fixture test), an
  auto-provisioned read key from the Integrations page, and a downloadable
  `data/orbitra-extension.zip`.
- 🏷️ **Keitaro-style domain panel** (schema v23) — dedicated `domain_groups`
  (seeded from used offer groups under the same ids, FK rebuilt with a
  restore-on-failure guard), per-domain admin access (deny → panel/API 404 on
  that host while tracking keeps working; `status=Disabled` → whole host 404),
  Cloudflare proxy flag (skips the Certbot queue — the SSL worker previously
  retried proxied domains forever), registrar/DNS metadata, bulk add with URL
  cleanup, "Add more" workflow; 7 locales, migration fixture test.
- 📊 **High-density tables** — Campaigns / Landers / Offers get compact 38px
  rows, sticky header and TOTAL footer inside a scrolling container, theme-safe
  zebra striping, single-line campaign rows (switch + name + alias), a ⋮ row
  menu (Edit / Costs / Copy link / Duplicate / Clear / Delete) and pagination
  (25/50/100/All) with filter-wide totals.
- 🖥️ **Device taxonomy** (`core/Device.php`) shared by the tracker, Click API
  and reports; CPV metric; editor preference presets; affiliate-network
  template presets.

- 📈 **Dashboard redesign** — settings modal rebuilt on theme variables with
  four metric groups and three presets; 27 selectable StatCards wired to real
  aggregated metrics (cost no longer hard-coded to zero); finance masking
  extended to CPL, CPS and EPV; dashboard translations across all 7 locales.
- 🎨 **Theme sweep** — hardcoded Tailwind grays/blues purged panel-wide
  (admin header, AutomationSettings, ClickDetailsModal, Login, SetupWizard,
  dashboard modals, RecentClicks and more); ClickDetailsModal's white-on-white
  fixed; semantic status colors on --color-success/--color-danger.
- 📚 **Docs refresh** — READMEs updated to the current feature set and halved
  (58 embedded per-version note blocks dropped; CHANGELOG is the history).

### Changed
- All monetary and unit metrics render as `$0.00` (2 decimals) everywhere,
  including CSV export — previously CPC/EPC/CPV showed four decimals.
- `var/` (sessions, locks, caches) is gitignored.

### Fixed
- Schema v25 adds `campaigns.state` — the column never existed in any DDL or
  migration; the new play/pause toggle surfaced it on live testing with
  "no such column: state".

## [0.9.8.2] — 2026-08-16

### Added
- 🔐 **RBAC role templates** (Admin / Media Buyer / Video Editor / Developer /
  Custom) — one-click role + permission matrix in the user modal — plus
  server-side financial masking: `show_costs` / `show_revenue` / `show_payout`
  null the money families across metrics, chart, campaign_report, campaigns,
  offers endpoints; save-guards restore hidden amounts. Nav tabs hide on
  `None` permission; gear menus filter per item.
- 🌐 **Namecheap integration** — Keitaro-style zero-config DNS parking, domain
  purchasing, import & subdomain parking.
- 🕵️ **Cloaking quick targeting filters** — GEO, devices, bot-ISP blocklist on
  the cloak card + global `bot_isp_list` setting.
- 📡 **CAPI per-pixel `event_source_url`** with `{campaign_url}` /
  `{landing_url}` / `{clickid}` macros (migration 22).
- 🎛️ **Redesigned Tracking tab** — two-column layout, per-method options, live
  widget preview, install hints.
- 📊 **Keitaro-parity Landings & Offers columns** — visits/uVisits, LP
  clicks/CTR, leads/sales/rejected/trash, Approve %, CR, cost/revenue(conf),
  profit, CPC/EPC/EPV, ROI/ROI(conf); compact `shortLabel` report headers with
  full-name tooltips.

### Fixed
- 🚨 **"Prefetch ignored." blank screen** — the prefetch guard killed the page
  instead of the click; all three entry points now serve the campaign, skip
  only the click INSERT and send `Cache-Control: no-store`.
- 🧩 **Generated snippets were broken code** — kclient-php nested open tag,
  back-button trap firing on Forward, unterminated-concat SyntaxErrors in
  link/iframe/script snippets; `EXIT_BUTTON_COLORS` wired into the editor.
- 🔗 Campaign URL kept ad-network macros percent-encoded (`%7B%7Bad.id%7D%7D`)
  so they were never substituted.
- 📘 Facebook Ads template: real Meta macros `{{placement}}` /
  `{{site_source_name}}`, fabricated `{{site.name}}` dropped.
- 🌍 i18n: country names hardcoded Russian in `countries_list`; es/zh/uk
  machine-translation howlers (CPC → "Communist Party", IP → "intellectual
  property", GEO → "orbital").
- 🎨 Themes: duplicate `.btn-primary` made neon buttons unreadable; Geo
  Profiles / GeoSelector hardcoded light-only colors; country dropdown clipped
  by the filter modal; columns-modal checkbox and drag reliability.

## [0.9.8.1] — 2026-08-16

### Fixed
- ✅ **Stream names were wiped on every campaign save** — the stream INSERT in
  `save_campaign` never carried the `name` column, so anything the editor's
  stream-name field collected became NULL on save. Found live while testing
  0.9.8.0 on the demo (a stream saved as "MCP stream" came back as null).
  Lost names need re-entering once after the update.

## [0.9.8.0] — 2026-08-16

### Added
- 🎯 **Keitaro-style landing/offer picker for streams.** The "Add landing pages /
  Add offers" split button opens a selector modal with instant search (name, URL,
  id), Group / Affiliate Network / Country filters, multi-select with Select all,
  and "Already added" badges. Picked entities enter the stream with even weight
  redistribution (floor(100/N), remainder on the first item). The dropdown's
  second action creates a new landing/offer without leaving the stream; the
  stripped-down name+URL offer form is now the full OfferEditor.
- 🔀 **AND / OR filter logic per stream.** The FILTERS header grows an
  `[AND|OR]` switcher (from the second filter on). Abstaining filters
  (undetermined country, missing ISP data) block nothing under AND and satisfy
  nothing under OR. Saved with the campaign, carried by duplicate/export
  (migration 21).
- 🧩 **"Select and Order Columns" for Landings and Offers.** Checkboxes, Select
  All, drag-to-reorder by grip handle, localStorage persistence, Restore to
  default; Name stays required. The offers footer totals sum counters/money and
  recompute ratios from the totals.
- 📊 **Report-grade stats columns on the offers table** — leads, sales,
  rejected, conversions-as-events, CR, EPC/CPC (confirmed), revenue / cost /
  P&L / ROI (confirmed) — computed by the same status-group aggregate and
  derive function behind the verified 64-metric reports, pinned by
  `tests/offers_stats_test.php` (28 assertions). `conversions` counts events
  again, matching the reports.

### Fixed
- ✅ Affiliate-network postback URLs: the full template with macros is built
  (scheme follows the panel protocol), editable inline, copyable in one click,
  and shown in the networks list.
- ✅ Campaign groups: the Groups button on Campaigns wrote into `offer_groups`
  and loaded a non-existent `action=groups` — groups never appeared in the
  filter. `groups` is now an alias of `campaign_groups` for older clients.
- ✅ Column customizer (Campaigns): draggable rows swallowed every click, drag
  reorder reshuffled rows under an active search, and Select All selected all
  64 columns regardless of the filter.
- ✅ Local landings open on the first click after upload: single-nested-folder
  ZIPs flatten automatically (`__MACOSX` junk removed) in both landing and
  offer uploads; legacy nested uploads resolve at serve time — page and assets;
  statcache is dropped before entry lookup; the editor's Save blocks with
  "Uploading archive…" until the ZIP lands.
- ✅ Active toggle buttons (Trend/Cohort, metric and view switchers) became
  unreadable on light-accent themes — text now follows `--color-text-inverse`
  per theme (`.btn-primary` too, which exposed and fixed a wrong dark-theme
  inverse value).
- ✅ Offer/Landing editors unified: "Create Offer/Landing" titles, singular edit
  titles, the mislabeled double-"Notes" tab merged into Parameters, one type
  switcher (the method dropdown no longer fights the segments), matching
  footers, quick-create group "+" in both.
- ✅ Empty ghost rows in streams (`{id:'',weight:100}`) render as clickable
  placeholders that open the picker; empty landing/offer lists show dashed
  empty states.
- 🌏 `Asia/Kolkata` (IST, UTC+5:30) selectable in DateRangePicker, profile,
  setup wizard and offer capping; the CET row reads "Berlin / Paris / Rome".

## [0.9.7.9] — 2026-08-16

### Added
- 📚 **Traffic-source and affiliate-network templates from Keitaro.** 196 source and
  395 network templates ship in `data/keitaro_*.json` and merge into the built-in
  lists — 209 sources and 438 networks in the dropdowns, available to every install
  after an update, nothing to import by hand. They are generated from Keitaro's own
  exports by `cli/generate_keitaro_templates.py`, which replaces a hand-written batch
  whose macros and postback hosts were invented: PopAds mapped the click id to
  `[WEBSITEID]` (that is the site), MaxBounty used `&s1=` / `{rate}` instead of
  `s2=` / `#RATE#`, Zeydoo had payout and subid swapped, and RollerAds, Galaksion,
  Kadam and RichAds pointed at postback hosts that do not exist. Such a template looks
  right in the UI and tracks nothing.
- ↔️ **Keitaro status transforms in outgoing postbacks.** `{status: lead=reg sale=dep}`
  now resolves against the internal status (`core/PostbackMacros.php`) — 15 of the
  imported source templates use it and used to send the literal macro. `{clickid}`,
  `{click_id}`, `{offer_id}` and `{conversion_revenue}` joined the S2S macro set the
  same templates rely on.
- 🧪 **`php tests/keitaro_templates_test.php`** — checks both packs against values taken
  from the Keitaro export, so a regenerated pack that drifts fails in CI, not in
  production.
- 🎛 **Custom reports: column customizer, presets and drag-and-drop.**
  `ReportCustomizerModal` adds a searchable column picker with categories (traffic,
  conversions, financial, unit economics), presets (COD, Lander→Offer, Best,
  Finance & ROI, All), up to **five** group-by levels with URL-param dimensions,
  and eq/neq/contains/not-contains filters. Column headers on the campaigns table
  and the report drag-and-drop to reorder.
- 📏 **30+ report metrics** computed in `core/ReportMetrics.php`: unique rate,
  LP CTR, sales/holds/rejected/trash, approve rate (with and without trash),
  confirmed/hold/rejected revenue split, real (aggregator) revenue and ROI,
  CPC/UCPC/CPA/EPC/UEPC, earnings per conversion — with a sticky totals row.
- 📅 **Date-range picker with a real timezone.** Interactive calendar with quick
  presets and a timezone selector; the choice is sent with every dashboard and
  report request and the API shifts all date conditions by it (a fixed offset per
  check — DST edge days on long ranges can differ by an hour).
- 🔗 **Direct URL streams.** A redirect stream can point straight at an external
  URL instead of an offer record, with `{subid}`, `{clickid}`, `{ip}`, `{country}`
  and every captured click parameter substituted (`{subid}` used to travel to the
  affiliate network as a literal).
- 🧭 **Refined cloaking UI** — toggle pills per protection layer, segmented safe-page
  selector (external URL / tracker landing / inline HTML) — plus all redirect methods
  (JS, meta refresh, iframe, form POST, preload, cURL proxy) on the landing editor.
- 💰 **Cost Sync upgrades**: an *Add connection* modal (Facebook / Google Ads /
  TikTok: account id, token, proxy) and manual cost entry for a custom range,
  right from the campaign's Integrations tab.
- 🤖 **Bot list import**: transactional chunked inserts (500 per chunk backend,
  2000 frontend) with a .txt/.csv picker and progress — 50 000+ IPs/UAs import
  without timeouts.
- 🌍 **i18n hardening**: `npm run check:i18n` is green with full parity in all
  7 locales; the report customizer's hardcoded strings are translated.

### Fixed
- 📈 **Report performance**: migration 19 adds `conversions(click_id)`,
  `conversions(click_id, status)`, `clicks(campaign_id, created_at)` and
  `revenue_records(click_id)` — every report metric joins on those, and none had
  an index.
- 🧮 **Purchases counted clicks, not conversions** in the campaigns table; ROI at
  zero spend now shows "—" instead of a made-up 100%.
- 🔄 **The update check no longer pretends everything is fine when GitHub is
  unreachable**: a failed fetch used to silently report latest=current ("no
  update"); the Update page now explains the check failed and gives the manual
  `git pull` command.
- 🤖 **The placeholder metrics are real now** (migration 20): Bots and Bot %
  come from the cloaker's UA signatures checked per click, Proxies from the
  click's IP2Proxy verdict, unique clicks by campaign/flow/global and Visitors
  from honest uniqueness probes (IP + UA per the campaign's method, within its
  window), Empty referrers from SQL, and Time since LP click from the actual
  landing→offer timestamps (`landing_at`/`offer_at`).
- 🧮 **Conversions count events, not flagged clicks** — a click with three
  conversions counted once and CR could never exceed 100%; LP CTR no longer
  counts direct-linked offer clicks; **deposits stopped double-counting as
  sales**; registrations/deposits/revenue-by-status were dead zeros because the
  queries never selected them; eCPC lost its bogus ×1000.
- 🖥 **Reports open flat by default** (one grouping level; deeper drill-down is
  one "+" away) — the layered default made small reports look like duplicated
  subtotal rows. Wide column sets scroll horizontally with the name column
  pinned; the columns selector no longer blanks the screen (hooks order) and
  its buttons no longer show a doubled "+".
- 🎨 **AffiliateNetworkEditor theme-safe**: hardcoded light-only Tailwind
  colors replaced with the design-system variables — the modal now follows all
  five themes; the postback callout tints with the active theme's primary.

## [0.9.7.8] — 2026-08-15

### Added
- 🎯 **Tracking tab in the campaign editor (Keitaro parity).** Every connection
  method is generated with the campaign's id, alias and token baked in: KClient JS
  (with a base64 anti-adblock option), KClient PHP (download button included),
  Tracking Script (`KTracking.reportConversion` / `update` / `{offer}`), banner
  blocks (script + iframe, sized), Campaign URL, link/iframe/script, Tracking
  Pixel, Countdown Timer, Back Button Trap, Exit Intent and WordPress — with
  per-method options that update the code live.
- 📦 **The integration endpoints exist now.** `kclient.php` (KClickClient-
  compatible class over Click API v3, served for download via `?download=1`),
  `kclient.js`, `tracking.js` and `banner.js` ship with the tracker;
  `/pixel.gif` logs impression clicks, registers conversions by subid and merges
  click-parameter updates. The global Integrations page snippets pointed at
  files that did not exist — they 404'd.
- 🔌 **Click API v3: stream content.** Action landings ("Show as HTML/text")
  return their body with `{offer}` resolved to a signed landing→offer transition
  (`info.offer_link`), and clicks capture the full parameter whitelist via the
  shared `ClickParams` — `ad_id`/`adset_id`/`campaign_id` used to be dropped for
  API traffic, silently breaking cost matching.
- 💰 **Cost Sync on the campaign's Integrations tab.** Spend connections
  (Facebook / Google Ads / TikTok) with a *Sync now* button, a per-campaign
  match diagnostic — do the last 7 days of clicks carry the IDs cost import
  matches on? — and the ready-made Dolphin/Fbtool push URL for this campaign.
- 🏷 **Local offers.** ZIP upload with the same security pipeline as landings
  (mime/method checks, PHP gating, scan, cleanup), serving in place of the
  redirect — including the `/?_lp=1` transition — with macros, PHP offers via
  PhpLanding and asset passthrough (`orbitra_lo` cookie).
- ☁️ **Cloudflare integration.** One API token; parked domains whose zone is in
  the account get their A record written automatically (extra A/AAAA records
  cleaned up), proxied domains take SSL from the CF edge and leave the certbot
  queue, and *Re-point all domains* moves every A record when the tracker
  changes servers. New "Domains & SSL" group on the Integrations page;
  `docs/cloudflare.md`.
- 🛡 **Stronger cloaking.** 50+ field-supplied bot UA signatures; daily-updated
  datacenter/crawler IP ranges from lord-alfred/ipranges (~20k CIDRs, IPv4+IPv6
  binary search) that flag a perfect browser UA sitting on a cloud IP;
  self-healing download — the first cloak visit (or a status probe) fetches the
  lists in the background after the response is sent, so existing installs need
  no cron. Automation page gains a status card with an *Update now* button.
- 🔀 **Stream actions: "Send to campaign"** (the backend supported it, the
  editor never offered it) and **"Show text"** with a payload (empty = blank
  white page); `show_html` finally has a field for the HTML itself. Stored as
  `type:payload`, backward compatible.
- 📊 **Layered reports.** Up to three stacked group-by dimensions — Country →
  Campaign → adset_id drill-down with per-level subtotals — plus a global
  across-campaigns report from the Campaigns page. New dimensions: campaign,
  adset/ad/ad-campaign id, offer, landing, OS, browser, day, Sub ID 1–10 (ids
  resolved to names in batch). Columns right-aligned with tabular numerals,
  sticky header and a grand-total row; CSV export carries the layers.

### Fixed
- 💸 **Report cost was hardcoded to 0.00** — profit and ROI were fiction
  whenever spend was imported. Cost is now `SUM(clicks.cost)` and every
  derived metric is recomputed per row, subtotal and total.
- 🗂 **install.sh deleted uploaded local offers** on a re-run over an existing
  installation: `offers/` is backed up and restored exactly like `landings/`.

## [0.9.7.7] — 2026-08-15

### Added
- 🎯 **Facebook is now selectable in the campaign editor.** The '+' next to the
  traffic-source select opens the source editor, so a Facebook (or any) source can
  be created from a template without leaving the campaign. Picking a traffic source
  auto-fills the campaign's URL parameters with the source's macros
  (`ad_id={{ad.id}}&adset_id={{adset.id}}&campaign_id={{campaign.id}}…`) — the
  Keitaro behaviour: switching a source replaces the parameter set. Parameters now
  persist (`campaigns.parameters_json`, migration 18) instead of living only in
  browser memory, and the built campaign URL carries them as a query string.
- 🧩 **Integration code snippets** on the campaign's Integrations tab: Keitaro-style
  link / iframe / script tags built from the campaign URL, with referrer/title/
  query-string pass-through, ready to paste into site builders.
- 🎵 **TikTok Ads cost engine.** `aggregator_engines/TikTokAdsEngine.php` pulls
  daily spend from the TikTok Business API (Access Token + Advertiser ID, optional
  proxy), attributes it to clicks by `ad_id`/`adgroup_id`/`campaign_id` — the keys
  the TikTok traffic-source template writes (`__CID__`, `__AID__`,
  `__CAMPAIGN_ID__`, plus `ttclid=__CLICKID__`). Same cron, same cost_records, same
  flat-CPC distribution as the Facebook engine.
- 📥 **Keitaro-compatible `update_costs` endpoint (Dolphin / Fbtool).**
  `POST /admin_api/v1/campaigns/{id}/update_costs` with
  `Authorization: Bearer <personal API key>` accepts the exact payload Dolphin and
  Fbtool.pro send to Keitaro: `{start_date, end_date, cost, currency, timezone,
  filters:{sub_id_4:…}}`. Filters match click parameters (`sub_id_3`→`adset_id`,
  `sub_id_4`→`ad_id` — the Keitaro Facebook-template defaults — or any param name
  directly); the amount is
  converted to the tracker currency and split evenly across matched clicks, and a
  re-sent period overwrites rather than accumulates. Unmatched amounts are parked
  in `cost_records` under a hidden `external_api` connection so nothing is lost
  silently. Routing lives in `.htaccess` and `core/nginx_config.php`;
  `docs/dolphin-fbtool.md` documents the setup on both services' sides.

### Fixed
- 🪟 **The '+' buttons that never worked.** Campaign editor (group, traffic
  source), offer editor (group, affiliate network) and the 'Группы'/'Источники'
  buttons on the Campaigns and Landings pages were committed without click
  handlers back in the initial commit; all now open the right dialog, refresh the
  select and auto-pick the created item.
- 🗑 **Group deletion for every type.** Only offer groups could be deleted;
  `delete_campaign_group` and `delete_landing_group` reset the linked rows and
  remove the group. GroupsModal was also hardcoded to light-theme Tailwind colors
  and rendered washed-out in dark themes — it now uses the app's CSS variables.
- 🛬 **Keitaro import: traffic-source parameters were stored as the raw Keitaro
  blob.** Keitaro keeps them PHP-serialized (or JSON, depending on the version)
  with its own field names; Orbitra's `ClickParams` could not read that shape, so
  imported sources never captured `ad_id`/`adset_id`/`campaign_id` on clicks and
  cost matching had nothing to match. Parameters are now normalized into
  `{alias, param, macro}` entries; landing groups (`keitaro_groups` type
  `landings`) are imported and attached to landings.

## [0.9.7.6] — 2026-08-15

### Added
- 📤 **Facebook Conversions API.** Conversions are now sent to Meta from the server,
  not only from the browser pixel — the events ad blockers, ITP and iOS strip out
  reach the optimiser again. Configured per campaign (Integrations tab): pixel ID,
  Conversions API token, a status→event mapping, optional test event code and proxy.
  Events carry `fbc`/`fbp`, the click's IP and user agent, and SHA-256 hashed
  email/phone/name/geo, with an `event_id` that deduplicates against the browser
  pixel. Delivery rides the existing S2S queue, so a slow answer from Meta never
  delays the reply to the affiliate network's postback. A pixel without a token
  stays browser-only, and `rejected`/`trash` are unmapped by default.
- 💱 **Ad spend is converted to the tracker's currency.** Meta and Google bill in the
  ad account's currency, which was previously written into `clicks.cost` as-is and
  silently mixed with revenue in another currency. Rates are fetched and cached for
  12 hours; `fx_rates_manual_json` pins them manually. The platform's original
  amount and currency are kept in `cost_records.raw_json` for audit.
- 🧪 `tests/facebook_integration_test.php` — end-to-end coverage of capture,
  attribution, currency, idempotency and CAPI payload construction. No network.
- 🧭 **Both integrations now live on the Integrations page**, as their own entries
  with full management: account list with status and next update, add/edit,
  *Update spend* (a manual sync), pause/resume, clone, delete and search — the
  place a Keitaro user actually looks for them. Cost connections still appear on
  the Aggregators page and a campaign's pixel is still editable from the campaign
  itself; these are views of the same records, not copies.
- 📖 `docs/facebook.md` — setup, macros, token issuance, mapping, troubleshooting.

### Fixed
- 💰 **Facebook cost import fetched nothing at all.** The insights request asked for a
  field named `currency`, which does not exist on that endpoint — Meta rejects the
  whole request when one field identifier is wrong (error 100), so every sync
  returned zero rows. The field is `account_currency`.
- 🔇 **A failing sync reported success.** `fetchRecords()` swallowed transport and API
  errors and returned an empty array, so an expired token showed up in the UI as
  "success, 0 records". Errors now propagate and land in `last_sync_error` with
  Meta's own message.
- 🎯 **Clicks never recorded the ad IDs cost import matches on.** The traffic-source
  templates advertised `{{ad.id}}` and `{{adset.id}}`, but click logging only kept a
  fixed list of `sub_id_*` keys and dropped everything else — so imported spend could
  not be attached to any click and campaigns showed cost 0. Capture now lives in one
  shared helper (`core/ClickParams.php`) used by both the redirect path and the Click
  API, and covers the ad-network IDs, the platform click identifiers (`fbclid`,
  `gclid`, `ttclid`, …), the `_fbp`/`_fbc` cookies, and any parameter the campaign's
  traffic source declares.
- 🎯 **Spend was never attributed at adset level.** Matching went straight from ad ID
  to campaign ID, so `{{adset.id}}` — the one parameter Keitaro requires — did
  nothing, and any campaign whose ad IDs the tracker had not seen fell back to
  campaign-level or went unmatched. The chain is now ad → adset → campaign, and a
  connection can point each level at a different click parameter (`ad_id_param`,
  `adset_id_param`, `campaign_id_param`) for traffic that passes through an app.
- 📅 **The sync window was too short to be correct.** Two days of lookback froze
  restated spend at whatever it was when first read. Cost connections now re-read
  the last 5 days, and 30 days on their first sync.
- 📄 **Pagination could stop early.** The cursor was rebuilt by hand instead of
  following Meta's `paging.next`, so a parameter set that drifted dropped pages
  silently. Page size raised from 200 to 500.

### Changed
- Facebook connections gained **API version** and **proxy** settings — Meta
  periodically geo/IP-filters requests coming from a tracker's server IP.
- **Test connection** now reads the ad account (name, currency, timezone, status)
  instead of an insights report, which could come back empty and valid for a dead
  token. A disabled or closed account is reported as a failure.
- Existing pixels can be **edited**, not only created and deleted.
- The cost sync log line reports the date window, unmatched count and currency, and
  warns explicitly when spend was imported but matched zero clicks.
- New indexes on `clicks(date(created_at))`, `cost_records(connection_id, external_id)`
  and the postback queue's pending lookup (schema v17).
- All new interface strings are translated in every locale (en, ru, uk, es, de, fr, zh);
  `npm run check:i18n` passes with all seven in parity. Aggregator connection fields now
  carry a `label_key` alongside their English text, so engine form labels come from the
  locale files instead of being hardcoded in the PHP engine.

## [0.9.7.5] — 2026-08-13

### Fixed
- **`install.sh` installs PHP's `bcmath` extension.** `ip2location/ip2location-php`
  and `ip2location/ip2proxy-php` both declare `ext-bcmath` as a hard requirement,
  so on a server without it Composer rejected the entire lock file with "Your lock
  file does not contain a compatible set of packages" and no dependency was
  installed. A version-pinned fallback covers servers whose PHP CLI is not the
  distribution default.
- **A failing step no longer leaves the installation permanently un-updatable.**
  The script runs under `set -e`, so the Composer failure above aborted it before
  the closing `chown -R www-data:www-data` — the tree stayed root-owned and the
  update button reported that part of the directory belongs to another user. The
  ownership handover now runs from an `EXIT` trap and therefore happens on every
  exit path, and the Composer and frontend build steps are no longer fatal.
- **Admin-panel updates survive a missing `bcmath`.** All three Composer call
  sites go through one helper that retries with `--ignore-platform-req=ext-bcmath`
  and reports the single command that installs the extension, instead of failing
  the update and printing every `php.ini` path on the server.

### Changed
- The installer exports `COMPOSER_ALLOW_SUPERUSER=1`, so the root warning no
  longer looks like an installation error in the log.
- The manual fallback command shown when `exec()` is disabled now begins with
  `sudo apt-get install -y php-bcmath`.

## [0.9.7.4] — 2026-08-11

### Added
- **IP2Proxy LITE PX12 and IP2Location ASN LITE support.** Both databases have
  separate status/update entries, use the existing IP2Location download token,
  and feed proxy/VPN/Tor/datacenter/threat/fraud-score and ASN/ISP signals into
  live cloaking and Traffic Simulation through the official provider readers.
- **Keitaro-style `Bot: Yes` stream filter.** It is available in the campaign
  editor and uses the same ASN, PX12, blocklist and browser detector in direct
  campaign traffic, Traffic Simulation and the Keitaro-compatible Click API.
  An intercepting `Bot: Yes` + `Do nothing` stream can therefore hide embedded
  content while clean traffic continues to the regular streams.
- Existing Git installations automatically install locked Composer dependencies
  after a successful update from the admin panel.

### Fixed
- **Universal Geo DB uploads no longer confuse provider formats.** Orbitra
  identifies DB11, ASN, PX12, MMDB and Sypex files before installation, stores
  each in its own slot, migrates PX12 files previously misplaced as DB11, and
  rejects impossible latitude/longitude values.
- **Apache campaign aliases now work at `/campaign-alias`.** The root short URL
  is forwarded to the tracker just like `/r/campaign-alias`; real files and
  directories remain untouched.
- Removed the Sypex-only hint beside the universal database upload control.

### Changed
- The manual Git-update card now shows the complete safe fallback: `git pull
  --ff-only` followed by the locked production Composer install. All seven
  interface locales contain the updated guidance.

## [0.9.7.3] — 2026-08-11

### Added
- **Real Cloak verdicts in Traffic Simulation.** The simulator accepts ASN/ISP,
  JavaScript-executed and `navigator.webdriver` inputs, runs the same passive
  detector as live traffic, and explains why the result is the safe or money page.
- A regression test reproduces an update followed by a conflicting `stash pop`,
  verifies automatic repair, and proves that the next pull succeeds normally.

### Fixed
- **Admin updates stuck on `unmerged files`.** Before pulling, the updater now
  detects unmerged index entries directly, aborts unfinished Git operations and
  restores a clean `HEAD`. It no longer depends only on matching Git's error text.
- **A failed stash restore poisoned every future update.** Local code changes stay
  saved in the Git stash, while the half-applied conflict is reset immediately so
  the repository never remains in an unresolved state.
- Installations already stuck in an unresolved state on `0.9.7.2` need one SSH
  recovery to receive this updater code:
  `sudo -u www-data git -C /var/www/orbitra reset --hard HEAD && sudo -u www-data git -C /var/www/orbitra pull --ff-only origin main`.
  Later conflicts are repaired by the admin panel automatically.
- **Cloaking false positives on residential traffic.** Generic substring matches
  no longer classify Comcast, CloudMTS or InterServer as hosting providers, while
  known datacenter ASNs and precise cloud-provider names remain blocked.

## [0.9.7.2] — 2026-08-11

### Added
- **Landing-to-Offer transition metrics** (`lp_clicks` & `lp_ctr`) in Landings analytics API and UI table view.
- **Cloudflare Turnstile** anti-bot verification support in bot challenges.
- **Direct stream filter editing**: click any filter item in Campaign Editor to modify values/countries without deleting and re-creating.
- Full 100% key parity across all 7 supported UI locales (`ru`, `en`, `de`, `es`, `fr`, `uk`, `zh`).

### Fixed
- **Intercepting streams URL resolution**: fixed `$finalUrl` and redirect type calculation in `landing_offer` and `cloak` (safe page & money page) schemes so missing/invalid landing URLs fall back to the offer URL instead of raising `URL not found.`.
- **Prefetch false positives**: removed broad `no-cors` check in `core/prefetch.php` that improperly blocked legitimate user navigations over VPNs and mobile browsers.

## [0.9.7.1] — 2026-08-10

### Added
- **Cohort analysis** (new *Analytics* tab, was *Trends*). Campaigns are grouped
  by the month or quarter they were created, and each cohort is tracked across
  its lifetime periods (M0, M1, M2…):
  - **Retention curves** — one line per cohort decaying/growing across M0..Mn,
    the canonical cohort chart.
  - **Heatmap matrix** with an **Absolute / % of M0** toggle. Retention mode
    normalises each cohort to its first period so cohorts of very different
    sizes can be compared by decay shape.
  - **Per-cohort summary** with totals, ROI, and first/last active period.
  - Revenue and conversions are attributed to the period the event occurred,
    not the click period — delayed payouts no longer collapse into the launch
    month. CR is the share of clicks that converted (0–100%).
- **Browser-language detection** for first-time visitors: the UI now opens in
  the language the browser reports instead of a hard-coded Russian default. The
  same `'ru'` fallback was removed across user creation, login and profile
  settings.

### Fixed
- **click.php** returned a bare HTTP 500 on any campaign without a configured
  stream/offer (`FOREIGN KEY constraint failed` on `offer_id = 0`). Clicks now
  log with `offer_id NULL`, and the click path is wrapped in try/catch so any
  future failure returns a JSON error + a `system_logs` row instead of a silent
  empty-body 500.
- **Trends** only plotted days that had traffic, so a single active day looked
  "stuck" at the X origin. Days and hours are now zero-filled across the
  selected range, matching the dashboard.
- **i18n**: hardcoded Russian labels in the Trends chart tooltip, and
  browser-locale date/number formatting in Cohort, now follow the selected UI
  language across all seven locales (en, ru, uk, es, zh, fr, de). The heatmap
  intensity scale reads `--color-primary` via `color-mix`, so it adapts to every
  theme (light/dark/green/neon/custom) instead of a hard-coded coral hex.

## [0.9.7.0] — 2026-08-10

### Added
- **A local landing is served at its own `/lander/<slug>/`, matching Keitaro.**
  The Folder field advertised that URL from the day slugs landed, but nothing
  answered it: a landing's files were reachable only during a real click,
  resolved from the `orbitra_lp` cookie, so there was no way to look at a landing
  without sending traffic through a campaign. Like Keitaro, the served HTML gets
  a `<base>` tag injected so the page's relative paths (`img/a.png`) resolve
  inside its folder — which is why Keitaro's own requirements say a landing must
  not ship a `<base>` of its own. Assets go through the same extension whitelist
  and path containment the click flow uses; `.php` is not served or executed
  there, since a PHP landing needs the click context this route has none of.
  Nothing is logged: this is a look at the landing, not a visit to a campaign.
  On Apache the route also needs a rewrite: `.htaccess` only forwarded `/r/` and
  the Click API to `index.php`, with no catch-all, so `/lander/<slug>/` matched
  nothing on disk and Apache answered its own 404 before PHP ran. Nginx installs
  were unaffected — their `try_files` already falls through to `index.php`.
- **Code / Preview toggle in the landing editor.** Preview loads the landing from
  `/lander/<slug>/` in an iframe, so it is the page as a visitor receives it —
  images, video, CSS and scripts included — rather than a rendering of the HTML
  on its own. Switching to it forces a reload, so it never shows the state from
  before the last save or upload, and a button opens the same URL in a new tab.
- **The Domains page says why SSL is unavailable instead of leaving it to guess.**
  On shared hosting where `shell_exec` is removed or Certbot is not installed, a
  parked domain sat at "waiting for certificate" with no indication that the
  server can never issue one. The page now checks the server's capability once
  on load — shell, Certbot, nginx config, writable ACME directory — and shows a
  banner naming the blocker when issuance is impossible, so the operator knows
  to use a dedicated VPS or issue through their hosting instead of waiting.


  `chmod +x /var/www/orbitra/cli/*.php`, and git tracks the executable bit — so
  those files were permanently "locally modified" and any update touching one of
  them stopped with *your local changes would be overwritten by merge*. The bit
  bought nothing: the scripts are invoked as `php <path>`. It is no longer set,
  `core.fileMode` is turned off for the repository, and the panel's update button
  turns it off too, so installs that already carry the mode change can update
  without being reinstalled.
- **PHP called `shell_exec` directly in 46 places.** On hosts where the function
  has been removed rather than merely disabled, PHP 8 raises an `Error` that `@`
  does not suppress — so saving a domain, syncing the nginx config or checking
  for Certbot died as a bare 500 with no explanation. Everything goes through
  `core/shell.php` now: `orbitraShell()` returns `null` instead of fataling,
  `orbitraShellAvailable()` lets a feature check before it starts, and
  `orbitraRemoveDirectory()` replaces the two `system('rm -rf …')` calls that had
  the same problem. Certificate issuance checks for a usable shell and for
  Certbot before touching any domain, rather than marking domains failed for a
  reason that has nothing to do with them.
- **Nothing could start issuance from the panel.** The queue was worked only by
  cron and by a process spawned in the background on save, both of which need
  `shell_exec` — disabled on a great many hosts. Where it is, every domain sat at
  "pending" with nothing to click and no indication why. The Domains page now has
  an *Issue SSL* button that runs the worker inside the request and reports back
  how many certificates were issued, how many are waiting on DNS and how many
  failed — naming the blocking reason outright when Certbot is missing,
  `shell_exec` is disabled, or the server is not running nginx.
- **A certificate was attempted once and never again.** Issuance was a single
  background shot fired when a domain was saved with HTTPS-only ticked, and
  nothing was ever scheduled to run it a second time — `install.sh` installs no
  cron at all. Minutes after pointing an A record, DNS has not propagated, so
  that one attempt failed, the domain was marked `failed`, and it stayed on a
  broken certificate until a human reopened and re-saved it. Certificates are now
  worked by `core/ssl_manager.php`: every parked domain is a candidate, the
  domain's A record is compared with this server's address *before* Certbot runs
  so a domain that cannot validate never spends one of Let's Encrypt's five
  failures per hostname per hour, and a failure is rescheduled on a widening
  ladder (1h, 1h, 2h, 6h, then 12h) rather than being final. A domain still gets
  its certificate immediately on being added; the hourly pass exists only to
  finish what could not be issued then.
- **Issuance was tied to the HTTPS-only toggle.** Adding a domain without it left
  `ssl_status` at `none`, which meant no certificate was ever requested, and
  turning it off later reset the status and dropped the domain out of the queue.
  Parking a domain is now the request for a certificate, as it is in Keitaro;
  HTTPS-only only decides whether `http://` redirects to `https://`.
- **A domain could show an SSL tick while the browser was served the catch-all's
  self-signed certificate.** `ssl_status` was set to `installed` the moment a
  certificate appeared under `/etc/letsencrypt/live/<domain>/`, and nothing ever
  checked whether nginx was actually serving it — the HTTPS server block for a
  domain is written only when the config is regenerated with its `fullchain.pem`
  already on disk. `cli/ssl_installer.php` made this reachable: when it found a
  certificate already present it marked the domain installed and `continue`d,
  skipping the config rebuild entirely. `check_ssl_status` now reconciles every
  answer against the filesystem and the live config, returns `cert_present` and
  `https_active` separately, and rebuilds the config once when a certificate
  exists that nothing is pointing at. The installer reconciles once per run
  instead of per domain, including on the path where the certificate was already
  there.

### Changed
- **The campaign stream no longer carries its own copy of the landing form.** It
  had one — 271 lines duplicating `LandingEditor` — which is why the two behaved
  differently: the stream's copy took a ZIP while creating a landing and the
  Landings page did not, and every fix had to be written twice. The stream now
  renders `LandingEditor` and receives the saved id through a new `onSaved`
  callback to wire the landing into its rotation. `CampaignEditor` loses 309
  lines along with the state that existed only to feed the copy (landing groups,
  the campaign list, the postback key, the offer-link hint) and three API calls
  it made on every open.

### Fixed
- **Creating a local landing from the Landings page gave no way to upload the
  archive.** The form said "save the landing settings first to upload archive
  files" and then closed the window, so the file panel it was pointing at could
  only be reached by finding the landing in the list and reopening it. Saving now
  keeps the editor open and switches it to edit mode in place, and the create
  form takes a ZIP directly — held until the landing has an id, then uploaded.
- **The update button failed with `unable to unlink old
  'frontend/dist/assets/index.js': Permission denied` on every install made by
  `install.sh`.** The script chowned the tree to `www-data` and *then* built the
  frontend as root. Vite empties and recreates `frontend/dist` on each build, so
  the bundle and its directory came out root-owned — and replacing a file
  requires write permission on its directory, not on the file, so `git pull`
  running as the web user could never get past it. The same applied to `.git`
  and `mcp/node_modules`. The chown now runs last, after the frontend build and
  the MCP dependency install. Existing installs need one manual
  `chown -R www-data:www-data /var/www/orbitra`; after that the button works.
- **`run_update` passed git's raw permission error through.** It already
  translates "dubious ownership" into an actionable message; a permission
  failure now gets the same treatment — the cause and the `chown` command to fix
  it, rather than git's wording. Anything stashed before the pull is restored
  before the handler returns.
- **"ZIP upload error" was the only thing a failed archive upload ever said.**
  `handleZipUpload` alerted a fixed string from its `catch`, so every non-2xx
  answer — a 500 from the handler, a 413 from nginx, a request that never
  finished — arrived as the same four words. `upload_landing` now names each
  failure: the body exceeding `post_max_size` (with the actual sizes), each
  `UPLOAD_ERR_*` code in words, a missing `zip` or `fileinfo` extension with the
  package to install, a `landings/` directory the web server cannot write to
  (with the `chown` command), and the MIME type actually detected when the file
  is not a ZIP. The whole handler is wrapped so a `Throwable` returns JSON
  instead of a 500.
- **A failed extraction was reported as a successful upload.** `mkdir()` and
  `ZipArchive::extractTo()` both had their return values discarded, so when the
  landing directory could not be created or written, the panel said the archive
  was extracted and the landing quietly served nothing. Both are checked now.
- **An archive PHP cannot decompress looked like a permissions problem.** The
  "maximum compression" preset in 7-Zip and WinRAR writes LZMA, BZip2 or PPMd
  entries; libzip is normally built with Store and Deflate only, so the archive
  opens and lists correctly and only `extractTo()` fails. A failed extraction
  now inspects each entry's compression method and, when it is one PHP cannot
  read, names it and says to repack with Deflate.
- **The landing editor swallowed the server's message on every file
  operation.** Reading, saving and uploading a file inside a landing each
  alerted a generic string. They all show what the server said, falling back to
  the HTTP status and only then to "network error".
- **A certificate the browser rejected could show as installed.** A
  `fullchain.pem` that holds only the leaf — missing the intermediate — is the
  single most confusing TLS state: Firefox fills the gap from its own store and
  opens the site, while Chrome and curl fail with *unable to get local issuer
  certificate*. That happens when a config pointed at `cert.pem`, a manual edit
  truncated the file, or a certbot run wrote leaf only. `core/ssl_manager.php`
  now counts the `BEGIN CERTIFICATE` blocks in the chain on every run: fewer
  than two marks the domain `failed` with a named reason (`incomplete_chain`)
  instead of `installed`, both right after issue and on the later pass that
  catches a file that went wrong after the fact. nginx is never pointed at a
  half-chain.
- **Server-side error messages were hard-coded in Russian.** `upload_landing`
  and the SSL worker returned whole sentences in Russian — the DNS mismatch
  detail, the Certbot-no-output fallback, every archive-upload error. In a panel
  that ships seven locales, a backend string the frontend cannot translate is a
  bug, not a stylistic preference. The backend now returns machine codes
  (`dns_mismatch`, `certbot_no_output`, `not_a_zip`, `zip_unsupported_compression`,
  …) plus a `detail` object of the measured facts (sizes, addresses, the MIME
  type detected), and the frontend phrases them per locale. Certbot's own output
  is diagnostic text and passes through untranslated.

## [0.9.6.8] — 2026-08-10

### Fixed
- **Creating a landing failed with "network error" on servers without the
  `intl` extension.** A local landing left with an empty *Folder* field derives
  its slug from the name, and that derivation called
  `transliterator_transliterate()` — a function only `php-intl` provides, which
  `install.sh` never installed. On PHP 8 calling a function that does not exist
  raises an `Error`, and `@` does not suppress it, so `save_landing` died as a
  bare 500. Slugs now transliterate through a built-in Cyrillic/Latin table
  (with `iconv` as a second pass) whenever `intl` is missing, producing the same
  slug it would have produced with `intl` for the alphabets that reach this code.
- **A failed landing save reported "network error" regardless of the cause.**
  `save_landing` could let a `Throwable` escape as a 500, and the landing forms
  alerted a fixed string on any thrown request — so a PHP fatal, a rejected slug
  and a genuinely unreachable server all read identically. The endpoint now
  answers `{status: "error", message: …}` and logs the fatal, and both landing
  forms show the server's own message, falling back to the HTTP status and only
  then to "network error".
- **Slug errors were shown as raw codes.** `landing_slug_taken` and friends are
  stable codes so each locale can phrase them, but the forms alerted the code
  itself. They are translated now, in all seven UI languages.
- **An auto-generated slug that collided rejected the save.** A landing named
  after an existing one — or named `lander` — was refused for a folder name the
  operator never typed. A derived slug that is taken or reserved now falls back
  to `name-2`, `name-3`, …, and to `landings/<id>/` if nothing is free. A slug
  typed by hand still reports the conflict rather than being silently changed.

### Changed
- `install.sh` installs `php-intl`. It is optional — the fallback table covers
  Russian, Ukrainian and Latin diacritics — but with it every alphabet
  transliterates. System status reports whether it is loaded.

## [0.9.6.7] — 2026-08-08

### Fixed
- **Creating a local or action landing failed with a NOT NULL constraint
  violation.** The `url` column on `landings` is `NOT NULL`, but local and
  action landings legitimately have no URL, and `save_landing` passed `null`
  through whenever the caller (the MCP tools, the old quick form, the new
  stream modal) did not send one. The field now defaults to an empty string,
  so every caller saves cleanly. Surfaced by the v0.9.6.6 stream modal, which
  sends no URL for those two types.

## [0.9.6.6] — 2026-08-08

### Added
- **Create and edit a landing from inside a campaign stream.** The quick modal a
  stream opened (name / type / URL) is now the full landing editor: four type
  tabs (Local / Redirect / Preload / Action), group and status, a named folder
  for local landings, a redirect-method selector, the complete Action block
  (send-to-campaign / 404 / text / HTML / nothing), and the offer-link hint with
  a copy button and HTML/JS/PHP formats for redirect landings. A new Edit button
  next to each landing in the stream opens the existing landing in the same
  modal, so the full form is reachable from where the landing is wired up — not
  only from the dedicated Landings page. The misleading
  `window.location.replace('{offer}')` placeholder has been removed from the
  Action text/HTML fields.

## [0.9.6.5] — 2026-08-08

### Added
- **The landing create/edit form now matches Keitaro.** The landing type is
  chosen from four tabs (Local / Redirect / Preload / Action) instead of a
  dropdown, matching the offer editor's tab pattern.
- **Named folders for local landings.** A local landing's files used to unpack
  into `landings/<id>/` — functional but opaque. Landings now carry a `slug`,
  and the directory is `landings/<slug>/` (shown as `/lander/<slug>` in the
  editor). The slug is the single source of truth resolved through one helper,
  `orbitraLandingDir()`, so every path-bearing endpoint (upload, file list,
  file operations, asset serving) follows it. The visitor never controls the
  slug: the cookie carries the landing's numeric id and the slug is looked up
  server-side, so a request cannot be aimed at an arbitrary directory. Existing
  landings are backfilled a slug from their name on migrate (transliterated,
  uniqueness ensured), and renaming the slug in the editor moves the folder.
  An empty slug falls back to `landings/<id>/`, so nothing ever breaks.
- **Redirect method for redirect landings.** A redirect landing can pick its
  method — HTTP 302, JavaScript, or Meta refresh — the way an offer already
  could. The chosen method applies on the final hop to the landing URL.
- **Copyable offer-link snippets in three formats.** The offer-link hint now
  carries a copy button on every snippet, is shown for redirect landings too
  (not only local/preload), and for a redirect landing offers the three
  integration shapes an external page needs: plain HTML (`<a href="{offer}">`),
  `document.write` JS (carrying `window.location.search`), and server-side PHP
  (carrying `_token`). Localised across all seven UI languages.

## [0.9.6.4] — 2026-08-08

### Security
- **Five System Settings fields were never saved.** `global_settings` had a
  hardcoded key whitelist that accepted eight settings and silently discarded
  five more that `SystemSettings.jsx` sends: `stats_enabled`,
  `stats_retention_days`, `archive_retention_days`, `admin_ip_access` and
  `ignore_prefetch`. The form showed them, the save reported success, and the
  values were thrown away — so every value the operator believed they had set
  was still the default. Three of them were never read by anything at all.
  All five are now whitelisted for read and write, validated (booleans
  normalised, retention windows clamped, the access list parsed before it is
  stored), and — where they describe behaviour — actually enforced.
- **`admin_ip_access` advertised access control that did nothing.** The panel
  showed it under a shield icon as an IP allow-list for the admin surface, but
  no code ever read it. It is now a real allow-list: an empty value leaves the
  panel open to everyone (the default, unchanged), a populated list restricts
  both `admin.php` and the authenticated `api.php` surface (sessions *and* API
  keys) to the listed IPv4/IPv6 addresses and CIDR ranges. The check runs
  before the session is created, so an unlisted client never reaches a login
  form. First-time setup (no users yet) is exempt, so the operator cannot lock
  themselves out before creating the first account.
- **Any signed-in user could read files outside a landing's folder.** The landing
  file endpoints interpolated the landing id into the path as a string, so
  `?action=get_landing_file&id=..&path=config.php` pointed the "allowed" root at
  the application directory and returned `config.php` — the postback signing key
  and the database path — as well as `api.php` itself. The containment test was
  also a bare string prefix, which treats `/landings/12` as living inside
  `/landings/1`. Both are gone: the id is cast to an integer, the relative path is
  normalised with any `..` segment rejected outright, and an existing file is
  re-checked through `realpath()` so a symlink cannot lead out either. The same
  resolver now serves every landing file operation.
- **A bare `_subid` in the URL was accepted at the landing→offer transition.**
  `/?_lp=1` resolved the original click first by signed `_token`, then by
  cookie, then — as a documented "Keitaro-shaped" fallback — by an unsigned
  `_subid` query parameter. That last step let anyone attribute a visit to any
  click id they liked, since `_subid` carried no proof. The fallback is
  removed: a signed `_token` (for landings on another domain) or the tracker's
  own cookie (for local/preload landings) are the only accepted sources. The
  documentation's claim that an unsigned click id is refused now matches the
  code.

### Added
- **The `{offer}` macro in local landings.** A landing's buy button is written the
  way it is in Keitaro — `<a href="{offer}">Buy</a>` — and the tracker substitutes
  the URL of the offer bound to the stream, click id included. `{offer_id}`,
  `{clickid}`, `{subid}`, `{token}` and every click parameter are substituted too,
  with values taken from the URL escaped. No other braces are touched, so JS
  template literals, Vue and Angular syntax inside a landing survive. With no offer
  on the stream `{offer}` becomes `/?_lp=1` rather than an empty link. Note that
  `{offer}` expands to the advertiser's URL, so choosing between several offers
  goes through `/?_lp=1&offer_id=N`, which also re-attributes the click.
- **Landing actions, as five choices instead of a free-text field.** Send to
  campaign, show a 404, show as text, show as HTML, do nothing — available both on
  a landing of type Action and on a stream with the Action schema, which
  previously understood two of them and silently did nothing for the rest.
  Existing action landings keep their behaviour: a payload becomes "show as HTML",
  an empty one becomes "do nothing".
- **`_token` for landings hosted elsewhere.** A redirect landing lives on another
  domain and cannot read the tracker's cookies, so its offer link had no way to
  say which click it belonged to and simply failed. The tracker now appends
  `_subid` and a signed `_token` (HMAC-SHA256, 24 hours) to the landing URL, and
  `/?_lp=1` accepts the token in the cookie's place. Unsigned click ids from
  strangers are refused.
- **JS adapter** (`js/orbitra-adapter.js`). Carries the click onto a landing's
  inner pages and forms, and exposes `orbitraPostback()` so a thank-you page can
  report a conversion with no affiliate network in between. Unlike its Keitaro
  counterpart it leaves `#anchors`, `mailto:`, `tel:` and `javascript:` links
  alone — rewriting those is what breaks popup forms and smooth scrolling — and
  never hands the click id to a third-party domain.
- **Create a landing or an offer without leaving the stream.** The schema editor
  gained "Create landing" and "Create offer" next to "Add"; the new item drops
  straight into the stream, and the cached dropdown is refreshed so it appears.
- **File operations in the landing editor**: create, upload, rename, move and
  delete. Writes are limited to a whitelist of extensions, so `.php` and
  `.htaccess` cannot be created, uploaded, or arrived at by renaming an HTML file.
- **Offer selection before or after the click.** A stream can defer the choice to
  the moment the visitor leaves the landing, so a slot that fills up while they
  read is not already spent on them. The click is logged without an offer and is
  attributed when `/?_lp=1` fires.
- **PHP landings**, off by default and enabled per instance in
  Settings → General. Entry point `index.php`, `$rawClick->get('parameter')` for
  the click, and an execution timeout of 1–9 seconds so one slow landing cannot
  tie up the workers the whole site shares. Uploads are scanned with PHP's own
  tokenizer for shell, `eval` and timeout-defeating calls, and a failing archive is
  removed rather than left half-installed. The scan is a speed bump, not a
  sandbox — `disable_functions` and `open_basedir` in `php.ini` are what actually
  contain a landing, and the documentation says so.
- **[docs/landing-pages.md](docs/landing-pages.md)** — one page covering all four
  landing types, the macros, the adapter, PHP landings and the mistakes that
  produce each error message.

### Fixed
- **The panel became unreachable at the server IP once a domain was parked.**
  Two causes, one symptom. `updateNginxConfig()` rewrote the site config with
  `server_name <parked domains>` and no catch-all block, so nothing explicitly
  owned requests addressed to the bare IP; and SSL was issued with
  `certbot --nginx`, whose installer plugin then edited that same file —
  narrowing `server_name` to the domain being issued and appending
  `return 404`, which the IP request landed on. It came back on every renewal.
  Deleting the domain you always used left no way in short of remembering which
  other domains were parked.

  The generated config now always begins with a
  `listen 80 default_server; server_name _;` block, so access by IP is
  structural rather than incidental, and certificates are obtained with
  `certbot certonly --webroot` — Certbot never touches nginx again. Orbitra
  writes the HTTPS server blocks itself, as it already did.
- **HTTPS on the server IP served a parked domain's certificate.** Let's Encrypt
  does not issue for bare IPs, so `https://<ip>/admin.php` matched whichever
  domain owned the first 443 block and failed on a name mismatch. The installer
  now generates a self-signed certificate for the IP and gives it a
  `listen 443 ssl default_server` block: the browser still warns, but the panel
  opens.
- **`/.well-known/acme-challenge/` was blocked by the dotfile deny rule**, so a
  webroot certificate could never be issued. It is now served from an explicit
  `location ^~` above the deny.
- **The config hardcoded `php8.3-fpm.sock`**, so on any other PHP version the
  first domain save produced a config that failed `nginx -t`. The socket is
  detected.
- **A failing config was installed anyway.** The old writer staged the new
  config as `orbitra.tmp` — a file nginx does not include — then ran `nginx -t`,
  which therefore tested the *old* config, and renamed the untested file into
  place. A bad generation could leave a server that would not come back up after
  a restart. The new config is tested where nginx actually reads it, and the
  previous one is restored if the test fails.
- **The installer, the panel and the recovery scripts each generated their own
  config**, and the three had drifted apart. They now share
  `core/nginx_config.php`.

### Added
- **`cli/nginx_sync.php`** — one command that rebuilds the web-server config
  from the database, repairs renewal configs left behind by the old
  `certbot --nginx` (otherwise the next renewal re-breaks IP access), and
  generates the self-signed certificate:

      sudo php /var/www/orbitra/cli/nginx_sync.php

  Existing installations should run it once after updating. `fix_nginx.sh` and
  `restore_https.sh` are now thin wrappers around it.
- **Configurable admin panel path.** *Settings → System → Admin panel path*
  moves the panel from `/admin.php` to `/your-path`, after which `/admin.php`
  answers 404 — so the login form is not sitting at the one URL every scanner
  tries against an IP range. This hides the panel; it does not replace the
  password, and `/api.php` still answers and enforces its own authentication.
  The way back in if the path is forgotten:

      php /var/www/orbitra/cli/admin_path.php reset

### Added
- **Data retention is now enforced.** The *Log retention* and *Archive retention*
  fields in System Settings were saved but never acted on — clicks, conversions
  and archived campaigns accumulated forever. `cli/cleanup_cron.php` purges them
  in chunks (so a multi-million-row table is not locked under one statement),
  honouring the configured windows, and is meant to run once daily:

      0 3 * * * php /var/www/orbitra/cli/cleanup_cron.php >> /var/log/orbitra_cleanup.log 2>&1

  Conversions are deleted both by their own `created_at` and via the
  `ON DELETE CASCADE` on `clicks(id)`, so neither table anchors the other.
- **`ignore_prefetch` is now enforced on every click entry point**, not only
  `index.php`. The header check also recognises modern `Sec-Purpose` /
  `Sec-Fetch-Mode` hints, so current Chrome and Edge prefetches are dropped
  instead of counted as real clicks.

### Fixed
- **The dead `fix_nginx` generator still shipped alongside the shared one.**
  `action=fix_nginx` hand-wrote its own nginx config, hardcoded the `php8.3`
  FPM socket, copied it into place via `sudo cp` and reloaded **without running
  `nginx -t`** — exactly the class of bug the `core/nginx_config.php` rewrite
  was written to eliminate. The action now delegates to that shared generator
  (the same path `regenerate_nginx` uses), so a "fix my nginx" call produces a
  tested, reload-safe config.
- **The landing editor's code examples ignored the UI language.** The
  `{offer}` / `/?_lp=1` snippets hardcoded Russian ("Купить", "Оффер 10")
  regardless of the selected locale; only the surrounding prose was translated.
  The example text is now localised across all seven languages.

## [0.9.6.3] — 2026-08-07

### Fixed
- **MCP connector returned 0 tools.** `mcp.php` decoded `tools.json` with
  `json_decode(..., true)`, which turns an empty `{}` into an empty PHP array,
  and `json_encode` then emits `"[]"` rather than `"{}"`. Every parameter-less
  tool therefore served `"properties":[]` and `"additionalProperties":[]`, both
  of which the MCP spec defines as records, so the client rejected the whole
  `tools/list` with *“expected record, received array”* and exposed no tools.
  `inputSchema` is now normalised at manifest load — `properties`,
  `patternProperties`, `$defs` and `definitions` are coerced to objects, and an
  array-valued `additionalProperties` becomes `true` — recursively over nested
  schemas. The fix holds regardless of which `tools.json` revision is deployed.
- **Every panel save returned 503.** The bulk edit shipped in 0.9.6.2 rewrote
  the request-body helper so it recursed on itself instead of reading
  `php://input`, so every real POST (login, bot lists, every form save) spun
  until the PHP-FPM worker died and nginx answered 503. The helper reads the
  stream again.
- **Bot IP table rendered blank rows.** The panel read `item.value` while the
  table column is `ip_or_cidr`, so every row was empty; the API now returns a
  stable `value` alias. Bot lists are also searched and paged in SQL — a flat
  first-1000 fetch left everything past row 1000 invisible and undeletable, and
  blacklists routinely reach tens of thousands of rows. The panel gained a
  search box, a shown-of-total counter and a *load more* button.
- **Raw translation keys showed across the panel.** `t()` returns the key
  itself when a translation is missing and no fallback is passed; 39 keys had
  no entry. The bot-list keys had landed in the wrong locale section (anchored
  on `"noRecords"`, which occurs earlier in the file), so the Bots page showed
  literal key names, and the payout-model dropdown, campaign parameters, stream
  device types, all 15 admin tile descriptions and six common labels had no
  translation at all. Re-anchored and added across all seven locales
  (de / en / es / fr / ru / uk / zh); parity at 1838 keys.

## [0.9.6.2] — 2026-08-07

See [README.md — What's New in v0.9.6.2](README.md#whats-new-in-v0962).

### Added
- Remote MCP over a URL (`mcp.php`).

### Fixed
- Uploaded landings showed no images, video or fonts (relative paths resolved
  against the domain root → 404). Assets now resolve against the shown landing.
- Media requests (`.webp`, `.mp4`, `.avif`, `.webm`) fell through into campaign
  matching, logging phantom clicks and returning HTML in place of the file.
- Bot blacklists on Settings → Bots were no-ops that reported success.
- The MCP page pointed at the wrong Claude dialog.
- CSRF was only enforced on POST; now covers every mutating method.

## [0.9.6.1] — 2026

See [README.md — What's New in v0.9.6.1](README.md#whats-new-in-v0961).

### Fixed
- Postback queue never ran (no UI to install the delivery cron).
- S2S log marked every postback as an error (read a legacy column).
- Rows abandoned by a crashed worker were stuck forever (stale `in_flight`).
- Retry ladder stopped one step short of the 24h attempt.
- Today's ad spend froze at the first sync (re-syncs discarded as duplicates).
- Cloaking sensitivity had two levels instead of three (`medium` == `high`).
- SSRF re-check bypassed bare-IP hosts; hardened `curl proxy`.
- `form_submit` dropped the port.

### Added
- JS fingerprint check for cloaking (optional, off by default).

## [0.9.6.0] — 2026

See [README.md — What's New in v0.9.6.0](README.md#whats-new-in-v0960).

### Added
- Redirect types at runtime (HTTP 302, JS, Meta refresh, iframe, form submit,
  curl-proxy).
- Cloaking with safe-page / money-page split.
- S2S postback queue with retry.
- Cost auto-import (Facebook Ads / Google Ads).
- Redirect/iframe/file redirect types, local landings.
