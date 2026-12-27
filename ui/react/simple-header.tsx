import type { ReactNode } from 'react'

import type { SimpleHeaderProps } from '../core/contract'
import { withAttributes } from './input-attributes'

export function SimpleHeader({
    heading,
    logo,
    extraAttributes,
    children,
}: SimpleHeaderProps & { children?: ReactNode }) {
    return (
        <header
            {...withAttributes(extraAttributes, {
                className: 'fi-simple-header',
            })}
        >
            {logo && <div className="fi-logo">{logo}</div>}
            <h1 className="fi-simple-header-heading">{heading}</h1>
            {children && (
                <div className="fi-simple-header-subheading">{children}</div>
            )}
        </header>
    )
}
