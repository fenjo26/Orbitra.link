# Administration

Everything opened from the ⚙ menu in the panel's top right corner.

## Users and access

**⚙ → Users**. Two tabs: **Users** (the accounts table, visible to admins) and **Profile** (your own account — for every user).

### Roles

There are two roles: **admin** (full access) and **user** (per-resource permissions). The account created at installation cannot be deleted, nor can the last remaining admin. Users have permission templates: media buyer, video editor / designer, developer, or custom permissions.

Permissions are granted per resource: campaigns, offers, landings, sources, affiliate networks, domains, logs, gallery, push. Levels are **Full**, **Read only** and **No access**. Campaigns, offers, landings and domains also have **Full + Selected** and **Read only + Selected**: the admin checks whole groups and/or individual items, and the user sees those plus whatever they create themselves — nothing else, in lists, by direct link or over the API. Groups are resolved live: an item added to a checked group appears for the user, one taken out disappears. Statistics, logs and conversions follow the campaign scope. Financial data can be hidden separately: costs, revenue, payouts.

A user limited to selected items cannot reshape what was shared with them: creating, renaming and deleting groups needs full access to the section, only an item's creator can move it to another group, and a campaign takes offers, landings and a domain only from the user's own scope. The **How access rights work** panel on the Users page explains the levels with examples.

Permissions are enforced on the server. Actions not assigned to any resource are admin-only (full list in [REST API](api.md#action-catalog)). Globally dangerous operations (clearing statistics, Keitaro import, conversion import, retro-remapping) are unavailable to users limited to selected campaigns.

PHP files in landings and offers can be added and changed only by an admin: they run on the server. Other users edit HTML, CSS, JS and images. When the install has non-admin users, landings and offers opened in a browser signed in to the panel run in a sandbox, so browser storage and cookies do not work there; to test an order form or a PWA, open the link in a private window.

Clearing **Active** signs the user out at once and stops their API keys. You cannot do this to your own account or to the last active admin.

### Profile

Login, email, interface language, time zone (about 250 zones with the current UTC offset), first day of the week, password change (requires the current password; minimum 8 characters).

**Two-factor authentication** — TOTP via an authenticator app. Codes are one-time.

### API keys

Created by an admin for a user: **read** — read-only, **write** — also management. The key is passed in the `Authorization: Bearer <key>` header or `X-Api-Key`. Used in [MCP](mcp.md), [REST API](api.md), receiving costs from Dolphin / Fbtool, and the Ads Manager extension.

### Sign-in

Failed-attempt limits: 5 per 5 minutes from one IP, and 20 per 15 minutes per account (reset after a successful sign-in). Session lifetime is `session_lifetime` (a day by default, from 5 minutes to 30 days; the `ORBITRA_SESSION_LIFETIME` environment variable takes priority over the setting).

## Settings

**⚙ → Settings**, tabs:

| Tab | What's there |
|---|---|
| **General** | Postback key, default currency, manual server IP, PHP landings permission (on by default) and their 1–9 s timeout |
| **Bots** | [Browser check](browser-check.md) mode (Off / Observe only / Soft / Strict), bot IPs and signatures, the global Bot ISP list, datacenter ranges, VPN ASN as a bot signal — see [Cloaking](cloaking.md#global-settings-settings--bots) |
| **Conversion types** | Custom statuses and what they mean, unmapped statuses — see [Postbacks](postbacks.md#conversion-types) |
| **Custom metrics** | Custom formulas for reports |
| **Automation** | Crons: postback queue, backorder |
| **System** | Statistics collection on/off, ignore prefetch, new version checks, log and archive retention periods, panel access by IP/subnets, admin panel path |
| **Privacy** | Scan protection: what to answer when a working link is hit directly without campaign parameters — a 302 to your URL, 404, or an empty page |

**Default currency** (General) is the currency every amount is shown in: the panel's tables and charts, the AI assistant and the Telegram bot with its digests print its sign (`$` for USD, `€`, `₽`, `₴`), and a change applies without a reload. Postback payouts and ad spend are converted into it when a rate is known (`core/CurrencyRates.php`). A partner revenue record keeps the currency it arrived in and shows that sign.

### Panel path

`/admin.php` is the first thing any scanner checks. In **System → Admin panel path** you can replace it with your own (`/my-panel`), after which `/admin.php` starts answering 404. This hides the login form but does not replace the password. If the path is forgotten:

```bash
php /var/www/orbitra/cli/admin_path.php          # print the current path
php /var/www/orbitra/cli/admin_path.php reset    # вернуть /admin.php
```

### Panel access by IP

A list of IPs and subnets (IPv4 and IPv6, one per line). Empty — the panel is available from anywhere. Filled — signing in to the panel and authorized `api.php` calls work only from those addresses. `X-Forwarded-For` headers are trusted by the tracker only from Cloudflare and private proxies. Careful: you can lock yourself out. To lift the restriction from the server:

```bash
sudo -u www-data php -r '$db = new PDO("sqlite:/var/www/orbitra/orbitra_db.sqlite"); $db->exec("UPDATE settings SET value = \x27\x27 WHERE key = \x27admin_ip_access\x27");'
```

### Retention periods

The "Log retention period" and "Archive resource retention period" fields only work when the cleanup cron is running. **The installer does not set it up** — add it manually:

```
0 3 * * * php /var/www/orbitra/cli/cleanup_cron.php >> /var/www/orbitra/var/logs/cleanup.log 2>&1
```

Deletion runs in batches so the database is not blocked.

## Personalization

**⚙ → Personalization** — logo, name, light or dark theme and palettes: Cobalt, Canary, Parchment, Indigo (in light and dark variants), Terminal, Aurora. The theme is applied before the first paint, so the dark theme is dark from the very first frame.

The interface language is in the profile: English, Русский, Українська, Español, Deutsch, Français, 中文, 한국어, Tiếng Việt, Português (Brasil), Türkçe.

## Geo databases

**⚙ → Geo Databases**. Without a geo database, country filters and country cloaking do not work (all visitors are `Unknown`); without an ASN database — the datacenter and ISP list layers.

| Database | Key | Provides |
|---|---|---|
| Sypex Geo City | not needed | Country, region, city. Installed by the installer |
| MaxMind GeoLite2 City / ASN | MaxMind license key | City, ASN and provider |
| IP2Location DB11 | IP2Location token | Geo, time zone |
| IP2Proxy PX12 | IP2Location token | VPN, proxy, TOR, residential, fraud score |

**Your own files.** The upload button also takes what you obtained yourself: a commercial IP2Location or MaxMind file (`.bin`, `.mmdb`), and files in Keitaro's format — a geo database, a bot list and a mobile-operator list. The format is recognised by content, so a file can be uploaded as it is: in a `.zip`, in a `.gz` or unpacked, under any name. An uploaded Keitaro geo file takes priority for country, region, city and provider; the bot list counts in the bot filter and the cloak; the operator list (like a commercial IP2Location BIN with carrier fields) turns on the *Mobile operator* and *Connection type* stream filters. Each such file has a *Remove* button, which switches the source off. Orbitra neither ships nor downloads these files: where they come from and whether you may use them is the responsibility of whoever uploads them.

Each Keitaro-format row also has a *URL* field with an **Install from link** button: the panel downloads the file on the server (so the browser upload limit does not apply — the geo zip is ~200 MB) and installs it by content. The field is pre-filled with a hint link from the project's own site; a URL you type is remembered for that database, and *Update from link* then re-downloads it in one click. *Remove* clears both the file and the remembered URL.

The databases are updated monthly by the `cli/geo_update.php` cron (tagged `# orbitra-geo`; MaxMind and IP2 — only if keys are saved). A panel update installs Sypex by itself when there are no databases at all. A banner on all tabs warns when there are no databases or only Sypex.

**⚙ → Geo profiles** — ready-made country sets for filters (EU, CIS, etc.) and custom ones.

## Update

**⚙ → Update** — checks for a new version on GitHub and updates with a button (`git pull` as the web user). The check is cached for an hour, for 10 minutes on error; disabled in **System → Notify about new versions**.

After an update the panel by itself:

- restores the postback queue cron if missing;
- downloads Sypex Geo when there are no geo databases;
- warns if the server runs PHP below 8.4 (how to update PHP — [Deployment](deployment.md#updating-php)).

Changes that need root (sudo rules, SSL helpers) cannot be done by the button — the panel shows a banner with the `cli/server_setup.sh` command ([Deployment](deployment.md#one-time-server-step-after-updating-160)).

If `exec` is disabled on the hosting, the page shows commands for manual updating via Git.

## Misc

| Menu item | What it does |
|---|---|
| **Archive** | Deleted campaigns, offers, landings, sources, affiliate networks: restore or erase forever |
| **Clear statistics** | Delete clicks, conversions or both — older than 30 / 60 / 90 days or all of them (admin only, asks for confirmation, irreversible). Clearing clicks also removes the hourly report totals of those hours, so they leave the reports too; conversions are deleted by their own date. **One campaign:** its clicks of the last hour / 24 hours / 7 days / all time together with their conversions and report totals — for wiping a test run through a live campaign; late conversions of older clicks stay. **Individual conversions:** tick specific conversions (newest first, filter by campaign, search by Click ID / TID / IP) and delete them; the click stays and its revenue is recalculated, every deletion goes to the audit log |
| **Migrations** | Database schema version, Keitaro import ([Keitaro Migration](keitaro-migration.md)) |
| **Status** | Disk, CPU, RAM, database size |
| **Logs** | Traffic, postbacks, S2S, system, audit ([Reports and logs](reports.md#logs)) |
| **Gallery** | Media library for PWA, landings and offers ([Content Gallery](content-gallery.md)) |
| **AI / MCP** | Connecting an AI assistant ([MCP](mcp.md)) |
| **Support and feedback** | Contacts and the partners block |

## Ads Manager extension

An extension for Chrome and Chromium-based antidetect browsers shows Orbitra metrics next to campaign, ad group and ad rows in Facebook Ads Manager (refreshing every 30 seconds), and on click — a three-day breakdown: daily history, landings and offers, Pixel / CAPI delivery accuracy.

1. **⚙ → Integrations → Chrome & Antidetect Extension** — download the archive and unpack it.
2. Load the folder as an unpacked extension (or a ZIP, where supported).
3. In the extension popup, paste the tracker URL and the highlighted read key Orbitra shows.

The extension only needs a read key. Safe hits are excluded the same way as in reports.
