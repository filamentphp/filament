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
        props: {},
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

test('`replaceNodes()` replaces a nested repeater item by its key, and an outer replacement wins over one inside it', () => {
    const item = (key: string, schema: SchemaComponent[]): SchemaComponent => ({
        type: 'repeater-item',
        key,
        props: { item: key.split('.').at(-1)! },
        schema,
    })
    const url = field('members.a.links.x.url', 'URL')
    const links: SchemaComponent = {
        type: 'repeater',
        key: 'members.a.links',
        props: {
            ...field('members.a.links', 'Links').props,
            addActionLabel: 'Add',
        },
        schema: [item('members.a.links.x', [url])],
    }
    const members = [item('members.a', [links])]
    const newUrl = field('members.a.links.x.url', 'Link')

    const inner = replaceNodes(members, { 'members.a.links.x.url': newUrl })
    assert.equal(inner[0].schema![0].schema![0].schema![0], newUrl)

    const outer = item('members.a', [])
    assert.deepEqual(
        replaceNodes(members, {
            'members.a': outer,
            'members.a.links.x.url': newUrl,
        }),
        [outer],
    )
})

test('`replaceNodes()` shows a hidden component again, and leaves keys under a hidden one alone', () => {
    const hidden: SchemaComponent = {
        type: 'section',
        key: 'details',
        hidden: true,
        props: {},
    }
    const shown: SchemaComponent = {
        type: 'section',
        key: 'details',
        props: { heading: 'Details', description: null },
        schema: [field('vat', 'VAT')],
    }

    assert.deepEqual(replaceNodes([hidden], { details: shown }), [shown])
    assert.equal(
        replaceNodes([hidden], { vat: field('vat', 'Tax') })[0],
        hidden,
    )
})
