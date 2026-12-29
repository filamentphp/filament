import { createContext, useLayoutEffect, useState } from 'react'

import type { Notification, RealtimeSubscription } from '../core/contract'
import { callMethod } from './call-method'
import { sendNotification } from './notification-queue'
import { nextRefreshSequence } from './poll'
import { denied, hasRealtime, listen } from './realtime'

export const DatabaseRefreshContext = createContext<
    Set<() => void> | undefined
>(undefined)

export function useBroadcastNotifications(
    methodsUrl?: string,
    subscription?: RealtimeSubscription,
) {
    const { channel, scope } = subscription ?? {}
    const [listeners] = useState(() => new Set<() => void>())
    const enabled = hasRealtime() && !!channel && !!scope && !!methodsUrl

    useLayoutEffect(() => {
        if (!enabled) return
        const controller = new AbortController()
        const { signal } = controller
        let generation = 0
        let pending = Promise.resolve()
        const request = <Result>(
            method: string,
            parameters: Record<string, string>,
        ) =>
            callMethod<Result>(
                methodsUrl,
                {
                    component: 'filament:broadcastNotifications',
                    method,
                    arguments: { scope, ...parameters },
                    state: {},
                },
                AbortSignal.any([signal, AbortSignal.timeout(15000)]),
                'manual',
            )

        function refresh() {
            for (const listener of listeners) listener()
        }

        function unavailable() {
            if (signal.aborted) return
            unsubscribe()
            // Recheck access to the stored list independently of live delivery.
            refresh()
        }

        async function popup(id: string, started: number) {
            if (started !== generation || signal.aborted) return
            try {
                const { result } = await request<Notification>(
                    'getBroadcastNotification',
                    { id },
                )
                if (result && started === generation && !signal.aborted) {
                    const message = { ...result, scope }
                    sendNotification(message)
                }
            } catch (error) {
                if (started === generation && denied(error)) unavailable()
            }
        }

        const unsubscribe = listen(
            channel,
            controller,
            {
                async authorize(socketId) {
                    generation++
                    pending = Promise.resolve()
                    const sequence = nextRefreshSequence()
                    try {
                        const { result } = await request<{ auth: string }>(
                            'filament:authorizeRealtime',
                            { socketId },
                        )
                        return { result: result ?? null, sequence }
                    } catch (error) {
                        if (denied(error)) return { result: null, sequence }
                        throw error
                    }
                },
                unavailable,
            },
            async () => refresh(),
            () => {},
            undefined,
            (data) => {
                const id = data?.popup
                if (!id) return refresh()
                // Preserve replacement order for messages with the same application ID.
                const started = generation
                pending = pending.then(() => popup(id, started))
            },
        )
        return () => {
            if (!signal.aborted) unsubscribe()
        }
    }, [channel, scope, methodsUrl, enabled, listeners])

    return enabled ? listeners : undefined
}
