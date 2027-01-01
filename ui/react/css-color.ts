import { useSyncExternalStore } from 'react'

// Allow only literal colors. `CSS.supports()` alone also accepts `var()` and nested functions.
const colorPattern =
    /^(?:#(?:[\da-f]{3,4}|[\da-f]{6}|[\da-f]{8})|[a-z]+|(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch|color)\([^();:"']*\))$/i

const subscribe = () => () => {}

/**
 * The value when it is a literal color the browser supports, or `undefined`.
 * The server and first browser render agree until CSS can check the color.
 */
export function useCssColor(value: string) {
    return useSyncExternalStore(
        subscribe,
        () =>
            colorPattern.test(value) && CSS.supports('color', value)
                ? value
                : undefined,
        () => undefined,
    )
}
