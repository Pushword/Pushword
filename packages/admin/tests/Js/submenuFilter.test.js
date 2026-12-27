// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { submenuFilter } from '../../src/Resources/assets/admin.submenuFilter.js'

afterEach(() => {
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

const item = (label, { link = '', state = '' } = {}) => `
  <li class="ea-sidebar-item ${state}">
    <a class="ea-sidebar-item-link ${link}" href="/"><span class="ea-sidebar-item-label">${label}</span></a>
    <span class="ea-sidebar-item-tooltip">${label}</span>
  </li>`

function menu(items) {
  document.body.innerHTML = `
    <nav id="main-menu"><li class="ea-sidebar-item has-submenu is-expanded">
      <ul class="ea-sidebar-submenu-items">${items.join('')}</ul>
    </li></nav>`
  submenuFilter()
  return document.querySelector('.submenu-filter input')
}

const shown = () =>
  [...document.querySelectorAll('.ea-sidebar-submenu-items > .ea-sidebar-item')]
    .filter(({ style }) => style.display !== 'none')
    .map((li) => li.querySelector('.ea-sidebar-item-label')?.textContent)

function type(input, value) {
  input.value = value
  input.dispatchEvent(new Event('input'))
}

const sites = ['a.tld', 'b.tld', 'De.a.tld', 'es.a.tld', 'c.tld']

describe('the filter of a host submenu', () => {
  it('comes first, in the language of the user, from six entries on', () => {
    expect(menu([...sites, 'd.tld'].map((site) => item(site))).placeholder).toBe('Filter…')

    vi.stubGlobal('pwAdminLabels', { filter: 'Filtrer…' })
    expect(menu(sites.map((site) => item(site)))).toBeNull()

    const input = menu([...sites, 'd.tld'].map((site) => item(site)))
    expect(input.placeholder).toBe('Filtrer…')
    expect(input.getAttribute('aria-label')).toBe('Filtrer…')
    expect(input.type).toBe('text')
    expect(document.querySelector('.ea-sidebar-submenu-items').firstElementChild).toBe(input.parentElement)
  })

  it('keeps the matching sites, whatever the case, and gives the others back once emptied', () => {
    const input = menu([...sites, 'd.tld'].map((site) => item(site)))

    type(input, 'DE.')
    expect(shown()).toEqual(['De.a.tld'])
    type(input, 'a.tld')
    expect(shown()).toEqual(['a.tld', 'De.a.tld', 'es.a.tld'])
    type(input, '')
    expect(shown()).toEqual([...sites, 'd.tld'])
  })

  it('leaves alone the entry of all the sites, the hidden one and one without a label', () => {
    const bare = '<li class="ea-sidebar-item"></li>'
    const input = menu([item('Liste', { link: 'd-none' }), item('Tous les sites', { link: 'pw-menu-all' }), ...sites.map((site) => item(site)), bare])

    type(input, 'b.tld')
    expect(shown()).toEqual(['Liste', 'Tous les sites', 'b.tld', undefined])
  })

  it('scrolls to the site being browsed, not to the hidden entry active with it', () => {
    vi.spyOn(Element.prototype, 'getBoundingClientRect').mockImplementation(function () {
      return { bottom: this.matches('ul') ? 300 : this.matches('.d-none') ? 900 : 420 }
    })
    menu([item('Liste', { link: 'd-none', state: 'is-active' }), ...sites.map((site) => item(site)), item('z.tld', { state: 'is-active' })])
    expect(document.querySelector('ul').scrollTop).toBe(120)

    menu([...sites, 'z.tld'].map((site) => item(site)))
    expect(document.querySelector('ul').scrollTop).toBe(0)
  })
})
