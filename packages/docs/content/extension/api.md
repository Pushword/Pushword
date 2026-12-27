---
title: 'REST API for Pushword CMS'
h1: API
publishedAt: '2026-06-01 10:00'
toc: true
---

A token-authenticated **REST API** mirroring the Pushword admin: list, create, edit and
delete Pages and redirections (plus Media — see [Media Metadata API](/media-api)) without
the admin UI. Built for scripted workflows, external tooling and **LLM agents** editing
content programmatically.

The API is **self-describing**: `GET /api/docs` returns an always-up-to-date OpenAPI 3.1
document generated from the controllers themselves, so an agent can discover every route
and field before authenticating.

{id=authentication}
## Authentication

Every request (except `/api/docs`) requires a Bearer token in the `Authorization` header.
The user must hold `ROLE_EDITOR`.

Generate and save a legacy token in **Admin > Users > API Access**. `pw:user:token` only prints
an existing token and fails if none exists. `pw:user:create` generates one automatically
only for `ROLE_SUPER_ADMIN`.

```bash
TOKEN=$(bin/console pw:user:token robin@example.tld)
curl -H "Authorization: Bearer $TOKEN" https://example.com/api/page/search
```

- `401` — token missing or unknown.
- `403` — token valid but the user lacks `ROLE_EDITOR`.

`GET /api/whoami` returns the token's user (`id`, `email`, `username`, `roles`).

### Named tokens

In **Admin > Tools > API tokens**, create a named token under your own account. Choose a
site, expiration, and permissions. Copy the secret when it is displayed. The server
stores its hash. The list shows the last use and lets you revoke each token separately.
Use the same `Authorization: Bearer` header. `/api/whoami` also returns the named token's
site, permissions, and expiration.

| Permission | Operations |
| --- | --- |
| Read pages | Search and retrieve pages on the selected site. Read-only tokens see published pages outside a publication hold. |
| Edit drafts | Create an unpublished page or edit the title, name, edit message, and Markdown of an unpublished page. The Markdown body excludes raw HTML, Twig, and Markdown attributes. Combine with Read pages to fetch drafts and their revisions. |
| Publish | Change the publication date or hold through a page write with `If-Match`. Combine with Read pages to fetch the current revision. |
| Admin sections | Select All sites and check the sections the token can manage, such as Media or Newsletter. Installed extensions are listed with their own section. |
| Full admin access | Select All sites to use the API and the `/admin` actions allowed by the owner's account. For admin forms, keep the bearer header on every request and submit the session cookie and CSRF tokens from the form. |

Section permissions authorize the routes of the selected sections with the account's
existing roles. Keep the bearer header when following links to admin actions. The Users
section allows account management, including the ability to grant credentials, for a
super administrator. Select individual page permissions and a site for site-limited access.

`publishedAt: draft` is the default when an Edit drafts token creates a page. For an
already published page, set `api_drafts_on_held_pages: true` in the site configuration
only if public requests and regenerated listings serve the earlier revision throughout
the hold. Put the page on hold in the admin before giving the agent the task.

With [Version](/extension/version), a write appears as `Owner (Token name)` in the activity
log. Legacy bearer writes use `Owner (Global API)`.

{id=admin-actions}
## Admin actions

Every installed route at `/admin` or below it has a matching action under
`/api/admin`. Keep the method, path parameters, filters and query string. For example,
`GET /api/admin/page?query=summer` lists matching pages. The same controller checks the
account, action permissions, CSRF, revision and any locks. Disabled actions stay disabled.
The resource endpoints below keep their own contracts, including their revision checks.

Use a **named token** with the corresponding section or full admin access. A legacy
token, site-specific page permission or session cookie alone cannot open these actions.
Send the bearer header on **every request** and keep a separate cookie jar per token.
In `GET /api/docs`, look for `x-pushword-admin-route` and `x-pushword-section`.
A null section requires full access. A token never grants a role the owner lacks.

### Read large lists

Use `/api/page/search` or `/api/media` for bulk reads. When you need the Admin's
filters, ordering and numeric IDs, use `GET /api/admin/page?apiView=items&pageSize=100`
or `GET /api/admin/media?apiView=items`. Add the usual `query`, `filters` and `page`
parameters. The JSON object contains `route`, `items`, `page`, `per_page` and `total`.
Each page has `id`, `host`, `slug` and `h1`. Each media item has `id` and `filename`.
This skips HTML rendering and omits the action forms and their CSRF tokens.
Every other admin list accepts `apiView=items` too and returns `id` plus the values of the
columns this account can see. A related collection is given as its number of items.

Omit `apiView` when you need the full view. Calendar views and explicit
`Accept: text/html` requests keep their original format.

### Read and submit an action

1. Request the list, form or confirmation with `Accept: application/json`.
   Use `rows`, `links`, `events` and `text` to locate the item. On an HTML view the
   API returns `forms` with the action URL, method, field definitions, choices and
   nested `values`. The latter include the CSRF and revision fields supplied by the
   form. The separate `csrf` object also includes tokens issued for scripted actions.
2. Copy the selected form's `values`, edit the desired fields and submit the result
   as a JSON object. Preserve the form name and nesting. For example, update
   `values.Snippet.slug` or `values.Snippet.host` on a snippet edit form.
   For a specific submit button include its name and value and respect its action
   and method overrides in `buttons`. File uploads use `multipart/form-data`.
3. Check the HTTP status, `errors` and `messages`. The API returns a redirect as
   HTTP 200 with the original `status` and a `redirect` URL. Follow only trusted
   same-origin API URLs with credentials. Validation can return HTTP 422 with
   the form to submit again. Read the one-time `secret` immediately
   after successful token issuance. Keep all credentials and responses private.

Clone a page by its numeric ID with curl and jq. Set `BASE`, `TOKEN`, `ID` and a `SLUG` that finds the page on the first results page.

```bash
set -eu
jar=$(mktemp)
trap 'rm -f "$jar"' EXIT
action() {
  curl --fail-with-body --silent --show-error -b "$jar" -c "$jar" \
    -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' "$@"
}
list=$(action --get --data-urlencode "query=$SLUG" "$BASE/api/admin/page")
token=$(printf '%s' "$list" | jq -er --arg id "$ID" '.csrf["admin_action_clonePage_" + $id]')
action --json "$(jq -nc --arg token "$token" '{_token: $token}')" \
  "$BASE/api/admin/page/clone/$ID"
```

| Task | Action |
| --- | --- |
| Inline weight or tags | Read `page_inline_ID` in the page list, POST `_token`, `field`, `value` to `/api/admin/page/ID/inline-update`. |
| Full page preview | Read `page-preview-ID` in the edit form, POST JSON with `mainContent`, `title` or `h1` and an `X-CSRF-Token` header to `/api/admin/page/ID/preview`. |
| History and reviews | For pages, use the [version history](#version-history). Read `/api/admin/version/snippet/ID/list` or `/api/admin/version/page-reviews/ID` and use the returned forms. |
| Upload media | Read `media_multi_upload` from `/api/admin/multi-upload`, POST it as `_token` with `file` to `/api/admin/multi-upload/upload`. |
| Users and access | Use `/api/admin/user`, `/api/admin/user/new`, `/api/admin/api-access` and the returned impersonation and revocation forms. |
| Templates | Start at `/api/admin/template/list` or `/api/admin/template/create`. |
| Newsletter | Edit blocks at `/api/admin/newsletter/block`, view the calendar at `/api/admin/newsletter/calendar` and download CSV at `/api/admin/newsletter/statistics/export`. |
| Repurpose | Read `/api/admin/repurpose/studio/ID/preview` for the spec, slides and revision. POST `svgs` or PNG data URLs in `slides` to `/api/admin/repurpose/studio/ID/export` for a ZIP. Video export uses `export-video` with PNG slides and requires a configured encoder. |

Native JSON, files and streams retain the controller's response format. To get an
original rendered view, request `Accept: text/html` explicitly. Client-side settings,
local recovery copies and unsent editor changes live on the client. Supply the asset
or draft data when the corresponding action needs it.

{id=conventions}
## Conventions

- **Addressing by natural key.** Pages and redirections are addressed by `(host, slug)`,
  not an internal `id` — the same identity used by flat files and public routes. The `host`
  field also drives multi-locale (one host per locale).
- **Frontmatter + body.** A page is split into `frontmatter` (all metadata: `h1`, `title`,
  `locale`, `tags`, `parentPage`, `translations`, `mainImage`, `customProperties`, …) and
  `body` (the `mainContent` Markdown), mirroring the flat-file format.
- **Dates.** `publishedAt` and `holdPublicationAt` take ISO 8601 or the flat
  `2026-09-30 16:00`. An offset is kept to the instant; a date without one is read in the
  [editorial timezone](/extension/flat#dates-and-time-zones). Reads return both on that
  clock, offset included: `2026-09-30T16:00:00+02:00`.
- **Optimistic concurrency.** Each page carries an opaque `revision` (also sent as the
  `ETag` header). Writes must send `If-Match: <revision>`; a stale value yields `409`.
- **Token-efficient responses.** Writes return a minimal body by default; reads return the
  full page. See [Write responses](#write-responses).

{id=discovery}
## Discovery — `GET /api/docs`

All discovery requests are public. `GET /api/docs` returns the complete OpenAPI 3.1
document for the installed bundles. For a smaller response, start with the section
index or go straight to a known operation.

```bash
docs=https://example.com/api/docs
curl -sS "$docs?format=agent"                 # Operation counts by section
curl -sS "$docs?format=agent&section=pages"   # Path templates and methods
curl -sS "$docs?section=pages"                # OpenAPI for the whole section
curl -sSG "$docs" --data-urlencode 'operation=PATCH /api/page/{host}/{slug}'
```

Use the exact section name from the index. Resource sections follow the first
segment after `/api/`, with `page` and `pages` grouped under `pages`. Admin actions
use their token section prefixed with `admin.`, such as `admin.pages` or
`admin.Newsletter`. Actions requiring full access appear under `admin.full`.

For `operation`, send the uppercase method, a space and the path template with
placeholders intact, or an existing `operationId`. Filtered OpenAPI documents
include shared path parameters, security schemes and referenced components.
Page contracts also include the site's declared page properties. Filters combine
by intersection. An unmatched filter returns HTTP 404 and an invalid format returns 400.

{id=pages}
## Pages

| Method   | Route                          | Action                                              |
|----------|--------------------------------|-----------------------------------------------------|
| `GET`    | `/api/page/search`             | Filterable, paginated light listing                 |
| `GET`    | `/api/page/{host}/{slug}`      | Full page (frontmatter + body + revision)           |
| `POST`   | `/api/page/{host}`             | Create (slug comes from the frontmatter)            |
| `PUT`    | `/api/page/{host}/{slug}`      | Replace body/frontmatter (`If-Match` required)      |
| `PATCH`  | `/api/page/{host}/{slug}`      | Partial edit — find/replace on the body (`If-Match`)|
| `DELETE` | `/api/page/{host}/{slug}`      | Delete with `If-Match` and a `redirectTo` target     |
| `POST`   | `/api/page/preview`            | Render Markdown to HTML without persisting          |

### Read a page

```bash
curl -H "Authorization: Bearer $TOKEN" \
     https://example.com/api/page/example.com/about
```

```json
{
  "host": "example.com",
  "slug": "about",
  "revision": "66a3f1b2c8d4e7d3a",
  "frontmatter": { "h1": "About us", "locale": "en", "tags": ["company"] },
  "body": "# About us\n\nWe are…",
  "updatedBy": "robin@example.tld",
  "updatedAt": "2026-05-28T11:47:16+00:00"
}
```

The `revision` is also returned as the `ETag` response header — keep it to send `If-Match`
on the next write. An `ETag` that Caddy suffixed while compressing the response (`…-br"`)
is accepted as is.

### Create a page

```bash
curl -X POST -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
     -d '{"frontmatter":{"slug":"pricing","h1":"Pricing","locale":"en"},"body":"# Pricing"}' \
     https://example.com/api/page/example.com
```

Returns `201` with the minimal write response (see below). `409` if the slug already exists.

### Replace a page (`PUT`)

Sends the whole `frontmatter` and/or `body`. Requires a matching `If-Match`.

```bash
curl -X PUT -H "Authorization: Bearer $TOKEN" -H "If-Match: $REV" \
     -H 'Content-Type: application/json' \
     -d '{"frontmatter":{"h1":"New title"},"body":"# New title\n\nUpdated."}' \
     https://example.com/api/page/example.com/pricing
```

{id=patch}
### Partial edit (`PATCH`) — token-efficient

`PUT` requires re-sending the entire Markdown body to change one line. `PATCH` instead
applies **anchored find/replace** edits to the body, and/or a selective `frontmatter`
merge — ideal for LLM agents, which only emit the changed slice.

```bash
curl -X PATCH -H "Authorization: Bearer $TOKEN" -H "If-Match: $REV" \
     -H 'Content-Type: application/json' \
     -d '{
       "edits": [
         { "find": "## Premium\nFrom 90€", "replace": "## Premium\nFrom 120€" }
       ],
       "frontmatter": { "title": "Updated pricing" }
     }' \
     https://example.com/api/page/example.com/pricing
```

Request body (at least one of `edits` or `frontmatter` is required, else `400`):

- `edits` — a list of `{ find, replace, replaceAll? }`, applied **sequentially** to the
  body in memory (an edit may only become matchable after the previous one ran).
- `frontmatter` — a partial metadata merge; only the keys you send are changed.

**The match-once guarantee.** Each `find` must match **exactly once**. If it matches zero
times or more than once, the API returns `422` instead of guessing — ambiguity is a loud
error, never a silent wrong edit. Set `replaceAll: true` to replace every occurrence
intentionally (still `422` if it matches nothing). Omitting `replace` deletes the matched
text.

**Atomicity.** Edits apply all-or-nothing: if any edit fails, the page is left untouched
and nothing is persisted.

A request with only `edits` updates the current page and its API editing
session. The `If-Match` check still applies and a stale revision returns
`409`. While a browser is co-editing or shared changes are pending, use
[the collaborative endpoint](#collaborative-editing). A Markdown patch against
the saved page returns `423` in that case.

```json
// 422 — a find was ambiguous
{ "error": "patch_failed", "edit": { "index": 0, "reason": "ambiguous", "matches": 2 } }
```

`reason` is `not_found` (zero matches) or `ambiguous` (more than one); `index` is the
position of the failing edit in your `edits` list.

{id=raw-markdown}
### Raw `.md` file intake (`text/markdown`)

A client editing flat snapshot files (see the [flat extension](/extension/flat)) does not
need to speak YAML at all: `PUT` the raw file bytes and write the response bytes back. The
server parses and re-serializes with the same code the flat export uses, so the response
body is always the canonical file text a fresh export would write — carrying the new
`revision:`.

```bash
# Update — If-Match is the `revision:` value stamped in the file's front matter
curl -X PUT -H "Authorization: Bearer $TOKEN" -H "If-Match: $REV" \
     -H 'Content-Type: text/markdown' \
     --data-binary @content/example.com/pricing.md \
     https://example.com/api/content/page/example.com/pricing

# Create (no If-Match — the slug comes from the URL, nested slugs welcome)
curl -X POST -H "Authorization: Bearer $TOKEN" \
     -H 'Content-Type: text/markdown' \
     --data-binary @content/example.com/guides/new-guide.md \
     https://example.com/api/content/page/example.com/guides/new-guide
```

Same operation as the JSON `PUT` (revision check, validation, `editedBy` stamping) —
only the intake and the response format differ. One deliberate difference: **a file is a
total document, not a patch**. A front-matter key present in the current canonical
export but missing from the upload is reset to its default, and a vanished custom
property is removed — deleting a line in the file is an edit.

- `409` (stale `If-Match`, or `POST` on an existing slug) returns the server's current
  canonical text, so the client can overwrite its local copy and re-apply the edit.
- `400` — empty body, malformed YAML, or a document that does not open with `---`.
- `422` and `428` are JSON errors, identical to the JSON endpoints.

### Collaborative editing

An editor token can fetch `GET /api/page/{host}/{slug}?return=editing` for a
live `{"id":42,"collaborative":true}` response. The flag reports current
collaborative presence, even when nobody has saved a change. Check this route
before editing a page from a downloaded snapshot.

Classic page updates (`PUT` on the JSON or Markdown file API, and `PATCH` with
`frontmatter`) return `423` with `{"error":"collaboration_active","id":42}`
while a session is active or shared changes are pending. A
[Markdown-only PATCH](#patch) works in API-only sessions.
An explicit `X-Pushword-Respect-Collaboration: 0` allows a classic write that
may end the session.

Clients exchanging Yjs snapshots use a bearer token with
`POST /api/pages/{id}/draft` or, with Repurpose installed,
`POST /api/repurpose/{id}/draft`. These routes share the admin's session.
When editing a page with a browser or joining a pending shared copy,
`accepted: true` confirms synchronization. An editor can apply the text
to the page with **Save** or **Ctrl+S** in the admin.

1. Send `{"after":0}` to join. The response gives you a `room`, an `after`
   cursor and a full base64 Yjs `snapshot` or a saved `baseline` (Markdown or
   JSON text). Seed a baseline using the same deterministic IDs as the example.
2. Poll with `room` and `after`. To save, add the full base64 `snapshot` and its
   materialized `content` as a string. `accepted: true` confirms the save. If a
   write races with another editor, merge the returned `snapshot` and retry
   with the new `after` cursor.
3. If you join with an earlier session `revision` in `If-Match`, the response
   may include an `anchor`. Apply local edits to the anchor, then merge the
   current snapshot. A `409` means the room or revision is no longer usable.
   Fetch the latest version and reconcile your edits before starting again.

A request over 4 MiB returns `413`. Inconsistent Yjs state and invalid carousel
specifications return `422`.

The repository example `packages/admin/examples/shared-draft-agent.mjs`
reads its token from `PUSHWORD_TOKEN`.

```sh
node packages/admin/examples/shared-draft-agent.mjs https://example.test/api/pages/42/draft "old sentence" "new sentence"
node packages/admin/examples/shared-draft-agent.mjs https://example.test/api/repurpose/7/draft "Old title" "New title" /slides/0/title
```

### The editor sync client — `GET /api/editor/sync.js`

The Node client that editor repos run as a Claude Code PostToolUse hook is served by the
instance itself, so every client is byte-identical to the server it talks to — refresh
the local copy on each snapshot pull. It holds no YAML (raw bytes out, canonical bytes
back via the endpoints above) and reads `PUSHWORD_API_BASE` plus `PUSHWORD_TOKEN_FILE`
(default `<project>/.token`) from the environment; nothing per-site is baked in.
The client requests [collaborative editing protection](#collaborative-editing)
and keeps the local file intact if the server returns `423`.

{id=translations}
### Link translations (hreflang)

Locales are separate hosts, so a page's translations are sent as the `translations`
frontmatter key — a list of `host/slug` refs (a bare `slug` for a sibling on the same
host). It works on `POST`, `PUT` and `PATCH` like any other frontmatter key:

```bash
curl -X PATCH -H "Authorization: Bearer $TOKEN" -H "If-Match: $REV" \
     -H 'Content-Type: application/json' \
     -d '{"frontmatter":{"translations":["us.example.com/pricing"]}}' \
     https://example.com/api/page/example.com/tarifs
```

- **One call pairs both directions.** The sibling gains the reverse link, so you never
  have to send the mirror request.
- **The list is authoritative.** Refs you drop are unlinked; `"translations": []` clears
  the group. Omit the key to leave it untouched.
- **An unknown ref is a `422`** (`invalid_frontmatter`, `key: translations`), and the
  existing group is left as it was — create the target page before linking it.

{id=delete}
### Delete a page (`DELETE`) — a redirection is mandatory

A deleted URL that answers `404` loses its inbound links and its search ranking, so the API
refuses to delete without knowing where the slug goes next: `redirectTo` is **required**
(`400` otherwise), in the JSON body or as a query parameter.
Send the current page revision as `If-Match`. A stale revision returns `409`
with the current page before anything is removed or redirected.

```bash
curl -X DELETE -H "Authorization: Bearer $TOKEN" -H "If-Match: $REV" -H 'Content-Type: application/json' \
     -d '{"redirectTo":"/pricing"}' \
     https://example.com/api/page/example.com/old-pricing
```

- `redirectTo` — an internal path (`/pricing`) or an absolute URL. A bare relative string
  (`pricing`) or the deleted page's own slug is a `400`.
- `code` — optional, defaults to `301`; must be a `3xx` status.

Returns `204`. Where the redirection lands depends on the target:

- **Internal target that exists** (hard delete) — the page row is really deleted and the
  destination page records the old path in its `redirectFrom`, like a slug rename does.
- **External, unknown, or chained target** (and every soft delete) — the page keeps its
  slug but its body is replaced by the redirection (`Location: …`), the same shape the
  [redirection endpoints](#redirections) manage. Nothing else can serve a `301` for a slug
  a row still owns.

With `delete_strategy: soft` the page is also unpublished (kept out of listings and
sitemaps). Soft delete does not preserve the body — use the
[Version](/extension/version) extension if you need the old content back.

### Version history

With [Version](/extension/version) installed, `GET /api/pages/{id}/versions` lists the
saved versions of a page, newest first (`page`, `per_page`). `{id}` is the numeric page id.
A named token needs the Version section or full admin access.

```json
{
  "items": [
    {
      "version": "6931a2f04c1de_…",
      "savedAt": "2026-12-04T14:21:52+01:00",
      "editor": "editor@example.com",
      "action": "restored",
      "editMessage": "",
      "current": true,
      "restoredFrom": {"version": "692f0b1e7a2c4_…", "savedAt": "2026-12-02T16:52:14+01:00"}
    }
  ],
  "total": 12, "page": 1, "per_page": 25
}
```

`action` is `created`, `updated` or `restored`, and `null` once the activity log was
cleared. No version is `current` while a co-editing session has text that none holds yet.

`POST /api/pages/{id}/versions/{version}/restore` goes back to a version, its publication
date and hold included. Send the `ETag` of the list as `If-Match`. The answer holds the new
`version` and `revision`: to undo, restore the version that was `current`.

### Search

```bash
curl -H "Authorization: Bearer $TOKEN" \
     "https://example.com/api/page/search?host=example.com&q=pricing&tag[]=company&page=1&per_page=25"
```

Filters: `host`, `q` (matches h1/slug/title/content), `locale`, `parentPage`, `tag[]`,
`held` (`1`: publication held only, `0`: released only), plus `page` / `per_page`. Returns
light items `{ host, slug, h1, locale, holdPublication, updatedAt }` with
`{ items, total, page, per_page }`.

{id=write-responses}
## Write responses (minimal by default)

To save tokens, `POST` / `PUT` / `PATCH` return only what the client cannot already
derive. The `host` and `slug` are in the request URL, so they aren't echoed — just the new
`revision` (for the next `If-Match`) and the server-set `updatedAt`:

```json
{ "revision": "9f1c…", "updatedAt": "2026-06-01T10:12:00+00:00" }
```

Create is the exception: it also returns the `slug`, which isn't in its URL and may have
been normalized (e.g. `"Qui Sommes-Nous"` → `"qui-sommes-nous"`).

```json
{ "slug": "qui-sommes-nous", "revision": "9f1c…", "updatedAt": "2026-06-01T10:12:00+00:00" }
```

The new `revision` is also in the `ETag` header. Add `?return=full` to get the complete
page payload (same shape as `GET`) instead.

A write that leaves `publishedAt` in the future says the page is not online yet, with the
date in the [editorial timezone](/extension/flat#dates-and-time-zones), in both shapes:

```json
{ "revision": "9f1c…", "updatedAt": "…", "scheduled": true, "publishedAt": "2026-09-30T16:00:00+02:00" }
```

When the host declares [page properties](/page-properties), a successful write may also
carry a `warnings` object — `undeclared` (custom property keys the schema does not know,
the net that catches a `toc_titel` typo) and `missingRequired`. Informational only: the
write went through. A value *violating* a declared type or constraint is a `422` instead.

```json
{ "revision": "9f1c…", "updatedAt": "…", "warnings": { "undeclared": ["toc_titel"] } }
```

`GET` always returns the full page, and a `409` conflict always includes the fresh
`current` page so a client can rebase without a second request.

{id=concurrency}
## Optimistic concurrency

Writes require `If-Match: <revision>`:

- `428 Precondition Required` — the `If-Match` header is missing.
- `409 Conflict` — the revision is stale. The response carries `your_revision`,
  `current_revision`, and the full `current` page to rebase against:

```json
{
  "error": "revision_mismatch",
  "your_revision": "66a3f1b2c8d4e7d3a",
  "current_revision": "71b9d2e4a0c6f8b1c",
  "current": { "host": "…", "slug": "…", "revision": "71b9…", "frontmatter": {}, "body": "…" }
}
```

{id=hold-publication}
## Holding publication

A `PUT`/`PATCH` saves to the database immediately. In static (cache) mode the public keeps
seeing the previously generated static file until you release the hold and regenerate. Set
`holdPublication: true` in the `frontmatter` to keep the live static page in place while you
stage edits; clear it (and regenerate) to publish. Use the [Version](/extension/version)
extension to see diffs between revisions.

{id=redirections}
## Redirections

`GET/POST/PUT/DELETE /api/redirection/{host}/{slug}` and `GET /api/redirection` manage
redirections, addressed by `(host, slug)` like pages. Responses include
`{ host, slug, redirectTo, code, revision, updatedAt }`. Send the current
`ETag` as `If-Match` for `PUT` and `DELETE`. A stale revision returns `409`
with the current redirection.

{id=page-scan}
## Page scan (dead links, 404, 301)

Mirrors the admin [Page scanner](/extension/page-scanner). A scan can run for minutes, so the
API never blocks: `POST` dispatches a **background** scan, `GET` polls its progress and
findings.

| Method | Route                       | Action                                              |
|--------|-----------------------------|-----------------------------------------------------|
| `POST` | `/api/page-scan`            | Start a background scan (or return a fresh result)  |
| `GET`  | `/api/page-scan`            | Poll status, live output, and the cached findings   |

Both take an optional `?host=` (a configured host; omit to scan every site at once). An
unknown host yields `400`.

```bash
# Trigger — returns 202 with a statusUrl to poll (or 200 if a fresh result already exists)
curl -X POST -H "Authorization: Bearer $TOKEN" \
     "https://example.com/api/page-scan?host=example.com"

# Poll until status is "completed"
curl -H "Authorization: Bearer $TOKEN" \
     "https://example.com/api/page-scan?host=example.com"
```

```json
{
  "host": "example.com",
  "status": "completed",
  "running": false,
  "lastScannedAt": "2026-06-02T09:14:00+00:00",
  "errorCount": 2,
  "errors": [
    { "host": "example.com", "slug": "about", "code": "link-not-found", "message": "`/team` not found" }
  ]
}
```

- `status` — `idle` (never scanned), `queued`, `running`, `completed`, or `error`. While
  `running` (or on `error`) the body also carries the live console `output`.
- `POST` returns `202 Accepted` when a scan is running (just started, or already in
  progress), or `200` with the cached result when it is still within the configured
  `min_interval_between_scan` window — pass `?force=1` to bypass that and rescan.
- `errors[].code` is the [finding code](/extension/page-scanner#ignoring-a-finding);
  `message` is plain text (admin HTML stripped). Flattened to a list, where the admin
  groups them per page.

{id=link-graph}
## Link graph (inbound links, depth, orphans)

The scan also records which pages link to which. This endpoint reports that graph — see
[Page scanner](/extension/page-scanner#link-graph) for what counts as a link and why.

| Method | Route             | Action                                                   |
|--------|-------------------|----------------------------------------------------------|
| `GET`  | `/api/link-graph` | Inbound/outbound links, inbound sources, depth, orphans   |

Read-only: the graph comes from the page scan, so there is nothing separate to start. When a
host was never scanned the endpoint answers `404` with a `triggerUrl` pointing at
`POST /api/page-scan`. `?host=` is **required** — a graph is scoped to one site — and
`?page=` optionally narrows it to one slug.

```bash
curl -H "Authorization: Bearer $TOKEN" \
     "https://example.com/api/link-graph?host=example.com&page=about"
```

```json
{
  "host": "example.com",
  "status": "completed",
  "generatedAt": "2026-06-02T09:14:00+00:00",
  "stale": false,
  "pageCount": 251,
  "edgeCount": 1203,
  "orphanCount": 3,
  "homepageScanned": true,
  "pages": [
    {
      "host": "example.com",
      "slug": "about",
      "inboundCount": 2,
      "outboundCount": 11,
      "inbound": ["example.com/homepage", "example.com/team"],
      "depth": 1
    }
  ]
}
```

- `stale` — true when a page was added, edited or deleted since the scan behind the graph
  (`generatedAt`); a `triggerUrl` then points at `POST /api/page-scan`. This endpoint never
  rescans by itself.
- `depth` — clicks from the homepage; `null` when unreachable without a pager.
- `homepageScanned` — false when the host has no scanned homepage: `depth` is then unknown
  rather than infinite.
- `orphanCount` counts pages with at most one inbound link. A homepage is never an orphan.

{id=static}
## Static regeneration

Sites exported with [static-generator](/extension/static-generator) do not update when a page
is written through the API — the HTML on disk is a snapshot. These endpoints rebuild it.

| Method | Route                        | Action                                        |
|--------|------------------------------|-----------------------------------------------|
| `POST` | `/api/static/{host}/{slug}`  | Rebuild one page, **synchronously**            |
| `POST` | `/api/static/{host}`         | Rebuild the whole site in the background       |
| `GET`  | `/api/static/{host}`         | Poll status, live output, and the last errors  |

Drop the `{host}` segment (`POST /api/static`, `GET /api/static`) to act on every site at once.

You do not need any of this on a site running in **cache mode** (`cache: static`): there,
writing a page through the API already refreshes its cached file by itself. See
[page cache](/extension/page-cache).

### One page — no polling

A single page is one render, so it happens inside the request and the response *is* the
confirmation:

```bash
curl -X POST -H "Authorization: Bearer $TOKEN" \
     https://example.com/api/static/example.com/pricing
```

```json
{
  "host": "example.com",
  "slug": "pricing",
  "generated": true,
  "durationMs": 34,
  "errors": []
}
```

Use `homepage` as the slug for the home page, exactly as in `/api/page/{host}/{slug}`.

**Only that page's file is written.** The sitemap, feeds, listing pages and the redirection
map belong to the whole-site pass, so a page you just *created* or *deleted* exists on disk
but is not linked from anywhere yet — follow it with a `POST /api/static/{host}`.

The endpoint answers `409` rather than pretend to have written a file that the generator
skips on purpose:

| `error`                  | Why nothing was written                                |
|--------------------------|--------------------------------------------------------|
| `page_not_published`     | Unpublished pages are not exported                     |
| `publication_on_hold`    | `holdPublicationAt` keeps the current file in place     |
| `page_is_a_redirection`  | It is an entry in the host-wide redirect map, not a file |
| `cache_disabled_for_page`| The page opted out with `cache: false`                  |
| `error_page_not_cached`  | In cache mode, PHP serves the error page with its 404 status |
| `generation_running`     | A whole-site pass is running — poll its `statusUrl` first |

A page that fails to render answers `500` with the reason in `errors`.

### A whole site — trigger and poll

Same shape as [page scan](#page-scan): `POST` returns `202` with a `statusUrl`, `GET` polls it.

```bash
# Trigger — returns 202 immediately
curl -X POST -H "Authorization: Bearer $TOKEN" \
     "https://example.com/api/static/example.com?incremental=1"

# Poll until status is "completed"
curl -H "Authorization: Bearer $TOKEN" \
     "https://example.com/api/static/example.com"
```

```json
{
  "host": "example.com",
  "status": "completed",
  "running": false,
  "lastGeneratedAt": "2026-06-02T09:14:00+00:00",
  "errorCount": 0,
  "errors": []
}
```

- `?incremental=1` regenerates only the pages changed since the last pass — the right default
  for a site of any size.
- `status` is `idle` until the site has ever been generated, then `queued`, `running`,
  `completed` or `error`. `output` (the live console log) is included while running and on error.
- `lastGeneratedAt` tracks **full** passes only; a single-page rebuild does not move it. On
  the all-hosts scope it reports the oldest of the per-host timestamps.
- Triggering while a pass is already running returns `202` with `"started": false` — it never
  starts a second one.

{id=errors}
## Error reference

| Status | Meaning                                                              |
|--------|---------------------------------------------------------------------|
| `400`  | Malformed request (e.g. `PATCH` with neither `edits` nor `frontmatter`, `DELETE` without `redirectTo`) |
| `401`  | Missing or invalid token                                            |
| `403`  | Token valid but user lacks `ROLE_EDITOR`                            |
| `404`  | Resource not found                                                  |
| `409`  | Slug already exists (create, version restore) or revision mismatch (`revision_mismatch`) |
| `422`  | `validation` (constraint violations) or `patch_failed` (find not_found/ambiguous) |
| `428`  | Missing `If-Match` header on a write                                |
