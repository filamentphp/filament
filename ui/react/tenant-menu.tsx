import { Input } from '@ui-sdk/react/input'
import { MenuItem } from '@ui-sdk/react/menu'
import { type ComponentType, useState } from 'react'

import type { TenantMenuProps } from '../core/contract'
import { navigationUrl } from './action-effects'
import { Icon } from './icon'
import { Avatar, PanelMenu } from './panel-menu'
import { useTranslations } from './translations'

/** Props a replacement tenant menu receives. */
export type TenantMenuComponentProps = TenantMenuProps & {
    container?: HTMLElement | null
}
export const tenantMenus = new Map<
    string,
    ComponentType<TenantMenuComponentProps>
>()

/** Replaces a panel's tenant menu before the app mounts. */
export function registerTenantMenu(
    panel: string,
    component: ComponentType<TenantMenuComponentProps>,
) {
    tenantMenus.set(panel, component)
}

function normalize(value: string) {
    return value
        .normalize('NFD')
        .replace(/[\u0300-\u036f\s]/g, '')
        .toLowerCase()
}

function TenantList({
    tenants,
    searchable,
}: Pick<TenantMenuProps, 'tenants' | 'searchable'>) {
    const t = useTranslations()
    const [search, setSearch] = useState('')
    const query = normalize(search)
    const matches = query
        ? tenants.filter(({ name }) => normalize(name).includes(query))
        : tenants

    return (
        <div className="fi-dropdown-list">
            {searchable && (
                <div className="fi-input-wrp">
                    <Input
                        className="fi-input"
                        type="search"
                        aria-label={t(
                            'filament-panels::layout.tenant_menu.search_field.label',
                        )}
                        placeholder={t(
                            'filament-panels::layout.tenant_menu.search_field.placeholder',
                        )}
                        value={search}
                        onValueChange={setSearch}
                    />
                </div>
            )}
            {matches.map((tenant) => {
                const link = (
                    <a className="fi-dropdown-list-item" href={tenant.url}>
                        <Avatar
                            {...tenant}
                            className="fi-dropdown-list-item-image"
                        />
                        <span className="fi-dropdown-list-item-label">
                            {tenant.name}
                        </span>
                    </a>
                )
                return (
                    <div key={tenant.url} className="fi-tenant-menu-item">
                        {searchable ? (
                            link
                        ) : (
                            <MenuItem label={tenant.name} render={link} />
                        )}
                    </div>
                )
            })}
            {!matches.length && (
                <div className="fi-tenant-menu-empty" role="status">
                    {t('filament-panels::layout.tenant_menu.empty')}
                </div>
            )}
        </div>
    )
}

/** The default topbar tenant menu. */
export function TenantMenu({
    current,
    tenants,
    searchable,
    before,
    groups,
    container,
}: TenantMenuComponentProps) {
    const t = useTranslations()
    const links = tenants.filter(({ url }) => navigationUrl(url))
    return (
        <div className="fi-tenant-menu">
            <PanelMenu
                className="fi-tenant-menu"
                container={container}
                searchLabel={
                    searchable && links.length
                        ? t('filament-panels::layout.tenant_menu.switch')
                        : undefined
                }
                trigger={
                    <>
                        <Avatar {...current} className="fi-tenant-avatar" />
                        <span className="fi-tenant-menu-trigger-text">
                            {current.label && (
                                <span className="fi-tenant-menu-trigger-current-tenant-label">
                                    {current.label}
                                </span>
                            )}
                            <span className="fi-tenant-menu-trigger-tenant-name">
                                {current.name}
                            </span>
                        </span>
                    </>
                }
                indicator={
                    <Icon alias="panels::tenant-menu.toggle-button" size="sm" />
                }
                before={before}
                groups={groups}
            >
                {links.length > 0 && (
                    <TenantList tenants={links} searchable={searchable} />
                )}
            </PanelMenu>
        </div>
    )
}
