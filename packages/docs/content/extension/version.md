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
can also be compared and restored. The page form links to the page's
version list (under the *created at* field), where you compare two versions side by side
or restore one. The comparison shows the recorded author for each revision and updates
the labels as you select different revisions.

Restoring leaves the page's current relations (main image, parent, translations and
inherited-from page) unchanged. Restoring an older slug creates no redirect from the
current URL and removes any redirect-only page occupying the restored URL.

Snapshots live in `var/log/version/{id}/` for pages and `var/log/version/{type}/{id}/`
for other entities (`pushword_version.storage_dir`). History is pruned on save: every
version younger than 30 days is kept, then one per day up to 90 days, then one per week.

When [`pushword/snippet`](/extension/snippet) is installed, snippets are versioned too
(a **Versions** action in the Snippet admin).

### Request a page review

Save the page, then open **More actions → Request a review** and choose another
editor. They receive a link to a read-only comparison. With publication on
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
(filters: type, editor, action, host). The author is empty for `pw:flat:sync` and other
CLI writes. The log is never pruned automatically:

```shell
php bin/console pw:version:log:clear           # wipe the whole log
php bin/console pw:version:log:clear --days=90 # only entries older than 90 days
```

### With [Flat](/extension/flat)

Versioning works alongside flat files; restoring a version needs the admin. Without it,
use Git history.
