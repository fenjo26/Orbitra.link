# Campaign rules: let the tracker watch the numbers

A rule is "if these numbers over the last N hours, then do this". The tracker checks it every few minutes on its own: it writes to Telegram, switches a losing offer or landing off in the split, or pauses the campaign. Nothing to install — the existing background task runs the rules.

## Where

Campaign editor → **Rules** tab. Start from a ready rule — it opens the form already filled in:

![The Rules tab with ready rules](images/guides/ru-01-empty.webp)

| Ready rule | What it does |
|---|---|
| **Offer spends without sales** | An offer in the split spent $20 in 24 h with no sale → switch it off in the split |
| **Campaign in the red** | The campaign spent $50 in 24 h with ROI below −50% → notify in Telegram |
| **Traffic stopped** | No clicks for 2 h → notify |
| **Stop-loss** | The campaign spent $100 in 24 h with no conversion → pause it |
| **Own rule** | An empty form |

## The form

![The rule form](images/guides/ru-02-form.webp)

- **What to watch** — the campaign as a whole, or **each offer** / **each landing** in the split separately (only those switched on in the campaign's streams).
- **Period** — the window the numbers are taken over: the last 1 h … 7 days.
- **When** — up to 5 conditions, all must hold: spend, clicks, conversions, sales, registrations, deposits, revenue, profit, ROI, CR, EPC. The numbers are the same as in the reports (safe-page traffic excluded).
- **Then**:
  - *only notify in Telegram*;
  - *switch it off in the split* — the offer or landing is paused in every stream of this campaign; the last one left on in a stream is never switched off;
  - *pause the campaign* — the same as the pause toggle. The ad network keeps spending: pause the ads there too (the form warns about it).
- **Do not repeat for** — after firing, the rule leaves the same target alone for this long (1 h … 7 days).
- **Check** — how often: every 5, 15, 30, 60 or 180 minutes.

Spend, profit and ROI need costs: a cost sync from the ad network or the campaign's cost model. With no spend recorded, an ROI condition never fires.

## Check it before switching it on

**Check now** runs the rule on the current numbers **without doing anything** and lists what would fire and what would not, with the values:

![Check now: nothing would fire, Keto Max has 5 sales](images/guides/ru-03-check-now.webp)

Save. The rules list shows each rule in plain words, with an on/off checkbox; the history of what fired is under the list:

![Two rules on](images/guides/ru-04-list.webp)

Campaigns with active rules carry a ⚡ next to their name in the campaign list:

![⚡ next to a campaign with rules](images/guides/ru-05-campaign-list.webp)

## Telegram

Messages go to the Telegram chats that have notifications on (**Notifications → Telegram for the team**). Set up the bot first: [Telegram bot](telegram.md).

## Recipes

- **Do not feed a dead offer**: each offer in the split, 24 h, spend ≥ 2 × payout and sales = 0 → switch it off in the split.
- **Night stop-loss**: the campaign, 6 h, spend ≥ $100 and conversions = 0 → pause the campaign.
- **Something broke**: the campaign, 1 h, clicks = 0 → notify (a dead domain or a stopped ad set).
- **Early warning**: the campaign, 24 h, ROI < −30% → notify.

Rules can also be set up in words through the [AI assistant](guide-ai-assistant.md): "Add a rule: if campaign 7 spends $100 without conversions in 24 h — pause it".

Reference: [Campaigns and streams → Campaign rules](campaigns.md#campaign-rules).
