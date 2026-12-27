import assert from 'node:assert/strict'
import { test } from 'node:test'

import { choose, replacePlaceholders } from '../core/choice.ts'

test('Laravel placeholder casing never reinterprets a replacement as another placeholder', () => {
    assert.equal(
        replacePlaceholders(':name :Name :NAME :COUNT :unknown', {
            name: 'olive :count',
            count: 2,
        }),
        'olive :count Olive :count OLIVE :COUNT 2 :unknown',
    )
})

test('explicit counts and inclusive intervals take precedence over positional forms', () => {
    const line = '{0} None|[1,2] A few|[3,*] Many'
    assert.equal(choose(line, 0, 'en'), 'None')
    assert.equal(choose(line, 2, 'en'), 'A few')
    assert.equal(choose(line, 3, 'en'), 'Many')
})

test('positional forms follow Laravel’s locale order and fall back to the first form', () => {
    const russian = 'одна|несколько|много'
    assert.equal(choose(russian, 21, 'ru_RU'), 'одна')
    assert.equal(choose(russian, 11, 'ru'), 'много')
    assert.equal(choose(russian, 22, 'ru'), 'несколько')
    const arabic = 'zero|one|two|few|many|other'
    assert.deepEqual(
        [0, 1, 2, 3, 11, 100].map((count) => choose(arabic, count, 'ar-EG')),
        ['zero', 'one', 'two', 'few', 'many', 'other'],
    )
    assert.equal(choose('single|plural', 11, 'ar'), 'single')
})
