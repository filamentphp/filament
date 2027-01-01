import { Fragment, type MouseEvent, type ReactNode } from 'react'
import type { Color, IconSize } from '../core/contract'
import { navigationUrl } from './action-effects'
import { EntryValue } from './infolists/entry'
import { SchemaIcon } from './schema-icon'

/** One icon with its defaults already applied. */
export interface IconValue {
    icon: string
    color: Color
    size: IconSize
    /** What the icon means, which names it for screen readers unless it has a tooltip. */
    label: string
    tooltip?: string | null
    url?: string | null
}

/** Displays one icon for each value, as an icon entry or icon column does. */
export function IconValues({
    hook,
    items,
    wrap,
    listWithLineBreaks,
    openUrlInNewTab = false,
    action,
    phrasing = false,
    onActivate,
}: {
    /** Classic's hook prefix: `in` for an infolist entry, `ta` for a table column. */
    hook: 'in' | 'ta'
    items: IconValue[]
    wrap: boolean
    listWithLineBreaks: boolean
    openUrlInNewTab?: boolean
    /** The entry's `action` slot, which renders its own button around each icon. */
    action?: ReactNode
    /** Inside a link or button, which can't hold a block or a focusable tooltip. */
    phrasing?: boolean
    /** Called when the user clicks an icon whose tooltip raises it above an enclosing target. */
    onActivate?: (trigger: HTMLElement) => void
}) {
    const Block = phrasing ? 'span' : 'div'

    return (
        <Block
            className={[
                `fi-${hook}-icon`,
                wrap && 'fi-wrapped',
                listWithLineBreaks && `fi-${hook}-icon-has-line-breaks`,
            ]
                .filter(Boolean)
                .join(' ')}
        >
            {items.map(({ icon, color, size, label, tooltip, url }, index) => {
                const linked = navigationUrl(url) !== null || !!action
                const described = tooltip?.trim()
                // A tooltip needs a focusable trigger, so it can't show inside a link or button.
                const shown = linked || phrasing ? null : described
                const content = (
                    <SchemaIcon
                        icon={icon}
                        color={color}
                        size={size}
                        tooltip={shown}
                        // As in Classic, a tooltip names the icon, or the link around it.
                        extraAttributes={
                            shown || (linked && described)
                                ? undefined
                                : { 'aria-label': described || label }
                        }
                    />
                )

                if (linked) {
                    return (
                        <EntryValue
                            key={index}
                            content={content}
                            url={url ?? null}
                            openUrlInNewTab={openUrlInNewTab}
                            tooltip={tooltip ?? null}
                            tooltipType="label"
                            action={action}
                        />
                    )
                }

                return shown && onActivate ? (
                    <span
                        key={index}
                        className={`fi-${hook}-icon-item`}
                        onClick={(event: MouseEvent<HTMLElement>) =>
                            onActivate(event.currentTarget)
                        }
                    >
                        {content}
                    </span>
                ) : (
                    <Fragment key={index}>{content}</Fragment>
                )
            })}
        </Block>
    )
}
