import { Button as ButtonRoot } from '@ui-sdk/react/button'
import { Checkbox } from '@ui-sdk/react/checkbox'
import {
    Popover,
    PopoverContent,
    PopoverTitle,
    PopoverTrigger,
} from '@ui-sdk/react/popover'
import { createParts, usePart, usePrimitive } from '@ui-sdk/react/primitive'
import {
    type ReactNode,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
} from 'react'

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

/** A reorderable list of keyed items, each rendered by `children`. */
function ReorderItems({
    className,
    value,
    labelFor,
    onChange,
    reset,
    children,
}: {
    className: string
    value: string[]
    labelFor: (key: string) => string | undefined
    onChange: (order: string[], moved: string) => void
    /** Cancels a drag in progress whenever it changes. */
    reset: object
    children: (
        key: string,
        index: number,
        count: number,
        drag: (event: PointerEvent) => void,
    ) => ReactNode
}) {
    const t = useTranslations()
    const dragged = useRef('')
    const list = usePrimitive(reorderList, {
        value,
        grid: false,
        translate: t,
        labelFor,
        onValueChange: (order) => onChange(order, dragged.current),
    })
    const reorder = list.api
    useLayoutEffect(() => () => reorder.cancel(), [reorder, reset])

    return usePart(
        list,
        'root',
        {},
        {
            className,
            children: ({ order }: { order: string[] }) =>
                order.map((key, index) =>
                    children(key, index, order.length, (event) => {
                        dragged.current = key
                        reorder.pointerdown(event, key)
                    }),
                ),
        },
        'div',
    )
}

export function ColumnManager({
    manager,
    groups,
    heading: Heading,
    loading,
    apply,
}: {
    manager: Manager
    groups?: TableProps['columnGroups']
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

    async function change(
        names: string[],
        moved?: {
            label: string
            position: number
            count: number
            group?: string
        },
    ) {
        if (loading) return
        const next = arrangement(names, !!moved || reordered)
        setDraft(next)
        if (!deferred && !(await save(next))) return
        if (moved) {
            setMessage(
                t(
                    moved.group === undefined
                        ? deferred
                            ? 'filament-tables::table.column_manager.reordered_deferred'
                            : 'filament-tables::table.column_manager.reordered'
                        : deferred
                          ? 'filament-tables::table.column_manager.reordered_in_group_deferred'
                          : 'filament-tables::table.column_manager.reordered_in_group',
                    {
                        column: moved.label,
                        position: moved.position,
                        count: moved.count,
                        group: moved.group ?? '',
                    },
                ),
            )
        }
    }

    // A group moves as one item, and its columns move only within it.
    const unitOf = (name: string) => {
        const group = byName.get(name)!.group
        return group === undefined ? name : `\0${group}`
    }
    const units = [...new Set(order.map(unitOf))]
    const membersOf = (unit: string) =>
        order.filter((name) => unitOf(name) === unit)
    const unitLabel = (unit: string) =>
        unit.startsWith('\0')
            ? (groups?.[Number(unit.slice(1))]?.label ?? '')
            : (byName.get(unit)?.label ?? '')
    const reset = useMemo(() => ({}), [manager, open, loading])

    function moveUnits(next: string[], unit: string) {
        void change(next.flatMap(membersOf), {
            label: unitLabel(unit),
            position: next.indexOf(unit) + 1,
            count: next.length,
        })
    }

    function moveMembers(unit: string, next: string[], name: string) {
        void change(
            units.flatMap((other) =>
                other === unit ? next : membersOf(other),
            ),
            {
                label: byName.get(name)!.label,
                position: next.indexOf(name) + 1,
                count: next.length,
                group: unitLabel(unit),
            },
        )
    }

    function setVisible(names: string[], checked: boolean) {
        for (const name of names)
            if (byName.get(name)!.toggleable) choices.set(name, checked)
        void change(order)
    }

    function controls(
        label: string,
        index: number,
        count: number,
        move: (offset: number) => void,
        drag: (event: PointerEvent) => void,
        group?: string,
    ) {
        return (
            <div className="fi-ta-col-manager-reorder-controls">
                {([-1, 1] as const).map((offset) => (
                    <ButtonRoot
                        key={offset}
                        aria-label={t(
                            offset < 0
                                ? 'filament-tables::table.column_manager.actions.move_up.label'
                                : 'filament-tables::table.column_manager.actions.move_down.label',
                            { column: label },
                        )}
                        aria-description={t(
                            group === undefined
                                ? 'filament-tables::table.column_manager.position'
                                : 'filament-tables::table.column_manager.position_in_group',
                            { position: index + 1, count, group: group ?? '' },
                        )}
                        disabled={
                            loading ||
                            index + offset < 0 ||
                            index + offset >= count
                        }
                        focusableWhenDisabled
                        onClick={() => move(offset)}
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
                        event.stopPropagation()
                        drag(event.nativeEvent)
                    }}
                >
                    <Icon alias="tables::reorder.handle" size="sm" />
                </span>
            </div>
        )
    }

    function checkboxLabel(
        label: string,
        names: string[],
        className = 'fi-ta-col-manager-label',
    ) {
        const shown = names.filter(visible).length
        return (
            <label className={className}>
                {toggleable && (
                    <Checkbox
                        className="fi-checkbox-input"
                        checked={
                            shown === names.length
                                ? true
                                : shown
                                  ? 'indeterminate'
                                  : false
                        }
                        disabled={
                            !names.some((name) => byName.get(name)!.toggleable)
                        }
                        readOnly={loading}
                        onCheckedChange={(checked) =>
                            setVisible(names, checked === true)
                        }
                    >
                        <CheckboxMark />
                    </Checkbox>
                )}
                <bdi>{label}</bdi>
            </label>
        )
    }

    const items = (
        <ReorderItems
            className="fi-ta-col-manager-items"
            value={units}
            labelFor={unitLabel}
            onChange={moveUnits}
            reset={reset}
        >
            {(unit, index, count, drag) => {
                const members = membersOf(unit)
                const grouped = unit.startsWith('\0')
                const move = (offset: number) => {
                    const next = [...units]
                    next.splice(index, 1)
                    next.splice(index + offset, 0, unit)
                    moveUnits(next, unit)
                }
                return (
                    <Item
                        key={unit}
                        value={unit}
                        className={
                            grouped
                                ? 'fi-ta-col-manager-item fi-ta-col-manager-group'
                                : 'fi-ta-col-manager-item'
                        }
                    >
                        {grouped ? (
                            <>
                                <div className="fi-ta-col-manager-group-header">
                                    {checkboxLabel(
                                        unitLabel(unit),
                                        members,
                                        'fi-ta-col-manager-label fi-ta-col-manager-group-label',
                                    )}
                                    {movable &&
                                        units.length > 1 &&
                                        controls(
                                            unitLabel(unit),
                                            index,
                                            count,
                                            move,
                                            drag,
                                        )}
                                </div>
                                <ReorderItems
                                    className="fi-ta-col-manager-group-items"
                                    value={members}
                                    labelFor={(name) => byName.get(name)?.label}
                                    onChange={(next, name) =>
                                        moveMembers(unit, next, name)
                                    }
                                    reset={reset}
                                >
                                    {(
                                        name,
                                        memberIndex,
                                        memberCount,
                                        dragMember,
                                    ) => (
                                        <Item
                                            key={name}
                                            value={name}
                                            className="fi-ta-col-manager-item"
                                        >
                                            {checkboxLabel(
                                                byName.get(name)!.label,
                                                [name],
                                            )}
                                            {movable &&
                                                memberCount > 1 &&
                                                controls(
                                                    byName.get(name)!.label,
                                                    memberIndex,
                                                    memberCount,
                                                    (offset) => {
                                                        const next = [
                                                            ...members,
                                                        ]
                                                        next.splice(
                                                            memberIndex,
                                                            1,
                                                        )
                                                        next.splice(
                                                            memberIndex +
                                                                offset,
                                                            0,
                                                            name,
                                                        )
                                                        moveMembers(
                                                            unit,
                                                            next,
                                                            name,
                                                        )
                                                    },
                                                    dragMember,
                                                    unitLabel(unit),
                                                )}
                                        </Item>
                                    )}
                                </ReorderItems>
                            </>
                        ) : (
                            <>
                                {checkboxLabel(unitLabel(unit), members)}
                                {movable &&
                                    units.length > 1 &&
                                    controls(
                                        unitLabel(unit),
                                        index,
                                        count,
                                        move,
                                        drag,
                                    )}
                            </>
                        )}
                    </Item>
                )
            }}
        </ReorderItems>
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
