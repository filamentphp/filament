import {
    Popover,
    PopoverContent,
    PopoverTitle,
    PopoverTrigger,
} from '@ui-sdk/react/popover'
import { useContext, useEffect, useRef, useState } from 'react'

import type { FiltersFormProps, FormValue } from '../core/contract'
import type { IconAliases } from '../core/icon-aliases'
import { actionAttributes, actionTrigger } from './action-trigger'
import { Button } from './button'
import {
    ErrorNotificationsContext,
    notifyRequestFailure,
} from './error-notifications'
import { gridStyle } from './grid'
import { LocalFields } from './local-fields'
import { MethodError } from './method-error'
import { Modal, modalFieldSelector } from './modal'
import { componentProps } from './schema-values'
import { withTooltip } from './tooltip'

export interface FiltersFormResult {
    filters: Record<string, FormValue>
    drafts?: Record<string, FormValue>
}

/**
 * Edits a filters form apart from its applied values, as a page's or a
 * chart's filters do. `apply` validates the values on the server, which
 * returns those to apply, and `reset` returns the current defaults.
 * `onApplied` receives what the server accepted, in order: a slower earlier
 * response never replaces a newer choice.
 */
export function FiltersForm({
    componentKey,
    filters,
    layout,
    labels,
    className,
    defaultTriggerIcon,
    apply,
    reset,
    onApplied,
}: {
    componentKey: string
    filters: FiltersFormProps
    layout: 'inline' | 'dropdown' | 'modal'
    labels: { heading?: string; apply: string; reset: string; cancel: string }
    className: string
    defaultTriggerIcon: keyof IconAliases
    apply: (
        filters: Record<string, FormValue>,
        signal: AbortSignal,
    ) => Promise<FiltersFormResult>
    reset: (signal: AbortSignal) => Promise<FiltersFormResult>
    onApplied: (filters: Record<string, FormValue>) => void
}) {
    const errorNotifications = useContext(ErrorNotificationsContext)
    const deferred = !!filters.deferred || layout === 'modal'
    const [shown, setShown] = useState(filters)
    const [applied, setApplied] = useState(filters.applied)
    const [values, setValues] = useState(filters.drafts ?? filters.applied)
    const [errors, setErrors] = useState<MethodError['errors']>()
    const [loading, setLoading] = useState(false)
    const [open, setOpen] = useState(false)
    const latest = useRef<{ sequence: number; controller?: AbortController }>({
        sequence: 0,
    })
    const timer = useRef<ReturnType<typeof setTimeout>>(undefined)
    if (shown !== filters) {
        // A new render from the server replaces the applied values and drafts.
        clearTimeout(timer.current)
        latest.current.sequence++
        latest.current.controller?.abort()
        setShown(filters)
        setApplied(filters.applied)
        setValues(filters.drafts ?? filters.applied)
        setErrors(undefined)
        setLoading(false)
    }
    const draft = useRef(values)
    draft.current = values
    useEffect(
        () => () => {
            clearTimeout(timer.current)
            latest.current.controller?.abort()
        },
        [],
    )

    async function send(
        request: (signal: AbortSignal) => Promise<FiltersFormResult>,
        isReset = false,
    ) {
        clearTimeout(timer.current)
        latest.current.controller?.abort()
        const controller = new AbortController()
        const sequence = ++latest.current.sequence
        latest.current.controller = controller
        setLoading(true)
        try {
            const result = await request(controller.signal)
            if (
                controller.signal.aborted ||
                sequence !== latest.current.sequence
            )
                return false
            setApplied(result.filters)
            setErrors(undefined)
            // Live edits made while the read ran stay in the form.
            if (isReset || deferred) setValues(result.drafts ?? result.filters)
            onApplied(result.filters)
            return true
        } catch (error) {
            if (controller.signal.aborted) return false
            if (error instanceof MethodError && error.errors) {
                setErrors(error.errors)
                setOpen(true)
            } else
                notifyRequestFailure(
                    errorNotifications,
                    error instanceof MethodError ? error.status : undefined,
                )
            return false
        } finally {
            if (sequence === latest.current.sequence) setLoading(false)
        }
    }

    function setValue(field: string, value: FormValue, debounce?: number) {
        const next = { ...draft.current, [field]: value }
        draft.current = next
        setValues(next)
        if (deferred) return undefined
        clearTimeout(timer.current)
        timer.current = setTimeout(
            () => void send((signal) => apply(draft.current, signal)),
            debounce ?? 0,
        )
        return undefined
    }

    function close() {
        // A dispatched Apply or Reset may still commit its session values.
        if (loading) return false
        setOpen(false)
        // Cancelling discards deferred edits. Live edits keep applying.
        if (!deferred) return
        clearTimeout(timer.current)
        setValues(applied)
        setErrors(undefined)
    }

    const fields = (
        <fieldset
            className="fi-sc fi-filters-form-fields"
            data-columns={filters.columns && ''}
            style={gridStyle({ columns: filters.columns })}
        >
            <LocalFields
                schema={filters.schema}
                componentKey={componentKey}
                submitting={loading && deferred}
                values={values}
                errors={errors}
                errorPrefix="filters."
                setValue={setValue}
            />
        </fieldset>
    )
    const resetButton = (
        <Button
            color="danger"
            variant={layout === 'modal' ? 'solid' : 'outlined'}
            className={layout === 'modal' ? undefined : 'fi-btn-link'}
            disabled={loading}
            focusableWhenDisabled
            onClick={async () => {
                if (await send((signal) => reset(signal), true))
                    if (layout !== 'inline') setOpen(false)
            }}
        >
            {labels.reset}
        </Button>
    )
    const applyButton = deferred && (
        <Button
            disabled={loading}
            focusableWhenDisabled
            onClick={async () => {
                if (await send((signal) => apply(values, signal)))
                    setOpen(false)
            }}
        >
            {labels.apply}
        </Button>
    )

    if (layout === 'inline')
        return (
            <div
                className={`fi-filters-form fi-filters-form-inline ${className}`}
            >
                {fields}
                <div className="fi-filters-form-actions-ctn">
                    {applyButton}
                    {resetButton}
                </div>
            </div>
        )

    const action =
        filters.triggerAction && componentProps(filters.triggerAction, values)
    const dialog =
        filters.triggerAction?.modal &&
        componentProps(filters.triggerAction.modal, values)
    const text = action?.label ?? labels.heading ?? labels.apply
    const look = actionTrigger(
        { trigger: 'button', ...action },
        {
            text,
            color: action?.color ?? 'gray',
            defaultIcon: defaultTriggerIcon,
        },
    )
    const disabled = !!action?.disabled
    const button = (
        <Button
            {...actionAttributes(action?.extraAttributes)}
            color={action?.color ?? 'gray'}
            size={look.size}
            className={[look.className, action?.extraAttributes?.class]
                .filter(Boolean)
                .join(' ')}
            variant={look.variant}
            aria-label={text}
            disabled={disabled}
            focusableWhenDisabled
        >
            {look.content}
        </Button>
    )
    if (layout === 'modal')
        return (
            <Modal
                open={open}
                onOpenChange={(next) => (next ? setOpen(true) : close())}
                heading={labels.heading ?? text}
                trigger={button}
                triggerTooltip={action?.tooltip}
                disabled={disabled}
                keepMounted
                autofocus
                {...dialog}
                closeButton={!loading && (dialog?.closeButton ?? true)}
            >
                <div className={`fi-filters-form ${className}`}>{fields}</div>
                <div className="fi-modal-footer">
                    {applyButton}
                    {resetButton}
                    <Button
                        color="gray"
                        disabled={loading}
                        focusableWhenDisabled
                        onClick={close}
                    >
                        {dialog?.cancelActionLabel ?? labels.cancel}
                    </Button>
                </div>
            </Modal>
        )

    return (
        <Popover
            open={open}
            onOpenChange={(next, details) => {
                if (next) setOpen(true)
                else if (close() === false) details.cancel()
            }}
        >
            {withTooltip(
                <PopoverTrigger
                    disabled={disabled}
                    focusableWhenDisabled
                    render={button}
                />,
                action?.tooltip,
            )}
            <PopoverContent
                className={`fi-filters-form fi-filters-form-dropdown ${className}`}
                keepMounted
                align="end"
                sideOffset={8}
                collisionPadding={12}
                initialFocus={`${modalFieldSelector}, .fi-filters-form button:not(:disabled, [aria-disabled="true"])`}
            >
                {labels.heading && (
                    <PopoverTitle className="fi-filters-form-heading">
                        {labels.heading}
                    </PopoverTitle>
                )}
                {fields}
                <div className="fi-filters-form-actions-ctn">
                    {applyButton}
                    {resetButton}
                </div>
            </PopoverContent>
        </Popover>
    )
}
