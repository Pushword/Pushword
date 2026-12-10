import { describe, it, expect, beforeEach, vi } from 'vitest'
import List from './List'
import { MarkdownUtils } from '../utils/MarkdownUtils'

type CapturedList = { style: string; items: any[] }

/**
 * Drive List.importFromMarkdown with a stub editor and return the data that
 * would be written into the inserted list block.
 */
function importList(markdown: string): CapturedList {
  let captured: CapturedList | null = null
  const editor = {
    blocks: {
      insert: () => ({ id: 'block-id' }),
      update: (_id: string, data: CapturedList) => {
        captured = data
      },
    },
  } as any

  List.importFromMarkdown(editor, markdown)

  if (captured === null) {
    throw new Error('list block was never updated')
  }
  return captured
}

describe('List.importFromMarkdown', () => {
  it('imports a "tight" unordered list (no blank lines) as one item per line', () => {
    const markdown = ['- [A](#a)', '- [B](#b)', '- [C](#c)'].join('\n')

    const data = importList(markdown)

    expect(data.style).toBe('unordered')
    expect(data.items).toHaveLength(3)
    expect(data.items.map((i) => i.content)).toEqual([
      '<a href="#a">A</a>',
      '<a href="#b">B</a>',
      '<a href="#c">C</a>',
    ])
    // items 2..N must not be folded into the first item's content
    expect(data.items[0].content).not.toContain('<br>')
  })

  it('imports a tight ordered list as one item per line', () => {
    const markdown = ['1. First', '2. Second', '3. Third'].join('\n')

    const data = importList(markdown)

    expect(data.style).toBe('ordered')
    expect(data.items.map((i) => i.content)).toEqual(['First', 'Second', 'Third'])
  })

  it('nests items by their indentation', () => {
    const markdown = ['- Parent', '  - Child', '  - Child 2', '- Sibling'].join('\n')

    const data = importList(markdown)

    expect(data.items).toHaveLength(2)
    expect(data.items[0].content).toBe('Parent')
    expect(data.items[0].items.map((i: any) => i.content)).toEqual(['Child', 'Child 2'])
    expect(data.items[1].content).toBe('Sibling')
  })

  it('converts inline markdown inside item content', () => {
    const data = importList('- **bold** and _italic_')

    expect(data.items[0].content).toBe('<b>bold</b> and <i>italic</i>')
  })

  it('imports task list markers as a checklist', () => {
    const data = importList(['- [ ] todo', '- [x] done'].join('\n'))

    expect(data.style).toBe('checklist')
    expect(data.items.map((i) => i.content)).toEqual(['todo', 'done'])
    expect(data.items.map((i) => i.meta.checked)).toEqual([false, true])
  })

  it('joins a continuation line as a newline after a soft line break', () => {
    const data = importList('- Déjeuner :\n  80 €')

    expect(data.items[0].content).toBe('Déjeuner :\n80 €')
  })

  it('joins a continuation line with a <br> after a trailing backslash, dropping it', () => {
    const data = importList('- Déjeuner :\\\n  80 €')

    expect(data.items[0].content).toBe('Déjeuner :<br>80 €')
  })

  it('reads blank lines between items as a loose list, not as line breaks', () => {
    const data = importList('* Vélos\n\n    - VTC\n\n    - VAE')

    expect(data.items[0].content).toBe('Vélos')
    expect(data.items[0].items.map((i: any) => i.content)).toEqual(['VTC', 'VAE'])
  })

  it('opens a paragraph in the item for a continuation after a blank line', () => {
    expect(importList('- one\n\n  more').items[0].content).toBe('one<br>\nmore')
  })

  it('opens that paragraph in the sub-item it follows', () => {
    const data = importList('- a\n  - b\n\n    more')

    expect(data.items[0].content).toBe('a')
    expect(data.items[0].items[0].content).toBe('b<br>\nmore')
  })

  it('declares <br> to the sanitizer, which would strip a hard break otherwise', () => {
    expect(importList('- Déjeuner :  \n  80 €').items[0].content).toContain('<br>')
    expect(List.sanitize.items).toHaveProperty('br', true)
  })

  it('leaves a link at the start of an item alone', () => {
    const data = importList('- [x](#anchor) and more')

    expect(data.style).toBe('unordered')
    expect(data.items[0].content).toBe('<a href="#anchor">x</a> and more')
  })
})

describe('List.conversionConfig', () => {
  it('uses the list item sanitizer and keeps the configured numbered style', () => {
    const conversion = List.conversionConfig

    expect(conversion.sanitizeField).toBe('items')
    expect(conversion.import('Numbered', { defaultStyle: 'ordered' })).toEqual({
      style: 'ordered',
      meta: {},
      items: [{ content: 'Numbered', meta: {}, items: [] }],
    })
  })

  it('keeps the default conversion for content without explicit breaks', () => {
    const data = List.conversionConfig.import(
      '<b>Bold</b> and <a href="#link">link</a>',
      {},
    )

    expect(data).toEqual({
      style: 'unordered',
      meta: {},
      items: [{
        content: '<b>Bold</b> and <a href="#link">link</a>',
        meta: {},
        items: [],
      }],
    })
  })

  it('splits explicit breaks, preserves inline formatting, and drops empty lines', () => {
    const data = List.conversionConfig.import(
      '<b>Bold</b><br><a href="#link">link</a><br>   <br><br><i>Tail</i>',
      { defaultStyle: 'ordered' },
    )

    expect(data.style).toBe('ordered')
    expect(data.items).toEqual([
      { content: '<b>Bold</b>', meta: {}, items: [] },
      { content: '<a href="#link">link</a>', meta: {}, items: [] },
      { content: '<i>Tail</i>', meta: {}, items: [] },
    ])
  })

  it('keeps inline wrappers on both sides of a break', () => {
    const data = List.conversionConfig.import('<strong>Before<br>after</strong>', {})

    expect(data.items.map((entry) => entry.content)).toEqual([
      '<strong>Before</strong>',
      '<strong>after</strong>',
    ])
  })

  it('falls back to the default conversion when every explicit line is empty', () => {
    const data = List.conversionConfig.import('<br><br>', {})

    expect(data).toEqual({
      style: 'unordered',
      meta: {},
      items: [{ content: '<br><br>', meta: {}, items: [] }],
    })
  })
})

describe('List.exportToMarkdown', () => {
  beforeEach(() => {
    vi.spyOn(MarkdownUtils, 'formatMarkdownWithPrettier').mockImplementation(
      async (markdown) => markdown,
    )
  })

  it('writes a checklist back as task list markers', async () => {
    const markdown = await List.exportToMarkdown({
      style: 'checklist',
      meta: {},
      items: [
        { content: 'todo', meta: { checked: false }, items: [] },
        { content: 'done', meta: { checked: true }, items: [] },
      ],
    })

    expect(markdown.trim()).toBe(['- [ ] todo', '- [x] done'].join('\n'))
  })

  it('keeps unordered and ordered markers', async () => {
    const unordered = await List.exportToMarkdown({
      style: 'unordered',
      meta: {},
      items: [{ content: 'one', meta: {}, items: [] }],
    })
    const ordered = await List.exportToMarkdown({
      style: 'ordered',
      meta: {},
      items: [{ content: 'one', meta: {}, items: [] }],
    })

    expect(unordered.trim()).toBe('- one')
    expect(ordered.trim()).toBe('1. one')
  })

  it('writes legacy string items', async () => {
    const markdown = await List.exportToMarkdown({ style: 'unordered', meta: {}, items: ['one', 'two'] })

    expect(markdown.trim()).toBe('- one\n- two')
  })

  it('writes an item without content as an empty item', async () => {
    const markdown = await List.exportToMarkdown({
      style: 'unordered',
      meta: {},
      items: [{ meta: {}, items: [] }, { content: 'two', meta: {}, items: [] }],
    })

    expect(markdown.trim().split('\n').map((line) => line.trimEnd())).toEqual(['- <!-- -->', '- two'])
  })

  it('round trips an empty parent and its unselected children through the real Markdown formatter', async () => {
    const { format } = await import('prettier')
    vi.spyOn(MarkdownUtils, 'formatMarkdownWithPrettier').mockImplementation(markdown => format(markdown, { parser: 'markdown' }))
    const items = [{ content: '', meta: {}, items: [{ content: 'Child', meta: {}, items: [] }] }, { content: 'Other', meta: {}, items: [] }]
    const markdown = await List.exportToMarkdown({ style: 'unordered', items })
    expect(importList(markdown).items).toEqual(items)
  })

  it('indents a hard break under the text of an ordered item', async () => {
    const markdown = await List.exportToMarkdown({
      style: 'ordered',
      meta: {},
      items: [{ content: 'Déjeuner :<br>80 €', meta: {}, items: [] }],
    })

    expect(markdown.trim()).toBe('1. Déjeuner :  \n   80 €')
  })

  it('keeps nested items indented under their parent', async () => {
    const markdown = await List.exportToMarkdown({
      style: 'unordered',
      meta: {},
      items: [
        {
          content: 'Parent',
          meta: {},
          items: [
            {
              content: 'Child',
              meta: {},
              items: [{ content: 'Grandchild', meta: {}, items: [] }],
            },
          ],
        },
        { content: 'Sibling', meta: {}, items: [] },
      ],
    })

    expect(markdown.trim()).toBe(
      ['- Parent', '  - Child', '    - Grandchild', '- Sibling'].join('\n'),
    )
  })
})

/**
 * A rendered list in the document, and its saved items. Mounted as
 * blocks.update() does it: render() only, rendered() never called.
 */
async function mountList(style: 'ordered' | 'unordered' | 'checklist', items: any[]) {
  const holder = document.createElement('div')
  document.body.replaceChildren(holder)
  const list = new List({ data: { style, meta: {}, items }, config: {}, api: {} as any, readOnly: false, block: { holder, name: 'list' } as any })
  holder.append(list.render())
  await Promise.resolve()
  const field = (text: string) =>
    Array.from(holder.querySelectorAll<HTMLElement>('.cdx-list__item-content')).find((element) => element.textContent === text)!
  const outline = (entries: any[] = list.save().items, depth = 0): string[] =>
    entries.flatMap((item) => [`${'  '.repeat(depth)}${item.content}`, ...outline(item.items, depth + 1)])

  return { holder, list, field, outline }
}

function caret(node: Node, offset: number): void {
  const range = document.createRange()
  range.setStart(node, offset)
  window.getSelection()!.removeAllRanges()
  window.getSelection()!.addRange(range)
}

const item = (content: string, items: any[] = []) => ({ content, meta: {}, items })

describe('List.pasteItems', () => {
  it('replaces an empty item with the pasted ones, levels kept, the caret after the last', async () => {
    const { list, holder, outline } = await mountList('unordered', [item('Extras', [item('Price')]), item('Luggage'), item('')])
    caret(holder.querySelectorAll('.cdx-list__item-content')[3]!, 0)

    list.pasteItems({ items: [{ content: 'Option A', depth: 0 }, { content: 'Detail', depth: 1 }, { content: 'Option B', depth: 0 }] })

    expect(outline()).toEqual(['Extras', '  Price', 'Luggage', 'Option A', '  Detail', 'Option B'])
    const selection = window.getSelection()!
    expect(selection.anchorNode?.textContent).toBe('Option B')
    expect(selection.anchorOffset).toBe('Option B'.length)
  })

  it('splits the item at the caret like pasted paragraphs, the caret before the moved text', async () => {
    const { list, field, outline } = await mountList('unordered', [item('Hello<b>world</b>')])
    caret(field('Helloworld').firstChild!, 5)

    list.pasteItems({ items: [{ content: ' one', depth: 0 }, { content: 'two ', depth: 0 }] })

    expect(outline()).toEqual(['Hello one', 'two <b>world</b>'])
    expect(window.getSelection()!.anchorNode?.textContent).toBe('two ')
    expect(window.getSelection()!.anchorOffset).toBe(4)
  })

  it('keeps the children of the caret item after the pasted text', async () => {
    const { list, field, outline } = await mountList('unordered', [item('Parent', [item('Child')])])
    caret(field('Parent').firstChild!, 6)

    list.pasteItems({ items: [{ content: ' end', depth: 0 }, { content: 'Next', depth: 0 }] })

    expect(outline()).toEqual(['Parent end', 'Next', '  Child'])
  })

  it('reads depths relative to the first item, one level deeper at most, under the caret item', async () => {
    const { list, field, outline } = await mountList('unordered', [item('Root', [item('')])])
    caret(field(''), 0)

    list.pasteItems({ items: [2, 4, 1, 2].map((depth, index) => ({ content: `p${index}`, depth })) })

    expect(outline()).toEqual(['Root', '  p0', '    p1', '  p2', '    p3'])
  })

  it.each([
    ['a level skipped', [1, 3, 2], ['p0', '  p1', '  p2']],
    ['a first item deeper than the next ones', [3, 1, 2], ['p0', 'p1', '  p2']],
    ['a first item deeper than every other', [2, 0, 0], ['p0', 'p1', 'p2']],
  ])('flattens %s into levels one deeper than their parent at most', async (_label, depths, expected) => {
    const { list, field, outline } = await mountList('unordered', [item('')])
    caret(field(''), 0)

    list.pasteItems({ items: depths.map((depth, index) => ({ content: `p${index}`, depth })) })

    expect(outline()).toEqual(expected)
  })

  it('pastes unchecked items into a checklist and keeps the state of the caret item', async () => {
    const { list, field } = await mountList('checklist', [{ content: 'Done', meta: { checked: true }, items: [] }])
    caret(field('Done').firstChild!, 4)

    list.pasteItems({ items: [{ content: '!', depth: 0 }, { content: 'Todo', depth: 0 }] })

    expect(list.save().items.map((entry: any) => [entry.content, entry.meta.checked])).toEqual([['Done!', true], ['Todo', false]])
  })
})

describe('List.pasteItems guards', () => {
  it('does nothing without a caret in the list or without items', async () => {
    const { list, field, outline } = await mountList('unordered', [item('One')])
    window.getSelection()!.removeAllRanges()
    list.pasteItems({ items: [{ content: 'X', depth: 0 }] })
    caret(field('One').firstChild!, 3)
    list.pasteItems({ items: [] })

    expect(outline()).toEqual(['One'])
  })

  it('replaces the selected text of the item', async () => {
    const { list, field, outline } = await mountList('unordered', [item('Hello big world')])
    const text = field('Hello big world').firstChild!
    const range = document.createRange()
    range.setStart(text, 5)
    range.setEnd(text, 9)
    window.getSelection()!.removeAllRanges()
    window.getSelection()!.addRange(range)

    list.pasteItems({ items: [{ content: ' A', depth: 0 }, { content: 'B', depth: 0 }] })

    expect(outline()).toEqual(['Hello A', 'B world'])
  })
})

describe('List Delete at the end of an item', () => {
  function pressDelete(target: Element): KeyboardEvent {
    const event = new KeyboardEvent('keydown', { key: 'Delete', bubbles: true, cancelable: true })
    target.dispatchEvent(event)
    return event
  }

  it('brings the next item up, its children kept at their level', async () => {
    const { field, outline } = await mountList('unordered', [item('Single room'), item('<b>210</b> per night', [item('Child')]), item('Luggage')])
    const target = field('Single room')
    caret(target.firstChild!, 'Single room'.length)

    expect(pressDelete(target).defaultPrevented).toBe(true)
    expect(outline()).toEqual(['Single room<b>210</b> per night', '  Child', 'Luggage'])
    expect(window.getSelection()!.anchorNode?.textContent).toBe('Single room')
  })

  it('still brings the next item up once the list style renders a new list element', async () => {
    const { list, field, outline } = await mountList('unordered', [item('One'), item('Two')])
    ;(list as unknown as { listStyle: string }).listStyle = 'ordered'
    caret(field('One').firstChild!, 3)

    expect(pressDelete(field('One')).defaultPrevented).toBe(true)
    expect(outline()).toEqual(['OneTwo'])
  })

  it('brings a first child up into its parent', async () => {
    const children = [item('Child', [item('First grandchild'), item('Second grandchild')])]
    const { field, outline } = await mountList('unordered', [item('Parent', children)])
    caret(field('Parent').firstChild!, 6)

    pressDelete(field('Parent'))

    expect(outline()).toEqual(['ParentChild', '  First grandchild', '  Second grandchild'])
  })

  it('leaves Delete before a line break inside an item to the browser', async () => {
    const { field, outline } = await mountList('unordered', [item('First<br><br>'), item('Second')])
    const first = field('First')
    caret(first.firstChild!, 5)

    expect(pressDelete(first).defaultPrevented).toBe(false)
    expect(outline()).toEqual(['First<br><br>', 'Second'])
  })

  it('merges at the visible end and keeps trailing spaces at the join', async () => {
    const { field, outline } = await mountList('unordered', [item('One '), item('Two')])
    const first = field('One ')
    caret(first.firstChild!, 3)

    expect(pressDelete(first).defaultPrevented).toBe(true)
    expect(outline()).toEqual(['One Two'])
  })

  it('leaves Delete inside the text, and at the end of the last item, to the editor', async () => {
    const { field, outline } = await mountList('unordered', [item('One'), item('Two')])
    caret(field('One').firstChild!, 1)
    expect(pressDelete(field('One')).defaultPrevented).toBe(false)
    caret(field('Two').firstChild!, 3)
    expect(pressDelete(field('Two')).defaultPrevented).toBe(false)
    expect(outline()).toEqual(['One', 'Two'])
  })

  it.each([
    ['with Shift', { shiftKey: true }],
    ['with Ctrl', { ctrlKey: true }],
  ])('leaves Delete %s to the editor', async (_name, init) => {
    const { field, outline } = await mountList('unordered', [item('One'), item('Two')])
    caret(field('One').firstChild!, 3)
    const event = new KeyboardEvent('keydown', { key: 'Delete', bubbles: true, cancelable: true, ...init })
    field('One').dispatchEvent(event)

    expect(outline()).toEqual(['One', 'Two'])
  })

  it('leaves a Delete already handled by another listener alone', async () => {
    const { field, outline } = await mountList('unordered', [item('One'), item('Two')])
    caret(field('One').firstChild!, 3)
    const earlier = (e: Event) => e.preventDefault()
    document.addEventListener('keydown', earlier, true)
    field('One').dispatchEvent(new KeyboardEvent('keydown', { key: 'Delete', bubbles: true, cancelable: true }))
    document.removeEventListener('keydown', earlier, true)

    expect(outline()).toEqual(['One', 'Two'])
  })

  it('leaves other keys alone', async () => {
    const { field, outline } = await mountList('unordered', [item('One'), item('Two')])
    caret(field('One').firstChild!, 3)
    const event = new KeyboardEvent('keydown', { key: 'Backspace', bubbles: true, cancelable: true })
    field('One').dispatchEvent(event)

    expect(event.defaultPrevented).toBe(false)
    expect(outline()).toEqual(['One', 'Two'])
  })
})

describe('List top-level item to paragraph', () => {
  type ConversionSetup = {
    list: List
    holder: HTMLElement
    field: (text: string) => HTMLElement
    blocks: {
      getBlockIndex: ReturnType<typeof vi.fn>
      insert: ReturnType<typeof vi.fn>
      update: ReturnType<typeof vi.fn>
    }
    caret: ReturnType<typeof vi.fn>
  }

  async function mountConvertibleList(
    style: 'ordered' | 'unordered' | 'checklist',
    items: any[],
    tunes: Record<string, unknown> = {},
    readOnly = false,
  ): Promise<ConversionSetup> {
    const holder = document.createElement('div')
    document.body.replaceChildren(holder)
    const data = { style, meta: style === 'ordered' ? { start: 4, counterType: 'numeric' } : {}, items }
    const blocks = {
      getBlockIndex: vi.fn(() => 2),
      insert: vi.fn((type: string, blockData: any) => {
        const blockHolder = document.createElement('div')
        if (type === 'paragraph') {
          const paragraph = document.createElement('div')
          paragraph.className = 'ce-paragraph'
          paragraph.innerHTML = blockData.text
          blockHolder.append(paragraph)
        }
        return { id: `${type}-id`, holder: blockHolder }
      }),
      update: vi.fn(async (_id: string, _data: unknown, blockTunes: unknown) => ({
        id: 'list-id',
        holder,
        tunes: blockTunes,
      })),
    }
    const caret = vi.fn()
    const api = {
      blocks,
      caret: { setToBlock: caret },
      i18n: { t: (label: string) => label },
      readOnly: { isEnabled: readOnly },
    } as any
    const block = {
      holder,
      id: 'list-id',
      name: 'list',
      save: vi.fn(async () => ({ data, tunes })),
    }
    const list = new List({ data, config: {}, api, readOnly, block } as any)
    holder.append(list.render())
    await Promise.resolve()

    const field = (text: string) =>
      Array.from(holder.querySelectorAll<HTMLElement>('.cdx-list__item-content')).find(
        element => element.textContent === text,
      )!

    return { list, holder, field, blocks, caret }
  }

  const flush = () => new Promise(resolve => setTimeout(resolve, 0))

  it('splits around the focused top-level item and carries its inline content, order, and tunes', async () => {
    const { holder, field, blocks, caret: setToBlock } = await mountConvertibleList(
      'ordered',
      [
        item('Before'),
        item('Middle <a href="#anchor">link</a>', [item('Child one'), item('Child two')]),
        item('After'),
      ],
      { anchor: 'keep-me', textAlign: 'right' },
    )
    const target = field('Middle link')
    caret(target.firstChild!, 7)

    const event = new KeyboardEvent('keydown', {
      key: 'Tab',
      shiftKey: true,
      bubbles: true,
      cancelable: true,
    })
    const outerKeydown = vi.fn()
    holder.parentElement!.addEventListener('keydown', outerKeydown, { once: true })
    target.dispatchEvent(event)
    await flush()
    holder.parentElement!.removeEventListener('keydown', outerKeydown)

    expect(event.defaultPrevented).toBe(true)
    expect(outerKeydown).not.toHaveBeenCalled()
    expect(blocks.getBlockIndex).toHaveBeenCalledWith('list-id')
    expect(blocks.insert).toHaveBeenNthCalledWith(
      1,
      'list',
      expect.objectContaining({ items: [item('Before')] }),
      undefined,
      2,
      false,
      true,
      'list-id',
    )
    expect(blocks.insert).toHaveBeenNthCalledWith(
      2,
      'paragraph',
      { text: 'Middle <a href="#anchor">link</a>' },
      undefined,
      3,
      false,
      false,
      undefined,
    )
    expect(blocks.insert).toHaveBeenNthCalledWith(
      3,
      'list',
      expect.objectContaining({
        meta: { start: 1, counterType: 'numeric' },
        items: [item('Child one'), item('Child two'), item('After')],
      }),
      undefined,
      4,
      false,
      false,
      undefined,
    )
    expect(blocks.update).toHaveBeenCalledExactlyOnceWith(
      'list-id',
      undefined,
      { anchor: 'keep-me', textAlign: 'right' },
    )
    expect(setToBlock).toHaveBeenCalledWith('paragraph-id', 'start')

    const { holder: paragraphHolder } = blocks.insert.mock.results[1]!.value as { holder: HTMLElement }
    const paragraph = paragraphHolder.querySelector('.ce-paragraph')!
    expect(paragraph.innerHTML).toBe('Middle <a href="#anchor">link</a>')
    expect(paragraph.contains(window.getSelection()!.anchorNode)).toBe(true)
    expect(window.getSelection()!.anchorNode?.textContent).toBe('Middle ')
    expect(window.getSelection()!.anchorOffset).toBe(7)
  })

  it('offers the conversion for the focused item after block settings clears the selection', async () => {
    const { list, field, blocks } = await mountConvertibleList(
      'unordered',
      [item('Current')],
    )
    expect(list.renderSettings()).not.toContainEqual(expect.objectContaining({ label: 'Turn this item into a paragraph' }))
    field('Current').focus()
    window.getSelection()!.removeAllRanges()

    const action = list.renderSettings().find(setting => 'label' in setting && setting.label === 'Turn this item into a paragraph')
    if (!action || !('onActivate' in action) || !action.onActivate) throw new Error('Missing list item action')
    expect(action.closeOnActivate).toBe(true)
    action.onActivate(action)
    await flush()

    expect(blocks.insert).toHaveBeenCalledExactlyOnceWith('paragraph', { text: 'Current' }, undefined, 2, false, true, 'list-id')
    expect(blocks.update).not.toHaveBeenCalled()
    const selection = window.getSelection()!
    expect(selection.anchorNode?.textContent).toBe('Current')
    expect(selection.anchorOffset).toBe('Current'.length)
  })

  it('does not convert an item while its text is selected', async () => {
    const { field, blocks } = await mountConvertibleList('unordered', [item('Current')])
    const target = field('Current')
    const range = document.createRange()
    range.selectNodeContents(target)
    const selection = window.getSelection()!
    selection.removeAllRanges()
    selection.addRange(range)

    target.dispatchEvent(new KeyboardEvent('keydown', { key: 'Tab', shiftKey: true, bubbles: true }))
    await flush()

    expect(blocks.insert).not.toHaveBeenCalled()
  })

  it('abandons the conversion when the list is replaced during the save', async () => {
    const { holder, field, blocks } = await mountConvertibleList('unordered', [item('Current')])
    const target = field('Current')
    caret(target.firstChild!, 3)

    target.dispatchEvent(new KeyboardEvent('keydown', { key: 'Tab', shiftKey: true, bubbles: true }))
    holder.remove()
    await flush()

    expect(blocks.insert).not.toHaveBeenCalled()
  })

  it('leaves nested Shift+Tab to the list tool, which outdents it', async () => {
    const { list, field } = await mountConvertibleList(
      'unordered',
      [item('Parent', [item('Child')]), item('Sibling')],
    )
    const target = field('Child')
    caret(target.firstChild!, 5)

    const event = new KeyboardEvent('keydown', {
      key: 'Tab',
      shiftKey: true,
      bubbles: true,
      cancelable: true,
    })
    target.dispatchEvent(event)
    await flush()

    expect(event.defaultPrevented).toBe(true)
    expect(list.save().items.map((entry: any) => entry.content)).toEqual(['Parent', 'Child', 'Sibling'])
  })
})
