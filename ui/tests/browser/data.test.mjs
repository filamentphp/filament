import { test } from 'node:test'
import { expect } from 'playwright/test'

import { schemaPage } from './schema-page.mjs'

const projects = [
    { key: '6', attributes: { name: 'Ash', 'brief.summary': 'Trails' } },
    { key: '3', attributes: { name: 'Elm', 'brief.summary': null } },
    { key: '5', attributes: { name: 'Oak', 'brief.summary': 'Docks' } },
]

const table = {
    type: 'table',
    key: 'projects',
    lazyLoaded: { target: 'component' },
    props: {
        columns: [
            {
                name: 'name',
                label: 'Name',
                sortable: true,
                individuallySearchable: true,
            },
            { name: 'brief.summary', label: 'Brief', sortable: false },
        ],
        searchable: true,
        searchDebounce: 0,
        records: [],
        filters: [],
        sort: 'name',
        direction: 'asc',
        page: 1,
        perPage: 2,
        paginationPageOptions: [2, 5],
        total: 0,
        hasRecordUrl: false,
    },
}

const form = {
    type: 'form',
    key: 'assignment',
    props: { state: { project: null }, submitActionLabel: null },
    schema: [
        {
            type: 'select',
            key: 'assignment.project',
            props: {
                name: 'project',
                label: 'Project',
                searchable: true,
                searchesServer: true,
                searchesPages: true,
                options: [],
            },
        },
        table,
    ],
}

async function browserBuilt(context, requests, cursorPagination = false) {
    return schemaPage(
        context,
        [
            {
                type: 'browser-built',
                props: {
                    nodes: [form],
                    bindings: {
                        projects: { url: '/_data/projects' },
                        'assignment.project': {
                            url: '/_data/projects',
                            list: 'assignable',
                        },
                    },
                },
            },
        ],
        () => {},
        (page) =>
            page.route('**/_data/projects', (route) => {
                const request = route.request().postDataJSON()
                requests.push(request)
                if (request.options) {
                    return route.fulfill({
                        json: {
                            options: [{ value: '5', label: 'Oak' }],
                            hasMore: false,
                        },
                    })
                }
                if (cursorPagination) {
                    const start = request.cursor === 'after-elm' ? 2 : 0
                    return route.fulfill({
                        json: {
                            records: projects.slice(
                                start,
                                start + request.perPage,
                            ),
                            perPage: request.perPage,
                            previousCursor: start ? 'before-oak' : null,
                            nextCursor: start ? null : 'after-elm',
                        },
                    })
                }
                const start = (request.page - 1) * request.perPage
                return route.fulfill({
                    json: {
                        records: projects.slice(start, start + request.perPage),
                        page: request.page,
                        perPage: request.perPage,
                        total: projects.length,
                    },
                })
            }),
    )
}

test('a table in a form built in the browser requests only its columns from its data source', async (context) => {
    const requests = []
    const page = await browserBuilt(context, requests)
    const rows = page.getByRole('table').locator('tbody tr')

    await expect(rows).toHaveText(['AshTrails', 'Elm'])
    await page.getByRole('button', { name: 'Next' }).click()
    await expect(rows).toHaveText(['OakDocks'])
    expect(requests).toEqual([
        {
            attributes: ['name', 'brief.summary'],
            filters: {},
            sort: 'name',
            direction: 'asc',
            page: 1,
            perPage: 2,
        },
        {
            attributes: ['name', 'brief.summary'],
            filters: {},
            sort: 'name',
            direction: 'asc',
            page: 2,
            perPage: 2,
        },
    ])

    await page
        .getByRole('searchbox', { name: 'Search', exact: true })
        .fill('Oak')
    await expect(page.getByText('Search: Oak')).toBeVisible()
    await page.getByRole('searchbox', { name: 'Search Name' }).fill('ak')
    await expect(page.getByText('Name: ak')).toBeVisible()
    expect(requests.at(-1)).toMatchObject({
        page: 1,
        search: 'Oak',
        columnSearches: { name: 'ak' },
    })
})

test('grouping a browser-built table keeps the group out of requested attributes', async (context) => {
    const requests = []
    const grouped = {
        ...table,
        props: {
            ...table.props,
            groups: [{ id: 'owner', label: 'Owner' }],
        },
    }
    const page = await schemaPage(
        context,
        [
            {
                type: 'browser-built',
                columnSpan: { default: 'full' },
                props: {
                    nodes: [grouped],
                    bindings: { projects: { url: '/_data/projects' } },
                },
            },
        ],
        undefined,
        (page) =>
            page.route('**/_data/projects', (route) => {
                const input = route.request().postDataJSON()
                requests.push(input)
                const grouping = input.grouping ?? 'owner'
                return route.fulfill({
                    json: {
                        grouping: grouping || undefined,
                        groupingDirection: grouping ? 'desc' : undefined,
                        records: [
                            {
                                ...projects[0],
                                group: grouping
                                    ? {
                                          id: 'owner',
                                          key: null,
                                          title: 'Unassigned',
                                      }
                                    : undefined,
                            },
                        ],
                        page: 1,
                        perPage: 2,
                        total: 1,
                    },
                })
            }),
    )
    await expect(page.locator('.fi-ta-group-heading')).toHaveText(
        'Owner: Unassigned',
    )
    expect(requests[0]).not.toHaveProperty('grouping')
    expect(requests[0].attributes).toEqual(['name', 'brief.summary'])
    await expect(page.getByRole('combobox', { name: 'Group by' })).toHaveText(
        'Owner',
    )
    await expect(
        page.getByRole('combobox', { name: 'Group direction' }),
    ).toHaveText('Descending')
    await page.getByRole('combobox', { name: 'Group by' }).click()
    await page.getByRole('option', { name: 'No grouping' }).click()
    await expect(page.locator('.fi-ta-group-heading')).toHaveCount(0)
    expect(requests[1].grouping).toBe('')
    expect(requests[1]).not.toHaveProperty('groupingDirection')
})

test('a browser-built table replaces its numbered placeholder with the source’s cursors', async (context) => {
    const requests = []
    const page = await browserBuilt(context, requests, true)
    const next = page.getByRole('button', { name: 'Next' })
    await next.click()
    await expect(page.getByRole('button', { name: 'Previous' })).toBeVisible()
    await expect(next).toHaveCount(0)
    expect(requests[1].cursor).toBe('after-elm')
    expect(requests[1]).not.toHaveProperty('page')
    await page.getByRole('button', { name: 'Name', exact: true }).click()
    await expect(next).toBeVisible()
    expect(requests[2]).not.toHaveProperty('cursor')
    expect(requests[2]).not.toHaveProperty('page')

    // The final record disappears before the next page is read.
    await page.route(
        '**/_data/projects',
        (route) =>
            route.fulfill({
                json: {
                    records: [],
                    perPage: 2,
                    previousCursor: null,
                    nextCursor: null,
                },
            }),
        { times: 1 },
    )
    await next.click()
    await expect.poll(() => requests.length).toBe(4)
    expect(requests[3]).toEqual(requests[2])
    await expect(page.getByRole('table').locator('tbody tr')).toHaveText([
        'AshTrails',
        'Elm',
    ])

    await next.click()
    await expect(next).toHaveCount(0)
    await page
        .getByRole('searchbox', { name: 'Search', exact: true })
        .fill('Oak')
    await expect(next).toBeVisible()
    expect(requests.at(-1)).toEqual({ ...requests[2], search: 'Oak' })
    await next.click()
    await expect(next).toHaveCount(0)
    expect(requests.at(-1)).toMatchObject({
        search: 'Oak',
        cursor: 'after-elm',
    })
    await page.getByRole('searchbox', { name: 'Search Name' }).fill('ak')
    await expect(next).toBeVisible()
    expect(requests.at(-1)).toEqual({
        ...requests[2],
        search: 'Oak',
        columnSearches: { name: 'ak' },
    })
})

test('a select built in the browser browses the options of its bound list', async (context) => {
    const requests = []
    const page = await browserBuilt(context, requests)
    const select = page.getByRole('combobox', { name: 'Project', exact: true })

    await select.click()
    await page.getByRole('option', { name: 'Oak' }).click()
    await expect(select).toHaveText('Oak')
    expect(requests.filter((request) => request.options)).toEqual([
        { list: 'assignable', options: { search: null, page: 1 } },
    ])
})
