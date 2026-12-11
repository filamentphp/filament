import assert from 'node:assert/strict'
import { test } from 'node:test'

import { colorRegistry, contrast, readableColor } from '../core/colors.ts'

test('`contrast()` distinguishes both sides of the normal-text AA boundary', () => {
    assert.equal(contrast([0, 0, 0], [255, 255, 255]), 21)
    assert.ok(contrast([119, 119, 119], [255, 255, 255]) < 4.5)
    assert.ok(contrast([118, 118, 118], [255, 255, 255]) > 4.5)
    assert.deepEqual(
        readableColor(
            [
                [255, 255, 0],
                [20, 50, 90],
            ],
            [255, 255, 255],
        ),
        [20, 50, 90],
    )
    assert.deepEqual(
        readableColor([[128, 128, 128]], [128, 128, 128]),
        [0, 0, 0],
    )
    assert.deepEqual(readableColor([], [28, 57, 142]), [255, 255, 255])
})

test('`colorRegistry()` rejects malformed and duplicate registrations', () => {
    for (const registrations of [
        [{ name: 'bad; color:red', format: 'single' }],
        [
            { name: 'navy', format: 'single' },
            { name: 'navy', format: 'pair' },
        ],
        [{ name: 'brand', format: 'palette', shades: [] }],
        [{ name: 'brand', format: 'palette', shades: [100, 100] }],
        [{ name: 'brand', format: 'palette', shades: [0.5] }],
    ]) {
        assert.throws(() =>
            colorRegistry(registrations as Parameters<typeof colorRegistry>[0]),
        )
    }
    assert.equal(
        colorRegistry([
            { name: 'brand', format: 'palette', shades: [900, 50, 500] },
        ]).size,
        1,
    )
})
