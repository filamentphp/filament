import type { TextProps, TextSize } from '../core/contract'
import { semanticColors, type ColorMap } from '../core/colors'
import { Badge } from './badge'
import { useComponentColor } from './colors'
import { withInputAttributes } from './input-attributes'

const knownSizes: string[] = ['xs', 'sm', 'md', 'lg', 'xl']
const knownWeights: string[] = [
    'thin',
    'extralight',
    'light',
    'normal',
    'medium',
    'semibold',
    'bold',
    'extrabold',
    'black',
]

export function textSizeClass(size: TextSize | null) {
    return size !== null && knownSizes.includes(size) ? ` fi-size-${size}` : ''
}

export const textColors: ColorMap = {
    authored: 'color',
    light: [
        {
            color: {
                shades: 'ascending',
                against: 'surface',
                fallback: 'neutral',
            },
        },
    ],
    dark: [
        {
            color: {
                shades: 'descending',
                against: 'surface',
                fallback: 'neutral',
            },
        },
    ],
}

export function Text({
    content,
    color,
    size,
    weight,
    badge,
    extraAttributes,
}: TextProps) {
    // A browser expression can restore the default after the initial render.
    color ??= 'gray'
    const semantic = semanticColors.includes(color)
    const reference = useComponentColor(badge ? null : color, textColors, {
        themeDefault: semantic,
    })
    const semanticColor = semantic ? color : 'gray'
    weight = weight !== null && knownWeights.includes(weight) ? weight : null

    return (
        <p
            {...withInputAttributes(extraAttributes, {
                ref: badge ? undefined : reference,
                className: `fi-sc-text fi-color-${semanticColor}${textSizeClass(size)}${weight === null ? '' : ` fi-font-${weight}`}`,
            })}
        >
            {badge ? <Badge color={color}>{content}</Badge> : content}
        </p>
    )
}
