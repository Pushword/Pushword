import assert from 'node:assert/strict'
import { mock, test } from 'node:test'

class Element extends EventTarget {
  classList = { toggle() {} }
  append() {}
  setAttribute() {}

  click() {
    this.dispatchEvent(new Event('click'))
  }
}

test('Enter searches only after the IME has finished composing', async () => {
  globalThis.window = {}
  globalThis.document = { createElement: () => new Element() }
  try {
    const { EmailBlock } = await import('./email-block.js')
    const block = new EmailBlock({ config: { labels: {} } })
    block.loadProviders = mock.fn()
    block.search = mock.fn()
    block.render()

    function keydown(properties) {
      const event = Object.assign(new Event('keydown', { cancelable: true }), { key: 'Enter', ...properties })
      block.query.dispatchEvent(event)
      return event.defaultPrevented
    }

    assert.equal(keydown({ key: 'A' }), false)
    assert.equal(keydown({ isComposing: true }), false)
    assert.equal(keydown({ isComposing: false, keyCode: 229 }), false)
    assert.equal(block.search.mock.callCount(), 0)
    assert.equal(keydown({ isComposing: false, keyCode: 13 }), true)
    assert.equal(block.search.mock.callCount(), 1)
  } finally {
    delete globalThis.document
    delete globalThis.window
  }
})
