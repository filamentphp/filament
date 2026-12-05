import { createContext, useContext, useEffect, useRef } from 'react'

import type { FormValue } from '../core/contract'
import { FormContext, useFormContext } from './form'

/** The page's `methodsUrl`, which runs its components' methods. */
export const MethodsUrlContext = createContext<string | null>(null)

/** The CSRF token that the server sets in the `XSRF-TOKEN` cookie, as Inertia sends it. */
function xsrfToken(): string | undefined {
    const cookie = document.cookie
        .split('; ')
        .find((entry) => entry.startsWith('XSRF-TOKEN='))

    return cookie && decodeURIComponent(cookie.slice('XSRF-TOKEN='.length))
}

/** What the server sends back from a method. */
interface MethodResponse<Result> {
    result: Result
    /** The values the method changed in the form around the component. */
    state?: Record<string, FormValue>
}

/**
 * Runs a method of the component `key` on the server. It posts the values of
 * the form around the component instead of putting them in the URL, where
 * logs would keep them. Methods don't render the page again.
 */
async function callMethod<Result>(
    methodsUrl: string | null,
    body: {
        component: string
        method: string
        arguments: Record<string, unknown>
        state: Record<string, FormValue>
    },
    signal: AbortSignal,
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
        throw new Error(
            `Filament couldn't run the method \`${body.method}\`: ${response.status}`,
        )
    }

    return (await response.json()) as MethodResponse<Result>
}

/**
 * Returns a function that runs a method of the component `key` on the server
 * with the values of the form around it, and resolves to its result. The form
 * sets each value the method changed that the user hasn't changed since.
 */
export function useComponentMethod(key: string) {
    const methodsUrl = useContext(MethodsUrlContext)
    const form = useContext(FormContext)

    return async <Result,>(
        method: string,
        args: Record<string, unknown>,
        signal: AbortSignal,
    ): Promise<Result> => {
        const sent = form?.currentValues() ?? {}
        const response = await callMethod<Result>(
            methodsUrl,
            {
                component: form ? `${form.schemaKey}.${key}` : key,
                method,
                arguments: args,
                state: sent,
            },
            signal,
        )

        if (form && response.state) {
            form.applyChanges(sent, response.state)
        }

        return response.result
    }
}

/**
 * Returns a function for the field `name` to call each time the user changes
 * it. With `enabled`, it runs the field's `afterStateUpdated` method once the
 * user pauses, and sets the values it changed that the user hasn't changed
 * again since. A newer change cancels a call that hasn't finished.
 */
export function useAfterStateUpdated(name: string, enabled: boolean) {
    const methodsUrl = useContext(MethodsUrlContext)
    const form = useFormContext()
    const timer = useRef<ReturnType<typeof setTimeout>>(undefined)
    const controller = useRef<AbortController>(undefined)

    useEffect(
        () => () => {
            clearTimeout(timer.current)
            controller.current?.abort()
        },
        [],
    )

    return () => {
        if (!enabled) {
            return
        }

        clearTimeout(timer.current)
        controller.current?.abort()

        timer.current = setTimeout(() => {
            const sent = form.currentValues()
            const current = new AbortController()
            controller.current = current

            callMethod<null>(
                methodsUrl,
                {
                    component: `${form.schemaKey}.${name}`,
                    method: 'afterStateUpdated',
                    arguments: {},
                    state: sent,
                },
                current.signal,
            ).then(
                (response) => {
                    if (response.state) {
                        form.applyChanges(sent, response.state)
                    }
                },
                // The field keeps working without the hook's changes.
                () => {},
            )
        }, 300)
    }
}
