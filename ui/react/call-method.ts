import { createContext } from 'react'

import type { FormValue, MethodResponse } from '../core/contract'

/** The page's `methodsUrl`, which runs its components' methods. */
export const MethodsUrlContext = createContext<string | null>(null)

/** The CSRF token that the server sets in the `XSRF-TOKEN` cookie, as Inertia sends it. */
function xsrfToken(): string | undefined {
    const cookie = document.cookie
        .split('; ')
        .find((entry) => entry.startsWith('XSRF-TOKEN='))

    return cookie && decodeURIComponent(cookie.slice('XSRF-TOKEN='.length))
}

/** A method call the server refused or failed, with its HTTP `status`. */
export class MethodError extends Error {
    readonly status: number

    constructor(message: string, status: number) {
        super(message)
        this.status = status
    }
}

/**
 * Runs a component's method on the server. It posts the values of the form
 * around the component instead of putting them in the URL, where logs would
 * keep them. `afterStateUpdated` sends the changed fields, whose hooks run,
 * and renders the form again.
 */
export async function callMethod<Result>(
    methodsUrl: string | null,
    body: {
        component: string
        method: string
        arguments: Record<string, unknown>
        state: Record<string, FormValue>
        /** The fields changed since the last request, whose hooks run. */
        updated?: string[]
        /** The value of each field in `updated` when the server last saw it. */
        old?: Record<string, FormValue>
    },
    signal?: AbortSignal,
): Promise<MethodResponse<Result>> {
    if (methodsUrl === null) {
        throw new Error('Filament components with methods must be on a page.')
    }

    const token = xsrfToken()
    const response = await fetch(methodsUrl, {
        method: 'POST',
        signal,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            ...(token && { 'X-XSRF-TOKEN': token }),
        },
        body: JSON.stringify(body),
    })

    if (!response.ok) {
        throw new MethodError(
            `Filament couldn't run the method \`${body.method}\`: ${response.status}`,
            response.status,
        )
    }

    return (await response.json()) as MethodResponse<Result>
}
