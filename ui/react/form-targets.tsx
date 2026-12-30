import {
    createContext,
    type ReactNode,
    type RefObject,
    useContext,
    useLayoutEffect,
    useMemo,
    useState,
} from 'react'

import type {
    ActionProps,
    ActionReplacement,
    SchemaComponent,
} from '../core/contract'
import { Notifications } from './notifications'

export interface Submitter extends Pick<
    ActionProps,
    'arguments' | 'resetFormAfterSubmit'
> {
    trigger?: HTMLElement | null
    setSubmitting: (submitting: boolean) => void
    retry?: {
        label: string
        target: () => HTMLElement | null
        reopen?: (trigger: HTMLElement) => boolean
    }
}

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

interface SubmissionBlock {
    message?: string
    completed?: boolean
    requestId?: string
}

// One action may have triggers in both the table header and footer.
class Dialogs {
    private triggers = new Map<string, Dialog[]>()

    get(key: string) {
        return this.triggers.get(key)?.at(-1)
    }

    register(key: string, dialog: Dialog) {
        const entries = this.triggers.get(key) ?? []
        entries.push(dialog)
        this.triggers.set(key, entries)
        return () => {
            entries.splice(entries.indexOf(dialog), 1)
            if (!entries.length) this.triggers.delete(key)
        }
    }
}

interface Targets {
    actions: {
        dialogs: Dialogs
        openedFromUrl: Set<string>
        version: number
        replace: (transition: Transition) => void
    }
    forms: Map<string, HTMLFormElement>
    refreshers: Map<string, (only?: string[]) => Promise<boolean>>
    /** Reloads each table on the page after a write outside it. */
    tables: Set<() => void>
    busyForms: Set<string>
    setFormBusy: (key: string, active: boolean) => void
    submitActions: Map<string, HTMLElement>
    schema?: SchemaComponent[]
    directPending: boolean
    setDirectPending: (pending: boolean) => void
    getBlock: (key: string) => SubmissionBlock | undefined
    block: (key: string, details?: SubmissionBlock) => void
}

export const FormTargetsContext = createContext<Targets | null>(null)

export function useFormTarget(
    key: string,
    element: RefObject<HTMLFormElement | null>,
) {
    const { forms } = useContext(FormTargetsContext)!

    useLayoutEffect(() => {
        const form = element.current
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

// Reserve the first declared submitter even when an expression hides it.
export function firstSubmitAction(
    schema: SchemaComponent[],
    form: string,
    currentForm?: SchemaComponent[],
): string | undefined {
    for (const node of schema) {
        if (node.hidden) continue
        if (
            node.key &&
            'submit' in node.props &&
            (node.props.submit === form ||
                (!currentForm && node.props.submit === true))
        )
            return node.key
        const child =
            node.key === form && currentForm
                ? firstSubmitAction(currentForm, form)
                : node.schema &&
                  firstSubmitAction(node.schema, form, currentForm)
        if (child) return child
    }
}

export function FormTargets({
    children,
    active = true,
    owner,
    schema,
}: {
    children: ReactNode
    active?: boolean
    owner?: string
    schema?: SchemaComponent[]
}) {
    const surrounding = useContext(FormTargetsContext)
    const parent = surrounding?.actions
    const [transition, replace] = useState<Transition | null>(null)
    const [actions] = useState(() => ({
        dialogs: new Dialogs(),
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
    const [refreshers] = useState<Targets['refreshers']>(() => new Map())
    // Dialogs share the page's tables, so saving in one refreshes the list behind it.
    const [tables] = useState(
        () => surrounding?.tables ?? new Set<() => void>(),
    )
    const [busyForms, updateBusyForms] = useState(() => new Set<string>())
    const [setFormBusy] = useState(() => (key: string, active: boolean) => {
        updateBusyForms((current) => {
            if (current.has(key) === active) return current
            const next = new Set(current)
            if (active) next.add(key)
            else next.delete(key)
            return next
        })
    })

    const [submitActions] = useState(() => new Map<string, HTMLElement>())
    const [directPending, setDirectPending] = useState(false)
    // Remounting a form or action doesn't make the last write safe to repeat.
    // Scope page-owned blocks by dialog so siblings can reuse local keys.
    const [blocks, update] = useState(() => new Map<string, SubmissionBlock>())
    const targets = useMemo<Targets>(() => {
        const path = (key: string) => `${owner}:${key}`
        return {
            actions,
            forms,
            refreshers,
            tables,
            busyForms,
            setFormBusy,
            submitActions,
            schema,
            directPending,
            setDirectPending,
            getBlock: (key) =>
                surrounding ? surrounding.getBlock(path(key)) : blocks.get(key),
            block: (key, details = {}) =>
                surrounding
                    ? surrounding.block(path(key), details)
                    : update((current) => new Map(current).set(key, details)),
        }
    }, [
        actions,
        forms,
        refreshers,
        tables,
        busyForms,
        setFormBusy,
        submitActions,
        directPending,
        blocks,
        surrounding,
        owner,
        schema,
    ])
    return (
        <FormTargetsContext.Provider value={targets}>
            {parent ? children : <Notifications>{children}</Notifications>}
        </FormTargetsContext.Provider>
    )
}
