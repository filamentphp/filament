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
            arrow: { icons: { up: { body: '<path />' } } },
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
    assert.equal(packs.length, 5)
    for (const name of [
        'rating-star',
        'app-new-order',
        'arrow-up',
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

    for (const prefix of ['heroicon', 'rating', '../other']) {
        const [invalid] = filament({
            ...options,
            icons: { [prefix]: 'resources/brand' },
        })
        assert.throws(() => invalid.config({ root }), /invalid or duplicate/i)
    }
})

test('`filament()` bundles each alias’s replacement or default and `bundledIcons`, adds package aliases, and rejects unknown aliases and names', (context) => {
    const root = mkdtempSync(path.join(tmpdir(), 'filament-icon-aliases-'))
    context.after(() => rmSync(root, { recursive: true, force: true }))
    const write = (file, content) => {
        const target = path.join(root, file)
        mkdirSync(path.dirname(target), { recursive: true })
        writeFileSync(target, content)
    }
    const pack = (icons) =>
        `export const icons = {\n${Object.entries(icons)
            .map(([key, body]) => `    '${key}': '${body}',`)
            .join('\n')}\n}\n`
    write(
        'ui/package.json',
        JSON.stringify({ name: '@filament-hq/ui', files: [] }),
    )
    // Prettier wraps long entries onto a second line.
    write(
        'ui/core/icon-aliases.ts',
        `export const iconAliases = {\n    'modal.close-button': 'heroicon-m-x-mark',\n    'section.collapse-button':\n        'heroicon-m-chevron-down',\n} as const\n`,
    )
    write(
        'ui/react/heroicons/index.ts',
        `export const withoutMicro = new Set('plus-small'.split(' '))\n`,
    )
    write('ui/react/heroicons/c-0.ts', pack({ trash: '<path d="c" />' }))
    write(
        'ui/react/heroicons/m-0.ts',
        pack({
            trash: '<path d="m" />',
            'plus-small': '<path d="p" />',
            'x-mark': '<path d="mx" />',
            'chevron-down': '<path d="mc" />',
        }),
    )
    write(
        'ui/react/heroicons/s-0.ts',
        pack({ trash: '<path d="s" />', 'plus-small': '<path d="ps" />' }),
    )
    write('ui/react/heroicons/o-0.ts', pack({ 'x-circle': '<path d="o" />' }))
    write(
        'resources/brand/chevron-up.svg',
        '<svg viewBox="0 0 24 24"><path d="b" /></svg>',
    )
    const options = { path: 'ui', icons: { brand: './resources/brand' } }
    const index = (settings) => {
        const [plugin] = filament({ ...options, ...settings })
        plugin.config({ root })
        return plugin.load(
            `${root}/node_modules/@filament-hq/ui/react/custom-icons.ts`,
        )
    }
    const exported = (source, name) =>
        JSON.parse(new RegExp(`export const ${name} = (.*)`).exec(source)[1])

    assert.deepEqual(exported(index({}), 'iconReplacements'), {})
    assert.deepEqual(exported(index({}), 'bundledIcons'), {
        'heroicon-m-x-mark': '<path d="mx" />',
        'heroicon-m-chevron-down': '<path d="mc" />',
    })

    const source = index({
        iconAliases: {
            'modal.close-button': 'heroicon-o-x-circle',
            'section.collapse-button': 'brand-chevron-up',
        },
        bundledIcons: ['heroicon-trash', 'heroicon-c-plus-small'],
    })
    assert.deepEqual(exported(source, 'iconReplacements'), {
        'modal.close-button': 'heroicon-o-x-circle',
        'section.collapse-button': 'brand-chevron-up',
    })
    // Replaced defaults stay out of the bundle.
    assert.deepEqual(exported(source, 'bundledIcons'), {
        'heroicon-c-trash': '<path d="c" />',
        'heroicon-m-trash': '<path d="m" />',
        'heroicon-s-trash': '<path d="s" />',
        'heroicon-m-plus-small': '<path d="p" />',
        'heroicon-o-x-circle': '<path d="o" />',
        'brand-chevron-up': '<svg viewBox="0 0 24 24"><path d="b" /></svg>',
    })

    // Each call writes its own package, since the cases below are built before they run.
    let packageCount = 0
    const rating = (aliases) => {
        const directory = `rating-${packageCount++}`
        write(
            `${directory}/package.json`,
            JSON.stringify({
                name: '@acme/rating',
                files: [],
                filamentIconAliases: aliases,
            }),
        )
        return [{ path: directory }]
    }
    const packaged = index({
        packages: rating({ 'rating::star': 'heroicon-o-x-circle' }),
    })
    assert.deepEqual(exported(packaged, 'packageIconAliases'), {
        'rating::star': 'heroicon-o-x-circle',
    })
    assert.equal(
        exported(packaged, 'bundledIcons')['heroicon-o-x-circle'],
        '<path d="o" />',
    )
    const replaced = index({
        packages: rating({ 'rating::star': 'heroicon-o-x-circle' }),
        iconAliases: { 'rating::star': 'brand-chevron-up' },
    })
    assert.deepEqual(exported(replaced, 'iconReplacements'), {
        'rating::star': 'brand-chevron-up',
    })
    assert.equal(
        exported(replaced, 'bundledIcons')['heroicon-o-x-circle'],
        undefined,
    )

    const scoped = index({
        packages: rating({ 'rating::star': 'heroicon-m-trash' }),
        iconAliases: { 'modal.close-button': 'heroicon-o-x-circle' },
        panelIconAliases: {
            admin: { 'modal.close-button': 'heroicon-m-plus-small' },
            staff: { 'rating::star': 'brand-chevron-up' },
        },
    })
    assert.deepEqual(exported(scoped, 'panelIconReplacements'), [
        ['admin', { 'modal.close-button': 'heroicon-m-plus-small' }],
        ['staff', { 'rating::star': 'brand-chevron-up' }],
    ])
    assert.deepEqual(exported(scoped, 'bundledIcons'), {
        'heroicon-o-x-circle': '<path d="o" />',
        'heroicon-m-plus-small': '<path d="p" />',
        'brand-chevron-up': '<svg viewBox="0 0 24 24"><path d="b" /></svg>',
        'heroicon-m-chevron-down': '<path d="mc" />',
        'heroicon-m-trash': '<path d="m" />',
    })

    for (const [settings, message] of [
        [
            {
                packages: rating({ 'modal.close-button': 'heroicon-trash' }),
            },
            /"modal.close-button" of @acme\/rating is already defined/,
        ],
        [
            { packages: rating({ 'rating::star': 'rating-missing' }) },
            /"rating-missing" in the default for "rating::star"/,
        ],
        [
            { bundledIcons: ['heroicon-missing'] },
            /"heroicon-missing" in `bundledIcons`/,
        ],
        [{ bundledIcons: ['heroicon-c-x-circle'] }, /"heroicon-c-x-circle"/],
        [{ bundledIcons: ['lucide-chevron-up'] }, /"lucide-chevron-up"/],
        [
            { iconAliases: { 'modal.close-button': 'brand-missing' } },
            /"brand-missing" in `iconAliases\['modal.close-button'\]`/,
        ],
        [
            { iconAliases: { 'modal.close': 'heroicon-o-x-circle' } },
            /no icon alias "modal.close"/,
        ],
        [
            { iconAliases: { constructor: 'heroicon-o-x-circle' } },
            /no icon alias "constructor"/,
        ],
        [
            {
                panelIconAliases: {
                    admin: { 'modal.close': 'heroicon-trash' },
                },
            },
            /no icon alias "modal.close" in `panelIconAliases\['admin'\]`/,
        ],
        [
            {
                panelIconAliases: {
                    admin: { 'modal.close-button': 'brand-missing' },
                },
            },
            /"brand-missing" in `panelIconAliases\['admin'\]\['modal.close-button'\]`/,
        ],
        [{ bundledIcons: 'heroicon-trash' }, /list of icon names/],
    ]) {
        assert.throws(() => index(settings), message)
    }
})
