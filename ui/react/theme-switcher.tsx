import { MenuRadioGroup, MenuRadioItem } from '@ui-sdk/react/menu'
import { Fragment, useContext, useState } from 'react'

import type { ThemeMode } from '../core/contract'
import { ActionMenuContext } from './dropdown'
import { Icon } from './icon'
import { PanelIdContext } from './panel-id'
import { withTooltip } from './tooltip'
import { useTranslations } from './translations'

const modes = ['light', 'dark', 'system'] as const

function isThemeMode(value: unknown): value is ThemeMode {
    return modes.includes(value as ThemeMode)
}

/** Applies a panel's appearance to the page, as the script in its `<head>` does on load. */
function apply(mode: ThemeMode) {
    document.documentElement.classList.toggle(
        'dark',
        mode === 'dark' ||
            (mode === 'system' &&
                matchMedia('(prefers-color-scheme: dark)').matches),
    )
}

/** The person's appearance choice for one panel, remembered in their browser. */
function useThemeMode(panel: string, fallback: ThemeMode) {
    const key = `filament:theme:${JSON.stringify([panel])}`
    const [mode, setMode] = useState<ThemeMode>(() => {
        try {
            const stored = localStorage.getItem(key)
            return isThemeMode(stored) ? stored : fallback
        } catch {
            return fallback
        }
    })

    function choose(next: ThemeMode) {
        setMode(next)
        apply(next)
        try {
            localStorage.setItem(key, next)
        } catch {
            // Storage may be unavailable in private browsing.
        }
    }

    return [mode, choose] as const
}

/** Light, dark and system buttons for the user menu. */
export function ThemeSwitcher({
    defaultThemeMode,
}: {
    defaultThemeMode: ThemeMode
}) {
    const t = useTranslations()
    const menu = useContext(ActionMenuContext)
    const panel = useContext(PanelIdContext) ?? ''
    const [mode, choose] = useThemeMode(panel, defaultThemeMode)

    return (
        <div className="fi-dropdown-list">
            <MenuRadioGroup
                className="fi-theme-switcher"
                aria-label={t(
                    'filament-panels::layout.actions.theme_switcher.label',
                )}
                value={mode}
                onValueChange={(value) => {
                    if (isThemeMode(value)) choose(value)
                }}
            >
                {modes.map((option) => {
                    const label = t(
                        `filament-panels::layout.actions.theme_switcher.${option}.label`,
                    )
                    return (
                        <Fragment key={option}>
                            {withTooltip(
                                <MenuRadioItem
                                    value={option}
                                    aria-label={label}
                                    label={label}
                                    className="fi-theme-switcher-btn"
                                >
                                    <Icon
                                        alias={`panels::theme-switcher.${option}-button`}
                                        size="md"
                                    />
                                </MenuRadioItem>,
                                label,
                                { container: menu?.tooltips },
                            )}
                        </Fragment>
                    )
                })}
            </MenuRadioGroup>
        </div>
    )
}
