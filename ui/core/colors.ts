import tailwindColors from 'tailwindcss/colors'

/** Palettes available throughout the supported Tailwind versions. */
const tailwindPalettes = [
    'slate',
    'zinc',
    'neutral',
    'stone',
    'red',
    'orange',
    'amber',
    'yellow',
    'lime',
    'green',
    'emerald',
    'teal',
    'cyan',
    'sky',
    'blue',
    'indigo',
    'violet',
    'purple',
    'fuchsia',
    'pink',
    'rose',
] as const

/** Built-in colors with component-specific theme defaults. */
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

/** Browser-resolved sRGB channels and alpha from 0 to 1. */
export type RGBA = readonly [number, number, number, number]

/** A palette choice or stylesheet variable, optionally checked against other slots. */
export type ColorSlot = {
    /** Properties in this combination, or the declared container `surface`. */
    against?: string | readonly string[]
    minContrast?: number
    /** Permits checked black/white only after every combination has failed. */
    fallback?: 'neutral'
} & (
    | {
          shades:
              | readonly (number | 'black' | 'white')[]
              | 'ascending'
              | 'descending'
          variable?: never
      }
    | { variable: string; shades?: never }
)

/** CSS properties or custom properties resolved together, not independently across combinations. */
export type ColorCombination = Readonly<Record<string, ColorSlot>>

/** Component-owned priorities. Single/pair colors preserve the `authored` property. */
export interface ColorMap {
    authored: string
    light: readonly ColorCombination[]
    dark: readonly ColorCombination[]
}

/** Check the same 8-bit channels the browser paints, including at AA boundaries. */
export function composite(color: RGBA, surface: RGB): RGB {
    const channel = (index: number) =>
        Math.round(color[index] * color[3] + surface[index] * (1 - color[3]))
    return [channel(0), channel(1), channel(2)]
}

export class InvalidColorMap extends Error {}

const black: RGB = [0, 0, 0]
const white: RGB = [255, 255, 255]

/** Tries complete combinations in order, then the last combination with permitted neutrals. */
export function resolveColorMap(
    map: ColorMap,
    mode: 'light' | 'dark',
    palette: ReadonlyMap<number, RGBA>,
    surface: RGB | (() => RGB),
    authored?: RGBA,
    variables: ReadonlyMap<string, RGBA> = new Map(),
): {
    styles: Record<string, RGB>
    authoredContrastBelowMinimum: boolean
} | null {
    const combinations = map[mode]
    const ascending = [...palette.keys()].sort(
        (first, second) => first - second,
    )
    const descending = [...ascending].reverse()
    const orders = { ascending, descending }
    const container = () =>
        typeof surface === 'function' ? surface() : surface

    function flatten(color: RGBA, background?: RGB): RGB {
        if (color[3] === 1) return [color[0], color[1], color[2]]
        return composite(color, background ?? container())
    }

    function select(
        slot: ColorSlot,
        backgrounds: RGB[],
        allowNeutral: boolean,
    ) {
        const passes = (candidate: RGB) =>
            !slot.against ||
            backgrounds.every(
                (background) =>
                    contrast(candidate, background) >=
                    (slot.minContrast ?? 4.5),
            )

        if (slot.variable !== undefined) {
            const value = variables.get(slot.variable)
            if (value) {
                const candidate = flatten(value, backgrounds[0])
                if (passes(candidate)) return candidate
            }
        } else {
            const shades =
                typeof slot.shades === 'string'
                    ? orders[slot.shades]
                    : slot.shades
            for (const shade of shades) {
                if (typeof shade === 'string') {
                    const neutral = shade === 'white' ? white : black
                    if (passes(neutral)) return neutral
                    continue
                }
                const value = palette.get(shade)
                if (!value) continue
                const candidate = flatten(value, backgrounds[0])
                if (passes(candidate)) return candidate
            }
        }

        if (allowNeutral && slot.fallback === 'neutral') {
            const surface = backgrounds[0] ?? container()
            const neutrals =
                contrast(black, surface) >= contrast(white, surface)
                    ? [black, white]
                    : [white, black]
            return neutrals.find(passes)
        }
    }

    for (let index = 0; index <= combinations.length; index++) {
        const allowNeutral = index === combinations.length
        const combination = allowNeutral
            ? combinations.at(-1)
            : combinations[index]
        if (!combination) return null
        const resolved: Record<string, RGB> = {}
        const visiting = new Set<string>()
        let authoredContrastBelowMinimum = false
        const resolve = (property: string): RGB | null => {
            if (Object.hasOwn(resolved, property)) return resolved[property]
            if (visiting.has(property))
                throw new InvalidColorMap(`Circular color slot: ${property}`)
            const slot = combination[property]
            if (!Object.hasOwn(combination, property))
                throw new InvalidColorMap(`Unknown color slot: ${property}`)
            visiting.add(property)
            const targets =
                typeof slot.against === 'string'
                    ? [slot.against]
                    : (slot.against ?? [])
            const backgrounds: RGB[] = []
            for (const target of targets) {
                const background =
                    target === 'surface' ? container() : resolve(target)
                if (!background) return null
                backgrounds.push(background)
            }
            visiting.delete(property)
            if (slot.against && !backgrounds.length) return null

            if (authored && property === map.authored) {
                authoredContrastBelowMinimum =
                    !!slot.against &&
                    backgrounds.some(
                        (background) =>
                            contrast(
                                composite(authored, background),
                                background,
                            ) < (slot.minContrast ?? 4.5),
                    )
                resolved[property] = flatten(authored, backgrounds[0])
                return resolved[property]
            }

            const selected = select(slot, backgrounds, allowNeutral)
            if (selected) resolved[property] = selected
            return selected ?? null
        }
        if (Object.keys(combination).every((property) => resolve(property)))
            return { styles: resolved, authoredContrastBelowMinimum }
    }
    return null
}

const standardShades = [
    50, 100, 200, 300, 400, 500, 600, 700, 800, 900, 950,
] as const

/** Read only the requested color's inputs, never the whole computed stylesheet. */
export function discoverColor(
    name: string,
    mode: 'light' | 'dark',
    read: (property: string) => string,
    themeDefault = false,
) {
    if (typeof name !== 'string' || !/^[a-z][a-z0-9-]*$/.test(name)) return null

    const prefix = `--${name}`
    if (name !== 'gray') {
        const raw = read(`${prefix}-${mode}`) || read(prefix)
        if (raw) return { raw, shades: [], values: [raw] }
    }

    const alias = read(`${prefix}-palette`)
    const list = read(`${prefix}-shades`)
    if (!alias && !list && themeDefault) return 'theme'

    if (!alias) {
        const shades: number[] = []
        const values: string[] = []
        const explicit = list ? list.split(/\s+/) : null
        if (explicit?.some((shade) => !/^(?:0|[1-9]\d{0,2}|1000)$/.test(shade)))
            return null
        if (explicit && new Set(explicit).size !== explicit.length) return null
        const candidates = explicit?.map(Number) ?? standardShades
        for (const shade of candidates) {
            const value = read(`${prefix}-${shade}`)
            if (!value) {
                if (list) return null
                continue
            }
            shades.push(shade)
            values.push(value)
        }
        if (shades.length) return { raw: '', shades, values }
    }

    const palette = tailwindPalettes.find(
        (palette) => palette === (alias || name),
    )
    if (!palette) return null
    // Tailwind may omit variables referenced only at runtime.
    const defaults = tailwindColors[palette]
    return {
        raw: '',
        shades: standardShades,
        values: standardShades.map(
            (shade) => read(`--color-${palette}-${shade}`) || defaults[shade],
        ),
    }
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
