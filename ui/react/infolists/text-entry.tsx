import { useId, useState, type CSSProperties, type ReactNode } from 'react'

import type { TextEntryItem, TextEntryProps } from '../../core/contract'
import { Badge } from '../badge'
import { useClipboard } from '../clipboard'
import { useComponentColor } from '../colors'
import { Icon } from '../icon'
import { sanitizeRichContent } from '../rich-content'
import { textColors, textSizeClass } from '../text'
import { useTranslations } from '../translations'
import {
    EntryLayout,
    EntryPlaceholder,
    EntryValue,
    type EntryComponentProps,
} from './entry'

type TextEntryComponentProps = EntryComponentProps &
    Partial<Omit<TextEntryProps, keyof EntryComponentProps>>

/** Displays a labelled value, or a list of values, as text. */
export function TextEntry({
    state,
    placeholder,
    tooltip,
    emptyTooltip,
    url,
    openUrlInNewTab,
    items,
    color,
    icon,
    iconColor,
    iconPosition = 'before',
    badge = false,
    size,
    weight,
    fontFamily,
    lineClamp,
    wrap = true,
    html = false,
    richContent = false,
    markdown = false,
    prose = false,
    copyable = false,
    copyMessage,
    listWithLineBreaks = false,
    bulleted = false,
    limitList,
    moreListItemsCount,
    ...layout
}: TextEntryComponentProps) {
    const t = useTranslations()
    const [isExpanded, setExpanded] = useState(false)
    const { prefixActions, suffixActions, action, ...slots } =
        layout.slots ?? {}
    const listId = useId()
    // A server-built single value leaves its color, icon, link and tooltip to
    // the entry's props, which follow their expressions in the browser.
    const source: TextEntryItem[] =
        items ??
        (state === null
            ? []
            : [
                  {
                      prefix: null,
                      text: String(state),
                      suffix: null,
                      copyableState: null,
                      color: color ?? null,
                      icon: icon ?? null,
                      iconColor: iconColor ?? null,
                      url,
                      tooltip,
                  },
              ])
    const values = source
        .map((value) => {
            const { text, numberLocale, currency, prefix, suffix } = value
            const links = !copyable && !action && !(value.url ?? url)
            let displayed: {
                html: string | null
                plain: string
                blocks?: boolean
            }

            if (typeof text !== 'string') {
                displayed = sanitizeRichContent(text.html, {
                    links,
                    applicationHtml: true,
                })
            } else if (numberLocale) {
                displayed = {
                    plain: localizeNumber(text, numberLocale, currency),
                    html: null,
                }
            } else if (html || markdown || richContent) {
                displayed = sanitizeRichContent(text, {
                    markdown,
                    links,
                    // Formatters can return ordinary strings even on a rich entry.
                    richContent: richContent && !items,
                })
            } else {
                displayed = { plain: text, html: null }
            }

            return {
                ...value,
                text: displayed,
                plain: [prefix, displayed.plain, suffix].join(''),
                color: value.color ?? color ?? null,
                icon: value.icon ?? icon ?? null,
                iconColor: value.iconColor ?? iconColor ?? null,
                url: value.url ?? url,
                tooltip: value.tooltip ?? tooltip,
            }
        })
        .filter(
            (value) =>
                value.plain.trim() ||
                /<img\b/.test(value.text.html ?? '') ||
                (richContent &&
                    /<(hr|table|details)\b/.test(value.text.html ?? '')),
        )
    const item = (value: (typeof values)[number]) => (
        <TextEntryValue
            {...value}
            iconPosition={iconPosition}
            badge={badge}
            size={size}
            openUrlInNewTab={openUrlInNewTab}
            copyable={copyable}
            copyMessage={copyMessage}
            action={action}
        />
    )
    const hasLineBreaks = listWithLineBreaks || bulleted
    const isList = hasLineBreaks || badge
    const shown =
        limitList === undefined || (hasLineBreaks && isExpanded)
            ? values
            : values.slice(0, limitList)
    const className = [
        'fi-in-text',
        textSizeClass(size ?? null).trim(),
        weight && `fi-font-${weight}`,
        fontFamily && `fi-font-${fontFamily}`,
        wrap && 'fi-wrapped',
        badge && 'fi-in-text-has-badges',
        hasLineBreaks && values.length > 1 && 'fi-in-text-has-line-breaks',
        bulleted && 'fi-bulleted',
        (prose || markdown || richContent) && 'fi-prose',
        lineClamp !== undefined && 'fi-in-text-line-clamped',
    ]
        .filter(Boolean)
        .join(' ')
    const style =
        lineClamp === undefined
            ? undefined
            : ({ '--line-clamp': lineClamp } as CSSProperties)
    const attributes = {
        className,
        style,
        'data-rich-content': richContent || undefined,
    }
    const hiddenCount =
        moreListItemsCount ?? (hasLineBreaks ? 0 : values.length - shown.length)
    const moreListItems = hiddenCount ? (
        <div className="fi-in-text-list-limited-message">
            {values.length > 0
                ? t(
                      'filament-infolists::components.entries.text.more_list_items',
                      { count: hiddenCount },
                  )
                : t(
                      'filament-infolists::components.entries.text.remaining_list_items',
                      { count: hiddenCount },
                  )}
        </div>
    ) : null
    let value: ReactNode

    if (!values.length) {
        value = moreListItems ?? (
            <EntryPlaceholder
                placeholder={placeholder}
                url={url}
                openUrlInNewTab={openUrlInNewTab}
                tooltip={emptyTooltip}
            />
        )
    } else if (values.length === 1 && !bulleted) {
        value = (
            <div {...attributes}>
                {item(values[0])}
                {moreListItems}
            </div>
        )
    } else if (!isList) {
        value = (
            <div {...attributes}>
                <div>
                    {shown.map((value, index) => (
                        <span key={index}>
                            {index > 0 && ', '}
                            {item(value)}
                        </span>
                    ))}
                </div>
                {moreListItems}
            </div>
        )
    } else {
        value = (
            <div {...attributes}>
                <ul id={listId}>
                    {shown.map((value, index) => (
                        <li key={index}>{item(value)}</li>
                    ))}
                </ul>
                {moreListItems}
                {hasLineBreaks &&
                    limitList !== undefined &&
                    values.length > limitList && (
                        <div className="fi-in-text-list-limited-message">
                            <button
                                type="button"
                                aria-expanded={isExpanded}
                                aria-controls={listId}
                                onClick={() => setExpanded(!isExpanded)}
                            >
                                {isExpanded
                                    ? t(
                                          'filament-infolists::components.entries.text.actions.collapse_list',
                                          { count: values.length - limitList },
                                      )
                                    : t(
                                          'filament-infolists::components.entries.text.actions.expand_list',
                                          { count: values.length - limitList },
                                      )}
                            </button>
                        </div>
                    )}
            </div>
        )
    }

    return (
        <EntryLayout
            {...layout}
            slots={slots}
            value={
                prefixActions || suffixActions ? (
                    <div className="fi-in-text-affixed">
                        {prefixActions && (
                            <div className="fi-in-text-affix">
                                {prefixActions}
                            </div>
                        )}
                        <div className="fi-in-text-affixed-content">
                            {value}
                        </div>
                        {suffixActions && (
                            <div className="fi-in-text-affix">
                                {suffixActions}
                            </div>
                        )}
                    </div>
                ) : (
                    value
                )
            }
        />
    )
}

export function localizeNumber(
    text: string,
    locale: string,
    currency?: string,
) {
    const places = text.split('.')[1]?.length ?? 0

    try {
        const formatter = new Intl.NumberFormat(locale, {
            style: currency ? 'currency' : 'decimal',
            currency,
            minimumFractionDigits: places,
            maximumFractionDigits: places,
        })

        // Passing decimal text avoids another rounding step for large amounts.
        return formatter.format(text as `${number}`)
    } catch (error) {
        if (!(error instanceof RangeError)) throw error

        return currency ? `${currency} ${text}` : text
    }
}

function TextEntryValue({
    prefix,
    text,
    plain,
    suffix,
    copyableState,
    color,
    icon,
    iconColor,
    url,
    tooltip,
    iconPosition,
    badge,
    size,
    openUrlInNewTab,
    copyable,
    copyMessage,
    action,
}: Omit<TextEntryItem, 'text'> & {
    text: { html: string | null; plain: string; blocks?: boolean }
    plain: string
    /** The entry's `action` slot, which makes the value its button. */
    action?: ReactNode
} & Pick<
        TextEntryProps,
        | 'iconPosition'
        | 'badge'
        | 'size'
        | 'openUrlInNewTab'
        | 'copyable'
        | 'copyMessage'
    >) {
    const t = useTranslations()
    const reference = useComponentColor(badge ? null : color, textColors)
    const { copy, feedback } = useClipboard({
        disabled: !copyable,
        copyMessage,
    })
    const iconNode = icon && (
        <TextEntryIcon
            name={icon}
            color={iconColor}
            position={iconPosition === 'after' ? 'after' : 'before'}
            size={
                size === 'md'
                    ? 'md'
                    : size === 'lg' || size === 'xl'
                      ? 'lg'
                      : 'sm'
            }
        />
    )
    let content: ReactNode = (
        <>
            {iconPosition === 'before' && iconNode}
            {prefix}
            {text.html !== null ? (
                <span
                    className="fi-in-text-html"
                    dangerouslySetInnerHTML={{ __html: text.html }}
                />
            ) : (
                text.plain
            )}
            {suffix}
            {iconPosition === 'after' && iconNode}
        </>
    )

    if (badge) {
        content = <Badge color={color ?? 'primary'}>{content}</Badge>
    }

    // A standalone divider or table has no text to name a link or button.
    if (!plain.trim()) return content

    return (
        <span
            ref={reference}
            className={['fi-in-text-item', color && !badge && 'fi-color']
                .filter(Boolean)
                .join(' ')}
        >
            <EntryValue
                content={content}
                cover={text.blocks ? plain : undefined}
                url={url}
                openUrlInNewTab={openUrlInNewTab}
                tooltip={tooltip}
                action={action}
                onCopy={
                    copyable
                        ? () => void copy(copyableState ?? plain)
                        : undefined
                }
                copyLabel={
                    copyable
                        ? t('filament::components/copyable.label', {
                              label: plain,
                          })
                        : undefined
                }
                copyFeedback={feedback}
            />
            {copyable && (
                <span
                    role="status"
                    aria-atomic="true"
                    dir="auto"
                    className="fi-clipboard-feedback"
                >
                    {feedback}
                </span>
            )}
        </span>
    )
}

function TextEntryIcon({
    name,
    color,
    size,
    position,
}: {
    name: string
    color: string | null
    size: 'sm' | 'md' | 'lg'
    position: 'before' | 'after'
}) {
    const reference = useComponentColor(color, textColors)

    return (
        <span
            ref={reference}
            className={`fi-in-text-item-icon fi-icon-${position}`}
        >
            <Icon name={name} size={size} />
        </span>
    )
}
