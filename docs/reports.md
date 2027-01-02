# Reports, logs and metrics

## Time zone and period

All reports, charts and logs show time in a single zone: the one selected in the period calendar, or the profile zone when nothing is selected there. The list has about 350 zones grouped by region, with the profile zone pinned to the top. The calendar's first day of the week comes from the profile. In tables, hovering over a time shows UTC.

## Dashboard

- **Cards and chart** — visits, clicks, conversions, revenue, cost, profit for the period. The set of cards and the chart metric are configured in the dashboard settings.
- **Link monitoring strip** — under the cards: offers and domains by check status; a click opens Notifications → Checks. While the monitoring is off it says so. Switched on and off in the dashboard settings ("Link monitoring summary").
- **"Campaigns / Offers / Landings / Sources / Countries" blocks** — top 10. Which blocks are shown, and in what order, is set in the dashboard settings: tick a block and drag it by the ⋮⋮ grip (a finger works too). The blocks sit two to a row; with an odd number, the last one takes the whole row, so there is no gap next to it. It follows the dashboard's period and campaign filter; unique clicks are counted across campaigns, and per campaign when the dashboard is filtered to one. Clicking a column header sorts by any column on screen — and the full list is sorted before the top is cut. The sorting is remembered per block. Clicking a row opens that entity's settings — a campaign straight in its multi-tab editor, an offer, landing or source on its page with the editor already open (a PWA landing opens in its own constructor); a read-only user lands on the plain list page.
- **Columns and empty rows of the top 10 tables** — picked in the dashboard settings and put in order by dragging by ⋮⋮. Clicks, unique clicks and conversions are the default; cost, revenue and profit are added with a tick (a user without the finance right does not see them). Profit is green or red. Rows with no clicks, conversions and money in the period are hidden by default — the block header counts how many ("Hidden empty: 1"); the switch is in the same settings. When the picked columns are wider than the card, the table scrolls sideways inside it.
- **Latest clicks** — by default: event ID, date and time, campaign, OS (logo), browser (logo), IP, destination. The gear icon opens column selection (geo, device type, raw User-Agent and domain are also available); the order is set there by dragging by ⋮⋮, and a newly ticked column goes last. Columns can be dragged by the handle and resized; double-clicking the edge resets the width.
- **Direction** in Latest clicks answers "where did the visitor go": the name of the offer or landing on the line above, and under it the link the tracker sent them to (with the network's parameters and the click ID); the full link is in the tooltip. Where there is no link, the line under the name says why: "Shown by the tracker" — the page of an offer or landing uploaded to the tracker was served by the tracker itself; "The offer has no URL" — there was nowhere to send them. An offer or landing deleted after the click is marked deleted; a click that recorded only its stream is signed with the stream's name ("Stream: Main"); a pixel impression on an outside site reads "No redirect".
- If no geo database is installed, or only Sypex Geo is, a banner at the top suggests connecting one.

## Campaign list

Columns are chosen in the report customizer; ready-made presets exist (for example, "Traffic", "Landing → Offer"). Columns can be dragged and resized; ID, status and name are pinned left and stay put when the wide table scrolls. On a phone, rows turn into cards, and the set of metrics in a card is chosen separately.

The click log button in a campaign row opens the full traffic log filtered to that campaign.

**Compare** (next to the date picker) adds the change against the equally long previous period under every number — in % for counts and money, in percentage points for rates (ROI, CR…). Green means better: for spend and cost-per-unit metrics a drop is green. The Totals row compares too; the choice is remembered.

## Campaign report

A builder: grouping by one or several dimensions, filters, a set of metrics, CSV export.

The report opens from **Reports** in the main menu — over every campaign, or over the one picked next to the tabs — and from the report button on the Campaigns tab and in the campaign editor. The second section of the same page is the conversions log.

Click a column header to sort; click again to reverse. Rows are ordered inside their own level of the grouping, so a sorted child never leaves its parent. Numbers start from the largest, names from A. Empty cells (a dash) go last in both directions. The sorting is remembered, and a first click on **Clicks** goes straight to ascending: the report already opens sorted by clicks.

**Dimensions:** campaign, domain, referrer domain, referrer (page), stream, landing, offer, source; country, region, city; device type, OS, browser, language; day, hour; time to offer (buckets), time on landing (buckets); first and last PWA screen; campaign / ad group / ad ID, keyword, creative ID, external ID, `sub_id_1` … `sub_id_5`; campaign, adset and ad names; `utm_source`, `utm_medium`, `utm_campaign`, `utm_content`, `utm_term`, UTM placement; ISP, ASN, carrier and connection type; popup variant (design × text).

**Where the click came from:** *Referrer domain* is the site, *Referrer* the page on it (ready-made preset *Referrers (Domain → Page)*). `www.` and everything after `?` are dropped so one page does not split into hundreds of rows; the full address stays in the click details. Clicks without a referrer go to Unknown. Browsers often send only the site's home page, and apps send nothing, so the page is not always visible.

**Domain attribution:** the `Domain` dimension groups clicks by the historical tracking hostname recorded in `clicks.domain` when the click occurred (case-normalized), not the domain currently assigned to the campaign. Rotating a campaign to a new domain preserves historical performance under each domain separately, and older rows without a recorded domain appear under `Unknown`. Like `City`, `ISP`, `ASN`, and `sub_id_*`, `Domain` queries raw click rows (within `stats_raw_retention_days`); periods reaching past the freeze seam fall back to raw-only and display the available-from banner.

**Any link parameter:** once a click arrives with `?asdfg=556`, `asdfg` appears in grouping and filters by itself; there is no need to add it to the campaign. The list shows parameters of the last 30 days with an example value, and any other name can be typed. The same works in Trends, Compare, Cohort and Insights. **Your button** in the *Quick* row pins any field or parameter (remembered in the browser).

**Filters:** every report dimension supports `=`, `!=`, `contains`, `not contains`, `in list (a, b)` and `not in list` (comma- or newline-separated values). Active filters are shown as removable pills in the report toolbar.

Streams deleted before the version with stable IDs show up as "Deleted stream #N", and unnamed streams as "Untitled stream".

## Trends and cohorts

**Trends** — metric charts by day, week, month, hour or day of week with filters by campaign, offer, source, ad names and UTM tags. Multi-select of campaigns and offers. **Cohorts** — campaigns are grouped by launch month or quarter, and you can see how each cohort behaves over time. A row is when the campaigns were created, a column is when the income or clicks came; the bottom row adds up all campaigns. **Columns → Campaign age** switches to months of life (M0, M1…). Cohorts are useful when you launch campaigns regularly; for income by month alone use Trends grouped by month.

## Logs

**⚙ → Logs**, tabs: traffic, postbacks, S2S, system, audit, session recordings.

### Conversion log

**Reports → Conversions** (also **⚙ → Conversions**). Search by subid, tid or IP; filters by status, geo, campaign, offer and the site — the landing the click came through — and the period. They narrow each other. The table shows the click ID, status, payout, campaign, offer, geo, site, IP and date; the CSV export carries the same. The geo filter offers only the countries that have conversions within the signed-in user's campaign scope. When the log opens from one campaign's editor, the campaign is fixed.

The **Session recordings** tab lists replays of recorded visits with filters, sorting, pagination and bulk delete; see [Session recordings and click heatmaps](session-recordings.md).

### Traffic log

- **Columns:** the basic ones plus any click parameter as its own column (`ad_id`, `campaign_id`, `sub_id_N`, `ttclid`…). Suggestions come from parameters actually seen in clicks over the last 14 days. The column selection and order are remembered in the browser.
- **Filters:** campaign, stream, cloaking route and reason, period; for parameters — equals / not equals / in list / not in list / empty / not empty, up to 5 conditions. "Empty" answers the question "which clicks arrived without this parameter".
- **Loading:** "Show more" with no 100-row ceiling. Pagination is cursor-based, so new clicks do not shift the page.
- **CSV:** the same filters and visible columns, up to 100,000 rows, `;` separator, UTF-8 with BOM (Excel opens it in columns). Cells starting with `= + - @` are escaped.
- **The "Sub ID 1" column** — the incoming `sub_id_1` parameter, not the click ID. The click ID that goes to the network is the event ID.
- **OS and browser** — logo and version; in-app browsers (Facebook, Instagram, TikTok…) and bot names are recognized.
- **Destination and Direction** — the name of the landing or offer, and where the visitor went. Direction is the link with the network's parameters and the click ID (the full one in the tooltip, with the offer's name); for a page the tracker itself served (an uploaded offer or landing) — "Shown by the tracker" or "The offer has no URL"; for a click that recorded only its stream — "Stream: …"; for a pixel impression on an outside site — "No redirect". A stream action and the safe page read as on the click card.

### Click card

Opens from a click ID in the dashboard, logs and postback journal:

- device: OS and browser with versions, brand and model, in-app browser, bot name — parsed from the stored User-Agent on open, so it works for old clicks too;
- the stream that took the click ("EU (regular)"), uniqueness (campaign / stream / global), proxy flag, ISP / ASN;
- **Destination** — the actual redirect URL with the network's parameters and the click ID, or the stream action (404, text, safe page, "to campaign #N"). Where the place has no link — the name of the offer or landing whose page the tracker served (marked so below the name), "Offer #N (deleted)" / "Landing #N (deleted)" for one deleted after the click, "Stream: …" for a click that recorded only its stream, or "No redirect" (a pixel impression on an outside site);
- the domain the click arrived on;
- time in the panel's zone with the zone name plus a separate UTC line; landing view time, offer click time, and time to offer;
- time on landing and scroll depth;
- a **Session recording** button when the landing recorded this visit ([Session recordings](session-recordings.md));
- all click parameters, with ad network IDs first;
- the cloaking verdict and reasons — only if cloaking judged the click;
- the **browser check** verdict and its signs (GPU, platform, timezone), when the click was checked ([Browser check](browser-check.md)).

## How metrics are calculated

| Metric | Definition |
|---|---|
| **Clicks** | Every visit to the campaign link, whatever stream served it (as in Keitaro, since 1.8.5). Safe-page hits drop out when "Exclude Safe Page clicks from reports" is on |
| **Visits** | The same hits as Clicks — kept as a separate column as the CPV/EPV denominator |
| **Offer clicks, LP clicks** | The offer funnel: direct offer hops plus landing views from which the visitor actually went to the offer |
| **Uniques** | Separate per campaign, stream and globally |
| **CPC, CR, EPC** | Divided by clicks |
| **CPV, EPV** | Divided by visits — equal to CPC and EPC now that every visit is a click |
| **ROI** | Profit ÷ cost |
| **Margin** | Profit ÷ revenue |
| **Real LP / offer clicks, Real LP CTR** | Only clicks with a recorded landing → offer transition |
| **Time on landing, LP bounces, scroll depth** | From the timer on the landing page. Only visible time counts; the denominator is visits where the timer ran. Visits without a timer (a foreign domain without the script, bots without JS) are "Unknown", not zero |
| **Possible bots** | Visits where the landing timer ran but there was not a single mouse movement or touch. This is a hint to look closer at the source, not an exclusion from statistics |
| **Approved** revenue / profit / ROI | Only conversions of approved types |
| **Popup shown / CTR / clicks / closed / conversions** | See [Conversion popups](conversion-popups.md) |
| **PWA screen views** | See [PWA Funnel](pwa-funnel.md) |

Custom formulas — **Settings → Custom Metrics**. A beginner-friendly explanation of every column: [Metrics cheat sheet](guide-metrics.md).

If "Exclude Safe Page clicks from reports" is enabled in the campaign, safe hits leave clicks, visits and everything computed from them ([Cloaking](cloaking.md#recording-and-reports)).

## Fast reports on big trackers

From about 300,000 clicks a week the tracker keeps hourly totals of recent clicks, and the dashboard, the Campaigns / Offers / Landings / Sources lists, Trends and the campaign report read those instead of every click. It switches on by itself; smaller trackers work as before.

The numbers are the same as without it. When something changes in an hour (a visitor reaches the offer, ad spend is imported), that hour is read from the clicks again until its totals are rebuilt, usually within a few minutes. Conversions and revenue are always read live.

Campaign, stream, offer, landing, source, country, device, OS, browser, day and hour are ready from the start. Any other field or combination works too: `sub_id`, your own URL parameters, creatives, cities, country + zone. The first report with a new set of fields reads the clicks and the tracker notes the set; its totals are then built in the background, latest hours first, and the next reports get faster as it goes. Up to 12 sets of up to 4 fields are kept, and a set nobody has opened for 30 days is dropped.

Still read from the clicks: fields with almost a different value per click (a click ID passed in a `sub_id`), referrers and their domains, and the Organic insight.

The totals take disk space: usually about 10% on top of the raw clicks, up to 25% with lighter traffic, and more when many different parameters are used in reports. They are deleted together with the raw clicks of the same days.

Progress and size are shown in **System status → Statistics rollup**. To switch it off or force it on: `sudo php cli/db_maintenance.php fix --fast-reports=off` (`on`, `auto`).

## System status

**⚙ → Status** — disk, CPU, RAM, database size and recommendations. On hostings that hide `/proc`, RAM shows as N/A.
