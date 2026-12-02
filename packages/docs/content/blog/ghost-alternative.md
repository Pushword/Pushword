---
title: 'A Ghost alternative for a public blog and free newsletter | Pushword'
h1: 'A Ghost alternative for a public blog and a free newsletter'
searchExcerpt: 'Prepare a free email newsletter from a Pushword article, automate recurring sends and map your Ghost content and subscribers before moving.'
publishedAt: '2026-11-01 10:01'
parentPage: blog
template: /page/blog.html.twig
toc: true
---

Pushword fits a public blog when your team wants to keep the articles in
Markdown and send a free newsletter from the same site. With the Newsletter
extension, editors can prepare a one-off campaign from an article or
automate sends for recurring posts. For paid subscriptions with member-only
posts, Ghost combines access control,
[paid tiers and Stripe billing](https://ghost.org/integrations/stripe/) in
the publication itself. Keep that setup when reader accounts and recurring
payments are part of what you sell.

## Prepare an email from an article

Create an audience in Pushword's **Newsletter → Audiences** for the public
blog. Put the [signup form](/extension/newsletter#getting-started) on the
site. Double opt-in is the default. For the first rehearsal, use an audience
with only your own confirmed test address.

On a saved article, choose **More actions → Prepare a newsletter**. The
campaign editor starts with the article heading as the subject, its opening
as the email body and a link to the public page. Choose your audience and,
if needed, refine it with a segment. Check the email preview and the estimated
number of contacts the campaign can reach, then save the draft.

When the email is ready, use **Review and send** to check it and authorize
delivery. If you publish a static site, check that the article URL is live
before sending the email. [Campaign setup](/extension/newsletter#campaigns)

## Send an email when a new post goes live

Create a publication automation with source `page`. Set the host to your blog
and use this condition to include its articles:

```json
[{"field": "slug", "op": "startsWith", "value": "blog/"}]
```

Add a step with the subject `New article: {{ page.h1 }}` and this Markdown
body:

```markdown
[Read {{ page.h1 }}]({{ page.url }})
```

Allow time for a static site to deploy before the email goes out. Publish
an article after the automation's start date, then run
`php bin/console pw:newsletter:tick` when the step is due.
On a live site, run the tick on cron and use a configured SMTP transport.

In the [integration test](https://github.com/Pushword/Pushword/blob/main/packages/newsletter/tests/Trigger/PageAutomationTest.php),
one due post produces one email with the article's absolute URL. Running the
trigger again leaves the article handled. For a live rehearsal, open the email
and follow its article link before adding the production audience.

[Ghost offers three choices when publishing](https://ghost.org/help/delivering-emails/).
You can publish to the web, send by email, or do both at once. In Pushword,
page publication and a manual campaign have their own controls. A publication
automation sends email for pages that meet its conditions.

Ghost also lets members choose between [multiple newsletters](https://ghost.org/help/setup-email-newsletters/)
in their account preferences. [Ghost Analytics](https://ghost.org/changelog/6/)
brings web traffic, newsletters and member conversions into one dashboard.
Pushword reports on email campaigns and tags links for your site analytics.
If you are moving several newsletters, map each one to a Pushword audience
and check which lists each reader agreed to receive.

## Take inventory before moving a Ghost site

[Ghost exports](https://ghost.org/help/exports/) content and settings as JSON,
member records and per-post analytics as separate CSV files, and redirects
and routes as YAML. Export the media
too. Ghost(Pro) can include it in the archive. For a self-hosted site, copy
the media from the server.

Pushword Flat imports Markdown with YAML front matter. Convert one Ghost
post first and compare the rendered page with the original. Ghost cards and
theme code need separate work. Keep each post's public path where possible.
For paths that change, [test each redirect](/blog/seo-cms).

Review the members export before creating contacts. Import into the audience
only the readers whose email consent you can carry over, and preserve
opt-outs. Pushword's [newsletter API](/extension/newsletter#api) can
create a contact with `status: "subscribed"` when consent has already been
collected. Treat paid members, billing records and email permissions as
separate parts of the migration. Keep a copy of the original export.

Before switching providers, send the same post to a test audience on the
new site and check the article and unsubscribe links in the inbox. Switch off
the old sender before sending to the production audience in Pushword.
