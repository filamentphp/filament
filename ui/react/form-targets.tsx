import { createContext, type ReactNode, useState } from 'react'

interface Targets {
    forms: Map<string, HTMLFormElement>
    saved: Set<string>
    setSaved: (key: string, saved: boolean) => void
}

export const FormTargetsContext = createContext<Targets | null>(null)

export function FormTargets({ children }: { children: ReactNode }) {
    const [forms] = useState(() => new Map<string, HTMLFormElement>())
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
        <FormTargetsContext.Provider value={{ forms, saved, setSaved }}>
            {children}
        </FormTargetsContext.Provider>
    )
}
