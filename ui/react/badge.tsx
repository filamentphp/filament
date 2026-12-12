import type { ComponentProps } from 'react'

import type { ColorMap } from '../core/colors'
import { useColor } from './colors'
import { useMergedRefs } from './refs'

export type BadgeProps = Omit<ComponentProps<'span'>, 'color'> & {
    color?: string
}

const badgeColors: ColorMap = {
    authored: 'background-color',
    light: [
        {
            'background-color': { shades: 'ascending' },
            color: {
                shades: 'ascending',
                against: 'background-color',
                fallback: 'neutral',
            },
        },
    ],
    dark: [
        {
            'background-color': { shades: 'descending' },
            color: {
                shades: 'descending',
                against: 'background-color',
                fallback: 'neutral',
            },
        },
    ],
}

/** A passive label. Single and paired colors preserve their authored surface. */
export function Badge({
    color = 'gray',
    className,
    ref,
    ...props
}: BadgeProps) {
    const colorReference = useColor(color, badgeColors)
    const reference = useMergedRefs(colorReference, ref)
    return (
        <span
            {...props}
            ref={reference}
            className={`fi-badge${className ? ` ${className}` : ''}`}
        />
    )
}
