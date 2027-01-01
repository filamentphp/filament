import { build } from 'esbuild'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

import { addTheme, assertAccessible } from './fixtures/accessibility.mjs'

const bundle = await build({
    stdin: {
        resolveDir: 'ui',
        contents: `
            import { createInertiaApp } from '@inertiajs/react'
            import { registerTenantMenu } from './react/index'
            import Page from './react/pages/page'

            registerTenantMenu('partner', ({ current }) => 'Partner: ' + current.name)
            void createInertiaApp({ resolve: () => Page, progress: false })
        `,
    },
    bundle: true,
    write: false,
    jsx: 'automatic',
})

const hidden = { type: 'button', hidden: true, props: {} }
const menu = {
    current: { name: 'Acme Labs', label: 'Workspace' },
    tenants: [
        {
            name: 'Café Blue',
            url: 'https://blue.test/admin',
            avatarUrl:
                "data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' width='40' height='40'/>",
        },
        { name: '<b>Green</b>', url: '/green' },
    ],
    searchable: false,
    before: [
        {
            type: 'button',
            key: 'settings',
            props: {
                label: 'Settings',
                icon: 'heroicon-m-cog',
                url: '/settings',
            },
        },
    ],
    groups: [
        [hidden],
        [
            {
                type: 'button',
                key: 'help',
                props: { label: 'Help', url: '/help', openUrlInNewTab: true },
            },
        ],
        [
            {
                type: 'button',
                key: 'leave',
                props: { label: 'Leave team', url: '/leave', postToUrl: true },
            },
        ],
    ],
}

async function start(context, tenantMenu, id = 'admin') {
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage()
    const data = {
        component: 'filament/Page',
        url: '/',
        version: null,
        props: {
            errors: {},
            localization: { locale: 'en', direction: 'ltr', translations: {} },
            panel: {
                id,
                path: '/',
                brandName: 'Admin',
                navigation: [],
                tenantMenu,
            },
            page: {
                title: 'Projects',
                heading: 'Projects',
                schema: [],
                methodsUrl: '/',
            },
        },
    }
    await page.route('http://filament.test/', (route) =>
        route.fulfill({
            contentType: 'text/html; charset=utf-8',
            body: `<!doctype html><html lang="en"><body><script data-page="app" type="application/json">${JSON.stringify(data)}</script><div id="app"></div></body></html>`,
        }),
    )
    await page.goto('http://filament.test/')
    await addTheme(page)
    await page.addScriptTag({ content: bundle.outputFiles[0].text })
    await expect(page.getByRole('heading')).toHaveText('Projects')
    return page
}

test('tenant links and grouped actions share keyboard navigation and support cross-domain visits', async (context) => {
    const page = await start(context, menu)
    const trigger = page.getByRole('button', { name: 'Workspace Acme Labs' })
    await expect(
        trigger.locator('.fi-tenant-avatar [data-initials]'),
    ).toHaveAttribute('data-initials', 'AL')
    await trigger.press('Enter')
    const items = page.getByRole('menuitem')
    await expect(items).toHaveCount(5)
    await expect(page.locator('.fi-dropdown-list')).toHaveCount(4)
    await expect(items.first()).toHaveAccessibleName('Settings')
    await expect(items.first().locator('svg')).toBeVisible()
    await expect(items.nth(2)).toHaveAccessibleName('<b>Green</b>')
    await expect(items.nth(3)).toHaveAttribute('target', '_blank')
    await expect(items.last()).toHaveAccessibleName('Leave team')
    await assertAccessible(page)
    await page.keyboard.press('ArrowDown')
    await expect(items.nth(1)).toBeFocused()
    await page.route('https://blue.test/admin', (route) =>
        route.fulfill({ body: 'Blue' }),
    )
    await page.keyboard.press('Enter')
    await expect(page).toHaveURL('https://blue.test/admin')
})

test('tenant search filters only tenants, preserves tab order and returns focus on Escape', async (context) => {
    const page = await start(context, { ...menu, searchable: true })
    await page.setViewportSize({ width: 320, height: 568 })
    await page.evaluate(() => {
        document.documentElement.dir = 'rtl'
    })
    const trigger = page.getByRole('button', { name: 'Workspace Acme Labs' })
    await trigger.press('Space')
    const search = page.getByRole('searchbox', { name: 'Tenant search' })
    await expect(search).toBeFocused()
    const destination = page.getByRole('link', { name: 'Café Blue' })
    await expect(destination.locator('img')).toBeVisible()
    await expect(page.getByRole('dialog')).toBeInViewport({ ratio: 1 })
    await assertAccessible(page)
    await search.fill('missing')
    await expect(page.getByRole('dialog').getByRole('status')).toHaveText(
        'No tenants found.',
    )
    await expect(page.getByRole('link', { name: 'Settings' })).toBeVisible()
    await search.fill('CAFEbl')
    await expect(page.locator('.fi-tenant-menu-item')).toHaveCount(1)
    await search.press('Tab')
    await expect(destination).toBeFocused()
    await page.keyboard.press('Escape')
    await expect(trigger).toBeFocused()
    await expect(search).not.toBeVisible()
})

test('without switching, visible tenant actions still post through Inertia', async (context) => {
    const page = await start(context, {
        ...menu,
        tenants: [],
        searchable: true,
    })
    await page
        .getByRole('button', { name: 'Workspace Acme Labs' })
        .press('Enter')
    await expect(page.getByRole('searchbox')).toHaveCount(0)
    await page.route('**/leave', (route) => route.fulfill({ status: 204 }))
    const request = page.waitForRequest('**/leave', { timeout: 5000 })
    await page.getByRole('menuitem', { name: 'Leave team' }).press('Enter')
    expect((await request).method()).toBe('POST')
    expect((await request).headers()['x-inertia']).toBe('true')
})

test('without visible items the current tenant is not a button', async (context) => {
    const page = await start(context, {
        ...menu,
        tenants: [],
        before: [hidden],
        groups: [[hidden]],
    })
    await expect(page.getByText('Acme Labs')).toBeVisible()
    await expect(page.getByRole('button')).toHaveCount(0)
})

test('`registerTenantMenu()` replaces the menu for the named panel', async (context) => {
    const page = await start(context, menu, 'partner')
    await expect(page.getByText('Partner: Acme Labs')).toBeVisible()
    await expect(page.getByRole('button')).toHaveCount(0)
})
