import type {
    FormValue,
    MethodResponse,
    SchemaComponent,
} from '../core/contract'

/** The changes a form sends with its `afterStateUpdated` method. */
export interface UpdateRequest {
    /** The field whose method sends them: the last one changed. */
    field: string
    state: Record<string, FormValue>
    /** The changed fields, in the order of their last change. */
    updated: string[]
    /** The value of each changed field when the server last saw it. */
    old: Record<string, FormValue>
}

export interface FormUpdatesOptions {
    /** The form's values now. */
    values: () => Record<string, FormValue>
    /** Sets the form's values at once. */
    setValues: (values: Record<string, FormValue>) => void
    /** Posts the changes and resolves to the server's response. */
    send: (
        request: UpdateRequest,
        signal: AbortSignal,
    ) => Promise<MethodResponse<unknown>>
    /** Shows the form the server rendered again, as a `schema` or `nodes`. */
    render: (rendered: {
        schema?: SchemaComponent[]
        nodes?: Record<string, SchemaComponent>
    }) => void
    /** Reports a failed request, or `null` once one succeeds. */
    failed: (error: unknown) => void
}

/**
 * Sends a form's changes to the server, which runs their fields'
 * `afterStateUpdated` hooks and renders the form again.
 *
 * - The fields changed since the last request wait, in the order of their
 *   last change, until a live field or a submit sends them. A change the user
 *   undid before it was sent is dropped, as Livewire's diff drops it.
 * - Requests run one at a time, so each change is sent once and renders apply
 *   in order. A request with nothing left to send doesn't run, so a live
 *   field whose change an earlier request sent makes none.
 * - From each response, the form takes the values the server changed that
 *   the user hasn't changed since the request was sent, and its render, unless
 *   a newer render or a save applied since.
 * - A failed request keeps its changes, which the next one sends again.
 */
export class FormUpdates {
    // Each changed field, with a count that tells a later change from the one
    // a request sent.
    private readonly pending = new Map<string, number>()
    private changes = 0
    private queue: Promise<unknown> = Promise.resolve()
    // The last request started, and the last whose render applied.
    private started = 0
    private rendered = 0
    // The last request started when the form last submitted, and when a save
    // last applied.
    private submitted = 0
    private savedAt = 0
    private readonly destroyed = new AbortController()
    private readonly options: FormUpdatesOptions
    // The values the server last saw, which a change's old value comes from.
    private known: Record<string, FormValue>

    constructor(options: FormUpdatesOptions, known: Record<string, FormValue>) {
        this.options = options
        this.known = known
    }

    /** Adds the field `name` to the changes the next request sends. */
    changed(name: string): void {
        this.pending.delete(name)
        this.pending.set(name, ++this.changes)
    }

    /** Whether any changes wait to be sent. */
    get hasPending(): boolean {
        return this.pending.size > 0
    }

    /**
     * Sends the changes waiting when the request's turn comes, and resolves
     * to the form's values with the server's changes, or rejects when it
     * fails.
     */
    update(): Promise<Record<string, FormValue>> {
        const task = this.queue.then(() => this.send())
        this.queue = task.catch(() => {})

        return task
    }

    /**
     * Sends the waiting changes, again while the user changes fields
     * meanwhile, up to 3 times, and resolves to the form's values with the
     * server's changes, for a submit.
     */
    async flush(): Promise<Record<string, FormValue>> {
        let values = this.options.values()

        for (let attempt = 0; attempt < 3 && this.hasPending; attempt++) {
            values = await this.update()
        }

        return values
    }

    /** Marks the form submitting the values it has now. */
    submitting(): void {
        this.submitted = this.started
    }

    /**
     * Records `state`, which the server saved, as the values it last saw, and
     * drops the renders of requests started before the submit. Returns
     * whether the form shows the save's render, which it doesn't when a
     * request started since the submit sent newer values: that request's
     * render, applied or still to come, is newer.
     */
    saved(state: Record<string, FormValue>): boolean {
        const newer = this.started > this.submitted

        this.rendered = Math.max(this.rendered, this.submitted)
        this.savedAt = this.started

        if (!this.hasPending) {
            this.options.failed(null)
        }

        if (!newer) {
            this.known = { ...state }
        }

        return !newer
    }

    /** Stops the request in flight and those waiting, when the form unmounts. */
    destroy(): void {
        this.destroyed.abort()
    }

    private async send(): Promise<Record<string, FormValue>> {
        this.destroyed.signal.throwIfAborted()

        const sent = this.options.values()

        for (const name of [...this.pending.keys()]) {
            if (sameValue(sent[name], this.known[name])) {
                this.pending.delete(name)
            }
        }

        const updated = [...this.pending]

        if (updated.length === 0) {
            this.options.failed(null)

            return sent
        }

        const names = updated.map(([name]) => name)
        const request = ++this.started
        // Only unmounting or a request that hangs ends it, since the server
        // runs the hooks once it's sent. `AbortSignal.any()` is newer than the
        // browsers the build targets, so the signals are combined by hand.
        const controller = new AbortController()
        const abort = () => controller.abort()
        const timeout = setTimeout(abort, 30_000)
        this.destroyed.signal.addEventListener('abort', abort, { once: true })

        let response: MethodResponse<unknown>

        try {
            response = await this.options.send(
                {
                    field: names.at(-1)!,
                    state: sent,
                    updated: names,
                    old: Object.fromEntries(
                        names.map((name) => [name, this.known[name] ?? null]),
                    ),
                },
                controller.signal,
            )
        } catch (error) {
            if (!this.destroyed.signal.aborted) {
                this.options.failed(error)
            }

            // A refusal or a failed hook would fail the same way again, so
            // drop the changes it was sent, so they don't block the submit.
            // Without an answer, or when the server is busy or unreachable,
            // they wait for the next request.
            if (refused(error)) {
                this.confirm(updated)
            }

            throw error
        } finally {
            clearTimeout(timeout)
            this.destroyed.signal.removeEventListener('abort', abort)
        }

        this.options.failed(null)

        this.confirm(updated)

        // A save that applied since the request started, of values submitted
        // after it started, holds newer values than it sent, except for those
        // its hooks changed.
        const changes = response.state ?? {}
        this.known =
            request <= this.submitted && request <= this.savedAt
                ? { ...this.known, ...changes }
                : { ...sent, ...changes }

        const values = mergeSavedState(this.options.values(), sent, changes)

        if (response.state) {
            this.options.setValues(values)
        }

        if (request > this.rendered && (response.schema || response.nodes)) {
            this.rendered = request
            this.options.render(response)
        }

        return values
    }

    // Drops the changes a request sent, unless the field changed again.
    private confirm(updated: [string, number][]): void {
        for (const [name, change] of updated) {
            if (this.pending.get(name) === change) {
                this.pending.delete(name)
            }
        }
    }
}

/**
 * Whether the server answered `error` by refusing the request or failing to
 * run it, rather than being busy or unreachable: a 4xx other than a timeout
 * or rate limit, or a 500.
 */
export function refused(error: unknown): boolean {
    const status = (error as { status?: unknown } | null)?.status

    return (
        typeof status === 'number' &&
        ((status >= 400 && status < 500 && status !== 408 && status !== 429) ||
            status === 500)
    )
}

/**
 * The form's values after a save: the server's value for each field the user
 * left alone while the save ran, and the user's own value for each field they
 * edited meanwhile, which `submitted` no longer matches.
 */
export function mergeSavedState(
    current: Record<string, FormValue>,
    submitted: Record<string, FormValue>,
    saved: Record<string, FormValue>,
): Record<string, FormValue> {
    const merged = { ...current }

    for (const [name, value] of Object.entries(saved)) {
        if (sameValue(current[name], submitted[name])) {
            merged[name] = value
        }
    }

    return merged
}

export function sameValue(
    left: FormValue | undefined,
    right: FormValue | undefined,
): boolean {
    if (Array.isArray(left) && Array.isArray(right)) {
        return (
            left.length === right.length &&
            left.every((item, index) => item === right[index])
        )
    }

    return left === right
}
