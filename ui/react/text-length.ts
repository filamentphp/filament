import type { Translate } from './translations'

// HTML length attributes count UTF-16 units. Limit the insertion by code point,
// keeping the text after the caret intact, even when replacing a selection.
export function limitTextLength(
    input: HTMLInputElement | HTMLTextAreaElement | null,
    previous: string,
    value: string,
    maximum?: number,
) {
    if (!input || maximum === undefined || value.length <= maximum) return value

    const limit = Math.max(maximum, Array.from(previous).length)
    const excess = Array.from(value).length - limit
    if (excess <= 0) return value

    // Email inputs don't expose the caret. Reject the edit rather than
    // risk removing part of the existing address.
    if (input.selectionStart === null && previous) {
        input.value = previous
        return previous
    }

    const end = input.selectionStart ?? value.length
    const prefix = Array.from(value.slice(0, end)).slice(0, -excess).join('')
    input.value = prefix + value.slice(end)
    if (input.selectionStart !== null) {
        input.setSelectionRange(prefix.length, prefix.length)
    }

    return input.value
}

export function textLengthError(
    t: Translate,
    value: string,
    minimum?: number,
    maximum?: number,
) {
    const length = minimum || maximum ? Array.from(value).length : 0
    if (minimum && length && length < minimum)
        return t('filament-forms::components.text_input.min_length', {
            count: minimum,
        })
    if (maximum && length > maximum)
        return t('filament-forms::components.text_input.max_length', {
            count: maximum,
        })
    return ''
}
