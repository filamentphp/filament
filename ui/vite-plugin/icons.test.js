import assert from 'node:assert/strict'
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import path from 'node:path'
import { test } from 'node:test'

import filament from './index.js'

test('`filament()` indexes SVG directories, package icons and Iconify collections separately from their lazy artwork', (context) => {
    const root = mkdtempSync(path.join(tmpdir(), 'filament-icons-'))
    context.after(() => rmSync(root, { recursive: true, force: true }))
    const write = (file, content) => {
        const target = path.join(root, file)
        mkdirSync(path.dirname(target), { recursive: true })
        writeFileSync(target, content)
    }
    write(
        'ui/package.json',
        JSON.stringify({ name: '@filament-hq/ui', files: [] }),
    )
    write(
        'rating/package.json',
        JSON.stringify({
            name: '@acme/rating',
            files: ['icons'],
            filamentIcons: { rating: './icons' },
        }),
    )
    const svg = '<svg viewBox="0 0 24 24" fill="none"><circle r="12" /></svg>'
    write('rating/icons/star.svg', svg)
    write('resources/svg/new-order.svg', svg)
    write('resources/brand/logo.svg', svg)
    const options = {
        path: 'ui',
        packages: [{ path: 'rating' }],
        icons: {
            brand: './resources/brand',
            lucide: {
                width: 24,
                height: 24,
                icons: { left: { body: '<path d="M12 8H8" />', rotate: 1 } },
                aliases: { right: { parent: 'left', hFlip: true, width: 32 } },
            },
        },
    }
    const [plugin] = filament(options)
    plugin.config({ root })
    const index = plugin.load(
        `${root}/node_modules/@filament-hq/ui/react/custom-icons.ts`,
    )
    assert.equal(
        plugin.load(
            `${root}/node_modules/@filament-hq/ui/react/custom-icons.ts?v=abc`,
        ),
        index,
    )
    assert.doesNotMatch(index, /<svg|<path/)
    const packs = Array.from(index.matchAll(/import\('([^']+)'\)/g), ([, id]) =>
        plugin.load(plugin.resolveId(id)),
    )
    assert.equal(packs.length, 4)
    for (const name of [
        'rating-star',
        'app-new-order',
        'brand-logo',
        'lucide-left',
        'lucide-right',
    ]) {
        assert.ok(index.includes(name))
        assert.equal(packs.filter((source) => source.includes(name)).length, 1)
    }
    const lucide = packs.find((source) => source.includes('lucide-left'))
    assert.match(lucide, /0 0 24 24/)
    assert.match(lucide, /0 0 24 32/)
    assert.match(lucide, /rotate\(90 12 12\) translate\(32 0\) scale\(-1 1\)/)
    assert.match(lucide, /M12 8H8/)

    const [styled] = filament({
        ...options,
        icons: {
            diagram: {
                icons: {
                    line: {
                        body: '<style>#line {stroke:red}</style><path id="line" />',
                    },
                },
            },
        },
    })
    assert.throws(
        () => styled.config({ root }),
        /embedded styles.*diagram-line/,
    )

    const [conflicting] = filament({
        ...options,
        icons: { arrow: { icons: { up: { body: '<path />' } } } },
    })
    assert.throws(
        () => conflicting.config({ root }),
        /Reserved Filament icon name: arrow-up/,
    )

    for (const prefix of ['heroicon', 'rating', '../other']) {
        const [invalid] = filament({
            ...options,
            icons: { [prefix]: 'resources/brand' },
        })
        assert.throws(() => invalid.config({ root }), /invalid or duplicate/i)
    }
})
