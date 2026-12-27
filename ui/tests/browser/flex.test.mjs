import assert from 'node:assert/strict'
import { test } from 'node:test'
import { expect } from 'playwright/test'

import { repeater } from './fixtures/repeater.mjs'
import { checkAccessibility, schemaPage } from './schema-page.mjs'

const input = (name, label) => ({
    type: 'text-input',
    key: `profile.${name}`,
    props: { name, label, type: 'text' },
})

test('`Flex` switches at every shared breakpoint without moving or remounting fields', async (context) => {
    const calls = []
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'profile',
                props: {
                    state: {
                        breakpoint: 'md',
                        grow: false,
                        name: 'Ada',
                        city: 'York',
                    },
                    submitActionLabel: 'Save',
                },
                schema: [
                    input('breakpoint', 'Breakpoint'),
                    {
                        type: 'checkbox',
                        key: 'profile.grow',
                        props: {
                            name: 'grow',
                            label: 'Grow details',
                            inline: true,
                        },
                    },
                    {
                        type: 'flex',
                        key: 'profile.row',
                        props: {
                            from: 'md',
                            alignment: 'between',
                            verticalAlignment: 'end',
                            extraAttributes: { 'data-testid': 'row' },
                        },
                        expressions: { from: { state: 'breakpoint' } },
                        schemaLayout: {
                            columns: { default: 4 },
                            gap: 'compact',
                        },
                        schema: [
                            {
                                ...input('name', 'Name'),
                                columnSpan: { default: 'full' },
                            },
                            {
                                type: 'raw',
                                key: 'profile.custom',
                                grow: false,
                                growWhen: { state: 'grow' },
                                props: {},
                                schema: [input('city', 'City')],
                            },
                            { type: 'metadata', props: {} },
                            { ...input('secret', 'Secret'), hidden: true },
                        ],
                    },
                ],
            },
        ],
        (request) => {
            calls.push(request)
            return { result: null, errors: { name: ['Check this name.'] } }
        },
    )
    const row = page.getByTestId('row')
    const name = page.getByRole('textbox', { name: 'Name', exact: true })
    const city = page.getByRole('textbox', { name: 'City', exact: true })
    await name.fill('Grace')
    await city.fill('London')
    await name.evaluate((element) => {
        element.identity = 'retained'
    })

    for (const [breakpoint, width] of [
        ['sm', 640],
        ['md', 768],
        ['lg', 1024],
        ['xl', 1280],
        ['2xl', 1536],
    ]) {
        await page.getByLabel('Breakpoint', { exact: true }).fill(breakpoint)
        for (const [viewport, direction] of [
            [width - 1, 'column'],
            [width, 'row'],
        ]) {
            await page.setViewportSize({ width: viewport, height: 900 })
            await expect(row).toHaveCSS('flex-direction', direction)
            const [first, second] = await Promise.all([
                name.boundingBox(),
                city.boundingBox(),
            ])
            if (direction === 'row') {
                assert.ok(second.x > first.x + first.width)
            } else {
                assert.ok(second.y > first.y + first.height)
                assert.ok(Math.abs(first.width - second.width) < 1)
            }
            await name.focus()
            await page.keyboard.press('Tab')
            await expect(city).toBeFocused()
        }
    }

    await page.getByLabel('Breakpoint', { exact: true }).fill('default')
    await page.setViewportSize({ width: 1280, height: 900 })
    await expect(row).toHaveCSS('flex-direction', 'row')
    const first = await name.boundingBox()
    const intrinsic = await city.boundingBox()
    assert.ok(first.width > intrinsic.width * 2)
    await page.getByLabel('Grow details').check()
    await expect
        .poll(async () => {
            const [nameBox, cityBox] = await Promise.all([
                name.boundingBox(),
                city.boundingBox(),
            ])
            return Math.abs(nameBox.width - cityBox.width)
        })
        .toBeLessThan(1)

    await page.evaluate(() => {
        document.documentElement.dir = 'rtl'
    })
    const [rtlName, rtlCity] = await Promise.all([
        name.boundingBox(),
        city.boundingBox(),
    ])
    assert.ok(rtlName.x > rtlCity.x)
    await name.focus()
    await page.keyboard.press('Tab')
    await expect(city).toBeFocused()
    await expect(name).toHaveValue('Grace')
    await expect(city).toHaveValue('London')
    assert.equal(await name.evaluate((element) => element.identity), 'retained')
    assert.equal(await page.locator('form').count(), 1)
    await expect(page.getByLabel('Secret')).toHaveCount(0)

    await page.getByRole('button', { name: 'Save', exact: true }).click()
    await expect(row.getByText('Check this name.')).toBeVisible()
    assert.equal(calls.length, 1)
    assert.equal(calls[0].state.name, 'Grace')
    assert.equal(calls[0].state.city, 'London')
    await expect(name).toHaveValue('Grace')
    await checkAccessibility(page)
})

test('`Flex` keeps nested layouts independent, applies alignment only to rows and reuses spacing', async (context) => {
    const page = await schemaPage(context, [
        {
            type: 'flex',
            props: {
                from: 'md',
                alignment: 'end',
                verticalAlignment: 'center',
                extraAttributes: {
                    'data-testid': 'outer',
                    style: 'height: 320px',
                },
            },
            schemaLayout: { gap: 'none' },
            schema: [
                {
                    type: 'text',
                    grow: false,
                    props: {
                        content: 'Preview',
                        extraAttributes: {
                            style: 'width: 120px; height: 120px',
                        },
                    },
                },
                {
                    type: 'flex',
                    grow: false,
                    props: {
                        from: 'lg',
                        alignment: 'start',
                        verticalAlignment: 'end',
                        extraAttributes: { 'data-testid': 'inner' },
                    },
                    schema: [
                        { type: 'text', props: { content: 'Draft' } },
                        { type: 'text', props: { content: 'Today' } },
                    ],
                },
            ],
        },
    ])
    const outer = page.getByTestId('outer')
    const inner = page.getByTestId('inner')
    await page.setViewportSize({ width: 900, height: 720 })
    await expect(outer).toHaveCSS('flex-direction', 'row')
    await expect(outer).toHaveCSS('align-items', 'center')
    await expect(outer).toHaveCSS('justify-content', /^(flex|flow)-end$/)
    await expect(outer).toHaveCSS('gap', '0px')
    await expect(inner).toHaveCSS('flex-direction', 'column')
    await expect(inner).toHaveCSS('align-items', 'normal')
    await page.setViewportSize({ width: 1024, height: 720 })
    await expect(inner).toHaveCSS('flex-direction', 'row')
    await expect(inner).toHaveCSS('align-items', /^(flex|flow)-end$/)
    await page.setViewportSize({ width: 767, height: 720 })
    await expect(outer).toHaveCSS('flex-direction', 'column')
    await expect(outer).toHaveCSS('align-items', 'normal')
    await expect(outer).toHaveCSS('justify-content', 'normal')
})

test('`Flex` growth follows each locally created and cloned item, including nested collections', async (context) => {
    const requests = []
    const collection = (items, name, label, nested = false) => {
        const component = repeater(items, {
            name,
            root: 'profile',
            label: `${label}s`,
            addActionLabel: `Add ${label.toLowerCase()}`,
        })
        for (const item of component.schema) {
            const path = `${name}.${item.props.item}`
            const field = item.schema[0]
            field.props.label = `${label} name`
            field.grow = true
            field.growWhen = { state: `${path}.enabled` }
            item.schema = [
                {
                    type: 'checkbox',
                    key: `${item.key}.enabled`,
                    props: {
                        name: `${path}.enabled`,
                        label: `Grow ${label.toLowerCase()}`,
                        inline: true,
                    },
                },
                {
                    type: 'flex',
                    key: `${item.key}.row`,
                    props: {
                        from: 'default',
                        alignment: 'start',
                        verticalAlignment: 'start',
                        extraAttributes: {
                            'data-testid': `${label.toLowerCase()}-row`,
                        },
                    },
                    schema: [
                        field,
                        {
                            type: 'text',
                            grow: false,
                            props: { content: 'Draft' },
                        },
                    ],
                },
                ...(nested
                    ? [collection(['__fi__'], `${path}.tasks`, 'Task')]
                    : []),
            ]
        }
        return component
    }
    const template = collection(['__fi__'], 'projects', 'Project', true)
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'profile',
                props: {
                    state: { projects: [], enabled: false },
                    submitActionLabel: 'Save',
                    localItems: {
                        limit: 20,
                        fields: {
                            projects: { limit: 4, mode: 'create' },
                            'projects.__fi__.tasks': {
                                limit: 4,
                                mode: 'create',
                                defaultItems: 1,
                            },
                        },
                        state: {
                            'projects.__fi__.name': 'New project',
                            'projects.__fi__.enabled': true,
                            'projects.__fi__.tasks': [],
                            'projects.__fi__.tasks.__fi__.name': 'New task',
                            'projects.__fi__.tasks.__fi__.enabled': true,
                        },
                        schema: [template],
                    },
                },
                schema: [collection([], 'projects', 'Project')],
            },
        ],
        (request) => {
            requests.push(request)
            return { result: null }
        },
    )
    const projects = page.getByTestId('project-row')
    const tasks = page.getByTestId('task-row')
    const growth = (rows, index) =>
        rows.nth(index).locator(':scope > .fi-sc-item').first()

    await page.getByRole('button', { name: 'Add project', exact: true }).click()
    await expect(growth(projects, 0)).toHaveCSS('flex-grow', '1')
    await expect(growth(tasks, 0)).toHaveCSS('flex-grow', '1')
    await page
        .getByLabel('Project name', { exact: true })
        .fill('Original project')
    await page.getByLabel('Task name', { exact: true }).fill('Original task')

    await page
        .getByRole('button', { name: 'Clone item 1 of projects', exact: true })
        .click()
    await expect(projects).toHaveCount(2)
    await expect(tasks).toHaveCount(2)
    await expect(growth(projects, 1)).toHaveCSS('flex-grow', '1')
    await expect(growth(tasks, 1)).toHaveCSS('flex-grow', '1')
    await page.getByLabel('Grow project', { exact: true }).first().uncheck()
    await page.getByLabel('Grow task', { exact: true }).first().uncheck()
    await expect(growth(projects, 0)).toHaveCSS('flex-grow', '0')
    await expect(growth(tasks, 0)).toHaveCSS('flex-grow', '0')
    await expect(growth(projects, 1)).toHaveCSS('flex-grow', '1')
    await expect(growth(tasks, 1)).toHaveCSS('flex-grow', '1')

    await page
        .getByRole('button', { name: 'Add task', exact: true })
        .first()
        .click()
    await expect(tasks).toHaveCount(3)
    await expect(growth(tasks, 1)).toHaveCSS('flex-grow', '1')
    await page
        .getByLabel('Task name', { exact: true })
        .nth(1)
        .fill('Added task')
    await page
        .getByRole('button', { name: 'Clone item 2 of tasks', exact: true })
        .click()
    await expect(tasks).toHaveCount(4)
    await expect(growth(tasks, 2)).toHaveCSS('flex-grow', '1')
    await page.getByLabel('Grow task', { exact: true }).nth(1).uncheck()
    await expect(growth(tasks, 1)).toHaveCSS('flex-grow', '0')
    await expect(growth(tasks, 2)).toHaveCSS('flex-grow', '1')
    await expect(growth(tasks, 3)).toHaveCSS('flex-grow', '1')
    await expect(
        page.getByLabel('Task name', { exact: true }).nth(2),
    ).toHaveValue('Added task')
    await expect(
        page.getByLabel('Project name', { exact: true }).nth(1),
    ).toHaveValue('Original project')
    assert.deepEqual(requests, [])
})
