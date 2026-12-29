import { test } from 'node:test'
import { expect } from 'playwright/test'

import { modalButton, renderRepeater } from './fixtures/repeater.mjs'
import { checkAccessibility, schemaPage } from './schema-page.mjs'

const lazy = (key) => ({
    type: 'text',
    key,
    props: {},
    lazyLoaded: { target: 'component' },
})
const loaded = (key, content) => ({ type: 'text', key, props: { content } })

test('a custom component waits for its decorative placeholder to enter the viewport', async (context) => {
    const requests = []
    const page = await schemaPage(
        context,
        [
            ...Array.from({ length: 60 }, (_, index) =>
                loaded(`row${index}`, `Row ${index}`),
            ),
            {
                type: 'plain',
                key: 'total',
                props: {},
                lazyLoaded: {
                    target: 'component',
                    placeholder:
                        '<span class="skeleton">Total</span><input autofocus>',
                },
            },
        ],
        (request) => {
            requests.push(request.component)
            return {
                result: {
                    type: 'plain',
                    key: 'total',
                    props: { content: '£120' },
                },
            }
        },
    )
    const status = page.getByRole('status')
    await expect(status.locator('.skeleton')).toHaveText('Total')
    await expect(status.locator('input')).toHaveCount(0)
    await expect(status).not.toBeInViewport()
    expect(requests).toEqual([])
    await status.scrollIntoViewIfNeeded()
    await expect(page.getByText('£120')).toBeVisible()
    expect(requests).toEqual(['total'])
})

test('lazy reads and subsequent polls are independent and bounded', async (context) => {
    const requests = []
    const keys = ['one', 'two', 'three', 'four', 'five', 'six']
    const page = await schemaPage(
        context,
        keys.map(lazy),
        () => {},
        async (page) => {
            await page.clock.install()
            await page.clock.pauseAt(new Date(Date.now() + 60000))
            await page.addInitScript(() => {
                window.queue = []
                window.fetch = async (_, options) =>
                    new Promise((resolve) => {
                        const request = JSON.parse(options.body)
                        window.queue.push({
                            request,
                            resolve: (node) =>
                                resolve(Response.json({ result: node })),
                        })
                    })
            })
        },
    )
    const pending = () =>
        page.evaluate(() => window.queue.map(({ request }) => request))
    const finish = async (count) => {
        const batch = (await pending()).slice(0, count)
        requests.push(...batch)
        await page.evaluate(
            (responses) => {
                for (const response of responses)
                    window.queue.shift().resolve(response)
            },
            batch.map(({ component }) => ({
                ...loaded(component, component),
                pollingInterval: 1000,
            })),
        )
    }
    await expect.poll(pending).toHaveLength(4)
    await page.clock.runFor(2000)
    await expect.poll(pending).toHaveLength(4)
    await finish(4)
    await expect.poll(pending).toHaveLength(2)
    await finish(2)
    for (const key of keys)
        await expect(page.getByText(key, { exact: true })).toBeVisible()
    expect(new Set(requests.map((request) => request.component))).toEqual(
        new Set(keys),
    )
    expect(
        requests.every((request) => request.method === 'filament:load'),
    ).toBe(true)
    await page.clock.runFor(1010)
    await expect.poll(pending).toHaveLength(4)
    for (const request of await pending()) {
        expect(request.method).toBe('filament:refresh')
        expect(request.arguments).toEqual({})
    }
})

test('a failed lazy child can be retried with the keyboard without loading a hidden sibling', async (context) => {
    let attempts = 0
    const page = await schemaPage(
        context,
        [
            {
                type: 'section',
                key: 'sales',
                props: { heading: 'Sales' },
                lazyLoaded: { target: 'schema' },
            },
            {
                type: 'section',
                key: 'private',
                props: { heading: 'Other', collapsible: true, collapsed: true },
                schema: [lazy('private.total')],
            },
        ],
        (request) => {
            expect(request.component).toBe('sales')
            if (++attempts === 1) return { result: null }
            return {
                result: {
                    type: 'section',
                    key: 'sales',
                    props: { heading: 'Sales' },
                    schema: [loaded('sales.total', '£120')],
                },
            }
        },
    )
    await expect(
        page
            .getByRole('region', { name: 'Notifications' })
            .getByRole('listitem'),
    ).toHaveText('Could not load this content.')
    await checkAccessibility(page)
    const retry = page.getByRole('button', { name: 'Retry' })
    await retry.focus()
    await page.keyboard.press('Enter')
    await expect(page.getByText('£120')).toBeVisible()
    await expect(page.locator(':focus')).toContainText('£120')
    await expect(page.locator('body')).not.toBeFocused()
    expect(attempts).toBe(2)
})

for (const interrupted of [false, true]) {
    const scenario = interrupted
        ? 'a delayed validation reveal respects focus moved while loading'
        : 'unopened fields submit their defaults and validation focuses the lazy field'
    test(scenario, async (context) => {
        const section = {
            type: 'section',
            key: 'editor.details',
            props: { heading: 'Details', collapsed: true, collapsible: true },
        }
        const methods = []
        const page = await schemaPage(
            context,
            [
                {
                    type: 'form',
                    key: 'editor',
                    props: {
                        state: { name: 'Draft' },
                        submitActionLabel: 'Save',
                    },
                    schema: [
                        {
                            ...section,
                            lazyLoaded: { target: 'schema', fields: ['name'] },
                        },
                    ],
                },
            ],
            (request) => {
                methods.push(request.method)
                expect(request.state).toEqual({ name: 'Draft' })
                if (request.method === 'submit')
                    return {
                        result: null,
                        errors: { name: ['Choose a different name.'] },
                    }
                return {
                    result: {
                        ...section,
                        schema: [
                            {
                                type: 'text-input',
                                key: 'editor.details.name',
                                props: {
                                    name: 'name',
                                    label: 'Name',
                                    type: 'text',
                                },
                            },
                        ],
                    },
                }
            },
        )
        const toggle = page.getByRole('button', {
            name: 'Details',
            exact: true,
        })
        let read
        await page.route('http://filament.test/', (route) => {
            if (route.request().postDataJSON().method === 'filament:load')
                read = route
            else return route.fallback()
        })
        const save = page.getByRole('button', { name: 'Save' })
        await save.click()
        await expect.poll(() => !!read).toBe(true)
        await expect(save).toBeFocused()
        if (interrupted) await toggle.focus()
        await read.fallback()
        const name = page.getByRole('textbox', { name: 'Name' })
        await expect(name).toBeVisible()
        await expect(name).toHaveValue('Draft')
        await expect(name).toHaveAttribute('aria-invalid', 'true')
        await expect(
            page.getByText('Choose a different name.').first(),
        ).toBeVisible()
        await page.evaluate(
            () =>
                new Promise((resolve) =>
                    requestAnimationFrame(() => requestAnimationFrame(resolve)),
                ),
        )
        await expect(interrupted ? toggle : name).toBeFocused()
        expect(methods).toEqual(['submit', 'filament:load'])
    })
}

for (const later of ['eager', 'loaded first']) {
    test(`validation waits for the first invalid section before focusing a later field (${later})`, async (context) => {
        const field = (name) => ({
            type: 'text-input',
            key: `editor.${name}.input`,
            props: { name, label: name, type: 'text' },
        })
        const section = (name, deferred) => ({
            type: 'section',
            key: `editor.${name}`,
            props: {
                heading: `${name} section`,
                collapsed: deferred,
                collapsible: true,
            },
            ...(deferred
                ? { lazyLoaded: { target: 'schema', fields: [name] } }
                : { schema: [field(name)] }),
        })
        const page = await schemaPage(
            context,
            [
                {
                    type: 'form',
                    key: 'editor',
                    props: {
                        state: { first: '', second: '' },
                        submitActionLabel: 'Save',
                    },
                    schema: [
                        section('first', true),
                        section('second', later !== 'eager'),
                    ],
                },
            ],
            (request) =>
                request.method === 'submit'
                    ? {
                          result: null,
                          errors: {
                              second: 'Second error',
                              first: 'First error',
                          },
                      }
                    : {
                          result: section(
                              request.component.split('.')[1],
                              false,
                          ),
                      },
        )
        let first
        await page.route('http://filament.test/', (route) => {
            if (route.request().postDataJSON().component === 'editor.first')
                first = route
            else return route.fallback()
        })
        const save = page.getByRole('button', { name: 'Save' })
        await save.click()
        await expect.poll(() => !!first).toBe(true)
        await expect(
            page.getByRole('textbox', { name: 'second' }),
        ).toHaveAttribute('aria-invalid', 'true')
        await expect(save).toBeFocused()
        await first.fallback()
        await expect(page.getByRole('textbox', { name: 'first' })).toBeFocused()
    })
}

test('replacing a lazy child cancels its read even when the new child reuses its key', async (context) => {
    const page = await schemaPage(
        context,
        [
            {
                type: 'raw',
                key: 'reports',
                props: {},
                pollingInterval: 500,
                schema: [lazy('reports.total')],
            },
        ],
        () => {},
        async (page) => {
            await page.clock.install()
            await page.clock.pauseAt(new Date(Date.now() + 60000))
            await page.addInitScript(() => {
                window.fetch = async (_, options) => {
                    const { method } = JSON.parse(options.body)
                    if (method === 'filament:load') {
                        window.signal = options.signal
                        return new Promise((resolve) => {
                            window.finish = () =>
                                resolve(
                                    Response.json({
                                        result: {
                                            type: 'text',
                                            key: 'reports.total',
                                            props: { content: 'Old' },
                                        },
                                    }),
                                )
                        })
                    }
                    return Response.json({
                        result: {
                            type: 'raw',
                            key: 'reports',
                            props: {},
                            schema: [
                                {
                                    type: 'text',
                                    key: 'reports.total',
                                    props: { content: 'New' },
                                },
                            ],
                        },
                    })
                }
            })
        },
    )
    await expect
        .poll(() => page.evaluate(() => window.signal?.aborted))
        .toBe(false)
    await page.clock.runFor(510)
    await expect(page.getByText('New')).toBeVisible()
    await expect
        .poll(() => page.evaluate(() => window.signal.aborted))
        .toBe(true)
    await page.evaluate(() => window.finish())
    await expect(page.getByText('New')).toBeVisible()
    await expect(page.getByText('Old')).toHaveCount(0)
})

const lazyEntry = (key, label, group, entry = {}) => ({
    type: 'text-entry',
    key,
    props: {},
    lazyLoaded: {
        target: 'component',
        entry: { label, hiddenLabel: false, inlineLabel: false, ...entry },
        ...(group && { group }),
    },
})
const loadedEntry = (key, label, state) => ({
    type: 'text-entry',
    key,
    props: {
        label,
        state,
        placeholder: 'None',
        hiddenLabel: false,
        inlineLabel: false,
        alignment: 'start',
        tooltip: null,
        url: null,
        openUrlInNewTab: false,
    },
})

test('grouped entries load in one read with their offscreen members and keep their labels while loading', async (context) => {
    const labels = {
        score: 'Score',
        rank: 'Rank',
        trend: 'Trend',
        owner: 'Owner',
    }
    const states = { score: 42, rank: 0, trend: null, owner: 'Ada' }
    const requests = []
    const page = await schemaPage(
        context,
        [
            lazyEntry('score', 'Score', 'metrics'),
            lazyEntry('owner', 'Owner', undefined, { inlineLabel: true }),
            ...Array.from({ length: 60 }, (_, index) =>
                loaded(`row${index}`, `Row ${index}`),
            ),
            lazyEntry('rank', 'Rank', 'metrics'),
            lazyEntry('trend', 'Trend', 'metrics', { hiddenLabel: true }),
            lazyEntry('notes', 'Notes'),
        ],
        (request) => {
            requests.push(request)
            const { component, arguments: methodArguments } = request
            return {
                result: methodArguments.components
                    ? methodArguments.components.map((key) =>
                          loadedEntry(key, labels[key], states[key]),
                      )
                    : loadedEntry(
                          component,
                          labels[component],
                          states[component],
                      ),
            }
        },
        (page) =>
            page.addInitScript(() => {
                const send = window.fetch.bind(window)
                const gate = new Promise((resolve) => {
                    window.release = resolve
                })
                window.held = []
                window.fetch = async (url, options) => {
                    window.held.push(JSON.parse(options.body))
                    await gate
                    return send(url, options)
                }
            }),
    )
    const held = () => page.evaluate(() => window.held)
    await expect.poll(async () => (await held()).length).toBe(2)
    expect(
        (await held()).map(
            ({ component, method, arguments: methodArguments }) => ({
                component,
                method,
                arguments: methodArguments,
            }),
        ),
    ).toEqual(
        expect.arrayContaining([
            {
                component: 'score',
                method: 'filament:load',
                arguments: {
                    components: ['score', 'rank', 'trend'],
                    group: 'metrics',
                },
            },
            { component: 'owner', method: 'filament:load', arguments: {} },
        ]),
    )
    const score = page.getByRole('group', { name: 'Score' })
    await expect(score.getByText('Score', { exact: true })).toBeVisible()
    await expect(score.getByRole('status')).toContainText('Loading...')
    await expect(score.locator('[aria-busy="true"]')).toHaveCount(0)
    await expect(
        page.locator('[aria-busy="true"]').filter({ has: score }),
    ).toHaveCount(1)
    await expect(
        page
            .getByRole('group', { name: 'Owner' })
            .and(page.locator('.fi-in-entry-has-inline-label')),
    ).toBeVisible()
    await expect(
        page
            .getByRole('group', { name: 'Trend' })
            .locator('.fi-in-entry-label'),
    ).toHaveCount(0)
    await expect(page.locator('.fi-sc-loading')).toHaveCount(0)
    await checkAccessibility(page)

    await page.evaluate(() => window.release())
    await expect(score.locator('.fi-in-entry-content')).toHaveText('42')
    await expect(
        page
            .getByRole('group', { name: 'Rank' })
            .locator('.fi-in-entry-content'),
    ).toHaveText('0')
    await expect(
        page
            .getByRole('group', { name: 'Trend' })
            .locator('.fi-in-entry-content'),
    ).toHaveText('None')
    await expect(
        page
            .getByRole('group', { name: 'Owner' })
            .locator('.fi-in-entry-content'),
    ).toHaveText('Ada')
    await expect(
        page.getByRole('group', { name: 'Notes' }).getByRole('status'),
    ).toContainText('Loading...')
    expect(requests).toHaveLength(2)
})

test('incomplete or duplicate grouped results fail every member, and retrying reloads the group without losing form edits', async (context) => {
    const requests = []
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'editor',
                props: { state: { name: 'Draft' }, submitActionLabel: 'Save' },
                schema: [
                    {
                        type: 'text-input',
                        key: 'editor.name',
                        props: { name: 'name', label: 'Name', type: 'text' },
                    },
                    lazyEntry('editor.score', 'Score', 'metrics'),
                    lazyEntry('editor.rank', 'Rank', 'metrics'),
                ],
            },
        ],
        (request) => {
            requests.push(request)
            const score = loadedEntry('editor.score', 'Score', 42)
            const rank = loadedEntry('editor.rank', 'Rank', 3)
            return {
                result: [[score, rank, score], [score], [rank, score]][
                    requests.length - 1
                ],
            }
        },
    )
    const failures = page.getByText('Unable to load.')
    await expect(failures).toHaveCount(2)
    await expect(
        page
            .getByRole('region', { name: 'Notifications' })
            .getByRole('listitem'),
    ).toHaveCount(1)
    await checkAccessibility(page)

    const name = page.getByRole('textbox', { name: 'Name' })
    await name.fill('Edited')
    await page
        .getByRole('group', { name: 'Rank' })
        .getByRole('button', { name: 'Retry loading Rank' })
        .click()
    await expect(failures).toHaveCount(2)
    await expect.poll(() => requests.length).toBe(2)

    const retry = page
        .getByRole('group', { name: 'Score' })
        .getByRole('button', { name: 'Retry loading Score' })
    await retry.focus()
    await page.keyboard.press('Enter')
    await expect(
        page
            .getByRole('group', { name: 'Score' })
            .locator('.fi-in-entry-content'),
    ).toHaveText('42')
    await expect(
        page
            .getByRole('group', { name: 'Rank' })
            .locator('.fi-in-entry-content'),
    ).toHaveText('3')
    await expect(page.locator('body')).not.toBeFocused()
    await expect(name).toHaveValue('Edited')
    expect(requests).toHaveLength(3)
    for (const [index, request] of requests.entries()) {
        expect(request.component).toBe('editor.score')
        expect(request.method).toBe('filament:load')
        expect(request.arguments).toEqual({
            components: ['editor.score', 'editor.rank'],
            group: 'metrics',
        })
        expect(request.state).toEqual({ name: index ? 'Edited' : 'Draft' })
    }
})

test('separate forms load the same group separately, and a denied group shows each member as unavailable', async (context) => {
    const requests = []
    const form = (key) => ({
        type: 'form',
        key,
        props: { state: {}, submitActionLabel: `Save ${key}` },
        schema: [lazyEntry(`${key}.score`, `${key} score`, 'metrics')],
    })
    const page = await schemaPage(
        context,
        [form('first'), form('second')],
        (request) => {
            requests.push(request)
            return {
                result: [
                    loadedEntry(request.component, 'first score', 'Loaded'),
                ],
            }
        },
    )
    await page.route('http://filament.test/', (route) => {
        if (route.request().postDataJSON().component === 'second.score')
            return route.fulfill({ status: 403, json: { message: 'No.' } })
        return route.fallback()
    })
    await expect(
        page
            .getByRole('group', { name: 'first score' })
            .locator('.fi-in-entry-content'),
    ).toHaveText('Loaded')
    await expect(
        page.getByText('This content is no longer available.'),
    ).toHaveCount(1)
    expect(requests.map((request) => request.arguments)).toEqual([
        { components: ['first.score'], group: 'metrics' },
    ])
})

test('removing grouped members cancels their read, and a remaining member reloads alone', async (context) => {
    const page = await schemaPage(
        context,
        [
            {
                type: 'raw',
                key: 'reports',
                props: {},
                pollingInterval: 500,
                schema: [
                    lazyEntry('reports.score', 'Score', 'metrics'),
                    lazyEntry('reports.rank', 'Rank', 'metrics'),
                ],
            },
        ],
        () => {},
        async (page) => {
            await page.clock.install()
            await page.clock.pauseAt(new Date(Date.now() + 60000))
            await page.addInitScript(() => {
                window.loads = []
                window.fetch = async (_, options) => {
                    const request = JSON.parse(options.body)
                    if (request.method === 'filament:load')
                        return new Promise((resolve) => {
                            window.loads.push({
                                arguments: request.arguments,
                                signal: options.signal,
                                finish: (result) =>
                                    resolve(Response.json({ result })),
                            })
                        })
                    return Response.json({
                        result: {
                            type: 'raw',
                            key: 'reports',
                            props: {},
                            schema: [
                                {
                                    type: 'text-entry',
                                    key: 'reports.rank',
                                    props: {},
                                    lazyLoaded: {
                                        target: 'component',
                                        entry: {
                                            label: 'Rank',
                                            hiddenLabel: false,
                                            inlineLabel: false,
                                        },
                                        group: 'metrics',
                                    },
                                },
                            ],
                        },
                    })
                }
            })
        },
    )
    const loads = () =>
        page.evaluate(() =>
            window.loads.map((load) => ({
                arguments: load.arguments,
                aborted: load.signal.aborted,
            })),
        )
    await expect.poll(loads).toEqual([
        {
            arguments: {
                components: ['reports.score', 'reports.rank'],
                group: 'metrics',
            },
            aborted: false,
        },
    ])
    await page.clock.runFor(510)
    await expect.poll(loads).toEqual([
        {
            arguments: {
                components: ['reports.score', 'reports.rank'],
                group: 'metrics',
            },
            aborted: true,
        },
        {
            arguments: { components: ['reports.rank'], group: 'metrics' },
            aborted: false,
        },
    ])
    await expect(page.getByRole('group', { name: 'Score' })).toHaveCount(0)
    await page.evaluate(
        ([score, rank]) => {
            window.loads[0].finish([score, rank])
            window.loads[1].finish([
                { ...rank, props: { ...rank.props, state: 'New' } },
            ])
        },
        [
            loadedEntry('reports.score', 'Score', 'Old'),
            loadedEntry('reports.rank', 'Rank', 'Old'),
        ],
    )
    await expect(
        page
            .getByRole('group', { name: 'Rank' })
            .locator('.fi-in-entry-content'),
    ).toHaveText('New')
    await expect(page.getByText('Old')).toHaveCount(0)
})

test('a group queued behind every read slot sends only the members still mounted when it starts', async (context) => {
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'editor',
                props: { state: { name: '' }, submitActionLabel: 'Save' },
                schema: [
                    {
                        type: 'text-input',
                        key: 'editor.name',
                        props: { name: 'name', label: 'Name', type: 'text' },
                    },
                    ...['one', 'two', 'three', 'four'].map((key) =>
                        lazyEntry(`editor.${key}`, key),
                    ),
                    ...Array.from({ length: 60 }, (_, index) =>
                        loaded(`editor.row${index}`, `Row ${index}`),
                    ),
                    {
                        ...lazyEntry('editor.score', 'Score', 'metrics'),
                        hiddenWhen: {
                            eq: [{ state: 'name' }, { value: 'hide' }],
                        },
                    },
                    lazyEntry('editor.rank', 'Rank', 'metrics'),
                ],
            },
        ],
        () => {},
        (page) =>
            page.addInitScript(() => {
                window.queue = []
                window.fetch = async (_, options) =>
                    new Promise((resolve) => {
                        window.queue.push({
                            request: JSON.parse(options.body),
                            resolve: (result) =>
                                resolve(Response.json({ result })),
                        })
                    })
            }),
    )
    const pending = () =>
        page.evaluate(() =>
            window.queue.map(({ request }) => ({
                component: request.component,
                arguments: request.arguments,
            })),
        )
    await expect.poll(async () => (await pending()).length).toBe(4)
    await page.getByRole('group', { name: 'Rank' }).scrollIntoViewIfNeeded()
    await page.evaluate(
        () =>
            new Promise((resolve) =>
                requestAnimationFrame(() => requestAnimationFrame(resolve)),
            ),
    )
    await page.getByRole('textbox', { name: 'Name' }).fill('hide')
    await expect(page.getByRole('group', { name: 'Score' })).toHaveCount(0)
    await page.evaluate(() => window.queue[0].resolve(null))
    await expect
        .poll(async () => (await pending()).at(-1))
        .toEqual({
            component: 'editor.rank',
            arguments: { components: ['editor.rank'], group: 'metrics' },
        })
})

test('entries of one group in a form header, body and footer load in one read', async (context) => {
    const requests = []
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'editor',
                props: { state: {}, submitActionLabel: 'Save' },
                schema: [
                    {
                        type: 'slot',
                        props: { slot: 'header' },
                        schema: [lazyEntry('editor.score', 'Score', 'metrics')],
                    },
                    lazyEntry('editor.rank', 'Rank', 'metrics'),
                    {
                        type: 'slot',
                        props: { slot: 'footer' },
                        schema: [lazyEntry('editor.trend', 'Trend', 'metrics')],
                    },
                ],
            },
        ],
        (request) => {
            requests.push(request)
            return {
                result: request.arguments.components.map((key) =>
                    loadedEntry(key, key.split('.')[1], key.split('.')[1]),
                ),
            }
        },
    )
    for (const name of ['Score', 'Rank', 'Trend'])
        await expect(
            page.getByRole('group', { name }).locator('.fi-in-entry-content'),
        ).toHaveText(name.toLowerCase())
    expect(requests.map((request) => request.arguments)).toEqual([
        {
            components: ['editor.score', 'editor.rank', 'editor.trend'],
            group: 'metrics',
        },
    ])
})

test('a deferred entry keeps its slot controls mounted while it loads, and shows its body and nested entries', async (context) => {
    const slot = {
        type: 'slot',
        props: { slot: 'belowContent' },
        schema: [
            {
                type: 'text-input',
                key: 'editor.score.note',
                props: { name: 'note', label: 'Note', type: 'text' },
            },
            loadedEntry('editor.score.owner', 'Owner', 'Ada'),
        ],
    }
    const submitted = []
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'editor',
                props: { state: { note: 'Draft' }, submitActionLabel: 'Save' },
                schema: [
                    { ...lazyEntry('editor.score', 'Score'), schema: [slot] },
                ],
            },
        ],
        (request) => {
            if (request.method === 'submit') {
                submitted.push(request.state)
                return { result: null, errors: { note: ['Too short.'] } }
            }
            return {
                result: {
                    ...loadedEntry('editor.score', 'Score', 42),
                    schema: [slot, loaded('editor.score.body', 'Body content')],
                },
            }
        },
        (page) =>
            page.addInitScript(() => {
                const send = window.fetch.bind(window)
                window.loads = []
                window.fetch = (url, options) => {
                    const request = JSON.parse(options.body)
                    if (request.method !== 'filament:load')
                        return send(url, options)
                    return new Promise((resolve) => {
                        window.loads.push({
                            state: request.state,
                            release: () => resolve(send(url, options)),
                        })
                    })
                }
            }),
    )
    const score = page.getByRole('group', { name: 'Score' })
    const owner = page.getByRole('group', { name: 'Owner' })
    const note = score.getByRole('textbox', { name: 'Note' })
    await expect(score.getByRole('status')).toContainText('Loading...')
    await expect(owner.locator('.fi-in-entry-content')).toHaveText('Ada')
    await expect(owner.getByRole('status')).toHaveCount(0)
    await expect(page.getByText('Body content')).toHaveCount(0)
    await expect(note).toHaveValue('Draft')
    await note.fill('Edited')
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(note).toHaveAttribute('aria-invalid', 'true')
    await note.focus()
    await note.evaluate((element) => {
        window.note = element
    })

    const loads = () =>
        page.evaluate(() => window.loads.map((load) => load.state))
    await expect.poll(loads).toEqual([{ note: 'Draft' }])
    await page.evaluate(() => window.loads[0].release())
    await expect.poll(loads).toEqual([{ note: 'Draft' }, { note: 'Edited' }])
    await page.evaluate(() => window.loads[1].release())
    await expect(score.locator('.fi-in-entry-content').first()).toHaveText('42')
    await expect(page.getByText('Body content')).toBeVisible()
    await expect(owner.locator('.fi-in-entry-content')).toHaveText('Ada')
    await expect(page.getByRole('group', { name: 'Score' })).toHaveCount(1)
    expect(
        await page.evaluate(
            () =>
                window.note.isConnected &&
                document.activeElement === window.note,
        ),
    ).toBe(true)
    await expect(note).toHaveValue('Edited')
    await expect(note).toHaveAttribute('aria-invalid', 'true')

    await page.getByRole('button', { name: 'Save' }).click()
    await expect.poll(() => submitted.length).toBe(2)
    expect(submitted).toEqual([{ note: 'Edited' }, { note: 'Edited' }])
})

for (const grouped of [false, true]) {
    test(`a deferred entry nested in another's slot ${grouped ? 'keeps its result from the same grouped read' : 'loads again when its parent loads, without showing its earlier result'}`, async (context) => {
        const group = grouped ? 'metrics' : undefined
        const child = () => lazyEntry('reports.parent.child', 'Child', group)
        const parent = {
            ...lazyEntry('reports.parent', 'Parent', group),
            schema: [
                {
                    type: 'slot',
                    props: { slot: 'belowContent' },
                    schema: [child()],
                },
            ],
        }
        const results = {
            'reports.parent': {
                ...loadedEntry('reports.parent', 'Parent', 'Loaded parent'),
                schema: [
                    {
                        type: 'slot',
                        props: { slot: 'belowContent' },
                        schema: [child()],
                    },
                ],
            },
            'reports.parent.child': loadedEntry(
                'reports.parent.child',
                'Child',
                'Loaded child',
            ),
        }
        const page = await schemaPage(
            context,
            [
                {
                    type: 'form',
                    key: 'reports',
                    props: { state: { note: '' }, submitActionLabel: 'Save' },
                    schema: [
                        {
                            type: 'slot',
                            props: { slot: 'header' },
                            schema: [parent],
                        },
                        {
                            type: 'text-input',
                            key: 'reports.note',
                            props: {
                                name: 'note',
                                label: 'Note',
                                type: 'text',
                            },
                        },
                    ],
                },
            ],
            () => {},
            (page) =>
                page.addInitScript(() => {
                    window.loads = []
                    window.fetch = (_, options) =>
                        new Promise((resolve) => {
                            window.loads.push({
                                request: JSON.parse(options.body),
                                finish: (result) =>
                                    resolve(Response.json({ result })),
                            })
                        })
                }),
        )
        const requests = () =>
            page.evaluate(() =>
                window.loads.map(({ request }) => ({
                    component: request.component,
                    arguments: request.arguments,
                })),
            )
        const finish = (component, result) =>
            page.evaluate(
                ([component, result]) =>
                    window.loads
                        .find((load) => load.request.component === component)
                        .finish(result),
                [component, result],
            )
        const content = (name) =>
            page
                .getByRole('group', { name, exact: true })
                .locator('.fi-in-entry-content')
                .first()
        if (grouped) {
            await expect.poll(requests).toEqual([
                {
                    component: 'reports.parent',
                    arguments: {
                        components: ['reports.parent', 'reports.parent.child'],
                        group: 'metrics',
                    },
                },
            ])
            await finish('reports.parent', [
                results['reports.parent'],
                results['reports.parent.child'],
            ])
        } else {
            await expect
                .poll(async () =>
                    (await requests())
                        .map((request) => request.component)
                        .sort(),
                )
                .toEqual(['reports.parent', 'reports.parent.child'])
            await finish(
                'reports.parent.child',
                results['reports.parent.child'],
            )
            await expect(content('Child')).toHaveText('Loaded child')
            await finish('reports.parent', results['reports.parent'])
            await expect(content('Parent')).toHaveText('Loaded parent')
            await expect(
                page
                    .getByRole('group', { name: 'Child', exact: true })
                    .getByRole('status'),
            ).toContainText('Loading...')
            await expect.poll(async () => (await requests()).length).toBe(3)
            expect((await requests())[2]).toEqual({
                component: 'reports.parent.child',
                arguments: {},
            })
            await page.evaluate((result) => window.loads[2].finish(result), {
                ...results['reports.parent.child'],
                props: {
                    ...results['reports.parent.child'].props,
                    state: 'Reloaded child',
                },
            })
            await expect(content('Child')).toHaveText('Reloaded child')
            return
        }
        await expect(content('Parent')).toHaveText('Loaded parent')
        await expect(content('Child')).toHaveText('Loaded child')
        await page.getByRole('textbox', { name: 'Note' }).fill('Edited')
        await page.evaluate(
            () =>
                new Promise((resolve) =>
                    requestAnimationFrame(() =>
                        requestAnimationFrame(() => setTimeout(resolve, 300)),
                    ),
                ),
        )
        await expect(content('Child')).toHaveText('Loaded child')
        expect(await requests()).toHaveLength(1)
    })
}

test('a deferred entry renders its registered renderer only with loaded props, inside the layout it loaded in', async (context) => {
    const page = await schemaPage(
        context,
        [
            {
                type: 'recorded-entry',
                key: 'score',
                props: {},
                lazyLoaded: {
                    target: 'component',
                    entry: {
                        label: 'Score',
                        hiddenLabel: false,
                        inlineLabel: false,
                    },
                },
                schema: [
                    {
                        type: 'slot',
                        props: { slot: 'belowContent' },
                        schema: [loaded('score.note', 'Below the score')],
                    },
                ],
            },
        ],
        () => ({
            result: {
                ...loadedEntry('score', 'Health score', 42),
                type: 'recorded-entry',
                schema: [
                    {
                        type: 'slot',
                        props: { slot: 'belowContent' },
                        schema: [loaded('score.note', 'Below the score')],
                    },
                ],
            },
        }),
        (page) =>
            page.addInitScript(() => {
                const send = window.fetch.bind(window)
                window.fetch = (url, options) =>
                    new Promise((resolve) => {
                        window.release = () => resolve(send(url, options))
                    })
            }),
    )
    await expect(
        page.getByRole('group', { name: 'Score' }).getByRole('status'),
    ).toContainText('Loading...')
    await expect(page.getByText('Below the score')).toBeVisible()
    await page
        .getByText('Below the score')
        .evaluate((element) => (window.note = element))
    expect(await page.evaluate(() => window.entryRenders ?? [])).toEqual([])
    await page.evaluate(() => window.release())
    const entry = page.getByRole('group', { name: 'Health score' })
    await expect(entry.locator('.fi-in-entry-content')).toHaveText('42')
    await expect(page.locator('.fi-in-entry')).toHaveCount(1)
    expect(await page.evaluate(() => window.note.isConnected)).toBe(true)
    const renders = await page.evaluate(() => window.entryRenders)
    expect(renders.length).toBeGreaterThan(0)
    for (const props of renders) {
        expect(props.label).toBe('Health score')
        expect(props.state).toBe(42)
    }
})

test('a dialog loads one group from its body and footer in one read', async (context) => {
    const reads = []
    const footer = (schema) => ({
        type: 'slot',
        key: 'footer',
        props: { slot: 'footer' },
        schema,
    })
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            if (request.method === 'prepareSurface')
                return route.fulfill({
                    json: {
                        result: {
                            schema: [
                                lazyEntry('summary.score', 'Score', 'metrics'),
                                footer([
                                    lazyEntry('footer.rank', 'Rank', 'metrics'),
                                    {
                                        type: 'button',
                                        key: 'footer.cancel',
                                        props: { label: 'Cancel', close: true },
                                    },
                                ]),
                            ],
                        },
                    },
                })
            const load =
                request.method === 'filament:load'
                    ? request
                    : request.arguments?.request
            if (load?.method !== 'filament:load')
                return route.fulfill({ json: { result: null } })
            reads.push(load)
            const result = load.arguments.components.map((key) =>
                loadedEntry(
                    key,
                    key === 'summary.score' ? 'Score' : 'Rank',
                    key,
                ),
            )
            return route.fulfill({
                json: {
                    result:
                        request.method === 'filament:load'
                            ? result
                            : { result },
                },
            })
        },
        {
            component: {
                type: 'section',
                props: {},
                schema: [modalButton('settings.edit')],
            },
        },
    )
    await page.getByRole('button', { name: 'Edit' }).click()
    const dialog = page.getByRole('dialog')
    await expect(
        dialog
            .getByRole('group', { name: 'Score' })
            .locator('.fi-in-entry-content'),
    ).toHaveText('summary.score')
    await expect(
        dialog
            .getByRole('group', { name: 'Rank' })
            .locator('.fi-in-entry-content'),
    ).toHaveText('footer.rank')
    expect(reads.map((read) => [read.component, read.arguments])).toEqual([
        [
            'summary.score',
            { components: ['summary.score', 'footer.rank'], group: 'metrics' },
        ],
    ])
})

const noteInput = (key) => ({
    type: 'text-input',
    key,
    props: { name: 'note', label: 'Note', type: 'text', required: true },
})

const heldLoads = (page) =>
    page.addInitScript(() => {
        const send = window.fetch.bind(window)
        window.loads = []
        window.fetch = (url, options) => {
            const request = JSON.parse(options.body)
            if (request.method !== 'filament:load') return send(url, options)
            return new Promise((resolve) => {
                window.loads.push({
                    component: request.component,
                    release: () => resolve(send(url, options)),
                })
            })
        }
    })

test('a deferred section in a loaded entry slot installs its fields in the form, which validates and focuses them', async (context) => {
    const details = {
        type: 'section',
        key: 'editor.score.details',
        props: { heading: 'Details' },
    }
    const methods = []
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'editor',
                props: { state: { note: '' }, submitActionLabel: 'Save' },
                schema: [lazyEntry('editor.score', 'Score')],
            },
        ],
        (request) => {
            methods.push([request.method, request.component, request.state])
            if (request.method === 'submit')
                return { result: null, errors: { note: ['Enter a note.'] } }
            if (request.component === 'editor.score')
                return {
                    result: {
                        ...loadedEntry('editor.score', 'Score', 42),
                        schema: [
                            {
                                type: 'slot',
                                props: { slot: 'belowContent' },
                                schema: [
                                    {
                                        ...details,
                                        lazyLoaded: {
                                            target: 'schema',
                                            fields: ['note'],
                                        },
                                    },
                                ],
                            },
                        ],
                    },
                }
            return {
                result: {
                    ...details,
                    schema: [noteInput('editor.score.details.note')],
                },
            }
        },
    )
    const score = page.getByRole('group', { name: 'Score' })
    const note = score.getByRole('textbox', { name: 'Note' })
    await expect(note).toBeVisible()
    await expect(score.locator('.fi-in-entry-content').first()).toHaveText('42')
    await expect(page.getByRole('group', { name: 'Score' })).toHaveCount(1)
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(note).toHaveAttribute('aria-invalid', 'true')
    await expect(note).toBeFocused()
    expect(methods).toEqual([
        ['filament:load', 'editor.score', { note: '' }],
        ['filament:load', 'editor.score.details', { note: '' }],
        ['submit', 'editor', { note: '' }],
    ])
})

test('a deferred entry body with fields submits their defaults and reveals the invalid field when it loads', async (context) => {
    const methods = []
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'editor',
                props: { state: { note: '' }, submitActionLabel: 'Save' },
                schema: [
                    {
                        ...lazyEntry('editor.score', 'Score'),
                        lazyLoaded: {
                            ...lazyEntry('editor.score', 'Score').lazyLoaded,
                            fields: ['note'],
                        },
                    },
                ],
            },
        ],
        (request) => {
            methods.push([request.method, request.state])
            if (request.method === 'submit')
                return { result: null, errors: { note: ['Enter a note.'] } }
            return {
                result: {
                    ...loadedEntry('editor.score', 'Score', 42),
                    schema: [noteInput('editor.score.note')],
                },
            }
        },
        heldLoads,
    )
    await expect.poll(() => page.evaluate(() => window.loads.length)).toBe(1)
    const save = page.getByRole('button', { name: 'Save' })
    await save.click()
    await expect(
        page.locator('[data-fi-deferred-error]').filter({
            has: page.getByRole('group', { name: 'Score' }),
        }),
    ).toHaveCount(1)
    await expect(save).toBeFocused()
    // The error reloads the entry at once, replacing the read that started before it.
    await expect.poll(() => page.evaluate(() => window.loads.length)).toBe(2)
    await page.evaluate(() => window.loads[1].release())
    const note = page.getByRole('textbox', { name: 'Note' })
    await expect(note).toHaveAttribute('aria-invalid', 'true')
    await expect(note).toBeFocused()
    await expect(
        page
            .getByRole('group', { name: 'Score' })
            .locator('.fi-in-entry-content')
            .first(),
    ).toHaveText('42')
    expect(methods).toEqual([
        ['submit', { note: '' }],
        ['filament:load', { note: '' }],
    ])
})

test('a form installs a grouped parent with an editable slot together with the nested member from the same read', async (context) => {
    const loads = []
    const slot = (child) => ({
        type: 'slot',
        props: { slot: 'belowContent' },
        schema: [
            {
                type: 'text-input',
                key: 'editor.parent.note',
                props: { name: 'note', label: 'Note', type: 'text' },
            },
            child,
        ],
    })
    const child = () => lazyEntry('editor.parent.child', 'Child', 'metrics')
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'editor',
                props: { state: { note: 'Draft' }, submitActionLabel: 'Save' },
                schema: [
                    {
                        ...lazyEntry('editor.parent', 'Parent', 'metrics'),
                        schema: [slot(child())],
                    },
                ],
            },
        ],
        (request) => {
            loads.push([request.component, request.arguments])
            return {
                result: [
                    {
                        ...loadedEntry(
                            'editor.parent',
                            'Parent',
                            'Loaded parent',
                        ),
                        schema: [slot(child())],
                    },
                    loadedEntry('editor.parent.child', 'Child', 'Loaded child'),
                ],
            }
        },
    )
    const content = (name) =>
        page
            .getByRole('group', { name, exact: true })
            .locator('.fi-in-entry-content')
            .first()
    await expect(content('Parent')).toHaveText('Loaded parent')
    await expect(content('Child')).toHaveText('Loaded child')
    await expect(page.getByRole('textbox', { name: 'Note' })).toHaveValue(
        'Draft',
    )
    await page.evaluate(
        () =>
            new Promise((resolve) =>
                requestAnimationFrame(() =>
                    requestAnimationFrame(() => setTimeout(resolve, 300)),
                ),
            ),
    )
    await expect(content('Child')).toHaveText('Loaded child')
    expect(loads).toEqual([
        [
            'editor.parent',
            {
                components: ['editor.parent', 'editor.parent.child'],
                group: 'metrics',
            },
        ],
    ])
})

test('a repeat submit retains a deferred entry slot field and resets its deferred body field', async (context) => {
    const initial = { note: '', reason: '' }
    const slot = {
        type: 'slot',
        props: { slot: 'belowContent' },
        schema: [
            {
                type: 'text-input',
                key: 'editor.score.note',
                props: { name: 'note', label: 'Note', type: 'text' },
            },
        ],
    }
    const entry = {
        ...lazyEntry('editor.score', 'Score'),
        lazyLoaded: {
            ...lazyEntry('editor.score', 'Score').lazyLoaded,
            fields: ['reason'],
        },
        schema: [slot],
    }
    const schema = [
        entry,
        {
            type: 'button',
            key: 'editor.repeat',
            props: {
                label: 'Repeat',
                submit: true,
                resetFormAfterSubmit: ['note'],
            },
        },
    ]
    const loads = []
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'editor',
                props: { state: initial, submitActionLabel: null },
                schema,
            },
        ],
        (request) => {
            if (request.method === 'filament:load') {
                loads.push(request.state)
                return {
                    result: {
                        ...loadedEntry('editor.score', 'Score', 42),
                        schema: [
                            slot,
                            {
                                type: 'text-input',
                                key: 'editor.score.reason',
                                props: {
                                    name: 'reason',
                                    label: 'Reason',
                                    type: 'text',
                                },
                            },
                        ],
                    },
                }
            }
            return {
                result: null,
                submitted: { state: initial, schema },
            }
        },
    )
    await page.getByRole('textbox', { name: 'Reason' }).fill('Drop this')
    await page.getByRole('textbox', { name: 'Note' }).fill('Keep this')
    await page.getByRole('button', { name: 'Repeat', exact: true }).click()
    await expect.poll(() => loads.length).toBe(2)
    expect(loads[1]).toEqual({ note: 'Keep this', reason: '' })
    await expect(page.getByRole('textbox', { name: 'Note' })).toHaveValue(
        'Keep this',
    )
    await expect(page.getByRole('textbox', { name: 'Reason' })).toHaveValue('')
})
