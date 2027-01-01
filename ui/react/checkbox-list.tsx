import { matchRanges } from '@ui-sdk/core/text-match'
import { Checkbox } from '@ui-sdk/react/checkbox'
import { Input } from '@ui-sdk/react/input'
import {
    type CSSProperties,
    type ReactNode,
    useEffect,
    useRef,
    useState,
} from 'react'

import type {
    ActionProps,
    CheckboxListFieldProps,
    MethodResponse,
    SelectOption,
} from '../core/contract'
import { ownValue, validationMessages } from '../core/object'
import { ButtonScope } from './action'
import { CheckboxMark } from './checkbox'
import { useField } from './component-methods'
import { FieldWrapper } from './field-wrapper'
import { gridStyle } from './grid'
import { withInputAttributes } from './input-attributes'
import { inputClassName, InputWrapper } from './input-wrapper'
import { OptionLabel } from './option-label'
import { Schema } from './schema'
import { distinctOptions, plainLabel, useReconcileOptions } from './select'
import { useTranslations } from './translations'

const searchAffix = {
    prefixIcon: 'forms::components.checkbox-list.search-field',
    inlinePrefix: true,
}

function matches(text: string | undefined, query: string) {
    return !!text && matchRanges(text, query, 'contains').length > 0
}

/**
 * Checkboxes for choosing several options in a schema form, bound to the
 * form value `name`, which is a list of option values. Searching hides
 * options without unchecking them.
 */
export function CheckboxListField({
    componentKey,
    slots = {},
    ...props
}: CheckboxListFieldProps & {
    componentKey: string
    slots?: Record<string, ReactNode>
}) {
    const { name, descriptions, disabled, live, searchable, maxItems } = props
    const t = useTranslations()
    const field = useField(props)
    const [search, setSearch] = useState('')
    const root = useRef<HTMLDivElement>(null)
    // The value before a bulk button changed it, until focus leaves the button it may have hidden.
    const focusAfterBulk = useRef<string | null>(null)
    const options = distinctOptions(props.options)
    const hasDescriptions = Object.keys(descriptions).length > 0
    const held = Array.isArray(field.value) ? field.value : null
    const value = (held ?? []).filter((item) => typeof item === 'string')
    const checked = new Set(value)
    useReconcileOptions({
        name,
        options: props.options,
        flatOptions: options,
        value: held && value,
        commit: field.commit,
        disabled,
    })

    const choose = live?.onBlur ? field.setValue : field.commit
    const valueKey = JSON.stringify(value)

    // A bulk button hides once it would change nothing, which drops keyboard focus to the page.
    useEffect(() => {
        const before = focusAfterBulk.current
        if (before === null || before === valueKey || !root.current) return
        focusAfterBulk.current = null
        const active = document.activeElement
        if (active && active !== document.body) return
        // The other bulk button, else the first enabled checkbox, else the search input.
        const target = [
            root.current.querySelector<HTMLElement>(
                '.fi-fo-checkbox-list-actions :is(button, a[href])',
            ),
            root.current.ownerDocument.getElementById(field.id),
            root.current.querySelector<HTMLElement>('input[type="search"]'),
        ].find((element) => element && !element.matches(':disabled'))
        target?.focus()
    })
    const describe = (option: SelectOption) =>
        hasDescriptions
            ? ownValue(descriptions, option.value)
            : option.description
    const query = searchable ? search.trim() : ''
    const shown = query
        ? options.filter(
              (option) =>
                  matches(plainLabel(option.label), query) ||
                  matches(plainLabel(describe(option) ?? ''), query),
          )
        : options
    const full = maxItems != null && value.length >= maxItems
    const enabled = shown.filter((option) => !option.disabled)
    const unchecked = enabled.filter((option) => !checked.has(option.value))
    const checkedShown = enabled.filter((option) => checked.has(option.value))

    const invalid = validationMessages(field.error).length > 0
    const describedBy = [
        props.helperText && field.descriptionId,
        invalid && field.errorId,
    ]
        .filter(Boolean)
        .join(' ')
    const tabStop = shown.find((option) => !option.disabled)
    const inputAttributes = withInputAttributes(props.extraInputAttributes, {
        className: [
            'fi-checkbox-input',
            invalid ? 'fi-invalid' : 'fi-valid',
        ].join(' '),
    })
    const columns = props.columns
    const bulk = props.bulkToggleable && !disabled && options.length > 0
    const prompt =
        props.searchPrompt ||
        t('filament-forms::components.select.search_prompt')

    const bulkButton = (
        operation: 'selectAll' | 'deselectAll',
        change: () => string[],
    ) => {
        const slot = `${operation}Button`
        const run = async (): Promise<MethodResponse> => {
            focusAfterBulk.current = valueKey
            choose(change())
            return { result: null }
        }
        const defaults: ActionProps = {
            label: t(
                `filament-forms::components.checkbox_list.actions.${operation === 'selectAll' ? 'select_all' : 'deselect_all'}.label`,
            ),
            trigger: 'link',
            size: 'sm',
            action: {
                component: componentKey,
                method: 'action',
                repeaterOperation: operation,
                writing: false,
            },
        }

        return (
            <ButtonScope key={operation} value={{ run, color: 'primary' }}>
                {Object.hasOwn(slots, slot) ? (
                    slots[slot]
                ) : (
                    <Schema
                        schema={[
                            { type: 'button', key: slot, props: defaults },
                        ]}
                    />
                )}
            </ButtonScope>
        )
    }

    return (
        <FieldWrapper
            {...props}
            slots={slots}
            field={field}
            group
            className="fi-fo-checkbox-list-field"
            rootProps={{ 'aria-describedby': describedBy || undefined }}
        >
            <div
                {...withInputAttributes(props.extraAttributes, {
                    className: 'fi-fo-checkbox-list',
                })}
                ref={root}
                onBlur={(event) => {
                    if (!event.currentTarget.contains(event.relatedTarget))
                        field.blurred()
                }}
            >
                {searchable && (
                    <InputWrapper
                        className="fi-fo-checkbox-list-search-input-wrp"
                        {...searchAffix}
                    >
                        <Input
                            type="search"
                            className={inputClassName(searchAffix)}
                            aria-label={prompt}
                            placeholder={prompt}
                            form=""
                            value={search}
                            onValueChange={setSearch}
                        />
                    </InputWrapper>
                )}
                {bulk && (unchecked.length > 0 || checkedShown.length > 0) && (
                    <div className="fi-fo-checkbox-list-actions">
                        {unchecked.length > 0 &&
                            !full &&
                            bulkButton('selectAll', () => [
                                ...value,
                                ...unchecked
                                    .slice(
                                        0,
                                        maxItems == null
                                            ? undefined
                                            : maxItems - value.length,
                                    )
                                    .map((option) => option.value),
                            ])}
                        {checkedShown.length > 0 &&
                            bulkButton('deselectAll', () => {
                                const removed = new Set(
                                    checkedShown.map((option) => option.value),
                                )
                                return value.filter(
                                    (item) => !removed.has(item),
                                )
                            })}
                    </div>
                )}
                {shown.length > 0 && (
                    <div
                        className={[
                            'fi-fo-checkbox-list-options',
                            columns && 'fi-sc',
                            columns &&
                                props.gridDirection !== 'row' &&
                                'fi-grid-direction-col',
                        ]
                            .filter(Boolean)
                            .join(' ')}
                        {...(columns && {
                            'data-columns': '',
                            style: {
                                ...gridStyle({ columns }),
                                '--option-count': shown.length,
                            } as CSSProperties,
                        })}
                    >
                        {shown.map((option) => {
                            const description = describe(option)
                            const isChecked = checked.has(option.value)
                            return (
                                <label
                                    key={option.value}
                                    className="fi-fo-checkbox-list-option"
                                >
                                    <Checkbox
                                        {...inputAttributes}
                                        id={
                                            tabStop === option
                                                ? field.id
                                                : undefined
                                        }
                                        aria-invalid={invalid || undefined}
                                        name={name}
                                        value={option.value}
                                        checked={isChecked}
                                        disabled={
                                            disabled ||
                                            option.disabled ||
                                            (full && !isChecked)
                                        }
                                        onCheckedChange={(next) =>
                                            choose(
                                                next === true
                                                    ? [...value, option.value]
                                                    : value.filter(
                                                          (item) =>
                                                              item !==
                                                              option.value,
                                                      ),
                                            )
                                        }
                                    >
                                        <CheckboxMark />
                                    </Checkbox>
                                    <span className="fi-fo-checkbox-list-option-text">
                                        <span className="fi-fo-checkbox-list-option-label">
                                            <OptionLabel label={option.label} />
                                        </span>
                                        {description && (
                                            <bdi className="fi-fo-checkbox-list-option-description">
                                                <OptionLabel
                                                    label={description}
                                                />
                                            </bdi>
                                        )}
                                    </span>
                                </label>
                            )
                        })}
                    </div>
                )}
                {searchable && (
                    <div
                        role="status"
                        className="fi-fo-checkbox-list-no-search-results-message"
                    >
                        {query && shown.length === 0
                            ? props.noSearchResultsMessage ||
                              t(
                                  'filament-forms::components.select.no_search_results_message',
                              )
                            : null}
                    </div>
                )}
            </div>
        </FieldWrapper>
    )
}
