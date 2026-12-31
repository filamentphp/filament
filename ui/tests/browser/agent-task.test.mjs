import { test } from 'node:test'
import { expect } from 'playwright/test'

import { checkAccessibility, schemaPage } from './schema-page.mjs'

const scope = 'team-1'
const source = {
    key: 'project-5',
    title: 'Station entrance',
    audience: { key: 'chat', names: ['Ari'] },
    tasks: {
        actions: [
            { key: 'sync', label: 'Sync inspection' },
            { key: 'import', label: 'Import' },
        ],
        audience: { key: 'inspectors', names: ['Maya', 'Sam'] },
    },
    choices: ['page', 'record', 'selection', 'tool', 'draft', 'table'].map(
        (kind) => ({
            key: `project-${kind}`,
            kind,
            label: 'Station',
            field: kind,
        }),
    ),
    defaults: ['project-page', 'project-table'],
}
const schema = [
    { type: 'agent', key: 'filament:agent', props: { scope, source } },
    {
        type: 'collaboration-center',
        key: 'collaboration',
        props: {
            counts: { joined: 0, following: 0, unread: 0, mentions: 0 },
            items: [],
        },
    },
]
const id = 'inspection'
const question = 'Check the inspection report.'
const conversation = {
    id,
    revision: 1,
    origin: source.key,
    title: source.title,
    messages: [],
    attached: [],
}
const task = {
    request: question,
    requester: 'Alex',
    status: 'running',
    operations: [],
    questions: [],
}
const confirmation = {
    action: 'Sync inspection',
    target: 'West entrance',
    input: [
        { label: 'Reference', value: '9007199254740993' },
        { label: 'Notify', value: 'false' },
    ],
    available: true,
}

test('delegation starts privately with only the selected source keys and actions, and confirmation never replays after a lost response', async (context) => {
    const calls = []
    const page = await schemaPage(context, schema, (request) => {
        calls.push(request)
        if (request.method === 'confirm') return { result: null }
        return {
            result:
                request.method === 'delegate'
                    ? {
                          ...conversation,
                          task: { ...task, status: 'confirming', confirmation },
                      }
                    : {
                          ...conversation,
                          revision: 2,
                          task: {
                              ...task,
                              status: 'completed',
                              result: 'Inspection synced.',
                          },
                      },
        }
    })
    await page.getByRole('button', { name: 'Ask assistant' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByRole('switch', { name: 'Share answers with Ari' }).click()
    await dialog.getByRole('button', { name: 'Delegate task' }).click()
    const request = dialog.getByRole('textbox', { name: 'Task request' })
    await expect(request).toBeFocused()
    await expect(
        dialog.getByRole('button', { name: 'Start task' }),
    ).toBeDisabled()
    const share = dialog.getByRole('switch', {
        name: 'Share the whole task with Maya, Sam',
    })
    await expect(share).not.toBeChecked()
    await expect(dialog.getByRole('checkbox')).toHaveCount(6)
    await expect(
        dialog.getByRole('checkbox', { name: /Draft|Table/ }),
    ).toHaveCount(0)
    await expect(dialog.getByRole('checkbox', { checked: true })).toHaveCount(0)
    for (const name of [
        'Page: Station',
        'Record: Station',
        'Selected records: Station',
        'Tool: Station',
        'Sync inspection',
    ]) {
        await dialog.getByRole('checkbox', { name, exact: true }).press('Space')
    }
    await request.fill(question)
    await expect(share).toBeDisabled()
    await checkAccessibility(page)
    await dialog.getByRole('button', { name: 'Start task' }).click()
    await expect(
        dialog.getByText('Run Sync inspection on West entrance?'),
    ).toBeVisible()
    await expect(dialog.getByText('Reference: 9007199254740993')).toBeVisible()
    await expect(dialog.getByText('Notify: false')).toBeVisible()
    await expect(dialog.getByRole('textbox')).toHaveCount(0)
    await dialog.getByRole('button', { name: 'Confirm action' }).click()
    await expect(dialog.getByRole('alert')).toContainText('Check the task')
    await expect(dialog.getByText('Notify: false')).toHaveCount(0)
    await dialog.getByRole('button', { name: 'Reload conversation' }).click()
    await expect(dialog.getByText('Inspection synced.')).toBeVisible()
    expect(calls[0]).toEqual({
        component: 'filament:agent',
        method: 'delegate',
        state: {},
        arguments: {
            scope,
            source: source.key,
            question,
            choices: [
                'project-page',
                'project-record',
                'project-selection',
                'project-tool',
            ],
            actions: ['sync'],
        },
    })
    expect(
        calls.slice(1).map(({ method, arguments: input }) => [method, input]),
    ).toEqual([
        ['confirm', { scope, id, revision: 1 }],
        ['open', { scope, id }],
    ])
})

test('the task composer leaves out tools the server excludes from tasks', async (context) => {
    const page = await schemaPage(
        context,
        [
            {
                ...schema[0],
                props: {
                    scope,
                    source: {
                        ...source,
                        tasks: { ...source.tasks, excludesTools: true },
                    },
                },
            },
        ],
        () => ({ result: null }),
    )
    await page.getByRole('button', { name: 'Ask assistant' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByRole('button', { name: 'Delegate task' }).click()
    await expect(
        dialog.getByRole('checkbox', { name: 'Record: Station' }),
    ).toBeVisible()
    await expect(
        dialog.getByRole('checkbox', { name: 'Tool: Station' }),
    ).toHaveCount(0)
})

test('sharing drops private permissions and the requester assigns only the outstanding question', async (context) => {
    const calls = []
    const page = await schemaPage(
        context,
        schema,
        ({ method, arguments: input }) => {
            calls.push([method, input])
            return {
                result: {
                    ...conversation,
                    audience: ['Maya', 'Sam'],
                    revision: calls.length,
                    task: {
                        ...task,
                        status: 'waiting',
                        questions: [{ question: 'Which entrance?' }],
                        assignee: method === 'assign' ? 'Maya' : 'Alex',
                        assignees: [{ key: 'member-7', name: 'Maya' }],
                        canAnswer: method === 'assign' ? undefined : true,
                    },
                },
            }
        },
    )
    await page.getByRole('button', { name: 'Ask assistant' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByRole('button', { name: 'Delegate task' }).click()
    await dialog.getByRole('checkbox', { name: 'Sync inspection' }).check()
    await dialog.getByRole('checkbox', { name: 'Tool: Station' }).check()
    await dialog.getByRole('switch').press('Space')
    await expect(
        dialog.getByText(/request, questions, replies and results/),
    ).toBeVisible()
    await expect(dialog.getByRole('checkbox')).toHaveCount(0)
    await dialog.getByRole('textbox').fill(question)
    await dialog.getByRole('button', { name: 'Start task' }).click()
    await expect(
        dialog.getByText('Task shared with you and Maya, Sam'),
    ).toBeVisible()
    await expect(
        dialog.getByRole('button', { name: 'Send answer' }),
    ).toBeDisabled()
    await dialog.getByRole('button', { name: 'Assign to Maya' }).click()
    await expect(dialog.getByText('Question assigned to Maya')).toBeVisible()
    await expect(dialog.getByText('Requested by Alex')).toBeVisible()
    await expect(dialog.getByRole('textbox')).toHaveCount(0)
    expect(calls).toEqual([
        [
            'delegate',
            {
                scope,
                source: source.key,
                question,
                choices: [],
                actions: [],
                audience: 'inspectors',
            },
        ],
        ['assign', { scope, id, revision: 1, assignee: 'member-7' }],
    ])
})

test('shared tasks in the collaboration center let a non-owner answer without granting control or sending chat', async (context) => {
    const calls = []
    const answer = 'West entrance'
    const page = await schemaPage(
        context,
        schema,
        ({ method, arguments: input }) => {
            calls.push([method, input])
            if (method === 'list')
                return {
                    result: {
                        items: [
                            {
                                id,
                                title: source.title,
                                shared: true,
                                updatedAt: '2026-12-22T10:00:00Z',
                                preview: question,
                                taskStatus: 'waiting',
                            },
                        ],
                        hasMore: false,
                    },
                }
            const answered = method === 'answer'
            return {
                result: {
                    ...conversation,
                    readOnly: true,
                    audience: ['Alex', 'Sam'],
                    revision: answered ? 6 : 5,
                    task: {
                        ...task,
                        status: answered ? 'completed' : 'waiting',
                        questions: [
                            {
                                question: 'Which entrance?',
                                ...(answered && { answer, answeredBy: 'Maya' }),
                            },
                        ],
                        ...(answered
                            ? { result: 'Doors checked.' }
                            : { canAnswer: true }),
                    },
                },
            }
        },
        (page) => page.clock.install(),
    )
    await page.getByRole('tab', { name: 'Conversations' }).click()
    await expect(page.getByText(/Shared answer:/)).toHaveCount(0)
    await page
        .getByRole('button', { name: /Waiting for an answer Shared/ })
        .click()
    const dialog = page.getByRole('dialog')
    await expect(dialog.getByText('Which entrance?')).toBeVisible()
    // Another participant may answer or the requester may reassign the question.
    await page.clock.fastForward(5000)
    await expect.poll(() => calls.length).toBe(3)
    await expect(
        dialog.getByRole('button', {
            name: /cancellation|Assign|Confirm action/,
        }),
    ).toHaveCount(0)
    await dialog.getByRole('textbox', { name: 'Your answer' }).fill(answer)
    await dialog.getByRole('button', { name: 'Send answer' }).click()
    await expect(dialog.getByText('Answered by Maya')).toBeVisible()
    await expect(dialog.getByText(answer)).toBeVisible()
    await expect(dialog.getByText('Doors checked.')).toBeVisible()
    await expect(dialog.getByRole('textbox')).toHaveCount(0)
    expect(calls).toEqual([
        ['list', { scope, page: 1 }],
        ['open', { scope, id }],
        ['open', { scope, id }],
        ['answer', { scope, id, revision: 5, answer }],
    ])
})

test('inbox links only read progress, even across review and cancellation, while independent actions keep their own outcomes', async (context) => {
    const calls = []
    const operations = ['accepted', 'success', 'unknown', 'unavailable'].map(
        (outcome, index) => ({ action: `sync ${index}`, outcome }),
    )
    const page = await schemaPage(
        context,
        schema,
        ({ method, arguments: input }) => {
            calls.push([method, input])
            const status = [
                'review',
                'review',
                'running',
                'cancelling',
                'stopped',
            ][calls.length - 1]
            return {
                result: {
                    ...conversation,
                    revision: calls.length,
                    task: {
                        ...task,
                        status,
                        operations,
                        confirmation:
                            status === 'review' ? confirmation : undefined,
                        result:
                            calls.length === 2
                                ? 'Inspection submitted.'
                                : undefined,
                    },
                },
            }
        },
        async (page) => {
            await page.clock.install()
            await page.addInitScript(() => {
                location.hash = 'filament-agent-task=inspection'
            })
        },
    )
    const dialog = page.getByRole('dialog')
    const resume = dialog.getByRole('button', {
        name: 'Check review and resume',
    })
    await expect(resume).toBeVisible()
    await expect(
        dialog.getByText('Awaiting review: Sync inspection on West entrance'),
    ).toBeVisible()
    await expect(
        dialog.getByRole('button', { name: 'Confirm action' }),
    ).toHaveCount(0)
    await page.clock.fastForward(5000)
    await expect(dialog.getByText('Inspection submitted.')).toBeVisible()
    await resume.click()
    await expect(dialog.getByRole('status')).toHaveText('In progress')
    await dialog.getByRole('button', { name: 'Request cancellation' }).click()
    await expect(dialog.getByRole('status')).toHaveText(
        'Cancellation requested',
    )
    await expect(dialog.getByText(/hasn’t confirmed/)).toBeVisible()
    await expect(
        dialog.getByRole('button', { name: 'Request cancellation' }),
    ).toHaveCount(0)
    await page.clock.fastForward(5000)
    await expect(dialog.getByRole('status')).toHaveText('Stopped')
    await expect(
        dialog.getByText('sync 0: Accepted, running independently.'),
    ).toBeVisible()
    await expect(dialog.getByText('sync 1: Completed.')).toBeVisible()
    await expect(dialog.getByText(/sync 2: Outcome unknown/)).toBeVisible()
    await expect(dialog.getByText(/sync 3: Outcome unavailable/)).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(dialog).toBeHidden()
    await page.clock.fastForward(10000)
    expect(calls).toEqual([
        ['open', { scope, id }],
        ['open', { scope, id }],
        ['resume', { scope, id, revision: 2 }],
        ['cancel', { scope, id, revision: 3 }],
        ['open', { scope, id }],
    ])
})

test('a new inbox fragment replaces the pending task, with localized actions and status in RTL', async (context) => {
    const calls = []
    const page = await schemaPage(
        context,
        schema,
        ({ method, arguments: input }) => {
            calls.push([method, input])
            return {
                result: {
                    ...conversation,
                    id: input.id,
                    task:
                        method === 'decline'
                            ? { ...task, status: 'failed' }
                            : {
                                  ...task,
                                  status: 'confirming',
                                  confirmation: {
                                      ...confirmation,
                                      available: input.id === 'first',
                                  },
                              },
                },
            }
        },
        (page) =>
            page.addInitScript(() => {
                window.exampleLocalization = {
                    locale: 'ar',
                    direction: 'rtl',
                    translations: {
                        'filament-panels::agent.task.decline': 'رفض الإجراء',
                        'filament-panels::agent.task.status.failed': 'فشلت',
                    },
                }
            }),
    )
    await page.evaluate(() => {
        location.hash = 'filament-agent-task=first'
    })
    const dialog = page.getByRole('dialog')
    await expect(dialog).toHaveCSS('direction', 'rtl')
    const decline = dialog.getByRole('button', { name: 'رفض الإجراء' })
    await expect(decline).toBeVisible()
    await page.evaluate(() => {
        location.hash = 'filament-agent-task=second'
    })
    await expect.poll(() => calls.length).toBe(2)
    await expect(
        dialog.getByText('This action is no longer available.', {
            exact: false,
        }),
    ).toBeVisible()
    await expect(
        dialog.getByRole('button', { name: 'Confirm action' }),
    ).toHaveCount(0)
    await page.keyboard.press('Escape')
    await expect(dialog).toBeHidden()
    await page.evaluate(() => {
        location.hash = 'filament-agent-task=second'
    })
    await decline.click()
    await expect(dialog.getByRole('status')).toHaveText('فشلت')
    expect(calls).toEqual([
        ['open', { scope, id: 'first' }],
        ['open', { scope, id: 'second' }],
        ['open', { scope, id: 'second' }],
        ['decline', { scope, id: 'second', revision: 1 }],
    ])
})

test('a failed progress check keeps the open task until the server refuses it', async (context) => {
    const calls = []
    const page = await schemaPage(
        context,
        schema,
        (request) => {
            calls.push(request.method)
            return {
                result: {
                    ...conversation,
                    task: {
                        ...task,
                        status: calls.length === 1 ? 'queued' : 'running',
                    },
                },
            }
        },
        (page) =>
            page.addInitScript(() => {
                location.hash = 'filament-agent-task=inspection'
            }),
    )
    const dialog = page.getByRole('dialog')
    const refuse = (status) =>
        page.route(
            'http://filament.test/',
            (route) =>
                route.request().method() === 'POST'
                    ? route.fulfill({ status, json: {} })
                    : route.fallback(),
            { times: 1 },
        )
    await expect(dialog.getByRole('status')).toHaveText('Queued')
    await refuse(500)
    await page.waitForResponse((response) => response.status() === 500)
    await expect(dialog.getByRole('status')).toHaveText('Queued')
    await expect(dialog.getByRole('status')).toHaveText('In progress', {
        timeout: 10000,
    })
    await refuse(404)
    await expect(
        dialog.getByText('This conversation is no longer available.'),
    ).toBeVisible({ timeout: 10000 })
    await expect(dialog.getByRole('status')).toHaveCount(0)
})
