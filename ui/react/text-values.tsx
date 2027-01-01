import {
    type CSSProperties,
    type MouseEvent,
    type ReactNode,
    useId,
    useState,
} from 'react'

import type { TextEntryItem, TextEntryProps } from '../core/contract'
import { Badge } from './badge'
import { useClipboard } from './clipboard'
import { useComponentColor } from './colors'
import { Icon } from './icon'
import { EntryValue } from './infolists/entry'
import { sanitizeRichContent } from './rich-content'
import { textColors, textSizeClass } from './text'
import { useTranslations } from './translations'

type TextValuesProps = Pick<
    TextEntryProps,
    | 'iconPosition'
    | 'badge'
    | 'size'
    | 'weight'
    | 'fontFamily'
    | 'lineClamp'
    | 'wrap'
    | 'html'
    | 'richContent'
    | 'markdown'
    | 'prose'
    | 'copyable'
    | 'copyMessage'
    | 'listWithLineBreaks'
    | 'bulleted'
    | 'limitList'
    | 'moreListItemsCount'
> & {
    /** Classic's hook prefix: `in` for an infolist entry, `ta` for a table column. */
    hook: 'in' | 'ta'
    items: TextEntryItem[]
    openUrlInNewTab?: boolean
    /** An entry's `action` slot, which makes each value its button. */
    action?: ReactNode
    /** Shown in place of the values when none remain. */
    empty?: ReactNode
    /** Whether values keep editor formatting. Defaults to `richContent`. */
    richItems?: boolean
    /**
     * Renders only spans and leaves out copy buttons and the expand toggle,
     * for values inside a link or button that covers them.
     */
    phrasing?: boolean
    /** Called when the user clicks a value whose tooltip raises it above an enclosing target. */
    onActivate?: (trigger: HTMLElement) => void
}

/** Translation keys for each hook, under Classic's namespaces. */
const keys = {
    in: 'filament-infolists::components.entries.text',
    ta: 'filament-tables::table.columns.text',
} as const

/** Displays formatted values, one or a list, with the shared text styles. */
export function TextValues({
    hook,
    items,
    iconPosition = 'before',
    badge = false,
    size,
    weight,
    fontFamily,
    lineClamp,
    wrap = true,
    html = false,
    richContent = false,
    richItems = richContent,
    markdown = false,
    prose = false,
    copyable = false,
    copyMessage,
    listWithLineBreaks = false,
    bulleted = false,
    limitList,
    moreListItemsCount,
    openUrlInNewTab = false,
    action,
    empty = null,
    phrasing = false,
    onActivate,
}: TextValuesProps) {
    const t = useTranslations()
    const [isExpanded, setExpanded] = useState(false)
    const listId = useId()
    const prefix = `fi-${hook}-text`
    const canCopy = copyable && !phrasing
    const values = items
        .map((value) => {
            const { text, numberLocale, currency } = value
            const links = !canCopy && !action && !value.url && !phrasing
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
                    richContent: richItems,
                })
            } else {
                displayed = { plain: text, html: null }
            }

            return {
                ...value,
                // A tooltip needs a focusable trigger, which can't sit inside a link or button.
                tooltip: phrasing ? null : value.tooltip,
                text: displayed,
                plain: [value.prefix, displayed.plain, value.suffix].join(''),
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
        <TextValue
            {...value}
            hook={hook}
            iconPosition={iconPosition}
            badge={badge}
            size={size}
            openUrlInNewTab={openUrlInNewTab}
            copyable={canCopy}
            copyMessage={copyMessage}
            action={action}
            onActivate={onActivate}
        />
    )
    const hasLineBreaks = listWithLineBreaks || bulleted
    const isList = hasLineBreaks || badge
    const canExpand =
        hasLineBreaks &&
        !phrasing &&
        limitList !== undefined &&
        values.length > limitList
    const shown =
        limitList === undefined || (canExpand && isExpanded)
            ? values
            : values.slice(0, limitList)
    const className = [
        prefix,
        textSizeClass(size ?? null).trim(),
        weight && `fi-font-${weight}`,
        fontFamily && `fi-font-${fontFamily}`,
        wrap && 'fi-wrapped',
        badge && `${prefix}-has-badges`,
        hasLineBreaks && values.length > 1 && `${prefix}-has-line-breaks`,
        bulleted && 'fi-bulleted',
        (prose || markdown || richContent) && 'fi-prose',
        lineClamp !== undefined && `${prefix}-line-clamped`,
    ]
        .filter(Boolean)
        .join(' ')
    const style =
        lineClamp === undefined
            ? undefined
            : ({ '--line-clamp': lineClamp } as CSSProperties)
    // Inside a link or button, block elements would be invalid, so spans take their place.
    const Block = phrasing ? 'span' : 'div'
    const List = phrasing ? 'span' : 'ul'
    const ListItem = phrasing ? 'span' : 'li'
    const attributes = {
        className,
        style,
        'data-rich-content': richContent || undefined,
    }
    const hiddenCount =
        moreListItemsCount ?? (canExpand ? 0 : values.length - shown.length)
    const moreListItems = hiddenCount ? (
        <Block className={`${prefix}-list-limited-message`}>
            {values.length > 0
                ? t(`${keys[hook]}.more_list_items`, { count: hiddenCount })
                : t(`${keys[hook]}.remaining_list_items`, {
                      count: hiddenCount,
                  })}
        </Block>
    ) : null
    let content: ReactNode

    if (!values.length) {
        return moreListItems ?? empty
    } else if (values.length === 1 && !bulleted) {
        content = (
            <>
                {item(values[0])}
                {moreListItems}
            </>
        )
    } else if (!isList) {
        content = (
            <>
                <Block>
                    {shown.map((value, index) => (
                        <span key={index}>
                            {index > 0 && ', '}
                            {item(value)}
                        </span>
                    ))}
                </Block>
                {moreListItems}
            </>
        )
    } else {
        content = (
            <>
                <List id={listId}>
                    {shown.map((value, index) => (
                        <ListItem key={index}>{item(value)}</ListItem>
                    ))}
                </List>
                {moreListItems}
                {canExpand && (
                    <div className={`${prefix}-list-limited-message`}>
                        <button
                            type="button"
                            aria-expanded={isExpanded}
                            aria-controls={listId}
                            onClick={() => setExpanded(!isExpanded)}
                        >
                            {t(
                                `${keys[hook]}.actions.${isExpanded ? 'collapse_list' : 'expand_list'}`,
                                { count: values.length - limitList },
                            )}
                        </button>
                    </div>
                )}
            </>
        )
    }

    return <Block {...attributes}>{content}</Block>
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

function TextValue({
    hook,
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
    onActivate,
}: Omit<TextEntryItem, 'text'> & {
    hook: 'in' | 'ta'
    text: { html: string | null; plain: string; blocks?: boolean }
    plain: string
    action?: ReactNode
    onActivate?: (trigger: HTMLElement) => void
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
        <TextValueIcon
            hook={hook}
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
            {/* Keeps a value in another script, such as "3 days ago" in an Arabic panel, in its own order. */}
            <bdi>
                {prefix}
                {text.html !== null ? (
                    <span
                        className={`fi-${hook}-text-html`}
                        dangerouslySetInnerHTML={{ __html: text.html }}
                    />
                ) : (
                    text.plain
                )}
                {suffix}
            </bdi>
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
            className={[`fi-${hook}-text-item`, color && !badge && 'fi-color']
                .filter(Boolean)
                .join(' ')}
            onClick={
                onActivate && tooltip?.trim() && !copyable
                    ? (event: MouseEvent<HTMLElement>) =>
                          onActivate(event.currentTarget)
                    : undefined
            }
        >
            <EntryValue
                content={content}
                cover={text.blocks ? plain : undefined}
                url={url}
                openUrlInNewTab={openUrlInNewTab ?? false}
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

function TextValueIcon({
    hook,
    name,
    color,
    size,
    position,
}: {
    hook: 'in' | 'ta'
    name: string
    color: string | null
    size: 'sm' | 'md' | 'lg'
    position: 'before' | 'after'
}) {
    const reference = useComponentColor(color, textColors)

    return (
        <span
            ref={reference}
            className={`fi-${hook}-text-item-icon fi-icon-${position}`}
        >
            <Icon name={name} size={size} />
        </span>
    )
}
