import {
    type AgentConversation,
    type AgentProps,
    AgentScope,
    type AgentSuggestion,
    registerAgentViews,
    registerComponents,
    type TableProps,
    TranslationProvider,
} from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { within } from 'storybook/test'

import arabic from '../../../laravel-rust/filament/src/lang/ar.json'

import { component, form, SchemaStory, textInput } from './support/schema'
import { methodsUrl, type MethodRequest, type Server } from './support/server'

const agent = {
    scope: 'projects',
    source: {
        key: 'project-7',
        title: 'Station entrance',
        audience: { key: 'project-team', names: ['Maya', 'Sam'] },
        tasks: {
            actions: [
                { key: 'sync', label: 'Sync inspection' },
                { key: 'rename', label: 'Rename project' },
            ],
            audience: { key: 'inspectors', names: ['Amal', 'Jordan'] },
        },
        defaults: ['project-name'],
        choices: [
            {
                key: 'project-name',
                kind: 'draft',
                component: 'project',
                field: 'name',
                label: 'Name',
                editable: true,
            },
            {
                key: 'project-notes',
                kind: 'draft',
                component: 'project',
                field: 'notes',
                label: 'Notes',
            },
            {
                key: 'project-tasks',
                kind: 'table',
                component: 'tasks',
                field: 'tasks',
                label: 'Tasks',
            },
            {
                key: 'project-summary',
                kind: 'tool',
                field: 'projectSummary',
                label: 'Project summary',
            },
            {
                key: 'projects-read',
                kind: 'tool',
                field: 'projects_read',
                label: 'Read project',
            },
            {
                key: 'projects-update',
                kind: 'tool',
                field: 'projects_update',
                label: 'Update project',
                changes: true,
            },
        ],
    },
} satisfies AgentProps

const fields = [textInput('name', 'Name'), textInput('notes', 'Notes')]
const discussions = {
    counts: { joined: 0, following: 0, unread: 0, mentions: 0 },
    items: [],
}
const conversations = new Map<string, AgentConversation>()

function reply(input: MethodRequest['arguments']) {
    const { key, title, choices } = agent.source
    const id =
        typeof input.id === 'string' ? input.id : String(conversations.size + 1)
    const previous = conversations.get(id)
    const audience =
        input.audience === agent.source.audience.key
            ? agent.source.audience.names
            : previous?.audience
    const attached = choices
        .filter(
            ({ key }) =>
                !audience &&
                Array.isArray(input.choices) &&
                input.choices.includes(key),
        )
        .map((choice) => ({ ...choice, title }))
    const suggestions: AgentSuggestion[] = []
    for (const choice of attached) {
        if (choice.kind === 'table') {
            suggestions.push(
                {
                    kind: 'filter',
                    component: 'tasks',
                    filter: 'search',
                    field: 'query',
                    label: 'Keywords',
                    value: 'lights',
                },
                {
                    kind: 'sort',
                    component: 'tasks',
                    field: 'title',
                    label: 'Task',
                    value: 'desc',
                },
            )
        } else if (choice.kind === 'draft') {
            const draft = input.draft as Record<string, string | null>
            suggestions.push({
                kind: 'draft',
                choice: choice.key,
                component: choice.component,
                field: choice.field,
                label: choice.label,
                original: draft[choice.key],
                value:
                    choice.field === 'name'
                        ? 'West station entrance'
                        : 'Check door widths before ordering the frames.',
            })
        }
    }
    const editing =
        attached.some(({ key }) => key === 'project-name') &&
        String(input.question).startsWith('Change the name')
    const messages = previous?.messages ?? []
    messages.push({
        question: String(input.question),
        answer: audience
            ? 'Check the entrance width and emergency lighting before opening.'
            : editing
              ? 'I added the location to the name.'
              : suggestions.length
                ? 'Here are the changes I suggest. Review each one before applying it.'
                : attached.some(({ kind }) => kind === 'tool')
                  ? 'The project covers the station entrance and lighting.'
                  : 'Allow access to a draft to refine its wording, or to Tasks to find the lighting work.',
        coverage: attached.map((choice) => ({
            ...choice,
            ...(choice.kind === 'tool' && { ran: true }),
        })),
        suggestions,
    })
    const conversation = {
        id,
        title,
        origin: key,
        revision: messages.length,
        audience,
        attached,
        messages,
    }
    conversations.set(id, conversation)
    return editing ? { ...conversation, edits: ['project-name'] } : conversation
}

function tasks({
    filters,
    sort,
    direction,
}: MethodRequest['arguments'] = {}): TableProps {
    const search = (filters as { search?: { query?: string } })?.search
    const query = search?.query?.toLowerCase() ?? ''
    const titles = [
        'Inspect doors',
        'Install lights',
        'Paint signs',
        'Test lights',
    ].filter((title) => title.toLowerCase().includes(query))
    if (sort && direction === 'desc') titles.reverse()
    return {
        columns: [{ name: 'title', label: 'Task', sortable: true }],
        records: titles.map((title) => ({
            key: title,
            cells: [component('text-column', { state: title })],
        })),
        filters: [],
        filterForms: { search: [textInput('query', 'Keywords')] },
        appliedFilters: search ? { search } : {},
        sort: sort ? 'title' : null,
        direction: direction === 'desc' ? 'desc' : 'asc',
        page: 1,
        perPage: 10,
        paginationPageOptions: [],
        total: titles.length,
        hasRecordUrl: false,
    }
}

function delegate(input: MethodRequest['arguments']) {
    const { key, title, tasks } = agent.source
    const shared = input.audience === tasks.audience.key
    const actions = shared || !Array.isArray(input.actions) ? [] : input.actions
    const proposal = actions.includes('rename')
    const confirming = proposal || actions.includes('sync')
    const thread: AgentConversation = {
        id: String(conversations.size + 1),
        revision: 1,
        title,
        origin: key,
        audience: shared ? tasks.audience.names : undefined,
        messages: [],
        attached: [],
        task: {
            request: String(input.question),
            requester: 'Alex',
            status: confirming ? 'confirming' : 'waiting',
            questions: confirming
                ? []
                : [{ question: 'Which entrance should I check?' }],
            canAnswer: confirming ? undefined : true,
            assignees: shared ? [{ key: 'amal', name: 'Amal' }] : undefined,
            confirmation: confirming
                ? {
                      action: proposal ? 'Rename project' : 'Sync inspection',
                      target: title,
                      input: proposal
                          ? [
                                {
                                    label: 'Name',
                                    value: 'Station entrance (west)',
                                },
                            ]
                          : [
                                { label: 'Entrance', value: 'West' },
                                { label: 'Include lighting', value: 'true' },
                            ],
                      available: true,
                      proposal: proposal || undefined,
                  }
                : undefined,
            operations: [],
        },
    }
    conversations.set(thread.id, thread)
    return thread
}

const server: Server = ({ method, arguments: input, state }) => {
    switch (method) {
        case 'list':
            return {
                result: {
                    items: Array.from(
                        conversations.values(),
                        ({ id, title, messages, audience, task }) => ({
                            id,
                            title,
                            shared: !!audience,
                            updatedAt: new Date().toISOString(),
                            taskStatus: task?.status,
                            preview:
                                task?.request ??
                                (audience
                                    ? messages[0].answer
                                    : messages[0].question),
                        }),
                    ),
                    hasMore: false,
                },
            }
        case 'open':
            return { result: conversations.get(String(input.id)) ?? null }
        case 'send':
            return { result: reply(input) }
        case 'delegate':
            return { result: delegate(input) }
        case 'assign':
        case 'answer':
        case 'cancel':
        case 'decline':
        case 'confirm': {
            const thread = conversations.get(String(input.id))
            if (!thread?.task || input.revision !== thread.revision)
                return { result: null }
            thread.revision++
            const { task } = thread
            const proposal = task.confirmation?.proposal && task.confirmation
            task.canAnswer = undefined
            task.assignees = undefined
            task.confirmation = undefined
            if (method === 'assign') {
                task.assignee = 'Amal'
            } else if (method === 'answer') {
                task.questions[0].answer = String(input.answer)
                task.questions[0].answeredBy = 'Alex'
                task.status = 'completed'
                task.result = 'The emergency lighting still needs testing.'
            } else if (method === 'confirm' && proposal) {
                task.status = 'review'
                task.confirmation = proposal
            } else if (method === 'confirm') {
                task.operations.push({
                    action: 'Sync inspection',
                    outcome: 'accepted',
                })
                task.status = 'running'
            } else {
                task.status = 'stopped'
            }
            return { result: thread }
        }
        case 'getDiscussions':
            return { result: discussions }
        case 'getRecords':
            return { result: tasks(input) }
        case 'afterStateUpdated':
            return { result: null, schema: fields }
        case 'submit':
            return { result: null, submitted: { schema: fields, state } }
        default:
            return { result: null }
    }
}

const meta = {
    title: 'Overlays/Agent',
    parameters: { server },
    beforeEach() {
        conversations.clear()
        reply({
            question: 'Can you make the project name more specific?',
            choices: ['project-name'],
            draft: { 'project-name': 'Entrance' },
        })
    },
    render: () => <AgentStory agent={agent} />,
} satisfies Meta

export default meta

function AgentStory({ agent }: { agent: AgentProps }) {
    return (
        <AgentScope agent={agent} methodsUrl={methodsUrl}>
            <SchemaStory
                schema={[
                    component('agent', agent, { key: 'filament:agent' }),
                    form(
                        fields,
                        { name: 'West entrance', notes: 'Check door widths.' },
                        { key: 'project' },
                    ),
                    component('table', tasks(), { key: 'tasks' }),
                    component('collaboration-center', discussions, {
                        key: 'collaborationCenter',
                    }),
                ]}
            />
        </AgentScope>
    )
}

export const DelegateTask: StoryObj<typeof meta> = {
    play: async ({ canvas, canvasElement, userEvent }) => {
        await userEvent.click(
            canvas.getByRole('button', { name: 'Ask assistant' }),
        )
        const body = within(canvasElement.ownerDocument.body)
        await userEvent.click(
            await body.findByRole('button', { name: 'Delegate task' }),
        )
        await body.findByRole('textbox', { name: 'Task request' })
    },
}

export const SharedQuestion: StoryObj<typeof meta> = {
    beforeEach() {
        delegate({
            question: 'Check the outstanding inspections.',
            audience: agent.source.tasks.audience.key,
        })
    },
    play: async ({ canvas, canvasElement, userEvent }) => {
        await userEvent.click(
            canvas.getByRole('tab', { name: 'Conversations' }),
        )
        await userEvent.click(
            await canvas.findByRole('button', {
                name: /Check the outstanding inspections/,
            }),
        )
        await within(canvasElement.ownerDocument.body).findByRole('button', {
            name: 'Assign to Amal',
        })
    },
}

export const ConfirmProposal: StoryObj<typeof meta> = {
    beforeEach() {
        delegate({
            question: 'Suggest a clearer project name.',
            actions: ['rename'],
        })
    },
    play: async ({ canvas, canvasElement, userEvent }) => {
        await userEvent.click(
            canvas.getByRole('tab', { name: 'Conversations' }),
        )
        await userEvent.click(
            await canvas.findByRole('button', {
                name: /Suggest a clearer project name/,
            }),
        )
        await within(canvasElement.ownerDocument.body).findByRole('button', {
            name: 'Submit for review',
        })
    },
}

export const InteractiveViews: StoryObj<typeof meta> = {
    beforeEach() {
        const url = '/__storybook/data/recent-projects'
        registerComponents({
            'project-summary': ({ text }: { text: string }) => (
                <p dir="auto">{text}</p>
            ),
        })
        registerAgentViews({
            projects: ({ direction }) => ({
                schema: [
                    component(
                        'table',
                        {
                            columns: [
                                {
                                    name: 'name',
                                    label: 'Project',
                                    sortable: true,
                                },
                            ],
                            searchable: true,
                            searchPlaceholder: 'Search projects',
                            records: [],
                            filters: [textInput('owner', 'Owner')],
                            sort: 'name',
                            direction: direction === 'asc' ? 'asc' : 'desc',
                            page: 1,
                            perPage: 2,
                            paginationPageOptions: [2, 5],
                            total: 0,
                            hasRecordUrl: false,
                        },
                        {
                            key: 'projects',
                            lazyLoaded: { target: 'component' },
                        },
                    ),
                ],
                bindings: { projects: { url } },
            }),
            summary: ({ text }) => ({
                schema: [{ type: 'project-summary', props: { text } }],
            }),
        })
        conversations.clear()
        const thread = reply({
            question: 'Show recent projects and group my notes.',
        })
        thread.messages[0] = {
            question: thread.messages[0].question,
            answer: 'Here are the projects and my analysis of your notes.',
            coverage: [],
            views: [
                {
                    name: 'projects',
                    inputs: { direction: 'asc' },
                    result: false,
                },
                {
                    name: 'summary',
                    inputs: {
                        text: 'Two notes mention lighting. One mentions step-free access.',
                    },
                    result: true,
                },
            ],
        }
        const previous = window.fetch
        window.fetch = async (input, init) => {
            if (input !== url) return previous(input, init)
            const { page, perPage, direction, search, filters } = JSON.parse(
                init?.body as string,
            )
            const names = [
                ['Bridge repairs', 'Sam'],
                ['Market square', 'Maya'],
                ['North platform', 'Sam'],
                ['Station entrance', 'Maya'],
                ['West concourse', 'Sam'],
            ]
                .filter(
                    ([name, owner]) =>
                        name
                            .toLowerCase()
                            .includes(search?.toLowerCase() ?? '') &&
                        owner
                            .toLowerCase()
                            .includes(filters.owner?.toLowerCase() ?? ''),
                )
                .map(([name]) => name)
            if (direction === 'desc') names.reverse()
            return Response.json({
                page,
                perPage,
                total: names.length,
                records: names
                    .slice((page - 1) * perPage, page * perPage)
                    .map((name) => ({ key: name, attributes: { name } })),
            })
        }
        return () => {
            window.fetch = previous
        }
    },
    parameters: {
        server: (request: MethodRequest) =>
            request.method === 'view'
                ? { result: { available: true } }
                : server(request),
    },
    play: async ({ canvas, canvasElement, userEvent }) => {
        await userEvent.click(
            canvas.getByRole('tab', { name: 'Conversations' }),
        )
        await userEvent.click(
            await canvas.findByRole('button', { name: /Station entrance/ }),
        )
        await within(canvasElement.ownerDocument.body).findByText(
            'Bridge repairs',
            {},
            { timeout: 5000 },
        )
    },
}

export const ManageContext: StoryObj<typeof meta> = {
    play: async ({ canvas, canvasElement, userEvent }) => {
        await userEvent.click(
            canvas.getByRole('button', { name: 'Ask assistant' }),
        )
        const body = within(canvasElement.ownerDocument.body)
        await userEvent.click(
            await body.findByRole('button', {
                name: 'Access · Editable draft: Name',
            }),
        )
    },
}

export const EditDraft: StoryObj<typeof meta> = {
    play: async ({ canvas, canvasElement, userEvent }) => {
        await userEvent.click(
            canvas.getByRole('button', { name: 'Ask assistant' }),
        )
        const body = within(canvasElement.ownerDocument.body)
        await userEvent.type(
            await body.findByRole('textbox', { name: 'Message' }),
            'Change the name to West station entrance.',
        )
        await userEvent.click(body.getByRole('button', { name: 'Send' }))
        await body.findByRole('button', { name: 'Undo' })
    },
}

export const ShareAnswers: StoryObj<typeof meta> = {
    play: async ({ canvas, canvasElement, userEvent }) => {
        await userEvent.click(
            canvas.getByRole('button', { name: 'Ask assistant' }),
        )
        const body = within(canvasElement.ownerDocument.body)
        await userEvent.click(
            await body.findByRole('switch', {
                name: 'Share answers with Maya, Sam',
            }),
        )
    },
}

export const ReviewSuggestions: StoryObj<typeof meta> = {
    play: async ({ canvas, canvasElement, userEvent }) => {
        await userEvent.click(
            canvas.getByRole('tab', { name: 'Conversations' }),
        )
        await userEvent.click(
            await canvas.findByRole('button', { name: /Station entrance/ }),
        )
        const body = within(canvasElement.ownerDocument.body)
        await body.findByRole('button', { name: 'Apply to draft' })
    },
}

export const FailedSend: StoryObj<typeof meta> = {
    parameters: {
        server: (request: MethodRequest) =>
            request.method === 'send' ? { result: null } : server(request),
    },
    play: async ({ canvas, canvasElement, userEvent }) => {
        await userEvent.click(
            canvas.getByRole('button', { name: 'Ask assistant' }),
        )
        const body = within(canvasElement.ownerDocument.body)
        await userEvent.type(
            await body.findByRole('textbox', { name: 'Message' }),
            'Shorten the project name.',
        )
        await userEvent.click(body.getByRole('button', { name: 'Send' }))
        await body.findByRole('alert')
    },
}

export const SharedAnswer: StoryObj<typeof meta> = {
    beforeEach() {
        conversations.clear()
        const thread = reply({
            question: 'What should we check?',
            audience: agent.source.audience.key,
        })
        conversations.set(thread.id, {
            ...thread,
            readOnly: true,
            messages: thread.messages.map(({ answer }) => ({
                answer,
                coverage: [],
            })),
        })
    },
    play: async ({ canvas, canvasElement, userEvent }) => {
        await userEvent.click(
            canvas.getByRole('tab', { name: 'Conversations' }),
        )
        await userEvent.click(
            await canvas.findByRole('button', { name: /Shared answer/ }),
        )
        await within(canvasElement.ownerDocument.body).findByText(
            /Only the person who asked/,
        )
    },
}

export const ResourceTools: StoryObj<typeof meta> = {
    play: async ({ canvas, canvasElement, userEvent }) => {
        await userEvent.click(
            canvas.getByRole('button', { name: 'Ask assistant' }),
        )
        const body = within(canvasElement.ownerDocument.body)
        await userEvent.click(
            await body.findByRole('button', {
                name: 'Access · Editable draft: Name',
            }),
        )
        await userEvent.click(
            await body.findByRole('checkbox', { name: /Update project/ }),
        )
        await body.findByText(/tools that save records/)
        await body.findByText(/Changes are saved straight away/)
    },
}

const arabicLabels: Record<string, string> = {
    'project-name': 'الاسم',
    'project-notes': 'الملاحظات',
    'project-tasks': 'المهام',
    'project-summary': 'ملخص المشروع',
    'projects-read': 'قراءة مشروع',
    'projects-update': 'تحديث مشروع',
}

export const ResourceToolsArabic: StoryObj<typeof meta> = {
    globals: { direction: 'rtl' },
    render: () => (
        <TranslationProvider locale="ar" direction="rtl" translations={arabic}>
            <AgentStory
                agent={{
                    ...agent,
                    source: {
                        ...agent.source,
                        title: 'مدخل المحطة',
                        choices: agent.source.choices.map((choice) => ({
                            ...choice,
                            label: arabicLabels[choice.key] ?? choice.label,
                        })),
                    },
                }}
            />
        </TranslationProvider>
    ),
    play: async ({ canvas, canvasElement, userEvent }) => {
        await userEvent.click(
            canvas.getByRole('button', { name: 'اسأل المساعد' }),
        )
        const body = within(canvasElement.ownerDocument.body)
        await userEvent.click(
            await body.findByRole('button', {
                name: 'الوصول · مسودة قابلة للتعديل: الاسم',
            }),
        )
        await userEvent.click(
            await body.findByRole('checkbox', { name: /تحديث مشروع/ }),
        )
        await body.findByText(/تُحفظ التغييرات فورًا/)
    },
}
