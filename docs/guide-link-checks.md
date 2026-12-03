# Link checks: know when an offer or a domain breaks

An offer switched off by the network, a tracker answering 404, a redirect that suddenly leads to a stub page, a dead domain — you usually learn about it from a sudden zero in the reports. **Link checks** open your offers and domains on a schedule and tell you first, in the panel and in Telegram.

## Step 1. Switch it on

**Integrations → Link Monitoring.** It is off by default: each check of an offer link is a click in the partner network's statistics, so an update never starts sending them on its own.

![Link checks settings](images/guides/lc-01-settings.webp)

- **Check offers and domains on a schedule** — the main switch; then **Check offers** and **Check domains**.
- **How often to check** — every 30–60 minutes is enough; more often means more clicks in the network's statistics.
- **User-Agent** — empty means a normal Chrome on Windows.
- **Pause an offer once it is confirmed broken** — optional: the offer is paused once; switching it back on is up to you.

Save. Under **Worker** the panel shows whether the background task runs; standard installs have it, otherwise the panel shows the cron line to add.

What gets checked:

- **Offers** — every external offer with a link, opened the way a visitor gets it (network parameters and macros filled in). The sub id is `orbitra-check`, so these clicks can be told apart in the partner's statistics.
- **Domains** — every tracking domain. A domain is up when its web server answers at all: a 404 on the root is a normal answer, a dead host is not.

## Step 2. Read the list

**Notifications → Link Monitoring.** It opens on **Needs attention**, so with nothing broken the list is empty — that is the good state.

![Two links need attention](images/guides/lc-02-needs-attention.webp)

| Status | Meaning |
|---|---|
| **Broken** | The site answers 4xx/5xx, does not answer, the domain does not resolve, the certificate is broken, a redirect loop |
| **Warning** | The link now leads to another domain than before, the site's protection (Cloudflare etc.) did not let the check in, HTTPS → HTTP, a very slow answer |
| **OK** | Answers 2xx and leads where expected |

One failed check is not a failure: the link is checked again two minutes later, and only the second failure marks it **Broken** and sends the alert.

Click a row to see why: **Where the link leads** — every redirect with its code and time — and the **History** of checks.

![The redirect chain and history of a link that now leads to a stub page](images/guides/lc-03-chain.webp)

**Expected domain.** For an offer, the domain it led to at its first good check is remembered. If it later leads elsewhere (the offer was replaced, traffic is sent to a stub), the status becomes **Warning**. Under **Check settings** you can list the allowed domains yourself.

## Step 3. Alerts

- The **top bar** shows how many links need attention (red when something does), and so does the dashboard strip.
- A broken offer or domain gets a red dot next to its name on the **Offers** and **Domains** pages.
- **Telegram** — the chats with "Link checks" switched on (Notifications → Telegram for the team) get a message when a link breaks and when it recovers.

![The indicator in the top bar](images/guides/lc-05-topbar.webp)

## Leave one link out

Every offer and domain in scope is checked. To leave one out, clear the **Check** checkbox at the start of its row. It stays in the list as *Not checked* (the **Switched off** filter); the same checkbox switches it back on.

![All links, with the Check checkbox on each row](images/guides/lc-04-all.webp)

## Geo-restricted offers: proxies

Without a proxy the check goes from the server's own address. An offer that only opens for its country will look broken from there. Add proxies under **Integrations → Link Monitoring → Proxies** (one per line: `socks5://user:pass@host:port`, `http://…` or `host:port:user:pass`), then either rotate through them for all links or pin a proxy to one link with the gear icon in its row. A link checked through a dead proxy is not reported as broken — the proxy is.

Reference: [Link checks](link-checks.md).
