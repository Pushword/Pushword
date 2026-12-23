---
title: 'pw:version:prune also removes the history of deleted pages; a forced flat import keeps page ids, and a flat sync what the admin created since the last one; photos added by a flat sync get their variants; the search index is updated after the response; only *.twig files are compiled at warmup; a refused form can be sent again and says why'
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

**Concerns:** `pushword/core`, `pushword/flat`, `pushword/link-improver`, `pushword/page-scanner`, `pushword/search`, `pushword/static-generator`, `pushword/version`, `@pushword/js-helper`

## `pw:version:prune` also removes the history of deleted pages

Versions and activity log entries of pages and snippets deleted for more than 30 days go,
unless the change journal can still restore them. **Sites using `pushword/version`:** back
up `var/log/version` first if you want to keep them, then run `pw:version:prune`. The first
run can free several gigabytes and compacts a SQLite database, which locks it for a moment.

## A forced flat import updates pages in place

`pw:flat:sync --mode=import --force` no longer deletes and recreates every page: ids and
version history survive. Pages without a file are still deleted. **Scripts that relied on
new ids or on a full reset:** delete the pages first.

## Only `*.twig` files are compiled at cache warmup

The files of `public/` were compiled too. They still are on first use when a template
includes them. **Sites with templates that do not end in `.twig`:** nothing breaks, but
`lint:twig` and the warmup skip them.

## An incremental static build reuses the search text of unchanged pages

Same rule as the pages themselves. **Sites whose `SearchDocumentEvent` listener or Twig
content reads data outside Pushword:** run `pw:static` without `--incremental` after
changing it, as before.

## A flat sync keeps what the admin created or edited since the last one

An import deleted the pages, media and snippets that had no file yet, and with several hosts
`pw:flat:sync` reverted media edits not yet in `media.csv`. Both are now exported. Its
report adds up every host instead of showing the last one. Nothing to do; `--force` still
mirrors the page files.

## Page files lose their `writeVersion` line

This internal counter changed at every save and came back as a custom property. It is no
longer written, and it is ignored in the files that still hold it. Nothing to do.

## Photos added by a flat sync get their variants

Most of the photos added together had none. New and replaced ones now share one background
process per sync. **Sites that add photos through files:** run `pw:image:cache` once, it
generates what is missing.

## The search index is updated after the response, in the language of each page

A save no longer waits for its reindexing. **Installs with several languages:** run
`pw:search:index`, labels of the default language had slipped into the other indexes.
**Scripts that boot the kernel without a request or a console command:** they no longer
index what they save, run `pw:search:index` after them.

## Variants are optimized in one process per batch

`pw:image:optimize` takes several names, comma-separated, and only starts when an optimizer
is installed. **Code calling `ImageCacheGenerator::generateCache()`:** hand the names it
returned `true` for to `runBackgroundOptimization()`. **Sites that always name a media:** run
`pw:image:cache` alone once in a while, only that run sweeps the files of killed processes.

## `LinkCollector` and `LinkImprover` lost their `PageRepository` argument

**Code that builds them by hand:** drop it. The page scanner no longer requires
`symfony/css-selector` and `symfony/dom-crawler`. **Sites using them in their own code:**
add them to their `composer.json`.

## Pages without a diagram no longer fetch Mermaid

The base template loads its script and its stylesheet once it finds a diagram. **Themes that
add the script themselves:** add `bundles/pushwordcore/mermaid/front.css` too.

## Static sites no longer receive the assets of the admin

The next `pw:static` removes them from the `bundles` it copied, 28 MB per host. **Sites whose
public pages load one:** list it in `static_assets`, for example `bundles/pushwordadmin`.

## Media copied by earlier builds become symlinks

With `static_symlink`, the next `pw:static` replaces them, which frees their disk space.
**Sites that edit the files of `static/` in place:** back them up first.

## A refused form can be sent again and says why

The submit button comes back and the message of the server is shown. **Every site using
js-helper:** run `yarn upgrade @pushword/js-helper`, rebuild the assets, and add
`data-live-error="…"` to `<body>` for [the failures without a message](/extension/conversation#when-a-submission-fails).
**Sites that show their own on `live-block-forbidden`:** remove one of the two.
