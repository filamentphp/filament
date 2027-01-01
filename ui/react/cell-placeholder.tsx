import { type MouseEvent, useContext } from 'react'

import { CellContext } from './editable-column'
import { withTooltip } from './tooltip'

/** An empty cell's placeholder, inside its column's wrapper, which raises it above the row's link while it has a tooltip. */
export function CellPlaceholder({
    className,
    placeholder,
    emptyTooltip,
}: {
    className: string
    placeholder?: string | null
    emptyTooltip?: string | null
}) {
    const cell = useContext(CellContext)

    if (!placeholder?.trim()) return null
    // Inside the cell's own link or action, the placeholder can't show a tooltip.
    const tooltip = cell?.target ? null : emptyTooltip?.trim() || null
    const activateRow = cell?.activateRow

    return (
        <span className={className}>
            {withTooltip(
                <span
                    className="fi-ta-placeholder"
                    tabIndex={tooltip ? 0 : undefined}
                    onClick={
                        tooltip && activateRow
                            ? (event: MouseEvent<HTMLElement>) =>
                                  activateRow(event.currentTarget)
                            : undefined
                    }
                >
                    {placeholder}
                </span>,
                tooltip,
            )}
        </span>
    )
}
