import type { MethodResponse } from '../core/contract'

/** A method call the server refused or failed, with its HTTP `status`. */
export class MethodError extends Error {
    readonly status: number
    readonly csrfTokenMismatch: boolean
    /** The operation was refused, but the edited record is still available. */
    readonly operationRefused: boolean
    readonly recordUnavailable: boolean
    readonly redirected: boolean
    readonly errors?: MethodResponse['errors']
    readonly displayMessage?: string

    constructor(
        message: string,
        status: number,
        options: {
            csrfTokenMismatch?: boolean
            operationRefused?: boolean
            recordUnavailable?: boolean
            redirected?: boolean
            errors?: MethodResponse['errors']
            displayMessage?: string
        } = {},
    ) {
        super(message)
        this.status = status
        this.csrfTokenMismatch =
            status === 419 || (options.csrfTokenMismatch ?? false)
        this.operationRefused = options.operationRefused ?? false
        this.recordUnavailable = options.recordUnavailable ?? false
        this.redirected = options.redirected ?? false
        this.errors = options.errors
        this.displayMessage = options.displayMessage
    }
}

/** An unrecognized outcome must never fall through to implicit success. */
export function isMethodResponse(
    response: MethodResponse | null,
): response is MethodResponse {
    if (!response || !Object.hasOwn(response, 'result')) return false
    if (response.outcome === 'accepted')
        return (
            typeof response.requestId === 'string' &&
            !!response.requestId.trim()
        )
    return (
        response.outcome === undefined ||
        ['halt', 'cancel', 'failure', 'partialSuccess', 'unknown'].includes(
            response.outcome,
        )
    )
}

/** An HTTP error after dispatch cannot always tell us whether a write committed. */
export function unconfirmed(error: unknown) {
    return (
        error instanceof MethodError &&
        (error.status === 0 || error.status === 408 || error.status >= 500)
    )
}

export const unknownOutcome = {
    result: null,
    outcome: 'unknown',
    message:
        "We couldn't confirm what happened. Check the result before making more changes.",
} as const

/** Whether a refused write means the shown data is out of date. */
export function needsRefresh(error: unknown) {
    return (
        error instanceof MethodError &&
        (error.redirected ||
            [401, 403, 404, 409, 410, 419].includes(error.status))
    )
}
