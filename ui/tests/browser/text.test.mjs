import { build } from 'esbuild'
import assert from 'node:assert/strict'
import { resolve } from 'node:path'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

import { addTheme } from './fixtures/accessibility.mjs'

async function renderText(context) {
    const dependencies = resolve('laravel-go/demo/node_modules')
    const bundle = await build({
        entryPoints: ['ui/tests/browser/fixtures/text.tsx'],
        outfile: 'text.js',
        bundle: true,
        write: false,
        jsx: 'automatic',
        nodePaths: [dependencies],
        alias: {
            react: resolve(dependencies, 'react'),
            'react-dom': resolve(dependencies, 'react-dom'),
        },
        define: { 'process.env.NODE_ENV': '"development"' },
    })
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage()
    await page.route('https://example.test/', (route) =>
        route.fulfill({
            contentType: 'text/html',
            body: '<!doctype html><html lang="en"><title>Text colors</title><body><div id="root"></div></body></html>',
        }),
    )
    await page.goto('https://example.test/')
    await addTheme(page)
    await page.addScriptTag({
        content: bundle.outputFiles.find((file) => file.path.endsWith('.js'))
            .text,
    })
    return page
}

test('block Markdown preserves headings and lists, with readable plain text and optional links', async (context) => {
    const page = await renderText(context)
    const notes = page.getByRole('article', {
        name: 'Delivery Ada & Sam Monday View order Paid',
    })
    await expect(notes.getByRole('heading', { level: 2 })).toHaveText(
        'Delivery',
    )
    await expect(notes.getByRole('listitem')).toHaveText(['View order', 'Paid'])
    await expect(notes.locator('a')).toHaveCount(0)
})

test('custom inline content keeps formatting and only supported links and attributes', async (context) => {
    const page = await renderText(context)
    const notice = page.getByRole('complementary', {
        name: 'New Help Email Close',
    })
    await expect(notice.getByRole('link', { name: 'Help' })).toHaveAttribute(
        'href',
        '/help',
    )
    await expect(notice.locator('strong')).toBeVisible()
    await expect(notice.locator('em')).toHaveText('Email')
    await expect(notice.locator('a')).toHaveCount(1)
    await expect(
        notice.locator(
            'script, button, p, [style], [class], [aria-hidden], [data-test], [target]',
        ),
    ).toHaveCount(0)
})

test('`Text` flattens paragraphs, keeps one keyboard link and copies plain text without nesting controls', async (context) => {
    const page = await renderText(context)
    const link = page.getByRole('link', { name: 'terms' })
    await expect(link).toHaveCount(1)
    await expect(
        page.locator('[data-fallback="Read terms Fees & taxes"] a'),
    ).toHaveText('terms')
    await expect(
        page.locator('.fi-sc-text strong', { hasText: 'terms' }),
    ).toHaveCount(3)
    await expect(
        page.locator('.fi-sc-text .fi-badge a, .fi-sc-text button a'),
    ).toHaveCount(0)
    await link.focus()
    await page.keyboard.press('Tab')
    const copy = page.getByRole('button', {
        name: 'Copy Read terms Fees & taxes',
    })
    await expect(copy).toBeFocused()
    await expect(copy).toHaveText('Read terms Fees & taxes')
    await page.context().grantPermissions(['clipboard-read', 'clipboard-write'])
    await page.keyboard.press('Enter')
    await expect(
        page.getByRole('status').filter({ hasText: 'Copied' }),
    ).toBeVisible()
    assert.equal(
        await page.evaluate(() => navigator.clipboard.readText()),
        'Read terms Fees & taxes',
    )
})

test('`Text` uses semantic palettes with readable light and dark colors and keeps ordinary text defaults', async (context) => {
    const page = await renderText(context)

    for (const dark of [false, true]) {
        await page.evaluate(
            (dark) => document.documentElement.classList.toggle('dark', dark),
            dark,
        )
        const standalone = page.getByText('Standalone success', { exact: true })
        const schemaBadge = page.getByText('success badge', { exact: true })
        for (const property of ['background-color', 'color', 'outline-color']) {
            await expect(schemaBadge).toHaveCSS(
                property,
                await standalone.evaluate(
                    (element, property) =>
                        getComputedStyle(element).getPropertyValue(property),
                    property,
                ),
            )
        }
        for (const color of [
            'gray',
            'primary',
            'success',
            'info',
            'warning',
            'danger',
        ]) {
            const text = page.getByText(color, { exact: true })
            await expect(text).toBeVisible()
            const presentation = await text.evaluate(
                (element, { color, dark }) => {
                    const style = getComputedStyle(element)
                    const reference = document.createElement('span')
                    reference.style.color = `var(${color === 'gray' ? '--fi-text-color' : `--${color}-${dark ? 400 : 700}`})`
                    element.append(reference)
                    const expectedColor = getComputedStyle(reference).color
                    reference.remove()

                    const canvas = document.createElement('canvas')
                    canvas.width = canvas.height = 1
                    const context = canvas.getContext('2d')
                    const luminance = (color) => {
                        context.fillStyle = color
                        context.fillRect(0, 0, 1, 1)
                        const channels = [
                            ...context.getImageData(0, 0, 1, 1).data,
                        ]
                            .slice(0, 3)
                            .map((channel) => {
                                const value = channel / 255
                                return value <= 0.04045
                                    ? value / 12.92
                                    : ((value + 0.055) / 1.055) ** 2.4
                            })
                        return (
                            channels[0] * 0.2126 +
                            channels[1] * 0.7152 +
                            channels[2] * 0.0722
                        )
                    }
                    const foreground = luminance(style.color)
                    const backgrounds = [
                        getComputedStyle(element.closest('section'))
                            .backgroundColor,
                        getComputedStyle(document.body).backgroundColor,
                    ]
                    return {
                        color: style.color,
                        expectedColor,
                        size: style.fontSize,
                        lineHeight: style.lineHeight,
                        contrast: backgrounds.map((background) => {
                            const behind = luminance(background)
                            return (
                                (Math.max(foreground, behind) + 0.05) /
                                (Math.min(foreground, behind) + 0.05)
                            )
                        }),
                    }
                },
                { color, dark },
            )
            assert.equal(presentation.color, presentation.expectedColor)
            assert.equal(presentation.size, '14px')
            assert.equal(presentation.lineHeight, '24px')
            for (const ratio of presentation.contrast) {
                assert.ok(
                    ratio >= 4.5,
                    `${color} in ${dark ? 'dark' : 'light'} mode has ${ratio.toFixed(2)}:1 contrast`,
                )
            }
        }
    }
    await expect(
        page.getByText('<button>Escaped content</button>', { exact: true }),
    ).toBeVisible()
    await expect(
        page.getByRole('button', { name: 'Escaped content' }),
    ).toHaveCount(0)
})

test('`Text` follows content, styling and visibility expressions without a request', async (context) => {
    const page = await renderText(context)
    const requests = []
    page.on('request', (request) => requests.push(request.url()))
    const status = page.getByLabel('Status', { exact: true })
    const colorOf = (locator) =>
        locator.evaluate((element) => getComputedStyle(element).color)

    await expect(
        page.getByText('Not published yet', { exact: true }),
    ).toBeVisible()
    await expect(
        page.getByText('Not published yet', { exact: true }),
    ).toHaveJSProperty('tagName', 'P')
    await expect(
        page.getByText('Not published yet', { exact: true }),
    ).toHaveCSS('font-size', '12px')
    await expect(
        page.getByText('Not published yet', { exact: true }),
    ).toHaveCSS('font-weight', '500')
    assert.equal(
        await colorOf(page.getByText('Not published yet', { exact: true })),
        await colorOf(page.getByText('warning', { exact: true })),
    )
    await status.fill('published')
    await expect(
        page.getByText('Ready for readers', { exact: true }),
    ).toBeVisible()
    const badge = page.getByText('Ready for readers', { exact: true })
    await expect(badge).toHaveJSProperty('tagName', 'SPAN')
    await expect(badge).toHaveCSS('font-size', '20px')
    await expect(badge).toHaveCSS('font-weight', '600')
    assert.deepEqual(
        await badge.evaluate((element) => ({
            role: element.getAttribute('role'),
            tabIndex: element.tabIndex,
            live: element.closest('[aria-live]') !== null,
            interactiveAncestor:
                element.closest('button, a, [role="button"], [role="link"]') !==
                null,
            controls: element.querySelectorAll('button, a, [tabindex]').length,
        })),
        {
            role: null,
            tabIndex: -1,
            live: false,
            interactiveAncestor: false,
            controls: 0,
        },
    )
    await badge.click()
    await expect(badge).toHaveText('Ready for readers')
    await status.focus()
    await page.keyboard.press('Tab')
    await expect(
        page.getByRole('button', { name: 'Save', exact: true }),
    ).toBeFocused()
    assert.equal(
        await colorOf(page.getByText('Ready for readers', { exact: true })),
        await colorOf(page.getByText('success badge', { exact: true })),
    )
    await status.fill('hidden')
    await expect(
        page.getByText('Not published yet', { exact: true }),
    ).toHaveCount(0)
    await expect(
        page.getByText('Ready for readers', { exact: true }),
    ).toHaveCount(0)
    await status.fill('draft')
    await expect(
        page.getByText('Not published yet', { exact: true }),
    ).toBeVisible()
    await expect(
        page.getByText('Not published yet', { exact: true }),
    ).toHaveJSProperty('tagName', 'P')
    await expect(
        page.getByText('Not published yet', { exact: true }),
    ).toHaveCSS('font-size', '12px')
    await expect(
        page.getByText('Not published yet', { exact: true }),
    ).toHaveCSS('font-weight', '500')
    assert.equal(
        await colorOf(page.getByText('Not published yet', { exact: true })),
        await colorOf(page.getByText('warning', { exact: true })),
    )
    assert.deepEqual(requests, [])
})

test('`Text` limits fixed and expression styling to known classes', async (context) => {
    const page = await renderText(context)
    const classes = (element) => element.evaluate((node) => [...node.classList])
    const defaults = ['fi-sc-text', 'fi-color-gray']
    assert.deepEqual(
        await classes(page.getByText('Invalid styling', { exact: true })),
        defaults,
    )
    const expression = page.getByText('Expression styling', { exact: true })
    assert.deepEqual(await classes(expression), [
        'fi-sc-text',
        'fi-color-success',
        'fi-size-lg',
        'fi-font-semibold',
    ])
    await page
        .getByRole('textbox', { name: 'Status', exact: true })
        .fill('invalid')
    await expect(expression).toHaveAttribute('class', defaults.join(' '))
    await page
        .getByRole('textbox', { name: 'Status', exact: true })
        .fill('draft')
    await expect(expression).toHaveAttribute(
        'class',
        'fi-sc-text fi-color-success fi-size-lg fi-font-semibold',
    )
})

test('passive badges preserve typography, wrap long text and leave select chips interactive', async (context) => {
    const page = await renderText(context)
    for (const [size, pixels, lineHeight] of [
        ['xs', 12, 16],
        ['sm', 14, 24],
        ['md', 16, 24],
        ['lg', 18, 28],
        ['xl', 20, 28],
    ]) {
        await expect(page.getByText(`Size ${size}`, { exact: true })).toHaveCSS(
            'font-size',
            `${pixels}px`,
        )
        await expect(page.getByText(`Size ${size}`, { exact: true })).toHaveCSS(
            'line-height',
            `${lineHeight}px`,
        )
    }
    for (const [weight, value] of [
        ['normal', 400],
        ['medium', 500],
        ['semibold', 600],
        ['bold', 700],
    ]) {
        await expect(
            page.getByText(`Weight ${weight}`, { exact: true }),
        ).toHaveCSS('font-weight', `${value}`)
    }
    await expect(page.getByText('gray', { exact: true })).toHaveCSS(
        'font-weight',
        '400',
    )
    await expect(page.getByText('gray badge', { exact: true })).toHaveCSS(
        'font-size',
        '12px',
    )
    await expect(page.getByText('gray badge', { exact: true })).toHaveCSS(
        'font-weight',
        '500',
    )
    for (const dark of [false, true]) {
        await page.evaluate(
            (dark) => document.documentElement.classList.toggle('dark', dark),
            dark,
        )
        for (const color of [
            'gray',
            'primary',
            'success',
            'info',
            'warning',
            'danger',
        ]) {
            const ratio = await page
                .getByText(`${color} badge`, { exact: true })
                .evaluate((element) => {
                    const canvas = document.createElement('canvas')
                    canvas.width = canvas.height = 1
                    const context = canvas.getContext('2d')
                    const luminance = () =>
                        [...context.getImageData(0, 0, 1, 1).data]
                            .slice(0, 3)
                            .map((channel) => channel / 255)
                            .map((value) =>
                                value <= 0.04045
                                    ? value / 12.92
                                    : ((value + 0.055) / 1.055) ** 2.4,
                            )
                            .reduce(
                                (sum, channel, index) =>
                                    sum +
                                    channel * [0.2126, 0.7152, 0.0722][index],
                                0,
                            )
                    context.fillStyle = getComputedStyle(
                        document.body,
                    ).backgroundColor
                    context.fillRect(0, 0, 1, 1)
                    context.fillStyle = getComputedStyle(
                        element.closest('section'),
                    ).backgroundColor
                    context.fillRect(0, 0, 1, 1)
                    context.fillStyle =
                        getComputedStyle(element).backgroundColor
                    context.fillRect(0, 0, 1, 1)
                    const background = luminance()
                    context.fillStyle = getComputedStyle(element).color
                    context.fillRect(0, 0, 1, 1)
                    const foreground = luminance()
                    return (
                        (Math.max(background, foreground) + 0.05) /
                        (Math.min(background, foreground) + 0.05)
                    )
                })
            assert.ok(
                ratio >= 4.5,
                `${color} badge in ${dark ? 'dark' : 'light'} mode: ${ratio.toFixed(2)}:1`,
            )
        }
    }
    await page.setViewportSize({ width: 390, height: 844 })
    const longBadge = page.getByText(/^Publication status:/)
    assert.equal(
        await longBadge.evaluate(
            (element) => element.scrollWidth <= element.clientWidth,
        ),
        true,
    )
    assert.equal(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= innerWidth,
        ),
        true,
    )
    await page.getByRole('button', { name: 'Remove Ada', exact: true }).click()
    await expect(
        page.getByRole('button', { name: 'Remove Ada', exact: true }),
    ).toHaveCount(0)
    await expect(
        page.getByRole('button', { name: 'Remove Grace', exact: true }),
    ).toBeVisible()
})

test('`Text` shows badge icons, font families, tooltips and copy controls', async (context) => {
    const page = await renderText(context)
    const badge = page.getByText('Needs review', { exact: true })
    const icon = badge.locator('svg')
    await expect(icon).toHaveCount(1)
    assert.equal(
        await badge.evaluate((node) => node.lastElementChild?.tagName),
        'svg',
    )
    await expect(icon).toHaveCSS('width', '20px')
    await expect(
        page.getByText('Ordinary with icon', { exact: true }).locator('svg'),
    ).toHaveCount(0)

    const code = page.locator('.fi-sc-text', { hasText: 'Recovery code' })
    await expect(code).toHaveClass(/(^| )fi-font-mono( |$)/)
    assert.match(
        await code.evaluate((node) => getComputedStyle(node).fontFamily),
        /mono/i,
    )
    await page
        .getByRole('textbox', { name: 'Status', exact: true })
        .fill('invalid')
    await expect(code).not.toHaveClass(/fi-font-mono|fi-injected-family/)

    const copy = page.getByRole('button', { name: 'Copy Recovery code' })
    const tooltip = page.getByRole('tooltip')
    await copy.hover()
    await expect(tooltip).toHaveText('Your secret recovery code')
    await page.context().grantPermissions(['clipboard-read', 'clipboard-write'])
    await copy.click()
    await expect(tooltip).toHaveText('Code copied')
    // Screen readers still hear the result, which shows only in the tooltip.
    const status = code.getByRole('status')
    await expect(status).toHaveText('Code copied')
    expect((await status.boundingBox()).width).toBeLessThanOrEqual(1)
})
