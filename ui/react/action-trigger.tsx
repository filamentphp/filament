import type { ComponentProps, ReactElement, ReactNode } from 'react'

import type { ActionTriggerProps } from '../core/contract'
import type { IconAlias } from '../core/icon-aliases'
import { Badge } from './badge'
import { Button, type ButtonProps } from './button'
import { hasIcon, Icon } from './icon'
import { LoadingIndicator } from './loading-indicator'
import { withTooltip } from './tooltip'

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
        loading = false,
        defaultIcon,
        after,
    }: {
        text: string
        color: string
        /** A menu item always shows its label. Actions in a group's menu are always dropdown items. */
        inMenu?: boolean
        loading?: boolean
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
        ) : loading ? (
            <span>{text}</span>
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
                {loading && <LoadingIndicator aria-hidden />}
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
            trigger === 'link' && 'fi-link fi-btn-link',
            iconOnly && graphic && 'fi-icon-btn fi-btn-icon-only',
        ]
            .filter(Boolean)
            .join(' '),
    }
}

/** Includes a visible badge in the accessible name, so it matches the trigger's text. */
export function withBadge(name: string, badge?: string | number | null) {
    return badge == null || badge === '' ? name : `${name} ${badge}`
}

export type IconButtonProps = Omit<ButtonProps, 'children' | 'className'> & {
    label: string
    icon: string
    tooltip?: string | null
    className?: string
} & Pick<ActionTriggerProps, 'badge' | 'badgeColor' | 'iconSize'>

/** Names an icon-only action independently of its tooltip. */
export function IconButton({
    label,
    icon,
    tooltip,
    badge,
    badgeColor,
    iconSize,
    color = 'gray',
    className,
    ...props
}: IconButtonProps) {
    const look = actionTrigger(
        {
            trigger: 'iconButton',
            icon,
            iconSize,
            badge,
            badgeColor,
            size: props.size,
        },
        { text: label, color },
    )
    return withTooltip(
        <Button
            aria-label={withBadge(label, badge)}
            {...props}
            color={color}
            className={[look.className, className].filter(Boolean).join(' ')}
        >
            {look.content}
        </Button>,
        tooltip,
    )
}

export type Destination =
    | ({ href: string; render?: never } & Pick<
          ComponentProps<'a'>,
          'ref' | 'target' | 'rel'
      >)
    | {
          href?: never
          render?: ReactElement
          ref?: ButtonProps['ref']
          target?: never
          rel?: never
      }

export function linkAttributes({
    href,
    render,
    ref,
    target,
    rel,
    ...props
}: Destination & Omit<ButtonProps, 'ref' | 'render'>): ButtonProps {
    return href === undefined
        ? { ...props, render, ref }
        : {
              ...props,
              render: <a href={href} ref={ref} target={target} rel={rel} />,
          }
}

export type LinkProps = Omit<
    ButtonProps,
    'className' | 'render' | 'variant' | 'ref'
> &
    Destination & {
        className?: string
    }

/** Inline text that navigates to a URL or runs a command. */
export function Link({ className, ...props }: LinkProps) {
    return (
        <Button
            {...linkAttributes(props)}
            variant="outlined"
            className={['fi-link fi-btn-link', className]
                .filter(Boolean)
                .join(' ')}
        />
    )
}
