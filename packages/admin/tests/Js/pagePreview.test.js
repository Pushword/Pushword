// @vitest-environment jsdom

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { bindPagePreview } from '../../src/Resources/assets/admin.pagePreview.js'

describe('page preview', () => {
  let panel, frame, field, fetcher, fitFrame, observe, disconnect

  beforeEach(() => {
    vi.useFakeTimers()
    document.body.innerHTML = `
      <form data-pw-page-revision-form>
        <input name="Page[h1]" value="Heading">
        <input name="Page[title]" value="Title">
        <textarea name="Page[mainContent]">Saved</textarea>
      </form>
      <aside data-pw-page-preview data-url="/preview" data-base="https://site.test/article" data-token="csrf" data-loading="Loading" data-error="Failed">
        <p role="status" hidden></p>
        <button data-pw-preview-width="24rem" data-pw-preview-mobile aria-pressed="false">Mobile</button>
        <button data-pw-preview-width="64rem" aria-pressed="true">Desktop</button>
        <div data-pw-preview-viewport><template><iframe sandbox></iframe></template></div>
      </aside>`
    panel = document.querySelector('aside')
    frame = panel.querySelector('template').content.querySelector('iframe')
    field = document.querySelector('textarea')
    fetcher = vi.fn()
    observe = vi.fn()
    disconnect = vi.fn()
    vi.stubGlobal('fetch', fetcher)
    vi.stubGlobal('ResizeObserver', class {
      constructor(callback) { fitFrame = callback }
      observe = observe
      disconnect = disconnect
    })
    Object.defineProperties(panel.querySelector('[data-pw-preview-viewport]'), {
      clientWidth: { value: 512, configurable: true },
      clientHeight: { value: 450 },
    })
    Object.defineProperty(frame, 'offsetWidth', {
      get: () => frame.style.width === '24rem' ? 384 : 1024,
    })
    bindPagePreview(panel, field.form)
  })

  afterEach(() => {
    vi.useRealTimers()
    vi.unstubAllGlobals()
  })

  function edit(value) {
    field.value = value
    field.dispatchEvent(new Event('input', { bubbles: true }))
  }

  function response(html) {
    return { ok: true, json: async () => ({ html }) }
  }

  it('uses the unsaved body, then changes device width without requesting another render', async () => {
    fetcher.mockResolvedValue(response('<p>Unsaved markup</p>'))
    edit('Unsaved Markdown')
    await vi.advanceTimersByTimeAsync(500)
    expect(fetcher).not.toHaveBeenCalled()
    expect(panel.querySelector('iframe')).toBeNull()
    panel.dispatchEvent(new Event('show.bs.offcanvas'))
    expect(panel.querySelector('[role="status"]').textContent).toBe('Loading')
    expect(panel.querySelector('iframe')).toBeNull()
    await vi.advanceTimersByTimeAsync(0)
    expect(panel.querySelector('iframe[sandbox]')).toBe(frame)
    expect(fetcher).toHaveBeenCalledWith('/preview', expect.objectContaining({
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': 'csrf' },
      body: '{"h1":"Heading","title":"Title","mainContent":"Unsaved Markdown"}',
    }))
    expect(frame.srcdoc).toMatch(/^<!doctype html>/)
    expect(frame.srcdoc).toContain('<base href="https://site.test/article">')
    expect(frame.srcdoc).toContain('<p>Unsaved markup</p>')
    expect(panel.querySelector('[role="status"]').hidden).toBe(true)
    expect(observe).toHaveBeenCalledWith(frame.parentElement)
    expect(frame.style.zoom).toBe('0.5')
    expect(frame.style.height).toBe('900px')

    const [mobile, desktop] = panel.querySelectorAll('button')
    mobile.click()
    expect(frame.style.width).toBe('24rem')
    expect(frame.style.zoom).toBe('1')
    expect(frame.style.height).toBe('450px')
    expect(mobile.getAttribute('aria-pressed')).toBe('true')
    expect(mobile.classList.contains('active')).toBe(true)
    expect(mobile.classList.contains('fw-semibold')).toBe(true)
    expect(desktop.classList.contains('active')).toBe(false)
    expect(desktop.classList.contains('fw-semibold')).toBe(false)
    expect(desktop.getAttribute('aria-pressed')).toBe('false')
    desktop.click()
    expect(frame.style.width).toBe('64rem')
    edit('Unsaved Markdown')
    await vi.advanceTimersByTimeAsync(500)
    expect(fetcher).toHaveBeenCalledTimes(1)
    expect(panel.querySelector('[role="status"]').hidden).toBe(true)

    const append = vi.spyOn(frame.parentElement, 'append')
    fetcher.mockResolvedValue(response('<p>Updated markup</p>'))
    edit('Updated Markdown')
    await vi.advanceTimersByTimeAsync(300)
    expect(frame.srcdoc).toContain('<p>Updated markup</p>')
    expect(append).not.toHaveBeenCalled()
  })

  it('starts on mobile on a narrow screen and preserves an explicit desktop choice', async () => {
    vi.stubGlobal('innerWidth', 390)
    const narrowPanel = panel.cloneNode(true)
    panel.replaceWith(narrowPanel)
    bindPagePreview(narrowPanel, field.form)

    const [mobile, desktop] = narrowPanel.querySelectorAll('button')
    const narrowFrame = narrowPanel.querySelector('template').content.querySelector('iframe')
    expect(narrowFrame.style.width).toBe('24rem')
    expect(mobile.getAttribute('aria-pressed')).toBe('true')
    desktop.click()
    fetcher.mockResolvedValue(response('<p>Desktop preview</p>'))
    narrowPanel.dispatchEvent(new Event('show.bs.offcanvas'))
    await vi.advanceTimersByTimeAsync(0)
    expect(narrowFrame.style.width).toBe('64rem')
    expect(desktop.getAttribute('aria-pressed')).toBe('true')
  })

  it('uses the desktop viewport starting at 768 pixels', () => {
    vi.stubGlobal('innerWidth', 768)
    const widePanel = panel.cloneNode(true)
    panel.replaceWith(widePanel)
    bindPagePreview(widePanel, field.form)

    const [mobile, desktop] = widePanel.querySelectorAll('button')
    expect(mobile.getAttribute('aria-pressed')).toBe('false')
    expect(desktop.getAttribute('aria-pressed')).toBe('true')
  })

  it('coalesces edits and ignores an older response after cancellation', async () => {
    let finish
    fetcher.mockImplementationOnce(() => new Promise(resolve => { finish = resolve }))
    fetcher.mockResolvedValueOnce(response('<p>Latest</p>'))
    panel.dispatchEvent(new Event('show.bs.offcanvas'))
    const signal = fetcher.mock.calls[0][1].signal
    edit('First')
    await vi.advanceTimersByTimeAsync(200)
    edit('Latest')
    expect(signal.aborted).toBe(true)
    await vi.advanceTimersByTimeAsync(299)
    expect(fetcher).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(1)
    finish(response('<p>Old</p>'))
    await vi.advanceTimersByTimeAsync(0)
    expect(fetcher).toHaveBeenCalledTimes(2)
    expect(frame.srcdoc).toContain('<p>Latest</p>')
    expect(frame.srcdoc).not.toContain('<p>Old</p>')
  })

  it('retains the last preview on failure and cancels updates after closing', async () => {
    const invalid = { ...response('<p>Not a preview</p>'), ok: false }
    fetcher.mockResolvedValueOnce(response('<p>Saved</p>')).mockResolvedValueOnce(invalid)
    panel.dispatchEvent(new Event('show.bs.offcanvas'))
    await vi.advanceTimersByTimeAsync(0)
    edit('Broken')
    await vi.advanceTimersByTimeAsync(300)
    expect(frame.srcdoc).toContain('<p>Saved</p>')
    expect(panel.querySelector('[role="status"]').textContent).toBe('Failed')

    edit('Another edit')
    panel.dispatchEvent(new Event('hide.bs.offcanvas'))
    expect(disconnect).toHaveBeenCalledOnce()
    edit('Edit while closed')
    await vi.advanceTimersByTimeAsync(500)
    expect(fetcher).toHaveBeenCalledTimes(2)
  })

  it('updates after a change event and ignores an error from a canceled request', async () => {
    let reject
    fetcher.mockImplementationOnce(() => new Promise((resolve, fail) => { reject = fail }))
    fetcher.mockResolvedValueOnce(response('<p>Updated</p>'))
    panel.dispatchEvent(new Event('show.bs.offcanvas'))
    field.value = 'Updated'
    field.dispatchEvent(new Event('change', { bubbles: true }))
    reject(new Error('Aborted'))
    await vi.advanceTimersByTimeAsync(0)
    expect(panel.querySelector('[role="status"]').textContent).not.toBe('Failed')
    await vi.advanceTimersByTimeAsync(300)
    expect(frame.srcdoc).toContain('<p>Updated</p>')
  })

  it('binds the page editor automatically', async () => {
    const panelCopy = panel.cloneNode(true)
    panel.replaceWith(panelCopy)
    fetcher.mockResolvedValue(response('<p>Automatic preview</p>'))
    vi.resetModules()
    await import('../../src/Resources/assets/admin.pagePreview.js')
    panelCopy.dispatchEvent(new Event('show.bs.offcanvas'))
    await vi.advanceTimersByTimeAsync(0)
    expect(panelCopy.querySelector('iframe').srcdoc).toContain('<p>Automatic preview</p>')
  })

  it('leaves pages without an edit form alone', async () => {
    field.form.remove()
    vi.resetModules()
    await import('../../src/Resources/assets/admin.pagePreview.js')
    expect(fetcher).not.toHaveBeenCalled()
  })

  it('omits unavailable fields and ignores resize notifications while hidden', async () => {
    field.form.querySelector('[name="Page[title]"]').remove()
    fetcher.mockResolvedValue(response('<p>Ready</p>'))
    panel.dispatchEvent(new Event('show.bs.offcanvas'))
    await vi.advanceTimersByTimeAsync(0)
    expect(JSON.parse(fetcher.mock.calls[0][1].body)).toEqual({ h1: 'Heading', mainContent: 'Saved' })

    fitFrame()
    Object.defineProperty(frame.parentElement, 'clientWidth', { value: 0 })
    fitFrame()
    expect(frame.style.zoom).toBe('0.5')
    expect(frame.style.height).toBe('900px')
  })
})
