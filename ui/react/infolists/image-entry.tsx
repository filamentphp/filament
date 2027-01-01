import type { CSSProperties } from 'react'

import type { ImageEntryProps } from '../../core/contract'
import { navigationUrl } from '../action-effects'
import { controlledImageAttributes, isImageSource } from '../image'
import { withAttributes } from '../input-attributes'
import { withTooltip } from '../tooltip'
import { useTranslations } from '../translations'
import {
    EntryLayout,
    EntryPlaceholder,
    EntryValue,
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

    const size: CSSProperties = {
        width: imageWidth ?? undefined,
        height: imageHeight ?? undefined,
    }

    const images = items.map((item, index) => {
        const linked = navigationUrl(item.url) !== null || !!slots?.action
        const tooltip = item.tooltip?.trim() ? item.tooltip : null
        // An image without alt text is named by its tooltip, or by the entry's label when it's a link or button, which
        // needs a name.
        const alt = item.alt.trim()
            ? item.alt
            : (tooltip ?? (linked ? label : ''))
        const image = (
            <img
                {...withAttributes(
                    item.extraImgAttributes,
                    {
                        src: isImageSource(item.src) ? item.src : undefined,
                        alt,
                        'aria-hidden': alt ? undefined : true,
                        style: size,
                    },
                    controlledImageAttributes,
                )}
            />
        )

        return (
            <EntryValue
                key={index}
                content={image}
                url={item.url}
                openUrlInNewTab={openUrlInNewTab}
                tooltip={tooltip}
                // A tooltip that repeats a link's alt text names the link, rather than describing it again.
                tooltipType={
                    linked && tooltip?.trim() === alt.trim()
                        ? 'label'
                        : 'description'
                }
                action={slots?.action}
            />
        )
    })

    const remaining = limitedRemainingCount ? (
        <span
            role="img"
            aria-label={t(
                'filament-infolists::components.entries.image.remaining_images',
                { count: limitedRemainingCount },
            )}
            tabIndex={limitedRemainingTextTooltip?.trim() ? 0 : undefined}
            className="fi-in-image-limited-remaining-text"
            style={{
                height: imageHeight ?? undefined,
                width: (circular || square ? imageWidth : null) ?? undefined,
            }}
        >
            <span aria-hidden="true" dir="ltr">
                +{limitedRemainingCount}
            </span>
        </span>
    ) : null

    return (
        <EntryLayout
            {...props}
            value={
                <div
                    className={[
                        'fi-in-image',
                        wrap && 'fi-wrapped',
                        circular && 'fi-circular',
                        square && 'fi-square',
                        stacked && 'fi-stacked',
                    ]
                        .filter(Boolean)
                        .join(' ')}
                >
                    {images}
                    {remaining &&
                        withTooltip(remaining, limitedRemainingTextTooltip, {
                            type: 'description',
                        })}
                </div>
            }
        />
    )
}
