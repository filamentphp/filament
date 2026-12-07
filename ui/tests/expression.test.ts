import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

import type { Expression, FormValue } from '../core/contract.ts'
import { evaluate } from '../core/expression.ts'

const state = (path: string): Expression => ({ state: path })
const value = (value: FormValue): Expression => ({ value })

test('`eq` compares JSON without converting types', () => {
    const values = { text: '1', number: 1, list: ['a', 'b'] }

    assert.equal(evaluate({ eq: [state('text'), value(1)] }, values), false)
    assert.equal(evaluate({ eq: [state('number'), value(1)] }, values), true)
    assert.equal(
        evaluate({ eq: [state('list'), value(['a', 'b'])] }, values),
        true,
    )
    assert.equal(
        evaluate({ eq: [state('list'), value(['b', 'a'])] }, values),
        false,
    )
    assert.equal(
        evaluate({ eq: [state('missing'), value(null)] }, values),
        true,
    )
})

test('`in` matches a value, or any item of a list', () => {
    const options = value(['a', 'b'])

    assert.equal(evaluate({ in: [state('one'), options] }, { one: 'b' }), true)
    assert.equal(
        evaluate({ in: [state('many'), options] }, { many: ['z', 'a'] }),
        true,
    )
    assert.equal(
        evaluate({ in: [state('many'), options] }, { many: [] }),
        false,
    )
})

test('`gt` and `lt` read decimal text as numbers, and nothing else', () => {
    const greater = (held: FormValue) =>
        evaluate({ gt: [state('age'), value(17)] }, { age: held })

    assert.equal(greater('18'), true)
    assert.equal(greater('17'), false)
    assert.equal(greater('17.5'), true)
    assert.equal(greater(18), true)
    assert.equal(greater('1e3'), false)
    assert.equal(greater(' 18'), false)
    assert.equal(greater('18.'), false)
    assert.equal(greater(true), false)
    assert.equal(
        evaluate({ lt: [state('age'), value(-1.5)] }, { age: '-2' }),
        true,
    )
})

test('`filled` treats whitespace, empty lists and objects as blank', () => {
    const filled = (held: FormValue) =>
        evaluate({ filled: state('x') }, { x: held })

    assert.equal(filled('  '), false)
    assert.equal(filled([]), false)
    assert.equal(filled({}), false)
    assert.equal(filled(null), false)
    assert.equal(filled(0), true)
    assert.equal(filled(false), true)
})

test('logic treats only `true` as true', () => {
    assert.equal(evaluate({ not: value('yes') }, {}), true)
    assert.equal(evaluate({ all: [value(true), value(1)] }, {}), false)
    assert.equal(evaluate({ any: [value(1), value(true)] }, {}), true)
    assert.equal(evaluate({ all: [] }, {}), true)
    assert.equal(evaluate({ any: [] }, {}), false)
    assert.equal(
        evaluate({ if: [value('yes'), value('a'), value('b')] }, {}),
        'b',
    )
})

test('`switch` returns the first matching case, or `otherwise`', () => {
    const contact: Expression = {
        switch: state('by'),
        cases: [
            ['phone', value('tel')],
            ['phone', value('never')],
        ],
        otherwise: value('email'),
    }

    assert.equal(evaluate(contact, { by: 'phone' }), 'tel')
    assert.equal(evaluate(contact, { by: 'post' }), 'email')
    assert.equal(evaluate(contact, {}), 'email')
})

interface CaseNode {
    props?: Record<string, unknown>
    expressions?: Record<string, Expression>
    schema?: (CaseNode | string)[]
}

test('the browser works out each condition in the shared cases as the servers rendered it', () => {
    const conditions = JSON.parse(
        readFileSync(
            new URL(
                '../../conformance/cases/conditions/render.json',
                import.meta.url,
            ),
            'utf8',
        ),
    )
    let checked = 0

    const walk = (
        nodes: (CaseNode | string)[],
        values: Record<string, FormValue>,
    ) => {
        for (const node of nodes) {
            if (typeof node === 'string') {
                continue
            }

            for (const [name, expression] of Object.entries(
                node.expressions ?? {},
            )) {
                const rendered = node.props?.[name]

                if (rendered !== undefined) {
                    assert.deepEqual(
                        evaluate(expression, values),
                        rendered,
                        name,
                    )
                    checked++
                }
            }

            walk(node.schema ?? [], values)
        }
    }

    for (const step of conditions.steps) {
        walk(step.response.json.schema, step.request.json.state)
    }

    assert.ok(checked > 10, `only ${checked} conditions were checked`)
})
