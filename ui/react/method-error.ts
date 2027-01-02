import type { MethodResponse } from '../core/contract'
import { translate, type Translate } from '../core/translations'

/** A method call the server refused or failed, with its HTTP `status`. */
export class MethodError extends Error {
    readonly status: number
    readonly csrfTokenMismatch: boolean
    /** The operation was refused, but the edited record is still available. */
    readonly operationRefused: boolean
    readonly recordUnavailable: boolean
    readonly redirected: boolean
    /** The page's assets are out of date and it didn't reload, so its content is still there to show. */
    readonly staleAssets: boolean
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
            staleAssets?: boolean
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
        this.staleAssets = options.staleAssets ?? false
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

export function unknownOutcome(t: Translate = translate) {
    return {
        result: null,
        outcome: 'unknown',
        message: t('filament-actions::feedback.unknown'),
    } as const
}

/** Whether a refused write means the shown data is out of date. */
export function needsRefresh(error: unknown) {
    return (
        error instanceof MethodError &&
        !error.staleAssets &&
        (error.redirected ||
            [401, 403, 404, 409, 410, 419].includes(error.status))
    )
}
