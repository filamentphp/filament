import axe from 'axe-core'
import { build } from 'esbuild'
import { resolve } from 'node:path'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

import { addTheme, finishTransitions } from './fixtures/accessibility.mjs'

export const refreshResponse = (request, render) => ({
    result: request.arguments?.components
        ? request.arguments.components.map((component) => ({
              component,
              status: 200,
              result: render(component),
          }))
        : render(request.component),
})

export async function schemaPage(context, schema, respond, setup) {
    const dependencies = resolve('ui/node_modules')
    const bundle = await build({
        entryPoints: ['ui/tests/browser/fixtures/schema.tsx'],
        outfile: 'schema.js',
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
    const page = await browser.newPage({
        viewport: { width: 1280, height: 900 },
    })
    await setup?.(page)
    await page.route('http://filament.test/', async (route) => {
        if (route.request().headers()['x-filament-upload'])
            return route.fallback()
        if (route.request().method() === 'POST') {
            return route.fulfill({
                json: await respond(route.request().postDataJSON()),
            })
        }
        return route.fulfill({
            contentType: 'text/html',
            body: '<!doctype html><html lang="en"><title>Schema layout</title><body><div id="root"></div></body></html>',
        })
    })
    await page.goto('http://filament.test/')
    await page.evaluate((schema) => {
        window.exampleSchema = schema
    }, schema)
    await addTheme(page)
    await page.addScriptTag({
        content: bundle.outputFiles.find((file) => file.path.endsWith('.js'))
            .text,
    })

    return page
}

export async function checkAccessibility(page) {
    await page.emulateMedia({ reducedMotion: 'reduce' })
    await finishTransitions(page)
    await page.addScriptTag({ content: axe.source })
    for (const theme of ['light', 'dark']) {
        await page.evaluate((theme) => {
            document.documentElement.classList.toggle('dark', theme === 'dark')
        }, theme)
        const violations = await page.evaluate(
            async () => (await window.axe.run()).violations,
        )
        expect(violations, theme).toEqual([])
    }
}
