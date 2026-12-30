import { router } from '@inertiajs/react'
import { Checkbox } from '@ui-sdk/react/checkbox'
import {
    Collapsible,
    CollapsiblePanel,
    CollapsibleTrigger,
} from '@ui-sdk/react/collapsible'
import { Switch, SwitchThumb } from '@ui-sdk/react/switch'
import { Textarea } from '@ui-sdk/react/textarea'
import {
    type ReactNode,
    useContext,
    useId,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'
import { flushSync } from 'react-dom'

import type {
    AgentContextChoice,
    AgentConversation,
    AgentProps,
    AgentSuggestion,
} from '../core/contract'
import { sameValue } from '../core/expression'
import {
    AgentWorkspaceContext,
    request,
    type AgentForm,
    type AgentTable,
    type AgentWorkspace,
} from './agent-context'
import { ConversationView } from './agent-view'
import { Badge } from './badge'
import { Button } from './button'
import { CheckboxMark } from './checkbox'
import { CollaborationTime } from './collaboration-time'
import { useComponentColor } from './colors'
import { EmptyState } from './empty-state'
import { Icon } from './icon'
import { InputWrapper } from './input-wrapper'
import { Modal } from './modal'
import { Pagination } from './pagination'
import { trackColors } from './toggle'
import {
    translate,
    useLocalization,
    useTranslations,
    withDetails,
} from './translations'

export function AgentScope({
    agent,
    methodsUrl,
    children,
}: {
    agent?: AgentProps
    methodsUrl: string
    children: ReactNode
}) {
    const [forms] = useState(() => new Map<string, AgentForm>())
    const [tables] = useState(() => new Map<string, AgentTable>())
    const [selected, open] = useState<string>()

    useLayoutEffect(() => {
        if (selected === undefined) return
        function hide(event: PageTransitionEvent) {
            if (event.persisted) flushSync(() => open(undefined))
        }
        const unsubscribe = router.on('navigate', ({ detail }) => {
            if (detail.type === 'history' || detail.cached)
                flushSync(() => open(undefined))
        })
        window.addEventListener('pagehide', hide)
        return () => {
            unsubscribe()
            window.removeEventListener('pagehide', hide)
        }
    }, [selected])

    return (
        <AgentWorkspaceContext.Provider
            value={
                agent
                    ? { agent, methodsUrl, forms, tables, selected, open }
                    : null
            }
        >
            {children}
        </AgentWorkspaceContext.Provider>
    )
}

interface ConversationList {
    items: {
        id: string
        title: string
        preview: string
        shared: boolean
        updatedAt: string
    }[]
    hasMore: boolean
}

type ContextItem = Pick<
    AgentContextChoice | AgentSuggestion,
    'kind' | 'label' | 'component'
>

function choiceLabel(
    { kind, label, component }: ContextItem,
    items: ContextItem[],
) {
    if (
        kind !== 'draft' ||
        !component ||
        !items.some(
            (item) =>
                item.kind === kind &&
                item.label === label &&
                item.component !== component,
        )
    )
        return label
    const form = component
        .replace(/[_-]/g, ' ')
        .replace(/([a-z])([A-Z])/g, '$1 $2')
    return `${label} (${form[0].toUpperCase()}${form.slice(1)})`
}

function ContextTrigger({ count, first }: { count: number; first?: string }) {
    const t = useTranslations()
    return (
        <CollapsibleTrigger className="fi-agent-context-trigger">
            <bdi>
                {first !== undefined
                    ? t('filament-panels::agent.access.summary', {
                          item: first,
                      })
                    : t('filament-panels::agent.access.read', { count })}
            </bdi>
            {first !== undefined && count > 1 && (
                <bdi dir="ltr">+{count - 1}</bdi>
            )}
            <Icon alias="section.collapse-button" size="sm" />
        </CollapsibleTrigger>
    )
}

export function Conversations({
    workspace,
    onSelect,
}: {
    workspace: AgentWorkspace
    onSelect: (id: string) => void
}) {
    const t = useTranslations()
    const [list, setList] = useState<ConversationList | null>()
    const [page, setPage] = useState(1)
    useLayoutEffect(() => {
        const controller = new AbortController()
        setList(undefined)
        void request<ConversationList>(
            workspace,
            'list',
            { page },
            controller.signal,
        ).then(
            (result) => {
                if (!controller.signal.aborted) setList(result)
            },
            () => {
                if (!controller.signal.aborted) setList(null)
            },
        )
        return () => controller.abort()
    }, [workspace.agent.scope, workspace.methodsUrl, page])

    if (list === null)
        return <p role="alert">{t('filament-panels::agent.errors.history')}</p>
    if (!list)
        return (
            <p role="status">{t('filament-panels::agent.history.loading')}</p>
        )
    return (
        <>
            {!list.items.length && (
                <EmptyState
                    contained={false}
                    icon="panels::topbar.open-agent-button"
                    iconColor="gray"
                    heading={
                        page === 1
                            ? t('filament-panels::agent.history.empty')
                            : t('filament-panels::agent.history.end')
                    }
                    description={
                        page === 1
                            ? t('filament-panels::agent.history.description')
                            : null
                    }
                />
            )}
            <ul className="fi-collaboration-center-list">
                {list.items.map(({ id, title, preview, shared, updatedAt }) => (
                    <li key={id}>
                        <button type="button" onClick={() => onSelect(id)}>
                            <span className="fi-collaboration-center-title">
                                <bdi>{title}</bdi>
                            </span>
                            <CollaborationTime value={updatedAt} />
                            <span className="fi-collaboration-center-preview">
                                <bdi>
                                    {shared
                                        ? withDetails(
                                              t(
                                                  'filament-panels::agent.history.preview',
                                              ),
                                              { answer: preview },
                                          )
                                        : preview}
                                </bdi>
                            </span>
                        </button>
                    </li>
                ))}
            </ul>
            <Pagination
                label={t('filament-panels::agent.history.pagination')}
                page={page}
                hasMore={list.hasMore}
                onPageChange={setPage}
            />
        </>
    )
}

// Keep only a reference across Inertia visits. Reopening always asks the server for current access.
let recent: { scope: string; id: string } | undefined

export function Agent({ scope }: AgentProps) {
    const workspace = useContext(AgentWorkspaceContext)
    if (!workspace || workspace.agent.scope !== scope) return null
    return (
        <ConversationPanel
            key={`${scope}:${workspace.methodsUrl}`}
            workspace={workspace}
        />
    )
}

function ReviewSuggestion({
    workspace,
    thread,
    change,
    edits,
    index,
    latest,
    disabled,
}: {
    workspace: AgentWorkspace
    thread: AgentConversation
    change: AgentSuggestion
    edits: Map<string, symbol | null>
    index: number
    latest: boolean
    disabled: boolean
}) {
    const { t, dir } = useLocalization()
    const comparisonKey = 'filament-panels::agent.suggestion.comparison'
    const comparison = t(comparisonKey)
    // The fallback English arrow still points right in a right-to-left panel.
    const comparisonDirection =
        comparison === translate(comparisonKey) ? 'ltr' : dir
    const [value, setValue] = useState(change.value)
    const [current, setCurrent] = useState<ReturnType<typeof read>>()
    const [error, setError] = useState<string>()
    const [checking, setChecking] = useState(false)
    const [applied, setApplied] = useState(false)
    const editKey =
        change.kind === 'draft' ? `${thread.id}:${index}:${change.choice}` : ''
    const edit = edits.get(editKey)
    const canUndo =
        typeof edit === 'symbol' &&
        workspace.forms.get(change.component)?.session === edit
    const proposedId = useId()
    const card = useRef<HTMLDivElement>(null)
    const status = useRef<HTMLParagraphElement>(null)
    const pending = useRef<AbortController | null>(null)
    const atOrigin = thread.origin === workspace.agent.source?.key
    const label = choiceLabel(change, workspace.agent.source?.choices ?? [])
    useLayoutEffect(() => {
        if (!canUndo && latest && atOrigin && !disabled && !tableUpdating())
            review()
        return () => pending.current?.abort()
    }, [])
    useLayoutEffect(() => {
        if (applied) status.current?.focus()
    }, [applied])

    function read() {
        if (change.kind !== 'draft')
            return workspace.tables.get(change.component)?.describe(change)
        if (
            !workspace.agent.source?.choices.some(
                ({ key }) => key === change.choice,
            )
        )
            return
        const field = workspace.forms
            .get(change.component)
            ?.read(change.field, true)
        if (field === null || typeof field === 'string')
            return { before: field, original: change.original }
    }

    function tableUpdating() {
        return (
            change.kind !== 'draft' &&
            workspace.tables.get(change.component)?.isLoading()
        )
    }

    function review() {
        if (tableUpdating()) {
            setError(t('filament-panels::agent.errors.updating'))
            return
        }
        const next = read()
        setError(
            next === undefined
                ? t('filament-panels::agent.errors.change')
                : undefined,
        )
        setCurrent(next)
    }

    async function confirm() {
        if (pending.current || current === undefined) return
        if (tableUpdating()) {
            setError(t('filament-panels::agent.errors.updating'))
            return
        }
        const controller = new AbortController()
        pending.current = controller
        setError(undefined)
        setChecking(true)
        try {
            const latest = await request<AgentConversation>(
                workspace,
                'open',
                { id: thread.id },
                controller.signal,
            )
            if (controller.signal.aborted) return
            if (
                latest.revision !== thread.revision ||
                latest.origin !== workspace.agent.source?.key
            )
                throw new Error()
            if (!sameValue(current, read())) {
                setCurrent(undefined)
                setError(t('filament-panels::agent.errors.stale'))
                return
            }
            if (change.kind === 'draft') {
                if (
                    !workspace.forms
                        .get(change.component)
                        ?.apply(change.field, value)
                ) {
                    setError(t('filament-panels::agent.errors.conflict'))
                    return
                }
            } else if (!workspace.tables.get(change.component)?.apply(change))
                throw new Error()
            setApplied(true)
        } catch {
            if (!controller.signal.aborted)
                setError(t('filament-panels::agent.errors.apply'))
        } finally {
            if (!controller.signal.aborted) {
                pending.current = null
                setChecking(false)
            }
        }
    }

    if (canUndo && change.kind === 'draft' && atOrigin) {
        return (
            <div className="fi-agent-review">
                <div className="fi-agent-actions">
                    <strong dir="auto">
                        {withDetails(
                            t('filament-panels::agent.suggestion.edited'),
                            { label },
                        )}
                    </strong>
                    <Button
                        color="gray"
                        size="sm"
                        disabled={disabled}
                        onClick={() => {
                            const form = workspace.forms.get(change.component)
                            if (
                                form?.session !== edit ||
                                read()?.before !== change.value ||
                                !flushSync(() =>
                                    form.apply(change.field, change.original),
                                )
                            ) {
                                setError(
                                    t('filament-panels::agent.errors.undo'),
                                )
                                return
                            }
                            edits.set(editKey, null)
                            flushSync(review)
                            status.current?.focus()
                        }}
                    >
                        {t('filament-panels::agent.suggestion.undo')}
                    </Button>
                </div>
                <p>
                    <bdi dir={comparisonDirection}>
                        {withDetails(comparison, {
                            before:
                                change.original ||
                                t('filament-panels::agent.suggestion.empty'),
                            after:
                                change.value ||
                                t('filament-panels::agent.suggestion.empty'),
                        })}
                    </bdi>
                </p>
                {error && <p role="alert">{error}</p>}
            </div>
        )
    }
    if (applied)
        return (
            <p role="status" ref={status} tabIndex={-1}>
                {change.kind === 'draft'
                    ? t('filament-panels::agent.suggestion.draft_updated')
                    : t('filament-panels::agent.suggestion.table_updated')}
            </p>
        )
    if (!atOrigin)
        return (
            <p className="fi-agent-hint">
                {withDetails(t('filament-panels::agent.suggestion.return'), {
                    title: thread.title,
                })}
            </p>
        )
    if (change.kind === 'draft' && current?.before === change.value)
        return (
            <p role="status" dir="auto">
                {withDetails(t('filament-panels::agent.suggestion.matches'), {
                    label,
                    value:
                        change.value ||
                        t('filament-panels::agent.suggestion.empty'),
                })}
            </p>
        )
    return (
        <div className="fi-agent-review" ref={card}>
            {edit === null ? (
                <p role="status" ref={status} tabIndex={-1} dir="auto">
                    {withDetails(
                        t('filament-panels::agent.suggestion.undone'),
                        { label },
                    )}
                </p>
            ) : (
                edit === undefined &&
                latest &&
                change.kind === 'draft' &&
                thread.edits?.includes(change.choice) && (
                    <p role="status">
                        {t('filament-panels::agent.suggestion.skipped')}
                    </p>
                )
            )}
            <strong dir="auto">
                {t(`filament-panels::agent.access.${change.kind}`)}:{' '}
                <bdi>{label}</bdi>
            </strong>
            {error && <p role="alert">{error}</p>}
            {current === undefined ? (
                <>
                    <p dir="auto">
                        {change.kind === 'sort'
                            ? change.value === 'asc'
                                ? t(
                                      'filament-tables::table.sorting.fields.direction.options.asc',
                                  )
                                : t(
                                      'filament-tables::table.sorting.fields.direction.options.desc',
                                  )
                            : change.value ||
                              t('filament-panels::agent.suggestion.empty')}
                    </p>
                    <Button
                        color="gray"
                        size="sm"
                        disabled={disabled}
                        onClick={() => {
                            flushSync(review)
                            card.current
                                ?.querySelector<HTMLElement>(
                                    'textarea, button:last-child',
                                )
                                ?.focus()
                        }}
                    >
                        {t('filament-panels::agent.suggestion.review')}
                    </Button>
                </>
            ) : (
                <>
                    {'original' in current ? (
                        <>
                            {current.before !== current.original && (
                                <p role="status">
                                    {withDetails(
                                        t(
                                            'filament-panels::agent.suggestion.changed',
                                        ),
                                        {
                                            value:
                                                current.original ||
                                                t(
                                                    'filament-panels::agent.suggestion.empty',
                                                ),
                                        },
                                    )}
                                </p>
                            )}
                            <p dir="auto">
                                {withDetails(
                                    t(
                                        'filament-panels::agent.suggestion.current',
                                    ),
                                    {
                                        value:
                                            current.before ||
                                            t(
                                                'filament-panels::agent.suggestion.empty',
                                            ),
                                    },
                                )}
                            </p>
                            <label htmlFor={proposedId} dir="auto">
                                {withDetails(
                                    t(
                                        'filament-panels::agent.suggestion.proposed',
                                    ),
                                    { label },
                                )}
                            </label>
                            <InputWrapper>
                                <Textarea
                                    id={proposedId}
                                    dir={value ? 'auto' : undefined}
                                    className="fi-input"
                                    rows={2}
                                    value={value}
                                    onValueChange={setValue}
                                    disabled={checking}
                                />
                            </InputWrapper>
                        </>
                    ) : (
                        <p>
                            <bdi dir={comparisonDirection}>
                                {withDetails(current.text, current)}
                            </bdi>
                        </p>
                    )}
                    <div className="fi-agent-actions">
                        <Button
                            color="gray"
                            size="sm"
                            disabled={checking}
                            onClick={() => {
                                flushSync(() => {
                                    setError(undefined)
                                    setValue(change.value)
                                    setCurrent(undefined)
                                })
                                card.current?.querySelector('button')?.focus()
                            }}
                        >
                            {t('filament-panels::agent.suggestion.close')}
                        </Button>
                        <Button
                            size="sm"
                            disabled={disabled || checking}
                            onClick={() => void confirm()}
                        >
                            {change.kind === 'draft'
                                ? t(
                                      'filament-panels::agent.suggestion.apply_draft',
                                  )
                                : t(
                                      'filament-panels::agent.suggestion.apply_table',
                                  )}
                        </Button>
                    </div>
                </>
            )}
        </div>
    )
}

function ConversationPanel({ workspace }: { workspace: AgentWorkspace }) {
    const t = useTranslations()
    const {
        agent: { scope, source },
        selected,
        open,
    } = workspace
    const [thread, setThread] = useState<AgentConversation>()
    const [history, setHistory] = useState(false)
    const [sharing, setSharing] = useState(false)
    const shareColor = useComponentColor(
        sharing ? 'primary' : null,
        trackColors,
    )
    const [question, setQuestion] = useState('')
    const [choices, setChoices] = useState<AgentConversation['attached']>([])
    const [expanded, setExpanded] = useState(false)
    const [busy, setBusy] = useState(false)
    const [error, setError] = useState<string>()
    const [unavailable, setUnavailable] = useState<{
        id?: string
        revision?: number
        keys: string[]
    }>()
    const pending = useRef<AbortController | null>(null)
    const composer = useRef<HTMLTextAreaElement>(null)
    const messages = useRef<HTMLDivElement>(null)
    const contextId = useId()
    const sharingId = useId()
    const [edits] = useState(() => new Map<string, symbol | null>())
    const activeSource = useRef(source)
    useLayoutEffect(() => {
        activeSource.current = source
    }, [source])

    function reset() {
        pending.current?.abort()
        pending.current = null
        setThread(undefined)
        setQuestion('')
        if (selected !== '') setChoices([])
        setExpanded(false)
        setBusy(false)
        setError(undefined)
        setUnavailable(undefined)
        setHistory(false)
        setSharing(false)
    }

    useLayoutEffect(() => {
        reset()
        if (selected) void load('open', { id: selected })
        else if (selected === '' && !source) setHistory(true)
        return () => pending.current?.abort()
    }, [selected])

    useLayoutEffect(() => {
        if (thread && !busy) composer.current?.focus({ preventScroll: true })
        if (history || (!thread && !busy)) return
        // The inline comparisons read their current values during layout.
        const frame = requestAnimationFrame(() => {
            messages.current?.lastElementChild?.scrollIntoView({
                block: 'start',
            })
        })
        return () => cancelAnimationFrame(frame)
    }, [thread, busy, history])

    async function load(
        method: 'open' | 'send',
        data: Record<string, unknown>,
        editable?: Map<string, { session: symbol; original: unknown }>,
    ) {
        if (pending.current) return
        const controller = new AbortController()
        pending.current = controller
        setBusy(true)
        setError(undefined)
        try {
            const result = await request<AgentConversation>(
                workspace,
                method,
                data,
                controller.signal,
            )
            if (controller.signal.aborted) return
            if (
                method === 'send' &&
                editable &&
                !result.audience &&
                !result.readOnly &&
                result.revision > 0 &&
                result.origin === source?.key &&
                result.origin === activeSource.current?.key
            ) {
                const index = result.messages.length - 1
                for (const change of result.messages[index]?.suggestions ??
                    []) {
                    if (
                        change.kind !== 'draft' ||
                        !result.edits?.includes(change.choice)
                    )
                        continue
                    const sent = editable.get(change.choice)
                    const form = workspace.forms.get(change.component)
                    if (
                        change.original === change.value ||
                        !sent ||
                        !form ||
                        form.session !== sent.session ||
                        sent.original !== change.original ||
                        form.read(change.field, true) !== change.original ||
                        !activeSource.current.choices.some(
                            (item) =>
                                item.editable &&
                                item.key === change.choice &&
                                item.component === change.component &&
                                item.field === change.field,
                        )
                    )
                        continue
                    // Render each edit before checking the next field's visibility and value.
                    if (flushSync(() => form.apply(change.field, change.value)))
                        edits.set(
                            `${result.id}:${index}:${change.choice}`,
                            form.session,
                        )
                }
            }
            recent = { scope, id: result.id }
            setThread(result)
            const unchanged =
                unavailable?.id === result.id &&
                unavailable.revision === result.revision
            setChoices(
                unchanged
                    ? result.attached.filter(({ key }) =>
                          unavailable.keys.includes(key),
                      )
                    : result.attached,
            )
            setSharing(false)
            setUnavailable(undefined)
            if (!unchanged) setQuestion('')
        } catch {
            if (controller.signal.aborted) return
            // A failed follow-up can mean access was revoked. Keep only the user's question.
            setThread(undefined)
            setChoices([])
            setUnavailable(
                unavailable ?? {
                    id: thread?.id ?? (selected || undefined),
                    revision: thread?.revision,
                    keys: choices.map(({ key }) => key),
                },
            )
            setError(
                method === 'open'
                    ? t('filament-panels::agent.errors.unavailable')
                    : t('filament-panels::agent.errors.reply'),
            )
        } finally {
            if (!controller.signal.aborted) {
                pending.current = null
                setBusy(false)
            }
        }
    }

    function send() {
        if (busy || !question.trim() || tooManyChoices) return
        const included = audience ? [] : choices
        const draft: Record<string, unknown> = {}
        const editable = new Map<
            string,
            { session: symbol; original: unknown }
        >()
        const tables: Record<string, Record<string, string>> = {}
        for (const item of included) {
            const { key, kind, component, field } = item
            if (!component || (kind !== 'draft' && kind !== 'table')) continue
            const current = source?.choices.some((choice) => choice.key === key)
            if (kind === 'table') {
                if (!current || awayFromOrigin) continue
                const controls = workspace.tables.get(component)?.read()
                if (controls) tables[key] = controls
                continue
            }
            const form = current ? workspace.forms.get(component) : undefined
            const value = form?.read(field, false)
            if (value === undefined) {
                setExpanded(true)
                setError(
                    t('filament-panels::agent.errors.field', {
                        item: contextLabel(item, choices),
                    }),
                )
                return
            }
            draft[key] = value
            if (item.editable && form && !awayFromOrigin)
                editable.set(key, { session: form.session, original: value })
        }
        setExpanded(false)
        void load(
            'send',
            {
                id: thread?.id,
                revision: thread?.revision,
                source: source?.key,
                audience: sharing ? source?.audience?.key : undefined,
                question,
                choices: included.map(({ key }) => key),
                draft,
                tables: Object.keys(tables).length ? tables : undefined,
            },
            editable,
        )
    }

    function select(id: string) {
        if (!id && source) {
            // Forms register again during layout, so check the visible draft before opening.
            const defaults = new Set(source.defaults)
            const included = source.choices.filter(
                ({ key, kind, component, field }) => {
                    if (
                        !defaults.has(key) ||
                        kind === 'tool' ||
                        kind === 'selection'
                    )
                        return false
                    if (kind !== 'draft') return true
                    return (
                        component &&
                        workspace.forms.get(component)?.read(field, false) !==
                            undefined
                    )
                },
            )
            setChoices(
                included.map((choice) => ({ ...choice, title: source.title })),
            )
        }

        if (id === selected) {
            reset()
            if (id) void load('open', { id })
        } else open(id)
    }

    const audience =
        thread?.audience ?? (sharing ? source?.audience?.names : undefined)
    const tooManyChoices = !audience && choices.length > 50
    const awayFromOrigin = thread && thread.origin !== source?.key
    const selectedKeys = new Set(choices.map(({ key }) => key))
    const removedContext = thread?.attached.some(
        ({ key }) => !selectedKeys.has(key),
    )
    const target =
        !history && !unavailable
            ? (thread?.title ?? (!selected ? source?.title : undefined))
            : undefined
    const options = new Map(thread?.attached.map((item) => [item.key, item]))
    if (source) {
        for (const choice of source.choices) {
            if (
                awayFromOrigin &&
                (choice.kind === 'table' || choice.kind === 'tool')
            )
                continue
            options.set(choice.key, { ...choice, title: source.title })
        }
    }
    const hasContext = !audience && options.size > 0
    const items = Array.from(options.values())
    const editableDraft = awayFromOrigin
        ? undefined
        : choices.find((item) => item.editable)
    function contextLabel(
        item: AgentConversation['messages'][number]['coverage'][number],
        items: ContextItem[],
    ) {
        return `${item.title} · ${t(`filament-panels::agent.access.${item.kind}`)}: ${choiceLabel(item, items)}`
    }
    function itemLabel(choice: AgentConversation['attached'][number]) {
        if (choice.editable && !awayFromOrigin)
            return `${t('filament-panels::agent.access.editable')}: ${choiceLabel(choice, items)}`
        return awayFromOrigin || choice.title !== target
            ? contextLabel(choice, items)
            : `${t(`filament-panels::agent.access.${choice.kind}`)}: ${choiceLabel(choice, items)}`
    }

    const sending = busy && !unavailable && !!question
    const picker = hasContext && (
        <CollapsiblePanel>
            <div className="fi-agent-context">
                <p className="fi-agent-hint">
                    {items.some((item) => item.editable) && !awayFromOrigin
                        ? t('filament-panels::agent.access.editing')
                        : t('filament-panels::agent.access.heading')}
                </p>
                {removedContext && (
                    <p className="fi-agent-hint">
                        {t('filament-panels::agent.access.removed')}
                    </p>
                )}
                {items.map((choice) => (
                    <label key={choice.key}>
                        <Checkbox
                            className="fi-checkbox-input"
                            disabled={busy}
                            checked={selectedKeys.has(choice.key)}
                            onCheckedChange={(checked) => {
                                setError(undefined)
                                setChoices(
                                    checked
                                        ? [...choices, choice]
                                        : choices.filter(
                                              (item) => item.key !== choice.key,
                                          ),
                                )
                            }}
                        >
                            <CheckboxMark />
                        </Checkbox>
                        <bdi>{itemLabel(choice)}</bdi>
                    </label>
                ))}
            </div>
        </CollapsiblePanel>
    )

    return (
        <Modal
            heading={t('filament-panels::agent.heading')}
            description={
                history ? t('filament-panels::agent.history.heading') : target
            }
            afterHeader={
                target && (
                    <Badge color={audience ? 'primary' : 'gray'}>
                        {audience
                            ? t('filament-panels::agent.shared')
                            : t('filament-panels::agent.private')}
                    </Badge>
                )
            }
            width="lg"
            slideOver
            autofocus
            closeButton
            open={selected !== undefined}
            onOpenChange={(shown) =>
                shown
                    ? select(recent?.scope === scope ? recent.id : '')
                    : open(undefined)
            }
            trigger={
                <button
                    type="button"
                    className="fi-topbar-agent-btn"
                    aria-label={t('filament-panels::agent.open')}
                >
                    <Icon alias="panels::topbar.open-agent-button" size="lg" />
                </button>
            }
        >
            <div className="fi-agent">
                <div className="fi-agent-toolbar">
                    {(source || thread || unavailable) &&
                        (!unavailable || history || unavailable.id) && (
                            <Button
                                color="gray"
                                size="sm"
                                disabled={busy}
                                onClick={() => setHistory(!history)}
                            >
                                {history
                                    ? t('filament-panels::agent.history.back')
                                    : t('filament-panels::agent.history.show')}
                            </Button>
                        )}
                    {source && (history || thread || unavailable) && (
                        <Button
                            color="gray"
                            size="sm"
                            disabled={busy}
                            onClick={() => {
                                recent = undefined
                                select('')
                            }}
                        >
                            {t('filament-panels::agent.history.new')}
                        </Button>
                    )}
                </div>
                {history ? (
                    <Conversations workspace={workspace} onSelect={select} />
                ) : (
                    <>
                        {unavailable && (
                            <div className="fi-agent-turn">
                                {question && (
                                    <p className="fi-agent-question" dir="auto">
                                        {question}
                                    </p>
                                )}
                                {error && <p role="alert">{error}</p>}
                                <div className="fi-agent-actions">
                                    <Button
                                        color="gray"
                                        size="sm"
                                        disabled={busy}
                                        onClick={() =>
                                            unavailable.id
                                                ? void load('open', {
                                                      id: unavailable.id,
                                                  })
                                                : setHistory(true)
                                        }
                                    >
                                        {unavailable.id
                                            ? t(
                                                  'filament-panels::agent.history.reload',
                                              )
                                            : t(
                                                  'filament-panels::agent.history.open',
                                              )}
                                    </Button>
                                </div>
                            </div>
                        )}
                        {!unavailable && (thread || (!selected && source)) && (
                            <>
                                {!thread && !busy && (
                                    <EmptyState
                                        compact
                                        contained={false}
                                        icon="panels::topbar.open-agent-button"
                                        iconColor="gray"
                                        heading={t(
                                            'filament-panels::agent.welcome',
                                        )}
                                        description={
                                            audience
                                                ? t(
                                                      'filament-panels::agent.ask_shared',
                                                  )
                                                : editableDraft
                                                  ? t(
                                                        'filament-panels::agent.ask_with_edits',
                                                    )
                                                  : hasContext
                                                    ? t(
                                                          'filament-panels::agent.ask_with_access',
                                                      )
                                                    : t(
                                                          'filament-panels::agent.ask_private',
                                                      )
                                        }
                                    />
                                )}
                                {thread && audience && (
                                    <p>
                                        {withDetails(
                                            t(
                                                'filament-panels::agent.sharing.shared_with',
                                            ),
                                            { names: audience.join(', ') },
                                        )}
                                    </p>
                                )}
                                {!thread && source?.audience && (
                                    <div>
                                        <label className="fi-agent-share">
                                            <Switch
                                                ref={shareColor}
                                                className={
                                                    sharing
                                                        ? 'fi-toggle fi-toggle-on fi-color'
                                                        : 'fi-toggle fi-toggle-off'
                                                }
                                                checked={sharing}
                                                aria-describedby={
                                                    question && !busy
                                                        ? sharingId
                                                        : undefined
                                                }
                                                disabled={busy || !!question}
                                                onCheckedChange={(shared) => {
                                                    setSharing(shared)
                                                    setExpanded(false)
                                                }}
                                            >
                                                <SwitchThumb className="fi-toggle-thumb" />
                                            </Switch>
                                            <span>
                                                {withDetails(
                                                    t(
                                                        'filament-panels::agent.sharing.share_with',
                                                    ),
                                                    {
                                                        names: source.audience.names.join(
                                                            ', ',
                                                        ),
                                                    },
                                                )}
                                            </span>
                                        </label>
                                        {question && !busy && (
                                            <p
                                                className="fi-agent-hint"
                                                id={sharingId}
                                            >
                                                {t(
                                                    'filament-panels::agent.sharing.clear',
                                                )}
                                            </p>
                                        )}
                                    </div>
                                )}
                                <div
                                    ref={messages}
                                    className="fi-agent-messages"
                                    aria-live="polite"
                                >
                                    {thread?.messages.map(
                                        (
                                            {
                                                question,
                                                answer,
                                                coverage: offered,
                                                suggestions,
                                                views,
                                            },
                                            index,
                                        ) => {
                                            const coverage = offered.filter(
                                                ({ ran }) => ran !== false,
                                            )
                                            return (
                                                <div
                                                    className="fi-agent-turn"
                                                    key={`${thread.id}:${index}`}
                                                >
                                                    {question && (
                                                        <p
                                                            className="fi-agent-question"
                                                            dir="auto"
                                                        >
                                                            {question}
                                                        </p>
                                                    )}
                                                    <p dir="auto">{answer}</p>
                                                    {coverage.length ? (
                                                        <Collapsible className="fi-agent-coverage">
                                                            <ContextTrigger
                                                                count={
                                                                    coverage.length
                                                                }
                                                            />
                                                            <CollapsiblePanel>
                                                                {coverage.map(
                                                                    (
                                                                        item,
                                                                        index,
                                                                    ) => (
                                                                        <p
                                                                            key={
                                                                                index
                                                                            }
                                                                            className="fi-agent-hint"
                                                                        >
                                                                            <bdi>
                                                                                {contextLabel(
                                                                                    item,
                                                                                    coverage,
                                                                                )}
                                                                            </bdi>
                                                                        </p>
                                                                    ),
                                                                )}
                                                            </CollapsiblePanel>
                                                        </Collapsible>
                                                    ) : (
                                                        !audience && (
                                                            <p className="fi-agent-hint">
                                                                {t(
                                                                    'filament-panels::agent.access.unused',
                                                                )}
                                                            </p>
                                                        )
                                                    )}
                                                    {views?.map(
                                                        (view, position) => (
                                                            <ConversationView
                                                                key={
                                                                    view?.name ??
                                                                    position
                                                                }
                                                                workspace={
                                                                    workspace
                                                                }
                                                                id={thread.id}
                                                                message={index}
                                                                position={
                                                                    position
                                                                }
                                                                view={view}
                                                            />
                                                        ),
                                                    )}
                                                    {suggestions?.map(
                                                        (change) => (
                                                            <ReviewSuggestion
                                                                key={`${change.component}:${change.kind}:${change.kind === 'filter' ? change.filter : ''}:${change.field}`}
                                                                workspace={
                                                                    workspace
                                                                }
                                                                thread={thread}
                                                                change={change}
                                                                edits={edits}
                                                                index={index}
                                                                latest={
                                                                    index ===
                                                                    thread
                                                                        .messages
                                                                        .length -
                                                                        1
                                                                }
                                                                disabled={
                                                                    busy ||
                                                                    thread.revision ===
                                                                        0
                                                                }
                                                            />
                                                        ),
                                                    )}
                                                </div>
                                            )
                                        },
                                    )}
                                    {sending && (
                                        <div className="fi-agent-turn">
                                            <p
                                                className="fi-agent-question"
                                                dir="auto"
                                            >
                                                {question}
                                            </p>
                                            <p
                                                className="fi-agent-hint"
                                                role="status"
                                            >
                                                {t(
                                                    'filament-panels::agent.waiting',
                                                )}
                                            </p>
                                        </div>
                                    )}
                                </div>
                                {thread?.readOnly ? (
                                    <p className="fi-agent-hint">
                                        {t(
                                            'filament-panels::agent.sharing.read_only',
                                        )}
                                    </p>
                                ) : thread?.revision === 0 ? (
                                    <div className="fi-agent-turn">
                                        <p role="status">
                                            {t(
                                                'filament-panels::agent.missing_reply',
                                            )}
                                        </p>
                                        <div className="fi-agent-actions">
                                            <Button
                                                size="sm"
                                                color="gray"
                                                disabled={busy}
                                                onClick={() =>
                                                    void load('open', {
                                                        id: thread.id,
                                                    })
                                                }
                                            >
                                                {t(
                                                    'filament-panels::agent.check_again',
                                                )}
                                            </Button>
                                        </div>
                                    </div>
                                ) : (
                                    <form
                                        className="fi-agent-composer"
                                        onSubmit={(event) => {
                                            event.preventDefault()
                                            send()
                                        }}
                                    >
                                        {error && <p role="alert">{error}</p>}
                                        {audience && (
                                            <p className="fi-agent-hint">
                                                {t(
                                                    'filament-panels::agent.sharing.warning',
                                                )}
                                            </p>
                                        )}
                                        <InputWrapper>
                                            <Textarea
                                                ref={composer}
                                                className="fi-input"
                                                dir={
                                                    question && !sending
                                                        ? 'auto'
                                                        : undefined
                                                }
                                                rows={2}
                                                aria-label={t(
                                                    'filament-panels::agent.message',
                                                )}
                                                aria-describedby={
                                                    !audience && choices.length
                                                        ? contextId
                                                        : undefined
                                                }
                                                placeholder={t(
                                                    'filament-panels::agent.placeholder',
                                                )}
                                                maxLength={8000}
                                                value={sending ? '' : question}
                                                onValueChange={setQuestion}
                                                readOnly={busy}
                                                onKeyDown={(event) => {
                                                    if (
                                                        event.key === 'Enter' &&
                                                        (event.metaKey ||
                                                            event.ctrlKey) &&
                                                        !event.nativeEvent
                                                            .isComposing
                                                    ) {
                                                        event.preventDefault()
                                                        send()
                                                    }
                                                }}
                                            />
                                        </InputWrapper>
                                        <Collapsible
                                            open={expanded}
                                            onOpenChange={setExpanded}
                                        >
                                            <div className="fi-agent-actions">
                                                {hasContext && (
                                                    <ContextTrigger
                                                        count={choices.length}
                                                        first={
                                                            choices.length
                                                                ? itemLabel(
                                                                      editableDraft ??
                                                                          choices[0],
                                                                  )
                                                                : t(
                                                                      'filament-panels::agent.access.none',
                                                                  )
                                                        }
                                                    />
                                                )}
                                                <Button
                                                    type="submit"
                                                    disabled={
                                                        busy ||
                                                        tooManyChoices ||
                                                        !question.trim()
                                                    }
                                                >
                                                    {t(
                                                        'filament-panels::agent.send',
                                                    )}
                                                </Button>
                                            </div>
                                            {picker}
                                        </Collapsible>
                                        {!audience && choices.length > 0 && (
                                            <span hidden id={contextId}>
                                                {t(
                                                    'filament-panels::agent.access.allowed',
                                                    {
                                                        items: choices
                                                            .map(itemLabel)
                                                            .join('; '),
                                                    },
                                                )}
                                            </span>
                                        )}
                                        {tooManyChoices && (
                                            <p role="alert">
                                                {t(
                                                    'filament-panels::agent.access.limit',
                                                    { limit: 50 },
                                                )}
                                            </p>
                                        )}
                                    </form>
                                )}
                            </>
                        )}
                        {busy && !sending && (
                            <p role="status">
                                {t('filament-panels::agent.history.opening')}
                            </p>
                        )}
                    </>
                )}
            </div>
        </Modal>
    )
}
