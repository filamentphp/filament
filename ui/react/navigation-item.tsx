import { Link } from '@inertiajs/react'
import { MenuItem } from '@ui-sdk/react/menu'

import type { NavigationItem } from '../core/contract'
import { Icon } from './icon'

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

export function ItemContent({
    icon,
    label,
    hook = 'fi-topbar-item',
    iconSize = 'sm',
}: {
    icon?: string
    label: string
    hook?: string
    iconSize?: 'sm' | 'md'
}) {
    return (
        <>
            {icon && (
                <Icon name={icon} size={iconSize} className={`${hook}-icon`} />
            )}
            <span className={`${hook}-label`}>{label}</span>
        </>
    )
}

export function TopbarItem({ item }: { item: NavigationItem }) {
    return (
        <li
            className={
                item.active ? 'fi-topbar-item fi-active' : 'fi-topbar-item'
            }
        >
            <Link
                href={item.url}
                onSuccess={focusPageContent}
                className="fi-topbar-item-btn"
                aria-current={item.active ? 'page' : undefined}
            >
                <ItemContent icon={item.icon} label={item.label} />
            </Link>
        </li>
    )
}

export function NavigationMenuItem({ item }: { item: NavigationItem }) {
    return (
        <MenuItem
            className={
                item.active
                    ? 'fi-dropdown-list-item fi-active'
                    : 'fi-dropdown-list-item'
            }
            label={item.label}
            render={
                <Link
                    href={item.url}
                    onSuccess={focusPageContent}
                    aria-current={item.active ? 'page' : undefined}
                />
            }
        >
            <ItemContent
                icon={item.icon}
                label={item.label}
                hook="fi-dropdown-list-item"
                iconSize="md"
            />
        </MenuItem>
    )
}
