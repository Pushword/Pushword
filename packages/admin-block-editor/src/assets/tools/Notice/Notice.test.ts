import { describe, it, expect } from 'vitest'
import { API } from '@editorjs/editorjs'
import Notice, { NoticeData } from './Notice'

function importNotice(markdown: string): NoticeData {
  let captured: NoticeData | null = null
  const editor = {
    blocks: {
      insert: () => ({ id: 'block-id' }),
      update: (_id: string, data: NoticeData) => {
        captured = data
      },
    },
  } as unknown as API

  Notice.importFromMarkdown(editor, markdown)

  if (captured === null) {
    throw new Error('notice block was never updated')
  }

  return captured
}

describe('Notice.isItMarkdownExported', () => {
  it('claims a marker line, whatever its case', () => {
    expect(Notice.isItMarkdownExported('> [!warning] Version')).toBe(true)
    expect(Notice.isItMarkdownExported('> [!WARNING]')).toBe(true)
    expect(Notice.isItMarkdownExported('> [!sponsored] Ad')).toBe(true)
  })

  it('leaves an ordinary quote to the Quote tool', () => {
    expect(Notice.isItMarkdownExported('> Just a quote')).toBe(false)
    expect(Notice.isItMarkdownExported('> \\[!NOTE] escaped')).toBe(false)
  })

  it('does not read a quoted linked image as a marker', () => {
    expect(Notice.isItMarkdownExported('> [![alt](img.jpg)](/page)')).toBe(false)
  })
})

describe('Notice block UI', () => {
  const mount = (data: NoticeData, readOnly = false): { tool: Notice; wrapper: HTMLElement } => {
    const tool = new Notice({
      data,
      api: { i18n: { t: (key: string) => key } },
      readOnly,
    } as never)

    return { tool, wrapper: tool.render() }
  }

  it('renders the stored notice and saves it back', () => {
    const { tool, wrapper } = mount({
      level: 'warning',
      title: 'Version',
      text: 'Last <b>bit</b>.',
    })

    expect(wrapper.classList.contains('cdx-notice--warning')).toBe(true)
    expect(wrapper.querySelector<HTMLInputElement>('.cdx-notice__level')?.value).toBe(
      'warning',
    )
    expect(wrapper.querySelector<HTMLTextAreaElement>('.cdx-notice__title')?.value).toBe(
      'Version',
    )
    expect(wrapper.querySelector('.cdx-notice__title-field')?.getAttribute('data-title')).toBe('Version')
    expect(tool.save()).toEqual({
      level: 'warning',
      title: 'Version',
      text: 'Last <b>bit</b>.',
    })
  })

  it('leaves an optional title empty and prompts for it', () => {
    const { tool, wrapper } = mount({})
    const title = wrapper.querySelector<HTMLTextAreaElement>('.cdx-notice__title')!

    expect(title.value).toBe('')
    expect(title.placeholder).toBe('Title')
    expect(title.getAttribute('aria-label')).toBe('Title')
    expect(tool.save().title).toBe('')
  })

  it('keeps pasted lines in the title on one Markdown marker line', () => {
    const { tool, wrapper } = mount({ level: 'faq', title: 'What should I bring?', text: 'Warm clothes.' })
    const title = wrapper.querySelector<HTMLTextAreaElement>('.cdx-notice__title')!
    title.value = 'What should I bring\nto my first\nouting?'
    title.setSelectionRange(21, 21)
    title.dispatchEvent(new Event('input'))

    expect(title.value).toBe('What should I bring to my first outing?')
    expect(title.selectionStart).toBe(21)
    expect(title.parentElement?.getAttribute('data-title')).toBe(title.value)
    expect(Notice.exportToMarkdown(tool.save())).toBe('> [!faq] What should I bring to my first outing?\n> Warm clothes.')
  })

  it('keeps the title on the marker line when Enter is pressed', () => {
    const { wrapper } = mount({})
    const title = wrapper.querySelector<HTMLTextAreaElement>('.cdx-notice__title')!
    const edit = new InputEvent('beforeinput', { inputType: 'insertText', cancelable: true })
    const enter = new InputEvent('beforeinput', { inputType: 'insertLineBreak', cancelable: true })

    expect(title.dispatchEvent(edit)).toBe(true)
    expect(title.dispatchEvent(enter)).toBe(false)
  })

  it('lets the title field handle Delete while its text is selected', () => {
    const { wrapper } = mount({ title: 'What should I bring?' })
    const title = wrapper.querySelector<HTMLTextAreaElement>('.cdx-notice__title')!
    const keys: string[] = []
    wrapper.addEventListener('keydown', (event) => keys.push(event.key))

    title.select()
    title.dispatchEvent(new KeyboardEvent('keydown', { key: 'Delete', bubbles: true }))
    title.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }))
    title.setSelectionRange(0, 0)
    title.dispatchEvent(new KeyboardEvent('keydown', { key: 'Delete', bubbles: true }))

    expect(keys).toEqual(['ArrowRight', 'Delete'])
  })

  it('shows stored text as a single title in read-only mode', () => {
    const { tool, wrapper } = mount({ title: 'First\r\nsecond\rthird\nfourth' }, true)
    const title = wrapper.querySelector<HTMLTextAreaElement>('.cdx-notice__title')!
    const level = wrapper.querySelector<HTMLInputElement>('.cdx-notice__level')!

    expect(title.value).toBe('First second third fourth')
    expect(title.readOnly).toBe(true)
    expect(level.readOnly).toBe(true)
    expect(tool.save().title).toBe(title.value)
  })

  it('follows the level typed in, sanitised, on the wrapper and in the data', () => {
    const { tool, wrapper } = mount({ level: 'note', title: '', text: '' })
    const level = wrapper.querySelector<HTMLInputElement>('.cdx-notice__level')!

    level.value = 'Spon sored!'
    level.dispatchEvent(new Event('input'))

    expect(tool.save().level).toBe('sponsored')
    expect(wrapper.classList.contains('cdx-notice--sponsored')).toBe(true)
    expect(wrapper.classList.contains('cdx-notice--note')).toBe(false)
  })

  it('offers the known levels as suggestions without locking them in', () => {
    const { wrapper } = mount({ level: 'note', title: '', text: '' })
    const level = wrapper.querySelector<HTMLInputElement>('.cdx-notice__level')!

    expect(level.getAttribute('list')).toBe('cdx-notice-levels')
    expect(level.getAttribute('aria-label')).toBe('Level')
    const options = [...document.querySelectorAll('#cdx-notice-levels option')].map(
      (option) => option.getAttribute('value'),
    )
    expect(options).toEqual(['note', 'tip', 'important', 'warning', 'caution'])
  })
})

describe('Notice markdown round-trip', () => {
  it('imports level, title and body', () => {
    const data = importNotice('> [!WARNING] Version\n>\n> Last updated: **August 2026**.')

    expect(data.level).toBe('warning')
    expect(data.title).toBe('Version')
    expect(data.text).toBe('<br>Last updated: <b>August 2026</b>.')
  })

  it('exports back what it imported', () => {
    const markdown = '> [!warning] Version\n>\n> Last updated: **August 2026**.'

    expect(Notice.exportToMarkdown(importNotice(markdown))).toBe(markdown)
  })

  it('keeps a title-less marker title-less', () => {
    const markdown = '> [!note]\n> Just a remark.'

    expect(importNotice(markdown).title).toBe('')
    expect(Notice.exportToMarkdown(importNotice(markdown))).toBe(markdown)
  })

  it('keeps a label it does not know', () => {
    expect(importNotice('> [!sponsored] Ad\n> Paid.').level).toBe('sponsored')
  })

  it('carries the tunes of an attribute line', () => {
    const markdown = '{#disclosure}\n> [!note] Titled\n> body'

    expect(
      Notice.exportToMarkdown(importNotice(markdown), { anchor: 'disclosure' }),
    ).toBe(markdown)
  })

  it('round-trips a body of several paragraphs', () => {
    const markdown = '> [!tip] Shortcuts\n>\n> One.\n>\n> Two.'

    expect(Notice.exportToMarkdown(importNotice(markdown))).toBe(markdown)
  })

  it('round-trips bold, italic, a link and code in the body', () => {
    const markdown = '> [!note] Title\n> **bold**, _italic_, [a link](/page) and `code`'

    expect(Notice.exportToMarkdown(importNotice(markdown))).toBe(markdown)
  })

  it('defaults a level-less block to note', () => {
    expect(Notice.exportToMarkdown({ text: 'body' })).toBe('> [!note]\n> body')
  })
})
