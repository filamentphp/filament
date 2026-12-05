import assert from 'node:assert/strict'
import { mkdirSync, mkdtempSync, readdirSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import path from 'node:path'
import { test } from 'node:test'

import filament, {
    checkPeerDependencies,
    copyUi,
    defaultTheme,
    satisfies,
} from './index.js'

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
        JSON.stringify({ files: ['core', 'react'] }),
    )
    writeFileSync(path.join(source, 'core', 'index.css'), '')
    writeFileSync(path.join(source, 'react', 'index.tsx'), '')
    writeFileSync(path.join(source, 'vite-plugin', 'index.js'), '')
    writeFileSync(path.join(source, 'README.md'), '')

    mkdirSync(path.join(destination, 'core'), { recursive: true })
    writeFileSync(path.join(destination, 'core', 'removed.css'), '')

    assert.equal(copyUi(source, root), destination)
    assert.deepEqual(readdirSync(destination).sort(), [
        'core',
        'package.json',
        'react',
    ])
    assert.deepEqual(readdirSync(path.join(destination, 'core')), ['index.css'])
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
