---
title: 'static sites send the HTML Cache-Control header again; default pages gain a main landmark; team changes are journaled in a new table'
run: ['doctrine:schema:update --force', 'pw:static']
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

**Concerns:** `pushword/api`, `pushword/core`, `pushword/static-generator`, `pushword/version`

## Static HTML is cached by browsers again

The generated `.htaccess` and `.Caddyfile` send the HTML `Cache-Control` header, which
was missing whenever `static_html_stale_while_revalidate` was above `0` (the default).
Visitors can now keep a page for 3 hours, plus 1 hour while it revalidates.
**Sites whose prices or dates change often:** lower
[`static_html_max_age`](/extension/static-generator#static_html_max_age) first.
Run `pw:static`, then reload Caddy if you use it.

## Default pages have a `<main>`

`page_default.html.twig` wraps the `content` block in `<main>`, unless that block already
contains one. **Themes that style the direct children of the page's flex column, or that
add `<main>` around a call to the parent `body` block:** check the layout.

## Team changes are journaled and can be restored

`pushword/version` records what the team changes in every entity and keeps replaced or
deleted media files for 30 days. **Sites using `pushword/version`:** update the schema
(new `change_log` table), schedule `pw:version:prune` daily, and set entities that hold
personal data to [`private`](/extension/version#change-journal).
