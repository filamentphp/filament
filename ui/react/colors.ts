import { useCallback } from 'react'

import type { ColorMap } from '../core/colors'
import { observeColor } from '../core/color-resolver'

/** Applies a component's ordered color map to its referenced element. Keep maps stable across renders. */
export function useColor(name: string | null | undefined, map: ColorMap) {
    return useComponentColor(name, map)
}

export function useComponentColor(
    name: string | null | undefined,
    map: ColorMap,
    {
        focus,
        themeDefault = false,
    }: { focus?: ColorMap; themeDefault?: boolean } = {},
) {
    return useCallback(
        (element: HTMLElement | null) => {
            if (!element || name == null) return

            const { style } = element
            const owned = new Map<
                string,
                { value: string; priority: string; applied: string }
            >()
            const restore = (property: string) => {
                const original = owned.get(property)!
                owned.delete(property)
                if (
                    style.getPropertyValue(property) !== original.applied ||
                    style.getPropertyPriority(property)
                )
                    return
                style.setProperty(property, original.value, original.priority)
            }

            let previousDiagnostic = ''
            const unsubscribe = observeColor({
                element,
                name,
                themeDefault,
                map,
                focus,
                prepare: () => {
                    // Scoped aliases may refer to a custom property we set last time.
                    // Leave published surfaces in place while descendants measure.
                    for (const property of owned.keys()) {
                        if (
                            property.startsWith('--') &&
                            property !== '--fi-color-surface'
                        )
                            restore(property)
                    }
                },
                apply: ({ styles, diagnostic }) => {
                    for (const property of owned.keys()) {
                        if (!Object.hasOwn(styles, property)) restore(property)
                    }
                    for (const [property, next] of Object.entries(styles)) {
                        const value = style.getPropertyValue(property)
                        const priority = style.getPropertyPriority(property)
                        let original = owned.get(property)
                        // React may have supplied a new inline style since the last measurement.
                        if (
                            !original ||
                            value !== original.applied ||
                            priority
                        ) {
                            original = { value, priority, applied: '' }
                            owned.set(property, original)
                        }
                        if (value !== next || priority)
                            style.setProperty(property, next)
                        original.applied = style.getPropertyValue(property)
                    }

                    if (diagnostic) {
                        element.dataset.colorDiagnostic = diagnostic
                        if (diagnostic !== previousDiagnostic)
                            console.warn(
                                `Filament color ${name}: ${diagnostic}`,
                            )
                    } else delete element.dataset.colorDiagnostic
                    previousDiagnostic = diagnostic ?? ''
                },
            })
            return () => {
                unsubscribe()
                for (const property of owned.keys()) restore(property)
                delete element.dataset.colorDiagnostic
            }
        },
        [name, map, themeDefault, focus],
    )
}
