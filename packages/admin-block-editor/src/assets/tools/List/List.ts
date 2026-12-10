import { IconText } from '@codexteam/icons'
import { type API, type BlockToolData, type OutputBlockData } from '@editorjs/editorjs'
import { type BlockTuneData } from '@editorjs/editorjs/types/block-tunes/block-tune-data'
import ListTool, { type ListParams } from '@editorjs/list'
import { MarkdownUtils } from '../utils/MarkdownUtils'
import Raw from '../Raw/Raw'

export type ListStyle = 'ordered' | 'unordered' | 'checklist'

export interface ListData extends BlockToolData {
  style?: ListStyle
  meta?: Record<string, unknown>
  items?: any[]
}

/** An item handed to pasteItems(): sanitized HTML, and its depth in the source. */
export interface PastedItem {
  content: string
  depth: number
}

interface FlatItem {
  content: string
  meta: Record<string, unknown>
  depth: number
}

/** The part of @editorjs/list's tabulator used here; the package types it private. */
interface Tabulator {
  data: Required<ListData>
  listWrapper: HTMLElement
  render(): HTMLElement
  save(): Required<ListData>
}

/** Two trailing spaces or a backslash: the line ends with a hard break. */
const HARD_BREAK_END = /(?: {2,}|\\)$/
const ITEM = '.cdx-list__item'
const ITEM_CONTENT = '.cdx-list__item-content'
// A bare empty marker lets Markdown formatters fold its children into its text.
const EMPTY_ITEM = '<!-- -->'

function html(fragment: DocumentFragment): string {
  // A lone <br> is the browser's filler for an emptied field, not content.
  if (!fragment.textContent?.trim() && !fragment.querySelector(':not(br)')) return ''
  const container = document.createElement('div')
  container.append(fragment)
  return container.innerHTML
}

function textLength(content: string): number {
  const template = document.createElement('template')
  template.innerHTML = content
  return template.content.textContent?.length ?? 0
}

function placeCaret(field: HTMLElement, offset: number): void {
  field.focus()
  const range = document.createRange()
  range.setStart(field, 0)
  const walker = document.createTreeWalker(field, NodeFilter.SHOW_TEXT)
  let left = offset
  while (walker.nextNode()) {
    const text = walker.currentNode as Text
    if (left <= text.length) {
      range.setStart(text, left)
      break
    }
    left -= text.length
    range.setStartAfter(text)
  }
  range.collapse(true)
  const selection = window.getSelection()!
  selection.removeAllRanges()
  selection.addRange(range)
}

export default class List extends ListTool {
  constructor(private readonly options: ListParams) {
    super(options)
  }

  private get tabulator(): Tabulator {
    return (this as unknown as { list: Tabulator }).list
  }

  render(): HTMLElement {
    // update() replaces the block without a rendered() hook. During render(),
    // Editor.js is still composing the holder that will receive the key.
    queueMicrotask(() => this.options.block.holder?.addEventListener('keydown', this.handleShiftTab, true))
    return super.render()
  }

  private readonly handleShiftTab = (event: KeyboardEvent): void => {
    if (event.key !== 'Tab' || !event.shiftKey || event.isComposing || this.options.api.readOnly.isEnabled) return
    const selection = window.getSelection()
    if (!selection?.isCollapsed) return
    const current = this.rootItemAtCaret()
    if (!current) return

    event.preventDefault()
    event.stopPropagation()
    void this.turnIntoParagraph(current.item, current.offset)
  }

  renderSettings(): ReturnType<ListTool['renderSettings']> {
    const settings = super.renderSettings()
    // Editor.js clears the selection when it opens Block Settings. The field
    // still has focus while the menu is being built.
    const current = this.rootItemAtCaret(true)
    if (current) {
      settings.push({
        label: this.options.api.i18n.t('Turn this item into a paragraph'),
        icon: IconText,
        closeOnActivate: true,
        onActivate: () => { void this.turnIntoParagraph(current.item, current.offset) },
      })
    }
    return settings
  }

  private rootItemAtCaret(allowFocusedField = false): { item: Element; offset: number } | null {
    const selection = window.getSelection()
    const range = selection?.rangeCount ? selection.getRangeAt(0) : null
    const node = range?.startContainer ?? (allowFocusedField ? document.activeElement : null)
    const element = node instanceof Element ? node : node?.parentElement
    const field = element?.closest(ITEM_CONTENT)
    const item = field?.closest(ITEM)
    if (!field || item?.parentElement !== this.tabulator.listWrapper) return null
    if (!range) return { item, offset: field.textContent?.length ?? 0 }

    const before = range.cloneRange()
    before.selectNodeContents(field)
    before.setEnd(range.startContainer, range.startOffset)
    return { item, offset: before.toString().length }
  }

  private async turnIntoParagraph(item: Element, offset: number): Promise<void> {
    const { api, block } = this.options
    const itemIndex = Array.from(this.tabulator.listWrapper.querySelectorAll(`:scope > ${ITEM}`)).indexOf(item)
    const saved = await block.save()
    if (!saved || !item.isConnected || itemIndex < 0) return
    const data = saved.data as Required<ListData>
    const { content, items: children } = data.items[itemIndex]
    const before = data.items.slice(0, itemIndex)
    const after = [...children, ...data.items.slice(itemIndex + 1)]
    const replacement: OutputBlockData[] = []
    if (before.length) replacement.push({ type: block.name, data: { ...data, items: before } })
    const paragraphIndex = replacement.length
    replacement.push({ type: 'paragraph', data: { text: content } })
    // A paragraph cannot carry a sublist. Its children lead the following list.
    if (after.length) {
      const meta = data.style === 'ordered' ? { ...data.meta, start: 1 } : data.meta
      replacement.push({ type: block.name, data: { ...data, meta, items: after } })
    }

    const index = api.blocks.getBlockIndex(block.id)
    const inserted = replacement.map(({ type, data }, position) =>
      api.blocks.insert(type, data, undefined, index + position, false, position === 0, position === 0 ? block.id : undefined),
    )
    // Carry the original block's tunes (including its anchor) exactly once.
    const { tunes } = saved as typeof saved & Pick<OutputBlockData, 'tunes'>
    if (tunes && Object.keys(tunes).length) inserted[0] = await api.blocks.update(block.id, undefined, tunes)
    const paragraph = inserted[paragraphIndex]!
    api.caret.setToBlock(paragraph.id, 'start')
    placeCaret(paragraph.holder.querySelector<HTMLElement>('.ce-paragraph')!, offset)
  }

  /**
   * Insert pasted items at the caret, the way a word processor pastes
   * paragraphs: the first joins the text before the caret, the last takes the
   * text after it, so pasting into an empty item leaves no empty item behind.
   * Depths are kept relative to the first item and placed under the caret's
   * item. Called through BlockAPI.call() by the clipboard handler, which has
   * already sanitized the content.
   */
  pasteItems({ items }: { items: PastedItem[] }): void {
    const selection = window.getSelection()
    const range = selection?.rangeCount ? selection.getRangeAt(0) : null
    const container = range?.commonAncestorContainer
    const field = (container instanceof Element ? container : container?.parentElement)?.closest(ITEM_CONTENT)
    const wrapper = this.tabulator.listWrapper
    if (!range || !field || !wrapper.contains(field) || items.length === 0) return

    range.deleteContents()
    const before = document.createRange()
    before.setStart(field, 0)
    before.setEnd(range.startContainer, range.startOffset)
    const after = document.createRange()
    after.setStart(range.startContainer, range.startOffset)
    after.setEnd(field, field.childNodes.length)

    const data = this.tabulator.save()
    const flat = List.flatten(data.items, 0)
    const index = Array.from(wrapper.querySelectorAll(ITEM)).indexOf(field.closest(ITEM)!)
    const current = flat[index]!
    const pasted: FlatItem[] = List.nestable(items).map((item) => (
      { content: item.content, meta: List.newItemMeta(data.style), depth: current.depth + item.depth }
    ))
    pasted[0] = { ...current, content: html(before.cloneContents()) + pasted[0]!.content }
    const last = pasted[pasted.length - 1]!
    const caretOffset = textLength(last.content)
    last.content += html(after.cloneContents())
    flat.splice(index, 1, ...pasted)

    const target = this.renderItems(flat).querySelectorAll(ITEM)[index + pasted.length - 1]!
    placeCaret(target.querySelector<HTMLElement>(ITEM_CONTENT)!, caretOffset)
  }

  /** Render the list anew with these items in place of its own. */
  private renderItems(flat: FlatItem[]): HTMLElement {
    const wrapper = this.tabulator.listWrapper
    this.tabulator.data.items = List.nest(flat)
    const list = this.tabulator.render()
    wrapper.replaceWith(list)
    ;(this as unknown as { listElement: HTMLElement }).listElement = list
    return list
  }

  private static newItemMeta(style: ListStyle): Record<string, unknown> {
    return style === 'checklist' ? { checked: false } : {}
  }

  /**
   * Depths a list can hold: each item one level under the nearest item
   * above it that was shallower, at the top when there is none. Items
   * without their parent keep their siblings and their own children.
   */
  private static nestable<T extends { depth: number }>(items: T[]): T[] {
    const parents: { from: number; to: number }[] = []
    return items.map((item) => {
      while (parents.length > 0 && parents[parents.length - 1]!.from >= item.depth) parents.pop()
      const depth = parents.length > 0 ? parents[parents.length - 1]!.to + 1 : 0
      parents.push({ from: item.depth, to: depth })
      return { ...item, depth }
    })
  }

  private static flatten(items: any[], depth: number): FlatItem[] {
    return items.flatMap((item) => [
      { content: item.content ?? '', meta: item.meta ?? {}, depth },
      ...List.flatten(item.items ?? [], depth + 1),
    ])
  }

  private static nest(flat: FlatItem[]): any[] {
    const root: any[] = []
    const levels = [root]
    for (const { content, meta, depth } of flat) {
      const item = { content, meta, items: [] }
      levels.length = depth + 1
      levels[depth]!.push(item)
      levels.push(item.items)
    }
    return root
  }

  /**
   * @editorjs/list declares no rule of its own, so Editor.js would clean every
   * item with the inline tools' rules alone and strip the <br> of a Shift+Enter.
   */
  static get sanitize() {
    return { items: { br: true } }
  }

  static get conversionConfig() {
    const baseConversion = super.conversionConfig
    return {
      ...baseConversion,
      sanitizeField: 'items',
      import(content: string, config: Parameters<typeof baseConversion.import>[1]) {
        const data = baseConversion.import(content, config)
        const template = document.createElement('template')
        template.innerHTML = content
        const lineBreaks = template.content.querySelectorAll('br')
        if (lineBreaks.length === 0) return data

        const lines: DocumentFragment[] = []
        const previousLine = document.createRange()
        for (const lineBreak of lineBreaks) {
          // Extracting a range keeps the inline wrappers on both sides of the break.
          previousLine.setStart(template.content, 0)
          previousLine.setEndBefore(lineBreak)
          lines.push(previousLine.extractContents())
          lineBreak.remove()
        }
        lines.push(template.content)

        const items = lines
          .filter((line) => line.textContent?.trim())
          .map((line) => ({ content: html(line), meta: {}, items: [] }))
        return items.length > 0 ? { ...data, items } : data
      },
    }
  }

  static async exportToMarkdown(data: ListData, tunes?: BlockTuneData): Promise<string> {
    if (!data || !data.items) {
      return ''
    }

    const markdown = List._itemsToMarkdown(data.items, data.style ?? 'unordered', 0)
    const formattedMarkdown = await MarkdownUtils.formatMarkdownWithPrettier(markdown)
    return MarkdownUtils.addAttributes(formattedMarkdown, tunes)
  }

  private static _marker(style: ListStyle, item: any, index: number): string {
    switch (style) {
      case 'ordered':
        return `${index + 1}.`
      case 'checklist':
        return `- [${item.meta?.checked === true ? 'x' : ' '}]`
      default:
        return '-'
    }
  }

  private static _itemsToMarkdown(items: any[], style: ListStyle, indentation: number): string {
    if (!items || items.length === 0) {
      return ''
    }

    const indent = ' '.repeat(indentation)
    let markdown = ''

    items.forEach((item, index) => {
      const marker = List._marker(style, item, index)
      const content: string = typeof item === 'string' ? item : (item.content ?? '')
      // A <br> is a hard break; a newline kept from the source stays soft.
      // Either way the next line sits under the item's text.
      const text = MarkdownUtils.convertInlineHtmlToMarkdown(
        MarkdownUtils.htmlLines(content).join('  \n'),
      ) || EMPTY_ITEM
      const textIndent = indent + ' '.repeat(marker.length + 1)
      markdown += `${indent}${marker} ${text.replace(/\n/g, '\n' + textIndent)}\n`

      if (item.items && item.items.length > 0) {
        // Children align with the parent's text; checkbox markers are part of that text.
        const markerWidth = style === 'ordered' ? marker.length + 1 : 2
        markdown += List._itemsToMarkdown(item.items, style, indentation + markerWidth)
      }
    })

    return markdown
  }

  private static _style(hasCheckbox: boolean, isOrdered: boolean | null): ListStyle {
    if (hasCheckbox) {
      return 'checklist'
    }

    return isOrdered === true ? 'ordered' : 'unordered'
  }

  static importFromMarkdown(editor: API, markdown: string): void {
    const result = MarkdownUtils.parseTunesFromMarkdown(markdown)
    const tunes: BlockTuneData = result.tunes
    const markdownWithoutTunes = result.markdown

    // Split on raw newlines first: converting the whole block to HTML upfront
    // would turn every newline into <br> and collapse a "tight" list (items on
    // consecutive lines, no blank line between) into a single item. Inline
    // markdown is converted per item content below instead.
    const lines = markdownWithoutTunes.split('\n')

    const rootItems: any[] = []
    const stack: Array<{ items: any[]; depth: number }> = [
      { items: rootItems, depth: -1 },
    ]
    let currentItem: {
      content: string
      meta: Record<string, unknown>
      items: any[]
    } | null = null
    let isOrdered: boolean | null = null
    let hasCheckbox = false

    for (const [index, line] of lines.entries()) {
      const trimmedLine = line.trim()

      // Blank lines between items only make the list "loose", not a line break
      // in the item before; a continuation line after one reads it below.
      if (!trimmedLine) continue

      const orderedMatch = trimmedLine.match(/^(\d+)\.\s+(.*)/)
      const unorderedMatch = trimmedLine.match(/^[-*+]\s+(.*)/)

      // Check if this is a list item or continuation of previous content
      if (!orderedMatch && !unorderedMatch) {
        if (currentItem === null) {
          throw new Error('isItMarkdownExported not worked as expected')
        }
        // A continuation of the current item: after a blank line, a paragraph of
        // its own. The line break before it is a <br> only when hard; a soft
        // one stays a newline, shown and rendered as a space.
        const previousLine = lines[index - 1] ?? ''
        if (previousLine.trim() === '') currentItem.content += '<br>'
        const hardBreak = HARD_BREAK_END.test(previousLine)
        if (hardBreak) currentItem.content = currentItem.content.replace(/\\$/, '')
        currentItem.content +=
          (hardBreak ? '<br>' : '\n') +
          MarkdownUtils.convertInlineMarkdownToHtml(trimmedLine)
        continue
      }

      // This is a new list item
      const isCurrentOrdered = orderedMatch !== null

      // @ts-ignore
      let rawContent: string = orderedMatch ? orderedMatch[2] : unorderedMatch[1]

      // A task list marker turns the whole list into a checklist
      const checkboxMatch = rawContent.match(/^\[([ xX])\]\s+(.*)/)
      const meta: Record<string, unknown> = {}
      if (checkboxMatch && !isCurrentOrdered) {
        hasCheckbox = true
        meta['checked'] = checkboxMatch[1]!.toLowerCase() === 'x'
        rawContent = checkboxMatch[2]!
      }

      const content: string = rawContent === EMPTY_ITEM ? '' : MarkdownUtils.convertInlineMarkdownToHtml(rawContent)

      // first item permits to set isOrdered
      if (isOrdered === null) {
        isOrdered = isCurrentOrdered
      } else if (isOrdered !== isCurrentOrdered) {
        // Mixed list types - fallback to Raw because it's not supported
        return Raw.importFromMarkdown(editor, markdown)
      }

      // Calculate depth based on leading spaces
      const leadingSpaces = line.length - line.trimStart().length
      const currentDepth = Math.floor(leadingSpaces / 2)

      // Create new item
      currentItem = { content: content, meta, items: [] }

      // Find the correct parent level
      while (stack.length > 1 && stack[stack.length - 1]!.depth >= currentDepth) {
        stack.pop()
      }

      // Add item to parent's items array
      const parent = stack[stack.length - 1]
      if (!parent) {
        throw new Error('parent not found')
      }
      parent.items.push(currentItem)

      // Push this item onto the stack as potential parent
      stack.push({ items: currentItem.items, depth: currentDepth })
    }

    const block = editor.blocks.insert('list')

    editor.blocks.update(
      block.id,
      {
        style: List._style(hasCheckbox, isOrdered),
        meta: {},
        items: rootItems,
      },
      tunes,
    )
  }

  static isItMarkdownExported(markdown: string): boolean {
    return (
      markdown.trim().match(/^[-*+]\s/) !== null ||
      markdown.trim().match(/^\d+\.\s/) !== null
    )
  }
}
