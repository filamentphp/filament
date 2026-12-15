import assert from 'node:assert/strict'
import { readdirSync, readFileSync } from 'node:fs'
import { test } from 'node:test'

import postcss from 'postcss'

const obsoleteTokens = new Set([
    '--fi-spacing',
    '--fi-font-family',
    '--fi-font-weight-body',
    '--fi-font-weight-medium',
    '--fi-font-weight-strong',
    '--fi-line-height-compact',
    '--fi-badge-radius',
    '--fi-popup-height',
])
const densityConsumers = new Map([
    [
        '--fi-control-density',
        new Set([
            '--fi-control-padding-inline',
            '--fi-control-padding-block',
            '--fi-control-gap',
            '--fi-item-padding',
        ]),
    ],
    [
        '--fi-layout-density',
        new Set([
            '--fi-field-gap',
            '--fi-schema-gap',
            '--fi-section-padding',
            '--fi-group-spacing',
            '--fi-action-gap',
            '--fi-page-padding',
        ]),
    ],
])
const palette = /^--(?:gray|primary|danger|success|warning|info)-\d+$/
const numericAlias = /(?:^|-)fi-(?:\d+(?:-\d+)*|half)(?:$|--)/
// Component configuration supplied inline by React, not global theme tokens.
const componentProperties = new Map([
    [
        'schema.css',
        new Set(
            ['default', 'sm', 'md', 'lg', 'xl', '2xl'].map(
                (breakpoint) => `--fi-sc-${breakpoint}`,
            ),
        ),
    ],
])
const aliasNamespaces = [
    [
        /^(?:-)?(?:[pm][xysetrbl]?|gap(?:-[xy])?|space-[xy]|size|(?:min-|max-)?[wh]|inset(?:-[xy])?|top|right|bottom|left|start|end|translate-[xy])$/,
        ['spacing'],
    ],
    [/^rounded(?:-[setrbl]{1,2})?$/, ['radius']],
    [/^text$/, ['text', 'color']],
    [
        /^(?:bg|border(?:-[xysetrbl])?|divide-[xy]|ring|outline|fill|stroke|decoration)$/,
        ['color'],
    ],
    [/^shadow$/, ['shadow']],
]

// Ignore comments and strings (notably SVG data URLs), not native CSS declarations.
function cssCode(value) {
    return value.replace(
        /\/\*[\s\S]*?\*\/|'(?:\\.|[^'\\])*'|"(?:\\.|[^"\\])*"/g,
        '',
    )
}

function references(value) {
    return [...cssCode(value).matchAll(/\bvar\(\s*(--[\w-]+)/g)].map(
        (match) => match[1],
    )
}

// This checks the source contract, not computed appearance or the CSS cascade.
function checkTokenPolicy(files, guide) {
    const errors = new Set()
    const roots = Object.entries(files).map(([file, source]) => [
        file,
        postcss.parse(source, { from: file }),
    ])
    const defaults = new Set()
    const aliases = new Set()
    const dependencies = new Map()
    const report = (rule, file, node, detail) =>
        errors.add(`${rule}: ${file}:${node.source.start.line}: ${detail}`)

    for (const [file, root] of roots) {
        root.walkDecls((declaration) => {
            const { prop, value } = declaration
            if (prop.startsWith('--fi-')) {
                if (file !== 'tokens.css') {
                    report('token-owner', file, declaration, prop)
                } else if (
                    declaration.parent.selectors?.some((selector) =>
                        [':root', ':where(:root)'].includes(selector),
                    ) &&
                    declaration.parent.parent.type === 'root'
                ) {
                    defaults.add(prop)
                }
            }
            if (file === 'utilities.css' && prop.startsWith('--')) {
                aliases.add(prop)
                if (
                    declaration.parent.type !== 'atrule' ||
                    declaration.parent.name !== 'theme' ||
                    declaration.parent.params !== 'inline' ||
                    !/^var\(\s*--fi-[\w-]+\s*\)$/.test(value)
                ) {
                    report('alias-target', file, declaration, prop)
                }
            }
            if (prop.startsWith('--')) {
                const edges = dependencies.get(prop) ?? new Set()
                references(value).forEach((reference) => edges.add(reference))
                dependencies.set(prop, edges)
            }
        })
    }

    for (const [file, root] of roots) {
        function checkValue(node, value, property = '') {
            for (const name of [property, ...references(value)]) {
                if (obsoleteTokens.has(name) || numericAlias.test(name)) {
                    report('obsolete', file, node, name)
                }
            }
            for (const reference of references(value)) {
                if (
                    (reference.startsWith('--fi-') &&
                        !defaults.has(reference) &&
                        !componentProperties.get(file)?.has(reference)) ||
                    (palette.test(reference) && !dependencies.has(reference)) ||
                    (/^--\w+-fi(?:-|$)/.test(reference) &&
                        !aliases.has(reference))
                ) {
                    report('undefined', file, node, reference)
                }
                if (
                    densityConsumers.has(reference) &&
                    !(
                        file === 'tokens.css' &&
                        densityConsumers.get(reference).has(property)
                    )
                ) {
                    report('density-boundary', file, node, reference)
                }
                if (file !== 'tokens.css' && palette.test(reference)) {
                    report('semantic-color', file, node, reference)
                }
            }
            // Remove only complete approved clamps, so a second raw read in the
            // same value cannot hide behind a correctly clamped first read.
            const unclamped = cssCode(value).replace(
                /\bclamp\(\s*0\.5\s*,\s*var\(\s*--fi-(?:control|layout)-density\s*\)\s*,\s*1\.5\s*\)/g,
                '',
            )
            for (const reference of references(unclamped)) {
                if (densityConsumers.has(reference)) {
                    report('density-clamp', file, node, reference)
                }
            }
            // Tailwind foundations must also work in component-only, non-Tailwind apps.
            if (
                /var\(\s*--(?:spacing|font-(?:sans|serif|mono)|font-weight-(?:thin|extralight|light|normal|medium|semibold|bold|extrabold|black)|radius-md|text-[\w-]+|container-7xl|color-[\w-]+)\s*\)/.test(
                    cssCode(value),
                )
            ) {
                report('foundation-fallback', file, node, value)
            }
        }

        root.walkDecls((declaration) => {
            const { prop, value } = declaration
            checkValue(declaration, value, prop)
            if (prop.startsWith('--fi-') && !defaults.has(prop)) {
                report('missing-default', file, declaration, prop)
            }
            if (file === 'tokens.css' || file === 'utilities.css') return

            const names = references(value)
            const semantic = names.some((name) => name.startsWith('--fi-'))
            const reset =
                /^(?:inherit|initial|unset|revert|revert-layer)$/.test(value)
            const zero = value
                .trim()
                .split(/\s+/)
                .every((part) =>
                    /^0+(?:\.0+)?(?:e0+)?(?:[a-z]+|%)?$/.test(part),
                )
            const typography =
                /^(?:font(?:-(?:size|weight|family))?|line-height|letter-spacing)$/.test(
                    prop,
                )
            const radius = /^border(?:-[\w-]+)?-radius$/.test(prop)
            const spacing =
                /^(?:padding(?:-[\w-]+)?|(?:row-|column-)?gap)$/.test(prop)
            if (typography || radius || spacing) {
                // Check the foundation family, not whether a particular role is
                // the right design decision. That still needs human review.
                const foundation = names.some(
                    (name) =>
                        (spacing && name === '--spacing') ||
                        (radius && name === '--radius-md') ||
                        (/^(?:font-size|line-height)$/.test(prop) &&
                            /^--text-(?!fi-)/.test(name)) ||
                        (prop === 'font-weight' &&
                            /^--font-weight-(?:thin|extralight|light|normal|medium|semibold|bold|extrabold|black)$/.test(
                                name,
                            )) ||
                        (prop === 'font-family' &&
                            /^--font-(?:sans|serif|mono)$/.test(name)),
                )
                if (
                    !reset &&
                    !zero &&
                    value !== 'normal' &&
                    !semantic &&
                    !foundation
                ) {
                    report(
                        'shared-scale',
                        file,
                        declaration,
                        `${prop}: ${value}`,
                    )
                }
            }

            // A narrow visual boundary: structural geometry, optical constants,
            // SDK positioning, inherited icon colors and zero resets stay legal.
            if (
                /^(?:color|background(?:-color)?|.*-color|box-shadow|outline(?:-(?:width|offset))?|border(?:-(?:top|right|bottom|left|inline(?:-start|-end)?|block(?:-start|-end)?))?(?:-width)?|opacity)$/.test(
                    prop,
                )
            ) {
                const neutral =
                    reset ||
                    zero ||
                    /^(?:1|none|transparent|currentColor)$/i.test(value)
                const literalColor =
                    /#[\da-f]{3,8}\b|\b(?:oklch|oklab|rgb|rgba|hsl|hsla|lab|lch|color)\(/i.test(
                        cssCode(value),
                    )
                // `color-mix()` with currentColor is a legitimate inherited icon treatment.
                const inheritedMix =
                    /^(?:color|background(?:-color)?|.*-color|border(?:-(?:top|right|bottom|left|inline(?:-start|-end)?|block(?:-start|-end)?))?)$/.test(
                        prop,
                    ) &&
                    /\bcurrentColor\b/i.test(value) &&
                    !names.length
                if ((!neutral && !semantic && !inheritedMix) || literalColor) {
                    report(
                        'semantic-visual',
                        file,
                        declaration,
                        `${prop}: ${value}`,
                    )
                }
            }
        })

        root.walkAtRules((atRule) => {
            checkValue(atRule, atRule.params)
            if (atRule.name !== 'apply') return
            for (const candidate of atRule.params.split(/\s+/)) {
                const utility = candidate.split(':').at(-1)
                const semantic = references(utility).some((name) =>
                    name.startsWith('--fi-'),
                )
                const structuralRounding =
                    /^rounded(?:-[setrbl]{1,2})?-(?:none|full|0)$/.test(utility)
                if (numericAlias.test(utility))
                    report('obsolete', file, atRule, utility)
                const match = utility.match(/^(.*?)-?(fi(?:-[\w-]+)?)$/)
                if (match) {
                    const prefix = match[1].replace(/-$/, '')
                    const namespaces =
                        aliasNamespaces.find(([pattern]) =>
                            pattern.test(prefix),
                        )?.[1] ?? []
                    if (
                        !namespaces.some((namespace) =>
                            aliases.has(`--${namespace}-${match[2]}`),
                        )
                    ) {
                        report('undefined-alias', file, atRule, utility)
                    }
                } else if (
                    !semantic &&
                    (/^(?:bg|text|border|ring|outline|fill|stroke)-(?:gray|slate|zinc|neutral|stone|red|orange|amber|yellow|lime|green|emerald|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose|primary|danger|success|warning|info|black|white)(?:-|$)/.test(
                        utility,
                    ) ||
                        /^(?:shadow|ring|outline|opacity)-(?!none$|0$|100$|hidden$|offset-0$)/.test(
                            utility,
                        ) ||
                        /^(?:shadow|ring|outline)$|^duration-(?!0$)|^text-(?:xs|sm|base|lg|\d*xl|\[|\()|^(?:font|leading|tracking)-/.test(
                            utility,
                        ) ||
                        (/^rounded(?:-|$)/.test(utility) &&
                            !structuralRounding))
                ) {
                    report('semantic-utility', file, atRule, utility)
                }
            }
        })
    }

    // Follow all declared custom properties, including alias edges and fallbacks.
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
    dependencies.forEach((_, name) => visit(name))

    for (const alias of aliases) {
        if (!alias.startsWith('--text-fi-')) continue
        const companion = alias.endsWith('--line-height')
            ? alias.slice(0, -'--line-height'.length)
            : `${alias}--line-height`
        if (!aliases.has(companion))
            errors.add(`typography-pair: ${alias} needs ${companion}`)
    }
    const documented = new Set(guide.match(/--fi-[a-z0-9]+(?:-[a-z0-9]+)*/g))
    for (const name of defaults) {
        if (!documented.has(name)) errors.add(`undocumented: ${name}`)
    }
    for (const name of documented) {
        if (!defaults.has(name)) errors.add(`stale-documentation: ${name}`)
    }
    return [...errors]
}

function readStyles(directory, prefix = '') {
    return Object.fromEntries(
        readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
            const name = `${prefix}${entry.name}`
            const location = new URL(entry.name, directory)
            if (entry.isDirectory()) {
                return Object.entries(
                    readStyles(
                        new URL(`${entry.name}/`, directory),
                        `${name}/`,
                    ),
                )
            }
            return entry.name.endsWith('.css')
                ? [[name, readFileSync(location, 'utf8')]]
                : []
        }),
    )
}

test('core CSS and the public theme guide satisfy the token policy', () => {
    const errors = checkTokenPolicy(
        readStyles(new URL('../core/', import.meta.url)),
        readFileSync(new URL('../docs/08-themes.md', import.meta.url), 'utf8'),
    )
    assert.deepEqual(errors, [])
})

const fixture = {
    'tokens.css': `:where(:root) {
        --fi-control-density: 1;
        --fi-layout-density: 1;
        --fi-control-gap: calc(var(--spacing, .25rem) * clamp(0.5, var(--fi-control-density), 1.5));
        --fi-text-color: var(--gray-950);
        --fi-muted-color: var(--gray-950);
        --fi-corner-radius: var(--radius-md, .375rem);
        --fi-font-size-body: var(--text-sm, .875rem);
        --fi-line-height-body: 1.5rem;
        --fi-letter-spacing-body: normal;
        --fi-border-width: 1px;
        --fi-focus-width: 1px;
        --fi-focus-offset: 2px;
        --fi-control-shadow: 0 1px 2px #000;
        --fi-modal-radius: var(--radius-md, .375rem);
        --fi-modal-shadow: 0 2px 8px #000;
        --gray-950: #111;
    }`,
    'utilities.css':
        '@theme inline { --spacing-fi-control: var(--fi-control-gap); --color-fi-text: var(--fi-text-color); }',
    'component.css': `.fixture {
        @apply gap-fi-control text-fi-text grid min-w-0 p-0;
        box-shadow: var(--fi-control-shadow);
        color: inherit;
        color: color-mix(in oklab, currentColor 60%, transparent);
        color: color-mix(in oklab, var(--fi-text-color) 60%, transparent);
        background: transparent;
        background: currentColor;
        width: var(--anchor-width);
        max-height: var(--available-height);
        transform: translateY(-25%) rotate(45deg);
        border-inline-end: 1.5px solid currentColor;
    }`,
}
const fixtureGuide = [...fixture['tokens.css'].matchAll(/(--fi-[\w-]+):/g)]
    .map((match) => `\`${match[1]}\``)
    .join('\n')

test('the checker permits structural constants, native foundations and reserved modal roles', () => {
    assert.deepEqual(checkTokenPolicy(fixture, fixtureGuide), [])
})

test('the checker keeps per-component configuration inside its owning stylesheet', () => {
    const columns =
        '.fi-sc { grid-template-columns: repeat(var(--fi-sc-lg), minmax(0, 1fr)); }'
    assert.deepEqual(
        checkTokenPolicy({ ...fixture, 'schema.css': columns }, fixtureGuide),
        [],
    )
    assert.ok(
        checkTokenPolicy(
            { ...fixture, 'other.css': columns },
            fixtureGuide,
        ).some((error) => error.startsWith('undefined:')),
    )
})

for (const [name, file, addition, expected] of [
    [
        'retired declarations',
        'tokens.css',
        ':root { --fi-spacing: 1rem; }',
        'obsolete:',
    ],
    [
        'retired native references',
        'component.css',
        '.bad { padding: var(--fi-spacing); }',
        'obsolete:',
    ],
    [
        'numeric aliases',
        'utilities.css',
        '@theme inline { --spacing-fi-6: var(--fi-control-gap); }',
        'obsolete:',
    ],
    [
        'numeric utility consumers',
        'component.css',
        '.bad { @apply gap-fi-6; }',
        'obsolete:',
    ],
    [
        'undefined native references, even with a fallback',
        'component.css',
        '.bad { width: var(--fi-missing, 1rem); }',
        'undefined:',
    ],
    [
        'undefined utility aliases',
        'component.css',
        '.bad { @apply gap-fi-missing; }',
        'undefined-alias:',
    ],
    [
        'undefined alias targets',
        'utilities.css',
        '@theme inline { --spacing-fi-missing: var(--fi-missing); }',
        'undefined:',
    ],
    [
        'non-semantic alias targets',
        'utilities.css',
        '@theme inline { --spacing-fi-extra: 2rem; }',
        'alias-target:',
    ],
    [
        'unpaired typography aliases',
        'utilities.css',
        '@theme inline { --text-fi-extra: var(--fi-text-color); }',
        'typography-pair:',
    ],
    [
        'component density reads',
        'component.css',
        '.bad { gap: calc(1rem * var(--fi-control-density)); }',
        'density-boundary:',
    ],
    [
        'utility density reads',
        'utilities.css',
        '@theme inline { --spacing-fi-extra: var(--fi-layout-density); }',
        'density-boundary:',
    ],
    [
        'component-owned defaults',
        'component.css',
        ':root { --fi-control-gap: 2rem; }',
        'token-owner:',
    ],
    [
        'dark-only defaults',
        'tokens.css',
        '.dark { --fi-dark-only: 1rem; }',
        'missing-default:',
    ],
    [
        'dependency cycles',
        'tokens.css',
        ':root { --fi-text-color: var(--fi-control-gap); --fi-control-gap: var(--fi-text-color); }',
        'cycle:',
    ],
    [
        'self cycles in fallbacks',
        'tokens.css',
        ':root { --fi-text-color: var(--gray-950, var(--fi-text-color)); }',
        'cycle:',
    ],
    [
        'bare native foundations',
        'component.css',
        '.bad { font-weight: var(--font-weight-medium); }',
        'foundation-fallback:',
    ],
    [
        'direct palette reads',
        'component.css',
        '.bad { color: var(--gray-950); }',
        'semantic-color:',
    ],
    [
        'hard-coded focus',
        'component.css',
        '.bad:focus-visible { outline: 2px solid red; }',
        'semantic-visual:',
    ],
    [
        'hard-coded elevation',
        'component.css',
        '.bad { box-shadow: 0 1px 2px #000; }',
        'semantic-visual:',
    ],
    [
        'hard-coded state opacity',
        'component.css',
        '.bad[data-disabled] { opacity: .4; }',
        'semantic-visual:',
    ],
    [
        'palette utilities',
        'component.css',
        '.bad { @apply bg-red-500; }',
        'semantic-utility:',
    ],
    [
        'state palette utilities',
        'component.css',
        '.bad { @apply hover:bg-red-500; }',
        'semantic-utility:',
    ],
    [
        'elevation utilities',
        'component.css',
        '.bad { @apply shadow-lg; }',
        'semantic-utility:',
    ],
]) {
    test(`the checker catches ${name}`, () => {
        const errors = checkTokenPolicy(
            { ...fixture, [file]: `${fixture[file]}\n${addition}` },
            fixtureGuide,
        )
        assert.ok(
            errors.some((error) => error.startsWith(expected)),
            errors.join('\n'),
        )
    })
}

test('the checker catches both missing and stale public token references', () => {
    const errors = checkTokenPolicy(fixture, '--fi-removed')
    assert.ok(errors.includes('undocumented: --fi-control-gap'))
    assert.ok(errors.includes('stale-documentation: --fi-removed'))
})

for (const [name, rule, declarations] of [
    [
        'native edges',
        'semantic-visual:',
        [
            'border: 1px solid red',
            'border-top: 1px solid #123',
            'border-inline: 1px solid red',
            'border-block-end: 1px solid red',
            'border-width: 3px',
            'border-inline-start-width: 3px',
            'outline-width: 3px',
            'outline-offset: 4px',
            'outline-color: red',
        ],
    ],
    [
        'native typography and shape',
        'shared-scale:',
        [
            'font-size: 99px',
            'line-height: 2',
            'font-weight: 900',
            'font-family: Arial, sans-serif',
            'font: 99px Arial',
            'letter-spacing: .5em',
            'border-radius: 7px',
            'border-top-left-radius: 7px',
            'border-start-end-radius: 7px',
            'font-size: var(--spacing, .25rem)',
        ],
    ],
    [
        'native nonzero padding and gaps',
        'shared-scale:',
        [
            'padding: 3px',
            'padding-block: 0 3px',
            'padding-inline-start: 1rem',
            'gap: 7px 0',
            'row-gap: 1rem',
            'column-gap: 3%',
        ],
    ],
    [
        'non-semantic themed utilities',
        'semantic-utility:',
        [
            '@apply text-sm',
            '@apply rounded-md',
            '@apply shadow-lg',
            '@apply duration-500',
            '@apply opacity-50',
            '@apply focus:text-2xl/7',
            '@apply rounded-t-md',
            '@apply text-[99px]',
            '@apply rounded-[7px]',
            '@apply font-bold',
            '@apply leading-6',
            '@apply tracking-tight',
        ],
    ],
]) {
    test(`the checker catches ${name} without rejecting neighboring structural styles`, () => {
        for (const declaration of declarations) {
            const errors = checkTokenPolicy(
                {
                    ...fixture,
                    'component.css': `${fixture['component.css']}\n.bad { ${declaration}; }`,
                },
                fixtureGuide,
            )
            assert.ok(
                errors.some((error) => error.startsWith(rule)),
                declaration,
            )
        }
    })
}

test('the checker accepts shared typography, shape and spacing plus optical geometry and resets', () => {
    assert.deepEqual(
        checkTokenPolicy(
            {
                ...fixture,
                'component.css': `${fixture['component.css']}
            .shared {
                font-size: var(--fi-font-size-body);
                font-size: var(--text-sm, .875rem);
                line-height: var(--fi-line-height-body);
                line-height: var(--text-sm--line-height, 1.5rem);
                font-weight: var(--font-weight-medium, 500);
                font-family: var(--font-sans, 'Inter', sans-serif);
                letter-spacing: var(--fi-letter-spacing-body);
                border-radius: var(--radius-md, .375rem);
                border-radius: max(0px, calc(var(--fi-corner-radius) - var(--spacing, .25rem) * .5));
                border-start-end-radius: var(--fi-corner-radius);
                border-inline-end: 1.5px solid var(--fi-muted-color);
                border-block-end: var(--fi-border-width) solid var(--fi-muted-color);
                outline-width: var(--fi-focus-width);
                outline-offset: calc(var(--fi-focus-offset) * -1);
                padding: calc(var(--spacing, .25rem) * 3);
                padding-block: var(--fi-control-gap);
                gap: var(--fi-control-gap);
                row-gap: calc(var(--spacing, .25rem) * 2);
                @apply size-5 gap-2 p-3 rounded-full rounded-t-full rounded-none duration-0 opacity-0 opacity-100;
                @apply text-[var(--fi-font-size-body)] rounded-[var(--fi-corner-radius)];
                width: 99px;
                inset-inline-end: 3px;
                transform: translateY(-25%) rotate(45deg);
            }
            .reset {
                font: inherit;
                font-size: unset;
                font-weight: inherit;
                font-family: revert;
                line-height: normal;
                letter-spacing: normal;
                border-radius: 0;
                border-width: 0px 0;
                border-inline: none;
                outline-width: 0;
                outline-offset: 0px;
                outline-offset: 0.0e00rem;
                padding: 0 0px 0rem;
                padding-inline: 0e0px;
                gap: 0;
                gap: 0e0;
                column-gap: normal;
            }`,
            },
            fixtureGuide,
        ),
        [],
    )
})

test('the checker requires standalone fallbacks for container and palette foundations', () => {
    for (const foundation of [
        '--container-7xl',
        '--color-zinc-50',
        '--color-amber-600',
    ]) {
        const files = {
            ...fixture,
            'tokens.css': `${fixture['tokens.css']} :root { --fixture: var(${foundation}); }`,
        }
        assert.ok(
            checkTokenPolicy(files, fixtureGuide).some((error) =>
                error.startsWith('foundation-fallback:'),
            ),
            foundation,
        )
        files['tokens.css'] =
            `${fixture['tokens.css']} :root { --fixture: var(${foundation}, initial); }`
        assert.deepEqual(checkTokenPolicy(files, fixtureGuide), [])
    }
})

test('the checker permits only the approved density consumers with whitespace-tolerant clamps', () => {
    const declarations = [...densityConsumers]
        .flatMap(([factor, consumers]) =>
            [...consumers].map(
                (consumer) => `${consumer}: calc(var(--spacing, .25rem) * clamp(
            0.5 , var( ${factor} ) , 1.5
        ));`,
            ),
        )
        .join('\n')
    const guide = `${fixtureGuide}\n${[...densityConsumers.values()].flatMap((consumers) => [...consumers]).join('\n')}`
    assert.deepEqual(
        checkTokenPolicy(
            {
                ...fixture,
                'tokens.css': `${fixture['tokens.css']} :root { ${declarations} }`,
            },
            guide,
        ),
        [],
    )
})

for (const [name, rule, declarations] of [
    [
        'width and typography density coupling',
        'density-boundary:',
        [
            '--fi-content-width: calc(80rem * clamp(0.5, var(--fi-layout-density), 1.5))',
            '--fi-content-width: calc(80rem * clamp(0.5, var(--fi-control-density), 1.5))',
            '--fi-font-size-body: calc(1rem * clamp(0.5, var(--fi-control-density), 1.5))',
            '--fi-line-height-body: calc(1rem * clamp(0.5, var(--fi-layout-density), 1.5))',
        ],
    ],
    [
        'the wrong density factor',
        'density-boundary:',
        [
            '--fi-field-gap: calc(var(--spacing, .25rem) * clamp(0.5, var(--fi-control-density), 1.5))',
            '--fi-control-gap: calc(var(--spacing, .25rem) * clamp(0.5, var(--fi-layout-density), 1.5))',
        ],
    ],
    [
        'missing or incomplete density clamps',
        'density-clamp:',
        [
            '--fi-control-gap: calc(var(--spacing, .25rem) * var(--fi-control-density))',
            '--fi-field-gap: calc(var(--spacing, .25rem) * var(--fi-layout-density))',
            '--fi-control-gap: calc(var(--spacing, .25rem) * clamp(0.25, var(--fi-control-density), 1.5))',
            '--fi-control-gap: calc(var(--spacing, .25rem) * clamp(0.5, var(--fi-control-density), 2))',
            '--fi-control-gap: calc(clamp(0.5, var(--fi-control-density), 1.5) * var(--fi-control-density) * var(--spacing, .25rem))',
        ],
    ],
]) {
    test(`the checker catches ${name}`, () => {
        for (const declaration of declarations) {
            const errors = checkTokenPolicy(
                {
                    ...fixture,
                    'tokens.css': `${fixture['tokens.css']} :root { ${declaration}; }`,
                },
                fixtureGuide,
            )
            assert.ok(
                errors.some((error) => error.startsWith(rule)),
                declaration,
            )
        }
    })
}
