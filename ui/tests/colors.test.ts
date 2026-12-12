import assert from 'node:assert/strict'
import { test } from 'node:test'

import {
    contrast,
    discoverColor,
    resolveColorMap,
    type ColorMap,
    type RGBA,
} from '../core/colors.ts'

test('`contrast()` distinguishes both sides of the normal-text AA boundary', () => {
    assert.equal(contrast([0, 0, 0], [255, 255, 255]), 21)
    assert.ok(contrast([119, 119, 119], [255, 255, 255]) < 4.5)
    assert.ok(contrast([118, 118, 118], [255, 255, 255]) > 4.5)
    assert.ok(contrast([255, 255, 255], [28, 57, 142]) > 4.5)
})

test('`resolveColorMap()` tries complete component combinations before permitted neutral fallbacks', () => {
    const map: ColorMap = {
        authored: 'background-color',
        light: [
            {
                'background-color': { shades: [400] },
                color: {
                    shades: [500],
                    against: 'background-color',
                    fallback: 'neutral',
                },
                'border-color': {
                    shades: [900],
                    against: 'surface',
                    minContrast: 3,
                },
            },
            {
                'background-color': { shades: [100, 50] },
                color: {
                    shades: [900],
                    against: 'background-color',
                    fallback: 'neutral',
                },
                'border-color': {
                    shades: [500],
                    against: 'surface',
                    minContrast: 3,
                },
            },
        ],
        dark: [
            {
                'background-color': { shades: [900] },
                color: {
                    shades: [50],
                    against: 'background-color',
                    fallback: 'neutral',
                },
            },
        ],
    }
    const palette = new Map<number, RGBA>([
        [50, [255, 255, 255, 1]],
        [100, [240, 240, 240, 1]],
        [400, [180, 180, 180, 1]],
        [500, [120, 120, 120, 1]],
        [900, [20, 20, 20, 1]],
    ])
    assert.deepEqual(
        resolveColorMap(map, 'light', palette, [255, 255, 255])?.styles,
        {
            'background-color': [240, 240, 240],
            color: [20, 20, 20],
            'border-color': [120, 120, 120],
        },
    )
    assert.deepEqual(resolveColorMap(map, 'dark', palette, [0, 0, 0])?.styles, {
        'background-color': [20, 20, 20],
        color: [255, 255, 255],
    })
    assert.deepEqual(
        resolveColorMap(map, 'dark', palette, [0, 0, 0], [28, 57, 142, 1])
            ?.styles,
        {
            'background-color': [28, 57, 142],
            color: [255, 255, 255],
        },
    )
})

test('`resolveColorMap()` composites each role against its own surface and respects explicit shade priority', () => {
    const combination = {
        'background-color': { shades: [100] },
        color: { shades: [800, 900], against: 'background-color' },
    } as const
    const map: ColorMap = {
        authored: 'background-color',
        light: [combination],
        dark: [combination],
    }
    const palette = new Map<number, RGBA>([
        [100, [255, 255, 255, 0.5]],
        [800, [0, 0, 0, 0.9]],
        [900, [0, 0, 0, 1]],
    ])
    assert.deepEqual(
        resolveColorMap(map, 'light', palette, [100, 100, 100])?.styles,
        {
            'background-color': [178, 178, 178],
            color: [18, 18, 18],
        },
    )
    const impossible = {
        color: {
            shades: [],
            against: 'surface',
            minContrast: 22,
            fallback: 'neutral',
        },
    } as const
    assert.equal(
        resolveColorMap(
            { authored: 'color', light: [impossible], dark: [impossible] },
            'light',
            palette,
            [255, 255, 255],
        ),
        null,
    )
})

test('`resolveColorMap()` checks explicit neutral candidates in the declared shade order', () => {
    const combination = {
        'background-color': { shades: [600] },
        color: { shades: [50, 'white', 'black'], against: 'background-color' },
    } as const
    const map: ColorMap = {
        authored: 'background-color',
        light: [combination],
        dark: [combination],
    }
    const palette = new Map<number, RGBA>([
        [50, [254, 242, 242, 1]],
        [600, [231, 0, 11, 1]],
    ])
    assert.deepEqual(
        resolveColorMap(map, 'light', palette, [255, 255, 255])?.styles,
        {
            'background-color': [231, 0, 11],
            color: [255, 255, 255],
        },
    )
    palette.set(50, [255, 250, 250, 1])
    assert.deepEqual(
        resolveColorMap(map, 'light', palette, [255, 255, 255])?.styles.color,
        [255, 250, 250],
    )
    palette.set(600, [230, 230, 230, 1])
    assert.deepEqual(
        resolveColorMap(map, 'light', palette, [255, 255, 255])?.styles.color,
        [0, 0, 0],
    )
})

test('`resolveColorMap()` keeps a label readable across resting and stylesheet-owned hover surfaces', () => {
    const combination = {
        '--hover-background': { variable: '--hover-fill' },
        color: {
            shades: [500, 600],
            against: ['surface', '--hover-background'],
            fallback: 'neutral',
        },
    } as const
    const map: ColorMap = {
        authored: 'color',
        light: [combination],
        dark: [combination],
    }
    const palette = new Map<number, RGBA>([
        [500, [118, 118, 118, 1]],
        [600, [90, 90, 90, 1]],
    ])
    const variables = new Map<string, RGBA>([['--hover-fill', [0, 0, 0, 0.1]]])
    assert.deepEqual(
        resolveColorMap(
            map,
            'light',
            palette,
            [255, 255, 255],
            undefined,
            variables,
        ),
        {
            styles: {
                '--hover-background': [230, 230, 230],
                color: [90, 90, 90],
            },
            authoredContrastBelowMinimum: false,
        },
    )
    const authored = resolveColorMap(
        map,
        'light',
        palette,
        [255, 255, 255],
        [118, 118, 118, 1],
        variables,
    )
    assert.deepEqual(authored?.styles.color, [118, 118, 118])
    assert.equal(authored?.authoredContrastBelowMinimum, true)
    palette.delete(600)
    assert.deepEqual(
        resolveColorMap(
            map,
            'light',
            palette,
            [255, 255, 255],
            undefined,
            variables,
        )?.styles.color,
        [0, 0, 0],
    )
})

test('`discoverColor()` prefers a mode override, then a single value, sparse shades and finally Tailwind', () => {
    const properties = new Map([
        ['--indigo-dark', '#eee'],
        ['--indigo', '#444'],
        ['--indigo-100', '#abc'],
        ['--indigo-700', '#123'],
        ['--color-indigo-100', '#fed'],
    ])
    const read = (property: string) => properties.get(property) ?? ''
    assert.deepEqual(discoverColor('indigo', 'dark', read), {
        raw: '#eee',
        shades: [],
        values: ['#eee'],
    })
    assert.deepEqual(discoverColor('indigo', 'light', read), {
        raw: '#444',
        shades: [],
        values: ['#444'],
    })
    properties.delete('--indigo')
    assert.deepEqual(discoverColor('indigo', 'light', read), {
        raw: '',
        shades: [100, 700],
        values: ['#abc', '#123'],
    })
    properties.delete('--indigo-100')
    properties.delete('--indigo-700')
    const palette = discoverColor('indigo', 'light', read)
    assert.ok(palette && palette !== 'theme')
    assert.equal(palette.values[1], '#fed')
    assert.equal(palette.values.length, 11)
    properties.set('--primary-palette', 'indigo')
    assert.deepEqual(discoverColor('primary', 'light', read, true), palette)
    assert.equal(discoverColor('gray', 'light', read), null)
})

test('`discoverColor()` rejects malformed names and invalid or incomplete explicit shade lists', () => {
    assert.equal(
        discoverColor('bad; color:red', 'light', () => assert.fail()),
        null,
    )
    for (const list of ['100 100', '1001', '-1', '0.5', '10 990', '1e2']) {
        assert.equal(
            discoverColor('brand', 'light', (property) => {
                if (property === '--brand-shades') return list
                return property === '--brand-990' || !/\d$/.test(property)
                    ? ''
                    : 'red'
            }),
            null,
        )
    }
})
