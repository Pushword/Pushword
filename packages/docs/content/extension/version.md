---
title: 'Page Versioning for Pushword CMS'
h1: Version
publishedAt: '2025-12-21 21:55'
toc: true
---

Keeps a history of every page (and snippet) save, with compare and restore in the
[admin](/extension/admin).

## Install

```shell
composer require pushword/version
```

Register the routes:

```yaml
pushword_version:
  resource: '@PushwordVersionBundle/VersionRoutes.yaml'
```

## Usage

Each create or update stores a gzip-compressed JSON snapshot. Older JSON snapshots
can also be compared and restored. The page form links to the comparison with the
previous version (**See history**, under the *created at* field).

### Compare and take back

The comparison lists the versions by date and author, counts the changes and folds what
did not move. A switch shows it in two ways, and your browser remembers the last one used:

- **Blocks** shows the text as the page renders it, cut into the same blocks as the
  [block editor](/extension/admin-block-editor), with removed and added words marked. What
  the text does not show is listed below it: anchor, class, link target, attached file,
  pages to list. A quiz reads as its questions and answers. Your own components read the
  same way ([name them](#name-your-own-components)). A Raw block shows its text with its
  code one click away, and says so when that code changes too: an attribute, a script, a
  condition. Only a difference that fits none of these shows as code.
- **Markdown** shows the source side by side, and lets you edit it.

Against the current version, each change has a button that takes that block or field back
without touching the others; the start and the end of a group go together. Nothing is
written until **Save changes**, and **Undo** steps back. If someone saves the page in the
meantime, your save is refused rather than overwriting theirs. **Go back to this version**
restores the whole page.

Whoever can edit a page or a snippet can compare its versions, take passages back and go
back to any version whole (`ROLE_EDITOR`). Erasing the history takes `ROLE_PUSHWORD_ADMIN`.

### Go back to a version

A confirmation says what visitors will see: the page online, unpublished, on hold, or
still offline. The restoration is then saved as a new version, on top of the history. It
names who restored, and reads *Restored from the version of 12 March at 14:05* in place of
the edit message, with a link to that version as long as it is kept. The version you leave
stays in the history, and **Undo** in the message that follows goes back to it. The label
goes with the next save. If someone saves in the meantime, nothing is restored.

Taking a single block back is an ordinary edit and carries no label.

Through the [API](/extension/api#version-history), list the versions of a page and restore
one with `If-Match`.

Restoring leaves the page's current relations (main image, parent, translations and
inherited-from page) unchanged. Restoring an older slug creates no redirect from the
current URL and removes any redirect-only page occupying the restored URL.

Snapshots live in `var/log/version/{id}/` for pages and `var/log/version/{type}/{id}/`
for other entities (`pushword_version.storage_dir`). History is pruned on save: every
version younger than 30 days is kept, then one per day up to 90 days, then one per week.

When [`pushword/snippet`](/extension/snippet) is installed, snippets are versioned too
(a **Versions** action in the Snippet admin).

### Name your own components

A Twig function or an included template that is yours, such as
`{{ weather('Chamonix', maxDays: 5) }}` or
`{% include view('/component/newsletterCta.html.twig') with {title: 'News'} %}`, shows as
*Component “weather”*, with each argument that changed under its own name, down to the
entry of a list. Give them names your editors know in your `translations/messages.en.yaml`:

```yaml
versionComponentNewsletterCta: 'Newsletter sign-up' # the template, without its path nor leading _
versionComponentWeather: 'Weather forecast'
versionSettingMaxDays: 'Number of days'
```

### Request a page review

Save the page, then open **More actions → Request a review** and choose another
editor. They receive a link to the same comparison, read-only. With publication on
hold, the reference is the last recorded live revision when available.
Otherwise a published page is compared with its previous saved revision.
A new draft can be submitted without a reference.

A review keeps a copy of both revisions with their authors, when known. It names the
requester and the assigned editor, who can mark the submission as reviewed or request
changes with an optional note. Find the response in the page's **Review requests**.
After further edits, the older review stays in the history and a new request can cover
the new revision. Publish the page through the normal page controls.

If mail delivery is unavailable, share the saved review link with the assigned
editor. Use a configured mail transport to send review links automatically.

### Activity log

Every create, update and restore is also recorded, with its author, in the
`version_log` table, shown newest first in the read-only **Activity log** admin page
(filters: type, editor, action, host). A restore also gives the date of the version it
took back. The author is empty for `pw:flat:sync` and other
CLI writes. [`pw:version:prune`](#retention) drops the entries of deleted pages; the others
stay until you clear them:

```shell
php bin/console pw:version:log:clear           # wipe the whole log
php bin/console pw:version:log:clear --days=90 # only entries older than 90 days
```

### Change journal

Everything else the team changes in the admin, an editor or the API goes to the
`change_log` table: accounts, media, settings, messages, and your own entities without
any configuration. Each entry names its author (and the API token used) and holds the
values before and after an update, or the whole row on deletion.

Super admins read it in **Change journal** and restore an entry from its detail page. A
restoration is refused when the item changed since, so nothing newer is overwritten. A
deleted row, including a page, comes back under its original identifier. Creations are
recorded without their values, and passwords and tokens are never stored: an entry that
contains one cannot be reverted, except for a deleted row where the column may be empty.

Commands, visitors and customers write nothing. Page and snippet edits stay in their own
history; only their deletion is journaled here.

```yaml
# config/packages/pushword_version.yaml
pushword_version:
  changes: true        # false turns the journal off
  retention_days: 365
  tracking:
    App\Entity\Customer: private
```

| `tracking` | Keeps |
| --- | --- |
| `full` | Values before and after, whole row on deletion (default) |
| `names` | Names of the changed fields, whole row on deletion |
| `deletions` | Whole row on deletion only |
| `private` | Author and names of the changed fields, never a value: for personal data |
| `off` | Nothing |

The setting applies to subclasses too. Decorate
`Pushword\Version\Change\ChangePolicyInterface` when your editors sign in outside the
Pushword firewall. For a write Doctrine does not see (DBAL, a file), call
`ChangeJournal::record($type, $id, $before, $after)` once it has succeeded.

### Replaced and deleted media

The previous file of a media replaced, rotated or deleted is moved to
`pushword_version.media_archive_dir` (default `var/log/version/media`), and restoring the
journal entry puts it back. Keep this directory outside the public one, on the same
filesystem as the media. Files stay 30 days (`media_retention_days`, `0` keeps none).
Remote storages are not archived.

### Retention

Schedule the retention daily:

```shell
php bin/console pw:version:prune
```

Besides the journal entries and archived media past their retention, it:

- deletes the versions and activity log entries of pages and snippets that no longer exist,
  30 days after their last version. While the change journal can still restore the item,
  its history stays;
- applies the version retention to pages nobody saves any more, and compresses the
  snapshots written uncompressed by older releases;
- compacts a SQLite database once a quarter of its file is empty.

### With [Flat](/extension/flat)

Versioning works alongside flat files; restoring a version needs the admin or the
[API](/extension/api#version-history). Without them, use Git history.
