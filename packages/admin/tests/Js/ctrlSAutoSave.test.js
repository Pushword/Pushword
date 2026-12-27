// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { initCtrlSAutoSave } from '../../src/Resources/assets/admin.ctrlSAutoSave.js'

it('submits the normal stay-on-editor action only for Ctrl+S or Cmd+S', () => {
  document.body.innerHTML = `
    <button id="save" type="submit" form="editor">Save and continue</button>
    <form class="ea-edit-form">
      <button type="submit" name="ea[newForm][btn]" value="saveAndContinue">Default save</button>
    </form>
    <form id="editor" class="ea-edit-form" data-pw-ctrl-s-native="#save"></form>`
  const form = document.querySelector('#editor')
  const save = document.querySelector('#save')
  const submit = vi.spyOn(form, 'requestSubmit').mockImplementation(() => {})
  const press = (options) => window.dispatchEvent(new KeyboardEvent('keydown', {
    key: 's', cancelable: true, ...options,
  }))
  initCtrlSAutoSave()
  initCtrlSAutoSave()

  expect(press({})).toBe(true)
  expect(press({ ctrlKey: true, key: 'p' })).toBe(true)
  expect(press({ ctrlKey: true, shiftKey: true })).toBe(true)
  expect(press({ ctrlKey: true, altKey: true })).toBe(true)
  expect(press({ ctrlKey: true, repeat: true })).toBe(false)
  expect(submit).not.toHaveBeenCalled()
  expect(press({ ctrlKey: true })).toBe(false)
  expect(press({ metaKey: true, key: 'S' })).toBe(false)
  expect(submit.mock.calls).toEqual([[save], [save]])

  save.disabled = true
  press({ ctrlKey: true })
  expect(submit).toHaveBeenCalledTimes(2)
  form.remove()
  expect(press({ ctrlKey: true })).toBe(true)
})

it.each([
  ['editing prefers Save and continue', 'ea-edit-form', true, 'saveAndContinue'],
  ['editing uses Save when there is no continue action', 'ea-edit-form', false, 'saveAndReturn'],
  ['creation uses the regular Create action', 'ea-new-form', true, 'saveAndReturn'],
])('%s', (_description, formClass, hasContinueButton, expectedAction) => {
  document.body.innerHTML = `
    <form id="other">
      <button type="submit" name="ea[newForm][btn]" value="saveAndContinue">Save another form</button>
    </form>
    <form id="editor" class="${formClass}">
      <input type="text" name="title" value="Updated title" required>
      <input type="submit" name="ea[newForm][btn]" value="saveAndContinue">
      <button type="button" name="ea[newForm][btn]" value="saveAndContinue">Utility</button>
      <button type="submit" name="other" value="saveAndContinue">Other action</button>
      <button type="submit" name="ea[newForm][btn]" value="saveAndAddAnother">Save and add another</button>
    </form>
    <button type="submit" form="editor" name="ea[newForm][btn]" value="saveAndReturn">Save</button>
    ${hasContinueButton ? '<button type="submit" form="editor" name="ea[newForm][btn]" value="saveAndContinue">Save and continue</button>' : ''}`

  const form = document.querySelector('#editor')
  const submitted = vi.fn((event) => event.preventDefault())
  form.addEventListener('submit', submitted)
  initCtrlSAutoSave()

  const field = form.querySelector('input')
  expect(field.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true, cancelable: true }))).toBe(false)
  expect(submitted).toHaveBeenCalledOnce()
  expect(submitted.mock.calls[0][0].submitter).toBeInstanceOf(HTMLButtonElement)
  expect(submitted.mock.calls[0][0].submitter.value).toBe(expectedAction)

  field.value = ''
  field.dispatchEvent(new KeyboardEvent('keydown', { key: 's', metaKey: true, cancelable: true }))
  expect(submitted).toHaveBeenCalledOnce()
})

it.each([
  ['there is no edit form', ''],
  ['the save action is missing', '<form data-pw-ctrl-s-native="#save"></form>'],
  ['the save action belongs to a different form',
    '<form data-pw-ctrl-s-native="#save"></form><form><button id="save" type="submit">Save another form</button></form>'],
  ['HTMX is unavailable', `<form class="ea-edit-form" data-pw-ctrl-s-form="1">
    <button type="submit" name="ea[newForm][btn]" value="saveAndReturn">Save</button>
  </form>`],
  ['the EasyAdmin form has only a utility action', '<form class="ea-edit-form"><button type="submit">Run</button></form>'],
  ['a regular form has a submit button', '<form><button type="submit" name="ea[newForm][btn]" value="saveAndReturn">Save</button></form>'],
])('leaves the browser shortcut alone when %s', (_reason, markup) => {
  document.body.innerHTML = markup
  initCtrlSAutoSave()
  expect(window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true, cancelable: true }))).toBe(true)
})

/**
 * The module rides htmx 4 events (colon names, status under detail.ctx) — this
 * is the wiring that silently broke on the v2 → v4 migration (detail.xhr is
 * gone under fetch).
 */
describe('initCtrlSAutoSave on htmx 4 events', () => {
  let form, indicator

  const fire = (name, status) =>
    form.dispatchEvent(
      new CustomEvent(name, {
        detail: status === undefined ? {} : { ctx: { response: { status } } },
      }),
    )

  beforeEach(() => {
    vi.useFakeTimers()
    vi.stubGlobal('htmx', {})
    document.body.innerHTML =
      '<span id="ind">Save</span>' +
      '<form data-pw-ctrl-s-form="1" data-pw-ctrl-s-indicator="#ind"></form>'
    form = document.querySelector('form')
    indicator = document.getElementById('ind')
    initCtrlSAutoSave()
  })

  afterEach(() => {
    vi.useRealTimers()
    vi.unstubAllGlobals()
  })

  it('Ctrl+S saves even when an editor control stops the event at window capture', () => {
    const triggered = vi.fn()
    form.addEventListener('pw-ctrl-s-event', triggered)
    window.addEventListener('keydown', (event) => event.stopPropagation(), { capture: true, once: true })
    form.dispatchEvent(
      new KeyboardEvent('keydown', { key: 's', ctrlKey: true, cancelable: true }),
    )
    expect(triggered).toHaveBeenCalledOnce()
  })

  it('leaves native submissions alone on forms without a shortcut button', () => {
    const triggered = vi.fn()
    form.addEventListener('pw-ctrl-s-event', triggered)
    const manual = new SubmitEvent('submit', { cancelable: true })
    expect(form.dispatchEvent(manual)).toBe(true)
    expect(triggered).not.toHaveBeenCalled()
  })

  it('tells where the save stands in the language of the user', () => {
    vi.stubGlobal('pwAdminLabels', { saved: 'Enregistré', saveFailed: 'Échec de l’enregistrement', saving: 'Enregistrement…' })
    fire('htmx:before:request')
    expect(indicator.textContent).toBe('Enregistrement…')
    fire('htmx:after:request', 200)
    expect(indicator.textContent).toBe('Enregistré')
    fire('htmx:after:request', 500)
    expect(indicator.textContent).toBe('Échec de l’enregistrement')
  })

  it('shows saving on htmx:before:request', () => {
    fire('htmx:before:request')
    expect(indicator.dataset.state).toBe('saving')
    expect(indicator.textContent).toBe('Saving…')
  })

  it('reads a success status from detail.ctx.response and returns to idle', () => {
    fire('htmx:after:request', 200)
    expect(indicator.dataset.state).toBe('success')
    expect(indicator.textContent).toBe('Saved')
    vi.advanceTimersByTime(200)
    expect(indicator.dataset.state).toBe('idle')
    expect(indicator.textContent).toBe('Save')
  })

  it('treats an error status on after:request as a failure', () => {
    fire('htmx:after:request', 500)
    expect(indicator.dataset.state).toBe('error')
    expect(indicator.textContent).toBe('Save failed')
  })

  it('handles htmx:error (network failure) and htmx:response:error', () => {
    fire('htmx:error')
    expect(indicator.dataset.state).toBe('error')

    fire('htmx:before:request')
    fire('htmx:response:error', 403)
    expect(indicator.dataset.state).toBe('error')
  })
})

it('runs the guarded shortcut through the form and confirms only a revision-bearing save', () => {
  vi.useFakeTimers()
  vi.stubGlobal('htmx', {})
  try {
    document.body.innerHTML =
      '<span id="ind">Save</span>' +
      '<form data-pw-ctrl-s-form="1" data-pw-ctrl-s-indicator="#ind">' +
      '<input type="hidden" data-pw-page-revision>' +
      '<button type="submit" data-pw-ctrl-s-submit hidden></button></form>'
    const form = document.querySelector('form')
    const submitted = vi.fn()
    const triggered = vi.fn()
    form.addEventListener('submit', submitted)
    form.addEventListener('pw-ctrl-s-event', triggered)
    initCtrlSAutoSave()

    document.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true, cancelable: true }))
    expect(submitted.mock.calls[0][0].submitter).toBe(form.querySelector('button'))
    expect(triggered).toHaveBeenCalledOnce()

    const complete = (response) => form.dispatchEvent(new CustomEvent('htmx:after:request', { detail: { ctx: { response } } }))
    complete({status: 200, headers: new Headers()})
    expect(document.querySelector('#ind').textContent).toBe('Save failed')
    complete({status: 204, headers: new Headers({'X-Pushword-Page-Revision': '4'})})
    expect(document.querySelector('#ind').textContent).toBe('Saved')
  } finally {
    vi.useRealTimers()
    vi.unstubAllGlobals()
  }
})

it('keeps the campaign revision current for repeated shortcuts', () => {
  vi.useFakeTimers()
  vi.stubGlobal('htmx', {})
  try {
    document.body.innerHTML = `
      <span id="ind">Save</span>
      <form data-pw-ctrl-s-form="1" data-pw-ctrl-s-indicator="#ind">
        <input type="hidden" data-pw-draft-revision="X-Pushword-Campaign-Revision" value="1">
      </form>`
    const form = document.querySelector('form')
    const revision = form.querySelector('input')
    const indicator = document.querySelector('#ind')
    initCtrlSAutoSave()

    const respond = (response) => form.dispatchEvent(new CustomEvent('htmx:after:request', {
      detail: { ctx: { response } },
    }))
    const headers = { 'X-Pushword-Campaign-Revision': '2' }
    respond(new Response(null, { status: 204 }))
    expect(indicator.dataset.state).toBe('error')
    respond(new Response(null, { status: 409, headers }))
    expect(revision.value).toBe('1')
    respond(new Response(null, { status: 204, headers }))
    expect(revision.value).toBe('2')
    expect(indicator.dataset.state).toBe('success')
  } finally {
    vi.useRealTimers()
    vi.unstubAllGlobals()
  }
})

it('cancels shortcut submission before EasyAdmin can disable the save button', () => {
  vi.stubGlobal('htmx', {})
  try {
    document.body.innerHTML = `
      <form data-pw-ctrl-s-form="1">
        <button type="submit">Save</button>
        <button type="submit" data-pw-ctrl-s-submit hidden></button>
      </form>`
    const form = document.querySelector('form')
    const [save, shortcut] = form.querySelectorAll('button')
    const autosave = vi.fn()
    form.addEventListener('submit', (event) => {
      if (!event.defaultPrevented) save.disabled = true
    })
    form.addEventListener('submit', (event) => event.preventDefault(), { capture: true, once: true })
    form.addEventListener('pw-ctrl-s-event', autosave)
    initCtrlSAutoSave()

    form.requestSubmit(shortcut)
    expect(autosave).not.toHaveBeenCalled()
    expect(save.disabled).toBe(false)

    const prepareEditor = (event) => event.stopImmediatePropagation()
    form.addEventListener('submit', prepareEditor, { capture: true, once: true })
    form.requestSubmit(shortcut)
    expect(autosave).not.toHaveBeenCalled()
    expect(save.disabled).toBe(false)

    form.requestSubmit(shortcut)
    expect(autosave).toHaveBeenCalledOnce()
    expect(save.disabled).toBe(false)

    const manual = new SubmitEvent('submit', { submitter: save, cancelable: true })
    expect(form.dispatchEvent(manual)).toBe(true)
    expect(save.disabled).toBe(true)
    expect(autosave).toHaveBeenCalledOnce()
  } finally {
    vi.unstubAllGlobals()
  }
})
