import {
    type ComponentProps,
    createContext,
    useCallback,
    useContext,
    useImperativeHandle,
    useLayoutEffect,
    useRef,
} from 'react'

import { useDisclosureReveal } from './disclosure'

export const PanelActiveContext = createContext(true)

interface SchemaPanelProps extends ComponentProps<'div'> {
    active: boolean
    onReveal: () => void
}

/** Keeps inactive fields mounted and opens their panel before validation moves focus. */
export function SchemaPanel({
    active,
    onReveal,
    ref,
    ...props
}: SchemaPanelProps) {
    const parentActive = useContext(PanelActiveContext)
    const element = useRef<HTMLDivElement>(null)
    useImperativeHandle(ref, () => element.current!, [])

    const { panel, completeReveal } = useDisclosureReveal(
        useCallback(() => {
            if (active) return false
            onReveal()
            return true
        }, [active, onReveal]),
    )
    useLayoutEffect(() => panel(element.current), [panel])
    useLayoutEffect(() => {
        if (active) completeReveal()
    }, [active, completeReveal])

    return (
        <PanelActiveContext.Provider value={parentActive && active}>
            <div
                {...props}
                ref={element}
                data-fi-schema-panel=""
                hidden={!active}
            />
        </PanelActiveContext.Provider>
    )
}
