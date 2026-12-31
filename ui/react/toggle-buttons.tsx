import { Radio, RadioGroup } from '@ui-sdk/react/radio'
import { mergeProps } from '@ui-sdk/react/primitive'
import { Toggle, ToggleGroup } from '@ui-sdk/react/toggle'
import {
    cloneElement,
    type CSSProperties,
    type FocusEvent,
    Fragment,
    type ReactElement,
    type ReactNode,
} from 'react'

import type { SelectOption, ToggleButtonsFieldProps } from '../core/contract'
import { ownValue, validationMessages } from '../core/object'
import { Button } from './button'
import { useField } from './component-methods'
import { FieldWrapper } from './field-wrapper'
import { gridStyle } from './grid'
import { hasIcon, Icon } from './icon'
import { withInputAttributes } from './input-attributes'
import { OptionLabel } from './option-label'
import { distinctOptions, plainLabel, useReconcileOptions } from './select'
import { withTooltip } from './tooltip'

/**
 * Buttons for choosing one option, or several when `multiple`, in a schema
 * form. An optional single choice can be cleared by pressing the chosen
 * button again; a required one behaves like radio buttons.
 */
export function ToggleButtonsField(
    props: ToggleButtonsFieldProps & { slots?: Record<string, ReactNode> },
) {
    const {
        name,
        colors,
        icons,
        tooltips,
        multiple,
        inline,
        grouped,
        fullWidth,
        hiddenButtonLabels,
        size,
        disabled,
        required,
        live,
    } = props
    const field = useField(props)
    const options = distinctOptions(props.options)
    const held = field.value
    const list = Array.isArray(held)
        ? held.filter((item) => typeof item === 'string')
        : null
    const single = typeof held === 'string' ? held : null
    const value = multiple ? (list ?? []) : single === null ? [] : [single]
    useReconcileOptions({
        name,
        options: props.options,
        flatOptions: options,
        value: multiple ? list : single,
        commit: field.commit,
        disabled,
    })

    const choose = live?.onBlur ? field.setValue : field.commit
    const isRadio = !multiple && required
    const invalid = validationMessages(field.error).length > 0
    const describedBy = [
        props.helperText && field.descriptionId,
        invalid && field.errorId,
    ]
        .filter(Boolean)
        .join(' ')
    const pressed = new Set(value)
    const tabStop =
        options.find(
            (option) => !option.disabled && pressed.has(option.value),
        ) ?? options.find((option) => !option.disabled)
    const columns = !inline && !grouped && props.columns
    const columnDirection = columns && props.gridDirection !== 'row'
    const tooltip = (option: SelectOption) =>
        ownValue(tooltips, option.value)?.trim() || null
    const icon = (option: SelectOption) => {
        const name = ownValue(icons, option.value)
        return hasIcon(name) ? name : undefined
    }
    const iconOnly = (option: SelectOption) =>
        hiddenButtonLabels && !!icon(option)

    const container = withInputAttributes(props.extraAttributes, {
        className: [
            'fi-fo-toggle-buttons',
            grouped && 'fi-btn-group',
            inline && !grouped && 'fi-inline',
            fullWidth && 'fi-width-full',
            columns && 'fi-sc',
            columnDirection && 'fi-grid-direction-col',
        ]
            .filter(Boolean)
            .join(' '),
        ...(columns && {
            'data-columns': '',
            style: {
                ...gridStyle({ columns }),
                '--option-count': options.length,
            } as CSSProperties,
        }),
        onBlur: (event: FocusEvent<HTMLElement>) => {
            if (!event.currentTarget.contains(event.relatedTarget))
                field.blurred()
        },
    })

    const button = (option: SelectOption) => (
        <Button
            {...withInputAttributes(props.extraInputAttributes, {
                className: iconOnly(option)
                    ? 'fi-icon-btn fi-btn-icon-only'
                    : undefined,
            })}
            color={
                pressed.has(option.value)
                    ? (ownValue(colors, option.value) ?? 'primary')
                    : 'gray'
            }
            size={size}
        />
    )
    const content = (option: SelectOption) => {
        const name = icon(option)

        return (
            <>
                {name && (
                    <Icon
                        name={name}
                        size={
                            iconOnly(option)
                                ? size === 'xs'
                                    ? 'sm'
                                    : size === 'xl'
                                      ? 'lg'
                                      : size
                                : size === 'lg' || size === 'xl'
                                  ? 'md'
                                  : 'sm'
                        }
                        className="fi-btn-icon fi-icon-before"
                        fallback={
                            iconOnly(option)
                                ? plainLabel(option.label).trim()
                                : null
                        }
                    />
                )}
                {!iconOnly(option) && <OptionLabel label={option.label} />}
            </>
        )
    }
    const accessibleName = (option: SelectOption) =>
        iconOnly(option) ? plainLabel(option.label).trim() : undefined
    const place = (
        option: SelectOption,
        control: ReactElement<{ 'aria-describedby'?: string }>,
    ) => {
        const text = tooltip(option)
        // The tooltip describes its trigger too, so its id joins the field's rather than replacing them.
        const described = text
            ? withTooltip(
                  (triggerProps) =>
                      cloneElement(control, {
                          ...mergeProps(control.props, triggerProps),
                          'aria-describedby':
                              [
                                  control.props['aria-describedby'],
                                  triggerProps['aria-describedby'],
                              ]
                                  .filter(Boolean)
                                  .join(' ') || undefined,
                      }),
                  text,
              )
            : control

        return grouped ? (
            <Fragment key={option.value}>{described}</Fragment>
        ) : (
            <div key={option.value} className="fi-fo-toggle-buttons-btn-ctn">
                {described}
            </div>
        )
    }

    if (isRadio) {
        // Arrow keys reach a disabled option with a tooltip, so its tooltip can explain it, but it can't be chosen.
        const unavailable = new Set(
            options
                .filter((option) => option.disabled && tooltip(option))
                .map((option) => option.value),
        )

        return (
            <FieldWrapper
                {...props}
                field={field}
                className="fi-fo-toggle-buttons-wrp"
            >
                <RadioGroup
                    {...container}
                    name={name}
                    aria-description={props.hint ?? undefined}
                    value={single}
                    disabled={disabled}
                    required={!disabled}
                    onValueChange={(next, details) => {
                        if (next !== null && unavailable.has(next)) {
                            details.cancel()
                            return
                        }
                        choose(next)
                    }}
                >
                    {options.map((option) =>
                        place(
                            option,
                            <Radio
                                id={tabStop === option ? field.id : undefined}
                                value={option.value}
                                disabled={
                                    option.disabled &&
                                    !unavailable.has(option.value)
                                }
                                aria-disabled={
                                    unavailable.has(option.value) || undefined
                                }
                                aria-label={accessibleName(option)}
                                aria-describedby={describedBy || undefined}
                                aria-invalid={
                                    (invalid && tabStop === option) || undefined
                                }
                                render={button(option)}
                            >
                                {content(option)}
                            </Radio>,
                        ),
                    )}
                </RadioGroup>
            </FieldWrapper>
        )
    }

    return (
        <FieldWrapper
            {...props}
            field={field}
            group
            className="fi-fo-toggle-buttons-wrp"
        >
            <ToggleGroup
                {...container}
                value={value}
                multiple={multiple}
                disabled={disabled}
                orientation={
                    columnDirection || (!inline && !grouped && !columns)
                        ? 'vertical'
                        : 'horizontal'
                }
                onValueChange={(next) =>
                    choose(multiple ? next : (next[0] ?? null))
                }
            >
                {options.map((option) =>
                    place(
                        option,
                        <Toggle
                            id={tabStop === option ? field.id : undefined}
                            value={option.value}
                            disabled={option.disabled}
                            focusableWhenDisabled={!!tooltip(option)}
                            aria-label={accessibleName(option)}
                            aria-describedby={describedBy || undefined}
                            aria-invalid={
                                (invalid && tabStop === option) || undefined
                            }
                            render={button(option)}
                        >
                            {content(option)}
                        </Toggle>,
                    ),
                )}
            </ToggleGroup>
        </FieldWrapper>
    )
}
