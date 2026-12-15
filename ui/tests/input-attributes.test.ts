import assert from 'node:assert/strict'
import { test } from 'node:test'

import { withInputAttributes } from '../react/input-attributes.ts'

test('`withInputAttributes()` keeps the input’s own props, joins classes and drops event handlers', () => {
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
            { id: 'title', className: 'fi-input' },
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
            style: { textAlign: 'right', '--fi-gap': '2px' },
        },
    )
})

test('`withInputAttributes()` returns the props unchanged without attributes', () => {
    const props = { id: 'title' }

    assert.equal(withInputAttributes(undefined, props), props)
})
