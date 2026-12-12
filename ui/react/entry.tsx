import { Tooltip, TooltipContent, TooltipTrigger } from '@ui-sdk/react/tooltip'
import type { ReactNode } from 'react'

import type { EntryProps } from '../core/contract'

/** Displays an entry and its contextual schemas without binding a form field. */
export function Entry({
    label,
    value,
    placeholder,
    hiddenLabel,
    inlineLabel,
    alignment,
    tooltip,
    url,
    openUrlInNewTab,
    children,
    slots = {},
    renderValue = String,
}: EntryProps & {
    children?: ReactNode
    slots?: Record<string, ReactNode>
    /** Render non-null values. The placeholder stays outside this callback. */
    renderValue?: (value: NonNullable<EntryProps['value']>) => ReactNode
}) {
    const content = value === null ? placeholder : renderValue(value)
    const hasContent =
        typeof content === 'string' ? !!content.trim() : content != null
    const hasTooltip = hasContent && tooltip?.trim()
    const protocol =
        url?.trim() && URL.parse(url, 'https://example.org/')?.protocol
    const display =
        url && hasContent && (protocol === 'http:' || protocol === 'https:') ? (
            <a
                href={url}
                target={openUrlInNewTab ? '_blank' : undefined}
                rel={openUrlInNewTab ? 'noopener noreferrer' : undefined}
            >
                {content}
            </a>
        ) : (
            <span tabIndex={hasTooltip ? 0 : undefined}>{content}</span>
        )
    const labelRow = !hiddenLabel || slots.beforeLabel || slots.afterLabel

    return (
        <div
            className="fi-entry"
            role="group"
            aria-label={label}
            data-inline={inlineLabel && !hiddenLabel ? '' : undefined}
        >
            {(labelRow || slots.aboveLabel || slots.belowLabel) && (
                <div className="fi-entry-label">
                    {slots.aboveLabel}
                    {labelRow && (
                        <div className="fi-entry-row">
                            {slots.beforeLabel}
                            {!hiddenLabel && <span>{label}</span>}
                            {slots.afterLabel}
                        </div>
                    )}
                    {slots.belowLabel}
                </div>
            )}
            <div className="fi-entry-content">
                {slots.aboveContent}
                <div className="fi-entry-row">
                    {slots.beforeContent}
                    <div
                        className="fi-entry-value"
                        data-alignment={alignment}
                        data-placeholder={value === null ? '' : undefined}
                    >
                        {hasTooltip ? (
                            <Tooltip type="description">
                                <TooltipTrigger render={display} />
                                <TooltipContent className="fi-tooltip">
                                    {tooltip}
                                </TooltipContent>
                            </Tooltip>
                        ) : (
                            display
                        )}
                    </div>
                    {slots.afterContent}
                </div>
                {slots.belowContent}
                {children}
            </div>
        </div>
    )
}
