/** A method call the server refused or failed, with its HTTP `status`. */
export class MethodError extends Error {
    readonly status: number

    constructor(message: string, status: number) {
        super(message)
        this.status = status
    }
}
