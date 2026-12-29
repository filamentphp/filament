import {
    createContext,
    type ReactNode,
    useContext,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

import type { SchemaComponent, TableColumn } from '../core/contract'
import { Schema, useSchemaVisibility } from './schema'
import { renderKeys } from './schema-values'
import { useTranslations } from './translations'

const TableColumns = createContext<TableColumn[] | null>(null)
const TableWide = createContext(false)
const TableCell = createContext<HTMLElement | null>(null)

/** Provides the column headings to registered row renderers. */
export function RepeatableTable({
    label,
    columns,
    actions,
    children,
}: {
    label: string
    columns: TableColumn[]
    actions?: boolean
    children: ReactNode
}) {
    const t = useTranslations()
    const element = useRef<HTMLDivElement>(null)
    const [wide, setWide] = useState(false)
    // Matches the stylesheet's `fi-repeatable` container query.
    useLayoutEffect(() => {
        const table = element.current
        if (!table) return
        const measure = () =>
            setWide(
                table.clientWidth >=
                    36 *
                        parseFloat(
                            getComputedStyle(document.documentElement).fontSize,
                        ),
            )
        measure()
        const observer = new ResizeObserver(measure)
        observer.observe(table)
        return () => observer.disconnect()
    }, [])

    return (
        <div className="fi-repeatable-table" ref={element}>
            <table aria-label={label}>
                <thead>
                    <tr>
                        {columns.map((column, index) => (
                            <th
                                key={index}
                                scope="col"
                                data-alignment={column.alignment}
                                data-wrap={column.wrapHeader ? '' : undefined}
                                style={{ width: column.width ?? undefined }}
                            >
                                <span
                                    data-hidden={
                                        column.hiddenHeaderLabel
                                            ? ''
                                            : undefined
                                    }
                                    data-required={column.required || undefined}
                                >
                                    {column.label}
                                </span>
                            </th>
                        ))}
                        {actions && (
                            <th
                                scope="col"
                                className="fi-repeatable-table-actions"
                            >
                                <span data-hidden="">
                                    {t(
                                        'filament-forms::components.repeater.columns.actions.label',
                                    )}
                                </span>
                            </th>
                        )}
                    </tr>
                </thead>
                <tbody>
                    <TableWide.Provider value={wide}>
                        <TableColumns.Provider value={columns}>
                            {children}
                        </TableColumns.Provider>
                    </TableWide.Provider>
                </tbody>
            </table>
        </div>
    )
}

export function RepeatableItem({
    schema,
    rootHeadingLevel,
    children,
}: {
    schema: SchemaComponent[]
    rootHeadingLevel?: number
    children: ReactNode
}) {
    return useContext(TableColumns) ? (
        <tr>
            <RepeatableTableCells
                schema={schema}
                rootHeadingLevel={rootHeadingLevel}
            />
        </tr>
    ) : (
        children
    )
}

/** Keeps hidden cells in column order without passing the layout to nested lists. */
export function RepeatableTableCells({
    schema,
    rootHeadingLevel,
}: {
    schema: SchemaComponent[]
    rootHeadingLevel?: number
}) {
    const columns = useContext(TableColumns)
    const isVisible = useSchemaVisibility()
    const keys = renderKeys(schema)

    return schema.map((cell, index) => {
        const column = columns?.[index]

        return (
            <RepeatableTableCell
                key={keys[index]}
                verticalAlignment={column?.verticalAlignment}
            >
                {isVisible(cell) && (
                    <TableColumns.Provider value={null}>
                        {column && !column.hiddenHeaderLabel && (
                            <span
                                className="fi-repeatable-table-label"
                                aria-hidden="true"
                            >
                                {column.label}
                            </span>
                        )}
                        <Schema schema={[cell]} layout={{ rootHeadingLevel }} />
                    </TableColumns.Provider>
                )}
            </RepeatableTableCell>
        )
    })
}

function RepeatableTableCell({
    verticalAlignment,
    children,
}: {
    verticalAlignment?: TableColumn['verticalAlignment']
    children: ReactNode
}) {
    const wide = useContext(TableWide)
    const [cell, setCell] = useState<HTMLElement | null>(null)

    return (
        <td ref={setCell} data-vertical-alignment={verticalAlignment}>
            <TableCell.Provider value={wide ? cell : null}>
                {children}
            </TableCell.Provider>
        </td>
    )
}

/**
 * A wide table's column is often too narrow for an error message, so its
 * field shows its errors above the page, under the cell, while the cell is
 * hovered or focused. The message stays in the field, where the control's
 * `aria-describedby` points.
 */
export function TableCellErrors({ children }: { children: ReactNode }) {
    const cell = useContext(TableCell)
    const popover = useRef<HTMLDivElement>(null)

    useLayoutEffect(() => {
        const element = popover.current
        if (!cell || !element) return
        // Escape hides it until the cell is focused or hovered again (WCAG 1.4.13), wherever focus is, since hovering alone opens it.
        let dismissed = false
        let closing: number | undefined

        const place = () => {
            const anchor = cell.getBoundingClientRect()
            const box = element.getBoundingClientRect()
            const gap = 4
            const below = anchor.bottom + gap
            element.style.top = `${
                below + box.height > window.innerHeight &&
                anchor.top - gap - box.height >= 0
                    ? anchor.top - gap - box.height
                    : below
            }px`
            const start =
                getComputedStyle(cell).direction === 'rtl'
                    ? anchor.right - box.width
                    : anchor.left
            element.style.left = `${Math.max(
                gap,
                Math.min(
                    start,
                    document.documentElement.clientWidth - box.width - gap,
                ),
            )}px`
        }
        const show = () => {
            window.clearTimeout(closing)
            if (dismissed) return
            if (!element.matches(':popover-open')) element.showPopover()
            place()
        }
        const hide = () => {
            window.clearTimeout(closing)
            if (element.matches(':popover-open')) element.hidePopover()
        }
        // A short pause lets the pointer cross from the cell onto the message.
        const leave = () => {
            window.clearTimeout(closing)
            closing = window.setTimeout(() => {
                if (
                    !cell.matches(':focus-within, :hover') &&
                    !element.matches(':hover')
                )
                    hide()
            }, 150)
        }
        const focus = () => {
            dismissed = false
            show()
        }
        const enter = () => {
            if (!cell.matches(':focus-within')) dismissed = false
            show()
        }
        const escape = (event: KeyboardEvent) => {
            if (event.key !== 'Escape' || !element.matches(':popover-open'))
                return
            dismissed = true
            hide()
        }
        const reposition = () => {
            if (element.matches(':popover-open')) place()
        }

        cell.addEventListener('focusin', focus)
        cell.addEventListener('focusout', leave)
        cell.addEventListener('pointerenter', enter)
        cell.addEventListener('pointerleave', leave)
        document.addEventListener('keydown', escape)
        element.addEventListener('pointerenter', show)
        element.addEventListener('pointerleave', leave)
        window.addEventListener('scroll', reposition, true)
        window.addEventListener('resize', reposition)
        if (cell.matches(':focus-within, :hover')) show()

        return () => {
            cell.removeEventListener('focusin', focus)
            cell.removeEventListener('focusout', leave)
            cell.removeEventListener('pointerenter', enter)
            cell.removeEventListener('pointerleave', leave)
            document.removeEventListener('keydown', escape)
            element.removeEventListener('pointerenter', show)
            element.removeEventListener('pointerleave', leave)
            window.removeEventListener('scroll', reposition, true)
            window.removeEventListener('resize', reposition)
            hide()
        }
    }, [cell])

    return cell ? (
        <div
            ref={popover}
            popover="manual"
            className="fi-tooltip fi-repeatable-table-errors"
        >
            {children}
        </div>
    ) : (
        children
    )
}
