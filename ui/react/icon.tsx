import {
    createContext,
    type ReactNode,
    useContext,
    useId,
    useSyncExternalStore,
} from 'react'

import { type IconAlias, iconAliases } from '../core/icon-aliases'
import { ownValue } from '../core/object'
import { customIcons, type IconLoader } from './custom-icons'
import { controls, names, packs, packSize, withoutMicro } from './heroicons'

// Both Vite and esbuild replace `process.env.NODE_ENV` without requiring Node types.
declare const process: { env: { NODE_ENV: string } }

export type IconProps = (
    | {
          /** An icon name, or a built-in icon's alias. */
          name: string
          alias?: never
      }
    | {
          /** A built-in icon's alias, which draws its default icon unless the app replaces it. */
          alias: IconAlias
          name?: never
      }
) & {
    size?: 'sm' | 'md' | 'lg'
    className?: string
    /** Shown while loading, for an unknown name or if the icon pack couldn't load. */
    fallback?: ReactNode
}

/** Icon names that replace Filament's default icons, by alias, from the panel's `icons` prop. */
export const IconAliasesContext = createContext<Record<string, string>>({})

const heroicons = new Map(
    names.map((name, index) => [name, Math.floor(index / packSize)]),
)
const custom = new Map<string, IconLoader>()
for (const [keys, load] of customIcons) {
    for (const key of keys.split(' ')) custom.set(key, load)
}

const dimensions = { c: 16, m: 20, s: 24, o: 24 }
type Variant = keyof typeof dimensions

/** Whether the value is a built-in icon's alias, such as `modal.close-button`, rather than an icon name. */
export function isIconAlias(value?: string | null): value is IconAlias {
    return !!value && ownValue(iconAliases, value) !== undefined
}

function resolve(value: string, size: IconProps['size']) {
    if (!value || typeof value !== 'string') return
    const name = isIconAlias(value) ? iconAliases[value] : value
    const match = /^heroicon-(?:([cmso])-)?(.+)$/.exec(name)
    const key = match?.[2]
    const pack = key && heroicons.get(key)
    if (!key || typeof pack !== 'number') {
        const load = custom.get(name)
        if (load) return { key: name, load }

        if (process.env.NODE_ENV !== 'production') {
            console.warn(`Filament couldn't find the icon "${name}".`)
        }
        return
    }

    const automatic = size === 'sm' ? 'c' : size === 'lg' ? 's' : 'm'
    let variant = (match?.[1] ?? automatic) as Variant
    if (variant === 'c' && withoutMicro.has(key)) variant = 'm'

    return {
        key,
        variant,
        load: packs[variant][pack],
        body: ownValue(controls, `${variant}-${key}`),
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
    const replacements = useContext(IconAliasesContext)
    // A name from the server or a button's `icon` may also be an alias.
    const key = alias ?? (isIconAlias(name) ? name : undefined)
    const icon = resolve(
        key
            ? (ownValue(replacements, key) ?? ownValue(iconAliases, key) ?? '')
            : (name ?? ''),
        size,
    )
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
