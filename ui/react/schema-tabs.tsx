import { Tabs, TabsList, TabsPanel, TabsTab } from '@ui-sdk/react/tabs'
import {
    type RefObject,
    useContext,
    useEffect,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

import type {
    PreparedProps,
    SchemaComponent,
    TabBadgeProps,
    TabProps,
    TabsProps,
} from '../core/contract'
import { Badge } from './badge'
import { MethodsUrlContext } from './call-method'
import { useComponentMethod } from './component-methods'
import type { ComponentRendererContext } from './components'
import { DisabledFieldsetContext } from './disclosure'
import { Dropdown, DropdownItem } from './dropdown'
import { Icon } from './icon'
import { withAttributes } from './input-attributes'
import { useInlineContent } from './rich-content'
import { Schema, useSchemaProps, useSchemaVisibility } from './schema'
import { SchemaPanel } from './schema-panel'
import { pushTab, tabEntry, trackTabs } from './tab-history'
import { TabLabel } from './tabs'
import { withTooltip } from './tooltip'
import { useTranslations } from './translations'
import { rememberShownPage } from './unsaved-changes'

interface Panel {
    key: string
    value: string
    node: Exclude<SchemaComponent, { hidden: true }>
    props: TabProps
    badge?: TabBadgeProps
    disabled: boolean
}

function storedTab(storageKey?: string) {
    try {
        return storageKey && localStorage.getItem(storageKey)
    } catch {
        return null
    }
}

function useTabSelection(
    panels: Panel[],
    {
        activeTab = 1,
        persistTab,
        tabQueryStringKey,
        tabQueryStringHistory,
        extraAttributes,
    }: TabsProps,
) {
    const id = extraAttributes?.id
    const storageKey =
        persistTab && id ? `filament:tabs:active:${id}` : undefined
    const [choice, setChoice] = useState<string | null>(null)
    const [revealed, setRevealed] = useState<string>()
    const methodsUrl = useContext(MethodsUrlContext)
    function select(value: string | null) {
        setRevealed(undefined)
        setChoice(value)
    }
    const available = panels.filter((panel) => !panel.disabled)
    const latest = useRef(available)
    latest.current = available
    const initial = panels[activeTab - 1]
    const previous = useRef<{ activeTab: number; value?: string }>({
        activeTab,
    })
    const preferred =
        choice ??
        (previous.current.activeTab === activeTab
            ? previous.current.value
            : undefined)
    const selected =
        panels.find((panel) => panel.value === revealed) ??
        available.find((panel) => panel.value === preferred) ??
        (initial && !initial.disabled ? initial : available[0])
    useLayoutEffect(() => {
        function restore(fromHistory = false) {
            const query =
                tabQueryStringKey &&
                new URLSearchParams(location.search).get(tabQueryStringKey)
            const requested =
                query &&
                (latest.current.find((panel) => panel.value === query) ??
                    latest.current.find(
                        (panel) =>
                            panel.props.extraPanelAttributes?.id === query,
                    ))
            previous.current = { activeTab }
            const saved =
                tabQueryStringKey &&
                tabEntry(methodsUrl)?.selected[tabQueryStringKey]
            if (fromHistory && !query && !saved && storageKey) {
                try {
                    localStorage.removeItem(storageKey)
                } catch {
                    // Storage can be unavailable in a private browsing context.
                }
            }
            select(
                requested
                    ? requested.value
                    : saved || (!fromHistory && storedTab(storageKey)) || null,
            )
        }
        restore()
        if (!tabQueryStringKey) return
        rememberShownPage()
        // Storage reflects the tab we're leaving, not the entry we're restoring.
        const traverse = () => restore(true)
        const stop = trackTabs(
            tabQueryStringKey,
            () => previous.current.value,
            traverse,
        )
        function onPopState(event: PopStateEvent) {
            // Inertia will mount the destination's own tabs for page visits.
            if (!event.state?.page) restore()
        }
        window.addEventListener('popstate', onPopState)
        return () => {
            stop()
            window.removeEventListener('popstate', onPopState)
        }
    }, [storageKey, tabQueryStringKey, methodsUrl])

    const value = selected?.value
    useLayoutEffect(() => {
        if (revealed && value === revealed) return
        if (revealed) setRevealed(undefined)
        previous.current = { activeTab, value }
        if (!value || !choice) return
        if (choice !== value) setChoice(value)
        if (storageKey) {
            try {
                localStorage.setItem(storageKey, value)
            } catch {
                // Storage can be unavailable in a private browsing context.
            }
        }
        if (tabQueryStringKey) {
            const url = new URL(location.href)
            if (
                !url.searchParams.has(tabQueryStringKey) &&
                tabEntry(methodsUrl)?.selected[tabQueryStringKey] === value
            )
                return
            if (url.searchParams.get(tabQueryStringKey) !== value) {
                url.searchParams.set(tabQueryStringKey, value)
                history.replaceState(history.state, '', url)
                rememberShownPage()
            }
        }
    }, [activeTab, choice, storageKey, tabQueryStringKey, value, revealed])

    function activate(value: string | null) {
        if (
            value &&
            value !== selected?.value &&
            tabQueryStringHistory &&
            tabQueryStringKey
        ) {
            const url = new URL(location.href)
            url.searchParams.set(tabQueryStringKey, value)
            pushTab(url, methodsUrl)
            rememberShownPage()
        }
        select(value)
    }

    return { selected, select, activate, reveal: setRevealed }
}

function useOverflow(
    list: RefObject<HTMLDivElement | null>,
    enabled: boolean,
    panels: Panel[],
    selected?: string,
) {
    const [limit, setLimit] = useState(Infinity)
    const keys = enabled && JSON.stringify(panels.map((panel) => panel.key))
    useLayoutEffect(() => {
        const element = list.current
        if (!enabled || !element) return
        const container = element.parentElement!
        const trigger = container.querySelector<HTMLElement>(
            '[data-tabs-overflow-trigger]',
        )!

        const items = () =>
            Array.from(
                element.querySelectorAll<HTMLElement>(
                    ':scope > [data-tab-key]',
                ),
            )
        const measure = () => {
            const group = container.parentElement!
            const style = getComputedStyle(group)
            const inset = parseFloat(getComputedStyle(container).paddingLeft)
            const gap = parseFloat(getComputedStyle(element).columnGap) || 0
            const space =
                group.clientWidth -
                parseFloat(style.paddingLeft) -
                parseFloat(style.paddingRight) -
                2 * inset
            if (space <= 0) return
            const headers = items()
            const widths = headers.map(
                (item) => item.getBoundingClientRect().width + gap,
            )
            const active = headers.findIndex(
                (item) => item.dataset.tabKey === selected,
            )
            const focused = element.ownerDocument.activeElement
            if (widths.reduce((sum, width) => sum + width, -gap) <= space) {
                if (focused === trigger)
                    headers[active]?.focus({ preventScroll: true })
                setLimit(Infinity)
                return
            }
            // Keep the selected header inline regardless of its position in the list.
            let remaining = space - trigger.offsetWidth - (widths[active] ?? 0)
            for (const [index, width] of widths.entries()) {
                if (index === active) continue
                remaining -= width
                if (remaining < 0) {
                    // The focused header is about to be replaced by a menu item.
                    if (
                        focused !== headers[active] &&
                        headers.findIndex((header) => header === focused) >=
                            index
                    )
                        headers[active]?.focus({ preventScroll: true })
                    setLimit(index)
                    return
                }
            }
        }
        measure()
        const observer = new ResizeObserver(measure)
        observer.observe(container.parentElement!)
        for (const item of items()) observer.observe(item)
        return () => observer.disconnect()
    }, [enabled, list, keys, selected, limit])
    return enabled ? limit : Infinity
}

function Header({
    panel,
    active,
    overflow,
    list,
    loaded,
}: {
    panel: Panel
    active: boolean
    overflow: boolean
    list: RefObject<HTMLDivElement | null>
    loaded: (result: PreparedProps<TabBadgeProps>) => void
}) {
    const { props, key, value, disabled, badge: details, node } = panel
    const inDisabledFieldset = useContext(DisabledFieldsetContext)
    const { label } = useInlineContent(props.label, false)
    const { call } = useComponentMethod(key)
    const pending = !!props.lazyLoadedBadge && !details
    const previous = useRef(node.lazyLoaded)
    useEffect(() => {
        const opened = previous.current && !node.lazyLoaded
        previous.current = node.lazyLoaded
        if (!props.lazyLoadedBadge || (opened && details)) return
        const controller = new AbortController()
        const { signal } = controller
        const observer = new IntersectionObserver(([entry]) => {
            if (!entry.isIntersecting || signal.aborted) return
            observer.disconnect()
            void call<PreparedProps<TabBadgeProps>>('getBadge', {}, signal)
                .catch(() => ({ props: {} }))
                .then((result) => {
                    if (!signal.aborted) loaded(result)
                })
        })
        observer.observe(list.current!)
        return () => {
            controller.abort()
            observer.disconnect()
        }
    }, [key, props.lazyLoadedBadge, node.props, list])

    const icon = details?.badgeIcon && (
        <Icon name={details.badgeIcon} size="sm" />
    )
    const content = (
        <TabLabel
            tab={{ ...props, label: label || value }}
            pending={pending}
            badge={
                details?.badge != null && (
                    <Badge color={details.badgeColor ?? 'primary'}>
                        {details.badgeIconPosition !== 'after' && icon}
                        {details.badge}
                        {details.badgeIconPosition === 'after' && icon}
                    </Badge>
                )
            }
        />
    )
    const attributes = {
        'data-tab-key': value,
        className: [
            'fi-tabs-item',
            active && 'fi-active',
            props.hiddenLabel && 'fi-tabs-item-label-hidden',
        ]
            .filter(Boolean)
            .join(' '),
    }
    if (overflow)
        return (
            <span {...attributes} aria-hidden="true" data-overflow="">
                {content}
            </span>
        )

    return withTooltip(
        <TabsTab
            {...withAttributes(props.extraAttributes, {
                ...attributes,
                value,
                disabled,
            })}
            render={inDisabledFieldset ? <span /> : undefined}
        >
            {content}
        </TabsTab>,
        details?.badgeTooltip,
    )
}

export function SchemaTabs({
    schema,
    layout,
    slots,
    ...props
}: TabsProps & Pick<ComponentRendererContext, 'schema' | 'layout' | 'slots'>) {
    const {
        label,
        contained = true,
        vertical,
        scrollable = true,
        activateTabOnFocus,
        extraAttributes,
    } = props
    const { plain } = useInlineContent(label, false)
    const t = useTranslations()
    const isVisible = useSchemaVisibility()
    const resolveProps = useSchemaProps()
    const inDisabledFieldset = useContext(DisabledFieldsetContext)
    const [badges, setBadges] = useState(
        new Map<string, PreparedProps<TabBadgeProps>>(),
    )
    const panels: Panel[] = []
    for (const node of schema) {
        if (!isVisible(node) || !node.key) continue
        const tab = resolveProps(node) as TabProps
        const attributes = tab.extraAttributes
        const loaded = badges.get(node.key)
        const badge = tab.lazyLoadedBadge ? loaded && resolveProps(loaded) : tab
        panels.push({
            node,
            key: node.key,
            value:
                tab.tabKey ??
                node.lazyLoaded?.relativeKey ??
                node.key.split('.').at(-1)!,
            props: tab,
            badge:
                badge && (badge.badge == null || badge.badge === '')
                    ? {}
                    : badge,
            disabled:
                attributes?.disabled != null ||
                attributes?.['aria-disabled'] === 'true',
        })
    }
    const { selected, select, activate, reveal } = useTabSelection(
        panels,
        props,
    )
    const list = useRef<HTMLDivElement>(null)
    useLayoutEffect(() => {
        const container = list.current?.parentElement
        if (!container || !scrollable || vertical || !selected) return
        // Restoring a tab should scroll only the strip, never the page.
        const observer = new ResizeObserver(() => {
            const header = list.current?.querySelector('[aria-selected="true"]')
            if (!header) return
            const strip = container.getBoundingClientRect()
            const tab = header.getBoundingClientRect()
            const inset = parseFloat(getComputedStyle(container).paddingLeft)
            if (tab.left < strip.left + inset)
                container.scrollLeft += tab.left - strip.left - inset
            else if (tab.right > strip.right - inset)
                container.scrollLeft += tab.right - strip.right + inset
        })
        observer.observe(container)
        observer.observe(list.current!)
        return () => observer.disconnect()
    }, [scrollable, vertical, selected?.value])
    const menu = !scrollable && !vertical
    const limit = useOverflow(list, menu, panels, selected?.value)
    const overflow = panels.slice(limit).filter((panel) => panel !== selected)
    const Trigger = inDisabledFieldset ? 'span' : 'button'
    const picked = useRef(false)
    const finalFocus = () => {
        const target = picked.current
            ? list.current?.querySelector<HTMLElement>('[aria-selected="true"]')
            : list.current?.parentElement?.querySelector<HTMLElement>(
                  '[data-tabs-overflow-trigger]',
              )
        picked.current = false
        return target ?? null
    }
    if (!panels.length) return null

    return (
        <Tabs
            {...withAttributes(extraAttributes, {
                className: [
                    'fi-sc-tabs',
                    contained && 'fi-contained',
                    vertical && 'fi-vertical',
                ]
                    .filter(Boolean)
                    .join(' '),
                value: selected?.value ?? null,
                onValueChange: activate,
                activation: activateTabOnFocus
                    ? ('automatic' as const)
                    : ('manual' as const),
                orientation: vertical
                    ? ('vertical' as const)
                    : ('horizontal' as const),
            })}
        >
            <div className="fi-tabs" data-overflow-menu={menu || undefined}>
                {slots.start}
                <TabsList
                    ref={list}
                    className="fi-sc-tabs-tablist"
                    aria-label={
                        plain || t('filament-schemas::components.tabs.label')
                    }
                >
                    {panels.map((panel, index) => (
                        <Header
                            key={panel.key}
                            panel={panel}
                            active={panel === selected}
                            overflow={index >= limit && panel !== selected}
                            list={list}
                            loaded={(badge) =>
                                setBadges((current) =>
                                    new Map(current).set(panel.key, badge),
                                )
                            }
                        />
                    ))}
                </TabsList>
                {menu && (
                    <Dropdown
                        placement="bottom-end"
                        finalFocus={finalFocus}
                        container={
                            inDisabledFieldset
                                ? list.current?.ownerDocument.body
                                : undefined
                        }
                        trigger={
                            <Trigger
                                className="fi-tabs-item"
                                data-tabs-overflow-trigger=""
                                aria-label={t(
                                    'filament-schemas::components.tabs.actions.more.label',
                                )}
                                data-overflow={
                                    !overflow.length ? '' : undefined
                                }
                            >
                                <Icon
                                    alias="schema::components.tabs.more-tabs-button"
                                    size="sm"
                                />
                            </Trigger>
                        }
                    >
                        {overflow.map(
                            ({ key, value, props, disabled, badge }) => {
                                return (
                                    <DropdownItem
                                        key={key}
                                        disabled={disabled}
                                        icon={props.icon}
                                        badge={badge?.badge}
                                        badgeColor={
                                            badge?.badgeColor ?? 'primary'
                                        }
                                        tooltip={badge?.badgeTooltip}
                                        onClick={() => {
                                            picked.current = true
                                            activate(value)
                                        }}
                                    >
                                        {(typeof props.label === 'string'
                                            ? props.label
                                            : props.label?.plain) || value}
                                    </DropdownItem>
                                )
                            },
                        )}
                    </Dropdown>
                )}
                {slots.end}
            </div>
            {panels.map(({ key, value, node, props, disabled }) => (
                <TabsPanel
                    key={key}
                    {...withAttributes(props.extraPanelAttributes, {
                        value,
                        keepMounted: true,
                        className: [
                            'fi-sc-tabs-tab',
                            node.gridContainer && 'fi-grid-ctn',
                        ]
                            .filter(Boolean)
                            .join(' '),
                    })}
                    render={
                        <SchemaPanel
                            active={selected?.key === key}
                            onReveal={() =>
                                // A disabled header blocks navigation, not validation of its fields.
                                disabled ? reveal(value) : select(value)
                            }
                        />
                    }
                >
                    <Schema
                        unwrapped
                        layout={layout}
                        schema={[
                            layout?.columns && !node.schemaLayout?.columns
                                ? {
                                      ...node,
                                      schemaLayout: {
                                          ...node.schemaLayout,
                                          columns: layout.columns,
                                      },
                                  }
                                : node,
                        ]}
                    />
                </TabsPanel>
            ))}
        </Tabs>
    )
}
