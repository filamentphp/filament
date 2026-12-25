import assert from 'node:assert/strict'
import { test } from 'node:test'
import { expect } from 'playwright/test'

import { renderRepeater, repeater } from './fixtures/repeater.mjs'

const duplicate = 'The key field has a duplicate value.'
const field = (name, label, props) => ({
    name,
    label,
    disabled: false,
    required: false,
    helperText: null,
    live: null,
    placeholder: null,
    readOnly: false,
    ...props,
})

function keyValue(items, name = 'meta') {
    const key = `settings.${name}`

    return {
        type: 'key-value',
        key,
        props: field(name, 'Metadata', {
            keyLabel: 'Property',
            valueLabel: 'Setting',
            addActionLabel: 'Add property',
            deleteActionLabel: 'Remove property',
            reorderActionLabel: 'Move property',
            addable: true,
            reorderable: true,
        }),
        schema: items.map((item) => ({
            type: 'repeater-item',
            key: `${key}.${item}`,
            props: { item },
            schema: [
                {
                    type: 'text-input',
                    key: `${key}.${item}.key`,
                    props: field(`${name}.${item}.key`, 'Property', {
                        type: 'text',
                    }),
                },
                {
                    type: 'key-value-input',
                    key: `${key}.${item}.value`,
                    props: field(`${name}.${item}.value`, 'Setting'),
                },
            ],
        })),
    }
}

for (const nested of [false, true]) {
    test(`a key-value field ${nested ? 'inside a repeater ' : ''}keeps focus, errors and value types on their rows through edits, reordering and deletion`, async (context) => {
        const name = nested ? 'products.p.meta' : 'meta'
        const rows = ['x', 'y', 'z']
        const component = (items) => keyValue(items, name)
        const products = repeater(['p'], {
            name: 'products',
            label: 'Products',
        })
        products.schema[0].schema = [component(rows)]
        const requests = []
        const page = await renderRepeater(
            context,
            (route) => {
                const request = route.request().postDataJSON()
                requests.push(request)
                if (request.method === 'submit') {
                    return route.fulfill({
                        json: {
                            result: null,
                            errors: {
                                [`${name}.x.key`]: duplicate,
                                [`${name}.z.key`]: duplicate,
                            },
                        },
                    })
                }
                const items =
                    request.method === 'reorder'
                        ? request.arguments.items
                        : request.state[name].filter(
                              (item) => item !== request.arguments.item,
                          )

                return route.fulfill({
                    json: {
                        result: null,
                        state: { [name]: items },
                        nodes: { [`settings.${name}`]: component(items) },
                    },
                })
            },
            {
                component: nested ? products : component(rows),
                state: {
                    ...(nested && { products: ['p'] }),
                    [name]: rows,
                    [`${name}.x.key`]: 'size',
                    [`${name}.x.value`]: 5,
                    [`${name}.y.key`]: 'color',
                    [`${name}.y.value`]: false,
                    [`${name}.z.key`]: '',
                    [`${name}.z.value`]: null,
                },
                strict: true,
            },
        )
        const keys = page.getByRole('textbox', { name: 'Property' })
        const values = page.getByRole('textbox', { name: 'Setting' })
        await expect(values.nth(0)).toHaveValue('5')
        await expect(values.nth(1)).toHaveValue('false')
        await expect(values.nth(2)).toHaveValue('')

        await keys.nth(2).click()
        await page.keyboard.type('size')
        await expect(keys.nth(2)).toBeFocused()
        await expect(keys.nth(2)).toHaveValue('size')
        await values.nth(2).fill('7')

        await page.getByRole('button', { name: 'Save', exact: true }).click()
        await expect(keys.nth(0)).toBeFocused()
        await expect(keys.nth(0)).toHaveAccessibleDescription(duplicate)
        await expect(keys.nth(1)).not.toHaveAttribute('aria-invalid', 'true')
        await expect(keys.nth(2)).toHaveAccessibleDescription(duplicate)
        const submitted = requests[0].state
        assert.strictEqual(submitted[`${name}.x.value`], 5)
        assert.strictEqual(submitted[`${name}.y.value`], false)
        assert.strictEqual(submitted[`${name}.z.value`], '7')

        const handle = page.getByRole('button', {
            name: 'Move property item 3 of metadata',
            exact: true,
        })
        await handle.press('Space')
        await page.keyboard.press('ArrowUp')
        await page.keyboard.press('Space')
        await expect(values.nth(1)).toHaveValue('7')
        await expect(
            page.getByRole('button', {
                name: 'Move property item 2 of metadata',
                exact: true,
            }),
        ).toBeFocused()
        await expect(keys.nth(1)).toHaveAccessibleDescription(duplicate)
        await expect(keys.nth(2)).not.toHaveAttribute('aria-invalid', 'true')

        await page
            .getByRole('button', {
                name: 'Remove property item 1 of metadata',
                exact: true,
            })
            .click()
        await expect(keys).toHaveCount(2)
        await expect(values.nth(0)).toHaveValue('7')
        await expect(keys.nth(0)).toHaveAccessibleDescription(duplicate)
        await expect(keys.nth(1)).not.toHaveAttribute('aria-invalid', 'true')
        await expect(
            page.getByRole('button', {
                name: 'Move property item 1 of metadata',
                exact: true,
            }),
        ).toBeFocused()
    })
}

for (const local of [true, false]) {
    test(`deleting the last key-value row ${local ? 'in the browser' : 'on the server'} leaves a blank one`, async (context) => {
        const requests = []
        const page = await renderRepeater(
            context,
            (route) => {
                const request = route.request().postDataJSON()
                requests.push(request)

                return route.fulfill({
                    json:
                        request.method === 'delete'
                            ? {
                                  result: null,
                                  state: {
                                      meta: ['n'],
                                      'meta.n.key': '',
                                      'meta.n.value': null,
                                  },
                                  nodes: { 'settings.meta': keyValue(['n']) },
                              }
                            : { result: null },
                })
            },
            {
                component: keyValue(['x']),
                state: {
                    meta: ['x'],
                    'meta.x.key': 'size',
                    'meta.x.value': 5,
                },
                localItems: {
                    limit: 10,
                    fields: {
                        meta: {
                            limit: 5,
                            mode: local ? 'create' : 'existing',
                        },
                    },
                    ...(local && {
                        schema: [keyValue(['__fi__'])],
                        state: {
                            'meta.__fi__.key': '',
                            'meta.__fi__.value': null,
                        },
                    }),
                },
                strict: true,
            },
        )
        await page
            .getByRole('button', { name: 'Remove property item 1 of metadata' })
            .click()
        const key = page.getByRole('textbox', { name: 'Property' })
        await expect(key).toHaveCount(1)
        await expect(key).toHaveValue('')
        await expect(
            page.getByRole('textbox', { name: 'Setting' }),
        ).toHaveValue('')
        await expect(
            page.getByRole('button', { name: 'Add property' }),
        ).toBeFocused()
        assert.deepEqual(
            requests.map(({ method }) => method),
            local ? [] : ['delete'],
        )

        await key.fill('color')
        await page.getByRole('button', { name: 'Save', exact: true }).click()
        await expect.poll(() => requests.at(-1)?.method).toBe('submit')
        const { state } = requests.at(-1)
        const [item] = state.meta
        assert.notEqual(item, 'x')
        assert.deepEqual(state, {
            meta: [item],
            [`meta.${item}.key`]: 'color',
            [`meta.${item}.value`]: null,
        })
    })
}
