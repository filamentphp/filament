/** A method call the server refused or failed, with its HTTP `status`. */
export class MethodError extends Error {
    readonly status: number
    /** The operation was refused, but the edited record is still available. */
    readonly operationRefused: boolean

    constructor(message: string, status: number, operationRefused = false) {
        super(message)
        this.status = status
        this.operationRefused = operationRefused
    }
}
