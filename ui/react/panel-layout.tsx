import { Head, Link } from '@inertiajs/react'
import { Menu, MenuContent, MenuItem, MenuTrigger } from '@ui-sdk/react/menu'
import { type ReactNode, useState } from 'react'

import type { Page, Panel } from '../core/contract'
import { ButtonScopeContext } from './action'
import { DatabaseNotifications } from './database-notifications'
import { Icon } from './icon'
import { Schema } from './schema'
import { TenantMenu, tenantMenus } from './tenant-menu'

export interface PanelLayoutProps {
    panel: Panel
    page: Page
    children: ReactNode
}

export function PanelActions({
    panel,
    className,
}: {
    panel: Panel
    className: string
}) {
    if (!panel.actions?.length) return null

    return (
        <ButtonScopeContext.Provider value={{ inertia: true }}>
            <Schema
                className={className}
                schema={panel.actions}
                layout={{ alignment: 'center', gap: 'compact' }}
            />
        </ButtonScopeContext.Provider>
    )
}

function ItemContent({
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

export function PageHeader({ page }: { page: Page }) {
    if (page.header?.length) {
        return (
            <header className="fi-header">
                <h1 className="fi-sr-only">{page.heading}</h1>
                <Schema schema={page.header} layout={page.headerLayout} />
            </header>
        )
    }

    return (
        <header
            className={
                page.subheading
                    ? 'fi-header fi-header-has-subheading'
                    : 'fi-header'
            }
        >
            <div>
                <h1 className="fi-header-heading">{page.heading}</h1>
                {page.subheading && (
                    <p className="fi-header-subheading">{page.subheading}</p>
                )}
            </div>
            {!!page.headerActions?.length && (
                <Schema
                    className="fi-header-actions-ctn"
                    schema={page.headerActions}
                    layout={{ alignment: 'start', gap: 'compact' }}
                />
            )}
        </header>
    )
}

export function PanelLayout({ panel, page, children }: PanelLayoutProps) {
    // Group menus render outside the topbar, like Classic's teleported dropdowns,
    // so they don't inherit a theme's topbar colors.
    const [layout, setLayout] = useState<HTMLDivElement | null>(null)
    const Switcher = tenantMenus.get(panel.id) ?? TenantMenu

    return (
        <div className="fi-layout" data-panel={panel.id} ref={setLayout}>
            <Head title={`${page.title} - ${panel.brandName}`} />
            <a href="#fi-main-content" className="fi-skip-link">
                Skip to content
            </a>
            <div className="fi-topbar-ctn">
                <nav className="fi-topbar" aria-label="Topbar">
                    <div className="fi-topbar-start">
                        <Link href={panel.path} className="fi-logo">
                            {panel.brandName}
                        </Link>
                        {panel.tenantMenu && (
                            <Switcher
                                {...panel.tenantMenu}
                                container={layout}
                            />
                        )}
                    </div>
                    <ul className="fi-topbar-nav-groups">
                        {panel.navigation.map((group) => {
                            if (group.label === undefined) {
                                return group.items.map((item) => (
                                    <li
                                        key={item.url}
                                        className={
                                            item.active
                                                ? 'fi-topbar-item fi-active'
                                                : 'fi-topbar-item'
                                        }
                                    >
                                        <Link
                                            href={item.url}
                                            className="fi-topbar-item-btn"
                                            aria-current={
                                                item.active ? 'page' : undefined
                                            }
                                        >
                                            <ItemContent
                                                icon={item.icon}
                                                label={item.label}
                                            />
                                        </Link>
                                    </li>
                                ))
                            }

                            const active = group.items.some(
                                (item) => item.active,
                            )
                            return (
                                <li
                                    key={`group:${group.label}`}
                                    className={
                                        active
                                            ? 'fi-topbar-item fi-active'
                                            : 'fi-topbar-item'
                                    }
                                >
                                    <Menu>
                                        <MenuTrigger
                                            className="fi-topbar-item-btn"
                                            render={<button type="button" />}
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
                                        </MenuTrigger>
                                        <MenuContent
                                            className="fi-dropdown-panel fi-topbar-group-menu"
                                            container={layout}
                                        >
                                            {group.items.map((item) => (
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
                                                            aria-current={
                                                                item.active
                                                                    ? 'page'
                                                                    : undefined
                                                            }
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
                                            ))}
                                        </MenuContent>
                                    </Menu>
                                </li>
                            )
                        })}
                    </ul>
                    {(panel.databaseNotifications ||
                        !!panel.actions?.length) && (
                        <div className="fi-topbar-end">
                            {panel.databaseNotifications && (
                                <DatabaseNotifications
                                    {...panel.databaseNotifications}
                                    methodsUrl={page.methodsUrl}
                                />
                            )}
                            <PanelActions
                                panel={panel}
                                className="fi-topbar-actions"
                            />
                        </div>
                    )}
                </nav>
            </div>
            <div className="fi-main-ctn">
                <main id="fi-main-content" className="fi-main" tabIndex={-1}>
                    <div className="fi-page">{children}</div>
                </main>
            </div>
        </div>
    )
}
