import type { TextEntryItem, TextEntryProps } from '../../core/contract'
import { TextValues } from '../text-values'
import {
    EntryLayout,
    EntryPlaceholder,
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
    const { prefixActions, suffixActions, action, ...slots } =
        layout.slots ?? {}
    // A server-built single value leaves its color, icon, link and tooltip to
    // the entry's props, which follow their expressions in the browser.
    const source: TextEntryItem[] = (
        items ??
        (state === null
            ? []
            : [
                  {
                      prefix: null,
                      text: String(state),
                      suffix: null,
                      copyableState: null,
                      color: null,
                      icon: null,
                      iconColor: null,
                      url: null,
                      tooltip: null,
                  },
              ])
    ).map((value) => ({
        ...value,
        color: value.color ?? color ?? null,
        icon: value.icon ?? icon ?? null,
        iconColor: value.iconColor ?? iconColor ?? null,
        url: value.url ?? url,
        tooltip: value.tooltip ?? tooltip,
    }))
    const value = (
        <TextValues
            hook="in"
            items={source}
            iconPosition={iconPosition}
            badge={badge}
            size={size}
            weight={weight}
            fontFamily={fontFamily}
            lineClamp={lineClamp}
            wrap={wrap}
            html={html}
            richContent={richContent}
            // Formatters can return ordinary strings even on a rich entry.
            richItems={richContent && !items}
            markdown={markdown}
            prose={prose}
            copyable={copyable}
            copyMessage={copyMessage}
            listWithLineBreaks={listWithLineBreaks}
            bulleted={bulleted}
            limitList={limitList}
            moreListItemsCount={moreListItemsCount}
            openUrlInNewTab={openUrlInNewTab}
            action={action}
            empty={
                <EntryPlaceholder
                    placeholder={placeholder}
                    url={url}
                    openUrlInNewTab={openUrlInNewTab}
                    tooltip={emptyTooltip}
                />
            }
        />
    )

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
