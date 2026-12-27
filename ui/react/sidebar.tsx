import { Link, router } from '@inertiajs/react'
import {
    Collapsible,
    CollapsiblePanel,
    CollapsibleTrigger,
} from '@ui-sdk/react/collapsible'
import {
    Dialog,
    DialogBackdrop,
    DialogClose,
    DialogContent,
    DialogTitle,
    DialogTrigger,
} from '@ui-sdk/react/dialog'
import {
    Menu,
    MenuContent,
    MenuGroup,
    MenuGroupLabel,
    MenuItem,
    MenuTrigger,
} from '@ui-sdk/react/menu'
import { useEffect, useLayoutEffect, useRef, useState } from 'react'

import type { NavigationGroup, NavigationItem, Panel } from '../core/contract'
import { Icon } from './icon'
import { Avatar } from './panel-menu'
import { withTooltip } from './tooltip'

export function useSidebarPreference(panel: string, group?: string) {
    const key = `filament:sidebar:${JSON.stringify([panel, group])}`
    const [choice, setChoice] = useState<boolean>()

    useLayoutEffect(() => {
        try {
            const stored = localStorage.getItem(key)
            setChoice(
                stored === 'true' || stored === 'false'
                    ? stored === 'true'
                    : undefined,
            )
        } catch {
            setChoice(undefined)
        }
    }, [key])

    function remember(collapsed: boolean) {
        setChoice(collapsed)
        try {
            localStorage.setItem(key, String(collapsed))
        } catch {
            // Storage may be unavailable in private browsing.
        }
    }

    return [choice, remember] as const
}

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

export function NavigationMenuItems({ items }: { items: NavigationItem[] }) {
    return items.map((item) => (
        <MenuItem
            key={item.url}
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
            {item.icon && (
                <Icon
                    name={item.icon}
                    size="md"
                    className="fi-dropdown-list-item-icon"
                />
            )}
            <span className="fi-dropdown-list-item-label">{item.label}</span>
        </MenuItem>
    ))
}

function SidebarItem({
    item,
    collapsed,
    hideIcon,
}: {
    item: NavigationItem
    collapsed: boolean
    hideIcon: boolean
}) {
    const fallback = collapsed ? (
        <Avatar name={item.label} className="fi-sidebar-item-icon" />
    ) : null

    return (
        <li
            className={
                item.active ? 'fi-sidebar-item fi-active' : 'fi-sidebar-item'
            }
        >
            {withTooltip(
                <Link
                    href={item.url}
                    className="fi-sidebar-item-btn"
                    onSuccess={focusPageContent}
                    aria-current={item.active ? 'page' : undefined}
                    aria-label={collapsed ? item.label : undefined}
                >
                    {item.icon && !hideIcon ? (
                        <Icon
                            name={item.icon}
                            size="md"
                            className="fi-sidebar-item-icon"
                            fallback={fallback}
                        />
                    ) : (
                        fallback
                    )}
                    {!collapsed && (
                        <span className="fi-sidebar-item-label">
                            {item.label}
                        </span>
                    )}
                </Link>,
                collapsed ? item.label : undefined,
            )}
        </li>
    )
}

function SidebarGroup({
    group,
    panelId,
    collapsed,
}: {
    group: NavigationGroup
    panelId: string
    collapsed: boolean
}) {
    const [choice, remember] = useSidebarPreference(
        panelId,
        group.key ?? group.label,
    )
    const active = group.items.some((item) => item.active)
    const className = active ? 'fi-sidebar-group fi-active' : 'fi-sidebar-group'

    if (collapsed && group.icon && group.label) {
        return (
            <li className={className}>
                <Menu>
                    {withTooltip(
                        <MenuTrigger
                            className="fi-sidebar-group-dropdown-trigger-btn"
                            aria-label={group.label}
                        >
                            <Icon
                                name={group.icon}
                                size="md"
                                fallback={
                                    <Avatar
                                        name={group.label}
                                        className="fi-sidebar-item-icon"
                                    />
                                }
                            />
                        </MenuTrigger>,
                        group.label,
                    )}
                    <MenuContent
                        className="fi-dropdown-panel fi-sidebar-group-dropdown"
                        side="inline-end"
                        align="start"
                    >
                        <MenuGroup>
                            <MenuGroupLabel className="fi-dropdown-header">
                                {group.label}
                            </MenuGroupLabel>
                            <NavigationMenuItems items={group.items} />
                        </MenuGroup>
                    </MenuContent>
                </Menu>
            </li>
        )
    }

    const items = group.items.map((item) => (
        <SidebarItem
            key={item.url}
            item={item}
            collapsed={collapsed}
            hideIcon={!!group.icon}
        />
    ))
    const heading = !collapsed && group.label && (
        <>
            {group.icon && <Icon name={group.icon} size="md" />}
            <span className="fi-sidebar-group-label">{group.label}</span>
        </>
    )

    if (!heading || active || group.collapsible === false) {
        return (
            <li className={className}>
                {heading && (
                    <div className="fi-sidebar-group-btn">{heading}</div>
                )}
                <ul className="fi-sidebar-group-items">{items}</ul>
            </li>
        )
    }

    return (
        <Collapsible
            render={<li />}
            className="fi-sidebar-group fi-collapsible"
            open={!(choice ?? group.collapsed)}
            onOpenChange={(open) => remember(!open)}
        >
            <CollapsibleTrigger className="fi-sidebar-group-btn">
                {heading}
                <Icon
                    alias="panels::sidebar.group.collapse-button"
                    size="sm"
                    className="fi-sidebar-group-collapse-btn"
                />
            </CollapsibleTrigger>
            <CollapsiblePanel
                className="fi-sidebar-group-items"
                render={<ul />}
            >
                {items}
            </CollapsiblePanel>
        </Collapsible>
    )
}

export function SidebarNavigation({
    panel,
    collapsed = false,
}: {
    panel: Panel
    collapsed?: boolean
}) {
    const navigation = useRef<HTMLElement>(null)

    useLayoutEffect(() => {
        const sidebar = navigation.current
        if (!sidebar?.closest('.fi-main-sidebar')) return

        const topbar = sidebar
            .closest('.fi-layout')
            ?.querySelector<HTMLElement>('.fi-topbar-ctn')
        if (!topbar) return
        const measure = () => {
            sidebar.style.setProperty(
                '--topbar-height',
                `${topbar.offsetHeight}px`,
            )
        }
        measure()
        const observer = new ResizeObserver(measure)
        observer.observe(topbar)

        // Wait for the stored group preferences before locating the current page.
        const frame = requestAnimationFrame(() => {
            sidebar
                .querySelector(
                    '[aria-current="page"], .fi-sidebar-group.fi-active > .fi-sidebar-group-dropdown-trigger-btn',
                )
                ?.scrollIntoView({ block: 'nearest' })
        })
        return () => {
            observer.disconnect()
            cancelAnimationFrame(frame)
        }
    }, [collapsed])

    return (
        <nav
            ref={navigation}
            className="fi-sidebar-nav"
            aria-label="Sidebar navigation"
        >
            <ul className="fi-sidebar-nav-groups">
                {panel.navigation.map((group) => (
                    <SidebarGroup
                        key={group.key ?? group.label ?? ''}
                        panelId={panel.id}
                        group={group}
                        collapsed={collapsed}
                    />
                ))}
            </ul>
        </nav>
    )
}

export function MobileSidebar({
    panel,
    container,
}: {
    panel: Panel
    container: HTMLElement | null
}) {
    const [open, setOpen] = useState(false)

    useEffect(() => {
        if (!open) return
        const unsubscribe = router.on('navigate', () => setOpen(false))
        return () => {
            unsubscribe()
            // A replacement visit can remove the open drawer without firing `navigate`.
            focusPageContent()
        }
    }, [open])

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger
                className="fi-topbar-open-sidebar-btn"
                aria-label="Open navigation"
            >
                <Icon alias="panels::topbar.open-sidebar-button" size="lg" />
            </DialogTrigger>
            <DialogBackdrop className="fi-sidebar-close-overlay" />
            <DialogContent
                className="fi-sidebar fi-sidebar-open"
                container={container}
                initialFocus="nav a, nav button"
                onFocus={(event) => {
                    // The focus trap wraps to the last link without scrolling it into view.
                    if (event.target.matches(':focus-visible')) {
                        event.target.scrollIntoView({ block: 'nearest' })
                    }
                }}
            >
                <header className="fi-sidebar-header">
                    <DialogTitle>{panel.brandName}</DialogTitle>
                    <DialogClose
                        className="fi-topbar-close-sidebar-btn"
                        aria-label="Close navigation"
                    >
                        <Icon
                            alias="panels::topbar.close-sidebar-button"
                            size="md"
                        />
                    </DialogClose>
                </header>
                <SidebarNavigation panel={panel} />
            </DialogContent>
        </Dialog>
    )
}
