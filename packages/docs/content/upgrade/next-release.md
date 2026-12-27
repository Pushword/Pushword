---
title: 'internal links are prefetched on hover; compressed assets get their one-year cache on Apache and LiteSpeed; generated Open Graph images show the H1 as plain text; versions are compared block by block, and open to editors, like the carousel studio and the media multi-upload; a restoration is saved as a version that says where it comes from, and new columns have to be created; the admin speaks the language chosen by each user, and accounts that never chose have to be reset where the site is not in English; the words of its scripts come from a template a layout override has to include; the admin shows the flat file locks, conflicts and pending changes, on every site; a flat file lock with a reason lasts until it is unlocked, and an API lock without a host covers every site; syncs and deferred exports leave the locked sites alone; pushword-deploy publish asks before deleting on production, and push can require a clean pushed branch; pw:page-scan uses up to four processes and may report more findings; the native HTML minifier has to be rebuilt'
publishedAt: '2099-01-01 00:00'
parentPage: upgrade
run:
  - doctrine:schema:update --force
  - pw:static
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

**Concerns:** `pushword/admin`, `pushword/core`, `pushword/flat`, `pushword/link-improver`, `pushword/newsletter`, `pushword/page-scanner`, `pushword/repurpose`, `pushword/static-generator`, `pushword/template-editor`, `pushword/version`

## Internal links are prefetched on hover

`base.html.twig` ships [speculation rules](/performance#prefetching-internal-links).
**Sites that override the `head` block or the whole template:** copy the
`speculation_rules` block to get them. **Sites with their own routes that act on a plain
`GET`:** add `data-no-prefetch` to those links. **Sites that send a `script-src` policy:**
allow the inline script.

## Compressed assets keep their one-year cache on Apache and LiteSpeed

CSS, JavaScript and SVG files with a `.br`, `.zst` or `.gz` copy were sent with the HTML
lifetime. **Sites that override the cache or security part of `htaccess.twig`:** copy the
new `FilesMatch` patterns. The others only need `pw:static`.

## Generated Open Graph images show the H1 as plain text

HTML tags and entities no longer appear in the image, and a long accented title is cut
cleanly. **Sites with `generated_og_image` on and markup or long titles in their H1s:**
an existing image is redrawn when its page is next saved, so save the affected pages.

## Versions are compared block by block

The [comparison and review screens](/extension/version#compare-and-take-back) show the
rendered text first, with the Markdown one click away. **Sites that override
`@PushwordVersion/compare.html.twig` or `review.html.twig`:** copy the new templates.
**Sites that call the `admin_version_data` route:** it is gone, `admin_version_changes`
(`POST`) returns the fields and the comparison. **Sites with their own Twig components:**
[name them](/extension/version#name-your-own-components).

## A template that extends `@PushwordVersion/compare.html.twig` drops its JavaScript patch

Both Monaco inputs are now named, from `labels.before` and `labels.after`, and the
`function createDiff(` and `return editor;` a `parent()|replace({…})` looked for are gone: the
patch does nothing, remove it. The `#version-slider` is now the `.version-history` list.
`#version-right-select`, `#version-left-editor`, `#version-right-editor`,
`fieldset[data-field-row]`, `textarea#left-<field>` and `textarea#field-<field>` stay.

## A test that renders `@PushwordVersion/compare.html.twig` itself opens the page instead

The template no longer reads `leftEntity`, `rightEntity` and `allVersions`. Request
`/admin/version/page/<id>/compare/<version>/current` as a `ROLE_EDITOR`, and expect the labels
"Before" and "After" (`versionChangeBefore`, `versionChangeAfter`) where the test read
"Reference revision" and "Editable version".

## Editors compare versions and go back to any of them

`ROLE_EDITOR` now opens the version list and the comparison, takes passages back and restores
a version whole; only `ROLE_PUSHWORD_ADMIN` erases a history. **Sites that keep versions from
their editors:** refuse `VersionController` and `PageVersionApiController` to them in a
`kernel.controller` listener.

## Restoring a version says so in the history

Pages, snippets, carousels and automations now keep
[where a restored version comes from](/extension/version#go-back-to-a-version), in a new column:
run `php bin/console doctrine:schema:update --force`. Earlier restorations stay unlabelled.
**Sites that override `list.html.twig` or `compare.html.twig` of Version, `studio.html.twig` or
`history.html.twig` of Repurpose, or `automation_history.html.twig`:** copy the new templates.

## Editors open every screen the admin links them to

`ROLE_EDITOR` now opens the media multi-upload, the auto links panel and the carousel
studio, where they restore any version. The page scanner, static generator, template editor
and Git status leave the menu of those they refuse. **Sites that keep these screens from
their editors:** refuse their controllers in a `kernel.controller` listener. **Sites with
their own menu items:** [pass the role of the route](/extension/admin-menu#adding-an-item).

## The admin speaks the language chosen by each user

The [language of an account](/authentication#admin-language) was stored and never applied; an
empty one now follows `default_locale`. **Sites whose `default_locale` is not `en`:** accounts
that never chose were stored as `en` and would turn to English, reset them once with
`php bin/console doctrine:query:dql "UPDATE App\Entity\User u SET u.locale = '' WHERE u.locale = 'en'"`,
and drop `locale: en` from `config/users.yaml` for whoever should follow the site.

## The admin scripts, the block editor and the account emails are translated too

**Sites that override `@pwAdmin/easyadmin_layout.html.twig`:** include
`@pwAdmin/components/script_labels.html.twig` in `configured_javascripts`, or the buttons drawn
by JavaScript stay in English. **Sites that override `password_reset.html.twig` or
`magic_link.html.twig`:** pass `locale: locale` to `trans`, `locale` is the language of the account.

## The admin shows the flat file alerts

Every user of the admin now sees, on each page and for each site, the locks, the conflicts and
the files waiting for a sync. A file newer than the last sync
[locks its site](/extension/flat#editorial-lock-system): run `pw:flat:sync` after a deployment,
or set `auto_lock_on_flat_changes: false`. **Sites that test the admin:** the first `.alert` of a
page may be one of these.

## Flat file locks hold what they promise

A lock taken with `pw:flat:lock --reason="…"` is now a manual one: `pw:flat:sync` no longer frees
it, so end the script that takes it with `pw:flat:unlock`. A lock taken through `/api/flat/lock`
without a `host` now [covers every site](/extension/flat#webhook-lock-api): it refuses the saves of
the admin and `pw:flat:sync <host>`. **Scripts that sync one site under that lock:** unlock first.

## Syncs leave the locked sites alone

`pw:flat:sync` without a host now [leaves out the sites](/extension/flat#webhook-lock-api) under a
webhook lock, and still ends with `0`. The deferred export of a site under a manual or webhook lock
waits for the lock to end. **Sites that run it without a Messenger worker:** it goes with the next
save, or run `pw:flat:sync --consume-pending` after unlocking.

## The carousel studio is translated, and places its errors in the words of its form

**Sites that override `@PushwordRepurpose/studio.html.twig`:** copy the new template,
`repurpose.js` now takes all its texts from the `messages` it defines.

## Newsletter rules and carousel versions are told in words

**Sites that override `@PushwordRepurpose/history.html.twig` or
`@PushwordNewsletter/admin/automation_history.html.twig`:** copy the new templates.
**Sites with their own [trigger source](/extension/newsletter#custom-trigger-sources):** translate
its fields and operators, shown by their names until then.

## `pushword-deploy publish` asks before deleting on production

**Sites with `DELETE=1`:** `publish` now lists the files it would delete and waits for
`delete`, like `push`, and refuses a missing or empty `content/` or `media/`. A script that
runs it unattended stops there when something would be deleted. Set `DEPLOY_BRANCH=main` in
`deploy.conf` to make `push` refuse uncommitted or unpushed code, and drop any copy of that
check from `bin/deploy` ([details](/extension/flat#deploying-a-site-vendorbinpushword-deploy)).

## `pw:page-scan` uses up to four processes and may report more findings

A scan of 100 pages or more is [split over several processes](/extension/page-scanner#parallel-scan).
It also checks the links that `pages_list(excludeAlreadyLinked: true)` used to hide from
one page to the next, so a site can see findings it already had. **Small or shared
servers:** set `pushword_page_scanner.max_workers: 1` to keep a single process.

## The native HTML minifier also writes and compresses the pages

**Sites that set `static_generator.native_html_minifier`:**
[rebuild the executable](/native-acceleration#enable-an-integration) with this release. An
older one makes the build wait for its timeout, log a warning and go on in PHP.
