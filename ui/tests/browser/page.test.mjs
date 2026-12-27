import { build } from 'esbuild'
import { once } from 'node:events'
import { createServer } from 'node:http'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

import { addTheme } from './fixtures/accessibility.mjs'

async function renderPage(
    context,
    schema,
    notifications,
    notificationScope,
    errorNotifications,
) {
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage()
    const bundle = await build({
        stdin: {
            resolveDir: 'ui',
            contents: `
                import { createInertiaApp, router } from '@inertiajs/react'
                import { createPageResolver } from './react/pages'
                import { sendNotification, closeNotification, Schema } from './react/index'
                import { createElement } from 'react'

                Object.assign(window, { sendNotification, closeNotification })
                window.visit = (url, preserveState = true) => router.visit(url, { preserveState })
                window.reloadPage = () => router.reload({ only: ['page'] })
                if (window.initialMessage) sendNotification(window.initialMessage)
                const App = () => [1, 2].map(key => createElement(Schema, { key, methodsUrl: '/methods', schema: [] }))
                void createInertiaApp({ resolve: createPageResolver(async () => App), progress: false })
            `,
        },
        plugins: [
            {
                name: 'components',
                setup(build) {
                    build.onResolve(
                        { filter: /^virtual:filament\/components$/ },
                        () => ({ path: 'components', namespace: 'virtual' }),
                    )
                    build.onLoad(
                        { filter: /.*/, namespace: 'virtual' },
                        () => ({ contents: 'export const components = {}' }),
                    )
                },
            },
        ],
        bundle: true,
        write: false,
        jsx: 'automatic',
    })
    let visit = 0
    const server = createServer((request, response) => {
        if (request.method === 'POST')
            return response
                .writeHead(200, { 'Content-Type': 'application/json' })
                .end('{"result":null}')
        if (request.url === '/admin')
            return response.writeHead(302, { Location: '/edit?id=2' }).end()
        const { pathname, search: url } = new URL(
            request.url,
            'http://localhost',
        )
        if (pathname !== '/edit') return response.writeHead(404).end()
        const name = url === '?id=1' ? 'Ada' : 'Grace'
        const data = {
            component: url === '?app' ? 'App' : 'filament/Page',
            url: `/edit${url}`,
            version: null,
            flash:
                visit === 0 && notifications
                    ? { filamentNotifications: notifications }
                    : url === '?staff' && request.headers['x-inertia']
                      ? {
                            filamentNotifications: [
                                { id: 'server', title: 'From controller' },
                            ],
                        }
                      : {},
            props: {
                errors: {},
                panel: {
                    id: url === '?staff' ? 'staff' : 'admin',
                    path: '/',
                    brandName: 'Admin',
                    navigation: [],
                    databaseNotifications: notificationScope?.(url),
                    notifications: notifications
                        ? {
                              duration: 350,
                              alignment: 'start',
                              verticalAlignment: 'end',
                          }
                        : undefined,
                },
                page: {
                    title: name,
                    simple: url === '?id=3',
                    heading: `${name} ${++visit}`,
                    methodsUrl: `/methods${url}`,
                    errorNotifications,
                    schema: schema ?? [
                        {
                            type: 'form',
                            key: 'profile',
                            props: {
                                state: { name },
                                submitActionLabel: 'Save',
                            },
                            schema: [
                                {
                                    type: 'text-input',
                                    key: 'profile.name',
                                    props: {
                                        name: 'name',
                                        label: 'Name',
                                        type: 'text',
                                    },
                                },
                            ],
                        },
                    ],
                },
            },
        }
        if (request.headers['x-inertia'])
            return response
                .writeHead(200, {
                    'X-Inertia': 'true',
                    'Content-Type': 'application/json',
                })
                .end(JSON.stringify(data))
        response
            .writeHead(200, { 'Content-Type': 'text/html' })
            .end(
                `<script data-page="app" type="application/json">${JSON.stringify(data)}</script><div id="app"></div>`,
            )
    })
    server.listen(0, '127.0.0.1')
    await once(server, 'listening')
    context.after(() => {
        server.close()
        server.closeAllConnections()
    })
    await page.goto(`http://127.0.0.1:${server.address().port}/edit?id=1`)
    await page.addScriptTag({ content: bundle.outputFiles[0].text })
    return { page, bundle }
}

test('Inertia Back rechecks collaboration access before showing cached previews and counts', async (context) => {
    const { page } = await renderPage(context, [
        {
            type: 'collaboration-center',
            key: 'collaborationCenter',
            props: {
                counts: { joined: 1, following: 0, unread: 0, mentions: 0 },
                items: [
                    {
                        title: 'Projects',
                        preview: 'Private update',
                        url: '/projects/7',
                        read: true,
                        occurredAt: '2026-04-22T10:00:00Z',
                    },
                ],
            },
        },
    ])
    await expect(page.getByText('Private update')).toBeVisible()
    await page.evaluate(() => window.visit('/edit?id=2'))
    await expect(page.getByRole('heading')).toHaveText('Grace 2')
    const pending = Promise.withResolvers()
    await page.route('**/methods?id=1', (route) => pending.resolve(route))
    await page.goBack()
    await expect(page.getByRole('heading')).toHaveText('Ada 1')
    await expect(page.getByRole('status')).toContainText('Loading discussions')
    await expect(page.getByText('Private update')).toHaveCount(0)
    await expect(page.getByRole('tablist')).not.toContainText('1')
    await (await pending.promise).fulfill({ status: 403 })
    await expect(page.getByRole('tablist')).toHaveCount(0)
})

test('a theme change carries flash and open popups alongside early destination messages', async (context) => {
    const { page, bundle } = await renderPage(context)
    await expect(page.getByRole('heading')).toHaveText('Ada 1')
    await page.evaluate(() => {
        window.sendNotification({
            id: 'local',
            title: 'Before navigation',
            persistent: true,
        })
        window.visit('/edit?staff')
    })
    await page.waitForURL('**/edit?staff', { timeout: 5000 })
    await page.evaluate(() => {
        window.initialMessage = { title: 'Early' }
    })
    await page.addScriptTag({ content: bundle.outputFiles[0].text })
    for (const name of ['From controller', 'Before navigation', 'Early']) {
        await expect(page.getByRole('listitem', { name })).toBeVisible()
    }
})

test('sibling embedded schemas show one popup per send', async (context) => {
    const { page, bundle } = await renderPage(context)
    await page.goto(new URL('/edit?app', page.url()).href)
    await page.addScriptTag({ content: bundle.outputFiles[0].text })
    await page.evaluate(() => window.sendNotification({ title: 'One popup' }))
    await expect(page.getByRole('listitem', { name: 'One popup' })).toHaveCount(
        1,
    )
})

test('Back does not replay the initial flash from a cached document', async (context) => {
    const { page, bundle } = await renderPage(context, undefined, [
        { id: 'cached', title: 'Saved', persistent: true },
    ])
    const dismiss = page.getByRole('button', { name: 'Dismiss notification' })
    await dismiss.click()
    const html = await page.locator('script[data-page]').textContent()
    await page.goto(new URL('/edit?app', page.url()).href)
    await page.route('**/edit?id=1', (route) =>
        route.fulfill({
            contentType: 'text/html',
            body: `<script data-page="app" type="application/json">${html}</script><div id="app"></div>`,
        }),
    )
    await page.goBack()
    await page.addScriptTag({ content: bundle.outputFiles[0].text })
    await expect(page.getByRole('heading')).toHaveText('Ada 1')
    await page.evaluate(() => window.sendNotification({ title: 'Current' }))
    await expect(page.getByRole('listitem', { name: 'Current' })).toBeVisible()
    await expect(page.getByRole('listitem', { name: 'Saved' })).toHaveCount(0)
})

test('persistent panel pop-ups stay with their recipient and tenant', async (context) => {
    const { page } = await renderPage(
        context,
        [],
        [{ title: 'Private import', persistent: true }],
        (url) => ({
            scope: url === '?id=2' ? 'south' : 'north',
            unreadCount: 0,
        }),
    )
    const message = page.getByRole('listitem', { name: 'Private import' })
    await expect(message).toBeVisible()
    await page.evaluate(() => window.visit('/edit?id=4', false))
    await expect(page.getByRole('heading')).toHaveText('Grace 2')
    await expect(message).toBeVisible()
    await page.evaluate(() => window.visit('/edit?id=2'))
    await expect(page.getByRole('heading')).toHaveText('Grace 3')
    await expect(message).toHaveCount(0)
})

test('success feedback survives a chain of redirects to a new document', async (context) => {
    const { page, bundle } = await renderPage(context, [
        {
            type: 'button',
            key: 'publish',
            props: {
                label: 'Publish',
                action: { method: 'action', writing: true },
                successNotificationTitle: 'Post published',
                successRedirectUrl: '/admin',
            },
        },
    ])
    await page.getByRole('button', { name: 'Publish' }).click()
    await page.waitForURL('**/edit?id=2', { timeout: 5000 })
    await page.addScriptTag({ content: bundle.outputFiles[0].text })
    await expect(page.getByRole('heading')).toHaveText('Grace 2')
    await expect(
        page
            .getByText('Post published', { exact: true })
            .filter({ visible: true }),
    ).toHaveCount(1)
    const id = await page.evaluate(() =>
        window.sendNotification({ title: 'Another message' }),
    )
    await expect(
        page.getByRole('listitem', { name: 'Another message' }),
    ).toBeVisible()
    await page.evaluate((id) => window.closeNotification(id), id)
    await expect(
        page.getByRole('listitem', { name: 'Another message' }),
    ).toHaveCount(0)
    await expect(
        page.getByRole('listitem', { name: 'Post published' }),
    ).toBeVisible()
})

test('method messages and page flash stay dismissed on a partial reload', async (context) => {
    const { page } = await renderPage(
        context,
        [
            {
                type: 'button',
                key: 'send',
                props: {
                    label: 'Send',
                    action: { method: 'action', writing: true },
                },
            },
        ],
        [{ id: 'first', title: 'First', persistent: true }],
    )
    await page.route('**/methods?id=1', (route) =>
        route.fulfill({
            json: {
                result: true,
                notifications: [
                    {
                        id: 'second',
                        title: 'Second',
                        persistent: true,
                        status: 'danger',
                    },
                ],
            },
        }),
    )
    await page.getByRole('button', { name: 'Send' }).click()
    const region = page.getByRole('region', { name: 'Notifications' })
    await expect(region.getByRole('listitem')).toHaveCount(2)
    await expect(page.locator('[aria-live="assertive"]')).toContainText(
        'Second',
    )
    const dismiss = region.getByRole('button', { name: 'Dismiss notification' })
    await dismiss.first().click()
    await dismiss.click()
    await page.evaluate(() => window.reloadPage())
    await expect(page.getByRole('heading')).toHaveText('Ada 2')
    await expect(region).toBeHidden()
})

test('only open messages survive visits, and flash does not replay on Back', async (context) => {
    const { page } = await renderPage(context, undefined, [
        { id: 'progress', title: 'Importing', persistent: true },
        { id: 'saved', title: 'Saved', status: 'success' },
    ])
    await addTheme(page)
    const region = page.getByRole('region', { name: 'Notifications' })
    const message = region.getByRole('listitem', { name: 'Importing' })
    await expect(message).toBeVisible()
    await expect(region.getByText('Saved')).toHaveCount(0)
    const input = page.getByLabel('Name')
    await input.focus()
    await page.evaluate(() =>
        window.sendNotification({
            id: 'progress',
            title: 'Imported',
            persistent: true,
            status: 'info',
            body: {
                html: '<a href="/results">View results</a><a href="javascript:void(0)">Bad link</a><img src=x>',
                plain: 'View results Bad link',
            },
        }),
    )
    await expect(input).toBeFocused()
    await expect(region.getByRole('listitem')).toHaveCount(1)
    await expect(region.getByRole('link')).toHaveAttribute('href', '/results')
    await expect(region.locator('img')).toHaveCount(0)
    await expect(
        page.locator('[aria-live="polite"]').filter({ hasText: 'Imported' }),
    ).toHaveCount(1)
    await page.evaluate(() => window.visit('/edit?id=2'))
    await expect(page.getByRole('heading')).toHaveText('Grace 2')
    await expect(region.getByText('Imported')).toBeVisible()
    await page.keyboard.press('F6')
    await page.keyboard.press('Escape')
    await expect(region).toBeHidden()
    await page.goBack()
    await expect(page.getByRole('heading')).toHaveText('Ada 1')
    await expect(region).toBeHidden()
    const id = await page.evaluate(() =>
        window.sendNotification({ title: 'Temporary', persistent: true }),
    )
    await expect(region.getByText('Temporary')).toBeVisible()
    await page.evaluate((id) => window.closeNotification(id), id)
    await expect(region).toBeHidden()
    await page.setViewportSize({ width: 390, height: 640 })
    await expect(page.locator('.fi-no-notifications')).toHaveCSS(
        'pointer-events',
        'none',
    )
})

test('preserved visits keep drafts only for the same methods URL', async (context) => {
    const { page } = await renderPage(context)
    const input = page.getByRole('textbox', { name: 'Name' })
    await input.fill('Draft', { timeout: 5000 })
    await page.evaluate(() => window.visit('/edit?id=1'))
    await expect(page.getByRole('heading')).toHaveText('Ada 2')
    await expect(input).toHaveValue('Draft')
    await page.evaluate(() => window.visit('/edit?id=2'))
    await expect(page.getByRole('heading')).toHaveText('Grace 3')
    await expect(input).toHaveValue('Grace')
    const submitted = page.waitForRequest('**/methods?id=2')
    await page.getByRole('button', { name: 'Save' }).click()
    expect((await submitted).postDataJSON().state).toEqual({ name: 'Grace' })

    await page.evaluate(() => window.visit('/edit?id=3'))
    await expect(page.locator('.fi-simple-main')).toBeVisible()
    await expect(page.getByRole('navigation')).toHaveCount(0)
    await expect(page.getByRole('heading')).toHaveCount(0)
    await input.fill('Asha')
    const saved = page.waitForRequest('**/methods?id=3')
    await page.getByRole('button', { name: 'Save' }).click()
    expect((await saved).postDataJSON().state).toEqual({ name: 'Asha' })
})

test("failed visits and table loads show the page's error notifications", async (context) => {
    const { page } = await renderPage(
        context,
        [
            {
                type: 'table',
                key: 'projects',
                props: {
                    columns: [{ name: 'name', label: 'Name', sortable: true }],
                    records: [
                        {
                            key: '1',
                            cells: [
                                {
                                    type: 'text-column',
                                    props: { state: 'Oak' },
                                },
                            ],
                        },
                    ],
                    filters: [],
                    page: 1,
                    perPage: 5,
                    paginationPageOptions: [5],
                    sort: null,
                    direction: 'asc',
                    total: 1,
                },
            },
        ],
        undefined,
        undefined,
        {
            404: { title: 'Page not found', body: 'Check the address.' },
            403: { hidden: true },
            503: { disabled: true },
            '': { title: 'Error while loading page' },
        },
    )
    const popups = page
        .getByRole('region', { name: 'Notifications' })
        .getByRole('listitem')
    const errorPage = page.locator('iframe')
    for (const [path, status] of [
        ['/forbidden', 403],
        ['/broken', 500],
        ['/down', 503],
    ])
        await page.route(`**${path}`, (route) =>
            route.fulfill({ status, body: `<h1>${status}</h1>` }),
        )
    await page.route('**/offline', (route) => route.abort())

    const expectOnly = async (text) => {
        await expect(popups).toHaveText(text)
        for (const button of await page
            .getByRole('button', { name: 'Dismiss notification' })
            .all())
            await button.click()
        await expect(popups).toHaveCount(0)
    }

    // The test server answers `/missing` with a 404.
    await page.evaluate(() => window.visit('/missing'))
    await expectOnly(['Page not foundCheck the address.'])
    await page.evaluate(() => window.visit('/forbidden'))
    await page.evaluate(() => window.visit('/broken'))
    await expectOnly(['Error while loading page'])
    await page.evaluate(() => window.visit('/offline'))
    await expectOnly(['Error while loading page'])

    // A table keeps its own text unless the page has one for the status.
    for (const [status, text] of [
        [404, 'Page not foundCheck the address.'],
        [500, 'Could not load records. Try again.'],
    ]) {
        await page.route('**/methods**', (route) => route.fulfill({ status }))
        await page.getByRole('button', { name: 'Name' }).click()
        await expectOnly([text])
    }

    await expect(errorPage).toHaveCount(0)
    await page.evaluate(() => window.visit('/down'))
    await expect(errorPage).toBeVisible()
    await expect(popups).toHaveCount(0)
})
