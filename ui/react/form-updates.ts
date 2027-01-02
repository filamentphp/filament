import type {
    FormValue,
    LocalItems,
    MethodResponse,
    SchemaComponent,
} from '../core/contract'
import { sameValue } from '../core/expression'
import { ownValue } from '../core/object'
import { translate, type Translate } from '../core/translations'
import type { FormTransport } from './form'
import { editItems, isCollection, type ItemEdit } from './local-items'
import {
    isMethodResponse,
    MethodError,
    unconfirmed,
    unknownOutcome,
} from './method-error'
import { replaceNodes } from './replace-nodes'
import { fieldNames, reconcileValues, shownValues } from './schema-values'

type Conflict = NonNullable<MethodResponse['conflict']>
type Choice = 'draft' | 'saved'

export interface EditReview {
    reason?: Conflict['reason']
    component?: string
    fields: (Omit<Conflict['fields'][number], 'token'> & {
        token?: string
        choice?: Choice
    })[]
    again?: boolean
    /** A successful refill crossed a newer edit. No server conflict tokens exist yet. */
    refilled?: boolean
}

export function needsReview(review?: EditReview): boolean {
    return (
        !!review &&
        (!!review.reason || review.fields.some((field) => !field.choice))
    )
}

/** What a form sends with one of its writing methods. */
export interface WriteRequest {
    /**
     * The absolute key of the component inside the form whose writing method
     * this is, such as a repeater's `add`, or none for the form's own:
     * `afterStateUpdated` or `submit`.
     */
    component?: string
    table?: { component: string; key: string }
    method: string
    /** The writing method's arguments, for a component's. */
    arguments?: Record<string, unknown>
    state: Record<string, FormValue>
    /** Absolute owner keys of editable child schemas already loaded by this form. */
    loadedSchemas?: string[]
    /**
     * The state paths of the fields whose value the server hasn't seen, in
     * the order of their last change.
     */
    updated: string[]
    /** The value of each changed field when the server last saw it. */
    old: Record<string, FormValue>
    editBaseline?: string
    resolutions?: Record<string, { token: string; choice: Choice }>
}

/** A writing method to run: the form's own, or a component's. */
type Call = Pick<
    WriteRequest,
    'component' | 'method' | 'arguments' | 'table'
> & {
    repeat?: NonNullable<MethodResponse['submitted']> & {
        retain: string[]
        useFreshDefaults?: boolean
        surfaces?: MethodResponse['surfaces']
        schemaLayout?: MethodResponse['schemaLayout']
        gridPlacement?: MethodResponse['gridPlacement']
    }
}

export function hasValidationErrors(response: MethodResponse) {
    return Boolean(
        response.formErrors?.length ||
        (response.errors && Object.keys(response.errors).length),
    )
}

export function resetFormValues(
    initial: Record<string, FormValue>,
    sent: Record<string, FormValue>,
    retain: string[],
    preserve?: Record<string, unknown>,
    paths?: Set<string>,
) {
    const kept = new Map<string, FormValue>()
    for (const path of paths ?? Object.keys(initial)) {
        if (preserve && Object.hasOwn(preserve, path))
            kept.set(path, preserve[path] as FormValue)
        else if (
            Object.hasOwn(sent, path) &&
            retain.some(
                (root) =>
                    path === root || (paths && path.startsWith(`${root}.`)),
            )
        )
            kept.set(path, sent[path])
    }
    return { ...initial, ...Object.fromEntries(kept) }
}

function resetSubmission(
    opening: NonNullable<Call['repeat']>,
    sent: Record<string, FormValue>,
    current: SchemaComponent[],
    submitted: SchemaComponent[],
    preserve?: Record<string, unknown>,
) {
    const { state, schema, retain } = opening
    if (!retain.length && !preserve) return opening
    if (!schema.length)
        return {
            ...opening,
            state: resetFormValues(state, sent, retain, preserve),
        }

    const visible = new Set<string>()
    const loaded = new Map<string, SchemaComponent[]>()
    const rows = new Map<string, Map<string, SchemaComponent>>()
    const typed = new Set<string>()

    function collectTypes(node: Exclude<SchemaComponent, { hidden: true }>) {
        if (
            'itemIdentity' in node.props &&
            node.props.itemIdentity === 'type' &&
            typeof node.props.name === 'string'
        )
            typed.add(node.props.name)
        for (const path of node.lazyLoaded?.typedCollections ?? [])
            typed.add(path)
    }

    function collect(node: SchemaComponent, source: boolean) {
        if (node.hidden) return
        collectTypes(node)
        if (source && node.key && node.schema) loaded.set(node.key, node.schema)
        const name = 'name' in node.props && node.props.name
        if (source && typeof name === 'string') visible.add(name)
        if (source)
            for (const path of node.lazyLoaded?.fields ?? []) visible.add(path)
        for (const child of node.schema ?? []) {
            if (
                typeof name === 'string' &&
                'item' in child.props &&
                typeof child.props.item === 'string'
            ) {
                const items =
                    rows.get(name) ?? new Map<string, SchemaComponent>()
                if (items.has(child.props.item)) continue
                items.set(child.props.item, child)
                rows.set(name, items)
                collect(child, true)
            } else {
                collect(child, source)
            }
        }
    }
    current.forEach((node) => collect(node, true))
    submitted.forEach((node) => collect(node, false))

    const kept = resetFormValues({}, sent, retain, preserve, visible)
    const paths = new Set<string>()
    const collections: string[] = []
    // Keep the opening controls, but use the rows that belong to the retained keys.
    function restore(
        node: SchemaComponent,
        allowed?: Set<string>,
    ): SchemaComponent {
        if (node.hidden) return node
        collectTypes(node)
        // Check the loaded fields against the reset values without replacing the placeholder.
        if (
            node.key &&
            (node.lazyLoaded?.target === 'schema' || node.lazyLoaded?.fields)
        ) {
            const fields = new Set(node.lazyLoaded.fields)
            for (const field of fields) {
                if (
                    (!allowed || allowed.has(field)) &&
                    [...typed].some(
                        (name) =>
                            field === name || field.startsWith(`${name}.`),
                    )
                )
                    paths.add(field)
            }
            // The placeholder's own children, such as an entry's slots, aren't deferred.
            const own = node.schema ?? []
            const eager = (child: SchemaComponent) =>
                own.some((candidate) =>
                    child.key
                        ? candidate.key === child.key
                        : candidate.type === 'slot' &&
                          child.type === 'slot' &&
                          candidate.props.slot === child.props.slot,
                )
            loaded.get(node.key)?.forEach((child) => {
                if (!eager(child)) restore(child, fields)
            })
            return own.length
                ? {
                      ...node,
                      schema: own.map((child) => restore(child, allowed)),
                  }
                : node
        }
        let children = node.schema
        if ('name' in node.props && typeof node.props.name === 'string') {
            const name = node.props.name
            const order = ownValue(kept, name)
            const available = rows.get(name)
            if (
                Array.isArray(order) &&
                (typed.size > 0 || order !== ownValue(state, name)) &&
                (available || children?.some((child) => 'item' in child.props))
            ) {
                if (!order.every((item) => typeof item === 'string'))
                    return node
                const items = order.map((item) => available?.get(item))
                if (!items.every((item) => item !== undefined)) return node
                // The placeholder predates new rows. Only extend it with fields
                // belonging to retained keys in this loaded collection.
                if (allowed?.has(name)) {
                    const rendered = new Set(children)
                    if (!items.every((item) => rendered.has(item))) return node
                    for (const [index, item] of items.entries()) {
                        const prefix = `${name}.${order[index]}.`
                        for (const path of fieldNames([item])) {
                            if (path.startsWith(prefix)) allowed.add(path)
                        }
                    }
                }
                const slots =
                    children?.filter((child) => !('item' in child.props)) ?? []
                children = [...slots, ...items]
                collections.push(name)
            }
            if (!allowed || allowed.has(name)) paths.add(name)
        }
        return children
            ? {
                  ...node,
                  schema: children.map((child) => restore(child, allowed)),
              }
            : node
    }
    const restored = schema.map((node) => restore(node))
    const defaults = { ...state }
    // A block type belongs to its retained key, including in unloaded schemas.
    // Record selectors never carry over to a new record.
    for (const name of typed) {
        const order = ownValue(kept, name)
        if (!paths.has(name) || !Array.isArray(order)) continue
        if (!collections.includes(name)) collections.push(name)
        for (const key of order) {
            if (typeof key !== 'string') continue
            const prefix = `${name}.${key}.`
            const type = `${prefix}type`
            if (!Object.hasOwn(sent, type)) continue
            if (Object.hasOwn(state, type) && state[type] !== sent[type]) {
                for (const path of Object.keys(defaults)) {
                    if (path.startsWith(prefix)) delete defaults[path]
                }
            }
            kept[type] = sent[type]
            paths.add(type)
        }
    }
    const draft = withoutRemovedItems(
        { ...defaults, ...shownValues(kept, paths) },
        state,
        collections,
    )
    if (typed.size) {
        // Only reuse a server-filtered picker when its entire draft matches.
        if (sameValue(draft, state)) return opening
        if (sameValue(draft, sent))
            return { ...opening, state: draft, schema: current }
        return { ...opening, state: draft, render: true }
    }
    return { ...opening, state: draft, schema: restored }
}

export function isSubmitResponse(response: MethodResponse | null) {
    if (!isMethodResponse(response)) return false
    if (
        Array.isArray(response.conflict?.fields) ||
        response.savedWithoutReload ||
        response.outcome ||
        hasValidationErrors(response)
    )
        return true

    const { state, schema } = response.submitted ?? {}
    return (
        state !== null &&
        typeof state === 'object' &&
        !Array.isArray(state) &&
        Array.isArray(schema)
    )
}

export function blocksResubmission(response: MethodResponse) {
    return (
        response.outcome === 'accepted' ||
        response.outcome === 'partialSuccess' ||
        response.outcome === 'unknown'
    )
}

export function outcomeMessage(
    { outcome, message }: MethodResponse,
    t: Translate = translate,
) {
    switch (outcome) {
        case 'halt':
            return message?.trim() || null
        case 'failure':
            return message?.trim() || t('filament-actions::feedback.failure')
        case 'partialSuccess':
            return (
                message?.trim() ||
                t('filament-actions::feedback.partial_success')
            )
        case 'unknown':
            return message?.trim() || unknownOutcome(t).message
        default:
            return null
    }
}

export interface FormUpdatesOptions {
    t?: Translate
    panel?: string
    /** The form's values now, by state path. */
    values: () => Record<string, FormValue>
    /** The current schema, including identity metadata omitted by partial renders. */
    schema?: () => SchemaComponent[]
    localItems?: LocalItems
    editBaseline?: string
    onReview?: (review?: EditReview) => void
    baseline?: () => Record<string, FormValue>
    onSaved?: (baseline: Record<string, FormValue>) => void
    hasChildDraft?: () => boolean
    onStale?: (request: { only?: string[]; scope?: string }) => void
    onRefreshed?: (
        sent: Record<string, FormValue>,
        returned: Record<string, FormValue>,
        only?: string[],
    ) => void
    /** Sets values against the returned schema at once, before queued requests read them. */
    setValues: (
        values: Record<string, FormValue>,
        schema: SchemaComponent[],
        response?: MethodResponse,
        removedItem?: string,
    ) => void
    /** Posts a request and resolves to the server's response. */
    send: (
        request: WriteRequest,
        signal: AbortSignal,
        repeat?: boolean,
        transport?: FormTransport,
    ) => Promise<MethodResponse<unknown>>
    /** Reports a failed request. */
    failed: (error: unknown) => void
    /** Clears an earlier failure when its advice no longer applies. */
    clearFailure: () => void
    /** Locks the mounted surface and its ancestors while queued or running. */
    beginWrite?: () => () => void
    hasSurfaces?: () => boolean
}

/** How long an update may take before it fails, so a live field can retry. */
const updateTimeout = 30_000

export class FormResponseError extends Error {}

/** A refresh echoes the draft too. Only changed values came from storage. */
export function advanceBaseline(
    baseline: Record<string, FormValue>,
    sent: Record<string, FormValue>,
    returned: Record<string, FormValue>,
) {
    return Object.fromEntries([
        ...Object.entries(baseline).filter(
            ([name]) =>
                !Object.hasOwn(sent, name) || Object.hasOwn(returned, name),
        ),
        ...Object.entries(returned).filter(
            ([name, value]) => !sameValue(ownValue(sent, name), value),
        ),
    ])
}

export type MethodGuard = (values: Record<string, FormValue>) => boolean

export interface WriteOptions {
    table?: WriteRequest['table']
    edit?: ItemEdit
    transport?: FormTransport
    signal?: AbortSignal
    /** The initiating control disappeared after dispatch, including during the accepted render. */
    onDetached?: (response: MethodResponse) => void
    canStart?: () => boolean
    isCurrent?: MethodGuard
    /** Appending depends on the owning list, not its current items. */
    appendTo?: string
}

/** Run requests in order without letting one failure block later edits. */
export class RequestQueue {
    private tail: Promise<unknown> = Promise.resolve()

    run<T>(request: () => T | Promise<T>, release?: () => void): Promise<T> {
        const task = this.tail.then(request).finally(release)
        this.tail = task.catch(() => {})
        return task
    }
}

/**
 * Sends a form's changes to the server through its writing methods:
 * `afterStateUpdated`, which runs the changed fields' hooks and renders the
 * form again, `submit`, which also validates and saves, and the writing
 * methods of the components inside it, such as a repeater's `add`, which run
 * after the changes' hooks in the same request.
 *
 * - Each request sends the changed fields whose value differs from the one
 *   the server last saw, in the order of their last change, so a change the
 *   user undid isn't sent. An update with nothing to send doesn't run.
 * - Requests run one at a time, so a submit runs after the updates before
 *   it, and renders apply in order. Only updates time out.
 * - From each response, the form takes the values the server changed, or
 *   reloaded after a submit, that the user hasn't changed since the request
 *   was sent, and its render. When a list such as a repeater's loses items,
 *   the values under them go too. A submit's reload drops the values it
 *   doesn't hold, and under a list whose items it changed, such as a
 *   repeater keyed again, takes its values over the user's edits. Protected
 *   edits instead stop for manual comparison if this would lose later typing.
 * - The edit baseline belongs to the refill, not to the last hook request.
 *   A conflict keeps the draft and requires choices for that comparison.
 * - A request that the server refused drops its changes, which would fail
 *   the same way again, and its failure shows until a request succeeds.
 *   One that got no answer keeps them for the next.
 */
export class FormUpdates {
    // Each changed field's state path, in the order of its last change.
    private changes: string[] = []
    private readonly suggestions = new Set<string>()
    private readonly generated = new Map<string, FormValue>()
    private batch = 0
    private readonly queue = new RequestQueue()
    private resetVersion = 0
    private readonly destroyed = new AbortController()
    private readonly options: FormUpdatesOptions
    private readonly t: Translate
    private editBaseline?: string
    private review?: EditReview
    // The values the server last saw, which tell what changed since.
    private serverValues: Record<string, FormValue>
    // Undo compares against the new row, but its fields have no server old value yet.
    private readonly initialValues = new Map<string, FormValue>()
    // Set while applying a response or local edit, before the next write can run.
    private applying?: {
        sent: Record<string, FormValue>
        current: Record<string, FormValue>
        component?: string
        refreshing?: boolean
        result: unknown
    }
    // Whether the last request failed with a refusal, which dropped its
    // changes, and hasn't been followed by a success.
    private showsRefusal = false

    constructor(
        options: FormUpdatesOptions,
        serverValues: Record<string, FormValue>,
    ) {
        this.options = options
        this.t = options.t ?? translate
        this.serverValues = serverValues
        this.editBaseline = options.editBaseline
    }

    get hasReview() {
        return this.review !== undefined
    }

    private setReview(review?: EditReview) {
        this.review = review
        this.options.onReview?.(review)
    }

    /** A resolution selects this comparison only, not a future version of the same field. */
    choose(path: string, choice: Choice) {
        const review = this.review
        if (!review || this.destroyed.signal.aborted) return
        const field = review.fields.find((field) => field.path === path)
        if (!field || (review.refilled && field[choice] === undefined)) return

        const next = {
            ...review,
            fields: review.fields.map((other) =>
                other === field ? { ...field, choice } : other,
            ),
        }
        this.setReview(next)
        if (next.refilled) this.applyLocalChoices(next, path)
    }

    private applyLocalChoices(review: EditReview, preview?: string) {
        const current = this.options.values()
        const selected = review.fields.flatMap((field) => {
            if (preview !== undefined && field.path !== preview) return []
            const value = field.choice && field[field.choice]
            if (
                value === undefined ||
                sameValue(ownValue(current, field.path), value)
            )
                return []
            return [[field.path, value] as const]
        })
        if (!selected.length) return
        const next = { ...current, ...Object.fromEntries(selected) }

        // Preview independent choices immediately. A conversion may depend on
        // another choice, so settle those together when the submit runs.
        const schema = this.options.schema?.() ?? []
        const { values, changed } = reconcileValues(
            schema,
            current,
            schema,
            next,
            this.options.panel,
        )
        if (preview !== undefined && changed.size) return

        for (const name of changed) {
            const intended = ownValue(next, name)
            if (sameValue(ownValue(values, name), intended)) continue
            const field = review.fields.find((field) => field.path === name)
            if (
                !field &&
                sameValue(ownValue(this.serverValues, name), intended)
            )
                continue

            // Only accept a new representation if converting it back in its
            // original context recovers the whole selection.
            const source =
                field?.choice === 'saved' ? this.serverValues : current
            const restored = reconcileValues(
                schema,
                values,
                schema,
                { ...source, [name]: values[name] },
                this.options.panel,
            )
            if (sameValue(ownValue(restored.values, name), intended)) continue

            this.setReview({
                ...review,
                fields: review.fields.map((other) =>
                    !field || field === other
                        ? { ...other, choice: undefined }
                        : other,
                ),
            })
            const failure = new FormResponseError(
                this.t('filament-forms::form.errors.incompatible_choices'),
            )
            this.options.failed(failure)
            throw failure
        }

        this.options.setValues(values, schema)
        for (const [name] of selected) changed.add(name)
        for (const name of changed) {
            if (!sameValue(ownValue(current, name), ownValue(values, name)))
                this.trackChange(name)
        }
    }

    private invalidateChoices(
        previous: Record<string, FormValue> | string,
        previousSchema?: SchemaComponent[],
    ) {
        const review = this.review
        if (!review?.fields.length) return
        const current = this.options.values()
        const replaced =
            typeof previous === 'string'
                ? []
                : replacedItems(
                      previous,
                      current,
                      this.options.schema?.() ?? [],
                      previousSchema,
                  )
        let invalidated = false
        const fields = review.fields.flatMap((field) => {
            const { path } = field
            if (replaced.some((prefix) => path.startsWith(prefix))) {
                invalidated = true
                return []
            }
            const draft = ownValue(current, path)
            const changed =
                typeof previous === 'string'
                    ? path === previous || path.startsWith(`${previous}.`)
                    : !sameValue(ownValue(previous, path), draft)
            if (!changed) return [field]
            invalidated = true
            if (!review.refilled || draft === undefined) return []
            return [{ ...field, choice: undefined, draft }]
        })
        if (invalidated) this.setReview({ ...review, fields })
    }

    /** Adds `name` to the changes to send and returns their batch for a delayed update. */
    changed(name: string, suggested = false): number {
        this.generated.delete(name)
        if (suggested) this.suggestions.add(name)
        else this.suggestions.delete(name)
        this.trackChange(name)
        this.invalidateChoices(name)

        return this.batch
    }

    private trackChange(name: string) {
        this.changes = [...this.changes.filter((other) => other !== name), name]
    }

    private pendingChanges(values: Record<string, FormValue>) {
        return this.changes.filter(
            (name) =>
                !sameValue(
                    ownValue(values, name),
                    this.initialValues.has(name)
                        ? this.initialValues.get(name)
                        : ownValue(this.serverValues, name),
                ),
        )
    }

    /** The field just before the response being applied, for layout effects. */
    applyingChange(name: string) {
        if (!this.applying) return

        const { sent, current, component, result } = this.applying
        const previous = ownValue(current, name)

        return {
            component,
            result,
            previous,
            // A read must never commit an option correction or flush pending hooks.
            edited:
                this.applying.refreshing ||
                !sameValue(previous, ownValue(sent, name)),
        }
    }

    /**
     * Sends the changes when the request's turn comes, and resolves to the
     * response, or to `null` when there was nothing to send. It fails after
     * 30 seconds without a response.
     */
    update(batch = this.batch): Promise<MethodResponse<unknown> | null> {
        return this.enqueue({ method: 'afterStateUpdated' }, { batch })
    }

    /** Read in order with writes, without draining the pending hook batch. */
    refresh(
        only?: string[],
        scope?: string,
        signal?: AbortSignal,
    ): Promise<boolean> {
        const lifetime = this.destroyed.signal
        return this.queue
            .run(async () => {
                if (lifetime.aborted || signal?.aborted || !this.editBaseline)
                    return false
                // A proof and its values are indivisible. If typing crossed a changed
                // field, ask again rather than acknowledging a value nobody saw.
                for (let attempt = 0; attempt < 2; attempt++) {
                    const sent = this.options.values()
                    const response = await this.options.send(
                        {
                            method: 'filament:refreshForm',
                            arguments: { only, scope },
                            editBaseline: this.editBaseline,
                            state: sent,
                            updated: this.pendingChanges(sent),
                            old: {},
                        },
                        AbortSignal.any([
                            lifetime,
                            AbortSignal.timeout(15000),
                            ...(signal ? [signal] : []),
                        ]),
                    )
                    if (lifetime.aborted || signal?.aborted) return false
                    if (response.conflict?.reason === 'unavailable') {
                        this.unavailable()
                        return false
                    }
                    const { state, schema, editBaseline } = response
                    if (!state || !Array.isArray(schema) || !editBaseline) break
                    if (this.options.hasChildDraft?.()) break
                    const current = this.options.values()
                    const currentSchema = this.options.schema?.()
                    const replaced = replacedItems(
                        sent,
                        state,
                        schema,
                        currentSchema,
                    )
                    if (
                        current !== sent &&
                        (changedUnidentifiedList(
                            schema,
                            current,
                            sent,
                            state,
                        ) ||
                            Object.entries(current).some(([path, value]) => {
                                const before = ownValue(sent, path)
                                return (
                                    !sameValue(value, before) &&
                                    (!sameValue(
                                        before,
                                        ownValue(state, path),
                                    ) ||
                                        replaced.some((prefix) =>
                                            path.startsWith(prefix),
                                        ))
                                )
                            }))
                    )
                        continue

                    const next = advanceBaseline(state, sent, current)
                    // A changed schema can drop an edit even if the server echoed its raw value.
                    const preview = reconcileValues(
                        currentSchema ?? [],
                        current,
                        schema,
                        next,
                        this.options.panel,
                    )
                    const baseline =
                        this.options.baseline?.() ?? this.serverValues
                    const losses = unsavedEdits(
                        current,
                        baseline,
                        preview.values,
                        replaced,
                    )
                    // Validation can reveal a saved field without extending the opening
                    // state. Accept its replacement or a removed row, never a lossy conversion.
                    let removed: string[] | undefined
                    if (
                        losses.some(({ path, draft, saved, moved }) => {
                            if (
                                moved ||
                                Object.hasOwn(baseline, path) ||
                                !sameValue(
                                    draft,
                                    ownValue(this.serverValues, path),
                                )
                            )
                                return true
                            if (Object.hasOwn(state, path))
                                return !sameValue(saved, state[path])
                            removed ??= removedItemPrefixes(
                                state,
                                baseline,
                                Object.keys(state),
                            )
                            return !removed.some((prefix) =>
                                path.startsWith(prefix),
                            )
                        })
                    )
                        break
                    const server = advanceBaseline(
                        this.serverValues,
                        sent,
                        state,
                    )
                    this.applying = {
                        sent,
                        current,
                        refreshing: true,
                        result: response.result,
                    }
                    try {
                        // The full state echoes unsaved rows. Only onRefreshed may
                        // advance the baseline, not the write-response extension.
                        this.options.setValues(next, schema, {
                            result: response.result,
                            surfaces: response.surfaces,
                            schemaLayout: response.schemaLayout,
                            gridPlacement: response.gridPlacement,
                        })
                    } finally {
                        this.applying = undefined
                    }
                    this.serverValues = server
                    this.editBaseline = editBaseline
                    this.options.onRefreshed?.(sent, state, only)
                    this.invalidateChoices(current, currentSchema)
                    return true
                }
                this.options.onStale?.({ only, scope })
                return false
            })
            .catch((error) => {
                if (lifetime.aborted || signal?.aborted) return false
                if (
                    error instanceof MethodError &&
                    !error.staleAssets &&
                    (error.redirected ||
                        [401, 403, 404, 410, 419].includes(error.status))
                ) {
                    this.unavailable()
                } else {
                    this.options.onStale?.({ only, scope })
                }
                return false
            })
    }

    unavailable() {
        if (this.destroyed.signal.aborted) return
        this.destroy()
        this.setReview({ reason: 'unavailable', fields: [] })
    }

    /**
     * Submits the form with the changes when the request's turn comes, and
     * resolves to validation messages, a reloaded form or a save without a reload.
     */
    submit(
        methodArguments?: Record<string, unknown>,
        repeat?: Call['repeat'],
    ): Promise<MethodResponse<unknown>> {
        return this.enqueue({
            method: 'submit',
            arguments: methodArguments,
            repeat,
        }) as Promise<MethodResponse<unknown>>
    }

    /**
     * Runs the writing method `method` of the component at the absolute key
     * `component` with the changes when the request's turn comes, and
     * resolves to the response.
     */
    write(
        component: string,
        method: string,
        methodArguments: Record<string, unknown>,
        options?: WriteOptions,
    ): Promise<MethodResponse<unknown>> {
        return this.enqueue(
            {
                component,
                method,
                arguments: methodArguments,
                table: options?.table,
            },
            options,
        ) as Promise<MethodResponse<unknown>>
    }

    /** Stops the request in flight and those waiting, when the form unmounts. */
    destroy(): void {
        this.destroyed.abort()
    }

    private enqueue(
        call: Call,
        {
            batch,
            edit,
            signal,
            onDetached,
            canStart,
            isCurrent,
            appendTo,
            transport,
        }: WriteOptions & { batch?: number } = {},
    ): Promise<MethodResponse<unknown> | null> {
        const schema = call.component && this.options.schema?.()
        const values = schema && this.options.values()
        const version = this.resetVersion
        const release = this.options.beginWrite?.()

        // Another request may already have sent this batch by the time a
        // debounce or blur reaches the front of the queue. Leave newer edits alone.
        return this.queue.run(() => {
            if (batch !== undefined && batch !== this.batch) return null

            if (schema && values && !this.destroyed.signal.aborted) {
                const current = this.options.values()
                const rendered = this.options.schema!()
                const target = appendTo
                    ? { component: appendTo, method: call.method }
                    : call

                if (
                    (current !== values || rendered !== schema) &&
                    !sameValue(
                        writeTarget(target, schema, values) ?? [],
                        writeTarget(target, rendered, current) ?? [],
                    )
                ) {
                    const failure = new FormResponseError(
                        this.t('filament-forms::form.errors.list_changed'),
                    )
                    this.options.failed(failure)
                    throw failure
                }
            }

            // Only a list append has no dependency on the previous draft.
            if (call.component && version !== this.resetVersion && !appendTo) {
                throw new DOMException('The form has been reset.', 'AbortError')
            }

            if (canStart && !canStart()) {
                const failure = new FormResponseError(
                    this.t('filament-forms::form.errors.action_changed'),
                )
                this.options.failed(failure)
                throw failure
            }
            // A preceding write may have changed the controls since the click.
            // In that case have the server check the operation again.
            return this.send(
                call,
                signal,
                isCurrent,
                onDetached,
                edit &&
                    schema &&
                    values === this.options.values() &&
                    schema === this.options.schema?.()
                    ? { edit, schema }
                    : undefined,
                transport,
            )
        }, release)
    }

    private async send(
        { component, method, arguments: methodArguments, repeat, table }: Call,
        signal?: AbortSignal,
        isCurrent?: MethodGuard,
        onDetached?: WriteOptions['onDetached'],
        local?: { edit: ItemEdit; schema: SchemaComponent[] },
        transport?: FormTransport,
    ): Promise<MethodResponse<unknown> | null> {
        this.destroyed.signal.throwIfAborted()
        signal?.throwIfAborted()
        if (isCurrent && !isCurrent(this.options.values())) {
            throw new DOMException(
                'The method owner has changed.',
                'AbortError',
            )
        }

        const isSubmit = !component && method === 'submit'
        if (isSubmit && this.review?.refilled && !needsReview(this.review))
            this.applyLocalChoices(this.review)
        if (isSubmit && needsReview(this.review))
            throw new DOMException(
                'Review the changes before saving.',
                'AbortError',
            )

        const sent = this.options.values()
        if (local && component && this.options.localItems) {
            const { edit, schema } = local
            const next = editItems(
                this.options.localItems,
                component,
                edit,
                schema,
                sent,
            )
            if (next === null) return { result: false }
            if (next) {
                const response = {
                    result: true,
                    state: { [edit.name]: next.values[edit.name] },
                }
                this.applying = { sent, current: sent, component, result: true }
                try {
                    this.options.setValues(
                        next.values,
                        next.schema,
                        undefined,
                        next.removedItem,
                    )
                    this.changes = this.changes.filter((name) =>
                        Object.hasOwn(next.values, name),
                    )
                    for (const name of this.initialValues.keys()) {
                        if (!Object.hasOwn(next.values, name))
                            this.initialValues.delete(name)
                    }
                    for (const [name, value] of Object.entries(next.values)) {
                        if (!Object.hasOwn(sent, name))
                            this.initialValues.set(name, value)
                    }
                    this.changed(edit.name)
                    if (signal?.aborted && !this.destroyed.signal.aborted)
                        onDetached?.(response)
                    return response
                } finally {
                    this.applying = undefined
                }
            }
        }

        this.changes = this.pendingChanges(sent)
        const updated = this.changes
        const isUpdate = !component && method === 'afterStateUpdated'

        if (isUpdate && updated.length === 0) {
            // A refusal dropped its changes, so having none left doesn't
            // mean it no longer applies.
            if (!this.showsRefusal) {
                this.options.clearFailure()
            }

            return null
        }

        // A hook may regenerate its own values, but not replace another unsaved edit.
        const protectedDraft =
            isUpdate && updated.some((name) => this.suggestions.has(name))
                ? {
                      ...this.options.baseline?.(),
                      ...Object.fromEntries(
                          Object.entries(sent).filter(
                              ([name, value]) =>
                                  this.suggestions.has(name) ||
                                  sameValue(this.generated.get(name), value),
                          ),
                      ),
                  }
                : undefined
        this.suggestions.clear()
        this.batch++

        // Cancellation cannot undo server work, but a disposed owner must not
        // receive the result. Combine signals without `AbortSignal.any()`.
        const controller = new AbortController()
        const abort = () => controller.abort()
        const timeout = isUpdate
            ? setTimeout(
                  () =>
                      controller.abort(
                          new DOMException(
                              'The update timed out.',
                              'TimeoutError',
                          ),
                      ),
                  updateTimeout,
              )
            : undefined
        this.destroyed.signal.addEventListener('abort', abort, { once: true })
        signal?.addEventListener('abort', abort, { once: true })

        let response: MethodResponse<unknown>
        const resolutions =
            (isSubmit ||
                (method === 'action' &&
                    component === this.review?.component)) &&
            this.review?.fields.flatMap(({ path, token, choice }) =>
                token !== undefined && choice
                    ? [[path, { token, choice }] as const]
                    : [],
            )

        try {
            response = await this.options.send(
                {
                    ...(component ? { component } : {}),
                    ...(table && { table }),
                    ...(methodArguments ? { arguments: methodArguments } : {}),
                    ...(this.editBaseline !== undefined
                        ? { editBaseline: this.editBaseline }
                        : {}),
                    ...(resolutions && resolutions.length
                        ? { resolutions: Object.fromEntries(resolutions) }
                        : {}),
                    method,
                    state: sent,
                    updated,
                    old: Object.fromEntries(
                        updated.map((name) => [
                            name,
                            ownValue(this.serverValues, name) ?? null,
                        ]),
                    ),
                },
                controller.signal,
                !!repeat,
                transport,
            )
            // Applying an incomplete owner render could remove the editor
            // before it can warn that the save wasn't confirmed.
            if (
                (isSubmit && !isSubmitResponse(response)) ||
                (method === 'applySurface' &&
                    !hasValidationErrors(response) &&
                    !isSubmitResponse(response.result as MethodResponse | null))
            ) {
                throw new MethodError('The submit response was incomplete.', 0)
            }
        } catch (error) {
            // A modal submit may still be queued in its owner when the
            // control disappears. Only a dispatched write can be uncertain.
            if (unconfirmed(error)) {
                if (method === 'action' || method === 'applySurface')
                    this.options.clearFailure()
                if (method === 'applySurface') {
                    if (signal?.aborted)
                        onDetached?.({ result: unknownOutcome(this.t) })
                    throw error
                }
                if (isSubmit || method === 'action') {
                    const outcome = unknownOutcome(this.t)
                    if (signal?.aborted) onDetached?.(outcome)
                    if (isSubmit) {
                        if (this.review) this.setReview()
                        this.destroy()
                    }
                    return outcome
                }
            }
            if (
                this.destroyed.signal.aborted ||
                signal?.aborted ||
                (isCurrent && !isCurrent(this.options.values()))
            ) {
                throw error
            }

            if (
                isSubmit &&
                this.editBaseline !== undefined &&
                error instanceof MethodError &&
                (error.status === 401 || refusedMethod(error)) &&
                !error.operationRefused
            ) {
                this.destroy()
                this.setReview({ reason: 'unavailable', fields: [] })
                throw error
            }

            this.options.failed(error)

            // A rejected change or failed hook would block every later request.
            // Refusing the operation itself doesn't reject its pending changes.
            this.showsRefusal =
                refused(error) &&
                !(error instanceof MethodError && error.operationRefused) &&
                !(component && refusedMethod(error))

            // Request and hook limits reject the whole batch before any hook runs.
            // Preserve the original values so reverting an edit reduces the batch.
            const plan = this.options.localItems
            const rejectedDraft =
                error instanceof MethodError &&
                (error.status === 413 ||
                    (error.status === 422 &&
                        (error.errors?.updated ||
                            (plan &&
                                updated.some((name) =>
                                    isCollection(plan, name),
                                )))))
            if (this.showsRefusal && !rejectedDraft) {
                this.serverValues = sent
                this.initialValues.clear()
            }

            throw error
        } finally {
            clearTimeout(timeout)
            this.destroyed.signal.removeEventListener('abort', abort)
            signal?.removeEventListener('abort', abort)
        }

        // The form may have unmounted while the response was read.
        this.destroyed.signal.throwIfAborted()
        signal?.throwIfAborted()
        if (isCurrent && !isCurrent(this.options.values())) {
            throw new DOMException(
                'The method owner has changed.',
                'AbortError',
            )
        }

        // A hook can reveal new fields without changing the original comparisons.
        if (!response.submitted && response.editBaseline !== undefined)
            this.editBaseline = response.editBaseline

        if (response.conflict?.reason) {
            const { reason } = response.conflict
            if (reason === 'unavailable') this.destroy()
            this.setReview({ reason, fields: [] })
            return response
        }

        if (
            response.savedWithoutReload ||
            (isSubmit && blocksResubmission(response))
        ) {
            // A queued write could repeat a create against the old form.
            if (this.review) this.setReview()
            this.destroy()
            return response
        }

        // Without an owner render, clearing the surface definitions would
        // remove the editor before it can report a conflict or recovery.
        const applied =
            method === 'applySurface'
                ? (response.result as MethodResponse | null)
                : null
        if (
            applied?.conflict &&
            !response.schema &&
            !response.nodes &&
            !response.surfaces &&
            !response.state
        )
            return response
        if (applied?.savedWithoutReload) {
            this.serverValues = sent
            this.options.clearFailure()
            return response
        }

        try {
            const protectedEdit =
                this.editBaseline !== undefined ||
                response.submitted?.editBaseline !== undefined

            // Check the proposed reset for lost edits before discarding the
            // created record's baseline. Existing edits keep the entire refill.
            const currentSchema = this.options.schema?.()
            const reset =
                repeat && response.submitted && this.editBaseline === undefined
                    ? resetSubmission(
                          repeat.useFreshDefaults
                              ? {
                                    ...response.submitted,
                                    retain: repeat.retain,
                                    surfaces: response.surfaces,
                                    schemaLayout: response.schemaLayout,
                                    gridPlacement: response.gridPlacement,
                                }
                              : repeat,
                          sent,
                          currentSchema ?? repeat.schema,
                          response.submitted.schema,
                          response.actionSuccess?.preserve,
                      )
                    : undefined
            if (reset && 'render' in reset && reset.render) {
                // Neither the opening nor the submitted picker describes this mixed draft.
                // Ask for its schema without reporting user edits or running change hooks.
                const rendered = await this.options.send(
                    {
                        method: 'afterStateUpdated',
                        arguments: { render: true },
                        state: reset.state,
                        updated: [],
                        old: {},
                    },
                    AbortSignal.any([
                        this.destroyed.signal,
                        AbortSignal.timeout(updateTimeout),
                    ]),
                )
                this.destroyed.signal.throwIfAborted()
                if (!rendered.schema) throw new Error('Missing reset schema.')
                reset.schema = rendered.schema
                reset.surfaces = rendered.surfaces
                reset.schemaLayout = rendered.schemaLayout
                reset.gridPlacement = rendered.gridPlacement
                reset.state = { ...reset.state, ...rendered.state }
            }
            const reloaded = reset?.state ?? response.submitted?.state
            const schema =
                reset?.schema ?? response.submitted?.schema ?? response.schema
            const returnedSchema =
                schema ??
                (currentSchema
                    ? replaceNodes(currentSchema, response.nodes ?? {})
                    : Object.values(response.nodes ?? {}))

            const current = this.options.values()
            this.applying = {
                sent,
                current,
                component,
                result: response.result,
            }

            const state = reloaded ?? response.state ?? {}
            const replaced = replacedItems(
                sent,
                state,
                returnedSchema,
                currentSchema,
            )
            const changedNames = reloaded ? [] : Object.keys(state)
            const server =
                reloaded ??
                withoutRemovedItems(
                    mergeReturnedState(sent, sent, state, replaced),
                    sent,
                    changedNames,
                )
            let merged = current
            if (reloaded) {
                merged = mergeReloadedState(current, sent, reloaded, replaced)
            } else if (changedNames.length) {
                const returned = protectedDraft
                    ? Object.fromEntries(
                          Object.entries(state).filter(([path]) =>
                              sameValue(
                                  ownValue(sent, path),
                                  ownValue(protectedDraft, path),
                              ),
                          ),
                      )
                    : state
                merged = withoutRemovedItems(
                    mergeReturnedState(current, sent, returned, replaced),
                    current,
                    Object.keys(returned),
                )
            }

            if (
                protectedDraft ||
                (current !== sent &&
                    (response.conflict ||
                        response.savedPaths ||
                        (protectedEdit &&
                            (reloaded || hasValidationErrors(response)))))
            ) {
                // Preview the same conversions as `setValues()` before replacing
                // the editor. A changed field can discard part of a newer value.
                const { values } = reconcileValues(
                    currentSchema ?? [],
                    current,
                    returnedSchema,
                    merged,
                    this.options.panel,
                )
                if (
                    unsavedEdits(
                        current,
                        protectedDraft ?? sent,
                        values,
                        replaced,
                    ).length ||
                    changedUnidentifiedList(
                        currentSchema ?? returnedSchema,
                        current,
                        protectedDraft ?? sent,
                        server,
                    )
                ) {
                    this.destroy()
                    const conflict: Conflict = {
                        reason: 'structure',
                        fields: [],
                    }
                    this.setReview(
                        reloaded || response.savedPaths
                            ? { ...conflict, refilled: true }
                            : conflict,
                    )
                    return response.conflict || response.savedPaths
                        ? { ...response, conflict }
                        : response
                }
            }

            if (reloaded) {
                const fields: EditReview['fields'] = []
                if (reset) {
                    response = {
                        ...response,
                        submitted: { state: reloaded, schema: reset.schema },
                        surfaces: reset.surfaces,
                        schemaLayout: reset.schemaLayout,
                        gridPlacement: reset.gridPlacement,
                    }
                } else if (protectedEdit) {
                    for (const { path, draft, saved } of unsavedEdits(
                        current,
                        sent,
                        reloaded,
                        replaced,
                    )) {
                        if (!sameValue(ownValue(sent, path), saved))
                            fields.push({ path, draft, saved })
                    }
                    this.editBaseline = response.submitted?.editBaseline
                }
                if (this.review) this.setReview()
                this.resetVersion++
                this.generated.clear()
                this.serverValues = reloaded
                this.options.setValues(merged, returnedSchema, response)
                // Even without conflicts, completing a mounted action would discard
                // edits made while saving. Only a clean refill can close the form.
                if (
                    !reset &&
                    protectedEdit &&
                    !sameValue(this.options.values(), reloaded)
                )
                    this.setReview({ refilled: true, fields })
            } else {
                this.serverValues = server
                if (
                    response.savedPaths &&
                    this.review?.component === component &&
                    component
                )
                    this.setReview()
                if (response.savedPaths && this.options.onSaved) {
                    const paths = new Set(response.savedPaths)
                    const saved = (name: string) => {
                        while (!paths.has(name)) {
                            const separator = name.lastIndexOf('.')
                            if (separator === -1) return false
                            name = name.slice(0, separator)
                        }

                        return true
                    }
                    // The acknowledged value can differ from both the opening value and a newer edit.
                    this.options.onSaved(
                        Object.fromEntries([
                            ...Object.entries(
                                this.options.baseline?.() ?? {},
                            ).filter(([name]) => !saved(name)),
                            ...Object.entries(server).filter(([name]) =>
                                saved(name),
                            ),
                        ]),
                    )
                }
                if (isUpdate) {
                    for (const path of changedNames) {
                        if (
                            !sameValue(ownValue(sent, path), state[path]) &&
                            sameValue(
                                ownValue(current, path),
                                ownValue(sent, path),
                            ) &&
                            sameValue(ownValue(merged, path), state[path])
                        )
                            this.generated.set(path, state[path])
                    }
                }

                if (
                    changedNames.length ||
                    schema ||
                    response.nodes ||
                    response.surfaces ||
                    this.options.hasSurfaces?.()
                ) {
                    this.options.setValues(merged, returnedSchema, response)
                }
                this.invalidateChoices(current, currentSchema)
            }

            this.initialValues.clear()
            this.showsRefusal = false
            if (response.conflict) {
                // Hooks ran, but nothing was persisted. The server can omit
                // accepted choices while asking about the fields that changed.
                const previous = new Map(
                    this.review?.fields.map((field) => [field.path, field]),
                )
                const fields: EditReview['fields'] =
                    response.conflict.fields.map((field) => {
                        const before = previous.get(field.path)
                        previous.delete(field.path)
                        return before?.token === field.token
                            ? { ...field, choice: before.choice }
                            : field
                    })
                for (const { path, token, choice } of previous.values()) {
                    if (token && choice) fields.push({ path, token, choice })
                }
                this.setReview({
                    fields,
                    again: !!this.review,
                    ...(component && { component }),
                })
                this.invalidateChoices(this.serverValues, currentSchema)
                return response
            }
            this.options.clearFailure()
            if (signal?.aborted && !this.destroyed.signal.aborted)
                onDetached?.(response)

            // A newer edit was never validated. Keep the user in the parent draft.
            if (method === 'validateParentForm' && !sameValue(current, sent))
                return { result: null, outcome: 'halt' }

            return response
        } catch (error) {
            if (response.submitted || response.savedPaths) {
                this.destroyed.abort(error)
                return { result: response.result, savedWithoutReload: true }
            }

            const failure = new FormResponseError(
                this.t('filament-forms::form.errors.update_failed'),
                { cause: error },
            )
            // The server already processed the request. Stop queued writes
            // rather than retry against a response the form couldn't apply.
            this.destroyed.abort(failure)
            this.options.failed(failure)

            // The owner couldn't refresh, but the write already has a result.
            if (applied?.submitted)
                return {
                    result: {
                        result: applied.result,
                        savedWithoutReload: true,
                    },
                }
            // Field choices can't be retried through the aborted owner queue.
            if (applied?.conflict)
                return {
                    result: {
                        result: null,
                        conflict: {
                            fields: [],
                            reason: applied.conflict.reason ?? 'reload',
                        },
                    },
                }
            if (applied?.outcome) return { result: applied }
            if (method === 'action' && !hasValidationErrors(response)) {
                const { outcome, message } = response
                return outcome
                    ? { result: null, outcome, message }
                    : unknownOutcome(this.t)
            }
            throw failure
        } finally {
            this.applying = undefined
        }
    }
}

/** The item keys and record selectors a queued write depends on, including outer lists. */
function writeTarget(
    call: Call,
    schema: SchemaComponent[],
    values: Record<string, FormValue>,
): FormValue[] | undefined {
    for (const node of schema) {
        if (node.hidden) continue

        const own = node.key === (call.table?.component ?? call.component)
        const target = own ? [] : writeTarget(call, node.schema ?? [], values)
        if (!target) continue

        // Appending an item doesn't refer to any existing key in this list.
        if (own && !Object.keys(call.arguments ?? {}).length) return target

        if (
            'name' in node.props &&
            typeof node.props.name === 'string' &&
            node.schema?.some((child) => 'item' in child.props)
        ) {
            const { name, itemIdentity } = node.props
            const items = ownValue(values, name)
            target.push(name, items ?? null)

            if (typeof itemIdentity === 'string' && Array.isArray(items)) {
                for (const item of items) {
                    if (typeof item !== 'string') continue

                    const path = `${name}.${item}.${itemIdentity}`
                    target.push(ownValue(values, path) ?? null)
                }
            }
        }

        return target
    }
}

/**
 * Whether the server answered `error` by refusing the request or failing to
 * run it, rather than being busy or unreachable: a 4xx other than a timeout
 * or rate limit, or a 500.
 */
export function refused(error: unknown): boolean {
    if (!(error instanceof MethodError)) {
        return false
    }

    const { status } = error

    return (
        (status >= 400 && status < 500 && status !== 408 && status !== 429) ||
        status === 500
    )
}

/**
 * Whether the server refused a component's method for the method's own
 * reasons, rather than for the changes sent with it: the component is
 * disabled (403) or gone (404). A 422 may be about the changes instead.
 */
function refusedMethod(error: unknown): error is MethodError {
    return (
        error instanceof MethodError &&
        !error.csrfTokenMismatch &&
        (error.status === 403 || error.status === 404)
    )
}

/** What the form shows when sending its changes fails with `error`. */
export function failureMessage(
    error: unknown,
    t: Translate = translate,
): string {
    if (error instanceof FormResponseError) {
        return error.message
    }

    if (error instanceof MethodError) {
        if (error.displayMessage) return error.displayMessage

        if (error.csrfTokenMismatch) {
            return t('filament-forms::form.errors.expired')
        }

        if (error.status === 401) {
            return t('filament-forms::form.errors.unauthenticated')
        }

        if (error.recordUnavailable) {
            return t('filament-tables::table.record_actions.unavailable')
        }

        if (error.status === 403) {
            return t('filament-forms::form.errors.forbidden')
        }

        if (error.status === 422) {
            const updated = error.errors?.updated
            const message = Array.isArray(updated) ? updated[0] : updated
            if (typeof message === 'string' && message) return message
        }
    }

    if (refused(error)) {
        return t('filament-forms::form.errors.refused')
    }

    return t('filament-forms::form.errors.connection')
}

/**
 * The form's values after a response: the server's value for each field the
 * user left alone while the request ran, and the user's own value for each
 * field they edited meanwhile, which `sent` no longer matches. An item whose
 * identity changed is replaced in full, including its nested values.
 */
export function mergeReturnedState(
    current: Record<string, FormValue>,
    sent: Record<string, FormValue>,
    returned: Record<string, FormValue>,
    replaced: string[] = [],
): Record<string, FormValue> {
    return Object.fromEntries([
        ...Object.entries(current).filter(
            ([name]) => !replaced.some((prefix) => name.startsWith(prefix)),
        ),
        ...Object.entries(returned).filter(
            ([name]) =>
                sameValue(ownValue(current, name), ownValue(sent, name)) ||
                replaced.some((prefix) => name.startsWith(prefix)),
        ),
    ])
}

/**
 * The form's values after a submit reloaded them as `reloaded`: only the
 * fields it holds, each with the server's value, except a field the user
 * edited while the request ran, which `sent` no longer matches. Under a
 * list whose items the reload changed, such as a repeater keyed again, an
 * item key may now be another item's, so the server's values win there,
 * as they do under an item whose record identity changed.
 */
export function mergeReloadedState(
    current: Record<string, FormValue>,
    sent: Record<string, FormValue>,
    reloaded: Record<string, FormValue>,
    replaced: string[] = [],
): Record<string, FormValue> {
    const changedLists = Object.keys(reloaded).filter(
        (name) =>
            Array.isArray(ownValue(sent, name)) &&
            !sameValue(ownValue(sent, name), reloaded[name]),
    )

    return Object.fromEntries(
        Object.entries(reloaded).map(([name, value]) => [
            name,
            !Object.hasOwn(current, name) ||
            sameValue(ownValue(current, name), ownValue(sent, name)) ||
            replaced.some((prefix) => name.startsWith(prefix)) ||
            changedLists.some((list) => name.startsWith(`${list}.`))
                ? value
                : current[name],
        ]),
    )
}

// A refill or hook can reuse the same positional keys for different rows.
// Without record selectors, keep a list changed on both sides intact for review.
function changedUnidentifiedList(
    schema: SchemaComponent[],
    current: Record<string, FormValue>,
    sent: Record<string, FormValue>,
    server: Record<string, FormValue>,
): boolean {
    const paths = new Set([
        ...Object.keys(sent),
        ...Object.keys(current),
        ...Object.keys(server),
    ])
    const changed = (state: Record<string, FormValue>) => {
        const prefixes = new Set<string>()
        for (const path of paths) {
            if (sameValue(ownValue(state, path), ownValue(sent, path))) continue
            for (
                let name = path;
                name && !prefixes.has(name);
                name = name.substring(0, name.lastIndexOf('.'))
            ) {
                prefixes.add(name)
            }
        }
        return prefixes
    }
    const edited = changed(current)
    if (!edited.size) return false
    const returned = changed(server)
    const overlaps = (node: SchemaComponent): boolean => {
        if (node.hidden) return false
        if (
            'name' in node.props &&
            typeof node.props.name === 'string' &&
            edited.has(node.props.name) &&
            returned.has(node.props.name) &&
            node.schema?.some((child) => 'item' in child.props)
        ) {
            const { name, itemIdentity } = node.props
            const items = ownValue(sent, name)
            if (
                typeof itemIdentity !== 'string' ||
                !Array.isArray(items) ||
                !sameValue(items, ownValue(current, name))
            )
                return true

            const unique = (values: Record<string, FormValue>) => {
                const keys = ownValue(values, name)
                const selectors = new Map<string | number, string | null>()
                if (!Array.isArray(keys)) return selectors
                for (const key of keys) {
                    if (typeof key !== 'string') continue
                    const id = ownValue(
                        values,
                        `${name}.${key}.${itemIdentity}`,
                    )
                    if (typeof id === 'string' || typeof id === 'number')
                        selectors.set(id, selectors.has(id) ? null : key)
                }
                return selectors
            }
            const before = unique(sent)
            const after = unique(server)
            for (const item of items) {
                if (typeof item !== 'string') return true
                if (!edited.has(`${name}.${item}`)) continue
                const id = ownValue(sent, `${name}.${item}.${itemIdentity}`)
                if (
                    (typeof id !== 'string' && typeof id !== 'number') ||
                    before.get(id) !== item ||
                    after.get(id) !== item
                )
                    return true
            }
        }
        return node.schema?.some(overlaps) ?? false
    }
    return schema.some(overlaps)
}

/** Edits made during a save that the refill didn't confirm for the same record. */
export function unsavedEdits(
    current: Record<string, FormValue>,
    sent: Record<string, FormValue>,
    reloaded: Record<string, FormValue>,
    replaced: string[],
) {
    if (current === sent) return []
    return Object.entries(current).flatMap(([path, draft]) => {
        if (sameValue(ownValue(sent, path), draft)) return []
        const saved = ownValue(reloaded, path)
        const moved = replaced.some((prefix) => path.startsWith(prefix))
        if (!moved && sameValue(saved, draft)) return []
        return [{ path, draft, saved, moved }]
    })
}

/** The item subtree prefixes whose returned record identity differs from `sent`. */
export function replacedItems(
    sent: Record<string, FormValue>,
    returned: Record<string, FormValue>,
    schema: SchemaComponent[],
    previousSchema?: SchemaComponent[],
): string[] {
    const replaced: string[] = []
    const deferred = new Set<string>()
    function visit(nodes: SchemaComponent[], fallback = false) {
        for (const component of nodes) {
            if (component.hidden) continue
            if (!fallback)
                for (const name of component.lazyLoaded?.fields ?? [])
                    deferred.add(name)
            if (component.schema) visit(component.schema, fallback)
            if (
                !('name' in component.props) ||
                typeof component.props.name !== 'string' ||
                typeof component.props.itemIdentity !== 'string' ||
                (fallback && !deferred.has(component.props.name))
            )
                continue
            const { name, itemIdentity } = component.props
            const prefix = `${name}.`
            const suffix = `.${itemIdentity}`

            for (const path of Object.keys(returned)) {
                if (!path.startsWith(prefix) || !path.endsWith(suffix)) {
                    continue
                }

                const item = path.slice(prefix.length, -suffix.length)

                if (
                    item &&
                    !item.includes('.') &&
                    !sameValue(ownValue(sent, path), returned[path])
                ) {
                    replaced.push(`${prefix}${item}.`)
                }
            }
        }
    }
    visit(schema)
    // A fresh placeholder still declares the collection path, but not its item identity.
    if (previousSchema && previousSchema !== schema && deferred.size)
        visit(previousSchema, true)
    return replaced
}

function removedItemPrefixes(
    values: Record<string, FormValue>,
    previous: Record<string, FormValue>,
    names: string[],
) {
    return names.flatMap((name) => {
        const before = ownValue(previous, name)
        const after = ownValue(values, name)

        if (!Array.isArray(before)) {
            return []
        }

        return before
            .filter(
                (item): item is string =>
                    typeof item === 'string' &&
                    !(Array.isArray(after) && after.includes(item)),
            )
            .map((item) => `${name}.${item}.`)
    })
}

/**
 * `values` without the values inside the items that the fields `names` lost
 * since `previous`: for each text item of a list, such as a repeater's item
 * key, that's gone, those at state paths under `<name>.<item>.`.
 */
export function withoutRemovedItems(
    values: Record<string, FormValue>,
    previous: Record<string, FormValue>,
    names: string[],
): Record<string, FormValue> {
    const removed = removedItemPrefixes(values, previous, names)
    if (removed.length === 0) {
        return values
    }

    return Object.fromEntries(
        Object.entries(values).filter(
            ([name]) => !removed.some((prefix) => name.startsWith(prefix)),
        ),
    )
}
