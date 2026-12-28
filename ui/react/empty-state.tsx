import { type ReactNode, useId } from 'react'

import type { EmptyStateProps } from '../core/contract'
import { badgeColors } from './badge'
import { useColor } from './colors'
import { hasIcon, Icon } from './icon'
import { withAttributes } from './input-attributes'
import { useInlineContent } from './rich-content'

export function EmptyState({
    heading,
    description,
    headingLevel = 'h2',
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
    const Heading = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'].includes(headingLevel)
        ? headingLevel
        : 'h2'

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
