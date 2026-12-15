import type { CSSProperties } from 'react'

import type { FieldProps } from '../core/contract'

const reactNames: Record<string, string> = {
    autocapitalize: 'autoCapitalize',
    autocomplete: 'autoComplete',
    autofocus: 'autoFocus',
    class: 'className',
    enterkeyhint: 'enterKeyHint',
    for: 'htmlFor',
    formnovalidate: 'formNoValidate',
    inputmode: 'inputMode',
    maxlength: 'maxLength',
    minlength: 'minLength',
    novalidate: 'noValidate',
    readonly: 'readOnly',
    spellcheck: 'spellCheck',
    tabindex: 'tabIndex',
}

// HTML boolean attributes, which React omits for `''`, so a value-less
// attribute (`true` or `''`) becomes `true` for them.
const booleanNames = new Set([
    'autoFocus',
    'checked',
    'disabled',
    'formNoValidate',
    'hidden',
    'inert',
    'multiple',
    'noValidate',
    'readOnly',
    'required',
])

function style(text: string): CSSProperties {
    const properties: Record<string, string> = {}

    for (const declaration of text.split(';')) {
        const separator = declaration.indexOf(':')

        if (separator > 0) {
            const name = declaration.slice(0, separator).trim()
            properties[
                name.startsWith('--')
                    ? name
                    : name.replace(/-([a-z])/g, (_, letter: string) =>
                          letter.toUpperCase(),
                      )
            ] = declaration.slice(separator + 1).trim()
        }
    }

    return properties as CSSProperties
}

/**
 * Merges a field's `extraInputAttributes` under the props of its input
 * element: the element's own props win, except `className`, which joins.
 */
export function withInputAttributes<Props extends object>(
    attributes: FieldProps['extraInputAttributes'],
    props: Props,
): Props {
    if (!attributes) {
        return props
    }

    const extra: Record<string, unknown> = {}

    for (const [name, value] of Object.entries(attributes)) {
        const lowerName = name.toLowerCase()

        if (
            lowerName.startsWith('on') ||
            lowerName === 'dangerouslysetinnerhtml'
        ) {
            continue
        }

        const reactName = reactNames[lowerName] ?? name

        extra[reactName] =
            reactName === 'style' && typeof value === 'string'
                ? style(value)
                : value === true || value === ''
                  ? booleanNames.has(reactName) || ''
                  : value
    }

    const className = [
        extra.className,
        (props as { className?: unknown }).className,
    ]
        .filter((name) => typeof name === 'string' && name !== '')
        .join(' ')

    return { ...extra, ...props, ...(className ? { className } : {}) }
}
