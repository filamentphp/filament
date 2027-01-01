import { useContext } from 'react'

import type { IconColumnProps } from '../core/contract'
import { CellContext } from './editable-column'
import { hasIcon } from './icon'
import { type IconValue, IconValues } from './icon-values'
import { useTranslations } from './translations'

/** Displays an icon for each of a cell's values, with the icon entry's appearance. */
export function IconColumn({
    items,
    placeholder,
    wrap = false,
    listWithLineBreaks = false,
}: IconColumnProps) {
    const t = useTranslations()
    const cell = useContext(CellContext)

    if (items.length === 0) {
        return placeholder?.trim() ? (
            <span className="fi-ta-placeholder">{placeholder}</span>
        ) : null
    }

    const icons = items.flatMap(
        ({ state, boolean, icon, color, size, tooltip }): IconValue[] => {
            const value = state ? 'true' : 'false'
            icon ??= boolean
                ? `tables::columns.icon-column.${value}`
                : undefined
            if (!hasIcon(icon)) return []

            return [
                {
                    icon,
                    color:
                        color ??
                        (boolean ? (state ? 'success' : 'danger') : 'gray'),
                    size: size ?? 'lg',
                    tooltip,
                    label: boolean
                        ? t(
                              `filament-tables::table.columns.icon.boolean.${value}`,
                          )
                        : String(state),
                },
            ]
        },
    )

    // A cell without icons leaves its link or action button empty, so it stays hidden.
    if (icons.length === 0) return null

    return (
        <IconValues
            hook="ta"
            items={icons}
            wrap={wrap}
            listWithLineBreaks={listWithLineBreaks}
            phrasing={cell?.target}
            onActivate={cell?.activateRow}
        />
    )
}
