import { createContext } from 'react'

import type { MethodResponse } from '../core/contract'
import type { MethodGuard } from './form-updates'

export interface OperationOptions {
    expectsItemChange: boolean
    confirmation?: { trigger: HTMLElement | null; closeAfterSubmit?: boolean }
}

export interface OperationScope {
    disabled?: boolean
    busy?: boolean
    arguments?: Record<string, unknown>
    lifetime?: string
    submissionScope?: string
    forComponent?: (component: string) => OperationScope
    beginSurface?: () => () => void
    isCurrent?: MethodGuard
    run?: (
        execute: () => Promise<MethodResponse>,
        component: string,
        options?: OperationOptions,
    ) => Promise<MethodResponse>
}

export const OperationScopeContext = createContext<OperationScope>({})

export function componentScope(scope: OperationScope, component: string) {
    return scope.forComponent
        ? { ...scope, ...scope.forComponent(component) }
        : scope
}

export function submissionBlockKey(address: string, scope: OperationScope) {
    return scope.submissionScope === undefined
        ? address
        : JSON.stringify([address, scope.submissionScope])
}

export function invocationArguments(
    configured: Record<string, unknown> = {},
    contextual: Record<string, unknown> = {},
): Record<string, unknown> {
    for (const name of Object.keys(configured)) {
        if (Object.hasOwn(contextual, name)) {
            throw new Error(`The argument \`${name}\` is configured twice.`)
        }
    }
    return { ...configured, ...contextual }
}
