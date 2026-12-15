import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import { test } from 'node:test'

registerHooks({
    resolve: (specifier, context, nextResolve) => {
        try {
            return nextResolve(specifier, context)
        } catch (error) {
            if (
                !specifier.startsWith('.') ||
                /\.[cm]?[jt]sx?$/.test(specifier)
            ) {
                throw error
            }

            return nextResolve(`${specifier}.ts`, context)
        }
    },
})

const { __, transChoice } = await import('../core/translations.ts')

test('`__()` fills placeholders and leaves unknown ones', () => {
    assert.equal(
        __('filament-forms::components.select.actions.remove_option.label', {
            label: 'Red :count',
        }),
        'Remove Red :count',
    )
    assert.equal(
        __('filament-forms::components.repeater.actions.add.label'),
        'Add to :label',
    )
})

test('`transChoice()` picks the singular only for one', () => {
    const key = 'filament-forms::components.select.search_results_message'
    assert.equal(transChoice(key, 1), '1 result')
    assert.equal(transChoice(key, 0), '0 results')
    assert.equal(transChoice(key, 2), '2 results')
    assert.equal(transChoice(key, -1), '-1 result')
})
