import type { ImageEntryProps } from '../../core/contract'
import { ImageValues } from '../image-values'
import { useTranslations } from '../translations'
import {
    EntryLayout,
    EntryPlaceholder,
    type EntryComponentProps,
} from './entry'

export function ImageEntry(props: EntryComponentProps & ImageEntryProps) {
    const t = useTranslations()
    const {
        items,
        label,
        placeholder,
        emptyTooltip,
        url,
        openUrlInNewTab,
        imageWidth,
        imageHeight,
        circular,
        square,
        stacked,
        wrap,
        limitedRemainingCount,
        limitedRemainingTextTooltip,
        slots,
    } = props

    if (!items.length) {
        return (
            <EntryLayout
                {...props}
                value={
                    <EntryPlaceholder
                        placeholder={placeholder}
                        tooltip={emptyTooltip}
                        url={url}
                        openUrlInNewTab={openUrlInNewTab}
                    />
                }
            />
        )
    }

    return (
        <EntryLayout
            {...props}
            value={
                <ImageValues
                    hook="in"
                    items={items}
                    label={label}
                    imageWidth={imageWidth}
                    imageHeight={imageHeight}
                    circular={circular}
                    square={square}
                    stacked={stacked}
                    wrap={wrap}
                    limitedRemainingCount={limitedRemainingCount}
                    limitedRemainingTextTooltip={limitedRemainingTextTooltip}
                    remainingLabel={t(
                        'filament-infolists::components.entries.image.remaining_images',
                        { count: limitedRemainingCount ?? 0 },
                    )}
                    openUrlInNewTab={openUrlInNewTab}
                    action={slots?.action}
                />
            }
        />
    )
}
