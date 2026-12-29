<?php

declare(strict_types=1);

namespace Filament\View;

class PanelsIconAlias
{
    public const AUTH_MULTI_FACTOR_APP_ACTIONS_DISABLE = 'panels::auth.multi-factor.app.actions.disable';

    public const AUTH_MULTI_FACTOR_APP_ACTIONS_DISABLE_MODAL = 'panels::auth.multi-factor.app.actions.disable.modal';

    public const AUTH_MULTI_FACTOR_APP_ACTIONS_DISABLE_NOTIFICATION = 'panels::auth.multi-factor.app.actions.disable.notification';

    public const AUTH_MULTI_FACTOR_APP_ACTIONS_REGENERATE_RECOVERY_CODES = 'panels::auth.multi-factor.app.actions.regenerate-recovery-codes';

    public const AUTH_MULTI_FACTOR_APP_ACTIONS_REGENERATE_RECOVERY_CODES_MODAL = 'panels::auth.multi-factor.app.actions.regenerate-recovery-codes.modal';

    public const AUTH_MULTI_FACTOR_APP_ACTIONS_REGENERATE_RECOVERY_CODES_NOTIFICATION = 'panels::auth.multi-factor.app.actions.regenerate-recovery-codes.notification';

    public const AUTH_MULTI_FACTOR_APP_ACTIONS_SET_UP = 'panels::auth.multi-factor.app.actions.set-up';

    public const AUTH_MULTI_FACTOR_APP_ACTIONS_SET_UP_MODAL = 'panels::auth.multi-factor.app.actions.set-up.modal';

    public const AUTH_MULTI_FACTOR_APP_ACTIONS_SET_UP_NOTIFICATION = 'panels::auth.multi-factor.app.actions.set-up.notification';

    public const AUTH_MULTI_FACTOR_EMAIL_ACTIONS_DISABLE = 'panels::auth.multi-factor.email.actions.disable';

    public const AUTH_MULTI_FACTOR_EMAIL_ACTIONS_DISABLE_MODAL = 'panels::auth.multi-factor.email.actions.disable.modal';

    public const AUTH_MULTI_FACTOR_EMAIL_ACTIONS_DISABLE_NOTIFICATION = 'panels::auth.multi-factor.email.actions.disable.notification';

    public const AUTH_MULTI_FACTOR_EMAIL_ACTIONS_SET_UP = 'panels::auth.multi-factor.email.actions.set-up';

    public const AUTH_MULTI_FACTOR_EMAIL_ACTIONS_SET_UP_MODAL = 'panels::auth.multi-factor.email.actions.set-up.modal';

    public const AUTH_MULTI_FACTOR_EMAIL_ACTIONS_SET_UP_NOTIFICATION = 'panels::auth.multi-factor.email.actions.set-up.notification';

    public const AUTH_PASSWORD_RESET_REQUEST_ACTIONS_LOGIN = 'panels::pages.password-reset.request-password-reset.actions.login';

    public const AUTH_PASSWORD_RESET_REQUEST_ACTIONS_LOGIN_RTL = 'panels::pages.password-reset.request-password-reset.actions.login.rtl';

    public const GLOBAL_SEARCH_FIELD = 'panels::global-search.field';

    public const PAGES_DASHBOARD_ACTIONS_FILTER = 'panels::pages.dashboard.actions.filter';

    public const PAGES_DASHBOARD_NAVIGATION_ITEM = 'panels::pages.dashboard.navigation-item';

    /**
     * @deprecated Use `AUTH_PASSWORD_RESET_REQUEST_ACTIONS_LOGIN` instead.
     */
    public const PAGES_PASSWORD_RESET_REQUEST_PASSWORD_RESET_ACTIONS_LOGIN = self::AUTH_PASSWORD_RESET_REQUEST_ACTIONS_LOGIN;

    /**
     * @deprecated Use `AUTH_PASSWORD_RESET_REQUEST_ACTIONS_LOGIN_RTL` instead.
     */
    public const PAGES_PASSWORD_RESET_REQUEST_PASSWORD_RESET_ACTIONS_LOGIN_RTL = self::AUTH_PASSWORD_RESET_REQUEST_ACTIONS_LOGIN_RTL;

    public const RESOURCES_PAGES_EDIT_RECORD_NAVIGATION_ITEM = 'panels::resources.pages.edit-record.navigation-item';

    public const RESOURCES_PAGES_MANAGE_RELATED_RECORDS_NAVIGATION_ITEM = 'panels::resources.pages.manage-related-records.navigation-item';

    public const RESOURCES_PAGES_VIEW_RECORD_NAVIGATION_ITEM = 'panels::resources.pages.view-record.navigation-item';

    public const SIDEBAR_COLLAPSE_BUTTON = 'panels::sidebar.collapse-button';

    public const SIDEBAR_COLLAPSE_BUTTON_RTL = 'panels::sidebar.collapse-button.rtl';

    public const SIDEBAR_EXPAND_BUTTON = 'panels::sidebar.expand-button';

    public const SIDEBAR_EXPAND_BUTTON_RTL = 'panels::sidebar.expand-button.rtl';

    public const SIDEBAR_GROUP_COLLAPSE_BUTTON = 'panels::sidebar.group.collapse-button';

    public const SUB_NAVIGATION_MOBILE_MENU_BUTTON = 'panels::sub-navigation.mobile-menu.button';

    public const TENANT_MENU_BILLING_BUTTON = 'panels::tenant-menu.billing-button';

    public const TENANT_MENU_PROFILE_BUTTON = 'panels::tenant-menu.profile-button';

    public const TENANT_MENU_REGISTRATION_BUTTON = 'panels::tenant-menu.registration-button';

    public const TENANT_MENU_TOGGLE_BUTTON = 'panels::tenant-menu.toggle-button';

    public const THEME_SWITCHER_LIGHT_BUTTON = 'panels::theme-switcher.light-button';

    public const THEME_SWITCHER_DARK_BUTTON = 'panels::theme-switcher.dark-button';

    public const THEME_SWITCHER_SYSTEM_BUTTON = 'panels::theme-switcher.system-button';

    public const TOPBAR_CLOSE_SIDEBAR_BUTTON = 'panels::topbar.close-sidebar-button';

    public const TOPBAR_OPEN_SIDEBAR_BUTTON = 'panels::topbar.open-sidebar-button';

    public const TOPBAR_GROUP_TOGGLE_BUTTON = 'panels::topbar.group.toggle-button';

    public const TOPBAR_OPEN_DATABASE_NOTIFICATIONS_BUTTON = 'panels::topbar.open-database-notifications-button';

    public const SIDEBAR_OPEN_DATABASE_NOTIFICATIONS_BUTTON = 'panels::sidebar.open-database-notifications-button';

    public const SIDEBAR_OPEN_GLOBAL_SEARCH_BUTTON = 'panels::sidebar.open-global-search-button';

    public const USER_MENU_PROFILE_ITEM = 'panels::user-menu.profile-item';

    public const USER_MENU_LOGOUT_BUTTON = 'panels::user-menu.logout-button';

    public const USER_MENU_TOGGLE_BUTTON = 'panels::user-menu.toggle-button';

    public const WIDGETS_ACCOUNT_LOGOUT_BUTTON = 'panels::widgets.account.logout-button';

    public const WIDGETS_FILAMENT_INFO_OPEN_DOCUMENTATION_BUTTON = 'panels::widgets.filament-info.open-documentation-button';

    public const WIDGETS_FILAMENT_INFO_OPEN_GITHUB_BUTTON = 'panels::widgets.filament-info.open-github-button';
}
