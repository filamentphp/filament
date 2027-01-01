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
import { MenuGroup, MenuGroupLabel } from '@ui-sdk/react/menu'
import {
    type ReactNode,
    useEffect,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

import type { NavigationGroup, Panel } from '../core/contract'
import { Dropdown } from './dropdown'
import { Icon } from './icon'
import { Logo } from './logo'
import {
    isNavigationItemActive,
    NavigationMenuItems,
    SidebarItem,
} from './navigation-item'
import { focusPageContent } from './page-navigation'
import { Avatar } from './panel-menu'
import { useTranslations } from './translations'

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

export function SidebarGroup({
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
    const active = group.items.some(isNavigationItemActive)
    const className = active ? 'fi-sidebar-group fi-active' : 'fi-sidebar-group'

    if (collapsed && group.icon && group.label) {
        return (
            <li className={className}>
                <Dropdown
                    className="fi-sidebar-group-dropdown"
                    placement="right-start"
                    tooltip={group.label}
                    trigger={
                        <button
                            type="button"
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
                        </button>
                    }
                >
                    <MenuGroup>
                        <MenuGroupLabel className="fi-dropdown-header">
                            {group.label}
                        </MenuGroupLabel>
                        <NavigationMenuItems items={group.items} />
                    </MenuGroup>
                </Dropdown>
            </li>
        )
    }

    const items = group.items.map((item) => (
        <SidebarItem
            key={item.key ?? item.url ?? item.label}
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
    const t = useTranslations()
    const navigation = useRef<HTMLElement>(null)

    useLayoutEffect(() => {
        const sidebar = navigation.current
        if (!sidebar?.closest('.fi-main-sidebar')) return

        const topbar = sidebar
            .closest('.fi-layout')
            ?.querySelector<HTMLElement>('.fi-topbar-ctn')
        if (!topbar) return
        const footer = sidebar.parentElement?.querySelector<HTMLElement>(
            ':scope > .fi-sidebar-footer',
        )
        const measure = () => {
            sidebar.style.setProperty(
                '--topbar-height',
                `${topbar.offsetHeight}px`,
            )
            sidebar.style.setProperty(
                '--sidebar-footer-height',
                `${footer?.offsetHeight ?? 0}px`,
            )
        }
        measure()
        const observer = new ResizeObserver(measure)
        observer.observe(topbar)
        if (footer) observer.observe(footer)

        // Wait for the stored group preferences before locating the current page.
        const frame = requestAnimationFrame(() => {
            sidebar
                .querySelector(
                    '[aria-current="page"], .fi-sidebar-group.fi-active > .fi-sidebar-group-dropdown-trigger-btn, .fi-sidebar-item:is(.fi-active, .fi-sidebar-item-has-active-child-items) > [aria-haspopup]',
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
            aria-label={t('filament-panels::layout.navigation.label')}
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
    footer,
}: {
    panel: Panel
    container: HTMLElement | null
    footer?: ReactNode
}) {
    const t = useTranslations()
    const [state, setState] = useState<'open' | 'closed' | 'navigated'>(
        'closed',
    )

    useEffect(() => {
        if (state !== 'open') return
        const close = () => setState('navigated')
        document.addEventListener('filament:navigate', close)
        return () => {
            document.removeEventListener('filament:navigate', close)
            // A breakpoint change can remove the trigger. A new layout owns its own focus.
            requestAnimationFrame(() => {
                if (container?.isConnected) focusPageContent()
            })
        }
    }, [state, container])

    return (
        <Dialog
            open={state === 'open'}
            onOpenChange={(open) => setState(open ? 'open' : 'closed')}
        >
            <DialogTrigger
                className="fi-topbar-open-sidebar-btn"
                aria-label={t(
                    'filament-panels::layout.actions.sidebar.open.label',
                )}
            >
                <Icon alias="panels::topbar.open-sidebar-button" size="lg" />
            </DialogTrigger>
            <DialogBackdrop className="fi-sidebar-close-overlay" />
            <DialogContent
                className="fi-sidebar fi-sidebar-open"
                container={container}
                initialFocus="nav a, nav button"
                finalFocus={
                    state === 'navigated' ? '#fi-main-content' : undefined
                }
                onFocus={(event) => {
                    // The focus trap wraps to the last link without scrolling it into view.
                    if (event.target.matches(':focus-visible')) {
                        event.target.scrollIntoView({ block: 'nearest' })
                    }
                }}
            >
                <header className="fi-sidebar-header">
                    <DialogTitle
                        className="fi-logo"
                        aria-label={panel.brandName}
                    >
                        <Logo panel={panel} />
                    </DialogTitle>
                    <DialogClose
                        className="fi-topbar-close-sidebar-btn"
                        aria-label={t(
                            'filament-panels::layout.actions.sidebar.close.label',
                        )}
                    >
                        <Icon
                            alias="panels::topbar.close-sidebar-button"
                            size="md"
                        />
                    </DialogClose>
                </header>
                <SidebarNavigation panel={panel} />
                {footer && <div className="fi-sidebar-footer">{footer}</div>}
            </DialogContent>
        </Dialog>
    )
}
