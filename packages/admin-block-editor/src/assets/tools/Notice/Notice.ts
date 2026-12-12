import {
  API,
  BlockTool,
  BlockToolConstructorOptions,
  BlockToolData,
} from '@editorjs/editorjs'
import { BlockTuneData } from '@editorjs/editorjs/types/block-tunes/block-tune-data'
import { IconWarning } from '@codexteam/icons'
import './Notice.css'
import make from '../utils/make'
import { MarkdownUtils } from '../utils/MarkdownUtils'

export interface NoticeData extends BlockToolData {
  /** Lowercased label — free-form, the five below are only suggestions. */
  level?: string
  title?: string
  /** Body as HTML, lines separated by `<br>` (like Quote). */
  text?: string
}

/** Labels the front styles out of the box; any other one renders neutral. */
const KNOWN_LEVELS = ['note', 'tip', 'important', 'warning', 'caution']

const MARKER = /^>[ \t]*\[!([a-zA-Z][a-zA-Z0-9_-]*)\](?:[ \t]+(.*?))?[ \t]*$/

/**
 * A notice: the blockquote CommonMark renders through the notice component,
 * opened by a `> [!label]` marker with an optional title.
 *
 * One block, not a marker pair: every body line carries the `> ` prefix, so
 * the body cannot stay made of top-level blocks the way a Group's content does.
 */
export default class Notice implements BlockTool {
  private api: API
  private data: Required<NoticeData>
  private readOnly: boolean
  private body!: HTMLElement

  static get toolbox() {
    return { icon: IconWarning, title: 'Notice' }
  }

  static get isReadOnlySupported(): boolean {
    return true
  }

  static get enableLineBreaks(): boolean {
    return true
  }

  constructor({ data, api, readOnly }: BlockToolConstructorOptions<NoticeData>) {
    this.api = api
    this.readOnly = readOnly
    this.data = {
      level: (data?.level ?? 'note').toLowerCase(),
      title: (data?.title ?? '').replace(/\r\n?|\n/g, ' '),
      text: data?.text ?? '',
    }
  }

  render(): HTMLElement {
    const wrapper = make.element('div', ['cdx-notice', `cdx-notice--${this.data.level}`])

    const header = make.element('div', 'cdx-notice__header')
    header.append(this.levelInput(wrapper), this.titleField())
    wrapper.appendChild(header)

    this.body = make.element(
      'div',
      'cdx-notice__body',
      {
        contenteditable: this.readOnly ? 'false' : 'true',
        'data-placeholder': this.api.i18n.t('Notice'),
      },
      this.data.text,
    )
    wrapper.appendChild(this.body)

    return wrapper
  }

  /** A datalist rather than a select: the label is free-form by design. */
  private levelInput(wrapper: HTMLElement): HTMLElement {
    const listId = 'cdx-notice-levels'
    if (document.getElementById(listId) === null) {
      const datalist = make.element('datalist', null, { id: listId })
      for (const level of KNOWN_LEVELS) {
        datalist.appendChild(make.element('option', null, { value: level }))
      }
      document.body.appendChild(datalist)
    }

    const label = this.api.i18n.t('Level')
    const input = make.element('input', ['cdx-notice__input', 'cdx-notice__level'], {
      'aria-label': label,
      placeholder: label,
      value: this.data.level,
      list: listId,
      size: 12,
    }) as HTMLInputElement
    input.readOnly = this.readOnly
    if (this.readOnly) return input

    input.addEventListener('input', () => {
      const level = input.value.toLowerCase().replace(/[^a-z0-9_-]/g, '')
      wrapper.classList.remove(`cdx-notice--${this.data.level}`)
      this.data.level = level
      wrapper.classList.add(`cdx-notice--${level}`)
    })

    return input
  }

  private titleField(): HTMLElement {
    const label = this.api.i18n.t('Title')
    const field = make.element('div', 'cdx-notice__title-field', { 'data-title': this.data.title })
    const title = make.element('textarea', ['cdx-notice__input', 'cdx-notice__title'], {
      'aria-label': label,
      placeholder: label,
      rows: 1,
    }) as HTMLTextAreaElement
    title.value = this.data.title
    title.readOnly = this.readOnly
    field.append(title)
    if (this.readOnly) return field

    title.addEventListener('keydown', (event) => {
      // Editor.js treats Delete at the end of the field as block navigation.
      if (event.key === 'Delete' && title.selectionStart !== title.selectionEnd) {
        event.stopPropagation()
      }
    })
    title.addEventListener('beforeinput', (event) => {
      if (event.inputType === 'insertLineBreak') event.preventDefault()
    })
    title.addEventListener('input', () => {
      // A Markdown notice stores its title on the marker line.
      const value = title.value.replace(/\n/g, ' ')
      if (title.value !== value) {
        const caret = title.selectionStart
        title.value = value
        title.setSelectionRange(caret, caret)
      }
      this.data.title = value
      field.dataset.title = value
    })

    return field
  }

  save(): NoticeData {
    return {
      level: this.data.level || 'note',
      title: this.data.title.trim(),
      text: this.body.innerHTML,
    }
  }

  static exportToMarkdown(data: NoticeData, tunes?: BlockTuneData): string {
    const level = (data?.level || 'note').toLowerCase()
    const title = (data?.title ?? '').trim()

    const marker = `[!${level}]${'' !== title ? ' ' + title : ''}`
    const body = MarkdownUtils.htmlLines(data?.text ?? '').map((line) =>
      MarkdownUtils.convertInlineHtmlToMarkdown(line).trim(),
    )

    return MarkdownUtils.addAttributes(
      MarkdownUtils.toBlockquote([marker, ...body]),
      tunes ?? {},
    )
  }

  static importFromMarkdown(editor: API, markdown: string): void {
    const result = MarkdownUtils.parseTunesFromMarkdown(markdown)
    const lines = result.markdown.split('\n')
    const marker = MARKER.exec(lines.shift() ?? '')
    if (marker === null) return

    const data: NoticeData = {
      level: (marker[1] ?? 'note').toLowerCase(),
      title: (marker[2] ?? '').trim(),
      text: MarkdownUtils.fromBlockquote(lines)
        .map((line) => MarkdownUtils.convertInlineMarkdownToHtml(line))
        .join('<br>'),
    }

    const block = editor.blocks.insert('notice', data)
    editor.blocks.update(block.id, data, result.tunes)
  }

  static isItMarkdownExported(markdown: string): boolean {
    return MARKER.test(markdown.split('\n')[0] ?? '')
  }
}
