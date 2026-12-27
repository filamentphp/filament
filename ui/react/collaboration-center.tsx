import { router } from '@inertiajs/react'
import {
    Pagination,
    PaginationItem,
    PaginationList,
    PaginationNext,
    PaginationPrevious,
} from '@ui-sdk/react/pagination'
import { Tabs, TabsList, TabsPanel, TabsTab } from '@ui-sdk/react/tabs'
import { useLayoutEffect, useRef, useState } from 'react'
import { flushSync } from 'react-dom'

import type { CollaborationCenterProps } from '../core/contract'
import { Badge } from './badge'
import { Button } from './button'
import { useComponentMethod } from './component-methods'
import { EmptyState } from './empty-state'
import { followFragment } from './follow-fragment'
import { useFieldState } from './form'
import { Icon } from './icon'
import { isSafeUrl } from './infolists/entry'
import { withAttributes } from './input-attributes'
import { denied } from './realtime'

type Tab = keyof CollaborationCenterProps['counts']

const usedSnapshots = new WeakSet<CollaborationCenterProps['items']>()

const tabs = [
    {
        value: 'joined',
        label: 'Joined',
        heading: 'No discussions joined',
        description: 'Discussions you post in will appear here.',
    },
    {
        value: 'following',
        label: 'Following',
        heading: 'You’re not following any discussions',
        description:
            'Follow a discussion to find it here, even before you reply.',
    },
    {
        value: 'unread',
        label: 'Unread',
        heading: 'No unread messages',
        description: 'You’re all caught up.',
    },
    {
        value: 'mentions',
        label: 'Mentions',
        heading: 'No mentions yet',
        description: 'Messages that mention you will appear here.',
    },
] as const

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
    const method = useComponentMethod(component)
    const inForm = !!useFieldState()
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
            flushSync(() => setView({ tab, page }))
        }
        function show(event: PageTransitionEvent) {
            if (event.persisted) void load(tab, page)
        }
        const unsubscribe = router.on('navigate', ({ detail }) => {
            if (detail.type === 'history' || detail.cached) {
                flushSync(() => void load(tab, page))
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
                    Could not load discussions.
                    <Button color="gray" onClick={() => changePage(page)}>
                        Retry
                    </Button>
                </div>
            </div>
        )
    } else if (displayed) {
        const { tab, page, result } = displayed
        const pageCount = Math.max(page, Math.ceil(result.counts[tab] / 25))
        const active = tabs.find(({ value }) => value === tab)!
        content = (
            <div inert={!!previous} aria-hidden={!!previous}>
                {result.items.length ? (
                    <DiscussionList items={result.items} />
                ) : (
                    <EmptyState
                        contained={false}
                        icon="schemas::collaboration-center.empty-state"
                        iconColor="gray"
                        heading={page > 1 ? 'No more results' : active.heading}
                        description={
                            page > 1
                                ? 'Go back to the previous page.'
                                : active.description
                        }
                    />
                )}
                {pageCount > 1 && (
                    <Pagination
                        className="fi-pagination"
                        aria-label={`${active.label} pages`}
                        page={page}
                        pageCount={pageCount}
                        onPageChange={changePage}
                    >
                        <span className="fi-pagination-overview" role="status">
                            Page {page} of {pageCount}
                        </span>
                        <PaginationList className="fi-pagination-items">
                            <PaginationItem className="fi-pagination-item">
                                <PaginationPrevious
                                    className="fi-pagination-item-btn"
                                    aria-label="Previous"
                                >
                                    <Icon
                                        alias="pagination.previous-button"
                                        size="sm"
                                        fallback="‹"
                                    />
                                </PaginationPrevious>
                            </PaginationItem>
                            <PaginationItem className="fi-pagination-item">
                                <PaginationNext
                                    className="fi-pagination-item-btn"
                                    aria-label="Next"
                                >
                                    <Icon
                                        alias="pagination.next-button"
                                        size="sm"
                                        fallback="›"
                                    />
                                </PaginationNext>
                            </PaginationItem>
                        </PaginationList>
                    </Pagination>
                )}
            </div>
        )
    }

    return (
        <section
            aria-label="Collaboration center"
            {...withAttributes(extraAttributes, {
                className: 'fi-collaboration-center',
            })}
        >
            <Tabs
                value={tab}
                activation="manual"
                onValueChange={(next) => {
                    if (next) void load(next, 1, displayed)
                }}
            >
                <TabsList className="fi-tabs" aria-label="Discussions">
                    {tabs.map(({ value, label }) => (
                        <TabsTab
                            key={value}
                            value={value}
                            className="fi-tabs-item"
                            ref={tab === value ? selected : undefined}
                        >
                            <span className="fi-tabs-item-label">{label}</span>
                            <Badge color={tab === value ? 'primary' : 'gray'}>
                                {displayed?.result.counts[value] ?? '–'}
                            </Badge>
                        </TabsTab>
                    ))}
                </TabsList>
                {tabs.map(({ value }) => (
                    <TabsPanel
                        key={value}
                        value={value}
                        aria-busy={!result && !error}
                    >
                        {value === tab && content}
                        {value === tab && !result && !error && (
                            <div className="fi-sc fi-sc-loading">
                                <div
                                    role="status"
                                    className="fi-sc-loading-indicator"
                                >
                                    <span className="fi-sr-only">
                                        Loading discussions…
                                    </span>
                                    <span aria-hidden="true">
                                        Loading discussions…
                                    </span>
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
                                    <span className="fi-sr-only">Unread: </span>
                                </span>
                            )}
                            <bdi>{title}</bdi>
                        </span>
                        {occurredAt && (
                            <time dateTime={occurredAt} dir="auto">
                                {new Date(occurredAt).toLocaleString(
                                    undefined,
                                    {
                                        dateStyle: 'medium',
                                        timeStyle: 'short',
                                    },
                                )}
                            </time>
                        )}
                        <span className="fi-collaboration-center-preview">
                            <bdi>{preview ?? 'No messages yet'}</bdi>
                        </span>
                    </a>
                </li>
            ))}
        </ul>
    )
}
