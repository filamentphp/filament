/** A method call the server refused or failed, with its HTTP `status`. */
export class MethodError extends Error {
    readonly status: number

    constructor(message: string, status: number) {
        super(message)
        this.status = status
    }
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
