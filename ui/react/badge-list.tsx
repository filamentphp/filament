import type { Reorder, ReorderDraft } from '@ui-sdk/core'
import {
    createParts,
    mergeProps,
    usePart,
    usePrimitive,
} from '@ui-sdk/react/primitive'
import { useLayoutEffect, useRef } from 'react'

import { reorderList } from '../core/reorder-list'
import { badgeColors } from './badge'
import { useColor } from './colors'
import { Icon } from './icon'
import { ReorderAnimation, reorderHandle } from './reorder-list'
import { useTranslations } from './translations'

const { Item } = createParts(reorderList, { root: 'div', item: 'span' })

export interface BadgeListProps {
    /** The badges in order, each a unique value. */
    values: string[]
    /** Each badge's text, which also names it while it moves. */
    label: (value: string) => string
    color?: string
    className?: string
    /** Lets the pointer and keyboard reorder the badges by their labels. */
    reorderable: boolean
    /** While a badge can move: its title, the instructions screen readers read with it, and its name with its position. */
    reorderText?: {
        drag: string
        instructions: string
        position: (label: string, position: number, count: number) => string
    }
    onReorder: (order: string[]) => void
    /** The remove button's accessible name. Without `onRemove`, badges have no remove button. */
    removeLabel?: (value: string) => string
    onRemove?: (value: string) => void
}

/** Removable badges that the pointer or keyboard can put in order, such as tags or chosen options. */
export function BadgeList({
    values,
    label,
    color,
    className,
    reorderable,
    reorderText,
    onReorder,
    removeLabel,
    onRemove,
}: BadgeListProps) {
    const t = useTranslations()
    const elements = useRef(new Map<string, HTMLElement>())
    const list = usePrimitive(reorderList, {
        value: values,
        grid: true,
        translate: t,
        labelFor: (value) =>
            values.includes(value) ? label(value) : undefined,
        onValueChange: onReorder,
    })
    const reorder = list.api
    const membership = values.toSorted().join('\n')
    useLayoutEffect(
        () => () => reorder.cancel(),
        [reorder, membership, reorderable],
    )

    return usePart(
        list,
        'root',
        {},
        {
            className: ['fi-badge-list', className].filter(Boolean).join(' '),
            children: ({ order, moving }) => {
                const shown =
                    order.length === values.length &&
                    order.every((value) => values.includes(value))
                        ? order
                        : values
                return (
                    <>
                        {shown.map((value, index) => (
                            <ListBadge
                                key={value}
                                value={value}
                                label={label(value)}
                                position={reorderText?.position(
                                    label(value),
                                    index + 1,
                                    shown.length,
                                )}
                                color={color}
                                reorder={reorderable ? reorder : null}
                                reorderText={reorderText}
                                moving={moving}
                                elements={elements.current}
                                removeLabel={removeLabel?.(value)}
                                onRemove={onRemove}
                            />
                        ))}
                        <ReorderAnimation
                            elements={elements.current}
                            order={shown}
                        />
                    </>
                )
            },
        },
        'div',
    )
}

function ListBadge({
    value,
    label,
    position,
    color,
    reorder,
    reorderText,
    moving,
    elements,
    removeLabel,
    onRemove,
}: {
    value: string
    label: string
    position?: string
    color?: string
    reorder: Reorder | null
    reorderText?: { drag: string; instructions: string }
    moving: ReorderDraft | null
    elements: Map<string, HTMLElement>
    removeLabel?: string
    onRemove?: (value: string) => void
}) {
    const colorReference = useColor(color ?? 'gray', badgeColors)
    const track = (element: HTMLElement | null) => {
        if (element) elements.set(value, element)
        else elements.delete(value)
    }
    const handle = reorder && reorderHandle(reorder, moving, value, false)

    return (
        <Item
            value={value}
            {...mergeProps({ ref: colorReference }, { ref: track })}
            className={['fi-badge', handle && 'fi-reorderable']
                .filter(Boolean)
                .join(' ')}
        >
            <span
                className="fi-badge-label"
                {...(handle && {
                    ...handle,
                    role: 'button',
                    tabIndex: 0,
                    'aria-label': position ?? label,
                    title: reorderText?.drag,
                    'aria-description': reorderText?.instructions,
                })}
            >
                {label}
            </span>
            {onRemove && (
                <button
                    type="button"
                    className="fi-badge-delete-btn"
                    aria-label={removeLabel}
                    onClick={() => onRemove(value)}
                >
                    <Icon alias="badge.delete-button" size="sm" />
                </button>
            )}
        </Item>
    )
}
