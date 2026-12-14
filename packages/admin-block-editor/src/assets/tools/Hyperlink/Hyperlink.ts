import SelectionUtils from './Selection'
import make from '../utils/make'
import { unwrapTag } from '../utils/inlineTag'
import { IconLink } from '@codexteam/icons'
import { API } from '@editorjs/editorjs'
import './Hyperlink.css'

import PageLinkSuggestions, { PageLink } from './PageLinkSuggestions'
import { isSafeLinkUrl } from './safeLinkUrl'
import { selectedLink } from './selectedLink'

interface HyperlinkNodes {
  wrapper: HTMLElement | null
  input: HTMLInputElement | null
  error: HTMLElement | null
  selectDesign: HTMLSelectElement | null
  selectRel: HTMLSelectElement | null
  targetBlank: HTMLElement | null
  button: HTMLButtonElement | null
  linkButton: HTMLButtonElement | null
  unlinkButton: HTMLButtonElement | null
}

declare global {
  interface Window {
    pagesUriList?: string[]
    pageLinkList?: PageLink[]
  }
}

export default class Hyperlink {
  static title = 'Link'

  private static readonly defaultDesigns: Record<string, string> = {
    Button: 'link-btn',
    'Button outline': 'link-btn-outline',
    Discreet: 'ninja',
  }

  /**
   * Label => rel value. `obfuscate` is Pushword's own: HtmlObfuscateLink matches
   * `rel="obfuscate"` exactly, so it cannot be combined with a real rel — one
   * value per link, which is what a select gives.
   */
  private static readonly defaultRels: Record<string, string> = {
    Obfuscate: 'obfuscate',
    nofollow: 'nofollow',
    'nofollow sponsored': 'nofollow sponsored',
    'nofollow ugc': 'nofollow ugc',
  }

  private api: API
  private availableDesigns: Record<string, string>
  private availableRels: Record<string, string>
  private showOptions: boolean

  private nodes: HyperlinkNodes = {
    wrapper: null,
    input: null,
    error: null,
    selectDesign: null,
    selectRel: null,
    targetBlank: null,
    button: null,
    linkButton: null,
    unlinkButton: null,
  }

  private inputOpened = false
  private anchorTag: HTMLElement | null = null
  private selection: SelectionUtils
  private suggestions?: PageLinkSuggestions

  constructor({
    api,
    config,
  }: {
    api: API
    config?: {
      availableDesigns?: Record<string, string>
      availableRels?: Record<string, string>
      /** false shows the address field alone: no new-tab switch, rel or style. */
      options?: boolean
    }
  }) {
    this.api = api
    this.availableDesigns = config?.availableDesigns ?? Hyperlink.defaultDesigns
    this.availableRels = config?.availableRels ?? Hyperlink.defaultRels
    this.showOptions = config?.options ?? true
    this.selection = new SelectionUtils()
  }

  render(): HTMLElement {
    this.nodes.button = document.createElement('button') as HTMLButtonElement
    this.nodes.button.type = 'button'
    this.nodes.button.classList.add(this.api.styles.inlineToolButton)
    this.nodes.button.innerHTML = IconLink
    return this.nodes.button
  }

  renderActions(): HTMLElement {
    this.nodes.input = make.element(
      'input',
      [this.api.styles.input, 'link-options__url'],
      {
        placeholder: 'https://...',
      },
    ) as HTMLInputElement

    const urlLabel = make.element('label', 'link-options__address') as HTMLLabelElement
    const labelText = make.element('span', 'link-options__label')
    labelText.textContent = this.api.i18n.t('Page or URL')
    urlLabel.append(labelText, this.nodes.input)
    const suggester = make.element('div', 'link-suggestions')
    this.suggestions = new PageLinkSuggestions(
      this.nodes.input,
      suggester,
      window.pageLinkList ??
        (window.pagesUriList ?? []).map((uri) => ({ uri, title: '' })),
      (label) => this.api.i18n.t(label),
    )

    urlLabel.htmlFor = this.nodes.input.id
    this.nodes.error = make.element('p', 'link-options__error')
    this.nodes.error.id = `${this.nodes.input.id}-error`
    this.nodes.error.setAttribute('role', 'alert')
    this.nodes.error.textContent = this.api.i18n.t('Enter a valid URL.')
    this.nodes.error.hidden = true
    this.nodes.input.setAttribute('aria-describedby', this.nodes.error.id)
    this.nodes.input.addEventListener('input', () => {
      if (this.nodes.input!.hasAttribute('aria-invalid')) this.validateUrl()
    })

    this.nodes.targetBlank = make.switchInput('targetBlank', this.api.i18n.t('New tab'))

    this.nodes.selectRel = this.buildSelect('None', this.availableRels)
    this.nodes.selectDesign = this.buildSelect('Text link', this.availableDesigns)

    const fields = make.element('div', 'link-options__fields')
    fields.append(
      this.nodes.targetBlank,
      this.buildField('Rel', this.nodes.selectRel),
      this.buildField('Style', this.nodes.selectDesign),
    )

    this.nodes.wrapper = make.element('div', 'link-options-wrapper')
    this.nodes.wrapper.append(urlLabel, this.nodes.error, suggester)
    // Built even when hidden: the fields mirror the edited link's target, rel and
    // class, so a link keeps them when only its address changes.
    if (this.showOptions) {
      this.nodes.wrapper.append(fields)
    }
    const actions = make.element('div', 'link-options__actions')
    const done = make.element('button', 'link-options__done', { type: 'button' })
    done.textContent = this.api.i18n.t('Done')
    done.addEventListener('click', () => this.applyLink())
    actions.append(done)
    this.nodes.wrapper.append(actions)

    this.nodes.wrapper.addEventListener('change', () => {
      this.updateLink()
    })

    this.nodes.wrapper.addEventListener('copy', async (e) => {
      await navigator.clipboard.write([
        new ClipboardItem({
          'text/html': new Blob([this.anchorTag?.outerHTML || ''], { type: 'text/html' }),
          'text/plain': new Blob([this.nodes.input!.value], { type: 'text/plain' }),
        }),
      ])
      e.preventDefault()
    })

    this.nodes.input!.addEventListener('keydown', (event) => {
      if (event.key === 'Enter' && !event.isComposing && event.keyCode !== 229) {
        event.preventDefault()
        event.stopPropagation()
        event.stopImmediatePropagation()
        this.applyLink()
      }
    })
    return this.nodes.wrapper
  }

  /**
   * A select whose blank first option names what "no value" gives, label =>
   * value. The field name itself belongs to the label, which stays on screen
   * once a value is picked — the blank option does not.
   */
  private buildSelect(
    emptyLabel: string,
    choices: Record<string, string>,
  ): HTMLSelectElement {
    const select = make.element('select', [
      this.api.styles.input,
      'link-options__select',
    ]) as HTMLSelectElement
    make.option(select, '', this.api.i18n.t(emptyLabel))

    for (const [label, value] of Object.entries(choices)) {
      make.option(select, value, this.api.i18n.t(label))
    }
    // happy-dom opens a fresh select on its first real option, browsers on the
    // empty one: say which, or a new link picks up a rel and a style.
    select.value = ''

    return select
  }

  /** Wraps a control in its label, which also places both in the panel grid. */
  private buildField(labelText: string, control: HTMLSelectElement): HTMLElement {
    const field = make.element('label', 'link-options__field')
    const label = make.element('span', 'link-options__label')
    label.textContent = this.api.i18n.t(labelText)
    field.append(label, control)

    return field
  }

  checkState(): boolean {
    if (!this.inputOpened) this.anchorTag = selectedLink()
    this.nodes.button?.classList.toggle(this.api.styles.inlineToolButtonActive, !!this.anchorTag)
    // Editor.js interprets true as a request to open the full link form.
    return this.inputOpened
  }

  surround(range: Range | null): void {
    if (!range) {
      this.toggleActions()
      return
    }

    if (this.inputOpened) this.selection.restore()

    const termWrapper = selectedLink()

    if (termWrapper) {
      this.edit(termWrapper)
      return
    }

    // Keep the range without changing block data until an address is committed.
    // A draft anchor or backColor highlight would become a phantom undo step.
    this.selection.save()
    this.openActions(true)
  }

  edit(anchor: HTMLElement): void {
    this.anchorTag = anchor
    this.selection.save()
    this.updateActionValues(anchor)
    this.openActions(true)
  }

  updateActionValues(anchorTag: HTMLElement): void {
    if (!this.nodes.input) return

    const hrefAttr = anchorTag.getAttribute('href')
    //this.nodes.input.value = hrefAttr ? hrefAttr : ''
    this.nodes.input.setAttribute('value', hrefAttr ? hrefAttr : '')
    if (document.activeElement !== this.nodes.input) this.suggestions?.close()

    this.selectValue(this.nodes.selectRel!, anchorTag.getAttribute('rel') ?? '')
    this.selectValue(this.nodes.selectDesign!, anchorTag.getAttribute('class') ?? '')

    const targetAttr = anchorTag.getAttribute('target')
    this.nodes.targetBlank!.querySelector('input')!.checked = !!targetAttr
  }

  /**
   * A value the list does not offer — hand-written, or left by another site's
   * config — becomes an option of its own, or selecting anything else would
   * silently drop it. One at a time: the previous link's stray value has no
   * business in this link's list.
   */
  private selectValue(select: HTMLSelectElement, value: string): void {
    select.querySelector('option[data-unlisted]')?.remove()

    const offered = Array.from(select.options).some((option) => option.value === value)
    if ('' !== value && !offered) {
      make.option(select, value, null, { 'data-unlisted': '' })
    }

    select.value = value
  }

  static get shortcut(): string {
    return 'CMD+K'
  }

  static get isInline(): boolean {
    return true
  }

  static get sanitize() {
    return {
      a: {
        href: true,
        title: true,
        target: true,
        rel: true,
        class: true,
      },
    }
  }

  /**
   * Editor.js calls this each time the inline toolbar closes: a click elsewhere,
   * Escape, or closeActions(). Removing an existing address leaves an empty
   * anchor to unwrap without pulling the caret back into the closed panel.
   */
  clear(): void {
    if (this.anchorTag && !this.anchorTag.hasAttribute('href')) {
      this.anchorTag.replaceWith(...this.anchorTag.childNodes)
    }
    this.anchorTag = null
    this.selection.savedSelectionRange = null
    this.inputOpened = false
    this.suggestions?.close()
  }

  toggleActions(): void {
    if (!this.inputOpened) {
      this.openActions(true)
    } else {
      this.closeActions()
    }
  }

  openActions(needFocus = false): void {
    this.nodes.wrapper!.style.display = 'block'
    if (needFocus) {
      this.nodes.input!.focus()
    }
    this.inputOpened = true
  }

  closeActions(): void {
    this.selection.restore()

    const value = this.nodes.input!.value || ''
    if (!value.trim()) this.unlink(this.anchorTag)
    this.inputOpened = false
    this.api.inlineToolbar.close()
  }

  private validateUrl(): boolean {
    const value = this.nodes.input!.value.trim()
    const valid = !value || isSafeLinkUrl(value)
    this.nodes.error!.hidden = valid
    if (valid) this.nodes.input!.removeAttribute('aria-invalid')
    else this.nodes.input!.setAttribute('aria-invalid', 'true')
    return valid
  }

  private applyLink(): void {
    if (!this.validateUrl()) {
      this.nodes.input!.focus()
      return
    }
    this.updateLink()
    this.closeActions()
  }

  updateLink(): HTMLElement | null {
    if (!this.validateUrl()) return null
    const href = this.nodes.input!.value.trim() || ''
    if (!this.anchorTag) {
      const range = this.selection.savedSelectionRange
      if (!range || !href) return null
      // Expanding the selection blurs the URL input and emits change. Assign
      // first so that reentrant updateLink() edits this anchor instead of nesting one.
      this.anchorTag = document.createElement('a')
      this.anchorTag.appendChild(range.extractContents())
      range.insertNode(this.anchorTag)
      this.api.selection.expandToTag(this.anchorTag)
      this.selection.save()
    }
    if (href) {
      this.anchorTag.setAttribute('href', href)
    } else {
      this.anchorTag.removeAttribute('href')
    }

    const target = this.nodes.targetBlank!.querySelector('input')!.checked ? '_blank' : ''
    if (target) {
      this.anchorTag.setAttribute('target', target)
    } else {
      this.anchorTag.removeAttribute('target')
    }

    const rel = this.nodes.selectRel!.value || ''
    if (rel) {
      this.anchorTag.setAttribute('rel', rel)
    } else {
      this.anchorTag.removeAttribute('rel')
    }

    const design = this.nodes.selectDesign!.value || ''
    if (design) {
      this.anchorTag.className = design
    } else {
      this.anchorTag.removeAttribute('class')
    }

    return this.anchorTag
  }

  /** Drop the link, keeping its text, with the caret after it. */
  unlink(termWrapper: HTMLElement | null): void {
    if (!termWrapper) return

    unwrapTag(this.api, termWrapper)?.collapseToEnd()
  }
}
