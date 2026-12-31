import { useEffect, useState } from 'react'

import type { NavigationGroup, Panel } from '../core/contract'
import { callMethod } from './call-method'
import { denied, followSubscriptions, refreshQueue } from './realtime'

/** Rebuilds the navigation for the viewer after a committed change to a list its badges count. */
export function useRealtimeNavigation(panel: Panel, methodsUrl?: string) {
    const [refreshed, setRefreshed] = useState<{
        source: NavigationGroup[]
        navigation: NavigationGroup[]
    }>()
    const subscriptions = panel.realtimeNavigationBadges
    const source = panel.navigation

    useEffect(() => {
        if (!subscriptions?.length || !methodsUrl) return
        const controller = new AbortController()
        const { signal } = controller
        const request = <Result>(
            method: string,
            parameters: Record<string, unknown>,
            timeout: AbortSignal,
        ) =>
            callMethod<Result>(
                methodsUrl,
                {
                    component: 'filament:navigation',
                    method,
                    arguments: parameters,
                    state: {},
                },
                AbortSignal.any([timeout, AbortSignal.timeout(15000)]),
                'manual',
            )
        const queue = refreshQueue(async () => {
            try {
                const { result } = await request<NavigationGroup[]>(
                    'getNavigation',
                    {},
                    signal,
                )
                if (!signal.aborted && Array.isArray(result))
                    setRefreshed({ source, navigation: result })
            } catch (error) {
                // Keep the navigation the page rendered with until the next visit.
                if (denied(error)) controller.abort()
            }
        }, signal)
        followSubscriptions(
            subscriptions,
            async ({ scope }, socketId, timeout) =>
                (
                    await request<unknown>(
                        'filament:authorizeRealtime',
                        { scope, socketId },
                        timeout,
                    )
                ).result,
            () => queue.schedule(),
            signal,
        )
        return () => controller.abort()
    }, [subscriptions, source, methodsUrl])

    return refreshed?.source === source ? refreshed.navigation : source
}
