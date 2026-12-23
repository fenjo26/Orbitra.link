# Analytics: reports and comparison

Everything about "how is it going" lives under **Analytics** in the top menu. It has six tabs:

| Tab | Answers |
|---|---|
| **Reports** | Which country / offer / source / sub_id brings money — a table you group and filter |
| **Trend** | How a metric moved day by day (or hour by hour), and against an earlier period |
| **Compare** | Which of several campaigns, offers, landings or creatives does better — side by side |
| **Cohort** | How campaigns launched in one month behave over the following months |
| **Insights** | What to stop, what to scale, when to run ads, what to expect — ready answers in plain words |
| **Creatives** | Which ad file earns and which one burns money (administrators only) |

All numbers are counted the same way everywhere (dashboard, campaign list, reports, the AI assistant). Times are shown in the zone picked in the date picker — your profile's zone by default.

## Reports: find what makes money

**Analytics → Reports → By campaigns.** Pick a campaign at the top right (or leave *All campaigns*) and a period.

- **Group by** — one or several levels: campaign, offer, landing, source, country, device, OS, browser, `sub_id_1…5`, creative ID, domain, day, hour and more. Two levels (say, *Country → Offer*) answer "which offer works in which country".
- **Columns** — which metrics to show.
- **Filters** — any dimension with `=`, `!=`, contains, in list.
- **Compare** — adds the change against the previous period (or a week / a month ago) under every number. Green is better: for cost and cost-per-result a drop is green.
- **Export CSV** — the table as it is on screen.

![A report grouped by country, with period comparison](images/guides/an-01-report-compare.webp)

### One campaign's report straight from the list

In **Campaigns**, every row has a chart icon next to the link icon. It opens the report for that campaign only.

![The report icon in a campaign row](images/guides/an-06-row-report.webp)

The **Quick** row above the table switches the grouping in one click: source, stream, offer, landing, country, device, OS, `sub_id_1…3`, creative ID, ad campaign ID, ad campaign / adset / ad name, day. *Creative ID* shows which creative brings the traffic and how it converts — it reads the `creative`, `creative_id` or `ad_id` parameter of the campaign link, whichever the source template passes; *Day* gives the same numbers day by day. Several levels at once (say, *Creative ID → Day*) — in **Columns**, or click the grouping pill.

![A campaign report with the Quick grouping row](images/guides/an-07-campaign-report.webp)

**← Back**, the ✕, `Esc` or a click on *Campaigns* in the top bar returns to the list.

The second sub-tab, **Conversions**, is the conversion log: every postback with its status, payout and click.

## Trend: how it moved

**Analytics → Trend** draws metrics over time. Group by days, weeks, months, hours or day of week; narrow it to campaigns, offers, landings or any click field with **Add filter**.

![Trend controls with period comparison on](images/guides/an-02-trend-controls.webp)

Pick the metrics in the **Metrics** row (keep 3–4 for a readable chart). **Compare periods** overlays an earlier period as dashed lines:

- **Previous period** — the same length right before;
- **Week ago (−7d)** — the same weekdays a week ago, the fair comparison for a weekly rhythm;
- **Month ago (−28d)** or **Custom dates**.

For *today*, **Match elapsed hours** compares today until now with the same hours of the earlier day — no more "today looks bad" at 11 am.

![Trend chart: solid line is now, dashed is the previous period](images/guides/an-03-trend-chart.webp)

The cards above the chart show the totals and their change; the table below has the same numbers per day with a delta under each.

## Compare: put options side by side

**Analytics → Compare** draws up to 8 series on one chart and sums them up in a table. Modes: **Campaigns**, **Offers**, **Landing pages**, **Creatives**, **Periods** (several weeks on top of each other) and **Segments** (any combination of filters, e.g. "DE + iOS" vs "DE + Android").

![Three campaigns on one chart](images/guides/an-04-compare-chart.webp)

- **Normalize (%)** — puts series of different sizes on one scale, so a small campaign's shape is visible next to a big one.
- **+ 2nd axis** — a second metric (say, clicks and CR together).
- **Overlay prev period (dashed)** — each series against its own past.

The **Comparison Summary** marks the leader in each column and shows every series' difference from the first one (the baseline):

![Comparison summary](images/guides/an-05-compare-summary.webp)

## Insights: ready answers

**Analytics → Insights** is for people who do not want to read tables. Start with **Overview**: the main points in short, and each block opens in detail.

| Report | What it shows |
|---|---|
| **Stop or scale** | Campaigns, offers, ads and other groupings with a verdict. "Stop" and "Scale" appear only when chance alone would give such a result less than 5% of the time; the rest is "Wait" |
| **Hours and days** | An hour × weekday map and the hours that convert clearly better or worse |
| **Funnel** | Click → offer → conversion → sale, and the step that got worse than in the previous period |
| **Ad fatigue** | Ads whose CTR or CR fell by 30% or more |
| **Is it proven?** | Whether the best variant is really better, and how many more clicks are needed |
| **Conversion delay** | How long after the click half and 90% of conversions arrive |
| **Payback** | The share of spend returned by day 0, 1, 3, 7, 14, 30, 60, 90 |
| **Forecast** | The next 7–30 days and the month total, with a range and a reliability mark |

Good to know:

- Revenue here leaves out rejected and trash conversions, so it can be lower than in Reports. The forecast uses the same revenue as Trends.
- **What kind of traffic do you have?** Choose "Free" (search, social networks, mailings, app stores, a link on a flyer) or "Paid ads" at the top. For free traffic the spend reports are hidden and **Where people come from** appears: pages, sites and link tags, what grew and what fell.
- **How does the tracker know?** On your own site, from the `tracking.js` script (campaign → **Tracking** tab), the same one session recording needs; recording itself may stay off. It reports the page and the address the visitor came from. Search engines do not pass the query, and apps and messengers often hide the source: put a tag in those links. On a multi-page site turn on [one click per visit](session-recordings.md).
- **Mailings and offline.** Add `?utm_source=newsletter&utm_campaign=may-sale` or `?utm_source=wall-metro` to the campaign link: each name becomes a row in *Where people come from*.
- **Empty report?** It tells you which data is missing, how much there is now and where to set it up.
- *Stop or scale* and *Payback* need spend: connect [cost import](costs.md) or enter the total through **Campaigns → campaign menu → Update costs**.
- When two periods are compared, conversions get the same time to arrive, so recent days do not look like a failure. *Stop or scale* has no such correction: if conversions take more than a day, the report warns you.
- The forecast is an estimate from your own traffic, not a promise. It holds while budgets and ads stay the same, and needs at least two weeks of history.

## Quick recipes

- **Which offer to keep in the split?** Reports → group by *Offer* → columns CR, EPC, Profit. Or Compare → *Offers*.
- **Did yesterday's change help?** Trend → Compare periods → *Week ago* (same weekday), metric Profit.
- **iOS or Android?** Compare → *Segments*: one series with *OS = iOS*, another with *OS = Android*.
- **Which creative burns money?** Reports → group by *Creative ID*, or Compare → *Creatives*.
- **The campaign list itself** has **Compare** next to the date picker: the change against the previous period under every number in the table.

To get the same numbers in plain words, ask the [AI assistant](guide-ai-assistant.md): "How did Germany do this week compared to last week?"

Reference: [Reports, logs and metrics](reports.md), [Metrics cheat sheet](guide-metrics.md).
