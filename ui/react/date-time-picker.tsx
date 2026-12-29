import { FieldControl } from '@ui-sdk/react/field'
import DOMPurify from 'dompurify'
import { lazy, type ReactNode, Suspense } from 'react'

import type {
    DateRangePickerFieldProps,
    DateTimePickerFieldProps,
} from '../core/contract'
import { useField } from './component-methods'
import { FieldWrapper, fieldWrapperSettings } from './field-wrapper'
import { withInputAttributes } from './input-attributes'
import { InputWrapper, inputClassName } from './input-wrapper'
import { LoadingIndicator } from './loading-indicator'
import { useTranslations } from './translations'

const CustomPicker = lazy(async () => ({
    default: (await import('./custom-date-time-picker')).CustomPicker,
}))

type Props = (DateTimePickerFieldProps | DateRangePickerFieldProps) & {
    componentKey: string
    slots?: Record<string, ReactNode>
}

export function DateTimePickerField(props: Props) {
    const field = useField(props)
    const t = useTranslations()
    const {
        slots,
        extraInputAttributes,
        disabled,
        readOnly,
        required,
        name,
        label,
    } = props
    const className = inputClassName(
        props,
        !!slots?.prefixActions,
        !!slots?.suffixActions,
    )
    const type = !props.date ? 'time' : props.time ? 'datetime-local' : 'date'
    const list =
        props.native && props.datalist.length && !disabled && !readOnly
            ? `${field.id}-list`
            : undefined
    const value = typeof field.value === 'string' ? field.value : ''
    const local =
        type === 'datetime-local' ? value.replace(/[+-]\d\d:\d\d$/, '') : value
    const wraps =
        type === 'time' &&
        props.minDate &&
        props.maxDate &&
        props.minDate > props.maxDate

    return (
        <FieldWrapper
            {...fieldWrapperSettings(props, slots)}
            {...{ name, label, required, disabled, field }}
            helperText={props.helperText}
            announceRequired={!props.native}
        >
            <InputWrapper
                {...props}
                prefixActions={slots?.prefixActions}
                suffixActions={slots?.suffixActions}
                className="fi-fo-date-time-picker"
                render={(wrapper) => (
                    <div
                        {...withInputAttributes(props.extraAttributes, wrapper)}
                    />
                )}
            >
                {props.native ? (
                    <>
                        <FieldControl
                            render={<input />}
                            {...withInputAttributes(extraInputAttributes, {
                                id: field.id,
                                name,
                                type,
                                disabled,
                                readOnly,
                                required,
                                className,
                                list,
                                placeholder: props.placeholder ?? undefined,
                                min: wraps
                                    ? undefined
                                    : (props.minDate ?? undefined),
                                max: wraps
                                    ? undefined
                                    : (props.maxDate ?? undefined),
                                step: props.step ?? undefined,
                                value: local,
                            })}
                            onChange={(event) =>
                                field.setValue(
                                    event.currentTarget.value || null,
                                )
                            }
                            onBlur={field.blurred}
                        />
                        {list && (
                            <datalist id={list}>
                                {[...new Set(props.datalist)].map((option) => (
                                    <option key={option} value={option} />
                                ))}
                            </datalist>
                        )}
                    </>
                ) : (
                    <Suspense
                        fallback={
                            <div
                                className={`${className} fi-fo-date-time-picker-trigger`}
                                role="status"
                                aria-label={t('filament::loading.label')}
                                aria-busy="true"
                            >
                                {props.loadingPlaceholder ? (
                                    <span
                                        inert
                                        dangerouslySetInnerHTML={{
                                            __html: DOMPurify.sanitize(
                                                props.loadingPlaceholder,
                                            ),
                                        }}
                                    />
                                ) : (
                                    (props.displayText ?? props.placeholder)
                                )}
                                <LoadingIndicator />
                            </div>
                        }
                    >
                        <CustomPicker
                            props={props}
                            field={field}
                            className={className}
                        />
                    </Suspense>
                )}
                {/* Direct forms read named controls. A native input cannot carry a repeated hour's offset. */}
                {(!props.native || local !== value) && (
                    <input
                        type="hidden"
                        name={name}
                        value={value}
                        disabled={disabled}
                    />
                )}
            </InputWrapper>
        </FieldWrapper>
    )
}
