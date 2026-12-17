import type { ReactNode } from 'react'

import type { FieldsetProps } from '../core/contract'
import { withAttributes } from './input-attributes'

export function Fieldset({
    label,
    contained = true,
    extraAttributes,
    children,
}: FieldsetProps & { children?: ReactNode }) {
    return (
        <fieldset
            {...withAttributes(extraAttributes, {
                className: [
                    'fi-sc-fieldset fi-fieldset',
                    !contained && 'fi-fieldset-not-contained',
                ]
                    .filter(Boolean)
                    .join(' '),
            })}
        >
            {label && <legend>{label}</legend>}
            {children}
        </fieldset>
    )
}
