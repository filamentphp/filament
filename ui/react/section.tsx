import { type ReactNode, useId } from 'react'

import type { SectionProps } from '../core/contract'

export function Section({
    heading,
    description,
    headingLevel = 'h2',
    aside = false,
    children,
    header,
    footer,
}: SectionProps & {
    children?: ReactNode
    header?: ReactNode
    footer?: ReactNode
}) {
    const headingId = useId()
    const descriptionId = useId()
    const hasHeading = Boolean(heading?.trim())
    const hasDescription = Boolean(description?.trim())
    const hasHeader = hasHeading || hasDescription || Boolean(header)
    // Expressions can change props in the browser. Never use an arbitrary element name.
    const Heading = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'].includes(headingLevel)
        ? headingLevel
        : 'h2'

    return (
        <section
            className="fi-section"
            data-aside={aside && hasHeader ? '' : undefined}
            aria-labelledby={hasHeading ? headingId : undefined}
            aria-describedby={hasDescription ? descriptionId : undefined}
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
                    {header && (
                        <div className="fi-section-header-content">
                            {header}
                        </div>
                    )}
                </header>
            )}
            {(children || footer) && (
                <div className="fi-section-body">
                    {children && (
                        <div className="fi-section-content">{children}</div>
                    )}
                    {footer && (
                        <div className="fi-section-footer">{footer}</div>
                    )}
                </div>
            )}
        </section>
    )
}
