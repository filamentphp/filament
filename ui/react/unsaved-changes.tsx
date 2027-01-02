import { router } from '@inertiajs/react'
import { createContext, type ReactNode, useMemo } from 'react'

import type { Page, Panel } from '../core/contract'
import { restoreTabs, tabEntry } from './tab-history'

/** Whether the page's own forms and dialogs that don't choose ask before navigation discards their edits. */
export const UnsavedChangesAlertsContext = createContext({
    page: false,
    panel: false,
})

/** Applies the panel's and page's unsaved changes alerts to the forms and dialogs inside. */
export function UnsavedChangesAlerts({
    panel,
    page,
    children,
}: {
    panel: Pick<Panel, 'unsavedChangesAlerts'>
    page: Pick<Page, 'unsavedDataChangesAlert'>
    children: ReactNode
}) {
    const pageAlert = !!page.unsavedDataChangesAlert
    const panelAlerts = !!panel.unsavedChangesAlerts
    const alerts = useMemo(
        () => ({ page: pageAlert, panel: panelAlerts }),
        [pageAlert, panelAlerts],
    )

    return (
        <UnsavedChangesAlertsContext.Provider value={alerts}>
            {children}
        </UnsavedChangesAlertsContext.Provider>
    )
}

interface Draft {
    dirty: () => boolean
    message: () => string
}

const drafts = new Set<Draft>()
// The user already agreed to leave, or the app is redirecting, so the page load that follows must not ask again.
let leaving: string | symbol | undefined
// Inertia repeats a visit's ID when the server redirects it, then finishes the first request.
let redirected: string | undefined
let stopListening: (() => void)[] = []
// Inertia changes the URL before it tells anyone about Back and Forward.
let shown:
    | {
          state: { page?: unknown } | null
          url: string
          index?: number
          visit?: string
      }
    | undefined
// The user stayed, so the history step back to the shown page must not swap it.
let restoring = false

function unsavedDraft() {
    for (const draft of drafts) if (draft.dirty()) return draft
}

function beforeUnload(event: BeforeUnloadEvent) {
    if (leaving !== undefined || !unsavedDraft()) return
    event.preventDefault()
    event.returnValue = true
}

function historyIndex() {
    return typeof navigation === 'undefined'
        ? undefined
        : navigation.currentEntry?.index
}

export function rememberShownPage() {
    shown = {
        state: history.state,
        url: location.href,
        index: historyIndex(),
        visit: tabEntry()?.visit,
    }
}

function beforeHistory(event: PopStateEvent) {
    if (restoring) {
        restoring = false
        // Another step the user took meanwhile still asks.
        if (historyIndex() === shown?.index)
            return event.stopImmediatePropagation()
    }
    // Switching tabs within a visit keeps every mounted form and its draft.
    if (restoreTabs(shown?.visit, shown?.state?.page)) {
        rememberShownPage()
        return event.stopImmediatePropagation()
    }
    // Inertia handles an entry without state, such as an anchor, in place. It remounts the page for every other entry.
    if (!event.state || !shown || leaving !== undefined) return
    const draft = unsavedDraft()
    if (!draft || window.confirm(draft.message())) return
    event.stopImmediatePropagation()
    const index = historyIndex()
    // Stepping back keeps the history. Browsers without the Navigation API lose the entries ahead.
    if (
        shown.index === undefined ||
        index === undefined ||
        index === shown.index
    )
        history.pushState(shown.state, '', shown.url)
    else {
        restoring = true
        history.go(shown.index - index)
    }
}

// Inertia replaces the page from its own listener, which it adds when the app starts.
if (typeof window !== 'undefined') {
    window.addEventListener('popstate', beforeHistory)
    // Following an anchor adds an entry without a visit.
    window.addEventListener('hashchange', () => {
        if (!restoring) rememberShownPage()
    })
}

/** Lets a redirect the app asked for, such as after an action, leave without asking. */
export function leavePage() {
    const redirect = Symbol()
    leaving = redirect
    // A download or a 204 keeps this page. Browsers ask right away, if at all.
    setTimeout(() => {
        if (leaving === redirect) leaving = undefined
    }, 1000)
}

// Every form's input, whether or not it asks before leaving.
const inputs = new Set<() => boolean>()

/** Tracks whether a form holds unsaved input. Returns a function that stops tracking it. */
export function trackUnsavedInput(dirty: () => boolean) {
    inputs.add(dirty)
    return () => void inputs.delete(dirty)
}

/**
 * Asks before a page load the app needs discards a draft, and refuses one
 * that would discard a form's input without asking. Returns whether to go
 * ahead without asking again.
 */
export function confirmLeavingPage() {
    if (leaving === undefined) {
        const draft = unsavedDraft()
        if (draft) {
            if (!window.confirm(draft.message())) return false
        } else if ([...inputs].some((dirty) => dirty())) return false
    }
    leavePage()
    return true
}

/**
 * Asks once before an Inertia visit or a page load discards any registered
 * draft. Returns a function that stops guarding this draft.
 */
export function guardUnsavedChanges(
    dirty: () => boolean,
    message: () => string,
) {
    const draft = { dirty, message }
    if (!drafts.size) {
        rememberShownPage()
        window.addEventListener('beforeunload', beforeUnload)
        stopListening = [
            router.on('before', (event) => {
                const {
                    id,
                    url,
                    method,
                    preserveState,
                    prefetch,
                    only,
                    except,
                    reset,
                } = event.detail.visit
                // Partial reloads, prefetches, submissions and preserved visits to this page keep the draft.
                if (
                    event.defaultPrevented ||
                    prefetch ||
                    only.length ||
                    except.length ||
                    reset.length ||
                    (url.pathname === location.pathname &&
                        (method !== 'get' ||
                            (preserveState === true &&
                                url.search === location.search)))
                )
                    return
                if (leaving === undefined) {
                    const draft = unsavedDraft()
                    if (!draft) return
                    if (!window.confirm(draft.message()))
                        return event.preventDefault()
                }
                if (leaving === id) redirected = id
                // A newer visit takes over the user's answer.
                const previous = leaving
                leaving = id
                // Another listener can still cancel the visit, which then never finishes.
                queueMicrotask(() => {
                    if (event.defaultPrevented && leaving === id)
                        leaving = previous
                })
            }),
            router.on('finish', ({ detail }) => {
                if (detail.visit.id !== leaving) return
                if (redirected === leaving) redirected = undefined
                else leaving = undefined
            }),
            // Prefetched and history visits never finish.
            router.on('navigate', () => {
                rememberShownPage()
                if (typeof leaving === 'string') leaving = undefined
            }),
            // Replacing a history entry skips `navigate`.
            router.on('success', rememberShownPage),
            router.on('clientVisit', rememberShownPage),
        ]
    }
    drafts.add(draft)
    return () => {
        drafts.delete(draft)
        if (drafts.size) return
        if (typeof leaving === 'string') leaving = undefined
        window.removeEventListener('beforeunload', beforeUnload)
        stopListening.forEach((stop) => stop())
    }
}
