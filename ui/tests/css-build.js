// Run from an installed demo: `node --test ../../ui/tests/css-build.js`.
import assert from 'node:assert/strict'
import {
    cpSync,
    mkdtempSync,
    readFileSync,
    rmSync,
    writeFileSync,
} from 'node:fs'
import { createRequire } from 'node:module'
import { tmpdir } from 'node:os'
import path from 'node:path'
import { test } from 'node:test'
import { fileURLToPath, pathToFileURL } from 'node:url'

import filament from '../vite-plugin/index.js'

test('CSS entry points compile independently of an application Tailwind prefix and scale', async () => {
    const root = process.cwd()
    const source = fileURLToPath(new URL('../', import.meta.url))
    const require = createRequire(path.join(root, 'package.json'))
    const { compile } = await import(
        pathToFileURL(require.resolve('@tailwindcss/node')).href
    )
    const [plugin] = filament({ path: source })

    plugin.config({ root })
    await plugin.configResolved()

    for (const entry of ['components', 'theme']) {
        const css = readFileSync(
            path.join(
                root,
                'node_modules/@filament-hq/ui/core',
                `${entry}.css`,
            ),
            'utf8',
        )

        assert.doesNotMatch(css, /@(apply|theme|reference)\b/)
        assert.match(css, /\[data-slot\]\[hidden\]/)
        assert.doesNotMatch(css, /--spacing\s*:/)
    }

    const compiler = await compile(
        `@layer ui-sdk, theme, base, filament, components, utilities;
        @import 'tailwindcss' prefix(tw) source(none);
        @import '@filament-hq/ui/components.css';
        @theme { --spacing: 0.5rem; }
        .application { @apply tw:flex tw:gap-8; }`,
        { base: root, onDependency() {} },
    )
    const css = compiler.build([])

    // Both systems keep their own density, and the host prefix compiles normally.
    assert.match(css, /--tw-spacing:\s*0\.5rem/)
    assert.match(css, /gap:\s*calc\(var\(--tw-spacing\)\s*\*\s*8\)/)
    assert.match(css, /gap:\s*calc\(var\(--fi-spacing\)\s*\*\s*6\)/)
    assert.doesNotMatch(css, /@(apply|theme|reference)\b/)
})

test('a failed CSS update preserves both served entries and a valid update recovers', async () => {
    const root = process.cwd()
    const source = fileURLToPath(new URL('../', import.meta.url))
    const directory = mkdtempSync(path.join(tmpdir(), 'filament-css-'))
    const entries = ['components.css', 'theme.css'].map((file) =>
        path.join(root, 'node_modules/@filament-hq/ui/core', file),
    )
    const readEntries = () => entries.map((file) => readFileSync(file, 'utf8'))
    const [original] = filament({ path: source })

    try {
        for (const file of ['core', 'react', 'package.json']) {
            cpSync(path.join(source, file), path.join(directory, file), {
                recursive: true,
            })
        }

        const [plugin] = filament({ path: directory })
        plugin.config({ root })
        await plugin.configResolved()
        const before = readEntries()
        const handlers = {}
        const errors = []

        plugin.configureServer({
            config: { logger: { error: (error) => errors.push(error) } },
            moduleGraph: { getModulesByFile: () => undefined },
            watcher: {
                add() {},
                on: (event, handler) => (handlers[event] = handler),
            },
        })

        const component = path.join(directory, 'core/section.css')
        const valid = readFileSync(component, 'utf8')
        writeFileSync(
            component,
            `${valid}\n.invalid { @apply filament-unknown-utility; }`,
        )
        // An application's save must not trigger compilation of Filament's invalid source.
        await handlers.change(path.join(root, 'resources/css/app.css'))
        assert.equal(errors.length, 0)
        assert.deepEqual(readEntries(), before)

        const failedUpdate = handlers.change(component)
        assert.deepEqual(readEntries(), before)
        await failedUpdate
        assert.equal(errors.length, 1)
        assert.deepEqual(readEntries(), before)

        writeFileSync(
            component,
            `${valid}\n.fi-section { border-radius: 7px; }`,
        )
        await handlers.change(component)
        const after = readEntries()
        assert.ok(after.every((css, index) => css !== before[index]))
        assert.ok(after.every((css) => /border-radius:\s*7px/.test(css)))
        assert.ok(after.every((css) => !/@(apply|theme|reference)\b/.test(css)))
    } finally {
        original.config({ root })
        await original.configResolved()
        rmSync(directory, { recursive: true, force: true })
    }
})
