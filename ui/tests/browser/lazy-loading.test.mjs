import { test } from 'node:test'
import { expect } from 'playwright/test'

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
