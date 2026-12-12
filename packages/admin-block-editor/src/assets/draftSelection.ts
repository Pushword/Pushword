import type EditorJS from '@editorjs/editorjs'
import { captureSelection, fields, restoreSelection } from './tools/utils/Undo/Selection'

export type DraftOffsetMapper = (previous: string, next: string) => (position: number) => number

// Editor.js replaces every block ID on import. Track the selection in the
// visible text so new blocks and inline formatting can move both endpoints.
function layout(holder: HTMLElement) {
  const entries = []
  let text = ''
  for (const block of holder.querySelectorAll<HTMLElement>('.ce-block')) {
    const inputs = fields(block)
    for (const [field, input] of inputs.entries()) {
      entries.push({ block: block.dataset.id!, field, start: text.length })
      text += ('value' in input ? input.value : input.textContent) + '\n'
    }
    if (!inputs.length) {
      entries.push({ block: block.dataset.id!, field: -1, start: text.length })
      text += '\uFFFC\n'
    }
  }
  return { entries, text }
}

export function preserveDraftSelection(
  editor: EditorJS,
  holder: HTMLElement,
  mapOffset: DraftOffsetMapper,
): (() => Promise<void>) | undefined {
  if (!holder.contains(document.activeElement)) return
  const saved = captureSelection(holder)
  if (!saved) return
  const before = layout(holder)
  return async () => {
    if (document.activeElement !== document.body && !holder.contains(document.activeElement)) return
    const after = layout(holder)
    after.entries.reverse()
    const map = mapOffset(before.text, after.text)
    function locate(id: string, field: number, offset = 0) {
      const start = before.entries.find(entry => entry.block === id && entry.field === field)
        ?? before.entries.find(entry => entry.block === id)
      if (!start) return
      const position = map(start.start + offset)
      const target = after.entries.find(entry => entry.start <= position)
      if (!target) return
      return { block: target.block, field: target.field, offset: position - target.start }
    }
    for (const point of [saved.anchor, saved.focus]) {
      if (!point) continue
      const next = locate(point.block, point.field, point.textOffset)
      if (!next) return
      point.block = next.block
      point.field = next.field
      point.textOffset = next.offset
    }
    if (saved.control) {
      const { block, field, start, end } = saved.control
      const next = locate(block, field, start)
      if (!next) return
      saved.control.block = next.block
      saved.control.field = next.field
      if (start !== undefined) {
        saved.control.start = next.offset
        saved.control.end = locate(block, field, end)?.offset ?? next.offset
      }
    }
    if (saved.monaco) saved.monaco.block = locate(saved.monaco.block, -1)?.block ?? ''
    if (saved.blocks) saved.blocks = saved.blocks.map(id => locate(id, -1)?.block ?? '')
    await restoreSelection(editor, holder, saved)
  }
}
