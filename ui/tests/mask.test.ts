import assert from 'node:assert/strict'
import { test } from 'node:test'

import {
    applyMask,
    formatMask,
    formatWithoutLoss,
    registerMasks,
} from '../core/mask.ts'

const phone = '(999) 999-9999'

// The formatted text and caret after an edit, as the input shows them.
const typed = (...edit: Parameters<typeof formatMask>) => {
    const { value, caret } = formatMask(...edit)
    return { value, caret }
}

test('a pattern adds literals as the user reaches them and drops characters that don’t fit', () => {
    assert.deepEqual(typed(phone, '5'), { value: '(5', caret: 2 })
    assert.deepEqual(typed(phone, '555'), { value: '(555', caret: 4 })
    assert.deepEqual(typed(phone, '5551'), { value: '(555) 1', caret: 7 })
    assert.equal(
        formatMask(phone, '555.123.4567 ext 8').value,
        '(555) 123-4567',
    )
    assert.equal(formatMask(phone, '(555) 123-4567').value, '(555) 123-4567')
    assert.equal(formatMask('aa-9999', 'éZ1234').value, 'éZ-1234')
    assert.equal(formatMask('****', '東京1x!').value, '東京1x')
})

test('letters keep the marks that follow them, and digits in any script become ASCII digits', () => {
    assert.equal(formatMask('aa', 'कि ख').value, 'किख')
    assert.equal(formatMask('aa', 'กีข').value, 'กีข')
    assert.equal(formatMask('a-a', 'e\u0301x').value, 'e\u0301-x')
    assert.equal(formatMask('999-999', '０９０١٢٣').value, '090-123')
    assert.equal(formatMask('**', '۴z').value, '4z')
})

test('a value formats without loss only when the mask keeps every character', () => {
    assert.equal(formatWithoutLoss(phone, '5551234567'), '(555) 123-4567')
    assert.equal(formatWithoutLoss(phone, '+1 555 123 4567'), '+1 555 123 4567')
    assert.equal(formatWithoutLoss(phone, '(555) 123-4567'), '(555) 123-4567')
    assert.equal(formatWithoutLoss('99999', 'sw1 1aa'), 'sw1 1aa')
    assert.equal(formatWithoutLoss('999', '١٢٣'), '١٢٣')
    assert.equal(
        formatWithoutLoss(
            { name: 'money', arguments: { precision: 2 } },
            '1234.567',
        ),
        '1234.567',
    )
})

test('deleting keeps the literals the user leaves and moves the caret by the characters typed', () => {
    // Backspace after the space leaves the literals before it.
    assert.deepEqual(typed(phone, '(555) ', 6), { value: '(555) ', caret: 6 })
    // Backspace over `2` in the middle shifts later digits left of the caret.
    assert.deepEqual(typed(phone, '(555) 13-4567', 7), {
        value: '(555) 134-567',
        caret: 7,
    })
    // Backspace over the hyphen puts it back, with the caret before it.
    assert.deepEqual(typed(phone, '(555) 1234567', 9), {
        value: '(555) 123-4567',
        caret: 9,
    })
    // Delete before the hyphen puts it back, with the caret after it.
    assert.deepEqual(typed(phone, '(555) 1234567', 9, true), {
        value: '(555) 123-4567',
        caret: 10,
    })
})

test('typing in the middle keeps the caret after the new character', () => {
    assert.deepEqual(typed(phone, '(555) 9123-4567', 7), {
        value: '(555) 912-3456',
        caret: 7,
    })
    // A pasted run that includes rejected characters.
    assert.deepEqual(typed(phone, '(555) 9-8123-4567', 9), {
        value: '(555) 981-2345',
        caret: 8,
    })
})

test('the caret counts surrogate pairs as single characters', () => {
    assert.deepEqual(typed('** **', '𠀀𠀁𠀂', 4), {
        value: '𠀀𠀁 𠀂',
        caret: 4,
    })
})

test('`money` groups whole digits and limits decimals to the precision', () => {
    const money = (input: string, args: Record<string, unknown> = {}) =>
        applyMask(
            { name: 'money', arguments: { precision: 2, ...args } },
            input,
        ).value

    assert.equal(money('1234567.891'), '1,234,567.89')
    assert.equal(money('1,2345'), '12,345')
    assert.equal(money('-1234'), '-1,234')
    assert.equal(money('-'), '-')
    assert.equal(money('.5'), '.5')
    assert.equal(money('abc'), '')
    assert.equal(money('1234.5', { precision: 0 }), '1,234')
    // Without arguments, `money` keeps two decimals, as `Mask::money()` does.
    assert.equal(applyMask({ name: 'money' }, '1234.567').value, '1,234.56')
    assert.equal(
        money('1234567,891', { decimalSeparator: ',' }),
        '1.234.567,89',
    )
    assert.equal(
        money('1234567.891', { thousandsSeparator: ' ' }),
        '1 234 567.89',
    )
})

test('a registered mask works out the pattern from what was typed, and an unknown name leaves the input alone', () => {
    registerMasks({
        cardNumber: (input) =>
            input.startsWith('34') || input.startsWith('37')
                ? '9999 999999 99999'
                : '9999 9999 9999 9999',
    })

    assert.equal(
        applyMask({ name: 'cardNumber' }, '4111111111111111').value,
        '4111 1111 1111 1111',
    )
    assert.equal(
        applyMask({ name: 'cardNumber' }, '378282246310005').value,
        '3782 822463 10005',
    )
    assert.deepEqual(applyMask({ name: 'unregistered' }, '12-34', 2), {
        value: '12-34',
        caret: 2,
        lossless: true,
    })

    // A mask that works out no pattern leaves the input alone, as Alpine does.
    registerMasks({ unknownIssuer: () => '' })
    assert.equal(applyMask({ name: 'unknownIssuer' }, '12-34').value, '12-34')
})
