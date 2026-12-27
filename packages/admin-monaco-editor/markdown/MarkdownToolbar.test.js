import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('monaco-editor', () => ({
  KeyMod: { CtrlCmd: 1, Shift: 2, Alt: 4 },
  KeyCode: {},
}))

const { installMarkdownChrome } = await import('./MarkdownToolbar.js')
const controllers = []

// Only the element surface used during toolbar construction; browser tests cover its DOM and keyboard.
class Element extends EventTarget {
  children = []
  dataset = {}
  append(...children) { this.children.push(...children) }
  setAttribute() {}
  get firstChild() { return this.children[0] }
  get lastChild() { return this.children.at(-1) }
}

beforeEach(() => {
  vi.stubGlobal('document', Object.assign(new EventTarget(), {
    createElement: () => new Element(),
  }))
})

afterEach(() => {
  for (const controller of controllers.splice(0)) controller.abort()
  vi.unstubAllGlobals()
})

function editorWith(text, lines = 1) {
  let value = text
  let lineCount = lines
  let position = { lineNumber: 1, column: 1 }
  let contentChanged
  let cursorChanged
  const model = {
    getValue: vi.fn(() => value),
    getLineCount: () => lineCount,
  }
  const wrapper = document.createElement('div')
  const editor = {
    getModel: () => model,
    getPosition: () => position,
    getDomNode: () => wrapper,
    onDidChangeModelContent: (callback) => { contentChanged = callback },
    onDidChangeCursorPosition: (callback) => { cursorChanged = callback },
    addCommand: vi.fn(),
    addAction: vi.fn(),
  }
  const { status, controller } = installMarkdownChrome(editor, wrapper, vi.fn())
  controllers.push(controller)
  return {
    status,
    model,
    move: (lineNumber, column) => {
      position = { lineNumber, column }
      cursorChanged()
    },
    edit: (next, count = 1) => {
      value = next
      lineCount = count
      contentChanged()
    },
  }
}

describe('Markdown status', () => {
  it('initializes Unicode word counts, line count and caret position', () => {
    const { status } = editorWith("L’été, cœur et forêt.\nVoyage 2026 à Saint-Martin.", 2)
    expect(status.className).toBe('pw-md__status')
    expect(status.firstChild.textContent).toBe('8 words · 2 lines')
    expect(status.lastChild.textContent).toBe('1:1')
  })

  it('moves the caret without rereading an unchanged document', () => {
    const { status, model, move } = editorWith('A long document '.repeat(10_000), 100)
    model.getValue.mockClear()
    for (let line = 1; line <= 100; line++) move(line, 3)
    expect(model.getValue).not.toHaveBeenCalled()
    expect(status.lastChild.textContent).toBe('100:3')
    expect(status.firstChild.textContent).toBe('30000 words · 100 lines')
  })

  it('updates counts on edits, deletion and undo while preserving cursor updates', () => {
    const { status, model, move, edit } = editorWith('Original text')
    model.getValue.mockClear()
    edit('Nouveau texte\nTroisième mot', 2)
    move(2, 14)
    expect(model.getValue).toHaveBeenCalledTimes(1)
    expect(status.firstChild.textContent).toBe('4 words · 2 lines')
    expect(status.lastChild.textContent).toBe('2:14')
    edit('')
    expect(status.firstChild.textContent).toBe('0 words · 1 lines')
    edit('Original text')
    expect(status.firstChild.textContent).toBe('2 words · 1 lines')
  })
})

describe('Markdown toolbar', () => {
  function titles(editorText = '') {
    const created = []
    vi.stubGlobal('document', Object.assign(new EventTarget(), {
      createElement: () => {
        const element = new Element()
        created.push(element)
        return element
      },
    }))
    const { status } = editorWith(editorText)
    return { status, titles: created.map(({ title }) => title).filter(Boolean) }
  }

  it('is titled in English when the page publishes nothing', () => {
    const { titles: shown } = titles()
    expect(shown).toContain('Task (Alt+C)')
    expect(shown).toContain('Fullscreen')
    expect(shown).toContain('Markdown documentation')
  })

  it('is titled in the language of the user', () => {
    vi.stubGlobal('pwAdminLabels', {
      markdownTaskList: 'Liste de tâches',
      markdownFullscreen: 'Plein écran',
      markdownHelp: 'Documentation Markdown',
      markdownCounts: 'Mots : %words% · Lignes : %lines%',
    })
    const { status, titles: shown } = titles('Un deux')
    expect(shown).toContain('Liste de tâches')
    expect(shown).not.toContain('Task (Alt+C)')
    expect(shown).toContain('Plein écran')
    expect(shown).toContain('Documentation Markdown')
    expect(status.firstChild.textContent).toBe('Mots : 2 · Lignes : 1')
  })
})
