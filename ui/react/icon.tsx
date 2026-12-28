import { type ReactNode, useContext, useId, useSyncExternalStore } from 'react'

import type { IconSize } from '../core/contract'
import { type IconAlias, iconAliases } from '../core/icon-aliases'
import { ownValue } from '../core/object'
import {
    bundledIcons,
    customIcons,
    iconReplacements,
    type IconLoader,
    packageIconAliases,
    panelIconReplacements,
} from './custom-icons'
import { names, packs, packSize, withoutMicro } from './heroicons'
import { PanelIdContext } from './panel-id'

// Both Vite and esbuild replace `process.env.NODE_ENV` without requiring Node types.
declare const process: { env: { NODE_ENV: string } }

export type IconProps = (
    | {
          /** An icon name, or a built-in icon's alias. */
          name: string
          alias?: never
      }
    | {
          /** An icon alias, which draws its default icon unless the app replaces it. */
          alias: IconAlias
          name?: never
      }
) & {
    size?: IconSize
    className?: string
    /** Shown while loading, for an unknown name or if the icon pack couldn't load. */
    fallback?: ReactNode
}

const heroicons = new Map(
    names.map((name, index) => [name, Math.floor(index / packSize)]),
)
const custom = new Map<string, IconLoader>()
const loadFilamentIcons = () => import('./filament-icons')
for (const name of Object.values(iconAliases)) {
    if (name.startsWith('fi-')) custom.set(name, loadFilamentIcons)
}
for (const [keys, load] of customIcons) {
    for (const key of keys.split(' ')) custom.set(key, load)
}

const dimensions = { c: 16, m: 20, s: 24, o: 24 }
type Variant = keyof typeof dimensions

const panelAliases = new Map(panelIconReplacements)

function aliasedIcon(alias: string, panel?: string) {
    const overrides = panel === undefined ? undefined : panelAliases.get(panel)
    return (
        (overrides && ownValue(overrides, alias)) ??
        ownValue(iconReplacements, alias) ??
        ownValue(packageIconAliases, alias) ??
        ownValue(iconAliases, alias)
    )
}

/** Whether the value is an icon alias, such as `modal.close-button`, rather than an icon name. */
export function isIconAlias(value?: string | null): value is IconAlias {
    return !!value && aliasedIcon(value) !== undefined
}

function resolve(value: string, size: IconProps['size'], panel?: string) {
    if (!value || typeof value !== 'string') return
    const name = aliasedIcon(value, panel) ?? value
    const match = /^heroicon-(?:([cmso])-)?(.+)$/.exec(name)
    const key = match?.[2]
    const pack = key && heroicons.get(key)
    if (!key || typeof pack !== 'number') {
        const load = custom.get(name)
        if (load) return { key: name, load, body: ownValue(bundledIcons, name) }

        if (process.env.NODE_ENV !== 'production') {
            console.warn(`Filament couldn't find the icon "${name}".`)
        }
        return
    }

    const automatic =
        size === 'xs' || size === 'sm'
            ? 'c'
            : size === 'lg' || size === 'xl' || size === '2xl'
              ? 's'
              : 'm'
    let variant = (match?.[1] ?? automatic) as Variant
    if (variant === 'c' && withoutMicro.has(key)) variant = 'm'

    return {
        key,
        variant,
        load: packs[variant][pack],
        body: ownValue(bundledIcons, `heroicon-${variant}-${key}`),
    }
}

/** Checks an icon name or alias synchronously, without downloading the icon. */
export function hasIcon(name?: string | null): name is string {
    return !!name && !!resolve(name, 'md')
}

// Each pack has one import and only notifies icons still using it when it settles.
function createPack(load: IconLoader) {
    let icons: Record<string, string> | undefined
    let loading: Promise<void> | undefined
    const listeners = new Set<() => void>()

    async function fetchIcons() {
        try {
            icons = (await load()).icons
        } catch (error) {
            icons = {}
            if (process.env.NODE_ENV !== 'production') {
                console.warn("Filament couldn't load an icon pack.", error)
            }
        }
        for (const notify of listeners) notify()
    }

    return {
        snapshot: () => icons,
        subscribe: (listener: () => void) => {
            listeners.add(listener)
            loading ??= fetchIcons()
            return () => listeners.delete(listener)
        },
    }
}

const cache = new Map<IconLoader, ReturnType<typeof createPack>>()
const empty = () => undefined
const skip = () => empty

/** A decorative icon. Give the surrounding control an accessible name. */
export function Icon({
    name,
    alias,
    size = 'md',
    className,
    fallback = null,
}: IconProps) {
    const id = useId()
    const panel = useContext(PanelIdContext)
    // A name from the server or a button's `icon` may also be an alias.
    const icon = resolve(alias ?? name ?? '', size, panel)
    let pack
    if (icon && !icon.body) {
        pack = cache.get(icon.load)
        if (!pack) {
            pack = createPack(icon.load)
            cache.set(icon.load, pack)
        }
    }
    const icons = useSyncExternalStore(
        pack?.subscribe ?? skip,
        pack?.snapshot ?? empty,
        empty,
    )
    if (!icon) return fallback

    let body = icon.body ?? (icons && ownValue(icons, icon.key))
    if (!body && (icons || fallback != null)) return fallback
    if (body && !icon.variant) {
        body = body.replaceAll(
            '__FILAMENT_ICON_ID__',
            id.replace(/[^\w-]/g, '_'),
        )
    }

    const outline = icon.variant === 'o'
    const dimension = icon.variant && dimensions[icon.variant]
    // Only trusted build-time packs supply SVG markup, never the requested name.
    return (
        <svg
            className={['fi-icon', `fi-size-${size}`, className]
                .filter(Boolean)
                .join(' ')}
            aria-hidden="true"
            viewBox={dimension ? `0 0 ${dimension} ${dimension}` : undefined}
            fill={outline ? 'none' : 'currentColor'}
            stroke={outline ? 'currentColor' : undefined}
            strokeWidth={outline ? 1.5 : undefined}
            dangerouslySetInnerHTML={{ __html: body ?? '' }}
        />
    )
}
