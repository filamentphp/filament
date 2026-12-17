import { test } from 'node:test'
import { expect } from 'playwright/test'

import { checkAccessibility, schemaPage } from './schema-page.mjs'

const summary = (content) => ({
    type: 'text',
    key: 'summary',
    props: { content },
    realtime: { channel: 'private-project', scope: 'viewer' },
})

function setup(page) {
    return page.addInitScript(() => {
        window.connections = 0
        window.realtime = ({ customHandler }) => {
            window.connections++
            const events = new EventTarget()
            window.signal = (name) => events.dispatchEvent(new Event(name))
            const channel = {
                state: 'connected',
                socket_id: '12.34',
                subscribed: false,
                subscriptionPending: false,
                bind: (name, listener) =>
                    events.addEventListener(name, listener),
                unbind: (name, listener) =>
                    events.removeEventListener(name, listener),
            }
            channel.bind('pusher:subscription_succeeded', () => {
                channel.subscribed = true
                channel.subscriptionPending = false
            })
            return {
                connection: channel,
                subscribe(channelName) {
                    window.join = (socketId) => {
                        channel.socket_id = socketId
                        channel.subscriptionPending = true
                        channel.subscribed = false
                        window.grant = null
                        customHandler(
                            { channelName, socketId },
                            (error, grant) => {
                                if (error) {
                                    channel.subscriptionPending = false
                                    window.joinFailed = true
                                    window.signal('pusher:subscription_error')
                                } else window.grant = grant
                            },
                        )
                    }
                    if (
                        channel.state === 'connected' &&
                        !channel.subscriptionPending
                    )
                        window.join(channel.socket_id)
                    return channel
                },
                unsubscribe: (name) => {
                    window.left = name
                },
                connect() {
                    channel.state = 'connected'
                    window.connections++
                    window.join('56.78')
                },
                disconnect: () => {
                    channel.state = 'disconnected'
                    window.connections--
                },
            }
        }
    })
}

test('without a client, the summary refreshes on mount and on return to the tab', async (context) => {
    let content = 'Mounted'
    const page = await schemaPage(context, [summary('Original')], () => ({
        result: summary(content),
    }))
    await expect(page.getByText('Mounted')).toBeVisible()
    content = 'Updated'
    await page.evaluate(() =>
        document.dispatchEvent(new Event('visibilitychange')),
    )
    await expect(page.getByText('Updated')).toBeVisible()
})

test('another component can authorize the shared channel when the first request fails', async (context) => {
    const title = (content) => ({
        ...summary(content),
        key: 'title',
        realtime: { channel: 'private-project', scope: 'title' },
    })
    const page = await schemaPage(
        context,
        [summary('Original'), title('Draft')],
        ({ method, component }) => ({
            result:
                method === 'filament:authorizeRealtime'
                    ? { auth: component }
                    : component === 'title'
                      ? title('Published')
                      : summary('Updated'),
        }),
        setup,
    )
    await page.waitForFunction(() => window.grant?.auth === 'summary')
    await page.route('http://filament.test/', (route) =>
        route.request().postDataJSON().component === 'summary'
            ? route.fulfill({ status: 422 })
            : route.fallback(),
    )
    await page.evaluate(() => window.join('56.78'))
    await page.waitForFunction(() => window.grant?.auth === 'title')
    await page.evaluate(() => window.signal('pusher:subscription_succeeded'))
    await expect(page.getByText('Published')).toBeVisible()
    await expect(page.getByText('Original')).toBeVisible()
})

test('refreshing a nested list preserves the draft and its original edit baseline', async (context) => {
    const warnings = (schema) => ({
        type: 'unordered-list',
        key: 'warnings',
        realtime: { channel: 'private-project', scope: 'warnings' },
        props: { size: null },
        schema,
    })
    let items = []
    let submitted
    const page = await schemaPage(
        context,
        [
            { type: 'group', props: {}, schema: [warnings([])] },
            {
                type: 'form',
                key: 'settings',
                props: {
                    state: { title: 'Original' },
                    editBaseline: 'opening',
                    submitActionLabel: 'Save',
                },
                schema: [
                    {
                        type: 'text-input',
                        key: 'settings.title',
                        props: { name: 'title', label: 'Title', type: 'text' },
                    },
                ],
            },
        ],
        (request) => {
            if (request.method === 'submit') {
                submitted = request
                return {
                    result: null,
                    conflict: {
                        fields: [
                            {
                                path: 'title',
                                token: 'changed',
                                draft: request.state.title,
                                saved: 'Published',
                            },
                        ],
                    },
                }
            }
            return {
                result:
                    request.method === 'filament:refreshSubject'
                        ? warnings(items)
                        : { auth: 'signed' },
            }
        },
        setup,
    )
    const title = page.getByRole('textbox', { name: 'Title' })
    await title.fill('Private draft')
    await expect(page.locator('main > .fi-sc > .fi-sc-item')).toHaveCount(1)
    await expect
        .poll(() => page.evaluate(() => window.grant?.auth))
        .toBe('signed')
    items = [{ type: 'text', props: { content: 'Overdue' } }]
    await page.evaluate(() => window.signal('pusher:subscription_succeeded'))
    await expect(page.getByRole('listitem')).toHaveText('Overdue')
    items = [{ type: 'text', hidden: true, props: {} }]
    await page.evaluate(() => window.signal('filament.subject.changed'))
    await expect(page.locator('main > .fi-sc > .fi-sc-item')).toHaveCount(1)
    items = [{ type: 'text', props: { content: 'Unassigned' } }]
    await page.evaluate(() => window.signal('filament.subject.changed'))
    await expect(page.getByRole('listitem')).toHaveText('Unassigned')
    await expect(title).toHaveValue('Private draft')
    await expect(title).toBeFocused()

    // The final write happened without another notification.
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByRole('radio', { name: /Published/ })).toBeVisible()
    expect(submitted.editBaseline).toBe('opening')
    expect(submitted.state).toEqual({ title: 'Private draft' })
})

test('a section refresh preserves disclosure and uses the newest child snapshot', async (context) => {
    const project = (heading, owner = 'Owner') => ({
        type: 'section',
        key: 'project',
        props: { heading, collapsible: true },
        realtime: { channel: 'private-project', scope: 'project' },
        schema: [
            {
                ...summary(owner),
                key: 'project.owner',
                realtime: { channel: 'private-owner', scope: 'owner' },
            },
        ],
    })
    const page = await schemaPage(
        context,
        [project('Original')],
        () => ({ result: project('Updated') }),
        async (page) => {
            await page.addInitScript(() => {
                window.joins = []
                window.realtime = () => {
                    const channels = new Map()
                    window.signal = (
                        name,
                        event = 'filament.subject.changed',
                    ) => {
                        const channel = channels.get(name)
                        channel.subscriptionPending = false
                        channel.dispatchEvent(new Event(event))
                    }
                    return {
                        connection: {
                            state: 'connected',
                            bind() {},
                            unbind() {},
                        },
                        subscribe(name) {
                            window.joins.push(name)
                            const channel = new EventTarget()
                            channel.bind =
                                channel.addEventListener.bind(channel)
                            channel.unbind =
                                channel.removeEventListener.bind(channel)
                            channel.subscriptionPending = true
                            channels.set(name, channel)
                            return channel
                        },
                        unsubscribe() {},
                        connect() {},
                        disconnect() {},
                    }
                }
            })
        },
    )
    const toggle = page.getByRole('button')
    await toggle.click()
    await expect(toggle).toHaveAttribute('aria-expanded', 'false')
    await page.evaluate(() =>
        window.signal('private-project', 'pusher:subscription_succeeded'),
    )
    await expect(page.getByRole('heading', { name: 'Updated' })).toBeVisible()
    await expect(toggle).toHaveAttribute('aria-expanded', 'false')
    await expect(toggle).toBeFocused()
    await toggle.click()

    await page.evaluate(() => {
        const pending = new Map()
        window.fetch = (_, options) =>
            new Promise((resolve) => {
                pending.set(JSON.parse(options.body).component, resolve)
            })
        window.answer = (key, result) => {
            pending.get(key)(
                typeof result === 'number'
                    ? new Response(null, { status: result })
                    : Response.json({ result }),
            )
            pending.delete(key)
        }
        window.signal('private-owner', 'pusher:subscription_succeeded')
    })
    await page.evaluate(
        (owner) => window.answer('project.owner', owner),
        project('Updated', 'Alex').schema[0],
    )
    await expect(page.getByText('Alex')).toBeVisible()
    await page.evaluate(
        (result) => {
            window.signal('private-owner')
            window.signal('private-project')
            window.answer('project', result)
        },
        project('Confidential', 'Private'),
    )
    await expect(page.getByText('Private')).toBeVisible()
    await page.evaluate(
        (owner) => window.answer('project.owner', owner),
        project('Updated', 'Sam').schema[0],
    )
    await expect(page.getByText('Private')).toBeVisible()

    // Settle the newer parent and the superseded child before React commits either response.
    await page.evaluate(
        (result) => {
            window.signal('private-owner')
            window.signal('private-project')
            window.signal('private-owner')
            window.answer('project', result)
            window.answer('project.owner', 404)
        },
        project('Updated', 'Taylor'),
    )
    await expect(page.getByText('Taylor')).toBeVisible()
    await expect
        .poll(() => page.evaluate(() => window.joins))
        .toEqual(['private-project', 'private-owner', 'private-owner'])
    await page.evaluate(() => {
        window.signal('private-owner', 'pusher:subscription_succeeded')
        window.answer('project.owner', 403)
    })
    await expect(page.getByRole('status')).toContainText('no longer available')
    await page.evaluate(
        (result) => {
            window.signal('private-project')
            window.answer('project', result)
        },
        project('Updated', 'Jordan'),
    )
    await expect(page.getByText('Jordan')).toBeVisible()
    await expect.poll(() => page.evaluate(() => window.joins.length)).toBe(4)
    await page.evaluate((owner) => {
        window.signal('private-owner', 'pusher:subscription_succeeded')
        window.answer('project.owner', owner)
    }, project('Updated', 'Pat').schema[0])
    await expect(page.getByText('Pat', { exact: true })).toBeVisible()
})

test('a newer parent snapshot keeps the child listening after a delayed join refusal', async (context) => {
    const owner = (name) => ({
        ...summary(name),
        key: 'project.owner',
        realtime: { channel: 'private-owner', scope: 'owner' },
    })
    const project = (name) => ({
        type: 'group',
        key: 'project',
        props: {},
        realtime: { channel: 'private-project', scope: 'project' },
        schema: [owner(name)],
    })
    let name = 'Taylor'
    const page = await schemaPage(
        context,
        [project('Original')],
        ({ method, component }) => ({
            result:
                method === 'filament:authorizeRealtime'
                    ? { auth: 'signed' }
                    : component === 'project'
                      ? project(name)
                      : owner(name),
        }),
        async (page) => {
            await page.addInitScript(() => {
                const send = window.fetch
                window.fetch = (url, options) => {
                    if (JSON.parse(options.body).component !== 'project.owner')
                        return send(url, options)
                    window.fetch = send
                    return new Promise((resolve) => {
                        window.refuse = () =>
                            resolve(new Response(null, { status: 404 }))
                    })
                }
                window.realtime = ({ customHandler }) => ({
                    connection: { state: 'connected', socket_id: '12.34' },
                    subscribe(channelName) {
                        const channel = new EventTarget()
                        channel.bind = channel.addEventListener.bind(channel)
                        channel.unbind =
                            channel.removeEventListener.bind(channel)
                        channel.subscriptionPending = true
                        customHandler(
                            { channelName, socketId: '12.34' },
                            (error) => {
                                channel.subscriptionPending = false
                                if (error) return
                                channel.subscribed = true
                                window[channelName] = channel
                                channel.dispatchEvent(
                                    new Event('pusher:subscription_succeeded'),
                                )
                            },
                        )
                        return channel
                    },
                    connect() {},
                    disconnect() {},
                    unsubscribe() {},
                })
            })
        },
    )
    await expect(page.getByText('Taylor')).toBeVisible()
    name = 'Alex'
    await page.evaluate(() => window.refuse())
    await expect(page.getByText('Alex')).toBeVisible()
    name = 'Jordan'
    await page.evaluate(() =>
        window['private-owner'].dispatchEvent(
            new Event('filament.subject.changed'),
        ),
    )
    await expect(page.getByText('Jordan')).toBeVisible()
})

test('a private join and a burst of changes refresh only the latest summary', async (context) => {
    const calls = []
    const page = await schemaPage(
        context,
        [summary('Original')],
        (request) => {
            calls.push(request)
            return { result: { auth: 'signed' } }
        },
        setup,
    )
    await page.waitForFunction(() => window.grant?.auth === 'signed')
    expect(calls).toEqual([
        {
            component: 'summary',
            method: 'filament:authorizeRealtime',
            arguments: { scope: 'viewer', socketId: '12.34' },
            state: {},
        },
    ])

    const reads = []
    await page.route('http://filament.test/', (route) => {
        reads.push(route)
    })
    await page.evaluate(() => window.signal('pusher:subscription_succeeded'))
    await expect.poll(() => reads.length).toBe(1)
    expect(reads[0].request().postDataJSON()).toEqual({
        component: 'summary',
        method: 'filament:refreshSubject',
        arguments: { scope: 'viewer' },
        state: {},
    })
    await page.evaluate(() => {
        window.signal('filament.subject.changed')
        window.signal('filament.subject.changed')
    })
    await reads[0].fulfill({ json: { result: summary('Obsolete') } })
    await expect.poll(() => reads.length).toBe(2)
    await expect(page.getByText('Original')).toBeVisible()
    await page.evaluate(() => window.signal('filament.subject.changed'))
    await reads[1].fulfill({ json: { result: summary('Published') } })
    await expect(page.getByText('Published')).toBeVisible()
    await expect.poll(() => reads.length).toBe(3)
    await reads[2].fulfill({ json: { result: summary('Latest') } })
    await expect(page.getByText('Latest')).toBeVisible()
    await expect(page.getByRole('status')).toHaveCount(0)

    await page.evaluate(() => window.signal('pusher:subscription_succeeded'))
    await expect.poll(() => reads.length).toBe(4)
    await page.evaluate(() => window.signal('filament.subject.changed'))
    await reads[3].fulfill({ status: 403 })
    await expect(page.getByRole('status')).toContainText('no longer available')
    await expect(page.getByText('Latest')).toHaveCount(0)
    await checkAccessibility(page)
    await page.waitForFunction(
        () => window.connections === 0 && window.left === 'private-project',
    )
})

test('late refusal on a previous socket cannot interrupt a new subscription', async (context) => {
    const page = await schemaPage(
        context,
        [summary('Original')],
        () => ({ result: { auth: 'signed' } }),
        setup,
    )
    await page.waitForFunction(() => window.grant?.auth === 'signed')
    const reads = []
    await page.route('http://filament.test/', (route) => {
        reads.push(route)
    })
    await page.evaluate(() => {
        window.join('34.56')
        window.join('56.78')
    })
    await expect.poll(() => reads.length).toBe(2)
    const old = reads.find(
        (route) =>
            route.request().postDataJSON().arguments.socketId === '34.56',
    )
    const latest = reads.find((route) => route !== old)
    await latest.fulfill({ json: { result: { auth: 'new' } } })
    await page.waitForFunction(() => window.grant?.auth === 'new')
    await page.evaluate(() => window.signal('pusher:subscription_succeeded'))
    await expect.poll(() => reads.length).toBe(3)
    await reads[2].fulfill({ json: { result: summary('Latest') } })
    await expect(page.getByText('Latest')).toBeVisible()
    await old.fulfill({ status: 403 })
    await page.evaluate(() => window.signal('filament.subject.changed'))
    await expect.poll(() => reads.length).toBe(4)
    await reads[3].fulfill({ json: { result: summary('Still connected') } })
    await expect(page.getByText('Still connected')).toBeVisible()
    await page.evaluate(() =>
        document.dispatchEvent(new Event('visibilitychange')),
    )
    await expect.poll(() => reads.length).toBe(5)
    await reads[4].fulfill({ status: 302, headers: { Location: '/login' } })
    await expect(page.getByRole('status')).toContainText('no longer available')
})

test('returning to the tab restores a failed subscription on a connected socket', async (context) => {
    let content = 'Caught up'
    const page = await schemaPage(
        context,
        [summary('Original')],
        ({ method, arguments: methodArguments }) => ({
            result:
                method === 'filament:refreshSubject'
                    ? summary(content)
                    : { auth: methodArguments.socketId },
        }),
        setup,
    )
    await page.waitForFunction(() => window.grant?.auth === '12.34')
    await page.route(
        'http://filament.test/',
        (route) => route.fulfill({ status: 429 }),
        {
            times: 1,
        },
    )
    await page.evaluate(() => window.join('56.78'))
    await page.waitForFunction(() => window.joinFailed)
    await page.evaluate(() =>
        document.dispatchEvent(new Event('visibilitychange')),
    )
    await expect(page.getByText('Caught up')).toBeVisible()
    await expect
        .poll(() => page.evaluate(() => window.grant?.auth))
        .toBe('56.78')
    content = 'Subscribed'
    await page.evaluate(() => window.signal('pusher:subscription_succeeded'))
    await expect(page.getByText('Subscribed')).toBeVisible()
    content = 'Next change'
    await page.evaluate(() => window.signal('filament.subject.changed'))
    await expect(page.getByText('Next change')).toBeVisible()
    expect(await page.evaluate(() => window.connections)).toBe(1)
})

test('returning to the tab rejoins after Reverb rejects a signed subscription', async (context) => {
    let joins = 0
    let socket
    let content = 'Caught up'
    const page = await schemaPage(
        context,
        [summary('Original')],
        ({ method }) => ({
            result:
                method === 'filament:refreshSubject'
                    ? summary(content)
                    : { auth: 'signed' },
        }),
        async (page) => {
            await page.routeWebSocket('ws://filament.test/**', (connection) => {
                connection.onMessage((message) => {
                    const { event, data } = JSON.parse(message)
                    if (event !== 'pusher:subscribe') return
                    expect(data.auth).toBe('signed')
                    socket = connection
                    connection.send(
                        JSON.stringify({
                            channel: data.channel,
                            event:
                                ++joins === 1
                                    ? 'pusher:subscription_error'
                                    : 'pusher_internal:subscription_succeeded',
                            data: {},
                        }),
                    )
                })
                connection.send(
                    JSON.stringify({
                        event: 'pusher:connection_established',
                        data: JSON.stringify({
                            socket_id: `12.${joins}`,
                            activity_timeout: 120,
                        }),
                    }),
                )
            })
            await page.addInitScript({
                path: 'ui/node_modules/pusher-js/dist/web/pusher.js',
            })
            await page.addInitScript(() => {
                window.realtime = (channelAuthorization) => {
                    const client = new window.Pusher('demo', {
                        channelAuthorization,
                        cluster: '',
                        forceTLS: false,
                        wsHost: 'filament.test',
                        enabledTransports: ['ws'],
                    })
                    client.bind('pusher:subscription_error', () => {
                        window.rejected = true
                    })
                    return client
                }
            })
        },
    )
    await page.waitForFunction(() => window.rejected)
    expect(joins).toBe(1)
    await page.evaluate(() =>
        document.dispatchEvent(new Event('visibilitychange')),
    )
    await expect.poll(() => joins).toBe(2)
    await page.waitForFunction(
        () => window.Pusher.instances[0].channel('private-project').subscribed,
    )
    await expect(page.getByText('Caught up')).toBeVisible()
    content = 'Next change'
    socket.send(
        JSON.stringify({
            channel: 'private-project',
            event: 'filament.subject.changed',
            data: {},
        }),
    )
    await expect(page.getByText('Next change')).toBeVisible()
})

test('an unconfirmed private join leaves the layout alone until it succeeds', async (context) => {
    const page = await schemaPage(
        context,
        [summary('Original')],
        ({ method, arguments: methodArguments }) => ({
            result:
                method === 'filament:refreshSubject'
                    ? summary('Recovered')
                    : { auth: methodArguments.socketId },
        }),
        async (page) => {
            await page.clock.install()
            await setup(page)
        },
    )
    await page.waitForFunction(() => window.grant?.auth === '12.34')
    await page.clock.fastForward(16000)
    await expect(page.getByText('Original')).toBeVisible()
    await expect(page.getByRole('status')).toHaveCount(0)
    await expect(page.getByRole('button')).toHaveCount(0)
    await page.evaluate(() => window.signal('pusher:subscription_succeeded'))
    await expect(page.getByText('Recovered')).toBeVisible()
    await expect(page.getByRole('status')).toHaveCount(0)
})

test('dropped join and refresh requests retry without removing the summary', async (context) => {
    const page = await schemaPage(
        context,
        [summary('Original')],
        ({ method, arguments: methodArguments }) => ({
            result:
                method === 'filament:refreshSubject'
                    ? summary('Recovered')
                    : { auth: methodArguments.socketId },
        }),
        setup,
    )
    await page.waitForFunction(() => window.grant?.auth === '12.34')
    const dropped = new Set()
    await page.route('http://filament.test/', (route) => {
        const { method } = route.request().postDataJSON()
        if (dropped.has(method)) return route.fallback()
        dropped.add(method)
        return route.abort('connectionreset')
    })
    await page.evaluate(() => window.join('56.78'))
    await expect
        .poll(() => page.evaluate(() => window.grant?.auth))
        .toBe('56.78')
    await expect(page.getByText('Original')).toBeVisible()
    await page.evaluate(() => window.signal('pusher:subscription_succeeded'))
    await expect(page.getByText('Recovered')).toBeVisible()
    expect([...dropped]).toEqual([
        'filament:authorizeRealtime',
        'filament:refreshSubject',
    ])
})

test('a failed read recovers in the background and a refused join clears the summary', async (context) => {
    const page = await schemaPage(
        context,
        [summary('Original')],
        () => ({ result: { auth: 'signed' } }),
        setup,
    )
    await page.waitForFunction(() => window.grant?.auth === 'signed')
    const reads = []
    await page.route('http://filament.test/', (route) => {
        reads.push(route)
    })
    await page.evaluate(() => window.signal('pusher:subscription_succeeded'))
    await expect.poll(() => reads.length).toBe(1)
    await reads[0].fulfill({ status: 503 })
    await expect.poll(() => reads.length).toBe(2)
    await expect(page.getByText('Original')).toBeVisible()
    await expect(page.getByRole('button')).toHaveCount(0)
    await expect(page.getByRole('status')).toHaveCount(0)
    await reads[1].fulfill({ json: { result: summary('Recovered') } })
    await expect(page.getByText('Recovered')).toBeVisible()
    await page.evaluate(() => window.join('56.78'))
    await expect.poll(() => reads.length).toBe(3)
    await reads[2].fulfill({ status: 404 })
    await expect(page.getByRole('status')).toContainText('no longer available')
    await expect(page.getByText('Recovered')).toHaveCount(0)
})
