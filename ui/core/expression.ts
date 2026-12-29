import type { Expression, FormValue, Responsive } from './contract'
import { ownValue } from './object'

/** Grid declarations contain fixed maps, literal resets and conditional maps. */
export function isGridExpression(
    value: Responsive<unknown> | Expression,
): value is Expression {
    return 'if' in value || 'switch' in value || 'value' in value
}

/**
 * The value of `expression` for a form's `values`, flat by state path, as the
 * server works it out for the same values.
 */
export function evaluate(
    expression: Expression,
    values: Record<string, FormValue>,
): FormValue {
    if ('state' in expression) {
        return ownValue(values, expression.state) ?? null
    }

    if ('entryState' in expression) {
        for (const candidate of expression.entryState) {
            const value = evaluate(candidate, values)

            if (typeof value !== 'object' && !blank(value)) {
                return value
            }
        }

        return null
    }

    if ('value' in expression) {
        return expression.value
    }

    if ('eq' in expression) {
        const [left, right] = expression.eq

        return sameValue(evaluate(left, values), evaluate(right, values))
    }

    if ('in' in expression) {
        const value = evaluate(expression.in[0], values)
        const options = evaluate(expression.in[1], values)
        const held = Array.isArray(value) ? value : [value]

        return (
            Array.isArray(options) &&
            held.some((item) =>
                options.some((option) => sameValue(item, option)),
            )
        )
    }

    if ('gt' in expression || 'lt' in expression) {
        const [left, right] = 'gt' in expression ? expression.gt : expression.lt
        const leftNumber = toNumber(evaluate(left, values))
        const rightNumber = toNumber(evaluate(right, values))

        if (leftNumber === null || rightNumber === null) {
            return false
        }

        return 'gt' in expression
            ? leftNumber > rightNumber
            : leftNumber < rightNumber
    }

    if ('filled' in expression) {
        return !blank(evaluate(expression.filled, values))
    }

    if ('not' in expression) {
        return evaluate(expression.not, values) !== true
    }

    if ('all' in expression) {
        return expression.all.every((item) => evaluate(item, values) === true)
    }

    if ('any' in expression) {
        return expression.any.some((item) => evaluate(item, values) === true)
    }

    if ('if' in expression) {
        const [condition, then, otherwise] = expression.if

        return evaluate(
            evaluate(condition, values) === true ? then : otherwise,
            values,
        )
    }

    const subject = evaluate(expression.switch, values)
    const matched = expression.cases.find(([when]) => sameValue(subject, when))

    return evaluate(matched ? matched[1] : expression.otherwise, values)
}

/**
 * Whether two values are the same JSON, without converting types, comparing
 * numbers by value and objects by their own keys in any order. A missing
 * value is only the same as another missing one.
 */
export function sameValue(
    left: FormValue | undefined,
    right: FormValue | undefined,
): boolean {
    if (Array.isArray(left) || Array.isArray(right)) {
        return (
            Array.isArray(left) &&
            Array.isArray(right) &&
            left.length === right.length &&
            left.every((item, index) => sameValue(item, right[index]))
        )
    }

    if (isObject(left) || isObject(right)) {
        if (!isObject(left) || !isObject(right)) {
            return false
        }

        const keys = Object.keys(left)

        return (
            keys.length === Object.keys(right).length &&
            keys.every(
                (key) =>
                    Object.hasOwn(right, key) &&
                    sameValue(left[key], right[key]),
            )
        )
    }

    return left === right
}

function isObject(
    value: FormValue | undefined,
): value is { [key: string]: FormValue } {
    return typeof value === 'object' && value !== null && !Array.isArray(value)
}

/** A number, or text written as a decimal number, as a number. */
function toNumber(value: FormValue): number | null {
    if (typeof value === 'number') {
        return value
    }

    return typeof value === 'string' && /^-?[0-9]+(\.[0-9]+)?$/.test(value)
        ? Number(value)
        : null
}

/**
 * Unicode's White_Space characters, which Rust's `str::trim` and Go's `strings.TrimSpace`
 * remove, unlike JavaScript's `trim()`, which also removes U+FEFF and keeps U+0085.
 */
const whiteSpace =
    /^[\t\n\v\f\r \u0085\u00a0\u1680\u2000-\u200a\u2028\u2029\u202f\u205f\u3000]*$/

/** Whether a value is blank, as a required field's is on the server. */
function blank(value: FormValue): boolean {
    if (value === null) {
        return true
    }

    if (typeof value === 'string') {
        return whiteSpace.test(value)
    }

    if (Array.isArray(value)) {
        return value.length === 0
    }

    return typeof value === 'object' && Object.keys(value).length === 0
}
