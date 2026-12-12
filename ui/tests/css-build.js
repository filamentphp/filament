// Run from an installed demo: `node --test ../../ui/tests/css-build.js`.
import assert from 'node:assert/strict'
import {
    cpSync,
    mkdtempSync,
    readFileSync,
    rmSync,
    writeFileSync,
} from 'node:fs'
import { createRequire } from 'node:module'
import { tmpdir } from 'node:os'
import path from 'node:path'
import { test } from 'node:test'
import { fileURLToPath, pathToFileURL } from 'node:url'
import { chromium } from 'playwright'

import filament from '../vite-plugin/index.js'

test('CSS entry points compile independently and share runtime Tailwind foundations', async (context) => {
    const root = process.cwd()
    const source = fileURLToPath(new URL('../', import.meta.url))
    const require = createRequire(path.join(root, 'package.json'))
    const { compile } = await import(
        pathToFileURL(require.resolve('@tailwindcss/node')).href
    )
    const [plugin] = filament({ path: source })

    plugin.config({ root })
    await plugin.configResolved()

    for (const entry of ['components', 'theme']) {
        const css = readFileSync(
            path.join(
                root,
                'node_modules/@filament-hq/ui/core',
                `${entry}.css`,
            ),
            'utf8',
        )

        assert.doesNotMatch(css, /@(apply|theme|reference)\b/)
        assert.match(css, /\[data-slot\]\[hidden\]/)
        assert.doesNotMatch(css, /--spacing\s*:/)
    }

    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage()

    for (const prefix of ['', 'tw']) {
        const compiler = await compile(
            `@layer ui-sdk, theme, base, filament, components, utilities;
            @import 'tailwindcss' ${prefix ? `prefix(${prefix})` : ''} source(none);
            @import '@filament-hq/ui/components.css';
            @theme static { --spacing: 0.375rem; --radius-md: 0.5rem; --text-sm: 1rem; --font-weight-medium: 550; }
            .application { @apply ${prefix ? `${prefix}:` : ''}gap-6; }`,
            { base: root, onDependency() {} },
        )
        const css = compiler.build([])
        assert.doesNotMatch(css, /@(apply|theme|reference)\b/)
        await page.setContent(`<style>${css}</style>
            <div class="application"></div><div class="fi-sc"></div>
            <button class="fi-btn">Save</button>`)
        const measure = () =>
            page.evaluate(() => ({
                application: getComputedStyle(
                    document.querySelector('.application'),
                ).gap,
                schema: getComputedStyle(document.querySelector('.fi-sc')).gap,
                radius: getComputedStyle(document.querySelector('.fi-btn'))
                    .borderRadius,
                fontSize: getComputedStyle(document.querySelector('.fi-btn'))
                    .fontSize,
                weight: getComputedStyle(document.querySelector('.fi-btn'))
                    .fontWeight,
            }))

        assert.deepEqual(await measure(), {
            application: '36px',
            schema: prefix ? '24px' : '36px',
            radius: prefix ? '6px' : '8px',
            fontSize: prefix ? '14px' : '16px',
            weight: prefix ? '500' : '550',
        })

        if (prefix) {
            await page.addStyleTag({
                content:
                    ':root { --spacing: var(--tw-spacing); --radius-md: var(--tw-radius-md); --text-sm: var(--tw-text-sm); --font-weight-medium: var(--tw-font-weight-medium); }',
            })
            assert.deepEqual(await measure(), {
                application: '36px',
                schema: '36px',
                radius: '8px',
                fontSize: '16px',
                weight: '550',
            })
        }
    }
})

test('scoped theme colors reach selection, focus and errors without component JavaScript', async (context) => {
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage({ reducedMotion: 'reduce' })
    const css = readFileSync(
        'node_modules/@filament-hq/ui/core/components.css',
        'utf8',
    )
    await page.setContent(`<style>${css}</style><style>
        :root { --primary: #123456; --danger: #990033; }
        .fi-color-scope { --primary: #654321; --primary-dark: #eeddaa; --danger-light: #aa0022; }
        </style>
        <div class="fi-topbar-item fi-active"><a class="fi-topbar-item-btn">Projects</a></div>
        <section class="fi-color-scope">
            <button class="fi-select-input-btn" data-open>Draft</button>
            <span class="fi-select-input-option-indicator" data-selected></span>
            <div class="fi-fo-field" data-invalid>
                <div class="fi-input-wrp"><input /></div>
                <p class="fi-fo-field-wrp-error-message">Required</p>
            </div>
        </section>`)
    await page.locator('input').focus()
    for (const dark of [false, true]) {
        const colors = await page.evaluate((dark) => {
            document.documentElement.classList.toggle('dark', dark)
            const style = (selector, pseudo) =>
                getComputedStyle(document.querySelector(selector), pseudo)
            return [
                style('.fi-topbar-item-btn', '::after').backgroundColor,
                style('.fi-select-input-btn').outlineColor,
                style('.fi-select-input-option-indicator').color,
                style('.fi-input-wrp').outlineColor,
                style('.fi-fo-field-wrp-error-message').color,
            ]
        }, dark)
        const primary = dark ? 'rgb(238, 221, 170)' : 'rgb(101, 67, 33)'
        const danger = dark ? 'rgb(153, 0, 51)' : 'rgb(170, 0, 34)'
        assert.deepEqual(colors, [
            'rgb(18, 52, 86)',
            primary,
            primary,
            danger,
            danger,
        ])
    }
})

test('dark controls keep one edge without a highlight inside their ring', async (context) => {
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage({ reducedMotion: 'reduce' })
    const css = readFileSync(
        'node_modules/@filament-hq/ui/core/components.css',
        'utf8',
    )
    await page.setContent(`<style>${css}</style>
        <div class="fi-fo-field"><div class="fi-input-wrp"><input class="fi-input" /></div></div>
        <div class="fi-fo-field"><button class="fi-select-input-btn">Draft</button></div>
        <button class="fi-btn fi-btn-solid" id="solid">Save</button>
        <button class="fi-btn fi-btn-solid fi-btn-secondary" id="secondary">Cancel</button>`)
    const shadows = () =>
        page.evaluate(() =>
            Object.fromEntries(
                [
                    '.fi-input-wrp',
                    '.fi-select-input-btn',
                    '#solid',
                    '#secondary',
                ].map((selector) => [
                    selector,
                    getComputedStyle(document.querySelector(selector))
                        .boxShadow,
                ]),
            ),
        )
    const insets = (shadow) => shadow.match(/inset/g)?.length ?? 0

    // Light controls keep their soft outer elevation.
    for (const shadow of Object.values(await shadows())) {
        assert.match(shadow, /0px 1px 2px/)
    }

    await page.evaluate(() => document.documentElement.classList.add('dark'))
    const dark = await shadows()
    assert.equal(insets(dark['.fi-input-wrp']), 0)
    assert.equal(insets(dark['.fi-select-input-btn']), 0)
    assert.equal(insets(dark['#secondary']), 0)
    // The solid button keeps its own edge treatment, with nothing stacked on it.
    const edge = await page.evaluate(() =>
        getComputedStyle(document.documentElement).getPropertyValue(
            '--fi-button-edge-shadow',
        ),
    )
    assert.ok(insets(edge) > 0)
    assert.equal(insets(dark['#solid']), insets(edge))

    await page.locator('input').focus()
    const focused = await shadows()
    assert.equal(insets(focused['.fi-input-wrp']), 0)
    assert.match(focused['.fi-input-wrp'], /0px 0px 0px 3px/)
})

test('fields in a schema row keep their labels beside their controls when a neighbour is taller', async (context) => {
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage({
        viewport: { width: 1280, height: 600 },
    })
    const css = readFileSync(
        'node_modules/@filament-hq/ui/core/components.css',
        'utf8',
    )
    await page.setContent(`<style>${css}</style>
        <div class="fi-sc" style="--fi-sc-columns: 2">
            <div class="fi-fo-field" id="plain"><label class="fi-fo-field-label">Name</label><div class="fi-input-wrp"><input class="fi-input" /></div></div>
            <div class="fi-fo-field"><label class="fi-fo-field-label">Email</label><div class="fi-input-wrp"><input class="fi-input" /></div><p class="fi-fo-field-wrp-error-message">Enter a complete email address.</p></div>
        </div>`)
    const layout = await page.evaluate(() => {
        const top = (element) => element.getBoundingClientRect().top
        const plain = document.querySelector('#plain')
        const [first, second] = document.querySelectorAll('.fi-input-wrp')

        return {
            controls: [top(first), top(second)],
            gap:
                top(first) -
                plain.querySelector('label').getBoundingClientRect().bottom,
            rowGap: parseFloat(getComputedStyle(plain).rowGap),
        }
    })

    assert.equal(layout.controls[0], layout.controls[1])
    assert.equal(layout.gap, layout.rowGap)
})

test('density varies control and layout roles independently without scaling typography or icons', async (context) => {
    const root = process.cwd()
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage()
    const css = readFileSync(
        path.join(root, 'node_modules/@filament-hq/ui/core/components.css'),
        'utf8',
    )
    await page.setContent(`<style>body { font-family: Georgia; margin: 19px; }</style><style>${css}</style>
        <section class="fi-section"><div class="fi-section-content"><div class="fi-sc">
        <div class="fi-fo-field"><label class="fi-fo-field-label" for="name">Name</label>
        <div class="fi-input-wrp"><input id="name" class="fi-input" value="Adelaide" />
        <button class="fi-input-wrp-reveal-btn"><span class="fi-input-wrp-reveal-btn-icon"></span></button></div></div>
        <button class="fi-btn">Save</button><button class="fi-select-input-btn">Published</button>
        <div class="fi-input-wrp fi-select-input-value-badges-ctn"><span class="fi-badge">Draft<button class="fi-badge-delete-btn">×</button></span><input class="fi-input" /></div>
        <div class="fi-select-input-ctn" style="width: 160px"><button class="fi-select-input-btn"><span class="fi-select-input-value-ctn">A deliberately long selected country name</span></button><button class="fi-select-input-clear-btn"><span class="fi-select-input-clear-btn-icon"></span></button></div>
        </div></div></section>
        <div class="fi-dropdown-panel" style="--anchor-width: 200px; --available-height: 400px"><div class="fi-select-input-options-ctn"><div class="fi-select-input-option">Published</div></div></div>`)
    const measure = () =>
        page.evaluate(() => {
            const style = (selector) =>
                getComputedStyle(document.querySelector(selector))
            const height = (selector) =>
                document.querySelector(selector).getBoundingClientRect().height
            return {
                inputHeight: height('#name'),
                buttonHeight: height('.fi-btn'),
                selectHeight: height('.fi-select-input-btn'),
                multipleHeight: height('.fi-select-input-value-badges-ctn'),
                padding: parseFloat(style('#name').paddingBlockStart),
                schemaGap: parseFloat(style('.fi-sc').gap),
                fieldGap: parseFloat(style('.fi-fo-field').gap),
                sectionPadding: parseFloat(
                    style('.fi-section-content').paddingInlineStart,
                ),
                font: style('#name').fontSize,
                lineHeight: style('#name').lineHeight,
                icon: style('.fi-input-wrp-reveal-btn-icon').width,
                remove: style('.fi-badge-delete-btn').minHeight,
                focusWidth: style('.fi-input-wrp').outlineWidth,
                radius: style('.fi-input-wrp').borderRadius,
                contentLimit: style('.fi-dropdown-panel').maxHeight,
                bodyMargin: style('body').margin,
                bodyFont: style('body').fontFamily,
            }
        })

    for (const control of [0.5, 0.75, 1, 1.25, 1.5]) {
        for (const layout of [0.5, 0.75, 1, 1.25, 1.5]) {
            await page.evaluate(
                ({ control, layout }) => {
                    document.documentElement.style.setProperty(
                        '--fi-control-density',
                        control,
                    )
                    document.documentElement.style.setProperty(
                        '--fi-layout-density',
                        layout,
                    )
                },
                { control, layout },
            )
            assert.deepEqual(
                await measure(),
                {
                    inputHeight: 24 + 12 * control,
                    buttonHeight: 24 + 12 * control,
                    selectHeight: 24 + 12 * control,
                    multipleHeight: 24 + 12 * control,
                    padding: 6 * control,
                    schemaGap: 24 * layout,
                    fieldGap: 8 * layout,
                    sectionPadding: 24 * layout,
                    font: '14px',
                    lineHeight: '24px',
                    icon: '20px',
                    remove: '20px',
                    focusWidth: '1px',
                    radius: '6px',
                    contentLimit: '240px',
                    bodyMargin: '19px',
                    bodyFont: 'Georgia',
                },
                `control=${control}, layout=${layout}`,
            )
        }
    }

    for (const direction of ['ltr', 'rtl']) {
        await page.evaluate((direction) => {
            document.documentElement.dir = direction
            document.documentElement.style.setProperty(
                '--fi-control-density',
                '0.5',
            )
        }, direction)
        const clearance = await page.evaluate(() => {
            const value = document
                .querySelector('.fi-select-input-value-ctn')
                .getBoundingClientRect()
            const clear = document
                .querySelector('.fi-select-input-clear-btn')
                .getBoundingClientRect()
            return document.documentElement.dir === 'rtl'
                ? value.left - clear.right
                : clear.left - value.right
        })
        assert.ok(
            clearance >= 0,
            `${direction}: selected value overlaps clear action by ${-clearance}px`,
        )
    }

    for (const [spacing, control, expectedHeight] of [
        ['0.375rem', 0.5, 45],
        ['0.375rem', 1.5, 63],
        ['0.125rem', 0.5, 28],
    ]) {
        await page.evaluate(
            ({ spacing, control }) => {
                document.documentElement.style.setProperty('--spacing', spacing)
                document.documentElement.style.setProperty(
                    '--fi-control-density',
                    control,
                )
            },
            { spacing, control },
        )
        const state = await measure()
        assert.deepEqual(
            [
                state.inputHeight,
                state.buttonHeight,
                state.selectHeight,
                state.multipleHeight,
            ],
            Array(4).fill(expectedHeight),
            `spacing=${spacing}, density=${control}`,
        )
    }

    await page.locator('#name').focus()
    assert.equal(
        await page
            .locator('.fi-input-wrp')
            .first()
            .evaluate((element) => getComputedStyle(element).outlineWidth),
        '1px',
    )
    await page.emulateMedia({ reducedMotion: 'reduce' })
    assert.ok(
        await page.locator('.fi-btn').evaluate((element) =>
            getComputedStyle(element)
                .transitionDuration.split(', ')
                .every((duration) => duration === '0s'),
        ),
    )

    const touch = await browser.newContext({
        hasTouch: true,
        isMobile: true,
        viewport: { width: 390, height: 844 },
    })
    context.after(() => touch.close())
    const touchPage = await touch.newPage()
    await touchPage.setContent(
        `<style>${css}</style><style>:root { --fi-control-density: .5; }</style><input class="fi-input" /><button class="fi-btn">Save</button><div class="fi-select-input-option">Published</div>`,
    )
    assert.ok(
        await touchPage.evaluate(() => matchMedia('(pointer: coarse)').matches),
    )
    for (const selector of [
        '.fi-input',
        '.fi-btn',
        '.fi-select-input-option',
    ]) {
        assert.ok(
            await touchPage
                .locator(selector)
                .evaluate(
                    (element) => element.getBoundingClientRect().height >= 44,
                ),
            selector,
        )
    }
})

test('a failed CSS update preserves both served entries and a valid update recovers', async () => {
    const root = process.cwd()
    const source = fileURLToPath(new URL('../', import.meta.url))
    const directory = mkdtempSync(path.join(tmpdir(), 'filament-css-'))
    const entries = ['components.css', 'theme.css'].map((file) =>
        path.join(root, 'node_modules/@filament-hq/ui/core', file),
    )
    const readEntries = () => entries.map((file) => readFileSync(file, 'utf8'))
    const [original] = filament({ path: source })

    try {
        for (const file of ['core', 'react', 'package.json']) {
            cpSync(path.join(source, file), path.join(directory, file), {
                recursive: true,
            })
        }

        const [plugin] = filament({ path: directory })
        plugin.config({ root })
        await plugin.configResolved()
        const before = readEntries()
        const handlers = {}
        const errors = []

        plugin.configureServer({
            config: { logger: { error: (error) => errors.push(error) } },
            moduleGraph: { getModulesByFile: () => undefined },
            watcher: {
                add() {},
                on: (event, handler) => (handlers[event] = handler),
            },
        })

        const component = path.join(directory, 'core/section.css')
        const valid = readFileSync(component, 'utf8')
        writeFileSync(
            component,
            `${valid}\n.invalid { @apply filament-unknown-utility; }`,
        )
        // An application's save must not trigger compilation of Filament's invalid source.
        await handlers.change(path.join(root, 'resources/css/app.css'))
        assert.equal(errors.length, 0)
        assert.deepEqual(readEntries(), before)

        const failedUpdate = handlers.change(component)
        assert.deepEqual(readEntries(), before)
        await failedUpdate
        assert.equal(errors.length, 1)
        assert.deepEqual(readEntries(), before)

        writeFileSync(
            component,
            `${valid}\n.fi-section { border-radius: 7px; }`,
        )
        await handlers.change(component)
        const after = readEntries()
        assert.ok(after.every((css, index) => css !== before[index]))
        assert.ok(after.every((css) => /border-radius:\s*7px/.test(css)))
        assert.ok(after.every((css) => !/@(apply|theme|reference)\b/.test(css)))
    } finally {
        original.config({ root })
        await original.configResolved()
        rmSync(directory, { recursive: true, force: true })
    }
})
