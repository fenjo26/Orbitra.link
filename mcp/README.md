# Orbitra MCP Server

An [MCP](https://modelcontextprotocol.io) server that connects the **Orbitra Tracker** to
AI assistants like **Claude Desktop**. Once connected, you can analyse campaigns, read stats
and manage your tracker in plain language:

> "How did my campaigns do in the last 7 days?"
> "Create 10 campaigns for offer #4, one per GEO in US, CA, GB, DE, FR."
> "Add the domain track.example.com and point its root at campaign 12."

It talks to your Orbitra instance over HTTPS using a personal **API key** — nothing is stored
by the server, and read-only keys physically cannot make changes.

---

## 1. Requirements

- **Orbitra 0.9.5.0+** (API-key authentication was added in this version).
- **Node.js 18+** on the machine running your AI assistant (Claude Desktop, etc.).

## 2. Get an API key

In the Orbitra UI: **Users → your user → API Keys → Generate key**.

- Choose **Read** for analytics only, or **Write** to also let the assistant create/edit/delete.
- Copy the key (shown once).
- Or choose **Key with tool limits** and tick the tools the assistant may call. Such a key
  sees only those tools in `tools/list` (anything else answers `Unknown tool`), and it works
  **only through the remote endpoint `mcp.php`** — not with this local Node server and not as a
  REST API key, since only `mcp.php` knows which API calls a tool makes. Connect it as
  `https://your-tracker/mcp.php?k=KEY` (Claude connector, or
  `claude mcp add --transport http orbitra "https://your-tracker/mcp.php?k=KEY"`).

## 3. Install

From your Orbitra install directory:

```bash
cd mcp
npm install
```

(`npm install` is needed once, and again after an update that changes dependencies.)

Quick self-test — boots the server and lists all tools (no live Orbitra needed):

```bash
npm run smoke
```

Test against your live instance:

```bash
ORBITRA_URL=https://tracker.example.com ORBITRA_API_KEY=yourkey npm run smoke -- --ping
```

## 4. Connect to Claude Desktop

Edit Claude Desktop's config file:

- **macOS:** `~/Library/Application Support/Claude/claude_desktop_config.json`
- **Windows:** `%APPDATA%\Claude\claude_desktop_config.json`

> ⚠️ **This is not the "Add custom connector" dialog.** Claude's Connectors section only accepts remote MCP servers over HTTPS and authenticates them with OAuth, which is why it has no field for an API key. This server speaks stdio: it runs locally next to the assistant and is declared in the config file below. A tracker URL pasted into the connector dialog will never work.

You can open the file from the app: **Settings → Developer → Edit Config**.

Add an `orbitra` server (use the absolute path to `mcp/src/index.js`):

```json
{
  "mcpServers": {
    "orbitra": {
      "command": "/usr/local/bin/node",
      "args": ["/absolute/path/to/Orbitra/mcp/src/index.js"],
      "env": {
        "ORBITRA_URL": "https://tracker.example.com",
        "ORBITRA_API_KEY": "your-api-key"
      }
    }
  }
}
```

Quit Claude Desktop completely (⌘Q on macOS) and reopen it — the config is only read at startup, so closing the window is not enough. You should see the Orbitra tools appear.

**If the server does not show up:**

- **Node path.** `command` needs an absolute path: the app is not launched from your shell, so a Node installed via nvm or Homebrew is not on its `PATH` and the server fails to start silently. Find it with `which node` (macOS/Linux) or `where node` (Windows).
- **Dependencies missing.** `cd mcp && npm install`.
- **Wrong key or URL.** Check them on their own: `ORBITRA_URL=... ORBITRA_API_KEY=... npm run smoke -- --ping`.
- **`403 API key is read-only`** on create or update — that needs a Write key; a Read key only returns analytics.

> The same config works for any MCP-compatible client — just point it at
> `node /absolute/path/to/mcp/src/index.js` with the two env vars.

## 5. Available tools

**Read**

| Tool | Purpose |
|---|---|
| `orbitra_ping` | Check connectivity + system status |
| `orbitra_get_metrics` | Clicks / conversions / revenue / profit for a period |
| `orbitra_get_chart` | Time-series data for trends |
| `orbitra_list_campaigns` | Compact campaign list (id, name, alias, domain, link), paged, filterable by id range / domain |
| `orbitra_campaigns_stats` | Campaigns with full stats (~130 fields each — heavy on big accounts) |
| `orbitra_get_campaign` | One campaign incl. streams & postbacks |
| `orbitra_campaign_report` | Detailed campaign breakdown |
| `orbitra_list_offers` / `orbitra_get_offer` / `orbitra_all_offers` | Offers |
| `orbitra_list_domains` | Compact list of tracking domains: status, cached DNS/SSL, Cloudflare proxy, active campaigns |
| `orbitra_ssl_environment` | Whether the server can issue certificates (certbot, sudo rule, ACME dir) + the detected server IP — first stop when domains sit in `waiting_dns` (admin key) |
| `orbitra_get_integration_code` | Ready-to-paste integration code for a campaign (KClient, pixels, widgets, ad snippets) from the SAME generator the panel uses — domain, token and id already substituted |
| `orbitra_list_app_configs` | App Configs: named JSON payloads served publicly by key |
| `orbitra_telegram_status` | Telegram bot state (webhook/polling, last error) |
| `orbitra_integrations_status` | What is connected: Cloudflare, Telegram, traffic sources (FB/TikTok/Google Ads) |
| `orbitra_list_traffic_sources` | Traffic sources |
| `orbitra_list_pixel_profiles` | Pixel Vault: saved pixels, their masked proxy and the campaigns they are attached to |
| `orbitra_list_landings` | Landing pages |
| `orbitra_list_affiliate_networks` | Affiliate/CPA networks |
| `orbitra_list_conversions` | Conversion log (filter/paginate) |
| `orbitra_recent_clicks` | Recent raw clicks |
| `orbitra_system_status` | Server resources / DB info |

**Manage** (require a **write** key)

| Tool | Purpose |
|---|---|
| `orbitra_create_campaign` | New campaign (name + alias, optional streams) |
| `orbitra_update_campaign` | Update a campaign; streams preserved unless replaced |
| `orbitra_bulk_create_campaigns` | Create many campaigns at once |
| `orbitra_bulk_set_campaign_domain` | Move many campaigns to other domains in one call; only the domain changes |
| `orbitra_delete_campaign` / `orbitra_copy_campaign` | Archive / duplicate |
| `orbitra_create_offer` / `orbitra_update_offer` / `orbitra_delete_offer` | Offers |
| `orbitra_create_domain` / `orbitra_delete_domain` / `orbitra_check_domain_dns` | Domains |
| `orbitra_reissue_ssl` / `orbitra_run_ssl_worker` | Issue Let's Encrypt certificates: one domain now (synchronous, slow) / work the pending queue (up to 5 per call). Admin key |
| `orbitra_save_app_config` | Create / update an App Config (mints a config_key on create) |
| `orbitra_save_pixel_profile` / `orbitra_attach_pixel_profile` / `orbitra_test_pixel_profile` | Pixel Vault: save a pixel and its proxy, attach it to a campaign, send a test event through that proxy. Admin key |
| `orbitra_create_traffic_source` / `orbitra_list_traffic_source_templates` | Sources |
| `orbitra_create_landing` | Landing entries |

**Advanced**

| Tool | Purpose |
|---|---|
| `orbitra_api_request` | Call any `api.php` action directly (escape hatch) |

## 6. Security notes

- Treat the API key like a password. Prefer a **read** key unless you need management.
- The server only sends the key as `Authorization: Bearer` / `X-Api-Key` to *your* Orbitra URL.
- Write actions map to normal Orbitra API calls and are subject to the same rules/logging.
- On `mcp.php`, every call that can change data (including `orbitra_api_request` with POST) is
  written to `mcp_write_log` **before** it runs; if that row cannot be written the call is not
  made. Rows end as `ok` or `error`; argument values named like passwords/tokens/keys are masked.
  The latest entries show in the API keys dialog.
- `mcp.php` allows each key 120 tool calls a minute; over that, the call returns an error the
  model can read and wait out. Keys do not share the budget.
- `tools/list` on `mcp.php` lists only the tools the key may call: a read key does not see write
  tools. Tools carry `readOnlyHint` / `destructiveHint` annotations.
- `ORBITRA_INSECURE=1` disables TLS verification — use only for local development.

## Troubleshooting

- **"non-JSON response"** → wrong `ORBITRA_URL`, or it redirected to a login page. Point the URL at the folder containing `api.php`.
- **"Invalid API key"** → key was revoked or copied incorrectly.
- **"read-only (write permission required)"** → generate a **write** key for management tools.
