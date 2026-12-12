import assert from 'node:assert/strict'
import {
    existsSync,
    mkdirSync,
    mkdtempSync,
    readdirSync,
    readFileSync,
    rmSync,
    writeFileSync,
} from 'node:fs'
import { tmpdir } from 'node:os'
import path from 'node:path'
import { test } from 'node:test'

import filament, {
    checkPeerDependencies,
    componentsModule,
    copyChangedFile,
    copyPackages,
    copyUi,
    defaultTheme,
    findUi,
    resolveUi,
    satisfies,
} from './index.js'

/** Writes `files`, by path relative to `directory`, creating directories. */
function write(directory, files) {
    for (const [file, content] of Object.entries(files)) {
        mkdirSync(path.dirname(path.join(directory, file)), { recursive: true })
        writeFileSync(
            path.join(directory, file),
            typeof content === 'string' ? content : JSON.stringify(content),
        )
    }
}

test('`copyUi()` replaces the copy with only the package manifest and its `files`', () => {
    const directory = mkdtempSync(path.join(tmpdir(), 'filament-ui-'))
    const source = path.join(directory, 'ui')
    const root = path.join(directory, 'app')
    const destination = path.join(root, 'node_modules', '@filament-hq', 'ui')

    mkdirSync(path.join(source, 'core'), { recursive: true })
    mkdirSync(path.join(source, 'react'), { recursive: true })
    mkdirSync(path.join(source, 'vite-plugin'), { recursive: true })
    writeFileSync(
        path.join(source, 'package.json'),
        JSON.stringify({ name: '@filament-hq/ui', files: ['core', 'react'] }),
    )
    writeFileSync(path.join(source, 'core', 'index.css'), '')
    writeFileSync(path.join(source, 'react', 'index.tsx'), '')
    writeFileSync(path.join(source, 'vite-plugin', 'index.js'), '')
    writeFileSync(path.join(source, 'README.md'), '')

    mkdirSync(path.join(destination, 'core'), { recursive: true })
    writeFileSync(path.join(destination, '.filament-ui'), '')
    writeFileSync(path.join(destination, 'core', 'removed.css'), '')

    assert.equal(copyUi(source, root), destination)
    assert.deepEqual(readdirSync(destination).sort(), [
        '.filament-ui',
        'core',
        'package.json',
        'react',
    ])
    assert.deepEqual(readdirSync(path.join(destination, 'core')), ['index.css'])
})

test("`copyUi()` refuses `files` outside the package and packages it didn't copy", () => {
    const directory = mkdtempSync(path.join(tmpdir(), 'filament-ui-'))
    const source = path.join(directory, 'ui')
    const root = path.join(directory, 'app')

    for (const entry of ['../../resources', '/etc', '.', '']) {
        write(source, { 'package.json': { name: 'evil', files: [entry] } })
        assert.throws(() => copyUi(source, root), /only name paths inside/)
    }

    write(source, { 'package.json': { name: 'rEACT', files: ['dist/'] } })
    assert.throws(() => copyUi(source, root), /needs an npm package `name`/)

    assert.equal(existsSync(path.join(directory, 'resources')), false)

    write(source, {
        'package.json': { name: 'react', files: ['dist/'] },
        'dist/index.js': '',
    })
    write(root, { 'node_modules/react/index.js': 'real' })
    assert.throws(() => copyUi(source, root), /which this plugin didn't copy/)
    assert.equal(
        readFileSync(path.join(root, 'node_modules/react/index.js'), 'utf8'),
        'real',
    )

    write(source, { 'package.json': { name: 'rating', files: ['dist/'] } })
    const destination = copyUi(source, root)
    write(source, { 'dist/rating.js': 'stars' })
    assert.equal(
        copyChangedFile(source, root, path.join(source, 'dist/rating.js')),
        path.join(destination, 'dist/rating.js'),
    )
    assert.equal(
        readFileSync(path.join(destination, 'dist/rating.js'), 'utf8'),
        'stars',
    )
    // Copies it made itself it replaces again.
    assert.equal(copyUi(source, root), destination)
})

test('`satisfies()` matches exact versions and caret ranges like npm', () => {
    assert.equal(satisfies('0.1.0-beta.24', '0.1.0-beta.24'), true)
    assert.equal(satisfies('0.1.0-beta.25', '0.1.0-beta.24'), false)
    assert.equal(satisfies('3.11.0', '^3.8.0'), true)
    assert.equal(satisfies('3.7.9', '^3.8.0'), false)
    assert.equal(satisfies('4.0.0', '^3.8.0'), false)
    assert.equal(satisfies('19.3.1', '^19.0.0'), true)
    assert.equal(satisfies('0.2.1', '^0.2.0'), true)
    assert.equal(satisfies('0.3.0', '^0.2.0'), false)
})

test('`satisfies()` accepts a prerelease only when the range has one on the same version, like npm', () => {
    assert.equal(satisfies('0.1.0-beta.25', '^0.1.0-beta.24'), true)
    assert.equal(satisfies('0.1.0-beta.100', '^0.1.0-beta.24'), true)
    assert.equal(satisfies('0.1.0-beta.23', '^0.1.0-beta.24'), false)
    assert.equal(satisfies('0.1.0-alpha.30', '^0.1.0-beta.24'), false)
    assert.equal(satisfies('0.1.0', '^0.1.0-beta.24'), true)
    assert.equal(satisfies('0.1.3', '^0.1.0-beta.24'), true)
    assert.equal(satisfies('0.1.3-beta.1', '^0.1.0-beta.24'), false)
    assert.equal(satisfies('0.2.0', '^0.1.0-beta.24'), false)
    assert.equal(satisfies('3.9.0-beta.1', '^3.8.0'), false)
    assert.equal(satisfies('3.8.0-rc.1', '^3.8.0'), false)
    assert.equal(satisfies('4.0.0-rc.1', '^3.8.0'), false)
    assert.equal(satisfies('3.9.0+build.5', '^3.8.0'), true)
})

test('`checkPeerDependencies()` names every missing or mismatched package in one command', () => {
    const directory = mkdtempSync(path.join(tmpdir(), 'filament-ui-'))
    const root = path.join(directory, 'app')
    const install = (name, version) => {
        mkdirSync(path.join(root, 'node_modules', name), { recursive: true })
        writeFileSync(
            path.join(root, 'node_modules', name, 'package.json'),
            JSON.stringify({ version }),
        )
    }

    writeFileSync(
        path.join(directory, 'package.json'),
        JSON.stringify({
            name: '@filament-hq/ui',
            files: [],
            peerDependencies: {
                react: '^19.0.0',
                '@inertiajs/react': '^3.8.0',
                '@ui-sdk/react': '0.1.0-beta.24',
            },
        }),
    )
    install('react', '19.3.1')
    install('@inertiajs/react', '3.7.0')

    assert.throws(
        () => checkPeerDependencies(directory, root),
        /npm install @inertiajs\/react@\^3\.8\.0 @ui-sdk\/react@0\.1\.0-beta\.24\n/,
    )

    install('@inertiajs/react', '3.11.0')
    install('@ui-sdk/react', '0.1.0-beta.24')
    assert.doesNotThrow(() => checkPeerDependencies(directory, root))
})

test("`filament()` adds the default theme to the client build without dropping the app's inputs", () => {
    const themeInput = filament().find(
        (plugin) => plugin.name === 'filament-hq:theme-input',
    )
    const inputsAfter = (input) => {
        const inputOptions = { input }

        themeInput.options(inputOptions)

        return inputOptions.input
    }

    assert.equal(themeInput.apply, 'build')
    assert.equal(themeInput.applyToEnvironment({ name: 'client' }), true)
    assert.equal(themeInput.applyToEnvironment({ name: 'ssr' }), false)
    assert.deepEqual(
        inputsAfter(['resources/css/app.css', 'resources/js/app.tsx']),
        ['resources/css/app.css', 'resources/js/app.tsx', defaultTheme],
    )
    assert.deepEqual(inputsAfter('resources/js/app.tsx'), [
        'resources/js/app.tsx',
        defaultTheme,
    ])
    assert.deepEqual(inputsAfter({ app: 'resources/js/app.tsx' }), {
        app: 'resources/js/app.tsx',
        'filament-theme': defaultTheme,
    })
    assert.deepEqual(inputsAfter(undefined), [defaultTheme])
})

test('`filament()` logs a failed copy while watching instead of crashing the dev server', async () => {
    const directory = mkdtempSync(path.join(tmpdir(), 'filament-ui-'))
    const source = path.join(directory, 'ui')
    const root = path.join(directory, 'app')

    mkdirSync(path.join(source, 'core'), { recursive: true })
    mkdirSync(root, { recursive: true })
    writeFileSync(
        path.join(source, 'package.json'),
        JSON.stringify({ name: '@filament-hq/ui', files: ['core'] }),
    )
    writeFileSync(path.join(source, 'core', 'theme.css'), '')

    const copy = filament({ path: '../ui' }).find(
        (plugin) => plugin.name === 'filament-hq:ui',
    )
    const handlers = {}
    const errors = []

    copy.config({ root })
    copy.configureServer({
        config: { logger: { error: (message) => errors.push(message) } },
        moduleGraph: { getModulesByFile: () => undefined },
        reloadModule: async () => {},
        watcher: {
            add: () => {},
            on: (event, handler) => {
                handlers[event] = handler
            },
        },
    })

    rmSync(path.join(source, 'package.json'))

    await assert.doesNotReject(
        handlers.change(path.join(source, 'core', 'theme.css')),
    )
    assert.equal(errors.length, 1)
    assert.match(errors[0], /Filament couldn't copy .*theme\.css/)
})

test("`findUi()` finds the `ui` directory of a Rust crate through Cargo's metadata", () => {
    const directory = mkdtempSync(path.join(tmpdir(), 'filament-ui-'))
    const root = path.join(directory, 'app')
    const crate = path.join(directory, 'registry', 'filament-maps-1.0.0')
    const commands = []

    write(root, { 'Cargo.toml': '' })
    write(crate, { 'Cargo.toml': '', 'ui/package.json': {} })

    const run = (command, commandArguments, cwd) => {
        commands.push([command, ...commandArguments].join(' '))
        assert.equal(cwd, root)

        return command === 'rustc'
            ? 'x86_64-unknown-linux-gnu\n'
            : JSON.stringify({
                  packages: [
                      {
                          name: 'filament-maps',
                          manifest_path: path.join(crate, 'Cargo.toml'),
                      },
                  ],
              })
    }

    assert.equal(findUi(root, 'filament-maps', run), path.join(crate, 'ui'))
    assert.deepEqual(commands, [
        'rustc --print host-tuple',
        'cargo metadata --format-version 1 --filter-platform x86_64-unknown-linux-gnu',
    ])
    assert.throws(
        () => findUi(root, 'filament-charts', run),
        /`ui` directory of the Rust crate or Go module `filament-charts`/,
    )
})

test('`findUi()` finds the `ui` directory of a Go module through `go list`', () => {
    const directory = mkdtempSync(path.join(tmpdir(), 'filament-ui-'))
    const root = path.join(directory, 'app')
    const module = path.join(directory, 'mod', 'maps@v1.0.0')
    const commands = []

    write(root, { 'go.mod': '' })
    write(module, { 'ui/package.json': {} })

    const run = (command, commandArguments) => {
        commands.push([command, ...commandArguments].join(' '))

        return JSON.stringify({ Dir: module })
    }

    assert.equal(
        findUi(root, 'example.com/filament-maps', run),
        path.join(module, 'ui'),
    )
    assert.deepEqual(commands, ['go list -m -json example.com/filament-maps'])
})

test("`resolveUi()` takes a `{ path }` relative to the root, and defaults to Filament's own package", () => {
    const directory = mkdtempSync(path.join(tmpdir(), 'filament-ui-'))
    const root = path.join(directory, 'app')
    const names = []
    const run = (command, commandArguments) => {
        names.push(commandArguments.at(-1))

        return JSON.stringify({ Dir: directory })
    }

    write(root, { 'go.mod': '' })
    write(directory, { 'ui/package.json': {} })

    assert.equal(
        resolveUi(root, { path: '../maps/ui' }, run),
        path.join(directory, 'maps', 'ui'),
    )
    assert.equal(resolveUi(root, undefined, run), path.join(directory, 'ui'))
    assert.equal(
        resolveUi(root, 'example.com/maps', run),
        path.join(directory, 'ui'),
    )
    assert.deepEqual(names, [
        'github.com/filamentphp/filament-laravel-go',
        'example.com/maps',
    ])
})

test("`copyPackages()` copies Filament's and each package's `ui` under its own name, and checks their peer dependencies", () => {
    const directory = mkdtempSync(path.join(tmpdir(), 'filament-ui-'))
    const root = path.join(directory, 'app')

    write(directory, {
        'ui/package.json': { name: '@filament-hq/ui', files: ['core'] },
        'ui/core/theme.css': '',
        'maps/ui/package.json': {
            name: '@acme/filament-maps',
            files: ['react'],
            exports: { './components': './react/components.ts' },
            peerDependencies: { react: '^19.0.0' },
        },
        'maps/ui/react/components.ts': 'export const components = {}',
        'maps/ui/README.md': '',
    })
    write(root, { 'node_modules/react/package.json': { version: '19.3.1' } })

    assert.deepEqual(
        copyPackages(root, {
            path: '../ui',
            packages: [{ path: '../maps/ui' }],
        }).map(({ name, components }) => [name, components]),
        [
            ['@filament-hq/ui', false],
            ['@acme/filament-maps', true],
        ],
    )
    assert.deepEqual(
        readdirSync(
            path.join(root, 'node_modules', '@acme', 'filament-maps'),
        ).sort(),
        ['.filament-ui', 'package.json', 'react'],
    )
    assert.ok(
        existsSync(
            path.join(
                root,
                'node_modules',
                '@filament-hq',
                'ui',
                'core',
                'theme.css',
            ),
        ),
    )

    write(root, { 'node_modules/react/package.json': { version: '18.3.1' } })
    assert.throws(
        () =>
            copyPackages(root, {
                path: '../ui',
                packages: [{ path: '../maps/ui' }],
            }),
        /The Filament package `@acme\/filament-maps` needs other versions[\s\S]*npm install react@\^19\.0\.0/,
    )
    assert.throws(
        () =>
            copyPackages(root, {
                path: '../ui',
                packages: [{ path: '../ui' }],
            }),
        /can't be named `@filament-hq\/ui`/,
    )
})

test("`copyChangedFile()` copies or deletes only the changed file, and ignores files that the package doesn't ship", () => {
    const directory = mkdtempSync(path.join(tmpdir(), 'filament-ui-'))
    const source = path.join(directory, 'ui')
    const root = path.join(directory, 'app')
    const destination = path.join(root, 'node_modules', '@acme', 'maps')

    write(source, {
        'package.json': { name: '@acme/maps', files: ['react', 'theme.css'] },
        'react/map.tsx': 'one',
        'react/marker.tsx': 'one',
        'theme.css': '',
        'tests/map.test.ts': '',
    })
    copyUi(source, root)

    // A file written to the copy stays: only the changed file is copied.
    write(destination, { 'react/untouched.tsx': 'kept' })
    write(source, { 'react/map.tsx': 'two', 'react/nested/pin.tsx': 'new' })

    assert.equal(
        copyChangedFile(source, root, path.join(source, 'react', 'map.tsx')),
        path.join(destination, 'react', 'map.tsx'),
    )
    copyChangedFile(
        source,
        root,
        path.join(source, 'react', 'nested', 'pin.tsx'),
    )
    assert.equal(
        readFileSync(path.join(destination, 'react', 'map.tsx'), 'utf8'),
        'two',
    )
    assert.equal(
        readFileSync(
            path.join(destination, 'react', 'nested', 'pin.tsx'),
            'utf8',
        ),
        'new',
    )
    assert.ok(existsSync(path.join(destination, 'react', 'untouched.tsx')))

    rmSync(path.join(source, 'react', 'marker.tsx'))
    copyChangedFile(source, root, path.join(source, 'react', 'marker.tsx'))
    assert.equal(
        existsSync(path.join(destination, 'react', 'marker.tsx')),
        false,
    )

    assert.equal(
        copyChangedFile(
            source,
            root,
            path.join(source, 'tests', 'map.test.ts'),
        ),
        null,
    )
    assert.equal(
        copyChangedFile(source, root, path.join(source, 'reactive.ts')),
        null,
    )
    assert.equal(
        copyChangedFile(source, root, path.join(directory, 'other.ts')),
        null,
    )
    assert.equal(existsSync(path.join(destination, 'tests')), false)

    // A new `package.json` copies everything again, as its `files` may have changed.
    write(source, {
        'package.json': { name: '@acme/maps', files: ['theme.css'] },
    })
    copyChangedFile(source, root, path.join(source, 'package.json'))
    assert.deepEqual(readdirSync(destination).sort(), [
        '.filament-ui',
        'package.json',
        'theme.css',
    ])
})

test(`\`filament()\` serves \`${componentsModule}\`, merging the packages' components in order`, () => {
    const directory = mkdtempSync(path.join(tmpdir(), 'filament-ui-'))
    const root = path.join(directory, 'app')

    write(directory, {
        'ui/package.json': { name: '@filament-hq/ui', files: [] },
        'maps/package.json': {
            name: '@acme/maps',
            files: [],
            exports: { './components': './components.ts' },
        },
        'plain/package.json': { name: 'plain', files: [] },
        'charts/package.json': {
            name: 'charts',
            files: [],
            exports: { './components': './components.ts' },
        },
    })
    mkdirSync(root)

    const copy = filament({
        path: '../ui',
        packages: [
            { path: '../maps' },
            { path: '../plain' },
            { path: '../charts' },
        ],
    }).find((plugin) => plugin.name === 'filament-hq:ui')
    const config = copy.config({ root })

    assert.deepEqual(config.optimizeDeps.exclude, [
        '@filament-hq/ui',
        '@acme/maps',
        'plain',
        'charts',
    ])
    assert.equal(copy.resolveId('./other'), undefined)

    const id = copy.resolveId(componentsModule)

    assert.equal(
        copy.load(id),
        'import { components as package0 } from "@acme/maps/components"\n' +
            'import { components as package1 } from "charts/components"\n' +
            'export const components = { ...package0, ...package1 }\n',
    )
    assert.equal(copy.load('/other.ts'), undefined)
})

test('`filament()` picks up a components export added to a watched package', async () => {
    const directory = mkdtempSync(path.join(tmpdir(), 'filament-ui-'))
    const root = path.join(directory, 'app')
    const manifest = { name: 'maps', files: ['components.ts'] }
    write(directory, {
        'ui/package.json': { name: '@filament-hq/ui', files: [] },
        'maps/package.json': manifest,
        'maps/components.ts': 'export const components = {}',
    })
    mkdirSync(root)

    const [copy] = filament({ path: '../ui', packages: [{ path: '../maps' }] })
    const changes = []
    copy.config({ root })
    copy.configureServer({
        watcher: {
            add() {},
            on(event, handler) {
                if (event === 'change') changes.push(handler)
            },
        },
        moduleGraph: { getModulesByFile: () => undefined },
        restart: () => copy.config({ root }),
    })
    const id = copy.resolveId(componentsModule)
    assert.doesNotMatch(copy.load(id), /maps\/components/)

    write(directory, {
        'maps/package.json': {
            ...manifest,
            exports: { './components': './components.ts' },
        },
    })
    for (const change of changes) {
        await change(path.join(directory, 'maps', 'package.json'))
    }
    assert.match(copy.load(id), /maps\/components/)
})

test(`\`filament()\` serves an empty \`${componentsModule}\` without packages`, () => {
    const directory = mkdtempSync(path.join(tmpdir(), 'filament-ui-'))
    const root = path.join(directory, 'app')

    write(directory, {
        'ui/package.json': { name: '@filament-hq/ui', files: [] },
    })
    mkdirSync(root)

    const copy = filament({ path: '../ui' }).find(
        (plugin) => plugin.name === 'filament-hq:ui',
    )

    copy.config({ root })
    assert.equal(
        copy.load(copy.resolveId(componentsModule)),
        '\nexport const components = {  }\n',
    )
})
