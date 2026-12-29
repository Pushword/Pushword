export function initSmsCounters(root = document) {
  root.querySelectorAll('[data-sms-counter]').forEach((output) => {
    if (output.dataset.initialized) return
    const input = document.getElementById(output.getAttribute('for'))
    if (!input) return
    output.dataset.initialized = 'true'
    const update = () => {
      const count = Array.from(input.value).length
      const overLimit = count > Number(output.dataset.limit)
      output.textContent = output.dataset.template.replace('__count__', count)
      output.toggleAttribute('data-over-limit', overLimit)
      input.setCustomValidity(overLimit ? output.dataset.tooLong : '')
      input.setAttribute('aria-invalid', String(overLimit))
    }
    input.addEventListener('input', update)
    update()
  })
}

export function initCampaignDesigns(root = document) {
  root.querySelectorAll('[data-pw-campaign-design]').forEach((select) => {
    if (select.dataset.designInitialized) return
    select.dataset.designInitialized = 'true'
    const designs = JSON.parse(select.dataset.pwCampaignDesign)
    const audience = select.form.elements.namedItem('Campaign[audience]')
    const summary = select.form.querySelector('[data-campaign-design-summary]')
    const current = summary.querySelector('[data-campaign-design-current]')
    const description = summary.querySelector('[data-campaign-design-description]')
    const edit = summary.querySelector('[data-campaign-design-edit]')
    const warning = summary.querySelector('[data-campaign-design-warning]')
    const customization = summary.querySelector('[data-campaign-design-edit-details]')
    const customizationLabel = customization?.querySelector('summary')
    const preheader = select.form.elements.namedItem('Campaign[preheader]')?.closest('.form-group')

    function update() {
      const design = designs[audience.value]
      const layout = select.value || design?.layout
      const personal = layout === 'personal'
      if (preheader) preheader.hidden = personal
      if (customizationLabel) customizationLabel.textContent = personal ? summary.dataset.personalCustomize : summary.dataset.customize
      description.hidden = !design
      edit.hidden = true
      warning.hidden = true
      if (customization) customization.hidden = true
      if (!design) {
        current.textContent = summary.dataset.empty
        return
      }
      const label = Array.from(select.options).find((option) => option.value === layout)?.textContent || layout
      current.textContent = summary.dataset.current.replace('%theme%', label)
      const custom = layout.startsWith('twig:')
      if (personal) description.textContent = summary.dataset.personal.replace('%audience%', design.name)
      else if (custom) description.textContent = summary.dataset.custom
      else description.textContent = summary.dataset.shared.replace('%audience%', design.name)
      if (!select.value || !custom) {
        edit.href = design.url + (personal ? '#email_design_signatureMarkdown' : '')
        edit.textContent = personal ? summary.dataset.personalEdit : summary.dataset.editAudience
        warning.textContent = personal ? summary.dataset.personalWarning : summary.dataset.audienceWarning
        edit.hidden = false
        warning.hidden = false
      }
      if (customization) customization.hidden = edit.hidden
    }
    select.addEventListener('change', update)
    audience.addEventListener('change', update)
    update()

    window.addEventListener('focus', async () => {
      if (!select.isConnected) return
      try {
        const response = await fetch(select.dataset.choicesUrl)
        if (!response.ok) return
        const { groups, audienceLayouts } = await response.json()
        for (const [id, layout] of Object.entries(audienceLayouts)) {
          if (designs[id]) designs[id].layout = layout
        }
        const selected = select.value
        select.querySelectorAll('optgroup').forEach((group) => group.remove())
        for (const [label, choices] of Object.entries(groups)) {
          const group = document.createElement('optgroup')
          group.label = label
          for (const [name, value] of Object.entries(choices)) group.append(new Option(name, value))
          select.append(group)
        }
        select.value = selected
        select.dispatchEvent(new Event('change', { bubbles: true }))
      } catch {
        // Keep the current choices if a background refresh cannot complete.
      }
    })
  })
}

export function initNewsletterIndexes(root = document) {
  root.querySelectorAll('[data-pw-newsletter-index]').forEach((panel) => {
    if (panel.dataset.initialized) return
    panel.dataset.initialized = 'true'
    panel.querySelectorAll('.form-batch-checkbox-all, .form-batch-checkbox').forEach((input) => {
      const all = input.classList.contains('form-batch-checkbox-all')
      const name = all ? panel.dataset.selectAll : panel.dataset.selectRow.replace('%id%', input.value)
      input.setAttribute('aria-label', name)
      if (all) input.closest('th').setAttribute('aria-label', name)
      const label = document.createElement('label')
      label.htmlFor = input.id
      label.className = 'pw-newsletter-selection'
      input.before(label)
      label.append(input)
      if (all) {
        const text = document.createElement('span')
        text.className = 'pw-newsletter-selection-text'
        text.textContent = name
        label.append(text)
      }
    })
    panel.querySelectorAll('tbody .dropdown-toggle[role="button"]').forEach((button) => {
      button.setAttribute('aria-label', panel.dataset.rowActions.replace('%id%', button.closest('tr').dataset.id))
    })
  })
}

export function numberNewNewsletterStep(element) {
  const input = element.querySelector('[data-pw-sequence-number]')
  if (!input) return
  const numbers = Array.from(input.form.querySelectorAll('[data-pw-sequence-number]'))
    .filter((other) => other !== input).map((other) => Number(other.value))
  input.value = String(Math.max(0, ...numbers) + 1)
}

// Keep Symfony's single minutes field on the wire, including for non-round delays.
function initStepDelay(input, unit) {
  const minutes = document.createElement('input')
  minutes.type = 'hidden'
  minutes.name = input.name
  minutes.disabled = input.disabled
  input.removeAttribute('name')
  input.after(minutes)
  const value = input.valueAsNumber
  if (value > 0) {
    if (value % 1440 === 0) unit.value = '1440'
    else if (value % 60 === 0) unit.value = '60'
    input.value = String(value / Number(unit.value))
  }
  unit.hidden = false
  unit.disabled = input.disabled
  return minutes
}

function formatDelay(minutes, labels) {
  if (minutes === 0) return labels.immediate
  return [
    [Math.floor(minutes / 1440), labels.days],
    [Math.floor((minutes % 1440) / 60), labels.hours],
    [minutes % 60, labels.minutes],
  ].filter(([value]) => value > 0).map(([value, unit]) => `${value} ${unit}`).join(' ')
}

export function initNewsletterDelays(root = document) {
  root.querySelectorAll('[data-pw-delay-preview]').forEach((input) => {
    if (input.dataset.delayInitialized) return
    input.dataset.delayInitialized = 'true'
    const step = input.closest('.pw-step')
    const output = step.querySelector('[data-delay-output]')
    const unit = step.querySelector('[data-delay-unit]')
    const minutes = initStepDelay(input, unit)

    function update() {
      const value = input.valueAsNumber * Number(unit.value)
      minutes.value = Number.isFinite(value) ? String(value) : ''
      output.textContent = formatDelay(value, output.dataset)
      step.querySelector('[data-step-delay]').textContent = output.textContent
    }
    input.addEventListener('input', update)
    unit.addEventListener('change', update)
    update()

    const number = step.querySelector('[data-pw-sequence-number]')
    const subject = step.querySelector('[id$="_subject"]')
    function summarize() {
      step.querySelector('[data-step-number]').textContent = number.value
      step.querySelector('[data-step-subject]').textContent = subject.value
    }
    number.addEventListener('input', summarize)
    subject.addEventListener('input', summarize)
    summarize()
  })
}

export function initAutomationRecipients(root = document) {
  root.querySelectorAll('[data-pw-automation-recipients]').forEach((panel) => {
    if (panel.dataset.initialized) return
    panel.dataset.initialized = 'true'
    const form = panel.closest('form')
    const source = form.elements.namedItem('Automation[source]')
    const stop = form.elements.namedItem('Automation[stopWhenAsJson]')?.closest('.form-group')
    const hosts = form.elements.namedItem('Automation[hosts][]')?.closest('.form-group')
    const fields = panel.querySelector('[name="Automation[recipientWhenAsJson]"]').closest('.form-group')
    const note = document.createElement('p')
    note.className = 'pw-newsletter-recipient-note'
    note.textContent = panel.dataset.pwAutomationRecipients
    fields.before(note)
    function update() {
      fields.hidden = source.value === 'contact'
      note.hidden = !fields.hidden
      // A contact is not tied to a site, so this source never reads them.
      if (hosts) hosts.hidden = source.value === 'contact'
      if (stop) stop.hidden = source.value === 'page'
    }
    source.addEventListener('change', update)
    update()
  })
}

export function initNewsletterVariables(root = document) {
  root.querySelectorAll('[data-pw-mail-variables]').forEach((panel) => {
    if (panel.dataset.initialized) return
    panel.dataset.initialized = 'true'
    const source = panel.closest('form').elements.namedItem('Automation[source]')
    function update() {
      panel.querySelectorAll('[data-pw-variable-source]').forEach((group) => {
        group.hidden = group.dataset.pwVariableSource !== source.value
      })
    }
    source.addEventListener('change', update)
    update()
  })
}

// A sequence can contain many long emails. Send only the step being edited.
function automationStepData(form, fields, step) {
  const values = new FormData(form)
  const data = new FormData()
  for (const name of fields) {
    for (const value of values.getAll(name)) data.append(name, value)
  }
  data.set('_preview_step', step)
  return data
}

async function sendAutomationTest(button, status, data) {
  button.disabled = true
  status.textContent = button.dataset.sending
  data.set('_test_token', button.dataset.testToken)
  try {
    const response = await fetch(button.dataset.testUrl, { method: 'POST', body: data })
    const result = await response.json()
    status.textContent = response.ok ? result.message : result.error || button.dataset.failed
  } catch {
    status.textContent = button.dataset.failed
  }
}

export function initEmailPreview(root = document) {
  root.querySelectorAll('[data-pw-email-preview]').forEach((panel) => {
    if (panel.dataset.initialized) return
    panel.dataset.initialized = 'true'

    const header = document.querySelector('body:is(.ea-edit, .ea-new) .content-header')
    if (header && panel.querySelector('[data-design-panel]')) {
      const updateHeaderOffset = () => {
        panel.style.setProperty('--pw-newsletter-header-offset', `calc(${header.offsetHeight}px + var(--ea-sp-8))`)
      }
      new ResizeObserver(updateHeaderOffset).observe(header)
      updateHeaderOffset()
    }

    const step = panel.closest('.pw-step')
    panel.querySelectorAll('[data-preview-width]').forEach((button) => {
      button.addEventListener('click', () => {
        panel.dataset.viewport = button.dataset.previewWidth
        panel.querySelectorAll('[data-preview-width]').forEach((option) => {
          option.setAttribute('aria-pressed', String(option === button))
        })
      })
    })
    panel.querySelectorAll('[data-design-panel]').forEach((button) => {
      button.addEventListener('click', () => {
        panel.dataset.mobilePanel = button.dataset.designPanel
        panel.querySelectorAll('[data-design-panel]').forEach((option) => {
          option.setAttribute('aria-pressed', String(option === button))
        })
        panel.scrollIntoView({ block: 'start', behavior: 'instant' })
      })
    })
    const kind = panel.dataset.previewKind || 'audience'
    const form = panel.querySelector('form') || panel.closest('form')
    if (!form) return
    let previewFields
    if (kind === 'campaign') previewFields = ['audience', 'emailLayout', 'senderProfile', 'subject', 'preheader', 'bodyMarkdown', 'transactional', 'segmentAsJson'].map((name) => `Campaign[${name}]`)
    if (kind === 'automation') {
      const prefix = `Automation[steps][${panel.dataset.previewStep}]`
      previewFields = [
        'Automation[audience]', 'Automation[source]', 'Automation[hosts][]',
        'Automation[transactional]', 'Automation[omitPostalAddress]',
        `${prefix}[sequenceNumber]`, `${prefix}[emailLayout]`, `${prefix}[subject]`, `${prefix}[bodyMarkdown]`,
      ]
    }
    const frame = panel.querySelector('iframe')
    const status = panel.querySelector('[data-preview-status]')
    const recipients = panel.querySelector('[data-preview-recipients]')
    const retry = panel.querySelector('[data-preview-retry]')
    const saveState = panel.querySelector('[data-save-state]')
    const canvas = panel.querySelector('.pw-newsletter-design-canvas')
    const savedValues = kind === 'audience' && (panel.dataset.savedValues ? JSON.stringify(JSON.parse(panel.dataset.savedValues)) : designValues())
    const testButton = panel.querySelector('[data-test-url]')
    const testStatus = panel.querySelector('[data-test-status]')
    const layout = panel.querySelector('[data-preview-layout]')
    const designEdit = panel.querySelector('[data-preview-design-edit]')
    const inheritLabel = layout?.options[0].textContent
    const sender = panel.querySelector('[data-preview-sender]')
    const replyTo = form.elements.namedItem('Campaign[replyTo]')
    let testing = false
    let timer
    let request
    let revision = 0
    let dirty = false
    let submitting = false

    function designValues() {
      const data = new FormData(form)
      return JSON.stringify(['emailLayout', 'headerMarkdown', 'footerMarkdown', 'signatureMarkdown'].map((name) => data.get(`email_design[${name}]`)))
    }

    function updateLayout(layoutChanged = false) {
      if (kind === 'audience') {
        const layout = form.querySelector('[name="email_design[emailLayout]"]:checked')?.value || ''
        const custom = layout.startsWith('twig:')
        panel.querySelector('[data-email-editable]').hidden = custom || layout === 'personal'
        if (layoutChanged) {
          const signature = panel.querySelector('[data-email-personal]')
          signature.open = layout === 'personal' || location.hash === '#email_design_signatureMarkdown'
        }
        panel.querySelector('[data-email-template-help]').hidden = !custom
      }
      dirty = !['campaign', 'automation'].includes(kind) && designValues() !== savedValues
      if (saveState) {
        saveState.dataset.dirty = String(dirty)
        saveState.textContent = dirty ? saveState.dataset.unsaved : saveState.dataset.saved
      }
    }

    updateLayout(true)

    function stepData() {
      return automationStepData(form, previewFields, panel.dataset.previewStep)
    }

    testButton?.addEventListener('click', async () => {
      testing = true
      await sendAutomationTest(testButton, testStatus, stepData())
      testing = false
      testButton.disabled = status.dataset.state !== 'ready'
    })

    async function update(version) {
      request = new AbortController()
      const data = kind === 'automation' ? stepData() : new FormData(form)
      data.set('preview', '1')
      if (kind !== 'audience') data.set('_preview_token', panel.dataset.previewToken)
      status.textContent = status.dataset.updating
      status.dataset.state = 'updating'
      retry.hidden = true
      frame.setAttribute('aria-busy', 'true')

      try {
        const response = await fetch(panel.dataset.previewUrl || form.action, { method: 'POST', body: data, signal: request.signal })
        if (!response.ok) throw new Error('Preview failed')
        const result = await response.json()
        if (version !== revision) return
        frame.srcdoc = result.html
        if (layout) {
          layout.options[0].textContent = result.inheritedDesign
          designEdit.href = result.designUrl
          // A site preset picked for this email takes nothing from the audience.
          designEdit.hidden = layout.value.startsWith('twig:')
        }
        if (testButton) testButton.disabled = testing
        if (sender) sender.textContent = result.sender || ''
        if (replyTo) replyTo.placeholder = result.inheritedReplyTo
        if (recipients && Number.isInteger(result.estimatedRecipients)) {
          recipients.textContent = recipients.dataset.template.replace('__count__', result.estimatedRecipients)
          recipients.hidden = false
        }
        status.textContent = status.dataset.ready
        status.dataset.state = 'ready'
      } catch (error) {
        if (version !== revision || error.name === 'AbortError') return
        if (replyTo) replyTo.placeholder = ''
        status.textContent = status.dataset.failed
        status.dataset.state = 'error'
        retry.hidden = false
      } finally {
        if (version === revision) frame.setAttribute('aria-busy', 'false')
      }
    }

    function schedule(event) {
      if (!panel.isConnected || (step && !step.open)) return
      if (event && previewFields && !previewFields.includes(event.target.name)) return
      updateLayout(event?.target.name === 'email_design[emailLayout]')
      clearTimeout(timer)
      request?.abort()
      const version = ++revision
      if (recipients) recipients.hidden = true
      if (testButton) {
        testButton.disabled = true
        if (!testing) testStatus.textContent = ''
      }
      const audienceField = kind === 'automation' ? 'Automation[audience]' : 'Campaign[audience]'
      const empty = ['campaign', 'automation'].includes(kind) && !form.elements.namedItem(audienceField).value
      if (canvas) canvas.hidden = empty
      if (empty) {
        if (layout) {
          layout.options[0].textContent = inheritLabel
          designEdit.hidden = true
        }
        if (sender) sender.textContent = ''
        if (replyTo) replyTo.placeholder = ''
        status.textContent = status.dataset.empty
        status.dataset.state = 'empty'
        retry.hidden = true
        frame.setAttribute('aria-busy', 'false')
        return
      }
      status.textContent = status.dataset.updating
      status.dataset.state = 'updating'
      timer = setTimeout(() => update(version), 250)
    }

    step?.addEventListener('toggle', () => schedule())
    panel.addEventListener('invalid', () => {
      if (step) step.open = true
      if (panel.dataset.mobilePanel === 'preview') panel.querySelector('[data-design-panel="settings"]').click()
    }, true)
    form.addEventListener('input', schedule)
    form.addEventListener('change', schedule)
    form.addEventListener('submit', () => { submitting = true })
    window.addEventListener('beforeunload', (event) => {
      if (form.isConnected && dirty && !submitting) {
        event.preventDefault()
        event.returnValue = ''
      }
    })
    retry.addEventListener('click', () => {
      clearTimeout(timer)
      request?.abort()
      update(++revision)
    })
    panel.querySelector('[data-design-defaults]')?.addEventListener('click', (event) => {
      const button = event.currentTarget
      form.elements.namedItem('email_design[headerMarkdown]').value = button.dataset.header
      form.elements.namedItem('email_design[footerMarkdown]').value = button.dataset.footer
      schedule()
    })
    if (kind !== 'audience') schedule()
  })
}

// EasyAdmin cancels a save click before the browser can report the invalid field.
document.addEventListener('ea.form.error', ({ detail: { form } }) => {
  form.querySelector('.pw-newsletter-design-editor :is(input, select, textarea):invalid')?.reportValidity()
})

document.addEventListener('ea.collection.item-added', (event) => {
  const { newElement } = event.detail
  numberNewNewsletterStep(newElement)
  initNewsletterDelays(newElement)
  initNewsletterVariables(newElement)
  initEmailPreview(newElement)
  if (newElement.matches('.pw-step')) newElement.querySelector('[id$="_subject"]').focus()
  newElement.querySelector('input[name^="Audience[interests]"]')?.focus()
})

window.addEventListener('load', () => {
  initSmsCounters()
  initEmailPreview()
  initNewsletterDelays()
  initNewsletterIndexes()
  initCampaignDesigns()
  initAutomationRecipients()
  initNewsletterVariables()
})
