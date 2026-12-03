# AI assistant in the panel

A chat built into Orbitra: ask in plain words — "how did Germany do this week?", "which offers spend without sales?", "add a stop-loss" — and the assistant reads your reports and, when you confirm, changes campaigns, streams, offers, rules and landing text tests. It works with **your own key** from the provider you choose; nothing goes through any Orbitra service.

## Step 1. Connect a provider (admin)

Click the round button in the bottom-right corner of any page. Without a key the chat opens on the setup step (only admins can set it up; other users see "ask your administrator").

1. **Provider** — OpenAI, Anthropic (Claude), Google Gemini, DeepSeek, GLM (Zhipu / z.ai, including the **GLM Coding Plan**), OpenRouter, Ollama (a model on your own server) or any OpenAI-compatible address.
2. **API key** — *Where to get a key* opens the provider's key page. The key is stored only in your tracker.
3. **Model** — *Load list* asks the provider for its chat models. Each provider starts on an economical model marked "recommended to start": enough for reports and everyday tasks, several times cheaper.
4. **Save and check** — one tiny test call; a wrong key or model is reported right away.

The same settings are in **Integrations → AI assistant**, together with **Before the assistant changes something**. Here it is connected to the GLM Coding Plan with the `glm-5.3-flash` model:

![The assistant connected to GLM Coding Plan](images/guides/ai-01-settings.webp)

The confirmation modes:

- *Ask me before every change* (the default, safer);
- *Ask only before deleting and bulk actions*.

## Step 2. Ask

The chat greets you with your own numbers — today's clicks, conversions and profit, the best and the losing campaign over 7 days — and offers ready requests. The greeting is built by the tracker itself and costs no tokens.

![The greeting with ready requests](images/guides/ai-02-greeting.webp)

Ask about numbers in plain words. The assistant pulls the reports and explains them:

![Today's summary by campaign](images/guides/ai-03-summary.webp)

![A week-on-week comparison for one country](images/guides/ai-04-report.webp)

It also knows which page you have open: with a campaign, landing or offer editor open, "this campaign" or "here" needs no name.

## Step 3. Changes wait for your OK

Anything that changes the tracker is shown as a card in plain words — what will be created or changed, old → new values — with **Run** and **Cancel**. Nothing happens until you press **Run**.

**The split of a campaign.** "Give Keto Slim 70% and Keto Max 30%" — the card shows the current shares and the new ones:

![Changing offer shares: 50% → 70% and 50% → 30%](images/guides/ai-05-split-confirm.webp)

![Done: the new split is on](images/guides/ai-06-split-done.webp)

**A landing page in one message.** "Make a landing page in German for the Keto Slim offer…" — the card lists the files the assistant is about to create, and **Preview HTML** shows the page right in the chat before anything is saved:

![A new landing waiting for confirmation, with a preview](images/guides/ai-07-landing-confirm.webp)

![Done: the landing is created](images/guides/ai-08-landing-done.webp)

The result is an ordinary local landing in **Landings**: edit it, attach it to a stream with the *Landing + Offer* schema, or ask the assistant to do that.

![The landing the assistant made, on a phone](images/guides/ai-08b-landing-page.webp)

**A stop-loss rule.** The card spells out the rule as the Rules tab would:

![A rule waiting for confirmation](images/guides/ai-09-rule-confirm.webp)

![Done: the rule is on](images/guides/ai-10-rule-done.webp)

When several actions wait together, each has a checkbox: untick one and the rest run. After a change, the page behind the chat reloads what it shows.

## What you can do with it

Ask in your own words — the phrasings below are examples, not commands. Anything that changes the tracker comes back as a card for **Run** / **Cancel** first.

### Summaries and reports
- "Give me today's summary" — clicks, conversions, spend, profit, the best and the worst campaign.
- "How did Germany do this week compared to last week?"
- "Which offers in campaign 12 spend without sales over 3 days?"
- "Break campaign 7 down by country and device for yesterday"
- "Which creatives burned the most money this week?"
- "Show the last 20 conversions of campaign 4" · "Are there clicks on campaign 9 in the last hour?"

### Campaigns and streams
- "Create a campaign 'DE Keto — FB' with source Facebook, offers Keto Slim and Keto Max 50/50"
- "Copy campaign 4 for Austria" · "Create 10 test campaigns for DE with source PropellerAds"
- "Add offer 'Keto Max — DE' to campaign 4 and give it 30%" — attach offers and landings to a campaign and set the split
- "Give stream 3 seventy percent of the traffic in campaign 12, the rest to stream 2"
- "Switch stream 2 off" · "Pause campaign 7 — and its ads too"
- "Set up a white-page interceptor in campaign 4: bots, desktop and `sub_id_1={{age}}` to offer 1"

### Offers, landings and texts
- "Create an offer 'Keto Slim — DE' with this link: …"
- "Make a landing page for a keto offer in German: headline, three benefits, a form button" — the assistant writes the HTML/CSS into a new local landing and shows a preview in the confirmation card
- "Copy landing 'GR casino' and translate it into Polish"
- "On landing 5 change the button text to 'Jetzt bestellen'"
- "Make 4 headline variants for landing 'GR casino' and start a test"
A landing or offer that an active campaign uses is never overwritten: the assistant makes a copy and works on it.

### Domains and integration
- "Add domain go.example.com and tell me when DNS points here" · "Issue the SSL certificate"
- "Move campaigns 4, 5 and 6 to domain go2.example.com"
- "Give me the KClient PHP code for campaign 4" — ready-to-paste integration snippets

### Automation and monitoring
- "Add a stop-loss: if campaign 7 spends $100 without conversions in 24 h — pause it" ([Campaign rules](guide-campaign-rules.md))
- "Which offers or domains are broken right now?" · "Check offer 9 again" ([Link checks](guide-link-checks.md))
- "Is the Telegram bot connected?" · "How is the server doing — disk, database size?"

### CRM (admins)
- "Any shaving in the CRM this week?" · "Show the evidence for lead 1543" · "Mark lead 1543 as approved"

## Safety and access

- The assistant acts **with the permissions of whoever is chatting**: a buyer limited to their own campaigns cannot reach anyone else's through it ([Team access](guide-team-access.md)). It uses a per-user key named "Orbitra AI assistant", created automatically.
- Chats are private to each user (the history button in the chat header).
- A landing or offer attached to an active campaign is never overwritten: the assistant makes a copy first.
- Everyday changes (stream shares, switching streams on and off, pausing a campaign) are written to the audit log.

The same tools are available to outside AI clients (Claude, Cursor…) through the [MCP connector](guide-mcp.md).

Reference: [AI assistant](ai-assistant.md).
