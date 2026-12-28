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
import { heroiconPath } from './fixtures/icon.mjs'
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
                    trigger: 'iconButton',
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

test('icons handle pending and failed packs and scope shared SVG IDs to each instance', async (context) => {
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
                import { SchemaIcon } from './react/schema-icon'
                createRoot(document.querySelector('main')).render(<>
                    <Icon name="logos-first" fallback="Logo" />
                    <Icon name="logos-second" />
                    <Icon name="brand-mark" />
                    <Icon name="brand-mark" />
                    <SchemaIcon icon="heroicon-clock" color="primary" tooltip="Pending" />
                    <button>Next</button>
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
    const clock = heroiconPath('20/solid/clock')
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
        if (source.includes(clock)) {
            await ready.promise
            return route.abort()
        }
        if (source.includes('svgIDa')) await ready.promise
        return route.fulfill({ contentType: 'text/javascript', body: source })
    })
    await page.goto('http://filament.test/', { waitUntil: 'commit' })
    await expect(page.getByText('Logo')).toBeVisible()
    await expect(page.locator('main > svg')).toHaveCount(3)
    await addTheme(page)
    const pending = page.getByRole('img', { name: 'Pending' })
    await expect(pending.locator('svg')).toBeVisible()

    ready.resolve()
    await expect(page.locator('use')).toHaveCount(4)
    await expect(page.getByText('Logo')).toHaveCount(0)
    await expect(page.locator('.fi-sc-icon svg')).toHaveCount(0)
    await page.keyboard.press('Tab')
    await expect(page.getByRole('button', { name: 'Next' })).toBeFocused()
    await expect(pending).toHaveCount(0)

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

test('`Icon` draws the build’s alias replacements, defaults and bundled icons without loading a pack', async (context) => {
    const root = mkdtempSync(join(tmpdir(), 'filament-icon-alias-'))
    context.after(() => rmSync(root, { recursive: true, force: true }))
    writeFileSync(
        join(root, 'chevron-up.svg'),
        '<svg viewBox="0 0 16 16"><path d="M2 10l6-6 6 6" /></svg>',
    )
    const { index, modules } = iconModules(
        root,
        [],
        {
            brand: root,
            fi: { icons: { 'o-lead': { body: '<path d="M4 8h8" />' } } },
        },
        {
            ui: resolve('ui'),
            aliases: {
                'modal.close-button': 'heroicon-o-x-circle',
                'forms::components.rich-editor.toolbar.h4': 'heroicon-m-h1',
            },
            bundled: ['brand-chevron-up'],
        },
    )
    assert.doesNotMatch(index, /"fi-o-h4":/)
    const bundle = await build({
        stdin: {
            resolveDir: resolve('ui'),
            loader: 'tsx',
            contents: `import { createRoot } from 'react-dom/client'
                import { Icon } from './react/icon'
                createRoot(document.querySelector('main')).render(<>
                    <Icon alias="modal.close-button" />
                    <Icon alias="section.collapse-button" />
                    <Icon name="section.collapse-button" />
                    <Icon name="brand-chevron-up" />
                    <Icon alias="forms::components.rich-editor.toolbar.h4" />
                    <Icon alias="forms::components.rich-editor.toolbar.lead" />
                    <Icon alias="forms::components.rich-editor.toolbar.paragraph" />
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
    const packs = []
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
        // Never serve a lazy pack, so every icon must come from the entry.
        if (file !== 'stdin.js' && /\bicons = \{/.test(source)) {
            packs.push(file)
            return route.abort()
        }
        return route.fulfill({ contentType: 'text/javascript', body: source })
    })
    await page.goto('http://filament.test/')
    const icons = page.locator('main > svg')
    await expect(icons).toHaveCount(7)

    assert.deepEqual(
        await icons.evaluateAll((elements) =>
            elements.map((icon) =>
                icon.querySelector('path').getAttribute('d'),
            ),
        ),
        [
            heroiconPath('24/outline/x-circle'),
            heroiconPath('20/solid/chevron-down'),
            heroiconPath('20/solid/chevron-down'),
            'M2 10l6-6 6 6',
            heroiconPath('20/solid/h1'),
            'M4 8h8',
            'M13 4v16',
        ],
    )
    assert.deepEqual(packs, [])
})
