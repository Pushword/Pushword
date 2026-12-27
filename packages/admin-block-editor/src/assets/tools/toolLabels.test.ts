import { afterEach, describe, expect, it, vi } from 'vitest'
import type { API } from '@editorjs/editorjs'
import Attaches from './Attaches/Attaches'
import CardList from './CardList/CardList'
import Embed from './Embed/Embed'
import Gallery from './Gallery/Gallery'
import GroupEnd from './Group/GroupEnd'
import GroupStart from './Group/GroupStart'
import Image from './Image/Image'
import Notice from './Notice/Notice'
import PagesList from './PagesList/PagesList'
import Quiz from './Quiz/Quiz'
import Snippet from './Snippet/Snippet'

// The list of pages asks the server for its preview as soon as it is drawn.
vi.mock('@codexteam/ajax', () => ({
  default: { contentType: { JSON: 'json' }, post: () => new Promise(() => {}) },
}))

/**
 * Every word a tool draws goes through `api.i18n`: the double below puts it in
 * brackets, so whatever stays out of them reads in English for every editor.
 * `EditorJsMessagesTest` checks the other half, that each one has a translation.
 */
const api = {
  blocks: { getBlockByElement: () => null },
  i18n: { t: (text: string) => `⟦${text}⟧` },
  notifier: { show: () => {} },
  styles: { block: 'cdx-block', input: 'cdx-input', loader: 'cdx-loader' },
} as unknown as API

const answers = [{ a: '1', correct: true, w: { x: 1 } }, { a: '2' }]
const questions = [{ q: '3', answers }]

const TOOLS: Array<[string, () => { render(): HTMLElement }]> = [
  ['a quiz', () => new Quiz({ data: { questions, results: [{ min: 0, msg: '4' }] }, api, readOnly: false } as never)],
  ['a quiz with levels', () => new Quiz({ data: { levels: [{ difficulty: '5', questions }] }, api, readOnly: false } as never)],
  ['a personality test', () => new Quiz({
    data: { mode: 'profile', profiles: { x: { title: '6' }, y: {} }, questions }, api, readOnly: false,
  } as never)],
  ['a personality test without profiles', () => new Quiz({ data: { mode: 'profile', questions }, api, readOnly: false } as never)],
  ['an assessment', () => new Quiz({
    data: { mode: 'assessment', questions: [{ q: '3', answers: [{ a: '1', value: 10 }] }] }, api, readOnly: false,
  } as never)],
  ['a list of cards', () => new CardList({ data: { items: [{ page: '7' }, { title: '8' }] }, api, readOnly: false } as never)],
  ['a list of pages', () => new PagesList({ data: {}, api, readOnly: false, config: { preview: '' } } as never)],
  ['a file', () => new Attaches({ data: {}, api, readOnly: false, config: {}, block: {} } as never)],
  ['a video', () => new Embed({ data: {}, api, readOnly: false, config: {} } as never)],
  ['a gallery', () => new Gallery({ data: {}, api, readOnly: false, config: {} } as never)],
  ['the start of a group', () => new GroupStart({ data: {}, api, readOnly: false, block: {} } as never)],
  ['the end of a group', () => new GroupEnd({ data: {}, api, readOnly: false, block: {} } as never)],
  ['an image', () => new Image({ data: {}, api, readOnly: false, config: {} } as never)],
  ['a notice', () => new Notice({ data: {}, api, readOnly: false } as never)],
  ['a snippet', () => new Snippet({ data: {}, api, readOnly: false, config: {} } as never)],
]

function texts(root: HTMLElement): string[] {
  const found: string[] = []
  const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT)
  while (walker.nextNode()) {
    if (!walker.currentNode.parentElement?.closest('svg, style')) found.push(walker.currentNode.textContent ?? '')
  }
  for (const element of [root, ...root.querySelectorAll('*')]) {
    for (const name of ['aria-label', 'data-placeholder', 'placeholder', 'title']) {
      found.push(element.getAttribute(name) ?? '')
    }
  }
  return found.map((text) => text.trim()).filter((text) => '' !== text)
}

afterEach(() => vi.unstubAllGlobals())

describe('the labels of a tool', () => {
  it.each(TOOLS)('are all translated in %s', (_name, create) => {
    vi.stubGlobal('pagesUriList', [])
    const shown = texts(create().render())

    expect(shown.some((text) => text.includes('⟦'))).toBe(true)
    expect(shown.filter((text) => /\p{L}{2}/u.test(text.replace(/⟦[^⟧]*⟧/g, '')))).toEqual([])
  })
})
