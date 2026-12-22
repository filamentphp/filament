import type { MethodResponse, RefreshResult } from '../core/contract'
import { MethodError } from './method-error'

interface RefreshRead {
    component: string
    send: (components: string[], signal: AbortSignal) => Promise<MethodResponse>
    signal: AbortSignal
    resolve: (response: MethodResponse) => void
    reject: (error: unknown) => void
    cancel: () => void
    release: () => void
}

const queued = new Map<unknown, RefreshRead[]>()
let sequence = 0

const waiting = new Set<() => void>()
let activeReads = 0

export async function independentRead<Result>(
    send: (signal: AbortSignal) => Promise<Result>,
    signal: AbortSignal,
) {
    signal.throwIfAborted()
    if (activeReads < 4) activeReads++
    else {
        await new Promise<void>((resolve, reject) => {
            const cancel = () => {
                waiting.delete(start)
                reject(signal.reason)
            }
            const start = () => {
                waiting.delete(start)
                signal.removeEventListener('abort', cancel)
                resolve()
            }
            waiting.add(start)
            signal.addEventListener('abort', cancel, { once: true })
        })
    }

    try {
        signal.throwIfAborted()
        return await send(AbortSignal.any([signal, AbortSignal.timeout(15000)]))
    } finally {
        const next = waiting.values().next().value
        if (next) next()
        else activeReads--
    }
}

export function nextRefreshSequence() {
    return ++sequence
}

export function queueRefresh(
    scope: unknown,
    component: string,
    send: RefreshRead['send'],
    signal: AbortSignal,
): Promise<MethodResponse> {
    signal.throwIfAborted()
    return new Promise((resolve, reject) => {
        let batch = queued.get(scope)
        if (!batch) {
            batch = []
            queued.set(scope, batch)
            const pending = batch
            setTimeout(() => {
                queued.delete(scope)
                const active = pending.filter((read) => !read.signal.aborted)
                for (let index = 0; index < active.length; index += 50)
                    void refreshBatch(active.slice(index, index + 50))
            }, 5)
        }
        const read: RefreshRead = {
            component,
            send,
            signal,
            resolve,
            reject,
            cancel: () => {},
            release: () => signal.removeEventListener('abort', abort),
        }
        const abort = () => {
            read.cancel()
            reject(signal.reason)
        }
        signal.addEventListener('abort', abort, { once: true })
        batch.push(read)
    })
}

async function refreshBatch(reads: RefreshRead[]) {
    const active = new Set(reads)
    const controller = new AbortController()
    for (const read of reads)
        read.cancel = () => {
            active.delete(read)
            if (!active.size) controller.abort()
        }
    const components = [...new Set(reads.map((read) => read.component))]
    try {
        const response = await reads[0].send(components, controller.signal)
        if (components.length === 1) {
            for (const read of active) read.resolve(response)
            return
        }
        const results = response.result as RefreshResult[]
        if (!Array.isArray(results))
            throw new MethodError('The refresh response was incomplete.', 0)
        for (const read of active) {
            const result = results.find(
                (result) => result?.component === read.component,
            )
            if (
                !result ||
                !Number.isInteger(result.status) ||
                result.status < 200 ||
                result.status > 599
            ) {
                read.reject(
                    new MethodError('The refresh response was incomplete.', 0),
                )
            } else if (result.status >= 300) {
                read.reject(
                    new MethodError(
                        'The server refused the refresh.',
                        result.status,
                        { redirected: result.status < 400 },
                    ),
                )
            } else {
                read.resolve({ result: result.result })
            }
        }
    } catch (error) {
        for (const read of active) read.reject(error)
    } finally {
        for (const read of reads) read.release()
    }
}

export function poll(
    interval: number,
    refresh: () => Promise<void>,
    visible: () => boolean,
    signal: AbortSignal,
) {
    let timer: ReturnType<typeof setTimeout>
    let pending = false

    async function tick() {
        if (signal.aborted || pending) return
        clearTimeout(timer)
        pending = true
        try {
            if (!document.hidden && navigator.onLine && visible())
                await refresh()
        } finally {
            pending = false
            if (!signal.aborted) timer = setTimeout(tick, interval)
        }
    }

    timer = setTimeout(tick, interval)
    document.addEventListener('visibilitychange', tick, { signal })
    window.addEventListener('online', tick, { signal })
    signal.addEventListener('abort', () => clearTimeout(timer), { once: true })

    return tick
}
