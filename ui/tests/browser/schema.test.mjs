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
        ...(columns && {
            schemaLayout: { columns: { lg: columns }, gap: 'compact' },
            columnSpan: { lg: 2 },
        }),
        schema: [field('first', 'First name'), field('last', 'Last name')],
    }
}

async function schemaPage(context) {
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
    return { page, bundle }
}

test('schema grids isolate nested defaults, render raw children and reset partial layout without resetting form state', async (context) => {
    const { page, bundle } = await schemaPage(context)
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
                schemaLayout: { columns: { lg: 2 } },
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
                        schemaLayout: { columns: { lg: 2 } },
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
    const section = page.getByRole('region', { name: 'Details' })
    const form = page.locator('form')
    expect((await position(section)).width).toBe((await position(form)).width)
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
    await expect(first).toBeFocused()
    expect((await position(section)).width).toBeLessThan(
        (await position(form)).width / 2,
    )
    await expect
        .poll(
            async () =>
                (await position(rawFirst)).y === (await position(rawSecond)).y,
        )
        .toBe(true)
})

test('responsive spans follow the immediate grid without changing contact field order', async (context) => {
    const { page, bundle } = await schemaPage(context)
    await page.setContent(
        '<!doctype html><html lang="en"><title>Contact</title><body><div id="root"></div></body></html>',
    )
    await page.evaluate(
        (schema) => {
            window.exampleSchema = schema
        },
        [
            {
                type: 'form',
                key: 'settings',
                props: { submitActionLabel: 'Save', state: {} },
                columnSpan: { default: 'full' },
                schemaLayout: { columns: { sm: 2 }, gap: 'none' },
                schema: [
                    {
                        type: 'raw',
                        props: {},
                        columnSpan: { default: 3 },
                        schemaLayout: {
                            columns: { md: 2, xl: 4, '2xl': 3 },
                            gap: 'compact',
                        },
                        schema: [
                            field('first', 'First name'),
                            { type: 'text', props: {}, hidden: true },
                            { type: 'metadata', props: {} },
                            field('last', 'Last name'),
                            {
                                ...field('email', 'Email'),
                                columnSpan: { default: 'full', xl: 2 },
                            },
                        ],
                    },
                    field('city', 'City'),
                    field('country', 'Country'),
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

    const [first, last, email, city, country] = [
        'First name',
        'Last name',
        'Email',
        'City',
        'Country',
    ].map((name) => page.getByRole('textbox', { name, exact: true }))
    await first.fill('Grace')
    for (const width of [390, 640, 767, 768, 1024, 1280, 1536]) {
        await page.setViewportSize({ width, height: 900 })
        const [firstBox, lastBox, emailBox, cityBox, countryBox] =
            await Promise.all(
                [first, last, email, city, country].map((control) =>
                    control.boundingBox(),
                ),
            )
        const formWidth = (await page.locator('form').boundingBox()).width
        expect(formWidth).toBe(
            (await page.getByRole('main').boundingBox()).width,
        )
        expect(cityBox.y === countryBox.y).toBe(width >= 640)
        if (width >= 640)
            expect(countryBox.x - cityBox.x).toBeCloseTo(cityBox.width, 1)
        expect(firstBox.y === lastBox.y).toBe(width >= 768)
        if (width >= 768)
            expect(lastBox.x - firstBox.x - firstBox.width).toBeCloseTo(12, 1)
        expect(emailBox.y === firstBox.y).toBe(width === 1280)
        expect(emailBox.width).toBeCloseTo(
            width < 1280 ? formWidth : 2 * firstBox.width + 12,
            1,
        )
        await expect(first).toBeFocused()
    }

    await page.evaluate(() => {
        document.documentElement.dir = 'rtl'
    })
    expect((await first.boundingBox()).x).toBeGreaterThan(
        (await last.boundingBox()).x,
    )
    await expect(first).toHaveValue('Grace')
    for (const control of [
        last,
        email,
        city,
        country,
        page.getByRole('button', { name: 'Save' }),
    ]) {
        await page.keyboard.press('Tab')
        await expect(control).toBeFocused()
    }
})

test('named section slots preserve form state, expressions, errors and focus through partial renders', async (context) => {
    const { page, bundle } = await schemaPage(context)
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
                            {
                                ...footer,
                                schemaLayout: {
                                    columns: { md: 2 },
                                    gap: 'compact',
                                },
                            },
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
    const customerWidth = (await customerInput.boundingBox()).width
    expect((await footerInput.boundingBox()).width * 2 + 12).toBeCloseTo(
        customerWidth,
        1,
    )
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
    expect((await footerInput.boundingBox()).width).toBe(customerWidth)
    expect((await customerInput.boundingBox()).width).toBe(customerWidth)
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
