import { createContext, type ReactNode, useContext, useId } from 'react'

import type { EmptyStateProps, HeadingLevel } from '../core/contract'
import { badgeColors } from './badge'
import { useColor } from './colors'
import { hasIcon, Icon } from './icon'
import { withAttributes } from './input-attributes'
import { useInlineContent } from './rich-content'

export const EmptyStateHeadingContext = createContext<HeadingLevel | 'p'>('h2')

export function EmptyState({
    heading,
    description,
    headingLevel,
    icon,
    iconColor,
    iconSize,
    compact = false,
    contained = true,
    extraAttributes,
    slots,
}: EmptyStateProps & { slots?: { footer?: ReactNode } }) {
    const headingId = useId()
    const descriptionId = useId()
    const title = useInlineContent(heading)
    const message = useInlineContent(description)
    const iconReference = useColor(iconColor ?? 'primary', badgeColors)
    const defaultHeading = useContext(EmptyStateHeadingContext)
    const Heading =
        headingLevel && /^h[1-6]$/.test(headingLevel)
            ? headingLevel
            : defaultHeading

    return (
        <div
            {...withAttributes(extraAttributes, {
                className: 'fi-sc-empty-state',
            })}
        >
            <section
                className={[
                    'fi-empty-state',
                    compact && 'fi-compact',
                    !contained && 'fi-empty-state-not-contained',
                ]
                    .filter(Boolean)
                    .join(' ')}
                aria-labelledby={headingId}
                aria-describedby={
                    message.plain.trim() ? descriptionId : undefined
                }
            >
                <div className="fi-empty-state-content">
                    {hasIcon(icon) && (
                        <div
                            ref={iconReference}
                            className="fi-empty-state-icon-bg"
                        >
                            <Icon name={icon} size={iconSize ?? 'lg'} />
                        </div>
                    )}
                    <div className="fi-empty-state-text-ctn">
                        <Heading
                            id={headingId}
                            className="fi-empty-state-heading"
                        >
                            <bdi>{title.label}</bdi>
                        </Heading>
                        {message.plain.trim() && (
                            <p
                                id={descriptionId}
                                className="fi-empty-state-description"
                            >
                                <bdi>{message.label}</bdi>
                            </p>
                        )}
                        {slots?.footer && (
                            <footer className="fi-empty-state-footer">
                                {slots.footer}
                            </footer>
                        )}
                    </div>
                </div>
            </section>
        </div>
    )
}
