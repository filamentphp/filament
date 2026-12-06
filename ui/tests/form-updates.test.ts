import assert from 'node:assert/strict'
import { test } from 'node:test'
import type { FormValue, MethodResponse } from '../core/contract.ts'
import {
    FormUpdates,
    mergeSavedState,
    type UpdateRequest,
} from '../react/form-updates.ts'

test('`mergeSavedState()` takes the saved values except for fields edited while the save ran', () => {
    const submitted = {
        site_name: '  Trimmed  ',
        country: 'fr',
        city: 'Paris',
        tags: ['news', 'guides'],
        owner: null,
        manager: null,
    }

    assert.deepEqual(
        mergeSavedState(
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

test('`mergeSavedState()` counts an equal copy of a submitted list as unchanged', () => {
    assert.deepEqual(
        mergeSavedState({ tags: ['news'] }, { tags: ['news'] }, { tags: [] }),
        { tags: [] },
    )
})

/** A `FormUpdates` whose requests resolve or reject when the test says. */
function harness(initial: Record<string, FormValue>) {
    let values = { ...initial }
    const requests: {
        request: UpdateRequest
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

test('`FormUpdates` sends the changes in the order of their last change, with their old values', async () => {
    const form = harness({ title: 'Old', slug: 'old', notes: '' })

    form.set('title', 'New')
    form.set('slug', 'custom')
    form.set('title', 'Newer')
    void form.updates.update()
    await tick()

    assert.equal(form.requests.length, 1)
    assert.deepEqual(form.requests[0].request, {
        field: 'title',
        state: { title: 'Newer', slug: 'custom', notes: '' },
        updated: ['slug', 'title'],
        old: { slug: 'old', title: 'Old' },
    })
})

test('`FormUpdates` drops a change the user undid, and sends nothing when none is left', async () => {
    const form = harness({ title: 'Old', tags: ['a'] })

    form.set('title', 'New')
    form.set('title', 'Old')
    form.set('tags', ['a'])

    assert.deepEqual(await form.updates.update(), { title: 'Old', tags: ['a'] })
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

    form.requests[0].resolve({ result: null, state: { city: null } })
    await first
    await second

    // The second had nothing left to send.
    assert.equal(form.requests.length, 1)
    assert.deepEqual(form.values(), { country: 'uk', city: null })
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

    assert.deepEqual(await sent, {
        title: 'bc',
        slug: 'mine',
        notes: 'from the hook',
    })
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

test('`FormUpdates` drops a render from a request that started before the submit', async () => {
    const form = harness({ title: 'a' })

    form.set('title', 'b')
    const sent = form.updates.update()
    await tick()

    form.updates.submitting()
    // The server saved the title in capitals.
    assert.equal(form.updates.saved({ title: 'B' }), true)
    form.requests[0].resolve({ result: null, schema: [] })
    await sent

    assert.deepEqual(form.renders, [])

    // The server last saw the saved title, not the one the request sent.
    form.set('title', 'x')
    void form.updates.update()
    await tick()
    assert.deepEqual(form.requests[1].request.old, { title: 'B' })
})

test('`FormUpdates` keeps the render of a request started during a save, in either order', async () => {
    for (const saveFirst of [true, false]) {
        const form = harness({ country: 'fr', city: 'paris' })

        form.updates.submitting()
        form.set('country', 'uk')
        const sent = form.updates.update()
        await tick()

        const response = { result: null, state: { city: null }, schema: [] }
        let showsSave: boolean

        if (saveFirst) {
            showsSave = form.updates.saved({ country: 'fr', city: 'paris' })
            form.requests[0].resolve(response)
            await sent
        } else {
            form.requests[0].resolve(response)
            await sent
            showsSave = form.updates.saved({ country: 'fr', city: 'paris' })
        }

        // The update's render, for the new country, wins over the save's.
        assert.equal(showsSave, false, `save first: ${saveFirst}`)
        assert.equal(form.renders.length, 1, `save first: ${saveFirst}`)
        assert.deepEqual(form.values(), { country: 'uk', city: null })

        // The server last saw the update's values.
        form.set('country', 'fr')
        void form.updates.update()
        await tick()
        assert.deepEqual(form.requests[1].request.old, { country: 'uk' })
    }
})

test('`FormUpdates` takes a saved state as the values the server last saw', async () => {
    const form = harness({ title: 'a' })

    form.set('title', 'b')
    form.updates.submitting()
    form.updates.saved({ title: 'b' })

    // The save stored the change, so there's nothing to send.
    await form.updates.update()
    assert.equal(form.requests.length, 0)

    form.set('title', 'c')
    void form.updates.update()
    await tick()

    assert.deepEqual(form.requests[0].request.old, { title: 'b' })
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

test('`FormUpdates.flush()` sends again while the user changes fields, and resolves to the merged values', async () => {
    const form = harness({ title: 'a', slug: 'a' })

    form.set('title', 'b')
    const flushed = form.updates.flush()
    await tick()

    form.set('slug', 'typed')
    form.requests[0].resolve({ result: null, state: { slug: 'b' } })
    await tick()
    await tick()

    assert.equal(form.requests.length, 2)
    assert.deepEqual(form.requests[1].request.updated, ['slug'])

    form.requests[1].resolve({ result: null, state: { title: 'B' } })

    assert.deepEqual(await flushed, { title: 'B', slug: 'typed' })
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
