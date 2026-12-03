// @vitest-environment jsdom

import { afterEach, expect, test, vi } from 'vitest'
import { Calendar } from 'fullcalendar/all'
import { saveMove } from '../../src/Resources/assets/calendar-move.js'

vi.mock('fullcalendar/all', () => ({
  Calendar: vi.fn(class {
    render = vi.fn()
    formatIso = vi.fn(() => '2030-03-31')
  }),
}))
vi.mock('../../src/Resources/assets/calendar-move.js', () => ({ saveMove: vi.fn() }))

afterEach(() => {
  vi.resetModules()
  vi.resetAllMocks()
  vi.unstubAllGlobals()
  document.body.replaceChildren()
})

async function openCalendar(config = {}) {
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
  document.body.append(element)
  await import('../../src/Resources/assets/calendar.js')

  return { element, options: Calendar.mock.calls[0][1], calendar: Calendar.mock.instances[0] }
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
    headerToolbar: { start: 'title prev,next today', end: 'dayGridMonth,timeGridWeek,multiMonthYear,listMonth' },
    headerToolbarClass: 'pw-calendar-toolbar',
    toolbarTitleClass: 'pw-calendar-period',
    popoverClass: 'pw-calendar-popover',
    fixedWeekCount: false,
    views: {
      dayGridMonth: { aspectRatio: 1.8 },
      timeGridWeek: {
        contentHeight: 'clamp(24rem, 62vh, 36rem)',
        scrollTime: '08:00:00',
        slotEventOverlap: false,
        titleFormat: { day: 'numeric', month: 'short', year: 'numeric' },
      },
      multiMonthYear: { singleMonthMinWidth: 280, dayMaxEvents: 1 },
    },
    noEventsContent: 'Aucun carrousel sur cette période.',
    eventInteractive: true,
    eventDurationEditable: false,
    events: [event],
  })
  expect(options.plugins).toHaveLength(1)
  expect(options.locales.map((locale) => locale.code)).toEqual(['fr', 'de', 'it', 'nl'])
  expect(options.dateClick).toBeUndefined()
  expect(options.navLinkDayClick).toBeUndefined()
  expect(options.footerToolbar).toBeUndefined()
  expect(options.dayCellTopClass({ isToday: true })).toBe('pw-calendar-today')
  expect(options.dayCellTopClass({ isToday: false })).toBe('')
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

test('a calendar can load a date-range feed and report a failed request', async () => {
  const feedback = document.createElement('div')
  feedback.setAttribute('data-calendar-feedback', '')
  feedback.hidden = true
  document.body.append(feedback)
  const { element, options } = await openCalendar({
    events: undefined,
    eventsUrl: '/admin/page?view=calendar&calendarFeed=1&query=guides',
    loadError: 'Could not load the calendar',
  })

  expect(options.events).toBe('/admin/page?view=calendar&calendarFeed=1&query=guides')
  options.loading(true)
  expect(element.getAttribute('aria-busy')).toBe('true')
  options.eventSourceFailure()
  options.loading(false)
  expect(element.hasAttribute('aria-busy')).toBe(false)
  expect(feedback.hidden).toBe(false)
  expect(feedback.classList.contains('alert-danger')).toBe(true)
  expect(feedback.textContent).toBe('Could not load the calendar')

  options.loading(true)
  expect(feedback.hidden).toBe(true)
})

test('Newsletter still opens a draft for the selected day or time slot', async () => {
  const assign = vi.fn()
  vi.stubGlobal('window', { location: { href: 'https://example.com/admin/newsletter/calendar', assign } })
  const { options, calendar } = await openCalendar({
    createUrl: '/admin/newsletter/campaign/new',
    createHint: 'Create a newsletter for %date%',
  })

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
