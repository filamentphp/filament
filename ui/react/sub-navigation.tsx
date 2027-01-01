import { MenuGroup, MenuGroupLabel } from '@ui-sdk/react/menu'
import { type ReactNode, useContext } from 'react'

import type {
    NavigationGroup,
    NavigationItem,
    SubNavigationPosition,
} from '../core/contract'
import { Button } from './button'
import { Dropdown } from './dropdown'
import { Icon } from './icon'
import {
    isNavigationItemActive,
    ItemContent,
    link,
    NavigationMenuItem,
    NavigationMenuItems,
} from './navigation-item'
import { PanelIdContext } from './panel-id'
import { SidebarGroup } from './sidebar'
import { useTranslations } from './translations'

function activeItem(items: NavigationItem[]): NavigationItem | undefined {
    for (const item of items) {
        if (item.active) return item
        const child = activeItem(item.childItems ?? [])
        if (child) return child
    }
}

/** The small-screen menu, which replaces the sidebar or tabs below `md`. */
export function SubNavigationMenu({
    navigation,
}: {
    navigation: NavigationGroup[]
}) {
    const t = useTranslations()
    const active = activeItem(navigation.flatMap((group) => group.items))
    const label = t('filament-panels::layout.sub_navigation.label')

    return (
        <div className="fi-page-sub-navigation-dropdown">
            <Dropdown
                className="fi-page-sub-navigation-dropdown-menu fi-width-xs"
                placement="bottom-start"
                trigger={
                    <Button
                        color="gray"
                        aria-label={
                            active ? `${label}: ${active.label}` : label
                        }
                    >
                        {active?.icon && <Icon name={active.icon} size="sm" />}
                        <span className="fi-page-sub-navigation-dropdown-label">
                            {active?.label ?? label}
                        </span>
                        <Icon
                            alias="panels::sub-navigation.mobile-menu.button"
                            size="sm"
                        />
                    </Button>
                }
            >
                {navigation.map((group) => (
                    <MenuGroup key={group.key ?? group.label ?? ''}>
                        {group.label && (
                            <MenuGroupLabel className="fi-dropdown-header">
                                {group.label}
                            </MenuGroupLabel>
                        )}
                        <NavigationMenuItems items={group.items} />
                    </MenuGroup>
                ))}
            </Dropdown>
        </div>
    )
}

function SubNavigationSidebar({
    navigation,
}: {
    navigation: NavigationGroup[]
}) {
    const t = useTranslations()
    const panelId = useContext(PanelIdContext) ?? ''

    return (
        <nav
            className="fi-page-sub-navigation-sidebar-ctn"
            aria-label={t('filament-panels::layout.sub_navigation.label')}
        >
            <ul className="fi-sidebar-nav-groups fi-page-sub-navigation-sidebar">
                {navigation.map((group) => (
                    <SidebarGroup
                        key={group.key ?? group.label ?? ''}
                        panelId={`${panelId}:sub-navigation`}
                        group={group}
                        collapsed={false}
                    />
                ))}
            </ul>
        </nav>
    )
}

function TabMenu({
    label,
    icon,
    active,
    children,
}: {
    label: string
    icon?: string
    active: boolean
    children: ReactNode
}) {
    return (
        <li>
            <Dropdown
                className="fi-page-sub-navigation-dropdown-menu"
                placement="bottom-start"
                trigger={
                    <button
                        type="button"
                        className={
                            active ? 'fi-tabs-item fi-active' : 'fi-tabs-item'
                        }
                    >
                        <ItemContent
                            label={label}
                            icon={icon}
                            hook="fi-tabs-item"
                        />
                        <Icon
                            alias="panels::topbar.group.toggle-button"
                            size="sm"
                        />
                    </button>
                }
            >
                {children}
            </Dropdown>
        </li>
    )
}

function SubNavigationTabs({ navigation }: { navigation: NavigationGroup[] }) {
    const t = useTranslations()

    return (
        <nav
            className="fi-tabs fi-page-sub-navigation-tabs"
            aria-label={t('filament-panels::layout.sub_navigation.label')}
        >
            <ul>
                {navigation.map((group) =>
                    group.label ? (
                        <TabMenu
                            key={group.key ?? group.label}
                            label={group.label}
                            icon={group.icon}
                            active={group.items.some(isNavigationItemActive)}
                        >
                            <NavigationMenuItems items={group.items} />
                        </TabMenu>
                    ) : (
                        group.items.map((item) =>
                            item.childItems?.length ? (
                                <TabMenu
                                    key={item.key ?? item.url ?? item.label}
                                    label={item.label}
                                    icon={item.icon}
                                    active={isNavigationItemActive(item)}
                                >
                                    <NavigationMenuItem item={item} />
                                </TabMenu>
                            ) : (
                                <li key={item.key ?? item.url ?? item.label}>
                                    {link(
                                        item,
                                        item.active
                                            ? 'fi-tabs-item fi-active'
                                            : 'fi-tabs-item',
                                        <ItemContent
                                            item={item}
                                            label={item.label}
                                            icon={item.icon}
                                            hook="fi-tabs-item"
                                        />,
                                    )}
                                </li>
                            ),
                        )
                    ),
                )}
            </ul>
        </nav>
    )
}

/**
 * Links between related pages beside or above the page content, such as a
 * record's view, edit and related records pages. Pass the content as children.
 */
export function SubNavigation({
    navigation,
    position = 'start',
    children,
}: {
    navigation: NavigationGroup[]
    position?: SubNavigationPosition
    children: ReactNode
}) {
    return (
        <div className="fi-page-main">
            {position === 'start' && (
                <SubNavigationSidebar navigation={navigation} />
            )}
            {position === 'top' && (
                <SubNavigationTabs navigation={navigation} />
            )}
            {children}
            {position === 'end' && (
                <SubNavigationSidebar navigation={navigation} />
            )}
        </div>
    )
}
