import type { ColorRegistration } from './contract'

/** Built-in colors retain their component-specific presentation unless registered. */
export const semanticColors: string[] = [
    'gray',
    'primary',
    'success',
    'info',
    'warning',
    'danger',
]

/** An opaque, bounded sRGB color. */
export type RGB = readonly [number, number, number]

/** Validates runtime registrations, including JSON from a backend. */
export function colorRegistry(registrations: ColorRegistration[]) {
    const registry = new Map<string, ColorRegistration>()
    for (const registration of registrations) {
        if (
            typeof registration.name !== 'string' ||
            !/^[a-z][a-z0-9-]*$/.test(registration.name) ||
            registry.has(registration.name) ||
            !['single', 'pair', 'palette'].includes(registration.format) ||
            (registration.format === 'palette' &&
                (!Array.isArray(registration.shades) ||
                    !registration.shades.length ||
                    registration.shades.some(
                        (shade) =>
                            !Number.isInteger(shade) ||
                            shade < 0 ||
                            shade > 1000,
                    ) ||
                    new Set(registration.shades).size !==
                        registration.shades.length))
        ) {
            throw new Error(
                `Invalid or duplicate color registration: ${registration.name}`,
            )
        }
        registry.set(registration.name, registration)
    }
    return registry
}

/** WCAG contrast for opaque sRGB; alpha must be composited before calling. */
export function contrast(foreground: RGB, background: RGB): number {
    const luminance = (color: RGB) =>
        color.reduce((total, channel, index) => {
            const value = channel / 255
            return (
                total +
                (value <= 0.04045
                    ? value / 12.92
                    : ((value + 0.055) / 1.055) ** 2.4) *
                    [0.2126, 0.7152, 0.0722][index]
            )
        }, 0)
    const first = luminance(foreground)
    const second = luminance(background)
    return (Math.max(first, second) + 0.05) / (Math.min(first, second) + 0.05)
}

/** Selects the first passing candidate, then a checked neutral for a derived role. */
export function readableColor(candidates: RGB[], surface: RGB): RGB {
    const passing = candidates.find(
        (candidate) => contrast(candidate, surface) >= 4.5,
    )
    if (passing) return passing
    const black: RGB = [0, 0, 0]
    const white: RGB = [255, 255, 255]
    return contrast(black, surface) >= contrast(white, surface) ? black : white
}
