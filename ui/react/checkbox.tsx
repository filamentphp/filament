import { Checkbox, CheckboxIndicator } from '@ui-sdk/react/checkbox'
import type { ReactNode } from 'react'

import type { FieldProps } from '../core/contract'
import { useField } from './component-methods'
import { FieldWrapper } from './field-wrapper'
import { withInputAttributes } from './input-attributes'

export function CheckboxField(
    props: FieldProps & { slots?: Record<string, ReactNode> },
) {
    const field = useField(props)

    return (
        <FieldWrapper {...props} field={field} className="fi-fo-checkbox">
            <Checkbox
                {...withInputAttributes(
                    props.extraInputAttributes,
                    withInputAttributes(props.extraAttributes, {
                        id: field.id,
                        className: 'fi-checkbox-input',
                    }),
                )}
                required={props.required}
                checked={field.value === true}
                onCheckedChange={(checked) => field.commit(checked === true)}
                onBlur={field.blurred}
            >
                <CheckboxIndicator aria-hidden="true">✓</CheckboxIndicator>
            </Checkbox>
        </FieldWrapper>
    )
}
