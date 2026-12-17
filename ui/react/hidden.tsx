import type { FieldProps } from '../core/contract'
import { useField } from './component-methods'
import { withInputAttributes } from './input-attributes'

export function HiddenField(props: FieldProps) {
    const attributes = withInputAttributes(
        props.extraAttributes,
        withInputAttributes(props.extraInputAttributes, {}),
    )
    const field = useField({ ...props, extraInputAttributes: attributes })
    const value = field.value ?? ''

    return (
        <input
            {...attributes}
            id={field.id}
            type="hidden"
            name={props.name}
            disabled={props.disabled}
            value={typeof value === 'string' ? value : JSON.stringify(value)}
            onInput={(event) => field.setValue(event.currentTarget.value)}
            onBlur={field.blurred}
        />
    )
}
