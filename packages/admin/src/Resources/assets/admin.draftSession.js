import { diffChars, diffLines } from 'diff'
import * as Y from 'yjs'

const LOCAL = Symbol('local')
const REMOTE = Symbol('remote')
const PRESENCE_INTERVAL_MS = 3000

function presenceTab() {
  const bytes = crypto.getRandomValues(new Uint8Array(16))
  return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('')
}

export function textChange(previous, next) {
  let from = 0
  while (from < previous.length && from < next.length && previous[from] === next[from]) from++
  // A text position should never split a surrogate pair.
  if (from > 0 && /[\uD800-\uDBFF]/.test(previous[from - 1])) from--
  let end = previous.length
  let nextEnd = next.length
  while (end > from && nextEnd > from && previous[end - 1] === next[nextEnd - 1]) {
    end--
    nextEnd--
  }
  if (/[\uDC00-\uDFFF]/.test(previous[end] ?? '')) {
    end++
    nextEnd++
  }

  return { from, to: end, insert: next.slice(from, nextEnd) }
}

// A block export or a late join can contain several independent edits. Keep
// unchanged Y.Text IDs between them so concurrent insertions stay in place.
export function textChanges(previous, next) {
  const change = textChange(previous, next)
  if (change.from === change.to || !change.insert) return [change]
  const original = previous.slice(change.from, change.to)
  // Bound the search when pasting a completely different document.
  const options = { maxEditLength: 256 }
  const parts = diffChars(original, change.insert, options) ?? diffLines(original, change.insert, options)
  if (!parts) return [change]

  const changes = []
  let from = change.from
  for (const { added, removed, value } of parts) {
    if (added || removed) {
      let edit = changes.at(-1)
      if (edit?.to !== from) {
        edit = { from, to: from, insert: '' }
        changes.push(edit)
      }
      if (added) edit.insert += value
      else edit.to += value.length
    }
    if (!added) from += value.length
  }
  return changes
}

export function mapOffset(previous, next) {
  const changes = textChanges(previous, next)
  return (position) => {
    let shift = 0
    for (const { from, to, insert } of changes) {
      if (position <= from) break
      if (position < to) return from + shift + Math.min(position - from, insert.length)
      shift += insert.length - (to - from)
    }
    return position + shift
  }
}

export function writeText(text, next) {
  const previous = text.toString()
  if (previous === next) return
  for (const { from, to, insert } of textChanges(previous, next).reverse()) {
    if (from !== to) text.delete(from, to - from)
    if (insert) text.insert(from, insert)
  }
}

const encode = (bytes) => btoa(Array.from(bytes, (byte) => String.fromCharCode(byte)).join(''))
const decode = (update) => Uint8Array.from(atob(update), (character) => character.charCodeAt(0))

export function seedDraft(doc, model, baseline) {
  // All participants must import identical baseline IDs for the same revision.
  const seed = new Y.Doc()
  seed.clientID = 1
  seed.transact(() => model.seed(seed, baseline))
  Y.applyUpdate(doc, Y.encodeStateAsUpdate(seed), REMOTE)
  seed.destroy()
}

export function historyDirection(event) {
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

export function openDraft({ url, revision, token, authorization, model, view, status, initial = view.read(), resume }) {
  const doc = new Y.Doc()
  const root = model === carouselModel ? doc.getMap('carousel') : doc.getText('body')
  const undoManager = new Y.UndoManager(root, { trackedOrigins: new Set([LOCAL]) })
  let pending = 0
  const tab = token ? presenceTab() : null
  let announcedAt = -Infinity
  let cursor = 0
  let room = null
  let rejected = null
  let rendered = initial
  let active = true
  let request = null
  let retryDelay = 0
  let retryAt = 0
  let applying = false
  let mustRender = false

  doc.on('update', (_update, origin) => {
    if (origin !== REMOTE) pending++
  })

  const blocked = () => !active || applying || view.wait?.()
  const paused = () => blocked() || view.paused?.()

  function capture() {
    if (!room || blocked()) return
    const current = view.read()
    if (current === undefined) {
      status('invalid')
      return
    }
    if (rendered === current) return
    if (!view.equal(rendered, current)) {
      doc.transact(() => model.write(doc, rendered, current), LOCAL)
      status('pending')
    }
    rendered = current
  }

  // The Studio needs the former positions to keep the same slide open
  // when a collaborator inserts or moves a slide, even if its title changed.
  function slideIds() {
    if (model !== carouselModel) return
    const slides = root.get('slides')
    return slides && arrayParts(slides).ids
  }

  async function render(value, previousIds) {
    applying = true
    try {
      let positions
      if (previousIds) {
        const previous = new Map(previousIds.map((id, index) => [id, index]))
        positions = slideIds()?.map(id => previous.get(id) ?? -1)
      }
      await view.apply(value, positions)
      rendered = view.read()
      mustRender = false
    } finally {
      applying = false
    }
  }

  async function exchange(force) {
    const presenceDue = tab && Date.now() - announcedAt >= PRESENCE_INTERVAL_MS
    if (paused()) return false
    if (!force && (Date.now() < retryAt || (document.hidden && !presenceDue))) return false
    if (view.prepare) await view.prepare()
    if (paused()) return false
    capture()
    const joining = room === null
    const value = pending ? model.read(doc) : null
    const content = typeof value === 'string' ? value : JSON.stringify(value)
    const sent = content === rejected ? 0 : pending
    const now = Date.now()
    const announce = tab && (joining || now - announcedAt >= PRESENCE_INTERVAL_MS)
    if (announce) announcedAt = now
    const response = await fetch(url, {
      method: 'POST',
      redirect: 'error',
      signal: AbortSignal.timeout(3500),
      headers: {
        'Content-Type': 'application/json',
        ...(joining && revision ? { 'If-Match': revision } : {}),
        ...(token ? { 'X-Collaboration-Token': token } : {}),
        ...(announce ? { 'X-Collaboration-Tab': tab } : {}),
        ...(authorization ? { Authorization: authorization } : {}),
      },
      body: JSON.stringify({
        room,
        after: cursor,
        ...(sent ? { snapshot: encode(Y.encodeStateAsUpdate(doc)), content } : {}),
      }),
    })
    if (!active) return false
    if ([404, 409].includes(response.status)) {
      stop()
      status('stale')
      return false
    }
    if ([413, 422].includes(response.status)) {
      rejected = content
      if (response.status === 413) status('tooLarge')
      else status('invalid', (await response.json()).violations)
      return false
    }
    if (!response.ok) throw new Error('Live save failed')

    retryAt = 0
    retryDelay = 0
    const result = await response.json()
    if (paused() || view.read() === undefined) return false
    const remote = Boolean(result.snapshot || result.legacyUpdates?.length)
    const defer = () => remote && !force && view.deferRemote?.()
    if (defer()) return false
    // A block input may still be waiting for export when a save completes.
    // Capture it before telling form recovery that the body is saved.
    if (view.prepare && (remote || joining || result.accepted)) {
      await view.prepare()
      if (paused() || defer() || view.read() === undefined) return false
    }

    const before = remote && !joining ? model.read(doc) : rendered
    let base
    if (joining) {
      // Classic edits after leaving this room start at the last shared text,
      // which can already include insertions absent from the saved page.
      base = resume?.room === result.room ? resume : result.anchor ?? result
      if (base.snapshot === null) seedDraft(doc, model, base.baseline)
      else Y.applyUpdate(doc, decode(base.snapshot), REMOTE)
      room = result.room
      resume = undefined
    }
    capture()
    let previousIds
    if (base !== result && result.snapshot !== null) {
      previousIds = slideIds()
      Y.applyUpdate(doc, decode(result.snapshot), REMOTE)
    }
    if (joining && result.legacyUpdates?.length) {
      doc.transact(() => {
        for (const update of result.legacyUpdates) Y.applyUpdate(doc, decode(update))
      })
    }

    const merged = remote || mustRender ? model.read(doc) : rendered
    const changed = remote && !view.equal(before, merged)
    if (changed) undoManager.stopCapturing()
    mustRender ||= changed
    if (mustRender) await render(merged, previousIds)
    if (!active) return false

    if (result.accepted) {
      pending -= sent
      rejected = null
    }
    cursor = result.after
    if (joining || result.accepted || result.snapshot || revision !== result.revision) {
      view.checkpoint?.(room, cursor)
      revision = result.revision
      view.saved?.(revision, pending === 0)
    }
    if (pending && rejected !== null && !changed) return false
    if (pending) {
      status('pending')
      return false
    }
    status(changed ? 'updated' : 'connected')
    return true
  }

  function sync(force = false) {
    if (request) return request
    request = exchange(force).catch(() => {
      retryDelay = Math.min(8000, retryDelay ? retryDelay * 2 : 1000)
      retryAt = Date.now() + retryDelay
      if (active) status('offline')
      return false
    }).finally(() => { request = null })
    return request
  }

  function stop() {
    active = false
    clearInterval(timer)
    window.removeEventListener('online', reconnect)
    if (announcedAt === -Infinity) return
    announcedAt = -Infinity
    void fetch(url, {
      method: 'DELETE',
      keepalive: true,
      headers: { 'X-Collaboration-Token': token, 'X-Collaboration-Tab': tab },
    }).catch(() => {
      // A dropped request leaves the presence to expire on the server.
    })
  }

  const reconnect = () => void sync(true)
  window.addEventListener('online', reconnect)
  const timer = setInterval(() => void sync(), 350)
  status('pending')
  void sync()

  return {
    capture,
    async history(direction) {
      if (!room || blocked()) return
      if (view.prepare) await view.prepare()
      if (blocked()) return
      capture()
      const previousIds = slideIds()
      if (!undoManager[direction]()) return
      status('pending')
      mustRender = true
      await render(model.read(doc), previousIds)
      return true
    },
    async flush() {
      // An in-flight poll may predate both local and remote edits. Allow a
      // complete merge and retry after that request has finished.
      if (request && await request) return true
      if (await sync(true)) return true
      return active && sync(true)
    },
    snapshot() {
      if (room && !pending) return { room, snapshot: encode(Y.encodeStateAsUpdate(doc)) }
    },
    close() {
      stop()
      doc.destroy()
    },
  }
}

export const markdownModel = {
  seed: (doc, baseline) => writeText(doc.getText('body'), baseline),
  read: (doc) => doc.getText('body').toString(),
  write: (doc, _previous, next) => writeText(doc.getText('body'), next),
}

function fromValue(value) {
  if (typeof value === 'string') {
    const text = new Y.Text()
    text.insert(0, value)
    return text
  }
  if (Array.isArray(value)) {
    const array = new Y.Array()
    const order = new Y.Array()
    const items = new Y.Map()
    const ids = value.map((item, index) => {
      const id = String(index)
      items.set(id, fromValue(item))
      return id
    })
    order.push(ids)
    array.push([order, items])
    return array
  }
  if (value !== null && typeof value === 'object') {
    const map = new Y.Map()
    for (const [key, child] of Object.entries(value)) map.set(key, fromValue(child))
    return map
  }
  return value
}

export const equalJson = (left, right) => JSON.stringify(left) === JSON.stringify(right)

function patchMap(map, previous, next) {
  for (const key of Object.keys(previous)) {
    if (!Object.hasOwn(next, key)) map.delete(key)
  }
  for (const [key, value] of Object.entries(next)) {
    if (!equalJson(value, previous[key])) {
      const updated = patchValue(map.get(key), previous[key], value)
      if (updated !== map.get(key)) map.set(key, updated)
    }
  }
}

function arrayParts(array) {
  const [order, items] = array.toArray()
  return { order, items, ids: [...new Set(order.toArray())] }
}

function patchArray(array, previous, next) {
  const { order, items, ids } = arrayParts(array)
  const available = new Map()
  previous.forEach((value, index) => {
    const key = JSON.stringify(value)
    if (!available.has(key)) available.set(key, [])
    available.get(key).push(index)
  })
  // Object identity lives in the item map, so moving a slide leaves a
  // concurrent edit to that slide attached to the same item.
  const matches = next.map((value) => available.get(JSON.stringify(value))?.shift())
  const unmatched = [...available.values()].flat().sort((left, right) => left - right)
  const nextIds = next.map((value, index) => {
    if (matches[index] !== undefined) return ids[matches[index]]
    const matched = previous.length === next.length ? unmatched.shift() : undefined
    const id = matched === undefined ? crypto.randomUUID() : ids[matched]
    const current = items.get(id)
    const updated = patchValue(current, previous[matched], value)
    if (updated !== current) items.set(id, updated)
    return id
  })

  const stored = order.toArray()
  let start = 0
  while (start < stored.length && start < nextIds.length && stored[start] === nextIds[start]) start++
  let end = stored.length
  let nextEnd = nextIds.length
  while (end > start && nextEnd > start && stored[end - 1] === nextIds[nextEnd - 1]) {
    end--
    nextEnd--
  }
  if (end > start) order.delete(start, end - start)
  if (nextEnd > start) order.insert(start, nextIds.slice(start, nextEnd))
}

function readValue(value) {
  if (value instanceof Y.Array) {
    const { items, ids } = arrayParts(value)
    return ids.map((id) => readValue(items.get(id)))
  }
  if (value instanceof Y.Map) {
    return Object.fromEntries(Array.from(value, ([key, child]) => [key, readValue(child)]))
  }
  return value instanceof Y.Text ? value.toString() : value
}

function patchValue(shared, previous, next) {
  if (shared instanceof Y.Text && typeof next === 'string') {
    writeText(shared, next)
  } else if (shared instanceof Y.Map && previous && next && typeof next === 'object' && !Array.isArray(next)) {
    patchMap(shared, previous, next)
  } else if (shared instanceof Y.Array && Array.isArray(previous) && Array.isArray(next)) {
    patchArray(shared, previous, next)
  } else {
    return fromValue(next)
  }
  return shared
}

export function draftCarousel(spec) {
  spec.caption ??= ''
  for (const slide of spec.slides ?? []) {
    for (const key of ['title', 'tagline', 'paragraph']) slide[key] ??= ''
  }
  return spec
}

export const carouselModel = {
  seed: (doc, baseline) => patchMap(doc.getMap('carousel'), {}, draftCarousel(JSON.parse(baseline))),
  read: (doc) => readValue(doc.getMap('carousel')),
  write: (doc, previous, next) => patchMap(doc.getMap('carousel'), previous, next),
}

export function reconcileJson(target, value) {
  if (Array.isArray(target) && Array.isArray(value)) target.length = value.length
  for (const key of Object.keys(target)) {
    if (!Object.hasOwn(value, key)) delete target[key]
  }
  for (const [key, next] of Object.entries(value)) {
    if (key === '__proto__' || key === 'constructor' || key === 'prototype') continue
    const previous = Object.hasOwn(target, key) ? target[key] : undefined
    if (equalJson(previous, next)) continue
    if (previous && next && typeof previous === 'object' && typeof next === 'object' &&
      Array.isArray(previous) === Array.isArray(next)) {
      reconcileJson(previous, next)
    } else {
      target[key] = next
    }
  }
}
