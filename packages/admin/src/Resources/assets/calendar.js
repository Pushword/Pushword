import { Calendar } from 'fullcalendar/all'
import classicTheme from 'fullcalendar/themes/classic'
import fr from 'fullcalendar/locales/fr'
import de from 'fullcalendar/locales/de'
import it from 'fullcalendar/locales/it'
import nl from 'fullcalendar/locales/nl'
import 'fullcalendar/skeleton.css'
import 'fullcalendar/themes/classic/theme.css'
import 'fullcalendar/themes/classic/palette.css'
import './calendar.css'
import { saveMove } from './calendar-move.js'

const element = document.querySelector('[data-admin-calendar]')
if (element) {
  const config = element.dataset
  const feedback = document.querySelector('[data-calendar-feedback]')
  const status = document.querySelector('[data-calendar-status]')
  const compact = matchMedia('(max-width: 575.98px)').matches
  const palette = ['#365d88', '#645388', '#386b59', '#86563c', '#786420']
  const colorFor = (group) => {
    if (!group) return palette[0]
    let hash = 0
    for (const letter of group) hash = ((hash * 31) + letter.codePointAt(0)) >>> 0
    return palette[hash % palette.length]
  }
  let saving = false
  let loadState = 'ready'
  const showStatus = (message) => {
    if (status.textContent !== message) status.textContent = message
    status.hidden = !message
  }
  const updatePeriodStatus = () => {
    if (loadState !== 'ready') return

    const { activeStart, activeEnd } = calendar.view
    const hasEvent = calendar.getEvents().some(({ start, end }) =>
      start && start < activeEnd && (end ? end > activeStart : start >= activeStart),
    )
    showStatus(hasEvent ? '' : config.empty)
  }
  const createDraft = (date) => {
    const url = new URL(config.createUrl, window.location.href)
    url.searchParams.set('scheduledAt', date)
    window.location.assign(url.href)
  }
  const calendar = new Calendar(element, {
    plugins: [classicTheme],
    locales: [fr, de, it, nl],
    locale: config.locale.replace('_', '-'),
    timeZone: config.timezone,
    initialView: compact && !config.createUrl ? 'listMonth' : 'dayGridMonth',
    monthText: config.month,
    weekTextLong: config.week,
    yearText: config.year,
    listText: config.agenda,
    headerToolbar: { start: 'title prev,next,today', end: 'dayGridMonth,timeGridWeek,multiMonthYear,listMonth' },
    headerToolbarClass: 'pw-calendar-toolbar',
    toolbarTitleClass: 'pw-calendar-period',
    buttonClass: 'pw-calendar-button',
    buttonGroupClass: 'pw-calendar-button-group',
    contentHeight: 'auto',
    fixedWeekCount: false,
    views: {
      dayGridMonth: { aspectRatio: 1.8, viewClass: 'pw-calendar-month' },
      timeGridWeek: {
        contentHeight: 'clamp(24rem, 62vh, 36rem)',
        scrollTime: '08:00:00',
        slotEventOverlap: false,
        titleFormat: { day: 'numeric', month: 'short', year: 'numeric' },
      },
      multiMonthYear: { singleMonthMinWidth: 280, dayMaxEvents: compact ? 0 : 1 },
      listMonth: { viewClass: 'pw-calendar-agenda' },
    },
    eventInteractive: true,
    eventDurationEditable: false,
    eventAllow: () => !saving,
    dayMaxEvents: compact ? 0 : 3,
    dayCellTopInnerClass: ({ isToday }) => isToday ? 'pw-calendar-today' : '',
    dayHeaderClass: 'pw-calendar-day-heading',
    moreLinkClass: 'pw-calendar-more',
    popoverClass: 'pw-calendar-popover',
    nowIndicator: true,
    noEventsClass: 'd-none',
    datesSet: updatePeriodStatus,
    eventsSet: updatePeriodStatus,
    ...(config.createUrl && {
      dayCellClass: 'pw-calendar-day',
      navLinks: true,
      navLinkHint: (dateText) => config.createHint.replace('%date%', dateText),
      navLinkDayClick: (date) => createDraft(calendar.formatIso(date, true)),
      dateClick: ({ dateStr }) => createDraft(dateStr),
    }),
    events: config.eventsUrl || JSON.parse(config.events),
    eventDataTransform: (event) => ({ ...event, color: colorFor(event.extendedProps.group) }),
    ...(config.eventsUrl && {
      loading(isLoading) {
        if (isLoading) {
          loadState = 'loading'
          element.setAttribute('aria-busy', 'true')
          feedback.hidden = true
          showStatus(config.loading)
        } else {
          element.removeAttribute('aria-busy')
          if (loadState === 'loading') {
            loadState = 'ready'
            // FullCalendar publishes the fetched events after its loading callback.
            queueMicrotask(updatePeriodStatus)
          }
        }
      },
      eventSourceFailure() {
        loadState = 'failed'
        showStatus('')
        feedback.textContent = config.loadError
        feedback.className = 'pw-calendar-feedback alert alert-danger'
        feedback.hidden = false
      },
    }),
    eventDidMount({ event, el, timeText }) {
      const { state, group, source } = event.extendedProps
      const label = [event.title, timeText, state, group, source].filter(Boolean).join(' · ')
      el.title = label
      el.setAttribute('aria-label', label)
    },
    eventContent({ event, timeText, view }) {
      const wrapper = document.createElement('span')
      wrapper.className = 'pw-calendar-event' + (view.type.startsWith('list') ? ' pw-calendar-event-agenda' : '')
      const title = document.createElement('strong')
      title.textContent = event.title
      const detail = document.createElement('small')
      const { state, group, source } = event.extendedProps
      detail.textContent = [timeText, state, group, source].filter(Boolean).join(' · ')
      wrapper.append(title, detail)
      return { domNodes: [wrapper] }
    },
    async eventDrop(info) {
      saving = true
      element.setAttribute('aria-busy', 'true')
      try {
        await saveMove(info, config.timezone, config.token)
        feedback.textContent = config.saved
        feedback.className = 'pw-calendar-feedback alert alert-success'
      } catch (error) {
        info.revert()
        feedback.textContent = error.message === 'conflict' ? config.conflict : config.error
        feedback.className = 'pw-calendar-feedback alert alert-danger'
      } finally {
        saving = false
        element.removeAttribute('aria-busy')
        feedback.hidden = false
      }
    },
  })
  calendar.render()
}
