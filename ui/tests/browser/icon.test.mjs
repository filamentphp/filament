import { build } from 'esbuild'
import assert from 'node:assert/strict'
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, resolve } from 'node:path'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

import { iconModules } from '../../vite-plugin/icons.js'
import { addTheme, assertAccessible } from './fixtures/accessibility.mjs'
import { renderRepeater } from './fixtures/repeater.mjs'

test('icon actions select artwork independently of display size and keep missing icons usable', async (context) => {
    const examples = [
        ['heroicon-trash', 'sm', '16/solid'],
        ['heroicon-trash', 'md', '20/solid'],
        ['heroicon-trash', 'lg', '24/solid'],
        ['heroicon-o-trash', 'sm', '24/outline'],
        ['heroicon-c-trash', 'lg', '16/solid'],
        ['heroicon-m-trash', 'sm', '20/solid'],
        ['heroicon-s-trash', 'md', '24/solid'],
        ['heroicon-plus-small', 'sm', '20/solid', 'plus-small'],
        ['trash', 'md'],
        ['arrow-up', 'md'],
        ['heroicon-missing', 'md'],
        ['constructor', 'md'],
        ['<svg></svg>', 'md'],
    ]
    const page = await renderRepeater(context, undefined, {
        inForm: false,
        component: {
            type: 'section',
            props: { heading: 'Actions' },
            schema: examples.map(([icon, size]) => ({
                type: 'button',
                props: {
                    label: `${icon} ${size}`,
                    icon,
                    size,
                    presentation: 'icon',
                },
            })),
        },
    })
    await addTheme(page)

    for (const [icon, size, artwork, file = 'trash'] of examples) {
        const name = `${icon} ${size}`
        const button = page.getByRole('button', { name, exact: true })
        const svg = button.locator('svg')
        if (!artwork) {
            await expect(button).toHaveText(name)
            await expect(svg).toHaveCount(0)
            continue
        }

        const source = readFileSync(
            `ui/node_modules/heroicons/${artwork}/${file}.svg`,
            'utf8',
        )
        await expect(svg.locator('path').first()).toHaveAttribute(
            'd',
            source.match(/ d="([^"]+)"/)[1],
        )
        await expect(svg).toHaveAttribute('aria-hidden', 'true')
        await expect(svg).toHaveAttribute(
            'viewBox',
            source.match(/viewBox="([^"]+)"/)[1],
        )
        await expect(button).toHaveText('')
        assert.equal(
            (await svg.boundingBox()).width,
            { sm: 16, md: 20, lg: 24 }[size],
        )
    }
    await assertAccessible(page)
})

test('`Icon` shows its fallback until the pack loads and scopes shared SVG IDs to each instance', async (context) => {
    const root = mkdtempSync(join(tmpdir(), 'filament-icon-'))
    context.after(() => rmSync(root, { recursive: true, force: true }))
    const body = `<defs><linearGradient id="svgIDa"/><circle id='shape' r="5"/></defs><use href="#shape" fill="url(#svgIDa)"/>`
    writeFileSync(
        join(root, 'mark.svg'),
        `<svg viewBox="0 0 16 16">${body}</svg>`,
    )
    const { index, modules } = iconModules(root, [], {
        brand: root,
        logos: { icons: { first: { body }, second: { body } } },
    })
    const bundle = await build({
        stdin: {
            resolveDir: resolve('ui'),
            loader: 'tsx',
            contents: `import { createRoot } from 'react-dom/client'
                import { Icon } from './react/icon'
                createRoot(document.querySelector('main')).render(<>
                    <Icon name="logos-first" fallback="Logo" />
                    <Icon name="logos-second" />
                    <Icon name="brand-mark" />
                    <Icon name="brand-mark" />
                </>)`,
        },
        plugins: [
            {
                name: 'filament-icons',
                setup(builder) {
                    builder.onLoad({ filter: /custom-icons\.ts$/ }, () => ({
                        contents: index,
                    }))
                    builder.onResolve(
                        { filter: /^virtual:filament/ },
                        ({ path }) => ({ path, namespace: 'icons' }),
                    )
                    builder.onLoad(
                        { filter: /.*/, namespace: 'icons' },
                        ({ path }) => ({ contents: modules.get(path) }),
                    )
                },
            },
        ],
        outdir: root,
        format: 'esm',
        splitting: true,
        jsx: 'automatic',
        write: false,
        bundle: true,
    })
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage()
    const ready = Promise.withResolvers()
    context.after(() => ready.resolve())
    await page.route('http://filament.test/**', async (route) => {
        const file = new URL(route.request().url()).pathname.slice(1)
        if (!file)
            return route.fulfill({
                contentType: 'text/html',
                body: '<main></main><script type="module" src="/stdin.js"></script>',
            })
        const source = bundle.outputFiles.find(
            (output) => output.path === join(root, file),
        ).text
        if (source.includes('svgIDa')) await ready.promise
        return route.fulfill({ contentType: 'text/javascript', body: source })
    })
    await page.goto('http://filament.test/', { waitUntil: 'commit' })
    await expect(page.getByText('Logo')).toBeVisible()
    await expect(page.locator('main > svg')).toHaveCount(3)
    ready.resolve()
    await expect(page.locator('use')).toHaveCount(4)
    await expect(page.getByText('Logo')).toHaveCount(0)
    const ids = await page.locator('main > svg').evaluateAll((icons) =>
        icons.map((icon) => {
            const shape = icon.querySelector('circle').id
            const gradient = icon.querySelector('linearGradient').id
            const use = icon.querySelector('use')
            return {
                shape,
                gradient,
                fill: use.getAttribute('fill'),
                href: use.getAttribute('href'),
            }
        }),
    )
    assert.equal(new Set(ids.map(({ gradient }) => gradient)).size, 4)
    assert.equal(new Set(ids.map(({ shape }) => shape)).size, 4)
    for (const { shape, gradient, fill, href } of ids) {
        assert.equal(fill, `url(#${gradient})`)
        assert.equal(href, `#${shape}`)
    }
})

test('`Icon` uses the icon its alias names in the panel, and its own name otherwise', async (context) => {
    const root = mkdtempSync(join(tmpdir(), 'filament-icon-alias-'))
    context.after(() => rmSync(root, { recursive: true, force: true }))
    const bundle = await build({
        stdin: {
            resolveDir: resolve('ui'),
            loader: 'tsx',
            contents: `import { createRoot } from 'react-dom/client'
                import { Icon, IconAliasesContext } from './react/icon'
                createRoot(document.querySelector('main')).render(<>
                    <Icon alias="modal.close-button" name="heroicon-m-x-mark" />
                    <IconAliasesContext.Provider value={{ 'modal.close-button': 'heroicon-m-chevron-down' }}>
                        <Icon alias="modal.close-button" name="heroicon-m-x-mark" />
                        <Icon alias="section.collapse-button" name="heroicon-m-x-mark" />
                        <Icon alias="constructor" name="heroicon-m-x-mark" />
                    </IconAliasesContext.Provider>
                </>)`,
        },
        nodePaths: [resolve('laravel-php/demo/node_modules')],
        outdir: root,
        format: 'esm',
        splitting: true,
        jsx: 'automatic',
        write: false,
        bundle: true,
    })
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage()
    await page.route('http://filament.test/**', async (route) => {
        const file = new URL(route.request().url()).pathname.slice(1)
        if (!file)
            return route.fulfill({
                contentType: 'text/html',
                body: '<main></main><script type="module" src="/stdin.js"></script>',
            })
        return route.fulfill({
            contentType: 'text/javascript',
            body: bundle.outputFiles.find(
                (output) => output.path === join(root, file),
            ).text,
        })
    })
    await page.goto('http://filament.test/')
    const paths = page.locator('main > svg path:first-child')
    await expect(paths).toHaveCount(4)
    const artwork = (file) =>
        readFileSync(
            `ui/node_modules/heroicons/20/solid/${file}.svg`,
            'utf8',
        ).match(/ d="([^"]+)"/)[1]

    assert.deepEqual(
        await paths.evaluateAll((icons) =>
            icons.map((icon) => icon.getAttribute('d')),
        ),
        [
            artwork('x-mark'),
            artwork('chevron-down'),
            artwork('x-mark'),
            artwork('x-mark'),
        ],
    )
})
