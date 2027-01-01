import type { TextInputMask } from './contract'

/**
 * Works out the pattern for what the user has typed so far, such as a longer
 * card number pattern once the input starts with `34`. It receives the mask's
 * `arguments` from the server.
 */
export type DynamicMask = (
    input: string,
    maskArguments: Record<string, unknown>,
) => string

const digit = /^\p{Nd}$/u
const letter = /^\p{L}$/u
const mark = /^\p{M}$/u

const tokens: Record<string, (character: string) => boolean> = {
    '9': (character) => digit.test(character),
    a: (character) => letter.test(character),
    '*': (character) => letter.test(character) || digit.test(character),
}

const masks = new Map<string, DynamicMask>()

/**
 * Registers dynamic masks that the server names, such as `Mask::make('cardNumber')`.
 * A later registration of a name replaces an earlier one.
 */
export function registerMasks(registered: Record<string, DynamicMask>): void {
    for (const [name, mask] of Object.entries(registered)) {
        masks.set(name, mask)
    }
}

/** The pattern that applies to `input`, or `null` without a mask, when its name isn't registered or when it works out none. */
export function maskPattern(
    mask: TextInputMask | null | undefined,
    input: string,
): string | null {
    if (!mask) return null
    if (typeof mask === 'string') return mask

    const pattern = masks.get(mask.name)?.(input, mask.arguments ?? {})

    return typeof pattern === 'string' && pattern !== '' ? pattern : null
}

/** Any decimal digit as ASCII, such as full-width `９` or Arabic-Indic `٩`, which the server validates. */
function asciiDigit(character: string): string {
    const codePoint = character.codePointAt(0)!
    let zero = codePoint
    // Unicode keeps each script's digits in runs of ten, starting at zero.
    while (digit.test(String.fromCodePoint(zero - 1))) zero--

    return String((codePoint - zero) % 10)
}

/**
 * Formats `input` with `pattern`. `9` takes a digit, `a` a letter and `*`
 * either, keeping the marks that follow a letter. Other characters are
 * literals, which the mask adds as the user reaches them and keeps when
 * typed. Characters that don't fit are dropped, and `lossless` says whether
 * none were. `caret`, in UTF-16 units, follows the characters the user typed;
 * `forward` places it after literals that follow it, as forward deletion
 * expects.
 */
export function formatMask(
    pattern: string,
    input: string,
    caret = input.length,
    forward = false,
): { value: string; caret: number; lossless: boolean } {
    const characters = Array.from(input)
    const caretIndex = Array.from(input.slice(0, caret)).length
    let value = ''
    let index = 0
    let lossless = true
    let caretAt: number | null = caretIndex === 0 && !forward ? 0 : null

    const reach = () => {
        if (caretAt === null && index === caretIndex && !forward) {
            caretAt = value.length
        }
    }

    for (const token of pattern) {
        if (index >= characters.length) break

        const matches = tokens[token]
        if (!matches) {
            value += token
            if (characters[index] === token) index++
            reach()
            continue
        }

        while (index < characters.length && !matches(characters[index]!)) {
            lossless = false
            index++
            reach()
        }
        if (index >= characters.length) break

        if (forward && caretAt === null && index >= caretIndex) {
            caretAt = value.length
        }
        const character = characters[index]!
        value += digit.test(character) ? asciiDigit(character) : character
        lossless &&= value.endsWith(character)
        index++
        reach()
        while (
            letter.test(character) &&
            index < characters.length &&
            mark.test(characters[index]!)
        ) {
            value += characters[index]
            index++
            reach()
        }
    }

    return {
        value,
        caret: caretAt ?? value.length,
        lossless: lossless && index >= characters.length,
    }
}

/** Formats `input` with whichever pattern `mask` gives it, or returns it unchanged without one. */
export function applyMask(
    mask: TextInputMask | null | undefined,
    input: string,
    caret?: number,
    forward?: boolean,
): { value: string; caret: number; lossless: boolean } {
    const pattern = maskPattern(mask, input)

    return pattern === null
        ? { value: input, caret: caret ?? input.length, lossless: true }
        : formatMask(pattern, input, caret, forward)
}

/** Formats `input` only when that loses none of its characters, such as a value from the server. */
export function formatWithoutLoss(
    mask: TextInputMask | null | undefined,
    input: string,
): string {
    const formatted = applyMask(mask, input)

    return formatted.lossless ? formatted.value : input
}

function moneyPattern(
    input: string,
    maskArguments: Record<string, unknown>,
): string {
    const decimalSeparator =
        typeof maskArguments.decimalSeparator === 'string' &&
        maskArguments.decimalSeparator
            ? maskArguments.decimalSeparator
            : '.'
    const thousandsSeparator =
        typeof maskArguments.thousandsSeparator === 'string'
            ? maskArguments.thousandsSeparator
            : decimalSeparator === ','
              ? '.'
              : ','
    const precision =
        typeof maskArguments.precision === 'number'
            ? Math.max(0, Math.floor(maskArguments.precision))
            : 2

    if (!/\p{Nd}/u.test(input))
        return input.trimStart().startsWith('-') ? '-' : '9'

    const minus = input.trimStart().startsWith('-') ? '-' : ''
    const separator = input.indexOf(decimalSeparator)
    const whole = separator === -1 ? input : input.slice(0, separator)
    const digits = whole.replace(/\P{Nd}/gu, '').length
    let pattern = ''
    for (let position = 0; position < digits; position++) {
        if (position > 0 && (digits - position) % 3 === 0)
            pattern += thousandsSeparator
        pattern += '9'
    }
    if (precision > 0 && separator !== -1) {
        pattern += decimalSeparator + '9'.repeat(precision)
    }

    return minus + pattern
}

registerMasks({ money: moneyPattern })
