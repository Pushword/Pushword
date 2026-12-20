---
title: 'held pages keep published aliases, image alt text and direction follow the page language, scans respect pagination'
run: 'pw:static <host>'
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

**Concerns:** `pushword/core`, `pushword/page-scanner`, `pushword/static-generator`

## Static publication holds

**Static sites** should run `php bin/console pw:static <host>` to record published aliases.
Held pages without a published file drop out of lists, feeds, sitemaps and language links.
For pages already on hold, keep manual redirects until the first export after lifting the
hold. Earlier [static exports](/extension/static-generator) did not record those aliases.

## Localized output

Empty Markdown image descriptions use the media's alt text in the page language.
The default HTML templates set the language and right-to-left direction automatically.
**Custom themes** can remove equivalent overrides after checking the rendered HTML.

## Page scans

The scanner recognizes links within the current listing's page range.
**Paginated sites** can remove scan exceptions for those links.
