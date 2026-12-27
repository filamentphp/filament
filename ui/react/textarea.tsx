import { Textarea } from '@ui-sdk/react/textarea'
import {
    type CSSProperties,
    type ReactNode,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

import type { TextareaFieldProps } from '../core/contract'
import { useField } from './component-methods'
import { FieldWrapper } from './field-wrapper'
import { withInputAttributes } from './input-attributes'
import { InputWrapper } from './input-wrapper'
import { limitTextLength, textLengthError } from './text-length'
import { useTranslations } from './translations'

const positiveInteger = (value: number | null) =>
    value !== null && Number.isInteger(value) && value > 0 ? value : undefined

export function TextareaField(
    props: TextareaFieldProps & { slots?: Record<string, ReactNode> },
) {
    const t = useTranslations()
    const field = useField(props)
    const input = useRef<HTMLTextAreaElement>(null)
    const [composition, setComposition] = useState<string | null>(null)
    const value = typeof field.value === 'string' ? field.value : ''
    const shownValue = composition ?? value
    const rows = positiveInteger(props.rows)
    const minLength = props.hasStateCleanup
        ? undefined
        : positiveInteger(props.minLength)
    const maxLength = props.hasStateCleanup
        ? undefined
        : positiveInteger(props.maxLength)

    useLayoutEffect(() => {
        input.current?.setCustomValidity(
            textLengthError(t, shownValue, minLength, maxLength),
        )
    }, [t, shownValue, minLength, maxLength])

    const commit = (text: string) => {
        const next = limitTextLength(input.current, value, text, maxLength)
        if (next !== value) field.setValue(next)
    }

    return (
        <FieldWrapper
            {...props}
            className="fi-fo-textarea-wrp"
            field={field}
            announceRequired={props.readOnly || undefined}
        >
            <InputWrapper
                className={[
                    'fi-fo-textarea',
                    props.autosize && 'fi-autosizable',
                ]
                    .filter(Boolean)
                    .join(' ')}
                render={(wrapper) => (
                    <div
                        {...withInputAttributes(props.extraAttributes, wrapper)}
                    />
                )}
            >
                <Textarea
                    ref={input}
                    id={field.id}
                    className="fi-input"
                    value={shownValue}
                    onValueChange={
                        composition === null ? commit : setComposition
                    }
                    onCompositionStart={() => setComposition(value)}
                    onCompositionEnd={(event) => {
                        setComposition(null)
                        commit(event.currentTarget.value)
                    }}
                    onBlur={field.blurred}
                    rows={rows}
                    cols={positiveInteger(props.cols)}
                    autoResize={props.autosize}
                    style={
                        props.autosize && rows
                            ? ({ '--fi-textarea-rows': rows } as CSSProperties)
                            : undefined
                    }
                    placeholder={props.placeholder || undefined}
                    autoComplete={props.autocomplete ?? undefined}
                    readOnly={props.readOnly}
                    required={
                        props.required && !props.readOnly && !props.disabled
                    }
                    {...(props.grammarlyDisabled && {
                        'data-gramm': 'false',
                        'data-gramm_editor': 'false',
                        'data-enable-grammarly': 'false',
                    })}
                    render={(attributes) => (
                        <textarea
                            {...withInputAttributes(
                                props.extraInputAttributes,
                                attributes,
                            )}
                        />
                    )}
                />
            </InputWrapper>
        </FieldWrapper>
    )
}
