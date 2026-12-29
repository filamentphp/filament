import {
    type MouseEvent,
    type ReactElement,
    type ReactNode,
    useContext,
} from 'react'

import type { AffixProps } from '../core/contract'
import type { ColorMap } from '../core/colors'
import { ButtonScopeContext } from './action'
import { useComponentColor } from './colors'
import { Icon, hasIcon } from './icon'

const iconColors: ColorMap = {
    authored: 'color',
    light: [
        {
            color: {
                shades: 'ascending',
                against: 'surface',
                fallback: 'neutral',
            },
        },
    ],
    dark: [
        {
            color: {
                shades: 'descending',
                against: 'surface',
                fallback: 'neutral',
            },
        },
    ],
}

export interface InputWrapperProps extends Partial<AffixProps> {
    /** The control, such as an `<input>` with `inputClassName()`. */
    children: ReactNode
    /** A field's own hook class beside `fi-input-wrp`, such as `fi-fo-text-input`. */
    className?: string
    /** Buttons at the start of the prefix, such as a field's own actions. */
    prefixActions?: ReactNode
    /** Buttons at the end of the suffix, such as copying the value. */
    suffixActions?: ReactNode
    /**
     * Renders the wrapper element, such as a UI SDK input group, with the
     * given class name and children. A `<div>` by default.
     */
    render?: (props: { className: string; children: ReactNode }) => ReactElement
}

/**
 * The class names of an input inside an `InputWrapper`, which lose their
 * padding beside an inline affix.
 */
export function inputClassName(
    {
        prefix,
        suffix,
        prefixIcon,
        suffixIcon,
        inlinePrefix,
        inlineSuffix,
    }: Partial<AffixProps>,
    hasPrefixActions = false,
    hasSuffixActions = false,
) {
    const classes = ['fi-input']

    if (inlinePrefix && (prefix || hasIcon(prefixIcon) || hasPrefixActions)) {
        classes.push('fi-input-has-inline-prefix')
    }

    if (inlineSuffix && (suffix || hasIcon(suffixIcon) || hasSuffixActions)) {
        classes.push('fi-input-has-inline-suffix')
    }

    return classes.join(' ')
}

function AffixIcon({ name, color }: { name: string; color: string }) {
    // Gray icons keep the input's own muted color.
    const reference = useComponentColor(
        color === 'gray' ? null : color,
        iconColors,
    )

    return (
        <span ref={reference} className="fi-input-wrp-icon">
            <Icon name={name} size="sm" />
        </span>
    )
}

/** Holds an affix's buttons, which draw in their color alone to sit inside the frame. */
function AffixActions({ children }: { children: ReactNode }) {
    const scope = useContext(ButtonScopeContext)

    return (
        <div className="fi-input-wrp-actions">
            <ButtonScopeContext.Provider value={{ ...scope, attached: true }}>
                {children}
            </ButtonScopeContext.Provider>
        </div>
    )
}

/** Focuses the input when the user clicks an affix, but not one of its buttons. */
function focusInput(event: MouseEvent<HTMLElement>) {
    if ((event.target as Element).closest('.fi-input-wrp-actions')) {
        return
    }

    event.currentTarget.parentElement
        ?.querySelector<HTMLElement>(
            '.fi-input-wrp-content-ctn :is(input, .fi-select-input-btn, .fi-fo-date-time-picker-trigger)',
        )
        ?.focus()
}

/** The frame around a field's input, with its prefix and suffix. */
export function InputWrapper({
    children,
    className,
    prefix,
    suffix,
    prefixIcon,
    suffixIcon,
    prefixIconColor,
    suffixIconColor,
    inlinePrefix = false,
    inlineSuffix = false,
    prefixActions,
    suffixActions,
    render = (props) => <div {...props} />,
}: InputWrapperProps) {
    const hasPrefixIcon = hasIcon(prefixIcon)
    const hasSuffixIcon = hasIcon(suffixIcon)
    const hasPrefix = !!prefixActions || hasPrefixIcon || !!prefix
    const hasSuffix = !!suffixActions || hasSuffixIcon || !!suffix

    return render({
        className: className ? `fi-input-wrp ${className}` : 'fi-input-wrp',
        children: (
            <>
                {hasPrefix && (
                    <div
                        className={[
                            'fi-input-wrp-prefix fi-input-wrp-prefix-has-content',
                            inlinePrefix && 'fi-inline',
                            prefix && 'fi-input-wrp-prefix-has-label',
                        ]
                            .filter(Boolean)
                            .join(' ')}
                        onClick={focusInput}
                    >
                        {prefixActions && (
                            <AffixActions>{prefixActions}</AffixActions>
                        )}
                        {hasPrefixIcon && (
                            <AffixIcon
                                name={prefixIcon!}
                                color={prefixIconColor ?? 'gray'}
                            />
                        )}
                        {prefix && (
                            <span className="fi-input-wrp-label">{prefix}</span>
                        )}
                    </div>
                )}
                <div className="fi-input-wrp-content-ctn">{children}</div>
                {hasSuffix && (
                    <div
                        className={[
                            'fi-input-wrp-suffix',
                            inlineSuffix && 'fi-inline',
                            suffix && 'fi-input-wrp-suffix-has-label',
                        ]
                            .filter(Boolean)
                            .join(' ')}
                        onClick={focusInput}
                    >
                        {suffix && (
                            <span className="fi-input-wrp-label">{suffix}</span>
                        )}
                        {hasSuffixIcon && (
                            <AffixIcon
                                name={suffixIcon!}
                                color={suffixIconColor ?? 'gray'}
                            />
                        )}
                        {suffixActions && (
                            <AffixActions>{suffixActions}</AffixActions>
                        )}
                    </div>
                )}
            </>
        ),
    })
}
