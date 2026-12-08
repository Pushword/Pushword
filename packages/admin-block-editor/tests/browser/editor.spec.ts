import { test, expect, render, saveAndReload } from './fixtures'

for (const style of ['unordered', 'ordered', 'checklist']) {
  test(`${style}: Tab, Shift+Tab and nested content survive saving`, async ({ editorPage: page }) => {
    await render(page, [{ type: 'list', data: { style, items: [{ content: 'Parent', meta: {}, items: [] }] } }])
    const fields = page.locator('.cdx-list__item-content')
    await fields.first().click()
    await page.keyboard.press('End')
    await page.keyboard.press('Tab')
    await expect(fields.first()).toBeFocused()
    await page.keyboard.press('Enter')
    await page.keyboard.press('Tab')
    await page.keyboard.type('Child')
    const child = page.locator('.cdx-list__item-children .cdx-list__item-content').first()
    await expect(child).toHaveText('Child')
    await expect(child).toBeFocused()
    await page.keyboard.press('Shift+Tab')
    await expect(page.locator('.ce-block__content > .cdx-list > .cdx-list__item')).toHaveCount(2)
    await expect(page.locator('.cdx-list__item-children')).toHaveCount(0)
    await page.keyboard.press('Tab')
    await expect(child).toHaveText('Child')
    await page.keyboard.press('Enter')
    await page.keyboard.press('Tab')
    await page.keyboard.type('Grandchild')
    const grandchild = page.locator('.cdx-list__item-children .cdx-list__item-children .cdx-list__item-content')
    await expect(grandchild).toHaveText('Grandchild')
    await saveAndReload(page)
    await expect(page.locator('.ce-block__content > .cdx-list > .cdx-list__item')).toHaveCount(1)
    await expect(page.locator(`.ce-block__content > .cdx-list-${style}`)).toHaveCount(1)
    await expect(fields.first()).toHaveText('Parent')
    await expect(child).toHaveText('Child')
    await expect(grandchild).toHaveText('Grandchild')
  })
}

for (const [tool, selector] of [
  ['bold', 'b,strong'], ['italic', 'i,em'], ['inline-code', 'code'],
  ['marker', 'mark'], ['Strikethrough', 's,strike'], ['small', 'small'], ['link', 'a[href]'],
]) {
  test(`${tool}: native selection, toolbar, undo/redo and save`, async ({ editorPage: page }) => {
    await render(page, [{ type: 'paragraph', data: { text: 'Format me' } }])
    const field = page.locator('.ce-paragraph')
    await field.click()
    await page.keyboard.press('Home')
    await page.keyboard.down('Shift')
    for (let index = 0; index < 6; index++) await page.keyboard.press('ArrowRight')
    await page.keyboard.up('Shift')
    const button = page.locator(`.ce-inline-toolbar button[data-item-name="${tool}"], .ce-inline-toolbar [data-item-name="${tool}"] button`)
    await button.click()
    if (tool === 'link') {
      await page.locator('.link-options__url').fill('https://example.org/editor')
      await page.locator('.link-options__url').press('Enter')
    }
    await expect(field.locator(selector!)).toHaveText('Format')
    await page.keyboard.press('Control+z')
    await expect(field).toHaveJSProperty('innerHTML', 'Format me')
    await expect.poll(() => page.evaluate(() => getSelection()?.toString())).toBe('Format')
    await page.keyboard.press('Control+y')
    await expect(field.locator(selector!)).toHaveText('Format')
    await saveAndReload(page)
    await expect(field).toHaveText('Format me')
    await expect(field.locator(selector!)).toHaveText('Format')
    if (tool === 'link') await expect(field.locator('a')).toHaveAttribute('href', 'https://example.org/editor')
  })
}

test('native typing, line break, undo/redo and immediate save', async ({ editorPage: page }) => {
  await render(page, [{ type: 'paragraph', data: { text: 'Original' } }])
  const field = page.locator('.ce-paragraph')
  await field.click()
  await page.keyboard.press('End')
  await page.keyboard.type(' first')
  // Two typing bursts, separated by the editor's history grouping window.
  await page.waitForTimeout(650)
  await page.keyboard.press('ArrowLeft')
  await page.keyboard.press('End')
  await page.keyboard.type(' second')
  await page.keyboard.press('Control+z')
  await expect(field).toHaveText('Original first')
  await page.keyboard.press('Control+Shift+z')
  await expect(field).toHaveText('Original first second')
  await page.keyboard.press('End')
  await page.keyboard.press('Shift+Enter')
  await page.keyboard.type('Next line')
  await saveAndReload(page)
  await expect(field).toHaveText('Original first secondNext line')
  await expect(field.locator('br')).toHaveCount(1)
})

test('table keyboard navigation and cell edits survive saving', async ({ editorPage: page }) => {
  await render(page, [{ type: 'table', data: { withHeadings: true, content: [['Name', 'Price'], ['Trip', '100']] } }])
  const cells = page.locator('.tc-cell')
  await cells.nth(0).click()
  await page.keyboard.press('Tab')
  await expect(cells.nth(1)).toBeFocused()
  await page.keyboard.press('Shift+Tab')
  await expect(cells.nth(0)).toBeFocused()
  await page.keyboard.press('Enter')
  await expect(cells.nth(2)).toBeFocused()
  await cells.nth(2).fill('Alpine trip')
  await cells.nth(3).fill('120 €')
  await saveAndReload(page)
  await expect(cells).toHaveText(['Name', 'Price', 'Alpine trip', '120 €'])
})

test('native copy/paste preserves formatted text', async ({ editorPage: page }, testInfo) => {
  await render(page, [
    { type: 'paragraph', data: { text: '<b>Copy me</b>' } },
    { type: 'paragraph', data: { text: 'Destination:' } },
  ])
  const clipboard = page.evaluate(() => new Promise(resolve => {
    document.addEventListener('paste', event => resolve({
      text: event.clipboardData?.getData('text/plain'),
      html: event.clipboardData?.getData('text/html'),
    }), { capture: true, once: true })
  }))
  const fields = page.locator('.ce-paragraph')
  await fields.first().click()
  await page.keyboard.press('Home')
  await page.keyboard.press('Shift+End')
  await page.keyboard.press('Control+c')
  await fields.nth(1).click()
  await page.keyboard.press('End')
  await page.keyboard.type(' ')
  await page.keyboard.press('Control+v')
  await testInfo.attach('clipboard', { body: JSON.stringify(await clipboard), contentType: 'application/json' })
  await expect(fields.nth(1)).toHaveText('Destination: Copy me')
  await expect(fields.nth(1).locator('b,strong')).toHaveText('Copy me')
  await saveAndReload(page)
  await expect(fields.nth(1)).toHaveText('Destination: Copy me')
  await expect(fields.nth(1).locator('b,strong')).toHaveText('Copy me')
})

for (const mode of ['markdown', 'json']) {
  test(`${mode} source round trip preserves nested lists`, async ({ editorPage: page }) => {
    await render(page, [{ type: 'list', data: { style: 'ordered', items: [
      { content: 'Parent', meta: {}, items: [{ content: 'Child', meta: {}, items: [] }] },
    ] } }])
    const toggle = page.locator(`[data-pw-editor-mode="${mode}"]`)
    if (mode === 'markdown') await page.locator('.cdx-list__item-content').first().press('Control+u')
    else await toggle.click()
    await expect(page.locator('[data-pw-editor-widget] .monaco-editor')).toBeVisible()
    if (mode === 'markdown') await toggle.press('Control+u')
    else await toggle.click()
    const child = page.locator('.cdx-list__item-children .cdx-list__item-content')
    await expect(child).toHaveText('Child')
    await saveAndReload(page)
    await expect(child).toHaveText('Child')
  })
}

test('editing one block saves the untouched list and table back as written', async ({ editorPage: page }) => {
  const list = '- Rubrique « Apport », vraiment ?\n- Deux'
  const table = '| Départs | Coût |\n| --- | --- |\n| 1 | <span data-value="cost 1">850 €</span> |'
  const markdown = `Intro\n\n${list}\n\n${table}`
  const exported = await page.evaluate(async markdown => {
    const holder = document.querySelector<HTMLElement>('.editorjs-holder')!
    const editor = window.editors[holder.id]
    await new window.EditorJsParseMarkdown(editor, markdown).parseMarkdown()
    // The edit lands in a block that holds its rendered data.
    await editor.blocks.update(editor.blocks.getBlockByIndex(0)!.id, { text: 'Intro edited' })
    return new window.EditorJsExportMarkdown(editor, await editor.saver.save()).exportToMarkdown()
  }, markdown)
  expect(exported).toBe(`Intro edited\n\n${list}\n\n${table}`)
})

test('malformed emphasis remains visible and editable in a list', async ({ editorPage: page }) => {
  const markdown = '- **Option B** Via the cable car\n- ** Option C ** On foot'
  const exported = await page.evaluate(async (source) => {
    const holder = document.querySelector<HTMLElement>('.editorjs-holder')!
    const editor = window.editors[holder.id]
    await new window.EditorJsParseMarkdown(editor, source).parseMarkdown()
    return new window.EditorJsExportMarkdown(editor, await editor.saver.save()).exportToMarkdown()
  }, markdown)
  expect(exported).toBe(markdown)

  const items = page.locator('.cdx-list__item-content')
  await expect(items.first().locator('b,strong')).toHaveText('Option B')
  await expect(items.nth(1)).toHaveText('** Option C ** On foot')
  await items.nth(1).fill('Option C On foot')
  await saveAndReload(page)
  await expect(items.nth(1)).toHaveText('Option C On foot')
})

test('a failed block import shows an error while keeping the source and the other blocks', async ({ editorPage: page }) => {
  const paragraphs = Array.from({ length: 30 }, (_, index) => `Paragraph ${index}`).join('\n\n')
  const markdown = `${paragraphs}\n\n* one\n* two\n\n| A |\n| --- |\n| 1 |`
  const exported = await page.evaluate(async markdown => {
    const holder = document.querySelector<HTMLElement>('.editorjs-holder')!
    const editor = window.editors[holder.id]
    const update = editor.blocks.update
    editor.blocks.update = (id: string, data: unknown, tunes: unknown) =>
      editor.blocks.getById(id).name === 'table'
        ? Promise.reject(new Error('table render failed'))
        : update.call(editor.blocks, id, data, tunes)
    try {
      await new window.EditorJsParseMarkdown(editor, markdown).parseMarkdown()
      return await new window.EditorJsExportMarkdown(editor, await editor.saver.save()).exportToMarkdown()
    } finally {
      editor.blocks.update = update
    }
  }, markdown)

  await page.locator('.pw-editor-modes').scrollIntoViewIfNeeded()
  await expect(page.locator('[data-pw-editor-error]')).toBeInViewport()
  expect(await page.evaluate(() =>
    document.querySelector('[data-pw-editor-error]')!.getBoundingClientRect().bottom <=
    document.querySelector('.ce-block')!.getBoundingClientRect().top,
  )).toBe(true)
  await page.locator('[data-pw-copy-markdown]').focus()
  await page.keyboard.press('Tab')
  const downloadButton = page.locator('[data-pw-editor-error] [data-pw-download-diagnostic]')
  await expect(downloadButton).toBeFocused()
  const downloaded = page.waitForEvent('download')
  await downloadButton.press('Enter')
  expect((await downloaded).suggestedFilename()).toBe('pushword-editor-diagnostic.json')
  await expect(page.locator('.cdx-list__item-content')).toHaveText(['one', 'two'])
  expect(exported).toBe(markdown)
})
