import { Tooltip, TooltipContent, TooltipTrigger } from '@ui-sdk/react/tooltip'

import type { SchemaIconProps } from '../core/contract'
import { useColor } from './colors'
import { hasIcon, Icon } from './icon'
import { withAttributes } from './input-attributes'
import { textColors } from './text'

export function SchemaIcon({
    icon,
    color,
    size,
    tooltip,
    extraAttributes,
}: SchemaIconProps) {
    const reference = useColor(color ?? 'primary', textColors)
    if (!hasIcon(icon)) return null

    const named = ['aria-label', 'aria-labelledby'].some((name) => {
        const value = extraAttributes?.[name]
        return typeof value === 'string' && value.trim() !== ''
    })
    const graphic = <Icon name={icon} size={size ?? 'md'} />

    if (!tooltip?.trim()) {
        return (
            <span
                {...withAttributes(extraAttributes, {
                    className: 'fi-sc-icon',
                    role: named ? 'img' : undefined,
                    'aria-hidden': named ? undefined : true,
                })}
                ref={reference}
            >
                {graphic}
            </span>
        )
    }

    return (
        <Tooltip type={named ? 'description' : 'label'}>
            <TooltipTrigger
                ref={reference}
                className="fi-sc-icon"
                render={(props) => (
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
                )}
            />
            <TooltipContent className="fi-tooltip">{tooltip}</TooltipContent>
        </Tooltip>
    )
}
