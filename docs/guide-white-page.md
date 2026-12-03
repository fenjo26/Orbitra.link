# White page for moderation, step by step

The goal: moderators, bots and an ad network's checkers see a **white page** (a safe page), while real people see the **offer**. In Orbitra that is two streams in one campaign. Below: how to build it, how to check it, and what to do when "it does not work".

## How the tracker picks a stream

On every visit the tracker walks the streams from the top:

1. **Intercepting** streams first. The first one whose filters fit takes the visit.
2. If no intercepting stream fits, the **regular** streams.
3. If none of those fits either, the **fallback** stream, if there is one. Without it the visitor gets an error.

That is the whole scheme: an intercepting stream whose filters describe "looks like a moderator" → white page; a regular stream with no filters → offer. Whoever the interceptor does not take goes to the offer.

## Step 1. The "White page" stream (intercepting)

Press **Create Stream → Intercepting**.

![The Create Stream menu](images/guides/wp-03-create-stream-menu.webp)

A new intercepting stream starts with **OR** already selected (since 2.2.10), and a stream made through the API, MCP or the assistant gets OR too when the call does not say which logic to use. In its schema pick the white page offer.

![A new intercepting stream: OR is already on](images/guides/wp-04-new-intercept-or.webp)

## Step 2. Filters: all "Allow", logic OR

This is where things usually go wrong, so in detail.

**Filter mode:**

| Mode | What it means | When the interceptor needs it |
|---|---|---|
| **Allow** (green ✓) | Visits that **match** the filter enter the stream | Almost always. "Bot — Allow" = bots go to the white page |
| **Deny** (red ✗) | Everyone **except** the matching visits enters the stream | Rarely. "Bot — Deny" = everyone **but** bots goes to the white page: the exact opposite |

**AND / OR logic** (the switch next to the word *Filters*):

| Logic | What it means | Example "Desktop + Bot" |
|---|---|---|
| **AND** | A visit must match **every** filter at once | Only desktop bots see the white page. An ordinary desktop and a mobile bot go to the offer |
| **OR** | **One** match is enough | Any desktop **and** any bot see the white page |

A moderation interceptor needs **OR**. Under OR every new filter only **adds** visits to send to the white page and cannot break anything, so there is no need to test filters one by one.

![The Bot filter in Allow mode](images/guides/wp-05-bot-allow.webp)

A typical set (the **+ Add filter** button, all in Allow mode):

| Filter | Values | Catches |
|---|---|---|
| **Device** | desktop | Everyone on a computer (when your traffic is mobile only) |
| **Bot** | Balanced (recommended) | Crawlers, tools, datacenters, proxies and VPNs, by several signs |
| **URL Parameter** | `sub_id_1` = `{{age}}` | A moderator who opened the link without macros filled in (see below) |
| **Referrer** | `target.my.com`, `*spamgt*`, `moder.odkl.ru` | Visits from ad cabinets and moderation services. `*` is any characters |
| **User-Agent** | `okhttp`, `HeadlessChrome`, `Opera Mini`, `@empty` | Scripts and headless browsers. Plain text means "contains", `@empty` is an empty UA |
| **Operating System** | macOS, Linux, Unknown | Mac and Linux computers, undetected systems |
| **IP Address** | Your list, ranges like `1.2.3.0/24` | Known moderator addresses |
| **Country** | NL, JP | Countries checks come from |

**How the macro filter works.** The ad link carries `sub_id_1={{age}}`. On a real click the network fills in a value (`sub_id_1=34`). A moderator often opens the bare link, and the tracker receives a literal `{{age}}`. The *URL Parameter* filter `sub_id_1` = `{{age}}` catches exactly that.

![The URL Parameter filter](images/guides/wp-06-param-macro.webp)

The finished stream:

![The finished White page stream](images/guides/wp-01-intercept-stream.webp)

## Step 3. The "Offer" stream (regular)

**Create Stream → Regular**, the offer in the schema, **no filters**. Everything the interceptor did not take ends up here.

![A regular stream with the offer](images/guides/wp-02-main-stream.webp)

If the regular stream does need filters (say, "Country RU"), add a **fallback** stream at the bottom. Otherwise a visitor who fits no stream gets an error.

Save the campaign.

## Step 4. Check it in Traffic Simulation

Testing from a real phone and computer is slow, and a moderator's User-Agent or referrer cannot be reproduced at all. That is what **⚙ → Traffic Simulation** is for: you describe a visit, the tracker shows which stream it lands in and which filter fired. No clicks are recorded.

![The simulation form](images/guides/wp-07-sim-form.webp)

Fields: campaign, IP, **User-Agent** (paste any string, e.g. `okhttp/4.9.2`), country (two-letter code), device type, browser languages, **URL parameters** (as in the link: `sub_id_1={{age}}`) and **Referer**.

Run at least these visits:

**Desktop** → white page:

![A desktop lands on the white page](images/guides/wp-08-sim-desktop.webp)

**A phone with an unreplaced macro** (`sub_id_1={{age}}&sub_id_2={{gender}}`) → white page. The *Filter Matched* lines show which filter fired:

![The macro is caught by URL Parameter](images/guides/wp-09-sim-macro.webp)

**A script** (User-Agent `okhttp/4.9.2`, device Mobile) → white page:

![okhttp is caught by User-Agent and Bot](images/guides/wp-10-sim-useragent.webp)

**A visit from an ad cabinet** (referrer `https://target.my.com/moderation`) → white page:

![A moderation referrer](images/guides/wp-11-sim-referer.webp)

**A real person** (iPhone, normal values `sub_id_1=34&sub_id_2=f`, no referrer) → offer. No filter matched here, and that is right:

![A real visitor lands on the offer](images/guides/wp-12-sim-real-visitor.webp)

To check on a real device, use the campaign's test link with `&_dbg=1` (**General → Test link**): the same trace, and no click is recorded. See [Campaigns and streams](campaigns.md#test-link).

## Common questions

**"I set the Desktop filter: the computer gets the white page, the phone gets an error."**
The filters work: the phone did not fit the interceptor and went on to the regular stream, and the problem is there. Check that the regular stream is on, has a working offer, and has no filters that keep phones out. If it needs filters, add a fallback stream.

**"With Bot on Allow the interceptor stopped working; with Deny it works."**
The stream is on **AND**. "Desktop AND Bot" sends only desktop bots to the white page; you are on a computer but not a bot, so you see the offer. "Desktop AND NOT bot" looks like it works, but bots and moderators now go **to the offer**. Correct: both filters on Allow, logic **OR**.

![The mistake: Desktop and Bot under AND](images/guides/wp-13-and-mistake-filters.webp)

![Trace: an ordinary desktop is not a bot, so AND keeps it out](images/guides/wp-14-and-mistake-trace.webp)

**"If I set Bot to Deny, did I turn it off?"**
No. Deny is not "off", it is "let everyone into the stream except bots". To remove a filter, press ✗ on its row.

**"I added one more filter and everything stopped working."**
Almost always the logic is AND. Under OR a new filter cannot "break" the interceptor; it only adds visits to send to the white page.

**"How do I test a User-Agent or a referrer I have no device for?"**
In Traffic Simulation: paste the User-Agent string or the referrer address into its field and run the test.

**"The Country filter catches nothing."**
Without a geo database the country is not resolved. Install one in **⚙ → Geo Databases** ([Geo databases](guide-geo-databases.md)).

**"In Keitaro I had filters that are not here (Proxy, Browser version, Ubuntu…)."**
Each has a replacement — see [Keitaro filters in Orbitra](guide-keitaro-filters.md).

Reference for every filter: [Filters](guide-filters.md).
