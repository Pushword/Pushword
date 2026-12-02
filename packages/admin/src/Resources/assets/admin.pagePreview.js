export function bindPagePreview(panel, form) {
  const viewport = panel.querySelector('[data-pw-preview-viewport]')
  const frame = viewport.querySelector('template').content.querySelector('iframe')
  const status = panel.querySelector('[role="status"]')
  const widths = panel.querySelectorAll('[data-pw-preview-width]')
  const fields = ['h1', 'title', 'mainContent']
  let visible = false
  let timer
  let pending
  let rendered

  function showStatus(message) {
    status.textContent = message
    status.hidden = !message
  }

  async function render() {
    const body = JSON.stringify(Object.fromEntries(fields.flatMap((name) => {
      const field = form.querySelector(`[name$="[${name}]"]`)
      return field ? [[name, field.value]] : []
    })))
    if (rendered === body) {
      showStatus('')
      return
    }

    const { signal } = pending = new AbortController()
    showStatus(panel.dataset.loading)
    try {
      const response = await fetch(panel.dataset.url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': panel.dataset.token },
        body,
        signal,
      })
      if (!response.ok) throw new Error('Preview request failed')
      const { html } = await response.json()
      if (signal.aborted) return

      const preview = new DOMParser().parseFromString(html, 'text/html')
      const base = preview.createElement('base')
      base.href = new URL(panel.dataset.base, document.baseURI).href
      preview.head.prepend(base)
      frame.srcdoc = '<!doctype html>' + preview.documentElement.outerHTML
      if (!frame.isConnected) {
        viewport.append(frame)
        fitFrame()
      }
      rendered = body
      showStatus('')
    } catch {
      if (!signal.aborted) showStatus(panel.dataset.error)
    }
  }

  function refresh() {
    if (!visible) return
    clearTimeout(timer)
    pending?.abort()
    timer = setTimeout(render, 300)
  }

  function fitFrame() {
    if (!viewport.clientWidth || !frame.offsetWidth) return
    const zoom = Math.min(1, viewport.clientWidth / frame.offsetWidth)
    frame.style.zoom = zoom
    frame.style.height = `${viewport.clientHeight / zoom}px`
  }

  const resize = new ResizeObserver(fitFrame)
  panel.addEventListener('show.bs.offcanvas', () => {
    visible = true
    resize.observe(viewport)
    void render()
  })
  panel.addEventListener('hide.bs.offcanvas', () => {
    visible = false
    resize.disconnect()
    clearTimeout(timer)
    pending?.abort()
  })
  form.addEventListener('input', refresh)
  form.addEventListener('change', refresh)

  function selectWidth(button) {
    frame.style.width = button.dataset.pwPreviewWidth
    fitFrame()
    for (const option of widths) {
      const selected = option === button
      option.classList.toggle('active', selected)
      option.classList.toggle('fw-semibold', selected)
      option.setAttribute('aria-pressed', String(selected))
    }
  }

  const mobile = panel.querySelector('[data-pw-preview-mobile]')
  if (mobile && window.innerWidth < 768) selectWidth(mobile)

  for (const button of widths) {
    button.addEventListener('click', () => selectWidth(button))
  }
}

const panel = document.querySelector('[data-pw-page-preview]')
const form = document.querySelector('form[data-pw-page-revision-form]')
if (panel && form) bindPagePreview(panel, form)
