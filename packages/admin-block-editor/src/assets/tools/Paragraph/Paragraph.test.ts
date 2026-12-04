import { describe, it, expect, beforeEach, vi } from 'vitest'
import Paragraph from './Paragraph'
import { MarkdownUtils } from '../utils/MarkdownUtils'

describe('Paragraph.isItMarkdownExported', () => {
  it('claims a standalone web autolink while leaving HTML blocks to their tools', () => {
    expect(Paragraph.isItMarkdownExported('  <https://example.test/activities>')).toBe(true)
    expect(Paragraph.isItMarkdownExported('<bookings@example.test>')).toBe(true)
    expect(Paragraph.isItMarkdownExported('<div><https://example.test/activities></div>')).toBe(false)
  })
})

describe('Paragraph.save', () => {
  it.each([
    ['<br>', ''],
    ['', ''],
    ['Text<br>', 'Text<br>'],
    ['<br><br>', '<br><br>'],
  ])('saves %s without creating history for a browser caret placeholder', (html, expected) => {
    const content = document.createElement('div')
    content.innerHTML = html
    expect(Paragraph.prototype.save(content)).toEqual({ text: expected })
  })
})

describe('Paragraph.exportToMarkdown', () => {
  beforeEach(() => {
    vi.spyOn(MarkdownUtils, 'formatMarkdownWithPrettier').mockImplementation(
      async (markdown) => markdown,
    )
  })

  it('writes a <br> as a markdown hard break', async () => {
    const markdown = await Paragraph.exportToMarkdown(
      { text: 'Transfert au bateau. <br>Vers 18h : cocktail' },
      {},
    )

    expect(markdown.trim()).toBe('Transfert au bateau.  \nVers 18h : cocktail')
  })

  it.each(['<br/>', '<br />', '<BR>'])('writes a %s as a hard break too', async (br) => {
    const markdown = await Paragraph.exportToMarkdown({ text: `un${br}deux` }, {})

    expect(markdown.trim()).toBe('un  \ndeux')
  })
})
