import { router } from '@inertiajs/react'
import { announce, prepareAnnouncements } from '@ui-sdk/core'
import { useLayoutEffect } from 'react'

import type { Page } from '../core/contract'

// Inertia can remount the page between starting a visit and rendering its result.
const partialVisits = new Set<string>()
let cachedPartial: string | undefined
let previousPage: { methodsUrl: string; focus: Element | null } | undefined

export function focusPageContent(previous: Element | null = null) {
    // Keep focus set by the destination, such as an autofocused sign-in field.
    if (
        document.activeElement === document.body ||
        document.activeElement === previous
    ) {
        document
            .getElementById('fi-main-content')
            ?.focus({ preventScroll: true })
    }
}

export function usePageNavigation({ title, methodsUrl }: Page) {
    useLayoutEffect(() => {
        prepareAnnouncements(document)

        function navigate({ detail }: { detail: { visitId?: string } }) {
            const previous = previousPage
            previousPage = undefined
            if (!previous) return

            const { visitId } = detail
            if (
                visitId &&
                (visitId === cachedPartial || partialVisits.has(visitId))
            )
                return

            if (previous.methodsUrl === methodsUrl) {
                // Following the current link can remount the page and remove the link.
                if (!previous.focus?.isConnected) focusPageContent()
                return
            }

            document.dispatchEvent(new Event('filament:navigate'))
            focusPageContent(previous.focus)
            announce(title)
        }

        const unsubscribe = [
            router.on('before', (event) => {
                const { id, prefetch, only, except, reset } = event.detail.visit
                if (prefetch || !(only.length || except.length || reset.length))
                    return
                // Inertia consumes one prefetch at a time. It skips the synchronous
                // `start` event and never fires `finish` for that visit.
                queueMicrotask(() => {
                    if (!event.defaultPrevented && !partialVisits.has(id))
                        cachedPartial = id
                })
            }),
            router.on('start', ({ detail: { visit } }) => {
                const { id, only, except, reset } = visit
                if (only.length || except.length || reset.length)
                    partialVisits.add(id)
            }),
            router.on('finish', ({ detail }) => {
                partialVisits.delete(detail.visit.id)
            }),
            // History fires only `navigate`. Replacing a history entry skips it.
            router.on('navigate', navigate),
            router.on('success', navigate),
            router.on('error', navigate),
            router.on('clientVisit', navigate),
        ]

        return () => {
            // Strict Mode also runs the destination's cleanup before `navigate`.
            previousPage ??= { methodsUrl, focus: document.activeElement }
            for (const remove of unsubscribe) remove()
        }
    }, [title, methodsUrl])
}
