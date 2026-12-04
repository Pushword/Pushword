import type { Page } from '@playwright/test'
import { test, expect, render, saveAndReload } from './fixtures'

async function copyText(page: Page, text: string): Promise<void> {
  await page.evaluate(text => {
    const source = document.createElement('textarea')
    source.id = 'clipboard-source'
    source.value = text
    document.body.append(source)
  }, text)
  const source = page.locator('#clipboard-source')
  await source.focus()
  await page.keyboard.press('Control+a')
  await page.keyboard.press('Control+c')
  await source.evaluate(element => element.remove())
}

test('pasting a Markdown autolink creates a visible link in the editor', async ({ editorPage: page }) => {
  await render(page, [{ type: 'paragraph', data: { text: 'Source' } }])
  await copyText(page, '<https://example.test/voyage>')
  await page.locator('.ce-paragraph').click()
  await page.keyboard.press('End')
  await page.keyboard.press('Control+v')

  const link = page.getByRole('link', { name: 'https://example.test/voyage' })
  await expect(link).toBeVisible()
  await expect(link).toHaveAttribute('href', 'https://example.test/voyage')
  await saveAndReload(page)
  await expect(link).toBeVisible()
})

for (const sample of [
  { name: 'plain text', text: "le voyage et la personne qui l'a imaginé", href: null },
  { name: 'an absolute URL', text: 'https://example.com/voyage', href: 'https://example.com/voyage' },
  { name: 'an internal URL', text: '/voyage', href: '/voyage' },
]) {
  test(`pasting ${sample.name} over selected text preserves the expected content`, async ({ editorPage: page }) => {
    await render(page, [{ type: 'paragraph', data: { text: 'mon mot' } }])
    await copyText(page, sample.text)

    const field = page.locator('.ce-paragraph')
    await field.click()
    await page.keyboard.press('Home')
    await page.keyboard.press('Shift+End')
    await expect.poll(() => page.evaluate(() => getSelection()?.toString())).toBe('mon mot')
    await page.keyboard.press('Control+v')

    const expectedText = sample.href ? 'mon mot' : sample.text
    await expect(field).toHaveText(expectedText)
    if (sample.href) {
      await expect(field.locator('a')).toHaveAttribute('href', sample.href)
    } else {
      await expect(field.locator('a')).toHaveCount(0)
    }
    await saveAndReload(page)
    await expect(field).toHaveText(expectedText)
    if (sample.href) {
      await expect(field.locator('a')).toHaveAttribute('href', sample.href)
    } else {
      await expect(field.locator('a')).toHaveCount(0)
    }
  })
}
