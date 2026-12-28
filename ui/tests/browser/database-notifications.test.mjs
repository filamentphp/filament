import { build } from 'esbuild'
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

import { addTheme, assertAccessible } from './fixtures/accessibility.mjs'

test('stored notifications refresh on open and remain independent of popups', async (context) => {
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage({
        viewport: { width: 390, height: 740 },
    })
    const bundle = await build({
        stdin: {
            resolveDir: 'ui',
            loader: 'tsx',
            contents: `
                import { createRoot } from 'react-dom/client'
                import { DatabaseNotifications, Notifications, sendNotification } from './react/index'
                createRoot(document.getElementById('root')).render(<Notifications>
                    <DatabaseNotifications scope="recipient" methodsUrl="/dashboard" unreadCount={1} />
                </Notifications>)
                sendNotification({ id: 'import', title: 'Import finished', persistent: true })
            `,
        },
        bundle: true,
        write: false,
        jsx: 'automatic',
    })
    const calls = []
    let visits = 0
    let read = false
    let empty = false
    const clearing = Promise.withResolvers()
    await page.route('http://filament.test/dashboard', async (route) => {
        if (route.request().method() === 'GET') {
            visits++
            return route.fulfill({
                contentType: 'text/html',
                body: '<!doctype html><html lang="en"><title>Dashboard</title><main id="root"></main><a id="results" href="/results">Results</a></html>',
            })
        }
        const request = route.request().postDataJSON()
        assert.equal(request.component, 'filament:databaseNotifications')
        assert.equal(request.arguments.scope, 'recipient')
        calls.push(request.method)
        if (request.method === 'markNotificationAsRead') {
            assert.equal(request.arguments.id, 'stored')
            read = true
        }
        if (request.method === 'clearNotifications') {
            await clearing.promise
            empty = true
        }
        return route.fulfill({
            json: {
                result: {
                    items: empty
                        ? []
                        : [
                              {
                                  id: 'stored',
                                  read,
                                  createdAt: '2026-12-22T09:00:00Z',
                                  content: {
                                      title: 'Import finished',
                                      body: {
                                          html: '<a href="#results">View import</a>',
                                          plain: 'View import',
                                      },
                                  },
                              },
                          ],
                    hasMore: false,
                    unreadCount: read || empty ? 0 : 1,
                },
            },
        })
    })
    await page.goto('http://filament.test/dashboard#results')
    await addTheme(page)
    await page.addScriptTag({ content: bundle.outputFiles[0].text })
    await page
        .getByRole('button', { name: 'Dismiss notification' })
        .click({ timeout: 5000 })
    const bell = page.getByRole('button', { name: /^Notifications/ })
    await expect(bell).toHaveAccessibleName('Notifications, 1 unread')
    assert.deepEqual(calls, [])
    await bell.press('Enter')
    const dialog = page.getByRole('dialog', { name: 'Notifications' })
    await expect(dialog.getByText('Import finished')).toBeVisible()
    await assertAccessible(page)
    await dialog.getByRole('button', { name: 'Mark as read' }).press('Space')
    await expect(
        dialog.getByRole('button', { name: 'Mark as unread' }),
    ).toBeFocused()
    await page.keyboard.press('Escape')
    await expect(bell).toBeFocused()
    await expect(bell).toHaveAccessibleName('Notifications')
    await bell.press('Space')
    await dialog
        .getByRole('button', { name: 'Clear', exact: true })
        .press('Enter')
    await expect.poll(() => calls.at(-1)).toBe('clearNotifications')
    await page.keyboard.press('Escape')
    await bell.press('Enter')
    await expect(dialog.getByText('Loading notifications…')).toBeVisible()
    clearing.resolve()
    await expect(dialog.getByText('No notifications')).toBeVisible()
    await assertAccessible(page)
    empty = false
    await page.keyboard.press('Escape')
    await bell.click()
    await dialog.getByRole('link', { name: 'View import' }).press('Enter')
    await expect(dialog).toHaveCount(0)
    await expect.poll(() => visits).toBe(2)
    assert.deepEqual(calls, [
        'getNotifications',
        'markNotificationAsRead',
        'getNotifications',
        'clearNotifications',
        'getNotifications',
        'getNotifications',
    ])
})
