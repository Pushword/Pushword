---
title: 'editorial API writes need revisions; page reviews, translation reviews, named API tokens, reusable email blocks, snippets and conversations need a schema update; optional native workers need rebuilding, page scan results need regenerating after rollback and incremental static exports need staging space'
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

**Concerns:** `pushword/admin`, `pushword/api`, `pushword/conversation`, `pushword/core`, `pushword/flat`, `pushword/newsletter`, `pushword/page-scanner`, `pushword/snippet`, `pushword/static-generator`, `pushword/version`

## Page review requests

**Sites using Version.** Run `php bin/console doctrine:schema:update --force` to
create the review table. See [page reviews](../../extension/version#request-a-page-review).

**Sites overriding `@pwAdmin/page/edit.html.twig`.** Merge the preview panel,
page actions, and `data-pw-revision-snapshot` form attribute from the default template.

## Named API tokens

Run `php bin/console doctrine:schema:update --force` to add named tokens and their
activity attribution. See [named API tokens](../../extension/api#named-tokens).

## Collaborative reusable email blocks

**Sites using Newsletter.** Run `php bin/console doctrine:schema:update --force`
to add the revision column to reusable email blocks.

## Campaign API revisions

**Clients updating or deleting Newsletter campaigns.** Read the campaign and
send its `ETag` as `If-Match` on `PATCH` and `DELETE`. See the
[Newsletter API](../../extension/newsletter#api).

## Optional native workers

**Sites using native acceleration.** Rebuild and redeploy the installed workers
(`pushword-page-facts`, `pushword-content-analyzer`, or `pushword-html-minifier`) to keep
scanner, Markdown, and HTML output aligned with PHP. See [native acceleration](../../native-acceleration).

## Editorial API revisions

**Sites using Snippet or Conversation.** Run `php bin/console doctrine:schema:update --force` to add the revision columns for snippets and messages.
For older core schemas, the same command adds the page and live-editing revision columns already required by 1.0.132.
**API clients.** Send the current `ETag` as `If-Match` to delete pages and redirections or to edit and delete snippets, messages and reviews.

## Staged incremental export

**Sites using `pw:static --incremental`.** Allow disk space for a second export tree on filesystems without copy-on-write. The first run rebuilds a fresh tree. [Incremental generation](../../extension/static-generator#incremental-generation)

## Static Brotli compression

New Brotli sidecars use quality 10. Existing quality 11 sidecars stay compatible and can be reused with the default configuration.
Set `static_brotli_quality` under `static_generator` or on a site under `pushword.apps` to select a different quality.

## Compressed page scan results

**Sites using Page Scanner.** PHP needs the zlib extension. If you roll back after a scan on this release, run `php bin/console pw:page-scan` again with the same host scope to regenerate its results for the older release.

## Translation review

**Sites with the admin.** Run `php bin/console doctrine:schema:update --force` to store
[translation reviews](/extension/admin#reviewing-translations).
