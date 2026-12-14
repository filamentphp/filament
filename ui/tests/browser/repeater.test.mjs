import axe from 'axe-core'
import { build } from 'esbuild'
import assert from 'node:assert/strict'
import { resolve } from 'node:path'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

const memberColumn = {
    label: 'Member',
    alignment: 'start',
    width: null,
    hiddenHeaderLabel: false,
    wrapHeader: false,
}

function repeater(
    items,
    {
        name = 'members',
        label = 'Members',
        addActionLabel = 'Add member',
        disabled = false,
        addable = true,
        reorderable = true,
        addBetween = false,
        addBetweenActionLabel = 'Insert between',
        addActionAlignment = 'start',
        simple = false,
        itemProps = () => ({}),
    } = {},
) {
    return {
        type: 'repeater',
        key: `settings.${name}`,
        props: {
            name,
            label,
            addActionLabel,
            addable,
            reorderable,
            addBetween,
            addBetweenActionLabel,
            addActionAlignment,
            simple,
            disabled,
            required: false,
            helperText: null,
            live: null,
        },
        schema: items.map((item) => ({
            type: 'repeater-item',
            key: `settings.${name}.${item}`,
            props: { item, ...itemProps(item) },
            schema: [
                {
                    type: 'text-input',
                    key: `settings.${name}.${item}.name`,
                    props: {
                        name: `${name}.${item}.name`,
                        label: 'Member name',
                        type: 'text',
                        disabled,
                        required: false,
                        helperText: null,
                        live: null,
                    },
                },
            ],
        })),
    }
}

async function renderRepeater(
    context,
    method,
    {
        direction = 'ltr',
        state = {
            members: ['ada', 'grace', 'linus'],
            'members.ada.name': 'Ada',
            'members.grace.name': 'Grace',
            'members.linus.name': 'Linus',
        },
        component = repeater(state.members),
        localItems,
        schema = [component],
    } = {},
) {
    const dependencies = resolve('laravel-go/demo/node_modules')
    const bundle = await build({
        entryPoints: ['ui/tests/browser/fixtures/repeater.tsx'],
        outfile: 'repeater.js',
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
    const page = await browser.newPage()
    await page.route('http://filament.test/', (route) => {
        if (route.request().method() === 'POST') {
            return method(route)
        }

        return route.fulfill({
            contentType: 'text/html',
            body: `<!doctype html><html lang="en" dir="${direction}"><title>Repeater</title><body><header><h1>Teams</h1></header><main id="root"></main></body></html>`,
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
                props: { submitActionLabel: 'Save', state, localItems },
                schema,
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

    return page
}

for (const direction of ['ltr', 'rtl']) {
    test(
        `\`RepeaterItem\` actions have one tab stop, navigate ${direction} and preserve focus through writes`,
        { timeout: 15_000 },
        async (context) => {
            const release = Promise.withResolvers()
            context.after(() => release.resolve())
            let writes = 0
            const page = await renderRepeater(
                context,
                async (route) => {
                    writes++
                    if (writes === 1) {
                        await release.promise
                    }
                    const request = route.request().postDataJSON()
                    const members =
                        request.method === 'reorder'
                            ? request.arguments.items
                            : request.state.members.filter(
                                  (item) => item !== request.arguments.item,
                              )

                    return route.fulfill({
                        json: {
                            result: null,
                            state: { members },
                            nodes: { 'settings.members': repeater(members) },
                        },
                    })
                },
                { direction },
            )

            const first = page.getByRole('toolbar', {
                name: 'Actions for item 1 of members',
                exact: true,
            })
            const moveUp = first.getByRole('button', {
                name: 'Move up item 1 of members',
                exact: true,
            })
            const moveDown = first.getByRole('button', {
                name: 'Move down item 1 of members',
                exact: true,
            })
            const forward = direction === 'ltr' ? 'ArrowRight' : 'ArrowLeft'
            const backward = direction === 'ltr' ? 'ArrowLeft' : 'ArrowRight'
            const tooltip = page.getByRole('tooltip')

            await page.getByRole('button', { name: 'Before repeater' }).focus()
            await page.keyboard.press('Tab')
            await expect(moveDown).toBeFocused()
            await expect(tooltip).toHaveText('Move down')
            await moveDown.press(backward)
            await expect(moveUp).toBeFocused()
            await expect(moveUp).toHaveAttribute('aria-disabled', 'true')
            await expect(tooltip).toHaveText('Move up')
            await expect(moveUp).toHaveAccessibleDescription('Move up')
            await page.keyboard.press('Escape')
            await expect(tooltip).toBeHidden()
            await expect(moveUp).toBeFocused()
            await moveUp.press('Enter')
            await expect
                .poll(() =>
                    page
                        .getByRole('textbox')
                        .evaluateAll((inputs) =>
                            inputs.map((input) => input.value),
                        ),
                )
                .toEqual(['Ada', 'Grace', 'Linus'])
            await moveUp.press(forward)
            await expect(moveDown).toBeFocused()
            await moveDown.press(backward)
            await expect(moveUp).toBeFocused()
            await moveUp.press(backward)
            await expect(
                first.getByRole('button', {
                    name: 'Delete item 1 of members',
                    exact: true,
                }),
            ).toBeFocused()
            await expect(tooltip).toHaveText('Delete')
            await page.keyboard.press('Tab')
            await expect(page.getByRole('textbox').first()).toBeFocused()
            await page.keyboard.press('Shift+Tab')
            await expect(
                first.getByRole('button', {
                    name: 'Delete item 1 of members',
                    exact: true,
                }),
            ).toBeFocused()

            await page.keyboard.press(backward)
            await page.keyboard.press(backward)
            await expect(moveDown).toBeFocused()
            await moveDown.press('Space')
            await expect.poll(() => writes).toBe(1)
            for (const action of await first.getByRole('button').all()) {
                await expect(action).toHaveAttribute('aria-disabled', 'true')
            }
            await expect(moveDown).toBeFocused()
            await moveDown.press('Space')
            release.resolve()
            const moved = page.getByRole('toolbar', {
                name: 'Actions for item 2 of members',
                exact: true,
            })
            await expect(
                moved.getByRole('button', {
                    name: 'Move down item 2 of members',
                    exact: true,
                }),
            ).toBeFocused()
            await expect
                .poll(() =>
                    page
                        .getByRole('textbox')
                        .evaluateAll((inputs) =>
                            inputs.map((input) => input.value),
                        ),
                )
                .toEqual(['Grace', 'Ada', 'Linus'])

            await page.keyboard.press(forward)
            await page.keyboard.press(forward)
            await page.keyboard.press('Enter')
            await expect
                .poll(() =>
                    page
                        .getByRole('textbox')
                        .evaluateAll((inputs) =>
                            inputs.map((input) => input.value),
                        ),
                )
                .toEqual(['Grace', 'Linus'])
            await expect(
                page.getByRole('button', {
                    name: 'Move up item 2 of members',
                    exact: true,
                }),
            ).toBeFocused()
            assert.equal(writes, 2)
        },
    )
}

test('`RepeaterField` edits an empty list and its preview locally and submits only surviving changes', async (context) => {
    const requests = []
    const members = (items) => ({
        ...repeater(items, { addBetween: true, addActionLabel: '' }),
        expressions: {
            label: {
                if: [
                    { filled: { state: 'members' } },
                    { value: 'API users' },
                    { value: 'Members' },
                ],
            },
        },
    })
    const template = members(['__fi__'])
    const path = 'members.__fi__.name'
    const preview = {
        type: 'repeatable-entry',
        props: { label: 'Directory', placeholder: 'Nobody', contained: false },
    }
    const page = await renderRepeater(
        context,
        (route) => {
            requests.push(route.request().postDataJSON())
            return route.fulfill({ json: { result: null } })
        },
        {
            state: { members: [] },
            schema: [members([]), preview],
            localItems: {
                limit: 10,
                fields: { members: { limit: 3, add: true } },
                state: { [path]: 'New' },
                schema: [
                    template,
                    {
                        ...preview,
                        props: { ...preview.props, itemsFrom: 'members' },
                        schema: [
                            {
                                type: 'repeatable-item',
                                key: 'display-example',
                                props: {},
                                schema: [
                                    {
                                        type: 'text-entry',
                                        props: {
                                            label: 'Person',
                                            hiddenLabel: true,
                                        },
                                        hiddenWhen: {
                                            eq: [
                                                { state: path },
                                                { value: 'Private' },
                                            ],
                                        },
                                        expressions: {
                                            state: {
                                                switch: { state: path },
                                                cases: [
                                                    [
                                                        path,
                                                        { value: 'Literal' },
                                                    ],
                                                ],
                                                otherwise: { state: path },
                                            },
                                        },
                                    },
                                ],
                            },
                        ],
                    },
                ],
            },
        },
    )
    const button = (name) => page.getByRole('button', { name })
    const names = page.getByRole('textbox')
    const rows = page.getByRole('listitem')
    await expect(page.getByText('Nobody')).toBeVisible()
    await button('Add to members').click()
    await expect(names.first()).toBeFocused()
    await expect(names.first()).toHaveValue('New')
    await names.first().fill('Private')
    await expect(page.getByText('Nobody')).toBeVisible()
    await names.first().fill('Ada')
    await button('Duplicate item 1').click()
    await expect(names.nth(1)).toHaveValue('Ada')
    await names.nth(1).fill(path)
    await button(/^Insert between/).click()
    await expect(names.nth(1)).toBeFocused()
    await names.nth(1).fill('Grace')
    await button('Move up item 2').click()
    await expect(rows).toContainText(['Grace', 'Ada', 'Literal'])
    await button('Add to API users').click()
    await expect(names).toHaveCount(3)
    await button('Delete item 2').click()
    await expect(rows).toContainText(['Grace', 'Literal'])
    await expect(names).toHaveCount(2)
    assert.deepEqual(requests, [])
    await button('Save').click()
    await expect(page.getByText('Saved.')).toBeVisible()
    const [first, second] = requests[0].state.members
    assert.notEqual(first, second)
    assert.deepEqual(requests, [
        {
            component: 'settings',
            method: 'submit',
            arguments: {},
            state: {
                members: [first, second],
                [`members.${first}.name`]: 'Grace',
                [`members.${second}.name`]: path,
            },
            updated: [
                `members.${second}.name`,
                `members.${first}.name`,
                'members',
            ],
            old: {
                [`members.${second}.name`]: null,
                [`members.${first}.name`]: null,
                members: [],
            },
        },
    ])
})

test('`RepeaterField` adds and duplicates items with their current values and focuses the new field', async (context) => {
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
                            'members.added.name': 'Check the original member.',
                        },
                    },
                })
            }
            const members =
                request.method === 'add' ? ['added'] : ['added', 'copied']
            const component = repeater(members)
            for (const item of component.schema) {
                item.schema[0].props.helperText = 'Use a full name.'
                item.schema.unshift({
                    type: 'text-input',
                    key: `${item.key}.code`,
                    props: {
                        name: `members.${item.props.item}.code`,
                        label: 'Member code',
                        type: 'text',
                        disabled: true,
                    },
                })
            }

            return route.fulfill({
                json: {
                    result: null,
                    state: {
                        members,
                        ...(request.method === 'add'
                            ? { 'members.added.name': 'New member' }
                            : {
                                  'members.copied.name':
                                      request.state['members.added.name'],
                              }),
                    },
                    nodes: { 'settings.members': component },
                },
            })
        },
        { state: { members: [] } },
    )
    const names = page.getByRole('textbox', {
        name: 'Member name',
        exact: true,
    })
    await expect(names).toHaveCount(0)
    await page
        .getByRole('button', { name: 'Add member', exact: true })
        .press('Enter')
    await expect(names).toHaveCount(1)
    await expect(names.first()).toHaveValue('New member')
    await expect(names.first()).toBeFocused()
    await names.first().fill('Edited member')
    await page.getByRole('button', { name: 'Save', exact: true }).click()
    await expect(names.first()).toHaveAccessibleDescription(
        'Use a full name. Check the original member.',
    )
    await page
        .getByRole('button', {
            name: 'Duplicate item 1 of members',
            exact: true,
        })
        .press('Space')
    await expect(names).toHaveCount(2)
    await expect(names.nth(1)).toBeFocused()
    await expect(names.first()).toHaveValue('Edited member')
    await expect(names.nth(1)).toHaveValue('Edited member')
    await expect(names.first()).toHaveAccessibleDescription(
        'Use a full name. Check the original member.',
    )
    await expect(names.nth(1)).toHaveAccessibleDescription('Use a full name.')
    assert.notEqual(
        await names.first().getAttribute('id'),
        await names.nth(1).getAttribute('id'),
    )
    await names.first().fill('Only the original')
    await expect(names.nth(1)).toHaveValue('Edited member')
    assert.deepEqual(
        requests.map((request) => [request.component, request.method]),
        [
            ['settings.members', 'add'],
            ['settings', 'submit'],
            ['settings.members', 'duplicate'],
        ],
    )
    assert.equal(requests[2].arguments.item, 'added')
    assert.equal(requests[2].state['members.added.name'], 'Edited member')
})

test('`RepeaterItem` keeps responsive field layouts and edits with each key through add, duplicate, reorder and delete', async (context) => {
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            const { item, items } = request.arguments
            const state = { members: request.state.members }
            if (request.method === 'add') {
                state.members.push('added')
            } else if (request.method === 'duplicate') {
                state.members.push('copy')
                state['members.copy.name'] =
                    request.state[`members.${item}.name`]
            } else if (request.method === 'reorder') {
                state.members = items
            } else if (request.method === 'delete') {
                state.members = state.members.filter((key) => key !== item)
            }

            const component = repeater(state.members)
            for (const member of component.schema) {
                const copy = member.props.item === 'copy'
                member.schemaLayout = {
                    columns: { md: copy ? 3 : 2 },
                    gap: copy ? 'none' : 'compact',
                }
                if (copy) member.schema[0].columnSpan = { md: 2 }
                member.schema.push({
                    type: 'text-input',
                    key: `${member.key}.email`,
                    props: {
                        name: `members.${member.props.item}.email`,
                        label: 'Email',
                        type: 'email',
                    },
                })
            }
            return route.fulfill({
                json: {
                    result: null,
                    state,
                    nodes: { 'settings.members': component },
                },
            })
        },
        { state: { members: [] } },
    )
    const click = (name) =>
        page.getByRole('button', { name, exact: true }).click()
    const names = page.getByRole('textbox', { name: 'Member name' })
    const emails = page.getByRole('textbox', { name: 'Email' })
    const checkItem = async (index, key, value) => {
        const name = names.nth(index)
        const email = emails.nth(index)
        await expect(name).toHaveAttribute('name', `members.${key}.name`)
        await expect(email).toHaveAttribute('name', `members.${key}.email`)
        await expect(name).toHaveValue(value)
        const first = await name.boundingBox()
        const second = await email.boundingBox()
        const copy = key === 'copy'
        expect(second.y).toBe(first.y)
        expect(second.x - first.x - first.width).toBeCloseTo(copy ? 0 : 12, 1)
        expect(first.width).toBeCloseTo(second.width * (copy ? 2 : 1), 1)
        if (index > 0) {
            const previous = await names.first().boundingBox()
            expect(first.y).toBeGreaterThan(previous.y + previous.height)
        }
        return second.x + second.width - first.x
    }

    await click('Add member')
    const rowWidth = await checkItem(0, 'added', '')
    const originalId = await names.first().getAttribute('id')
    await names.first().fill('Ada')

    await click('Duplicate item 1 of members')
    expect(await checkItem(1, 'copy', 'Ada')).toBeCloseTo(rowWidth, 1)
    expect(await checkItem(0, 'added', 'Ada')).toBeCloseTo(rowWidth, 1)
    const copyId = await names.last().getAttribute('id')
    assert.notEqual(copyId, originalId)
    await names.last().fill('Grace')

    await click('Move up item 2 of members')
    expect(await checkItem(0, 'copy', 'Grace')).toBeCloseTo(rowWidth, 1)
    expect(await checkItem(1, 'added', 'Ada')).toBeCloseTo(rowWidth, 1)
    await expect(names.first()).toHaveId(copyId)
    await expect(names.last()).toHaveId(originalId)

    await click('Delete item 2 of members')
    await expect(names).toHaveCount(1)
    expect(await checkItem(0, 'copy', 'Grace')).toBeCloseTo(rowWidth, 1)

    await page.setViewportSize({ width: 390, height: 844 })
    const name = await names.boundingBox()
    const email = await emails.boundingBox()
    expect(email.y).toBeGreaterThan(name.y)
    expect(email.width).toBe(name.width)
    await expect(names).toHaveId(copyId)
    await expect(names).toHaveValue('Grace')
})

test('`RepeaterField` keeps typing in the current field when a pending Add finishes', async (context) => {
    const release = Promise.withResolvers()
    context.after(() => release.resolve())
    const page = await renderRepeater(
        context,
        async (route) => {
            await release.promise
            const members = ['ada', 'added']

            return route.fulfill({
                json: {
                    result: null,
                    state: { members, 'members.added.name': '' },
                    nodes: { 'settings.members': repeater(members) },
                },
            })
        },
        { state: { members: ['ada'], 'members.ada.name': 'Ada' } },
    )
    const add = page.getByRole('button', { name: 'Add member' })
    const names = page.getByRole('textbox', { name: 'Member name' })
    await add.click()
    await expect(add).toBeDisabled()
    await names.first().fill('Ada L')
    release.resolve()
    await expect(names).toHaveCount(2)
    await expect(add).toBeEnabled()
    await page.keyboard.type('ovelace')
    await expect(names.first()).toHaveValue('Ada Lovelace')
    await expect(names.last()).toHaveValue('')
})

test('`RepeaterField` focuses the added member when a preceding submit replaces the item keys', async (context) => {
    const saving = Promise.withResolvers()
    const adding = Promise.withResolvers()
    context.after(() => {
        saving.resolve()
        adding.resolve()
    })
    const requests = []
    const page = await renderRepeater(
        context,
        async (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            if (request.method === 'submit') {
                await saving.promise
                return route.fulfill({
                    json: {
                        result: null,
                        submitted: {
                            state: { members: ['0'], 'members.0.name': 'Ada' },
                            schema: [repeater(['0'])],
                        },
                    },
                })
            }

            await adding.promise
            const members = ['0', 'added']
            return route.fulfill({
                json: {
                    result: null,
                    state: { members, 'members.added.name': '' },
                    nodes: { 'settings.members': repeater(members) },
                },
            })
        },
        { state: { members: ['random'], 'members.random.name': 'Ada' } },
    )
    await page.getByRole('button', { name: 'Save' }).click()
    await expect.poll(() => requests.length).toBe(1)
    const add = page.getByRole('button', { name: 'Add member' })
    await add.click()
    await expect(add).toBeDisabled()
    saving.resolve()
    await expect.poll(() => requests.length).toBe(2)
    assert.deepEqual(requests[1].state.members, ['0'])
    await expect(add).toBeFocused()
    adding.resolve()
    await expect(add).toBeEnabled()
    await page.keyboard.type('Bob')
    const names = page.getByRole('textbox', { name: 'Member name' })
    await expect(names.first()).toHaveValue('Ada')
    await expect(names.last()).toHaveValue('Bob')
})

test('`RepeaterField` does not delete the member who inherited a queued delete’s key', async (context) => {
    const saving = Promise.withResolvers()
    context.after(() => saving.resolve())
    const requests = []
    const page = await renderRepeater(
        context,
        async (route) => {
            requests.push(route.request().postDataJSON())
            await saving.promise
            return route.fulfill({
                json: {
                    result: null,
                    submitted: {
                        state: {
                            members: ['0', '1'],
                            'members.0.name': 'Bob',
                            'members.1.name': 'Ada',
                        },
                        schema: [repeater(['0', '1'])],
                    },
                },
            })
        },
        {
            state: {
                members: ['1', '0'],
                'members.1.name': 'Bob',
                'members.0.name': 'Ada',
            },
        },
    )
    await page.getByRole('button', { name: 'Save' }).click()
    await expect.poll(() => requests.length).toBe(1)
    const remove = page.getByRole('button', {
        name: 'Delete item 1 of members',
    })
    await remove.click()
    await expect(remove).toBeDisabled()
    saving.resolve()
    await expect(remove).toBeEnabled()
    assert.equal(requests.length, 1)
    await expect(page.getByRole('alert')).not.toBeEmpty()
    await remove.click()
    await expect.poll(() => requests.length).toBe(2)
    assert.equal(requests[1].arguments.item, '0')
})

test('`RepeaterItem` retains focus and edited values when moved to either boundary', async (context) => {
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
                        errors: { 'members.ada.name': 'Check Ada.' },
                    },
                })
            }
            const component = repeater(request.arguments.items)
            for (const item of component.schema) {
                item.schema[0].props.helperText = 'Use a full name.'
            }
            return route.fulfill({
                json: {
                    result: null,
                    state: { members: request.arguments.items },
                    nodes: {
                        'settings.members': component,
                    },
                },
            })
        },
        {
            state: {
                members: ['ada', 'grace'],
                'members.ada.name': 'Ada',
                'members.grace.name': 'Grace',
            },
        },
    )
    const names = page.getByRole('textbox', {
        name: 'Member name',
        exact: true,
    })
    await names.first().fill('Ada edited')
    await page.getByRole('button', { name: 'Save', exact: true }).click()
    await expect(names.first()).toHaveAccessibleDescription('Check Ada.')
    await page
        .getByRole('button', {
            name: 'Move down item 1 of members',
            exact: true,
        })
        .press('Space')
    await expect(names.first()).toHaveValue('Grace')
    await expect(names.nth(1)).toHaveValue('Ada edited')
    await expect(names.first()).toHaveAccessibleDescription('Use a full name.')
    await expect(names.nth(1)).toHaveAccessibleDescription(
        'Use a full name. Check Ada.',
    )
    const down = page.getByRole('button', {
        name: 'Move down item 2 of members',
        exact: true,
    })
    await expect(down).toBeFocused()
    await expect(down).toHaveAttribute('aria-disabled', 'true')
    await down.press('Enter')
    await down.press('ArrowLeft')
    await page.keyboard.press('Enter')
    await expect(names.first()).toHaveValue('Ada edited')
    await expect(names.nth(1)).toHaveValue('Grace')
    const up = page.getByRole('button', {
        name: 'Move up item 1 of members',
        exact: true,
    })
    await expect(up).toBeFocused()
    await expect(up).toHaveAttribute('aria-disabled', 'true')
    await up.press('Space')
    await up.press('ArrowRight')
    await page.keyboard.press('Space')
    await expect(names.first()).toHaveValue('Grace')
    await expect(names.nth(1)).toHaveValue('Ada edited')
    assert.deepEqual(
        requests
            .filter((request) => request.method === 'reorder')
            .map((request) => request.arguments.items),
        [
            ['grace', 'ada'],
            ['ada', 'grace'],
            ['grace', 'ada'],
        ],
    )
})

test('`RepeaterField` returns focus to Add after deleting the last item and can add again when empty', async (context) => {
    const requests = []
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            const members =
                request.method === 'add'
                    ? ['new']
                    : request.state.members.filter(
                          (item) => item !== request.arguments.item,
                      )
            return route.fulfill({
                json: {
                    result: null,
                    state: {
                        members,
                        ...(request.method === 'add' && {
                            'members.new.name': 'New member',
                        }),
                    },
                    nodes: { 'settings.members': repeater(members) },
                },
            })
        },
        {
            state: {
                members: ['ada', 'grace'],
                'members.ada.name': 'Ada',
                'members.grace.name': 'Grace',
            },
        },
    )
    const add = page.getByRole('button', { name: 'Add member', exact: true })
    const names = page.getByRole('textbox', {
        name: 'Member name',
        exact: true,
    })
    await page
        .getByRole('button', { name: 'Delete item 2 of members', exact: true })
        .click()
    await expect(names).toHaveCount(1)
    await expect(names.first()).toHaveValue('Ada')
    await expect(add).toBeFocused()
    await page
        .getByRole('button', { name: 'Delete item 1 of members', exact: true })
        .press('Enter')
    await expect(names).toHaveCount(0)
    await expect(page.getByRole('toolbar')).toHaveCount(0)
    await expect(add).toBeFocused()
    await add.press('Space')
    await expect(names).toHaveCount(1)
    await expect(names.first()).toHaveValue('New member')
    await expect(names.first()).toBeFocused()
    assert.deepEqual(requests[2].state, { members: [] })
})

test('a disabled `RepeaterField` hides item actions, disables its fields and preserves values when re-enabled', async (context) => {
    let disabled = true
    const page = await renderRepeater(
        context,
        (route) => {
            disabled = !disabled
            const component = repeater(['ada'], { disabled })
            component.props.table = [memberColumn]

            return route.fulfill({
                json: {
                    result: null,
                    nodes: { 'settings.members': component },
                },
            })
        },
        {
            state: { members: ['ada'], 'members.ada.name': 'Ada' },
            component: repeater(['ada'], { disabled: true }),
        },
    )
    const group = page.getByRole('group', { name: 'Members', exact: true })
    const name = group.getByRole('textbox', {
        name: 'Member name',
        exact: true,
    })
    const add = group.getByRole('button', { name: 'Add member', exact: true })
    await expect(name).toBeDisabled()
    await expect(add).toBeDisabled()
    await expect(group.getByRole('toolbar')).toHaveCount(0)
    await expect(name).toHaveValue('Ada')
    await page.getByRole('button', { name: 'Save', exact: true }).click()
    await expect(name).toBeEnabled()
    await expect(add).toBeEnabled()
    await expect(group.getByRole('toolbar')).toHaveCount(1)
    await expect(group.getByRole('columnheader')).toHaveCount(2)
    await expect(name).toHaveValue('Ada')
    await name.fill('Ada edited')
    await page.getByRole('button', { name: 'Save', exact: true }).click()
    await expect(name).toBeDisabled()
    await expect(add).toBeDisabled()
    await expect(group.getByRole('toolbar')).toHaveCount(0)
    await expect(group.getByRole('columnheader')).toHaveCount(1)
    await expect(group.getByRole('cell')).toHaveCount(1)
    await expect(name).toHaveValue('Ada edited')
})

test("`RepeaterField` hides the changes it doesn't allow, keeps fields editable and focuses the group for errors", async (context) => {
    const component = repeater(['ada', 'grace'], {
        addable: false,
        reorderable: false,
        itemProps: (item) =>
            item === 'ada' ? { deletable: false, duplicable: false } : {},
    })
    component.props.helperText = 'Members come from the directory.'
    const page = await renderRepeater(
        context,
        (route) =>
            route.fulfill({
                json: {
                    result: null,
                    errors: { members: 'Keep at least two members.' },
                },
            }),
        {
            state: {
                members: ['ada', 'grace'],
                'members.ada.name': 'Ada',
                'members.grace.name': 'Grace',
            },
            component,
        },
    )
    const group = page.getByRole('group', { name: 'Members', exact: true })

    await expect(
        page.getByRole('button', { name: 'Add member', exact: true }),
    ).toHaveCount(0)
    await expect(page.getByRole('button', { name: /^Move / })).toHaveCount(0)
    await expect(
        page.getByRole('toolbar', { name: 'Actions for item 1 of members' }),
    ).toHaveCount(0)
    const actions = page
        .getByRole('toolbar', {
            name: 'Actions for item 2 of members',
            exact: true,
        })
        .getByRole('button')
    await expect(actions).toHaveCount(2)
    await expect(actions.first()).toHaveAccessibleName(
        'Duplicate item 2 of members',
    )
    await expect(actions.last()).toHaveAccessibleName(
        'Delete item 2 of members',
    )

    const first = page.getByRole('textbox').first()
    await first.fill('Ada Lovelace')
    await expect(first).toHaveValue('Ada Lovelace')
    await expect(group).toHaveAccessibleDescription(
        'Members come from the directory.',
    )

    await page.getByRole('button', { name: 'Save', exact: true }).click()
    await expect(group).toBeFocused()
    await expect(group).toHaveAccessibleDescription(
        'Members come from the directory. Keep at least two members.',
    )
})

test('form actions and field focus follow primary overrides while repeater actions keep the gray palette', async (context) => {
    const page = await renderRepeater(context, (route) => route.abort(), {
        component: repeater(['ada', 'grace', 'linus'], { addBetween: true }),
    })
    await page.evaluate(() => {
        const { style } = document.documentElement
        style.setProperty('--primary', '#123456')
        style.setProperty('--primary-dark', '#abcdee')
        style.setProperty('--gray', '#ff0000')
        style.setProperty('--gray-dark', '#00ff00')
        style.setProperty('--gray-900', '#172332')
    })
    const save = page.getByRole('button', { name: 'Save' })
    const field = page.getByRole('textbox').first()
    await field.focus()
    for (const dark of [false, true]) {
        await page.evaluate(
            (dark) => document.documentElement.classList.toggle('dark', dark),
            dark,
        )
        const primary = dark ? 'rgb(171, 205, 238)' : 'rgb(18, 52, 86)'
        await expect(save).toHaveCSS('background-color', primary)
        await expect(page.locator('.fi-input-wrp').first()).toHaveCSS(
            'outline-color',
            primary,
        )
        for (const name of [
            'Add member',
            'Insert between items 1 and 2 of members',
        ]) {
            await expect(page.getByRole('button', { name })).toHaveCSS(
                'background-color',
                dark ? 'rgb(23, 35, 50)' : 'rgb(255, 255, 255)',
            )
        }
    }
})

test('`RepeaterField` inserts an item between two others, focuses it and aligns Add', async (context) => {
    const requests = []
    const options = {
        addBetween: true,
        addBetweenActionLabel: 'Insert here',
        addActionAlignment: 'end',
    }
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            const members = ['ada', 'inserted', 'grace']

            return route.fulfill({
                json: {
                    result: null,
                    state: { members, 'members.inserted.name': '' },
                    nodes: {
                        'settings.members': repeater(members, options),
                    },
                },
            })
        },
        {
            state: {
                members: ['ada', 'grace'],
                'members.ada.name': 'Ada',
                'members.grace.name': 'Grace',
            },
            component: repeater(['ada', 'grace'], options),
        },
    )
    const insert = page.getByRole('button', { name: /^Insert here / })

    await expect(insert).toHaveCount(1)
    await expect(insert).toHaveAccessibleName(
        'Insert here items 1 and 2 of members',
    )
    await expect(insert).toHaveText('Insert here')
    await expect(
        page.locator('.fi-fo-repeater-add', {
            has: page.getByRole('button', { name: 'Add member', exact: true }),
        }),
    ).toHaveAttribute('data-align', 'end')

    await insert.press('Enter')
    const names = page.getByRole('textbox')
    await expect
        .poll(() =>
            names.evaluateAll((inputs) => inputs.map((input) => input.value)),
        )
        .toEqual(['Ada', '', 'Grace'])
    await expect(names.nth(1)).toBeFocused()
    await expect(
        page.getByRole('button', { name: /^Insert here / }),
    ).toHaveCount(2)
    assert.deepEqual(
        requests.map((request) => [request.method, request.arguments]),
        [['add', { after: 'ada' }]],
    )
})

test('a custom collection renders ordinary children or its own item renderer without repeater controls', async (context) => {
    const component = repeater(['ada', 'grace'])
    component.type = 'tasks'
    component.schema[0].type = 'collection-item'
    const task = component.schema[1]
    task.type = 'task'
    task.expressions = { done: { filled: { state: 'members.ada.name' } } }
    const page = await renderRepeater(
        context,
        (route) => route.fulfill({ json: { result: null } }),
        {
            component,
            state: {
                members: ['ada', 'grace'],
                'members.ada.name': 'Ada',
                'members.grace.name': 'Grace',
            },
        },
    )
    const tasks = page.getByRole('region', { name: 'Tasks' })
    await expect(
        tasks.getByRole('group', { name: 'Done' }).getByRole('textbox'),
    ).toHaveValue('Grace')
    await expect(tasks.getByRole('button')).toHaveCount(0)
    await tasks.getByRole('textbox').first().clear()
    await expect(tasks.getByRole('group', { name: 'Pending' })).toBeVisible()
    const submitted = page.waitForRequest(
        (request) => request.method() === 'POST',
    )
    await page.getByRole('button', { name: 'Save' }).click()
    assert.deepEqual((await submitted).postDataJSON().state, {
        members: ['ada', 'grace'],
        'members.ada.name': '',
        'members.grace.name': 'Grace',
    })
})

test('a table repeater keeps its fields, validation and action focus when its container stacks the cells', async (context) => {
    const members = ['ada', 'grace']
    const table = (items) => {
        const component = repeater(items, { addBetween: true })
        component.props.table = [{ ...memberColumn, required: true }]
        for (const row of component.schema) {
            row.schema[0].props.required = true
            row.expressions = {
                duplicable: { filled: { state: row.schema[0].props.name } },
            }
        }
        return component
    }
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
                        errors: { 'members.new.name': 'Enter a member.' },
                    },
                })
            }
            const items =
                request.method === 'add' ? ['ada', 'new', 'grace'] : members
            return route.fulfill({
                json: {
                    result: null,
                    state: { members: items },
                    nodes: { 'settings.members': table(items) },
                },
            })
        },
        {
            component: table(members),
            state: {
                members,
                'members.ada.name': 'Ada',
                'members.grace.name': 'Grace',
            },
        },
    )
    const grid = page.getByRole('table', { name: 'Members' })
    const heading = grid.getByRole('columnheader', {
        name: 'Member required',
        exact: true,
    })
    const names = grid.getByRole('textbox', { name: 'Member name' })
    await expect(heading).toBeVisible()
    await grid.getByRole('button', { name: /^Insert between/ }).click()
    await expect(names.nth(1)).toBeFocused()
    assert.deepEqual(requests[0].arguments, { after: 'ada' })
    const duplicate = grid.getByRole('button', {
        name: 'Duplicate item 2 of members',
    })
    await expect(duplicate).toHaveCount(0)
    await names.nth(1).fill('Linus')
    await expect(duplicate).toBeVisible()
    await page.emulateMedia({ reducedMotion: 'reduce' })
    await page.addScriptTag({ content: axe.source })
    for (const width of [576, 575]) {
        await page.evaluate((width) => {
            document.querySelector('main').style.width = `${width}px`
            document.documentElement.classList.toggle('dark', width < 576)
        }, width)
        await duplicate.hover()
        await expect(page.getByRole('tooltip')).toHaveText('Duplicate')
        await expect(heading).toHaveCount(1)
        await expect(names.nth(1)).toBeFocused()
        await expect(names.nth(1)).toHaveValue('Linus')
        assert.deepEqual(
            await page.evaluate(async () =>
                (await window.axe.run()).violations.flatMap(({ nodes }) =>
                    nodes.map(({ html, failureSummary }) => [
                        html,
                        failureSummary,
                    ]),
                ),
            ),
            [],
        )
    }
    await names.nth(1).clear()
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(names.nth(1)).toBeFocused()
    await expect(names.nth(1)).toHaveAccessibleDescription('Enter a member.')
    await grid.getByRole('button', { name: 'Delete item 2 of members' }).click()
    await expect(names).toHaveCount(2)
    await expect(
        grid.getByRole('button', { name: 'Move up item 2 of members' }),
    ).toBeFocused()
    assert.deepEqual(
        requests.map(({ method }) => method),
        ['add', 'submit', 'delete'],
    )
})

test('a simple `RepeaterField` puts each field before its actions, keeps its label as its name and focuses added fields', async (context) => {
    const page = await renderRepeater(
        context,
        (route) => {
            const members = ['ada', 'grace', 'added']

            return route.fulfill({
                json: {
                    result: null,
                    state: { members, 'members.added.name': '' },
                    nodes: {
                        'settings.members': repeater(members, { simple: true }),
                    },
                },
            })
        },
        {
            state: {
                members: ['ada', 'grace'],
                'members.ada.name': 'Ada',
                'members.grace.name': 'Grace',
            },
            component: repeater(['ada', 'grace'], { simple: true }),
        },
    )
    const names = page.getByRole('textbox', {
        name: 'Member name',
        exact: true,
    })

    await expect(names).toHaveCount(2)
    // The keyboard reaches each field, then the actions for its own item.
    await names.first().focus()
    await page.keyboard.press('Tab')
    const toolbar = page.getByRole('toolbar', {
        name: 'Actions for item 1 of members',
        exact: true,
    })
    await expect(
        toolbar.getByRole('button', {
            name: 'Duplicate item 1 of members',
            exact: true,
        }),
    ).toBeVisible()
    await expect(
        toolbar.getByRole('button', {
            name: 'Move down item 1 of members',
            exact: true,
        }),
    ).toBeFocused()

    await page.getByRole('button', { name: 'Add member', exact: true }).click()
    await expect(names).toHaveCount(3)
    await expect(names.nth(2)).toBeFocused()
})

test("deleting a simple item that holds a simple repeater focuses the next item's own actions", async (context) => {
    const cells = (row) => ({
        ...repeater(['c'], {
            name: `rows.${row}.cells`,
            label: 'Cells',
            addLabel: 'Add cell',
            simple: true,
        }),
        key: `settings.rows.${row}.cells`,
    })
    const rows = (items) => {
        const outer = repeater(items, {
            name: 'rows',
            label: 'Rows',
            addLabel: 'Add row',
            simple: true,
        })
        outer.schema = outer.schema.map((item) => ({
            ...item,
            schema: [cells(item.props.item)],
        }))

        return outer
    }
    const page = await renderRepeater(
        context,
        (route) =>
            route.fulfill({
                json: {
                    result: null,
                    state: { rows: ['b'] },
                    nodes: { 'settings.rows': rows(['b']) },
                },
            }),
        {
            state: {
                rows: ['a', 'b'],
                'rows.a.cells': ['c'],
                'rows.a.cells.c.name': 'A',
                'rows.b.cells': ['c'],
                'rows.b.cells.c.name': 'B',
            },
            component: rows(['a', 'b']),
        },
    )

    await page
        .getByRole('button', { name: 'Delete item 1 of rows', exact: true })
        .click()
    await expect(
        page.getByRole('button', {
            name: 'Move up item 1 of rows',
            exact: true,
        }),
    ).toBeFocused()
})

test('`RepeaterField` connects its helper and server validation error to Add and focuses the invalid control', async (context) => {
    const component = repeater([])
    component.props.helperText = 'Add your team members.'
    component.props.required = true
    let invalid = true
    const page = await renderRepeater(
        context,
        (route) => {
            const errors = invalid
                ? { members: 'Add at least one member.' }
                : {}
            invalid = false
            return route.fulfill({ json: { result: null, errors } })
        },
        { state: { members: [] }, component },
    )
    const add = page.getByRole('button', { name: 'Add member', exact: true })
    await expect(add).toHaveAccessibleDescription('Add your team members.')
    await expect(add).not.toHaveAttribute('aria-invalid', 'true')
    await page.getByRole('button', { name: 'Save', exact: true }).click()
    await expect(add).toBeFocused()
    await expect(add).toHaveAttribute('aria-invalid', 'true')
    await expect(add).toHaveAccessibleDescription(
        'Add your team members. Add at least one member.',
    )
    await page.getByRole('button', { name: 'Save', exact: true }).click()
    await expect(add).not.toHaveAttribute('aria-invalid', 'true')
    await expect(add).toHaveAccessibleDescription('Add your team members.')
})

for (const outcome of ['no-op', 'failure']) {
    test(
        `\`RepeaterField\` recovers from a ${outcome} write without moving focus on a later render`,
        { timeout: 15_000 },
        async (context) => {
            const release = Promise.withResolvers()
            context.after(() => release.resolve())
            const requests = []
            const page = await renderRepeater(
                context,
                async (route) => {
                    const request = route.request().postDataJSON()
                    requests.push(request)
                    if (requests.length === 1) {
                        await release.promise
                        return route.fulfill(
                            outcome === 'failure'
                                ? { status: 500, json: {} }
                                : {
                                      json: {
                                          result: null,
                                          state: { members: ['ada'] },
                                          nodes: {
                                              'settings.members': repeater([
                                                  'ada',
                                              ]),
                                          },
                                      },
                                  },
                        )
                    }
                    const members =
                        request.method === 'submit'
                            ? ['ada', 'grace']
                            : ['ada', 'grace', 'linus']
                    return route.fulfill({
                        json: {
                            result: null,
                            state: {
                                members,
                                'members.grace.name': 'Grace',
                                ...(request.method === 'add' && {
                                    'members.linus.name': 'Linus',
                                }),
                            },
                            nodes: { 'settings.members': repeater(members) },
                        },
                    })
                },
                { state: { members: ['ada'], 'members.ada.name': 'Ada' } },
            )
            const add = page.getByRole('button', {
                name: 'Add member',
                exact: true,
            })
            await add.click()
            await expect.poll(() => requests.length).toBe(1)
            await expect(add).toHaveAttribute('aria-disabled', 'true')
            await add.press('Enter')
            release.resolve()
            await expect(add).toBeEnabled()
            await expect(add).toBeFocused()
            await expect(page.getByRole('textbox')).toHaveCount(1)
            if (outcome === 'failure') {
                await expect(page.getByRole('alert')).not.toBeEmpty()
            } else {
                await expect(page.getByRole('alert')).toBeEmpty()
            }
            const save = page.getByRole('button', { name: 'Save', exact: true })
            await save.click()
            await expect(page.getByRole('textbox')).toHaveCount(2)
            await expect(save).toBeFocused()
            await expect(page.getByRole('alert')).toBeEmpty()
            await add.click()
            await expect(page.getByRole('textbox')).toHaveCount(3)
            await expect(page.getByRole('textbox').nth(2)).toHaveValue('Linus')
            await expect(page.getByRole('textbox').nth(2)).toBeFocused()
            assert.deepEqual(
                requests.map((request) => request.method),
                ['add', 'submit', 'add'],
            )
        },
    )
}

test(
    'nested `RepeaterField` actions wait for the parent write, recover after failure and disappear with the parent',
    { timeout: 15_000 },
    async (context) => {
        const nested = {
            name: 'members.ada.links',
            label: 'Links',
            addActionLabel: 'Add link',
        }
        const component = repeater(['ada'])
        component.schema[0].schema.push(repeater(['website'], nested))
        const release = Promise.withResolvers()
        context.after(() => release.resolve())
        const requests = []
        const page = await renderRepeater(
            context,
            async (route) => {
                const request = route.request().postDataJSON()
                requests.push(request)
                if (requests.length === 1) {
                    await release.promise
                    return route.fulfill({ status: 500, json: {} })
                }
                if (request.component === 'settings.members.ada.links') {
                    return route.fulfill({
                        json: {
                            result: null,
                            state: {
                                'members.ada.links': ['website', 'email'],
                                'members.ada.links.email.name': 'Email',
                            },
                            nodes: {
                                'settings.members.ada.links': repeater(
                                    ['website', 'email'],
                                    nested,
                                ),
                            },
                        },
                    })
                }
                return route.fulfill({
                    json: {
                        result: null,
                        state: { members: [] },
                        nodes: { 'settings.members': repeater([]) },
                    },
                })
            },
            {
                component,
                state: {
                    members: ['ada'],
                    'members.ada.name': 'Ada',
                    'members.ada.links': ['website'],
                    'members.ada.links.website.name': 'Website',
                },
            },
        )
        const removeParent = page.getByRole('button', {
            name: 'Delete item 1 of members',
            exact: true,
        })
        const links = page.getByRole('group', { name: 'Links', exact: true })
        const addLink = links.getByRole('button', {
            name: 'Add link',
            exact: true,
        })
        await removeParent.click()
        await expect.poll(() => requests.length).toBe(1)
        await expect(addLink).toHaveAttribute('aria-disabled', 'true')
        for (const action of await links
            .getByRole('toolbar')
            .getByRole('button')
            .all()) {
            await expect(action).toHaveAttribute('aria-disabled', 'true')
        }
        await addLink.press('Enter')
        await links
            .getByRole('button', {
                name: 'Duplicate item 1 of links',
                exact: true,
            })
            .press('Space')
        release.resolve()
        await expect(removeParent).toBeEnabled()
        await expect(addLink).toBeEnabled()
        await expect(page.getByRole('alert')).not.toBeEmpty()
        await addLink.click()
        await expect(links.getByRole('textbox')).toHaveCount(2)
        await expect(links.getByRole('textbox').nth(1)).toHaveValue('Email')
        await expect(links.getByRole('textbox').nth(1)).toBeFocused()
        await expect(page.getByRole('alert')).toBeEmpty()
        await removeParent.click()
        await expect(links).toHaveCount(0)
        await expect(page.getByRole('textbox')).toHaveCount(0)
        await expect(
            page.getByRole('button', { name: 'Add member', exact: true }),
        ).toBeFocused()
        assert.deepEqual(
            requests.map((request) => [request.component, request.method]),
            [
                ['settings.members', 'delete'],
                ['settings.members.ada.links', 'add'],
                ['settings.members', 'delete'],
            ],
        )
    },
)
