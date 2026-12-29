import { execFileSync } from 'node:child_process'
import {
    cpSync,
    existsSync,
    mkdirSync,
    readFileSync,
    rmSync,
    writeFileSync,
} from 'node:fs'
import { createRequire } from 'node:module'
import path from 'node:path'
import { pathToFileURL } from 'node:url'

import { iconModules } from './icons.js'

const packageName = '@filament-hq/ui'

/** The theme of panels that don't set their own, as a Vite input. */
export const defaultTheme = `node_modules/${packageName}/core/theme.css`

/**
 * The module that exports the schema components of the app's Filament
 * packages, merged into one `components` map, which `createPageResolver()`
 * registers.
 */
export const componentsModule = 'virtual:filament/components'

/** Filament's Laravel Rust crate and Laravel Go module names, whose `ui` is Filament's own. */
const filamentPackages = {
    rust: 'filament-laravel',
    go: 'github.com/filamentphp/filament-laravel-go',
}

/**
 * The language of the app in `root`, from its `Cargo.toml` or `go.mod`.
 *
 * @param {string} root
 * @returns {'rust' | 'go' | undefined}
 */
function appLanguage(root) {
    if (existsSync(path.join(root, 'Cargo.toml'))) {
        return 'rust'
    }

    if (existsSync(path.join(root, 'go.mod'))) {
        return 'go'
    }

    return undefined
}

/**
 * Runs a command in `root` and returns what it prints.
 *
 * @param {string} command
 * @param {string[]} commandArguments
 * @param {string} root
 * @returns {string}
 */
function runCommand(command, commandArguments, root) {
    return execFileSync(command, commandArguments, {
        cwd: root,
        encoding: 'utf8',
        maxBuffer: 256 * 1024 * 1024,
    })
}

/**
 * Finds the `ui` directory of the Rust crate or Go module `name` that the
 * app in `root` depends on, through Cargo or Go.
 *
 * @param {string} root
 * @param {string} name A crate's name, such as `filament-laravel`, or a module's path, such as `github.com/filamentphp/filament-laravel-go`.
 * @param {typeof runCommand} [run] Runs Cargo, rustc and Go.
 * @returns {string}
 */
export function findUi(root, name, run = runCommand) {
    let packageDirectory

    if (appLanguage(root) === 'rust') {
        const host = run('rustc', ['--print', 'host-tuple'], root).trim()
        // Filtering to the host platform avoids downloading other platforms' crates.
        const metadata = JSON.parse(
            run(
                'cargo',
                [
                    'metadata',
                    '--format-version',
                    '1',
                    '--filter-platform',
                    host,
                ],
                root,
            ),
        )
        const crate = metadata.packages.find(
            (dependency) => dependency.name === name,
        )

        packageDirectory = crate && path.dirname(crate.manifest_path)
    } else if (appLanguage(root) === 'go') {
        packageDirectory = JSON.parse(
            run('go', ['list', '-m', '-json', name], root),
        ).Dir
    }

    if (packageDirectory && existsSync(path.join(packageDirectory, 'ui'))) {
        return path.join(packageDirectory, 'ui')
    }

    throw new Error(
        `Filament could not find the \`ui\` directory of the Rust crate or Go module \`${name}\` used by ${root}. Pass its directory as \`path\`.`,
    )
}

/**
 * Resolves the `ui` directory to copy from: `{ path }` relative to `root`,
 * or the one in the Rust crate or Go module named `entry`. Without `entry`,
 * it's Filament's own.
 *
 * @param {string} root
 * @param {string | { path: string } | undefined} entry
 * @param {typeof runCommand} [run]
 * @returns {string}
 */
export function resolveUi(root, entry, run = runCommand) {
    if (typeof entry === 'object') {
        return path.resolve(root, entry.path)
    }

    if (entry !== undefined) {
        return findUi(root, entry, run)
    }

    const language = appLanguage(root)

    if (!language) {
        throw new Error(
            `Filament could not find a Cargo.toml or go.mod in ${root}. Pass the directory of its \`ui\` as \`path\`.`,
        )
    }

    return findUi(root, filamentPackages[language], run)
}

/**
 * The `package.json` of the `ui` directory at `source`.
 *
 * @param {string} source
 * @returns {{ name: string, files: string[], exports?: Record<string, unknown>, peerDependencies?: Record<string, string>, filamentIcons?: Record<string, string>, filamentIconAliases?: Record<string, string> }}
 */
export function readManifest(source) {
    const manifest = JSON.parse(
        readFileSync(path.join(source, 'package.json'), 'utf8'),
    )

    if (
        typeof manifest.name !== 'string' ||
        !/^(@[a-z0-9][a-z0-9._-]*\/)?[a-z0-9][a-z0-9._-]*$/.test(
            manifest.name,
        ) ||
        !Array.isArray(manifest.files)
    ) {
        throw new Error(
            `The \`package.json\` in ${source} needs an npm package \`name\` and the \`files\` it ships.`,
        )
    }

    manifest.files = manifest.files.map((entry) => {
        const shipped =
            typeof entry === 'string'
                ? path.normalize(entry).replace(/[\\/]+$/, '')
                : ''

        if (
            shipped === '' ||
            shipped === '.' ||
            path.isAbsolute(shipped) ||
            shipped === '..' ||
            shipped.startsWith(`..${path.sep}`)
        ) {
            throw new Error(
                `The \`files\` of the \`package.json\` in ${source} may only name paths inside its directory, not \`${entry}\`.`,
            )
        }

        return shipped
    })

    return manifest
}

/** The file that marks a directory in `node_modules` as one this plugin copied. */
const copiedMarker = '.filament-ui'

/**
 * Replaces `node_modules/<its name>` in `root` with the `package.json` and
 * `files` of the `ui` directory at `source`.
 *
 * @param {string} source
 * @param {string} root
 * @returns {string} The directory copied into.
 */
export function copyUi(source, root) {
    const manifest = readManifest(source)
    const destination = path.join(root, 'node_modules', manifest.name)

    if (
        existsSync(destination) &&
        !existsSync(path.join(destination, copiedMarker))
    ) {
        throw new Error(
            `${source} would replace \`node_modules/${manifest.name}\`, which this plugin didn't copy. Give its \`package.json\` another \`name\`, or delete that directory if an older version of this plugin copied it.`,
        )
    }

    rmSync(destination, { recursive: true, force: true })
    mkdirSync(destination, { recursive: true })
    writeFileSync(path.join(destination, copiedMarker), '')

    for (const entry of ['package.json', ...manifest.files]) {
        cpSync(path.join(source, entry), path.join(destination, entry), {
            recursive: true,
        })
    }

    return destination
}

/** Compiles Filament separately from the app's Tailwind prefix and theme. */
async function compileStyles(source, root) {
    const require = createRequire(path.join(root, 'package.json'))
    const { compile } = await import(
        pathToFileURL(require.resolve('@tailwindcss/node')).href
    )
    const directory = path.join(source, 'core')
    const files = ['components.css', 'theme.css']
    // Compile from the source tree, leaving the last good served CSS intact.
    const styles = await Promise.all(
        files.map(async (file) => {
            const compiler = await compile(
                readFileSync(path.join(directory, file), 'utf8'),
                {
                    base: directory,
                    onDependency() {},
                    customCssResolver: async (id) =>
                        id.startsWith('.') || path.isAbsolute(id)
                            ? undefined
                            : require.resolve(id),
                },
            )

            return compiler.build([])
        }),
    )

    const destinations = files.map((file) =>
        path.join(root, 'node_modules', packageName, 'core', file),
    )
    destinations.forEach((file, index) => writeFileSync(file, styles[index]))

    return destinations
}

/**
 * Copies, or deletes the copy of, the one file at `file` inside the `ui`
 * directory at `source` into `node_modules` in `root`, after it changed. It
 * ignores files outside the package's `files`, and copies everything again
 * when `package.json` changes, since its `files` may have.
 *
 * @param {string} source
 * @param {string} root
 * @param {string} file
 * @returns {string | null} The copy's path, or `null` when `file` doesn't ship.
 */
export function copyChangedFile(source, root, file) {
    const relativePath = path.relative(source, file)

    if (relativePath === 'package.json') {
        return path.join(copyUi(source, root), relativePath)
    }

    const manifest = readManifest(source)
    const ships = manifest.files.some((shipped) => {
        return (
            relativePath === shipped ||
            relativePath.startsWith(`${shipped}${path.sep}`)
        )
    })

    if (
        !ships ||
        relativePath.startsWith('..') ||
        path.isAbsolute(relativePath)
    ) {
        return null
    }

    const copied = path.join(root, 'node_modules', manifest.name, relativePath)

    if (existsSync(file)) {
        mkdirSync(path.dirname(copied), { recursive: true })
        cpSync(file, copied, { recursive: true })
    } else {
        rmSync(copied, { recursive: true, force: true })
    }

    return copied
}

/**
 * The source of {@link componentsModule}: each package's `components`
 * export, from its `./components` entry, merged in order, so a later
 * package's `type` replaces an earlier one's.
 *
 * @param {string[]} names The npm names of the packages that have one.
 * @returns {string}
 */
export function componentsSource(names) {
    const imports = names.map(
        (name, index) =>
            `import { components as package${index} } from ${JSON.stringify(`${name}/components`)}`,
    )
    const merged = names.map((_, index) => `...package${index}`).join(', ')

    return `${imports.join('\n')}\nexport const components = { ${merged} }\n`
}

/**
 * Splits a version into its `major.minor.patch` numbers and its prerelease
 * identifiers, such as `beta` and `24` in `0.1.0-beta.24`.
 *
 * @param {string} version
 * @returns {{ release: number[], prerelease: string[] }}
 */
function parseVersion(version) {
    const [withoutBuild] = version.split('+')
    const dash = withoutBuild.indexOf('-')
    const release = dash === -1 ? withoutBuild : withoutBuild.slice(0, dash)

    return {
        release: release.split('.').map(Number),
        prerelease: dash === -1 ? [] : withoutBuild.slice(dash + 1).split('.'),
    }
}

/**
 * Compares two versions as semver orders them: by release, then a
 * prerelease before its release, then prerelease identifiers in turn.
 *
 * @param {{ release: number[], prerelease: string[] }} first
 * @param {{ release: number[], prerelease: string[] }} second
 * @returns {number}
 */
function compareVersions(first, second) {
    for (let index = 0; index < 3; index++) {
        if (first.release[index] !== second.release[index]) {
            return first.release[index] - second.release[index]
        }
    }

    if (first.prerelease.length === 0 || second.prerelease.length === 0) {
        return second.prerelease.length - first.prerelease.length
    }

    for (
        let index = 0;
        index < Math.max(first.prerelease.length, second.prerelease.length);
        index++
    ) {
        const left = first.prerelease[index]
        const right = second.prerelease[index]

        if (left === undefined || right === undefined) {
            return left === undefined ? -1 : 1
        }

        if (left === right) {
            continue
        }

        const leftIsNumber = /^\d+$/.test(left)
        const rightIsNumber = /^\d+$/.test(right)

        // Numeric identifiers compare as numbers, and sort before other identifiers.
        if (leftIsNumber && rightIsNumber) {
            return Number(left) - Number(right)
        }

        if (leftIsNumber !== rightIsNumber) {
            return leftIsNumber ? -1 : 1
        }

        return left < right ? -1 : 1
    }

    return 0
}

/**
 * Whether `version` satisfies `range`, which is an exact version or a caret
 * range such as `^3.8.0`, the only forms Filament's peer dependencies use.
 *
 * As in npm, a prerelease satisfies a range only when the range has a
 * prerelease on the same `major.minor.patch`.
 *
 * @param {string} version
 * @param {string} range
 * @returns {boolean}
 */
export function satisfies(version, range) {
    if (!range.startsWith('^')) {
        return version === range
    }

    const installed = parseVersion(version)
    const required = parseVersion(range.slice(1))

    if (
        installed.prerelease.length > 0 &&
        (required.prerelease.length === 0 ||
            installed.release.some(
                (part, index) => part !== required.release[index],
            ))
    ) {
        return false
    }

    // A caret range allows changes after the first non-zero part, as npm's does.
    const fixed = required.release.findIndex((part) => part !== 0)
    const fixedParts = fixed === -1 ? 3 : fixed + 1

    for (let index = 0; index < fixedParts; index++) {
        if (installed.release[index] !== required.release[index]) {
            return false
        }
    }

    return compareVersions(installed, required) >= 0
}

/**
 * Throws when the app's installed versions of the peer dependencies of the
 * `ui` directory at `source`, such as React, Inertia and UI SDK, don't match
 * the ones it was built for.
 *
 * @param {string} source
 * @param {string} root
 */
export function checkPeerDependencies(source, root) {
    const { name, peerDependencies = {} } = readManifest(source)
    const mismatched = Object.entries(peerDependencies).filter(
        ([name, range]) => {
            const manifest = path.join(
                root,
                'node_modules',
                name,
                'package.json',
            )

            return (
                !existsSync(manifest) ||
                !satisfies(
                    JSON.parse(readFileSync(manifest, 'utf8')).version,
                    range,
                )
            )
        },
    )

    if (mismatched.length > 0) {
        throw new Error(
            `${name === packageName ? "Filament's frontend" : `The Filament package \`${name}\``} needs other versions of its dependencies. Run:\n\n    npm install ${mismatched.map(([name, range]) => `${name}@${range}`).join(' ')}\n`,
        )
    }
}

/**
 * Copies the `ui` directories of Filament and of `packages` into
 * `node_modules`, under their `package.json` names, then checks their peer
 * dependencies. Without `path`, Filament's own comes from Filament's Laravel Rust
 * crate or Laravel Go module the app depends on.
 *
 * @param {string} root
 * @param {{ path?: string, packages?: (string | { path: string })[] }} [options]
 * @returns {{ source: string, name: string, watched: boolean, components: boolean, filamentIcons?: Record<string, string>, filamentIconAliases?: Record<string, string> }[]}
 */
export function copyPackages(root, options = {}) {
    const entries = [
        options.path === undefined ? undefined : { path: options.path },
        ...(options.packages ?? []),
    ]
    const copied = entries.map((entry, index) => {
        const source = resolveUi(root, entry)
        const manifest = readManifest(source)

        if (index > 0 && manifest.name === packageName) {
            throw new Error(
                `The Filament package in ${source} can't be named \`${packageName}\`, which is Filament's own.`,
            )
        }

        copyUi(source, root)

        return {
            source,
            name: manifest.name,
            filamentIcons: manifest.filamentIcons,
            filamentIconAliases: manifest.filamentIconAliases,
            watched: typeof entry === 'object',
            components:
                index > 0 &&
                Object.hasOwn(manifest.exports ?? {}, './components'),
        }
    })

    const names = copied.map(({ name }) => name)
    const duplicate = names.find((name, index) => names.indexOf(name) !== index)

    if (duplicate) {
        throw new Error(`Two Filament packages are named \`${duplicate}\`.`)
    }

    for (const { source } of copied) {
        checkPeerDependencies(source, root)
    }

    return copied
}

/**
 * Copies Filament's frontend, and that of each Filament package in
 * `packages`, into `node_modules` before each dev server start and build,
 * and adds the default panel theme to the build's inputs. Each package is a
 * Rust crate's name or Go module's path, whose `ui` directory has a
 * `package.json` with its npm `name`, its `files`, and a `./components`
 * export of its schema components, or `{ path }` to a local `ui` directory.
 * {@link componentsModule} exports their components, which
 * `createPageResolver()` registers. Directories given as `path` are copied
 * again file by file as they change, so the dev server picks up edits.
 *
 * @param {import('./index.js').FilamentOptions} [options]
 * @returns {import('vite').Plugin[]}
 */
export default function filament(options = {}) {
    let root
    let copied = []
    let icons
    const resolvedComponentsModule = `\0${componentsModule}`

    const copy = {
        name: 'filament-hq:ui',
        enforce: 'pre',
        config(config) {
            root = path.resolve(config.root ?? process.cwd())
            copied = copyPackages(root, options)
            icons = iconModules(root, copied, options.icons, {
                aliases: options.iconAliases,
                panelAliases: options.panelIconAliases,
                bundled: options.bundledIcons,
                ui: copied[0].source,
            })
            const names = copied.map(({ name }) => name)

            return {
                // Vite compiles the packages' TypeScript source like the app's own.
                optimizeDeps: { exclude: names },
                ssr: { noExternal: names },
            }
        },
        resolveId(id) {
            if (icons.modules.has(id)) return `\0${id}`
            return id === componentsModule
                ? resolvedComponentsModule
                : undefined
        },
        load(id) {
            // Vite appends its dependency version to the client request, but not SSR.
            if (
                id
                    .split('?', 1)[0]
                    .endsWith(
                        `/node_modules/${packageName}/react/custom-icons.ts`,
                    )
            ) {
                return icons.index
            }
            if (id.startsWith('\0virtual:filament/icons/')) {
                return icons.modules.get(id.slice(1))
            }
            if (id !== resolvedComponentsModule) {
                return undefined
            }

            return componentsSource(
                copied
                    .filter(({ components }) => components)
                    .map(({ name }) => name),
            )
        },
        async configResolved() {
            await compileStyles(copied[0].source, root)
        },
        configureServer(server) {
            const updateIcons = (file) => {
                if (
                    file.endsWith('.svg') &&
                    icons.directories.has(path.dirname(file))
                ) {
                    return server.restart()
                }
            }
            for (const directory of icons.directories)
                server.watcher.add(directory)
            server.watcher.on('add', updateIcons)
            server.watcher.on('change', updateIcons)
            server.watcher.on('unlink', updateIcons)

            for (const { source, name, watched } of copied) {
                if (!watched) {
                    continue
                }

                let updates = Promise.resolve()

                const update = (file) => {
                    updates = updates.then(async () => {
                        // A failed copy, such as during a branch switch, mustn't crash the dev server.
                        try {
                            const relativePath = path.relative(source, file)

                            // Package names and component exports are resolved during configuration.
                            if (relativePath === 'package.json') {
                                await server.restart()

                                return
                            }

                            let changedFiles

                            if (
                                name === packageName &&
                                relativePath.startsWith(`core${path.sep}`) &&
                                relativePath.endsWith('.css')
                            ) {
                                changedFiles = await compileStyles(source, root)
                            } else {
                                const copiedFile = copyChangedFile(
                                    source,
                                    root,
                                    file,
                                )

                                if (copiedFile === null) return

                                changedFiles = [copiedFile]
                            }

                            // Vite doesn't watch `node_modules`, so reload the copied file's modules here.
                            for (const changedFile of changedFiles) {
                                const modules =
                                    server.moduleGraph.getModulesByFile(
                                        changedFile,
                                    )

                                for (const module of modules ?? []) {
                                    await server.reloadModule(module)
                                }
                            }
                        } catch (error) {
                            server.config.logger.error(
                                `Filament couldn't copy ${file}: ${error instanceof Error ? error.message : error}`,
                                { timestamp: true, error },
                            )
                        }
                    })

                    return updates
                }

                server.watcher.add(source)
                server.watcher.on('add', update)
                server.watcher.on('change', update)
                server.watcher.on('unlink', update)
            }
        },
    }

    // Adds the theme when the client build starts, after every plugin, such as
    // `laravel-vite-plugin`, has set the app's own inputs.
    const themeInput = {
        name: 'filament-hq:theme-input',
        apply: 'build',
        applyToEnvironment: (environment) => environment.name === 'client',
        options(inputOptions) {
            const { input } = inputOptions

            inputOptions.input =
                input && typeof input === 'object' && !Array.isArray(input)
                    ? { ...input, 'filament-theme': defaultTheme }
                    : [...[input ?? []].flat(), defaultTheme]
        },
    }

    return [copy, themeInput]
}
