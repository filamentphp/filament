import { Checkbox } from '@ui-sdk/react/checkbox'

import type { CheckboxColumnProps } from '../core/contract'
import { CheckboxMark } from './checkbox'
import { EditableColumn } from './editable-column'

export function CheckboxColumn(props: CheckboxColumnProps) {
    return (
        <EditableColumn
            {...props}
            className="fi-ta-checkbox"
            inputClass="fi-checkbox-input"
        >
            {(attributes, value, save) => (
                <Checkbox
                    {...attributes}
                    checked={value}
                    onCheckedChange={(checked) => save(checked === true)}
                >
                    <CheckboxMark />
                </Checkbox>
            )}
        </EditableColumn>
    )
}
