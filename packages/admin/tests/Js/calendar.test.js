// @vitest-environment jsdom

import { afterEach, expect, test, vi } from 'vitest'
import { Calendar } from 'fullcalendar/all'
import { saveMove } from '../../src/Resources/assets/calendar-move.js'

vi.mock('fullcalendar/all', () => ({
  Calendar: vi.fn(class {
    render = vi.fn()
    formatIso = vi.fn(() => '2030-03-31')
    view = { activeStart: new Date('2030-03-01T00:00:00Z'), activeEnd: new Date('2030-04-01T00:00:00Z') }
    getEvents = vi.fn(() => [])
  }),
}))
vi.mock('../../src/Resources/assets/calendar-move.js', () => ({ saveMove: vi.fn() }))

afterEach(() => {
  vi.resetModules()
  vi.resetAllMocks()
  vi.unstubAllGlobals()
  document.body.replaceChildren()
})

async function openCalendar(config = {}, compact = false) {
  vi.stubGlobal('matchMedia', vi.fn(() => ({ matches: compact })))
  const status = document.createElement('p')
  status.setAttribute('data-calendar-status', '')
  status.hidden = true
  const element = document.createElement('div')
  element.setAttribute('data-admin-calendar', '')
  Object.assign(element.dataset, {
    events: '[]',
    locale: 'fr_FR',
    timezone: 'Europe/Paris',
    month: 'Mois',
    week: 'Semaine',
    year: 'Année',
    agenda: 'Agenda',
    empty: 'Aucun carrousel sur cette période.',
    ...config,
  })
  document.body.append(status, element)
  await import('../../src/Resources/assets/calendar.js')

  return { element, status, options: Calendar.mock.calls[0][1], calendar: Calendar.mock.instances[0] }
}

test('a calendar view keeps its editorial zone, event links and four display modes', async () => {
  const event = {
    title: 'Planning <script>',
    start: '2030-03-31T10:30:00+02:00',
    url: '/admin/repurpose/studio/9',
    extendedProps: { group: 'linkedin', state: 'Planifié', source: 'example.com' },
  }
  const { options, calendar } = await openCalendar({ events: JSON.stringify([event]) })

  expect(options).toMatchObject({
    initialView: 'dayGridMonth',
    locale: 'fr-FR',
    timeZone: 'Europe/Paris',
    contentHeight: 'auto',
    nowIndicator: true,
    monthText: 'Mois',
    weekTextLong: 'Semaine',
    yearText: 'Année',
    listText: 'Agenda',
    headerToolbar: { start: 'title prev,next,today', end: 'dayGridMonth,timeGridWeek,multiMonthYear,listMonth' },
    headerToolbarClass: 'pw-calendar-toolbar',
    toolbarTitleClass: 'pw-calendar-period',
    popoverClass: 'pw-calendar-popover',
    fixedWeekCount: false,
    views: {
      dayGridMonth: { aspectRatio: 1.8, viewClass: 'pw-calendar-month' },
      timeGridWeek: {
        contentHeight: 'clamp(24rem, 62vh, 36rem)',
        scrollTime: '08:00:00',
        slotEventOverlap: false,
        titleFormat: { day: 'numeric', month: 'short', year: 'numeric' },
      },
      multiMonthYear: { singleMonthMinWidth: 280, dayMaxEvents: 1 },
    },
    noEventsClass: 'd-none',
    dayMaxEvents: 3,
    eventInteractive: true,
    eventDurationEditable: false,
    events: [event],
  })
  expect(options.plugins).toHaveLength(1)
  expect(options.locales.map((locale) => locale.code)).toEqual(['fr', 'de', 'it', 'nl'])
  expect(options.dateClick).toBeUndefined()
  expect(options.navLinkDayClick).toBeUndefined()
  expect(options.footerToolbar).toBeUndefined()
  expect(options.dayCellTopInnerClass({ isToday: true })).toBe('pw-calendar-today')
  expect(options.dayCellTopInnerClass({ isToday: false })).toBe('')
  expect(calendar.render).toHaveBeenCalledOnce()

  const link = document.createElement('a')
  options.eventDidMount({ event, el: link, timeText: '10:30' })
  expect(link.title).toBe('Planning <script> · 10:30 · Planifié · linkedin · example.com')
  expect(link.getAttribute('aria-label')).toBe(link.title)
  const { domNodes: [content] } = options.eventContent({ event, timeText: '10:30', view: { type: 'listMonth' } })
  expect(content.classList.contains('pw-calendar-event-agenda')).toBe(true)
  expect(content.querySelector('strong').textContent).toBe('Planning <script>')
  expect(content.querySelector('small').textContent).toBe('10:30 · Planifié · linkedin · example.com')
  expect(content.querySelector('script')).toBeNull()
})

test('calendar labels omit blank metadata and keep dates readable in the grid', async () => {
  const event = { title: 'Local guides', extendedProps: { group: 'linkedin', state: 'Draft', source: '' } }
  const { options } = await openCalendar({ events: JSON.stringify([event]) })

  const el = document.createElement('a')
  options.eventDidMount({ event, el })
  expect(el.title).toBe('Local guides · Draft · linkedin')
  const { domNodes: [content] } = options.eventContent({ event, timeText: '', view: { type: 'dayGridMonth' } })
  expect(content.className).toBe('pw-calendar-event')
  expect(content.querySelector('strong').textContent).toBe('Local guides')
  expect(content.querySelector('small').textContent).toBe('Draft · linkedin')
})

test('calendar groups have stable colors and ungrouped events use the default', async () => {
  const groups = [undefined, 'instagram', 'linkedin', 'threads', 'pinterest', 'linkedin', '', null]
  const events = groups.map((group, index) => ({
    title: `Event ${index + 1}`,
    start: '2030-03-31T10:30:00+02:00',
    extendedProps: { group },
  }))
  const { options } = await openCalendar({ events: JSON.stringify(events) })
  const colors = options.events.map((event) => options.eventDataTransform(event).color)

  for (const color of colors) expect(color).toMatch(/^#[\da-f]{6}$/i)
  expect(new Set(colors.slice(0, 5)).size).toBe(5)
  expect(colors[0]).toBe('#365d88')
  expect(colors[5]).toBe(colors[2])
  expect(colors.slice(6)).toEqual([colors[0], colors[0]])
})

test('read-only calendars open the agenda at phone widths and use counts in the grids', async () => {
  const { options } = await openCalendar({}, true)
  expect(matchMedia).toHaveBeenCalledWith('(max-width: 575.98px)')
  expect(options.initialView).toBe('listMonth')
  expect(options.dayMaxEvents).toBe(0)
  expect(options.views.multiMonthYear.dayMaxEvents).toBe(0)
})

test('the empty status follows the visible range even when the source includes a full year', async () => {
  const { options, status, calendar } = await openCalendar()
  const { activeStart, activeEnd } = calendar.view
  const before = new Date('2030-02-28T23:59:59Z')
  calendar.getEvents.mockReturnValue([
    { start: before, end: activeStart },
    { start: before, end: null },
    { start: activeEnd, end: null },
    { start: null, end: activeEnd },
  ])
  options.datesSet()
  expect(status.hidden).toBe(false)
  expect(status.textContent).toBe('Aucun carrousel sur cette période.')

  const announcedMessage = status.firstChild
  options.eventsSet()
  expect(status.firstChild).toBe(announcedMessage)

  calendar.getEvents.mockReturnValue([{ start: activeStart, end: null }])
  options.eventsSet()
  expect(status.hidden).toBe(true)
  expect(status.textContent).toBe('')

  calendar.getEvents.mockReturnValue([{ start: before, end: activeEnd }])
  options.eventsSet()
  expect(status.hidden).toBe(true)
})

test('a calendar distinguishes pending, failed and successful date-range requests', async () => {
  const feedback = document.createElement('div')
  feedback.setAttribute('data-calendar-feedback', '')
  feedback.hidden = true
  document.body.append(feedback)
  const { element, status, options } = await openCalendar({
    events: undefined,
    eventsUrl: '/admin/page?view=calendar&calendarFeed=1&query=guides',
    loadError: 'Could not load the calendar',
    loading: 'Loading calendar…',
  })

  expect(options.events).toBe('/admin/page?view=calendar&calendarFeed=1&query=guides')
  options.loading(true)
  expect(element.getAttribute('aria-busy')).toBe('true')
  options.datesSet()
  expect(status.hidden).toBe(false)
  expect(status.textContent).toBe('Loading calendar…')
  options.eventSourceFailure()
  options.loading(false)
  options.eventsSet()
  expect(element.hasAttribute('aria-busy')).toBe(false)
  expect(feedback.hidden).toBe(false)
  expect(feedback.classList.contains('alert-danger')).toBe(true)
  expect(feedback.textContent).toBe('Could not load the calendar')
  expect(status.hidden).toBe(true)

  options.loading(true)
  expect(feedback.hidden).toBe(true)
  options.loading(false)
  await Promise.resolve()
  expect(status.hidden).toBe(false)
  expect(status.textContent).toBe('Aucun carrousel sur cette période.')
})

test('Newsletter still opens a draft for the selected day or time slot', async () => {
  const assign = vi.fn()
  vi.stubGlobal('window', { location: { href: 'https://example.com/admin/newsletter/calendar', assign } })
  const { options, calendar } = await openCalendar({
    createUrl: '/admin/newsletter/campaign/new',
    createHint: 'Create a newsletter for %date%',
  }, true)

  expect(options.initialView).toBe('dayGridMonth')
  expect(options.navLinks).toBe(true)
  expect(options.dayCellClass).toBe('pw-calendar-day')
  expect(options.navLinkHint('31 March')).toBe('Create a newsletter for 31 March')
  const day = new Date('2030-03-31T00:00:00Z')
  options.navLinkDayClick(day)
  expect(calendar.formatIso).toHaveBeenCalledWith(day, true)
  expect(assign).toHaveBeenLastCalledWith('https://example.com/admin/newsletter/campaign/new?scheduledAt=2030-03-31')
  options.dateClick({ dateStr: '2030-03-31T10:30:00+02:00' })
  expect(new URL(assign.mock.lastCall[0]).searchParams.get('scheduledAt')).toBe('2030-03-31T10:30:00+02:00')
})

test.each([
  [null, 'Date saved', 'alert-success'],
  [new Error('conflict'), 'Reload before moving again', 'alert-danger'],
  [new Error('offline'), 'Could not save date', 'alert-danger'],
])('Newsletter reports the outcome of rescheduling (%s)', async (error, message, style) => {
  const feedback = document.createElement('div')
  feedback.setAttribute('data-calendar-feedback', '')
  feedback.hidden = true
  document.body.append(feedback)
  const { element, options } = await openCalendar({
    token: 'csrf-token',
    saved: 'Date saved',
    conflict: 'Reload before moving again',
    error: 'Could not save date',
  })
  expect(options.eventAllow()).toBe(true)
  saveMove.mockImplementation(async () => {
    expect(element.getAttribute('aria-busy')).toBe('true')
    expect(options.eventAllow()).toBe(false)
    if (error) throw error
  })

  const info = { revert: vi.fn() }
  await options.eventDrop(info)
  expect(saveMove).toHaveBeenCalledWith(info, 'Europe/Paris', 'csrf-token')
  expect(info.revert).toHaveBeenCalledTimes(error ? 1 : 0)
  expect(element.hasAttribute('aria-busy')).toBe(false)
  expect(options.eventAllow()).toBe(true)
  expect(feedback.hidden).toBe(false)
  expect(feedback.classList.contains(style)).toBe(true)
  expect(feedback.textContent).toBe(message)
})

test('loading the asset without a calendar element leaves the page alone', async () => {
  await import('../../src/Resources/assets/calendar.js')

  expect(Calendar).not.toHaveBeenCalled()
})
