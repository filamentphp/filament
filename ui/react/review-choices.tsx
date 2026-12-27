import type { ReactNode } from 'react'

import type {
    BuiltInSchemaComponent,
    FormValue,
    RadioFieldProps,
} from '../core/contract'
import { FormContext, LocalFieldContext } from './form'

export function reviewValue(value?: FormValue) {
    if (value === undefined) return 'Not set'
    if (value === null) return 'No value'
    if (value === '') return 'Empty text'
    if (
        typeof value === 'string' &&
        (value.trim() !== value ||
            /^(Not set|No value|Empty text|".*")$/s.test(value))
    )
        return JSON.stringify(value)
    if (typeof value !== 'object') return String(value)
}

export function reviewChoice(
    props: Pick<
        RadioFieldProps,
        'name' | 'label' | 'hint' | 'disabled' | 'options' | 'descriptions'
    >,
): BuiltInSchemaComponent {
    return {
        type: 'radio',
        key: props.name,
        props: {
            ...props,
            helperText: null,
            live: null,
            required: false,
            cards: true,
            inline: false,
            // Inline review choices must not submit with the surrounding form.
            extraAttributes: { form: '' },
        },
    }
}

export function ReviewChoices({
    choices,
    disabled,
    choose,
    children,
}: {
    choices: Record<string, FormValue>
    disabled: boolean
    choose: (path: string, choice: FormValue) => void
    children: ReactNode
}) {
    return (
        <FormContext.Provider value={null}>
            <LocalFieldContext.Provider
                value={{
                    componentKey: 'review',
                    submitting: disabled,
                    values: choices,
                    shownValues: choices,
                    errors: {},
                    setValue: (path, choice) => {
                        choose(path, choice)
                        return undefined
                    },
                }}
            >
                {children}
            </LocalFieldContext.Provider>
        </FormContext.Provider>
    )
}
