// @vitest-environment jsdom

import { afterEach, expect, test, vi } from 'vitest'
import { Calendar } from 'fullcalendar/all'
import { saveMove } from '../../src/Resources/assets/calendar-move.js'

vi.mock('fullcalendar/all', () => ({
  Calendar: vi.fn(class {
    setOption = vi.fn()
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

async function openCalendar(config = {}, width = 900) {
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
  Object.defineProperty(element, 'clientWidth', { value: width, configurable: true })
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
  const { options, calendar } = await openCalendar({ events: JSON.stringify([event]) }, 649)

  expect(options).toMatchObject({
    initialView: 'dayGridMonth',
    locale: 'fr-FR',
    timeZone: 'Europe/Paris',
    height: 'auto',
    nowIndicator: true,
    monthText: 'Mois',
    weekTextLong: 'Semaine',
    yearText: 'Année',
    listText: 'Agenda',
    noEventsContent: 'Aucun carrousel sur cette période.',
    eventInteractive: true,
    eventDurationEditable: false,
    events: [event],
  })
  expect(options.plugins).toHaveLength(1)
  expect(options.locales.map((locale) => locale.code)).toEqual(['fr', 'de', 'it', 'nl'])
  expect(options.dateClick).toBeUndefined()
  expect(options.navLinkDayClick).toBeUndefined()
  expect(calendar.setOption).toHaveBeenCalledWith('headerToolbar', { start: 'prev,next today', end: 'title' })
  expect(calendar.setOption).toHaveBeenCalledWith('footerToolbar', { start: 'dayGridMonth,timeGridWeek,multiMonthYear,listMonth' })
  expect(calendar.render).toHaveBeenCalledOnce()

  const link = document.createElement('a')
  options.eventDidMount({ event, el: link })
  expect(link.title).toBe('Planning <script> · linkedin · Planifié · example.com')
  expect(link.getAttribute('aria-label')).toBe(link.title)
  const { domNodes: [content] } = options.eventContent({ event, timeText: '10:30', view: { type: 'listMonth' } })
  expect(content.classList.contains('pw-calendar-event-agenda')).toBe(true)
  expect(content.querySelector('strong').textContent).toBe('10:30 Planning <script>')
  expect(content.querySelector('small').textContent).toBe('Planifié · linkedin · example.com')
  expect(content.querySelector('script')).toBeNull()
})

test('calendar labels omit blank metadata and keep dates readable in the grid', async () => {
  const event = { title: 'Draft', extendedProps: { group: 'linkedin', state: 'Draft', source: '' } }
  const ungrouped = { title: 'Other draft', extendedProps: { state: 'Draft' } }
  const { options } = await openCalendar({ events: JSON.stringify([event, ungrouped]) })
  expect(options.events[0].color).toMatch(/^#[\da-f]{6}$/i)
  expect(options.events[1].color).not.toBe(options.events[0].color)

  const el = document.createElement('a')
  options.eventDidMount({ event, el })
  expect(el.title).toBe('Draft · linkedin · Draft')
  const { domNodes: [content] } = options.eventContent({ event, timeText: '', view: { type: 'dayGridMonth' } })
  expect(content.className).toBe('pw-calendar-event')
  expect(content.querySelector('strong').textContent).toBe('Draft')
  expect(content.querySelector('small').textContent).toBe('Draft · linkedin')
})

test('Newsletter still opens a draft for the selected day or time slot', async () => {
  const assign = vi.fn()
  vi.stubGlobal('window', { location: { href: 'https://example.com/admin/newsletter/calendar', assign } })
  const { element, options, calendar } = await openCalendar({
    createUrl: '/admin/newsletter/campaign/new',
    createHint: 'Create a newsletter for %date%',
  }, 650)

  expect(options.navLinks).toBe(true)
  expect(options.dayCellClass).toBe('pw-calendar-day')
  expect(options.navLinkHint('31 March')).toBe('Create a newsletter for 31 March')
  expect(calendar.setOption).toHaveBeenCalledWith('headerToolbar', { start: 'prev,next today', center: 'title', end: 'dayGridMonth,timeGridWeek,multiMonthYear,listMonth' })
  expect(calendar.setOption).toHaveBeenCalledWith('footerToolbar', false)
  const resize = calendar.setOption.mock.calls.find(([option]) => option === 'windowResize')[1]
  Object.defineProperty(element, 'clientWidth', { value: 649 })
  resize()
  expect(calendar.setOption).toHaveBeenLastCalledWith('footerToolbar', { start: 'dayGridMonth,timeGridWeek,multiMonthYear,listMonth' })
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
