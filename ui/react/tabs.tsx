import { Toggle, ToggleGroup } from '@ui-sdk/react/toggle'
import { type ReactNode, useEffect, useState } from 'react'

import type { TableProps } from '../core/contract'
import { ownValue } from '../core/object'
import { Badge } from './badge'
import { useComponentMethod } from './component-methods'
import { Icon } from './icon'
import { withAttributes } from './input-attributes'
import { useTranslations } from './translations'

type Tabs = NonNullable<TableProps['tabs']>

export function TabLabel({
    tab,
    badge,
    pending,
}: {
    tab: {
        label: ReactNode
        icon?: string | null
        iconPosition?: 'before' | 'after' | null
    }
    badge?: ReactNode
    pending: boolean
}) {
    const icon = tab.icon && <Icon name={tab.icon} size="sm" />

    return (
        <>
            {tab.iconPosition !== 'after' && icon}
            <span className="fi-tabs-item-label">{tab.label}</span>
            {tab.iconPosition === 'after' && icon}
            {pending ? (
                <span
                    className="fi-tabs-item-badge-placeholder"
                    aria-hidden="true"
                />
            ) : typeof badge === 'string' ? (
                <Badge>{badge}</Badge>
            ) : (
                badge
            )}
        </>
    )
}

export function ListTabs({
    componentKey,
    tabs,
    activeTab,
    badgeVersion,
    loading,
    select,
}: {
    componentKey: string
    tabs: Tabs
    activeTab: string
    badgeVersion: number
    loading: boolean
    select: (key: string) => void
}) {
    const t = useTranslations()
    const { call } = useComponentMethod(componentKey)
    const [badges, setBadges] = useState<Record<string, string>>()
    const requested = JSON.stringify(
        tabs.filter((tab) => tab.hasBadge).map((tab) => tab.key),
    )

    useEffect(() => {
        if (requested === '[]') return
        const controller = new AbortController()
        const { signal } = controller
        setBadges(undefined)
        void call<Record<string, string>>('getTabBadges', {}, signal)
            .then((result) => {
                if (!signal.aborted) setBadges(result ?? {})
            })
            .catch(() => {
                if (!signal.aborted) setBadges({})
            })
        return () => controller.abort()
    }, [componentKey, requested, badgeVersion])

    return (
        <div className="fi-tabs">
            <ToggleGroup
                className="fi-sc-tabs-tablist"
                aria-label={t('filament-tables::table.tabs.label')}
                value={[activeTab]}
                deselectable={false}
                disabled={loading}
                onValueChange={([key]) => select(key)}
            >
                {tabs.map((tab) => (
                    <Toggle
                        key={tab.key}
                        {...withAttributes(tab.extraAttributes, {
                            value: tab.key,
                            className:
                                tab.key === activeTab
                                    ? 'fi-tabs-item fi-active'
                                    : 'fi-tabs-item',
                        })}
                    >
                        <TabLabel
                            tab={tab}
                            pending={!!tab.hasBadge && !badges}
                            badge={
                                tab.hasBadge && badges
                                    ? ownValue(badges, tab.key)
                                    : undefined
                            }
                        />
                    </Toggle>
                ))}
            </ToggleGroup>
        </div>
    )
}
