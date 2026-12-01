---
title: 'An SEO CMS for site migrations and internal linking | Pushword'
h1: 'An SEO CMS for moving URLs and fixing internal links'
searchExcerpt: 'Move a page in Pushword with a 301 redirect. Check the rendered canonical, search description, sitemap and internal links before launch.'
publishedAt: '2026-11-14 10:04'
parentPage: blog
template: /page/blog.html.twig
toc: true
---

If you move a page during a redesign, check where the old URL sends visitors.
Then open the replacement and inspect its canonical URL and sitemap entry.
Test a link from another page to catch any extra redirect.

Pushword puts the search description and redirects on the page. That keeps
them with the content when you review changes in Git. Its Page Scanner and
link graph check the resulting site. The example below is a tested move of
one URL on a local Pushword installation.

## Move a returns policy

Suppose `/shop/return-policy` moves to `/help/returns`. Use a staging copy
whose Flat files are up to date with the database. Move
`shop/return-policy.md` to `help/returns.md` in the site's content directory.
Set `redirectFrom` on the moved page with the old path and status code:

```markdown
---
title: 'Return a purchase within 30 days'
h1: 'Returns'
searchExcerpt: 'Check the return window and prepare your parcel.'
redirectFrom:
  shop/return-policy: 301
publishedAt: '2026-01-15 09:00'
---

Send your parcel back within 30 days.
```

Run `php bin/console pw:flat:sync example.com --mode=import` from the app root.
Use a full import from a complete staging copy so Flat can remove the old page
record. A full import also removes other pages absent from the source files.
In the admin, changing the slug on the existing page adds the old path to
its redirect list.

Before deploying a larger move, map each old URL to its closest replacement.
Google recommends a permanent HTTP redirect for each permanent move and
internal links pointing to their final URLs.
[Google's site move guide](https://developers.google.com/search/docs/crawling-indexing/site-move-with-url-changes)

Before the test move, the old URL was live and the new one returned a 404.
The shipping page still linked to the old path during the rehearsal.

| Check | Result in the test |
| --- | --- |
| Request `/shop/return-policy` | HTTP `301` with `Location: /help/returns` |
| Request `/help/returns` | HTTP `200`, a self-referencing canonical and the search description above |
| Follow the returns link on `/shop/shipping` | The rendered anchor goes directly to `/help/returns` |
| Inspect `/sitemap.xml` | Includes `/help/returns` and omits the redirected URL |

Change the link in `shop/shipping.md` to the new path as part of the move.
Pushword's [redirect handling](/extension/flat#internal-redirects-redirectfrom)
caught the old reference in this test. Updating the source keeps the Markdown
accurate when it is read outside Pushword.

## Check the rendered links before release

Run these commands from the application root. Replace `example.com` with the
configured site host. Remove `--skip-external` to verify outbound links as well.

```shell
php bin/console pw:page-scan example.com --skip-external --format=text
php bin/console pw:link:graph example.com --page=help/returns --format=text
```

The test graph showed `shop/shipping` as an inbound source for
`help/returns`. Repeat the check on pages people should find through the
navigation.
The [link graph](/extension/page-scanner#link-graph) reports inbound links and
depth from the homepage. Its scan sees the first page of paginated lists, so
check links that appear deeper in a listing separately.

The optional [Link Improver extension](/extension/link-improver) can insert
links using keywords in each target page's `name` field. After installing it, run
`php bin/console pw:link-improver --host=example.com --simulate --format=text`
and inspect the anchor and destination pairs. For the shipping page above,
keep the editorial link in Markdown. It belongs in the instructions every
customer reads.

Inspect the deployed responses as well. If you export to a static host, verify
how that host serves the [generated redirects](/extension/static-generator).
A redirect stub on GitHub Pages and an HTTP `301` on Apache behave differently.

## Redirect and editorial tools in Pushword, Yoast and Webflow

| If your team needs | Check this workflow |
| --- | --- |
| Page content, URL history and link checks in a PHP deployment | Pushword can store redirects beside the Markdown and run the scanner from the command line. The [variant guide](/variant-pages) also covers near-duplicate pages that share a canonical. |
| On-screen readability feedback and suggestions as editors write | WordPress with Yoast provides a [readability analysis](https://yoast.com/features/readability-analysis/). Yoast SEO Premium adds [internal link suggestions](https://yoast.com/help/how-to-use-the-yoast-seo-internal-linking-tool/) and its [redirect manager](https://yoast.com/help/the-redirect-manager-in-yoast-seo-premium/). |
| A hosted visual editor with redirects managed in site settings | Webflow supports [301s and wildcard paths](https://webflow.com/webflow-way/seo/site-level-seo). Export the existing map first, since [a CSV import replaces it](https://webflow.com/updates/301-redirect-management). |

[Zensical Studio Pro](https://zensical.org/studio/features/) takes a different
approach for docs in Git. Its rename and move tools update references in the
workspace. Pushword can redirect the old URL and surface inbound links with
its link graph. Update those links in the Markdown to keep them correct
when the files are read or reused outside Pushword.

Pushword's scanner checks the published page and its links. If your editors
depend on a readability score or focus-keyword feedback while writing, include
that editorial step when you evaluate a move. After launch, use Search Console
to check which URLs Google indexes and which queries bring visitors.

[Install Pushword](/installation) and rehearse a move with one page from your
own URL inventory.
