import { build } from 'esbuild'
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

import fixture from '../../../conformance/global-search.json' with { type: 'json' }
import { addTheme, assertAccessible } from './fixtures/accessibility.mjs'

test('global search ignores late responses and opens the selected record across groups', async (context) => {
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
    const page = await browser.newPage({
        viewport: { width: 390, height: 740 },
    })
    const data = {
        component: 'filament/Page',
        url: '/staff/home',
        version: null,
        props: {
            errors: {},
            localization: { locale: 'en', direction: 'ltr', translations: {} },
            panel: {
                id: 'staff',
                path: '/staff',
                brandName: 'Staff',
                navigation: [],
                globalSearch: fixture.panel,
                topNavigation: true,
            },
            page: {
                title: 'Home',
                heading: 'Home',
                methodsUrl: '/staff/home',
                schema: [],
            },
        },
    }
    const release = Promise.withResolvers()
    await page.route('http://filament.test/staff/home', async (route) => {
        if (route.request().method() === 'GET') {
            return route.fulfill({
                contentType: 'text/html; charset=utf-8',
                body: `<!doctype html><html lang="en"><body><script data-page="app" type="application/json">${JSON.stringify(data)}</script><div id="app"></div></body></html>`,
            })
        }
        const request = route.request().postDataJSON()
        if (request.arguments.search === 'old') {
            await release.promise
        }
        if (request.arguments.search === 'Oak') {
            assert.deepEqual(request, fixture.request)
            return route.fulfill({ json: { result: fixture.groups } })
        }
        return route.fulfill({ json: { result: [] } })
    })
    await page.goto('http://filament.test/staff/home')
    await addTheme(page)
    // Deliver the old response even when the client cancels its request.
    await page.evaluate(() => {
        const fetch = window.fetch
        window.fetch = (url, options) =>
            fetch(url, { ...options, signal: undefined })
    })
    await page.addScriptTag({ content: bundle.outputFiles[0].text })
    const input = page.getByRole('combobox', { name: 'Global search' })
    await expect(input).toBeVisible()
    await page.keyboard.press('Control+k')
    await expect(input).toBeFocused()
    const started = page.waitForRequest('**/staff/home')
    await input.fill('old')
    await expect(
        page.getByRole('status').filter({ hasText: 'Searching...' }),
    ).toBeAttached()
    await started
    await input.fill('Oak')
    const options = page.getByRole('option')
    await expect(options).toHaveCount(3)
    const late = page.waitForResponse('**/staff/home')
    release.resolve()
    await (await late).finished()
    await assertAccessible(page)
    await expect(options).toHaveCount(3)
    await input.press('Escape')
    await expect(page.getByRole('listbox')).toBeHidden()
    await input.fill('nothing')
    await expect(
        page.locator('.fi-global-search-no-results-message'),
    ).toHaveText('No search results found.')
    await expect(
        page
            .getByRole('status')
            .filter({ hasText: 'No search results found.' }),
    ).toBeAttached()
    await input.fill('Oak')
    await expect(options).toHaveCount(3)
    await expect(options.last()).toHaveAttribute('href', '/staff/projects/5')
    await input.press('ArrowDown')
    await input.press('ArrowDown')
    await input.press('ArrowDown')
    await expect(input).toHaveAttribute(
        'aria-activedescendant',
        await options.last().getAttribute('id'),
    )
    await page.route('**/staff/projects/5', (route) =>
        route.fulfill({
            contentType: 'text/html',
            body: '<h1>Project 5</h1>',
        }),
    )
    await input.press('Enter')
    await expect(page).toHaveURL('http://filament.test/staff/projects/5')
    await expect(page.getByRole('heading', { name: 'Project 5' })).toBeVisible()
})
