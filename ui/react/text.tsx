import type { TextProps } from '../core/contract'

export function Text({ content }: TextProps) {
    return <p className="fi-sc-text">{content}</p>
}
