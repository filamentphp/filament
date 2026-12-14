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

/** Index trusted sources at build time. Runtime keys never become import paths. */
export function iconModules(root, packages, options = {}) {
    const directories = new Set()
    const modules = new Map()
    const packs = []
    const prefixes = new Set(['heroicon'])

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
                if (
                    [
                        'arrow-up',
                        'arrow-down',
                        'arrow-right',
                        'external-link',
                    ].includes(name)
                ) {
                    throw new Error(`Reserved Filament icon name: ${name}.`)
                }
                const svg = icons.get(key)
                if (/<style\b/i.test(svg)) {
                    throw new Error(
                        `Use inline SVG attributes instead of embedded styles in the Filament icon ${name}.`,
                    )
                }
                pack[name] = scopeIds(svg)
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

    return {
        directories,
        modules,
        index: `export const customIcons = [${packs.join(', ')}]`,
    }
}
