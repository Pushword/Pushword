import { BlockTuneData } from '@editorjs/editorjs/types/block-tunes/block-tune-data'
import { HyperlinkTuneData } from '../HyperlinkTune/HyperlinkTune'
import * as he from 'he'
import { jsonrepair } from 'jsonrepair'
import { loadScriptOnce } from './loadScript'

const autolinkPattern = /(?<!\\)<(?:(https?:\/\/[^<>"\s]+)|([a-z0-9.!#$%&'*+/=?^_`{|}~-]+@[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*))>/i
const htmlMarkup = /<!--[\s\S]*?-->|<[a-zA-Z/!?][^>"']*(?:(?:"[^"]*"|'[^']*')[^>"']*)*>/
const markdownLink = /(#?)\[([^\]]+)\]\(([^){]+?)(?:\s+"([^"]*)")?\)(?:\{([^}]+)\})?/
const inlineLinksAndTags = new RegExp(`${markdownLink.source}|${autolinkPattern.source}|${htmlMarkup.source}`, 'gi')
// Markers with whitespace just inside them remain visible. A single star
// between a word and punctuation cannot open italics, as in "2*/3*".
const asteriskStrong = /(\*{2,3})(?![\s*])((?:[^*]|\*(?!\*))+?)(?<!\s)\1/
const asteriskItalic = /(?:(?<![\p{L}\p{N}])\*|\*(?![\p{P}\p{S}]))(?![\s*])([^*]+)(?<!\s)\*/u
const asteriskEmphasis = new RegExp(`${asteriskStrong.source}|${asteriskItalic.source}`, 'gu')

function emailHref(address: string): string {
  return `mailto:${encodeURI(address).replace(/[?#&]/g, encodeURIComponent)}`
}

export interface BlockTuneDataPushword extends BlockTuneData {
  anchor?: string
  textAlign?: string
  class?: string
  linkTune?: HyperlinkTuneData
}
export interface MarkdownChunk {
  text: string
  /** 0-based line range of the chunk in the source, end inclusive. */
  startLine: number
  endLine: number
  /** The blank-line run that followed the chunk in the source; '' for the last one. */
  separatorAfter: string
}

/**
 * Utilitaires pour l'export Markdown
 */
export class MarkdownUtils {
  /**
   * Split markdown into its block chunks — the unit the editor round-trips on.
   * Chunk texts are byte-for-byte what the historical
   * `replace(/\n\s*\n+/g, '\n\n')` + `split('\n\n')` produced (the parser and
   * the outline panel MUST share this rule), with two exceptions. A blank line
   * inside a fenced code block does NOT split: splitting there handed the
   * editor half a fence, and a `## ` comment in the code then read as a real
   * heading — so the fence is atomic here, as it is to the renderer. Nor does
   * one followed by a line that still belongs to a list item (see
   * continuesListItem()).
   *
   * Each chunk keeps its line range in the source so chunk N maps back to
   * source lines, and the separator that followed it so a rewrite can put the
   * author's blank lines back instead of normalising them. Whitespace-only
   * input yields no chunk, mirroring the parser's empty-content guard.
   */
  static chunkMarkdown(markdown: string): MarkdownChunk[] {
    if (markdown.trim() === '') return []

    const fences = MarkdownUtils.fencedRanges(markdown)
    const insideFence = (index: number): boolean =>
      fences.some(([from, to]) => index >= from && index < to)

    const chunks: MarkdownChunk[] = []
    const separator = /\n\s*\n+/g
    let start = 0
    let startLine = 0
    const pushChunk = (end: number, separatorAfter: string): void => {
      const text = markdown.slice(start, end)
      chunks.push({
        text,
        startLine,
        endLine: startLine + MarkdownUtils.countLines(text),
        separatorAfter,
      })
    }

    let match: RegExpExecArray | null
    while ((match = separator.exec(markdown)) !== null) {
      if (insideFence(match.index)) continue
      const chunk = markdown.slice(start, match.index)
      const rest = markdown.slice(separator.lastIndex)
      if (MarkdownUtils.continuesListItem(chunk, rest)) continue

      pushChunk(match.index, match[0])
      startLine += MarkdownUtils.countLines(markdown.slice(start, separator.lastIndex))
      start = separator.lastIndex
    }
    pushChunk(markdown.length, '')

    return chunks
  }

  /**
   * Whether the text after a blank-line run still belongs to the list the chunk
   * opens: a line indented at least as deep as the first item's text continues
   * that list's items, whatever blank lines precede it — a sub-list of a "loose"
   * list, or a second paragraph in an item. Cut there, each indented item would
   * become a list of its own and, once edited, export back at the top level.
   */
  private static continuesListItem(chunk: string, rest: string): boolean {
    // The first item may sit under a block-attribute line.
    const [first = '', second = ''] = chunk.split('\n', 2)
    const itemLine = MarkdownUtils.startWithAttribute(first) ? second : first
    const item = /^( *)([-*+]|\d{1,9}[.)])( +)\S/.exec(itemLine)
    if (item === null) return false

    // Its text starts past the indent, the marker and the spaces after it.
    const textColumn = item[1]!.length + item[2]!.length + item[3]!.length
    const nextIndent = /^( *)\S/.exec(rest)?.[1]

    return nextIndent !== undefined && nextIndent.length >= textColumn
  }

  /**
   * Character ranges covered by fenced code blocks, `[from, to)` — `from` at the
   * opening fence's first character, `to` at the end of the closing fence line,
   * its newline excluded so the separator that follows the fence still splits.
   * An unclosed fence runs to the end of the document, which is what the
   * renderer does with it too. CommonMark rules: up to three spaces of indent,
   * a closing run at least as long as the opening one and nothing but space
   * after it, and no backtick in a backtick fence's info string.
   */
  private static fencedRanges(markdown: string): [number, number][] {
    const fence = /^ {0,3}(`{3,}|~{3,})(.*)$/
    const ranges: [number, number][] = []
    let open: { marker: string; from: number } | null = null
    let offset = 0

    for (const line of markdown.split('\n')) {
      const match = fence.exec(line)
      if (match !== null) {
        const marker = match[1]!
        const info = match[2]!
        if (open === null) {
          if (!(marker.startsWith('`') && info.includes('`'))) {
            open = { marker, from: offset }
          }
        } else if (
          marker[0] === open.marker[0] &&
          marker.length >= open.marker.length &&
          info.trim() === ''
        ) {
          ranges.push([open.from, offset + line.length])
          open = null
        }
      }
      offset += line.length + 1
    }
    if (open !== null) ranges.push([open.from, markdown.length])

    return ranges
  }

  /**
   * Rejoin chunk texts with the source's own separators, positionally: the Nth
   * gap keeps the Nth blank-line run the document had. A rail edit then leaves
   * the spacing it did not touch byte-identical instead of collapsing every
   * blank-line run to one.
   */
  static joinChunks(texts: string[], separators: string[]): string {
    return texts
      .map((text, index) => (index === 0 ? text : (separators[index - 1] ?? '\n\n') + text))
      .join('')
  }

  private static countLines(text: string): number {
    return (text.match(/\n/g) ?? []).length
  }
  static wrapWithLink(markdown: string, tunes: BlockTuneDataPushword): string {
    if (!tunes.linkTune) {
      return MarkdownUtils.addAttributes(markdown, tunes)
    }

    const linkTune: HyperlinkTuneData = tunes.linkTune

    if (!linkTune.url) {
      return markdown
    }

    let link = `[${markdown}](${linkTune.url}){`
    if (linkTune.targetBlank) {
      link += `target="_blank"`
    }
    link += `}`
    link = link.replace(/{}/g, '')

    if (linkTune.hideForBot) {
      link = '#' + link
    }
    return link
  }

  /**
   * The tunes as CommonMark attributes, one space-separated token each: an id
   * runs to the next space, so `#top.wide` would render as `id="top.wide"`.
   */
  static getAttributes(tunes: BlockTuneDataPushword): string {
    const attributes: string[] = []

    const anchor = tunes?.anchor
    if (anchor && anchor !== '') {
      attributes.push(`#${anchor}`)
    }

    const alignment = tunes?.textAlign
    if (alignment && alignment !== 'left') {
      const alignmentClass =
        alignment === 'center' ? 'text-center' : alignment === 'right' ? 'text-right' : ''
      if (alignmentClass) {
        attributes.push(`.${alignmentClass}`)
      }
    }

    const className = tunes?.class
    if (className && className !== '') {
      className
        .split(/\s+/)
        .filter((name) => name !== '')
        .forEach((name) => attributes.push(`.${name.replace(/^\./, '')}`))
    }

    return attributes.join(' ')
  }

  private static formatAttributes(tunes: BlockTuneDataPushword): string {
    return MarkdownUtils.getAttributes(tunes).replace(/\s+/g, ' ').trim()
  }

  static addAttributes(markdown: string, tunes: BlockTuneDataPushword): string {
    const attrs = MarkdownUtils.formatAttributes(tunes)
    if (attrs !== '') {
      return `{${attrs}}\n${markdown}`
    }
    return markdown
  }

  static addInlineAttributes(markdown: string, tunes: BlockTuneDataPushword): string {
    const attrs = MarkdownUtils.formatAttributes(tunes)
    if (attrs !== '') {
      const lines = markdown.split('\n')
      lines[0] = `${(lines[0] ?? '').trimEnd()} {${attrs}}`
      return lines.join('\n')
    }
    return markdown
  }

  /**
   * The class and anchor tunes as the last arguments of a Twig call, the
   * `$wrapperClass, $id` of card_list() and pages_list(): `, 'class', 'anchor'`,
   * cut after the last one set, '' when neither is.
   */
  static tuneArguments(tunes?: BlockTuneDataPushword): string {
    if (tunes?.anchor) {
      return `, ${MarkdownUtils.wrapInQuotes(tunes.class || '')}, ${MarkdownUtils.wrapInQuotes(tunes.anchor)}`
    }

    return tunes?.class ? `, ${MarkdownUtils.wrapInQuotes(tunes.class)}` : ''
  }

  /**
   * `tunes` with the class and anchor tuneArguments() wrote read back from
   * `args`; an empty one keeps what an attribute line set.
   */
  static parseTuneArguments(
    [className, anchor]: string[],
    tunes: BlockTuneDataPushword,
  ): BlockTuneDataPushword {
    const parsed = { ...tunes }
    if (className) parsed.class = className
    if (anchor) parsed.anchor = anchor

    return parsed
  }

  /** The lines of contenteditable HTML, cut at each `<br>` however it is spelled. */
  static htmlLines(html: string): string[] {
    return html.split(/<br\s*\/?>/i)
  }

  /** `lines` as a blockquote, an empty one as a bare `>`. */
  static toBlockquote(lines: string[]): string {
    return lines.map((line) => (line === '' ? '>' : `> ${line}`)).join('\n')
  }

  /** The lines of a blockquote without their `>` marker. */
  static fromBlockquote(lines: string[]): string[] {
    return lines.map((line) => line.replace(/^>[ \t]?/, ''))
  }

  static startWithAttribute(firstLine: string): boolean {
    const line = firstLine.trim()
    if (line.startsWith('{#') && (line.endsWith('#}') || !line.endsWith('}')))
      return false // it's a twig comment

    return (
      line.startsWith('{') &&
      line.endsWith('}') &&
      !line.startsWith('{{') &&
      !line.startsWith('{%')
    )
  }

  /** An anchor kept to the characters parseAttributes() reads back after a `#`. */
  static sanitizeAnchor(anchor: string): string {
    return anchor.replace(/[^a-z0-9_-]/gi, '')
  }

  static parseAttributes(attributeLine: string): BlockTuneDataPushword {
    const tunes: BlockTuneData = {}

    const anchorMatch = attributeLine.match(/#([a-zA-Z0-9_-]+)/) ?? attributeLine.match(/id=([a-zA-Z0-9_-]+)/)
    if (anchorMatch) {
      tunes.anchor = anchorMatch[1]
    }

    const alignmentMatch = attributeLine.match(/\.text-(left|center|right)/)
    if (alignmentMatch) {
      tunes.textAlign = alignmentMatch[1]
      attributeLine = attributeLine.replace(alignmentMatch[0], '')
    }

    // The class grammar of CommonMark's attributes: a dot, then up to the next
    // space, dot or brace, so `.md:grid-cols-2` stays whole. The tune holds the
    // names without their dot.
    const classNames = [...attributeLine.matchAll(/\.(-?[_a-zA-Z][^\s.}#]*)/g)].map(
      (match) => match[1]!,
    )
    if (classNames.length > 0) {
      tunes.class = classNames.join(' ')
    }

    return tunes
  }

  static retrieveMarkdownWithoutTunes(markdown: string): string {
    markdown = markdown.trim()
    const lines = markdown.split('\n')
    const firstLine = lines[0] ?? ''

    // Parse attributes if present
    if (MarkdownUtils.startWithAttribute(firstLine)) {
      lines[0] = ''
      return lines.join('\n').trim()
    }

    return markdown
  }

  static parseTunesFromMarkdown(markdown: string): {
    tunes: BlockTuneData
    markdown: string
  } {
    markdown = markdown.trim()
    const lines = markdown.split('\n')
    const firstLine = lines[0] ?? ''
    let tunes: BlockTuneData = {}

    // Parse attributes if present
    if (MarkdownUtils.startWithAttribute(firstLine)) {
      tunes = MarkdownUtils.parseAttributes(firstLine)
      lines[0] = ''
      markdown = lines.join('\n').trim()
    }

    return {
      tunes,
      markdown,
    }
  }

  // TODO : manage "ex" ~ "ample" or variable ?
  public static extractTwigFunctionProperties(
    funcName: string,
    markdown: string,
  ): string[] | null {
    const match = markdown.matchAll(/{{\s*([A-Za-z_]+)\((.*?)\)/g)
    if (!match) return null

    const matches = [...match]
    if (matches[0]?.[1] !== funcName) return null

    const argsString = matches[0]?.[0]?.substring(matches[0]?.[0]?.indexOf('(') + 1)
    return MarkdownUtils.extractTwigProperties(argsString)
  }

  static extractTwigProperties(argsString: string): null | string[] {
    const properties: string[] = []
    let current = ''
    let inQuote = false
    let quoteChar = ''
    let escaped = false

    for (const char of argsString) {
      // Arrêter si on trouve ')' en dehors des quotes
      if (char === ')' && !inQuote) {
        break
      }

      // - managed escaped quotes
      if (escaped) {
        // Ajouter le caractère échappé tel quel
        current += char === quoteChar ? char : '\\' + char
        escaped = false
        continue
      }

      if (char === '\\') {
        escaped = true
        continue
      }
      // - / managed escaped quotes

      if (['"', "'"].includes(char) && !inQuote) {
        // Début d'une chaîne quotée
        inQuote = true
        quoteChar = char
        continue
      }

      // Fin d'une chaîne quotée
      if (char === quoteChar && inQuote) {
        inQuote = false
        quoteChar = ''
        continue
      }

      if (!inQuote && ![' ', ','].includes(char)) {
        return null
        // throw new Error('Invalid twig function properties')
      }

      if (!inQuote && char === ',') {
        properties.push(current.trim())
        current = ''
        continue
      }

      current += char
    }

    properties.push(current.trim())

    return properties
  }

  /**
   * Parse a `snippet('name', { ...json... })` call.
   *
   * The first argument is a quoted snippet name; the optional second argument is
   * a JSON object of per-insertion params. Brace- and quote-aware so nested
   * objects/arrays and commas inside the JSON do not break parsing.
   */
  static extractSnippetCall(
    markdown: string,
  ): { name: string; params: Record<string, any> } | null {
    const open = markdown.match(/{{\s*snippet\s*\(/)
    if (!open || open.index === undefined) return null

    let i = markdown.indexOf('(', open.index) + 1
    while (i < markdown.length && /\s/.test(markdown[i] ?? '')) i++

    const quote = markdown[i]
    if (quote !== "'" && quote !== '"') return null
    i++

    let name = ''
    while (i < markdown.length && markdown[i] !== quote) {
      if (markdown[i] === '\\') {
        name += markdown[i + 1] ?? ''
        i += 2
        continue
      }
      name += markdown[i]
      i++
    }
    i++ // closing quote

    while (i < markdown.length && /\s/.test(markdown[i] ?? '')) i++

    let params: Record<string, any> = {}
    if (markdown[i] === ',') {
      i++
      while (i < markdown.length && /\s/.test(markdown[i] ?? '')) i++
      if (markdown[i] === '{') {
        params = MarkdownUtils.parseBalancedObject(markdown, i)
      }
    }

    return { name, params }
  }

  /**
   * Parse a block that is exactly one `{{ func(<json>, …) }}` call whose first
   * argument, optionally named (`images: {…}`), is a JSON object or array.
   * Bracket- and quote-aware, so a caption holding `}) }}` does not end the
   * call. `args` is the argument text after the JSON, its comma dropped:
   * `'class', 'anchor'`, `clickable: true`, or '' when there is none.
   */
  static extractJsonCall(
    func: string,
    markdown: string,
  ): { json: unknown; args: string } | null {
    const call = markdown.trim()
    const open = new RegExp(`^{{\\s*${func}\\(`).exec(call)
    if (open === null) return null

    const argsEnd = MarkdownUtils.balancedEnd(call, open[0].length - 1)
    if (argsEnd === null || !/^\s*}}$/.test(call.slice(argsEnd))) return null

    const argList = call.slice(open[0].length, argsEnd - 1)
    const jsonStart = /^\s*(?:[A-Za-z_]\w*:\s*)?(?=[{[])/.exec(argList)?.[0].length
    if (jsonStart === undefined) return null

    const jsonEnd = MarkdownUtils.balancedEnd(argList, jsonStart)! // the argument list is balanced
    const args = /^\s*(?:,\s*([\s\S]*?))?\s*$/.exec(argList.slice(jsonEnd))
    if (args === null) return null

    const json = MarkdownUtils.parseJson(argList.slice(jsonStart, jsonEnd))
    if (json === undefined) return null

    return { json, args: args[1] ?? '' }
  }

  /**
   * Read a brace-balanced object literal starting at `start` and JSON-parse it.
   * Tolerates single quotes / trailing commas via jsonrepair.
   */
  private static parseBalancedObject(input: string, start: number): Record<string, any> {
    const end = MarkdownUtils.balancedEnd(input, start)
    if (end === null) return {}

    const object = MarkdownUtils.parseJson(input.substring(start, end)) ?? {}

    return object as Record<string, any>
  }

  /**
   * The index just past the bracket closing the one at `start`, skipping
   * quoted strings; null when it never closes.
   */
  private static balancedEnd(input: string, start: number): number | null {
    let depth = 0
    for (let i = start; i < input.length; i++) {
      const char = input[i]!
      if (char === '"' || char === "'") {
        for (i++; i < input.length && input[i] !== char; i++) {
          if (input[i] === '\\') i++
        }
      } else if ('([{'.includes(char)) {
        depth++
      } else if (')]}'.includes(char)) {
        depth--
        if (depth === 0) return i + 1
      }
    }
    return null
  }

  /** JSON.parse, through jsonrepair when strict JSON fails; undefined when both do. */
  private static parseJson(raw: string): unknown {
    try {
      return JSON.parse(raw)
    } catch {
      try {
        return JSON.parse(jsonrepair(raw))
      } catch {
        return undefined
      }
    }
  }

  /**
   * Build a `snippet('name', {json})` Twig call. The params object is omitted
   * when empty so plain content snippets stay terse.
   */
  static buildSnippetCall(name: string, params: Record<string, any>): string {
    const keys = Object.keys(params || {})
    if (keys.length === 0) {
      return `{{ snippet(${MarkdownUtils.wrapInQuotes(name)}) }}`
    }
    return `{{ snippet(${MarkdownUtils.wrapInQuotes(name)}, ${JSON.stringify(params)}) }}`
  }

  /** True when the block is exactly a standalone snippet() call (not an inline mention). */
  static isSnippetBlock(markdown: string): boolean {
    const body = MarkdownUtils.retrieveMarkdownWithoutTunes(markdown).trim()
    if (!/^{{\s*snippet\s*\(/.test(body) || !/\)\s*}}$/.test(body)) return false
    return MarkdownUtils.extractSnippetCall(body) !== null
  }

  /**
   * Parse HTML attributes from a string and return them as a typed record
   */
  private static parseHtmlAttributes(attrString: string): Record<string, string> {
    const attrs: Record<string, string> = {}

    attrString.replace(
      /(\w+)\s*=\s*"([^"]*?)"/gi,
      (_match: string, key: string, value: string) => {
        attrs[key.toLowerCase()] = value
        return '' // required for .replace callback
      },
    )

    return attrs
  }

  private static convertAnchorToMarkdown(attrString: string, text: string): string {
    const attrs = MarkdownUtils.parseHtmlAttributes(attrString)
    const href = attrs.href || '#'
    const extras: string[] = []
    let obfuscate = false
    if (attrs.rel && attrs.rel === 'obfuscate') {
      obfuscate = true
    } else if (attrs.rel) extras.push(`rel="${attrs.rel}"`)
    if (attrs.target) extras.push(`target="${attrs.target}"`)
    if (attrs.class) extras.push(`class="${attrs.class}"`)
    const destination = attrs.title ? `${href} "${attrs.title}"` : href
    const attributeBlock = extras.length ? `{${extras.join(' ')}}` : ''

    return (obfuscate ? '#' : '') + `[${text}](${destination})${attributeBlock}`
  }

  static makeUrlRelative(text: string): string {
    const host = window.pageHost
    const baseUrl = window.location.origin
    if (host === '') return text

    const toReplace = [
      `"${baseUrl}/${host}/`,
      `"${baseUrl}/`,
      `"https://${host}/`,
      `"http://${host}/`,
      `"://${host}/`,
    ]

    toReplace.forEach((replaceStr) => {
      text = text.split(replaceStr).join('"/')
    })

    return text
  }

  /**
   * Structural cleanup of the HTML about to be converted back to markdown.
   * Typography (smart quotes, ellipsis, non-breaking spaces, ×, ™…) is
   * applied at render time by core's Typographer so sources stay plain —
   * see the post-decode normalization in convertInlineHtmlToMarkdown().
   */
  static fixer(text: string): string {
    text = MarkdownUtils.makeUrlRelative(text)

    // <code>/<pre> content is verbatim: the prose fixes below (&nbsp;,
    // space-before-punctuation, double-space collapse) would corrupt it.
    return text
      .split(/(<code(?:\s[^>]*)?>[\s\S]*?<\/code>|<pre(?:\s[^>]*)?>[\s\S]*?<\/pre>)/gi)
      .map((part, index) => (index % 2 === 1 ? part : MarkdownUtils.fixProse(part)))
      .join('')
  }

  private static fixProse(text: string): string {
    // Horizontal whitespace or soft hyphen. Line breaks stay out: the input
    // carries markdown hard breaks ("  \n") and nested list indentation.
    const space = '(?:[^\\S\\r\\n]|\\u00AD)'

    text = text
      .replace(/&nbsp;/gi, ' ')
      // Remove useless last space from inline tag
      .replace(/ <\/([a-z]+)>/gi, '</$1> ')
      // remove empty inline tag
      .replace(/ ?<(b|i|strong|em|span)> ?<\/(b|i|strong|em|span)> ?/gi, ' ')
      // remove empty inline tag
      .replace(/<(b|i|strong|em|span|a)\b[^>]*><\/\1>/gi, '')

    return MarkdownUtils.mapHtmlText(text, (prose) =>
      prose
        // NoSpaceBeforeComma: remove spaces before it, then ensure one after
        // it when more prose follows on the same line.
        .replace(new RegExp(`([^\\d\\s]+)${space}+,`, 'gmu'), '$1,')
        .replace(new RegExp(`([^\\d\\s]),${space}*(?=[^\\r\\n])`, 'gmu'), '$1, ')
        // NoSpaceBeforeDot. Requiring an existing following space avoids
        // changing domains, file names and abbreviations.
        .replace(new RegExp(`([^\\d\\s]+)${space}+\\.(?=${space})`, 'gmu'), '$1.')
        .replace(new RegExp(`([^\\d\\s])\\.${space}+(?=[^\\r\\n])`, 'gmu'), '$1. ')
        // Ampersand
        .replace(/ &amp; /gi, ' & ')
        // Remove soft hyphens
        .replace(/&shy;/g, '')
        // Remove double spaces, except a line's indentation and a hard break
        .replace(new RegExp(`(\\S)${space}{2,}(?!\\n)`, 'gmu'), '$1 '),
    )
  }

  private static mapHtmlText(text: string, transform: (prose: string) => string): string {
    return text
      .split(new RegExp(`(${htmlMarkup.source})`, 'g'))
      .map((part, index) => (index % 2 === 1 ? part : transform(part)))
      .join('')
  }

  static convertInlineHtmlToMarkdown(html: string, cleanup = true): string {
    // A plain autolink must keep its URL through prose cleanup and typography.
    const autolinks: string[] = []
    html = html.replace(/<a\s+href="([^"]*)">([^<]+)<\/a>/gi, (anchor, href, label) => {
      const autolink = `<${he.decode(label)}>`
      const match = autolinkPattern.exec(autolink)
      if (match?.[0] !== autolink) return anchor

      const destination = match[1] ?? emailHref(match[2]!)
      if (destination !== he.decode(href)) return anchor

      return `<!--\u0000${autolinks.push(autolink) - 1}\u0000-->`
    })
    if (cleanup) {
      html = MarkdownUtils.fixer(html)
    }
    // Decode HTML entities first (including numeric ones like &#10140;)
    html = he.decode(html)
    // Protect code before escaping literal stars in the editor's text nodes.
    html = html.replace(/<code(?: [^>]*)?>(.+?)<\/code>/gi, '`$1`')
    html = MarkdownUtils.escapeLiteralMarkdownText(html)

    // [\s\S]: a soft line break kept from the source may sit inside a tag.
    const markdown = html
      .replace(/<(b|strong|em|i|a[^>]*)> /gi, ' <$1>')
      .replace(/ <\/(b|strong|em|i|a[^>]*)>/gi, '</$1> ')
      .replace(/<(b|strong)(?: [^>]*)?>([\s\S]+?)<\/(b|strong)>/gi, '**$2**')
      .replace(/<(i|em)(?: [^>]*)?>([\s\S]+?)<\/(i|em)>/gi, '_$2_')
      .replace(/<s(?: [^>]*)?>([\s\S]+?)<\/s>/gi, '~~$1~~')
      .replace(/<sup(?: [^>]*)?>([\s\S]+?)<\/sup>/gi, '^$1^')
      .replace(/<sub(?: [^>]*)?>([\s\S]+?)<\/sub>/gi, '~$1~')
      .replace(/<u(?: [^>]*)?>([\s\S]+?)<\/u>/gi, '<u>$1</u>')
      .replace(/<small(?: [^>]*)?>([\s\S]+?)<\/small>/gi, '<small>$1</small>')
      .replace(/<mark(?: [^>]*)?>([\s\S]+?)<\/mark>/gi, '<mark>$1</mark>')
      // An anchor without attributes leads nowhere, whether pasted or left by a
      // link abandoned before Hyperlink.clear() unwrapped them: keep its text.
      // Ahead of the link rule, whose lazy match would end at a nested one's </a>.
      .replace(/<a>([\s\S]*?)<\/a>/gi, '$1')
      .replace(/<a\s+([^>]+)>([\s\S]+?)<\/a>/gi, (_match, attrString, text) =>
        MarkdownUtils.convertAnchorToMarkdown(attrString, text),
      )
      .replace(/<br\s*\/?>/gi, '\n') // Convert <br> to newlines
      .replace(/<div>/gi, '\n') // Convert <div> (line wraps in contenteditable) to newlines
      .replace(/<\/div>/gi, '')

    // Straighten AFTER the <code> conversion so code spans (converted
    // elements and literal backticks alike) keep their bytes.
    return MarkdownUtils.normalizeTypography(markdown)
      // eslint-disable-next-line no-control-regex -- The placeholder uses NUL delimiters absent from HTML.
      .replace(/<!--\u0000(\d+)\u0000-->/g, (_placeholder, index) => autolinks[Number(index)]!)
  }

  private static escapeLiteralMarkdownText(html: string): string {
    return MarkdownUtils.mapUnprotected(html, (text) =>
      MarkdownUtils.mapHtmlText(text, (prose) =>
        prose.replace(
          /(!\[[^\]]*\]\([^)]*\))|([\\*])/g,
          (match, image: string | undefined) => image ?? '\\' + match,
        ),
      ),
    )
  }

  /**
   * Normalize Unicode composition and straighten typographic quotes,
   * ellipsis and spaces so sources stay plain: typography is re-created at
   * render time by core's Typographer.
   * Same rules as PageFileSerializer::normalizeTypography() on flat export;
   * keep in sync. Dashes and multiplication/trademark/copyright signs stay:
   * the render does not re-create every author-typed one, so straightening
   * them would be lossy. Fenced code blocks and inline code spans keep
   * their bytes for the same reason: the Typographer never touches
   * pre/code, so a straightened code sample would render differently
   * forever. Twig tags keep theirs too: Twig runs on page bodies, and a
   * straightened apostrophe inside a single-quoted Twig string closes it.
   */
  static normalizeTypography(markdown: string): string {
    return MarkdownUtils.mapUnprotected(markdown, (text) => MarkdownUtils.straightenTypography(text))
  }

  /** Applies `transform` to the text between protected ranges. */
  private static mapUnprotected(
    markdown: string,
    transform: (text: string) => string,
    protect: (text: string) => string = (text) => text,
  ): string {
    let result = ''
    let cursor = 0
    for (const [from, to] of MarkdownUtils.protectedRanges(markdown)) {
      result += transform(markdown.slice(cursor, from)) + protect(markdown.slice(from, to))
      cursor = to
    }
    return result + transform(markdown.slice(cursor))
  }

  private static straightenTypography(text: string): string {
    return text
      .normalize('NFC')
      .replace(/[\u2018\u2019\u201A\u2039\u203A]/g, "'")
      .replace(/[\u00AB\u00BB\u201C\u201D\u201E]/g, '"')
      .replace(/\u2026/g, '...')
      .replace(/[\u00A0\u202F\u2009]/g, ' ')
      .replace(/[\u00AD\u200B\u2060\uFEFF]/g, '')
  }

  /**
   * Character ranges `[from, to)` that keep their bytes: code, then the Twig
   * tags in the prose between code ranges. Ordered, non-overlapping.
   */
  private static protectedRanges(markdown: string): [number, number][] {
    const ranges: [number, number][] = []
    let cursor = 0
    for (const [from, to] of MarkdownUtils.codeRanges(markdown)) {
      ranges.push(...MarkdownUtils.twigTags(markdown, cursor, from))
      ranges.push([from, to])
      cursor = to
    }
    ranges.push(...MarkdownUtils.twigTags(markdown, cursor, markdown.length))
    return ranges
  }

  /**
   * Twig `{{ }}` and `{% %}` tags in markdown[from, to). As in Twig's lexer,
   * a tag closes only outside string literals and brackets, so
   * `{{ f({a: {b: 1}}) }}` stays whole. An unclosed tag is prose; a tag
   * opening inside it still counts. Comments are left out: straightening one
   * changes nothing, and `{#id}` is a markdown attribute.
   */
  private static twigTags(markdown: string, from: number, to: number): [number, number][] {
    const tags: [number, number][] = []
    const opener = /\{[{%]/g
    opener.lastIndex = from
    let match: RegExpExecArray | null
    while ((match = opener.exec(markdown)) !== null && match.index < to) {
      const start = match.index
      const end = MarkdownUtils.twigTagEnd(markdown, start, to)
      if (end === null) {
        opener.lastIndex = start + 1
        continue
      }
      tags.push([start, end])
      opener.lastIndex = end
    }
    return tags
  }

  private static twigTagEnd(markdown: string, start: number, to: number): number | null {
    const closer = markdown[start + 1] === '{' ? '}}' : '%}'
    let depth = 0
    for (let i = start + 2; i < to; i++) {
      const char = markdown[i]!
      if (char === "'" || char === '"') {
        for (i++; i < to && markdown[i] !== char; i++) {
          if (markdown[i] === '\\') i++
        }
      } else if (depth === 0 && i + 2 <= to && markdown.startsWith(closer, i)) {
        return i + 2
      } else if ('([{'.includes(char)) {
        depth++
      } else if (')]}'.includes(char)) {
        depth--
      }
    }
    return null
  }

  /**
   * Character ranges covered by code, `[from, to)`: fenced blocks first,
   * then inline code spans in the prose between them. Ordered,
   * non-overlapping.
   */
  private static codeRanges(markdown: string): [number, number][] {
    const ranges: [number, number][] = []
    let cursor = 0
    for (const [from, to] of MarkdownUtils.fencedRanges(markdown)) {
      ranges.push(...MarkdownUtils.inlineCodeSpans(markdown, cursor, from))
      ranges.push([from, to])
      cursor = to
    }
    ranges.push(...MarkdownUtils.inlineCodeSpans(markdown, cursor, markdown.length))
    return ranges
  }

  /**
   * Inline code spans in markdown[from, to): a backtick run closed by the
   * next run of the same length (CommonMark), never across a blank line.
   */
  private static inlineCodeSpans(
    markdown: string,
    from: number,
    to: number,
  ): [number, number][] {
    const segment = markdown.slice(from, to)
    if (!segment.includes('`')) return []

    const runs = [...segment.matchAll(/`+/g)].map((match) => ({
      from: match.index!,
      length: match[0].length,
    }))
    const spans: [number, number][] = []
    let i = 0
    while (i < runs.length) {
      const run = runs[i]!
      let closed = false
      for (let j = i + 1; j < runs.length; j++) {
        const closer = runs[j]!
        const between = segment.slice(run.from + run.length, closer.from)
        if (/\n[ \t]*\n/.test(between)) break // the paragraph ended: the run is literal
        if (closer.length === run.length) {
          spans.push([from + run.from, from + closer.from + closer.length])
          i = j + 1 // runs up to the closer belong to the span
          closed = true
          break
        }
      }
      if (!closed) i++
    }
    return spans
  }

  private static anchorOpeningTag(
    href: string,
    title: string | undefined,
    attrsString: string | undefined,
    isObfuscated: boolean,
  ): string {
    const attributes = [`href="${href}"`]
    if (title !== undefined) attributes.push(`title="${title}"`)
    if (isObfuscated) attributes.push('rel="obfuscate"')
    if (attrsString) {
      const classes: string[] = []
      // Read whole attribute values first: a dot inside one is not a class shorthand.
      const extras = attrsString.replace(
        /([\w:-]+)\s*=\s*("[^"]*"|'[^']*'|[^\s]+)|\.(-?[_a-z][^\s.}]*)/gi,
        (
          attribute: string,
          name: string | undefined,
          value: string | undefined,
          className: string | undefined,
        ) => {
          if (className !== undefined) {
            classes.push(className)
            return ''
          }
          if (name?.toLowerCase() === 'class') {
            classes.push(he.decode(value!.replace(/^["']|["']$/g, '')))
            return ''
          }
          return attribute
        },
      ).trim()
      if (extras) attributes.push(extras)
      if (classes.length) attributes.push(`class="${he.escape(classes.join(' '))}"`)
    }

    return `<a ${attributes.join(' ')}>`
  }

  static startsWithAutolink(markdown: string): boolean {
    return markdown.search(autolinkPattern) === 0
  }

  static containsAutolink(markdown: string): boolean {
    return MarkdownUtils.convertAutolinksToHtml(markdown) !== markdown
  }

  static convertAutolinksToHtml(markdown: string): string {
    if (!autolinkPattern.test(markdown)) return markdown

    return MarkdownUtils.mapUnprotected(markdown, (text) => MarkdownUtils.renderInlineLinks(text, (link) => link))
  }

  private static renderInlineLinks(
    markdown: string,
    renderAutolink: (link: string) => string,
    renderMarkdownLink?: (openingTag: string, text: string) => string,
  ): string {
    return markdown.replace(inlineLinksAndTags, (markup, hash, text, href, title, attrs, url, email) => {
      if (url !== undefined || email !== undefined) {
        const destination = url ?? emailHref(email)
        return renderAutolink(`<a href="${he.escape(destination)}">${he.escape(url ?? email)}</a>`)
      }
      if (href === undefined || renderMarkdownLink === undefined) return markup
      return renderMarkdownLink(MarkdownUtils.anchorOpeningTag(href, title, attrs, hash === '#'), text)
    })
  }

  /**
   * Code spans, images and link tags are held out while emphasis is converted:
   * an underscore in a URL, an alt or a code span must not open an <i>. An
   * image stays markdown text: the Image block owns images, and a paragraph
   * that carries one keeps it byte for byte. As in CommonMark, `_` only opens
   * or closes emphasis at a word boundary, and a line break is soft (a space,
   * kept as a newline) unless two trailing spaces or a backslash make it a
   * hard break (<br>).
   */
  static convertInlineMarkdownToHtml(markdown: string): string {
    const held: string[] = []
    const hold = (html: string): string => `\u0000${held.push(html) - 1}\u0000`
    const restore = (text: string): string =>
      // eslint-disable-next-line no-control-regex -- NUL is the delimiter hold() writes, chosen because page text does not contain it.
      text.replace(/\u0000(\d+)\u0000/g, (_match, index: string) => restore(held[Number(index)] ?? ''))

    // Images before code spans: backticks in an alt stay text, and a code span
    // around an image still gets it back because restore() recurses.
    const withCodeAndImagesHeld = markdown
      .replace(/!\[[^\]]*\]\([^)]*\)/g, (image) => hold(image))
      .replace(/`(.+?)`/g, (_match, code: string) => hold(`<code class="inline-code">${code}</code>`))
    const withoutLiterals = MarkdownUtils.mapUnprotected(
      withCodeAndImagesHeld,
      // A literal star must stay out of the emphasis rules; paired backslashes
      // consume each other so only an odd backslash run escapes the star.
      (text) => text.replace(/\\([\\*])/g, (_match, literal: string) => hold(literal)),
      hold,
    )

    const html = MarkdownUtils.renderInlineLinks(
      withoutLiterals, hold, (openingTag, text) => hold(openingTag) + text + hold('</a>'),
    )
      .replace(new RegExp(htmlMarkup.source, 'g'), hold)
      .replace(asteriskEmphasis, (_match, delimiter: string, strong: string, italic: string | undefined) => {
        if (italic !== undefined) return `<i>${italic}</i>`
        if (delimiter.length === 2) return `<b>${strong}</b>`
        return `<b><i>${strong}</i></b>`
      })
      .replace(/(?<![\p{L}\p{N}_])_(?!\s)([\s\S]+?)(?<!\s)_(?![\p{L}\p{N}_])/gu, '<i>$1</i>')
      .replace(/~~([\s\S]+?)~~/g, '<s class="cdx-strikethrough">$1</s>')
      .replace(/(?: {2,}|\\)\n/g, '<br>')

    return restore(html)
  }

  private static async loadPrettier(): Promise<{ prettier: any; plugin: any }> {
    await Promise.all([
      loadScriptOnce('/bundles/pushwordadminblockeditor/prettier/standalone.js'),
      loadScriptOnce('/bundles/pushwordadminblockeditor/prettier/markdown.js'),
    ])
    return {
      prettier: (window as any).prettier,
      plugin: (window as any).prettierPlugins?.markdown,
    }
  }

  /**
   * Formate le contenu Markdown avec Prettier
   */
  public static async formatMarkdownWithPrettier(
    markdownContent: string,
  ): Promise<string> {
    try {
      const { prettier, plugin } = await MarkdownUtils.loadPrettier()

      const formatted = await prettier.format(markdownContent, {
        parser: 'markdown',
        plugins: [plugin],
        proseWrap: 'preserve',
        tabWidth: 2,
        useTabs: false,
      })

      return formatted.trim()
    } catch {
      console.error('Erreur lors du formatage Prettier du Markdown', {
        content: markdownContent,
      })

      return markdownContent
    }
  }

  public static wrapInQuotes(text: string): string {
    const escaped = text.replace(/\\/g, '\\\\')
    if (!text.includes("'")) return "'" + escaped + "'"

    return `"${escaped.replace(/"/g, '\\"')}"`
  }
}

export function e(text: string): string {
  return MarkdownUtils.wrapInQuotes(text)
}
