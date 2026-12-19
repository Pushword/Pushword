---
title: 'page actions use the Pages token section, RSS feeds follow the site locale, OpenAPI actions share a request body, media tag suggestions load in Twig'
publishedAt: '2099-01-01 00:00'
parentPage: upgrade
---

<!--
The upgrade note for the next release. `.scripts/release` renames this file to
`upgrade/<version>.md`, adds its row to the table in `upgrade.md` and empties it
back to this scaffold, at the tag.

Write here, in the same commit as the change, whenever a release asks something of
a site that upgrades: a command to run, a config key to set, a template to copy, a
behaviour that changed under an unchanged call. A change `composer update` fully
absorbs needs no note.

Keep it short: what changed, and what to do about it. A note is a checklist, not a
changelog and not a post-mortem — no cause, no code path, no story of the bug. That
belongs in the feature doc, which you link to instead.

- `title:` — the "What changed" cell of the index table. One line, lower case,
  written from the site's side ("the newsletter form is fetched, and CSRF-protected")
  rather than the diff's ("refactor NewsletterFormController"). Several changes: one
  short clause each, semicolon-separated, naming only those that ask something.
  Required as soon as the note has a section; the release stops if it is still empty.
- `run:` — the command(s) the release expects, without `php bin/console`. Omit the
  key when there is none. A list runs in the order given.
- `**Concerns:**` — list affected packages alphabetically on the first line of
  the body, each enclosed in backticks (for example, `pushword/core`). Keep
  `@pushword/js-helper` last and preserve any packages already listed.
- One `##` section per change, five lines at most: one sentence for what changed, a
  bold line for who is affected when only some sites are, then the action — a command,
  a config key, an edit to make. Nothing to do: say so in the sentence and stop.

Several changes land here between two tags: append to the file, do not replace it.
-->

**Concerns:** `pushword/admin`, `pushword/api`, `pushword/core`, `pushword/static-generator`

## Named tokens for page actions

**Sites using section tokens** should review their grants. Publication toggles, holds,
inline page edits and translation reviews now use Pages. Reissue tokens with Pages
if they previously relied on Redirections for quick edits. Full access is unchanged.

## RSS feeds

The primary feed links to `/feed.xml` and secondary feeds link to `/<locale>/feed.xml`.
Each lists articles in the requested language even when it shares a homepage with another language.
Pages in a configured secondary locale advertise its feed in the document head.
**Static sites** should regenerate their pages and feeds with `php bin/console pw:static <host>`.

## OpenAPI action bodies

**Scripts reading raw [API documentation](/extension/api#discovery)** should resolve
`requestBody.$ref` to `#/components/requestBodies/Action` for generated admin actions.
Flat lock and collaboration sync operations publish their JSON request bodies directly.

## Media table templates

**Themes overriding the media table** should call `pw_media_tag_suggestions()` in Twig
to load tag suggestions where they previously used the `all_tags` controller parameter.
