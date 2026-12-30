import { test } from 'node:test'
import { expect } from 'playwright/test'

import { modalButton } from './fixtures/repeater.mjs'
import { refreshResponse, schemaPage } from './schema-page.mjs'

const total = (content, key = 'total', pollingInterval = 50) => ({
    type: 'text',
    key,
    props: { content },
    pollingInterval,
})

async function pauseClock(page) {
    await page.clock.install({ time: new Date('2026-01-01T12:00:00Z') })
    await page.clock.pauseAt(new Date('2026-01-01T12:01:00Z'))
}

test('simultaneous polls share a request and keep each target failure independent', async (context) => {
    const requests = []
    const page = await schemaPage(
        context,
        [
            total('Revenue', 'revenue', 1000),
            total('Private orders', 'orders', 1000),
            total('Last known forecast', 'forecast', 1000),
            total('Private customers', 'customers', 1000),
        ],
        (request) => {
            requests.push(request)
            return {
                result: [
                    {
                        component: 'revenue',
                        status: 200,
                        result: total('New revenue', 'revenue', 1000),
                    },
                    { component: 'orders', status: 403, result: null },
                    { component: 'forecast', status: 503, result: null },
                    { component: 'customers', status: 307, result: null },
                ],
            }
        },
        pauseClock,
    )
    await expect(page.getByText('Revenue', { exact: true })).toBeVisible()
    await page.clock.runFor(1010)
    await expect(page.getByText('New revenue', { exact: true })).toBeVisible()
    await expect(page.getByText('Private orders', { exact: true })).toHaveCount(
        0,
    )
    await expect(
        page.getByText('Private customers', { exact: true }),
    ).toHaveCount(0)
    await expect(
        page.getByText('This content is no longer available.'),
    ).toHaveCount(2)
    await expect(
        page.getByText('Last known forecast', { exact: true }),
    ).toBeVisible()
    expect(requests).toHaveLength(1)
    expect(requests[0].arguments).toEqual({
        components: ['revenue', 'orders', 'forecast', 'customers'],
    })
    expect(requests[0].state).toEqual({})
    expect(requests[0].form).toBe('')
})

test('polling batches stay within the page, form or mounted modal that owns their state', async (context) => {
    const requests = []
    const form = (key) => ({
        type: 'form',
        key,
        props: { state: { period: key }, submitActionLabel: null },
        schema: [
            {
                type: 'text-input',
                key: `${key}.period`,
                props: { name: 'period', label: `${key} period`, type: 'text' },
            },
            total(`${key} revenue`, `${key}.revenue`, 1000),
            total(`${key} orders`, `${key}.orders`, 1000),
        ],
    })
    const open = modalButton('open', { label: 'Open summary' })
    delete open.surfaces.modal.applyForm
    const page = await schemaPage(
        context,
        [
            total('Page revenue', 'revenue', 1000),
            total('Page orders', 'orders', 1000),
            form('left'),
            form('right'),
            open,
        ],
        (request) => {
            if (request.method === 'prepareSurface')
                return {
                    result: {
                        schema: [
                            total('Modal revenue', 'modalRevenue', 1000),
                            total('Modal orders', 'modalOrders', 1000),
                        ],
                    },
                }
            const read =
                request.method === 'readSurface'
                    ? request.arguments.request
                    : request
            requests.push(read)
            const response = refreshResponse(read, (key) =>
                total(
                    `Updated ${key}: ${read.state.period ?? 'page'}`,
                    key,
                    1000,
                ),
            )
            return request.method === 'readSurface'
                ? { result: response }
                : response
        },
        pauseClock,
    )
    await page.getByLabel('left period').fill('Unsaved')
    await page
        .getByRole('button', { name: 'Open summary', exact: true })
        .click()
    await expect(
        page.getByRole('dialog').getByText('Modal orders', { exact: true }),
    ).toBeVisible()
    await page.clock.runFor(1010)
    await expect(
        page
            .getByRole('dialog')
            .getByText('Updated modalOrders: page', { exact: true }),
    ).toBeVisible()
    await page
        .getByRole('button', { name: 'Close dialog', exact: true })
        .click()
    await expect(
        page.getByText('Updated left.orders: Unsaved', { exact: true }),
    ).toBeVisible()
    await expect(
        page.getByText('Updated right.orders: right', { exact: true }),
    ).toBeVisible()
    await expect(
        page.getByText('Updated orders: page', { exact: true }),
    ).toBeVisible()
    await expect(page.getByLabel('left period')).toHaveValue('Unsaved')
    expect(
        requests.find((request) => request.component === 'revenue').form,
    ).toBe('')
    expect(
        requests.find((request) => request.component === 'modalRevenue').form,
    ).toBe('')
    expect(
        requests
            .map((request) => request.arguments.components.join(','))
            .sort((first, second) => first.localeCompare(second)),
    ).toEqual([
        'left.revenue,left.orders',
        'modalRevenue,modalOrders',
        'revenue,orders',
        'right.revenue,right.orders',
    ])
})

test('polling splits a large set of simultaneous targets at the server batch limit', async (context) => {
    const requests = []
    const page = await schemaPage(
        context,
        Array.from({ length: 51 }, (_, index) =>
            total(`Original ${index}`, `item${index}`, 1000),
        ),
        (request) => {
            requests.push(request)
            return refreshResponse(request, (key) =>
                total(`Updated ${key}`, key, 1000),
            )
        },
        pauseClock,
    )
    await expect(page.getByText('Original 50', { exact: true })).toBeVisible()
    await page.clock.runFor(1010)
    await expect(
        page.getByText('Updated item50', { exact: true }),
    ).toBeVisible()
    await expect(page.getByText(/^Updated item/)).toHaveCount(51)
    expect(requests).toHaveLength(2)
    expect(requests[0].arguments.components).toHaveLength(50)
    expect(requests[1].component).toBe('item50')
    expect(requests[1].arguments).toEqual({})
})

test('removing one target does not cancel its batch neighbors', async (context) => {
    const releaseParent = Promise.withResolvers()
    const releaseBatch = Promise.withResolvers()
    context.after(() => {
        releaseParent.resolve()
        releaseBatch.resolve()
    })
    const page = await schemaPage(
        context,
        [
            {
                type: 'section',
                key: 'summary',
                props: { heading: 'Summary' },
                pollingInterval: 500,
                schema: [total('Removed child', 'summary.child', 1000)],
            },
            total('Retained neighbor', 'neighbor', 1000),
        ],
        () => ({}),
        pauseClock,
    )
    const batches = []
    await page.route('http://filament.test/', async (route) => {
        if (route.request().method() !== 'POST') return route.fallback()
        const request = route.request().postDataJSON()
        if (request.component === 'summary') {
            await releaseParent.promise
            return route.fulfill({
                json: {
                    result: {
                        type: 'section',
                        key: 'summary',
                        props: { heading: 'Summary' },
                        schema: [],
                    },
                },
            })
        }
        batches.push(request)
        await releaseBatch.promise
        await route.fulfill({
            json: refreshResponse(request, (key) =>
                total(
                    key === 'neighbor' ? 'Updated neighbor' : 'Stale child',
                    key,
                    1000,
                ),
            ),
        })
    })
    await expect(page.getByText('Removed child', { exact: true })).toBeVisible()
    await page.clock.runFor(1010)
    await expect.poll(() => batches.length).toBe(1)
    expect(batches[0].arguments.components).toEqual([
        'summary.child',
        'neighbor',
    ])
    releaseParent.resolve()
    await expect(page.getByText('Removed child', { exact: true })).toHaveCount(
        0,
    )
    releaseBatch.resolve()
    await expect(
        page.getByText('Updated neighbor', { exact: true }),
    ).toBeVisible()
    await expect(page.getByText('Stale child', { exact: true })).toHaveCount(0)
})

test('polling refreshes a read-only component without submitting its sibling draft', async (context) => {
    const requests = []
    const page = await schemaPage(
        context,
        [
            total('Original'),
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
                ],
            },
        ],
        (request) => {
            requests.push(request)
            return { result: total(`Read ${requests.length}`) }
        },
    )
    await page.getByLabel('Name').fill('Unsaved')
    await expect(page.getByText(/Read [2-9]/)).toBeVisible()
    await expect(page.getByLabel('Name')).toHaveValue('Unsaved')
    expect(
        requests.every((request) => request.method === 'filament:refresh'),
    ).toBe(true)
})

test('typing in a sibling field keeps refreshed form content and keeps polling', async (context) => {
    const requests = []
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
                    total('Original', 'editor.total'),
                ],
            },
        ],
        (request) => {
            requests.push(request)
            return { result: total(`Read ${requests.length}`, 'editor.total') }
        },
    )
    await expect(page.getByText(/^Read \d+$/)).toBeVisible()
    const before = requests.length
    await page.getByLabel('Name').pressSequentially('Unsaved draft', {
        delay: 40,
    })
    expect(requests.length).toBeGreaterThan(before)
    await expect(page.getByText(/^Read \d+$/)).toBeVisible()
    await expect(page.getByText('Original', { exact: true })).toHaveCount(0)
    await expect.poll(() => requests.at(-1).state.name).toBe('Unsaved draft')
})

test('polling batches use form state and discard responses for an older filter', async (context) => {
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'filters',
                props: {
                    state: { period: 'month' },
                    submitActionLabel: 'Apply',
                },
                schema: [
                    {
                        type: 'text-input',
                        key: 'filters.period',
                        props: {
                            name: 'period',
                            label: 'Period',
                            type: 'text',
                        },
                    },
                    total('Initial', 'filters.total'),
                    total('Initial orders', 'filters.orders'),
                ],
            },
        ],
        (request) =>
            refreshResponse(request, (key) => total(request.state.period, key)),
        pauseClock,
    )
    let release
    const waiting = new Promise((resolve) => {
        release = resolve
    })
    let first = true
    let next
    const nextReady = new Promise((resolve) => {
        next = resolve
    })
    await page.route('http://filament.test/', async (route) => {
        if (route.request().method() !== 'POST') return route.fallback()
        if (!first) {
            await nextReady
            return route.fallback()
        }
        const request = route.request().postDataJSON()
        first = false
        expect(request.arguments.components).toEqual([
            'filters.total',
            'filters.orders',
        ])
        await waiting
        await route.fulfill({
            json: refreshResponse(request, (key) => total('Old month', key)),
        })
    })
    await page.clock.runFor(60)
    await expect.poll(() => first).toBe(false)
    await page.getByLabel('Period').fill('year')
    let fulfilled = false
    page.on('requestfinished', () => {
        fulfilled = true
    })
    release()
    await expect.poll(() => fulfilled).toBe(true)
    await page.clock.runFor(100)
    await expect(page.getByText('Old month', { exact: true })).toHaveCount(0)
    next()
    await page.clock.runFor(60)
    await expect(page.getByText('year', { exact: true })).toHaveCount(2)
    await expect(page.getByLabel('Period')).toHaveValue('year')
})

test('polling waits for a completed read and keeps content through a temporary failure', async (context) => {
    const page = await schemaPage(context, [total('Original')], () => ({
        result: total('Recovered'),
    }))
    let reads = 0
    let release
    const waiting = new Promise((resolve) => {
        release = resolve
    })
    await page.route('http://filament.test/', async (route) => {
        if (route.request().method() !== 'POST') return route.fallback()
        reads++
        if (reads !== 1) return route.fallback()
        await waiting
        await route.fulfill({ status: 503, body: 'Unavailable' })
    })
    await expect.poll(() => reads).toBe(1)
    await page.waitForTimeout(200)
    expect(reads).toBe(1)
    await expect(page.getByText('Original', { exact: true })).toBeVisible()
    release()
    await expect(page.getByText('Recovered', { exact: true })).toBeVisible()
})

test('polling pauses for hidden content and offline tabs and resumes without overlapping reads', async (context) => {
    let reads = 0
    const page = await schemaPage(context, [total('Original')], () => ({
        result: total(`Read ${++reads}`),
    }))
    await expect.poll(() => reads).toBeGreaterThan(0)
    await page.evaluate(() => {
        document.querySelector('main').hidden = true
    })
    await page.waitForTimeout(100)
    const hiddenReads = reads
    await page.waitForTimeout(150)
    expect(reads).toBe(hiddenReads)
    await page.evaluate(() => {
        document.querySelector('main').hidden = false
    })
    await expect.poll(() => reads).toBeGreaterThan(hiddenReads)
    await page.context().setOffline(true)
    await page.waitForTimeout(100)
    const offlineReads = reads
    await page.waitForTimeout(150)
    expect(reads).toBe(offlineReads)
    await page.context().setOffline(false)
    await expect.poll(() => reads).toBeGreaterThan(offlineReads)
})

for (const status of [403, 302]) {
    test(`a ${status} refusal stays cleared after a sibling draft changes`, async (context) => {
        const page = await schemaPage(
            context,
            [
                {
                    type: 'form',
                    key: 'filters',
                    props: {
                        state: { period: 'month' },
                        submitActionLabel: null,
                    },
                    schema: [
                        {
                            type: 'text-input',
                            key: 'filters.period',
                            props: {
                                name: 'period',
                                label: 'Period',
                                type: 'text',
                            },
                        },
                        total('Private revenue', 'filters.total', 250),
                    ],
                },
            ],
            () => ({ result: total('Private revenue', 'filters.total', 250) }),
        )
        let reads = 0
        let logins = 0
        await page.route('http://filament.test/login', async (route) => {
            logins++
            await route.fulfill({ contentType: 'text/html', body: 'Sign in' })
        })
        await page.route('http://filament.test/', async (route) => {
            if (route.request().method() !== 'POST') return route.fallback()
            reads++
            await route.fulfill({
                status,
                headers: status === 302 ? { location: '/login' } : {},
                body: 'Forbidden',
            })
        })
        await expect(
            page.getByText('Private revenue', { exact: true }),
        ).toHaveCount(0)
        await page.getByLabel('Period').fill('year')
        await page.waitForTimeout(350)
        await expect(
            page.getByText('Private revenue', { exact: true }),
        ).toHaveCount(0)
        await expect(
            page.getByText('This content is no longer available.'),
        ).toBeVisible()
        expect(reads).toBe(1)
        expect(logins).toBe(0)
    })
}

test('a server interval callback can stop polling without removing its content', async (context) => {
    let reads = 0
    const page = await schemaPage(context, [total('Original')], () => {
        reads++
        return {
            result: {
                type: 'text',
                key: 'total',
                props: { content: 'Finished' },
            },
        }
    })
    await expect(page.getByText('Finished', { exact: true })).toBeVisible()
    await page.waitForTimeout(200)
    expect(reads).toBe(1)
})

test('polling and realtime serialize reads of the same component', async (context) => {
    let reads = 0
    const component = {
        ...total('Original'),
        realtime: { channel: 'private-project', scope: 'project' },
    }
    const page = await schemaPage(
        context,
        [component],
        () => ({
            result: { ...component, props: { content: `Read ${++reads}` } },
        }),
        (page) =>
            page.addInitScript(() => {
                const events = new EventTarget()
                const subscription = {
                    subscribed: true,
                    subscriptionPending: false,
                    bind: (name, listener) =>
                        events.addEventListener(name, listener),
                    unbind: (name, listener) =>
                        events.removeEventListener(name, listener),
                }
                window.signal = () =>
                    events.dispatchEvent(new Event('filament.subject.changed'))
                window.realtime = () => ({
                    connection: { state: 'connected', socket_id: '1.2' },
                    subscribe: () => subscription,
                    unsubscribe() {},
                    connect() {},
                    disconnect() {},
                })
            }),
    )
    await expect.poll(() => reads).toBeGreaterThan(0)
    let active = 0
    let maximumActive = 0
    let completed = 0
    await page.route('http://filament.test/', async (route) => {
        if (route.request().method() !== 'POST') return route.fallback()
        active++
        maximumActive = Math.max(maximumActive, active)
        await new Promise((resolve) => setTimeout(resolve, 150))
        active--
        completed++
        await route.fulfill({
            json: { result: { ...component, props: { content: 'Updated' } } },
        })
    })
    await expect.poll(() => active).toBe(1)
    await page.evaluate(() => {
        window.signal()
    })
    await expect(page.getByText('Updated', { exact: true })).toBeVisible()
    await expect.poll(() => completed).toBeGreaterThan(1)
    expect(maximumActive).toBe(1)
})

test('a child response cannot replace the new definition returned by its parent', async (context) => {
    const parent = (child, pollingInterval) => ({
        type: 'section',
        key: 'summary',
        props: { heading: 'Summary' },
        pollingInterval,
        schema: [child],
    })
    const firstParent = Promise.withResolvers()
    const firstChild = Promise.withResolvers()
    const releaseChild = Promise.withResolvers()
    context.after(() => releaseChild.resolve())
    const page = await schemaPage(
        context,
        [parent(total('Original', 'summary.total', 300), 200)],
        () => ({}),
    )
    await page.route('http://filament.test/', async (route) => {
        if (route.request().method() !== 'POST') return route.fallback()
        const request = route.request().postDataJSON()
        if (request.component === 'summary') {
            firstParent.resolve()
            await firstChild.promise
            return route.fulfill({
                json: {
                    result: parent(
                        total('New definition', 'summary.total', 5000),
                    ),
                },
            })
        }
        await firstParent.promise
        firstChild.resolve()
        await releaseChild.promise
        await route.fulfill({
            json: { result: total('Old definition', 'summary.total') },
        })
    })
    await expect(
        page.getByText('New definition', { exact: true }),
    ).toBeVisible()
    releaseChild.resolve()
    await page.waitForTimeout(200)
    await expect(
        page.getByText('New definition', { exact: true }),
    ).toBeVisible()
    await expect(page.getByText('Old definition', { exact: true })).toHaveCount(
        0,
    )
})

for (const keepsPolling of [true, false]) {
    test(`an older parent response cannot resurrect a refused child when polling is ${keepsPolling ? 'kept' : 'removed'}`, async (context) => {
        const releaseParent = Promise.withResolvers()
        context.after(() => releaseParent.resolve())
        const child = total('Private details', 'summary.private', 1000)
        const parent = (child) => ({
            type: 'section',
            key: 'summary',
            props: { heading: 'Summary' },
            pollingInterval: 500,
            schema: [child],
        })
        const page = await schemaPage(
            context,
            [parent(child)],
            () => ({}),
            pauseClock,
        )
        let childReads = 0
        let parentReads = 0
        await page.route('http://filament.test/', async (route) => {
            if (route.request().method() !== 'POST') return route.fallback()
            const request = route.request().postDataJSON()
            if (request.component === 'summary') {
                parentReads++
                if (parentReads === 1) await releaseParent.promise
                return route.fulfill({
                    json: {
                        result: {
                            ...parent({
                                ...total(
                                    parentReads === 1
                                        ? 'Stale private details'
                                        : 'Current private details',
                                    'summary.private',
                                ),
                                pollingInterval: keepsPolling
                                    ? 1000
                                    : undefined,
                            }),
                            pollingInterval: 5000,
                        },
                    },
                })
            }
            childReads++
            await route.fulfill({ status: 403, body: 'Access revoked' })
        })
        await expect(
            page.getByText('Private details', { exact: true }),
        ).toBeVisible()
        await page.clock.runFor(1010)
        await expect(
            page.getByText('This content is no longer available.'),
        ).toBeVisible()
        const parentResponse = page.waitForResponse(
            (response) =>
                response.request().postDataJSON()?.component === 'summary',
        )
        releaseParent.resolve()
        await parentResponse
        await expect(
            page.getByText('Stale private details', { exact: true }),
        ).toHaveCount(0)
        await expect(
            page.getByText('This content is no longer available.'),
        ).toBeVisible()
        await page.clock.runFor(1100)
        expect(childReads).toBe(1)
        await page.clock.runFor(3910)
        await expect(
            page.getByText('Current private details', { exact: true }),
        ).toBeVisible()
    })
}

test('polling starts when an initially expression-hidden branch is revealed locally', async (context) => {
    let reads = 0
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'filters',
                props: { state: { period: 'hidden' }, submitActionLabel: null },
                schema: [
                    {
                        type: 'text-input',
                        key: 'filters.period',
                        props: {
                            name: 'period',
                            label: 'Period',
                            type: 'text',
                        },
                    },
                    {
                        type: 'section',
                        props: {},
                        hiddenWhen: {
                            eq: [{ state: 'period' }, { value: 'hidden' }],
                        },
                        schema: [total('Hidden total', 'filters.total')],
                    },
                ],
            },
        ],
        () => ({ result: total(`Read ${++reads}`, 'filters.total') }),
    )
    await page.waitForTimeout(200)
    expect(reads).toBe(0)
    await page.getByLabel('Period').fill('shown')
    await expect(page.getByText(/Read [1-9]/)).toBeVisible()
})

test('page-owned modal polling uses its mounted read transport and stops on close', async (context) => {
    let reads = 0
    const open = modalButton('open', { label: 'Open summary' })
    delete open.surfaces.modal.applyForm
    const page = await schemaPage(context, [open], (request) => {
        if (request.method === 'prepareSurface')
            return { result: { schema: [total('Original')] } }
        expect(request.method).toBe('readSurface')
        expect(request.arguments.request.method).toBe('filament:refresh')
        return { result: { result: total(`Read ${++reads}`) } }
    })
    await page
        .getByRole('button', { name: 'Open summary', exact: true })
        .click()
    await expect(page.getByRole('dialog').getByText(/Read [1-9]/)).toBeVisible()
    await page
        .getByRole('button', { name: 'Close dialog', exact: true })
        .click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    const closedReads = reads
    await page.waitForTimeout(200)
    expect(reads).toBe(closedReads)
})

test('polling continues when realtime is disabled on the same target', async (context) => {
    let reads = 0
    const component = {
        ...total('Original'),
        realtime: { channel: 'private-project', scope: 'project' },
    }
    const page = await schemaPage(context, [component], (request) => {
        expect(request.method).toBe('filament:refresh')
        return { result: total(`Read ${++reads}`) }
    })
    await expect(page.getByText(/Read [2-9]/)).toBeVisible()
    await expect(
        page.getByText('This content is no longer available.'),
    ).toHaveCount(0)
})

for (const slot of [false, true]) {
    test(`an empty nested polling list starts without adding empty ${slot ? 'footer' : 'body'} layout`, async (context) => {
        let populated = false
        const list = {
            type: 'unordered-list',
            key: 'items',
            props: {},
            pollingInterval: 250,
            schema: [],
        }
        const page = await schemaPage(
            context,
            [
                {
                    type: 'section',
                    props: { heading: 'Summary', collapsible: true },
                    schema: slot
                        ? [
                              {
                                  type: 'slot',
                                  props: { slot: 'footer' },
                                  schema: [list],
                              },
                          ]
                        : [list],
                },
            ],
            () => ({
                result: {
                    ...list,
                    schema: populated
                        ? [{ type: 'text', props: { content: 'First item' } }]
                        : [],
                },
            }),
        )
        await expect(page.locator('.fi-section-content')).toHaveCount(0)
        await expect(page.locator('.fi-section-footer')).toHaveCount(0)
        populated = true
        await expect(
            page.getByText('First item', { exact: true }),
        ).toBeVisible()
        await expect(page.getByRole('listitem')).toHaveCount(1)
    })
}

for (const status of [200, 503]) {
    test(`combined polling waits a full interval after a slow ${status} response`, async (context) => {
        const component = {
            ...total('Original', 'total', 200),
            realtime: { channel: 'private-project', scope: 'project' },
        }
        const release = Promise.withResolvers()
        context.after(() => release.resolve())
        const page = await schemaPage(
            context,
            [component],
            () => ({ result: component }),
            (page) =>
                page.addInitScript(() => {
                    const events = new EventTarget()
                    window.ready = () =>
                        events.dispatchEvent(
                            new Event('pusher:subscription_succeeded'),
                        )
                    window.realtime = () => ({
                        connection: { state: 'connected', socket_id: '1.2' },
                        subscribe: () => ({
                            subscribed: false,
                            subscriptionPending: false,
                            bind: (name, listener) =>
                                events.addEventListener(name, listener),
                            unbind: (name, listener) =>
                                events.removeEventListener(name, listener),
                        }),
                        unsubscribe() {},
                        connect() {},
                        disconnect() {},
                    })
                }),
        )
        const starts = []
        let finished
        await page.route('http://filament.test/', async (route) => {
            if (route.request().method() !== 'POST') return route.fallback()
            starts.push(Date.now())
            if (starts.length === 1) {
                await release.promise
                finished = Date.now()
            }
            await route.fulfill({
                status,
                json: status === 200 ? { result: component } : {},
            })
        })
        await page.evaluate(() => window.ready())
        await expect.poll(() => starts.length).toBe(1)
        await page.waitForTimeout(300)
        expect(starts.length).toBe(1)
        release.resolve()
        await expect.poll(() => starts.length).toBeGreaterThan(1)
        expect(starts[1] - finished).toBeGreaterThanOrEqual(180)
    })
}

test('a single poll during live filter edits refreshes the accepted rows if validation fails', async (context) => {
    const props = {
        columns: [{ name: 'name', label: 'Project', sortable: false }],
        records: [],
        filtersLayout: 'above_content',
        deferredFilters: false,
        filters: [
            {
                type: 'text-input',
                props: { name: 'name', label: 'Name', type: 'text' },
            },
        ],
        page: 1,
        perPage: 10,
        paginationPageOptions: [],
        sort: null,
        direction: 'asc',
        total: 0,
        hasRecordUrl: false,
    }
    const table = { type: 'table', key: 'projects', props }
    const reads = []
    const page = await schemaPage(
        context,
        [{ ...table, pollingInterval: 1000 }],
        (request) => {
            if (request.method === 'filament:refresh') return { result: table }
            reads.push(request.arguments.filters)
            return {
                result: { ...props, appliedFilters: request.arguments.filters },
            }
        },
        pauseClock,
    )
    const name = page.getByLabel('Name', { exact: true })
    await name.fill('Oak')
    await page.clock.runFor(900)
    await expect(page.getByText('Name: Oak')).toBeVisible()
    await page.route('http://filament.test/', (route) => {
        const value = route.request().postDataJSON().arguments?.filters?.name
        if (!value?.includes('?')) return route.fallback()
        reads.push({ name: value })
        return route.fulfill({
            status: 422,
            json: { errors: { 'arguments.filters.name': ['Enter a name.'] } },
        })
    })
    const poll = page.waitForResponse(
        (response) =>
            response.request().postDataJSON().method === 'filament:refresh',
    )
    await name.fill('?')
    await page.clock.runFor(110)
    await poll
    await name.fill('??')
    await name.fill('???')
    await page.clock.runFor(800)
    await expect(
        page.getByRole('group').getByText('Enter a name.'),
    ).toBeVisible()
    await expect
        .poll(() => reads)
        .toEqual([{ name: 'Oak' }, { name: '???' }, { name: 'Oak' }])
    await expect(name).toHaveValue('???')
})

test('a table inside a polled section keeps its searches, page and draft filters', async (context) => {
    const row = (name) => ({
        key: name,
        cells: [{ type: 'text-column', props: { state: name } }],
    })
    const table = {
        type: 'table',
        key: 'overview.projects',
        props: {
            searchable: true,
            search: 'Initial',
            searchDebounce: 0,
            columns: [
                {
                    name: 'name',
                    label: 'Name',
                    sortable: false,
                    individuallySearchable: true,
                },
            ],
            activeTab: 'recent',
            grouping: '',
            records: [row('Page 1')],
            filters: [],
            filterForms: {
                project: [
                    {
                        type: 'text-input',
                        props: {
                            name: 'name',
                            label: 'Project name',
                            type: 'text',
                        },
                    },
                    {
                        type: 'text-input',
                        props: { name: 'owner', label: 'Owner', type: 'text' },
                    },
                ],
            },
            page: 1,
            perPage: 1,
            paginationPageOptions: [1],
            sort: null,
            direction: 'asc',
            total: 3,
            hasRecordUrl: false,
        },
        schema: [],
    }
    let polls = 0
    const section = (heading) => ({
        type: 'section',
        key: 'overview',
        props: { heading },
        pollingInterval: 300,
        schema: [table],
    })
    const page = await schemaPage(
        context,
        [section('Overview')],
        ({ method, arguments: selection }) =>
            method === 'filament:refresh'
                ? { result: section(`Overview ${++polls}`) }
                : {
                      result: {
                          ...table.props,
                          page: selection.page,
                          search: selection.search,
                          columnSearches: selection.columnSearches,
                          records: [row(`Page ${selection.page}`)],
                      },
                  },
    )
    const search = page.getByRole('searchbox', { name: 'Search', exact: true })
    await search.clear()
    await expect(page.getByText('Search: Initial')).toHaveCount(0)
    const cleared = polls
    await expect.poll(() => polls).toBeGreaterThan(cleared + 1)
    await expect(search).toHaveValue('')
    await search.fill('Page')
    await expect(page.getByText('Search: Page')).toBeVisible()
    await page.getByRole('searchbox', { name: 'Search Name' }).fill('ag')
    await expect(page.getByText('Name: ag')).toBeVisible()
    await page.getByRole('button', { name: 'Next' }).click()
    await expect(page.getByText('Page 2')).toBeVisible()
    await page.getByRole('button', { name: 'Filters', exact: true }).click()
    const name = page.getByLabel('Project name')
    await name.fill('Oak')
    const after = polls
    await expect.poll(() => polls).toBeGreaterThan(after + 1)
    await expect(
        page.getByRole('heading', { name: /^Overview \d+$/ }),
    ).toBeVisible()
    await expect(page.getByText('Page 2')).toBeVisible()
    await expect(name).toHaveValue('Oak')
    await expect(name).toBeFocused()

    // The page briefly disappears, but exists again before the slow read finishes.
    const pending = []
    await page.route('http://filament.test/', (route) => {
        if (route.request().postDataJSON().method === 'getRecords')
            pending.push(route)
        else return route.fallback()
    })
    await expect.poll(() => pending.length).toBe(1)
    expect(pending[0].request().postDataJSON().arguments).toMatchObject({
        search: 'Page',
        columnSearches: { name: 'ag' },
        grouping: '',
    })
    const started = polls
    await expect.poll(() => polls).toBeGreaterThan(started + 1)
    expect(pending).toHaveLength(1)
    await pending[0].fulfill({ json: { result: { ...table.props, total: 1 } } })
    await expect
        .poll(() => pending[1]?.request().postDataJSON().arguments.page)
        .toBe(2)
    expect(pending[1].request().postDataJSON().arguments.tab).toBe('recent')
    await pending[1].fulfill({
        json: {
            result: {
                ...table.props,
                page: 2,
                records: [row('Restored')],
                appliedFilters: { project: { owner: 'Jo' } },
            },
        },
    })
    await expect(page.getByText('Restored')).toBeVisible()
    await expect(name).toHaveValue('Oak')
    await expect(page.getByLabel('Owner', { exact: true })).toHaveValue('Jo')
    await expect.poll(() => pending.length).toBe(3)
    await page.getByRole('button', { name: 'Apply filters' }).click()
    await expect
        .poll(() => pending[3]?.request().postDataJSON().arguments.filters)
        .toEqual({ project: { name: 'Oak', owner: 'Jo' } })
    expect(pending[3].request().postDataJSON().arguments.grouping).toBe('')
})
