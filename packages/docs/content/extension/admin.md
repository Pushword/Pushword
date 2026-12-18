---
title: 'Standard Admin for Pushword : Admin User Interface'
h1: Admin
publishedAt: '2025-12-21 21:55'
toc: true
---

Create, edit, delete Page, Media, User with an interface built on top of EasyAdmin.

## Install

```shell
composer require pushword/admin
```

The [default installer](/installation) wires the bundle automatically. Custom
installations can use `vendor/pushword/admin/install.php` as a reference.

The admin is available at `https://example.com/admin/`.

Create a user with `ROLE_SUPER_ADMIN` if the project does not have one:

```shell
php bin/console pw:user:create
```

For block-based editing, install the [Admin Block Editor](/extension/admin-block-editor).

## Pin items to the top of a list

Select **Pin to top** beside an item to show it above other matching results.
Pins are personal to your account and apply to one list. The media table
and mosaic share the same pins. Select **Unpin** to remove one.

Search and filters still apply. Sorting by a column takes precedence over pins.
Select **Pinned first** to restore the default order with pinned items first.
The publication calendar always follows dates.

## Publication calendar

From **Pages**, switch between **List** and **Calendar** to view publications by
month, week, year or agenda. Search and filters apply to both views. Select an
event to edit its page; dates use the configured editorial timezone.

Use **View undated drafts** to return to pages without a publication date.
Change publication dates in the page editor.

## Editing a page

The body is edited in Monaco, with a toolbar above it and a word/line count below.
Formatting is a toggle: pressing a button a second time removes what it added, and with
nothing selected it applies to the word under the cursor.

| Key | What it does |
| --- | --- |
| `Ctrl+B` / `Ctrl+I` | bold, italic |
| `Alt+S` | strikethrough |
| `Ctrl+Shift+]` / `Ctrl+Shift+[` | move the heading level up and down |
| `Alt+C` | tick or untick a task item, making one if the line is not a task yet |
| `Ctrl+K` | wrap the selection in a link |
| `Enter` | carry the list marker over, numbering the next ordered item; on an empty item, end the list |
| `F1` | every command, by name |

Pasting a URL onto selected text links that text instead of replacing it. The toolbar's
last two buttons open the editor fullscreen and the [markdown cheatsheet](/editor).

The same editor, toolbar included, backs the markdown mode of
[admin-block-editor](/extension/admin-block-editor).

On a saved page, **Preview** opens the site's layout inside the editor.
Switch between **Mobile** and **Desktop** to check the layout. The heading,
title and body update while you edit. Save changes to the site, page template
or media settings before previewing their effect.

### Diagnosing slow edit-lock pings

The editor posts to `/admin/page/{pageId}/lock/ping` every three seconds. Edit locks
live in `var/page-locks/`, separately from PHP session locks. A ping can wait for its
session during authentication even when its SQL query is fast. Core releases the
session before the controller runs; later session access can acquire the lock again.

For native file sessions, diagnose contention on a local server with at least two
PHP workers:

1. Record a ping's elapsed time, SQL count and SQL time in the Symfony profiler.
2. Hold that session file's lock for two seconds in another process, then repeat
   the ping alongside a request from a second authenticated session.
3. A firewall wait affecting only the held session indicates session contention.
   If both sessions wait, check worker capacity and shared resources.
4. Repeat alongside the actual slow admin request to find where it retains or
   reopens the session before changing session handling.

### Parent page

In the settings panel, search by page title, slug, path or a URL on a configured
host. Choices show the title and host/path separately; an exact slug comes before
its children and other matches. Only pages on the edited page's host are offered,
and the page cannot be its own parent.

### Saving and recovering changes

On the snippet, automation and template editors, `Ctrl+S` or `Cmd+S` submits
the form and keeps you on the editor after a successful save.

**Save** opens the page view after saving. Use `Ctrl+S` or `Cmd+S` to save and
stay in the editor. Installed page tools such as Auto links and Repurpose are
under **More actions**.

While you edit, the browser keeps a local copy for your account. **Restore them**
puts your edited fields back in the form and warns if a newer revision changed
any of them. A successful save, **Discard** or sign-out clears the copy.

The editor checks for newer revisions every three seconds and when you return
to the tab. With collaborative editing available, it updates Markdown and
supported fields in place, keeping unsaved changes in other fields. It rejoins
a collaborative session if an external save ended it and the versions can be
combined safely. When both versions changed the same field differently, the
banner opens the latest version in another tab. Changes to the form itself can
still require reopening it. The server rejects saves from an older revision.

If you override `@pwAdmin/page/edit.html.twig`, retain the unsaved-changes and
revision banners, `data-pw-unsaved-key` and the hidden `data-pw-ctrl-s-submit`
button. Render the remaining fields with `form_rest` or `form_end` so the form
submits the revision.

## Collaborative page editing

On a saved Markdown page, choose **Collaborative mode** in the page action bar.
Editor.js and Monaco merge body changes into a shared copy as you type. Other editors
see an invitation to join and can bring local edits from a revision the session
still holds. Once you join, the action bar shows the initials of active
collaborators. The code icon marks sessions using the collaborative API,
including sessions authenticated with your account.

To start co-editing automatically, set `admin_collaboration_by_default: true`
on the site in `config/packages/pushword.yaml`. The setting applies to existing
drafts, scheduled pages and published pages. Omit it or set it to `false` to
start in classic mode. Authors can switch modes in the page action bar.
A recovery prompt or revision conflict prevents automatic entry.

The same setting controls [Newsletter](/extension/newsletter#saving-and-co-editing)
and [Repurpose Studio](/extension/repurpose#save-collaborate-and-restore).
Both save shared changes directly. Only pages use a working copy.

```yaml
pushword:
  apps:
    - hosts: [example.org]
      admin_collaboration_by_default: true
```

In the body, **Ctrl+Z** (**Cmd+Z** on macOS) undoes your own changes in
the current session. **Ctrl+Shift+Z** (**Cmd+Shift+Z** on macOS) redoes them.
The JSON view is unavailable during co-editing. If you lose your connection,
keep the tab open. The editor retries automatically and merges changes made
while offline. If you leave the session before it reconnects, save the
remaining changes in classic mode.

**Save** or **Ctrl+S** (**Cmd+S** on macOS) applies the shared body and
your form settings to the page. A draft stays a draft, a scheduled page keeps
its date and a published page keeps serving its previous text until the save.
Manual publication holds stay in place. Changing the publication date pauses
synchronization until you save the date and body together.

Closing the last tab ends live presence. The server keeps the synchronized
copy until an editor saves it. Reopen the page and join collaborative mode
to resume. Changes that never reached the server can be lost when closing
an offline tab.

If another editor changed the text just before your save, review the merged
text and save again. A classic tab must join the shared copy before saving
over pending changes.

The PHP web process needs Node.js 24 on its `PATH` and `proc_open` enabled.
If a request reaches the 4 MiB limit, switch to classic mode to save manually.
If a classic or API save ends the session, use the recovery prompt to review
your local changes against the latest revision.

## Reviewing translations

Open **Pages → Translation review** to choose a source site and language, then
the sites and languages you expect for those pages. For a multilingual site such
as Kelifos, select French as the source and English, German, Dutch and Italian
as targets. The view uses the existing **Translations** links between pages,
including links across domains. A missing cell means no linked page matches
that target. Drafts and scheduled pages are identified separately.

Open the source and its translation to review them, then choose **Mark reviewed**.
Pushword saves a fingerprint of the source's heading, search title, navigation
label, body and search description in the database. Edits to those fields flag
the translation for review. A translation with no recorded review starts as
**Review needed**.

## Uploading media

On a new or existing media form, choose a file or drop it anywhere on the page.
A drop selects the first file; save the form to upload it.
See [Media rules](/media-rules) to restrict accepted files.

## Customize the admin

Admin is built on EasyAdmin. Page, redirection, media and user form fields are
configuration-driven; list and search fields are not.

You can also [customize the admin menu](/extension/admin-menu) to add, remove or reorder menu items.

Inspect the effective configuration instead of copying defaults that may change:

```shell
php bin/console debug:config pushword_admin
```

Override `admin_page_form_fields`, `admin_redirection_form_fields`,
`admin_media_form_fields` or `admin_user_form_fields` in `pushword_admin`. Bundles can
alter the resolved lists with the `pushword.admin.load_field` event; the
[Admin Block Editor](/extension/admin-block-editor) is an example.

You can customize fields per site, but when creating a new page, Pushword does not yet know its site and uses the first site's configuration (or the global configuration).

### Writing a page form field

A field is a class extending `Pushword\Admin\FormField\AbstractField`, whose
`getEasyAdminField()` returns the EasyAdmin field to render. The three association
fields — parent page, variant of, translations — are autocompletes: their candidates
come from EasyAdmin's autocomplete endpoint as you type.

If your field filters its candidates on the page being edited ("not myself", "same
host"), read that page with `Pushword\Admin\FormField\PageFormSubjectTrait`, not
`$this->admin->getSubject()`: EasyAdmin rebuilds the fields against an *empty* subject
to answer an autocomplete request, so the list would offer the page itself and every
host's pages.

```php
use Pushword\Admin\FormField\PageFormSubjectTrait;

class MyPageField extends AbstractField
{
    use PageFormSubjectTrait;

    public function getEasyAdminField(): ?FieldInterface
    {
        $page = $this->pageFormSubject();

        return AssociationField::new('myAssociation')
            ->onlyOnForms()
            ->setCrudController(PageCrudController::class)
            ->autocomplete()
            ->setQueryBuilder(fn (QueryBuilder $qb): QueryBuilder => $qb
                ->andWhere('entity.host = :host')
                ->setParameter('host', $page->host));
    }
}
```

`->setCrudController(PageCrudController::class)->autocomplete()` is what makes the
field fetch on demand; without it every candidate page is hydrated whole, `mainContent`
included, to build a `<select>`.

### Reference help

A field's help shows under the field. Long reference copy can open from a help button
next to the label instead: set the `context_help` form option, on any admin form.

```php
yield TextField::new('slug', 'mySlugLabel')
    ->setHelp('mySlugHelp')
    ->setFormTypeOption('context_help', 'mySlugSummary');
```

`true` moves the whole help into the popover. A string is the translation key of a short
line that stays under the field, for what the editor must not miss: a consequence, a
constraint. Opt in reference copy only — help holding controls, warnings or history must
stay visible. A field built with `AbstractField::buildEasyAdminField()` passes it among its
options (`'context_help' => true`).
