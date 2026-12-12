import type { Page } from '@playwright/test'
import { test, expect, render, saveAndReload } from './fixtures'

async function startSession(first: Page, paragraphs: string[]): Promise<Page> {
  await render(first, paragraphs.map(text => ({ type: 'paragraph', data: { text } })))
  await saveAndReload(first)

  const second = await first.context().newPage()
  await second.goto(first.url())
  await expect(second.locator('.ce-paragraph')).toHaveCount(paragraphs.length)
  await expect(second.locator('[data-pw-baseline-pending]')).toHaveCount(0)
  for (const page of [first, second]) {
    const controls = page.locator('[data-pw-page-draft]')
    await expect(controls.locator('button')).toHaveAttribute('aria-pressed', 'false')
    await controls.locator('button').click()
    await expect(controls).toHaveAttribute('data-state', 'connected')
    await expect(page.locator('[data-pw-editor-mode="json"]')).toBeHidden()
  }
  return second
}

test('two live editors keep the caret and undo only their own typing', async ({ editorPage: first }) => {
  const second = await startSession(first, ['Alpha', 'Hike', 'Omega'])
  const middle = second.locator('.ce-paragraph').nth(1)
  await middle.click()
  await second.keyboard.press('Home')
  await second.keyboard.insertText('My ')
  await expect(first.locator('.ce-paragraph').nth(1)).toHaveText('My Hike')
  await first.locator('.ce-paragraph').first().click()
  await first.keyboard.press('End')
  await first.keyboard.insertText(' edited')
  await expect(second.locator('.ce-paragraph').first()).toHaveText('Alpha edited')
  await expect(middle).toBeFocused()
  await second.keyboard.insertText('next ')
  await expect(first.locator('.ce-paragraph').nth(1)).toHaveText('My next Hike')
  await second.keyboard.press('Control+z')
  await expect(first.locator('.ce-paragraph').nth(1)).toHaveText('My Hike')
  await expect(first.locator('.ce-paragraph').first()).toHaveText('Alpha edited')
  await expect(second.locator('#pw-edit-lock-banner')).toBeHidden()
  await second.keyboard.press('Control+z')
  await expect(first.locator('.ce-paragraph').nth(1)).toHaveText('Hike')
  await expect(first.locator('.ce-paragraph').first()).toHaveText('Alpha edited')
  await second.keyboard.press('Control+Shift+z')
  await expect(first.locator('.ce-paragraph').nth(1)).toHaveText('My Hike')
  await second.keyboard.press('Home')
  for (let i = 0; i < 3; i++) await second.keyboard.press('ArrowRight')
  const saved = first.waitForResponse(response => response.request().method() === 'POST' && response.url() === first.url())
  await first.keyboard.press('ControlOrMeta+s')
  expect((await saved).status()).toBe(204)
  for (const page of [first, second]) {
    await expect(page.locator('[data-pw-page-draft]')).toHaveAttribute('data-state', 'connected')
  }
  await expect(middle).toBeFocused()
  await second.keyboard.insertText('new ')
  await expect(first.locator('.ce-paragraph').nth(1)).toHaveText('My new Hike')
  await second.close()
  await saveAndReload(first)
})

test('offline block changes merge with Markdown edits and survive a reload', async ({ editorPage: first }) => {
  const second = await startSession(first, ['Opening', 'Middle', 'End'])
  await first.locator('[data-pw-editor-mode="markdown"]').click()
  await expect(first.locator('.pw-md__status')).toBeVisible()
  await second.route('**/draft', route => route.abort('internetdisconnected'))
  await second.locator('.ce-paragraph').nth(1).click()
  await second.keyboard.press('End')
  await second.keyboard.insertText(' offline')
  await expect(second.locator('[data-pw-page-draft]')).toHaveAttribute('data-state', 'offline')
  await first.evaluate(() => {
    const editor = window.monaco!.editor.getEditors().find(editor => editor.getModel()?.getLanguageId() === 'markdown')!
    editor.focus()
    editor.setPosition({ lineNumber: 1, column: 8 })
  })
  await first.keyboard.insertText(' live')
  await expect(first.locator('[data-pw-page-draft]')).toHaveAttribute('data-state', 'buffered')
  await second.unroute('**/draft')
  const expected = 'Opening live\n\nMiddle offline\n\nEnd'
  await expect(first.locator('[data-editor="markdown"]')).toHaveValue(expected)
  await expect(second.locator('.ce-paragraph').first()).toHaveText('Opening live')
  await first.keyboard.press('Control+z')
  await expect(second.locator('.ce-paragraph').first()).toHaveText('Opening')
  await expect(second.locator('.ce-paragraph').nth(1)).toHaveText('Middle offline')
  const savedBody = async () => first.evaluate(async () => {
    const url = new URL(location.href)
    url.searchParams.set('_pw_form_snapshot', '1')
    const response = await fetch(url)
    return new DOMParser().parseFromString(await response.text(), 'text/html')
      .querySelector<HTMLTextAreaElement>('textarea[name="Page[mainContent]"]')!.value
  })
  expect(await savedBody()).toBe('Opening\n\nMiddle\n\nEnd')
  const toggle = second.locator('[data-pw-page-draft] button')
  await toggle.click()
  await expect(toggle).toHaveAttribute('aria-pressed', 'false')
  await second.locator('.ce-paragraph').nth(1).click()
  await second.keyboard.press('End')
  await second.keyboard.insertText(' again')
  await toggle.click()
  await expect(first.locator('[data-editor="markdown"]')).toHaveValue('Opening\n\nMiddle offline again\n\nEnd')
  await second.close()
  expect(await savedBody()).toBe('Opening\n\nMiddle\n\nEnd')
  await saveAndReload(first)
  await expect(first.locator('.ce-paragraph')).toHaveText(['Opening', 'Middle offline again', 'End'])
})
