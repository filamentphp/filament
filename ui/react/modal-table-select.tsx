import {
    Fragment,
    type ReactNode,
    useContext,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

import type {
    ModalTableSelectFieldProps,
    SelectOption,
    TableProps,
} from '../core/contract'
import { ownValue, validationMessages } from '../core/object'
import { actionAttributes, actionTrigger, withBadge } from './action-trigger'
import { Badge } from './badge'
import { Button } from './button'
import { useComponentMethod, useField } from './component-methods'
import { FieldWrapper } from './field-wrapper'
import { FormContext } from './form'
import { hasValidationErrors } from './form-updates'
import { Icon } from './icon'
import { withInputAttributes } from './input-attributes'
import { LoadingIndicator } from './loading-indicator'
import { MethodError } from './method-error'
import { Modal, modalFieldSelector } from './modal'
import { OptionLabel } from './option-label'
import { plainLabel } from './select'
import { isPickerTable, Table, type TablePickerState } from './table'
import { useTranslations } from './translations'

export function ModalTableSelectField(
    props: ModalTableSelectFieldProps & {
        componentKey: string
        slots?: Record<string, ReactNode>
    },
) {
    const {
        componentKey,
        multiple,
        disabled,
        optionLabels,
        badge,
        badgeColor,
        selectAction,
        modal,
    } = props
    const field = useField(props)
    const { read } = useComponentMethod(componentKey)
    const t = useTranslations()
    const resetVersion = useContext(FormContext)?.resetVersion
    const request = useRef<AbortController | null>(null)
    const summary = useRef<HTMLSpanElement>(null)
    const tableRoot = useRef<HTMLDivElement>(null)
    const [open, setOpen] = useState(false)
    const [initial, setInitial] = useState<TableProps>()
    const [confirming, setConfirming] = useState(false)
    const [failure, setFailure] = useState<{
        token?: string
        message: string
        stale: boolean
    }>()
    const [confirmed, setConfirmed] = useState<{
        source: typeof optionLabels
        labels: typeof optionLabels
    }>()
    const labels =
        confirmed?.source === optionLabels ? confirmed.labels : optionLabels
    const keys = Array.isArray(field.value)
        ? field.value.filter((item) => typeof item === 'string')
        : typeof field.value === 'string'
          ? [field.value]
          : []
    const invalid = validationMessages(field.error).length > 0
    const describedBy =
        [props.helperText && field.descriptionId, invalid && field.errorId]
            .filter(Boolean)
            .join(' ') || undefined
    const available =
        !disabled && selectAction && modal && !selectAction.disabled

    function close() {
        request.current?.abort()
        request.current = null
        setOpen(false)
        setInitial(undefined)
        setConfirming(false)
        setFailure(undefined)
    }

    useLayoutEffect(() => {
        close()
        return () => request.current?.abort()
    }, [
        componentKey,
        props.name,
        multiple,
        available,
        resetVersion,
        JSON.stringify(field.value),
    ])

    useLayoutEffect(() => {
        const element = tableRoot.current
        if (
            element &&
            modal?.autofocus &&
            element.parentElement === document.activeElement
        )
            element.querySelector<HTMLElement>(modalFieldSelector)?.focus()
    }, [initial])

    async function load(
        mode: 'initialize' | 'clear' | 'confirm',
        token?: string,
        reviewed: SelectOption[] = [],
    ) {
        if (!available || request.current) return
        const confirm = mode === 'confirm'
        const controller = new AbortController()
        request.current = controller
        setFailure(undefined)
        setOpen(true)
        setConfirming(confirm)

        try {
            const response = await read(
                'getRecords',
                confirm
                    ? { confirm: true, ...(token && { selection: token }) }
                    : { initialize: mode === 'initialize' },
                controller.signal,
            )
            if (controller.signal.aborted) return
            if (
                response.outcome ||
                hasValidationErrors(response) ||
                !response.result
            )
                throw new Error()

            if (!confirm) {
                const table = response.result as TableProps
                if (!isPickerTable(table)) throw new Error()
                setInitial(table)
                return
            }

            const { selectedOptions } = response.result as {
                selectedOptions: SelectOption[]
            }
            const expected = new Set(reviewed.map(({ value }) => value))
            if (
                !Array.isArray(selectedOptions) ||
                selectedOptions.length !== reviewed.length ||
                (!multiple && selectedOptions.length > 1) ||
                selectedOptions.some(
                    (option) =>
                        option.disabled ||
                        typeof option.value !== 'string' ||
                        !expected.delete(option.value) ||
                        option.label == null,
                )
            )
                throw new Error()

            setConfirmed({
                source: optionLabels,
                labels: {
                    ...optionLabels,
                    ...Object.fromEntries(
                        selectedOptions.map(({ value, label }) => [
                            value,
                            label,
                        ]),
                    ),
                },
            })
            field.commit(
                multiple
                    ? selectedOptions.map(({ value }) => value)
                    : (selectedOptions[0]?.value ?? null),
            )
            close()
        } catch (error) {
            if (controller.signal.aborted) return
            const validation =
                error instanceof MethodError
                    ? error.errors?.['arguments.selection']
                    : undefined
            setFailure({
                token,
                stale: mode === 'initialize' && keys.length > 0 && !!validation,
                message:
                    validationMessages(validation).join(' ') ||
                    t('filament-tables::table.load_failed'),
            })
        } finally {
            if (request.current === controller) {
                request.current = null
                setConfirming(false)
            }
        }
    }

    const edit = !selectAction?.trigger && !multiple && keys.length > 0
    const color = selectAction?.color ?? (edit ? 'gray' : 'primary')
    const look =
        selectAction &&
        actionTrigger(
            selectAction.trigger
                ? selectAction
                : {
                      ...selectAction,
                      trigger: 'link',
                      hiddenLabel: edit,
                      iconPosition: 'after',
                  },
            { text: selectAction.label, color },
        )
    const trigger = look && selectAction && (
        <Button
            {...withInputAttributes(props.extraInputAttributes, {
                ...actionAttributes(selectAction.extraAttributes),
                id: field.id,
                'aria-invalid': invalid || undefined,
                'aria-describedby':
                    [
                        selectAction.extraAttributes?.['aria-describedby'],
                        describedBy,
                    ]
                        .filter(Boolean)
                        .join(' ') || undefined,
                className: [look.className, selectAction.extraAttributes?.class]
                    .filter(Boolean)
                    .join(' '),
            })}
            aria-label={withBadge(selectAction.label, selectAction.badge)}
            color={color}
            size={look.size}
            variant={look.variant}
        >
            {look.content}
        </Button>
    )

    function footer(
        loading: boolean,
        token?: string,
        options?: SelectOption[],
    ) {
        return (
            <>
                {failure && failure.token === token && (
                    <div
                        role="alert"
                        className="fi-fo-modal-table-select-error"
                    >
                        {failure.message}
                    </div>
                )}
                <div className="fi-modal-footer">
                    {!initial && failure ? (
                        <Button
                            onClick={() =>
                                load(failure.stale ? 'clear' : 'initialize')
                            }
                        >
                            {failure.stale
                                ? t(
                                      'filament-tables::table.selection_indicator.actions.deselect_all.label',
                                  )
                                : t('filament::loading.retry')}
                        </Button>
                    ) : (
                        <Button
                            className={confirming ? 'fi-loading' : undefined}
                            disabled={loading}
                            focusableWhenDisabled
                            onClick={() => load('confirm', token, options)}
                        >
                            <span>{modal?.submitActionLabel}</span>
                            {confirming && <LoadingIndicator aria-hidden />}
                        </Button>
                    )}
                    <Button color="gray" onClick={close}>
                        {modal?.cancelActionLabel}
                    </Button>
                </div>
            </>
        )
    }

    function renderPicker({
        content,
        clearSelection,
        options,
        token,
        description,
        loading,
        deselect,
    }: TablePickerState) {
        return (
            <>
                <div className="fi-fo-modal-table-select-review">
                    <span ref={summary} tabIndex={-1} dir="auto">
                        {description}
                    </span>
                    {options.map(({ value, label }, index) => (
                        <Button
                            key={value}
                            variant="badge"
                            color={badgeColor ?? 'primary'}
                            aria-label={t(
                                'filament-forms::components.select.actions.remove_option.label',
                                { label: plainLabel(label) },
                            )}
                            disabled={loading}
                            focusableWhenDisabled
                            onClick={({ currentTarget }) => {
                                const next =
                                    index === options.length - 1
                                        ? currentTarget.previousElementSibling
                                        : currentTarget.nextElementSibling
                                if (next instanceof HTMLElement) next.focus()
                                deselect(value)
                            }}
                        >
                            <bdi>
                                <OptionLabel label={label} />
                            </bdi>
                            <Icon
                                alias="badge.delete-button"
                                size="sm"
                                fallback="×"
                            />
                        </Button>
                    ))}
                    {clearSelection}
                </div>
                <div
                    className="fi-fo-modal-table-select-table"
                    inert={confirming}
                    ref={tableRoot}
                >
                    {content}
                </div>
                {footer(loading, token, options)}
            </>
        )
    }

    const choices = keys.map((key, index) => {
        const label = <OptionLabel label={ownValue(labels, key) ?? key} />
        return badge ? (
            <Badge key={key} color={badgeColor ?? 'primary'}>
                <bdi>{label}</bdi>
            </Badge>
        ) : (
            <Fragment key={key}>
                {index > 0 && ', '}
                <bdi>{label}</bdi>
            </Fragment>
        )
    })

    return (
        <FieldWrapper
            {...props}
            field={field}
            group
            rootProps={{ 'aria-describedby': describedBy }}
        >
            <div
                {...withInputAttributes(props.extraAttributes, {
                    className: [
                        'fi-fo-modal-table-select',
                        multiple && 'fi-fo-modal-table-select-multiple',
                        disabled && 'fi-fo-modal-table-select-disabled',
                    ]
                        .filter(Boolean)
                        .join(' '),
                })}
            >
                {choices.length ? (
                    <div
                        className={
                            multiple && badge
                                ? 'fi-fo-modal-table-select-badges-ctn'
                                : undefined
                        }
                    >
                        {choices}
                    </div>
                ) : (
                    props.placeholder && (
                        <div className="fi-fo-modal-table-select-placeholder">
                            {props.placeholder}
                        </div>
                    )
                )}
                {!disabled && modal && trigger && (
                    <Modal
                        {...modal}
                        trigger={trigger}
                        triggerTooltip={selectAction?.tooltip}
                        disabled={!available}
                        open={open}
                        onOpenChange={(next) => {
                            if (next) void load('initialize')
                            else close()
                        }}
                    >
                        {initial ? (
                            <Table
                                componentKey={componentKey}
                                initial={initial}
                                schema={[]}
                                picker={{
                                    multiple,
                                    confirming,
                                    onClear: () => summary.current?.focus(),
                                    render: renderPicker,
                                }}
                            />
                        ) : (
                            open && (
                                <>
                                    {!failure && (
                                        <LoadingIndicator
                                            label={t(
                                                'filament-tables::table.loading',
                                            )}
                                        />
                                    )}
                                    {footer(true)}
                                </>
                            )
                        )}
                    </Modal>
                )}
            </div>
        </FieldWrapper>
    )
}
