import {
    createContext,
    type ReactNode,
    useContext,
    useEffect,
    useLayoutEffect,
    useMemo,
    useState,
} from 'react'

import type { ActionProps, ActionReplacement } from '../core/contract'
import { ActionNotifications } from './action-effects'

export type Submitter = Pick<ActionProps, 'arguments' | 'resetFormAfterSubmit'>

// `requestSubmit()` dispatches synchronously, even for a footer outside the form.
export const submitters = new WeakMap<HTMLFormElement, Submitter>()

interface Dialog {
    open: (
        trigger?: HTMLElement,
        mount?: Record<string, unknown>,
        transition?: Transition,
    ) => boolean
    canExecute: (identity: string, queued: boolean) => boolean
    canApply: () => boolean
}

interface Transition {
    source: string
    actionName?: string
    lifetime?: string
    replacement: ActionReplacement
    trigger?: HTMLElement
    version: number
    unavailable: () => void
}

interface Targets {
    actions: {
        dialogs: Map<string, Dialog>
        openedFromUrl: Set<string>
        version: number
        replace: (transition: Transition) => void
    }
    forms: Map<string, HTMLFormElement>
    primarySubmitters: Map<string, HTMLElement>
    saved: Set<string>
    setSaved: (key: string, saved: boolean) => void
}

export const FormTargetsContext = createContext<Targets | null>(null)

export function FormTargets({ children }: { children: ReactNode }) {
    const parent = useContext(FormTargetsContext)
    const [transition, replace] = useState<Transition | null>(null)
    const [actions] = useState(() => ({
        dialogs: new Map<string, Dialog>(),
        openedFromUrl: new Set<string>(),
        version: 0,
        replace,
    }))
    useEffect(() => {
        const listener = (event: Event) => {
            if (!(event instanceof CustomEvent) || event.defaultPrevented)
                return
            const dialog = actions.dialogs.get(event.detail?.key)
            if (dialog?.open(undefined, event.detail.mount))
                event.preventDefault()
        }
        window.addEventListener('filament:open-action', listener)
        return () =>
            window.removeEventListener('filament:open-action', listener)
    }, [actions])

    // Resolve against the committed owner schema, after the write releases busy controls.
    useLayoutEffect(() => {
        if (!transition) return
        replace(null)
        const {
            source,
            actionName,
            replacement,
            trigger,
            version,
            unavailable,
        } = transition
        if (version !== actions.version) return
        const prefix = actionName
            ? source.slice(0, -actionName.length)
            : source.slice(0, source.lastIndexOf('.') + 1)
        const dialog = actions.dialogs.get(prefix + replacement.action)
        if (!dialog?.open(trigger, replacement.arguments, transition))
            unavailable()
    }, [actions, transition])

    const [forms] = useState(() => new Map<string, HTMLFormElement>())
    const [primarySubmitters] = useState(() => new Map<string, HTMLElement>())
    const [saved, update] = useState(() => new Set<string>())
    const [setSaved] = useState(() => (key: string, saved: boolean) => {
        update((current) => {
            if (current.has(key) === saved) return current
            const next = new Set(current)
            if (saved) next.add(key)
            else next.delete(key)
            return next
        })
    })
    const targets = useMemo(
        () => ({ actions, forms, primarySubmitters, saved, setSaved }),
        [actions, forms, primarySubmitters, saved, setSaved],
    )
    return (
        <FormTargetsContext.Provider value={targets}>
            {parent ? (
                children
            ) : (
                <ActionNotifications>{children}</ActionNotifications>
            )}
        </FormTargetsContext.Provider>
    )
}
