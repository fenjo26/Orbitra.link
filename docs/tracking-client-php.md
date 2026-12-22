# Tracking Client (PHP)

`kclient.php` puts the tracker inside your own PHP page. The page runs on your
hosting, on your domain; the tracker only tells it what to do with the visitor.

It is the server-side twin of `kclient.js`: same campaign, same streams, same
click, but nothing about the tracker is visible in the page source and no
JavaScript has to run for the click to be registered.

Download it from the campaign's **Tracking** tab (*Download kclient.php*) or
straight from your tracker:

```
https://your-tracker/kclient.php?download=1
```

Put it next to the `index.php` it will be required from.

---

## The snippet

The campaign editor generates this for you, with your tracker URL and the
campaign token already filled in. Paste it at the very top of `index.php`,
before the doctype and before any other output.

```php
<?php
require_once dirname(__FILE__) . '/kclient.php';
$client = new KClickClient('https://your-tracker', 'CAMPAIGN_TOKEN');
$client->sendAllParams();
// $client->debug();            // show errors while testing
// $client->execute();          // run, print the output, keep the page going
$client->executeAndBreak();     // stop the page if the tracker redirects or returns content
?>
```

That is the whole integration. There is no mode to pick: **what the visitor
gets — your local page, a redirect to the offer, or the white page — is decided
by the campaign's streams**, in the tracker, where you can change it after the
code is already live on the site.

The three commented lines are the variations, kept next to the code because
that is where you will want them:

| Line | What it does |
|---|---|
| `debug()` | Prints tracker errors instead of swallowing them. Testing only — take it out before traffic. |
| `execute()` | Runs the campaign and returns; your page keeps rendering underneath. Use it when the page itself is the landing and you only want the click logged. |
| `executeAndBreak()` | Runs the campaign and stops the page when the tracker answered with a redirect or with content of its own. This is the default, and the one that makes a redirect stream work with no further edits. |

`sendAllParams()` forwards the page's query string — UTM labels, sub IDs,
whatever your traffic source appended — to the tracker. Turn it off in the panel
only if you have a reason to keep those parameters out of the click.

---

## Code for secondary pages (optional)

A landing that has more than one page — a quiz step, a form page, a
"more info" page — must not register a second click when the visitor moves on.
Put this at the top of those pages instead of the main snippet:

```php
<?php
require_once dirname(__FILE__) . '/kclient.php';
$client = new KClickClient('https://your-tracker', 'CAMPAIGN_TOKEN');
$client->restoreFromQuery();
// $client->restoreFromSession();   // when internal links do not carry _subid
?>
```

`restoreFromQuery()` picks the click back up from the `_subid` parameter the
tracker appends to the URL it sends the visitor to — carry that parameter
forward in the links between your own pages. If your links are built by hand
and carry no `_subid`, use `restoreFromSession()` instead: it reads the click
out of the PHP session the entry page started.

Either way `$client` is now the same click as on the entry page, so
`getConversionUrl()` keeps pointing at the right visit. `getOffer()` works here
too as long as the entry page and this one share a PHP session — the offer is
read back from that session, and only when the session's click id is the same
one the URL named. On a page with no session to read (a different host, or
`disableSessions()`), `getOffer()` comes back `null` and you should carry the
offer link forward yourself.

## Backfix and exit pages (`exit=1`)

A custom backfix (the Back button sends the visitor to another page), an
exit-intent redirect or a second offer in the same funnel brings back a visitor
who is already counted. Add `exit=1` to that URL — the same parameter Keitaro
uses — and no new click is registered:

- **Campaign link on the tracker** (`https://your-tracker/alias?exit=1`) and
  `click.php?…&exit=1`: the visit is routed as usual (streams, landing, offer,
  `{subid}` macros), but it carries the visitor's original click from the
  tracker cookie and writes no clicks row.
- **A page with `kclient.php` or `kclient.js`** opened with `?exit=1`: the
  client restores the previous click (PHP session or the `orbitra_subid`
  cookie) instead of sending a new one — as if `restoreFromSession()` had been
  called.

A visitor the tracker does not know yet (no cookie, a cookie naming no real
click) is counted as a normal click: dropping it would leave a later
conversion with nothing to attach to.

**Which page the lead came from.** Add `sub_id_N` to the same URL —
`?exit=1&sub_id_10=backfix_lp2` — and the value is written onto the original
click, the same way a landing updates `sub_id_1..30` on the way to the offer.
The conversion can carry it too:

```php
<?php
$url = $client->getConversionUrl('lead', 0, array('sub_id_10' => 'backfix_lp2'));
?>
```

or, server to server, `…/postback?subid={subid}&status=lead&sub_id_10=backfix_lp2`.
A report grouped by `sub_id_10` then splits the conversions that came through
the backfix by page, while the traffic source keeps exactly one click per
visitor.

---

## How to link to the offer

`getOffer()` returns the offer URL the stream resolved for this click:

```php
<a href="<?= $client->getOffer() ?>">link</a>
```

`getOffer(42)` picks offer 42 of the stream instead of the one the tracker
chose — useful when one landing shows several offers and each button has to
lead somewhere specific. The array form `getOffer(array('offer_id' => 42))`
does the same thing. Either form *replaces* the `offer_id` already on the link
rather than adding a second one, so the URL never carries two.

If you would rather hold the URL and build the markup yourself:

```php
<?php
$offerLink = $client->getOffer();
// $offerLink = $client->getOffer(42);   // a specific offer of the stream
?>
```

Note that this is a *recipe*, not a mode: the snippet at the top of the page is
unchanged. `getOffer()` performs the click on first call if `execute()` has not
already, so a page that only ever calls `getOffer()` still tracks its visitor.

---

## Time on the page

`getOffer()` already tells the tracker how long the visitor took before pressing
the offer button. It says nothing about the visitor who read two lines and left
— and that one is usually the reason a landing is not converting. Echo this once
before `</body>` and every visit reports its time (and scroll depth), bounces
included:

```php
<?php echo $client->timerScript(); ?>
</body>
```

It returns an empty string when no click was registered, so it is safe to leave
in the template unconditionally. The numbers land in the **Time on LP** column
of the Logs and in the *Time on LP* / *LP bounce rate* / *LP scroll depth*
report metrics.

## Session recording

When the landing has session recording switched on and this click was sampled, `execute()` / `executeAndBreak()` print the recorder tag at the end of the page by themselves (the same way as the conversion popup). To place it yourself, echo it before `</body>`:

```php
<?php echo $client->replayScript(); ?>
</body>
```

It returns an empty string when the click is not recorded, and the automatic copy is skipped once you printed it. See [Session recordings and click heatmaps](session-recordings.md).

## Reporting a conversion

On the thank-you page, after the click has been restored:

```php
<?php
$url = $client->getConversionUrl('sale', 49.90);
if ($url) {
    // fire it server-side, or drop it into the page as a pixel
    file_get_contents($url);
}
?>
```

`getConversionUrl()` returns `null` when there is no click to attach the
conversion to — an unrestored secondary page, or a visitor who arrived
directly. Check before firing.

---

## Full API

| Method | Purpose |
|---|---|
| `sendAllParams()` | Forward the page's whole query string to the tracker |
| `params($queryString)` / `param($name, $value)` | Forward specific parameters |
| `keyword($keyword)` | Set the click's keyword |
| `sendUtmLabels()` | Forward only the UTM labels |
| `currentPageAsReferrer()` | Report this page as the referrer |
| `forceRedirectOffer()` | Make `execute()` redirect too, not only `executeAndBreak()` |
| `disableSessions()` | Do not start a PHP session |
| `debug()` | Print tracker errors |
| `restoreFromQuery()` / `restoreFromSession()` | Continue an existing click (`?exit=1` on the page URL does it automatically) |
| `execute()` / `executeAndBreak()` | Run the campaign |
| `getOffer($idOrOpts, $default)` | The stream's offer URL |
| `getContent()` / `getBody()` | Stream content, for "show as HTML" streams |
| `getSubid()` | The click id |
| `getHeaders()` | Response headers from the tracker |
| `getConversionUrl($status, $payout, $params)` | Conversion URL for this click; `$params` may carry `tid` and `sub_id_1..30`, written onto the click |
| `timerScript()` | Time-on-page and scroll-depth beacon |
| `popupScript()` | The conversion popup tag (printed automatically when the campaign has it on) |
| `replayScript()` | The session-recorder tag (printed automatically when this click is recorded) |
| `browserCheckScript()` | The browser-check collector tag (printed automatically when the [browser check](browser-check.md) is on) |

`isBot()` and `isUnique()` exist for Keitaro source compatibility and currently
return `null`: those verdicts are decided tracker-side on redirect visits and
the Click API does not expose them yet.

---

## Troubleshooting

**The page renders normally and no redirect happens.** The stream that matched
is not a redirect stream, or none matched. Check the campaign's streams and the
click in **Recent clicks** — the snippet is doing its job either way.

**Nothing appears in the tracker at all.** Add `$client->debug();` and reload.
The usual causes are a wrong campaign token, a tracker URL the hosting cannot
reach outbound, and output sent before the snippet (a stray blank line above
`<?php` is enough to break the redirect).

**A second click per visitor.** A secondary page is running the main snippet.
Give it the `restoreFromQuery()` snippet instead.

**Offer link empty.** The stream resolved no offer — an offer-less landing
stream, or a filter that sent the click elsewhere. `getOffer()` takes a second
argument used as the fallback: `getOffer(null, 'https://example.com')`.

---

See also: [Landing pages](landing-pages.md) · [Cloaking](cloaking.md) ·
[API](api.md)
