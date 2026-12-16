import { createContext } from 'react'

import type { ActionReplacement, SurfaceResponse } from '../core/contract'
import type { FormTransport } from './form'

export interface SurfaceActivity {
    readonly applyForm: string | null
    readonly closing: boolean
    beginWrite: () => () => void
    beginSubmit: (formKey: string | null) => () => void
    isBusy: () => boolean
    unavailable: () => void
    dirty: (owner: object, check: (() => boolean) | null) => void
    close: () => boolean
    childOpened: () => void
    cancellation: (
        target: string | true,
    ) => ((replacement?: ActionReplacement) => void) | undefined
    submit: (submitArguments?: Record<string, unknown>) => Promise<void>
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
