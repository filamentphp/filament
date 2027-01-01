import {
    createContext,
    type ReactElement,
    useContext,
    useEffect,
    useId,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

import type {
    EditableColumnProps,
    FormValue,
    TableProps,
} from '../core/contract'
import { EmbeddedSchemaContext } from './call-method'
import { useFeedbackTooltip } from './clipboard'
import { useComponentMethod } from './component-methods'
import { failureMessage, hasValidationErrors } from './form-updates'
import { withAttributes, withInputAttributes } from './input-attributes'
import { MethodError, needsRefresh, unconfirmed } from './method-error'
import { OperationScopeContext } from './operation-scope'
import { withTooltip } from './tooltip'
import { useTranslations } from './translations'

type Row = TableProps['records'][number]

interface Edit {
    record: Row
    column: string
    pending?: FormValue
    error?: string
    requiresRefresh?: boolean
}

interface Cell {
    label: string
    name: string
    busy: boolean
    edit?: Edit
    save: (column: string, input: FormValue, label: string) => Promise<void>
    /** Runs the column's option search for this row. */
    searchOptions: <Result>(
        column: string,
        search: Record<string, unknown>,
        signal: AbortSignal,
    ) => Promise<Result>
    /** The cell's content is inside its own link or action button, so it must not render other controls. */
    target?: boolean
    /** Runs the row's URL or action, for content raised above the row's button. Absent when a click shouldn't reach the row. */
    activateRow?: (trigger: HTMLElement) => void
}

export const CellContext = createContext<Cell | null>(null)

export function useEditableRow(
    componentKey: string,
    record: Row,
    columns: TableProps['columns'],
    selection: Record<string, unknown>,
    beginSave: () => () => void,
    replace: (row: Row | null, announce?: string, reload?: boolean) => void,
) {
    const t = useTranslations()
    const { read, call } = useComponentMethod(componentKey)
    const request = useRef<AbortController | null>(null)
    const [last, setLast] = useState<Edit>()
    const edit = last?.record === record ? last : undefined

    useLayoutEffect(
        () => () => {
            request.current?.abort()
            request.current = null
        },
        [componentKey, record],
    )

    useEffect(() => {
        if (!edit || edit.error || edit.pending !== undefined) return
        const timer = setTimeout(() => setLast(undefined), 1800)
        return () => clearTimeout(timer)
    }, [edit])

    async function save(column: string, input: FormValue, label: string) {
        if (request.current || edit?.requiresRefresh) return
        const controller = new AbortController()
        request.current = controller
        const release = beginSave()
        setLast({ record, column, pending: input })
        try {
            const response = await read(
                'updateTableColumnState',
                { ...selection, key: record.key, column, input },
                controller.signal,
                'isolated',
            )
            if (controller.signal.aborted) return
            if (hasValidationErrors(response)) {
                throw new MethodError('Invalid value.', 422, {
                    errors: response.formErrors?.length
                        ? { cell: response.formErrors }
                        : response.errors,
                })
            }
            const result = response.result as {
                record: Row | null
                columns?: string[]
                reload?: boolean
            } | null
            const row = result?.record
            const names = result?.columns
            if (
                response.outcome ||
                (row !== null &&
                    (row?.key !== record.key ||
                        !Array.isArray(row.cells) ||
                        !Array.isArray(names) ||
                        row.cells.length !== names.length ||
                        row.cells.some((cell) => !cell?.type || !cell.props)))
            ) {
                throw new MethodError('Invalid row response.', 0)
            }
            if (!row) return replace(null, label, result?.reload)
            // Access may have changed which columns are visible since this page loaded.
            if (
                row.cells.length !== columns.length ||
                columns.some(({ name }, index) => name !== names?.[index])
            ) {
                return replace(null, label, true)
            }
            // Cell writes don't send the bulk selection token.
            const updated = {
                ...row,
                selected: record.selected,
                selectable: row.selectable ?? record.selectable,
            }
            const index = columns.findIndex(({ name }) => name === column)
            const removed =
                row.cells[index].hidden ||
                row.cells[index].type !== record.cells[index].type
            replace(updated, removed ? label : undefined, result?.reload)
            if (!removed) setLast({ record: updated, column })
        } catch (failure) {
            if (controller.signal.aborted) return
            const uncertain =
                !(failure instanceof MethodError) || unconfirmed(failure)
            const stale = needsRefresh(failure)
            let error
            if (uncertain) {
                error = t('filament-tables::table.columns.editable.failure')
            } else if (
                stale &&
                !failure.csrfTokenMismatch &&
                failure.status !== 401
            ) {
                error = t('filament-tables::table.columns.editable.unavailable')
            } else {
                error =
                    Object.values(failure.errors ?? {})
                        .flat()
                        .join(' ') || failureMessage(failure, t)
            }
            setLast({
                record,
                column,
                error,
                requiresRefresh: uncertain || stale,
            })
        } finally {
            if (request.current === controller) request.current = null
            release()
        }
    }

    function searchOptions<Result>(
        column: string,
        search: Record<string, unknown>,
        signal: AbortSignal,
    ) {
        return call<Result>(
            'searchTableColumnOptions',
            { ...selection, key: record.key, column, arguments: search },
            signal,
        )
    }

    return { busy: edit?.pending !== undefined, edit, save, searchOptions }
}

export interface ControlProps {
    className: string
    'aria-label': string
    'aria-busy'?: boolean
    'aria-disabled'?: boolean
    'aria-invalid'?: boolean
    'aria-describedby'?: string
    disabled: boolean
    readOnly: boolean
}

export function EditableColumn<Value extends FormValue>({
    state,
    disabled: columnDisabled,
    tooltip,
    extraAttributes,
    extraInputAttributes,
    className,
    inputClass,
    children,
}: EditableColumnProps & {
    className: string
    inputClass: string
    state: Value
    children: (
        props: ControlProps,
        value: Value,
        save: (value: Value) => void,
    ) => ReactElement
}) {
    const cell = useContext(CellContext)
    const embedded = useContext(EmbeddedSchemaContext)
    const operation = useContext(OperationScopeContext)
    const t = useTranslations()
    const id = useId()
    const edit = cell?.edit?.column === cell?.name ? cell?.edit : undefined
    const error = edit?.error
    const saving = edit?.pending !== undefined
    const feedback =
        error ||
        (saving
            ? t('filament-tables::table.columns.editable.saving')
            : edit
              ? t('filament-tables::table.columns.editable.saved')
              : '')
    const [open, setOpen] = useFeedbackTooltip(feedback)

    if (!cell) return null
    const { label, name, save } = cell
    const disabled = columnDisabled || embedded !== null || !!operation.disabled
    const locked = cell.edit?.requiresRefresh
    const busy = cell.busy || !!operation.busy
    function commit(value: Value) {
        if (!busy && !disabled && !locked) void save(name, value, label)
    }

    const input = children(
        withInputAttributes(extraInputAttributes, {
            className: `${inputClass} ${error ? 'fi-invalid' : 'fi-valid'}`,
            'aria-label': label,
            'aria-busy': saving || undefined,
            'aria-disabled': locked || undefined,
            'aria-invalid': !!error || undefined,
            'aria-describedby': error ? id : undefined,
            disabled,
            readOnly: busy || !!locked,
        }),
        saving ? (edit.pending as Value) : state,
        commit,
    )

    return (
        <div
            {...withAttributes(extraAttributes, {
                className: `fi-ta-editable ${className}`,
            })}
        >
            {withTooltip(input, feedback || tooltip, {
                type: 'description',
                side: 'inline-end',
                closeOnPress: false,
                open: open && !!(feedback || tooltip),
                onOpenChange: setOpen,
            })}
            <span
                className="fi-sr-only"
                role="status"
                aria-atomic="true"
                id={id}
            >
                {feedback}
            </span>
        </div>
    )
}
