// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { initAutomationRecipients, initCampaignDesigns, initEmailPreview, initNewsletterDelays, initNewsletterIndexes, initNewsletterVariables, initSmsCounters, numberNewNewsletterStep } from '../../../newsletter/src/Resources/public/admin.js'

it('refreshes an open automation preview when the postal address setting changes', async () => {
  vi.useFakeTimers()
  const fetchPreview = vi.fn(async () => ({ ok: true, json: async () => ({ html: 'Preview' }) }))
  vi.stubGlobal('fetch', fetchPreview)
  document.body.innerHTML = `<form>
    <input name="Automation[audience]" value="1">
    <input name="Automation[omitPostalAddress]" type="checkbox" value="1">
    <details class="pw-step"><div data-pw-email-preview data-preview-kind="automation" data-preview-step="0" data-preview-url="/automation-preview">
      <input name="Automation[steps][0][sequenceNumber]" value="2">
      <input name="Automation[steps][0][subject]" value="Welcome">
      <textarea name="Automation[steps][0][bodyMarkdown]">Hello!</textarea>
      <iframe></iframe><span data-preview-status></span><button data-preview-retry></button>
    </div></details>
  </form>`

  try {
    initEmailPreview()
    await vi.advanceTimersByTimeAsync(250)
    expect(fetchPreview).not.toHaveBeenCalled()
    const step = document.querySelector('details')
    step.open = true
    step.dispatchEvent(new Event('toggle'))
    await vi.advanceTimersByTimeAsync(250)
    const data = fetchPreview.mock.lastCall[1].body
    expect(data.get('Automation[steps][0][sequenceNumber]')).toBe('2')
    expect(data.get('Automation[steps][0][subject]')).toBe('Welcome')
    expect(data.get('Automation[steps][0][bodyMarkdown]')).toBe('Hello!')
    expect(data.has('Automation[omitPostalAddress]')).toBe(false)

    const checkbox = document.querySelector('[type="checkbox"]')
    checkbox.click()
    await vi.advanceTimersByTimeAsync(250)
    expect(fetchPreview.mock.lastCall[1].body.get('Automation[omitPostalAddress]')).toBe('1')
  } finally {
    document.body.innerHTML = ''
    vi.unstubAllGlobals()
    vi.useRealTimers()
  }
})

it('previews the layout picked for one automation email and names the inherited one', async () => {
  vi.useFakeTimers()
  const fetchPreview = vi.fn(async () => ({ ok: true, json: async () => ({ html: 'Preview', inheritedDesign: 'Framed (audience)', designUrl: '/audience/1/design' }) }))
  vi.stubGlobal('fetch', fetchPreview)
  document.body.innerHTML = `<form>
    <input name="Automation[audience]" value="1">
    <details class="pw-step" open><div data-pw-email-preview data-preview-kind="automation" data-preview-step="0" data-preview-url="/automation-preview">
      <select name="Automation[steps][0][emailLayout]" data-preview-layout><option value="">Inherit</option><option value="personal">Personal</option><option value="twig:brand">Brand</option></select>
      <a data-preview-design-edit hidden></a>
      <iframe></iframe><span data-preview-status></span><button data-preview-retry></button>
    </div></details>
  </form>`
  const layout = document.querySelector('select')
  const edit = document.querySelector('a')
  const choose = async (field, value) => {
    field.value = value
    field.dispatchEvent(new Event('change', { bubbles: true }))
    await vi.advanceTimersByTimeAsync(250)
  }

  try {
    initEmailPreview()
    await vi.advanceTimersByTimeAsync(250)
    expect(fetchPreview.mock.lastCall[1].body.get('Automation[steps][0][emailLayout]')).toBe('')
    expect(layout.selectedOptions[0].textContent).toBe('Framed (audience)')
    expect(edit.getAttribute('href')).toBe('/audience/1/design')
    expect(edit.hidden).toBe(false)

    await choose(layout, 'personal')
    expect(fetchPreview.mock.lastCall[1].body.get('Automation[steps][0][emailLayout]')).toBe('personal')
    expect(edit.hidden).toBe(false)
    await choose(layout, 'twig:brand')
    expect(edit.hidden).toBe(true)

    await choose(layout, '')
    await choose(document.querySelector('input'), '')
    expect(layout.selectedOptions[0].textContent).toBe('Inherit')
    expect(edit.hidden).toBe(true)
  } finally {
    document.body.innerHTML = ''
    vi.unstubAllGlobals()
    vi.useRealTimers()
  }
})

function dispatchAdminEvent(name, detail) {
  // DOM listener exceptions go to window instead of the dispatchEvent caller.
  const onError = vi.fn(event => event.preventDefault())
  window.addEventListener('error', onError)
  document.dispatchEvent(new CustomEvent(name, { detail }))
  window.removeEventListener('error', onError)
  expect(onError).not.toHaveBeenCalled()
}

it.each(['automation', 'campaign'])('keeps the %s preview controls accessible on mobile', (kind) => {
  const fields = `<input name="Campaign[audience]"><input name="Automation[audience]"><input required>`
  const workspace = `
    <div data-pw-email-preview data-preview-kind="${kind}">
      <button type="button" data-design-panel="preview">Preview</button>
      <button type="button" data-design-panel="settings">Write</button>
      <div class="pw-newsletter-design-editor">${kind === 'automation' ? fields : `<form>${fields}</form>`}</div>
      <iframe></iframe><span data-preview-status></span><button data-preview-retry></button>
    </div>`
  document.body.innerHTML = kind === 'automation' ? `<form><details class="pw-step" open>${workspace}</details></form>` : workspace
  const panel = document.querySelector('[data-pw-email-preview]')
  panel.scrollIntoView = vi.fn()
  initEmailPreview()
  const form = document.querySelector('form')
  const entry = document.querySelector('details')
  const reportError = () => dispatchAdminEvent('ea.form.error', { form })
  reportError()
  expect(panel.scrollIntoView).not.toHaveBeenCalled()
  panel.querySelector('button').click()
  expect(panel.dataset.mobilePanel).toBe('preview')
  expect(panel.scrollIntoView).toHaveBeenCalledWith({ block: 'start', behavior: 'instant' })
  if (entry) entry.open = false
  reportError()
  if (entry) expect(entry.open).toBe(true)
  expect(panel.dataset.mobilePanel).toBe('settings')
  form.querySelector('[required]').value = 'Valid'
  panel.querySelector('button').click()
  reportError()
  expect(panel.dataset.mobilePanel).toBe('preview')
  document.body.innerHTML = ''
})

describe('newsletter personalization variables', () => {
  afterEach(() => { document.body.innerHTML = '' })

  const help = '<details data-pw-mail-variables><summary>Variables</summary><p>%name%</p><section data-pw-variable-source="contact">Contact</section><section data-pw-variable-source="page">Page</section></details>'

  function setup(source = 'contact') {
    document.body.innerHTML = `<form><select name="Automation[source]"><option>contact</option><option>page</option><option>custom</option></select>${help}</form>`
    const select = document.querySelector('select')
    select.value = source
    initNewsletterVariables()
    return select
  }

  it('shows only the selected trigger source while preserving recipient variables', () => {
    const select = setup()
    expect(document.querySelector('[data-pw-variable-source="contact"]').hidden).toBe(false)
    expect(document.querySelector('[data-pw-variable-source="page"]').hidden).toBe(true)
    select.value = 'page'
    select.dispatchEvent(new Event('change'))
    expect(document.querySelector('[data-pw-variable-source="contact"]').hidden).toBe(true)
    expect(document.querySelector('[data-pw-variable-source="page"]').hidden).toBe(false)
    expect(document.querySelector('details p').textContent).toBe('%name%')
  })

  it('offers only recipient variables for an extension source without a built-in vocabulary', () => {
    setup('custom')
    expect(Array.from(document.querySelectorAll('section')).map((group) => group.hidden)).toEqual([true, true])
    expect(document.querySelector('details p').textContent).toBe('%name%')
  })

  it('initializes added steps with the current source and follows later changes', () => {
    const select = setup('page')
    const step = document.createElement('div')
    step.innerHTML = help
    document.querySelector('form').append(step)
    initNewsletterVariables(step)
    initNewsletterVariables()
    expect(step.querySelector('[data-pw-variable-source="page"]').hidden).toBe(false)
    expect(step.querySelector('[data-pw-variable-source="contact"]').hidden).toBe(true)
    select.value = 'contact'
    select.dispatchEvent(new Event('change'))
    expect(Array.from(document.querySelectorAll('[data-pw-variable-source="contact"]')).map((group) => group.hidden)).toEqual([false, false])
    expect(Array.from(document.querySelectorAll('[data-pw-variable-source="page"]')).map((group) => group.hidden)).toEqual([true, true])
  })
})

function stepFields(value, id = 'delay') {
  return `<details class="pw-step" open>
    <summary>Email <span data-step-number></span> <span data-step-subject></span> <span data-step-delay></span></summary>
    <input data-pw-sequence-number value="1"><input id="${id}_subject" value="Hello">
    <input id="${id}" type="number" name="${id}" value="${value}" data-pw-delay-preview>
    <select hidden data-delay-unit><option value="1">minutes</option><option value="60">hours</option><option value="1440">days</option></select>
    <output for="${id} ${id}-unit" data-delay-output data-immediate="Immediately" data-days="d" data-hours="h" data-minutes="min"></output>
  </details>`
}

function renderDelay(value) {
  document.body.innerHTML = `<form>${stepFields(value)}</form>`
  initNewsletterDelays()
  return document.querySelector('output')
}

describe('newsletter email delays', () => {
  afterEach(() => { document.body.innerHTML = '' })

  it.each([
    [0, '0', '1', 'Immediately'],
    [1, '1', '1', '1 min'],
    [120, '2', '60', '2 h'],
    [1440, '1', '1440', '1 d'],
    [1501, '1501', '1', '1 d 1 h 1 min'],
  ])('displays %i minutes in the largest exact unit and posts the original minutes', (minutes, amount, unit, summary) => {
    const output = renderDelay(minutes)
    initNewsletterDelays()
    expect(document.querySelector('[name="delay"]').type).toBe('hidden')
    expect(document.querySelector('#delay').value).toBe(amount)
    expect(document.querySelector('select').hidden).toBe(false)
    expect(document.querySelector('select').value).toBe(unit)
    expect(output.textContent).toBe(summary)
    expect(document.querySelector('[data-step-delay]').textContent).toBe(summary)
    expect(new FormData(document.querySelector('form')).getAll('delay')).toEqual([String(minutes)])
  })

  it('updates the submitted minutes and summary on both unit and amount changes', () => {
    const output = renderDelay(60)
    const form = document.querySelector('form')
    const unit = form.querySelector('select')
    unit.value = '1440'
    unit.dispatchEvent(new Event('change'))
    expect(new FormData(form).get('delay')).toBe('1440')
    expect(output.textContent).toBe('1 d')
    const input = form.querySelector('#delay')
    input.value = '3'
    input.dispatchEvent(new Event('input'))
    expect(new FormData(form).get('delay')).toBe('4320')
    expect(form.querySelector('[data-step-delay]').textContent).toBe('3 d')
    input.value = ''
    input.dispatchEvent(new Event('input'))
    expect(new FormData(form).get('delay')).toBe('')
    expect(output.textContent).toBe('')
    expect(renderDelay(-1).textContent).toBe('')
  })

  it('preserves disabled fields without submitting their values', () => {
    document.body.innerHTML = `<form>${stepFields(1440)}</form>`
    document.querySelector('#delay').disabled = true
    initNewsletterDelays()
    expect(document.querySelector('select').disabled).toBe(true)
    expect(new FormData(document.querySelector('form')).has('delay')).toBe(false)
  })

  it('updates only the current summary when changing order or subject', () => {
    renderDelay(60)
    const form = document.querySelector('form')
    form.insertAdjacentHTML('beforeend', stepFields(1440, 'added'))
    initNewsletterDelays()
    const step = form.querySelector('details:last-child')
    numberNewNewsletterStep(step)
    const number = step.querySelector('[data-pw-sequence-number]')
    expect(number.value).toBe('2')
    number.value = '4'
    number.dispatchEvent(new Event('input'))
    expect(step.querySelector('[data-step-number]').textContent).toBe('4')
    const subject = step.querySelector('#added_subject')
    subject.value = '<b>New subject</b>'
    subject.dispatchEvent(new Event('input'))
    expect(step.querySelector('summary').textContent).toBe('Email 4 <b>New subject</b> 1 d')
    expect(step.querySelector('summary b')).toBeNull()
    expect(form.querySelector('summary').textContent).toBe('Email 1 Hello 1 h')
  })

  it('labels selection and action controls while preserving their original inputs', () => {
    document.body.innerHTML = '<div data-pw-newsletter-index data-select-all="Select all" data-select-row="Select %id%" data-row-actions="Actions %id%"><table><thead><tr><th><input class="form-batch-checkbox-all" type="checkbox" id="all"></th></tr></thead><tbody><tr data-id="42"><td><input class="form-batch-checkbox" id="row" type="checkbox" value="42"></td><td><a role="button" class="dropdown-toggle"></a></td></tr></tbody></table></div>'
    const input = document.querySelector('#row')
    initNewsletterIndexes()
    initNewsletterIndexes()
    expect(document.querySelector('th').getAttribute('aria-label')).toBe('Select all')
    expect(input.getAttribute('aria-label')).toBe('Select 42')
    expect(document.querySelector('.dropdown-toggle').getAttribute('aria-label')).toBe('Actions 42')
    const selectAllLabel = document.querySelector('label[for="all"]')
    expect(selectAllLabel.textContent).toBe('Select all')
    selectAllLabel.click()
    expect(document.querySelector('#all').checked).toBe(true)
    document.querySelector('label[for="row"]').click()
    expect(input.checked).toBe(true)
    expect(document.querySelectorAll('label')).toHaveLength(2)
  })
})

describe('campaign email design selection', () => {
  afterEach(() => { document.body.innerHTML = ''; vi.unstubAllGlobals() })

  function setup() {
    document.body.innerHTML = `<form>
      <select name="Campaign[audience]"><option value="">Choose</option><option value="1">First</option><option value="2">Second</option><option value="3">Third</option></select>
      <select data-pw-campaign-design data-choices-url="/templates/choices"><option value="">Audience default</option><option value="simple">Simple</option><option value="framed">Framed</option><option value="personal">Personal</option><optgroup label="Site templates"><option value="twig:brand">Brand</option></optgroup></select>
      <div data-campaign-design-summary data-current="In use: %theme%" data-empty="Choose an audience" data-custom="Site preset" data-shared="Identity from %audience%" data-edit-audience="Edit audience" data-audience-warning="Shared audience" data-customize="Customize identity" data-personal="Personal email with signature from %audience%" data-personal-customize="Customize signature" data-personal-edit="Edit signature" data-personal-warning="Shared signature">
        <p data-campaign-design-current></p><p data-campaign-design-description hidden></p><details data-campaign-design-edit-details hidden><summary>Customize identity</summary><a data-campaign-design-edit hidden target="_blank"></a><p data-campaign-design-warning hidden></p></details>
      </div>
      <div class="form-group"><input name="Campaign[preheader]" value="Saved preview text"></div>
      <div class="form-group"><input type="checkbox" name="Campaign[transactional]" checked></div>
      </form>`
    document.querySelector('[data-pw-campaign-design]').dataset.pwCampaignDesign = JSON.stringify({
      1: { name: 'First', layout: 'framed', url: '/audience/1/design' },
      2: { name: 'Second', layout: 'twig:brand', url: '/audience/2/design' },
      3: { name: 'Third', layout: 'personal', url: '/audience/3/design' },
    })
    initCampaignDesigns()
  }

  function choose(selector, value) {
    const select = document.querySelector(selector)
    select.value = value
    select.dispatchEvent(new Event('change'))
  }

  it('explains the audience dependency and follows the selected audience', () => {
    setup()
    expect(document.querySelector('[data-campaign-design-current]').textContent).toBe('Choose an audience')
    choose('[name="Campaign[audience]"]', '1')
    expect(document.querySelector('[data-campaign-design-current]').textContent).toBe('In use: Framed')
    expect(document.querySelector('[data-campaign-design-description]').textContent).toBe('Identity from First')
    expect(document.querySelector('[data-campaign-design-edit]').getAttribute('href')).toBe('/audience/1/design')
    expect(document.querySelector('[data-campaign-design-warning]').hidden).toBe(false)
    choose('[name="Campaign[audience]"]', '2')
    expect(document.querySelector('[data-campaign-design-current]').textContent).toBe('In use: Brand')
    expect(document.querySelector('[data-campaign-design-edit]').getAttribute('href')).toBe('/audience/2/design')
  })

  it('distinguishes a campaign preset from shared audience editing', () => {
    setup()
    choose('[name="Campaign[audience]"]', '1')
    choose('[data-pw-campaign-design]', 'twig:brand')
    expect(document.querySelector('[data-campaign-design-current]').textContent).toBe('In use: Brand')
    expect(document.querySelector('[data-campaign-design-edit]').hidden).toBe(true)
    expect(document.querySelector('[data-campaign-design-warning]').hidden).toBe(true)
    choose('[data-pw-campaign-design]', 'simple')
    expect(document.querySelector('[data-campaign-design-edit]').hidden).toBe(false)
    choose('[name="Campaign[audience]"]', '')
    expect(document.querySelector('[data-campaign-design-current]').textContent).toBe('Choose an audience')
    expect(document.querySelector('[data-campaign-design-edit]').hidden).toBe(true)
  })

  it('keeps transactional consent visible for personal designs and preserves settings', () => {
    setup()
    choose('[name="Campaign[audience]"]', '1')
    choose('[data-pw-campaign-design]', 'personal')
    const preheader = document.querySelector('[name="Campaign[preheader]"]')
    const transactional = document.querySelector('[name="Campaign[transactional]"]')
    expect(document.querySelector('[data-campaign-design-description]').textContent).toBe('Personal email with signature from First')
    expect(document.querySelector('[data-campaign-design-edit-details] summary').textContent).toBe('Customize signature')
    expect(document.querySelector('[data-campaign-design-edit]').getAttribute('href')).toBe('/audience/1/design#email_design_signatureMarkdown')
    expect(document.querySelector('[data-campaign-design-edit]').textContent).toBe('Edit signature')
    expect(document.querySelector('[data-campaign-design-warning]').textContent).toBe('Shared signature')
    expect(preheader.closest('.form-group').hidden).toBe(true)
    expect(transactional.closest('.form-group').hidden).toBe(false)
    choose('[data-pw-campaign-design]', 'simple')
    expect(preheader.closest('.form-group').hidden).toBe(false)
    expect(transactional.closest('.form-group').hidden).toBe(false)
    expect(preheader.value).toBe('Saved preview text')
    expect(transactional.checked).toBe(true)
    expect(document.querySelector('[data-campaign-design-edit-details] summary').textContent).toBe('Customize identity')
    expect(document.querySelector('[data-campaign-design-description]').textContent).toBe('Identity from First')
  })

  it('follows an inherited personal design and returns to ordinary settings with another audience', () => {
    setup()
    choose('[name="Campaign[audience]"]', '3')
    expect(document.querySelector('[data-campaign-design-current]').textContent).toBe('In use: Personal')
    expect(document.querySelector('[data-campaign-design-edit]').getAttribute('href')).toBe('/audience/3/design#email_design_signatureMarkdown')
    expect(document.querySelector('[name="Campaign[preheader]"]').closest('.form-group').hidden).toBe(true)
    choose('[name="Campaign[audience]"]', '2')
    expect(document.querySelector('[name="Campaign[preheader]"]').closest('.form-group').hidden).toBe(false)
    expect(document.querySelector('[data-campaign-design-description]').textContent).toBe('Site preset')
    choose('[name="Campaign[audience]"]', '')
    expect(document.querySelector('[data-campaign-design-current]').textContent).toBe('Choose an audience')
    expect(document.querySelector('[data-campaign-design-edit-details]').hidden).toBe(true)
  })

  it('refreshes configured Twig choices while preserving the campaign selection', async () => {
    setup()
    choose('[name="Campaign[audience]"]', '1')
    choose('[data-pw-campaign-design]', 'twig:brand')
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: true, json: async () => ({ groups: { 'Site templates': { Brand: 'twig:brand', Letter: 'twig:letter' } }, audienceLayouts: {} }) }))
    window.dispatchEvent(new Event('focus'))
    await vi.waitFor(() => expect(document.querySelector('option[value="twig:letter"]')).not.toBeNull())
    expect(document.querySelector('[data-pw-campaign-design]').value).toBe('twig:brand')
    expect(document.querySelectorAll('option[value="twig:brand"]')).toHaveLength(1)
    choose('[data-pw-campaign-design]', 'twig:letter')
    expect(document.querySelector('[data-campaign-design-current]').textContent).toBe('In use: Letter')
    expect(document.querySelector('[data-campaign-design-edit]').hidden).toBe(true)
    expect(document.querySelector('[data-campaign-design-warning]').hidden).toBe(true)
  })

  it('refreshes an inherited audience design after editing it in another tab', async () => {
    setup()
    choose('[name="Campaign[audience]"]', '1')
    expect(document.querySelector('[data-campaign-design-current]').textContent).toBe('In use: Framed')
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: true, json: async () => ({
      groups: { 'Site templates': { Brand: 'twig:brand' } },
      audienceLayouts: { 1: 'twig:brand' },
    }) }))
    window.dispatchEvent(new Event('focus'))
    await vi.waitFor(() => expect(document.querySelector('[data-campaign-design-current]').textContent).toBe('In use: Brand'))
    expect(document.querySelector('[data-pw-campaign-design]').value).toBe('')
    expect(document.querySelector('[data-campaign-design-edit]').getAttribute('href')).toBe('/audience/1/design')
  })

  it('keeps the current choices and selection when a background refresh fails', async () => {
    setup()
    choose('[name="Campaign[audience]"]', '1')
    choose('[data-pw-campaign-design]', 'twig:brand')
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new Error('Offline')))
    window.dispatchEvent(new Event('focus'))
    await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(1))
    expect(document.querySelector('[data-pw-campaign-design]').value).toBe('twig:brand')
    expect(document.querySelectorAll('option[value="twig:brand"]')).toHaveLength(1)
    expect(document.querySelector('[data-campaign-design-current]').textContent).toBe('In use: Brand')
  })
})

it('shows recipients according to the trigger and retains publication conditions', () => {
  document.body.innerHTML = `<form><select name="Automation[source]"><option value="contact">Contact</option><option value="page">Page</option></select><div data-pw-automation-recipients="The triggering contact"><div class="form-fieldset-body"><select name="Automation[audience]"></select><div class="form-group"><textarea name="Automation[recipientWhenAsJson]">Saved rule</textarea></div></div></div><div class="form-group"><textarea name="Automation[stopWhenAsJson]">Stop rule</textarea></div><div class="form-group"><select multiple name="Automation[hosts][]"><option selected>one.example</option></select></div></form>`
  const sites = document.querySelector('[name="Automation[hosts][]"]')
  initAutomationRecipients()
  initAutomationRecipients()
  const fields = document.querySelector('.form-group')
  expect(document.querySelector('.form-fieldset-body').hidden).toBe(false)
  expect(fields.hidden).toBe(true)
  expect(document.querySelector('[name="Automation[stopWhenAsJson]"]').closest('.form-group').hidden).toBe(false)
  expect(document.querySelectorAll('.pw-newsletter-recipient-note')).toHaveLength(1)
  expect(sites.closest('.form-group').hidden).toBe(true)
  const source = document.querySelector('select')
  source.value = 'page'
  source.dispatchEvent(new Event('change'))
  expect(fields.hidden).toBe(false)
  expect(sites.closest('.form-group').hidden).toBe(false)
  expect(sites.value).toBe('one.example')
  expect(document.querySelector('.pw-newsletter-recipient-note').hidden).toBe(true)
  expect(document.querySelector('[name="Automation[stopWhenAsJson]"]').closest('.form-group').hidden).toBe(true)
  expect(document.querySelector('[name="Automation[stopWhenAsJson]"]').value).toBe('Stop rule')
  expect(document.querySelector('textarea').value).toBe('Saved rule')
  document.body.innerHTML = ''
})

describe('newsletter asset self-wiring', () => {
  afterEach(() => { document.body.innerHTML = '' })

  it('initialises the screen on window load', () => {
    document.body.innerHTML = `<form>${stepFields(2880)}</form>`
    window.dispatchEvent(new Event('load'))
    expect(document.querySelector('output').textContent).toBe('2 d')
  })

  it('initialises a collection item added later', () => {
    document.body.innerHTML = `<form>
      <input name="Automation[source]" value="page"><input name="Automation[audience]">
      <input data-pw-sequence-number value="3">${stepFields(60)}
    </form>`
    const newElement = document.querySelector('details')
    newElement.insertAdjacentHTML('beforeend', `
      <div data-pw-mail-variables><span data-pw-variable-source="contact"></span></div>
      <div data-pw-email-preview data-preview-kind="automation">
        <iframe></iframe><span data-preview-status></span><button data-preview-retry></button>
      </div>`)
    dispatchAdminEvent('ea.collection.item-added', { newElement })
    expect(newElement.querySelector('summary').textContent).toBe('Email 4 Hello 1 h')
    expect(document.activeElement).toBe(document.querySelector('#delay_subject'))
    expect(newElement.querySelector('[data-pw-variable-source]').hidden).toBe(true)
    expect(newElement.querySelector('[data-preview-status]').dataset.state).toBe('empty')
  })

  it('focuses a new audience interest so it can be typed straight away', () => {
    document.body.innerHTML = '<div><input name="Audience[interests][1]"></div>'
    const newElement = document.querySelector('div')
    dispatchAdminEvent('ea.collection.item-added', { newElement })
    expect(document.activeElement).toBe(newElement.querySelector('input'))
  })

  it('leaves focus alone for other EasyAdmin collections', () => {
    document.body.innerHTML = '<form><button>Add</button><div><input id="other_subject"></div></form>'
    const button = document.querySelector('button')
    button.focus()
    const newElement = document.querySelector('div')
    dispatchAdminEvent('ea.collection.item-added', { newElement })
    expect(document.activeElement).toBe(button)
  })
})

describe('SMS text length feedback', () => {
  afterEach(() => { document.body.innerHTML = '' })

  function setup(value = '') {
    document.body.innerHTML = `<form><textarea id="sms"></textarea><output for="sms" data-sms-counter data-limit="480" data-template="__count__ / 480 characters" data-too-long="SMS too long"></output></form>`
    const input = document.querySelector('textarea')
    input.value = value
    initSmsCounters()
    return input
  }

  it('counts existing text and Unicode code points consistently with the server', () => {
    const input = setup('Salut 👋')
    expect(document.querySelector('output').textContent).toBe('7 / 480 characters')
    input.value = '👋'.repeat(480)
    input.dispatchEvent(new Event('input'))
    expect(document.querySelector('output').textContent).toBe('480 / 480 characters')
    expect(input.validity.valid).toBe(true)
  })

  it('blocks an overlong draft and clears the error when the text is shortened', () => {
    const input = setup('a'.repeat(481))
    expect(input.validationMessage).toBe('SMS too long')
    expect(input.getAttribute('aria-invalid')).toBe('true')
    input.value = ''
    input.dispatchEvent(new Event('input'))
    expect(input.validity.valid).toBe(true)
    expect(document.querySelector('output').textContent).toBe('0 / 480 characters')
    expect(input.getAttribute('aria-invalid')).toBe('false')
  })
})
