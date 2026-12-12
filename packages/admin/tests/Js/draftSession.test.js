// @vitest-environment jsdom
import * as Y from 'yjs'
import { afterEach, expect, it, vi } from 'vitest'
import { carouselModel, draftCarousel, equalJson, mapOffset, markdownModel, openDraft, reconcileJson, seedDraft, textChange, textChanges } from '../../src/Resources/assets/admin.draftSession.js'

const sessions = []

afterEach(() => {
  sessions.splice(0).forEach((session) => session.close())
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

function sharedRoom(baseline) {
  const id = 'a'.repeat(32)
  const room = { offline: false, stale: false, invalid: false, lateJoin: false, content: baseline, legacyUpdates: [] }
  let cursor = 0
  let snapshot = null
  vi.stubGlobal('fetch', vi.fn(async (_url, { body, headers, method }) => {
    if (method === 'DELETE') return new Response(null, { status: 204 })
    if (room.offline) throw new Error('Connection interrupted')
    if (room.stale) return new Response(null, { status: 409 })
    const message = JSON.parse(body)
    const joining = message.room === null
    if (joining) expect(headers['If-Match']).toBe('1')
    else expect(message.room).toBe(id)
    const accepted = Boolean(message.snapshot && message.after === cursor)
    if (accepted && room.invalid) {
      return Response.json({ violations: [{ path: 'slides', message: 'Invalid' }] }, { status: 422 })
    }
    if (accepted) {
      room.content = message.content
      snapshot = message.snapshot
      cursor++
    }
    return Response.json({
      revision: String(cursor + 1),
      room: id,
      baseline: joining && snapshot === null ? baseline : null,
      after: cursor,
      snapshot: !accepted && (joining || message.after < cursor) ? snapshot : null,
      accepted,
      anchor: joining && room.lateJoin && snapshot ? { baseline, snapshot: null } : null,
      legacyUpdates: joining && snapshot === null ? room.legacyUpdates : [],
    })
  }))
  return room
}

function participant(initial, model = markdownModel) {
  let value = initial
  const status = vi.fn()
  const session = openDraft({
    url: '/draft', token: 'token', revision: '1', model, status,
    view: { read: () => value, equal: equalJson, apply: (next) => { value = next } },
  })
  sessions.push(session)
  return {
    ...session, status,
    get value() { return value },
    type(next) {
      value = next
      session.capture()
    },
  }
}

it('merges edits in the same sentence, keeps pending edits on disconnect, and restores a draft after reopening', async () => {
  const room = sharedRoom('Alpha middle omega.')
  const alice = participant('Alpha middle omega.')
  const bob = participant('Alpha middle omega.')
  expect(await alice.flush()).toBe(true)
  expect(await bob.flush()).toBe(true)
  room.offline = true
  alice.type('Alpha lovely middle omega.')
  bob.type('Alpha middle omega ending.')
  expect(await bob.flush()).toBe(false)
  expect(bob.value).toBe('Alpha middle omega ending.')
  expect(bob.status).toHaveBeenLastCalledWith('offline')
  room.offline = false
  expect(await alice.flush()).toBe(true)
  expect(await bob.flush()).toBe(true)
  expect(await alice.flush()).toBe(true)
  expect(room.content).toBe('Alpha lovely middle omega ending.')
  expect(alice.value).toBe(room.content)
  expect(bob.value).toBe(alice.value)
  const reopened = participant('Alpha middle omega.')
  expect(await reopened.flush()).toBe(true)
  expect(reopened.value).toBe(bob.value)
  room.stale = true
  expect(await bob.flush()).toBe(false)
  expect(bob.status).toHaveBeenLastCalledWith('stale')
  expect(bob.value).toBe(alice.value)
})

it('renews the same browser presence at a lower polling rate in a hidden tab', async () => {
  vi.useFakeTimers()
  try {
    const room = sharedRoom('Initial text')
    const editor = participant('Initial text')
    expect(await editor.flush()).toBe(true)
    const headers = fetch.mock.calls[0][1].headers
    expect(headers['X-Collaboration-Tab']).toMatch(/^[a-f0-9]{32}$/)
    vi.spyOn(document, 'hidden', 'get').mockReturnValue(true)

    // Put the next poll exactly on the presence deadline.
    vi.setSystemTime(Date.now() - 150)
    await vi.advanceTimersByTimeAsync(3149)
    expect(fetch).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(1)
    expect(fetch).toHaveBeenCalledTimes(2)
    expect(fetch.mock.calls[1][1].headers['X-Collaboration-Tab']).toBe(headers['X-Collaboration-Tab'])
    await vi.advanceTimersByTimeAsync(3150)
    expect(fetch).toHaveBeenCalledTimes(3)

    // An explicit save must still send edits if a background poll was just skipped.
    editor.type('Edited text')
    vi.advanceTimersByTime(350)
    expect(await editor.flush()).toBe(true)
    expect(room.content).toBe('Edited text')
  } finally {
    vi.useRealTimers()
  }
})

it('keeps collaborative edits on the original slide after a concurrent reorder', async () => {
  const original = { slides: [{ title: 'A nice hike' }, { title: 'Another slide' }] }
  sharedRoom(JSON.stringify(original))
  const start = () => draftCarousel(structuredClone(original))
  const alice = participant(start(), carouselModel)
  const bob = participant(start(), carouselModel)
  expect(await alice.flush()).toBe(true)
  expect(await bob.flush()).toBe(true)
  const moved = start()
  moved.slides.reverse()
  alice.type(moved)
  const edited = start()
  edited.slides[0].title = 'A very nice hike'
  bob.type(edited)
  expect(await alice.flush()).toBe(true)
  expect(await bob.flush()).toBe(true)
  expect(await alice.flush()).toBe(true)
  expect(alice.value.slides.map((slide) => slide.title)).toEqual(['Another slide', 'A very nice hike'])
  expect(bob.value).toEqual(alice.value)
})

it('edits Unicode without splitting a surrogate pair', () => {
  expect(textChange('A 🥾!', 'A 🧭!')).toEqual({ from: 2, to: 4, insert: '🧭' })
  expect(textChange('A 🥾!', 'A 🥾 good hike!')).toEqual({ from: 4, to: 4, insert: ' good hike' })
})

it('reconciles remote JSON in place and ignores inherited property keys', () => {
  const slide = { title: 'A' }
  const target = { slides: [slide, { title: 'B' }], video: '' }
  reconcileJson(target, JSON.parse('{"slides":[{"title":"Changed"}],"__proto__":{"polluted":true}}'))
  expect(target).toEqual({ slides: [{ title: 'Changed' }] })
  expect(target.slides[0]).toBe(slide)
  expect(Object.getPrototypeOf(target)).toBe(Object.prototype)
})

it('keeps empty title text mergeable instead of replacing the slide field', () => {
  const doc = new Y.Doc()
  const original = draftCarousel({ slides: [{}] })
  carouselModel.seed(doc, JSON.stringify(original))
  const next = draftCarousel({ slides: [{ title: 'New' }] })
  carouselModel.write(doc, original, next)
  carouselModel.write(doc, next, original)
  expect(carouselModel.read(doc)).toEqual(original)
})

it('keeps a rejected projection local and submits it after the editor corrects it', async () => {
  const room = sharedRoom('First version')
  const editor = participant(room.content)
  expect(await editor.flush()).toBe(true)
  room.invalid = true
  editor.type('Invalid version')
  expect(await editor.flush()).toBe(false)
  expect(editor.status).toHaveBeenLastCalledWith('invalid', [{ path: 'slides', message: 'Invalid' }])
  expect(room.content).toBe('First version')
  expect(editor.value).toBe('Invalid version')
  room.invalid = false
  editor.type('Corrected version')
  expect(await editor.flush()).toBe(true)
  expect(room.content).toBe('Corrected version')
})

it('imports the existing saved draft before writing its content to the database', async () => {
  const room = sharedRoom('Alpha omega')
  const previous = new Y.Doc()
  seedDraft(previous, markdownModel, room.content)
  const vector = Y.encodeStateVector(previous)
  markdownModel.write(previous, room.content, 'Alpha archived omega')
  room.legacyUpdates.push(btoa(String.fromCharCode(...Y.encodeStateAsUpdate(previous, vector))))
  const editor = participant(room.content)
  expect(await editor.flush()).toBe(true)
  expect(editor.value).toBe('Alpha archived omega')
  expect(room.content).toBe(editor.value)
  previous.destroy()
})

it('renews presence for the same tab and releases only that tab on close', async () => {
  const clock = vi.spyOn(Date, 'now').mockReturnValue(10_000)
  sharedRoom('Page')
  const editor = participant('Page')
  expect(await editor.flush()).toBe(true)
  const tab = fetch.mock.calls[0][1].headers['X-Collaboration-Tab']
  expect(tab).toMatch(/^[a-f0-9]{32}$/)
  expect(await editor.flush()).toBe(true)
  expect(fetch.mock.calls[1][1].headers['X-Collaboration-Tab']).toBeUndefined()
  clock.mockReturnValue(13_001)
  expect(await editor.flush()).toBe(true)
  expect(fetch.mock.calls[2][1].headers['X-Collaboration-Tab']).toBe(tab)

  editor.close()
  editor.close()
  expect(fetch.mock.calls).toHaveLength(4)
  expect(fetch).toHaveBeenLastCalledWith('/draft', expect.objectContaining({
    method: 'DELETE', headers: { 'X-Collaboration-Token': 'token', 'X-Collaboration-Tab': tab },
  }))
})

it('merges text typed in classic mode before joining an already advanced session', async () => {
  const original = 'Alpha middle omega.'
  const room = sharedRoom(original)
  const first = participant(original)
  expect(await first.flush()).toBe(true)
  first.type('Alpha lovely middle omega.')
  expect(await first.flush()).toBe(true)
  room.lateJoin = true

  const second = participant(original)
  second.type('Alpha middle omega today.')
  expect(await second.flush()).toBe(true)
  expect(room.content).toBe('Alpha lovely middle omega today.')
  expect(second.value).toBe(room.content)
  expect(await first.flush()).toBe(true)
  expect(first.value).toBe(room.content)
})

it('merges separate changes around another participant’s edit without replacing the middle', async () => {
  const room = sharedRoom('Alpha 🥾\n\nMiddle text\n\nOmega')
  const alice = participant(room.content)
  const bob = participant(room.content)
  await Promise.all([alice.flush(), bob.flush()])
  alice.type('Alpha 🧭\n\nMiddle text\n\nFinish')
  bob.type('Alpha 🥾\n\nMiddle shared text\n\nOmega')
  await bob.flush()
  expect(await alice.flush()).toBe(true)
  expect(room.content).toBe('Alpha 🧭\n\nMiddle shared text\n\nFinish')
})

it('undoes and redoes only local changes, even with remote edits in the same paragraph', async () => {
  const room = sharedRoom('Alpha omega')
  const alice = participant(room.content)
  const bob = participant(room.content)
  await Promise.all([alice.flush(), bob.flush()])
  alice.type('Alpha local omega')
  await alice.flush()
  await bob.flush()
  await bob.history('undo')
  expect(bob.value).toBe('Alpha local omega')
  bob.type('Alpha local omega shared')
  await bob.flush()
  await alice.flush()
  await alice.history('undo')
  expect(alice.value).toBe('Alpha omega shared')
  await alice.flush()
  await bob.flush()
  expect(bob.value).toBe(alice.value)
  await alice.history('redo')
  expect(alice.value).toBe('Alpha local omega shared')
  expect(await alice.flush()).toBe(true)
  expect(room.content).toBe(alice.value)
})

it('does not send an unfinished composition on explicit save or record it in history', async () => {
  const room = sharedRoom('Original')
  let value = room.content
  let composing = false
  const session = openDraft({
    url: '/draft', revision: '1', model: markdownModel, status: vi.fn(),
    view: { read: () => value, wait: () => composing, equal: equalJson, apply: next => { value = next } },
  })
  sessions.push(session)
  expect(await session.flush()).toBe(true)
  composing = true
  value = 'Unfinished'
  session.capture()
  expect(await session.flush()).toBe(false)
  expect(room.content).toBe('Original')
  composing = false
  value = 'Finished'
  expect(await session.flush()).toBe(true)
  expect(room.content).toBe('Finished')
})

it('reports a proxy size rejection even when the response is HTML', async () => {
  const room = sharedRoom('Original')
  const editor = participant(room.content)
  await editor.flush()
  editor.type('Large')
  fetch.mockResolvedValueOnce(new Response('<html>Too large</html>', { status: 413 }))
  expect(await editor.flush()).toBe(false)
  expect(editor.status).toHaveBeenLastCalledWith('tooLarge')
  expect(editor.value).toBe('Large')
  editor.type('Smaller')
  expect(await editor.flush()).toBe(true)
  expect(room.content).toBe('Smaller')
})

it('applies a remote deletion of the entire body when joining late', async () => {
  const room = sharedRoom('To remove')
  const alice = participant(room.content)
  await alice.flush()
  alice.type('')
  await alice.flush()
  room.lateJoin = true
  const bob = participant('To remove')
  expect(await bob.flush()).toBe(true)
  expect(bob.value).toBe('')
  bob.type('First line')
  await bob.flush()
  expect(room.content).toBe('First line')
})

it('finishes an explicit save after an idle poll misses a competing write', async () => {
  vi.useFakeTimers()
  const room = sharedRoom('Start end')
  const alice = participant(room.content)
  await alice.flush()
  try {
    const { promise, resolve } = Promise.withResolvers()
    const exchange = fetch.getMockImplementation()
    fetch.mockImplementationOnce(async (...args) => {
      const idle = await exchange(...args)
      await promise
      return idle
    })
    await vi.advanceTimersByTimeAsync(350)
    const carol = participant(room.content)
    await carol.flush()
    carol.type('Start shared end')
    await carol.flush()
    alice.type('Start end local')
    const save = alice.flush()
    resolve()
    expect(await save).toBe(true)
    expect(room.content).toBe('Start shared end local')
  } finally {
    vi.useRealTimers()
  }
})

it('spaces failed polls out, reconnects immediately online and stops on close', async () => {
  vi.useFakeTimers()
  try {
    const room = sharedRoom('Initial')
    const editor = participant(room.content)
    await editor.flush()
    editor.type('Offline edit')
    room.offline = true
    await vi.advanceTimersByTimeAsync(350)
    expect(editor.status).toHaveBeenLastCalledWith('offline')
    await vi.advanceTimersByTimeAsync(700)
    expect(fetch).toHaveBeenCalledTimes(2)
    await vi.advanceTimersByTimeAsync(350)
    expect(fetch).toHaveBeenCalledTimes(3)
    await vi.advanceTimersByTimeAsync(1750)
    expect(fetch).toHaveBeenCalledTimes(3)
    room.offline = false
    window.dispatchEvent(new Event('online'))
    await vi.advanceTimersByTimeAsync(0)
    expect(room.content).toBe('Offline edit')
    expect(editor.status).toHaveBeenLastCalledWith('connected')
    await vi.advanceTimersByTimeAsync(350)
    expect(fetch).toHaveBeenCalledTimes(5)
    editor.close()
    window.dispatchEvent(new Event('online'))
    await vi.advanceTimersByTimeAsync(10000)
    expect(fetch).toHaveBeenCalledTimes(6)
  } finally {
    vi.useRealTimers()
  }
})

it('maps offsets in UTF-16 across insertion, deletion and replacement', () => {
  const original = 'Alpha 🥾 then beta.'
  const next = 'Alpha 🧭 and then !'
  const changes = textChanges(original, next)
  expect(changes).toEqual([
    { from: 6, to: 8, insert: '🧭' },
    { from: 9, to: 9, insert: 'and ' },
    { from: 14, to: 19, insert: '!' },
  ])
  const map = mapOffset(original, next)
  expect([0, 6, 8, 12, 14, 17, 19].map(map)).toEqual([0, 6, 8, 16, 18, 19, 19])
  expect(mapOffset('abc', 'a+bc')(1)).toBe(1)
  expect(mapOffset('abc', 'ac')(2)).toBe(1)
})

it('preserves complete lines between large edits and falls back on a full rewrite', () => {
  const before = 'a'.repeat(500)
  const after = 'b'.repeat(500)
  expect(textChanges(before + '\nStable\nOld', after + '\nStable\nNew')).toEqual([
    { from: 0, to: 501, insert: after + '\n' },
    { from: 508, to: 511, insert: 'New' },
  ])
  const long = 'a\n'.repeat(300)
  expect(textChanges(long, 'b')).toEqual([{ from: 0, to: long.length, insert: 'b' }])
})

it('includes typing still in the block editor when the save response arrives', async () => {
  const room = sharedRoom('Initial')
  let field = room.content
  let blocks = room.content
  const saved = vi.fn()
  const session = openDraft({
    url: '/draft', revision: '1', model: markdownModel, status: vi.fn(),
    view: {
      prepare: async () => { field = blocks },
      read: () => field,
      equal: equalJson,
      apply: next => { blocks = field = next },
      saved,
    },
  })
  sessions.push(session)
  await session.flush()
  const exchange = fetch.getMockImplementation()
  fetch.mockImplementationOnce(async (...args) => {
    const response = await exchange(...args)
    blocks = 'Still typing'
    return response
  })
  blocks = 'First edit'
  expect(await session.flush()).toBe(true)
  expect(saved).toHaveBeenNthCalledWith(2, '2', false)
  expect(saved).toHaveBeenLastCalledWith('3', true)
  expect(room.content).toBe('Still typing')
})

it('separates typing bursts across a remote update, even inside the undo grouping delay', async () => {
  const room = sharedRoom('Start middle end')
  const alice = participant(room.content)
  const bob = participant(room.content)
  await Promise.all([alice.flush(), bob.flush()])
  alice.type('First middle end')
  await alice.flush()
  await bob.flush()
  bob.type('First middle last')
  await bob.flush()
  await alice.flush()
  alice.type('First new middle last')
  await alice.history('undo')
  expect(alice.status).toHaveBeenLastCalledWith('pending')
  expect(alice.value).toBe('First middle last')
  await alice.history('undo')
  expect(alice.value).toBe('Start middle last')
})

it('captures a freshly exported block before undo and does not echo the render', async () => {
  const room = sharedRoom('Before')
  let field = room.content
  let blocks = field
  const apply = vi.fn(next => {
    blocks = field = next
    editor.capture()
  })
  const status = vi.fn()
  const editor = openDraft({
    url: '/draft', revision: '1', model: markdownModel, status,
    view: { prepare: async () => { field = blocks }, read: () => field, equal: equalJson, apply },
  })
  sessions.push(editor)
  await editor.flush()
  expect(apply).not.toHaveBeenCalled()
  blocks = 'Typed'
  await editor.history('undo')
  expect(blocks).toBe('Before')
  expect(status).toHaveBeenLastCalledWith('pending')
  expect(await editor.flush()).toBe(true)
  expect(apply).toHaveBeenCalledOnce()
  await editor.history('redo')
  expect(blocks).toBe('Typed')
  await editor.flush()
  expect(room.content).toBe('Typed')
})

it('waits for composition even when it starts during preparation or a server request', async () => {
  const room = sharedRoom('Initial')
  const alice = participant(room.content)
  let current = room.content
  let composing = false
  const prepare = vi.fn()
  const apply = vi.fn(next => { current = next })
  const editor = openDraft({
    url: '/draft', revision: '1', model: markdownModel, status: vi.fn(),
    view: { prepare, read: () => current, wait: () => composing, equal: equalJson, apply },
  })
  sessions.push(editor)
  await Promise.all([alice.flush(), editor.flush()])
  alice.type('Remote')
  await alice.flush()
  for (const stage of ['prepare', 'request', 'apply']) {
    composing = false
    const start = () => { composing = true }
    if (stage === 'prepare') prepare.mockImplementationOnce(start)
    if (stage === 'request') {
      const exchange = fetch.getMockImplementation()
      fetch.mockImplementationOnce(async (...args) => { start(); return exchange(...args) })
    }
    if (stage === 'apply') prepare.mockImplementationOnce(() => {}).mockImplementationOnce(start)
    const calls = fetch.mock.calls.length
    expect(await editor.flush()).toBe(false)
    expect(fetch.mock.calls.length - calls).toBe(stage === 'prepare' ? 0 : 1)
    expect(current).toBe('Initial')
    expect(apply).not.toHaveBeenCalled()
  }
  composing = false
  expect(await editor.flush()).toBe(true)
  expect(current).toBe('Remote')
})

it('does not confirm a save after closing mid-render', async () => {
  const room = sharedRoom('Initial')
  const alice = participant(room.content)
  await alice.flush()
  alice.type('Remote')
  await alice.flush()
  const saved = vi.fn()
  const editor = openDraft({
    url: '/draft', revision: '1', model: markdownModel, status: vi.fn(),
    view: { read: () => 'Initial', equal: equalJson, apply: () => editor.close(), saved },
  })
  expect(await editor.flush()).toBe(false)
  expect(saved).not.toHaveBeenCalled()
})

it('rejoins a buffered page after a classic edit without inserting the shared text twice', async () => {
  const room = sharedRoom('Initial')
  room.lateJoin = true
  const bob = participant('Initial')
  const alice = participant('Initial')
  expect(alice.snapshot()).toBeUndefined()
  await alice.flush()
  alice.type('Initial shared')
  expect(alice.snapshot()).toBeUndefined()
  await alice.flush()
  await bob.flush()
  expect(bob.value).toBe('Initial shared')
  const resume = alice.snapshot()
  expect(resume.room).toBe('a'.repeat(32))
  alice.close()
  bob.type('Peer Initial shared')
  await bob.flush()
  let value = 'Initial shared local'
  const rejoined = openDraft({
    url: '/draft', token: 'token', revision: '1', model: markdownModel, status: vi.fn(),
    initial: 'Initial shared', resume,
    view: { read: () => value, equal: equalJson, apply: next => { value = next } },
  })
  sessions.push(rejoined)
  expect(await rejoined.flush()).toBe(true)
  expect(value).toBe('Peer Initial shared local')
  expect(room.content).toBe(value)
})

it('undoes only the local typing on a slide moved and edited by another participant', async () => {
  const initial = draftCarousel({ slides: [{ title: 'Alpha omega' }, { title: 'Two' }] })
  const room = sharedRoom(JSON.stringify(initial))
  const alice = participant(initial, carouselModel)
  const bob = participant(initial, carouselModel)
  await Promise.all([alice.flush(), bob.flush()])

  const local = structuredClone(initial)
  local.slides[0].title = 'Alpha local omega'
  alice.type(local)
  await alice.flush()
  await bob.flush()
  const moved = structuredClone(bob.value)
  moved.slides.reverse()
  bob.type(moved)
  const remote = structuredClone(moved)
  remote.slides[1].title += ' today'
  bob.type(remote)
  await bob.flush()
  await alice.flush()

  expect(await alice.history('undo')).toBe(true)
  expect(alice.value.slides.map(slide => slide.title)).toEqual(['Two', 'Alpha omega today'])
  await alice.flush()
  await bob.flush()
  expect(bob.value).toEqual(alice.value)
  expect(await alice.history('redo')).toBe(true)
  await alice.flush()
  expect(JSON.parse(room.content)).toEqual(remote)
})

it('maps inserted, moved and deleted slides to their previous panels, including during local undo', async () => {
  const initial = draftCarousel({ slides: [{ title: 'One' }, { title: 'Two' }] })
  sharedRoom(JSON.stringify(initial))
  const alice = participant(initial, carouselModel)
  let current = initial
  const apply = vi.fn(value => { current = value })
  const bob = openDraft({
    model: carouselModel, url: '/draft', revision: '1', status: vi.fn(),
    view: { read: () => current, equal: equalJson, apply },
  })
  sessions.push(bob)
  await Promise.all([alice.flush(), bob.flush()])
  alice.type(draftCarousel({ slides: [{ title: 'Two' }, { title: 'New' }, { title: 'One' }] }))
  await alice.flush()
  await bob.flush()
  expect(apply).toHaveBeenLastCalledWith(alice.value, [1, -1, 0])

  current = draftCarousel({ slides: [{ title: 'New' }, { title: 'One' }] })
  bob.capture()
  await bob.history('undo')
  expect(apply).toHaveBeenLastCalledWith(alice.value, [-1, 0, 1])
  await bob.history('redo')
  expect(apply).toHaveBeenLastCalledWith(current, [1, 2])
})

it('does not undo a carousel change while a gesture or composition is in progress', async () => {
  let value = draftCarousel({ slides: [{ title: 'Initial' }] })
  sharedRoom(JSON.stringify(value))
  let waiting = false
  const equal = vi.fn(equalJson)
  const session = openDraft({
    model: carouselModel, url: '/draft', revision: '1', status: vi.fn(),
    view: { read: () => value, wait: () => waiting, equal, apply: next => { value = next } },
  })
  sessions.push(session)
  await session.flush()
  value = { ...value }
  session.capture()
  expect(equal).toHaveBeenCalledOnce()
  equal.mockClear()
  expect(await session.flush()).toBe(true)
  expect(equal).not.toHaveBeenCalled()
  value = draftCarousel({ slides: [{ title: 'Local' }] })
  session.capture()
  waiting = true
  await session.history('undo')
  expect(value.slides[0].title).toBe('Local')
  waiting = false
  await session.history('undo')
  expect(value.slides[0].title).toBe('Initial')
})
