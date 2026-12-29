import { test } from 'node:test'
import { expect } from 'playwright/test'

import { checkAccessibility, schemaPage } from './schema-page.mjs'

const source = {
    type: 'history',
    key: 'history',
    props: { scope: 'project-7' },
    nextCursor: null,
    entries: [true, false, 'true'].map((canRecover, index) => ({
        id: String(index + 1),
        occurredAt: '2026-05-07T14:20:00.000000Z',
        data: {
            canRecover,
            fields: [{ name: 'budget' }, { name: 'active', before: null }],
        },
    })),
}
const timeline = {
    type: 'timeline',
    key: 'activity',
    props: { sources: [source] },
}
const summary = {
    name: 'summary',
    label: 'Summary',
    current: 'Empty text',
    previous: '',
    conflict: false,
}
const status = {
    name: 'status',
    label: 'Status',
    current: 'Approved',
    previous: 'Draft',
    conflict: true,
}
const preview = {
    token: 'first',
    fields: [summary, status],
}

test('history restores only the reviewed previous values and keeps unsaved form edits', async (context) => {
    const requests = []
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                props: {
                    state: { status: 'Pending' },
                    submitActionLabel: 'Save',
                },
                schema: [
                    {
                        type: 'text-input',
                        key: 'settings.status',
                        props: { name: 'status', label: 'Status' },
                    },
                    { ...timeline, key: 'settings.activity' },
                ],
            },
        ],
        (request) => {
            requests.push(request)
            if (request.method === 'getTimeline')
                return {
                    result: {
                        sources: [
                            {
                                ...source,
                                entries: [
                                    {
                                        ...source.entries[0],
                                        id: '4',
                                        data: {
                                            source: 'recovery',
                                            group: '1',
                                            fields: [
                                                {
                                                    name: 'summary',
                                                    before: 'Empty text',
                                                    after: '',
                                                },
                                            ],
                                        },
                                    },
                                ],
                            },
                        ],
                    },
                }
            if (request.method === 'history:previewRecovery')
                return {
                    result: {
                        ...preview,
                        fields: [
                            ...preview.fields,
                            {
                                name: 'active',
                                label: 'Active',
                                current: false,
                                previous: null,
                                conflict: true,
                            },
                        ],
                    },
                }
            return { result: null }
        },
    )
    const draft = page.getByRole('textbox')
    await draft.fill('Unsaved')
    const trigger = page.getByRole('button', {
        name: 'Restore previous values',
    })
    await expect(trigger).toHaveCount(1)
    await expect(
        page.getByRole('listitem').filter({ has: trigger }),
    ).toContainText(/Before: No value.*After: Unavailable/)
    await trigger.press('Enter')
    const dialog = page.getByRole('dialog', { name: 'Restore previous values' })
    await expect(dialog).toBeFocused()
    await expect(dialog.getByRole('definition')).toHaveText(
        /Current: "Empty text".*Previous: Empty text/,
    )
    await expect(dialog).not.toContainText('budget')
    await expect(dialog.getByRole('textbox')).toHaveCount(0)
    const confirm = dialog.getByRole('button', { name: 'Restore values' })
    await expect(confirm).toHaveAttribute('data-agent-hidden')
    await expect(confirm).toBeDisabled()
    const group = dialog.getByRole('radiogroup', { name: 'Status' })
    await expect(group).toHaveAccessibleDescription('Changed since this entry')
    await group
        .getByRole('radio', { name: /Keep saved value.*Approved/ })
        .press('Space')
    await expect(confirm).toBeDisabled()
    await dialog
        .getByRole('radio', { name: /Restore previous value.*No value/ })
        .press('Space')
    await expect(confirm).toBeEnabled()
    await checkAccessibility(page)
    expect(requests.map(({ method }) => method)).toEqual([
        'history:previewRecovery',
    ])
    const target = { scope: 'project-7', id: '1' }
    expect(requests[0].arguments).toEqual(target)
    await confirm.press('Enter')
    await expect(dialog).toHaveCount(0)
    await expect(trigger).toHaveCount(0)
    await expect(
        page.getByRole('link', { name: 'View original change' }),
    ).toHaveAttribute(
        'href',
        /#timeline=settings.activity&source=history&entry=1$/,
    )
    await expect(
        page
            .getByRole('region', { name: 'Notifications' })
            .getByRole('listitem'),
    ).toHaveText(['Values restored'])
    await expect(draft).toHaveValue('Unsaved')
    expect(requests.map(({ method }) => method)).toEqual([
        'history:previewRecovery',
        'history:recover',
        'getTimeline',
    ])
    expect(requests[1].arguments).toEqual({
        ...target,
        token: 'first',
        restore: ['summary', 'active'],
    })
    expect(requests[1].state).toEqual({ status: 'Unsaved' })
})

test('a changed record clears choices and keeping all saved values blocks confirmation', async (context) => {
    const writes = []
    const page = await schemaPage(context, [timeline], (request) => {
        if (request.method === 'history:previewRecovery')
            return { result: preview }
        writes.push(request.arguments)
        return {
            result: {
                ...preview,
                token: 'second',
                fields:
                    writes.length === 1
                        ? [{ ...status, current: 'Archived' }]
                        : [],
            },
        }
    })
    await page.setViewportSize({ width: 360, height: 600 })
    await page.evaluate(() => {
        document.documentElement.dir = 'rtl'
    })
    const trigger = page.getByRole('button', {
        name: 'Restore previous values',
    })
    await trigger.click()
    const dialog = page.getByRole('dialog')
    const confirm = dialog.getByRole('button', { name: 'Restore values' })
    const restore = dialog.getByRole('radio', {
        name: /Restore previous value.*Draft/,
    })
    await restore.click()
    await confirm.click()
    await expect(dialog.getByRole('alert')).toContainText('Record changed')
    await expect(dialog.getByRole('alert')).toBeFocused()
    await expect(dialog.getByRole('definition')).toHaveCount(0)
    await expect(restore).not.toBeChecked()
    await expect(confirm).toBeDisabled()
    await dialog
        .getByRole('radio', { name: /Keep saved value.*Archived/ })
        .click()
    await expect(confirm).toBeDisabled()
    await expect(dialog.getByRole('status')).toContainText(
        'You kept all saved values',
    )
    await restore.click()
    expect(writes).toHaveLength(1)
    await confirm.click()
    await expect(dialog.getByRole('status')).toHaveText(
        'There is nothing to restore.',
    )
    await expect(confirm).toHaveCount(0)
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await expect(trigger).toBeFocused()
    expect(writes[1]).toEqual({
        scope: 'project-7',
        id: '1',
        token: 'second',
        restore: ['status'],
    })
})

test('closing a pending preview cannot reopen it or restore anything', async (context) => {
    const page = await schemaPage(context, [timeline])
    const request = Promise.withResolvers()
    await page.route('http://filament.test/', (route) => request.resolve(route))
    const trigger = page.getByRole('button', {
        name: 'Restore previous values',
    })
    await trigger.click()
    const route = await request.promise
    await page.keyboard.press('Escape')
    await expect(trigger).toBeFocused()
    await route.fulfill({ json: { result: preview } })
    await expect(page.getByRole('dialog')).toHaveCount(0)
})

test('validation, uncertain writes and revoked access never report a successful reversal', async (context) => {
    const page = await schemaPage(context, [timeline])
    let failure = 422
    await page.route('http://filament.test/', (route) => {
        const { method } = route.request().postDataJSON()
        if (method === 'history:previewRecovery')
            return route.fulfill({
                json: { result: { ...preview, fields: [summary] } },
            })
        if (method === 'getTimeline')
            return route.fulfill({
                json: { result: { sources: failure === 403 ? [] : [source] } },
            })
        if (failure === 200)
            return route.fulfill({
                json: {
                    result: null,
                    conflict: { fields: [], reason: 'unavailable' },
                },
            })
        return route.fulfill({
            status: failure,
            json: { errors: { summary: 'Sensitive detail' } },
        })
    })
    const trigger = page.getByRole('button', {
        name: 'Restore previous values',
    })
    for (const [status, message] of [
        [200, /no longer available/],
        [422, /Validation failed. Check the record history/],
        [500, /couldn't confirm/],
        [403, /no longer available/],
    ]) {
        failure = status
        await trigger.click()
        await page.getByRole('button', { name: 'Restore values' }).click()
        await expect(page.getByRole('dialog')).toHaveCount(0)
        await expect(
            page
                .getByRole('region', { name: 'Notifications' })
                .getByText(message),
        ).toBeVisible()
        await expect(
            page.getByText(
                /Sensitive detail|Values restored|Nothing was restored/,
            ),
        ).toHaveCount(0)
    }
    await expect(trigger).toHaveCount(0)
})

const approvalId = 'bca431f2-561e-4891-bf49-6b25397876d6'
const target = { scope: 'project-7', id: '1', approvalId }
function recoveryTimeline(data) {
    const request = {
        id: approvalId,
        occurredAt: '2026-05-08T12:00:00.000000Z',
        data: {
            recoveryOf: '1',
            action: 'Update project',
            status: 'pending',
            superseded: false,
            requester: 'Anna',
            input: [{ name: 'status', label: 'Status', value: 'Draft' }],
            reviewer: null,
            decidedAt: null,
            explanation: null,
            outcome: null,
            canDecide: false,
            canRun: false,
            ...data,
        },
    }
    return {
        ...timeline,
        props: {
            sources: [{ ...source, entries: [request, source.entries[0]] }],
        },
    }
}

test('requesting recovery refreshes the history without reporting a restore', async (context) => {
    const requests = []
    const page = await schemaPage(context, [timeline], (request) => {
        requests.push(request)
        if (request.method === 'history:previewRecovery')
            return { result: { ...preview, approval: 'request' } }
        if (request.method === 'history:recover')
            return { result: { requested: true } }
        return { result: recoveryTimeline({}).props }
    })
    const trigger = page.getByRole('button', {
        name: 'Restore previous values',
    })
    await trigger.click()
    const dialog = page.getByRole('dialog')
    await expect(dialog).toHaveAccessibleDescription(
        /without changing the record/,
    )
    const confirm = dialog.getByRole('button', { name: 'Request approval' })
    await expect(confirm).toBeDisabled()
    await dialog
        .getByRole('radio', { name: /Restore previous value.*Draft/ })
        .click()
    await confirm.click()
    const entry = page.getByRole('article', {
        name: 'Recovery request: Update project',
    })
    await expect(entry).toContainText('Awaiting review')
    await expect(
        entry.getByRole('link', { name: 'View original change' }),
    ).toHaveAttribute('href', /#timeline=activity&source=history&entry=1$/)
    await expect(entry.getByRole('button')).toHaveCount(0)
    await expect(trigger).toBeVisible()
    await expect(
        page
            .getByRole('region', { name: 'Notifications' })
            .getByRole('listitem'),
    ).toHaveText(['Recovery requested'])
    expect(requests.map(({ method }) => method)).toEqual([
        'history:previewRecovery',
        'history:recover',
        'getTimeline',
    ])
    expect(requests[1].arguments).toEqual({
        scope: 'project-7',
        id: '1',
        token: 'first',
        restore: ['summary', 'status'],
    })
})

const approved = recoveryTimeline({
    status: 'approved',
    canRun: true,
    reviewer: 'Sam',
    decidedAt: '2026-05-08T13:00:00.000000Z',
})

test('recovery approvals distinguish empty values from literal labels and preserve structured values', async (context) => {
    const input = [
        null,
        'No value',
        '',
        'Empty text',
        ['No value'],
        { status: 'Open' },
    ].map((value, index) => ({
        name: `field${index}`,
        label: `Field ${index}`,
        value,
    }))
    const page = await schemaPage(context, [recoveryTimeline({ input })])
    await expect(page.getByRole('article').getByRole('definition')).toHaveText([
        'No value',
        '"No value"',
        'Empty text',
        '"Empty text"',
        '["No value"]',
        '{"status":"Open"}',
    ])
})

test('the requester confirms exactly the approved recovery even for a conflicting field', async (context) => {
    const requests = []
    const page = await schemaPage(
        context,
        [recoveryTimeline({ canDecide: true })],
        (request) => {
            requests.push(request)
            if (request.method === 'getTimeline')
                return {
                    result:
                        requests.length === 2 ? approved.props : timeline.props,
                }
            if (request.method === 'history:previewRecovery')
                return {
                    result: { ...preview, approval: 'run', fields: [status] },
                }
            return { result: null }
        },
    )
    const entry = page.getByRole('article')
    await expect(entry.getByRole('definition')).toHaveText('Draft')
    await entry.getByRole('button', { name: 'Approve' }).click()
    const decision = page.getByRole('alertdialog')
    await decision.getByRole('textbox').fill('Confirmed with Anna')
    await decision.getByRole('button', { name: 'Approve' }).click()
    await entry
        .getByRole('button', { name: 'Restore approved values' })
        .press('Enter')
    const dialog = page.getByRole('dialog')
    await expect(dialog).toHaveAccessibleDescription(
        /exactly the values approved/,
    )
    await expect(dialog.getByRole('definition')).toHaveText(
        /Current: Approved.*Previous: Draft/,
    )
    await expect(dialog.getByRole('radio')).toHaveCount(0)
    await expect(dialog.getByRole('textbox')).toHaveCount(0)
    await dialog
        .getByRole('button', { name: 'Restore approved values' })
        .click()
    await expect(entry).toHaveCount(0)
    await expect(
        page
            .getByRole('region', { name: 'Notifications' })
            .getByText('Values restored'),
    ).toBeVisible()
    expect(requests.map(({ method }) => method)).toEqual([
        'history:decide',
        'getTimeline',
        'history:previewRecovery',
        'history:recover',
        'getTimeline',
    ])
    expect(requests[0].arguments).toEqual({
        scope: 'project-7',
        id: approvalId,
        decision: 'approve',
        explanation: 'Confirmed with Anna',
    })
    expect(requests[2].arguments).toEqual(target)
    expect(requests[3].arguments).toEqual({
        ...target,
        token: 'first',
        restore: ['status'],
    })
})

const review = recoveryTimeline({
    canDecide: true,
    canApply: true,
    input: [],
    fields: preview.fields.map(({ name, label, current, previous }) => ({
        name,
        label,
        original: name === 'status' ? 'In review' : current,
        current,
        suggested: previous,
    })),
})

test('reviewers resolve conflicts and explain a recovery without entering replacement values', async (context) => {
    const requests = []
    const page = await schemaPage(context, [review], (request) => {
        requests.push(request)
        if (request.method === 'history:previewRecovery')
            return { result: { ...preview, approval: 'apply' } }
        if (request.method === 'getTimeline') return { result: timeline.props }
        return { result: null }
    })
    const entry = page.getByRole('article')
    await expect(entry).toContainText('It was In review when requested.')
    await expect(
        entry.getByRole('button', { name: 'Approve', exact: true }),
    ).toHaveCount(0)
    await checkAccessibility(page)
    await entry.getByRole('button', { name: 'Review and apply' }).click()
    const dialog = page.getByRole('dialog')
    const confirm = dialog.getByRole('button', { name: 'Approve and apply' })
    await expect(confirm).toBeDisabled()
    await expect(dialog.getByRole('textbox')).toHaveCount(1)
    await dialog
        .getByRole('textbox', { name: 'Explanation (optional)' })
        .fill('Keep the approved status')
    await dialog
        .getByRole('radio', { name: /Keep saved value.*Approved/ })
        .press('Space')
    await checkAccessibility(page)
    await confirm.click()
    await expect(entry).toHaveCount(0)
    expect(requests.map(({ method }) => method)).toEqual([
        'history:previewRecovery',
        'history:recover',
        'getTimeline',
    ])
    expect(requests[0].arguments).toEqual(target)
    expect(requests[1].arguments).toEqual({
        ...target,
        token: 'first',
        restore: ['summary'],
        explanation: 'Keep the approved status',
    })
})

for (const [label, decision] of [
    ['Request changes', 'requestChanges'],
    ['Reject', 'reject'],
]) {
    test(`reviewers can choose ${label} on a recovery without applying it`, async (context) => {
        const requests = []
        const decided = recoveryTimeline({
            status:
                decision === 'requestChanges' ? 'changesRequested' : 'rejected',
        })
        const page = await schemaPage(context, [review], (request) => {
            requests.push(request)
            return {
                result: request.method === 'getTimeline' ? decided.props : null,
            }
        })
        await page
            .getByRole('article')
            .getByRole('button', { name: label })
            .click()
        const dialog = page.getByRole('alertdialog')
        await dialog.getByRole('textbox').fill('Review the status')
        await dialog.getByRole('button', { name: label }).click()
        const entry = page.getByRole('article')
        await expect(entry.getByRole('button')).toHaveCount(0)
        await expect(entry.getByText(/Open the original change/)).toHaveCount(
            decision === 'requestChanges' ? 1 : 0,
        )
        expect(requests.map(({ method }) => method)).toEqual([
            'history:decide',
            'getTimeline',
        ])
        expect(requests[0].arguments).toEqual({
            scope: 'project-7',
            id: approvalId,
            decision,
            explanation: 'Review the status',
        })
    })
}

test('a stale approved recovery requires fresh approval at preview or confirmation', async (context) => {
    const page = await schemaPage(context, [approved])
    let previews = 0
    await page.route('http://filament.test/', (route) => {
        const { method } = route.request().postDataJSON()
        if (method === 'getTimeline')
            return route.fulfill({
                json: {
                    result: previews === 1 ? approved.props : timeline.props,
                },
            })
        if (method === 'history:recover' || ++previews === 1)
            return route.fulfill({ status: 409 })
        return route.fulfill({
            json: { result: { ...preview, approval: 'run', fields: [status] } },
        })
    })
    const trigger = page
        .getByRole('article')
        .getByRole('button', { name: 'Restore approved values' })
    const message = page
        .getByRole('region', { name: 'Notifications' })
        .getByText(/Request approval again to restore/)
    await trigger.click()
    await expect(message).toBeVisible()
    await trigger.click()
    await page
        .getByRole('dialog')
        .getByRole('button', { name: 'Restore approved values' })
        .click()
    await expect(trigger).toHaveCount(0)
    await expect(message).toBeVisible()
    await expect(page.getByText('Values restored')).toHaveCount(0)
})
