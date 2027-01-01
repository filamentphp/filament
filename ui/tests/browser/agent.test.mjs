import { test } from 'node:test'
import { expect } from 'playwright/test'

import { checkAccessibility, schemaPage } from './schema-page.mjs'

const name = {
    key: 'project-name',
    kind: 'draft',
    component: 'project',
    field: 'name',
    label: 'Name',
}
const notes = {
    key: 'project-notes',
    kind: 'draft',
    component: 'project',
    field: 'notes',
    label: 'Notes',
}
const tasks = {
    key: 'project-tasks',
    kind: 'table',
    component: 'tasks',
    field: 'tasks',
    label: 'Tasks',
}
const source = {
    key: 'project-7',
    title: 'Station entrance',
    choices: [name, notes, tasks],
}
const scope = 'team-1'
const history = ({ id, title }) => ({
    items: [
        {
            id,
            title,
            updatedAt: '2026-09-08T08:00:00Z',
            shared: false,
            preview: 'First question',
        },
    ],
    hasMore: false,
})

const input = (name, label) => ({
    type: 'text-input',
    props: { name, label, type: 'text' },
})
const record = (key, state) => ({
    key,
    cells: [{ type: 'text-column', props: { state } }],
})
const table = {
    columns: [{ name: 'title', label: 'Task', sortable: true }],
    records: [record('1', 'Design doors')],
    filters: [input('owner', 'Owner')],
    filterForms: {
        search: [input('query', 'Keywords'), input('area', 'Area')],
    },
    appliedFilters: { owner: 'Maya', search: { query: 'doors', area: 'West' } },
    sort: null,
    direction: 'asc',
    page: 2,
    perPage: 2,
    paginationPageOptions: [2, 5],
    total: 3,
    hasRecordUrl: false,
}
const fields = [
    { type: 'textarea', props: { name: 'name', label: 'Name' } },
    input('notes', 'Notes'),
]
const workspace = [
    { type: 'agent', key: 'filament:agent', props: { scope, source } },
    {
        type: 'collaboration-center',
        key: 'collaborationCenter',
        props: {
            counts: { joined: 0, following: 0, unread: 0, mentions: 0 },
            items: [],
        },
    },
    {
        type: 'form',
        key: 'project',
        props: {
            state: { name: 'Entrance', notes: 'Internal' },
            submitActionLabel: 'Save',
        },
        schema: fields,
    },
    { type: 'table', key: 'tasks', props: table },
]

const projectConversation = {
    id: 'abc',
    revision: 1,
    origin: source.key,
    title: source.title,
    attached: [],
    messages: [
        {
            question: 'Show projects',
            answer: 'Here they are.',
            coverage: [],
            views: [
                {
                    name: 'projects',
                    inputs: { direction: 'desc', owner: 'Maya' },
                    result: false,
                },
                {
                    name: 'summary',
                    inputs: { text: '<b>Two risks</b>' },
                    result: true,
                },
            ],
        },
    ],
}

test('live views recheck access and read only a page without prompting or refreshing analysis', async (context) => {
    const reads = []
    const calls = []
    let available = true
    const page = await schemaPage(
        context,
        workspace,
        (request) => {
            calls.push(request)
            if (request.method === 'view') return { result: { available } }
            return { result: projectConversation }
        },
        (page) =>
            page.route('**/_data/projects', (route) => {
                const input = route.request().postDataJSON()
                reads.push(input)
                if (input.list === 'recent') {
                    return route.fulfill({
                        json: { records: [], page: 1, total: 4, perPage: 1 },
                    })
                }
                if (input.page === 2 && !input.filters.owner) {
                    // Access changes before the table retries an empty page.
                    available = false
                    return route.fulfill({
                        json: {
                            records: [],
                            page: 2,
                            hasMore: false,
                            perPage: 2,
                        },
                    })
                }
                const projects = ['Ash', 'Elm', 'Oak', 'Yew'].filter((name) => {
                    const owner = name === 'Yew' ? 'Sam' : 'Maya'
                    return (
                        name.includes(input.search ?? '') &&
                        (!input.filters.owner || owner === input.filters.owner)
                    )
                })
                if (input.direction === 'desc') projects.reverse()
                return route.fulfill({
                    json: {
                        records: projects
                            .slice((input.page - 1) * 2, input.page * 2)
                            .map((name) => ({
                                key: name,
                                attributes: { name },
                            })),
                        page: input.page,
                        total: projects.length,
                        perPage: 2,
                    },
                })
            }),
    )
    await page.getByRole('button', { name: 'Ask assistant' }).click()
    const assistant = page.getByRole('dialog', { name: 'Assistant' })
    await assistant
        .getByRole('textbox', { name: 'Message' })
        .fill('Show projects')
    await assistant.getByRole('button', { name: 'Send' }).click()
    const rows = assistant.getByRole('table').locator('tbody tr')
    await expect(rows).toHaveText(['Oak', 'Elm'])
    await expect(
        assistant
            .getByRole('group', { name: 'Live records' })
            .getByRole('table'),
    ).toBeVisible()
    await expect(
        assistant.getByRole('group', { name: 'Assistant analysis' }),
    ).toContainText('<b>Two risks</b>')
    await checkAccessibility(page)
    await assistant.getByRole('button', { name: 'Project count:' }).click()
    await expect(assistant.getByText('Project count: 4')).toBeVisible()
    await assistant.getByRole('button', { name: 'Next' }).click()
    await expect(rows).toHaveText(['Ash'])
    await assistant
        .getByRole('columnheader')
        .getByRole('button')
        .first()
        .click()
    await expect(rows).toHaveText(['Ash', 'Elm'])
    await assistant.getByRole('button', { name: /^Filters\b/ }).click()
    await page.getByRole('textbox', { name: 'Owner' }).fill('Sam')
    await page.getByRole('button', { name: 'Apply filters' }).click()
    await expect(rows).toHaveText(['Yew'])
    const search = assistant.getByRole('searchbox')
    await search.fill('Ye')
    await expect(assistant.getByText('Search: Ye')).toBeVisible()
    expect(reads.at(-1)).toMatchObject({
        filters: { owner: 'Sam' },
        search: 'Ye',
        attributes: ['name'],
        page: 1,
    })
    await search.clear()
    await expect(assistant.getByText('Search: Ye')).toHaveCount(0)
    await assistant
        .getByRole('button', { name: 'Remove filter Owner: Sam' })
        .click()
    await expect(rows).toHaveText(['Ash', 'Elm'])
    const count = reads.length
    await assistant.getByRole('button', { name: 'Next' }).click()
    await expect(
        assistant.getByText('This view is no longer available.'),
    ).toBeVisible()
    await expect(rows).toHaveCount(0)
    expect(reads).toHaveLength(count + 1)
    await expect(assistant.getByText('<b>Two risks</b>')).toBeVisible()
    expect(
        calls.filter(({ method }) => method === 'view').length,
    ).toBeGreaterThan(count)
    expect(
        calls
            .filter(({ method }) => method !== 'view')
            .map(({ method }) => method),
    ).toEqual(['send'])
    for (const check of calls.slice(1)) {
        expect(check.arguments).toEqual({
            scope,
            id: 'abc',
            message: 0,
            view: 0,
        })
    }
})

test('a follow-up keeps the table page until the source withdraws an attribute', async (context) => {
    const thread = structuredClone(projectConversation)
    let revoked = false
    const page = await schemaPage(
        context,
        workspace,
        ({ method, arguments: input }) => {
            if (method === 'view') return { result: { available: true } }
            if (input.id) {
                thread.revision++
                thread.messages.push({
                    question: input.question,
                    answer: 'All projects.',
                    coverage: [],
                })
            }
            return { result: thread }
        },
        (page) =>
            page.route('**/_data/projects', (route) => {
                if (revoked)
                    return route.fulfill({
                        status: 422,
                        json: {
                            parameter: 'attributes',
                            message: 'Invalid data request.',
                        },
                    })
                const { page } = route.request().postDataJSON()
                const names = page === 1 ? ['Yew', 'Oak'] : ['Elm']
                return route.fulfill({
                    json: {
                        records: names.map((name) => ({
                            key: name,
                            attributes: { name },
                        })),
                        page,
                        perPage: 2,
                        total: 3,
                    },
                })
            }),
    )
    await page.getByRole('button', { name: 'Ask assistant' }).click()
    const assistant = page.getByRole('dialog', { name: 'Assistant' })
    const message = assistant.getByRole('textbox', { name: 'Message' })
    const send = assistant.getByRole('button', { name: 'Send' })
    await message.fill('Show projects')
    await send.click()
    await assistant.getByRole('button', { name: 'Next' }).click()
    const rows = assistant.getByRole('table').locator('tbody tr')
    await expect(rows).toHaveText(['Elm'])
    await message.fill('Which projects?')
    await send.click()
    await expect(assistant.getByText('All projects.')).toBeVisible()
    await expect(rows).toHaveText(['Elm'])
    revoked = true
    await assistant.getByRole('button', { name: 'Previous' }).click()
    await expect(
        assistant.getByText('This view is no longer available.'),
    ).toBeVisible()
    await expect(rows).toHaveCount(0)
})

test('sharing requires a fresh question and never forwards private context', async (context) => {
    const schema = structuredClone(workspace)
    schema[0].props.source.audience = { key: 'team', names: ['Bob'] }
    schema[0].props.source.defaults = [name.key]
    const calls = []
    const page = await schemaPage(context, schema, (request) => {
        calls.push(request)
        return { result: null }
    })
    await page.getByRole('button', { name: 'Ask assistant' }).click()
    const assistant = page.getByRole('dialog', { name: 'Assistant' })
    const share = assistant.getByRole('switch', {
        name: 'Share answers with Bob',
    })
    const question = assistant.getByRole('textbox', { name: 'Message' })
    await expect(question).toBeFocused()
    await expect(question).toHaveAccessibleDescription(
        /The assistant can read.*Draft: Name/,
    )
    const toggle = assistant.getByRole('button', { name: /^Access/ })
    const draft = assistant.getByRole('checkbox', { name: /Draft: Name/ })
    await expect(toggle).toHaveAccessibleName('Access · Draft: Name')
    await expect(toggle).toHaveAttribute('aria-expanded', 'false')
    await expect(draft).toBeHidden()
    await toggle.press('Enter')
    await expect(draft).toBeChecked()
    await draft.press('Space')
    await expect(toggle).toHaveAccessibleName('Access · None')
    await toggle.press('Space')
    await expect(draft).toBeHidden()
    await share.press('Space')
    await share.press('Space')
    await expect(toggle).toHaveAccessibleName('Access · None')
    await question.fill('Private question')
    await expect(share).toBeDisabled()
    await expect(share).toHaveAccessibleDescription(
        'Clear your message to change sharing.',
    )
    await question.clear()
    await toggle.click()
    await draft.check()
    await expect(toggle).toHaveAccessibleName('Access · Draft: Name')
    await share.press('Space')
    await expect(share).toBeChecked()
    await expect(assistant.getByText(/Page data isn’t included/)).toBeVisible()
    await expect(toggle).toHaveCount(0)
    await expect(question).toHaveAccessibleDescription('')
    await expect(question).toHaveValue('')
    await question.fill('What should the team check?')
    await assistant.getByRole('button', { name: 'Send' }).click()
    await expect(
        assistant.getByText(/Couldn’t confirm the reply/),
    ).toBeVisible()
    await expect(question).toHaveCount(0)
    await expect(
        assistant.getByText('What should the team check?'),
    ).toBeVisible()
    await expect(
        assistant.getByRole('button', { name: 'Open history' }),
    ).toBeVisible()
    expect(calls.map((call) => call.arguments)).toEqual([
        {
            scope,
            source: source.key,
            audience: 'team',
            question: 'What should the team check?',
            choices: [],
            draft: {},
        },
    ])
})

test('a failed follow-up can be checked without resending it or restoring removed context', async (context) => {
    const thread = {
        id: 'station',
        title: source.title,
        origin: source.key,
        revision: 1,
        attached: [{ ...notes, title: source.title }],
        messages: [
            { question: 'When do we open?', answer: 'Monday', coverage: [] },
        ],
    }
    const methods = []
    const page = await schemaPage(context, workspace, ({ method }) => {
        methods.push(method)
        if (method === 'list') return { result: history(thread) }
        return { result: method === 'open' ? thread : null }
    })
    await page.getByRole('tab', { name: 'Conversations' }).click()
    await page.getByRole('button', { name: thread.title }).click()
    const assistant = page.getByRole('dialog', { name: 'Assistant' })
    const message = assistant.getByRole('textbox', { name: 'Message' })
    await assistant
        .getByRole('button', { name: 'Access · Draft: Notes' })
        .click()
    await assistant.getByRole('checkbox', { name: /Draft: Notes/ }).uncheck()
    await message.fill('Which Monday?')
    await message.press('Control+Enter')
    await expect(assistant.getByRole('alert')).toBeVisible()
    await expect(assistant.getByText('Monday', { exact: true })).toBeHidden()
    await expect(assistant.getByText('Which Monday?')).toBeVisible()
    await assistant.getByRole('button', { name: 'Reload conversation' }).click()
    await expect(message).toBeFocused()
    await expect(message).toHaveValue('Which Monday?')
    await expect(
        assistant.getByRole('button', { name: 'Access · None' }),
    ).toBeVisible()
    expect(methods).toEqual(['list', 'open', 'send', 'open'])
})

test('history pages through accessible conversations and distinguishes shared answers', async (context) => {
    const pages = []
    const page = await schemaPage(
        context,
        workspace,
        ({ arguments: { page } }) => {
            pages.push(page)
            const result = history({ id: String(page), title: source.title })
            result.hasMore = page === 1
            if (page === 2)
                Object.assign(result.items[0], {
                    shared: true,
                    preview: 'Open on Monday',
                })
            return { result }
        },
    )
    await page.getByRole('tab', { name: 'Conversations' }).click()
    const panel = page.getByRole('tabpanel', { name: 'Conversations' })
    await expect(panel.getByText('First question')).toBeVisible()
    await panel.getByRole('button', { name: 'Next' }).click()
    await expect(
        panel.getByRole('button', { name: /Shared answer: Open on Monday/ }),
    ).toBeVisible()
    await expect(panel.getByRole('button', { name: 'Next' })).toHaveCount(0)
    await panel.getByRole('button', { name: 'Previous' }).click()
    await expect(panel.getByText('First question')).toBeVisible()
    expect(pages).toEqual([1, 2, 1])
})

test('continuing on another project retains the original tool and never offers the new project’s tools or table', async (context) => {
    const schema = structuredClone(workspace)
    const tool = {
        key: 'station-summary',
        kind: 'tool',
        field: 'projectSummary',
        label: 'Project summary',
    }
    schema[0].props.source.choices.push(tool)
    schema[0].props.source.defaults = [name.key, tasks.key]
    const thread = {
        id: 'bridge',
        title: 'River bridge',
        origin: 'project-5',
        revision: 1,
        attached: [
            { ...tool, key: 'bridge-summary', title: 'River bridge' },
            { ...tasks, key: 'bridge-tasks', title: 'River bridge' },
        ],
        messages: [
            {
                answer: 'I can check the summary.',
                coverage: [{ ...tool, title: 'River bridge', ran: false }],
            },
            {
                answer: 'The bridge is open.',
                coverage: [{ ...tool, title: 'River bridge', ran: true }],
            },
        ],
    }
    const calls = []
    const page = await schemaPage(context, schema, (request) => {
        if (request.method === 'list') return { result: history(thread) }
        if (request.method === 'send') calls.push(request.arguments)
        return { result: thread }
    })
    await page.getByRole('tab', { name: 'Conversations' }).click()
    await page.getByRole('button', { name: thread.title }).click()
    const assistant = page.getByRole('dialog', { name: 'Assistant' })
    await assistant
        .getByRole('button', { name: 'The assistant read 1 item' })
        .click()
    await expect(
        assistant.getByText('The assistant read no new data'),
    ).toBeVisible()
    await expect(
        assistant.getByText('River bridge · Tool: Project summary', {
            exact: true,
        }),
    ).toBeVisible()
    const toggle = assistant.getByRole('button', { name: /^Access ·/ })
    await toggle.click()
    await expect(
        assistant.getByRole('checkbox', { name: /River bridge · Tool:/ }),
    ).toBeChecked()
    await expect(
        assistant.getByRole('checkbox', {
            name: /Station entrance · (Tool|Table):/,
        }),
    ).toHaveCount(0)
    await expect(
        assistant.getByRole('checkbox', {
            name: 'Station entrance · Draft: Name',
            exact: true,
        }),
    ).not.toBeChecked()
    await toggle.click()
    await assistant
        .getByRole('textbox', { name: 'Message' })
        .fill('Check again')
    await assistant.getByRole('button', { name: 'Send' }).click()
    const fresh = assistant.getByRole('button', { name: 'New conversation' })
    await expect(fresh).toBeEnabled()
    expect(calls).toEqual([
        {
            scope,
            id: thread.id,
            revision: 1,
            source: source.key,
            question: 'Check again',
            choices: ['bridge-summary', 'bridge-tasks'],
            draft: {},
        },
    ])
    await fresh.click()
    await expect(toggle).toHaveAccessibleName('Access · Draft: Name +1')
    await toggle.click()
    await expect(
        assistant.getByRole('checkbox', { name: /Draft: Name/ }),
    ).toBeChecked()
    await expect(
        assistant.getByRole('checkbox', { name: 'Table: Tasks' }),
    ).toBeChecked()
    const summary = assistant.getByRole('checkbox', {
        name: 'Tool: Project summary',
    })
    await summary.check()
    await expect(toggle).toHaveAccessibleName('Access · Draft: Name +2')
    await checkAccessibility(page)
})

test('hiding an allowed field in the current draft prevents sharing its value', async (context) => {
    const calls = []
    const schema = structuredClone(workspace)
    schema[0].props.source.defaults = [notes.key]
    schema[2].schema[1].hiddenWhen = {
        eq: [{ state: 'name' }, { value: 'Private' }],
    }
    const page = await schemaPage(context, schema, (request) => {
        calls.push(request)
        return { result: null }
    })
    const field = page.getByRole('textbox', { name: 'Notes' })
    await expect(field).toHaveValue('Internal')
    await page
        .getByRole('textbox', { name: 'Name', exact: true })
        .fill('Private')
    await expect(field).toBeHidden()
    await page.getByRole('button', { name: 'Ask assistant' }).click()
    await page.getByRole('button', { name: 'Access · None' }).click()
    await page.getByRole('checkbox', { name: /Draft: Notes/ }).check()
    await page
        .getByRole('textbox', { name: 'Message' })
        .fill('Summarize my notes.')
    await page.getByRole('button', { name: 'Send' }).click()
    await expect(
        page.getByText(/A selected field is no longer available/),
    ).toBeVisible()
    expect(calls).toEqual([])
})

test('only the chosen draft is sent and an edited suggestion updates it without saving or replacing other edits', async (context) => {
    const calls = []
    const question = 'Make the project name clearer.'
    const pageTables = {
        tasks: {
            filters: {
                owner: 'Maya',
                search: { query: 'doors', area: 'West' },
            },
        },
    }
    const thread = {
        id: 'rename',
        title: source.title,
        origin: source.key,
        revision: 1,
        attached: [{ ...name, title: source.title }],
        messages: [
            {
                question,
                answer: 'Include the location.',
                coverage: [{ ...name, title: source.title }],
                suggestions: [
                    {
                        ...name,
                        choice: name.key,
                        original: 'New entrance',
                        value: 'New station entrance',
                    },
                ],
            },
        ],
    }
    const schema = structuredClone(workspace)
    schema[0].props.source.defaults = [name.key, notes.key]
    const page = await schemaPage(context, schema, (request) => {
        calls.push(request)
        if (request.method === 'afterStateUpdated')
            return {
                result: null,
                schema: fields,
                state: { notes: 'Generated' },
            }
        return { result: thread }
    })
    const projectName = page.getByRole('textbox', { name: 'Name', exact: true })
    const projectNotes = page.getByRole('textbox', { name: 'Notes' })
    await expect(projectName).toHaveValue('Entrance')
    await projectName.fill('New entrance')
    await projectNotes.fill('Private edit')
    const ask = page.getByRole('button', { name: 'Ask assistant' })
    await ask.click()
    const assistant = page.getByRole('dialog', { name: 'Assistant' })
    await assistant
        .getByRole('button', { name: 'Access · Draft: Name +1' })
        .click()
    await assistant.getByRole('checkbox', { name: /Draft: Notes/ }).uncheck()
    await assistant
        .getByRole('button', { name: 'Access · Draft: Name' })
        .click()
    const send = assistant.getByRole('button', { name: 'Send' })
    await expect(send).toBeDisabled()
    await assistant.getByRole('textbox', { name: 'Message' }).fill(question)
    await expect(send).toBeEnabled()
    await send.press('Enter')
    await expect(assistant.getByText('Include the location.')).toBeVisible()
    expect(calls).toEqual([
        {
            component: 'filament:agent',
            method: 'send',
            arguments: {
                scope,
                source: source.key,
                question,
                choices: [name.key],
                draft: { [name.key]: 'New entrance' },
            },
            state: {},
            pageTables,
        },
    ])

    await page.keyboard.press('Escape')
    await expect(projectName).toHaveValue('New entrance')
    await projectName.fill('West entrance')
    await ask.click()
    await expect(
        assistant.getByText(
            'The draft changed since you asked. Previous value: New entrance',
        ),
    ).toBeVisible()
    await expect(
        assistant.getByText('Current draft: West entrance'),
    ).toBeVisible()
    const proposed = assistant.getByRole('textbox', { name: 'Proposed Name' })
    await expect(proposed).toHaveValue('New station entrance')
    await assistant.getByRole('button', { name: 'Close review' }).click()
    const review = assistant.getByRole('button', { name: 'Review suggestion' })
    await expect(review).toBeFocused()
    await review.press('Enter')
    await expect(proposed).toBeFocused()
    await proposed.fill('West station entrance')
    await checkAccessibility(page)
    await assistant.getByRole('button', { name: 'Apply to draft' }).click()
    await expect(
        assistant.getByText('Draft updated. Nothing has been saved.'),
    ).toBeFocused()
    await page.keyboard.press('Escape')
    await expect(projectName).toHaveValue('West station entrance')
    await expect(projectNotes).toHaveValue('Private edit')
    const reopen = {
        component: 'filament:agent',
        method: 'open',
        arguments: { scope, id: thread.id },
        state: {},
        pageTables,
    }
    expect(calls.slice(1)).toEqual([reopen, reopen])
})

test('direct edits apply once, can be undone after reopening, and never replace newer typing', async (context) => {
    const schema = structuredClone(workspace)
    const editable = [name, notes].map((item) => ({
        ...item,
        editable: true,
        title: source.title,
    }))
    schema[0].props.source.choices = editable
    schema[0].props.source.defaults = [name.key, notes.key]
    schema[2].props.state.notes = null
    const question = 'Change the name and add a note.'
    const thread = {
        id: 'editing',
        title: source.title,
        origin: source.key,
        revision: 1,
        attached: editable,
        edits: [name.key, notes.key],
        messages: [
            {
                question,
                answer: 'I used the west entrance.',
                coverage: [],
                suggestions: [
                    {
                        ...name,
                        choice: name.key,
                        original: 'Entrance',
                        value: 'West entrance',
                    },
                    {
                        ...notes,
                        choice: notes.key,
                        original: null,
                        value: 'Check width',
                    },
                ],
            },
        ],
    }
    const calls = []
    const page = await schemaPage(
        context,
        schema,
        ({ method }) => {
            calls.push(method)
            return { result: thread }
        },
        (page) =>
            page.addInitScript(() => {
                window.exampleLocalization = {
                    locale: 'he',
                    direction: 'rtl',
                    translations: {},
                }
            }),
    )
    const ask = page.getByRole('button', { name: 'Ask assistant' })
    const assistant = page.getByRole('dialog')
    const field = page.getByRole('textbox', { name: 'Name', exact: true })
    const note = page.getByRole('textbox', { name: 'Notes' })
    await ask.click()
    await expect(
        assistant.getByRole('button', {
            name: /Access · Editable draft: Name/,
        }),
    ).toBeVisible()
    await assistant.getByRole('textbox', { name: 'Message' }).fill(question)
    await assistant.getByRole('button', { name: 'Send' }).click()
    const undo = assistant.getByRole('button', { name: 'Undo' })
    await expect(undo).toHaveCount(2)
    const comparison = assistant.getByText('Entrance → West entrance')
    const before = await comparison
        .getByText('Entrance', { exact: true })
        .boundingBox()
    const after = await comparison
        .getByText('West entrance', { exact: true })
        .boundingBox()
    expect(before.x).toBeLessThan(after.x)
    await checkAccessibility(page)
    await page.keyboard.press('Escape')
    await expect(field).toHaveValue('West entrance')
    await expect(note).toHaveValue('Check width')
    await field.fill('Newer edit')
    await ask.click()
    await undo.last().press('Enter')
    await expect(
        assistant.getByText('Restored Notes to its previous value.'),
    ).toBeFocused()
    await expect(
        assistant.getByRole('textbox', { name: 'Proposed Notes' }),
    ).toHaveValue('Check width')
    await expect(
        assistant.getByRole('button', { name: 'Apply to draft' }),
    ).toBeEnabled()
    await undo.click()
    await expect(assistant.getByRole('alert')).toContainText(
        'The draft changed',
    )
    await page.keyboard.press('Escape')
    await ask.click()
    await expect(
        assistant.getByText('Restored Notes to its previous value.'),
    ).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(note).toHaveValue('')
    await expect(field).toHaveValue('Newer edit')
    expect(calls).toEqual(['send', 'open', 'open'])
})

test('a draft edited during a reply is left for review instead of overwritten', async (context) => {
    const schema = structuredClone(workspace)
    const choice = { ...name, editable: true, title: source.title }
    schema[0].props.source.choices = [choice]
    schema[0].props.source.defaults = [choice.key]
    schema[2].schema[1].props.live = { onBlur: true, debounce: null }
    const update = Promise.withResolvers()
    const page = await schemaPage(
        context,
        schema,
        async ({ method, arguments: input }) => {
            if (method === 'afterStateUpdated') {
                await update.promise
                return {
                    result: null,
                    state: { name: 'Newer draft' },
                    schema: schema[2].schema,
                }
            }
            update.resolve()
            await expect(page.getByLabel('Name', { exact: true })).toHaveValue(
                'Newer draft',
            )
            return {
                result: {
                    id: 'editing',
                    title: source.title,
                    origin: source.key,
                    revision: 1,
                    attached: [choice],
                    edits: [choice.key],
                    messages: [
                        {
                            question: input.question,
                            answer: 'I used the west entrance.',
                            coverage: [],
                            suggestions: [
                                {
                                    ...name,
                                    choice: choice.key,
                                    original: input.draft[choice.key],
                                    value: 'West entrance',
                                },
                            ],
                        },
                    ],
                },
            }
        },
    )
    await page.getByRole('textbox', { name: 'Notes' }).fill('Generate a title')
    await page.getByRole('textbox', { name: 'Notes' }).blur()
    await page.getByRole('button', { name: 'Ask assistant' }).click()
    const message = page.getByRole('textbox', { name: 'Message' })
    await message.fill('Change the name to West entrance.')
    await message.press('Control+Enter')
    await expect(page.getByText(/Not applied\./)).toBeVisible()
    await expect(page.getByText('Current draft: Newer draft')).toBeVisible()
    await expect(
        page.getByRole('button', { name: 'Apply to draft' }),
    ).toBeEnabled()
    await page.keyboard.press('Escape')
    await expect(
        page.getByRole('textbox', { name: 'Name', exact: true }),
    ).toHaveValue('Newer draft')
})

test('Arabic assistant overrides reach the dialog, access summary and draft review without translating values', async (context) => {
    const schema = structuredClone(workspace)
    schema[0].props.source.defaults = [name.key, tasks.key]
    const attached = [name, tasks].map((item) => ({
        ...item,
        title: source.title,
    }))
    const thread = {
        id: 'rename',
        title: source.title,
        origin: source.key,
        revision: 1,
        attached,
        messages: [
            {
                question: 'اقترح اسمًا أوضح',
                answer: 'أضف الموقع.',
                coverage: attached,
                suggestions: [
                    {
                        ...name,
                        choice: name.key,
                        original: 'Entrance',
                        value: 'Station entrance',
                    },
                    {
                        kind: 'filter',
                        component: 'tasks',
                        filter: 'search',
                        field: 'query',
                        label: 'Keywords',
                        value: 'lights',
                    },
                ],
            },
        ],
    }
    const page = await schemaPage(
        context,
        schema,
        () => ({ result: thread }),
        (page) =>
            page.addInitScript(() => {
                window.exampleLocalization = {
                    locale: 'ar',
                    direction: 'rtl',
                    translations: {
                        'filament-panels::agent.open': 'اسأل مساعد المشاريع',
                        'filament-panels::agent.heading': 'مساعد المشاريع',
                        'filament-panels::agent.message': 'الرسالة',
                        'filament-panels::agent.access.allowed':
                            'يمكن قراءة: :items',
                        'filament-panels::agent.access.draft': 'المسودة',
                        'filament-panels::agent.access.read':
                            '{1} قرأ عنصرًا واحدًا|{2} قرأ عنصرين|[3,*] قرأ :count عناصر',
                        'filament-panels::agent.suggestion.proposed':
                            'اقتراح لحقل :label',
                        'filament-panels::agent.suggestion.comparison':
                            ':before ← :after',
                    },
                }
            }),
    )
    await page.getByRole('button', { name: 'اسأل مساعد المشاريع' }).click()
    const dialog = page.getByRole('dialog', { name: 'مساعد المشاريع' })
    await expect(dialog).toHaveCSS('direction', 'rtl')
    const message = dialog.getByRole('textbox', { name: 'الرسالة' })
    await expect(message).toHaveCSS('direction', 'rtl')
    await expect(message).toHaveAccessibleDescription(
        /يمكن قراءة: .*المسودة: Name/,
    )
    await message.fill(thread.messages[0].question)
    await message.press('Control+Enter')
    await expect(
        dialog.getByRole('button', { name: 'قرأ عنصرين' }),
    ).toBeVisible()
    const proposed = dialog.getByRole('textbox', { name: 'اقتراح لحقل Name' })
    await expect(proposed).toHaveValue('Station entrance')
    await expect(proposed).toHaveCSS('direction', 'ltr')
    const comparison = dialog.getByText('doors ← lights')
    const before = await comparison
        .getByText('doors', { exact: true })
        .boundingBox()
    const after = await comparison
        .getByText('lights', { exact: true })
        .boundingBox()
    expect(before.x).toBeGreaterThan(after.x)
})

test('a live suggestion regenerates derived values without overwriting another dirty field', async (context) => {
    const schema = structuredClone(workspace)
    schema[2].schema[0].props.live = { onBlur: true, debounce: null }
    schema[2].schema.push(input('slug', 'Slug'))
    schema[2].props.state.slug = 'entrance'
    const thread = {
        id: 'rename',
        title: source.title,
        origin: source.key,
        revision: 2,
        attached: [],
        messages: [
            {
                question: 'What is the project timeline?',
                answer: 'The entrance will open in September.\n'.repeat(25),
                coverage: [],
            },
            {
                answer: 'Include the location.',
                coverage: [{ ...name, title: source.title }],
                suggestions: [
                    {
                        ...name,
                        choice: name.key,
                        original: 'Entrance',
                        value: 'West entrance',
                    },
                ],
            },
        ],
    }
    const page = await schemaPage(context, schema, ({ method, state }) => {
        if (method === 'afterStateUpdated')
            return {
                result: null,
                state: {
                    slug: state.name.toLowerCase().replaceAll(' ', '-'),
                    notes:
                        state.name === 'West entrance'
                            ? 'Generated'
                            : state.notes,
                },
                schema: schema[2].schema,
            }
        return { result: method === 'list' ? history(thread) : thread }
    })
    await page.getByRole('textbox', { name: 'Notes' }).fill('Private edit')
    const projectName = page.getByRole('textbox', { name: 'Name', exact: true })
    const slug = page.getByRole('textbox', { name: 'Slug' })
    await projectName.fill('Main entrance')
    await projectName.blur()
    await expect(slug).toHaveValue('main-entrance')
    await page.setViewportSize({ width: 390, height: 805 })
    await page.getByRole('tab', { name: 'Conversations' }).click()
    await page.getByRole('button', { name: thread.title }).click()
    const apply = page.getByRole('button', { name: 'Apply to draft' })
    await expect(apply).toBeInViewport({ ratio: 1 })
    await expect(
        page.getByRole('textbox', { name: 'Message' }),
    ).toBeInViewport()
    await apply.click()
    await expect(
        page.getByText('Draft updated. Nothing has been saved.'),
    ).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(page.getByRole('textbox', { name: 'Notes' })).toHaveValue(
        'Private edit',
    )
    await expect(projectName).toHaveValue('West entrance')
    await expect(slug).toHaveValue('west-entrance')
})

test('a stale mounted form cannot share or review a different subject at the same path', async (context) => {
    const other = { ...name, key: 'different-contact' }
    const thread = {
        id: 'rename',
        title: source.title,
        origin: source.key,
        revision: 1,
        attached: [{ ...other, title: source.title }],
        messages: [
            {
                answer: 'Include the location.',
                coverage: [{ ...other, title: source.title }],
                suggestions: [
                    {
                        ...other,
                        choice: other.key,
                        original: 'Entrance',
                        value: 'West entrance',
                    },
                ],
            },
        ],
    }
    const calls = []
    const page = await schemaPage(context, workspace, ({ method }) => {
        calls.push(method)
        return { result: method === 'list' ? history(thread) : thread }
    })
    await page.getByRole('tab', { name: 'Conversations' }).click()
    await page.getByRole('button', { name: thread.title }).click()
    await expect(
        page.getByText('This change is no longer available.'),
    ).toBeVisible()
    await page
        .getByRole('textbox', { name: 'Message' })
        .fill('Read that field.')
    await page.getByRole('button', { name: 'Send' }).click()
    await expect(
        page.getByText(/A selected field is no longer available/),
    ).toBeVisible()
    expect(calls).toEqual(['list', 'open'])
})

test('a draft suggestion cannot discard a dependent selection', async (context) => {
    const schema = structuredClone(workspace)
    schema[2].props.state.tags = ['a', 'b']
    schema[2].schema.push({
        type: 'select',
        key: 'project.tags',
        props: {
            name: 'tags',
            label: 'Tags',
            options: [
                { value: 'a', label: 'Access' },
                { value: 'b', label: 'Lighting' },
            ],
        },
        expressions: {
            multiple: { eq: [{ state: 'name' }, { value: 'Entrance' }] },
        },
    })
    const thread = {
        id: 'rename',
        title: source.title,
        origin: source.key,
        revision: 1,
        attached: [{ ...name, title: source.title }],
        messages: [
            {
                answer: 'Try a different name.',
                coverage: [{ ...name, title: source.title }],
                suggestions: [
                    {
                        ...name,
                        choice: name.key,
                        original: 'Entrance',
                        value: 'West entrance',
                    },
                ],
            },
        ],
    }
    const page = await schemaPage(context, schema, ({ method }) => ({
        result: method === 'list' ? history(thread) : thread,
    }))
    await page.getByRole('tab', { name: 'Conversations' }).click()
    await page.getByRole('button', { name: thread.title }).click()
    await page.getByRole('button', { name: 'Apply to draft' }).click()
    await expect(page.getByText(/would discard another field/)).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(
        page.getByRole('textbox', { name: 'Name', exact: true }),
    ).toHaveValue('Entrance')
    await expect(page.getByText('Access', { exact: true })).toBeVisible()
    await expect(page.getByText('Lighting', { exact: true })).toBeVisible()
})

test('a cached page keeps neither conversation previews nor an open private answer', async (context) => {
    const page = await schemaPage(context, workspace, ({ method }) => {
        if (method === 'list')
            return {
                result: history({ id: 'budget', title: 'Budget question' }),
            }
        return {
            result: {
                id: 'budget',
                title: source.title,
                origin: source.key,
                revision: 1,
                attached: [],
                messages: [{ answer: 'Private estimate', coverage: [] }],
            },
        }
    })
    await page.getByRole('tab', { name: 'Conversations' }).click()
    await page.getByRole('button', { name: 'Budget question' }).click()
    await expect(page.getByText('Private estimate')).toBeVisible()
    await page.evaluate(() =>
        window.dispatchEvent(
            new PageTransitionEvent('pagehide', { persisted: true }),
        ),
    )
    await expect(page.getByText('Private estimate')).toHaveCount(0)
    await expect(page.getByText('Budget question')).toHaveCount(0)
})

test('the collaboration center opens a conversation without prompting again and reviewed table changes preserve applied and pending filters', async (context) => {
    const calls = []
    const pageTables = {
        tasks: {
            filters: {
                owner: 'Maya',
                search: { query: 'doors', area: 'West' },
            },
            search: 'station',
        },
    }
    const schema = structuredClone(workspace)
    const initial = schema.at(-1).props
    initial.sorts = [{ name: 'urgency', label: 'Urgency' }]
    initial.sort = 'urgency'
    initial.searchable = true
    initial.search = 'station'
    initial.recordSelection = {
        token: 'original-matches',
        count: 1,
        all: true,
        excluded: 0,
    }
    initial.records[0].selected = true
    const thread = {
        id: 'lighting',
        title: source.title,
        origin: source.key,
        revision: 1,
        attached: [{ ...tasks, title: source.title }],
        messages: [
            {
                question: 'Find lighting tasks in reverse order.',
                answer: 'Search for lights and sort by task.',
                coverage: [{ ...tasks, title: source.title }],
                suggestions: [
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
                ],
            },
        ],
    }
    const page = await schemaPage(context, schema, (request) => {
        calls.push(request)
        if (request.method === 'list')
            return {
                result: history(thread),
            }
        if (request.method === 'open' || request.method === 'send')
            return { result: thread }
        const { filters, sort, direction, page } = request.arguments
        const records = [
            record('2', 'Install lights'),
            record('3', 'Test lights'),
        ]
        return {
            result: {
                ...initial,
                appliedFilters: filters,
                sort,
                direction,
                page,
                total: 2,
                records: sort === 'title' ? records.reverse() : records,
            },
        }
    })
    const filters = page.getByRole('button', { name: 'Filters 2', exact: true })
    await filters.click()
    await page.getByLabel('Area').fill('East')
    await page.keyboard.press('Escape')
    await page.getByRole('tab', { name: 'Conversations' }).click()
    await page.getByRole('button', { name: thread.title }).click()
    const assistant = page.getByRole('dialog', { name: 'Assistant' })
    await expect(assistant.getByText(thread.messages[0].answer)).toBeVisible()
    const open = {
        component: 'filament:agent',
        method: 'open',
        arguments: { scope, id: thread.id },
        state: {},
        pageTables,
    }
    expect(calls).toEqual([
        {
            component: 'filament:agent',
            method: 'list',
            arguments: { scope, page: 1 },
            state: {},
            pageTables,
        },
        open,
    ])

    const apply = assistant.getByRole('button', { name: 'Apply to table' })
    await expect(assistant.getByText('doors → lights')).toBeVisible()
    expect(calls).toHaveLength(2)
    const records = Promise.withResolvers()
    await page.route('http://filament.test/', async (route) => {
        if (route.request().postDataJSON()?.method === 'getRecords')
            await records.promise
        await route.fallback()
    })
    await apply.first().click()
    await expect(
        assistant.getByText('Sent the change to the table.'),
    ).toBeVisible()
    await apply.click()
    await expect(assistant.getByText(/The table is updating/)).toBeVisible()
    records.resolve()
    const rows = page.locator('tbody tr')
    await expect(rows).toHaveText(['Install lights', 'Test lights'])
    await expect(
        assistant.getByText('Urgency ascending → Task descending'),
    ).toBeVisible()
    await apply.click()
    await expect(rows).toHaveText(['Test lights', 'Install lights'])
    const selection = {
        selection: 'original-matches',
        search: 'station',
        filters: { owner: 'Maya', search: { query: 'lights', area: 'West' } },
        sort: 'urgency',
        direction: 'asc',
        page: 1,
        perPage: 2,
    }
    const filteredPageTables = {
        tasks: {
            filters: {
                owner: 'Maya',
                search: { query: 'lights', area: 'West' },
            },
            search: 'station',
        },
    }
    expect(calls.slice(2)).toEqual([
        open,
        {
            component: 'tasks',
            method: 'getRecords',
            arguments: selection,
            state: {},
            pageTables,
        },
        { ...open, pageTables: filteredPageTables },
        {
            component: 'tasks',
            method: 'getRecords',
            arguments: { ...selection, sort: 'title', direction: 'desc' },
            state: {},
            pageTables: filteredPageTables,
        },
    ])
    await assistant
        .getByRole('textbox', { name: 'Message' })
        .fill('Which filters are applied?')
    await assistant.getByRole('button', { name: 'Send' }).click()
    await expect(
        assistant.getByRole('button', { name: 'History' }),
    ).toBeEnabled()
    expect(JSON.stringify(calls.at(-1))).not.toContain('original-matches')
    expect(calls.at(-1).arguments.tables).toEqual({
        [tasks.key]: {
            'sort:tasks:title': 'desc',
            'filter:tasks:owner': 'Maya',
            'filter:tasks:search:query': 'lights',
            'filter:tasks:search:area': 'West',
        },
    })
    await page.keyboard.press('Escape')
    await expect(
        page.getByRole('columnheader', { name: /Task/ }),
    ).toHaveAttribute('aria-sort', 'descending')
    await filters.click()
    await expect(page.getByLabel('Keywords')).toHaveValue('lights')
    await expect(page.getByLabel('Area')).toHaveValue('East')
    await expect(page.getByRole('textbox', { name: 'Owner' })).toHaveValue(
        'Maya',
    )
})

test('a poll during a suggested filter preserves the suggestion on the next live edit', async (context) => {
    const schema = structuredClone(workspace)
    const list = schema.at(-1)
    list.props.deferredFilters = false
    list.props.filtersLayout = 'above_content'
    const section = {
        type: 'section',
        key: 'overview',
        props: { heading: 'Overview' },
        schema: [list],
    }
    schema.splice(-1, 1, { ...section, pollingInterval: 150 })
    const thread = {
        id: 'lighting',
        title: source.title,
        origin: source.key,
        revision: 1,
        attached: [{ ...tasks, title: source.title }],
        messages: [
            {
                answer: 'Search for lights.',
                coverage: [{ ...tasks, title: source.title }],
                suggestions: [
                    {
                        kind: 'filter',
                        component: 'tasks',
                        filter: 'search',
                        field: 'query',
                        label: 'Keywords',
                        value: 'lights',
                    },
                ],
            },
        ],
    }
    const poll = Promise.withResolvers()
    const records = Promise.withResolvers()
    const reads = []
    const page = await schemaPage(context, schema, async (request) => {
        if (request.method === 'filament:refresh') {
            await poll.promise
            return { result: { ...section, props: { heading: 'Updated' } } }
        }
        if (request.method !== 'getRecords')
            return {
                result: request.method === 'list' ? history(thread) : thread,
            }
        reads.push(request.arguments.filters)
        poll.resolve()
        await records.promise
        return {
            result: {
                ...list.props,
                appliedFilters: request.arguments.filters,
                records: [record('2', 'Install lights')],
            },
        }
    })
    await page.getByRole('tab', { name: 'Conversations' }).click()
    await page.getByRole('button', { name: thread.title }).click()
    await page.getByRole('button', { name: 'Apply to table' }).click()
    await expect(page.getByText('Updated', { exact: true })).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(page.getByLabel('Area')).toBeDisabled()
    records.resolve()
    await expect(page.getByText('Install lights')).toBeVisible()
    await expect(page.getByLabel('Keywords')).toHaveValue('lights')
    await page.getByLabel('Area').fill('East')
    await expect
        .poll(() => reads.at(-1).search)
        .toEqual({ query: 'lights', area: 'East' })
})
