import {
    type AgentProps,
    AgentScope,
    Badge,
    Entry,
    type EntryProps,
    builtInRenderers,
    type ComponentRenderer,
    type DataBinding,
    dataMethods,
    Button,
    Dropdown,
    DropdownDivider,
    DropdownItem,
    IconButton,
    Link,
    LoadingIndicator,
    Pagination,
    type Localization,
    openAction,
    registerAgentViews,
    registerChartPlugin,
    registerComponents,
    registerRichEditorExtensions,
    registerRichEditorTools,
    Schema,
    type SchemaComponent,
    type TextColumnProps,
    Notifications,
    UnorderedList,
    useSchemaVisibility,
} from '@filament-hq/ui/react'
import '@filament-hq/ui/theme.css'
import { Mark } from '@tiptap/core'
import { type ReactNode, StrictMode, useMemo, useState } from 'react'
import { createRoot } from 'react-dom/client'

import { MethodsUrlContext } from '../../../react/call-method'
import { useComponentMethod } from '../../../react/component-methods'
import { configureRealtime, type Realtime } from '../../../react/realtime'
import { timelineRenderers } from '../../../react/timeline-source'
import { RatingField, type RatingFieldProps } from './rating'

declare global {
    interface Window {
        exampleSchema: SchemaComponent[]
        exampleLocalization?: Localization
        chartPlugin?: Parameters<typeof registerChartPlugin>[0]
        realtime?: Realtime
        entryRenders?: EntryProps[]
        openAction: typeof openAction
    }
}

window.openAction = openAction
configureRealtime(window.realtime)
if (window.chartPlugin) registerChartPlugin(window.chartPlugin)

registerRichEditorExtensions({
    keyboard: Mark.create({
        name: 'keyboard',
        renderHTML: () => ['kbd', 0],
        addKeyboardShortcuts() {
            return {
                'Mod-Shift-k': () =>
                    this.editor.commands.toggleMark('keyboard'),
            }
        },
    }),
})

registerRichEditorTools({
    keyboard: {
        run: (editor) => editor.chain().focus().toggleMark('keyboard').run(),
    },
    citation: {
        arguments({ state: { doc, selection } }) {
            return { author: doc.textBetween(selection.from, selection.to) }
        },
        run(editor, result) {
            if (
                result &&
                typeof result === 'object' &&
                'author' in result &&
                typeof result.author === 'string'
            ) {
                editor.commands.insertContent({
                    type: 'text',
                    text: `(${result.author})`,
                })
            }
        },
    },
})

timelineRenderers.set('messages', {
    Controls({ component, sourceKey, refresh, disabled }) {
        const method = useComponentMethod(component)
        return (
            <button
                type="button"
                disabled={disabled}
                onClick={async () => {
                    await method.write(`${sourceKey}:post`, {})
                    await refresh()
                }}
            >
                Post update
            </button>
        )
    },
    Entry({ entry, entryUrl }) {
        return (
            <a href={entryUrl(entry.id)}>
                {typeof entry.data.text === 'string' && entry.data.text}
            </a>
        )
    },
})

function Card({ header = 'Overview' }: { header?: ReactNode }) {
    return <article>{header}</article>
}

function TeamPicker({ componentKey }: { componentKey: string }) {
    const { write } = useComponentMethod(componentKey)
    const [team, setTeam] = useState('')
    const [pending, setPending] = useState(false)

    return (
        <>
            <Dropdown
                trigger={
                    <IconButton
                        label="Assign team"
                        tooltip="Choose a team"
                        icon="heroicon-user-plus"
                        disabled={pending}
                        focusableWhenDisabled
                    />
                }
            >
                <DropdownItem
                    render={<button type="button" />}
                    icon="heroicon-banknotes"
                    badge={0}
                    badgeColor="success"
                    onClick={async () => {
                        setPending(true)
                        await write('assign', { team: 'Finance' })
                        setTeam('Finance')
                        setPending(false)
                    }}
                >
                    Finance
                </DropdownItem>
                <DropdownItem disabled href="#unavailable">
                    Unavailable
                </DropdownItem>
                <DropdownDivider />
                <DropdownItem href="#teams" color="primary">
                    Manage teams
                </DropdownItem>
            </Dropdown>
            {pending && <LoadingIndicator label="Assigning…" />}
            {team && (
                <Link href="#finance" target="_blank" rel="noopener">
                    {team}
                </Link>
            )}
        </>
    )
}

function InvoiceLinks() {
    const [perPage, setPerPage] = useState(10)
    return (
        <>
            <Button render={<a href="#new" />}>New invoice</Button>
            <Pagination
                page={2}
                total={23}
                perPage={perPage}
                pageOptions={[5, 10]}
                onPerPageChange={setPerPage}
                getHref={(page) => `#page-${page}-${perPage}`}
            />
            <Pagination
                label="Unpaid"
                page={1}
                hasMore
                getHref={(page) => `#unpaid-${page}`}
            />
            <Pagination
                label="Paid"
                previousCursor="a+b"
                nextCursor={null}
                getHref={(cursor) => `#paid-${encodeURIComponent(cursor)}`}
            />
        </>
    )
}

function Summary({ schema }: { schema: SchemaComponent[] }) {
    const isVisible = useSchemaVisibility()
    return schema.some(isVisible) ? (
        <Schema schema={schema} />
    ) : (
        <p>No details</p>
    )
}

function BrowserBuilt({
    nodes,
    bindings,
}: {
    nodes: SchemaComponent[]
    bindings: Record<string, DataBinding>
}) {
    const methods = useMemo(
        () => dataMethods(nodes, bindings),
        [nodes, bindings],
    )
    return <Schema schema={nodes} methods={methods} />
}

const summary: ComponentRenderer = (_props, { schema }) => (
    <Summary schema={schema} />
)
summary.layoutOnly = true

const orderedList: ComponentRenderer = (_props, { schema, layout }) => (
    <Schema schema={schema} layout={layout} list="ol" />
)
orderedList.hideWhenEmpty = true

function ProjectCount({ componentKey }: { componentKey: string }) {
    const { call } = useComponentMethod(componentKey)
    const [count, setCount] = useState<number>()
    return (
        <button
            type="button"
            onClick={async () => {
                const page = await call<{ total: number }>(
                    'readData',
                    { attributes: ['name'], perPage: 1 },
                    new AbortController().signal,
                )
                setCount(page.total)
            }}
        >
            Project count: {count}
        </button>
    )
}

registerAgentViews({
    projects: ({ direction, owner }) => ({
        schema: [
            { type: 'project-count', key: 'count', props: {} },
            {
                type: 'table',
                key: 'projects',
                lazyLoaded: { target: 'component' },
                props: {
                    columns: [
                        { name: 'name', label: 'Project', sortable: true },
                    ],
                    searchable: true,
                    searchDebounce: 0,
                    records: [],
                    appliedFilters: { owner },
                    filters: [
                        {
                            type: 'text-input',
                            props: {
                                name: 'owner',
                                label: 'Owner',
                                type: 'text',
                            },
                        },
                    ],
                    sort: 'name',
                    direction: direction === 'desc' ? 'desc' : 'asc',
                    page: 1,
                    perPage: 2,
                    paginationPageOptions: [2],
                    total: 0,
                    hasRecordUrl: false,
                },
            },
        ],
        bindings: {
            count: { url: '/_data/projects', list: 'recent' },
            projects: { url: '/_data/projects' },
        },
    }),
    summary: ({ text }) => ({
        schema: [{ type: 'analysis', props: { text } }],
    }),
})

registerComponents({
    'project-count': (_props, { key }) => <ProjectCount componentKey={key} />,
    analysis: ({ text }: { text: string }) => <p>{text}</p>,
    'team-picker': (_props, { key }) => <TeamPicker componentKey={key} />,
    'invoice-links': () => <InvoiceLinks />,
    amount: builtInRenderers['text-input'],
    members: builtInRenderers.repeater,
    'office-image': builtInRenderers.image,
    summary,
    card: (_props, { slots }) => <Card {...slots} />,
    rating: (props: RatingFieldProps, { slots }) => (
        <RatingField {...props} slots={slots} />
    ),
    'ordered-list': orderedList,
    'direct-list': ({ items }: { items: SchemaComponent[] }) => (
        <UnorderedList schema={items} size={null} />
    ),
    metadata: () => <input type="hidden" name="source" value="profile" />,
    plain: ({ content }: { content: string | null }) =>
        content === null ? null : <span>{content}</span>,
    'status-column': ({ state }: TextColumnProps) => (
        <Badge>{state === 'open' ? 'Open' : 'Closed'}</Badge>
    ),
    embedded: ({
        nodes,
        url,
        localization,
    }: {
        nodes: SchemaComponent[]
        url: string
        localization?: Localization
    }) => (
        <Schema schema={nodes} methodsUrl={url} localization={localization} />
    ),
    'browser-built': BrowserBuilt,
    // Records the props each render receives, to prove deferred entries only render loaded props.
    'recorded-entry': (props: EntryProps, { children, slots }) => {
        ;(window.entryRenders ??= []).push(props)
        return (
            <Entry {...props} slots={slots} renderState={String}>
                {children}
            </Entry>
        )
    },
    raw: (_props, { schema, layout }) => (
        <Schema schema={schema} layout={layout} />
    ),
    broken: ({ fixed }: { fixed: boolean }) => <Broken fixed={fixed} />,
    throwing: ({ items }: { items: string[] }) => (
        <ul>
            {items.map((item) => (
                <li key={item}>{item}</li>
            ))}
        </ul>
    ),
})

function Broken({ fixed }: { fixed: boolean }) {
    if (!fixed) throw new Error('The broken component failed.')
    return <p>Recovered</p>
}

const agent = window.exampleSchema.find(({ type }) => type === 'agent')
    ?.props as AgentProps | undefined

const example = (
    <Notifications>
        <MethodsUrlContext.Provider value="/">
            <main>
                <h1>Workspace settings</h1>
                <AgentScope agent={agent} methodsUrl="/">
                    <Schema
                        schema={window.exampleSchema}
                        localization={window.exampleLocalization}
                        layout={{ columns: { lg: 2 } }}
                    />
                </AgentScope>
            </main>
        </MethodsUrlContext.Provider>
    </Notifications>
)

createRoot(document.getElementById('root')!).render(
    document.body.hasAttribute('data-strict') ? (
        <StrictMode>{example}</StrictMode>
    ) : (
        example
    ),
)
