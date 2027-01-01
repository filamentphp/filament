import { type ReactNode, useContext } from 'react'

import type { SimpleHeaderProps } from '../core/contract'
import { withAttributes } from './input-attributes'
import { BrandingContext, Logo } from './logo'

export function SimpleHeader({
    heading,
    logo,
    extraAttributes,
    children,
}: SimpleHeaderProps & { children?: ReactNode }) {
    const branding = useContext(BrandingContext)

    return (
        <header
            {...withAttributes(extraAttributes, {
                className: 'fi-simple-header',
            })}
        >
            {logo && branding && (
                <div className="fi-logo">
                    <Logo panel={branding} />
                </div>
            )}
            <h1 className="fi-simple-header-heading">{heading}</h1>
            {children && (
                <div className="fi-simple-header-subheading">{children}</div>
            )}
        </header>
    )
}
