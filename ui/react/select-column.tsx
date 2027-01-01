import { useContext } from 'react'

import type { ExtraAttributes, SelectColumnProps } from '../core/contract'
import {
    CellContext,
    type ControlProps,
    EditableColumn,
} from './editable-column'
import {
    SelectControl,
    type SelectEntry,
    type SelectOptionPage,
    toSingle,
} from './select'

export function SelectColumn({
    state,
    disabled,
    tooltip,
    extraAttributes,
    extraInputAttributes,
    placeholder,
    searchesServer,
    searchesPages,
    options,
    ...props
}: SelectColumnProps) {
    const cell = useContext(CellContext)

    return (
        <EditableColumn
            state={state}
            disabled={disabled}
            tooltip={tooltip}
            extraAttributes={extraAttributes}
            className="fi-ta-select"
            inputClass="fi-select-input"
        >
            {(control, value, save) => (
                // The select doesn't take a ref, so the feedback tooltip anchors to this wrapper.
                <div>
                    <SelectControl
                        {...props}
                        name={cell?.name ?? ''}
                        label={control['aria-label']}
                        wrapper={{ hiddenLabel: true }}
                        extraInputAttributes={inputAttributes(
                            extraInputAttributes,
                            control,
                        )}
                        placeholder={placeholder || undefined}
                        disabled={control.disabled}
                        options={options}
                        search={
                            searchesServer && !searchesPages && cell
                                ? (search, signal) =>
                                      cell.searchOptions<SelectEntry[]>(
                                          cell.name,
                                          { search },
                                          signal,
                                      )
                                : undefined
                        }
                        optionsPage={
                            searchesPages && cell
                                ? (search, page, signal) =>
                                      cell.searchOptions<SelectOptionPage>(
                                          cell.name,
                                          { search, page },
                                          signal,
                                      )
                                : undefined
                        }
                        value={value}
                        onValueChange={(next) => {
                            if (!control.readOnly) save(toSingle(next) ?? null)
                        }}
                    />
                </div>
            )}
        </EditableColumn>
    )
}

// The cell saves on its own, so the select never joins an enclosing form.
function inputAttributes(
    extra: ExtraAttributes | undefined,
    control: ControlProps,
): ExtraAttributes {
    const attributes: ExtraAttributes = {
        ...extra,
        form: '',
        class: [extra?.class, control.className].filter(Boolean).join(' '),
    }

    for (const name of [
        'aria-busy',
        'aria-disabled',
        'aria-invalid',
        'aria-describedby',
    ] as const) {
        const value = control[name]
        if (value === true || typeof value === 'string')
            attributes[name] = value
    }

    return attributes
}
