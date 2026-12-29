import { test } from 'node:test'
import { expect } from 'playwright/test'

import { checkAccessibility, schemaPage } from './schema-page.mjs'

const keys = ['9007199254740993', '007', 'pine:3']
const move = (records, { movedKey, toIndex }) => {
    const order = [...records]
    const [record] = order.splice(
        order.findIndex(({ key }) => key === movedKey),
        1,
    )
    order.splice(toIndex, 0, record)
    return order
}
const record = (key, approved = false) => ({
    key,
    cells: [
        { type: 'text-column', props: { state: key } },
        {
            type: 'checkbox-column',
            props: { state: approved, disabled: false },
        },
    ],
})
const table = {
    type: 'table',
    key: 'projects',
    props: {
        columns: [
            { name: 'name', label: 'Name', sortable: true },
            { name: 'approved', label: 'Approved', sortable: false },
        ],
        records: keys.map((key) => record(key)),
        sort: 'name',
        direction: 'desc',
        sorts: [{ name: 'popular', label: 'Popular' }],
        filters: [],
        page: 1,
        perPage: 3,
        total: 3,
        paginationPageOptions: [],
        hasRecordUrl: false,
        reordering: true,
        reorderToken: 'window',
        reorderRecordsTriggerAction: {
            type: 'button',
            key: 'finish',
            props: { label: 'Done', trigger: 'button', icon: null },
        },
    },
}
const handles = (page) => page.getByRole('button', { name: /^Reorder item / })
const names = (page) => page.locator('tbody .fi-ta-text')
const announcement = (page) => page.locator('body > [aria-live="assertive"]')

for (const split of [true, false]) {
    test(`reorders ${split ? 'split' : 'mobile stacked'} records without table headings`, async (context) => {
        const props = {
            ...table.props,
            hasColumnsLayout: split,
            stackedOnMobile: !split,
            records: table.props.records.map((row) => ({
                ...row,
                layout: split
                    ? [
                          { type: 'split', children: [{ name: 'name' }] },
                          {
                              type: 'panel',
                              collapsed: true,
                              children: [{ name: 'approved' }],
                          },
                      ]
                    : undefined,
            })),
        }
        const page = await schemaPage(
            context,
            [{ ...table, props }],
            (request) => {
                if (request.method === 'reorderTable') {
                    props.records = move(props.records, request.arguments)
                    return { result: null }
                }
                return { result: props }
            },
        )
        await page.setViewportSize({ width: 390, height: 830 })
        const list = page.getByRole('list', { name: 'projects' })
        await expect(list.getByRole('listitem')).toHaveCount(3)
        await expect(
            page.getByRole('button', { name: /Expand\/collapse/ }),
        ).toHaveCount(0)
        await handles(page).first().press('Space')
        await page.keyboard.press('ArrowDown')
        await page.keyboard.press('Space')
        await expect(list.locator('.fi-ta-text')).toHaveText([
            keys[1],
            keys[0],
            keys[2],
        ])
        await handles(page).first().click()
        await page
            .getByRole('menuitem', { name: `Move ${keys[1]} down` })
            .click()
        await expect(list.locator('.fi-ta-text')).toHaveText(keys)
        await expect(handles(page).first()).toBeEnabled()
        await checkAccessibility(page)
    })
}

test('the reorder trigger respects hidden and disabled schema actions', async (context) => {
    const props = {
        ...table.props,
        reordering: undefined,
        reorderToken: undefined,
        sorts: [],
    }
    const page = await schemaPage(context, [
        {
            ...table,
            props: {
                ...props,
                reorderRecordsTriggerAction: {
                    type: 'button',
                    hidden: true,
                    props: {},
                },
            },
        },
        {
            ...table,
            key: 'tasks',
            props: {
                ...props,
                reorderRecordsTriggerAction: {
                    type: 'button',
                    key: 'tasks.reorderRecords',
                    props: { label: 'Prioritize', disabled: true },
                },
            },
        },
    ])
    await expect(page.locator('.fi-ta-header-toolbar')).toHaveCount(1)
    const trigger = page.getByRole('button', { name: 'Prioritize' })
    await expect(trigger).toBeDisabled()
    await expect(trigger).toHaveAttribute(
        'data-fi-action',
        'tasks.reorderRecords',
    )
})

test('a custom header and footer place the reorder action and its status independently', async (context) => {
    const schema = [
        {
            type: 'slot',
            props: { slot: 'header' },
            schema: [{ type: 'table-reorder-trigger', props: {} }],
        },
        {
            type: 'slot',
            props: { slot: 'footer' },
            schema: [{ type: 'table-reordering-indicator', props: {} }],
        },
    ]
    const page = await schemaPage(context, [{ ...table, schema }], () => ({
        result: {
            ...table.props,
            reordering: undefined,
            reorderToken: undefined,
            reorderRecordsTriggerAction: {
                type: 'button',
                props: { label: 'Prioritize' },
            },
        },
    }))
    const header = page.locator('.fi-ta-header-ctn')
    const footer = page.locator('.fi-ta-footer')
    await expect(footer.getByRole('status')).toHaveText(
        'Drag and drop the records into order.',
    )
    await header.getByRole('button', { name: 'Done' }).click()
    await expect(
        header.getByRole('button', { name: 'Prioritize' }),
    ).toBeVisible()
    await expect(footer).toHaveCount(0)
    await expect(handles(page)).toHaveCount(0)
})

test('`reorderTable()` saves the displayed order once and restores selection, sort, columns and filter drafts', async (context) => {
    const requests = []
    const saving = Promise.withResolvers()
    const properties = {
        ...table.props,
        activeTab: 'active',
        groups: [{ id: 'status', label: 'Status' }],
        grouping: '',
        search: 'a',
        searchable: true,
        columnSearches: { name: 'p' },
        filters: [
            {
                type: 'text-input',
                props: { name: 'name', label: 'Project name', type: 'text' },
            },
        ],
        appliedFilters: { name: 'applied' },
        columnManager: {
            columns: table.props.columns.map(({ name, label }) => ({
                name,
                label,
                toggleable: true,
                visible: true,
            })),
            deferred: true,
            reordered: true,
            reorderable: true,
            persists: false,
        },
        recordSelection: {
            token: 'selected',
            count: 1,
            all: false,
            excluded: 0,
        },
    }
    const ordinary = {
        ...properties,
        grouping: 'status',
        groupingDirection: 'desc',
        reordering: undefined,
        reorderToken: undefined,
        reorderRecordsTriggerAction: {
            type: 'button',
            key: 'prioritize',
            props: {
                label: 'Prioritize',
                extraAttributes: { 'data-projects': 'start' },
            },
        },
        records: [{ ...record(keys[0]), selected: true }],
        paginationPageOptions: [3, 6],
        total: 4,
        page: 2,
        hasRecordUrl: true,
    }
    const toolbar = {
        type: 'slot',
        props: { slot: 'toolbarActions' },
        schema: [
            {
                type: 'button',
                key: 'archive',
                props: { label: 'Archive selected', bulk: true },
            },
        ],
    }
    const page = await schemaPage(
        context,
        [{ ...table, props: ordinary, schema: [toolbar] }],
        async (request) => {
            requests.push(request)
            if (request.method === 'reorderTable') {
                await saving.promise
                properties.records = move(properties.records, request.arguments)
                properties.reorderToken = 'updated'
                return { result: null }
            }
            return {
                result: request.arguments.reordering ? properties : ordinary,
            }
        },
    )
    const filters = page.getByRole('button', { name: 'Filters 1', exact: true })
    await filters.click()
    const name = page.getByRole('textbox', { name: 'Project name' })
    await name.fill('Draft')
    await page.keyboard.press('Escape')
    const archive = page.getByRole('button', { name: 'Archive selected' })
    await expect(archive).toBeVisible()
    const start = page.getByRole('button', { name: 'Prioritize' })
    await expect(start).toHaveText('Prioritize')
    await expect(start).toHaveAttribute('data-projects', 'start')
    await expect(start).toHaveAttribute('data-fi-action', 'projects.prioritize')
    await expect(start.locator('.fi-icon')).toHaveCount(0)
    await start.click()
    const done = page.getByRole('button', { name: 'Done' })
    await expect(done).toHaveText('Done')
    await expect(done.locator('.fi-icon')).toHaveCount(0)
    await expect(archive).toHaveCount(0)
    await expect(
        page.locator(
            '.fi-ta-selection-indicator, .fi-ta-grouping-settings, .fi-ta-sorting-settings, .fi-ta-header-cell-sort-btn, [aria-sort], .fi-pagination, button.fi-ta-col',
        ),
    ).toHaveCount(0)
    await expect(page.getByRole('checkbox')).toHaveCount(3)
    await expect(
        page.getByText('Drag and drop the records into order.').first(),
    ).toBeVisible()
    const first = page.getByRole('button', { name: `Reorder item ${keys[0]}` })
    await expect(first).toHaveAccessibleDescription(/position 1 of 3.*Space/)
    await first.press('Space')
    await page.keyboard.press('ArrowUp')
    await page.keyboard.press('Space')
    await first.press('Enter')
    await page.keyboard.press('ArrowDown')
    await expect(names(page)).toHaveText([keys[1], keys[0], keys[2]])
    await expect(announcement(page)).toHaveText(`${keys[0]}, position 2 of 3.`)
    await page.keyboard.press('Escape')
    await expect(names(page)).toHaveText(keys)
    await expect(announcement(page)).toHaveText(
        `Moved ${keys[0]} back to position 1 of 3.`,
    )
    const handle = page.getByRole('button', { name: `Reorder item ${keys[1]}` })
    await handle.press('Enter')
    await page.keyboard.press('ArrowUp')
    await expect(announcement(page)).toHaveText(`${keys[1]}, position 1 of 3.`)
    await page.keyboard.press('Space')
    await expect(page.getByText('Saving order...')).toBeVisible()
    await expect(done).toBeDisabled()
    await expect(handle).toBeDisabled()
    await handle.press('Space')
    await page.keyboard.press('End')
    await page.keyboard.press('Space')
    saving.resolve()
    await expect(handle).toBeEnabled()
    await expect(handle).toBeFocused()
    const order = [keys[1], keys[0], keys[2]]
    await expect(names(page)).toHaveText(order)
    await expect(announcement(page)).toHaveText(
        `Dropped ${keys[1]} at position 1 of 3.`,
    )
    const displayed = {
        reordering: true,
        page: 1,
        perPage: 3,
        tab: 'active',
        sort: 'name',
        direction: 'desc',
        grouping: 'status',
        groupingDirection: 'desc',
        filters: { name: 'applied' },
        search: 'a',
        columnSearches: { name: 'p' },
        columnState: {
            columns: [
                { name: 'name', visible: true },
                { name: 'approved', visible: true },
            ],
            reordered: true,
        },
    }
    const read = {
        method: 'getRecords',
        arguments: { ...displayed, selection: 'selected' },
    }
    expect(
        requests.map(({ method, arguments: input }) => ({
            method,
            arguments: input,
        })),
    ).toEqual([
        read,
        {
            method: 'reorderTable',
            arguments: {
                ...displayed,
                reorderToken: 'window',
                movedKey: keys[1],
                toIndex: 0,
            },
        },
        read,
    ])
    await done.click()
    await expect(archive).toBeVisible()
    await expect(page.locator('[aria-sort]')).toHaveAttribute(
        'aria-sort',
        'descending',
    )
    await expect(
        page.getByRole('checkbox', { name: `Select record ${keys[0]}` }),
    ).toBeChecked()
    expect(requests.at(-1).arguments).not.toHaveProperty('reordering')
    expect(requests.at(-1).arguments.selection).toBe('selected')
    expect(requests.at(-1).arguments.grouping).toBe('status')
    expect(requests.at(-1).arguments.groupingDirection).toBe('desc')
    await expect(page.locator('.fi-ta-grouping-settings')).toBeVisible()
    await filters.click()
    await expect(name).toHaveValue('Draft')
})

test('activating the handle moves a named record one place without dragging or pressing keys', async (context) => {
    const saving = Promise.withResolvers()
    const requests = []
    const props = {
        ...table.props,
        records: [
            { ...record('Aurora'), key: keys[0] },
            { ...record('Cedar'), key: keys[1] },
        ],
        total: 2,
    }
    const page = await schemaPage(
        context,
        [{ ...table, props }],
        async (request) => {
            requests.push(request)
            if (request.method === 'reorderTable') {
                await saving.promise
                props.records = move(props.records, request.arguments)
                props.reorderToken = 'new-window'
                return { result: null }
            }
            return { result: props }
        },
    )
    const handle = page.getByRole('button', { name: 'Reorder item Aurora' })
    const up = page.getByRole('menuitem', { name: 'Move Aurora up' })
    const down = page.getByRole('menuitem', { name: 'Move Aurora down' })
    await expect(page.getByRole('checkbox').first()).toHaveAccessibleName(
        `Approved for Aurora (${keys[0]})`,
    )
    // Switch controls can dispatch a click without any pointer or keyboard events.
    const activate = (control) => control.evaluate((element) => element.click())
    await activate(handle)
    await expect(up).toBeDisabled()
    await expect(down).toBeEnabled()
    await checkAccessibility(page)
    await activate(up)
    await activate(down)
    await expect(names(page)).toHaveText(['Cedar', 'Aurora'])
    await expect(handle).toBeDisabled()
    await activate(handle)
    await expect(page.getByRole('menu')).toHaveCount(0)
    saving.resolve()
    await expect(handle).toBeEnabled()
    await expect(handle).toBeFocused()
    await expect(announcement(page)).toHaveText(
        'Dropped Aurora at position 2 of 2.',
    )
    expect(requests.map(({ method }) => method)).toEqual([
        'reorderTable',
        'getRecords',
    ])
    expect(requests[0].arguments).toMatchObject({
        movedKey: keys[0],
        toIndex: 1,
    })

    await handle.click()
    await expect(down).toBeDisabled()
    await expect(up).toBeEnabled()
    await up.click()
    await expect(names(page)).toHaveText(['Aurora', 'Cedar'])
    await expect(handle).toBeEnabled()
    expect(requests.slice(2).map(({ method }) => method)).toEqual([
        'reorderTable',
        'getRecords',
    ])
    expect(requests[2].arguments).toMatchObject({
        movedKey: keys[0],
        toIndex: 0,
        reorderToken: 'new-window',
    })
})

test('cell edits block dragging until the window refreshes and pointer drops use only this page', async (context) => {
    const editing = Promise.withResolvers()
    const refreshing = Promise.withResolvers()
    const requests = []
    const props = {
        ...table.props,
        reorderRecordsTriggerAction: undefined,
        page: 2,
        total: 6,
        paginationPageOptions: [3],
    }
    const page = await schemaPage(
        context,
        [{ ...table, props }],
        async (request) => {
            requests.push(request)
            if (request.method === 'updateTableColumnState') {
                await editing.promise
                props.records = keys.map((key) => record(key, key === keys[0]))
                props.reorderToken = 'after-edit'
                return {
                    result: {
                        record: props.records[0],
                        columns: ['name', 'approved'],
                    },
                }
            }
            if (request.method === 'reorderTable') {
                props.records = move(props.records, request.arguments)
                props.reorderRecordsTriggerAction =
                    table.props.reorderRecordsTriggerAction
                return { result: null }
            }
            await refreshing.promise
            if (!request.arguments.reordering)
                return {
                    result: {
                        ...props,
                        reordering: undefined,
                        reorderToken: undefined,
                        reorderRecordsTriggerAction: undefined,
                    },
                }
            return { result: props }
        },
    )
    const first = handles(page).first()
    const last = handles(page).last()
    await expect(page.locator('.fi-ta-reorder-records-trigger')).toHaveCount(0)
    await page.getByRole('checkbox').first().click()
    await expect(first).toBeDisabled()
    await first.dragTo(last)
    await expect(names(page)).toHaveText(keys)
    editing.resolve()
    await expect.poll(() => requests.length).toBe(2)
    await expect(first).toBeDisabled()
    await first.dragTo(last)
    await expect(names(page)).toHaveText(keys)
    refreshing.resolve()
    await expect(first).toBeEnabled()
    await first.dragTo(last)
    await expect(names(page)).toHaveText([keys[1], keys[2], keys[0]])
    await expect(page.getByRole('menu')).toHaveCount(0)
    await expect(page.getByRole('checkbox').last()).toBeChecked()
    await expect.poll(() => requests.length).toBe(4)
    expect(requests).toMatchObject([
        {
            method: 'updateTableColumnState',
            arguments: { reordering: true, key: keys[0] },
        },
        { method: 'getRecords', arguments: { reordering: true, page: 2 } },
        {
            method: 'reorderTable',
            arguments: {
                page: 2,
                reorderToken: 'after-edit',
                movedKey: keys[0],
                toIndex: 2,
            },
        },
        { method: 'getRecords', arguments: { reordering: true, page: 2 } },
    ])
    await checkAccessibility(page)
    await page.getByRole('button', { name: 'Done' }).click()
    await expect(handles(page)).toHaveCount(0)
})

test('failed moves roll back and require a fresh window before retrying', async (context) => {
    const page = await schemaPage(context, [table], () => ({
        result: table.props,
    }))
    let status
    await page.route('http://filament.test/', (route) =>
        route.request().postDataJSON().method === 'reorderTable'
            ? route.fulfill({ status, json: {} })
            : route.fallback(),
    )
    for (const [code, message] of [
        [409, 'The order has changed. Refresh and try again.'],
        [403, "These records can't be reordered."],
        [422, "These records can't be reordered."],
        [500, "Couldn't save the order."],
    ]) {
        status = code
        await handles(page).first().press('Space')
        await page.keyboard.press('ArrowDown')
        await page.keyboard.press('Enter')
        await expect(page.getByText(message)).toBeVisible()
        await expect(names(page)).toHaveText(keys)
        await expect(announcement(page)).toHaveText(
            `Moved ${keys[0]} back to position 1 of 3.`,
        )
        await expect(handles(page).first()).toBeDisabled()
        await page.getByRole('button', { name: 'Try again' }).click()
        await expect(handles(page).first()).toBeEnabled()
        await expect(page.getByText(message)).toHaveCount(0)
    }
})

test('a realtime replacement cancels a picked-up row even when the keys still match', async (context) => {
    const poll = Promise.withResolvers()
    const writes = []
    const refreshed = {
        ...table,
        props: {
            ...table.props,
            reorderToken: 'fresh',
            records: keys.map((key) => record(key, true)),
        },
    }
    const page = await schemaPage(
        context,
        [{ ...table, pollingInterval: 300 }],
        async (request) => {
            if (request.method === 'filament:refresh') {
                await poll.promise
                return { result: refreshed }
            }
            writes.push(request)
            return { result: null }
        },
    )
    await handles(page).first().press('Space')
    await page.keyboard.press('ArrowDown')
    await expect(names(page)).toHaveText([keys[1], keys[0], keys[2]])
    poll.resolve()
    await expect(page.getByRole('checkbox').first()).toBeChecked()
    await expect(page.locator('[data-moving]')).toHaveCount(0)
    await expect(names(page)).toHaveText(keys)
    await expect(announcement(page)).toHaveText(
        `Moved ${keys[0]} back to position 1 of 3.`,
    )
    expect(writes).toEqual([])
})
