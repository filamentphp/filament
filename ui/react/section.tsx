import { type ReactNode, useContext, useId } from 'react'

import type { SectionProps } from '../core/contract'
import {
    DisabledFieldsetContext,
    Disclosure,
    DisclosurePanel,
    DisclosureTrigger,
} from './disclosure'

export function Section({
    heading,
    description,
    headingLevel = 'h2',
    aside = false,
    collapsible = false,
    collapsed = false,
    collapsePersistenceKey,
    componentKey,
    children,
    header,
    footer,
}: SectionProps & {
    componentKey?: string
    children?: ReactNode
    header?: ReactNode
    footer?: ReactNode
}) {
    const headingId = useId()
    const descriptionId = useId()
    const hasHeading = Boolean(heading?.trim())
    const hasDescription = Boolean(description?.trim())
    const inDisabledFieldset = useContext(DisabledFieldsetContext)
    // An empty body hides the trigger without forcing a closed disclosure open.
    const showToggle =
        collapsible && !inDisabledFieldset && Boolean(children || footer)
    const hasHeader =
        hasHeading || hasDescription || Boolean(header) || showToggle
    // Expressions can change props in the browser. Never use an arbitrary element name.
    const Heading = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'].includes(headingLevel)
        ? headingLevel
        : 'h2'

    return (
        <Disclosure
            className="fi-section"
            collapsible={collapsible}
            collapsed={collapsed}
            collapsePersistenceKey={collapsePersistenceKey}
            componentKey={componentKey}
            render={
                <section
                    data-aside={aside && hasHeader ? '' : undefined}
                    aria-labelledby={hasHeading ? headingId : undefined}
                    aria-describedby={
                        hasDescription ? descriptionId : undefined
                    }
                />
            }
        >
            {hasHeader && (
                <header className="fi-section-header">
                    {hasHeading && (
                        <Heading
                            id={headingId}
                            className="fi-section-header-heading"
                        >
                            {heading}
                        </Heading>
                    )}
                    {hasDescription && (
                        <p
                            id={descriptionId}
                            className="fi-section-header-description"
                        >
                            {description}
                        </p>
                    )}
                    {showToggle && (
                        <DisclosureTrigger
                            className="fi-section-toggle"
                            aria-labelledby={hasHeading ? headingId : undefined}
                            aria-label={
                                hasHeading ? undefined : 'Toggle section'
                            }
                        >
                            <svg
                                viewBox="0 0 20 20"
                                fill="none"
                                aria-hidden="true"
                            >
                                <path
                                    d="m6 8 4 4 4-4"
                                    stroke="currentColor"
                                    strokeWidth="1.5"
                                    strokeLinecap="round"
                                    strokeLinejoin="round"
                                />
                            </svg>
                        </DisclosureTrigger>
                    )}
                    {header && (
                        <div className="fi-section-header-content">
                            {header}
                        </div>
                    )}
                </header>
            )}
            {(children || footer) && (
                <DisclosurePanel className="fi-section-body">
                    {children && (
                        <div className="fi-section-content">{children}</div>
                    )}
                    {footer && (
                        <div className="fi-section-footer">{footer}</div>
                    )}
                </DisclosurePanel>
            )}
        </Disclosure>
    )
}
