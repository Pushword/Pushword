---
title: 'hreflang links only name indexable translations; `{class="0"}` keeps its class, `{…}` attributes are applied instead of printed, and the Rust Markdown worker needs a rebuild to match'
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

**Concerns:** `pushword/core`, `pushword/static-generator`

## `hreflang` links only name indexable translations

The page head and the sitemap leave out a translation that is a draft, scheduled, `noindex`,
a redirection or a variant; the footer language links leave out one that is not online.
**Sites that override `page_default.html.twig`, `sitemap.xml.twig` or `alternate_links.html.twig`:**
loop over `page.translations|indexable_pages` for `hreflang`, and add
`|filter(translation => translation.isPublished)` to visible language links.

## CommonMark 2.12: `{class="0"}` keeps its class

`league/commonmark` 2.12 is now required. It renders the class name `0` instead of dropping it. Cached Markdown is rendered again on its own.
**Sites using `pushword.native_markdown_renderer`:** rebuild and deploy `pushword-content-analyzer` with this release; an older worker still drops that class and the attributes below.

## `{…}` attributes are applied instead of printed

Attributes that showed up as text, such as `{class="b"}` above a block, `{.b}` above a list or `{#id}` ending a paragraph, are now applied.
Those directly under a fenced code block go to its `<code>` element. Nothing to do.
An attribute line followed by a blank line applies to nothing and is no longer printed: remove the blank line to attach `{#id}` to the block below.
