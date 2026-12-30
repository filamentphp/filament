import { createContext, type ReactNode, useContext } from 'react'

import type { EntryLabelProps, EntryProps } from '../../core/contract'
import { ButtonScope } from '../action'
import { navigationUrl } from '../action-effects'
import { useFeedbackTooltip } from '../clipboard'
import { Hint } from '../field-wrapper'
import { withAttributes } from '../input-attributes'
import { withTooltip } from '../tooltip'

export interface EntryComponentProps extends EntryProps {
    children?: ReactNode
    slots?: Record<string, ReactNode>
}

/** Relative and HTTP(S) URLs only, for resources and Inertia visits. */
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
    tooltipType = 'description',
    onCopy,
    copyLabel,
    copyFeedback = '',
    action,
    cover,
}: {
    content: ReactNode
    url: string | null
    openUrlInNewTab: boolean
    tooltip: string | null
    tooltipType?: 'label' | 'description'
    /** Makes the value a button that copies it, unless it is a link. */
    onCopy?: () => void
    copyLabel?: string
    /** The copy result, which the value's tooltip shows in place of its text until it clears. */
    copyFeedback?: string
    /** The entry's `action` slot, which renders its own button around the value, unless it is a link. */
    action?: ReactNode
    /**
     * Names a link or button that covers block content, such as a table or paragraphs, instead of wrapping it.
     * A button hides its content's headings, lists and tables from screen readers.
     */
    cover?: string
}) {
    const hasContent =
        typeof content === 'string' ? !!content.trim() : content != null
    const hasTooltip = hasContent && !!tooltip?.trim()
    const link = hasContent ? navigationUrl(url) : null
    const links = link !== null
    const acts = hasContent && !links && !!action
    const copies = hasContent && !links && !acts && !!onCopy
    const covers = cover !== undefined && (links || acts || copies)
    const label = covers ? <span className="fi-sr-only">{cover}</span> : content
    const copied = copies ? copyFeedback : ''
    const [open, setOpen] = useFeedbackTooltip(copied)
    let display = links ? (
        <a
            href={link}
            target={openUrlInNewTab ? '_blank' : undefined}
            rel={openUrlInNewTab ? 'noopener noreferrer' : undefined}
        >
            {label}
        </a>
    ) : acts ? (
        // The action's own button shows the value's tooltip, so its description reaches keyboard users.
        <span>
            <ButtonScope
                value={{
                    content: label,
                    className: 'fi-in-entry-action',
                    tooltip: (hasTooltip && tooltip) || undefined,
                }}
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
            {label}
        </button>
    ) : (
        <span tabIndex={hasTooltip ? 0 : undefined}>{content}</span>
    )

    if (!acts && (hasTooltip || copies)) {
        const message = copied || (hasTooltip ? tooltip : '')

        // A copyable value's tooltip stays open on press and shows the result in place of its text.
        display = withTooltip(display, message, {
            type: tooltipType,
            closeOnPress: !copies,
            open: !!message && open,
            onOpenChange: setOpen,
        })
    }

    return covers ? (
        <div className="fi-in-entry-value-ctn">
            <div className="fi-in-entry-value">{content}</div>
            {display}
        </div>
    ) : (
        display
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
                        tooltip={emptyTooltip}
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

/**
 * Whether an entry's renderer runs inside a deferred entry's layout, which
 * keeps its label, slots and children mounted, so it renders only its value.
 */
export const DeferredEntryContext = createContext(false)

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
    const deferred = useContext(DeferredEntryContext)

    if (deferred)
        return (
            <DeferredEntryContext.Provider value={false}>
                {value}
            </DeferredEntryContext.Provider>
        )

    return (
        <div
            {...withAttributes(extraEntryWrapperAttributes, {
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
                        {...withAttributes(extraAttributes, {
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
