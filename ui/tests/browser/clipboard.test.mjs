import { build } from 'esbuild'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import { resolve } from 'node:path'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

async function renderClipboard(context, { secure = true } = {}) {
    const dependencies = resolve('laravel-go/demo/node_modules')
    const require = createRequire(resolve(dependencies, '../package.json'))
    const { compile } = require('@tailwindcss/node')
    const theme = await compile(readFileSync('ui/core/theme.css', 'utf8'), {
        base: resolve('ui/core'),
        onDependency() {},
    })
    const bundle = await build({
        entryPoints: ['ui/tests/browser/fixtures/clipboard.tsx'],
        outfile: 'clipboard.js',
        bundle: true,
        write: false,
        jsx: 'automatic',
        nodePaths: [dependencies],
        alias: {
            '@filament-hq/ui/react': resolve('ui/react/index.ts'),
            react: resolve(dependencies, 'react'),
            'react-dom': resolve(dependencies, 'react-dom'),
        },
        define: { 'process.env.NODE_ENV': '"development"' },
    })
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const browserContext = await browser.newContext({
        permissions: ['clipboard-read', 'clipboard-write'],
    })
    const page = await browserContext.newPage()
    await page.route('**://filament.test/', (route) =>
        route.fulfill({
            contentType: 'text/html',
            body: '<!doctype html><html lang="en"><title>Copy input values</title><body><div id="root"></div></body></html>',
        }),
    )
    await page.goto(`${secure ? 'https' : 'http'}://filament.test/`)
    await page.addStyleTag({
        content: theme.build([]),
    })
    await page.addScriptTag({
        content: bundle.outputFiles.find((file) => file.path.endsWith('.js'))
            .text,
    })

    return page
}

test('copy controls write current displayed values without affixes, edits, submission or lost keyboard focus', async (context) => {
    const page = await renderClipboard(context)
    const reference = page.getByLabel('Reference', { exact: true })
    const copy = page.getByRole('button', {
        name: 'Copy reference',
        exact: true,
    })
    const feedback = page.getByRole('status').first()
    const clipboardText = () =>
        page.evaluate(() => navigator.clipboard.readText())

    await expect(
        page.getByRole('button', { name: 'Copy Without copy control' }),
    ).toHaveCount(0)
    await reference.fill('  INV-43 edited  ')
    await reference.press('Home')
    await reference.press('Shift+ArrowRight')
    await reference.press('Shift+ArrowRight')
    await reference.press('Tab')
    await expect(copy).toBeFocused()
    await page.clock.install({ time: new Date('2030-01-01T00:00:00Z') })
    await page.clock.pauseAt(new Date('2030-01-01T00:00:01Z'))
    await copy.press('Enter')
    await expect(feedback).toHaveText('Reference copied')
    assert.equal(await clipboardText(), '  INV-43 edited  ')
    await expect(copy).toBeFocused()
    assert.deepEqual(
        await reference.evaluate((input) => [
            input.selectionStart,
            input.selectionEnd,
        ]),
        [0, 2],
    )
    await expect(reference).toHaveValue('  INV-43 edited  ')
    await expect(page.getByLabel('Submissions')).toHaveText('0')
    await page.clock.runFor(1999)
    await expect(feedback).toHaveText('Reference copied')
    await page.clock.runFor(1)
    await expect(feedback).toBeEmpty()

    await copy.press('Space')
    await expect(feedback).toHaveText('Reference copied')
    await page.clock.runFor(1000)
    await copy.click()
    await expect(feedback).toHaveText('Reference copied')
    await page.clock.runFor(1000)
    await expect(feedback).toHaveText('Reference copied')
    await page.clock.runFor(1000)
    await expect(feedback).toBeEmpty()

    await reference.fill('')
    await copy.click()
    await expect(feedback).not.toBeEmpty()
    assert.equal(await clipboardText(), '')
    await page.getByRole('button', { name: 'Copy Read-only reference' }).click()
    const readOnlyFeedback = page.getByRole('status').nth(1)
    await expect(readOnlyFeedback).toHaveText('Copied')
    assert.equal(await clipboardText(), 'READ-42')
    await page.clock.runFor(1999)
    await expect(readOnlyFeedback).toHaveText('Copied')
    await page.clock.runFor(1)
    await expect(readOnlyFeedback).toBeEmpty()

    const amount = page.getByLabel('Amount', { exact: true })
    await expect(amount).not.toHaveValue('')
    const displayed = await amount.inputValue()
    await page.getByRole('button', { name: 'Copy Amount' }).click()
    await expect.poll(clipboardText).toBe(displayed)
    await expect(amount).toHaveValue(displayed)

    // Moving focus would commit the edit and round it to the nearest step.
    await amount.fill('19.999')
    await page.getByRole('button', { name: 'Copy Amount' }).click()
    await expect.poll(clipboardText).toBe('19.999')
    await expect(amount).toBeFocused()
    await expect(amount).toHaveValue('19.999')
    await amount.press('Tab')
    await expect(amount).toHaveValue('20')

    await expect(
        page.getByRole('button', { name: 'Copy Access token' }),
    ).toHaveCount(0)
    await page.getByRole('button', { name: 'Show password' }).click()
    await page.getByRole('button', { name: 'Copy Access token' }).click()
    await expect.poll(clipboardText).toBe('visible-browser-token')
    await page.getByRole('button', { name: 'Show password' }).click()
    await expect(
        page.getByRole('button', { name: 'Copy Access token' }),
    ).toHaveCount(0)

    await page.getByRole('button', { name: 'Toggle disabled' }).click()
    await expect(copy).toBeDisabled()
    await expect(
        page.getByRole('button', { name: 'Copy Amount' }),
    ).toBeDisabled()
    await page.getByRole('button', { name: 'Toggle disabled' }).click()
    await expect(copy).toBeEnabled()
    await page.getByRole('button', { name: 'Toggle copying' }).click()
    await expect(copy).toHaveCount(0)
})

test('clipboard denial, missing APIs and insecure contexts show persistent manual-copy feedback and allow retry', async (context) => {
    for (const mode of ['denied', 'missing', 'insecure']) {
        const page = await renderClipboard(context, {
            secure: mode !== 'insecure',
        })
        if (mode !== 'insecure') {
            await page.evaluate((mode) => {
                Object.defineProperty(navigator, 'clipboard', {
                    configurable: true,
                    value:
                        mode === 'missing'
                            ? undefined
                            : {
                                  writeText: () =>
                                      Promise.reject(
                                          new DOMException(
                                              'Denied',
                                              'NotAllowedError',
                                          ),
                                      ),
                              },
                })
            }, mode)
        }
        const copy = page.getByRole('button', {
            name: 'Copy reference',
            exact: true,
        })
        const feedback = page.getByRole('status').first()
        await page.clock.install()
        await copy.click()
        await expect(feedback).toContainText('copy it manually')
        await expect(copy).toBeEnabled()
        await page.clock.runFor(10000)
        await expect(feedback).toContainText('copy it manually')
        await expect(page.getByLabel('Reference', { exact: true })).toHaveValue(
            'INV-2043',
        )
        await expect(page.getByLabel('Submissions')).toHaveText('0')
        await feedback.evaluate((element) => {
            window.clipboardAnnouncements = []
            new MutationObserver(() => {
                if (element.textContent.trim()) {
                    window.clipboardAnnouncements.push(element.textContent)
                }
            }).observe(element, {
                childList: true,
                characterData: true,
                subtree: true,
            })
        })
        await copy.press('Enter')
        await expect
            .poll(() => page.evaluate(() => window.clipboardAnnouncements))
            .toHaveLength(1)
        await expect(feedback).toContainText('copy it manually')
        await expect(copy).toBeFocused()
        if (mode !== 'insecure') {
            await page.evaluate(() => {
                delete navigator.clipboard
            })
            await copy.click()
            await expect(feedback).toHaveText('Reference copied')
        }
        await page.close()
    }
})

test('a text input shows copy feedback in a tooltip above its copy button that closes like any other', async (context) => {
    // The insecure page can't copy, so the failure message never clears by itself.
    const page = await renderClipboard(context, { secure: false })
    const copy = page.getByRole('button', {
        name: 'Copy reference',
        exact: true,
    })
    const tooltip = page.getByRole('tooltip')
    const status = page.getByRole('status').first()

    await copy.click()
    await expect(tooltip).toContainText('copy it manually')
    const box = await tooltip.boundingBox()
    expect(box.y + box.height).toBeLessThanOrEqual((await copy.boundingBox()).y)
    // The live region only announces, so the message shows once.
    expect((await status.boundingBox()).width).toBeLessThanOrEqual(1)
    await copy.press('Escape')
    await expect(tooltip).toBeHidden()
    await expect(status).toContainText('copy it manually')

    await copy.click()
    await expect(tooltip).toContainText('copy it manually')
    await copy.blur()
    await page.mouse.move(0, 0)
    await expect(tooltip).toBeHidden()
    await expect(status).toContainText('copy it manually')
})

test('transition and form action consumers publish repeated clipboard feedback', async (context) => {
    for (const mode of ['insecure', 'missing', 'denied', 'success']) {
        const page = await renderClipboard(context, {
            secure: mode !== 'insecure',
        })
        if (mode !== 'insecure') {
            await page.evaluate((mode) => {
                window.clipboardWrites = []
                Object.defineProperty(navigator, 'clipboard', {
                    configurable: true,
                    value:
                        mode === 'missing'
                            ? undefined
                            : {
                                  writeText: (text) => {
                                      window.clipboardWrites.push({
                                          text,
                                          active: navigator.userActivation
                                              .isActive,
                                      })
                                      return mode === 'success'
                                          ? Promise.resolve()
                                          : Promise.reject(new Error('Denied'))
                                  },
                              },
                })
            }, mode)
        }
        for (const label of ['Transition copy', 'Form action copy']) {
            const consumer = page.getByRole('region', { name: label })
            const copy = consumer.getByRole('button', { name: label })
            const feedback = consumer.getByRole('status')
            const message =
                mode === 'success'
                    ? 'Copied'
                    : 'Could not copy. Select the text and copy it manually.'
            await copy.click()
            await expect(feedback).toHaveText(message)
            await expect(copy).toBeEnabled()
            await feedback.evaluate((element) => {
                window.clipboardAnnouncements = []
                new MutationObserver(() => {
                    if (element.textContent.trim()) {
                        window.clipboardAnnouncements.push(element.textContent)
                    }
                }).observe(element, {
                    childList: true,
                    characterData: true,
                    subtree: true,
                })
            })
            await copy.press('Enter')
            await expect
                .poll(() => page.evaluate(() => window.clipboardAnnouncements))
                .toEqual([message])
            await expect(feedback).toHaveText(message)
            await expect(copy).toBeEnabled()
        }
        if (mode === 'success' || mode === 'denied') {
            assert.deepEqual(
                await page.evaluate(() => window.clipboardWrites),
                Array(4).fill({ text: 'Custom value', active: true }),
            )
        }
        await page.close()
    }
})

test('pending clipboard writes cannot publish stale feedback after disable, removal or replacement', async (context) => {
    const page = await renderClipboard(context)
    await page.evaluate(() => {
        window.clipboardWrites = []
        Object.defineProperty(navigator, 'clipboard', {
            value: {
                writeText: () =>
                    new Promise((resolve, reject) =>
                        window.clipboardWrites.push({ resolve, reject }),
                    ),
            },
        })
    })
    const copy = page.getByRole('button', {
        name: 'Copy reference',
        exact: true,
    })
    const feedback = page.getByRole('status').first()
    await copy.click()
    await expect(copy).toHaveAttribute('aria-disabled', 'true')
    await copy.press('Enter')
    assert.equal(await page.evaluate(() => window.clipboardWrites.length), 1)
    await page.getByRole('button', { name: 'Toggle disabled' }).click()
    await page.getByRole('button', { name: 'Toggle disabled' }).click()
    await copy.click()
    await page.evaluate(() => window.clipboardWrites[1].resolve())
    await expect(feedback).toHaveText('Reference copied')
    await page.evaluate(() =>
        window.clipboardWrites[0].reject(new Error('Old failure')),
    )
    await expect(feedback).toHaveText('Reference copied')

    await copy.click()
    await page.getByRole('button', { name: 'Toggle input' }).click()
    await page.getByRole('button', { name: 'Toggle input' }).click()
    await page.evaluate(() => window.clipboardWrites[2].resolve())
    await expect(feedback).toBeEmpty()
    await expect(copy).not.toHaveAttribute('aria-disabled', 'true')
    await expect(page.getByLabel('Submissions')).toHaveText('0')
})
