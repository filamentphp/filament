import { useMemo, type Ref, type RefCallback } from 'react'

/** Composes the color subscription and caller ref, including React 19 cleanup. */
export function useMergedRefs<Element extends HTMLElement>(
    first: Ref<Element> | undefined,
    second: Ref<Element> | undefined,
): RefCallback<Element> {
    return useMemo(
        () => (element) => {
            const cleanups = [first, second].map((reference) => {
                if (typeof reference === 'function') {
                    const cleanup = reference(element)
                    return typeof cleanup === 'function'
                        ? cleanup
                        : () => reference(null)
                }
                if (reference) reference.current = element
                return () => {
                    if (reference) reference.current = null
                }
            })
            return () => {
                for (const cleanup of cleanups) cleanup()
            }
        },
        [first, second],
    )
}
