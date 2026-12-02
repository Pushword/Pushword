import { markdownModel, openDraft, textChange } from './admin.draftSession.js'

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
  const publication = form.querySelector('[name$="[publishedAt]"]')
  let initialPublication = publication?.value
  const publicationPending = () => publication?.value !== initialPublication
  const holderId = body().getAttribute('data-editorjs')
  const holder = holderId ? document.getElementById(holderId) : null
  let initial = body().value
  let session = null
  let editedAt = -Infinity
  let preparedAt = -Infinity
  let composing = false
  let approved = null
  let submitted = null
  let busy = false
  let collaborative = false
  let participants = []
  let renderedParticipants = ''
  const modeLabel = button.textContent
  const view = {
    saved(current, complete) {
      if (revision.value === current && !complete) return
      revision.value = current
      if (complete) {
        initial = view.read()
        form.dispatchEvent(new CustomEvent('pw:live-saved', { detail: body() }))
      }
    },
    read: () => body()?.getAttribute('data-editor') === 'json' ? undefined : body()?.value,
    equal: (left, right) => left === right,
    wait: () => publicationPending() || composing || Boolean(form.querySelector('[data-pw-editor-switching]')) ||
      body()?.hasAttribute('data-pw-baseline-pending') ||
      view.read() === undefined,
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
        await field.pwEditor.applyDraft(markdown)
      } else if (field.pwMonaco) {
        const { editor } = field.pwMonaco
        const model = editor.getModel()
        const { from, to, insert } = textChange(field.value, markdown)
        const start = model.getPositionAt(from)
        const end = model.getPositionAt(to)
        editor.executeEdits('pushword-draft', [{ range: {
          startLineNumber: start.lineNumber, startColumn: start.column,
          endLineNumber: end.lineNumber, endColumn: end.column,
        }, text: insert }])
      } else if (field instanceof HTMLTextAreaElement) {
        const { from, to, insert } = textChange(field.value, markdown)
        field.setRangeText(insert, from, to, 'preserve')
        field.dispatchEvent(new Event('input', { bubbles: true }))
      }
    },
  }

  function display(state) {
    if (state === 'stale') leave()
    if (state === 'pending' && publicationPending()) state = 'settingsPending'
    const message = controls.dataset[state]
    if (state === 'connected' && status.textContent === controls.dataset.updated) return
    if (message !== status.textContent) status.textContent = message
  }

  if (body().hasAttribute('data-pw-baseline-pending')) {
    form.addEventListener('pw:baseline-ready', () => { initial = body().value }, { once: true })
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
        if (response.ok) reportPresence(await response.json())
      } catch {
        // The next presence poll retries independently of content synchronization.
      }
    }
    void pollPresence()
    presenceTimer = window.setInterval(pollPresence, 3000)
  }

  function leave() {
    if (!session) return
    session.close()
    session = null
    collaborative = false
    button.setAttribute('aria-pressed', 'false')
    updatePresence()
    delete form.dataset.pwDraftActive
    status.textContent = ''
  }

  button.addEventListener('click', async () => {
    if (busy || view.read() === undefined) return
    const joining = session === null
    busy = true
    try {
      await body()?.pwEditor?.flushDraft?.()
      if (!joining) {
        if (!publicationPending()) await session?.flush()
        leave()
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
        view,
        status: display,
      })
      updatePresence()
    } catch {
      display('offline')
    } finally {
      busy = false
    }
  })

  form.addEventListener('input', (event) => {
    if (event.target === body()) session?.capture()
    if (holder?.contains(event.target)) editedAt = performance.now()
  })
  publication?.addEventListener('change', () => {
    if (session) display(publicationPending() ? 'settingsPending' : 'pending')
  })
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
    submitted = { body: view.read(), publication: publication?.value }
  })
  form.addEventListener('htmx:after:request', (event) => {
    const saved = event.detail?.ctx?.response?.headers?.get(revisionHeader)
    if (saved && submitted) {
      initial = submitted.body ?? initial
      initialPublication = submitted.publication
    }
    if (session && saved && saved !== approved?.revision) leave()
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
