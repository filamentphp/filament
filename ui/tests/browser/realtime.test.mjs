import { test } from 'node:test'
import { expect } from 'playwright/test'

import {
    modalButton,
    repeater,
    surfaceContent,
    surfaceField,
} from './fixtures/repeater.mjs'
import { socket } from './fixtures/socket.mjs'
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

test('presence sends only focus and clears indicators on disconnection and lost access', async (context) => {
    const requests = []
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'project',
                props: {
                    state: { title: 'Private' },
                    submitActionLabel: 'Save',
                },
                schema: [
                    {
                        type: 'presence',
                        key: 'project.presence',
                        props: {
                            subscription: {
                                channel: 'private-project',
                                scope: 'member',
                            },
                        },
                    },
                    {
                        type: 'text-input',
                        key: 'project.title',
                        props: { name: 'title', label: 'Title', type: 'text' },
                    },
                ],
            },
        ],
        (request) => {
            requests.push(request)
            if (request.arguments.socketId)
                return { result: { auth: 'member' } }
            return {
                result: [
                    {
                        name: 'Ada',
                        fields: [{ form: 'project', path: 'title' }],
                    },
                ],
            }
        },
        async (page) => {
            await page.clock.install()
            await setup(page)
        },
    )
    await page.waitForFunction(() => window.grant?.auth === 'member')
    const signal = (event) =>
        page.evaluate((name) => window.signal(name), event)
    await signal('pusher:subscription_succeeded')
    const indicator = page.locator('.fi-presence-focus')
    await expect(indicator).toContainText('Ada')
    const title = page.getByLabel('Title')
    await title.fill('Unpublished')
    await expect
        .poll(() => requests.at(-1)?.arguments.focus)
        .toEqual({ form: 'project', path: 'title' })
    await title.blur()
    await expect.poll(() => requests.at(-1)?.arguments.focus).toBeNull()
    for (const request of requests) {
        expect(request.method).toBe('filament:presence')
        expect(request.state).toEqual({})
        expect(JSON.stringify(request)).not.toMatch(/Private|Unpublished/)
    }
    await signal('disconnected')
    await expect(indicator).toHaveCount(0)
    const before = requests.length
    await title.focus()
    await page.clock.fastForward(11000)
    const warning = page
        .getByRole('region', { name: 'Notifications' })
        .getByText('Presence unavailable')
    await expect(warning).toBeVisible()
    expect(requests).toHaveLength(before)
    await signal('pusher:subscription_succeeded')
    await expect(indicator).toContainText('Ada')
    await expect(warning).toHaveCount(0)
    const tab = requests.at(-1).arguments.tab
    await page.evaluate(() =>
        window.dispatchEvent(
            new PageTransitionEvent('pagehide', { persisted: true }),
        ),
    )
    await expect.poll(() => requests.at(-1).arguments.leave).toBe(true)
    expect(requests.at(-1).arguments.tab).toBe(tab)
    await expect(indicator).toHaveCount(0)
    await page.evaluate(() =>
        window.dispatchEvent(
            new PageTransitionEvent('pageshow', { persisted: true }),
        ),
    )
    await expect(indicator).toContainText('Ada')
    expect(requests.at(-1).arguments.tab).not.toBe(tab)
    await page.route('http://filament.test/', (route) =>
        route.fulfill({ status: 403 }),
    )
    await signal('filament.subject.changed')
    await expect(page.getByText(/Ada/)).toHaveCount(0)
    await expect(title).toHaveValue('Unpublished')
})

test('presence retries a failed channel join without a visibility change', async (context) => {
    const page = await schemaPage(
        context,
        [
            {
                type: 'presence',
                key: 'presence',
                props: {
                    subscription: {
                        channel: 'private-project',
                        scope: 'member',
                    },
                },
            },
        ],
        (request) => ({
            result: request.arguments.socketId
                ? { auth: 'member' }
                : [{ name: 'Ada', fields: [] }],
        }),
        async (page) => {
            await page.clock.install()
            await setup(page)
            await page.addInitScript(() => {
                const fetch = window.fetch
                window.fetch = () => {
                    window.fetch = fetch
                    return Promise.resolve(new Response(null, { status: 503 }))
                }
            })
        },
    )
    await page.waitForFunction(() => window.joinFailed)
    await page.clock.fastForward(11000)
    await page.waitForFunction(() => window.grant?.auth === 'member')
    await page.evaluate(() => window.signal('pusher:subscription_succeeded'))
    await expect(page.getByText('Also here: Ada')).toBeVisible()
})

test('presence keeps a modal with the same form and field names separate', async (context) => {
    const edit = modalButton('editor.edit')
    edit.surfaces.modal.content = surfaceContent({ name: 'Second' }, [
        surfaceField(),
    ])
    const [editor] = surfaceContent({ name: 'First' }, [
        surfaceField(),
        edit,
    ]).schema
    const requests = []
    const page = await schemaPage(
        context,
        [
            {
                type: 'presence',
                key: 'presence',
                props: {
                    subscription: {
                        channel: 'private-project',
                        scope: 'member',
                    },
                },
            },
            editor,
        ],
        (request) => {
            requests.push(request.arguments.focus)
            return {
                result: [
                    { name: 'Ada', fields: [{ form: 'editor', path: 'name' }] },
                ],
            }
        },
    )
    await expect(page.locator('.fi-presence-focus')).toContainText('Ada')
    await page.getByRole('textbox').focus()
    await expect
        .poll(() => requests.at(-1))
        .toEqual({ form: 'editor', path: 'name' })
    await page.getByRole('button', { name: 'Edit' }).click()
    const modal = page.getByRole('dialog')
    await modal.getByRole('textbox').focus()
    await expect(modal.locator('.fi-presence-focus')).toHaveCount(0)
    await expect.poll(() => requests.at(-1)).toBeNull()
})

test('a live editor keeps focus, pending clears and conflict protection through a failed read and reconnect', async (context) => {
    const schema = ['name', 'brief'].map((name) => ({
        type: 'text-input',
        key: `project.${name}`,
        props: {
            name,
            label: name === 'name' ? 'Project' : 'Brief',
            type: 'text',
        },
    }))
    const form = {
        type: 'form',
        key: 'project',
        schema,
        props: {
            realtime: { channel: 'private-project', scope: 'editor' },
            state: { name: 'Original', brief: 'First' },
            editBaseline: 'opening',
            submitActionLabel: 'Save',
        },
    }
    let name = 'Current'
    let submitted
    const page = await schemaPage(
        context,
        [form],
        (request) => {
            if (request.method === 'filament:authorizeForm')
                return { result: { auth: request.arguments.scope } }
            if (request.method === 'filament:refreshForm')
                return {
                    result: null,
                    schema,
                    editBaseline: name,
                    state: { ...request.state, name },
                }
            submitted = request
            return { result: null, errors: { brief: 'Review your summary.' } }
        },
        setup,
    )
    const project = page.getByLabel('Project')
    const brief = page.getByLabel('Brief')
    await page.waitForFunction(() => window.grant?.auth === 'editor')
    await page.evaluate(() => window.signal('pusher:subscription_succeeded'))
    await expect(project).toHaveValue('Current')
    await brief.clear()
    name = 'Published'
    await page.evaluate(() => window.signal('filament.subject.changed'))
    await expect(project).toHaveValue('Published')
    await expect(brief).toBeFocused()
    await expect(brief).toHaveValue('')
    await page.route(
        'http://filament.test/',
        (route) => route.fulfill({ status: 503 }),
        { times: 1 },
    )
    await page.evaluate(() => window.signal('filament.subject.changed'))
    await expect(page.getByText('This form may be out of date.')).toBeVisible()
    await checkAccessibility(page)
    name = 'Latest'
    await page.getByRole('button', { name: 'Try again' }).click()
    await expect(project).toHaveValue('Latest')
    await page.evaluate(() => window.signal('disconnected'))
    const paused = page.getByText('Live updates paused.')
    await expect(paused).toBeVisible()
    const release = Promise.withResolvers()
    context.after(() => release.resolve())
    await page.route(
        'http://filament.test/',
        async (route) => {
            await release.promise
            await route.fallback()
        },
        { times: 1 },
    )
    name = 'Reconnected'
    const reading = page.waitForRequest('http://filament.test/')
    await page.evaluate(() => window.signal('pusher:subscription_succeeded'))
    await reading
    await expect(paused).toBeVisible()
    release.resolve()
    await expect(project).toHaveValue('Reconnected')
    await expect(paused).toBeHidden()
    await page.getByRole('button', { name: 'Save' }).click()
    await expect
        .poll(() => submitted)
        .toMatchObject({
            method: 'submit',
            editBaseline: 'Reconnected',
            updated: ['brief'],
            old: { brief: 'First' },
            state: { name: 'Reconnected', brief: '' },
        })
    await expect(
        page
            .getByRole('alert')
            .getByText('Review your summary.', { exact: true }),
    ).toBeVisible()
    await page.route('http://filament.test/', (route) =>
        route.fulfill({ status: 403 }),
    )
    await page.evaluate(() => window.join('56.78'))
    await expect(page.getByText('Record unavailable')).toBeVisible()
    await expect(brief).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Save' })).toHaveCount(0)
})

for (const removed of [false, true]) {
    test(`a live refresh ${removed ? 'removes' : 'updates'} a saved value first revealed by validation`, async (context) => {
        const authors = repeater(['0'], { name: 'authors' })
        const revealed = structuredClone(authors)
        revealed.schema[0].schema.push({
            type: 'text-input',
            key: 'settings.authors.0.role',
            props: { name: 'authors.0.role', label: 'Role', type: 'text' },
        })
        const page = await schemaPage(
            context,
            [
                {
                    type: 'form',
                    key: 'settings',
                    schema: [authors],
                    props: {
                        realtime: {
                            channel: 'private-project',
                            scope: 'editor',
                        },
                        state: { authors: ['0'], 'authors.0.name': 'Ada' },
                        editBaseline: 'opening',
                        submitActionLabel: 'Save',
                    },
                },
            ],
            (request) => {
                if (request.method === 'filament:authorizeForm')
                    return { result: { auth: request.arguments.scope } }
                if (request.method === 'submit')
                    return {
                        result: null,
                        schema: [revealed],
                        errors: { 'authors.0.name': 'Check the name.' },
                        state: { 'authors.0.role': 'Writer' },
                    }
                if (removed)
                    return {
                        result: null,
                        schema: [repeater([], { name: 'authors' })],
                        editBaseline: 'latest',
                        state: { authors: [] },
                    }
                return {
                    result: null,
                    schema: [revealed],
                    editBaseline: 'latest',
                    state: { ...request.state, 'authors.0.role': 'Editor' },
                }
            },
            setup,
        )
        await page.waitForFunction(() => window.grant?.auth === 'editor')
        await page.getByRole('button', { name: 'Save' }).click()
        const role = page.getByLabel('Role')
        await expect(role).toHaveValue('Writer')
        await page.evaluate(() =>
            window.signal('pusher:subscription_succeeded'),
        )
        if (removed) {
            await expect(role).toHaveCount(0)
            await expect(page.getByLabel('Member name')).toHaveCount(0)
            return
        }
        await expect(role).toHaveValue('Editor')
        await expect(
            page.getByLabel('Member name'),
        ).toHaveAccessibleDescription('Check the name.')
    })
}

test('two refreshes cannot turn a new row into a saved row and truncate its selections', async (context) => {
    const schema = (multiple) => {
        const members = repeater(['new'])
        members.schema[0].schema = [
            {
                type: 'select',
                key: 'settings.members.new.roles',
                props: {
                    name: 'members.new.roles',
                    label: 'Roles',
                    multiple,
                    options: [
                        { value: 'a', label: 'Author' },
                        { value: 'b', label: 'Editor' },
                    ],
                },
            },
        ]
        return [members]
    }
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                schema: [repeater([])],
                props: {
                    realtime: { channel: 'private-project', scope: 'editor' },
                    state: { members: [] },
                    editBaseline: 'opening',
                    submitActionLabel: 'Save',
                },
            },
        ],
        (request) => {
            if (request.method === 'filament:authorizeForm')
                return { result: { auth: request.arguments.scope } }
            if (request.method === 'add')
                return {
                    result: true,
                    schema: schema(true),
                    state: {
                        members: ['new'],
                        'members.new.roles': ['a', 'b'],
                    },
                }
            const first = request.editBaseline === 'opening'
            return {
                result: null,
                schema: schema(first),
                editBaseline: first ? 'first' : 'second',
                state: request.state,
            }
        },
        setup,
    )
    await page.waitForFunction(() => window.grant?.auth === 'editor')
    await page.getByRole('button', { name: 'Add member' }).click()
    const selections = page.getByRole('button', { name: /^Remove / })
    await expect(selections).toHaveCount(2)
    const first = page.waitForResponse('http://filament.test/')
    await page.evaluate(() => window.signal('pusher:subscription_succeeded'))
    await first
    await page.evaluate(() => window.signal('filament.subject.changed'))
    await expect(page.getByText('This form may be out of date.')).toBeVisible()
    await expect(selections).toHaveCount(2)
})

test('a changed option list cannot clear a choice made during refresh before a queued submit', async (context) => {
    const draft = { value: 'draft', label: 'Draft' }
    const status = (options) => ({
        type: 'radio',
        key: 'project.status',
        props: { name: 'status', label: 'Status', options, descriptions: {} },
    })
    let submitted
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'project',
                props: {
                    realtime: { channel: 'private-project', scope: 'editor' },
                    state: { status: 'draft' },
                    editBaseline: 'opening',
                    submitActionLabel: 'Save',
                },
                schema: [status([draft, { value: 'public', label: 'Public' }])],
            },
        ],
        (request) => {
            if (request.method === 'filament:authorizeForm')
                return { result: { auth: 'editor' } }
            submitted = request
            return { result: null, outcome: 'halt' }
        },
        setup,
    )
    await page.waitForFunction(() => window.grant?.auth === 'editor')
    const release = Promise.withResolvers()
    context.after(() => release.resolve())
    await page.route(
        'http://filament.test/',
        async (route) => {
            await release.promise
            await route.fulfill({
                json: {
                    result: null,
                    schema: [status([draft])],
                    state: { status: 'draft' },
                    editBaseline: 'latest',
                },
            })
        },
        { times: 1 },
    )
    const sent = page.waitForRequest('http://filament.test/')
    await page.evaluate(() => window.signal('pusher:subscription_succeeded'))
    await sent
    await page.getByRole('radio', { name: 'Public' }).click()
    await page.getByRole('button', { name: 'Save' }).click()
    release.resolve()
    await expect
        .poll(() => submitted)
        .toMatchObject({
            method: 'submit',
            state: { status: 'public' },
            updated: ['status'],
            old: { status: 'draft' },
        })
})

test('a live parent waits for a dirty modal before removing its trigger', async (context) => {
    const edit = modalButton('project.edit')
    edit.surfaces.modal.content = surfaceContent({ name: 'First' }, [
        surfaceField(),
    ])
    const form = {
        type: 'form',
        key: 'project',
        schema: [edit],
        props: {
            realtime: { channel: 'private-project', scope: 'editor' },
            state: {},
            editBaseline: 'opening',
            submitActionLabel: null,
        },
    }
    const page = await schemaPage(
        context,
        [form],
        (request) =>
            request.method === 'filament:authorizeForm'
                ? { result: { auth: 'editor' } }
                : {
                      result: null,
                      state: {},
                      schema: [],
                      editBaseline: 'latest',
                  },
        setup,
    )
    await page.waitForFunction(() => window.grant?.auth === 'editor')
    const trigger = page.getByRole('button', { name: 'Edit' })
    await trigger.click()
    const field = page.getByRole('dialog').getByRole('textbox')
    await field.fill('My draft')
    await page.evaluate(() => window.signal('pusher:subscription_succeeded'))
    await expect(page.getByText('This form may be out of date.')).toBeAttached()
    await expect(field).toHaveValue('My draft')
    await page.getByRole('button', { name: 'Cancel' }).click()
    await page.getByRole('button', { name: 'Try again' }).click()
    await expect(trigger).toHaveCount(0)
})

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
        window.reading = (key) => pending.has(key)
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
    async function startRefreshes() {
        await page.evaluate(() => window.signal('private-owner'))
        await page.waitForFunction(() => window.reading('project.owner'))
        await page.evaluate(() => window.signal('private-project'))
        await page.waitForFunction(() => window.reading('project'))
    }
    await startRefreshes()
    await page.evaluate(
        (result) => window.answer('project', result),
        project('Confidential', 'Private'),
    )
    await expect(page.getByText('Private')).toBeVisible()
    await page.evaluate(
        (owner) => window.answer('project.owner', owner),
        project('Updated', 'Sam').schema[0],
    )
    await expect(page.getByText('Private')).toBeVisible()

    // Settle the newer parent and the superseded child before React commits either response.
    await startRefreshes()
    await page.evaluate(
        (result) => {
            window.signal('private-owner')
            window.answer('project', result)
            window.answer('project.owner', 404)
        },
        project('Updated', 'Taylor'),
    )
    await expect(page.getByText('Taylor')).toBeVisible()
    await expect
        .poll(() =>
            page.evaluate(
                () =>
                    window.joins.filter((name) => name === 'private-owner')
                        .length,
            ),
        )
        .toBeGreaterThan(1)
    await page.evaluate(() => {
        window.signal('private-owner', 'pusher:subscription_succeeded')
        window.answer('project.owner', 403)
    })
    await expect(page.getByRole('status')).toContainText('no longer available')
    await page.evaluate(() => window.signal('private-project'))
    await page.waitForFunction(() => window.reading('project'))
    await page.evaluate(
        (result) => window.answer('project', result),
        project('Updated', 'Jordan'),
    )
    await expect(page.getByText('Jordan')).toBeVisible()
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
                      ? project('Parent snapshot')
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
    await page.evaluate(() => window.refuse())
    await expect(page.getByText('Taylor')).toBeVisible()
    name = 'Jordan'
    await page.evaluate(() =>
        window['private-owner'].dispatchEvent(
            new Event('filament.subject.changed'),
        ),
    )
    await expect(page.getByText('Jordan')).toBeVisible()
    await expect(
        page.getByText('This content is no longer available.'),
    ).toHaveCount(0)
})

test('a colleague completing an off-page task refreshes both lists during a filtered read', async (context) => {
    let completed = false
    const reads = []
    function tasks(key) {
        const pending = key === 'pending'
        const total = pending ? (completed ? 1 : 2) : Number(completed)
        return {
            type: 'table',
            key,
            realtime: { channel: 'private-tasks', scope: key },
            props: {
                columns: [{ name: 'name', label: 'Task', sortable: true }],
                records: total
                    ? [
                          {
                              key: pending ? '1' : '2',
                              cells: [
                                  {
                                      type: 'text-column',
                                      props: {
                                          state: pending ? 'Review' : 'Publish',
                                      },
                                  },
                              ],
                          },
                      ]
                    : [],
                filters: pending
                    ? [
                          {
                              type: 'text-input',
                              props: {
                                  name: 'name',
                                  label: 'Task name',
                                  type: 'text',
                              },
                          },
                      ]
                    : [],
                total,
                page: 1,
                perPage: 1,
                paginationPageOptions: [1],
                sort: null,
                direction: 'asc',
                hasRecordUrl: false,
            },
        }
    }
    const page = await schemaPage(
        context,
        [tasks('pending'), tasks('completed')],
        (request) => {
            if (request.method === 'filament:authorizeRealtime')
                return { result: { auth: 'signed' } }
            reads.push(request)
            const table = tasks(request.component)
            return {
                result: request.method === 'getRecords' ? table.props : table,
            }
        },
        setup,
    )
    await page.waitForFunction(() => window.grant?.auth === 'signed')
    await page.evaluate(() => window.signal('pusher:subscription_succeeded'))
    await expect.poll(() => reads.length).toBe(2)
    const filters = page.getByRole('button', { name: /^Filters\b/ })
    const name = page.getByRole('textbox', { name: 'Task name' })
    await filters.click()
    await name.fill('Review')
    let delayed
    await page.route(
        'http://filament.test/',
        (route) => {
            delayed = route
        },
        { times: 1 },
    )
    await page.getByRole('button', { name: 'Apply filters' }).click()
    await expect
        .poll(() => delayed?.request().postDataJSON().arguments.filters)
        .toEqual({ name: 'Review' })
    completed = true
    await page.evaluate(() => {
        for (let index = 0; index < 10; index++)
            window.signal('filament.subject.changed')
    })
    await expect(page.getByText('Publish', { exact: true })).toBeVisible()
    await expect(page.getByText('Task name: Review')).toBeVisible()
    await delayed.fulfill({
        json: { result: { ...tasks('pending').props, total: 2 } },
    })
    await expect(page.getByText('Showing 1 to 1 of 1 result')).toHaveCount(2)
    expect(
        reads.filter(({ method }) => method === 'filament:refreshSubject'),
    ).toHaveLength(4)
    expect(
        reads.find(({ method }) => method === 'getRecords').arguments.filters,
    ).toEqual({ name: 'Review' })

    await filters.click()
    await name.fill('Unfinished')
    await name.press('Escape')
    const failRecords = (route) =>
        route.request().postDataJSON().method === 'getRecords'
            ? route.fulfill({ status: 500 })
            : route.fallback()
    await page.route('http://filament.test/', failRecords)
    await page.evaluate(() => window.signal('filament.subject.changed'))
    await expect(
        page.getByText('This content may be out of date.'),
    ).toBeVisible()
    await expect(page.getByText('Review', { exact: true })).toBeVisible()
    await page.evaluate(() => window.signal('disconnected'))
    await expect(page.getByRole('button', { name: 'Try again' })).toHaveCount(2)
    for (const card of await page.locator('.fi-ta-ctn').all()) {
        await expect(
            card.getByRole('button', { name: 'Try again' }),
        ).toHaveCount(1)
    }
    await page.unroute('http://filament.test/', failRecords)
    await page.evaluate(() => window.signal('pusher:subscription_succeeded'))
    await expect(
        page.getByText('This content may be out of date.'),
    ).toHaveCount(0)
    await filters.click()
    await expect(name).toHaveValue('Unfinished')
    await name.press('Escape')
    await page.route('http://filament.test/login', (route) =>
        route.fulfill({ contentType: 'text/html', body: 'Sign in' }),
    )
    await page.route('http://filament.test/', (route) =>
        route.request().postDataJSON().method === 'getRecords'
            ? route.fulfill({ status: 302, headers: { Location: '/login' } })
            : route.fallback(),
    )
    await page.evaluate(() => window.signal('filament.subject.changed'))
    await expect(page.getByRole('table')).toHaveCount(1)
    await expect(page.getByText('Review', { exact: true })).toHaveCount(0)
    await page.route('http://filament.test/', (route) =>
        route.fulfill({ status: 403 }),
    )
    await page.evaluate(() => window.signal('pusher:subscription_succeeded'))
    await expect(page.getByRole('table')).toHaveCount(0)
    await expect(
        page.getByText('This content is no longer available.'),
    ).toHaveCount(2)
})

test('a disconnected lazy summary keeps its last read until rejoining or losing access', async (context) => {
    let content = 'Loaded'
    const page = await schemaPage(
        context,
        [
            {
                type: 'text',
                key: 'summary',
                props: {},
                lazyLoaded: { target: 'component' },
            },
        ],
        ({ method }) => ({
            result:
                method === 'filament:authorizeRealtime'
                    ? { auth: 'signed' }
                    : summary(content),
        }),
        setup,
    )
    await expect(page.getByText('Loaded')).toBeVisible()
    await page.waitForFunction(() => window.grant?.auth === 'signed')
    await page.evaluate(() => window.signal('disconnected'))
    const retry = page.getByRole('button', { name: 'Try again' })
    await expect(retry).toBeVisible()
    content = 'Read offline'
    await retry.click()
    await expect(page.getByText(content)).toBeVisible()
    await expect(retry).toBeVisible()
    content = 'Reconnected'
    await page.evaluate(() => window.signal('pusher:subscription_succeeded'))
    await expect(page.getByText(content)).toBeVisible()
    await expect(retry).toHaveCount(0)
    let pending
    await page.route('http://filament.test/', (route) => {
        pending = route
    })
    await page.evaluate(() => window.signal('filament.subject.changed'))
    await expect
        .poll(() => pending?.request().postDataJSON().method)
        .toBe('filament:refreshSubject')
    await page.evaluate(() => window.signal('disconnected'))
    await pending.fulfill({ status: 403 })
    await expect(page.getByRole('status')).toContainText('no longer available')
    await expect(retry).toHaveCount(0)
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

test('a live timeline replaces its newest entries after a change, keeps older ones and leaves when access is lost', async (context) => {
    const entry = (id, occurredAt) => ({ id, occurredAt, data: { text: id } })
    const source = (entries, nextCursor) => ({
        key: 'history',
        type: 'text',
        props: {
            scope: 'brief',
            realtime: { channel: 'private-brief', scope: 'viewer' },
        },
        entries,
        nextCursor,
    })
    const requests = []
    const server = { published: false, denied: false }
    const page = await schemaPage(
        context,
        [
            {
                type: 'timeline',
                key: 'timeline',
                props: {
                    sources: [
                        source(
                            [entry('Renamed', '2026-12-30T10:00:00Z')],
                            'c1',
                        ),
                    ],
                },
            },
        ],
        (request) => {
            requests.push(request)
            if (request.method === 'history:authorizeRealtime')
                return { result: { auth: 'granted' } }
            if (server.denied) return { message: 'Forbidden' }
            if (request.arguments.cursors)
                return {
                    result: {
                        sources: [
                            source(
                                [entry('Created', '2026-12-30T09:00:00Z')],
                                null,
                            ),
                        ],
                    },
                }
            return {
                result: {
                    sources: [
                        source(
                            [
                                ...(server.published
                                    ? [entry('Shipped', '2026-12-30T11:00:00Z')]
                                    : [
                                          entry(
                                              'Requested',
                                              '2026-12-30T10:30:00Z',
                                          ),
                                      ]),
                                entry('Renamed', '2026-12-30T10:00:00Z'),
                            ],
                            'c1',
                        ),
                    ],
                },
            }
        },
        socket,
    )
    const activity = page.getByRole('list', { name: 'Activity' })
    await expect
        .poll(() => requests.map(({ method }) => method))
        .toContain('getTimeline')
    expect(requests[0]).toMatchObject({
        method: 'history:authorizeRealtime',
        arguments: { scope: 'viewer', socketId: '12.34' },
    })
    await page.getByRole('button', { name: 'Show older activity' }).click()
    await expect(activity.getByRole('listitem')).toHaveText([
        /Requested/,
        /Renamed/,
        /Created/,
    ])

    // The newest page no longer returns the request, so it disappears.
    server.published = true
    await page.evaluate(() => window.signalChange())
    await expect(activity.getByRole('listitem')).toHaveText([
        /Shipped/,
        /Renamed/,
        /Created/,
    ])
    await expect(
        page.getByRole('button', { name: 'Show older activity' }),
    ).toHaveCount(0)

    await page.route('http://filament.test/', (route) =>
        route.request().postDataJSON().method === 'getTimeline'
            ? route.fulfill({ status: 403, json: { message: 'Forbidden' } })
            : route.fallback(),
    )
    await page.waitForTimeout(1100)
    await page.evaluate(() => window.signalChange())
    await expect(activity).toHaveCount(0)
})

test('a live read that started before a link opened keeps the linked entry in view', async (context) => {
    const entry = (id, occurredAt) => ({ id, occurredAt, data: { text: id } })
    const source = (entries, nextCursor = null) => ({
        key: 'history',
        type: 'text',
        props: {
            scope: 'brief',
            realtime: { channel: 'private-brief', scope: 'viewer' },
        },
        entries,
        nextCursor,
    })
    const reads = []
    const late = { delay: 0 }
    const page = await schemaPage(
        context,
        [
            {
                type: 'timeline',
                key: 'timeline',
                props: {
                    sources: [
                        source(
                            [entry('Shipped', '2026-12-30T11:00:00Z')],
                            'c1',
                        ),
                    ],
                },
            },
        ],
        async (request) => {
            if (request.method === 'history:authorizeRealtime')
                return { result: { auth: 'granted' } }
            reads.push(request.arguments.focus?.id ?? 'newest')
            if (request.arguments.focus)
                return {
                    result: {
                        sources: [
                            source([entry('Renamed', '2026-12-30T10:00:00Z')]),
                        ],
                    },
                }
            await new Promise((resolve) => setTimeout(resolve, late.delay))
            return {
                result: {
                    sources: [
                        source(
                            [entry('Shipped', '2026-12-30T11:00:00Z')],
                            'c1',
                        ),
                    ],
                },
            }
        },
        socket,
    )
    await expect.poll(() => reads).toEqual(['newest'])
    await page.waitForTimeout(1100)

    late.delay = 800
    await page.evaluate(() => window.signalChange())
    await expect.poll(() => reads).toEqual(['newest', 'newest'])
    await page.evaluate(() => {
        location.hash = 'timeline=timeline&source=history&entry=Renamed'
    })

    await expect
        .poll(() => reads, { timeout: 5000 })
        .toEqual(['newest', 'newest', 'Renamed', 'Renamed'])
    const activity = page.getByRole('list', { name: 'Activity' })
    await expect(activity.getByRole('listitem')).toHaveText([/Renamed/])
})

test('live content checks every 30 seconds while real-time delivery is unavailable', async (context) => {
    const reads = []
    const page = await schemaPage(
        context,
        [summary('Draft')],
        (request) => {
            reads.push(request.method)
            return { result: summary(`Read ${reads.length}`) }
        },
        (page) => page.clock.install(),
    )
    await expect(page.getByText('Read 1')).toBeVisible()
    await page.clock.runFor(29_000)
    expect(reads).toEqual(['filament:refreshSubject'])
    await page.clock.runFor(1_500)
    await expect(page.getByText('Read 2')).toBeVisible()
    expect(reads).toEqual([
        'filament:refreshSubject',
        'filament:refreshSubject',
    ])
})
