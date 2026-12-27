import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { registerHooks } from 'node:module'
import { test } from 'node:test'

import type { Expression, FormValue } from '../core/contract.ts'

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

const { evaluate } = await import('../core/expression.ts')

const state = (path: string): Expression => ({ state: path })
const value = (value: FormValue): Expression => ({ value })

test('state reads only own values, including names inherited by ordinary objects', () => {
    for (const name of ['constructor', 'toString', '__proto__']) {
        assert.equal(evaluate(state(name), {}), null)
        assert.equal(evaluate({ filled: state(name) }, {}), false)
        assert.equal(evaluate(state(name), { [name]: 'present' }), 'present')
    }
})

test('`entryState` previews only nonblank scalars and preserves zero and false', () => {
    const preview: Expression = {
        entryState: [state('constructor'), value('Missing')],
    }
    assert.equal(evaluate(preview, {}), 'Missing')
    for (const input of [null, ' \u0085', ['Ada'], { name: 'Ada' }]) {
        assert.equal(evaluate(preview, { constructor: input }), 'Missing')
    }
    for (const input of [0, '0', false, ' Ada ']) {
        assert.equal(evaluate(preview, { constructor: input }), input)
    }
    const fallback: Expression = {
        entryState: [value(null), state('fallback')],
    }
    for (const input of [null, '\u0085', ['Ada'], { name: 'Ada' }]) {
        assert.equal(evaluate(fallback, { fallback: input }), null)
    }
    assert.equal(evaluate(fallback, { fallback: false }), false)
})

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

test('the browser works out each expression in the shared cases as the servers rendered it', () => {
    const shared = JSON.parse(
        readFileSync(
            new URL(
                '../../conformance/cases/expressions/render.json',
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

    for (const step of shared.steps) {
        walk(step.response.json.schema, step.request.json.state)
    }

    assert.ok(checked > 10, `only ${checked} expressions were checked`)
})

const sharedCase = (path: string) =>
    JSON.parse(
        readFileSync(
            new URL(`../../conformance/cases/${path}`, import.meta.url),
            'utf8',
        ),
    )

test('the browser hides the components with `hiddenWhen` in the shared cases for the values the servers got', () => {
    const shared = sharedCase('expressions/render.json')
    const hiddenWhen = new Map<string, Expression>()

    const walk = (nodes: (CaseNode | string)[]) => {
        for (const node of nodes) {
            if (typeof node === 'string') {
                continue
            }

            const { key, hiddenWhen: expression } = node as CaseNode & {
                key?: string
                hiddenWhen?: Expression
            }

            if (key && expression) {
                hiddenWhen.set(key, expression)
            }

            walk(node.schema ?? [])
        }
    }

    walk(shared.steps[0].response.json.schema)

    // Whether each is hidden for each step's values: the company details
    // while the company is blank, the guardian over 17, and the note while
    // the quantity isn't positive.
    const company = [true, true, true, true, true, false, true, true, true]

    assert.equal(hiddenWhen.size, 3)
    shared.steps.forEach(
        (
            step: { request: { json: { state: Record<string, FormValue> } } },
            index: number,
        ) => {
            const values = step.request.json.state

            assert.deepEqual(
                Object.fromEntries(
                    [...hiddenWhen].map(([key, expression]) => [
                        key,
                        evaluate(expression, values),
                    ]),
                ),
                {
                    'expressions.company_details': company[index],
                    'expressions.guardian': true,
                    'expressions.rows.k1.note': false,
                },
                `step ${index}`,
            )
        },
    )
})

test('the browser compares the huge amounts in the shared case as numbers, as the servers do', () => {
    const shared = sharedCase('expressions/huge-numbers.json')

    // The case's form shows these texts for its `amount`.
    const over: Expression = {
        if: [
            { gt: [state('amount'), value(10000)] },
            value('over'),
            value('not over'),
        ],
    }
    const under: Expression = {
        if: [
            { lt: [state('amount'), value(-10000)] },
            value('under'),
            value('not under'),
        ],
    }

    for (const step of shared.steps) {
        const values = step.request.json.state
        const [, rendered, renderedUnder] = step.response.json.schema

        assert.equal(evaluate(over, values), rendered.props.content)
        assert.equal(evaluate(under, values), renderedUnder.props.content)
    }
})
