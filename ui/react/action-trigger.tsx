import { Tooltip, TooltipContent, TooltipTrigger } from '@ui-sdk/react/tooltip'
import type { ReactElement, ReactNode } from 'react'

import type { ActionTriggerProps } from '../core/contract'
import type { IconAlias } from '../core/icon-aliases'
import { Badge } from './badge'
import { hasIcon, Icon } from './icon'

export function actionAttributes(
    attributes: ActionTriggerProps['extraAttributes'],
) {
    return Object.fromEntries(
        Object.entries(attributes ?? {})
            .filter(([key]) =>
                /^(?:id|title|aria-describedby|data-(?!fi-)[\w-]+)$/.test(key),
            )
            .map(([key, value]) => [key, value === true ? '' : value]),
    )
}

/** Draws the icon, label and badge of an action's or a group's trigger, and the styling of its kind. */
export function actionTrigger(
    {
        trigger = 'button',
        icon,
        size,
        outlined,
        hiddenLabel,
        iconPosition,
        iconSize,
        labeledFrom,
        badge,
        badgeColor,
    }: Omit<ActionTriggerProps, 'label'>,
    {
        text,
        color,
        inMenu = false,
        defaultIcon,
        after,
    }: {
        text: string
        color: string
        /** A menu item always shows its label. Actions in a group's menu are always dropdown items. */
        inMenu?: boolean
        defaultIcon?: IconAlias
        after?: ReactNode
    },
) {
    const menuItem = inMenu || trigger === 'dropdownItem'
    const iconOnly = (trigger === 'iconButton' || hiddenLabel) && !menuItem
    // A label's icon stays near its cap height; an icon alone fills more of the button.
    const iconProps = {
        size:
            iconSize ??
            (!iconOnly
                ? size === 'lg' || size === 'xl'
                    ? 'md'
                    : 'sm'
                : size === 'xs'
                  ? 'sm'
                  : size === 'xl'
                    ? 'lg'
                    : size),
        className: `fi-btn-icon fi-icon-${iconPosition === 'after' ? 'after' : 'before'}`,
        fallback: iconOnly || labeledFrom ? text : null,
    } as const
    const graphic = hasIcon(icon) ? (
        <Icon name={icon} {...iconProps} />
    ) : defaultIcon && !menuItem ? (
        <Icon alias={defaultIcon} {...iconProps} />
    ) : null
    const label =
        iconOnly && graphic ? null : labeledFrom && graphic && !menuItem ? (
            <span className="fi-btn-label" data-from={labeledFrom}>
                {text}
            </span>
        ) : (
            text
        )

    return {
        content: (
            <>
                {iconPosition !== 'after' && graphic}
                {label}
                {iconPosition === 'after' && graphic}
                {badge != null && badge !== '' && (
                    <>
                        {/* Keeps the label and badge apart in the accessible text. */}{' '}
                        <Badge color={badgeColor ?? color}>{badge}</Badge>
                    </>
                )}
                {after}
            </>
        ),
        size,
        variant:
            trigger === 'badge'
                ? ('badge' as const)
                : trigger === 'link' || outlined
                  ? ('outlined' as const)
                  : ('solid' as const),
        className: [
            trigger === 'link' && 'fi-btn-link',
            iconOnly && graphic && 'fi-btn-icon-only',
        ]
            .filter(Boolean)
            .join(' '),
    }
}

/** Includes a visible badge in the accessible name, so it matches the trigger's text. */
export function withBadge(name: string, badge?: string | number | null) {
    return badge == null || badge === '' ? name : `${name} ${badge}`
}

/** Adds a trigger's tooltip, when it has one. */
export function withTooltip(
    control: ReactElement,
    tooltip?: string | null,
    /** Where to render the tooltip, such as outside a menu, whose items can't contain one. */
    container?: HTMLElement | null,
) {
    if (!tooltip) return control
    return (
        <Tooltip>
            <TooltipTrigger render={control} />
            <TooltipContent
                className="fi-btn-tooltip"
                container={container ?? undefined}
            >
                {tooltip}
            </TooltipContent>
        </Tooltip>
    )
}
