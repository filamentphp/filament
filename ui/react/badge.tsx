import { mergeProps } from '@ui-sdk/react/primitive'
import type { ComponentProps } from 'react'

import type { ColorMap } from '../core/colors'
import { useColor } from './colors'

export type BadgeProps = Omit<ComponentProps<'span'>, 'color'> & {
    color?: string
}

export const badgeColors: ColorMap = {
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

    return (
        <span
            {...props}
            {...mergeProps({ ref: colorReference }, { ref })}
            className={`fi-badge${className ? ` ${className}` : ''}`}
        />
    )
}
