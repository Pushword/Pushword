import { textChange, textChanges } from './admin.draftSession.js'

function equal(left, right) {
  return JSON.stringify(left) === JSON.stringify(right)
}

export function readSettings(form, bodyName, revisionName) {
  const groups = new Map()
  for (const [name, value] of new FormData(form)) {
    if (name === bodyName || name === revisionName || name === '_pwDraft' || name.endsWith('[_token]') || typeof value !== 'string') continue
    // Keep compound fields and collections together when checking for conflicts.
    const key = name.split('[', 2).join('[')
    if (!groups.has(key)) groups.set(key, [])
    groups.get(key).push([name, value])
  }
  return groups
}

function controls(form, name) {
  return [...form.elements].filter((element) => element.name === name && !element.matches(':disabled'))
}

function updateSelect(field, saved) {
  if (field.multiple !== saved.multiple) return
  const selected = [...saved.selectedOptions]
  const widget = field.tomselect

  return () => {
    for (const option of selected) {
      if (widget && !Object.hasOwn(widget.options, option.value)) {
        widget.addOption({
          ...option.dataset,
          [widget.settings.valueField]: option.value,
          // EasyAdmin stores the rendered option label in its text content.
          [widget.settings.labelField]: option.textContent,
        })
      } else if (!widget && ![...field.options].some(({ value }) => value === option.value)) {
        field.add(new Option(option.text, option.value))
      }
    }

    if (widget) {
      widget.setValue(field.multiple ? selected.map(({ value }) => value) : saved.value, true)
    } else {
      const values = new Set(selected.map(({ value }) => value))
      for (const option of field.options) option.selected = values.has(option.value)
    }

    if (field.hasAttribute('data-pw-media-picker')) {
      const prefix = 'data-pw-media-picker-selected-'
      for (const name of field.getAttributeNames()) {
        if (name.startsWith(prefix)) field.removeAttribute(name)
      }
      for (const name of saved.getAttributeNames()) {
        if (name.startsWith(prefix)) field.setAttribute(name, saved.getAttribute(name))
      }
    }
  }
}

export function updateMonaco(field, value) {
  const { editor } = field.pwMonaco
  const model = editor.getModel()
  const edits = textChanges(field.value, value).map(({ from, to, insert }) => {
    const start = model.getPositionAt(from)
    const end = model.getPositionAt(to)
    return { range: {
      startLineNumber: start.lineNumber, startColumn: start.column,
      endLineNumber: end.lineNumber, endColumn: end.column,
    }, text: insert }
  })
  editor.executeEdits('pushword-draft', edits)
}

function fieldUpdates(form, snapshot, name) {
  const current = controls(form, name)
  const saved = controls(snapshot, name)
  if (!current.length || current.length !== saved.length) return

  const updates = []
  for (const [index, field] of current.entries()) {
    const source = saved[index]
    const editor = field.dataset.editor
    if (field.tagName !== source.tagName || field.type !== source.type ||
      editor !== source.dataset.editor ||
      field.closest('.field-collection-item') ||
      ((field.pwEditor || editor !== undefined) && editor !== 'yaml') ||
      ['file', 'password'].includes(field.type)) return

    let apply
    if (editor === 'yaml' && field.pwMonaco) {
      apply = () => updateMonaco(field, source.value)
    } else if (field instanceof HTMLSelectElement) {
      apply = updateSelect(field, source)
    } else if (['checkbox', 'radio'].includes(field.type)) {
      if (field.value !== source.value) return
      apply = () => { field.checked = source.checked }
    } else {
      apply = () => {
        if (typeof field.selectionStart === 'number') {
          const { from, to, insert } = textChange(field.value, source.value)
          field.setRangeText(insert, from, to, 'preserve')
        } else {
          field.value = source.value
        }
        if (!field.classList.contains('slug_disabled')) return
        const savedLink = snapshot.querySelector('#disabledLinkSlug a')
        if (!savedLink) return
        const link = form.querySelector('#disabledLinkSlug a')
        if (link) {
          link.href = savedLink.href
          link.replaceChildren(...savedLink.childNodes)
        }
        const preview = document.querySelector('[data-pw-page-preview]')
        if (preview) preview.dataset.base = savedLink.href
      }
    }
    if (!apply) return
    updates.push({ field, apply })
  }
  return updates
}

export function planSettings(form, snapshot, baseline, current, saved) {
  const updates = []
  const names = new Set()
  for (const key of new Set([...baseline.keys(), ...saved.keys()])) {
    const remote = saved.get(key)
    const previous = baseline.get(key)
    if (equal(remote, previous)) continue
    const local = current.get(key)
    const alreadyCurrent = equal(local, remote)
    if (!alreadyCurrent && !equal(local, previous)) return

    // A site, locale or template change can change the form's options and fields.
    if (/\[(host|locale|template)\]$/.test(key)) return
    for (const [name] of [...(previous ?? []), ...(remote ?? [])]) {
      if (names.has(name)) continue
      names.add(name)
      if (alreadyCurrent) continue
      const changes = fieldUpdates(form, snapshot, name)
      if (!changes) return
      updates.push(...changes)
    }
  }
  return { updates, names }
}
export function applySettings(updates) {
  // Set a complete group before any field listeners read it.
  for (const { apply } of updates) apply()
  for (const { field } of updates) {
    field.dispatchEvent(new Event('input', { bubbles: true }))
    field.dispatchEvent(new Event('change', { bubbles: true }))
  }
}
