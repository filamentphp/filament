import type { ReactNode } from 'react'

import type { SectionProps } from '../core/contract'

export function Section({
    heading,
    description,
    children,
}: SectionProps & { children?: ReactNode }) {
    return (
        <section className="fi-section">
            <header className="fi-section-header">
                <h2 className="fi-section-header-heading">{heading}</h2>
                {description && (
                    <p className="fi-section-header-description">
                        {description}
                    </p>
                )}
            </header>
            {children && <div className="fi-section-content">{children}</div>}
        </section>
    )
}
