# Editor.js backports

The browser build uses the ESM files patched here. When a published npm version includes a fix, remove its patch, update the dependency pin and lockfile, and rebuild the editor. Rebase any remaining patches for that dependency on the new version. Once all of a dependency's patches are gone, restore its usual version range.

| Upstream fix | Patch to remove |
| --- | --- |
| [Editor.js #3035](https://github.com/codex-team/editor.js/pull/3035) | `@editorjs+editorjs+2.31.7+001+3035-async-paste-caret.patch` |
| [Editor.js #3068](https://github.com/codex-team/editor.js/pull/3068) | `@editorjs+editorjs+2.31.7+002+3068-pasted-line-breaks.patch` |
| [Editor.js #3069](https://github.com/codex-team/editor.js/pull/3069) | `@editorjs+editorjs+2.31.7+003+3069-block-settings-caret.patch` |
| [List #150](https://github.com/editor-js/list/pull/150) | `@editorjs+list+2.0.9.patch` |

The local `004+conversion-sanitize-field` patch lets the List tool apply its
existing item rules to the HTML it receives during conversion. Keep it until
Editor.js supports a flat conversion sanitizer for tools with field-specific
save rules.

After the last backport is removed, remove the `postinstall` script and the two patching dependencies from `package.json`.
