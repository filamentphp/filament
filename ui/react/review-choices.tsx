import type { ReactNode } from 'react'

import type {
    BuiltInSchemaComponent,
    FormValue,
    RadioFieldProps,
} from '../core/contract'
import { FormContext, LocalFieldContext } from './form'
import type { Translate } from './translations'

export function reviewValue(value: FormValue | undefined, t: Translate) {
    const notSet = t('filament-forms::review.values.not_set')
    const noValue = t('filament-forms::review.values.no_value')
    const emptyText = t('filament-forms::review.values.empty_text')
    if (value === undefined) return notSet
    if (value === null) return noValue
    if (value === '') return emptyText
    if (
        typeof value === 'string' &&
        (value.trim() !== value ||
            [notSet, noValue, emptyText].includes(value) ||
            /^".*"$/s.test(value))
    )
        return JSON.stringify(value)
    if (typeof value !== 'object') return String(value)
}

export function recoveryValue(value: FormValue, t: Translate) {
    return reviewValue(value, t) ?? JSON.stringify(value)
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
