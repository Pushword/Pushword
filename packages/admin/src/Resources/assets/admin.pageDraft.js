import { mapOffset, markdownModel, openDraft } from './admin.draftSession.js'
import { applySettings, planSettings, readSettings, updateMonaco } from './admin.formRefresh.js'

const controls = document.querySelector('[data-pw-page-draft]')
if (controls) bindPageDraft(controls)

function isLegacyBlockContent(value) {
  if (!value.trimStart().startsWith('{')) return false
  try {
    return Array.isArray(JSON.parse(value).blocks)
  } catch {
    return false
  }
}

export function bindPageDraft(controls) {
  const form = controls.dataset.formId
    ? document.getElementById(controls.dataset.formId)
    : document.querySelector('form[data-pw-page-revision-form]')
  const button = controls.querySelector('button')
  const status = controls.querySelector('[role="status"]')
  const invitation = controls.querySelector('[data-pw-collaboration-notice]')
  const roster = controls.querySelector('[data-pw-collaboration-participants]')
  const avatarTemplate = controls.querySelector('template')
  const bodyField = controls.dataset.bodyField ?? 'mainContent'
  const body = () => form.querySelector(`[name$="[${bodyField}]"]`)
  if (!body() || isLegacyBlockContent(body().value)) {
    controls.hidden = true
    return
  }
  const revision = form.querySelector('[data-pw-draft-revision], [data-pw-page-revision]')
  const revisionHeader = revision.dataset.pwDraftRevision ?? 'X-Pushword-Page-Revision'
  const snapshots = form.hasAttribute('data-pw-revision-snapshot')
  const buffered = controls.hasAttribute('data-buffered')
  let draftCursor
  let resume
  if (buffered) {
    form.addEventListener('formdata', ({ formData }) => {
      if (draftCursor) formData.set('_pwDraft', draftCursor)
    })
  }
  const renderedStale = revision.hasAttribute('data-pw-server-revision') && revision.dataset.pwServerRevision !== revision.value
  const publication = form.querySelector('[name$="[publishedAt]"]')
  let initialPublication = publication?.value
  const publicationPending = () => publication?.value !== initialPublication
  const holderId = body().getAttribute('data-editorjs')
  const holder = holderId ? document.getElementById(holderId) : null
  let initial = body().value
  let savedMarkdown = body().defaultValue
  const settings = (candidate = form) => readSettings(candidate, body().name, revision.name)
  let initialSettings = snapshots ? settings() : null
  let session = null
  let editedAt = -Infinity
  let preparedAt = -Infinity
  let composing = false
  let approved = null
  let submitted = null
  let busy = false
  let refreshing = false
  let settingsConflict
  let collaborative = false
  let participants = []
  let renderedParticipants = ''
  const modeLabel = button.textContent
  const view = {
    checkpoint(room, cursor) {
      draftCursor = `${room}:${cursor}`
    },
    saved(current, complete) {
      if (revision.value === current && !complete) return
      revision.value = current
      if (complete) {
        initial = view.read()
        if (!buffered) savedMarkdown = initial
        form.dispatchEvent(new CustomEvent('pw:live-saved', { detail: body() }))
      }
    },
    read: () => body()?.getAttribute('data-editor') === 'json' ? undefined : body()?.value,
    equal: (left, right) => left === right,
    wait: editorUnavailable,
    paused: () => publicationPending() || Boolean(submitted),
    deferRemote: () => performance.now() - editedAt < 420,
    async prepare() {
      if (preparedAt >= editedAt) return
      const edit = editedAt
      await body()?.pwEditor?.flushDraft?.()
      preparedAt = edit
    },
    async apply(markdown) {
      const field = body()
      if (field.value === markdown) return
      if (field.pwEditor?.applyDraft) {
        await field.pwEditor.applyDraft(markdown, mapOffset)
      } else if (field.pwMonaco) {
        updateMonaco(field, markdown)
      } else if (field instanceof HTMLTextAreaElement) {
        const { selectionStart, selectionEnd, selectionDirection } = field
        const map = mapOffset(field.value, markdown)
        field.value = markdown
        field.setSelectionRange(map(selectionStart), map(selectionEnd), selectionDirection)
        field.dispatchEvent(new Event('input', { bubbles: true }))
      }
    },
  }

  function editorUnavailable() {
    return composing || Boolean(form.querySelector('[data-pw-editor-switching]')) ||
      body()?.hasAttribute('data-pw-baseline-pending') ||
      view.read() === undefined
  }

  function display(state) {
    if (state === 'stale') leave()
    if (state === 'pending' && publicationPending()) state = 'settingsPending'
    if (buffered && (state === 'connected' || state === 'updated')) {
      state = initial === savedMarkdown ? 'connected' : 'buffered'
    }
    const message = controls.dataset[state]
    if (state === 'connected' && controls.dataset.state === 'updated') return
    if (controls.dataset.state !== state) controls.dataset.state = state
    if (message !== status.textContent) status.textContent = message
  }

  if (body().hasAttribute('data-pw-baseline-pending')) {
    form.addEventListener('pw:baseline-ready', () => {
      initial = body().value
      if (snapshots) initialSettings = settings()
    }, { once: true })
  }

  function updatePresence() {
    const show = collaborative && !session
    if (invitation) invitation.hidden = !show
    if (!session) button.textContent = show && invitation ? controls.dataset.join : modeLabel

    if (!roster) return
    roster.hidden = !session || participants.length === 0
    if (roster.hidden) return

    const current = JSON.stringify(participants)
    if (current === renderedParticipants) return
    roster.replaceChildren(...participants.map(({ id, name, api }) => {
      const avatar = avatarTemplate.content.firstElementChild.cloneNode(true)
      const initial = avatar.querySelector('[data-pw-collaboration-initial]')
      const label = api ? controls.dataset.apiParticipant.replace('%name%', () => name) : name
      const [first] = name.normalize()
      initial.textContent = first.toUpperCase()
      initial.setAttribute('aria-label', label)
      avatar.title = label
      avatar.style.setProperty('--pw-avatar-hue', String((id * 137) % 360))
      if (!api) avatar.querySelector('[data-pw-collaboration-api]').remove()
      return avatar
    }))
    renderedParticipants = current
  }

  function reportPresence(presence) {
    collaborative = presence.collaborative
    participants = presence.participants
    updatePresence()
  }

  form.addEventListener('pw:collaboration-presence', (event) => {
    reportPresence(event.detail)
  })

  let presenceTimer
  if (controls.hasAttribute('data-poll-presence')) {
    const pollPresence = async () => {
      try {
        const response = await fetch(controls.dataset.url, { redirect: 'error', signal: AbortSignal.timeout(2500) })
        if (!response.ok) return
        const presence = await response.json()
        reportPresence(presence)
        if (shouldRefresh(presence.revision)) {
          await refreshSavedForm(presence.revision, () => {
            if (controls.dataset.state !== 'stale') display('revisionConflict')
          })
        }
      } catch {
        // The next presence poll retries independently of content synchronization.
      }
    }
    void pollPresence()
    presenceTimer = window.setInterval(pollPresence, 3000)
  }

  function clearStatus() {
    delete controls.dataset.state
    status.textContent = ''
  }

  function leave() {
    if (!session) return
    session.close()
    session = null
    collaborative = false
    button.setAttribute('aria-pressed', 'false')
    updatePresence()
    delete form.dataset.pwDraftActive
    clearStatus()
  }

  async function toggleDraft() {
    if (busy || editorUnavailable()) return
    const joining = session === null
    busy = true
    try {
      await body()?.pwEditor?.flushDraft?.()
      if (!joining) {
        const unsaved = !publicationPending() && !(await session?.flush())
        if (!session) return
        if (buffered) resume = session.snapshot()
        leave()
        if (unsaved) display('localOnly')
        return
      }

      button.textContent = controls.dataset.classic
      button.setAttribute('aria-pressed', 'true')
      form.dataset.pwDraftActive = ''
      session = openDraft({
        url: controls.dataset.url,
        revision: revision.value,
        token: controls.dataset.token,
        model: markdownModel,
        initial,
        resume,
        view,
        status: display,
      })
      resume = undefined
      updatePresence()
    } catch {
      display('offline')
    } finally {
      busy = false
    }
  }

  button.addEventListener('click', toggleDraft)

  if (controls.hasAttribute('data-auto-join') && !renderedStale) {
    // Let recovery and the block editor establish the initial form values first.
    const join = () => {
      if (form.isConnected && !session && !hasUnappliedDraft()) void toggleDraft()
    }
    const ready = () => {
      if (body().hasAttribute('data-pw-baseline-pending')) {
        form.addEventListener('pw:baseline-ready', () => queueMicrotask(join), { once: true })
      } else queueMicrotask(join)
    }
    if (document.readyState === 'complete') ready()
    else window.addEventListener('load', ready, { once: true })
  }

  function shouldRefresh(current) {
    return snapshots && !session && typeof current === 'string' && Number(current) > Number(revision.value)
  }

  function hasUnappliedDraft() {
    const recovery = document.getElementById('pw-unsaved-banner')
    return (recovery && !recovery.hidden) ||
      [...form.querySelectorAll('input[type="file"]')].some((input) => input.files?.length)
  }

  async function refreshSavedForm(current, reportChange) {
    if (renderedStale || hasUnappliedDraft()) {
      reportChange(current)
      return
    }
    const field = body()
    const previousRevision = revision.value
    const canApply = () => form.isConnected && body() === field && revision.value === previousRevision &&
      !session && !busy && !submitted && !document.hidden && !editorUnavailable() &&
      (!holder?.contains(document.activeElement) || (buffered && controls.dataset.state === 'stale'))
    if (refreshing || !canApply()) return
    if (settingsConflict?.revision === current && settingsConflict.fields === JSON.stringify([...settings()])) return

    refreshing = true
    try {
      const url = new URL(window.location.href)
      url.searchParams.set('_pw_form_snapshot', '1')
      const response = await fetch(url, { cache: 'no-store', redirect: 'error', signal: AbortSignal.timeout(5000) })
      if (response.status === 404) {
        reportChange(null)
        return
      }
      if (!response.ok) return
      const snapshot = new DOMParser().parseFromString(await response.text(), 'text/html')
        .querySelector('form[data-pw-revision-snapshot]')
      const savedRevision = snapshot?.elements.namedItem(revision.name)?.value
      const savedBody = snapshot?.elements.namedItem(field.name)
      if (!canApply()) return
      await view.prepare()
      if (!canApply()) return
      if (hasUnappliedDraft() || !(savedBody instanceof HTMLTextAreaElement) || savedBody.disabled ||
        !(Number(savedRevision) >= Number(current)) || isLegacyBlockContent(savedBody.value)) {
        reportChange(current)
        return
      }
      const localBody = view.read()
      const bodyChangedRemotely = savedBody.value !== savedMarkdown
      if (bodyChangedRemotely && localBody !== initial && localBody !== savedBody.value) {
        reportChange(current)
        return
      }
      const remote = settings(snapshot)
      const local = settings()
      let plan = planSettings(form, snapshot, initialSettings, local, remote)
      if (!plan) {
        settingsConflict = { revision: current, fields: JSON.stringify([...local]) }
        reportChange(current)
        return
      }

      busy = true
      try {
        if (bodyChangedRemotely) {
          const wasInert = holder?.inert
          if (holder) holder.inert = true
          try {
            await view.apply(savedBody.value)
          } finally {
            if (holder) holder.inert = wasInert
          }
          initial = view.read()
          savedMarkdown = savedBody.value
          plan = planSettings(form, snapshot, initialSettings, settings(), remote)
          if (!plan) {
            form.dispatchEvent(new CustomEvent('pw:revision-refreshed', { detail: [field.name] }))
            reportChange(current)
            return
          }
          plan.names.add(field.name)
        }
        applySettings(plan.updates)
        initialSettings = remote
        if (publication) initialPublication = snapshot.elements.namedItem(publication.name)?.value
        revision.value = savedRevision
        draftCursor = null
        resume = undefined
        form.dispatchEvent(new CustomEvent('pw:revision-refreshed', { detail: [...plan.names] }))
      } finally {
        busy = false
      }
      if (controls.dataset.state === 'stale') void toggleDraft()
      else display('updated')
    } catch {
      // A temporary read failure leaves the form intact. The next ping retries.
    } finally {
      refreshing = false
    }
  }

  if (snapshots && revision.hasAttribute('data-pw-page-revision')) {
    let forwarding = false
    form.addEventListener('pw:page-revision', (event) => {
      if (forwarding || !shouldRefresh(event.detail)) return
      // The recovery handler owns the warning and navigation for other changes.
      event.stopImmediatePropagation()
      void refreshSavedForm(event.detail, (current) => {
        forwarding = true
        form.dispatchEvent(new CustomEvent('pw:page-revision', { detail: current }))
        forwarding = false
      })
    }, { capture: true })
  }

  form.addEventListener('input', (event) => {
    if (event.target === body()) session?.capture()
    if (holder?.contains(event.target)) {
      editedAt = performance.now()
      if (session) display('pending')
    }
  })
  publication?.addEventListener('change', () => {
    if (session) display(publicationPending() ? 'settingsPending' : 'pending')
  })

  // Native and block-editor undo stacks contain remote renders. Only the
  // shared document knows which changes belong to this participant.
  function historyDirection(event) {
    if (event.type === 'beforeinput') {
      if (event.inputType === 'historyUndo') return 'undo'
      if (event.inputType === 'historyRedo') return 'redo'
      return
    }
    if (!(event.ctrlKey || event.metaKey) || event.altKey) return
    const key = event.key.toLowerCase()
    if (key === 'z') return event.shiftKey ? 'redo' : 'undo'
    if (key === 'y') return 'redo'
  }

  function handleHistory(event) {
    if (!session || event.isComposing || !(event.target instanceof Element)) return
    const direction = historyDirection(event)
    if (!direction || editorUnavailable()) return
    const field = body()
    if (event.target !== field && !holder?.contains(event.target) &&
      !field.pwMonaco?.editor.hasTextFocus?.()) return
    if (event.target.closest('.ce-inline-toolbar, .pw-link-context')) return
    event.preventDefault()
    event.stopImmediatePropagation()
    void session.history(direction).catch(() => display('offline'))
  }
  window.addEventListener('keydown', handleHistory, true)
  window.addEventListener('beforeinput', handleHistory, true)

  form.addEventListener('compositionstart', () => { composing = true })
  form.addEventListener('compositionend', () => { composing = false })

  window.addEventListener('submit', async (event) => {
    if (event.target !== form || !session || publicationPending() || (approved?.revision === revision.value && approved?.body === view.read())) return
    event.preventDefault()
    event.stopImmediatePropagation()
    if (busy) return
    busy = true
    try {
      await body()?.pwEditor?.flushDraft?.()
      if (await session?.flush()) {
        approved = { revision: revision.value, body: view.read() }
        form.requestSubmit(event.submitter)
      }
    } catch {
      display('offline')
    } finally {
      busy = false
    }
  }, { capture: true })

  form.addEventListener('htmx:before:request', () => {
    submitted = { body: view.read(), publication: publication?.value, settings: snapshots ? settings() : null }
  })
  form.addEventListener('htmx:error', () => {
    submitted = null
    approved = null
  })
  form.addEventListener('htmx:after:request', (event) => {
    const saved = event.detail?.ctx?.response?.headers?.get(revisionHeader)
    const changedRevision = saved && saved !== approved?.revision
    if (saved && submitted) {
      resume = undefined
      if (changedRevision) draftCursor = null
      initial = submitted.body ?? initial
      savedMarkdown = initial
      initialPublication = submitted.publication
      initialSettings = submitted.settings
      if (controls.dataset.state === 'localOnly' && initial === view.read()) clearStatus()
    }
    if (session && changedRevision) {
      leave()
      if (buffered) void toggleDraft()
    }
    submitted = null
    approved = null
  })
  window.addEventListener('pagehide', (event) => {
    if (!event.persisted) {
      window.clearInterval(presenceTimer)
      session?.close()
    }
  })
}
