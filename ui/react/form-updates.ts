import type {
    FormValue,
    MethodResponse,
    SchemaComponent,
} from '../core/contract'

/** The form's own methods, which send the user's changes. */
export type FormMethod = 'afterStateUpdated' | 'submit'

/** What a form sends with one of its writing methods. */
export interface WriteRequest {
    /**
     * The absolute key of the component inside the form whose writing method
     * this is, such as a repeater's `add`, or none for the form's own.
     */
    component?: string
    method: FormMethod | string
    /** The writing method's arguments, for a component's. */
    arguments?: Record<string, unknown>
    state: Record<string, FormValue>
    /** The changed fields' state paths, in the order of their last change. */
    updated: string[]
    /** The value of each changed field when the server last saw it. */
    old: Record<string, FormValue>
}

/** A writing method to run: the form's own, or a component's. */
type Call = Pick<WriteRequest, 'component' | 'method' | 'arguments'>

export interface FormUpdatesOptions {
    /** The form's values now, by state path. */
    values: () => Record<string, FormValue>
    /** Sets the form's values at once. */
    setValues: (values: Record<string, FormValue>) => void
    /** Posts a request and resolves to the server's response. */
    send: (
        request: WriteRequest,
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
 * Sends a form's changes to the server through its writing methods:
 * `afterStateUpdated`, which runs the changed fields' hooks and renders the
 * form again, `submit`, which also validates and saves, and the writing
 * methods of the components inside it, such as a repeater's `add`, which run
 * after the pending changes' hooks in the same request.
 *
 * - The fields changed since the last request wait, in the order of their
 *   last change, until a live field or the submit sends them. A change the
 *   user undid before it was sent is dropped.
 * - Requests run one at a time, so each change is sent once, a submit runs
 *   after the updates before it, and renders apply in order. An update with
 *   nothing left to send doesn't run.
 * - From each response, the form takes the values the server changed, or
 *   reloaded after a submit, that the user hasn't changed since the request
 *   was sent, and its render.
 * - A failed request keeps its changes, which the next one sends again,
 *   unless the server refused them.
 */
export class FormUpdates {
    // Each changed field, with a count that tells a later change from the one
    // a request sent.
    private readonly pending = new Map<string, number>()
    private changes = 0
    private queue: Promise<unknown> = Promise.resolve()
    private readonly destroyed = new AbortController()
    private readonly options: FormUpdatesOptions
    // The values the server last saw, which a change's old value comes from.
    private known: Record<string, FormValue>

    constructor(options: FormUpdatesOptions, known: Record<string, FormValue>) {
        this.options = options
        this.known = known
    }

    /** Adds the field at the state path `name` to the changes to send. */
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
     * to the response, or to `null` when there was nothing to send.
     */
    update(): Promise<MethodResponse<unknown> | null> {
        return this.enqueue({ method: 'afterStateUpdated' })
    }

    /**
     * Submits the form with the changes waiting when the request's turn
     * comes, and resolves to the response, which holds `errors` or `submitted`.
     */
    submit(): Promise<MethodResponse<unknown>> {
        return this.enqueue({ method: 'submit' }) as Promise<
            MethodResponse<unknown>
        >
    }

    /**
     * Runs the writing method `method` of the component at the absolute key
     * `component` with the changes waiting when the request's turn comes, and
     * resolves to the response.
     */
    write(
        component: string,
        method: string,
        methodArguments: Record<string, unknown>,
    ): Promise<MethodResponse<unknown>> {
        return this.enqueue({
            component,
            method,
            arguments: methodArguments,
        }) as Promise<MethodResponse<unknown>>
    }

    /** Stops the request in flight and those waiting, when the form unmounts. */
    destroy(): void {
        this.destroyed.abort()
    }

    private enqueue(call: Call): Promise<MethodResponse<unknown> | null> {
        const task = this.queue.then(() => this.send(call))
        this.queue = task.catch(() => {})

        return task
    }

    private async send({
        component,
        method,
        arguments: methodArguments,
    }: Call): Promise<MethodResponse<unknown> | null> {
        this.destroyed.signal.throwIfAborted()

        const sent = this.options.values()

        for (const name of [...this.pending.keys()]) {
            if (sameValue(sent[name], this.known[name])) {
                this.pending.delete(name)
            }
        }

        const updated = [...this.pending]

        if (
            !component &&
            method === 'afterStateUpdated' &&
            updated.length === 0
        ) {
            this.options.failed(null)

            return null
        }

        const names = updated.map(([name]) => name)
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
                    ...(component
                        ? { component, arguments: methodArguments }
                        : {}),
                    method,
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
            // they wait for the next request. A component's method may be
            // refused for its own reasons, such as a disabled component, one
            // that's gone or a stale item, so its changes wait then too.
            if (refused(error) && !(component && refusedMethod(error))) {
                this.confirm(updated)
            }

            throw error
        } finally {
            clearTimeout(timeout)
            this.destroyed.signal.removeEventListener('abort', abort)
        }

        this.options.failed(null)
        this.confirm(updated)

        // A submit's response holds every value as it loads again; an
        // update's, only those its hooks changed.
        const changes = response.submitted?.state ?? response.state ?? {}
        this.known = { ...sent, ...changes }

        if (response.submitted || response.state) {
            this.options.setValues(
                mergeReturnedState(this.options.values(), sent, changes),
            )
        }

        const schema = response.submitted?.schema ?? response.schema

        if (schema || response.nodes) {
            this.options.render({ schema, nodes: response.nodes })
        }

        return response
    }

    /** Drops the changes a request sent, unless the field changed again. */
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
 * Whether the server refused a component's method for the method's own
 * reasons, rather than for the changes sent with it: the component is
 * disabled (403), gone (404), or the arguments are invalid (422).
 */
function refusedMethod(error: unknown): boolean {
    const status = (error as { status?: unknown } | null)?.status

    return status === 403 || status === 404 || status === 422
}

/**
 * The form's values after a response: the server's value for each field the
 * user left alone while the request ran, and the user's own value for each
 * field they edited meanwhile, which `sent` no longer matches.
 */
export function mergeReturnedState(
    current: Record<string, FormValue>,
    sent: Record<string, FormValue>,
    returned: Record<string, FormValue>,
): Record<string, FormValue> {
    const merged = { ...current }

    for (const [name, value] of Object.entries(returned)) {
        if (sameValue(current[name], sent[name])) {
            merged[name] = value
        }
    }

    return merged
}

export function sameValue(
    left: FormValue | undefined,
    right: FormValue | undefined,
): boolean {
    if (Array.isArray(left) || Array.isArray(right)) {
        return (
            Array.isArray(left) &&
            Array.isArray(right) &&
            left.length === right.length &&
            left.every((item, index) => sameValue(item, right[index]))
        )
    }

    if (isObject(left) && isObject(right)) {
        const keys = Object.keys(left)

        return (
            keys.length === Object.keys(right).length &&
            keys.every(
                (key) =>
                    Object.hasOwn(right, key) &&
                    sameValue(left[key], right[key]),
            )
        )
    }

    return left === right
}

function isObject(
    value: FormValue | undefined,
): value is { [key: string]: FormValue } {
    return typeof value === 'object' && value !== null && !Array.isArray(value)
}
