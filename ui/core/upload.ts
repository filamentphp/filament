import type {
    FormValue,
    MultipartUploadTicket,
    UploadDestination,
    UploadFile,
} from './contract'
import { xsrfToken } from './xsrf'

export type MediaKind = 'image' | 'audio' | 'video'

export function mediaKind(type: string): MediaKind | undefined {
    if (
        /^image\/(avif|bmp|gif|jpeg|png|webp|x-icon|vnd\.microsoft\.icon)$/.test(
            type,
        )
    )
        return 'image'
    if (type.startsWith('video/')) return 'video'
    if (type.startsWith('audio/')) return 'audio'
}

/** An upload request failed. `status` is zero when no response arrived. */
export class UploadError extends Error {
    readonly status: number
    readonly csrfTokenMismatch: boolean
    /** Seconds until the panel allows another request after throttling. */
    readonly retryAfter?: number

    constructor(
        status: number,
        options: { retryAfter?: number; csrfTokenMismatch?: boolean } = {},
    ) {
        super(`Filament couldn't complete the upload request: ${status}`)
        this.status = status
        this.csrfTokenMismatch =
            status === 419 || (options.csrfTokenMismatch ?? false)
        this.retryAfter = options.retryAfter
    }
}

export interface UploadTarget {
    methodsUrl: string | null
    component: string
    form?: string
    state: () => Record<string, FormValue> | undefined
}

/** Requests fresh metadata for a temporary or existing reference. */
export async function resolveUpload(
    target: UploadTarget,
    reference: string,
    signal: AbortSignal,
): Promise<UploadFile> {
    const response = await post(target, { reference }, signal, 'metadata')
    return readFile(response, reference)
}

function parseUrl(value: string) {
    try {
        return new URL(value, document.baseURI)
    } catch {
        return null
    }
}

function isFile(
    value: Partial<UploadFile> | null,
    input: File | string,
): value is UploadFile {
    return (
        typeof value?.reference === 'string' &&
        (typeof input === 'string'
            ? value.reference === input
            : value.reference.startsWith('tmp:') &&
              value.reference.length > 4 &&
              value.size === input.size) &&
        typeof value.mimeType === 'string' &&
        value.mimeType.length > 0 &&
        typeof value.size === 'number' &&
        Number.isSafeInteger(value.size) &&
        value.size >= 0 &&
        [
            value.thumbnailUrl,
            value.previewUrl,
            value.openUrl,
            value.downloadUrl,
        ].every((url) => {
            if (url === undefined) return true
            if (typeof url !== 'string' || !url.trim()) return false
            const parsed = parseUrl(url)
            return parsed?.protocol === 'https:' || parsed?.protocol === 'http:'
        })
    )
}

function isDestination(
    value: Partial<UploadDestination> | null,
): value is UploadDestination {
    if (typeof value?.url !== 'string') return false
    const destination = parseUrl(value.url)
    return (
        destination?.protocol === 'https:' &&
        destination.origin !== location.origin &&
        !destination.username &&
        !destination.password &&
        !!value.headers &&
        typeof value.headers === 'object' &&
        !Array.isArray(value.headers) &&
        Object.entries(value.headers).every(
            ([name, header]) =>
                /^(content-type|content-md5|x-amz-[a-z0-9-]+)$/i.test(name) &&
                typeof header === 'string',
        )
    )
}

function readTicket(response: XMLHttpRequest): string {
    const value: Partial<MultipartUploadTicket> | null = response.response
    if (
        response.status !== 200 ||
        typeof value?.ticket !== 'string' ||
        !value.ticket.trim()
    ) {
        throw new UploadError(response.status)
    }
    return value.ticket
}

type Progress = (loaded: number, total: number) => void

async function put(
    signed: XMLHttpRequest,
    input: Blob,
    signal: AbortSignal,
    progress: Progress,
    multipart = false,
) {
    const destination: Partial<UploadDestination> | null = signed.response
    if (signed.status !== 200 || !isDestination(destination)) {
        throw new UploadError(signed.status)
    }
    await send(
        'PUT',
        destination.url,
        destination.headers,
        input,
        signal,
        progress,
        multipart,
    )
}

function readFile(response: XMLHttpRequest, input: File | string) {
    const file: Partial<UploadFile> | null = response.response
    if (
        response.status !== (typeof input === 'string' ? 200 : 201) ||
        !isFile(file, input)
    ) {
        throw new UploadError(response.status)
    }

    return file
}

interface MultipartSession {
    ticket: string
    initialState: ReturnType<UploadTarget['state']>
    expires: number
    completed: Set<number>
}

/** One selection, including retries. A replacement always gets a new transfer. */
export class UploadTransfer {
    private controller = new AbortController()
    readonly signal = this.controller.signal
    private session?: MultipartSession

    constructor(
        private target: UploadTarget,
        private direct: boolean,
        /** The S3 multipart part size in kilobytes. */
        private chunkSize?: number | null,
    ) {}

    abort() {
        this.controller.abort()
        this.abandon()
    }

    private abandon() {
        if (!this.session) return
        const { ticket, initialState } = this.session
        this.session = undefined
        // The current draft may no longer contain the row that started this upload.
        void post(
            { ...this.target, state: () => initialState },
            { ticket },
            AbortSignal.timeout(10000),
            'abort',
        ).catch(() => {})
    }

    async upload(file: File, progress: (percentage: number) => void) {
        const { signal, chunkSize, target } = this
        const report: Progress = (loaded, total) =>
            progress(Math.floor((100 * loaded) / total))
        if (!this.direct) {
            return readFile(
                await post(target, file, signal, 'upload', report),
                file,
            )
        }

        if (chunkSize != null) {
            if (
                !Number.isSafeInteger(chunkSize) ||
                chunkSize < 5 * 1024 ||
                chunkSize > 5 * 1024 ** 2
            ) {
                throw new UploadError(422)
            }
            const chunkBytes = chunkSize * 1024
            if (file.size > chunkBytes) {
                return this.multipart(file, chunkBytes, report)
            }
        }

        const signed = await post(target, { size: file.size }, signal, 'sign')
        const ticket = readTicket(signed)
        await put(signed, file, signal, report)
        return readFile(await post(target, { ticket }, signal, 'finish'), file)
    }

    private async multipart(
        file: File,
        chunkBytes: number,
        progress: Progress,
    ) {
        const count = Math.ceil(file.size / chunkBytes)
        if (count > 1000) throw new UploadError(413)

        const { signal } = this
        if (!this.session || this.session.expires <= Date.now()) {
            const expires = Date.now() + 60 * 60 * 1000
            const initialState = this.target.state()
            const started = await post(
                { ...this.target, state: () => initialState },
                { size: file.size },
                signal,
                'start',
            )
            this.session = {
                ticket: readTicket(started),
                initialState,
                expires,
                completed: new Set(),
            }
            if (signal.aborted) this.abandon()
            signal.throwIfAborted()
        }

        const { ticket } = this.session
        try {
            await this.uploadParts(file, chunkBytes, this.session, progress)
            const response = await post(
                this.target,
                { ticket },
                signal,
                'complete',
            )
            const result = readFile(response, file)
            this.session = undefined
            return result
        } catch (error) {
            if (error instanceof UploadError) {
                // A missing or expired upload needs a fresh start on the next retry.
                if (error.status === 404 || error.status === 410)
                    this.session = undefined
                // Validation may have consumed the upload or rejected its parts.
                if (error.status === 422) this.abandon()
            }
            throw error
        }
    }

    private async uploadParts(
        file: File,
        chunkBytes: number,
        { ticket, completed }: MultipartSession,
        progress: Progress,
    ) {
        const { signal } = this
        const pending: number[] = []
        let sent = 0
        for (let offset = 0; offset < file.size; offset += chunkBytes) {
            const partNumber = offset / chunkBytes + 1
            if (completed.has(partNumber)) {
                sent += Math.min(chunkBytes, file.size - offset)
            } else pending.push(partNumber)
        }
        progress(sent, file.size)

        // Stop assigning work on failure, but let concurrent PUTs settle before
        // exposing retry so a late success can't race a second PUT of that part.
        let next = 0
        let failure: unknown
        const worker = async () => {
            while (!failure && next < pending.length) {
                const partNumber = pending[next++]
                const offset = (partNumber - 1) * chunkBytes
                const part = file.slice(offset, offset + chunkBytes)
                let loaded = 0
                const report = (bytes: number) => {
                    sent += bytes - loaded
                    loaded = bytes
                    progress(sent, file.size)
                }

                try {
                    const signed = await post(
                        this.target,
                        { ticket, partNumber },
                        signal,
                        'sign-part',
                    )
                    await put(signed, part, signal, report, true)
                    signal.throwIfAborted()
                    completed.add(partNumber)
                    report(part.size)
                } catch (error) {
                    failure ??= error
                }
            }
        }
        await Promise.all(
            Array.from({ length: Math.min(3, pending.length) }, worker),
        )
        signal.throwIfAborted()
        if (failure) throw failure
    }
}

async function post(
    { methodsUrl, component, form, state }: UploadTarget,
    body:
        | File
        | { reference: string }
        | { size: number }
        | { ticket: string; partNumber?: number },
    signal: AbortSignal,
    operation:
        | 'upload'
        | 'metadata'
        | 'sign'
        | 'finish'
        | 'start'
        | 'sign-part'
        | 'complete'
        | 'abort',
    progress?: Progress,
) {
    const endpoint = methodsUrl && parseUrl(methodsUrl)
    if (
        !component ||
        !endpoint ||
        endpoint.origin !== location.origin ||
        endpoint.protocol !== location.protocol
    )
        throw new UploadError(0)

    const headers: Record<string, string> = {
        Accept: 'application/json',
        'X-Filament-Upload': operation,
    }
    const token = xsrfToken()
    if (token) headers['X-XSRF-TOKEN'] = token

    if (body instanceof File) {
        const data = new FormData()
        data.append('component', component)
        if (form) data.append('form', form)
        const values = state()
        if (values) data.append('state', JSON.stringify(values))
        data.append('file', body)
        return send('POST', endpoint.href, headers, data, signal, progress)
    }

    headers['Content-Type'] = 'application/json'
    return send(
        'POST',
        endpoint.href,
        headers,
        JSON.stringify({ component, form, state: state(), ...body }),
        signal,
        progress,
        // Completion can take minutes while the host checks the assembled object.
        operation === 'start' || operation === 'sign-part',
    )
}

// Fetch doesn't report progress while sending the request body.
function send(
    method: 'POST' | 'PUT',
    url: string,
    headers: Record<string, string>,
    body: string | FormData | Blob,
    signal: AbortSignal,
    progress?: Progress,
    multipart = false,
): Promise<XMLHttpRequest> {
    return new Promise((resolve, reject) => {
        signal.throwIfAborted()
        const request = new XMLHttpRequest()
        request.open(method, url)
        if (method === 'POST') request.responseType = 'json'
        for (const [name, value] of Object.entries(headers)) {
            request.setRequestHeader(name, value)
        }

        const abort = () => request.abort()
        // Bound stalled workers without imposing a total time limit on large PUTs.
        let timeout: number | undefined
        function resetTimeout() {
            if (!multipart) return
            window.clearTimeout(timeout)
            timeout = window.setTimeout(abort, 60_000)
        }
        request.onabort = () => reject(signal.reason ?? new UploadError(0))
        request.onerror = () => reject(new UploadError(request.status))
        request.onload = () => {
            if (
                method === 'POST' &&
                parseUrl(request.responseURL)?.origin !== location.origin
            ) {
                reject(new UploadError(0))
            } else if (method === 'POST' && request.status === 429) {
                const delay = request.getResponseHeader('Retry-After')
                reject(
                    new UploadError(429, {
                        retryAfter:
                            delay && /^\d+$/.test(delay)
                                ? Number(delay)
                                : undefined,
                    }),
                )
            } else if (request.status < 200 || request.status >= 300) {
                reject(
                    new UploadError(request.status, {
                        csrfTokenMismatch:
                            method === 'POST' &&
                            request.status === 403 &&
                            request.getResponseHeader('X-CSRF-Error') ===
                                'token-mismatch',
                    }),
                )
            } else {
                resolve(request)
            }
        }
        request.onloadend = () => {
            window.clearTimeout(timeout)
            signal.removeEventListener('abort', abort)
        }
        request.onprogress = resetTimeout
        request.upload.onprogress = (event) => {
            resetTimeout()
            if (event.lengthComputable && event.total) {
                progress?.(event.loaded, event.total)
            }
        }
        request.send(body)
        signal.addEventListener('abort', abort)
        resetTimeout()
    })
}
