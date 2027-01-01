import { test } from 'node:test'
import { expect } from 'playwright/test'

import {
    modalButton,
    repeater,
    surfaceContent,
    surfaceField,
} from './fixtures/repeater.mjs'
import {
    checkAccessibility,
    refreshResponse,
    schemaPage,
} from './schema-page.mjs'

function record(key, name, status) {
    return {
        key,
        cells: [
            { type: 'text-column', props: { state: name } },
            { type: 'status-column', props: { state: status } },
        ],
    }
}

const table = {
    type: 'table',
    key: 'projects',
    props: {
        columns: [
            { name: 'name', label: 'Name', sortable: true },
            { name: 'status', label: 'Status', sortable: false },
        ],
        records: [record('9007199254740993', 'Oak', 'open')],
        filters: [
            {
                type: 'select',
                props: {
                    label: 'Status',
                    name: 'status',
                    options: [
                        { value: 'open', label: 'Open' },
                        { value: 'closed', label: 'Closed' },
                    ],
                    placeholder: 'All',
                },
            },
            {
                type: 'text-input',
                props: { name: 'name', label: 'Project name', type: 'text' },
            },
        ],
        page: 1,
        perPage: 1,
        paginationPageOptions: [1, 5],
        sort: null,
        direction: 'asc',
        total: 3,
        hasRecordUrl: true,
    },
    schema: [
        {
            type: 'slot',
            key: 'settings.projects.emptyState',
            props: { slot: 'emptyState' },
            schema: [
                {
                    type: 'empty-state',
                    props: {
                        heading: 'No matching projects',
                        description: 'Try changing the filters.',
                        icon: 'tables::empty-state',
                        iconColor: 'gray',
                        contained: false,
                    },
                },
            ],
        },
    ],
}

test('a table header names the table and its modal refreshes the displayed page without applying filter drafts', async (context) => {
    const selection = { page: 2, perPage: 1, sort: 'name', direction: 'desc' }
    const props = {
        ...table.props,
        ...selection,
        heading: 'Open projects',
        headingLevel: 'h3',
        description: 'Ready for review.',
        appliedFilters: { status: 'open' },
    }
    const create = modalButton('projects.headerActions.create', {
        label: 'New project',
    })
    const schema = [
        ...table.schema,
        { type: 'slot', props: { slot: 'headerActions' }, schema: [create] },
    ]
    const calls = []
    const page = await schemaPage(
        context,
        [{ ...table, props, schema }],
        (request) => {
            calls.push(request)
            if (request.method === 'prepareSurface')
                return { result: surfaceContent({}, [surfaceField()]) }
            if (request.method === 'applySurface')
                return {
                    result: {
                        result: null,
                        submitted: {
                            state: request.arguments.request.state,
                            schema: [surfaceField()],
                        },
                        completion: { close: true },
                    },
                }
            return {
                result: { ...props, records: [record('42', 'Pine', 'open')] },
            }
        },
    )
    await expect(
        page.getByRole('heading', { level: 3, name: 'Open projects' }),
    ).toBeVisible()
    await expect(
        page.getByRole('table', { name: 'Open projects' }),
    ).toHaveAccessibleDescription('Ready for review.')
    await expect(
        page.getByRole('navigation', { name: 'Pagination for Open projects' }),
    ).toBeVisible()
    const filters = page.getByRole('button', { name: 'Filters 1', exact: true })
    await filters.click()
    await expect(
        page.getByRole('heading', { name: 'Filters', level: 4 }),
    ).toBeVisible()
    await page.getByLabel('Project name').fill('Unfinished')
    await page.keyboard.press('Escape')
    await page.getByRole('button', { name: 'New project' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByLabel('Member name').fill('Pine')
    await dialog.getByRole('button', { name: 'Apply' }).click()
    await expect(page.getByRole('cell', { name: 'Pine' })).toBeVisible()
    const displayed = { ...selection, filters: props.appliedFilters }
    for (const request of calls.slice(0, 2)) {
        expect(request.table).toEqual({ component: 'projects', ...displayed })
    }
    expect(calls.map(({ method }) => method)).toEqual([
        'prepareSurface',
        'applySurface',
        'getRecords',
    ])
    expect(calls[2].arguments).toEqual(displayed)
    await filters.click()
    await expect(page.getByLabel('Project name')).toHaveValue('Unfinished')
})

test('saving a page action outside the table refreshes the displayed page', async (context) => {
    const selection = { page: 2, perPage: 1, sort: 'name', direction: 'desc' }
    const props = { ...table.props, ...selection }
    const calls = []
    const page = await schemaPage(
        context,
        [
            modalButton('headerActions.create', { label: 'New project' }),
            { ...table, props },
        ],
        (request) => {
            calls.push(request)
            if (request.method === 'prepareSurface')
                return { result: surfaceContent({}, [surfaceField()]) }
            if (request.method === 'applySurface')
                return {
                    result: {
                        result: null,
                        submitted: {
                            state: request.arguments.request.state,
                            schema: [surfaceField()],
                        },
                        completion: { close: true },
                    },
                }
            return {
                result: { ...props, records: [record('42', 'Pine', 'open')] },
            }
        },
    )
    await page.getByRole('button', { name: 'New project' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByLabel('Member name').fill('Pine')
    await dialog.getByRole('button', { name: 'Apply' }).click()
    await expect(page.getByRole('cell', { name: 'Pine' })).toBeVisible()
    expect(calls.map(({ method }) => method)).toEqual([
        'prepareSurface',
        'applySurface',
        'getRecords',
    ])
    expect(calls[1].table).toBeUndefined()
    expect(calls[2].arguments).toEqual({ ...selection, filters: {} })
})

test('a write from inside a row dialog refreshes the table', async (context) => {
    const view = modalButton('projects.recordActions-3432.view', {
        label: 'View',
    })
    const calls = []
    const page = await schemaPage(
        context,
        [
            {
                ...table,
                props: {
                    ...table.props,
                    hasRecordUrl: false,
                    records: [
                        {
                            ...record('42', 'Oak', 'open'),
                            recordActions: [view],
                        },
                    ],
                },
            },
        ],
        (request) => {
            calls.push(request)
            if (request.method === 'prepareSurface')
                return {
                    result: surfaceContent({}, [
                        {
                            type: 'button',
                            key: 'projects.recordActions-3432.view.rename',
                            props: {
                                label: 'Rename',
                                action: { method: 'rename', writing: true },
                            },
                        },
                    ]),
                }
            if (request.method === 'surface')
                return { result: { result: null } }
            return {
                result: {
                    ...table.props,
                    records: [record('42', 'Pine', 'open')],
                },
            }
        },
    )
    await page.getByRole('button', { name: 'View for Oak (42)' }).click()
    await page
        .getByRole('dialog')
        .getByRole('button', { name: 'Rename' })
        .click()
    await expect(page.getByRole('cell', { name: 'Pine' })).toBeAttached()
    expect(calls.map(({ method }) => method)).toEqual([
        'prepareSurface',
        'surface',
        'getRecords',
    ])
    expect(calls[1].table).toMatchObject({ component: 'projects', key: '42' })
})

for (const found of [true, false]) {
    test(`a record dialog link ${found ? 'opens the dialog for a record on another page' : 'reports a record that is no longer available'}`, async (context) => {
        const edit = modalButton('projects.recordActions-3432.edit')
        edit.props.openFromUrl = true
        const calls = []
        const respond = (request) => {
            calls.push(request)
            if (request.method === 'getRecord')
                return {
                    result: {
                        record: found
                            ? {
                                  ...record('42', 'Pine', 'open'),
                                  recordActions: [edit],
                              }
                            : null,
                    },
                }
            if (request.method === 'prepareSurface')
                return { result: surfaceContent({}, [surfaceField()]) }
            return { result: table.props }
        }
        const page = await schemaPage(
            context,
            [
                {
                    ...table,
                    props: {
                        ...table.props,
                        recordActionsPosition: 'after_columns',
                    },
                },
            ],
            respond,
            async (page) => {
                await page.addInitScript(() =>
                    history.replaceState(
                        null,
                        '',
                        '/?tableAction=edit&tableActionRecord=42',
                    ),
                )
                await page.route(
                    /^http:\/\/filament\.test\/\?/,
                    async (route) =>
                        route.request().method() === 'POST'
                            ? route.fulfill({
                                  json: respond(route.request().postDataJSON()),
                              })
                            : route.fallback(),
                )
            },
        )
        const displayed = { page: 1, perPage: 1, sort: null, direction: 'asc' }
        if (!found) {
            await expect(
                page.getByText('This record is no longer available.'),
            ).toBeVisible()
            expect(calls.map(({ method }) => method)).toEqual(['getRecord'])
            return
        }
        await expect(page.getByRole('dialog')).toBeVisible()
        await expect
            .poll(() => calls.map(({ method }) => method))
            .toEqual(['getRecord', 'prepareSurface'])
        // `linked` asks the server to find the record on any page.
        expect(calls[0].arguments).toMatchObject({
            ...displayed,
            key: '42',
            linked: true,
        })
        expect(calls[1]).toMatchObject({
            component: 'projects.recordActions-3432.edit',
            table: {
                component: 'projects',
                key: '42',
                ...displayed,
                linked: true,
            },
        })
        // The row on this page stays as it was.
        await expect(page.getByRole('cell', { name: 'Oak' })).toBeAttached()
        await expect(page.getByRole('cell', { name: 'Pine' })).toHaveCount(0)
    })
}

test('table schemas place controls around the records and omit unavailable rows', async (context) => {
    const toolbar = (...schema) => ({
        type: 'table-toolbar',
        props: {
            from: 'default',
            alignment: 'between',
            verticalAlignment: 'center',
        },
        schema,
    })
    const props = {
        ...table.props,
        heading: 'Review queue',
        groups,
        grouping: '',
    }
    const schema = [
        ...table.schema,
        {
            type: 'slot',
            props: { slot: 'header' },
            schema: [
                toolbar({ type: 'table-heading', props: {} }),
                { type: 'table-toolbar', props: toolbar().props },
                toolbar({ type: 'table-column-manager', props: {} }),
                toolbar({
                    type: 'table-filters',
                    props: { layout: 'dropdown' },
                }),
            ],
        },
        {
            type: 'slot',
            props: { slot: 'footer' },
            schema: [
                toolbar(
                    { type: 'table-grouping', props: {} },
                    {
                        type: 'button',
                        key: 'projects.footer.refresh',
                        props: {
                            label: 'Refresh',
                            action: { method: 'action', writing: true },
                        },
                    },
                    { type: 'table-pagination', props: {} },
                ),
            ],
        },
    ]
    const calls = []
    const page = await schemaPage(
        context,
        [{ ...table, props, schema, columnSpan: { default: 'full' } }],
        (request) => {
            calls.push(request)
            if (request.method === 'getRecords' && calls.length === 1) {
                const { grouping, groupingDirection } = request.arguments
                return { result: { ...props, grouping, groupingDirection } }
            }
            return {
                result:
                    request.method === 'action'
                        ? null
                        : {
                              ...props,
                              records: [record('2', 'Pine', 'open')],
                              layoutSlots: [
                                  {
                                      type: 'slot',
                                      props: { slot: 'header' },
                                      schema: [
                                          {
                                              type: 'text',
                                              props: {
                                                  content: '1 project left',
                                              },
                                          },
                                      ],
                                  },
                                  { type: 'slot', props: { slot: 'footer' } },
                              ],
                          },
            }
        },
    )
    await expect(
        page.getByRole('table', { name: 'Review queue' }),
    ).toBeVisible()
    await expect(
        page.locator('.fi-ta-header-ctn .fi-ta-header-toolbar'),
    ).toHaveCount(2)
    await expect(
        page.getByRole('button', { name: 'Filters', exact: true }),
    ).toHaveCount(1)
    await expect(page.locator('.fi-ta-footer .fi-pagination')).toBeVisible()
    await expect(page.locator('.fi-pagination')).toHaveCount(1)
    await expect(page.locator('.fi-ta-grouping-settings')).toHaveCount(1)
    const groupBy = page
        .locator('.fi-ta-footer')
        .getByRole('combobox', { name: 'Group by' })
    await groupBy.click()
    await page.getByRole('option', { name: 'Owner' }).click()
    await expect(groupBy).toHaveText('Owner')
    await page.getByRole('button', { name: 'Refresh' }).click()
    await expect(page.getByRole('cell', { name: 'Pine' })).toBeVisible()
    await expect(page.getByText('1 project left')).toBeVisible()
    await expect(page.getByRole('button', { name: 'Refresh' })).toHaveCount(0)
    await expect(page.locator('.fi-ta-footer')).toHaveCount(0)
    await expect(page.locator('.fi-ta-grouping-settings')).toHaveCount(0)
    expect(calls[1].table).toMatchObject({
        component: 'projects',
        grouping: 'owner.name',
    })
    expect(calls[2].arguments.grouping).toBe('owner.name')
    expect(calls.map(({ method }) => method)).toEqual([
        'getRecords',
        'action',
        'getRecords',
    ])
})

test('clearing search without a search field can remove a duplicate action without disabling the original', async (context) => {
    const editor = modalButton('projects.headerActions.edit')
    editor.surfaces.modal.content = surfaceContent({ name: 'Ada' }, [
        surfaceField(),
    ])
    const slots = [
        { type: 'slot', props: { slot: 'headerActions' }, schema: [editor] },
        {
            type: 'slot',
            props: { slot: 'header' },
            schema: [
                { type: 'table-header-actions', props: {} },
                { type: 'table-filter-indicators', props: {} },
            ],
        },
    ]
    const footer = {
        type: 'slot',
        props: { slot: 'footer' },
        schema: [{ type: 'table-header-actions', props: {} }],
    }
    const props = { ...table.props, searchable: true, filters: [] }
    const page = await schemaPage(
        context,
        [
            {
                ...table,
                props: { ...props, search: 'Oak' },
                schema: [...slots, footer],
            },
        ],
        ({ arguments: selection }) => ({
            result: { ...props, search: selection.search, layoutSlots: slots },
        }),
    )
    const edit = page.getByRole('button', { name: 'Edit' })
    await expect(edit).toHaveCount(2)
    const remove = page.getByRole('button', { name: 'Remove search: Oak' })
    await remove.click()
    await expect(remove).toHaveCount(0)
    await expect(edit).toHaveCount(1)
    await page.evaluate(() => window.openAction('projects.headerActions.edit'))
    await expect(
        page.getByRole('dialog').getByLabel('Member name'),
    ).toHaveValue('Ada')
})

for (const custom of [false, true])
    test(`a hidden table trigger can open its modal without showing an empty ${custom ? 'custom' : 'default'} header`, async (context) => {
        const editor = modalButton('projects.headerActions.tools.edit')
        editor.props.hiddenTrigger = true
        editor.surfaces.modal.content = surfaceContent({ name: 'Ada' }, [
            surfaceField(),
        ])
        const page = await schemaPage(context, [
            {
                ...table,
                props: { ...table.props, filters: [] },
                schema: [
                    {
                        type: 'slot',
                        props: { slot: 'headerActions' },
                        schema: [
                            {
                                type: 'action-group',
                                props: { label: 'Tools' },
                                schema: [editor],
                            },
                        ],
                    },
                    ...(custom
                        ? [
                              {
                                  type: 'slot',
                                  props: { slot: 'header' },
                                  schema: [
                                      {
                                          type: 'table-toolbar',
                                          props: {},
                                          schema: [
                                              {
                                                  type: 'table-header-actions',
                                                  props: {},
                                              },
                                          ],
                                      },
                                  ],
                              },
                          ]
                        : []),
                ],
            },
        ])
        await expect(page.getByRole('table')).toBeVisible()
        await expect(page.locator('.fi-ta-header-ctn')).toHaveCount(0)
        await page.evaluate(() =>
            window.openAction('projects.headerActions.tools.edit'),
        )
        await expect(
            page.getByRole('dialog').getByLabel('Member name'),
        ).toHaveValue('Ada')
    })

test('a grouped row action refreshes the displayed selection without applying a filter draft', async (context) => {
    const key = 'projects.recordActions-303037.more.archive'
    const row = {
        ...record('007', 'Elm', 'open'),
        recordAction: key,
        recordActions: [
            {
                type: 'action-group',
                props: { label: 'More' },
                schema: [
                    {
                        type: 'button',
                        key,
                        props: {
                            label: 'Archive',
                            action: { method: 'action', writing: true },
                        },
                    },
                ],
            },
        ],
    }
    const selection = {
        tab: 'active',
        filters: { status: 'open' },
        search: 'Elm',
        columnSearches: { status: 'op' },
        sort: 'name',
        direction: 'desc',
        page: 2,
        perPage: 1,
    }
    const { tab, ...settings } = selection
    const props = {
        ...table.props,
        ...settings,
        searchable: true,
        columns: [
            table.props.columns[0],
            { ...table.props.columns[1], individuallySearchable: true },
        ],
        activeTab: tab,
        tabs: [
            { key: 'all', label: 'All' },
            { key: 'active', label: 'Active', hasBadge: true },
        ],
        filters: table.props.filters,
        appliedFilters: selection.filters,
        hasRecordUrl: false,
        recordActionsPosition: 'before_columns',
        recordSelection: {
            token: 'other-page',
            count: 1,
            all: false,
            excluded: 0,
        },
        records: [row],
    }
    const schema = [
        {
            type: 'slot',
            props: { slot: 'toolbarActions' },
            schema: [
                {
                    type: 'button',
                    key: 'projects.toolbarActions.close',
                    props: {
                        label: 'Close selected',
                        bulk: true,
                        action: { method: 'action', writing: true },
                    },
                },
            ],
        },
    ]
    const calls = []
    const page = await schemaPage(
        context,
        [{ ...table, props, schema }],
        (request) => {
            if (request.method === 'getTabBadges')
                return { result: { active: calls.length ? '2' : '3' } }
            calls.push(request)
            if (request.method === 'action')
                return {
                    result: null,
                    outcome: 'partialSuccess',
                    message: 'Archived without email.',
                }
            return {
                result: { ...props, records: [record('42', 'Maple', 'open')] },
            }
        },
    )
    await expect(page.getByRole('columnheader').nth(1)).toHaveAccessibleName(
        'Actions',
    )
    await expect(
        page.getByRole('checkbox', { name: 'Select record 007' }),
    ).not.toBeChecked()
    const active = page.getByRole('button', { name: /^Active/ })
    await expect(active).toContainText('3')
    const group = page.getByRole('button', { name: 'More for Elm (007)' })
    await group.press('Enter')
    await expect(
        page.getByRole('menuitem', { name: 'Archive for Elm (007)' }),
    ).toBeVisible()
    await page.keyboard.press('Escape')
    const filters = page.getByRole('button', { name: 'Filters 1', exact: true })
    await filters.click()
    const name = page.getByLabel('Project name')
    await name.fill('Unfinished')
    await page.keyboard.press('Escape')
    await page
        .getByRole('button', { name: 'Archive: Elm (007)' })
        .press('Enter')
    await expect(page.getByText('Maple')).toBeVisible()
    await expect(
        page.getByText('Archived without email.').first(),
    ).toBeVisible()
    expect(calls).toMatchObject([
        {
            component: key,
            method: 'action',
            table: { ...selection, component: 'projects', key: '007' },
        },
        {
            component: 'projects',
            method: 'getRecords',
            arguments: { ...selection, selection: 'other-page' },
        },
    ])
    expect(calls[0].table).not.toHaveProperty('selection')
    await expect(active).toContainText('2')
    await expect(page.locator('.fi-ta-selection-indicator')).toContainText(
        '1 record selected',
    )
    await expect(
        page.getByRole('columnheader', { name: 'Actions' }),
    ).toHaveCount(0)
    await filters.click()
    await expect(name).toHaveValue('Unfinished')
})

test('a live filter supersedes a row action refresh without widening the selection', async (context) => {
    const props = {
        ...table.props,
        hasRecordUrl: false,
        deferredFilters: false,
        filtersLayout: 'above_content',
        columnManager: {
            columns: [
                {
                    name: 'name',
                    label: 'Name',
                    toggleable: false,
                    visible: true,
                },
                {
                    name: 'team',
                    label: 'Team',
                    toggleable: true,
                    visible: false,
                },
                {
                    name: 'status',
                    label: 'Status',
                    toggleable: true,
                    visible: true,
                },
            ],
            deferred: true,
            reorderable: true,
            reordered: true,
            persists: false,
        },
        recordSelection: {
            token: 'oak-only',
            count: 1,
            all: true,
            excluded: 0,
        },
        appliedFilters: { name: 'Oak' },
        records: [
            {
                ...record('7', 'Oak', 'open'),
                recordActions: [
                    {
                        type: 'button',
                        key: 'projects.recordActions-37.archive',
                        props: {
                            label: 'Archive',
                            action: { method: 'action', writing: true },
                        },
                    },
                ],
            },
        ],
    }
    const refresh = Promise.withResolvers()
    const reads = []
    const page = await schemaPage(context, [{ ...table, props }], (request) => {
        if (request.method === 'action') return { result: null }
        reads.push(request.arguments)
        return {
            result: {
                ...props,
                appliedFilters: request.arguments.filters,
                recordSelection: undefined,
                records: [record('8', 'Elm', 'open')],
            },
        }
    })
    await page.route('http://filament.test/', (route) => {
        const request = route.request().postDataJSON()
        if (request.method !== 'getRecords' || reads.length)
            return route.fallback()
        reads.push(request.arguments)
        refresh.resolve(route)
    })
    await page.getByRole('button', { name: /Archive/ }).click()
    const route = await refresh.promise
    await page.getByRole('textbox', { name: 'Project name' }).fill('Elm')
    await expect(page.getByRole('cell', { name: 'Elm' })).toBeVisible()
    await route.fulfill({ json: { result: props } })
    await expect(page.getByRole('cell', { name: 'Oak' })).toHaveCount(0)
    await page.getByRole('button', { name: 'Name', exact: true }).click()
    await expect.poll(() => reads.length).toBe(3)
    for (const read of reads) {
        expect(read).not.toHaveProperty('columnManager')
        expect(read.columnState).toEqual({
            reordered: true,
            columns: [
                { name: 'name', visible: null },
                { name: 'team', visible: false },
                { name: 'status', visible: true },
            ],
        })
    }
    expect(reads[0]).toMatchObject({
        filters: { name: 'Oak' },
        selection: 'oak-only',
    })
    expect(reads[1]).toMatchObject({
        filters: { name: 'Elm' },
        selection: 'oak-only',
    })
    expect(reads[2].filters).toEqual({ name: 'Elm' })
    expect(reads[2]).not.toHaveProperty('selection')
})

test('row activation follows the available action in forms and read-only embeds', async (context) => {
    const key = 'projects.recordActions-37.edit'
    const projects = {
        ...table,
        props: {
            ...table.props,
            hasRecordUrl: false,
            records: [
                {
                    ...record('7', 'Oak', 'open'),
                    recordAction: key,
                    recordActions: [
                        {
                            type: 'button',
                            key,
                            hiddenWhen: {
                                eq: [{ state: 'name' }, { value: 'hide' }],
                            },
                            expressions: {
                                disabled: {
                                    eq: [{ state: 'name' }, { value: 'lock' }],
                                },
                            },
                            props: {
                                label: 'Edit',
                                hiddenTrigger: true,
                                action: { method: 'action', writing: true },
                            },
                        },
                    ],
                },
            ],
        },
    }
    const page = await schemaPage(context, [
        {
            type: 'embedded',
            key: 'preview',
            props: { nodes: [projects], url: '/_schemas/resources/projects' },
        },
        {
            type: 'form',
            key: 'settings',
            props: { state: { name: 'lock' }, submitActionLabel: null },
            schema: [
                {
                    type: 'text-input',
                    props: { name: 'name', label: 'Team name', type: 'text' },
                },
                projects,
            ],
        },
    ])
    const open = page.getByRole('button', { name: 'Edit: Oak (7)' })
    await expect(page.getByRole('table')).toHaveCount(2)
    await expect(open).toHaveCount(0)
    const name = page.getByLabel('Team name')
    await name.fill('show')
    await expect(open).toHaveCount(1)
    await name.fill('hide')
    await expect(open).toHaveCount(0)
    await name.fill('show')
    await expect(open).toBeEnabled()
})

test('a confirmed row action receipt refreshes the table without repeating the write', async (context) => {
    const key = 'projects.recordActions-37.archive'
    const writing = Promise.withResolvers()
    const row = {
        ...record('7', 'Oak', 'open'),
        recordActions: [
            {
                type: 'button',
                key,
                props: {
                    label: 'Archive',
                    retryable: true,
                    action: { method: 'action', writing: true },
                },
            },
        ],
    }
    const calls = []
    const page = await schemaPage(
        context,
        [
            {
                ...table,
                props: {
                    ...table.props,
                    stackedOnMobile: true,
                    records: [row],
                },
            },
        ],
        (request) => {
            calls.push(request.method)
            if (request.method === 'action') return writing.promise
            if (request.method === 'actionResult')
                return {
                    result: {
                        id: request.arguments.requestId,
                        outcome: 'success',
                    },
                }
            return {
                result: {
                    ...table.props,
                    records: [record('9', 'Maple', 'open')],
                },
            }
        },
    )
    await page.getByRole('button', { name: 'Archive for Oak (7)' }).click()
    await expect.poll(() => calls).toEqual(['action'])
    await page.setViewportSize({ width: 390, height: 800 })
    await expect(page.getByRole('listitem').getByText('Oak')).toBeVisible()
    writing.resolve({ result: null, outcome: 'unknown' })
    await expect(page.getByText('Maple')).toBeVisible()
    expect(calls).toEqual(['action', 'actionResult', 'getRecords'])
})

test('a failed sort during search still refreshes a completed row action', async (context) => {
    const row = {
        ...record('7', 'Oak', 'open'),
        recordActions: [
            {
                type: 'button',
                key: 'overview.projects.recordActions-37.archive',
                props: {
                    label: 'Archive',
                    action: { method: 'action', writing: true },
                },
            },
        ],
    }
    const props = {
        ...table.props,
        searchable: true,
        search: 'a',
        records: [row],
    }
    const section = {
        type: 'section',
        key: 'overview',
        props: { heading: 'Overview' },
        schema: [{ ...table, key: 'overview.projects', props }],
    }
    const poll = Promise.withResolvers()
    const archive = Promise.withResolvers()
    const search = Promise.withResolvers()
    let searching = false
    const page = await schemaPage(
        context,
        [{ ...section, pollingInterval: 300 }],
        async (request) => {
            if (request.method === 'filament:refresh') {
                await poll.promise
                return { result: section }
            }
            if (request.method === 'action') {
                await archive.promise
                return {
                    result: null,
                    outcome: 'partialSuccess',
                    message: 'Archived without email.',
                }
            }
            if (request.arguments.sort) return { result: null }
            if (request.arguments.search === 'Oak') {
                if (searching) archive.resolve()
                else poll.resolve()
                searching = true
                await search.promise
                return { result: { ...props, search: 'Oak' } }
            }
            return {
                result: {
                    ...props,
                    search: request.arguments.search,
                    records: [record('9', 'Maple', 'open')],
                },
            }
        },
    )
    await page.getByRole('button', { name: 'Archive for Oak (7)' }).click()
    const input = page.getByRole('searchbox')
    await input.fill('Oak')
    await input.press('Enter')
    await expect(
        page.getByText('Archived without email.').first(),
    ).toBeVisible()
    await page.getByRole('button', { name: 'Name', exact: true }).click()
    await expect(
        page.getByText('Could not load records. Try again.').first(),
    ).toBeVisible()
    search.resolve()
    await expect(page.getByText('Maple')).toBeVisible()
    await expect(page.getByText('Search: a', { exact: true })).toBeVisible()
})

test('a row action sends pending form edits and applies the returned sibling field and table together', async (context) => {
    const key = 'settings.projects.recordActions-37.select'
    const schema = [
        {
            type: 'text-input',
            key: 'settings.name',
            props: { name: 'name', label: 'Team name', type: 'text' },
        },
        {
            ...table,
            key: 'settings.projects',
            props: {
                ...table.props,
                activeTab: 'available',
                tabs: [
                    { key: 'available', label: 'Available', hasBadge: true },
                ],
                hasRecordUrl: false,
                records: [
                    {
                        ...record('7', 'Oak', 'open'),
                        recordActions: [
                            {
                                type: 'button',
                                key,
                                props: {
                                    label: 'Select',
                                    action: { method: 'action', writing: true },
                                },
                            },
                        ],
                    },
                ],
            },
        },
    ]
    const calls = []
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                props: {
                    state: { name: 'Team' },
                    editBaseline: 'original',
                    submitActionLabel: null,
                },
                schema,
            },
        ],
        (request) => {
            if (request.method === 'getTabBadges')
                return { result: { available: calls.length ? '1' : '2' } }
            calls.push(request)
            const updated = structuredClone(schema)
            updated[1].props.records = [record('8', 'Elm', 'open')]
            return { result: null, state: { name: 'Chosen' }, schema: updated }
        },
    )
    const available = page.getByRole('button', { name: /^Available/ })
    await expect(available).toContainText('2')
    const name = page.getByLabel('Team name')
    await name.fill('Draft')
    await page.getByRole('button', { name: 'Select for Oak (7)' }).click()
    await expect(name).toHaveValue('Chosen')
    await expect(page.getByText('Elm')).toBeVisible()
    await expect(available).toContainText('1')
    expect(calls).toMatchObject([
        {
            form: 'settings',
            component: key,
            method: 'action',
            table: {
                component: 'settings.projects',
                key: '7',
                tab: 'available',
            },
            state: { name: 'Draft' },
            updated: ['name'],
            old: { name: 'Team' },
            editBaseline: 'original',
        },
    ])
})

test('only the focused row handles a shared shortcut and reports lost access without reloading', async (context) => {
    const records = ['p1', 'p2'].map((key) => ({
        ...record(key, 'Oak', 'open'),
        recordAction: `projects.${key}.close`,
        recordActions: [
            {
                type: 'button',
                key: `projects.${key}.close`,
                props: {
                    label: 'Close',
                    keyBindings: ['ctrl+shift+p'],
                    action: { method: 'action', writing: true },
                },
            },
        ],
    }))
    const page = await schemaPage(
        context,
        [{ ...table, props: { ...table.props, records, hasRecordUrl: false } }],
        undefined,
        (page) =>
            page.addInitScript(() => {
                window.exampleLocalization = {
                    locale: 'ar',
                    direction: 'rtl',
                    translations: {
                        'filament-tables::table.record_actions.label':
                            'الإجراءات',
                        'filament-tables::table.record_actions.for_title':
                            'للسجل :title (:key)',
                        'filament-tables::table.record_actions.unavailable':
                            'السجل غير متاح',
                    },
                }
            }),
    )
    const calls = []
    await page.route('http://filament.test/', (route) => {
        calls.push(route.request().postDataJSON())
        return route.fulfill({ status: 404, json: {} })
    })
    await checkAccessibility(page)
    await expect(
        page.getByRole('columnheader', { name: 'الإجراءات' }),
    ).toHaveCount(1)
    await expect(
        page.getByRole('button', { name: 'Close للسجل Oak (p2)' }),
    ).toBeVisible()
    await page.getByRole('button', { name: 'Close: Oak (p2)' }).focus()
    await page.keyboard.press('Control+Shift+p')
    await expect(page.getByText('السجل غير متاح').first()).toBeVisible()
    expect(calls.map(({ component }) => component)).toEqual([
        'projects.p2.close',
    ])
})

const approved = { name: 'approved', label: 'Approved', sortable: false }
const reportColumns = [table.props.columns[0], approved]

function report(key, name, state = false, disabled = false) {
    return {
        key,
        cells: [
            { type: 'text-column', props: { state: name } },
            { type: 'checkbox-column', props: { state, disabled } },
        ],
    }
}

test('editing a grouping value moves the record under its new heading', async (context) => {
    const row = (key, approved) => ({
        ...report(key, key, approved),
        group: {
            id: 'approved',
            key: approved ? '1' : '0',
            title: approved ? 'Yes' : 'No',
        },
    })
    const props = {
        ...table.props,
        columns: reportColumns,
        groups: [{ id: 'approved', label: 'Approved' }],
        grouping: 'approved',
        groupingDirection: 'asc',
        records: [row('Travel', false), row('Food', false), row('Rent', true)],
        total: 3,
    }
    const page = await schemaPage(context, [{ ...table, props }], (request) => {
        const updated = row('Travel', true)
        return {
            result:
                request.method === 'updateTableColumnState'
                    ? { columns: ['name', 'approved'], record: updated }
                    : {
                          ...props,
                          records: [
                              props.records[1],
                              updated,
                              props.records[2],
                          ],
                      },
        }
    })
    await page.getByRole('checkbox', { name: /Travel/ }).click()
    const sections = page.locator('tbody.fi-ta-records')
    await expect(sections.nth(1)).toContainText('Travel')
    await expect(sections.nth(1)).toContainText('Rent')
    await expect(sections).toHaveCount(2)
})

test('a responsive row keeps the link, sort, selection, action and editable details independent', async (context) => {
    const row = {
        ...report('r7', 'Travel'),
        group: { id: 'owner', key: null, title: 'Unassigned' },
        layout: [
            {
                type: 'split',
                from: 'md',
                hiddenFrom: 'xl',
                children: [
                    {
                        type: 'stack',
                        collapsed: true,
                        children: [{ name: 'name' }],
                    },
                ],
            },
            {
                type: 'panel',
                collapsed: true,
                children: [
                    {
                        type: 'grid',
                        columns: { md: 2 },
                        hiddenFrom: 'xl',
                        children: [{ name: 'approved' }],
                    },
                ],
            },
        ],
        recordActions: [
            {
                type: 'button',
                key: 'review',
                props: { label: 'Review', url: '#review' },
            },
        ],
    }
    const props = {
        ...table.props,
        hasColumnsLayout: true,
        grouping: 'owner',
        collapsible: true,
        columns: reportColumns,
        records: [row],
        filters: [],
        recordActionsPosition: 'after_content',
    }
    const schema = [
        {
            type: 'slot',
            props: { slot: 'toolbarActions' },
            schema: [
                {
                    type: 'button',
                    key: 'archive',
                    props: {
                        label: 'Archive',
                        bulk: true,
                        action: { method: 'action', writing: true },
                    },
                },
            ],
        },
    ]
    const calls = []
    const page = await schemaPage(
        context,
        [{ ...table, props, schema }],
        ({ method, arguments: args }) => {
            calls.push(method)
            if (method === 'openRecord') return { result: '#travel' }
            if (method === 'updateTableColumnState')
                return {
                    result: {
                        columns: ['name', 'approved'],
                        record: {
                            ...row,
                            cells: report('r7', 'Travel', args.input).cells,
                        },
                    },
                }
            return {
                result: {
                    ...props,
                    sort: args.sort,
                    direction: args.direction,
                    ...(args.select && {
                        records: [{ ...row, selected: true }],
                        recordSelection: {
                            count: 1,
                            token: 'selected',
                            all: false,
                            excluded: 0,
                        },
                    }),
                },
            }
        },
        (page) =>
            page.addInitScript(() => {
                window.exampleLocalization = {
                    locale: 'ar',
                    direction: 'rtl',
                    translations: {
                        'filament-tables::table.actions.toggle_record_content.label':
                            'تفاصيل السجل :key',
                        'filament-tables::table.bulk_actions.record':
                            'السجل :key',
                    },
                }
            }),
    )
    const toggle = page.getByRole('button', { name: 'تفاصيل السجل r7' })
    await expect(toggle).toHaveCount(0)
    await expect(page.getByText('السجل r7', { exact: true })).toBeVisible()
    await page.setViewportSize({ width: 390, height: 844 })
    await expect(toggle).toHaveAttribute('aria-expanded', 'false')
    await page.getByRole('combobox', { name: 'Sort by' }).click()
    await page.getByRole('option', { name: 'Name' }).click()
    await expect(
        page.getByRole('combobox', { name: 'Sort direction' }),
    ).toHaveText('Ascending')
    await toggle.press('Space')
    const edit = page.getByRole('checkbox', {
        name: 'Approved for Travel (r7)',
    })
    await edit.click()
    await expect(edit).toBeChecked()
    const group = page.getByRole('button', { name: 'Unassigned' })
    await group.click()
    await expect(edit).toBeHidden()
    await expect(toggle).toBeHidden()
    await group.click()
    await expect(edit).toBeVisible()
    await expect(toggle).toHaveAttribute('aria-expanded', 'true')
    await toggle.click()
    await expect(edit).toBeHidden()
    await page.getByRole('checkbox', { name: 'Select current page' }).click()
    await expect(
        page.getByRole('checkbox', { name: 'Select record r7' }),
    ).toBeChecked()
    await page.getByRole('link', { name: /Review/ }).click()
    await expect(page).toHaveURL(/#review$/)
    await page
        .getByRole('button', { name: 'Open record: Travel (r7)' })
        .press('Enter')
    await expect(page).toHaveURL(/#travel$/)
    expect(calls).toEqual([
        'getRecords',
        'updateTableColumnState',
        'getRecords',
        'openRecord',
    ])
    await checkAccessibility(page)
})

test('stacking on mobile keeps headings paired with the right cells and restores the table at sm', async (context) => {
    const props = {
        ...table.props,
        stackedOnMobile: true,
        columns: [
            { ...table.props.columns[0], visibleFrom: 'md' },
            { ...table.props.columns[1], hiddenFrom: 'lg' },
        ],
    }
    const page = await schemaPage(context, [
        {
            ...table,
            props,
            schema: [
                {
                    type: 'slot',
                    props: { slot: 'footer' },
                    schema: [{ type: 'table-sorting', props: {} }],
                },
            ],
        },
    ])
    await expect(page.getByRole('columnheader')).toHaveCount(1)
    await expect(page.getByRole('columnheader')).toHaveText('Name')
    await page.setViewportSize({ width: 640, height: 800 })
    await expect(page.getByRole('columnheader')).toHaveText('Status')
    await expect(
        page.getByRole('button', { name: 'Open record: Open' }),
    ).toBeVisible()
    await page.setViewportSize({ width: 390, height: 800 })
    await expect(page.getByRole('table')).toHaveCount(0)
    await expect(
        page.getByRole('listitem').getByText('Status', { exact: true }),
    ).toBeVisible()
    await expect(
        page.getByRole('button', { name: 'Open record: Open' }),
    ).toBeVisible()
    await expect(page.getByRole('combobox', { name: 'Sort by' })).toHaveCount(1)
    await expect(
        page
            .locator('.fi-ta-footer')
            .getByRole('combobox', { name: 'Sort by' }),
    ).toBeVisible()
    await page.setViewportSize({ width: 768, height: 800 })
    await expect(page.getByRole('columnheader')).toHaveText(['Name', 'Status'])
    await expect(page.getByRole('combobox', { name: 'Sort by' })).toHaveCount(0)
})

test('a split stacks below its breakpoint and a grid respects the requested spans', async (context) => {
    const names = ['name', 'status', 'email', 'phone']
    const props = {
        ...table.props,
        hasColumnsLayout: true,
        columns: names.map((name) => ({ name, label: name, sortable: false })),
        records: [
            {
                key: '7',
                cells: ['Oak', 'Open', 'admin@example.com', '555'].map(
                    (state) => ({ type: 'text-column', props: { state } }),
                ),
                layout: [
                    {
                        type: 'split',
                        from: 'md',
                        children: [
                            { name: 'name' },
                            { name: 'status', grow: false },
                        ],
                    },
                    {
                        type: 'grid',
                        columns: { md: 3 },
                        children: [
                            { name: 'email', columnSpan: { md: 2 } },
                            { name: 'phone' },
                        ],
                    },
                ],
            },
        ],
    }
    const page = await schemaPage(context, [{ ...table, props }])
    const boxes = () =>
        Promise.all(
            ['Oak', 'Open', 'admin@example.com', '555'].map((text) =>
                page
                    .getByRole('listitem')
                    .locator('div.fi-ta-col', { hasText: text })
                    .boundingBox(),
            ),
        )
    await page.setViewportSize({ width: 767, height: 800 })
    const narrow = await boxes()
    expect(narrow[1].y).toBeGreaterThan(narrow[0].y)
    expect(narrow[3].y).toBeGreaterThan(narrow[2].y)
    await page.setViewportSize({ width: 768, height: 800 })
    const [name, status, email, phone] = await boxes()
    expect(status.x).toBeGreaterThan(name.x + name.width)
    expect(name.width).toBeGreaterThan(status.width)
    expect(phone.x).toBeGreaterThan(email.x + email.width)
    expect(email.width).toBeGreaterThan(phone.width * 2)
})

test('a row action keeps its draft when the table stacks and remains reachable without visible columns', async (context) => {
    const key = 'projects.recordActions-37.edit'
    const edit = modalButton(key)
    edit.props.hiddenTrigger = true
    const props = {
        ...table.props,
        stackedOnMobile: true,
        hasRecordUrl: false,
        columns: table.props.columns.map((column) => ({
            ...column,
            visibleFrom: 'md',
        })),
        records: [
            {
                ...record('7', 'Oak', 'open'),
                recordAction: key,
                recordActions: [edit],
            },
        ],
    }
    const page = await schemaPage(context, [{ ...table, props }], () => ({
        result: surfaceContent({ name: 'Oak' }, [surfaceField()]),
    }))
    await page.getByRole('button', { name: 'Edit: Oak (7)' }).click()
    const name = page.getByRole('textbox', { name: 'Member name' })
    await name.fill('Draft')
    await page.setViewportSize({ width: 390, height: 800 })
    await expect(
        page.getByRole('listitem', { includeHidden: true }).first(),
    ).toBeAttached()
    await expect(name).toHaveValue('Draft')
    await page.keyboard.press('Escape')
    await expect(page.getByRole('dialog', { name: 'Edit' })).toHaveCount(0)
    await page.setViewportSize({ width: 650, height: 800 })
    await page
        .getByRole('row')
        .last()
        .getByRole('button', { name: 'Edit: (7)' })
        .press('Enter')
    await expect(name).toHaveValue('Oak')
})

test('per-record breakpoints preserve header alignment and a pending edit across mobile stacking', async (context) => {
    const pending = Promise.withResolvers()
    const travel = { ...report('r7', 'Travel'), columnVisibility: { name: {} } }
    const props = {
        ...table.props,
        stackedOnMobile: true,
        columns: [{ ...reportColumns[0], visibleFrom: 'md' }, reportColumns[1]],
        records: [
            travel,
            {
                ...report('r9', 'Supplies'),
                columnVisibility: { approved: { visibleFrom: 'lg' } },
            },
        ],
    }
    const page = await schemaPage(
        context,
        [{ ...table, props }],
        () => pending.promise,
    )
    await page.setViewportSize({ width: 640, height: 800 })
    await expect(page.getByRole('columnheader')).toHaveText([
        'Name',
        'Approved',
    ])
    await expect(page.getByRole('row').last().getByRole('cell')).toHaveCount(2)
    await expect(page.getByText('Supplies', { exact: true })).toHaveCount(0)
    await expect(
        page.getByRole('row').last().getByText('Record r9'),
    ).toBeVisible()
    const checkbox = page.getByRole('checkbox', { name: /Travel/ })
    await checkbox.click()
    await expect(checkbox).toHaveAttribute('aria-busy', 'true')
    await page.setViewportSize({ width: 390, height: 800 })
    await expect(
        page.getByRole('list', { name: 'projects' }).getByRole('listitem'),
    ).toHaveCount(2)
    pending.resolve({
        result: {
            columns: ['name', 'approved'],
            record: { ...travel, cells: report('r7', 'Travel', true).cells },
        },
    })
    await expect(checkbox).toBeChecked()
    await expect(checkbox).not.toHaveAttribute('aria-busy', 'true')
    await checkAccessibility(page)
})

test('an editable cell saves independently, restores rejected input and refreshes just its row', async (context) => {
    const requests = []
    const pending = Promise.withResolvers()
    const page = await schemaPage(
        context,
        [
            {
                ...table,
                props: {
                    ...table.props,
                    columns: reportColumns,
                    columnManager: {
                        columns: reportColumns.map(({ name, label }) => ({
                            name,
                            label,
                            toggleable: name === 'approved',
                            visible: true,
                        })),
                        reorderable: false,
                        reordered: false,
                        deferred: true,
                        persists: false,
                    },
                    records: [
                        { ...report('r7', 'Travel'), selected: true },
                        report('r9', 'Supplies', true, true),
                    ],
                    recordSelection: {
                        token: 'snapshot',
                        count: 1,
                        all: false,
                        excluded: 0,
                    },
                    page: 2,
                    perPage: 2,
                    total: 4,
                    sort: 'name',
                    direction: 'desc',
                    appliedFilters: { name: 's' },
                },
            },
        ],
        (request) => {
            requests.push(request)
            if (requests.length === 1) return pending.promise
            return {
                result: {
                    columns: ['name', 'approved'],
                    record: report('r7', 'Travel reviewed', true),
                },
            }
        },
    )
    const checkbox = page.getByRole('checkbox', {
        name: 'Approved for Travel (r7)',
    })
    await expect(
        page.getByRole('checkbox', { name: /Supplies/ }),
    ).toBeDisabled()
    await checkbox.press('Space')
    await expect(checkbox).toBeChecked()
    await expect(checkbox).toHaveAttribute('aria-busy', 'true')
    const columns = page.getByRole('button', { name: 'Columns', exact: true })
    await expect(columns).toBeDisabled()
    await expect(
        page.getByRole('status').filter({ hasText: 'Saving' }),
    ).toHaveCount(1)
    await checkbox.press('Space')
    pending.resolve({
        result: null,
        errors: { approved: ['Receipt missing.'] },
    })
    await expect(checkbox).not.toBeChecked()
    await expect(columns).toBeEnabled()
    await expect(checkbox).toHaveAttribute('aria-invalid', 'true')
    await expect(checkbox).toHaveAccessibleDescription(/Receipt missing/)
    await expect(checkbox).toBeFocused()
    await checkbox.press('Escape')
    await expect(page.getByRole('tooltip')).toHaveCount(0)
    await checkbox.click()
    await expect(
        page.getByRole('checkbox', { name: /Travel reviewed/ }),
    ).toBeChecked()
    await expect(
        page.getByRole('status').filter({ hasText: 'Saved' }),
    ).toHaveCount(1)
    await expect(page.getByRole('checkbox', { name: /Supplies/ })).toBeChecked()
    await expect(
        page.getByRole('row').filter({ hasText: 'Travel reviewed' }),
    ).toHaveAttribute('data-selected', '')
    expect(requests).toHaveLength(2)
    expect(requests[1].arguments).not.toHaveProperty('selection')
    expect(requests[1]).toMatchObject({
        component: 'projects',
        method: 'updateTableColumnState',
        arguments: {
            key: 'r7',
            column: 'approved',
            columnState: {
                reordered: false,
                columns: [
                    { name: 'name', visible: null },
                    { name: 'approved', visible: true },
                ],
            },
            input: true,
            page: 2,
            perPage: 2,
            sort: 'name',
            direction: 'desc',
            filters: { name: 's' },
        },
    })
    await checkAccessibility(page)
})

test('an editable first cell leaves the row button alone and stays disabled in a read-only embed', async (context) => {
    const projects = {
        ...table,
        props: {
            ...table.props,
            columns: reportColumns.toReversed(),
            records: [
                { key: 'r7', cells: report('r7', 'Travel').cells.reverse() },
            ],
            filters: [],
            total: 1,
            paginationPageOptions: [],
        },
    }
    const methods = []
    const pending = Promise.withResolvers()
    const page = await schemaPage(
        context,
        [
            projects,
            {
                type: 'embedded',
                key: 'preview',
                props: {
                    nodes: [projects],
                    url: '/_schemas/resources/projects',
                },
            },
        ],
        ({ method }) => {
            methods.push(method)
            return pending.promise
        },
    )
    const controls = page.getByRole('checkbox', {
        name: 'Approved for Travel (r7)',
    })
    await expect(controls.last()).toBeDisabled()
    await controls.first().click()
    await expect(controls.first()).toHaveAttribute('aria-busy', 'true')
    await expect(
        page.getByRole('button', { name: 'Open record: (r7)', exact: true }),
    ).toHaveCount(2)
    pending.resolve({ result: { record: null } })
    await expect(controls).toHaveCount(1)
    await expect(controls).toBeDisabled()
    await expect(
        page
            .getByRole('status')
            .filter({ hasText: 'Approved for Travel (r7): Saved' }),
    ).toHaveCount(1)
    expect(methods).toEqual(['updateTableColumnState'])
})

test('an inline edit refreshes every link to the same related record', async (context) => {
    const links = (approved) => [
        report('21', 'Travel', approved),
        report('23', 'Travel', approved),
    ]
    const props = {
        ...table.props,
        columns: reportColumns,
        records: links(false),
        total: 2,
        paginationPageOptions: [],
    }
    const page = await schemaPage(context, [{ ...table, props }], (request) => {
        if (request.method === 'updateTableColumnState') {
            return {
                result: {
                    columns: ['name', 'approved'],
                    record: report(request.arguments.key, 'Travel', true),
                    reload: true,
                },
            }
        }
        return { result: { ...props, records: links(true) } }
    })
    const controls = page.getByRole('checkbox', { name: /Travel/ })
    await controls.first().click()
    await expect(controls.first()).toBeChecked()
    await expect(controls.last()).toBeChecked()
    await expect(controls).toHaveCount(2)
})

test('row activation follows a custom first cell alongside an editable column', async (context) => {
    const props = {
        ...table.props,
        columns: [table.props.columns[1], approved],
        records: [
            {
                key: '7',
                cells: [
                    record('7', 'Oak', 'open').cells[1],
                    report('7', 'Oak').cells[1],
                ],
            },
        ],
    }
    const page = await schemaPage(context, [{ ...table, props }])
    await expect(
        page.getByRole('button', {
            name: 'Open record: Open (7)',
            exact: true,
        }),
    ).toBeEnabled()
    await expect(
        page.getByRole('checkbox', { name: 'Approved for record 7' }),
    ).toBeEnabled()
})

test('editable rows finish saving before the latest requested page loads', async (context) => {
    const props = {
        ...table.props,
        columns: reportColumns,
        records: [report('r1', 'Travel'), report('r2', 'Supplies')],
        perPage: 2,
        total: 6,
        paginationPageOptions: [2],
    }
    const requests = []
    const travel = Promise.withResolvers()
    const supplies = Promise.withResolvers()
    const page = await schemaPage(context, [{ ...table, props }], (request) => {
        requests.push(request)
        if (request.method === 'updateTableColumnState')
            return request.arguments.key === 'r1'
                ? travel.promise
                : supplies.promise
        return {
            result: {
                ...props,
                page: request.arguments.page,
                records: [report('r5', 'Equipment')],
            },
        }
    })
    await page.getByRole('checkbox', { name: /Travel/ }).click()
    await page.getByRole('checkbox', { name: /Supplies/ }).click()
    await page.getByRole('button', { name: 'Next' }).click()
    await page.getByRole('navigation').getByText('3', { exact: true }).click()
    supplies.resolve({
        result: {
            columns: ['name', 'approved'],
            record: report('r2', 'Reviewed', true),
        },
    })
    await expect(page.getByRole('checkbox', { name: /Reviewed/ })).toBeChecked()
    await expect(
        page.getByRole('checkbox', { name: /Travel/ }),
    ).toHaveAttribute('aria-busy', 'true')
    expect(requests.map(({ method }) => method)).toEqual([
        'updateTableColumnState',
        'updateTableColumnState',
    ])
    travel.resolve({
        result: {
            columns: ['name', 'approved'],
            record: report('r1', 'Travel', true),
        },
    })
    await expect(page.getByText('Equipment')).toBeVisible()
    expect(requests.slice(2)).toMatchObject([
        { method: 'getRecords', arguments: { page: 3 } },
    ])
})

test('a queued live filter prevents selecting the previous results during a cell save', async (context) => {
    const props = {
        ...table.props,
        columns: reportColumns,
        records: [report('r1', 'Travel')],
        filtersLayout: 'above_content',
        deferredFilters: false,
    }
    const schema = [
        {
            type: 'slot',
            props: { slot: 'toolbarActions' },
            schema: [
                {
                    type: 'button',
                    key: 'projects.toolbarActions.archive',
                    props: {
                        label: 'Archive',
                        bulk: true,
                        action: { method: 'action', writing: true },
                    },
                },
            ],
        },
    ]
    let saving = Promise.withResolvers()
    const reads = []
    const page = await schemaPage(
        context,
        [{ ...table, props, schema }],
        (request) => {
            if (request.method === 'updateTableColumnState')
                return saving.promise
            reads.push(request.arguments)
            return {
                result: {
                    ...props,
                    appliedFilters: request.arguments.filters,
                    recordSelection: request.arguments.selectAll
                        ? { token: 'all', count: 3, all: true, excluded: 0 }
                        : undefined,
                },
            }
        },
    )
    await page.getByRole('checkbox', { name: /Approved/ }).click()
    const name = page.getByLabel('Project name')
    await name.fill('T')
    await name.fill('Travel')
    const selectAll = page.getByRole('button', { name: 'Select all matching' })
    await expect(selectAll).toBeDisabled()
    saving.resolve({
        result: {
            columns: ['name', 'approved'],
            record: report('r1', 'Travel', true),
        },
    })
    await expect(selectAll).toBeEnabled()
    await selectAll.click()
    await expect.poll(() => reads.length).toBe(2)
    expect(reads).toMatchObject([
        { filters: { name: 'Travel' } },
        { filters: { name: 'Travel' }, selectAll: true },
    ])

    const clear = page.getByRole('button', { name: 'Clear selection' })
    await expect(clear).toBeVisible()
    saving = Promise.withResolvers()
    await page.getByRole('checkbox', { name: /Approved/ }).click()
    await clear.click()
    await expect(
        page.getByRole('textbox', { name: 'Project name' }),
    ).toBeDisabled()
    saving.resolve({
        result: {
            columns: ['name', 'approved'],
            record: report('r1', 'Travel', true),
        },
    })
    await expect(clear).toBeHidden()
    expect(reads.at(-1)).not.toHaveProperty('selection')
})

test('searches entered during an editable cell save apply together after the write', async (context) => {
    const props = {
        ...table.props,
        stackedOnMobile: true,
        columns: [
            { ...reportColumns[0], individuallySearchable: true },
            approved,
        ],
        records: [report('r1', 'Travel')],
        searchable: true,
        searchOnBlur: true,
        search: 'Trav',
        columnSearches: { name: 'vel', department: 'Sales' },
    }
    const saving = Promise.withResolvers()
    const requests = []
    const page = await schemaPage(context, [{ ...table, props }], (request) => {
        requests.push(request)
        if (request.method === 'updateTableColumnState') return saving.promise
        const { search, columnSearches } = request.arguments
        return {
            result: {
                ...props,
                search,
                columnSearches,
                records: [report('r2', 'Equipment')],
            },
        }
    })
    await page.getByRole('checkbox', { name: /Travel/ }).click()
    const hidden = page.getByRole('button', {
        name: 'Remove search: department: Sales',
    })
    await expect(hidden).toBeDisabled()
    const search = page.getByRole('searchbox', { name: 'Search', exact: true })
    const name = page.getByRole('searchbox', { name: 'Search Name' })
    await search.fill('Equip')
    await name.fill('ment')
    await name.press('Enter')
    await page.setViewportSize({ width: 390, height: 800 })
    await expect(page.getByRole('columnheader')).toHaveCount(0)
    await expect(name).toHaveValue('ment')
    expect(requests).toMatchObject([
        {
            method: 'updateTableColumnState',
            arguments: { search: 'Trav', columnSearches: { name: 'vel' } },
        },
    ])
    saving.resolve({
        result: {
            columns: ['name', 'approved'],
            record: report('r1', 'Travel', true),
        },
    })
    await expect(
        page.getByRole('button', { name: 'Remove search: Equip' }),
    ).toBeVisible()
    await expect(
        page.getByRole('button', { name: 'Remove search: Name: ment' }),
    ).toBeVisible()
    expect(requests.at(-1).arguments).toMatchObject({
        search: 'Equip',
        columnSearches: { name: 'ment', department: 'Sales' },
    })
    await hidden.click()
    await expect(hidden).toHaveCount(0)
    expect(requests.at(-1).arguments.columnSearches).toEqual({ name: 'ment' })
})

test('an editable row leaving a filtered page refills it and a later edit supersedes the in-flight refresh', async (context) => {
    const props = {
        ...table.props,
        columns: reportColumns,
        records: [report('r3', 'Travel'), report('r4', 'Supplies')],
        page: 2,
        perPage: 2,
        total: 5,
        paginationPageOptions: [2],
        sort: 'name',
        direction: 'desc',
        appliedFilters: { status: 'open' },
    }
    const refreshed = {
        ...props,
        records: [report('r4', 'Supplies'), report('r5', 'Equipment')],
        total: 4,
    }
    const reads = []
    const stale = Promise.withResolvers()
    const saving = Promise.withResolvers()
    const page = await schemaPage(
        context,
        [{ ...table, props }],
        ({ method, arguments: args }) => {
            if (method === 'updateTableColumnState')
                return args.key === 'r3'
                    ? { result: { record: null } }
                    : saving.promise
            reads.push(args)
            if (reads.length === 1) return stale.promise
            return {
                result: {
                    ...refreshed,
                    records: [
                        report('r4', 'Supplies', true),
                        report('r5', 'Equipment'),
                    ],
                },
            }
        },
    )
    await page.getByRole('checkbox', { name: /Travel/ }).click()
    await expect.poll(() => reads.length).toBe(1)
    await expect(
        page.getByRole('row').filter({ hasText: 'Travel' }),
    ).toHaveCount(0)
    await expect(
        page
            .getByRole('status')
            .filter({ hasText: 'Approved for Travel (r3): Saved' }),
    ).toHaveCount(1)
    const checkbox = page.getByRole('checkbox', { name: /Supplies/ })
    await checkbox.click()
    await expect(checkbox).toHaveAttribute('aria-busy', 'true')
    stale.resolve({ result: refreshed })
    saving.resolve({
        result: {
            columns: ['name', 'approved'],
            record: report('r4', 'Supplies', true),
        },
    })
    await expect(page.getByText('Equipment')).toBeVisible()
    await expect(checkbox).toBeChecked()
    await expect(page.getByText('Showing 3 to 4 of 4 results')).toBeVisible()
    const selection = {
        page: 2,
        perPage: 2,
        sort: 'name',
        direction: 'desc',
        filters: { status: 'open' },
    }
    expect(reads).toEqual([selection, selection])
})

test('editable cells reload changed headings and announce a save when the control disappears', async (context) => {
    const props = {
        ...table.props,
        columns: reportColumns,
        records: [report('r7', 'Travel')],
        paginationPageOptions: [],
    }
    const columns = [
        reportColumns[0],
        { ...approved, name: 'paid', label: 'Paid' },
    ]
    const methods = []
    const page = await schemaPage(
        context,
        [{ ...table, props }],
        ({ method, arguments: args }) => {
            methods.push(method)
            const record = report('r7', 'Travel', true)
            if (method === 'getRecords')
                return { result: { ...props, columns, records: [record] } }
            if (args.column === 'paid')
                record.cells[1] = {
                    type: 'checkbox-column',
                    hidden: true,
                    props: {},
                }
            return { result: { columns: ['name', 'paid'], record } }
        },
        (page) =>
            page.addInitScript(() => {
                window.exampleLocalization = {
                    locale: 'ar',
                    direction: 'rtl',
                    translations: {
                        'filament-tables::table.record_actions.for_title':
                            'للسجل :title (:key)',
                        'filament-tables::table.columns.editable.label':
                            ':column :record',
                        'filament-tables::table.columns.editable.saved_for':
                            'تم حفظ :label',
                    },
                }
            }),
    )
    await page.getByRole('checkbox', { name: /Approved للسجل Travel/ }).click()
    const paid = page.getByRole('checkbox', { name: /Paid للسجل Travel/ })
    await expect(paid).toBeChecked()
    await paid.click()
    await expect(paid).toHaveCount(0)
    await expect(
        page
            .getByRole('status')
            .filter({ hasText: 'تم حفظ Paid للسجل Travel (r7)' }),
    ).toHaveCount(1)
    expect(methods).toEqual([
        'updateTableColumnState',
        'getRecords',
        'updateTableColumnState',
    ])
})

test('editable rows with uncertain saves or lost access stay locked until refreshed', async (context) => {
    const failures = ['network', '500', 'malformed', '403', '404']
    const props = {
        ...table.props,
        columns: reportColumns,
        records: failures.map((key) => report(key, `Report ${key}`)),
        perPage: 5,
        total: 5,
    }
    const page = await schemaPage(context, [{ ...table, props }], () => ({
        result: props,
    }))
    const writes = []
    await page.route('http://filament.test/', (route) => {
        const request = route.request().postDataJSON()
        if (request.method === 'getRecords') return route.fallback()
        const { key } = request.arguments
        writes.push(key)
        if (key === 'network') return route.abort()
        if (key === 'malformed')
            return route.fulfill({
                json: { result: { record: { key, cells: [] } } },
            })
        return route.fulfill({ status: Number(key), json: {} })
    })
    for (const key of failures) {
        const checkbox = page.getByRole('checkbox', {
            name: `Approved for Report ${key}`,
        })
        await checkbox.click()
        await expect(checkbox).toBeDisabled()
        await expect(checkbox).not.toBeChecked()
        await expect(
            page.getByRole('tooltip').filter({ hasText: 'Refresh the page' }),
        ).toBeVisible()
        await expect(checkbox).toHaveAccessibleDescription(
            key === '403' || key === '404'
                ? /no longer available.*Refresh/
                : /Could not confirm.*Refresh/,
        )
        await checkbox.press('Space')
    }
    expect(writes).toEqual(failures)
    await page.getByRole('button', { name: 'Name' }).click()
    await expect(page.getByRole('checkbox').first()).toBeEnabled()
    await expect(page.getByRole('checkbox').last()).toBeEnabled()
})

for (const deferred of [true, false]) {
    test(`column manager applies ${deferred ? 'deferred' : 'live'} changes and resets immediately`, async (context) => {
        const requests = []
        let rejectMove = !deferred
        const columns = table.props.columns.map(({ name, label }) => ({
            name,
            label,
            toggleable: name === 'status',
            visible: true,
        }))
        const props = {
            ...table.props,
            filters: [],
            columnSearches: { status: 'open' },
            columnManager: {
                columns,
                deferred,
                reorderable: true,
                reordered: false,
                persists: deferred,
            },
        }
        const page = await schemaPage(
            context,
            [{ ...table, props }],
            ({ arguments: selection }) => {
                requests.push(selection)
                const state =
                    selection.columnManager === undefined
                        ? selection.columnState
                        : selection.columnManager
                if (!state) return { result: props }
                if (rejectMove && state.reordered) {
                    rejectMove = false
                    return { result: null }
                }
                const items = state.columns.map((item) => ({
                    ...columns.find(({ name }) => name === item.name),
                    visible: item.visible ?? true,
                }))
                const indices = items
                    .filter(({ visible }) => visible)
                    .map((item) =>
                        columns.findIndex(({ name }) => name === item.name),
                    )
                return {
                    result: {
                        ...props,
                        sort: selection.sort,
                        direction: selection.direction,
                        columnSearches: selection.columnSearches,
                        columnManager: {
                            ...props.columnManager,
                            ...state,
                            columns: items,
                        },
                        columns: indices.map((index) => props.columns[index]),
                        records: props.records.map(({ key, cells }) => ({
                            key,
                            cells: indices.map((index) => cells[index]),
                        })),
                    },
                }
            },
        )
        const button = (name) => page.getByRole('button', { name, exact: true })
        const trigger = button('Columns')
        await trigger.press('Enter')
        const status = page.getByRole('checkbox', { name: 'Status' })
        await expect(
            page.getByRole('checkbox', { name: 'Name' }),
        ).toBeDisabled()
        await status.press('Space')
        if (!deferred)
            await expect(page.getByRole('columnheader')).toHaveText(['Name'])
        await expect(status).toBeFocused()
        const up = button('Move Status up')
        const announcement = page.getByRole('dialog').getByRole('status')
        if (!deferred) {
            const rejected = page.waitForResponse(
                (response) => response.request().method() === 'POST',
            )
            await up.press('Enter')
            await rejected
            await expect(up).toBeEnabled()
            await expect(announcement).toBeEmpty()
        }
        await up.press('Enter')
        await expect(announcement).toContainText(
            'Status moved to position 1 of 2.',
        )
        await expect(up).toBeDisabled()
        await expect(up).toBeFocused()
        if (deferred) {
            await page.keyboard.press('Escape')
            await expect(trigger).toBeFocused()
            await trigger.press('Enter')
            await expect(status).not.toBeChecked()
            expect(requests).toEqual([])
            await checkAccessibility(page)
            await button('Apply columns').press('Enter')
            await expect(trigger).toBeFocused()
            await trigger.click()
        } else {
            await expect(button('Apply columns')).toHaveCount(0)
            await expect(button('Reset')).toBeEnabled()
        }
        await expect(page.getByRole('columnheader')).toHaveText(['Name'])
        expect(requests.at(-1).columnManager).toEqual({
            reordered: true,
            columns: [
                { name: 'status', visible: false },
                { name: 'name', visible: null },
            ],
        })
        if (!props.columnManager.persists) {
            const applied = requests.at(-1).columnManager
            await page.keyboard.press('Escape')
            await button('Name').click()
            await expect(page.getByRole('columnheader')).toHaveAttribute(
                'aria-sort',
                'ascending',
            )
            expect(requests.at(-1).columnState).toEqual(applied)
            expect(requests.at(-1)).not.toHaveProperty('columnManager')
            expect(requests.at(-1).columnSearches).toEqual({ status: 'open' })
            const remove = button('Remove search: Status: open')
            await remove.click()
            await expect(remove).toHaveCount(0)
            expect(requests.at(-1)).not.toHaveProperty('columnSearches')
            expect(requests.at(-1).columnState).toEqual(applied)
            expect(requests.at(-1).sort).toBe('name')
            await trigger.click()
        }
        await button('Reset').click()
        await expect(page.getByRole('columnheader')).toHaveText([
            'Name',
            'Status',
        ])
        await expect(status).toBeChecked()
        expect(requests.at(-1).columnManager).toBeNull()
    })
}

test('simple pagination keeps the size selector and resets the page when it changes', async (context) => {
    const { total: _total, ...props } = table.props
    const requests = []
    const page = await schemaPage(
        context,
        [{ ...table, props: { ...props, hasMore: true } }],
        ({ arguments: selection }) => {
            requests.push(selection)
            return {
                result: { ...props, ...selection, filters: [], hasMore: false },
            }
        },
    )
    const navigation = page.getByRole('navigation')
    const next = navigation.getByRole('button', { name: 'Next' })
    const pending = Promise.withResolvers()
    await page.route(
        'http://filament.test/',
        (route) => pending.resolve(route),
        {
            times: 1,
        },
    )
    await next.press('Enter')
    const route = await pending.promise
    await expect(next).toBeDisabled()
    await expect(next).toBeFocused()
    await route.fallback()
    await expect(navigation.getByRole('button')).toHaveText(['Previous'])
    await expect(navigation.getByRole('button')).toBeFocused()
    await checkAccessibility(page)
    await navigation.getByLabel('Per page').selectOption('5')
    await expect(navigation.getByRole('button')).toHaveCount(0)
    await expect(navigation.getByLabel('Per page')).toHaveValue('5')
    expect(requests.map(({ page, perPage }) => [page, perPage])).toEqual([
        [2, 1],
        [1, 5],
    ])
})

test('cursor navigation follows the server and starts over on a new sort', async (context) => {
    const { page: _page, total: _total, ...props } = table.props
    const first = { ...props, previousCursor: null, nextCursor: 'forward' }
    const requests = []
    const page = await schemaPage(
        context,
        [{ ...table, props: first }],
        ({ arguments: selection }) => {
            requests.push(selection)
            return {
                result:
                    selection.cursor === 'forward'
                        ? {
                              ...props,
                              cursor: selection.cursor,
                              records: [record('2', 'Pine', 'closed')],
                              previousCursor: 'back',
                              nextCursor: null,
                          }
                        : first,
            }
        },
    )
    const navigation = page.getByRole('navigation')
    const next = navigation.getByRole('button', { name: 'Next' })
    await expect(navigation.getByRole('button')).toHaveText(['Next'])
    await next.click()
    await expect(page.getByRole('table')).toContainText('Pine')
    await expect(navigation.getByRole('button')).toHaveText(['Previous'])
    await navigation.getByRole('button', { name: 'Previous' }).click()
    await next.click()
    await expect(page.getByRole('table')).toContainText('Pine')
    await page.getByRole('button', { name: 'Name', exact: true }).click()
    await expect(next).toBeVisible()
    expect(requests.map(({ cursor }) => cursor)).toEqual([
        'forward',
        'back',
        'forward',
        undefined,
    ])
    expect(requests.every((selection) => !('page' in selection))).toBe(true)
})

test('list tabs clear the old cursor and paginate within the selected tab', async (context) => {
    const { page: _page, total: _total, ...base } = table.props
    const props = {
        ...base,
        activeTab: 'all',
        tabs: [
            { key: 'all', label: 'All' },
            { key: 'recent', label: 'Recent' },
        ],
        previousCursor: null,
        nextCursor: 'forward',
    }
    const requests = []
    const page = await schemaPage(
        context,
        [{ ...table, props: { ...props, cursor: 'old' } }],
        ({ arguments: selection }) => {
            requests.push(selection)
            return { result: { ...props, activeTab: selection.tab } }
        },
    )
    const recent = page.getByRole('button', { name: 'Recent' })
    await recent.click()
    await expect(recent).toHaveAttribute('aria-pressed', 'true')
    await page.getByRole('button', { name: 'Next' }).click()
    await expect.poll(() => requests.length).toBe(2)
    expect(requests.map(({ tab, cursor }) => [tab, cursor])).toEqual([
        ['recent', undefined],
        ['recent', 'forward'],
    ])
})

test('list tabs switch by keyboard before badges load and keep the applied selection', async (context) => {
    const props = {
        ...table.props,
        page: 2,
        searchable: true,
        search: 'open',
        columns: table.props.columns.map((column) => ({
            ...column,
            individuallySearchable: column.name === 'name',
        })),
        columnSearches: { name: 'Oak' },
        appliedFilters: { name: 'Oak' },
        sort: 'name',
        direction: 'desc',
        activeTab: 'all',
        tabs: [
            { key: 'all', label: 'All' },
            {
                key: 'active',
                label: 'Active',
                hasBadge: true,
                extraAttributes: { value: 'other' },
            },
        ],
    }
    const requests = []
    const badges = Promise.withResolvers()
    const page = await schemaPage(
        context,
        [{ ...table, props }],
        async (request) => {
            if (request.method === 'getTabBadges') {
                expect(request.arguments).toEqual({})
                await badges.promise
                return { result: { active: '0' } }
            }
            requests.push(request.arguments)
            return {
                result: {
                    ...props,
                    activeTab: 'active',
                    page: 1,
                    records: [],
                    total: 0,
                },
            }
        },
    )
    const group = page.getByRole('group', { name: 'Filter records' })
    const all = group.getByRole('button', { name: 'All' })
    const active = group.getByRole('button', { name: 'Active' })
    await all.press('ArrowRight')
    await expect(active).toBeFocused()
    await expect(all).toHaveAttribute('aria-pressed', 'true')
    await page.keyboard.press('Enter')
    await expect(active).toHaveAttribute('aria-pressed', 'true')
    await expect(active).toBeFocused()
    await expect(page).toHaveURL('http://filament.test/?tab=active')
    expect(requests).toEqual([
        {
            tab: 'active',
            page: 1,
            perPage: 1,
            search: 'open',
            columnSearches: { name: 'Oak' },
            filters: { name: 'Oak' },
            sort: 'name',
            direction: 'desc',
        },
    ])
    badges.resolve()
    await expect(active).toHaveAccessibleName('Active 0')
    await expect(all).toHaveAccessibleName('All')
    await checkAccessibility(page)
})

test('sorting and switching tabs keep a search submitted on blur', async (context) => {
    const props = {
        ...table.props,
        searchable: true,
        searchOnBlur: true,
        activeTab: 'all',
        tabs: [
            { key: 'all', label: 'All' },
            { key: 'recent', label: 'Recent' },
        ],
    }
    const page = await schemaPage(context, [{ ...table, props }])
    const pending = Promise.withResolvers()
    await page.route('http://filament.test/', async (route) => {
        const { tab, search, sort } = route.request().postDataJSON().arguments
        if (!sort || (tab === 'all' && search !== 'Ash')) await pending.promise
        await route.fulfill({
            json: { result: { ...props, activeTab: tab, search, sort } },
        })
    })
    await page.getByRole('searchbox').fill('Ash')
    await page.getByRole('button', { name: 'Name', exact: true }).click()
    await expect(
        page.getByRole('columnheader', { name: 'Name' }),
    ).toHaveAttribute('aria-sort', 'ascending')
    await expect(page.getByText('Search: Ash')).toBeVisible()
    await page.getByRole('searchbox').fill('Oak')
    await page.getByRole('button', { name: 'Recent' }).click()
    pending.resolve()
    await expect(page).toHaveURL('http://filament.test/?tab=recent')
    await expect(page.getByText('Search: Oak')).toBeVisible()
})

test('list tabs restore the linked records when history contains the initial table', async (context) => {
    const props = {
        ...table.props,
        activeTab: 'all',
        tabs: [
            { key: 'all', label: 'All' },
            { key: 'recent', label: 'Recent' },
        ],
    }
    const page = await schemaPage(
        context,
        [{ ...table, props }],
        ({ arguments: selection }) => ({
            result: {
                ...props,
                activeTab: selection.tab,
                records: [record('7', 'Elm', 'open')],
            },
        }),
        (page) =>
            page.addInitScript(() =>
                history.replaceState(null, '', '?tab=recent#list'),
            ),
    )
    await expect(page.getByRole('button', { name: 'Recent' })).toHaveAttribute(
        'aria-pressed',
        'true',
    )
    await expect(page.getByRole('cell', { name: 'Elm' })).toBeVisible()
    await expect(page).toHaveURL('http://filament.test/?tab=recent#list')
})

test('list tabs drop only settings the destination list rejects', async (context) => {
    const props = {
        ...table.props,
        groups: [{ id: 'status', label: 'Status' }],
        grouping: '',
        searchable: true,
        search: 'Elm',
        columnSearches: { name: 'Oak', status: 'open' },
        columns: table.props.columns.map((column) => ({
            ...column,
            individuallySearchable: true,
        })),
        filtersLayout: 'above_content',
        activeTab: 'all',
        tabs: [
            { key: 'all', label: 'All' },
            { key: 'active', label: 'Active' },
            { key: 'recent', label: 'Recent' },
        ],
        appliedFilters: { name: 'Oak', cost: { until: 200 } },
        sorts: [{ name: 'lastActivity', label: 'Last activity' }],
        sort: 'lastActivity',
        direction: 'desc',
    }
    const page = await schemaPage(context, [{ ...table, props }], () => {
        throw new Error('No tab requests expected on mount')
    })
    const requests = []
    await page.route('http://filament.test/', (route) => {
        const selection = route.request().postDataJSON().arguments
        requests.push(selection)
        if (selection.tab === 'active')
            return route.fulfill({
                json: {
                    result: {
                        ...props,
                        activeTab: 'active',
                        grouping: selection.grouping ?? 'status',
                        groupingDirection: 'desc',
                        groupingSettingsHidden: true,
                    },
                },
            })
        const field = selection.sort
            ? 'sort'
            : selection.filters?.cost
              ? 'filters.cost.until'
              : selection.search
                ? 'search'
                : selection.columnSearches.status
                  ? 'columnSearches.status'
                  : null
        if (field)
            return route.fulfill({
                status: 422,
                json: {
                    errors: { [`arguments.${field}`]: ['Invalid selection'] },
                },
            })
        return route.fulfill({
            json: {
                result: {
                    ...props,
                    sort: null,
                    direction: 'asc',
                    sorts: undefined,
                    search: selection.search,
                    columnSearches: selection.columnSearches,
                    appliedFilters: selection.filters ?? { name: 'Elm' },
                    activeTab: 'recent',
                },
            },
        })
    })
    const sort = page.getByRole('combobox', { name: 'Sort by' })
    await page.getByRole('button', { name: 'Active' }).click()
    await expect(page).toHaveURL('http://filament.test/?tab=active')
    await expect(sort).toHaveText('Last activity')
    await expect(
        page.getByRole('combobox', { name: 'Sort direction' }),
    ).toHaveText('Descending')
    const name = page.getByRole('textbox', { name: 'Project name' })
    await name.fill('Draft')
    await page.getByRole('button', { name: 'Recent' }).click()
    await expect(page).toHaveURL('http://filament.test/?tab=recent')
    await expect(name).toHaveValue('Oak')
    await expect(sort).toHaveCount(0)
    expect(requests).toHaveLength(6)
    for (const request of requests.slice(0, 2)) {
        expect(request).not.toHaveProperty('grouping')
        expect(request).not.toHaveProperty('groupingDirection')
        expect(request.sort).toBe('lastActivity')
        expect(request.direction).toBe('desc')
    }
    expect(requests.at(-1)).toEqual({
        tab: 'recent',
        page: 1,
        perPage: 1,
        columnSearches: { name: 'Oak' },
        filters: { name: 'Oak' },
        sort: null,
        direction: 'asc',
    })
    await page.getByRole('button', { name: 'Reset' }).click()
    await expect(name).toHaveValue('Elm')
    expect(requests.at(-1)).toEqual({
        tab: 'recent',
        page: 1,
        perPage: 1,
        grouping: '',
        columnSearches: { name: 'Oak' },
        sort: null,
        direction: 'asc',
    })
})

test('embedded tables translate their own controls without changing records or siblings', async (context) => {
    const projects = {
        ...table,
        props: {
            ...table.props,
            searchable: true,
            search: '123-ABC',
            columnSearches: { name: '456-DEF' },
            columns: [
                {
                    ...table.props.columns[0],
                    label: 'اسم',
                    individuallySearchable: true,
                },
                table.props.columns[1],
            ],
        },
    }
    const props = { nodes: [projects], url: '/_schemas/resources/projects' }
    const localization = {
        locale: 'ar_EG',
        direction: 'rtl',
        translations: {
            'filament-tables::table.actions.open.label': 'فتح السجل',
            'filament-tables::table.fields.search.label': 'بحث',
            'filament-tables::table.fields.search.column_label':
                'بحث في :column',
            'filament-tables::table.fields.search.placeholder': 'اكتب للبحث',
            'filament-tables::table.fields.search.indicator': 'البحث: :search',
            'filament-tables::table.fields.search.remove_label':
                'إزالة البحث: :indicator',
            'filament-tables::table.actions.filter.label': 'تصفية',
            'filament-tables::table.filters.heading': 'عوامل التصفية',
            'filament-tables::table.filters.actions.apply.label': 'تطبيق',
            'filament-tables::table.filters.actions.reset.label': 'إعادة تعيين',
            'filament::components/pagination.actions.next.label': 'التالي',
            'filament::components/pagination.overview':
                '{1} عرض نتيجة واحدة|{2} عرض نتيجتين|[3,10] عرض :first إلى :last من :total نتائج|[11,*] عرض :first إلى :last من :total نتيجة',
            'filament-tables::table.opening': 'جارٍ فتح السجل',
            Oak: 'بلوط',
        },
    }
    const page = await schemaPage(context, [
        { type: 'embedded', key: 'first', props: { ...props, localization } },
        { type: 'embedded', key: 'second', props },
    ])
    const arabic = page.locator('[lang="ar-EG"][dir="rtl"]')
    await expect(
        arabic.getByRole('searchbox', { name: 'بحث', exact: true }),
    ).toHaveValue('123-ABC')
    await expect(
        arabic.getByRole('searchbox', { name: 'بحث في اسم' }),
    ).toHaveAttribute('placeholder', 'اكتب للبحث')
    for (const [indicator, text, value] of [
        ['123-ABC', 'البحث: 123-ABC', '123-ABC'],
        ['اسم: 456-DEF', 'اسم: 456-DEF', '456-DEF'],
    ]) {
        const button = arabic.getByRole('button', {
            name: `إزالة البحث: ${indicator}`,
        })
        await expect(button).toHaveText(text)
        await expect(button.getByText(value, { exact: true })).toHaveCSS(
            'direction',
            'ltr',
        )
    }
    await expect(
        page.getByRole('button', { name: 'Remove search: 123-ABC' }),
    ).toHaveCount(1)
    await expect(arabic.getByRole('button', { name: 'التالي' })).toBeEnabled()
    await expect(arabic).toContainText('عرض 1 إلى 1 من 3 نتائج')
    await expect(page.getByRole('button', { name: 'Next' })).toHaveCount(1)
    await expect(page.getByText('Showing 1 to 1 of 3 results')).toHaveCount(1)
    await expect(page.getByRole('table')).toContainText(['Oak', 'Oak'])
    await arabic.getByRole('button', { name: 'تصفية' }).click()
    const filters = page.getByRole('dialog', { name: 'عوامل التصفية' })
    await expect(filters).toHaveCSS('direction', 'rtl')
    await expect(filters.getByRole('button', { name: 'تطبيق' })).toBeVisible()
    await expect(
        filters.getByRole('button', { name: 'إعادة تعيين' }),
    ).toBeVisible()
    await page.keyboard.press('Escape')

    const pending = Promise.withResolvers()
    await page.route('**/_schemas/resources/projects', (route) =>
        pending.resolve(route),
    )
    await arabic.getByRole('button', { name: 'فتح السجل: Oak' }).click()
    const request = await pending.promise
    await expect(
        arabic.getByRole('status').filter({ hasText: 'جارٍ فتح السجل' }),
    ).toBeAttached()
    await request.fulfill({ json: { result: null } })
})

test('a fallback translation uses its own plural rules and keeps the requested language', async (context) => {
    const key = 'filament::components/pagination.overview'
    const page = await schemaPage(context, [
        {
            type: 'embedded',
            key: 'projects',
            props: {
                nodes: [table],
                url: '/_schemas/resources/projects',
                localization: {
                    locale: 'fr',
                    direction: 'rtl',
                    translations: {
                        [key]: 'لا نتائج|نتيجة واحدة|نتيجتان|:COUNT نتائج|:COUNT نتيجة|:COUNT نتيجة',
                    },
                    pluralLocales: { [key]: 'ar' },
                },
            },
        },
    ])
    await expect(page.locator('[lang="fr"][dir="rtl"]')).toContainText(
        '3 نتائج',
    )
})

test('two embedded tables with the same key and URL page independently', async (context) => {
    const props = { nodes: [table], url: '/_schemas/resources/projects' }
    const page = await schemaPage(context, [
        { type: 'embedded', key: 'first', props },
        { type: 'embedded', key: 'second', props },
    ])
    const requests = []
    await page.route('**/_schemas/resources/projects', (route) => {
        requests.push(route.request().postDataJSON())
        return route.fulfill({
            json: {
                result: {
                    ...table.props,
                    page: 2,
                    records: [record('2', 'Pine', 'closed')],
                },
            },
        })
    })
    await page.getByRole('button', { name: 'Next' }).last().click()
    await expect(page.getByRole('table').last()).toContainText('Pine')
    await expect(page.getByRole('table').first()).toContainText('Oak')
    expect(requests).toMatchObject([
        { component: 'projects', method: 'getRecords', arguments: { page: 2 } },
    ])

    await page.route('**/_schemas/resources/projects', (route) =>
        route.fulfill({ status: 403 }),
    )
    await page.getByRole('button', { name: 'Next' }).first().click()
    await expect(
        page
            .getByRole('region', { name: 'Notifications' })
            .getByRole('listitem'),
    ).toHaveText('Could not load records. Try again.')
    await expect(page.getByRole('table').last()).toContainText('Pine')
})

test('an initially empty table accepts a replacement component without adding another card', async (context) => {
    const empty = (key, component) => ({
        ...table,
        key,
        props: { ...table.props, records: [], total: 0, filters: [] },
        schema: [{ ...table.schema[0], schema: [component] }],
    })
    const message = {
        type: 'empty-state',
        props: { heading: 'No tasks', description: null },
    }
    const page = await schemaPage(context, [
        empty('tasks', message),
        empty('projects', {
            type: 'plain',
            props: { content: 'All caught up' },
        }),
        message,
    ])

    await expect(page.locator('.fi-ta .fi-empty-state')).toHaveCSS(
        'outline-style',
        'none',
    )
    await expect(page.locator('.fi-empty-state').last()).toHaveCSS(
        'outline-style',
        'solid',
    )
    await expect(page.locator('.fi-ta-empty-state').last()).toHaveText(
        'All caught up',
    )
    await expect(page.getByRole('heading', { name: 'No tasks' })).toHaveCount(2)
})

test('a described status shows its label in the filter and sends only its value', async (context) => {
    const orders = structuredClone(table)
    const { props } = orders
    props.hasRecordUrl = false
    props.records[0].cells[0] = {
        type: 'text-column',
        props: {
            state: null,
            items: [
                { state: null },
                { state: 0 },
                { state: '' },
                { state: false },
            ],
        },
    }
    props.records[0].cells[1] = {
        type: 'text-column',
        props: {
            state: null,
            badge: true,
            items: [
                { state: 'Packed' },
                { state: 'Shipped', color: 'success', icon: 'heroicon-truck' },
            ],
        },
    }
    props.filters[0].props.options = [
        {
            value: 'sent',
            label: 'Shipped',
            description: 'On its way to the customer.',
        },
    ]
    const page = await schemaPage(context, [orders], (request) => {
        expect(request.arguments.filters).toEqual({ status: 'sent' })
        return {
            result: { ...props, appliedFilters: request.arguments.filters },
        }
    })
    await expect(
        page.getByRole('cell', { name: '0, false', exact: true }),
    ).toBeVisible()
    const badges = page.getByRole('cell').locator('.fi-badge')
    await expect(badges).toHaveText(['Packed', 'Shipped'])
    await expect(badges.last().locator('svg')).toBeVisible()
    await page.getByRole('button', { name: 'Filters' }).click()
    await page.getByRole('combobox', { name: 'Status' }).press('Enter')
    await page
        .getByRole('option', { name: 'Shipped On its way to the customer.' })
        .click()
    await page.getByRole('button', { name: 'Apply filters' }).click()
    await expect(
        page.getByRole('button', {
            name: 'Remove filter Status: Shipped',
            exact: true,
        }),
    ).toBeVisible()
})

test('table filters use local fields, apply explicitly and stay out of the enclosing form', async (context) => {
    const calls = []
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                props: { state: { name: 'Team' }, submitActionLabel: 'Save' },
                schema: [
                    {
                        type: 'text-input',
                        key: 'settings.name',
                        props: {
                            name: 'name',
                            label: 'Team name',
                            type: 'text',
                        },
                    },
                    {
                        ...table,
                        key: 'settings.projects',
                        expressions: { heading: { state: 'name' } },
                    },
                ],
            },
        ],
        (request) => {
            calls.push(request)
            if (request.method === 'submit')
                return { result: null, savedWithoutReload: true }
            const emptyState = structuredClone(table.schema)
            emptyState[0].schema[0].props.heading = `No matches for ${request.state.name}`
            return {
                result: request.arguments.filters?.name
                    ? {
                          ...table.props,
                          records: [],
                          total: 0,
                          emptyState,
                          description: `Filtered for ${request.state.name}`,
                      }
                    : table.props,
            }
        },
    )

    const status = page.getByRole('combobox', { name: 'Status' })
    const name = page.getByRole('textbox', { name: 'Project name' })
    const filters = page.getByRole('button', { name: /^Filters\b/ })
    const apply = page.getByRole('button', { name: 'Apply' })
    await page.getByLabel('Team name').fill('Design')
    await filters.press('Enter')
    await expect(status).toBeFocused()
    await checkAccessibility(page)
    await expect(page.locator('form')).toHaveCount(1)
    await expect(name).toHaveValue('')
    await status.selectOption('closed')
    await name.fill('0')
    await name.press('Enter')
    await expect(page.getByLabel('Team name')).toHaveValue('Design')
    expect(
        await page.locator('form').evaluate((form) => [...new FormData(form)]),
    ).toEqual([['name', 'Design']])
    expect(calls).toEqual([])

    await apply.click()
    const empty = page.getByRole('region', { name: 'No matches for Design' })
    await expect(empty).toHaveAccessibleDescription('Try changing the filters.')
    await expect(empty.locator('svg')).toBeVisible()
    await expect(empty.getByRole('heading', { level: 3 })).toBeVisible()
    await expect(
        page.getByRole('table', { name: 'Design' }),
    ).toHaveAccessibleDescription('Filtered for Design')
    await checkAccessibility(page)
    await expect(filters).toBeFocused()
    await expect(page.getByRole('navigation')).toHaveCount(0)
    await expect(
        page.getByRole('button', { name: 'Remove filter Project name: 0' }),
    ).toBeVisible()
    expect(calls[0]).toEqual({
        form: 'settings',
        component: 'settings.projects',
        method: 'getRecords',
        state: { name: 'Design' },
        arguments: {
            filters: { name: '0', status: 'closed' },
            page: 1,
            perPage: 1,
            sort: null,
            direction: 'asc',
        },
    })
    await filters.click()
    await status.selectOption('')
    await name.clear()
    await apply.click()
    await expect(page.getByText('Oak')).toBeVisible()
    await expect(page.getByText('Filtered for Design')).toHaveCount(0)
    await expect(empty).toHaveCount(0)
    expect(calls[1].arguments.filters).toEqual({})

    await filters.click()
    await status.selectOption('open')
    await apply.click()
    await expect.poll(() => calls.length).toBe(3)
    expect(calls[2].arguments.filters).toEqual({ status: 'open' })
    await filters.click()
    await page.getByRole('button', { name: 'Reset' }).click()
    await expect.poll(() => calls.length).toBe(4)
    expect(calls[3].arguments).not.toHaveProperty('filters')
    await filters.click()
    await expect(status).toHaveValue('')
    await status.press('Escape')
    await expect(filters).toBeFocused()
    await page.getByRole('button', { name: 'Save' }).click()
    await expect.poll(() => calls.length).toBe(5)
    expect(calls[4]).toMatchObject({
        method: 'submit',
        state: { name: 'Design' },
        updated: ['name'],
    })
})

test('applying and resetting a slide-over preserve the inline draft and vice versa', async (context) => {
    const props = {
        ...table.props,
        appliedFilters: { name: 'Elm' },
        filtersFormColumns: { lg: 2 },
        filtersTriggerAction: { props: { label: 'Table filters' } },
    }
    const triggerAction = {
        props: {
            trigger: 'button',
            label: 'Refine',
            color: 'primary',
            extraAttributes: { class: 'refine' },
        },
        modal: {
            props: {
                heading: 'More filters',
                slideOver: true,
                cancelActionLabel: 'Dismiss',
            },
        },
    }
    const schema = [
        {
            type: 'slot',
            props: { slot: 'header' },
            schema: [{ type: 'table-filters', props: { names: ['name'] } }],
        },
        {
            type: 'slot',
            props: { slot: 'footer' },
            schema: [
                {
                    type: 'table-filters',
                    props: {
                        layout: 'modal',
                        triggerAction,
                        columns: { lg: 1 },
                    },
                },
            ],
        },
    ]
    const calls = []
    const page = await schemaPage(
        context,
        [{ ...table, props, schema }],
        ({ arguments: selection }) => {
            calls.push(selection)
            const appliedFilters = { ...selection.filters }
            for (const key of selection.resetFilters ?? []) {
                if (key === 'name') appliedFilters.name = 'Elm'
                else delete appliedFilters[key]
            }
            return {
                result: {
                    ...props,
                    appliedFilters,
                },
            }
        },
    )
    const name = page.getByLabel('Project name')
    const trigger = page.getByRole('button', { name: 'Refine', exact: true })
    const fieldWidth = (input) =>
        input.evaluate(
            (element) =>
                element.closest('.fi-sc-item').offsetWidth /
                element.closest('fieldset').offsetWidth,
        )
    expect(await fieldWidth(name)).toBeCloseTo(0.5, 1)
    await name.fill('Oak')
    await expect(page.getByLabel('Status')).toBeHidden()
    await expect(trigger).toHaveClass(/\brefine\b/)
    await expect(trigger.locator('svg')).toHaveCount(0)
    await trigger.click()
    const dialog = page.getByRole('dialog', { name: 'More filters' })
    expect(await fieldWidth(dialog.getByLabel('Status'))).toBeCloseTo(1, 1)
    await expect(dialog.getByLabel('Project name')).toHaveCount(0)
    await dialog.getByLabel('Status').selectOption('closed')
    expect(calls).toEqual([])
    await dialog.getByRole('button', { name: 'Apply filters' }).click()
    await expect(dialog).toBeHidden()
    await expect(page.getByRole('button', { name: 'Refine 1' })).toBeVisible()
    expect(calls[0].filters).toEqual({ name: 'Elm', status: 'closed' })
    await expect(name).toHaveValue('Oak')
    await page.getByRole('button', { name: 'Refine 1' }).click()
    await dialog.getByLabel('Status').selectOption('open')
    await dialog.getByRole('button', { name: 'Dismiss' }).click()
    const inline = page.locator('.fi-ta-header-ctn')
    await inline.getByRole('button', { name: 'Apply filters' }).click()
    await expect
        .poll(() => calls[1]?.filters)
        .toEqual({ name: 'Oak', status: 'closed' })
    await inline.getByRole('button', { name: 'Reset' }).click()
    await expect(name).toHaveValue('Elm')
    expect(calls[2].resetFilters).toEqual(['name'])
    expect(calls[2].filters.status).toBe('closed')
    await name.fill('Pine')
    await page.getByRole('button', { name: 'Refine 1' }).click()
    await expect(dialog.getByLabel('Status')).toHaveValue('open')
    await dialog.getByRole('button', { name: 'Reset' }).click()
    await expect(trigger).toBeVisible()
    expect(calls[3].resetFilters).toEqual(['status'])
    expect(calls[3].filters.name).toBe('Elm')
    await expect(name).toHaveValue('Pine')
    await expect(dialog.getByLabel('Status')).toHaveValue('')
})

test('two dropdowns keep separate counts and preserve incomplete defaults in the other panel', async (context) => {
    const props = {
        ...table.props,
        filters: [table.props.filters[0]],
        filterForms: {
            cost: [
                {
                    type: 'text-input',
                    props: { label: 'From', name: 'from', type: 'text' },
                },
            ],
        },
    }
    const schema = [
        {
            type: 'slot',
            props: { slot: 'header' },
            schema: [
                {
                    type: 'table-filters',
                    props: { names: ['cost'] },
                    hiddenWhen: { eq: [{ state: 'inline' }, { value: false }] },
                },
                {
                    type: 'table-toolbar',
                    props: { from: 'default' },
                    schema: ['Cost', 'State'].map((label) => ({
                        type: 'table-filters',
                        props: {
                            names: label === 'Cost' ? ['cost'] : undefined,
                            layout: 'dropdown',
                            triggerAction: {
                                props: { label, trigger: 'button' },
                            },
                        },
                    })),
                },
            ],
        },
        {
            type: 'slot',
            props: { slot: 'footer' },
            schema: [{ type: 'table-filters', props: {} }],
        },
    ]
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                props: { state: { inline: false } },
                schema: [
                    {
                        type: 'checkbox',
                        key: 'settings.inline',
                        props: { name: 'inline', label: 'Show cost inline' },
                    },
                    {
                        ...table,
                        key: 'settings.projects',
                        props: {
                            ...props,
                            filterDrafts: { cost: { from: '30' } },
                        },
                        schema,
                    },
                ],
            },
        ],
        ({ arguments: selection }) => ({
            result: { ...props, appliedFilters: selection.filters },
        }),
    )
    await page.getByRole('button', { name: 'State', exact: true }).click()
    await page.getByLabel('Status').selectOption('closed')
    await page.getByRole('button', { name: 'Apply filters' }).click()
    await expect(page.getByRole('button', { name: 'State 1' })).toBeVisible()
    await page.getByRole('button', { name: 'Cost', exact: true }).click()
    await expect(page.getByLabel('Status')).toBeHidden()
    await expect(page.getByLabel('From')).toHaveValue('30')
    await page.getByLabel('From').fill('45')
    await page.keyboard.press('Escape')
    await page.getByLabel('Show cost inline').click()
    await expect(
        page.getByRole('button', { name: 'Cost', exact: true }),
    ).toHaveCount(0)
    await expect(
        page.locator('.fi-ta-header-ctn').getByLabel('From'),
    ).toHaveValue('45')
    await expect(page.locator('.fi-ta-footer fieldset')).toHaveCount(0)
})

test('split filters share expressions and drop only server-hidden fields on Apply', async (context) => {
    const props = {
        ...table.props,
        filters: [
            { type: 'checkbox', hidden: true, props: { name: 'private' } },
            table.props.filters[0],
            {
                ...table.props.filters[1],
                hiddenWhen: { eq: [{ state: 'status' }, { value: 'closed' }] },
            },
        ],
        appliedFilters: { private: true, name: 'Oak' },
    }
    const schema = [
        {
            type: 'slot',
            props: { slot: 'header' },
            schema: ['status', 'name'].map((name) => ({
                type: 'table-filters',
                props: { names: [name] },
            })),
        },
    ]
    const calls = []
    const page = await schemaPage(
        context,
        [{ ...table, props, schema }],
        ({ arguments: selection }) => {
            calls.push(selection.filters)
            return { result: { ...props, appliedFilters: selection.filters } }
        },
    )
    const name = page.getByLabel('Project name')
    await expect(name).toHaveValue('Oak')
    await page.getByLabel('Status').selectOption('closed')
    await page.getByRole('button', { name: 'Apply filters' }).first().click()
    await expect.poll(() => calls[0]).toEqual({ name: 'Oak', status: 'closed' })
    await expect(name).toBeHidden()
})

test('live filters wait for an in-flight search and keep it on the next edit', async (context) => {
    const props = {
        ...table.props,
        searchable: true,
        searchDebounce: 0,
        deferredFilters: false,
        filtersLayout: 'above_content',
    }
    const search = Promise.withResolvers()
    const calls = []
    const page = await schemaPage(
        context,
        [{ ...table, props }],
        async ({ arguments: selection }) => {
            calls.push(selection)
            await search.promise
            return {
                result: {
                    ...props,
                    search: selection.search,
                    sort: selection.sort,
                    appliedFilters: selection.filters,
                },
            }
        },
    )
    await page.getByRole('searchbox').fill('Oak')
    await expect.poll(() => calls.length).toBe(1)
    await expect(page.getByLabel('Status')).toBeDisabled()
    await page.getByRole('button', { name: 'Name', exact: true }).click()
    await expect.poll(() => calls[1]?.sort).toBe('name')
    await expect(page.getByLabel('Status')).toBeDisabled()
    search.resolve()
    await page.getByLabel('Status').selectOption('closed')
    await expect
        .poll(() => calls[2])
        .toMatchObject({
            search: 'Oak',
            sort: 'name',
            filters: { status: 'closed' },
        })
})

test('correcting a rejected live filter also applies the other edited panel', async (context) => {
    const props = {
        ...table.props,
        deferredFilters: false,
        filterForms: {
            cost: [
                {
                    type: 'text-input',
                    props: { label: 'From', name: 'from', type: 'text' },
                },
            ],
            dates: [
                {
                    type: 'text-input',
                    props: { label: 'Start', name: 'start', type: 'text' },
                },
            ],
        },
    }
    const schema = [
        {
            type: 'slot',
            props: { slot: 'header' },
            schema: ['cost', 'status', 'dates'].map((name) => ({
                type: 'table-filters',
                props: { names: [name] },
            })),
        },
    ]
    const calls = []
    const initial = {
        ...props,
        filterDrafts: { dates: { start: 'Unfinished' } },
    }
    const page = await schemaPage(
        context,
        [{ ...table, props: initial, schema }],
        ({ arguments: { filters } }) => {
            calls.push(filters)
            return {
                result: {
                    ...props,
                    appliedFilters: filters,
                    records:
                        filters.status === 'closed'
                            ? [record('2', 'Elm', 'closed')]
                            : [],
                },
            }
        },
    )
    await page.route('http://filament.test/', (route) => {
        const { filters } = route.request().postDataJSON().arguments
        if (filters.cost?.from !== '?') return route.fallback()
        calls.push(filters)
        return route.fulfill({
            status: 422,
            json: {
                errors: { 'arguments.filters.cost.from': ['Enter a number.'] },
            },
        })
    })
    await page.getByLabel('From').fill('?')
    await page.getByLabel('Status').selectOption('closed')
    await expect(page.getByText('Enter a number.')).toBeVisible()
    expect(calls.at(-1)).toEqual({ cost: { from: '?' }, status: 'closed' })
    await page.getByLabel('From').fill('30')
    await expect
        .poll(() => calls.at(-1))
        .toEqual({ cost: { from: '30' }, status: 'closed' })
    await expect(page.getByText('Elm', { exact: true })).toBeVisible()
    await page.getByLabel('From').fill('40')
    await expect
        .poll(() => calls.at(-1))
        .toEqual({ cost: { from: '40' }, status: 'closed' })
    await expect(page.getByLabel('Start')).toHaveValue('Unfinished')
})

test('a poll during a panel reset cannot restore its draft or clear the other panel', async (context) => {
    const list = {
        ...table,
        schema: ['header', 'footer'].map((slot, index) => ({
            type: 'slot',
            props: { slot },
            schema: [
                {
                    type: 'table-filters',
                    props: { names: [index ? 'status' : 'name'] },
                },
            ],
        })),
    }
    const started = Promise.withResolvers()
    const reset = Promise.withResolvers()
    const section = {
        type: 'section',
        key: 'overview',
        props: { heading: 'Overview' },
        pollingInterval: 100,
        schema: [list],
    }
    const page = await schemaPage(context, [section], async (request) => {
        if (request.method === 'filament:refresh') {
            await started.promise
            return { result: { ...section, props: { heading: 'Refreshed' } } }
        }
        started.resolve()
        await reset.promise
        return { result: { ...list.props, appliedFilters: {} } }
    })
    const name = page.getByLabel('Project name')
    const status = page.getByLabel('Status', { exact: true })
    await name.fill('Oak')
    await status.selectOption('closed')
    await page
        .locator('.fi-ta-header-ctn')
        .getByRole('button', { name: 'Reset' })
        .click()
    await expect(page.getByRole('heading', { name: 'Refreshed' })).toBeVisible()
    reset.resolve()
    await expect(name).toHaveValue('')
    await expect(status).toHaveValue('closed')
})

test('a filter modal keeps drafts on Escape and applies only on submit', async (context) => {
    const props = {
        ...table.props,
        filtersLayout: 'modal',
        appliedFilters: { status: 'open' },
    }
    const calls = []
    const page = await schemaPage(
        context,
        [{ ...table, props }],
        ({ arguments: selection }) => {
            calls.push(selection.filters)
            return { result: { ...props, appliedFilters: selection.filters } }
        },
    )
    const trigger = page.getByRole('button', { name: 'Filters 1' })
    const dialog = page.getByRole('dialog', { name: 'Filters' })
    await trigger.press('Enter')
    await expect(
        dialog.getByRole('button', { name: 'Close', exact: true }),
    ).toBeVisible()
    const status = dialog.getByLabel('Status')
    await expect(status).toBeFocused()
    await status.selectOption('closed')
    await status.press('Escape')
    await expect(trigger).toBeFocused()
    expect(calls).toEqual([])
    await trigger.click()
    await expect(status).toHaveValue('closed')
    await checkAccessibility(page)
    await dialog.getByRole('button', { name: 'Apply filters' }).click()
    await expect(dialog).toBeHidden()
    await expect(
        page.getByRole('button', { name: 'Remove filter Status: Closed' }),
    ).toBeVisible()
    expect(calls).toEqual([{ status: 'closed' }])
})

test('collapsible side filters keep the draft when switching to the narrow dropdown', async (context) => {
    const props = {
        ...table.props,
        filtersLayout: 'after_content_collapsible',
        appliedFilters: { status: 'open' },
        hiddenFilterIndicators: true,
        filterIndicatorCounts: { status: 2 },
        filtersTriggerAction: { props: { badge: 'Custom' } },
        columnSearches: { department: 'Sales' },
    }
    const page = await schemaPage(context, [{ ...table, props }])
    await page.addStyleTag({
        content: '.fi-ta { width: 1150px; max-width: none }',
    })
    const trigger = page.getByRole('button', { name: 'Filters 2' })
    await expect(trigger).not.toHaveAttribute('aria-haspopup', 'dialog')
    const name = page.getByLabel('Project name')
    await expect(
        page.getByRole('button', { name: /Remove (filter|search)/ }),
    ).toHaveCount(0)
    await expect(name).toBeHidden()
    await trigger.press('Enter')
    await expect(trigger).toHaveAttribute('aria-expanded', 'true')
    await checkAccessibility(page)
    await name.fill('Elm')
    await page.addStyleTag({ content: '.fi-ta { max-width: 390px }' })
    await expect(trigger).toHaveAttribute('aria-haspopup', 'dialog')
    await expect(page.getByRole('dialog')).toBeHidden()
    await trigger.click()
    await expect(
        page.getByRole('dialog').getByLabel('Project name'),
    ).toHaveValue('Elm')
})

test('a custom header can show one filter and leave the rest in the side panel', async (context) => {
    const props = {
        ...table.props,
        filtersLayout: 'before_content_collapsible',
        appliedFilters: { status: 'open' },
    }
    const schema = [
        {
            type: 'slot',
            props: { slot: 'header' },
            schema: [{ type: 'table-filters', props: { names: ['name'] } }],
        },
    ]
    const page = await schemaPage(context, [{ ...table, props, schema }])
    await page.addStyleTag({
        content: '.fi-ta { width: 100vw; max-width: none }',
    })
    await expect(page.getByLabel('Project name')).toBeVisible()
    const status = page.getByLabel('Status', { exact: true })
    await expect(status).toBeHidden()
    const trigger = page.getByRole('button', { name: 'Filters 1' })
    await expect(trigger).not.toHaveAttribute('aria-haspopup', 'dialog')
    await trigger.press('Space')
    await expect(status).toHaveValue('open')
    await expect(status).toBeVisible()
    await trigger.click()
    await page.setViewportSize({ width: 390, height: 800 })
    await expect(trigger).toHaveAttribute('aria-haspopup', 'dialog')
    await trigger.click()
    await expect(page.getByRole('dialog').getByLabel('Status')).toBeVisible()
})

test('live filters wait for the server defaults during Reset', async (context) => {
    const props = {
        ...table.props,
        filtersLayout: 'above_content',
        deferredFilters: false,
        appliedFilters: { status: 'closed' },
    }
    const reset = Promise.withResolvers()
    const page = await schemaPage(
        context,
        [{ ...table, props }],
        () => reset.promise,
    )
    await page.getByRole('button', { name: 'Reset' }).click()
    const name = page.getByLabel('Project name')
    await expect(name).toBeDisabled()
    reset.resolve({ result: { ...props, appliedFilters: { status: 'open' } } })
    await expect(name).toBeEnabled()
    await expect(page.getByLabel('Status', { exact: true })).toHaveValue('open')
})

test('continuous polls let a live filter finish and keep validation errors with the last accepted records', async (context) => {
    const props = {
        ...table.props,
        filtersLayout: 'above_content',
        deferredFilters: false,
    }
    const section = {
        type: 'section',
        key: 'overview',
        props: { heading: 'Overview' },
        schema: [{ ...table, key: 'overview.projects', props }],
    }
    let polls = 0
    const poll = Promise.withResolvers()
    const delayed = []
    const page = await schemaPage(
        context,
        [{ ...section, pollingInterval: 150 }],
        async (request) => {
            if (request.method === 'filament:refresh') {
                await poll.promise
                polls++
                while (delayed[0]?.until <= polls) delayed.shift().resolve()
                return {
                    result: {
                        ...section,
                        pollingInterval: 150,
                        props: { heading: `Updated ${polls}` },
                    },
                }
            }
            return {
                result: {
                    ...props,
                    records: [record('2', 'Elm', 'open')],
                    appliedFilters: request.arguments.filters,
                },
            }
        },
    )
    const name = page.getByRole('textbox', { name: 'Project name' })
    await name.fill('Elm')
    await expect(page.getByText('Elm', { exact: true })).toBeVisible()
    await page.route('http://filament.test/', async (route) => {
        const value = route.request().postDataJSON().arguments?.filters?.name
        if (value !== '?' && value !== 'Oak') return route.fallback()
        poll.resolve()
        await new Promise((resolve) =>
            delayed.push({ until: polls + 3, resolve }),
        )
        await route.fulfill(
            value === '?'
                ? {
                      status: 422,
                      json: {
                          errors: {
                              'arguments.filters.name': ['Enter a name.'],
                          },
                      },
                  }
                : {
                      json: {
                          result: { ...props, appliedFilters: { name: 'Oak' } },
                      },
                  },
        )
    })
    await name.fill('?')
    const error = page.getByRole('group').getByText('Enter a name.')
    await expect(error).toBeVisible()
    const rejectedAt = polls
    await expect.poll(() => polls).toBeGreaterThan(rejectedAt + 1)
    await expect(error).toBeVisible()
    await expect(page.getByText('Elm', { exact: true })).toBeVisible()
    await expect(name).toHaveValue('?')
    await name.fill('Oak')
    await expect(
        page.getByRole('button', { name: 'Remove filter Project name: Oak' }),
    ).toBeVisible()
    await expect(error).toBeHidden()
})

test('live filters keep the latest edits across a slow read and clear the cursor', async (context) => {
    const { page: _page, total: _total, ...base } = table.props
    const props = {
        ...base,
        deferredFilters: false,
        activeTab: 'recent',
        searchable: true,
        search: 'El',
        columnSearches: { status: 'open' },
        appliedFilters: { status: 'open' },
        cursor: 'old-position',
        sort: 'name',
        direction: 'desc',
        filterForms: {
            cost: [
                {
                    type: 'text-input',
                    props: { name: 'from', label: 'From', type: 'text' },
                },
            ],
        },
    }
    const calls = []
    const page = await schemaPage(
        context,
        [{ ...table, props }],
        ({ arguments: selection }) => {
            calls.push(selection)
            return {
                result: {
                    ...props,
                    cursor: undefined,
                    appliedFilters: selection.filters,
                    records: [record('2', 'Elm', 'open')],
                },
            }
        },
    )
    await page.getByRole('button', { name: 'Filters 1', exact: true }).click()
    await expect(
        page.getByRole('button', { name: 'Apply filters' }),
    ).toHaveCount(0)
    const pending = Promise.withResolvers()
    await page.route(
        'http://filament.test/',
        (route) => pending.resolve(route),
        { times: 1 },
    )
    await page.getByLabel('From').fill('0')
    const route = await pending.promise
    const name = page.getByRole('textbox', { name: 'Project name' })
    await expect(name).toBeEnabled()
    await name.pressSequentially('Elm')
    await expect(page.getByRole('cell', { name: /Elm/ })).toBeVisible()
    await route.fulfill({ json: { result: props } })
    await expect(name).toBeFocused()
    await expect(page.getByRole('cell', { name: /Oak/ })).toHaveCount(0)
    expect(calls).toEqual([
        {
            tab: 'recent',
            search: 'El',
            columnSearches: { status: 'open' },
            filters: { status: 'open', cost: { from: '0' }, name: 'Elm' },
            perPage: 1,
            sort: 'name',
            direction: 'desc',
        },
    ])
})

test('custom indicators remove just their field and keep unrelated draft edits', async (context) => {
    const calls = []
    const props = {
        ...table.props,
        filters: [
            {
                type: 'checkbox',
                props: { name: 'active', label: 'Active only' },
            },
        ],
        filterDrafts: { cost: { until: '30' } },
        filterForms: {
            cost: ['From', 'Until'].map((label) => ({
                type: 'text-input',
                props: { label, name: label.toLowerCase(), type: 'text' },
            })),
        },
    }
    const page = await schemaPage(context, [{ ...table, props }], (request) => {
        const appliedFilters = request.arguments.filters
        calls.push(appliedFilters)
        return {
            result: {
                ...props,
                appliedFilters,
                filterIndicators: Object.entries(appliedFilters.cost ?? {}).map(
                    ([field, value]) => ({
                        filter: 'cost',
                        label: `${field} ${value}`,
                        removable: field === 'from',
                        removeField: field,
                        color: null,
                    }),
                ),
            },
        }
    })
    const filters = page.getByRole('button', { name: /^Filters\b/ })
    await filters.click()
    await expect(page.getByLabel('Until')).toHaveValue('30')
    await page.getByRole('checkbox', { name: 'Active only' }).press('Space')
    await page.getByLabel('From').fill('0')
    await page.getByLabel('Until').fill('invalid')
    await page.route(
        'http://filament.test/',
        (route) =>
            route.fulfill({
                status: 422,
                json: {
                    errors: {
                        'arguments.filters.cost.until': ['Enter a number.'],
                    },
                },
            }),
        { times: 1 },
    )
    await page.getByRole('button', { name: 'Apply filters' }).click()
    await expect(page.getByText('Enter a number.')).toBeVisible()
    await expect(page.getByLabel('Until')).toHaveValue('invalid')
    await page.getByLabel('Until').fill('60')
    await page.getByRole('button', { name: 'Apply filters' }).click()
    await expect(page.getByText('until 60')).toBeVisible()
    await expect(filters).toHaveAccessibleName('Filters 3')
    await expect(page.getByRole('button', { name: /until 60/ })).toHaveCount(0)
    await filters.click()
    await page.getByLabel('Until').fill('70')
    await page.keyboard.press('Escape')
    await page.getByRole('button', { name: 'Remove filter from 0' }).click()
    await expect(page.getByText('from 0')).toHaveCount(0)
    expect(calls).toEqual([
        { active: true, cost: { from: '0', until: '60' } },
        { active: true, cost: { until: '60' } },
    ])
    await filters.click()
    await expect(page.getByLabel('Until')).toHaveValue('70')
    await expect(page.getByLabel('From')).toHaveValue('')
})

test('reset restores the server defaults in the toolbar and the filter form', async (context) => {
    const requests = []
    const props = {
        ...table.props,
        filters: [
            { type: 'toggle', props: { name: 'featured', label: 'Featured' } },
        ],
        filterForms: {
            cost: [
                {
                    type: 'text-input',
                    props: { label: 'From', name: 'from', type: 'text' },
                },
            ],
        },
    }
    const page = (appliedFilters, filterDrafts) => ({
        ...props,
        appliedFilters,
        ...(filterDrafts && { filterDrafts }),
        // Deliberately not in popover order.
        filterIndicators: Object.keys(appliedFilters)
            .reverse()
            .map((filter) => ({
                filter,
                label: filter === 'cost' ? 'Cost' : 'Featured only',
                removable: true,
                removeField: null,
                color: null,
            })),
    })
    const browser = await schemaPage(
        context,
        [
            {
                ...table,
                props: page({ featured: true, cost: { from: '10' } }),
            },
        ],
        (request) => {
            requests.push(request.arguments)
            return {
                result: Object.hasOwn(request.arguments, 'filters')
                    ? page(
                          Object.fromEntries(
                              Object.entries(request.arguments.filters).filter(
                                  ([, value]) => value !== false,
                              ),
                          ),
                      )
                    : page({ featured: true }, { cost: { from: 'soon' } }),
            }
        },
    )
    const badges = browser.locator('.fi-ta-filter-indicators')
    await expect(badges).toHaveText(/Featured only.*Cost/)
    const filters = browser.getByRole('button', { name: /^Filters\b/ })
    await filters.click()
    const featured = browser.getByRole('switch', { name: 'Featured' })
    await featured.click()
    await browser.getByLabel('From').fill('')
    await browser.getByRole('button', { name: 'Apply filters' }).click()
    await expect(badges).toHaveCount(0)
    await filters.click()
    await expect(featured).not.toBeChecked()
    await browser.getByRole('button', { name: 'Reset' }).click()
    await expect(badges).toHaveText('Featured only')
    expect(Object.hasOwn(requests.at(-1), 'filters')).toBe(false)
    await filters.click()
    await expect(featured).toBeChecked()
    await expect(browser.getByLabel('From')).toHaveValue('soon')
})

test('partial renders update the current empty state and a repeat submission keeps the table’s selection', async (context) => {
    const key = 'settings.projects.emptyState'
    const help = (content) => ({
        type: 'text',
        key: `${key}.help`,
        props: { content },
    })
    const slot = (content, footer = []) => ({
        type: 'slot',
        key,
        props: { slot: 'emptyState' },
        schema: [{ type: 'text', props: { content } }, ...footer],
    })
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                props: { state: { team: '' } },
                schema: [
                    {
                        type: 'text-input',
                        key: 'settings.team',
                        props: {
                            name: 'team',
                            label: 'Team',
                            type: 'text',
                            live: { onBlur: true },
                        },
                    },
                    {
                        ...table,
                        key: 'settings.projects',
                        schema: [slot('Initial')],
                    },
                    {
                        type: 'text',
                        key: 'settings.note',
                        props: { content: 'Ready' },
                    },
                    {
                        type: 'button',
                        key: 'settings.repeat',
                        props: {
                            label: 'Save and repeat',
                            submit: true,
                            resetFormAfterSubmit: [],
                        },
                    },
                ],
            },
        ],
        ({ method, state }) => {
            if (method === 'submit')
                return { result: null, submitted: { state, schema: [] } }
            if (method === 'getRecords')
                return {
                    result: {
                        ...table.props,
                        records: [],
                        total: 0,
                        emptyState: [slot('No matches')],
                    },
                }
            return {
                result: null,
                nodes:
                    state.team === 'Design'
                        ? { [key]: slot('No design projects') }
                        : {
                              [`${key}.help`]: help('Updated'),
                              'settings.note': {
                                  type: 'text',
                                  key: 'settings.note',
                                  props: { content: 'Marketing selected' },
                              },
                          },
            }
        },
    )
    const pending = Promise.withResolvers()
    await page.route(
        'http://filament.test/',
        (route) => pending.resolve(route),
        { times: 1 },
    )
    const filters = page.getByRole('button', { name: /^Filters\b/ })
    await filters.click()
    const status = page.getByRole('combobox', { name: 'Status' })
    await status.selectOption('closed')
    await page.getByRole('button', { name: 'Apply' }).click()
    const route = await pending.promise
    const team = page.getByLabel('Team', { exact: true })
    await team.fill('Marketing')
    await team.press('Tab')
    await expect(page.getByText('Marketing selected')).toBeVisible()
    await route.fulfill({
        json: {
            result: {
                ...table.props,
                records: [],
                total: 0,
                emptyState: [
                    slot('No matches', [help('Try different filters')]),
                ],
            },
        },
    })
    await expect(page.getByText('Updated')).toBeVisible()
    await expect(page.getByText('No matches')).toBeVisible()
    await team.fill('Design')
    await team.press('Tab')
    await expect(page.getByText('No design projects')).toBeVisible()
    await filters.click()
    await expect(status).toHaveValue('closed')
    await status.press('Escape')
    await page.getByRole('button', { name: 'Save and repeat' }).click()
    await expect(team).toHaveValue('')
    await expect(page.getByText('No matches')).toBeVisible()
    await expect(page.getByText('Oak')).toHaveCount(0)
    await filters.click()
    await expect(status).toHaveValue('closed')
})

test('a repeated table keeps its scoped attributes, selection and pending read across sibling edits', async (context) => {
    const members = repeater(['ada'])
    const projects = {
        ...table,
        key: 'settings.members.ada.projects',
        props: {
            ...table.props,
            extraAttributes: { id: 'projects', class: 'member-projects' },
        },
    }
    members.schema[0].schema.push(projects)
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                props: {
                    state: { members: ['ada'], 'members.ada.name': 'Ada' },
                    submitActionLabel: 'Save',
                },
                schema: [members],
            },
        ],
        ({ method, state }) =>
            method === 'submit'
                ? { result: null, submitted: { state, schema: [members] } }
                : {
                      result: {
                          ...table.props,
                          records: [record('2', 'Elm', 'closed')],
                      },
                  },
    )
    const member = page.getByLabel('Member name')
    const root = page.locator('.fi-ta')
    const id = await root.getAttribute('id')
    expect(id).toMatch(/^projects-.+/)

    const filters = page.getByRole('button', { name: /^Filters\b/ })
    await filters.click()
    const status = page.getByRole('combobox', { name: 'Status' })
    await status.selectOption('closed')
    await page.getByRole('button', { name: 'Apply' }).click()
    await expect(page.getByText('Elm')).toBeVisible()
    await member.fill('Ada L')
    await expect(page.getByText('Elm')).toBeVisible()
    await expect(root).toHaveAttribute('id', id)
    await expect(root).toHaveClass(/member-projects/)

    const pending = Promise.withResolvers()
    await page.route(
        'http://filament.test/',
        (route) => pending.resolve(route),
        { times: 1 },
    )
    await page.getByRole('button', { name: 'Next' }).click()
    const route = await pending.promise
    expect(route.request().postDataJSON().arguments).toMatchObject({
        filters: { status: 'closed' },
        page: 2,
    })
    await member.fill('Ada Lovelace')
    await expect(
        root.getByRole('status').filter({ hasText: 'Loading records…' }),
    ).toHaveCount(1)
    await route.fulfill({
        json: {
            result: {
                ...projects.props,
                page: 2,
                records: [record('3', 'Fir', 'closed')],
            },
        },
    })
    await expect(page.getByText('Fir')).toBeVisible()
    await expect(root).toHaveAttribute('id', id)
    await filters.click()
    await expect(status).toHaveValue('closed')
    await status.press('Escape')

    const reload = page.waitForRequest(
        (request) => request.postDataJSON()?.method === 'getRecords',
    )
    await page.getByRole('button', { name: 'Save' }).click()
    expect((await reload).postDataJSON().arguments).toMatchObject({
        filters: { status: 'closed' },
        page: 2,
    })
    await expect(page.getByText('Elm')).toBeVisible()
    await expect(page.getByText('Oak')).toHaveCount(0)
    await filters.click()
    await expect(status).toHaveValue('closed')
})

test('`refreshForm()` reloads the table’s page and keeps draft filters, falling back when the page is rejected', async (context) => {
    const schema = [
        { ...table, key: 'settings.projects' },
        {
            type: 'button',
            key: 'settings.refresh',
            props: { label: 'Refresh form', refreshForm: { form: true } },
        },
    ]
    const reads = []
    let refreshes = 0
    let accept = true
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                props: {
                    state: {},
                    editBaseline: 'original',
                    submitActionLabel: null,
                },
                schema,
            },
        ],
        ({ method, arguments: selection }) => {
            if (method === 'filament:refreshForm') {
                refreshes++
                return { result: null, state: {}, schema, editBaseline: 'b' }
            }
            reads.push(selection.page)
            if (!accept) return { result: null, formErrors: ['Gone'] }
            return {
                result: {
                    ...table.props,
                    page: selection.page,
                    records: [record('2', 'Elm', 'closed')],
                },
            }
        },
    )
    await page.getByRole('button', { name: 'Next' }).click()
    await expect(page.getByText('Elm')).toBeVisible()
    const filters = page.getByRole('button', { name: 'Filters', exact: true })
    await filters.click()
    const name = page.getByLabel('Project name')
    await name.fill('Draft')
    await name.press('Escape')

    const refresh = page.getByRole('button', { name: 'Refresh form' })
    await refresh.click()
    await expect.poll(() => reads).toEqual([2, 2])
    await expect(page.getByText('Elm')).toBeVisible()
    await filters.click()
    await expect(name).toHaveValue('Draft')
    await name.press('Escape')

    accept = false
    await refresh.click()
    await expect.poll(() => reads).toEqual([2, 2, 2])
    await expect(page.getByText('Oak')).toBeVisible()
    const error = page
        .getByRole('region', { name: 'Notifications' })
        .getByRole('listitem')
    await expect(error).toHaveCount(0)

    accept = true
    await page.getByRole('button', { name: 'Next' }).click()
    await expect(page.getByText('Elm')).toBeVisible()
    await page.getByRole('button', { name: 'Previous' }).click()
    await expect.poll(() => reads).toEqual([2, 2, 2, 2, 1])
    await refresh.click()
    await expect.poll(() => refreshes).toBe(3)
    await page.getByRole('button', { name: 'Next' }).click()
    await expect.poll(() => reads).toEqual([2, 2, 2, 2, 1, 2])

    await page.route(
        'http://filament.test/',
        (route) =>
            route.request().postDataJSON().method === 'getRecords'
                ? route.abort()
                : route.fallback(),
        { times: 2 },
    )
    await refresh.click()
    await expect(page.getByText('Oak')).toBeVisible()
    await expect(error).toHaveText('Could not load records. Try again.')
})

test('refreshing a realtime summary preserves a sibling table’s page and draft filters', async (context) => {
    const summary = (content) => ({
        type: 'text',
        key: 'summary',
        props: { content },
        realtime: { channel: 'private-project', scope: 'viewer' },
    })
    let content = 'Mounted'
    const reads = []
    const page = await schemaPage(
        context,
        [summary('Original'), table],
        ({ method, arguments: selection }) => {
            if (method === 'filament:refreshSubject')
                return { result: summary(content) }
            reads.push(selection.page)
            return {
                result: {
                    ...table.props,
                    page: selection.page,
                    records: [record('2', 'Elm', 'closed')],
                },
            }
        },
    )
    await expect(page.getByText('Mounted')).toBeVisible()
    await page.getByRole('button', { name: 'Next' }).click()
    await expect(page.getByText('Elm')).toBeVisible()
    await page.getByRole('button', { name: 'Filters', exact: true }).click()
    const name = page.getByLabel('Project name')
    await name.fill('Oak')

    content = 'Updated'
    await page.evaluate(() =>
        document.dispatchEvent(new Event('visibilitychange')),
    )
    await expect(page.getByText('Updated')).toBeVisible()
    await expect(page.getByText('Elm')).toBeVisible()
    await expect(name).toHaveValue('Oak')
    await expect(name).toBeFocused()
    await name.press('Escape')
    await page.getByRole('button', { name: 'Next' }).click()
    await expect.poll(() => reads).toEqual([2, 3])
})

test('searches reset the page, survive sorting and clear independently of filters', async (context) => {
    const searchable = structuredClone(table)
    const props = searchable.props
    Object.assign(props, {
        searchable: true,
        searchPlaceholder: 'Find projects',
        searchDebounce: 20,
        sorts: [{ name: 'lastActivity', label: 'Last activity' }],
        sort: 'lastActivity',
        direction: 'desc',
        page: 2,
        appliedFilters: { status: 'open' },
    })
    props.columns[0].individuallySearchable = true
    const calls = []
    const page = await schemaPage(
        context,
        [searchable],
        ({ arguments: selection }) => {
            calls.push(selection)
            return {
                result: {
                    ...props,
                    ...selection,
                    filters: props.filters,
                    records: selection.columnSearches ? [] : props.records,
                },
            }
        },
    )
    const search = page.getByPlaceholder('Find projects')
    await search.fill('Oak ')
    await expect(page.getByText('Search: Oak')).toBeVisible()
    await expect(search).toHaveValue('Oak ')
    await search.pressSequentially('tree')
    await expect(page.getByText('Search: Oak tree')).toBeVisible()
    expect(calls[0]).toMatchObject({
        page: 1,
        search: 'Oak',
        sort: 'lastActivity',
        direction: 'desc',
        filters: { status: 'open' },
    })
    const name = page.getByRole('searchbox', { name: 'Search Name' })
    await name.fill('Elm')
    await expect(page.getByText('No matching projects')).toBeVisible()
    await checkAccessibility(page)
    await page.getByRole('button', { name: 'Name', exact: true }).click()
    await expect(
        page.getByRole('columnheader', { name: 'Name' }),
    ).toHaveAttribute('aria-sort', 'ascending')
    expect(calls.at(-1)).toMatchObject({
        search: 'Oak tree',
        columnSearches: { name: 'Elm' },
    })
    await page.getByRole('button', { name: 'Filters 1', exact: true }).click()
    await page.getByRole('button', { name: 'Reset', exact: true }).click()
    await expect
        .poll(() => calls.at(-1))
        .toEqual({
            page: 1,
            perPage: 1,
            sort: 'name',
            direction: 'asc',
            search: 'Oak tree',
            columnSearches: { name: 'Elm' },
        })
    await page.getByRole('button', { name: 'Remove search: Name: Elm' }).click()
    await expect(name).toHaveValue('')
    await expect(search).toHaveValue('Oak tree')
    await page.getByRole('button', { name: 'Remove search: Oak tree' }).click()
    await expect(search).toHaveValue('')
    await expect(search).toBeFocused()
    expect(calls.at(-1)).toEqual({
        page: 1,
        perPage: 1,
        sort: 'name',
        direction: 'asc',
        filters: { status: 'open' },
    })
})

test('search on blur keeps typing during a slow read and submits on Enter', async (context) => {
    const props = {
        ...table.props,
        searchable: true,
        searchOnBlur: true,
        searchDebounce: 0,
        filters: [],
    }
    const page = await schemaPage(context, [{ ...table, props }])
    const pending = []
    await page.route('http://filament.test/', (route) => {
        pending.push(route)
    })
    const search = page.getByRole('searchbox')
    await search.fill('O')
    await search.press('Enter')
    await expect.poll(() => pending.length).toBe(1)
    await expect(search).toHaveValue('O')
    await search.pressSequentially('ak')
    await pending[0].fulfill({ json: { result: { ...props, search: 'O' } } })
    await expect(page.getByText('Search: O')).toBeVisible()
    await expect(search).toHaveValue('Oak')
    expect(pending).toHaveLength(1)
    await search.blur()
    await expect
        .poll(() => pending[1]?.request().postDataJSON().arguments.search)
        .toBe('Oak')
    await pending[1].fulfill({ status: 503 })
    await expect(
        page.getByText('Could not load records. Try again.'),
    ).toBeVisible()
    await expect(page.getByText('Search: O')).toBeVisible()
    await expect(search).toHaveValue('Oak')
    await search.press('Enter')
    await expect
        .poll(() => pending[2]?.request().postDataJSON().arguments.search)
        .toBe('Oak')
    await pending[2].fulfill({ json: { result: { ...props, search: 'Oak' } } })
    await expect(page.getByText('Search: Oak')).toBeVisible()
})

test('sorting, pagination and opening a record use the displayed selection, not draft filters', async (context) => {
    const calls = []
    const page = await schemaPage(context, [table], (request) => {
        calls.push(request)
        if (request.method === 'openRecord') return { result: '#project' }
        const { page, perPage, sort, direction } = request.arguments
        return {
            result: {
                ...table.props,
                page,
                perPage,
                sort,
                direction,
                records:
                    page === 1
                        ? table.props.records
                        : [record('007', 'Elm', 'closed')],
            },
        }
    })
    const sort = page.getByRole('button', { name: 'Name', exact: true })
    const heading = page.getByRole('columnheader', { name: 'Name' })
    await expect(page.getByRole('combobox', { name: 'Sort by' })).toHaveCount(0)
    await expect(
        page
            .getByRole('cell', { name: 'Open', exact: true })
            .locator('.fi-badge'),
    ).toBeVisible()
    await expect(page.getByRole('button', { name: 'Status' })).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Previous' })).toBeDisabled()
    await checkAccessibility(page)

    const filters = page.getByRole('button', { name: /^Filters\b/ })
    await filters.click()
    const status = page.getByRole('combobox', { name: 'Status' })
    await status.selectOption('open')
    await page.getByRole('button', { name: 'Apply' }).click()
    await filters.click()
    await status.selectOption('closed')
    await page.keyboard.press('Escape')
    await expect(filters).toBeFocused()
    await expect(
        page.getByRole('button', { name: 'Remove filter Status: Open' }),
    ).toBeVisible()
    await page.getByRole('button', { name: 'Next' }).click()
    await expect(page.getByText('Elm')).toBeVisible()
    await sort.press('Enter')
    await expect(heading).toHaveAttribute('aria-sort', 'ascending')
    await expect(page.getByText('Oak')).toBeVisible()
    await sort.press('Space')
    await expect(heading).toHaveAttribute('aria-sort', 'descending')
    await sort.click()
    await expect(heading).not.toHaveAttribute('aria-sort')
    await page.getByRole('button', { name: 'Next' }).click()
    await expect(page.getByText('Elm')).toBeVisible()
    await page.getByLabel('Per page').selectOption('5')
    await expect(page.getByText('Oak')).toBeVisible()
    await expect(page.getByLabel('Per page')).toHaveValue('5')
    await page.getByRole('button', { name: 'Open record: Oak' }).press('Enter')
    await expect(page).toHaveURL(/#project$/)

    const selection = {
        filters: { status: 'open' },
        page: 1,
        perPage: 1,
        sort: null,
        direction: 'asc',
    }
    expect(calls.map((call) => call.arguments)).toEqual([
        selection,
        { ...selection, page: 2 },
        { ...selection, sort: 'name' },
        { ...selection, sort: 'name', direction: 'desc' },
        selection,
        { ...selection, page: 2 },
        { ...selection, perPage: 5 },
        { ...selection, perPage: 5, key: '9007199254740993' },
    ])
    expect(calls.at(-1)).toMatchObject({
        component: 'projects',
        method: 'openRecord',
        state: {},
    })
})

const groups = [
    { id: 'status', label: 'Status' },
    { id: 'owner.name', label: 'Owner' },
]

test('grouping resets the page, retains selection and keeps an explicit clear through reads and actions', async (context) => {
    const calls = []
    const action = {
        type: 'button',
        key: 'projects.recordActions-31.archive',
        props: {
            label: 'Archive',
            action: { method: 'action', writing: true },
        },
    }
    const schema = [
        {
            type: 'slot',
            props: { slot: 'toolbarActions' },
            schema: [
                {
                    ...action,
                    key: 'projects.toolbarActions.archive',
                    props: {
                        ...action.props,
                        label: 'Archive selected',
                        bulk: true,
                    },
                },
            ],
        },
    ]
    const props = ({
        grouping = 'status',
        groupingDirection,
        page,
        sort,
        direction,
        filters,
    }) => ({
        ...table.props,
        groups,
        grouping,
        groupingDirection,
        page,
        sort,
        direction,
        appliedFilters: filters,
        recordSelection: { token: 'frozen', count: 1, all: false, excluded: 0 },
        recordActionsPosition: 'before_cells',
        records: [
            {
                ...record(String(page), page === 1 ? 'Oak' : 'Elm', 'open'),
                selected: page === 1,
                recordActions: [action],
                group: grouping
                    ? { id: grouping, key: 'open', title: 'Open' }
                    : undefined,
            },
        ],
    })
    const selection = {
        page: 2,
        sort: 'name',
        direction: 'desc',
        filters: { status: 'open' },
        groupingDirection: 'asc',
    }
    const page = await schemaPage(
        context,
        [
            {
                ...table,
                props: props(selection),
                schema,
                columnSpan: { default: 'full' },
            },
        ],
        (request) => {
            calls.push(request)
            if (request.method === 'openRecord') return { result: '#project' }
            if (request.method === 'action') return { result: null }
            return { result: props(request.arguments) }
        },
    )
    const groupBy = page.getByRole('combobox', { name: 'Group by' })
    const direction = page.getByRole('combobox', { name: 'Group direction' })
    await expect(groupBy).toHaveText('Status')
    await expect(
        page.getByRole('button', { name: 'Group', exact: true }),
    ).toHaveCount(0)
    await expect(page.locator('.fi-ta-group-header-cell')).toHaveAttribute(
        'colspan',
        '4',
    )
    await direction.click()
    await page.getByRole('option', { name: 'Descending' }).click()
    await expect(direction).toHaveText('Descending')
    await expect(
        page.getByRole('checkbox', { name: 'Select record 1' }),
    ).toBeChecked()
    expect(calls[0].arguments).toEqual({
        ...selection,
        page: 1,
        perPage: 1,
        grouping: 'status',
        groupingDirection: 'desc',
        selection: 'frozen',
    })
    await page.getByRole('button', { name: 'Next' }).click()
    await expect(page.getByText('Elm')).toBeVisible()
    await groupBy.click()
    await page.getByRole('option', { name: 'No grouping' }).click()
    await expect(groupBy).toHaveText('No grouping')
    await expect(direction).toHaveCount(0)
    await expect(page.locator('.fi-ta-group-header-row')).toHaveCount(0)
    await page.getByRole('button', { name: 'Next' }).click()
    await expect(page.getByText('Elm')).toBeVisible()
    await page.getByRole('button', { name: 'Name', exact: true }).click()
    await expect(page.getByText('Oak')).toBeVisible()
    await page.getByRole('button', { name: 'Filters 1', exact: true }).click()
    await page.getByLabel('Project name').fill('Oak')
    await page.getByRole('button', { name: 'Apply' }).click()
    await page.getByRole('button', { name: 'Archive for Oak (1)' }).click()
    await expect.poll(() => calls.length).toBe(8)
    await page.getByRole('button', { name: 'Open record: Oak' }).click()
    await expect(page).toHaveURL(/#project$/)
    expect(calls.slice(2).map(({ method }) => method)).toEqual([
        'getRecords',
        'getRecords',
        'getRecords',
        'getRecords',
        'action',
        'getRecords',
        'openRecord',
    ])
    expect(
        calls.slice(2).map((call) => (call.table ?? call.arguments).page),
    ).toEqual([1, 2, 1, 1, 1, 1, 1])
    for (const call of calls.slice(2)) {
        const input = call.table ?? call.arguments
        expect(input.grouping).toBe('')
        expect(input).not.toHaveProperty('groupingDirection')
        if (!call.table) expect(input.selection).toBe('frozen')
    }
})

test('grouping collapses by ID and nullable key, not title, without requesting rows', async (context) => {
    const calls = []
    const props = (grouping) => ({
        ...table.props,
        stackedOnMobile: true,
        filters: [],
        paginationPageOptions: [],
        groups,
        grouping,
        groupingDirection: 'asc',
        collapsible: true,
        collapsedGroupsByDefault: true,
        titlePrefixedWithLabel: grouping === 'owner.name' ? false : undefined,
        records: ['Oak', 'Elm', 'Ash'].map((name, index) => ({
            ...record(String(index), name, 'open'),
            group: {
                id: grouping,
                key: index === 2 ? 'null' : null,
                title: index === 1 ? 'Same key' : 'Shared title',
                description: index === 0 ? 'Unassigned' : undefined,
            },
        })),
    })
    const page = await schemaPage(
        context,
        [{ ...table, props: props('status'), columnSpan: { default: 'full' } }],
        (request) => {
            calls.push(request.arguments)
            return { result: props(request.arguments.grouping) }
        },
    )
    const headings = page.getByRole('button', { name: 'Status: Shared title' })
    await expect(headings).toHaveCount(2)
    await expect(headings.first()).toHaveAttribute('aria-expanded', 'false')
    await expect(page.getByText('Unassigned')).toBeVisible()
    await expect(page.getByText('Oak')).toBeHidden()
    await headings.first().press('Space')
    await expect(headings.first()).toHaveAttribute('aria-expanded', 'true')
    await expect(page.getByText('Oak')).toBeVisible()
    await expect(page.getByText('Elm')).toBeVisible()
    await expect(page.getByText('Ash')).toBeHidden()
    await headings.last().press('Enter')
    await expect(page.getByText('Ash')).toBeVisible()
    await headings.last().press('Enter')
    expect(calls).toEqual([])
    await checkAccessibility(page)
    await page.setViewportSize({ width: 390, height: 844 })
    await expect(page.getByText('Oak')).toBeVisible()
    await expect(page.getByText('Ash')).toBeHidden()
    await headings.first().click()
    await expect(page.getByText('Elm')).toBeHidden()
    await headings.last().click()
    await expect(page.getByText('Ash')).toBeVisible()
    await checkAccessibility(page)
    await page.setViewportSize({ width: 1100, height: 844 })
    await expect(page.getByText('Ash')).toBeVisible()
    await headings.first().click()
    const groupBy = page.getByRole('combobox', { name: 'Group by' })
    await groupBy.click()
    await page.getByRole('option', { name: 'Owner' }).click()
    await expect(page.locator('.fi-ta-group-heading')).toHaveText([
        'Shared title',
        'Shared title',
    ])
    await expect(page.getByText('Oak')).toBeHidden()
    expect(calls[0]).toMatchObject({
        grouping: 'owner.name',
        groupingDirection: 'asc',
    })
})

test('grouping uses a mobile dropdown and honors fixed and customized settings', async (context) => {
    const props = {
        ...table.props,
        filters: [],
        groups,
        grouping: 'status',
        groupingDirection: 'asc',
        records: [
            {
                ...table.props.records[0],
                group: { id: 'status', key: 'open', title: 'Open' },
            },
        ],
    }
    const page = await schemaPage(
        context,
        [
            { ...table, props, columnSpan: { default: 'full' } },
            {
                ...table,
                key: 'custom',
                props: {
                    ...props,
                    groupingSettingsInDropdownOnDesktop: true,
                    groupingDirectionSettingHidden: true,
                    groupRecordsTriggerAction: {
                        label: 'Group projects',
                        trigger: 'button',
                        badge: 2,
                        tooltip: 'Change grouping',
                    },
                },
                columnSpan: { default: 'full' },
            },
            {
                ...table,
                key: 'fixed',
                props: { ...props, groupingSettingsHidden: true },
            },
        ],
        ({ arguments: selection }) => ({
            result: {
                ...props,
                groupingDirection: selection.groupingDirection,
            },
        }),
        (page) =>
            page.addInitScript(() => {
                window.exampleLocalization = {
                    locale: 'ar',
                    direction: 'rtl',
                    translations: {
                        'filament-tables::table.actions.group.label': 'مجموعة',
                        'filament-tables::table.grouping.fields.group.label':
                            'تجميع حسب',
                        'filament-tables::table.grouping.fields.group.options.none':
                            'بدون تجميع',
                        'filament-tables::table.grouping.fields.direction.label':
                            'اتجاه التجميع',
                        'filament-tables::table.grouping.fields.direction.options.asc':
                            'تصاعدي',
                        'filament-tables::table.grouping.fields.direction.options.desc':
                            'تنازلي',
                    },
                }
            }),
    )
    const tables = page.locator('.fi-ta')
    await expect(tables.last().locator('.fi-ta-header-toolbar')).toHaveCount(0)
    await expect(tables.last().locator('.fi-ta-group-heading')).toHaveText(
        'Status: Open',
    )
    await expect(
        tables.last().locator('.fi-ta-group-header button'),
    ).toHaveCount(0)
    const custom = page.getByRole('button', { name: 'Group projects 2' })
    await custom.press('Enter')
    const dialog = page.getByRole('dialog')
    await expect(
        dialog.getByRole('combobox', { name: 'تجميع حسب' }),
    ).toBeVisible()
    await expect(
        dialog.getByRole('combobox', { name: 'اتجاه التجميع' }),
    ).toHaveCount(0)
    await page.keyboard.press('Escape')
    await expect(custom).toBeFocused()
    await page.setViewportSize({ width: 390, height: 844 })
    await page.evaluate(() => {
        document.documentElement.dir = 'rtl'
    })
    const trigger = page.getByRole('button', { name: 'مجموعة', exact: true })
    await expect(page.getByRole('combobox', { name: 'تجميع حسب' })).toHaveCount(
        0,
    )
    await trigger.press('Enter')
    const direction = dialog.getByRole('combobox', { name: 'اتجاه التجميع' })
    await expect(direction).toHaveText('تصاعدي')
    await direction.click()
    await page.getByRole('option', { name: 'تنازلي' }).click()
    await expect(direction).toHaveText('تنازلي')
    await page.keyboard.press('Escape')
    await expect(trigger).toBeFocused()
})

test('named sorts share the displayed order with column headers and reset the page without clearing filters', async (context) => {
    const calls = []
    const props = {
        ...table.props,
        sorts: [{ name: 'lastActivity', label: 'Last activity' }],
        appliedFilters: { status: 'open' },
        page: 2,
    }
    const page = await schemaPage(context, [{ ...table, props }], (request) => {
        calls.push(request.arguments)
        const { page, sort, direction } = request.arguments
        return { result: { ...props, page, sort, direction } }
    })
    const sort = page.getByRole('combobox', { name: 'Sort by' })
    const direction = page.getByRole('combobox', { name: 'Sort direction' })
    const heading = page.getByRole('columnheader', { name: 'Name' })
    await expect(sort).toHaveText('Default')
    await expect(direction).toHaveCount(0)
    await sort.press('Enter')
    const options = page.getByRole('listbox').getByRole('option')
    await expect(options).toHaveCount(3)
    await expect(options.first()).toHaveAccessibleName('Default')
    await expect(options.nth(1)).toHaveAccessibleName('Last activity')
    await expect(options.last()).toHaveAccessibleName('Name')
    await page.keyboard.press('ArrowDown')
    await page.keyboard.press('Enter')
    await expect(sort).toHaveText('Last activity')
    await expect(direction).toHaveText('Ascending')
    await expect(heading).not.toHaveAttribute('aria-sort')
    await direction.click()
    await page.getByRole('option', { name: 'Descending' }).click()
    await expect(direction).toHaveText('Descending')
    await checkAccessibility(page)

    await sort.click()
    await page.getByRole('option', { name: 'Name' }).click()
    await expect(heading).toHaveAttribute('aria-sort', 'descending')
    await heading.getByRole('button').click()
    await expect(sort).toHaveText('Default')
    await heading.getByRole('button').click()
    await expect(sort).toHaveText('Name')
    await expect(direction).toHaveText('Ascending')
    await sort.click()
    await page.getByRole('option', { name: 'Default' }).click()
    await expect(direction).toHaveCount(0)
    await expect(heading).not.toHaveAttribute('aria-sort')

    const selection = {
        filters: { status: 'open' },
        page: 1,
        perPage: 1,
        sort: null,
        direction: 'asc',
    }
    expect(calls).toEqual([
        { ...selection, sort: 'lastActivity' },
        { ...selection, sort: 'lastActivity', direction: 'desc' },
        { ...selection, sort: 'name', direction: 'desc' },
        selection,
        { ...selection, sort: 'name' },
        selection,
    ])
})

test('a table without filters shows its initial named sort without submitting it with the form', async (context) => {
    const props = {
        ...table.props,
        filters: [],
        sorts: [{ name: 'lastActivity', label: 'Last activity' }],
        sort: 'lastActivity',
        direction: 'desc',
    }
    const page = await schemaPage(context, [
        {
            type: 'form',
            key: 'settings',
            props: { state: {} },
            schema: [{ ...table, key: 'settings.projects', props }],
        },
    ])
    await expect(page.getByRole('combobox', { name: 'Sort by' })).toHaveText(
        'Last activity',
    )
    await expect(
        page.getByRole('combobox', { name: 'Sort direction' }),
    ).toHaveText('Descending')
    await expect(page.getByRole('button', { name: 'Filters' })).toHaveCount(0)
    expect(
        await page.locator('form').evaluate((form) => [...new FormData(form)]),
    ).toEqual([])
})

for (const layout of ['dropdown', 'modal', 'slide-over']) {
    test(`a closed ${layout} filter drops a draft choice that the next page no longer offers`, async (context) => {
        const [status, name] = table.props.filters
        const props = {
            ...table.props,
            filtersLayout: layout === 'dropdown' ? 'dropdown' : 'modal',
            ...(layout === 'slide-over' && {
                filtersTriggerAction: {
                    props: { label: 'Filters' },
                    modal: { props: { slideOver: true } },
                },
            }),
        }
        const page = await schemaPage(context, [{ ...table, props }], () => ({
            result: {
                ...props,
                page: 2,
                filters: [
                    {
                        ...status,
                        props: {
                            ...status.props,
                            options: [status.props.options[0]],
                        },
                    },
                    name,
                ],
            },
        }))
        const filters = page.getByRole('button', { name: /^Filters\b/ })
        const choice = page.getByRole('combobox', { name: 'Status' })
        await filters.click()
        await choice.selectOption('closed')
        await page.keyboard.press('Escape')
        await expect(choice).toBeHidden()
        await page.getByRole('button', { name: 'Next' }).click()
        await expect(
            page.getByText('Showing 2 to 2 of 3 results'),
        ).toBeVisible()
        await filters.click()
        await expect(choice).toHaveValue('')
    })
}

test('removing a filter keeps other applied filters separate from draft edits', async (context) => {
    const calls = []
    const page = await schemaPage(
        context,
        [table],
        ({ arguments: selection }) => {
            calls.push(selection.filters)
            return { result: table.props }
        },
    )
    const filters = page.getByRole('button', { name: /^Filters\b/ })
    const name = page.getByRole('textbox', { name: 'Project name' })
    const status = page.getByRole('combobox', { name: 'Status' })
    await filters.click()
    await status.selectOption('open')
    await name.fill('Oak')
    await page.getByRole('button', { name: 'Apply filters' }).click()
    await filters.click()
    await name.fill('Elm')
    await name.press('Escape')
    const remove = page.getByRole('button', {
        name: 'Remove filter Status: Open',
    })
    await remove.press('Enter')
    await expect(remove).toHaveCount(0)
    await expect(filters).toBeFocused()
    expect(calls).toEqual([{ status: 'open', name: 'Oak' }, { name: 'Oak' }])
    await filters.click()
    await expect(status).toHaveValue('')
    await expect(name).toHaveValue('Elm')
})

test('only rows with an accessible view page offer keyboard navigation', async (context) => {
    const props = {
        ...table.props,
        hasRecordUrl: false,
        records: [
            record('7', 'Oak', 'closed'),
            { ...record('8', 'Elm', 'open'), hasRecordUrl: true },
        ],
    }
    const page = await schemaPage(
        context,
        [{ ...table, props }],
        (request) => ({
            result: `#${request.arguments.key}`,
        }),
    )
    await expect(
        page.getByRole('button', { name: /Open record:/ }),
    ).toHaveCount(1)
    await page.getByRole('button', { name: /Open record: Elm/ }).press('Enter')
    await expect(page).toHaveURL('http://filament.test/#8')
})

test('a failed read keeps the last page usable and unsafe record URLs never navigate', async (context) => {
    const page = await schemaPage(context, [table], (request) => {
        if (request.method === 'openRecord')
            return { result: 'javascript:location.hash="unsafe"' }
        const { page } = request.arguments
        return {
            result: {
                ...table.props,
                total: 1,
                records: page === 1 ? table.props.records : [],
                page,
            },
        }
    })
    const pending = Promise.withResolvers()
    await page.route(
        'http://filament.test/',
        (route) => pending.resolve(route),
        { times: 1 },
    )
    const next = page.getByRole('button', { name: 'Next' })
    await next.click()
    await expect(page.locator('[aria-busy=true]')).toContainText('Oak')
    await expect(next).toBeDisabled()
    await expect(page.getByRole('button', { name: 'Filters' })).toBeDisabled()
    await (await pending.promise).fulfill({ status: 422 })
    const notifications = page
        .getByRole('region', { name: 'Notifications' })
        .getByRole('listitem')
    await expect(notifications).toHaveText([
        'Could not load records. Try again.',
    ])
    await expect(next).toBeEnabled()
    await next.click()
    await expect(page.getByText('No matching projects')).toBeVisible()
    await expect(notifications).toHaveCount(1)
    await page.getByRole('button', { name: 'Previous' }).click()
    await page.getByRole('row').filter({ hasText: 'Oak' }).click()
    await expect(
        notifications.filter({ hasText: 'Could not open this record' }),
    ).toHaveCount(1)
    await expect(page).toHaveURL('http://filament.test/')
})

test('independent tables fit narrow RTL pages and expose only the controls the server supplied', async (context) => {
    const select = table.props.filters[0]
    const recent = {
        type: 'table',
        key: 'settings.recent',
        props: {
            ...table.props,
            paginationPageOptions: [],
            hasRecordUrl: false,
            filters: [{ ...select, props: { ...select.props, native: false } }],
            columns: table.props.columns.map((column) => ({
                ...column,
                sortable: false,
            })),
            records: [
                record('p7', false, 'open'),
                record('p8', 0, 'closed'),
                record('p9', null, 'closed'),
            ],
        },
    }
    const page = await schemaPage(context, [
        {
            type: 'form',
            key: 'settings',
            props: { state: {} },
            schema: [table, recent],
        },
    ])
    await page.setViewportSize({ width: 320, height: 700 })
    await page.evaluate(() => {
        document.documentElement.dir = 'rtl'
    })
    const tables = page.locator('.fi-ta')
    await expect(tables.last().getByRole('navigation')).toHaveCount(0)
    await expect(
        tables.last().getByRole('table').getByRole('button'),
    ).toHaveCount(0)
    await expect(tables.last().locator('tbody td:first-child')).toHaveText([
        'false',
        '0',
        '',
    ])
    await tables.last().getByRole('button', { name: 'Filters' }).click()
    await tables.last().getByRole('combobox', { name: 'Status' }).click()
    await page
        .getByRole('listbox')
        .getByRole('option', { name: 'Closed' })
        .click()
    await expect(
        tables.last().getByRole('combobox', { name: 'Status' }),
    ).toHaveText('Closed')
    await page.keyboard.press('Escape')
    await tables.first().getByRole('button', { name: 'Filters' }).click()
    await expect(tables.first().getByLabel('Status')).toHaveValue('')
    expect(
        await page.locator('form').evaluate((form) => [...new FormData(form)]),
    ).toEqual([])
    expect(
        await page.evaluate(() => document.documentElement.scrollWidth),
    ).toBe(320)
})

const ledgerColumns = [
    { name: 'name', label: 'Name', sortable: false },
    { name: 'owner', label: 'Owner', sortable: false, visibleFrom: '2xl' },
    { name: 'status', label: 'Status', sortable: false },
    { name: 'amount', label: 'Amount', sortable: false },
]
const ledgerRecord = (key, name, amount, group) => ({
    key,
    cells: [
        { type: 'text-column', props: { state: name } },
        { type: 'text-column', props: { state: 'Ada' } },
        { type: 'text-column', props: { state: 'open' } },
        { type: 'text-column', props: { state: amount } },
    ],
    ...(group && { group }),
})
const amountSummary = (heading, sum, extra = {}) => ({
    heading,
    columns: {
        amount: [{ label: 'Sum', state: String(sum) }, { range: ['10', '30'] }],
        ...extra,
    },
})
const ledger = (props = {}, schema = []) => ({
    type: 'table',
    key: 'ledger',
    props: {
        columns: ledgerColumns,
        records: [ledgerRecord('1', 'Oak', 10), ledgerRecord('2', 'Pine', 30)],
        filters: [],
        page: 1,
        perPage: 2,
        total: 4,
        paginationPageOptions: [2],
        sort: null,
        direction: 'asc',
        hasRecordUrl: false,
        summaries: {
            page: amountSummary('This page', 40),
            all: amountSummary('All records', 100),
        },
        ...props,
    },
    schema: [
        {
            type: 'slot',
            props: { slot: 'emptyState' },
            schema: [
                {
                    type: 'empty-state',
                    props: {
                        heading: 'No matching records',
                        contained: false,
                    },
                },
            ],
        },
        ...schema,
    ],
})
const groupedLedger = (props = {}) =>
    ledger({
        records: [
            ledgerRecord('1', 'Oak', 10, {
                id: 'status',
                key: 'open',
                title: 'Same',
            }),
            ledgerRecord('2', 'Pine', 30, {
                id: 'status',
                key: 'closed',
                title: 'Same',
            }),
        ],
        groups: [{ id: 'status', label: 'Status' }],
        grouping: 'status',
        collapsible: true,
        summaries: { all: amountSummary('Summary', 40) },
        groupSummaries: [
            { id: 'status', key: 'closed', ...amountSummary('Closed sum', 30) },
            { id: 'owner', key: 'open', ...amountSummary('Decoy', 99) },
            { id: 'status', key: 'open', ...amountSummary('Open sum', 10) },
        ],
        ...props,
    })

async function expectSameColumn(header, cell, edge = 'left') {
    const [from, to] = [await header.boundingBox(), await cell.boundingBox()]
    const position = (box) => (edge === 'left' ? box.x : box.x + box.width)
    expect(Math.abs(position(from) - position(to))).toBeLessThan(1)
}

test('table summaries line up under their visible columns with the heading as a row header', async (context) => {
    const records = ledger().props.records.map((record) => ({
        ...record,
        recordActions: [
            {
                type: 'button',
                key: `review-${record.key}`,
                props: { label: 'Review', url: '#review' },
            },
        ],
    }))
    const component = ledger(
        { records, recordActionsPosition: 'before_columns' },
        [
            {
                type: 'slot',
                props: { slot: 'toolbarActions' },
                schema: [
                    {
                        type: 'button',
                        key: 'archive',
                        props: {
                            label: 'Archive',
                            bulk: true,
                            action: { method: 'action', writing: true },
                        },
                    },
                ],
            },
        ],
    )
    const page = await schemaPage(context, [component], () => ({
        result: component.props,
    }))
    const rows = page.locator('tfoot > .fi-ta-summary-row')
    await expect(rows).toHaveCount(2)
    const heading = rows.first().getByRole('rowheader', { name: 'This page' })
    await expect(heading).toHaveClass(/fi-ta-summary-row-heading-cell/)
    await expect(heading).toHaveAttribute('scope', 'row')
    await expect(heading).toHaveAttribute('colspan', '2')
    await expect(
        rows.nth(1).getByRole('rowheader', { name: 'All records' }),
    ).toBeVisible()
    await expect(page.getByRole('columnheader', { name: 'Owner' })).toHaveCount(
        0,
    )
    const amount = page.getByRole('columnheader', { name: 'Amount' })
    const sum = rows.first().locator('td').filter({ hasText: 'Sum' })
    await expect(sum).toContainText('40')
    await expectSameColumn(amount, sum)
    await expect(rows.first().locator('.fi-ta-range-summary')).toHaveText(
        '10 - 30',
    )
    await expect(rows.first().locator('.fi-ta-range-summary bdi')).toHaveText([
        '10',
        '30',
    ])

    const spans = () =>
        page.evaluate(() =>
            [
                document.querySelector('thead > tr'),
                ...document.querySelectorAll('tfoot > tr'),
            ].map((row) =>
                [...row.children].reduce(
                    (total, cell) => total + cell.colSpan,
                    0,
                ),
            ),
        )
    expect(await spans()).toEqual([5, 5, 5])

    await page.setViewportSize({ width: 1600, height: 900 })
    await expect(
        page.getByRole('columnheader', { name: 'Owner' }),
    ).toBeVisible()
    await expect(heading).toHaveAttribute('colspan', '3')
    expect(await spans()).toEqual([6, 6, 6])
    await expectSameColumn(amount, sum)
    await checkAccessibility(page)
})

test('table summaries match groups by ID and key, not title, and hide with a collapsed group', async (context) => {
    const component = groupedLedger()
    const page = await schemaPage(context, [component], () => ({
        result: component.props,
    }))
    const groups = page.locator('tbody.fi-ta-records')
    await expect(groups).toHaveCount(2)
    await expect(
        groups.nth(0).getByRole('rowheader', { name: 'Open sum' }),
    ).toBeVisible()
    await expect(
        groups.nth(1).getByRole('rowheader', { name: 'Closed sum' }),
    ).toBeVisible()
    await expect(page.getByText('Decoy')).toHaveCount(0)
    await expectSameColumn(
        page.getByRole('columnheader', { name: 'Amount' }),
        groups
            .nth(1)
            .locator('.fi-ta-summary-row td')
            .filter({ hasText: '30' }),
    )

    const toggle = page.getByRole('button', { name: 'Status: Same' }).first()
    await toggle.click()
    await expect(page.getByRole('rowheader', { name: 'Open sum' })).toBeHidden()
    await expect(page.getByText('Oak')).toBeHidden()
    await expect(
        page.getByRole('rowheader', { name: 'Closed sum' }),
    ).toBeVisible()
    await toggle.click()
    await expect(
        page.getByRole('rowheader', { name: 'Open sum' }),
    ).toBeVisible()
})

test('table summaries in group headers stay visible while collapsed, falling back to the row after the header', async (context) => {
    const component = groupedLedger({ summariesInHeader: true })
    component.props.groupSummaries[0] = {
        id: 'status',
        key: 'closed',
        ...amountSummary('Closed sum', 30, {
            name: [{ label: 'Count', state: '1' }],
        }),
    }
    const page = await schemaPage(context, [component], () => ({
        result: component.props,
    }))
    const groups = page.locator('tbody.fi-ta-records')
    const header = groups.nth(0).locator('.fi-ta-group-header-row')
    await expect(header.locator('th')).toHaveAttribute('colspan', '2')
    const cell = header
        .locator('.fi-ta-group-header-summary-cell')
        .filter({ hasText: 'Sum' })
    await expect(cell).toContainText('10')
    await expectSameColumn(
        page.getByRole('columnheader', { name: 'Amount' }),
        cell,
    )
    await expect(groups.nth(0).locator('.fi-ta-summary-row')).toHaveCount(0)
    await expect(page.getByText('Open sum')).toHaveCount(0)

    await page.getByRole('button', { name: 'Status: Same' }).first().click()
    await expect(page.getByText('Oak')).toBeHidden()
    await expect(cell).toBeVisible()

    // The first column has a summary, so the title keeps the whole header row.
    await expect(
        groups.nth(1).locator('.fi-ta-group-header-summary-cell'),
    ).toHaveCount(0)
    const fallback = groups
        .nth(1)
        .getByRole('rowheader', { name: /Closed sum/ })
    await expect(fallback).toContainText('Count')
    await expect(groups.nth(1).locator(':scope > tr')).toHaveClass([
        /fi-ta-group-header-row/,
        /fi-ta-summary-row/,
        /fi-ta-row/,
    ])
    await page.getByRole('button', { name: 'Status: Same' }).nth(1).click()
    await expect(page.getByText('Pine')).toBeHidden()
    await expect(fallback).toBeVisible()
})

test('table summaries show only group rows for `groupsOnly()` without the empty state', async (context) => {
    const component = ledger({
        records: [],
        groups: [{ id: 'status', label: 'Status' }],
        grouping: 'status',
        groupsOnly: true,
        summaries: { all: amountSummary('Summary', 40) },
        groupSummaries: [
            { id: 'status', key: 'open', ...amountSummary('Open', 10) },
            { id: 'status', key: 'closed', ...amountSummary('Closed', 30) },
        ],
    })
    const page = await schemaPage(context, [component], () => ({
        result: component.props,
    }))
    await expect(
        page.locator('tbody').getByRole('rowheader', { name: 'Open' }),
    ).toBeVisible()
    await expect(
        page.locator('tbody').getByRole('rowheader', { name: 'Closed' }),
    ).toBeVisible()
    await expect(
        page.locator('tfoot').getByRole('rowheader', { name: 'Summary' }),
    ).toBeVisible()
    await expect(page.getByText('No matching records')).toHaveCount(0)
    await expect(page.locator('.fi-ta-empty-state')).toHaveCount(0)
})

test('table summaries are hidden while reordering records', async (context) => {
    const component = groupedLedger({
        reordering: true,
        reorderToken: 'window',
        reorderRecordsTriggerAction: {
            type: 'button',
            key: 'finish',
            props: { label: 'Done', trigger: 'button', icon: null },
        },
        summariesInHeader: undefined,
    })
    const page = await schemaPage(context, [component], () => ({
        result: component.props,
    }))
    await expect(page.getByText('Oak')).toBeVisible()
    await expect(page.locator('.fi-ta-summary-row')).toHaveCount(0)
    await expect(page.locator('.fi-ta-summary-table')).toHaveCount(0)
})

test('table summaries render sanitized HTML, Markdown and localized numbers like text entries', async (context) => {
    const component = ledger({
        summaries: {
            all: {
                heading: 'Summary',
                columns: {
                    status: [
                        {
                            label: 'Health',
                            state: '<em>On track</em><img src="x" onerror="window.hacked = true">',
                            html: true,
                        },
                    ],
                    amount: [
                        {
                            label: 'Sum',
                            state: { html: '<strong>40</strong>', plain: '40' },
                        },
                        {
                            label: 'Note',
                            state: '**12** open',
                            html: true,
                            markdown: true,
                        },
                        { label: 'Hidden', labelHidden: true, state: '7' },
                        { label: 'Empty', state: null },
                        {
                            label: 'Total',
                            state: '1234.50',
                            numberLocale: 'de',
                            currency: 'GBP',
                        },
                        {
                            label: 'Spread',
                            range: ['1234.5', '98765.5'],
                            numberLocale: 'de',
                        },
                        {
                            label: 'About',
                            state: '1234.50',
                            numberLocale: 'de',
                            currency: 'GBP',
                            prefix: '~',
                            suffix: ' net',
                        },
                    ],
                },
            },
        },
    })
    const page = await schemaPage(context, [component], () => ({
        result: component.props,
    }))
    const row = page.locator('tfoot > .fi-ta-summary-row')
    await expect(row.locator('em')).toHaveText('On track')
    await expect(row.locator('img')).toHaveCount(0)
    await expect(row.locator('strong')).toHaveText(['40', '12'])
    await expect(row.getByText('Hidden')).toHaveClass(/fi-sr-only/)
    await expect(
        row.locator('.fi-ta-text-summary').filter({ hasText: 'Empty' }),
    ).toHaveText('Empty')
    const [total, low, high] = await page.evaluate(() => [
        new Intl.NumberFormat('de', {
            style: 'currency',
            currency: 'GBP',
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        }).format(1234.5),
        new Intl.NumberFormat('de', {
            minimumFractionDigits: 1,
            maximumFractionDigits: 1,
        }).format(1234.5),
        new Intl.NumberFormat('de', {
            minimumFractionDigits: 1,
            maximumFractionDigits: 1,
        }).format(98765.5),
    ])
    await expect(
        row.locator('.fi-ta-text-summary').filter({ hasText: 'Total' }),
    ).toHaveText(`Total${total}`)
    // A prefix and suffix surround the localized amount.
    await expect(
        row.locator('.fi-ta-text-summary').filter({ hasText: 'About' }),
    ).toHaveText(`About~${total} net`)
    await expect(row.locator('.fi-ta-range-summary bdi')).toHaveText([
        low,
        high,
    ])
    expect(await page.evaluate(() => window.hacked)).toBeUndefined()
})

test('table summaries read right to left in the table and in the stacked list', async (context) => {
    const component = ledger({ stackedOnMobile: true })
    const page = await schemaPage(
        context,
        [component],
        () => ({ result: component.props }),
        (page) =>
            page.addInitScript(() => {
                window.exampleLocalization = {
                    locale: 'ar',
                    direction: 'rtl',
                    translations: {},
                }
            }),
    )
    const rows = page.locator('tfoot > .fi-ta-summary-row')
    const sum = rows.first().locator('td').filter({ hasText: 'Sum' })
    await expectSameColumn(
        page.getByRole('columnheader', { name: 'Amount' }),
        sum,
        'right',
    )
    const heading = rows.first().getByRole('rowheader', { name: 'This page' })
    const name = page.getByRole('columnheader', { name: 'Name' })
    await expectSameColumn(name, heading, 'right')
    const [from, to] = await rows
        .first()
        .locator('.fi-ta-range-summary bdi')
        .evaluateAll((endpoints) =>
            endpoints.map((endpoint) => endpoint.getBoundingClientRect().x),
        )
    expect(from).toBeGreaterThan(to)

    await page.setViewportSize({ width: 390, height: 844 })
    const summaries = page.locator('.fi-ta-summary-table')
    await expect(summaries).toBeVisible()
    await expect(page.locator('tfoot')).toHaveCount(0)
    await expect(
        summaries.getByRole('rowheader', { name: 'All records' }),
    ).toBeVisible()
    await expect(summaries.locator('.fi-ta-cell-label').first()).toHaveText(
        'Amount',
    )
    const tableBox = await page.locator('.fi-ta-stacked').boundingBox()
    const summaryBox = await summaries.boundingBox()
    expect(summaryBox.y).toBeGreaterThanOrEqual(tableBox.y + tableBox.height)
    expect(summaryBox.x).toBeGreaterThanOrEqual(0)
    expect(summaryBox.x + summaryBox.width).toBeLessThanOrEqual(390)
    await checkAccessibility(page)
})

test('a cell link or action replaces the row target for that cell and keeps both buttons reachable', async (context) => {
    const action = 'orders.recordActions-6f31.changeStatus'
    const text = (state, copyable = false) => ({
        type: 'text-column',
        props: { state, copyable },
    })
    const props = {
        ...table.props,
        columns: [
            { name: 'customer', label: 'Customer', sortable: false },
            { name: 'number', label: 'Number', sortable: false },
            { name: 'status', label: 'Status', sortable: false },
            { name: 'notes', label: 'Notes', sortable: false },
            { name: 'priority', label: 'Priority', sortable: false },
        ],
        records: [
            {
                key: 'o1',
                cells: [
                    text('Ada', true),
                    text('1001'),
                    text('Open', true),
                    text('Rush'),
                    text('High'),
                ],
                cellTargets: {
                    customer: { url: true, openUrlInNewTab: true },
                    status: {
                        action: {
                            type: 'button',
                            key: action,
                            props: {
                                label: 'Change status',
                                action: { method: 'action', writing: true },
                            },
                        },
                    },
                    notes: { clickDisabled: true },
                    priority: {
                        action: {
                            type: 'button',
                            key: 'orders.recordActions-6f31.escalate',
                            hidden: true,
                        },
                    },
                },
            },
            {
                key: 'o2',
                cells: [
                    text(null),
                    text('1002'),
                    text('Paid'),
                    text('None'),
                    text('Low'),
                ],
                cellTargets: { customer: { url: true } },
            },
        ],
        filters: [],
        total: 2,
        paginationPageOptions: [],
    }
    const calls = []
    const page = await schemaPage(
        context,
        [{ ...table, key: 'orders', props }],
        (request) => {
            calls.push([
                request.method,
                request.component,
                request.arguments?.column ?? request.table?.key,
            ])
            if (request.method === 'openRecord')
                return {
                    result: request.arguments.column ? '#customer' : '#order',
                }
            if (request.method === 'getRecords') return { result: props }
            return { result: 'Changed' }
        },
    )
    const row = page.getByRole('button', {
        name: 'Open record: Ada (o1)',
        exact: true,
    })
    const customer = page.getByRole('button', { name: 'Ada', exact: true })
    const status = page.getByRole('button', { name: 'Open', exact: true })
    await expect(customer.getByRole('button')).toHaveCount(0)
    await expect(status.getByRole('button')).toHaveCount(0)
    await expect(row).toBeEnabled()
    await row.focus()
    await page.keyboard.press('Tab')
    await expect(customer).toBeFocused()
    await page.keyboard.press('Tab')
    await expect(status).toBeFocused()

    await page.context().route('http://filament.test/', (route) =>
        route.fulfill({
            contentType: 'text/html',
            body: '<!doctype html><title>Customer</title>',
        }),
    )
    const [tab] = await Promise.all([
        page.waitForEvent('popup'),
        customer.click(),
    ])
    await expect.poll(() => tab.url()).toMatch(/#customer$/)
    expect(await tab.evaluate(() => window.opener)).toBeNull()
    await expect(page).not.toHaveURL(/#/)

    await status.click()
    await expect.poll(() => calls.length).toBe(3)
    await page.getByText('Rush').click()
    // A cell whose action is hidden for the record is plain text under the row's button.
    const plain = await page.getByText('High').boundingBox()
    await page.mouse.click(
        plain.x + plain.width / 2,
        plain.y + plain.height / 2,
    )
    await expect(page).toHaveURL(/#order$/)
    expect(calls).toEqual([
        ['openRecord', 'orders', 'customer'],
        ['action', action, 'o1'],
        ['getRecords', 'orders', undefined],
        ['openRecord', 'orders', undefined],
    ])
    await checkAccessibility(page)
})

test('a text column copies, describes and expands its values without opening the row, while its text and tooltips still open the row', async (context) => {
    const calls = []
    const invoices = {
        ...table,
        props: {
            ...table.props,
            columns: [
                { name: 'number', label: 'Invoice', sortable: false },
                { name: 'due_at', label: 'Due', sortable: false },
                { name: 'items', label: 'Items', sortable: false },
                { name: 'notes', label: 'Notes', sortable: false },
            ],
            records: [
                {
                    key: '42',
                    cells: [
                        {
                            type: 'text-column',
                            props: {
                                state: 'INV-42',
                                copyable: true,
                                copyMessage: 'Number copied',
                                descriptionAbove: 'Customer',
                                descriptionBelow: 'Northwind Traders',
                            },
                        },
                        {
                            type: 'text-column',
                            props: {
                                state: 'in 3 days',
                                tooltip: 'Jan 3, 2027',
                            },
                        },
                        {
                            type: 'text-column',
                            props: {
                                state: null,
                                items: [
                                    { state: 'Design' },
                                    { state: 'Hosting' },
                                    { state: 'Support' },
                                ],
                                bulleted: true,
                                limitList: 1,
                            },
                        },
                        {
                            type: 'text-column',
                            props: { state: null, placeholder: 'No notes' },
                        },
                    ],
                },
            ],
            total: 1,
        },
    }
    const page = await schemaPage(
        context,
        [invoices],
        (request) => {
            calls.push(request.method)
            if (request.method === 'openRecord') return { result: '#invoice' }
            return { result: invoices.props }
        },
        // The page isn't a secure context, so a stand-in clipboard records the copied text.
        (page) =>
            page.addInitScript(() => {
                Object.defineProperty(window, 'isSecureContext', {
                    value: true,
                })
                Object.defineProperty(navigator, 'clipboard', {
                    value: {
                        writeText: async (text) => {
                            window.copiedText = text
                        },
                    },
                })
            }),
    )
    const row = page.getByRole('row', { name: /INV-42/ })
    await expect(row.getByText('Customer')).toBeVisible()
    await expect(row.getByText('Northwind Traders')).toBeVisible()
    const above = await row.getByText('Customer').boundingBox()
    const value = await row
        .getByText('INV-42', { exact: true })
        .first()
        .boundingBox()
    expect(above.y).toBeLessThan(value.y)
    await expect(row.getByText('No notes')).toBeVisible()
    await expect(row.getByText('Hosting')).toBeHidden()

    await row.getByRole('button', { name: 'Copy INV-42' }).click()
    await expect(row.getByRole('status')).toHaveText('Number copied')
    expect(await page.evaluate(() => window.copiedText)).toBe('INV-42')
    await row.getByRole('button', { name: 'Show 2 more' }).click()
    await expect(row.getByText('Hosting')).toBeVisible()
    await row.getByText('in 3 days').hover()
    await expect(page.getByRole('tooltip')).toHaveText('Jan 3, 2027')
    expect(calls).not.toContain('openRecord')
    await checkAccessibility(page)

    // The row's link covers plain text, so a click there opens the row.
    const description = await row.getByText('Northwind Traders').boundingBox()
    await page.mouse.click(
        description.x + description.width / 2,
        description.y + description.height / 2,
    )
    await expect.poll(() => calls).toContain('openRecord')
    await expect(
        page.getByRole('button', { name: 'Open record: INV-42 (42)' }),
    ).toHaveCount(1)

    // A value with a tooltip sits above the row's link and opens the row itself.
    calls.length = 0
    await row.getByText('in 3 days').click()
    await expect.poll(() => calls).toContain('openRecord')
})

test('an icon column names each icon, tells false from empty and keeps row and cell clicks apart', async (context) => {
    const calls = []
    const icons = (items, props = {}) => ({
        type: 'icon-column',
        props: { items, ...props },
    })
    const tasks = {
        ...table,
        props: {
            ...table.props,
            columns: [
                { name: 'done', label: 'Done', sortable: false },
                { name: 'priority', label: 'Priority', sortable: false },
                {
                    name: 'checks',
                    label: 'Checks',
                    sortable: false,
                    alignment: 'center',
                },
                { name: 'archived', label: 'Archived', sortable: false },
                { name: 'reviewed', label: 'Reviewed', sortable: false },
            ],
            records: [
                {
                    key: '7',
                    cellTargets: { priority: { url: true } },
                    cells: [
                        icons([{ state: false, boolean: true }]),
                        icons([
                            {
                                state: 'High',
                                icon: 'heroicon-fire',
                                color: 'danger',
                                tooltip: 'Urgent',
                            },
                        ]),
                        icons(
                            [
                                { state: true, boolean: true },
                                {
                                    state: false,
                                    boolean: true,
                                    tooltip: 'Failed lint',
                                },
                            ],
                            { listWithLineBreaks: true },
                        ),
                        icons([], { placeholder: 'Never' }),
                        // A hidden false icon leaves the cell empty, without the placeholder.
                        icons([]),
                    ],
                },
            ],
            total: 1,
        },
    }
    const page = await schemaPage(context, [tasks], (request) => {
        calls.push([request.method, request.arguments?.column ?? null])
        if (request.method === 'openRecord') return { result: '#task' }
        return { result: tasks.props }
    })
    const row = page.getByRole('row', { name: /^Open record: No \(7\)/ })
    const cells = row.getByRole('cell')
    await expect(
        row.getByRole('button', { name: 'Open record: No (7)', exact: true }),
    ).toHaveCount(1)
    await expect(cells.nth(0).getByRole('img', { name: 'No' })).toBeVisible()
    await expect(cells.nth(3)).toHaveText('Never')
    await expect(cells.nth(4)).toHaveText('')

    // An icon is named by its tooltip, as in Classic, or else by its value.
    const passed = cells.nth(2).getByRole('img', { name: 'Yes' })
    const failed = cells.nth(2).getByRole('img', { name: 'Failed lint' })
    // Stacked icons keep their order down the cell, centered like the column.
    const passedBox = await passed.boundingBox()
    expect(passedBox.y).toBeLessThan((await failed.boundingBox()).y)
    const checksBox = await cells.nth(2).boundingBox()
    expect(
        Math.abs(
            passedBox.x +
                passedBox.width / 2 -
                (checksBox.x + checksBox.width / 2),
        ),
    ).toBeLessThan(2)

    // A linked cell's button reads the tooltip it can't show.
    const link = cells.nth(1).getByRole('button')
    await expect(link).toHaveAccessibleName('Urgent')
    await checkAccessibility(page)

    await failed.hover()
    await expect(page.getByRole('tooltip')).toHaveText('Failed lint')
    expect(calls).toEqual([])

    // An icon with a tooltip sits above the row's link and opens the row itself.
    await failed.click()
    await expect.poll(() => calls).toContainEqual(['openRecord', null])

    calls.length = 0
    await link.click()
    await expect.poll(() => calls).toContainEqual(['openRecord', 'priority'])
})

test('a color column paints only literal colors, copies without opening the row and leaves other clicks to the row or the cell', async (context) => {
    const calls = []
    const labels = {
        ...table,
        props: {
            ...table.props,
            columns: [
                { name: 'name', label: 'Name', sortable: false },
                { name: 'color', label: 'Color', sortable: false },
                { name: 'palette', label: 'Palette', sortable: false },
                { name: 'accent', label: 'Accent', sortable: false },
            ],
            records: [
                {
                    key: 'bug',
                    cells: [
                        { type: 'text-column', props: { state: 'Bug' } },
                        {
                            type: 'color-column',
                            props: {
                                state: '#ef4444',
                                copyable: true,
                                copyMessage: 'Color copied',
                                copyableState: '#EF4444',
                            },
                        },
                        {
                            type: 'color-column',
                            props: {
                                state: null,
                                wrap: true,
                                items: [
                                    { state: 'rgb(0 0 0)', tooltip: 'Ink' },
                                    { state: null },
                                    { state: 'red;position:fixed' },
                                    { state: 'notacolor' },
                                    { state: 'hsl(0 0% 100%)' },
                                ],
                            },
                        },
                        {
                            type: 'color-column',
                            props: {
                                state: null,
                                placeholder: 'No accent',
                                emptyTooltip: 'Choose an accent',
                            },
                        },
                    ],
                },
                {
                    key: 'idea',
                    cells: [
                        { type: 'text-column', props: { state: 'Idea' } },
                        {
                            type: 'color-column',
                            props: {
                                state: '#0ea5e9',
                                copyable: true,
                                copyMessage: 'Color copied',
                                tooltip: 'Sky',
                            },
                        },
                        {
                            type: 'color-column',
                            props: { state: 'oklch(70% 0.1 200)' },
                        },
                        { type: 'color-column', props: { state: null } },
                    ],
                    cellTargets: { color: { url: true } },
                },
            ],
            total: 2,
        },
    }
    const page = await schemaPage(
        context,
        [labels],
        (request) => {
            calls.push([request.method, request.arguments?.column ?? null])
            if (request.method === 'openRecord') return { result: '#label' }
            return { result: labels.props }
        },
        // The page isn't a secure context, so a stand-in clipboard records the copied text.
        (page) =>
            page.addInitScript(() => {
                Object.defineProperty(window, 'isSecureContext', {
                    value: true,
                })
                Object.defineProperty(navigator, 'clipboard', {
                    value: {
                        writeText: async (text) => {
                            window.copiedText = text
                        },
                    },
                })
            }),
    )
    const bug = page.getByRole('row', { name: /Bug/ })
    const palette = bug.getByRole('cell').nth(2)

    // Only literal colors are painted and named. A blank item keeps its place.
    await expect(palette.getByRole('img')).toHaveCount(2)
    await expect(palette.getByRole('img', { name: 'rgb(0 0 0)' })).toBeVisible()
    const swatches = palette.locator('.fi-ta-color-item')
    await expect(swatches).toHaveCount(5)
    expect(
        await swatches.evaluateAll((elements) =>
            elements.map((element) => element.style.backgroundColor),
        ),
    ).toEqual(['rgb(0, 0, 0)', '', '', '', 'rgb(255, 255, 255)'])

    await bug.getByRole('button', { name: 'Copy #ef4444' }).click()
    await expect(bug.getByRole('status')).toHaveText('Color copied')
    expect(await page.evaluate(() => window.copiedText)).toBe('#EF4444')
    await palette.getByRole('img', { name: 'rgb(0 0 0)' }).hover()
    await expect(page.getByRole('tooltip')).toHaveText('Ink')
    await bug.getByText('No accent').hover()
    await expect(page.getByRole('tooltip')).toHaveText('Choose an accent')
    expect(calls.map(([method]) => method)).not.toContain('openRecord')
    // Audit the resting row. The muted placeholder on a row's hover fill is a shared token question.
    await page.mouse.move(0, 0)
    await page.evaluate(() => document.activeElement?.blur())
    await checkAccessibility(page)

    // A swatch with a tooltip sits above the row's link and opens the row itself.
    await palette.getByRole('img', { name: 'rgb(0 0 0)' }).click()
    await expect.poll(() => calls).toContainEqual(['openRecord', null])

    // A plain swatch stays under the row's link.
    calls.length = 0
    const white = await swatches.nth(4).boundingBox()
    await page.mouse.click(
        white.x + white.width / 2,
        white.y + white.height / 2,
    )
    await expect.poll(() => calls).toContainEqual(['openRecord', null])

    // Inside the cell's own link, the swatch names the link and doesn't copy.
    calls.length = 0
    const idea = page.getByRole('row', { name: /Idea/ })
    await expect(idea.getByRole('button', { name: /Copy/ })).toHaveCount(0)
    await idea.getByRole('button', { name: '#0ea5e9' }).click()
    await expect.poll(() => calls).toContainEqual(['openRecord', 'color'])
    expect(await page.evaluate(() => window.copiedText)).toBe('#EF4444')
})

test('a color column first names its row by its colors, and a cell link keeps a name without a valid color', async (context) => {
    const swatches = {
        ...table,
        props: {
            ...table.props,
            columns: [
                { name: 'color', label: 'Color', sortable: false },
                { name: 'name', label: 'Name', sortable: false },
            ],
            records: [
                {
                    key: 'bug',
                    cells: [
                        {
                            type: 'color-column',
                            props: {
                                state: null,
                                items: [
                                    {
                                        state: '#ef4444',
                                        copyable: true,
                                        copyMessage: 'Copied',
                                    },
                                    { state: null },
                                    { state: 'rgb(0 0 0)' },
                                ],
                            },
                        },
                        { type: 'text-column', props: { state: 'Bug' } },
                    ],
                },
                {
                    key: 'legacy',
                    cells: [
                        {
                            type: 'color-column',
                            props: { state: 'brand-red' },
                        },
                        { type: 'text-column', props: { state: 'Legacy' } },
                    ],
                    cellTargets: { color: { url: true } },
                },
            ],
            total: 2,
        },
    }
    const page = await schemaPage(context, [swatches], () => ({
        result: swatches.props,
    }))

    await expect(
        page.getByRole('button', {
            name: 'Open record: #ef4444, rgb(0 0 0) (bug)',
            exact: true,
        }),
    ).toBeVisible()
    await expect(
        page.getByRole('button', { name: 'brand-red', exact: true }),
    ).toBeVisible()
    await checkAccessibility(page)
})

test('an image column loads images lazily, names each image and its remaining count, and keeps row and cell clicks apart', async (context) => {
    const calls = []
    const avatar = (name, extra = {}) => ({
        src: `data:image/svg+xml,${encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="80" height="80"><rect width="80" height="80" fill="#0e7490"/></svg>')}`,
        alt: name,
        ...extra,
    })
    const images = (items, props = {}) => ({
        type: 'image-column',
        props: { items, ...props },
    })
    const projects = {
        ...table,
        props: {
            ...table.props,
            columns: [
                { name: 'lead', label: 'Lead', sortable: false },
                { name: 'team', label: 'Team', sortable: false },
                { name: 'logo', label: 'Logo', sortable: false },
                { name: 'banner', label: 'Banner', sortable: false },
            ],
            records: [
                {
                    key: '7',
                    cellTargets: { logo: { url: true } },
                    cells: [
                        images([avatar('Ada', { tooltip: 'Ada Brooks' })], {
                            circular: true,
                        }),
                        images(
                            [
                                avatar('Ben'),
                                avatar('Cy', {
                                    extraImgAttributes: { loading: 'eager' },
                                }),
                            ],
                            {
                                circular: true,
                                stacked: true,
                                limitedRemainingCount: 2,
                                limitedRemainingTextTooltip: 'Dee, Eve',
                            },
                        ),
                        // A linked image can't show its tooltip, so the tooltip names it.
                        images([avatar('', { tooltip: 'Acme logo' })], {
                            square: true,
                        }),
                        images([], { placeholder: 'No banner' }),
                    ],
                },
                {
                    key: '8',
                    cellTargets: { logo: { url: true } },
                    cells: [
                        // None of the shown images could load, but the count of hidden ones stays.
                        images([], { limitedRemainingCount: 2 }),
                        images([], {
                            placeholder: 'No team',
                            emptyTooltip: 'Invite a team',
                        }),
                        // Without alt text or a tooltip, the column names the link.
                        images([avatar('')]),
                        images([]),
                    ],
                },
            ],
            total: 2,
        },
    }
    const page = await schemaPage(context, [projects], (request) => {
        calls.push([request.method, request.arguments?.column ?? null])
        if (request.method === 'openRecord') return { result: '#project' }
        return { result: projects.props }
    })
    // The first image's alt text names the row.
    const row = page.getByRole('row').nth(1)
    await expect(row).toHaveAccessibleName(/^Open record: Ada \(7\)/)
    const cells = row.getByRole('cell')
    const lead = cells.nth(0).getByRole('img', { name: 'Ada' })
    await expect(lead).toHaveAttribute('loading', 'lazy')
    await expect(cells.nth(1).getByRole('img', { name: 'Cy' })).toHaveAttribute(
        'loading',
        'eager',
    )
    const remaining = cells
        .nth(1)
        .getByRole('img', { name: '2 more images', exact: true })
    await expect(remaining).toHaveText('+2')
    await expect(cells.nth(3)).toHaveText('No banner')

    const link = cells.nth(2).getByRole('button')
    await expect(link).toHaveAccessibleName('Acme logo')
    await checkAccessibility(page)

    await remaining.hover()
    await expect(page.getByRole('tooltip')).toHaveText('Dee, Eve')
    await lead.hover()
    await expect(page.getByRole('tooltip')).toHaveText('Ada Brooks')
    expect(calls).toEqual([])

    // An image with a tooltip sits above the row's link and opens the row itself.
    await lead.click()
    await expect.poll(() => calls).toContainEqual(['openRecord', null])

    calls.length = 0
    await link.click()
    await expect.poll(() => calls).toContainEqual(['openRecord', 'logo'])

    const other = page.getByRole('row').nth(2).getByRole('cell')
    await expect(
        other.nth(0).getByRole('img', { name: '2 more images', exact: true }),
    ).toHaveText('+2')
    await expect(other.nth(2).getByRole('button')).toHaveAccessibleName(/^Logo/)
    await other.nth(1).getByText('No team').hover()
    await expect(page.getByRole('tooltip')).toHaveText('Invite a team')
})

test('a stat follows the applied query of the page table and its refresh keeps the sort and filter drafts', async (context) => {
    const stat = (value) => ({
        type: 'stat',
        key: 'projects::stat',
        props: {
            label: 'Projects',
            value,
            prefix: null,
            suffix: null,
            placeholder: null,
            description: null,
            descriptionIcon: null,
            descriptionIconPosition: 'after',
            descriptionColor: null,
            chart: null,
            chartColor: null,
            url: null,
            openUrlInNewTab: false,
        },
        pageState: ['pageTables.projects'],
    })
    const props = { ...table.props, searchable: true }
    const refreshes = []
    const reads = []
    const page = await schemaPage(
        context,
        [stat('All'), { ...table, props }],
        (request) => {
            if (request.method === 'filament:refresh') {
                const { filters, search } = request.pageTables.projects
                refreshes.push(request.pageTables)
                return refreshResponse(request, () =>
                    stat(
                        search
                            ? `Search ${search}`
                            : `Status ${filters.status ?? 'any'}`,
                    ),
                )
            }
            const { page, sort, direction, search, filters } = request.arguments
            reads.push(request.arguments)
            return {
                result: {
                    ...props,
                    page,
                    sort,
                    direction,
                    search,
                    appliedFilters: filters,
                },
            }
        },
    )
    const value = page.locator('.fi-wi-stats-overview-stat-value')
    const filters = page.getByRole('button', { name: /^Filters\b/ })
    const name = page.getByRole('textbox', { name: 'Project name' })
    await expect(value).toHaveText('All')

    await page.getByRole('button', { name: 'Name', exact: true }).click()
    await expect.poll(() => reads.length).toBe(1)
    await page.getByRole('button', { name: 'Next' }).click()
    await expect.poll(() => reads.length).toBe(2)
    await filters.click()
    await name.fill('Unfinished')
    await page.keyboard.press('Escape')
    expect(refreshes).toEqual([])

    const search = page.getByRole('searchbox')
    await search.fill('Oak')
    await search.press('Enter')
    await expect(value).toHaveText('Search Oak')
    expect(refreshes).toEqual([{ projects: { filters: {}, search: 'Oak' } }])
    expect(reads.at(-1)).toMatchObject({ search: 'Oak', sort: 'name' })
    await filters.click()
    await expect(name).toHaveValue('Unfinished')
    await page.keyboard.press('Escape')

    await search.fill('')
    await search.press('Enter')
    await expect(value).toHaveText('Status any')
    await filters.click()
    await page.getByRole('combobox', { name: 'Status' }).selectOption('closed')
    await page.getByRole('button', { name: 'Apply' }).click()
    await expect(value).toHaveText('Status closed')
    expect(refreshes.at(-1)).toEqual({
        projects: { filters: { status: 'closed', name: 'Unfinished' } },
    })
    expect(refreshes).toHaveLength(3)
})

test('a column group heads its visible columns and the column manager moves it as one', async (context) => {
    const manager = (columns) => ({
        columns,
        reorderable: true,
        reordered: false,
        deferred: true,
        persists: true,
    })
    const props = {
        ...table.props,
        hasRecordUrl: false,
        filters: [],
        columns: [
            { name: 'number', label: 'Number', sortable: false, width: '1%' },
            {
                name: 'subtotal',
                label: 'Subtotal',
                sortable: false,
                alignment: 'end',
                group: 0,
            },
            {
                name: 'total',
                label: 'Total',
                sortable: true,
                alignment: 'end',
                group: 0,
            },
            {
                name: 'risk',
                label: 'Risk',
                sortable: false,
                verticalAlignment: 'start',
                headerTooltip: 'From 0 to 100',
            },
        ],
        columnGroups: [{ label: 'Amounts', alignment: 'center' }],
        columnManager: manager([
            {
                name: 'number',
                label: 'Number',
                toggleable: false,
                visible: true,
            },
            {
                name: 'subtotal',
                label: 'Subtotal',
                toggleable: false,
                visible: true,
                group: 0,
            },
            {
                name: 'tax',
                label: 'Tax',
                toggleable: true,
                visible: false,
                group: 0,
            },
            {
                name: 'total',
                label: 'Total',
                toggleable: false,
                visible: true,
                group: 0,
            },
            { name: 'risk', label: 'Risk', toggleable: false, visible: true },
        ]),
        records: [
            {
                key: 'inv-1',
                cells: ['INV-1', '100.00', '120.00', '7'].map((state) => ({
                    type: 'text-column',
                    props: { state },
                })),
                cellTargets: { total: { url: true } },
            },
        ],
    }
    const reads = []
    const page = await schemaPage(context, [{ ...table, props }], (request) => {
        reads.push(request.arguments)
        return { result: props }
    })
    const header = page.locator('thead')

    // Ungrouped headings span both header rows, and the group heads only its visible columns.
    await expect(header.locator('tr').first().locator('th')).toHaveCount(3)
    await expect(
        header.getByRole('columnheader', { name: 'Number' }),
    ).toHaveAttribute('rowspan', '2')
    const group = header.getByRole('columnheader', { name: 'Amounts' })
    await expect(group).toHaveAttribute('scope', 'colgroup')
    await expect(group).toHaveAttribute('colspan', '2')
    await expect(page.locator('colgroup')).toHaveCount(3)
    await expect(page.locator('colgroup').nth(1)).toHaveAttribute('span', '2')
    await expect(
        header.getByRole('columnheader', { name: 'Subtotal' }),
    ).toHaveClass(/fi-align-end/)
    await expect(page.getByRole('cell', { name: '120.00' })).toHaveClass(
        /fi-align-end/,
    )
    await expect(page.getByRole('cell', { name: '7' })).toHaveClass(
        /fi-vertical-align-start/,
    )
    await expect(
        header.getByRole('columnheader', { name: 'Number' }),
    ).toHaveAttribute('style', /width: 1%/)
    // An end-aligned link and its grouped heading both end where the cell's content does.
    const right = (locator) =>
        locator.evaluate((element) =>
            Math.round(element.getBoundingClientRect().right),
        )
    const link = page.getByRole('button', { name: '120.00' })
    expect(await right(link)).toBe(
        await right(
            page.getByRole('cell', { name: '120.00' }).locator('.fi-ta-col'),
        ),
    )
    expect(await right(header.getByRole('button', { name: 'Total' }))).toBe(
        await right(link),
    )

    // A heading without sorting still reaches its tooltip from the keyboard.
    await page.getByRole('button', { name: 'Columns' }).focus()
    await page.keyboard.press('Tab')
    await expect(page.getByText('Risk', { exact: true })).toBeFocused()
    await expect(page.getByRole('tooltip')).toHaveText('From 0 to 100')
    await page.keyboard.press('Escape')
    await checkAccessibility(page)

    await page.getByRole('button', { name: 'Columns' }).click()
    const dialog = page.getByRole('dialog')
    const moveUp = dialog.getByRole('button', { name: 'Move Amounts up' })
    await expect(moveUp).toHaveAccessibleDescription('Position 2 of 3.')
    await moveUp.click()
    await expect(dialog.getByRole('status')).toHaveText(
        'Amounts moved to position 1 of 3. Apply columns to save your changes.',
    )
    // A group's column moves only within its group.
    await expect(
        dialog.getByRole('button', { name: 'Move Subtotal up' }),
    ).toBeDisabled()
    const moveDown = dialog.getByRole('button', { name: 'Move Subtotal down' })
    await expect(moveDown).toHaveAccessibleDescription(
        'Position 1 of 3 in Amounts.',
    )
    await moveDown.click()
    await expect(dialog.getByRole('status')).toHaveText(
        'Subtotal moved to position 2 of 3 in Amounts. Apply columns to save your changes.',
    )
    await dialog.getByRole('checkbox', { name: 'Amounts' }).click()
    await dialog.getByRole('button', { name: 'Apply columns' }).click()
    await expect.poll(() => reads.length).toBe(1)
    expect(reads[0].columnManager).toEqual({
        reordered: true,
        columns: [
            { name: 'tax', visible: true },
            { name: 'subtotal', visible: null },
            { name: 'total', visible: null },
            { name: 'number', visible: null },
            { name: 'risk', visible: null },
        ],
    })
})

test('a row shows its color, stripe, description and safe attributes, and stripes restart in each group', async (context) => {
    const group = (key) => ({ id: 'status', key, title: key })
    const records = [
        {
            ...record('a1', 'Oak', 'open'),
            group: group('open'),
            color: 'danger',
            description: 'Overdue',
            extraAttributes: {
                class: 'task-row',
                'data-status': 'overdue',
                onclick: 'window.clicked = true',
            },
        },
        { ...record('a2', 'Ash', 'open'), group: group('open') },
        { ...record('a3', 'Elm', 'open'), group: group('open') },
        { ...record('b1', 'Fir', 'closed'), group: group('closed') },
        { ...record('b2', 'Yew', 'closed'), group: group('closed') },
    ]
    const props = { ...table.props, striped: true, records, perPage: 5 }
    const page = await schemaPage(context, [{ ...table, props }], () => ({
        result: props,
    }))
    const row = (name) => page.locator('tr.fi-ta-row', { hasText: name })

    await expect(row('Oak')).toHaveAttribute('data-status', 'overdue')
    await expect(row('Oak')).toHaveClass(/\btask-row\b/)
    await expect(row('Oak')).toHaveClass(/\bfi-color\b/)
    await expect(row('Oak')).not.toHaveAttribute('onclick')
    await expect(
        row('Oak').locator('button.fi-ta-col'),
    ).toHaveAccessibleDescription('Overdue')
    await expect
        .poll(() =>
            row('Oak').evaluate((element) =>
                element.style.getPropertyValue('--fi-ta-record-color'),
            ),
        )
        .not.toBe('')
    const surface = (name) =>
        row(name).evaluate(
            (element) => getComputedStyle(element).backgroundColor,
        )
    expect(await surface('Oak')).not.toBe(await surface('Elm'))

    const striped = []
    for (const name of ['Oak', 'Ash', 'Elm', 'Fir', 'Yew'])
        striped.push(
            await row(name).evaluate((element) =>
                element.classList.contains('fi-striped'),
            ),
        )
    expect(striped).toEqual([false, true, false, false, true])
})

test('a select cell saves and searches for its own row without opening the row', async (context) => {
    const select = (state) => ({
        type: 'select-column',
        props: {
            state,
            disabled: false,
            placeholder: 'Select an option',
            native: false,
            loadingPlaceholder: null,
            searchable: true,
            searchesServer: true,
            searchesPages: true,
            options: [],
            optionLabels: state
                ? { [state]: state === '1' ? 'Ada' : 'Grace' }
                : {},
            searchDebounce: 0,
            optionsLimit: 50,
            searchLabels: true,
            searchValues: false,
            wrapOptionLabels: true,
            selectablePlaceholder: true,
            noOptionsMessage: null,
            noSearchResultsMessage: null,
            searchPrompt: null,
            searchingMessage: null,
        },
    })
    const row = (state) => ({
        key: 't1',
        hasRecordUrl: true,
        cells: [
            { type: 'text-column', props: { state: 'Refund' } },
            select(state),
        ],
    })
    const props = {
        ...table.props,
        columns: [
            table.props.columns[0],
            { name: 'agent', label: 'Agent', sortable: false },
        ],
        records: [row('1')],
        filters: [],
        total: 1,
    }
    const calls = []
    const page = await schemaPage(
        context,
        [{ ...table, props }],
        ({ method, arguments: args }) => {
            calls.push({ method, ...args })
            if (method === 'searchTableColumnOptions') {
                const options = [
                    { value: '1', label: 'Ada' },
                    { value: '2', label: 'Grace' },
                ].filter(
                    ({ label }) =>
                        !args.arguments.search ||
                        label.toLowerCase().includes(args.arguments.search),
                )
                return { result: { options, hasMore: false } }
            }
            if (method === 'updateTableColumnState')
                return {
                    result: {
                        columns: ['name', 'agent'],
                        record: row(args.input),
                    },
                }
            return { result: props }
        },
    )
    const agent = page.getByRole('combobox', {
        name: 'Agent for Refund (t1)',
        exact: true,
    })
    await agent.click()
    await page.getByRole('combobox', { name: /^Search/ }).fill('gr')
    await page.getByRole('option', { name: 'Grace' }).click()
    await expect(agent).toHaveText(/Grace/)
    await expect(page.getByRole('tooltip', { name: 'Saved' })).toBeVisible()

    await agent.focus()
    await page.keyboard.press('Enter')
    await page.getByRole('combobox', { name: /^Search/ }).fill('ad')
    await expect(page.getByRole('option', { name: 'Ada' })).toBeVisible()
    await page.keyboard.press('ArrowDown')
    await page.keyboard.press('Enter')
    await expect(agent).toHaveText(/Ada/)

    const methods = calls.map(({ method }) => method)
    expect(methods).not.toContain('openRecord')
    expect(calls).toContainEqual(
        expect.objectContaining({
            method: 'searchTableColumnOptions',
            key: 't1',
            column: 'agent',
            arguments: { search: 'gr', page: 1 },
        }),
    )
    expect(
        calls
            .filter(({ method }) => method === 'updateTableColumnState')
            .map(({ key, column, input }) => [key, column, input]),
    ).toEqual([
        ['t1', 'agent', '2'],
        ['t1', 'agent', '1'],
    ])
})

test('a row whose first cell is a select names its button with the key alone', async (context) => {
    const props = {
        ...table.props,
        columns: [{ name: 'agent', label: 'Agent', sortable: false }],
        records: [
            {
                key: 't1',
                hasRecordUrl: true,
                cells: [
                    {
                        type: 'select-column',
                        props: {
                            state: '1',
                            disabled: false,
                            native: true,
                            options: [{ value: '1', label: 'Ada' }],
                            optionLabels: { 1: 'Ada' },
                            selectablePlaceholder: false,
                        },
                    },
                ],
            },
        ],
        filters: [],
        total: 1,
    }
    const page = await schemaPage(context, [{ ...table, props }], () => ({
        result: props,
    }))
    const button = page.getByRole('button', { name: /\(t1\)/ })
    await expect(button).toHaveCount(1)
    expect(await button.getAttribute('aria-labelledby')).not.toContain('-cell')
    await expect(page.getByRole('combobox', { name: /Agent/ })).toHaveValue('1')
})
