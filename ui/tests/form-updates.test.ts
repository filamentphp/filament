import assert from 'node:assert/strict'
import { test } from 'node:test'

import type { FormValue, MethodResponse } from '../core/contract.ts'
import {
    FormUpdates,
    mergeReturnedState,
    type WriteRequest,
} from '../react/form-updates.ts'

test('`mergeReturnedState()` takes the returned values except for fields edited while the request ran', () => {
    const submitted = {
        site_name: '  Trimmed  ',
        country: 'fr',
        city: 'Paris',
        tags: ['news', 'guides'],
        owner: null,
        manager: null,
    }

    assert.deepEqual(
        mergeReturnedState(
            {
                ...submitted,
                country: 'uk',
                tags: ['news'],
                manager: [],
                draft: 'kept',
            },
            submitted,
            {
                site_name: 'Trimmed',
                country: 'fr',
                city: 'Paris',
                tags: ['guides', 'news'],
                owner: '3',
                manager: '4',
            },
        ),
        {
            site_name: 'Trimmed',
            country: 'uk',
            city: 'Paris',
            tags: ['news'],
            owner: '3',
            manager: [],
            draft: 'kept',
        },
    )
})

test('`mergeReturnedState()` counts an equal copy of a submitted list as unchanged', () => {
    assert.deepEqual(
        mergeReturnedState(
            { tags: ['news'] },
            { tags: ['news'] },
            { tags: [] },
        ),
        { tags: [] },
    )
})

/** A `FormUpdates` whose requests resolve or reject when the test says. */
function harness(initial: Record<string, FormValue>) {
    let values = { ...initial }
    const requests: {
        request: WriteRequest
        resolve: (response: MethodResponse<unknown>) => void
        reject: (error: unknown) => void
    }[] = []
    const renders: unknown[] = []
    const failures: unknown[] = []
    const updates = new FormUpdates(
        {
            values: () => values,
            setValues: (next) => {
                values = next
            },
            send: (request) =>
                new Promise((resolve, reject) =>
                    requests.push({ request, resolve, reject }),
                ),
            render: (rendered) => renders.push(rendered),
            failed: (error) => failures.push(error),
        },
        initial,
    )

    return {
        updates,
        requests,
        renders,
        failures,
        values: () => values,
        set: (name: string, value: FormValue) => {
            values = { ...values, [name]: value }
            updates.changed(name)
        },
    }
}

const tick = () => new Promise((resolve) => setTimeout(resolve, 0))

test("`mergeReturnedState()` compares a custom field's numbers, lists and objects by value", () => {
    assert.deepEqual(
        mergeReturnedState(
            { stars: 3, point: { x: 1, y: [2] }, edited: { x: 1 } },
            { stars: 3, point: { x: 1, y: [2] }, edited: { x: 1, y: 2 } },
            { stars: 4, point: { x: 5 }, edited: { x: 9 } },
        ),
        { stars: 4, point: { x: 5 }, edited: { x: 1 } },
    )
})

test('`FormUpdates` sends the changes in the order of their last change, with their old values', async () => {
    const form = harness({ title: 'Old', slug: 'old', notes: '' })

    form.set('title', 'New')
    form.set('slug', 'custom')
    form.set('title', 'Newer')
    void form.updates.update()
    await tick()

    assert.equal(form.requests.length, 1)
    assert.deepEqual(form.requests[0].request, {
        method: 'afterStateUpdated',
        state: { title: 'Newer', slug: 'custom', notes: '' },
        updated: ['slug', 'title'],
        old: { slug: 'old', title: 'Old' },
    })
})

test('`FormUpdates` drops a change the user undid, and sends no update when none is left', async () => {
    const form = harness({ title: 'Old', tags: ['a'] })

    form.set('title', 'New')
    form.set('title', 'Old')
    form.set('tags', ['a'])

    assert.equal(await form.updates.update(), null)
    assert.equal(form.requests.length, 0)
    assert.equal(form.updates.hasPending, false)
})

test('`FormUpdates` runs one request at a time, and a later one sends only what the first left', async () => {
    const form = harness({ country: 'fr', city: 'paris' })

    form.set('country', 'uk')
    const first = form.updates.update()
    const second = form.updates.update()
    await tick()

    assert.equal(form.requests.length, 1)

    form.requests[0].resolve({
        result: null,
        state: { city: null },
        schema: [],
    })
    await first

    // The second had nothing left to send.
    assert.equal(await second, null)
    assert.equal(form.requests.length, 1)
    assert.deepEqual(form.values(), { country: 'uk', city: null })
    assert.deepEqual(form.renders, [{ schema: [], nodes: undefined }])
})

test('`FormUpdates` keeps what the user changed while a request ran', async () => {
    const form = harness({ title: 'a', slug: 'a', notes: '' })

    form.set('title', 'b')
    const sent = form.updates.update()
    await tick()

    // Typed while the request ran: the server's slug loses to the user's, and
    // the title's newer change stays pending.
    form.set('slug', 'mine')
    form.set('title', 'bc')
    form.requests[0].resolve({
        result: null,
        state: { slug: 'b', notes: 'from the hook' },
    })
    await sent

    assert.deepEqual(form.values(), {
        title: 'bc',
        slug: 'mine',
        notes: 'from the hook',
    })
    assert.equal(form.updates.hasPending, true)

    void form.updates.update()
    await tick()

    // The old value is what the server last saw: the title the first request sent.
    assert.deepEqual(form.requests[1].request.updated, ['slug', 'title'])
    assert.deepEqual(form.requests[1].request.old, { slug: 'b', title: 'b' })
})

test('`FormUpdates` keeps the changes of a failed request and reports it until one succeeds', async () => {
    const form = harness({ title: 'a' })
    const error = new Error('offline')

    form.set('title', 'b')
    const failed = form.updates.update()
    await tick()
    form.requests[0].reject(error)

    await assert.rejects(failed, error)
    assert.deepEqual(form.failures, [error])
    assert.equal(form.updates.hasPending, true)

    const retried = form.updates.update()
    await tick()

    assert.deepEqual(form.requests[1].request.updated, ['title'])
    assert.deepEqual(form.requests[1].request.old, { title: 'a' })

    form.requests[1].resolve({ result: null })
    await retried

    assert.deepEqual(form.failures, [error, null])
    assert.equal(form.updates.hasPending, false)
})

test("`FormUpdates` drops the changes the server failed to apply, so they don't block the submit", async () => {
    const form = harness({ title: 'a', slug: 'a' })
    const error = Object.assign(new Error('422'), { status: 422 })

    form.set('title', 'b')
    const failed = form.updates.update()
    await tick()
    // Changed again while the request ran, so it stays.
    form.set('slug', 'c')
    form.requests[0].reject(error)

    await assert.rejects(failed, error)
    assert.deepEqual(form.failures, [error])

    void form.updates.update()
    await tick()
    assert.deepEqual(form.requests[1].request.updated, ['slug'])
})

test('`FormUpdates` keeps the changes when the server is busy or unreachable', async () => {
    for (const status of [408, 429, 502, 503, 504]) {
        const form = harness({ title: 'a' })
        const error = Object.assign(new Error(String(status)), { status })

        form.set('title', 'b')
        const failed = form.updates.update()
        await tick()
        form.requests[0].reject(error)
        await assert.rejects(failed, error)

        assert.equal(form.updates.hasPending, true, `status ${status}`)
    }
})

test('`FormUpdates` clears a failure once nothing is left to send', async () => {
    const form = harness({ title: 'a' })
    const error = new Error('offline')

    form.set('title', 'b')
    const failed = form.updates.update()
    await tick()
    form.requests[0].reject(error)
    await assert.rejects(failed, error)

    form.set('title', 'a')
    await form.updates.update()

    assert.deepEqual(form.failures, [error, null])
    assert.equal(form.requests.length, 1)
})

test('`FormUpdates.submit()` sends the pending changes after the updates before it, even with none', async () => {
    const form = harness({ title: 'a', slug: 'a' })

    form.set('title', 'b')
    const update = form.updates.update()
    const submit = form.updates.submit()
    await tick()

    // The submit waits for the update, then sends what's left: nothing.
    assert.equal(form.requests.length, 1)
    form.requests[0].resolve({ result: null, state: { slug: 'b' } })
    await update
    await tick()

    assert.deepEqual(form.requests[1].request, {
        method: 'submit',
        state: { title: 'b', slug: 'b' },
        updated: [],
        old: {},
    })
})

test("`FormUpdates.submit()` applies the hooks' values with the errors, and keeps the changes sent", async () => {
    const form = harness({ title: 'a', slug: 'a' })

    form.set('title', 'b')
    const submit = form.updates.submit()
    await tick()

    assert.deepEqual(form.requests[0].request.updated, ['title'])

    form.requests[0].resolve({
        result: null,
        state: { slug: 'b' },
        errors: { email: 'The email field is required.' },
        schema: [],
    })
    const response = await submit

    assert.deepEqual(response.errors, { email: 'The email field is required.' })
    assert.deepEqual(form.values(), { title: 'b', slug: 'b' })
    assert.equal(form.updates.hasPending, false)
    assert.equal(form.renders.length, 1)
})

test('`FormUpdates.submit()` loads the returned values, except fields edited while it ran, as the values the server saw', async () => {
    const form = harness({ title: 'a', notes: '' })

    form.set('title', ' b ')
    const submit = form.updates.submit()
    await tick()

    form.set('notes', 'typed')
    form.requests[0].resolve({
        result: null,
        submitted: { state: { title: 'b', notes: '' }, schema: [] },
    })
    await submit

    // The server trimmed the title, and the notes typed meanwhile stay pending.
    assert.deepEqual(form.values(), { title: 'b', notes: 'typed' })
    assert.deepEqual(form.renders, [{ schema: [], nodes: undefined }])

    form.set('title', 'c')
    void form.updates.update()
    await tick()

    assert.deepEqual(form.requests[1].request.updated, ['notes', 'title'])
    assert.deepEqual(form.requests[1].request.old, { notes: '', title: 'b' })
})

test('`FormUpdates.destroy()` stops waiting requests and reports no failure', async () => {
    const form = harness({ title: 'a' })

    form.set('title', 'b')
    const sent = form.updates.update()
    form.updates.destroy()

    await assert.rejects(sent)
    assert.equal(form.requests.length, 0)
    assert.deepEqual(form.failures, [])
})

test("`FormUpdates.write()` runs a component's writing method in turn, with the pending changes, and applies its values and render", async () => {
    const form = harness({ title: 'a', members: ['x'], 'members.x.name': '' })

    form.set('title', 'b')
    const update = form.updates.update()
    const write = form.updates.write('settings.members', 'add', {})
    await tick()

    // It waits for the update before it.
    assert.equal(form.requests.length, 1)
    form.requests[0].resolve({ result: null })
    await update
    await tick()

    // Even with no changes pending, it runs, with its component and arguments.
    assert.deepEqual(form.requests[1].request, {
        component: 'settings.members',
        method: 'add',
        arguments: {},
        state: { title: 'b', members: ['x'], 'members.x.name': '' },
        updated: [],
        old: {},
    })
    form.requests[1].resolve({
        result: null,
        state: { members: ['x', 'y'], 'members.y.name': '' },
        nodes: {},
    })
    await write

    assert.deepEqual(form.values(), {
        title: 'b',
        members: ['x', 'y'],
        'members.x.name': '',
        'members.y.name': '',
    })
    assert.deepEqual(form.renders.at(-1), { schema: undefined, nodes: {} })
})

test("`FormUpdates.write()` keeps the pending changes when the server refuses the component's method", async () => {
    const form = harness({ title: 'a', members: ['x'] })

    form.set('title', 'b')
    const write = form.updates.write('settings.members', 'delete', {
        item: 'gone',
    })
    await tick()
    form.requests[0].reject(
        Object.assign(new Error('Invalid'), { status: 422 }),
    )
    await assert.rejects(write)

    assert.equal(form.updates.hasPending, true)
    void form.updates.update()
    await tick()
    assert.deepEqual(form.requests[1].request.updated, ['title'])
})

test('`FormUpdates.write()` drops the pending changes when their hook fails with the method', async () => {
    const form = harness({ title: 'a', members: ['x'] })

    form.set('title', 'b')
    const write = form.updates.write('settings.members', 'add', {})
    await tick()
    form.requests[0].reject(Object.assign(new Error('Failed'), { status: 500 }))
    await assert.rejects(write)

    assert.equal(form.updates.hasPending, false)
})
