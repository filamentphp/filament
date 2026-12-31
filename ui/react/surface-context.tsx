import { createContext } from 'react'

import type { ActionReplacement, SurfaceResponse } from '../core/contract'
import type { FormTransport } from './form'

export interface ModalActions {
    readonly applyForm: string | null
    close: () => boolean
    submit: (submitArguments?: Record<string, unknown>) => Promise<void>
}

export interface SurfaceActivity extends ModalActions {
    readonly closing: boolean
    beginWrite: () => () => void
    beginSubmit: (formKey: string | null) => () => void
    isBusy: () => boolean
    unavailable: () => void
    dirty: (owner: object, check: (() => boolean) | null) => void
    childOpened: () => void
    cancellation: (
        target: string | true,
    ) => ((replacement?: ActionReplacement) => void) | undefined
    completed: (
        formKey: string,
        response: SurfaceResponse,
        repeat?: boolean,
    ) => void
}

export const SurfaceActivityContext = createContext<SurfaceActivity | null>(
    null,
)
export const MethodTransportContext = createContext<FormTransport | null>(null)
export const RefreshScopeContext = createContext<string | null>(null)
// Actions inside a table refresh that table through its own transport. Row
// actions know their record, so a `tableActionRecord` link can open them. An
// action in a dialog opened from the table has another surface activity.
export const TableScopeContext = createContext<{
    recordKey?: string
    activity: SurfaceActivity | null
} | null>(null)
