# Orbitra Documentation

Orbitra is a self-hosted traffic and conversion tracker: campaigns and streams, cloaking, landing pages and PWA, postbacks, cost import, reports. It runs on a single inexpensive VPS (PHP + SQLite + Nginx) and is Keitaro-compatible via Click API, campaign tokens, and templates.

This documentation is current for **v2.5.9**. For what changed in each version, see the [CHANGELOG](../CHANGELOG.md).

```bash
wget -O orbitra-install.sh https://raw.githubusercontent.com/fenjo26/Orbitra.link/main/install.sh && bash orbitra-install.sh
```

## Beginner guides (step by step, with screenshots)

New to Orbitra? Start with **[Beginner's guide: start here](guide-start-here.md)**.

- [Your first campaign, step by step](guide-first-campaign.md) — domain, network, offer, source, campaign, test link, postback
- [Connecting a domain](guide-domains.md) · [Offers and affiliate networks](guide-offers-networks.md)
- [Postbacks: what to tell your affiliate manager](guide-postbacks.md)
- [Streams: how traffic is distributed](guide-streams.md) · [Stream filters](guide-filters.md) · [White page for moderation](guide-white-page.md) · [Keitaro filters in Orbitra](guide-keitaro-filters.md)
- [Cloaking for beginners](guide-cloaking.md) · [Landing pages](guide-landings.md)
- [PWA apps](guide-pwa.md) · [Push notifications to PWA users](guide-push.md)
- [Content Gallery](guide-gallery.md) · [Creatives and creative testing](guide-creatives.md)
- [Metrics cheat sheet](guide-metrics.md) · [Glossary of abbreviations](glossary.md)
- [LeadForge: landings with an order form](guide-leadforge.md) · [CRM and anti-shaving](guide-crm.md)
- [Analytics: reports and comparison](guide-analytics.md) · [Campaign rules](guide-campaign-rules.md) · [Change log](guide-change-log.md) · [Link checks](guide-link-checks.md)
- [Team access: users and permissions](guide-team-access.md)
- [Geo databases](guide-geo-databases.md) · [AI assistant in the panel](guide-ai-assistant.md) · [AI assistant (MCP)](guide-mcp.md)
- 🇷🇺 [Все гайды на русском](ru/guide-start-here.md)

## Getting started

- [Quick start: your first campaign](getting-started.md)
- [Installation and updates](deployment.md)
- [Migrating from Keitaro](keitaro-migration.md)
- [Feature overview](features.md)

## Traffic

- [Campaigns and streams](campaigns.md) — filters, schemas, rotation, test links
- [Cloaking](cloaking.md) · [How the cloaker works](cloak-how-it-works.md) (EN)
- [Browser check](browser-check.md) — bots, VMs and emulators caught by contradictions in the browser
- [Landing pages](landing-pages.md) (EN) — landing types, `{offer}`, macros, the JS adapter, LeadForge
- [Tracking Client (PHP)](tracking-client-php.md) (EN) — `kclient.php`
- [PWA landing pages and Web Push](pwa-push.md) · [PWA Funnel](pwa-funnel.md) (EN)
- [Content gallery](content-gallery.md)
- [Session recordings and click heatmaps](session-recordings.md) — replays of real visits, click and scroll maps, storage limits

## Conversions and money

- [Postbacks and conversions](postbacks.md) — incoming postbacks, statuses, S2S to the source
- [Costs](costs.md) — Facebook, TikTok, Google Ads, the revenue aggregator
- [Facebook / Meta](facebook.md) (EN) — cost import and Conversions API
- [Dolphin / Fbtool](dolphin-fbtool.md) — receiving costs via the Keitaro Admin API
- [Traffic sources and affiliate networks](sources-and-networks.md)
- [Affiliate network offer parameters](affiliate-network-parameters.md) (EN)

## Analytics

- [Reports, logs, and metrics](reports.md)
- [Session recordings and click heatmaps](session-recordings.md)

## Infrastructure

- [Domains and SSL](domains.md)
- [Cloudflare](cloudflare.md) · [Cloudflare Full Strict SSL](CLOUDFLARE_FULL_STRICT_SSL.md) (EN)

## Management and integrations

- [Administration](administration.md) — users, permissions, settings, geo databases, updates
- [Telegram bot](telegram.md)
- [MCP: an AI assistant in the tracker](mcp.md)
- [REST API](api.md) — authorization and the catalog of all actions

## For developers

- [Architecture](architecture.md) — internals, crons, the database, development, releasing a version
- [LeadForge subid validation](leadforge-subid-validation.md)
- [Archive of outdated documents](archive/README.md)

## Support

Questions and bugs — [GitHub Issues](https://github.com/fenjo26/Orbitra.link/issues). In the panel: **⚙ → Support and feedback**.
