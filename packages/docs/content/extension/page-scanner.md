---
title: 'Page Scanner - Find broken links and content issues'
h1: Page Scanner
publishedAt: '2025-12-21 21:55'
toc: true
---

Find dead links, 404, 301 and more in your content (command line or admin).

## Install

```shell
composer require pushword/page-scanner
```

## Usage

### Command line

```shell
php bin/console pw:page-scan              # scan all hosts
php bin/console pw:page-scan localhost.dev # scan a specific host
php bin/console pw:page-scan --skip-external  # skip external URL checks
php bin/console pw:page-scan --recheck        # re-check every external URL
php bin/console pw:page-scan --limit=100      # stop after 100 errors
php bin/console pw:page-scan --workers=1      # scan in a single process
php bin/console pw:page-scan --check-unpublished  # also report links to unpublished pages
```

A scan runs to the end unless `--limit` says otherwise — the admin and the API never
pass it. An [ignored](#ignoring-a-finding) error does not count toward the limit.

An external URL's verdict is cached (`external_url_cache_ttl`, 24 h; failures 1 h).
`--recheck` drops the cached verdicts — after fixing a batch of links, or after a scan
that ran without a working connection.

### Parallel scan

From 100 pages up, a scan is split over several processes: as many as the CPU, the
free memory and `max_workers` (4 by default) allow. The report and the link graph are
the same as those of a single process, in the same order. `--workers=N` asks for a
number, still capped by `max_workers`; `max_workers: 0` leaves only the CPU and memory
limits, and `max_workers: 1` keeps every scan in one process. A scan with a `--limit`
always runs in one process, since it stops at the first error past it.

### AI agents

When the command detects it is running inside an AI agent (Claude Code, Cursor,
Gemini CLI, Codex, …, via the same environment variables as `laravel/agent-detector`),
it drops the progress bar, colors, PID, timing and memory lines and emits a single
compact JSON document instead — issues grouped per page, ignored errors filtered out:

```json
{"tool":"pw:page-scan","result":"failed","pages_scanned":42,"pages_with_errors":1,"errors":2,"issues":[{"page":"localhost.dev/about","errors":[{"code":"link-not-found","message":"`/old-page` not found"},{"code":"link-anchor","message":"`#missing` target not found"}]}],"duration_ms":1280}
```

Each finding carries its [error code](#ignoring-a-finding) next to the message — the
code is what an ignore rule matches, so nothing has to be guessed from the wording.

Detection is automatic; force it either way with `--format=agent` (JSON) or
`--format=text` (human output). The admin UI always uses text.

### Admin

The scanner is in the admin menu. It shows the cached results, and rescans when they are
older than `min_interval_between_scan`.

### API

With the [API extension](/extension/api) installed, the same scan is available over REST at
`POST/GET /api/page-scan` (background dispatch + polling) for scripted and agent workflows.

{id=link-graph}
## Link graph

While it renders every page, the scan also records which pages link to which, at no extra
cost. `pw:link:graph` reports it:

```shell
php bin/console pw:link:graph                    # every page: inbound, outbound, depth
php bin/console pw:link:graph example.com        # another host
php bin/console pw:link:graph --page=about       # one page, with its inbound sources
php bin/console pw:link:graph --orphans          # only orphans, exit code 1 if any
```

A link graph is always scoped to **one host**: omitting the argument means the first
configured site, not all of them. An inbound link from *another* host is not counted, so
a page linked only from another locale reads as an orphan.

The command never renders anything itself: it reads the snapshot the last scan left
in `var/page-scan-graph--<host>`, and runs `pw:page-scan` synchronously when there is
none. An all-hosts `pw:page-scan` writes one snapshot per host, so scanning
everything then reporting one site never re-renders.

### Staleness

The command rebuilds a stale graph rather than report it. Each snapshot records how many
pages were published and when the last one was edited; add, edit or delete a page and the
next `pw:link:graph` re-runs the scan. Leave the content alone and it reports instantly,
however old the snapshot is. (A page's inbound count changes when **other** pages are
edited, so the snapshot's age alone says nothing.)

Two changes move no timestamp and no count, so they slip through: editing an
unpublished draft (correctly — it is not in the graph), and swapping one page for
another within the same second. `pw:page-scan` refreshes everything either way.

Over the API the rule is inverted, because `GET /api/link-graph` cannot render: it
returns the graph with `stale: true` and a `triggerUrl` to `POST /api/page-scan`,
and leaves the decision to the caller.

Like the scan, it emits compact JSON to AI agents and honours `--format`
(see [agent output](/agent-output)). With the [API extension](/extension/api),
`GET /api/link-graph` returns the same report.

### What counts as a link

Only crawlable `<a href>` links — what a crawler can follow:

| Rendered as | In the graph |
|---|---|
| `<a href="/slug">` | yes |
| `link('anchor', page)` → `<span data-rot="…">` | no — obfuscated, has no href |
| a link to an unpublished page → `<span data-status="unpublished">` | no — hidden at render time |
| `src`, `data-img`, `data-bg` | no — those are assets, not links |
| links to media, static files or dead slugs | no — the target is not a page |
| a link from or to a `noindex` page | no — see below |

Navigation and footer links **are** counted: they inflate only the few pages every
template links to (home, contact, legal), without reordering the others.

### What counts as a page

The graph is the **indexable** graph — the corpus `pages_list()` builds by default.
A `noindex` page is scanned like any other (its links still get checked), but it is
kept out of the graph on both sides:

- **As a target**, because it is an orphan by design (a search page, a checkout): an
  `--orphans` gate listing them would be red forever.
- **As a source**, because its links are not editorial: a `noindex` search page listing
  most pages would add +1 to nearly every inbound count, hiding the real orphans.

Redirections are not nodes either: a 301 is not a page. So `pageCount` is the number
of pages **in the graph**, which is smaller than the number of pages scanned.

### Depth

`depth` is how many clicks a page is from the homepage, breadth-first. `depth: 0` is the
homepage, `null` means unreachable.

Only a page whose slug is exactly `homepage` roots the walk. A locale home
(`fr/homepage`) is a page like any other: it is reached *from* the home. When the host
has no scanned homepage at all, every depth is `null` by absence of a root rather than
by structure — `homepageScanned` says so, to keep the two from being confused.

### Orphans

An orphan is a page with at most one inbound link. A homepage is never an orphan, nor is
a `noindex` page (it is not in the graph).

`--orphans` exits non-zero when any remain, so it gates a CI pipeline: every page
should be reachable **without a pager**.

### Known limit: pagination

Rendered offline, `pages_list()` only ever emits its first pager page — there is no
request to carry a pager number, so it defaults to 1. The graph is therefore the
graph a crawler reaches *without paginating*, which is exactly what `orphans` means
here, but it skews the other two metrics:

| Field | Under the partial graph |
|---|---|
| `orphans` | exact — reachable-without-a-pager *is* the rule being enforced |
| `inboundCount` | a **lower bound** — links from pager 2+ are not seen |
| `depth` | an **upper bound** — a page listed only on pager 3 reads as unreachable |

The scanner starts each listing on page 1. On a three-page listing at `/blog`,
it accepts `/blog/2` and `/blog/3` as pagination links. It still checks
`/blog/4` and `/other/2` as ordinary links. Pager URLs add no nodes to the graph.

## What it checks

- **Internal links**: page exists, is published, is not a redirect, is not `noindex` (see below)
- **Relative links**: an internal link must start with `/` (see below)
- **External links**: HTTP status codes (parallel checking with caching)
- **Anchor links**: target element exists in the page
- **Media files**: referenced images and files exist
- **Parent pages**: parent-child host consistency
- **Image alt**: a rendered `<img>` carrying no alternative text (see below)
- **Translations**: each one speaks a distinct language (see below)
- **Date shortcodes**: a `date(Y)` still readable in the HTML (see below)
- **TODO comments**: deferred actions tied to page publication (see below)

An absolute URL pointing at another host of the same installation is internal too:
it is resolved against that host — a page, a media, a file under `public/` — with
the same rules as a `/slug` link, never fetched over HTTP. An alias host resolves
to the main host of its site, where its pages are stored.

URLs written inside a `<code>` or `<pre>` block are illustrations, not links, and
are never checked.

## Links to noindex pages

A crawlable link to a `noindex` page spends crawl budget and link equity on a page
that cannot rank. The scanner reports it as:

```
`/search` noindex page: obfuscate this link to keep it out of the crawl.
```

Fix it with `link()`, which renders a `<span data-rot>` instead of an `<a href>`:
visitors still follow it, robots never see it. An already obfuscated link is
therefore silent — it is decrypted and checked like any other, so it is still
validated against the usual 404 and redirect rules, just exempt from this one.

Only the `noindex` case is reported here. An unpublished or redirecting target is
already covered by its own message, so nothing is reported twice.

A `noindex` page never reports **itself**: it emits neither a self-canonical nor an
`hreflang` cluster — both would designate a page it just asked to keep out of the
index — so the only links it exposes to itself are the ones you wrote. An explicit
`customCanonical` (or a variant's canonical → master) is still rendered: it points
elsewhere on purpose.

## Relative links

Pushword serves every page from the root, so `[Quiz](extension/quiz)` resolves
against the current path instead of `/extension/quiz` — usually a 404, sometimes a
silent detour. Nothing else catches it: [the link graph](/extension/page-scanner#link-graph),
`excludeAlreadyLinked` and the checks above all key on a leading slash, so a
relative link is invisible to every internal tool. The scanner reports it as:

```
`extension/quiz` relative link, an internal link must start with /
```

Fix it by writing the target absolute (`/extension/quiz`). Genuinely relative
targets can be silenced per page with `pageScanLinksToIgnore`.

## Image alt

An `<img>` in the rendered page with no `alt`, or an `alt` that is empty or only
whitespace, is reported once per `src`:

```
`/media/default/lake.jpg` image without alternative text
```

The usual cause is a media whose alt was never filled in — set it in the admin, in
`media.csv`, or as the `![alt](…)` caption. A genuinely decorative image keeps its
empty alt and declares itself as such, which the scanner then skips:

```html
<img src="/media/default/separator.svg" alt="" role="presentation">
<img src="/media/default/separator.svg" alt="" aria-hidden="true">
```

An image inside a `<template>` is not reported: that markup is inert until a script
clones it, and the alt is the script's job.

## Translations

A page and its `translations` must each speak a different language. Nothing in the
entity enforces it, and the damage is silent: `getTranslation()` returns whichever
page it walks into first, and the `hreflang` block emits two entries for one
language — a contradiction to a crawler. The scanner reports both shapes:

```
translation `/home` has the same language as this page (en)
two translations share the language fr: `/bienvenue` and `/accueil`
```

Fix it by detaching the extra page from the translation group. Two pages that
really are the same language are variants, not translations — see
[variant pages](/variant-pages).

## Date shortcodes

[Date shortcodes](/markdown-block#date-shortcodes) such as `date(Y)` or `date(Y+1)` are
resolved by the markdown parser in the content and by the `Date` entity filter in the
fields read through `pw(page)`. A shortcode still readable in the rendered HTML
therefore means the text got there without crossing either — a raw `page.title` in a template, a meta tag, an `alt`, a
custom property printed as-is. Visitors see the literal `date(Y)`:

```
`date(Y)` date shortcode left unresolved: this text is rendered outside the content pipeline
```

Fix it by reading the field through the filter chain (`pw(page).title` rather than
`page.title`), never by hardcoding the year. Each distinct shortcode is reported once
per page.

Two places are exempt, because the shortcode is not content there: a `<code>` or
`<pre>` block, which documents the syntax, and a `<script>` or `<style>` block, where
`new Date(y)` is JavaScript. Only the `date()` codes the filter knows are looked for, so
a typo like `date(d)` is not reported — it is not a shortcode either. `yearsSince()` is
not checked.

## TODO comments

Leave a TODO comment to be reminded of an action once another page is published.

### Link when published

Use `<!--TODO:linkWhenPublished slug -->` where you want a link to appear once the target page is published:

```markdown
Read more about this topic
<!--TODO:linkWhenPublished my-upcoming-article -->
in a future article.
```

You can include the intended anchor text:

```markdown
<!--TODO:linkWhenPublished my-upcoming-article "read our detailed guide" -->
```

### Action when published

Use `<!--TODO:doWhenPublished slug "instruction" -->` for generic actions:

```markdown
<!--TODO:doWhenPublished product-launch "add comparison table here" -->
```

### Multi-host support

By default, the slug is resolved against the current page's host. To reference a page on another host, prefix with the host:

```markdown
<!--TODO:linkWhenPublished other-site.com/target-slug "see also" -->
```

### Scanner behavior

| Target page state | Scanner action |
|---|---|
| Slug not found | Warning: unknown page |
| Exists but not published | Silent (still waiting) |
| Now published | Warning: replace TODO with a link (or follow the instruction) |

## Configuration

```yaml
# config/packages/pushword_page_scanner.yaml
pushword_page_scanner:
  min_interval_between_scan: 'PT5M'        # minimum interval between scans
  external_url_cache_ttl: 86400            # external URL cache TTL in seconds (24h)
  external_url_failure_cache_ttl: 3600     # same, for a URL that failed (1h)
  parallel_batch_size: 50                  # URLs checked in parallel per batch
  url_check_timeout_ms: 10000             # timeout per external URL check (ms)
  skip_external_url_check: false           # skip external URL validation
  max_workers: 4                           # most processes a scan may use, see below
  native_page_facts: null                  # optional Rust worker executable path
  native_page_facts_timeout: 5.0          # worker timeout in seconds
  links_to_ignore:                         # glob patterns for links to skip
    - 'https://www.example.tld/*'
    - '/admin/*'
  errors_to_ignore: []                     # findings to suppress, see below
```

The native worker is experimental and opt-in. It prepares link candidates from
rendered HTML, including obfuscated and responsive-image URLs, and extracts
image-alt labels, anchors and unresolved date shortcodes. The PHP scanners remain
the fallback. See
[optional Rust acceleration](/native-acceleration) for build and deployment instructions.

## Ignoring a finding

Every finding carries a **code** — a stable name for what was found, independent of
its wording and its locale. The admin shows it next to each message, the CLI in
brackets, the JSON output and the API as a `code` field. It is what an ignore rule
matches, so a rule keeps working when a message is reworded or read in another
language.

| Code | What it reports |
|---|---|
| `render-error` | the page did not render: a 5xx, an empty response, a Twig error in its template |
| `twig-error` | a content block whose Twig failed and degraded to an invisible marker |
| `date-shortcode` | a `date(Y)` still readable in the HTML |
| `parent-host` | parent page on another host |
| `image-not-found` | a body image whose media could not be resolved |
| `image-alt-missing` | a rendered `<img>` with no alternative text |
| `image-derivative-broken` | a filter derivative (`/media/<filter>/…`) of an existing media, missing from disk or 0-byte |
| `link-empty` | an empty `href` |
| `link-relative` | an internal link not starting with `/` |
| `link-not-found` | the target page, media or file does not exist |
| `link-not-published` | the target page exists but is not published (`--check-unpublished`) |
| `link-redirection` | the target is a redirection |
| `link-noindex` | a crawlable link to a `noindex` page |
| `link-anchor` | a `#anchor` naming no element of the page |
| `link-status` | an external URL answering an unexpected status |
| `link-unreachable` | an external URL not answering at all: DNS, timeout, TLS |
| `link-mailto` | a `mailto:`/`tel:` link left in clear |
| `todo-unknown-page` | a `TODO:` comment referencing a page that does not exist |
| `todo-link-when-published` | the page a `TODO:linkWhenPublished` waits for is published |
| `todo-do-when-published` | the page a `TODO:doWhenPublished` waits for is published |
| `translation-same-locale` | a translation in the same language as the page |
| `translation-duplicate-locale` | two translations sharing one language |

A pattern is matched against the code first, then against the plain-text message —
so a code silences a family of findings and a message pins one occurrence. `fnmatch`
wildcards work in both.

Prefer the code. A message is translated into the locale of the *page* being scanned,
so one site's scan can report the same finding as `not found` and `non trouvé`, and a
rule written on the wording only covers part of the corpus. Codes never change once
released — `ScanErrorCodeTest` pins the whole set.

### For the whole site

```yaml
pushword_page_scanner:
  errors_to_ignore:
    - 'image-alt-missing'                        # everywhere
    - 'link-*'                                   # a whole family
    - 'localhost.dev/legacy-*: link-not-found'   # only on these routes
    - '*date shortcode left unresolved*'         # by message
```

Written as `"pattern"` it applies everywhere; as `"host/slug: pattern"` only to the
routes the left side matches. These are applied when results are read, so editing
them takes effect without a new scan.

### For one page

A page can silence its own findings, with a comment anywhere in its content:

```markdown
<!-- page-scanner-ignore: image-alt-missing, link-unreachable -->
```

or with a custom property, for a page whose content is not the place to say it:

```yaml
pageScanErrorsToIgnore:
    - image-alt-missing
    - link-unreachable
```

Both accept the same patterns as the config, minus the route prefix — the page is
the scope. They are applied while scanning, so they take effect on the next scan.
A property with a single pattern can be written on one line, `pageScanErrorsToIgnore:
image-alt-missing`.

A pattern silences every finding of that kind on the page, whichever link or image
raised it. To pin one, write the pattern against the message instead, which quotes
the URL: `<!-- page-scanner-ignore: *flaky.example.com* -->`. A URL is not translated,
so that stays as stable as a code.

A comment inside a code sample — fenced, or between backticks — documents the syntax
and asks for nothing. That is what lets this page show the comments above without
silencing its own findings, and it holds for any page quoting them.

### Skipping a link rather than a finding

`pageScanLinksToIgnore` lists URLs that are **never checked at all** — same two
surfaces, same `fnmatch` patterns:

```markdown
<!-- page-scanner-ignore-link: https://flaky.example.com/* -->
```

```yaml
pageScanLinksToIgnore:
    - 'https://flaky.example.com/*'
```

In a comment, a comma separates two patterns. To name a URL that contains one — map
coordinates, mostly — escape it: `<!-- page-scanner-ignore-link:
https://maps.example/@45.1\,4.5* -->`. The property needs no escaping, YAML already
holds the list.

Reach for it when the link itself is the problem — a host that times out costs a
request on every scan, and silencing its finding still pays for that request. The
trade: it drops *every* check on that URL, so a 404, a redirection or a noindex
target behind it goes unreported too.

The global equivalent is `links_to_ignore` in the configuration above.
