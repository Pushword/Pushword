import { test, expect, render } from './fixtures'

test('the outline highlights the block focused by click or keyboard', async ({ editorPage: page }) => {
  await render(page, [{ type: 'paragraph', data: { text: 'Draft paragraph' } }])
  await page.setViewportSize({ width: 1440, height: 900 })
  if (await page.locator('.pw-outline').isHidden()) await page.locator('.pw-outline-opener').click()

  const first = page.locator('.ce-paragraph').first()
  const current = page.locator('.pw-outline-label[aria-current="true"]')
  // Editor.js suppresses change events during blocks.render().
  await first.fill('Baseline')
  await page.locator('[id$="_h1"]').focus()
  await expect(page.locator('.pw-outline-text')).toHaveText(['Baseline'])
  await first.click()
  await expect(current).toHaveText('Baseline')

  await page.keyboard.press('End')
  await page.keyboard.press('Enter')
  await page.keyboard.insertText('Second paragraph')
  await expect(current).toHaveText('Second paragraph')

  await first.click()
  await expect(current).toHaveText('Baseline')

  await page.keyboard.press('End')
  await page.keyboard.press('ArrowDown')
  await expect(current).toHaveText('Second paragraph')
  await expect(current.locator('..')).toHaveCSS('border-inline-start-width', '2px')

  await page.locator('[id$="_h1"]').focus()
  await expect(current).toHaveCount(0)
})

test('one outline menu distinguishes deleting the heading from deleting its section', async ({ editorPage: page }) => {
  await render(page, [
    { type: 'header', data: { text: 'Draft heading', level: 2 } },
    { type: 'paragraph', data: { text: 'Keep this paragraph.' } },
    { type: 'header', data: { text: 'Second heading', level: 2 } },
    { type: 'paragraph', data: { text: 'This belongs to the second section.' } },
  ])
  await page.setViewportSize({ width: 1440, height: 900 })
  const outline = page.locator('.pw-outline')
  if (await outline.isHidden()) await page.locator('.pw-outline-opener').click()

  await page.getByRole('heading', { name: 'Draft heading' }).fill('First heading')
  const firstHeading = page.getByRole('heading', { name: 'First heading' })
  const currentRow = outline.locator('.pw-outline-row').filter({
    has: page.locator('[aria-current="true"]'),
  })
  const trigger = currentRow.getByRole('button', { name: 'Actions' })
  const menu = outline.locator('.pw-outline-menu:popover-open')
  const headingOnly = menu.getByRole('button', { name: 'Heading only' })
  const deleteHeading = menu.getByRole('button', { name: 'Delete the heading' })
  const deleteSection = menu.getByRole('button', { name: 'Delete the section…' })
  await expect(trigger).toBeVisible()
  await expect(menu).toHaveCount(0)
  await trigger.focus()
  await page.keyboard.press('Enter')
  await expect(deleteSection).toBeVisible()
  await page.keyboard.press('Tab')
  await expect(menu.getByRole('button', { name: 'Entire section' })).toBeFocused()
  await page.keyboard.press('Tab')
  await expect(headingOnly).toBeFocused()
  await page.keyboard.press('Enter')
  await expect(deleteHeading).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(menu).toHaveCount(0)
  await expect(trigger).toBeFocused()
  await expect(outline).toBeVisible()
  await page.keyboard.press('Enter')
  await expect(deleteSection).toBeVisible()
  await headingOnly.click()
  await deleteHeading.click()
  await expect(firstHeading).toHaveCount(0)
  await expect(page.locator('.ce-paragraph').filter({ hasText: 'Keep this paragraph.' })).toBeVisible()

  const secondHeading = page.getByRole('heading', { name: 'Second heading' })
  const secondRow = outline.locator('.pw-outline-row').filter({ hasText: 'Second heading' })
  const paragraphRow = outline.locator('.pw-outline-row').filter({ hasText: 'Keep this paragraph.' })
  await paragraphRow.hover()
  await expect(paragraphRow.locator('.pw-outline-handle')).toBeVisible()
  await expect(paragraphRow.locator('.pw-outline-trigger')).toBeVisible()
  await secondRow.hover()
  await expect(secondRow.locator('.pw-outline-handle')).toBeVisible()
  await secondRow.getByRole('button', { name: 'Actions' }).click()
  await page.locator('[id$="_h1"]').click()
  await expect(menu).toHaveCount(0)
  await secondRow.hover()
  await secondRow.getByRole('button', { name: 'Actions' }).click()
  await deleteSection.hover()
  const danger = await outline.evaluate((el) =>
    getComputedStyle(el).getPropertyValue('--bs-danger-bg-subtle').trim(),
  )
  await expect(secondRow.locator('..')).toHaveCSS('--pw-target-bg', danger)

  const canceled = page.waitForEvent('dialog')
  const cancelClick = deleteSection.click()
  const dialog = await canceled
  expect(dialog.message()).toBe('Delete this heading and all blocks in its section?')
  await dialog.dismiss()
  await cancelClick
  await expect(secondHeading).toBeVisible()
  await expect(page.locator('.ce-paragraph').filter({ hasText: 'This belongs to the second section.' })).toBeVisible()

  page.once('dialog', (confirmation) => confirmation.accept())
  await deleteSection.click()
  await expect(secondHeading).toHaveCount(0)
  await expect(page.locator('.ce-paragraph')).toHaveText('Keep this paragraph.')
  await expect(menu).toHaveCount(0)
})

test('dragging the outline grip moves exactly the highlighted rows', async ({ editorPage: page }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
  await render(page, [
    { type: 'header', data: { text: 'Draft', level: 2 } },
    { type: 'paragraph', data: { text: 'One' } },
    { type: 'header', data: { text: 'Second', level: 2 } },
    { type: 'paragraph', data: { text: 'Two' } },
  ])
  await page.getByRole('heading', { name: 'Draft' }).fill('First')
  if (await page.locator('.pw-outline').isHidden()) await page.locator('.pw-outline-opener').click()

  const outline = page.locator('.pw-outline')
  const row = outline.locator('.pw-outline-row').filter({ hasText: 'Second' })
  const grip = row.locator('.pw-outline-handle')
  const blocks = page.locator('.ce-block [contenteditable="true"]')
  const beforeFirst = outline.locator('.pw-outline-row').first()
  await row.hover()
  await expect(outline.locator('.pw-outline-trash:visible')).toHaveCount(1)
  await grip.hover()
  await expect(row.locator('..')).not.toHaveCSS('box-shadow', 'none')
  await grip.dragTo(beforeFirst, { targetPosition: { x: 12, y: 2 } })
  await expect(blocks).toHaveText(['Second', 'Two', 'First', 'One'])

  await row.hover()
  await row.getByRole('button', { name: 'Actions' }).click()
  const menu = row.locator('.pw-outline-menu')
  await expect(menu).toBeInViewport({ ratio: 1 })
  expect((await menu.boundingBox())!.x).toBeGreaterThanOrEqual((await outline.boundingBox())!.width - 2)
  await menu.getByRole('button', { name: 'Heading only' }).click()
  await expect(grip).toHaveAccessibleName('Move the heading')
  await expect(row.locator('..')).toHaveCSS('box-shadow', 'none')
  await expect(row).not.toHaveCSS('box-shadow', 'none')
  await grip.dragTo(outline.locator('.pw-outline-row').filter({ hasText: 'First' }), {
    targetPosition: { x: 12, y: 2 },
  })
  await expect(blocks).toHaveText(['Two', 'Second', 'First', 'One'])
})

test('Shift narrows the direct trash action to the heading under the pointer', async ({ editorPage: page }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
  await render(page, [
    { type: 'header', data: { text: 'Draft', level: 2 } },
    { type: 'paragraph', data: { text: 'Keep me' } },
  ])
  await page.getByRole('heading', { name: 'Draft' }).fill('Title')
  const row = page.locator('.pw-outline-row--header')
  const trash = row.locator('.pw-outline-trash')
  await row.hover()
  await trash.hover()
  await expect(trash).toHaveAccessibleName('Delete the section…')
  await expect(row.locator('..')).not.toHaveCSS('box-shadow', 'none')
  await page.keyboard.down('Shift')
  await expect(trash).toHaveAccessibleName('Delete the heading')
  await expect(row.locator('..')).toHaveCSS('box-shadow', 'none')
  await expect(row).not.toHaveCSS('box-shadow', 'none')
  await page.keyboard.up('Shift')
  await expect(trash).toHaveAccessibleName('Delete the section…')

  const messages: string[] = []
  page.on('dialog', async (dialog) => {
    messages.push(dialog.message())
    await dialog.dismiss()
  })
  await trash.click()
  await expect(page.locator('.ce-block')).toHaveCount(2)
  await trash.click({ modifiers: ['Shift'] })
  await expect(page.locator('.ce-block')).toHaveText('Keep me')
  expect(messages).toEqual(['Delete this heading and all blocks in its section?'])
})

test('the direct trash button respects the open menu’s heading-only choice', async ({ editorPage: page }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
  await render(page, [
    { type: 'header', data: { text: 'Draft', level: 2 } },
    { type: 'paragraph', data: { text: 'Keep me' } },
  ])
  await page.getByRole('heading', { name: 'Draft' }).fill('Title')
  const row = page.locator('.pw-outline-row--header')
  await row.hover()
  await row.locator('.pw-outline-trigger').click()
  await row.getByRole('button', { name: 'Heading only' }).click()
  await row.locator('.pw-outline-trash').click()
  await expect(page.locator('.ce-block')).toHaveText('Keep me')
})

for (const shiftAtStart of [false, true]) {
  test(`the drag follows Shift when ${shiftAtStart ? 'released' : 'pressed'} mid-drag`, async ({ editorPage: page }) => {
    await page.setViewportSize({ width: 1440, height: 900 })
    await render(page, [
      { type: 'paragraph', data: { text: 'Intro' } },
      { type: 'header', data: { text: 'Draft', level: 2 } },
      { type: 'paragraph', data: { text: 'Body' } },
    ])
    const title = shiftAtStart ? 'Full' : 'Alone'
    await page.getByRole('heading', { name: 'Draft' }).fill(title)
    const row = page.locator('.pw-outline-row--header').filter({ hasText: title })
    const grip = row.locator('.pw-outline-handle')
    await row.hover()
    if (shiftAtStart) await page.keyboard.down('Shift')
    await grip.hover()
    const source = (await grip.boundingBox())!
    const destination = (await page.locator('.pw-outline-row').first().boundingBox())!
    await page.mouse.down()
    await page.mouse.move(source.x - 12, source.y + 10, { steps: 4 })
    await expect(row.locator('.pw-outline-actions')).toHaveClass(/--dragging/)
    await expect(grip).toHaveAccessibleName(shiftAtStart ? 'Move the heading' : 'Move the section')
    if (shiftAtStart) await page.keyboard.up('Shift')
    else await page.keyboard.down('Shift')
    await page.mouse.move(destination.x + 15, destination.y + 4, { steps: 5 })
    await expect(grip).toHaveAccessibleName(shiftAtStart ? 'Move the section' : 'Move the heading')
    await page.mouse.up()
    if (!shiftAtStart) await page.keyboard.up('Shift')
    await expect(page.locator('.ce-block [contenteditable="true"]')).toHaveText(
      shiftAtStart ? ['Full', 'Body', 'Intro'] : ['Alone', 'Intro', 'Body'],
    )
  })
}

test('writing layout stays readable across viewports and the outline releases mobile content', async ({
  editorPage: page,
}) => {
  await render(page, [{ type: 'paragraph', data: { text: 'A paragraph to edit.' } }])
  await page.evaluate(() => localStorage.setItem('pw-outline-collapsed', '0'))
  await page.setViewportSize({ width: 1440, height: 1000 })
  if (await page.locator('.pw-outline').isHidden())
    await page.locator('.pw-outline-opener').click()
  await expect(page.locator('.pw-outline-toggle')).toHaveAccessibleName(
    'Close the outline',
  )
  await expect
    .poll(() =>
      page.locator('.ce-paragraph').evaluate((el) => el.getBoundingClientRect().width),
    )
    .toBeLessThanOrEqual(576)
  await expect(page.locator('[data-pw-editor-mode="json"]')).toContainText('JSON')
  await expect(page.locator('[data-pw-editor-mode="markdown"]')).toContainText('Markdown')

  for (const width of [1024, 375, 320]) {
    await page.setViewportSize({ width, height: 900 })
    await expect(page.locator('.pw-outline')).toBeHidden()
    await expect
      .poll(() => page.evaluate(() => document.documentElement.scrollWidth))
      .toBeLessThanOrEqual(width)
    await expect(page.locator('[data-pw-editor-mode="markdown"]')).toBeInViewport()
    await expect(page.locator('.action-saveAndReturn')).toBeInViewport()
  }
  await page.locator('.pw-outline-opener').click()
  await expect(page.locator('.pw-outline-toggle')).toBeFocused()
  await page.keyboard.press('Escape')
  await expect(page.locator('.pw-outline')).toBeHidden()
  await expect(page.locator('.pw-outline-opener')).toBeFocused()
  await page.locator('.pw-outline-opener').click()
  await page.locator('.pw-outline-label').first().click()
  await expect(page.locator('.pw-outline')).toBeHidden()
})

test('source mode state and clipboard success have visible and accessible feedback', async ({
  editorPage: page,
}) => {
  await render(page, [{ type: 'paragraph', data: { text: 'Copy this paragraph.' } }])
  const markdown = page.locator('[data-pw-editor-mode="markdown"]')
  await expect(markdown).toHaveAttribute('aria-pressed', 'false')
  await markdown.click()
  await expect(markdown).toHaveAttribute('aria-pressed', 'true')
  await expect(page.locator('.editorjs-holder')).toBeHidden()
  await markdown.click()
  await expect(markdown).toHaveAttribute('aria-pressed', 'false')
  await expect(page.locator('.ce-paragraph')).toHaveText('Copy this paragraph.')
  await page.locator('[data-pw-copy-label]').click()
  await expect(page.locator('[data-pw-copy-label]')).toHaveText('Copied')
  await expect(page.locator('[data-pw-copy-status]')).toHaveText(
    'Markdown copied to the clipboard.',
  )
  await page.evaluate(() =>
    document.body.classList.replace('ea-light-scheme', 'ea-dark-scheme'),
  )
  await markdown.click()
  await expect(page.locator('.pw-md .monaco-editor')).toHaveClass(/vs-dark/)
  await page.evaluate(() =>
    document.body.classList.replace('ea-dark-scheme', 'ea-light-scheme'),
  )
  await expect(page.locator('.pw-md .monaco-editor')).not.toHaveClass(/vs-dark/)
  await markdown.click()
})

test('editor and settings use readable theme colors and bounded diagnostics', async ({
  editorPage: page,
}) => {
  await render(page, [
    {
      type: 'quote',
      data: { text: 'A quoted paragraph.', caption: 'An author', alignment: 'left' },
    },
  ])
  // Routine reporting stays quiet; a separate alert emphasizes failures.
  for (const failed of [false, true]) {
    if (failed)
      await page
        .locator('.editorjs-holder')
        .evaluate((holder) =>
          holder.dispatchEvent(
            new CustomEvent('pw:editor-error', { detail: { operation: 'copy' } }),
          ),
        )
    for (const theme of ['dark', 'light']) {
      await page.evaluate((theme) => {
        document.body.classList.toggle('ea-dark-scheme', theme === 'dark')
        document.body.classList.toggle('ea-light-scheme', theme === 'light')
      }, theme)
      await expect
        .poll(() =>
          page.evaluate(() => {
            const color = (selector: string, property: string) =>
              getComputedStyle(document.querySelector(selector)!).getPropertyValue(property)
            return {
              titleMatches: color('.h1Field', 'color') === color('body', 'color'),
              outlineMatches:
                color('.pw-outline', 'background-color') ===
                color('body', 'background-color'),
              panelMatches:
                color('.pw-settings-toggle', 'color') === color('body', 'color'),
              captionVisible:
                color('.cdx-quote__caption', 'color') !== color('body', 'background-color'),
            }
          }),
        )
        .toEqual({
          titleMatches: true,
          outlineMatches: true,
          panelMatches: true,
          captionVisible: true,
        })
      await expect
        .poll(async () => {
          const contrasts = await page.evaluate((failed) => {
            const canvas = document.createElement('canvas')
            canvas.width = canvas.height = 1
            const context = canvas.getContext('2d')!
            const luminance = (color: string): number => {
              context.fillStyle = color
              context.fillRect(0, 0, 1, 1)
              const rgb = [...context.getImageData(0, 0, 1, 1).data]
                .slice(0, 3)
                .map((value) => {
                  const component = value / 255
                  return component <= 0.04045
                    ? component / 12.92
                    : ((component + 0.055) / 1.055) ** 2.4
                })
              return rgb[0]! * 0.2126 + rgb[1]! * 0.7152 + rgb[2]! * 0.0722
            }
            return [
              '.pw-editor-mode',
              '.pw-outline-title',
              '.cdx-quote__caption',
              '.pw-editor-diagnostics summary',
              '.pw-editor-diagnostics .text-muted',
              '.pw-editor-suggestions',
              ...(failed ? ['[data-pw-editor-error]'] : []),
            ].map((selector) => {
              const element = document.querySelector(selector)!
              let surface = element
              while (
                getComputedStyle(surface).backgroundColor === 'rgba(0, 0, 0, 0)' &&
                surface.parentElement
              )
                surface = surface.parentElement
              const foreground = luminance(getComputedStyle(element).color)
              const background = luminance(getComputedStyle(surface).backgroundColor)
              return (
                (Math.max(foreground, background) + 0.05) /
                (Math.min(foreground, background) + 0.05)
              )
            })
          }, failed)
          return Math.min(...contrasts)
        })
        .toBeGreaterThanOrEqual(4.5)
    }
  }
  const panel = page.locator('[data-pw-diagnostics-for]')
  await expect(panel).toBeVisible()
  await panel.locator('summary').click()
  await page.setViewportSize({ width: 320, height: 900 })
  await panel.scrollIntoViewIfNeeded()
  await expect
    .poll(() => page.evaluate(() => document.documentElement.scrollWidth))
    .toBeLessThanOrEqual(320)
  await expect(panel.locator('[data-pw-download-diagnostic]')).toBeInViewport()
})

test.describe('touch controls', () => {
  test.use({ hasTouch: true })

  test('editor, settings and outline controls have 44 pixel touch targets', async ({
    editorPage: page,
  }) => {
    await page.setViewportSize({ width: 375, height: 900 })
    await render(page, [
      { type: 'header', data: { text: 'Draft heading', level: 2 } },
      { type: 'paragraph', data: { text: 'A paragraph in the section.' } },
    ])
    await page.getByRole('heading', { name: 'Draft heading' }).fill('Mobile heading')
    await page.locator('[id$="_h1"]').focus()
    for (const selector of [
      '.pw-editor-mode',
      '.pw-editor-diagnostics summary',
      '.pw-settings-toggle',
      '.page-actions .btn:visible',
    ]) {
      const heights = await page
        .locator(selector)
        .evaluateAll((elements) =>
          elements.map((el) => el.getBoundingClientRect().height),
        )
      expect(heights.length, selector).toBeGreaterThan(0)
      for (const height of heights) expect(height).toBeGreaterThanOrEqual(44)
    }
    await page.locator('.pw-outline-opener').click()
    const size = await page
      .locator('.pw-outline-toggle')
      .evaluate((el) => ({
        width: el.getBoundingClientRect().width,
        height: el.getBoundingClientRect().height,
      }))
    expect(size.width).toBeGreaterThanOrEqual(44)
    expect(size.height).toBeGreaterThanOrEqual(44)

    await expect(page.locator('.pw-outline-text')).toHaveText(['Mobile heading', 'A paragraph in the section.'])
    const triggers = page.locator('.pw-outline-trigger')
    await expect(triggers).toHaveCount(2)
    const trigger = triggers.first()
    await expect(trigger).toBeVisible()
    await expect(page.locator('.pw-outline-trash').first()).toBeHidden()
    const bounds = (await trigger.boundingBox())!
    expect(bounds.width).toBeGreaterThanOrEqual(44)
    expect(bounds.height).toBeGreaterThanOrEqual(44)
    await trigger.tap()
    const menu = page.locator('.pw-outline-menu:popover-open')
    await expect(menu).toBeInViewport({ ratio: 1 })
    expect((await menu.boundingBox())!.y).toBeGreaterThan(
      (await page.locator('.pw-outline-list > li').first().boundingBox())!.height + bounds.y,
    )
    const down = menu.getByRole('button', { name: 'Move down' })
    await expect(down).toBeDisabled()
    await menu.getByRole('button', { name: 'Heading only' }).tap()
    await expect(down).toBeEnabled()
    await down.tap()
    await expect(page.locator('.pw-outline-text')).toHaveText(['A paragraph in the section.', 'Mobile heading'])
    await triggers.first().tap()
    await expect(menu.getByRole('button', { name: 'Delete the block' })).toBeVisible()

    await page.setViewportSize({ width: 1440, height: 900 })
    await expect(menu).toBeVisible()
    await page.setViewportSize({ width: 375, height: 900 })
    await expect(page.locator('.pw-outline')).toBeHidden()
    await expect(menu).toHaveCount(0)
  })
})
