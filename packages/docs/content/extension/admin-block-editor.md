---
title: 'Admin block editor: configuration and custom tools'
h1: 'Admin Block Editor'
publishedAt: '2025-12-21 21:55'
toc: true
---

Replaces the Markdown editor of the [admin](/extension/admin) with an [Editor.js](https://editorjs.io) block editor. Content is still stored as **Markdown**: blocks are converted on save and parsed back when the editor loads.

## Install

```shell
composer require pushword/admin-block-editor
```

Custom installations (not the [default installer](/installation)): see `vendor/pushword/admin/install.php`.

## Configuration

```yaml
admin_block_editor:
  new_page: true # false: new pages open in the Markdown editor (their site is not known yet)
  admin_block_editor: true # false: Markdown editor everywhere
```

`admin_block_editor` can also be set per site in the app configuration.

### Add a block

1. Write an [Editor.js plugin](https://editorjs.io/the-first-plugin) — examples in [src/assets/tools](https://github.com/Pushword/Pushword/tree/main/packages/admin-block-editor/src/assets/tools).
2. [Override](https://symfony.com/doc/current/bundles/override.html) [`@PushwordAdminBlockEditor/editorjs_widget.html.twig`](https://github.com/Pushword/Pushword/blob/main/packages/admin-block-editor/src/templates/editorjs_widget.html.twig): extend `@!PushwordAdminBlockEditor/editorjs_widget.html.twig` and fill only the `editorjs_block_to_add_new_plugin` block.

Bundles can instead contribute tool configuration per host by implementing
`Pushword\AdminBlockEditor\Editor\EditorJsToolProviderInterface` (the snippet and quiz
bundles do); the `className` must name a tool already shipped in the editor bundle.

Custom tools must keep `exportToMarkdown(data, tunes)` deterministic and free of
side effects: the editor reuses exports while a block's type, data and tunes are
unchanged.

### Heading levels

The heading tool offers H2 to H6. To offer fewer, set the list after
`window.editorjsConfig` is defined and before the editor initializes:

```javascript
window.editorjsConfig.tools.header.config.levels = [2, 3, 4]
```

A heading already at a level the list leaves out keeps it.

### Normalize undo snapshots

Custom tools can exclude transient UI data from undo history with an optional
callback. Set it after `window.editorjsConfig` is defined and before the editor
initializes:

```javascript
window.editorjsConfig.undo = {
  normalizeBlockData(data, { id, type }) {
    if (type === 'customBlock') delete data.uiState
    return data
  },
}
```

The synchronous callback receives a deep copy of a captured block's data and its
`{ id, type }`, and must return block data. Its result is copied into history and
used to restore the block on undo or redo. Capturing leaves the live tool, `id`,
`type` and `tunes` unchanged.

Keep the callback deterministic, idempotent and free of side effects. Unchanged
blocks reuse their normalized snapshots during typing; restored data may be
captured again on later edits.

History captures each block with `block.save()`, retaining empty and temporarily
invalid blocks. A cleanup attached only to `editor.saver.save()` therefore does
not affect history: reuse that cleanup in this callback if needed. Without a
callback, history keeps the saved block data as is.

### Link tool

Add `editorjs_extra_links` to a site under `pushword.apps` to suggest application routes
and other URLs alongside CMS pages in the link field.

```yaml
pushword:
  apps:
    - hosts: [pro.example.com]
      editorjs_extra_links:
        - { uri: /membership, title: Membership }
        - { uri: 'https://example.com/help', title: Help center }
```

Editors can search these suggestions by title or URL when editing a page on that site.
Use a path starting with `/` for a route on the same site and a full URL for another site.

The link tool's config (`link` in `editorjsConfig.tools`) takes three keys:

- `availableDesigns` — label => class, the *Style* list (defaults: button, button
  outline, discreet);
- `availableRels` — label => rel value, the *Rel* list (defaults: obfuscate,
  nofollow, nofollow sponsored, nofollow ugc);
- `options` — `false` hides the *New tab* switch, *Rel* and *Style* (default:
  `true`). Editing only the address preserves an existing link's target, rel and class.

Custom widgets can provide page titles with this Twig snippet:

```twig
window.pageLinkList = {{ editorjs_page_links(attr.page_host|default(''))|json_encode|raw }};
```

The older `window.pagesUriList` array of paths still works, without titles.

## Usage

The editor shows a loading message until the page content is ready. Editing and
source controls become available together. If loading fails, use **Reload page**.

Saving preserves the original Markdown of unchanged blocks, including list
numbering, typography and table markup. Edited blocks use their tool's Markdown
format.

### Insert a paragraph

Use the **Add paragraph** button between blocks. It appears on hover or keyboard
focus on desktop, and stays visible on touch screens.

Raw HTML and Code blocks also offer **Add paragraph before** and **Add paragraph
after** in their settings. While editing code, use `Ctrl+Enter` to insert after the
block, or `Ctrl+Shift+Enter` to insert before it (`Cmd` on macOS). Plain `Enter`
adds a line to the code.

### Turn a list item into a paragraph

Place the cursor in a top-level list item and press `Shift+Tab`, or open its block
settings and choose **Turn this item into a paragraph**. In a nested item,
`Shift+Tab` first moves the item up one level.

### Paste text

Use `Ctrl+Shift+V` (`Cmd+Shift+V` on macOS) to insert plain text at the cursor or
replace selected text without importing Markdown or creating blocks. Formatting
characters such as `-` stay literal.

With normal paste, a URL pasted over selected text turns that text into a link.
Ordinary text replaces the selection.

### Select across blocks

Drag across text fields, or extend a selection with `Shift+click` or `Shift+Arrow`.
Selections can span paragraphs, headings, lists, quotes, captions and table cells.
Copy or cut preserves the selected text; typing replaces it, keeping text outside
the selection. Fully selected image, code and other non-text blocks are included.
Undo restores the edit and selection.

### Edit a Mermaid diagram

A Code block with language **Mermaid** displays its diagram by default. Choose
**Edit diagram** to edit the source beside a live preview, then **Done** to return
to reading. **Enter fullscreen** expands the editing workspace; **Exit fullscreen**
or `Escape` returns to inline editing. A second `Escape` returns to reading.

If the source contains an error, the editor keeps the last valid preview and shows
an error message. Saving stores the Mermaid source.

### Reporting an editor problem

Open **Report a problem** below the editor, reproduce the issue, then download the
diagnostic file and attach it to your support message. It includes the installed and
loaded asset versions, browser metadata, the last 60 editing actions and up to 20
errors. Copy, history, save and tool failures also display a message in the editor.
Native ResizeObserver layout warnings remain in the report as
`warning: resize-observer-loop` and do not display an editor failure message.

The report excludes page text, field values, clipboard contents, URLs and exception
messages. It stays in memory until downloaded; nothing is sent automatically.

To investigate inline predictions or rewriting, select **Disable browser writing
suggestions for this session**, reproduce the issue again and download another
report. The setting affects only the current editor session and keeps spellcheck
available. Include both reports and say whether the symptom changed.

### Convert an image or gallery

Open an Image block's settings and choose **Convert to gallery** to start a gallery
with that image. A gallery containing exactly one image offers **Convert to image**.
Both conversions keep the image, edited caption, block position and settings.

### Insert a link

Select text and open the link tool. In **Page or URL**, search the current site's
pages by title or path, or paste a URL. Results show titles and complete paths,
with exact paths first; refine the search if more than 20 pages match.

Click a result, or use `↑`/`↓` and `Enter` to choose it. Press `Enter` to confirm a
typed address. `Escape` closes the suggestions without choosing a page.

Click within an existing link to see its destination, **Edit link** and **Remove
link**. Text selection stays available inside the link. Choose **Edit link** to
change its address or options, then **Done** to close the panel. An invalid address
shows an error and leaves the existing link unchanged.

### Outline panel

A collapsible left rail lists the blocks in use — in the block editor and in
its Markdown/JSON source views alike. Headings nest their sections, group
markers nest their content, and the outline highlights the block you're editing.
Click a row to jump to its block or use the caret to fold a section.

Drag a row by its grip or click its trash icon. Both actions include the
heading and its section by default. Hold `Shift` while dragging or clicking
the trash icon to act on the heading alone. You can press or release `Shift`
during a drag. The highlighted rows show what will move or be deleted.
Deleting a whole section asks for confirmation.

Open **⋯** to move up, move down or delete, including on touchscreens. For
headings with content, choose **Entire section** or **Heading only**. Closing
the menu resets the choice.

With a row label focused, `Alt+Arrow` moves the block one row and
`Alt+Shift+Arrow` swaps whole sections. Groups always move as a unit.

Collapse the outline to show the admin navigation. The editor remembers your
choice, and you can reopen the outline from the admin menu.

### Pages List block

Its search field takes the same syntax as the `pages_list` Twig function: see
[Page lists](/pages-list).
