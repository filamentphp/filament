import type { UserMenuProps } from '../core/contract'
import { Icon } from './icon'
import { Avatar, PanelMenu } from './panel-menu'
import { ThemeSwitcher } from './theme-switcher'
import { useTranslations } from './translations'

/** The signed-in user's menu, in the topbar or at the foot of the sidebar. */
export function UserMenu({
    name,
    avatarUrl,
    before,
    groups,
    sidebar = false,
    collapsed = false,
    container,
    themeSwitcher,
}: UserMenuProps & {
    sidebar?: boolean
    collapsed?: boolean
    container?: HTMLElement | null
}) {
    const t = useTranslations()

    return (
        <div className="fi-user-menu">
            <PanelMenu
                className="fi-user-menu"
                container={container}
                placement={sidebar ? 'top-start' : 'bottom-end'}
                label={
                    sidebar
                        ? name
                        : t(
                              'filament-panels::layout.actions.open_user_menu.label',
                          )
                }
                trigger={
                    <>
                        <Avatar
                            name={name}
                            avatarUrl={avatarUrl}
                            className="fi-user-avatar"
                        />
                        {sidebar && !collapsed && (
                            <span className="fi-user-menu-trigger-text">
                                {name}
                            </span>
                        )}
                    </>
                }
                indicator={
                    sidebar &&
                    !collapsed && (
                        <Icon
                            alias="panels::user-menu.toggle-button"
                            size="md"
                            className="fi-user-menu-toggle-icon"
                        />
                    )
                }
                header={
                    <div className="fi-dropdown-list">
                        <div className="fi-user-menu-header">
                            <Avatar
                                name={name}
                                avatarUrl={avatarUrl}
                                className="fi-user-avatar"
                            />
                            <span className="fi-user-menu-header-name">
                                {name}
                            </span>
                        </div>
                    </div>
                }
                before={before}
                groups={groups}
            >
                {themeSwitcher && <ThemeSwitcher {...themeSwitcher} />}
            </PanelMenu>
        </div>
    )
}
