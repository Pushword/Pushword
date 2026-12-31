---
title: 'Newsletter, segments and mailing automation for Pushword CMS'
h1: Newsletter
publishedAt: '2026-07-27 10:00'
toc: true
---

Collect contacts, record their consent, broadcast to segments, drip sequences and
mail your readers when you publish — without a CRM, a worker or a third-party ESP.

- **Audience** — a mailing list and the scope of consent. One per brand.
- **Contact** — a person in one audience: tags, free-form custom properties, and
  when and where they opted in.
- **Campaign** — one broadcast, to the whole audience or to a segment.
- **Automation** — a sequence of mails started by a *trigger source*: a contact
  coming to match a rule, a page being published, or a source your bundle
  registers.

At runtime the only moving part is `pw:newsletter:tick`, run from cron.

## Getting started

Create an audience in **Newsletter → Audiences**: a slug, the host its public
links belong to, a sender identity, the interests the public form may attach and,
optionally, an analytics source. Then drop the form into a page:

```twig
{{ newsletter_form('altimood') }}
{{ newsletter_form('altimood', ['AmTrek']) }}
{{ newsletter_form(['altimood', 'altimood-promos']) }}
{{ newsletter_form('altimood', [], 'footer') }}
```

The form asks for a name and an email. Given several audiences it stays one form,
and one submission opens one subscription per list, each with its own
confirmation mail where the list requires one. An unknown slug fails the whole
submission.

The call renders a placeholder; the form is fetched from the live host when the
page loads, so nothing per-visitor (above all the CSRF token) is baked into a
statically generated page. `@pushword/js-helper` does both steps: `liveBlock()`
swaps the placeholder for the form fetched from its `data-live` URL, then binds
the returned `.live-form`, posts it in the background and replaces it with the
response. A refusal keeps the form and shows its message below the button
([when a submission fails](/extension/conversation#when-a-submission-fails)).
**Without js-helper, no form appears.**

The third argument names where the form sits and is stored on the contact as the
opt-in source. It defaults to the slug of the page the form was rendered on, so
name two forms on one page apart.

`newsletter_form_url()` takes the same arguments and returns the URL alone, for a
front end that fetches the form itself — typically a modal that loads it when
opened rather than on every page view. It returns null when no slug matches an
audience (where `newsletter_form()` renders an empty string).

```twig
{{ newsletter_form_url('altimood', [], 'footer') }}
```

Finally, add the tick to the server's crontab:

```shell
* * * * * cd /path/to/app && php bin/console pw:newsletter:tick
```

## Mail transport and subscription quotas

Set the SMTP timeout in the transport DSN, for example `?timeout=10` on an SMTP
DSN with no existing query string. Symfony applies the timeout to the connection,
reads and writes.

To match a provider quota, replace the single `mailer.dsn` setting with a named
transport and a Symfony rate limiter. Use the provider's quota and the same
store across workers:

```yaml
mailer:
    transports:
        default:
            dsn: '%env(MAILER_DSN)%'
            rate_limiter: outgoing_email
rate_limiter:
    outgoing_email:
        policy: fixed_window
        limit: 500
        interval: '1 hour'
```

A saturated transport leaves campaign recipients pending for a later tick. Drip
steps retry from the transport's next available time. Confirmation emails use
the transport directly, so a public subscription returns 429 with `Retry-After`
if either the network quota or the transport's quota is exhausted.

For multi-node deployments, share the `cache.rate_limiter` and `cache.app` pools
and the lock store across nodes. A single-node deployment with file-based locking
can use the `flock+remove://` DSN to remove lock files when released.

## Styling

The form and the alert replacing it use plain Tailwind utilities, the same as
the conversation form. js-helper's `app.css` (built by the default
`vite.config.js`) already scans them; if you build your stylesheet from your own
entry point, read *Tailwind content sources* in [managing assets](/manage-assets).

Each element's classes are a `pwNewsletter*Class` default. Redefine one as a
**Twig global** to restyle that element without forking the template:

```yaml
# config/packages/twig.yaml
twig:
    globals:
        pwNewsletterInputClass: 'w-full rounded-md border border-gray-300 px-3 py-2'
        pwNewsletterSubmitClass: 'rounded-md bg-brand-600 px-4 py-2 text-white'
```

`pwNewsletterFormClass`, `pwNewsletterLabelClass`, `pwNewsletterInputClass`,
`pwNewsletterEmailInputClass`, `pwNewsletterSubmitClass`, and for the response
fragment `pwNewsletterAlertClass` plus `pwNewsletterAlertSuccessClass` /
`pwNewsletterAlertErrorClass`.

Arbitrary variants such as `[&>p]:mt-0` work in these globals. Tailwind only emits
classes it scans: add `twig.yaml` to your CSS `@source` list if it contains your
overrides.

For structural changes, override `/newsletter/form.html.twig` and
`/newsletter/alert.html.twig` in the site's views.

The confirmation and opt-out pages render on the live host even when the site is
a static build, so `/newsletter/layout.html.twig` uses none of the site's assets
and carries a small inline stylesheet. Override that layout to brand them.

## CSRF

On by default, including for a statically generated site posting to another
domain. The form endpoint issues a token and the subscribe endpoint answers `403`
to a post without one. Nothing to wire: the placeholder fetches the form, the
form carries its token, js-helper posts it.

The token is signed with the app secret and carries its own expiry instead of
pointing at a session. A session cookie would be a third-party cookie for a
static site on another domain — dropped by Safari, partitioned elsewhere — and
every subscription would fail with `403`.

The endpoint is anonymous and cross-origin by design, so there is no ambient
authority to protect: a forged post obtains nothing a direct `curl` would not.
The token only proves that a form was fetched first, which a script spraying the
endpoint has not done. The honeypot, the rate limits and, above all, double
opt-in — an unrequested subscription stays inert until the address owner clicks —
cover the rest.

Turn it off only for a front end that posts without ever fetching a form:

```yaml
pushword:
    apps:
        - hosts: ['example.com']
          newsletter_csrf_protection: false
```

## Consent

The audience *is* the consent scope: subscribing to one says nothing about
another. A brand spread over seventeen locale hosts is one audience, so nobody is
mailed twice; ten client sites are ten audiences, and an opt-in never leaks
between them. The host that served the form is recorded on the contact as
provenance, not scope.

Double opt-in is a per-audience flag, on by default: the contact stays `pending`
until they click the confirmation mail. Turn it off to import a base that already
consented.

**A contact with no address skips it.** There is no mail to click, so a
phone-only contact is `subscribed` at once, whatever the audience asks. The
consent is that of whoever entered the number, and `source` records who
(`admin:<user>`, `import:…`, `api`). This does not grant SMS permission: sending
requires the separate [SMS consent fields](#sms-alternative-with-smsgate).

Every mail carries `List-Unsubscribe` with RFC 8058 one-click. The link in the
body is one click too: it opts out without asking to confirm — a link that makes
people work becomes a spam report.

**A click, not a fetch.** A `GET` opts out only when the browser sends
`Sec-Fetch-User: ?1`, which marks a user-driven navigation. A plain HTTP fetch or
a prefetch does not, so it lands on a confirmation page whose button sends the
same `POST` as RFC 8058. This stops link-following mail scanners and browser
prefetch, not a scanner driving a real browser (Chromium sends `?1` for a
scripted top-level navigation). Browsers without the header (Safari before 16.4)
cost their reader one extra click, never the wrong outcome.

**Undo is one click too.** The opt-out page carries a button that puts the
address back with no confirmation mail — the token reached that mailbox and no
other — while preserving the historical unsubscribe count. It does
not revive a bounced address, nor resume an automation the opt-out stopped.

Leaving one list leaves only that one. The page then offers the address's other
lists **on the same host**, to leave one by one or all at once; the host boundary
keeps one brand's link from revealing what another brand knows. An RFC 8058
`POST` shows that page to nobody; someone opening the link does see it.

All public links (confirm, unsubscribe) are built from the audience host's
`base_live_url`, so they work when the site is statically generated.

### Importing prospects

Create contacts without opting them in by posting `status: "prospect"` to
`POST /api/newsletter/contact`:

```json
{
  "audience": "news",
  "email": "prospect@example.tld",
  "name": "Robin",
  "status": "prospect",
  "source": "import:prospects",
  "tags": ["Trade show"]
}
```

No confirmation or other mail is sent, even when the audience requires double
opt-in. The contact has no confirmation date or opt-in event and is excluded
from campaigns, segments and automations. Phone-only prospects work the same way.
Filter them with `GET /api/newsletter/contact?audience=news&status=prospect`.

Repeating the import updates identity, tags and custom properties without
changing an existing subscription, opt-out, bounce, pending confirmation or its
consent evidence. A separate audience is unnecessary. To opt a prospect in later,
use the public subscription form, the admin opt-in action, or post the contact
again without `status` to follow the audience's double opt-in rule. Use
`status: "subscribed"` only when consent has already been collected.

### The consent ledger

A contact's dates describe the current state: `confirmedAt` keeps the first
confirmation, `unsubscribedAt` and `bouncedAt` the latest, and a new opt-in
clears those two. Article 7(1) GDPR asks for more: being able to *demonstrate*
that consent was given.

So every act that moves a subscription appends a row nobody edits or deletes —
**opted in**, **confirmed**, **unsubscribed**, **put back**, **bounced** — with
its date and provenance. The *Consent history* panel on the contact page lists
them oldest first.

Provenance belongs to that act: the page slug or the caller's `source` for an
opt-in, `link` for a token link in a mail, `admin:<user>` for an editor, `api`,
`mailbox` for an address a mail server refused. **Only consent-giving acts record
a host and an IP.** An editor confirming by hand records neither: the IP would be
the editor's.

A **merge** moves the absorbed row's history onto the survivor. **Deleting a
contact** deletes their ledger, which is what an erasure request means.
Subscriptions older than the ledger show an empty panel.

#### Splitting an audience in two

`ContactManager::splitFrom($contact, $target)` carries a live subscription onto a
second list — one brand's readers divided in two, a locale given its own
audience. State and ledger are treated differently:

| | carries | why |
|---|---|---|
| **State** — `confirmedAt`, `source`, `optinHost`, `optinIp`, `clickTrackingConsentAt` | the origin's, unchanged | the split divides a consent, it does not renew it |
| **Ledger** — one `split:<origin slug>` row | today's date, no host, no IP | nobody consented to anything today |

The target audience must already exist: its host, sender, double opt-in rule and
vocabulary are editorial decisions. Interests carry over only where the target
declares them; the new row gets its own token, so each list's unsubscribe link
governs its own list.

- **Idempotent.** A row already on the target is returned untouched, whatever
  its status, so a second pass never resubscribes someone who has left it.
- **Subscribed contacts only.** A pending contact has no consent to divide, and
  its copy could never be confirmed. Carry it over from a listener on its
  transition to `subscribed` instead.
- A contact who is not subscribed, or a target equal to the contact's own
  audience, throws `InvalidArgumentException` (a mistyped target would otherwise
  return the origin contact and read as a success).

A batch resolves its subscribed set up front, so someone who leaves mid-run
throws on their turn. Check `isSubscribed()` right before each call, catch per
contact and report how many were skipped.

### Mail with no way out

A service message — an order confirmation, a booking reminder, a password reset —
owes no unsubscribe link.

**Transactional** is a checkbox on the audience, the campaign and the automation.
It drops the unsubscribe link from the HTML and text footers and the
`List-Unsubscribe` headers together, so a mail cannot keep one and lose the
other. The postal address stays.

The three flags are ORed: the audience's flag covers everything it sends and
cannot be overridden; a campaign's or an automation's covers only itself. A
broadcast copies its automation's flag onto each campaign it schedules, and
**Send test** reflects it.

Recipients are unchanged — the audience's subscribed, mailable contacts. The flag
is a claim about the mail, not something that makes it true: promotional mail
without a way out is unlawful under GDPR and CAN-SPAM, and inboxes penalise bulk
mail without `List-Unsubscribe`, costing deliverability on everything else the
audience sends. Prefer a separate audience for service mail; only a transactional
audience may leave its postal address empty.

### Subscribed is not the same as mailable

A contact is keyed on an address **or** a phone number (a phone booking, a paper
form). Each field is optional and at least one is required; `phone` is stored as
digits with an optional leading `+` and is unique per audience, like the address.

- `subscribed` — they agreed to hear from the site.
- **mailable** — subscribed *and* holding an address.

Everything that sends email asks the second question. A contact without an address is
never an email recipient or enrolled in an email automation. Email reach excludes them: the audience page, the campaign preview and the API's audience payload
show `subscribed` and `mailable` side by side.

They are otherwise ordinary contacts — tagged, segmented, exported — and
filterable with `isSet` / `isNotSet` on `email` and `phone`:

```json
[{"field": "email", "op": "isNotSet"}]
```

**No country is inferred.** `+33 6 12 34 56 78` and `+33612345678` are one row;
`+33 (0)6…` is another, because reading `(0)` as a trunk prefix is a guess that
could merge two people. Normalise at import if needed.

**An identifier another row holds is refused, never moved.** Writing a number or
an address that another row of the audience already carries returns `409` from
the upsert, and a validation error from `PATCH` and the admin form, naming that
row. Joining the two decides which consent record and which unsubscribe token
survive, so it is an explicit merge (below), never a side effect.

**The public form stays email-only.** A number arrives over the API or through
the admin's *Opt in a contact*.

### Two rows, one person

The row holding the **address** survives a merge, whichever side asked for it:
the confirm and unsubscribe links already in inboxes are keyed on it, and its
consent record is the one to produce if the opt-in is questioned.

It keeps its id, token, status and consent dates, and gains:

- the number;
- the name and the language, **only where it had none**;
- the tags, added to its own;
- the custom properties it was missing;
- every campaign, enrollment and drip step either row was sent, and both
  [consent ledgers](#the-consent-ledger). Where both rows have a line for the
  same campaign or the same automation run, the kept row's line stays.

Only an addressed row and a phone-only row can be joined. **Two addresses are two
people**: that merge is refused, as is one where the kept row already holds a
different number. Delete one row, or write the identifier onto the row to keep.

In the admin, a save refused for a taken identifier offers the merge under the
form, naming both rows and which one stays. Over the API, `?merge=true` on the
upsert or on `PATCH` asks for it (`409` when it still cannot be done). `PATCH` may
then answer with **another id than the one in the path**: patching an address
onto a phone-only row leaves the person on the addressed row.

```bash
curl -X POST 'https://example.tld/api/newsletter/contact?merge=true' \
  -H 'Authorization: Bearer <token>' -H 'Content-Type: application/json' \
  -d '{"audience": "readers", "email": "reader@example.tld", "phone": "+33612345678"}'
```

A merge sends nothing and never reopens a confirmation.

### One contact row per list

A contact belongs to exactly one audience — `(audience, email)` is unique.
Somebody on three lists is three rows, each with its own tags, custom properties
and consent record.

In the admin, the **audience** select on a contact *moves* that subscription; it
does not add one. **Subscriptions**, at the bottom of the contact page, lists
every row for the same address, whatever its audience and status. In **Contacts**,
click a tag or enter its full, case-sensitive name in **Filters** to find matching contacts.
When editing a contact, search **Tags** to reuse a tag or type a new one.

Mailing the same address from two hosts separately therefore takes two audiences.
`optinHost` is provenance, never scope: an audience spanning several locale hosts
stays one list and one row.

### Opting somebody in by hand

**Newsletter → Contacts → Opt in a contact**: pick a list, give an address or a
phone number, and the audience's double opt-in rule applies — the confirmation
mail goes out as it would from the public form. A number alone subscribes at
once. Tick *they already consented* only for consent you can produce (a paper
form, a written reply): it skips the mail, like `status: subscribed` over the API.

The row records `source: admin:<user>`. There is no **New** button: a contact
written field by field would have no recorded opt-in.

From a contact, **Add to another list** opens the same page with the address
prefilled. **Confirm by hand**, **Unsubscribe** and **Put back on the list** run
the same code as the public links, so campaign counters and running automations
stay consistent.

## Segments

One expression language drives a campaign's audience, an automation's enrollment
rule and its stop condition — a list of conditions that must all hold:

```json
[
  {"field": "tag",                    "op": "has",       "value": "AmTrek"},
  {"field": "createdAt",              "op": "olderThan", "value": "7d"},
  {"field": "prop.lastBoughtProduct", "op": "=",         "value": "tmb"}
]
```

| field | operators |
|---|---|
| `tag` | `has`, `hasNot` |
| `createdAt`, `confirmedAt` | `olderThan`, `newerThan` — a duration like `90m`, `6h`, `7d`, `2w` |
| `prop.<key>` | `=`, `!=`, `isSet`, `isNotSet` |
| `locale` | `=`, `!=` |
| `email`, `phone` | `=`, `!=`, `isSet`, `isNotSet` |

An empty list means the whole audience.

**A rule that needs `OR` says so**, and every condition of that list then belongs
to the one operator:

```json
{"any": [
  {"field": "tag", "op": "has", "value": "AmTrek"},
  {"field": "tag", "op": "has", "value": "AmTrek-VIP"}
]}
```

`{"all": [...]}` spells out the default. Prefer one `any` rule to two campaigns:
a contact carrying both tags would be in both and mailed twice.

**A condition may itself be a group** — "either tag, but only among customers".
Keep the flat form for whatever it can express, and nest when the alternative is
two overlapping campaigns:

```json
[
  {"field": "prop.lastBoughtProduct", "op": "isSet"},
  {"any": [
    {"field": "tag", "op": "has", "value": "AmTrek"},
    {"field": "tag", "op": "has", "value": "AmTrek-VIP"}
  ]}
]
```

A nested group always names its operator, `all` included: a bare list there
would be read as a condition.

Whatever you write:

- every query is scoped to `status = subscribed`, so no expression can reach an
  unsubscribed or bounced address;
- `prop.x != y` skips contacts with no `x` — a missing property is unknown, not
  "different from y".

**The admin writes it for you.** Every rule — a campaign's segment, an
automation's trigger, its recipients, its stop condition — is edited as rows
(field, operator, value) under `All`/`Any`, with one level of grouping. The fields
offered come from the rule's own vocabulary, so choosing `page` as an
automation's source swaps them, and values are suggested from what the site
already has: its tags, templates, section slugs and property keys in use.
The **Campaigns** list shows tag conditions under each audience, including excluded tags.

**Edit as text** switches to the JSON at any time. A rule the builder cannot show
(a `pages_list` search) stays text. Both write the same field and pass the same
validator.

**Count before you send.** The count under each rule follows what you type — how
many subjects are waiting, or how many subscribed contacts a broadcast would
reach, with the first few named — and a malformed rule answers there with the
save's error message. A *trigger* must be saved once before it can be counted
(subtracting what the automation already handled needs it to exist), and a new
automation counts zero because its **Active from** is now; *Ignore the start
date* counts anyway. The campaign and automation lists keep a count button for
saved rows; the API returns `estimatedRecipients` on any draft campaign.

## Campaigns

On a saved article, **More actions → Prepare a newsletter** opens the campaign
editor with the heading as the subject, the article opening as the body and
a link to the public URL. Choose an audience to see the live preview and
estimated recipients. Save to create a draft, then use **Review and send**
when the campaign is ready.

Under **Write the newsletter**, choose an audience and write the subject, preview
text and Markdown body. Install `pushword/admin-block-editor` to use the block
editor. Use **Refine recipients** to add a segment. Open **Review and send** to
check the email and authorize delivery. A future date schedules the send. An
empty or past date starts it immediately. `%name%` and `%email%` are substituted in
the subject and the body. The **analytics name** is the campaign's slug, derived
from the subject when empty; the send date is prefixed to it when the campaign
goes out.

Use `%firstName%` for an explicit first name, stored as a string in the contact's
`customProperties.firstName`. Pushword never guesses it from `name`. A missing,
blank or non-string value becomes empty; `%firstName|there%` lets the author supply
a natural fallback in the message's language, for example `Hello %firstName|there%!`.
This works in the subject, preheader and body, including translations and automation
messages. The first name and its fallback are inserted as text, not Markdown or HTML;
use this variable in prose, not link destinations. `%name%` and `%email%` retain their
existing behavior. Live previews use Alex; test sends use Test. Map source data into
the property through the existing contact API; no schema update is needed.

Sending never blocks: recipients are frozen into rows when delivery starts and the tick
drains them at the audience's cadence. A row already sent is never re-sent, so an
interrupted run, a deploy or a crash cannot double-send. A contact who
unsubscribed between arming and sending is recorded as `skipped`, not as a
failure.

Use **Pause sending** from campaign review or statistics while delivery is in
progress. If a delivery run holds the lock, retry once it finishes. A pause keeps
the existing queue, delivery results and tracking identity. Edit and save the
email's subject, preheader, body, translations or design, then choose **Resume
sending** on the review screen when the correction is ready. Pushword runs the
preflight again and continues on the next tick. Pending email recipients receive
the revised message. Pending SMS keep the content prepared at the original start.
The resume action uses the existing queue and never adds new contacts or retries
failed or skipped recipients.

The API uses the same queue. Call `POST /api/newsletter/campaign/{id}/delivery/pause`,
then `PATCH /api/newsletter/campaign/{id}` to correct the subject, preheader,
Markdown, translations or `emailLayout`. Use a built-in layout, a configured
`twig:` layout or `null` to inherit the audience design. Call
`POST /api/newsletter/campaign/{id}/delivery/resume` when ready. Each write takes
the current campaign revision in `If-Match`. A resume blocked by preflight returns
the paused campaign with `sendIssues` and its latest `ETag`.

**Send test** mails a copy to any addresses with a `[TEST]` subject prefix,
touching no contact and no counter. Once the campaign carries translations, it
asks which language to send.

### Saving and co-editing

Press **Ctrl+S** (**Cmd+S** on macOS) to save in the Newsletter admin. On a new
campaign, block, automation or audience, the shortcut submits the creation form.
On an existing item or in the email design editor, it saves and keeps you in the
editor. On a saved campaign draft, choose **Collaborative mode** to
merge and save changes to the main Markdown body as you type. The subject,
translations and other campaign settings are saved with the form. Co-editing
uses the same Node.js requirement as [collaborative page editing](/extension/admin#collaborative-page-editing).
Newer Markdown and supported fields update in place. Edits you made to other
fields stay in the form. When both versions changed the same field differently,
the editor keeps your draft and asks you to open the latest version. It rejoins
the live session after an external save when the changes can be combined safely.
**Ctrl+S** saves your settings and keeps you in the live session.

Set `admin_collaboration_by_default: true` on the audience's site to join
automatically when opening a draft campaign. Reusable email blocks follow the
default site's setting. Shared Markdown is saved directly in both editors.
Saving the body does not schedule or send a campaign.

Agents can join the same draft with an editor account's API token at
`POST /api/newsletter/campaign/{id}/draft`. Send `{"after":0}` to join.
Use the returned `room` and `after` cursor to poll and submit edits using the
shared [Yjs draft client](https://github.com/Pushword/Pushword/blob/main/packages/admin/src/Resources/assets/admin.draftSession.js)
with `markdownModel`. The client merges edits with the editor's live session.

### Editorial planning and calendar

**Calendar** offers month, week, year and agenda views alongside the existing list.
Both share site, audience, source, delivery status, preparation stage and search
filters. Undated newsletters appear below the calendar when there are dated results.
When only undated newsletters match, they appear above the calendar for quick access.
In the list, click **Send date** to sort by the actual or planned send date.
Undated campaigns appear last in either direction.

Click an empty date or time slot to open an unsaved draft with that date filled in.
Saving creates the draft; opening the form sends nothing and writes no campaign.

Save an idea with a **working title**, optional audience, date and internal notes.
The subject serves as its title when no working title is given. Working titles and
notes never enter the email, preview or tracking identity. Preparation labels
**Draft**, **To review**, **Ready** organize work independently of delivery status;
Ready never authorizes sending. Duplicates copy the title and notes but reset
preparation to Draft.

`scheduledAt` is the single planned/send date. Saving it on a draft never makes the
campaign eligible for `pw:newsletter:tick`, even when the date is past. **Send** in
admin, API or CLI authorizes delivery at that date if future, or immediately otherwise.
The existing schedule endpoint also authorizes delivery. Sending requires an audience,
subject, body and successful [preflight](#campaign-preflight); previews remain usable
while preparing content. Automations do not require an editorial stage. Cancelling
a scheduled send returns it to Draft and retains its date as a plan. `sentAt` records
actual delivery.

Drag a native authored draft to change its date, or open its edit form for keyboard
entry. `pushword.editorial_timezone` controls the calendar and scheduling form;
a month-cell drop retains the original wall-clock time across daylight-saving changes.
CSRF, editor permissions and
an optimistic version check protect calendar writes; stale moves fail with a reload
message. Scheduled campaigns must first be cancelled before changing their date.
Sending, paused and sent campaigns and generated broadcasts cannot be moved. External items retain
their `source:id` identity and owning links and are always read-only.

The campaign API accepts `workingTitle`, `internalNotes`, `editorialStage`
(`draft|review|ready`) and nullable `scheduledAt` on creation and draft PATCH requests.
An audience may be omitted for an idea and assigned later. These values are returned
by the editor-only API; internal notes are not added to catalogue/calendar metadata.

### Reviewing a campaign

In the campaign catalogue, open **Review and send** for a draft or **Review campaign**
after authorizing delivery. While a Pushword campaign is sending, both campaign lists
show progress bars for email sends and confirmed SMS deliveries when totals are available.
The preview starts at desktop width and shows the rendered email, audience and schedule.
Open **Markdown source** to inspect the body or **Send** to authorize delivery. The
pencil in the campaign row opens **Edit**. Its **Actions** menu contains **Delete** and,
once recipients are available, **Recipients**.

**More actions → Duplicate as draft** opens an unsaved copy of any campaign, including
one already sent. Save it to create a new campaign. Content, translations, audience,
segment, design, working title, internal notes, transactional setting and cadence are
copied; schedules, automation provenance, recipients, counters and tracking identity
are reset. The analytics name is derived anew from the subject; audience settings
and configured Twig designs remain shared. `POST /api/newsletter/campaign/{id}/duplicate` immediately
creates the draft and returns it with status 201; it requires an editor.

### Email design and live preview

In **Design and sender**, inherit the selected audience's design or choose a built-in
layout or [configured Twig preset](#preconfigured-twig-designs). The campaign's design
applies to its live preview, test sends and delivery.

The live preview uses the sending renderer with the unsaved audience, design,
sender profile, subject, preview text, body and transactional setting, and Alex as
the sample recipient. Selecting an audience starts it. On narrow screens,
**Write newsletter / Live preview** switches views while preserving edits.
Returning from audience settings in another tab refreshes the design choices
and the inherited audience layout without discarding the campaign draft. Web links
in the live preview open in a new tab.

In **Newsletter → Audiences**, edit an audience and open
**More actions → Email design**. Choose
**Without a frame** for a simple email or **With a frame** for centered content
on a light gray background, or select a configured Twig preset. Standard
layouts use the audience's editable Markdown header and footer; Twig presets supply
their own. From a campaign, the shared-design link opens the audience settings in
another tab. Changes affect every campaign and automation that uses those settings.

**Personal email** displays content and an optional audience **Signature**, in
HTML and plain text. The signature accepts Markdown, `%siteName%` and `%year%`.
This layout omits newsletter branding and preview text. Marketing mail retains
its unsubscribe links, headers and postal address. Only the explicit transactional
flag removes unsubscribe features. Choose the layout for an audience, one campaign
or one automation email. Switching back restores the audience's newsletter
header and footer.

The audience design keeps the three built-in layouts visible; expand **Other
templates** for configured Twig presets. **Personal email signature** opens
automatically in personal mode and can also be edited independently of the
audience's default layout. A campaign's **Customize the signature** link opens
that section without changing the shared layout.

New audiences start with `**%siteName%**` as the header and
`© %year% %siteName%` as the footer. These values resolve against the sender's
site and the current year in HTML and plain text. Existing audience headers and
footers are preserved. **Restore site name and copyright** applies these defaults;
clearing either field removes that part.

Previews update while typing; **Mobile 375** is the default and **Desktop 600** is
also available. Previewing never saves, creates contacts or sends mail. On narrow
screens, the audience editor offers a **Design settings / Live preview** switch
and a horizontally scrollable preview. Sample content changes only the preview;
**Save email design** applies the settings. Unsaved
design edits are indicated separately from preview freshness, and leaving the
page warns before discarding them. A failed preview keeps the last rendering and
offers **Try again**. Email clients may render the same HTML differently.

For the other layouts, the unsubscribe link and postal address remain automatic.
An occurrence's `SendContext.footerMarkdown` overrides the audience footer, including an empty
override. A null footer inherits the audience footer; `SendContext::fromAudience`
uses an empty footer for Twig presets, which supply their own branding.
Sites overriding `/newsletter/email.html.twig` receive `wrapped` and `header`
alongside the existing `body` and `footer` variables and control their own layout.
Templates also receive `siteName` and `year` for site-owned branding.

The plain-text part keeps the Markdown source without its attribute lists
(`{.link-btn}`, `{style="…"}`), which only style the HTML. To add a site signature
to it, override `/newsletter/email.txt.twig`:

```twig
{% extends '@PushwordNewsletter/newsletter/email.txt.twig' %}
{% set body = body ~ '\n\nQuestions? hello@example.com' %}
```

It receives `header`, `body`, `footer`, `unsubscribeUrl`, `audienceName`, `postalAddress`,
`locale`, `audience`, `contact` and `sendContext`, for the layouts with and without a frame.

#### Preconfigured Twig designs

Register one entry per fixed design in `config/packages/newsletter.yaml`. Several
presets can coexist for the same site:

```yaml
newsletter:
  email_templates:
    brand:
      label: 'Brand newsletter'
      template: 'newsletter/brand.html.twig'
    letter:
      label: 'Brand letter'
      template: 'newsletter/letter.html.twig'
```

Registered presets appear alongside the three built-in layouts in **Email design**
and **Design for this campaign**, with live preview. Each needs its own ID and label;
adding a file to `templates/newsletter/` alone does not add a choice. Clear the Symfony
cache after changing configuration.
The editable header and footer are hidden while a preset is selected; their
values are retained when switching back to a built-in layout.

For example, create `templates/newsletter/brand.html.twig`:

```twig
{% extends '@PushwordNewsletter/newsletter/email.html.twig' %}
{% set wrapped = true %}

{% block email_header %}
  <p style="margin:0;font-size:24px;font-weight:bold;">Brand</p>
{% endblock %}

{% block email_footer %}
  <p>{{ audienceName }}</p>
{% endblock %}
```

The parent template keeps the message content, unsubscribe link and postal
address. The link reads `newsletter.email.unsubscribeFrom`, which names the audience;
set `audienceName` in the override to show a shorter name. Both blocks accept email-compatible HTML with inline styles. A custom
template can also define its entire layout using `body`, `subject`, `preheader`,
`audienceName`, `postalAddress`, `unsubscribeUrl`, `audience` and `contact`.
Twig controls the HTML part; the plain-text part keeps the message and automatic
sender information without the hidden editable header and footer. An explicit
`SendContext.footerMarkdown` remains available in `footer` and in the text part;
a preset decides whether to include `footer` in its HTML block.

The development app registers three examples in
`packages/dev-app/config/packages/newsletter.php`: **Pushword Classic** (framed),
**Pushword Letter** (unframed, with a serif heading) and **Pushword Bulletin**
(framed, with a dark masthead). Their files live in
`packages/dev-app/templates/newsletter/`. Each defines its own site-name header
and copyright footer while inheriting the automatic sender information.

### Email Markdown

Mail bodies and `SendContext.footerMarkdown` use an email-specific CommonMark
renderer: standard Markdown plus attributes, tables, strikethrough, task lists and
authored HTML. Pushword web shortcodes and media references are not expanded —
use ordinary links, absolute image URLs and email-compatible HTML.

- Bare addresses, `<address@example.com>` and Markdown `mailto:` links stay
  readable and clickable, with no JavaScript. Web page email obfuscation is
  unchanged.
- To make a link a button, write `[Book](https://example.com/book){.link-btn}`
  or use `{.link-btn-outline}` for a lighter background. Both use dark text
  so the label stays readable when a mail client removes the background.
- Images take an absolute public URL:
  `![Descriptive alt text](https://your-public-host/photo.jpg)`. They render as a
  plain full-width `<img>` (inline `width:100%;max-width:100%;height:auto`, no
  `height` attribute) — no lightbox, `<picture>`, lazy loading or media lookup.
  The URL is kept as supplied.
- A placeholder may hold a complete Markdown image or an empty string. Put it on
  its own line, followed by a blank line; an empty value then leaves no image and
  no empty paragraph.

Links still go through UTM tagging and consented click tracking. In a drip, list
sensitive authentication URLs in `untrackedUrls` to keep them direct (see
[Preparing a drip at delivery](#preparing-a-drip-at-delivery)).

### Languages

One campaign carries one body per locale, so an audience spanning several locale
hosts is mailed once, each reader in their own language. One campaign per
language, each filtered on `locale`, would mail bilingual readers twice and have
to be armed once per language.

The **Languages** fieldset holds them as JSON, one entry per locale:

```json
{
  "de": {"subject": "Hallo", "preheader": "…", "bodyMarkdown": "Lies das."},
  "it": {"subject": "Ciao"}
}
```

Each reader gets, resolved when the mail goes out:

1. `translations[<the contact's locale>]`,
2. otherwise its language part — `de-ch` reads `de`,
3. otherwise the campaign's own subject, preheader and body.

Each field falls back on its own, so a translated subject with the default body
is valid. A blank field is not stored, so **nobody receives an empty mail**; the
fieldset shows how many of the audience's languages are covered before anyone
presses Send.

Over the API, `translations` merges like `customProperties`, one level deeper: a
`PATCH` writes only the fields it names, `""` clears one field, and a locale set
to `null` drops the whole entry. Locales are stored lowercase and dash-separated,
so `"DE"` and `"de_CH"` address `de` and `de-ch`.

Resolution happens at send, not at arming: a recipient row freezes *who*, never
*what* (as with `%name%`), so a typo can still be fixed mid-campaign.

Counters stay per campaign; a per-language split is `CampaignRecipient` joined to
`Contact.locale`. `locale` remains a segment field, so one campaign per market
(different offers, not translations of one) still works.

### Who it went to

**Recipients** opens the rows behind a campaign's counters: one per contact, with
its state (`pending`, `sent`, `skipped`, `failed`, `bounced`) and, for a failure,
the transport's message — kept nowhere else, since `failedCount` only sums the
rows. The button appears once the campaign is armed; the list is read-only.

## Write a newsletter by email

An author can write to an address such as `list@example.com` and get back the
newsletter as its readers will see it, with a button that sends it. No admin
account is needed.

```shell
composer require webklex/php-imap league/html-to-markdown
```

```yaml
newsletter:
  inboxes:
    my-audience:                                  # the audience's slug
      imap_dsn: '%env(NEWSLETTER_INBOX_IMAP_DSN)%'
      senders: ['author@example.com']
```

```dotenv
NEWSLETTER_INBOX_IMAP_DSN=imaps://list%40example.com:secret@imap.example.com:993/INBOX
```

```cron
* * * * * cd /path/to/app && php bin/console pw:newsletter:inbox -q
```

The DSN is written like the one of the [bounce mailbox](#when-the-mailbox-is-not-on-this-machine),
and that mailbox too must be read by nothing else. Use `maildir` instead when it
is on this machine. An empty DSN turns the inbox off, on a developer's machine for
example.

Each run reads the unread mail, then sends the previews that are due:

1. A mail from one of the `senders` becomes a draft campaign for the whole
   audience. Any other mail is ignored, and so are automatic replies.
2. The sender receives the newsletter with a note above it: how many subscribers
   it will reach, what was left out, and **Approve and send**.
3. The button opens a page with **Send now** and **Delete this draft**. Opening it
   sends nothing, so a mail scanner that follows links cannot approve anything.

To correct a newsletter, the author sends the mail again and ignores the first
preview. The draft is also in the admin like any other.

### What becomes of the mail

- Bold, links, lists and headings are kept. Fonts, colors and tables are not: the
  design is the audience's.
- The signature and the conversation a mail answers are left out. A forwarded mail
  is kept, since it is then the message.
- `%firstName|there%` and the other variables work as in the editor.
- Images stay where they were inserted; attached ones go after the text. They are
  resized, stripped of their metadata (a phone writes the location there) and
  saved in the media library under a name that cannot be guessed.
- Other attachments are left out and named in the note. The media library is
  public, so a price list sent by mistake is not published.

On a static site, a new image is online after the next build. The preview waits
for it, for a quarter of an hour at most.

A mail is read whole: allow PHP about 300 MB for one of 25 MB, the most a mailbox
usually takes.

### Who can send

Anybody can write somebody else's address on a mail, so `senders` proves nothing.
What sends a newsletter is the link, and it only ever goes to an address of
`senders`. It is signed with `APP_SECRET`, lasts a week, works once, and stops
working as soon as the draft is edited.

An audience takes 10 mails an hour; the next ones wait unread. A preview that never
arrives is in the application's log.

## SMS alternative with SMSGate

SMS is optional and uses the site's own SMSGate HTTP API and Android device.
Complete the connector configuration to show the SMS fields and review section in
the admin. Missing credentials or an insecure URL keep them hidden. `enabled: false`
pauses sending while leaving preparation available. Opening a form, saving a
draft or reviewing recipients requires no request to SMSGate.

```yaml
newsletter:
  sms:
    url: '%env(SMS_GATEWAY_URL)%' # Full API base, ending in /3rdparty/v1
    username: '%env(SMS_GATEWAY_USERNAME)%'
    password: '%env(SMS_GATEWAY_PASSWORD)%'
    device_id: '%env(SMS_GATEWAY_DEVICE_ID)%'
    sim_number: 1
    enabled: false             # Enable explicitly on the sending installation
    daily_limit: 24            # Rolling 24-hour limit; 0 pauses sending
    interval_seconds: 30
    start_hour: 8              # Included
    end_hour: 20               # Excluded; 24 means midnight
    timezone: Europe/Paris
```

Use HTTPS, or HTTP on loopback. Store credentials in environment secrets, never
in campaign data. Select the intended device and SIM explicitly. Dev and test
installations should use dummy credentials and keep sending disabled.

A campaign's `smsContent` is an optional alternative for contacts **without an
email**. An email address always excludes SMS, even after a bounce; a failed
email does not trigger a fallback. SMS recipients must have
an international phone number (`+` and country code), `isMobile: true`, a dated
`smsConsentAt`, and `smsDoNotContact: false`. The campaign's segment applies.
SMS permission and suppression are independent of email subscription state.
No country or permission is inferred from a stored number. Changing the phone
through the API or admin clears unchanged SMS permission; record fresh permission
for the replacement number. An audience split preserves SMS preferences; a merge
preserves history and keeps either row's SMS suppression.

Write the short text in the campaign form. `translations` may also carry
`smsContent`, following the same locale/language/default fallback as email.
The usual contact placeholders are expanded before delivery. The resulting text
must contain 1–480 characters. This is a content limit, **not a segment count**:
a long or Unicode message can consume several SMS segments.

The campaign review shows the default SMS, eligible contacts and per-channel
results. A test uses the saved default text literally and its submitted number;
it creates no contact and does not count toward campaign results. Repeated
submission of the same test form reuses its message identity. Each new admin
test is submitted immediately, including to a number that recently received an
SMS. API tests are queued. Sending a campaign with SMS recipients is blocked
while its connector is unconfigured or paused.

`pw:newsletter:tick` processes a durable SMS queue after emails and drips, within
its remaining `--batch` budget. No Messenger worker is required. With a minutely
cron, submissions from the queue are at least one minute apart. Campaign SMS
are subject to the sending window, rolling quota, minimum interval and
one-message-per-number-per-24-hours rule. Only campaign SMS in **this database**
count toward the campaign quota and intervals. Queued tests follow the sending
window and limits based on both campaign and test submissions. Admin tests can
be submitted at any time while the connector is active. If the response is
uncertain, the queue retries the test with the same identity. If several
applications share one SIM, configure a common limit on the gateway/device as
well. Quota usage is measured in messages.

Each queued message freezes its number, personalized text and provider identity.
Before sending a campaign SMS, the queue rechecks permission, suppression, number,
audience, segment and email presence. Quota reservations survive an uncertain response;
retries look up the same identity before posting it again. Deleting a campaign
retains its send history and quota reservations; its pending SMS are excluded.
Failed SMS do not mark an email bounced or change email automations. A campaign
finishes when no email or campaign SMS remains pending; gateway acceptance does
not prove delivery.

The campaign list shows email submissions and confirmed SMS deliveries in
separate rows. SMS waiting locally, accepted by the gateway, sent without a
delivery report, failed or excluded have separate counts. Tests are excluded.

The existing tick also checks up to 20 accepted or network-sent SMS for delivery
reports. It checks the least recently checked first, waits at least five minutes
between checks of the same SMS, and follows messages for seven days after
acceptance. When there is room in the batch, it checks older messages once if
they have never been checked since submission. This works while submissions are
paused. Failed lookups are reported
by the command and keep the last known delivery state. **Refresh SMS delivery**
can still check older messages and includes tests. **Cancel pending
SMS** excludes only the SMS still queued locally, including tests; it does not
cancel emails or recall messages already handed to SMSGate. Withdrawal can be
recorded by clearing `smsConsentAt` or setting `smsDoNotContact`; pending messages
are excluded before transmission. Incoming replies and automatic STOP handling
remain the responsibility of the site's receiving integration.

The authenticated API supports `smsContent` and its locale overrides on campaigns,
and `isMobile`, `smsConsentAt`, `smsDoNotContact` on contacts. Campaign reads include
`smsStats` and item reads include `estimatedSmsRecipients` while drafting.
`POST /api/newsletter/campaign/{id}/sms/test` accepts `phone` and a client-generated
UUID `reference`. `POST /api/newsletter/campaign/{id}/sms/refresh` updates delivery
states; `POST /api/newsletter/campaign/{id}/sms/cancel` cancels pending SMS.
Reads never contact SMSGate.

## Automations

One screen covers "two mails after subscription" and "announce every article the
day after it goes out". An automation has:

- a **trigger source** — what it watches;
- **`triggerWhen`** — which of that source's subjects start the sequence,
  written in the source's own vocabulary;
- **steps** — the mails, in order, each after its own delay.

**Sites** limits a publication trigger to the sites you pick; leave it empty to watch
every site. Contact events ignore it, so the field is hidden for them.

Under **Recipients**, select the audience. Open an email in **Email sequence**
to edit its order, delay and content. Every email needs a subject. Set the delay
in minutes, hours or days, or enter zero for immediate delivery. The API uses
`delayMinutes` regardless of the unit you choose.

With `pushword/admin-block-editor` installed, you can switch each email between
blocks, Markdown and JSON. Pushword stores the message as Markdown.

**Live preview** shows unsaved edits with the audience’s sender
at mobile or desktop width. The **Design** list above it changes the layout of that
email only, with the same choices as [a campaign](#email-design-and-live-preview); by
default it follows the audience. The choice applies to the preview, tests and delivery,
and to the campaigns a publication trigger schedules. The API reads and writes it as
`emailLayout` on each step, where `null` or an absent key follows the audience. On narrow screens, use **Write email** to return
to the editor. Previewing sends no email.

**Send me a test** sends just that step to the signed-in editor’s email address,
with a `[TEST]` subject prefix. It uses the current subject, Markdown, design, audience
and advanced email settings, even for a new or paused automation. Neither
action saves the form, enrolls contacts or affects delivery statistics.

To illustrate trigger variables in both actions, listen for
`Pushword\Newsletter\Event\PreviewAutomation`. Check `$event->source` and
`$event->audience` and provide fictitious values, for example
`$event->placeholders['booking.name'] = 'Alps'`. Unknown placeholders remain
visible. Use `$event->hosts` for the sites picked in the editor and
`$event->stepPosition` for the zero-based position of the email, including
unsaved changes. Previewing and testing a step never run the trigger or prepare a real delivery.

Under **Advanced options**, **Hide the postal address in this sequence** removes
the audience’s postal address from the sequence’s HTML and plain-text emails.
The unsubscribe link still follows the transactional setting.

Two sources ship with the bundle (contacts and pages); a bundle of yours can add
more (see [Custom trigger sources](#custom-trigger-sources)).

**`activeFrom`**: nothing that happened before that date triggers anything. It
defaults to the automation's creation date, so switching one on cannot mail an
entire existing base or announce a back catalogue. It is a field rather than a
criterion so that it cannot be forgotten.

Disabling an automation pauses it: running sequences keep their place and
resume, and nothing new is picked up.

### Version history

Open **Version history** from an automation to compare a saved version with the
current one or another saved version. Each edit in the admin or through the API
archives the previous settings and the entire ordered sequence, including delays,
subjects, designs and Markdown. Existing automations start their history on the first edit.

Rules, delays and dates are told in words. With `pushword/version` installed, an email
shows as its subscribers read it, with what was removed and added marked in the text;
without it, the two Markdown sources stand side by side.

New revisions compress settings and emails when that saves space. Earlier JSON
revisions remain readable. Each new revision trims this automation's history.
All versions younger than 30 days are kept, then the latest per day up to 90 days,
then the latest per week. Retained versions keep their numbers.

**Restore** saves the selected version as the current one and keeps the version
it replaces. The history then says *Restored from version 3* until the next edit, and
**Undo**, in the message that follows, returns to the version you left. Check the source, audience, active or paused state and **Events from**
date before restoring. Restoring sends no email and leaves delivery records intact.
On the next run, existing contacts keep their place in the restored sequence even
if the audience changed. A change of source can cancel pending campaigns whose
subject no longer matches.

### Two ways a sequence is delivered

The source decides per occurrence: is it about *one person*, or about *the site*?

**One person** — a new contact, a customer who ordered: the steps are dripped at
them. An enrollment holds their place, and `stopWhen` is re-checked before each
step, so someone whose situation changed stops mid-sequence (no "discover us" to
a customer who just booked). Unsubscribing stops every active sequence.

**The site** — an article was published: each step becomes an ordinary scheduled
**campaign**, sent to whoever `recipientWhen` selects. `stopWhen` does not apply:
recipients are resolved when each campaign is armed, so someone who stopped
matching between step one and step two is not in step two.

**`recipientWhen` is read at send time, not at trigger time**, so it can select
on reader state unrelated to the article:

```json
[{"field": "prop.lastSeenAt", "op": "olderThan", "value": "30d"}]
```

— every article, but only to subscribers not seen for a month.

### Watching contacts

`triggerWhen` is an ordinary [segment](#segments). Every subscribed contact who
comes to match is enrolled once. "Two mails after subscription" is an empty
`triggerWhen` and two steps.

The first delay starts at sign-up. With double opt-in, delivery waits for
confirmation even if the delay has elapsed. Subsequent delays start when the
previous email goes out. To send a welcome message two days after sign-up,
leave `triggerWhen` empty and set the first delay to **2 days**.

### Watching pages

Publish an article and, a delay later, everyone `recipientWhen` selects gets a
mail about it, with no campaign to write. Set the source to `page`, name the
hosts to watch, and write `triggerWhen` over pages:

```json
[{"field": "slug", "op": "startsWith", "value": "blog/"}]
```

| field | operators |
|---|---|
| `slug` | `startsWith`, `notStartsWith` |
| `template`, `parent` | `=`, `!=` — `parent` takes the parent page's slug |
| `ancestor` | `=`, `!=` — the slug of a page it sits under, at any depth |
| `tag` | `has`, `hasNot` — as on a contact, and as a bare [`pages_list`](/pages-list) search |
| `prop.<key>` | `=`, `!=`, `isSet`, `isNotSet` |

The shape is a segment's, `{"any": [...]}` included. An empty list means every
published page of those hosts. `triggerWhen` picks the article, `recipientWhen`
the readers.

You can also write a [`pages_list`](/pages-list) search. It is translated into
the list above and stored as such, so you can see what it understood:

```
ancestor:blog AND (tag:featured OR tag:pinned)
```

The search grammar is wider than this vocabulary: a `title:` search or a
`children` is refused by name — an automation has no current page to be relative
to.

Before reaching for `any`, use what already groups pages. A blog whose rubrics
attach root-level articles by `parent` shares no slug prefix, but `ancestor` or a
tag covers it in one condition, including next month's new rubric:

```json
[{"field": "ancestor", "op": "=", "value": "blog"}]
[{"field": "tag", "op": "has", "value": "blog"}]
```

Whatever the rule, the hosts, `activeFrom` and the pages already handled are ANDed
with all of it: `any` widens which pages match, never past those.

### What a step may quote

A step's subject and body may quote what the occurrence lends. A page lends six
values:

```
{{ page.h1 }}           {{ page.excerpt }}   {{ page.chapeau }}
{{ page.mainContent }}  {{ page.url }}       {{ page.mainImage }}
```

A contact lends `{{ contact.name }}` and `{{ contact.email }}`; a custom source
lends whatever it declares.

The braces are borrowed from Twig; nothing is evaluated. Values are substituted
once, when the occurrence is handled, so what is stored is plain Markdown and
link absolutization and `utm_*` tagging apply as on a hand-written mail. An
unknown name is left in place, so a typo shows up in the preview. `{{ page.url }}`
is built from the page's own host and canonical base URL, so it works on a static
site and across an audience spanning several locale hosts.

Values are frozen when the sequence starts: a three-step drip quotes the same
title in its last mail as in its first, even if the article was retitled.

`{{ page.excerpt }}` is the article's own opening — never the `searchExcerpt`
property, which is written for search results. First match wins:

1. **the chapeau** — what sits before `<!--break-->`, as authored;
2. **the intro** — every paragraph before the first heading, on a page that asked
   for a table of contents;
3. **the opening paragraph**, as text, cut at 300 characters on a word boundary.

The third skips whatever precedes it (a figure, an interactive block). A page
with no paragraph at all lends nothing, and the mail keeps its title, image and
link. Give such a page a `<!--break-->` if it deserves an accroche.

`{{ page.chapeau }}` is the lede alone: empty without a break, and identical to
`{{ page.excerpt }}` on a page with a break but no table of contents — quote one
or the other, not both.

`{{ page.mainContent }}` is how much of the article a mail can carry: the page's
paragraphs from the very top (a chapeau included), joined by blank lines and cut
at 900 characters on a word boundary. Use it when the mail should be worth
reading on its own, and `{{ page.excerpt }}` when it only points at the page.
Only paragraphs are quoted: headings, figures and interactive blocks are left
out, and a page with no paragraph lends nothing.

**The subject gets plain text, the body the markup.** An `h1` may carry `<em>`,
`<br>` or a `<span>`, and an excerpt can be rendered HTML. In the subject, tags
are dropped (each leaving a space, so `<br>` does not glue words) and entities
decoded; the body keeps the inline HTML.

### What a drip records

A drip has no campaign, so it keeps its own ledger: **Deliveries** in the
newsletter menu, one row per step per contact, with the subject as received
(placeholders filled) and its final state (`sent`, `failed`, `bounced`).

A failed SMTP attempt advances the sequence. The delivery row records the
missed step and the reason. If the transport's quota prevents an SMTP attempt,
the runner defers the step.

A bounce or unsubscribe carrying a message reference is credited to that exact send. Events without a reference remain unattributed.
When that is a drip step, its row is marked and no campaign is charged:
campaign counters mean "caused by this send".

### Preparing a drip at delivery

Drips run synchronously in `pw:newsletter:tick` (cron/CLI), through Symfony's
configured `TransportInterface`. They bypass `MailerInterface`'s Messenger bus,
including a `SendEmailMessage` route to `async`. The same DSN, transport
listeners, envelope sender and failover configuration apply. Campaigns and
confirmations use that transport too. Test emails use the configured mailer. Never call the drip
runner from HTTP. A result means the transport accepted the submission, not inbox
delivery.

For a targeted CLI rehearsal, use
`AutomationRunner::advanceOne(Enrollment $enrollment, ?DateTimeImmutable $now = null): bool`.
It processes only that managed enrollment, checks active status and
`nextRunAt <= now`, applies the same source/contact guards and delivery hooks, and
flushes the result. It never triggers occurrences or advances other enrollments.
`now` defaults to the current time and drives this enrollment's due check and
next-step scheduling; it does not change the source's application clock or bypass
its eligibility rules. `true` means transport acceptance; paused, stopped,
completed, not-yet-due or vetoed runs return `false`.

Before **every** step, the runner checks mailability, `stopWhen` and the source's
`stillMatches(subjectId)`. A false answer stops the enrollment with
`stopReason = subject_no_longer_matches`; a missing source stops it with
`source_unavailable`. A disabled automation pauses. Trigger logs remain, so a
stopped subject is not enrolled again.

Subscribe to `Pushword\Newsletter\Event\PrepareAutomationDelivery` with
`#[AsEventListener]`. It exposes `enrollment`, `automation`, `step`, `contact` and
`subjectId`, and runs only during actual synchronous delivery — never during
count, preview or enrollment. Higher-priority listeners run first: place
validation before the listener that reserves a subject and issues sensitive
credentials.

```php
#[AsEventListener]
public function prepare(PrepareAutomationDelivery $event): void
{
    if ($event->automation->source !== 'your_source') {
        return;
    }

    // Re-read application facts and consent; reserve with an atomic conditional
    // update in your own short transaction. Commit before returning, never SMTP
    // under that transaction. A previously reserved subject must veto forever.
    if (! $this->reserve($event->subjectId, $event->contact)) {
        $event->veto('subject_already_reserved');

        return;
    }

    $url = $this->issueLink($event->subjectId);
    $event->placeholders['subject.resumeUrl'] = $url;
    $event->untrackedUrls[] = $url;
}
```

`veto(reason)` stops propagation and the enrollment; the reason is kept in
`Enrollment::stopReason` (255 characters). Use stable codes, never credentials. A
veto creates no delivery row and no result event. The application owns consent,
subject eligibility and cross-automation reservations.

Late placeholders override frozen values **only in the body**; they never reach
the enrollment, the subject line, a delivery row or a queue. Escape Markdown/HTML
in the producer: placeholders are literal substitution, not Twig. Give
`untrackedUrls` absolute URLs: exact matches (after HTML entity decoding) bypass
both UTM and click rewriting, even with both tracking consents. Rendered mail and
URLs are never passed to result listeners or logged by the runner, and exception
messages are kept out of its logs and ledger — only the class is retained, since
the text can contain credentials.

Subscribe to `Pushword\Newsletter\Event\AutomationDeliveryResult` for the
outcome. `enrollment` still points to the attempted step; `delivery` exposes
automation, contact, subjectId, position, `state` (`Sent`/`Failed`) and `error`
(exception class). It runs before advancement and before the runner flushes its
ledger; use `Sent` to record transport acceptance in the application. A
result-listener exception stops the enrollment with `result_notification_failed`,
without changing or retrying the transport outcome. A preparation, render or
transport exception records `Failed` and advances past the step.

The runner defers a send refused by the transport's rate limiter before SMTP is
attempted. It does not retry failed SMTP sends, and there is no drip `SendEmailMessage` for
Messenger to retry. A crash can still fall between the application's reservation,
SMTP acceptance and the ledger flush: guaranteeing **at most one authorized
submission** (with a possibly lost or uncertain result) requires the application's
durable reservation. Never clear it automatically on failure. Transport
failover/retry stays the configured transport's; use a single transport if an
ambiguous failure must never reach a second provider.

### Sending in an occurrence's site and language

An occurrence addressed to a contact may provide `locale` and a
`Pushword\Newsletter\Delivery\SendContext`:

```php
new TriggerOccurrence(
    subjectId: $subjectId,
    occurredAt: $occurredAt,
    placeholders: $safeValues,
    contact: $contact,
    locale: 'de',
    sendContext: new SendContext(
        mainHost: 'www.example.de',
        fromEmail: 'newsletter@example.de',
        fromName: 'Example Reisen',
        replyTo: 'info@example.de',
        postalAddress: "Example Reisen\n12 Example Street",
        footerMarkdown: '[Legal information](https://www.example.de/legal)',
        audienceName: 'Example Reisen',
        systemLinkBaseUrl: 'https://www.example.de',
    ),
);
```

The runner snapshots both on the enrollment, without changing `Contact.locale` or
the contact's audience. Without a context it snapshots the automation's audience;
without a locale, the contact's. Enrollments with no snapshot use their current
audience and contact. One step per host then needs no step translations. Contexts
apply to contact drips only; broadcast segmentation is unchanged.

- `mainHost` selects the site's template and the canonical base for relative body
  links.
- `systemLinkBaseUrl` is an optional absolute HTTP(S) base for the unsubscribe and
  tracked-click endpoints, `List-Unsubscribe` and the HTML/text footer included.
  It overrides the selected site's `base_live_url` (the default) for this
  occurrence only. Include any public path prefix; trailing slashes are removed.
  The chosen origin must serve `/newsletter/unsubscribe/*` and, with click
  tracking, `/newsletter/c/*` — no route, proxy or alias is added for you.
- The unsubscribe token still belongs to the original contact and leaves the
  original consent audience. That audience and the automation still decide
  transactional status, UTM source and tracking consent: presentation cannot
  enable tracking or remove the unsubscribe link.
- Give `footerMarkdown` absolute links. Snapshot only public identity and safe
  content — no authentication URLs in the context or in frozen placeholders.

The default template receives the original `audience` and `contact`, plus
`locale`, `sendContext`, `audienceName`, `postalAddress` and the rendered
`footer`; a site override must use these variables for the occurrence context to
take effect. The default unsubscribe label is translated into English, French,
German, Dutch and Italian; override translations as usual.

### What a broadcast produces

**Ordinary campaigns**, one per step, scheduled at `occurredAt + delay` and sent
by the same tick. During the delay you can read, edit or cancel them in the
admin; afterwards they report deliveries, unsubscribes and bounces like any
other, and each carries the automation it came from. They are never rewritten:
editing the page afterwards does not change a queued mail.

**One language per campaign.** Seventeen locale versions of an article are
seventeen pages, hence seventeen campaigns under one `recipientWhen`. When the
audience holds contacts in more than one locale, each campaign's segment is
narrowed to the language of its page, so a reader gets the article once. An
audience read in a single language keeps its rule as written. The narrowing is
ANDed onto `recipientWhen` (an `any` group stays whole); writing `locale` into the
rule yourself still works.

It will not:

- **mail a back catalogue** — `activeFrom`, as above;
- **mail the same subject twice** — an automation records the subjects it
  handled, so a missed tick only delays work and a doubled tick writes nothing;
- **mail a dead link** — a page unpublished or deleted before its campaign is
  armed cancels it, and republishing it gets it its mail. Once a step has been
  armed, the remaining steps are cancelled and the subject stays handled.

Not to be confused with [Page Update Notifier](/extension/page-update-notifier),
which mails *you* when content changes.

### Custom trigger sources

Anything your application can watch can start a sequence. Implement
`TriggerSource` and tag the service `pushword.newsletter.trigger_source`: it then
appears in the admin's source list, its vocabulary is validated in the same
field, and steps, delays, segments and reporting work as for any automation.

```php
use Pushword\Newsletter\Trigger\{TriggerSource, TriggerOccurrence};

#[AutoconfigureTag('pushword.newsletter.trigger_source')]
final readonly class CustomerTriggerSource implements TriggerSource
{
    public function name(): string { return 'customer'; }

    /** The vocabulary triggerWhen is written in — your own AbstractCriteria subclass. */
    public function criteria(): string { return CustomerCriteria::class; }

    /** @return list<TriggerOccurrence> */
    public function occurrences(Automation $automation, DateTimeImmutable $now, ?int $limit = null): array
    {
        return array_map(fn (Customer $customer) => new TriggerOccurrence(
            subjectId: $customer->getId(),
            occurredAt: $customer->getFirstOrderAt(),
            placeholders: ['customer.firstName' => $customer->getFirstName()],
            contact: $this->contactOf($customer),   // null broadcasts instead
        ), $this->matching($automation, $now, $limit));
    }

    public function count(Automation $automation, DateTimeImmutable $now): int { /* … */ }

    /** Asked during the delay: a refunded order is no longer worth a mail. */
    public function stillMatches(int $subjectId): bool { /* … */ }
}
```

- **`subjectId` is what the automation remembers having handled.** A subject
  returned twice is dropped, so a source without a `LIMIT` is still safe.
- **`contact` picks the delivery** per occurrence: set, the steps are dripped at
  that person; null, they are broadcast to `recipientWhen`.
- **`occurredAt` starts the clock** — the event's own date, not the tick's, so a
  late tick still mails on time.
- **The automation does the remembering**; your source only exposes the query and
  stays stateless.

Your vocabulary is an `AbstractCriteria` subclass — the base the segment and page
languages extend — so `{"any": [...]}`, the JSON round trip through the admin and
the error messages come for free. Its `FieldRegistry` says how each field
compiles. The admin's condition builder reads `FIELD_OPERATORS` to build rows and
dropdowns, and `DURATION_OPERATORS` to ask for an amount and a unit instead of
`7d`.

The builder, the detail pages and the history show each field and operator by its name
until you translate it, in the `messages` domain: `newsletter.criteria.fields.<field>` and
`newsletter.criteria.operators.<operator>` (`is` and `isNot` for `=` and `!=`).
Name the source itself the same way, with `newsletter.automation.source.<name>`.

To suggest values your application already holds (statuses in use, products
bought), implement `CriteriaSuggestions` for your criteria class and tag it
`pushword.newsletter.criteria_suggestions`:

```php
#[AutoconfigureTag('pushword.newsletter.criteria_suggestions')]
final readonly class CustomerCriteriaSuggestions implements CriteriaSuggestions
{
    public function criteria(): string { return CustomerCriteria::class; }

    /** @return array<string, list<string>> by field name */
    public function suggest(array $hosts): array
    {
        return ['status' => $this->statusesInUse(), 'prop.' => $this->propertyKeys()];
    }
}
```

They stay suggestions: a rule may name a value nobody has yet, so an automation
can be written before what it waits for exists. Without suggestions the builder
offers plain text boxes, validated the same way.

## Link attribution

Set an audience's **analytics source** (`utm_source`, e.g. `newsletter`) and every
link in its mails pointing at one of your own sites carries:

```
https://example.com/article?utm_source=newsletter&utm_medium=email&utm_campaign=260728-janvier
```

`utm_campaign` is the campaign's slug prefixed with the send date as `YYMMDD`, so
a year of campaigns sorts in order. The slug is derived from the subject unless
set; the date is stamped when the campaign is armed (scheduled in March, sent in
April: dated April). Rewording the subject afterwards renames nothing.

Every campaign also carries a permanent `utm_id`. Automations use their own permanent
`utm_id` across all occurrences. `utm_campaign` and `utm_content=step-2` remain
editorial labels: renaming an automation or reordering a step does not change its
`utm_id`. `utm_term` is left unset, since analytics tools report it as the paid-search
keyword. Existing persisted entities derive their first identity from their entity
kind and database ID; entities used before persistence receive a UUID. The identity
is then stored unchanged.

It never touches a link to another domain, a link you tagged by hand, or the
unsubscribe link, and tags nothing while the audience has no source.

A root-relative `/slug` link in a body is made absolute against the site's
canonical base URL before sending.

Attribution is aggregate and records nothing per person; per-reader clicks are
the next section.

## Multi-source campaign index

When an application listens to `CollectCampaignIndex` (below) or configures a default
site filter, **Newsletter → Campaigns** opens a read-only catalogue at
`/admin/newsletter/campaigns`; otherwise it
opens the campaign list. An overridden admin template gets the same route from
`newsletter_campaigns_route()`. Filter by status or subject/audience text; the
source filter and column appear only when an external source is listed.
The native list also offers **Browse by site**, so the catalogue is available without
an external provider. The **Site** filter uses structured `hosts` metadata, never the
audience's display label. Native campaigns use their audience's `mainHost`; external
items may list several hosts. An item matching one host retains all its hosts and its
original report links: filtering does not narrow the population of its statistics.
Missing metadata is explicitly **Unknown site** (`?host=@unknown`).

Set `newsletter.catalogue_default_host: example.org` to open the catalogue with that
site selected. Without configuration all sites are shown. The selection travels in
`?host=example.org`; **Reset** uses `?host=` to clear even the configured default.
Scheduled and sent dates use the editorial timezone; missing values stay unknown.
Use **Create in Pushword** or **Manage in Pushword** for the native campaign editor,
bulk actions and delivery controls. Existing CRUD routes remain available.

An application can add another tool's cached campaign metadata through
`Pushword\Newsletter\Event\CollectCampaignIndex`. Pushword collects all native
campaigns first, without loading their bodies. Each item has an opaque string ID
and a lowercase source identifier (`[a-z][a-z0-9_-]*`); its unique key is `source:id`.
Duplicate keys are rejected, so two tools can both have campaign `42`.

```php
namespace App\EventListener;

use Pushword\Newsletter\Event\CampaignIndexItem;
use Pushword\Newsletter\Event\CollectCampaignIndex;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
final class ExternalCampaignIndexListener
{
    public function __invoke(CollectCampaignIndex $index): void
    {
        $index->add(new CampaignIndexItem(
            source: 'external',
            id: '42',
            subject: 'Autumn news',
            status: 'draft',
            actions: ['Open in source' => 'https://example.org/campaign/42'],
            hosts: ['example.org', 'example.fr'],
        ));
        $index->creationActions['Create in source'] = 'https://example.org/campaign/new';
        $index->notices['external'] = 'Campaign cache last synchronized yesterday.';
        $index->noticeLevels['external'] = 'warning';
    }
}
```

Read your application's cache in the listener, not the provider's API. Always add
an availability notice when that cache is missing, stale or retained after a failed
refresh, including when it contains no campaigns. A missing cache is not evidence
of zero campaigns. Creation links remain visible for empty sources.

Notice strings remain compatible with existing listeners. Optional `noticeLevels`
use `info` (the default, a neutral routine update), `warning` (a missing cache or a
delayed/failed refresh with retained data), or `danger` (an unavailable source without cached data).
The catalogue counts displayed rows against all available rows, not an inferred
remote campaign total. An empty search offers a filter reset; an empty catalogue
offers the connected tools' creation links.

`CampaignIndexItem` also accepts nullable `scheduledAt`/`sentAt` (`DateTimeImmutable`)
and `audience`, plus a list of site identities in `hosts` (empty means unknown).
Unknown status or dates are `null`. Pushword translates its own
statuses (`draft`, `scheduled`, `sending`, `sent`); any other status displays as given,
so pass the label your editors should read. External statuses such as `paused` do not
change Pushword's delivery state machine. Listeners may enrich native navigation through `$index->items['pushword:42']->actions`.
Action labels map to HTTP(S) URLs or root-relative paths, validated after listeners.
For Pushword campaigns, the subject opens the review screen for drafts, scheduled
campaigns and paused campaigns. For campaigns that are sending or sent, it opens
**Statistics**. For external campaigns, the subject opens the first action or appears
as plain text when the list is empty.
Use links to the owning tool and existing reports: this catalogue imports no
content, computes no cross-provider statistics and delegates no sending.
Statistics providers use the separate contract below; a catalogue entry alone does not supply measurements.

## Statistics

Open **Newsletter → Statistics** and filter by date and audience. Use **Report options**
to change the date basis, observation window, click placement or grouping. Detailed
reports compare D+7 and D+30 and mark incomplete windows as provisional. The CSV exports
the current selection with its filters, measurement states and rate calculations.
Dates use `pushword.editorial_timezone` with exclusive end dates.

**Sends in period** selects campaigns by first transport acceptance (completion when
no recipient row remains), and drip messages by attempt date. Results then cover
all observed events, or the selected window after each individual acceptance.
**Events in period** counts only events in that date range, including events on older
sends. Its rates are not computed: its event population differs from its send population.
D+7/D+30 cover `[acceptedAt, acceptedAt + N days)`, bounded by the observation time.
A campaign spanning several days therefore has a separate window for each message.

| Measurement | Definition |
| --- | --- |
| Accepted | Messages accepted synchronously by the configured transport, including ones that later bounce. Queue submission is not acceptance. |
| Confirmed delivery | Messages with an explicit receiving-server acceptance event as their latest observed delivery outcome. These are observed confirmations, not inbox placement or inferred delivery. No confirmations means unavailable. |
| Transport failures | Attempts rejected before transport acceptance. |
| Bounced / deferred | Messages whose latest observed remote outcome is permanent failure / temporary deferral. No outcome is not evidence of delivery. |
| Raw clicks | All recorded clicks, including scanners and unclassified requests. Campaign lifetime counters survive consent withdrawal; windowed results use retained events. |
| Unique contacts | Distinct contacts within each report. Totals sum contact/report pairs; a person appearing in two reports counts twice, not as one globally deduplicated person. |
| Qualified clicks | Clicks classified by an extension as non-automated. Unclassified requests are excluded from this count, not declared human. The classified-click count and method show the extent of qualification. |
| Tracking coverage | Accepted messages instrumented for the selected placement with tracking authorized at send time / all accepted messages. Known consent snapshots are also counted; historical gaps remain not measured. |
| Click rate | Unique raw clicking contacts / the source's declared base. Pushword defaults to accepted messages with tracking authorized; an external source may use confirmed deliveries. Qualified click rate has its own declared base. |
| Click rate / confirmed delivery | Unique raw clicking contacts / confirmed deliveries. This is additional to the source's original click rate; it does not make different tracking populations equivalent. |
| Identified automated / unknown clicks | Known bot signatures and unknown automation status are separate counts. Clicks excluding identified bots include unknown requests and are not a count of proven humans. |
| Bounce / unsubscribe rate | Historical bounces / opt-outs divided by accepted messages. Re-subscribing changes current state, never erases a past opt-out. |

`Metric(0)` means a measured zero; `Metric::notMeasured()` means the observation was
not collected; `Metric::unavailable()` means the source cannot provide it. Unknown
components propagate through totals instead of becoming zero. Rates are recalculated
from summed numerators and denominators, never averaged. Different denominator metrics
make only that total rate unavailable; other measurements remain available.

Unscoped lifetime campaign figures use current cumulative counters and retained
unique-contact totals; `asOf` cannot reconstruct their historical values after consent
withdrawal. Event periods, D+7/D+30 and placement-filtered clicks use dated retained
observations. Legacy counters may contain estimated attribution; new events require
message references. Historical opt-outs already subtracted cannot be reconstructed.

**Audience health today** remains a current subscription snapshot. **Subscription
activity** counts consent events during the selected dates, independently of send
cohorts. Opens, conversions and revenue are not measured. External providers may supply spam complaints; the native provider leaves them unavailable without a collection source.

### Add a statistics source

Implement `Statistics\StatisticsProvider`; autoconfiguration tags it
`pushword.newsletter.statistics_provider`. Read the application's synchronized cache,
honor every `ReportQuery` dimension, and return `Report` objects. The `(source, id)`
pair must be unique; use the provider's original campaign ID, not its title. Do not
return zeroes for unsupported windows, grouping, missing caches or failed refreshes:
return reports with unavailable measurements. Source adapters own their freshness
policy, including reporting an unavailable cached campaign when refresh fails.

```php
use Pushword\Newsletter\Statistics\Metric;
use Pushword\Newsletter\Statistics\Report;
use Pushword\Newsletter\Statistics\ReportQuery;
use Pushword\Newsletter\Statistics\StatisticsProvider;

final class BrevoStatistics implements StatisticsProvider
{
    public function reports(ReportQuery $query): iterable
    {
        // Replace this example with a query of your synchronized campaign cache.
        yield new Report('brevo', '42', 'Autumn news', 'https://app.brevo.com/', null, [
            'accepted' => new Metric(100),
            'delivered' => new Metric(80),
            // Consent coverage is unknown; omit trackedMessages and coverageKnownMessages.
            'clicks' => new Metric(12),
            'clickers' => new Metric(9),
        ],
            rateDenominators: ['clickRate' => 'delivered'],
            observedAt: new \DateTimeImmutable('2026-10-26T08:00:00Z'),
            notice: 'Cached snapshot; refresh delayed.',
            noticeLevel: 'warning',
        );
    }
}
```

Omitted metrics are unavailable. There is no built-in Brevo API client, credential
storage, webhook route or scheduler; a site supplies its own adapter and authentication.
`Report::qualificationMethod` and `trackingScope` describe each source's actual rules.

`rateDenominators` overrides individual rates with a name from `Report::METRICS`;
`null` makes only that rate unavailable. Omitted entries retain Pushword's defaults
in `Report::RATES`. `rate()` also returns `numeratorMetric` and `denominatorMetric`,
shown beside each fraction and exported as `<rate>NumeratorMetric` and
`<rate>DenominatorMetric`. A zero denominator remains not measured.

`observedAt` is the optional timestamp of the source snapshot, independently of the
campaign date and query `asOf`. Optional plain-text `notice` and `noticeLevel`
(`info`, `warning`, `danger`; default `info`) describe freshness or availability.
The adapter chooses the level; Pushword does not infer freshness from a clock.
List and detail show this metadata; CSV appends `observedAt`, `notice`, `noticeLevel`
and rate metric names after existing columns. Totals do not invent a shared snapshot
date or merge source notices; each row retains its source metadata.

### Prove native delivery coverage

Native receiving-server notifications are confirmed facts, not proof that every
callback was collected. A measured `Metric(value, state, complete: false)` retains
its observed lower bound; the UI marks it with ≥ and CSV appends `<metric>Complete`.
Rates require complete numerators and denominators. Incomplete native delivery
coverage leaves `deliveryRate` and rates based on delivered messages unavailable.

A site collector may listen to `Event\QualifyDeliveryCoverage(messages, query)`.
Its readonly inputs contain the native message cohort and full `ReportQuery`;
mutable `complete` defaults to false, with optional `observedAt`, `notice` and
`noticeLevel` (`warning` by default). This event is dispatched **before** delivery
events are loaded. Set `complete = true` only after proving the collection start,
watermark and gap/ACK state cover every selected attempt and observation window.
Publish the durable collection boundary as `observedAt`; native delivery events
are bounded by that timestamp, while click observations keep the query's own bound.
A positive confirmation
alone is never such proof. Campaigns missing send-ledger references cannot become
complete through this hook. With verified complete coverage, a true zero remains
measured zero. Existing providers and two-argument `Metric` calls remain compatible.

### Reuse the message observation aggregator

`Statistics\ObservationAggregator` shares the native counting and window rules without
requiring native `Campaign`, `Contact` or Doctrine entities. Providers select the report
cohort and pass `ObservedMessage(reference, recipientKey, attemptedAt, acceptedAt,
trackingAllowed, transportFailed, events, trackingScopes)` DTOs. References, recipient
keys and send dates may be null; never invent them from a campaign name or collection
time. `recipientKey` may be an opaque source-scoped key rather than an email address.

Events are `ObservedEvent(kind, occurredAt, automated, qualificationMethod, scope,
linkId, url)`. Kinds: `delivered`, `deferred`, `bounced`, `click`, `unsubscribed`,
`complaint`. Scope defaults to `unknown` for external observations. System-link clicks
are excluded. Known attempt references must occur once in the selected cohort.

Call `metrics($messages, $query, new ObservationCoverage($completeMetrics))`.
The coverage map is per measurement and per query; absent keys mean unavailable.
A verified observed zero remains zero. For example, a callback source can prove
`clickers => true` while leaving `clicks => false` when exact replay detection is
impossible. The aggregator does not deduplicate similar click events: two identical
clicks in one second can be genuine separate clicks. Adapters authenticate callbacks,
handle retries and establish completeness before enabling each metric.

Relative windows need actual source send dates. Real dated legacy events may remain
measurable for lifetime reports without fabricating a send date; send volumes and
relative windows remain unavailable. Unknown recipient identities invalidate unique
counts. Conflicting latest delivery outcomes with equal timestamps stay unavailable,
not ordered by callback arrival. Providers must also detect collection gaps; no
aggregator can recover missing past callbacks.

`ReportQuery` appends optional `clickScope` (`body`, `navigation`, `footer`, `unknown`,
or null for all). It filters clicks while send and delivery volumes retain their
cohort. Unknown placement cannot become zero body/footer clicks. Native tracking
coverage uses each message's send-time `trackingScopes` and consent snapshot; an old
body-only send was not instrumented for footer clicks.

`links($messages, $query, $coverage)` returns `LinkReport(url, linkId, scope, clicks,
clickers)` with independent `Metric` states. Pass it as optional `Report::links`; native
and external detail pages render the same table. Groups retain `(scope, linkId, url)`,
so an edited destination does not rewrite past CTA results. Only HTTP(S) destinations
become navigable; other values remain escaped text. The 1.0.81 CSV prefix is retained;
new metrics, rates and the placement selection are appended after its columns.

### Delivery events and precise attribution

Each campaign or drip attempt persists a `DeliveryMessage` before sending: permanent
reference, signed RFC Message-ID, transport-returned ID, attempt and acceptance dates,
transport failure, consent snapshot, campaign or automation, stable step and occurrence.
The signed click payload and unsubscribe URL carry this reference. Only messages with
this ledger entry also carry `X-Pushword-Newsletter-Message: <reference>`; DOI and
unrecorded test emails do not. Transport adapters may use it to correlate a queue ID
without treating every signed legacy Message-ID as a recorded campaign send. SMTP Message-ID
is retained separately because a provider may replace the transport-returned ID.

Authenticate a provider webhook in your adapter, resolve its ID to the stored
`DeliveryMessage::reference`, then call `Delivery\DeliveryEventRecorder::record()` with
`DeliveryNotification(source, eventId, messageReference, kind, occurredAt, reason)`.
Kinds are `DeliveryEventKind::RemoteAccepted`, `Deferred`, and `Failed`. A temporary
report never suppresses the contact. Permanent failure does. The recorder persists
remote and collection timestamps and the reason, deduplicates `(source, eventId)`
with a database constraint and applies permanent failures transactionally. Reports
order outcomes by event time, so late-arriving earlier events do not replace later ones.
A replay returns `false`; an unknown message reference throws `InvalidArgumentException`.
The bounce mailbox resolves signed Message-IDs to precise sends when available.

`ContactManager::unsubscribe()` and `markBounced()` accept an optional `DeliveryMessage`
third argument. It must belong to the contact. New unsubscribe URLs supply it, including
the POST confirmation and one-click header. Old links and manual actions without a
reference remain unattributed. Exact subscription events store their
message relation; re-subscription leaves those events and campaign counters intact.

### Qualify automatic clicks

Listen to `Click\QualifyClick`, dispatched only after consent checks. Inspect its
`request` and signed `payload`, then set `automated` (`true` scanner, `false`
non-automated, `null` unknown) and a versioned `method` string.
The optional built-in `newsletter.bot_click_qualification: true` classifier flags
known automated user agents and records `known-user-agent/v1`. It is disabled by
default and never calls ordinary browsers human. A site's explicit classification
is preserved. Existing `filteredClicks` / `filteredClickers` still count only
`automated === false`. New `clicksWithoutKnownBots` / `clickersWithoutKnownBots` count
requests not identified as automated, including unknown ones, only when a qualification
method was actually applied. `automatedClicks` and `unclassifiedClicks` keep those
populations visible. Every recorded event retains that decision and method; raw and qualified
counts are exposed separately. Unclassified events are never silently treated as human.
Withdrawal still stops recording and purges personal click records; qualification does
not bypass either consent gate or track system/unsubscribe links. Navigation/footer
links additionally require the explicit scope configuration below.

## Click tracking

Off by default. Attribution answers "which campaign brought the traffic" with no
redirect and nothing stored per person; click tracking answers "which contact
clicked which link", which is personal data. So it needs **two consents**, and
the second is never inferred from the first:

1. **The audience's switch** — `clickTracking`, false by default, editable in the
   admin and over the API. It says the site is willing to track, not that anybody
   agreed.
2. **The contact's own dated consent** — `clickTrackingConsentAt`, a datetime
   because the date is what you must produce if the logging is questioned.
   Collect it however your site likes (a checkbox in its client area, under its
   own privacy policy) and write it over `PATCH /api/newsletter/contact/{id}` or
   on the contact's admin form. Turning the audience switch on tracks nobody
   until each contact's consent is written.

The bundle offers one collection point of its own: **the double opt-in mail**.
When the audience tracks, the confirmation mail states the purpose in one muted
line and carries two links — *confirm* as the button, *confirm (anonymized
links)* below it. Both confirm the subscription; only the first also records the
consent, and only for a navigation the browser attributes to a person
(`Sec-Fetch-User`, as for unsubscribe), so a mail scanner following every link
cannot consent on the reader's behalf. A site overriding
`confirm.email.html.twig` keeps a single button until its template renders
`confirmTrackingUrl` (null when the audience does not track).

With both gates open, body links in that contact's mails — campaigns and drip
steps — are rewritten through `GET /newsletter/c/{payload}`, which records the
click (contact, campaign or step, destination, time) and answers `302` to the
destination. With either gate closed, links stay exactly as written, `utm_*`
included.

- **Body-only by default.** `newsletter.click_tracking_scopes: [body]` preserves
  the original scope. Add `navigation` and/or `footer` explicitly to instrument
  those roles on future sends. The message retains that scope snapshot; changing
  configuration does not relabel earlier sends.
- Custom HTML templates mark anchors with `data-newsletter-scope="body|navigation|footer|system"`
  and optional `data-newsletter-link-id="trip-main"`. Built-in Markdown headers and
  footers receive their known role automatically. Unmarked custom-template links
  stay excluded; `system`, unsubscribe/confirmation URLs and explicit exclusions
  are never rewritten or UTM-tagged.
- Newly tracked links without an explicit CTA ID receive a deterministic ID based
  on scope, destination and that destination's occurrence in the rendered segment.
  Identical URLs in two buttons remain distinguishable. Explicit IDs take priority;
  old signed payloads retain body scope and a null CTA ID, never a backfilled identity.
- **UTM tagging runs first**, so the recorded and redirected URL is the tagged one.
- The plain-text part keeps its links as written.

The payload is signed with an HMAC on the kernel secret, so the endpoint is not
an open redirect: a signature that does not verify answers `404`.

**Withdrawal is one write.** Setting `clickTrackingConsentAt` to null, over the
API or by clearing it in the admin, purges every click recorded for that
contact; deleting the contact does too. Links already in their inbox keep
redirecting, since both gates are checked at click time, but stop recording.

Reported:

- per campaign, next to sent, failed, unsubscribed and bounced — on the admin page
  and in the API `stats`;
- per reader, as a clicks column on the campaign's **Recipients** ledger;
- per link in `GET /api/newsletter/campaign/{id}` as `clicksByUrl`: clicks and
  distinct readers;
- for a drip step, against the automation and the step's position.

## Custom properties

Anything the site knows about a person — `lastBoughtProduct`, `plan`, `city` —
lives in `customProperties` and is readable from a segment as `prop.<key>`. Write
them from the API: a `PATCH` merges rather than replaces, and a `null` value
removes a key.

## Campaign preflight

The campaign review page shows blocking errors and suggestions. The same
`CampaignPreflight` runs for admin, API and CLI sends, scheduling, and again when
the tick arms a due campaign. It checks audience, subject and body in every
authored language, rendered link destinations, the marketing unsubscribe link,
sender availability and referenced blocks. Block checks receive the requested send
date. Long subjects are suggestions. URL checks validate syntax without requesting
remote pages. A blocked send returns the campaign to draft, preserves its planned
date and records `sendIssues`. Correct it and choose Send again. Other due campaigns
continue; the tick report includes `blocked`.

`GET /api/newsletter/campaign/{id}/check` returns `issues` without sending. Send
and schedule return HTTP 422 with the same issue structure when blocked. CLI
send exits unsuccessfully with structured issues in agent mode. Each issue has
`code`, `message` (translation key or plain text), `field`, `severity` (`error` or
`warning`), and nullable `locale` and `block` labels. Warnings do not block sending.

Subscribe to `Pushword\Newsletter\Event\CheckCampaign` to add business checks.
The event exposes the campaign, effective contents per locale and untracked HTML;
append `CampaignIssue` objects to `issues`. Checks must be read-only and must not
send mail. An exception blocks sending. Once authorized, delivery fields are
read-only in the admin; cancel a schedule before editing it.

## Campaign sender profiles

Configure the identities editors may select. Leaving `senderProfile` null uses
the audience sender. A selected profile supplies From, Reply-To and an optional
signature consistently in live preview, tests and delivery. It does not change
the audience, eligibility, tracking consent, system links or unsubscribe rules.

```yaml
newsletter:
  sender_profiles:
    editorial:
      label: Editorial team
      from_email: news@example.org
      from_name: Example editorial team
      reply_to: editor@example.org
      signature_markdown: '**The editorial team**'
```

`reply_to` defaults to the audience Reply-To. A null/omitted signature keeps
the audience signature in personal layouts; other layouts add no signature by
default. An explicit empty signature removes it. The API accepts the configured
id in `senderProfile`, never arbitrary From fields. Removing a selected profile
blocks a draft or scheduled campaign until another identity is selected.

### Reply-To of one campaign

**Reply-to**, below the sender profile, sets where answers to this campaign go.
Left empty, the field shows the address in effect: the sender profile's, else the
audience's, else the From address. Test sends and delivery use the same address,
and duplicating a campaign keeps it. The API reads and writes it as `replyTo`;
`null` returns to the inherited address. It is locked once delivery is authorized,
including while a campaign is paused.

## Reusable email blocks

**Newsletter → Reusable blocks** stores named groups of text, images, links,
quotes and signatures. Button and Button outline links use inline email styles.
In the campaign block editor, insert **Reusable block**, select a source and search.
Edit the inserted Markdown copy and check the live email preview.
**Save a copy to the library** creates a separate
library entry. **Refresh from source** explicitly replaces that copy after
confirmation. Editing or deleting a library entry never changes existing copies.
Duplication retains the references, parameters, order and manual edits.

On a saved library block, **Ctrl+S** (**Cmd+S** on macOS) saves the form in place.
Use **Collaborative mode** to work on its Markdown body with other editors.
The form refreshes in place under the same conditions as a campaign draft.
Agents join the same session at `POST /api/newsletter/block/{id}/draft`, using
the [campaign draft protocol](#saving-and-co-editing).

The campaign stores a fenced `newsletter-block` JSON object with `provider`,
`reference`, `label`, `parameters` and the authored `markdown`. `BlockMarkup::encode`
creates it in PHP; `blocks` reads references and `expand` yields the saved content.
HTML and plain text expand the same copy before personalization. No Twig is
executed and no provider is silently refreshed while rendering or sending. The
saved campaign therefore retains what was selected and edited. Nested or malformed
blocks block sending.

### Add a content provider

Implement `Pushword\Newsletter\Block\BlockProviderInterface` in an autoconfigured
service; its `pushword.newsletter.block_provider` tag is automatic. The methods are:

- `type()` gives a unique stable storage key; `label()` gives its display name or translation key.
- `search($query, BlockContext $context)` returns at most 25 `BlockContent` matches.
- `resolve($reference, $parameters, $context)` returns the current content or null when unavailable; used only for explicit refresh.
- `check(BlockContent $saved, $context)` returns `CampaignIssue` diagnostics for the saved selection. Check existence, eligibility and required parameters here; do not overwrite `$saved->markdown`.

`BlockContext` carries the audience host, locale and planned send date.
`BlockContent` carries the stable reference, label, email Markdown and parameters.
Return email-safe Markdown, with simple text, images and links, instead of web
components requiring scripts, widgets or arbitrary Twig. Apply site and locale
visibility in search, resolve and check. Treat parameters as untrusted input.

For example, a site's catalogue provider can resolve a product's stable id in
`check()` and return `new CampaignIssue('product.unavailable', 'This product is no
longer available.', 'bodyMarkdown')` when it is missing or unavailable at
`$context->scheduledAt`. The issue is shown beside that block and language. The
`library` provider deliberately permits deleted originals because its copies are
independent. Travel selection rules and catalogue queries belong in site providers,
not in the newsletter bundle.

## Sending

`pw:newsletter:tick` is stateless and idempotent. Each run, under a lock:

1. asks every enabled automation's source what newly happened, and starts a
   sequence for each — an enrollment, or a campaign per step;
2. cancels the campaigns whose subject no longer deserves them;
3. arms scheduled campaigns whose date has passed;
4. drains pending recipients at the cadence;
5. sends the drip steps that are due;
6. processes the optional [SMS queue](#sms-alternative-with-smsgate) and checks
   for delivery reports independently of the send budget.

Triggering comes first, so something whose delay has already elapsed goes out in
the run that noticed it.

The cadence is **seconds between two mails**: `rateSeconds` on the audience (30
by default), which a campaign may override. Each tick uses the last mail actually
sent to resume the campaign at the right rate after the previous run. A
minutely cron at 30 s sends two mails per run.

`--batch` caps the emails and SMS one run may send (default 50, set by
`newsletter.send_batch`). It only matters when catching up: after an outage, the
elapsed time would allow hundreds at once, and the cap keeps a resumed campaign
from becoming a burst.

```shell
php bin/console pw:newsletter:tick
php bin/console pw:newsletter:send 12    # authorize delivery at its planned date, or now
```

The transport is the site's own `MAILER_DSN`: each site owns its provider and its
reputation.

Before a pass sends anything, it opens an SMTP session with that server. If the
server is stopped, busy or refuses the credentials, the pass logs an error and
sends nothing: recipients stay pending, drip steps stay due, and
`PrepareAutomationDelivery` is not dispatched. The next tick asks again. Only an
`smtp://` or `smtps://` transport can be asked; any other one counts as ready.

A connection lost while a mail is being sent does not tell whether the server
kept it. That mail is marked failed and never sent again, and the pass stops
there. The same goes for a pass killed between handing a mail over and saving the
answer: the next one marks the mail `interrupted`, or sent when the server had
accepted it.

## Bounces

### Direct SMTP refusals

The campaign records a direct transport refusal as a failed attempt. A temporary
SMTP reply alone leaves the contact subscribed. For `450 4.1.2` with
`Domain not found`, schedule a separate DNS check so that a slow resolver
cannot delay delivery. The same command covers earlier campaign failures.

```shell
php bin/console pw:newsletter:recheck-domains --dry-run
php bin/console pw:newsletter:recheck-domains
```

```cron
15 3 * * * cd /path/to/app && php bin/console pw:newsletter:recheck-domains
```

Both modes query Google and Cloudflare over HTTPS with the domain alone.
The preview reports contact counts without writing to the database.
Neither mode reads a mailbox or sends mail.

The last attempt must be at least 24 hours old. Its signed message ID must
still match the subscribed address and no later consent event may supersede
it. Both resolvers must agree that the domain does not exist or cannot receive
mail. Without MX, either an A or an AAAA record can provide a destination
([SMTP routing](https://www.rfc-editor.org/rfc/rfc5321#section-5.1)).
A single [null MX](https://www.rfc-editor.org/rfc/rfc7505#section-3) explicitly
refuses mail. Timeouts and conflicting replies leave the check open for the
next run. A recovered domain closes the check.

A confirmed failure marks the affected subscription as bounced with source
`smtp-domain`. The contact, original campaign failure and diagnostic remain
available. Other contacts on the same domain are unaffected.

### Reports received after acceptance

If the relay accepts the message and delivery fails later, the report goes
to the **envelope sender**, which differs from the `From:` readers see.

Point the envelope at a mailbox nobody reads by hand, and read it from cron:

```yaml
# config/packages/mailer.yaml
framework:
  mailer:
    envelope:
      sender: bounce@example.com

# config/packages/pushword.yaml
newsletter:
  bounce_maildir: /home/user/mail/example.com/bounce
```

```shell
php bin/console pw:newsletter:bounces --dry-run   # what it would drop
php bin/console pw:newsletter:bounces
```

```cron
0,15,30,45 * * * * cd /path/to/app && bin/console pw:newsletter:bounces -q
```

On a shared host this needs nothing else: a bounce is a file in a maildir — no
extension, webhook or credentials. `--maildir=<path>` reads another maildir than
the configured one.

### When the mailbox is not on this machine

When the app runs on a VPS or in a container and the mail at a provider, the
mailbox is only reachable over IMAP:

```shell
composer require webklex/php-imap
```

```yaml
newsletter:
  bounce_imap_dsn: '%env(NEWSLETTER_BOUNCE_IMAP_DSN)%'
```

```dotenv
NEWSLETTER_BOUNCE_IMAP_DSN=imaps://bounce%40example.com:secret@imap.example.com:993/INBOX
```

The folder is optional and defaults to `INBOX`; `imap://` on port 143 uses
STARTTLS. Percent-encode the credentials — generated passwords often contain `@`
or `/`.

Parsing and rules are the same as for a maildir. Instead of moving a message to
`cur/`, the command sets `\Seen` and searches `UNSEEN` on the next run.

- **Set `bounce_maildir` or `bounce_imap_dsn`, never both.** The command refuses
  to run with both; the check happens at run time because an `%env()%` DSN is
  still an unresolved placeholder when the container builds.
- **Nothing else may read that mailbox.** Anything that marks messages seen, a
  webmail session included, hides them from the command.

Unlike the maildir, which reads only the first 64 KB of each message, IMAP
fetches the whole message; only the parsing is bounded.

### What the command does with what it reads

- It parses the `message/delivery-status` part, never the human-readable one.
- It acts only on reports about a message this site sent — see
  [below](#only-reports-about-mail-this-site-sent).
- It acts on **permanent failures only** (`Status: 5.x.x`); a 4.x.x is a
  temporary failure the next retry may get through.
- An address on several audiences leaves all of them: the server refused the
  address, not a list.
- A bounce for somebody on no list is counted and reported, never acted on (the
  mailbox also collects failures of the app's other mail).
- A message it has read is moved to `cur/` with the seen flag, or flagged `\Seen`
  over IMAP, so the next run skips it. One that cannot be marked is only counted;
  reading it again is harmless.

### Only reports about mail this site sent

The bounce mailbox is published in every newsletter's `Return-Path` and accepts
mail from anyone. Anybody can write a `multipart/report` naming
`Final-Recipient: someone@example.com`, and acting on it would let anyone remove
anyone, permanently, since a bounce is never undone.

So a report must identify **which message** failed, and that message must be one
this install issued. Every newsletter goes out with its own `Message-ID`:

```
Message-ID: <nl.<nonce>.<signature>@example.com>
```

The signature is an HMAC of the nonce and the recipient's address, keyed on
`APP_SECRET`. A delivery report returns a copy of the failed message — whole as
`message/rfc822`, or headers only as `text/rfc822-headers` — and a
`Final-Recipient` is honoured only when one of the ids in that copy verifies for
that same address. Nothing is stored. Forging one needs the secret or a mail
really sent to that address, and reusing a genuine bounce for another address
fails because the signature names the recipient.

A report that proves nothing is counted as `unverified` and ignored. Watch that
number; it has two causes:

- somebody is forging reports against your list, or
- your relay returns no copy of the failed message (RFC 3464 only recommends
  it), in which case no bounce is ever acted on. `--dry-run` on a mailbox with
  real bounces tells you which.

### Hearing about it

`--notify=ops@example.com` mails the summary **only when something moved** — at
least one address dropped or one permanent failure recorded — so a run every
fifteen minutes does not train anyone to filter it. `--dry-run` never mails.

The sender is `notification_email_from`, falling back to `noreply@<host>`.

A bounced contact is terminal: `resubscribe()` refuses to revive one; only a new
explicit opt-in does.

## API

Available when `pushword/api` is installed, under the same token authentication,
and self-describing at `/api/docs`.

```
GET    /api/newsletter/audience?host=
POST   /api/newsletter/audience
GET    /api/newsletter/audience/{slug}  # includes contact counts per status
PATCH  /api/newsletter/audience/{slug}
DELETE /api/newsletter/audience/{slug}  # refused while it holds contacts

GET    /api/newsletter/contact?audience=&status=&tag=&segment=&q=
POST   /api/newsletter/contact          # upsert on (audience, email)
GET    /api/newsletter/contact/{id}
PATCH  /api/newsletter/contact/{id}     # customProperties are merged
DELETE /api/newsletter/contact/{id}
POST   /api/newsletter/contact/{id}/unsubscribe
POST   /api/newsletter/contact/{id}/bounce

GET    /api/newsletter/campaign?audience=&status=
POST   /api/newsletter/campaign
GET    /api/newsletter/campaign/{id}/check  # structured preflight issues
GET    /api/newsletter/campaign/{id}    # includes estimatedRecipients while draft, clicksByUrl once sent
PATCH  /api/newsletter/campaign/{id}    # drafts only
POST   /api/newsletter/campaign/{id}/draft  # shared Markdown editing
DELETE /api/newsletter/campaign/{id}
POST   /api/newsletter/campaign/{id}/duplicate  # creates a draft copy
POST   /api/newsletter/campaign/{id}/schedule
POST   /api/newsletter/campaign/{id}/send
POST   /api/newsletter/campaign/{id}/test

GET    /api/newsletter/automation?audience=&enabled=
POST   /api/newsletter/automation
GET    /api/newsletter/automation/{id}  # includes progress, subjects waiting and reach
PATCH  /api/newsletter/automation/{id}
DELETE /api/newsletter/automation/{id}
```

To update or delete a campaign, copy its `ETag` (also `revision` in the
response body) to `If-Match`, including the quotes. A missing header returns
`428`. If the campaign has changed, `409 revision_mismatch` includes the
latest campaign in `current` and its revision in `current_revision`.
Review the latest campaign before retrying with that revision. A successful
update returns the new revision.

`POST /contact` follows the audience's double opt-in rule; `"status":
"subscribed"` skips the confirmation, for importing a base that already
consented.

The `segment` query parameter takes the same JSON criteria as a campaign, so an
external system can count an audience before asking for a send.

`POST /contact` checks every field before writing: a `400` or a `422` leaves
nothing behind, neither a contact nor a confirmation email. A new `phone` clears
`smsConsentAt`, unless the same request carries the consent given for it.

An automation carries its whole sequence: `steps` is an array in sending order,
and sending it again replaces the sequence. `activeFrom` defaults to the moment
of creation here too.

Each step has a `utmId`, which its clicks and deliveries are reported under. Send
it back to keep those statistics when you add, remove or reorder steps. Without
it, a list of the same length keeps the identities in place, so correcting a text
needs nothing more; any other list starts new ones. Contacts already in the
sequence continue at the same position in the new list.

`source` decides which vocabulary `triggerWhen` is validated against, so a
request changing both must send the source. An unknown source, or a rule in the
wrong vocabulary, is a `400` naming which of the three rules was wrong.

A `GET` reports `waiting` (subjects the source has right now), `matchingContacts`
(what `recipientWhen` reaches), `handled` and the enrollment `stats`. Deleting an
automation drops its enrollments and markers but keeps the campaigns it produced.

An audience's `mainHost` must be a configured Pushword host (an unknown one would
fall back to the default site and link to another brand); an alias is stored as
its main host. The slug is set once: renaming belongs to the admin, where the
templates quoting it can be fixed at the same time. Deleting an audience that
still holds contacts is refused, here and in the admin, since the cascade would
drop their consent records.

## Posting the form yourself

The endpoint behind `newsletter_form()` is public and takes an ordinary form
post, so your own front end (a React island, a static site's markup) can
subscribe directly:

```
POST https://example.com/newsletter/subscribe
```

| field | |
|---|---|
| `email` | required |
| `audience` | required — one slug, or `audiences[]` to subscribe to several at once |
| `name` | optional, substituted as `%name%` |
| `interests[]` | tags to attach; only values the audience declares survive |
| `locale` | defaults to the current site's |
| `source` | where the form sits; defaults to the referer's path |
| `website` | the honeypot — render it hidden, never fill it |
| `_token` | required unless `newsletter_csrf_protection` is off — read it from `GET /newsletter/form?audiences=<slug>`. It is self-contained: no cookie to carry back, and it works from any origin |

The response is an HTML fragment, not JSON (override `alert.html.twig` to
restyle it). Read the status rather than the body: `200` subscribed or awaiting
confirmation, `400` a missing audience or a malformed address, `403` a missing or
stale token, `404` a slug that matches nothing, `422` the confirmation mail could
not be sent (often a typo in the address), `429` the rate limit.

To expect while testing:

- **Ten subscriptions per hour per IPv4 address or IPv6 /64.** The endpoint is public, cross-origin and
  sends mail; without a ceiling it would deliver confirmation mails to any
  address an attacker chooses.
- **One confirmation mail per address and list every ten minutes, five a day.**
  Beyond that, the submission gets the usual "click the link we just sent you"
  answer, and no new mail.
- **A filled honeypot gets the success response** and creates no contact, so a
  prober cannot tell rejected from accepted. A form whose hidden field your own
  JS fills will silently subscribe nobody.

Posting from another origin requires that origin to be allow-listed (below).

## Configuration

```yaml
newsletter:
  send_batch: 50
  bounce_maildir: /home/user/mail/example.com/bounce
  # or, when that mailbox only exists on a remote server:
  # bounce_imap_dsn: '%env(NEWSLETTER_BOUNCE_IMAP_DSN)%'
  inboxes: {} # see "Write a newsletter by email"
  newsletter_possible_origins: 'https://example.com https://www.example.com'
```

`bounce_maildir` is the maildir `pw:newsletter:bounces` reads — the mailbox
`framework.mailer.envelope.sender` points at. Null by default, which leaves the
command nothing to read. `bounce_imap_dsn` reads the same mailbox over IMAP (see
[Bounces](#bounces)); set one or the other, never both.

`newsletter_possible_origins` is the space-separated CORS allow-list for the
subscribe endpoint — a statically generated site posts to the origin where PHP
runs. It falls back to `conversation_possible_origins`.

Templates are overridable per site under `/newsletter/`: `form.html.twig`,
`email.html.twig`, `confirm.email.html.twig`, `layout.html.twig`,
`confirmed.html.twig`, `unsubscribe.html.twig`, `unsubscribed.html.twig`,
`resubscribed.html.twig`, `unknown.html.twig`, `alert.html.twig`,
`approval.html.twig`, `approval.email.html.twig`, `approval.email.txt.twig`.

Override `confirmed.html.twig` first: the reader landing on
`/newsletter/confirm/{token}` just clicked your mail, and the default page offers
one sentence. Give them a next step — a `pages_list()` of what to read first, a
call to action, what the site sells.

## What it deliberately does not do

- **No open tracking.** A pixel fetch says "the mail was rendered", not
  "somebody read it", and a reader cannot meaningfully refuse it. Click tracking
  ([above](#click-tracking)) is off per audience and records nobody without their
  own dated consent. Every campaign records deliveries, failures, unsubscribes
  and bounces regardless; `utm_*` parameters stay the no-consent path, read in
  aggregate by your site's analytics.
- **No provider webhook ingestion.** Pushword records bounces through
  `pw:newsletter:recheck-domains`, `pw:newsletter:bounces` (see
  [Bounces](#bounces)), or a POST to
  `/api/newsletter/contact/{id}/bounce`. A provider's feedback channel (SES→SNS,
  a Mailgun or Postmark webhook) needs an adapter that does not exist yet.
  Complaints (FBL) are not ingested.
- **No `OR` between the two sides of a broadcast.** `triggerWhen` selects
  subjects, `recipientWhen` selects contacts, and a broadcast is their product
  (implicit `AND`). An `OR` would be a condition on a (page, contact) pair, which
  no nesting on either side expresses. "This content to that audience, that
  content to this one" takes two automations today, and double-mails a contact in
  both segments: `TriggerLog` is unique on (automation, subject). Fixing it needs
  either a record keyed on (subject, contact) or an automation holding several
  (triggerWhen, recipientWhen) pairs with deduplicated recipients; neither is
  built.
- **No `stopWhen` on a broadcast.** It would mean "drop this contact from the
  remaining steps", which `recipientWhen` already does at each arming.
