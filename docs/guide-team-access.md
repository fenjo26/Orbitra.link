# Team access: users and permissions

When media buyers, a designer or a developer work in the same tracker, each one should see only what is theirs. In Orbitra that is done per user, under **⚙ → Users**.

## Two roles

- **Admin** — sees and changes everything; permissions do not apply.
- **User** — gets only what is granted in **Permissions** (the shield icon in the user's row).

The account created at installation and the last remaining admin cannot be deleted.

![The users list](images/guides/tm-01-users.webp)

## Step 1. Create the user

**Create** → login, password, interface language, role **User**. A **role template** fills the permissions in one click:

| Template | What it gives |
|---|---|
| **Media Buyer** | Campaigns, offers, landings, sources, networks in full; domains and logs read-only; finance visible |
| **Creative Designer** | Landings and the content gallery in full; the rest closed, finance hidden |
| **Developer** | Landings, pushes and logs in full; the rest read-only, finance hidden |
| **Custom permissions** | Whatever you set by hand |

A template is a starting point: after it, change any section yourself.

## Step 2. Set the access level of each section

The shield icon opens **Permissions**. Every section (campaigns, offers, landings, sources, networks, domains, logs, gallery, push) has a level:

| Level | Meaning |
|---|---|
| **Full** | Sees and changes everything in the section |
| **Read only** | Sees everything, changes nothing |
| **Full + Selected** | Only the checked groups and items, plus whatever the user creates; can change them |
| **Read only + Selected** | Only the checked groups and items, view only |
| **No access** | The section is hidden |

The "+ Selected" levels exist for campaigns, offers, landings and domains. That is how a buyer gets only their own campaigns.

![Permissions: Anna sees the "Team Anna" campaign group and two offers](images/guides/tm-02-permissions.webp)

**Groups are live.** Grant a group and the user sees everything in it now and everything added to it later; take an item out of the group and it disappears for the user. So the easiest setup is one campaign group per buyer (Campaigns → **Groups**), and access to that group.

## Step 3. Hide the money if needed

At the bottom of the window, **Financial data**: show costs (Cost, CPC, CPA), revenue (Revenue, Profit, ROI) and offer payouts. A hidden figure is not sent to the browser at all — it is not just blanked on screen.

![Logs, domains and financial data](images/guides/tm-03-permissions-finance.webp)

Save. The change applies at once, even to a user who is signed in.

## What the user sees

Anna, limited to the *Team Anna* group, sees two campaigns out of five. The dashboard, reports, logs and conversions count only those two:

![The campaign list as Anna sees it](images/guides/tm-04-anna-view.webp)

A user with "+ Selected" also **cannot**:

- create, rename or delete groups (that needs full access to the section);
- move an item into another group (only its creator can);
- add to their campaign an offer, landing or domain outside their own scope;
- clear statistics, import from Keitaro or import conversions.

## Good to know

- **API keys** (the key icon) — per user, *read* or *write*. A key acts with its owner's permissions: the [MCP connector](mcp.md) and the [AI assistant](guide-ai-assistant.md) see exactly what the user sees.
- **Two-factor sign-in** — each user turns it on in **Profile**.
- **Someone left the team** — delete the account: they are signed out on the next request, and their API keys stop working.
- **How access rights work** on the Users page explains the same thing in the panel.

Reference: [Administration → Users and access](administration.md#users-and-access).
