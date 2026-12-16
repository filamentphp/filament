import {
    createContext,
    type ReactNode,
    type RefObject,
    useContext,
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
    getBlock: (key: string) => { message?: string } | undefined
    block: (key: string, message?: string) => void
}

export const FormTargetsContext = createContext<Targets | null>(null)

/** Register a form from the element itself or a child when the renderer owns the form ref. */
export function useFormTarget(
    key: string,
    element: RefObject<HTMLElement | null>,
) {
    const { forms } = useContext(FormTargetsContext)!

    useLayoutEffect(() => {
        const node = element.current
        const form =
            node instanceof HTMLFormElement ? node : node?.closest('form')
        if (!form) return

        forms.set(key, form)
        return () => {
            if (forms.get(key) === form) forms.delete(key)
        }
    }, [element, forms, key])
}

type Actions = Targets['actions']
const mounted = new Map<Actions, Actions | undefined>()

/** Open a dialog in the active surface or its ancestors, never a direct action. */
export function openAction(
    key: string,
    mount: Record<string, unknown> = {},
    { scope = 'active' }: { scope?: 'active' | 'page' } = {},
) {
    let active: Actions | undefined
    for (const [actions, parent] of mounted) {
        if (parent) active = actions
    }
    while (active) {
        const parent = mounted.get(active)
        if (scope === 'active' || !parent) {
            const dialog = active.dialogs.get(key)
            if (dialog) return dialog.open(undefined, mount)
        }
        if (!parent) return false
        active = parent
    }
    for (const actions of mounted.keys()) {
        const dialog = actions.dialogs.get(key)
        if (dialog) return dialog.open(undefined, mount)
    }
    return false
}

export function FormTargets({
    children,
    active = true,
    owner,
}: {
    children: ReactNode
    active?: boolean
    owner?: string
}) {
    const surrounding = useContext(FormTargetsContext)
    const parent = surrounding?.actions
    const [transition, replace] = useState<Transition | null>(null)
    const [actions] = useState(() => ({
        dialogs: new Map<string, Dialog>(),
        openedFromUrl: new Set<string>(),
        version: 0,
        replace,
    }))
    useLayoutEffect(() => {
        if (!active) return
        mounted.set(actions, parent)
        return () => {
            mounted.delete(actions)
        }
    }, [actions, parent, active])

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
    // Remounting a form or action doesn't make the last write safe to repeat.
    // Scope page-owned blocks by dialog so siblings can reuse local keys.
    const [blocks, update] = useState(
        () => new Map<string, { message?: string }>(),
    )
    const targets = useMemo<Targets>(() => {
        const path = (key: string) => `${owner}:${key}`
        return {
            actions,
            forms,
            primarySubmitters,
            getBlock: (key) =>
                surrounding ? surrounding.getBlock(path(key)) : blocks.get(key),
            block: (key, message) =>
                surrounding
                    ? surrounding.block(path(key), message)
                    : update((current) =>
                          new Map(current).set(key, { message }),
                      ),
        }
    }, [actions, forms, primarySubmitters, blocks, surrounding, owner])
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
