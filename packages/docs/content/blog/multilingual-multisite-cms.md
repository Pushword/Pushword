---
title: 'Multilingual and Multisite CMS for Separate Domains | Pushword'
h1: 'A multilingual CMS for sites on separate domains'
searchExcerpt: 'See how Kelifos links five language sites. Check for missing translations and changes to the source, then verify the local URLs and hreflang links.'
publishedAt: '2026-11-05 10:02'
parentPage: blog
template: /page/blog.html.twig
toc: true
---

A French travel guide can live at `/iles-ioniennes` while its US English counterpart uses `/ionian-islands` on another host. Pushword lets one editorial team manage both sites in a single installation. Give each language page its own slug and publication date, then link it to its translations.

## Five language sites at Kelifos

Kelifos is a travel company that publishes with Pushword. On 30 November 2026, we checked the public HTML of its Ionian Islands guides in five locales. Each returned HTTP 200 and declared its own URL canonical. All five pages listed the same five `hreflang` URLs, including their own. [Sites built with Pushword](/)

| Locale | Ionian Islands guide |
| --- | --- |
| `fr` | [www.kelifos.travel/iles-ioniennes](https://www.kelifos.travel/iles-ioniennes) |
| `en-US` | [us.kelifos.travel/ionian-islands](https://us.kelifos.travel/ionian-islands) |
| `de` | [www.kelifos-reisen.de/ionische-inseln](https://www.kelifos-reisen.de/ionische-inseln) |
| `nl` | [nl.kelifos.travel/ionische-eilanden](https://nl.kelifos.travel/ionische-eilanden) |
| `it` | [it.kelifos.travel/isole-ionie](https://it.kelifos.travel/isole-ionie) |

The White Mountains itinerary in Crete sits under `/crete/randonnee/voyages-liberte/` in French and `/crete/hiking/self-guided/` in US English. We checked all five versions of that itinerary. Each returned HTTP 200 with a self-referencing canonical and the same five `hreflang` URLs. [French](https://www.kelifos.travel/crete/randonnee/voyages-liberte/crete-blanches-montagnes-et-mer-dazur) · [US English](https://us.kelifos.travel/crete/hiking/self-guided/crete-white-mountains-and-azure-sea) · [German](https://www.kelifos-reisen.de/kreta/wandern/individualreisen/kreta-weisse-berge-und-azurblaues-meer) · [Dutch](https://nl.kelifos.travel/kreta/wandelen/individuele-reizen/kreta-witte-bergen-en-azuren-zee) · [Italian](https://it.kelifos.travel/creta/trekking/in-autonomia/creta-montagne-bianche-e-mare-azzurro)

## See which translations need a review

Open **Pages → Translation review** in the admin. Choose the source site
and language, then select the sites and languages you expect for each page.
Each row starts with a source page and shows its linked translations across
the selected sites.

In the demo below, a French guide has four target languages, as in the
Kelifos setup. English was reviewed before the source changed, German is
still a draft, Dutch is missing and Italian has been reviewed against the
current source.

<figure>
  <img src="/media/translation-review.png" width="1075" height="176" loading="lazy"
       alt="Translation review for a demo French guide. English shows Source changed, German shows Draft, Dutch shows Missing and Italian shows Up to date.">
  <figcaption><a href="/media/translation-review.png">View the full-size screenshot</a></figcaption>
</figure>

Open a translation from the table and compare it with the source. When
you have checked it, choose **Mark reviewed**. A later change to the source
heading, search title, navigation label, body or search description flags
it for another review.

## Reproduce the setup on two hosts

In a local Pushword installation, add two entries under `pushword.apps` in `config/packages/pushword.yaml`. `locale` sets the site's default language. `locales` lists its published languages and controls which sitemaps the static generator writes. Here each host has one language. [Install Pushword](/installation)

```yaml
pushword:
  apps:
    - hosts: [guide.example.test]
      name: Travel guide
      locale: en-US
      locales: en-US
      base_url: 'https://guide.example.test'
      flat_content_dir: '%kernel.project_dir%/content/guide.example.test'
      static_dir: '%kernel.project_dir%/static/guide.example.test'
    - hosts: [fr.guide.example.test]
      name: Guide de voyage
      locale: fr
      locales: fr
      base_url: 'https://fr.guide.example.test'
      flat_content_dir: '%kernel.project_dir%/content/fr.guide.example.test'
      static_dir: '%kernel.project_dir%/static/fr.guide.example.test'
```

### Create and link the guides

In the admin, create one page per host. Set the title and slug, choose the locale and publish both pages. Open the **Translations** field of either page and select its counterpart. For a Git workflow, put the pages in the two content directories. Use `host/slug` to refer to a page on another host. [Translations in Flat](/extension/flat#translations-hreflang-sync)

`preparer-un-voyage.md` in `content/fr.guide.example.test/`

```markdown
---
h1: Préparer un voyage
locale: fr
publishedAt: '2026-01-15 09:00+00:00'
---

Notes avant le départ.
```

`planning-a-trip.md` in `content/guide.example.test/`

```markdown
---
h1: Planning a trip
locale: en-US
publishedAt: '2026-01-15 09:00+00:00'
translations:
  - fr.guide.example.test/preparer-un-voyage
---

Notes before departure.
```

Import the French page first so the English file can resolve its translation. Flat creates the reverse link during the same import. Export each host separately.

```shell
php bin/console pw:flat:sync fr.guide.example.test --mode=import
php bin/console pw:flat:sync guide.example.test --mode=import
php bin/console pw:static fr.guide.example.test
php bin/console pw:static guide.example.test
```

Open `preparer-un-voyage.html` and `planning-a-trip.html` in their respective `static/` host directories. Each page should give its own URL as canonical and list these two alternates in the document head.

```html
<link rel="alternate" hreflang="fr" href="https://fr.guide.example.test/preparer-un-voyage">
<link rel="alternate" hreflang="en-US" href="https://guide.example.test/planning-a-trip">
```

### Verify the public URLs before adding a language

Point each domain at its own export directory. Once both are deployed, open the translated pages and confirm the canonical and alternate links use the public HTTPS addresses. Check that the language menu takes readers to the same guide in the other language. The `hreflang` links describe the relationship to search engines. Readers need a visible link in the page template as well. If a translation changes URL, rebuild both sites and give the old URL a redirect on its own host. [Google's hreflang guidance](https://developers.google.com/search/docs/specialty/international/localized-versions) · [Static export](/extension/static-generator)

## Editorial access across sites

The host filter in the admin helps editors find the right page. Default editor permissions cover pages across the installation. Share an installation when all editors can work across sites. Use separate installations for independent clients who need isolated access. WordPress Multisite lets network administrators assign roles to users for each site. [Pushword's security model](/security) · [WordPress Multisite roles](https://developer.wordpress.org/advanced-administration/multisite/administration/#user-access-capabilities)

Give each language page its own publication date. If your readers need an automatic fallback for individual untranslated content, evaluate TYPO3's configurable fallback chains. In Statamic Pro, a localized entry can also inherit field values from its origin. Test how each workflow handles stale translations as well as missing ones. [TYPO3 language fallbacks](https://docs.typo3.org/m/typo3/reference-coreapi/main/en-us/ApiOverview/SiteHandling/AddLanguages.html#fallbacktype) · [Statamic localized entries](https://statamic.dev/knowledge-base/tips/localizing-entries)

Start with one translated page pair. Let an editor who will work across hosts update the guides, then verify the public pages after the next export. [Install Pushword](/installation)
