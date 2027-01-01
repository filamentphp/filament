import { Schema, TranslationProvider } from '@filament-hq/ui/react'
import type {
    BulkActionResult,
    Expression,
    FormValue,
    RuleBuilderProps,
    SchemaComponent,
    TableProps,
    TableSummary,
} from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'
import type { ReactElement } from 'react'

import {
    actionGroup,
    affixDefaults,
    button,
    checkbox,
    component,
    confirmedButton,
    emptyState,
    options,
    SchemaStory,
    section,
    select,
    slot,
    text,
    textEntry,
    textInput,
} from './support/schema'
import { methodsUrl, type Server } from './support/server'

interface Project {
    key: string
    name: string
    owner: string
    status: 'active' | 'paused' | 'archived'
    tasks: number
    updated: string
}

const statusColors = { active: 'success', paused: 'warning', archived: 'gray' }
const names = [
    'Website redesign',
    'Billing migration',
    'Mobile app',
    'Onboarding flow',
    'Data warehouse',
    'Support portal',
    'Brand refresh',
    'API v3',
    'Search relevance',
    'Partner dashboard',
    'Invoice exports',
    'SSO rollout',
    'Pricing page',
    'Status page',
    'Audit logs',
    'Team permissions',
    'Email templates',
    'Dark mode',
    'Usage alerts',
    'Changelog',
    'Accessibility audit',
    'Localization',
    'Webhooks',
    'Analytics events',
]
const owners = [
    'Ada Lovelace',
    'Grace Hopper',
    'Linus Torvalds',
    'Margaret Hamilton',
]
const statuses = ['active', 'paused', 'archived'] as const

const projects: Project[] = names.map((name, index) => ({
    key: String(1000 + index),
    name,
    owner: owners[index % owners.length],
    status: statuses[(index * 7) % 3],
    tasks: (index * 37) % 90,
    updated: new Date(Date.UTC(2026, 11, 18 - index * 2))
        .toISOString()
        .slice(0, 10),
}))

const columns: TableProps['columns'] = [
    { name: 'name', label: 'Name', sortable: true },
    { name: 'owner', label: 'Owner', sortable: true },
    { name: 'status', label: 'Status', sortable: false },
    { name: 'tasks', label: 'Open tasks', sortable: true },
    { name: 'updated', label: 'Updated', sortable: true },
]

const cells = (project: Project): SchemaComponent[] => [
    text(project.name, { weight: 'medium', color: 'gray' }),
    component('text-column', { state: project.owner }),
    text(project.status[0].toUpperCase() + project.status.slice(1), {
        badge: true,
        color: statusColors[project.status],
    }),
    component('text-column', { state: project.tasks }),
    component('text-column', { state: project.updated }),
]

const filters = [
    select('status', 'Status', {
        options: options({
            active: 'Active',
            paused: 'Paused',
            archived: 'Archived',
        }),
        placeholder: 'All',
    }),
    textInput('name', 'Name', {
        placeholder: 'Search projects',
        prefixIcon: 'heroicon-magnifying-glass',
        inlinePrefix: true,
    }),
]

interface Selection {
    filters: Record<string, FormValue>
    resetFilters?: string[]
    search?: string
    columnSearches?: Record<string, string>
    grouping?: 'status' | 'owner' | ''
    groupingDirection?: 'asc' | 'desc'
    sort: string | null
    direction: 'asc' | 'desc'
    page: number
    perPage: number
}

/** The projects that the applied filters match, in their original order. */
function filtered(filters: Record<string, FormValue>, source = projects) {
    const { status, name } = filters
    return source.filter(
        (project) =>
            (!status || project.status === status) &&
            (typeof name !== 'string' ||
                project.name.toLowerCase().includes(name.toLowerCase())),
    )
}

/** One page of projects, filtered, sorted and paginated as a backend would. */
function page(selection: Selection, source = projects) {
    const matching = filtered(selection.filters ?? {}, source)
    const sort = selection.sort as keyof Project | 'statusThenName' | null
    if (sort) {
        const value = (project: Project) =>
            sort === 'statusThenName'
                ? `${project.status} ${project.name}`
                : project[sort]
        matching.sort((first, second) => {
            const left = value(first)
            const right = value(second)
            const order = left < right ? -1 : left > right ? 1 : 0
            return selection.direction === 'desc' ? -order : order
        })
    }
    const { grouping, groupingDirection } = selection
    if (grouping) {
        matching.sort((first, second) => {
            const order = first[grouping].localeCompare(second[grouping])
            return groupingDirection === 'desc' ? -order : order
        })
    }
    const start = (selection.page - 1) * selection.perPage

    return {
        columns,
        records: matching
            .slice(start, start + selection.perPage)
            .map((project) => ({
                key: project.key,
                cells: cells(project),
                ...(grouping && {
                    group: {
                        id: grouping,
                        key: project[grouping],
                        title:
                            grouping === 'owner'
                                ? project.owner
                                : project.status[0].toUpperCase() +
                                  project.status.slice(1),
                        description:
                            grouping === 'status'
                                ? {
                                      active: 'Work is underway.',
                                      archived:
                                          'Completed projects kept for reference.',
                                      paused: 'Work is on hold until the next review.',
                                  }[project.status]
                                : undefined,
                    },
                }),
                recordAction: `actions.duplicate-${project.key}`,
                recordActions: [
                    confirmedButton(
                        'Duplicate',
                        `duplicate-${project.key}`,
                        { heading: `Duplicate ${project.name}?` },
                        {
                            trigger: 'link',
                            size: 'sm',
                            icon: 'heroicon-document-duplicate',
                        },
                    ),
                    actionGroup('Project actions', [
                        confirmedButton(
                            'Archive',
                            `archive-${project.key}`,
                            { heading: `Archive ${project.name}?` },
                            {
                                icon: 'heroicon-archive-box',
                                color: 'danger',
                                disabled: project.status === 'archived',
                            },
                        ),
                    ]),
                ],
            })),
        filters,
        sort: selection.sort,
        direction: selection.direction,
        page: selection.page,
        perPage: selection.perPage,
        paginationPageOptions: [5, 10, 25],
        total: matching.length,
        hasRecordUrl: false,
    } satisfies TableProps
}

const server: Server = ({ method, arguments: selection }) =>
    method === 'getRecords'
        ? { result: page(selection as unknown as Selection) }
        : { result: null }

const firstPage: Selection = {
    filters: {},
    sort: null,
    direction: 'asc',
    page: 1,
    perPage: 10,
}

const noResults = slot('emptyState', [
    emptyState('No matching projects', {
        description: 'Try changing the filters.',
        icon: 'heroicon-magnifying-glass',
        iconColor: 'gray',
        contained: false,
    }),
])

const table = (props: TableProps, schema: SchemaComponent[] = [noResults]) =>
    component('table', props, { key: 'projects', schema })

const meta = {
    title: 'Tables/Table',
    parameters: { server },
    render: () => <SchemaStory wide schema={[table(page(firstPage))]} />,
} satisfies Meta

export default meta
type Story = StoryObj<typeof meta>

/** Sorting, filters and pagination request pages from the story's in-memory server. */
export const Default: Story = {}

const relatedRows = (selection: Selection) => ({
    ...viewRows(selection),
    heading: 'Projects',
})

const relatedProjects = component(
    'group',
    {},
    {
        key: 'relationManagerTabs.projects.relation-projects',
        schema: [table(relatedRows({ ...firstPage, perPage: 5 }))],
    },
)

export const RelationManager: Story = {
    parameters: {
        server: ((request) => {
            if (request.method === 'filament:load')
                return { result: relatedProjects }
            if (request.method === 'getRecords') {
                return {
                    result: relatedRows(
                        request.arguments as unknown as Selection,
                    ),
                }
            }
            return viewServer(request)
        }) satisfies Server,
    },
    render: () => (
        <SchemaStory
            wide
            schema={[
                component(
                    'tabs',
                    {
                        label: null,
                        contained: false,
                        tabQueryStringKey: 'relation',
                        tabQueryStringHistory: true,
                    },
                    {
                        key: 'relationManagerTabs',
                        schema: [
                            component(
                                'tab',
                                { label: 'View' },
                                {
                                    key: 'relationManagerTabs._content',
                                    schema: [
                                        section({ heading: 'Workspace' }, [
                                            text('North'),
                                        ]),
                                    ],
                                },
                            ),
                            component(
                                'tab',
                                { label: 'Projects' },
                                {
                                    key: 'relationManagerTabs.projects',
                                    schema: [
                                        component(
                                            'group',
                                            {},
                                            {
                                                key: relatedProjects.key,
                                                lazyLoaded: {
                                                    target: 'schema',
                                                    fields: [],
                                                },
                                            },
                                        ),
                                    ],
                                },
                            ),
                        ],
                    },
                ),
            ]}
        />
    ),
}

function projectHeader(
    position: 'adaptive' | 'bottom',
    areas: SchemaComponent[] = [],
): Story {
    const content = (selection: Selection): TableProps => ({
        ...page(selection),
        heading: 'Project schedule',
        headingLevel: 'h2',
        description: 'Review project owners, progress and open tasks.',
        headerActionsPosition: position,
        groups: [{ id: 'owner', label: 'Owner' }],
        grouping: selection.grouping ?? '',
        groupingDirection: selection.groupingDirection,
        sorts: [{ name: 'statusThenName', label: 'Status then name' }],
    })

    return {
        parameters: {
            server: ((request) =>
                request.method === 'getRecords'
                    ? {
                          result: content(
                              request.arguments as unknown as Selection,
                          ),
                      }
                    : server(request)) satisfies Server,
        },
        render: () => (
            <SchemaStory
                wide
                schema={[
                    table(content({ ...firstPage, perPage: 5 }), [
                        noResults,
                        slot('headerActions', [
                            confirmedButton(
                                'Send schedule',
                                'send',
                                {
                                    heading: 'Send project schedule?',
                                    description:
                                        'Email the current schedule to project owners.',
                                    submitActionLabel: 'Send schedule',
                                },
                                { icon: 'heroicon-paper-airplane' },
                            ),
                        ]),
                        slot('toolbarActions', [
                            button(
                                'Refresh totals',
                                {
                                    color: 'gray',
                                    icon: 'heroicon-arrow-path',
                                    action: { method: 'action', writing: true },
                                },
                                { key: 'projects.toolbarActions.refresh' },
                            ),
                        ]),
                        ...areas,
                    ]),
                ]}
            />
        ),
    }
}

export const Header: Story = projectHeader('adaptive')
export const HeaderActionsBelow: Story = projectHeader('bottom')

function toolbar(...schema: SchemaComponent[]) {
    return component(
        'table-toolbar',
        { from: 'default', alignment: 'between', verticalAlignment: 'center' },
        { schema },
    )
}

export const CustomHeader: Story = projectHeader('adaptive', [
    slot('header', [
        toolbar(
            component('table-heading', {}),
            component('table-header-actions', {}),
        ),
        toolbar(
            component('table-search', {}),
            component('table-grouping', {}),
            component('table-sorting', {}),
            component('table-filters', { layout: 'dropdown' }, { grow: false }),
            component('table-column-manager', {}),
        ),
        component('table-selection-indicator', {}),
        component('table-filter-indicators', {}),
    ]),
    slot('footer', [
        toolbar(
            component('table-toolbar-actions', {}),
            component('table-pagination', {}),
        ),
    ]),
])

let priorities = projects.slice(0, 7)

function priorityPage(
    selection: Selection & { reordering?: true },
): TableProps {
    const { reordering } = selection
    const label = reordering ? 'Finish reordering' : 'Reorder projects'
    const result = page(
        reordering
            ? { ...selection, sort: null, page: 1, perPage: priorities.length }
            : selection,
        priorities,
    )
    return {
        ...result,
        sort: selection.sort,
        perPage: selection.perPage,
        reorderRecordsTriggerAction: button(
            label,
            {
                trigger: 'iconButton',
                icon: reordering
                    ? 'tables::actions.disable-reordering'
                    : 'tables::actions.enable-reordering',
            },
            { key: 'reorderRecords' },
        ),
        ...(reordering && {
            reordering,
            reorderToken: 'project-priorities',
            records: result.records.map(({ key, cells }) => ({ key, cells })),
            paginationPageOptions: [],
        }),
    }
}

/** Drag a handle, or press Space, move with the arrow keys and press Space again. */
export const Reordering: Story = {
    parameters: {
        server: (({ method, arguments: input }) => {
            if (method === 'getRecords')
                return { result: priorityPage(input as unknown as Selection) }
            if (method === 'reorderTable') {
                const order = priorityPage(
                    input as unknown as Selection,
                ).records.map(({ key }) => key)
                const movedKey = input.movedKey as string
                order.splice(order.indexOf(movedKey), 1)
                order.splice(input.toIndex as number, 0, movedKey)
                const visible = new Map(
                    priorities.map((project) => [project.key, project]),
                )
                let index = 0
                priorities = priorities.map((project) =>
                    order.includes(project.key)
                        ? visible.get(order[index++])!
                        : project,
                )
            }
            return { result: null }
        }) satisfies Server,
    },
    render: () => (
        <SchemaStory wide schema={[table(priorityPage(firstPage))]} />
    ),
}

const reports = [
    {
        key: '1042',
        name: 'Client visit',
        owner: 'Ada Lovelace',
        amount: '$148.20',
    },
    {
        key: '1043',
        name: 'Office supplies',
        owner: 'Grace Hopper',
        amount: '$72.00',
    },
    {
        key: '1044',
        name: 'Train tickets',
        owner: 'Alan Turing',
        amount: '$86.50',
    },
]

function reportRow(report: (typeof reports)[number], approved: boolean) {
    return {
        key: report.key,
        cells: [
            component('text-column', { state: report.name }),
            component('text-column', { state: report.owner }),
            component('text-column', { state: report.amount }),
            component('checkbox-column', {
                state: approved,
                disabled: report.key === '1043',
            }),
        ],
    }
}

/** The second report is locked. The last needs a receipt before approval. */
export const CheckboxColumn: Story = {
    parameters: {
        server: (({ arguments: { key, input } }) => {
            const report = reports.find((item) => item.key === key)
            if (!report || key === '1044') {
                return {
                    result: null,
                    errors: { approved: 'Attach a receipt before approval.' },
                }
            }
            return {
                result: {
                    columns: ['name', 'owner', 'amount', 'approved'],
                    record: reportRow(report, input === true),
                },
            }
        }) satisfies Server,
    },
    render: () => (
        <SchemaStory
            wide
            schema={[
                table({
                    columns: [
                        {
                            name: 'name',
                            label: 'Expense report',
                            sortable: false,
                        },
                        {
                            name: 'owner',
                            label: 'Submitted by',
                            sortable: false,
                        },
                        { name: 'amount', label: 'Amount', sortable: false },
                        {
                            name: 'approved',
                            label: 'Approved',
                            sortable: false,
                        },
                    ],
                    records: reports.map((report) =>
                        reportRow(report, report.key === '1043'),
                    ),
                    filters: [],
                    sort: null,
                    direction: 'asc',
                    page: 1,
                    perPage: 10,
                    paginationPageOptions: [],
                    total: reports.length,
                    hasRecordUrl: false,
                }),
            ]}
        />
    ),
}

const tickets = [
    { key: '301', subject: 'Refund not received', status: 'open', agent: '1' },
    { key: '302', subject: 'Cannot sign in', status: 'pending', agent: null },
    { key: '303', subject: 'Invoice address', status: 'closed', agent: '3' },
]

const agents = [
    { value: '1', label: 'Ada Lovelace' },
    { value: '2', label: 'Grace Hopper' },
    { value: '3', label: 'Alan Turing' },
    { value: '4', label: 'Katherine Johnson' },
]

const ticketSelect = {
    placeholder: 'Select an option',
    native: true,
    loadingPlaceholder: null,
    optionLabels: {},
    searchDebounce: 300,
    optionsLimit: 50,
    searchLabels: true,
    searchValues: false,
    wrapOptionLabels: true,
    selectablePlaceholder: true,
    noOptionsMessage: null,
    noSearchResultsMessage: null,
    searchPrompt: null,
    searchingMessage: null,
}

function ticketRow(ticket: (typeof tickets)[number]) {
    return {
        key: ticket.key,
        cells: [
            component('text-column', { state: ticket.subject }),
            component('select-column', {
                ...ticketSelect,
                state: ticket.status,
                disabled: false,
                searchable: false,
                searchesServer: false,
                selectablePlaceholder: false,
                options: [
                    { value: 'open', label: 'Open' },
                    { value: 'pending', label: 'Pending' },
                    { value: 'closed', label: 'Closed', disabled: true },
                ],
            }),
            component('select-column', {
                ...ticketSelect,
                state: ticket.agent,
                disabled: ticket.key === '303',
                searchable: true,
                searchesServer: true,
                searchesPages: true,
                options: [],
                optionLabels: Object.fromEntries(
                    agents
                        .filter((agent) => agent.value === ticket.agent)
                        .map((agent) => [agent.value, agent.label]),
                ),
            }),
        ],
    }
}

/** The agent select searches the server. The last ticket is closed, so its agent can't change. */
export const SelectColumn: Story = {
    parameters: {
        server: (({ method, arguments: methodArguments }) => {
            const { key, column, input } = methodArguments as {
                key: string
                column: string
                input?: string | null
                arguments?: { search: string | null; page: number }
            }
            const ticket = tickets.find((item) => item.key === key)
            if (method === 'searchTableColumnOptions') {
                const search = (
                    methodArguments.arguments as { search: string | null }
                ).search
                return {
                    result: {
                        options: agents.filter(
                            (agent) =>
                                !search ||
                                agent.label
                                    .toLowerCase()
                                    .includes(search.toLowerCase()),
                        ),
                        hasMore: false,
                    },
                }
            }
            if (!ticket) return { result: { record: null } }
            Object.assign(ticket, { [column]: input ?? null })
            return {
                result: {
                    columns: ['subject', 'status', 'agent'],
                    record: ticketRow(ticket),
                },
            }
        }) satisfies Server,
    },
    render: () => (
        <SchemaStory
            wide
            schema={[
                table({
                    columns: [
                        { name: 'subject', label: 'Subject', sortable: false },
                        { name: 'status', label: 'Status', sortable: false },
                        { name: 'agent', label: 'Agent', sortable: false },
                    ],
                    records: tickets.map(ticketRow),
                    filters: [],
                    sort: null,
                    direction: 'asc',
                    page: 1,
                    perPage: 10,
                    paginationPageOptions: [],
                    total: tickets.length,
                    hasRecordUrl: false,
                }),
            ]}
        />
    ),
}

const orderStatuses = [
    {
        value: 'pending',
        label: 'Awaiting pickup',
        description: 'Ready for the carrier to collect.',
    },
    {
        value: 'sent',
        label: 'Shipped',
        description: 'On its way to the customer.',
        color: 'success',
        icon: 'heroicon-truck',
    },
]

interface OrderSelection extends Selection {
    columnManager?: {
        columns: { name: string; visible: boolean | null }[]
        reordered: boolean
    } | null
    columnState?: OrderSelection['columnManager']
}

function orders(selection?: OrderSelection): TableProps {
    const status = selection?.filters?.status
    const choices =
        selection?.columnManager === undefined
            ? selection?.columnState
            : selection.columnManager
    const labels = ['Order', 'Status', 'History']
    const columns = (
        choices?.columns ??
        labels.map((label) => ({
            name: label.toLowerCase(),
            visible: label !== 'History',
        }))
    ).map(({ name, visible }) => ({
        name,
        visible: visible ?? name !== 'history',
        label: labels.find((label) => label.toLowerCase() === name)!,
        toggleable: name !== 'order',
    }))
    const shown = columns.filter((column) => column.visible)
    const records = orderStatuses
        .map(({ value, label, color, icon }, index) => ({
            key: value,
            cells: [
                component('text-column', { state: `#104${index + 1}` }),
                component('text-column', {
                    state: label,
                    color,
                    icon,
                    badge: true,
                }),
                component('text-column', {
                    state: null,
                    items: orderStatuses
                        .slice(0, index + 1)
                        .map(({ label, color, icon }) => ({
                            state: label,
                            color,
                            icon,
                        })),
                }),
            ],
        }))
        .filter(({ key }) => !status || key === status)

    return {
        ...firstPage,
        columnManager: {
            columns,
            reordered: choices?.reordered ?? false,
            reorderable: true,
            deferred: true,
            persists: false,
        },
        columns: shown.map(({ name, label }) => ({
            name,
            label,
            sortable: false,
        })),
        records: records.map(({ key, cells }) => ({
            key,
            cells: shown.map(({ label }) => cells[labels.indexOf(label)]),
        })),
        filters: [
            select('status', 'Status', {
                options: orderStatuses,
                placeholder: 'All',
            }),
        ],
        paginationPageOptions: [],
        hasRecordUrl: false,
        total: records.length,
    }
}

export const OrderStatuses: Story = {
    parameters: {
        server: (({ arguments: selection }) => ({
            result: orders(selection as unknown as OrderSelection),
        })) satisfies Server,
    },
    render: () => {
        const { label, color, icon } = orderStatuses[1]

        return (
            <SchemaStory
                wide
                schema={[
                    section({ heading: 'Orders' }, [
                        component('table', orders(), { key: 'orders' }),
                    ]),
                    section({ heading: 'Order #1042' }, [
                        textEntry('Status', label, {
                            color,
                            icon,
                            badge: true,
                        }),
                    ]),
                ]}
            />
        )
    },
}

const invoiceColumns: TableProps['columns'] = [
    { name: 'number', label: 'Invoice', sortable: true },
    { name: 'customer', label: 'Customer', sortable: true },
    { name: 'status', label: 'Status', sortable: false },
    { name: 'total', label: 'Total', sortable: true },
    { name: 'due_at', label: 'Due', sortable: true },
    { name: 'items', label: 'Items', sortable: false },
    { name: 'notes', label: 'Notes', sortable: false },
]

const invoiceRows = [
    {
        key: 'INV-1042',
        customer: 'Northwind Traders',
        email: 'billing@northwind.example',
        status: ['Paid', 'success', 'heroicon-check-circle'],
        total: '$4,200.00',
        due: ['3 days ago', 'Dec 28, 2026'],
        items: ['Design retainer', 'Hosting', 'Support plan', 'Domains'],
        notes: 'Paid by bank transfer after the customer confirmed the revised scope for the second phase of the project.',
    },
    {
        key: 'INV-1043',
        customer: 'Contoso',
        email: 'accounts@contoso.example',
        status: ['Overdue', 'danger', 'heroicon-exclamation-triangle'],
        total: '$980.50',
        due: ['in 3 days', 'Jan 3, 2027'],
        items: ['Audit'],
        notes: null,
    },
] as const

function invoices(labels?: { more: string }): TableProps {
    const records = invoiceRows.map((invoice) => ({
        key: invoice.key,
        cells: [
            component('text-column', {
                state: invoice.key,
                fontFamily: 'mono',
                weight: 'medium',
                copyable: true,
                copyMessage: labels
                    ? 'تم نسخ رقم الفاتورة'
                    : 'Invoice number copied',
            }),
            component('text-column', {
                state: invoice.customer,
                descriptionBelow: invoice.email,
            }),
            component('text-column', {
                state: invoice.status[0],
                color: invoice.status[1],
                icon: invoice.status[2],
                badge: true,
            }),
            component('text-column', {
                state: invoice.total,
                weight: 'semibold',
            }),
            component('text-column', {
                state: invoice.due[0],
                tooltip: invoice.due[1],
            }),
            component('text-column', {
                state: null,
                items: invoice.items.map((item) => ({ state: item })),
                bulleted: true,
                limitList: 2,
            }),
            component('text-column', {
                state: invoice.notes,
                placeholder: labels ? 'لا توجد ملاحظات' : 'No notes',
                wrap: true,
                lineClamp: 2,
            }),
        ],
    }))

    return {
        ...firstPage,
        columns: invoiceColumns,
        records,
        filters: [],
        paginationPageOptions: [],
        hasRecordUrl: true,
        total: records.length,
    }
}

export const TextFormatting: Story = {
    render: () => <SchemaStory wide schema={[table(invoices())]} />,
}

export const TextFormattingArabic: Story = {
    globals: { direction: 'rtl' },
    render: () => (
        <TranslationProvider
            locale="ar"
            translations={{
                'filament-tables::table.columns.text.actions.expand_list':
                    '{1} عرض عنصر إضافي واحد|{2} عرض عنصرين إضافيين|[3,10] عرض :count عناصر إضافية|[11,*] عرض :count عنصراً إضافياً',
                'filament-tables::table.columns.text.actions.collapse_list':
                    '{1} عرض أقل بعنصر واحد|{2} عرض أقل بعنصرين|[3,10] عرض أقل بـ :count عناصر|[11,*] عرض أقل بـ :count عنصراً',
                'filament::components/copyable.label': 'نسخ :label',
            }}
        >
            <SchemaStory wide schema={[table(invoices({ more: 'ar' }))]} />
        </TranslationProvider>
    ),
}

const amounts = [
    { key: 'INV-1001', status: 'Paid', subtotal: 1200, tax: 240, risk: 4 },
    { key: 'INV-1002', status: 'Overdue', subtotal: 80.5, tax: 16.1, risk: 71 },
    { key: 'INV-1003', status: 'Draft', subtotal: 15000, tax: 3000, risk: 22 },
]

/** Alignment, widths, a wrapped heading with a tooltip, and a column group the column manager moves as one. */
function amountsTable(arabic = false): TableProps {
    const money = (value: number) =>
        component('text-column', {
            state: value.toFixed(2),
            numberLocale: arabic ? 'ar' : 'en',
            currency: 'EUR',
        })
    const columns: TableProps['columns'] = [
        { name: 'number', label: arabic ? 'الرقم' : 'Number', sortable: true },
        {
            name: 'status',
            label: arabic ? 'الحالة' : 'Status',
            sortable: false,
            width: '1%',
        },
        {
            name: 'subtotal',
            label: arabic ? 'المجموع الفرعي' : 'Subtotal',
            sortable: true,
            alignment: 'end',
            group: 0,
        },
        {
            name: 'tax',
            label: arabic ? 'الضريبة' : 'Tax',
            sortable: false,
            alignment: 'end',
            group: 0,
        },
        {
            name: 'total',
            label: arabic ? 'الإجمالي' : 'Total',
            sortable: false,
            alignment: 'end',
            group: 0,
        },
        {
            name: 'risk',
            label: arabic ? 'درجة المخاطر' : 'Risk score',
            sortable: false,
            alignment: 'center',
            verticalAlignment: 'start',
            wrapHeader: true,
            headerTooltip: arabic
                ? 'من 0 (آمن) إلى 100 (تعثر محتمل)'
                : 'From 0 (safe) to 100 (likely to default)',
        },
        {
            name: 'notes',
            label: arabic ? 'ملاحظات' : 'Notes',
            sortable: false,
            grow: true,
        },
    ]

    return {
        ...firstPage,
        columns,
        columnGroups: [
            { label: arabic ? 'المبالغ' : 'Amounts', alignment: 'center' },
        ],
        columnManager: {
            columns: columns.map(({ name, label, group }) => ({
                name,
                label,
                toggleable: name === 'tax' || name === 'notes',
                visible: true,
                ...(group === undefined ? {} : { group }),
            })),
            reorderable: true,
            reordered: false,
            deferred: true,
            persists: true,
        },
        records: amounts.map((invoice) => ({
            key: invoice.key,
            cells: [
                component('text-column', { state: invoice.key }),
                component('text-column', {
                    state: invoice.status,
                    badge: true,
                }),
                money(invoice.subtotal),
                money(invoice.tax),
                money(invoice.subtotal + invoice.tax),
                component('text-column', { state: invoice.risk }),
                component('text-column', {
                    state:
                        invoice.risk > 50
                            ? arabic
                                ? 'أُرسل تذكير ثانٍ، وطلب العميل الدفع على قسطين'
                                : 'Second reminder sent; the customer asked to pay in two instalments'
                            : null,
                    wrap: true,
                }),
            ],
        })),
        filters: [],
        paginationPageOptions: [],
        hasRecordUrl: false,
        total: amounts.length,
    }
}

export const ColumnGroups: Story = {
    parameters: { server: (() => ({ result: amountsTable() })) as Server },
    render: () => <SchemaStory wide schema={[table(amountsTable())]} />,
}

export const ColumnGroupsArabic: Story = {
    globals: { direction: 'rtl' },
    parameters: { server: (() => ({ result: amountsTable(true) })) as Server },
    render: () => (
        <TranslationProvider
            locale="ar"
            translations={{
                'filament-tables::table.actions.column_manager.label':
                    'الأعمدة',
                'filament-tables::table.column_manager.heading': 'الأعمدة',
                'filament-tables::table.column_manager.actions.apply.label':
                    'تطبيق الأعمدة',
                'filament-tables::table.column_manager.actions.reset.label':
                    'إعادة تعيين',
                'filament-tables::table.column_manager.actions.move_down.label':
                    'تحريك :column لأسفل',
                'filament-tables::table.column_manager.actions.move_up.label':
                    'تحريك :column لأعلى',
                'filament-tables::table.column_manager.position':
                    'الموضع :position من :count.',
                'filament-tables::table.column_manager.position_in_group':
                    'الموضع :position من :count في :group.',
                'filament-tables::table.column_manager.reordered_deferred':
                    'تم نقل :column إلى الموضع :position من :count. طبّق الأعمدة لحفظ تغييراتك.',
                'filament-tables::table.column_manager.reordered_in_group_deferred':
                    'تم نقل :column إلى الموضع :position من :count في :group. طبّق الأعمدة لحفظ تغييراتك.',
            }}
        >
            <SchemaStory wide schema={[table(amountsTable(true))]} />
        </TranslationProvider>
    ),
}

const taskRows = [
    {
        key: 'TSK-7',
        title: 'Renew the SSL certificate',
        done: true,
        priority: ['High', 'heroicon-fire', 'danger'],
        checks: [true, true, false],
        archived: false,
    },
    {
        key: 'TSK-8',
        title: 'Archive last year’s invoices',
        done: false,
        priority: ['Low', 'heroicon-arrow-down', undefined],
        checks: [],
        archived: null,
    },
] as const

function tasks(placeholder: string): TableProps {
    const records = taskRows.map((task) => ({
        key: task.key,
        // The priority cell opens its own page, so its icon names the link.
        cellTargets: { priority: { url: true as const } },
        cells: [
            component('text-column', { state: task.title }),
            component('icon-column', {
                items: [{ state: task.done, boolean: true }],
            }),
            component('icon-column', {
                items: [
                    {
                        state: task.priority[0],
                        icon: task.priority[1],
                        color: task.priority[2],
                    },
                ],
            }),
            component('icon-column', {
                items: task.checks.map((check, index) => ({
                    state: check,
                    boolean: true,
                    tooltip: `Check ${index + 1}`,
                })),
                wrap: true,
            }),
            component('icon-column', {
                items:
                    task.archived === null
                        ? []
                        : [{ state: task.archived, boolean: true, size: 'md' }],
                ...(task.archived === null ? { placeholder } : {}),
            }),
        ],
    }))

    return {
        ...firstPage,
        columns: [
            { name: 'title', label: 'Task', sortable: true },
            { name: 'done', label: 'Done', sortable: true },
            { name: 'priority', label: 'Priority', sortable: true },
            { name: 'checks', label: 'Checks', sortable: false },
            {
                name: 'archived',
                label: 'Archived',
                sortable: false,
                alignment: 'end',
            },
        ],
        records,
        filters: [],
        paginationPageOptions: [],
        hasRecordUrl: true,
        total: records.length,
    }
}

export const IconColumns: Story = {
    render: () => <SchemaStory wide schema={[table(tasks('Never'))]} />,
}

export const IconColumnsArabic: Story = {
    globals: { direction: 'rtl' },
    render: () => (
        <TranslationProvider
            locale="ar"
            translations={{
                'filament-tables::table.columns.icon.boolean.true': 'نعم',
                'filament-tables::table.columns.icon.boolean.false': 'لا',
            }}
        >
            <SchemaStory wide schema={[table(tasks('أبداً'))]} />
        </TranslationProvider>
    ),
}

function avatarImage(name: string, hue: number) {
    const initials = name
        .split(' ')
        .map((part) => part[0])
        .join('')
    const svg = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 80 80"><rect width="80" height="80" fill="oklch(0.62 0.13 ${hue})"/><text x="40" y="50" font-family="sans-serif" font-size="28" font-weight="600" fill="white" text-anchor="middle">${initials}</text></svg>`

    return `data:image/svg+xml,${encodeURIComponent(svg)}`
}

const memberRows = [
    { key: 'ada', name: 'Ada Brooks', hue: 25, team: 5 },
    { key: 'lin', name: 'Lin Chen', hue: 160, team: 2 },
    { key: 'sam', name: 'Sam Rivera', hue: 260, team: 0 },
] as const

const contributors = [
    ['Ada Brooks', 25],
    ['Lin Chen', 160],
    ['Sam Rivera', 260],
    ['Noor Haddad', 320],
    ['Eli Stone', 90],
] as const

function members(placeholder: string, remaining: string): TableProps {
    const records = memberRows.map((member, index) => ({
        key: member.key,
        cells: [
            component('image-column', {
                items: [
                    {
                        src: avatarImage(member.name, member.hue),
                        alt: member.name,
                    },
                ],
                circular: true,
            }),
            component('text-column', { state: member.name }),
            component('image-column', {
                items: contributors
                    .slice(0, Math.min(member.team, 3))
                    .map(([name, hue]) => ({
                        src: avatarImage(name, hue),
                        alt: name,
                        tooltip: name,
                    })),
                circular: true,
                stacked: true,
                ...(member.team > 3
                    ? {
                          limitedRemainingCount: member.team - 3,
                          limitedRemainingTextTooltip: remaining,
                      }
                    : {}),
                ...(member.team === 0 ? { placeholder } : {}),
            }),
            component('image-column', {
                items: [
                    {
                        src: avatarImage(`P ${index + 1}`, member.hue + 40),
                        alt: '',
                    },
                ],
                square: true,
                imageHeight: 48,
            }),
        ],
    }))

    return {
        ...firstPage,
        columns: [
            { name: 'avatar', label: 'Avatar', sortable: false },
            { name: 'name', label: 'Name', sortable: true },
            { name: 'contributors', label: 'Contributors', sortable: false },
            {
                name: 'thumbnail',
                label: 'Thumbnail',
                sortable: false,
                alignment: 'end',
            },
        ],
        records,
        filters: [],
        paginationPageOptions: [],
        hasRecordUrl: true,
        total: records.length,
    }
}

export const ImageColumns: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[table(members('No contributors', 'More contributors'))]}
        />
    ),
}

export const ImageColumnsArabic: Story = {
    globals: { direction: 'rtl' },
    render: () => (
        <TranslationProvider
            locale="ar"
            translations={{
                'filament-tables::table.columns.image.remaining_images':
                    '{1} صورة أخرى|{2} صورتان أخريان|[3,10] :count صور أخرى|[11,*] :count صورة أخرى',
            }}
        >
            <SchemaStory
                wide
                schema={[table(members('لا يوجد مساهمون', 'مساهمون آخرون'))]}
            />
        </TranslationProvider>
    ),
}

export const ActionsBeforeColumns: Story = {
    parameters: {
        server: ((request) => ({
            result:
                request.method === 'getRecords'
                    ? beforeColumns(request.arguments as unknown as Selection)
                    : null,
        })) satisfies Server,
    },
    render: () => (
        <SchemaStory
            wide
            schema={[table(beforeColumns({ ...firstPage, perPage: 5 }))]}
        />
    ),
}

function beforeColumns(selection: Selection): TableProps {
    return {
        ...page(selection),
        recordActionsPosition: 'before_columns',
        recordActionsColumnLabel: 'Actions',
    }
}

export const Arabic: Story = {
    globals: { direction: 'rtl' },
    render: () => (
        <TranslationProvider
            locale="ar"
            translations={{
                'filament-tables::table.actions.filter.label': 'عوامل التصفية',
                'filament-tables::table.filters.heading': 'عوامل التصفية',
                'filament-tables::table.filters.actions.apply.label':
                    'تطبيق عوامل التصفية',
                'filament-tables::table.filters.actions.reset.label':
                    'إعادة تعيين',
                'filament::components/pagination.fields.records_per_page.label':
                    'لكل صفحة',
                'filament::components/pagination.overview':
                    'عرض :first إلى :last من :total نتيجة',
                'filament::components/pagination.actions.next.label': 'التالي',
                'filament::components/pagination.actions.previous.label':
                    'السابق',
                'filament::components/pagination.actions.go_to_page.label':
                    'الانتقال إلى الصفحة :page',
            }}
        >
            <SchemaStory
                wide
                schema={[table(page({ ...firstPage, perPage: 5 }))]}
            />
        </TranslationProvider>
    ),
}

/**
 * A multiple select filter whose options come from the table, as a relationship
 * filter's do. The chosen owners keep their labels before the options load.
 */
function ownerFilter(emptyLabel: string) {
    const ownerOptions = [
        { value: '__empty', label: emptyLabel },
        ...owners.map((owner) => ({
            value: owner.split(' ')[0].toLowerCase(),
            label: owner,
        })),
    ]
    const ownerPage = (selection: Selection) => {
        const chosen = [selection.filters?.owner ?? []]
            .flat()
            .filter((value) => typeof value === 'string')
        const matching = projects.filter(
            (project) =>
                !chosen.length ||
                ownerOptions.some(
                    (option) =>
                        chosen.includes(option.value) &&
                        option.label === project.owner,
                ),
        )

        return {
            ...page({ ...selection, filters: {} }, matching),
            filters: [
                select('owner', 'Owner', {
                    multiple: true,
                    searchable: true,
                    searchesServer: true,
                    searchesPages: true,
                    placeholder: 'All',
                    optionLabels: Object.fromEntries(
                        ownerOptions
                            .filter((option) => chosen.includes(option.value))
                            .map((option) => [option.value, option.label]),
                    ),
                }),
            ],
            appliedFilters: (chosen.length ? { owner: chosen } : {}) as Record<
                string,
                FormValue
            >,
        } satisfies TableProps
    }
    const server: Server = ({ method, arguments: input }) => {
        if (method === 'searchTableFilterOptions') {
            const search = (input.arguments as { search?: string | null })
                ?.search
            return {
                result: {
                    options: ownerOptions.filter(
                        (option) =>
                            !search ||
                            option.label
                                .toLowerCase()
                                .includes(search.toLowerCase()),
                    ),
                    hasMore: false,
                },
            }
        }

        return method === 'getRecords'
            ? { result: ownerPage(input as unknown as Selection) }
            : { result: null }
    }
    const initial = ownerPage({
        ...firstPage,
        perPage: 5,
        filters: { owner: ['ada', 'margaret'] },
    })

    return { server, initial }
}

const englishOwners = ownerFilter('No owner')

/** Choosing several related records filters by any of them, and the indicator names each choice. */
export const RelationshipFilter: Story = {
    parameters: { server: englishOwners.server },
    render: () => <SchemaStory wide schema={[table(englishOwners.initial)]} />,
}

const arabicOwners = ownerFilter('بدون مالك')

export const RelationshipFilterArabic: Story = {
    globals: { direction: 'rtl' },
    parameters: { server: arabicOwners.server },
    render: () => (
        <TranslationProvider
            locale="ar"
            translations={{
                'filament-tables::table.actions.filter.label': 'عوامل التصفية',
                'filament-tables::table.filters.heading': 'عوامل التصفية',
                'filament-tables::table.filters.actions.apply.label':
                    'تطبيق عوامل التصفية',
                'filament-tables::table.filters.actions.reset.label':
                    'إعادة تعيين',
                'filament-tables::table.filters.actions.remove.indicator_label':
                    'إزالة عامل التصفية :indicator',
                'filament::components/pagination.fields.records_per_page.label':
                    'لكل صفحة',
                'filament::components/pagination.overview':
                    'عرض :first إلى :last من :total نتيجة',
            }}
        >
            <SchemaStory wide schema={[table(arabicOwners.initial)]} />
        </TranslationProvider>
    ),
}

function viewAction(project: Project, close: string): SchemaComponent {
    return button(
        'View',
        {
            actionName: 'view',
            openFromUrl: true,
            surface: 'modal',
            trigger: 'link',
            size: 'sm',
            color: 'gray',
        },
        {
            key: `projects.recordActions-${project.key}.view`,
            surfaces: {
                modal: {
                    key: 'modal',
                    applyForm: null,
                    unsavedChangesAlert: false,
                    props: {
                        heading: project.name,
                        description: null,
                        submitActionLabel: close,
                        cancelActionLabel: close,
                    },
                    content: {
                        schema: [
                            textEntry('Owner', project.owner),
                            textEntry('Open tasks', String(project.tasks)),
                            slot('footer', [
                                button(close, {
                                    modalLabel: 'cancel',
                                    close: true,
                                    color: 'gray',
                                }),
                            ]),
                        ],
                    },
                },
            },
        },
    )
}

/**
 * A `?tableAction=view&tableActionRecord=…` link opens the row's dialog, even
 * for a record on another page, and reports a record that is no longer available.
 */
function dialogLinkStory(
    record: string,
    close: string,
    wrap = (story: ReactElement) => story,
): Story {
    const withView = (selection: Selection) => {
        const props = page(selection)
        return {
            ...props,
            recordActionsPosition: 'after_columns' as const,
            records: props.records.map((row) => ({
                ...row,
                recordAction: `projects.recordActions-${row.key}.view`,
                recordActions: [
                    viewAction(
                        projects.find(({ key }) => key === row.key)!,
                        close,
                    ),
                ],
            })),
        }
    }
    const server: Server = ({ method, arguments: selection }) => {
        if (method !== 'getRecord')
            return { result: withView(selection as unknown as Selection) }
        const project = projects.find(({ key }) => key === selection.key)
        return {
            result: {
                record: project
                    ? withView({
                          ...firstPage,
                          perPage: projects.length,
                      }).records.find(({ key }) => key === project.key)
                    : null,
            },
        }
    }

    return {
        parameters: { server },
        beforeEach: () => {
            const previous = location.href
            const url = new URL(previous)
            url.searchParams.set('tableAction', 'view')
            url.searchParams.set('tableActionRecord', record)
            history.replaceState(history.state, '', url)
            return () => history.replaceState(history.state, '', previous)
        },
        render: () =>
            wrap(
                <SchemaStory
                    wide
                    schema={[table(withView({ ...firstPage, perPage: 5 }))]}
                />,
            ),
    }
}

export const RecordDialogLink = dialogLinkStory('1015', 'Close')
export const RecordDialogLinkUnavailableArabic: Story = {
    ...dialogLinkStory('9999', 'إغلاق', (story) => (
        <TranslationProvider
            locale="ar"
            translations={{
                'filament-actions::edit.single.unavailable':
                    'لم يعد هذا السجل متاحًا.',
                'filament::components/pagination.overview':
                    'عرض :first إلى :last من :total نتيجة',
            }}
        >
            {story}
        </TranslationProvider>
    )),
    globals: { direction: 'rtl' },
}

function filterStory(settings: Partial<TableProps>): Story {
    function records(selection: Selection) {
        const filters = selection.filters ?? { status: 'active' }
        return {
            ...page({ ...selection, filters }),
            ...settings,
            appliedFilters: filters,
        }
    }
    const server: Server = ({ arguments: selection }) => ({
        result: records(selection as unknown as Selection),
    })

    return {
        parameters: { server },
        render: () => (
            <SchemaStory
                wide
                schema={[
                    table(
                        records({
                            ...firstPage,
                            filters: { status: 'active' },
                        }),
                    ),
                ]}
            />
        ),
    }
}

export const LiveFilters = filterStory({
    filtersLayout: 'above_content',
    filtersFormColumns: { md: 2 },
    deferredFilters: false,
    hiddenFilterIndicators: true,
})

export const ModalFilters = filterStory({ filtersLayout: 'modal' })
export const SideFilters = filterStory({
    filtersLayout: 'before_content_collapsible',
})
export const FiltersBelow = filterStory({
    filtersLayout: 'below_content',
    filtersFormColumns: { sm: 2 },
})

function uncounted(
    selection: Selection & { cursor?: string },
    cursorMode: boolean,
): TableProps {
    const number = cursorMode ? Number(selection.cursor ?? 1) : selection.page
    const {
        total,
        page: current,
        ...table
    } = page({ ...selection, page: number })
    const hasMore = current * selection.perPage < total

    return cursorMode
        ? {
              ...table,
              cursor: selection.cursor,
              previousCursor: current > 1 ? String(current - 1) : null,
              nextCursor: hasMore ? String(current + 1) : null,
          }
        : { ...table, page: current, hasMore }
}

function paginationStory(cursor: boolean): Story {
    const server: Server = ({ method, arguments: selection }) => ({
        result:
            method === 'getRecords'
                ? uncounted(selection as unknown as Selection, cursor)
                : null,
    })

    return {
        parameters: { server },
        render: () => (
            <SchemaStory
                wide
                schema={[
                    table(uncounted({ ...firstPage, perPage: 5 }, cursor)),
                ]}
            />
        ),
    }
}

export const SimplePagination = paginationStory(false)
export const CursorPagination = paginationStory(true)

const tabs = [
    { key: 'all', label: 'All projects', icon: 'heroicon-folder' },
    ...statuses.map((key) => ({
        key,
        label: key[0].toUpperCase() + key.slice(1),
        hasBadge: true,
    })),
]

function tabPage(selection: Selection, activeTab: string) {
    return {
        ...page(
            selection,
            projects.filter(
                (project) =>
                    activeTab === 'all' || project.status === activeTab,
            ),
        ),
        activeTab,
        tabs,
    }
}

export const ListTabs: Story = {
    parameters: {
        server: (({ method, arguments: selection }) => ({
            result:
                method === 'getTabBadges'
                    ? Object.fromEntries(
                          statuses.map((status) => [
                              status,
                              String(
                                  projects.filter(
                                      (project) => project.status === status,
                                  ).length,
                              ),
                          ]),
                      )
                    : tabPage(
                          selection as unknown as Selection,
                          String(selection.tab),
                      ),
        })) satisfies Server,
    },
    render: () => (
        <SchemaStory wide schema={[table(tabPage(firstPage, 'all'))]} />
    ),
}

/** Stats that read every project the table lists, as `getPageTableQuery()` does. */
function listedStats(filters: Record<string, FormValue>): SchemaComponent[] {
    const listed = filtered(filters)
    const tasks = listed.reduce((total, project) => total + project.tasks, 0)
    return [
        ['Projects', String(listed.length)],
        ['Open tasks', String(tasks)],
        [
            'Average open tasks',
            listed.length ? (tasks / listed.length).toFixed(1) : null,
        ],
    ].map(([label, value]) =>
        component(
            'stat',
            {
                label: label!,
                value,
                prefix: null,
                suffix: null,
                placeholder: 'No data',
                description: null,
                descriptionIcon: null,
                descriptionIconPosition: 'after',
                descriptionColor: null,
                chart: null,
                chartColor: null,
                url: null,
                openUrlInNewTab: false,
            },
            {
                key: `${label!.toLowerCase().replaceAll(' ', '-')}::stat`,
                pageState: ['pageTables.projects'],
            },
        ),
    )
}

const pageTableServer: Server = (request) => {
    if (request.method === 'getRecords') return server(request)
    if (request.method !== 'filament:refresh') return { result: null }
    // The browser sends the table's applied state, never its rows.
    const { pageTables } = request as typeof request & {
        pageTables?: Record<string, { filters?: Record<string, FormValue> }>
    }
    const stats = listedStats(pageTables?.projects?.filters ?? {})
    const requested = request.arguments.components as string[] | undefined
    if (!requested)
        return { result: stats.find(({ key }) => key === request.component) }
    return {
        result: requested.map((key) => ({
            component: key,
            status: 200,
            result: stats.find((stat) => stat.key === key),
        })),
    }
}

const pageTableSchema = () => [
    section({ contained: false }, listedStats({}), {
        gridContainer: true,
        schemaLayout: { columns: { '@md': 3 } },
    }),
    table(page(firstPage)),
]

/** Stats above the table follow its applied filters, but not its page, sort or unapplied filters. */
export const PageTableStats: Story = {
    parameters: { server: pageTableServer },
    render: () => <SchemaStory wide schema={pageTableSchema()} />,
}

export const PageTableStatsRightToLeft: Story = {
    globals: { direction: 'rtl' },
    parameters: { server: pageTableServer },
    render: () => <SchemaStory wide schema={pageTableSchema()} />,
}

function namedSortsPage(selection: Selection, source = projects) {
    return {
        ...page(selection, source),
        sorts: [{ name: 'statusThenName', label: 'Status then name' }],
    }
}

export const NamedSorts: Story = {
    parameters: {
        server: (({ method, arguments: selection }) => ({
            result:
                method === 'getRecords'
                    ? namedSortsPage(selection as unknown as Selection)
                    : null,
        })) satisfies Server,
    },
    render: () => (
        <SchemaStory
            wide
            schema={[table(namedSortsPage({ ...firstPage, perPage: 5 }))]}
        />
    ),
}

function groupingStory(settings: Partial<TableProps> = {}): Story {
    const grouped = ({
        grouping = 'status',
        groupingDirection,
        ...selection
    }: Selection): TableProps => ({
        ...page(
            { ...selection, grouping, groupingDirection },
            projects.slice(0, 9),
        ),
        groups: [
            { id: 'status', label: 'Status' },
            { id: 'owner', label: 'Owner' },
        ],
        grouping,
        groupingDirection: grouping ? (groupingDirection ?? 'asc') : undefined,
        collapsible: true,
        ...settings,
    })
    return {
        parameters: {
            server: (({ method, arguments: selection }) => ({
                result:
                    method === 'getRecords'
                        ? grouped(selection as unknown as Selection)
                        : null,
            })) satisfies Server,
        },
        render: () => <SchemaStory wide schema={[table(grouped(firstPage))]} />,
    }
}

export const Grouping = groupingStory()
export const GroupingArabic: Story = {
    ...Grouping,
    globals: { direction: 'rtl' },
    decorators: [
        (Story) => (
            <TranslationProvider
                locale="ar"
                direction="rtl"
                translations={{
                    'filament-tables::table.actions.group.label': 'مجموعة',
                    'filament-tables::table.grouping.fields.group.label':
                        'تجميع حسب',
                    'filament-tables::table.grouping.fields.group.options.none':
                        'بدون تجميع',
                    'filament-tables::table.grouping.fields.direction.label':
                        'اتجاه التجميع',
                    'filament-tables::table.grouping.fields.direction.options.asc':
                        'تصاعدي',
                    'filament-tables::table.grouping.fields.direction.options.desc':
                        'تنازلي',
                }}
            >
                <Story />
            </TranslationProvider>
        ),
    ],
}
export const GroupingDropdown = groupingStory({
    groupingSettingsInDropdownOnDesktop: true,
    groupingDirectionSettingHidden: true,
    groupRecordsTriggerAction: {
        trigger: 'button',
        label: 'Group projects',
        icon: 'tables::actions.group',
    },
    titlePrefixedWithLabel: false,
    collapsedGroupsByDefault: true,
})
export const FixedGrouping = groupingStory({
    groups: [{ id: 'status', label: 'Status' }],
    groupingSettingsHidden: true,
})

function searchedPage(selection: Selection): TableProps {
    const { search, columnSearches } = selection
    const matches = projects.filter(
        ({ name, owner }) =>
            (!search ||
                `${name} ${owner}`
                    .toLowerCase()
                    .includes(search.toLowerCase())) &&
            (!columnSearches?.owner ||
                owner
                    .toLowerCase()
                    .includes(columnSearches.owner.toLowerCase())),
    )
    return {
        ...page(selection, matches),
        columns: columns.map((column) => ({
            ...column,
            individuallySearchable: column.name === 'owner',
        })),
        searchable: true,
        searchPlaceholder: 'Search projects and owners',
        searchDebounce: 500,
        searchOnBlur: false,
        search,
        columnSearches,
    }
}

export const Searching: Story = {
    parameters: {
        server: (({ arguments: selection }) => ({
            result: searchedPage(selection as unknown as Selection),
        })) satisfies Server,
    },
    render: () => (
        <SchemaStory wide schema={[table(searchedPage(firstPage))]} />
    ),
}

function embeddedPage(selection: Selection) {
    const result = page(selection)
    return {
        ...result,
        records: result.records.map(({ key, cells }) => ({ key, cells })),
    }
}

/** Each copy can sort, filter and paginate without changing the other. */
export const Embedded: Story = {
    parameters: {
        server: (({ arguments: selection }) => ({
            result: embeddedPage(selection as unknown as Selection),
        })) satisfies Server,
    },
    render: () => {
        const schema = [table(embeddedPage({ ...firstPage, perPage: 5 }))]
        return (
            <div className="story-stack story-wide">
                <Schema schema={schema} methodsUrl={methodsUrl} />
                <Schema schema={schema} methodsUrl={methodsUrl} />
            </div>
        )
    },
}

function filteredPage(selection: Selection): TableProps {
    const { active, tasks } = selection.filters
    const { from, until } = (tasks ?? {}) as Record<string, number>
    const matches = projects.filter(
        (project) =>
            (!active || project.status === 'active') &&
            (from == null || project.tasks >= from) &&
            (until == null || project.tasks <= until),
    )
    const indicators: NonNullable<TableProps['filterIndicators']> = []
    if (active)
        indicators.push({
            filter: 'active',
            label: 'Active only',
            removable: true,
            removeField: null,
            color: 'success',
        })
    if (from != null)
        indicators.push({
            filter: 'tasks',
            label: `At least ${from} tasks`,
            removable: true,
            removeField: 'from',
            color: null,
        })
    if (until != null)
        indicators.push({
            filter: 'tasks',
            label: `Up to ${until} tasks`,
            removable: false,
            removeField: 'until',
            color: null,
        })
    return {
        ...page(selection, matches),
        filters: [checkbox('active', 'Active only')],
        filterForms: {
            tasks: [
                textInput('from', 'Minimum tasks', { type: 'integer' }),
                textInput('until', 'Maximum tasks', { type: 'integer' }),
            ],
        },
        appliedFilters: selection.filters,
        filterIndicators: indicators,
    }
}

export const CustomFilters: Story = {
    parameters: {
        server: ((request) => ({
            result:
                request.method === 'getRecords'
                    ? filteredPage(request.arguments as unknown as Selection)
                    : null,
        })) satisfies Server,
    },
    render: () => (
        <SchemaStory
            wide
            schema={[
                table(
                    filteredPage({
                        ...firstPage,
                        filters: {
                            active: true,
                            tasks: { from: 10, until: 80 },
                        },
                    }),
                ),
            ]}
        />
    ),
}

const textOperators = [
    ['contains', 'Contains', 'Does not contain'],
    ['startsWith', 'Starts with', 'Does not start with'],
    ['endsWith', 'Ends with', 'Does not end with'],
    ['equals', 'Equals', 'Does not equal'],
].map(([name, label, inverseLabel]) => ({
    name,
    label,
    inverseLabel,
    schema: [textInput('text', 'Text', { required: true })],
    defaults: { text: null },
}))

/** The story's "today", so rolling windows match the same projects every time. */
const today = '2026-12-18'

const presets = [
    ...[
        'decade',
        '5_years',
        '2_years',
        'year',
        '6_months',
        'quarter',
        'month',
        '2_weeks',
        'week',
    ].map((period) => `past_${period}`),
    ...['decade', 'year', 'quarter', 'month'].map((period) => `this_${period}`),
    'today',
    ...[
        'week',
        '2_weeks',
        'month',
        'quarter',
        '6_months',
        'year',
        '2_years',
        '5_years',
        'decade',
    ].map((period) => `next_${period}`),
]

const presetLabel = (preset: string) =>
    (preset.charAt(0).toUpperCase() + preset.slice(1)).replace(/_/g, ' ')

const dateField = (extra = {}) =>
    component(
        'date-time-picker',
        {
            ...affixDefaults,
            name: 'date',
            label: 'Date',
            helperText: null,
            required: true,
            disabled: false,
            live: null,
            placeholder: null,
            readOnly: false,
            native: true,
            date: true,
            time: false,
            seconds: true,
            minDate: null,
            maxDate: null,
            datalist: [],
            step: null,
        },
        extra,
    )

const isRelative: Expression = {
    eq: [{ state: 'mode' }, { value: 'relative' }],
}

/** The fields the hosts send for a date constraint without a time. */
const pointSchema = [
    select('mode', 'Date type', {
        native: true,
        selectablePlaceholder: false,
        options: options({
            absolute: 'Specific date',
            relative: 'Rolling window',
        }),
    }),
    dateField({ hiddenWhen: isRelative }),
    select(
        'preset',
        'Time period',
        {
            required: true,
            native: true,
            selectablePlaceholder: false,
            options: options(
                Object.fromEntries(
                    [...presets, 'custom'].map((preset) => [
                        preset,
                        presetLabel(preset),
                    ]),
                ),
            ),
        },
        { hiddenWhen: { not: isRelative } },
    ),
    component(
        'grid',
        {},
        {
            hiddenWhen: {
                any: [
                    { not: isRelative },
                    { not: { eq: [{ state: 'preset' }, { value: 'custom' }] } },
                ],
            },
            schemaLayout: { columns: { lg: 2 } },
            schema: [
                select(
                    'tense',
                    'Tense',
                    {
                        required: true,
                        native: true,
                        selectablePlaceholder: false,
                        options: options({ past: 'Past', future: 'Future' }),
                    },
                    { columnSpan: { default: 'full' } },
                ),
                textInput('relative_value', 'How many', {
                    required: true,
                    type: 'integer',
                    minValue: 1,
                }),
                select('relative_unit', 'Time unit', {
                    required: true,
                    native: true,
                    selectablePlaceholder: false,
                    options: options({
                        day: 'Days',
                        week: 'Weeks',
                        month: 'Months',
                        quarter: 'Quarters',
                        year: 'Years',
                    }),
                }),
            ],
        },
    ),
]

const pointDefaults = {
    mode: 'absolute',
    date: null,
    preset: 'past_month',
    tense: 'past',
    relative_value: 1,
    relative_unit: 'day',
}

const months = Array.from({ length: 12 }, (_, index) =>
    new Date(Date.UTC(2026, index)).toLocaleString('en-US', {
        month: 'long',
        timeZone: 'UTC',
    }),
)

const dateOperators: RuleBuilderProps['constraints'][number]['operators'] = [
    {
        name: 'isAfter',
        label: 'Is after',
        inverseLabel: 'Is not after',
        schema: pointSchema,
        defaults: pointDefaults,
    },
    {
        name: 'isBefore',
        label: 'Is before',
        inverseLabel: 'Is not before',
        schema: pointSchema,
        defaults: pointDefaults,
    },
    {
        name: 'isDate',
        label: 'Is date',
        inverseLabel: 'Is not date',
        schema: [dateField()],
        defaults: { date: null },
    },
    {
        name: 'isMonth',
        label: 'Is month',
        inverseLabel: 'Is not month',
        schema: [
            select('month', 'Month', {
                required: true,
                native: true,
                options: months.map((label, index) => ({
                    value: String(index + 1),
                    label,
                })),
            }),
        ],
        defaults: { month: null },
    },
    {
        name: 'isYear',
        label: 'Is year',
        inverseLabel: 'Is not year',
        schema: [
            textInput('year', 'Year', {
                required: true,
                type: 'integer',
                minValue: 1,
                maxValue: 9999,
            }),
        ],
        defaults: { year: null },
    },
]

const numberInput = (name: string, label: string) =>
    textInput(name, label, { required: true, type: 'integer' })

const numberOperator = (
    name: string,
    label: string,
    inverseLabel: string,
): RuleBuilderProps['constraints'][number]['operators'][number] => ({
    name,
    label,
    inverseLabel,
    schema: [numberInput('number', 'Number')],
    defaults: { number: null },
})

const numberOperators: RuleBuilderProps['constraints'][number]['operators'] = [
    numberOperator('isMin', 'Is minimum', 'Is less than'),
    numberOperator('isMax', 'Is maximum', 'Is greater than'),
    {
        name: 'isBetween',
        label: 'Is between',
        inverseLabel: 'Is not between',
        schema: [
            component(
                'grid',
                {},
                {
                    schemaLayout: { columns: { lg: 2 } },
                    schema: [
                        numberInput('from', 'From'),
                        numberInput('to', 'To'),
                    ],
                },
            ),
        ],
        defaults: { from: null, to: null },
    },
    numberOperator('equals', 'Equals', 'Does not equal'),
]

/**
 * The date a rule compares with. The story only simulates custom rolling
 * windows in days or weeks; the hosts resolve every preset and unit.
 */
function datePoint(settings: Record<string, FormValue>): string {
    if (settings.mode !== 'relative')
        return String((settings.date as string | undefined) ?? today)
    const days =
        Number(settings.relative_value ?? 1) *
        (settings.relative_unit === 'week' ? 7 : 1) *
        (settings.tense === 'future' ? 1 : -1)
    return new Date(Date.parse(`${today}T00:00:00Z`) + days * 86_400_000)
        .toISOString()
        .slice(0, 10)
}

const formatDate = (date: string) =>
    new Date(`${date}T00:00:00Z`).toLocaleDateString('en-US', {
        timeZone: 'UTC',
        month: 'short',
        day: 'numeric',
        year: 'numeric',
    })

const constraints: RuleBuilderProps['constraints'] = [
    {
        name: 'name',
        label: 'Name',
        icon: 'query-builder::constraints.text',
        group: 'Project',
        operators: textOperators,
    },
    {
        name: 'status',
        label: 'Status',
        icon: 'heroicon-flag',
        group: 'Project',
        operators: [
            {
                name: 'equals',
                label: 'Is',
                inverseLabel: 'Is not',
                schema: [
                    select('text', 'Value', {
                        options: options({
                            active: 'Active',
                            paused: 'Paused',
                            archived: 'Archived',
                        }),
                        selectablePlaceholder: false,
                    }),
                ],
                defaults: { text: 'active' },
            },
        ],
    },
    {
        name: 'owner',
        label: 'Owner',
        icon: 'heroicon-user',
        group: 'People',
        operators: [
            ...textOperators,
            {
                name: 'isFilled',
                label: 'Is filled',
                inverseLabel: 'Is blank',
                schema: [],
                defaults: {},
            },
        ],
    },
    {
        name: 'tasks',
        label: 'Tasks',
        icon: 'query-builder::constraints.number',
        group: 'Project',
        operators: numberOperators,
    },
    {
        name: 'updated',
        label: 'Updated',
        icon: 'query-builder::constraints.date',
        group: 'Project',
        operators: dateOperators,
    },
    {
        name: 'billable',
        label: 'Billable',
        icon: 'query-builder::constraints.boolean',
        group: 'Project',
        operators: [
            {
                name: 'isTrue',
                label: 'Is true',
                inverseLabel: 'Is false',
                schema: [],
                defaults: {},
            },
            {
                name: 'isFilled',
                label: 'Is filled',
                inverseLabel: 'Is blank',
                schema: [],
                defaults: {},
            },
        ],
    },
]

type ProjectRule =
    | { boolean: 'and' | 'or'; rules: ProjectRule[] }
    | {
          constraint:
              'name' | 'status' | 'owner' | 'tasks' | 'updated' | 'billable'
          operator: string
          settings?: Record<string, FormValue>
      }

function projectQuery(rule: ProjectRule): {
    label: string
    matches: (project: Project) => boolean
} {
    if ('rules' in rule) {
        const children = rule.rules.map(projectQuery)
        const all = rule.boolean === 'and'
        return {
            label: children
                .map(({ label }, index) =>
                    'rules' in rule.rules[index] ? `(${label})` : label,
                )
                .join(all ? ' and ' : ' or '),
            matches: (project) =>
                children[all ? 'every' : 'some']((child) =>
                    child.matches(project),
                ),
        }
    }
    const constraint = constraints.find(({ name }) => name === rule.constraint)!
    const [name, inverse] = rule.operator.split('.')
    const operator = constraint.operators.find(
        (operator) => operator.name === name,
    )!
    const label = inverse ? operator.inverseLabel : operator.label
    if (rule.constraint === 'tasks') {
        const settings = rule.settings ?? {}
        const [number, from, to] = ['number', 'from', 'to'].map((key) =>
            Number(settings[key]),
        )
        return {
            // Matches the hosts' summaries, such as "Tasks is between 10 and 60".
            label:
                name === 'isBetween'
                    ? `${constraint.label} ${label.toLowerCase()} ${from} and ${to}`
                    : `${constraint.label} ${label.toLowerCase()} ${number}`,
            matches({ tasks }) {
                const matches = {
                    isMin: tasks >= number,
                    isMax: tasks <= number,
                    isBetween: tasks >= from && tasks <= to,
                    equals: tasks === number,
                }[name]
                return inverse ? !matches : !!matches
            },
        }
    }
    if (rule.constraint === 'updated') {
        const settings = rule.settings ?? {}
        const point = datePoint(settings)
        const shown =
            name === 'isMonth'
                ? months[Number(settings.month) - 1]
                : name === 'isYear'
                  ? String(settings.year as string)
                  : formatDate(point)
        return {
            // Matches the hosts' summaries, such as "Updated is after Dec 1, 2026" or "Updated is March".
            label: `${constraint.label} ${label.toLowerCase().replace(/ (date|month|year)$/, '')} ${shown}`,
            matches({ updated }) {
                const matches = {
                    isAfter: updated >= point,
                    isBefore: updated <= point,
                    isDate: updated === point,
                    isMonth:
                        Number(updated.slice(5, 7)) === Number(settings.month),
                    isYear:
                        updated.slice(0, 4) === String(settings.year as string),
                }[name]
                return inverse ? !matches : !!matches
            },
        }
    }
    if (rule.constraint === 'billable') {
        return {
            label: `${constraint.label} ${label.toLowerCase()}`,
            matches(project) {
                // Every third project has no billing decision. False is a value, so only those are blank.
                const index = Number(project.key) - 1000
                const billable = index % 3 === 2 ? null : index % 2 === 0
                return name === 'isTrue'
                    ? billable === !inverse
                    : (billable === null) === !!inverse
            },
        }
    }
    const field = rule.constraint
    const text = String((rule.settings?.text as string | undefined) ?? '')
    return {
        label: `${constraint.label} ${label.toLowerCase()}${text ? ` ${text}` : ''}`,
        matches(project) {
            const value = project[field].toLowerCase()
            const term = text.toLowerCase()
            const matches = {
                contains: value.includes(term),
                startsWith: value.startsWith(term),
                endsWith: value.endsWith(term),
                equals: value === term,
                isFilled: !!value,
            }[name]
            return inverse ? !matches : !!matches
        },
    }
}

function queryPage(selection: Selection): TableProps {
    const filters = selection.filters ?? {}
    const query =
        filters.queryBuilder &&
        projectQuery(filters.queryBuilder as ProjectRule)
    return {
        ...page(
            { ...selection, filters },
            query ? projects.filter(query.matches) : projects,
        ),
        filters: [
            component('rule-builder', {
                name: 'queryBuilder',
                label: 'Rules',
                helperText: null,
                disabled: false,
                live: null,
                required: false,
                constraints,
                maxRules: 50,
                maxNestingDepth: 5,
            }),
        ],
        appliedFilters: filters,
        filterIndicators: query
            ? [
                  {
                      filter: 'queryBuilder',
                      label: query.label,
                      removable: true,
                      removeField: null,
                      color: null,
                  },
              ]
            : [],
    }
}

export const SplitFilters: Story = {
    parameters: {
        server: (({ arguments: selection }) => ({
            result: splitFilters(selection as unknown as Selection),
        })) satisfies Server,
    },
    render: () => (
        <SchemaStory
            wide
            schema={[
                table(splitFilters(firstPage), [
                    slot('header', [
                        toolbar(
                            component('table-heading', {}),
                            component(
                                'table-filters',
                                {
                                    names: ['status'],
                                    layout: 'dropdown',
                                    triggerAction: {
                                        props: {
                                            trigger: 'button',
                                            label: 'Status',
                                            color: 'gray',
                                        },
                                    },
                                },
                                { grow: false },
                            ),
                            component(
                                'table-filters',
                                {
                                    layout: 'modal',
                                    triggerAction: {
                                        props: {
                                            trigger: 'button',
                                            label: 'More filters',
                                            color: 'gray',
                                        },
                                        modal: {
                                            props: {
                                                heading: 'Filter projects',
                                                description: null,
                                                slideOver: true,
                                                submitActionLabel:
                                                    'Apply filters',
                                                cancelActionLabel: 'Close',
                                            },
                                        },
                                    },
                                },
                                { grow: false },
                            ),
                        ),
                        component('table-filters', {
                            names: ['queryBuilder'],
                            columns: { lg: 1 },
                        }),
                        component('table-filter-indicators', {}),
                    ]),
                    noResults,
                ]),
            ]}
        />
    ),
}

function splitFilters(selection: Selection): TableProps {
    const applied = { ...selection.filters }
    for (const name of selection.resetFilters ?? []) delete applied[name]
    const table = queryPage({ ...selection, filters: applied })
    return {
        ...table,
        heading: 'Projects',
        filters: [...table.filters, ...filters],
    }
}

/** Open Filters to edit the nested group or reset to an empty rule builder. */
export const RuleBuilder: Story = {
    parameters: {
        server: ((request) => ({
            result:
                request.method === 'getRecords'
                    ? queryPage(request.arguments as unknown as Selection)
                    : null,
        })) satisfies Server,
    },
    render: () => (
        <SchemaStory
            wide
            schema={[
                table(
                    queryPage({
                        ...firstPage,
                        filters: {
                            queryBuilder: {
                                boolean: 'and',
                                rules: [
                                    {
                                        constraint: 'status',
                                        operator: 'equals.inverse',
                                        settings: { text: 'archived' },
                                    },
                                    {
                                        boolean: 'or',
                                        rules: [
                                            {
                                                constraint: 'name',
                                                operator: 'contains',
                                                settings: { text: 'migration' },
                                            },
                                            {
                                                constraint: 'owner',
                                                operator: 'startsWith',
                                                settings: { text: 'Ada' },
                                            },
                                            {
                                                constraint: 'billable',
                                                operator: 'isTrue.inverse',
                                            },
                                        ],
                                    },
                                    {
                                        constraint: 'tasks',
                                        operator: 'isBetween',
                                        settings: { from: 10, to: 60 },
                                    },
                                    {
                                        constraint: 'updated',
                                        operator: 'isAfter',
                                        settings: {
                                            ...pointDefaults,
                                            mode: 'relative',
                                            preset: 'custom',
                                            relative_value: 3,
                                            relative_unit: 'week',
                                        },
                                    },
                                ],
                            },
                        },
                    }),
                ),
            ]}
        />
    ),
}

export const InSection: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                section(
                    {
                        heading: 'Projects',
                        description: '24 projects across 4 owners.',
                    },
                    [
                        slot('afterHeader', [
                            button('New project', { icon: 'heroicon-plus' }),
                        ]),
                        table(page({ ...firstPage, perPage: 5 })),
                    ],
                ),
            ]}
        />
    ),
}

export const Sorted: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                table(page({ ...firstPage, sort: 'tasks', direction: 'desc' })),
            ]}
        />
    ),
}

export const Empty: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                table({ ...page(firstPage, []), filters: [] }, [
                    slot('emptyState', [
                        emptyState(
                            'No projects yet',
                            {
                                description:
                                    'Create a project to start tracking work.',
                                icon: 'heroicon-folder-plus',
                                contained: false,
                            },
                            [button('New project', { icon: 'heroicon-plus' })],
                        ),
                    ]),
                ]),
            ]}
        />
    ),
}

function viewRows(selection: Selection) {
    const result = page(selection)
    return {
        ...result,
        records: result.records.map(({ key, cells }) => ({
            key,
            cells,
            ...((key === '1000' || key === '1001') && {
                hasRecordUrl: true as const,
            }),
        })),
    }
}

const viewServer: Server = ({ method, arguments: selection }) =>
    method === 'openRecord'
        ? { result: `#project-${String(selection.key)}` }
        : { result: viewRows(selection as unknown as Selection) }

/** Only Website redesign and Billing migration have accessible View pages. */
export const ViewRecord: Story = {
    parameters: { server: viewServer },
    render: () => (
        <SchemaStory
            wide
            schema={[table(viewRows({ ...firstPage, perPage: 5 }))]}
        />
    ),
}

/** A record URL makes each row's first cell open the record. */
export const ClickableRows: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                table({
                    ...page({ ...firstPage, perPage: 5 }),
                    hasRecordUrl: true,
                }),
            ]}
        />
    ),
}

interface RecordSnapshot {
    keys: Set<string>
    all: boolean
    excluded: number
    filters: string
}

const snapshots = new Map<string, RecordSnapshot>()
let nextSnapshot = 0
let bulkProjects = projects.map((project) => ({ ...project }))

function bulkPage(input: Record<string, unknown>): TableProps {
    const selection = { ...firstPage, perPage: 5, ...input } as Selection
    const result = namedSortsPage(selection, bulkProjects)
    const matching = page(
        { ...selection, page: 1, perPage: 1000 },
        bulkProjects,
    )
        .records.filter(
            ({ key }) =>
                bulkProjects.find((project) => project.key === key)?.status !==
                'archived',
        )
        .map(({ key }) => key)
    const applied = JSON.stringify(selection.filters)
    const previous =
        typeof input.selection === 'string'
            ? snapshots.get(input.selection)
            : undefined
    const snapshot: RecordSnapshot =
        previous?.filters === applied
            ? { ...previous, keys: new Set(previous.keys) }
            : { keys: new Set(), all: false, excluded: 0, filters: applied }
    if (input.selectAll === true) {
        snapshot.keys = new Set(matching)
        snapshot.all = true
        snapshot.excluded = 0
    }
    for (const key of (input.select as string[] | undefined) ?? []) {
        if (!matching.includes(key) || snapshot.keys.has(key)) continue
        snapshot.keys.add(key)
        if (snapshot.all) snapshot.excluded--
    }
    for (const key of (input.deselect as string[] | undefined) ?? []) {
        if (snapshot.keys.delete(key) && snapshot.all) snapshot.excluded++
    }
    let token = input.selection as string | undefined
    if (
        snapshot.keys.size &&
        (!token || input.select || input.deselect || input.selectAll)
    ) {
        token = `projects-${++nextSnapshot}`
        snapshots.set(token, snapshot)
    }
    return {
        ...result,
        appliedFilters: selection.filters,
        records: result.records.map((record) => ({
            ...record,
            selectable:
                bulkProjects.find((project) => project.key === record.key)
                    ?.status !== 'archived',
            ...(snapshot.keys.has(record.key) && { selected: true as const }),
        })),
        ...(snapshot.keys.size &&
            token && {
                recordSelection: {
                    token,
                    count: snapshot.keys.size,
                    all: snapshot.all,
                    excluded: snapshot.excluded,
                },
            }),
    }
}

const bulkServer: Server = (request) => {
    if (request.method === 'getRecords')
        return { result: bulkPage(request.arguments) }
    if (request.table && 'key' in request.table) return server(request)
    const snapshot = request.table && snapshots.get(request.table.selection)
    if (!snapshot)
        return {
            result: null,
            outcome: 'halt',
            message: 'Select records before continuing.',
        }
    const partial = request.component.endsWith('partial')
    const bulkResults: BulkActionResult['bulkResults'] = [...snapshot.keys].map(
        (key, index) => ({
            key,
            status: partial
                ? (
                      [
                          'completed',
                          'rejected',
                          'failed',
                          'unknown',
                          'unattempted',
                      ] as const
                  )[index % 5]
                : 'completed',
        }),
    )
    bulkProjects = bulkProjects.map((project) =>
        bulkResults.some(
            ({ key, status }) => key === project.key && status === 'completed',
        )
            ? { ...project, status: 'archived' }
            : project,
    )
    return {
        result: {
            bulkResults,
            deselectRecordsAfterCompletion: true,
        } satisfies BulkActionResult,
    }
}

function layoutPage(
    input: Record<string, unknown>,
    stacked: boolean,
): TableProps {
    const result = bulkPage(input)
    if (stacked)
        return {
            ...result,
            stackedOnMobile: true,
            columns: columns.map((column) =>
                column.name === 'updated'
                    ? { ...column, visibleFrom: 'lg' }
                    : column,
            ),
        }
    return {
        ...result,
        hasColumnsLayout: true,
        records: result.records.map((record) => {
            const project = bulkProjects.find(({ key }) => key === record.key)!
            return {
                ...record,
                cells: [
                    ...record.cells.slice(0, 3),
                    text(`Open tasks: ${project.tasks}`),
                    text(`Updated: ${project.updated}`),
                ],
                layout: [
                    {
                        type: 'split',
                        from: 'md',
                        children: [
                            {
                                type: 'stack',
                                space: 1,
                                children: [{ name: 'name' }, { name: 'owner' }],
                            },
                            { name: 'status', grow: false },
                        ],
                    },
                    {
                        type: 'panel',
                        collapsed: true,
                        children: [
                            {
                                type: 'grid',
                                columns: { sm: 2 },
                                children: [
                                    { name: 'tasks' },
                                    { name: 'updated' },
                                ],
                            },
                        ],
                    },
                ],
            }
        }),
    }
}

function layoutStory(stacked: boolean): Story {
    const server: Server = (request) =>
        request.method === 'getRecords'
            ? { result: layoutPage(request.arguments, stacked) }
            : bulkServer(request)
    return {
        parameters: { server },
        render: () => (
            <SchemaStory
                wide
                schema={[
                    table(layoutPage({}, stacked), [
                        noResults,
                        slot('toolbarActions', [
                            confirmedButton(
                                'Archive selected',
                                'archive',
                                { heading: 'Archive selected projects?' },
                                { bulk: true },
                            ),
                        ]),
                    ]),
                ]}
            />
        ),
    }
}

export const ColumnLayout = layoutStory(false)
export const StackedOnMobile = layoutStory(true)

/** Select rows or all matching projects, exclude rows, then archive or inspect a partial result. */
export const BulkSelection: Story = {
    parameters: { server: bulkServer },
    render: () => (
        <SchemaStory
            wide
            schema={[
                table(bulkPage({}), [
                    noResults,
                    slot('toolbarActions', [
                        actionGroup(
                            'Bulk actions',
                            [
                                confirmedButton(
                                    'Archive selected',
                                    'archive',
                                    {
                                        heading: 'Archive selected projects',
                                        description:
                                            'The selected projects will be archived. Archived projects cannot be selected again.',
                                        submitActionLabel: 'Archive projects',
                                    },
                                    {
                                        bulk: true,
                                        icon: 'heroicon-archive-box',
                                    },
                                ),
                                button(
                                    'Archive with partial outcomes',
                                    {
                                        bulk: true,
                                        action: {
                                            method: 'action',
                                            writing: true,
                                        },
                                        icon: 'heroicon-queue-list',
                                    },
                                    { key: 'actions.partial' },
                                ),
                            ],
                            {
                                trigger: 'button',
                                icon: 'heroicon-rectangle-stack',
                            },
                        ),
                    ]),
                ]),
            ]}
        />
    ),
}

const bulkDeleteServer: Server = (request) => {
    if (
        request.method === 'getRecords' ||
        !request.table ||
        'key' in request.table
    )
        return bulkServer(request)
    const snapshot = snapshots.get(request.table.selection)
    if (!snapshot) return bulkServer(request)
    // Every third project is locked, so the user may not delete it.
    const bulkResults: BulkActionResult['bulkResults'] = [...snapshot.keys].map(
        (key, index) => ({
            key,
            status: index % 3 === 1 ? 'rejected' : 'completed',
        }),
    )
    const denied = bulkResults.filter(({ status }) => status === 'rejected')
    bulkProjects = bulkProjects.filter(
        (project) =>
            !bulkResults.some(
                ({ key, status }) =>
                    key === project.key && status === 'completed',
            ),
    )
    return {
        result: {
            bulkResults,
            deselectRecordsAfterCompletion: true,
            ...(denied.length && {
                message: `Deleted ${bulkResults.length - denied.length} of ${bulkResults.length}. You don't have permission to delete ${denied.length}.`,
            }),
        } satisfies BulkActionResult,
    }
}

/** Select projects and delete them. Locked projects are rejected and the notification says how many. */
export const BulkDelete: Story = {
    parameters: { server: bulkDeleteServer },
    render: () => (
        <SchemaStory
            wide
            schema={[
                table(bulkPage({}), [
                    noResults,
                    slot('toolbarActions', [
                        confirmedButton(
                            'Delete selected',
                            'delete',
                            {
                                heading: 'Delete selected Projects',
                                icon: 'heroicon-o-trash',
                                submitActionLabel: 'Delete',
                            },
                            { bulk: true, color: 'danger' },
                        ),
                    ]),
                ]),
            ]}
        />
    ),
}

function projectSummary(
    heading: string,
    list: Project[],
    { arabic = false } = {},
): TableSummary {
    const total = list.reduce((sum, project) => sum + project.tasks, 0)
    const dates = list.map((project) => project.updated).sort()
    const number = (value: number, digits = 0) =>
        value.toLocaleString(arabic ? 'ar-EG' : 'en-US', {
            maximumFractionDigits: digits,
        })
    return {
        heading,
        columns: {
            tasks: [
                { label: arabic ? 'المجموع' : 'Sum', state: number(total) },
                {
                    label: arabic ? 'المتوسط' : 'Average',
                    state: number(list.length ? total / list.length : 0, 1),
                },
            ],
            updated: [
                {
                    label: arabic ? 'النطاق' : 'Range',
                    range: dates.length ? [dates[0], dates.at(-1)!] : [],
                },
            ],
        },
    }
}

const projectsFor = (keys: string[], source = projects) =>
    source.filter((project) => keys.includes(project.key))

interface SummarySettings {
    /** Only the all records row, headed "Summary". */
    single?: boolean
    arabic?: boolean
    settings?: Partial<TableProps>
}

function summaryPage(
    selection: Selection,
    { single = false, arabic = false, settings = {} }: SummarySettings = {},
): TableProps {
    const result = page(selection)
    const matching = page({ ...selection, page: 1, perPage: 1000 }).records
    const shown = projectsFor(result.records.map(({ key }) => key))
    const all = projectsFor(matching.map(({ key }) => key))
    return {
        ...result,
        ...settings,
        summaries: single
            ? {
                  all: projectSummary(arabic ? 'الملخص' : 'Summary', all, {
                      arabic,
                  }),
              }
            : {
                  page: projectSummary(
                      arabic ? 'هذه الصفحة' : 'This page',
                      shown,
                      { arabic },
                  ),
                  all: projectSummary(
                      arabic ? 'جميع السجلات' : 'All records',
                      all,
                      { arabic },
                  ),
              },
    }
}

function summaryStory(options: SummarySettings & { perPage?: number }): Story {
    const { perPage = 5, ...settings } = options
    return {
        parameters: {
            server: (({ method, arguments: selection }) => ({
                result:
                    method === 'getRecords'
                        ? summaryPage(
                              selection as unknown as Selection,
                              settings,
                          )
                        : null,
            })) satisfies Server,
        },
        render: () => (
            <SchemaStory
                wide
                schema={[
                    table(summaryPage({ ...firstPage, perPage }, settings)),
                ]}
            />
        ),
    }
}

/** A page row and an all records row under the summarized columns, including a range of dates. */
export const Summaries = summaryStory({})
/** One page of records shows only the all records row, headed "Summary". */
export const SingleSummary = summaryStory({ single: true, perPage: 25 })

const statusTitle = (status: Project['status']) =>
    status[0].toUpperCase() + status.slice(1)

function groupSummaryPage(
    selection: Selection,
    settings: Partial<TableProps> = {},
): TableProps {
    const grouping = 'status'
    const source = projects.slice(0, 9)
    const result = page({ ...selection, grouping }, source)
    const shown = projectsFor(
        result.records.map(({ key }) => key),
        source,
    )
    const groups = [...new Set(shown.map((project) => project.status))]
    return {
        ...result,
        groups: [{ id: 'status', label: 'Status' }],
        grouping,
        groupingDirection: 'asc',
        collapsible: true,
        ...settings,
        summaries: {
            all: projectSummary('Summary', source),
        },
        groupSummaries: groups.map((status) => ({
            id: 'status',
            key: status,
            ...projectSummary(
                `${statusTitle(status)} summary`,
                source.filter((project) => project.status === status),
            ),
        })),
    }
}

function groupSummaryStory(settings: Partial<TableProps> = {}): Story {
    return {
        parameters: {
            server: (({ method, arguments: selection }) => ({
                result:
                    method === 'getRecords'
                        ? groupSummaryPage(
                              selection as unknown as Selection,
                              settings,
                          )
                        : null,
            })) satisfies Server,
        },
        render: () => (
            <SchemaStory
                wide
                schema={[table(groupSummaryPage(firstPage, settings))]}
            />
        ),
    }
}

/** Each group's summary follows its last record and hides with the collapsed group. */
export const GroupSummaries = groupSummaryStory()
/** Group summaries sit in the group header row and stay visible while the group is collapsed. */
export const GroupSummariesInHeader = groupSummaryStory({
    summariesInHeader: true,
})

function groupsOnlyPage(): TableProps {
    const source = projects.slice(0, 9)
    return {
        ...page(firstPage, source),
        columns: columns.filter(({ name }) => name !== 'status'),
        records: [],
        groups: [{ id: 'status', label: 'Status' }],
        grouping: 'status',
        groupingDirection: 'asc',
        groupsOnly: true,
        total: 3,
        summaries: { all: projectSummary('Summary', source) },
        groupSummaries: statuses.map((status) => ({
            id: 'status',
            key: status,
            ...projectSummary(
                statusTitle(status),
                source.filter((project) => project.status === status),
            ),
        })),
    }
}

/** Only each group's summary, with the group title as its heading, and no records. */
export const GroupsOnly: Story = {
    parameters: {
        server: (({ method }) => ({
            result: method === 'getRecords' ? groupsOnlyPage() : null,
        })) satisfies Server,
    },
    render: () => <SchemaStory wide schema={[table(groupsOnlyPage())]} />,
}

function summaryLayoutStory(stacked: boolean): Story {
    const content = (input: Record<string, unknown>): TableProps => {
        const result = layoutPage(input, stacked)
        const shown = projectsFor(
            result.records.map(({ key }) => key),
            bulkProjects,
        )
        return {
            ...result,
            summaries: {
                page: projectSummary('This page', shown),
                all: projectSummary('All records', bulkProjects),
            },
        }
    }
    const server: Server = (request) =>
        request.method === 'getRecords'
            ? { result: content(request.arguments) }
            : bulkServer(request)
    return {
        parameters: { server },
        render: () => <SchemaStory wide schema={[table(content({}))]} />,
    }
}

/** A column layout lists its summaries in a separate table after the records. */
export const SummariesColumnLayout = summaryLayoutStory(false)
/** Narrow the viewport below `sm` to see the stacked list and its summary table. */
export const SummariesStackedOnMobile = summaryLayoutStory(true)

/** Server HTML, and HTML or Markdown the browser sanitizes, as text entries do. */
export const SummaryHtml: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                table({
                    ...page({ ...firstPage, perPage: 3 }),
                    summaries: {
                        all: {
                            heading: 'Summary',
                            columns: {
                                owner: [
                                    {
                                        label: 'Lead',
                                        state: {
                                            html: '<strong>Ada Lovelace</strong>',
                                            plain: 'Ada Lovelace',
                                        },
                                    },
                                ],
                                status: [
                                    {
                                        label: 'Health',
                                        state: '<em>On track</em><script>alert(1)</script>',
                                        html: true,
                                    },
                                ],
                                tasks: [
                                    {
                                        label: 'Sum',
                                        state: '**123** open',
                                        html: true,
                                        markdown: true,
                                    },
                                    {
                                        label: 'Hidden label',
                                        labelHidden: true,
                                        state: '41',
                                    },
                                    { label: 'Not counted', state: null },
                                ],
                                updated: [
                                    { label: 'Since', range: ['2026-11-01'] },
                                ],
                            },
                        },
                    },
                }),
            ]}
        />
    ),
}

export const SummariesArabic: Story = {
    ...summaryStory({ arabic: true }),
    globals: { direction: 'rtl' },
    decorators: [
        (Story) => (
            <TranslationProvider locale="ar" direction="rtl" translations={{}}>
                <Story />
            </TranslationProvider>
        ),
    ],
}

/** Owners link to their profile, statuses open a dialog and update dates don't respond to clicks. */
function cellTargets(selection: Selection): TableProps {
    const result = page(selection)

    return {
        ...result,
        hasRecordUrl: true,
        stackedOnMobile: true,
        records: result.records.map((record) => ({
            ...record,
            cellTargets: {
                owner: { url: true, openUrlInNewTab: true },
                status: {
                    action: confirmedButton(
                        'Change status',
                        `changeStatus-${record.key}`,
                        { heading: 'Change the project status?' },
                    ),
                },
                updated: { clickDisabled: true },
            },
        })),
    }
}

const cellTargetsServer: Server = ({ method, arguments: selection }) =>
    method === 'openRecord'
        ? {
              result: selection.column
                  ? '#owner'
                  : `#project-${String(selection.key)}`,
          }
        : method === 'getRecords'
          ? { result: cellTargets(selection as unknown as Selection) }
          : { result: null }

export const CellTargets: Story = {
    parameters: { server: cellTargetsServer },
    render: () => (
        <SchemaStory
            wide
            schema={[table(cellTargets({ ...firstPage, perPage: 5 }))]}
        />
    ),
}

export const CellTargetsArabic: Story = {
    ...CellTargets,
    globals: { direction: 'rtl' },
    decorators: [
        (Story) => (
            <TranslationProvider locale="ar" direction="rtl" translations={{}}>
                <Story />
            </TranslationProvider>
        ),
    ],
}

/** Tints busy and paused projects and stripes the rows, as a backend would send them. */
function withRecordStyles(result: TableProps): TableProps {
    return {
        ...result,
        striped: true,
        records: result.records.map((record) => {
            const project = bulkProjects.find(({ key }) => key === record.key)
            if (project && project.tasks >= 60)
                return {
                    ...record,
                    color: 'danger',
                    description: 'Over capacity',
                }
            if (project?.status === 'paused')
                return { ...record, color: 'warning', description: 'On hold' }
            return record
        }),
    }
}

function recordStylesStory(
    result: (input: Record<string, unknown>) => TableProps,
): Story {
    const server: Server = (request) =>
        request.method === 'getRecords'
            ? { result: withRecordStyles(result(request.arguments)) }
            : bulkServer(request)
    return {
        parameters: { server },
        render: () => (
            <SchemaStory
                wide
                schema={[
                    table(withRecordStyles(result({ perPage: 10 })), [
                        noResults,
                        slot('toolbarActions', [
                            confirmedButton(
                                'Archive selected',
                                'archive',
                                { heading: 'Archive selected projects?' },
                                { bulk: true },
                            ),
                        ]),
                    ]),
                ]}
            />
        ),
    }
}

/** Colors, descriptions and stripes with selection, hover and focus. */
export const RecordColors = recordStylesStory(bulkPage)
export const RecordColorsGrouped = recordStylesStory((input) => ({
    ...bulkPage({ ...input, grouping: 'status' }),
    groups: [{ id: 'status', label: 'Status' }],
    grouping: 'status',
    groupingDirection: 'asc',
}))
/** Narrow the viewport below `sm` to see colored, striped and selected rows stacked. */
export const RecordColorsStacked = recordStylesStory((input) =>
    layoutPage(input, true),
)
export const RecordColorsLayout = recordStylesStory((input) =>
    layoutPage(input, false),
)
export const RecordColorsArabic: Story = {
    ...RecordColors,
    globals: { direction: 'rtl' },
    decorators: [
        (Story) => (
            <TranslationProvider locale="ar" direction="rtl" translations={{}}>
                <Story />
            </TranslationProvider>
        ),
    ],
}

const labelRows = [
    {
        key: 'bug',
        name: 'Bug',
        color: '#ef4444',
        palette: ['#ef4444', '#f97316', '#facc15', 'rgb(34 197 94)', null],
        accent: null,
    },
    {
        key: 'feature',
        name: 'Feature',
        color: 'hsl(221 83% 53%)',
        palette: [
            'oklch(70% 0.1 200)',
            '#0ea5e9',
            '#6366f1',
            '#a855f7',
            '#ec4899',
            '#ffffff',
            '#000000',
        ],
        accent: '#14b8a6',
    },
    {
        key: 'legacy',
        name: 'Legacy',
        color: 'not a color',
        palette: [],
        accent: null,
    },
] as const

/** Labels open their record, the palette wraps, and the last palette links to the brand guide. */
function labels(arabic = false): TableProps {
    const records = labelRows.map((label) => ({
        key: label.key,
        cells: [
            component('text-column', { state: label.name }),
            component('color-column', {
                state: label.color,
                copyable: true,
                copyMessage: arabic ? 'تم نسخ اللون' : 'Color copied',
            }),
            component('color-column', {
                state: null,
                wrap: true,
                ...(label.palette.length
                    ? {
                          items: label.palette.map((color) => ({
                              state: color,
                              ...(color && {
                                  tooltip: arabic
                                      ? `لون العلامة ${color}`
                                      : `Brand color ${color}`,
                              }),
                          })),
                      }
                    : { placeholder: arabic ? 'لا توجد لوحة' : 'No palette' }),
            }),
            component('color-column', {
                state: label.accent,
                placeholder: arabic ? 'بدون لون مميز' : 'No accent',
                emptyTooltip: arabic
                    ? 'اختر لوناً مميزاً من صفحة التعديل'
                    : 'Choose an accent on the edit page',
            }),
        ],
        ...(label.key === 'feature' && {
            cellTargets: { palette: { url: true as const } },
        }),
    }))

    return {
        ...firstPage,
        columns: [
            { name: 'name', label: arabic ? 'الاسم' : 'Name', sortable: true },
            {
                name: 'color',
                label: arabic ? 'اللون' : 'Color',
                sortable: false,
            },
            {
                name: 'palette',
                label: arabic ? 'اللوحة' : 'Palette',
                sortable: false,
            },
            {
                name: 'accent',
                label: arabic ? 'اللون المميز' : 'Accent',
                sortable: false,
            },
        ],
        records,
        filters: [],
        paginationPageOptions: [],
        hasRecordUrl: true,
        total: records.length,
    }
}

const labelsServer: Server = ({ method, arguments: selection }) =>
    method === 'openRecord'
        ? {
              result: selection.column
                  ? '#brand-guide'
                  : `#label-${String(selection.key)}`,
          }
        : { result: null }

export const Colors: Story = {
    parameters: { server: labelsServer },
    render: () => <SchemaStory wide schema={[table(labels())]} />,
}

export const ColorsArabic: Story = {
    parameters: { server: labelsServer },
    globals: { direction: 'rtl' },
    render: () => (
        <TranslationProvider
            locale="ar"
            direction="rtl"
            translations={{
                'filament::components/copyable.label': 'نسخ :label',
                'filament::components/copyable.messages.copied': 'تم النسخ',
                'filament::components/copyable.messages.failed':
                    'تعذّر النسخ. حدّد النص وانسخه يدويًا.',
            }}
        >
            <SchemaStory wide schema={[table(labels(true))]} />
        </TranslationProvider>
    ),
}

/** Active projects are featured, paused projects aren't and archived projects have no value. */
function ternaryRecords(
    selection: Selection,
    labels = {
        featured: 'Featured',
        all: 'All',
        yes: 'Yes',
        no: 'No',
    },
): TableProps {
    const featured = (project: Project) =>
        ({ active: true, paused: false, archived: null })[project.status]
    const chosen = selection.filters?.featured
    const result = page(
        { ...selection, filters: {} },
        chosen === '1' || chosen === '0'
            ? projects.filter(
                  (project) => featured(project) === (chosen === '1'),
              )
            : projects,
    )

    return {
        ...result,
        filtersLayout: 'above_content',
        filters: [
            select('featured', labels.featured, {
                // Integer-like keys would sort "0" first, so list the options in order.
                options: [
                    { value: '1', label: labels.yes },
                    { value: '0', label: labels.no },
                ],
                placeholder: labels.all,
            }),
        ],
        appliedFilters: selection.filters ?? {},
    }
}

/** A ternary filter offers true, false and all, and names the chosen option in its indicator. */
export const TernaryFilter: Story = {
    parameters: {
        server: (({ arguments: selection }) => ({
            result: ternaryRecords(selection as unknown as Selection),
        })) satisfies Server,
    },
    render: () => (
        <SchemaStory
            wide
            schema={[
                table(
                    ternaryRecords({
                        ...firstPage,
                        filters: { featured: '1' },
                    }),
                ),
            ]}
        />
    ),
}

const arabicTernaryLabels = {
    featured: 'مميّز',
    all: 'الكل',
    yes: 'نعم',
    no: 'لا',
}

export const TernaryFilterArabic: Story = {
    globals: { direction: 'rtl' },
    parameters: {
        server: (({ arguments: selection }) => ({
            result: ternaryRecords(
                selection as unknown as Selection,
                arabicTernaryLabels,
            ),
        })) satisfies Server,
    },
    render: () => (
        <TranslationProvider
            locale="ar"
            direction="rtl"
            translations={{
                'filament-tables::table.filters.heading': 'عوامل التصفية',
                'filament-forms::components.select.actions.clear.label':
                    'مسح :label',
                'filament-tables::table.filters.actions.apply.label':
                    'تطبيق عوامل التصفية',
                'filament-tables::table.filters.actions.reset.label':
                    'إعادة تعيين',
                'filament-tables::table.filters.actions.remove.indicator_label':
                    'إزالة عامل التصفية :indicator',
                'filament::components/pagination.fields.records_per_page.label':
                    'لكل صفحة',
                'filament::components/pagination.overview':
                    'عرض :first إلى :last من :total نتيجة',
            }}
        >
            <SchemaStory
                wide
                schema={[
                    table(
                        ternaryRecords(
                            { ...firstPage, filters: { featured: '0' } },
                            arabicTernaryLabels,
                        ),
                    ),
                ]}
            />
        </TranslationProvider>
    ),
}
