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
    await page.addScriptTag({
        content: bundle.outputFiles.find((file) => file.path.endsWith('.js'))
            .text,
    })
    const navy = page.getByText('Navy stays navy', { exact: true })
    const authored = page.getByText('Authored low contrast', { exact: true })
    const measured = page.getByText('Measured brand text', { exact: true })
    const neutral = page.getByText('Checked neutral label', { exact: true })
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
    await expect(
        page.getByText('Unknown color', { exact: true }),
    ).toHaveAttribute('data-color-diagnostic', 'unregistered')
    await authored.evaluate((element) =>
        element.parentElement.style.setProperty('--authored-dark', '#eeeeee'),
    )
    await expect(authored).toHaveCSS('color', 'rgb(238, 238, 238)')
    await expect(authored).not.toHaveAttribute('data-color-diagnostic')
    await navy.evaluate((element) =>
        element.parentElement.style.setProperty(
            '--fi-color-surface',
            'transparent',
        ),
    )
    await expect(navy).toHaveAttribute(
        'data-color-diagnostic',
        'missing-or-unsupported-surface',
    )
    await expect(navy).toHaveCSS('background-color', 'rgb(28, 57, 142)')
    await navy.evaluate((element) =>
        element.parentElement.style.removeProperty('--fi-color-surface'),
    )
    await expect(navy).not.toHaveAttribute('data-color-diagnostic')
    await expect(page.locator('script')).toHaveCount(1)
    assert.equal(await navy.getAttribute('role'), null)
    assert.equal(await navy.getAttribute('tabindex'), null)
    const dynamic = page.getByText('Dynamic label', { exact: true })
    await expect(dynamic).toHaveCSS('font-size', '18px')
    await expect(dynamic).toHaveCSS('font-weight', '700')
    await page.getByRole('button', { name: 'Toggle badge' }).click()
    await expect(dynamic).toHaveCSS('color', 'rgb(28, 57, 142)')
    await page.getByRole('button', { name: 'Toggle badge' }).click()
    await expect(dynamic).toHaveCSS('background-color', 'rgb(28, 57, 142)')
    await expect(dynamic).toHaveCSS('font-size', '18px')
    await page.getByRole('button', { name: 'Change color' }).click()
    await expect(page.getByText('Dynamic label', { exact: true })).toHaveCSS(
        'background-color',
        'rgb(128, 128, 128)',
    )
    await page.getByRole('button', { name: 'Clear color' }).click()
    await expect(
        page.getByText('Dynamic label', { exact: true }),
    ).not.toHaveAttribute('style', /background-color/)
    const requests = []
    page.on('request', (request) => requests.push(request.url()))
    const expression = page.getByText('Expression label', { exact: true })
    await page.getByLabel('Expression color').fill('insufficient')
    await expect(expression).toHaveCSS('background-color', 'rgb(128, 128, 128)')
    await page.getByLabel('Expression color').fill('unknown')
    await expect(expression).toHaveAttribute(
        'data-color-diagnostic',
        'unregistered',
    )
    await page.getByLabel('Expression color').fill('navy')
    await expect(expression).toHaveCSS('background-color', 'rgb(28, 57, 142)')
    await expect(expression).not.toHaveAttribute('data-color-diagnostic')
    assert.deepEqual(requests, [])
})
