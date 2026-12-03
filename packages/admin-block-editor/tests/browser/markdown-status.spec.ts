import { test, expect, render } from './fixtures'

test('Markdown status follows selection, edits and undo without scanning on cursor movement', async ({ editorPage: page }) => {
  await render(page, [{ type: 'paragraph', data: { text: 'L’été, cœur et forêt.' } }])
  await page.locator('[data-pw-editor-mode="markdown"]').click()
  const status = page.locator('.pw-md__status')
  await expect(status).toHaveText('4 words · 1 lines1:1')

  const reads = await page.evaluate(() => {
    const editor = window.monaco!.editor.getEditors().find(editor => editor.getModel()?.getLanguageId() === 'markdown')!
    const model = editor.getModel()!
    const getValue = model.getValue
    let reads = 0
    model.getValue = (...args) => {
      reads++
      return getValue.apply(model, args)
    }
    try {
      editor.setSelection({ startLineNumber: 1, startColumn: 1, endLineNumber: 1, endColumn: 6 })
      editor.setPosition({ lineNumber: 1, column: 8 })
      editor.focus()
    } finally {
      model.getValue = getValue
    }
    return reads
  })
  expect(reads).toBe(0)
  await expect(status).toHaveText('4 words · 1 lines1:8')
  await page.keyboard.press('End')
  await page.keyboard.type(' voyage')
  await expect(status).toHaveText('5 words · 1 lines1:29')
  await page.keyboard.press('Control+z')
  await expect(status).toHaveText('4 words · 1 lines1:22')
  await page.keyboard.press('Control+y')
  await expect(status).toHaveText('5 words · 1 lines1:29')
})
