// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { label } from '../../src/Resources/assets/admin.labels.js'
import { initMediaLicense } from '../../src/Resources/assets/admin.mediaLicense.js'
import { Suggest } from '../../src/Resources/assets/suggest.js'

afterEach(() => vi.unstubAllGlobals())

describe('label', () => {
  it('reads the text published for the user', () => {
    vi.stubGlobal('pwAdminLabels', { saved: 'Enregistré' })
    expect(label('saved', 'Saved')).toBe('Enregistré')
  })

  it.each([[undefined], [{}]])('falls back to English when the page publishes %o', (labels) => {
    vi.stubGlobal('pwAdminLabels', labels)
    expect(label('saved', 'Saved')).toBe('Saved')
  })

  it('fills every parameter, zero and dollar signs included', () => {
    expect(label('x', '%a% of %b%, %a%', { a: 0, b: "$&$'" })).toBe("0 of $&$', 0")
  })
})

describe('the license buttons', () => {
  function open(state) {
    document.body.innerHTML = `
      <fieldset class="form-fieldset"><div class="form-fieldset-body">
        <input data-pw-license-field="license" data-pw-license-state="${state}" data-pw-license-seed-license="CC" value="x">
      </div></fieldset>`
    initMediaLicense()
    return [...document.querySelectorAll('p, button')].map(({ textContent }) => textContent)
  }

  it('speak the language of the user', () => {
    vi.stubGlobal('pwAdminLabels', {
      licenseApply: 'Appliquer la licence du site',
      licenseClear: 'Vider la licence',
      licenseThirdParty: 'Ce fichier crédite quelqu’un d’autre.',
    })
    const text = open('thirdParty')
    expect(text).toContain('Ce fichier crédite quelqu’un d’autre.')
    expect(text).toContain('Appliquer la licence du site')
    expect(text).toContain('Vider la licence')
  })

  it('only explain a file that credits somebody else', () => {
    vi.stubGlobal('pwAdminLabels', { licenseThirdParty: 'Ce fichier crédite quelqu’un d’autre.' })
    expect(open('site')).toEqual(['Apply the site license', 'Clear the license'])
  })
})

describe('the suggestions announced to a screen reader', () => {
  function announce(...count) {
    document.body.innerHTML = '<input id="q"><div id="area"></div>'
    const suggest = Object.create(Suggest.Local.prototype)
    suggest.suggestArea = document.getElementById('area')
    suggest._announceResults(...count)
    return document.querySelector('[aria-live]').textContent
  }

  it('are counted in the language of the user', () => {
    vi.stubGlobal('pwAdminLabels', { noSuggestion: 'Aucune suggestion', suggestions: 'Suggestions : %count%' })
    expect(announce(0)).toBe('Aucune suggestion')
    expect(announce(3)).toBe('Suggestions : 3')
  })
})
