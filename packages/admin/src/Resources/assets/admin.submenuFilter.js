import { label } from './admin.labels'

export function submenuFilter() {
  document.querySelectorAll('#main-menu .ea-sidebar-submenu-items').forEach((submenu) => {
    const items = submenu.querySelectorAll(':scope > .ea-sidebar-item')
    if (items.length <= 5) return

    const input = document.createElement('input')
    input.type = 'text'
    input.placeholder = label('filter', 'Filter…')
    input.setAttribute('aria-label', input.placeholder)

    const li = document.createElement('li')
    li.className = 'submenu-filter'
    li.appendChild(input)
    submenu.prepend(li)

    // The list scrolls: bring the site being browsed into it.
    const current = submenu.querySelector('.is-active > a:not(.d-none)')
    if (current) submenu.scrollTop += current.getBoundingClientRect().bottom - submenu.getBoundingClientRect().bottom

    input.addEventListener('input', () => {
      const query = input.value.toLowerCase()
      items.forEach((item) => {
        if (item.querySelector('.d-none, .pw-menu-all')) return
        const itemLabel = item.querySelector('.ea-sidebar-item-label')
        if (!itemLabel) return
        item.style.display = query && !itemLabel.textContent.toLowerCase().includes(query) ? 'none' : ''
      })
    })
  })
}
