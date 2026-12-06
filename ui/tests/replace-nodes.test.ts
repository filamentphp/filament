import assert from 'node:assert/strict'
import { test } from 'node:test'
import type { SchemaComponent } from '../core/contract.ts'
import { replaceNodes } from '../react/replace-nodes.ts'

const field = (name: string, label: string): SchemaComponent => ({
    type: 'text-input',
    key: name,
    props: {
        name,
        label,
        helperText: null,
        required: false,
        disabled: false,
        afterStateUpdated: false,
        live: null,
        type: 'text',
        placeholder: null,
        prefix: null,
        suffix: null,
        maxLength: null,
    },
})

test('`replaceNodes()` replaces components by key at any depth and keeps the others', () => {
    const name = field('name', 'Name')
    const section: SchemaComponent = {
        type: 'section',
        props: { heading: 'Address' },
        schema: [field('city', 'City'), field('zip', 'Zip')],
    }
    const city = field('city', 'City in France')
    const hidden: SchemaComponent = {
        type: 'text-input',
        key: 'name',
        hidden: true,
        props: {} as never,
    }

    const replaced = replaceNodes([name, section], { city, name: hidden })

    assert.deepEqual(replaced, [
        hidden,
        { ...section, schema: [city, section.schema![1]] },
    ])
    assert.equal(replaced[1].schema![1], section.schema![1])
    assert.equal(
        replaceNodes([name], { nope: city })[0],
        name,
        'an unknown key changes nothing',
    )
})
