import { build } from 'esbuild'
import assert from 'node:assert/strict'
import { resolve } from 'node:path'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

async function renderTextInput(context) {
    const dependencies = resolve('laravel-go/demo/node_modules')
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

    return page
}

test('`TextInput` preserves values when `type` or `revealable` changes, and resets to the original defaults', async (context) => {
    const page = await renderTextInput(context)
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

    await page.getByRole('button', { name: 'Change type' }).click()
    await uncontrolled.fill('plain text')
    await initiallyEmpty.fill('another value')
    await page.getByRole('button', { name: 'Reset' }).click()
    await expect(uncontrolled).toHaveValue('original default')
    await expect(initiallyEmpty).toHaveValue('')
    await expect(controlled).toHaveValue('controlled secret')
})

test('`TextInput` toggles passwords by pointer and keyboard without submitting or losing focus and selection', async (context) => {
    const page = await renderTextInput(context)
    const input = page.getByLabel('Uncontrolled', { exact: true })
    const toggle = page.getByRole('button', { name: 'Show password' }).first()

    await input.fill('selection secret')
    await expect(input).toHaveAttribute('type', 'password')
    await expect(toggle).toHaveAttribute('aria-pressed', 'false')
    await input.press('Home')
    await input.press('ArrowRight')
    await input.press('Shift+ArrowRight')
    await input.press('Shift+ArrowRight')

    for (const [type, pressed] of [
        ['text', 'true'],
        ['password', 'false'],
    ]) {
        await toggle.click()
        await expect(input).toHaveAttribute('type', type)
        await expect(toggle).toHaveAttribute('aria-pressed', pressed)
        await expect(input).toBeFocused()
        assert.deepEqual(
            await input.evaluate((element) => [
                element.selectionStart,
                element.selectionEnd,
            ]),
            [1, 3],
        )
    }

    await input.press('Tab')
    await expect(toggle).toBeFocused()
    for (const [key, type, pressed] of [
        ['Space', 'text', 'true'],
        ['Enter', 'password', 'false'],
    ]) {
        await toggle.press(key)
        await expect(input).toHaveAttribute('type', type)
        await expect(toggle).toHaveAttribute('aria-pressed', pressed)
        await expect(toggle).toBeFocused()
    }

    await expect(input).toHaveValue('selection secret')
    await expect(page.getByLabel('Submission')).toHaveText('Not submitted')
})

test('`TextInput` submits current values and hides revealed passwords on submit', async (context) => {
    const page = await renderTextInput(context)
    const input = page.getByLabel('Uncontrolled', { exact: true })
    const toggle = page.getByRole('button', { name: 'Show password' }).first()

    await input.fill('submitted password')
    await page.getByLabel('Initially empty').fill('second password')
    await page
        .getByLabel('Controlled', { exact: true })
        .fill('controlled password')
    await toggle.click()
    await expect(input).toHaveAttribute('type', 'text')
    await input.press('Enter')

    await expect(page.getByLabel('Submission')).toHaveText(
        JSON.stringify({
            uncontrolled: 'submitted password',
            empty: 'second password',
            controlled: 'controlled password',
        }),
    )
    await expect(input).toHaveAttribute('type', 'password')
    await expect(toggle).toHaveAttribute('aria-pressed', 'false')
    await expect(input).toHaveValue('submitted password')
})

test('`TextInput` associates only its own helper and current error through password reconfiguration', async (context) => {
    const page = await renderTextInput(context)
    const input = page.getByLabel('Uncontrolled', { exact: true })
    const sibling = page.getByLabel('Initially empty')
    const helper = 'Use a unique passphrase.'

    for (const reconfigure of [null, 'Change revealable', 'Change type']) {
        if (reconfigure) {
            await page.getByRole('button', { name: reconfigure }).click()
        }
        await expect(input).toHaveAccessibleDescription(helper)
        for (const error of [
            'Use a longer passphrase.',
            'Choose a different passphrase.',
        ]) {
            await page.getByRole('button', { name: 'Change error' }).click()
            await expect(input).toHaveAttribute('aria-invalid', 'true')
            await expect(input).toHaveAccessibleDescription(
                `${helper} ${error}`,
            )
            await expect(sibling).toHaveAccessibleDescription('')
            await expect(sibling).not.toHaveAttribute('aria-invalid', 'true')
        }
        await page.getByRole('button', { name: 'Change error' }).click()
        await expect(input).toHaveAccessibleDescription(helper)
        await expect(input).not.toHaveAttribute('aria-invalid', 'true')
    }
})

test('`TextInput` hides revealed passwords when disabled or reconfigured, without revealing them again when restored', async (context) => {
    const page = await renderTextInput(context)
    const input = page.getByLabel('Uncontrolled', { exact: true })
    const toggle = page.getByRole('button', { name: 'Show password' }).first()

    await input.fill('retained password')
    await toggle.click()
    await expect(input).toHaveAttribute('type', 'text')
    await page.getByRole('button', { name: 'Change disabled' }).click()
    await expect(input).toBeDisabled()
    await expect(toggle).toBeDisabled()
    await expect(input).toHaveAttribute('type', 'password')
    await expect(toggle).toHaveAttribute('aria-pressed', 'false')
    await page.getByRole('button', { name: 'Submit', exact: true }).click()
    await expect(page.getByLabel('Submission')).toHaveText('{}')
    await page.getByRole('button', { name: 'Change disabled' }).click()
    await expect(input).toBeEnabled()
    await expect(toggle).toBeEnabled()
    await expect(input).toHaveAttribute('type', 'password')
    await expect(toggle).toHaveAttribute('aria-pressed', 'false')

    for (const [button, type] of [
        ['Change type', 'text'],
        ['Change revealable', 'password'],
    ]) {
        await toggle.click()
        await expect(input).toHaveAttribute('type', 'text')
        await page.getByRole('button', { name: button }).click()
        await expect(input).toHaveAttribute('type', type)
        await expect(
            page.getByRole('button', { name: 'Show password' }),
        ).toHaveCount(0)
        await page.getByRole('button', { name: button }).click()
        await expect(input).toHaveAttribute('type', 'password')
        await expect(toggle).toHaveAttribute('aria-pressed', 'false')
        await expect(input).toHaveValue('retained password')
    }
})

test('`TextInput` suggests each input its own `datalist` without limiting what the user types', async (context) => {
    const page = await renderTextInput(context)
    const suggestions = (label) =>
        page
            .getByLabel(label, { exact: true })
            .evaluate((input) =>
                Array.from(input.list?.options ?? [], (option) => option.value),
            )

    assert.deepEqual(await suggestions('Manufacturer'), [
        'BMW',
        'Ford',
        'Toyota',
    ])
    assert.deepEqual(await suggestions('First model'), ['Fiesta', 'Focus'])
    assert.deepEqual(await suggestions('Second model'), ['Corolla', 'Yaris'])
    await expect(page.getByLabel('Nickname')).not.toHaveAttribute('list')
    await expect(
        page.getByLabel('Uncontrolled', { exact: true }),
    ).not.toHaveAttribute('list')

    assert.deepEqual(await suggestions('Recent tag'), ['Ford', 'Toyota'])
    await page.getByRole('button', { name: 'Repeat recent tags' }).click()
    await expect
        .poll(() => suggestions('Recent tag'))
        .toEqual(['Toyota', 'Ford'])
    await page.getByRole('button', { name: 'Clear recent tags' }).click()
    await expect(page.getByLabel('Recent tag')).not.toHaveAttribute('list')

    await page.getByLabel('Manufacturer').fill('Tesla')
    await page.getByRole('button', { name: 'Submit suggestions' }).click()
    await expect(page.getByLabel('Suggested values sent')).toContainText(
        '"manufacturer":"Tesla"',
    )

    const password = page.getByLabel('Uncontrolled', { exact: true })
    const passwordSuggestions = page.locator(
        'datalist option[value="Ignored while a password"]',
    )
    await expect(passwordSuggestions).toHaveCount(0)
    await page.getByRole('button', { name: 'Show password' }).first().click()
    await expect(password).not.toHaveAttribute('list')
    await expect(passwordSuggestions).toHaveCount(0)
    await page.getByRole('button', { name: 'Change revealable' }).click()
    await expect(password).not.toHaveAttribute('list')
    await expect(passwordSuggestions).toHaveCount(0)
    await page.getByRole('button', { name: 'Change type' }).click()
    assert.deepEqual(await suggestions('Uncontrolled'), [
        'Ignored while a password',
    ])
    await page.getByRole('button', { name: 'Change type' }).click()
    await expect(password).not.toHaveAttribute('list')
    await expect(passwordSuggestions).toHaveCount(0)
})

function numberField(name, label, type, minValue, maxValue, step) {
    return {
        type: 'text-input',
        key: `order.${name}`,
        props: {
            name,
            label,
            type,
            minValue,
            maxValue,
            step,
            disabled: false,
            required: false,
            helperText: null,
            placeholder: null,
            prefix: null,
            suffix: null,
            maxLength: null,
            datalist: [],
            revealable: false,
            live: null,
        },
    }
}

test('`TextInputField` keeps partial numbers while typing, steps, clamps and snaps them, and submits numbers', async (context) => {
    const dependencies = resolve('laravel-go/demo/node_modules')
    const bundle = await build({
        entryPoints: ['ui/tests/browser/fixtures/text-input-field.tsx'],
        outfile: 'text-input-field.js',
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
    const page = await browser.newPage()
    const submitted = Promise.withResolvers()
    await page.route('http://filament.test/', (route) => {
        if (route.request().method() === 'POST') {
            submitted.resolve(route.request().postDataJSON().state)

            return route.fulfill({ json: { result: null, errors: {} } })
        }

        return route.fulfill({
            contentType: 'text/html',
            body: '<!doctype html><html lang="en"><title>Numbers</title><body><div id="root"></div></body></html>',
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
                key: 'order',
                props: {
                    submitActionLabel: 'Save',
                    state: { quantity: 3, price: 19.9, weight: null },
                },
                schema: [
                    numberField('quantity', 'Quantity', 'integer', 1, 100, 1),
                    numberField('price', 'Price', 'numeric', 0, null, 0.01),
                    numberField('weight', 'Weight', 'numeric', null, null, 1),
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

    const quantity = page.getByLabel('Quantity', { exact: true })
    const price = page.getByLabel('Price', { exact: true })
    const weight = page.getByLabel('Weight', { exact: true })
    const increase = page.getByRole('button', { name: 'Increase quantity' })
    const decrease = page.getByRole('button', { name: 'Decrease quantity' })

    await expect(quantity).toHaveValue('3')
    await expect(price).toHaveValue('19.9')
    await increase.click()
    await expect(quantity).toHaveValue('4')

    await quantity.fill('150')
    await quantity.blur()
    await expect(quantity).toHaveValue('100')
    await expect(increase).toBeDisabled()
    await quantity.fill('1')
    await quantity.blur()
    await expect(decrease).toBeDisabled()

    await weight.pressSequentially('-')
    await expect(weight).toHaveValue('-')
    await weight.pressSequentially('2.')
    await expect(weight).toHaveValue('-2.')
    await weight.blur()
    await expect(weight).toHaveValue('-2')

    await price.fill('19.999')
    await price.blur()
    await expect(price).toHaveValue('20')
    await price.press('ArrowUp')
    await expect(price).toHaveValue('20.01')

    await page.getByRole('button', { name: 'Save' }).click()
    assert.deepEqual(await submitted.promise, {
        quantity: 1,
        price: 20.01,
        weight: -2,
    })
})

function textInputField(name, label, props = {}) {
    return {
        type: 'text-input',
        key: `entry.${name}`,
        props: {
            name,
            label,
            helperText: null,
            required: false,
            disabled: false,
            autofocus: false,
            live: null,
            type: 'text',
            placeholder: null,
            prefix: null,
            suffix: null,
            maxLength: null,
            minValue: null,
            maxValue: null,
            step: 1,
            readOnly: false,
            autocomplete: null,
            autocapitalize: null,
            inputMode: null,
            datalist: [],
            revealable: false,
            ...props,
        },
    }
}

const browserSettingsFields = [
    textInputField('reference', 'Reference', {
        autofocus: true,
        readOnly: true,
        autocomplete: 'off',
        autocapitalize: 'characters',
    }),
    textInputField('kind', 'Kind', { autofocus: true }),
    textInputField('code', 'Code', {
        inputMode: 'numeric',
        autocomplete: 'one-time-code',
        live: { onBlur: false, debounce: 0 },
    }),
    textInputField('query', 'Search', { type: 'search' }),
    textInputField('price', 'Price', {
        type: 'numeric',
        readOnly: true,
        autocomplete: 'off',
        inputMode: 'text',
    }),
]

test('`TextInputField` focuses the first `autofocus` field once, applies browser input settings, and submits read-only values', async (context) => {
    const dependencies = resolve('laravel-go/demo/node_modules')
    const bundle = await build({
        entryPoints: ['ui/tests/browser/fixtures/text-input-field.tsx'],
        outfile: 'text-input-field.js',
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
    const page = await browser.newPage()
    const requests = []
    await page.route('http://filament.test/', (route) => {
        if (route.request().method() === 'POST') {
            requests.push(route.request().postDataJSON())

            return route.fulfill({
                json: { result: null, schema: browserSettingsFields },
            })
        }

        return route.fulfill({
            contentType: 'text/html',
            body: '<!doctype html><html lang="en"><title>Text input field</title><body><div id="root"></div></body></html>',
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
                key: 'entry',
                props: {
                    submitActionLabel: 'Save',
                    state: {
                        reference: 'REF-1',
                        kind: '',
                        code: '',
                        query: '',
                        price: 12,
                    },
                },
                schema: browserSettingsFields,
            },
        ],
    )
    await page.addScriptTag({
        content: bundle.outputFiles.find((file) => file.path.endsWith('.js'))
            .text,
    })

    const reference = page.getByLabel('Reference')
    const code = page.getByLabel('Code')

    await expect(reference).toBeFocused()
    await expect(reference).toHaveAttribute('readonly')
    await expect(reference).toHaveAttribute('autocomplete', 'off')
    await expect(reference).toHaveAttribute('autocapitalize', 'characters')
    await expect(page.getByLabel('Kind')).not.toHaveAttribute('readonly')
    await expect(code).toHaveAttribute('inputmode', 'numeric')
    await expect(code).toHaveAttribute('autocomplete', 'one-time-code')
    await expect(page.getByRole('searchbox', { name: 'Search' })).toBeVisible()
    // A number field takes the same settings, and `inputMode` replaces the
    // keyboard its type chooses.
    const price = page.getByRole('textbox', { name: 'Price' })
    await expect(price).toHaveAttribute('readonly')
    await expect(price).toHaveAttribute('autocomplete', 'off')
    await expect(price).toHaveAttribute('inputmode', 'text')

    await page.keyboard.type('changed')
    await expect(reference).toHaveValue('REF-1')

    await code.click()
    await page.keyboard.type('1234')
    await expect
        .poll(() =>
            requests.some(({ method }) => method === 'afterStateUpdated'),
        )
        .toBe(true)
    // The renders after the change keep the user's focus.
    await expect(code).toHaveValue('1234')
    await expect(code).toBeFocused()

    await page.getByRole('button', { name: 'Save' }).click()
    await expect
        .poll(() => requests.find(({ method }) => method === 'submit')?.state)
        .toMatchObject({ reference: 'REF-1', code: '1234', price: 12 })
})
