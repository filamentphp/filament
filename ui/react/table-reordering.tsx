import type { Reorder, ReorderDraft } from '@ui-sdk/core'
import {
    createMenuController,
    Menu,
    MenuContent,
    MenuTrigger,
} from '@ui-sdk/react/menu'
import { createParts, usePart, usePrimitive } from '@ui-sdk/react/primitive'
import {
    type ComponentProps,
    type ReactNode,
    useCallback,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

import type { SchemaComponent, TableProps } from '../core/contract'
import { reorderList } from '../core/reorder-list'
import { ButtonScope } from './action'
import { DropdownItem } from './dropdown'
import { Icon } from './icon'
import { LoadingIndicator } from './loading-indicator'
import { ReorderAnimation, reorderHandle } from './reorder-list'
import { Schema } from './schema'
import { useRecordRowProps } from './table-record-row'
import { useTranslations } from './translations'

export function ReorderRecordsTrigger({
    componentKey,
    action,
    busy,
    toggle,
}: {
    componentKey: string
    action: SchemaComponent
    busy: boolean
    toggle: () => void
}) {
    const prefix = `${componentKey}.`
    const trigger = action.key?.startsWith(prefix)
        ? action
        : { ...action, key: prefix + (action.key ?? 'reorderRecords') }
    const { props } = trigger

    return (
        <ButtonScope
            value={{
                onPress: toggle,
                busy,
                className: 'fi-ta-reorder-records-trigger',
                tooltip:
                    'trigger' in props &&
                    props.trigger === 'iconButton' &&
                    !props.tooltip &&
                    typeof props.label === 'string'
                        ? props.label
                        : undefined,
            }}
        >
            <Schema schema={[trigger]} unwrapped />
        </ButtonScope>
    )
}

export function ReorderingIndicator({ saving }: { saving: boolean }) {
    const t = useTranslations()

    return (
        <div className="fi-ta-reorder-indicator" role="status">
            {saving && <LoadingIndicator aria-hidden />}
            <bdi>
                {t(
                    saving
                        ? 'filament-tables::table.reordering.saving'
                        : 'filament-tables::table.reorder_indicator',
                )}
            </bdi>
        </div>
    )
}

const { Item: SortableRow } = createParts(reorderList, {
    root: 'tbody',
    item: 'tr',
})

function RecordSortableRow({
    record,
    striped,
    elements,
    ...props
}: ComponentProps<typeof SortableRow> & {
    record: TableProps['records'][number]
    striped: boolean
    elements: Map<string, HTMLElement>
    className: string
    value: string
}) {
    const { value } = props
    // A stable ref keeps the row's color subscription across reorder renders.
    const ref = useCallback(
        (element: HTMLElement | null) => {
            if (!element) return
            elements.set(value, element)
            return () => {
                elements.delete(value)
            }
        },
        [elements, value],
    )
    const withRowProps = useRecordRowProps(record, striped, ref)

    return <SortableRow {...withRowProps(props)} />
}

function ReorderHandle({
    recordKey,
    label,
    index,
    count,
    disabled,
    reorder,
    moving,
    pickUp,
}: {
    recordKey: string
    label: string
    index: number
    count: number
    disabled: boolean
    reorder: Reorder
    moving: ReorderDraft | null
    pickUp: () => void
}) {
    const t = useTranslations()
    const [menu] = useState(() => createMenuController())
    const dragged = useRef(false)
    const handle = reorderHandle(reorder, moving, recordKey, disabled, pickUp)
    const position = t('filament-tables::table.reordering.position', {
        label,
        position: index + 1,
        count,
    })

    useLayoutEffect(() => {
        if (moving?.pointer && moving.key === recordKey) dragged.current = true
    }, [moving, recordKey])

    return (
        <Menu controller={menu}>
            <MenuTrigger
                className="fi-ta-reorder-handle fi-icon-btn"
                aria-label={t(
                    'filament-tables::table.actions.reorder_record.label',
                    { key: label },
                )}
                aria-description={`${position} ${t('filament-tables::table.reordering.instructions')}`}
                disabled={disabled}
                focusableWhenDisabled
                onBlur={handle.onBlur}
                onKeyDown={handle.onKeyDown}
                onPointerDown={(event) => {
                    dragged.current = false
                    handle.onPointerDown?.(event)
                    // Wait for a click: a press on the handle can still become a drag.
                    event.preventDefault()
                }}
                onClick={(event) => {
                    event.preventDefault()
                    if (disabled || moving || (event.detail && dragged.current))
                        return
                    if (menu.isOpen()) menu.close()
                    else
                        void menu.open({
                            focus: event.detail ? 'popup' : 'first',
                        })
                }}
            >
                <Icon alias="tables::reorder.handle" />
            </MenuTrigger>
            <MenuContent
                className="fi-dropdown-panel fi-action-group-menu"
                sideOffset={4}
            >
                {[-1, 1].map((offset) => (
                    <DropdownItem
                        key={offset}
                        disabled={
                            disabled ||
                            !!moving ||
                            index + offset < 0 ||
                            index + offset >= count
                        }
                        onClick={() => {
                            pickUp()
                            reorder.move(recordKey, index + offset)
                        }}
                    >
                        {t(
                            offset < 0
                                ? 'filament-tables::table.actions.move_record_up.label'
                                : 'filament-tables::table.actions.move_record_down.label',
                            { label },
                        )}
                    </DropdownItem>
                ))}
            </MenuContent>
        </Menu>
    )
}

export function ReorderableRows({
    table,
    label,
    stacked,
    savingOrder,
    busy,
    save,
    labelFor,
    renderRow,
}: {
    table: TableProps
    label: string
    stacked: boolean
    savingOrder?: string[]
    busy: boolean
    save: (order: string[], key: string) => void
    labelFor: (record: TableProps['records'][number]) => string
    renderRow: (record: TableProps['records'][number]) => ReactNode
}) {
    const t = useTranslations()
    const elements = useRef(new Map<string, HTMLElement>()).current
    const pickedUp = useRef('')
    const isList = stacked || table.hasColumnsLayout
    const Cell = table.hasColumnsLayout ? 'div' : 'td'
    const records = new Map(table.records.map((record) => [record.key, record]))
    const disabled = busy || !table.reorderToken || records.size < 2
    const list = usePrimitive(reorderList, {
        value: savingOrder ?? [...records.keys()],
        grid: false,
        translate: t,
        labelFor: (key) => {
            const record = records.get(key)
            return record ? labelFor(record) : key
        },
        onValueChange: (order) => save(order, pickedUp.current),
    })
    const reorder = list.api
    // Saving disables the handles, but cancelling the settling draft would replace the drop announcement.
    const interrupted = disabled && !savingOrder
    useLayoutEffect(() => () => reorder.cancel(), [reorder, table, interrupted])

    return usePart(
        list,
        'root',
        {},
        {
            className: isList
                ? 'fi-ta-content fi-ta-table-reordering'
                : 'fi-ta-records fi-ta-table-reordering',
            role: stacked ? 'list' : undefined,
            'aria-label': isList ? label : undefined,
            children: ({
                order,
                moving,
            }: {
                order: string[]
                moving: ReorderDraft | null
            }) => (
                <>
                    {order.map((key, index) => {
                        const record = records.get(key)
                        if (!record) return null
                        const pickUp = () => {
                            pickedUp.current = key
                            if (isList) return
                            // The SDK clones the row outside the table. Keep the preview's cells aligned.
                            const row = elements.get(key)
                            if (!row) return
                            row.style.gridTemplateColumns = Array.from(
                                row.children,
                                (cell) =>
                                    `${cell.getBoundingClientRect().width}px`,
                            ).join(' ')
                        }

                        return (
                            <RecordSortableRow
                                key={key}
                                record={record}
                                striped={
                                    !!table.striped &&
                                    !table.hasColumnsLayout &&
                                    index % 2 === 1
                                }
                                value={key}
                                render={
                                    table.hasColumnsLayout ? <li /> : undefined
                                }
                                role={stacked ? 'listitem' : undefined}
                                className={
                                    isList ? 'fi-ta-record' : 'fi-ta-row'
                                }
                                elements={elements}
                            >
                                <Cell
                                    role={stacked ? 'presentation' : undefined}
                                    className="fi-ta-cell fi-ta-selection-cell"
                                >
                                    <ReorderHandle
                                        recordKey={key}
                                        label={labelFor(record)}
                                        index={index}
                                        count={order.length}
                                        disabled={disabled}
                                        reorder={reorder}
                                        moving={moving}
                                        pickUp={pickUp}
                                    />
                                </Cell>
                                {renderRow(record)}
                            </RecordSortableRow>
                        )
                    })}
                    <ReorderAnimation elements={elements} order={order} />
                </>
            ),
        },
        table.hasColumnsLayout ? 'ul' : 'tbody',
    )
}
