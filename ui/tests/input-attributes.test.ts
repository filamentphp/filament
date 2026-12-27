import assert from 'node:assert/strict'
import { test } from 'node:test'

import { withInputAttributes } from '../react/input-attributes.ts'

test('`withInputAttributes()` keeps the input’s own props, joins classes and styles and drops event handlers', () => {
    assert.deepEqual(
        withInputAttributes(
            {
                class: 'font-mono',
                id: 'forged',
                'data-kind': 'title',
                autocomplete: 'off',
                spellcheck: true,
                readonly: true,
                hidden: '',
                multiple: true,
                'data-empty': '',
                style: 'text-align: right; --fi-gap: 2px',
                onclick: 'alert(1)',
                onFocus: 'alert(2)',
            },
            {
                id: 'title',
                className: 'fi-input',
                style: { textAlign: 'left', minHeight: '3lh' },
            },
        ),
        {
            className: 'font-mono fi-input',
            id: 'title',
            'data-kind': 'title',
            autoComplete: 'off',
            spellCheck: '',
            readOnly: true,
            hidden: true,
            multiple: true,
            'data-empty': '',
            style: { textAlign: 'left', '--fi-gap': '2px', minHeight: '3lh' },
        },
    )
})

test('`withInputAttributes()` keeps the extra style when the input sets none', () => {
    assert.deepEqual(
        withInputAttributes(
            { style: 'max-height: 20rem' },
            { id: 'notes', style: undefined },
        ),
        { id: 'notes', style: { maxHeight: '20rem' } },
    )
})

test('`withInputAttributes()` returns the props unchanged without attributes', () => {
    const props = { id: 'title' }

    assert.equal(withInputAttributes(undefined, props), props)
})
