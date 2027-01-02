import { test } from 'node:test'
import assert from 'node:assert/strict'
import tagsInputFormComponent from '../../packages/forms/resources/js/components/tags-input.js'

const pasteIntoTagsInput = (text, splitKeys, initialState = []) => {
    const component = tagsInputFormComponent({
        state: [...initialState],
        splitKeys,
        tagAddedMessage: 'Added :tag',
        tagRemovedMessage: 'Removed :tag',
    })

    component.$nextTick = (callback) => callback()
    component.$refs = {}
    component.newTag = text
    component.input['x-on:paste'].call(component)

    return component.state
}

test('pasting does not split words on named keys like `Tab` or `Enter`', () => {
    assert.deepEqual(pasteIntoTagsInput('Table', ['Tab', ' ']), ['Table'])
    assert.deepEqual(pasteIntoTagsInput('Tablet Catalog', ['Tab', ' ']), [
        'Tablet',
        'Catalog',
    ])
    assert.deepEqual(pasteIntoTagsInput('alpha,Table,beta', ['Tab', ',']), [
        'alpha',
        'Table',
        'beta',
    ])
    assert.deepEqual(pasteIntoTagsInput('Enterprise Table', ['Enter', 'Tab']), [
        'Enterprise Table',
    ])
})

test('pasting splits on actual tab and newline characters when `Tab` or `Enter` are configured', () => {
    assert.deepEqual(pasteIntoTagsInput('alpha\tTable\tbeta', ['Tab']), [
        'alpha',
        'Table',
        'beta',
    ])
    assert.deepEqual(
        pasteIntoTagsInput('Enterprise\r\nTable\tbeta', ['Enter', 'Tab']),
        ['Enterprise', 'Table', 'beta'],
    )
})

test('pasting ignores empty and other non-character keys instead of splitting every character or matching key names', () => {
    assert.deepEqual(pasteIntoTagsInput('hello', ['']), ['hello'])
    assert.deepEqual(pasteIntoTagsInput('hello', ['', 'Tab']), ['hello'])
    assert.deepEqual(
        pasteIntoTagsInput('ArrowRight Escape', ['ArrowRight', 'Escape']),
        ['ArrowRight Escape'],
    )
})

test('pasting still splits on single-character keys including regex metacharacters and Unicode characters', () => {
    assert.deepEqual(pasteIntoTagsInput('alpha|beta|gamma', ['|']), [
        'alpha',
        'beta',
        'gamma',
    ])
    assert.deepEqual(pasteIntoTagsInput('a.b+c', ['.', '+']), ['a', 'b', 'c'])
    assert.deepEqual(pasteIntoTagsInput('alpha、beta', ['、']), [
        'alpha',
        'beta',
    ])
    assert.deepEqual(pasteIntoTagsInput('alpha, beta', []), ['alpha, beta'])
})
