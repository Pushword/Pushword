import ParagraphTool from '@editorjs/paragraph'
import { MarkdownUtils } from '../utils/MarkdownUtils'
import { BlockToolData, API } from '@editorjs/editorjs'
import { BlockTuneData } from '@editorjs/editorjs/types/block-tunes/block-tune-data'

export interface ParagraphData extends BlockToolData {
  text?: string
}

export default class Paragraph extends ParagraphTool {
  save(content: HTMLDivElement): { text: string } {
    const data = super.save(content)
    // Firefox leaves a caret placeholder after cutting all text. It is empty.
    if (data.text === '<br>') data.text = ''
    return data
  }

  static async exportToMarkdown(
    data: ParagraphData,
    tunes: BlockTuneData,
  ): Promise<string> {
    if (!data || !data.text) {
      return ''
    }

    // 2 spaces = <br> in markdown; a bare newline stays soft
    let markdown = MarkdownUtils.htmlLines(
      data.text.replace(/(&nbsp;| |\u00A0)+ */g, ' '),
    ).join('  \n')
    markdown = MarkdownUtils.convertInlineHtmlToMarkdown(markdown)
    const formattedMarkdown = await MarkdownUtils.formatMarkdownWithPrettier(markdown)
    return MarkdownUtils.addAttributes(formattedMarkdown, tunes)
  }

  static importFromMarkdown(editor: API, markdown: string): void {
    const result = MarkdownUtils.parseTunesFromMarkdown(markdown)
    const tunes: BlockTuneData = result.tunes

    // A soft line break stays a newline: shown as the space the site renders,
    // and written back as the line break it was.
    const block = editor.blocks.insert('paragraph')
    editor.blocks.update(
      block.id,
      {
        text: MarkdownUtils.convertInlineMarkdownToHtml(result.markdown),
      },
      tunes,
    )
  }

  static isItMarkdownExported(markdown: string): boolean {
    const trimmed = markdown.trim()

    // These inline tools export HTML because Markdown has no equivalent.
    if (/^<(?:mark|small)>/i.test(trimmed)) return true
    if (MarkdownUtils.startsWithWebAutolink(trimmed)) return true

    // starts with '<' = probably html
    // starts with '{' = probably twig function
    // starts with '-->' = probably a hack to comment close a previously opened comment
    // starts with '#}' = same
    const isProbablyNotMarkdown = ['<', '{', '-->', '#}'].some((prefix) => trimmed.startsWith(prefix))

    // Return true only if it doesn't start with those patterns
    return !isProbablyNotMarkdown
  }
}
