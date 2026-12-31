import { build } from 'esbuild'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

import fixture from '../../../conformance/cases/page/navigation-items.json' with { type: 'json' }
import { addTheme, assertAccessible } from './fixtures/accessibility.mjs'
import { socket } from './fixtures/socket.mjs'

test('marks the current child and its group and keeps custom links outside Inertia', async (context) => {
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
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage()
    const navigation = structuredClone(
        fixture.steps[0].response.json.props.panel.navigation,
    )
    navigation[0].items.push(
        { label: 'Contact', url: 'mailto:team@example.org', custom: true },
        { label: 'Unsafe', url: 'javascript:alert(1)', custom: true },
    )
    const data = {
        component: 'filament/Page',
        url: '/shop/orders',
        version: null,
        props: {
            errors: {},
            localization: { locale: 'en', direction: 'ltr', translations: {} },
            panel: {
                id: 'shop',
                path: '/shop',
                brandName: 'Shop',
                navigation,
                topNavigation: true,
            },
            page: {
                title: 'Orders',
                heading: 'Orders',
                methodsUrl: '/shop/orders',
                schema: [],
            },
        },
    }
    await page.route('http://filament.test/shop/orders', (route) =>
        route.fulfill({
            contentType: 'text/html; charset=utf-8',
            body: `<!doctype html><html lang="en"><body><script data-page="app" type="application/json">${JSON.stringify(data)}</script><div id="app"></div></body></html>`,
        }),
    )
    await page.goto('http://filament.test/shop/orders')
    await addTheme(page)
    await page.addScriptTag({ content: bundle.outputFiles[0].text })

    const help = page.getByRole('link', { name: 'Help' })
    await expect(help).toHaveAttribute('target', '_blank')
    await expect(help).toHaveAttribute('rel', 'noopener noreferrer')
    await expect(help).toHaveAttribute('data-track', 'help')
    await expect(page.getByRole('link', { name: 'Contact' })).toHaveAttribute(
        'href',
        'mailto:team@example.org',
    )
    await expect(page.getByRole('link', { name: 'Unsafe' })).toHaveCount(0)
    const sales = page.getByRole('button', { name: 'Sales' })
    await expect(page.locator('.fi-topbar-item.fi-active')).toHaveText('Sales')
    await sales.press('Enter')
    await expect(page.getByRole('menuitem')).toHaveText([
        'Orders 0',
        'Export',
        'Returns',
        'Support New',
    ])
    await expect(page.locator('[aria-current=page]')).toHaveAttribute(
        'href',
        '/shop/orders',
    )
    await expect(page.getByRole('menuitem', { name: 'Orders' })).toHaveClass(
        /fi-active/,
    )
    await assertAccessible(page)
    await page.getByRole('menuitem', { name: 'Orders' }).hover()
    await expect(page.getByRole('tooltip')).toHaveText('Outstanding orders')
    await page.keyboard.press('Escape')
    await expect(page.getByRole('tooltip')).toBeHidden()
    await expect(sales).toBeFocused()
    await sales.click()
    await page.route('http://filament.test/export', (route) =>
        route.fulfill({ body: 'Exported', contentType: 'text/plain' }),
    )
    await page.getByRole('menuitem', { name: 'Export' }).click()
    await expect(page.locator('body')).toHaveText('Exported')
})

test('a committed change refreshes the badges for this viewer without moving focus', async (context) => {
    const bundle = await build({
        stdin: {
            resolveDir: 'ui',
            contents: `
                import { createInertiaApp } from '@inertiajs/react'
                import Page from './react/pages/page'
                import { configureRealtime } from './react/realtime'
                configureRealtime(window.realtime)
                void createInertiaApp({ resolve: () => Page, progress: false })
            `,
        },
        bundle: true,
        write: false,
        jsx: 'automatic',
    })
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage({
        viewport: { width: 1280, height: 800 },
    })
    await socket(page)
    const navigation = (badge) => [
        {
            items: [
                {
                    label: 'Orders',
                    url: '/shop/orders',
                    active: true,
                    badge,
                    badgeColor: 'warning',
                },
                { label: 'Returns', url: '/shop/returns' },
            ],
        },
    ]
    const data = {
        component: 'filament/Page',
        url: '/shop/orders',
        version: null,
        props: {
            errors: {},
            localization: { locale: 'en', direction: 'ltr', translations: {} },
            panel: {
                id: 'shop',
                path: '/shop',
                brandName: 'Shop',
                navigation: navigation('2'),
                realtimeNavigationBadges: [
                    { channel: 'private-orders', scope: 'viewer' },
                ],
            },
            page: {
                title: 'Orders',
                heading: 'Orders',
                methodsUrl: '/shop/orders',
                schema: [],
            },
        },
    }
    const requests = []
    let open = 2
    await page.route('http://filament.test/shop/orders', (route) => {
        if (route.request().method() !== 'POST')
            return route.fulfill({
                contentType: 'text/html; charset=utf-8',
                body: `<!doctype html><html lang="en"><body><script data-page="app" type="application/json">${JSON.stringify(data)}</script><div id="app"></div></body></html>`,
            })
        const request = route.request().postDataJSON()
        requests.push(request)
        return route.fulfill({
            json: {
                result:
                    request.method === 'getNavigation'
                        ? navigation(String(open))
                        : { auth: 'granted' },
            },
        })
    })
    await page.goto('http://filament.test/shop/orders')
    await addTheme(page)
    await page.addScriptTag({ content: bundle.outputFiles[0].text })

    const sidebar = page.getByRole('navigation', { name: 'Sidebar navigation' })
    const orders = sidebar.getByRole('link', { name: /Orders/ })
    await expect(orders).toContainText('2')
    await expect
        .poll(() => requests.map(({ method }) => method))
        .toEqual(['filament:authorizeRealtime', 'getNavigation'])
    expect(requests[0]).toMatchObject({
        component: 'filament:navigation',
        arguments: { scope: 'viewer', socketId: '12.34' },
    })
    const returns = sidebar.getByRole('link', { name: 'Returns' })
    await returns.focus()

    open = 3
    await page.evaluate(() => window.signalChange())
    await expect(orders).toContainText('3')
    await expect(returns).toBeFocused()
    await expect(orders).toHaveAttribute('aria-current', 'page')
    await assertAccessible(page)
})
