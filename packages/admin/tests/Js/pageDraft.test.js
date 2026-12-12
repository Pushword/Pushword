// @vitest-environment jsdom
import * as Y from 'yjs'
import { afterEach, expect, it, vi } from 'vitest'
import { markdownModel, seedDraft } from '../../src/Resources/assets/admin.draftSession.js'
import { bindPageDraft } from '../../src/Resources/assets/admin.pageDraft.js'

afterEach(() => {
  window.dispatchEvent(new Event('pagehide'))
  document.body.replaceChildren()
  vi.unstubAllGlobals()
  vi.useRealTimers()
})

function pageDraftForm() {
  document.body.innerHTML = `
    <div data-pw-page-draft data-url="/draft" data-token="csrf" data-pending="Saving"
      data-connected="Saved" data-updated="Updated" data-classic="Classic mode" data-settings-pending="Save settings first"
      data-stale="Session ended" data-offline="Offline" data-api-participant="%name% via API">
      <button type="button">Join</button><span role="status"></span>
      <ul data-pw-collaboration-participants hidden></ul>
      <template><li><span data-pw-collaboration-initial role="img"></span><span data-pw-collaboration-api></span></li></template>
    </div>
    <form data-pw-page-revision-form>
      <input data-pw-page-revision value="1">
      <textarea name="Page[mainContent]">Original body</textarea>
      <input name="Page[publishedAt]" value="2026-05-01T12:00">
    </form>`
  const controls = document.querySelector('[data-pw-page-draft]')
  const form = document.querySelector('form')
  return {
    controls, form,
    body: form.querySelector('textarea'),
    revision: form.querySelector('[data-pw-page-revision]'),
    publication: form.querySelector('[name$="[publishedAt]"]'),
    button: controls.querySelector('button'),
    status: controls.querySelector('[role="status"]'),
  }
}

function confirmSave(form, revision, current) {
  revision.value = current
  form.dispatchEvent(new CustomEvent('htmx:after:request', {
    detail: { ctx: { response: new Response(null, { headers: { 'X-Pushword-Page-Revision': current } }) } },
  }))
}

function reportPresence(form, collaborative, participants = []) {
  form.dispatchEvent(new CustomEvent('pw:collaboration-presence', { detail: { collaborative, participants } }))
}

it('uses the campaign body and its revision when joining a discovered agent', async () => {
  const { controls, form, body, revision, button, status } = pageDraftForm()
  controls.dataset.formId = form.id = 'edit-Campaign-form'
  controls.dataset.bodyField = 'bodyMarkdown'
  controls.dataset.join = 'Join live editing'
  controls.setAttribute('data-poll-presence', '')
  controls.insertAdjacentHTML('beforeend', '<span data-pw-collaboration-notice hidden>Someone is editing</span>')
  form.removeAttribute('data-pw-page-revision-form')
  body.name = 'Campaign[bodyMarkdown]'
  revision.removeAttribute('data-pw-page-revision')
  revision.dataset.pwDraftRevision = 'X-Pushword-Campaign-Revision'
  const fetch = vi.fn(async (_url, { method, headers }) => {
    if (method === 'DELETE') return new Response(null, { status: 204 })
    if (!method) return Response.json({ collaborative: true, participants: [{ id: 8, name: 'Agent', api: true }] })
    expect(headers['If-Match']).toBe('2')
    return Response.json({
      room: 'room', baseline: 'Saved campaign body', after: 0, revision: '2', snapshot: null, accepted: false,
    })
  })
  vi.stubGlobal('fetch', fetch)
  bindPageDraft(controls)

  await vi.waitFor(() => expect(button.textContent).toBe('Join live editing'))
  body.value = 'Saved campaign body'
  form.dispatchEvent(new Event('htmx:before:request'))
  revision.value = '2'
  form.dispatchEvent(new CustomEvent('htmx:after:request', {
    detail: { ctx: { response: new Response(null, { headers: { 'X-Pushword-Campaign-Revision': '2' } }) } },
  }))
  button.click()
  await vi.waitFor(() => expect(status.textContent).toBe('Saved'))
  expect(controls.querySelector('li').title).toBe('Agent via API')
})

it('retries campaign presence on failure and stops polling after navigation', async () => {
  vi.useFakeTimers()
  const { controls, button } = pageDraftForm()
  controls.dataset.join = 'Join live editing'
  controls.setAttribute('data-poll-presence', '')
  controls.insertAdjacentHTML('beforeend', '<span data-pw-collaboration-notice hidden>Someone is editing</span>')
  const presence = { collaborative: true, participants: [] }
  const fetch = vi.fn()
    .mockResolvedValueOnce(Response.json(presence, { status: 403 }))
    .mockRejectedValueOnce(new Error('Offline'))
    .mockResolvedValue(Response.json(presence))
  vi.stubGlobal('fetch', fetch)
  bindPageDraft(controls)

  await vi.advanceTimersByTimeAsync(3000)
  expect(button.textContent).toBe('Join')
  expect(fetch).toHaveBeenNthCalledWith(1, '/draft', { redirect: 'error', signal: expect.any(AbortSignal) })

  window.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true }))
  await vi.advanceTimersByTimeAsync(3000)
  expect(button.textContent).toBe('Join live editing')

  window.dispatchEvent(new PageTransitionEvent('pagehide'))
  await vi.advanceTimersByTimeAsync(6000)
  expect(fetch).toHaveBeenCalledTimes(3)
})

it('brings a body edit undone during a classic save into collaborative mode', async () => {
  const { controls, form, body, revision, button } = pageDraftForm()
  const nextBody = body.value
  const savedBody = 'Submitted body'
  const fetch = vi.fn(async (_url, { method, body }) => {
    if (method === 'DELETE') return new Response(null, { status: 204 })
    const request = JSON.parse(body)
    return Response.json({
      room: 'room', baseline: request.room === null ? savedBody : null,
      after: request.snapshot ? 1 : 0, revision: request.snapshot ? '3' : '2',
      snapshot: null, accepted: Boolean(request.snapshot),
    })
  })
  vi.stubGlobal('fetch', fetch)
  bindPageDraft(controls)

  body.value = savedBody
  form.dispatchEvent(new Event('htmx:before:request'))
  body.value = nextBody
  confirmSave(form, revision, '2')
  button.click()

  await vi.waitFor(() => {
    const requests = fetch.mock.calls.map(([, request]) => JSON.parse(request.body))
    expect(requests).toContainEqual(expect.objectContaining({ room: 'room', content: nextBody }))
  })
})

it('pauses live writes for a publication date changed during a classic save', async () => {
  const { controls, form, revision, publication, button, status } = pageDraftForm()
  const fetch = vi.fn(async () => Response.json({
    room: 'room', baseline: 'Original body', after: 0, revision: '2', snapshot: null, accepted: false,
  }))
  vi.stubGlobal('fetch', fetch)
  bindPageDraft(controls)

  const originalDate = publication.value
  publication.value = ''
  form.dispatchEvent(new Event('htmx:before:request'))
  publication.value = originalDate
  confirmSave(form, revision, '2')
  button.click()

  await vi.waitFor(() => expect(status.textContent).toBe('Save settings first'))
  expect(fetch).not.toHaveBeenCalled()
})

it('keeps the room when a settings save fails and leaves after the retry succeeds', async () => {
  const { controls, form, body, revision, publication, button, status } = pageDraftForm()
  const fetch = vi.fn(async (_url, { method }) => method === 'DELETE'
    ? new Response(null, { status: 204 })
    : Response.json({
      room: 'room', baseline: 'Original body', after: 0, revision: '1', snapshot: null, accepted: false,
    }))
  vi.stubGlobal('fetch', fetch)
  bindPageDraft(controls)
  button.click()
  await vi.waitFor(() => expect(status.textContent).toBe('Saved'))

  publication.value = ''
  form.dispatchEvent(new Event('htmx:before:request'))
  form.dispatchEvent(new CustomEvent('htmx:after:request', {
    detail: { ctx: { response: new Response(null, { status: 409 }) } },
  }))
  expect(button.getAttribute('aria-pressed')).toBe('true')
  body.value = 'New body while the publication date is unsaved'
  body.dispatchEvent(new Event('input', { bubbles: true }))
  expect(status.textContent).toBe('Save settings first')

  form.dispatchEvent(new Event('htmx:before:request'))
  confirmSave(form, revision, '2')
  expect(button.getAttribute('aria-pressed')).toBe('false')
  expect(status.textContent).toBe('')
  expect(fetch).toHaveBeenLastCalledWith('/draft', expect.objectContaining({ method: 'DELETE' }))
})

it.each(['join', 'poll', 'leave', 'leave preparation', 'submit preparation'])('returns to classic mode and keeps local edits on a conflict during %s', async (action) => {
  const { controls, form, body, revision, button, status } = pageDraftForm()
  const { promise, resolve } = Promise.withResolvers()
  let conflict = action === 'join'
  const fetch = vi.fn(async (_url, { method }) => {
    if (method === 'DELETE') return new Response(null, { status: 204 })
    if (conflict) return Response.json({ revision: '2' }, { status: 409 })
    return Response.json({
      room: 'room', baseline: body.defaultValue, after: 0, revision: '1', snapshot: null, accepted: false,
    })
  })
  vi.stubGlobal('fetch', fetch)
  bindPageDraft(controls)

  button.click()
  if (action !== 'join') await vi.waitFor(() => expect(status.textContent).toBe('Saved'))
  if (action.endsWith('preparation')) body.pwEditor = { flushDraft: () => promise }
  body.value = 'Local edit'
  body.dispatchEvent(new Event('input', { bubbles: true }))
  conflict = true
  if (action.startsWith('leave')) button.click()
  const submit = vi.fn()
  form.addEventListener('submit', submit)
  if (action === 'submit preparation') form.requestSubmit()

  await vi.waitFor(() => expect(status.textContent).toBe('Session ended'))
  resolve()
  await promise
  expect(status.textContent).toBe('Session ended')
  expect(button.getAttribute('aria-pressed')).toBe('false')
  expect(button.textContent).toBe('Join')
  expect(form.hasAttribute('data-pw-draft-active')).toBe(false)
  expect(body.value).toBe('Local edit')
  expect(revision.value).toBe('1')
  expect(submit).not.toHaveBeenCalled()
  expect(fetch).toHaveBeenLastCalledWith('/draft', expect.objectContaining({ method: 'DELETE' }))
})

it('opens one room when the mode button is clicked again during editor preparation', async () => {
  const { controls, body, button, status } = pageDraftForm()
  const { promise, resolve } = Promise.withResolvers()
  body.pwEditor = { flushDraft: () => promise }
  const fetch = vi.fn(async () => Response.json({
    room: 'room', baseline: 'Original body', after: 0, revision: '1', snapshot: null, accepted: false,
  }))
  vi.stubGlobal('fetch', fetch)
  bindPageDraft(controls)

  button.click()
  button.click()
  resolve()

  await vi.waitFor(() => expect(status.textContent).toBe('Saved'))
  expect(fetch).toHaveBeenCalledOnce()
})

function pageSnapshot({ publication = '2026-05-01T12:00', markdown = 'Saved outside the room', title = 'Original title' } = {}) {
  return new Response(`
    <form data-pw-revision-snapshot>
      <input name="Page[_pwRevision]" data-pw-page-revision value="2">
      <textarea name="Page[mainContent]">${markdown}</textarea>
      <input name="Page[h1]" value="${title}">
      <input name="Page[publishedAt]" value="${publication}">
    </form>`)
}

function refreshablePage() {
  const { controls, form, body, revision, button, status } = pageDraftForm()
  form.setAttribute('data-pw-revision-snapshot', '')
  form.insertAdjacentHTML('beforeend', '<input name="Page[h1]" value="Original title">')
  revision.name = 'Page[_pwRevision]'
  revision.dataset.pwServerRevision = '1'
  return {
    controls, form, body, revision, button, status,
    reportRevision: (current = '2') => form.dispatchEvent(new CustomEvent('pw:page-revision', { detail: current })),
  }
}

it('adopts the saved page Markdown in place and preserves the caret', async () => {
  const { controls, form, body, revision, reportRevision } = refreshablePage()
  const fetch = vi.fn(async () => pageSnapshot())
  vi.stubGlobal('fetch', fetch)
  const confirmed = vi.fn()
  const fallback = vi.fn()
  form.addEventListener('pw:revision-refreshed', confirmed)
  form.addEventListener('pw:page-revision', fallback)
  bindPageDraft(controls)

  body.focus()
  body.setSelectionRange(0, 0)
  reportRevision()

  await vi.waitFor(() => expect(revision.value).toBe('2'))
  expect(fetch.mock.calls[0][0].searchParams.get('_pw_form_snapshot')).toBe('1')
  expect(fetch.mock.calls[0][1]).toMatchObject({ cache: 'no-store', redirect: 'error' })
  expect(body.value).toBe('Saved outside the room')
  expect(body.selectionStart).toBe(0)
  expect(document.activeElement).toBe(body)
  expect(confirmed).toHaveBeenCalledOnce()
  expect(fallback).not.toHaveBeenCalled()
})

it('refreshes Markdown and the publication date in the same form', async () => {
  const { controls, form, body, revision, reportRevision } = refreshablePage()
  vi.stubGlobal('fetch', async () => pageSnapshot({ publication: '' }))
  const publication = form.elements['Page[publishedAt]']
  const change = vi.fn()
  publication.addEventListener('change', change)
  bindPageDraft(controls)

  reportRevision()
  await vi.waitFor(() => expect(revision.value).toBe('2'))
  expect(body.value).toBe('Saved outside the room')
  expect(publication.value).toBe('')
  expect(change).toHaveBeenCalledOnce()
})

it('keeps local Markdown while adopting a separately saved title', async () => {
  const { controls, form, body, revision, reportRevision } = refreshablePage()
  vi.stubGlobal('fetch', async () => pageSnapshot({ markdown: 'Original body', title: 'Remote title' }))
  const refreshed = vi.fn()
  form.addEventListener('pw:revision-refreshed', refreshed)
  bindPageDraft(controls)
  body.value = 'Local Markdown'

  reportRevision()
  await vi.waitFor(() => expect(revision.value).toBe('2'))
  expect(body.value).toBe('Local Markdown')
  expect(form.elements['Page[h1]'].value).toBe('Remote title')
  expect(refreshed.mock.lastCall[0].detail).toEqual(['Page[h1]'])
})

it('keeps the previous revision when two saves change the title differently', async () => {
  const { controls, form, body, revision, reportRevision } = refreshablePage()
  const fetch = vi.fn(async () => pageSnapshot({ title: 'Remote title' }))
  vi.stubGlobal('fetch', fetch)
  const fallback = vi.fn()
  form.addEventListener('pw:page-revision', fallback)
  bindPageDraft(controls)
  form.elements['Page[h1]'].value = 'Local title'

  reportRevision()
  await vi.waitFor(() => expect(fallback).toHaveBeenCalledOnce())
  reportRevision()
  expect(fetch).toHaveBeenCalledOnce()
  expect(body.value).toBe('Original body')
  expect(form.elements['Page[h1]'].value).toBe('Local title')
  expect(revision.value).toBe('1')
})

it('protects changes typed while the saved form is loading', async () => {
  const { controls, form, body, revision, reportRevision } = refreshablePage()
  const { promise, resolve } = Promise.withResolvers()
  vi.stubGlobal('fetch', () => promise)
  const fallback = vi.fn()
  form.addEventListener('pw:page-revision', fallback)
  bindPageDraft(controls)

  reportRevision()
  body.value = 'Local Markdown'
  resolve(pageSnapshot())
  await vi.waitFor(() => expect(fallback).toHaveBeenCalledOnce())
  expect(body.value).toBe('Local Markdown')
  expect(revision.value).toBe('1')
})

it('rechecks settings before applying them after an asynchronous Markdown update', async () => {
  const { controls, form, body, revision, reportRevision } = refreshablePage()
  vi.stubGlobal('fetch', async () => pageSnapshot({ title: 'Remote title' }))
  const { promise, resolve } = Promise.withResolvers()
  body.pwEditor = { applyDraft: vi.fn(async (markdown) => {
    await promise
    body.value = markdown
  }) }
  const fallback = vi.fn()
  form.addEventListener('pw:page-revision', fallback)
  bindPageDraft(controls)
  reportRevision()
  await vi.waitFor(() => expect(body.pwEditor.applyDraft).toHaveBeenCalled())

  form.elements['Page[h1]'].value = 'New local title'
  resolve()
  await vi.waitFor(() => expect(fallback).toHaveBeenCalledOnce())
  expect(form.elements['Page[h1]'].value).toBe('New local title')
  expect(revision.value).toBe('1')
})

it('reports a page deleted during refresh and keeps the editor contents', async () => {
  const { controls, form, body, revision, reportRevision } = refreshablePage()
  vi.stubGlobal('fetch', async () => new Response(null, { status: 404 }))
  const revisions = []
  form.addEventListener('pw:page-revision', (event) => revisions.push(event.detail))
  bindPageDraft(controls)

  reportRevision()
  await vi.waitFor(() => expect(revisions).toEqual([null]))
  expect(revision.value).toBe('1')
  expect(body.value).toBe('Original body')
})

it('retains the current body when the saved form predates the reported revision', async () => {
  const { controls, form, body, revision, reportRevision } = refreshablePage()
  vi.stubGlobal('fetch', async () => pageSnapshot())
  const fallback = vi.fn()
  form.addEventListener('pw:page-revision', fallback)
  bindPageDraft(controls)

  reportRevision('3')
  await vi.waitFor(() => expect(fallback).toHaveBeenCalledOnce())
  expect(revision.value).toBe('1')
  expect(body.value).toBe('Original body')
})

it('retains the current draft when the saved body becomes read-only', async () => {
  const { controls, form, body, revision, reportRevision } = refreshablePage()
  vi.stubGlobal('fetch', async () => new Response((await pageSnapshot().text()).replace('<textarea', '<textarea disabled')))
  const fallback = vi.fn()
  form.addEventListener('pw:page-revision', fallback)
  bindPageDraft(controls)

  reportRevision()
  await vi.waitFor(() => expect(fallback).toHaveBeenCalledOnce())
  expect(revision.value).toBe('1')
  expect(body.value).toBe('Original body')
})
it('does not request the saved body again while a refresh is pending or already applied', async () => {
  const { controls, revision, reportRevision } = refreshablePage()
  const { promise, resolve } = Promise.withResolvers()
  const fetch = vi.fn(() => promise)
  vi.stubGlobal('fetch', fetch)
  bindPageDraft(controls)

  reportRevision()
  reportRevision()
  expect(fetch).toHaveBeenCalledOnce()
  resolve(pageSnapshot())
  await vi.waitFor(() => expect(revision.value).toBe('2'))
  reportRevision()
  expect(fetch).toHaveBeenCalledOnce()
})

it('preserves a pending publication date while loading a different saved field', async () => {
  const { controls, form, revision, reportRevision } = refreshablePage()
  vi.stubGlobal('fetch', async () => pageSnapshot({ title: 'Remote title' }))
  bindPageDraft(controls)

  form.querySelector('[name$="[publishedAt]"]').value = ''
  reportRevision()
  await vi.waitFor(() => expect(revision.value).toBe('2'))
  expect(form.elements['Page[publishedAt]'].value).toBe('')
  expect(form.elements['Page[h1]'].value).toBe('Remote title')
})

it('ignores a saved form that arrives after the local form has been saved', async () => {
  const { controls, form, body, revision, reportRevision } = refreshablePage()
  const { promise, resolve } = Promise.withResolvers()
  vi.stubGlobal('fetch', () => promise)
  const refreshed = vi.fn()
  form.addEventListener('pw:revision-refreshed', refreshed)
  bindPageDraft(controls)

  reportRevision()
  body.value = 'Local save'
  form.dispatchEvent(new Event('htmx:before:request'))
  confirmSave(form, revision, '3')
  resolve(pageSnapshot())
  await promise
  await new Promise(resolve => setTimeout(resolve, 0))
  expect(refreshed).not.toHaveBeenCalled()
  expect(revision.value).toBe('3')
  expect(body.value).toBe('Local save')
})

it('rejoins a stale room after the clean page editor adopts the saved body', async () => {
  const { controls, form, body, revision, button, status, reportRevision } = refreshablePage()
  controls.dataset.buffered = 'Shared'
  body.dataset.editorjs = 'blocks'
  form.insertAdjacentHTML('beforeend', '<div id="blocks"><input></div>')
  form.querySelector('#blocks input').focus()
  const fetch = vi.fn(async (_url, { method, headers }) => {
    if (method === 'DELETE') return new Response(null, { status: 204 })
    if (!method) return pageSnapshot()
    if (headers['If-Match'] === '1') return Response.json({ revision: '2' }, { status: 409 })
    return Response.json({
      room: 'new-room', baseline: 'Saved outside the room', after: 0, revision: '2', snapshot: null, accepted: false,
    })
  })
  vi.stubGlobal('fetch', fetch)
  bindPageDraft(controls)
  reportRevision()
  expect(fetch).not.toHaveBeenCalled()
  button.click()
  await vi.waitFor(() => expect(status.textContent).toBe('Session ended'))

  reportRevision()

  await vi.waitFor(() => expect(button.getAttribute('aria-pressed')).toBe('true'))
  await vi.waitFor(() => expect(status.textContent).toBe('Saved'))
  expect(fetch).toHaveBeenLastCalledWith('/draft', expect.objectContaining({
    headers: expect.objectContaining({ 'If-Match': '2' }),
  }))
  expect(body.value).toBe('Saved outside the room')
  expect(revision.value).toBe('2')
})

it('rejoins with unsaved Markdown after an external save changes only the title', async () => {
  const { controls, form, body, revision, button, status, reportRevision } = refreshablePage()
  const fetch = vi.fn(async (_url, { method, headers, body }) => {
    if (method === 'DELETE') return new Response(null, { status: 204 })
    if (!method) return pageSnapshot({ markdown: 'Original body', title: 'Saved title' })
    if (headers['If-Match'] === '1') return Response.json({ revision: '2' }, { status: 409 })
    const request = JSON.parse(body)
    return Response.json({
      room: 'new-room', baseline: request.room ? null : 'Original body', after: request.snapshot ? 1 : 0,
      revision: request.snapshot ? '3' : '2', snapshot: null, accepted: Boolean(request.snapshot),
    })
  })
  vi.stubGlobal('fetch', fetch)
  bindPageDraft(controls)
  body.value = 'My unsaved Markdown'
  button.click()
  await vi.waitFor(() => expect(status.textContent).toBe('Session ended'))

  reportRevision()
  await vi.waitFor(() => expect(revision.value).toBe('3'))
  expect(form.elements['Page[h1]'].value).toBe('Saved title')
  expect(body.value).toBe('My unsaved Markdown')
  const requests = fetch.mock.calls.flatMap(([, options]) => options.body ? [JSON.parse(options.body)] : [])
  expect(requests).toContainEqual(expect.objectContaining({ room: 'new-room', content: 'My unsaved Markdown' }))
})

it.each([true, false])('checks campaign settings before refreshing a newer body (matching settings: %s)', async (matching) => {
  const { controls, body, revision, status, form } = refreshablePage()
  form.id = controls.dataset.formId = 'edit-Campaign-form'
  controls.dataset.bodyField = 'bodyMarkdown'
  controls.dataset.revisionConflict = 'The campaign has changed'
  controls.setAttribute('data-poll-presence', '')
  revision.removeAttribute('data-pw-page-revision')
  revision.removeAttribute('data-pw-server-revision')
  revision.dataset.pwDraftRevision = 'X-Pushword-Campaign-Revision'
  body.name = 'Campaign[bodyMarkdown]'
  revision.name = 'Campaign[_pwRevision]'
  form.querySelector('[name$="[publishedAt]"]').name = 'Campaign[publishedAt]'
  const subject = form.elements['Page[h1]']
  subject.name = 'Campaign[h1]'
  const fetch = vi.fn(async (url) => {
    if (url === '/draft') return Response.json({ collaborative: false, participants: [], revision: '2' })
    const snapshot = await pageSnapshot(matching ? { title: 'Saved subject' } : { title: 'Conflicting subject' }).text()
    return new Response(snapshot.replaceAll('Page[', 'Campaign[').replace('mainContent', 'bodyMarkdown'))
  })
  vi.stubGlobal('fetch', fetch)
  bindPageDraft(controls)
  if (!matching) subject.value = 'Local subject'

  await vi.waitFor(() => expect(status.textContent).toBe(matching ? 'Updated' : 'The campaign has changed'))
  expect(revision.value).toBe(matching ? '2' : '1')
  expect(body.value).toBe(matching ? 'Saved outside the room' : 'Original body')
  expect(subject.value).toBe(matching ? 'Saved subject' : 'Local subject')
})

it('applies the live body to Monaco and switches back to classic mode', async () => {
  document.body.innerHTML = `
    <div data-pw-page-draft data-url="/draft" data-token="csrf" data-connected="saved"
      data-updated="updated" data-classic="Classic mode" data-settings-pending="Save settings first"><button type="button">Join</button><span role="status"></span></div>
    <form data-pw-page-revision-form>
      <input data-pw-page-revision value="1">
      <textarea name="Page[mainContent]">Alpha omega.</textarea>
      <input name="Page[publishedAt]" value="2026-05-01T12:00">
      <button type="submit">Save</button>
    </form>`

  const form = document.querySelector('form')
  const input = form.querySelector('textarea')
  const controls = document.querySelector('[data-pw-page-draft]')
  const status = controls.querySelector('[role="status"]')
  const executeEdits = vi.fn((_origin, [{ range, text }]) => {
    input.setRangeText(text, range.startColumn - 1, range.endColumn - 1)
    input.dispatchEvent(new Event('input', { bubbles: true }))
  })
  input.pwMonaco = {
    editor: { getModel: () => ({ getPositionAt: (offset) => ({ lineNumber: 1, column: offset + 1 }) }), executeEdits },
  }

  const doc = new Y.Doc()
  seedDraft(doc, markdownModel, input.value)
  markdownModel.write(doc, input.value, 'Alpha lively omega.')
  const update = btoa(String.fromCharCode(...Y.encodeStateAsUpdate(doc)))
  const fetch = vi.fn(async (_url, { body }) => {
    const { after } = JSON.parse(body)
    return Response.json({
      revision: '2', room: 'a'.repeat(32), baseline: null,
      after: 1, snapshot: after === 0 ? update : null, accepted: false,
    })
  })
  vi.stubGlobal('fetch', fetch)
  bindPageDraft(controls)
  controls.querySelector('button').click()
  await vi.waitFor(() => expect(status.textContent).toBe('updated'))
  expect(executeEdits).toHaveBeenCalledOnce()
  expect(input.value).toBe('Alpha lively omega.')

  const submit = vi.fn((event) => {
    event.preventDefault()
    expect(input.value).toBe('Alpha lively omega.')
    expect(event.submitter).toBe(form.querySelector('button'))
  })
  form.addEventListener('submit', submit)
  form.requestSubmit(form.querySelector('button'))
  await vi.waitFor(() => expect(submit).toHaveBeenCalledOnce())
  expect(fetch).toHaveBeenCalledTimes(2)

  expect(form.querySelector('[data-pw-page-revision]').value).toBe('2')
  expect(controls.querySelector('button').textContent).toBe('Classic mode')

  const date = form.querySelector('[name$="[publishedAt]"]')
  date.value = ''
  date.dispatchEvent(new Event('change', { bubbles: true }))
  expect(status.textContent).toBe('Save settings first')
  controls.querySelector('button').click()
  await vi.waitFor(() => expect(controls.querySelector('button').textContent).toBe('Join'))
  expect(form.hasAttribute('data-pw-draft-active')).toBe(false)
  expect(fetch.mock.calls.filter(([, request]) => request.method === 'POST')).toHaveLength(2)
  doc.destroy()
})


it('leaves legacy serialized blocks to the regular editor', () => {
  document.body.innerHTML = `
    <div data-pw-page-draft><button type="button">Join</button><span role="status"></span></div>
    <form data-pw-page-revision-form>
      <textarea name="Page[mainContent]">{"blocks":[{"type":"paragraph","data":{"text":"Legacy body"}}]}</textarea>
    </form>`
  const controls = document.querySelector('[data-pw-page-draft]')
  bindPageDraft(controls)
  expect(controls.hidden).toBe(true)
  expect(document.querySelector('textarea').value).toContain('Legacy body')
})

it('offers live editing without switching modes or changing local edits', () => {
  document.body.innerHTML = `
    <div data-pw-page-draft data-join="Join live editing">
      <button type="button" aria-pressed="false">Collaborative mode</button>
      <span role="status"></span><span data-pw-collaboration-notice hidden>Another editor is present</span>
    </div>
    <form data-pw-page-revision-form>
      <input data-pw-page-revision value="4">
      <textarea name="Page[mainContent]">Saved body</textarea>
    </form>`
  const form = document.querySelector('form')
  const body = form.querySelector('textarea')
  const controls = document.querySelector('[data-pw-page-draft]')
  const button = controls.querySelector('button')
  const notice = controls.querySelector('[data-pw-collaboration-notice]')
  bindPageDraft(controls)
  body.value = 'My local edits'

  reportPresence(form, true)
  expect(notice.hidden).toBe(false)
  expect(button.textContent).toBe('Join live editing')
  expect(button.getAttribute('aria-pressed')).toBe('false')
  expect(body.value).toBe('My local edits')
  expect(form.querySelector('[data-pw-page-revision]').value).toBe('4')

  reportPresence(form, false)
  expect(notice.hidden).toBe(true)
  expect(button.textContent).toBe('Collaborative mode')
})

it('shows current collaborators with a separate API badge only in collaborative mode', async () => {
  const { controls, form, button, status } = pageDraftForm()
  controls.insertAdjacentHTML('beforebegin', '<button class="action-saveAndReturn"><span class="action-label">Save</span></button>')
  const saveLabel = document.querySelector('.action-saveAndReturn .action-label')
  const fetch = vi.fn(async (_url, { method }) => method === 'DELETE'
    ? new Response(null, { status: 204 })
    : Response.json({
      room: 'room', baseline: 'Original body', after: 0, revision: '1', snapshot: null, accepted: false,
    }))
  vi.stubGlobal('fetch', fetch)
  bindPageDraft(controls)

  const roster = controls.querySelector('[data-pw-collaboration-participants]')
  const editor = { id: 2, name: 'E\u0301lodie', api: false }
  const api = { id: 1, name: 'Robin $&', api: true }
  reportPresence(form, true, [editor, api])
  expect(roster.hidden).toBe(true)
  expect(roster.children).toHaveLength(0)

  button.click()
  await vi.waitFor(() => expect(status.textContent).toBe('Saved'))
  expect(saveLabel.textContent).toBe('Save')
  expect(roster.hidden).toBe(false)
  const [browserAvatar, apiAvatar] = roster.children
  expect(browserAvatar.textContent).toBe('É')
  expect(browserAvatar.querySelector('[data-pw-collaboration-api]')).toBeNull()
  expect(apiAvatar.textContent).toBe('R')
  expect(apiAvatar.title).toBe('Robin $& via API')
  expect(apiAvatar.querySelector('[role="img"]').getAttribute('aria-label')).toBe('Robin $& via API')
  expect(apiAvatar.querySelector('[data-pw-collaboration-api]')).not.toBeNull()
  const hues = [browserAvatar, apiAvatar].map((avatar) => avatar.style.getPropertyValue('--pw-avatar-hue'))
  expect(hues.every((hue) => /^\d{1,3}$/.test(hue) && Number(hue) < 360)).toBe(true)
  expect(new Set(hues).size).toBe(2)
  reportPresence(form, true, [editor, api])
  expect(roster.firstElementChild).toBe(browserAvatar)
  reportPresence(form, true, [api])
  expect(roster.children).toHaveLength(1)
  expect(roster.firstElementChild.title).toBe(apiAvatar.title)
  reportPresence(form, true)
  expect(roster.hidden).toBe(true)
  reportPresence(form, true, [api])
  expect(roster.hidden).toBe(false)

  button.click()
  await vi.waitFor(() => expect(button.getAttribute('aria-pressed')).toBe('false'))
  expect(roster.hidden).toBe(true)
})

it('warns when leaving with edits that could not be synced', async () => {
  const { controls, button, status, body, form, revision } = pageDraftForm()
  controls.dataset.localOnly = 'Save manually'
  const fetch = vi.fn().mockResolvedValueOnce(Response.json({
    room: 'room', baseline: body.value, after: 0, revision: '1', snapshot: null, accepted: false,
  })).mockRejectedValue(new Error('Offline'))
  vi.stubGlobal('fetch', fetch)
  bindPageDraft(controls)
  button.click()
  await vi.waitFor(() => expect(status.textContent).toBe('Saved'))
  body.value = 'Offline changes'
  body.dispatchEvent(new Event('input', { bubbles: true }))
  button.click()
  await vi.waitFor(() => expect(button.getAttribute('aria-pressed')).toBe('false'))
  expect(status.textContent).toBe('Save manually')
  expect(body.value).toBe('Offline changes')
  form.dispatchEvent(new Event('htmx:before:request'))
  confirmSave(form, revision, '2')
  expect(status.textContent).toBe('')
  expect(controls.dataset.state).toBeUndefined()
})

it('preserves a backward selection between separate incoming changes', async () => {
  const { controls, body, button, status } = pageDraftForm()
  const doc = new Y.Doc()
  seedDraft(doc, markdownModel, body.value)
  markdownModel.write(doc, body.value, 'New Original body!')
  const snapshot = btoa(String.fromCharCode(...Y.encodeStateAsUpdate(doc)))
  vi.stubGlobal('fetch', async () => Response.json({
    revision: '2', room: 'room', after: 1, snapshot, accepted: false,
  }))
  bindPageDraft(controls)
  body.setSelectionRange(1, 7, 'backward')
  button.click()
  await vi.waitFor(() => expect(status.textContent).toBe('Updated'))
  expect([body.selectionStart, body.selectionEnd, body.selectionDirection]).toEqual([5, 11, 'backward'])
  doc.destroy()
})

it('keeps form and toolbar history separate from keyboard and native body undo', async () => {
  vi.useFakeTimers()
  const { controls, body, form, publication, button } = pageDraftForm()
  form.insertAdjacentHTML('beforeend', '<div id="blocks"><div class="pw-link-context"><input></div></div>')
  body.dataset.editorjs = 'blocks'
  vi.stubGlobal('fetch', async () => Response.json({
    revision: '1', room: 'room', baseline: 'Original body', after: 0, snapshot: null, accepted: false,
  }))
  bindPageDraft(controls)
  button.click()
  await vi.advanceTimersByTimeAsync(0)
  body.value = 'Changed'
  body.dispatchEvent(new Event('input', { bubbles: true }))
  const key = async (target, key, options) => {
    const event = new KeyboardEvent('keydown', { bubbles: true, cancelable: true, key, ...options })
    target.dispatchEvent(event)
    await vi.advanceTimersByTimeAsync(0)
    return event.defaultPrevented
  }
  expect(await key(publication, 'z', { ctrlKey: true })).toBe(false)
  expect(await key(form.querySelector('.pw-link-context input'), 'z', { ctrlKey: true })).toBe(false)
  expect(await key(body, 'z', { ctrlKey: true, altKey: true })).toBe(false)
  expect(await key(body, 'z', { isComposing: true, ctrlKey: true })).toBe(false)
  expect(await key(body, 'z')).toBe(false)
  expect(await key(body, 's', { ctrlKey: true })).toBe(false)
  expect(body.value).toBe('Changed')
  const native = vi.fn()
  body.addEventListener('keydown', native)
  body.addEventListener('beforeinput', native)
  expect(await key(body, 'Z', { metaKey: true })).toBe(true)
  expect(native).not.toHaveBeenCalled()
  expect(body.value).toBe('Original body')
  expect(await key(body, 'y', { ctrlKey: true })).toBe(true)
  expect(body.value).toBe('Changed')
  for (const [inputType, expected] of [['historyUndo', 'Original body'], ['historyRedo', 'Changed']]) {
    const event = new InputEvent('beforeinput', { inputType, bubbles: true, cancelable: true })
    body.dispatchEvent(event)
    await vi.advanceTimersByTimeAsync(0)
    expect(event.defaultPrevented).toBe(true)
    expect(body.value).toBe(expected)
  }
  expect(native).not.toHaveBeenCalled()
  body.dispatchEvent(new InputEvent('beforeinput', { inputType: 'insertText', bubbles: true }))
  expect(native).toHaveBeenCalledOnce()
  expect(await key(body, 'z', { ctrlKey: true })).toBe(true)
  expect(body.value).toBe('Original body')
  expect(await key(body, 'Z', { shiftKey: true, ctrlKey: true })).toBe(true)
  expect(body.value).toBe('Changed')
})

it('defers remote rendering while typing and leaves the update visible across idle polls', async () => {
  vi.useFakeTimers()
  const { controls, button, status, body, form } = pageDraftForm()
  form.insertAdjacentHTML('beforeend', '<div id="blocks"><input></div>')
  body.dataset.editorjs = 'blocks'
  const field = form.querySelector('#blocks input')
  const doc = new Y.Doc()
  seedDraft(doc, markdownModel, body.value)
  markdownModel.write(doc, body.value, 'Remote edit')
  const update = btoa(String.fromCharCode(...Y.encodeStateAsUpdate(doc)))
  vi.stubGlobal('fetch', async (_url, { method, body: request }) => {
    if (method === 'DELETE') return new Response(null, { status: 204 })
    const { room, after } = JSON.parse(request)
    return Response.json({
      revision: room ? '2' : '1', room: 'room', baseline: 'Original body', after: room ? 1 : 0,
      snapshot: room && !after ? update : null, accepted: false,
    })
  })
  bindPageDraft(controls)
  const input = () => field.dispatchEvent(new Event('input', { bubbles: true }))
  input()
  expect(status.textContent).toBe('')
  button.click()
  await vi.advanceTimersByTimeAsync(0)
  expect(controls.dataset.state).toBe('connected')
  input()
  expect(status.textContent).toBe('Saving')
  await vi.advanceTimersByTimeAsync(350)
  expect(body.value).toBe('Original body')
  await vi.advanceTimersByTimeAsync(700)
  expect(body.value).toBe('Remote edit')
  expect(status.textContent).toBe('Updated')
  expect(controls.dataset.state).toBe('updated')
  button.click()
  await vi.advanceTimersByTimeAsync(0)
  expect(controls.dataset.state).toBeUndefined()
  expect(status.textContent).toBe('')
  doc.destroy()
})

it.each(['', '2026-01-03T11:00'])('auto-joins only when configured regardless of publication date (%s)', async date => {
  vi.useFakeTimers()
  const { controls, button, publication, body } = pageDraftForm()
  controls.dataset.autoJoin = ''
  publication.value = date
  body.dataset.pwBaselinePending = '1'
  const fetch = vi.fn(async () => Response.json({
    revision: '1', room: 'room', baseline: 'Original body', after: 0, snapshot: null, accepted: false,
  }))
  vi.stubGlobal('fetch', fetch)
  bindPageDraft(controls)
  window.dispatchEvent(new Event('load'))
  await vi.advanceTimersByTimeAsync(0)
  expect(fetch).not.toHaveBeenCalled()
  body.value = 'Normalized body'
  delete body.dataset.pwBaselinePending
  body.dispatchEvent(new Event('pw:baseline-ready', { bubbles: true }))
  await vi.advanceTimersByTimeAsync(350)
  expect(button.getAttribute('aria-pressed')).toBe('true')
  expect(controls.dataset.state).toBe('connected')
  expect(fetch).toHaveBeenCalledTimes(2)
  expect(fetch.mock.calls.map(([, request]) => JSON.parse(request.body).snapshot)).toEqual([undefined, undefined])
  button.click()
  await vi.advanceTimersByTimeAsync(700)
  expect(button.getAttribute('aria-pressed')).toBe('false')
})

it.each(['recovery', 'conflict'])('leaves %s for the author to resolve before joining', async reason => {
  vi.useFakeTimers()
  const { controls, button, revision } = pageDraftForm()
  controls.dataset.autoJoin = ''
  if (reason === 'recovery') document.body.insertAdjacentHTML('beforeend', '<div id="pw-unsaved-banner"></div>')
  else revision.dataset.pwServerRevision = '2'
  vi.stubGlobal('fetch', vi.fn())
  bindPageDraft(controls)
  window.dispatchEvent(new Event('load'))
  await vi.advanceTimersByTimeAsync(700)
  expect(button.getAttribute('aria-pressed')).toBeNull()
  expect(fetch).not.toHaveBeenCalled()
})

it('submits the latest shared cursor, resumes after a failed request and rejoins after a save', async () => {
  vi.useFakeTimers()
  const { controls, button, status, body, form, revision } = pageDraftForm()
  controls.dataset.buffered = 'Shared. Save to apply.'
  const fetch = vi.fn(async (_url, { method, body: request }) => {
    if (method === 'DELETE') return new Response(null, { status: 204 })
    const { after, snapshot } = JSON.parse(request)
    return Response.json({
      revision: revision.value, room: 'room-' + revision.value, after: after + Number(Boolean(snapshot)),
      baseline: revision.value === '1' ? 'Original body' : 'Next', snapshot: null, accepted: Boolean(snapshot),
    })
  })
  vi.stubGlobal('fetch', fetch)
  const cursor = () => {
    const formData = new FormData()
    form.dispatchEvent(Object.assign(new Event('formdata'), { formData }))
    return formData.get('_pwDraft')
  }
  bindPageDraft(controls)
  expect(cursor()).toBeNull()
  button.click()
  await vi.advanceTimersByTimeAsync(0)
  expect(cursor()).toBe('room-1:0')
  expect(status.textContent).toBe('Saved')
  body.value = 'Updated'
  await vi.advanceTimersByTimeAsync(350)
  expect(status.textContent).toBe('Shared. Save to apply.')
  expect(cursor()).toBe('room-1:1')
  form.dispatchEvent(new Event('htmx:before:request'))
  body.value = 'Next'
  await vi.advanceTimersByTimeAsync(350)
  expect(fetch).toHaveBeenCalledTimes(2)
  form.dispatchEvent(new Event('htmx:error'))
  await vi.advanceTimersByTimeAsync(350)
  expect(cursor()).toBe('room-1:2')
  form.dispatchEvent(new Event('htmx:before:request'))
  confirmSave(form, revision, '2')
  expect(cursor()).toBeNull()
  await vi.advanceTimersByTimeAsync(0)
  expect(button.getAttribute('aria-pressed')).toBe('true')
  expect(status.textContent).toBe('Saved')
  expect(cursor()).toBe('room-2:0')
  expect(body.value).toBe('Next')
})

it('waits for page load before joining once, even without a block editor', async () => {
  vi.useFakeTimers()
  const { controls, button } = pageDraftForm()
  controls.dataset.autoJoin = ''
  const readyState = vi.spyOn(document, 'readyState', 'get').mockReturnValue('interactive')
  const fetch = vi.fn(async (_url, { method }) => method === 'DELETE'
    ? new Response(null, { status: 204 })
    : Response.json({ room: 'room', revision: '1', after: 0, baseline: 'Original body', snapshot: null }))
  vi.stubGlobal('fetch', fetch)
  try {
    bindPageDraft(controls)
    await vi.advanceTimersByTimeAsync(0)
    expect(fetch).not.toHaveBeenCalled()
    window.dispatchEvent(new Event('load'))
    await vi.advanceTimersByTimeAsync(0)
    expect(button.getAttribute('aria-pressed')).toBe('true')
    button.click()
    await vi.advanceTimersByTimeAsync(0)
    window.dispatchEvent(new Event('load'))
    await vi.advanceTimersByTimeAsync(0)
    expect(button.getAttribute('aria-pressed')).toBe('false')
  } finally {
    readyState.mockRestore()
  }
})

it.each(['Campaign', 'EmailBlock'])('keeps %s live after a settings save, including typing during the request', async entity => {
  vi.useFakeTimers()
  const { controls, form, body, revision, button, status } = pageDraftForm()
  controls.dataset.formId = form.id = 'edit-form'
  controls.dataset.bodyField = 'bodyMarkdown'
  controls.dataset.autoJoin = ''
  body.name = `${entity}[bodyMarkdown]`
  revision.removeAttribute('data-pw-page-revision')
  const header = entity === 'Campaign' ? 'X-Pushword-Campaign-Revision' : 'X-Pushword-Email-Block-Revision'
  revision.dataset.pwDraftRevision = header
  const joins = []
  const writes = []
  vi.stubGlobal('fetch', vi.fn(async (_url, { method, headers, body: data }) => {
    if (method === 'DELETE') return new Response(null, { status: 204 })
    const { room, content } = JSON.parse(data)
    if (!room) joins.push(headers['If-Match'])
    if (content) writes.push(content)
    return Response.json({
      room: 'room-' + joins.length, baseline: body.defaultValue, after: writes.length,
      revision: content ? '3' : revision.value, snapshot: null, accepted: Boolean(content),
    })
  }))
  bindPageDraft(controls)
  await vi.advanceTimersByTimeAsync(0)
  expect(status.textContent).toBe('Saved')
  form.dispatchEvent(new Event('htmx:before:request'))
  body.value = 'Typed during save'
  body.dispatchEvent(new Event('input', { bubbles: true }))
  revision.value = '2'
  form.dispatchEvent(new CustomEvent('htmx:after:request', {
    detail: { ctx: { response: new Response(null, { status: 204, headers: { [header]: '2' } }) } },
  }))
  await vi.advanceTimersByTimeAsync(350)
  expect(joins).toEqual(['1', '2'])
  expect(writes).toEqual(['Typed during save'])
  expect(button.getAttribute('aria-pressed')).toBe('true')
  expect(status.textContent).toBe('Saved')
  expect(new FormData(form).has('_pwDraft')).toBe(false)
})

it('suspends newsletter presence polling while hidden and resumes in the foreground', async () => {
  vi.useFakeTimers()
  const { controls } = pageDraftForm()
  controls.dataset.pollPresence = ''
  const hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(true)
  try {
    vi.stubGlobal('fetch', vi.fn(async () => Response.json({ collaborative: false, participants: [] })))
    bindPageDraft(controls)
    await vi.advanceTimersByTimeAsync(6000)
    expect(fetch).not.toHaveBeenCalled()
    hidden.mockReturnValue(false)
    await vi.advanceTimersByTimeAsync(3000)
    expect(fetch).toHaveBeenCalledOnce()
  } finally {
    hidden.mockRestore()
  }
})
