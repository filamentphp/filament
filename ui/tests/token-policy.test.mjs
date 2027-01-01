import assert from 'node:assert/strict'
import { readdirSync, readFileSync } from 'node:fs'
import { test } from 'node:test'

import postcss from 'postcss'

const densityFactors = new Map([
    ['--fi-control-padding-inline', '--fi-control-density'],
    ['--fi-control-padding-block', '--fi-control-density'],
    ['--fi-control-gap', '--fi-control-density'],
    ['--fi-item-padding', '--fi-control-density'],
    ['--fi-field-gap', '--fi-layout-density'],
    ['--fi-schema-gap', '--fi-layout-density'],
    ['--fi-section-padding', '--fi-layout-density'],
    ['--fi-group-spacing', '--fi-layout-density'],
    ['--fi-action-gap', '--fi-layout-density'],
    ['--fi-page-padding', '--fi-layout-density'],
])

// UI SDK supplies positioning values and React supplies component configuration.
function suppliedAtRuntime(file, name) {
    if (name === '--line-clamp') return file === 'text-values.css'
    if (name === '--fi-modal-header-height') return file === 'rich-editor.css'
    if (name === '--fi-textarea-rows') return file === 'textarea.css'
    if (name === '--fi-chart-color') return file === 'chart.css'
    if (
        [
            '--color-picker-color',
            '--color-area-background',
            '--color-slider-background',
        ].includes(name)
    )
        return file === 'color-picker.css'
    // The text color dialog's options set their swatch colors inline.
    if (['--color', '--dark-color'].includes(name))
        return file === 'rich-editor.css'
    if (name === '--fi-callout-color')
        return ['callout.css', 'tokens.css'].includes(file)
    if (name === '--fi-ta-record-color') return file === 'tokens.css'
    return /^--(anchor-width|available-height|available-width|transform-origin)$/.test(
        name,
    )
}

function checkTheme(files, guide = '') {
    const errors = new Set()
    const defaults = new Set()
    const aliases = new Set()
    const dependencies = new Map()
    const references = []

    for (const [file, source] of Object.entries(files)) {
        const root = postcss.parse(source, { from: file })
        root.walk((node) => {
            if (node.type !== 'decl' && node.type !== 'atrule') return
            const { prop, parent } = node
            const location = `${file}:${node.source.start.line}`
            const value = (node.value ?? node.params).replace(
                /\/\*[\s\S]*?\*\/|'(?:\\.|[^'\\])*'|"(?:\\.|[^"\\])*"/g,
                '',
            )
            const names = new Set()
            for (const [, name, separator] of value.matchAll(
                /\bvar\(\s*(--[\w-]+)\s*([,)])/g,
            )) {
                names.add(name)
                if (!suppliedAtRuntime(file, name)) {
                    references.push({
                        name,
                        location,
                        fallback: separator === ',',
                    })
                }
            }

            if (prop?.startsWith('--')) {
                const edges = dependencies.get(prop) ?? new Set()
                names.forEach((name) => edges.add(name))
                dependencies.set(prop, edges)
                if (prop.startsWith('--fi-')) {
                    if (file !== 'tokens.css') {
                        errors.add(`${location}: ${prop} belongs in tokens.css`)
                    } else if (
                        parent.parent.type === 'root' &&
                        parent.selectors?.some((selector) =>
                            [':root', ':where(:root)'].includes(selector),
                        )
                    ) {
                        defaults.add(prop)
                    }
                }
                if (file === 'utilities.css') {
                    aliases.add(prop)
                    if (parent.name !== 'theme' || parent.params !== 'inline') {
                        errors.add(`${location}: ${prop} needs @theme inline`)
                    }
                }
            }

            const expected = file === 'tokens.css' && densityFactors.get(prop)
            if (expected && !names.has(expected)) {
                errors.add(`${location}: ${prop} must scale with ${expected}`)
            }
            for (const factor of [
                '--fi-control-density',
                '--fi-layout-density',
            ]) {
                if (names.has(factor) && factor !== expected) {
                    errors.add(`${location}: unexpected use of ${factor}`)
                }
            }
            // Check every read, including a raw second read alongside a valid clamp.
            const unclamped = value.replace(
                /\bclamp\(\s*0?\.5\s*,\s*var\(\s*--fi-(?:control|layout)-density\s*\)\s*,\s*1\.5\s*\)/g,
                '',
            )
            if (
                /\bvar\(\s*--fi-(control|layout)-density\s*[,)]/.test(unclamped)
            ) {
                errors.add(`${location}: density must be clamped to 0.5–1.5`)
            }
        })
    }

    for (const { name, location, fallback } of references) {
        // A fallback can cover an absent app foundation, not a misspelled Filament token.
        const internal =
            /^--(fi-|\w+-fi(?:-|$)|(?:gray|primary|danger|success|warning|info)-\d+$)/.test(
                name,
            )
        if (aliases.has(name) && !fallback) {
            errors.add(`${location}: ${name} is a build-time alias`)
        } else if (!dependencies.has(name) && (internal || !fallback)) {
            errors.add(`${location}: undefined ${name}`)
        }
    }

    const visited = new Set()
    function visit(name, chain = []) {
        if (chain.includes(name)) {
            errors.add(`cycle: ${[...chain, name].join(' -> ')}`)
            return
        }
        if (visited.has(name)) return
        for (const dependency of dependencies.get(name) ?? []) {
            visit(dependency, [...chain, name])
        }
        visited.add(name)
    }
    dependencies.forEach((_, name) => {
        visit(name)
        if (name.startsWith('--fi-') && !defaults.has(name)) {
            errors.add(`missing root default: ${name}`)
        }
    })

    for (const alias of aliases) {
        if (!alias.startsWith('--text-fi-')) continue
        const companion = alias.endsWith('--line-height')
            ? alias.slice(0, -'--line-height'.length)
            : `${alias}--line-height`
        if (!aliases.has(companion)) errors.add(`${alias} needs ${companion}`)
    }

    const documented = new Set(guide.match(/--fi-[a-z0-9]+(?:-[a-z0-9]+)*/g))
    for (const name of defaults) {
        if (!documented.has(name)) errors.add(`undocumented: ${name}`)
    }
    for (const name of documented) {
        if (!defaults.has(name)) errors.add(`stale documentation: ${name}`)
    }
    return [...errors]
}

test('core CSS resolves its variables and matches the public theme guide', () => {
    const directory = new URL('../core/', import.meta.url)
    const files = {}
    for (const file of readdirSync(directory, { recursive: true })) {
        if (file.endsWith('.css'))
            files[file] = readFileSync(new URL(file, directory), 'utf8')
    }
    const guide = readFileSync(
        new URL('../docs/08-themes.md', import.meta.url),
        'utf8',
    )
    assert.deepEqual(checkTheme(files, guide), [])
})

test('optional foundations need standalone fallbacks, but Filament references must always resolve', () => {
    assert.deepEqual(
        checkTheme({
            'textarea.css':
                '.input { grid-row: var(--fi-textarea-rows); gap: var(--spacing, .25rem); }',
            'component.css': `.item { color: var(--fi-typo, red); grid-row: var(--fi-textarea-rows);
            font-weight: var(--font-weight-medium); max-width: var(--container-lg);
            @apply bg-[var(--color-red-500)]; content: 'var(--ignored)';
            color: var(--color-fi-text); }`,
            'utilities.css':
                '@theme inline { --color-fi-text: var(--fi-removed); }',
        }),
        [
            'component.css:1: undefined --fi-typo',
            'component.css:1: undefined --fi-textarea-rows',
            'component.css:2: undefined --font-weight-medium',
            'component.css:2: undefined --container-lg',
            'component.css:3: undefined --color-red-500',
            'component.css:4: --color-fi-text is a build-time alias',
            'utilities.css:1: undefined --fi-removed',
        ],
    )
})

test('typography aliases pair each font size with its own line height', () => {
    assert.deepEqual(
        checkTheme({
            'utilities.css': `@theme inline {
                --text-fi-heading: 2rem;
                --text-fi-body--line-height: 1.5rem;
            }`,
        }),
        [
            '--text-fi-heading needs --text-fi-heading--line-height',
            '--text-fi-body--line-height needs --text-fi-body',
        ],
    )
})

test('cycles include indirect and fallback references', () => {
    assert.deepEqual(
        checkTheme({
            'tokens.css':
                ':root { --a: var(--b); --b: var(--a); --c: var(--spacing, var(--c)); }',
        }),
        ['cycle: --a -> --b -> --a', 'cycle: --c -> --c'],
    )
})

test('public tokens need both a root default and a guide entry', () => {
    assert.deepEqual(
        checkTheme(
            {
                'tokens.css':
                    ':root { --fi-new: red; } .dark { --fi-dark-only: white; }',
            },
            '--fi-removed',
        ),
        [
            'missing root default: --fi-dark-only',
            'undocumented: --fi-new',
            'stale documentation: --fi-removed',
        ],
    )
})

test('only the intended spacing roles read each density, always clamped', () => {
    const control = 'clamp(.5, var( --fi-control-density ), 1.5)'
    assert.deepEqual(
        checkTheme(
            {
                'tokens.css': `:root { --fi-control-density: 1; --fi-layout-density: 1;
            --fi-control-gap: calc(1rem * ${control} * var(--fi-control-density));
            --fi-field-gap: calc(1rem * ${control});
            --fi-schema-gap: calc(1rem * clamp(.5, var(--fi-layout-density), 2));
            --fi-page-padding: 1rem; }`,
                'component.css': `.item { width: calc(1rem * ${control}); }`,
            },
            '--fi-control-density --fi-layout-density --fi-control-gap --fi-field-gap --fi-schema-gap --fi-page-padding',
        ),
        [
            'tokens.css:2: density must be clamped to 0.5–1.5',
            'tokens.css:3: --fi-field-gap must scale with --fi-layout-density',
            'tokens.css:3: unexpected use of --fi-control-density',
            'tokens.css:4: density must be clamped to 0.5–1.5',
            'tokens.css:5: --fi-page-padding must scale with --fi-layout-density',
            'component.css:1: unexpected use of --fi-control-density',
        ],
    )
})
