import { build } from 'esbuild'
import { resolve } from 'node:path'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

function field(name, label, live = null) {
    return {
        type: 'text-input',
        key: `settings.${name}`,
        props: { name, label, type: 'text', live },
    }
}

function details(columns) {
    return {
        type: 'section',
        key: 'settings.details',
        props: { heading: 'Details' },
        ...(columns && { schemaColumns: columns }),
        schema: [field('first', 'First name'), field('last', 'Last name')],
    }
}

test('schema grids isolate nested defaults, render raw children and reset partial layout without resetting form state', async (context) => {
    const dependencies = resolve('laravel-php/demo/node_modules')
    const bundle = await build({
        entryPoints: ['ui/tests/browser/fixtures/schema.tsx'],
        outfile: 'schema.js',
        bundle: true,
        write: false,
        jsx: 'automatic',
        nodePaths: [dependencies],
        alias: {
            '@filament-hq/ui/react': resolve('ui/react/index.ts'),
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
    const page = await browser.newPage({
        viewport: { width: 1280, height: 900 },
    })
    const prototypeNames = ['constructor', 'toString', '__proto__']
    const fields = [
        field('mode', 'Mode', { onBlur: true }),
        details(3),
        ...prototypeNames.map((name) => field(name, `Field ${name}`)),
    ]
    await page.route('http://filament.test/', (route) => {
        if (route.request().method() === 'POST') {
            return route.fulfill({
                json: {
                    result: null,
                    nodes: { 'settings.details': details() },
                },
            })
        }
        return route.fulfill({
            contentType: 'text/html',
            body: '<!doctype html><html lang="en"><title>Schema layout</title><body><div id="root"></div></body></html>',
        })
    })
    await page.goto('http://filament.test/')
    await page.evaluate(
        (schema) => {
            window.exampleSchema = schema
        },
        [
            {
                type: 'form',
                key: 'settings',
                schemaColumns: 2,
                props: {
                    submitActionLabel: 'Save',
                    state: { mode: 'wide', first: 'Ada', last: 'Lovelace' },
                },
                schema: fields,
            },
            {
                type: 'section',
                props: { heading: 'One-column default' },
                schema: [
                    { type: 'text', props: { content: 'First default child' } },
                    {
                        type: 'text',
                        props: { content: 'Second default child' },
                    },
                    {
                        type: 'raw',
                        props: {},
                        schemaColumns: 2,
                        schema: [
                            {
                                type: 'text',
                                props: { content: 'First raw child' },
                            },
                            {
                                type: 'text',
                                props: { content: 'Second raw child' },
                            },
                        ],
                    },
                ],
            },
        ],
    )
    await page.addStyleTag({
        content: bundle.outputFiles.find((file) => file.path.endsWith('.css'))
            .text,
    })
    await page.addScriptTag({
        content: bundle.outputFiles.find((file) => file.path.endsWith('.js'))
            .text,
    })

    const mode = page.getByRole('textbox', { name: 'Mode', exact: true })
    const first = page.getByRole('textbox', { name: 'First name', exact: true })
    const last = page.getByRole('textbox', { name: 'Last name', exact: true })
    const defaultFirst = page.getByText('First default child', { exact: true })
    const defaultSecond = page.getByText('Second default child', {
        exact: true,
    })
    const rawFirst = page.getByText('First raw child', { exact: true })
    const rawSecond = page.getByText('Second raw child', { exact: true })
    const position = (locator) => locator.boundingBox()

    await expect(first).toHaveValue('Ada')
    await expect
        .poll(
            async () => (await position(first)).y === (await position(last)).y,
        )
        .toBe(true)
    await expect
        .poll(
            async () =>
                (await position(defaultSecond)).y >
                (await position(defaultFirst)).y,
        )
        .toBe(true)
    await expect
        .poll(
            async () =>
                (await position(rawFirst)).y === (await position(rawSecond)).y,
        )
        .toBe(true)
    await expect
        .poll(
            async () =>
                (await position(defaultFirst)).x > (await position(mode)).x,
        )
        .toBe(true)

    await page.setViewportSize({ width: 1023, height: 900 })
    await expect
        .poll(async () => (await position(last)).y > (await position(first)).y)
        .toBe(true)
    await expect
        .poll(
            async () =>
                (await position(rawSecond)).y > (await position(rawFirst)).y,
        )
        .toBe(true)
    await page.setViewportSize({ width: 1024, height: 900 })
    await expect
        .poll(
            async () => (await position(first)).y === (await position(last)).y,
        )
        .toBe(true)
    await expect
        .poll(
            async () =>
                (await position(rawFirst)).y === (await position(rawSecond)).y,
        )
        .toBe(true)

    for (const name of prototypeNames) {
        const control = page.getByRole('textbox', {
            name: `Field ${name}`,
            exact: true,
        })
        await expect(control).toHaveValue('')
        await expect(control).not.toHaveAttribute('aria-invalid', 'true')
        await control.fill(`Own ${name}`)
    }

    await first.fill('Grace')
    await mode.fill('narrow')
    const response = page.waitForResponse(
        (response) => response.request().method() === 'POST',
    )
    await mode.press('Tab')
    const update = await response
    for (const name of prototypeNames) {
        expect(update.request().postDataJSON().state[name]).toBe(`Own ${name}`)
        await expect(
            page.getByRole('textbox', { name: `Field ${name}`, exact: true }),
        ).toHaveValue(`Own ${name}`)
    }
    await expect
        .poll(async () => (await position(last)).y > (await position(first)).y)
        .toBe(true)
    await expect(first).toHaveValue('Grace')
    await expect(last).toHaveValue('Lovelace')
    await expect
        .poll(
            async () =>
                (await position(rawFirst)).y === (await position(rawSecond)).y,
        )
        .toBe(true)
})

test('named section slots preserve form state, expressions, errors and focus through partial renders', async (context) => {
    const dependencies = resolve('laravel-php/demo/node_modules')
    const bundle = await build({
        entryPoints: ['ui/tests/browser/fixtures/schema.tsx'],
        outfile: 'schema.js',
        bundle: true,
        write: false,
        jsx: 'automatic',
        nodePaths: [dependencies],
        alias: {
            '@filament-hq/ui/react': resolve('ui/react/index.ts'),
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
    const page = await browser.newPage({
        viewport: { width: 1280, height: 900 },
    })
    const header = field('billing.header.note', 'Header reference', {
        onBlur: true,
    })
    const footer = {
        type: 'slot',
        key: 'settings.billing.footer',
        props: { slot: 'footer' },
        schema: [
            field('billing.footer.note', 'Footer reference'),
            {
                type: 'text',
                key: 'settings.billing.footer.summary',
                props: { content: 'Prices exclude tax.' },
            },
        ],
    }
    const requests = []
    await page.route('http://filament.test/', (route) => {
        if (route.request().method() !== 'POST') {
            return route.fulfill({
                contentType: 'text/html',
                body: '<!doctype html><html lang="en"><title>Section slots</title><body><div id="root"></div></body></html>',
            })
        }
        const request = route.request().postDataJSON()
        requests.push(request)
        return route.fulfill({
            json:
                request.method === 'submit'
                    ? {
                          result: null,
                          errors: {
                              'billing.header.note':
                                  'Enter a billing reference.',
                          },
                      }
                    : {
                          result: null,
                          nodes: {
                              ...(request.state['billing.header.note'] ===
                              'empty'
                                  ? {
                                        'settings.billing.header': {
                                            type: 'slot',
                                            key: 'settings.billing.header',
                                            props: { slot: 'header' },
                                        },
                                    }
                                  : { [header.key]: header }),
                              [footer.key]: {
                                  ...footer,
                                  schema: [
                                      footer.schema[0],
                                      {
                                          ...footer.schema[1],
                                          props: {
                                              content:
                                                  'Tax calculated at checkout.',
                                          },
                                      },
                                  ],
                              },
                          },
                      },
        })
    })
    await page.goto('http://filament.test/')
    await page.evaluate(
        (schema) => {
            window.exampleSchema = schema
        },
        [
            {
                type: 'form',
                key: 'settings',
                props: {
                    submitActionLabel: 'Save',
                    state: {
                        'billing.header.note': 'INV-42',
                        'billing.footer.note': 'Accounts',
                        customer: 'Acme',
                    },
                },
                schema: [
                    {
                        type: 'section',
                        key: 'settings.billing',
                        props: {
                            heading: 'Billing',
                            description: 'Monthly subscription',
                        },
                        schema: [
                            {
                                type: 'slot',
                                key: 'settings.billing.header',
                                props: { slot: 'header' },
                                schema: [
                                    header,
                                    {
                                        type: 'text',
                                        props: { content: 'INV-42' },
                                        expressions: {
                                            content: {
                                                state: 'billing.header.note',
                                            },
                                        },
                                    },
                                ],
                            },
                            footer,
                            field('customer', 'Customer'),
                        ],
                    },
                ],
            },
        ],
    )
    await page.addStyleTag({
        content: bundle.outputFiles.find((file) => file.path.endsWith('.css'))
            .text,
    })
    await page.addScriptTag({
        content: bundle.outputFiles.find((file) => file.path.endsWith('.js'))
            .text,
    })
    const headerInput = page.getByRole('textbox', { name: 'Header reference' })
    const footerInput = page.getByRole('textbox', { name: 'Footer reference' })
    const customerInput = page.getByRole('textbox', { name: 'Customer' })
    await expect(headerInput).toHaveValue('INV-42')
    await expect(footerInput).toHaveValue('Accounts')
    await expect
        .poll(
            async () =>
                (await headerInput.boundingBox()).y <
                    (await customerInput.boundingBox()).y &&
                (await customerInput.boundingBox()).y <
                    (await footerInput.boundingBox()).y,
        )
        .toBe(true)
    await footerInput.fill('Finance')
    await customerInput.fill('Edited customer')
    await headerInput.fill('INV-99')
    await expect(page.getByText('INV-99', { exact: true })).toBeVisible()
    const update = page.waitForResponse(
        (response) => response.request().method() === 'POST',
    )
    await customerInput.focus()
    await update
    await expect(page.getByText('Tax calculated at checkout.')).toBeVisible()
    await expect(customerInput).toBeFocused()
    await expect(customerInput).toHaveValue('Edited customer')
    await expect(footerInput).toHaveValue('Finance')
    expect(requests[0].state['billing.header.note']).toBe('INV-99')
    expect(requests[0].state['billing.footer.note']).toBe('Finance')
    await page.getByRole('button', { name: 'Save', exact: true }).click()
    await expect(headerInput).toHaveAttribute('aria-invalid', 'true')
    await expect(headerInput).toHaveAccessibleDescription(
        'Enter a billing reference.',
    )
    const description = await headerInput.getAttribute('aria-describedby')
    await expect(page.locator(`[id="${description}"]`)).toBeVisible()
    await expect(footerInput).not.toHaveAttribute('aria-invalid', 'true')
    await page.setViewportSize({ width: 390, height: 844 })
    await expect(headerInput).toHaveValue('INV-99')
    await expect(footerInput).toHaveValue('Finance')
    await headerInput.fill('empty')
    await customerInput.focus()
    await expect(headerInput).toHaveCount(0)
    await expect(page.locator('.fi-section-header-content')).toHaveCount(0)
    await expect(footerInput).toHaveValue('Finance')
    await expect(customerInput).toHaveValue('Edited customer')
})
