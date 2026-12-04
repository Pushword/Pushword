const reviewFrame = document.querySelector('.pw-campaign-preview iframe')
const frame = reviewFrame ?? document.querySelector('[data-preview-kind="campaign"] iframe')

function openPreviewLink(event) {
  const link = event.target.closest('a[href]')
  if (!link || link.getAttribute('href').startsWith('#') || !/^https?:/.test(link.href)) return
  event.preventDefault()
  window.open(link.href, '_blank', 'noopener,noreferrer')
}

if (frame) {
  const resize = () => {
    const document = frame.contentDocument
    if (!document?.body) return
    frame.style.blockSize = `${Math.ceil(document.documentElement.getBoundingClientRect().height)}px`
  }
  const setupPreview = () => {
    const body = frame.contentDocument?.body
    if (!body) return
    body.addEventListener('click', openPreviewLink)
    if (!reviewFrame) return
    new ResizeObserver(resize).observe(body)
    resize()
  }
  frame.addEventListener('load', setupPreview)
  if (frame.contentDocument?.readyState === 'complete') setupPreview()
}
