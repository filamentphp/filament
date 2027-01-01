import DOMPurify from 'dompurify'
import {
    type ContextType,
    createContext,
    type ReactNode,
    type RefObject,
    useContext,
    useEffect,
    useRef,
    useState,
} from 'react'

import type {
    EntryProps,
    FormValue,
    LazyLoading,
    LazySchemaComponent,
    SchemaComponent,
} from '../core/contract'
import { Button } from './button'
import { useComponentMethod } from './component-methods'
import {
    ErrorNotificationsContext,
    notifyRequestFailure,
} from './error-notifications'
import { FormContext } from './form'
import { Icon } from './icon'
import { DeferredEntryContext, EntryLayout } from './infolists/entry'
import { LoadingIndicator } from './loading-indicator'
import { MethodError } from './method-error'
import { pageStateVersion } from './page-state'
import { independentRead, nextRefreshSequence } from './poll'
import { denied } from './realtime'
import { useHydratedHtml } from './rich-content'
import { PanelActiveContext } from './schema-panel'
import { type Translate, useTranslations } from './translations'

type VisibleNode = Exclude<SchemaComponent, { hidden: true }>

interface Latest {
    t: Translate
    method: ReturnType<typeof useComponentMethod>
    replace: (
        node: VisibleNode | null,
        sequence: number,
        results?: Map<string, SchemaComponent>,
    ) => void
    form: ContextType<typeof FormContext>
    errorNotifications: ContextType<typeof ErrorNotificationsContext>
}

/** One mounted placeholder, waiting for a read or included in one. */
interface Member {
    component: string
    definition: VisibleNode
    element: HTMLElement
    latest: RefObject<Latest>
    signal: AbortSignal
    waiting: boolean
    start: () => void
    restart: () => void
    fail: () => void
}

/** The explicit loading groups of one page schema, whose mounted members load together. */
export interface LazyGroups {
    members: Map<string, Set<Member>>
    retries: Map<string, Set<() => void>>
    scheduled: Set<string>
}

export function createLazyGroups(): LazyGroups {
    return { members: new Map(), retries: new Map(), scheduled: new Set() }
}

/** The groups that a page's or a dialog's schemas share. */
export const LazyGroupsContext = createContext<LazyGroups | null>(null)

function join<Item>(map: Map<string, Set<Item>>, name: string, item: Item) {
    let items = map.get(name)
    if (!items) map.set(name, (items = new Set()))
    items.add(item)
    return () => {
        items.delete(item)
        if (!items.size && map.get(name) === items) map.delete(name)
    }
}

// Members mounted in the same render join the read that the first of them starts.
function loadGroup(groups: LazyGroups, group: string) {
    if (groups.scheduled.has(group)) return
    groups.scheduled.add(group)
    queueMicrotask(() => {
        groups.scheduled.delete(group)
        void load([...(groups.members.get(group) ?? [])], group)
    })
}

function inDocumentOrder(members: Iterable<Member>) {
    return [...members].sort((first, second) =>
        first.element.compareDocumentPosition(second.element) &
        Node.DOCUMENT_POSITION_PRECEDING
            ? 1
            : -1,
    )
}

async function load(candidates: Member[], group?: string) {
    const members = candidates.filter(
        (member) => member.waiting && !member.signal.aborted,
    )
    if (!members.length) return
    for (const member of members) member.start()

    // A read can wait for a slot, so it addresses the members still mounted when it starts.
    let dispatched = members
    let keys: string[] = []
    const controller = new AbortController()
    const active = new Set(members)
    const leave = members.map((member) => {
        const abort = () => {
            active.delete(member)
            if (!active.size) controller.abort()
        }
        member.signal.addEventListener('abort', abort, { once: true })
        return () => member.signal.removeEventListener('abort', abort)
    })
    const sequence = nextRefreshSequence()
    let sent: Record<string, FormValue> | undefined
    let sentPageState = pageStateVersion()
    let nodes: Map<string, SchemaComponent> | null | undefined
    let status: number | undefined
    try {
        const result = await independentRead((signal) => {
            dispatched = inDocumentOrder(
                [...active].filter((member) => member.element.isConnected),
            )
            const [first] = dispatched
            if (!first) {
                controller.abort()
                return Promise.reject(controller.signal.reason)
            }
            keys = [...new Set(dispatched.map((member) => member.component))]
            sent = first.latest.current.form?.currentValues()
            sentPageState = pageStateVersion()
            return first.latest.current.method.call<unknown>(
                'filament:load',
                group === undefined ? {} : { components: keys, group },
                signal,
            )
        }, controller.signal)
        const results = group === undefined ? [result] : result
        if (!Array.isArray(results))
            throw new Error('Invalid lazy load response.')
        nodes = new Map()
        for (const node of results as (SchemaComponent | null)[]) {
            if (!node || !keys.includes(node.key!) || nodes.has(node.key!))
                throw new Error('Invalid lazy load response.')
            nodes.set(node.key!, node)
        }
        // A missing member's result must not leave it loading or show another's.
        if (nodes.size !== keys.length)
            throw new Error('Invalid lazy load response.')
        for (const member of dispatched) {
            const node = nodes.get(member.component)!
            if (
                node.type !== member.definition.type ||
                (!node.hidden && node.lazyLoaded)
            )
                throw new Error('Invalid lazy load response.')
        }
    } catch (error) {
        nodes = denied(error) ? null : undefined
        if (error instanceof MethodError) status = error.status
    } finally {
        for (const release of leave) release()
    }

    const current = inDocumentOrder(active).filter(
        (member) => member.element.isConnected,
    )
    const [first] = current
    if (controller.signal.aborted || !first) return
    // Coalesce edits and page state changes, such as applied filters, made during this read into one request for the latest values.
    // A denial may concern a member removed during the read, so the rest load again.
    if (
        first.latest.current.form?.currentValues() !== sent ||
        pageStateVersion() !== sentPageState ||
        (nodes === null && current.length < dispatched.length)
    ) {
        for (const member of current) member.restart()
        return
    }
    if (nodes === undefined) {
        for (const member of current) member.fail()
        notifyRequestFailure(first.latest.current.errorNotifications, status, {
            title: first.latest.current.t('filament::loading.failed'),
        })
        return
    }
    // A parent can resend a nested placeholder after its original member has left.
    if (nodes && current.length < dispatched.length) {
        const mounted = new Set(current.map((member) => member.component))
        for (const key of nodes.keys()) if (!mounted.has(key)) nodes.delete(key)
    }
    for (const member of current) {
        const node = nodes?.get(member.component)
        member.latest.current.replace(
            node && !node.hidden ? node : null,
            sequence,
            nodes && nodes.size > 1 ? nodes : undefined,
        )
    }
}

export function useLoadingPlaceholder(source?: string) {
    const html = useHydratedHtml(source)
    return html ? (
        <div
            className="fi-loading-placeholder-content"
            aria-hidden="true"
            inert
            dangerouslySetInnerHTML={{
                __html: DOMPurify.sanitize(html, {
                    ALLOWED_TAGS: ['div', 'span', 'p', 'strong', 'em', 'br'],
                    ALLOWED_ATTR: ['class'],
                }),
            }}
        />
    ) : undefined
}

export function LazyContent({
    component,
    definition,
    loading,
    groups,
    loaded = false,
    loadedProps,
    slots,
    body,
    children,
    replace,
}: {
    component: string
    definition: VisibleNode
    loading: LazyLoading | LazySchemaComponent['lazyLoaded']
    groups: LazyGroups
    /** Whether a deferred entry has loaded, so its renderer's value replaces the loading state. */
    loaded?: boolean
    /** A loaded deferred entry's props, whose label settings its layout uses. */
    loadedProps?: unknown
    /** A deferred entry's named slots, which stay mounted when it loads. */
    slots?: Record<string, ReactNode>
    /** A deferred entry's child components, which stay mounted when it loads. */
    body?: ReactNode
    /** A loaded deferred entry's renderer, which renders only its value. */
    children?: ReactNode
    replace: (
        node: VisibleNode | null,
        sequence: number,
        results?: Map<string, SchemaComponent>,
    ) => void
}) {
    const element = useRef<HTMLDivElement>(null)
    const form = useContext(FormContext)
    const method = useComponentMethod(component)
    const errorNotifications = useContext(ErrorNotificationsContext)
    const t = useTranslations()
    const latest = useRef<Latest>({
        method,
        replace,
        form,
        errorNotifications,
        t,
    })
    latest.current = { method, replace, form, errorNotifications, t }
    const [failure, setFailure] = useState<VisibleNode>()
    const failed = failure === definition
    const active = useContext(PanelActiveContext)
    const errors = loading.fields?.filter((name) =>
        Object.hasOwn(form?.errors ?? {}, name),
    )
    const invalid = !!errors?.length
    const deferredError =
        invalid && !failed && !loaded ? JSON.stringify(errors) : undefined
    const group = 'group' in loading ? loading.group : undefined
    const entry = 'entry' in loading ? loading.entry : undefined

    useEffect(() => {
        if (failed || loaded) return
        const target = element.current!
        const controller = new AbortController()
        const observer = new IntersectionObserver(([entry]) => {
            if (entry?.isIntersecting) request()
        })
        function linked() {
            const timeline = new URLSearchParams(location.hash.slice(1)).get(
                'timeline',
            )
            return (
                timeline === component || timeline?.startsWith(`${component}.`)
            )
        }
        function follow() {
            // Dotted keys can share a prefix. Only the matching timeline can reveal its panel.
            if (linked()) request()
        }
        function request() {
            if (!member.waiting || controller.signal.aborted) return
            if (group === undefined || !active) void load([member], group)
            else loadGroup(groups, group)
        }
        const member: Member = {
            component,
            definition,
            element: target,
            latest,
            signal: controller.signal,
            waiting: true,
            start() {
                member.waiting = false
                observer.disconnect()
            },
            restart() {
                member.waiting = true
                if ((active && invalid) || linked()) request()
                else if (active) observer.observe(target)
            },
            fail: () => setFailure(definition),
        }
        const leave =
            group === undefined || !active
                ? null
                : join(groups.members, group, member)
        if (active && invalid) {
            target.dispatchEvent(
                new CustomEvent('filament:reveal', { bubbles: true }),
            )
            request()
        } else {
            if (active) observer.observe(target)
            follow()
            window.addEventListener('hashchange', follow)
        }
        return () => {
            window.removeEventListener('hashchange', follow)
            observer.disconnect()
            controller.abort()
            leave?.()
        }
    }, [active, component, definition, failed, invalid, group, groups, loaded])

    // Retrying any failed member of a group retries the others that failed with it.
    useEffect(() => {
        if (!failed || group === undefined) return
        return join(groups.retries, group, () => setFailure(undefined))
    }, [failed, group, groups])

    function retry() {
        const target = element.current!
        const owner =
            target.closest<HTMLElement>('[data-fi-lazy-owner]') ?? target
        owner.tabIndex = -1
        owner.focus({ preventScroll: true })
        if (group === undefined) setFailure(undefined)
        else for (const reset of groups.retries.get(group) ?? []) reset()
    }

    const placeholder = useLoadingPlaceholder(loading.placeholder)

    const loadingLabel = t('filament::loading.indicator')
    const indicator = placeholder ? (
        <div role="status">
            <span className="fi-sr-only">{loadingLabel}</span>
            {placeholder}
        </div>
    ) : (
        <LoadingIndicator label={loadingLabel} />
    )

    if (entry) {
        return (
            <div
                ref={element}
                tabIndex={loaded ? undefined : -1}
                aria-busy={loaded ? undefined : !failed}
                data-fi-deferred-error={deferredError}
            >
                <EntryLayout
                    {...(loaded
                        ? (loadedProps as EntryProps)
                        : { ...entry, helperText: null })}
                    slots={slots}
                    value={
                        loaded ? (
                            <DeferredEntryContext.Provider value={true}>
                                {children}
                            </DeferredEntryContext.Provider>
                        ) : failed ? (
                            <span className="fi-lazy-loaded-state-error">
                                <Icon
                                    alias="lazy-loaded-state.error"
                                    size="sm"
                                />
                                <span>{t('filament::loading.error')}</span>
                                <Button
                                    type="button"
                                    aria-label={t(
                                        'filament::loading.retry_label',
                                        { label: entry.label },
                                    )}
                                    color="gray"
                                    size="xs"
                                    onClick={retry}
                                >
                                    {t('filament::loading.retry')}
                                </Button>
                            </span>
                        ) : (
                            <div className="fi-lazy-loaded-state-loading">
                                {indicator}
                            </div>
                        )
                    }
                >
                    {body}
                </EntryLayout>
            </div>
        )
    }

    return (
        <div
            ref={element}
            className="fi-sc fi-sc-loading"
            tabIndex={-1}
            aria-busy={!failed}
            data-fi-deferred-error={deferredError}
            data-fi-type={definition.type}
        >
            {failed ? (
                <div className="fi-sc-loading-error">
                    <Button
                        type="button"
                        color="gray"
                        size="sm"
                        onClick={retry}
                    >
                        {t('filament::loading.retry')}
                    </Button>
                </div>
            ) : (
                <div className="fi-sc-loading-indicator">{indicator}</div>
            )}
        </div>
    )
}
