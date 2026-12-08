import type { TextProps } from '../core/contract'

export function Text({ content, color, size, weight, badge }: TextProps) {
    return (
        <p
            className={`fi-sc-text fi-color-${color} fi-size-${size} fi-font-${weight}`}
        >
            {badge ? <span className="fi-badge">{content}</span> : content}
        </p>
    )
}
