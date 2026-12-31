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

test('live notifications catch up after reconnects and writes without replaying popups', async (context) => {
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage()
    const bundle = await build({
        stdin: {
            resolveDir: 'ui',
            loader: 'tsx',
            contents: `
                import { createRoot } from 'react-dom/client'
                import { DatabaseNotifications, Notifications } from './react/index'
                import { configureRealtime } from './react/realtime'

                configureRealtime(({ customHandler }) => {
                    const listeners = new Map()
                    const connection = { state: 'connected', socket_id: '1.2' }
                    window.disconnects = 0
                    window.receive = (data) => listeners.get('filament.subject.changed')?.(data)
                    return {
                        connection,
                        subscribe(channelName) {
                            window.join = socketId => {
                                connection.socket_id = socketId
                                customHandler({ channelName, socketId }, (error, grant) => {
                                    if (grant?.auth === socketId + ':' + channelName)
                                        listeners.get('pusher:subscription_succeeded')()
                                })
                            }
                            window.join(connection.socket_id)
                            return {
                                bind: (event, listener) => listeners.set(event, listener),
                                unbind: event => listeners.delete(event),
                            }
                        },
                        unsubscribe: name => { window.left = name },
                        connect: () => { connection.state = 'connected' },
                        disconnect() {
                            connection.state = 'disconnected'
                            window.disconnects++
                        },
                    }
                })
                const root = createRoot(document.getElementById('root'))
                window.leave = () => root.unmount()
                window.showBell = visible => root.render(<Notifications key={window.pageKey} methodsUrl="/dashboard"
                    broadcastNotifications={{ channel: 'private-recipient', scope: 'recipient' }}>
                    {visible && <DatabaseNotifications scope="recipient" methodsUrl="/dashboard" unreadCount={0} />}
                </Notifications>)
                window.showBell(true)
            `,
        },
        bundle: true,
        write: false,
        jsx: 'automatic',
    })
    const writing = Promise.withResolvers()
    const release = Promise.withResolvers()
    const pendingPopup = Promise.withResolvers()
    const rejoining = Promise.withResolvers()
    let items = []
    let popupReads = 0
    let allowed = true
    function store(title) {
        items.unshift({
            id: title,
            read: false,
            createdAt: '2026-12-22T09:00:00Z',
            content: { title },
        })
    }
    await page.route('http://filament.test/dashboard', async (route) => {
        if (route.request().method() === 'GET')
            return route.fulfill({
                contentType: 'text/html',
                body: '<main id="root"></main>',
            })
        const {
            component,
            method,
            arguments: parameters,
        } = route.request().postDataJSON()
        assert.equal(parameters.scope, 'recipient')
        if (!allowed) return route.fulfill({ status: 403 })
        const respond = (result) => route.fulfill({ json: { result } })
        if (component === 'filament:broadcastNotifications') {
            if (parameters.socketId === '2.3') {
                rejoining.resolve(respond)
                return
            }
            if (method === 'filament:authorizeRealtime')
                return respond({
                    auth: parameters.socketId + ':private-recipient',
                })
            assert.equal(method, 'getBroadcastNotification')
            if (parameters.id === 'stale') {
                pendingPopup.resolve(route)
                return
            }
            assert.equal(parameters.id, 'delivery')
            popupReads++
            return respond({ title: 'Live popup', persistent: true })
        }
        assert.equal(component, 'filament:databaseNotifications')
        if (method === 'getUnreadCount')
            return respond({ unreadCount: items.length })
        if (method === 'clearNotifications') {
            items = []
            writing.resolve()
            await release.promise
            return respond({ items: [], unreadCount: 0, hasMore: false })
        }
        assert.equal(method, 'getNotifications')
        return respond({ items, unreadCount: items.length, hasMore: false })
    })
    store('While closed')
    await page.goto('http://filament.test/dashboard')
    await addTheme(page)
    await page.addScriptTag({ content: bundle.outputFiles[0].text })
    const bell = page.locator('.fi-topbar-database-notifications-btn')
    await expect(bell).toHaveAccessibleName('Notifications, 1 unread')

    // Inertia replaces the page component even when the recipient stays the same.
    const rejoined = page.waitForResponse(
        (response) =>
            response.request().postDataJSON()?.method === 'getUnreadCount',
    )
    await page.evaluate(() => {
        window.pageKey = 'next'
        window.showBell(true)
    })
    await rejoined
    assert.equal(await page.evaluate(() => window.disconnects), 0)

    store('Project assigned')
    await page.evaluate(() => {
        window.receive({ popup: 'delivery' })
        window.receive({})
    })
    // A dismissed pop-up stays in the page, inert, while it animates out.
    const livePopup = page
        .getByRole('listitem', { name: 'Live popup' })
        .and(page.locator(':not([inert])'))
    await expect(livePopup).toBeVisible()
    await expect(bell).toHaveAccessibleName('Notifications, 2 unread')
    await page.getByRole('button', { name: 'Dismiss notification' }).click()
    await bell.click()
    const dialog = page.getByRole('dialog')
    await expect(dialog.getByText('Project assigned')).toBeVisible()
    await page.evaluate(() => window.receive({ popup: 'stale' }))
    const stale = await pendingPopup.promise
    store('While offline')
    await page.evaluate(() => window.join('2.3'))
    const grant = await rejoining.promise
    await stale.fulfill({ status: 403 })
    await grant({ auth: '2.3:private-recipient' })
    await expect(dialog.getByText('While offline')).toBeVisible()
    await expect(bell).toHaveAttribute('aria-label', 'Notifications, 3 unread')
    assert.equal(popupReads, 1)
    await dialog.getByRole('button', { name: 'Clear', exact: true }).click()
    await writing.promise
    store('During clear')
    await page.evaluate(() => {
        window.receive({})
        window.receive({})
    })
    release.resolve()
    await expect(dialog.getByText('During clear')).toBeVisible()
    await expect(dialog.getByText('While offline')).toHaveCount(0)
    await expect(bell).toHaveAttribute('aria-label', 'Notifications, 1 unread')

    await page.evaluate(() => window.showBell(false))
    await expect(bell).toHaveCount(0)
    await page.evaluate(() => window.receive({ popup: 'delivery' }))
    await expect(livePopup).toBeVisible()
    await page.getByRole('button', { name: 'Dismiss notification' }).click()
    await page.evaluate(() => window.showBell(true))
    await bell.click()
    await expect(dialog.getByText('During clear')).toBeVisible()

    allowed = false
    await page.evaluate(() => window.join('3.4'))
    await expect(dialog.getByRole('alert')).toBeVisible()
    await expect(dialog.getByText('During clear')).toHaveCount(0)
    await expect(bell).toHaveAttribute('aria-label', 'Notifications')
    assert.equal(await page.evaluate(() => window.left), 'private-recipient')
    assert.equal(await page.evaluate(() => window.disconnects), 1)
    await page.evaluate(() => window.leave())
})

test('stored notification actions change the notification only after they succeed', async (context) => {
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage()
    const bundle = await build({
        stdin: {
            resolveDir: 'ui',
            loader: 'tsx',
            contents: `
                import { createRoot } from 'react-dom/client'
                import { DatabaseNotifications, Notifications } from './react/index'
                createRoot(document.getElementById('root')).render(<Notifications>
                    <DatabaseNotifications scope="recipient" methodsUrl="/dashboard" unreadCount={1} />
                </Notifications>)
            `,
        },
        bundle: true,
        write: false,
        jsx: 'automatic',
    })
    const calls = []
    let read = false
    let removed = false
    let orders = 0
    await page.route('http://filament.test/orders/5', (route) => {
        orders++
        return route.fulfill({
            contentType: 'text/html',
            body: '<!doctype html><html lang="en"><title>Order</title></html>',
        })
    })
    await page.route('http://filament.test/dashboard', async (route) => {
        if (route.request().method() === 'GET')
            return route.fulfill({
                contentType: 'text/html',
                body: '<!doctype html><html lang="en"><title>Dashboard</title><main id="root"></main></html>',
            })
        const request = route.request().postDataJSON()
        if (request.method === 'filament:notificationAction') {
            calls.push(request.component)
            return route.fulfill({
                json:
                    request.component === 'refund'
                        ? {
                              result: null,
                              outcome: 'failure',
                              message: 'Refunds are closed for this order.',
                          }
                        : {
                              result: null,
                              feedback: {
                                  successNotificationTitle: 'Order unshipped',
                              },
                          },
            })
        }
        calls.push(request.method)
        if (request.method === 'markNotificationAsRead') read = true
        if (request.method === 'removeNotification') removed = true
        return route.fulfill({
            json: {
                result: {
                    items: removed
                        ? []
                        : [
                              {
                                  id: 'stored',
                                  read,
                                  createdAt: '2026-12-22T09:00:00Z',
                                  content: {
                                      title: 'Order shipped',
                                      actions: [
                                          {
                                              name: 'view',
                                              label: 'View order',
                                              trigger: 'link',
                                              size: 'sm',
                                              url: '/orders/5',
                                              markAsRead: true,
                                          },
                                          {
                                              name: 'unship',
                                              label: 'Unship',
                                              trigger: 'link',
                                              size: 'sm',
                                              page: {
                                                  url: '/dashboard',
                                                  action: 'unship',
                                              },
                                              close: true,
                                          },
                                          {
                                              name: 'refund',
                                              label: 'Refund',
                                              trigger: 'link',
                                              size: 'sm',
                                              page: {
                                                  url: '/dashboard',
                                                  action: 'refund',
                                              },
                                              close: true,
                                          },
                                      ],
                                  },
                              },
                          ],
                    hasMore: false,
                    unreadCount: read || removed ? 0 : 1,
                },
            },
        })
    })
    await page.goto('http://filament.test/dashboard')
    await addTheme(page)
    await page.addScriptTag({ content: bundle.outputFiles[0].text })
    const bell = page.getByRole('button', { name: /^Notifications/ })
    await bell.click()
    const dialog = page.getByRole('dialog', { name: 'Notifications' })
    await expect(dialog.getByText('Order shipped')).toBeVisible()
    await assertAccessible(page)

    await dialog.getByRole('button', { name: 'Refund' }).click()
    await expect(
        page.getByRole('listitem', {
            name: 'Refunds are closed for this order.',
        }),
    ).toBeVisible()
    await expect(dialog.getByText('Order shipped')).toBeVisible()
    assert.deepEqual(calls, ['getNotifications', 'refund'])

    await dialog.getByRole('button', { name: 'Unship' }).click()
    await expect(dialog.getByText('No notifications')).toBeVisible()
    await expect(
        page.getByRole('listitem', { name: 'Order unshipped' }),
    ).toBeVisible()
    assert.deepEqual(calls, [
        'getNotifications',
        'refund',
        'unship',
        'removeNotification',
    ])

    removed = false
    await page.keyboard.press('Escape')
    await bell.click()
    await dialog.getByRole('link', { name: 'View order' }).click()
    await expect.poll(() => orders).toBe(1)
    assert.deepEqual(calls.slice(-2), [
        'getNotifications',
        'markNotificationAsRead',
    ])
    assert.equal(read, true)
})
