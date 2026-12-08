import { build } from 'esbuild'
import { resolve } from 'node:path'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

test('`TextInput` preserves values when `type` or `revealable` changes, and resets to the original defaults', async (context) => {
    const dependencies = resolve('go/demo/node_modules')
    const bundle = await build({
        entryPoints: ['ui/tests/browser/fixtures/text-input.tsx'],
        outfile: 'text-input.js',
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

    await page.setContent(
        '<!doctype html><html lang="en"><title>Text input test</title><body><div id="root"></div></body></html>',
    )
    await page.addStyleTag({
        content: bundle.outputFiles.find((file) => file.path.endsWith('.css'))
            .text,
    })
    await page.addScriptTag({
        content: bundle.outputFiles.find((file) => file.path.endsWith('.js'))
            .text,
    })

    const uncontrolled = page.getByLabel('Uncontrolled', { exact: true })
    const initiallyEmpty = page.getByLabel('Initially empty')
    const controlled = page.getByLabel('Controlled', { exact: true })

    await uncontrolled.fill('typed secret')
    await initiallyEmpty.fill('another secret')
    await controlled.fill('controlled secret')

    for (const [button, type, toggleCount] of [
        ['Change type', 'text', 0],
        ['Change type', 'password', 3],
        ['Change revealable', 'password', 0],
        ['Change revealable', 'password', 3],
    ]) {
        await page.getByRole('button', { name: button }).click()
        await expect(uncontrolled).toHaveAttribute('type', type)
        await expect(
            page.getByRole('button', { name: 'Show password' }),
        ).toHaveCount(toggleCount)
        await expect(uncontrolled).toHaveValue('typed secret')
        await expect(initiallyEmpty).toHaveValue('another secret')
        await expect(controlled).toHaveValue('controlled secret')
    }

    await expect(page.getByLabel('Last change')).toHaveText('typed secret')
    await page.getByRole('button', { name: 'Reset' }).click()
    await expect(uncontrolled).toHaveValue('original default')
    await expect(initiallyEmpty).toHaveValue('')
    await expect(controlled).toHaveValue('controlled secret')
    await expect(page.getByLabel('Last change')).toHaveText('original default')
})
