import {
    discoverColor,
    InvalidColorMap,
    resolveColorMap,
    type ColorMap,
    type RGB,
    type RGBA,
} from './colors'

interface ColorResult {
    styles: Record<string, string>
    diagnostic?: string
}

interface ColorSubscriber {
    element: HTMLElement
    name: string
    themeDefault: boolean
    map: ColorMap
    focus?: ColorMap
    prepare: () => void
    apply: (result: ColorResult) => void
}

const resolvers = new WeakMap<Document, ColorResolver>()
const cacheLimit = 512
class MissingSurface extends Error {}

/** One observer and measurement canvas per document. */
export function observeColor(subscriber: ColorSubscriber): () => void {
    const document = subscriber.element.ownerDocument
    let resolver = resolvers.get(document)
    if (!resolver) {
        resolver = new ColorResolver(document)
        resolvers.set(document, resolver)
    }

    return resolver.subscribe(subscriber)
}

class ColorResolver {
    private subscribers = new Map<Element, Set<ColorSubscriber>>()
    private pending = new Set<ColorSubscriber>()
    private ownStyles = new WeakMap<Element, string | null>()
    private colors = new Map<string, RGBA>()
    private selections = new WeakMap<
        ColorMap,
        Map<string, ColorResult | 'surface'>
    >()
    private canvas: CanvasRenderingContext2D | null = null
    private scheduled = false
    private observer: MutationObserver
    private scheme: MediaQueryList
    private forcedColors: MediaQueryList

    constructor(private document: Document) {
        this.scheme = document.defaultView!.matchMedia(
            '(prefers-color-scheme: dark)',
        )
        this.forcedColors = document.defaultView!.matchMedia(
            '(forced-colors: active)',
        )
        this.observer = new MutationObserver((records) => {
            const changed = new Set<Element>()
            for (const record of records) {
                const target = record.target as Element
                const owned =
                    record.attributeName === 'style' &&
                    target.getAttribute('style') === this.ownStyles.get(target)

                // A map can publish a surface to its children without invalidating itself.
                if (!owned) this.invalidate(target)
                if (target.firstElementChild) changed.add(target)
            }

            // Set iteration includes additions, visiting overlapping subtrees only once.
            for (const parent of changed) {
                for (
                    let child = parent.firstElementChild;
                    child;
                    child = child.nextElementSibling
                ) {
                    this.invalidate(child)
                    if (child.firstElementChild) changed.add(child)
                }
            }

            this.schedule()
        })
    }

    subscribe(subscriber: ColorSubscriber) {
        if (!this.subscribers.size) {
            this.observer.observe(this.document.documentElement, {
                subtree: true,
                attributes: true,
                attributeFilter: ['class', 'style', 'data-theme', 'data-aside'],
            })
            this.scheme.addEventListener('change', this.refresh)
            this.forcedColors.addEventListener('change', this.refresh)
        }

        const { element } = subscriber
        const subscriptions =
            this.subscribers.get(element) ?? new Set<ColorSubscriber>()
        subscriptions.add(subscriber)
        this.subscribers.set(element, subscriptions)
        this.pending.add(subscriber)
        this.schedule()

        return () => {
            this.pending.delete(subscriber)
            subscriptions.delete(subscriber)
            if (!subscriptions.size) {
                this.subscribers.delete(element)
                this.ownStyles.delete(element)
            }
            if (!this.subscribers.size) {
                this.observer.disconnect()
                this.scheme.removeEventListener('change', this.refresh)
                this.forcedColors.removeEventListener('change', this.refresh)
                resolvers.delete(this.document)
            }
        }
    }

    private invalidate(element: Element) {
        this.subscribers
            .get(element)
            ?.forEach((subscriber) => this.pending.add(subscriber))
    }

    private refresh = () => {
        for (const element of this.subscribers.keys()) this.invalidate(element)
        this.schedule()
    }

    private schedule() {
        if (this.scheduled || !this.pending.size) return
        this.scheduled = true
        queueMicrotask(() => {
            this.scheduled = false
            const pending = [...this.pending].filter(
                ({ element }) => element.isConnected,
            )
            this.pending.clear()

            // Batch resets, reads and writes so each cell sees its stylesheet inputs.
            for (const subscriber of pending) subscriber.prepare()
            const results = pending.map((subscriber) =>
                this.resolve(subscriber),
            )
            for (const [index, subscriber] of pending.entries()) {
                const { element } = subscriber
                if (!this.subscribers.get(element)?.has(subscriber)) continue
                subscriber.apply(results[index])
                this.ownStyles.set(element, element.getAttribute('style'))
            }
        })
    }

    private scopedValue(value: string, element: Element): string {
        // Only share absolute inputs. Keep system colors and contextual functions scoped.
        if (
            !this.forcedColors.matches &&
            (/^(?:#[\da-f]+|black|white|transparent)$/i.test(value) ||
                /^(?:rgba?|hsla?|hwb|oklch|oklab|lch|lab|color)\((?:srgb\s+)?[\d.e+\-\s,%/]+\)$/i.test(
                    value,
                ) ||
                /^color-mix\(in\s+(?:srgb|oklab|oklch)(?:,\s*(?:#[\da-f]+|white|black|transparent)[\d.\s%]*){2}\)$/i.test(
                    value,
                ))
        )
            return value
        if (!value || !CSS.supports('color', value)) return ''

        const probe = this.document.createElement('span')
        probe.style.setProperty('color', value, 'important')
        element.append(probe)
        const resolved = getComputedStyle(probe).color
        probe.remove()
        return resolved
    }

    private paint(value: string): RGBA | null {
        const cached = this.colors.get(value)
        if (cached) return cached
        if (!value || !CSS.supports('color', value)) return null

        if (!this.canvas) {
            const canvas = this.document.createElement('canvas')
            canvas.width = canvas.height = 1
            this.canvas = canvas.getContext('2d', { willReadFrequently: true })
            if (!this.canvas) return null
        }

        this.canvas.clearRect(0, 0, 1, 1)
        this.canvas.fillStyle = value
        this.canvas.fillRect(0, 0, 1, 1)
        const [red, green, blue, alpha] = this.canvas.getImageData(
            0,
            0,
            1,
            1,
        ).data
        const color: RGBA = [red, green, blue, alpha / 255]
        if (this.colors.size >= cacheLimit) this.colors.clear()
        this.colors.set(value, color)
        return color
    }

    private resolve({
        element,
        name,
        themeDefault,
        map,
        focus,
    }: ColorSubscriber): ColorResult {
        const styles = getComputedStyle(element)
        const mode =
            styles.getPropertyValue('--fi-color-mode').trim() === 'dark'
                ? 'dark'
                : 'light'
        const { sources, outputs } = mapProperties(map[mode])
        const focusOutputs = focus && mapProperties(focus[mode]).outputs
        const writes = (property: string) =>
            outputs.has(property) || focusOutputs?.has(property)
        let conflict = sources.some(writes)
        const color = discoverColor(
            name,
            mode,
            (property) => {
                if (writes(property)) conflict = true
                return styles.getPropertyValue(property).trim()
            },
            themeDefault,
        )
        if (conflict) {
            return { styles: {}, diagnostic: 'self-dependent-color' }
        }
        if (color === 'theme') return { styles: {} }
        if (!color)
            return { styles: {}, diagnostic: 'missing-or-unsupported-css' }
        const { raw, shades } = color
        const parent = element.parentElement
        if (/\bcurrentcolor\b/i.test(raw) && map.authored !== 'color') {
            return { styles: {}, diagnostic: 'self-dependent-color' }
        }

        // A derived label must never become its own palette input on the next update.
        const scoped = (value: string) =>
            this.scopedValue(
                value,
                parent && /\bcurrentcolor\b/i.test(value) ? parent : element,
            )
        const read = (property: string) =>
            scoped(styles.getPropertyValue(property).trim())
        const values = color.values.map(scoped)
        const inputs = sources.map(read)
        let selections = this.selections.get(map)
        if (!selections) {
            selections = new Map()
            this.selections.set(map, selections)
        }
        const key = JSON.stringify([mode, name, raw, shades, values, inputs])
        const cached = selections.get(key)
        const base = cached === 'surface' ? undefined : cached
        if (base && !focus) return base

        let surface: RGB | undefined
        const readSurface = (): RGB => {
            if (surface) return surface
            const value =
                parent &&
                this.scopedValue(
                    getComputedStyle(parent)
                        .getPropertyValue('--fi-color-surface')
                        .trim(),
                    parent,
                )
            const background = value && this.paint(value)
            if (!background || background[3] !== 1) throw new MissingSurface()
            surface = [background[0], background[1], background[2]]
            return surface
        }
        const surfaceKey = () => `${key}:${readSurface().join(',')}`

        let result: ColorResult = base ?? {
            // A live `var()` alias could change when we apply the derived label.
            styles: raw ? { [map.authored]: raw } : {},
        }
        try {
            if (cached) {
                const scoped = selections.get(surfaceKey())
                if (scoped && scoped !== 'surface') return scoped
            }

            const palette = new Map<number, RGBA>()
            const variables = new Map<string, RGBA>()
            let authored: RGBA | undefined
            for (const [index, value] of values.entries()) {
                const color = this.paint(value)
                if (!color)
                    return {
                        styles: {},
                        diagnostic: 'missing-or-unsupported-css',
                    }
                if (shades.length) palette.set(shades[index], color)
                else authored = color
            }
            for (const [index, input] of inputs.entries()) {
                const value = this.paint(input)
                if (value) variables.set(sources[index], value)
            }

            if (selections.size >= cacheLimit) {
                selections.clear()
                if (cached) selections.set(key, cached)
            }
            if (!base) {
                const resolved = resolveColorMap(
                    map,
                    mode,
                    palette,
                    readSurface,
                    authored,
                    variables,
                )
                if (!resolved) {
                    result.diagnostic =
                        variables.size < sources.length
                            ? 'missing-or-unsupported-css'
                            : 'no-passing-combination'
                } else {
                    for (const [property, color] of Object.entries(
                        resolved.styles,
                    )) {
                        if (authored && property === map.authored) continue
                        result.styles[property] = `rgb(${color.join(', ')})`
                    }
                    if (resolved.authoredContrastBelowMinimum)
                        result.diagnostic = 'authored-contrast-below-aa'
                }
                // A surface read in any attempted combination affects which one wins.
                selections.set(key, surface ? 'surface' : result)
            }
            if (focus) {
                const ring = resolveColorMap(focus, mode, palette, readSurface)
                if (ring) {
                    result = { ...result, styles: { ...result.styles } }
                    for (const [property, color] of Object.entries(
                        ring.styles,
                    )) {
                        result.styles[property] = `rgb(${color.join(', ')})`
                    }
                }
            }
            if (surface) selections.set(surfaceKey(), result)
        } catch (error) {
            if (error instanceof MissingSurface)
                return {
                    styles: result.styles,
                    diagnostic: 'missing-or-unsupported-surface',
                }
            if (!(error instanceof InvalidColorMap)) throw error
            return { styles: {}, diagnostic: `invalid-map: ${error.message}` }
        }

        return result
    }
}

const properties = new WeakMap<
    ColorMap['light'],
    { sources: string[]; outputs: Set<string> }
>()

function mapProperties(combinations: ColorMap['light']) {
    let cached = properties.get(combinations)
    if (!cached) {
        const variables = new Set<string>()
        const outputs = new Set<string>()
        for (const combination of combinations) {
            for (const [property, slot] of Object.entries(combination)) {
                outputs.add(property)
                if (slot.variable) variables.add(slot.variable)
            }
        }
        cached = { sources: [...variables], outputs }
        properties.set(combinations, cached)
    }
    return cached
}
