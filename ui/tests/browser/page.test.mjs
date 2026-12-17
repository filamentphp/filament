import { build } from 'esbuild'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

test('preserved visits keep drafts only for the same methods URL', async (context) => {
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage()
    const bundle = await build({
        stdin: {
            resolveDir: 'ui',
            contents: `
                import { createInertiaApp, router } from '@inertiajs/react'
                import Page from './react/pages/page'

                window.visit = url => router.visit(url, { preserveState: true })
                void createInertiaApp({ resolve: () => Page, progress: false })
            `,
        },
        bundle: true,
        write: false,
        jsx: 'automatic',
    })
    let visit = 0
    await page.route('http://filament.test/**', (route) => {
        const request = route.request()
        if (request.method() === 'POST') return route.fulfill({ json: {} })
        const url = new URL(request.url()).search
        const name = url === '?id=1' ? 'Ada' : 'Grace'
        const data = {
            component: 'filament/Page',
            url: `/edit${url}`,
            version: null,
            props: {
                errors: {},
                panel: {
                    id: 'admin',
                    path: '/',
                    brandName: 'Admin',
                    navigation: [],
                },
                page: {
                    title: name,
                    simple: url === '?id=3',
                    heading: `${name} ${++visit}`,
                    methodsUrl: `/methods${url}`,
                    schema: [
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
        return request.headers()['x-inertia']
            ? route.fulfill({ headers: { 'X-Inertia': 'true' }, json: data })
            : route.fulfill({
                  contentType: 'text/html',
                  body: `<script data-page="app" type="application/json">${JSON.stringify(data)}</script><div id="app"></div>`,
              })
    })
    await page.goto('http://filament.test/edit?id=1')
    await page.addScriptTag({ content: bundle.outputFiles[0].text })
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
