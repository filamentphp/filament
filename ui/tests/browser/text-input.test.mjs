import { build } from 'esbuild'
import assert from 'node:assert/strict'
import { resolve } from 'node:path'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'
import { addTheme, assertAccessible } from './fixtures/accessibility.mjs'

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
    await addTheme(page)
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

async function renderTextInputField(context, schema, respond) {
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
    await page.route('http://filament.test/', async (route) => {
        if (route.request().method() === 'POST') {
            return route.fulfill({
                json: await respond(route.request().postDataJSON()),
            })
        }

        return route.fulfill({
            contentType: 'text/html',
            body: '<!doctype html><html lang="en"><title>Numbers</title><body><div id="root"></div></body></html>',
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

test('`TextInputField` follows and removes minimum length expressions for text and revealable passwords', async (context) => {
    const mode = numberField('mode', 'Length mode', 'text', null, null, 1)
    const fields = [
        numberField('code', 'Code', 'text', null, null, 1),
        numberField('password', 'Password', 'password', null, null, 1),
    ]

    for (const field of fields) {
        field.props.minLength = 3
        field.props.revealable = field.props.type === 'password'
        field.expressions = {
            minLength: {
                if: [
                    { eq: [{ state: 'mode' }, { value: 'off' }] },
                    { value: 0 },
                    {
                        if: [
                            { eq: [{ state: 'mode' }, { value: 'long' }] },
                            { value: 6 },
                            { value: 3 },
                        ],
                    },
                ],
            },
        }
    }

    const page = await renderTextInputField(
        context,
        [
            {
                type: 'form',
                key: 'lengths',
                props: {
                    submitActionLabel: 'Save',
                    state: { mode: '', code: '', password: '' },
                },
                schema: [mode, ...fields],
            },
        ],
        () => ({ result: null }),
    )
    await addTheme(page)
    const code = page.getByLabel('Code', { exact: true })
    const password = page.getByLabel('Password', { exact: true })

    const valid = (input) => input.evaluate((element) => element.validity.valid)
    await code.fill('🙂a')
    await password.fill('🙂a')
    assert.equal(await valid(code), false)
    assert.equal(await valid(password), false)
    await code.fill('🙂e\u0301')
    await password.fill('abcd')
    assert.equal(await valid(code), true)
    assert.equal(await valid(password), true)
    await page.getByLabel('Length mode').fill('long')
    assert.equal(await valid(code), false)
    assert.equal(await valid(password), false)
    await page.getByRole('button', { name: 'Show password' }).click()
    await expect(password).toHaveAttribute('type', 'text')
    assert.equal(await valid(password), false)
    await assertAccessible(page)

    await page.getByLabel('Length mode').fill('off')
    assert.equal(await valid(code), true)
    assert.equal(await valid(password), true)
    await expect(code).toHaveValue('🙂e\u0301')
    await expect(password).toHaveValue('abcd')
})

test('`TextInputField` caps typing, paste and completed composition by code point and leaves cleanup to the server', async (context) => {
    const symbol = numberField('symbol', 'Symbol', 'text', null, null, null)
    const code = numberField('code', 'Code', 'password', null, null, null)
    const email = numberField('email', 'Email', 'email', null, null, null)
    const amount = numberField('amount', 'Amount', 'integer', null, null, 1)
    email.props.maxLength = 7
    symbol.props.maxLength = 1
    code.props.maxLength = 3
    code.props.revealable = true
    amount.props.hasStateCleanup = true
    amount.props.maxLength = 4
    const submitted = Promise.withResolvers()
    const page = await renderTextInputField(
        context,
        [
            {
                type: 'form',
                key: 'limits',
                props: {
                    submitActionLabel: 'Save',
                    state: {
                        symbol: '',
                        code: '',
                        amount: null,
                        email: 'a@b.com',
                    },
                },
                schema: [symbol, code, amount, email],
            },
        ],
        (request) => {
            submitted.resolve(request.state)
            return { result: null }
        },
    )
    const input = page.getByLabel('Symbol')
    await input.focus()
    await page.keyboard.insertText('🙂')
    await page.keyboard.type('a')
    await expect(input).toHaveValue('🙂')
    await input.fill('')
    const session = await page.context().newCDPSession(page)
    await session.send('Input.imeSetComposition', {
        text: 'nihon',
        selectionStart: 5,
        selectionEnd: 5,
    })
    await expect(input).toHaveValue('nihon')
    await session.send('Input.insertText', { text: '日本' })
    await expect(input).toHaveValue('日')

    const raw = page.getByLabel('Amount')
    await raw.fill('🙂extra')
    await raw.selectText()
    await page.keyboard.press('Control+c')
    const password = page.getByLabel('Code', { exact: true })
    await password.fill('a1b')
    await password.evaluate((element) => element.setSelectionRange(1, 2))
    await page.keyboard.press('Control+v')
    await expect(password).toHaveValue('a🙂b')
    const address = page.getByLabel('Email')
    await address.focus()
    await page.keyboard.press('Home')
    await page.keyboard.type('x')
    await expect(address).toHaveValue('a@b.com')
    await page.getByLabel('Amount').fill('$1,200')
    await page.getByRole('button', { name: 'Save' }).click()
    assert.deepEqual(await submitted.promise, {
        symbol: '日',
        code: 'a🙂b',
        email: 'a@b.com',
        amount: '$1,200',
    })
})

test('`TextInputField` keeps partial numbers while typing, steps, clamps and snaps them, and submits numbers', async (context) => {
    const submitted = Promise.withResolvers()
    const page = await renderTextInputField(
        context,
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
        (request) => {
            submitted.resolve(request.state)

            return { result: null, outcome: 'halt' }
        },
    )

    const quantity = page.getByLabel('Quantity', { exact: true })
    const price = page.getByLabel('Price', { exact: true })
    const weight = page.getByLabel('Weight', { exact: true })
    const increase = page.getByRole('button', { name: 'Increase quantity' })
    const decrease = page.getByRole('button', { name: 'Decrease quantity' })

    await expect(quantity).toHaveValue('3')
    await expect(price).toHaveValue('19.9')
    await increase.click()
    await expect(quantity).toHaveValue('4')
    await quantity.press('Alt+ArrowUp')
    await quantity.blur()
    await expect(quantity).toHaveValue('5')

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
    await price.press('Alt+ArrowUp')
    await price.blur()
    await expect(price).toHaveValue('20.02')

    await page.getByRole('button', { name: 'Save' }).click()
    assert.deepEqual(await submitted.promise, {
        quantity: 1,
        price: 20.02,
        weight: -2,
    })
})

for (const [type, step, text] of [
    ['numeric', null, '1000000000000000.01'],
    ['numeric', 0.01, '1000000000000000.01'],
    ['integer', 1, '9007199254740993'],
]) {
    test(`\`${type}\` with step ${step} preserves imprecise text for validation`, async (context) => {
        const submissions = []
        const page = await renderTextInputField(
            context,
            [
                {
                    type: 'form',
                    key: 'order',
                    props: {
                        submitActionLabel: 'Save',
                        state: { amount: null },
                    },
                    schema: [
                        numberField('amount', 'Amount', type, null, null, step),
                    ],
                },
            ],
            (request) => {
                submissions.push(request.state.amount)
                return { result: null, outcome: 'halt' }
            },
        )
        const input = page.getByLabel('Amount', { exact: true })
        await input.fill(text.slice(0, -1))
        await input.pressSequentially(text.slice(-1))
        await expect(input).toBeFocused()
        await input.press('Enter')
        await expect.poll(() => submissions).toEqual([text])
        await input.blur()
        await expect(input).toHaveValue(text)
        await page.getByRole('button', { name: 'Save' }).click()
        await expect.poll(() => submissions).toEqual([text, text])
        await input.fill('0012.00')
        await input.blur()
        await page.getByRole('button', { name: 'Save' }).click()
        await expect.poll(() => submissions).toEqual([text, text, 12])
        if (type === 'integer') {
            await input.fill('9007199254740991')
            await input.blur()
            await expect(input).toHaveValue('9007199254740991')
            await expect(
                page.getByRole('button', { name: 'Decrease amount' }),
            ).toHaveCount(0)
            await page.getByRole('button', { name: 'Save' }).click()
            await expect
                .poll(() => submissions.at(-1))
                .toBe(Number.MAX_SAFE_INTEGER)
        }
    })
}

test('copying a corrected number keeps the edit until a live field blurs, even when copying fails', async (context) => {
    const requests = []
    const amount = numberField('amount', 'Amount', 'numeric', null, null, 1)
    amount.props.copyable = true
    amount.props.live = { debounce: 0, onBlur: true }
    const page = await renderTextInputField(
        context,
        [
            {
                type: 'form',
                key: 'order',
                props: {
                    submitActionLabel: 'Save',
                    state: { amount: 'invalid' },
                },
                schema: [amount],
            },
        ],
        (request) => {
            requests.push(request)

            return { result: null }
        },
    )
    const input = page.getByLabel('Amount', { exact: true })
    await input.fill('0012')
    await page.getByRole('button', { name: 'Copy amount' }).click()
    await expect(page.getByRole('status')).toContainText(['copy it manually'])
    await expect(input).toBeFocused()
    await expect(input).toHaveValue('0012')
    assert.equal(requests.length, 0)

    await input.press('Tab')
    await expect(input).toHaveValue('12')
    await expect
        .poll(() => requests.map((request) => request.state))
        .toEqual([{ amount: 12 }])
})

test('`TextInputField` preserves and submits values when its type changes between text and numbers', async (context) => {
    const submissions = []
    const amount = numberField('amount', 'Amount', 'text', null, null, 0.01)
    amount.expressions = { type: { state: 'mode' } }
    const page = await renderTextInputField(
        context,
        [
            {
                type: 'form',
                key: 'order',
                props: {
                    submitActionLabel: 'Save',
                    state: { mode: 'text', amount: ' -12.50 ' },
                },
                schema: [
                    numberField('mode', 'Input type', 'text', null, null, 1),
                    amount,
                ],
            },
        ],
        (request) => {
            submissions.push(request.state)

            return { result: null, outcome: 'halt' }
        },
    )
    const inputType = page.getByLabel('Input type', { exact: true })
    const input = page.getByLabel('Amount', { exact: true })
    const save = page.getByRole('button', { name: 'Save' })

    await expect(input).toHaveValue(' -12.50 ')
    await inputType.fill('numeric')
    await expect(input).toHaveValue('-12.5')
    await save.click()
    await expect
        .poll(() => submissions.at(-1))
        .toEqual({ mode: 'numeric', amount: -12.5 })

    await inputType.fill('text')
    await expect(input).toHaveValue('-12.5')
    await input.fill('-7.25')
    await inputType.fill('integer')
    await expect(input).toHaveValue('-7.25')
    await save.click()
    await expect
        .poll(() => submissions.at(-1))
        .toEqual({ mode: 'integer', amount: -7.25 })

    await inputType.fill('text')
    await expect(input).toHaveValue('-7.25')
    await save.click()
    await expect
        .poll(() => submissions.at(-1))
        .toEqual({ mode: 'text', amount: '-7.25' })

    await input.fill('')
    await inputType.fill('numeric')
    await expect(input).toHaveValue('')
    await save.click()
    await expect
        .poll(() => submissions.at(-1))
        .toEqual({ mode: 'numeric', amount: null })

    await inputType.fill('text')
    await input.fill('hello')
    await inputType.fill('numeric')
    await expect(input).toHaveValue('hello')
    await save.click()
    await expect
        .poll(() => submissions.at(-1))
        .toEqual({ mode: 'numeric', amount: 'hello' })
    await input.fill('-')
    await input.pressSequentially('7.')
    await expect(input).toBeFocused()
    await expect(input).toHaveValue('-7.')
    await input.pressSequentially('25')
    await expect(input).toBeFocused()
    await input.blur()
    await save.click()
    await expect
        .poll(() => submissions.at(-1))
        .toEqual({ mode: 'numeric', amount: -7.25 })

    await inputType.fill('text')
    await input.fill('1000000000000000.01')
    await inputType.fill('numeric')
    await save.click()
    await expect
        .poll(() => submissions.at(-1))
        .toEqual({ mode: 'numeric', amount: '1000000000000000.01' })

    for (const text of ['0.0000001', '-0.0000001', '1000000000000000000000']) {
        await inputType.fill('text')
        await input.fill(text)
        await inputType.fill('numeric')
        await save.click()
        await expect
            .poll(() => submissions.at(-1))
            .toEqual({ mode: 'numeric', amount: Number(text) })
        await inputType.fill('text')
        await expect(input).toHaveValue(text)
        await save.click()
        await expect
            .poll(() => submissions.at(-1))
            .toEqual({ mode: 'text', amount: text })
    }
})

test('`TextInputField` converts type-changing responses before queued submits without scheduling another update', async (context) => {
    for (const partial of [false, true, 'new']) {
        const requests = []
        const started = Promise.withResolvers()
        const released = Promise.withResolvers()
        const amount = numberField('amount', 'Amount', 'text', null, null, 0.01)
        amount.props.live = { debounce: 0, onBlur: false }
        const mode = numberField('mode', 'Input type', 'text', null, null, 1)
        mode.props.live = { debounce: 0, onBlur: false }
        const numericAmount = {
            ...amount,
            props: { ...amount.props, type: 'numeric' },
        }
        if (partial === 'new') {
            numericAmount.key = 'order.new-amount'
        }
        const page = await renderTextInputField(
            context,
            [
                {
                    type: 'form',
                    key: 'order',
                    props: {
                        submitActionLabel: 'Save',
                        state: { mode: 'text', amount: '17.25' },
                    },
                    schema: [mode, amount],
                },
            ],
            async (request) => {
                requests.push(request)
                if (request.method === 'afterStateUpdated') {
                    started.resolve()
                    await released.promise

                    return partial === true
                        ? {
                              result: null,
                              nodes: { 'order.amount': numericAmount },
                          }
                        : {
                              result: null,
                              state: { amount: '17.25' },
                              schema: [mode, numericAmount],
                          }
                }

                return { result: null, outcome: 'halt' }
            },
        )
        await page.getByLabel('Input type').fill('numeric')
        await started.promise
        await page.getByRole('button', { name: 'Save' }).click()
        released.resolve()
        await expect
            .poll(() => requests.find((request) => request.method === 'submit'))
            .toMatchObject({
                state: {
                    mode: 'numeric',
                    amount: partial === 'new' ? '17.25' : 17.25,
                },
                updated: partial === 'new' ? [] : ['amount'],
                old: partial === 'new' ? {} : { amount: '17.25' },
            })
        await expect(page.getByRole('button', { name: 'Save' })).toBeEnabled()
        await page.clock.install()
        await page.clock.runFor(1000)
        assert.deepEqual(
            requests.map((request) => request.method),
            ['afterStateUpdated', 'submit'],
        )
        await page.close()
    }
})

test('a submit consumes pending live timers without sending later edits before blur', async (context) => {
    const title = numberField('title', 'Title', 'text', null, null, 1)
    title.props.live = { debounce: 1000, onBlur: false }
    const notes = numberField('notes', 'Notes', 'text', null, null, 1)
    notes.props.live = { debounce: null, onBlur: true }
    const requests = []
    const page = await renderTextInputField(
        context,
        [
            {
                type: 'form',
                key: 'order',
                props: {
                    submitActionLabel: 'Save',
                    successNotification: { title: 'Saved' },
                    state: { title: '', notes: '' },
                },
                schema: [title, notes],
            },
        ],
        (request) => {
            requests.push(request)

            return request.method === 'submit'
                ? {
                      result: null,
                      submitted: {
                          state: request.state,
                          schema: [title, notes],
                      },
                  }
                : { result: null }
        },
    )
    await page.clock.install()
    await page.getByLabel('Title').fill('Invoice')
    const save = page.getByRole('button', { name: 'Save' })
    await save.click()
    await expect(
        page
            .getByRole('region', { name: 'Notifications' })
            .getByRole('listitem'),
    ).toHaveText(['Saved'])
    const editor = page.getByLabel('Notes')
    await editor.fill('Incomplete')
    await page.clock.runFor(1100)
    await editor.fill('Complete')
    await editor.blur()
    await page.clock.runFor(1)
    await expect.poll(() => requests.at(-1)?.state.notes).toBe('Complete')
    assert.deepEqual(
        requests.map(({ method, updated }) => [method, updated]),
        [
            ['submit', ['title']],
            ['afterStateUpdated', ['notes']],
        ],
    )
})

test('`TextInputField` keeps its pending debounce when a local type expression changes', async (context) => {
    const requests = []
    const amount = numberField('amount', 'Amount', 'text', null, null, 0.01)
    amount.props.live = { debounce: 300, onBlur: false }
    amount.expressions = { type: { state: 'mode' } }
    const page = await renderTextInputField(
        context,
        [
            {
                type: 'form',
                key: 'order',
                props: {
                    submitActionLabel: 'Save',
                    state: { mode: 'text', amount: '12' },
                },
                schema: [
                    numberField('mode', 'Input type', 'text', null, null, 1),
                    amount,
                ],
            },
        ],
        (request) => {
            requests.push(request)

            return { result: null }
        },
    )
    await page.clock.install()
    await page.getByLabel('Amount', { exact: true }).fill('18.75')
    await page.getByLabel('Input type').fill('numeric')
    assert.equal(requests.length, 0)
    await page.clock.runFor(350)
    await expect.poll(() => requests.length).toBe(1)
    assert.deepEqual(requests[0].state, { mode: 'numeric', amount: 18.75 })
    await page.clock.runFor(1000)
    assert.equal(requests.length, 1)
})

test('`TextInputField` rejects cyclic type expressions without publishing or sending intermediate values', async (context) => {
    for (const crossField of [false, true]) {
        const requests = []
        const errors = []
        const left = numberField('left', 'Left', 'text', null, null, 1)
        const right = numberField('right', 'Right', 'text', null, null, 1)
        const active = { eq: [{ state: 'mode' }, { value: 'go' }] }
        left.expressions = {
            type: {
                if: [
                    {
                        all: [
                            active,
                            {
                                eq: [
                                    { state: crossField ? 'right' : 'left' },
                                    { value: '12' },
                                ],
                            },
                        ],
                    },
                    { value: 'numeric' },
                    { value: 'text' },
                ],
            },
        }
        if (crossField) {
            right.expressions = {
                type: {
                    if: [
                        {
                            all: [
                                active,
                                { eq: [{ state: 'left' }, { value: 12 }] },
                            ],
                        },
                        { value: 'numeric' },
                        { value: 'text' },
                    ],
                },
            }
        }
        const page = await renderTextInputField(
            context,
            [
                {
                    type: 'form',
                    key: 'order',
                    props: {
                        submitActionLabel: 'Save',
                        state: { mode: 'safe', left: '12', right: '12' },
                    },
                    schema: [
                        numberField(
                            'mode',
                            'Input type',
                            'text',
                            null,
                            null,
                            1,
                        ),
                        left,
                        right,
                    ],
                },
            ],
            (request) => {
                requests.push(request)

                return { result: null }
            },
        )
        page.on('pageerror', (error) => errors.push(error.message))
        await page.getByLabel('Input type').fill('go')
        await expect
            .poll(() => errors)
            .toEqual([
                'Filament cannot settle the field representations. Check for cyclic or excessively interdependent dynamic input types.',
            ])
        await page.getByRole('button', { name: 'Save' }).click()
        await expect.poll(() => requests.length).toBe(1)
        assert.deepEqual(requests[0].state, {
            mode: 'safe',
            left: '12',
            right: '12',
        })
        await page.close()
    }
})

test('`TextInputField` leaves initial invalid values visible and does not send unchanged invalid text on blur', async (context) => {
    const requests = []
    const amount = numberField('amount', 'Amount', 'numeric', null, null, 1)
    amount.props.live = { debounce: 100, onBlur: false }
    const page = await renderTextInputField(
        context,
        [
            {
                type: 'form',
                key: 'order',
                props: {
                    submitActionLabel: 'Save',
                    state: { note: '', amount: 'bad' },
                },
                schema: [
                    numberField('note', 'Note', 'text', null, null, 1),
                    amount,
                ],
            },
        ],
        (request) => {
            requests.push(request)

            return { result: null }
        },
    )
    await page.clock.install()
    await expect(page.getByLabel('Amount', { exact: true })).toHaveValue('bad')
    await page.getByLabel('Note', { exact: true }).fill('pending')
    await page.getByLabel('Amount', { exact: true }).focus()
    await page.getByLabel('Amount', { exact: true }).blur()
    await page.clock.runFor(1000)
    assert.equal(requests.length, 0)
    await page.getByRole('button', { name: 'Save' }).click()
    await expect.poll(() => requests.length).toBe(1)
    assert.deepEqual(requests[0].state, { note: 'pending', amount: 'bad' })
})

test('a type-changing response that cannot settle shows a reload error and blocks queued writes', async (context) => {
    const requests = []
    const started = Promise.withResolvers()
    const released = Promise.withResolvers()
    const amount = numberField('amount', 'Amount', 'text', null, null, 1)
    const mode = numberField('mode', 'Input type', 'text', null, null, 1)
    mode.props.live = { debounce: 0, onBlur: false }
    const cyclicAmount = {
        ...amount,
        expressions: {
            type: {
                if: [
                    { eq: [{ state: 'amount' }, { value: '12' }] },
                    { value: 'numeric' },
                    { value: 'text' },
                ],
            },
        },
    }
    const page = await renderTextInputField(
        context,
        [
            {
                type: 'form',
                key: 'order',
                props: {
                    submitActionLabel: 'Save',
                    state: { mode: 'text', amount: '12' },
                },
                schema: [mode, amount],
            },
        ],
        async (request) => {
            requests.push(request)
            started.resolve()
            await released.promise

            return { result: null, schema: [mode, cyclicAmount] }
        },
    )
    await page.getByLabel('Input type').fill('numeric')
    await started.promise
    await page.getByRole('button', { name: 'Save' }).click()
    released.resolve()
    await expect(page.getByRole('alert')).toHaveText(
        "The form couldn't be updated. Reload the page to continue.",
    )
    await expect(
        page.getByRole('button', { name: 'Save' }),
    ).not.toHaveAttribute('aria-disabled', 'true')
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(
        page.getByRole('button', { name: 'Save' }),
    ).not.toHaveAttribute('aria-disabled', 'true')
    assert.equal(requests.length, 1)
    await expect(page.getByLabel('Amount', { exact: true })).toHaveValue('12')
})

function maskedField(name, label, mask, type = 'text') {
    const field = numberField(name, label, type, null, null, null)
    field.key = `masks.${name}`
    field.props.mask = mask

    return field
}

const caretOf = (input) => input.evaluate((element) => element.selectionStart)

test('`TextInputField` formats masked text as the user types, pastes and composes, with the caret on the typed characters', async (context) => {
    const submitted = Promise.withResolvers()
    const phone = maskedField('phone', 'Phone', '(999) 999-9999', 'tel')
    const card = maskedField('card', 'Card number', { name: 'cardNumber' })
    const initials = maskedField('initials', 'Initials', 'aa-aa')
    const amount = maskedField(
        'amount',
        'Amount',
        {
            name: 'money',
            arguments: {
                decimalSeparator: '.',
                thousandsSeparator: ',',
                precision: 2,
            },
        },
        'numeric',
    )
    amount.props.hasStateCleanup = true
    const minutes = maskedField('minutes', 'Minutes', '99', 'integer')
    minutes.props.suffix = 'min'
    minutes.props.step = 1
    const page = await renderTextInputField(
        context,
        [
            {
                type: 'form',
                key: 'masks',
                props: {
                    submitActionLabel: 'Save',
                    state: {
                        phone: '5551234567',
                        card: '',
                        initials: '',
                        amount: 1234.5,
                        minutes: 0,
                    },
                },
                schema: [phone, card, initials, amount, minutes],
            },
        ],
        (request) => {
            submitted.resolve(request.state)
            return { result: null }
        },
    )

    // Values from the server show formatted.
    const phoneInput = page.getByLabel('Phone')
    await expect(phoneInput).toHaveValue('(555) 123-4567')
    await expect(page.getByLabel('Amount')).toHaveValue('1,234.5')
    await expect(page.getByLabel('Minutes')).toHaveValue('0')
    await expect(page.getByLabel('Minutes')).toHaveAttribute('type', 'text')

    await phoneInput.fill('')
    await phoneInput.pressSequentially('555123')
    await expect(phoneInput).toHaveValue('(555) 123')
    await phoneInput.evaluate((element) => element.setSelectionRange(6, 6))
    await page.keyboard.type('9')
    await expect(phoneInput).toHaveValue('(555) 912-3')
    assert.equal(await caretOf(phoneInput), 7)
    await page.keyboard.press('Backspace')
    await expect(phoneInput).toHaveValue('(555) 123')
    assert.equal(await caretOf(phoneInput), 6)
    await page.keyboard.press('End')
    await page.keyboard.type('4x5')
    await expect(phoneInput).toHaveValue('(555) 123-45')
    await phoneInput.evaluate((element) => element.setSelectionRange(9, 9))
    await page.keyboard.press('Delete')
    await expect(phoneInput).toHaveValue('(555) 123-45')
    assert.equal(await caretOf(phoneInput), 10)
    await page.keyboard.press('Delete')
    await expect(phoneInput).toHaveValue('(555) 123-5')
    await phoneInput.selectText()
    await page.keyboard.insertText('555.987.6543 ext. 2')
    await expect(phoneInput).toHaveValue('(555) 987-6543')

    const cardInput = page.getByLabel('Card number')
    await cardInput.pressSequentially('378282246310005')
    await expect(cardInput).toHaveValue('3782 822463 10005')
    await cardInput.fill('4111111111111111')
    await expect(cardInput).toHaveValue('4111 1111 1111 1111')

    // Composition shows the text the input method offers, then formats what it commits.
    const initialsInput = page.getByLabel('Initials')
    await initialsInput.focus()
    const session = await page.context().newCDPSession(page)
    await session.send('Input.imeSetComposition', {
        text: 'とうきょう',
        selectionStart: 5,
        selectionEnd: 5,
    })
    await expect(initialsInput).toHaveValue('とうきょう')
    await session.send('Input.insertText', { text: '東京都庁' })
    await expect(initialsInput).toHaveValue('東京-都庁')

    const amountInput = page.getByLabel('Amount')
    await amountInput.fill('')
    await amountInput.pressSequentially('9876543.219')
    await expect(amountInput).toHaveValue('9,876,543.21')
    await page.getByLabel('Minutes').fill('75x')
    await expect(page.getByLabel('Minutes')).toHaveValue('75')
    await page.getByLabel('Minutes').press('Tab')
    await expect(page.getByLabel('Minutes')).toHaveValue('75')

    await page.getByRole('button', { name: 'Save' }).click()
    assert.deepEqual(await submitted.promise, {
        phone: '(555) 987-6543',
        card: '4111 1111 1111 1111',
        initials: '東京-都庁',
        amount: '9,876,543.21',
        minutes: '75',
    })
})

test('a masked `TextInputField` keeps server values and newer typing, and reformats when its mask expression changes', async (context) => {
    const requests = []
    const released = Promise.withResolvers()
    const country = maskedField('country', 'Country', null)
    country.props.live = { debounce: 0, onBlur: true }
    const phone = maskedField('phone', 'Phone', '(999) 999-9999', 'tel')
    const postcode = maskedField('postcode', 'Postcode', '99999')
    postcode.expressions = {
        mask: {
            if: [
                { eq: [{ state: 'country' }, { value: 'GB' }] },
                { value: '999 99' },
                { value: '99999' },
            ],
        },
    }
    const page = await renderTextInputField(
        context,
        [
            {
                type: 'form',
                key: 'masks',
                props: {
                    submitActionLabel: 'Save',
                    state: { country: '', phone: '', postcode: '' },
                },
                schema: [country, phone, postcode],
            },
        ],
        async (request) => {
            requests.push(request)
            if (request.method === 'afterStateUpdated') {
                await released.promise
                // A hook fills an unformatted number, which the user has since replaced.
                return { result: null, state: { phone: '5550000000' } }
            }

            return { result: null }
        },
    )

    await page.getByLabel('Postcode').fill('sw1a1aa12345')
    await expect(page.getByLabel('Postcode')).toHaveValue('11123')
    await page.getByLabel('Country').fill('GB')
    await page.getByLabel('Country').press('Tab')
    // The new mask formats the untouched postcode, since that loses nothing.
    await expect(page.getByLabel('Postcode')).toHaveValue('111 23')
    await expect
        .poll(() => requests.map((request) => request.method))
        .toEqual(['afterStateUpdated'])
    await page.getByLabel('Phone').fill('2125550123')
    released.resolve()
    await expect(page.getByLabel('Phone')).toHaveValue('(212) 555-0123')

    await page.getByRole('button', { name: 'Save' }).click()
    await expect
        .poll(() => requests.find((request) => request.method === 'submit'))
        .toMatchObject({
            state: {
                country: 'GB',
                phone: '(212) 555-0123',
                postcode: '111 23',
            },
        })
})

test('a masked `TextInputField` formats an untouched server value without changing what it submits', async (context) => {
    const submitted = Promise.withResolvers()
    const phone = maskedField('phone', 'Phone', '(999) 999-9999', 'tel')
    const fax = maskedField('fax', 'Fax', '(999) 999-9999', 'tel')
    const page = await renderTextInputField(
        context,
        [
            {
                type: 'form',
                key: 'masks',
                props: {
                    submitActionLabel: 'Save',
                    state: {
                        phone: '5551234567',
                        fax: '+1 555 123 4567',
                    },
                },
                schema: [phone, fax],
            },
        ],
        (request) => {
            submitted.resolve(request.state)
            return { result: null }
        },
    )

    await expect(page.getByLabel('Phone')).toHaveValue('(555) 123-4567')
    // Formatting would drop the `+1`, so the fax number shows as it's stored.
    await expect(page.getByLabel('Fax')).toHaveValue('+1 555 123 4567')
    await page.getByRole('button', { name: 'Save' }).click()
    assert.deepEqual(await submitted.promise, {
        phone: '5551234567',
        fax: '+1 555 123 4567',
    })
})
