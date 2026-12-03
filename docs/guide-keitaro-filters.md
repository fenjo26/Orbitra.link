# Keitaro filters in Orbitra

A cheat sheet for moving streams from Keitaro: which Keitaro filter to use in its place in Orbitra. An import from an SQL dump ([Migrating from Keitaro](keitaro-migration.md)) does almost all of this on its own; the table helps when you move streams by hand or check what the import did.

## First: "Relation" = AND / OR

Keitaro's stream filters have **Relation: AND / OR**. In Orbitra it is the **AND / OR** switch next to the word *Filters* on the stream card.

- **AND** — every filter must match.
- **OR** — one is enough.

A moderation interceptor in Keitaro is almost always on **OR**, so in Orbitra it needs **OR**. New intercepting streams start with OR by themselves. On streams moved by hand, do check the switch: under AND an interceptor made of many filters catches nobody.

![The AND / OR switch](images/guides/wp-04-new-intercept-or.webp)

Modes match too: **"Yes" (green) = Allow**, **"No" = Deny**.

## Mapping table

| Keitaro filter | In Orbitra | How to fill it |
|---|---|---|
| **Countries** | Country | Country codes. "Unknown" → the **Unknown** value (the "Add 'Unknown'" button); it works once a geo database is installed |
| **Device type** | Device | Desktop → `desktop`, Mobile → `mobile`, Tablet → `tablet`. Do not carry "Unknown" over: Orbitra treats an unrecognised device as desktop |
| **Operating systems** | Operating System | OS X, Mac → **macOS**; Ubuntu, Kubuntu, Fedora, Arch, GNU/Linux, Chrome OS, "Linux x86_64"… → **Linux**; "unknown" → **Unknown**. Windows Phone, Windows RT, Tizen, BlackBerry, CyanogenMod — through the **User-Agent** filter (below) |
| **Browsers** | Browser or User-Agent | Chrome, Firefox, Safari, Edge, Opera, Yandex, Samsung, Internet Explorer — the **Browser** filter. The rest — the **User-Agent** filter on its signature: OkHttp → `okhttp`, Headless Chrome → `HeadlessChrome`, UC Browser → `UCBrowser`, Opera Mini → `Opera Mini`, Openwave → `Openwave`, @empty → `@empty` |
| **Browser versions** | User-Agent | The version with the browser name: `Chrome/63.0.3239.84`, `Chrome/31.0.1650.63` |
| **User Agent** | User-Agent | Whole strings, one per line. Plain text means "contains", `*` is any characters, `/…/` is a regular expression, `@empty` is an empty header |
| **IP** | IP Address | Addresses, masks `1.2.3.*`, subnets `1.2.3.0/24`, ranges `1.2.3.4-1.2.3.99` |
| **Proxy** | Bot | Balanced sensitivity: the Bot filter weighs proxy and VPN signs. If Bot is already there, a second one is not needed |
| **Bot** | Bot | Balanced (recommended) |
| **Referrer** | Referrer | As in Keitaro: `target.my.com`, masks like `*spamgt*`. `@empty` is a direct visit |
| **Empty referrer** | Referrer | The value `@empty` |
| **Search engine** | Referrer | The engine's domain: `google.`, `bing.com` |
| **sub_id_1 … sub_id_N** | URL Parameter | The parameter name as in your link (`sub_id_1`), the values as in Keitaro (`{{age}}`) |
| **Ad Campaign ID**, **Creative ID** | URL Parameter | The name as in the link: `ad_campaign_id`, `creative_id`. The value is the unreplaced macro, e.g. `{{campaign_id}}` |
| **Source (site)** | URL Parameter | The `source` parameter |
| **Keyword** | Keyword | As in Keitaro |
| **Language** | Language | `en`, `de`; `en-IN` is India only |
| **ISP** | ISP | Provider names. Needs an ASN database |
| **Mobile operator** | Operator | Needs an operator database ([Geo databases](guide-geo-databases.md)) |
| **Connection type** | Connection type | `mobile`, `wifi`, `corporate` |
| **Uniqueness** | Unique click | `unique` / `non-unique` |
| **OS version** | OS version | `iOS 15-18`, `iOS <=14` |
| **Schedule** | Weekday, Time | The visitor's local time |

## Example: a moderation interceptor from Keitaro

The Keitaro stream: 17 filters joined with OR — User Agent, Countries (Netherlands, Japan, Unknown), Device type (Desktop), OS (OS X, Ubuntu, Fedora…), Browsers (OkHttp, Headless Chrome…), Browser versions, IP, Proxy, Referrer, sub_id_1–3, Ad Campaign ID, Creative ID, Bot.

In Orbitra it is one intercepting stream with **OR**:

![A moderation interceptor in Orbitra](images/guides/wp-01-intercept-stream.webp)

Building and checking it step by step: [White page for moderation](guide-white-page.md).

## How to check that everything moved over

Open **⚙ → Traffic Simulation** and run the visits that should get the white page (a desktop, `okhttp/4.9.2`, `sub_id_1={{age}}`, referrer `https://target.my.com/`) and one "real" visit (an iPhone with normal parameters) that should get the offer. The *Filter Matched* lines in the trace show which filter fired.

![The trace: which filter fired](images/guides/wp-09-sim-macro.webp)
