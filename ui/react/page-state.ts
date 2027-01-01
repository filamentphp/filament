import { sameValue } from '../core/expression'
import type { FormValue } from '../core/contract'

type Listener = (changed: Set<string>) => void

const states = new Map<string, Record<string, FormValue>>()
const listeners = new Map<string, Set<Listener>>()
let version = 0

/**
 * Changes whenever any page's state changes, so a read that was in flight
 * can tell that it used old values.
 */
export function pageStateVersion() {
    return version
}

/**
 * Returns the page state that every method request from the page at
 * `methodsUrl` sends, such as the applied page filters.
 */
export function getPageState(
    methodsUrl: string | null,
): Record<string, FormValue> | undefined {
    return methodsUrl === null ? undefined : states.get(methodsUrl)
}

/**
 * Stores one page-state `field`, such as `pageFilters`, for the page at
 * `methodsUrl`, and refreshes the components whose `pageState` lists the
 * field, or `field.key` for an entry of a keyed map that changed. Pass
 * `undefined` to remove the field and `notify: false` to store it without
 * refreshing anything.
 */
export function setPageState(
    methodsUrl: string,
    field: string,
    value: FormValue | undefined,
    { notify = true }: { notify?: boolean } = {},
) {
    const state = { ...states.get(methodsUrl) }
    const previous = state[field]
    if (!sameValue(previous, value)) version++
    if (value === undefined) delete state[field]
    else state[field] = value
    if (Object.keys(state).length) states.set(methodsUrl, state)
    else states.delete(methodsUrl)
    if (!notify || sameValue(previous, value)) return
    const changed = new Set([field])
    if (isMap(previous) || isMap(value)) {
        const before = isMap(previous) ? previous : {}
        const after = isMap(value) ? value : {}
        for (const key of new Set([
            ...Object.keys(before),
            ...Object.keys(after),
        ]))
            if (!sameValue(before[key], after[key]))
                changed.add(`${field}.${key}`)
    }
    notifyPageState(methodsUrl, changed)
}

/** Refreshes the components that follow any of the `changed` paths. */
export function notifyPageState(methodsUrl: string, changed: Set<string>) {
    for (const listener of Array.from(listeners.get(methodsUrl) ?? []))
        listener(changed)
}

export function subscribeToPageState(methodsUrl: string, listener: Listener) {
    let page = listeners.get(methodsUrl)
    if (!page) listeners.set(methodsUrl, (page = new Set()))
    page.add(listener)
    return () => {
        page.delete(listener)
        if (!page.size && listeners.get(methodsUrl) === page)
            listeners.delete(methodsUrl)
    }
}

function isMap(
    value: FormValue | undefined,
): value is Record<string, FormValue> {
    return !!value && typeof value === 'object' && !Array.isArray(value)
}
