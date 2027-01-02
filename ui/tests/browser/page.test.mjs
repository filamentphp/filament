import { build } from 'esbuild'
import { once } from 'node:events'
import { createServer } from 'node:http'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

import { addTheme, assertAccessible } from './fixtures/accessibility.mjs'
import {
    modalButton,
    repeater,
    surfaceContent,
    surfaceField,
} from './fixtures/repeater.mjs'

async function renderPage(
    context,
    schema,
    notifications,
    notificationScope,
    errorNotifications,
    panelProps,
    pageProps,
    encryptHistory = false,
    assets,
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
                window.visit = (url, preserveState = true, replace = false) => router.visit(url, { preserveState, replace })
                window.reloadPage = () => router.reload({ only: ['page'] })
                window.syncUrl = (url) => new Promise(resolve => router.replace({
                    url, preserveState: true, preserveScroll: true, onFinish: () => resolve(),
                }))
                window.filter = (url) => router.visit(url, { only: ['page'], preserveState: true })
                window.prefetchFilter = (url) => new Promise(resolve => router.prefetch(url, {
                    only: ['page'], preserveState: true, onPrefetched: () => resolve(),
                }))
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
        const sent = request.headers['x-inertia-version']
        if (request.method === 'POST' && assets) assets.calls.push(sent)
        if (request.method === 'POST' && sent && sent !== assets?.version)
            return response
                .writeHead(409, {
                    'X-Inertia-Location': request.url,
                    'X-Inertia-Version': assets.version,
                })
                .end()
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
        const name = url.startsWith('?id=1') ? 'Ada' : 'Grace'
        const data = {
            component: url === '?app' ? 'App' : 'filament/Page',
            url: `/edit${url}`,
            version: assets?.page ?? assets?.version ?? null,
            encryptHistory,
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
                errors: url === '?id=3' ? { name: 'Required' } : {},
                localization:
                    url === '?ar' || url === '?id=3'
                        ? {
                              locale: 'ar_EG',
                              direction: 'rtl',
                              translations: {
                                  'filament-infolists::components.entries.icon.false':
                                      'لا',
                                  'filament-infolists::components.entries.icon.true':
                                      'مؤكد',
                                  'filament-panels::layout.skip_to_content.label':
                                      'تخط إلى المحتوى',
                              },
                          }
                        : { locale: 'en', direction: 'ltr', translations: {} },
                panel: {
                    id: url === '?staff' ? 'staff' : 'admin',
                    path: '/',
                    brandName: 'Admin',
                    navigation: [],
                    ...panelProps?.(url),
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
                    title: url === '?id=3' ? 'الملف الشخصي' : name,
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
                    ...pageProps?.(url),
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
            .writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' })
            .end(
                `<!doctype html><html lang="en"><body><script data-page="app" type="application/json">${JSON.stringify(data)}</script><div id="app"></div></body></html>`,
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

async function renderNavigation(context) {
    const result = await renderPage(
        context,
        undefined,
        undefined,
        undefined,
        undefined,
        (url) => ({
            sidebarCollapsibleOnDesktop: url !== '?staff',
            sidebarFullyCollapsibleOnDesktop:
                url === '?staff' || url === '?both',
            topNavigation: url.startsWith('?top'),
            tenantMenu: {
                current: { name: 'North' },
                tenants: [{ name: 'South', url: '/south' }],
                searchable: false,
                before: [],
                groups: [],
            },
            userMenu: {
                name: 'Ada',
                before: [
                    {
                        type: 'button',
                        key: 'profile',
                        props: { label: 'Profile', url: '/profile' },
                    },
                ],
                groups: [],
            },
            navigation: [
                {
                    items: [
                        {
                            label: 'Dashboard',
                            url: '/edit?id=1',
                            active: url === '?id=1',
                        },
                        { label: 'Help', url: '/edit?id=3', active: false },
                    ],
                },
                {
                    label: 'Settings',
                    icon: 'heroicon-o-cog',
                    collapsed: true,
                    items: [
                        {
                            label: 'Billing',
                            url: '/edit?billing',
                            active: url === '?billing' || url === '?top',
                        },
                    ],
                },
                {
                    key: 'sales',
                    label: url === '?groups' ? 'Settings' : 'Sales',
                    collapsible: url === '?groups',
                    items: [
                        {
                            label: 'Orders',
                            icon: 'missing-icon',
                            url: '/edit?orders',
                            active: url === '?orders',
                        },
                    ],
                },
            ],
        }),
    )
    const { page, bundle } = result
    await addTheme(page)
    return {
        page,
        button: (name) => page.getByRole('button', { name }),
        current: page.locator('[aria-current="page"]'),
        load: async (url) => {
            await page.goto(new URL(url, page.url()).href)
            await page.addScriptTag({ content: bundle.outputFiles[0].text })
            await addTheme(page)
        },
    }
}

test('sidebar groups remember independent choices even with matching labels', async (context) => {
    const { page, button, current, load } = await renderNavigation(context)
    await page.keyboard.press('Tab')
    await expect(
        page.getByRole('link', { name: 'Skip to content' }),
    ).toBeFocused()
    await page.keyboard.press('Enter')
    await expect(page.getByRole('main')).toBeFocused()
    await expect(current).toHaveAccessibleName('Dashboard')
    await expect(button('Sales')).toHaveCount(0)
    await expect(button('Settings')).toHaveAttribute('aria-expanded', 'false')
    await button('Settings').press('Space')
    await expect(page.getByRole('link', { name: 'Billing' })).toBeVisible()
    await load('?groups')
    await button('Settings').last().press('Enter')
    await load('?groups')
    await expect(page.getByRole('link', { name: 'Orders' })).toBeHidden()
    await expect(page.getByRole('link', { name: 'Billing' })).toBeVisible()
    await load('?id=1')
    await expect(button('Settings')).toHaveAttribute('aria-expanded', 'true')
    await expect(page.getByRole('link', { name: 'Orders' })).toBeVisible()
})

test('the sidebar rail keeps links and labelled group menus accessible by keyboard', async (context) => {
    const { page, button, current } = await renderNavigation(context)
    await button('Collapse sidebar').press('Enter')
    await button('North').press('Enter')
    await expect(page.getByRole('menuitem', { name: 'South' })).toBeVisible()
    await page.keyboard.press('Escape')
    await button('User menu').press('Enter')
    await expect(page.getByRole('menuitem', { name: 'Profile' })).toBeFocused()
    await page.keyboard.press('Escape')
    await expect(current).toHaveAccessibleName('Dashboard')
    await expect(current.locator('[data-initials]')).toHaveAttribute(
        'data-initials',
        'D',
    )
    await expect(
        page.getByRole('link', { name: 'Orders' }).locator('[data-initials]'),
    ).toHaveAttribute('data-initials', 'O')
    await button('Settings').press('ArrowDown')
    await expect(page.getByRole('group', { name: 'Settings' })).toBeVisible()
    await expect(page.getByRole('menuitem', { name: 'Billing' })).toBeFocused()
    await page.keyboard.press('Enter')
    await expect(page).toHaveURL(/\?billing$/)
    await expect(page.getByRole('main')).toBeFocused()
    await button('Expand sidebar').click()
    await expect(current).toHaveText('Billing')
    await expect(button('Settings')).toHaveCount(0)
})

test('sidebar collapse is per panel, preferring icons to full collapse and respecting top navigation', async (context) => {
    const { page, button, current, load } = await renderNavigation(context)
    await button('Collapse sidebar').click()
    await load('?staff')
    await button('Collapse sidebar').click()
    await load('?staff')
    await expect(page.getByRole('complementary')).toHaveCount(0)
    await button('Expand sidebar').click()
    await load('?both')
    await expect(button('Expand sidebar')).toBeVisible()
    await expect(
        page
            .getByRole('link', { name: 'Dashboard' })
            .locator('[data-initials]'),
    ).toHaveAttribute('data-initials', 'D')
    await page.evaluate(() => window.visit('/edit?top'))
    await expect(page.getByRole('complementary')).toHaveCount(0)
    await expect(button('North')).toBeVisible()
    await button('User menu').press('Enter')
    await expect(page.getByRole('menuitem', { name: 'Profile' })).toBeFocused()
    await page.keyboard.press('Escape')
    await button('Settings').press('Enter')
    await expect(current).toHaveText('Billing')
    await page.evaluate(() => window.visit('/edit?top-next', true, true))
    await expect(page).toHaveURL(/\?top-next$/)
    await expect(page.getByRole('menu')).toBeHidden()
})

test('a long desktop sidebar keeps the current link in view after a visit', async (context) => {
    const { page } = await renderPage(
        context,
        [],
        undefined,
        undefined,
        undefined,
        (url) => ({
            navigation: [
                {
                    items: Array.from({ length: 25 }, (_, index) => ({
                        label: `Page ${index + 1}`,
                        url: `/edit?id=${index + 1}`,
                        active: url === `?id=${index + 1}`,
                    })),
                },
            ],
        }),
    )
    await addTheme(page)
    const last = page.getByRole('link', { name: 'Page 25' })
    await last.click()
    await expect(last).toHaveAttribute('aria-current', 'page')
    await expect(last).toBeInViewport({ ratio: 1 })
    await expect(
        page.getByRole('navigation', { name: 'Topbar' }),
    ).toBeInViewport({ ratio: 1 })
})

test('mobile navigation traps focus, restores it on dismissal and closes after a visit', async (context) => {
    const { page } = await renderNavigation(context)
    await page.setViewportSize({ width: 390, height: 240 })
    const trigger = page.getByRole('button', { name: 'Open navigation' })
    const dialog = page.getByRole('dialog', { name: 'Admin' })
    await trigger.press('Enter')
    await expect(dialog.getByRole('link', { name: 'Dashboard' })).toBeFocused()
    await page.keyboard.press('Shift+Tab')
    const close = dialog.getByRole('button', { name: 'Close navigation' })
    await expect(close).toBeFocused()
    await page.keyboard.press('Shift+Tab')
    const orders = dialog.getByRole('link', { name: 'Orders' })
    await expect(orders).toBeFocused()
    await expect(orders).toBeInViewport({ ratio: 1 })
    await page.evaluate(() => window.filter('/edit?id=1&filter=new'))
    await expect(page).toHaveURL(/filter=new$/)
    await expect(orders).toBeFocused()
    await page.keyboard.press('Tab')
    await expect(close).toBeFocused()
    await expect(close).toBeInViewport({ ratio: 1 })
    await page.keyboard.press('Escape')
    await expect(trigger).toBeFocused()
    await page.setViewportSize({ width: 390, height: 760 })
    await trigger.click()
    await page.mouse.click(370, 360)
    await expect(dialog).toBeHidden()
    await expect(trigger).toBeFocused()
    await trigger.click()
    await orders.press('Enter')
    await expect(page).toHaveURL(/\?orders$/)
    await expect(dialog).toBeHidden()
    await expect(page.getByRole('main')).toBeFocused()
    await trigger.click()
    await expect(dialog.locator('[aria-current="page"]')).toHaveText('Orders')
    await page.evaluate(() => window.visit('/edit?top', true, true))
    await expect(page).toHaveURL(/\?top$/)
    await expect(dialog).toBeHidden()
    await expect(page.getByRole('main')).toBeFocused()
    await trigger.click()
    await expect(dialog.locator('[aria-current="page"]')).toHaveText('Billing')
    await page.setViewportSize({ width: 1280, height: 760 })
    await expect(page.getByRole('button', { name: 'Settings' })).toBeVisible()
    await expect(dialog).toBeHidden()
    await page.setViewportSize({ width: 390, height: 760 })
    await trigger.click()
    await dialog.getByRole('link', { name: 'Help' }).press('Enter')
    await expect(page).toHaveURL(/\?id=3$/)
    await expect(page.getByRole('main')).toBeFocused()
})

test('a preserved visit and Back update the panel language, direction and browser labels together', async (context) => {
    const { page } = await renderPage(context, [
        {
            type: 'icon-entry',
            props: {
                label: 'Checks',
                items: [
                    { state: true, boolean: true },
                    { state: false, boolean: true },
                    { state: true, boolean: true, tooltip: 'Paid' },
                ],
            },
        },
    ])
    const root = page.locator('html')
    const icons = page.getByRole('group', { name: 'Checks' }).getByRole('img')
    await expect(page.getByText('Skip to content')).toBeAttached()
    await page.evaluate(() => window.visit('/edit?ar'))
    await expect(root).toHaveAttribute('lang', 'ar-EG')
    await expect(root).toHaveAttribute('dir', 'rtl')
    await expect(page.getByText('تخط إلى المحتوى')).toBeAttached()
    await expect(icons.nth(0)).toHaveAccessibleName('مؤكد')
    await expect(icons.nth(1)).toHaveAccessibleName('لا')
    await expect(icons.nth(2)).toHaveAccessibleName('Paid')
    await page.goBack()
    await expect(root).toHaveAttribute('lang', 'en')
    await expect(root).toHaveAttribute('dir', 'ltr')
    await expect(page.getByText('Skip to content')).toBeAttached()
    await expect(icons.nth(0)).toHaveAccessibleName('Yes')
    await expect(icons.nth(1)).toHaveAccessibleName('No')
})

for (const mode of ['standard', 'fallback', 'encrypted fallback']) {
    test(`tab history keeps drafts only within the same visit (${mode})`, async (context) => {
        const { page } = await renderPage(
            context,
            [
                {
                    type: 'form',
                    key: 'edit',
                    props: {
                        state: { name: 'Ada' },
                        submitActionLabel: 'Save',
                    },
                    schema: [
                        {
                            type: 'text-input',
                            key: 'edit.name',
                            props: {
                                name: 'name',
                                label: 'Name',
                                type: 'text',
                            },
                        },
                    ],
                },
                {
                    type: 'tabs',
                    props: {
                        label: 'Relations',
                        tabQueryStringKey: 'tab',
                        tabQueryStringHistory: true,
                        persistTab: true,
                        extraAttributes: { id: 'relations' },
                    },
                    schema: ['Tasks', 'Members'].map((label) => ({
                        type: 'tab',
                        key: label.toLowerCase(),
                        props: { label },
                        schema: [],
                    })),
                },
                {
                    type: 'tabs',
                    props: { label: 'Details', tabQueryStringKey: 'section' },
                    schema: ['Profile', 'Billing'].map((label) => ({
                        type: 'tab',
                        key: label.toLowerCase(),
                        props: { label },
                        schema: [],
                    })),
                },
            ],
            undefined,
            undefined,
            undefined,
            undefined,
            (url) =>
                url === '?id=4'
                    ? { schema: [] }
                    : { unsavedDataChangesAlert: url === '?id=1' },
            mode === 'encrypted fallback',
        )
        if (mode !== 'standard')
            await page.evaluate(() => {
                Object.defineProperty(window, 'navigation', {
                    value: undefined,
                })
                Object.defineProperty(crypto, 'randomUUID', {
                    value: undefined,
                })
            })
        const dialogs = answerDialogs(page)
        const draft = page.getByLabel('Name')
        const selected = page.getByRole('tab', { selected: true })
        await draft.fill('Draft')
        await page.getByRole('tab', { name: 'Members' }).click()
        await page.getByRole('tab', { name: 'Billing' }).click()
        await page.evaluate(() => {
            document.body.style.height = '3000px'
            window.scrollTo(0, 500)
        })
        await page.waitForFunction(
            () => history.state.documentScrollPosition?.top === 500,
        )
        await page.goBack()
        await expect(selected).toHaveText(['Tasks', 'Profile'])
        await expect(page).toHaveURL(/\/edit\?id=1$/)
        await page.evaluate(() => window.scrollTo(0, 250))
        await page.waitForFunction(
            () => history.state.documentScrollPosition?.top === 250,
        )
        await page.goForward()
        await expect(selected).toHaveText(['Members', 'Billing'])
        await expect(page).toHaveURL(
            /\/edit\?id=1&tab=members&section=billing$/,
        )
        await expect(draft).toHaveValue('Draft')
        expect(dialogs.messages).toEqual([])
        await page.getByRole('tab', { name: 'Tasks' }).click()
        await page.goBack()
        await expect(selected).toHaveText(['Members', 'Billing'])
        dialogs.accept = true
        await page.evaluate(() => window.visit('/edit?id=2'))
        await expect(
            page.getByRole('heading', { name: 'Grace 2' }),
        ).toBeVisible()
        expect(dialogs.messages).toEqual([unsavedChanges])
        await page.getByRole('tab', { name: 'Tasks' }).click()
        await page.goBack()
        await expect(selected).toHaveText(['Members', 'Profile'])
        await page.goBack()
        await expect(page.getByRole('heading', { name: 'Ada 1' })).toBeVisible()
        await draft.fill('Another draft')
        await page.goBack()
        await expect(selected).toHaveText(['Tasks', 'Profile'])
        await expect(draft).toHaveValue('Another draft')
        expect(dialogs.messages).toEqual([unsavedChanges])
        expect(
            await page.evaluate(() =>
                localStorage.getItem('filament:tabs:active:relations'),
            ),
        ).not.toBe('members')
        await page.goForward()
        await expect(selected).toHaveText(['Members', 'Billing'])
        await page.getByRole('tab', { name: 'Tasks' }).click()
        await page.evaluate(() => {
            localStorage.clear()
            window.visit('/edit?id=2', true, true)
        })
        await expect(
            page.getByRole('heading', { name: 'Grace 3' }),
        ).toBeVisible()
        await expect(selected).toHaveText(['Tasks', 'Profile'])
        await page.goBack()
        await expect(page.getByRole('heading', { name: 'Ada 1' })).toBeVisible()
        await page.evaluate(() => window.visit('/edit?id=4', true, true))
        await expect(
            page.getByRole('heading', { name: 'Grace 4' }),
        ).toBeVisible()
        await page.goBack()
        await expect(page.getByRole('heading', { name: 'Ada 1' })).toBeVisible()
        await page.goForward()
        await expect(
            page.getByRole('heading', { name: 'Grace 4' }),
        ).toBeVisible()
    })
}

test('panel visits announce the title and focus main, including simple pages and history', async (context) => {
    const { page, current } = await renderNavigation(context)
    const main = page.getByRole('main')
    const skip = page.getByRole('link', { name: 'Skip to content' })
    const live = page.locator('[aria-live="polite"]')
    await expect(current).toHaveText('Dashboard')
    await expect(main).not.toBeFocused()
    await expect(live.filter({ hasText: 'Ada' })).toHaveCount(0)

    await current.press('Enter')
    await expect(main).toBeFocused()
    await expect(live.filter({ hasText: 'Ada' })).toHaveCount(0)

    await page.getByRole('link', { name: 'Orders' }).press('Enter')
    await expect(main).toBeFocused()
    await expect(live.filter({ hasText: 'Grace' })).toHaveText('Grace')
    await expect(current).toHaveText('Orders')
    await expect(
        page.getByRole('navigation', { name: 'Sidebar navigation' }),
    ).toBeVisible()
    await assertAccessible(page)
    await page.keyboard.press('Tab')
    await expect(page.getByLabel('Name')).toBeFocused()

    await page.goBack()
    await expect(main).toBeFocused()
    await expect(live.filter({ hasText: 'Ada' })).toHaveText('Ada')
    await expect(current).toHaveText('Dashboard')
    await page.goForward()
    await expect(current).toHaveText('Orders')
    await expect(main).toBeFocused()
    await expect(live.filter({ hasText: 'Grace' })).toHaveText('Grace')
    await skip.press('Enter')
    await expect(main).toBeFocused()

    await page.evaluate(() => window.visit('/edit?id=3', false, true))
    await expect(live).toHaveText('الملف الشخصي')
    await expect(live).toHaveCSS('direction', 'rtl')
    await expect(page.getByRole('navigation')).toHaveCount(0)
    await expect(page.locator('a[href="#fi-main-content"]')).toHaveCount(0)
    await expect(current).toHaveCount(0)
    await expect(main).toBeFocused()
    await assertAccessible(page)
})

async function renderEditor(context) {
    const schema = [
        {
            type: 'text-input',
            key: 'edit.name',
            props: { name: 'name', label: 'Name', type: 'text' },
        },
    ]
    const { page } = await renderPage(context, [
        {
            type: 'form',
            key: 'edit',
            props: {
                state: { name: 'Ada' },
                editBaseline: 'original',
                refreshPage: true,
                submitActionLabel: 'Save changes',
            },
            schema,
        },
    ])
    return { page, schema }
}

test('saving an edit refreshes the heading without replacing the saved form', async (context) => {
    const { page, schema } = await renderEditor(context)
    await page.route('**/methods?id=1', (route) =>
        route.fulfill({
            json: {
                result: null,
                submitted: {
                    state: { name: 'Ada Lovelace' },
                    editBaseline: 'saved',
                    schema,
                },
                notifications: [{ title: 'Profile saved', persistent: true }],
            },
        }),
    )
    const input = page.getByLabel('Name')
    await input.fill('ada lovelace')
    await page.getByRole('button', { name: 'Save changes' }).click()
    await expect(page.getByRole('heading')).toHaveText('Ada 2')
    await expect(input).toHaveValue('Ada Lovelace')
    await expect(
        page.getByRole('listitem', { name: 'Profile saved' }),
    ).toHaveCount(1)

    const save = page.getByRole('button', { name: 'Save changes' })
    const slow = Promise.withResolvers()
    await page.route('**/edit?id=1', (route) => slow.resolve(route), {
        times: 1,
    })
    await save.click()
    const earlier = await slow.promise
    const response = await earlier.fetch()
    await save.click()
    await expect(page.getByRole('heading')).toHaveText('Ada 4')
    await earlier.fulfill({ response })
    await page.waitForLoadState('networkidle')
    await expect(page.getByRole('heading')).toHaveText('Ada 4')
})

test('typing before an edit redirect keeps the draft instead of leaving', async (context) => {
    const { page } = await renderEditor(context)
    const input = page.getByLabel('Name')
    const save = page.getByRole('button', { name: 'Save changes' })
    const pending = Promise.withResolvers()
    await page.route('**/methods?id=1', (route) => pending.resolve(route))
    await save.click()
    const route = await pending.promise
    await input.fill('Typed while saving')
    await route.fulfill({
        json: {
            result: null,
            actionSuccess: { redirectUrl: '/admin' },
            submitted: { state: {}, schema: [] },
        },
    })
    await expect(
        page.getByRole('alert').filter({ hasText: /saved.*reload/i }),
    ).toBeVisible()
    await expect(input).toHaveValue('Typed while saving')
    await expect(save).toBeDisabled()
    await expect(page).toHaveURL(/edit\?id=1$/)
})

test('the editor stops accepting changes while a redirect loads', async (context) => {
    const { page } = await renderEditor(context)
    await page.clock.install()
    await page.route('**/methods?id=1', (route) =>
        route.fulfill({
            json: {
                result: null,
                actionSuccess: { redirectUrl: '/admin' },
                submitted: { state: {}, schema: [] },
            },
        }),
    )
    const pending = Promise.withResolvers()
    await page.route('**/admin', (route) => pending.resolve(route))
    const input = page.getByLabel('Name')
    await input.fill('Updated')
    const box = await input.boundingBox()
    await page
        .getByRole('button', { name: 'Save changes' })
        .click({ noWaitAfter: true })
    const destination = await pending.promise
    await page.mouse.click(box.x + 10, box.y + box.height / 2)
    await page.keyboard.type('Too late')
    await destination.fulfill({ status: 204 })
    await expect(input).toHaveValue('Updated')
    await page.clock.fastForward(16000)
    await expect(
        page.getByRole('alert').filter({ hasText: /saved.*reload/i }),
    ).toBeVisible()
    await expect(input).not.toBeEditable()
    await expect(input).toBeEnabled()
})

test('same-page and partial visits leave focus and announcements alone', async (context) => {
    const { page } = await renderPage(context)
    const input = page.getByLabel('Name')
    await input.focus()
    await page.evaluate(() => window.visit('/edit?id=1'))
    await expect(page.getByRole('heading')).toHaveText('Ada 2')
    await expect(input).toBeFocused()
    await page.evaluate(() => window.reloadPage())
    await expect(page.getByRole('heading')).toHaveText('Ada 3')
    await expect(input).toBeFocused()

    await input.blur()
    await page.evaluate(() => window.syncUrl('/edit?id=1&cursor=2'))
    await expect(page).toHaveURL(/cursor=2$/)
    await expect(page.getByRole('main')).not.toBeFocused()

    const link = page.getByRole('link', { name: 'Admin' })
    await link.focus()
    await page.evaluate(() => window.filter('/edit?id=1&filter=new'))
    await expect(page.getByRole('heading')).toHaveText('Ada 4')
    await expect(link).toBeFocused()
    await page.evaluate(() => window.prefetchFilter('/edit?id=1&filter=old'))
    await page.evaluate(() => window.filter('/edit?id=1&filter=old'))
    await expect(page.getByRole('heading')).toHaveText('Ada 5')
    await expect(link).toBeFocused()
    await expect(
        page.locator('[aria-live="polite"]').filter({ hasText: 'Ada' }),
    ).toHaveCount(0)

    await page.evaluate(() => window.visit('/edit?id=2'))
    await expect(page.getByRole('heading')).toHaveText('Grace 6')
    await expect(page.getByRole('main')).toBeFocused()
})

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
    await expect(page.getByRole('main').getByRole('status')).toContainText(
        'Loading discussions',
    )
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

const unsavedChanges =
    'You have unsaved changes. Are you sure you want to leave this page?'

function preventsUnload(page) {
    return page.evaluate(() => {
        const event = new Event('beforeunload', { cancelable: true })
        window.dispatchEvent(event)
        return event.defaultPrevented
    })
}

function answerDialogs(page) {
    const dialogs = { messages: [], accept: false }
    page.on('dialog', (dialog) => {
        dialogs.messages.push(dialog.message())
        if (dialogs.accept) void dialog.accept()
        else void dialog.dismiss()
    })
    return dialogs
}

test('navigation asks once before discarding page edits, but partial and preserved visits keep them', async (context) => {
    const { page } = await renderPage(
        context,
        undefined,
        undefined,
        undefined,
        undefined,
        undefined,
        (url) => ({ unsavedDataChangesAlert: url === '?id=1' }),
    )
    const dialogs = answerDialogs(page)
    const heading = page.getByRole('heading')
    const input = page.getByRole('textbox', { name: 'Name' })
    await expect(input).toHaveValue('Ada')
    expect(await preventsUnload(page)).toBe(false)

    await input.fill('Draft')
    expect(await preventsUnload(page)).toBe(true)
    await page.evaluate(() => window.reloadPage())
    await expect(heading).toHaveText('Ada 2')
    await page.evaluate(() => window.prefetchFilter('/edit?id=2'))
    await page.evaluate(() => window.visit('/edit?id=1'))
    await expect(heading).toHaveText('Ada 4')
    expect(dialogs.messages).toEqual([])

    await page.evaluate(() => window.visit('/edit?id=2', false))
    await expect.poll(() => dialogs.messages.length).toBe(1)
    await expect(heading).toHaveText('Ada 4')
    await expect(input).toHaveValue('Draft')

    await input.fill('Ada')
    expect(await preventsUnload(page)).toBe(false)
    await input.fill('Another draft')
    dialogs.accept = true
    // Another listener cancels the visit the user agreed to.
    await page.evaluate(() => {
        document.addEventListener(
            'inertia:before',
            (event) => event.preventDefault(),
            { once: true },
        )
        window.visit('/edit?id=2', false)
    })
    await expect.poll(() => dialogs.messages.length).toBe(2)
    expect(await preventsUnload(page)).toBe(true)
    // A newer visit replaces the one the user agreed to.
    await page.evaluate(() => {
        window.visit('/edit?id=2', false)
        window.visit('/edit?id=2', false)
    })
    await expect(heading).toHaveText(/^Grace/)
    expect(dialogs.messages).toEqual([
        unsavedChanges,
        unsavedChanges,
        unsavedChanges,
    ])
    await input.fill('Not guarded')
    expect(await preventsUnload(page)).toBe(false)
})

test('Back and Forward ask before discarding page edits, and staying keeps the page and its URL', async (context) => {
    const { page } = await renderPage(
        context,
        undefined,
        undefined,
        undefined,
        undefined,
        undefined,
        () => ({ unsavedDataChangesAlert: true }),
    )
    const dialogs = answerDialogs(page)
    const heading = page.getByRole('heading')
    const input = page.getByRole('textbox', { name: 'Name' })
    await page.evaluate(() => window.visit('/edit?id=2', false))
    await expect(heading).toHaveText('Grace 2')
    await page.evaluate(() => window.syncUrl('/edit?id=2&tab=notes'))

    await input.fill('Draft')
    await page.evaluate(() => history.back())
    await expect.poll(() => dialogs.messages).toEqual([unsavedChanges])
    await expect(page).toHaveURL(/id=2&tab=notes$/)
    await expect(heading).toHaveText('Grace 2')
    await expect(input).toHaveValue('Draft')

    dialogs.accept = true
    await page.evaluate(() => history.back())
    await expect(heading).toHaveText('Ada 1')
    await expect(page).toHaveURL(/id=1$/)
    expect(dialogs.messages).toHaveLength(2)

    await input.fill('Another draft')
    dialogs.accept = false
    await page.evaluate(() => history.forward())
    await expect.poll(() => dialogs.messages).toHaveLength(3)
    await expect(page).toHaveURL(/id=1$/)
    await expect(input).toHaveValue('Another draft')

    // Staying keeps the entries ahead.
    dialogs.accept = true
    await page.evaluate(() => history.forward())
    await expect(page).toHaveURL(/id=2&tab=notes$/)
    expect(dialogs.messages).toHaveLength(4)

    // Inertia remounts the page when the user goes Back from an anchor.
    dialogs.accept = false
    await input.fill('Anchored draft')
    await page.evaluate(() => (location.hash = 'details'))
    await page.evaluate(() => history.back())
    await expect.poll(() => dialogs.messages).toHaveLength(5)
    await expect(page).toHaveURL(/#details$/)
    await expect(input).toHaveValue('Anchored draft')
})

test('a failed save stays unsaved, a successful one is saved, and typing while saving stays unsaved', async (context) => {
    const schema = [
        {
            type: 'text-input',
            key: 'edit.name',
            props: { name: 'name', label: 'Name', type: 'text' },
        },
    ]
    const { page } = await renderPage(
        context,
        [
            {
                type: 'form',
                key: 'edit',
                props: {
                    state: { name: 'Ada' },
                    editBaseline: 'original',
                    refreshPage: true,
                    submitActionLabel: 'Save changes',
                },
                schema,
            },
        ],
        undefined,
        undefined,
        undefined,
        undefined,
        () => ({ unsavedDataChangesAlert: true }),
    )
    const pending = []
    await page.route('**/methods?id=1', (route) => pending.push(route))
    const input = page.getByLabel('Name')
    const save = page.getByRole('button', { name: 'Save changes' })
    const saved = (name) => ({
        json: {
            result: null,
            submitted: { state: { name }, editBaseline: name, schema },
        },
    })

    await input.fill('')
    await save.click()
    await expect.poll(() => pending.length).toBe(1)
    await pending[0].fulfill({
        json: { result: null, errors: { name: 'Enter a name.' } },
    })
    await expect(page.locator('[data-slot="field-error"]')).toHaveText(
        'Enter a name.',
    )
    expect(await preventsUnload(page)).toBe(true)

    await input.fill('Ada Lovelace')
    await save.click()
    await expect.poll(() => pending.length).toBe(2)
    await pending[1].fulfill(saved('Ada Lovelace'))
    await expect(page.getByRole('heading')).toHaveText('Ada 2')
    expect(await preventsUnload(page)).toBe(false)

    await input.fill('Ada King')
    await save.click()
    await expect.poll(() => pending.length).toBe(3)
    await input.fill('Typed while saving')
    await pending[2].fulfill(saved('Ada King'))
    await expect(
        page.getByRole('heading', { name: /more changes while/ }),
    ).toBeVisible()
    await expect(input).toHaveValue('Typed while saving')
    expect(await preventsUnload(page)).toBe(true)
})

test('leaving after a successful save does not warn', async (context) => {
    const { page } = await renderPage(
        context,
        [
            {
                type: 'form',
                key: 'create',
                props: {
                    state: { name: '' },
                    requiresRequestId: true,
                    submitActionLabel: 'Create',
                },
                schema: [
                    {
                        type: 'text-input',
                        key: 'create.name',
                        props: { name: 'name', label: 'Name', type: 'text' },
                    },
                ],
            },
        ],
        undefined,
        undefined,
        undefined,
        undefined,
        () => ({ unsavedDataChangesAlert: true }),
    )
    await page.route('**/methods?id=1', (route) =>
        route.fulfill({
            json: {
                result: null,
                actionSuccess: { redirectUrl: '/admin' },
                submitted: { state: { name: '' }, schema: [] },
            },
        }),
    )
    await page.evaluate(() =>
        window.addEventListener('beforeunload', (event) =>
            sessionStorage.setItem('warned', String(event.defaultPrevented)),
        ),
    )
    await page.getByLabel('Name').fill('Atlas')
    await page.getByRole('button', { name: 'Create' }).click()
    await page.waitForURL(/edit\?id=2$/)
    expect(await page.evaluate(() => sessionStorage.getItem('warned'))).toBe(
        'false',
    )
})

test('open dialogs follow the panel unless they choose, and share one prompt with the page', async (context) => {
    const editor = (key, label, unsavedChangesAlert) => {
        const button = modalButton(key, { label })
        button.surfaces.modal.content = surfaceContent({ name: 'Alex' }, [
            surfaceField(),
        ])
        if (unsavedChangesAlert === undefined)
            delete button.surfaces.modal.unsavedChangesAlert
        else button.surfaces.modal.unsavedChangesAlert = unsavedChangesAlert
        return button
    }
    const { page } = await renderPage(
        context,
        [
            {
                type: 'form',
                key: 'profile',
                props: { state: { name: 'Ada' }, submitActionLabel: 'Save' },
                schema: [
                    {
                        type: 'text-input',
                        key: 'profile.name',
                        props: { name: 'name', label: 'Name', type: 'text' },
                    },
                ],
            },
            editor('inherits', 'Inherits'),
            editor('opts-out', 'Opts out', false),
        ],
        undefined,
        undefined,
        undefined,
        (url) => ({ unsavedChangesAlerts: url === '?id=1' }),
        () => ({ unsavedDataChangesAlert: true }),
    )
    const dialogs = answerDialogs(page)
    const dialog = page.getByRole('dialog')
    const member = dialog.getByRole('textbox', { name: 'Member name' })

    await page.getByRole('button', { name: 'Opts out' }).click()
    await member.fill('Not guarded')
    expect(await preventsUnload(page)).toBe(false)
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await expect(dialog).toHaveCount(0)

    await page.getByRole('button', { name: 'Inherits' }).click()
    expect(await preventsUnload(page)).toBe(false)
    await member.fill('Sam')
    expect(await preventsUnload(page)).toBe(true)
    // Only `unsavedChangesAlert(true)` asks before closing the dialog.
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await expect(dialog).toHaveCount(0)
    expect(await preventsUnload(page)).toBe(false)

    await page.getByRole('textbox', { name: 'Name' }).fill('Grace')
    await page.getByRole('button', { name: 'Inherits' }).click()
    await member.fill('Sam')
    await page.evaluate(() => window.visit('/edit?id=2', false))
    await expect.poll(() => dialogs.messages).toEqual([unsavedChanges])
    await expect(member).toHaveValue('Sam')
    expect(dialogs.messages).toEqual([unsavedChanges])
})

test('reverting edits and defaults revealed by a dependent field count as unchanged', async (context) => {
    const show = {
        type: 'toggle',
        key: 'profile.show',
        props: {
            name: 'show',
            label: 'Use a code',
            inline: true,
            onIcon: null,
            offIcon: null,
            onColor: 'primary',
            offColor: null,
            live: { onBlur: false, debounce: null },
        },
    }
    const code = {
        type: 'text-input',
        key: 'profile.code',
        props: { name: 'code', label: 'Code', type: 'text' },
    }
    const members = repeater(['ada', 'grace'], { root: 'profile' })
    const { page } = await renderPage(
        context,
        [
            {
                type: 'form',
                key: 'profile',
                props: {
                    state: {
                        show: false,
                        members: ['ada', 'grace'],
                        'members.ada.name': 'Ada',
                        'members.grace.name': 'Grace',
                    },
                    submitActionLabel: 'Save',
                },
                schema: [show, members],
            },
        ],
        undefined,
        undefined,
        undefined,
        undefined,
        () => ({ unsavedDataChangesAlert: true }),
    )
    await page.route('**/methods?id=1', (route) => {
        const { method, state } = route.request().postDataJSON()
        const items = {
            add: ['ada', 'grace', 'added'],
            delete: ['ada', 'grace'],
        }[method]
        if (items)
            return route.fulfill({
                json: {
                    result: null,
                    state: {
                        members: items,
                        ...(method === 'add' && { 'members.added.name': '' }),
                    },
                    nodes: {
                        'profile.members': repeater(items, { root: 'profile' }),
                    },
                },
            })
        return route.fulfill({
            json: state.show
                ? {
                      result: null,
                      state: { code: 'ABC' },
                      schema: [show, code, members],
                  }
                : { result: null, schema: [show, members] },
        })
    })
    const toggle = page.getByRole('switch', { name: 'Use a code' })
    const name = page.getByRole('textbox', { name: 'Member name' }).first()
    expect(await preventsUnload(page)).toBe(false)

    await toggle.click()
    await expect(page.getByRole('textbox', { name: 'Code' })).toHaveValue('ABC')
    expect(await preventsUnload(page)).toBe(true)
    await toggle.click()
    await expect(page.getByRole('textbox', { name: 'Code' })).toHaveCount(0)
    expect(await preventsUnload(page)).toBe(false)

    await name.fill('Ada Lovelace')
    expect(await preventsUnload(page)).toBe(true)
    await name.fill('Ada')
    expect(await preventsUnload(page)).toBe(false)

    const names = page.getByRole('textbox', { name: 'Member name' })
    await page.getByRole('button', { name: 'Add member' }).click()
    await expect(names).toHaveCount(3)
    expect(await preventsUnload(page)).toBe(true)
    await page.getByRole('button', { name: 'Delete item 3 of members' }).click()
    await expect(names).toHaveCount(2)
    expect(await preventsUnload(page)).toBe(false)
})

test('refreshed values and a saved section count as unchanged while other edits stay unsaved', async (context) => {
    const city = {
        type: 'text-input',
        key: 'edit.city',
        props: { name: 'city', label: 'City', type: 'text' },
    }
    const note = {
        type: 'text-input',
        key: 'edit.note',
        props: { name: 'note', label: 'Note', type: 'text' },
    }
    const section = {
        type: 'section',
        key: 'edit.delivery',
        props: { heading: 'Delivery' },
        schema: [
            city,
            {
                type: 'slot',
                key: 'edit.delivery.footer',
                props: { slot: 'footer' },
                schema: [
                    {
                        type: 'button',
                        key: 'edit.delivery.footer.save',
                        props: {
                            label: 'Save delivery',
                            action: {
                                method: 'action',
                                writing: true,
                                savesFormComponent: true,
                            },
                        },
                    },
                ],
            },
        ],
    }
    const refresh = {
        type: 'button',
        key: 'edit.refresh',
        props: { label: 'Refresh', refreshForm: { form: true } },
    }
    const schema = [section, note, refresh]
    const { page } = await renderPage(
        context,
        [
            {
                type: 'form',
                key: 'edit',
                props: {
                    state: { city: 'Paris', note: '' },
                    editBaseline: 'v1',
                    submitActionLabel: 'Save changes',
                },
                schema,
            },
        ],
        undefined,
        undefined,
        undefined,
        undefined,
        () => ({ unsavedDataChangesAlert: true }),
    )
    await page.route('**/methods?id=1', (route) => {
        const { method, state } = route.request().postDataJSON()
        return route.fulfill({
            json:
                method === 'filament:refreshForm'
                    ? {
                          result: null,
                          state: { city: 'London', note: state.note },
                          schema,
                          editBaseline: 'v2',
                      }
                    : {
                          result: null,
                          validatedPaths: ['city'],
                          savedPaths: ['city'],
                          state: { city: state.city.toUpperCase() },
                      },
        })
    })
    const cityInput = page.getByRole('textbox', { name: 'City' })
    const noteInput = page.getByRole('textbox', { name: 'Note' })

    await noteInput.fill('Call first')
    await page.getByRole('button', { name: 'Refresh' }).click()
    await expect(cityInput).toHaveValue('London')
    await expect(noteInput).toHaveValue('Call first')
    expect(await preventsUnload(page)).toBe(true)
    await noteInput.fill('')
    expect(await preventsUnload(page)).toBe(false)

    await cityInput.fill('Rome')
    await noteInput.fill('Ring twice')
    await page.getByRole('button', { name: 'Save delivery' }).click()
    await expect(cityInput).toHaveValue('ROME')
    expect(await preventsUnload(page)).toBe(true)
    await noteInput.fill('')
    expect(await preventsUnload(page)).toBe(false)
})

const filteredStat = (key, label, value, hidden = false) => ({
    type: 'stat',
    key,
    pageState: ['pageFilters'],
    ...(hidden
        ? { hidden: true, props: {} }
        : {
              props: {
                  label,
                  value,
                  prefix: null,
                  suffix: null,
                  placeholder: 'No data',
                  description: null,
                  descriptionIcon: null,
                  descriptionIconPosition: 'after',
                  descriptionColor: null,
                  chart: null,
                  chartColor: null,
                  url: null,
                  openUrlInNewTab: false,
              },
          }),
})
const pageFilters = (modal) => ({
    schema: [
        {
            type: 'text-input',
            key: 'pageFilters.region',
            props: { name: 'region', label: 'Region', type: 'text' },
        },
    ],
    applied: { region: 'all' },
    columns: { md: 2 },
    ...(modal && {
        layout: 'modal',
        triggerAction: {
            props: { label: 'Filter', color: 'gray', trigger: 'button' },
            modal: {
                props: {
                    heading: 'Filter',
                    description: null,
                    submitActionLabel: 'Apply',
                    cancelActionLabel: 'Cancel',
                    slideOver: true,
                },
            },
        },
    }),
})

test('page filters apply only the newest values, hide and show stats again and keep data on Cancel', async (context) => {
    const { page, bundle } = await renderPage(
        context,
        [
            filteredStat('region', 'Region', 'all'),
            filteredStat('south', 'South only', null, true),
        ],
        undefined,
        undefined,
        undefined,
        undefined,
        (url) => ({ filters: pageFilters(url.includes('modal')) }),
    )
    await addTheme(page)
    const refreshes = []
    await page.route(/\/methods/, async (route) => {
        const request = route.request().postDataJSON()
        if (request.component === 'filament:pageFilters') {
            const { region } = request.arguments.filters
            // Earlier, shorter values answer last.
            await new Promise((resolve) =>
                setTimeout(resolve, Math.max(0, 5 - region.length) * 300),
            )
            return route
                .fulfill({ json: { result: { filters: { region } } } })
                .catch(() => undefined)
        }
        const region = request.pageFilters.region
        const refresh = (component) => {
            refreshes.push([component, region])
            // Like the server, a stat the filters hide answers with a placeholder that keeps following them.
            return {
                component,
                status: 200,
                result:
                    component === 'south'
                        ? filteredStat(
                              'south',
                              'South only',
                              'yes',
                              !region.startsWith('south'),
                          )
                        : filteredStat(
                              'region',
                              'Region',
                              region,
                              region === 'none',
                          ),
            }
        }
        if (request.arguments?.components)
            return route.fulfill({
                json: { result: request.arguments.components.map(refresh) },
            })
        return route.fulfill({
            json: { result: refresh(request.component).result },
        })
    })
    const region = page.getByRole('textbox', { name: 'Region' })
    await region.selectText()
    await region.pressSequentially('south', { delay: 40 })
    await expect(page.getByText('South only')).toBeVisible()
    await page.waitForTimeout(1600)
    await expect(
        page.locator('.fi-wi-stats-overview-stat-value').first(),
    ).toHaveText('south')
    expect(refreshes.at(-1)[1]).toBe('south')
    expect(refreshes.every(([, value]) => value === 'south')).toBe(true)

    // A stat shown again stays shown when the next change keeps it visible.
    await region.fill('southeast')
    await expect(
        page.locator('.fi-wi-stats-overview-stat-value').first(),
    ).toHaveText('southeast')
    await expect(page.getByText('South only')).toBeVisible()
    await region.fill('north')
    await expect(
        page.locator('.fi-wi-stats-overview-stat-value').first(),
    ).toHaveText('north')
    await expect(page.getByText('South only')).toBeHidden()
    await region.fill('south')
    await expect(page.getByText('South only')).toBeVisible()
    // A stat the first render showed can be hidden by the filters and shown again.
    await region.fill('none')
    await expect(page.locator('.fi-wi-stats-overview-stat')).toHaveCount(0)
    await expect(
        page.getByText('This content is no longer available.'),
    ).toHaveCount(0)
    await region.fill('west')
    await expect(
        page.locator('.fi-wi-stats-overview-stat-value').first(),
    ).toHaveText('west')
    await region.fill('south')
    await expect(page.getByText('South only')).toBeVisible()

    await page.goto(new URL('/edit?id=1&modal', page.url()).href)
    await page.addScriptTag({ content: bundle.outputFiles[0].text })
    await addTheme(page)
    refreshes.length = 0
    await page.getByRole('button', { name: 'Filter' }).click()
    await page.getByRole('textbox', { name: 'Region' }).fill('north')
    await page.getByRole('button', { name: 'Cancel' }).click()
    await page.getByRole('button', { name: 'Filter' }).click()
    await expect(page.getByRole('textbox', { name: 'Region' })).toHaveValue(
        'all',
    )
    expect(refreshes).toEqual([])
    await page.getByRole('textbox', { name: 'Region' }).fill('north')
    await page.getByRole('button', { name: 'Apply' }).click()
    await expect(
        page.locator('.fi-wi-stats-overview-stat-value').first(),
    ).toHaveText('north')
    await expect(page.getByRole('dialog')).toBeHidden()
})

test('page filter dialogs stay open until Apply or Reset settles', async (context) => {
    const { page } = await renderPage(
        context,
        [filteredStat('region', 'Region', 'all')],
        undefined,
        undefined,
        undefined,
        undefined,
        () => ({ filters: pageFilters(true) }),
    )
    await addTheme(page)
    let finish
    await page.route(/\/methods/, async (route) => {
        const request = route.request().postDataJSON()
        if (request.component !== 'filament:pageFilters')
            return route.fulfill({
                json: { result: filteredStat('region', 'Region', 'north') },
            })
        await new Promise((resolve) => {
            finish = resolve
        })
        if (request.method === 'reset')
            return route.fulfill({
                json: { result: { filters: { region: 'all' } } },
            })
        return route.fulfill({
            status: 422,
            json: {
                message: 'Choose a region.',
                errors: { 'filters.region': ['Choose a region.'] },
            },
        })
    })
    await page.getByRole('button', { name: 'Filter' }).click()
    await page.getByRole('textbox', { name: 'Region' }).fill('invalid')
    await page.getByRole('button', { name: 'Apply', exact: true }).click()
    const dialog = page.getByRole('dialog')
    await expect(dialog.getByRole('button', { name: 'Cancel' })).toBeDisabled()
    await expect(dialog.getByRole('button', { name: 'Close' })).toHaveCount(0)
    await page.keyboard.press('Escape')
    await expect(dialog).toBeVisible()
    finish()
    await expect(dialog.getByText('Choose a region.')).toBeVisible()
    await expect(dialog.getByRole('button', { name: 'Cancel' })).toBeEnabled()
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await expect(dialog).toBeHidden()
    await page.getByRole('button', { name: 'Filter' }).click()
    await expect(page.getByRole('textbox', { name: 'Region' })).toHaveValue(
        'all',
    )
    await page.getByRole('button', { name: 'Reset', exact: true }).click()
    await expect(dialog.getByRole('button', { name: 'Cancel' })).toBeDisabled()
    await page.keyboard.press('Escape')
    await expect(dialog).toBeVisible()
    finish()
    await expect(dialog).toBeHidden()
})

test('a polled stat hidden by its data keeps following the page filters, and failed updates to hidden stats are reported', async (context) => {
    const { page } = await renderPage(
        context,
        [
            {
                ...filteredStat('region', 'Region', 'all'),
                pollingInterval: 150,
            },
            filteredStat('south', 'South only', null, true),
        ],
        undefined,
        undefined,
        { '': { title: 'Updates failed' } },
        undefined,
        () => ({ filters: pageFilters(false) }),
    )
    await addTheme(page)
    // The region stat shows only while the filtered region has sales.
    let sales = true
    await page.route(/\/methods/, async (route) => {
        const request = route.request().postDataJSON()
        if (request.component === 'filament:pageFilters')
            return route.fulfill({
                json: { result: { filters: request.arguments.filters } },
            })
        const region = request.pageFilters.region
        const components = request.arguments?.components ?? [request.component]
        if (components.includes('south') && region === 'south')
            return route.abort()
        const results = components.map((component) =>
            component === 'south'
                ? filteredStat('south', 'South only', 'yes', region !== 'south')
                : sales
                  ? {
                        ...filteredStat('region', 'Region', region),
                        pollingInterval: 150,
                    }
                  : filteredStat('region', 'Region', region, true),
        )
        return route.fulfill({
            json: {
                result: request.arguments?.components
                    ? results.map((result, index) => ({
                          component: components[index],
                          status: 200,
                          result,
                      }))
                    : results[0],
            },
        })
    })
    const region = page.getByRole('textbox', { name: 'Region' })
    await region.fill('north')
    await expect(page.locator('.fi-wi-stats-overview-stat-value')).toHaveText(
        'north',
    )
    sales = false
    await expect(page.locator('.fi-wi-stats-overview-stat')).toHaveCount(0)
    await page.waitForTimeout(500)
    await expect(
        page.getByText('This content is no longer available.'),
    ).toHaveCount(0)
    sales = true
    await region.fill('west')
    await expect(page.locator('.fi-wi-stats-overview-stat-value')).toHaveText(
        'west',
    )

    await region.fill('south')
    const failures = page
        .getByRole('region', { name: 'Notifications' })
        .getByText('Updates failed')
    await expect(failures).toBeVisible()
    await page.waitForTimeout(600)
    await expect(failures).toHaveCount(1)
    await expect(page.getByText('South only')).toBeHidden()
})

test('a preserved reload replaces chart and page filters and ignores an earlier Apply response', async (context) => {
    const chartKey = 'orders'
    const { page } = await renderPage(
        context,
        undefined,
        undefined,
        undefined,
        undefined,
        undefined,
        () => ({
            filters: pageFilters(false),
            schema: [
                filteredStat('region', 'Region', 'all'),
                {
                    type: 'chart',
                    key: chartKey,
                    props: {
                        heading: 'Orders',
                        filter: {
                            value: 'week',
                            options: [
                                { value: 'week', label: 'Last week' },
                                { value: 'month', label: 'Last month' },
                            ],
                        },
                    },
                    schema: [],
                },
            ],
        }),
    )
    const pending = []
    const requests = []
    await page.route(/\/methods/, async (route) => {
        const request = route.request().postDataJSON()
        requests.push(request)
        if (request.component === 'filament:pageFilters')
            return pending.push(route)
        if (request.method === 'applyFilters')
            return route.fulfill({ json: { result: { filters: {} } } })
        return route.fulfill({
            json: {
                result: filteredStat(
                    'region',
                    'Region',
                    request.pageFilters.region,
                ),
            },
        })
    })
    const region = page.getByRole('textbox', { name: 'Region' })
    const choice = page.getByRole('combobox', { name: 'Filter chart data' })
    await choice.selectOption('month')
    // The choice has applied before the reload starts.
    await expect.poll(() => requests.length).toBe(1)
    await page.waitForTimeout(50)
    await region.fill('north')
    await expect.poll(() => pending.length).toBe(1)
    await page.evaluate(() => window.reloadPage())
    await expect(page.getByRole('heading', { name: 'Ada 2' })).toBeVisible()
    await expect(region).toHaveValue('all')
    await expect(choice).toHaveValue('week')
    await pending[0]
        .fulfill({ json: { result: { filters: { region: 'north' } } } })
        .catch(() => undefined)
    await page.waitForTimeout(150)
    await expect(page.locator('.fi-wi-stats-overview-stat-value')).toHaveText(
        'all',
    )

    await region.fill('west')
    await expect.poll(() => pending.length).toBe(2)
    expect(pending[1].request().postDataJSON().chartFilters).toEqual({
        orders: { filter: 'week' },
    })
    await pending[1].fulfill({
        json: { result: { filters: { region: 'west' } } },
    })
    await expect(page.locator('.fi-wi-stats-overview-stat-value')).toHaveText(
        'west',
    )
})

test('live page filters remember the newest selection when an earlier session write is slower', async (context) => {
    let stored = 'all'
    const { page } = await renderPage(
        context,
        undefined,
        undefined,
        undefined,
        undefined,
        undefined,
        () => ({
            filters: { ...pageFilters(false), applied: { region: stored } },
            schema: [filteredStat('region', 'Region', stored)],
        }),
    )
    await page.route(/\/methods/, async (route) => {
        const request = route.request().postDataJSON()
        if (request.component === 'filament:pageFilters') {
            const { region } = request.arguments.filters
            // The server still commits a dispatched request after its fetch is aborted.
            if (region === 'north')
                await new Promise((resolve) => setTimeout(resolve, 500))
            stored = region
            return route
                .fulfill({ json: { result: { filters: { region } } } })
                .catch(() => undefined)
        }
        return route.fulfill({
            json: {
                result: filteredStat(
                    'region',
                    'Region',
                    request.pageFilters.region,
                ),
            },
        })
    })
    const region = page.getByRole('textbox', { name: 'Region' })
    const started = page.waitForRequest((request) =>
        request.postData()?.includes('north'),
    )
    await region.fill('north')
    await started
    await region.fill('south')
    await expect(page.locator('.fi-wi-stats-overview-stat-value')).toHaveText(
        'south',
    )
    await page.waitForTimeout(600)
    await page.evaluate(() => window.reloadPage())
    await expect(page.getByRole('heading', { name: 'Ada 2' })).toBeVisible()
    await expect(region).toHaveValue('south')
    await expect(page.locator('.fi-wi-stats-overview-stat-value')).toHaveText(
        'south',
    )
})

test('a page that fails to render keeps the panel layout and recovers on the next visit', async (context) => {
    const { page } = await renderPage(
        context,
        undefined,
        undefined,
        undefined,
        undefined,
        undefined,
        (url) => (url === '?broken' ? { headerActions: 5 } : {}),
    )
    await expect(page.getByRole('heading', { name: 'Ada 1' })).toBeVisible()

    await page.evaluate(() => window.visit('/edit?broken'))
    await expect(
        page.getByRole('heading', { name: 'Error while loading page' }),
    ).toBeVisible()
    await expect(
        page.getByText(
            'There was an error while attempting to load this page. Please try again later.',
        ),
    ).toBeVisible()
    await expect(page.getByText('Admin').first()).toBeVisible()

    await page.evaluate(() => window.visit('/edit?id=2'))
    await expect(page.getByRole('heading', { name: 'Grace 3' })).toBeVisible()
})

const profileForm = [
    {
        type: 'form',
        key: 'profile',
        props: { state: { name: 'Ada' } },
        schema: [
            {
                type: 'text-input',
                key: 'profile.name',
                props: {
                    name: 'name',
                    label: 'Name',
                    type: 'text',
                    live: { onBlur: false, debounce: null },
                },
            },
        ],
    },
]

const settingsTabs = {
    type: 'tabs',
    props: { label: 'Settings' },
    schema: [
        {
            type: 'tab',
            key: 'settings.profile',
            props: { label: 'Profile' },
            schema: [],
        },
        {
            type: 'tab',
            key: 'settings.billing',
            props: { label: 'Billing' },
            schema: [],
            lazyLoaded: { target: 'schema' },
        },
    ],
}

test('a method call from older assets reloads the page, as a stale Inertia visit does', async (context) => {
    const assets = { version: 'v1', calls: [] }
    const { page, bundle } = await renderPage(
        context,
        [...profileForm, settingsTabs],
        undefined,
        undefined,
        undefined,
        undefined,
        undefined,
        false,
        assets,
    )
    await expect(page.getByRole('heading', { name: 'Ada 1' })).toBeVisible()

    assets.version = 'v2'
    const reloaded = page.waitForEvent('load')
    await page.getByRole('tab', { name: 'Billing' }).click()
    await reloaded
    expect(assets.calls).toEqual(['v1'])
    await page.addScriptTag({ content: bundle.outputFiles[0].text })
    await expect(page.getByRole('heading', { name: 'Ada 2' })).toBeVisible()

    await page.getByRole('textbox', { name: 'Name' }).fill('Ada King')
    await expect.poll(() => assets.calls).toEqual(['v1', 'v2'])
    await expect(page.getByRole('heading', { name: 'Ada 2' })).toBeVisible()
})

test('unsaved input keeps the page from reloading for new assets without asking', async (context) => {
    const assets = { version: 'v2', page: 'v1', calls: [] }
    const { page } = await renderPage(
        context,
        profileForm,
        undefined,
        undefined,
        undefined,
        undefined,
        undefined,
        false,
        assets,
    )
    const name = page.getByRole('textbox', { name: 'Name' })
    await expect(page.getByRole('heading', { name: 'Ada 1' })).toBeVisible()
    const dialogs = []
    page.on('dialog', (dialog) => {
        dialogs.push(dialog.type())
        void dialog.dismiss()
    })
    let loads = 0
    page.on('load', () => loads++)

    await name.fill('Ada L')
    await expect(
        page.getByText('This page has expired. Reload it to continue.'),
    ).toBeVisible()
    await expect(name).toHaveValue('Ada L')
    expect(assets.calls).toEqual(['v1'])
    expect(dialogs).toEqual([])
    expect(loads).toBe(0)
})

test('a page with unsaved changes asks before reloading for new assets', async (context) => {
    const assets = { version: 'v2', page: 'v1', calls: [] }
    const { page } = await renderPage(
        context,
        [
            {
                ...profileForm[0],
                props: { ...profileForm[0].props, editBaseline: 'v1' },
                schema: [
                    ...profileForm[0].schema,
                    {
                        type: 'button',
                        key: 'profile.refresh',
                        props: {
                            label: 'Refresh',
                            refreshForm: { form: true },
                        },
                    },
                ],
            },
        ],
        undefined,
        undefined,
        undefined,
        undefined,
        () => ({ unsavedDataChangesAlert: true }),
        false,
        assets,
    )
    const name = page.getByRole('textbox', { name: 'Name' })
    await expect(page.getByRole('heading', { name: 'Ada 1' })).toBeVisible()
    const dialogs = []
    let stay = true
    page.on('dialog', (dialog) => {
        dialogs.push(dialog.type())
        void (stay ? dialog.dismiss() : dialog.accept())
    })

    await name.fill('Ada L')
    await expect(
        page.getByText('This page has expired. Reload it to continue.'),
    ).toBeVisible()
    expect(dialogs).toEqual(['confirm'])

    // Having stayed, the user isn't asked again for the same assets.
    const refused = page.waitForResponse(
        (response) => response.status() === 409,
    )
    await name.fill('Ada Lovelace')
    await refused
    await page.evaluate(() => 0)
    expect(dialogs).toEqual(['confirm'])
    await expect(name).toHaveValue('Ada Lovelace')

    // Refreshing the form for the same assets keeps the edits the user stayed for.
    const refreshed = page.waitForResponse(
        (response) => response.status() === 409,
    )
    await page.getByRole('button', { name: 'Refresh' }).click()
    await refreshed
    await page.evaluate(() => 0)
    await expect(name).toHaveValue('Ada Lovelace')
    await expect(page.getByText('Record unavailable')).toHaveCount(0)

    // Newer assets ask again, and leaving doesn't ask a second time.
    stay = false
    assets.version = 'v3'
    const reloaded = page.waitForEvent('load')
    await name.fill('Ada King')
    await reloaded
    expect(dialogs).toEqual(['confirm', 'confirm'])
    expect(assets.calls).toEqual(['v1', 'v1', 'v1', 'v1'])
})

test('a host that keeps answering with other assets reloads the page only once', async (context) => {
    const assets = { version: 'v2', page: 'v1', calls: [] }
    const { page, bundle } = await renderPage(
        context,
        [...profileForm, settingsTabs],
        undefined,
        undefined,
        undefined,
        undefined,
        undefined,
        false,
        assets,
    )
    const billing = page.getByRole('tab', { name: 'Billing' })
    await expect(page.getByRole('heading', { name: 'Ada 1' })).toBeVisible()
    const reloaded = page.waitForEvent('load')
    await billing.click()
    await reloaded
    await page.addScriptTag({ content: bundle.outputFiles[0].text })
    await expect(page.getByRole('heading', { name: 'Ada 2' })).toBeVisible()

    // Content that fails to load for the same assets stays, offering to retry.
    let loads = 0
    page.on('load', () => loads++)
    await billing.click()
    const retry = page.getByRole('button', { name: /retry/i })
    await expect(retry).toBeVisible()
    expect(assets.calls).toEqual(['v1', 'v1'])
    expect(loads).toBe(0)

    assets.version = 'v3'
    const reloadedAgain = page.waitForEvent('load')
    await retry.click()
    await reloadedAgain
})
