import {
    createContext,
    useCallback,
    useContext,
    useState,
    type ReactNode,
} from 'react'
import { createPortal } from 'react-dom'

import type { SchemaComponent, SchemaComponentProps } from '../core/contract'
import { ButtonScopeContext } from './action'
import { OperationScopeContext } from './operation-scope'
import { Schema } from './schema'

interface FooterTargets {
    places: Map<string, HTMLElement>
    register: (key: string, element: HTMLElement | null) => void
    busy: boolean
}

const FooterContext = createContext<FooterTargets | null>(null)

export function FooterTargets({
    children,
    busy,
}: {
    children: ReactNode
    busy: boolean
}) {
    const [places, setPlaces] = useState(() => new Map<string, HTMLElement>())
    const register = useCallback((key: string, element: HTMLElement | null) => {
        setPlaces((current) => {
            const next = new Map(current)
            if (element) next.set(key, element)
            else next.delete(key)
            return next
        })
    }, [])
    return (
        <FooterContext.Provider value={{ places, register, busy }}>
            {children}
        </FooterContext.Provider>
    )
}

export function FooterAction({
    action,
}: SchemaComponentProps['footer-action']) {
    const register = useContext(FooterContext)?.register
    const target = useCallback(
        (element: HTMLElement | null) => register?.(action, element),
        [action, register],
    )
    return <div className="fi-modal-footer-action" ref={target} />
}

// Only the DOM position changes. The form keeps ownership of expressions,
// validation, queued writes and any nested surfaces opened from the footer.
export function FormFooter({
    actions,
    form,
}: {
    actions: SchemaComponent[]
    form: string
}) {
    const targets = useContext(FooterContext)
    if (!targets) return null
    return (
        <OperationScopeContext.Provider value={{ busy: targets.busy }}>
            <ButtonScopeContext.Provider value={{ footerForm: form }}>
                {actions.map((action) => {
                    const target = action.key && targets.places.get(action.key)
                    return target
                        ? createPortal(
                              <Schema schema={[action]} />,
                              target,
                              action.key,
                          )
                        : null
                })}
            </ButtonScopeContext.Provider>
        </OperationScopeContext.Provider>
    )
}
