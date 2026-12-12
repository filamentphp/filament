import { build } from 'esbuild'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

test('buttons and badges preserve authored colors, prefer complete palette treatments and retain action semantics', async (context) => {
    const dependencies = resolve('laravel-go/demo/node_modules')
    const bundle = await build({
        entryPoints: ['ui/tests/browser/fixtures/buttons-badges.tsx'],
        outfile: 'preview.js',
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
    await page.emulateMedia({ reducedMotion: 'reduce' })
    const errors = []
    page.on('pageerror', (error) => errors.push(error.message))
    await page.setContent(
        '<!doctype html><html lang="en"><title>Buttons and badges</title><body><div id="root"></div></body></html>',
    )
    await page.addStyleTag({
        content: bundle.outputFiles.find((file) => file.path.endsWith('.css'))
            .text,
    })
    await page.addStyleTag({
        content: readFileSync(
            'ui/tests/browser/fixtures/buttons-badges.css',
            'utf8',
        ),
    })
    await page.addScriptTag({
        content: bundle.outputFiles.find((file) => file.path.endsWith('.js'))
            .text,
    })
    const ocean = page.locator('[data-color-row="ocean"]')
    const navy = page.locator('[data-color-row="navy"]')
    const orchid = page.locator('[data-color-row="orchid"]')
    const brand = page.locator('[data-color-row="brand"]')
    await brand.evaluate((element) =>
        element.style.setProperty('--color-indigo-50', '#edf1ff'),
    )
    for (const dark of [false, true]) {
        if (dark)
            await page
                .getByRole('button', { name: 'Dark mode', exact: true })
                .click()
        await expect(
            page.locator('[data-color-row="primary"] button').first(),
        ).toHaveCSS(
            'background-color',
            dark ? 'rgb(28, 57, 142)' : 'rgb(21, 93, 252)',
        )
        await expect(brand.locator('.fi-badge')).toHaveCSS(
            'background-color',
            dark ? 'rgb(30, 26, 77)' : 'rgb(237, 241, 255)',
        )
        await expect(
            page
                .locator('[data-color-row="danger"]')
                .getByRole('button')
                .first(),
        ).toHaveCSS(
            'background-color',
            dark ? 'rgb(130, 24, 26)' : 'rgb(231, 0, 11)',
        )
        if (!dark)
            await expect(
                page
                    .locator('[data-color-row="danger"]')
                    .getByRole('button')
                    .first(),
            ).toHaveCSS('color', 'rgb(255, 255, 255)')
        await expect(ocean.getByRole('button').first()).toHaveCSS(
            'background-color',
            dark ? 'rgb(12, 74, 110)' : 'rgb(14, 165, 233)',
        )
        await expect(ocean.getByRole('button').first()).toHaveCSS(
            'color',
            dark ? 'rgb(240, 249, 255)' : 'rgb(8, 47, 73)',
        )
        await expect(
            page
                .locator('[data-color-row="copper"]')
                .getByRole('button')
                .first(),
        ).toHaveCSS(
            'background-color',
            dark ? 'rgb(67, 20, 7)' : 'rgb(154, 52, 18)',
        )
        await expect(
            page
                .locator('[data-color-row="copper"]')
                .getByRole('button')
                .first(),
        ).toHaveCSS('color', 'rgb(255, 237, 213)')
        await expect(navy.getByRole('button').first()).toHaveCSS(
            'background-color',
            'rgb(28, 57, 142)',
        )
        await expect(navy.getByRole('button').nth(1)).toHaveCSS(
            'color',
            'rgb(28, 57, 142)',
        )
        await expect(orchid.getByRole('button').nth(1)).toHaveCSS(
            'color',
            dark ? 'rgb(76, 33, 106)' : 'rgb(234, 215, 255)',
        )
        await expect(
            page.locator('[data-color-row="glass"]').getByRole('button').nth(1),
        ).toHaveCSS('color', 'rgba(14, 116, 144, 0.25)')
        await expect(orchid.getByRole('button').first()).toHaveCSS(
            'background-color',
            dark ? 'rgb(76, 33, 106)' : 'rgb(234, 215, 255)',
        )
        await expect(
            page.locator('[data-color-row="mint"]').getByRole('button').first(),
        ).toHaveCSS(
            'background-color',
            dark ? 'rgb(5, 46, 22)' : 'rgb(220, 252, 231)',
        )
        await expect(
            page
                .locator('[data-color-row="stonework"]')
                .getByRole('button')
                .first(),
        ).toHaveCSS('background-color', 'rgb(118, 118, 118)')
        await expect(
            page.locator('[data-color-row="citron"] .fi-badge'),
        ).toHaveCSS('color', 'rgb(0, 0, 0)')
        await orchid.getByRole('button').first().focus()
        await page.keyboard.press('Tab')
        await expect(orchid.getByRole('button').nth(1)).toBeFocused()
        await expect(orchid.getByRole('button').nth(1)).toHaveCSS(
            'outline-color',
            dark ? 'rgb(255, 255, 255)' : 'rgb(0, 0, 0)',
        )
        const neutral = page
            .locator('[data-color-row="gray"]')
            .getByRole('button')
            .first()
        await neutral.focus()
        await page.keyboard.press('Tab')
        await page.keyboard.press('Shift+Tab')
        await neutral.hover()
        await expect(neutral).toBeFocused()
        await expect(neutral).toHaveCSS(
            'outline-color',
            dark ? 'rgb(250, 250, 250)' : 'rgb(113, 113, 123)',
        )
        if (!dark) {
            const fill = await neutral.evaluate(
                (button) => getComputedStyle(button).backgroundColor,
            )
            await neutral.evaluate((button) =>
                button.parentElement.style.setProperty(
                    '--fi-color-surface',
                    'black',
                ),
            )
            await expect(neutral).toHaveCSS(
                'outline-color',
                'rgb(250, 250, 250)',
            )
            await expect(neutral).toHaveCSS('background-color', fill)
            await neutral.evaluate((button) =>
                button.parentElement.style.removeProperty('--fi-color-surface'),
            )
            await expect(neutral).toHaveCSS(
                'outline-color',
                'rgb(113, 113, 123)',
            )
        }
        for (const row of await page.locator('[data-color-row]').all()) {
            const name = await row.getAttribute('data-color-row')
            const elements = row.locator('.fi-btn, .fi-badge')
            for (const [index, element] of (await elements.all()).entries()) {
                await page.mouse.move(0, 0)
                const labelColor = await element.evaluate(
                    (element) => getComputedStyle(element).color,
                )
                const states = (await element.evaluate((element) =>
                    element.matches('button, a[href]'),
                ))
                    ? ['rest', 'hover']
                    : ['rest']
                for (const state of states) {
                    if (state === 'hover') await element.hover()
                    // Independent WCAG calculation from the actual browser paint inputs.
                    const ratio = await element.evaluate((element) => {
                        const canvas = document.createElement('canvas')
                        canvas.width = canvas.height = 1
                        const context = canvas.getContext('2d')
                        const channels = (value) => {
                            context.clearRect(0, 0, 1, 1)
                            context.fillStyle = value
                            context.fillRect(0, 0, 1, 1)
                            return [...context.getImageData(0, 0, 1, 1).data]
                        }
                        const over = (color, surface) =>
                            color
                                .slice(0, 3)
                                .map((value, index) =>
                                    Math.round(
                                        (value * color[3]) / 255 +
                                            surface[index] *
                                                (1 - color[3] / 255),
                                    ),
                                )
                        const style = getComputedStyle(element)
                        const surface = channels(
                            getComputedStyle(element.closest('.preview-card'))
                                .backgroundColor,
                        )
                        const background = over(
                            channels(style.backgroundColor),
                            surface,
                        )
                        const foreground = over(
                            channels(style.color),
                            background,
                        )
                        const luminance = (color) =>
                            color
                                .map((value) => value / 255)
                                .map((value) =>
                                    value <= 0.04045
                                        ? value / 12.92
                                        : ((value + 0.055) / 1.055) ** 2.4,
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
                    const authoredConflict =
                        index === 1 &&
                        (name === 'orchid' ||
                            name === 'glass' ||
                            (dark && name === 'navy'))
                    assert.equal(
                        await element.getAttribute('data-color-diagnostic'),
                        authoredConflict ? 'authored-contrast-below-aa' : null,
                    )
                    assert.equal(
                        ratio >= 4.5,
                        !authoredConflict,
                        `${name}, dark=${dark}, ${state}: ${ratio}`,
                    )
                    await expect(element).toHaveCSS('color', labelColor)
                }
            }
        }
        if (!dark) {
            const outlined = page
                .locator('[data-color-row="stonework"] button')
                .nth(1)
            await outlined.evaluate((element) =>
                element.style.setProperty('--fi-hover-fill', 'transparent'),
            )
            await expect(outlined).toHaveCSS('color', 'rgb(118, 118, 118)')
            await outlined.evaluate((element) =>
                element.style.setProperty(
                    '--fi-hover-fill',
                    'rgb(0 0 0 / 0.2)',
                ),
            )
            await expect(outlined).toHaveCSS('color', 'rgb(0, 0, 0)')
            await outlined.evaluate((element) =>
                element.style.removeProperty('--fi-hover-fill'),
            )
            await outlined.evaluate((element) => {
                const container = element.parentElement
                container.style.setProperty('--fi-color-surface', '#777')
                container.style.backgroundColor = '#777'
            })
            await page
                .locator('[data-color-row="stonework"] button')
                .first()
                .focus()
            await page.keyboard.press('Tab')
            await outlined.hover()
            await expect(outlined).toBeFocused()
            await expect(outlined).toHaveCSS(
                'outline-color',
                'rgb(255, 255, 255)',
            )
            await expect(outlined).toHaveCSS('color', 'rgb(0, 0, 0)')
            await expect(outlined).toHaveCSS(
                'background-color',
                'rgba(0, 0, 0, 0)',
            )
            await outlined.evaluate((element) => {
                element.parentElement.style.removeProperty('--fi-color-surface')
                element.parentElement.style.removeProperty('background-color')
            })
        } else {
            await neutral.evaluate((element) => {
                element.style.setProperty('--gray-shades', '50 800 900 950')
                element.style.setProperty('--gray-50', '#eee')
                element.style.setProperty('--gray-800', '#222')
                element.style.setProperty('--gray-900', '#777')
                element.style.setProperty('--gray-950', '#777')
            })
            await expect(neutral).toHaveCSS(
                'background-color',
                'rgb(34, 34, 34)',
            )
            await expect(neutral).toHaveCSS('color', 'rgb(238, 238, 238)')
        }

        const invitations = page.getByRole('button', { name: 'Invitations 12' })
        await expect(invitations).toHaveCSS(
            'background-color',
            'rgb(255, 255, 255)',
        )
        await expect(invitations.getByText('12')).toHaveCSS(
            'color',
            'rgb(0, 0, 0)',
        )
    }
    await navy.getByRole('button').first().click()
    await expect(page.getByRole('status').first()).toHaveText(
        'Actions taken: 1',
    )
    const save = page.getByRole('button', { name: 'Save changes', exact: true })
    await save.press('Enter')
    const pending = page.getByRole('button', { name: 'Saving…', exact: true })
    await expect(pending).toHaveAttribute('aria-busy', 'true')
    await expect(pending).toBeFocused()
    await expect(pending).toHaveCSS('opacity', '1')
    await expect(save).toBeEnabled()
    await expect(
        page.getByText('Changes saved.', { exact: true }),
    ).toBeVisible()
    await page.getByRole('button', { name: 'Simulate failure' }).click()
    await expect(
        page.getByRole('button', { name: 'Retry action' }),
    ).toBeVisible()
    await expect(
        page.getByRole('button', { name: 'Disabled', exact: true }),
    ).toBeDisabled()
    await page.getByLabel('Action color', { exact: true }).selectOption('navy')
    await expect(
        page.getByRole('button', { name: 'Publish project' }),
    ).toHaveCSS('background-color', 'rgb(28, 57, 142)')
    await expect(
        page.getByRole('link', { name: 'Go to example' }),
    ).toHaveAttribute('href', '#context-title')
    await page.getByRole('button', { name: 'RTL', exact: true }).click()
    await page.setViewportSize({ width: 390, height: 844 })
    assert.equal(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= innerWidth,
        ),
        true,
    )
    assert.deepEqual(errors, [])
})
