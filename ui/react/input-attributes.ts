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
    srcset: 'srcSet',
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

// An absent boolean prop is still a decision made by the field.
const controlled = new Set([
    'value',
    'defaultvalue',
    'checked',
    'defaultchecked',
    'disabled',
    'required',
    'aria-required',
    'aria-disabled',
    'aria-invalid',
    'type',
    'name',
])

const reserved = new Set([
    'dangerouslysetinnerhtml',
    'children',
    'key',
    'ref',
    'render',
    'controller',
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
 * element: the element's own props win, except classes, styles and description IDs, which join.
 */
export function withInputAttributes<Props extends object>(
    attributes: FieldProps['extraInputAttributes'],
    props: Props,
): Props {
    return withAttributes(attributes, props, controlled)
}

export function withAttributes<Props extends object>(
    attributes: FieldProps['extraAttributes'],
    props: Props,
    excluded?: Set<string>,
): Props {
    if (!attributes) {
        return props
    }

    const extra: Record<string, unknown> = {}

    for (const [name, value] of Object.entries(attributes)) {
        const lowerName = name.toLowerCase()

        if (
            lowerName.startsWith('on') ||
            reserved.has(lowerName) ||
            excluded?.has(lowerName)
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

    const ownStyle = (props as { style?: CSSProperties }).style
    const extraStyle = extra.style as CSSProperties | undefined
    const joinedStyle =
        extraStyle && ownStyle
            ? { ...extraStyle, ...ownStyle }
            : (ownStyle ?? extraStyle)

    const attributesWithProps = {
        ...extra,
        ...props,
        ...(className ? { className } : {}),
        ...(joinedStyle ? { style: joinedStyle } : {}),
    }
    if (typeof extra['aria-describedby'] === 'string') {
        const ids = [
            extra['aria-describedby'],
            (props as { 'aria-describedby'?: string })['aria-describedby'],
        ]
            .join(' ')
            .trim()
            .split(/\s+/)
        return {
            ...attributesWithProps,
            'aria-describedby': [...new Set(ids)].join(' ') || undefined,
        }
    }
    return attributesWithProps
}
