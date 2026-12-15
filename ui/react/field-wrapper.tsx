import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@ui-sdk/react/field'
import { type HTMLAttributes, type ReactNode, type Ref, useId } from 'react'

import type { FieldProps } from '../core/contract'

/** The props `FieldWrapper` reads, which a field passes on from its own. */
export interface FieldWrapperProps extends Partial<Omit<FieldProps, 'label'>> {
    label: string
    /** The IDs and error from `useField()`. */
    field: {
        id?: string
        descriptionId?: string
        errorId?: string
        error?: string
    }
    /**
     * Labels a group of controls, such as radios, instead of one control: the
     * wrapper is a `fieldset` that its label names, and announces the
     * required mark, since a group has no required state of its own.
     */
    group?: boolean
    /** Announces the required mark, for a control that can't expose its own required state. */
    announceRequired?: boolean
    /** Content after the label's text, inside the label. */
    labelSuffix?: ReactNode
    className?: string
    /** Props for the wrapper's own element. */
    rootProps?: HTMLAttributes<HTMLElement> & {
        ref?: Ref<HTMLElement>
    } & Record<`data-${string}`, string | undefined>
    children: ReactNode
}

/**
 * The label, helper text and error around a field's control. A UI SDK
 * control inside it connects to them itself. A group or another control
 * needs `aria-invalid` and `aria-describedby` from `useField()`'s IDs.
 */
export function FieldWrapper({
    name,
    label,
    helperText,
    required,
    disabled,
    field,
    group = false,
    announceRequired = group,
    labelSuffix,
    className,
    rootProps,
    children,
}: FieldWrapperProps) {
    const fallbackId = useId()
    const labelId = `${field.id ?? fallbackId}-label`
    const classes = ['fi-fo-field', className].filter(Boolean).join(' ')
    const labelContent = (
        <>
            <span className="fi-fo-field-label-content">
                {label}
                {required && !disabled && (
                    <>
                        <sup className="fi-fo-field-label-required-mark" />
                        {announceRequired && (
                            <span className="fi-sr-only"> (required)</span>
                        )}
                    </>
                )}
            </span>
            {labelSuffix}
        </>
    )

    if (group) {
        return (
            <fieldset
                {...rootProps}
                ref={rootProps?.ref as Ref<HTMLFieldSetElement> | undefined}
                className={classes}
                disabled={disabled}
                aria-labelledby={labelId}
            >
                <div className="fi-fo-field-label-col">
                    <div className="fi-fo-field-label-ctn">
                        <div id={labelId} className="fi-fo-field-label">
                            {labelContent}
                        </div>
                    </div>
                </div>
                <div className="fi-fo-field-content-col">
                    {children}
                    {helperText && (
                        <p
                            id={field.descriptionId}
                            className="fi-fo-field-wrp-helper-text"
                        >
                            {helperText}
                        </p>
                    )}
                    {field.error && (
                        <p
                            id={field.errorId}
                            className="fi-fo-field-wrp-error-message"
                        >
                            {field.error}
                        </p>
                    )}
                </div>
            </fieldset>
        )
    }

    return (
        <Field
            {...rootProps}
            ref={rootProps?.ref as Ref<HTMLDivElement> | undefined}
            name={name}
            disabled={disabled}
            invalid={field.error ? true : undefined}
            className={classes}
        >
            <div className="fi-fo-field-label-col">
                <div className="fi-fo-field-label-ctn">
                    <FieldLabel className="fi-fo-field-label">
                        {labelContent}
                    </FieldLabel>
                </div>
            </div>
            <div className="fi-fo-field-content-col">
                {children}
                {helperText && (
                    <FieldDescription
                        id={field.descriptionId}
                        className="fi-fo-field-wrp-helper-text"
                    >
                        {helperText}
                    </FieldDescription>
                )}
                {field.error && (
                    <FieldError
                        id={field.errorId}
                        match
                        className="fi-fo-field-wrp-error-message"
                    >
                        {field.error}
                    </FieldError>
                )}
            </div>
        </Field>
    )
}
