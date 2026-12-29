import { Button as ButtonRoot } from '@ui-sdk/react/button'
import { Checkbox } from '@ui-sdk/react/checkbox'
import {
    Popover,
    PopoverContent,
    PopoverTitle,
    PopoverTrigger,
} from '@ui-sdk/react/popover'
import { createParts, usePart, usePrimitive } from '@ui-sdk/react/primitive'
import { useLayoutEffect, useRef, useState } from 'react'

import type { HeadingLevel, TableProps } from '../core/contract'
import { reorderList } from '../core/reorder-list'
import { Button } from './button'
import { CheckboxMark } from './checkbox'
import { Icon } from './icon'
import { useTranslations } from './translations'

type Manager = NonNullable<TableProps['columnManager']>

export interface ColumnState {
    columns: { name: string; visible: boolean | null }[]
    reordered: boolean
}

const { Item } = createParts(reorderList, { root: 'div', item: 'div' })

// Only a table without session storage carries its arrangement on ordinary reads.
export function columnState(manager?: Manager): ColumnState | undefined {
    if (!manager || manager.persists) return
    return {
        columns: manager.columns.map(({ name, toggleable, visible }) => ({
            name,
            visible: toggleable ? visible : null,
        })),
        reordered: manager.reordered,
    }
}

export function ColumnManager({
    manager,
    heading: Heading,
    loading,
    apply,
}: {
    manager: Manager
    heading: HeadingLevel | 'p'
    loading: boolean
    apply: (change: ColumnState | null) => Promise<boolean | undefined>
}) {
    const t = useTranslations()
    const [open, setOpen] = useState(false)
    const [draft, setDraft] = useState<ColumnState>()
    const [message, setMessage] = useState('')
    const { deferred, reorderable, columns } = manager
    const byName = new Map(columns.map((column) => [column.name, column]))
    const choices = new Map(
        draft?.columns.map(({ name, visible }) => [name, visible]),
    )
    const reordered = reorderable && (draft?.reordered ?? manager.reordered)
    const order =
        reordered && draft
            ? [...new Set([...choices.keys(), ...byName.keys()])].filter(
                  (name) => byName.has(name),
              )
            : [...byName.keys()]
    const toggleable = columns.some((column) => column.toggleable)
    const movable = reorderable && order.length > 1

    function visible(name: string) {
        const column = byName.get(name)!
        return !column.toggleable || (choices.get(name) ?? column.visible)
    }

    async function save(change: ColumnState | null) {
        const saved = await apply(change)
        if (saved || !deferred) setDraft(undefined)
        if (saved && deferred && change) setOpen(false)
        if (saved) setMessage('')
        return saved
    }

    function arrangement(names: string[], reordered: boolean) {
        return {
            columns: names.map((name) => ({
                name,
                visible: byName.get(name)!.toggleable ? visible(name) : null,
            })),
            reordered,
        }
    }

    async function change(names: string[], moved?: string) {
        if (loading) return
        const next = arrangement(names, !!moved || reordered)
        setDraft(next)
        if (!deferred && !(await save(next))) return
        if (moved) {
            setMessage(
                t(
                    deferred
                        ? 'filament-tables::table.column_manager.reordered_deferred'
                        : 'filament-tables::table.column_manager.reordered',
                    {
                        column: byName.get(moved)!.label,
                        position: names.indexOf(moved) + 1,
                        count: names.length,
                    },
                ),
            )
        }
    }

    function move(index: number, offset: number) {
        const names = [...order]
        const [name] = names.splice(index, 1)
        names.splice(index + offset, 0, name)
        void change(names, name)
    }

    const dragged = useRef<string>('')
    const list = usePrimitive(reorderList, {
        value: order,
        grid: false,
        translate: t,
        labelFor: (name) => byName.get(name)?.label,
        onValueChange: (names) => change(names, dragged.current),
    })
    const reorder = list.api
    useLayoutEffect(
        () => () => reorder.cancel(),
        [reorder, manager, open, loading],
    )

    const items = usePart(
        list,
        'root',
        {},
        {
            className: 'fi-ta-col-manager-items',
            children: ({ order }: { order: string[] }) =>
                order.map((name, index) => {
                    const column = byName.get(name)!
                    return (
                        <Item
                            key={name}
                            value={name}
                            className="fi-ta-col-manager-item"
                        >
                            <label className="fi-ta-col-manager-label">
                                {toggleable && (
                                    <Checkbox
                                        className="fi-checkbox-input"
                                        checked={visible(name)}
                                        disabled={!column.toggleable}
                                        readOnly={loading}
                                        onCheckedChange={(checked) => {
                                            choices.set(name, checked === true)
                                            void change(order)
                                        }}
                                    >
                                        <CheckboxMark />
                                    </Checkbox>
                                )}
                                <bdi>{column.label}</bdi>
                            </label>
                            {movable && (
                                <div className="fi-ta-col-manager-reorder-controls">
                                    {([-1, 1] as const).map((offset) => (
                                        <ButtonRoot
                                            key={offset}
                                            aria-label={t(
                                                offset < 0
                                                    ? 'filament-tables::table.column_manager.actions.move_up.label'
                                                    : 'filament-tables::table.column_manager.actions.move_down.label',
                                                { column: column.label },
                                            )}
                                            aria-description={t(
                                                'filament-tables::table.column_manager.position',
                                                {
                                                    position: index + 1,
                                                    count: order.length,
                                                },
                                            )}
                                            disabled={
                                                loading ||
                                                index + offset < 0 ||
                                                index + offset >= order.length
                                            }
                                            focusableWhenDisabled
                                            onClick={() => move(index, offset)}
                                        >
                                            <Icon
                                                alias={
                                                    offset < 0
                                                        ? 'tables::column-manager.move-up'
                                                        : 'tables::column-manager.move-down'
                                                }
                                                size="sm"
                                            />
                                        </ButtonRoot>
                                    ))}
                                    <span
                                        className="fi-ta-col-manager-reorder-handle fi-icon-btn"
                                        aria-hidden="true"
                                        onPointerDown={(event) => {
                                            if (loading) return
                                            dragged.current = name
                                            reorder.pointerdown(
                                                event.nativeEvent,
                                                name,
                                            )
                                        }}
                                    >
                                        <Icon
                                            alias="tables::reorder.handle"
                                            size="sm"
                                        />
                                    </span>
                                </div>
                            )}
                        </Item>
                    )
                }),
        },
        'div',
    )

    return (
        <Popover open={open} onOpenChange={setOpen}>
            <PopoverTrigger
                disabled={loading}
                focusableWhenDisabled
                render={<Button color="gray" />}
            >
                <Icon alias="tables::actions.column-manager" size="sm" />
                {t('filament-tables::table.actions.column_manager.label')}
            </PopoverTrigger>
            <PopoverContent
                className="fi-ta-col-manager-dropdown"
                align="end"
                sideOffset={8}
                collisionPadding={12}
            >
                <div className="fi-ta-col-manager">
                    <div className="fi-ta-col-manager-header">
                        <PopoverTitle
                            className="fi-ta-col-manager-heading"
                            render={<Heading />}
                        >
                            {t('filament-tables::table.column_manager.heading')}
                        </PopoverTitle>
                        <Button
                            className="fi-btn-link"
                            variant="outlined"
                            color="danger"
                            disabled={loading}
                            focusableWhenDisabled
                            onClick={() => save(null)}
                        >
                            {t(
                                'filament-tables::table.column_manager.actions.reset.label',
                            )}
                        </Button>
                    </div>
                    {items}
                    <span className="fi-ta-col-manager-status" role="status">
                        {message}
                    </span>
                    {deferred && (
                        <div className="fi-ta-col-manager-actions-ctn">
                            <Button
                                disabled={loading}
                                focusableWhenDisabled
                                onClick={() =>
                                    save(arrangement(order, reordered))
                                }
                            >
                                {t(
                                    'filament-tables::table.column_manager.actions.apply.label',
                                )}
                            </Button>
                        </div>
                    )}
                </div>
            </PopoverContent>
        </Popover>
    )
}
