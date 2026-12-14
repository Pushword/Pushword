import { afterEach, describe, it, expect, vi } from 'vitest'
import { API } from '@editorjs/editorjs'
import Hyperlink from './Hyperlink'
import { MarkdownUtils } from '../utils/MarkdownUtils'

/**
 * Regression guard for codex-team/editor.js#2821.
 *
 * checkState() runs on every selectionchange, and editor.js listens to that event
 * on the document. Assigning the live `value` property of a focused input moves the
 * caret, which raises selectionchange, which calls checkState again: the inline
 * toolbar rebuilds itself in a loop as soon as the caret sits inside a link.
 *
 * Writing the `value` *attribute* sets the default value instead, touching no
 * selection — the same fix editor.js shipped upstream in 2.31.4 as `defaultValue`.
 * The old assignment is still one keystroke away in the source, so this test is
 * what stops it coming back.
 */

function stubApi(): API {
  return {
    styles: {
      input: 'cdx-input',
      inlineToolButton: 'ce-inline-tool',
      inlineToolButtonActive: 'ce-inline-tool--active',
    },
    i18n: { t: (key: string) => key },
  } as unknown as API
}

/** The URL field, the only text input renderActions() builds (the rest are switches). */
function urlInputOf(wrapper: HTMLElement): HTMLInputElement {
  const input = wrapper.querySelector<HTMLInputElement>('input[placeholder="https://..."]')
  if (!input) throw new Error('renderActions() did not build the URL input')

  return input
}

/**
 * Counts direct writes to the live `value` property. setAttribute() does not go
 * through this setter, which is exactly the distinction under test.
 */
function countValueAssignments(input: HTMLInputElement): () => number {
  const descriptor = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!
  let assignments = 0

  Object.defineProperty(input, 'value', {
    configurable: true,
    get: () => descriptor.get!.call(input),
    set: (value: string) => {
      assignments++
      descriptor.set!.call(input, value)
    },
  })

  return () => assignments
}

function toolWithActions(): { tool: Hyperlink; input: HTMLInputElement } {
  const tool = new Hyperlink({ api: stubApi() })
  const input = urlInputOf(tool.renderActions())

  return { tool, input }
}

/** The two selects renderActions() builds, in the order it appends them. */
function selects(wrapper: HTMLElement): {
  rel: HTMLSelectElement
  design: HTMLSelectElement
} {
  const [rel, design] = wrapper.querySelectorAll<HTMLSelectElement>('select')
  if (!rel || !design) throw new Error('renderActions() did not build both selects')

  return { rel, design }
}

function anchor(html: string): HTMLElement {
  const holder = document.createElement('div')
  holder.innerHTML = html

  return holder.firstElementChild as HTMLElement
}

describe('Hyperlink keyboard confirmation', () => {
  it.each([{ key: 'Enter', isComposing: true }, { key: 'Enter', keyCode: 229 }, { key: 'a' }])(
    'applies the link only on Enter outside IME composition (%o)',
    (ignoredKey) => {
      const { tool, input } = toolWithActions()
      const link = anchor('<a href="/original">Original</a>')
      ;(tool as unknown as { anchorTag: HTMLElement }).anchorTag = link
      tool.updateActionValues(link)
      const close = vi.spyOn(tool, 'closeActions').mockImplementation(() => {})
      input.value = '/updated'

      const event = new KeyboardEvent('keydown', { cancelable: true, ...ignoredKey })
      input.dispatchEvent(event)
      expect(event.defaultPrevented).toBe(false)
      expect(link.getAttribute('href')).toBe('/original')
      expect(close).not.toHaveBeenCalled()

      input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', cancelable: true }))
      expect(link.getAttribute('href')).toBe('/updated')
      expect(close).toHaveBeenCalledOnce()
    },
  )
})

describe('Hyperlink.updateActionValues', () => {
  it('writes the href as the value attribute, never as the live property', () => {
    const { tool, input } = toolWithActions()
    const assignments = countValueAssignments(input)

    tool.updateActionValues(anchor('<a href="/">Homepage</a>'))

    expect(assignments()).toBe(0)
    expect(input.getAttribute('value')).toBe('/')
    // The attribute is what an untouched input displays, so the field still shows it.
    expect(input.value).toBe('/')
  })

  it('clears the field through the attribute too when the anchor has no href', () => {
    const { tool, input } = toolWithActions()
    const assignments = countValueAssignments(input)

    tool.updateActionValues(anchor('<a>Not linked yet</a>'))

    expect(assignments()).toBe(0)
    expect(input.getAttribute('value')).toBe('')
  })

  it('reads back the rel, target and design an anchor already carries', () => {
    const { tool } = toolWithActions()
    const wrapper = tool.renderActions()

    tool.updateActionValues(
      anchor('<a href="/x" rel="obfuscate" target="_blank" class="link-btn">x</a>'),
    )

    const switches = wrapper.querySelectorAll<HTMLInputElement>('input[type="checkbox"]')
    expect([...switches].every((box) => box.checked)).toBe(true)
    expect(selects(wrapper).rel.value).toBe('obfuscate')
    expect(selects(wrapper).design.value).toBe('link-btn')
  })

  it('keeps a rel the list does not offer rather than dropping it silently', () => {
    const { tool } = toolWithActions()
    const wrapper = tool.renderActions()

    tool.updateActionValues(anchor('<a href="/x" rel="me">x</a>'))

    // Without an option of its own the select would fall back to "no rel", and
    // the next change would strip the attribute off the link.
    expect(selects(wrapper).rel.value).toBe('me')
  })

  it('keeps a class the design list does not offer, the way it keeps a rel', () => {
    const { tool } = toolWithActions()
    const wrapper = tool.renderActions()

    tool.updateActionValues(anchor('<a href="/x" class="badge badge-new">x</a>'))

    expect(selects(wrapper).design.value).toBe('badge badge-new')
  })

  it('drops the previous link\'s unlisted value instead of stacking options', () => {
    const { tool } = toolWithActions()
    const wrapper = tool.renderActions()

    tool.updateActionValues(anchor('<a href="/a" rel="me">a</a>'))
    tool.updateActionValues(anchor('<a href="/b" rel="nofollow">b</a>'))

    const values = Array.from(selects(wrapper).rel.options).map((option) => option.value)
    expect(values).not.toContain('me')
  })
})

describe('Hyperlink text selection', () => {
  afterEach(() => document.body.replaceChildren())

  function selected() {
    document.body.innerHTML = '<p contenteditable="true"><a href="/page">example mon texte sélectionné suite</a></p>'
    const link = document.querySelector('a')!
    const text = link.firstChild!
    getSelection()!.setBaseAndExtent(text, 8, text, 29)
    const api = stubApi()
    api.selection = {
      findParentTag: () => document.querySelector('a'),
      expandToTag: vi.fn(),
    } as unknown as API['selection']
    api.inlineToolbar = { close: vi.fn(), open: vi.fn() }
    const tool = new Hyperlink({ api })
    tool.render()
    const wrapper = tool.renderActions()
    document.body.append(wrapper)
    return { tool, link, api, wrapper }
  }

  it('detects a link without expanding its selected text or focusing its URL field', async () => {
    const { tool, api, wrapper } = selected()
    document.querySelector('p')!.focus()
    const active = document.activeElement
    expect(tool.checkState()).toBe(false)
    await new Promise(resolve => setTimeout(resolve, 0))
    expect(getSelection()!.toString()).toBe('mon texte sélectionné')
    expect(document.activeElement).toBe(active)
    expect(wrapper.querySelector('input')).not.toBe(document.activeElement)
    expect(api.selection.expandToTag).not.toHaveBeenCalled()
  })

  it('edits the whole link address while restoring only the original selected words', () => {
    const { tool, link, api, wrapper } = selected()
    tool.surround(getSelection()!.getRangeAt(0))
    expect(document.activeElement).toBe(urlInputOf(wrapper))
    urlInputOf(wrapper).value = '/other'
    tool.updateLink()
    tool.closeActions()
    expect(link.getAttribute('href')).toBe('/other')
    expect(link.textContent).toBe('example mon texte sélectionné suite')
    expect(getSelection()!.toString()).toBe('mon texte sélectionné')
    expect(api.selection.expandToTag).not.toHaveBeenCalled()
  })

  it('does not reuse an earlier link for a selection spanning two identical anchors', () => {
    const { tool } = selected()
    tool.checkState()
    document.querySelector('p')!.innerHTML = '<a href="/one">same</a> and <a href="/two">same</a>'
    const links = document.querySelectorAll('a')
    getSelection()!.setBaseAndExtent(links[0]!.firstChild!, 0, links[1]!.firstChild!, 4)
    expect(tool.checkState()).toBe(false)
    expect(getSelection()!.toString()).toBe('same and same')
    expect(document.querySelector('button')?.classList.contains('ce-inline-tool--active')).toBeFalsy()
  })
})

describe('Hyperlink field labels', () => {
  it('names both selects outside their option list, so the name survives a pick', () => {
    const wrapper = new Hyperlink({ api: stubApi() }).renderActions()

    const labels = Array.from(
      wrapper.querySelectorAll<HTMLElement>('.link-options__label'),
    ).map((label) => label.textContent)

    expect(labels).toEqual(['Page or URL', 'Rel', 'Style'])
    // The blank option names the empty value now, not the field.
    expect(selects(wrapper).rel.options[0]?.text).toBe('None')
    expect(selects(wrapper).design.options[0]?.text).toBe('Text link')
  })

  it('opens both selects on their empty option', () => {
    const wrapper = new Hyperlink({ api: stubApi() }).renderActions()

    expect(selects(wrapper).rel.value).toBe('')
    expect(selects(wrapper).design.value).toBe('')
  })
})

describe('Hyperlink URL safety', () => {
  it('rejects a script URL without removing the existing link', () => {
    const { tool, input } = toolWithActions()
    const link = anchor('<a href="/safe">Safe</a>')
    ;(tool as any).anchorTag = link
    input.value = 'javascript:alert(1)'

    tool.updateLink()

    expect(link.getAttribute('href')).toBe('/safe')
    expect(input.getAttribute('aria-invalid')).toBe('true')
    const error = input.closest('.link-options-wrapper')!.querySelector<HTMLElement>('[role="alert"]')!
    expect(error.hidden).toBe(false)

    input.value = '/valid'
    tool.updateLink()
    expect(link.getAttribute('href')).toBe('/valid')
    expect(input.hasAttribute('aria-invalid')).toBe(false)
  })

  it('keeps relative and mailto links', () => {
    const { tool, input } = toolWithActions()
    const link = anchor('<a>Safe</a>')
    ;(tool as any).anchorTag = link

    input.value = '/contact'
    tool.updateLink()
    expect(link.getAttribute('href')).toBe('/contact')

    input.value = 'mailto:hello@example.com'
    tool.updateLink()
    expect(link.getAttribute('href')).toBe('mailto:hello@example.com')
  })
})

describe('Hyperlink.renderActions', () => {
  it('offers the rels the site declares instead of the built-in ones', () => {
    const tool = new Hyperlink({
      api: stubApi(),
      config: { availableRels: { 'my profile': 'me' } },
    })

    const values = Array.from(selects(tool.renderActions()).rel.options).map((o) => o.value)

    expect(values).toEqual(['', 'me'])
  })
})

describe('Hyperlink.updateLink', () => {
  it('writes the picked rel onto the anchor', () => {
    const { tool } = toolWithActions()
    const wrapper = tool.renderActions()
    const link = anchor('<a href="/x">x</a>')
    tool.updateActionValues(link)
    ;(tool as unknown as { anchorTag: HTMLElement }).anchorTag = link

    selects(wrapper).rel.value = 'nofollow sponsored'
    tool.updateLink()

    expect(link.getAttribute('rel')).toBe('nofollow sponsored')
  })

  it('removes the attribute when no rel is picked', () => {
    const { tool } = toolWithActions()
    const wrapper = tool.renderActions()
    const link = anchor('<a href="/x" rel="nofollow">x</a>')
    tool.updateActionValues(link)
    ;(tool as unknown as { anchorTag: HTMLElement }).anchorTag = link

    selects(wrapper).rel.value = ''
    tool.updateLink()

    expect(link.hasAttribute('rel')).toBe(false)
  })
})

describe('Hyperlink.clear', () => {
  /** A paragraph holding the anchor surround() wrapped the selection in. */
  function openedOn(html: string): { tool: Hyperlink; paragraph: HTMLElement } {
    const { tool } = toolWithActions()
    const paragraph = document.createElement('p')
    paragraph.innerHTML = html
    ;(tool as unknown as { anchorTag: HTMLElement }).anchorTag = paragraph.querySelector('a')!

    return { tool, paragraph }
  }

  it('drops the anchor of a link closed without an address, keeping its text', () => {
    const { tool, paragraph } = openedOn('Texte <a><b>de</b> dépa</a>rt')

    tool.clear()

    expect(paragraph.innerHTML).toBe('Texte <b>de</b> départ')
  })

  it('keeps a link that has its address', () => {
    const { tool, paragraph } = openedOn('Texte <a href="/velo">de dépa</a>rt')

    tool.clear()

    expect(paragraph.querySelector('a')?.getAttribute('href')).toBe('/velo')
    expect(paragraph.querySelector('a')?.textContent).toBe('de dépa')
  })

  it('drops an anchor given options but no address, since it still leads nowhere', () => {
    // A rel or new-tab switch picked, then the panel abandoned: updateLink()
    // wrote those, but without an href there is no link to keep.
    const { tool, paragraph } = openedOn('Texte <a rel="nofollow" target="_blank">de dépa</a>rt')

    tool.clear()

    expect(paragraph.innerHTML).toBe('Texte de départ')
  })

  it('does nothing when the toolbar closes on a selection that was never linked', () => {
    // Every inline-toolbar close calls clear(), most of them with no anchor at all.
    const { tool } = toolWithActions()

    expect(() => tool.clear()).not.toThrow()
  })

  it('leaves the paragraph alone when closeActions() already detached the anchor', () => {
    // closeActions() unlinks an empty-address anchor, then closes the toolbar,
    // which calls clear() on that anchor, now out of the document.
    const { tool, paragraph } = openedOn('Texte <a>de dépa</a>rt')
    const detached = paragraph.querySelector('a')!
    detached.replaceWith(...detached.childNodes)

    expect(() => tool.clear()).not.toThrow()
    expect(paragraph.innerHTML).toBe('Texte de départ')
    expect(detached.parentNode).toBeNull()
  })
})

describe('Hyperlink sanitize rules', () => {
  it('allow every attribute the markdown import writes on a link', () => {
    // Editor.js cleans a paragraph with these rules on save: an attribute the
    // import writes but the rules omit is lost, and with it its markdown.
    const holder = document.createElement('div')
    holder.innerHTML = MarkdownUtils.convertInlineMarkdownToHtml(
      '#[a](/b "T"){target="_blank" class="link-btn"}',
    )
    const attributes = holder.querySelector('a')!.getAttributeNames()

    expect(attributes).toEqual(['href', 'title', 'rel', 'target', 'class'])
    attributes.forEach((name) => expect(Hyperlink.sanitize.a).toHaveProperty(name, true))
  })
})

describe('Hyperlink options: false', () => {
  /** Opens a link the way checkState() does: remember it, then load its attributes. */
  function startEditing(tool: Hyperlink, link: HTMLElement): void {
    ;(tool as unknown as { anchorTag: HTMLElement }).anchorTag = link
    tool.updateActionValues(link)
  }

  function toolWithoutOptions(): { tool: Hyperlink; wrapper: HTMLElement } {
    const tool = new Hyperlink({ api: stubApi(), config: { options: false } })

    return { tool, wrapper: tool.renderActions() }
  }

  it('shows the address field alone', () => {
    const { wrapper } = toolWithoutOptions()

    expect(urlInputOf(wrapper)).toBeTruthy()
    expect(wrapper.querySelector('.link-options__fields')).toBeNull()
    expect(wrapper.querySelectorAll('select, input[type="checkbox"]')).toHaveLength(0)
  })

  it('keeps the target, rel and class a link already carries when its address changes', () => {
    const { tool, wrapper } = toolWithoutOptions()
    const link = anchor(
      '<a href="/old" rel="nofollow" target="_blank" class="link-btn">x</a>',
    )
    startEditing(tool, link)

    urlInputOf(wrapper).value = '/new'
    tool.updateLink()

    expect(link.getAttribute('href')).toBe('/new')
    expect(link.getAttribute('rel')).toBe('nofollow')
    expect(link.getAttribute('target')).toBe('_blank')
    expect(link.getAttribute('class')).toBe('link-btn')
  })

  it('keeps a rel and class the hidden lists do not offer when the address changes', () => {
    const { tool, wrapper } = toolWithoutOptions()
    const link = anchor('<a href="/old" rel="me" class="badge badge-new">x</a>')
    startEditing(tool, link)

    urlInputOf(wrapper).value = '/new'
    tool.updateLink()

    expect(link.getAttribute('rel')).toBe('me')
    expect(link.getAttribute('class')).toBe('badge badge-new')
  })

  it('writes a new link as a plain one', () => {
    const { tool, wrapper } = toolWithoutOptions()
    const link = anchor('<a>new</a>')
    startEditing(tool, link)

    urlInputOf(wrapper).value = '/page'
    tool.updateLink()

    expect(link.outerHTML).toBe('<a href="/page">new</a>')
  })
})

describe('Hyperlink page suggestions', () => {
  it('selects the page found by title and applies its complete URL to the link', async () => {
    window.pageLinkList = [
      { uri: '/blog/a-long-mountain-route', title: 'Mountain route' },
    ]
    const tool = new Hyperlink({ api: stubApi() })
    const wrapper = tool.renderActions()
    document.body.append(wrapper)
    const link = anchor('<a href="/old">Walk</a>')
    ;(tool as unknown as { anchorTag: HTMLElement }).anchorTag = link
    const input = urlInputOf(wrapper)

    try {
      input.value = 'mountain'
      input.dispatchEvent(new Event('input'))
      await new Promise((resolve) => setTimeout(resolve, 0))
      const option = wrapper.querySelector<HTMLElement>('[role="option"]')!
      expect(option).not.toBeNull()
      expect(option.textContent).toContain('Mountain route')
      option.click()
      input.dispatchEvent(new Event('change', { bubbles: true }))
      expect(link.getAttribute('href')).toBe('/blog/a-long-mountain-route')
      expect(wrapper.querySelector('.link-suggestions__preview')!.textContent).toContain(
        'Mountain route',
      )
    } finally {
      wrapper.remove()
      delete window.pageLinkList
    }
  })

  it('keeps the title search open when Editor.js refreshes an existing link state', async () => {
    window.pageLinkList = [{ uri: '/walk', title: 'Mountain route' }]
    const tool = new Hyperlink({ api: stubApi() })
    const wrapper = tool.renderActions()
    document.body.append(wrapper)
    const input = urlInputOf(wrapper)

    try {
      input.focus()
      input.value = 'mountain'
      input.dispatchEvent(new Event('input'))
      await new Promise((resolve) => setTimeout(resolve, 0))
      tool.updateActionValues(anchor('<a href="/old">Walk</a>'))
      expect(input.value).toBe('mountain')
      expect(input.getAttribute('aria-expanded')).toBe('true')
      expect(wrapper.querySelector('[role="option"]')!.textContent).toContain(
        'Mountain route',
      )
    } finally {
      wrapper.remove()
      delete window.pageLinkList
    }
  })

  it('still suggests paths supplied by older widget templates', async () => {
    window.pagesUriList = ['/older-widget/path']
    const wrapper = new Hyperlink({ api: stubApi() }).renderActions()
    const input = urlInputOf(wrapper)

    try {
      input.value = 'older-widget'
      input.dispatchEvent(new Event('input'))
      await new Promise((resolve) => setTimeout(resolve, 0))
      expect(wrapper.querySelector('[role="option"]')!.textContent).toBe(
        '/older-widget/path',
      )
    } finally {
      delete window.pagesUriList
    }
  })
})
