import { test } from 'node:test'
import { expect } from 'playwright/test'

import { checkAccessibility, schemaPage } from './schema-page.mjs'

const text = {
    type: 'text-input',
    props: {
        name: 'text',
        label: 'Text',
        type: 'text',
        extraInputAttributes: { id: 'needle' },
        required: true,
    },
}
const contains = {
    name: 'contains',
    label: 'Contains',
    inverseLabel: 'Does not contain',
    schema: [text],
    defaults: { text: 'migration' },
}
const constraints = [
    {
        name: 'name',
        label: 'Name',
        group: 'Project',
        icon: 'query-builder::constraints.text',
        operators: [
            contains,
            {
                name: 'isFilled',
                label: 'Is filled',
                inverseLabel: 'Is blank',
                schema: [],
                defaults: {},
            },
        ],
    },
    {
        name: 'owner',
        label: 'Owner',
        group: 'People',
        icon: 'heroicon-user',
        operators: [
            {
                ...contains,
                schema: [
                    text,
                    {
                        type: 'checkbox',
                        props: {
                            name: 'exact',
                            label: 'Match case',
                            inline: true,
                        },
                    },
                ],
                defaults: { text: null, exact: false },
            },
        ],
    },
]

function projects(filterDrafts = {}) {
    return {
        type: 'table',
        key: 'projects',
        props: {
            columns: [{ name: 'name', label: 'Project', sortable: false }],
            records: [
                {
                    key: '1',
                    cells: [
                        {
                            type: 'text-column',
                            props: { state: 'Billing migration' },
                        },
                    ],
                },
            ],
            page: 1,
            perPage: 10,
            paginationPageOptions: [10],
            sort: null,
            direction: 'asc',
            total: 1,
            hasRecordUrl: false,
            filters: [
                {
                    type: 'rule-builder',
                    props: {
                        label: 'Rules',
                        name: 'queryBuilder',
                        constraints,
                        disabled: false,
                        helperText: null,
                        live: null,
                        required: false,
                        maxRules: 4,
                        maxNestingDepth: 2,
                    },
                },
            ],
            filterDrafts,
        },
    }
}

test('the rule builder edits nested settings by keyboard and applies only the filter tree', async (context) => {
    const calls = []
    const table = projects()
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                props: { state: { text: 'Team' }, submitActionLabel: 'Save' },
                schema: [
                    { ...text, props: { ...text.props, label: 'Team' } },
                    { ...table, key: 'settings.projects' },
                ],
            },
        ],
        (request) => {
            calls.push(request)
            const appliedFilters = request.arguments.filters
            return {
                result: {
                    ...table.props,
                    appliedFilters,
                    filterIndicators: appliedFilters.queryBuilder
                        ? [
                              {
                                  filter: 'queryBuilder',
                                  label: 'Name is blank or owner contains Ada',
                                  removable: true,
                                  removeField: 'rules',
                                  color: null,
                              },
                          ]
                        : [],
                },
            }
        },
    )
    const filters = page.getByRole('button', { name: /^Filters\b/ })
    const add = page.getByRole('button', { name: 'Add rule' })
    const apply = page.getByRole('button', { name: 'Apply filters' })
    await filters.press('Enter')
    await expect(add).toBeFocused()
    await page.keyboard.press('Enter')
    await expect(
        page
            .getByRole('group', { name: 'Project', exact: true })
            .getByRole('menuitem', { name: 'Name' }),
    ).toBeFocused()
    await expect(
        page.getByRole('menuitem', { name: 'Name' }).locator('svg'),
    ).toBeVisible()
    await page.keyboard.press('Enter')
    const operator = page.getByRole('combobox', { name: 'Name' })
    await expect(operator).toBeFocused()
    await expect(page.getByLabel('Text')).toHaveValue('migration')
    await operator.press('ArrowDown')
    await expect(operator).toHaveValue('contains.inverse')
    await expect(page.getByLabel('Text')).toHaveValue('migration')
    await operator.press('End')
    await expect(page.getByLabel('Text')).toHaveCount(0)
    await page.getByRole('radio', { name: 'AND' }).press('ArrowRight')
    await page.getByRole('button', { name: 'Add group' }).press('Enter')
    await page.keyboard.press('ArrowDown')
    await expect(
        page
            .getByRole('group', { name: 'People' })
            .getByRole('menuitem', { name: 'Owner' }),
    ).toBeFocused()
    await page.keyboard.press('Enter')
    const group = page.getByRole('group', { name: 'AND group' })
    await expect(group.getByRole('radio', { name: 'AND' })).toBeFocused()
    await expect(group.getByRole('button', { name: 'Add group' })).toHaveCount(
        0,
    )
    await page.keyboard.press('Tab')
    await group.getByRole('combobox', { name: 'Owner' }).press('Tab')
    await expect(group.getByLabel('Text')).toBeFocused()
    await page.keyboard.type('Ada')
    await page.keyboard.press('Tab')
    await page.keyboard.press('Space')
    await expect(group.getByRole('checkbox')).toBeChecked()
    await checkAccessibility(page)
    expect(
        await page.locator('form').evaluate((form) => [...new FormData(form)]),
    ).toEqual([['text', 'Team']])
    await page.keyboard.press('Escape')
    await expect(filters).toBeFocused()
    expect(calls).toEqual([])
    await filters.press('Enter')
    await expect(group.getByLabel('Text')).toHaveValue('Ada')
    await apply.press('Enter')
    const indicator = page.getByRole('button', {
        name: 'Remove filter Name is blank or owner contains Ada',
    })
    await expect(indicator).toBeVisible()
    await expect(filters).toHaveAccessibleName('Filters 2')
    expect(calls[0].state).toEqual({ text: 'Team' })
    expect(calls[0].arguments.filters).toEqual({
        queryBuilder: {
            boolean: 'or',
            rules: [
                { constraint: 'name', operator: 'isFilled.inverse' },
                {
                    boolean: 'and',
                    rules: [
                        {
                            constraint: 'owner',
                            operator: 'contains',
                            settings: { text: 'Ada', exact: true },
                        },
                    ],
                },
            ],
        },
    })
    await indicator.press('Enter')
    await expect(indicator).toHaveCount(0)
    expect(calls[1].arguments.filters).toEqual({})
    await filters.press('Enter')
    await expect(add).toBeFocused()
    await expect(operator).toHaveCount(0)
})

test('changing a setting from text to a checkbox submits the displayed default', async (context) => {
    const table = projects({
        queryBuilder: {
            boolean: 'and',
            rules: [
                {
                    constraint: 'name',
                    operator: 'contains',
                    settings: { text: '1' },
                },
            ],
        },
    })
    table.props.filters[0].props.constraints = [
        {
            ...constraints[0],
            operators: [
                contains,
                {
                    name: 'matches',
                    label: 'Matches',
                    inverseLabel: 'Does not match',
                    schema: [
                        {
                            type: 'checkbox',
                            props: { name: 'text', label: 'Match text' },
                        },
                    ],
                    defaults: { text: false },
                },
            ],
        },
    ]
    const calls = []
    const page = await schemaPage(context, [table], (request) => {
        calls.push(request.arguments.filters)
        return { result: table.props }
    })
    await page.getByRole('button', { name: 'Filters' }).click()
    await page.getByRole('combobox', { name: 'Name' }).selectOption('matches')
    await expect(page.getByRole('checkbox')).not.toBeChecked()
    await page.getByRole('button', { name: 'Apply filters' }).click()
    await expect.poll(() => calls.length).toBe(1)
    expect(calls[0].queryBuilder.rules[0].settings).toEqual({ text: false })
})

test('a live filter submits nested rule text once after typing', async (context) => {
    const rule = {
        constraint: 'name',
        operator: 'contains',
        settings: { text: '' },
    }
    const table = projects({
        queryBuilder: {
            boolean: 'and',
            rules: [{ boolean: 'or', rules: [rule] }],
        },
    })
    table.props.deferredFilters = false
    table.props.filtersLayout = 'above_content'
    const calls = []
    const page = await schemaPage(
        context,
        [table],
        ({ arguments: selection }) => {
            const { rules } = selection.filters.queryBuilder
            calls.push(rules[0].rules[0].settings.text)
            return {
                result: { ...table.props, appliedFilters: selection.filters },
            }
        },
    )
    await page.getByLabel('Text').pressSequentially('Oak')
    await expect.poll(() => calls).toEqual(['Oak'])
})

test('cloning counts leaves across groups and deleting the last rule prunes its ancestors', async (context) => {
    const rule = {
        constraint: 'name',
        operator: 'contains',
        settings: { text: 'migration' },
    }
    const table = projects({
        queryBuilder: {
            boolean: 'and',
            rules: [{ boolean: 'or', rules: [rule] }],
        },
    })
    const calls = []
    const page = await schemaPage(context, [table], (request) => {
        calls.push(request.arguments.filters)
        return { result: table.props }
    })
    await page.setViewportSize({ width: 360, height: 740 })
    await page.evaluate(() => {
        document.documentElement.dir = 'rtl'
    })
    await page.getByRole('button', { name: 'Filters' }).click()
    const cloneGroup = page.getByRole('button', { name: 'Clone group' })
    const cloneRule = page.getByRole('button', { name: 'Clone Name rule' })
    const remove = page.getByRole('button', { name: 'Delete Name rule' })
    const fields = page.getByLabel('Text')
    await cloneRule.press('Enter')
    await fields.nth(1).fill('update')
    await cloneRule.last().press('Enter')
    await expect(cloneGroup).toBeDisabled()
    await remove.last().press('Enter')
    await cloneGroup.press('Enter')
    await expect(fields).toHaveCount(4)
    await expect(fields.last()).toHaveValue('update')
    await fields.last().fill('edited')
    await expect(fields.nth(1)).toHaveValue('update')
    expect(
        await fields.evaluateAll(
            (inputs) => new Set(inputs.map(({ id }) => id)).size,
        ),
    ).toBe(4)
    for (const button of await page
        .getByRole('button', { name: /^(Add|Clone)/ })
        .all()) {
        await expect(button).toBeDisabled()
    }
    expect(
        await page
            .locator('.fi-ta-filters-dropdown')
            .evaluate((element) => element.scrollWidth <= element.clientWidth),
    ).toBe(true)
    await page.getByRole('button', { name: 'Delete group' }).first().click()
    await remove.first().press('Enter')
    await expect(fields).toHaveValue('edited')
    await remove.press('Enter')
    await expect(cloneGroup).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Add rule' })).toBeFocused()
    await page.getByRole('button', { name: 'Apply filters' }).click()
    await expect.poll(() => calls).toEqual([{}])
})

test('validation reopens the draft with errors on the builder and the exact nested setting', async (context) => {
    const rule = {
        constraint: 'name',
        operator: 'contains.inverse',
        settings: { text: 'first' },
    }
    const nested = { ...rule, settings: { text: 'second' } }
    const table = projects({
        queryBuilder: {
            boolean: 'and',
            rules: [rule, { boolean: 'or', rules: [nested] }],
        },
    })
    const page = await schemaPage(context, [table])
    await page.getByRole('button', { name: 'Filters' }).click()
    await page.route(
        'http://filament.test/',
        (route) =>
            route.fulfill({
                status: 422,
                json: {
                    errors: {
                        'arguments.filters.queryBuilder': ['Check the rules.'],
                        'arguments.filters.queryBuilder.rules.1.rules.0.settings.text':
                            ['Use a longer term.'],
                    },
                },
            }),
        { times: 1 },
    )
    await page.getByRole('button', { name: 'Apply filters' }).click()
    await expect(
        page.getByRole('group', { name: 'Rules', exact: true }),
    ).toHaveAccessibleDescription('Check the rules.')
    await expect(page.getByLabel('Text').first()).not.toHaveAttribute(
        'aria-invalid',
        'true',
    )
    await expect(page.getByLabel('Text').last()).toHaveAccessibleDescription(
        'Use a longer term.',
    )
    await expect(page.getByLabel('Text').last()).toHaveValue('second')
})
