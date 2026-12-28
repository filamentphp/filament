import { createContext, useCallback, useState } from 'react'

interface ActionPosition {
    first: boolean
    last: boolean
    usesFormActions: boolean
    customSubmit: boolean
    customCancel: boolean
}

interface FormActions {
    form?: string | null
    position?: ActionPosition
    register: (id: string, position: ActionPosition) => () => void
    target: HTMLDivElement | null
}

export const FormActionsContext = createContext<FormActions | null>(null)

/** A form or dialog keeps its own submit buttons and places navigation alongside them. */
export function useFormActions(form?: string | null) {
    const [positions] = useState(() => new Map<string, ActionPosition>())
    const [position, setPosition] = useState<ActionPosition>()
    const [target, setTarget] = useState<HTMLDivElement | null>(null)
    const register = useCallback(
        (id: string, next: ActionPosition) => {
            const update = () => {
                const active = [...positions.values()]
                setPosition(
                    active.find((item) => item.usesFormActions) ??
                        active.find((item) => item.customSubmit) ??
                        active[0],
                )
            }
            positions.set(id, next)
            update()
            return () => {
                positions.delete(id)
                update()
            }
        },
        [positions],
    )

    return {
        context: { form, position, register, target },
        navigation: position?.usesFormActions && (
            <div className="fi-sc-action-navigation" ref={setTarget} />
        ),
    }
}
