import { build } from 'esbuild'
import assert from 'node:assert/strict'
import { resolve } from 'node:path'
import { after, before, test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

import { addTheme, assertAccessible } from './fixtures/accessibility.mjs'

let browser
let bundle

before(async () => {
    bundle = await build({
        entryPoints: ['ui/tests/browser/fixtures/modal.tsx'],
        outfile: 'modal.js',
        bundle: true,
        write: false,
        jsx: 'automatic',
        alias: { '@filament-hq/ui/react': resolve('ui/react/index.ts') },
    })
    browser = await chromium.launch()
})

after(() => browser?.close())

async function renderWorkspace(context, viewport) {
    const page = await browser.newPage({ viewport })
    const errors = []
    page.on('pageerror', (error) => errors.push(error.message))
    context.after(async () => {
        await page.close()
        assert.deepEqual(errors, [])
    })
    await page.setContent(
        '<!doctype html><html lang="en"><title>Workspace</title><body><div id="root"></div></body></html>',
    )
    await addTheme(page)
    await page.addScriptTag({
        content: bundle.outputFiles.find((file) => file.path.endsWith('.js'))
            .text,
    })
    return page
}

test('a controlled modal traps focus, restores it through nested Escape dismissals and accepts an external close', async (context) => {
    const page = await renderWorkspace(context)
    const trigger = page.getByRole('button', { name: 'Settings' })
    const dialog = page.getByRole('dialog', { name: 'Workspace settings' })
    const archive = dialog.getByRole('button', { name: 'Archive' })
    const done = dialog.getByRole('button', { name: 'Done' })
    await trigger.press('Enter')
    await expect(dialog).toBeFocused()
    await expect(dialog).toHaveAccessibleDescription(
        'Manage this workspace and its projects.',
    )
    await assertAccessible(page)
    await page.keyboard.press('Tab')
    await expect(archive).toBeFocused()
    await page.keyboard.press('Shift+Tab')
    await expect(done).toBeFocused()
    await page.keyboard.press('Tab')
    await expect(archive).toBeFocused()
    await page.keyboard.press('Enter')
    const confirmation = page.getByRole('alertdialog', {
        name: 'Archive workspace?',
    })
    const cancel = confirmation.getByRole('button', { name: 'Cancel' })
    const confirm = confirmation.getByRole('button', {
        name: 'Archive workspace',
    })
    await expect(cancel).toBeFocused()
    await assertAccessible(page)
    await page.keyboard.press('Shift+Tab')
    await expect(confirm).toBeFocused()
    await page.keyboard.press('Enter')
    await expect(confirmation.getByRole('alert')).toHaveText(
        'Move active projects before archiving.',
    )
    await assertAccessible(page)
    await page.keyboard.down('Escape')
    await expect(confirmation).toBeHidden()
    await expect(archive).toBeFocused()
    await page.keyboard.down('Escape')
    await page.keyboard.up('Escape')
    await expect(archive).toBeFocused()
    await page.keyboard.press('Escape')
    await expect(dialog).toBeHidden()
    await expect(trigger).toBeFocused()
    await page.keyboard.press('Enter')
    await done.press('Enter')
    await expect(dialog).toBeHidden()
    await expect(trigger).toBeFocused()
})

test('an uncontrolled modal without tabbable children keeps keyboard scrolling inside and restores the page position', async (context) => {
    const page = await renderWorkspace(context)
    const trigger = page.getByRole('button', { name: 'Activity' })
    const dialog = page.getByRole('dialog', { name: 'Activity log' })
    await trigger.focus()
    const position = await page.evaluate(() => window.scrollY)
    assert.ok(position > 0)
    await page.keyboard.press('Enter')
    await expect(dialog).toBeFocused()
    await page.keyboard.press('Tab')
    await expect(dialog).toBeFocused()
    await page.keyboard.press('Shift+Tab')
    await expect(dialog).toBeFocused()
    const last = dialog.getByText('Published revision 60')
    await expect(last).not.toBeInViewport()
    await page.keyboard.press('End')
    await expect(last).toBeInViewport({ ratio: 1 })
    assert.equal(await page.evaluate(() => window.scrollY), position)
    await page.keyboard.press('Escape')
    await expect(trigger).toBeFocused()
    assert.equal(await page.evaluate(() => window.scrollY), position)
    await page.keyboard.press('Home')
    await page.waitForFunction(() => window.scrollY === 0)
})

test('a controlled confirmation keeps long actions fully reachable at a narrow viewport', async (context) => {
    const page = await renderWorkspace(context, { width: 320, height: 568 })
    const trigger = page.getByRole('button', { name: 'Publish', exact: true })
    const confirmation = page.getByRole('alertdialog', {
        name: 'Publish workspace?',
    })
    const cancel = confirmation.getByRole('button', {
        name: 'Keep editing this draft',
    })
    const confirm = confirmation.getByRole('button', {
        name: 'Publish this revision and notify all workspace members',
    })
    await trigger.press('Enter')
    await expect(cancel).toBeFocused()
    await expect(cancel).toBeInViewport({ ratio: 1 })
    await page.keyboard.press('Enter')
    await expect(trigger).toBeFocused()
    await expect(page.getByRole('status')).toHaveText('Draft')
    await page.keyboard.press('Enter')
    await expect(cancel).toBeFocused()
    await page.keyboard.press('Tab')
    await expect(confirm).toBeFocused()
    await expect(confirm).toBeInViewport({ ratio: 1 })
    assert.ok(
        await confirmation.evaluate(
            (element) => element.scrollWidth <= element.clientWidth,
        ),
    )
    await page.keyboard.press('Enter')
    await expect(trigger).toBeFocused()
    await expect(page.getByRole('status')).toHaveText('Published')
})
