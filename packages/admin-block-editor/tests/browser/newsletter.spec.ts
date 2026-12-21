import { test, expect, render } from './fixtures'
import type { Locator, Page } from '@playwright/test'

async function openCampaign(page: Page): Promise<void> {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await page.goto('/admin/newsletter/campaign/new')
  await page.locator('#Campaign_audience').selectOption({ label: 'Localhost news (localhost.dev)' })
  await page.waitForFunction(() => {
    const holder = document.querySelector<HTMLElement>('.editorjs-holder')
    return holder && window.editors?.[holder.id]?.blocks
  })
  await expect(page.locator('.pw-newsletter-design-canvas')).toBeVisible()
}

async function expectClickable(control: Locator): Promise<void> {
  await expect.poll(() => control.evaluate((element) => {
    const { left, right, top, width, height } = element.getBoundingClientRect()
    const hit = document.elementFromPoint(left + width / 2, top + height / 2)
    return left >= 0 && right <= innerWidth && element.contains(hit)
  })).toBe(true)
}

for (const interaction of ['mouse', 'keyboard', 'mobile'] as const) {
  test(`calendar creates a dated draft with ${interaction}`, async ({ page }) => {
    const errors: string[] = []
    page.on('pageerror', error => errors.push(error.message))
    await page.setViewportSize({ width: interaction === 'mobile' ? 390 : 1440, height: 1000 })
    await page.goto('/admin/newsletter/calendar?host=')
    const day = page.locator('.pw-calendar-day[data-date]').nth(10)
    await expect(day).toBeVisible()
    const date = await day.getAttribute('data-date')
    if (interaction === 'keyboard') {
      const link = day.getByRole('link')
      await link.focus()
      await page.keyboard.press('Enter')
    } else {
      await day.click()
    }
    await page.waitForURL('**/admin/newsletter/campaign/new?scheduledAt=*')
    await expect(page.locator('#Campaign_scheduledAt')).toHaveValue(`${date}T00:00`)
    await expect(page.getByRole('button', { name: 'Save draft', exact: true })).toBeVisible()
    expect(errors).toEqual([])
  })
}

test('calendar time slots prefill the selected day and time', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await page.goto('/admin/newsletter/calendar?host=')
  await page.getByRole('tab', { name: 'Week view', exact: true }).click()
  const date = await page.locator('[role="columnheader"][data-date]').nth(3).getAttribute('data-date')
  const slot = page.locator('[data-time="09:30:00"]').last()
  await slot.scrollIntoViewIfNeeded()
  const bounds = await slot.boundingBox()
  expect(bounds).not.toBeNull()
  await page.mouse.click(bounds!.x + bounds!.width / 2, bounds!.y + bounds!.height / 2)
  await page.waitForURL('**/admin/newsletter/campaign/new?scheduledAt=*')
  await expect(page.locator('#Campaign_scheduledAt')).toHaveValue(`${date}T09:30`)
})

for (const kind of ['campaign', 'automation'] as const) {
  test(`${kind} preview loads an image from the media library`, async ({
    page,
  }, testInfo) => {
    // The fixture's canonical domain is not served by the local test server.
    await page.route('https://localhost.dev/media/**', async (route) => {
      const response = await route.fetch({
        url: route
          .request()
          .url()
          .replace('https://localhost.dev', 'http://127.0.0.1:9079'),
      })
      await route.fulfill({ response })
    })
    if (kind === 'campaign') {
      await openCampaign(page)
    } else {
      await page.goto('/admin/newsletter/automation/new')
      await page
        .locator('#Automation_audience')
        .selectOption({ label: 'Localhost news (localhost.dev)' })
      await expect(
        page.locator('textarea[data-pw-criteria]:not(.pw-criteria-hidden)'),
      ).toHaveCount(0)
      await page.locator('.field-collection-add-button').first().click()
      await page.waitForFunction(() => {
        const holder = document.querySelector<HTMLElement>('.editorjs-holder')
        return holder && window.editors?.[holder.id]?.blocks
      })
      await expect(page.locator('.pw-newsletter-design-canvas')).toBeVisible()
    }
    await render(page, [
      { type: 'image', data: { media: '1.jpg', caption: 'Initial caption' } },
    ])
    await page.locator('.image-tool__caption').fill('Mountain & lake')
    await expect(page.locator('textarea[id$="_bodyMarkdown"]')).toHaveValue(
      '![Mountain & lake](1.jpg)',
    )
    await page.locator('[id$="_subject"]').fill('Trip newsletter')
    const preview = page.locator(`[data-preview-kind="${kind}"]`)
    await expect(preview.locator('iframe')).toHaveAttribute(
      'srcdoc',
      /src="https:\/\/localhost\.dev\/media\/default\/1\.jpg"/,
    )
    await expect(preview.locator('[data-preview-status]')).toHaveAttribute('data-state', 'ready')
    const image = preview.frameLocator('iframe').locator('img[alt="Mountain & lake"]')
    await expect
      .poll(() => image.evaluate((img) => (img as HTMLImageElement).naturalWidth))
      .toBeGreaterThan(0)
    for (const width of ['mobile', 'desktop']) {
      await preview.locator(`[data-preview-width="${width}"]`).click()
      await expect(image).toBeVisible()
    }
    await preview.screenshot({ path: testInfo.outputPath(`${kind}-image.png`) })
    await page.unrouteAll({ behavior: 'wait' })
  })
}

test('automation live preview settles after adding a card list', async ({ page }) => {
  await page.goto('/admin/newsletter/automation/new')
  await page.locator('#Automation_audience').selectOption({ label: 'Localhost news (localhost.dev)' })
  await expect(page.locator('textarea[data-pw-criteria]:not(.pw-criteria-hidden)')).toHaveCount(0)
  await page.locator('.field-collection-add-button').first().click()
  await page.locator('.ce-paragraph').click()
  await page.locator('.ce-toolbar__plus').click()
  await page.locator('.ce-popover-item[data-item-name="card_list"]').click()
  await page.locator('.cardlist-add-btn').click()
  const slug = page.locator('.cardlist-slug-input')
  await slug.fill('missing-card-page')
  await page.locator('[id$="_subject"]').focus()

  await expect(slug).toHaveAttribute('aria-invalid', 'true')
  await expect(page.locator('textarea[id$="_bodyMarkdown"]')).toHaveValue(/missing-card-page/)
  const preview = page.locator('[data-preview-kind="automation"]')
  await expect(preview.locator('[data-preview-status]')).toHaveAttribute('data-state', 'ready')
  const previewUrl = new URL((await preview.getAttribute('data-preview-url'))!, page.url()).href
  let refreshes = 0
  const repeatedRefresh = page.waitForRequest(
    request => request.method() === 'POST' && request.url() === previewUrl && ++refreshes > 1,
    { timeout: 1_800 },
  )
  // The validation warning can trigger one final save. A loop sends more.
  await expect(repeatedRefresh).rejects.toThrow('Timeout')
})

test('automation steps keep campaign tools and independent editors when added, saved and reopened', async ({ page }, testInfo) => {
  const errors: string[] = []
  page.on('pageerror', error => errors.push(error.message))
  await openCampaign(page)
  const campaignTools = await page.evaluate(() => Object.keys(window.editorjsConfig!.tools).sort())
  expect(campaignTools).toContain('newsletterBlock')
  await page.goto('/admin/newsletter/automation/new')
  const sequenceName = `Editor sequence ${testInfo.project.name} ${testInfo.repeatEachIndex}`
  await page.locator('#Automation_name').fill(sequenceName)
  await page.locator('#Automation_audience').selectOption({ label: 'Localhost news (localhost.dev)' })
  await expect(page.locator('textarea[data-pw-criteria]:not(.pw-criteria-hidden)')).toHaveCount(0)
  await page.locator('.field-collection-add-button').first().click()
  await page.locator('.field-collection-add-button').first().click()
  const entries = page.locator('.pw-newsletter-sequence .field-collection-item')
  const expectCampaignTools = async () => {
    for (const entry of await entries.all()) {
      await expect.poll(() => entry.locator('.editorjs-holder').evaluate(holder =>
        Object.keys(window.editorjsConfigs![holder.id]!.tools!).sort(),
      )).toEqual(campaignTools)
    }
  }
  await expect(entries).toHaveCount(2)
  await expectCampaignTools()
  await expect(entries.nth(0).locator('.accordion-button').first()).toContainText('Email 1')
  await expect(entries.nth(1).locator('.accordion-button').first()).toContainText('Email 2')
  for (const [index, text] of ['First message', 'Second message'].entries()) {
    await entries.nth(index).locator('[id$="_subject"]').fill(text)
    await entries.nth(index).locator('.ce-paragraph').fill(text)
    await expect(entries.nth(index).locator('textarea[id$="_bodyMarkdown"]')).toHaveValue(text)
  }
  const first = entries.nth(0)
  const second = entries.nth(1)
  const secondSummary = second.locator('summary').first()
  const secondSubject = second.locator('[id$="_subject"]')
  await second.locator('[data-pw-delay-preview]').fill('2')
  await second.getByLabel('Delay unit').selectOption({ label: 'days' })
  await expect(secondSummary).toContainText('Second message')
  await expect(secondSummary).toContainText('2 d')
  await first.locator('.ce-paragraph').focus()
  await page.keyboard.press('Control+u')
  await expect(first.locator('.editorjs-holder')).toBeHidden()
  await expect(second.locator('.editorjs-holder')).toBeVisible()
  await expect(first.locator('.monaco-editor')).toBeVisible()
  await first.locator('[data-pw-editor-mode="markdown"]').click()
  await expect(first.locator('.editorjs-holder')).toBeVisible()
  await second.locator('[data-pw-editor-mode="json"]').click()
  await expect(second.locator('.monaco-editor')).toBeVisible()
  await expect(first.locator('.editorjs-holder')).toBeVisible()
  await second.locator('[data-pw-editor-mode="json"]').click()
  await expect(second.locator('.editorjs-holder')).toBeVisible()
  await page.evaluate(() => Object.defineProperty(navigator.clipboard, 'writeText', {
    value: async (text: string) => { document.body.dataset.copiedMarkdown = text },
  }))
  await second.locator('[data-pw-copy-markdown]').click()
  await expect(page.locator('body')).toHaveAttribute('data-copied-markdown', 'Second message')
  await page.getByRole('button', { name: 'Create automation', exact: true }).click()
  await page.waitForURL('**/admin/newsletter/automation')
  const row = page.locator('tr').filter({ hasText: sequenceName })
  await row.getByRole('button', { name: /^Actions for row / }).click()
  await row.locator('.action-edit').click()
  await expect(entries).toHaveCount(2)
  await expect(first.locator('[id$="_subject"]')).toBeHidden()
  await expect(secondSubject).toBeHidden()
  await expect(secondSummary).toContainText('2 d')
  await secondSummary.press('Enter')
  await expect(second.locator('[data-pw-delay-preview]')).toHaveValue('2')
  await expect(second.getByLabel('Delay unit')).toHaveValue('1440')
  await expect(second.locator('[data-preview-status]')).toHaveAttribute('data-state', 'ready')
  await expect(first.locator('iframe')).toHaveAttribute('srcdoc', '')
  await expect(first.locator('.ce-paragraph')).toHaveText('First message')
  await expect(second.locator('.ce-paragraph')).toHaveText('Second message')
  await expectCampaignTools()
  await secondSubject.fill('')
  await secondSummary.click()
  await page.locator('.action-saveAndReturn').click()
  await expect(secondSubject).toBeFocused()
  await expect(first.locator('[id$="_subject"]')).toBeHidden()
  await secondSubject.fill('Second message')
  await second.locator('.ce-paragraph').click()
  await second.locator('.ce-toolbar__plus').click()
  await second.locator('.ce-popover-item[data-item-name="newsletterBlock"]').click()
  const block = second.locator('.pw-newsletter-block')
  await expect(block.getByRole('combobox', { name: 'Source', exact: true })).toHaveValue('library')
  const search = page.waitForResponse(response => response.url().includes('/newsletter/block-content?provider=library'))
  await block.getByRole('button', { name: 'Search', exact: true }).click()
  const response = await search
  expect(new URL(response.url()).searchParams.get('audience')).toBe(await page.locator('#Automation_audience').inputValue())
  expect(response.status()).toBe(200)
  await second.locator('[data-pw-editor-mode="markdown"]').click()
  await expect(second.locator('.monaco-editor')).toBeVisible()
  await second.locator('.field-collection-delete-button').click()
  await expect(entries).toHaveCount(1)
  await expect.poll(() => page.evaluate(() => Object.keys(window.editors).length)).toBe(1)
  await expect.poll(() => page.evaluate(() => window.monaco!.editor.getModels().length)).toBe(0)
  expect(errors).toEqual([])
})

test('campaign link options remain clickable over the live preview', async ({ page }) => {
  await openCampaign(page)
  await render(page, [
    {
      type: 'paragraph',
      data: { text: 'Explore our nature activities.' },
      tunes: { textAlign: 'right' },
    },
  ])
  const paragraph = page.locator('.ce-paragraph')
  await paragraph.scrollIntoViewIfNeeded()
  await paragraph.focus()
  await paragraph.evaluate((el) => {
    const range = document.createRange()
    range.selectNodeContents(el)
    const selection = window.getSelection()!
    selection.removeAllRanges()
    selection.addRange(range)
  })
  await paragraph.dispatchEvent('mouseup')
  const inline = page.locator('.ce-popover--inline.ce-popover--opened')
  await inline.getByRole('button', { name: 'Link', exact: true }).click()
  const options = inline.locator('.link-options-wrapper')
  await expect(options).toBeVisible()
  await expect
    .poll(() =>
      options.evaluate((el) => {
        const rect = el.getBoundingClientRect()
        const preview = document
          .querySelector('.pw-newsletter-design-preview')!
          .getBoundingClientRect()
        const x = Math.max(rect.left, preview.left) + 8
        const y = rect.top + rect.height / 2
        return x < rect.right && el.contains(document.elementFromPoint(x, y))
      }),
    )
    .toBe(true)
  await options
    .getByRole('combobox', { name: 'Style', exact: true })
    .selectOption({ label: 'Text link' })
})

test('campaign table options remain usable beside the live preview', async ({ page }) => {
  await openCampaign(page)
  await render(page, [
    { type: 'table', data: { content: [['First column', 'Last column']] } },
  ])
  const cell = page.locator('.tc-cell').last()
  await cell.scrollIntoViewIfNeeded()
  await cell.click()
  await cell.hover()
  await page.getByRole('button', { name: 'Column options', exact: true }).click()
  const menu = page.locator('.tc-toolbox--column .tc-popover--opened')
  await menu.getByRole('menuitemradio', { name: 'Align center', exact: true }).click()
  await expect(cell).toHaveCSS('text-align', 'center')
})

test('campaign segments offer all or any once a condition exists', async ({ page }) => {
  await openCampaign(page)
  const conjunction = page.locator('.pw-criteria-conjunction')
  await expect(page.locator('.pw-criteria-empty')).toBeVisible()
  await expect(conjunction).toBeHidden()
  await page.getByRole('button', { name: 'Add a condition' }).click()
  await expect(conjunction).toBeVisible()
})

test('audience interests can be added and removed before opening email design', async ({ page }) => {
  await openCampaign(page)
  const audience = await page.locator('#Campaign_audience').inputValue()
  await page.goto(`/admin/newsletter/audience/${audience}/edit`)
  const interests = page.locator('#Audience_interests input')
  const count = await interests.count()
  await page.getByRole('button', { name: 'Add an interest' }).click()
  await expect(interests).toHaveCount(count + 1)
  await expect(interests.last()).toBeFocused()
  await page.locator('#Audience_interests .field-collection-delete-button').last().click()
  await expect(interests).toHaveCount(count)

  await page.setViewportSize({ width: 320, height: 568 })
  await page.locator('.pw-newsletter-more-actions .dropdown-toggle').click()
  await page.getByRole('button', { name: 'Email design' }).click()
  await expect(page.locator('[data-pw-email-preview]')).toHaveAttribute('data-initialized', 'true')
  await page.evaluate(() => window.scrollTo({ top: 780, behavior: 'instant' }))
  const preview = page.locator('[data-design-panel="preview"]')
  await expectClickable(preview)
  await preview.click()
  await expectClickable(page.locator('[data-preview-width="desktop"]'))
})

test('saving from a campaign preview reveals the invalid field', async ({ page }) => {
  await openCampaign(page)
  await page.setViewportSize({ width: 375, height: 812 })
  const rate = page.locator('#Campaign_rateSeconds')
  await rate.evaluate((input: HTMLInputElement) => { input.value = '1.5' })
  await page.locator('[data-design-panel="preview"]').click()
  await page.locator('.action-saveAndReturn').click()
  await expect(rate).toBeFocused()
  await expectClickable(rate)
})

test('campaign editor and preview switches stay clickable below the sticky header', async ({
  page,
}) => {
  await openCampaign(page)
  await render(page, [
    {
      type: 'paragraph',
      data: { text: Array(60).fill('Newsletter content line.').join('<br>') },
    },
  ])
  const editor = page.locator('.pw-newsletter-design-editor')
  const previewButton = page.locator('[data-design-panel="preview"]')
  const editorButton = page.locator('[data-design-panel="settings"]')
  for (const width of [1199, 768, 375]) {
    await page.setViewportSize({ width, height: 812 })
    await page.evaluate(() => window.scrollTo({ top: 780, behavior: 'instant' }))
    await expectClickable(previewButton)
    await previewButton.click()
    await expect(editor).toBeHidden()
    await expectClickable(page.locator('[data-preview-width="desktop"]'))
    await editorButton.click()
    await expect(editor).toBeVisible()
  }
})

test('automation preview width controls fit and remain clickable on a narrow screen', async ({
  page,
}) => {
  await page.setViewportSize({ width: 375, height: 812 })
  await page.goto('/admin/newsletter/automation/new')
  await page.locator('#Automation_audience').selectOption({ label: 'Localhost news (localhost.dev)' })
  // Criteria editors mount asynchronously and can move the sequence button during a click.
  await expect(page.locator('textarea[data-pw-criteria]:not(.pw-criteria-hidden)')).toHaveCount(0)
  await page.locator('.field-collection-add-button').first().click()
  const preview = page.locator('[data-preview-kind="automation"]')
  await preview.locator('[data-design-panel="preview"]').click()
  await expect(preview.locator('[data-test-url]')).toBeVisible()
  const desktop = preview.locator('[data-preview-width="desktop"]')
  await desktop.scrollIntoViewIfNeeded()
  await expectClickable(desktop)
  await desktop.click()
  await expect(preview).toHaveAttribute('data-viewport', 'desktop')
  await preview.locator('[data-preview-width="mobile"]').click()
  await expect(preview).toHaveAttribute('data-viewport', 'mobile')
  await preview.locator('[data-design-panel="settings"]').click()
  await expect(preview.locator('.pw-newsletter-design-editor')).toBeVisible()
})
