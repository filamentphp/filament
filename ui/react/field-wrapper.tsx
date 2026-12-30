import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@ui-sdk/react/field'
import DOMPurify from 'dompurify'
import {
    type HTMLAttributes,
    type ReactNode,
    type Ref,
    useEffect,
    useId,
} from 'react'

import { semanticColors } from '../core/colors'
import type { FieldProps } from '../core/contract'
import { validationMessages } from '../core/object'
import { useComponentColor } from './colors'
import { Icon } from './icon'
import { withInputAttributes } from './input-attributes'
import { useFieldPresence } from './presence'
import { TableCellErrors } from './repeatable-table'
import { textColors } from './text'
import { withTooltip } from './tooltip'
import { useTranslations } from './translations'

/** The field settings a standalone control, such as `TextInput`, passes on to its wrapper. */
export type FieldWrapperSettings = Partial<
    Pick<
        FieldProps,
        | 'markedAsRequired'
        | 'hiddenLabel'
        | 'inlineLabel'
        | 'autofocus'
        | 'hint'
        | 'hintIcon'
        | 'hintIconTooltip'
        | 'hintColor'
        | 'extraFieldWrapperAttributes'
        | 'allowHtmlValidationMessages'
    >
> & {
    /** The field's rendered slots, such as `aboveLabel` and `hintActions`, from its renderer. */
    slots?: Record<string, ReactNode>
}

/** Picks the settings a field sends for its wrapper from its props. */
export function fieldWrapperSettings(
    props: Omit<FieldWrapperSettings, 'slots'>,
    slots?: Record<string, ReactNode>,
): FieldWrapperSettings {
    return {
        markedAsRequired: props.markedAsRequired,
        hiddenLabel: props.hiddenLabel,
        inlineLabel: props.inlineLabel,
        autofocus: props.autofocus,
        hint: props.hint,
        hintIcon: props.hintIcon,
        hintIconTooltip: props.hintIconTooltip,
        allowHtmlValidationMessages: props.allowHtmlValidationMessages,
        hintColor: props.hintColor,
        extraFieldWrapperAttributes: props.extraFieldWrapperAttributes,
        slots,
    }
}

/** The props `FieldWrapper` reads, which a field passes on from its own. */
export interface FieldWrapperProps
    extends Partial<Omit<FieldProps, 'label'>>, FieldWrapperSettings {
    label: string
    /** The IDs and error from `useField()`. */
    field: {
        id?: string
        descriptionId?: string
        errorId?: string
        /** One message, or a list from a field that shows every failing rule's. */
        error?: string | string[]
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

/** Focuses a control that mounts after its field wrapper, unless focus has moved elsewhere. */
export function useFieldAutofocus(autofocus?: boolean, id?: string) {
    // A step holds focus while its deferred fields load. Never take it from another control.
    useEffect(() => {
        if (!autofocus || !id) return
        const active = document.activeElement
        const control = document.getElementById(id)
        if (
            !active ||
            active === document.body ||
            (active.matches('[data-fi-schema-panel]') &&
                active.contains(control))
        ) {
            control?.focus()
        }
    }, [])
}

/**
 * The label, hint, helper text, error and content slots around a field's
 * control. A UI SDK control inside it connects to them itself. A group or
 * another control needs `aria-invalid` and `aria-describedby` from
 * `useField()`'s IDs.
 */
export function FieldWrapper({
    name,
    label,
    helperText,
    required,
    markedAsRequired,
    disabled,
    hiddenLabel,
    inlineLabel,
    autofocus,
    hint,
    hintIcon,
    hintIconTooltip,
    hintColor,
    extraFieldWrapperAttributes,
    allowHtmlValidationMessages,
    field,
    slots = {},
    group = false,
    announceRequired,
    labelSuffix,
    className,
    rootProps,
    children,
}: FieldWrapperProps) {
    const t = useTranslations()
    const fallbackId = useId()
    const labelId = `${fallbackId}-label`

    useFieldAutofocus(autofocus, field.id)

    const errors = validationMessages(field.error)
    const presence = useFieldPresence(name)
    const root = withInputAttributes(extraFieldWrapperAttributes, {
        ...rootProps,
        ...presence.attributes,
        'data-fi-autofocus': autofocus ? field.id : undefined,
        'data-fi-error-for': errors.length ? name : undefined,
        className: [
            'fi-fo-field',
            inlineLabel && 'fi-fo-field-has-inline-label',
            className,
            rootProps?.className,
        ]
            .filter(Boolean)
            .join(' '),
    })
    const labelClass = hiddenLabel
        ? 'fi-fo-field-label fi-sr-only'
        : 'fi-fo-field-label'
    const labelContent = (
        <>
            <span className="fi-fo-field-label-content">
                {label}
                {(markedAsRequired ?? required) && !disabled && (
                    <>
                        <sup className="fi-fo-field-label-required-mark" />
                        {/* A control announces its own required state, but not a mark the field only shows. */}
                        {(announceRequired ??
                            (group ||
                                (markedAsRequired === true && !required))) && (
                            <span className="fi-sr-only">
                                {' '}
                                {t('filament::components/required-mark.label')}
                            </span>
                        )}
                    </>
                )}
            </span>
            {labelSuffix}
        </>
    )
    const hasHint = !!(hint || hintIcon || slots.hintActions)
    // The server only allows HTML in messages it wrote, and the browser still sanitizes them.
    const errorMessage = (message: string) =>
        allowHtmlValidationMessages ? (
            <span
                dangerouslySetInnerHTML={{
                    __html: DOMPurify.sanitize(message),
                }}
            />
        ) : (
            message
        )
    const errorItems = errors.map((message, index) => (
        <li key={index} className="fi-fo-field-wrp-error-message">
            {errorMessage(message)}
        </li>
    ))
    const labelColumn = (labelElement: ReactNode) =>
        (!hiddenLabel ||
            presence.indicator ||
            inlineLabel ||
            hasHint ||
            slots.aboveLabel ||
            slots.belowLabel ||
            slots.beforeLabel ||
            slots.afterLabel) && (
            <div className="fi-fo-field-label-col">
                {slots.aboveLabel}
                <div className="fi-fo-field-label-ctn">
                    {slots.beforeLabel}
                    {labelElement}
                    {presence.indicator}
                    {slots.afterLabel}
                    {hasHint && (
                        <Hint
                            hint={hint}
                            icon={hintIcon}
                            tooltip={hintIconTooltip}
                            color={hintColor}
                            actions={slots.hintActions}
                        />
                    )}
                </div>
                {slots.belowLabel}
            </div>
        )
    const content = (
        <div className="fi-fo-field-content-col">
            {slots.aboveContent && (
                <div className="fi-fo-field-content-slot">
                    {slots.aboveContent}
                </div>
            )}
            {slots.beforeContent || slots.afterContent ? (
                <div className="fi-fo-field-content-ctn">
                    {slots.beforeContent && (
                        <div className="fi-fo-field-content-slot">
                            {slots.beforeContent}
                        </div>
                    )}
                    <div className="fi-fo-field-content">{children}</div>
                    {slots.afterContent}
                </div>
            ) : (
                children
            )}
            {slots.belowContent}
            {helperText &&
                (group ? (
                    <p
                        id={field.descriptionId}
                        className="fi-fo-field-wrp-helper-text"
                    >
                        {helperText}
                    </p>
                ) : (
                    <FieldDescription
                        id={field.descriptionId}
                        className="fi-fo-field-wrp-helper-text"
                    >
                        {helperText}
                    </FieldDescription>
                ))}
            {errors.length > 0 && (
                <TableCellErrors>
                    {slots.aboveErrorMessage}
                    {errors.length > 1 &&
                        (group ? (
                            <ul
                                id={field.errorId}
                                className="fi-fo-field-wrp-error-list"
                            >
                                {errorItems}
                            </ul>
                        ) : (
                            <FieldError
                                id={field.errorId}
                                match
                                className="fi-fo-field-wrp-error-list"
                                render={<ul />}
                            >
                                {errorItems}
                            </FieldError>
                        ))}
                    {errors.length === 1 &&
                        (group ? (
                            <p
                                id={field.errorId}
                                className="fi-fo-field-wrp-error-message"
                            >
                                {errorMessage(errors[0])}
                            </p>
                        ) : (
                            <FieldError
                                id={field.errorId}
                                match
                                className="fi-fo-field-wrp-error-message"
                            >
                                {errorMessage(errors[0])}
                            </FieldError>
                        ))}
                    {slots.belowErrorMessage}
                </TableCellErrors>
            )}
        </div>
    )

    if (group) {
        return (
            <fieldset
                {...root}
                ref={rootProps?.ref as Ref<HTMLFieldSetElement> | undefined}
                disabled={disabled}
                aria-labelledby={labelId}
            >
                {labelColumn(
                    <div id={labelId} className={labelClass}>
                        {labelContent}
                    </div>,
                ) || (
                    <div id={labelId} className={labelClass}>
                        {labelContent}
                    </div>
                )}
                {content}
            </fieldset>
        )
    }

    return (
        <Field
            {...root}
            ref={rootProps?.ref as Ref<HTMLDivElement> | undefined}
            name={name}
            disabled={disabled}
            invalid={errors.length > 0 ? true : undefined}
        >
            {labelColumn(
                <FieldLabel className={labelClass}>{labelContent}</FieldLabel>,
            ) || <FieldLabel className={labelClass}>{labelContent}</FieldLabel>}
            {content}
        </Field>
    )
}

/** A field's or entry's hint, hint icon and hint actions, beside its label. */
export function Hint({
    hint,
    icon,
    tooltip,
    color,
    actions,
    classPrefix = 'fi-fo-field-wrp',
}: {
    hint?: string | null
    icon?: string | null
    tooltip?: string | null
    color?: string
    actions?: ReactNode
    /** The hook class prefix, such as `fi-in-entry-wrp` for an entry's `fi-in-entry-wrp-hint`. */
    classPrefix?: string
}) {
    // A browser expression can restore the default after the initial render.
    color ??= 'gray'
    const semantic = semanticColors.includes(color)
    const reference = useComponentColor(color, textColors, {
        themeDefault: semantic,
    })
    const graphic = icon && <Icon name={icon} size="sm" />

    return (
        <div className={`${classPrefix}-hint`}>
            {(hint || graphic) && (
                <span
                    ref={reference}
                    className={`fi-sc-text ${classPrefix}-hint-content fi-color-${semantic ? color : 'gray'}`}
                >
                    {hint && <span>{hint}</span>}
                    {graphic &&
                        (tooltip?.trim() ? (
                            withTooltip(
                                <span
                                    className={`${classPrefix}-hint-icon`}
                                    tabIndex={0}
                                >
                                    {graphic}
                                </span>,
                                tooltip,
                                { type: 'description' },
                            )
                        ) : (
                            <span className={`${classPrefix}-hint-icon`}>
                                {graphic}
                            </span>
                        ))}
                </span>
            )}
            {actions}
        </div>
    )
}
