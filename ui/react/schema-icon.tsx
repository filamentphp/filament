import { semanticColors } from '../core/colors'
import type { SchemaIconProps } from '../core/contract'
import { useComponentColor } from './colors'
import { hasIcon, Icon } from './icon'
import { withAttributes } from './input-attributes'
import { textColors } from './text'
import { withTooltip } from './tooltip'

export function SchemaIcon({
    icon,
    color,
    size,
    tooltip,
    extraAttributes,
}: SchemaIconProps) {
    // A browser expression can restore the default after the initial render.
    color ??= 'primary'
    // Semantic colors take the theme's text shades, as the text beside the icon does.
    const semantic = semanticColors.includes(color)
    const reference = useComponentColor(color, textColors, {
        themeDefault: semantic,
    })
    if (!hasIcon(icon)) return null

    const className = `fi-sc-icon fi-color-${semantic ? color : 'gray'}`

    const named = ['aria-label', 'aria-labelledby'].some((name) => {
        const value = extraAttributes?.[name]
        return typeof value === 'string' && value.trim() !== ''
    })
    const graphic = <Icon name={icon} size={size ?? 'md'} />

    if (!tooltip?.trim()) {
        return (
            <span
                {...withAttributes(extraAttributes, {
                    className,
                    role: named ? 'img' : undefined,
                    'aria-hidden': named ? undefined : true,
                })}
                ref={reference}
            >
                {graphic}
            </span>
        )
    }

    // A `<span>` tooltip, since a custom component may put the icon inside a paragraph.
    return withTooltip(
        (props) => (
            <span
                {...withAttributes(extraAttributes, {
                    ...props,
                    type: undefined,
                    role: 'img',
                    tabIndex: 0,
                })}
            >
                {graphic}
            </span>
        ),
        tooltip,
        {
            type: named ? 'description' : 'label',
            triggerProps: { ref: reference, className },
        },
    )
}
