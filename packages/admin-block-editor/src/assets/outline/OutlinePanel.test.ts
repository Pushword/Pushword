import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { OutlineLabels, OutlinePanel } from './OutlinePanel'
import { OutlineEntry, OutlineSource } from './OutlineModel'

const legacyLabels: OutlineLabels = {
  closeOutline: 'Close the outline',
  deleteBlock: 'Delete the block',
  deleteGroup: 'Delete the group',
  deleteHeading: 'Delete the heading',
  deleteSection: 'Delete the section',
  moveBlock: 'Move the block',
  moveGroup: 'Move the group',
  moveHeading: 'Move the heading',
  moveSection: 'Move the section',
  outline: 'Outline',
  toggleSection: 'Collapse',
}

const labels: OutlineLabels = {
  ...legacyLabels,
  confirmDeleteSection: 'Delete this heading and all blocks in its section?',
  deleteActions: 'Deletion options',
  deleteHeadingHint: 'Keeps the blocks in the section.',
  deleteSectionHint: 'Removes the heading and all its blocks.',
}

class StubSource implements OutlineSource {
  navigated: OutlineEntry[] = []
  deleted: [number, number][] = []
  moved: [number, number, number][] = []

  constructor(private readonly list: OutlineEntry[]) {}

  entries(): OutlineEntry[] {
    return this.list
  }

  navigateTo(entry: OutlineEntry): void {
    this.navigated.push(entry)
  }

  deleteSpan(start: number, end: number): void {
    this.deleted.push([start, end])
    this.list.splice(start, end - start + 1)
    this.list.forEach((kept, index) => (kept.index = index))
  }

  moveSpan(start: number, end: number, to: number): void {
    this.moved.push([start, end, to])
    const span = this.list.splice(start, end - start + 1)
    this.list.splice(to > end ? to - span.length : to, 0, ...span)
    this.list.forEach((moved, index) => (moved.index = index))
  }
}

function entry(
  index: number,
  type: string,
  label: string,
  level: number | null = null,
): OutlineEntry {
  return { index, type, label, level }
}

/** The panel the current test built, for the change notifications an editor sends. */
let panel: OutlinePanel
let editorListeners: AbortController
const confirmDelete = vi.fn<(message?: string) => boolean>()

function buildPanel(
  list: OutlineEntry[],
  holderId = 'no-such-holder',
  outlineLabels = labels,
): StubSource {
  const source = new StubSource(list)
  panel = new OutlinePanel({
    holderId,
    source,
    labels: outlineLabels,
    toolMeta: (type) => ({ title: 'title:' + type, icon: '' }),
    signal: editorListeners.signal,
  })
  panel.refresh()
  return source
}

function rows(): HTMLElement[] {
  return [...document.querySelectorAll<HTMLElement>('.pw-outline-row')]
}

function rowText(row: HTMLElement | undefined): string {
  return row?.querySelector('.pw-outline-text')?.textContent ?? ''
}

function sectionActions(index: number): NodeListOf<HTMLButtonElement> {
  return rows()[index]!.querySelectorAll<HTMLButtonElement>('.pw-outline-delete-item')
}

/** Label the focus sits on, empty when it left the rail — as a dropped focus does. */
function focusedText(): string {
  const active = document.activeElement
  return active instanceof HTMLElement && active.classList.contains('pw-outline-label')
    ? (active.querySelector('.pw-outline-text')?.textContent ?? '')
    : ''
}

beforeEach(() => {
  editorListeners = new AbortController()
  vi.stubGlobal('confirm', confirmDelete.mockReset())
  vi.spyOn(window, 'matchMedia').mockReturnValue({ matches: true, addEventListener: vi.fn() } as unknown as MediaQueryList)
  document.body.innerHTML = ''
  document.body.className = ''
  localStorage.setItem('pw-outline-collapsed', '0')
})

describe('OutlinePanel rendering', () => {
  it('renders one row per unit and nests section children', () => {
    buildPanel([
      entry(0, 'paragraph', 'intro'),
      entry(1, 'header', 'Title', 2),
      entry(2, 'paragraph', 'body'),
    ])

    expect(rows()).toHaveLength(3)
    expect(rowText(rows()[1])).toBe('Title')
    const nested = document.querySelector('.pw-outline-children')
    expect(rowText(nested?.querySelector('.pw-outline-row') ?? undefined)).toBe('body')
  })

  it('absorbs a matched groupEnd and falls back to the tool title on empty labels', () => {
    buildPanel([
      entry(0, 'groupStart', ''),
      entry(1, 'paragraph', 'inside'),
      entry(2, 'groupEnd', ''),
    ])

    expect(rows()).toHaveLength(2)
    expect(rowText(rows()[0])).toBe('title:groupStart')
    expect(rows()[0]?.querySelector('.pw-outline-text--type')).not.toBeNull()
  })
})

describe('OutlinePanel following block focus', () => {
  const currentLabel = () => document.querySelectorAll('.pw-outline-label[aria-current="true"]')

  beforeEach(() => {
    document.body.innerHTML = `
      <input id="title">
      <div id="ed" data-input-id="source" tabindex="-1">
        <div class="ce-block" data-id="heading"><h2 contenteditable="true" tabindex="0">Title</h2></div>
        <div class="ce-block" data-id="body"><textarea>Code</textarea></div>
      </div>
      <input id="source" type="hidden">
    `
    buildPanel([
      { ...entry(0, 'header', 'Title', 2), id: 'heading' },
      { ...entry(1, 'raw', 'Code'), id: 'body' },
    ], 'ed')
  })

  it('marks only the focused block and clears the marker on an outside field', () => {
    expect(currentLabel()).toHaveLength(0)
    const [heading, code] = document.querySelectorAll<HTMLElement>('.pw-outline-label')

    document.querySelector('h2')!.focus()
    expect([...currentLabel()]).toEqual([heading])
    document.querySelector('textarea')!.focus()
    expect([...currentLabel()]).toEqual([code])
    document.querySelector<HTMLInputElement>('#title')!.focus()
    expect(currentLabel()).toHaveLength(0)
  })

  it('clears the marker when focus moves to the editor holder itself', () => {
    document.querySelector('textarea')!.focus()
    expect(currentLabel()).toHaveLength(1)

    document.getElementById('ed')!.focus()
    expect(currentLabel()).toHaveLength(0)
  })

  it('keeps the active row when opening or rebuilding the outline', () => {
    document.querySelector('textarea')!.focus()
    document.querySelector<HTMLButtonElement>('.pw-outline-toggle')!.click()
    const opener = document.querySelector<HTMLButtonElement>('.pw-outline-opener')!
    opener.focus()
    opener.click()
    expect(document.activeElement).toBe(document.querySelector('.pw-outline-toggle'))
    expect([...currentLabel()].map((label) => label.textContent)).toEqual(['Code'])

    panel.refresh()
    expect([...currentLabel()].map((label) => label.textContent)).toEqual(['Code'])
  })

  it('restores the marker after unfolding the section that contains the active block', () => {
    document.querySelector('textarea')!.focus()
    document.querySelector<HTMLButtonElement>('.pw-outline-caret[aria-expanded="true"]')!.click()
    expect(currentLabel()).toHaveLength(0)

    document.querySelector<HTMLButtonElement>('.pw-outline-caret[aria-expanded="false"]')!.click()
    expect([...currentLabel()].map((label) => label.textContent)).toEqual(['Code'])
  })

  it('clears the marker on leaving block mode', async () => {
    document.querySelector('textarea')!.focus()
    const holder = document.getElementById('ed')!
    holder.style.minHeight = '100px'
    await new Promise((resolve) => setTimeout(resolve, 0))
    expect(currentLabel()).toHaveLength(1)

    document.getElementById('source')!.setAttribute('data-editor', 'markdown')
    holder.style.display = 'none'
    await new Promise((resolve) => setTimeout(resolve, 0))
    expect(currentLabel()).toHaveLength(0)
  })

  it('stops following focus once the editor listeners are removed', () => {
    editorListeners.abort()
    document.querySelector('textarea')!.focus()

    expect(currentLabel()).toHaveLength(0)
  })
})

describe('OutlinePanel folding', () => {
  it('folds a section on caret click and keeps it folded across refreshes', () => {
    buildPanel([entry(0, 'header', 'Title', 2), entry(1, 'paragraph', 'body')])

    const caret = document.querySelector<HTMLButtonElement>('.pw-outline-caret')
    expect(caret?.getAttribute('aria-expanded')).toBe('true')
    caret?.click()

    expect(rows()).toHaveLength(1)
    expect(
      document.querySelector('.pw-outline-caret')?.getAttribute('aria-expanded'),
    ).toBe('false')
  })
})

describe('OutlinePanel actions', () => {
  it('navigates on label click', () => {
    const source = buildPanel([entry(0, 'paragraph', 'intro')])

    document.querySelector<HTMLButtonElement>('.pw-outline-label')?.click()

    expect(source.navigated.map((visited) => visited.index)).toEqual([0])
  })

  it('deletes a leaf as a single block', () => {
    const source = buildPanel([entry(0, 'paragraph', 'intro')])

    document.querySelector<HTMLButtonElement>('.pw-outline-action')?.click()

    expect(source.deleted).toEqual([[0, 0]])
  })

  function sectionPanel(): StubSource {
    return buildPanel([
      entry(0, 'paragraph', 'intro'),
      entry(1, 'header', 'Title', 2),
      entry(2, 'paragraph', 'body'),
    ])
  }

  it('offers both explained deletion actions under one section trigger', () => {
    sectionPanel()

    const row = rows()[1]!
    const triggers = row.querySelectorAll<HTMLButtonElement>('.pw-outline-delete-trigger')
    expect(triggers).toHaveLength(1)
    expect(triggers[0]?.getAttribute('aria-label')).toBe('Deletion options')
    expect(triggers[0]?.textContent).toBe('⋯')
    expect(triggers[0]?.popoverTargetElement).toBe(
      row.querySelector('.pw-outline-delete-menu[popover="auto"]'),
    )
    expect(row.querySelector('.pw-outline-action')).toBeNull()
    const [heading, section] = sectionActions(1)
    expect(
      [heading, section].map((button) => [
        button?.type,
        button?.firstChild?.textContent,
        button?.querySelector('small')?.textContent,
      ]),
    ).toEqual([
      ['button', 'Delete the heading', 'Keeps the blocks in the section.'],
      ['button', 'Delete the section…', 'Removes the heading and all its blocks.'],
    ])
    expect(section?.classList.contains('pw-outline-action--span')).toBe(true)
  })

  it('uses the original translations when a copied widget lacks the new labels', () => {
    confirmDelete.mockReturnValue(true)
    const source = buildPanel([
      entry(0, 'header', 'A', 2),
      entry(1, 'paragraph', 'Body'),
    ], undefined, legacyLabels)

    expect(rows()[0]?.querySelector('.pw-outline-delete-trigger')?.getAttribute('aria-label'))
      .toBe('Delete the heading / Delete the section')
    expect(rows()[0]?.querySelector('.pw-outline-delete-menu small')).toBeNull()
    sectionActions(0)[1]!.click()
    expect(confirmDelete).toHaveBeenCalledWith('Delete the section?')
    expect(source.deleted).toEqual([[0, 1]])
  })

  it('deletes the heading alone without a confirmation', () => {
    const source = sectionPanel()

    sectionActions(1)[0]!.click()

    expect(confirmDelete).not.toHaveBeenCalled()
    expect(source.deleted).toEqual([[1, 1]])
    expect(rows().map(rowText)).toEqual(['intro', 'body'])
  })

  it('deletes the whole section only after confirmation', () => {
    confirmDelete.mockReturnValueOnce(false).mockReturnValueOnce(true)
    const source = sectionPanel()

    const sectionAction = sectionActions(1)[1]!
    sectionAction.click()
    expect(confirmDelete).toHaveBeenLastCalledWith('Delete this heading and all blocks in its section?')
    expect(source.deleted).toEqual([])
    expect(rows().map(rowText)).toEqual(['intro', 'Title', 'body'])

    sectionAction.click()
    expect(source.deleted).toEqual([[1, 2]])
    expect(rows().map(rowText)).toEqual(['intro'])
  })

  it('pairs heading and section drag handles on a section header', () => {
    buildPanel([
      entry(0, 'paragraph', 'intro'),
      entry(1, 'header', 'Title', 2),
      entry(2, 'paragraph', 'body'),
    ])

    const handles = [
      ...(rows()[1]?.querySelectorAll<HTMLButtonElement>('.pw-outline-handle') ?? []),
    ]
    expect(handles.map((handle) => handle.title)).toEqual([
      'Move the heading',
      'Move the section',
    ])
    expect(handles.every((handle) => handle.draggable)).toBe(true)
  })

  it('deletes a group with its whole span, end marker included', () => {
    const source = buildPanel([
      entry(0, 'groupStart', ''),
      entry(1, 'paragraph', 'inside'),
      entry(2, 'groupEnd', ''),
    ])

    const groupActions = [
      ...(rows()[0]?.querySelectorAll<HTMLButtonElement>('.pw-outline-action') ?? []),
    ]
    expect(groupActions.map((button) => button.title)).toEqual(['Delete the group'])

    groupActions[0]?.click()
    expect(source.deleted).toEqual([[0, 2]])
  })
})

describe('OutlinePanel stale rows', () => {
  function twoSections(): OutlineEntry[] {
    return [
      entry(0, 'header', 'A', 2),
      entry(1, 'paragraph', 'a body'),
      entry(2, 'header', 'B', 2),
      entry(3, 'paragraph', 'b body'),
    ]
  }

  it('does not let a double-click take the section that moved up', () => {
    confirmDelete.mockReturnValue(true)
    const list = twoSections()
    const source = buildPanel(list)

    // Both clicks land on the button rendered for section A, as a double-click does.
    const deleteSection = sectionActions(0)[1]!
    deleteSection.click()
    deleteSection.click()

    expect(confirmDelete).toHaveBeenCalledTimes(1)
    expect(source.deleted).toEqual([[0, 1]])
    expect(list.map((kept) => kept.label)).toEqual(['B', 'b body'])
  })

  it('rebuilds the rows the click acted on', () => {
    confirmDelete.mockReturnValue(true)
    const source = buildPanel(twoSections())

    sectionActions(0)[1]!.click()

    expect(source.deleted).toEqual([[0, 1]])
    expect(rows().map(rowText)).toEqual(['B', 'b body'])
  })

  it('drops a rail action queued behind an unapplied editor edit', () => {
    const list = twoSections().map((block) => ({ ...block, id: block.label }))
    const source = buildPanel(list)
    const deleteSection = sectionActions(0)[1]!

    // The editor reports a change; the rebuild is still inside its debounce.
    list.splice(0, 1)
    list.forEach((moved, index) => (moved.index = index))
    panel.scheduleRefresh()
    deleteSection.click()

    expect(confirmDelete).not.toHaveBeenCalled()
    expect(source.deleted).toEqual([])
    expect(rows().map(rowText)).toEqual(['a body', 'B', 'b body'])
  })

  it('keeps deletion available when a pending editor refresh preserves the section indices', () => {
    confirmDelete.mockReturnValue(true)
    const list = twoSections().map((block) => ({ ...block, id: block.label }))
    const source = buildPanel(list)
    const deleteSection = sectionActions(0)[1]!

    list[1]!.label = 'Updated body'
    panel.scheduleRefresh()
    deleteSection.click()

    expect(confirmDelete).toHaveBeenCalledTimes(1)
    expect(source.deleted).toEqual([[0, 1]])
    expect(rows().map(rowText)).toEqual(['B', 'b body'])
  })

  it('refuses a keyboard move from a row the rail has redrawn', () => {
    const source = buildPanel(twoSections())
    const label = rows()[1]?.querySelector<HTMLButtonElement>('.pw-outline-label')

    panel.refresh()
    label?.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'ArrowDown', altKey: true }),
    )

    expect(source.moved).toEqual([])
  })

  /** The guard must cost nothing in normal use: each new render acts again. */
  it('acts again on the row that replaced the one just deleted', () => {
    const list = [
      entry(0, 'paragraph', 'a'),
      entry(1, 'paragraph', 'b'),
      entry(2, 'paragraph', 'c'),
    ]
    const source = buildPanel(list)

    rows()[0]?.querySelector<HTMLButtonElement>('.pw-outline-action')?.click()
    rows()[0]?.querySelector<HTMLButtonElement>('.pw-outline-action')?.click()

    expect(source.deleted).toEqual([
      [0, 0],
      [0, 0],
    ])
    expect(list.map((kept) => kept.label)).toEqual(['c'])
  })

  it('refuses a drop whose rows were rebuilt mid-drag', () => {
    const source = buildPanel(twoSections())

    rows()[1]?.querySelector<HTMLButtonElement>('.pw-outline-handle')?.dispatchEvent(
      new Event('dragstart'),
    )
    panel.refresh()
    rows()[3]?.dispatchEvent(new MouseEvent('drop', { clientY: -5 }))

    expect(source.moved).toEqual([])
  })
})

describe('OutlinePanel drag and drop', () => {
  function dragFromRow(index: number): void {
    const row = rows()[index]
    row?.querySelector<HTMLButtonElement>('.pw-outline-handle')?.dispatchEvent(
      new Event('dragstart'),
    )
  }

  it('moves a block dropped above another row', () => {
    const source = buildPanel([
      entry(0, 'paragraph', 'a'),
      entry(1, 'paragraph', 'b'),
      entry(2, 'paragraph', 'c'),
    ])

    dragFromRow(0)
    // Row rects are all zero-sized in happy-dom: a negative clientY lands "above".
    rows()[2]?.dispatchEvent(new MouseEvent('drop', { clientY: -5 }))

    expect(source.moved).toEqual([[0, 0, 2]])
  })

  it('drops a section after a folded span, not inside it', () => {
    const source = buildPanel([
      entry(0, 'paragraph', 'a'),
      entry(1, 'header', 'Section', 2),
      entry(2, 'paragraph', 'body'),
    ])
    document.querySelector<HTMLButtonElement>('.pw-outline-caret[aria-expanded]')?.click()

    dragFromRow(0)
    rows()[1]?.dispatchEvent(new MouseEvent('drop', { clientY: 5 }))

    expect(source.moved).toEqual([[0, 0, 3]])
  })

  it('ignores a drop of a span into itself', () => {
    const source = buildPanel([
      entry(0, 'header', 'Section', 2),
      entry(1, 'paragraph', 'body'),
      entry(2, 'paragraph', 'after'),
    ])

    const sectionHandle = [
      ...(rows()[0]?.querySelectorAll<HTMLButtonElement>('.pw-outline-handle') ?? []),
    ][1]
    sectionHandle?.dispatchEvent(new Event('dragstart'))
    rows()[1]?.dispatchEvent(new MouseEvent('drop', { clientY: -5 }))

    expect(source.moved).toEqual([])
  })
})

describe('OutlinePanel keyboard', () => {
  function pressOnLabel(row: number, key: string, init: KeyboardEventInit = {}): void {
    rows()[row]?.querySelector<HTMLButtonElement>('.pw-outline-label')?.dispatchEvent(
      new KeyboardEvent('keydown', { key, ...init }),
    )
  }

  it('moves a block one slot with Alt+Arrow', () => {
    const source = buildPanel([entry(0, 'paragraph', 'a'), entry(1, 'paragraph', 'b')])

    pressOnLabel(0, 'ArrowDown', { altKey: true })

    expect(source.moved).toEqual([[0, 0, 2]])
  })

  it('swaps two sections with Alt+Shift+Arrow, bodies included', () => {
    const list = [
      entry(0, 'header', 'S', 2),
      entry(1, 'paragraph', 'body'),
      entry(2, 'header', 'T', 2),
      entry(3, 'paragraph', 'other'),
    ]
    const source = buildPanel(list)

    pressOnLabel(0, 'ArrowDown', { altKey: true, shiftKey: true })

    expect(source.moved).toEqual([[0, 1, 4]])
    expect(list.map((moved) => moved.label)).toEqual(['T', 'other', 'S', 'body'])
  })

  it('moves a section back up over the section above it', () => {
    const source = buildPanel([
      entry(0, 'header', 'S', 2),
      entry(1, 'paragraph', 'body'),
      entry(2, 'header', 'T', 2),
      entry(3, 'paragraph', 'other'),
    ])

    pressOnLabel(2, 'ArrowDown', { altKey: true, shiftKey: true })
    pressOnLabel(2, 'ArrowUp', { altKey: true, shiftKey: true })

    // Nothing below to swap with, then back over S.
    expect(source.moved).toEqual([[2, 3, 0]])
  })

  it('clears a folded section instead of dropping the block into it', () => {
    const source = buildPanel([
      entry(0, 'paragraph', 'a'),
      entry(1, 'header', 'B', 2),
      entry(2, 'paragraph', 'body'),
    ])
    document.querySelector<HTMLButtonElement>('.pw-outline-caret[aria-expanded]')?.click()

    pressOnLabel(0, 'ArrowDown', { altKey: true })

    expect(source.moved).toEqual([[0, 0, 3]])
    expect(focusedText()).toBe('a')
  })

  it('keeps the focus on the row it moved', () => {
    buildPanel([
      entry(0, 'paragraph', 'a'),
      entry(1, 'header', 'B', 2),
      entry(2, 'paragraph', 'body'),
    ])

    pressOnLabel(2, 'ArrowUp', { altKey: true })

    expect(rowText(rows()[1])).toBe('body')
    expect(focusedText()).toBe('body')
  })

  it('moves a group whole on a plain Alt+Arrow, end marker included', () => {
    const list = [
      entry(0, 'groupStart', ''),
      entry(1, 'paragraph', 'inside'),
      entry(2, 'groupEnd', ''),
      entry(3, 'paragraph', 'after'),
    ]
    const source = buildPanel(list)

    pressOnLabel(0, 'ArrowDown', { altKey: true })

    expect(source.moved).toEqual([[0, 2, 4]])
    expect(list.map((moved) => moved.type)).toEqual([
      'paragraph',
      'groupStart',
      'paragraph',
      'groupEnd',
    ])
    expect(focusedText()).toBe('title:groupStart')
  })

  it('moves a heading alone over its own first block', () => {
    const list = [
      entry(0, 'header', 'S', 2),
      entry(1, 'paragraph', 'a'),
      entry(2, 'paragraph', 'b'),
    ]
    const source = buildPanel(list)

    pressOnLabel(0, 'ArrowDown', { altKey: true })

    expect(source.moved).toEqual([[0, 0, 2]])
    expect(list.map((moved) => moved.label)).toEqual(['a', 'S', 'b'])
  })

  it('never moves past the edges', () => {
    const source = buildPanel([entry(0, 'paragraph', 'a'), entry(1, 'paragraph', 'b')])

    pressOnLabel(0, 'ArrowUp', { altKey: true })
    pressOnLabel(1, 'ArrowDown', { altKey: true })

    expect(source.moved).toEqual([])
  })
})

afterEach(() => {
  editorListeners.abort()
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

describe('OutlinePanel collapse', () => {
  it('lets Tab move through the outline without forwarding it to the editor', () => {
    buildPanel([entry(0, 'paragraph', 'A block')])
    const documentKeydown = vi.fn()
    document.addEventListener('keydown', documentKeydown, {
      capture: true,
      signal: editorListeners.signal,
    })
    const close = document.querySelector<HTMLButtonElement>('.pw-outline-toggle')!
    const tab = () => new KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true })
    expect(close.dispatchEvent(tab())).toBe(true)
    expect(documentKeydown).not.toHaveBeenCalled()

    document.body.dispatchEvent(tab())
    expect(documentKeydown).toHaveBeenCalledTimes(1)
    close.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
    expect(documentKeydown).toHaveBeenCalledTimes(2)
    expect(close.closest('.pw-outline')?.classList.contains('pw-outline--collapsed')).toBe(false)
  })

  it('starts closed on a narrow screen without overwriting the desktop preference', () => {
    vi.mocked(window.matchMedia).mockReturnValue({ matches: false, addEventListener: vi.fn() } as unknown as MediaQueryList)
    buildPanel([entry(0, 'paragraph', 'intro')])
    expect(document.querySelector('.pw-outline--collapsed')).not.toBeNull()
    expect(localStorage.getItem('pw-outline-collapsed')).toBe('0')
  })

  it('closes on a narrow viewport and restores the desktop preference when widened', () => {
    let changed!: () => void
    const media = { matches: true, addEventListener: (_event: string, listener: () => void) => { changed = listener } }
    vi.mocked(window.matchMedia).mockReturnValue(media as unknown as MediaQueryList)
    buildPanel([entry(0, 'paragraph', 'intro')])
    media.matches = false
    changed()
    expect(document.querySelector('.pw-outline--collapsed')).not.toBeNull()
    expect(localStorage.getItem('pw-outline-collapsed')).toBe('0')
    media.matches = true
    changed()
    expect(document.querySelector('.pw-outline--collapsed')).toBeNull()
  })

  it('opens with focus on the close control and returns it to the opener on Escape', () => {
    localStorage.setItem('pw-outline-collapsed', '1')
    buildPanel([entry(0, 'paragraph', 'intro')])
    const opener = document.querySelector<HTMLButtonElement>('.pw-outline-opener')!
    opener.click()
    expect(opener.getAttribute('aria-expanded')).toBe('true')
    expect(document.activeElement?.getAttribute('aria-label')).toBe('Close the outline')
    document.activeElement!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    expect(opener.getAttribute('aria-expanded')).toBe('false')
    expect(document.activeElement).toBe(opener)
  })

  it('dismisses the mobile overlay after navigating to a block', () => {
    vi.mocked(window.matchMedia).mockReturnValue({ matches: false, addEventListener: vi.fn() } as unknown as MediaQueryList)
    const source = buildPanel([entry(0, 'paragraph', 'intro')])
    document.querySelector<HTMLButtonElement>('.pw-outline-opener')!.click()
    document.querySelector<HTMLButtonElement>('.pw-outline-label')!.click()
    expect(source.navigated).toHaveLength(1)
    expect(document.querySelector('.pw-outline--collapsed')).not.toBeNull()
  })

  it('exposes the full block text when the visible outline label is truncated', () => {
    const entries = [{ ...entry(0, 'paragraph', 'A long paragraph label'), id: 'stable' }]
    buildPanel(entries)
    expect(document.querySelector<HTMLButtonElement>('.pw-outline-label')!.title).toBe('A long paragraph label')
    entries[0]!.label = 'Updated paragraph label'
    panel.refresh(true)
    expect(document.querySelector<HTMLButtonElement>('.pw-outline-label')!.title).toBe('Updated paragraph label')
  })

  it('names its close button, after the outline when an older widget template has no label for it', () => {
    buildPanel([])
    expect(document.querySelector('.pw-outline-toggle')!.getAttribute('aria-label')).toBe(
      'Close the outline',
    )

    document.body.innerHTML = ''
    const { closeOutline: _, ...olderLabels } = labels
    new OutlinePanel({
      holderId: 'no-such-holder',
      source: new StubSource([]),
      labels: olderLabels,
      toolMeta: (type) => ({ title: type, icon: '' }),
      signal: editorListeners.signal,
    })
    expect(document.querySelector('.pw-outline-toggle')!.getAttribute('aria-label')).toBe(
      'Outline',
    )
  })

  it('collapses to the opener and persists the choice', () => {
    buildPanel([entry(0, 'paragraph', 'intro')])

    document.querySelector<HTMLButtonElement>('.pw-outline-toggle')?.click()

    expect(document.querySelector('.pw-outline--collapsed')).not.toBeNull()
    expect(document.querySelector<HTMLElement>('.pw-outline-opener')?.hidden).toBe(false)
    expect(localStorage.getItem('pw-outline-collapsed')).toBe('1')
  })

  it('starts collapsed when the stored preference says so', () => {
    localStorage.setItem('pw-outline-collapsed', '1')

    buildPanel([entry(0, 'paragraph', 'intro')])

    expect(document.querySelector('.pw-outline--collapsed')).not.toBeNull()
  })

  it('shifts the admin while open, releases it once collapsed', () => {
    buildPanel([entry(0, 'paragraph', 'intro')])
    expect(document.body.classList.contains('pw-outline-open')).toBe(true)

    document.querySelector<HTMLButtonElement>('.pw-outline-toggle')?.click()

    expect(document.body.classList.contains('pw-outline-open')).toBe(false)
  })
})

describe('OutlinePanel following the mode switches', () => {
  it('asks for the source of the mode the bound field is in once the holder hides', async () => {
    document.body.innerHTML =
      '<div id="ed" data-input-id="inp"></div><input id="inp" type="hidden">'
    const asked: string[] = []
    new OutlinePanel({
      holderId: 'ed',
      source: new StubSource([]),
      labels,
      toolMeta: (type) => ({ title: type, icon: '' }),
      signal: editorListeners.signal,
      monacoSource: (mode) => {
        asked.push(mode)
        return null
      },
    })
    // A mode switch puts a new element in place of the field, under the same id.
    const textarea = document.createElement('textarea')
    textarea.id = 'inp'
    textarea.setAttribute('data-editor', 'markdown')
    document.getElementById('inp')!.replaceWith(textarea)

    document.getElementById('ed')!.style.display = 'none'
    await new Promise((resolve) => setTimeout(resolve, 0))

    expect(asked).toEqual(['markdown'])
    expect(document.querySelector('.pw-outline--off')).not.toBeNull()
  })
})

it('refreshes labels without replacing rows when stable block identities keep their hierarchy', () => {
  const entries = [
    { ...entry(0, 'header', 'Title', 2), id: 'heading' },
    { ...entry(1, 'paragraph', 'Text'), id: 'body' },
  ]
  const source = buildPanel(entries)
  const before = rows()
  entries[1]!.label = 'Edited text'
  panel.refresh(true)
  expect(rows()[0]).toBe(before[0])
  expect(rows()[1]).toBe(before[1])
  expect(rowText(rows()[1])).toBe('Edited text')
  rows()[1]!.querySelector<HTMLButtonElement>('.pw-outline-label')!.click()
  expect(source.navigated).toEqual([entries[1]])

  entries[0]!.level = 3
  panel.refresh(true)
  expect(rows()[0]).not.toBe(before[0])
  expect(rows()[0]!.classList.contains('pw-outline-row--h3')).toBe(true)
})

it('rebuilds rows for a reorder even when block types and heading levels match', () => {
  const entries = [
    { ...entry(0, 'paragraph', 'First'), id: 'a' },
    { ...entry(1, 'paragraph', 'Second'), id: 'b' },
  ]
  buildPanel(entries)
  const before = rows()[0]
  entries.reverse()
  entries.forEach((entry, index) => {
    entry.index = index
  })
  panel.refresh(true)
  expect(rows()[0]).not.toBe(before)
  expect(rowText(rows()[0])).toBe('Second')
})
