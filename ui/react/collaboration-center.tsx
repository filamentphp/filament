import { router } from '@inertiajs/react'
import { Tabs, TabsList, TabsPanel, TabsTab } from '@ui-sdk/react/tabs'
import { useContext, useLayoutEffect, useRef, useState } from 'react'
import { flushSync } from 'react-dom'

import type { CollaborationCenterProps } from '../core/contract'
import { Conversations } from './agent'
import { AgentWorkspaceContext } from './agent-context'
import { Badge } from './badge'
import { Button } from './button'
import { CollaborationTime } from './collaboration-time'
import { useComponentMethod } from './component-methods'
import { EmptyState } from './empty-state'
import { followFragment } from './follow-fragment'
import { useFieldState } from './form'
import { isSafeUrl } from './infolists/entry'
import { withAttributes } from './input-attributes'
import { LoadingIndicator } from './loading-indicator'
import { Pagination } from './pagination'
import { denied } from './realtime'
import { useTranslations } from './translations'

type Tab = keyof CollaborationCenterProps['counts']

const usedSnapshots = new WeakSet<CollaborationCenterProps['items']>()

const tabs = ['joined', 'following', 'unread', 'mentions'] as const

interface View {
    tab: Tab
    page: number
    result?: CollaborationCenterProps
    previous?: { tab: Tab; page: number; result: CollaborationCenterProps }
    error?: 'unavailable' | 'failed'
}

export function CollaborationCenter({
    component,
    counts,
    items,
    extraAttributes,
}: CollaborationCenterProps & { component: string }) {
    const t = useTranslations()
    const method = useComponentMethod(component)
    const inForm = !!useFieldState()
    const workspace = useContext(AgentWorkspaceContext)
    const [conversations, setConversations] = useState(false)
    const pending = useRef<AbortController | null>(null)
    const selected = useRef<HTMLButtonElement>(null)
    const [view, setView] = useState<View>({
        tab: 'joined',
        page: 1,
    })
    const { tab, page, result, previous, error } = view

    useLayoutEffect(() => {
        // A form expression can first reveal the center long after the page was cached.
        if (inForm || usedSnapshots.has(items)) void load('joined', 1)
        else setView({ tab: 'joined', page: 1, result: { counts, items } })
        usedSnapshots.add(items)
        return () => pending.current?.abort()
    }, [component, counts, items, inForm])

    async function load(tab: Tab, page: number, previous?: View['previous']) {
        pending.current?.abort()
        const controller = new AbortController()
        pending.current = controller
        setView({ tab, page, previous })

        try {
            const result = await method.call<CollaborationCenterProps>(
                'getDiscussions',
                { tab, page },
                controller.signal,
            )
            if (controller.signal.aborted) return
            if (!result?.counts || !Array.isArray(result.items)) {
                setView({ tab, page, error: 'failed' })
                return
            }
            setView({ tab, page, result })
        } catch (failure) {
            if (controller.signal.aborted) return
            setView({
                tab,
                page,
                error: denied(failure) ? 'unavailable' : 'failed',
            })
        }
    }

    useLayoutEffect(() => {
        function hide(event: PageTransitionEvent) {
            if (!event.persisted) return
            pending.current?.abort()
            // Remove private content before the browser freezes the page.
            flushSync(() => {
                setConversations(false)
                setView({ tab, page })
            })
        }
        function show(event: PageTransitionEvent) {
            if (event.persisted) void load(tab, page)
        }
        const unsubscribe = router.on('navigate', ({ detail }) => {
            if (detail.type === 'history' || detail.cached) {
                flushSync(() => {
                    setConversations(false)
                    void load(tab, page)
                })
            }
        })
        window.addEventListener('pagehide', hide)
        window.addEventListener('pageshow', show)
        return () => {
            unsubscribe()
            window.removeEventListener('pagehide', hide)
            window.removeEventListener('pageshow', show)
        }
    })

    function changePage(page: number) {
        selected.current?.focus()
        void load(tab, page, displayed)
    }

    if (error === 'unavailable') return null

    // Only a deliberate tab or page change can retain rows while loading.
    const displayed = result ? { tab, page, result } : previous
    let content = null
    if (error) {
        content = (
            <div role="alert" className="fi-sc fi-sc-loading">
                <div className="fi-sc-loading-error">
                    {t(
                        'filament-schemas::components.collaboration_center.load_error',
                    )}
                    <Button color="gray" onClick={() => changePage(page)}>
                        {t(
                            'filament-schemas::components.collaboration_center.actions.retry.label',
                        )}
                    </Button>
                </div>
            </div>
        )
    } else if (displayed) {
        const { tab, page, result } = displayed
        const active = `filament-schemas::components.collaboration_center.tabs.${tab}`
        content = (
            <div inert={!!previous} aria-hidden={!!previous}>
                {result.items.length ? (
                    <DiscussionList items={result.items} />
                ) : (
                    <EmptyState
                        contained={false}
                        icon="schemas::collaboration-center.empty-state"
                        iconColor="gray"
                        heading={
                            page > 1
                                ? t(
                                      'filament-schemas::components.collaboration_center.empty.heading',
                                  )
                                : t(`${active}.empty.heading`)
                        }
                        description={
                            page > 1
                                ? t(
                                      'filament-schemas::components.collaboration_center.empty.description',
                                  )
                                : t(`${active}.empty.description`)
                        }
                    />
                )}
                {(page > 1 || result.counts[tab] > 25) && (
                    <Pagination
                        compact
                        label={t(
                            'filament-schemas::components.collaboration_center.pages',
                            { label: t(`${active}.label`) },
                        )}
                        page={page}
                        total={result.counts[tab]}
                        perPage={25}
                        onPageChange={changePage}
                    />
                )}
            </div>
        )
    }

    return (
        <section
            aria-label={t(
                'filament-schemas::components.collaboration_center.label',
            )}
            {...withAttributes(extraAttributes, {
                className: 'fi-collaboration-center',
            })}
        >
            <Tabs<Tab | 'conversations'>
                value={workspace && conversations ? 'conversations' : tab}
                activation="manual"
                onValueChange={(next) => {
                    setConversations(next === 'conversations')
                    if (next === 'conversations') return
                    if (next) void load(next, 1, displayed)
                }}
            >
                <TabsList
                    className="fi-tabs"
                    aria-label={
                        workspace
                            ? t('filament-panels::agent.history.collaboration')
                            : t(
                                  'filament-schemas::components.collaboration_center.tabs.label',
                              )
                    }
                >
                    {tabs.map((value) => (
                        <TabsTab
                            key={value}
                            value={value}
                            className="fi-tabs-item"
                            ref={tab === value ? selected : undefined}
                        >
                            <span className="fi-tabs-item-label">
                                {t(
                                    `filament-schemas::components.collaboration_center.tabs.${value}.label`,
                                )}
                            </span>
                            <Badge color={tab === value ? 'primary' : 'gray'}>
                                {displayed?.result.counts[value] ?? '–'}
                            </Badge>
                        </TabsTab>
                    ))}
                    {workspace && (
                        <TabsTab value="conversations" className="fi-tabs-item">
                            {t('filament-panels::agent.history.tab')}
                        </TabsTab>
                    )}
                </TabsList>
                {workspace && (
                    <TabsPanel value="conversations">
                        {conversations && (
                            <Conversations
                                workspace={workspace}
                                onSelect={workspace.open}
                            />
                        )}
                    </TabsPanel>
                )}
                {tabs.map((value) => (
                    <TabsPanel
                        key={value}
                        value={value}
                        aria-busy={!result && !error}
                    >
                        {value === tab && content}
                        {value === tab && !result && !error && (
                            <div className="fi-sc fi-sc-loading">
                                <div className="fi-sc-loading-indicator">
                                    <LoadingIndicator
                                        label={t(
                                            'filament-schemas::components.collaboration_center.loading',
                                        )}
                                    />
                                </div>
                            </div>
                        )}
                    </TabsPanel>
                ))}
            </Tabs>
        </section>
    )
}

function DiscussionList({ items }: Pick<CollaborationCenterProps, 'items'>) {
    const t = useTranslations()
    return (
        <ul
            className="fi-collaboration-center-list"
            onClickCapture={followFragment}
        >
            {items.map(({ title, url, preview, occurredAt, read }) => (
                <li key={url}>
                    <a href={isSafeUrl(url) ? url : undefined}>
                        <span className="fi-collaboration-center-title">
                            {!read && (
                                <span className="fi-collaboration-center-unread">
                                    <span className="fi-sr-only">
                                        {t(
                                            'filament-schemas::components.collaboration_center.unread',
                                        )}{' '}
                                    </span>
                                </span>
                            )}
                            <bdi>{title}</bdi>
                        </span>
                        {occurredAt && <CollaborationTime value={occurredAt} />}
                        <span className="fi-collaboration-center-preview">
                            <bdi>
                                {preview ??
                                    t(
                                        'filament-schemas::components.collaboration_center.no_messages',
                                    )}
                            </bdi>
                        </span>
                    </a>
                </li>
            ))}
        </ul>
    )
}
