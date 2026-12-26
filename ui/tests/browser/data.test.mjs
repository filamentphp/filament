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
            { name: 'name', label: 'Name', sortable: true },
            { name: 'brief.summary', label: 'Brief', sortable: false },
        ],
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

async function browserBuilt(context, requests) {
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
