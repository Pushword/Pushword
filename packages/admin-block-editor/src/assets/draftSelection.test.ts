import { beforeEach, expect, it, vi } from 'vitest'
import type EditorJS from '@editorjs/editorjs'
import { preserveDraftSelection } from './draftSelection'
import { captureSelection, embeddedEditors } from './tools/utils/Undo/Selection'

const holder = document.createElement('div')
const blocks = () => [...holder.querySelectorAll<HTMLElement>('.ce-block')]
const editor = {
  blocks: {
    getBlockIndex: (id: string) => blocks().findIndex(block => block.dataset.id === id),
    getBlockByIndex: (index: number) => ({ holder: blocks()[index] }),
  },
  caret: { setToBlock: vi.fn() },
} as unknown as EditorJS

function block(id: string, html: string) {
  return `<div class="ce-block" data-id="${id}"><div class="ce-block__content">${html}</div></div>`
}

const paragraph = '<div contenteditable="true">Write <b>here</b></div>'
const control = '<input value="Original">'
const unchanged = () => (offset: number) => offset

beforeEach(() => {
  document.body.replaceChildren(holder)
  holder.innerHTML = block('a', paragraph) + block('b', control)
  vi.clearAllMocks()
})

it('restores a backward text selection after paragraph insertion and inline reformatting', async () => {
  holder.querySelector<HTMLElement>('[contenteditable]')!.focus()
  const text = holder.querySelector('b')!.firstChild!
  getSelection()!.setBaseAndExtent(text, 4, text, 1)
  const map = vi.fn(() => (offset: number) => offset + 6)
  const restore = preserveDraftSelection(editor, holder, map)
  holder.innerHTML = block('new', '<div contenteditable="true">Intro</div>') +
    block('c', '<div contenteditable="true">Write here</div>') + block('d', control)
  await restore!()
  expect(map).toHaveBeenCalledWith('Write here\nOriginal\n', 'Intro\nWrite here\nOriginal\n')
  expect(captureSelection(holder)).toMatchObject({
    anchor: { block: 'c', textOffset: 10 },
    focus: { block: 'c', textOffset: 7 },
  })
})

it('moves a control range past an inline addition without losing its direction', async () => {
  const input = holder.querySelector('input')!
  input.focus()
  input.setSelectionRange(2, 6, 'backward')
  const restore = preserveDraftSelection(editor, holder, () => offset => offset + 3)
  holder.innerHTML = block('c', paragraph) + block('d', '<input value="An Original">')
  await restore!()
  expect(captureSelection(holder)?.control).toMatchObject({ block: 'd', field: 0, start: 5, end: 9, direction: 'backward' })
})

it('restores selected blocks including an image without editable fields', async () => {
  holder.innerHTML = block('a', '<img>') + block('b', paragraph)
  holder.querySelector<HTMLElement>('[contenteditable]')!.focus()
  for (const element of blocks()) element.classList.add('ce-block--selected')
  const map = vi.fn(unchanged)
  const restore = preserveDraftSelection(editor, holder, map)
  holder.innerHTML = block('c', '<img>') + block('d', paragraph)
  await restore!()
  expect(map).toHaveBeenCalledWith('\uFFFC\nWrite here\n', '\uFFFC\nWrite here\n')
  expect(captureSelection(holder)?.blocks).toEqual(['c', 'd'])
})

it('does not pull focus back from a setting touched while parsing', async () => {
  const setting = document.createElement('input')
  document.body.append(setting)
  setting.focus()
  expect(preserveDraftSelection(editor, holder, unchanged)).toBeUndefined()
  holder.querySelector('input')!.focus()
  const restore = preserveDraftSelection(editor, holder, unchanged)
  setting.focus()
  await restore!()
  expect(document.activeElement).toBe(setting)
  expect(editor.caret.setToBlock).not.toHaveBeenCalled()
})

it('leaves the caret alone if the entire document was removed', async () => {
  holder.querySelector('input')!.focus()
  const restore = preserveDraftSelection(editor, holder, unchanged)
  holder.replaceChildren()
  await restore!()
  expect(editor.caret.setToBlock).not.toHaveBeenCalled()
})

it('restores the second field of a block after an edit in its first field', async () => {
  holder.innerHTML = block('a', paragraph + control)
  const input = holder.querySelector('input')!
  input.focus()
  input.setSelectionRange(0, 3)
  const restore = preserveDraftSelection(editor, holder, () => offset => offset >= 10 ? offset + 5 : offset)
  holder.innerHTML = block('b', paragraph.replace('Write', 'Write more') + control)
  await restore!()
  expect(captureSelection(holder)?.control).toMatchObject({ block: 'b', field: 1, start: 0, end: 3 })
})

it('restores a code block with its embedded Monaco selection', async () => {
  const html = '<div class="editorjs-monaco-wrapper"><div class="monaco-editor"><textarea></textarea></div></div>'
  const instance = {
    hasTextFocus: () => true,
    getSelection: () => ({ positionColumn: 7 }),
    getScrollTop: () => 10,
    getScrollLeft: () => 0,
    getPosition: () => null,
    getDomNode: () => null,
    focus: vi.fn(),
    setScrollPosition: vi.fn(),
    setSelection: vi.fn(),
  }
  function mount(id: string) {
    holder.innerHTML = block(id, html)
    embeddedEditors.set(holder.querySelector('.editorjs-monaco-wrapper')!, {
      activate: async () => {},
      instance: instance as unknown as import('monaco-editor').editor.IStandaloneCodeEditor,
    })
  }
  mount('old')
  holder.querySelector('textarea')!.focus()
  const restore = preserveDraftSelection(editor, holder, unchanged)
  mount('new')
  await restore!()
  expect(instance.setSelection).toHaveBeenCalledWith({ positionColumn: 7 })
  expect(instance.setScrollPosition).toHaveBeenCalledWith({ scrollTop: 10, scrollLeft: 0 })
})

it('ignores a focused tool button without a restorable selection', () => {
  holder.innerHTML = '<button>Menu</button>'
  holder.querySelector('button')!.focus()
  getSelection()!.removeAllRanges()
  expect(preserveDraftSelection(editor, holder, unchanged)).toBeUndefined()
})

it('ignores a previous editor selection when the title has focus', () => {
  const title = document.createElement('input')
  document.body.append(title)
  title.focus()
  blocks()[0]!.classList.add('ce-block--selected')
  expect(preserveDraftSelection(editor, holder, unchanged)).toBeUndefined()
})
