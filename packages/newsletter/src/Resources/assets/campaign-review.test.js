import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { runInNewContext } from 'node:vm'

const script = readFileSync(new URL('../public/campaign-review.js', import.meta.url), 'utf8')
const livePreview = '[data-preview-kind="campaign"] iframe'
const reviewPreview = '.pw-campaign-preview iframe'

function renderPreview(selector, readyState = 'complete') {
  const opened = []
  const observed = []
  const frame = Object.assign(new EventTarget(), {
    contentDocument: readyState === null ? null : {
      body: new EventTarget(),
      readyState,
      documentElement: { getBoundingClientRect: () => ({ height: 300.5 }) },
    },
    style: {},
  })
  runInNewContext(script, {
    process,
    document: { querySelector: (query) => query === selector ? frame : null },
    window: { open: (...args) => opened.push(args) },
    ResizeObserver: class {
      observe(body) { observed.push(body) }
    },
  })

  return { frame, opened, observed }
}

function click(body, href) {
  const link = href === undefined ? null : {
    href: new URL(href, 'https://newsletter.test/admin').href,
    getAttribute: (name) => name === 'href' ? href : null,
  }
  const event = new Event('click', { cancelable: true })
  Object.defineProperty(event, 'target', { value: { closest: (selector) => selector === 'a[href]' ? link : null } })
  body.dispatchEvent(event)

  return event.defaultPrevented
}

test('campaign editor opens web links in new tabs after each preview render', () => {
  const { frame, opened, observed } = renderPreview(livePreview)
  assert.equal(click(frame.contentDocument.body, 'https://example.test/first'), true)

  frame.contentDocument = null
  frame.dispatchEvent(new Event('load'))
  frame.contentDocument = { body: new EventTarget() }
  frame.dispatchEvent(new Event('load'))
  assert.equal(click(frame.contentDocument.body, 'http://example.test/second#details'), true)
  assert.deepEqual(opened, [
    ['https://example.test/first', '_blank', 'noopener,noreferrer'],
    ['http://example.test/second#details', '_blank', 'noopener,noreferrer'],
  ])
  assert.deepEqual(observed, [])
})

test('campaign editor leaves anchors and non-web clicks to the browser', () => {
  const { frame, opened } = renderPreview(livePreview)
  const { body } = frame.contentDocument

  assert.equal(click(body, '#details'), false)
  assert.equal(click(body, 'mailto:contact@example.test?body=https://example.test'), false)
  assert.equal(click(body), false)
  assert.deepEqual(opened, [])
})

test('campaign editor waits for the initial preview to load', () => {
  const { frame, opened } = renderPreview(livePreview, 'loading')
  const { body } = frame.contentDocument

  assert.equal(click(body, '/details'), false)
  assert.deepEqual(opened, [])

  frame.dispatchEvent(new Event('load'))
  assert.equal(click(body, '/details'), true)
})

test('campaign editor can start before its preview document is available', () => {
  const { frame, opened } = renderPreview(livePreview, null)
  const body = new EventTarget()

  frame.contentDocument = { body }
  frame.dispatchEvent(new Event('load'))

  assert.equal(click(body, '/details'), true)
  assert.deepEqual(opened, [['https://newsletter.test/details', '_blank', 'noopener,noreferrer']])
})

test('campaign review still opens web links and resizes its preview', () => {
  const { frame, opened, observed } = renderPreview(reviewPreview)
  const { body } = frame.contentDocument

  assert.equal(click(body, '/details'), true)
  assert.deepEqual(opened, [['https://newsletter.test/details', '_blank', 'noopener,noreferrer']])
  assert.deepEqual(observed, [body])
  assert.equal(frame.style.blockSize, '301px')
})

test('campaign review can render without an email preview', () => {
  const { opened, observed } = renderPreview(null)

  assert.deepEqual(opened, [])
  assert.deepEqual(observed, [])
})
