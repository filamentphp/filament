import {
    Timeline as Activity,
    TimelineDescription,
    TimelineItem,
    TimelineTime,
} from '@ui-sdk/react/timeline'
import { useEffect, useLayoutEffect, useRef, useState } from 'react'

import type { TimelineProps, TimelineSourcePage } from '../core/contract'
import { ApprovalControls, ApprovalEntry } from './approval-entry'
import { Button } from './button'
import { useComponentMethod } from './component-methods'
import { focusFragment } from './follow-fragment'
import { HistoryEntry } from './history-entry'
import { MethodError } from './method-error'
import { denied, followSubscriptions, refreshQueue } from './realtime'
import {
    timelineEntryUrl,
    timelineRenderers,
    type TimelineEntryProps,
} from './timeline-source'
import { useTranslations } from './translations'

interface Target {
    source: string
    id: string
}

interface Load {
    focus?: Target
    older?: boolean
}

function TextEntry({ entry }: TimelineEntryProps) {
    return <>{typeof entry.data.text === 'string' && entry.data.text}</>
}

timelineRenderers.set('text', { Entry: TextEntry })
timelineRenderers.set('history', { Entry: HistoryEntry })
timelineRenderers.set('approvals', {
    Controls: ApprovalControls,
    Entry: ApprovalEntry,
})

function compare(left: string, right: string) {
    return left < right ? -1 : left > right ? 1 : 0
}

function append(previous: TimelineSourcePage[], pages: TimelineSourcePage[]) {
    const merged = []
    for (const page of pages) {
        const current = previous.find((source) => source.key === page.key)
        if (!current) {
            merged.push(page)
            continue
        }
        if (
            current.type !== page.type ||
            current.props.scope !== page.props.scope
        )
            return undefined

        const entries = new Map(
            current.entries.map((entry) => [entry.id, entry]),
        )
        for (const entry of page.entries) entries.set(entry.id, entry)

        merged.push({
            ...page,
            entries: [...entries.values()],
            nextCursor: current.nextCursor === null ? null : page.nextCursor,
        })
    }
    return merged
}

// Adds a source's newest entries without unloading the older ones already shown.
function prepend(previous: TimelineSourcePage[], pages: TimelineSourcePage[]) {
    const merged = []
    for (const page of pages) {
        const current = previous.find((source) => source.key === page.key)
        if (!current) {
            merged.push(page)
            continue
        }
        if (
            current.type !== page.type ||
            current.props.scope !== page.props.scope
        )
            return undefined

        // Keep only older entries the new page doesn't cover, so entries the server dropped disappear.
        const oldest = page.entries.at(-1)?.occurredAt
        const entries = new Map(page.entries.map((entry) => [entry.id, entry]))
        if (page.nextCursor !== null)
            for (const entry of current.entries)
                if (
                    !entries.has(entry.id) &&
                    (oldest === undefined || entry.occurredAt <= oldest)
                )
                    entries.set(entry.id, entry)

        merged.push({
            ...page,
            entries: [...entries.values()],
            nextCursor: current.nextCursor,
        })
    }
    return merged
}

export function Timeline({
    component,
    disabled = false,
    sources,
}: TimelineProps & { component: string }) {
    const t = useTranslations()
    const method = useComponentMethod(component)
    const owner = useRef<TimelineSourcePage[] | null>(null)
    const pending = useRef<AbortController | null>(null)
    const target = useRef<HTMLDivElement>(null)
    const [result, setResult] = useState<{
        initial: TimelineSourcePage[]
        pages: TimelineSourcePage[]
        focus?: Target
        linked?: Target
    }>()
    const [error, setError] = useState<Load>()
    const [loading, setLoading] = useState(false)
    const current = result?.initial === sources ? result : undefined
    const pages = current?.pages ?? sources
    const shown = useRef({ current, pages, method })
    shown.current = { current, pages, method }
    const live = pages.flatMap(({ key, props }) =>
        props.realtime ? [{ ...props.realtime, key }] : [],
    )
    const liveKey = JSON.stringify(live)

    useLayoutEffect(() => {
        owner.current = sources
        setLoading(false)
        setError(undefined)
        return () => {
            owner.current = null
            pending.current?.abort()
        }
    }, [component, sources])

    async function load({ focus, older }: Load = {}): Promise<void> {
        if (owner.current !== sources) return
        pending.current?.abort()
        const controller = new AbortController()
        const fragment = window.location.hash
        pending.current = controller
        setLoading(true)
        setError(undefined)

        const cursors = older
            ? Object.fromEntries(
                  pages
                      .filter((page) => page.nextCursor !== null)
                      .map((page) => [page.key, page.nextCursor]),
              )
            : undefined
        try {
            const response = await method.call<TimelineProps>(
                'getTimeline',
                { cursors, focus },
                controller.signal,
            )
            if (
                controller.signal.aborted ||
                (focus && window.location.hash !== fragment)
            )
                return

            const next = older
                ? append(shown.current.pages, response.sources)
                : response.sources
            if (!next) {
                setResult({ initial: sources, pages: [] })
                return load()
            }
            setResult({
                initial: sources,
                pages: next,
                focus,
                linked: focus ?? (older ? current?.linked : undefined),
            })
        } catch (failure) {
            if (controller.signal.aborted) return
            if (
                failure instanceof MethodError &&
                !failure.staleAssets &&
                (failure.redirected ||
                    [401, 403, 404, 410, 419].includes(failure.status))
            ) {
                setResult({ initial: sources, pages: [] })
                return
            }
            if (!focus || window.location.hash === fragment)
                setError({ focus, older })
        } finally {
            if (!controller.signal.aborted) setLoading(false)
        }
    }

    const openLink = useRef<() => void>(null)
    openLink.current = () => {
        const hash = new URLSearchParams(window.location.hash.slice(1))
        const source = hash.get('source')
        const id = hash.get('entry')
        if (hash.get('timeline') === component && source && id) {
            void load({ focus: { source, id } })
        } else if (current?.focus) void load()
        else if (error?.focus) setError(undefined)
    }

    useEffect(() => {
        const follow = () => openLink.current?.()
        follow()
        window.addEventListener('hashchange', follow)
        return () => {
            window.removeEventListener('hashchange', follow)
        }
    }, [component, sources])

    useEffect(() => {
        if (current?.focus) void focusFragment(target.current)
    }, [current])

    useEffect(() => {
        const subscriptions = JSON.parse(liveKey) as typeof live
        if (!subscriptions.length) return
        const controller = new AbortController()
        const { signal } = controller
        const queue = refreshQueue(async () => {
            if (owner.current !== sources) return
            const focus = shown.current.current?.focus
            try {
                const response = await shown.current.method.call<TimelineProps>(
                    'getTimeline',
                    { focus },
                    signal,
                )
                if (signal.aborted || owner.current !== sources) return
                // A link opened or closed during the read, so read again for the view now shown.
                if (shown.current.current?.focus !== focus)
                    return queue.schedule()
                setResult((previous) => {
                    const current =
                        previous?.initial === sources ? previous : undefined
                    if (current?.focus !== focus) return previous
                    if (current && focus)
                        return { ...current, pages: response.sources }
                    return {
                        initial: sources,
                        pages:
                            prepend(
                                current?.pages ?? sources,
                                response.sources,
                            ) ?? response.sources,
                        linked: current?.linked,
                    }
                })
            } catch (failure) {
                if (!signal.aborted && denied(failure))
                    setResult({ initial: sources, pages: [] })
            }
        }, signal)
        followSubscriptions(
            subscriptions,
            ({ key, scope }, socketId, timeout) =>
                shown.current.method.call(
                    `${key}:authorizeRealtime`,
                    { scope, socketId },
                    timeout,
                ),
            () => queue.schedule(),
            signal,
        )
        return () => controller.abort()
    }, [component, sources, liveKey])

    const renderers = pages.map((page) => {
        const renderer = timelineRenderers.get(page.type)
        if (!renderer)
            throw new Error(
                `Filament has no timeline renderer for \`${page.type}\`.`,
            )
        return {
            page,
            renderer,
            key: JSON.stringify([page.key, page.type, page.props.scope]),
            context: {
                component,
                disabled,
                sourceKey: page.key,
                props: page.props,
                refresh: () => load(),
                entryUrl: (id: string) =>
                    timelineEntryUrl(component, page.key, id),
            },
        }
    })
    // Don't show activity beyond the range covered by every paged source.
    let cutoff = ''
    if (!current?.focus) {
        for (const page of pages) {
            if (page.nextCursor === null || !page.entries.length) continue
            const oldest = page.entries.reduce((left, right) =>
                left.occurredAt < right.occurredAt ? left : right,
            )
            if (oldest.occurredAt > cutoff) cutoff = oldest.occurredAt
        }
    }
    const entries = renderers
        .flatMap(({ page, renderer, key, context }) =>
            page.entries.map((entry) => ({
                entry,
                key: `${key}:${entry.id}`,
                Entry: renderer.Entry,
                context,
            })),
        )
        .filter(
            ({ entry, context }) =>
                entry.occurredAt >= cutoff ||
                (current?.linked?.source === context.sourceKey &&
                    current.linked.id === entry.id),
        )
        .sort(
            (left, right) =>
                compare(right.entry.occurredAt, left.entry.occurredAt) ||
                compare(left.context.sourceKey, right.context.sourceKey) ||
                compare(left.entry.id, right.entry.id),
        )

    if (!pages.length && !error) return null

    return (
        <div className="fi-sc-timeline" aria-busy={loading}>
            {renderers.map(({ renderer, key, context }) => {
                const Controls = renderer.Controls
                return Controls && <Controls key={key} {...context} />
            })}
            {error && (
                <p role="alert">
                    {t('filament-schemas::components.timeline.load_error')}{' '}
                    <Button color="gray" onClick={() => load(error)}>
                        {t(
                            'filament-schemas::components.timeline.actions.retry.label',
                        )}
                    </Button>
                </p>
            )}
            {entries.length ? (
                <Activity
                    aria-label={t(
                        'filament-schemas::components.timeline.label',
                    )}
                >
                    {entries.map(({ entry, key, Entry, context }) => {
                        const focused =
                            current?.focus?.source === context.sourceKey &&
                            current.focus.id === entry.id
                        return (
                            <TimelineItem
                                key={key}
                                ref={focused ? target : undefined}
                            >
                                <TimelineTime
                                    dateTime={entry.occurredAt}
                                    dir="auto"
                                >
                                    {new Date(entry.occurredAt).toLocaleString(
                                        undefined,
                                        {
                                            dateStyle: 'medium',
                                            timeStyle: 'short',
                                        },
                                    )}
                                </TimelineTime>
                                <TimelineDescription>
                                    <Entry {...context} entry={entry} />
                                </TimelineDescription>
                            </TimelineItem>
                        )
                    })}
                </Activity>
            ) : (
                <p className="fi-sc-timeline-empty">
                    {t('filament-schemas::components.timeline.empty')}
                </p>
            )}
            {pages.some((page) => page.nextCursor !== null) && (
                <Button
                    color="gray"
                    disabled={loading}
                    onClick={() => load({ older: true })}
                >
                    {t(
                        'filament-schemas::components.timeline.actions.show_older.label',
                    )}
                </Button>
            )}
        </div>
    )
}
