import { type ReactNode, useContext, useId } from 'react'

import type { ColorMap } from '../core/colors'
import type { SectionProps, TextContent } from '../core/contract'
import { useColor } from './colors'
import {
    DisabledFieldsetContext,
    Disclosure,
    DisclosurePanel,
    DisclosureTrigger,
} from './disclosure'
import { RootHeadingLevel, useHeading } from './heading'
import { hasIcon, Icon } from './icon'
import { withAttributes } from './input-attributes'
import { useInlineContent } from './rich-content'
import { useTranslations } from './translations'

const iconColors: ColorMap = {
    authored: 'color',
    light: [{ color: { shades: 'ascending', against: 'surface' } }],
    dark: [{ color: { shades: 'descending', against: 'surface' } }],
}

/** The named positions a section renders, by slot name. */
export interface SectionSlots {
    afterHeader?: ReactNode
    footer?: ReactNode
    beforeLabel?: ReactNode
    afterLabel?: ReactNode
    aboveContent?: ReactNode
    belowContent?: ReactNode
}

function SectionIcon({
    name,
    color,
    size,
}: {
    name: string
    color?: string | null
    size?: 'sm' | 'md' | 'lg' | null
}) {
    const reference = useColor(color, iconColors)

    return (
        <span
            ref={reference}
            className={[
                'fi-section-header-icon',
                `fi-size-${size ?? 'lg'}`,
                color && 'fi-color',
            ]
                .filter(Boolean)
                .join(' ')}
        >
            <Icon name={name} size={size ?? 'lg'} />
        </span>
    )
}

export function Section({
    heading,
    description,
    label,
    headingLevel,
    icon,
    iconColor,
    iconSize,
    aside = false,
    contentBefore = false,
    collapsible = false,
    collapsed = false,
    persistCollapsed = false,
    compact = false,
    secondary = false,
    divided = false,
    contained = true,
    componentKey,
    children,
    slots = {},
    extraAttributes,
}: Omit<SectionProps, 'heading' | 'description'> & {
    heading: TextContent | null
    description: TextContent | null
    componentKey?: string
    children?: ReactNode
    slots?: SectionSlots
}) {
    const t = useTranslations()
    const headingId = useId()
    const descriptionId = useId()
    const labelId = useId()
    const { afterHeader, footer, beforeLabel, afterLabel } = slots
    const title = useInlineContent(heading, false)
    const message = useInlineContent(description)
    const hasHeading = Boolean(title.plain.trim())
    const hasDescription = Boolean(message.plain.trim())
    const hasLabel = Boolean(label?.trim())
    const hasIconName = hasIcon(icon)
    const inDisabledFieldset = useContext(DisabledFieldsetContext)
    // An aside section never collapses. An empty body hides the trigger
    // without forcing a closed disclosure open.
    const canCollapse = collapsible && !aside
    const showToggle =
        canCollapse && !inDisabledFieldset && Boolean(children || footer)
    const hasHeader =
        hasIconName ||
        hasHeading ||
        hasDescription ||
        Boolean(afterHeader) ||
        showToggle
    const { Heading, level } = useHeading(hasHeading ? headingLevel : undefined)
    const modifiers = [
        'fi-section',
        !contained && 'fi-section-not-contained',
        contentBefore && 'fi-section-has-content-before',
        hasHeader && 'fi-section-has-header',
        aside && hasHeader && 'fi-aside',
        compact && 'fi-compact',
        showToggle && 'fi-collapsible',
        divided && 'fi-divided',
        secondary && 'fi-secondary',
    ]

    const content = (
        <div className="fi-sc-section">
            {hasLabel && (
                <div className="fi-sc-section-label-ctn">
                    {beforeLabel}
                    <div id={labelId} className="fi-sc-section-label">
                        {label}
                    </div>
                    {afterLabel}
                </div>
            )}
            {slots.aboveContent && (
                <div className="fi-sc-section-content-slot">
                    {slots.aboveContent}
                </div>
            )}
            <Disclosure
                className={({ open }) =>
                    [...modifiers, showToggle && !open && 'fi-collapsed']
                        .filter(Boolean)
                        .join(' ')
                }
                collapsible={canCollapse}
                collapsed={collapsed}
                persistCollapsed={persistCollapsed}
                componentKey={componentKey}
                render={
                    <section
                        {...withAttributes(extraAttributes, {
                            'aria-labelledby': hasHeading
                                ? headingId
                                : hasLabel
                                  ? labelId
                                  : undefined,
                            'aria-describedby': hasDescription
                                ? descriptionId
                                : undefined,
                        })}
                    />
                }
            >
                {hasHeader && (
                    <header className="fi-section-header">
                        {hasIconName && (
                            <SectionIcon
                                name={icon}
                                color={iconColor}
                                size={iconSize}
                            />
                        )}
                        {(hasHeading || hasDescription || afterHeader) && (
                            <div
                                className={[
                                    'fi-section-header-content',
                                    (hasHeading || hasDescription) &&
                                        'fi-section-header-content-has-heading',
                                ]
                                    .filter(Boolean)
                                    .join(' ')}
                            >
                                {(hasHeading || hasDescription) && (
                                    <div className="fi-section-header-text-ctn">
                                        {hasHeading && (
                                            <Heading
                                                id={headingId}
                                                className="fi-section-header-heading"
                                            >
                                                {title.label}
                                            </Heading>
                                        )}
                                        {hasDescription && (
                                            <p
                                                id={descriptionId}
                                                className="fi-section-header-description"
                                            >
                                                {message.label}
                                            </p>
                                        )}
                                    </div>
                                )}
                                {afterHeader && (
                                    <div className="fi-section-header-after-ctn">
                                        {afterHeader}
                                    </div>
                                )}
                            </div>
                        )}
                        {showToggle && (
                            <DisclosureTrigger
                                className="fi-section-collapse-btn"
                                aria-labelledby={
                                    hasHeading ? headingId : undefined
                                }
                                render={(props, state) => (
                                    <button
                                        {...props}
                                        aria-label={
                                            hasHeading
                                                ? undefined
                                                : state.open
                                                  ? t(
                                                        'filament::components/section.actions.collapse.label',
                                                    )
                                                  : t(
                                                        'filament::components/section.actions.expand.label',
                                                    )
                                        }
                                    />
                                )}
                            >
                                <Icon alias="section.collapse-button" />
                            </DisclosureTrigger>
                        )}
                    </header>
                )}
                {(children || footer) && (
                    <DisclosurePanel className="fi-section-content-ctn">
                        {children && (
                            <div className="fi-section-content">{children}</div>
                        )}
                        {footer && (
                            <footer className="fi-section-footer">
                                {footer}
                            </footer>
                        )}
                    </DisclosurePanel>
                )}
            </Disclosure>
            {slots.belowContent}
        </div>
    )

    return (
        <RootHeadingLevel.Provider value={hasHeading ? level + 1 : level}>
            {content}
        </RootHeadingLevel.Provider>
    )
}
