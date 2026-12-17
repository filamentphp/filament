import type { ReactNode } from 'react'

import type { FieldsetProps } from '../core/contract'
import { withAttributes } from './input-attributes'
import { useInlineContent } from './rich-content'

export function Fieldset({
    label,
    contained = true,
    hiddenLabel,
    markedAsRequired,
    extraAttributes,
    children,
}: FieldsetProps & { children?: ReactNode }) {
    const { label: legend } = useInlineContent(label, !hiddenLabel)

    return (
        <fieldset
            {...withAttributes(extraAttributes, {
                className: [
                    'fi-sc-fieldset fi-fieldset',
                    hiddenLabel && 'fi-fieldset-label-hidden',
                    !contained && 'fi-fieldset-not-contained',
                ]
                    .filter(Boolean)
                    .join(' '),
            })}
        >
            {label && (
                <legend>
                    {legend}
                    {markedAsRequired && (
                        <>
                            <sup
                                aria-hidden="true"
                                className="fi-fieldset-label-required-mark"
                            >
                                *
                            </sup>
                            <span className="fi-sr-only"> (required)</span>
                        </>
                    )}
                </legend>
            )}
            {children}
        </fieldset>
    )
}
