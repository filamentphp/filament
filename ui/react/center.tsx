import type { ReactNode } from 'react'

import type { CenterProps } from '../core/contract'
import { withAttributes } from './input-attributes'

export function Center({
    maxWidth,
    extraAttributes,
    children,
}: CenterProps & { children?: ReactNode }) {
    return (
        <div
            {...withAttributes(extraAttributes, { className: 'fi-sc-center' })}
        >
            <div
                className={[
                    'fi-sc-center-content',
                    maxWidth && `fi-width-${maxWidth}`,
                ]
                    .filter(Boolean)
                    .join(' ')}
            >
                {children}
            </div>
        </div>
    )
}
