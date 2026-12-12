import { build } from 'esbuild'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

import filament from '../../vite-plugin/index.js'

test('shared colors preserve authored surfaces and pairs, measure palettes and fall back without modern color functions', async (context) => {
    const dependencies = resolve('laravel-go/demo/node_modules')
    const [plugin] = filament({ path: resolve('ui') })
    plugin.config({ root: resolve('laravel-go/demo') })
    await plugin.configResolved()
    const bundle = await build({
        entryPoints: ['ui/tests/browser/fixtures/colors.tsx'],
        outfile: 'colors.js',
        bundle: true,
        write: false,
        jsx: 'automatic',
        nodePaths: [dependencies],
        alias: {
            '@filament-hq/ui/theme.css': resolve(
                dependencies,
                '@filament-hq/ui/core/theme.css',
            ),
            react: resolve(dependencies, 'react'),
            'react-dom': resolve(dependencies, 'react-dom'),
        },
        define: { 'process.env.NODE_ENV': '"development"' },
    })
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage()
    await page.setContent(
        '<!doctype html><html lang="en"><title>Shared colors</title><body><div id="root"></div></body></html>',
    )
    await page.addStyleTag({
        content: bundle.outputFiles.find((file) => file.path.endsWith('.css'))
            .text,
    })
    await page.addStyleTag({
        content: readFileSync('ui/tests/browser/fixtures/colors.css', 'utf8'),
    })
    await page.evaluate(() => {
        window.colorWork = {
            readbacks: 0,
            observers: 0,
            containmentChecks: 0,
            appends: 0,
            surfaceReads: 0,
        }
        const getProperty = Reflect.get(
            CSSStyleDeclaration.prototype,
            'getPropertyValue',
        )
        CSSStyleDeclaration.prototype.getPropertyValue = function (property) {
            if (property === '--fi-color-surface')
                window.colorWork.surfaceReads++
            return getProperty.call(this, property)
        }
        const append = Reflect.get(Element.prototype, 'append')
        Element.prototype.append = function (...nodes) {
            window.colorWork.appends++
            return append.apply(this, nodes)
        }
        const contains = Reflect.get(Node.prototype, 'contains')
        Node.prototype.contains = function (element) {
            window.colorWork.containmentChecks++
            return contains.call(this, element)
        }
        const read = Reflect.get(
            CanvasRenderingContext2D.prototype,
            'getImageData',
        )
        CanvasRenderingContext2D.prototype.getImageData = function (
            ...parameters
        ) {
            window.colorWork.readbacks++
            return read.apply(this, parameters)
        }
        const Observer = window.MutationObserver
        window.MutationObserver = class extends Observer {
            constructor(callback) {
                super(callback)
                window.colorWork.observers++
            }
        }
    })
    await page.addScriptTag({
        content: bundle.outputFiles.find((file) => file.path.endsWith('.js'))
            .text,
    })
    const navy = page.getByText('Navy stays navy', { exact: true })
    const authored = page.getByText('Authored low contrast', { exact: true })
    const measured = page.getByText('Measured brand text', { exact: true })
    const neutral = page.getByText('Checked neutral label', { exact: true })
    const gray = page.getByRole('button', { name: 'Exact gray' })
    for (const name of ['Conflicting background', 'Conflicting label']) {
        await expect(page.getByRole('button', { name })).toHaveAttribute(
            'data-color-diagnostic',
            'self-dependent-color',
        )
    }
    const aliased = page.getByRole('button', { name: 'Aliased fill' })
    await expect(aliased).toHaveCSS('color', 'rgb(0, 0, 0)')
    await expect(aliased).toHaveCSS('background-color', 'oklch(1 0 0)')
    for (let change = 0; change < 2; change++) {
        await aliased.evaluate((element) =>
            element.parentElement.classList.toggle('updated'),
        )
        await expect(aliased).toHaveCSS('background-color', 'oklch(1 0 0)')
        await expect(aliased).toHaveCSS('color', 'rgb(0, 0, 0)')
    }
    await expect(gray).toHaveCSS('color', 'rgb(0, 0, 0)')
    await gray.hover()
    await expect(gray).toHaveCSS('background-color', 'rgb(119, 119, 119)')
    await expect(gray).not.toHaveAttribute('data-color-diagnostic')
    await expect(page.getByText('Rounded alpha')).toHaveCSS(
        'color',
        'rgb(0, 0, 0)',
    )
    await expect(page.getByText('Inherited ink')).toHaveAttribute(
        'data-color-diagnostic',
        'authored-contrast-below-aa',
    )
    const stable = page.getByText('Stable palette')
    await expect(stable).toHaveCSS('color', 'rgb(255, 255, 255)')
    for (let change = 0; change < 2; change++) {
        await stable.evaluate((element) =>
            element.parentElement.classList.toggle('updated'),
        )
        await expect(stable).toHaveCSS('background-color', 'rgb(0, 0, 0)')
    }
    await expect(page.getByText('Circular map')).toHaveAttribute(
        'data-color-diagnostic',
        /^invalid-map:/,
    )
    await expect(page.getByText('Dependent surface')).toHaveAttribute(
        'data-color-diagnostic',
        'self-dependent-color',
    )
    const label = page.getByText('Authored label on black')
    await expect(label).toHaveCSS('background-color', 'rgb(0, 0, 0)')
    await expect(label).not.toHaveAttribute('data-color-diagnostic')
    await page.getByRole('button', { name: 'Update inline color' }).click()
    await expect(label).toHaveCSS('color', 'rgb(255, 255, 255)')
    await page.getByRole('button', { name: 'Release map' }).click()
    await expect(label).toHaveCSS('color', 'rgb(255, 0, 0)')
    await expect(label).toHaveCSS('background-color', 'rgba(0, 0, 0, 0)')
    await expect(
        page.getByText('Nested surface label', { exact: true }),
    ).toHaveCSS('color', 'rgb(219, 234, 254)')
    for (const fallback of [false, true]) {
        await page.evaluate(
            (fallback) =>
                document.documentElement.toggleAttribute(
                    'data-fallback',
                    fallback,
                ),
            fallback,
        )
        for (const dark of [false, true]) {
            await page.evaluate(
                (dark) =>
                    document.documentElement.classList.toggle('dark', dark),
                dark,
            )
            await expect(navy).toHaveCSS('background-color', 'rgb(28, 57, 142)')
            await expect(navy).toHaveCSS('color', 'rgb(255, 255, 255)')
            await expect(authored).toHaveCSS(
                'color',
                dark ? 'rgb(34, 34, 34)' : 'rgb(238, 238, 238)',
            )
            await expect(authored).toHaveAttribute(
                'data-color-diagnostic',
                'authored-contrast-below-aa',
            )
            await expect(neutral).toHaveCSS('color', 'rgb(0, 0, 0)')
            await expect(measured).toHaveCSS(
                'color',
                dark
                    ? 'rgb(59, 130, 246)'
                    : fallback
                      ? 'rgb(30, 58, 138)'
                      : 'rgb(28, 57, 142)',
            )
            // Independent WCAG computation from actual browser colors.
            for (const element of [
                navy,
                measured,
                neutral,
                page.getByText('Composited label', { exact: true }),
                authored,
            ]) {
                const ratio = await element.evaluate((element) => {
                    const canvas = document.createElement('canvas')
                    canvas.width = canvas.height = 1
                    const context = canvas.getContext('2d')
                    const rgba = (value) => {
                        context.clearRect(0, 0, 1, 1)
                        context.fillStyle = value
                        context.fillRect(0, 0, 1, 1)
                        return [...context.getImageData(0, 0, 1, 1).data]
                    }
                    const over = (color, base) =>
                        color
                            .slice(0, 3)
                            .map(
                                (value, index) =>
                                    (value * color[3]) / 255 +
                                    base[index] * (1 - color[3] / 255),
                            )
                    const styles = getComputedStyle(element)
                    const surface = rgba(
                        getComputedStyle(
                            element.parentElement,
                        ).getPropertyValue('--fi-color-surface'),
                    )
                    const background = over(
                        rgba(styles.backgroundColor),
                        surface,
                    )
                    const foreground = over(rgba(styles.color), background)
                    const luminance = (color) =>
                        color
                            .map((value) => value / 255)
                            .map((value) =>
                                value <= 0.04045
                                    ? value / 12.92
                                    : Math.pow((value + 0.055) / 1.055, 2.4),
                            )
                            .reduce(
                                (total, value, index) =>
                                    total +
                                    value * [0.2126, 0.7152, 0.0722][index],
                                0,
                            )
                    const first = luminance(foreground),
                        second = luminance(background)
                    return (
                        (Math.max(first, second) + 0.05) /
                        (Math.min(first, second) + 0.05)
                    )
                })
                assert.ok(
                    element === authored ? ratio < 4.5 : ratio >= 4.5,
                    `Unexpected rendered contrast ${ratio}`,
                )
                context.diagnostic(
                    `${await element.textContent()}: ${dark ? 'dark' : 'light'}, ${fallback ? 'sRGB fallback' : 'enhanced'} ${ratio.toFixed(5)}:1`,
                )
            }
        }
    }
    await expect(
        page.getByText('Missing token', { exact: true }),
    ).toHaveAttribute('data-color-diagnostic', 'missing-or-unsupported-css')
    const unknown = page.getByText('Unknown color', { exact: true })
    await expect(unknown).toHaveAttribute(
        'data-color-diagnostic',
        'missing-or-unsupported-css',
    )
    await unknown.evaluate((element) =>
        element.parentElement.style.setProperty('--unknown', '#deface'),
    )
    await expect(unknown).toHaveCSS('color', 'rgb(222, 250, 206)')
    await expect(unknown).not.toHaveAttribute('data-color-diagnostic')
    await authored.evaluate((element) =>
        element.parentElement.style.setProperty('--authored-dark', '#eeeeee'),
    )
    await expect(authored).toHaveCSS('color', 'rgb(238, 238, 238)')
    await expect(authored).not.toHaveAttribute('data-color-diagnostic')
    const alpha = page.getByText('Composited label', { exact: true })
    for (const element of [navy, alpha, measured]) {
        await element.evaluate((element) =>
            element.parentElement.style.setProperty(
                '--fi-color-surface',
                'transparent',
            ),
        )
    }
    for (const element of [alpha, measured]) {
        await expect(element).toHaveAttribute(
            'data-color-diagnostic',
            'missing-or-unsupported-surface',
        )
    }
    await expect(navy).not.toHaveAttribute('data-color-diagnostic')
    await expect(navy).toHaveCSS('background-color', 'rgb(28, 57, 142)')
    await expect(navy).toHaveCSS('color', 'rgb(255, 255, 255)')
    for (const element of [navy, alpha, measured]) {
        await element.evaluate((element) =>
            element.parentElement.style.removeProperty('--fi-color-surface'),
        )
        await expect(element).not.toHaveAttribute('data-color-diagnostic')
    }
    await expect(page.locator('script')).toHaveCount(1)
    assert.equal(await navy.getAttribute('role'), null)
    assert.equal(await navy.getAttribute('tabindex'), null)
    const dynamic = page.getByText('Dynamic label', { exact: true })
    const contextualFirst = page.getByRole('img', {
        name: 'First contextual label',
    })
    const contextualSecond = page.getByRole('img', {
        name: 'Second contextual label',
    })
    await expect(contextualFirst).toHaveCSS(
        'background-color',
        'rgb(77, 77, 255)',
    )
    await expect(contextualSecond).toHaveCSS(
        'background-color',
        'rgb(255, 77, 77)',
    )
    await expect(dynamic).toHaveCSS('font-size', '18px')
    await expect(dynamic).toHaveCSS('font-weight', '700')
    await page.getByRole('button', { name: 'Toggle badge' }).click()
    await expect(dynamic).toHaveCSS('color', 'rgb(28, 57, 142)')
    await expect(dynamic).toHaveAttribute(
        'data-color-diagnostic',
        'authored-contrast-below-aa',
    )
    await expect(contextualFirst).toHaveCSS(
        'background-color',
        'rgb(77, 77, 255)',
    )
    await contextualFirst.evaluate(
        (element) => (element.parentElement.style.color = '#00ff00'),
    )
    await expect(contextualFirst).toHaveCSS(
        'background-color',
        'rgb(77, 255, 77)',
    )
    await expect(contextualSecond).toHaveCSS(
        'background-color',
        'rgb(255, 77, 77)',
    )
    await page.getByRole('button', { name: 'Toggle badge' }).click()
    await expect(dynamic).toHaveCSS('background-color', 'rgb(28, 57, 142)')
    await expect(dynamic).not.toHaveAttribute('data-color-diagnostic')
    await expect(contextualFirst).toHaveCSS(
        'background-color',
        'rgb(77, 255, 77)',
    )
    await expect(dynamic).toHaveCSS('font-size', '18px')
    await page.getByRole('button', { name: 'Change color' }).click()
    await expect(page.getByText('Dynamic label', { exact: true })).toHaveCSS(
        'background-color',
        'rgb(128, 128, 128)',
    )
    await page.getByRole('button', { name: 'Clear color' }).click()
    await expect(dynamic).toHaveCSS('background-color', 'rgb(9, 9, 11)')
    const requests = []
    page.on('request', (request) => requests.push(request.url()))
    const expression = page.getByText('Expression label', { exact: true })
    await page.getByLabel('Expression color').fill('insufficient')
    await expect(expression).toHaveCSS('background-color', 'rgb(128, 128, 128)')
    await page.getByLabel('Expression color').clear()
    await expect(expression).toHaveCSS('background-color', 'rgb(9, 9, 11)')
    await page.getByLabel('Expression color').fill('unknown')
    await expect(expression).toHaveAttribute(
        'data-color-diagnostic',
        'missing-or-unsupported-css',
    )
    await page.getByLabel('Expression color').fill('navy')
    await expect(expression).toHaveCSS('background-color', 'rgb(28, 57, 142)')
    await expect(expression).not.toHaveAttribute('data-color-diagnostic')
    assert.deepEqual(requests, [])

    await page.evaluate(() => document.documentElement.classList.remove('dark'))
    const preferred = page.getByText('Preferred treatment', { exact: true })
    const scoped = page.getByText('Scoped treatment', { exact: true })
    await expect(preferred).toHaveCSS('background-color', 'rgb(219, 234, 254)')
    await expect(preferred).toHaveCSS('color', 'rgb(30, 58, 138)')
    await expect(preferred).toHaveCSS('outline-color', 'rgb(59, 130, 246)')
    await expect(scoped).toHaveCSS('background-color', 'rgb(255, 240, 220)')
    await expect(scoped).toHaveCSS('color', 'rgb(70, 30, 0)')
    await scoped.evaluate((element) =>
        element.style.setProperty('--brand-900', '#003200'),
    )
    await expect(scoped).toHaveCSS('color', 'rgb(0, 50, 0)')
    await expect(preferred).toHaveCSS('color', 'rgb(30, 58, 138)')
    const before = await page.evaluate(() => ({ ...window.colorWork }))
    await page.getByRole('button', { name: 'Toggle repeated labels' }).click()
    const repeated = page.getByRole('article', { name: 'Repeated labels' })
    await expect(repeated.getByText('Customer 199', { exact: true })).toHaveCSS(
        'background-color',
        'rgb(219, 234, 254)',
    )
    const after = await page.evaluate(() => ({ ...window.colorWork }))
    assert.equal(
        after.surfaceReads,
        before.surfaceReads,
        'opaque badges need no container surface',
    )
    assert.equal(
        after.readbacks,
        before.readbacks,
        'repeated palette values should reuse browser measurements',
    )
    assert.equal(
        after.observers,
        before.observers,
        'repeated cells should share the existing observer',
    )
    const containmentChecks = await page.evaluate(
        () => window.colorWork.containmentChecks,
    )
    await page.getByRole('button', { name: 'Toggle label size' }).click()
    await expect(repeated.getByText('Customer 199', { exact: true })).toHaveCSS(
        'font-size',
        '18px',
    )
    assert.ok(
        (await page.evaluate(() => window.colorWork.containmentChecks)) -
            containmentChecks <
            2000,
        'batched row changes must not scan every changed row for every cell',
    )
    const mixedBefore = await page.evaluate(() => window.colorWork)
    await repeated.evaluate((element) =>
        element.style.setProperty(
            '--brand-100',
            'color-mix(in srgb, #ffffff 70%, #000000)',
        ),
    )
    await expect(repeated.getByText('Customer 199', { exact: true })).toHaveCSS(
        'background-color',
        'rgb(179, 179, 179)',
    )
    const mixedAfter = await page.evaluate(() => window.colorWork)
    assert.ok(
        mixedAfter.readbacks - mixedBefore.readbacks <= 1 &&
            mixedAfter.appends - mixedBefore.appends <= 1,
        'absolute color expressions should share browser resolution across repeated cells',
    )
    await page.evaluate(() => document.documentElement.classList.add('dark'))
    await expect(repeated.getByText('Customer 199', { exact: true })).toHaveCSS(
        'background-color',
        'rgb(30, 58, 138)',
    )
    await expect(preferred).toHaveCSS('background-color', 'rgb(30, 58, 138)')
    await expect(
        page.getByText('Nested surface label', { exact: true }),
    ).toHaveCSS('color', 'rgb(30, 58, 138)')
    await page.getByRole('button', { name: 'Toggle examples' }).click()
    await expect(preferred).toHaveCount(0)
    const unmounted = await page.evaluate(() => window.colorWork.readbacks)
    await page.evaluate(() => document.documentElement.classList.remove('dark'))
    assert.equal(
        await page.evaluate(() => window.colorWork.readbacks),
        unmounted,
    )
    await page.getByRole('button', { name: 'Toggle examples' }).click()
    await expect(
        page.getByText('Preferred treatment', { exact: true }),
    ).toHaveCSS('background-color', 'rgb(219, 234, 254)')
    assert.ok(
        (await page.evaluate(() => window.colorWork.readbacks)) > unmounted,
        'remount after the last subscriber leaves starts with a fresh cache',
    )
    await page.emulateMedia({ forcedColors: 'active' })
    await page.getByRole('button', { name: 'Toggle examples' }).click()
    await page.getByRole('button', { name: 'Toggle examples' }).click()
    await contextualSecond.evaluate((element) =>
        element.parentElement.style.setProperty('--brand-500', '#3b82f6'),
    )
    await expect(contextualSecond).toHaveCSS(
        'background-color',
        'rgb(59, 130, 246)',
    )
    await page.emulateMedia({ forcedColors: 'none' })
    await expect(contextualFirst).toHaveCSS(
        'background-color',
        'rgb(77, 77, 255)',
    )
    await expect(contextualSecond).toHaveCSS(
        'background-color',
        'rgb(59, 130, 246)',
    )
})
