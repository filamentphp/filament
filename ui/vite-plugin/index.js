import { execFileSync } from 'node:child_process'
import { cpSync, existsSync, mkdirSync, readFileSync, rmSync } from 'node:fs'
import path from 'node:path'

const packageName = '@filament-hq/ui'

/**
 * Finds the `ui` directory of the Filament Rust crate or Go module that the
 * app in `root` depends on.
 *
 * @param {string} root
 * @returns {string}
 */
export function findUi(root) {
    let packageDirectory

    if (existsSync(path.join(root, 'Cargo.toml'))) {
        const host = execFileSync('rustc', ['--print', 'host-tuple'], {
            cwd: root,
            encoding: 'utf8',
        }).trim()
        // Filtering to the host platform avoids downloading other platforms' crates.
        const metadata = JSON.parse(
            execFileSync(
                'cargo',
                [
                    'metadata',
                    '--format-version',
                    '1',
                    '--filter-platform',
                    host,
                ],
                { cwd: root, encoding: 'utf8', maxBuffer: 256 * 1024 * 1024 },
            ),
        )
        const crate = metadata.packages.find(
            (dependency) => dependency.name === 'filament-rust',
        )

        packageDirectory = crate && path.dirname(crate.manifest_path)
    } else if (existsSync(path.join(root, 'go.mod'))) {
        packageDirectory = JSON.parse(
            execFileSync(
                'go',
                ['list', '-m', '-json', 'github.com/filamentphp/filament-go'],
                { cwd: root, encoding: 'utf8' },
            ),
        ).Dir
    }

    if (packageDirectory && existsSync(path.join(packageDirectory, 'ui'))) {
        return path.join(packageDirectory, 'ui')
    }

    throw new Error(
        `Filament could not find the \`ui\` directory of the Filament Rust crate or Go module used by ${root}. Pass it as \`path\`.`,
    )
}

/**
 * Resolves the `ui` directory to copy from: `uiPath` relative to `root` when
 * given, otherwise the one in the installed Filament package.
 *
 * @param {string} root
 * @param {string | undefined} uiPath
 * @returns {string}
 */
export function resolveUi(root, uiPath) {
    return uiPath === undefined ? findUi(root) : path.resolve(root, uiPath)
}

/**
 * Replaces `node_modules/@filament-hq/ui` in `root` with the `package.json`
 * and `files` of the `ui` directory at `source`.
 *
 * @param {string} source
 * @param {string} root
 * @returns {string} The directory copied into.
 */
export function copyUi(source, root) {
    const manifest = JSON.parse(
        readFileSync(path.join(source, 'package.json'), 'utf8'),
    )
    const destination = path.join(root, 'node_modules', packageName)

    rmSync(destination, { recursive: true, force: true })
    mkdirSync(destination, { recursive: true })

    for (const entry of ['package.json', ...manifest.files]) {
        cpSync(path.join(source, entry), path.join(destination, entry), {
            recursive: true,
        })
    }

    return destination
}

/**
 * Copies Filament's frontend into `node_modules/@filament-hq/ui` before each
 * dev server start and build. With `path`, it also copies again whenever a
 * file there changes, so the dev server picks up edits.
 *
 * @param {{ path?: string }} [options]
 * @returns {import('vite').Plugin}
 */
export default function filament(options = {}) {
    let root
    let source
    let destination

    return {
        name: 'filament-hq:ui',
        enforce: 'pre',
        config(config) {
            root = path.resolve(config.root ?? process.cwd())

            source = resolveUi(root, options.path)
            destination = copyUi(source, root)

            return {
                // Vite compiles the package's TypeScript source like the app's own.
                optimizeDeps: { exclude: [packageName] },
                ssr: { noExternal: [packageName] },
            }
        },
        configureServer(server) {
            if (options.path === undefined) {
                return
            }

            const update = async (file) => {
                const relativePath = path.relative(source, file)

                if (
                    relativePath.startsWith('..') ||
                    path.isAbsolute(relativePath)
                ) {
                    return
                }

                copyUi(source, root)

                // Vite doesn't watch `node_modules`, so reload the copied file's modules here.
                const modules = server.moduleGraph.getModulesByFile(
                    path.join(destination, relativePath),
                )

                for (const module of modules ?? []) {
                    await server.reloadModule(module)
                }
            }

            server.watcher.add(source)
            server.watcher.on('add', update)
            server.watcher.on('change', update)
            server.watcher.on('unlink', update)
        },
    }
}
