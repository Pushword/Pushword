import {
  IconChevronDown,
  IconChevronLeft,
  IconChevronRight,
  IconChevronUp,
  IconListBulleted,
  IconMenuSmall,
  IconTrash,
} from '@codexteam/icons'
import './outline.css'
import { boundInputOf } from '../boundInput'
import { GroupRegistry } from '../tools/Group/GroupRegistry'
import { buildOutlineTree, OutlineNode, OutlineSource } from './OutlineModel'
import { DragSpan, dropIndexFor, isActualMove, keyboardDropIndex } from './outlineDnd'

export interface OutlineToolMeta {
  title: string
  icon: string
}

export interface OutlineLabels {
  /** Optional labels can be absent from older widget templates. */
  actions?: string
  closeOutline?: string
  confirmDeleteSection?: string
  deleteBlock: string
  deleteGroup: string
  deleteHeading: string
  deleteSection: string
  headingOnly?: string
  moveBlock: string
  moveDown?: string
  moveGroup: string
  moveHeading: string
  moveSection: string
  moveUp?: string
  outline: string
  shiftHint?: string
  toggleSection: string
  wholeSection?: string
}

export interface OutlinePanelOptions {
  holderId: string
  source: OutlineSource
  labels: OutlineLabels
  toolMeta: (type: string) => OutlineToolMeta
  signal: AbortSignal
  /** Source serving a Monaco view ('markdown' | 'json'); null hides the panel there. */
  monacoSource?: (mode: string) => OutlineSource | null
}

const COLLAPSE_STORAGE_KEY = 'pw-outline-collapsed'
const FALLBACK_ICON =
  '<svg width="17" height="17" viewBox="0 0 17 17"><circle cx="8.5" cy="8.5" r="2" fill="currentColor"/></svg>'

/**
 * The left rail listing the blocks in use: fixed to the viewport over the
 * admin navigation, collapsible (persisted), fed by an OutlineSource so the
 * same panel serves the EditorJS surface and the Monaco source views. It
 * follows the mode switches on its own, by observing the holder EditorModeManager
 * shows and hides — no coupling back into the manager.
 */
export class OutlinePanel {
  private readonly holderId: string
  private readonly editorSource: OutlineSource
  private readonly monacoSource: ((mode: string) => OutlineSource | null) | undefined
  private source: OutlineSource
  private readonly labels: OutlineLabels
  private readonly toolMeta: (type: string) => OutlineToolMeta

  private readonly root: HTMLElement
  private readonly list: HTMLOListElement
  private readonly opener: HTMLButtonElement
  private readonly wideScreen = window.matchMedia('(min-width: 1200px)')

  /** Entry indices of sections folded in the panel; reset by structural moves is fine. */
  private readonly foldedSections = new Set<number>()
  private refreshTimer: number | null = null
  private focusedBlockId: string | null = null

  private previewShortcut: ((shift: boolean) => void) | null = null
  private dragging: {
    span: DragSpan
    renderedAt: number
    finish: () => void
  } | null = null
  /** Bumped by every completed render: what a row's captured indices belong to. */
  private generation = 0
  private unitCount = 0
  /** Tree behind the rows on screen; what a keyboard move reads to find its neighbour. */
  private tree: OutlineNode[] = []
  private topology = ''

  constructor(options: OutlinePanelOptions) {
    this.holderId = options.holderId
    this.editorSource = options.source
    this.monacoSource = options.monacoSource
    this.source = options.source
    this.labels = options.labels
    this.toolMeta = options.toolMeta

    this.list = document.createElement('ol')
    this.list.className = 'pw-outline-list'

    this.root = document.createElement('aside')
    this.root.className = 'pw-outline'
    this.root.id = `pw-outline-${this.holderId}`
    this.root.setAttribute('aria-label', this.labels.outline)
    this.root.append(this.buildHead(), this.list)

    this.opener = this.iconButton(IconListBulleted, this.labels.outline, 'pw-outline-opener')
    this.opener.setAttribute('aria-controls', this.root.id)
    this.opener.addEventListener('click', () => this.setCollapsed(false, true))

    document.body.appendChild(this.root)
    // Docked top right of the admin menu, it never covers the logo and leaves
    // with the menu; without one (inline windows), it floats where the rail's
    // own chevron sits.
    const sidebar = document.querySelector('.sidebar-wrapper')
    if (sidebar === null) {
      this.opener.classList.add('pw-outline-opener--floating')
      document.body.appendChild(this.opener)
    } else {
      sidebar.appendChild(this.opener)
    }
    this.setCollapsed(this.initialCollapsed(), false)
    this.wideScreen.addEventListener('change', () => {
      this.setCollapsed(this.initialCollapsed(), false)
    })
    this.root.addEventListener('keydown', (event) => {
      if (event.key !== 'Escape' || this.findOpenMenu() !== null) return
      event.preventDefault()
      this.setCollapsed(true, true)
    })
    window.addEventListener('keydown', (event) => {
      // Editor.js captures Tab on the document even with focus outside its holder.
      if (event.key === 'Tab' && event.target instanceof Node && this.root.contains(event.target)) {
        event.stopPropagation()
      }
    }, { capture: true, signal: options.signal })
    this.followEditorVisibility()
    this.followEditorFocus(options.signal)
    this.followShortcut(options.signal)
    this.attachListDropTarget()
    this.attachListKeyboard()
  }

  /** Refresh labels in place when block identities and hierarchy are unchanged. */
  scheduleRefresh(): void {
    this.cancelPendingRefresh()
    this.refreshTimer = window.setTimeout(() => {
      this.refreshTimer = null
      this.refresh(true)
    }, 300)
  }

  private cancelPendingRefresh(): void {
    if (this.refreshTimer === null) return

    window.clearTimeout(this.refreshTimer)
    this.refreshTimer = null
  }

  refresh(preserveRows = false): void {
    // A pending debounce has nothing left to do, and leaving it armed would make
    // the rows this render replaces look stale to the guard below.
    this.cancelPendingRefresh()
    const entries = this.source.entries()
    const topology = entries.every((entry) => entry.id !== undefined)
      ? JSON.stringify(
          entries.map(({ id, index, type, level }) => [id, index, type, level]),
        )
      : ''
    if (preserveRows && topology !== '' && topology === this.topology) {
      const byIndex = new Map(entries.map((entry) => [entry.index, entry]))
      const texts = new Map(
        Array.from(
          this.list.querySelectorAll<HTMLElement>('.pw-outline-text'),
          (text) => [
            Number(text.closest<HTMLElement>('.pw-outline-row')!.dataset.index),
            text,
          ],
        ),
      )
      const update = (nodes: OutlineNode[]): void => {
        for (const node of nodes) {
          const entry = byIndex.get(node.entry.index)!
          const text = texts.get(entry.index)
          if (text) {
            const label = entry.label || this.toolMeta(entry.type).title
            if (text.textContent !== label) text.textContent = label
            text.closest('button')!.title = label
            text.classList.toggle('pw-outline-text--type', entry.label === '')
          }
          node.entry = entry
          update(node.children)
        }
      }
      update(this.tree)
      return
    }
    this.topology = topology
    this.dragging?.finish()
    this.previewShortcut = null
    this.generation++

    const focused =
      document.activeElement instanceof HTMLElement &&
      this.list.contains(document.activeElement)
        ? document.activeElement.closest('.pw-outline-row')?.getAttribute('data-index')
        : null

    this.unitCount = entries.length
    this.tree = buildOutlineTree(entries)
    this.list.replaceChildren(...this.tree.map((node) => this.renderNode(node, 0)))
    this.updateCurrentLabel()

    if (focused != null) {
      this.list
        .querySelector<HTMLButtonElement>(`[data-index="${focused}"] .pw-outline-label`)
        ?.focus()
    }
  }

  /**
   * Guards every handler that edits through indices captured when its row
   * rendered. A rebuild since — the row's own previous click, or an edit in the
   * editor the debounce has not caught up with — renumbered the units, so those
   * indices name other blocks now: a second click on "delete the section" would
   * take the section that moved up into its place. Catch the rail up and drop
   * the action instead of editing by guesswork; the row the user meant is one
   * click away, correctly numbered.
   */
  private actsOnCurrentRender(renderedAt: number): boolean {
    // Editor.js batches change notifications. Recheck block identities even before a refresh is queued.
    if (this.refreshTimer !== null || this.topology !== '') this.refresh(true)

    return renderedAt === this.generation
  }

  private buildHead(): HTMLElement {
    const head = document.createElement('header')
    head.className = 'pw-outline-head'

    const title = document.createElement('span')
    title.className = 'pw-outline-title'
    title.textContent = this.labels.outline

    const collapse = this.iconButton(
      IconChevronLeft,
      this.labels.closeOutline ?? this.labels.outline,
      'pw-outline-toggle',
    )
    collapse.addEventListener('click', () => this.setCollapsed(true, true))

    head.append(title, collapse)
    return head
  }

  private initialCollapsed(): boolean {
    if (!this.wideScreen.matches) return true
    const stored = localStorage.getItem(COLLAPSE_STORAGE_KEY)
    return stored === '1'
  }

  private setCollapsed(collapsed: boolean, persist: boolean): void {
    this.root.classList.toggle('pw-outline--collapsed', collapsed)
    this.opener.hidden = !collapsed
    this.opener.setAttribute('aria-expanded', String(!collapsed))
    if (persist) localStorage.setItem(COLLAPSE_STORAGE_KEY, collapsed ? '1' : '0')
    this.syncLayout()
    if (collapsed && this.root.contains(document.activeElement)) this.opener.focus()
    if (!collapsed && persist) this.root.querySelector<HTMLButtonElement>('.pw-outline-toggle')?.focus()
  }

  /** An open rail takes layout space (body shift) so the form recenters beside it. */
  private syncLayout(): void {
    const open =
      !this.root.classList.contains('pw-outline--collapsed') &&
      !this.root.classList.contains('pw-outline--off')
    if (!open) this.findOpenMenu()?.hidePopover()
    document.body.classList.toggle('pw-outline-open', open)
  }

  /**
   * The mode manager hides the holder while a Monaco source view is open; the
   * panel follows that visibility to swap between the EditorJS source and the
   * Monaco one — no coupling back into the manager.
   */
  private followEditorVisibility(): void {
    const holder = document.getElementById(this.holderId)
    if (holder === null) return

    const follow = (): void => {
      this.swapSource(holder.style.display === 'none' ? this.currentMode() : null)
    }
    new MutationObserver(follow).observe(holder, {
      attributes: true,
      attributeFilter: ['style'],
    })
  }

  private followEditorFocus(signal: AbortSignal): void {
    const holder = document.getElementById(this.holderId)
    if (holder === null) return

    document.addEventListener('focusin', ({ target }) => {
      // Opening the outline moves focus to its close button, including on mobile.
      if (!(target instanceof Element) || this.root.contains(target) || target === this.opener) return

      const block = holder.contains(target) ? target.closest<HTMLElement>('.ce-block') : null
      this.focusedBlockId = block?.dataset.id ?? null
      this.updateCurrentLabel()
    }, { signal })
  }

  private updateCurrentLabel(): void {
    this.list.querySelector('.pw-outline-label[aria-current="true"]')?.removeAttribute('aria-current')
    if (this.focusedBlockId === null) return

    this.list.querySelector(`[data-block-id="${CSS.escape(this.focusedBlockId)}"]`)
      ?.setAttribute('aria-current', 'true')
  }

  /** data-editor of the bound field: 'markdown' | 'json', or null for EditorJS. */
  private currentMode(): string | null {
    return boundInputOf(this.holderId)?.getAttribute('data-editor') ?? null
  }

  private swapSource(mode: string | null): void {
    this.source.dispose?.()
    if (mode !== null) {
      this.focusedBlockId = null
      this.updateCurrentLabel()
    }
    const next = mode === null ? this.editorSource : (this.monacoSource?.(mode) ?? null)

    const off = next === null
    this.root.classList.toggle('pw-outline--off', off)
    this.opener.classList.toggle('pw-outline--off', off)
    this.syncLayout()
    if (next === null) return

    this.source = next
    next.bind?.(() => this.scheduleRefresh())
    this.scheduleRefresh()
  }

  private renderNode(node: OutlineNode, depth: number): HTMLLIElement {
    const item = document.createElement('li')
    item.className = 'pw-outline-item'

    const row = document.createElement('div')
    row.className = 'pw-outline-row'
    row.dataset.index = String(node.entry.index)
    row.style.setProperty('--pw-outline-depth', String(depth))
    if (node.entry.level !== null) {
      row.classList.add('pw-outline-row--header', `pw-outline-row--h${node.entry.level}`)
    }

    const folded = this.foldedSections.has(node.entry.index)
    row.append(
      node.children.length > 0 ? this.caretButton(node, folded) : this.caretSpacer(),
      this.labelButton(node),
      this.buildActions(node),
    )
    this.attachDropTarget(row, node, node.children.length > 0 && !folded)
    item.appendChild(row)

    if (node.children.length > 0 && !folded) {
      const children = document.createElement('ol')
      children.className = 'pw-outline-children'
      children.append(...node.children.map((child) => this.renderNode(child, depth + 1)))
      item.appendChild(children)
    }

    return item
  }

  private caretButton(node: OutlineNode, folded: boolean): HTMLButtonElement {
    const caret = this.iconButton(
      folded ? IconChevronRight : IconChevronDown,
      this.labels.toggleSection,
      'pw-outline-caret',
    )
    caret.setAttribute('aria-expanded', String(!folded))
    caret.addEventListener('click', () => {
      if (!this.foldedSections.delete(node.entry.index)) {
        this.foldedSections.add(node.entry.index)
      }
      this.refresh()
    })
    return caret
  }

  private caretSpacer(): HTMLSpanElement {
    const spacer = document.createElement('span')
    spacer.className = 'pw-outline-caret pw-outline-caret--none'
    return spacer
  }

  private labelButton(node: OutlineNode): HTMLButtonElement {
    const meta = this.toolMeta(node.entry.type)

    const icon = document.createElement('span')
    icon.className = 'pw-outline-icon'
    icon.innerHTML = meta.icon === '' ? FALLBACK_ICON : meta.icon

    const text = document.createElement('span')
    text.className = 'pw-outline-text'
    text.textContent = node.entry.label === '' ? meta.title : node.entry.label
    if (node.entry.label === '') text.classList.add('pw-outline-text--type')

    const button = document.createElement('button')
    button.type = 'button'
    button.className = 'pw-outline-label'
    if (node.entry.id !== undefined) button.dataset.blockId = node.entry.id
    button.title = text.textContent
    button.append(icon, text)
    const renderedAt = this.generation
    button.addEventListener('click', () => {
      this.source.navigateTo(node.entry)
      if (!this.wideScreen.matches) this.setCollapsed(true, false)
    })
    button.addEventListener('keydown', (event) =>
      this.moveByKeyboard(event, node, renderedAt),
    )
    return button
  }

  /** Alt+Arrow moves the block one row; Alt+Shift+Arrow its section (groups always whole). */
  private moveByKeyboard(
    event: KeyboardEvent,
    node: OutlineNode,
    renderedAt: number,
  ): void {
    if (!event.altKey || (event.key !== 'ArrowUp' && event.key !== 'ArrowDown')) return
    event.preventDefault()
    const wholeSpan =
      node.entry.type === GroupRegistry.START ||
      (event.shiftKey && node.entry.level !== null)
    const span = { start: node.entry.index, end: wholeSpan ? node.spanEnd : node.entry.index }
    this.moveByStep(span, event.key === 'ArrowUp', renderedAt, wholeSpan)
  }

  private moveByStep(
    span: DragSpan,
    up: boolean,
    renderedAt: number,
    wholeSpan = span.end > span.start,
  ): void {
    if (!this.actsOnCurrentRender(renderedAt)) return

    const to = keyboardDropIndex(this.tree, { span, up, wholeSpan }, this.foldedSections)
    if (to === null) return

    this.source.moveSpan(span.start, span.end, to)
    this.refresh()
    // Up, the span lands on its target; down, the units it cleared take its place.
    const landed = up ? to : to - (span.end - span.start + 1)
    this.list
      .querySelector<HTMLButtonElement>(`[data-index="${landed}"] .pw-outline-label`)
      ?.focus()
  }

  /** Plain arrows walk the list from label to label. */
  private attachListKeyboard(): void {
    this.list.addEventListener('keydown', (event) => {
      if (event.altKey || (event.key !== 'ArrowUp' && event.key !== 'ArrowDown')) return
      const labels = [...this.list.querySelectorAll<HTMLButtonElement>('.pw-outline-label')]
      const current = labels.indexOf(document.activeElement as HTMLButtonElement)
      if (current === -1) return
      event.preventDefault()
      labels[current + (event.key === 'ArrowDown' ? 1 : -1)]?.focus()
    })
  }

  private findOpenMenu(): HTMLElement | null {
    return this.root.querySelector('.pw-outline-menu:popover-open')
  }

  private followShortcut(signal: AbortSignal): void {
    const update = (event: KeyboardEvent): void => {
      if (event.key === 'Shift') this.previewShortcut?.(event.shiftKey)
    }
    window.addEventListener('keydown', update, { capture: true, signal })
    window.addEventListener('keyup', update, { capture: true, signal })
    window.addEventListener('blur', () => this.previewShortcut?.(false), { signal })
  }

  private buildActions(node: OutlineNode): HTMLElement {
    const actions = document.createElement('div')
    actions.className = 'pw-outline-actions'
    const menu = document.createElement('div')
    menu.className = 'pw-outline-menu'
    menu.popover = 'auto'

    const { index: start, level } = node.entry
    const isSection = level !== null && node.spanEnd > start
    const span = { start, end: node.spanEnd }
    const labels = this.labels
    const trigger = this.iconButton('⋯', labels.actions ?? labels.outline, 'pw-outline-trigger')
    const handle = this.menuButton('', IconMenuSmall)
    handle.className = 'pw-outline-handle'
    const trash = this.menuButton('', IconTrash)
    trash.className = 'pw-outline-trash'
    trigger.popoverTargetElement = menu
    handle.popoverTargetElement = menu
    handle.tabIndex = -1
    trash.tabIndex = -1
    trash.popoverTargetElement = menu
    trash.popoverTargetAction = 'hide'
    actions.append(handle, trash, trigger, menu)

    const up = this.menuButton(labels.moveUp ?? '↑', IconChevronUp)
    const down = this.menuButton(labels.moveDown ?? '↓', IconChevronDown)
    const removeLabel = document.createTextNode('')
    const remove = this.menuButton(removeLabel, IconTrash)
    remove.classList.add('pw-outline-remove')
    menu.append(up, down, remove)
    up.disabled = start === 0

    const renderedAt = this.generation
    up.addEventListener('click', () => this.moveByStep(span, true, renderedAt))
    down.addEventListener('click', () => this.moveByStep(span, false, renderedAt))
    const deleteTarget = (end: number): void => {
      if (!this.actsOnCurrentRender(renderedAt)) return
      if (isSection && end > start) {
        const question = labels.confirmDeleteSection ?? `${labels.deleteSection}?`
        if (!window.confirm(question)) return
      }
      this.source.deleteSpan(start, end)
      this.refresh()
    }
    remove.addEventListener('click', () => deleteTarget(span.end))
    trash.addEventListener('click', (event) => deleteTarget(isSection && event.shiftKey ? start : span.end))

    const targetLabels = (end: number): { move: string, remove: string } => {
      if (end > start) {
        return isSection
          ? { move: labels.moveSection, remove: `${labels.deleteSection}…` }
          : { move: labels.moveGroup, remove: labels.deleteGroup }
      }
      return level !== null
        ? { move: labels.moveHeading, remove: labels.deleteHeading }
        : { move: labels.moveBlock, remove: labels.deleteBlock }
    }

    const showTarget = (end: number): void => {
      const { move, remove } = targetLabels(end)
      actions.classList.toggle('pw-outline-actions--span', end > start)
      handle.title = move
      handle.setAttribute('aria-label', move)
      trash.title = remove
      trash.setAttribute('aria-label', remove)
    }

    const setTarget = (end: number): void => {
      span.end = end
      down.disabled = end === this.unitCount - 1
      removeLabel.data = targetLabels(end).remove
      if (!actions.classList.contains('pw-outline-actions--dragging')) showTarget(end)
    }

    if (isSection) {
      this.addScopeSelector(menu, (whole) => setTarget(whole ? node.spanEnd : start))
      const preview = (shift: boolean): void => showTarget(shift ? start : span.end)
      for (const button of [handle, trash]) {
        button.addEventListener('mouseenter', (event) => {
          if (this.dragging) return
          this.previewShortcut = preview
          preview(event.shiftKey)
        })
        button.addEventListener('mouseleave', () => {
          if (this.dragging) return
          this.previewShortcut = null
          preview(false)
        })
      }
    } else {
      setTarget(node.spanEnd)
    }
    this.attachDrag(handle, actions, span, isSection ? showTarget : undefined)
    return actions
  }

  private addScopeSelector(menu: HTMLElement, onSelect: (wholeSection: boolean) => void): void {
    const scopes = document.createElement('div')
    scopes.className = 'pw-outline-scopes'
    const whole = this.menuButton(this.labels.wholeSection ?? this.labels.moveSection)
    const heading = this.menuButton(this.labels.headingOnly ?? this.labels.moveHeading)
    scopes.append(whole, heading)
    menu.prepend(scopes)
    if (this.labels.shiftHint) {
      const hint = document.createElement('small')
      hint.className = 'pw-outline-shift-hint'
      hint.textContent = this.labels.shiftHint
      menu.append(hint)
    }

    const select = (wholeSection: boolean): void => {
      whole.setAttribute('aria-pressed', String(wholeSection))
      heading.setAttribute('aria-pressed', String(!wholeSection))
      onSelect(wholeSection)
    }
    select(true)
    whole.addEventListener('click', () => select(true))
    heading.addEventListener('click', () => select(false))
    menu.addEventListener('beforetoggle', (event) => {
      if (event.newState === 'closed') select(true)
    })
  }

  private menuButton(label: string | Text, icon = ''): HTMLButtonElement {
    const button = document.createElement('button')
    button.type = 'button'
    button.innerHTML = icon
    button.append(label)
    return button
  }

  private attachDrag(
    handle: HTMLButtonElement,
    actions: HTMLElement,
    span: DragSpan,
    showSection?: (end: number) => void,
  ): void {
    handle.draggable = true
    const renderedAt = this.generation
    handle.addEventListener('dragstart', (event) => {
      // Snapshot the menu choice, since closing it resets the row to its default.
      const selectedEnd = span.end
      const dragged = { ...span }
      actions.classList.add('pw-outline-actions--dragging')
      if (showSection) {
        const dragEnd = (shift: boolean): number => shift ? span.start : selectedEnd
        dragged.end = dragEnd(event.shiftKey)
        showSection(dragged.end)
        this.previewShortcut = (shift) => {
          const end = dragEnd(shift)
          if (dragged.end === end) return
          dragged.end = end
          showSection(end)
        }
      }
      this.dragging = {
        span: dragged,
        renderedAt,
        finish: () => {
          this.previewShortcut = null
          actions.classList.remove('pw-outline-actions--dragging')
          showSection?.(span.end)
          this.dragging = null
          this.clearDropIndicator()
        },
      }
      const row = handle.closest('.pw-outline-row')
      if (event.dataTransfer && row instanceof HTMLElement) {
        event.dataTransfer.effectAllowed = 'move'
        // Firefox starts no drag without data.
        event.dataTransfer.setData('text/plain', '')
        event.dataTransfer.setDragImage(row, 0, 0)
      }
    })
    handle.addEventListener('dragend', () => this.dragging?.finish())
  }

  private attachDropTarget(
    row: HTMLElement,
    node: OutlineNode,
    childrenVisible: boolean,
  ): void {
    row.addEventListener('dragover', (event) => {
      const below = this.isBelow(event, row)
      if (this.allowDrop(event, dropIndexFor(node, below, childrenVisible))) this.showDropIndicator(row, below)
    })
    row.addEventListener('dragleave', () => {
      row.classList.remove('pw-outline-drop--above', 'pw-outline-drop--below')
    })
    row.addEventListener('drop', (event) => {
      this.dropSpan(event, dropIndexFor(node, this.isBelow(event, row), childrenVisible))
    })
  }

  /** The list's own padding is the drop zone for "after everything". */
  private attachListDropTarget(): void {
    this.list.addEventListener('dragover', (event) => {
      if (event.target !== this.list || !this.allowDrop(event, this.unitCount)) return
      const lastRow = [...this.list.querySelectorAll<HTMLElement>('.pw-outline-row')].pop()
      if (lastRow !== undefined) this.showDropIndicator(lastRow, true)
    })
    this.list.addEventListener('drop', (event) => {
      if (event.target === this.list) this.dropSpan(event, this.unitCount)
    })
  }

  private allowDrop(event: DragEvent, to: number): boolean {
    if (!this.dragging) return false
    // Native dragging suppresses keyboard events. Check Shift again on dragover and drop.
    this.previewShortcut?.(event.shiftKey)
    if (!isActualMove(this.dragging.span, to)) {
      this.clearDropIndicator()
      return false
    }
    event.preventDefault()
    if (event.dataTransfer) event.dataTransfer.dropEffect = 'move'
    return true
  }

  private dropSpan(event: DragEvent, to: number): void {
    if (!this.dragging) return
    event.preventDefault()
    this.previewShortcut?.(event.shiftKey)
    const { span, renderedAt, finish } = this.dragging
    finish()
    if (!this.actsOnCurrentRender(renderedAt)) return
    if (!isActualMove(span, to)) return

    this.source.moveSpan(span.start, span.end, to)
    this.refresh()
  }

  private isBelow(event: DragEvent, row: HTMLElement): boolean {
    const rect = row.getBoundingClientRect()
    return event.clientY > rect.top + rect.height / 2
  }

  private showDropIndicator(row: HTMLElement, below: boolean): void {
    this.clearDropIndicator()
    row.classList.add(below ? 'pw-outline-drop--below' : 'pw-outline-drop--above')
  }

  private clearDropIndicator(): void {
    this.root
      .querySelectorAll('.pw-outline-drop--above, .pw-outline-drop--below')
      .forEach((row) => row.classList.remove('pw-outline-drop--above', 'pw-outline-drop--below'))
  }

  private iconButton(icon: string, label: string, className: string): HTMLButtonElement {
    const button = document.createElement('button')
    button.type = 'button'
    button.className = className
    button.innerHTML = icon
    button.title = label
    button.setAttribute('aria-label', label)
    return button
  }
}
