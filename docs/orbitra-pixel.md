# Orbitra Pixel

The tracker's own pixel for landings that are **not in Orbitra**: on your own hosting, on Tilda, WordPress, any builder. One snippet in `<head>` and the landing works with the tracker the way an uploaded one does.

Where to get the code: **⚙ → Integrations → Tracking & Sites → Orbitra Pixel**.

> Landings and offers uploaded into Orbitra (local, LeadForge) need nothing — the tracker does all of this for them itself.

## What the pixel does

| | |
|---|---|
| **Click** | Counts the visit as a click of the campaign — the same click the reports and postbacks use. Link parameters (`utm_*`, `sub_id_*`, `fbclid`…) are stored on the click. |
| **Facebook / TikTok pixels** | Puts the campaign's pixels on the page: from the [Pixel Vault](facebook.md#4-browser-pixel-on-the-trackers-pages) (a profile with "Browser pixel" on) and a pixel id in the ad link (`?pixel=`, `?tt_pixel=`). The ad account changes in the campaign, not in the landing code. |
| **Lead** | On the thank-you page, counts the lead in Orbitra and sends `Lead` to Facebook / TikTok with the same event id as the Conversions API. A lead is never counted twice, even with both browser and CAPI on. |
| **Offer button** | Fills the offer button with the tracker's link, so the transition to the offer is counted. |
| **The rest** | Session recordings, the conversion popup and the bot check of the campaign also run through it, when they are on. |

## Setup in 4 steps

Everything happens in the **Orbitra Pixel** card.

### 1. Choose the campaign

The code belongs to one campaign. Below the choice the card shows what the pixel switches on for it: which Facebook / TikTok pixels go on the page, whether a pixel id is taken from the link, whether recordings and the popup are on.

If it says "No Facebook / TikTok pixel yet", press **Open the Pixel Vault**, add a profile with **Browser pixel** on and attach it to the campaign (campaign editor → pixel). No token is needed for this.

### 2. The code for every page of the landing

Copy the code from step 2 and paste it **right before `</head>`** on every page of the landing. On a builder — into the field for code in `<head>` of the whole site.

```html
<!-- Orbitra Pixel -->
<script>
  var orbitra_db_url = 'https://your-tracking-domain';
  var orbitra_campaign_token = 'CAMPAIGN_TOKEN';
</script>
<script src="https://your-tracking-domain/tracking.js"></script>
```

The offer button (optional) is a plain link with `{offer}`:

```html
<a href="{offer}" data-orbitra-offer>Order now</a>
```

### 3. The code for the thank-you page

On the page the visitor sees **after sending the form**, use the step 3 code **instead of** the step 2 code. The only difference is the line `orbitra_conversion = 'lead'`.

```html
<!-- Orbitra Pixel: thank-you page -->
<script>
  var orbitra_db_url = 'https://your-tracking-domain';
  var orbitra_campaign_token = 'CAMPAIGN_TOKEN';
  var orbitra_conversion = 'lead';
</script>
<script src="https://your-tracking-domain/tracking.js"></script>
```

- The lead goes **to the click from the landing**: the pixel remembered it there (for 7 days).
- A reload of the page **does not create a second lead**.
- If the thank-you page is on a **different domain** than the landing, pass the click id in its link: `…/thank-you?subid={subid}`.

### 4. Check the installation

Paste the page address into step 4 and press **Check**. Orbitra opens the page and tells you:

- whether `tracking.js` is on it;
- whether the code belongs to this campaign (a common mistake — code copied from another campaign);
- which mode the page is in: landing or thank-you;
- whether a Facebook pixel is pasted into the page by hand (Orbitra will not add a second one — remove the old code to manage the pixel from the campaign).

Watch live events with the **Meta Pixel Helper** Chrome extension.

## FAQ

**My landing already has a Facebook pixel pasted in.** Orbitra sees its id in the page and does not add its own, so there is no double PageView. To manage the pixel from the campaign, remove the old code from the landing.

**One campaign, several ad accounts.** Pass the pixel id in each ad's link: `?pixel=123456789012345`. The Facebook source template already passes `pixel`.

**Do I need a Conversions API token?** No. Without a token the browser pixel works. With one, conversions also go server-side on the postback — leads are still counted once.

**A custom AJAX form — Lead must go only when the lead was accepted.** Put `data-orbitra-lead="manual"` on the form and call `window.OrbitraPixelLead()` on a successful server answer. Submitting the form then sends nothing by itself. Repeated calls and a thank-you page afterwards do not add a second Lead: the event goes once per click, and Facebook merges copies by `eventID`.

**How do I report a conversion from my own code?** `KTracking.reportConversion(0, 'lead')` — counts the lead in the tracker and sends `Lead` to the pixels.

**The thank-you page belongs to the affiliate network.** You cannot put code there — the network's postback brings the conversion, and Lead reaches Facebook through the Conversions API.
