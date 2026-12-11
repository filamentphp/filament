import {
    createContext,
    useContext,
    useLayoutEffect,
    useMemo,
    useRef,
    type ReactNode,
} from 'react'

import type { ColorRegistration } from '../core/contract'
import {
    colorRegistry,
    contrast,
    readableColor,
    semanticColors,
    type RGB,
} from '../core/colors'

const emptyRegistry = colorRegistry([])
const ColorsContext = createContext(emptyRegistry)

/** Supplies the same registry to standalone components and panel schemas. */
export function Colors({
    registrations,
    children,
}: {
    registrations: ColorRegistration[]
    children: ReactNode
}) {
    const registry = useMemo(
        () => colorRegistry(registrations),
        [registrations],
    )
    return (
        <ColorsContext.Provider value={registry}>
            {children}
        </ColorsContext.Provider>
    )
}

/** Resolves authored CSS through the browser, without requiring modern color functions. */
function paint(
    value: string,
    element: HTMLElement,
    surface?: RGB | null,
): RGB | null {
    if (!value || !CSS.supports('color', value)) return null
    const probe = document.createElement('span')
    probe.style.color = value
    element.append(probe)
    const resolved = getComputedStyle(probe).color
    probe.remove()
    const canvas = document.createElement('canvas')
    canvas.width = canvas.height = 1
    const context = canvas.getContext('2d', { willReadFrequently: true })!
    context.fillStyle = resolved
    context.fillRect(0, 0, 1, 1)
    const [red, green, blue, alpha] = context.getImageData(0, 0, 1, 1).data
    if (alpha === 255) return [red, green, blue]
    if (!surface) return null
    const blend = (channel: number, index: number) =>
        (channel * alpha) / 255 + surface[index] * (1 - alpha / 255)
    return [blend(red, 0), blend(green, 1), blend(blue, 2)]
}

/** Shared Text and passive-badge rules. Exact colors are never contrast-corrected. */
export function useColor(name: string | null | undefined, badge: boolean) {
    const registry = useContext(ColorsContext)
    const reference = useRef<HTMLParagraphElement>(null)
    useLayoutEffect(() => {
        const root = reference.current!
        const element = badge ? (root.firstElementChild as HTMLElement) : root
        let previousDiagnostic = ''
        const update = () => {
            element.style.removeProperty('color')
            element.style.removeProperty('background-color')
            delete element.dataset.colorDiagnostic
            if (!name) return
            const registration = registry.get(name)
            const diagnose = (message: string) => {
                element.dataset.colorDiagnostic = message
                if (message !== previousDiagnostic)
                    console.warn(`Filament color ${name}: ${message}`)
                previousDiagnostic = message
            }
            if (!registration) {
                if (semanticColors.includes(name)) return
                diagnose('unregistered')
                return
            }
            const styles = getComputedStyle(element)
            const dark =
                styles.getPropertyValue('--fi-color-mode').trim() === 'dark'
            const parent = element.parentElement!
            const surface = paint(
                getComputedStyle(parent)
                    .getPropertyValue('--fi-color-surface')
                    .trim(),
                parent,
            )
            const read = (suffix = '') =>
                paint(
                    styles.getPropertyValue(`--${name}${suffix}`).trim(),
                    element,
                    surface,
                )
            const exactSuffix =
                registration.format === 'pair'
                    ? dark
                        ? '-dark'
                        : '-light'
                    : ''
            if (registration.format !== 'palette') {
                const authored = styles
                    .getPropertyValue(`--${name}${exactSuffix}`)
                    .trim()
                if (authored && CSS.supports('color', authored)) {
                    element.style.setProperty(
                        badge ? 'background-color' : 'color',
                        `var(--${name}${exactSuffix})`,
                    )
                }
            }
            const palette =
                registration.format === 'palette'
                    ? [...registration.shades].sort((first, second) =>
                          dark ? second - first : first - second,
                      )
                    : []
            const candidates = palette.map((shade) => read(`-${shade}`))
            const exact =
                registration.format === 'single'
                    ? read()
                    : registration.format === 'pair'
                      ? read(dark ? '-dark' : '-light')
                      : null
            if (
                (palette.length &&
                    candidates.some((candidate) => !candidate)) ||
                (!palette.length && !exact)
            ) {
                diagnose('missing-or-unsupported-css')
                return
            }
            if (!surface) {
                diagnose('missing-or-unsupported-surface')
                return
            }
            const colors = candidates as RGB[]
            const background = badge ? (exact ?? colors[0]) : surface
            const labels = badge
                ? palette.map((shade) =>
                      paint(
                          styles.getPropertyValue(`--${name}-${shade}`).trim(),
                          element,
                          background,
                      )!,
                  )
                : colors
            const foreground =
                badge || !exact ? readableColor(labels, background) : exact
            const rgb = (color: RGB) => `rgb(${color.join(', ')})`
            if (badge && !exact) element.style.backgroundColor = rgb(background)
            if (badge || !exact) element.style.color = rgb(foreground)
            if (contrast(foreground, background) < 4.5)
                diagnose('authored-contrast-below-aa')
            else previousDiagnostic = ''
        }
        update()
        // Theme classes and scoped stylesheet variables can change on any ancestor.
        const observer = new MutationObserver(update)
        for (
            let ancestor = element.parentElement;
            ancestor;
            ancestor = ancestor.parentElement
        ) {
            observer.observe(ancestor, {
                attributes: true,
                attributeFilter: ['class', 'style', 'data-theme'],
            })
        }
        const media = matchMedia('(prefers-color-scheme: dark)')
        media.addEventListener('change', update)
        return () => {
            observer.disconnect()
            media.removeEventListener('change', update)
            element.style.removeProperty('color')
            element.style.removeProperty('background-color')
            delete element.dataset.colorDiagnostic
        }
    }, [name, badge, registry])
    return reference
}
