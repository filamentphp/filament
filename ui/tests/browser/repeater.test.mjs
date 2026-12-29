import axe from 'axe-core'
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { expect } from 'playwright/test'

import { addTheme } from './fixtures/accessibility.mjs'
import {
    confirmedButton,
    confirmedRepeater,
    modalButton,
    renderRepeater,
    repeater,
    surfaceContent,
    surfaceField,
} from './fixtures/repeater.mjs'

const memberColumn = {
    label: 'Member',
    alignment: 'start',
    width: null,
    hiddenHeaderLabel: false,
    wrapHeader: false,
}

for (const initiallyCollapsed of [true, false]) {
    test(`validation reveals nested repeater items ${initiallyCollapsed ? 'initially collapsed' : 'closed with Collapse all'}`, async (context) => {
        const inner = repeater(['ada', 'grace', 'linus'], {
            name: 'teams.team.members',
            collapsible: true,
        })
        inner.props.collapsed = initiallyCollapsed
        const outer = repeater(['team'], {
            name: 'teams',
            label: 'Teams',
            collapsible: true,
        })
        outer.schema[0].schema = [inner]
        outer.props.collapsed = initiallyCollapsed
        const page = await renderRepeater(
            context,
            (route) =>
                route.fulfill({
                    json: {
                        result: null,
                        errors: {
                            'teams.team.members.grace.name': 'Correct Grace.',
                            'teams.team.members.ada.name': 'Correct Ada.',
                        },
                    },
                }),
            {
                component: outer,
                state: {
                    teams: ['team'],
                    'teams.team.members': ['ada', 'grace', 'linus'],
                    'teams.team.members.ada.name': 'Ada draft',
                    'teams.team.members.grace.name': 'Grace draft',
                    'teams.team.members.linus.name': 'Linus draft',
                },
                strict: true,
            },
        )
        if (!initiallyCollapsed) {
            await page
                .getByRole('button', { name: 'Collapse all', exact: true })
                .click()
            await page
                .getByRole('button', {
                    name: 'Collapse item 1 of teams',
                    exact: true,
                })
                .click()
        }
        await page.getByRole('button', { name: 'Save', exact: true }).click()
        const names = page.locator('input')
        await expect(names.nth(0)).toBeFocused()
        await expect(names.nth(0)).toHaveValue('Ada draft')
        await expect(names.nth(1)).toBeVisible()
        await expect(names.nth(1)).toHaveValue('Grace draft')
        await expect(names.nth(2)).toBeHidden()
        await expect(names.nth(2)).toHaveValue('Linus draft')
    })
}

test('validation reveals the reordered item inside a collapsed section without changing its siblings', async (context) => {
    const component = repeater(['ada', 'grace', 'linus'], { collapsible: true })
    const requests = []
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            if (request.method === 'reorder') {
                const members = request.arguments.items
                return route.fulfill({
                    json: {
                        result: null,
                        state: { members },
                        nodes: {
                            'settings.members': repeater(members, {
                                collapsible: true,
                            }),
                        },
                    },
                })
            }
            return route.fulfill({
                json: {
                    result: null,
                    errors: { 'members.grace.name': 'Correct Grace.' },
                },
            })
        },
        {
            component: {
                type: 'section',
                key: 'settings.team',
                props: { heading: 'Team', collapsible: true },
                schema: [component],
            },
        },
    )
    await addTheme(page)
    await page.getByRole('textbox').nth(1).fill('Grace edited')
    const collapseSecondItem = page.getByRole('button', {
        name: 'Collapse item 2 of members',
        exact: true,
    })
    await collapseSecondItem.click()
    await page
        .getByRole('button', { name: 'Move up item 2 of members', exact: true })
        .click()
    await expect(page.locator('input').first()).toHaveValue('Grace edited')
    await expect(page.locator('input').first()).toBeHidden()
    await expect(page.locator('input').nth(1)).toBeVisible()
    await collapseSecondItem.click()
    await page.getByRole('button', { name: 'Team', exact: true }).click()
    await expect(
        page.getByRole('button', { name: 'Team', exact: true }),
    ).toHaveAttribute('aria-expanded', 'false')
    await page.getByRole('button', { name: 'Save', exact: true }).click()
    await expect(page.locator('input').first()).toBeFocused()
    await expect(page.locator('input').first()).toHaveValue('Grace edited')
    await expect(page.locator('input').nth(1)).toBeHidden()
    await expect(page.locator('input').nth(2)).toBeVisible()
    assert.deepEqual(requests.at(-1).state.members, ['grace', 'ada', 'linus'])
    assert.equal(requests.at(-1).state['members.grace.name'], 'Grace edited')
})

test('validation reveals custom fields, skips unfocusable errors and keeps the form alert when none can focus', async (context) => {
    const component = repeater(['ada', 'grace', 'linus'], { collapsible: true })
    component.props.collapsed = true
    for (const [index, item] of component.schema.entries()) {
        item.schema[0].type = 'custom-validation-field'
        item.schema[0].props.disabled = index === 0
    }
    let submissions = 0
    const page = await renderRepeater(
        context,
        (route) =>
            route.fulfill({
                json: {
                    result: null,
                    errors:
                        ++submissions === 1
                            ? {
                                  'members.ada.name': 'Correct Ada.',
                                  'members.grace.name': 'Correct Grace.',
                              }
                            : { 'members.ada.name': 'Correct Ada.' },
                },
            }),
        { component },
    )
    const names = page.getByLabel('Custom member name', { exact: true })
    const save = page.getByRole('button', { name: 'Save', exact: true })
    await save.click()
    await expect(names.nth(0)).toBeVisible()
    await expect(names.nth(1)).toBeFocused()
    await expect(names.nth(2)).toBeHidden()
    await page
        .getByRole('button', { name: 'Collapse all', exact: true })
        .click()
    await save.click()
    await expect(names.nth(0)).toBeVisible()
    await expect(names.nth(1)).toBeHidden()
    await expect(save).toBeFocused()
    await expect(page.getByRole('alert')).toContainText('Correct Ada.')
})

test('repeater add buttons keep physical alignment in RTL', async (context) => {
    const page = await renderRepeater(context, undefined, {
        direction: 'rtl',
        state: { left: [], right: [] },
        component: ['left', 'right'].map((side) =>
            repeater([], {
                name: side,
                addActionAlignment: side,
                addActionLabel: side,
            }),
        ),
    })
    await addTheme(page)
    const left = page.getByRole('button', { name: 'left' })
    const right = page.getByRole('button', { name: 'right' })
    expect((await left.boundingBox()).x).toBeLessThan(
        (await right.boundingBox()).x,
    )
})

test('a customized Add keeps validation errors on the draft instead of redirecting', async (context) => {
    const component = repeater(['ada', 'grace', 'linus'])
    component.schema.push({
        type: 'slot',
        key: 'settings.members.@addButton',
        props: { slot: 'addButton' },
        schema: [
            {
                type: 'button',
                key: 'settings.members.@addButton.button',
                props: {
                    label: 'Add member',
                    failureRedirectUrl: '#failed',
                    action: {
                        method: 'action',
                        writing: true,
                        repeaterOperation: 'add',
                    },
                },
            },
        ],
    })
    const page = await renderRepeater(
        context,
        (route) =>
            route.fulfill({
                json: {
                    result: null,
                    errors: { 'members.ada.name': 'Correct the first name.' },
                },
            }),
        { component },
    )
    await page.getByRole('button', { name: 'Add member' }).click()
    await expect(page.getByRole('textbox').first()).toHaveAttribute(
        'aria-invalid',
        'true',
    )
    assert.equal(await page.evaluate(() => location.hash), '')
})

for (const [operation, item, expected] of [
    ['add', null, ['ada', 'grace', 'linus', 'added']],
    ['addBetween', 'ada', ['ada', 'added', 'grace', 'linus']],
    ['moveUp', 'grace', ['grace', 'ada', 'linus']],
    ['moveDown', 'ada', ['grace', 'ada', 'linus']],
    ['clone', 'ada', ['ada', 'added', 'grace', 'linus']],
]) {
    test(`customized \`${operation}\` schema button confirms locally and calls its own component`, async (context) => {
        const requests = []
        const component = repeater(['ada', 'grace', 'linus'], {
            addBetween: true,
        })
        const owner =
            item === null
                ? component
                : component.schema.find((child) => child.props.item === item)
        const key = `${owner.key}.@${operation}Button`
        owner.schema.push({
            type: 'slot',
            key,
            props: { slot: `${operation}Button` },
            schema: [
                confirmedButton(
                    `${key}.button`,
                    {
                        label: 'Custom control',
                        trigger: operation.startsWith('move')
                            ? 'iconButton'
                            : 'button',
                        icon: 'heroicon-plus',
                        action: { method: 'action', writing: true },
                    },
                    {
                        props: {
                            heading: 'Apply this change?',
                            submitActionLabel: 'Apply',
                            cancelActionLabel: 'Cancel',
                        },
                    },
                ),
            ],
        })
        const page = await renderRepeater(
            context,
            (route) => {
                const request = route.request().postDataJSON()
                requests.push(request)
                return route.fulfill({
                    json: {
                        result: true,
                        state: {
                            members: expected,
                            'members.added.name':
                                operation === 'clone' ? 'Ada edited' : '',
                        },
                        nodes: {
                            'settings.members': repeater(expected, {
                                addBetween: true,
                            }),
                        },
                    },
                })
            },
            { component },
        )
        await page.getByRole('textbox').first().fill('Ada edited')
        const trigger = page.getByRole('button', { name: /^Custom control/ })
        await trigger.click()
        const dialog = page.getByRole('alertdialog', {
            name: 'Apply this change?',
        })
        await expect(dialog).toBeVisible()
        await dialog
            .getByRole('button', { name: 'Cancel', exact: true })
            .click()
        await expect(dialog).toHaveCount(0)
        assert.equal(requests.length, 0)
        await expect(trigger).toBeFocused()
        await trigger.click()
        await dialog.getByRole('button', { name: 'Apply', exact: true }).click()
        await expect(dialog).toHaveCount(0)
        await expect(page.getByRole('textbox')).toHaveCount(expected.length)
        assert.equal(requests.length, 1)
        assert.equal(requests[0].component, `${key}.button`)
        assert.equal(requests[0].method, 'action')
        assert.equal(requests[0].state['members.ada.name'], 'Ada edited')
    })
}

test('a multi-button repeater replacement keeps trigger IDs unique before and after a partial render', async (context) => {
    const requests = []
    const structure = (items) => {
        const component = repeater(items)
        const preview = modalButton('settings.members.@addButton.preview', {
            label: 'Preview members',
        })
        preview.surfaces.modal.applyForm = null
        preview.surfaces.modal.content = {
            schema: [
                { type: 'text', props: { content: 'Member preview' } },
                {
                    ...surfaceContent().schema[1],
                    schema: [surfaceContent().schema[1].schema[1]],
                },
            ],
        }
        component.schema.push({
            type: 'slot',
            key: 'settings.members.@addButton',
            props: { slot: 'addButton' },
            schema: [
                {
                    type: 'button',
                    key: 'settings.members.@addButton.button',
                    props: {
                        label: 'Add custom member',
                        action: {
                            component: 'settings.members',
                            method: 'add',
                            writing: true,
                        },
                    },
                },
                preview,
            ],
        })
        return component
    }
    const page = await renderRepeater(
        context,
        (route) => {
            requests.push(route.request().postDataJSON())
            return route.fulfill({
                json: {
                    result: null,
                    state: {
                        members: ['ada', 'grace'],
                        'members.grace.name': 'Grace',
                    },
                    nodes: { 'settings.members': structure(['ada', 'grace']) },
                },
            })
        },
        {
            state: { members: ['ada'], 'members.ada.name': 'Ada' },
            component: structure(['ada']),
        },
    )
    const add = page.getByRole('button', {
        name: 'Add custom member',
        exact: true,
    })
    const preview = page.getByRole('button', {
        name: 'Preview members',
        exact: true,
    })
    for (const rendered of [false, true]) {
        if (rendered) {
            await add.click()
            await expect(page.getByRole('textbox')).toHaveCount(2)
        }
        await expect(add).toHaveAttribute('id', /.+/)
        assert.notEqual(
            await add.getAttribute('id'),
            await preview.getAttribute('id'),
        )
        const ids = await page
            .locator('[id]')
            .evaluateAll((elements) => elements.map(({ id }) => id))
        assert.equal(new Set(ids).size, ids.length)
        await preview.click()
        const dialog = page.getByRole('dialog', {
            name: 'Preview members',
            exact: true,
        })
        await expect(dialog).toContainText('Member preview')
        await dialog
            .getByRole('button', { name: 'Cancel', exact: true })
            .click()
        await expect(preview).toBeFocused()
    }
    assert.equal(requests.length, 1)
    assert.equal(requests[0].method, 'add')
})

test('a replaced repeater operation may succeed without changing its items and does not steal focus on a later render', async (context) => {
    const component = repeater(['ada'])
    component.schema.push({
        type: 'slot',
        key: 'settings.members.@addButton',
        props: { slot: 'addButton' },
        schema: [
            confirmedButton(
                'settings.members.@addButton.button',
                {
                    label: 'Rename first member',
                    action: { method: 'action', writing: true },
                },
                {
                    props: {
                        heading: 'Rename member?',
                        submitActionLabel: 'Rename',
                        cancelActionLabel: 'Cancel',
                    },
                },
            ),
        ],
    })
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            return route.fulfill({
                json:
                    request.method === 'action'
                        ? {
                              result: null,
                              state: { 'members.ada.name': 'Ada renamed' },
                          }
                        : {
                              result: null,
                              submitted: {
                                  state: {
                                      ...request.state,
                                      members: ['ada', 'grace'],
                                      'members.grace.name': 'Grace',
                                  },
                                  schema: [repeater(['ada', 'grace'])],
                              },
                          },
            })
        },
        { component, state: { members: ['ada'], 'members.ada.name': 'Ada' } },
    )
    await page
        .getByRole('button', { name: 'Rename first member', exact: true })
        .click()
    await page
        .getByRole('alertdialog')
        .getByRole('button', { name: 'Rename', exact: true })
        .click()
    await expect(page.getByRole('alertdialog')).toHaveCount(0)
    await expect(page.getByRole('textbox')).toHaveValue('Ada renamed')
    const save = page.getByRole('button', { name: 'Save', exact: true })
    await save.click()
    await expect(page.getByRole('textbox')).toHaveCount(2)
    await expect(save).toBeFocused()
})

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

            await page.getByRole('button', { name: 'Before repeater' }).focus()
            await page.keyboard.press('Tab')
            await expect(moveDown).toBeFocused()
            const tooltip = page.getByRole('tooltip')
            await expect(tooltip).toHaveText('Move down')
            await moveDown.press(backward)
            await expect(moveUp).toBeFocused()
            await expect(tooltip).toHaveText('Move up')
            await moveUp.press('Escape')
            await expect(tooltip).toBeHidden()
            await expect(moveUp).toHaveAttribute('aria-disabled', 'true')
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
    const isPrivate = { eq: [{ state: path }, { value: 'Private' }] }
    template.schema[0].schemaLayout = {
        columns: [
            {
                if: [
                    isPrivate,
                    { value: { default: 3 } },
                    { value: { default: 2 } },
                ],
            },
        ],
        gap: 'none',
    }
    template.schema[0].schema[0].columnSpan = [
        {
            if: [
                isPrivate,
                { value: { default: 2 } },
                { value: { default: 1 } },
            ],
        },
    ]
    const preview = {
        type: 'repeatable-entry',
        props: { label: 'Directory', placeholder: 'Nobody', contained: false },
    }
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            return route.fulfill({
                json: {
                    result: null,
                    submitted: {
                        state: request.state,
                        schema: [members(request.state.members), preview],
                    },
                },
            })
        },
        {
            state: { members: [] },
            component: [members([]), preview],
            localItems: {
                limit: 10,
                fields: { members: { limit: 3, mode: 'create' } },
                state: { [path]: 'New' },
                schema: [
                    template,
                    {
                        ...preview,
                        itemsFrom: 'members',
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
                                        hiddenWhen: isPrivate,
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
    const notifications = page
        .getByRole('region', { name: 'Notifications' })
        .getByRole('listitem')
    const refused =
        'This change could not be applied. It may no longer be available.'
    await expect(page.getByText('Nobody')).toBeVisible()
    await button('Add to members').click()
    await expect(names.first()).toBeFocused()
    await expect(names.first()).toHaveValue('New')
    const halfWidth = (await names.first().boundingBox()).width
    await names.first().fill('Private')
    await expect(page.getByText('Nobody')).toBeVisible()
    expect((await names.first().boundingBox()).width).toBeCloseTo(
        (halfWidth * 4) / 3,
        1,
    )
    await names.first().fill('Ada')
    await button('Clone item 1').click()
    await expect(names.nth(1)).toHaveValue('Ada')
    await names.nth(1).fill(path)
    await button(/^Insert between/).click()
    await expect(names.nth(1)).toBeFocused()
    await names.nth(1).fill('Grace')
    await button('Move up item 2').click()
    await expect(rows).toContainText(['Grace', 'Ada', 'Literal'])
    // The members limit is 3, so the browser refuses a fourth item.
    await button('Add to API users').click()
    await expect(names).toHaveCount(3)
    await expect(notifications).toHaveText([refused])
    await button('Delete item 2').click()
    await expect(rows).toContainText(['Grace', 'Literal'])
    await expect(names).toHaveCount(2)
    assert.deepEqual(requests, [])
    await button('Save').click()
    await expect(notifications).toHaveText(['Saved', refused])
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

test('`RepeaterField` keeps server rows and their identities while editing another list and copying without defaults', async (context) => {
    const requests = []
    const records = repeater(['a', 'b'], {
        name: 'records',
        label: 'Records',
        addActionLabel: 'Add record',
        itemProps: () => ({ cloneable: false }),
    })
    records.props.itemIdentity = 'id'
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            return route.fulfill({
                json: {
                    result: true,
                    state: {
                        members: [...request.state.members, 'new'],
                        'members.new.name': 'Generated',
                    },
                    nodes: {
                        'settings.members': repeater([
                            ...request.state.members,
                            'new',
                        ]),
                    },
                },
            })
        },
        {
            state: {
                records: ['a', 'b'],
                'records.a.id': 81,
                'records.a.name': 'First',
                'records.b.id': 17,
                'records.b.name': 'Second',
                members: ['one'],
                'members.one.name': 'Ada',
            },
            component: [records, repeater(['one'])],
            localItems: {
                limit: 5,
                fields: {
                    records: { limit: 3, mode: 'existing' },
                    members: { limit: 3, mode: 'copy' },
                },
                schema: [
                    { type: 'repeater', hidden: true, props: {} },
                    repeater(['__fi__']),
                ],
                state: {},
            },
        },
    )
    const button = (name) => page.getByRole('button', { name, exact: true })
    const names = page.getByRole('textbox')
    await names.last().fill('Grace')
    await button('Clone item 1 of members').click()
    await expect(names.nth(3)).toHaveValue('Grace')
    await button('Move down item 1 of records').click()
    await expect(names.first()).toHaveValue('Second')
    await button('Delete item 2 of records').click()
    await expect(names).toHaveCount(3)
    assert.deepEqual(requests, [])
    await button('Add member').click()
    await expect(names.nth(3)).toHaveValue('Generated')
    assert.equal(requests.length, 1)
    assert.equal(requests[0].method, 'add')
    const { state } = requests[0]
    assert.deepEqual(state.records, ['b'])
    assert.equal(state['records.b.id'], 17)
    assert.equal(state['records.a.id'], undefined)
    assert.equal(state[`members.${state.members[1]}.name`], 'Grace')
})

for (const [reason, mode] of [
    ['live', 'create'],
    ['server controls', 'server'],
    ['sibling options', 'reorder'],
]) {
    test(`\`RepeaterField\` refreshes ${reason} after deleting an item`, async (context) => {
        const requests = []
        const component = repeater(['ada', 'grace'], { addable: false })
        if (reason === 'live')
            component.props.live = { onBlur: false, debounce: null }
        const page = await renderRepeater(
            context,
            (route) => {
                requests.push(route.request().postDataJSON())
                return route.fulfill({
                    json: {
                        result: true,
                        state: { members: ['ada'] },
                        nodes: { 'settings.members': repeater(['ada']) },
                    },
                })
            },
            {
                state: {
                    members: ['ada', 'grace'],
                    'members.ada.name': 'Ada',
                    'members.grace.name': 'Grace',
                },
                component,
                localItems: {
                    limit: 5,
                    fields: { members: { limit: 3, mode } },
                },
            },
        )
        const add = page.getByRole('button', { name: 'Add member' })
        await expect(add).toHaveCount(0)
        if (mode === 'reorder') {
            await page
                .getByRole('button', { name: 'Move up item 2 of members' })
                .click()
            await expect(page.getByRole('textbox').first()).toHaveValue('Grace')
            assert.deepEqual(requests, [])
        }
        await page
            .getByRole('button', {
                name: `Delete item ${mode === 'reorder' ? 1 : 2} of members`,
            })
            .click()
        await expect(add).toBeVisible()
        assert.deepEqual(
            requests.map(({ method }) => method),
            ['delete'],
        )
    })
}

test('`RepeaterField` adds and clones items with their current values and focuses the new field', async (context) => {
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
            name: 'Clone item 1 of members',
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
            ['settings.members', 'clone'],
        ],
    )
    assert.equal(requests[2].arguments.item, 'added')
    assert.equal(requests[2].state['members.added.name'], 'Edited member')
})

test('`RepeaterItem` keeps responsive field layouts and edits with each key through add, clone, reorder and delete', async (context) => {
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            const { item, items } = request.arguments
            const state = { members: request.state.members }
            if (request.method === 'add') {
                state.members.push('added')
            } else if (request.method === 'clone') {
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
    await addTheme(page)
    await page.emulateMedia({ reducedMotion: 'reduce' })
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

    await click('Clone item 1 of members')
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

test('a confirmed append closes and focuses the new item when the action drops its trigger', async (context) => {
    const members = (items) => {
        const component = repeater(items)
        component.schema.push({
            type: 'slot',
            key: 'settings.members.@addButton',
            props: { slot: 'addButton' },
            schema: [
                confirmedButton(
                    'settings.members.@addButton.button',
                    {
                        label: 'Add member',
                        ...(items.length > 0 && { hiddenTrigger: true }),
                        action: {
                            method: 'action',
                            writing: true,
                            repeaterOperation: 'add',
                        },
                    },
                    {
                        props: {
                            heading: 'Add?',
                            submitActionLabel: 'Confirm',
                        },
                    },
                ),
            ],
        })
        return component
    }
    const page = await renderRepeater(
        context,
        (route) =>
            route.fulfill({
                json: {
                    result: true,
                    state: { members: ['new'], 'members.new.name': 'Ada' },
                    nodes: { 'settings.members': members(['new']) },
                },
            }),
        { component: members([]), state: { members: [] } },
    )
    await page.getByRole('button', { name: 'Add member' }).click()
    await page.getByRole('button', { name: 'Confirm' }).click()
    await expect(page.getByRole('alertdialog')).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Add member' })).toHaveCount(
        0,
    )
    await expect(page.getByRole('textbox')).toBeFocused()
})

for (const added of [true, false]) {
    test(`a ${added ? 'successful' : 'refused'} confirmed append ${added ? 'cancels' : 'preserves'} its parent when the list stops allowing additions`, async (context) => {
        const members = repeater([], { root: 'editor' })
        members.schema.push({
            type: 'slot',
            key: 'editor.members.@addButton',
            props: { slot: 'addButton' },
            schema: [
                confirmedButton(
                    'editor.members.@addButton.button',
                    {
                        label: 'Add member',
                        cancelParentActions: true,
                        action: {
                            method: 'action',
                            writing: true,
                            repeaterOperation: 'add',
                        },
                    },
                    {
                        props: {
                            heading: 'Add?',
                            submitActionLabel: 'Confirm',
                        },
                    },
                ),
            ],
        })
        const editor = modalButton('edit')
        editor.surfaces.modal.content = surfaceContent(
            { name: 'Original', members: [] },
            [surfaceField(), members],
        )
        const page = await renderRepeater(
            context,
            (route) =>
                route.fulfill({
                    json: {
                        result: {
                            result: added,
                            state: added
                                ? {
                                      members: ['new'],
                                      'members.new.name': 'Ada',
                                  }
                                : {},
                            schema: [
                                surfaceField(),
                                repeater(added ? ['new'] : [], {
                                    root: 'editor',
                                    addable: false,
                                }),
                            ],
                        },
                    },
                }),
            { inForm: false, component: editor },
        )
        const edit = page.getByRole('button', { name: 'Edit' })
        await edit.click()
        const draft = page.getByRole('textbox')
        await draft.fill('Unsaved draft')
        await page.getByRole('button', { name: 'Add member' }).click()
        await page.getByRole('button', { name: 'Confirm' }).click()
        await expect(page.getByRole('alertdialog')).toHaveCount(0)
        if (!added) {
            await expect(
                page.getByRole('alert').filter({ hasText: /\S/ }),
            ).toBeVisible()
            await expect(draft).toHaveValue('Unsaved draft')
            return
        }
        await expect(
            page.getByRole('dialog', { includeHidden: true }),
        ).toHaveCount(0)
        await expect(edit).toBeFocused()
    })
}

for (const variant of ['default', 'customized', 'confirmed']) {
    test(`\`RepeaterField\` focuses the added member when a preceding submit replaces the item keys (${variant} Add)`, async (context) => {
        const membersSchema = (items) => {
            const component = repeater(items)
            if (variant !== 'default') {
                const key = 'settings.members.@addButton.button'
                const props = {
                    label: 'Add member',
                    action: {
                        method: 'action',
                        writing: true,
                        repeaterOperation: 'add',
                    },
                }
                component.schema.push({
                    type: 'slot',
                    key: 'settings.members.@addButton',
                    props: { slot: 'addButton' },
                    schema: [
                        variant === 'confirmed'
                            ? confirmedButton(key, props, {
                                  props: {
                                      heading: 'Add?',
                                      submitActionLabel: 'Confirm',
                                      cancelActionLabel: 'Cancel',
                                  },
                              })
                            : { type: 'button', key, props },
                    ],
                })
            }
            return component
        }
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
                                state: {
                                    members: ['0'],
                                    'members.0.name': 'Ada',
                                },
                                schema: [membersSchema(['0'])],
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
                        nodes: { 'settings.members': membersSchema(members) },
                    },
                })
            },
            {
                component: membersSchema(['random']),
                state: { members: ['random'], 'members.random.name': 'Ada' },
            },
        )
        await page.getByRole('button', { name: 'Save' }).click()
        await expect.poll(() => requests.length).toBe(1)
        const add = page.getByRole('button', { name: 'Add member' })
        await add.click()
        if (variant === 'confirmed') {
            const confirm = page.getByRole('button', { name: 'Confirm' })
            await confirm.click()
            await expect(confirm).toBeDisabled()
        } else await expect(add).toBeDisabled()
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
}

test('`RepeaterField` appends after a save preserves the owning team', async (context) => {
    const saving = Promise.withResolvers()
    context.after(() => saving.resolve())
    const team = repeater(['team'], {
        name: 'teams',
        addActionLabel: 'Add team',
    })
    team.props.itemIdentity = '_record'
    const name = 'teams.team.members'
    team.schema[0].schema.push(repeater([], { name }))
    const state = {
        teams: ['team'],
        'teams.team._record': 7,
        'teams.team.name': 'Design',
        [name]: [],
    }
    const page = await renderRepeater(
        context,
        async (route) => {
            const request = route.request().postDataJSON()
            if (request.method === 'submit') {
                await saving.promise
                return route.fulfill({
                    json: {
                        result: null,
                        submitted: { state, schema: [team] },
                    },
                })
            }
            return route.fulfill({
                json: {
                    result: true,
                    state: { [name]: ['new'], [`${name}.new.name`]: 'Ada' },
                    nodes: {
                        [`settings.${name}`]: repeater(['new'], { name }),
                    },
                },
            })
        },
        { component: team, state },
    )
    await page.getByRole('button', { name: 'Save' }).click()
    const add = page.getByRole('button', { name: 'Add member' })
    await add.click()
    await expect(add).toBeDisabled()
    saving.resolve()
    await expect(page.getByRole('textbox').last()).toHaveValue('Ada')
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
    await expect(page.getByRole('main').getByRole('alert')).not.toBeEmpty()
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
    await expect(up.locator('svg')).toBeVisible()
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
                    submitted: {
                        state: route.request().postDataJSON().state,
                        schema: [component],
                    },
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
            item === 'ada' ? { deletable: false, cloneable: false } : {},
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
        'Clone item 2 of members',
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

test('an empty compact table keeps Add available after deleting its last row', async (context) => {
    const table = (items) => {
        const component = repeater(items)
        Object.assign(component.props, { compact: true, table: [memberColumn] })
        return component
    }
    const page = await renderRepeater(
        context,
        (route) => {
            const members =
                route.request().postDataJSON().method === 'add' ? ['new'] : []
            return route.fulfill({
                json: {
                    result: true,
                    state: { members },
                    nodes: { 'settings.members': table(members) },
                },
            })
        },
        { component: table([]), state: { members: [] } },
    )
    const empty = page.getByText('No items', { exact: true })
    const add = page.getByRole('button', { name: 'Add member' })
    await expect(empty).toBeVisible()
    await expect(page.getByRole('table')).toHaveCount(0)
    await add.click()
    await expect(empty).toHaveCount(0)
    await expect(page.getByRole('textbox')).toBeFocused()
    await page.getByRole('button', { name: /^Delete item/ }).click()
    await expect(empty).toBeVisible()
    await expect(add).toBeFocused()
})

test('empty tables respect unavailable and disabled add actions', async (context) => {
    const component = ['archived', 'disabled'].map((name) => {
        const table = repeater([], {
            name,
            label: name,
            addable: name !== 'archived',
            disabled: name === 'disabled',
        })
        table.props.table = [memberColumn]
        return table
    })
    const page = await renderRepeater(context, undefined, {
        component,
        state: { archived: [], disabled: [] },
    })
    await expect(page.getByText('No items', { exact: true })).toHaveCount(2)
    await expect(
        page.getByRole('button', { name: 'Add member' }),
    ).toBeDisabled()
})

test('a nested table returns focus to a visible drag handle after deleting a sibling', async (context) => {
    const component = repeater(['ada'])
    const links = (items) => {
        const field = repeater(items, {
            name: 'members.ada.links',
            label: 'Links',
            reorderableWithDragAndDrop: true,
            reorderableWithButtons: false,
        })
        field.props.table = [memberColumn]
        field.schema.at(-1).schema.push({
            type: 'slot',
            key: 'hidden',
            props: { slot: 'reorderButton' },
            schema: [],
        })
        return field
    }
    const initial = ['one', 'two', 'three']
    component.schema[0].schema.push(links(initial))
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            const remaining =
                request.method === 'delete'
                    ? ['two', 'three']
                    : request.arguments.items
            return route.fulfill({
                json: {
                    result: true,
                    state: { 'members.ada.links': remaining },
                    nodes: { 'settings.members.ada.links': links(remaining) },
                },
            })
        },
        {
            component,
            state: {
                members: ['ada'],
                'members.ada.links': initial,
                'members.ada.links.two.name': 'Two',
                'members.ada.links.three.name': 'Three',
            },
        },
    )
    await addTheme(page)
    const table = page.getByRole('table')
    await expect(
        table.getByRole('button', { name: /^Move .*3 of links/ }),
    ).toHaveCount(0)
    await table
        .getByRole('button', { name: 'Delete item 1 of links' })
        .press('Enter')
    await expect(table.getByRole('textbox')).toHaveCount(2)
    await expect(
        table.getByRole('button', { name: 'Move item 1 of links' }),
    ).toBeFocused()
    await page.keyboard.press('Space')
    await page.keyboard.press('ArrowDown')
    await page.keyboard.press('Space')
    await expect(table.getByRole('textbox').first()).toHaveValue('Three')
})

// Freeze the first move midway and the reversal at its start, independent of frame rate.
async function watchRowMotion(rows) {
    await rows.evaluateAll((items) => {
        window.rowMotion = new MutationObserver(() => {
            window.rowPositions = items.map((item) => {
                const motion = item
                    .getAnimations()
                    .find(({ effect }) =>
                        effect.getKeyframes().some((frame) => frame.translate),
                    )
                if (!motion) return null
                motion.pause()
                motion.currentTime = window.rowPositions
                    ? 0
                    : motion.effect.getTiming().duration / 2
                return item.getBoundingClientRect().top
            })
        })
        window.rowMotion.observe(items[0].parentElement, { childList: true })
    })
}

test('a stacked table queues one keyboard drop behind a pending edit and keeps focus and errors keyed', async (context) => {
    const release = Promise.withResolvers()
    context.after(() => release.resolve())
    const requests = []
    const component = repeater(['ada', 'grace', 'linus'], {
        reorderableWithDragAndDrop: true,
        reorderableWithButtons: false,
    })
    Object.assign(component.props, { compact: true, table: [memberColumn] })
    component.schema[0].schema[0].props.live = { debounce: 0 }
    const page = await renderRepeater(
        context,
        async (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            if (requests.length === 1) {
                await release.promise
                return route.fulfill({ json: { result: null } })
            }
            return route.fulfill({
                json: {
                    result: true,
                    state: { members: request.arguments.items },
                    errors: { 'members.ada.name': 'Choose another name.' },
                },
            })
        },
        { component },
    )
    await page.setViewportSize({ width: 390, height: 844 })
    await addTheme(page)
    const names = page.getByRole('textbox')
    await names.first().fill('Edited')
    await expect.poll(() => requests.length).toBe(1)
    const handle = page.getByRole('button', { name: 'Move item 1 of members' })
    await watchRowMotion(page.locator('tbody tr'))
    await handle.press('Space')
    await page.keyboard.press('ArrowDown')
    await expect(names.nth(1)).toHaveValue('Edited')
    await expect(handle).toBeFocused()
    const midway = await page.evaluate(() => window.rowPositions[0])
    assert.notEqual(midway, null)
    await page.keyboard.press('Escape')
    await expect(names.first()).toHaveValue('Edited')
    const reversal = await page.evaluate(() => window.rowPositions[0])
    expect(reversal).toBeCloseTo(midway, 1)
    await page.emulateMedia({ reducedMotion: 'reduce' })
    await handle.press('Space')
    await page.keyboard.press('ArrowDown')
    await page.keyboard.press('ArrowDown')
    await expect(names.last()).toHaveValue('Edited')
    assert.deepEqual(await page.evaluate(() => window.rowPositions), [
        null,
        null,
        null,
    ])
    await page.keyboard.press('Space')
    assert.equal(requests.length, 1)
    release.resolve()
    await expect(names.last()).toHaveAccessibleDescription(
        'Choose another name.',
    )
    await expect(names.last()).toHaveValue('Edited')
    await expect(names.last()).toBeFocused()
    assert.equal(requests.length, 2)
    assert.deepEqual(requests[1].arguments, {
        items: ['grace', 'linus', 'ada'],
    })
})

function confirmedDrag() {
    const component = repeater(['ada', 'grace', 'linus'], {
        reorderableWithDragAndDrop: true,
    })
    const key = 'settings.members.ada.@reorderButton'
    component.schema[0].schema.push({
        type: 'slot',
        key,
        props: { slot: 'reorderButton' },
        schema: [
            confirmedButton(
                `${key}.button`,
                {
                    label: 'Move Ada',
                    trigger: 'iconButton',
                    action: {
                        method: 'action',
                        writing: true,
                        repeaterOperation: 'reorder',
                    },
                },
                {
                    props: {
                        heading: 'Move Ada?',
                        submitActionLabel: 'Apply',
                        cancelActionLabel: 'Cancel',
                    },
                },
            ),
        ],
    })
    return component
}

test('a pending edit changing the order cancels a stale drag confirmation', async (context) => {
    const release = Promise.withResolvers()
    context.after(() => release.resolve())
    const requests = []
    const component = confirmedDrag()
    component.schema[0].schema[0].props.live = { debounce: 0 }
    const page = await renderRepeater(
        context,
        async (route) => {
            requests.push(route.request().postDataJSON())
            await release.promise
            return route.fulfill({
                json: {
                    result: null,
                    state: { members: ['linus', 'ada', 'grace'] },
                },
            })
        },
        { component },
    )
    await page.getByRole('textbox').first().fill('Edited')
    await expect.poll(() => requests.length).toBe(1)
    await page.getByRole('button', { name: /^Move Ada/ }).press('Space')
    await page.keyboard.press('ArrowDown')
    await page.keyboard.press('Space')
    await expect(page.getByRole('alertdialog')).toBeVisible()
    release.resolve()
    await expect(page.getByRole('alertdialog')).toHaveCount(0)
    await expect(page.getByRole('textbox').first()).toHaveValue('Linus')
    assert.equal(requests.length, 1)
})

test('a customized drop confirms the dragged row rather than its displaced neighbor', async (context) => {
    const requests = []
    const component = confirmedDrag()
    const key = 'settings.members.ada.@reorderButton'
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            return route.fulfill({
                json: {
                    result: true,
                    state: { members: request.arguments.items },
                },
            })
        },
        { component },
    )
    const handle = page.getByRole('button', { name: /^Move Ada/ })
    for (const choice of ['Cancel', 'Apply']) {
        await handle.press('Space')
        await page.keyboard.press('ArrowDown')
        await page.keyboard.press('Space')
        const dialog = page.getByRole('alertdialog', { name: 'Move Ada?' })
        await expect(dialog).toBeVisible()
        assert.deepEqual(requests, [])
        await dialog.getByRole('button', { name: choice, exact: true }).click()
        await expect(dialog).toHaveCount(0)
    }
    await expect(page.getByRole('textbox').nth(1)).toHaveValue('Ada')
    assert.deepEqual(
        requests.map(({ component, arguments: args }) => [component, args]),
        [[`${key}.button`, { items: ['grace', 'ada', 'linus'] }]],
    )
})

test('a touch drag reorders a table once without move buttons', async (context) => {
    const requests = []
    const component = repeater(['ada', 'grace', 'linus'], {
        reorderableWithDragAndDrop: true,
        reorderableWithButtons: false,
    })
    component.props.table = [memberColumn]
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            return route.fulfill({
                json: {
                    result: true,
                    state: { members: request.arguments.items },
                },
            })
        },
        { component, hasTouch: true },
    )
    await addTheme(page)
    const handles = page.getByRole('button', { name: /^Move item/ })
    const first = await handles.first().boundingBox()
    const last = await handles.last().boundingBox()
    const session = await page.context().newCDPSession(page)
    const touch = (type, y) =>
        session.send('Input.dispatchTouchEvent', {
            type,
            touchPoints:
                y === undefined ? [] : [{ x: first.x + first.width / 2, y }],
        })
    const drag = async () => {
        await touch('touchStart', first.y + first.height / 2)
        await touch('touchMove', first.y + first.height)
        await touch('touchMove', last.y + last.height)
        await expect(page.getByRole('textbox').last()).toHaveValue('Ada')
    }
    await drag()
    await touch('touchCancel')
    await expect(page.getByRole('textbox').first()).toHaveValue('Ada')
    assert.equal(requests.length, 0)
    // Wait for the handle to return to the original touch coordinates.
    await handles.first().click({ trial: true })
    await drag()
    await touch('touchEnd')
    await expect(page.getByRole('textbox').last()).toHaveValue('Ada')
    await expect.poll(() => requests.length).toBe(1)
    assert.deepEqual(
        requests.map((request) => request.arguments.items),
        [['grace', 'linus', 'ada']],
    )
})

test('a table repeater keeps its fields, validation and action focus when its container stacks the cells', async (context) => {
    const members = ['ada', 'grace']
    const table = (items) => {
        const component = repeater(items, { addBetween: true })
        component.props.table = [{ ...memberColumn, required: true }]
        for (const row of component.schema) {
            row.schema[0].props.required = true
            row.expressions = {
                cloneable: { filled: { state: row.schema[0].props.name } },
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
    await addTheme(page)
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
        name: 'Clone item 2 of members',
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
    // A wide table floats the message under its cell while the field is focused or hovered.
    const message = page.locator('[popover]', { hasText: 'Enter a member.' })
    await expect(message).toHaveCount(0)
    await page.evaluate(() => {
        document.querySelector('main').style.width = '576px'
    })
    await expect(message).toBeVisible()
    await expect(names.nth(1)).toHaveAccessibleDescription('Enter a member.')
    await names.nth(1).press('Escape')
    await expect(message).toBeHidden()
    await expect(names.nth(1)).toHaveAccessibleDescription('Enter a member.')
    await names.first().focus()
    await names.nth(1).focus()
    await expect(message).toBeVisible()
    await names.first().focus()
    await expect(message).toBeHidden()
    await expect(names.nth(1)).toHaveAccessibleDescription('Enter a member.')
    // Hovering opens it too, and Escape still dismisses it while focus stays in another cell.
    await names.nth(1).hover()
    await expect(message).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(message).toBeHidden()
    await expect(names.first()).toBeFocused()
    await page.evaluate(() => {
        document.querySelector('main').style.width = '575px'
    })
    await names.nth(1).focus()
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

test('a table repeater scopes both an Edit column and a customized toolbar action to the row', async (context) => {
    const component = confirmedRepeater(['ada'])
    component.props.label = 'Teams'
    component.props.itemIdentity = '_record'
    component.props.table = [
        memberColumn,
        { ...memberColumn, label: 'Role' },
        { ...memberColumn, label: 'Edit' },
    ]
    const [row] = component.schema
    row.props.cloneable = false
    row.schema.push(
        {
            type: 'text-input',
            key: `${row.key}.role`,
            props: {
                name: 'members.ada.role',
                label: 'Role',
                type: 'text',
                live: null,
            },
        },
        modalButton(`${row.key}.edit`),
    )
    const requests = []
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            if (request.method === 'prepareSurface') {
                return route.fulfill({
                    json: {
                        result: surfaceContent({ name: 'Ada' }, [
                            surfaceField(),
                        ]),
                    },
                })
            }
            return route.fulfill({
                json: {
                    result: true,
                    state: { members: [] },
                    nodes: { [component.key]: { ...component, schema: [] } },
                },
            })
        },
        {
            component,
            state: {
                members: ['ada'],
                'members.ada._record': 11,
                'members.ada.name': 'Ada',
                'members.ada.role': 'Writer',
            },
        },
    )
    const table = page.getByRole('table', { name: 'Teams' })
    const cells = table.getByRole('cell')
    await expect(cells).toHaveCount(4)
    await cells.nth(1).getByRole('textbox', { name: 'Role' }).fill('Editor')
    const edit = cells.nth(2).getByRole('button', { name: 'Edit' })
    await edit.click()
    const dialog = page.getByRole('dialog', { name: 'Edit' })
    await expect(dialog.getByRole('textbox')).toHaveValue('Ada')
    assert.equal(requests[0].component, `${row.key}.edit`)
    assert.deepEqual(requests[0].arguments.mount, { identity: 11 })
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await expect(edit).toBeFocused()

    const toolbar = cells.nth(3).getByRole('toolbar')
    await toolbar
        .getByRole('button', { name: 'Remove item 1 of teams' })
        .click()
    await page
        .getByRole('alertdialog')
        .getByRole('button', { name: 'Remove member' })
        .click()
    await expect(table).toHaveCount(0)
    assert.equal(requests[1].method, 'delete')
    assert.deepEqual(requests[1].arguments, { item: 'ada', identity: 11 })
    assert.equal(requests[1].state['members.ada.role'], 'Editor')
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
    await expect(
        page.getByRole('toolbar', {
            name: 'Actions for item 1 of members',
            exact: true,
        }),
    ).toContainText('Clone')
    await expect(page.locator(':focus')).toHaveAccessibleName(
        /item 1 of members$/,
    )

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
            const response = invalid
                ? { errors: { members: 'Add at least one member.' } }
                : { submitted: { state: { members: [] }, schema: [component] } }
            invalid = false
            return route.fulfill({ json: { result: null, ...response } })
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
                    if (request.method === 'submit') {
                        const members = ['ada', 'grace']
                        return route.fulfill({
                            json: {
                                result: null,
                                submitted: {
                                    state: {
                                        ...request.state,
                                        members,
                                        'members.grace.name': 'Grace',
                                    },
                                    schema: [repeater(members)],
                                },
                            },
                        })
                    }
                    const members = ['ada', 'grace', 'linus']
                    return route.fulfill({
                        json: {
                            result: null,
                            state: {
                                members,
                                'members.linus.name': 'Linus',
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
            // The form reports its failed write, and the action reports a no-op.
            const failure =
                outcome === 'failure'
                    ? page.locator('.fi-fo-actions-error')
                    : page
                          .getByRole('listitem')
                          .filter({ hasText: 'could not be applied' })
            await expect(failure).not.toBeEmpty()
            const save = page.getByRole('button', { name: 'Save', exact: true })
            await save.click()
            await expect(page.getByRole('textbox')).toHaveCount(2)
            await expect(save).toBeFocused()
            if (outcome === 'failure') await expect(failure).toBeEmpty()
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
                name: 'Clone item 1 of links',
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

test('delete confirmation opens and dismisses locally, retains draft expressions, retries failures and accepts a false no-op result', async (context) => {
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
                return route.fulfill({
                    status: 403,
                    json: { message: 'Denied' },
                })
            }

            const members =
                requests.length === 2
                    ? request.state.members
                    : request.state.members.filter(
                          (item) => item !== request.arguments.item,
                      )

            return route.fulfill({
                json: {
                    result: requests.length === 2 ? false : true,
                    state: { members },
                    nodes: { 'settings.members': confirmedRepeater(members) },
                },
            })
        },
        { component: confirmedRepeater(['ada', 'grace', 'linus']) },
    )
    const trigger = page.getByRole('button', {
        name: 'Remove item 2 of members',
        exact: true,
    })
    const dialog = page.getByRole('alertdialog', {
        name: 'Remove member?',
        exact: true,
    })

    await expect(page.locator('[role="alertdialog"]')).toHaveCount(0)
    await page
        .getByRole('textbox', { name: 'Member name' })
        .nth(1)
        .fill('Grace edited')
    await trigger.focus()
    await trigger.press('Enter')
    await expect(dialog).toHaveAccessibleDescription('Grace edited')
    const cancel = dialog.getByRole('button', {
        name: 'Keep member',
        exact: true,
    })
    const confirm = dialog.getByRole('button', {
        name: 'Remove member',
        exact: true,
    })
    await expect(cancel).toBeFocused()
    await cancel.click()
    await expect(dialog).toHaveCount(0)
    await expect(trigger).toBeFocused()
    await trigger.press('Space')
    await expect(dialog).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(dialog).toHaveCount(0)
    assert.equal(requests.length, 0)

    await trigger.click()
    await confirm.click()
    await expect(confirm).toHaveAttribute('aria-busy', 'true')
    await expect(cancel).toHaveAttribute('aria-disabled', 'true')
    await confirm.press('Enter')
    await cancel.press('Enter')
    await page.keyboard.press('Escape')
    await expect(dialog).toBeVisible()
    assert.equal(requests.length, 1)
    release.resolve()
    await expect(
        page.getByRole('listitem').filter({ hasText: "aren't allowed" }),
    ).toBeVisible()
    await expect(confirm).not.toHaveAttribute('aria-busy', 'true')
    await confirm.click()
    await expect(dialog).toHaveCount(0)
    await expect(page.getByRole('textbox')).toHaveCount(3)
    await expect(page.getByRole('textbox').nth(1)).toHaveValue('Grace edited')
    await expect(trigger).toBeFocused()
    await trigger.click()
    await confirm.click()
    await expect(dialog).toHaveCount(0)
    await expect(page.getByRole('textbox')).toHaveCount(2)
    await expect(page.getByRole('textbox').nth(0)).toHaveValue('Ada')
    await expect(page.getByRole('textbox').nth(1)).toHaveValue('Linus')
    await expect(
        page
            .getByRole('toolbar', {
                name: 'Actions for item 2 of members',
                exact: true,
            })
            .getByRole('button')
            .first(),
    ).toBeFocused()
    assert.deepEqual(
        requests.map((request) => [
            request.component,
            request.method,
            request.arguments.item,
        ]),
        [
            ['settings.members', 'delete', 'grace'],
            ['settings.members', 'delete', 'grace'],
            ['settings.members', 'delete', 'grace'],
        ],
    )
    assert.equal(requests[2].state['members.grace.name'], 'Grace edited')
})

for (const change of ['reorder', 'replace', 'remove', 'reload']) {
    test(`an open confirmation follows its item through ${change} without targeting a replacement`, async (context) => {
        const release = Promise.withResolvers()
        context.after(() => release.resolve())
        const requests = []
        const initial = confirmedRepeater(['ada', 'grace', 'linus'])
        initial.props.itemIdentity = '_record'
        initial.schema[0].schema[0].props.live = { debounce: 0 }
        const page = await renderRepeater(
            context,
            async (route) => {
                const request = route.request().postDataJSON()
                requests.push(request)

                if (requests.length === 1) {
                    await release.promise
                    const members =
                        change === 'reorder'
                            ? ['grace', 'linus', 'ada']
                            : change === 'remove'
                              ? ['ada', 'linus']
                              : request.state.members
                    const component = confirmedRepeater(members)
                    component.props.itemIdentity = '_record'
                    const state = {
                        members,
                        ...(change === 'replace'
                            ? { 'members.grace._record': 99 }
                            : {}),
                    }

                    return route.fulfill({
                        json:
                            change === 'reload'
                                ? {
                                      result: null,
                                      submitted: {
                                          state: { ...request.state, ...state },
                                          schema: [component],
                                      },
                                  }
                                : {
                                      result: null,
                                      state,
                                      nodes: { 'settings.members': component },
                                  },
                    })
                }

                const members = request.state.members.filter(
                    (item) => item !== request.arguments.item,
                )
                return route.fulfill({
                    json: {
                        result: null,
                        state: { members },
                        nodes: {
                            'settings.members': confirmedRepeater(members),
                        },
                    },
                })
            },
            {
                component: initial,
                state: {
                    members: ['ada', 'grace', 'linus'],
                    'members.ada.name': 'Ada',
                    'members.ada._record': 11,
                    'members.grace.name': 'Grace',
                    'members.grace._record': 22,
                    'members.linus.name': 'Linus',
                    'members.linus._record': 33,
                },
            },
        )

        if (change === 'reload') {
            await page
                .getByRole('button', { name: 'Save', exact: true })
                .click()
        } else {
            await page.getByRole('textbox').first().fill('Ada edited')
        }
        await expect.poll(() => requests.length).toBe(1)
        await page
            .getByRole('button', {
                name: 'Remove item 2 of members',
                exact: true,
            })
            .click()
        const dialog = page.getByRole('alertdialog')
        await expect(dialog).toHaveAccessibleDescription('Grace')
        release.resolve()

        if (change !== 'reorder') {
            await expect(dialog).toHaveCount(0)
            assert.equal(requests.length, 1)
            if (change === 'replace') {
                await page
                    .getByRole('button', {
                        name: 'Remove item 2 of members',
                        exact: true,
                    })
                    .click()
                await expect(page.getByRole('alertdialog')).toBeVisible()
                await page
                    .getByRole('alertdialog')
                    .getByRole('button', { name: 'Keep member', exact: true })
                    .click()
            }
            return
        }

        await expect(page.getByRole('textbox').first()).toHaveValue('Grace')
        await expect(dialog).toBeVisible()
        await dialog
            .getByRole('button', { name: 'Remove member', exact: true })
            .click()
        await expect(dialog).toHaveCount(0)
        await expect(page.getByRole('textbox').first()).toHaveValue('Linus')
        assert.equal(requests[1].arguments.item, 'grace')
        assert.equal(requests[1].arguments.identity, 22)
    })
}

for (const mode of ['confirmation', 'preparing', 'queued action']) {
    test(`ancestor replacement disposes a descendant ${mode} even when the child record selector stays the same`, async (context) => {
        const update = Promise.withResolvers()
        const preparation = Promise.withResolvers()
        context.after(() => {
            update.resolve()
            preparation.resolve()
        })
        const requests = []
        const structure = () => {
            const component = repeater(['team'], { name: 'teams' })
            component.props.itemIdentity = '_record'
            const child = confirmedRepeater(['ada'])
            // Put the child in the ancestor's state and component scopes.
            const nested = JSON.parse(
                JSON.stringify(child)
                    .replaceAll(
                        'settings.members',
                        'settings.teams.team.members',
                    )
                    .replaceAll('"members', '"teams.team.members'),
            )
            nested.props.itemIdentity = '_record'
            const button =
                mode === 'confirmation'
                    ? null
                    : mode === 'preparing'
                      ? modalButton('settings.teams.team.members.ada.edit')
                      : {
                            type: 'button',
                            key: 'settings.teams.team.members.ada.edit',
                            props: {
                                label: 'Run custom action',
                                action: { method: 'action', writing: true },
                            },
                        }
            if (button) nested.schema[0].schema.push(button)
            component.schema[0].schema.push(nested)
            return component
        }
        const initial = structure()
        initial.schema[0].schema[0].props.live = { debounce: 0 }
        const page = await renderRepeater(
            context,
            async (route) => {
                const request = route.request().postDataJSON()
                requests.push(request)
                if (request.method === 'afterStateUpdated') {
                    await update.promise
                    return route.fulfill({
                        json: {
                            result: null,
                            state: {
                                'teams.team._record': 99,
                                'teams.team.name': 'Replacement',
                            },
                            nodes: { 'settings.teams': structure() },
                        },
                    })
                }
                if (request.method === 'prepareSurface') {
                    await preparation.promise
                    return route
                        .fulfill({
                            json: {
                                result: surfaceContent(),
                            },
                        })
                        .catch(() => {})
                }
                return route.fulfill({ json: { result: null } })
            },
            {
                component: initial,
                state: {
                    teams: ['team'],
                    'teams.team._record': 1,
                    'teams.team.name': 'Original',
                    'teams.team.members': ['ada'],
                    'teams.team.members.ada._record': 7,
                    'teams.team.members.ada.name': 'Ada',
                },
            },
        )
        await page.getByRole('textbox').first().fill('Send update')
        await expect.poll(() => requests.length).toBe(1)
        if (mode === 'confirmation') {
            await page
                .getByRole('button', {
                    name: 'Remove item 1 of members',
                    exact: true,
                })
                .click()
            await expect(page.getByRole('alertdialog')).toBeVisible()
        } else {
            await page
                .getByRole('button', {
                    name: mode === 'preparing' ? 'Edit' : 'Run custom action',
                    exact: true,
                })
                .click()
            if (mode === 'preparing')
                await expect.poll(() => requests.length).toBe(2)
            else
                await expect(
                    page.getByRole('button', {
                        name: 'Run custom action',
                        exact: true,
                    }),
                ).toHaveAttribute('aria-busy', 'true')
        }
        update.resolve()
        await expect(page.getByRole('textbox').first()).toHaveValue(
            'Replacement',
        )
        await expect(page.getByRole('dialog')).toHaveCount(0)
        await expect(page.getByRole('alertdialog')).toHaveCount(0)
        preparation.resolve()
        await page.getByRole('button', { name: 'Save', exact: true }).click()
        await expect.poll(() => requests.at(-1)?.method).toBe('submit')
        assert.equal(
            requests.some(({ method }) => method === 'action'),
            false,
        )
    })
}

test('`RepeaterField` labels, collapses and caps its items and reorders them by keyboard drag', async (context) => {
    const requests = []
    const component = repeater(['ada', 'grace', 'linus'], {
        collapsible: true,
        reorderableWithDragAndDrop: true,
        reorderableWithButtons: false,
        itemLabel: () => 'Member',
    })
    Object.assign(component.props, {
        itemNumbers: true,
        labelBetweenItems: 'then',
        maxItems: 3,
    })
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            return route.fulfill({
                json: {
                    result: true,
                    state: { members: request.arguments.items },
                },
            })
        },
        { component },
    )
    const group = page.getByRole('group', { name: 'Members', exact: true })
    const names = group.getByRole('textbox', { name: 'Member name' })

    await expect(group.getByRole('heading', { level: 4 })).toHaveText([
        'Member 1',
        'Member 2',
        'Member 3',
    ])
    await expect(group.getByText('then', { exact: true })).toHaveCount(2)
    // At `maxItems()`, nothing can add or clone items.
    await expect(
        group.getByRole('button', { name: /^Add|^Clone/ }),
    ).toHaveCount(0)
    // Drag and drop keeps the move buttons for screen readers only.
    await expect(
        group.getByRole('button', { name: 'Move down item 1 of members' }),
    ).toHaveClass(/fi-fo-repeater-item-hidden-action/)

    await group
        .getByRole('button', { name: 'Collapse item 2 of members' })
        .click()
    await expect(names).toHaveCount(2)
    await group
        .getByRole('button', { name: 'Expand item 2 of members' })
        .click()
    await expect(names).toHaveCount(3)
    await group
        .getByRole('button', { name: 'Collapse all', exact: true })
        .click()
    await expect(names).toHaveCount(0)
    await group.getByRole('heading', { name: 'Member 1' }).click()
    await expect(names).toHaveCount(1)
    await group.getByRole('button', { name: 'Expand all', exact: true }).click()
    await expect(names).toHaveCount(3)
    expect(requests).toEqual([])

    await group
        .getByRole('button', { name: 'Collapse item 1 of members' })
        .click()
    await expect(names).toHaveCount(2)
    const handle = group.getByRole('button', { name: 'Move item 1 of members' })
    await watchRowMotion(group.locator('.fi-fo-repeater-item'))
    await handle.press('Space')
    await page.keyboard.press('ArrowDown')
    await expect(group.getByRole('heading').first()).toHaveText('Member 2')
    assert.equal(await page.evaluate(() => window.rowPositions.at(-1)), null)
    // Release the paused rows so later clicks hit them where they settle.
    await page.evaluate(() => {
        window.rowMotion.disconnect()
        for (const animation of document.getAnimations()) animation.finish()
    })
    await page.keyboard.press('Escape')
    await group
        .getByRole('button', { name: 'Expand item 1 of members' })
        .click()
    await handle.focus()
    await page.keyboard.press('Space')
    await page.keyboard.press('ArrowDown')
    await page.keyboard.press('Space')
    await expect
        .poll(() =>
            names.evaluateAll((inputs) => inputs.map((input) => input.value)),
        )
        .toEqual(['Grace', 'Ada', 'Linus'])
    await expect(
        group.getByRole('button', { name: 'Move item 2 of members' }),
    ).toBeFocused()
    expect(
        requests.map(({ component, method, arguments: values }) => [
            component,
            method,
            values,
        ]),
    ).toEqual([
        ['settings.members', 'reorder', { items: ['grace', 'ada', 'linus'] }],
    ])
})
