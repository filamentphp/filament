import { Head, Link } from '@inertiajs/react'
import { type ReactNode, useLayoutEffect, useState } from 'react'

import type { Page, Panel } from '../core/contract'
import { DatabaseNotifications } from './database-notifications'
import { Dropdown } from './dropdown'
import { GlobalSearch } from './global-search'
import { Icon } from './icon'
import { Logo } from './logo'
import {
    isNavigationItemActive,
    ItemContent,
    NavigationMenuItems,
    TopbarItem,
} from './navigation-item'
import { Schema } from './schema'
import {
    MobileSidebar,
    SidebarNavigation,
    useSidebarPreference,
} from './sidebar'
import { TenantMenu, tenantMenus } from './tenant-menu'
import { useTranslations } from './translations'
import { UserMenu } from './user-menu'

export interface PanelLayoutProps {
    panel: Panel
    page: Page
    children: ReactNode
}

export function PanelLayout({ panel, page, children }: PanelLayoutProps) {
    const t = useTranslations()
    // Group menus render outside the topbar, like Classic's teleported dropdowns,
    // so they don't inherit a theme's topbar colors.
    const [layout, setLayout] = useState<HTMLDivElement | null>(null)
    const Switcher = tenantMenus.get(panel.id) ?? TenantMenu
    const [desktop, setDesktop] = useState(false)
    const [choice, remember] = useSidebarPreference(panel.id)
    const sidebar =
        desktop && !panel.topNavigation && panel.navigation.length > 0
    const collapsible =
        panel.sidebarCollapsibleOnDesktop ||
        panel.sidebarFullyCollapsibleOnDesktop
    const collapsed = !!(collapsible && choice)
    // A sidebar user menu needs a sidebar, on desktop or in the mobile drawer.
    const userMenuInSidebar =
        panel.userMenu?.position === 'sidebar' &&
        panel.navigation.length > 0 &&
        (desktop ? sidebar : true)

    useLayoutEffect(() => {
        const breakpoint = getComputedStyle(document.documentElement)
            .getPropertyValue('--breakpoint-lg')
            .trim()
        const media = window.matchMedia(`(min-width: ${breakpoint || '64rem'})`)
        const update = () => setDesktop(media.matches)
        update()
        media.addEventListener('change', update)
        return () => media.removeEventListener('change', update)
    }, [])

    return (
        <div className="fi-layout" data-panel={panel.id} ref={setLayout}>
            <Head title={`${page.title} - ${panel.brandName}`}>
                {panel.favicon && (
                    <link rel="icon" href={panel.favicon} head-key="favicon" />
                )}
            </Head>
            <a href="#fi-main-content" className="fi-skip-link">
                {t('filament-panels::layout.skip_to_content.label')}
            </a>
            <div className="fi-topbar-ctn">
                <nav
                    className="fi-topbar"
                    aria-label={t('filament-panels::layout.topbar.label')}
                >
                    <div className="fi-topbar-start">
                        {!desktop && panel.navigation.length > 0 && (
                            <MobileSidebar
                                panel={panel}
                                container={layout}
                                footer={
                                    userMenuInSidebar &&
                                    panel.userMenu && (
                                        <UserMenu {...panel.userMenu} sidebar />
                                    )
                                }
                            />
                        )}
                        {sidebar && collapsible && (
                            <button
                                type="button"
                                className={
                                    collapsed
                                        ? 'fi-topbar-open-collapse-sidebar-btn'
                                        : 'fi-topbar-close-collapse-sidebar-btn'
                                }
                                aria-label={
                                    collapsed
                                        ? t(
                                              'filament-panels::layout.actions.sidebar.expand.label',
                                          )
                                        : t(
                                              'filament-panels::layout.actions.sidebar.collapse.label',
                                          )
                                }
                                aria-expanded={!collapsed}
                                aria-controls="fi-main-sidebar"
                                onClick={() => remember(!collapsed)}
                            >
                                <Icon
                                    alias={
                                        collapsed
                                            ? 'panels::sidebar.expand-button'
                                            : 'panels::sidebar.collapse-button'
                                    }
                                    size="md"
                                    className="fi-sidebar-icon-ltr"
                                />
                                <Icon
                                    alias={
                                        collapsed
                                            ? 'panels::sidebar.expand-button.rtl'
                                            : 'panels::sidebar.collapse-button.rtl'
                                    }
                                    size="md"
                                    className="fi-sidebar-icon-rtl"
                                />
                            </button>
                        )}
                        <Link href={panel.path} className="fi-logo">
                            <Logo panel={panel} />
                        </Link>
                        {panel.tenantMenu && (
                            <Switcher
                                {...panel.tenantMenu}
                                container={layout}
                            />
                        )}
                    </div>
                    {desktop &&
                        panel.topNavigation &&
                        panel.navigation.length > 0 && (
                            <ul
                                key={page.methodsUrl}
                                className="fi-topbar-nav-groups"
                            >
                                {panel.navigation.map((group) => {
                                    if (group.label === undefined) {
                                        return group.items.map((item) => (
                                            <TopbarItem
                                                key={
                                                    item.key ??
                                                    item.url ??
                                                    item.label
                                                }
                                                item={item}
                                                container={layout}
                                            />
                                        ))
                                    }

                                    const active = group.items.some(
                                        isNavigationItemActive,
                                    )
                                    return (
                                        <li
                                            key={`group:${group.key ?? group.label}`}
                                            className={
                                                active
                                                    ? 'fi-topbar-item fi-active'
                                                    : 'fi-topbar-item'
                                            }
                                        >
                                            <Dropdown
                                                className="fi-topbar-group-menu"
                                                container={layout}
                                                trigger={
                                                    <button
                                                        type="button"
                                                        className="fi-topbar-item-btn"
                                                    >
                                                        <ItemContent
                                                            icon={group.icon}
                                                            label={group.label}
                                                        />
                                                        <Icon
                                                            alias="panels::topbar.group.toggle-button"
                                                            size="sm"
                                                            className="fi-topbar-group-toggle-icon"
                                                        />
                                                    </button>
                                                }
                                            >
                                                <NavigationMenuItems
                                                    items={group.items}
                                                />
                                            </Dropdown>
                                        </li>
                                    )
                                })}
                            </ul>
                        )}
                    {(panel.globalSearch ||
                        panel.agent ||
                        panel.databaseNotifications ||
                        (panel.userMenu && !userMenuInSidebar)) && (
                        <div className="fi-topbar-end">
                            {panel.globalSearch && (
                                <GlobalSearch
                                    key={page.methodsUrl}
                                    {...panel.globalSearch}
                                    methodsUrl={page.methodsUrl}
                                />
                            )}
                            {panel.agent && (
                                <Schema
                                    unwrapped
                                    methodsUrl={page.methodsUrl}
                                    schema={[
                                        {
                                            type: 'agent',
                                            key: 'filament:agent',
                                            props: panel.agent,
                                        },
                                    ]}
                                />
                            )}
                            {panel.databaseNotifications && (
                                <DatabaseNotifications
                                    {...panel.databaseNotifications}
                                    methodsUrl={page.methodsUrl}
                                />
                            )}
                            {panel.userMenu && !userMenuInSidebar && (
                                <UserMenu
                                    {...panel.userMenu}
                                    container={layout}
                                />
                            )}
                        </div>
                    )}
                </nav>
            </div>
            {sidebar && (
                <aside
                    id="fi-main-sidebar"
                    className={
                        collapsed
                            ? 'fi-sidebar fi-main-sidebar'
                            : 'fi-sidebar fi-main-sidebar fi-sidebar-open'
                    }
                    hidden={collapsed && !panel.sidebarCollapsibleOnDesktop}
                >
                    <SidebarNavigation
                        key={page.methodsUrl}
                        panel={panel}
                        collapsed={collapsed}
                    />
                    {userMenuInSidebar && panel.userMenu && (
                        <div className="fi-sidebar-footer">
                            <UserMenu
                                {...panel.userMenu}
                                sidebar
                                collapsed={collapsed}
                                container={layout}
                            />
                        </div>
                    )}
                </aside>
            )}
            <div className="fi-main-ctn">
                <main id="fi-main-content" className="fi-main" tabIndex={-1}>
                    <div
                        className={
                            page.subNavigation?.length
                                ? `fi-page fi-page-has-sub-navigation fi-page-has-sub-navigation-${page.subNavigationPosition ?? 'start'}`
                                : 'fi-page'
                        }
                    >
                        {children}
                    </div>
                </main>
            </div>
        </div>
    )
}
