import { label } from './admin.labels'

function bindSaveShortcut(form, save) {
  form.dataset.pwCtrlSBound = ''
  // Editor controls can stop key events during window capture.
  window.addEventListener('keydown', (event) => {
    if (!(event.ctrlKey || event.metaKey) || event.altKey || event.shiftKey ||
      event.key.toLowerCase() !== 's' || !form.isConnected) return

    event.preventDefault()
    if (!event.repeat) save()
  }, true)
}

function findEasyAdminSaveButton(form) {
  const buttons = Array.from(form.elements).filter((element) =>
    element instanceof HTMLButtonElement && element.type === 'submit' && element.name === 'ea[newForm][btn]')
  const continueButton = form.classList.contains('ea-edit-form')
    ? buttons.find((button) => button.value === 'saveAndContinue')
    : undefined

  return continueButton ?? buttons.find((button) => button.value === 'saveAndReturn')
}

export function initCtrlSAutoSave() {
  const configuredForm = document.querySelector('form[data-pw-ctrl-s-form="1"], form[data-pw-ctrl-s-native]')
  const form = configuredForm ?? document.querySelector('form.ea-new-form, form.ea-edit-form')
  if (!form || form.hasAttribute('data-pw-ctrl-s-bound')) return

  const nativeSelector = form.dataset.pwCtrlSNative
  if (nativeSelector || !configuredForm) {
    const submitter = nativeSelector ? document.querySelector(nativeSelector) : findEasyAdminSaveButton(form)
    if (submitter?.form === form) {
      bindSaveShortcut(form, () => {
        if (!submitter.disabled) form.requestSubmit(submitter)
      })
    }
    return
  }

  if (!window.htmx) return

  const ctrlEvent = form.getAttribute('data-pw-ctrl-s-event') || 'pw-ctrl-s-event'
  const indicatorSelector = form.getAttribute('data-pw-ctrl-s-indicator') || ''
  const buttonSelector = form.getAttribute('data-pw-ctrl-s-button') || ''
  const indicator = indicatorSelector ? document.querySelector(indicatorSelector) : null
  const saveButton = buttonSelector ? document.querySelector(buttonSelector) : null
  const indicatorDefaultText = indicator ? indicator.textContent.trim() : ''
  const shortcut = form.querySelector('[data-pw-ctrl-s-submit]')
  const draftRevision = form.querySelector('[data-pw-draft-revision]')
  const revisionHeader = draftRevision?.dataset.pwDraftRevision ??
    (form.querySelector('[data-pw-page-revision]') ? 'X-Pushword-Page-Revision' : null)

  if (indicator) {
    indicator.dataset.pwCtrlSDefault =
      indicator.dataset.pwCtrlSDefault || indicatorDefaultText
  }

  let state = {
    isSaving: false,
    successTimeout: null,
  }

  const updateIndicator = (newState, message = '') => {
    if (saveButton) {
      saveButton.dataset.pwCtrlSState = newState
    }

    if (!indicator) return
    const defaultLabel = indicator.dataset.pwCtrlSDefault || indicatorDefaultText
    indicator.dataset.state = newState
    indicator.textContent = message || defaultLabel
    console.debug(`[AutoSave] State: ${newState}`, message ? `- ${message}` : '')
  }

  const handleSuccess = () => {
    updateIndicator('success', label('saved', 'Saved'))
    state.successTimeout = window.setTimeout(() => {
      updateIndicator('idle', '')
    }, 200)
  }

  const handleError = () => {
    updateIndicator('error', label('saveFailed', 'Save failed'))
    state.successTimeout = window.setTimeout(() => updateIndicator('idle', ''), 4000)
  }

  const resetState = () => {
    state.isSaving = false
    if (state.successTimeout) {
      window.clearTimeout(state.successTimeout)
      state.successTimeout = null
    }
  }

  const triggerAutosave = () => {
    if (state.isSaving) {
      console.debug('[AutoSave] Already saving, skipping')
      return
    }
    state.isSaving = true
    updateIndicator('saving', label('saving', 'Saving…'))
    form.dispatchEvent(new Event(ctrlEvent, { bubbles: true }))
  }

  if (shortcut) {
    // Cancel before EasyAdmin can disable the submit buttons. Wait to send the
    // shortcut until the editor's capture listeners have finished.
    const shortcutSubmissions = new WeakSet()
    form.addEventListener('submit', (event) => {
      if (event.submitter !== shortcut || event.defaultPrevented) return
      event.preventDefault()
      shortcutSubmissions.add(event)
    }, { capture: true })
    form.addEventListener('submit', (event) => {
      if (shortcutSubmissions.delete(event)) triggerAutosave()
    })
  }

  bindSaveShortcut(form, () => {
    // Let the block editor finish writing the current Markdown first.
    if (shortcut) form.requestSubmit(shortcut)
    else triggerAutosave()
  })

  form.addEventListener('htmx:before:request', () => {
    updateIndicator('saving', label('saving', 'Saving…'))
  })

  form.addEventListener('htmx:after:request', (event) => {
    resetState()
    const response = event.detail?.ctx?.response
    const status = response?.status ?? 0
    const revision = revisionHeader && response?.headers?.get(revisionHeader)
    const saved = revisionHeader
      ? status === 204 && typeof revision === 'string'
      : status >= 200 && status < 400
    if (saved) {
      if (draftRevision) draftRevision.value = revision
      handleSuccess()
    } else {
      handleError()
    }
  })

  // htmx 4 has no htmx:send:error — network failures fire htmx:error
  form.addEventListener('htmx:error', () => {
    resetState()
    handleError()
  })

  form.addEventListener('htmx:response:error', () => {
    resetState()
    handleError()
  })

  updateIndicator('idle', '')
}
