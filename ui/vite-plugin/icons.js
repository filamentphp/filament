import { existsSync, readdirSync, readFileSync, realpathSync } from 'node:fs'
import path from 'node:path'

// `Icon` substitutes its React `useId()` for this marker on each instance.
function scopeIds(svg) {
    const ids = new Set()
    const scoped = svg.replace(
        /(\sid\s*=\s*['"])([^'"\s]+)/g,
        (_, attribute, id) => {
            ids.add(id)
            return `${attribute}__FILAMENT_ICON_ID__-${id}`
        },
    )
    if (!ids.size) return svg

    const prefix = (id) => (ids.has(id) ? `__FILAMENT_ICON_ID__-${id}` : id)
    return scoped
        .replace(
            /(href\s*=\s*['"]#|url\(\s*['"]?#)([^'"\s)]+)/g,
            (_, before, id) => before + prefix(id),
        )
        .replace(
            /((?:begin|end)\s*=\s*['"]|;\s*)([\w:-]+)(?=\.[a-z])/g,
            (_, before, id) => before + prefix(id),
        )
        .replace(
            /(aria-(?:labelledby|describedby)\s*=\s*['"])([^'"]+)/g,
            (_, before, names) => before + names.replace(/\S+/g, prefix),
        )
}

function readDirectory(directory) {
    const icons = new Map()
    for (const file of readdirSync(directory, { withFileTypes: true })) {
        if (!file.isFile() || !file.name.endsWith('.svg')) continue
        const source = path.join(directory, file.name)
        const svg = readFileSync(source, 'utf8')
            .trim()
            .replace(/^<\?xml[^>]*>\s*/, '')
        if (!/^<svg\b[^>]*\bviewBox\s*=[^>]*>[\s\S]*<\/svg>$/.test(svg)) {
            throw new Error(
                `Filament expected an SVG with a viewBox in ${source}.`,
            )
        }
        icons.set(file.name.slice(0, -4), svg)
    }
    return icons
}

function readIconify(collection) {
    const icons = new Map()
    const { aliases = {} } = collection
    for (const name of [
        ...Object.keys(collection.icons),
        ...Object.keys(aliases),
    ]) {
        const chain = new Set()
        let key = name
        while (Object.hasOwn(aliases, key)) {
            if (chain.has(key))
                throw new Error(`Circular Iconify alias: ${name}.`)
            chain.add(key)
            key = aliases[key].parent
        }

        const icon = collection.icons[key]
        if (typeof icon?.body !== 'string')
            throw new Error(`Missing Iconify body for ${name}.`)
        // Iconify adds rotations and XORs flips across the entire alias chain,
        // then flips the artwork before applying the combined rotation.
        const layers = [
            collection,
            icon,
            ...Array.from(chain, (alias) => aliases[alias]).reverse(),
        ]
        const dimensions = Object.assign({}, ...layers)
        const { width = 16, height = 16 } = dimensions
        let { left = 0, top = 0 } = dimensions
        let horizontal = false
        let vertical = false
        let rotation = 0
        for (const layer of layers) {
            horizontal = horizontal !== !!layer.hFlip
            vertical = vertical !== !!layer.vFlip
            rotation += layer.rotate ?? 0
        }

        const transforms = []
        if (horizontal && vertical) {
            rotation += 2
        } else if (horizontal || vertical) {
            const x = horizontal ? left + width : -left
            const y = vertical ? top + height : -top
            transforms.push(
                `translate(${x} ${y})`,
                horizontal ? 'scale(-1 1)' : 'scale(1 -1)',
            )
            left = top = 0
        }
        rotation = ((rotation % 4) + 4) % 4
        if (rotation === 2) {
            transforms.unshift(
                `rotate(180 ${left + width / 2} ${top + height / 2})`,
            )
        } else if (rotation) {
            const center = rotation === 1 ? top + height / 2 : left + width / 2
            transforms.unshift(
                `rotate(${rotation === 1 ? 90 : -90} ${center} ${center})`,
            )
        }
        const box =
            rotation % 2
                ? [top, left, height, width]
                : [left, top, width, height]
        const body = transforms.length
            ? `<g transform="${transforms.join(' ')}">${icon.body}</g>`
            : icon.body
        icons.set(name, `<svg viewBox="${box.join(' ')}">${body}</svg>`)
    }
    return icons
}

// Each generated pack line holds one name and its artwork: `    'trash': '<path ... />',`.
function readPack(source) {
    return source.matchAll(/^ {4}'([a-z0-9-]+)': '([^']*)',$/gm)
}

function readHeroicons(directory) {
    const artwork = new Map()
    const withoutMicro = new Set()
    if (!existsSync(directory)) return { artwork, withoutMicro }

    for (const file of readdirSync(directory)) {
        const pack = /^([cmso])-\d+\.ts$/.exec(file)
        const source = readFileSync(path.join(directory, file), 'utf8')
        if (pack) {
            for (const [, key, body] of readPack(source)) {
                artwork.set(`${pack[1]}-${key}`, body)
            }
        } else if (file === 'index.ts') {
            const missing = /withoutMicro = new Set\('([^']*)'/.exec(source)
            for (const key of missing?.[1].split(' ') ?? []) {
                withoutMicro.add(key)
            }
        }
    }
    return { artwork, withoutMicro }
}

// The UI's table of built-in icon aliases and their default icons.
function readAliasTable(file) {
    if (!existsSync(file)) return new Map()
    return new Map(
        Array.from(
            readFileSync(file, 'utf8').matchAll(
                /^\s*'([^']+)':\s*'([^']+)',?$/gm,
            ),
            ([, alias, name]) => [alias, name],
        ),
    )
}

/**
 * Index trusted sources at build time. Runtime keys never become import paths.
 * `ui` is Filament's UI directory, whose alias table and icon packs decide
 * the icons in the initial bundle: each alias's icon, which is its replacement
 * in `aliases` or else its default, plus `panelAliases` and `bundled`. Packages add
 * aliases and their defaults with `filamentIconAliases`.
 */
export function iconModules(
    root,
    packages,
    options = {},
    { aliases = {}, panelAliases = {}, bundled = [], ui = '' } = {},
) {
    const directories = new Set()
    const modules = new Map()
    const packs = []
    const prefixes = new Set(['heroicon'])
    const registered = new Map()

    // A registered `fi` set takes precedence for matching names only.
    const filament = path.join(ui, 'react/filament-icons.ts')
    if (existsSync(filament)) {
        for (const [, name, svg] of readPack(readFileSync(filament, 'utf8'))) {
            registered.set(name, svg)
        }
    }

    function register(prefix, source) {
        if (!/^[a-z][a-z0-9]*$/.test(prefix) || prefixes.has(prefix)) {
            throw new Error(
                `Invalid or duplicate Filament icon prefix: ${prefix}.`,
            )
        }
        prefixes.add(prefix)

        let icons
        if (typeof source === 'string') {
            const directory = path.resolve(root, source)
            directories.add(directory)
            icons = readDirectory(directory)
        } else {
            icons = readIconify(source)
        }

        const keys = Array.from(icons.keys()).sort((first, second) =>
            first.localeCompare(second, 'en'),
        )
        for (let start = 0; start < keys.length; start += 100) {
            const pack = {}
            for (const key of keys.slice(start, start + 100)) {
                if (!/^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(key)) {
                    throw new Error(`Invalid Filament icon name: ${key}.`)
                }
                const name = `${prefix}-${key}`
                const svg = icons.get(key)
                if (/<style\b/i.test(svg)) {
                    throw new Error(
                        `Use inline SVG attributes instead of embedded styles in the Filament icon ${name}.`,
                    )
                }
                pack[name] = scopeIds(svg)
                registered.set(name, pack[name])
            }

            const id = `virtual:filament/icons/${prefix}-${start}`
            modules.set(id, `export const icons = ${JSON.stringify(pack)}`)
            packs.push(
                `['${Object.keys(pack).join(' ')}', () => import('${id}')]`,
            )
        }
    }

    const app = path.join(root, 'resources/svg')
    if (!Object.hasOwn(options, 'app')) {
        directories.add(app)
        if (existsSync(app)) register('app', app)
    }
    for (const [prefix, source] of Object.entries(options)) {
        register(prefix, source)
    }
    for (const { name, source, filamentIcons } of packages) {
        for (const [prefix, directory] of Object.entries(filamentIcons ?? {})) {
            const base = realpathSync(path.join(root, 'node_modules', name))
            const target = realpathSync(path.resolve(base, directory))
            if (!target.startsWith(base + path.sep)) {
                throw new Error(
                    `The icons of ${name} must be inside its package.`,
                )
            }
            register(prefix, target)
            directories.add(path.resolve(source, directory))
        }
    }

    const { artwork, withoutMicro } = readHeroicons(
        path.join(ui, 'react/heroicons'),
    )
    const table = readAliasTable(path.join(ui, 'core/icon-aliases.ts'))
    const packageIconAliases = {}
    for (const { name, filamentIconAliases } of packages) {
        for (const [alias, icon] of Object.entries(filamentIconAliases ?? {})) {
            if (table.has(alias)) {
                throw new Error(
                    `The icon alias "${alias}" of ${name} is already defined.`,
                )
            }
            table.set(alias, icon)
            packageIconAliases[alias] = icon
        }
    }
    const bundledIcons = {}

    // Bundles every variant `Icon` may draw for the name.
    function bundle(name, setting) {
        if (typeof name !== 'string') {
            throw new Error(`Filament expected an icon name in ${setting}.`)
        }
        if (registered.has(name)) {
            bundledIcons[name] = registered.get(name)
            return
        }

        const match = /^heroicon-(?:([cmso])-)?([a-z0-9-]+)$/.exec(name)
        const key = match?.[2]
        const variants = (match?.[1] ? [match[1]] : ['c', 'm', 's']).map(
            (variant) =>
                variant === 'c' && withoutMicro.has(key) ? 'm' : variant,
        )
        if (
            !key ||
            !variants.every((variant) => artwork.has(`${variant}-${key}`))
        ) {
            throw new Error(
                `Filament couldn't find the icon "${name}" in ${setting}. Use a Heroicon or an icon from a registered set.`,
            )
        }
        for (const variant of variants) {
            bundledIcons[`heroicon-${variant}-${key}`] = artwork.get(
                `${variant}-${key}`,
            )
        }
    }

    if (!Array.isArray(bundled)) {
        throw new Error(
            'Filament expected `bundledIcons` to be a list of icon names.',
        )
    }
    for (const name of bundled) bundle(name, '`bundledIcons`')

    function replacements(aliases, setting) {
        const icons = {}
        for (const [alias, name] of Object.entries(aliases ?? {})) {
            if (!table.has(alias)) {
                throw new Error(
                    `Filament has no icon alias "${alias}" in \`${setting}\`.`,
                )
            }
            bundle(name, `\`${setting}['${alias}']\``)
            icons[alias] = name
        }
        return icons
    }

    const iconReplacements = replacements(aliases, 'iconAliases')
    const panelIconReplacements = Object.entries(panelAliases).map(
        ([panel, aliases]) => [
            panel,
            replacements(aliases, `panelIconAliases['${panel}']`),
        ],
    )
    for (const [alias, name] of table) {
        if (!Object.hasOwn(iconReplacements, alias)) {
            bundle(name, `the default for "${alias}"`)
        }
    }

    return {
        directories,
        modules,
        index: [
            `export const customIcons = [${packs.join(', ')}]`,
            `export const iconReplacements = ${JSON.stringify(iconReplacements)}`,
            `export const panelIconReplacements = ${JSON.stringify(panelIconReplacements)}`,
            `export const packageIconAliases = ${JSON.stringify(packageIconAliases)}`,
            `export const bundledIcons = ${JSON.stringify(bundledIcons)}`,
        ].join('\n'),
    }
}
