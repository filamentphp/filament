import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import { afterEach, test, type TestContext } from 'node:test'

import type {
    FormValue,
    LocalItems,
    MethodResponse,
    SchemaComponent,
} from '../core/contract.ts'
import type { EditReview, WriteRequest } from '../react/form-updates.ts'

// The package imports its modules without extensions, as bundlers resolve
// them, so Node tries `.ts` when a relative import has none.
registerHooks({
    resolve: (specifier, context, nextResolve) => {
        try {
            return nextResolve(specifier, context)
        } catch (error) {
            if (
                !specifier.startsWith('.') ||
                /\.[cm]?[jt]sx?$/.test(specifier)
            ) {
                throw error
            }

            return nextResolve(`${specifier}.ts`, context)
        }
    },
})

const {
    FormUpdates,
    failureMessage,
    mergeReloadedState,
    mergeReturnedState,
    withoutRemovedItems,
} = await import('../react/form-updates.ts')
const { components } = await import('../react/components.ts')
const { MethodError } = await import('../react/method-error.ts')
const { replaceNodes } = await import('../react/replace-nodes.ts')
const { reconcileValues } = await import('../react/schema-values.ts')

test('`replaceNodes()` accepts concurrent lazy reads only for the original owner', () => {
    const owner: SchemaComponent = {
        type: 'group',
        key: 'details',
        props: {},
        lazyLoaded: { target: 'schema', fields: ['name'] },
    }
    const sibling = { ...owner, key: 'other' }
    const schema = [{ type: 'group', props: {}, schema: [owner] }, sibling]
    const other = { type: 'group', key: 'other', props: {} }
    const partial = replaceNodes(schema, { other }, sibling)
    assert.equal(partial[0], schema[0])
    const details = { type: 'group', key: 'details', props: {} }
    const loaded = replaceNodes(partial, { details }, owner)
    assert.deepEqual(loaded, [{ ...schema[0], schema: [details] }, other])

    const refreshed = [{ ...owner }]
    assert.equal(replaceNodes(refreshed, { details }, owner), refreshed)
    assert.equal(replaceNodes(loaded, { details }, owner), loaded)
})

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

test('state merges preserve own prototype-named keys without changing the prototype', () => {
    const returned = JSON.parse(
        '{"__proto__":{"safe":"value"},"constructor":"new","toString":null}',
    )

    for (const merge of [mergeReturnedState, mergeReloadedState]) {
        const merged = merge({}, {}, returned)
        assert.deepEqual(merged, returned)
        assert.equal(Object.getPrototypeOf(merged), Object.prototype)
        assert.equal(JSON.stringify(merged), JSON.stringify(returned))
        assert.deepEqual(merge({ ['__proto__']: {} }, {}, returned), {
            ...returned,
            ['__proto__']: {},
        })
    }
})

test('`mergeReturnedState()` counts an equal copy of a submitted list as unchanged', () => {
    assert.deepEqual(
        mergeReturnedState(
            { tags: ['news'] },
            { tags: ['news'] },
            { tags: [] },
        ),
        {
            tags: [],
        },
    )
})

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

test('`withoutRemovedItems()` drops the values under the items a list lost', () => {
    assert.deepEqual(
        withoutRemovedItems(
            {
                members: ['b'],
                'members.a.name': 'Ann',
                'members.a.roles': ['admin'],
                'members.b.name': 'Bo',
                'members.ab.name': 'Kept',
                'members.a': 'kept, not under an item',
            },
            { members: ['a', 'b'] },
            ['members'],
        ),
        {
            members: ['b'],
            'members.b.name': 'Bo',
            'members.ab.name': 'Kept',
            'members.a': 'kept, not under an item',
        },
    )
})

test('`withoutRemovedItems()` drops the values of nested items under an outer item the list lost', () => {
    assert.deepEqual(
        withoutRemovedItems(
            {
                members: ['b'],
                'members.a.name': 'Ann',
                'members.a.links': ['x'],
                'members.a.links.x.url': 'https://a.test',
                'members.b.links': ['y'],
                'members.b.links.y.url': 'https://b.test',
            },
            { members: ['a', 'b'] },
            ['members'],
        ),
        {
            members: ['b'],
            'members.b.links': ['y'],
            'members.b.links.y.url': 'https://b.test',
        },
    )
})

test("`mergeReturnedState()` replaces a value of another type, and keeps `0`, `false`, `''` and `null` apart", () => {
    const sent = { a: { x: 1 }, b: [1], c: 'text', d: 0, e: false, f: '' }

    assert.deepEqual(
        mergeReturnedState(sent, sent, {
            a: 'flat',
            b: { x: 1 },
            c: null,
            d: false,
            e: '',
            f: null,
        }),
        { a: 'flat', b: { x: 1 }, c: null, d: false, e: '', f: null },
    )
    assert.deepEqual(
        mergeReturnedState(
            { zero: 0, no: false, empty: '' },
            { zero: null, no: null, empty: null },
            { zero: 'server', no: 'server', empty: 'server' },
        ),
        { zero: 0, no: false, empty: '' },
        'a falsy value the user set counts as an edit',
    )
})

test('`mergeReloadedState()` drops the values the reload no longer holds and keeps edits to fields it still holds', () => {
    assert.deepEqual(
        mergeReloadedState(
            { title: 'typed', notes: '', code: 'secret', draft: 'x' },
            { title: 'a', notes: '', code: 'secret', draft: 'x' },
            { title: 'a', notes: 'trimmed', added: null },
        ),
        { title: 'typed', notes: 'trimmed', added: null },
    )
})

test("`mergeReloadedState()` takes the server's values under a list whose item keys it changed", () => {
    assert.deepEqual(
        mergeReloadedState(
            {
                members: ['1', '2'],
                'members.1.name': 'B typed',
                'members.2.name': 'C',
                title: 'typed',
            },
            {
                members: ['1', '2'],
                'members.1.name': 'B',
                'members.2.name': 'C',
                title: 'a',
            },
            {
                members: ['0', '1'],
                'members.0.name': 'B',
                'members.1.name': 'C',
                title: 'a',
            },
        ),
        {
            members: ['0', '1'],
            'members.0.name': 'B',
            'members.1.name': 'C',
            title: 'typed',
        },
    )
})

// Every form a test made, destroyed after it, so no request's timeout outlives it.
const forms: { destroy: () => void }[] = []

afterEach(() => {
    for (const form of forms.splice(0)) {
        form.destroy()
    }
})

/** A `FormUpdates` whose requests resolve or reject when the test says. */
function harness(
    initial: Record<string, FormValue>,
    initialSchema?: SchemaComponent[],
    localItems?: LocalItems,
    editBaseline?: string,
) {
    let values = { ...initial }
    let baseline = initial
    let schema = initialSchema ?? []
    let review: EditReview | undefined
    const requests: {
        request: WriteRequest
        signal: AbortSignal
        resolve: (response: MethodResponse<unknown>) => void
        reject: (error: unknown) => void
    }[] = []
    const renders: SchemaComponent[][] = []
    // Each failure's error, and `'succeeded'` when the form clears it.
    const reports: unknown[] = []
    const updates = new FormUpdates(
        {
            values: () => values,
            ...(initialSchema ? { schema: () => schema } : {}),
            localItems,
            editBaseline,
            baseline: () => baseline,
            onSaved: (next) => {
                baseline = next
            },
            onReview: (next) => {
                review = next
            },
            setValues: (next, nextSchema) => {
                const reconciled = reconcileValues(
                    schema,
                    values,
                    nextSchema,
                    next,
                )
                values = reconciled.values
                schema = nextSchema
                renders.push(schema)
                for (const name of reconciled.changed) updates.changed(name)
            },
            // Like `fetch()`, the request rejects with the signal's reason
            // when it aborts.
            send: (request, signal) =>
                new Promise((resolve, reject) => {
                    signal.addEventListener('abort', () =>
                        reject(signal.reason),
                    )
                    requests.push({ request, signal, resolve, reject })
                }),
            failed: (error) => reports.push(error),
            clearFailure: () => reports.push('succeeded'),
        },
        initial,
    )
    forms.push(updates)

    return {
        updates,
        requests,
        renders,
        reports,
        review: () => review,
        baseline: () => baseline,
        values: () => values,
        set: (name: string, value: FormValue) => {
            values = { ...values, [name]: value }
            updates.changed(name)
        },
        /**
         * Runs an update, answers it without changes, and resolves to the
         * state paths it sent, or none when it didn't run.
         */
        async nextUpdated(): Promise<string[]> {
            const count = requests.length
            const update = updates.update()
            await tick()

            if (requests.length === count) {
                assert.equal(await update, null)

                return []
            }

            const sent = requests.at(-1)!
            sent.resolve({ result: null })
            await update

            return sent.request.updated
        },
    }
}

// `setImmediate()`, which tests that mock `setTimeout()` leave alone.
const tick = () => new Promise((resolve) => setImmediate(resolve))

test('a section save acknowledges only the saved values and leaves later edits queued', async () => {
    const form = harness({ city: 'Rome', check: '', note: 'First' })
    form.set('city', 'paris')
    form.set('check', 'yes')
    form.set('note', 'Second')
    const saving = form.updates.write('order.delivery.save', 'action', {})
    await tick()
    form.set('city', 'Berlin')
    form.set('note', 'Third')
    form.requests[0].resolve({
        result: null,
        validatedPaths: ['city', 'check'],
        savedPaths: ['city'],
        state: { city: 'Paris' },
    })
    await saving
    assert.deepEqual(form.values(), {
        city: 'Berlin',
        check: 'yes',
        note: 'Third',
    })
    assert.deepEqual(form.baseline(), {
        city: 'Paris',
        check: '',
        note: 'First',
    })
    assert.deepEqual(await form.nextUpdated(), ['city', 'note'])
})

test('a section refill keeps late typing on a new row when the server assigns its identity', async () => {
    const form = harness(
        { lines: ['a'], 'lines.a.name': 'Draft' },
        [
            {
                type: 'repeater',
                props: { name: 'lines', itemIdentity: '_record' },
            },
        ],
        undefined,
        'first',
    )
    const saving = form.updates.write('order.saveLines', 'action', {})
    await tick()
    form.set('lines.a.name', 'Still typing')
    form.requests[0].resolve({
        result: null,
        savedPaths: ['lines'],
        editBaseline: 'next',
        state: { 'lines.a._record': 12, 'lines.a.name': 'Draft' },
    })
    await saving
    assert.equal(form.values()['lines.a.name'], 'Still typing')
    assert.equal(form.review()?.reason, 'structure')
    await assert.rejects(form.updates.submit())
})

for (const remote of ['Remote', 'Draft']) {
    test(`typing Draft during a refresh returning ${remote} keeps its pending hook until submit`, async () => {
        const form = harness(
            { name: 'First', brief: 'Opening' },
            [],
            undefined,
            'opening',
        )
        form.set('name', 'Saved')
        const save = form.updates.submit()
        await tick()
        form.requests[0].resolve({
            result: null,
            submitted: {
                schema: [],
                state: form.values(),
                editBaseline: 'saved',
            },
        })
        await save
        const refresh = form.updates.refresh()
        await tick()
        assert.deepEqual(form.requests[1].request.updated, [])
        form.set('name', 'Draft')
        const submit = form.updates.submit()
        form.requests[1].resolve({
            result: null,
            state: { name: remote, brief: 'Revised' },
            schema: [],
            editBaseline: 'unseen',
        })
        await tick()
        assert.equal(form.requests[2].request.method, 'filament:refreshForm')
        assert.equal(form.requests[2].request.editBaseline, 'saved')
        assert.deepEqual(form.requests[2].request.updated, ['name'])
        form.requests[2].resolve({
            result: null,
            state: { name: 'Draft', brief: 'Revised' },
            schema: [],
            editBaseline: 'merged',
        })
        await refresh
        await tick()
        const { request, resolve } = form.requests[3]
        assert.equal(request.editBaseline, 'merged')
        assert.deepEqual(request.state, { name: 'Draft', brief: 'Revised' })
        assert.deepEqual(request.old, { name: 'Saved' })
        resolve({ result: null, errors: { name: 'Required' } })
        await submit
    })
}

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

test('`FormUpdates` sends prototype-named fields with absent old values as null', async () => {
    const form = harness({})

    for (const name of ['constructor', 'toString', '__proto__']) {
        form.set(name, {})
    }

    assert.deepEqual(await form.nextUpdated(), [
        'constructor',
        'toString',
        '__proto__',
    ])
    assert.deepEqual(form.requests[0].request.old, {
        constructor: null,
        toString: null,
        ['__proto__']: null,
    })
    assert.deepEqual(await form.nextUpdated(), [])
})

test('`FormUpdates` drops a change the user undid, and sends no update when none is left', async () => {
    const form = harness({ title: 'Old', tags: ['a'] })

    form.set('title', 'New')
    form.set('title', 'Old')
    form.set('tags', ['a'])

    assert.equal(await form.updates.update(), null)
    assert.equal(form.requests.length, 0)
    assert.deepEqual(form.reports, ['succeeded'])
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
    assert.deepEqual(form.renders, [[]])
})

test('`FormUpdates` keeps what the user changed while a request ran', async () => {
    const form = harness({ title: 'a', slug: 'a', notes: '' })

    form.set('title', 'b')
    const sent = form.updates.update()
    await tick()

    // Typed while the request ran: the server's slug loses to the user's, and
    // the title's newer change waits.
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

    void form.updates.update()
    await tick()

    // The old value is what the server last saw: the title the first request
    // sent, and the slug its hook returned.
    assert.deepEqual(form.requests[1].request.updated, ['slug', 'title'])
    assert.deepEqual(form.requests[1].request.old, { slug: 'b', title: 'b' })
})

test('`FormUpdates` sends nothing for fields the user changed away and back while a request ran', async () => {
    const form = harness({ title: 'a', slug: 'a' })

    form.set('title', 'b')
    const sent = form.updates.update()
    await tick()

    // Back to what the request sent, and to what the server already had.
    form.set('title', 'c')
    form.set('title', 'b')
    form.set('slug', 'x')
    form.set('slug', 'a')
    form.requests[0].resolve({ result: null })
    await sent

    assert.deepEqual(await form.nextUpdated(), [])
    assert.equal(form.requests.length, 1)
})

test('`FormUpdates` keeps the changes of a failed request and reports it until one succeeds', async () => {
    const form = harness({ title: 'a' })
    const error = new Error('offline')

    form.set('title', 'b')
    const failed = form.updates.update()
    await tick()
    form.requests[0].reject(error)

    await assert.rejects(failed, error)
    assert.deepEqual(form.reports, [error])

    const retried = form.updates.update()
    await tick()

    assert.deepEqual(form.requests[1].request.updated, ['title'])
    assert.deepEqual(form.requests[1].request.old, { title: 'a' })

    form.requests[1].resolve({ result: null })
    await retried

    assert.deepEqual(form.reports, [error, 'succeeded'])
    assert.deepEqual(await form.nextUpdated(), [])
})

test("`FormUpdates` drops the changes the server refused, so they don't block the submit", async () => {
    const form = harness({ title: 'a', slug: 'a' })
    const error = new MethodError('Unprocessable', 422)

    form.set('title', 'b')
    const failed = form.updates.update()
    await tick()
    // Changed while the request ran, so it's still sent.
    form.set('slug', 'c')
    form.requests[0].reject(error)

    await assert.rejects(failed, error)
    assert.deepEqual(form.reports, [error])
    assert.deepEqual(await form.nextUpdated(), ['slug'])
})

test('`FormUpdates` sends a refused field again once it changes again, with the refused value as its old one', async () => {
    const form = harness({ title: 'a' })

    form.set('title', 'b')
    const failed = form.updates.update()
    await tick()
    form.requests[0].reject(new MethodError('Server error', 500))
    await assert.rejects(failed)

    form.set('title', 'c')
    void form.updates.update()
    await tick()

    assert.deepEqual(form.requests[1].request.updated, ['title'])
    assert.deepEqual(form.requests[1].request.old, { title: 'b' })
})

test('`FormUpdates` keeps the changes when the server is busy or unreachable', async () => {
    for (const status of [408, 429, 502, 503, 504]) {
        const form = harness({ title: 'a' })
        const error = new MethodError(String(status), status)

        form.set('title', 'b')
        const failed = form.updates.update()
        await tick()
        form.requests[0].reject(error)
        await assert.rejects(failed, error)

        assert.deepEqual(
            await form.nextUpdated(),
            ['title'],
            `status ${status}`,
        )
    }
})

test('`FormUpdates` reports an expired page, a lost session and a refused permission, and drops their changes', async () => {
    const messages: Record<number, RegExp> = {
        419: /expired\. Reload/,
        401: /no longer signed in/,
        403: /aren't allowed/,
    }

    for (const [status, message] of Object.entries(messages)) {
        const form = harness({ title: 'a' })
        const error = new MethodError(status, Number(status))

        form.set('title', 'b')
        const failed = form.updates.update()
        await tick()
        form.requests[0].reject(error)
        await assert.rejects(failed, error)

        assert.deepEqual(form.reports, [error], `status ${status}`)
        assert.match(failureMessage(error), message)
        assert.deepEqual(await form.nextUpdated(), [], `status ${status}`)
    }

    assert.match(
        failureMessage(new MethodError('Unprocessable', 422)),
        /Check them/,
    )
    assert.match(failureMessage(new TypeError('Failed')), /connection/)
})

test('`FormUpdates.update()` fails after 30 seconds without a response, and keeps its changes', async (context) => {
    context.mock.timers.enable({ apis: ['setTimeout'] })
    const form = harness({ title: 'a' })

    form.set('title', 'b')
    const update = form.updates.update()
    await tick()

    context.mock.timers.tick(29_999)
    assert.equal(form.requests[0].signal.aborted, false)

    context.mock.timers.tick(1)
    await assert.rejects(update, { name: 'TimeoutError' })
    assert.equal(form.reports.length, 1)
    assert.match(failureMessage(form.reports[0]), /connection/)

    const retried = form.updates.update()
    await tick()
    assert.deepEqual(form.requests[1].request.updated, ['title'])
    form.requests[1].resolve({ result: null })
    await retried
})

test('`FormUpdates.submit()` and `write()` wait for a response however long it takes', async (context) => {
    context.mock.timers.enable({ apis: ['setTimeout'] })
    const form = harness({ title: 'a', members: [] })

    form.set('title', 'b')
    const submit = form.updates.submit()
    await tick()
    context.mock.timers.tick(120_000)
    assert.equal(form.requests[0].signal.aborted, false)
    form.requests[0].resolve({
        result: null,
        submitted: { state: form.values(), schema: [] },
    })
    await submit

    const write = form.updates.write('settings.members', 'add', {})
    await tick()
    context.mock.timers.tick(120_000)
    assert.equal(form.requests[1].signal.aborted, false)
    form.requests[1].resolve({ result: null })
    await write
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

    assert.deepEqual(form.reports, [error, 'succeeded'])
    assert.equal(form.requests.length, 1)
})

test('`FormUpdates` renders the whole `schema` when a response has both it and `nodes`', async () => {
    const form = harness({ title: 'a' })
    const schema = [{ type: 'text', props: { content: 'All' } }]

    form.set('title', 'b')
    const update = form.updates.update()
    await tick()
    form.requests[0].resolve({
        result: null,
        schema,
        nodes: { title: { type: 'text', props: { content: 'One' } } },
    })
    await update

    assert.deepEqual(form.renders, [schema])
})

test("`FormUpdates.submit()` renders `submitted.schema` before the response's own", async () => {
    const form = harness({ title: 'a' })
    const submitted = [{ type: 'text', props: { content: 'Reloaded' } }]

    const submit = form.updates.submit()
    await tick()
    form.requests[0].resolve({
        result: null,
        submitted: { state: { title: 'a' }, schema: submitted },
        schema: [],
        nodes: {},
    })
    await submit

    assert.deepEqual(form.renders, [submitted])
})

test('`FormUpdates.submit()` sends the pending changes after the updates before it, even with none', async () => {
    const form = harness({ title: 'a', slug: 'a' })

    form.set('title', 'b')
    const update = form.updates.update()
    void form.updates.submit()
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

test("`FormUpdates.submit()` applies the hooks' values with the errors, and counts the changes as sent", async () => {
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
    assert.equal(form.renders.length, 1)
    assert.deepEqual(await form.nextUpdated(), [])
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

    // The server trimmed the title, and the notes typed meanwhile wait.
    assert.deepEqual(form.values(), { title: 'b', notes: 'typed' })
    assert.deepEqual(form.renders, [[]])

    form.set('title', 'c')
    void form.updates.update()
    await tick()

    assert.deepEqual(form.requests[1].request.updated, ['notes', 'title'])
    assert.deepEqual(form.requests[1].request.old, { notes: '', title: 'b' })
})

test('a queued repeat retains the values actually sent after a preceding live update', async () => {
    const form = harness({ name: '', role: 'Reader' })
    const repeat = { state: form.values(), schema: [], retain: ['role'] }
    form.set('name', 'Ada')
    const update = form.updates.update()
    await tick()
    const first = form.updates.submit({}, repeat)
    form.requests[0].resolve({ result: null, state: { role: 'Editor' } })
    await update
    await tick()
    assert.deepEqual(form.requests[1].request.state, {
        name: 'Ada',
        role: 'Editor',
    })
    form.requests[1].resolve({
        result: null,
        submitted: { state: {}, schema: [] },
    })
    await first
    assert.deepEqual(form.values(), { name: '', role: 'Editor' })

    form.set('name', 'Grace')
    const second = form.updates.submit({}, repeat)
    await tick()
    assert.deepEqual(form.requests[2].request.updated, ['name'])
    assert.deepEqual(form.requests[2].request.state, {
        name: 'Grace',
        role: 'Editor',
    })
    form.requests[2].resolve({
        result: null,
        submitted: { state: {}, schema: [] },
    })
    await second
    assert.deepEqual(form.values(), { name: '', role: 'Editor' })
    assert.deepEqual(repeat.state, { name: '', role: 'Reader' })
})

test('`resetFormAfterSubmit` starts another create without the created record’s `editBaseline`', async () => {
    const form = harness({ name: '', role: 'Reader' })
    const repeat = { state: form.values(), schema: [], retain: ['role'] }
    form.set('name', 'Ada')
    form.set('role', 'Editor')
    const create = form.updates.submit({}, repeat)
    await tick()
    form.requests[0].resolve({
        result: null,
        submitted: {
            state: { name: 'Ada', role: 'Author' },
            schema: [{ type: 'custom-input', props: { name: 'name' } }],
            editBaseline: 'created',
        },
    })
    const state = { name: '', role: 'Editor' }
    assert.deepEqual((await create).submitted, { state, schema: [] })
    assert.deepEqual(form.values(), state)
    assert.deepEqual(form.renders, [[]])

    form.set('name', 'Grace')
    const second = form.updates.submit({}, repeat)
    await tick()
    const { request } = form.requests[1]
    assert.equal('editBaseline' in request, false)
    assert.deepEqual(request.state, { name: 'Grace', role: 'Editor' })
    assert.deepEqual(request.updated, ['name'])
    assert.deepEqual(request.old, { name: '' })
    form.requests[1].resolve({
        result: null,
        submitted: { state: request.state, schema: [], editBaseline: 'second' },
    })
    await second
    assert.deepEqual(form.values(), state)
})

for (const source of ['retained', 'callback', 'reset', 'lazy']) {
    test(`a repeat submit handles rows added to an empty collection (${source})`, async () => {
        const field = (name: string) => ({
            type: 'text-input',
            props: { name, type: 'text' },
        })
        const row = {
            type: 'repeater-item',
            props: { item: 'a' },
            schema: [field('items.a.name')],
        }
        const collection = {
            type: 'repeater',
            key: 'form.items',
            props: { name: 'items' },
            schema: [],
        }
        const details = field('project.brief.summary')
        const section = { type: 'section', key: 'form.section', props: {} }
        const lazy = source === 'lazy'
        const opening = [
            lazy
                ? {
                      ...section,
                      lazyLoaded: {
                          target: 'schema' as const,
                          fields: ['items'],
                      },
                  }
                : collection,
            details,
            field('project.briefing'),
        ]
        const state = {
            items: [],
            'project.brief.summary': '',
            'project.briefing': '',
        }
        const form = harness(state, opening)
        const populated = { ...collection, schema: [row] }
        const added = [
            lazy ? { ...section, schema: [populated] } : populated,
            ...opening.slice(1),
        ]
        const add = form.updates.write('form.items', 'add', {})
        await tick()
        form.requests[0].resolve({
            result: null,
            state: { items: ['a'], 'items.a.name': '' },
            schema: source === 'callback' ? opening : added,
        })
        await add
        form.set('items.a.name', '  Ada  ')
        form.set('items.a.id', 42)
        form.set('project.brief.summary', 'Draft')
        form.set('project.briefing', 'Unrelated')
        const create = form.updates.submit(
            {},
            {
                state,
                schema: opening,
                retain:
                    source === 'retained' || lazy
                        ? ['items', 'project.brief']
                        : [],
            },
        )
        await tick()
        form.requests[1].resolve({
            result: null,
            submitted: {
                state: { items: ['a'], 'items.a.name': 'Ada' },
                schema: source === 'callback' ? added : opening,
            },
            actionSuccess:
                source === 'callback'
                    ? {
                          preserve: {
                              items: ['a'],
                              'items.a.name': 'Suggested',
                              'items.a.id': 42,
                              'project.brief.summary': 'Draft',
                          },
                      }
                    : undefined,
        })
        const expected =
            source === 'reset'
                ? state
                : {
                      items: ['a'],
                      'items.a.name':
                          source === 'callback' ? 'Suggested' : '  Ada  ',
                      'project.brief.summary': 'Draft',
                      'project.briefing': '',
                  }
        const schema = source === 'reset' || lazy ? opening : added
        assert.deepEqual((await create).submitted, { state: expected, schema })
        assert.deepEqual(form.values(), expected)
        assert.deepEqual(form.renders.at(-1), schema)
        assert.deepEqual(collection.schema, [])
        assert.deepEqual(await form.nextUpdated(), [])
    })
}

test('retaining unchanged repeater keys resets controls governed by a parent toggle', async () => {
    const schema = (disabled: boolean) => [
        {
            type: 'repeater',
            props: { name: 'members' },
            schema: [
                {
                    type: 'repeater-item',
                    props: { item: 'a' },
                    schema: [
                        {
                            type: 'text-input',
                            props: { name: 'members.a.name', disabled },
                        },
                    ],
                },
            ],
        },
        { type: 'toggle', props: { name: 'enabled' } },
    ]
    const state = { members: ['a'], 'members.a.name': '', enabled: false }
    const form = harness(
        { ...state, enabled: true, 'members.a.name': 'Ada' },
        schema(false),
    )
    const opening = { state, schema: schema(true) }
    const create = form.updates.submit({}, { ...opening, retain: ['members'] })
    await tick()
    form.requests[0].resolve({ result: null, submitted: opening })
    await create
    assert.deepEqual(form.values(), { ...state, 'members.a.name': 'Ada' })
    assert.deepEqual(form.renders.at(-1), opening.schema)
})

test('retaining a builder keeps each new block type for the next submission', async () => {
    const blocks = [{ name: 'heading', label: 'Heading' }]
    const body = {
        type: 'builder',
        key: 'form.body',
        props: { name: 'body', itemIdentity: 'type', blocks },
        schema: [],
    }
    const state = { body: [] }
    const form = harness(state, [body])
    const added = {
        body: ['a', 'b'],
        'body.a.type': 'heading',
        'body.a.data.text': 'First',
        'body.b.type': 'heading',
        'body.b.data.text': 'Last',
        'body.b.data.links': ['c'],
        'body.b.data.links.c.type': 'link',
    }
    const insert = form.updates.write('form.body', 'add', {})
    await tick()
    const full = {
        ...body,
        props: { ...body.props, blocks: [] },
        schema: [
            {
                type: 'builder-item',
                props: { item: 'a' },
                schema: [
                    { type: 'text-input', props: { name: 'body.a.data.text' } },
                ],
            },
            {
                type: 'builder-item',
                key: 'form.body.b',
                props: { item: 'b' },
                lazyLoaded: {
                    target: 'schema',
                    fields: ['body.b.data.text', 'body.b.data.links'],
                    typedCollections: ['body.b.data.links'],
                },
                schema: [{ type: 'slot', props: { slot: 'editButton' } }],
            },
        ],
    }
    form.requests[0].resolve({ result: null, state: added, schema: [full] })
    await insert
    const create = form.updates.submit(
        {},
        { state, schema: [body], retain: ['body'] },
    )
    await tick()
    form.requests[1].resolve({
        result: null,
        submitted: { state: added, schema: [body] },
    })
    await create
    const next = form.updates.submit({})
    await tick()
    assert.deepEqual(form.requests[2].request.state, added)
    assert.deepEqual(form.renders.at(-1)[0].props.blocks, [])
    form.requests[2].resolve({
        result: null,
        submitted: { state: added, schema: [full] },
    })
    await next

    const remove = form.updates.write('form.body', 'delete', {})
    await tick()
    form.requests[3].resolve({ result: null, state, schema: [body] })
    await remove
    const cleared = form.updates.submit(
        {},
        { state: added, schema: [full], retain: ['body'] },
    )
    await tick()
    form.requests[4].resolve({
        result: null,
        submitted: { state, schema: [body] },
    })
    await cleared
    assert.deepEqual(form.renders.at(-1)[0].props.blocks, blocks)
})

test('retaining a builder follows a type change even when the item keys did not change', async () => {
    const body = (field: string) => ({
        type: 'builder',
        props: { name: 'body', itemIdentity: 'type' },
        schema: [
            {
                type: 'builder-item',
                props: { item: 'a' },
                schema: [
                    {
                        type: 'text-input',
                        props: { name: `body.a.data.${field}` },
                    },
                ],
            },
        ],
    })
    const state = {
        body: ['a'],
        'body.a.type': 'image',
        'body.a.data.url': 'old',
    }
    const schema = [body('url')]
    const form = harness(state, schema)
    const replace = form.updates.write('form.body', 'replace', {})
    await tick()
    form.requests[0].resolve({
        result: null,
        state: { 'body.a.type': 'heading', 'body.a.data.title': '' },
        schema: [body('title')],
    })
    await replace
    form.set('body.a.data.title', 'Welcome')
    const create = form.updates.submit({}, { state, schema, retain: ['body'] })
    await tick()
    const draft = {
        body: ['a'],
        'body.a.type': 'heading',
        'body.a.data.title': 'Welcome',
    }
    form.requests[1].resolve({
        result: null,
        submitted: { state: draft, schema: [body('title')] },
    })
    await tick()
    if (form.requests[2]) {
        assert.deepEqual(form.requests[2].request.state, draft)
        form.requests[2].resolve({ result: null, schema: [body('title')] })
    }
    await create
    assert.deepEqual(form.values(), draft)
})

test('an empty builder refreshes its picker when only the parent toggle is retained', async () => {
    const body = {
        type: 'builder',
        props: { name: 'body', itemIdentity: 'type', blocks: [] },
        schema: [],
    }
    const toggle = { type: 'toggle', props: { name: 'enabled' } }
    const opening = {
        state: { body: [], enabled: false, title: '' },
        schema: [
            body,
            toggle,
            { type: 'text-input', props: { name: 'title' } },
        ],
    }
    const draft = { ...opening.state, enabled: true }
    const form = harness({ ...draft, title: 'First' }, opening.schema)
    const create = form.updates.submit(
        {},
        { ...opening, retain: ['enabled', 'body'] },
    )
    await tick()
    form.requests[0].resolve({ result: null, submitted: opening })
    await tick()
    assert.deepEqual(form.requests[1].request.state, draft)
    const blocks = [{ name: 'heading', label: 'Heading' }]
    form.requests[1].resolve({
        result: null,
        schema: [{ ...body, props: { ...body.props, blocks } }, toggle],
    })
    await create
    assert.deepEqual(form.renders.at(-1)[0].props.blocks, blocks)
})

test('create another keeps only preserved block fields and resolves the picker against reset parent values', async () => {
    const block = {
        type: 'builder-item',
        props: { item: 'a' },
        schema: ['text', 'secret'].map((name) => ({
            type: 'text-input',
            props: { name: `body.a.data.${name}` },
        })),
    }
    const body = {
        type: 'builder',
        key: 'form.body',
        props: { name: 'body', itemIdentity: 'type', blocks: [] },
        schema: [block],
    }
    const preserve = { body: ['a'], 'body.a.data.text': 'First' }
    const draft = { ...preserve, 'body.a.type': 'heading', limit: 2 }
    const form = harness(
        { ...draft, limit: 1, 'body.a.data.secret': 'excluded' },
        [body],
    )
    const opening = {
        state: { body: [], limit: 2 },
        schema: [{ ...body, schema: [] }],
    }
    const create = form.updates.submit(
        { another: true },
        { ...opening, retain: [], useFreshDefaults: true },
    )
    await tick()
    form.requests[0].resolve({
        result: null,
        submitted: opening,
        actionSuccess: { preserve },
    })
    await tick()
    assert.deepEqual(form.requests[1].request.state, draft)
    assert.equal(form.requests[1].request.method, 'afterStateUpdated')
    assert.deepEqual(form.requests[1].request.updated, [])
    const blocks = [{ name: 'heading', label: 'Heading' }]
    form.requests[1].resolve({
        result: null,
        schema: [{ ...body, props: { ...body.props, blocks } }],
    })
    await create
    assert.deepEqual(form.renders.at(-1)[0].props.blocks, blocks)
    assert.deepEqual(form.values(), draft)
})

test('`resetFormAfterSubmit` preserves typing in a newly added row that resetting a create would remove', async () => {
    const form = harness({ rows: [] }, [])
    const repeat = { state: form.values(), schema: [], retain: [] }
    form.set('rows', ['a'])
    form.set('rows.a.name', 'Before')
    const create = form.updates.submit({}, repeat)
    await tick()
    form.set('rows.a.name', 'Later')
    form.requests[0].resolve({
        result: null,
        submitted: {
            state: form.requests[0].request.state,
            schema: [],
            editBaseline: 'created',
        },
    })
    await create
    assert.deepEqual(form.values(), { rows: ['a'], 'rows.a.name': 'Later' })
    assert.deepEqual(form.renders, [])
    assert.deepEqual(form.review(), {
        reason: 'structure',
        fields: [],
        refilled: true,
    })
    await assert.rejects(form.updates.submit())
    assert.equal(form.requests.length, 1)
})

test('`resetFormAfterSubmit` keeps a protected refill’s values and schema with its new baseline', async () => {
    const form = harness(
        { title: 'Opening', notes: 'Old' },
        [],
        undefined,
        'first',
    )
    const repeat = { state: form.values(), schema: [], retain: ['title'] }
    form.set('title', 'Draft')
    const save = form.updates.submit({}, repeat)
    const again = form.updates.submit()
    await tick()
    const submitted = {
        state: { title: 'Normalized', notes: 'Concurrent' },
        schema: [
            { type: 'custom-input', key: 'notes', props: { name: 'notes' } },
        ],
        editBaseline: 'second',
    }
    form.requests[0].resolve({ result: null, submitted })
    assert.deepEqual((await save).submitted, submitted)
    assert.deepEqual(form.values(), submitted.state)
    assert.deepEqual(form.renders, [submitted.schema])
    await tick()
    assert.equal(form.requests[1].request.editBaseline, 'second')
    assert.deepEqual(form.requests[1].request.state, submitted.state)
    assert.deepEqual(form.requests[1].request.updated, [])
    form.requests[1].resolve({ result: null })
    await again
})

test('a repeat submit merges newer typing over the opening draft and keeps it pending', async () => {
    const form = harness({ title: '', notes: 'Default' })
    form.set('title', 'First')
    form.set('notes', 'First notes')
    const submit = form.updates.submit(
        {},
        {
            state: { title: '', notes: 'Default' },
            schema: [],
            retain: [],
        },
    )
    await tick()
    form.set('title', 'Second')
    form.requests[0].resolve({
        result: null,
        submitted: {
            state: { title: 'First', notes: 'First notes' },
            schema: [],
        },
    })
    await submit
    assert.deepEqual(form.values(), { title: 'Second', notes: 'Default' })
    assert.deepEqual(await form.nextUpdated(), ['title'])
    assert.deepEqual(form.requests[1].request.old, { title: '' })
})

test('`FormUpdates.destroy()` stops waiting requests and reports no failure', async () => {
    const form = harness({ title: 'a' })

    form.set('title', 'b')
    const sent = form.updates.update()
    form.updates.destroy()

    await assert.rejects(sent)
    assert.equal(form.requests.length, 0)
    assert.deepEqual(form.reports, [])
})

test('`FormUpdates.destroy()` aborts the request in flight, and applies and reports nothing', async () => {
    const form = harness({ title: 'a' })

    form.set('title', 'b')
    const sent = form.updates.update()
    await tick()
    form.updates.destroy()

    assert.equal(form.requests[0].signal.aborted, true)
    await assert.rejects(sent, { name: 'AbortError' })

    // A response read before the abort applies nothing either.
    const other = harness({ title: 'a' })
    other.set('title', 'b')
    const answered = other.updates.update()
    await tick()
    other.requests[0].resolve({
        result: null,
        state: { title: 'from the hook' },
        schema: [],
    })
    other.updates.destroy()
    await assert.rejects(answered)

    for (const destroyed of [form, other]) {
        assert.deepEqual(destroyed.reports, [])
        assert.deepEqual(destroyed.values(), { title: 'b' })
        assert.deepEqual(destroyed.renders, [])
    }
})

test("`FormUpdates.write()` runs a component's writing method in turn, with the pending changes, and applies its values and render", async () => {
    const summary = { type: 'text', key: 'summary', props: { content: 'One' } }
    const form = harness({ title: 'a', members: ['x'], 'members.x.name': '' }, [
        summary,
    ])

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
    const updated = { ...summary, props: { content: 'Two' } }
    form.requests[1].resolve({
        result: null,
        state: { members: ['x', 'y'], 'members.y.name': '' },
        nodes: { summary: updated },
    })
    await write

    assert.deepEqual(form.values(), {
        title: 'b',
        members: ['x', 'y'],
        'members.x.name': '',
        'members.y.name': '',
    })
    assert.deepEqual(form.renders, [[updated]])
})

test('`FormUpdates.write()` runs writes queued back to back in turn, each with the values before it applied', async () => {
    const form = harness({ members: ['x'], 'members.x.name': 'Ann' })

    const first = form.updates.write('members', 'add', {})
    const second = form.updates.write('members', 'duplicate', { item: 'x' })
    await tick()

    assert.equal(form.requests.length, 1)
    form.requests[0].resolve({
        result: null,
        state: { members: ['x', 'y'], 'members.y.name': '' },
    })
    await first
    await tick()

    assert.deepEqual(form.requests[1].request, {
        component: 'members',
        method: 'duplicate',
        arguments: { item: 'x' },
        state: {
            members: ['x', 'y'],
            'members.x.name': 'Ann',
            'members.y.name': '',
        },
        updated: [],
        old: {},
    })
    form.requests[1].resolve({
        result: null,
        state: { members: ['x', 'z', 'y'], 'members.z.name': 'Ann' },
    })
    await second

    assert.deepEqual(form.values().members, ['x', 'z', 'y'])
})

test('`FormUpdates.write()` copies nested rows within the combined limit and submits pending changes in order', async () => {
    const teams = (items: string[]) => ({
        key: 'groups',
        type: 'list',
        props: { name: 'teams' },
        schema: items.map((item) => ({
            key: `groups.${item}`,
            type: 'row',
            props: { item },
            schema: [
                {
                    key: `groups.${item}.people`,
                    type: 'list',
                    props: { name: `teams.${item}.members` },
                    schema: [
                        {
                            key: `groups.${item}.people.__fi__`,
                            type: 'row',
                            props: { item: '__fi__' },
                        },
                    ],
                },
            ],
        })),
    })
    const form = harness({ teams: [] }, [teams([])], {
        limit: 4,
        fields: {
            teams: { limit: 5, mode: 'create' },
            'teams.__fi__.members': { limit: 3, mode: 'create' },
        },
        schema: [teams(['__fi__'])],
        state: {
            'teams.__fi__.members': ['__fi__'],
            'teams.__fi__.members.__fi__.name': 'New',
        },
    })
    await form.updates.write('groups', 'add', {}, { edit: { name: 'teams' } })
    const [team] = form.values().teams as string[]
    const members = `teams.${team}.members`
    assert.deepEqual(form.values(), { teams: [team], [members]: [] })
    await form.updates.write(
        `groups.${team}.people`,
        'add',
        {},
        { edit: { name: members } },
    )
    const [member] = form.values()[members] as string[]
    assert.equal(form.values()[`${members}.${member}.name`], 'New')
    form.set(`${members}.${member}.name`, 'Ada')
    const duplicate = () =>
        form.updates.write(
            'groups',
            'duplicate',
            { item: team },
            { edit: { name: 'teams', copy: team } },
        )
    await duplicate()
    await duplicate()
    const [, copy] = form.values().teams as string[]
    assert.deepEqual(form.values().teams, [team, copy])
    assert.deepEqual(form.values()[`teams.${copy}.members`], [member])
    assert.equal(form.values()[`teams.${copy}.members.${member}.name`], 'Ada')
    assert.equal(form.renders.length, 3)
    assert.equal(form.requests.length, 0)
    form.set(`teams.${copy}.members.${member}.name`, 'Grace')
    form.set(`teams.${copy}.members.${member}.name`, 'Ada')

    const removal = form.updates.write(
        'groups',
        'delete',
        { item: team },
        { edit: { name: 'teams', remove: team } },
    )
    const submit = form.updates.submit()
    await removal
    await tick()
    assert.deepEqual(form.requests[0].request, {
        method: 'submit',
        updated: ['teams'],
        old: { teams: [] },
        state: {
            teams: [copy],
            [`teams.${copy}.members`]: [member],
            [`teams.${copy}.members.${member}.name`]: 'Ada',
        },
    })
    form.requests[0].resolve({ result: null })
    await submit
})

test("`FormUpdates.write()` creates a new row's nested default items from their template", async () => {
    const list = (
        key: string,
        name: string,
        items: string[],
        schema?: (item: string) => SchemaComponent[],
    ): SchemaComponent => ({
        key,
        type: 'list',
        props: { name },
        schema: items.map((item) => ({
            key: `${key}.${item}`,
            type: 'row',
            props: { item },
            ...(schema ? { schema: schema(item) } : {}),
        })),
    })
    const teams = (items: string[]) =>
        list('groups', 'teams', items, (item) => [
            list(`groups.${item}.people`, `teams.${item}.members`, ['__fi__']),
        ])
    const plan: LocalItems = {
        limit: 4,
        fields: {
            references: { limit: 1, mode: 'existing' },
            teams: { limit: 5, mode: 'create' },
            'teams.__fi__.members': {
                limit: 3,
                mode: 'create',
                defaultItems: 2,
            },
        },
        schema: [teams(['__fi__'])],
        state: {
            'teams.__fi__.members': ['__fi__'],
            'teams.__fi__.members.__fi__.name': 'New',
        },
    }
    const initial = { references: ['first'], teams: [] }
    const form = harness(initial, [teams([])], plan)
    await form.updates.write('groups', 'add', {}, { edit: { name: 'teams' } })
    const [team] = form.values().teams as string[]
    const members = form.values()[`teams.${team}.members`] as string[]
    assert.equal(members.length, 2)
    assert.notEqual(members[0], members[1])
    assert.deepEqual(form.values(), {
        references: ['first'],
        teams: [team],
        [`teams.${team}.members`]: members,
        [`teams.${team}.members.${members[0]}.name`]: 'New',
        [`teams.${team}.members.${members[1]}.name`]: 'New',
    })
    assert.equal(form.requests.length, 0)

    for (const [limit, defaultItems] of [
        [3, 2],
        [10, 4],
        [10, 2 ** 32],
    ]) {
        const limited = structuredClone(plan)
        limited.limit = limit
        limited.fields['teams.__fi__.members'].defaultItems = defaultItems
        const blocked = harness(initial, [teams([])], limited)
        await blocked.updates.write(
            'groups',
            'add',
            {},
            { edit: { name: 'teams' } },
        )
        assert.deepEqual(blocked.values(), initial)
        assert.equal(blocked.requests.length, 0)
    }

    const nested = structuredClone(plan)
    nested.fields['teams.__fi__.members'].mode = 'copy'
    const remote = harness({ teams: [] }, [teams([])], nested)
    const addition = remote.updates.write(
        'groups',
        'add',
        {},
        { edit: { name: 'teams' } },
    )
    await tick()
    assert.deepEqual(remote.values(), { teams: [] })
    assert.equal(remote.requests[0].request.method, 'add')
    remote.requests[0].resolve({ result: null })
    await addition

    nested.fields['teams.__fi__.members'].defaultItems = 0
    const empty = harness({ teams: [] }, [teams([])], nested)
    await empty.updates.write('groups', 'add', {}, { edit: { name: 'teams' } })
    const [key] = empty.values().teams as string[]
    assert.deepEqual(empty.values(), {
        teams: [key],
        [`teams.${key}.members`]: [],
    })
    assert.equal(empty.requests.length, 0)
})

test('`FormUpdates.write()` refreshes a preview inside an unrelated row and skips undone edits to new fields', async () => {
    const list = { type: 'list', key: 'people', props: { name: 'people' } }
    const groups = (item: string, items: string[]) => ({
        type: 'list',
        key: 'groups',
        props: { name: 'groups' },
        schema: [
            {
                type: 'row',
                key: `groups.${item}`,
                props: { item },
                schema: [
                    {
                        type: 'preview',
                        key: `groups.${item}.preview`,
                        itemsFrom: 'people',
                        props: {},
                        schema: items.map((preview) => ({
                            type: 'display',
                            key: `groups.${item}.preview.${preview}`,
                            props: {},
                        })),
                    },
                ],
            },
        ],
    })
    // Custom props don't make a layout a collection or preview.
    const layout = (child: SchemaComponent) => ({
        type: 'layout',
        key: 'directory',
        props: { name: 'people', itemsFrom: 'people' },
        schema: [child],
    })
    const form = harness(
        { people: [], groups: ['one'] },
        [list, layout(groups('one', []))],
        {
            limit: 10,
            fields: {
                people: { limit: 5, mode: 'create' },
                groups: { limit: 5, mode: 'create' },
            },
            schema: [
                {
                    ...list,
                    schema: [
                        {
                            type: 'row',
                            key: 'people.__fi__',
                            props: { item: '__fi__' },
                        },
                    ],
                },
                layout(groups('__fi__', ['preview'])),
            ],
            state: {
                'people.__fi__.name': 'New',
                'people.__fi__.role': 'Member',
            },
        },
    )
    await form.updates.write('people', 'add', {}, { edit: { name: 'people' } })
    const [person] = form.values().people as string[]
    assert.equal(
        form.renders[0][1].schema?.[0].schema?.[0].schema?.[0].schema?.length,
        1,
    )
    const name = `people.${person}.name`
    const role = `people.${person}.role`
    form.set(name, 'Ada')
    form.set(role, 'Lead')
    form.set(role, 'Member')
    assert.deepEqual(await form.nextUpdated(), ['people', name])
    assert.deepEqual(form.requests[0].request.old, { people: [], [name]: null })
    form.set(name, 'New')
    assert.deepEqual(await form.nextUpdated(), [name])
    await form.updates.write(
        'people',
        'delete',
        { item: person },
        { edit: { name: 'people', remove: person } },
    )
    assert.deepEqual(form.renders.at(-1)![1], layout(groups('one', [])))
})

test('`FormUpdates.write()` moves and removes existing rows without defaults and queues a server add', async () => {
    const row = (item: string) => ({ type: 'row', props: { item } })
    const other = {
        type: 'custom',
        key: 'other',
        props: { name: 'members' },
        schema: [row('a'), row('b'), row('summary')],
    }
    const list = {
        key: 'team',
        type: 'list',
        props: { name: 'members' },
        schema: [row('a'), row('b')],
    }
    const form = harness({ members: ['a', 'b'] }, [list, other], {
        limit: 10,
        fields: { members: { limit: 5, mode: 'existing' } },
    })
    const items = ['b', 'a']
    await form.updates.write(
        'team',
        'reorder',
        { items },
        { edit: { name: 'members', order: items } },
    )
    assert.deepEqual(form.renders[0], [
        { ...list, schema: [row('b'), row('a')] },
        other,
    ])
    await form.updates.write(
        'team',
        'delete',
        { item: 'a' },
        { edit: { name: 'members', remove: 'a' } },
    )
    assert.deepEqual(form.renders[1], [{ ...list, schema: [row('b')] }, other])
    const add = form.updates.write(
        'team',
        'add',
        {},
        { edit: { name: 'members' } },
    )
    await tick()
    assert.deepEqual(form.requests[0].request, {
        component: 'team',
        method: 'add',
        arguments: {},
        state: { members: ['b'] },
        updated: ['members'],
        old: { members: ['a', 'b'] },
    })
    const queued = form.updates.write(
        'team',
        'delete',
        { item: 'b' },
        { edit: { name: 'members', remove: 'b' } },
    )
    form.requests[0].resolve({ result: null, state: { members: ['other'] } })
    await add
    await assert.rejects(queued, /list changed/)
    assert.deepEqual(form.values().members, ['other'])
})

test('`FormUpdates.write()` cancels queued item changes when a partial update replaces the record, including nested additions', async () => {
    const form = harness(
        { members: ['a'], 'members.a.id': 7, 'members.a.links': [] },
        [
            {
                key: 'team',
                type: 'record-list',
                props: { name: 'members', itemIdentity: 'id' },
                schema: [
                    {
                        type: 'row',
                        props: { item: 'a' },
                        schema: [
                            {
                                key: 'links',
                                type: 'list',
                                props: { name: 'members.a.links' },
                            },
                        ],
                    },
                ],
            },
        ],
    )
    form.set('filter', 'new')
    const update = form.updates.update()
    const cancelled = [
        form.updates.write('team', 'delete', { item: 'a' }),
        form.updates.write('team', 'reorder', { items: ['a'] }),
        form.updates.write('team', 'add', { after: 'a' }),
        form.updates.write('links', 'add', {}),
    ].map((write) => assert.rejects(write, /list changed/))
    await tick()
    form.requests[0].resolve({ result: null, state: { 'members.a.id': 8 } })
    await update
    await tick()
    assert.equal(form.requests.length, 1)
    await Promise.all(cancelled)
})

test('`FormUpdates.write()` cancels an owned write without merging its response or failing the surviving form', async () => {
    for (const phase of ['queued', 'in flight', 'response ready']) {
        const form = harness({ title: 'Draft' })
        const owner = new AbortController()
        const ahead =
            phase === 'queued' ? form.updates.write('other', 'save', {}) : null
        const write = form.updates.write(
            'editor',
            'surface',
            {},
            { signal: owner.signal },
        )
        const cancelled = assert.rejects(write, { name: 'AbortError' })
        await tick()

        if (phase === 'response ready') {
            form.requests[0].resolve({
                result: null,
                state: { title: 'Stale' },
                nodes: {},
            })
        }

        owner.abort()
        if (ahead) {
            form.requests[0].resolve({ result: null })
            await ahead
        }
        await cancelled

        assert.equal(form.requests.length, 1, phase)
        assert.deepEqual(form.values(), { title: 'Draft' }, phase)
        assert.deepEqual(form.renders, [], phase)
        assert.deepEqual(form.reports, ahead ? ['succeeded'] : [], phase)

        const next = form.updates.write('other', 'save', {})
        await tick()
        form.requests[1].resolve({ result: null, state: { title: 'Current' } })
        await next
        assert.equal(form.values().title, 'Current', phase)
    }
})

test('`FormUpdates.write()` checks availability before starting without dropping a completed write', async () => {
    const form = harness({ title: 'Original' })
    let available = true
    const run = () =>
        form.updates.write('editor', 'apply', {}, { canStart: () => available })
    const writing = run()
    await tick()
    const refused = assert.rejects(run(), /action changed/)
    available = false
    form.requests[0].resolve({ result: null, state: { title: 'Accepted' } })
    await writing
    await refused
    assert.equal(form.values().title, 'Accepted')
    assert.equal(form.requests.length, 1)
})

test('`FormUpdates.write()` ignores a response whose record owner changed before React disposed its control', async () => {
    const form = harness({ _record: 1, title: 'Original' })
    const write = form.updates.write(
        'editor',
        'apply',
        {},
        { isCurrent: (values) => values._record === 1 },
    )
    const cancelled = assert.rejects(write, { name: 'AbortError' })
    await tick()
    form.set('_record', 2)
    form.requests[0].resolve({
        result: null,
        state: { title: 'Stale' },
        nodes: {},
    })
    await cancelled
    assert.equal(form.values().title, 'Original')
    assert.deepEqual(form.renders, [])
    assert.deepEqual(form.reports, [])
})

test('`FormUpdates.write()` skips an action queued before a successful form reset', async () => {
    const form = harness({ title: 'Draft' })
    const submit = form.updates.submit()
    const write = form.updates.write('editor', 'apply', {})
    const cancelled = assert.rejects(write, { name: 'AbortError' })
    await tick()
    form.requests[0].resolve({
        result: null,
        submitted: { state: { title: 'Reloaded' }, schema: [] },
    })
    await submit
    await cancelled
    assert.equal(form.requests.length, 1)
    assert.equal(form.values().title, 'Reloaded')
})

test("`FormUpdates.write()` drops the values of a repeater's deleted items, so they aren't sent again", async () => {
    const form = harness({
        members: ['x', 'y'],
        'members.x.name': 'Ann',
        'members.y.name': 'Bo',
    })

    form.set('members.x.name', 'Anna')
    const write = form.updates.write('members', 'delete', { item: 'x' })
    await tick()
    form.requests[0].resolve({ result: null, state: { members: ['y'] } })
    await write

    assert.deepEqual(form.values(), { members: ['y'], 'members.y.name': 'Bo' })

    const submit = form.updates.submit()
    await tick()
    assert.deepEqual(form.requests[1].request.state, {
        members: ['y'],
        'members.y.name': 'Bo',
    })
    assert.deepEqual(form.requests[1].request.updated, [])
    form.requests[1].resolve({ result: null })
    await submit
})

test("`FormUpdates.write()` keeps the pending changes when the server refuses the component's method", async () => {
    for (const status of [403, 404]) {
        const form = harness({ title: 'a', members: ['x'] })
        const error = new MethodError(String(status), status)

        form.set('title', 'b')
        const write = form.updates.write('settings.members', 'delete', {
            item: 'gone',
        })
        await tick()
        form.requests[0].reject(error)
        await assert.rejects(write, error)

        assert.deepEqual(form.reports, [error], `status ${status}`)
        assert.deepEqual(form.values(), { title: 'b', members: ['x'] })
        assert.deepEqual(
            await form.nextUpdated(),
            ['title'],
            `status ${status}`,
        )
    }
})

test('`FormUpdates.write()` drops the pending changes when their hook fails with the method', async () => {
    const form = harness({ title: 'a', members: ['x'] })

    form.set('title', 'b')
    const write = form.updates.write('settings.members', 'add', {})
    await tick()
    form.requests[0].reject(new MethodError('Failed', 500))
    await assert.rejects(write)

    assert.deepEqual(await form.nextUpdated(), [])
})

test('`FormUpdates.write()` drops the pending changes when the server refuses them with a 422, so later writes run', async () => {
    const form = harness({ title: 'a', members: [] })

    form.set('title', 'b')
    const refused = form.updates.write('settings.members', 'add', {})
    await tick()
    form.requests[0].reject(
        new MethodError('Too many fields changed at once.', 422),
    )
    await assert.rejects(refused)

    const next = form.updates.write('settings.members', 'add', {})
    await tick()
    assert.deepEqual(form.requests[1].request.updated, [])
    form.requests[1].resolve({ result: null })
    await next
})

for (const status of [413, 422]) {
    test(`retrying a scalar batch rejected by a ${status} limit keeps its pending hooks and original values`, async () => {
        const form = harness({ first: 'one', second: 'two' })
        form.set('first', 'changed')
        form.set('second', 'changed')
        const submit = form.updates.submit()
        await tick()
        const error = new MethodError('Rejected', status, {
            errors:
                status === 422
                    ? { updated: ['Too many fields changed at once.'] }
                    : undefined,
        })
        form.requests[0].reject(error)
        await assert.rejects(submit, error)

        form.set('second', 'two')
        const retry = form.updates.submit()
        await tick()
        assert.deepEqual(form.requests[1].request.updated, ['first'])
        assert.deepEqual(form.requests[1].request.old, { first: 'one' })
        form.requests[1].resolve({ result: null, savedWithoutReload: true })
        await retry
    })

    test(`a local draft rejected with ${status} still sends its hooks after the user reduces the batch`, async () => {
        const list = {
            type: 'list',
            key: 'people',
            props: { name: 'people' },
            schema: [
                {
                    type: 'row',
                    key: 'people.__fi__',
                    props: { item: '__fi__' },
                },
            ],
        }
        const form = harness({ people: [] }, [{ ...list, schema: [] }], {
            limit: 100,
            fields: { people: { limit: 100, mode: 'create' } },
            schema: [list],
            state: { 'people.__fi__.name': '' },
        })
        for (let index = 0; index < 100; index++) {
            await form.updates.write(
                'people',
                'add',
                {},
                { edit: { name: 'people' } },
            )
            const item = (form.values().people as string[])[index]
            form.set(`people.${item}.name`, `Person ${index}`)
        }
        const submit = form.updates.submit()
        await tick()
        const { updated } = form.requests[0].request
        assert.equal(updated.length, 101)
        form.requests[0].reject(
            new MethodError('Too many fields changed at once.', status),
        )
        await assert.rejects(submit)
        const item = (form.values().people as string[])[99]
        await form.updates.write(
            'people',
            'delete',
            { item },
            { edit: { name: 'people', remove: item } },
        )
        assert.deepEqual(await form.nextUpdated(), [
            ...updated.slice(0, 99),
            'people',
        ])
    })
}

test('a live update queued behind a failed submit leaves the error and later edits for the next request', async () => {
    const form = harness({ title: 'a', notes: '' })
    const error = new Error('offline')

    form.set('title', 'b')
    const submit = form.updates.submit()
    const update = form.updates.update()
    await tick()
    form.set('notes', 'typing')
    form.requests[0].reject(error)
    await assert.rejects(submit, error)
    await tick()

    assert.equal(form.requests.length, 1)
    assert.equal(await update, null)
    assert.deepEqual(form.reports, [error])
    assert.deepEqual(await form.nextUpdated(), ['title', 'notes'])
})

test('a save without a reload blocks queued and subsequent writes without losing later edits', async () => {
    const form = harness({ title: 'Submitted' })
    const submit = form.updates.submit()
    await tick()
    form.set('title', 'Still typing')
    const writes = [
        form.updates.update(),
        form.updates.write('settings.members', 'add', {}),
        form.updates.submit(),
    ]
    const settled = Promise.allSettled(writes)
    form.requests[0].resolve({ result: null, savedWithoutReload: true })
    assert.equal((await submit).savedWithoutReload, true)
    await tick()
    assert.equal(form.requests.length, 1)
    assert.ok((await settled).every((write) => write.status === 'rejected'))
    await assert.rejects(form.updates.submit())
    assert.deepEqual(form.values(), { title: 'Still typing' })
    assert.deepEqual(form.renders, [])
})

test('an operation refusal leaves pending hooks and their original values for the next submit', async () => {
    const form = harness(
        { title: 'Before', rows: ['a'] },
        [],
        undefined,
        'first',
    )
    form.set('title', 'Draft')
    form.set('rows', [])
    const submit = form.updates.submit()
    await tick()
    const error = new MethodError('Deletion refused', 403, {
        operationRefused: true,
    })
    form.requests[0].reject(error)
    await assert.rejects(submit, error)
    assert.deepEqual(form.reports, [error])

    form.set('rows', ['a'])
    const retry = form.updates.submit()
    await tick()
    const { request } = form.requests[1]
    assert.equal(request.editBaseline, 'first')
    assert.deepEqual(request.updated, ['title'])
    assert.deepEqual(request.old, { title: 'Before' })
    form.requests[1].resolve({
        result: null,
        submitted: { state: request.state, schema: [], editBaseline: 'next' },
    })
    await retry
})

test('a CSRF token mismatch keeps a conflict-protected draft available to retry', async () => {
    for (const error of [
        new MethodError('Expired', 419),
        new MethodError('Expired', 403, { csrfTokenMismatch: true }),
    ]) {
        const form = harness({ title: 'Before' }, [], undefined, 'baseline')
        form.set('title', 'Draft')
        const submit = form.updates.submit()
        await tick()
        form.requests[0].reject(error)
        await assert.rejects(submit, error)

        assert.equal(form.review(), undefined)
        assert.deepEqual(form.values(), { title: 'Draft' })
        assert.deepEqual(form.reports, [error])
        assert.match(failureMessage(error), /expired\. Reload/)

        const retry = form.updates.submit()
        await tick()
        assert.equal(form.requests[1].request.editBaseline, 'baseline')
        form.requests[1].resolve({
            result: null,
            submitted: { state: { title: 'Draft' }, schema: [] },
        })
        await retry
    }
})

for (const denial of [401, 403, 404, 'unavailable']) {
    test(`a ${denial} save refusal removes the form and stops queued and later writes`, async () => {
        const form = harness({ title: 'Private' }, [], undefined, 'baseline')
        const submit = form.updates.submit()
        await tick()
        form.set('title', 'Typing')
        const queued = Promise.allSettled([
            form.updates.update(),
            form.updates.submit(),
            form.updates.write('settings.members', 'add', {}),
        ])
        if (typeof denial === 'number') {
            const error = new MethodError('Refused', denial)
            form.requests[0].reject(error)
            await assert.rejects(submit, error)
        } else {
            form.requests[0].resolve({
                result: null,
                conflict: { reason: 'unavailable', fields: [] },
            })
            await submit
        }
        assert.equal(form.review()?.reason, 'unavailable')
        assert.ok(
            (await queued).every((request) => request.status === 'rejected'),
        )
        await assert.rejects(form.updates.submit())
        assert.equal(form.requests.length, 1)
        assert.deepEqual(form.reports, [])
    })
}

test('every queued write uses the latest `editBaseline`, keeping it across ordinary hooks and validation until the server extends or replaces it', async () => {
    const form = harness({ title: 'Old' }, [], undefined, 'first')
    form.set('title', 'Live')
    const live = form.updates.update()
    const invalid = form.updates.submit()
    const write = form.updates.write('settings.title', 'submit', {})
    await tick()
    assert.equal(form.requests[0].request.editBaseline, 'first')
    form.requests[0].resolve({ result: null })
    await live
    await tick()
    assert.equal(form.requests[1].request.editBaseline, 'first')
    form.requests[1].resolve({ result: null, errors: { title: 'Invalid' } })
    await invalid
    await tick()
    assert.equal(form.requests[2].request.editBaseline, 'first')
    form.requests[2].resolve({ result: true, editBaseline: 'extended' })
    await write

    form.set('title', 'Next')
    const save = form.updates.submit()
    const again = form.updates.submit()
    await tick()
    assert.equal(form.requests[3].request.editBaseline, 'extended')
    assert.deepEqual(form.requests[3].request.old, { title: 'Live' })
    form.requests[3].resolve({
        result: null,
        editBaseline: 'ignored',
        submitted: {
            schema: [],
            state: { title: 'Next' },
            editBaseline: 'second',
        },
    })
    await save
    await tick()
    assert.equal(form.requests[4].request.editBaseline, 'second')
    form.requests[4].resolve({ result: null })
    await again
})

test('a live hook extends `editBaseline` for a newly revealed field without resetting an unrelated resolution', async () => {
    const form = harness(
        { title: 'Old', detailed: false },
        [],
        undefined,
        'opening',
    )
    form.set('title', 'Mine')
    const save = form.updates.submit()
    await tick()
    form.requests[0].resolve({
        result: null,
        conflict: { fields: [{ path: 'title', token: 'title-token' }] },
    })
    await save
    form.updates.choose('title', 'draft')
    form.set('detailed', true)
    const reveal = form.updates.update()
    const write = form.updates.write('settings.title', 'submit', {})
    await tick()
    assert.equal(form.requests[1].request.editBaseline, 'opening')
    assert.equal('resolutions' in form.requests[1].request, false)
    form.requests[1].resolve({
        result: null,
        editBaseline: 'extended',
        state: { notes: 'Original notes' },
        schema: [
            {
                type: 'custom-input',
                key: 'settings.notes',
                props: { name: 'notes' },
            },
        ],
    })
    await reveal
    await tick()
    assert.equal(form.requests[2].request.editBaseline, 'extended')
    assert.equal('resolutions' in form.requests[2].request, false)
    form.requests[2].resolve({ result: true })
    await write
    form.set('notes', 'My notes')
    const retry = form.updates.submit()
    await tick()
    const { request } = form.requests[3]
    assert.equal(request.editBaseline, 'extended')
    assert.equal(request.state.notes, 'My notes')
    assert.deepEqual(request.old, { notes: 'Original notes' })
    assert.deepEqual(request.resolutions, {
        title: { token: 'title-token', choice: 'draft' },
    })
    form.requests[3].resolve({
        result: null,
        submitted: { state: request.state, schema: [], editBaseline: 'next' },
    })
    await retry
})

test('conflicts retain later typing, and a queued submit does not reuse a choice after a hook changes the draft', async () => {
    const form = harness({ title: 'Old', brief: '' }, [], undefined, 'first')
    form.set('title', 'Mine')
    const submit = form.updates.submit()
    await tick()
    form.set('brief', 'Still typing')
    const conflict = {
        fields: [
            { path: 'title', token: 'a' },
            { path: 'brief', token: 'b' },
        ],
    }
    form.requests[0].resolve({ result: null, conflict })
    assert.deepEqual((await submit).conflict, conflict)
    assert.deepEqual(form.reports, [])
    assert.deepEqual(form.values(), { title: 'Mine', brief: 'Still typing' })
    assert.deepEqual(form.review()?.fields, [conflict.fields[0]])
    await assert.rejects(form.updates.submit(), /Review/)
    form.updates.choose('title', 'saved')
    assert.equal(form.values().title, 'Mine')
    const update = form.updates.update()
    const retry = form.updates.submit()
    await tick()
    assert.equal('resolutions' in form.requests[1].request, false)
    form.requests[1].resolve({ result: null, state: { title: 'New draft' } })
    await update
    await tick()
    const { request } = form.requests[2]
    assert.equal(request.editBaseline, 'first')
    assert.equal('resolutions' in request, false)
    assert.equal(request.state.title, 'New draft')
    form.requests[2].resolve({
        result: null,
        submitted: { state: request.state, schema: [], editBaseline: 'next' },
    })
    await retry
    assert.equal(form.review(), undefined)
})

for (const change of ['removes', 'replaces']) {
    test(`a delayed conflict keeps later typing when a hook ${change} its row`, async () => {
        const schema = [
            {
                type: 'record-list',
                props: { name: 'rows', itemIdentity: 'id' },
            },
        ]
        const initial = { rows: ['a'], 'rows.a.id': 1, 'rows.a.name': 'Before' }
        const form = harness(initial, schema, undefined, 'opening')
        const submit = form.updates.submit()
        await tick()
        form.set('rows.a.name', 'Later')
        const queued = assert.rejects(form.updates.update(), {
            name: 'AbortError',
        })
        form.requests[0].resolve({
            result: null,
            conflict: { fields: [{ path: 'rows.a.name', token: 'changed' }] },
            state:
                change === 'removes'
                    ? { rows: [] }
                    : { 'rows.a.id': 2, 'rows.a.name': 'Later' },
        })
        const [response] = await Promise.all([submit, queued])
        assert.deepEqual(response.conflict, { reason: 'structure', fields: [] })
        assert.deepEqual(form.values(), { ...initial, 'rows.a.name': 'Later' })
        assert.deepEqual(form.renders, [])
        assert.deepEqual(form.review(), response.conflict)
        await assert.rejects(form.updates.submit())
        assert.equal(form.requests.length, 1)
    })
}

test('a protected validation failure keeps typing in a row removed by a hook', async () => {
    const form = harness(
        { rows: ['a'], 'rows.a.name': 'Before' },
        [],
        undefined,
        'opening',
    )
    const submit = form.updates.submit()
    await tick()
    form.set('rows.a.name', 'Later')
    const errors = { rows: 'Add at least one row.' }
    form.requests[0].resolve({ result: null, errors, state: { rows: [] } })
    assert.deepEqual((await submit).errors, errors)
    assert.deepEqual(form.values(), { rows: ['a'], 'rows.a.name': 'Later' })
    assert.deepEqual(form.renders, [])
    assert.deepEqual(form.review(), { reason: 'structure', fields: [] })
    await assert.rejects(form.updates.submit())
    assert.equal(form.requests.length, 1)
})

function registerTestSelect(context: TestContext) {
    components.set(
        'test-select',
        Object.assign(() => null, {
            convertValue: (
                _previous: unknown,
                next: { multiple: boolean },
                value: FormValue,
            ) => {
                if (next.multiple && typeof value === 'string') return [value]
                return !next.multiple && Array.isArray(value)
                    ? (value[0] ?? null)
                    : value
            },
        }),
    )
    context.after(() => {
        components.delete('test-select')
    })
}

test('a refresh that would truncate a dirty selection keeps both the draft and its original comparison', async (context) => {
    registerTestSelect(context)
    const schema = (multiple: boolean) => [
        { type: 'test-select', props: { name: 'tags', multiple } },
    ]
    const form = harness({ tags: ['a'] }, schema(true), undefined, 'opening')
    form.set('tags', ['a', 'b'])
    const refresh = form.updates.refresh()
    await tick()
    form.requests[0].resolve({
        result: null,
        state: form.values(),
        schema: schema(false),
        editBaseline: 'unseen',
    })
    assert.equal(await refresh, false)
    assert.deepEqual(form.values(), { tags: ['a', 'b'] })
    const submit = form.updates.submit()
    await tick()
    assert.equal(form.requests[1].request.editBaseline, 'opening')
    form.requests[1].resolve({ result: null, errors: { tags: 'Required' } })
    await submit
})

test('a protected refill keeps the draft if `convertValue()` would drop a later selection', async (context) => {
    registerTestSelect(context)
    const schema = (multiple: boolean) => [
        { type: 'test-select', props: { name: 'tags', multiple } },
    ]
    const form = harness({ tags: ['a'] }, schema(true), undefined, 'opening')
    const submit = form.updates.submit()
    await tick()
    form.set('tags', ['a', 'b'])
    form.requests[0].resolve({
        result: null,
        submitted: {
            state: { tags: 'a' },
            schema: schema(false),
            editBaseline: 'next',
        },
    })
    await submit
    assert.deepEqual(form.values(), { tags: ['a', 'b'] })
    assert.deepEqual(form.renders, [])
    assert.equal(form.review()?.reason, 'structure')
    assert.equal(form.review()?.refilled, true)
    await assert.rejects(form.updates.submit())
})

async function reviewDependentSelection(context: TestContext) {
    registerTestSelect(context)
    const schema: SchemaComponent[] = [
        { type: 'custom-input', props: { name: 'mode' } },
        {
            type: 'test-select',
            props: { name: 'tags' },
            expressions: {
                multiple: { eq: [{ state: 'mode' }, { value: 'many' }] },
            },
        },
    ]
    const form = harness(
        { mode: 'initial', tags: 'old' },
        schema,
        undefined,
        'opening',
    )
    const save = form.updates.submit()
    await tick()
    form.set('mode', 'many')
    form.set('tags', ['a', 'b'])
    form.requests[0].resolve({
        result: null,
        submitted: {
            schema,
            state: { mode: 'one', tags: 'a' },
            editBaseline: 'next',
        },
    })
    await save
    assert.deepEqual(
        form.review()?.fields.map(({ path }) => path),
        ['mode', 'tags'],
    )
    return form
}

async function submitDependentSelection(form: ReturnType<typeof harness>) {
    const retry = form.updates.submit()
    await tick()
    const { request } = form.requests[1]
    assert.equal('resolutions' in request, false)
    assert.equal(request.editBaseline, 'next')
    assert.deepEqual(form.values(), request.state)
    assert.deepEqual(
        form.review()?.fields.find((field) => field.path === 'tags')?.draft,
        ['a', 'b'],
    )
    form.requests[1].resolve({
        result: null,
        submitted: {
            schema: form.renders[0],
            state: request.state,
            editBaseline: 'last',
        },
    })
    await retry
    assert.equal(form.review(), undefined)
    return request
}

for (const first of ['tags', 'mode']) {
    test(`local saved choices submit together when choosing \`${first}\` first`, async (context) => {
        const form = await reviewDependentSelection(context)
        form.updates.choose(first, 'saved')
        assert.deepEqual(form.values(), { mode: 'many', tags: ['a', 'b'] })
        form.updates.choose(first === 'mode' ? 'tags' : 'mode', 'saved')
        const request = await submitDependentSelection(form)
        assert.deepEqual(request.state, { mode: 'one', tags: 'a' })
        assert.deepEqual(request.updated, [])
        assert.deepEqual(request.old, {})
    })

    test(`incompatible local choices keep both selections when choosing \`${first}\` first`, async (context) => {
        const form = await reviewDependentSelection(context)
        if (first === 'tags') form.updates.choose('tags', 'draft')
        form.updates.choose('mode', 'saved')
        if (first === 'mode') form.updates.choose('tags', 'draft')
        await assert.rejects(form.updates.submit(), /choices/)
        assert.equal(form.requests.length, 1)
        assert.deepEqual(form.values(), { mode: 'many', tags: ['a', 'b'] })
        const tags = form
            .review()
            ?.fields.find((field) => field.path === 'tags')
        assert.deepEqual(tags?.draft, ['a', 'b'])
        assert.equal(tags?.choice, undefined)

        form.updates.choose('tags', 'saved')
        const request = await submitDependentSelection(form)
        assert.deepEqual(request.state, { mode: 'one', tags: 'a' })
    })
}

test('a local saved choice can use a lossless conversion in the draft representation', async (context) => {
    const form = await reviewDependentSelection(context)
    form.updates.choose('mode', 'draft')
    form.updates.choose('tags', 'saved')
    const request = await submitDependentSelection(form)
    assert.deepEqual(request.state, { mode: 'many', tags: ['a'] })
    assert.deepEqual(request.old, { mode: 'one', tags: 'a' })
})

test('compatible local choices submit both selections as edits without `resolutions`', async (context) => {
    const form = await reviewDependentSelection(context)
    form.updates.choose('tags', 'draft')
    form.updates.choose('mode', 'draft')
    const request = await submitDependentSelection(form)
    assert.deepEqual(request.state, { mode: 'many', tags: ['a', 'b'] })
    assert.deepEqual(request.old, { mode: 'one', tags: 'a' })
})

test('a protected refill can complete if later typing matches the saved value for the same record only', async () => {
    for (const record of [1, 2]) {
        const schema = [
            {
                type: 'record-list',
                key: 'tasks',
                props: { name: 'tasks', itemIdentity: 'id' },
            },
        ]
        const form = harness(
            { tasks: ['a'], 'tasks.a.id': 1, 'tasks.a.name': 'Old' },
            schema,
            undefined,
            'first',
        )
        const submit = form.updates.submit()
        await tick()
        form.set('tasks.a.name', 'Later')
        form.requests[0].resolve({
            result: null,
            submitted: {
                schema,
                state: {
                    tasks: ['a'],
                    'tasks.a.id': record,
                    'tasks.a.name': 'Later',
                },
                editBaseline: 'next',
            },
        })
        await submit
        assert.equal(form.values()['tasks.a.id'], 1)
        if (record === 1) assert.equal(form.review(), undefined)
        else assert.equal(form.review()?.reason, 'structure')
    }
})

test('a protected refill cannot silently attach later typing to a different saved value', async () => {
    const form = harness({ title: 'Old', notes: 'Old' }, [], undefined, 'first')
    const save = form.updates.submit()
    const queued = assert.rejects(form.updates.submit(), /Review/)
    await tick()
    form.set('title', 'Mine')
    form.set('notes', 'New notes')
    form.requests[0].resolve({
        result: null,
        submitted: {
            schema: [],
            state: { title: 'Theirs', notes: 'Old' },
            editBaseline: 'next',
        },
    })
    await save
    await queued
    assert.deepEqual(form.values(), { title: 'Mine', notes: 'New notes' })
    assert.equal(form.review()?.refilled, true)
    assert.deepEqual(
        form.review()?.fields.map(({ path }) => path),
        ['title'],
    )
    form.updates.choose('title', 'saved')
    assert.equal(form.values().title, 'Theirs')
    form.updates.choose('title', 'draft')
    form.set('title', 'More typing')
    await assert.rejects(form.updates.submit(), /Review/)
    form.updates.choose('title', 'draft')
    const retry = form.updates.submit()
    await tick()
    const { request } = form.requests[1]
    assert.equal(request.editBaseline, 'next')
    assert.equal('resolutions' in request, false)
    assert.equal(request.state.title, 'More typing')
    assert.equal(request.old.title, 'Theirs')
    form.requests[1].resolve({
        result: null,
        submitted: { schema: [], state: request.state, editBaseline: 'last' },
    })
    await retry
    assert.equal(form.review(), undefined)
})

test('a partial render replacing a record discards its local saved choice even if the text matches', async () => {
    const schema: SchemaComponent[] = [
        {
            type: 'record-list',
            key: 'notes',
            props: { name: 'notes', itemIdentity: '_record' },
        },
        { type: 'text', key: 'summary', props: { content: 'Summary' } },
    ]
    const initial = {
        notes: ['a'],
        'notes.a._record': 7,
        'notes.a.body': 'Before',
    }
    for (const body of ['Later', 'Other']) {
        const form = harness(initial, schema, undefined, 'first')
        const submit = form.updates.submit()
        await tick()
        form.set('notes.a.body', 'Later')
        form.requests[0].resolve({
            result: null,
            submitted: {
                schema,
                state: { ...initial, 'notes.a.body': 'Saved on 7' },
                editBaseline: 'next',
            },
        })
        await submit
        assert.equal(form.review()?.fields[0]?.saved, 'Saved on 7')
        const update = form.updates.update()
        await tick()
        form.requests[1].resolve({
            result: null,
            state: { 'notes.a._record': 8, 'notes.a.body': body },
            nodes: { summary: schema[1] },
        })
        await update
        form.updates.choose('notes.a.body', 'saved')
        assert.equal(form.values()['notes.a.body'], body)
        assert.deepEqual(form.review()?.fields, [])
    }
})

test('a protected refill cannot move later typing between rows with reused browser keys', async () => {
    const schema = [
        {
            type: 'custom-list',
            props: { name: 'rows' },
            schema: ['0', '1'].map((item) => ({
                type: 'custom-item',
                props: { item },
            })),
        },
    ]
    const initial = {
        title: 'Before',
        rows: ['0', '1'],
        'rows.0.name': 'Alice',
        'rows.0.note': '',
        'rows.1.name': 'Bob',
        'rows.1.note': '',
    }
    for (const reordered of [false, true]) {
        const form = harness(initial, schema, undefined, 'first')
        const submit = form.updates.submit()
        await tick()
        form.set('rows.0.note', 'For Alice')
        const state = reordered
            ? { ...initial, 'rows.0.name': 'Bob', 'rows.1.name': 'Alice' }
            : { ...initial, title: 'Changed' }
        form.requests[0].resolve({
            result: null,
            submitted: { schema, state, editBaseline: 'next' },
        })
        await submit
        assert.equal(form.values()['rows.0.name'], 'Alice')
        assert.equal(form.values()['rows.0.note'], 'For Alice')
        assert.equal(form.review()?.refilled, true)
        if (reordered) {
            assert.equal(form.review()?.reason, 'structure')
            await assert.rejects(form.updates.submit())
        } else {
            assert.equal(form.review()?.reason, undefined)
            assert.equal(form.values().title, 'Changed')
        }
    }
})

test('only a unique record selector can carry late typing across a changed list', async () => {
    const schema = [
        {
            type: 'custom-list',
            props: { name: 'rows', itemIdentity: 'id' },
            schema: ['a', 'b'].map((item) => ({
                type: 'custom-item',
                props: { item },
            })),
        },
    ]
    for (const identity of [null, 1, 2]) {
        const initial = {
            rows: ['a', 'b'],
            'rows.a.id': identity,
            'rows.b.id': 2,
            'rows.a.note': '',
            'rows.b.name': 'Before',
        }
        for (const result of ['conflict', 'errors', 'submitted']) {
            const form = harness(initial, schema, undefined, 'first')
            const submit = form.updates.submit()
            await tick()
            form.set('rows.a.note', 'Late typing')
            const state = { 'rows.b.name': 'Changed' }
            form.requests[0].resolve({
                result: null,
                ...(result === 'submitted'
                    ? {
                          submitted: {
                              state: { ...initial, ...state },
                              schema,
                              editBaseline: 'next',
                          },
                      }
                    : result === 'conflict'
                      ? { state, conflict: { fields: [] } }
                      : { state, errors: { title: 'Required' } }),
            })
            await submit
            assert.equal(form.values()['rows.a.note'], 'Late typing')
            assert.equal(
                form.values()['rows.b.name'],
                identity === 1 ? 'Changed' : 'Before',
            )
            assert.equal(
                form.review()?.reason,
                identity === 1 ? undefined : 'structure',
            )
        }
    }
})

test('a protected refill keeps edits to a removed item for manual comparison without sending them to a different row', async () => {
    const form = harness(
        { tasks: ['a'], 'tasks.a.name': 'Before' },
        [],
        undefined,
        'first',
    )
    const submit = form.updates.submit()
    await tick()
    form.set('tasks.a.name', 'Later')
    form.requests[0].resolve({
        result: null,
        submitted: {
            schema: [],
            state: { tasks: ['b'], 'tasks.b.name': 'Different' },
            editBaseline: 'next',
        },
    })
    await submit
    assert.equal(form.review()?.reason, 'structure')
    assert.equal(form.values()['tasks.a.name'], 'Later')
    await assert.rejects(form.updates.submit())
    assert.equal(form.requests.length, 1)
})

test('a missing or inconclusive submit response blocks subsequent writes without reporting failure', async () => {
    for (const reply of [
        0,
        408,
        500,
        502,
        { result: null },
        { result: null, submitted: {} },
        { result: null, outcome: 'partial_success' },
    ]) {
        const form = harness({ title: 'Draft' })
        const submit = form.updates.submit()
        await tick()
        if (typeof reply === 'number')
            form.requests[0].reject(new MethodError('Private error', reply))
        else form.requests[0].resolve(reply as MethodResponse)
        const response = await submit
        assert.equal(response.outcome, 'unknown')
        assert.doesNotMatch(response.message!, /try again|Private error/i)
        await assert.rejects(form.updates.submit())
        assert.equal(form.requests.length, 1)
        assert.deepEqual(form.reports, [])
    }
})

test('an incomplete editor refresh cannot replace its owner before the editor reports the unknown outcome', async () => {
    const form = harness({ title: 'Draft' })
    const apply = form.updates.write('settings.place', 'applySurface', {})
    await tick()
    form.requests[0].resolve({
        result: { result: null, submitted: { state: {} } },
        state: { title: 'Changed' },
    })
    await assert.rejects(apply, { status: 0 })
    assert.deepEqual(form.values(), { title: 'Draft' })
    assert.deepEqual(form.renders, [])
})

test('only a dispatched submit has an unknown outcome when the form disappears', async () => {
    const form = harness({ title: 'Draft' })
    const sent = form.updates.submit()
    const queued = form.updates.submit()
    await tick()
    form.requests[0].reject(new MethodError('Connection lost', 0))
    form.updates.destroy()
    assert.equal((await sent).outcome, 'unknown')
    await assert.rejects(queued, { name: 'AbortError' })
    assert.equal(form.requests.length, 1)
})

test('a component method called `submit` cannot stop the enclosing form queue', async () => {
    const form = harness({ title: 'Draft' })
    const write = form.updates.write('settings.child', 'submit', {})
    await tick()
    form.requests[0].reject(new MethodError('Connection lost', 0))
    await assert.rejects(write)

    const submit = form.updates.submit()
    await tick()
    form.requests[1].resolve({
        result: null,
        submitted: { state: form.values(), schema: [] },
    })
    assert.ok((await submit).submitted)
})

test('`FormUpdates` without `editBaseline` keeps showing a refusal when the next update has nothing left to send', async () => {
    for (const status of [401, 403, 404, 419, 422]) {
        const form = harness({ title: 'a' })
        const error = new MethodError(String(status), status)

        form.set('title', 'b')
        const submit = form.updates.submit()
        // A live field's update, queued while the submit runs.
        const update = form.updates.update()
        await tick()
        form.requests[0].reject(error)
        await assert.rejects(submit, error)

        assert.equal(await update, null)
        assert.deepEqual(form.reports, [error], `status ${status}`)

        // A request that succeeds clears it.
        form.set('title', 'c')
        assert.deepEqual(await form.nextUpdated(), ['title'])
        assert.deepEqual(form.reports, [error, 'succeeded'], `status ${status}`)
    }
})

test('`FormUpdates.submit()` drops the values the reload no longer holds, so they no longer count as sent', async () => {
    const form = harness({ mode: 'show', code: 'typed' })

    form.set('mode', 'hide')
    const submit = form.updates.submit()
    await tick()
    form.requests[0].resolve({
        result: null,
        submitted: { state: { mode: 'hide' }, schema: [] },
    })
    await submit

    assert.deepEqual(form.values(), { mode: 'hide' })
    assert.deepEqual(await form.nextUpdated(), [])
})

test('`FormUpdates.submit()` takes the reloaded values under a repeater keyed again, over typing while it saved', async () => {
    const form = harness({
        members: ['1', '2'],
        'members.1.name': 'B',
        'members.2.name': 'C',
        title: 'a',
    })

    const submit = form.updates.submit()
    await tick()
    form.set('members.1.name', 'B typed')
    form.set('title', 'typed')
    form.requests[0].resolve({
        result: null,
        submitted: {
            state: {
                members: ['0', '1'],
                'members.0.name': 'B',
                'members.1.name': 'C',
                title: 'a',
            },
            schema: [],
        },
    })
    await submit

    assert.deepEqual(form.values(), {
        members: ['0', '1'],
        'members.0.name': 'B',
        'members.1.name': 'C',
        title: 'typed',
    })
    assert.deepEqual(await form.nextUpdated(), ['title'])
})

for (const partial of ['unrelated', 'child']) {
    test(`\`FormUpdates\` uses current identity metadata when only the ${partial} node rerenders`, async () => {
        const schema: SchemaComponent[] = [
            {
                type: 'record-list',
                key: 'notes',
                props: { name: 'notes', itemIdentity: '_record' },
                schema: [
                    {
                        type: 'record-list',
                        key: 'links',
                        props: {
                            name: 'notes.1.links',
                            itemIdentity: 'identity',
                        },
                        schema: [
                            {
                                type: 'custom-input',
                                key: 'url',
                                props: { name: 'notes.1.links.0.url' },
                            },
                        ],
                    },
                ],
            },
            { type: 'text', key: 'summary', props: { content: 'Summary' } },
        ]
        const initial = {
            notes: ['0', '1'],
            'notes.0._record': 7,
            'notes.0.body': 'Original',
            'notes.0.obsolete': 'Old field',
            'notes.1._record': 8,
            'notes.1.body': 'Unchanged',
            'notes.1.links': ['0'],
            'notes.1.links.0.identity': 21,
            'notes.1.links.0.url': 'Original link',
        }
        const form = harness(initial, schema)
        form.set('notes.1.body', 'Before request')
        const update = form.updates.update()
        await tick()
        form.set('notes.0.body', 'Stale edit')
        form.set('notes.0.obsolete', 'Stale field')
        form.set('notes.1.body', 'Kept edit')
        form.set('notes.1.links.0.url', 'Stale nested edit')
        const state = {
            'notes.0._record': 13,
            'notes.0.body': 'Replacement',
            'notes.1.links.0.identity': 23,
            'notes.1.links.0.url': 'Nested replacement',
        }
        form.requests[0].resolve({
            result: null,
            state,
            nodes:
                partial === 'unrelated'
                    ? {
                          summary: {
                              type: 'text',
                              key: 'summary',
                              props: { content: 'Updated' },
                          },
                      }
                    : {
                          url: {
                              type: 'custom-input',
                              key: 'url',
                              props: { name: 'notes.1.links.0.url' },
                          },
                      },
        })
        await update
        const expected: Record<string, FormValue> = {
            ...initial,
            ...state,
            'notes.1.body': 'Kept edit',
        }
        delete expected['notes.0.obsolete']
        assert.deepEqual(form.values(), expected)
        assert.deepEqual(await form.nextUpdated(), ['notes.1.body'])
    })
}

test('`FormUpdates` uses changed and newly rendered identity metadata before later partial responses', async () => {
    const form = harness(
        {
            notes: ['0'],
            'notes.0.previousIdentity': 1,
            'notes.0._record': 7,
            'notes.0.body': 'Original',
            'notes.0.links': ['0'],
            'notes.0.links.0.identity': 21,
            'notes.0.links.0.url': 'Original link',
        },
        [
            {
                type: 'record-list',
                key: 'notes',
                props: { name: 'notes', itemIdentity: 'previousIdentity' },
            },
        ],
    )

    const first = form.updates.write('notes', 'refresh', {})
    const second = form.updates.write('notes', 'refresh', {})
    await tick()
    form.set('notes.0.body', 'Kept edit')
    form.set('notes.0.links.0.url', 'Stale nested edit')
    form.requests[0].resolve({
        result: null,
        state: {
            'notes.0.previousIdentity': 2,
            'notes.0.body': 'Server body',
            'notes.0.links.0.identity': 23,
            'notes.0.links.0.url': 'Nested replacement',
        },
        nodes: {
            notes: {
                type: 'record-list',
                key: 'notes',
                props: { name: 'notes', itemIdentity: '_record' },
                schema: [
                    {
                        type: 'record-list',
                        key: 'links',
                        props: {
                            name: 'notes.0.links',
                            itemIdentity: 'identity',
                        },
                    },
                ],
            },
        },
    })
    await first
    await tick()
    assert.equal(form.values()['notes.0.body'], 'Kept edit')
    assert.equal(form.values()['notes.0.links.0.url'], 'Nested replacement')
    assert.deepEqual(form.requests[1].request.updated, ['notes.0.body'])

    form.set('notes.0.body', 'Stale edit')
    form.set('notes.0.links.0.url', 'Another stale nested edit')
    form.requests[1].resolve({
        result: null,
        state: {
            'notes.0._record': 13,
            'notes.0.body': 'Replacement',
            'notes.0.links': ['0'],
            'notes.0.links.0.identity': 24,
            'notes.0.links.0.url': 'Replacement link',
        },
        nodes: {},
    })
    await second
    assert.equal(form.values()['notes.0.body'], 'Replacement')
    assert.equal(form.values()['notes.0.links.0.url'], 'Replacement link')
    assert.deepEqual(await form.nextUpdated(), [])
})

for (const method of ['write', 'submit', 'refresh']) {
    test(`\`FormUpdates\` checks record identities when ${method} defers a loaded schema again`, async () => {
        const initial = {
            members: ['ada', 'grace'],
            'members.ada.id': 7,
            'members.ada.name': 'Ada',
            'members.grace.id': 8,
            'members.grace.name': 'Grace',
        }
        const owner = { type: 'group', key: 'details', props: {} }
        const form = harness(
            initial,
            [
                {
                    ...owner,
                    schema: [
                        {
                            type: 'record-list',
                            props: { name: 'members', itemIdentity: 'id' },
                        },
                    ],
                },
            ],
            undefined,
            method === 'refresh' ? 'opening' : undefined,
        )
        const request =
            method === 'write'
                ? form.updates.write('details', 'refresh', {})
                : method === 'submit'
                  ? form.updates.submit()
                  : form.updates.refresh()
        await tick()
        form.set('members.ada.name', 'Stale edit')
        form.set('members.grace.name', 'Kept edit')
        const state = { ...initial, 'members.ada.id': 99 }
        const schema: SchemaComponent[] = [
            {
                ...owner,
                lazyLoaded: {
                    target: 'schema',
                    fields: [
                        'members',
                        'members.ada.name',
                        'members.grace.name',
                    ],
                },
            },
        ]
        form.requests[0].resolve(
            method === 'submit'
                ? { result: null, submitted: { state, schema } }
                : { result: null, state, schema, editBaseline: 'next' },
        )
        if (method === 'refresh') {
            await tick()
            assert.equal(form.requests.length, 2)
            assert.equal(form.requests[1].request.editBaseline, 'opening')
            form.requests[1].resolve({ result: null })
            assert.equal(await request, false)
            assert.equal(form.values()['members.ada.id'], 7)
            assert.equal(form.values()['members.ada.name'], 'Stale edit')
            return
        }
        await request
        assert.deepEqual(form.values(), {
            ...state,
            'members.grace.name': 'Kept edit',
        })
        assert.deepEqual(await form.nextUpdated(), ['members.grace.name'])
    })
}

for (const reload of [false, true]) {
    test(`\`FormUpdates\` replaces changed record identities during ${reload ? 'reloads' : 'ordinary responses'} and preserves edits to unchanged identities`, async () => {
        const initial = {
            notes: ['0', '1'],
            'notes.0._record': 7,
            'notes.0.body': 'Original',
            'notes.0.obsolete': 'Removed with the record',
            'notes.0.links': ['0'],
            'notes.0.links.0.url': 'Original link',
            'notes.1._record': 8,
            'notes.1.body': 'Unchanged record',
            'notes.1.links': ['0', '1'],
            'notes.1.links.0.identity': 21,
            'notes.1.links.0.url': 'Nested original',
            'notes.1.links.1.identity': 22,
            'notes.1.links.1.url': 'Nested unchanged',
            title: 'Original title',
        }
        const form = harness(initial)
        const request = reload
            ? form.updates.submit()
            : form.updates.write('notes', 'refresh', {})
        await tick()

        for (const name of [
            'notes.0.body',
            'notes.0.obsolete',
            'notes.0.links.0.url',
            'notes.1.body',
            'notes.1.links.0.url',
            'notes.1.links.1.url',
            'title',
        ]) {
            form.set(name, 'Concurrent edit')
        }

        const state: Record<string, FormValue> = {
            ...initial,
            'notes.0._record': 13,
            // Replacements include unchanged values, since a delta would lose them.
            'notes.0.body': 'Original',
            'notes.0.links.0.url': 'Replacement link',
            'notes.1.links.0.identity': 23,
            'notes.1.links.0.url': 'Nested replacement',
        }
        delete state['notes.0.obsolete']
        // Custom collection types use the same field contract as built-ins.
        const schema: SchemaComponent[] = [
            {
                type: 'record-list',
                props: { name: 'notes', itemIdentity: '_record' },
                schema: [
                    {
                        type: 'record-item',
                        props: { item: '1' },
                        schema: [
                            {
                                type: 'record-list',
                                props: {
                                    name: 'notes.1.links',
                                    itemIdentity: 'identity',
                                },
                            },
                        ],
                    },
                ],
            },
        ]
        form.requests[0].resolve(
            reload
                ? { result: null, submitted: { state, schema } }
                : { result: null, state, nodes: { notes: schema[0] } },
        )
        await request

        assert.deepEqual(form.values(), {
            ...state,
            'notes.1.body': 'Concurrent edit',
            'notes.1.links.1.url': 'Concurrent edit',
            title: 'Concurrent edit',
        })
        assert.deepEqual(await form.nextUpdated(), [
            'notes.1.body',
            'notes.1.links.1.url',
            'title',
        ])
    })
}

test("`FormUpdates.write()` drops a deleted outer item's nested values, and typing into it while the delete ran", async () => {
    const form = harness({
        members: ['a', 'b'],
        'members.a.name': 'Ann',
        'members.a.links': ['x'],
        'members.a.links.x.url': 'https://a.test',
        'members.b.name': 'Bo',
        'members.b.links': [],
    })

    form.set('members.a.links.x.url', 'https://typed.test')
    const write = form.updates.write('settings.members', 'delete', {
        item: 'a',
    })
    await tick()
    form.set('members.a.name', 'Annie')
    form.requests[0].resolve({ result: null, state: { members: ['b'] } })
    await write

    assert.deepEqual(form.values(), {
        members: ['b'],
        'members.b.name': 'Bo',
        'members.b.links': [],
    })
    assert.deepEqual(await form.nextUpdated(), [])
})

test('`FormUpdates` sends nothing for a field the user set during a request to the value its hook returned', async () => {
    const form = harness({ title: 'a', slug: 'a' })

    form.set('title', 'b')
    const update = form.updates.update()
    await tick()
    form.set('slug', 'b')
    form.requests[0].resolve({ result: null, state: { slug: 'b' } })
    await update

    assert.deepEqual(await form.nextUpdated(), [])
})

test('`FormUpdates` sends the value the server last saw as `old` across round trips, including one a hook set back', async () => {
    const form = harness({ title: 'a' })

    form.set('title', 'b')
    let update = form.updates.update()
    await tick()
    form.requests[0].resolve({ result: null, state: { title: 'a' } })
    await update
    assert.equal(form.values().title, 'a')

    for (const [index, [value, old]] of [
        ['b', 'a'],
        ['c', 'b'],
        ['d', 'c'],
    ].entries()) {
        form.set('title', value)
        update = form.updates.update()
        await tick()
        assert.deepEqual(form.requests[index + 1].request.old, { title: old })
        form.requests[index + 1].resolve({ result: null })
        await update
    }
})

test("`FormUpdates` keeps `0`, `false`, `''`, empty lists and objects apart from `null` as changes", async () => {
    const form = harness({ n: null, b: null, s: null, list: {}, object: [] })

    form.set('n', 0)
    form.set('b', false)
    form.set('s', '')
    form.set('list', [])
    form.set('object', {})
    assert.deepEqual(await form.nextUpdated(), [
        'n',
        'b',
        's',
        'list',
        'object',
    ])

    form.set('n', '0')
    const update = form.updates.update()
    await tick()
    assert.deepEqual(form.requests[1].request.old, { n: 0 })
    form.requests[1].resolve({ result: null })
    await update
})

test('`FormUpdates.update()` queued behind a write sends what the user typed while the write ran', async () => {
    const form = harness({ members: ['x'], 'members.x.name': 'A' })

    const write = form.updates.write('settings.members', 'add', {})
    await tick()
    form.set('members.x.name', 'AB')
    const update = form.updates.update()
    form.requests[0].resolve({
        result: null,
        state: { members: ['x', 'y'], 'members.y.name': '' },
    })
    await write
    await tick()

    assert.deepEqual(form.requests[1].request.updated, ['members.x.name'])
    assert.deepEqual(form.requests[1].request.old, { 'members.x.name': 'A' })
    assert.deepEqual(form.requests[1].request.state, {
        members: ['x', 'y'],
        'members.x.name': 'AB',
        'members.y.name': '',
    })
    form.requests[1].resolve({ result: null })
    await update
})
