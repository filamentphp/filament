import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

// Each backend inlines the same `<head>` script, so check them against each other and run it.
function script(path, open, close) {
    const source = readFileSync(path, 'utf8')
        .replaceAll('{{', '{')
        .replaceAll('}}', '}')
    const start = source.indexOf('(({ panel, mode, switcher })')
    return source
        .slice(start, source.indexOf(close, start))
        .replace(open, 'CONFIGURATION')
}

// Whitespace differs with each backend's indentation; line breaks still separate statements.
const normalize = (body) =>
    body
        .replace(/[ \t]+/g, ' ')
        .replace(/\s*\n\s*/g, '\n')
        .trim()

const scripts = [
    script(
        'laravel-php/filament/src/Vite.php',
        '({$configuration})',
        '</script>',
    ),
    script(
        'laravel-rust/filament/src/vite.rs',
        '({configuration})',
        '</script>',
    ),
    script('laravel-go/filament/vite.go', '({configuration})', '</script>'),
]

test('every backend inlines the same appearance script', () => {
    assert.equal(normalize(scripts[1]), normalize(scripts[0]))
    assert.equal(normalize(scripts[2]), normalize(scripts[0]))
})

async function open(
    context,
    configuration,
    stored = {},
    colorScheme = 'light',
) {
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage({ colorScheme })
    await page.addInitScript((entries) => {
        for (const [key, value] of Object.entries(entries)) {
            localStorage.setItem(key, value)
        }
    }, stored)
    const head = scripts[0].replace(
        'CONFIGURATION',
        `(${JSON.stringify({ panel: 'admin', ...configuration })})`,
    )
    await page.route('http://filament.test/', (route) =>
        route.fulfill({
            contentType: 'text/html; charset=utf-8',
            body: `<!doctype html><html><head><script>${head}</script></head><body></body></html>`,
        }),
    )
    await page.goto('http://filament.test/')
    return page
}

const isDark = (page) =>
    page.evaluate(() => document.documentElement.classList.contains('dark'))

test('the stored choice for the panel wins over its default, and only while the switcher is offered', async (context) => {
    const key = 'filament:theme:["admin"]'
    assert.equal(
        await isDark(
            await open(
                context,
                { mode: 'light', switcher: true },
                { [key]: 'dark' },
            ),
        ),
        true,
    )
    assert.equal(
        await isDark(
            await open(
                context,
                { mode: 'light', switcher: false },
                { [key]: 'dark' },
            ),
        ),
        false,
    )
    assert.equal(
        await isDark(
            await open(
                context,
                { mode: 'dark', switcher: true },
                { [key]: 'unknown' },
            ),
        ),
        true,
    )
    assert.equal(
        await isDark(
            await open(
                context,
                { mode: 'light', switcher: true },
                { 'filament:theme:["app"]': 'dark' },
            ),
        ),
        false,
    )
})

test('the system appearance follows the operating system as it changes', async (context) => {
    const page = await open(
        context,
        { mode: 'light', switcher: true },
        { 'filament:theme:["admin"]': 'system' },
        'dark',
    )
    await expect(page.locator('html')).toHaveClass('dark')
    await page.emulateMedia({ colorScheme: 'light' })
    await expect(page.locator('html')).not.toHaveClass('dark')
})
