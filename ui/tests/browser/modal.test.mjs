import { build } from 'esbuild'
import assert from 'node:assert/strict'
import { resolve } from 'node:path'
import { after, before, test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

import { addTheme, assertAccessible } from './fixtures/accessibility.mjs'
import {
    confirmedButton,
    modalButton,
    renderRepeater,
    surfaceContent,
    surfaceField,
} from './fixtures/repeater.mjs'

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
    const failure = page.getByRole('listitem', {
        name: 'Move active projects before archiving.',
    })
    // Check contrast once the popup has faded in.
    await expect(failure).toHaveCSS('opacity', '1')
    await expect(confirm).toBeFocused()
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

test('a customized slideover pins its actions, divides them only from scrolled content and dismisses only the targeted dialog', async (context) => {
    const page = await renderWorkspace(context, { width: 960, height: 568 })
    await page.evaluate(() => (document.documentElement.dir = 'rtl'))
    const trigger = page.getByRole('button', { name: 'History' })
    const dialog = page.getByRole('dialog', { name: 'Project history' })
    const search = dialog.getByRole('textbox')
    const restore = dialog.getByRole('button', { name: 'Restore' })
    const close = dialog.getByRole('button', { name: 'Close' })

    await trigger.press('Enter')
    await expect(search).toBeFocused()
    await expect(dialog.getByText('Workspace', { exact: true })).toBeVisible()
    await expect(restore).toBeInViewport({ ratio: 1 })
    const header = dialog.locator('.fi-modal-header')
    const footer = dialog.locator('.fi-modal-footer')
    const transparent = 'rgba(0, 0, 0, 0)'
    await expect(header).toHaveCSS('border-bottom-color', transparent)
    await expect(footer).not.toHaveCSS('border-top-color', transparent)
    const panel = await dialog.boundingBox()
    assert.equal(panel.x + panel.width, page.viewportSize().width)
    assert.equal(panel.width, 24 * 16)
    const action = await restore.boundingBox()
    assert.ok(
        Math.abs(action.x + action.width / 2 - panel.x - panel.width / 2) < 1,
    )
    await assertAccessible(page)

    await page.keyboard.press('Escape')
    await page.mouse.click(10, 10)
    await expect(dialog).toBeVisible()
    await restore.press('Enter')
    const child = page.getByRole('alertdialog', { name: 'Restore revision?' })
    await expect(child).toBeFocused()
    await expect(child.getByRole('button', { name: 'Close' })).toHaveCount(0)
    await page.mouse.click(10, 10)
    await expect(child).toBeHidden()
    await expect(restore).toBeFocused()

    await page.keyboard.press('End')
    await expect(dialog.getByText('Revision 40')).toBeInViewport({ ratio: 1 })
    await expect(header).not.toHaveCSS('border-bottom-color', transparent)
    await expect(footer).toHaveCSS('border-top-color', transparent)
    await expect(close).toBeInViewport({ ratio: 1 })
    await page.keyboard.press('Tab')
    await expect(close).toBeFocused()
    await page.keyboard.press('Enter')
    await expect(trigger).toBeFocused()
})

test('a slide-over follows the draft width and position, respects physical alignment and pins its header and footer unless told not to', async (context) => {
    const editor = modalButton('settings.edit')
    const modal = editor.surfaces.modal
    modal.content = surfaceContent({ name: 'Ada' }, [surfaceField()])
    Object.assign(modal.props, { slideOver: true, alignment: 'right' })
    const wide = { eq: [{ state: 'name' }, { value: 'Wide' }] }
    modal.expressions = {
        width: { if: [wide, { value: '5xl' }, { value: 'sm' }] },
        slideOverPosition: { if: [wide, { value: 'start' }, { value: 'end' }] },
        stickyHeader: { if: [wide, { value: false }, { value: true }] },
    }
    const page = await renderRepeater(context, undefined, {
        state: { name: '' },
        component: {
            type: 'section',
            props: { heading: 'Team' },
            schema: [surfaceField('settings'), editor],
        },
    })
    await page.setViewportSize({ width: 1280, height: 720 })
    await addTheme(page)
    const edit = page.getByRole('button', { name: 'Edit' })
    const dialog = page.getByRole('dialog')
    await edit.click()
    await expect(dialog).toHaveCSS('width', '384px')
    assert.equal((await dialog.boundingBox()).x, 896)
    await expect(dialog.locator('.fi-modal-header')).toHaveCSS(
        'position',
        'sticky',
    )
    const footer = dialog.locator('.fi-modal-footer')
    await expect(footer).toHaveCSS('position', 'sticky')
    const footerBounds = await footer.boundingBox()
    assert.equal(footerBounds.y + footerBounds.height, 720)
    await page.keyboard.press('Escape')
    await expect(dialog).toHaveCount(0)
    await page.getByRole('textbox').fill('Wide')
    await edit.click()
    await expect(dialog).toHaveCSS('width', '1024px')
    assert.equal((await dialog.boundingBox()).x, 0)
    await expect(dialog.locator('.fi-modal-header-content')).toHaveCSS(
        'justify-items',
        'right',
    )
    await expect(dialog.getByRole('textbox')).toBeFocused()
    // An explicit `false` unpins the header, while the unset footer stays pinned.
    await expect(dialog.locator('.fi-modal-header')).toHaveCSS(
        'position',
        'static',
    )
    await expect(footer).toHaveCSS('position', 'sticky')
})

test('a prepared modal focuses its first field without stealing focus from the close button', async (context) => {
    const component = modalButton('settings.edit')
    const preparing = Promise.withResolvers()
    context.after(() => preparing.resolve())
    let attempts = 0
    const page = await renderRepeater(
        context,
        async (route) => {
            if (++attempts === 2) await preparing.promise
            return route.fulfill({
                json: {
                    result: surfaceContent({ name: 'Ada' }, [surfaceField()]),
                },
            })
        },
        { component, state: {} },
    )
    await addTheme(page)
    const trigger = page.getByRole('button', { name: 'Edit', exact: true })
    const dialog = page.getByRole('dialog')
    const close = dialog.getByRole('button', { name: 'Close' })
    await trigger.press('Enter')
    await expect(dialog.getByRole('textbox')).toBeFocused()
    await expect(dialog).toHaveCSS('width', '896px')
    await expect(dialog.locator('.fi-modal-footer')).toHaveCSS(
        'justify-content',
        'start',
    )
    await expect(close).toHaveAttribute('tabindex', '-1')
    await close.click()
    await expect(trigger).toBeFocused()
    await expect(dialog).toHaveCount(0)

    await trigger.press('Enter')
    await close.focus()
    preparing.resolve()
    await expect(dialog.getByRole('textbox')).toBeVisible()
    await expect(close).toBeFocused()
})

test('a blank heading or footer label renders nothing and keeps an accessible name', async (context) => {
    const component = confirmedButton(
        'settings.archive',
        { label: 'Archive' },
        {
            props: {
                heading: ' ',
                description: null,
                submitActionLabel: '',
                cancelActionLabel: 'Cancel',
            },
            expressions: {},
        },
    )
    const page = await renderRepeater(context, () => {}, {
        component,
        state: {},
    })
    await addTheme(page)
    await page.getByRole('button', { name: 'Archive' }).click()
    const dialog = page.getByRole('alertdialog', { name: 'Details' })
    await expect(dialog).toBeVisible()
    await expect(dialog).toHaveCSS('width', '448px')
    await expect(dialog.locator('.fi-modal-footer')).toHaveCSS(
        'justify-content',
        'center',
    )
    await expect(dialog.locator('.fi-modal-heading')).toHaveCount(0)
    const submit = dialog.getByRole('button', { name: 'Continue' })
    await expect(submit).toHaveText('')
    await assertAccessible(page)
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
