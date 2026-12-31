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
            import Page from './react/pages/page'

            void createInertiaApp({ resolve: () => Page, progress: false })
        `,
    },
    bundle: true,
    write: false,
    jsx: 'automatic',
})

const userMenu = {
    name: 'Amira Haddad',
    before: [
        {
            type: 'button',
            key: 'profile',
            props: { label: 'Profile', url: '/profile' },
        },
    ],
    themeSwitcher: { defaultThemeMode: 'light' },
    groups: [
        [
            {
                type: 'button',
                key: 'logout',
                props: { label: 'Sign out', url: '/logout', postToUrl: true },
            },
        ],
    ],
}

async function start(context, menu) {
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
                id: 'admin',
                path: '/',
                brandName: 'Admin',
                navigation: [],
                userMenu: menu,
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

test('the theme switcher announces the current appearance and remembers a keyboard choice for its panel', async (context) => {
    const page = await start(context, userMenu)
    const trigger = page.getByRole('button', { name: 'User menu' })
    await expect(trigger.locator('[data-initials]')).toHaveAttribute(
        'data-initials',
        'AH',
    )
    await trigger.press('Enter')
    await expect(page.getByRole('menuitem', { name: 'Profile' })).toBeFocused()
    const light = page.getByRole('menuitemradio', {
        name: 'Enable light theme',
    })
    const dark = page.getByRole('menuitemradio', { name: 'Enable dark theme' })
    await expect(light).toHaveAttribute('aria-checked', 'true')
    await expect(page.getByRole('group', { name: 'Theme' })).toBeVisible()
    await assertAccessible(page)

    await page.keyboard.press('ArrowDown')
    await expect(light).toBeFocused()
    await page.keyboard.press('ArrowDown')
    await expect(dark).toBeFocused()
    await page.keyboard.press('Enter')
    await expect(dark).toHaveAttribute('aria-checked', 'true')
    await expect(light).toHaveAttribute('aria-checked', 'false')
    await expect(page.locator('html')).toHaveClass('dark')
    expect(
        await page.evaluate(() =>
            localStorage.getItem('filament:theme:["admin"]'),
        ),
    ).toBe('dark')
})

test('without the switcher, the menu holds only its links', async (context) => {
    const page = await start(context, { ...userMenu, themeSwitcher: undefined })
    await page.getByRole('button', { name: 'User menu' }).press('Enter')
    await expect(page.getByRole('menuitemradio')).toHaveCount(0)
    await expect(page.getByRole('menuitem')).toHaveCount(2)
    await page.route('**/logout', (route) => route.fulfill({ status: 204 }))
    const request = page.waitForRequest('**/logout', { timeout: 5000 })
    await page.getByRole('menuitem', { name: 'Sign out' }).press('Enter')
    expect((await request).method()).toBe('POST')
})

test('without anything to choose, the user menu is not a button', async (context) => {
    const page = await start(context, {
        name: 'Amira Haddad',
        before: [],
        groups: [],
    })
    await expect(
        page.locator('.fi-user-menu-trigger [data-initials]'),
    ).toHaveAttribute('data-initials', 'AH')
    await expect(page.getByRole('button', { name: 'User menu' })).toHaveCount(0)
})
