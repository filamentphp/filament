import { createContext } from 'react'

import type { SurfaceResponse } from '../core/contract'
import type { FormTransport } from './form'

export interface SurfaceActivity {
    readonly applyForm: string | null
    beginWrite: () => () => void
    beginSubmit: (guardParent?: boolean) => () => void
    isBusy: () => boolean
    dirty: (owner: object, check: (() => boolean) | null) => void
    close: () => boolean
    childOpened: () => void
    cancellation: (target: string | true) => (() => void) | undefined
    submit: (submitArguments?: Record<string, unknown>) => Promise<void>
    completed: (response: SurfaceResponse, repeat?: boolean) => void
}

export const SurfaceActivityContext = createContext<SurfaceActivity | null>(
    null,
)
export const MethodTransportContext = createContext<FormTransport | null>(null)
