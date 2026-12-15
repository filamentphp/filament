import { Tooltip, TooltipContent, TooltipTrigger } from '@ui-sdk/react/tooltip'
import type { ReactNode } from 'react'

import type { EntryLabelProps, EntryProps } from '../../core/contract'
import { ButtonScope } from '../action'
import { Hint } from '../field-wrapper'
import { withInputAttributes } from '../input-attributes'

export interface EntryComponentProps extends EntryProps {
    children?: ReactNode
    slots?: Record<string, ReactNode>
}

/** Whether a URL is relative or uses HTTP(S), so it can become a link. */
export function isSafeUrl(url: string | null | undefined): url is string {
    const protocol =
        url?.trim() && URL.parse(url, 'https://example.org/')?.protocol

    return protocol === 'http:' || protocol === 'https:'
}

/** Links and describes one displayed value. Content without text gets neither. */
export function EntryValue({
    content,
    url,
    openUrlInNewTab,
    tooltip,
    onCopy,
    copyLabel,
    action,
}: {
    content: ReactNode
    url: string | null
    openUrlInNewTab: boolean
    tooltip: string | null
    /** Makes the value a button that copies it, unless it is a link. */
    onCopy?: () => void
    copyLabel?: string
    /** The entry's `action` slot, which renders its own button around the value, unless it is a link. */
    action?: ReactNode
}) {
    const hasContent =
        typeof content === 'string' ? !!content.trim() : content != null
    const hasTooltip = hasContent && !!tooltip?.trim()
    const display =
        hasContent && isSafeUrl(url) ? (
            <a
                href={url}
                target={openUrlInNewTab ? '_blank' : undefined}
                rel={openUrlInNewTab ? 'noopener noreferrer' : undefined}
            >
                {content}
            </a>
        ) : action && hasContent ? (
            <span>
                <ButtonScope
                    value={{ content, className: 'fi-in-entry-action' }}
                >
                    {action}
                </ButtonScope>
            </span>
        ) : onCopy ? (
            <button
                type="button"
                className="fi-copyable"
                aria-label={copyLabel}
                onClick={onCopy}
            >
                {content}
            </button>
        ) : (
            <span tabIndex={hasTooltip ? 0 : undefined}>{content}</span>
        )

    if (!hasTooltip) {
        return display
    }

    return (
        <Tooltip type="description">
            <TooltipTrigger render={display} />
            <TooltipContent className="fi-tooltip">{tooltip}</TooltipContent>
        </Tooltip>
    )
}

/** Displays an entry and its contextual schemas without binding a form field. */
export function Entry({
    state,
    placeholder,
    tooltip,
    emptyTooltip,
    url,
    openUrlInNewTab,
    renderState,
    ...layout
}: EntryComponentProps & {
    /** Render non-null values. The placeholder stays outside this callback. */
    renderState: (state: NonNullable<EntryProps['state']>) => ReactNode
}) {
    return (
        <EntryLayout
            {...layout}
            value={
                state === null ? (
                    <EntryPlaceholder
                        placeholder={placeholder}
                        url={url}
                        openUrlInNewTab={openUrlInNewTab}
                        tooltip={emptyTooltip ?? tooltip}
                    />
                ) : (
                    <EntryValue
                        content={renderState(state)}
                        url={url}
                        openUrlInNewTab={openUrlInNewTab}
                        tooltip={tooltip}
                        action={layout.slots?.action}
                    />
                )
            }
        />
    )
}

/** The hint shown while an entry has no value, linked and described like a value. */
export function EntryPlaceholder({
    placeholder,
    url = null,
    openUrlInNewTab = false,
    tooltip = null,
}: {
    placeholder: string | null
    url?: string | null
    openUrlInNewTab?: boolean
    tooltip?: string | null
}) {
    return placeholder?.trim() ? (
        <EntryValue
            content={<span className="fi-in-placeholder">{placeholder}</span>}
            url={url}
            openUrlInNewTab={openUrlInNewTab}
            tooltip={tooltip}
        />
    ) : null
}

/** Keeps labels and slots outside the displayed value, including lists and tables. */
export function EntryLayout({
    label,
    hiddenLabel,
    inlineLabel,
    helperText,
    hint,
    hintIcon,
    hintIconTooltip,
    hintColor,
    extraAttributes,
    extraEntryWrapperAttributes,
    alignment,
    value,
    children,
    slots = {},
}: Omit<EntryLabelProps, 'placeholder'> & {
    alignment?: EntryProps['alignment']
    value: ReactNode
    children?: ReactNode
    slots?: Record<string, ReactNode>
}) {
    const hasHint = !!(hint || hintIcon || slots.hintActions)
    const labelRow =
        !hiddenLabel || hasHint || slots.beforeLabel || slots.afterLabel
    const isInline = inlineLabel && !hiddenLabel

    return (
        <div
            {...withInputAttributes(extraEntryWrapperAttributes, {
                className: [
                    'fi-in-entry',
                    isInline && 'fi-in-entry-has-inline-label',
                ]
                    .filter(Boolean)
                    .join(' '),
            })}
            role="group"
            aria-label={label}
        >
            {(labelRow || slots.aboveLabel || slots.belowLabel) && (
                <div className="fi-in-entry-label-col">
                    {slots.aboveLabel}
                    {labelRow && (
                        <div className="fi-in-entry-label-ctn">
                            {slots.beforeLabel}
                            {!hiddenLabel && (
                                <span className="fi-in-entry-label">
                                    {label}
                                </span>
                            )}
                            {slots.afterLabel}
                            {hasHint && (
                                <Hint
                                    hint={hint}
                                    icon={hintIcon}
                                    tooltip={hintIconTooltip}
                                    color={hintColor}
                                    actions={slots.hintActions}
                                    classPrefix="fi-in-entry-wrp"
                                />
                            )}
                        </div>
                    )}
                    {slots.belowLabel}
                </div>
            )}
            <div className="fi-in-entry-content-col">
                {slots.aboveContent}
                <div className="fi-in-entry-content-ctn">
                    {slots.beforeContent}
                    <div
                        {...withInputAttributes(extraAttributes, {
                            className: `fi-in-entry-content fi-align-${alignment ?? 'start'}`,
                        })}
                    >
                        {value}
                    </div>
                    {slots.afterContent}
                </div>
                {slots.belowContent}
                {helperText && (
                    <p className="fi-in-entry-wrp-helper-text">{helperText}</p>
                )}
                {children}
            </div>
        </div>
    )
}
