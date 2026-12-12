// @vitest-environment jsdom
import { afterEach, expect, it, vi } from 'vitest'
import { applySettings, planSettings, readSettings } from '../../src/Resources/assets/admin.formRefresh.js'

afterEach(() => document.body.replaceChildren())

it('keeps the collaboration cursor, CSRF token and files out of the page settings', () => {
  const { baseline } = forms(`
    <input name="_pwDraft" value="room:2">
    <input name="Page[_token]" value="token">
    <input name="Page[image]" type="file">
    <input name="Page[h1]" value="Title">
  `)
  expect([...baseline.keys()]).toEqual(['Page[h1]'])
})

function forms(markup) {
  document.body.innerHTML = `<form>${markup}</form>`
  const form = document.querySelector('form')
  const baseline = readSettings(form)
  return {
    form, baseline,
    plan(html) {
      const snapshot = new DOMParser().parseFromString(`<form>${html}</form>`, 'text/html').querySelector('form')
      return planSettings(form, snapshot, baseline, readSettings(form), readSettings(snapshot))
    },
  }
}

it('preserves a focused text selection and notifies listeners after updating the form', () => {
  const { form, plan } = forms('<input name="Page[h1]" value="A title"><input name="Page[title]" value="SEO">')
  const title = form.elements['Page[h1]']
  title.focus()
  title.setSelectionRange(1, 1)
  const listener = vi.fn(() => form.elements['Page[title]'].value)
  title.addEventListener('input', listener)
  const { updates } = plan('<input name="Page[h1]" value="A longer title"><input name="Page[title]" value="New SEO">')
  applySettings(updates)
  expect(title.value).toBe('A longer title')
  expect(title.selectionStart).toBe(1)
  expect(document.activeElement).toBe(title)
  expect(listener.mock.results[0].value).toBe('New SEO')
})

it('updates checkbox groups and a media picker with an option missing from the old form', () => {
  const { form, plan } = forms(`
    <select name="Page[mainImage]" data-pw-media-picker data-pw-media-picker-selected-id="5"
      data-pw-media-picker-selected-thumb="/old.png"><option value="5" selected>Old</option></select>
    <input type="checkbox" name="Page[flags][]" value="x" checked>
    <input type="checkbox" name="Page[flags][]" value="y">`)
  const { updates, names } = plan(`
    <select name="Page[mainImage]" data-pw-media-picker data-pw-media-picker-selected-id="8"
      data-pw-media-picker-selected-name="New image"><option value="8" selected>New image</option></select>
    <input type="checkbox" name="Page[flags][]" value="x">
    <input type="checkbox" name="Page[flags][]" value="y" checked>`)
  applySettings(updates)
  const image = form.elements['Page[mainImage]']
  expect(names).toEqual(new Set(['Page[mainImage]', 'Page[flags][]']))
  expect(image.value).toBe('8')
  expect(image.dataset.pwMediaPickerSelectedId).toBe('8')
  expect(image.dataset.pwMediaPickerSelectedName).toBe('New image')
  expect(image.dataset.pwMediaPickerSelectedThumb).toBeUndefined()
  expect(new FormData(form).getAll('Page[flags][]')).toEqual(['y'])
})

it('uses the autocomplete adapter to set a saved association', () => {
  const { form, plan } = forms('<select name="Page[parentPage]" data-ea-autocomplete-render-items-as-html="true"><option value="5" selected>Old</option></select>')
  const field = form.elements['Page[parentPage]']
  field.tomselect = {
    options: { 5: {} }, settings: { valueField: 'entityId', labelField: 'entityAsString' },
    addOption: vi.fn(), setValue: vi.fn(),
  }
  const { updates } = plan('<select name="Page[parentPage]"><option value="8" data-host="example.org" selected>&lt;strong&gt;New parent&lt;/strong&gt;</option></select>')
  applySettings(updates)
  expect(field.tomselect.addOption).toHaveBeenCalledWith({ host: 'example.org', entityId: '8', entityAsString: '<strong>New parent</strong>' })
  expect(field.tomselect.setValue).toHaveBeenCalledWith('8', true)
})

it('updates the visible YAML editor using an edit range', () => {
  const { form, plan } = forms('<textarea name="Page[properties]" data-editor="yaml">name: old</textarea>')
  const field = form.elements['Page[properties]']
  field.pwEditor = { setValue: vi.fn() }
  const executeEdits = vi.fn((_origin, [edit]) => {
    field.setRangeText(edit.text, edit.range.startColumn - 1, edit.range.endColumn - 1)
  })
  field.pwMonaco = { editor: {
    getModel: () => ({ getPositionAt: (offset) => ({ lineNumber: 1, column: offset + 1 }) }),
    executeEdits,
  } }

  const { updates } = plan('<textarea name="Page[properties]" data-editor="yaml">name: new</textarea>')
  applySettings(updates)
  expect(executeEdits).toHaveBeenCalledWith('pushword-draft', [{
    range: { startLineNumber: 1, startColumn: 7, endLineNumber: 1, endColumn: 10 },
    text: 'new',
  }])
  expect(field.value).toBe('name: new')
})

it('refreshes YAML even before Monaco loads', () => {
  const { form, plan } = forms('<textarea name="Page[properties]" data-editor="yaml">name: old</textarea>')
  const { updates } = plan('<textarea name="Page[properties]" data-editor="yaml">name: new</textarea>')
  applySettings(updates)
  expect(form.elements['Page[properties]'].value).toBe('name: new')
})

it.each([
  ['yaml', 'markdown'], ['markdown', 'markdown'], [null, 'yaml'], ['yaml', null],
])('uses the conflict path for editor configuration %s → %s', (current, saved) => {
  const textarea = (editor, value) => `<textarea name="Page[properties]"${editor ? ` data-editor="${editor}"` : ''}>${value}</textarea>`
  const { plan } = forms(textarea(current, 'old'))
  expect(plan(textarea(saved, 'new'))).toBeUndefined()
})

it('preserves an unsupported editor or password field', () => {
  const { form, plan } = forms('<textarea name="Page[properties]">old</textarea><input type="password" name="Page[secret]" value="old">')
  form.elements['Page[properties]'].pwEditor = {}
  expect(plan('<textarea name="Page[properties]">new</textarea><input type="password" name="Page[secret]" value="old">')).toBeUndefined()
  expect(plan('<textarea name="Page[properties]">old</textarea><input type="password" name="Page[secret]" value="new">')).toBeUndefined()
})

it('keeps the slug link and preview URL aligned with the saved slug', () => {
  const { form, plan } = forms(`
    <input class="slug_disabled" name="Page[slug]" value="old">
    <div id="disabledLinkSlug"><a href="https://example.test/old">Old</a></div>`)
  document.body.insertAdjacentHTML('beforeend', '<aside data-pw-page-preview data-base="https://example.test/old"></aside>')
  const { updates } = plan(`
    <input class="slug_disabled" name="Page[slug]" value="new">
    <div id="disabledLinkSlug"><a href="https://example.test/new">New</a></div>`)
  applySettings(updates)
  expect(form.elements['Page[slug]'].value).toBe('new')
  expect(form.querySelector('#disabledLinkSlug a').href).toBe('https://example.test/new')
  expect(form.querySelector('#disabledLinkSlug a').textContent).toBe('New')
  expect(document.querySelector('[data-pw-page-preview]').dataset.base).toBe('https://example.test/new')
})

it('acknowledges identical local and saved values without rewriting the field', () => {
  const { form, plan } = forms('<input name="Page[h1]" value="Old">')
  form.elements['Page[h1]'].value = 'New'
  expect(plan('<input name="Page[h1]" value="New">')).toEqual({ updates: [], names: new Set(['Page[h1]']) })
})

it('rejects divergent edits to the same collection even when their input names differ', () => {
  const { form, plan } = forms('<input name="Page[redirects][0][from]" value="old"><input name="Page[redirects][0][code]" value="301">')
  form.elements['Page[redirects][0][from]'].value = 'local'
  expect(plan('<input name="Page[redirects][0][from]" value="old"><input name="Page[redirects][0][code]" value="302">')).toBeUndefined()
})

it('leaves structural or context changes to the full-form conflict path', () => {
  const { plan } = forms('<input name="Page[h1]" value="Old"><input name="Page[host]" value="old.example">')
  expect(plan('<input name="Page[h1]" value="New"><input name="Page[host]" value="new.example">')).toBeUndefined()
  expect(plan('<textarea name="Page[h1]">New</textarea><input name="Page[host]" value="old.example">')).toBeUndefined()
})
