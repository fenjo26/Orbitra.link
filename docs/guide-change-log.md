# Change log: what you changed, and what it did to the numbers

The tracker knows what the numbers were; it does not know what you did. The change log is where you write it down — "CPC 0.12 → 0.15", "added creative #4", "payout raised to $20", "paused the worst zones in the cabinet" — each entry with a time. The entries show up as markers on the charts, and every one gets the numbers before and after it, so "did the bid help, or was it the creative?" has an answer.

An entry belongs to one object: a **campaign**, an **offer**, a **landing** or a **traffic source**. If you work with local offers and barely touch campaigns, keep the log on the offer — its before/after counts that offer's traffic across every campaign.

## Where

- **Campaign** — editor → **Notes & changes** tab. The campaign's note (manager contacts, offer terms — whatever does not change) sits on top; the log is below it. Or from the campaign list: row menu (⋮) → **Record a change**.
- **Offer** — row menu (⋮) → **Change log**.
- **Landing**, **traffic source** — the notebook icon among the row's actions.
- **From a chart** — click a marker to open that object's log.

![Notes & changes tab](images/guides/change-log-01-tab.webp)

**Record a change** opens a short form:

- **Presets** — *CPC changed*, *Creative added*, *Landing changed*, *Budget changed*, *Changed in the ad account*: one click fills the category and a title to start from.
- **Category** — bid, creative, landing, offer, stream, budget, GEO, targeting, *in the ad account*, other. It sets the marker colour.
- **When** — empty means now. Set it to record a change made earlier (in your profile timezone; not in the future).
- **What changed** and **Why** — a short title and an optional note.
- **Stream** (campaigns only) — the before/after then counts only that stream's traffic.

Entries can be edited and deleted (pencil and bin on the entry).

### Tracker actions

A campaign's log also shows, in grey, what the tracker did by itself: [rules](guide-campaign-rules.md) that acted, rotation passes, the campaign or a stream switched on or off. They are read from the tracker's own logs — nothing is copied, and nothing here is AI or cloaking. Untick **Tracker actions** to hide them.

### After a save in the campaign editor

When a save changes something that matters — the cost model or value, stream weights, offers or landings in a stream, a stream added, removed or switched off — the editor offers to record it:

![Record these changes in the log?](images/guides/change-log-05-suggest.webp)

Untick what you do not want and press **Record**, or **No, thanks**. Nothing is written without your click.

## Before / after

**Before / after** under an entry shows the object's numbers in a window before the change and the same window after it — 1, 3 or 7 days for paid traffic, 14 or 30 days for organic and SEO, where a change takes weeks to show:

![An offer's log with before and after](images/guides/change-log-06-offer.webp)

How it is counted, and why:

- **By click time.** A conversion belongs to the window of its click, whenever its postback arrived. Counted by conversion date, the "after" window would collect the late approves of the "before" one.
- **Volumes per hour** (clicks, conversions, profit), so windows of different length compare fairly.
- **Windows stop at the neighbouring change** of the same object (marked with *), so two changes in a row do not blend — and at the object's first click, so a 30-day window over a week-old offer is not diluted by three empty weeks.
- **⚠ Postbacks are still arriving** — the "after" window ended less than two days ago (or has not ended): approves and revenue for its clicks will still grow.
- **Small sample** — under 100 clicks or 5 conversions in a window: the difference may be noise. **No traffic** — no clicks on either side.

## On the charts

The dashboard chart and **Analytics → Trend** draw each change as a vertical line in its category colour. Hover the dot at the top for the list; click it to open the log. The **Changes** button above the chart switches the markers on and off.

![Changes on the Analytics chart](images/guides/change-log-03-chart.webp)

- The markers follow the chart's filters: campaigns, offers or landings picked in Analytics (or the dashboard's campaign) — their changes; nothing picked — every object you can see.
- Several objects changed in one point: the dot turns the theme's text colour and shows the count; the tooltip gives each line its category colour and the object's name.
- Tracker actions show only when the chart is one campaign — on a chart of many they would bury your own entries.

### Marker colours

**Marker colours** in the log opens the legend; click a category's dot to pick your own colour. The choice is personal (this browser) and applies to every chart and log. Colours are per category, not per campaign: a colour says *what* was changed.

## Impact of all changes

**Impact** in a log opens a table with one row per change and the deltas of CR, approve, EPC, ROI and profit — sort by any of them to see which changes actually moved the numbers. In the campaign **report**, **Impact** shows that campaign's changes; on the all-campaigns report — the newest changes of every campaign, offer, landing and source you can see, with a filter by type. Rows that are still settling or rest on a small sample are dimmed; **Reliability** says why. **CSV** exports the table with the numbers before and after.

![Impact of changes across objects](images/guides/change-log-04-impact.webp)

## Access and AI

The log follows the object's own access: whoever can see a campaign, offer, landing or source can read its log; recording needs write access to it. The [AI assistant](guide-ai-assistant.md) and [MCP](guide-mcp.md) clients have `orbitra_change_log`, `orbitra_record_change` and `orbitra_change_impact`.
