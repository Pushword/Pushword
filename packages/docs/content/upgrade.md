---
title: 'Upgrade a Pushword installation | Changelog'
h1: 'Upgrade Guide'
publishedAt: '2026-01-30 13:24'
parentPage: installation
---

Before updating, record your version with `composer show pushword/core`. Run
`composer update`, then apply each newer note below, oldest first, for the packages
you use. Releases absent from the table need no extra steps.

Package names omit `pushword/`; `js-helper` is the npm package
`@pushword/js-helper`.

## Release notes

| Version | Packages | What changed |
| --- | --- | --- |
| [1.0.192](/upgrade/1.0.192) | `core` `static-generator` | an HTML entity without its semicolon is decoded in headings, and the Rust workers need a rebuild to match |
| [1.0.191](/upgrade/1.0.191) | `newsletter` | a newsletter can be written and approved by email — run `doctrine:schema:update --force` |
| [1.0.189](/upgrade/1.0.189) | `admin` `core` `newsletter` | each automation email can have its own design — run `doctrine:schema:update --force` |
| [1.0.188](/upgrade/1.0.188) | `core` `newsletter` `repurpose` | newsletter campaigns can set their own Reply-To and require a schema update; exporting a motion project with audio needs FFmpeg on the CMS host; OAuth logins require an email the provider has verified; footer language links lead to the host of each translation; the Rust Markdown worker needs a rebuild — run `doctrine:schema:update --force` |
| [1.0.187](/upgrade/1.0.187) | `core` `static-generator` | hreflang links only name indexable translations; `{class="0"}` keeps its class, `{…}` attributes are applied instead of printed, and the Rust Markdown worker needs a rebuild to match |
| [1.0.185](/upgrade/1.0.185) | `admin` `core` `flat` `link-improver` `newsletter` `page-scanner` `repurpose` `static-generator` `template-editor` `version` | internal links are prefetched on hover; compressed assets get their one-year cache on Apache and LiteSpeed; generated Open Graph images show the H1 as plain text; versions are compared block by block, and open to editors, like the carousel studio and the media multi-upload; a restoration is saved as a version that says where it comes from, and new columns have to be created; the admin speaks the language chosen by each user, and accounts that never chose have to be reset where the site is not in English; the words of its scripts come from a template a layout override has to include; the admin shows the flat file locks, conflicts and pending changes, on every site; a flat file lock with a reason lasts until it is unlocked, and an API lock without a host covers every site; syncs and deferred exports leave the locked sites alone; pushword-deploy publish asks before deleting on production, and push can require a clean pushed branch; pw:page-scan uses up to four processes and may report more findings; the native HTML minifier has to be rebuilt — run `doctrine:schema:update --force`, then `pw:static` |
| [1.0.184](/upgrade/1.0.184) | `newsletter` | the unsubscribe link has a new wording and translation key |
| [1.0.180](/upgrade/1.0.180) | `core` `flat` `link-improver` `page-scanner` `search` `static-generator` `version` `js-helper` | pw:version:prune also removes the history of deleted pages; a forced flat import keeps page ids, and a flat sync what the admin created since the last one; photos added by a flat sync get their variants; the search index is updated after the response; only *.twig files are compiled at warmup; a refused form can be sent again and says why |
| [1.0.179](/upgrade/1.0.179) | `api` `core` `static-generator` `version` | static sites send the HTML Cache-Control header again; default pages gain a main landmark; team changes are journaled in a new table — run `doctrine:schema:update --force`, then `pw:static` |
| [1.0.177](/upgrade/1.0.177) | `repurpose` | carousel text measurement uses Imagick on PHP 8.6 ZTS |
| [1.0.176](/upgrade/1.0.176) | `newsletter` | newsletter campaigns can recheck missing mail domains after a delay — run `doctrine:schema:update --force` |
| [1.0.171](/upgrade/1.0.171) | `core` `page-scanner` `static-generator` | held pages keep published aliases, image alt text and direction follow the page language, scans respect pagination — run `pw:static <host>` |
| [1.0.169](/upgrade/1.0.169) | `admin` `api` `core` `static-generator` | page actions use the Pages token section, RSS feeds follow the site locale, OpenAPI actions share a request body, media tag suggestions load in Twig |
| [1.0.168](/upgrade/1.0.168) | `newsletter` | automation emails require a subject in the admin |
| [1.0.165](/upgrade/1.0.165) | `core` `newsletter` `repurpose` | automation and carousel histories follow page retention, and invalid page numbers render the custom 404 — run `doctrine:schema:update --force` |
| [1.0.164](/upgrade/1.0.164) | `core` `static-generator` | numbered listings use the requested page and link back to the first |
| [1.0.163](/upgrade/1.0.163) | `newsletter` | newsletter automations keep a version history — run `doctrine:schema:update --force` |
| [1.0.161](/upgrade/1.0.161) | `dev-app` | the Docker image uses patched Go libraries and a pinned PEAR installer |
| [1.0.159](/upgrade/1.0.159) | `core` | mobile navigation opens with an accessible button |
| [1.0.158](/upgrade/1.0.158) | `core` | magic-link sessions last up to 100 days |
| [1.0.156](/upgrade/1.0.156) | `admin-block-editor` | move and delete actions in the block editor outline |
| [1.0.155](/upgrade/1.0.155) | `admin` `api` `core` `newsletter` `repurpose` | page co-editing uses a working copy and the site setting also covers Newsletter and Repurpose — run `doctrine:schema:update --force` |
| [1.0.149](/upgrade/1.0.149) | `newsletter` | newsletter campaigns can be paused |
| [1.0.146](/upgrade/1.0.146) | `admin-block-editor` | asterisk emphasis is visible consistently in the block editor |
| [1.0.145](/upgrade/1.0.145) | `core` `page-scanner` `repurpose` `static-generator` | optional Rust binaries need rebuilding; motion rendering needs Node.js 22.19+ |
| [1.0.144](/upgrade/1.0.144) | `api` `core` `dev-app` | the Docker setup uses PHP 8.6, API pagination is bounded, and split markers accept form feeds |
| [1.0.140](/upgrade/1.0.140) | `admin` `core` | the page calendar uses a publication-date index; renamed image replacements keep their uploaded file; image renames reuse stored metadata — run `doctrine:schema:update --force` |
| [1.0.139](/upgrade/1.0.139) | `static-generator` | static exports use Brotli quality 7 by default |
| [1.0.138](/upgrade/1.0.138) | `admin` `api` `conversation` `core` `flat` `newsletter` `page-scanner` `snippet` `static-generator` `version` | editorial API writes need revisions; page reviews, translation reviews, named API tokens, reusable email blocks, snippets and conversations need a schema update; optional native workers need rebuilding, page scan results need regenerating after rollback and incremental static exports need staging space |
| [1.0.137](/upgrade/1.0.137) | `newsletter` | the newsletter cron checks SMS delivery reports |
| [1.0.136](/upgrade/1.0.136) | `newsletter` | newsletter automations can hide the postal address — run `doctrine:schema:update --force` |
| [1.0.135](/upgrade/1.0.135) | `admin` `newsletter` | newsletter calendar assets move to the admin bundle |
| [1.0.133](/upgrade/1.0.133) | `admin` `core` `newsletter` `static-generator` | Symfony 8.2 is required and impersonation uses POST forms |
| [1.0.131](/upgrade/1.0.131) | `api` `core` `flat` | Markdown patches use the shared draft and classic page updates respect co-editing |
| [1.0.130](/upgrade/1.0.130) | `api` `core` `flat` | snapshot sync protects active collaborative page sessions |
| [1.0.129](/upgrade/1.0.129) | `admin` `newsletter` | page editing uses one Save button; admin SMS tests are immediate and campaign quotas exclude tests |
| [1.0.127](/upgrade/1.0.127) | `admin` `core` `repurpose` `version` | page edits use revisions in the admin; carousels keep a version history; new page and snippet snapshots use gzip; collaborative editing saves live — run `doctrine:schema:update --force` |
| [1.0.126](/upgrade/1.0.126) | `repurpose` | carousel text preserves blank lines; carousel API writes use revisions — run `doctrine:schema:update --force` |
| [1.0.124](/upgrade/1.0.124) | `repurpose` | repurpose rejects slide images missing from the media library and fonts not installed; contrast warnings name the text field |
| [1.0.122](/upgrade/1.0.122) | `admin-block-editor` `search` `static-generator` `js-helper` | page saves refresh cached content; french search needs reindexing; editor and client-side search assets need updating — run `assets:install --symlink`, then `pw:search:index` |
| [1.0.121](/upgrade/1.0.121) | `core` | login throttling is set under framework.rate_limiter and counts an IPv6 /64 as one client |
| [1.0.120](/upgrade/1.0.120) | `conversation` | public conversation forms get a honeypot, a signed action and a quota of accepted messages |
| [1.0.117](/upgrade/1.0.117) | `admin-block-editor` | plain-text paste stays inline in the block editor — run `assets:install --symlink` |
| [1.0.116](/upgrade/1.0.116) | `core` | login links offer code recovery; authentication layouts include an introduction block — run `doctrine:schema:update --force`, then `assets:install --symlink` |
| [1.0.113](/upgrade/1.0.113) | `core` `static-generator` | optional on-demand image generation with a local disk budget |
| [1.0.112](/upgrade/1.0.112) | `core` `twigstan` | twig analysis reports guarded access on always-null values; doctrine uses the schema editor API |
| [1.0.110](/upgrade/1.0.110) | `core` `dev-app` | update the Docker base image to FrankenPHP 1.13.5 |
| [1.0.109](/upgrade/1.0.109) | `core` | gallery link overrides apply to one image |
| [1.0.108](/upgrade/1.0.108) | `newsletter` | optional newsletter SMS storage — run `doctrine:schema:update --force` |
| [1.0.107](/upgrade/1.0.107) | `conversation` | conversation notification templates can be overridden; selected messages support delayed delivery — run `doctrine:schema:update --force` |
| [1.0.104](/upgrade/1.0.104) | `core` `static-generator` | native accelerators need rebuilding; page corpus checks need a new index — run `doctrine:schema:update --force` |
| [1.0.103](/upgrade/1.0.103) | `core` `newsletter` | missing media URLs return empty 404 responses; newsletter dates use the editorial timezone |
| [1.0.100](/upgrade/1.0.100) | `newsletter` | newsletter custom designs use configured Twig templates |
| [1.0.98](/upgrade/1.0.98) | `newsletter` | newsletter site filters, planning and preflight; sender profiles and reusable blocks; first-name placeholders — run `doctrine:schema:update --force` |
| [1.0.97](/upgrade/1.0.97) | `admin-block-editor` `newsletter` | automation emails use the block editor |
| [1.0.92](/upgrade/1.0.92) | `core` `quiz` | quiz assessments and API result maps; removed core dependencies |
| [1.0.91](/upgrade/1.0.91) | `admin-block-editor` `quiz` | quiz result templates gain an extension partial |
| [1.0.86](/upgrade/1.0.86) | `repurpose` | motion projects use HyperFrames |
| [1.0.85](/upgrade/1.0.85) | `newsletter` | campaign subjects open their first catalogue action |
| [1.0.84](/upgrade/1.0.84) | `admin` `admin-block-editor` `core` `newsletter` `repurpose` | newsletter statistics require a schema update; tracking and catalogue links change; admin help, editor overrides and audio handling need review — run `doctrine:schema:update --force` |
| [1.0.83](/upgrade/1.0.83) | `admin` `core` `newsletter` | sites created since 1.0.76 can delete the unused demo video; newsletter admin assets moved to their bundle |
| [1.0.81](/upgrade/1.0.81) | `newsletter` | statistics declare their rate bases and source snapshot freshness |
| [1.0.80](/upgrade/1.0.80) | `newsletter` | newsletter reporting records sends and preserves historical opt-outs — run `doctrine:schema:update --force` |
| [1.0.78](/upgrade/1.0.78) | `newsletter` | new newsletter contacts start as prospects; personal email design needs a schema update — run `doctrine:schema:update --force` |
| [1.0.77](/upgrade/1.0.77) | `newsletter` | campaign catalogue notices distinguish routine updates from source failures |
| [1.0.76](/upgrade/1.0.76) | `admin` `core` | sessions close before controllers; page list sorting needs a database index — run `doctrine:schema:update --force` |
| [1.0.74](/upgrade/1.0.74) | `newsletter` | campaigns open a shared multi-source catalogue |
| [1.0.73](/upgrade/1.0.73) | `core` `newsletter` | docker runtime security update; newsletter email designs are reusable; statistics CSV labels unique clickers — run `doctrine:schema:update --force` |
| [1.0.72](/upgrade/1.0.72) | `admin` `core` `newsletter` | audiences gain shared email design settings and Twig presets; media writes are logged on the `pushword_media` channel; file names several media share are reported — run `doctrine:schema:update --force` |
| [1.0.64](/upgrade/1.0.64) | `core` `static-generator` | media searches cache their matches; static builds can cap their parallel workers |
| [1.0.63](/upgrade/1.0.63) | `admin-block-editor` `core` `dev-app` | pasted numbered lists keep their nesting; the Docker image uses patched Go dependencies |
| [1.0.62](/upgrade/1.0.62) | `admin` `admin-block-editor` | editor diagnostics are available in the admin |
| [1.0.61](/upgrade/1.0.61) | `admin` `admin-block-editor` | nested lists and inline formatting survive editing; JavaScript code blocks load correctly |
| [1.0.57](/upgrade/1.0.57) | `admin` `admin-block-editor` `api` `core` | invalid media are refused on every write path; media removal can be vetoed; license values typed with an upload are kept |
| [1.0.56](/upgrade/1.0.56) | `admin` `admin-block-editor` `core` | page and link choices are clearer; page links preserve their host |
| [1.0.53](/upgrade/1.0.53) | `admin` `core` | links to another app's page are absolute outside the default app's hosts; the admin opens each page where its app runs |
| [1.0.52](/upgrade/1.0.52) | `core` | page content is stored with LF line endings; a page saved without a slug takes it from its H1 — run `pw:page:clean` |
| [1.0.51](/upgrade/1.0.51) | `admin` `admin-block-editor` | block editor reuses unchanged exports and undo snapshots |
| [1.0.50](/upgrade/1.0.50) | `admin-block-editor` `core` | the Docker image uses patched Go networking libraries; the heading tool offers the levels the editor widget lists; a block with both an anchor and a class is saved so its class renders |
| [1.0.45](/upgrade/1.0.45) | `admin` `admin-block-editor` `conversation` `core` `flat` `js-helper` | the conversation origins key is `conversation_possible_origins`; `pw:ai-index` without a host exports every site; Mermaid code blocks render as diagrams |
| [1.0.42](/upgrade/1.0.42) | `admin` `conversation` `core` `flat` `newsletter` `page-scanner` `quiz` `repurpose` `snippet` `static-generator` | unused PHP helper APIs removed — run `cache:clear` |
| [1.0.40](/upgrade/1.0.40) | `static-generator` | static sites serve brotli before zstd — run `pw:static` |
| [1.0.39](/upgrade/1.0.39) | `core` | automatic Tailwind builds run once per request or command and wait for completion |
| [1.0.38](/upgrade/1.0.38) | `newsletter` | newsletter markdown renders readable emails and plain responsive images |
| [1.0.37](/upgrade/1.0.37) | `newsletter` | newsletter occurrences can select their public system-link origin |
| [1.0.36](/upgrade/1.0.36) | `newsletter` | newsletter drips deliver synchronously with source guards and occurrence context — run `doctrine:schema:update --force` |
| [1.0.35](/upgrade/1.0.35) | `quiz` | quiz answers require confirmation — run `assets:install` |
| [1.0.34](/upgrade/1.0.34) | `core` `static-generator` | publication commands can target affected sites |
| [1.0.32](/upgrade/1.0.32) | `admin` `api` `conversation` `core` `flat` `static-generator` | page files write dates with their offset, and a date with an offset is stored at that instant; dates without one follow the new `editorial_timezone`, to set only after a forced export; the 404 page is noindex and answers 404 at its own URL |
| [1.0.31](/upgrade/1.0.31) | `core` | the licensable image JSON-LD points `contentUrl` at the page host, not at `base_live_url` |
| [1.0.30](/upgrade/1.0.30) | `admin` `conversation` `core` `static-generator` | super administrators can log in as an editor; custom admin pages extending the EasyAdmin layout miss its banner; the review filter on `referring` is labelled like its form field; a same-line class starting with a digit or an accent stays literal text; the message and review API rejects an unreadable `publishedAt` with a 422 |
| [1.0.27](/upgrade/1.0.27) | `admin-block-editor` `core` `flat` | paragraph attributes on the same line render as markdown; the flat export keeps typographic quotes inside Twig tags |
| [1.0.26](/upgrade/1.0.26) | `static-generator` | static exports retain the published homepage |
| [1.0.25](/upgrade/1.0.25) | `admin-block-editor` `core` `flat` `static-generator` | typography preserves line breaks and supports nested quotations; static generation rejects invalid UTF-8 |
| [1.0.23](/upgrade/1.0.23) | `core` `static-generator` | markdown Tempest cannot render uses CommonMark again instead of a 500; a page failing in a parallel `pw:static` worker fails the build; static `.htaccess` redirects match the exact path |
| [1.0.19](/upgrade/1.0.19) | `js-helper` | front assets build with Vite 8: add `stripBase` to static-copy targets or favicons land in a subdirectory; `base` moves to the top of `vite.config.js` |
| [1.0.18](/upgrade/1.0.18) | `page-scanner` | a page scan no longer stops at 500 errors |
| [1.0.14](/upgrade/1.0.14) | `core` `docs` `new` | agent instructions use AGENTS.md without a CLAUDE.md symlink; colon-containing Markdown link classes render correctly |
| [1.0.12](/upgrade/1.0.12) | `static-generator` | the static export no longer empties the listings of its later pages — run `pw:static` |
| [1.0.11](/upgrade/1.0.11) | `admin` | the page form fetches its parent, variant and translation choices on demand |
| [1.0.10](/upgrade/1.0.10) | `admin` | the admin elevation ramp is back to four levels, `--pw-elevation-3` now meaning dropdown rather than modal |
| [1.0.9](/upgrade/1.0.9) | `core` | VichUploaderBundle moves to 3.0, widening the custom namer signature; body images cached before 1.0.7 pick up their credit `title` |
| [1.0.8](/upgrade/1.0.8) | `conversation` | a conversation form with three steps or more can drive its own step transition |
| [1.0.7](/upgrade/1.0.7) | `admin` `core` | page list row actions moved into a dropdown; the hold switch became a column and `pw_page_holdable()` is gone; the admin has a type scale, corner-radius and elevation tokens, and `<small>` no longer compounds; the media list opens in mosaic and remembers the view you picked; an image that declares a credit now renders it in a `title` attribute |
| [1.0.6](/upgrade/1.0.6) | `core` `flat` | flat imports include new pages in the generated index; `{#id}` block attributes apply before any block, not only headings; `> [!question]` notices fold their answer |
| [1.0.4](/upgrade/1.0.4) | `admin` `admin-block-editor` `core` `dev-app` `new` `page-scanner` `repurpose` `static-generator` | PHP 8.5 required; PHP files use strict types; optional Rust minification, content analysis and Markdown; Tempest renders Markdown by default; contact markup uses core templates; admin links restrict URLs; MariaDB connections use read committed isolation |
| [1.0.0](/upgrade/1.0.0) | `core` `dev-app` | the Docker image uses patched OS and Go dependencies |
| [rc897](/upgrade/rc897) | `admin` `core` `dev-app` `flat` `page-scanner` `repurpose` `static-generator` | production credentials are one-time; authenticated, generated and network surfaces are hardened — run `pw:image:cache` |
| [rc896](/upgrade/rc896) | `admin` `admin-block-editor` `api` `conversation` `core` `newsletter` `quiz` `static-generator` `version` `js-helper` | admin mutations require POST and CSRF; uploads are allow-listed; static quiz results are signed; HTTP headers are hardened |
| [rc895](/upgrade/rc895) | `repurpose` | Pinterest repurpose drafts become single-image Pins with required captions |
| [rc894](/upgrade/rc894) | `flat` | content snapshots accept a dedicated read-only key |
| [rc892](/upgrade/rc892) | `flat` | flat page imports reset omitted frontmatter properties |
| [rc889](/upgrade/rc889) | `core` | the generated media cache can use remote Flysystem storage |
| [rc888](/upgrade/rc888) | `core` `flat` | the Markdown cache expires old fragments; SQLite backups retain ten copies |
| [rc884](/upgrade/rc884) | `conversation` | the conversation form URL can be made relative on a static host that proxies /conversation/* itself |
| [rc883](/upgrade/rc883) | `core` | pw:image:cache counts what its parallel workers reported, and a batch that did nothing fails the run |
| [rc882](/upgrade/rc882) | `core` | a media rename moves the file after the row is committed, and skips the preview it cannot decode; pw:image:cache stops counting non-images as processed |
| [rc880](/upgrade/rc880) | `static-generator` | a static generation poll no longer reports the previous generation timestamp under a worker |
| [rc879](/upgrade/rc879) | `core` `page-scanner` `static-generator` | a background task waiting in a messenger queue reports `queued`, no longer `completed`; background commands can be routed to their own transport |
| [rc878](/upgrade/rc878) | `core` | pw:image:cache sweeps the stale image scratch files it finds |
| [rc877](/upgrade/rc877) | `admin-block-editor` `core` `flat` `newsletter` `page-scanner` `static-generator` | a newsletter audience, campaign or automation can be marked transactional and sent with no unsubscribe link; newsletter contacts keep a consent ledger of every opt-in, confirmation and unsubscribe; the static Caddyfile webp fallback needs a rebuild to fire reliably; render typography keeps quote pairs straight and a number with its unit — run `doctrine:schema:update --force` |
| [rc876](/upgrade/rc876) | `core` | typography keeps markup carrying a `>` inside an attribute intact, and typographs a `<` that opens no tag |
| [rc875](/upgrade/rc875) | `flat` | an unchanged `pw:flat:sync` no longer bumps every page's `updatedAt` and `revision:` |
| [rc874](/upgrade/rc874) | `core` | `pw:image:cache` in parallel no longer dies on a large media library |
| [rc873](/upgrade/rc873) | `core` `quiz` | `fenced_code_pre_class` works for the first time; quiz images size themselves; body images size themselves inside a quiz |
| [rc872](/upgrade/rc872) | `core` | markdown body images take their `sizes` from `body_image_sizes`, settable per app |
| [rc871](/upgrade/rc871) | `core` `js-helper` | links to unpublished pages are restored from the pw_auth cookie instead of an auth probe; `image()` takes a `sizes` argument and defaults to `100vw` |
| [rc869](/upgrade/rc869) | `newsletter` | a newsletter form can be fetched by the front end itself, so a modal loads it on open rather than on every page load |
| [rc868](/upgrade/rc868) | `newsletter` | the newsletter subscribe token is signed instead of session-bound, so a statically generated site keeps CSRF protection on |
| [rc866](/upgrade/rc866) | `newsletter` | audiences carry a postal address, printed at the foot of every mail; confirmation mails are capped per address, so resubmitting no longer resends at once |
| [rc865](/upgrade/rc865) | `admin-block-editor` `core` `flat` | rendered text gets locale-aware typography (smart quotes, non-breaking spaces…); sources stay plain — the editor no longer writes typographic characters and the flat export straightens them |
| [rc864](/upgrade/rc864) | `advanced-main-image` | the main image "∅" format is now labelled None (Aucun in French) |
| [rc858](/upgrade/rc858) | `api` `conversation` | /api/conversation and /api/review each serve only their own type |
| [rc857](/upgrade/rc857) | `newsletter` | the tracking opt-in mail states its purpose in a hint line over a bare confirm button |
| [rc856](/upgrade/rc856) | `newsletter` | newsletter mails can track clicks, behind a double consent — run `doctrine:schema:update --force` |
| [rc853](/upgrade/rc853) | `admin` `admin-block-editor` | the show-more calls accept named arguments, and the editor writes them |
| [rc852](/upgrade/rc852) | `admin` `admin-block-editor` `conversation` `core` `js-helper` | a group can be made collapsible from the block editor, and the legacy show-more markers are parsed, paired and convertible |
| [rc851](/upgrade/rc851) | `quiz` | the quiz question list opts out of the host's prose styling |
| [rc850](/upgrade/rc850) | `admin` `core` `flat` | saving a page in the admin without editing it no longer counts as an edit; a page imported from a flat file gets an author, and editing a page no longer claims its authorship |
| [rc849](/upgrade/rc849) | `admin-block-editor` `core` `flat` | the link panel's style options are named in English so they can be translated; the static build's workers drop the opcache file cache that was killing them; link-improver counts a page's links once, so a site whose links are written absolute gets the density it configured; a flat file edited in the same second as a sync is no longer lost; SQLite enforces the schema's foreign keys and makes a concurrent writer wait rather than fail |
| [rc848](/upgrade/rc848) | `admin` `core` | the Docker account guard and the per-editor unsaved-changes key described in rc845 actually ship here; a new project installs again |
| [rc845](/upgrade/rc845) | `admin` `admin-block-editor` `core` `newsletter` `page-scanner` `snippet` `js-helper` | a forged delivery report can no longer unsubscribe an address; a Docker container no longer seeds a default-credential super admin over a restored database; a missing template degrades instead of 500ing the page; media uploaded after the pages naming them get their usage rows — run `pw:media:usage:rebuild` |
| [rc843](/upgrade/rc843) | `admin` `admin-block-editor` `advanced-main-image` `api` `conversation` `core` `flat` `installer` `link-improver` `newsletter` `page-scanner` `page-update-notifier` `quiz` `repurpose` `search` `snippet` `static-generator` `template-editor` `version` `js-helper` | every bundle registers itself in config/bundles.php and imports its own routes; the markdown body is edited in Monaco instead of EasyMDE |
| [rc842](/upgrade/rc842) | `admin-block-editor` `core` `link-improver` | card lists and galleries lay themselves out from the wrapper |
| [rc841](/upgrade/rc841) | `static-generator` | multilingual static sites serve the localized 404 page |
| [rc840](/upgrade/rc840) | `core` `js-helper` | full-bleed blocks no longer scroll the page sideways |
| [rc839](/upgrade/rc839) | `core` `dev-app` `installer` `page-scanner` | Docker is offered at install time; the page scan sees unreachable hosts again |
| [rc838](/upgrade/rc838) | `admin-block-editor` `page-scanner` | the block editor uploads inline, groups blocks under a div wrapper, links carry any rel, and page-scan tells an unreachable link from a bad status |
| [rc837](/upgrade/rc837) | `admin-block-editor` `core` `js-helper` | pages_list gets a CSS-only horizontal scroller |
| [rc835](/upgrade/rc835) | `admin` `admin-block-editor` `core` `flat` `js-helper` `newsletter` `page-scanner` `static-generator` | the database now knows which pages use which media; admin dates follow the locale; page-scan findings have a code |
| [rc834](/upgrade/rc834) | `core` `newsletter` `page-scanner` `js-helper` | the page scanner reports missing image alts and colliding translation locales, two newsletter contacts can be joined into one, galleries, videos and body images open in the lightbox again |
| [rc833](/upgrade/rc833) | `newsletter` | newsletter contacts can be keyed on a phone number, campaigns carry one body per locale, and bounces can be read over IMAP — run `doctrine:schema:update --force` |
| [rc832](/upgrade/rc832) | `newsletter` | a mailbox of delivery failures can be read back into the list |
| [rc831](/upgrade/rc831) | `search` | the static search endpoint ships a populated index, and an unreadable index rebuilds itself — run `pw:static` |
| [rc830](/upgrade/rc830) | `static-generator` | parallel static workers each get their own opcache file cache |
| [rc829](/upgrade/rc829) | `newsletter` | a fresh install ships real starter content; six unused editorjs twig helpers are gone; automations keep a send ledger |
| [rc828](/upgrade/rc828) | `core` `installer` `new` | the first install is repaired: no destructive installer, a super admin, an AGENTS.md |
| [rc827](/upgrade/rc827) | `conversation` `core` `page-scanner` `repurpose` `snippet` | four more entities expose their columns as properties |
| [rc825](/upgrade/rc825) | `core` | page exposes its columns as properties, with no getter/setter left |
| [rc823](/upgrade/rc823) | `newsletter` | content triggers merged into automations, newsletter entities expose properties — run `doctrine:schema:update --force` |
| [rc819](/upgrade/rc819) | `admin` `core` `js-helper` | htmx 4 in the admin, gated live blocks |
| [rc812](/upgrade/rc812) | `flat` | the deploy resets production even when the push fails |
| [rc808](/upgrade/rc808) | `flat` | the deploy excludes every generated output |
| [rc807](/upgrade/rc807) | `flat` | the deploy counts its deletions before making them |
| [rc805](/upgrade/rc805) | `flat` | the deploy script ships with the package |
| [rc804](/upgrade/rc804) | `api` `conversation` `newsletter` `quiz` | quiz and newsletter API coverage, conversation merge safety |
| [rc803](/upgrade/rc803) | `api` `flat` | one serializer for the flat page file, raw `.md` API intake |
| [rc802](/upgrade/rc802) | `conversation` `flat` `quiz` | flat sync survives split databases — run `doctrine:schema:update --force` |
| [rc799](/upgrade/rc799) | `core` | entity and site state are native properties (PHP 8.4) |
| [rc798](/upgrade/rc798) | `newsletter` `js-helper` | the newsletter form is fetched, and CSRF-protected |
| [rc796](/upgrade/rc796) | `core` `search` | search runs on Loupe 1.0, `pages_list` searches are parsed — run `pw:search:index` |
| [rc787](/upgrade/rc787) | `admin` | the browser no longer strips the rights it uploads |
| [rc785](/upgrade/rc785) | `core` | image rights are read from PNG, WebP and C2PA — run `pw:media:license --all` |
| [rc784](/upgrade/rc784) | `admin` `core` | image license metadata — run `doctrine:schema:update --force`, then `pw:media:license` |
| [rc769](/upgrade/rc769) | `conversation` | the author IP is stored as text — run `doctrine:schema:update --force` |
| [rc757](/upgrade/rc757) | `core` `dev-app` | `pushword/skeleton` renamed to `pushword/dev-app` |
| [rc673](/upgrade/rc673) | `conversation` | review replies |
| [rc650](/upgrade/rc650) | `version` | activity journal — run `doctrine:schema:update --force` |
| [rc637](/upgrade/rc637) | `api` `core` `static-generator` | per-page publication hold, `page-workflow` removed — run `doctrine:schema:update --force` |
| [rc627](/upgrade/rc627) | `core` `flat` | `redirectFrom` authored on the destination page — run `doctrine:schema:update --force` |
| [rc623](/upgrade/rc623) | `api` | the REST API becomes its own bundle |
| [rc621](/upgrade/rc621) | `core` `page-scanner` `js-helper` | unpublished links are restored for logged-in editors |
| [rc589](/upgrade/rc589) | `core` | `image()` is the single entry point for images |
| [rc564](/upgrade/rc564) | `js-helper` | the package installs from GitHub, not npm |
| [rc555](/upgrade/rc555) | `core` | retina fix: the `thumb` filter leaves the default filter sets |
| [rc437](/upgrade/rc437) | `flat` | deferred export runs on Messenger, optional git auto-commit |
| [rc372](/upgrade/rc372) | `admin` `core` | entity, site and content-pipeline overhaul — run `doctrine:schema:update --force`, then `pw:migrate` |
| [rc371](/upgrade/rc371) | `conversation` `core` `installer` | `Dimensions` value object, media filename utils, conversation route |
| [rc341](/upgrade/rc341) | `conversation` `core` `page-update-notifier` | unified notification email service |
| [rc333](/upgrade/rc333) | `admin` `admin-block-editor` `conversation` `core` | template changes (DOM simplification) |
| [rc294](/upgrade/rc294) | `core` | `MainContentSplitter` replaced by a Twig function |
| [rc247](/upgrade/rc247) | `core` `js-helper` | Symfony 8 — run `pw:image:cache` |
| [rc80](/upgrade/rc80) | `admin` `admin-block-editor` `core` `flat` `js-helper` | Sonata to EasyAdmin, Tailwind v4, Markdown-backed editor |
| [rc79](/upgrade/rc79) | `core` | entity cleanup, `pushword/svg` dropped |
