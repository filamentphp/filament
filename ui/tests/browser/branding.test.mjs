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

const svg = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 24"><rect width="24" height="24" rx="6" fill="#818cf8"/></svg>`

function response(panel, url) {
    return {
        component: 'filament/Page',
        url,
        version: null,
        props: {
            errors: {},
            localization: {
                locale: 'ar',
                direction: 'rtl',
                translations: {
                    'filament-panels::layout.logo.alt': 'شعار :name',
                },
            },
            panel: { navigation: [], ...panel },
            page: {
                title: 'Projects',
                heading: 'Projects',
                schema: [],
                methodsUrl: url,
            },
        },
    }
}

async function open(context, panel) {
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage()
    const staff = response(panel, '/staff')
    await page.route('http://filament.test/staff', (route) =>
        route.fulfill({
            contentType: 'text/html; charset=utf-8',
            body: `<!doctype html><html lang="ar" dir="rtl"><head><link rel="icon" href="/app.ico"></head><body><script data-page="app" type="application/json">${JSON.stringify(staff)}</script><div id="app"></div></body></html>`,
        }),
    )
    await page.route('http://filament.test/*.svg', (route) =>
        route.request().url().endsWith('/broken.svg')
            ? route.fulfill({ status: 404 })
            : route.fulfill({ contentType: 'image/svg+xml', body: svg }),
    )
    await page.goto('http://filament.test/staff')
    await addTheme(page)
    await page.addScriptTag({ content: bundle.outputFiles[0].text })
    return page
}

test('the logo falls back to the brand name, follows the appearance and keeps its favicon to its panel', async (context) => {
    const page = await open(context, {
        id: 'staff',
        path: '/staff',
        brandName: 'Staff',
        brandLogo: '/broken.svg',
        darkModeBrandLogo: '/staff-dark.svg',
        favicon: '/staff.png',
        navigation: [
            {
                items: [
                    { label: 'Customers', url: '/customers', active: false },
                ],
            },
        ],
    })

    const topbar = page.getByRole('navigation', { name: 'Topbar' })
    // The light logo is missing, so only the brand name names the link.
    await expect(
        topbar.getByRole('link', { name: 'Staff', exact: true }),
    ).toBeVisible()
    await expect(page.locator('.fi-logo .fi-logo-light')).toHaveText('Staff')
    await page.evaluate(() => document.documentElement.classList.add('dark'))
    await expect(topbar.getByRole('link', { name: 'شعار Staff' })).toBeVisible()
    await expect(page.locator('.fi-logo .fi-logo-light')).toBeHidden()
    await assertAccessible(page)
    await expect(page.locator('link[rel="icon"]')).toHaveCount(2)
    await expect(page.locator('link[rel="icon"]').last()).toHaveAttribute(
        'href',
        '/staff.png',
    )

    // Another panel's response replaces the branding and removes the favicon.
    await page.route('http://filament.test/customers', (route) =>
        route.fulfill({
            contentType: 'application/json',
            headers: { 'X-Inertia': 'true', Vary: 'X-Inertia' },
            body: JSON.stringify(
                response(
                    {
                        id: 'customers',
                        path: '/customers',
                        brandName: 'Customers',
                    },
                    '/customers',
                ),
            ),
        }),
    )
    await page.evaluate(() => document.documentElement.classList.remove('dark'))
    await page.getByRole('link', { name: 'Customers' }).click()
    await expect(topbar.getByRole('link', { name: 'Customers' })).toBeVisible()
    await expect(page.locator('.fi-logo img')).toHaveCount(0)
    await expect(page.locator('link[rel="icon"]')).toHaveCount(1)
    await expect(page.locator('link[rel="icon"]')).toHaveAttribute(
        'href',
        '/app.ico',
    )
})

test('a failed dark mode logo leaves the logo for both appearances', async (context) => {
    const page = await open(context, {
        id: 'staff',
        path: '/staff',
        brandName: 'Staff',
        brandLogo: '/staff.svg',
        darkModeBrandLogo: '/broken.svg',
        navigation: [
            {
                items: [
                    { label: 'Customers', url: '/customers', active: false },
                ],
            },
        ],
    })
    await expect(page.locator('.fi-logo img')).toHaveCount(1)
    await page.evaluate(() => document.documentElement.classList.add('dark'))
    await expect(
        page
            .getByRole('navigation', { name: 'Topbar' })
            .getByRole('link', { name: 'شعار Staff' }),
    ).toBeVisible()
    await expect(page.locator('.fi-logo img')).toHaveAttribute(
        'src',
        '/staff.svg',
    )

    // The drawer shows the logo but keeps the brand name as its name.
    await page.setViewportSize({ width: 390, height: 844 })
    await page.getByRole('button', { name: 'Open navigation' }).click()
    const drawer = page.getByRole('dialog', { name: 'Staff', exact: true })
    await expect(drawer.locator('.fi-logo img')).toBeVisible()
})
