import type { RealtimeSubscription, SchemaComponent } from '../core/contract'
import { callMethod } from './call-method'
import { MethodError, unconfirmed } from './method-error'
import { nextRefreshSequence, poll } from './poll'

interface Subscription {
    subscribed: boolean
    subscriptionPending: boolean
    bind(event: string, listener: () => void): void
    unbind(event: string, listener: () => void): void
}

interface Client {
    connection: {
        socket_id: string
        state: string
        bind?(event: string, listener: () => void): void
        unbind?(event: string, listener: () => void): void
    }
    subscribe(name: string): Subscription
    unsubscribe(name: string): void
    connect(): void
    disconnect(): void
}

interface Grant {
    auth: string
}

interface ChannelAuthorization {
    customHandler: (
        request: { channelName: string; socketId: string },
        respond: (error: Error | null, grant: Grant | null) => void,
    ) => void
}

export type Realtime = (channelAuthorization: ChannelAuthorization) => Client

interface Listener {
    authorize(
        socketId: string,
    ): Promise<{ result: Grant | null; sequence: number }>
    unavailable(sequence: number): void
}

const listeners = new Map<string, Set<Listener>>()
const rejectedSockets = new WeakMap<Subscription, string>()
let connect: Realtime | undefined
let client: Client | undefined

export function configureRealtime(factory?: Realtime) {
    if (connect !== factory && !listeners.size) client = undefined
    connect = factory
}

function denied(error: unknown) {
    return (
        error instanceof MethodError &&
        (error.redirected || [401, 403, 404, 410, 419].includes(error.status))
    )
}

const authorize: ChannelAuthorization['customHandler'] = async (
    { channelName, socketId },
    respond,
) => {
    const members = listeners.get(channelName)
    const current = () =>
        client?.connection.state === 'connected' &&
        client.connection.socket_id === socketId &&
        listeners.get(channelName) === members
    if (members) {
        for (const member of members) {
            let response
            try {
                response = await member.authorize(socketId)
            } catch {
                if (!current()) return
                continue
            }
            if (!current()) return
            if (!members.has(member)) continue
            if (response.result?.auth) return respond(null, response.result)
            if (response.result === null) member.unavailable(response.sequence)
        }
    }
    respond(new Error('Real-time updates unavailable.'), null)
}

export function subscribeToSubject(
    url: string | null,
    component: string,
    { channel, scope }: RealtimeSubscription,
    replace: (
        node: Exclude<SchemaComponent, { hidden: true }> | null,
        sequence: number,
    ) => void,
    rejoinIfAvailable: (sequence: number) => void,
    polling?: {
        interval: number
        visible: () => boolean
        read: (signal: AbortSignal) => Promise<SchemaComponent>
    },
) {
    const controller = new AbortController()
    let pending: Promise<void> | undefined
    let dirty = false
    let generation = 0

    async function read<Result>(method: string, socketId?: string) {
        const body = {
            component,
            method,
            arguments: { scope, socketId },
            state: {},
        }
        for (let delay = 1000; ; delay *= 2) {
            const sequence = nextRefreshSequence()
            try {
                const { result } = await callMethod<Result>(
                    url,
                    body,
                    AbortSignal.any([
                        controller.signal,
                        AbortSignal.timeout(15000),
                    ]),
                    'manual',
                )
                return { result, sequence }
            } catch (error) {
                if (denied(error)) return { result: null, sequence }
                if (
                    controller.signal.aborted ||
                    delay > 4000 ||
                    (error instanceof MethodError && !unconfirmed(error))
                )
                    throw error

                await new Promise((resolve) => setTimeout(resolve, delay))
                if (
                    controller.signal.aborted ||
                    (socketId
                        ? client?.connection.socket_id !== socketId
                        : dirty)
                )
                    throw error
            }
        }
    }

    function refresh(): Promise<void> {
        if (pending) {
            dirty = true
            return pending
        }
        pending = refreshPending().finally(() => {
            pending = undefined
        })
        return pending
    }

    async function refreshPending() {
        if (controller.signal.aborted) return
        let trailing = false
        do {
            dirty = false
            const started = generation
            try {
                const sequence = nextRefreshSequence()
                const response = polling
                    ? {
                          result: await polling
                              .read(
                                  AbortSignal.any([
                                      controller.signal,
                                      AbortSignal.timeout(15000),
                                  ]),
                              )
                              .catch((error) => {
                                  if (denied(error)) return null
                                  throw error
                              }),
                          sequence,
                      }
                    : await read<SchemaComponent>('filament:refreshSubject')
                const result = response.result
                if (controller.signal.aborted || started !== generation)
                    continue
                if (
                    !result ||
                    result.hidden ||
                    result.key !== component ||
                    (!polling &&
                        (result.realtime?.scope !== scope ||
                            result.realtime.channel !== channel))
                ) {
                    replace(null, response.sequence)
                    if (dirty) rejoinIfAvailable(response.sequence)
                    break
                }
                // Skip the first superseded read, but keep showing progress under continuous writes.
                if (!dirty || trailing) replace(result, response.sequence)
                trailing = true
            } catch {
                // Keep the previous content until the next signal or reconnect.
            }
        } while (dirty && !controller.signal.aborted)
    }

    const unsubscribe = listen(
        channel,
        controller,
        {
            authorize: (socketId) =>
                read<Grant>('filament:authorizeRealtime', socketId),
            unavailable: (sequence) => {
                if (polling) {
                    void refresh()
                    return
                }
                replace(null, sequence)
                rejoinIfAvailable(sequence)
            },
        },
        refresh,
        () => generation++,
    )
    // After `listen()`, so a returning tab reuses its refresh instead of reading twice.
    if (polling)
        poll(
            polling.interval,
            () => pending ?? refresh(),
            polling.visible,
            controller.signal,
        )

    return unsubscribe
}

export function subscribeToForm(
    { channel }: RealtimeSubscription,
    grant: (socketId: string, signal: AbortSignal) => Promise<unknown>,
    refresh: (signal: AbortSignal) => Promise<boolean>,
    unavailable: () => void,
    offline: (disconnected: boolean) => void,
) {
    const controller = new AbortController()
    const { signal } = controller
    let pending = false
    let dirty = false
    let connected = false

    async function changed() {
        if (pending) {
            dirty = true
            return
        }
        pending = true
        do {
            dirty = false
            await refresh(signal)
        } while (dirty && !signal.aborted)
        pending = false
        // Rejoining restores delivery, but we still need to check for missed changes.
        if (connected && !signal.aborted) offline(false)
    }

    return listen(
        channel,
        controller,
        {
            async authorize(socketId) {
                const sequence = nextRefreshSequence()
                try {
                    const result = await grant(
                        socketId,
                        AbortSignal.any([signal, AbortSignal.timeout(15000)]),
                    )
                    return { result: result as Grant, sequence }
                } catch (error) {
                    if (denied(error)) return { result: null, sequence }
                    throw error
                }
            },
            unavailable,
        },
        changed,
        () => {
            connected = true
        },
        () => {
            connected = false
            offline(true)
        },
    )
}

function listen(
    channel: string,
    controller: AbortController,
    member: Listener,
    refresh: () => Promise<void>,
    joined: () => void,
    disconnected?: () => void,
) {
    function ready() {
        rejectedSockets.delete(subscription)
        joined()
        void refresh()
    }

    try {
        client ??= connect?.({ customHandler: authorize })
    } catch {
        client = undefined
    }
    const socket = client
    function rejected() {
        disconnected?.()
        // Pusher keeps a broker-rejected join pending until the socket reconnects.
        if (socket && subscription.subscriptionPending)
            rejectedSockets.set(subscription, socket.connection.socket_id)
    }
    function visible() {
        if (document.visibilityState !== 'visible') return
        if (
            socket?.connection.state === 'connected' &&
            !subscription.subscribed
        ) {
            if (!subscription.subscriptionPending) socket.subscribe(channel)
            else if (
                rejectedSockets.get(subscription) ===
                socket.connection.socket_id
            ) {
                rejectedSockets.delete(subscription)
                socket.disconnect()
                socket.connect()
            }
        }
        void refresh()
    }

    document.addEventListener('visibilitychange', visible, {
        signal: controller.signal,
    })
    if (!socket) {
        disconnected?.()
        void refresh()
        return () => controller.abort()
    }

    const members = listeners.get(channel) ?? new Set<Listener>()
    listeners.set(channel, members)
    members.add(member)
    const subscription = socket.subscribe(channel)
    const events = ['unavailable', 'disconnected', 'failed', 'connecting']
    if (disconnected) {
        for (const event of events)
            socket.connection.bind?.(event, disconnected)
        if (['unavailable', 'failed'].includes(socket.connection.state))
            disconnected()
    }
    subscription.bind('pusher:subscription_succeeded', ready)
    subscription.bind('pusher:subscription_error', rejected)
    subscription.bind('filament.subject.changed', refresh)
    if (socket.connection.state === 'disconnected') socket.connect()
    if (subscription.subscribed) ready()

    return () => {
        controller.abort()
        if (disconnected) {
            for (const event of events)
                socket.connection.unbind?.(event, disconnected)
        }
        subscription.unbind('pusher:subscription_succeeded', ready)
        subscription.unbind('pusher:subscription_error', rejected)
        subscription.unbind('filament.subject.changed', refresh)
        members.delete(member)
        if (members.size) return
        rejectedSockets.delete(subscription)
        listeners.delete(channel)
        // Pusher defers leaving a pending channel until the join succeeds, which may never happen.
        const reset = subscription.subscriptionPending
        if (!listeners.size || reset) socket.disconnect()
        socket.unsubscribe(channel)
        if (reset && listeners.size) socket.connect()
    }
}
