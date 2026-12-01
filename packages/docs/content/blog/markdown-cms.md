---
title: 'Open-source Markdown CMS with a web editor and Git | Pushword'
h1: 'A Markdown CMS with a web editor and Git'
searchExcerpt: 'Edit a Pushword page in the browser, review it as a Markdown diff in Git, and publish it dynamically or export static HTML.'
publishedAt: '2026-11-30 10:08'
parentPage: blog
template: /page/blog.html.twig
toc: true
---

An editor changes the opening hour on a site. A developer reviews that same change in Git. With Pushword's Flat extension, both work on a page that can travel between the browser editor and a plain Markdown file with YAML front matter.

Pushword serves the live page from a Doctrine database. SQLite is the default, and Flat syncs the page with files on disk. A [static export](/extension/static-generator) can then serve the generated HTML on a host that only needs the output files.

## Follow one page through the editor and Git

Use a new local [Pushword installation](/installation), which includes Flat and the static generator. In `config/packages/pushword.yaml`, set the host and tell the generator to copy media and assets into the export.

```yaml
pushword:
  apps:
    - hosts: [127.0.0.1]
      base_url: 'http://127.0.0.1:8004'
      static_symlink: false
```

Run the local server with `php -S 127.0.0.1:8004 -t public/`. Create the directory `content/127.0.0.1` and save the following as `repair-night.md`. The filename becomes the page URL. The past date makes the sample page public after import.

```markdown
---
title: Repair night at the community workshop
publishedAt: '2025-01-15 18:00'
---

Doors open at 18:00.

Bring the item you want to repair.
```

```shell
php bin/console pw:flat:lint 127.0.0.1
php bin/console pw:flat:sync 127.0.0.1 --page=repair-night --mode=import
```

In a Git checkout, stage the sample file as your baseline with `git add content/127.0.0.1/repair-night.md`. In the admin, open the page and change the sentence to `Doors open at 18:30.` Save it, then export the page to see the change on disk.

```shell
php bin/console pw:flat:sync 127.0.0.1 --page=repair-night --mode=export
git diff -- content/127.0.0.1/repair-night.md
```

The export also writes CMS metadata. Here is the content change in the diff.

```diff
-Doors open at 18:00.
+Doors open at 18:30.
```

Edit the file to say `Doors open at 19:00.` Run the lint and import commands again. The new time appears on `/repair-night` and in the admin. Generate the site to check that the static HTML shows the same time.

```shell
php bin/console pw:static 127.0.0.1
```

With the default output path, find the page in `static/127.0.0.1/repair-night.html`. Copy the whole output directory if you serve it on a separate host. [Static generator settings](/extension/static-generator#configure)

## Decide how the site gets published

Run the [deferred export worker](/extension/flat#deferred-export-git-auto-commit) to write admin saves to disk. Commit the diff yourself or configure automatic Git commits.

If both copies change between syncs, Flat keeps the newer version and saves the other as a conflict file. Use editorial locks to coordinate edits across the admin and files. [Git deployment and locks](/extension/flat-git-workflow)

Treat the Markdown directory as part of your backup. Back up the database and media as well if you need to restore the running site. User accounts or extension data may have their own storage and backup requirements. [Flat sync and backups](/extension/flat)

## Storage trade-offs in other flat-file CMSs

| If your project needs this | Start here |
| -------------------------- | ---------- |
| Files as the live content store on a PHP host | [Grav](https://site.getgrav.org/features) stores content in files and offers a browser admin. [Typemill](https://docs.typemill.net/developer-basics/content) stores live pages as Markdown, metadata as YAML and drafts in a separate editor-specific text format. |
| Markdown and a control panel in a Laravel project | [Statamic](https://statamic.com/flat-file-cms) runs on Laravel and can serve dynamic pages from its files. Automatic Git commits from the control panel are a [Pro feature](https://statamic.dev/control-panel/git-automation). |
| A Symfony application with editorial pages | Pushword combines a Doctrine-backed site with Markdown files you can review in Git. The [Symfony CMS walkthrough](/blog/symfony-cms) adds a typed field to that setup. |

If the file round trip fits your project, [install Pushword locally](/installation) and run it on a page you maintain. Check the exported Markdown against the original before you move the rest of the site.
