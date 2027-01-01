import type { CSSProperties, MouseEvent, ReactNode } from 'react'

import type { ExtraAttributes } from '../core/contract'
import { navigationUrl } from './action-effects'
import { controlledImageAttributes, isImageSource } from './image'
import { EntryValue } from './infolists/entry'
import { withAttributes } from './input-attributes'
import { withTooltip } from './tooltip'

/** One image the server resolved. */
export interface ImageValue {
    src: string
    alt: string
    tooltip?: string | null
    url?: string | null
    extraImgAttributes?: ExtraAttributes
}

/** Displays images, optionally stacked and followed by a count of the ones a limit hides, as an image entry or image column does. */
export function ImageValues({
    hook,
    items,
    label,
    imageWidth,
    imageHeight,
    circular = false,
    square = false,
    stacked = false,
    wrap,
    limitedRemainingCount,
    limitedRemainingTextTooltip,
    remainingLabel,
    lazy = false,
    openUrlInNewTab = false,
    action,
    phrasing = false,
    onActivate,
}: {
    /** Classic's hook prefix: `in` for an infolist entry, `ta` for a table column. */
    hook: 'in' | 'ta'
    items: ImageValue[]
    /** Names a linked image that has no alt text or tooltip. */
    label?: string | null
    imageWidth?: number | string | null
    imageHeight?: number | string | null
    circular?: boolean
    square?: boolean
    stacked?: boolean
    wrap: boolean
    limitedRemainingCount?: number
    limitedRemainingTextTooltip?: string | null
    /** The translated accessible name of the `+N` count. */
    remainingLabel: string
    /** Loads images as they scroll into view, unless `extraImgAttributes` sets `loading`. */
    lazy?: boolean
    openUrlInNewTab?: boolean
    /** The entry's `action` slot, which renders its own button around each image. */
    action?: ReactNode
    /** Inside a link or button, which can't hold a block or a focusable tooltip. */
    phrasing?: boolean
    /** Called when the user clicks an image whose tooltip raises it above an enclosing target. */
    onActivate?: (trigger: HTMLElement) => void
}) {
    const Block = phrasing ? 'span' : 'div'
    const size: CSSProperties = {
        width: imageWidth ?? undefined,
        height: imageHeight ?? undefined,
    }

    // A focusable tooltip trigger sits above an enclosing target, so clicking it activates that target itself.
    const activatable = (node: ReactNode, key: number | string) =>
        onActivate ? (
            <span
                key={key}
                className={`fi-${hook}-image-item`}
                onClick={(event: MouseEvent<HTMLElement>) =>
                    onActivate(event.currentTarget)
                }
            >
                {node}
            </span>
        ) : (
            node
        )

    // Inside an enclosing link or button, the label names it when no image has alt text or a tooltip.
    const unnamed =
        phrasing &&
        items.every((item) => !item.alt.trim() && !item.tooltip?.trim())

    const images = items.map((item, index) => {
        const linked =
            navigationUrl(item.url) !== null ||
            !!action ||
            (unnamed && index === 0)
        const described = item.tooltip?.trim() ? item.tooltip : null
        // A tooltip needs a focusable trigger, so it can't show inside a link or button.
        const tooltip = phrasing ? null : described
        // An image without alt text is named by its tooltip, or by the label when it's a link or button, which
        // needs a name.
        const alt = item.alt.trim()
            ? item.alt
            : (described ?? (linked ? (label ?? '') : ''))
        const image = (
            <img
                {...withAttributes(
                    item.extraImgAttributes,
                    {
                        src: isImageSource(item.src) ? item.src : undefined,
                        alt,
                        'aria-hidden': alt ? undefined : true,
                        ...(lazy &&
                        item.extraImgAttributes?.loading === undefined
                            ? { loading: 'lazy' as const }
                            : {}),
                        style: size,
                    },
                    controlledImageAttributes,
                )}
            />
        )
        const value = (
            <EntryValue
                key={index}
                content={image}
                url={item.url ?? null}
                openUrlInNewTab={openUrlInNewTab}
                tooltip={tooltip}
                // A tooltip that repeats a link's alt text names the link, rather than describing it again.
                tooltipType={
                    linked && tooltip?.trim() === alt.trim()
                        ? 'label'
                        : 'description'
                }
                action={action}
            />
        )

        return tooltip ? activatable(value, index) : value
    })

    const remainingTooltip = phrasing
        ? null
        : limitedRemainingTextTooltip?.trim()
          ? limitedRemainingTextTooltip
          : null
    const remaining = limitedRemainingCount ? (
        <span
            role="img"
            aria-label={remainingLabel}
            tabIndex={remainingTooltip ? 0 : undefined}
            className={`fi-${hook}-image-limited-remaining-text`}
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
        <Block
            className={[
                `fi-${hook}-image`,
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
                (remainingTooltip
                    ? activatable(
                          withTooltip(remaining, remainingTooltip, {
                              type: 'description',
                          }),
                          'remaining',
                      )
                    : remaining)}
        </Block>
    )
}
