import { Link } from '@inertiajs/react'
import { MenuGroup, MenuGroupLabel } from '@ui-sdk/react/menu'
import { type ReactNode, useState } from 'react'

import type { NavigationItem } from '../core/contract'
import { Badge } from './badge'
import { Dropdown, DropdownItem, useActionGroup } from './dropdown'
import { Icon } from './icon'
import { isSafeUrl } from './infolists/entry'
import { withAttributes } from './input-attributes'
import { Avatar } from './panel-menu'
import { withTooltip } from './tooltip'

// Inertia replaces the drawer and its trigger on a visit. Leave any destination autofocus alone.
export function focusPageContent() {
    requestAnimationFrame(() => {
        if (document.activeElement === document.body) {
            document
                .getElementById('fi-main-content')
                ?.focus({ preventScroll: true })
        }
    })
}

export function isNavigationItemActive(item: NavigationItem): boolean {
    return item.active || !!item.childItems?.some(isNavigationItemActive)
}

export function ItemContent({
    icon,
    label,
    hook = 'fi-topbar-item',
    iconSize = 'sm',
    item,
}: {
    icon?: string
    label: string
    hook?: string
    iconSize?: 'sm' | 'md'
    item?: NavigationItem
}) {
    return (
        <>
            {icon && (
                <Icon name={icon} size={iconSize} className={`${hook}-icon`} />
            )}
            <span className={`${hook}-label`}>{label}</span>
            {item?.badge && (
                <Badge color={item.badgeColor ?? 'primary'}>{item.badge}</Badge>
            )}
        </>
    )
}

function link(
    item: NavigationItem,
    className?: string,
    children?: ReactNode,
    collapsed = false,
) {
    if (!isSafeUrl(item.url)) return null

    const props = {
        href: item.url,
        'aria-current': item.active ? ('page' as const) : undefined,
        'aria-label': collapsed ? item.label : undefined,
        className,
        children,
    }

    return item.custom ? (
        <a
            {...withAttributes(item.extraAttributes, {
                ...props,
                target: item.openUrlInNewTab ? '_blank' : undefined,
                rel: item.openUrlInNewTab ? 'noopener noreferrer' : undefined,
            })}
        />
    ) : (
        <Link {...props} onSuccess={focusPageContent} />
    )
}

function ItemMenu({
    item,
    container,
    children,
}: {
    item: NavigationItem
    container?: HTMLElement | null
    children: ReactNode
}) {
    const trigger = (
        <button
            {...withAttributes(item.url ? undefined : item.extraAttributes, {
                type: 'button' as const,
                'aria-label': container === undefined ? item.label : undefined,
                className:
                    container === undefined
                        ? 'fi-sidebar-item-btn'
                        : 'fi-topbar-item-btn',
            })}
        >
            {children}
        </button>
    )

    return (
        <Dropdown
            trigger={trigger}
            tooltip={container === undefined ? item.label : item.badgeTooltip}
            className={
                container === undefined
                    ? 'fi-sidebar-group-dropdown'
                    : 'fi-topbar-group-menu'
            }
            container={container}
            placement={container === undefined ? 'right-start' : 'bottom'}
        >
            {item.url || container === undefined ? (
                <NavigationMenuItem item={item} />
            ) : (
                <NavigationMenuItems items={item.childItems ?? []} />
            )}
        </Dropdown>
    )
}

export function TopbarItem({
    item,
    container = null,
}: {
    item: NavigationItem
    container?: HTMLElement | null
}) {
    const content = (
        <ItemContent item={item} label={item.label} icon={item.icon} />
    )
    const anchor = link(item, 'fi-topbar-item-btn', content)

    if (!anchor && !item.childItems?.length) return null

    return (
        <li
            className={
                isNavigationItemActive(item)
                    ? 'fi-topbar-item fi-active'
                    : 'fi-topbar-item'
            }
        >
            {item.childItems?.length ? (
                <ItemMenu item={item} container={container}>
                    {content}
                    <Icon
                        alias="panels::topbar.group.toggle-button"
                        size="sm"
                        className="fi-topbar-group-toggle-icon"
                    />
                </ItemMenu>
            ) : (
                anchor && withTooltip(anchor, item.badgeTooltip)
            )}
        </li>
    )
}

export function NavigationMenuItems({ items }: { items: NavigationItem[] }) {
    return items.map((item) => (
        <NavigationMenuItem
            key={item.key ?? item.url ?? item.label}
            item={item}
        />
    ))
}

export function NavigationMenuItem({ item }: { item: NavigationItem }) {
    const menu = useActionGroup()
    const active = isNavigationItemActive(item)
    const anchor = link(item)
    const entry =
        anchor &&
        withTooltip(
            <DropdownItem
                render={anchor}
                className={active ? 'fi-active' : undefined}
                icon={item.icon}
                badge={item.badge}
                badgeColor={item.badgeColor ?? 'primary'}
            >
                {item.label}
            </DropdownItem>,
            item.badgeTooltip,
            { side: 'inline-end', container: menu?.tooltips },
        )

    if (!item.childItems?.length) return entry

    return (
        <MenuGroup
            className="fi-dropdown-list"
            aria-label={item.label}
            aria-description={entry ? undefined : item.badgeTooltip}
        >
            {entry ??
                withTooltip(
                    <MenuGroupLabel
                        {...withAttributes(item.extraAttributes, {
                            className: active
                                ? 'fi-dropdown-list-item fi-active'
                                : 'fi-dropdown-list-item',
                        })}
                    >
                        <ItemContent
                            item={item}
                            label={item.label}
                            icon={item.icon}
                            hook="fi-dropdown-list-item"
                            iconSize="md"
                        />
                    </MenuGroupLabel>,
                    item.badgeTooltip,
                    { side: 'inline-end', container: menu?.tooltips },
                )}
            <NavigationMenuItems items={item.childItems} />
        </MenuGroup>
    )
}

export function SidebarItem({
    item,
    collapsed = false,
    hideIcon = false,
}: {
    item: NavigationItem
    collapsed?: boolean
    hideIcon?: boolean
}) {
    const [expanded, setExpanded] = useState(true)
    const active = isNavigationItemActive(item)
    const hasChildren = !!item.childItems?.length
    const content = collapsed ? (
        <Icon
            name={item.icon ?? ''}
            size="md"
            className="fi-sidebar-item-icon"
            fallback={
                <Avatar name={item.label} className="fi-sidebar-item-icon" />
            }
        />
    ) : (
        <ItemContent
            item={item}
            label={item.label}
            hook="fi-sidebar-item"
            iconSize="md"
            icon={hideIcon ? undefined : item.icon}
        />
    )
    const anchor = link(item, 'fi-sidebar-item-btn', content, collapsed)

    if (!anchor && !hasChildren) return null

    return (
        <li
            className={[
                'fi-sidebar-item',
                item.active && 'fi-active',
                !item.active &&
                    active &&
                    'fi-sidebar-item-has-active-child-items',
                item.url && 'fi-sidebar-item-has-url',
            ]
                .filter(Boolean)
                .join(' ')}
        >
            {collapsed && hasChildren ? (
                <ItemMenu item={item}>{content}</ItemMenu>
            ) : anchor ? (
                withTooltip(anchor, collapsed ? item.label : item.badgeTooltip)
            ) : (
                withTooltip(
                    <button
                        {...withAttributes(item.extraAttributes, {
                            type: 'button' as const,
                            className: 'fi-sidebar-item-btn',
                            'aria-expanded': expanded,
                            onClick: () => setExpanded(!expanded),
                        })}
                    >
                        {content}
                        <Icon
                            alias="panels::topbar.group.toggle-button"
                            size="sm"
                        />
                    </button>,
                    item.badgeTooltip,
                )
            )}
            {!collapsed && hasChildren && (anchor ? active : expanded) && (
                <ul className="fi-sidebar-sub-group-items">
                    {item.childItems?.map((child) => (
                        <SidebarItem
                            key={child.key ?? child.url ?? child.label}
                            item={child}
                            hideIcon={hideIcon}
                        />
                    ))}
                </ul>
            )}
        </li>
    )
}
