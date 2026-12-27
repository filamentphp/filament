import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { registerHooks } from 'node:module'
import { test } from 'node:test'

import type { SchemaComponent } from '../core/contract.ts'

// The package imports its modules without extensions, as bundlers resolve
// them, so Node tries `.ts` when a relative import has none.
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

const { fieldNames, renderKeys, shownValues } =
    await import('../react/schema-values.ts')
const { evaluate } = await import('../core/expression.ts')

const input = (name: string, key?: string): SchemaComponent => ({
    type: 'text-input',
    ...(key === undefined ? {} : { key }),
    props: {
        name,
        label: name,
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

const text = (content: string): SchemaComponent => ({
    type: 'text',
    props: {
        content,
        color: 'gray',
        size: 'sm',
        weight: 'normal',
        badge: false,
    },
})

test('`fieldNames()` collects the names of the fields rendered at any depth, and none under a hidden component', () => {
    const schema: SchemaComponent[] = [
        input('title', 'form.title'),
        { type: 'text-input', key: 'form.secret', hidden: true, props: {} },
        { type: 'section', key: 'form.locked', hidden: true, props: {} },
        {
            type: 'section',
            key: 'form.billing',
            props: { heading: 'Billing', description: null },
            schema: [
                input('billing_type', 'form.billing.billing_type'),
                {
                    type: 'slot',
                    key: 'form.billing.afterHeader',
                    props: { slot: 'afterHeader' },
                    schema: [input('header.note')],
                },
                {
                    type: 'slot',
                    key: 'form.billing.footer',
                    props: { slot: 'footer' },
                    schema: [input('footer.note')],
                },
                {
                    type: 'repeater-item',
                    key: 'form.members.a',
                    props: { item: 'a' },
                    schema: [input('members.a.name', 'form.members.a.name')],
                },
            ],
        },
        text('Not a field'),
        {
            type: 'custom-collection',
            props: { name: 'notes', itemIdentity: '_record' },
            schema: [
                {
                    type: 'custom-item',
                    props: { item: 'a' },
                    schema: [input('notes.a.body')],
                },
            ],
        },
    ]

    assert.deepEqual(
        [...fieldNames(schema)],
        [
            'title',
            'billing_type',
            'header.note',
            'footer.note',
            'members.a.name',
            'notes',
            'notes.a._record',
            'notes.a.body',
        ],
    )
})

test('`shownValues()` keeps only the values of the fields at `names`', () => {
    assert.deepEqual(
        shownValues(
            { code: '', secret: 'forged', 'members.a.name': 'Ann' },
            new Set(['code', 'members.a.name']),
        ),
        { code: '', 'members.a.name': 'Ann' },
    )
})

test('`renderKeys()` keys a component without a key by its type and place among those, so an insertion keeps the others', () => {
    const before = [text('A'), input('title', 'form.title'), text('B')]
    const after = [
        { type: 'section', props: { heading: 'New', description: null } },
        ...before,
    ] satisfies SchemaComponent[]

    assert.deepEqual(renderKeys(before), ['text#0', 'form.title', 'text#1'])
    assert.deepEqual(renderKeys(after), [
        'section#0',
        'text#0',
        'form.title',
        'text#1',
    ])
})

test('expressions read a field the shared case hides by a fixed value as `null`, whatever the browser holds', () => {
    const shared = JSON.parse(
        readFileSync(
            new URL(
                '../../conformance/cases/expressions/hidden-field-reads-as-null.json',
                import.meta.url,
            ),
            'utf8',
        ),
    )
    const form = (
        shared.steps[0].response.json.props.page.schema as unknown[]
    ).find(
        (node): node is SchemaComponent =>
            typeof node === 'object' &&
            node !== null &&
            (node as SchemaComponent).key === 'secrets',
    )!
    const code = form.schema!.find((node) => node.key === 'secrets.code')!
    // What a forged request holds, as a browser would that kept a value.
    const values = shared.steps[1].request.json.state

    assert.equal(evaluate(code.hiddenWhen!, values), true)
    assert.equal(
        evaluate(
            code.hiddenWhen!,
            shownValues(values, fieldNames(form.schema!)),
        ),
        false,
    )
})
