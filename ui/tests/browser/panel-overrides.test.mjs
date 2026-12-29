import { build } from 'esbuild'
import { resolve } from 'node:path'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

import { iconModules } from '../../vite-plugin/icons.js'
import { heroiconPath } from './fixtures/icon.mjs'

test('panel pages choose their own renderers, field settings and icons without changing app defaults', async (context) => {
    const { index } = iconModules(
        resolve('ui'),
        [],
        {},
        {
            ui: resolve('ui'),
            aliases: { 'modal.close-button': 'heroicon-o-x-circle' },
            panelAliases: {
                admin: { 'modal.close-button': 'heroicon-m-x-mark' },
            },
        },
    )
    const bundle = await build({
        stdin: {
            resolveDir: 'ui',
            loader: 'tsx',
            contents: `
                import { createInertiaApp } from '@inertiajs/react'
                import { createPageResolver } from './react/pages'
                import { builtInRenderers, Icon, registerComponents, Schema } from './react/index'

                const field = builtInRenderers['text-input']
                registerComponents({
                    'text-input': Object.assign((props, context) => field(props, context), {
                        convertValue: (_, next, value) => value.toUpperCase(),
                    }),
                }, 'admin')
                const badge = (label) => () => <span>{label}<Icon alias="modal.close-button" /></span>
                const resolve = createPageResolver(undefined, {
                    components: { badge: badge('App badge') },
                    panelComponents: { admin: { badge: badge('Admin badge') } },
                })
                const schema = [
                    { type: 'badge', props: {} },
                    { type: 'icon', props: { icon: 'modal.close-button' } },
                    { type: 'button', props: { label: 'Dismiss', icon: 'modal.close-button', url: '/dismiss' } },
                ]
                const form = {
                    type: 'form', key: 'profile', props: { state: { name: '' } },
                    schema: [{ type: 'text-input', key: 'profile.name', props: { name: 'name', label: 'Name', type: 'text' } }],
                }
                const panel = {
                    path: '/', brandName: 'Filament', navigation: [],
                    tenantMenu: {
                        current: { name: 'North' }, tenants: [], searchable: false, before: [],
                        groups: [[{ type: 'button', props: { label: 'Leave', icon: 'modal.close-button', url: '/leave' } }]],
                    },
                }
                const page = { title: 'Profile', heading: 'Profile', methodsUrl: '/', schema: [...schema, form] }
                const localization = { locale: 'en', direction: 'ltr', translations: {} }
                void createInertiaApp({
                    page: { component: 'filament/Page', url: '/', version: null, props: { errors: {} } },
                    resolve: async (name) => {
                        const Page = await resolve(name)
                        return () => <>
                            <Page panel={{ ...panel, id: 'admin' }} page={page} localization={localization} />
                            <Page panel={{ ...panel, id: 'staff' }} page={{ ...page, simple: true }} localization={localization} />
                            <aside><Schema schema={schema} /></aside>
                        </>
                    },
                    progress: false,
                })
            `,
        },
        plugins: [
            {
                name: 'filament',
                setup(builder) {
                    builder.onLoad({ filter: /custom-icons\.ts$/ }, () => ({
                        contents: index,
                    }))
                    builder.onResolve(
                        { filter: /^virtual:filament\/components$/ },
                        ({ path }) => ({ path, namespace: 'virtual' }),
                    )
                    builder.onLoad(
                        { filter: /.*/, namespace: 'virtual' },
                        () => ({
                            contents: `export const components = { badge: () => 'Package badge' }`,
                        }),
                    )
                },
            },
        ],
        bundle: true,
        write: false,
        jsx: 'automatic',
    })
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage()
    await page.route('http://filament.test/', (route) =>
        route.fulfill({
            contentType: 'text/html',
            body: '<div id="app"></div>',
        }),
    )
    await page.goto('http://filament.test/')
    await page.addScriptTag({ content: bundle.outputFiles[0].text })

    for (const [selector, badge, icon] of [
        ['[data-panel="admin"]', 'Admin badge', '20/solid/x-mark'],
        ['[data-panel="staff"]', 'App badge', '24/outline/x-circle'],
        ['aside', 'App badge', '24/outline/x-circle'],
    ]) {
        const scope = page.locator(selector)
        await expect(scope.getByText(badge)).toBeVisible()
        await expect(
            scope.getByText(badge).locator('path').first(),
        ).toHaveAttribute('d', heroiconPath(icon))
        await expect(scope.locator('.fi-sc-icon path').first()).toHaveAttribute(
            'd',
            heroiconPath(icon),
        )
        await expect(
            scope
                .getByRole('link', { name: 'Dismiss' })
                .locator('path')
                .first(),
        ).toHaveAttribute('d', heroiconPath(icon))
    }
    await page.getByRole('button', { name: 'North' }).click()
    await expect(
        page.getByRole('menuitem', { name: 'Leave' }).locator('path').first(),
    ).toHaveAttribute('d', heroiconPath('20/solid/x-mark'))
    await page.keyboard.press('Escape')
    const admin = page.locator('[data-panel="admin"]').getByRole('textbox')
    const staff = page.locator('[data-panel="staff"]').getByRole('textbox')
    await admin.fill('Ada')
    await staff.fill('Ada')
    await expect(admin).toHaveValue('ADA')
    await expect(staff).toHaveValue('Ada')
})
