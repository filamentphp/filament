import { useContext } from 'react'

import type { ImageColumnProps } from '../core/contract'
import { CellPlaceholder } from './cell-placeholder'
import { CellContext } from './editable-column'
import { ImageValues } from './image-values'
import { useTranslations } from './translations'

/** Displays a cell's images, with the image entry's appearance. */
export function ImageColumn({
    items,
    placeholder,
    emptyTooltip,
    imageWidth,
    imageHeight,
    circular = false,
    square = false,
    stacked = false,
    wrap = false,
    limitedRemainingCount,
    limitedRemainingTextTooltip,
}: ImageColumnProps) {
    const t = useTranslations()
    const cell = useContext(CellContext)

    // The count of hidden images still shows when none of the shown ones could load.
    if (items.length === 0 && !limitedRemainingCount) {
        return (
            <CellPlaceholder
                className="fi-ta-image"
                placeholder={placeholder}
                emptyTooltip={emptyTooltip}
            />
        )
    }

    return (
        <ImageValues
            hook="ta"
            items={items}
            label={cell?.label}
            imageWidth={imageWidth}
            imageHeight={imageHeight}
            circular={circular}
            square={square}
            stacked={stacked}
            wrap={wrap}
            limitedRemainingCount={limitedRemainingCount}
            limitedRemainingTextTooltip={limitedRemainingTextTooltip}
            remainingLabel={t(
                'filament-tables::table.columns.image.remaining_images',
                { count: limitedRemainingCount ?? 0 },
            )}
            // A table can show many images, so each one loads as it scrolls into view.
            lazy
            phrasing={cell?.target}
            onActivate={cell?.activateRow}
        />
    )
}
