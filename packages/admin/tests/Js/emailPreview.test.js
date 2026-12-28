// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { initEmailPreview } from '../../../newsletter/src/Resources/public/admin.js'

function pendingResponse() {
  let resolve
  const promise = new Promise((done) => { resolve = done })
  return { promise, resolve }
}

function editHeader(value) {
  const input = document.querySelector('[name="email_design[headerMarkdown]"]')
  input.value = value
  input.dispatchEvent(new Event('input', { bubbles: true }))
}

const response = (html) => ({ ok: true, json: async () => ({ html }) })

describe('live email design preview', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    document.body.innerHTML = `
      <div data-pw-email-preview data-viewport="mobile" data-mobile-panel="settings">
        <form action="/admin/newsletter/audience/1/email-design">
          <input type="radio" name="email_design[emailLayout]" value="simple" checked>
          <input type="radio" name="email_design[emailLayout]" value="twig:brand">
          <input type="radio" name="email_design[emailLayout]" value="personal">
          <div data-email-editable><textarea name="email_design[headerMarkdown]"></textarea><textarea name="email_design[footerMarkdown]"></textarea></div>
          <details data-email-personal><summary>Personal email signature</summary><textarea name="email_design[signatureMarkdown]"></textarea></details>
          <textarea name="email_design[sampleBody]"></textarea>
          <p data-email-template-help hidden>Defined in Twig</p>
          <input type="hidden" name="email_design[_token]" value="csrf-token">
        </form>
        <button type="button" data-design-defaults data-header="**%siteName%**" data-footer="© %year% %siteName%">Restore</button>
        <span data-save-state data-saved="Saved" data-unsaved="Unsaved"></span>
        <button type="button" data-design-panel="settings" aria-pressed="true">Settings</button>
        <button type="button" data-design-panel="preview" aria-pressed="false">Preview</button>
        <button type="button" data-preview-retry hidden>Retry</button>
        <button type="button" data-preview-width="desktop" aria-pressed="false">Desktop</button>
        <button type="button" data-preview-width="mobile" aria-pressed="true">Mobile</button>
        <p role="status" data-preview-status data-updating="Updating" data-ready="Ready" data-failed="Failed"></p>
        <iframe sandbox="" srcdoc="Initial preview"></iframe>
      </div>`
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(response('Updated preview')))
    initEmailPreview()
  })

  it('starts on mobile and lets the reader switch to desktop', () => {
    const panel = document.querySelector('[data-pw-email-preview]')
    expect(panel.dataset.viewport).toBe('mobile')
    document.querySelector('[data-preview-width="desktop"]').click()
    expect(panel.dataset.viewport).toBe('desktop')
    expect(document.querySelector('[data-preview-width="desktop"]').getAttribute('aria-pressed')).toBe('true')
    expect(document.querySelector('[data-preview-width="mobile"]').getAttribute('aria-pressed')).toBe('false')
  })

  it('keeps manual header text when switching to a Twig preset and back', async () => {
    editHeader('My header')
    const custom = document.querySelector('[value="twig:brand"]')
    custom.click()
    expect(document.querySelector('[data-email-editable]').hidden).toBe(true)
    expect(document.querySelector('[data-email-template-help]').hidden).toBe(false)
    await vi.advanceTimersByTimeAsync(250)
    expect(fetch.mock.calls[0][1].body.get('email_design[headerMarkdown]')).toBe('My header')
    document.querySelector('[value="simple"]').click()
    expect(document.querySelector('[data-email-editable]').hidden).toBe(false)
    expect(document.querySelector('textarea').value).toBe('My header')
  })

  it('shows only the personal signature controls and tracks signature edits', async () => {
    document.querySelector('[value="personal"]').click()
    expect(document.querySelector('[data-email-editable]').hidden).toBe(true)
    expect(document.querySelector('[data-email-template-help]').hidden).toBe(true)
    expect(document.querySelector('[data-email-personal]').open).toBe(true)
    const signature = document.querySelector('[name="email_design[signatureMarkdown]"]')
    signature.value = '**Robin**'
    signature.dispatchEvent(new Event('input', { bubbles: true }))
    await vi.advanceTimersByTimeAsync(250)
    expect(fetch.mock.calls[0][1].body.get('email_design[signatureMarkdown]')).toBe('**Robin**')
    document.querySelector('[value="simple"]').click()
    expect(document.querySelector('[data-email-personal]').open).toBe(false)
    expect(document.querySelector('[data-email-editable]').hidden).toBe(false)
    expect(document.querySelector('[data-save-state]').textContent).toBe('Unsaved')
    signature.value = ''
    signature.dispatchEvent(new Event('input', { bubbles: true }))
    expect(document.querySelector('[data-save-state]').textContent).toBe('Saved')
  })

  it('opens a directly linked signature without changing the audience layout', () => {
    const panel = document.querySelector('[data-pw-email-preview]')
    panel.removeAttribute('data-initialized')
    window.history.replaceState({}, '', '/#email_design_signatureMarkdown')
    initEmailPreview()
    expect(document.querySelector('[data-email-personal]').open).toBe(true)
    expect(document.querySelector('[value="simple"]').checked).toBe(true)
    expect(document.querySelector('[data-save-state]').textContent).toBe('Saved')
    window.history.replaceState({}, '', '/')
  })

  it('keeps a manually opened signature available while editing a newsletter design', () => {
    const signature = document.querySelector('[data-email-personal]')
    signature.open = true
    const input = signature.querySelector('textarea')
    input.value = 'Robin'
    input.dispatchEvent(new Event('input', { bubbles: true }))
    expect(signature.open).toBe(true)
    expect(document.querySelector('[value="simple"]').checked).toBe(true)
    expect(document.querySelector('[data-save-state]').textContent).toBe('Unsaved')
  })

  it('can initialize a validation error page without a selected layout', () => {
    document.querySelector('[data-pw-email-preview]').removeAttribute('data-initialized')
    document.querySelector('[value="simple"]').checked = false
    expect(() => initEmailPreview()).not.toThrow()
  })


  it('keeps sample edits out of the saved-design state and guards unsaved identity edits', () => {
    const sample = document.querySelector('[name="email_design[sampleBody]"]')
    sample.value = 'Preview only'
    sample.dispatchEvent(new Event('input', { bubbles: true }))
    expect(document.querySelector('[data-save-state]').textContent).toBe('Saved')
    editHeader('Unsaved header')
    expect(document.querySelector('[data-save-state]').textContent).toBe('Unsaved')
    const leaving = new Event('beforeunload', { cancelable: true })
    window.dispatchEvent(leaving)
    expect(leaving.defaultPrevented).toBe(true)
    editHeader('')
    expect(document.querySelector('[data-save-state]').textContent).toBe('Saved')
    const restored = new Event('beforeunload', { cancelable: true })
    window.dispatchEvent(restored)
    expect(restored.defaultPrevented).toBe(false)
  })

  it('restores identity defaults and refreshes the unsaved preview', async () => {
    document.querySelector('[data-design-defaults]').click()
    expect(document.querySelector('[name="email_design[headerMarkdown]"]').value).toBe('**%siteName%**')
    expect(document.querySelector('[name="email_design[footerMarkdown]"]').value).toBe('© %year% %siteName%')
    expect(document.querySelector('[data-save-state]').textContent).toBe('Unsaved')
    await vi.advanceTimersByTimeAsync(250)
    expect(fetch.mock.calls[0][1].body.get('email_design[footerMarkdown]')).toBe('© %year% %siteName%')
    expect(document.querySelector('[data-save-state]').textContent).toBe('Unsaved')
  })

  it('retries a failed preview without losing the form or the last rendering', async () => {
    fetch.mockResolvedValueOnce({ ok: false })
    editHeader('Keep this draft')
    await vi.advanceTimersByTimeAsync(250)
    expect(document.querySelector('[data-preview-retry]').hidden).toBe(false)
    document.querySelector('[data-preview-retry]').click()
    await vi.advanceTimersByTimeAsync(0)
    expect(document.querySelector('[data-preview-retry]').hidden).toBe(true)
    expect(document.querySelector('textarea').value).toBe('Keep this draft')
    expect(document.querySelector('iframe').srcdoc).toBe('Updated preview')
  })

  it('switches mobile panels and leaves the editor state intact', () => {
    const panel = document.querySelector('[data-pw-email-preview]')
    panel.scrollIntoView = vi.fn()
    editHeader('Draft')
    document.querySelector('[data-design-panel="preview"]').click()
    expect(panel.dataset.mobilePanel).toBe('preview')
    expect(panel.scrollIntoView).toHaveBeenCalledWith({ block: 'start', behavior: 'instant' })
    expect(document.querySelector('[data-design-panel="preview"]').getAttribute('aria-pressed')).toBe('true')
    expect(document.querySelector('[data-design-panel="settings"]').getAttribute('aria-pressed')).toBe('false')
    document.querySelector('[data-design-panel="settings"]').click()
    expect(panel.dataset.mobilePanel).toBe('settings')
    expect(panel.scrollIntoView).toHaveBeenCalledTimes(2)
    expect(document.querySelector('textarea').value).toBe('Draft')
  })

  it('allows submitting an edited design without an unload warning', () => {
    editHeader('Save this')
    document.querySelector('form').dispatchEvent(new Event('submit', { cancelable: true }))
    const leaving = new Event('beforeunload', { cancelable: true })
    window.dispatchEvent(leaving)
    expect(leaving.defaultPrevented).toBe(false)
  })

  it('compares a refused form with the saved values and normalizes copyright characters', () => {
    const panel = document.querySelector('[data-pw-email-preview]')
    panel.removeAttribute('data-initialized')
    panel.dataset.savedValues = '["simple","Saved header","\\u00a9 Site",""]'
    document.querySelector('[name="email_design[headerMarkdown]"]').value = 'Saved header'
    document.querySelector('[name="email_design[footerMarkdown]"]').value = '© Site'
    initEmailPreview()
    expect(document.querySelector('[data-save-state]').textContent).toBe('Saved')
    editHeader('Refused edit')
    expect(document.querySelector('[data-save-state]').textContent).toBe('Unsaved')
  })

  afterEach(() => {
    vi.useRealTimers()
    vi.unstubAllGlobals()
    document.body.innerHTML = ''
  })

  it('debounces edits and sends the latest unsaved text with the form token', async () => {
    editHeader('First draft')
    await vi.advanceTimersByTimeAsync(100)
    editHeader('Latest draft')
    await vi.advanceTimersByTimeAsync(250)

    expect(fetch).toHaveBeenCalledTimes(1)
    const [, options] = fetch.mock.calls[0]
    expect(options.method).toBe('POST')
    expect(options.body.get('email_design[headerMarkdown]')).toBe('Latest draft')
    expect(options.body.get('email_design[_token]')).toBe('csrf-token')
    expect(options.body.get('preview')).toBe('1')
    expect(document.querySelector('iframe').srcdoc).toBe('Updated preview')
  })

  it('keeps the newest preview even if an aborted request answers last', async () => {
    const first = pendingResponse()
    const second = pendingResponse()
    fetch.mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise)
    editHeader('First draft')
    await vi.advanceTimersByTimeAsync(250)
    editHeader('Latest draft')
    await vi.advanceTimersByTimeAsync(250)
    expect(fetch.mock.calls[0][1].signal.aborted).toBe(true)

    second.resolve(response('Newest preview'))
    await vi.advanceTimersByTimeAsync(0)
    first.resolve(response('Outdated preview'))
    await vi.advanceTimersByTimeAsync(0)
    expect(document.querySelector('iframe').srcdoc).toBe('Newest preview')
    expect(document.querySelector('[data-preview-status]').textContent).toBe('Ready')
  })

  it('keeps the last preview on failure and recovers on the next edit', async () => {
    fetch.mockResolvedValueOnce({ ok: false, status: 422 })
    editHeader('Expired token')
    await vi.advanceTimersByTimeAsync(250)
    expect(document.querySelector('iframe').srcdoc).toBe('Initial preview')
    expect(document.querySelector('[data-preview-status]').textContent).toBe('Failed')
    expect(document.querySelector('iframe').getAttribute('aria-busy')).toBe('false')

    editHeader('Retry')
    await vi.advanceTimersByTimeAsync(250)
    expect(document.querySelector('iframe').srcdoc).toBe('Updated preview')
    expect(document.querySelector('[data-preview-status]').textContent).toBe('Ready')
    expect(document.querySelector('[data-save-state]').textContent).toBe('Unsaved')
  })
})

describe('campaign form previews', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(response('Live campaign')))
  })

  afterEach(() => {
    vi.useRealTimers()
    vi.unstubAllGlobals()
    document.body.innerHTML = ''
  })

  function render(audience = '') {
    document.body.innerHTML = `<div data-pw-email-preview data-preview-kind="campaign" data-preview-url="/admin/newsletter/campaign-preview" data-preview-token="preview-token" data-viewport="mobile" data-mobile-panel="settings">
      <form action="/save">
        <select name="Campaign[audience]"><option value="">Choose</option><option value="1"${audience ? ' selected' : ''}>Audience</option></select>
        <select name="Campaign[emailLayout]"><option value="">Default</option><option value="twig:brand">Brand design</option></select>
        <input name="Campaign[subject]" value="Initial subject">
        <input name="Campaign[preheader]">
        <textarea name="Campaign[bodyMarkdown]"></textarea>
        <input name="Campaign[segmentAsJson]">
        <input name="Campaign[internalName]">
        <input name="Campaign[replyTo]" placeholder="saved@example.test">
      </form>
      <button type="button" data-design-panel="settings">Settings</button><button type="button" data-design-panel="preview">Preview</button>
      <button type="button" data-preview-width="mobile">Mobile</button><button type="button" data-preview-width="desktop">Desktop</button>
      <p data-save-state data-saved="Saved" data-unsaved="Unsaved"></p><p data-preview-status data-empty="Choose an audience" data-updating="Updating" data-ready="Ready" data-failed="Failed"></p>
      <p data-preview-recipients data-template="__count__ eligible for email" hidden></p>
      <button type="button" data-preview-retry hidden>Retry</button>
      <div class="pw-newsletter-design-canvas"><iframe sandbox="" srcdoc="Initial preview"></iframe></div>
    </div>`
    initEmailPreview()
  }

  function edit(name, value, type = 'input') {
    const input = document.querySelector(`[name="${name}"]`)
    input.value = value
    input.dispatchEvent(new Event(type, { bubbles: true }))
  }

  it('waits for an audience, then previews the unsaved campaign without submitting it', async () => {
    render()
    await vi.advanceTimersByTimeAsync(250)
    expect(fetch).not.toHaveBeenCalled()
    expect(document.querySelector('[data-preview-status]').textContent).toBe('Choose an audience')
    expect(document.querySelector('.pw-newsletter-design-canvas').hidden).toBe(true)
    edit('Campaign[audience]', '1', 'change')
    edit('Campaign[subject]', 'Unsaved subject')
    edit('Campaign[bodyMarkdown]', 'Unsaved **body**')
    edit('Campaign[emailLayout]', 'twig:brand', 'change')
    await vi.advanceTimersByTimeAsync(250)
    expect(fetch).toHaveBeenCalledTimes(1)
    const [url, options] = fetch.mock.calls[0]
    expect(url).toBe('/admin/newsletter/campaign-preview')
    expect(options.body.get('_preview_token')).toBe('preview-token')
    expect(options.body.get('Campaign[subject]')).toBe('Unsaved subject')
    expect(options.body.get('Campaign[bodyMarkdown]')).toBe('Unsaved **body**')
    expect(options.body.get('Campaign[emailLayout]')).toBe('twig:brand')
    expect(document.querySelector('iframe').srcdoc).toBe('Live campaign')
    expect(document.querySelector('.pw-newsletter-design-canvas').hidden).toBe(false)
    const recipients = document.querySelector('[data-preview-recipients]')
    expect(recipients.hidden).toBe(true)
    edit('Campaign[internalName]', 'Internal name')
    await vi.advanceTimersByTimeAsync(250)
    expect(fetch).toHaveBeenCalledTimes(1)
    fetch.mockResolvedValueOnce({ ok: true, json: async () => ({ html: 'Updated', estimatedRecipients: 0 }) })
    edit('Campaign[segmentAsJson]', 'Recipient changes')
    await vi.advanceTimersByTimeAsync(250)
    expect(fetch).toHaveBeenCalledTimes(2)
    expect(fetch.mock.calls[1][1].body.get('Campaign[segmentAsJson]')).toBe('Recipient changes')
    expect(recipients.hidden).toBe(false)
    expect(recipients.textContent).toBe('0 eligible for email')
    edit('Campaign[audience]', '', 'change')
    expect(recipients.hidden).toBe(true)
  })

  it('shows the inherited reply address of the selected audience and never a stale one', async () => {
    const inherits = (inheritedReplyTo) => ({ ok: true, json: async () => ({ html: 'Preview', inheritedReplyTo }) })
    render('1')
    const replyTo = document.querySelector('[name="Campaign[replyTo]"]')
    expect(replyTo.placeholder).toBe('saved@example.test')
    fetch.mockResolvedValueOnce(inherits('audience@example.test'))
    await vi.advanceTimersByTimeAsync(250)
    expect(replyTo.placeholder).toBe('audience@example.test')

    edit('Campaign[replyTo]', 'campaign@example.test')
    await vi.advanceTimersByTimeAsync(250)
    expect(fetch).toHaveBeenCalledTimes(1)
    expect(replyTo.value).toBe('campaign@example.test')

    fetch.mockResolvedValueOnce({ ok: false, status: 422 })
    edit('Campaign[emailLayout]', 'twig:brand', 'change')
    await vi.advanceTimersByTimeAsync(250)
    expect(replyTo.placeholder).toBe('')

    fetch.mockResolvedValueOnce(inherits('profile@example.test'))
    edit('Campaign[emailLayout]', '', 'change')
    await vi.advanceTimersByTimeAsync(250)
    expect(replyTo.placeholder).toBe('profile@example.test')
    edit('Campaign[audience]', '', 'change')
    expect(replyTo.placeholder).toBe('')
    expect(replyTo.value).toBe('campaign@example.test')
  })

  it('updates an existing campaign on load and cancels a preview if its audience is cleared', async () => {
    render('1')
    const pending = pendingResponse()
    fetch.mockReturnValueOnce(pending.promise)
    await vi.advanceTimersByTimeAsync(250)
    edit('Campaign[audience]', '', 'change')
    expect(fetch.mock.calls[0][1].signal.aborted).toBe(true)
    pending.resolve(response('Obsolete preview'))
    await vi.advanceTimersByTimeAsync(0)
    expect(document.querySelector('iframe').srcdoc).toBe('Initial preview')
    expect(document.querySelector('[data-preview-status]').textContent).toBe('Choose an audience')
  })
})

describe('automation step and rendered email previews', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(response('Rendered step')))
  })
  afterEach(() => {
    document.body.innerHTML = ''
    vi.useRealTimers()
    vi.unstubAllGlobals()
  })
  function automationForm() {
    document.body.innerHTML = `<form>
      <select name="Automation[audience]"><option value="">Choose</option><option value="1">First</option></select>
      <input name="Automation[steps][2][subject]" value="Second email">
      <textarea name="Automation[steps][2][bodyMarkdown]">Unsaved content</textarea>
      <input name="Automation[steps][0][subject]" value="Other email">
      <input type="checkbox" checked name="Automation[transactional]" value="1">
      <select name="Automation[source]"><option value="booking">Booking</option></select>
      <input type="checkbox" name="Automation[hosts][]" value="one.example">
      <input type="checkbox" name="Automation[hosts][]" value="two.example">
      <input type="number" name="Automation[steps][2][sequenceNumber]" value="3">
      <div data-pw-email-preview data-preview-kind="automation" data-preview-step="2" data-preview-url="/automation-preview" data-preview-token="token">
        <p data-preview-status data-empty="Choose an audience" data-updating="Updating" data-ready="Ready" data-failed="Failed"></p>
        <button data-preview-retry hidden>Retry</button><div class="pw-newsletter-design-canvas"><iframe></iframe></div>
        <span data-preview-design></span><span data-preview-sender></span>
        <button type="button" disabled data-test-url="/automation-test" data-test-token="test-token" data-sending="Sending" data-failed="Failed">Send me a test</button>
        <p data-test-status></p>
      </div></form>`
    initEmailPreview()
    return {
      audience: document.querySelector('select'),
      button: document.querySelector('[data-test-url]'),
      status: document.querySelector('[data-test-status]'),
    }
  }

  it('previews the current step and follows the selected audience', async () => {
    const { audience, button } = automationForm()
    await vi.advanceTimersByTimeAsync(250)
    expect(button.disabled).toBe(true)
    expect(fetch).not.toHaveBeenCalled()
    fetch.mockResolvedValueOnce({ ok: true, json: async () => ({ html: 'Rendered step', design: 'Simple', sender: 'Team' }) })
    audience.value = '1'
    audience.dispatchEvent(new Event('change', { bubbles: true }))
    await vi.advanceTimersByTimeAsync(250)
    expect(document.querySelector('[data-preview-design]').textContent).toBe('Simple')
    expect(document.querySelector('[data-preview-sender]').textContent).toBe('Team')
    expect(button.disabled).toBe(false)
    expect(fetch).toHaveBeenCalledTimes(1)
    expect(fetch.mock.calls[0][1].body.get('_preview_step')).toBe('2')
    expect(fetch.mock.calls[0][1].body.get('Automation[steps][2][bodyMarkdown]')).toBe('Unsaved content')
    expect(document.querySelector('iframe').srcdoc).toBe('Rendered step')
    document.querySelector('[name="Automation[steps][0][subject]"]').dispatchEvent(new Event('input', { bubbles: true }))
    await vi.advanceTimersByTimeAsync(250)
    expect(fetch).toHaveBeenCalledTimes(1)
    audience.value = ''
    audience.dispatchEvent(new Event('change', { bubbles: true }))
    expect(document.querySelector('[data-preview-status]').textContent).toBe('Choose an audience')
    expect(document.querySelector('.pw-newsletter-design-canvas').hidden).toBe(true)
    expect(button.disabled).toBe(true)
    expect(document.querySelector('[data-preview-design]').textContent).toBe('')
    expect(document.querySelector('[data-preview-sender]').textContent).toBe('')
    expect(document.querySelector('textarea').value).toBe('Unsaved content')
  })

  it('refreshes on site or sequence changes and sends every checked site with the test', async () => {
    const { audience, button } = automationForm()
    const hosts = 'Automation[hosts][]'
    const sequence = 'Automation[steps][2][sequenceNumber]'
    const [first, second] = document.getElementsByName(hosts)
    audience.value = '1'
    first.click()
    await vi.advanceTimersByTimeAsync(250)
    expect(fetch.mock.lastCall[1].body.getAll(hosts)).toEqual(['one.example'])
    const number = document.getElementsByName(sequence)[0]
    number.value = '7'
    number.dispatchEvent(new Event('input', { bubbles: true }))
    await vi.advanceTimersByTimeAsync(250)
    expect(fetch.mock.lastCall[1].body.get(sequence)).toBe('7')
    second.click()
    await vi.advanceTimersByTimeAsync(250)
    expect(fetch.mock.lastCall[1].body.getAll(hosts)).toEqual(['one.example', 'two.example'])
    button.click()
    await vi.advanceTimersByTimeAsync(0)
    const [url, options] = fetch.mock.lastCall
    expect(url).toBe('/automation-test')
    expect(options.body.getAll(hosts)).toEqual(['one.example', 'two.example'])
    expect(options.body.get(sequence)).toBe('7')
    first.click()
    second.click()
    await vi.advanceTimersByTimeAsync(250)
    expect(fetch.mock.lastCall[1].body.has(hosts)).toBe(false)
  })

  it('tests only the unsaved step, blocks duplicate sends and reports errors', async () => {
    const { audience, button, status } = automationForm()
    audience.value = '1'
    audience.dispatchEvent(new Event('change', { bubbles: true }))
    await vi.advanceTimersByTimeAsync(250)
    const pending = pendingResponse()
    fetch.mockReturnValueOnce(pending.promise)
    button.click()
    button.click()
    expect(status.textContent).toBe('Sending')
    expect(button.disabled).toBe(true)
    expect(fetch).toHaveBeenCalledTimes(2)
    const [url, options] = fetch.mock.lastCall
    expect(url).toBe('/automation-test')
    expect(options.method).toBe('POST')
    expect(Object.fromEntries(options.body)).toEqual({
      'Automation[audience]': '1',
      'Automation[source]': 'booking',
      'Automation[transactional]': '1',
      'Automation[steps][2][sequenceNumber]': '3',
      'Automation[steps][2][subject]': 'Second email',
      'Automation[steps][2][bodyMarkdown]': 'Unsaved content',
      _preview_step: '2',
      _test_token: 'test-token',
    })
    pending.resolve({ ok: true, json: async () => ({ message: 'Sent' }) })
    await vi.advanceTimersByTimeAsync(0)
    expect(button.disabled).toBe(false)
    expect(status.textContent).toBe('Sent')
    fetch.mockRejectedValueOnce(new Error('Offline'))
    button.click()
    await vi.advanceTimersByTimeAsync(0)
    expect(status.textContent).toBe('Failed')
    expect(button.disabled).toBe(false)
    expect(document.querySelector('iframe').srcdoc).toBe('Rendered step')
    fetch.mockResolvedValueOnce({ ok: false, json: async () => ({ error: 'Write the subject.' }) })
    button.click()
    await vi.advanceTimersByTimeAsync(0)
    expect(status.textContent).toBe('Write the subject.')
    expect(button.disabled).toBe(false)
  })

  it('keeps test delivery separate from preview refreshes and audience removal', async () => {
    const { audience, button, status } = automationForm()
    audience.value = '1'
    audience.dispatchEvent(new Event('change', { bubbles: true }))
    await vi.advanceTimersByTimeAsync(250)
    const pending = pendingResponse()
    fetch.mockReturnValueOnce(pending.promise)
    button.click()
    const subject = document.querySelector('[name="Automation[steps][2][subject]"]')
    subject.dispatchEvent(new Event('input', { bubbles: true }))
    await vi.advanceTimersByTimeAsync(250)
    expect(button.disabled).toBe(true)
    expect(status.textContent).toBe('Sending')
    audience.value = ''
    audience.dispatchEvent(new Event('change', { bubbles: true }))
    pending.resolve({ ok: true, json: async () => ({ message: 'Sent' }) })
    await vi.advanceTimersByTimeAsync(0)
    expect(button.disabled).toBe(true)
    expect(status.textContent).toBe('Sent')
    audience.value = '1'
    audience.dispatchEvent(new Event('change', { bubbles: true }))
    expect(status.textContent).toBe('')
  })

  it('switches a rendered email preview without requesting or requiring a form', () => {
    document.body.innerHTML = '<div data-pw-email-preview data-viewport="mobile"><button data-preview-width="mobile">Mobile</button><button data-preview-width="desktop">Desktop</button><iframe srcdoc="Site design"></iframe></div>'
    initEmailPreview()
    document.querySelector('[data-preview-width="desktop"]').click()
    expect(document.querySelector('[data-pw-email-preview]').dataset.viewport).toBe('desktop')
    expect(document.querySelector('iframe').srcdoc).toBe('Site design')
    expect(fetch).not.toHaveBeenCalled()
  })
})
