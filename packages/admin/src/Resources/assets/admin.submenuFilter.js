import { label } from './admin.labels'

export function submenuFilter() {
  document.querySelectorAll('#main-menu .menu-item.has-submenu').forEach((menuItem) => {
    const submenu = menuItem.querySelector('.submenu')
    if (!submenu) return

    const items = submenu.querySelectorAll(':scope > li.menu-item')
    if (items.length <= 5) return

    const input = document.createElement('input')
    input.type = 'text'
    input.placeholder = label('filter', 'Filter…')
    input.setAttribute('aria-label', input.placeholder)

    const li = document.createElement('li')
    li.className = 'submenu-filter'
    li.appendChild(input)
    submenu.prepend(li)

    input.addEventListener('input', () => {
      const query = input.value.toLowerCase()
      items.forEach((item) => {
        if (item.classList.contains('d-none') || item.querySelector('.pw-menu-all')) return
        const itemLabel = item.querySelector('.menu-item-label')
        if (!itemLabel) return
        item.style.display = query && !itemLabel.textContent.toLowerCase().includes(query) ? 'none' : ''
      })
    })
  })
}
