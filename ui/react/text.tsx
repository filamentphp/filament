import type { TextProps } from '../core/contract'

const knownColors: string[] = [
    'gray',
    'primary',
    'success',
    'info',
    'warning',
    'danger',
]
const knownSizes: string[] = ['xs', 'sm', 'md', 'lg', 'xl']
const knownWeights: string[] = ['normal', 'medium', 'semibold', 'bold']

export function Text({ content, color, size, weight, badge }: TextProps) {
    color = knownColors.includes(color) ? color : 'gray'
    size = size !== null && knownSizes.includes(size) ? size : null
    weight = weight !== null && knownWeights.includes(weight) ? weight : null

    return (
        <p
            className={`fi-sc-text fi-color-${color}${size === null ? '' : ` fi-size-${size}`}${weight === null ? '' : ` fi-font-${weight}`}`}
        >
            {badge ? <span className="fi-badge">{content}</span> : content}
        </p>
    )
}
