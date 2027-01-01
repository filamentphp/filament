import DOMPurify from 'dompurify'
import { lazy, type ReactNode, Suspense } from 'react'

import type { ColorPickerFieldProps } from '../core/contract'
import { useField } from './component-methods'
import { FieldWrapper, fieldWrapperSettings } from './field-wrapper'
import { withInputAttributes } from './input-attributes'
import { InputWrapper, inputClassName } from './input-wrapper'
import { LoadingIndicator } from './loading-indicator'
import { useInputClipboard } from './text-input'
import { useTranslations } from './translations'

const CustomColorPicker = lazy(async () => ({
    default: (await import('./custom-color-picker')).CustomColorPicker,
}))

type Props = ColorPickerFieldProps & {
    componentKey: string
    slots?: Record<string, ReactNode>
}

/** A text input with a panel for picking a color, bound to the form value `name`. */
export function ColorPickerField(props: Props) {
    const field = useField(props)
    const t = useTranslations()
    const { slots, disabled, required, name, label } = props
    const { inputRef, copyButton } = useInputClipboard({
        label,
        disabled,
        copyable: props.copyable,
        copyMessage: props.copyMessage,
    })
    const suffixActions = (slots?.suffixActions || copyButton) && (
        <>
            {slots?.suffixActions}
            {copyButton}
        </>
    )
    const className = inputClassName(
        props,
        !!slots?.prefixActions,
        !!suffixActions,
    )
    const value = typeof field.value === 'string' ? field.value : ''

    return (
        <FieldWrapper
            {...fieldWrapperSettings(props, slots)}
            {...{ name, label, required, disabled, field }}
            helperText={props.helperText}
        >
            <InputWrapper
                {...props}
                prefixActions={slots?.prefixActions}
                suffixActions={suffixActions}
                className="fi-fo-color-picker"
                render={(wrapper) => (
                    <div
                        {...withInputAttributes(props.extraAttributes, wrapper)}
                    />
                )}
            >
                <Suspense
                    fallback={
                        <div
                            className={`${className} fi-fo-color-picker-loading`}
                            role="status"
                            aria-label={t('filament::loading.label')}
                            aria-busy="true"
                        >
                            {props.loadingPlaceholder ? (
                                <span
                                    inert
                                    aria-hidden="true"
                                    dangerouslySetInnerHTML={{
                                        __html: DOMPurify.sanitize(
                                            props.loadingPlaceholder,
                                        ),
                                    }}
                                />
                            ) : (
                                <bdi data-placeholder={!value || undefined}>
                                    {value || props.placeholder}
                                </bdi>
                            )}
                            <LoadingIndicator />
                        </div>
                    }
                >
                    <CustomColorPicker
                        props={props}
                        field={field}
                        className={className}
                        inputRef={inputRef}
                    />
                </Suspense>
            </InputWrapper>
        </FieldWrapper>
    )
}
