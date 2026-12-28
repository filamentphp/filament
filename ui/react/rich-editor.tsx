import {
    type CSSProperties,
    lazy,
    type ReactNode,
    Suspense,
    useRef,
} from 'react'

import type { RichEditorFieldProps } from '../core/contract'
import { useField } from './component-methods'
import { FieldWrapper } from './field-wrapper'
import { withInputAttributes } from './input-attributes'
import { InputWrapper } from './input-wrapper'

const Editor = lazy(async () => ({
    default: (await import('./rich-editor-control')).RichEditorControl,
}))

export function RichEditorField(
    props: RichEditorFieldProps & {
        componentKey: string
        slots: Record<string, ReactNode>
    },
) {
    const field = useField(props)
    const { disabled } = field
    const loadingFocused = useRef(false)
    const loading = (
        <div
            className="fi-async-component-loading"
            role="status"
            aria-busy="true"
            data-fi-loading-control={disabled ? undefined : ''}
            tabIndex={-1}
            onFocus={() => {
                loadingFocused.current = true
            }}
            onBlur={() => {
                loadingFocused.current = false
            }}
        >
            {props.loadingPlaceholder}
        </div>
    )

    return (
        <FieldWrapper
            {...props}
            field={field}
            disabled={disabled}
            group
            rootProps={{
                'data-disabled': disabled ? '' : undefined,
                'data-invalid': field.error ? '' : undefined,
            }}
        >
            <InputWrapper
                className="fi-fo-rich-editor"
                render={(wrapper) => (
                    <div
                        {...withInputAttributes(props.extraAttributes, {
                            ...wrapper,
                            style: {
                                '--min-height': props.minHeight ?? undefined,
                                '--max-height': props.maxHeight ?? undefined,
                            } as CSSProperties,
                        })}
                    />
                )}
            >
                <input
                    type="hidden"
                    name={props.name}
                    value=""
                    disabled={disabled}
                />
                <Suspense fallback={loading}>
                    <Editor
                        {...props}
                        key={JSON.stringify(props.extensions)}
                        disabled={disabled}
                        field={field}
                        loading={loading}
                        loadingFocused={loadingFocused}
                    />
                </Suspense>
            </InputWrapper>
        </FieldWrapper>
    )
}
