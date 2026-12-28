---
title: 'Markdown Block : Markdown adapted for WYSIWYG block editor'
h1: 'Markdown Block'
publishedAt: '2025-12-21 21:55'
toc: true
---

Pushword renders CommonMark-style Markdown with Tempest, plus rules that keep it
interchangeable with a WYSIWYG block editor. Syntax Tempest cannot render faithfully
falls back to CommonMark. Usual Markdown works unchanged.

## Blocks and attributes

Content is **parsed block by block**, not as a single document. Blocks are
**separated by a blank line**. A block starting with `<` passes through as raw HTML, its
Markdown left unrendered even when it opens with inline markup such as `<strong>`. HTML
may therefore contain blank lines, and a block of text between two of them is rendered
as Markdown (see [Groups](#groups)).

**Attributes** can be defined using the syntax `{#attribute-name}`, placed on a separate line just **before** the Markdown block it applies to. For a paragraph, `{.ico-tip} Text with **emphasis**` also works on one line, with an id or several attributes too (`{#tip .note} Text`), and inside a blockquote (`> {.ico-tip} Text`). The line directly under a fenced code block works as well: its attributes go to the `<code>` element. Named attributes are accepted everywhere (`{class="note" title="A tip"}`). Escape the brace to keep it as text: `\{.ico-tip} Text`. _The separate-line form is conflicting with Prettier Markdown._

Advanced content types such as **galleries**, **attachments**, or **page lists** are supported through **Twig functions**. They work in any page body: Twig is not a separate step of the default chain but runs inside the `Markdown` filter, on each block before it is rendered, so a failing call degrades its own block only.

_Twig syntax inside inline code, a code block or a `<pre>` element is not executed. To run Twig in code, write the `<code></code>` HTML yourself._

A page's `main_content_filters` front matter **replaces** the filter chain rather than extending it: `main_content_filters: twig` runs Twig alone, with no Markdown and no link filters. A site can forbid the override with `entity_can_override_filters: false`.

### Image descriptions

`![A blue lake](lake.jpg)` sets the image's alt text directly. With `![](lake.jpg)`,
Pushword looks up the media's alt text in the page language and falls back to the
default description if that translation is missing.

### Twig filters

Two filters expose the parser in templates:

- `{{ text|markdown }}` — full block-level rendering (paragraphs, headings, lists, tables…). The output is wrapped in block tags: a one-liner becomes `<p>…</p>`.
- `{{ text|markdown_inline }}` — inline-only rendering, for text injected inside existing markup (a component lede, a caption, a subtitle): `<p class="lede">{{ lede|markdown_inline }}</p>`. Links, emphasis, inline code, strikethrough, `{attributes}` and Pushword inline shortcodes render exactly as with `markdown`, but no block tag is ever emitted. Block syntax (`#`, `-`, `>`, tables…) stays literal text, and blank lines don't create paragraphs — meant for one-line inputs.

Both filters mark their output HTML-safe and pass raw inline HTML through as-is.

## Date shortcodes

Write these directly in page content. Names are in the site's locale.

| Shortcode | Output |
| --- | --- |
| `date(Y)`, `date(Y-1)`, `date(Y+1)` | current, previous or next year |
| `date(M)` | current month name (`date(B)` is an alias) |
| `date(A)` | current weekday name |
| `date(e)` | current day of the month |
| `date(S)` | summer season year: the current year until September, the next from October |
| `date(W)` | winter season year: the current year until March, the next from April |
| `yearsSince(2014)`, `yearsSince(2014-06-15)` | years elapsed, see below |
| `durationSince(2014)`, `durationSince(2014-06-15)` | elapsed months below two years, then years, with a localized unit |

They also resolve in titles, descriptions and other fields read through `pw(page)`.
Inline code and fenced code blocks stay literal. The
[page scanner](/extension/page-scanner#date-shortcodes) reports a `date()` left
unresolved in the rendered HTML.

### Years since a year or date

```markdown
We have yearsSince(2014) years of experience.
Our association is yearsSince(2014-06-15) years old.
```

A year alone subtracts the starting year from the current year and changes on
January 1. A full date uses `YYYY-MM-DD` and counts completed years, changing on
each anniversary. Only the number is generated; keep the unit and its translation
in the content. Future values produce negative completed years; invalid dates stay
as written.

### Duration with an automatic unit

```markdown
Our association has existed for durationSince(2025-06-15).
```

`durationSince()` counts completed months while the duration is below two years,
then completed years from the second anniversary. The number and unit are formatted
in the site's locale, including plural forms: `1 month`, `18 months`, `2 years` in
English; `1 mois`, `18 mois`, `2 ans` in French. Do not add a unit after the shortcode.
A year alone starts on January 1. Future dates produce negative durations; invalid
dates stay as written.

Markdown fragments containing `yearsSince()` or `durationSince()` refresh daily.
Pages served as static HTML or through a full-page cache must be regenerated to
show the updated duration.

## Groups

Consecutive blocks can be wrapped in a single `<div>` by placing an opening and a
closing tag as blocks of their own (blank-line separated). The markdown between the
two lines is rendered normally — the renderer passes the wrapper through as-is:

```markdown
<div id="pricing" class="grid md:grid-cols-2">

## Plan A

## Plan B

</div>
```

The block editor shows the pair as **Group** markers carrying the anchor and the
classes; the markers are inserted and deleted together. It only claims a `<div>`
line whose attributes are `id` and/or `class` — anything richer stays a Raw block.

## Collapsible blocks (read more)

A group can wrap its blocks in a collapsible block instead of a `<div>` — the
**Collapsible** checkbox on the Group marker, or the call written by hand:

```markdown
{{ startShowMore('itinerary', 'mt-8') }}

## Day 1

## Day 2

{{ endShowMore() }}
```

- **The first argument is the block id**, used to deep-link into it (`#itinerary`) and
  to remember that the reader opened it. Omitted, it is derived from the page slug, so
  it stays the same from one render to the next.
- **The second is a class for the wrapper**, which holds the toggle, the content and
  the button — spacing and width belong here, layout does not. For a collapsible grid,
  nest a plain group inside. To pass only a class, name it:
  `{{ startShowMore(showMoreExtraClass: 'mt-8') }}`.
- `endShowMore()` takes the gradient classes fading the cut-off text, when the page
  background is not white: `{{ endShowMore('via-gray-100 to-gray-100') }}`.
- Blocks nest, and rendering goes through `/component/show_more.html.twig` — override
  it in your theme to restyle the button or the fade.

An older spelling, `<!--start-show-more-->` / `<!--end-show-more-->`, still renders the
same and still shows up as a Group in the editor. It carries neither id nor class:
`pw:show-more:convert` rewrites it to the call above.

## Notices

A blockquote whose first line is a `> [!label]` marker renders as a notice — the
syntax [DocFX](https://dotnet.github.io/docfx/) introduced and GitHub adopted, with
Obsidian's tolerance: the label is case-insensitive, and a title may follow it on the
same line.

```markdown
> [!warning] Version
>
> Last updated: August 2026. Corrections welcome via [GitHub issues](/contribute).
```

- **The label is free.** `note`, `tip`, `important`, `warning` and `caution` ship with
  a palette, `question` with a component of its own (below); any other label
  (`sponsored`, `deprecated`…) renders neutral and is yours to style — the wrapper
  always carries `notice notice-<label>`.
- **The title is optional.** Without one, the label is displayed instead (`[!note]` →
  "Note"), so the level never rests on colour alone.
- **The body is ordinary Markdown** — paragraphs, lists, links, images.
- An `{#anchor .class}` line placed above the notice applies to it, as for any block.
  It can also close the marker line — `> [!warning] Version {#version}` — the way a
  heading takes its anchor; write both and they merge.
- Rendering goes through `/component/notice.html.twig`: override it in your theme to
  change the palette, add icons, or drop the wrapper entirely. Notice fragments
  use the active theme on every render, outside the shared Markdown fragment cache.

A blockquote that does not open with a marker stays a plain blockquote, so quoting
someone is unaffected.

### A folded question

`> [!question]` has a component of its own: the answer folds into a `<details>`, and the
notice carries [schema.org](https://schema.org/Question) microdata — the title as `name`,
the body as the `text` of an `acceptedAnswer`.

```markdown
> [!question] Can luggage be carried between night stops?
>
> Wherever a road serves the night stop, yes — it works on the Tour du Mont-Blanc.
```

The answer stays in the HTML while folded, so find-in-page reaches it — browsers open a
`<details>` on a match — and so does a crawler.

The bundled template emits a top-level `Question`. To declare FAQ pages, add
`itemprop="mainEntity"` to your own
`component/notice/question.html.twig` and the
`itemscope itemtype="https://schema.org/FAQPage"` scope to the content container.

### A component per label

A label can own a template: `> [!faq]` renders through
`/component/notice/faq.html.twig` when the site defines one, and through the generic
notice otherwise — a Markdown syntax for editorial block components (a FAQ entry, a
definition, a step) instead of a Twig `include`:

```markdown
> [!faq] Can luggage be carried between night stops? {#carry-luggage}
>
> Wherever a road serves the night stop, yes — it works on the Tour du Mont-Blanc.
>
> It does not on high-altitude refuges, where you carry what you sleep with.
```

The template receives the same variables as the generic notice — `title` (the text
after the label), `content` (the body, already rendered), `id`, `class` — plus
`params`, the other attributes of the `{…}` line, so `{#carry-luggage tag="h2"}`
reaches it as `params.tag`.

Multi-field components (a call-to-action with a title, a button label and a URL) do
not fit a title-plus-body shape: use a [snippet](/extension/snippet) and its parameter
schema for those.

## Mermaid diagrams

Use a fenced code block with the `mermaid` language. In the block editor, insert a
**Code** block and select **mermaid**: the diagram preview follows your edits, and
syntax errors appear below the source. The saved content remains Markdown.

````markdown
```mermaid
flowchart LR
    A[Write Markdown] --> B[Preview in the editor]
    B --> C[Publish the diagram]
```
````

The default frontend renders diagrams as SVG with the official Mermaid library,
loaded from the site's assets only when a diagram is present. Without JavaScript,
or if rendering fails, the code stays readable. Mermaid's strict security mode
disables diagram click actions and encodes HTML labels.

For flowcharts that need explicit row and column placement, set `layout: grid`
in the [diagram configuration](https://mermaid.js.org/syntax/grid-layout.html#enable-the-layout).

Custom themes overriding the base template's `script` block must retain `parent()`,
which loads these assets, or include them through Twig's `asset()` function:

- Stylesheet: `bundles/pushwordcore/mermaid/front.css`
- Script with `type="module"`: `bundles/pushwordcore/mermaid/front.js`

Include `bundles/pushwordcore/mermaid` in `static_assets` when exporting a static
site that does not already copy `bundles`. Syntax highlighters must exclude
`code.language-mermaid`. Use `accTitle` and `accDescr` in diagram definitions to
provide accessible titles and descriptions.

## Tables

Standard GFM table syntax is supported. You can merge cells horizontally using `->` as the cell content — it merges into the preceding cell via `colspan`.

```markdown
| Service         | Identifiant | ->             |
| --------------- | ----------- | -------------- |
| Authentication  | auth        | oauth.provider |
```

Renders as a table where "Identifiant" spans two columns. Multiple `->` cells can follow each other to span more columns.

_Note: `->` in the first cell of a row has no effect (no preceding cell to merge into)._

### Column alignment

Per-column alignment uses the GFM delimiter row: `:---` (left), `:--:` (center), `---:` (right). The block editor's column menu writes these markers for you.

```markdown
| Name  | Price | Qty  |
| :---- | ----: | :--: |
| Apple | 1.20  | 3    |
```

### Sticky header

Add the `{.table-sticky-header}` block attribute on the line before a table to pin its heading row while scrolling (in the editor and on the front). The block editor's "Sticky heading" toggle adds it for you.

```markdown
{.table-sticky-header}

| Col 1 | Col 2 |
| ----- | ----- |
| Val   | Val 2 |
```

## Example

```markdown
{#example-content}

## Example Content

{#mainParagraph}
This is a paragraph.

{#mainGallery}
{{ gallery(['piedweb-logo.png', '1.jpg', '2.jpg', '3.jpg']) }}
```

## Typography

Rendered text gets locale-aware typography — smart quotes (`"…"` becomes
`« … »` in French, `“…”` in English, `„…“` in German), curly
apostrophes (`l'ami` → `l’ami`), ellipsis (`...` → `…`), dimensions
(`30 x 40` → `30 × 40`), `(c)` `(r)` `(tm)`, and the French non-breaking
spaces before `: ; ! ?`. Dashes are never touched.

The sources stay plain ASCII: the characters above only exist in the rendered
HTML, applied by the `Typography` entity filter after markdown rendering.
`pre`, `code`, `script`, `style`, `svg` and comments are left untouched, and
the flat export straightens any typographic quote or non-breaking space that
found its way into a page, so `.md` files remain greppable and diff-friendly.
Code and Twig tags (`{{ }}`, `{% %}`) keep their bytes: a straightened `’`
would close a single-quoted Twig string.

Disable it per page with `filter_typography: 0` in the front matter, or
per site by overriding the `filters` config key.
