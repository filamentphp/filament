import type { TextProps } from '../core/contract'
import { semanticColors } from '../core/colors'
import { useColor } from './colors'

const knownSizes: string[] = ['xs', 'sm', 'md', 'lg', 'xl']
const knownWeights: string[] = ['normal', 'medium', 'semibold', 'bold']

export function Text({ content, color, size, weight, badge }: TextProps) {
    const reference = useColor(color, badge)
    color = semanticColors.includes(color) ? color : 'gray'
    size = size !== null && knownSizes.includes(size) ? size : null
    weight = weight !== null && knownWeights.includes(weight) ? weight : null

    return (
        <p
            ref={reference}
            className={`fi-sc-text fi-color-${color}${size === null ? '' : ` fi-size-${size}`}${weight === null ? '' : ` fi-font-${weight}`}`}
        >
            {badge ? <span className="fi-badge">{content}</span> : content}
        </p>
    )
}
