import {
    createContext,
    type ContextType,
    useCallback,
    useContext,
    useLayoutEffect,
    useState,
    type ReactNode,
} from 'react'
import { createPortal } from 'react-dom'

import type { SchemaComponent, SchemaComponentProps } from '../core/contract'
import { ButtonScopeContext } from './action'
import { useFieldState } from './form'
import { GridItemContext } from './grid'
import { OperationScopeContext } from './operation-scope'
import { Schema } from './schema'

interface FooterTarget {
    element: HTMLElement
    cell: ContextType<typeof GridItemContext>
}

interface FooterTargets {
    places: Map<string, FooterTarget>
    register: (key: string, target: FooterTarget | null) => void
    busy: boolean
}

export const FooterContext = createContext<FooterTargets | null>(null)

export function FooterTargets({
    children,
    busy,
}: {
    children: ReactNode
    busy: boolean
}) {
    const [places, setPlaces] = useState(() => new Map<string, FooterTarget>())
    const register = useCallback((key: string, target: FooterTarget | null) => {
        setPlaces((current) => {
            const next = new Map(current)
            if (target) next.set(key, target)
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
    const cell = useContext(GridItemContext)
    const target = useCallback(
        (element: HTMLElement | null) =>
            register?.(action, element && { element, cell }),
        [action, register, cell],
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
    const values = useFieldState()?.shownValues
    useLayoutEffect(() => {
        if (!targets || !values) return
        for (const action of actions) {
            if (action.key && !action.hidden)
                targets.places
                    .get(action.key)
                    ?.cell?.update({ placement: action, values })
        }
    }, [targets, actions, values])
    if (!targets) return null
    return (
        <OperationScopeContext.Provider value={{ busy: targets.busy }}>
            <ButtonScopeContext.Provider value={{ footerForm: form }}>
                {actions.map((action) => {
                    const target = action.key && targets.places.get(action.key)
                    return target
                        ? createPortal(
                              <Schema schema={[action]} />,
                              target.element,
                              action.key,
                          )
                        : null
                })}
            </ButtonScopeContext.Provider>
        </OperationScopeContext.Provider>
    )
}
