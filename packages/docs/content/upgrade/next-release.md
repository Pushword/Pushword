---
title: 'newsletter campaigns can set their own Reply-To and require a schema update; exporting a motion project with audio needs FFmpeg on the CMS host; OAuth logins require an email the provider has verified; footer language links lead to the host of each translation; the Rust Markdown worker needs a rebuild'
publishedAt: '2099-01-01 00:00'
parentPage: upgrade
run: 'doctrine:schema:update --force'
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

**Concerns:** `pushword/core`, `pushword/newsletter`, `pushword/repurpose`

## Reply-To on a campaign

A campaign can replace the Reply-To of its sender profile or audience; existing campaigns keep the inherited address.
Run `php bin/console doctrine:schema:update --force` to add the column. See [Reply-To of one campaign](/extension/newsletter#reply-to-of-one-campaign).

## Repurpose exports carry no metadata

Every export now drops the metadata of its pictures and sounds. **Sites that run `pw:repurpose:motion` on a carousel with audio:**
install FFmpeg on the CMS host, or set `repurpose.ffmpeg_binary`; without it the command refuses to export the recording.
See [No metadata leaves with an export](/extension/repurpose#no-metadata-leaves-with-an-export).

## OAuth logins need a verified email

A login is refused unless the provider confirms the email; `/login/oauth/{provider}`, which always answered with an error, works again.
**Only sites with an OAuth client, or with their own copy of the start route or authenticator.**
On Microsoft, set `tenant` to your directory ID and `default_end_point_version: '2.0'`; with `common`, add the `xms_edov` claim to the ID token. Port the check to a custom authenticator. See [Verified Emails](/authentication#oauth-verified-email).

## Footer language links lead to the right host

A translation served by another host was linked on the current one, a 404.
**Sites that override `alternate_links.html.twig`:** link with `page(translation)` instead of `page(translation.realSlug)`.

## Rust Markdown worker

Code spans that follow an unclosed run of backticks render as PHP renders them.
**Sites using `pushword.native_markdown_renderer`:** rebuild and deploy `pushword-content-analyzer` with this release; an older worker still prints them as text.
