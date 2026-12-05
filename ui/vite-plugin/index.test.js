import assert from 'node:assert/strict'
import { mkdirSync, mkdtempSync, readdirSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import path from 'node:path'
import { test } from 'node:test'

import { copyUi } from './index.js'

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
