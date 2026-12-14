import { createContext, type ReactNode, useContext, useState } from 'react'

import type { ActionProps } from '../core/contract'
import { ActionNotifications } from './action-effects'

export type Submitter = Pick<ActionProps, 'arguments' | 'createAnother'>

// `requestSubmit()` dispatches synchronously, even for a footer outside the form.
export const submitters = new WeakMap<HTMLFormElement, Submitter>()

interface Targets {
    forms: Map<string, HTMLFormElement>
    primarySubmitters: Map<string, HTMLElement>
    saved: Set<string>
    setSaved: (key: string, saved: boolean) => void
}

export const FormTargetsContext = createContext<Targets | null>(null)

export function FormTargets({ children }: { children: ReactNode }) {
    const parent = useContext(FormTargetsContext)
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
    return (
        <FormTargetsContext.Provider
            value={{ forms, primarySubmitters, saved, setSaved }}
        >
            {parent ? (
                children
            ) : (
                <ActionNotifications>{children}</ActionNotifications>
            )}
        </FormTargetsContext.Provider>
    )
}
