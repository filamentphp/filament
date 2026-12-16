import DOMPurify from 'dompurify'
import { marked } from 'marked'
import { useId, useState, type CSSProperties, type ReactNode } from 'react'

import type { TextEntryItem, TextEntryProps } from '../../core/contract'
import { Badge } from '../badge'
import { useClipboard } from '../clipboard'
import { useComponentColor } from '../colors'
import { Icon } from '../icon'
import { textColors, textSizeClass } from '../text'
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
    markdown = false,
    prose = false,
    copyable = false,
    copyMessage,
    copyMessageDuration,
    listWithLineBreaks = false,
    bulleted = false,
    limitList,
    moreListItemsCount,
    ...layout
}: TextEntryComponentProps) {
    const [isExpanded, setExpanded] = useState(false)
    const { prefixActions, suffixActions, action, ...slots } =
        layout.slots ?? {}
    const listId = useId()
    // A server-built single value leaves its color, icon, link and tooltip to
    // the entry's props, which follow their expressions in the browser.
    const values: TextEntryItem[] =
        items?.map((value) => ({
            ...value,
            color: value.color ?? color ?? null,
            icon: value.icon ?? icon ?? null,
            iconColor: value.iconColor ?? iconColor ?? null,
            url: value.url ?? url,
            tooltip: value.tooltip ?? tooltip,
        })) ??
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
    const item = (value: TextEntryItem) => (
        <TextEntryValue
            {...value}
            iconPosition={iconPosition}
            badge={badge}
            size={size}
            html={html}
            markdown={markdown}
            openUrlInNewTab={openUrlInNewTab}
            copyable={copyable}
            copyMessage={copyMessage}
            copyMessageDuration={copyMessageDuration}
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
        (prose || markdown) && 'fi-prose',
        lineClamp !== undefined && 'fi-in-text-line-clamped',
    ]
        .filter(Boolean)
        .join(' ')
    const style =
        lineClamp === undefined
            ? undefined
            : ({ '--line-clamp': lineClamp } as CSSProperties)
    const hiddenCount =
        moreListItemsCount ?? (hasLineBreaks ? 0 : values.length - shown.length)
    const moreListItems = hiddenCount ? (
        <div className="fi-in-text-list-limited-message">
            and {hiddenCount} more
        </div>
    ) : null
    let value: ReactNode

    if (!values.length) {
        value = (
            <EntryPlaceholder
                placeholder={placeholder}
                url={url}
                openUrlInNewTab={openUrlInNewTab}
                tooltip={emptyTooltip}
            />
        )
    } else if (values.length === 1 && !bulleted) {
        value = (
            <div className={className} style={style}>
                {item(values[0])}
                {moreListItems}
            </div>
        )
    } else if (!isList) {
        value = (
            <div className={className} style={style}>
                {shown.map((value, index) => (
                    <span key={index}>
                        {index > 0 && ', '}
                        {item(value)}
                    </span>
                ))}
                {moreListItems}
            </div>
        )
    } else {
        value = (
            <div className={className} style={style}>
                <ul id={listId}>
                    {shown.map((value, index) => (
                        <li key={index}>{item(value)}</li>
                    ))}
                </ul>
                {moreListItems}
                {hasLineBreaks && limitList !== undefined && (
                    <div className="fi-in-text-list-limited-message">
                        <button
                            type="button"
                            aria-expanded={isExpanded}
                            aria-controls={listId}
                            onClick={() => setExpanded(!isExpanded)}
                        >
                            {isExpanded
                                ? `Show ${values.length - limitList} less`
                                : `Show ${values.length - limitList} more`}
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

/** Renders sanitized HTML, converting Markdown first when asked. */
function renderHtml(text: string, markdown: boolean) {
    const html = markdown
        ? (marked.parse(text, { async: false }) as string)
        : text

    return DOMPurify.sanitize(html)
}

function TextEntryValue({
    prefix,
    text,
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
    html,
    markdown,
    openUrlInNewTab,
    copyable,
    copyMessage,
    copyMessageDuration,
    action,
}: TextEntryItem & {
    /** The entry's `action` slot, which makes the value its button. */
    action?: ReactNode
} & Pick<
        TextEntryProps,
        | 'iconPosition'
        | 'badge'
        | 'size'
        | 'html'
        | 'markdown'
        | 'openUrlInNewTab'
        | 'copyable'
    > &
    Partial<Pick<TextEntryProps, 'copyMessage' | 'copyMessageDuration'>>) {
    const reference = useComponentColor(badge ? null : color, textColors)
    const { copy, feedback } = useClipboard({
        disabled: !copyable,
        copyMessage,
        copyMessageDuration,
    })
    const iconNode = icon && (
        <TextEntryIcon
            name={icon}
            color={iconColor}
            size={
                size === 'md'
                    ? 'md'
                    : size === 'lg' || size === 'xl'
                      ? 'lg'
                      : 'sm'
            }
        />
    )
    let content: ReactNode =
        html || markdown ? (
            <span
                className="fi-in-text-html"
                dangerouslySetInnerHTML={{
                    __html: renderHtml(text, markdown === true),
                }}
            />
        ) : (
            text
        )

    content = (
        <>
            {iconPosition === 'before' && iconNode}
            {prefix}
            {content}
            {suffix}
            {iconPosition === 'after' && iconNode}
        </>
    )

    if (badge) {
        content = <Badge color={color ?? 'primary'}>{content}</Badge>
    }

    const plain = [prefix, text, suffix].filter(Boolean).join('')

    return (
        <span
            ref={reference}
            className={['fi-in-text-item', color && !badge && 'fi-color']
                .filter(Boolean)
                .join(' ')}
        >
            <EntryValue
                content={content}
                url={url}
                openUrlInNewTab={openUrlInNewTab}
                tooltip={tooltip}
                action={action}
                onCopy={
                    copyable
                        ? () => void copy(copyableState ?? plain)
                        : undefined
                }
                copyLabel={copyable ? `Copy ${plain}` : undefined}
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
}: {
    name: string
    color: string | null
    size: 'sm' | 'md' | 'lg'
}) {
    const reference = useComponentColor(color, textColors)

    return (
        <span ref={reference} className="fi-in-text-item-icon">
            <Icon name={name} size={size} />
        </span>
    )
}
