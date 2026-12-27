import type { ReactNode } from 'react'

import type {
    FormValue,
    KeyValueFieldProps,
    KeyValueInputFieldProps,
    SchemaComponent,
    TableColumn,
} from '../core/contract'
import { useField } from './component-methods'
import { fieldWrapperSettings } from './field-wrapper'
import { RepeaterField } from './repeater'
import { numberText, TextInput } from './text-input'

const column = (label: string): TableColumn => ({
    label,
    hiddenHeaderLabel: false,
    wrapHeader: true,
    alignment: 'start',
    verticalAlignment: 'start',
    width: '50%',
})

/** Edits named values as a table of rows, with a repeater's row controls, focus and dragging. */
export function KeyValueField({
    keyLabel,
    valueLabel,
    ...props
}: KeyValueFieldProps & {
    componentKey: string
    schema: SchemaComponent[]
    slots?: Record<string, ReactNode>
}) {
    return (
        <RepeaterField
            {...props}
            className="fi-fo-key-value"
            table={[column(keyLabel), column(valueLabel)]}
            reorderableWithDragAndDrop
            reorderableWithButtons={false}
            cloneable={false}
            keepsItem
            addBetween={false}
            addBetweenActionLabel=""
            addActionAlignment="center"
            minItems={null}
            maxItems={null}
            collapsible={false}
            collapsed={false}
            itemNumbers={false}
            itemHeaders={false}
            truncateItemLabel={false}
            labelBetweenItems={null}
            compact={false}
            simple={false}
        />
    )
}

function valueText(value: FormValue): string {
    if (value === null) return ''
    if (typeof value === 'number') return numberText(value)

    return typeof value === 'object' ? JSON.stringify(value) : String(value)
}

/** The value of a key-value row. It only becomes text once the user edits it. */
export function KeyValueInputField({
    slots,
    placeholder,
    helperText,
    live,
    ...props
}: KeyValueInputFieldProps & { slots?: Record<string, ReactNode> }) {
    const field = useField({ ...props, live })

    return (
        <TextInput
            {...props}
            id={field.id}
            descriptionId={field.descriptionId}
            errorId={field.errorId}
            placeholder={placeholder ?? undefined}
            helperText={helperText ?? undefined}
            value={valueText(field.value)}
            onValueChange={field.setValue}
            onBlur={field.blurred}
            error={field.error}
            wrapper={fieldWrapperSettings(props, slots)}
        />
    )
}
